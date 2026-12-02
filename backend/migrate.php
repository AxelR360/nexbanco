<?php

require_once __DIR__ . '/src/Database.php';

try {
    $db = Database::getConnection();
    $column = $db->query("SHOW COLUMNS FROM usuarios LIKE 'password_hash'");
    if (!$column->fetch()) {
        $db->exec('ALTER TABLE usuarios ADD COLUMN password_hash VARCHAR(255) NULL');
        fwrite(STDOUT, "Migración de credenciales aplicada.\n");
    }

    $sessionVersionColumn = $db->query("SHOW COLUMNS FROM usuarios LIKE 'session_version'");
    if (!$sessionVersionColumn->fetch()) {
        $db->exec('ALTER TABLE usuarios ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 0');
        fwrite(STDOUT, "Versión de sesión habilitada.\n");
    }

    $recoveryEmailColumn = $db->query("SHOW COLUMNS FROM usuarios LIKE 'recovery_email'");
    if (!$recoveryEmailColumn->fetch()) {
        $db->exec('ALTER TABLE usuarios ADD COLUMN recovery_email VARCHAR(120) NULL');
        fwrite(STDOUT, "Correo de recuperación habilitado.\n");
    }
    $recoveryEmailIndex = $db->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND INDEX_NAME = 'uq_usuarios_recovery_email'"
    );
    if ((int)$recoveryEmailIndex->fetchColumn() === 0) {
        $db->exec('ALTER TABLE usuarios ADD UNIQUE INDEX uq_usuarios_recovery_email (recovery_email)');
    }

    $roleColumn = $db->query("SHOW COLUMNS FROM usuarios LIKE 'rol'")->fetch();
    if (!$roleColumn || !str_contains($roleColumn['Type'], "'SUPERADMIN'")) {
        $db->exec(
            "ALTER TABLE usuarios MODIFY rol ENUM('ADMIN','ASESOR','CLIENTE','SUPERADMIN') NOT NULL"
        );
        fwrite(STDOUT, "Rol SUPERADMIN habilitado.\n");
    }

    $idempotencyColumn = $db->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'movimientos' AND COLUMN_NAME = 'idempotency_key'"
    );
    if ((int)$idempotencyColumn->fetchColumn() === 0) {
        $db->exec('ALTER TABLE movimientos ADD COLUMN idempotency_key VARCHAR(64) NULL');
    }
    $idempotencyIndex = $db->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'movimientos' AND INDEX_NAME = 'uq_movimientos_idempotency'"
    );
    if ((int)$idempotencyIndex->fetchColumn() === 0) {
        $db->exec('ALTER TABLE movimientos ADD UNIQUE INDEX uq_movimientos_idempotency (id_usuario, idempotency_key)');
    }

    $db->exec(
        'CREATE TABLE IF NOT EXISTS login_attempts (
            client_key CHAR(64) PRIMARY KEY,
            attempts SMALLINT UNSIGNED NOT NULL,
            window_started_at DATETIME NOT NULL,
            INDEX idx_login_attempts_window (window_started_at)
        ) ENGINE=InnoDB'
    );

    $db->exec(
        'CREATE TABLE IF NOT EXISTS account_recovery_tokens (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            id_usuario INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_recovery_user_created (id_usuario, created_at),
            CONSTRAINT fk_recovery_user FOREIGN KEY (id_usuario)
                REFERENCES usuarios(id_usuario) ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB'
    );

    $db->exec(
        "CREATE TABLE IF NOT EXISTS auditoria_cuentas (
            id_auditoria BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            id_usuario_actor INT UNSIGNED NOT NULL,
            id_cuenta INT UNSIGNED NOT NULL,
            accion ENUM('RETIRO_ADMIN','BLOQUEO','DESBLOQUEO','CIERRE') NOT NULL,
            motivo VARCHAR(250) NOT NULL,
            id_movimiento BIGINT UNSIGNED NULL,
            creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_auditoria_cuenta_fecha (id_cuenta, creado_en),
            CONSTRAINT fk_auditoria_usuario FOREIGN KEY (id_usuario_actor)
                REFERENCES usuarios(id_usuario) ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT fk_auditoria_cuenta FOREIGN KEY (id_cuenta)
                REFERENCES cuentas(id_cuenta) ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT fk_auditoria_movimiento FOREIGN KEY (id_movimiento)
                REFERENCES movimientos(id_movimiento) ON UPDATE CASCADE ON DELETE RESTRICT
        ) ENGINE=InnoDB"
    );

    $db->exec(
        'CREATE TABLE IF NOT EXISTS cuentas_eliminadas (
    id_cuenta INT UNSIGNED PRIMARY KEY,
    numero_cuenta VARCHAR(32) NOT NULL,
    id_usuario_actor INT UNSIGNED NOT NULL,
    motivo VARCHAR(250) NOT NULL,
    eliminado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB'
    );

    $transferKeyParameter = $db->query(
        "SELECT COUNT(*) FROM information_schema.PARAMETERS
         WHERE SPECIFIC_SCHEMA = DATABASE()
           AND SPECIFIC_NAME = 'sp_transferir'
           AND PARAMETER_NAME = 'p_idempotency_key'"
    );
    if ((int)$transferKeyParameter->fetchColumn() === 0) {
        $db->exec('DROP PROCEDURE IF EXISTS sp_transferir');
        $db->exec(<<<'SQL'
CREATE PROCEDURE sp_transferir(
  IN p_origen INT UNSIGNED, IN p_destino INT UNSIGNED, IN p_monto DECIMAL(15,2),
  IN p_referencia CHAR(36), IN p_usuario INT UNSIGNED, IN p_desc VARCHAR(150),
  IN p_idempotency_key VARCHAR(64))
BEGIN
  DECLARE v_saldo DECIMAL(15,2); DECLARE v_est_o VARCHAR(10); DECLARE v_est_d VARCHAR(10);
  DECLARE v_mon_o CHAR(3); DECLARE v_mon_d CHAR(3);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  IF p_origen = p_destino THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No se puede transferir a la misma cuenta'; END IF;
  IF p_monto <= 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El monto debe ser mayor que cero'; END IF;

  START TRANSACTION;
  SELECT saldo, estado, moneda INTO v_saldo, v_est_o, v_mon_o FROM cuentas
    WHERE id_cuenta = p_origen FOR UPDATE;
  SELECT estado, moneda INTO v_est_d, v_mon_d FROM cuentas
    WHERE id_cuenta = p_destino FOR UPDATE;

  IF v_est_o <> 'ACTIVA' OR v_est_d <> 'ACTIVA' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cuenta bloqueada o cerrada'; END IF;
  IF v_mon_o <> v_mon_d THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Monedas distintas: sin conversión automática'; END IF;
  IF v_saldo < p_monto THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Saldo insuficiente'; END IF;

  UPDATE cuentas SET saldo = saldo - p_monto WHERE id_cuenta = p_origen;
  UPDATE cuentas SET saldo = saldo + p_monto WHERE id_cuenta = p_destino;
  INSERT INTO movimientos (referencia,tipo,id_cuenta_origen,id_cuenta_destino,monto,moneda,descripcion,estado,id_usuario,idempotency_key)
    VALUES (p_referencia,'TRANSFERENCIA',p_origen,p_destino,p_monto,v_mon_o,p_desc,'COMPLETADO',p_usuario,p_idempotency_key);
  COMMIT;
END
SQL);
    }
    $adminPassword = getenv('BANCO_ADMIN_PASSWORD');
    if (is_string($adminPassword) && $adminPassword !== '') {
        $db->beginTransaction();
        $admin = $db->query(
            "SELECT id_usuario, password_hash, estado FROM usuarios
             WHERE username = 'admin' AND rol = 'ADMIN' FOR UPDATE"
        )->fetch();
        if (!$admin) {
            throw new RuntimeException('No existe el administrador del banco.');
        }
        if (!password_verify($adminPassword, $admin['password_hash'] ?? '') || $admin['estado'] !== 'ACTIVO') {
            $update = $db->prepare("UPDATE usuarios SET password_hash = ?, estado = 'ACTIVO' WHERE id_usuario = ?");
            $update->execute([password_hash($adminPassword, PASSWORD_DEFAULT), $admin['id_usuario']]);
            fwrite(STDOUT, "Administrador sincronizado con la configuración de Render.\n");
        }
        $db->commit();
        fwrite(STDOUT, "Configuración de acceso admin verificada.\n");
    } else {
        fwrite(STDOUT, "Sincronización admin omitida: BANCO_ADMIN_PASSWORD no está definida o está vacía.\n");
    }
    fwrite(STDOUT, "Esquema de credenciales preparado.\n");
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "Error en inicialización: " . $error->getMessage() . "\n");
    fwrite(STDERR, "No se pudo preparar el acceso. Comprueba la conexión a la base de datos y permisos.\n");
    exit(1);
}
