<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, max-age=0');
require_once __DIR__ . '/crowd-learn.php';
require_once __DIR__ . '/auth-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'この方法では登録できません。'], JSON_UNESCAPED_UNICODE);
    exit;
}
auth_require_admin();
auth_require_csrf();
$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => '送信内容を読めませんでした。'], JSON_UNESCAPED_UNICODE);
    exit;
}
$date = (string) ($body['date'] ?? '');
if (!isset($body['attendance']) || !is_numeric($body['attendance'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => '人数を入力してください。'], JSON_UNESCAPED_UNICODE);
    exit;
}
$user = auth_user();
$settings = crowd_settings();
@set_time_limit(90);
$result = crowd_store_actual($date, $body['attendance'], [
    'replace' => !empty($body['replace']),
    'train' => !empty($body['train']),
    'useActuals' => !empty($settings['useActuals']),
    'actor' => is_array($user) ? (string) ($user['sub'] ?? '') : '',
    'actorName' => is_array($user) ? (string) ($user['name'] ?? '') : '',
    'now' => crowd_now_iso(),
]);
if (empty($result['ok'])) {
    $code = ($result['code'] ?? '') === 'exists' ? 409 : 400;
    http_response_code($code);
    echo json_encode([
        'ok' => false,
        'error' => (string) ($result['error'] ?? '保存できませんでした。'),
        'code' => (string) ($result['code'] ?? ''),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
unset($result['doc']);
$result['counts'] = null;
$status = crowd_model_status();
if (!empty($status['ok'])) {
    $result['counts'] = $status['counts'];
    $result['model'] = $status['summary'];
    $result['stale'] = !empty($status['stale']);
}
echo json_encode($result, JSON_UNESCAPED_UNICODE);
