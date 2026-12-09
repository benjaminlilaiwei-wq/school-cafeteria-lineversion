<?php
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/line-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    auth_json(405, ['ok' => false, 'error' => 'この方法では確認できません。']);
}
auth_session();
$now = time();
$bucket = $_SESSION['lookup'] ?? ['count' => 0, 'until' => 0];
if (!is_array($bucket) || (int) ($bucket['until'] ?? 0) < $now) {
    $bucket = ['count' => 0, 'until' => $now + 600];
}
$bucket['count'] = (int) $bucket['count'] + 1;
$_SESSION['lookup'] = $bucket;
if ($bucket['count'] > 15) {
    auth_json(429, ['ok' => false, 'error' => '確認の回数が多すぎます。10分ほど待ってから、もう一度お試しください。']);
}
$input = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($input)) {
    auth_json(400, ['ok' => false, 'error' => '名前と予約番号を入力してください。']);
}
$name = trim((string) ($input['name'] ?? ''));
$number = (int) ($input['reservationNumber'] ?? 0);
if ($name === '' || $number < 1 || $number > 999) {
    auth_json(400, ['ok' => false, 'error' => '名前と、1から999の予約番号を入力してください。']);
}
line_ensure_sales();
$user = auth_user();
$sub = $user ? (string) $user['sub'] : '';
$lineUserId = $sub !== '' ? auth_line_for_sub($sub) : '';
$found = null;
foreach (getAllReservations() as $row) {
    if (!is_array($row)) {
        continue;
    }
    if (trim((string) ($row['name'] ?? '')) !== $name) {
        continue;
    }
    if ((int) ($row['reservationNumber'] ?? 0) !== $number) {
        continue;
    }
    $rowSub = trim((string) ($row['googleSub'] ?? ''));
    $rowLine = trim((string) ($row['lineUserId'] ?? ''));
    $owned = $rowSub !== '' || $rowLine !== '';
    if ($owned) {
        if ($sub !== '' && auth_same_owner($row, $sub, $lineUserId)) {
            $found = $row;
            break;
        }
        continue;
    }
    $found = $row;
    break;
}
if ($found === null) {
    auth_json(200, [
        'ok' => true,
        'found' => false,
        'message' => '予約が見つかりませんでした。Googleでログインしている予約は、マイページに出ます。ログインする前の予約は、予約したときの名前と番号を入れてください。',
    ]);
}
auth_json(200, ['ok' => true, 'found' => true, 'reservation' => auth_public_reservation($found)]);
