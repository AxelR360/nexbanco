<?php

class Database {
    private static ?PDO $instance = null;

    public static function getConnection(): PDO {
        if (self::$instance === null) {
            $host = getenv('DB_HOST') ?: 'mysql';
            $port = getenv('DB_PORT') ?: '3306';
            $db   = getenv('DB_NAME') ?: 'banco_digital';
            $user = getenv('DB_USER') ?: 'banco_user';
            $pass = getenv('DB_PASS');
            if (!is_string($pass) || $pass === '') {
                throw new RuntimeException('DB_PASS debe estar configurada');
            }

            $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];

            if (getenv('DB_SSL') === '1') {
                $ca = getenv('DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt';
                if (!is_file($ca) || !is_readable($ca)) {
                    throw new RuntimeException('El certificado CA de MySQL no existe o no se puede leer');
                }
                $options[PDO::MYSQL_ATTR_SSL_CA] = $ca;
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            }

            try {
                self::$instance = new PDO($dsn, $user, $pass, $options);
            } catch (PDOException $e) {
                if (PHP_SAPI === 'cli') {
                    throw $e;
                }
                require_once __DIR__ . '/Response.php';
                Response::error('No se pudo conectar con la base de datos. Intenta de nuevo.', 503);
            }
        }
        return self::$instance;
    }
}
