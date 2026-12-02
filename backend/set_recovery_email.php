<?php

require_once __DIR__ . '/src/Database.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este comando solo se puede ejecutar desde la consola.\n");
    exit(1);
}

fwrite(STDOUT, "Usuario local: ");
$username = trim((string)fgets(STDIN));
fwrite(STDOUT, "Correo de recuperación verificado: ");
$email = strtolower(trim((string)fgets(STDIN)));

if ($username === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) {
    fwrite(STDERR, "El usuario y un correo válido son obligatorios.\n");
    exit(1);
}

try {
    $db = Database::getConnection();
    $userQuery = $db->prepare(
        "SELECT id_usuario, id_cliente FROM usuarios
         WHERE username = ? AND estado = 'ACTIVO'"
    );
    $userQuery->execute([$username]);
    $user = $userQuery->fetch();
    if (!$user) {
        throw new RuntimeException('No existe una cuenta activa con ese usuario.');
    }
    if ($user['id_cliente'] !== null) {
        throw new RuntimeException('Las cuentas de cliente usan el correo guardado en su perfil.');
    }

    $clientEmail = $db->prepare(
        'SELECT id_cliente FROM clientes WHERE LOWER(correo) = LOWER(?)'
    );
    $clientEmail->execute([$email]);
    $matchingClientId = $clientEmail->fetchColumn();
    if ($matchingClientId !== false && (int)$matchingClientId !== (int)$user['id_cliente']) {
        throw new RuntimeException('Ese correo ya está asociado a otro perfil de cliente.');
    }

    $otherUser = $db->prepare(
        'SELECT id_usuario FROM usuarios
         WHERE LOWER(recovery_email) = LOWER(?) AND id_usuario <> ?'
    );
    $otherUser->execute([$email, $user['id_usuario']]);
    if ($otherUser->fetch()) {
        throw new RuntimeException('Ese correo ya está asociado a otro usuario.');
    }

    $update = $db->prepare('UPDATE usuarios SET recovery_email = ? WHERE id_usuario = ?');
    $update->execute([$email, $user['id_usuario']]);
    fwrite(STDOUT, "Correo de recuperación guardado para {$username}.\n");
} catch (Throwable $error) {
    fwrite(STDERR, "No se pudo guardar el correo de recuperación: {$error->getMessage()}\n");
    exit(1);
}
