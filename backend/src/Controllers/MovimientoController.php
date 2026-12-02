<?php

class MovimientoController {
    private static function findIdempotentMovement(
        PDO $db,
        int $userId,
        string $key,
        string $type,
        ?int $originId,
        ?int $destinationId,
        string $amount,
        ?string $description = null
    ): ?array {
        $stmt = $db->prepare(
            'SELECT referencia, tipo, id_cuenta_origen, id_cuenta_destino, monto, descripcion
             FROM movimientos WHERE id_usuario = ? AND idempotency_key = ?'
        );
        $stmt->execute([$userId, $key]);
        $movement = $stmt->fetch();
        if (!$movement) {
            return null;
        }
        if (
            $movement['tipo'] !== $type
            || (int)($movement['id_cuenta_origen'] ?? 0) !== (int)($originId ?? 0)
            || (int)($movement['id_cuenta_destino'] ?? 0) !== (int)($destinationId ?? 0)
            || $movement['monto'] !== $amount
            || ($description !== null && $movement['descripcion'] !== $description)
        ) {
            Response::error('La clave de idempotencia ya se utilizó para otra operación', 409);
        }
        return $movement;
    }

    private static function respondWithExistingMovement(array $movement): void {
        Response::json(
            ['referencia' => $movement['referencia'], 'monto' => $movement['monto'], 'idempotente' => true],
            200,
            'La operación ya había sido procesada'
        );
    }

    private static function verifyAdminWithdrawalReason(PDO $db, array $movement, int $userId, string $reason): void {
        $stmt = $db->prepare(
            "SELECT a.motivo
             FROM auditoria_cuentas a
             JOIN movimientos m ON m.id_movimiento = a.id_movimiento
             WHERE m.referencia = ? AND m.id_usuario = ? AND a.accion = 'RETIRO_ADMIN'"
        );
        $stmt->execute([$movement['referencia'], $userId]);
        if ($stmt->fetchColumn() !== $reason) {
            Response::error('La clave de idempotencia ya se utilizó con otro motivo', 409);
        }
    }

    public static function transferencia(): void {
        $currentUser = Auth::requireAuth(['CLIENTE']);
        $body = Router::getJsonBody();

        $origenRaw = trim((string)($body['id_cuenta_origen'] ?? ''));
        $destinoRaw = trim((string)($body['id_cuenta_destino'] ?? ''));
        $monto = Router::getDecimalAmount($body['monto'] ?? null);
        $descripcion = trim($body['descripcion'] ?? 'Transferencia bancaria');
        $idempotencyKey = Router::getIdempotencyKey();

        // Validaciones de negocio (RN-02, RN-05)
        if ($monto === null) {
            Response::error('El monto debe ser mayor que cero (RN-02)', 400);
        }
        if (empty($origenRaw) || empty($destinoRaw) || $idempotencyKey === null) {
            Response::error('Indica cuentas válidas y una cabecera Idempotency-Key válida', 400);
        }

        $db = Database::getConnection();

        // Buscar cuenta origen por id_cuenta o numero_cuenta
        $stmtOrig = $db->prepare("SELECT id_cuenta, id_cliente, estado, moneda FROM cuentas WHERE id_cuenta = :id OR numero_cuenta = :num LIMIT 1");
        $stmtOrig->execute(['id' => (int)$origenRaw, 'num' => $origenRaw]);
        $cuentaOrigen = $stmtOrig->fetch();

        if (!$cuentaOrigen) {
            Response::error('La cuenta de origen no existe', 404);
        }

        // Buscar cuenta destino por id_cuenta o numero_cuenta
        $stmtDest = $db->prepare("SELECT id_cuenta, id_cliente, estado, moneda FROM cuentas WHERE id_cuenta = :id OR numero_cuenta = :num LIMIT 1");
        $stmtDest->execute(['id' => (int)$destinoRaw, 'num' => $destinoRaw]);
        $cuentaDestino = $stmtDest->fetch();

        if (!$cuentaDestino) {
            Response::error('La cuenta de destino no existe', 404);
        }

        $origenId = (int)$cuentaOrigen['id_cuenta'];
        $destinoId = (int)$cuentaDestino['id_cuenta'];

        if ($origenId === $destinoId) {
            Response::error('No se puede transferir a la misma cuenta (RN-05)', 400);
        }
        if ((int)$cuentaOrigen['id_cliente'] !== (int)($currentUser['id_cliente'] ?? 0)) {
            Response::error('Solo puedes transferir desde una cuenta propia', 403);
        }

        $existing = self::findIdempotentMovement(
            $db,
            (int)$currentUser['id_usuario'],
            $idempotencyKey,
            'TRANSFERENCIA',
            $origenId,
            $destinoId,
            $monto,
            $descripcion
        );
        if ($existing) {
            self::respondWithExistingMovement($existing);
        }

        // Generar UUID único para la referencia (RN-07)
        $referencia = Router::randomUuid();

        if (isset($body['referencia'])) {
            $solicitada = $body['referencia'];
            if (!is_string($solicitada) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $solicitada)) {
                Response::error('Referencia de transferencia inválida', 400);
            }
            $referencia = $solicitada;
        }

