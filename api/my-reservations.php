<?php
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/line-lib.php';

function my_reservation_rows($sub) {
    line_ensure_sales();
    $lineUserId = auth_line_for_sub($sub);
    $rows = [];
    foreach (getAllReservations() as $row) {
        if (auth_reservation_mine($row, $sub, $lineUserId)) {
            $rows[] = $row;
        }
    }
    usort($rows, function ($a, $b) {
        $left = (string) ($a['date'] ?? '') . ' ' . (string) ($a['time'] ?? '');
        $right = (string) ($b['date'] ?? '') . ' ' . (string) ($b['time'] ?? '');
        return strcmp($right, $left);
    });
    return $rows;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $user = auth_require_user();
    $public = [];
    foreach (my_reservation_rows((string) $user['sub']) as $row) {
        $public[] = auth_public_reservation($row);
    }
    auth_json(200, ['ok' => true, 'reservations' => $public]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    auth_json(405, ['ok' => false, 'error' => 'この方法では操作できません。']);
}
auth_require_csrf();
$user = auth_require_user();
$input = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($input) || ($input['action'] ?? '') !== 'cancel') {
    auth_json(400, ['ok' => false, 'error' => '操作を確認できませんでした。']);
}
$result = line_cancel_owned_reservation((string) $user['sub'], (string) ($input['reservationId'] ?? ''));
if (empty($result['ok'])) {
    auth_json((int) ($result['status'] ?? 400), ['ok' => false, 'error' => (string) ($result['message'] ?? 'キャンセルできませんでした。')]);
}
auth_json(200, ['ok' => true, 'message' => '予約をキャンセルしました。']);
