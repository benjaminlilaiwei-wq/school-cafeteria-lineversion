<?php
require_once __DIR__ . '/../auth-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    auth_json(405, ['ok' => false, 'error' => 'この方法では確認できません。']);
}
$user = auth_user();
$linked = false;
if ($user !== null) {
    $status = auth_link_status((string) $user['sub']);
    $linked = !empty($status['linked']);
}
auth_json(200, [
    'ok' => true,
    'loginReady' => auth_login_ready(),
    'csrf' => auth_csrf(),
    'user' => $user ? auth_public_user($user) : null,
    'lineLinked' => $linked,
    'admin' => auth_is_admin(),
]);
