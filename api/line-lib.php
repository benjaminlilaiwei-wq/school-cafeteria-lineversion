<?php
require_once __DIR__ . '/env.php';
require_once __DIR__ . '/supabase-store.php';
date_default_timezone_set('Asia/Tokyo');

if (!function_exists('mb_strpos')) {
    function mb_strpos($haystack, $needle, $offset = 0, $encoding = null) {
        return strpos($haystack, $needle, $offset);
    }
}
if (!function_exists('mb_substr')) {
    function mb_substr($string, $start, $length = null, $encoding = null) {
        if ($length === null) {
            return substr($string, $start);
        }
        return substr($string, $start, $length);
    }
}

function line_data_dir() {
    $dir = __DIR__ . '/../data';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    return $dir;
}

function line_read_json($file, $fallback) {
    if (cafeteria_id_from_path($file) !== null) {
        return cafeteria_read($file, $fallback);
    }
    if (!file_exists($file)) {
        return $fallback;
    }
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') {
        return $fallback;
    }
    $json = json_decode($raw, true);
    return is_array($json) ? $json : $fallback;
}

function line_write_json($file, $data) {
    if (cafeteria_id_from_path($file) !== null) {
        return cafeteria_write($file, $data);
    }
    $flags = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $json = json_encode($data, $flags);
    if (!is_string($json) || $json === '') {
        return false;
    }
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    $tmp = $file . '.' . str_replace('.', '', uniqid('tmp', true));
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    if (@rename($tmp, $file)) {
        return true;
    }
    @unlink($file);
    if (@rename($tmp, $file)) {
        return true;
    }
    $written = @file_put_contents($file, $json, LOCK_EX);
    @unlink($tmp);
    return $written !== false;
}

function line_cut($text, $len) {
    $text = (string) $text;
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $len);
    }
    return substr($text, 0, $len);
}

function line_doc($file, $fallback) {
    if (cafeteria_id_from_path($file) !== null && cafeteria_configured()) {
        $loaded = cafeteria_load($file);
        if ($loaded['state'] === 'ok' && is_array($loaded['data'])) {
            return $loaded['data'];
        }
        if ($loaded['state'] === 'empty' && is_file($file)) {
            $local = json_decode((string) file_get_contents($file), true);
            if (is_array($local) && $local !== []) {
                cafeteria_write($file, $local);
                return $local;
            }
        }
        if ($loaded['state'] === 'empty') {
            return $fallback;
        }
    }
    if (!is_file($file)) {
        return $fallback;
    }
    $json = json_decode((string) file_get_contents($file), true);
    return is_array($json) ? $json : $fallback;
}

function line_doc_write($file, $data) {
    if (cafeteria_id_from_path($file) !== null && cafeteria_configured()) {
        return cafeteria_write($file, $data);
    }
    $flags = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $json = json_encode($data, $flags);
    if (!is_string($json) || $json === '') {
        return false;
    }
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    return @file_put_contents($file, $json, LOCK_EX) !== false;
}

function line_settings() {
    $file = line_data_dir() . '/line-settings.json';
    $defaults = [
        'addUrl' => '',
        'liffId' => '',
        'earlyEnabled' => true,
        'earlyCount' => 7,
        'earlyMinutes' => 30,
        'sendHour' => 7,
        'sendTime' => '07:00',
        'monthlyLimit' => 200,
        'foodNotes' => [],
    ];
    $saved = line_doc($file, []);
    $merged = array_merge($defaults, is_array($saved) ? $saved : []);
    if (!is_array($merged['foodNotes'])) {
        $merged['foodNotes'] = [];
    }
    $merged['sendTime'] = line_normalize_time($merged['sendTime'] ?? '', (int) $merged['sendHour']);
    return $merged;
}

function line_save_settings($settings) {
    $current = line_settings();
    $next = $current;
    if (isset($settings['addUrl'])) {
        $next['addUrl'] = trim((string) $settings['addUrl']);
    }
    if (isset($settings['liffId'])) {
        $next['liffId'] = trim((string) $settings['liffId']);
    }
    $next['earlyEnabled'] = !empty($settings['earlyEnabled']);
    $count = isset($settings['earlyCount']) ? (int) $settings['earlyCount'] : (int) $current['earlyCount'];
    $next['earlyCount'] = max(1, min(7, $count));
    $minutes = isset($settings['earlyMinutes']) ? (int) $settings['earlyMinutes'] : (int) $current['earlyMinutes'];
    if (!in_array($minutes, [15, 30, 60], true)) {
        $minutes = 30;
    }
    $next['earlyMinutes'] = $minutes;
    $hour = isset($settings['sendHour']) ? (int) $settings['sendHour'] : (int) $current['sendHour'];
    $next['sendHour'] = max(0, min(23, $hour));
    $next['sendTime'] = line_normalize_time($settings['sendTime'] ?? ($current['sendTime'] ?? ''), (int) $next['sendHour']);
    $next['sendHour'] = (int) substr($next['sendTime'], 0, 2);
    $next['monthlyLimit'] = 200;
    $notes = is_array($current['foodNotes'] ?? null) ? $current['foodNotes'] : [];
    if (isset($settings['foodNotes']) && is_array($settings['foodNotes'])) {
        foreach ($settings['foodNotes'] as $name => $text) {
            $name = trim((string) $name);
            $text = trim((string) $text);
            if ($name === '' || mb_strlen($name) > 40) {
                continue;
            }
            if ($text === '') {
                unset($notes[$name]);
                continue;
            }
            $notes[$name] = mb_substr($text, 0, 80);
        }
    }
    $next['foodNotes'] = $notes;
    return line_doc_write(line_data_dir() . '/line-settings.json', $next);
}

function line_normalize_time($value, $hourFallback) {
    $value = trim((string) $value);
    if (preg_match('/^(\d{1,2}):(\d{2})$/', $value, $m)) {
        $hour = (int) $m[1];
        $minute = (int) $m[2];
        if ($hour >= 0 && $hour <= 23 && $minute >= 0 && $minute <= 59) {
            return sprintf('%02d:%02d', $hour, $minute);
        }
    }
    $hourFallback = max(0, min(23, (int) $hourFallback));
    return sprintf('%02d:00', $hourFallback);
}

function line_send_time() {
    $settings = line_settings();
    return line_normalize_time($settings['sendTime'] ?? '', (int) ($settings['sendHour'] ?? 7));
}

function line_lucky_text($name, $food, $note, $opensAt) {
    $name = trim((string) $name);
    if ($name === '') {
        $name = 'みんな';
    }
    $food = trim((string) $food);
    $note = trim((string) $note);
    $opensAt = line_normalize_time($opensAt, 7);
    $text = $name . "さんへ。\n今日のラッキー予約だよ。このお知らせが届いた人は、" . $opensAt . "からひと足先に予約できるよ。\n\nきょうの定食は「" . $food . "」。";
    if ($note !== '') {
        $text .= "\n" . $note;
    }
    $text .= "\n\n食べてみたいと思ったら、下の「予約する」を押してね。";
    return $text;
}

function line_lucky_already_sent($day) {
    $ids = is_array($day['sentIds'] ?? null) ? $day['sentIds'] : [];
    return count($ids) > 0;
}

function line_food_note($food) {
    $food = trim((string) $food);
    if ($food === '') {
        return '';
    }
    $notes = line_settings()['foodNotes'] ?? [];
    if (is_array($notes)) {
        foreach ([$food, str_replace('定食', '', $food)] as $key) {
            $key = trim($key);
            if ($key !== '' && isset($notes[$key]) && trim((string) $notes[$key]) !== '') {
                return trim((string) $notes[$key]);
            }
        }
    }
    $map = [
        'とんかつ' => 'サクサクの衣とジューシーなお肉が楽しめる人気の定食！',
        '豚カツ' => 'サクサクの衣とジューシーなお肉が楽しめる人気の定食！',
        'カレーライス' => 'スパイスの香りとコクを楽しめる、食べ応えのある一品！',
        '豚マヨネーズ' => '豚肉の旨みに、まろやかなマヨネーズが合わさった一品！',
        '豚マヨ' => '豚肉の旨みに、まろやかなマヨネーズが合わさった一品！',
    ];
    uksort($map, function ($a, $b) {
        return mb_strlen($b) <=> mb_strlen($a);
    });
    foreach ($map as $name => $text) {
        if (mb_strpos($food, $name) !== false) {
            return $text;
        }
    }
    return '';
}

function line_reserve_decision($now, $openAt, $slots, $earlyEnabled) {
    $now = line_normalize_time($now, 0);
    $openAt = line_normalize_time($openAt, 7);
    if ($earlyEnabled && $now < $openAt) {
        return [
            'ok' => false,
            'mode' => 'wait',
            'message' => 'ラッキー予約は' . $openAt . 'から受付開始です。開始時刻になってから、もう一度お試しください。',
        ];
    }
    if ($slots === null) {
        return ['ok' => true, 'mode' => 'open', 'message' => ''];
    }
    foreach ($slots as $index => $slot) {
        $start = $slot['startTime'];
        $end = $slot['endTime'];
        if ($earlyEnabled && $index === 0 && $openAt < $start) {
            $start = $openAt;
        }
        if ($earlyEnabled && $start < $openAt) {
            $start = $openAt;
        }
        if ($now >= $start && $now <= $end) {
            return ['ok' => true, 'mode' => 'normal', 'message' => ''];
        }
    }
    $next = $slots[0]['startTime'];
    foreach ($slots as $slot) {
        if ($slot['startTime'] > $now) {
            $next = $slot['startTime'];
            break;
        }
    }
    return [
        'ok' => false,
        'mode' => 'wait',
        'message' => 'まだ予約の時間の前だよ。予約できるのは ' . $next . ' からだよ。',
    ];
}

function line_secret_from_file() {
    $file = __DIR__ . '/line-secret.php';
    $data = file_exists($file) ? include $file : [];
    if (!is_array($data)) {
        $data = [];
    }
    return [
        'channelAccessToken' => (string) ($data['channelAccessToken'] ?? ''),
        'channelSecret' => (string) ($data['channelSecret'] ?? ''),
    ];
}

function line_secret() {
    $data = line_secret_from_file();
    $token = app_env('LINE_CHANNEL_ACCESS_TOKEN');
    $secret = app_env('LINE_CHANNEL_SECRET');
    if ($token === '') {
        $token = $data['channelAccessToken'];
    }
    if ($secret === '') {
        $secret = $data['channelSecret'];
    }
    return [
        'channelAccessToken' => $token,
        'channelSecret' => $secret,
    ];
}

function line_save_secret($token, $secret) {
    $current = line_secret_from_file();
    $token = trim((string) $token);
    $secret = trim((string) $secret);
    if ($token !== '' && $token !== '********') {
        $current['channelAccessToken'] = $token;
    }
    if ($secret !== '' && $secret !== '********') {
        $current['channelSecret'] = $secret;
    }
    $php = "<?php\nreturn " . var_export($current, true) . ";\n";
    return @file_put_contents(__DIR__ . '/line-secret.php', $php, LOCK_EX) !== false;
}

function line_with_user_lock($callback) {
    static $held = false;
    if ($held) {
        return $callback();
    }
    $fp = fopen(line_data_dir() . '/line-users.lock', 'c');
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

function line_decode_user_file($file) {
    if (!is_file($file)) {
        return null;
    }
    $raw = @file_get_contents($file);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $json = json_decode($raw, true);
    if (!is_array($json)) {
        return null;
    }
    $clean = [];
    foreach ($json as $id => $user) {
        if (!is_array($user)) {
            continue;
        }
        $clean[(string) $id] = $user;
    }
    return $clean;
}

function line_users_from_disk() {
    $file = line_data_dir() . '/line-users.json';
    if (cafeteria_id_from_path($file) !== null && cafeteria_configured()) {
        $loaded = cafeteria_load($file);
        if ($loaded['state'] === 'error') {
            return null;
        }
        if ($loaded['state'] !== 'ok' || !is_array($loaded['data'])) {
            return [];
        }
        $clean = [];
        foreach ($loaded['data'] as $id => $user) {
            if (!is_array($user)) {
                continue;
            }
            $clean[(string) $id] = $user;
        }
        return $clean;
    }
    $bak = $file . '.bak';
    if (!is_file($file)) {
        $restored = line_decode_user_file($bak);
        if (is_array($restored) && count($restored) > 0) {
            line_write_json($file, $restored);
            return $restored;
        }
        return [];
    }
    $decoded = line_decode_user_file($file);
    if (is_array($decoded)) {
        return $decoded;
    }
    $restored = line_decode_user_file($bak);
    if (is_array($restored)) {
        line_write_json($file, $restored);
        return $restored;
    }
    return null;
}

function line_users() {
    $users = line_with_user_lock(function () {
        return line_users_from_disk();
    });
    return is_array($users) ? $users : [];
}

function line_users_status() {
    return line_with_user_lock(function () {
        $users = line_users_from_disk();
        if (!is_array($users)) {
            return ['ok' => false, 'users' => []];
        }
        return ['ok' => true, 'users' => $users];
    });
}

function line_write_users_file($users) {
    $file = line_data_dir() . '/line-users.json';
    if (cafeteria_id_from_path($file) !== null && cafeteria_configured()) {
        return line_write_json($file, $users);
    }
    $current = line_decode_user_file($file);
    if (is_array($current) && count($current) > 0) {
        line_write_json($file . '.bak', $current);
    }
    return line_write_json($file, $users);
}

function line_save_users($users) {
    if (!is_array($users)) {
        return false;
    }
    return line_with_user_lock(function () use ($users) {
        $disk = line_users_from_disk();
        if (!is_array($disk)) {
            $file = line_data_dir() . '/line-users.json';
            if (cafeteria_id_from_path($file) !== null && cafeteria_configured()) {
                return false;
            }
            if (count($users) === 0 || (is_file($file) && (int) @filesize($file) > 2)) {
                return false;
            }
            return line_write_users_file($users);
        }
        foreach ($users as $id => $user) {
            if (is_array($user)) {
                $disk[(string) $id] = $user;
            }
        }
        return line_write_users_file($disk);
    });
}

function line_remove_user($userId) {
    $userId = (string) $userId;
    if ($userId === '') {
        return false;
    }
    return line_with_user_lock(function () use ($userId) {
        $users = line_users_from_disk();
        if (!is_array($users)) {
            return false;
        }
        unset($users[$userId]);
        return line_write_users_file($users);
    });
}

function line_budget() {
    $file = line_data_dir() . '/line-push.json';
    $month = date('Y-m');
    $data = line_doc($file, []);
    if (!is_array($data) || ($data['month'] ?? '') !== $month) {
        $data = ['month' => $month, 'sent' => 0, 'days' => [], 'lastError' => ''];
    }
    if (!isset($data['days']) || !is_array($data['days'])) {
        $data['days'] = [];
    }
    $data['sent'] = (int) ($data['sent'] ?? 0);
    return $data;
}

function line_save_budget($data) {
    return line_doc_write(line_data_dir() . '/line-push.json', $data);
}

function line_site_base() {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $scheme = $https ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === '') {
        return '';
    }
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $dir = str_replace('\\', '/', dirname($script));
    if (substr($dir, -4) === '/api') {
        $dir = substr($dir, 0, -4);
    }
    $dir = rtrim($dir, '/');
    return $scheme . '://' . $host . $dir;
}

