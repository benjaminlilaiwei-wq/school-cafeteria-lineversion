<?php
require_once __DIR__ . '/auth-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    auth_json(405, ['ok' => false, 'error' => 'この方法では発行できません。']);
}
auth_require_csrf();
$user = auth_require_user();
$result = auth_issue_link_code((string) $user['sub']);
if (empty($result['ok'])) {
    $status = (int) ($result['status'] ?? 400);
    unset($result['status']);
    auth_json($status, $result);
}
auth_json(200, $result);
