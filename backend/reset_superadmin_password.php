<?php

require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/LocalCredentials.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este comando solo se puede ejecutar desde la consola.\n");
    exit(1);
}

$username = getenv('BANCO_SUPERADMIN_USERNAME');
$password = getenv('BANCO_SUPERADMIN_PASSWORD');
if (!is_string($username) || !preg_match('/^[A-Za-z0-9._-]{3,60}$/D', $username)
    || !is_string($password) || !LocalCredentials::validPassword($password)) {
    fwrite(STDERR, "Define BANCO_SUPERADMIN_USERNAME y una BANCO_SUPERADMIN_PASSWORD válida (12–72 bytes).\n");
    exit(1);
}

try {
    $db = Database::getConnection();
    $db->beginTransaction();
    $query = $db->prepare(
        "SELECT id_usuario FROM usuarios
         WHERE username = ? AND rol = 'SUPERADMIN' AND estado = 'ACTIVO'
         FOR UPDATE"
    );
    $query->execute([$username]);
    $userId = $query->fetchColumn();
    if ($userId === false) {
        throw new RuntimeException('No existe una cuenta SUPERADMIN activa con ese usuario.');
    }

    $update = $db->prepare(
        'UPDATE usuarios SET password_hash = ?, session_version = session_version + 1
         WHERE id_usuario = ?'
    );
    $update->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
    $db->commit();
    fwrite(STDOUT, "Contraseña actualizada para {$username}.\n");
} catch (Throwable $error) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "No se pudo actualizar la contraseña: {$error->getMessage()}\n");
    exit(1);
}
