<?php
ob_start();
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Si la peticiÃ³n es para la API REST en JSON
if (str_starts_with($uri, '/api/')) {
    $allowedOrigins = array_filter(array_map(
        'trim',
        explode(',', getenv('BANCO_CORS_ORIGINS') ?: 'http://localhost,http://127.0.0.1')
    ));
    $renderUrl = getenv('RENDER_EXTERNAL_URL');
    if ($renderUrl) {
        $allowedOrigins[] = $renderUrl;
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowedRequestOrigin = $origin === '' || in_array($origin, $allowedOrigins, true);
    if (in_array($origin, $allowedOrigins, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Credentials: true');
    }
    header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
    header("Access-Control-Allow-Headers: Origin, X-Requested-With, Content-Type, Accept, Authorization, Idempotency-Key");

    if (!$allowedRequestOrigin && in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        http_response_code(403);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        if (!$allowedRequestOrigin) {
            http_response_code(403);
            exit;
        }
        http_response_code(200);
        exit;
    }

    require_once __DIR__ . '/../vendor/autoload.php';

    require_once __DIR__ . '/../src/Response.php';
    require_once __DIR__ . '/../src/Database.php';
    require_once __DIR__ . '/../src/Auth.php';
    require_once __DIR__ . '/../src/Router.php';
    require_once __DIR__ . '/../src/LoginRateLimiter.php';
    require_once __DIR__ . '/../src/AccountRecoveryMailer.php';
    require_once __DIR__ . '/../src/Controllers/AuthController.php';
    require_once __DIR__ . '/../src/Controllers/ClienteController.php';
    require_once __DIR__ . '/../src/Controllers/CuentaController.php';
    require_once __DIR__ . '/../src/Controllers/MovimientoController.php';
    require_once __DIR__ . '/../src/Controllers/PrestamoController.php';
    require_once __DIR__ . '/../src/Controllers/TarjetaController.php';
    require_once __DIR__ . '/../src/Controllers/IntegracionController.php';

    require_once __DIR__ . '/../src/Controllers/AdministracionController.php';
    $router = new Router();
    $router->get('/api/v1/integracion/resumen', [IntegracionController::class, 'resumen']);
    $router->get('/api/v1/integracion/clientes', [IntegracionController::class, 'clientes']);
    $router->get('/api/v1/integracion/cuentas', [IntegracionController::class, 'cuentas']);
    $router->get('/api/v1/integracion/movimientos', [IntegracionController::class, 'movimientos']);
    $router->get('/api/v1/integracion/prestamos', [IntegracionController::class, 'prestamos']);
    $router->get('/api/v1/integracion/tarjetas', [IntegracionController::class, 'tarjetas']);
    $router->patch('/api/v1/clientes/{id}', [AdministracionController::class, 'actualizarCliente']);
    $router->get('/api/v1/reportes', [AdministracionController::class, 'reportes']);
    $router->get('/api/v1/usuarios', [AdministracionController::class, 'usuarios']);
    $router->post('/api/v1/usuarios', [AdministracionController::class, 'vincularUsuario']);
    $router->patch('/api/v1/usuarios/{id}/rol', [AdministracionController::class, 'actualizarRolUsuario']);
    $router->get('/api/v1/administracion/cuentas', [AdministracionController::class, 'cuentasAdministracion']);
    $router->delete('/api/v1/administracion/cuentas/{id}', [AdministracionController::class, 'eliminarCuenta']);
    $router->patch('/api/v1/administracion/cuentas/{id}/estado', [AdministracionController::class, 'actualizarEstadoCuenta']);
    $router->get('/api/v1/administracion/cuentas/{id}/auditoria', [AdministracionController::class, 'auditoriaCuenta']);
    $router->post('/api/v1/auth/login',    [AuthController::class, 'login']);
    $router->post('/api/v1/auth/registro', [AuthController::class, 'registro']);
    $router->post('/api/v1/auth/recovery/username', [AuthController::class, 'requestUsernameReminder']);
    $router->post('/api/v1/auth/recovery/password', [AuthController::class, 'requestPasswordReset']);
    $router->post('/api/v1/auth/recovery/password/reset', [AuthController::class, 'completePasswordReset']);
    $router->post('/api/v1/auth/password/change', [AuthController::class, 'changePassword']);
    $router->get('/api/v1/auth/me',        [AuthController::class, 'me']);
    $router->post('/api/v1/auth/sso',      [AuthController::class, 'sso']);
    $router->post('/api/v1/auth/logout',   [AuthController::class, 'logout']);
    $router->get('/api/v1/clientes',       [ClienteController::class, 'index']);
    $router->post('/api/v1/clientes',      [ClienteController::class, 'create']);
    $router->get('/api/v1/clientes/cedula/{cedula}/cuentas', [CuentaController::class, 'porCedula']);
    $router->get('/api/v1/clientes/{id}',  [ClienteController::class, 'show']);
    $router->get('/api/v1/cuentas/mias',   [CuentaController::class, 'mias']);
    $router->post('/api/v1/cuentas',       [CuentaController::class, 'create']);
    $router->get('/api/v1/cuentas/{id}',   [CuentaController::class, 'show']);
    $router->post('/api/v1/movimientos/transferencia', [MovimientoController::class, 'transferencia']);
    $router->post('/api/v1/movimientos/deposito',      [MovimientoController::class, 'deposito']);
    $router->post('/api/v1/movimientos/retiro',        [MovimientoController::class, 'retiro']);
    $router->get('/api/v1/cuentas/{id}/movimientos',   [MovimientoController::class, 'porCuenta']);
    $router->get('/api/v1/prestamos',               [PrestamoController::class, 'index']);
    $router->post('/api/v1/prestamos',              [PrestamoController::class, 'create']);
    $router->patch('/api/v1/prestamos/{id}/estado', [PrestamoController::class, 'updateEstado']);
    $router->post('/api/v1/tarjetas/solicitudes/credito', [TarjetaController::class, 'solicitarCredito']);
    $router->get('/api/v1/tarjetas/mias',           [TarjetaController::class, 'mias']);
    $router->patch('/api/v1/tarjetas/{id}/estado',  [TarjetaController::class, 'updateEstado']);

    try {
        $router->dispatch();
    } catch (Throwable $error) {
        error_log((string)$error);
        Response::error('Error interno del servidor', 500);
    }
    exit;
}

// Enrutamiento de la aplicaciÃ³n web en PHP puro
if ($uri === '/logout.php' || $uri === '/logout') {
    require __DIR__ . '/logout.php';
    exit;
}

if ($uri === '/login.php' || $uri === '/login') {
    require __DIR__ . '/login.php';
    exit;
}

// Ruta principal ('/' o '/index.php'): Si no estÃ¡ logueado, va a login.php; si estÃ¡ logueado, va a dashboard.php
if (empty($_SESSION['user'])) {
    require __DIR__ . '/login.php';
    exit;
} else {
    require __DIR__ . '/dashboard.php';
    exit;
}
