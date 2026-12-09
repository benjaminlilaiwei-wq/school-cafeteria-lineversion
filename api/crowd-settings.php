<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, max-age=0');
require_once __DIR__ . '/crowd-predict.php';

function crowd_usage_summary() {
    $eligible = 0;
    $excluded = 0;
    foreach (crowd_load_records() as $row) {
        if (crowd_is_trainable($row)) {
            $eligible++;
        } else {
            $excluded++;
        }
    }
    $sales = crowd_read_json(crowd_data_dir() . '/sales-data.json', []);
    $salesEligible = 0;
    $salesExcluded = 0;
    foreach ($sales as $date => $day) {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_array($day)) {
            continue;
        }
        if (!empty($day['useForPrediction'])) {
            $salesEligible++;
        } else {
            $salesExcluded++;
        }
    }
    $settings = crowd_settings();
    $readError = ($eligible + $excluded) === 0 ? cafeteria_last_error() : '';
    return [
        'ok' => $readError === '',
        'error' => $readError,
        'useActuals' => !empty($settings['useActuals']),
        'updatedAt' => (string) ($settings['updatedAt'] ?? ''),
        'attendanceEligible' => $eligible,
        'attendanceExcluded' => $excluded,
        'salesEligible' => $salesEligible,
        'salesExcluded' => $salesExcluded,
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    echo json_encode(crowd_usage_summary(), JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body) || !array_key_exists('useActuals', $body)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'useActuals が必要です'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!crowd_save_settings(!empty($body['useActuals']))) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => '保存できませんでした'], JSON_UNESCAPED_UNICODE);
    exit;
}
echo json_encode(crowd_usage_summary(), JSON_UNESCAPED_UNICODE);
