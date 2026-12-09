<?php
require_once __DIR__ . '/env.php';
require_once __DIR__ . '/supabase-store.php';

function auth_https() {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    return $proto === 'https';
}

function auth_session() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('OLIMEAL_SESS');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => auth_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

function auth_csrf() {
    auth_session();
    $token = (string) ($_SESSION['csrf'] ?? '');
    if ($token === '' || strlen($token) < 32) {
        $token = bin2hex(random_bytes(32));
        $_SESSION['csrf'] = $token;
    }
    return $token;
}

function auth_csrf_ok() {
    auth_session();
    $sent = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $saved = (string) ($_SESSION['csrf'] ?? '');
    if ($sent === '' || $saved === '' || strlen($sent) !== strlen($saved)) {
        return false;
    }
    return hash_equals($saved, $sent);
}

function auth_user() {
    auth_session();
    $user = $_SESSION['user'] ?? null;
    if (!is_array($user) || trim((string) ($user['sub'] ?? '')) === '') {
        return null;
    }
    return $user;
}

function auth_require_user() {
    $user = auth_user();
    if ($user === null) {
        auth_json(401, ['ok' => false, 'error' => 'ログインの有効期限が切れました。もう一度Googleでログインしてください。', 'code' => 'login_required']);
    }
    return $user;
}

function auth_require_csrf() {
    if (!auth_csrf_ok()) {
        auth_json(403, ['ok' => false, 'error' => 'ページを開き直してから、もう一度押してください。', 'code' => 'csrf']);
    }
}

function auth_json($status, $payload) {
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function auth_admin_subs() {
    $raw = app_env('ADMIN_GOOGLE_SUBS');
    if ($raw === '') {
        return [];
    }
    $parts = preg_split('/[\s,]+/', $raw);
    $subs = [];
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part !== '' && auth_valid_sub($part)) {
            $subs[] = $part;
        }
    }
    return $subs;
}

function auth_is_admin() {
    $user = auth_user();
    if ($user === null) {
        return false;
    }
    $sub = (string) $user['sub'];
    foreach (auth_admin_subs() as $allowed) {
        if (hash_equals($allowed, $sub)) {
            return true;
        }
    }
    return false;
}

function auth_require_admin() {
    if (!auth_is_admin()) {
        auth_json(403, [
            'ok' => false,
            'error' => '管理者のGoogleアカウントでログインしてください。許可されたアカウントは、サーバーの環境変数で登録します。',
            'code' => 'admin_required',
        ]);
    }
}

function auth_front_url($page) {
    $page = ltrim((string) $page, '/');
    $base = rtrim(app_env('APP_BASE_URL'), '/');
    if ($base === '') {
        $base = auth_request_base();
    }
    if ($base === '') {
        return $page;
    }
    return $base . '/' . $page;
}

function auth_request_base() {
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '' || preg_match('/[\s\/\\\\]/', $host)) {
        return '';
    }
    return (auth_https() ? 'https' : 'http') . '://' . $host;
}

function auth_redirect_uri() {
    $fixed = app_env('GOOGLE_REDIRECT_URI');
    if ($fixed !== '') {
        return $fixed;
    }
    $base = app_env('APP_BASE_URL');
    if ($base !== '') {
        return rtrim($base, '/') . '/api/auth/google-callback.php';
    }
    $base = auth_request_base();
    return $base === '' ? '' : $base . '/api/auth/google-callback.php';
}

function auth_redirect_is_fixed() {
    return app_env('GOOGLE_REDIRECT_URI') !== '' || app_env('APP_BASE_URL') !== '';
}

function auth_client_id() {
    return app_env('GOOGLE_CLIENT_ID');
}

function auth_login_ready() {
    return auth_client_id() !== '' && app_env('GOOGLE_CLIENT_SECRET') !== '' && auth_redirect_uri() !== '';
}