function line_like_words() {
    return [
        'ごはん' => ['ごはん', 'ご飯', '白米'],
        'カレー' => ['カレー'],
        '丼' => ['丼', 'どん'],
        'どんぶり' => ['丼', 'どん', 'カツ丼', '親子'],
        'チャーハン' => ['チャーハン', '炒飯', 'やきめし'],
        'パン' => ['パン'],
        '麺' => ['麺', 'ラーメン', 'うどん', 'そば', 'パスタ'],
        'ラーメン' => ['ラーメン'],
        'うどん' => ['うどん'],
        'そば' => ['そば', '蕎麦'],
        'パスタ' => ['パスタ'],
        '和食' => ['煮', '味噌', '焼き魚', '肉じゃが', '生姜', '定食', '煮付け'],
        '肉' => ['肉', '豚', '牛', '鶏', 'チキン', 'ハンバーグ', '唐揚', 'から揚', 'からあげ', '生姜', 'カツ', '焼肉', 'ステーキ'],
        'から揚げ' => ['から揚', '唐揚', 'からあげ'],
        'とんかつ' => ['とんかつ', '豚カツ', 'ヒレカツ'],
        'ハンバーグ' => ['ハンバーグ'],
        '生姜焼き' => ['生姜', 'しょうが焼'],
        '焼肉' => ['焼肉', '焼き肉'],
        '鶏肉' => ['鶏', 'チキン'],
        '魚' => ['魚', 'サバ', 'さば', '鮭', 'イワシ', 'いわし', '刺身', '煮魚', '南蛮', 'あじ', 'アジ'],
        '焼き魚' => ['焼き魚', '塩焼', 'サバ', 'さば'],
        '刺身' => ['刺身'],
        '煮魚' => ['煮魚', '煮付け', '味噌煮'],
        'サバ' => ['サバ', 'さば'],
        '揚げ物' => ['揚', 'フライ', 'カツ', '唐揚', 'から揚', 'コロッケ', '磯部'],
        '野菜' => ['野菜', 'サラダ', '煮物', 'ひじき'],
        '卵' => ['卵', '玉子', 'たまご', 'オム'],
        'サラダ' => ['サラダ'],
        '汁物' => ['汁', 'スープ', 'みそ汁', '味噌汁'],
        '辛いもの' => ['辛', 'ラー油', 'キムチ', 'からい'],
    ];
}

function line_allergy_words() {
    return [
        '卵' => ['卵', '玉子', 'たまご'],
        '乳' => ['乳', 'チーズ', '牛乳', 'バター'],
        '小麦' => ['小麦', 'パン'],
        'えび' => ['えび', 'エビ', '海老'],
        'かに' => ['かに', 'カニ', '蟹'],
        'そば' => ['そば', '蕎麦'],
        '落花生' => ['落花生', 'ピーナッツ'],
        'くるみ' => ['くるみ', 'クルミ'],
    ];
}

function line_words_match($food, $label, $dict) {
    $keys = $dict[$label] ?? [$label];
    foreach ($keys as $word) {
        if ($word !== '' && mb_strpos($food, $word) !== false) {
            return true;
        }
    }
    return false;
}

function line_food_matches($food, $label) {
    return line_words_match($food, $label, line_like_words());
}

function line_allergy_matches($food, $label) {
    return line_words_match($food, $label, line_allergy_words());
}

function line_score_user($user, $food) {
    $score = 0;
    foreach (($user['likes'] ?? []) as $like) {
        if (line_food_matches($food, $like)) {
            $score += 3;
        }
    }
    foreach (($user['avoids'] ?? []) as $avoid) {
        if ($avoid !== '' && $avoid !== 'とくにない' && line_food_matches($food, $avoid)) {
            $score -= 5;
        }
    }
    foreach (($user['allergies'] ?? []) as $allergy) {
        if ($allergy !== '' && line_allergy_matches($food, $allergy)) {
            $score -= 8;
        }
    }
    $times = $user['timesPerWeek'] ?? '';
    if ($times === '週2〜3回' || $times === '週に3〜4回') {
        $score += 1;
    } elseif ($times === 'ほぼ毎日') {
        $score += 2;
    }
    return $score;
}

function line_iso_date($value) {
    $value = trim((string) $value);
    if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})/', $value, $m)) {
        return sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
    }
    return '';
}

function line_food_from_rows($rows, $date) {
    $want = line_iso_date($date);
    if ($want === '' || !is_array($rows)) {
        return '';
    }
    foreach ($rows as $key => $row) {
        if (is_array($row)) {
            $day = line_iso_date($row['date'] ?? '');
            if ($day === '' && !is_int($key)) {
                $day = line_iso_date($key);
            }
            if ($day !== $want) {
                continue;
            }
            $food = trim((string) ($row['food'] ?? $row['menu'] ?? $row['name'] ?? ''));
            if ($food !== '') {
                return $food;
            }
            continue;
        }
        if ((is_string($row) || is_numeric($row)) && !is_int($key) && line_iso_date($key) === $want) {
            return trim((string) $row);
        }
    }
    return '';
}

function line_holiday_from_rows($rows, $date) {
    $want = line_iso_date($date);
    if ($want === '' || !is_array($rows)) {
        return null;
    }
    foreach ($rows as $key => $row) {
        if (is_array($row)) {
            $day = line_iso_date($row['date'] ?? '');
            if ($day === '' && !is_int($key)) {
                $day = line_iso_date($key);
            }
            if ($day !== $want) {
                continue;
            }
            $reason = trim((string) ($row['reason'] ?? '休み'));
            return $reason === '' ? '休み' : $reason;
        }
        if (is_string($row) || is_numeric($row)) {
            $day = is_int($key) ? line_iso_date($row) : line_iso_date($key);
            if ($day !== $want) {
                continue;
            }
            $reason = is_int($key) ? '休み' : trim((string) $row);
            return $reason === '' ? '休み' : $reason;
        }
    }
    return null;
}

function line_daily_food($date) {
    $rows = line_read_json(line_data_dir() . '/daily-menu.json', []);
    return line_food_from_rows($rows, $date);
}

function line_holiday($date) {
    $rows = line_read_json(line_data_dir() . '/holidays.json', []);
    return line_holiday_from_rows($rows, $date);
}

function line_is_closed_day($date) {
    $stamp = strtotime($date . ' 00:00:00');
    if ($stamp === false) {
        return true;
    }
    $week = (int) date('w', $stamp);
    if ($week === 0 || $week === 6) {
        return true;
    }
    return line_holiday($date) !== null;
}

function line_bookable_dates($today = null) {
    $today = is_string($today) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) ? $today : date('Y-m-d');
    if (line_is_closed_day($today)) {
        return [];
    }
    return [$today];
}

function line_next_open_date($today = null) {
    $today = is_string($today) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) ? $today : date('Y-m-d');
    $stamp = strtotime($today . ' 00:00:00');
    if ($stamp === false) {
        return '';
    }
    for ($i = 1; $i <= 14; $i++) {
        $date = date('Y-m-d', strtotime('+' . $i . ' day', $stamp));
        if (!line_is_closed_day($date)) {
            return $date;
        }
    }
    return '';
}

function line_date_caption($date) {
    $stamp = strtotime($date . ' 00:00:00');
    if ($stamp === false) {
        return (string) $date;
    }
    $names = ['日', '月', '火', '水', '木', '金', '土'];
    return date('n月j日', $stamp) . '（' . $names[(int) date('w', $stamp)] . '）';
}

function line_new_flow($user) {
    $user['flowId'] = bin2hex(random_bytes(4));
    $user['flowUntil'] = time() + 30 * 60;
    return $user;
}

function line_flow_valid($user, $flowId) {
    $flowId = (string) $flowId;
    $current = (string) ($user['flowId'] ?? '');
    if ($flowId === '' || strlen($flowId) !== strlen($current) || !hash_equals($current, $flowId)) {
        return false;
    }
    return (int) ($user['flowUntil'] ?? 0) >= time();
}

function line_expired_messages() {
    return [line_text('この操作は有効期限が切れています。最新のメニューから操作してください。')];
}

function line_reservation_batch_error($existing, $incoming) {
    if (!is_array($incoming)) {
        return '予約の形式が正しくありません。';
    }
    $known = [];
    foreach ((array) $existing as $row) {
        if (is_array($row) && isset($row['id'])) {
            $known[(string) $row['id']] = true;
        }
    }
    $bookable = array_flip(line_bookable_dates());
    foreach ($incoming as $row) {
        if (!is_array($row)) {
            return '予約の形式が正しくありません。';
        }
        $id = (string) ($row['id'] ?? '');
        if ($id !== '' && isset($known[$id])) {
            continue;
        }
        $date = (string) ($row['date'] ?? '');
        $name = trim((string) ($row['name'] ?? ''));
        $food = trim((string) ($row['food'] ?? ''));
        if (!isset($bookable[$date])) {
            return 'この日付は予約できません。最新の画面から選び直してください。';
        }
        $check = line_can_reserve('');
        if (empty($check['ok'])) {
            return (string) ($check['message'] ?? 'まだ予約の時間の前です。');
        }
        if ($name === '' || $food === '') {
            return '名前とメニューを確認してください。';
        }
        foreach ($incoming as $other) {
            if (!is_array($other) || (string) ($other['id'] ?? '') === $id) {
                continue;
            }
            if ((string) ($other['date'] ?? '') !== $date) {
                continue;
            }
            $leftSub = trim((string) ($row['googleSub'] ?? ''));
            $rightSub = trim((string) ($other['googleSub'] ?? ''));
            $leftLine = trim((string) ($row['lineUserId'] ?? ''));
            $rightLine = trim((string) ($other['lineUserId'] ?? ''));
            $sameSub = $leftSub !== '' && $rightSub !== '' && hash_equals($leftSub, $rightSub);
            $sameLine = $leftLine !== '' && $rightLine !== '' && hash_equals($leftLine, $rightLine);
            $bothLegacy = $leftSub === '' && $rightSub === '' && $leftLine === '' && $rightLine === '';
            if ($sameSub || $sameLine || ($bothLegacy && trim((string) ($other['name'] ?? '')) === $name)) {
                return '同じ日に、同じ人の予約が重なっています。';
            }
        }
    }
    return '';
}

function line_clear_flow($user) {
    $user['flowId'] = '';
    $user['flowUntil'] = 0;
    $user['pendingFood'] = '';
    $user['reserveDate'] = '';
    $user['step'] = 'done';
    return $user;
}

function line_events() {
    $map = [];
    $rows = line_read_json(line_data_dir() . '/events.json', []);
    foreach ($rows as $row) {
        if (is_array($row) && !empty($row['date'])) {
            $map[$row['date']] = (string) ($row['message'] ?? '');
        }
    }
    return $map;
}

function line_menus() {
    $rows = line_read_json(line_data_dir() . '/menu.json', []);
    return is_array($rows) ? $rows : [];
}

function line_slots() {
    $times = line_read_json(line_data_dir() . '/reservation-times.json', []);
    if (!is_array($times) || empty($times['enabled'])) {
        return null;
    }
    $slots = $times['timeSlots'] ?? [];
    if (!is_array($slots) || count($slots) === 0) {
        return null;
    }
    $clean = [];
    foreach ($slots as $slot) {
        $start = trim((string) ($slot['startTime'] ?? ''));
        $end = trim((string) ($slot['endTime'] ?? ''));
        if ($start !== '' && $end !== '') {
            $clean[] = ['startTime' => $start, 'endTime' => $end];
        }
    }
    return count($clean) ? $clean : null;
}

function line_sub_minutes($hhmm, $minutes) {
    $parts = explode(':', $hhmm);
    $total = ((int) ($parts[0] ?? 0)) * 60 + ((int) ($parts[1] ?? 0)) - (int) $minutes;
    if ($total < 0) {
        $total = 0;
    }
    return sprintf('%02d:%02d', intdiv($total, 60), $total % 60);
}

function line_is_early_user($userId, $date = null) {
    $date = $date ?: date('Y-m-d');
    $budget = line_budget();
    $ids = $budget['days'][$date]['sentIds'] ?? [];
    return is_array($ids) && in_array($userId, $ids, true);
}

