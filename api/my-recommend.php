<?php
ini_set('display_errors', '0');
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/recommend-lib.php';

function my_linked_user($sub) {
    $lineUserId = auth_line_for_sub($sub);
    if ($lineUserId === '') {
        return null;
    }
    foreach (line_users() as $id => $user) {
        if ((string) $id === $lineUserId && is_array($user)) {
            $user['userId'] = $lineUserId;
            return $user;
        }
    }
    return null;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    @set_time_limit(40);
    $user = auth_require_user();
    $lineUserId = auth_line_for_sub((string) $user['sub']);
    if ($lineUserId === '') {
        auth_json(200, [
            'ok' => true,
            'linked' => false,
            'message' => 'LINEと連携すると、あなたに合った定食をおすすめできます。',
            'preferences' => null,
            'cards' => [],
        ]);
    }
    $linked = my_linked_user((string) $user['sub']);
    if (!is_array($linked)) {
        auth_json(200, [
            'ok' => true,
            'linked' => true,
            'message' => 'LINEの登録情報を読み込めませんでした。時間をおいて、もう一度開いてください。',
            'preferences' => null,
            'cards' => [],
        ]);
    }
    $payload = recommend_payload($linked);
    $payload['linked'] = true;
    $prefs = line_survey_public($linked);
    foreach (['groups', 'favoriteChoices', 'favoriteAliases', 'styleChoices', 'timeChoices', 'avoidChoices', 'allergyChoices', 'addUrl'] as $key) {
        unset($prefs[$key]);
    }
    $payload['preferences'] = $prefs;
    auth_json(200, $payload);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    auth_json(405, ['ok' => false, 'error' => 'この方法では送れません。']);
}
auth_require_csrf();
$account = auth_require_user();
$linked = my_linked_user((string) $account['sub']);
if (!is_array($linked)) {
    auth_json(403, ['ok' => false, 'error' => 'LINEと連携すると、おすすめを評価できます。']);
}
$input = json_decode((string) file_get_contents('php://input'), true);
$result = recommend_store_vote($linked, is_array($input) ? $input : []);
if (empty($result['ok'])) {
    auth_json((int) ($result['status'] ?? 400), ['ok' => false, 'error' => (string) ($result['error'] ?? '保存できませんでした。')]);
}
unset($result['status']);
auth_json(200, $result);