function auth_safe_next($next) {
    $next = trim((string) $next);
    $allowed = [
        'index.html',
        'book.html',
        'mypage.html',
        'verification.html',
        'mamori.html',
        'admin.html',
        'reservation-list.html',
    ];
    $path = parse_url($next, PHP_URL_PATH);
    $query = parse_url($next, PHP_URL_QUERY);
    if (!is_string($path) || !in_array($path, $allowed, true)) {
        return 'mypage.html';
    }
    if (is_string($query) && $query !== '' && preg_match('/^[A-Za-z0-9_=&%.-]+$/', $query)) {
        return $path . '?' . $query;
    }
    return $path;
}

function auth_valid_sub($sub) {
    return is_string($sub) && preg_match('/^[A-Za-z0-9_-]{1,255}$/', $sub) === 1;
}

function auth_safe_picture($url) {
    $url = trim((string) $url);
    if ($url === '' || strlen($url) > 500) {
        return '';
    }
    if (!preg_match('#^https://([a-z0-9-]+\.)?googleusercontent\.com/[\w\-./%=?&]+$#i', $url)) {
        return '';
    }
    return $url;
}

function auth_public_user($user) {
    if (!is_array($user)) {
        return null;
    }
    return [
        'sub' => (string) ($user['sub'] ?? ''),
        'email' => (string) ($user['email'] ?? ''),
        'name' => (string) ($user['name'] ?? ''),
        'picture' => auth_safe_picture($user['picture'] ?? ''),
    ];
}

function auth_b64url_decode($data) {
    $data = strtr((string) $data, '-_', '+/');
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    $raw = base64_decode($data, true);
    return $raw === false ? '' : $raw;
}

function auth_b64url_encode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function auth_asn1_len($length) {
    if ($length < 128) {
        return chr($length);
    }
    $bin = ltrim(pack('N', $length), "\x00");
    return chr(0x80 | strlen($bin)) . $bin;
}

function auth_asn1_int($bytes) {
    if ($bytes !== '' && (ord($bytes[0]) & 0x80)) {
        $bytes = "\x00" . $bytes;
    }
    return "\x02" . auth_asn1_len(strlen($bytes)) . $bytes;
}

function auth_asn1_seq($bytes) {
    return "\x30" . auth_asn1_len(strlen($bytes)) . $bytes;
}

