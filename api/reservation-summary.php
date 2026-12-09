<?php
define('SALES_DATA_INTERNAL', true);
require_once __DIR__ . '/sales-data.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'この方法では確認できません。'], JSON_UNESCAPED_UNICODE);
    exit;
}
$date = (string) ($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $date = date('Y-m-d');
}
$counts = [];
$total = 0;
foreach (getAllReservations() as $row) {
    if (!is_array($row) || (string) ($row['date'] ?? '') !== $date) {
        continue;
    }
    $food = trim((string) ($row['food'] ?? ''));
    if ($food === '') {
        $food = '（未設定）';
    }
    $people = (int) ($row['people'] ?? 1);
    if ($people < 1) {
        $people = 1;
    }
    if (!isset($counts[$food])) {
        $counts[$food] = 0;
    }
    $counts[$food] += $people;
    $total += $people;
}
echo json_encode(['ok' => true, 'date' => $date, 'counts' => $counts, 'total' => $total], JSON_UNESCAPED_UNICODE);
