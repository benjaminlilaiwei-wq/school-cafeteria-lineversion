<?php
require_once __DIR__ . '/../auth-lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    auth_json(405, ['ok' => false, 'error' => 'この方法では確認できません。']);
}
$uri = auth_redirect_uri();
auth_json(200, [
    'ok' => $uri !== '',
    'redirectUri' => $uri,
    'fixed' => auth_redirect_is_fixed(),
    'javascriptOrigins' => 'このログイン方式では登録しません。',
    'note' => $uri === ''
        ? 'リダイレクトURIを決められません。APP_BASE_URL を設定してください。'
        : 'この redirectUri を、Google Cloud Console の Authorized redirect URIs にそのまま貼ってください。',
]);