function auth_jwk_to_pem($n, $e) {
    $modulus = auth_b64url_decode($n);
    $exponent = auth_b64url_decode($e);
    if ($modulus === '' || $exponent === '') {
        return '';
    }
    $rsa = auth_asn1_seq(auth_asn1_int($modulus) . auth_asn1_int($exponent));
    $algo = hex2bin('300d06092a864886f70d0101010500');
    $bit = "\x03" . auth_asn1_len(strlen($rsa) + 1) . "\x00" . $rsa;
    $spki = auth_asn1_seq($algo . $bit);
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function auth_http($method, $url, $body, $headers, $timeout) {
    if (!function_exists('curl_init')) {
        return [false, 0, ''];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$raw !== false && $code >= 200 && $code < 300, $code, $raw === false ? '' : (string) $raw];
}

function auth_google_certs($force) {
    $file = __DIR__ . '/../data/google-jwks.json';
    $now = time();
    if (!$force && is_file($file)) {
        $cached = json_decode((string) file_get_contents($file), true);
        $fresh = is_array($cached) && ($now - (int) ($cached['fetchedAt'] ?? 0)) < (int) ($cached['maxAge'] ?? 0);
        if ($fresh && is_array($cached['keys'] ?? null)) {
            return $cached['keys'];
        }
    }
    [$ok, $code, $raw] = auth_http('GET', 'https://www.googleapis.com/oauth2/v3/certs', null, ['Accept: application/json'], 8);
    if (!$ok) {
        if (is_file($file)) {
            $cached = json_decode((string) file_get_contents($file), true);
            if (is_array($cached['keys'] ?? null) && ($now - (int) ($cached['fetchedAt'] ?? 0)) < 86400) {
                return $cached['keys'];
            }
        }
        return [];
    }
    $json = json_decode($raw, true);
    $keys = is_array($json['keys'] ?? null) ? $json['keys'] : [];
    $maxAge = 3600;
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    @file_put_contents($file, json_encode(['fetchedAt' => $now, 'maxAge' => $maxAge, 'keys' => $keys]));
    return $keys;
}

function auth_pem_for_kid($kid, $force) {
    foreach (auth_google_certs($force) as $key) {
        if (!is_array($key) || (string) ($key['kid'] ?? '') !== $kid) {
            continue;
        }
        if (($key['kty'] ?? '') !== 'RSA' || strtoupper((string) ($key['alg'] ?? 'RS256')) !== 'RS256') {
            continue;
        }
        return auth_jwk_to_pem((string) ($key['n'] ?? ''), (string) ($key['e'] ?? ''));
    }
    return '';
}

function auth_claims_error($payload, $audience, $nonce, $now) {
    if (!is_array($payload)) {
        return 'payload';
    }
    $iss = (string) ($payload['iss'] ?? '');
    if ($iss !== 'https://accounts.google.com' && $iss !== 'accounts.google.com') {
        return 'iss';
    }
    $aud = $payload['aud'] ?? '';
    $audOk = false;
    if (is_string($aud) && hash_equals($audience, $aud)) {
        $audOk = true;
    }
    if (is_array($aud)) {
        foreach ($aud as $one) {
            if (is_string($one) && hash_equals($audience, $one)) {
                $audOk = true;
            }
        }
    }
    if (!$audOk) {
        return 'aud';
    }
    $exp = (int) ($payload['exp'] ?? 0);
    if ($exp < $now - 120) {
        return 'exp';
    }
    $iat = (int) ($payload['iat'] ?? 0);
    if ($iat <= 0 || $iat > $now + 120) {
        return 'iat';
    }
    if (isset($payload['nbf']) && (int) $payload['nbf'] > $now + 120) {
        return 'nbf';
    }
    $tokenNonce = (string) ($payload['nonce'] ?? '');
    if ($nonce === '' || $tokenNonce === '' || !hash_equals($nonce, $tokenNonce)) {
        return 'nonce';
    }
    if (!auth_valid_sub((string) ($payload['sub'] ?? ''))) {
        return 'sub';
    }
    $hd = app_env('GOOGLE_HOSTED_DOMAIN');
    if ($hd !== '' && strcasecmp((string) ($payload['hd'] ?? ''), $hd) !== 0) {
        return 'hd';
    }
    return '';
}

function auth_verify_id_token($jwt, $audience, $nonce) {
    if (!function_exists('openssl_verify')) {
        return null;
    }
    $parts = explode('.', (string) $jwt);
    if (count($parts) !== 3) {
        return null;
    }
    $header = json_decode(auth_b64url_decode($parts[0]), true);
    $payload = json_decode(auth_b64url_decode($parts[1]), true);
    if (!is_array($header) || !is_array($payload)) {
        return null;
    }
    if (strtoupper((string) ($header['alg'] ?? '')) !== 'RS256') {
        return null;
    }
    $kid = (string) ($header['kid'] ?? '');
    if ($kid === '') {
        return null;
    }
    $pem = auth_pem_for_kid($kid, false);
    if ($pem === '') {
        $pem = auth_pem_for_kid($kid, true);
    }
    if ($pem === '') {
        return null;
    }
    $signature = auth_b64url_decode($parts[2]);
    if ($signature === '') {
        return null;
    }
    $verified = openssl_verify($parts[0] . '.' . $parts[1], $signature, $pem, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) {
        return null;
    }
    if (auth_claims_error($payload, $audience, $nonce, time()) !== '') {
        return null;
    }
    return $payload;
}

function auth_exchange_code($code) {
    $body = http_build_query([
        'code' => $code,
        'client_id' => auth_client_id(),
        'client_secret' => app_env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => auth_redirect_uri(),
        'grant_type' => 'authorization_code',
    ]);
    return auth_http('POST', 'https://oauth2.googleapis.com/token', $body, ['Content-Type: application/x-www-form-urlencoded'], 10);
}

function auth_profile_from_payload($payload) {
    $email = trim((string) ($payload['email'] ?? ''));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $email = '';
    }
    if (strlen($email) > 200) {
        $email = '';
    }
    $name = trim(preg_replace('/\s+/u', ' ', (string) ($payload['name'] ?? '')));
    if (function_exists('mb_substr')) {
        $name = mb_substr($name, 0, 80);
    } else {
        $name = substr($name, 0, 80);
    }
    return [
        'sub' => (string) $payload['sub'],
        'email' => $email,
        'name' => $name,
        'picture' => auth_safe_picture($payload['picture'] ?? ''),
    ];
}

