<?php

require_once __DIR__ . '/../src/Router.php';
require_once __DIR__ . '/../src/LocalCredentials.php';
require_once __DIR__ . '/../src/Auth.php';

$cases = [
    '0' => null,
    '-1' => null,
    '1.234' => null,
    '10' => '10.00',
    '10.5' => '10.50',
];

foreach ($cases as $input => $expected) {
    $actual = Router::getDecimalAmount($input);
    if ($actual !== $expected) {
        fwrite(STDERR, "Monto inválido: {$input}\n");
        exit(1);
    }
}

$passwordCases = [
    str_repeat('a', 11) => false,
    str_repeat('a', 12) => true,
    str_repeat('a', 73) => false,
    str_repeat('ñ', 12) => true,
    str_repeat('😀', 4) => false,
];

foreach ($passwordCases as $password => $expected) {
    if (LocalCredentials::validPassword($password) !== $expected) {
        fwrite(STDERR, "Política de contraseña inválida para longitud Unicode.\n");
        exit(1);
    }
}

$nulPassword = str_repeat('a', 11) . "\0";
if (LocalCredentials::validPassword($nulPassword)) {
    fwrite(STDERR, "La contraseña no debe aceptar bytes NUL.\n");
    exit(1);
}

$uuid = Router::randomUuid();
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $uuid)) {
    fwrite(STDERR, "UUID inválido\n");
    exit(1);
}

$integrationClaims = (object)[
    'iss' => 'https://sso.example.test/realms/central',
    'azp' => 'software-central',
    'sub' => 'service-account-id',
    'exp' => time() + 300,
    'aud' => ['account', 'banco-api'],
    'resource_access' => (object)[
        'software-central' => (object)['roles' => ['banco-read']],
    ],
];
$expectedIntegrationClaims = [
    'https://sso.example.test/realms/central',
    'software-central',
    'banco-read',
];
if (!Auth::isValidIntegrationClaims($integrationClaims, ...$expectedIntegrationClaims)) {
    fwrite(STDERR, "Debe aceptar un token de servicio con audience y rol de solo lectura.\n");
    exit(1);
}
$integrationClaims->azp = 'otro-cliente';
if (Auth::isValidIntegrationClaims($integrationClaims, ...$expectedIntegrationClaims)) {
    fwrite(STDERR, "No debe aceptar un cliente de integración distinto.\n");
    exit(1);
}
$integrationClaims->azp = 'software-central';
$integrationClaims->resource_access->{'software-central'}->roles = ['banco-write'];
if (Auth::isValidIntegrationClaims($integrationClaims, ...$expectedIntegrationClaims)) {
    fwrite(STDERR, "No debe aceptar un token sin el rol de lectura.\n");
    exit(1);
}
$integrationClaims->resource_access->{'software-central'}->roles = ['banco-read'];
$integrationClaims->aud = ['account'];
if (Auth::isValidIntegrationClaims($integrationClaims, ...$expectedIntegrationClaims)) {
    fwrite(STDERR, "No debe aceptar un token sin la audiencia de la API bancaria.\n");
    exit(1);
}
$integrationClaims->aud = ['banco-api'];
$integrationClaims->iss = 'https://otro.example.test/realms/central';
if (Auth::isValidIntegrationClaims($integrationClaims, ...$expectedIntegrationClaims)) {
    fwrite(STDERR, "No debe aceptar un issuer distinto al configurado.\n");
    exit(1);
}
$integrationClaims->iss = $expectedIntegrationClaims[0];
unset($integrationClaims->exp);
if (Auth::isValidIntegrationClaims($integrationClaims, ...$expectedIntegrationClaims)) {
    fwrite(STDERR, "No debe aceptar un token sin vencimiento.\n");
    exit(1);
}

fwrite(STDOUT, "Router tests passed\n");
