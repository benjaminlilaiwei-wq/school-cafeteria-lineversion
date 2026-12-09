<?php
require_once __DIR__ . '/../auth-lib.php';

auth_session();
$oauth = $_SESSION['oauth'] ?? null;
$next = auth_safe_next(is_array($oauth) ? ($oauth['next'] ?? '') : '');
$fail = function ($reason) use ($next) {
    $join = strpos($next, '?') === false ? '?' : '&';
    header('Location: ' . auth_front_url($next . $join . 'auth=' . rawurlencode($reason)), true, 302);
    exit;
};

if (!auth_login_ready() || !is_array($oauth)) {
    $fail('config');
}
if ((int) ($oauth['exp'] ?? 0) < time()) {
    unset($_SESSION['oauth']);
    $fail('state');
}
$returnedState = (string) ($_GET['state'] ?? '');
$savedState = (string) ($oauth['state'] ?? '');
if ($returnedState === '' || $savedState === '' || !hash_equals($savedState, $returnedState)) {
    unset($_SESSION['oauth']);
    $fail('state');
}
if (isset($_GET['error'])) {
    unset($_SESSION['oauth']);
    $fail(($_GET['error'] ?? '') === 'access_denied' ? 'cancel' : 'failed');
}
$code = (string) ($_GET['code'] ?? '');
if ($code === '' || strlen($code) > 2048) {
    unset($_SESSION['oauth']);
    $fail('failed');
}
[$ok, $status, $raw] = auth_exchange_code($code);
unset($_SESSION['oauth']);
if (!$ok) {
    $fail('failed');
}
$token = json_decode($raw, true);
$idToken = is_array($token) ? (string) ($token['id_token'] ?? '') : '';
$payload = $idToken !== '' ? auth_verify_id_token($idToken, auth_client_id(), (string) ($oauth['nonce'] ?? '')) : null;
if (!is_array($payload)) {
    $fail('failed');
}
$profile = auth_profile_from_payload($payload);
session_regenerate_id(true);
$_SESSION['user'] = $profile;
$_SESSION['csrf'] = bin2hex(random_bytes(32));
try {
    auth_save_profile($profile);
} catch (Throwable $e) {
    error_log('google profile save failed');
}
$join = strpos($next, '?') === false ? '?' : '&';
header('Location: ' . auth_front_url($next . $join . 'auth=in'), true, 302);
exit;
