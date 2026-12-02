<?php

require_once __DIR__ . '/../LocalCredentials.php';

class AuthController {
    private static function recoveryEmail(string $purpose): string {
        $body = Router::getJsonBody();
        $email = strtolower(trim((string)($body['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('Ingresa un correo electrónico válido.', 400);
        }
        if (!AccountRecoveryMailer::isConfigured()) {
            Response::error('La recuperación por correo no está disponible. Contacta al administrador.', 503);
        }

        $db = Database::getConnection();
        $rateKey = 'recovery:' . $purpose . ':' . $email;
        LoginRateLimiter::assertAllowed($db, $rateKey);
        LoginRateLimiter::recordFailure($db, $rateKey);
        return $email;
    }

    private static function recoveryAccepted(): void {
        Response::json(
            null,
            202,
            'Si la información corresponde a una cuenta, recibirás instrucciones por correo.'
        );
    }

    public static function requestUsernameReminder(): void {
        $email = self::recoveryEmail('username');
        $db = Database::getConnection();
        $stmt = $db->prepare(
            "SELECT u.username, COALESCE(u.recovery_email, c.correo) AS correo,
                    COALESCE(c.nombres, u.username) AS nombres
             FROM usuarios u
             LEFT JOIN clientes c ON u.id_cliente = c.id_cliente
             WHERE LOWER(COALESCE(u.recovery_email, c.correo)) = ? AND u.estado = 'ACTIVO'
             LIMIT 1"
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user) {
            try {
                AccountRecoveryMailer::send(
                    $user['correo'],
                    'Recordatorio de usuario NexoBank',
                    "Hola {$user['nombres']},\n\nTu usuario de acceso es: {$user['username']}\n\n"
                    . "Si no solicitaste este mensaje, puedes ignorarlo."
                );
            } catch (RuntimeException $error) {
                error_log('No se pudo enviar el recordatorio de usuario.');
            }
        }

        self::recoveryAccepted();
    }

    public static function requestPasswordReset(): void {
        $email = self::recoveryEmail('password');
        $db = Database::getConnection();
        $stmt = $db->prepare(
            "SELECT u.id_usuario, COALESCE(u.recovery_email, c.correo) AS correo,
                    COALESCE(c.nombres, u.username) AS nombres
             FROM usuarios u
             LEFT JOIN clientes c ON u.id_cliente = c.id_cliente
             WHERE LOWER(COALESCE(u.recovery_email, c.correo)) = ?
               AND u.estado = 'ACTIVO' AND u.password_hash IS NOT NULL
             LIMIT 1"
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user) {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $db->beginTransaction();
            try {
                $invalidate = $db->prepare(
                    'UPDATE account_recovery_tokens SET used_at = UTC_TIMESTAMP()
                     WHERE id_usuario = ? AND used_at IS NULL'
                );
                $invalidate->execute([$user['id_usuario']]);
                $insert = $db->prepare(
                    'INSERT INTO account_recovery_tokens (id_usuario, token_hash, expires_at)
                     VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 MINUTE))'
                );
                $insert->execute([$user['id_usuario'], $tokenHash]);
                $db->commit();
            } catch (Throwable $error) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $error;
            }

            $publicUrl = rtrim(getenv('BANCO_PUBLIC_URL') ?: getenv('RENDER_EXTERNAL_URL') ?: 'http://localhost', '/');
            $resetUrl = $publicUrl . '/?password_reset=' . rawurlencode($token);
            try {
                AccountRecoveryMailer::send(
                    $user['correo'],
                    'Restablece tu contraseña de NexoBank',
                    "Hola {$user['nombres']},\n\n"
                    . "Para establecer una contraseña nueva, abre este enlace en los próximos 30 minutos:\n"
                    . "{$resetUrl}\n\n"
                    . "Si no solicitaste el cambio, ignora este correo. Tu contraseña no cambiará."
                );
            } catch (RuntimeException $error) {
                error_log('No se pudo enviar el enlace para restablecer contraseña.');
            }
        }

        self::recoveryAccepted();
    }

