<?php
require_once __DIR__ . '/../auth-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    auth_json(405, ['ok' => false, 'error' => 'この方法ではログアウトできません。']);
}
auth_require_csrf();
auth_session();
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'] ?: '/',
        'domain' => $params['domain'] ?? '',
        'secure' => (bool) $params['secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
session_destroy();
auth_json(200, ['ok' => true]);
