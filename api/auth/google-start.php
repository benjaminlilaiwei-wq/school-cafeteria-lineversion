<?php
require_once __DIR__ . '/../auth-lib.php';

auth_session();
if (!auth_login_ready()) {
    header('Location: ' . auth_front_url('index.html?auth=config'), true, 302);
    exit;
}
$state = bin2hex(random_bytes(16));
$nonce = bin2hex(random_bytes(16));
$_SESSION['oauth'] = [
    'state' => $state,
    'nonce' => $nonce,
    'exp' => time() + 600,
    'next' => auth_safe_next($_GET['next'] ?? 'mypage.html'),
];
$params = [
    'client_id' => auth_client_id(),
    'redirect_uri' => auth_redirect_uri(),
    'response_type' => 'code',
    'scope' => 'openid email profile',
    'state' => $state,
    'nonce' => $nonce,
    'prompt' => 'select_account',
];
header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params), true, 302);
exit;
