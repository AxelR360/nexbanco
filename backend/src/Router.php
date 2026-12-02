<?php

class Router {
    private array $routes = [];

    public function add(string $method, string $path, callable $handler): void {
        $pattern = preg_replace('/\{([a-zA-Z0-9_]+)\}/', '(?P<$1>[^/]+)', $path);
        $pattern = '#^' . $pattern . '$#';
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'handler' => $handler
        ];
    }

    public function get(string $path, callable $handler): void { $this->add('GET', $path, $handler); }
    public function post(string $path, callable $handler): void { $this->add('POST', $path, $handler); }
    public function patch(string $path, callable $handler): void { $this->add('PATCH', $path, $handler); }
    public function put(string $path, callable $handler): void { $this->add('PUT', $path, $handler); }
    public function delete(string $path, callable $handler): void { $this->add('DELETE', $path, $handler); }

    public function dispatch(): void {
        $requestMethod = $_SERVER['REQUEST_METHOD'];
        
        // Manejar preflight OPTIONS de CORS si es necesario
        if ($requestMethod === 'OPTIONS') {
            header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
            header('Access-Control-Allow-Headers: Authorization, Content-Type');
            http_response_code(204);
            exit;
        }

        $uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        
        // Quitar trailing slash salvo si es la raíz
        if ($uri !== '/' && str_ends_with($uri, '/')) {
            $uri = rtrim($uri, '/');
        }

        foreach ($this->routes as $route) {
            if ($route['method'] === $requestMethod && preg_match($route['pattern'], $uri, $matches)) {
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
                call_user_func($route['handler'], $params);
                return;
            }
        }

        Response::error("Ruta no encontrada: {$requestMethod} {$uri}", 404);
    }

    public static function getJsonBody(): array {
        $raw = file_get_contents('php://input');
        if (empty($raw)) {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    public static function getDecimalAmount($value): ?string {
        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            return null;
        }
        $amount = trim((string)$value);
        if (!preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/D', $amount)) {
            return null;
        }
        if (!str_contains($amount, '.')) {
            $amount .= '.00';
        } elseif (strlen(substr($amount, strpos($amount, '.') + 1)) === 1) {
            $amount .= '0';
        }
        [$whole, $fraction] = explode('.', $amount, 2);
        if ($whole === '0' && $fraction === '00') {
            return null;
        }
        if (strlen($whole) > 13 || (strlen($whole) === 13 && strcmp($whole . $fraction, '999999999999999') > 0)) {
            return null;
        }
        return $amount;
    }

    public static function randomUuid(): string {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    public static function getIdempotencyKey(): ?string {
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $headers = array_change_key_case(is_array($headers) ? $headers : [], CASE_LOWER);
        $key = $headers['idempotency-key'] ?? $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9._:-]{8,64}$/D', $key)) {
            return null;
        }
        return $key;
    }
}