function line_can_reserve($userId) {
    $settings = line_settings();
    return line_reserve_decision(date('H:i'), line_send_time(), line_slots(), !empty($settings['earlyEnabled']));
}

function line_hours_text() {
    $slots = line_slots();
    if ($slots === null) {
        return '予約の時間は、いま制限なしだよ。';
    }
    $parts = [];
    foreach ($slots as $slot) {
        $parts[] = $slot['startTime'] . '〜' . $slot['endTime'];
    }
    return '予約できる時間は ' . implode('、', $parts) . ' だよ。';
}

function line_quick($items) {
    $out = [];
    foreach ($items as $item) {
        $out[] = [
            'type' => 'action',
            'action' => [
                'type' => 'postback',
                'label' => line_cut($item[0], 20),
                'data' => $item[1],
                'displayText' => line_cut($item[2] ?? $item[0], 20),
            ],
        ];
    }
    return ['items' => $out];
}

function line_home_quick() {
    return line_quick([
        ['きょうの定食', 'home:today', 'きょうの定食'],
        ['予約する', 'menu:reserve', '予約する'],
        ['今週の定食', 'home:week', '今週の定食'],
        ['予約を確認', 'home:check', '予約を確認'],
        ['質問する', 'home:ask', '質問する'],
        ['答えを直す', 'home:redo', '答えを直す'],
    ]);
}

function line_text($text, $quick = null) {
    $message = ['type' => 'text', 'text' => line_cut($text, 4900)];
    if ($quick) {
        $message['quickReply'] = $quick;
    }
    return $message;
}

function line_flex_message($alt, $bubble) {
    return [
        'type' => 'flex',
        'altText' => line_cut($alt, 400),
        'contents' => $bubble,
    ];
}

function line_postback_button($label, $data, $primary = false) {
    $shown = line_cut($label, 20);
    $button = [
        'type' => 'button',
        'style' => $primary ? 'primary' : 'secondary',
        'height' => 'md',
        'flex' => 1,
        'action' => [
            'type' => 'postback',
            'label' => $shown,
            'data' => $data,
            'displayText' => $shown,
        ],
    ];
    if ($primary) {
        $button['color'] = '#06C755';
    }
    return $button;
}

function line_button_rows($buttons, $columns) {
    if (!count($buttons)) {
        return [];
    }
    if ($columns < 2) {
        return [[
            'type' => 'box',
            'layout' => 'vertical',
            'spacing' => 'sm',
            'contents' => $buttons,
        ]];
    }
    $rows = [];
    $chunk = [];
    foreach ($buttons as $button) {
        $chunk[] = $button;
        if (count($chunk) === $columns) {
            $rows[] = [
                'type' => 'box',
                'layout' => 'horizontal',
                'spacing' => 'sm',
                'contents' => $chunk,
            ];
            $chunk = [];
        }
    }
    if (count($chunk)) {
        $chunk[] = ['type' => 'filler', 'flex' => 1];
        $rows[] = [
            'type' => 'box',
            'layout' => 'horizontal',
            'spacing' => 'sm',
            'contents' => $chunk,
        ];
    }
    return $rows;
}

function line_survey_card($stepLabel, $title, $note, $buttons, $columns, $leadingButtons = [], $footerButton = null) {
    $contents = [[
        'type' => 'text',
        'text' => $note,
        'size' => 'sm',
        'color' => '#555555',
        'wrap' => true,
    ]];
    foreach ($leadingButtons as $button) {
        $contents[] = [
            'type' => 'box',
            'layout' => 'vertical',
            'contents' => [$button],
        ];
    }
    foreach (line_button_rows($buttons, $columns) as $row) {
        $contents[] = $row;
    }
    $bubble = [
        'type' => 'bubble',
        'size' => 'mega',
        'header' => [
            'type' => 'box',
            'layout' => 'vertical',
            'backgroundColor' => '#FFE3C2',
            'paddingTop' => '14px',
            'paddingBottom' => '14px',
            'paddingStart' => '16px',
            'paddingEnd' => '16px',
            'contents' => [
                ['type' => 'text', 'text' => $stepLabel, 'size' => 'sm', 'color' => '#9A4B12'],
                ['type' => 'text', 'text' => $title, 'weight' => 'bold', 'size' => 'xl', 'color' => '#3D2914', 'wrap' => true],
            ],
        ],
        'body' => [
            'type' => 'box',
            'layout' => 'vertical',
            'spacing' => 'md',
            'contents' => $contents,
        ],
    ];
    if ($footerButton) {
        $bubble['footer'] = [
            'type' => 'box',
            'layout' => 'vertical',
            'contents' => [$footerButton],
        ];
    }
    return line_flex_message($stepLabel . ' ' . $title, $bubble);
}

function line_home_menu($title, $note) {
    return line_survey_card('メニュー', $title, $note, [
        line_postback_button('予約する', 'menu:reserve', true),
        line_postback_button('予約を確認', 'home:check', false),
        line_postback_button('きょうの定食', 'home:today', false),
        line_postback_button('今週の定食', 'home:week', false),
        line_postback_button('質問する', 'home:ask', false),
        line_postback_button('答えを直す', 'home:redo', false),
    ], 2);
}

function line_attach_home($messages, $user) {
    if (line_rich_menu_ready() || ($user['step'] ?? '') !== 'done' || count($messages) === 0) {
        return $messages;
    }
    foreach ($messages as $message) {
        if (($message['type'] ?? '') === 'flex') {
            return $messages;
        }
    }
    $messages[] = line_home_menu('メニュー', '色のついたボタンから選んでね。');
    return $messages;
}

function line_calendar_url($user) {
    $base = line_site_base();
    $key = is_array($user) ? (string) ($user['viewKey'] ?? '') : '';
    if ($base === '' || $key === '') {
        return '';
    }
    return $base . '/line.html?key=' . rawurlencode($key);
}

function line_uri_button($label, $url) {
    return [
        'type' => 'button',
        'style' => 'primary',
        'color' => '#14B8A6',
        'height' => 'md',
        'action' => [
            'type' => 'uri',
            'label' => line_cut($label, 20),
            'uri' => $url,
        ],
    ];
}

function line_rich_menu_log($stage, $detail = '') {
    // Keep rich-menu diagnostics separate from the messaging budget's lastError.
    $file = line_data_dir() . '/rich-menu-debug.json';
    $rows = line_read_json($file, []);
    if (!is_array($rows)) $rows = [];
    $rows[] = [
        'time' => date('c'),
        'stage' => (string) $stage,
        'detail' => line_cut((string) $detail, 500),
    ];
    line_write_json($file, array_slice($rows, -30));
}

function line_menu_version() {
    return 'v9';
}

function line_rich_menu_ready() {
    $saved = line_read_json(line_data_dir() . '/rich-menu.json', []);
    return is_array($saved) && ($saved['version'] ?? '') === line_menu_version() && ($saved['id'] ?? '') !== '' && !empty($saved['defaultCleared']);
}

function line_clear_default_menu() {
    $res = line_http('https://api.line.me/v2/bot/user/all/richmenu', 'DELETE', null, '');
    return $res[0] || (int) ($res[2] ?? 0) === 404;
}

function line_remember_menu($id) {
    $old = line_read_json(line_data_dir() . '/rich-menu.json', []);
    $payload = [
        'version' => line_menu_version(),
        'id' => $id,
        'defaultCleared' => line_clear_default_menu(),
    ];
    if (is_array($old) && !empty($old['id']) && (string) $old['id'] !== (string) $id) {
        $payload['previousId'] = (string) $old['id'];
        $payload['previousVersion'] = (string) ($old['version'] ?? '');
    }
    line_write_json(line_data_dir() . '/rich-menu.json', $payload);
}

function line_survey_finished($user) {
    return in_array((string) ($user['step'] ?? ''), ['done', 'pick', 'confirm'], true);
}

function line_sync_user_menu($user) {
    $saved = line_read_json(line_data_dir() . '/rich-menu.json', []);
    $menuId = is_array($saved) ? (string) ($saved['id'] ?? '') : '';
    $userId = (string) ($user['userId'] ?? '');
    if ($menuId === '' || $userId === '' || ($saved['version'] ?? '') !== line_menu_version()) {
        line_rich_menu_log('link_skipped', 'menuId=' . ($menuId !== '' ? 'present' : 'missing') . ', userId=' . ($userId !== '' ? 'present' : 'missing') . ', version=' . (string) ($saved['version'] ?? ''));
        return;
    }
    $want = line_survey_finished($user);
    if (!empty($user['menuOn']) === $want && ($user['menuVersion'] ?? '') === line_menu_version()) {
        return;
    }
    $base = 'https://api.line.me/v2/bot/user/' . rawurlencode($userId) . '/richmenu';
    if ($want) {
        $res = line_http($base . '/' . rawurlencode($menuId), 'POST', '{}', 'application/json');
        if (!$res[0]) {
            line_rich_menu_log('link_failed', 'HTTP ' . $res[2] . ' ' . $res[1]);
            return;
        }
        line_rich_menu_log('link_ok', 'HTTP ' . $res[2]);
    } else {
        $res = line_http($base, 'DELETE', null, '');
        if (!$res[0] && (int) ($res[2] ?? 0) !== 404) {
            return;
        }
    }
    $users = line_users();
    if (!isset($users[$userId]) || !is_array($users[$userId])) {
        return;
    }
    $users[$userId]['menuOn'] = $want;
    $users[$userId]['menuVersion'] = line_menu_version();
    line_save_users($users);
}

function line_http($url, $method, $body, $contentType) {
    $token = line_secret()['channelAccessToken'];
    if ($token === '' || !function_exists('curl_init')) {
        return [false, 'トークンが未設定です', 0];
    }
    $headers = ['Authorization: Bearer ' . $token];
    if ($contentType !== '') {
        $headers[] = 'Content-Type: ' . $contentType;
    }
    $ch = curl_init($url);
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
    ];
    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $options);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($res === false || $code === 0) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    }
    curl_close($ch);
    return [$code >= 200 && $code < 300, (string) $res, $code];
}

function line_ensure_rich_menu() {
    $saved = line_read_json(line_data_dir() . '/rich-menu.json', []);
    if (line_rich_menu_ready()) {
        return;
    }
    if (line_secret()['channelAccessToken'] === '') {
        line_rich_menu_log('token_missing');
        return;
    }
    if (is_array($saved) && (int) ($saved['retryAfter'] ?? 0) > time()) {
        line_rich_menu_log('retry_wait', date('c', (int) $saved['retryAfter']));
        return;
    }
    $list = line_http('https://api.line.me/v2/bot/richmenu/list', 'GET', null, '');
    if (!$list[0]) line_rich_menu_log('list_failed', 'HTTP ' . $list[2] . ' ' . $list[1]);
    $existing = '';
    if ($list[0]) {
        $decoded = json_decode($list[1], true);
        foreach (($decoded['richmenus'] ?? []) as $menu) {
            if (is_array($menu) && ($menu['name'] ?? '') === 'cafeteria-v9' && !empty($menu['richMenuId'])) {
                $existing = (string) $menu['richMenuId'];
                break;
            }
        }
    }
    if ($existing !== '') {
        line_rich_menu_log('existing_found', 'cafeteria-v9');
        line_remember_menu($existing);
        return;
    }
    $image = __DIR__ . '/../images/rich-menu.png';
    if (!is_file($image)) {
        line_rich_menu_log('image_missing', $image);
        return;
    }
    $padX = 18;
    $gapX = 14;
    $padY = 16;
    $gapY = 11;
    $cellW = 812;
    $cellH = 400;
    $actions = [
        ['menu:reserve', '予約する'],
        ['home:check', '予約を確認'],
        ['home:today', 'きょうの定食'],
        ['home:calendar', 'カレンダー'],
        ['home:ask', '質問する'],
        ['home:redo', '答えを直す'],
    ];
    $areas = [];
    foreach ($actions as $i => $action) {
        $col = $i % 3;
        $row = intdiv($i, 3);
        $areas[] = [
            'bounds' => [
                'x' => $padX + $col * ($cellW + $gapX),
                'y' => $padY + $row * ($cellH + $gapY),
                'width' => $cellW,
                'height' => $cellH,
            ],
            'action' => [
                'type' => 'postback',
                'data' => $action[0],
                'displayText' => $action[1],
            ],
        ];
    }
    $created = line_api('https://api.line.me/v2/bot/richmenu', [
        'size' => ['width' => 2500, 'height' => 843],
        'selected' => false,
        'name' => 'cafeteria-v9',
        'chatBarText' => 'メニュー',
        'areas' => $areas,
    ]);
    if (!$created[0]) {
        line_rich_menu_log('create_failed', 'HTTP ' . $created[2] . ' ' . $created[1]);
        line_write_json(line_data_dir() . '/rich-menu.json', ['version' => '', 'id' => '', 'retryAfter' => time() + 600]);
        return;
    }
    $meta = json_decode($created[1], true);
    $id = is_array($meta) ? (string) ($meta['richMenuId'] ?? '') : '';
    if ($id === '') {
        line_rich_menu_log('create_no_id', $created[1]);
        return;
    }
    $bin = file_get_contents($image);
    $uploaded = line_http('https://api-data.line.me/v2/bot/richmenu/' . rawurlencode($id) . '/content', 'POST', $bin, 'image/png');
    if (!$uploaded[0]) {
        line_rich_menu_log('upload_failed', 'HTTP ' . $uploaded[2] . ' ' . $uploaded[1] . ', bytes=' . strlen((string) $bin));
        line_http('https://api.line.me/v2/bot/richmenu/' . rawurlencode($id), 'DELETE', null, '');
        line_write_json(line_data_dir() . '/rich-menu.json', ['version' => '', 'id' => '', 'retryAfter' => time() + 600]);
        return;
    }
    line_rich_menu_log('upload_ok', 'bytes=' . strlen((string) $bin));
    line_remember_menu($id);
}

