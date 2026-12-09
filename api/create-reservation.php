<?php
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/line-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    auth_json(405, ['ok' => false, 'error' => 'この方法では予約できません。']);
}
auth_require_csrf();
$user = auth_require_user();
$raw = file_get_contents('php://input');
$input = json_decode(is_string($raw) ? $raw : '', true);
if (!is_array($input)) {
    auth_json(400, ['ok' => false, 'error' => '予約内容を読み取れませんでした。もう一度入力してください。']);
}
$name = trim(preg_replace('/\s+/u', ' ', (string) ($input['name'] ?? '')));
$name = str_replace(["\r", "\n", "\t"], '', $name);
if (function_exists('mb_strlen') && (mb_strlen($name) < 1 || mb_strlen($name) > 40)) {
    auth_json(400, ['ok' => false, 'error' => 'お名前を40文字以内で入力してください。']);
}
if (!function_exists('mb_strlen') && ($name === '' || strlen($name) > 120)) {
    auth_json(400, ['ok' => false, 'error' => 'お名前を入力してください。']);
}
$food = trim((string) ($input['food'] ?? ''));
$date = trim((string) ($input['date'] ?? ''));
$foodLength = function_exists('mb_strlen') ? mb_strlen($food) : strlen($food);
if ($food === '' || $foodLength > 80) {
    auth_json(400, ['ok' => false, 'error' => 'メニューを選び直してください。']);
}
$sub = (string) $user['sub'];
$made = line_create_reservation($name, $food, $date, [
    'googleSub' => $sub,
    'lineUserId' => auth_line_for_sub($sub),
    'source' => 'web',
]);
if (empty($made['ok'])) {
    auth_json(400, ['ok' => false, 'error' => (string) ($made['message'] ?? '予約を保存できませんでした。もう一度お試しください。')]);
}
auth_json(200, [
    'ok' => true,
    'reservation' => [
        'name' => (string) ($made['name'] ?? $name),
        'food' => (string) ($made['food'] ?? $food),
        'date' => (string) ($made['date'] ?? $date),
        'time' => (string) ($made['time'] ?? ''),
        'people' => 1,
        'reservationNumber' => (int) ($made['number'] ?? 0),
        'reservationNumberText' => sprintf('%03d', (int) ($made['number'] ?? 0)),
    ],
]);