    public static function completePasswordReset(): void {
        $body = Router::getJsonBody();
        $token = (string)($body['token'] ?? '');
        $password = (string)($body['password'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !LocalCredentials::validPassword($password)) {
            Response::error('El enlace no es válido o la contraseña no cumple los requisitos.', 400);
        }

        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'SELECT id, id_usuario FROM account_recovery_tokens
                 WHERE token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()
                 FOR UPDATE'
            );
            $stmt->execute([hash('sha256', $token)]);
            $recovery = $stmt->fetch();
            if (!$recovery) {
                $db->rollBack();
                Response::error('El enlace no es válido o ha caducado.', 400);
            }

            $updateUser = $db->prepare(
                'UPDATE usuarios SET password_hash = ?, session_version = session_version + 1
                 WHERE id_usuario = ? AND estado = "ACTIVO"'
            );
            $updateUser->execute([
                password_hash($password, PASSWORD_DEFAULT),
                $recovery['id_usuario'],
            ]);
            if ($updateUser->rowCount() !== 1) {
                throw new RuntimeException('La cuenta no está activa.');
            }

            $consume = $db->prepare(
                'UPDATE account_recovery_tokens SET used_at = UTC_TIMESTAMP()
                 WHERE id_usuario = ? AND used_at IS NULL'
            );
            $consume->execute([$recovery['id_usuario']]);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($error instanceof RuntimeException) {
                Response::error('No se pudo actualizar la contraseña.', 400);
            }
            throw $error;
        }