function line_api($url, $payload) {
    $token = line_secret()['channelAccessToken'];
    if ($token === '') {
        return [false, 'トークンが未設定です', 0];
    }
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $headers = "Content-Type: application/json\r\nAuthorization: Bearer " . $token . "\r\n";
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($res === false || $code === 0) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            $res = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        }
        curl_close($ch);
        $ok = $code >= 200 && $code < 300;
        if (!$ok) {
            $budget = line_budget();
            $budget['lastError'] = line_cut('LINE API ' . $code . ' ' . (string) $res, 300);
            line_save_budget($budget);
        }
        return [$ok, (string) $res, $code];
    }
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => $headers,
            'content' => $body,
            'timeout' => 12,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $res = @file_get_contents($url, false, $context);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $code = (int) $m[1];
    }
    if ($res === false || $code === 0) {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => $headers,
                'content' => $body,
                'timeout' => 12,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);
        $res = @file_get_contents($url, false, $context);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
    }
    $ok = $code >= 200 && $code < 300;
    if (!$ok) {
        $budget = line_budget();
        $budget['lastError'] = line_cut('LINE API ' . $code . ' ' . (string) $res, 300);
        line_save_budget($budget);
    }
    return [$ok, (string) $res, $code];
}

function line_deliver($replyToken, $to, $messages, $allowPush) {
    $messages = array_slice(array_values($messages), 0, 5);
    if (!count($messages)) {
        return [false, 'empty', 0];
    }
    $result = [false, 'reply token empty', 0];
    if ($replyToken !== '') {
        $result = line_reply($replyToken, $messages);
        if ($result[0]) {
            $budget = line_budget();
            $budget['lastError'] = '';
            line_save_budget($budget);
            return $result;
        }
    }
    if ($allowPush && $to !== '') {
        return line_push_one($to, $messages);
    }
    return $result;
}

function line_reply($token, $messages) {
    if (!$token) {
        return [false, 'reply token empty', 0];
    }
    return line_api('https://api.line.me/v2/bot/message/reply', [
        'replyToken' => $token,
        'messages' => array_slice($messages, 0, 5),
    ]);
}

function line_push_notice($to, $messages, $plain) {
    $pushed = line_push_one($to, $messages);
    if (!empty($pushed[0]) || (int) ($pushed[2] ?? 0) !== 400) {
        return $pushed;
    }
    return line_push_one($to, [line_text($plain)]);
}

function line_push_one($to, $messages) {
    $settings = line_settings();
    $budget = line_budget();
    if ($budget['sent'] >= (int) $settings['monthlyLimit']) {
        return [false, '今月の200通に達しました', 0];
    }
    $result = line_api('https://api.line.me/v2/bot/message/push', [
        'to' => $to,
        'messages' => array_slice($messages, 0, 5),
    ]);
    if ($result[0]) {
        $budget['sent']++;
        $budget['lastError'] = '';
        line_save_budget($budget);
    } else {
        $budget['lastError'] = line_cut($result[1], 300);
        line_save_budget($budget);
    }
    return $result;
}

function line_header($name) {
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (!empty($_SERVER[$serverKey])) {
        return trim((string) $_SERVER[$serverKey]);
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return trim((string) $value);
            }
        }
    }
    return '';
}

function line_verify_signature($body) {
    $secret = line_secret()['channelSecret'];
    if ($secret === '') {
        return false;
    }
    $header = line_header('X-Line-Signature');
    if ($header === '') {
        return false;
    }
    $hash = base64_encode(hash_hmac('sha256', $body, $secret, true));
    return hash_equals($hash, $header);
}

function line_ensure_sales() {
    if (!defined('SALES_DATA_INTERNAL')) {
        define('SALES_DATA_INTERNAL', true);
    }
    require_once __DIR__ . '/sales-data.php';
}

