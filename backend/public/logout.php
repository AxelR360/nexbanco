<?php
require_once __DIR__ . '/../src/Auth.php';
Auth::clearSessionCookie();
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$_SESSION = [];
session_destroy();
header('Location: /');
exit;
