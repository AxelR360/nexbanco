<?php

class LoginRateLimiter {
    private const MAX_ATTEMPTS = 5;

    private static function clientKey(string $username): string {
        $address = $_SERVER['REMOTE_ADDR'] ?? '';
        $client = $address !== '' ? $address : 'unknown-client';
        return hash('sha256', $client . "\0" . strtolower(trim($username)));
    }

    public static function assertAllowed(PDO $db, string $username): void {
        $db->exec(
            'DELETE FROM login_attempts
             WHERE window_started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)
             ORDER BY window_started_at LIMIT 1000'
        );
        $key = self::clientKey($username);
        $stmt = $db->prepare(
            'SELECT attempts, window_started_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) AS active
             FROM login_attempts WHERE client_key = ?'
        );
        $stmt->execute([$key]);
        $attempt = $stmt->fetch();
        if ($attempt && (int)$attempt['active'] === 1 && (int)$attempt['attempts'] >= self::MAX_ATTEMPTS) {
            header('Retry-After: 900');
            Response::error('Demasiados intentos. Espera 15 minutos antes de volver a intentar.', 429);
        }
    }

    public static function recordFailure(PDO $db, string $username): void {
        $stmt = $db->prepare(
            'INSERT INTO login_attempts (client_key, attempts, window_started_at)
             VALUES (?, 1, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                 attempts = IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE), 1, attempts + 1),
                 window_started_at = IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE), UTC_TIMESTAMP(), window_started_at)'
        );
        $stmt->execute([self::clientKey($username)]);
    }

    public static function clear(PDO $db, string $username): void {
        $stmt = $db->prepare('DELETE FROM login_attempts WHERE client_key = ?');
        $stmt->execute([self::clientKey($username)]);
    }
}