function line_with_lock($callback) {
    $fp = fopen(line_data_dir() . '/line.lock', 'c');
    if ($fp === false) {
        return $callback();
    }
    flock($fp, LOCK_EX);
    try {
        return $callback();
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function line_reservation_owner($owner) {
    $owner = is_array($owner) ? $owner : [];
    $lineUserId = trim((string) ($owner['lineUserId'] ?? ''));
    $googleSub = trim((string) ($owner['googleSub'] ?? ''));
    if (!function_exists('auth_sub_for_line')) {
        require_once __DIR__ . '/auth-lib.php';
    }
    if ($googleSub === '' && $lineUserId !== '') {
        $googleSub = auth_sub_for_line($lineUserId);
    }
    if ($lineUserId === '' && $googleSub !== '') {
        $lineUserId = auth_line_for_sub($googleSub);
    }
    $source = (string) ($owner['source'] ?? 'line');
    if ($source !== 'web' && $source !== 'line') {
        $source = 'line';
    }
    return [$googleSub, $lineUserId, $source];
}

function line_create_reservation($name, $food, $date = null, $owner = []) {
    try {
        return line_with_lock(function () use ($name, $food, $date, $owner) {
        line_ensure_sales();
        [$googleSub, $lineUserId, $source] = line_reservation_owner($owner);
        $check = line_can_reserve($lineUserId);
        if (empty($check['ok'])) {
            return ['ok' => false, 'message' => (string) ($check['message'] ?? 'まだ予約の時間の前だよ。')];
        }
        $today = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : date('Y-m-d');
        if (!in_array($today, line_bookable_dates(), true)) {
            return ['ok' => false, 'message' => 'この日付は予約できないよ。最新のメニューから選び直してね。'];
        }
        $menus = line_menus();
        $index = null;
        foreach ($menus as $i => $menu) {
            if (($menu['name'] ?? '') === $food) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            return ['ok' => false, 'message' => 'そのメニューはいま出せないよ。別のものを選んでね。'];
        }
        $stock = $menus[$index]['stock'] ?? 0;
        if ((int) $stock !== -1 && (int) $stock <= 0) {
            return ['ok' => false, 'message' => 'そのメニューは売り切れだよ。'];
        }
        $existing = getAllReservations();
        foreach ($existing as $row) {
            if (!is_array($row) || ($row['date'] ?? '') !== $today) {
                continue;
            }
            if (auth_same_owner($row, $googleSub, $lineUserId)) {
                $num = sprintf('%03d', (int) ($row['reservationNumber'] ?? 0));
                return ['ok' => false, 'message' => line_date_caption($today) . 'はもう予約してあるよ。番号は ' . $num . ' だよ。'];
            }
        }
        $used = [];
        foreach ($existing as $row) {
            if (!is_array($row) || ($row['date'] ?? '') !== $today) {
                continue;
            }
            $used[(int) ($row['reservationNumber'] ?? 0)] = true;
        }
        $number = null;
        for ($n = 1; $n <= 999; $n++) {
            if (!isset($used[$n])) {
                $number = $n;
                break;
            }
        }
        if ($number === null) {
            return ['ok' => false, 'message' => 'きょうの予約がいっぱいだよ。食堂の人に聞いてね。'];
        }
        $reservation = [
            'id' => (int) round(microtime(true) * 1000),
            'reservationId' => bin2hex(random_bytes(8)),
            'date' => $today,
            'time' => date('H:i'),
            'name' => $name,
            'studentClass' => '',
            'people' => 1,
            'food' => $food,
            'reservationNumber' => $number,
            'source' => $source,
            'googleSub' => $googleSub,
            'lineUserId' => $lineUserId,
            'verified' => false,
        ];
        if (!addReservationDetail($reservation)) {
            return ['ok' => false, 'message' => '予約を保存できなかったよ。もう一度押してね。'];
        }
        if ((int) $stock !== -1) {
            $menus[$index]['stock'] = (int) $stock - 1;
            line_write_json(line_data_dir() . '/menu.json', $menus);
        }
        return [
            'ok' => true,
            'number' => $number,
            'food' => $food,
            'name' => $name,
            'date' => $today,
            'time' => $reservation['time'],
        ];
        });
    } catch (Throwable $e) {
        $budget = line_budget();
        $budget['lastError'] = line_cut($e->getMessage(), 300);
        line_save_budget($budget);
        return ['ok' => false, 'message' => '予約を保存できなかったよ。もう一度押してね。'];
    }
}

function line_cancel_owned_reservation($googleSub, $reservationId) {
    $googleSub = trim((string) $googleSub);
    $reservationId = trim((string) $reservationId);
    if ($googleSub === '' || $reservationId === '' || strlen($reservationId) > 80) {
        return ['ok' => false, 'status' => 400, 'message' => 'キャンセルする予約を確認できませんでした。'];
    }
    try {
        return line_with_lock(function () use ($googleSub, $reservationId) {
            line_ensure_sales();
            $lineUserId = function_exists('auth_line_for_sub') ? auth_line_for_sub($googleSub) : '';
            $file = salesDataFile();
            $salesData = readJsonSafe($file);
            if (!empty($GLOBALS['sales_read_error'])) {
                return ['ok' => false, 'status' => 503, 'message' => '予約を読み込めませんでした。時間をおいてもう一度お試しください。'];
            }
            $foundDate = '';
            $found = null;
            foreach ($salesData as $date => $day) {
                if (!is_array($day) || !is_array($day['reservationList'] ?? null)) {
                    continue;
                }
                foreach ($day['reservationList'] as $row) {
                    if (!is_array($row) || !auth_same_owner($row, $googleSub, $lineUserId)) {
                        continue;
                    }
                    $ids = [(string) ($row['reservationId'] ?? ''), (string) ($row['id'] ?? '')];
                    if (!in_array($reservationId, $ids, true)) {
                        continue;
                    }
                    $foundDate = (string) $date;
                    $found = $row;
                    break 2;
                }
            }
            if ($found === null) {
                return ['ok' => false, 'status' => 404, 'message' => 'その予約は見つかりませんでした。'];
            }
            $verified = isset($found['verified']) && ($found['verified'] === true || $found['verified'] === 'true' || $found['verified'] === 1);
            $received = isset($found['received']) && ($found['received'] === true || $found['received'] === 'true' || $found['received'] === 1);
            if ($verified || $received) {
                return ['ok' => false, 'status' => 400, 'message' => 'すでに確認済みの予約は、ここではキャンセルできません。'];
            }
            if ((string) ($found['date'] ?? '') < date('Y-m-d')) {
                return ['ok' => false, 'status' => 400, 'message' => '過ぎた日の予約はキャンセルできません。'];
            }
            $kept = [];
            foreach ($salesData[$foundDate]['reservationList'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $ids = [(string) ($row['reservationId'] ?? ''), (string) ($row['id'] ?? '')];
                if (in_array($reservationId, $ids, true) && auth_same_owner($row, $googleSub, $lineUserId)) {
                    continue;
                }
                $kept[] = $row;
            }
            $salesData[$foundDate]['reservationList'] = $kept;
            $salesData[$foundDate]['reservations'] = 0;
            $salesData[$foundDate]['people'] = 0;
            $salesData[$foundDate]['menuSales'] = [];
            foreach ($kept as $row) {
                $people = (int) ($row['people'] ?? 1);
                $salesData[$foundDate]['reservations'] += $people;
                $rowVerified = isset($row['verified']) && ($row['verified'] === true || $row['verified'] === 'true' || $row['verified'] === 1);
                if ($rowVerified) {
                    $salesData[$foundDate]['people'] += $people;
                    $rowFood = (string) ($row['food'] ?? '');
                    if ($rowFood !== '') {
                        if (!isset($salesData[$foundDate]['menuSales'][$rowFood])) {
                            $salesData[$foundDate]['menuSales'][$rowFood] = 0;
                        }
                        $salesData[$foundDate]['menuSales'][$rowFood] += $people;
                    }
                }
            }
            if (!writeJsonSafe($file, $salesData)) {
                return ['ok' => false, 'status' => 503, 'message' => 'キャンセルを保存できませんでした。もう一度お試しください。'];
            }
            $food = (string) ($found['food'] ?? '');
            if ($food !== '') {
                $menus = line_menus();
                foreach ($menus as $i => $menu) {
                    if (($menu['name'] ?? '') !== $food) {
                        continue;
                    }
                    if ((int) ($menu['stock'] ?? 0) !== -1) {
                        $menus[$i]['stock'] = (int) $menu['stock'] + 1;
                        line_write_json(line_data_dir() . '/menu.json', $menus);
                    }
                    break;
                }
            }
            return ['ok' => true];
        });
    } catch (Throwable $e) {
        return ['ok' => false, 'status' => 500, 'message' => 'キャンセルできませんでした。もう一度お試しください。'];
    }
}

function line_find_reservation($name, $date, $lineUserId = '') {
    line_ensure_sales();
    $lineUserId = trim((string) $lineUserId);
    $fallback = null;
    foreach (getAllReservations() as $row) {
        if (!is_array($row) || ($row['date'] ?? '') !== $date) {
            continue;
        }
        if ($lineUserId !== '' && hash_equals($lineUserId, trim((string) ($row['lineUserId'] ?? '')))) {
            return $row;
        }
        $legacy = trim((string) ($row['lineUserId'] ?? '')) === '' && trim((string) ($row['googleSub'] ?? '')) === '';
        if ($fallback === null && $legacy && trim((string) ($row['name'] ?? '')) === $name) {
            $fallback = $row;
        }
    }
    return $fallback;
}

function line_user_by_key($key) {
    if ($key === '') {
        return null;
    }
    foreach (line_users() as $user) {
        if (is_array($user) && isset($user['viewKey']) && hash_equals((string) $user['viewKey'], $key)) {
            return $user;
        }
    }
    return null;
}

function line_span_dates($today, $offset = 0) {
    $today = (string) $today;
    $stamp = strtotime($today . ' 00:00:00');
    if ($stamp === false) {
        $stamp = strtotime(date('Y-m-d') . ' 00:00:00');
    }
    $offset = (int) $offset;
    if ($offset > 180) {
        $offset = 180;
    }
    if ($offset < -180) {
        $offset = -180;
    }
    $anchor = strtotime(($offset >= 0 ? '+' : '') . $offset . ' day', $stamp);
    $start = strtotime('-7 day', $anchor);
    $dates = [];
    for ($i = 0; $i < 15; $i++) {
        $dates[] = date('Y-m-d', strtotime('+' . $i . ' day', $start));
    }
    return $dates;
}

function line_calendar($user, $offset = 0) {
    $today = date('Y-m-d');
    $dates = line_span_dates($today, $offset);
    $events = line_events();
    $names = ['日', '月', '火', '水', '木', '金', '土'];
    $days = [];
    foreach ($dates as $date) {
        $when = strtotime($date . ' 00:00:00');
        $food = line_daily_food($date);
        $holiday = line_holiday($date);
        $liked = false;
        if ($user && $food !== '' && $holiday === null) {
            $liked = line_score_user($user, $food) > 0;
        }
        $days[] = [
            'date' => $date,
            'day' => (int) date('j', $when),
            'month' => (int) date('n', $when),
            'year' => (int) date('Y', $when),
            'weekday' => $names[(int) date('w', $when)],
            'food' => $food,
            'holiday' => $holiday,
            'event' => $events[$date] ?? '',
            'liked' => $liked,
            'today' => $date === $today,
            'past' => $date < $today,
        ];
    }
    $name = '';
    if (is_array($user) && isset($user['name'])) {
        $name = (string) $user['name'];
    }
    $offset = (int) $offset;
    if ($offset > 180) {
        $offset = 180;
    }
    if ($offset < -180) {
        $offset = -180;
    }
    return [
        'mode' => 'span',
        'offset' => $offset,
        'today' => $today,
        'start' => $dates[0],
        'end' => $dates[count($dates) - 1],
        'year' => (int) date('Y'),
        'month' => (int) date('n'),
        'name' => $name,
        'days' => $days,
    ];
}

function line_week_text($user) {
    $lines = [];
    $start = new DateTime('today');
    for ($i = 0; $i < 7; $i++) {
        $date = $start->format('Y-m-d');
        $label = $start->format('n/j');
        $holiday = line_holiday($date);
        if (line_is_closed_day($date)) {
            $lines[] = $label . '　休み' . ($holiday !== null && $holiday !== '' ? '（' . $holiday . '）' : '');
        } else {
            $food = line_daily_food($date);
            if ($food === '') {
                $lines[] = $label . '　定食はまだないよ';
            } else {
                $mark = ($user && line_score_user($user, $food) > 0) ? '　★好きそう' : '';
                $lines[] = $label . '　' . $food . $mark;
            }
        }
        $start->modify('+1 day');
    }
    return "これからの定食だよ。\n★は、好きそうな日だよ。\n\n" . implode("\n", $lines);
}

function line_calendar_message($user) {
    $note = line_week_text($user);
    $url = line_calendar_url($user);
    if ($url === '') {
        return [line_text($note)];
    }
    return [line_survey_card('カレンダー', 'これからの定食', $note, [], 1, [], line_uri_button('カレンダーを開く', $url))];
}

function line_today_text($user) {
    $today = date('Y-m-d');
    $holiday = line_holiday($today);
    if (line_is_closed_day($today)) {
        $reason = $holiday !== null ? $holiday : '休み';
        $next = line_next_open_date($today);
        $nextFood = $next !== '' ? line_daily_food($next) : '';
        $text = 'きょうは休みだよ。理由: ' . $reason . '。予約はできないよ。';
        if ($next !== '') {
            $text .= "\n" . line_date_caption($next) . 'の定食は' . ($nextFood !== '' ? '「' . $nextFood . '」だよ。' : 'まだ決まっていないよ。') . '予約はその日になってからね。';
        }
        return $text;
    }
    $food = line_daily_food($today);
    $text = $food !== '' ? 'きょうの定食は「' . $food . '」だよ。' : 'きょうの定食は、まだ決まっていないよ。';
    if ($user && $food !== '' && line_score_user($user, $food) > 0) {
        $text .= "\n★ 好きそうだよ。";
    }
    return $text . "\n" . line_hours_text() . "\n予約は、下のメニューの緑「予約する」から。";
}

function line_guess_allergens($food) {
    $food = (string) $food;
    $found = [];
    $add = function ($name) use (&$found) {
        if (!in_array($name, $found, true)) {
            $found[] = $name;
        }
    };
    if (preg_match('/カツオ|かつお|たたき|マグロ|まぐろ|魚|鮭|さけ|サバ|鯖|イワシ|いわし/u', $food)) {
        $add('魚');
        $add('小麦');
        $add('大豆');
    }
    if (preg_match('/カツオ|かつお|たたき|ごま|胡麻/u', $food)) {
        $add('ごま');
    }
    if (preg_match('/カツ|唐揚|から揚|揚げ|フライ|パン|うどん|ラーメン|そば|カレー/u', $food)) {
        $add('小麦');
    }
    if (preg_match('/卵|オム|親子/u', $food)) {
        $add('卵');
    }
    if (preg_match('/乳|チーズ|グラタン|クリーム/u', $food)) {
        $add('乳');
    }
    if (preg_match('/えび|エビ/u', $food)) {
        $add('えび');
    }
    if (preg_match('/かに|カニ/u', $food)) {
        $add('かに');
    }
    if (preg_match('/そば/u', $food) && mb_strpos($food, 'うどん') === false) {
        $add('そば');
    }
    if (preg_match('/さけ|鮭|サーモン/u', $food)) {
        $add('さけ');
    }
    if (preg_match('/さば|鯖/u', $food)) {
        $add('さば');
    }
    if (preg_match('/豚|生姜焼/u', $food)) {
        $add('豚肉');
        $add('小麦');
        $add('大豆');
    }
    if (preg_match('/鶏|チキン/u', $food)) {
        $add('鶏肉');
    }
    if (preg_match('/牛/u', $food)) {
        $add('牛肉');
    }
    return $found;
}

function line_allergy_text($user = null) {
    $data = line_read_json(line_data_dir() . '/allergies.json', []);
    $rows = $data['allergies'] ?? [];
    $today = date('Y-m-d');
    $date = line_is_closed_day($today) ? (line_next_open_date($today) ?: $today) : $today;
    $todayFood = line_daily_food($date);
    $hits = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $menu = (string) ($row['menu'] ?? '');
        if ($todayFood !== '' && (mb_strpos($todayFood, $menu) !== false || mb_strpos($menu, $todayFood) !== false)) {
            $hits[] = $menu . ': ' . implode('、', $row['allergens'] ?? []);
        }
    }
    $mine = [];
    if (is_array($user)) {
        foreach (($user['allergies'] ?? []) as $allergy) {
            $allergy = trim((string) $allergy);
            if ($allergy !== '') {
                $mine[] = $allergy;
            }
        }
    }
    $when = $date === $today ? 'きょう' : line_date_caption($date);
    if ($date !== $today) {
        $text = 'きょうは休みだよ。' . $when . 'の定食を見るね。';
        if ($todayFood !== '') {
            $text .= "\n定食: " . $todayFood;
        }
    } else {
        $text = '';
    }
    if (count($hits)) {
        $text .= ($text === '' ? '' : "\n") . $when . "の登録されているアレルギーだよ。\n" . implode("\n", $hits);
    } elseif ($todayFood !== '') {
        $guess = line_guess_allergens($todayFood);
        $text .= ($text === '' ? '' : "\n") . $when . 'の「' . $todayFood . '」に含まれていそうなもの（予想）: ' . (count($guess) ? implode('、', $guess) : '特定できない');
        $text .= "\nこれは登録された成分表ではなく、料理名からの予想だよ。入っていないとは言えないよ。";
    } else {
        $text .= ($text === '' ? '' : "\n") . $when . 'の定食のアレルギーは、ここにまだ入っていないよ。';
    }
    if (count($mine)) {
        $text .= "\nあなたが登録したアレルギー: " . implode('、', $mine);
    }
    return $text . "\n心配なときは食堂の人に聞いてね。";
}

function line_answer($text, $user) {
    if (preg_match('/アレルギ/u', $text)) {
        return line_allergy_text($user);
    }
    if (preg_match('/予約(を)?確認|番号/u', $text)) {
        return line_check_text($user);
    }
    if (preg_match('/予約/u', $text)) {
        return null;
    }
    if (preg_match('/今週|カレンダー/u', $text)) {
        return line_week_text($user);
    }
    if (preg_match('/今日|きょう|定食|メニュー|売切|売り切/u', $text)) {
        return line_today_text($user);
    }
    if (preg_match('/休み|営業|開い/u', $text)) {
        $holiday = line_holiday(date('Y-m-d'));
        if ($holiday !== null) {
            return 'きょうは休みだよ。理由: ' . $holiday;
        }
        return "きょうは営業しているよ。\n" . line_hours_text();
    }
    if (preg_match('/時間|何時/u', $text)) {
        return line_hours_text();
    }
    if (preg_match('/混|こみ|込/u', $text)) {
        return "混みぐあいは、その日の定食と今までの人数から食堂のページでも見られるよ。\n早めに行きたい日は、予約しておくと安心だよ。";
    }
    return false;
}

function line_check_text($user) {
    $name = trim((string) ($user['name'] ?? ''));
    if ($name === '') {
        return '先にアンケートでフルネームを入れてね。';
    }
    $row = line_find_reservation($name, date('Y-m-d'), (string) ($user['userId'] ?? ''));
    if (!$row) {
        return $name . 'さんの、きょうの予約はまだないよ。';
    }
    $num = sprintf('%03d', (int) ($row['reservationNumber'] ?? 0));
    return $name . "さんの予約だよ。\nメニュー: " . ($row['food'] ?? '') . "\n番号: " . $num;
}

function line_food_image_url($food) {
    $food = trim((string) $food);
    $base = line_site_base();
    if ($food === '' || $base === '' || strpos($base, 'https://') !== 0) {
        return '';
    }
    if (!function_exists('recommend_cached_image')) {
        require_once __DIR__ . '/recommend-lib.php';
    }
    $cached = recommend_cached_image($food);
    if (!is_array($cached) || ($cached['status'] ?? '') !== 'ready' || ($cached['url'] ?? '') === '') {
        if (function_exists('recommend_ensure_image')) {
            $ensured = recommend_ensure_image($food);
            $cached = is_array($ensured['image'] ?? null) ? $ensured['image'] : [];
        }
    }
    if (!is_array($cached) || ($cached['status'] ?? '') !== 'ready' || ($cached['url'] ?? '') === '') {
        return '';
    }
    return $base . '/api/menu-image.php?food=' . rawurlencode($food);
}

function line_reserve_prompt($user) {
    $check = line_can_reserve($user['userId'] ?? '');
    if (!$check['ok']) {
        return [line_text($check['message'])];
    }
    $dates = line_bookable_dates();
    $date = $dates[0] ?? '';
    if ($date === '') {
        $messages = [line_text(line_today_text($user))];
        $next = line_next_open_date();
        $nextFood = $next !== '' ? line_daily_food($next) : '';
        $imageUrl = $nextFood !== '' ? line_food_image_url($nextFood) : '';
        if ($imageUrl !== '' && $next !== '') {
            $messages[] = line_flex_message(line_date_caption($next) . 'の定食', [
                'type' => 'bubble',
                'hero' => [
                    'type' => 'image',
                    'url' => $imageUrl,
                    'size' => 'full',
                    'aspectRatio' => '20:13',
                    'aspectMode' => 'cover',
                ],
                'body' => [
                    'type' => 'box',
                    'layout' => 'vertical',
                    'contents' => [
                        ['type' => 'text', 'text' => line_date_caption($next) . 'の日替わり定食', 'weight' => 'bold', 'wrap' => true],
                        ['type' => 'text', 'text' => $nextFood, 'wrap' => true],
                        ['type' => 'text', 'text' => '予約は、その日になってからできます。', 'size' => 'sm', 'color' => '#666666', 'wrap' => true],
                    ],
                ],
            ]);
        }
        return $messages;
    }
    $choices = [];
    foreach (line_menus() as $menu) {
        $stock = $menu['stock'] ?? 0;
        if ((int) $stock === -1 || (int) $stock > 0) {
            $choices[] = (string) ($menu['name'] ?? '');
        }
    }
    $choices = array_values(array_filter($choices));
    if (!count($choices)) {
        return [line_text('いま予約できるメニューがないよ。')];
    }
    $user = line_new_flow($user);
    $user['reserveDate'] = $date;
    $user['choices'] = array_slice($choices, 0, 10);
    $user['step'] = 'pick';
    line_store_user($user);
    $dailyFood = line_daily_food($date);
    $caption = line_date_caption($date);
    $flowId = (string) $user['flowId'];
    $bubbles = [];
    foreach ($user['choices'] as $name) {
        $stockText = '残りの数は、選んだあとに確認できるよ。';
        foreach (line_menus() as $menu) {
            if (($menu['name'] ?? '') === $name) {
                $stock = $menu['stock'] ?? 0;
                $stockText = ((int) $stock === -1) ? '数の制限なし' : ('残り ' . (int) $stock);
            }
        }
        $daily = mb_strpos($name, '日替わり') !== false;
        $pictureFood = $daily ? $dailyFood : $name;
        $detail = $daily
            ? ($caption . 'の日替わり定食：' . ($dailyFood !== '' ? $dailyFood : 'まだ決まっていません'))
            : $stockText;
        $bubble = [
            'type' => 'bubble',
            'size' => 'mega',
            'body' => [
                'type' => 'box',
                'layout' => 'vertical',
                'spacing' => 'md',
                'contents' => [
                    ['type' => 'text', 'text' => $caption, 'size' => 'xs', 'color' => '#3A7D44'],
                    ['type' => 'text', 'text' => $name, 'weight' => 'bold', 'size' => 'xl', 'wrap' => true, 'color' => '#17301C'],
                    ['type' => 'text', 'text' => $detail, 'size' => 'sm', 'color' => '#666666', 'wrap' => true],
                    line_postback_button('これを予約', 'pick:' . $flowId . ':' . rawurlencode($name), true),
                ],
            ],
        ];
        $imageUrl = ($daily && $dailyFood === '') ? '' : line_food_image_url($pictureFood);
        if ($imageUrl !== '') {
            $bubble['hero'] = [
                'type' => 'image',
                'url' => $imageUrl,
                'size' => 'full',
                'aspectRatio' => '20:13',
                'aspectMode' => 'cover',
            ];
        }
        $bubbles[] = $bubble;
    }
    $lead = $caption . 'の分を、' . ($user['name'] ?? '') . 'さんの名前で取るよ。横に送って選んでね。';
    if ($check['mode'] === 'early') {
        $lead = "きょうは早めに予約できるよ。\n" . $lead;
    }
    return [
        line_text($lead),
        line_flex_message('メニューを選んでね', ['type' => 'carousel', 'contents' => $bubbles]),
    ];
}

function line_confirm_prompt($user) {
    $food = (string) ($user['pendingFood'] ?? '');
    $name = (string) ($user['name'] ?? '');
    $date = (string) ($user['reserveDate'] ?? '');
    $flowId = (string) ($user['flowId'] ?? '');
    $daily = mb_strpos($food, '日替わり') !== false ? line_daily_food($date) : '';
    $body = $name . "さん\n" . ($date !== '' ? line_date_caption($date) . "\n" : '') . $food;
    if ($daily !== '') {
        $body .= "\n中身: " . $daily;
    }
    return [line_survey_card('確認', 'この内容で予約する？', $body, [
        line_postback_button('予約を確定', 'ok:' . $flowId . ':' . rawurlencode($food), true),
        line_postback_button('やめる', 'book:no:' . $flowId, false),
    ], 1)];
}

function line_book_food($user, $food) {
    $food = trim($food);
    $name = trim((string) ($user['name'] ?? ''));
    $date = (string) ($user['reserveDate'] ?? '');
    $check = line_can_reserve($user['userId'] ?? '');
    if (!$check['ok']) {
        $user = line_clear_flow($user);
        line_store_user($user);
        return [line_text($check['message'])];
    }
    if ($name === '' || $food === '' || $food !== (string) ($user['pendingFood'] ?? '') || !in_array($food, (array) ($user['choices'] ?? []), true)) {
        $user = line_clear_flow($user);
        line_store_user($user);
        return [line_text('もう一度、下のメニューの「予約する」から選んでね。')];
    }
    $made = line_create_reservation($name, $food, $date, [
        'lineUserId' => (string) ($user['userId'] ?? ''),
        'source' => 'line',
    ]);
    $user = line_clear_flow($user);
    if (!$made['ok']) {
        $user['pendingFood'] = $food;
    }
    line_store_user($user);
    if (!$made['ok']) {
        return [line_text($made['message'])];
    }
    $num = sprintf('%03d', (int) $made['number']);
    return [line_survey_card('予約できた', '番号 ' . $num, $name . "さん\n" . line_date_caption($date) . "\n" . $food . "\n\n受け取るとき、名前とこの番号を言ってね。", [], 1)];
}

function line_pick_users($food, $limit) {
    $budget = line_budget();
    $recent = [];
    $dates = array_keys($budget['days']);
    sort($dates);
    foreach (array_slice($dates, -3) as $date) {
        foreach (($budget['days'][$date]['sentIds'] ?? []) as $id) {
            $recent[$id] = true;
        }
    }
    $ranked = [];
    foreach (line_users() as $id => $user) {
        if (!is_array($user) || ($user['step'] ?? '') !== 'done' || empty($user['active'])) {
            continue;
        }
        $score = 2 + line_score_user($user, $food);
        if (isset($recent[$id])) {
            $score -= 2;
        }
        if ($score <= 0) {
            continue;
        }
        $ranked[] = ['id' => $id, 'user' => $user, 'score' => $score];
    }
    usort($ranked, function ($a, $b) {
        return $b['score'] <=> $a['score'];
    });
    return array_slice($ranked, 0, $limit);
}

function line_send_early($ignoreHour) {
    $settings = line_settings();
    $today = date('Y-m-d');
    $result = [
        'ok' => true,
        'sent' => 0,
        'reason' => '',
        'monthSent' => line_budget()['sent'],
        'limit' => 200,
        'food' => '',
        'people' => [],
    ];
    if (empty($settings['earlyEnabled'])) {
        $result['reason'] = 'ラッキー予約はオフです。';
        $result['lastError'] = (string) (line_budget()['lastError'] ?? '');
        return $result;
    }
    if (line_secret()['channelAccessToken'] === '') {
        $result['ok'] = false;
        $result['reason'] = 'LINEのトークンがまだありません。管理画面の「チャネルアクセストークン」を保存してください。';
        $result['lastError'] = (string) (line_budget()['lastError'] ?? '');
        return $result;
    }
    $weekday = (int) date('N');
    if ($weekday >= 6) {
        $result['reason'] = '土日は送りません。';
        $result['lastError'] = (string) (line_budget()['lastError'] ?? '');
        return $result;
    }
    $holiday = line_holiday($today);
    if ($holiday !== null) {
        $result['reason'] = 'きょうは休みなので送りません。';
        $result['lastError'] = (string) (line_budget()['lastError'] ?? '');
        return $result;
    }
    if (!$ignoreHour && date('H:i') < line_send_time()) {
        $result['reason'] = '送りは ' . line_send_time() . ' です。その前に送るときは「今すぐ送る」で、きょうの1回を使います。';
        $result['lastError'] = (string) (line_budget()['lastError'] ?? '');
        return $result;
    }
    $food = line_daily_food($today);
    $result['food'] = $food;
    if ($food === '') {
        $result['reason'] = 'きょうの定食がまだないので送りません。';
        $result['lastError'] = (string) (line_budget()['lastError'] ?? '');
        return $result;
    }
    return line_with_lock(function () use ($settings, $today, $food, $result, $ignoreHour) {
        $budget = line_budget();
        $day = $budget['days'][$today] ?? ['sentIds' => [], 'tries' => 0, 'closed' => false];
        $already = $day['sentIds'] ?? [];
        if (line_lucky_already_sent($day)) {
            $result['reason'] = 'きょうのラッキー予約はもう送っています。1日1回までです。';
            $result['monthSent'] = $budget['sent'];
            $result['sent'] = count($already);
            $result['lastError'] = (string) ($budget['lastError'] ?? '');
            return $result;
        }
        if (!empty($day['closed']) && count($already) === 0) {
            $day['closed'] = false;
        }
        if ($ignoreHour && count($already) === 0) {
            $day['tries'] = 0;
        }
        if ((int) ($day['tries'] ?? 0) >= 3 && !$ignoreHour) {
            $day['closed'] = true;
            $budget['days'][$today] = $day;
            line_save_budget($budget);
            $result['ok'] = false;
            $result['reason'] = 'きょうは3回送ろうとして届きませんでした。トークンを確認して「今すぐ送る」を押してください。';
            $result['lastError'] = (string) ($budget['lastError'] ?? '');
            return $result;
        }
        $picked = line_pick_users($food, (int) $settings['earlyCount']);
        $base = line_site_base();
        $attempted = false;
        foreach ($picked as $row) {
            $budget = line_budget();
            if ($budget['sent'] >= 200) {
                $result['reason'] = '今月の200通に達したので、ここまでです。';
                break;
            }
            if (in_array($row['id'], $already, true)) {
                continue;
            }
            $name = $row['user']['name'] ?? 'みんな';
            $note = line_food_note($food);
            $text = line_lucky_text($name, $food, $note, line_send_time());
            $key = $row['user']['viewKey'] ?? '';
            if ($key !== '' && $base !== '') {
                $text .= "\n\n星つきのカレンダー\n" . $base . '/line.html?key=' . rawurlencode($key);
            }
            $messages = [line_survey_card('ラッキー予約', $food, $text, [
                line_postback_button('予約する', 'menu:reserve', true),
            ], 1)];
            $attempted = true;
            $pushed = line_push_notice($row['id'], $messages, $text);
            $budget = line_budget();
            if ($pushed[0]) {
                $already[] = $row['id'];
                $result['sent']++;
                $result['people'][] = ['name' => $name, 'score' => $row['score']];
            } else {
                $result['ok'] = false;
                $result['reason'] = 'LINEが受け取りませんでした。' . line_cut((string) ($pushed[1] ?? ''), 180);
                break;
            }
        }
        if (!$attempted && $result['reason'] === '') {
            $result['reason'] = count($picked) === 0
                ? 'アンケートが終わった人がいないか、きょうの定食が苦手・アレルギーに当たる人だけなので送りません。'
                : '選んだ人には、きょうもう送っています。';
        }
        if ($attempted && !$result['ok']) {
            $day['tries'] = (int) ($day['tries'] ?? 0) + 1;
        }
        $day['sentIds'] = array_values($already);
        $day['closed'] = count($day['sentIds']) > 0;
        if ($day['closed']) {
            $day['sentAt'] = date('c');
            $day['sentTime'] = line_send_time();
        }
        if (!$result['ok'] && (int) ($day['tries'] ?? 0) >= 3 && !$ignoreHour) {
            $day['closed'] = true;
        }
        $day['food'] = $food;
        $budget = line_budget();
        $budget['days'][$today] = $day;
        line_save_budget($budget);
        $result['monthSent'] = $budget['sent'];
        $result['lastError'] = (string) ($budget['lastError'] ?? '');
        return $result;
    });
}

function line_preview() {
    $today = date('Y-m-d');
    $food = line_daily_food($today);
    $settings = line_settings();
    $people = [];
    if ($food !== '') {
        foreach (line_pick_users($food, (int) $settings['earlyCount']) as $row) {
            $people[] = [
                'name' => $row['user']['name'] ?? '',
                'likes' => $row['user']['likes'] ?? [],
                'score' => $row['score'],
            ];
        }
    }
    $budget = line_budget();
    $secret = line_secret();
    $userStatus = line_users_status();
    return [
        'food' => $food,
        'people' => $people,
        'monthSent' => (int) $budget['sent'],
        'limit' => 200,
        'sentToday' => count($budget['days'][$today]['sentIds'] ?? []),
        'sendTime' => line_send_time(),
        'opensAt' => line_send_time(),
        'lastSentAt' => (string) ($budget['days'][$today]['sentAt'] ?? ''),
        'sentTime' => (string) ($budget['days'][$today]['sentTime'] ?? ''),
        'foodNote' => line_food_note($food),
        'messageSample' => $food === '' ? '' : line_lucky_text('（名前）', $food, line_food_note($food), line_send_time()),
        'autoSend' => !empty($settings['earlyEnabled']),
        'lastError' => (string) ($budget['lastError'] ?? ''),
        'hasToken' => $secret['channelAccessToken'] !== '',
        'hasSecret' => $secret['channelSecret'] !== '',
        'settings' => line_settings(),
        'users' => line_user_summaries($userStatus['users']),
        'usersReadable' => $userStatus['ok'],
        'registered' => count($userStatus['users']),
    ];
}

function line_user_summaries($users = null) {
    if ($users === null) {
        $users = line_users();
    }
    $list = [];
    foreach ($users as $user) {
        if (!is_array($user)) {
            continue;
        }
        $list[] = [
            'name' => (string) ($user['name'] ?? ''),
            'likes' => $user['likes'] ?? [],
            'times' => (string) ($user['timesPerWeek'] ?? ''),
            'avoids' => $user['avoids'] ?? [],
            'allergies' => $user['allergies'] ?? [],
            'done' => ($user['step'] ?? '') === 'done',
            'active' => !empty($user['active']),
            'createdAt' => (string) ($user['createdAt'] ?? ''),
            'updatedAt' => (string) ($user['updatedAt'] ?? ''),
        ];
    }
    return $list;
}

function line_normalize_name($name) {
    $name = str_replace(["\r", "\n", "\t"], ' ', (string) $name);
    $name = preg_replace('/[\s\x{3000}]+/u', ' ', $name);
    return trim((string) $name);
}

function line_full_name_error($name) {
    $name = line_normalize_name($name);
    if ($name === '') {
        return '名前が空白だよ。姓と名を入れてね。例: 瀬尾 太郎';
    }
    if (mb_strlen($name) > 20) {
        return '名前は20文字以内のフルネームにしてね。例: 瀬尾 太郎';
    }
    $parts = preg_split('/[\s・･·]+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($parts)) {
        $parts = [];
    }
    $letterParts = 0;
    foreach ($parts as $part) {
        if (preg_match('/\p{L}/u', $part)) {
            $letterParts++;
        }
    }
    $letters = preg_replace('/[^\p{L}]/u', '', $name);
    $letterCount = mb_strlen((string) $letters);
    if ($letterCount === 0) {
        return '名前は文字で入れてね。例: 瀬尾 太郎';
    }
    if ($letterParts < 2 && $letterCount < 3) {
        return 'フルネームで入れてね。姓だけは送れないよ。例: 瀬尾 太郎';
    }
    return '';
}

function line_times_labels() {
    return ['ほぼ毎日', '週に3〜4回', '週に1〜2回', '月に数回', 'ほとんど利用しない'];
}

function line_times_allowed() {
    return array_merge(line_times_labels(), ['ほとんど来ない', '週1回', '週2〜3回', 'ほぼ毎日']);
}

function line_like_groups() {
    return [
        ['title' => 'ごはん・主食', 'items' => ['ごはん', 'カレー', '丼', 'チャーハン', 'パン', '麺']],
        ['title' => '麺', 'items' => ['ラーメン', 'うどん', 'そば', 'パスタ']],
        ['title' => '肉', 'items' => ['から揚げ', 'とんかつ', 'ハンバーグ', '生姜焼き', '焼肉', '鶏肉']],
        ['title' => '魚', 'items' => ['焼き魚', '刺身', '煮魚', 'サバ']],
        ['title' => 'その他のおかず', 'items' => ['揚げ物', '野菜', '卵', 'サラダ', '汁物', '辛いもの']],
    ];
}

function line_clean_choice($label) {
    $label = line_normalize_name($label);
    $label = str_replace(['<', '>', '"', "'"], '', $label);
    if (preg_match_all('/./u', $label, $chars) && count($chars[0]) > 20) {
        $label = implode('', array_slice($chars[0], 0, 20));
    }
    if ($label === '' || $label === 'とくにない') {
        return '';
    }
    if (!preg_match('/\p{L}|\p{N}/u', $label)) {
        return '';
    }
    return $label;
}

function line_collect_choices($input, $limit) {
    $out = [];
    foreach ((array) $input as $label) {
        $label = line_clean_choice($label);
        if ($label === '' || in_array($label, $out, true)) {
            continue;
        }
        $out[] = $label;
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

function line_survey_url($user) {
    $base = line_site_base();
    $key = is_array($user) ? (string) ($user['viewKey'] ?? '') : '';
    if ($base === '' || $key === '') {
        return '';
    }
    return $base . '/survey.html?key=' . rawurlencode($key);
}

function line_is_survey_return_word($text) {
    return (bool) preg_match('/^(答えた|答えました|回答した|終わった|おわった|完了)$/u', trim((string) $text));
}

function line_survey_invite($user) {
    $name = trim((string) ($user['name'] ?? ''));
    $note = "最初のアンケートは3つだけだよ。\n好きな料理、苦手（任意）、料理のタイプをボタンで選んでね。\n名前は姓と名。例: 瀬尾 太郎\nアレルギーは好き嫌いとは別に、ページの下で登録できるよ。\n送り終わったら、このトークに戻るだけで大丈夫。「答えた」と送らなくていいよ。";
    if ($name !== '') {
        $note = "いまの名前: " . $name . "\n" . $note;
    }
    $url = line_survey_url($user);
    if ($url === '') {
        return [line_text($note . "\nページのリンクが作れなかったよ。もう一度開き直してね。")];
    }
    return [line_survey_card('アンケート', 'ボタンで答える', $note, [], 1, [], line_uri_button('アンケートを開く', $url))];
}

function line_survey_ack_messages($user) {
    $name = (string) ($user['name'] ?? '');
    $likes = implode('、', is_array($user['likes'] ?? null) ? $user['likes'] : []);
    $avoids = is_array($user['avoids'] ?? null) ? $user['avoids'] : [];
    $allergies = is_array($user['allergies'] ?? null) ? $user['allergies'] : [];
    $avoidText = count($avoids) ? implode('、', $avoids) : 'とくにない';
    $allergyText = count($allergies) ? implode('、', $allergies) : 'なし';
    $times = (string) ($user['timesPerWeek'] ?? '');
    $when = (string) ($user['updatedAt'] ?? '');
    if ($when !== '') {
        $when = substr(str_replace('T', ' ', $when), 0, 16);
    }
    $note = ($name !== '' ? $name . "さん\n" : '')
        . '好き: ' . ($likes !== '' ? $likes : '未設定')
        . "\n来る回数: " . ($times !== '' ? $times : '未設定')
        . "\n苦手: " . $avoidText
        . "\nアレルギー: " . $allergyText
        . "\n\nこの答えは、日付が変わっても消えないよ。\n「答えた」と送らなくていいよ。";
    if ($when !== '') {
        $note .= "\n最後に保存したとき: " . $when;
    }
    $url = line_calendar_url($user);
    if ($url === '') {
        return [line_text('アンケートを保存したよ。' . "\n" . $note)];
    }
    return [line_survey_card('保存済み', $name !== '' ? $name . 'さん' : 'アンケート', $note, [], 1, [], line_uri_button('カレンダーを開く', $url))];
}

function line_with_ack($user, $messages) {
    if (($user['step'] ?? '') !== 'done' || empty($user['needsLineAck'])) {
        return $messages;
    }
    $fresh = line_users();
    $id = (string) ($user['userId'] ?? '');
    if ($id !== '' && isset($fresh[$id]) && is_array($fresh[$id])) {
        $fresh[$id]['needsLineAck'] = false;
        line_save_users($fresh);
        $user = $fresh[$id];
    }
    return array_merge(line_survey_ack_messages($user), $messages);
}

function line_favorite_aliases() {
    return [
        '肉' => ['肉', '肉料理', 'から揚げ', 'とんかつ', 'ハンバーグ', '生姜焼き', '焼肉', '鶏肉'],
        '魚' => ['魚', '魚料理', '焼き魚', '刺身', '煮魚', 'サバ'],
        'カレー' => ['カレー'],
        '麺' => ['麺', '麺類', 'ラーメン', 'うどん', 'そば', 'パスタ'],
        '揚げ物' => ['揚げ物', 'から揚げ', 'とんかつ'],
        '野菜' => ['野菜', '野菜料理', 'サラダ'],
    ];
}

function line_favorite_choices() {
    return [
        ['id' => '肉', 'label' => '肉料理'],
        ['id' => '魚', 'label' => '魚料理'],
        ['id' => 'カレー', 'label' => 'カレー'],
        ['id' => '麺', 'label' => '麺類'],
        ['id' => '揚げ物', 'label' => '揚げ物'],
        ['id' => '野菜', 'label' => '野菜料理'],
    ];
}

function line_style_choices() {
    return ['和食', '洋食', '中華', '辛い料理', 'さっぱり', 'こってり'];
}

function line_followup_choices() {
    return [
        'meat_fish' => ['meat', 'fish', 'both', 'skip'],
        'spicy' => ['yes', 'no', 'skip'],
        'hearty' => ['yes', 'no', 'skip'],
        'try_new' => ['yes', 'no', 'skip'],
    ];
}

function line_merge_favorites($existing, $selected, $custom) {
    $aliases = line_favorite_aliases();
    $picked = [];
    foreach ((array) $selected as $id) {
        $id = (string) $id;
        if (isset($aliases[$id]) && !in_array($id, $picked, true)) {
            $picked[] = $id;
        }
    }
    $managed = [];
    foreach ($aliases as $names) {
        foreach ($names as $name) {
            $managed[$name] = true;
        }
    }
    $likes = [];
    foreach ($picked as $id) {
        $likes[] = $id;
        foreach ((array) $existing as $like) {
            $like = trim((string) $like);
            if ($like !== '' && $like !== $id && in_array($like, $aliases[$id], true) && !in_array($like, $likes, true)) {
                $likes[] = $like;
            }
        }
    }
    foreach ((array) $existing as $like) {
        $like = trim((string) $like);
        if ($like === '' || isset($managed[$like]) || in_array($like, $likes, true)) {
            continue;
        }
        $likes[] = $like;
    }
    foreach ((array) $custom as $like) {
        $like = trim((string) $like);
        if ($like !== '' && !in_array($like, $likes, true)) {
            $likes[] = $like;
        }
    }
    return array_slice(array_values($likes), 0, 12);
}

function line_survey_public($user) {
    $followups = is_array($user['followups'] ?? null) ? $user['followups'] : [];
    $cleanFollowups = [];
    foreach (line_followup_choices() as $id => $allowed) {
        $value = (string) ($followups[$id] ?? '');
        if (in_array($value, $allowed, true)) {
            $cleanFollowups[$id] = $value;
        }
    }
    return [
        'ok' => true,
        'name' => (string) ($user['name'] ?? ''),
        'likes' => array_values(is_array($user['likes'] ?? null) ? $user['likes'] : []),
        'avoids' => array_values(is_array($user['avoids'] ?? null) ? $user['avoids'] : []),
        'allergies' => array_values(is_array($user['allergies'] ?? null) ? $user['allergies'] : []),
        'styles' => array_values(is_array($user['styles'] ?? null) ? $user['styles'] : []),
        'followups' => $cleanFollowups,
        'timesPerWeek' => (string) ($user['timesPerWeek'] ?? ''),
        'done' => ($user['step'] ?? '') === 'done',
        'createdAt' => (string) ($user['createdAt'] ?? ''),
        'updatedAt' => (string) ($user['updatedAt'] ?? ''),
        'groups' => line_like_groups(),
        'favoriteChoices' => line_favorite_choices(),
        'favoriteAliases' => line_favorite_aliases(),
        'styleChoices' => line_style_choices(),
        'timeChoices' => line_times_labels(),
        'avoidChoices' => line_avoid_labels(),
        'allergyChoices' => line_allergy_labels(),
        'addUrl' => (string) (line_settings()['addUrl'] ?? ''),
    ];
}

function line_apply_followup($user, $input) {
    if (!is_array($user) || !is_array($input)) {
        return [false, '送れなかったよ。もう一度押してね。', $user];
    }
    $id = (string) ($input['question'] ?? '');
    $answer = (string) ($input['answer'] ?? '');
    $spec = line_followup_choices();
    if (!isset($spec[$id]) || !in_array($answer, $spec[$id], true)) {
        return [false, '質問の答えをもう一度選んでね。', $user];
    }
    $followups = is_array($user['followups'] ?? null) ? $user['followups'] : [];
    $followups[$id] = $answer;
    $user['followups'] = $followups;
    $user['followupAskedAt'] = date('c');
    $user['updatedAt'] = date('c');
    line_store_user($user);
    return [true, '', $user];
}

function line_apply_survey($user, $input) {
    if (!is_array($input)) {
        return [false, '送れなかったよ。もう一度押してね。', $user];
    }
    if (($input['mode'] ?? '') === 'skip') {
        if (empty($user['createdAt'])) {
            $user['createdAt'] = date('c');
        }
        if (empty($user['viewKey'])) {
            $user['viewKey'] = bin2hex(random_bytes(8));
        }
        $user['step'] = 'done';
        $user['surveySkipped'] = true;
        $user['updatedAt'] = date('c');
        $user['active'] = true;
        $user['needsLineAck'] = false;
        line_store_user($user);
        return [true, '', $user];
    }
    $name = line_normalize_name($input['name'] ?? '');
    $error = line_full_name_error($name);
    if ($error !== '') {
        return [false, $error, $user];
    }
    if (array_key_exists('favorites', $input)) {
        $selected = line_collect_choices($input['favorites'] ?? [], 8);
        $custom = line_collect_choices($input['customLikes'] ?? [], 8);
        $likes = line_merge_favorites($user['likes'] ?? [], $selected, $custom);
    } else {
        $likes = line_collect_choices($input['likes'] ?? [], 12);
    }
    if (!count($likes)) {
        return [false, '好きな料理を、1つ以上選ぶか、自分で書いてね。', $user];
    }
    $times = trim((string) ($input['timesPerWeek'] ?? ''));
    if ($times === '' || !in_array($times, line_times_allowed(), true)) {
        return [false, '食堂にどれくらい来るか、選んでね。', $user];
    }
    $avoids = array_key_exists('avoids', $input)
        ? line_collect_choices($input['avoids'] ?? [], 8)
        : (is_array($user['avoids'] ?? null) ? $user['avoids'] : []);
    if (empty($user['createdAt'])) {
        $user['createdAt'] = date('c');
    }
    if (empty($user['viewKey'])) {
        $user['viewKey'] = bin2hex(random_bytes(8));
    }
    $user['name'] = $name;
    $user['likes'] = $likes;
    $user['timesPerWeek'] = $times;
    $user['avoids'] = $avoids;
    if (array_key_exists('allergies', $input)) {
        $user['allergies'] = line_collect_choices($input['allergies'] ?? [], 8);
    }
    if (array_key_exists('styles', $input)) {
        $styles = [];
        foreach ((array) $input['styles'] as $style) {
            $style = line_clean_choice($style);
            if ($style !== '' && in_array($style, line_style_choices(), true) && !in_array($style, $styles, true)) {
                $styles[] = $style;
            }
        }
        $user['styles'] = $styles;
    }
    $user['updatedAt'] = date('c');
    $user['step'] = 'done';
    $user['surveySkipped'] = false;
    $user['active'] = true;
    $user['needsLineAck'] = false;
    $user['pendingFood'] = '';
    line_store_user($user);
    return [true, '', $user];
}

function line_avoid_labels() {
    return ['魚', '肉', 'からいもの', '野菜', '乳製品', '卵', 'きのこ', '納豆'];
}

function line_allergy_labels() {
    return ['卵', '乳', '小麦', 'えび', 'かに', 'そば', '落花生', 'くるみ'];
}

function line_start_survey($user) {
    $user['step'] = 'survey';
    if (empty($user['viewKey'])) {
        $user['viewKey'] = bin2hex(random_bytes(8));
    }
    line_store_user($user);
    return line_survey_invite($user);
}

function line_resume_prompt($user) {
    $step = $user['step'] ?? 'survey';
    if ($step === 'pick') {
        return line_reserve_prompt($user);
    }
    if ($step === 'confirm') {
        return line_confirm_prompt($user);
    }
    if ($step === 'done') {
        return [line_home_menu('メニュー', '色のついたボタンから選んでね。')];
    }
    return line_survey_invite($user);
}

function line_locked_prompt($user) {
    $messages = line_resume_prompt($user);
    array_unshift($messages, line_text('先にアンケートを終わらせてね。'));
    return $messages;
}

function line_handle_text($user, $text) {
    $text = trim($text);
    $step = $user['step'] ?? 'survey';
    if (in_array($step, ['', 'new', 'name', 'likes', 'times', 'avoid', 'survey'], true)) {
        $user['step'] = 'survey';
        line_store_user($user);
        return line_survey_invite($user);
    }
    if (!line_survey_finished($user)) {
        return line_survey_invite($user);
    }
    if ($step === 'pick' || $step === 'confirm') {
        return line_resume_prompt($user);
    }
    if (!function_exists('cafeteria_guide_action')) {
        require_once __DIR__ . '/cafeteria-guide.php';
    }
    $action = cafeteria_guide_action($text);
    if ($action === 'help') {
        return [line_text(cafeteria_guide_help())];
    }
    if ($action === 'calendar') {
        return line_calendar_message($user);
    }
    if ($action === 'reserve') {
        return line_reserve_prompt($user);
    }
    if ($action === 'check') {
        return [line_text(line_check_text($user)), line_home_menu('予約', '予約するときは、このボタンから。')];
    }
    if ($action === 'tomorrow-reserve') {
        $next = cafeteria_guide_shift(date('Y-m-d'), 1);
        $note = cafeteria_guide_answer('明日の予約はできる？ ' . $text, ['guideText' => $text]);
        if (!is_string($note) || $note === '') {
            $note = cafeteria_guide_food_line(cafeteria_guide_facts(), $next);
        }
        return [line_text($note . "\n予約できるのは、営業しているその日だけです。")];
    }
    $guided = cafeteria_guide_answer($text, $user);
    if (is_string($guided) && $guided !== '') {
        $user['guideText'] = function_exists('mb_substr') ? mb_substr($text, 0, 200) : substr($text, 0, 200);
        line_store_user($user);
        return [line_text($guided)];
    }
    $answer = line_answer($text, $user);
    if ($answer === null) {
        return [line_text(line_today_text($user))];
    }
    if ($answer === false) {
        return [line_text(line_ai_reply($text, $user))];
    }
    return [line_text($answer)];
}

function line_openai_settings() {
    static $openai = null;
    if (is_array($openai)) {
        return $openai;
    }
    $config = [];
    $path = __DIR__ . '/ollama-config.php';
    if (is_file($path)) {
        $loaded = require $path;
        if (is_array($loaded)) {
            $config = $loaded;
        }
    }
    $config = apply_openai_env($config);
    $openai = $config['openai'] ?? [];
    if (!is_array($openai)) {
        $openai = [];
    }
    return $openai;
}

function line_crowd_hint() {
    $file = __DIR__ . '/crowd-predict.php';
    if (!is_file($file)) {
        return '混雑の人数は自分で計算しない。聞かれたら、食堂のページで見てね、と返す。';
    }
    require_once $file;
    if (!function_exists('crowd_prediction_payload')) {
        return '混雑の人数は自分で計算しない。聞かれたら、食堂のページで見てね、と返す。';
    }
    try {
        $payload = crowd_prediction_payload(date('Y-m-d'));
    } catch (Throwable $e) {
        return '混雑の人数は自分で計算しない。聞かれたら、食堂のページで見てね、と返す。';
    }
    if (!is_array($payload) || ($payload['predictionNumber'] ?? null) === null) {
        return '今日の混雑人数は出していない。聞かれたら食堂のページを見てね、と返す。人数は自分で計算しない。';
    }
    $hint = '今日の来客見込みはサーバー計算で約' . $payload['predictionNumber'] . '人。';
    $weatherNote = trim((string) ($payload['weatherNote'] ?? ''));
    if ($weatherNote !== '') {
        $hint .= $weatherNote;
    }
    return $hint . 'この数字を変えない。自分で計算し直さない。';
}

function line_ai_reply($text, $user) {
    $fallback = "定食、予約、休み、アレルギー、時間は下のメニューから聞けるよ。\nいまはそれ以外の質問にうまく答えられないよ。";
    $openai = line_openai_settings();
    $key = trim((string) ($openai['api_key'] ?? ''));
    if ($key === '' || empty($openai['enabled'])) {
        return $fallback;
    }
    $today = date('Y-m-d');
    $name = trim((string) ($user['name'] ?? ''));
    $allergies = [];
    foreach (($user['allergies'] ?? []) as $allergy) {
        $allergy = trim((string) $allergy);
        if ($allergy !== '') {
            $allergies[] = $allergy;
        }
    }
    if (!function_exists('cafeteria_guide_prompt')) {
        require_once __DIR__ . '/cafeteria-guide.php';
    }
    $context = cafeteria_guide_prompt($today) . "\n";
    $context .= line_crowd_hint() . "\n";
    if ($name !== '') {
        $context .= "相手の名前: " . $name . "\n";
    }
    if (count($allergies)) {
        $context .= "相手が登録したアレルギー: " . implode('、', $allergies) . "\n";
    }
    $system = "あなたは学校食堂OliMealの案内係です。生徒の質問に、短い日本語で答えてください。"
        . "食堂の定食、予約、休み、アレルギーのほか、学校生活の短い質問にも答えてよいです。"
        . "医務、個人情報、危険な頼みには答えず、先生に聞いてねと返してください。"
        . "渡された管理者データだけを根拠にしてください。今日が休みでも、質問が別の日ならその日を先に答えてください。"
        . "データ取得に失敗した項目は、登録されていないと言わないでください。"
        . "アレルギーは、登録がなければ入っていないと断定しないでください。"
        . "混雑の人数は、渡された数字以外を作らないでください。"
        . "回答は300文字以内です。\n" . $context;
    $model = (string) ($openai['model'] ?? 'gpt-4o-mini');
    if ($model === '' || strpos($model, 'gpt-3.5') === 0) {
        $model = 'gpt-4o-mini';
    }
    $base = rtrim((string) ($openai['base_url'] ?? ''), '/');
    if ($base === '') {
        $base = 'https://api.openai.com/v1';
    }
    $body = json_encode([
        'model' => $model,
        'temperature' => 0.4,
        'max_tokens' => 350,
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => function_exists('mb_substr') ? mb_substr($text, 0, 500) : substr($text, 0, 500)],
        ],
    ], JSON_UNESCAPED_UNICODE);
    $url = $base . '/chat/completions';
    $raw = false;
    $code = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    }
    if ($raw === false || $code === 0) {
        $contextHttp = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAuthorization: Bearer " . $key . "\r\n",
                'content' => $body,
                'timeout' => 8,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $contextHttp);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
    }
    if ($raw === false || $code < 200 || $code >= 300) {
        return $fallback;
    }
    $json = json_decode((string) $raw, true);
    $reply = trim((string) ($json['choices'][0]['message']['content'] ?? ''));
    if ($reply === '') {
        return $fallback;
    }
    return function_exists('mb_substr') ? mb_substr($reply, 0, 500) : substr($reply, 0, 500);
}

