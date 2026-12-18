<?php
require_once __DIR__ . '/config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirecionar('index.php');
}
csrf_verificar();

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $paras = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $paras['path'], $paras['domain'] ?? '', (bool) ($paras['secure'] ?? false), (bool) ($paras['httponly'] ?? true));
}
session_destroy();
redirecionar('login.php');
