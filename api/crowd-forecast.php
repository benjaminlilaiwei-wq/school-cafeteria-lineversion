<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, max-age=0');
require_once __DIR__ . '/crowd-learn.php';

function crowd_week_rows() {
    $start = new DateTime('now', new DateTimeZone('Asia/Tokyo'));
    $rows = [];
    for ($i = 0; $i < 7; $i++) {
        $payload = crowd_prediction_payload($start->format('Y-m-d'));
        $saved = is_array($payload['saved'] ?? null) ? $payload['saved'] : null;
        $rows[] = [
            'date' => (string) ($payload['date'] ?? ''),
            'predictionNumber' => $payload['predictionNumber'],
            'closed' => !empty($payload['closed']),
            'congestion' => $payload['congestion'] ?? null,
            'method' => (string) ($payload['method'] ?? ''),
            'model' => $payload['model'] ?? null,
            'confidence' => (string) ($payload['confidence'] ?? ''),
            'predictedAt' => is_array($saved) ? (string) ($saved['predictedAt'] ?? '') : '',
            'reserved' => (int) ($payload['stats']['reserved'] ?? 0),
            'weatherNote' => (string) ($payload['weatherNote'] ?? ''),
        ];
        $start->modify('+1 day');
    }
    return $rows;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
    $view = (string) ($_GET['view'] ?? 'status');
    if ($view === 'week') {
        $status = crowd_model_status();
        echo json_encode([
            'ok' => !empty($status['ok']),
            'days' => !empty($status['ok']) ? crowd_week_rows() : [],
            'status' => $status,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(crowd_model_status(), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'この方法では操作できません。'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/auth-lib.php';
auth_require_admin();
auth_require_csrf();
$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body)) {
    $body = [];
}
$action = (string) ($body['action'] ?? '');
if ($action === 'preference') {
    $preference = (string) ($body['modelPreference'] ?? 'auto');
    if (!crowd_save_model_preference($preference)) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => '設定を保存できませんでした。'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(crowd_model_status(), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action !== 'evaluate') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => '操作を指定してください。'], JSON_UNESCAPED_UNICODE);
    exit;
}
@set_time_limit(90);
$refresh = crowd_refresh_model(!empty($body['force']));
if (empty($refresh['ok'])) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => (string) ($refresh['error'] ?? '比較できませんでした。')], JSON_UNESCAPED_UNICODE);
    exit;
}
$status = crowd_model_status();
$status['skipped'] = !empty($refresh['skipped']);
echo json_encode($status, JSON_UNESCAPED_UNICODE);