function line_store_user($user) {
    $users = line_users();
    $id = $user['userId'] ?? '';
    if ($id === '') {
        return;
    }
    $users[$id] = $user;
    line_save_users($users);
}

function line_load_user($userId, $displayName) {
    $loaded = line_with_user_lock(function () use ($userId, $displayName) {
        $users = line_users_from_disk();
        if (!is_array($users)) {
            return null;
        }
        if (!isset($users[$userId]) || !is_array($users[$userId])) {
            $users[$userId] = [
                'userId' => $userId,
                'displayName' => $displayName,
                'name' => '',
                'likes' => [],
                'avoids' => [],
                'allergies' => [],
                'timesPerWeek' => '',
                'step' => 'new',
                'active' => true,
                'viewKey' => bin2hex(random_bytes(8)),
                'createdAt' => date('c'),
                'updatedAt' => '',
            ];
        } else {
            $users[$userId]['active'] = true;
            if ($displayName !== '') {
                $users[$userId]['displayName'] = $displayName;
            }
            $users[$userId]['userId'] = $userId;
        }
        line_write_users_file($users);
        return $users[$userId];
    });
    if (is_array($loaded)) {
        return $loaded;
    }
    return [
        'userId' => $userId,
        'displayName' => $displayName,
        'name' => '',
        'likes' => [],
        'avoids' => [],
        'allergies' => [],
        'timesPerWeek' => '',
        'step' => 'new',
        'active' => true,
        'viewKey' => '',
        'createdAt' => date('c'),
        'updatedAt' => '',
    ];
}

