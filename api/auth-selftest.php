<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo 'not found';
    exit;
}

require_once __DIR__ . '/auth-lib.php';
define('SALES_DATA_INTERNAL', true);
require_once __DIR__ . '/sales-data.php';

$failed = 0;
function check($label, $condition) {
    global $failed;
    if ($condition) {
        echo "ok  " . $label . PHP_EOL;
        return;
    }
    $failed++;
    echo "ng  " . $label . PHP_EOL;
}

check('code', auth_normalize_code('ab23-cd45') === 'AB23CD45');
check('code spaces', auth_normalize_code(' AB23 CD45 ') === 'AB23CD45');
check('not code', auth_normalize_code('こんにちは') === null);
check('short code', auth_normalize_code('AB12') === null);
check('next page', auth_safe_next('book.html') === 'book.html');
check('reject external', auth_safe_next('https://example.com') === 'mypage.html');
check('same owner sub', auth_same_owner(['googleSub' => '111', 'lineUserId' => ''], '111', 'L2'));
check('different sub', !auth_same_owner(['googleSub' => '111', 'name' => '田中'], '222', ''));
check('same line', auth_same_owner(['lineUserId' => 'Uabc'], '', 'Uabc'));
check('name is not owner', !auth_same_owner(['name' => '田中'], '', ''));

$now = time();
$good = [
    'iss' => 'https://accounts.google.com',
    'aud' => 'client',
    'exp' => $now + 600,
    'iat' => $now,
    'nonce' => 'nonce-value',
    'sub' => '1234567890',
];
check('claims ok', auth_claims_error($good, 'client', 'nonce-value', $now) === '');
check('bad iss', auth_claims_error(array_merge($good, ['iss' => 'https://evil.example']), 'client', 'nonce-value', $now) === 'iss');
check('bad aud', auth_claims_error($good, 'other', 'nonce-value', $now) === 'aud');
check('expired', auth_claims_error(array_merge($good, ['exp' => $now - 1000]), 'client', 'nonce-value', $now) === 'exp');
check('bad nonce', auth_claims_error($good, 'client', 'other-nonce', $now) === 'nonce');

$public = sales_public_snapshot([
    '2026-12-09' => [
        'reservations' => 2,
        'people' => 1,
        'menuSales' => ['カレー' => 1],
        'reservationList' => [['name' => '田中', 'googleSub' => 'secret-sub']],
    ],
]);
check('snapshot keeps count', ($public['2026-12-09']['reservations'] ?? 0) === 2);
check('snapshot hides names', !isset($public['2026-12-09']['reservationList']));

if (function_exists('openssl_pkey_new')) {
    $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    if ($key) {
        $details = openssl_pkey_get_details($key);
        $n = rtrim(strtr(base64_encode($details['rsa']['n']), '+/', '-_'), '=');
        $e = rtrim(strtr(base64_encode($details['rsa']['e']), '+/', '-_'), '=');
        $pem = auth_jwk_to_pem($n, $e);
        $public = openssl_pkey_get_public($pem);
        $data = 'olimeal-signature';
        $signature = '';
        openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256);
        $verified = $public ? openssl_verify($data, $signature, $public, OPENSSL_ALGO_SHA256) : 0;
        check('jwk pem verifies', $verified === 1);
    } else {
        echo "skip openssl key generation\n";
    }
} else {
    echo "skip openssl\n";
}

if ($failed > 0) {
    echo $failed . " failed\n";
    exit(1);
}
echo "all passed\n";