        Auth::clearSessionCookie();
        Response::json(null, 200, 'Contraseña restablecida. Ya puedes iniciar sesión.');
    }

    public static function changePassword(): void {
        $user = Auth::requireAuth();
        $body = Router::getJsonBody();
        $currentPassword = (string)($body['current_password'] ?? '');
        $newPassword = (string)($body['new_password'] ?? '');
        if (!LocalCredentials::validPassword($newPassword)) {
            Response::error('La nueva contraseña debe tener al menos 12 caracteres y máximo 72 bytes.', 400);
        }
        if ($currentPassword === $newPassword) {
            Response::error('La nueva contraseña debe ser diferente a la actual.', 400);
        }

        $db = Database::getConnection();
        $stmt = $db->prepare(
            "SELECT password_hash FROM usuarios
             WHERE id_usuario = ? AND estado = 'ACTIVO'"
        );
        $stmt->execute([$user['id_usuario']]);
        $passwordHash = $stmt->fetchColumn();
        if (!is_string($passwordHash) || $passwordHash === '') {
            Response::error('Esta cuenta usa inicio de sesión SSO; cambia la contraseña desde Keycloak.', 409);
        }
        $rateKey = 'password-change:' . $user['id_usuario'];
        LoginRateLimiter::assertAllowed($db, $rateKey);
        if (!password_verify($currentPassword, $passwordHash)) {
            LoginRateLimiter::recordFailure($db, $rateKey);
            Response::error('La contraseña actual no es correcta.', 401);
        }

        LoginRateLimiter::clear($db, $rateKey);
        $update = $db->prepare(
            'UPDATE usuarios SET password_hash = ?, session_version = session_version + 1
             WHERE id_usuario = ? AND password_hash = ?'
        );
        $update->execute([
            password_hash($newPassword, PASSWORD_DEFAULT),
            $user['id_usuario'],
            $passwordHash,
        ]);
        if ($update->rowCount() !== 1) {
            Response::error('La contraseña cambió en otra sesión. Vuelve a iniciar sesión e inténtalo otra vez.', 409);
        }

        Auth::clearSessionCookie();
        Response::json(null, 200, 'Contraseña actualizada. Inicia sesión con tu nueva contraseña.');
    }

    public static function login(): void {
        $body = Router::getJsonBody();
        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');

        if ($username === '' || $password === '') {
            Response::error('Debes ingresar usuario y contraseña', 400);
        }
        if (strlen($password) > 72) {
            Response::error('La contraseña no es válida', 400);
        }

        $db = Database::getConnection();
        LoginRateLimiter::assertAllowed($db, $username);
        $stmt = $db->prepare("
            SELECT u.*,
                   c.identificacion, c.nombres, c.apellidos, c.correo
            FROM usuarios u
            LEFT JOIN clientes c ON u.id_cliente = c.id_cliente
            WHERE u.username = :input1 OR c.identificacion = :input2
        ");
        $stmt->execute(['input1' => $username, 'input2' => $username]);
        $user = $stmt->fetch();

        if (!$user) {
            LoginRateLimiter::recordFailure($db, $username);
            Response::error('Credenciales incorrectas o usuario no registrado', 401);
        }

        if ($user['estado'] !== 'ACTIVO') {
            LoginRateLimiter::recordFailure($db, $username);
            Response::error('El usuario se encuentra inactivo o bloqueado', 403);
        }

        if (!LocalCredentials::verify($user, $password)) {
            LoginRateLimiter::recordFailure($db, $username);
            Response::error('Credenciales incorrectas', 401);
        }
        LoginRateLimiter::clear($db, $username);

        $fullName = trim(($user['nombres'] ?? '') . ' ' . ($user['apellidos'] ?? ''));
        if (empty($fullName)) {
            $fullName = ucfirst($user['username']);
        }

        $tokenPayload = [
            'id_usuario' => (int)$user['id_usuario'],
            'username'   => $user['username'],
            'rol'        => $user['rol'],
            'id_cliente' => $user['id_cliente'] ? (int)$user['id_cliente'] : null,
            'nombre'     => $fullName,
            'correo'     => $user['correo'] ?? '',
            'session_version' => (int)$user['session_version'],
        ];

        $token = Auth::generateToken($tokenPayload);
        Auth::setSessionCookie($token);

        Response::json([
            'user'  => $tokenPayload
        ], 200, 'Inicio de sesión exitoso');
    }

    public static function registro(): void {
        $body = Router::getJsonBody();
        $nombres = trim($body['nombres'] ?? '');
        $apellidos = trim($body['apellidos'] ?? '');
        $identificacion = trim($body['identificacion'] ?? '');
        $correo = trim($body['correo'] ?? '');
        $telefono = trim($body['telefono'] ?? '');
        $username = trim($body['username'] ?? '');
        $password = (string)($body['password'] ?? '');

        if ($nombres === '' || $apellidos === '' || $identificacion === '' || $correo === '' || $username === '' || !LocalCredentials::validPassword($password)) {
            Response::error('Completa todos los campos y usa una contraseña de al menos 12 caracteres y máximo 72 bytes.', 400);
        }
        if (!preg_match('/^\d{10}$/D', $identificacion)) {
            Response::error('La identificación debe tener 10 dígitos', 400);
        }
        if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            Response::error('El correo electrónico no es válido', 400);
        }
        if ($telefono !== '' && !preg_match('/^\d{7,10}$/D', $telefono)) {
            Response::error('El teléfono debe tener entre 7 y 10 dígitos', 400);
        }
        if (!preg_match('/^[A-Za-z0-9._-]{4,30}$/D', $username)) {
            Response::error('El usuario debe tener entre 4 y 30 caracteres válidos', 400);
        }

        $db = Database::getConnection();

        // Validar unicidad (BD-04)
        $check = $db->prepare("SELECT id_cliente FROM clientes WHERE identificacion = :id OR correo = :correo");
        $check->execute(['id' => $identificacion, 'correo' => $correo]);
        if ($check->fetch()) {
            Response::error('Ya existe un cliente con esa identificación o correo electrónico', 409);
        }
        $checkRecoveryEmail = $db->prepare(
            'SELECT id_usuario FROM usuarios WHERE LOWER(recovery_email) = LOWER(?)'
        );
        $checkRecoveryEmail->execute([$correo]);
        if ($checkRecoveryEmail->fetch()) {
            Response::error('Ese correo ya está asociado a otra cuenta', 409);
        }

        $checkUser = $db->prepare("SELECT id_usuario FROM usuarios WHERE username = :u");
        $checkUser->execute(['u' => $username]);
        if ($checkUser->fetch()) {
            Response::error('El nombre de usuario ya está registrado, elija otro', 409);
        }

        $db->beginTransaction();
        try {
            // 1. Crear registro en clientes
            $stmtC = $db->prepare("
                INSERT INTO clientes (identificacion, nombres, apellidos, correo, telefono, estado, creado_en)
                VALUES (:identificacion, :nombres, :apellidos, :correo, :telefono, 'ACTIVO', NOW())
            ");
            $stmtC->execute([
                'identificacion' => $identificacion,
                'nombres'        => $nombres,
                'apellidos'      => $apellidos,
                'correo'         => $correo,
                'telefono'       => $telefono ?: null
            ]);
            $idCliente = (int)$db->lastInsertId();

            // 2. Crear cuenta de ahorros con saldo cero
            $numCuenta = '22' . str_pad((string)random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
            $stmtAcc = $db->prepare("
                INSERT INTO cuentas (numero_cuenta, id_cliente, tipo, moneda, saldo, estado, abierta_en)
                VALUES (:num, :cliente, 'AHORROS', 'USD', 0.00, 'ACTIVA', NOW())
            ");
            $stmtAcc->execute(['num' => $numCuenta, 'cliente' => $idCliente]);
            $idCuenta = (int)$db->lastInsertId();

            // 3. Crear tarjeta de débito ficticia asociada
            $tokenTarjeta = Router::randomUuid();
            $ultimos4 = str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            $titular = strtoupper("{$nombres} {$apellidos}");
            $stmtT = $db->prepare("
                INSERT INTO tarjetas (id_cuenta, token, ultimos4, tipo, titular, vencimiento, estado, creada_en)
                VALUES (:cta, :tok, :u4, 'DEBITO', :tit, DATE_ADD(CURDATE(), INTERVAL 4 YEAR), 'ACTIVA', NOW())
            ");
            $stmtT->execute(['cta' => $idCuenta, 'tok' => $tokenTarjeta, 'u4' => $ultimos4, 'tit' => $titular]);

            // 4. Crear usuario vinculado con keycloak_id (UUID)
            $keycloakUuid = Router::randomUuid();
            $stmtU = $db->prepare("
                INSERT INTO usuarios (keycloak_id, username, rol, id_cliente, estado, creado_en, password_hash)
                VALUES (:k_id, :u, 'CLIENTE', :id_c, 'ACTIVO', NOW(), :hash)
            ");
            $stmtU->execute([
                'k_id' => $keycloakUuid,
                'u'    => $username,
                'id_c' => $idCliente,
                'hash' => password_hash($password, PASSWORD_DEFAULT)
            ]);
            $idUsuario = (int)$db->lastInsertId();

            $db->commit();

            $tokenPayload = [
                'id_usuario' => $idUsuario,
                'username'   => $username,
                'rol'        => 'CLIENTE',
                'id_cliente' => $idCliente,
                'nombre'     => "{$nombres} {$apellidos}",
                'correo'     => $correo,
                'session_version' => 0,
            ];
            $token = Auth::generateToken($tokenPayload);
            Auth::setSessionCookie($token);

            Response::json([
                'user'  => $tokenPayload
            ], 201, 'Usuario y cuenta bancaria creados correctamente');
        } catch (Exception $e) {
            $db->rollBack();
            if ($e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062) {
                Response::error('El registro contiene datos duplicados', 409);
            }
            throw $e;
        }
    }

    public static function me(): void {
        $currentUser = Auth::requireAuth();
        $db = Database::getConnection();

        $stmt = $db->prepare("
            SELECT u.id_usuario, u.username, u.rol, u.id_cliente, u.estado,
                   c.identificacion, c.nombres, c.apellidos, c.correo, c.telefono
            FROM usuarios u
            LEFT JOIN clientes c ON u.id_cliente = c.id_cliente
            WHERE u.id_usuario = :id
        ");
        $stmt->execute(['id' => $currentUser['id_usuario']]);
        $user = $stmt->fetch();

        Response::json($user, 200);
    }

    public static function sso(): void {
        $authenticatedUser = Auth::requireAuth();
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'SELECT u.id_usuario, u.username, u.rol, u.id_cliente, u.session_version, c.nombres, c.apellidos, c.correo
             FROM usuarios u LEFT JOIN clientes c ON u.id_cliente = c.id_cliente
             WHERE u.id_usuario = ?'
        );
        $stmt->execute([$authenticatedUser['id_usuario']]);
        $user = $stmt->fetch();
        if (!$user) {
            Response::error('Usuario no encontrado', 401);
        }
        $user['nombre'] = trim(($user['nombres'] ?? '') . ' ' . ($user['apellidos'] ?? '')) ?: $user['username'];
        $user['id_usuario'] = (int)$user['id_usuario'];
        if ($user['id_cliente'] !== null) {
            $user['id_cliente'] = (int)$user['id_cliente'];
        }
        $token = Auth::generateToken([
            'id_usuario' => (int)$user['id_usuario'],
            'username' => $user['username'],
            'rol' => $user['rol'],
            'id_cliente' => $user['id_cliente'] ? (int)$user['id_cliente'] : null,
            'session_version' => (int)$user['session_version'],
        ]);
        Auth::setSessionCookie($token);
        Response::json(['user' => $user], 200, 'Sesión SSO iniciada');
    }

    public static function logout(): void {
        Auth::clearSessionCookie();
        Response::json(null, 200, 'Sesión cerrada');
    }
}