function line_handle_postback($user, $data) {
    if (strpos($data, 'like:') === 0 || $data === 'likes:done' || strpos($data, 'times:') === 0 || strpos($data, 'avoid:') === 0) {
        return line_survey_invite($user);
    }
    if (!line_survey_finished($user)) {
        return line_locked_prompt($user);
    }
    if ($data === 'home:redo') {
        $saved = line_survey_ack_messages($user);
        $url = line_survey_url($user);
        if ($url === '') {
            return $saved;
        }
        $saved[] = line_text('直すときだけ、最初のアンケートのページを開いてね。予約や定食は、このトークのメニューのまま。');
        $saved[] = line_survey_card('メニュー', 'アンケートを直す', '名前や好きな食べ方を直すページだよ。', [], 1, [], line_uri_button('アンケートを直す', $url));
        return $saved;
    }
    if ($data === 'home:today') {
        return [line_text(line_today_text($user))];
    }
    if ($data === 'home:week' || $data === 'home:calendar') {
        return line_calendar_message($user);
    }
    if ($data === 'home:check') {
        return [line_text(line_check_text($user))];
    }
    if ($data === 'home:ask') {
        return [line_text("聞きたいことを、このまま送ってね。\n定食、予約、休み、アレルギー、時間が分かるよ。")];
    }
    if ($data === 'menu:reserve' || ($data === 'home:reserve' && !line_rich_menu_ready())) {
        return line_reserve_prompt($user);
    }
    if ($data === 'home:reserve' || $data === 'book:yes' || $data === 'book:no') {
        return line_expired_messages();
    }
    if (strpos($data, 'ok:') === 0 || strpos($data, 'pick:') === 0 || strpos($data, 'book:no:') === 0) {
        $kind = strpos($data, 'ok:') === 0 ? 'ok' : (strpos($data, 'pick:') === 0 ? 'pick' : 'cancel');
        $rest = substr($data, $kind === 'ok' ? 3 : ($kind === 'pick' ? 5 : 8));
        $flowId = '';
        $payload = $rest;
        if (preg_match('/^([a-f0-9]{8}):(.*)$/', $rest, $match)) {
            $flowId = $match[1];
            $payload = $match[2];
        }
        if (!line_flow_valid($user, $flowId)) {
            return line_expired_messages();
        }
        if ($kind === 'cancel') {
            $user = line_clear_flow($user);
            line_store_user($user);
            return [line_text('予約はやめたよ。また下のメニューからどうぞ。')];
        }
        $food = rawurldecode($payload);
        if ($food === '' || !in_array($food, (array) ($user['choices'] ?? []), true)) {
            return line_expired_messages();
        }
        if ($kind === 'pick') {
            $user['pendingFood'] = $food;
            $user['step'] = 'confirm';
            line_store_user($user);
            return line_confirm_prompt($user);
        }
        return line_book_food($user, $food);
    }
    return line_resume_prompt($user);
}