        // Usar el Stored Procedure `sp_transferir` definido en la base de datos
        try {
            $sp = $db->prepare("CALL sp_transferir(:origen, :destino, :monto, :referencia, :usuario, :desc, :idempotency_key)");
            $sp->execute([
                'origen'      => $origenId,
                'destino'     => $destinoId,
                'monto'       => $monto,
                'referencia'  => $referencia,
                'usuario'     => $currentUser['id_usuario'],
                'desc'        => $descripcion,
                'idempotency_key' => $idempotencyKey
            ]);
            $sp->closeCursor();

            // Consultar nuevo saldo de la cuenta origen
            $stmtSaldo = $db->prepare("SELECT saldo FROM cuentas WHERE id_cuenta = :id");
            $stmtSaldo->execute(['id' => $origenId]);
            $nuevoSaldo = $stmtSaldo->fetchColumn();

            Response::json([
                'referencia'    => $referencia,
                'nuevo_saldo'   => $nuevoSaldo,
                'monto'         => $monto,
                'fecha'         => date('Y-m-d H:i:s'),
                'comprobante'   => 'TRANS-' . strtoupper(substr($referencia, 0, 8))
            ], 200, 'Transferencia realizada con éxito');
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                $existing = self::findIdempotentMovement(
                    $db,
                    (int)$currentUser['id_usuario'],
                    $idempotencyKey,
                    'TRANSFERENCIA',
                    $origenId,
                    $destinoId,
                    $monto,
                    $descripcion
                );
                if ($existing) {
                    self::respondWithExistingMovement($existing);
                }
                $duplicate = $db->prepare(
                    'SELECT referencia, tipo, id_cuenta_origen, id_cuenta_destino, monto, descripcion
                     FROM movimientos WHERE referencia = ? AND id_usuario = ?'
                );
                $duplicate->execute([$referencia, $currentUser['id_usuario']]);
                $movement = $duplicate->fetch();
                if (
                    $movement
                    && $movement['tipo'] === 'TRANSFERENCIA'
                    && (int)$movement['id_cuenta_origen'] === $origenId
                    && (int)$movement['id_cuenta_destino'] === $destinoId
                    && $movement['monto'] === $monto
                    && $movement['descripcion'] === $descripcion
                ) {
                    $stmtSaldo = $db->prepare('SELECT saldo FROM cuentas WHERE id_cuenta = ?');
                    $stmtSaldo->execute([$origenId]);
                    Response::json([
                        'referencia' => $referencia,
                        'nuevo_saldo' => $stmtSaldo->fetchColumn(),
                        'monto' => $monto,
                        'comprobante' => 'TRANS-' . strtoupper(substr($referencia, 0, 8)),
                        'idempotente' => true,
                    ], 200, 'La transferencia ya había sido procesada');
                }
                Response::error('La referencia ya se utilizó con otra operación', 409);
            }
            $errMsg = $e->getMessage();
            if (str_contains($errMsg, 'Saldo insuficiente')) {
                Response::error('Saldo insuficiente para completar la transferencia (RN-03)', 400);
            }
            if (str_contains($errMsg, 'Cuenta bloqueada o cerrada')) {
                Response::error('Una de las cuentas está bloqueada o cerrada (RN-01)', 400);
            }
            if (str_contains($errMsg, 'Monedas distintas')) {
                Response::error('Monedas distintas: no se permite conversión automática (RN-06)', 400);
            }
            error_log('Fallo al transferir fondos: ' . $errMsg);
            Response::error('No se pudo completar la transferencia. Inténtalo de nuevo.', 500);
        }
    }

    public static function deposito(): void {
        $currentUser = Auth::requireAuth(['ADMIN', 'ASESOR']);
        $body = Router::getJsonBody();

        $cuentaRaw = trim((string)($body['id_cuenta'] ?? ''));
        $monto = Router::getDecimalAmount($body['monto'] ?? null);
        $descripcion = trim($body['descripcion'] ?? 'Depósito de fondos');
        $idempotencyKey = Router::getIdempotencyKey();

        if (empty($cuentaRaw) || $monto === null || $idempotencyKey === null) {
            Response::error('Indica una cuenta, un monto válido y una cabecera Idempotency-Key válida', 400);
        }

        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT id_cuenta, id_cliente, estado, moneda FROM cuentas WHERE id_cuenta = :id OR numero_cuenta = :num FOR UPDATE");
            $stmt->execute(['id' => (int)$cuentaRaw, 'num' => $cuentaRaw]);
            $cuenta = $stmt->fetch();

            if (!$cuenta) {
                $db->rollBack();
                Response::error('Cuenta no encontrada', 404);
            }
            $idCuenta = (int)$cuenta['id_cuenta'];
            $existing = self::findIdempotentMovement(
                $db,
                (int)$currentUser['id_usuario'],
                $idempotencyKey,
                'DEPOSITO',
                null,
                $idCuenta,
                $monto
            );
            if ($existing) {
                $db->rollBack();
                self::respondWithExistingMovement($existing);
            }
            if ($cuenta['estado'] !== 'ACTIVA') {
                $db->rollBack();
                Response::error('La cuenta no está activa para recibir depósitos', 400);
            }

            if ($currentUser['rol'] === 'CLIENTE' && (int)$cuenta['id_cliente'] !== (int)$currentUser['id_cliente']) {
                $db->rollBack();
                Response::error('No tienes autorización para depositar en esta cuenta', 403);
            }

            $update = $db->prepare("UPDATE cuentas SET saldo = saldo + :monto WHERE id_cuenta = :id");
            $update->execute(['monto' => $monto, 'id' => $idCuenta]);

            $ref = Router::randomUuid();

            $insert = $db->prepare("
                INSERT INTO movimientos (referencia, tipo, id_cuenta_destino, monto, moneda, descripcion, estado, id_usuario, idempotency_key)
                VALUES (:ref, 'DEPOSITO', :id_cuenta, :monto, :moneda, :desc, 'COMPLETADO', :id_user, :idempotency_key)
            ");
            $insert->execute([
                'ref'      => $ref,
                'id_cuenta'=> $idCuenta,
                'monto'    => $monto,
                'moneda'   => $cuenta['moneda'],
                'desc'     => $descripcion,
                'id_user'  => $currentUser['id_usuario'],
                'idempotency_key' => $idempotencyKey
            ]);

            $db->commit();
            Response::json(['referencia' => $ref, 'monto' => $monto], 200, 'Depósito acreditado correctamente');
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                $existing = self::findIdempotentMovement(
                    $db,
                    (int)$currentUser['id_usuario'],
                    $idempotencyKey,
                    'DEPOSITO',
                    null,
                    $idCuenta,
                    $monto
                );
                if ($existing) {
                    self::respondWithExistingMovement($existing);
                }
            }
            error_log('Fallo al procesar depósito: ' . $e->getMessage());
            Response::error('No se pudo procesar el depósito. Inténtalo de nuevo.', 500);
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Fallo al procesar depósito: ' . $e->getMessage());
            Response::error('No se pudo procesar el depósito. Inténtalo de nuevo.', 500);
        }
    }

    public static function retiro(): void {
        $currentUser = Auth::requireAuth(['CLIENTE', 'SUPERADMIN']);
        $body = Router::getJsonBody();

        $idCuenta = (int)($body['id_cuenta'] ?? 0);
        $monto = Router::getDecimalAmount($body['monto'] ?? null);
        $motivoRaw = $body['motivo'] ?? '';
        $descripcionRaw = $body['descripcion'] ?? 'Retiro simulado';
        if (!is_string($motivoRaw) || !is_string($descripcionRaw)) {
            Response::error('El motivo y la descripción deben ser texto', 400);
        }
        $motivo = trim($motivoRaw);
        $descripcion = trim($descripcionRaw);
        $idempotencyKey = Router::getIdempotencyKey();

        if ($idCuenta <= 0 || $monto === null || $idempotencyKey === null
            || strlen($descripcion) > 150
            || ($currentUser['rol'] === 'SUPERADMIN' && ($motivo === '' || strlen($motivo) > 250))) {
            Response::error('Indica cuenta y monto válidos, Idempotency-Key y un motivo de hasta 250 caracteres para SUPERADMIN', 400);
        }

        $db = Database::getConnection();
        $existing = self::findIdempotentMovement(
            $db,
            (int)$currentUser['id_usuario'],
            $idempotencyKey,
            'RETIRO',
            $idCuenta,
            null,
            $monto
        );
        if ($existing) {
            if ($currentUser['rol'] === 'SUPERADMIN') {
                self::verifyAdminWithdrawalReason(
                    $db,
                    $existing,
                    (int)$currentUser['id_usuario'],
                    $motivo
                );
            }
            self::respondWithExistingMovement($existing);
        }
        $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT id_cliente, estado, saldo, moneda FROM cuentas WHERE id_cuenta = :id FOR UPDATE");
            $stmt->execute(['id' => $idCuenta]);
            $cuenta = $stmt->fetch();

            if (!$cuenta) {
                $db->rollBack();
                Response::error('Cuenta no encontrada', 404);
            }
            if ($currentUser['rol'] === 'CLIENTE'
                && (int)$cuenta['id_cliente'] !== (int)$currentUser['id_cliente']) {
                $db->rollBack();
                Response::error('Solo puedes retirar dinero de una cuenta propia', 403);
            }
            $existing = self::findIdempotentMovement(
                $db,
                (int)$currentUser['id_usuario'],
                $idempotencyKey,
                'RETIRO',
                $idCuenta,
                null,
                $monto
            );
            if ($existing) {
                $db->rollBack();
                if ($currentUser['rol'] === 'SUPERADMIN') {
                    self::verifyAdminWithdrawalReason(
                        $db,
                        $existing,
                        (int)$currentUser['id_usuario'],
                        $motivo
                    );
                }
                self::respondWithExistingMovement($existing);
            }
            if ($cuenta['estado'] !== 'ACTIVA') {
                $db->rollBack();
                Response::error('La cuenta está bloqueada o cerrada', 400);
            }
            $update = $db->prepare(
                "UPDATE cuentas SET saldo = saldo - :monto
                 WHERE id_cuenta = :id AND saldo >= :monto"
            );
            $update->execute(['monto' => $monto, 'id' => $idCuenta]);
            if ($update->rowCount() !== 1) {
                $db->rollBack();
                Response::error('Saldo insuficiente para realizar el retiro', 400);
            }

            $ref = Router::randomUuid();

            $insert = $db->prepare("
                INSERT INTO movimientos (referencia, tipo, id_cuenta_origen, monto, moneda, descripcion, estado, id_usuario, idempotency_key)
                VALUES (:ref, 'RETIRO', :id_cuenta, :monto, :moneda, :desc, 'COMPLETADO', :id_user, :idempotency_key)
            ");
            $insert->execute([
                'ref'      => $ref,
                'id_cuenta'=> $idCuenta,
                'monto'    => $monto,
                'moneda'   => $cuenta['moneda'],
                'desc'     => $descripcion,
                'id_user'  => $currentUser['id_usuario'],
                'idempotency_key' => $idempotencyKey
            ]);
            if ($currentUser['rol'] === 'SUPERADMIN') {
                $audit = $db->prepare(
                    "INSERT INTO auditoria_cuentas
                     (id_usuario_actor, id_cuenta, accion, motivo, id_movimiento)
                     VALUES (?, ?, 'RETIRO_ADMIN', ?, ?)"
                );
                $audit->execute([
                    $currentUser['id_usuario'],
                    $idCuenta,
                    $motivo,
                    $db->lastInsertId(),
                ]);
            }

            $db->commit();
            Response::json(['referencia' => $ref, 'monto' => $monto], 200, 'Retiro efectuado con éxito');
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                $existing = self::findIdempotentMovement(
                    $db,
                    (int)$currentUser['id_usuario'],
                    $idempotencyKey,
                    'RETIRO',
                    $idCuenta,
                    null,
                    $monto
                );
                if ($existing) {
                    if ($currentUser['rol'] === 'SUPERADMIN') {
                        self::verifyAdminWithdrawalReason(
                            $db,
                            $existing,
                            (int)$currentUser['id_usuario'],
                            $motivo
                        );
                    }
                    self::respondWithExistingMovement($existing);
                }
            }
            error_log('Fallo al procesar retiro: ' . $e->getMessage());
            Response::error('No se pudo procesar el retiro. Inténtalo de nuevo.', 500);
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Fallo al procesar retiro: ' . $e->getMessage());
            Response::error('No se pudo procesar el retiro. Inténtalo de nuevo.', 500);
        }
    }

    public static function porCuenta(array $params): void {
        $currentUser = Auth::requireAuth();
        $idCuenta = (int)$params['id'];
        $db = Database::getConnection();

        // Validar titularidad
        $stmtC = $db->prepare("SELECT id_cliente FROM cuentas WHERE id_cuenta = :id");
        $stmtC->execute(['id' => $idCuenta]);
        $cuenta = $stmtC->fetch();
        if (!$cuenta) {
            Response::error('Cuenta no encontrada', 404);
        }
        if ($currentUser['rol'] === 'CLIENTE' && (int)$cuenta['id_cliente'] !== (int)$currentUser['id_cliente']) {
            Response::error('No tienes autorización para ver los movimientos de esta cuenta', 403);
        }

        $pagina = max(1, (int)($_GET['pagina'] ?? 1));
        $limite = max(1, min(100, (int)($_GET['limite'] ?? 50)));
        $offset = ($pagina - 1) * $limite;
        $tipo = $_GET['tipo'] ?? '';
        if ($tipo !== '' && !in_array($tipo, ['DEPOSITO', 'RETIRO', 'TRANSFERENCIA'], true)) {
            Response::error('Tipo de movimiento inválido', 400);
        }
        $stmt = $db->prepare("
            SELECT m.*, 
                   co.numero_cuenta AS cuenta_origen_num,
                   cd.numero_cuenta AS cuenta_destino_num
            FROM movimientos m
            LEFT JOIN cuentas co ON m.id_cuenta_origen = co.id_cuenta
            LEFT JOIN cuentas cd ON m.id_cuenta_destino = cd.id_cuenta
            WHERE (m.id_cuenta_origen = :id1 OR m.id_cuenta_destino = :id2) AND (:sin_tipo = '' OR m.tipo = :tipo)
            ORDER BY m.fecha DESC, m.id_movimiento DESC
            LIMIT {$limite} OFFSET {$offset}
        ");
        $stmt->execute(['id1' => $idCuenta, 'id2' => $idCuenta, 'sin_tipo' => $tipo, 'tipo' => $tipo]);
        $movimientos = $stmt->fetchAll();

        Response::json($movimientos, 200);
    }
}
