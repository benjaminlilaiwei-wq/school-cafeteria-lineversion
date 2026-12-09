<?php
require_once __DIR__ . '/auth-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    auth_json(405, ['ok' => false, 'error' => 'この方法では確認できません。']);
}
$user = auth_require_user();
$result = auth_link_status((string) $user['sub']);
if (empty($result['ok'])) {
    auth_json(503, $result);
}
auth_json(200, $result);
