
<?php

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

class Auth {

    private static function sessionCookieName(): string {
        return getenv('BANCO_COOKIE_SECURE') === '1'
            ? '__Host-banco_session'
            : 'banco_session';
    }

    private static function signingKey(): string {
        $key = getenv('BANCO_JWT_SECRET');

        if (!is_string($key) || strlen($key) < 32) {
            throw new RuntimeException(
                'BANCO_JWT_SECRET debe tener al menos 32 caracteres'
            );
        }

        return $key;
    }

    public static function generateToken(
        array $payload,
        int $expirySeconds = 86400
    ): string {
        $payload['iat'] = time();
        $payload['exp'] = time() + $expirySeconds;
        $payload['session_version'] = (int)($payload['session_version'] ?? 0);

        return JWT::encode(
            $payload,
            self::signingKey(),
            'HS256'
        );
    }

    public static function setSessionCookie(
        string $token,
        int $maxAge = 86400
    ): void {
        $secure = getenv('BANCO_COOKIE_SECURE') === '1';

        setcookie(self::sessionCookieName(), $token, [
            'expires' => time() + $maxAge,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $secure ? 'None' : 'Lax',
        ]);
    }

    public static function clearSessionCookie(): void {
        $secure = getenv('BANCO_COOKIE_SECURE') === '1';

        setcookie(self::sessionCookieName(), '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $secure ? 'None' : 'Lax',
        ]);
    }

    public static function getCurrentUser(): ?array {

        $requestHeaders = function_exists('getallheaders')
            ? getallheaders()
            : [];

        $headers = array_change_key_case(
            is_array($requestHeaders) ? $requestHeaders : [],
            CASE_LOWER
        );

        $authorization = $headers['authorization']
            ?? $_SERVER['HTTP_AUTHORIZATION']
            ?? '';

        if (preg_match('/^Bearer\s+(\S+)$/iD', $authorization, $matches)) {
            $token = $matches[1];
        } else {
            $token = $_COOKIE[self::sessionCookieName()] ?? '';

            if (!is_string($token) || $token === '') {
                return null;
            }
        }

        $issuer = rtrim(
            getenv('KEYCLOAK_REALM_URL')
                ?: 'http://keycloak:8080/realms/banco-digital',
            '/'
        );

        $defaultIssuers = $issuer
            . ',http://localhost:8080/realms/banco-digital'
            . ',http://127.0.0.1:8080/realms/banco-digital';

        $issuers = array_map(
            'trim',
            explode(
                ',',
                getenv('KEYCLOAK_ALLOWED_ISSUERS') ?: $defaultIssuers
            )
        );

        $isRS256 = false;

        try {
            $segments = explode('.', $token);

            if (count($segments) !== 3) {
                return null;
            }

            $header = json_decode(
                JWT::urlsafeB64Decode($segments[0]),
                false,
                512,
                JSON_THROW_ON_ERROR
            );

            if (($header->alg ?? null) === 'RS256') {

                $isRS256 = true;

                // Claves públicas configuradas en Render.
                $jwks = getenv('KEYCLOAK_JWKS_JSON');

                // Si no existen claves configuradas,
                // consultar directamente a Keycloak.
                if ($jwks === false || trim($jwks) === '') {

                    $context = stream_context_create([
                        'http' => [
                            'timeout' => 5,
                            'follow_location' => 0
                        ]
                    ]);

                    $jwks = @file_get_contents(
                        $issuer . '/protocol/openid-connect/certs',
                        false,
                        $context
                    );
                }

                if ($jwks === false) {
                    return null;
                }

                // Verificar las claves públicas RS256.
                $keys = JWK::parseKeySet(
                    json_decode(
                        $jwks,
                        true,
                        512,
                        JSON_THROW_ON_ERROR
                    ),
                    'RS256'
                );

                $keys = array_filter(
                    $keys,
                    fn(Key $key) => $key->getAlgorithm() === 'RS256'
                );

                if (!$keys) {
                    return null;
                }

                // Verificar criptográficamente la firma.
                $claims = JWT::decode($token, $keys);

                $allowedClients = [
                    'banco-frontend',
                    'nexobank-digital',
                    'software-central'
                ];

                $clientValid = in_array(
                    $claims->azp ?? null,
                    $allowedClients,
                    true
                );

                // Validar emisor, cliente, audiencia e identidad.
                if (
                    !in_array($claims->iss ?? null, $issuers, true)
                    || !$clientValid
                    || !in_array(
                        'banco-api',
                        (array)($claims->aud ?? []),
                        true
                    )
                    || !is_string($claims->sub ?? null)
                ) {
                    return null;
                }

                $column = 'keycloak_id';
                $identity = $claims->sub;

            } elseif (($header->alg ?? null) === 'HS256') {

                // Autenticación tradicional del Banco.
                $claims = JWT::decode(
                    $token,
                    new Key(self::signingKey(), 'HS256')
                );

                $column = 'id_usuario';
                $identity = $claims->id_usuario ?? null;

            } else {
                return null;
            }

            if (!isset($claims->exp) || !$identity) {
                return null;
            }

        } catch (Throwable $error) {
            return null;
        }

        $db = Database::getConnection();

        if ($isRS256) {

            // Buscar al usuario vinculado con Keycloak.
            $stmt = $db->prepare(
                "SELECT id_usuario, username, rol, id_cliente,
                        keycloak_id, session_version
                 FROM usuarios
                 WHERE keycloak_id = :identity
                 AND estado = 'ACTIVO'
                 LIMIT 1"
            );

            $stmt->execute([
                'identity' => $identity
            ]);

            $user = $stmt->fetch();

        } else {

            $stmt = $db->prepare(
                "SELECT id_usuario, username, rol, id_cliente,
                        session_version
                 FROM usuarios
                 WHERE {$column} = :identity
                 AND estado = 'ACTIVO'"
            );

            $stmt->execute([
                'identity' => $identity
            ]);

            $user = $stmt->fetch();
        }

        if (
            !$user
            || ($user['rol'] === 'CLIENTE' && !$user['id_cliente'])
        ) {
            return null;
        }

        if (
            !$isRS256
            && (int)($claims->session_version ?? 0)
                !== (int)$user['session_version']
        ) {
            return null;
        }

        return $user;
    }

    public static function isValidIntegrationClaims(
        object $claims,
        string $issuer,
        string $clientId,
        string $role,
        string $audience = 'banco-api'
    ): bool {

        $audiences = array_map(
            'strval',
            (array)($claims->aud ?? [])
        );

        $roles = $claims->resource_access->{$clientId}->roles ?? [];

        return ($claims->iss ?? null) === $issuer
            && ($claims->azp ?? null) === $clientId
            && is_string($claims->sub ?? null)
            && isset($claims->exp)
            && in_array($audience, $audiences, true)
            && is_array($roles)
            && in_array($role, $roles, true);
    }

    public static function requireIntegrationRead(
        string $resource
    ): void {

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            Response::error(
                'La integración solo permite consultas GET',
                405
            );
        }

        $issuer = rtrim(
            (string)(getenv('BANCO_INTEGRATION_ISSUER') ?: ''),
            '/'
        );

        if (
            $issuer === ''
            || !filter_var($issuer, FILTER_VALIDATE_URL)
        ) {
            Response::error(
                'La integración central no está configurada',
                503
            );
        }

        $clientId = getenv('BANCO_INTEGRATION_CLIENT_ID')
            ?: 'software-central';

        $role = getenv('BANCO_INTEGRATION_ROLE')
            ?: 'banco-read';

        $requestHeaders = function_exists('getallheaders')
            ? getallheaders()
            : [];

        $headers = array_change_key_case(
            is_array($requestHeaders) ? $requestHeaders : [],
            CASE_LOWER
        );

        $authorization = $headers['authorization']
            ?? $_SERVER['HTTP_AUTHORIZATION']
            ?? '';

        if (
            !is_string($authorization)
            || !preg_match(
                '/^Bearer\s+(\S+)$/iD',
                $authorization,
                $matches
            )
        ) {
            Response::error(
                'Se requiere un token de servicio Bearer',
                401
            );
        }

        $token = $matches[1];
        $segments = explode('.', $token);

        if (count($segments) !== 3) {
            Response::error(
                'Token de integración inválido',
                401
            );
        }

        try {

            $header = json_decode(
                JWT::urlsafeB64Decode($segments[0]),
                false,
                512,
                JSON_THROW_ON_ERROR
            );

        } catch (Throwable $error) {

            Response::error(
                'Token de integración inválido',
                401
            );
        }

        if (($header->alg ?? null) !== 'RS256') {
            Response::error(
                'Algoritmo de token no permitido',
                401
            );
        }

        $context = stream_context_create([
            'http' => [
                'timeout' => 5,
                'follow_location' => 0
            ]
        ]);

        $jwks = @file_get_contents(
            $issuer . '/protocol/openid-connect/certs',
            false,
            $context
        );

        if ($jwks === false) {

            error_log(
                'Central integration JWKS endpoint unavailable'
            );

            Response::error(
                'No se pudo validar el proveedor de identidad central',
                503
            );
        }

        try {

            $keys = JWK::parseKeySet(
                json_decode(
                    $jwks,
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                ),
                'RS256'
            );

            $keys = array_filter(
                $keys,
                fn(Key $key) => $key->getAlgorithm() === 'RS256'
            );

            if (!$keys) {
                throw new RuntimeException(
                    'El JWKS no contiene claves RS256'
                );
            }

        } catch (Throwable $error) {

            error_log(
                'Central integration JWKS response is invalid'
            );

            Response::error(
                'La configuración de claves del proveedor central no es válida',
                503
            );
        }

        try {

            $claims = JWT::decode($token, $keys);

        } catch (Throwable $error) {

            Response::error(
                'Token de integración inválido o expirado',
                401
            );
        }

        if (!self::isValidIntegrationClaims(
            $claims,
            $issuer,
            $clientId,
            $role
        )) {
            Response::error(
                'El cliente no tiene permiso de lectura sobre NexoBank',
                403
            );
        }

        header('Cache-Control: no-store');

        error_log(
            sprintf(
                'Central read API authorized: client=%s resource=%s',
                $clientId,
                $resource
            )
        );
    }

    public static function requireAuth(
        array $allowedRoles = []
    ): array {

        $user = self::getCurrentUser();

        if (!$user) {
            Response::error(
                'No autenticado. Token JWT requerido o expirado.',
                401
            );
        }

        if (
            $allowedRoles
            && !in_array($user['rol'], $allowedRoles, true)
        ) {
            Response::error(
                'Acceso denegado para este rol',
                403
            );
        }

        return $user;
    }
}

