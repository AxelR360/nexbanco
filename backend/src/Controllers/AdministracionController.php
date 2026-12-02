<?php
class AdministracionController {
    public static function usuarios(): void {
        Auth::requireAuth(['SUPERADMIN']);
        Response::json(Database::getConnection()->query(
            'SELECT id_usuario, username, keycloak_id, rol, id_cliente, estado FROM usuarios ORDER BY username'
        )->fetchAll());
    }

    public static function vincularUsuario(): void {
        $currentUser = Auth::requireAuth(['SUPERADMIN']);
        $body = Router::getJsonBody();
        $sub = trim($body['keycloak_id'] ?? '');
        $username = trim($body['username'] ?? '');
        $rol = strtoupper(trim($body['rol'] ?? ''));
        $cliente = (int)($body['id_cliente'] ?? 0);
        if (!preg_match('/^[0-9a-f-]{36}$/iD', $sub) || $username === '' || strlen($username) > 60
            || !in_array($rol, ['ADMIN', 'ASESOR', 'CLIENTE', 'SUPERADMIN'], true)
            || ($rol === 'CLIENTE' && $cliente <= 0)) {
            Response::error('Indica el ID de Keycloak, usuario, rol y cliente asociado cuando corresponda', 400);
        }
        $db = Database::getConnection();
        if ($rol === 'CLIENTE') {
            if ($cliente <= 0) {
                Response::error('Indica el ID de un cliente activo para asignar el rol CLIENTE', 400);
            }
            $stmt = $db->prepare("SELECT id_cliente FROM clientes WHERE id_cliente = ? AND estado = 'ACTIVO'");
            $stmt->execute([$cliente]);
            if (!$stmt->fetch()) Response::error('Cliente activo no encontrado', 404);
        }
        try {
            $existing = $db->prepare('SELECT id_usuario, rol, id_cliente FROM usuarios WHERE username = ?');
            $existing->execute([$username]);
            $existingUser = $existing->fetch();
            if ($existingUser) {
                if ($existingUser['rol'] !== $rol) {
                    Response::error('Cambia primero el rol desde la sección de roles de usuarios', 409);
                }
                if ((int)$existingUser['id_usuario'] === (int)$currentUser['id_usuario']
                    && $sub !== ($currentUser['keycloak_id'] ?? '')) {
                    Response::error('No puedes cambiar la vinculación de tu propia cuenta', 409);
                }
                $stmt = $db->prepare(
                    "UPDATE usuarios SET keycloak_id = ?, estado = 'ACTIVO' WHERE id_usuario = ?"
                );
                $stmt->execute([$sub, $existingUser['id_usuario']]);
                $idUsuario = $existingUser['id_usuario'];
            } else {
                $stmt = $db->prepare("INSERT INTO usuarios (keycloak_id, username, rol, id_cliente, estado) VALUES (?, ?, ?, ?, 'ACTIVO')");
                $stmt->execute([$sub, $username, $rol, $rol === 'CLIENTE' ? $cliente : null]);
                $idUsuario = $db->lastInsertId();
            }
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? 0) === 1062) Response::error('El usuario o cliente ya está vinculado', 409);
            throw $error;
        }
        Response::json(['id_usuario' => (int)$idUsuario], 200, 'Usuario de Keycloak vinculado');
    }

    public static function actualizarRolUsuario(array $params): void {
        $currentUser = Auth::requireAuth(['SUPERADMIN']);
        $idUsuario = filter_var($params['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $body = Router::getJsonBody();
        $rol = strtoupper(trim($body['rol'] ?? ''));
        $idCliente = null;

        if (!$idUsuario || !in_array($rol, ['ADMIN', 'ASESOR', 'CLIENTE', 'SUPERADMIN'], true)) {
            Response::error('Indica un usuario y un rol válido', 400);
        }
        if ($rol === 'CLIENTE') {
            $idCliente = filter_var($body['id_cliente'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$idCliente) {
                Response::error('Indica el ID de un cliente activo para asignar el rol CLIENTE', 400);
            }
        }
        if ((int)$idUsuario === (int)$currentUser['id_usuario'] && $rol !== 'SUPERADMIN') {
            Response::error('No puedes quitarte tu propio rol SUPERADMIN', 409);
        }

        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $activeAdmins = $db->query(
                "SELECT id_usuario FROM usuarios WHERE rol = 'ADMIN' AND estado = 'ACTIVO' FOR UPDATE"
            )->fetchAll();
            $activeSuperAdmins = $db->query(
                "SELECT id_usuario FROM usuarios WHERE rol = 'SUPERADMIN' AND estado = 'ACTIVO' FOR UPDATE"
            )->fetchAll();

            $targetQuery = $db->prepare(
                'SELECT id_usuario, rol, estado FROM usuarios WHERE id_usuario = ? FOR UPDATE'
            );
            $targetQuery->execute([$idUsuario]);
            $target = $targetQuery->fetch();
            if (!$target) {
                $db->rollBack();
                Response::error('Usuario no encontrado', 404);
            }
            if ($target['rol'] === 'ADMIN' && $target['estado'] === 'ACTIVO'
                && $rol !== 'ADMIN' && count($activeAdmins) <= 1) {
                $db->rollBack();
                Response::error('No puedes quitar el rol del último administrador activo', 409);
            }
            if ($target['rol'] === 'SUPERADMIN' && $target['estado'] === 'ACTIVO'
                && $rol !== 'SUPERADMIN' && count($activeSuperAdmins) <= 1) {
                $db->rollBack();
                Response::error('No puedes quitar el rol del último SUPERADMIN activo', 409);
            }

            if ($rol === 'CLIENTE') {
                $clientQuery = $db->prepare(
                    "SELECT id_cliente FROM clientes WHERE id_cliente = ? AND estado = 'ACTIVO' FOR UPDATE"
                );
                $clientQuery->execute([$idCliente]);
                if (!$clientQuery->fetch()) {
                    $db->rollBack();
                    Response::error('Cliente activo no encontrado', 404);
                }
            }

            $update = $db->prepare('UPDATE usuarios SET rol = ?, id_cliente = ? WHERE id_usuario = ?');
            $update->execute([$rol, $idCliente, $idUsuario]);
            $db->commit();
        } catch (PDOException $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if (($error->errorInfo[1] ?? 0) === 1062) {
                Response::error('Ese cliente ya está vinculado a otro usuario', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }

        Response::json(['id_usuario' => (int)$idUsuario, 'rol' => $rol, 'id_cliente' => $idCliente], 200, 'Rol actualizado');
    }

    public static function cuentasAdministracion(): void {
        Auth::requireAuth(['SUPERADMIN']);
        $stmt = Database::getConnection()->query(
            'SELECT c.id_cuenta, c.numero_cuenta, c.tipo, c.moneda, c.saldo, c.estado,
                    c.id_cliente, cl.nombres, cl.apellidos, cl.identificacion
             FROM cuentas c
             JOIN clientes cl ON cl.id_cliente = c.id_cliente
             ORDER BY c.id_cuenta DESC'
        );
        Response::json($stmt->fetchAll());
    }

    public static function actualizarEstadoCuenta(array $params): void {
        $actor = Auth::requireAuth(['SUPERADMIN']);
        $idCuenta = filter_var($params['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $body = Router::getJsonBody();
        $estadoRaw = $body['estado'] ?? null;
        $motivoRaw = $body['motivo'] ?? null;
        if (!is_string($estadoRaw) || !is_string($motivoRaw)) {
            Response::error('Indica un estado y un motivo en texto', 400);
        }
        $estado = strtoupper(trim($estadoRaw));
        $motivo = trim($motivoRaw);
        if (!$idCuenta || !in_array($estado, ['ACTIVA', 'BLOQUEADA', 'CERRADA'], true)
            || $motivo === '' || strlen($motivo) > 250) {
            Response::error('Indica una cuenta, un estado válido y un motivo de hasta 250 caracteres', 400);
        }

        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $query = $db->prepare('SELECT estado, saldo FROM cuentas WHERE id_cuenta = ? FOR UPDATE');
            $query->execute([$idCuenta]);
            $account = $query->fetch();
            if (!$account) {
                $db->rollBack();
                Response::error('Cuenta no encontrada', 404);
            }
            if ($account['estado'] === 'CERRADA') {
                $db->rollBack();
                Response::error('Una cuenta cerrada no puede reactivarse ni modificarse', 409);
            }
            if ($estado === 'CERRADA' && (float)$account['saldo'] !== 0.0) {
                $db->rollBack();
                Response::error('Solo se puede cerrar una cuenta con saldo cero', 409);
            }
            if ($estado === $account['estado']) {
                $db->rollBack();
                Response::error('La cuenta ya tiene ese estado', 409);
            }

            $action = $estado === 'CERRADA' ? 'CIERRE' : ($estado === 'BLOQUEADA' ? 'BLOQUEO' : 'DESBLOQUEO');
            $update = $db->prepare('UPDATE cuentas SET estado = ? WHERE id_cuenta = ?');
            $update->execute([$estado, $idCuenta]);
            $audit = $db->prepare(
                'INSERT INTO auditoria_cuentas (id_usuario_actor, id_cuenta, accion, motivo)
                 VALUES (?, ?, ?, ?)'
            );
            $audit->execute([$actor['id_usuario'], $idCuenta, $action, $motivo]);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }

        Response::json(['id_cuenta' => (int)$idCuenta, 'estado' => $estado], 200, 'Estado de cuenta actualizado');
    }

    public static function eliminarCuenta(array $params): void {
        $actor = Auth::requireAuth(['SUPERADMIN']);
        $idCuenta = filter_var($params['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $motivoRaw = Router::getJsonBody()['motivo'] ?? null;
        $motivo = is_string($motivoRaw) ? trim($motivoRaw) : '';
        if (!$idCuenta || $motivo === '' || strlen($motivo) > 250) {
            Response::error('Indica una cuenta y un motivo de hasta 250 caracteres', 400);
        }

        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $query = $db->prepare('SELECT numero_cuenta, saldo FROM cuentas WHERE id_cuenta = ? FOR UPDATE');
            $query->execute([$idCuenta]);
            $account = $query->fetch();
            if (!$account || (float)$account['saldo'] !== 0.0) {
                $db->rollBack();
                if (!$account) {
                    Response::error('Cuenta no encontrada', 404);
                }
                Response::error('Solo se puede eliminar una cuenta con saldo cero', 409);
            }

            $delete = $db->prepare('DELETE FROM cuentas WHERE id_cuenta = ?');
            $delete->execute([$idCuenta]);
            $audit = $db->prepare(
                'INSERT INTO cuentas_eliminadas (id_cuenta, numero_cuenta, id_usuario_actor, motivo)
                 VALUES (?, ?, ?, ?)'
            );
            $audit->execute([$idCuenta, $account['numero_cuenta'], $actor['id_usuario'], $motivo]);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($error instanceof PDOException && (int)($error->errorInfo[1] ?? 0) === 1451) {
                Response::error('La cuenta tiene movimientos, tarjetas o registros vinculados y no se puede eliminar', 409);
            }
            throw $error;
        }

        Response::json(null, 200, 'Cuenta eliminada permanentemente');
    }

    public static function auditoriaCuenta(array $params): void {
        Auth::requireAuth(['SUPERADMIN']);
        $idCuenta = filter_var($params['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$idCuenta) {
            Response::error('Indica una cuenta válida', 400);
        }
        $db = Database::getConnection();
        $exists = $db->prepare('SELECT id_cuenta FROM cuentas WHERE id_cuenta = ?');
        $exists->execute([$idCuenta]);
        if (!$exists->fetch()) {
            Response::error('Cuenta no encontrada', 404);
        }
        $audit = $db->prepare(
            'SELECT a.accion, a.motivo, a.creado_en, u.username AS actor, a.id_movimiento
             FROM auditoria_cuentas a
             JOIN usuarios u ON u.id_usuario = a.id_usuario_actor
             WHERE a.id_cuenta = ?
             ORDER BY a.creado_en DESC, a.id_auditoria DESC
             LIMIT 500'
        );
        $audit->execute([$idCuenta]);
        Response::json($audit->fetchAll());
    }

    public static function reportes(): void {
        Auth::requireAuth(['ADMIN', 'SUPERADMIN']);
        $db = Database::getConnection();
        Response::json([
            'clientes' => $db->query('SELECT estado, COUNT(*) AS total FROM clientes GROUP BY estado')->fetchAll(),
            'cuentas' => $db->query('SELECT moneda, COUNT(*) AS total, SUM(saldo) AS saldo FROM cuentas GROUP BY moneda')->fetchAll(),
            'movimientos' => $db->query('SELECT tipo, moneda, COUNT(*) AS total, SUM(monto) AS monto FROM movimientos GROUP BY tipo, moneda')->fetchAll()
        ]);
    }

    public static function actualizarCliente(array $params): void {
        Auth::requireAuth(['ADMIN', 'ASESOR', 'SUPERADMIN']);
        $body = Router::getJsonBody();
        $correo = trim($body['correo'] ?? '');
        if (!filter_var($correo, FILTER_VALIDATE_EMAIL) || strlen($correo) > 120) {
            Response::error('Ingresa un correo válido', 400);
        }
        $telefono = trim($body['telefono'] ?? '');
        $direccion = trim($body['direccion'] ?? '');
        if (strlen($telefono) > 15 || strlen($direccion) > 150) {
            Response::error('Teléfono o dirección demasiado largos', 400);
        }
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT id_cliente FROM clientes WHERE id_cliente = ?');
        $stmt->execute([(int)$params['id']]);
        if (!$stmt->fetch()) Response::error('Cliente no encontrado', 404);
        $recoveryEmail = $db->prepare(
            'SELECT id_usuario FROM usuarios
             WHERE LOWER(recovery_email) = LOWER(?) AND (id_cliente IS NULL OR id_cliente <> ?)'
        );
        $recoveryEmail->execute([$correo, (int)$params['id']]);
        if ($recoveryEmail->fetch()) {
            Response::error('Ese correo ya está asociado a otra cuenta', 409);
        }
        try {
            $stmt = $db->prepare('UPDATE clientes SET correo = ?, telefono = ?, direccion = ? WHERE id_cliente = ?');
            $stmt->execute([$correo, $telefono, $direccion, (int)$params['id']]);
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? 0) === 1062) Response::error('El correo ya está registrado', 409);
            throw $error;
        }
        Response::json(['id_cliente' => (int)$params['id']], 200, 'Cliente actualizado');
    }
}
