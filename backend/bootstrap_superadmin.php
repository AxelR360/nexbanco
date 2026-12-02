<?php

require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/LocalCredentials.php';
require_once __DIR__ . '/src/Router.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este comando solo se puede ejecutar desde la consola.\n");
    exit(1);
}

$username = getenv('BANCO_SUPERADMIN_USERNAME');
$password = getenv('BANCO_SUPERADMIN_PASSWORD');
$recoveryEmail = strtolower(trim((string)(getenv('BANCO_SUPERADMIN_EMAIL') ?: '')));
if (!is_string($username) || !preg_match('/^[A-Za-z0-9._-]{3,60}$/D', $username)
    || !is_string($password) || !LocalCredentials::validPassword($password)
    || ($recoveryEmail !== '' && !filter_var($recoveryEmail, FILTER_VALIDATE_EMAIL))) {
    fwrite(STDERR, "Define un usuario y contraseña SUPERADMIN válidos; el correo de recuperación, si se indica, debe ser válido.\n");
    exit(1);
}

$db = null;
$lockAcquired = false;
try {
    $db = Database::getConnection();
    $lockAcquired = (int)$db->query("SELECT GET_LOCK('banco_digital_superadmin_bootstrap', 10)")->fetchColumn() === 1;
    if (!$lockAcquired) {
        throw new RuntimeException('No se pudo obtener el bloqueo de inicialización.');
    }

    $column = $db->query("SHOW COLUMNS FROM usuarios LIKE 'rol'")->fetch();
    if (!$column || !str_contains($column['Type'], "'SUPERADMIN'")) {
        throw new RuntimeException('Ejecuta primero `php migrate.php` para aplicar las migraciones.');
    }
    $passwordColumn = $db->query("SHOW COLUMNS FROM usuarios LIKE 'password_hash'")->fetch();
    if (!$passwordColumn) {
        throw new RuntimeException('Ejecuta primero `php migrate.php` para preparar credenciales locales.');
    }

    $db->beginTransaction();
    $superAdmins = (int)$db->query("SELECT COUNT(*) FROM usuarios WHERE rol = 'SUPERADMIN'")->fetchColumn();
    if ($superAdmins > 0) {
        throw new RuntimeException('Ya existe un perfil SUPERADMIN. El bootstrap solo se permite una vez.');
    }

    $existing = $db->prepare('SELECT id_usuario FROM usuarios WHERE username = ?');
    $existing->execute([$username]);
    if ($existing->fetch()) {
        throw new RuntimeException('Ese nombre de usuario ya está registrado.');
    }
    if ($recoveryEmail !== '') {
        $emailInUse = $db->prepare(
            'SELECT id_cliente FROM clientes WHERE LOWER(correo) = LOWER(?)'
        );
        $emailInUse->execute([$recoveryEmail]);
        if ($emailInUse->fetch()) {
            throw new RuntimeException('Ese correo ya está asociado a un perfil de cliente.');
        }
    }

    $insert = $db->prepare(
        "INSERT INTO usuarios (keycloak_id, username, recovery_email, rol, id_cliente, estado, password_hash)
         VALUES (?, ?, ?, 'SUPERADMIN', NULL, 'ACTIVO', ?)"
    );
    $insert->execute([
        Router::randomUuid(),
        $username,
        $recoveryEmail !== '' ? $recoveryEmail : null,
        password_hash($password, PASSWORD_DEFAULT),
    ]);
    $db->commit();
    fwrite(STDOUT, "Perfil SUPERADMIN creado para {$username}. Ya puedes iniciar sesión con las credenciales locales elegidas.\n");
} catch (Throwable $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "No se pudo crear el SUPERADMIN: {$error->getMessage()}\n");
    exit(1);
} finally {
    if ($lockAcquired && $db instanceof PDO) {
        $db->query("SELECT RELEASE_LOCK('banco_digital_superadmin_bootstrap')");
    }
}
