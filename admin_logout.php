<?php

declare(strict_types=1);

require __DIR__ . '/admin_auth.php';
startAdminSession();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !validAdminCsrfToken($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid logout request.');
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => 'Strict',
    ]);
}
session_destroy();
header('Location: admin_login.php', true, 303);
exit;