function auth_with_lock($callback) {
    static $held = false;
    if ($held) {
        return $callback();
    }
    $dir = __DIR__ . '/../data';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    $fp = fopen($dir . '/auth.lock', 'c');
    if ($fp === false) {
        return $callback();
    }
    flock($fp, LOCK_EX);
    $held = true;
    try {
        return $callback();
    } finally {
        $held = false;
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function auth_load_doc($name, $fallback) {
    if (!cafeteria_configured()) {
        return null;
    }
    $path = __DIR__ . '/../data/' . $name;
    cafeteria_cache_forget($path);
    $loaded = cafeteria_load($path);
    if ($loaded['state'] === 'error') {
        return null;
    }
    if ($loaded['state'] !== 'ok' || !is_array($loaded['data'])) {
        return $fallback;
    }
    return $loaded['data'];
}

function auth_save_doc($name, $data) {
    if (!cafeteria_configured() || !is_array($data)) {
        return false;
    }
    return cafeteria_write(__DIR__ . '/../data/' . $name, $data);
}

function auth_save_profile($profile) {
    auth_with_lock(function () use ($profile) {
        $doc = auth_load_doc('google-users.json', ['users' => []]);
        if (!is_array($doc)) {
            return false;
        }
        if (!isset($doc['users']) || !is_array($doc['users'])) {
            $doc['users'] = [];
        }
        $doc['users'][$profile['sub']] = [
            'email' => $profile['email'],
            'name' => $profile['name'],
            'picture' => $profile['picture'],
            'updatedAt' => date('c'),
        ];
        return auth_save_doc('google-users.json', $doc);
    });
}

function auth_links_doc() {
    $doc = auth_load_doc('account-links.json', ['links' => []]);
    if (!is_array($doc)) {
        return null;
    }
    if (!isset($doc['links']) || !is_array($doc['links'])) {
        $doc['links'] = [];
    }
    return $doc;
}

function auth_active_link_by_sub($doc, $sub) {
    foreach ($doc['links'] as $row) {
        if (!is_array($row) || ($row['status'] ?? '') !== 'linked') {
            continue;
        }
        if (hash_equals((string) ($row['googleSub'] ?? ''), $sub)) {
            return $row;
        }
    }
    return null;
}

function auth_active_link_by_line($doc, $lineUserId) {
    foreach ($doc['links'] as $row) {
        if (!is_array($row) || ($row['status'] ?? '') !== 'linked') {
            continue;
        }
        $saved = (string) ($row['lineUserId'] ?? '');
        if ($saved !== '' && hash_equals($saved, $lineUserId)) {
            return $row;
        }
    }
    return null;
}

function auth_line_for_sub($sub) {
    if (!auth_valid_sub($sub)) {
        return '';
    }
    return (string) auth_with_lock(function () use ($sub) {
        $doc = auth_links_doc();
        if (!is_array($doc)) {
            return '';
        }
        $row = auth_active_link_by_sub($doc, $sub);
        return is_array($row) ? (string) ($row['lineUserId'] ?? '') : '';
    });
}

function auth_sub_for_line($lineUserId) {
    $lineUserId = trim((string) $lineUserId);
    if ($lineUserId === '' || strlen($lineUserId) > 80) {
        return '';
    }
    return (string) auth_with_lock(function () use ($lineUserId) {
        $doc = auth_links_doc();
        if (!is_array($doc)) {
            return '';
        }
        $row = auth_active_link_by_line($doc, $lineUserId);
        return is_array($row) ? (string) ($row['googleSub'] ?? '') : '';
    });
}

function auth_link_status($sub) {
    return auth_with_lock(function () use ($sub) {
        $doc = auth_links_doc();
        if (!is_array($doc)) {
            return ['ok' => false, 'error' => '連携情報を読み込めませんでした。時間をおいてもう一度お試しください。'];
        }
        $row = auth_active_link_by_sub($doc, $sub);
        $settings = [];
        if (!function_exists('line_settings')) {
            require_once __DIR__ . '/line-lib.php';
        }
        if (function_exists('line_settings')) {
            $settings = line_settings();
        }
        return [
            'ok' => true,
            'linked' => is_array($row),
            'linkedAt' => is_array($row) ? (string) ($row['linkedAt'] ?? '') : '',
            'addUrl' => (string) ($settings['addUrl'] ?? ''),
        ];
    });
}

function auth_code_pepper() {
    $pepper = app_env('LINK_CODE_PEPPER');
    if ($pepper !== '') {
        return $pepper;
    }
    $secret = app_env('GOOGLE_CLIENT_SECRET');
    if ($secret === '') {
        return '';
    }
    return hash('sha256', 'olimeal-link-v1|' . $secret);
}

function auth_normalize_code($text) {
    $text = strtoupper(trim((string) $text));
    $text = str_replace([' ', '　', '-', 'ー'], '', $text);
    if (!preg_match('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{8}$/', $text)) {
        return null;
    }
    return $text;
}

function auth_code_hash($normalized) {
    return hash_hmac('sha256', $normalized, auth_code_pepper());
}

function auth_new_code() {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $raw = '';
    for ($i = 0; $i < 8; $i++) {
        $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
}

function auth_codes_doc() {
    $doc = auth_load_doc('link-codes.json', ['codes' => [], 'attempts' => [], 'events' => []]);
    if (!is_array($doc)) {
        return null;
    }
    foreach (['codes', 'attempts', 'events'] as $key) {
        if (!isset($doc[$key]) || !is_array($doc[$key])) {
            $doc[$key] = [];
        }
    }
    return $doc;
}

function auth_prune_codes($doc) {
    $now = time();
    $codes = [];
    foreach ($doc['codes'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $created = strtotime((string) ($row['createdAt'] ?? '')) ?: 0;
        if ($created > 0 && $now - $created > 2 * 86400) {
            continue;
        }
        $codes[] = $row;
    }
    $doc['codes'] = array_slice($codes, -40);
    $events = [];
    foreach ($doc['events'] as $id => $row) {
        if (!is_array($row) || $now - (int) ($row['at'] ?? 0) > 2 * 86400) {
            continue;
        }
        $events[$id] = $row;
    }
    $doc['events'] = $events;
    $attempts = [];
    foreach ($doc['attempts'] as $id => $row) {
        if (is_array($row) && (int) ($row['until'] ?? 0) > $now) {
            $attempts[$id] = $row;
        }
    }
    $doc['attempts'] = $attempts;
    return $doc;
}

function auth_issue_link_code($sub) {
    if (auth_code_pepper() === '') {
        return ['ok' => false, 'status' => 503, 'error' => '連携の準備がまだです。管理者に連絡してください。'];
    }
    if (!cafeteria_configured()) {
        return ['ok' => false, 'status' => 503, 'error' => '保存先に接続できませんでした。時間をおいてもう一度お試しください。'];
    }
    return auth_with_lock(function () use ($sub) {
        $links = auth_links_doc();
        $codes = auth_codes_doc();
        if (!is_array($links) || !is_array($codes)) {
            return ['ok' => false, 'status' => 503, 'error' => '連携情報を読み込めませんでした。時間をおいてもう一度お試しください。'];
        }
        if (auth_active_link_by_sub($links, $sub)) {
            return ['ok' => false, 'status' => 409, 'error' => 'すでにLINEと連携済みです。付け替えるときは、先に連携を解除してください。'];
        }
        $codes = auth_prune_codes($codes);
        $now = time();
        $recent = 0;
        foreach ($codes['codes'] as $index => $row) {
            if (!is_array($row) || !hash_equals((string) ($row['googleSub'] ?? ''), $sub)) {
                continue;
            }
            $created = strtotime((string) ($row['createdAt'] ?? '')) ?: 0;
            if ($created > $now - 3600) {
                $recent++;
            }
            if (($row['usedAt'] ?? '') === '' && (int) ($row['expiresAt'] ?? 0) > $now) {
                $codes['codes'][$index]['expiresAt'] = $now - 1;
            }
        }
        if ($recent >= 5) {
            return ['ok' => false, 'status' => 429, 'error' => 'コードを何回も発行しています。1時間ほど待ってから、もう一度押してください。'];
        }
        $plain = auth_new_code();
        $normalized = auth_normalize_code($plain);
        $codes['codes'][] = [
            'hash' => auth_code_hash($normalized),
            'googleSub' => $sub,
            'expiresAt' => $now + 600,
            'usedAt' => '',
            'usedBy' => '',
            'createdAt' => date('c'),
        ];
        if (!auth_save_doc('link-codes.json', $codes)) {
            return ['ok' => false, 'status' => 503, 'error' => '連携コードを保存できませんでした。時間をおいてもう一度お試しください。'];
        }
        $status = auth_link_status($sub);
        return [
            'ok' => true,
            'code' => $plain,
            'expiresAt' => date('c', $now + 600),
            'addUrl' => (string) ($status['addUrl'] ?? ''),
        ];
    });
}

function auth_unlink($sub) {
    return auth_with_lock(function () use ($sub) {
        $doc = auth_links_doc();
        if (!is_array($doc)) {
            return ['ok' => false, 'status' => 503, 'error' => '連携情報を読み込めませんでした。時間をおいてもう一度お試しください。'];
        }
        $found = false;
        foreach ($doc['links'] as $index => $row) {
            if (!is_array($row) || ($row['status'] ?? '') !== 'linked') {
                continue;
            }
            if (!hash_equals((string) ($row['googleSub'] ?? ''), $sub)) {
                continue;
            }
            $doc['links'][$index]['status'] = 'unlinked';
            $doc['links'][$index]['unlinkedAt'] = date('c');
            $found = true;
        }
        if (!$found) {
            return ['ok' => false, 'status' => 400, 'error' => 'LINEとはまだ連携していません。'];
        }
        if (!auth_save_doc('account-links.json', $doc)) {
            return ['ok' => false, 'status' => 503, 'error' => '連携の解除を保存できませんでした。時間をおいてもう一度お試しください。'];
        }
        return ['ok' => true, 'message' => 'LINEとの連携を解除しました。予約履歴と、LINEで答えた内容は残っています。'];
    });
}

function auth_link_message($kind) {
    $messages = [
        'linked' => 'Googleアカウントとの連携が完了しました。Webサイトに戻ると、予約とおすすめが同じアカウントで見られます。',
        'already' => 'このLINEは、すでに同じGoogleアカウントと連携済みです。',
        'expired' => 'この連携コードは期限切れです。Webサイトで、もう一度コードを発行してください。',
        'used' => 'この連携コードは、すでに使われています。Webサイトで新しいコードを発行してください。',
        'wrong' => '連携コードが違います。Webサイトに表示されたコードを、そのまま送ってください。',
        'limited' => 'コードが何回も違ったので、10分ほど待ってからもう一度送ってください。',
        'line-taken' => 'このLINEは、別のGoogleアカウントと連携済みです。付け替えるには、先にWebサイトで連携を解除してください。',
        'google-taken' => 'このコードのGoogleアカウントは、別のLINEと連携済みです。先にWebサイトで連携を解除してください。',
        'save' => '連携を保存できませんでした。時間をおいて、もう一度コードを送ってください。',
    ];
    return $messages[$kind] ?? $messages['save'];
}

function auth_remember_event($doc, $eventId, $lineUserId, $kind) {
    if ($eventId === '') {
        return $doc;
    }
    $doc['events'][$eventId] = [
        'at' => time(),
        'lineUserId' => $lineUserId,
        'kind' => $kind,
    ];
    return $doc;
}

function auth_redeem_code($normalized, $lineUserId, $eventId) {
    if (auth_code_pepper() === '' || !cafeteria_configured()) {
        return ['kind' => 'save', 'message' => auth_link_message('save')];
    }
    return auth_with_lock(function () use ($normalized, $lineUserId, $eventId) {
        $codes = auth_codes_doc();
        $links = auth_links_doc();
        if (!is_array($codes) || !is_array($links)) {
            return ['kind' => 'save', 'message' => auth_link_message('save')];
        }
        $codes = auth_prune_codes($codes);
        if ($eventId !== '' && isset($codes['events'][$eventId]) && is_array($codes['events'][$eventId])) {
            $kind = (string) ($codes['events'][$eventId]['kind'] ?? 'already');
            return ['kind' => $kind, 'message' => auth_link_message($kind)];
        }
        $attempt = $codes['attempts'][$lineUserId] ?? ['count' => 0, 'until' => 0];
        if ((int) ($attempt['until'] ?? 0) > time() && (int) ($attempt['count'] ?? 0) >= 8) {
            $codes = auth_remember_event($codes, $eventId, $lineUserId, 'limited');
            auth_save_doc('link-codes.json', $codes);
            return ['kind' => 'limited', 'message' => auth_link_message('limited')];
        }
        $hash = auth_code_hash($normalized);
        $index = null;
        foreach ($codes['codes'] as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $saved = (string) ($row['hash'] ?? '');
            if ($saved !== '' && hash_equals($saved, $hash)) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            $count = (int) ($attempt['until'] ?? 0) > time() ? (int) ($attempt['count'] ?? 0) + 1 : 1;
            $codes['attempts'][$lineUserId] = ['count' => $count, 'until' => time() + 600];
            $kind = $count >= 8 ? 'limited' : 'wrong';
            $codes = auth_remember_event($codes, $eventId, $lineUserId, $kind);
            auth_save_doc('link-codes.json', $codes);
            return ['kind' => $kind, 'message' => auth_link_message($kind)];
        }
        $row = $codes['codes'][$index];
        $sub = (string) ($row['googleSub'] ?? '');
        if (!auth_valid_sub($sub)) {
            return ['kind' => 'save', 'message' => auth_link_message('save')];
        }
        if (($row['usedAt'] ?? '') !== '') {
            $usedBy = (string) ($row['usedBy'] ?? '');
            $same = $usedBy !== '' && hash_equals($usedBy, $lineUserId);
            $active = auth_active_link_by_sub($links, $sub);
            if ($same && is_array($active) && hash_equals((string) ($active['lineUserId'] ?? ''), $lineUserId)) {
                $codes = auth_remember_event($codes, $eventId, $lineUserId, 'already');
                auth_save_doc('link-codes.json', $codes);
                return ['kind' => 'already', 'message' => auth_link_message('already')];
            }
            $codes = auth_remember_event($codes, $eventId, $lineUserId, 'used');
            auth_save_doc('link-codes.json', $codes);
            return ['kind' => 'used', 'message' => auth_link_message('used')];
        }
        if ((int) ($row['expiresAt'] ?? 0) < time()) {
            $codes = auth_remember_event($codes, $eventId, $lineUserId, 'expired');
            auth_save_doc('link-codes.json', $codes);
            return ['kind' => 'expired', 'message' => auth_link_message('expired')];
        }
        $bySub = auth_active_link_by_sub($links, $sub);
        $byLine = auth_active_link_by_line($links, $lineUserId);
        if (is_array($byLine) && !hash_equals((string) ($byLine['googleSub'] ?? ''), $sub)) {
            $codes = auth_remember_event($codes, $eventId, $lineUserId, 'line-taken');
            auth_save_doc('link-codes.json', $codes);
            return ['kind' => 'line-taken', 'message' => auth_link_message('line-taken')];
        }
        if (is_array($bySub) && !hash_equals((string) ($bySub['lineUserId'] ?? ''), $lineUserId)) {
            $codes = auth_remember_event($codes, $eventId, $lineUserId, 'google-taken');
            auth_save_doc('link-codes.json', $codes);
            return ['kind' => 'google-taken', 'message' => auth_link_message('google-taken')];
        }
        if (is_array($bySub) && is_array($byLine)) {
            $codes['codes'][$index]['usedAt'] = date('c');
            $codes['codes'][$index]['usedBy'] = $lineUserId;
            $codes = auth_remember_event($codes, $eventId, $lineUserId, 'already');
            auth_save_doc('link-codes.json', $codes);
            return ['kind' => 'already', 'message' => auth_link_message('already')];
        }
        $links['links'][] = [
            'googleSub' => $sub,
            'lineUserId' => $lineUserId,
            'status' => 'linked',
            'linkedAt' => date('c'),
            'unlinkedAt' => '',
        ];
        if (!auth_save_doc('account-links.json', $links)) {
            return ['kind' => 'save', 'message' => auth_link_message('save')];
        }
        $codes['codes'][$index]['usedAt'] = date('c');
        $codes['codes'][$index]['usedBy'] = $lineUserId;
        unset($codes['attempts'][$lineUserId]);
        $codes = auth_remember_event($codes, $eventId, $lineUserId, 'linked');
        if (!auth_save_doc('link-codes.json', $codes)) {
            return ['kind' => 'linked', 'message' => auth_link_message('linked')];
        }
        return ['kind' => 'linked', 'message' => auth_link_message('linked')];
    });
}

function auth_line_link_messages($user, $text, $eventId) {
    $normalized = auth_normalize_code($text);
    if ($normalized === null) {
        return null;
    }
    $lineUserId = trim((string) ($user['userId'] ?? ''));
    if ($lineUserId === '') {
        return [line_text('このトークでは連携できません。個人のトークから送ってください。')];
    }
    $result = auth_redeem_code($normalized, $lineUserId, $eventId);
    return [line_text((string) ($result['message'] ?? auth_link_message('save')))];
}

function auth_same_owner($row, $googleSub, $lineUserId) {
    if (!is_array($row)) {
        return false;
    }
    $rowSub = trim((string) ($row['googleSub'] ?? ''));
    $rowLine = trim((string) ($row['lineUserId'] ?? ''));
    if ($googleSub !== '' && $rowSub !== '' && hash_equals($rowSub, $googleSub)) {
        return true;
    }
    if ($lineUserId !== '' && $rowLine !== '' && hash_equals($rowLine, $lineUserId)) {
        return true;
    }
    return false;
}

function auth_public_reservation($row) {
    $number = (int) ($row['reservationNumber'] ?? 0);
    return [
        'reservationId' => (string) ($row['reservationId'] ?? ($row['id'] ?? '')),
        'date' => (string) ($row['date'] ?? ''),
        'time' => (string) ($row['time'] ?? ''),
        'name' => (string) ($row['name'] ?? ''),
        'people' => (int) ($row['people'] ?? 1),
        'food' => (string) ($row['food'] ?? ''),
        'reservationNumber' => $number,
        'reservationNumberText' => sprintf('%03d', $number),
        'verified' => !empty($row['verified']) && $row['verified'] !== 'false',
        'received' => !empty($row['received']) && $row['received'] !== 'false',
        'source' => (string) ($row['source'] ?? ''),
    ];
}

function auth_reservation_mine($row, $sub, $lineUserId) {
    return auth_same_owner($row, $sub, $lineUserId);
}