function line_handle_event($event) {
    $source = $event['source']['type'] ?? '';
    $userId = $event['source']['userId'] ?? '';
    $replyToken = $event['replyToken'] ?? '';
    $type = $event['type'] ?? '';
    if ($source !== 'user' || $userId === '') {
        if ($replyToken) {
            line_reply($replyToken, [line_text('個人のトークで使ってね。')]);
        }
        return;
    }
    try {
        line_ensure_rich_menu();
    } catch (Throwable $e) {
        $budget = line_budget();
        $budget['lastError'] = line_cut($e->getMessage(), 300);
        line_save_budget($budget);
    }
    if ($type === 'unfollow') {
        line_http('https://api.line.me/v2/bot/user/' . rawurlencode($userId) . '/richmenu', 'DELETE', null, '');
        line_remove_user($userId);
        return;
    }
    $user = line_load_user($userId, '');
    $messages = [];
    if ($type === 'follow') {
        $user['active'] = true;
        $user['menuOn'] = false;
        $kept = ($user['step'] ?? '') === 'done' && line_full_name_error((string) ($user['name'] ?? '')) === '';
        if ($kept) {
            $user['needsLineAck'] = false;
            line_store_user($user);
            $messages = line_survey_ack_messages($user);
        } else {
            $messages = line_start_survey($user);
        }
    } elseif ($type === 'message') {
        $msgType = $event['message']['type'] ?? '';
        if ($msgType === 'text') {
            $text = (string) ($event['message']['text'] ?? '');
            if (!function_exists('auth_line_link_messages')) {
                require_once __DIR__ . '/auth-lib.php';
            }
            $linked = auth_line_link_messages($user, $text, (string) ($event['webhookEventId'] ?? ($event['id'] ?? '')));
            if ($linked !== null) {
                $messages = $linked;
            } elseif (line_survey_finished($user) && line_is_survey_return_word($text)) {
                $user['needsLineAck'] = false;
                line_store_user($user);
                $messages = line_survey_ack_messages($user);
            } else {
                $messages = line_with_ack($user, line_handle_text($user, $text));
            }
        } else {
            $messages = line_with_ack($user, line_resume_prompt($user));
        }
    } elseif ($type === 'postback') {
        $loaded = line_load_user($userId, '');
        $messages = line_with_ack($loaded, line_handle_postback($loaded, (string) ($event['postback']['data'] ?? '')));
    }
    $fresh = line_load_user($userId, '');
    line_sync_user_menu($fresh);
    if (count($messages)) {
        $fresh = line_load_user($userId, '');
        line_deliver($replyToken, $userId, line_attach_home($messages, $fresh), $type === 'follow');
    }
}
