<?php
require_once __DIR__ . '/line-lib.php';

function cafeteria_guide_shift($today, $days) {
    $stamp = strtotime($today . ' 00:00:00');
    if ($stamp === false) {
        return $today;
    }
    return date('Y-m-d', strtotime(($days >= 0 ? '+' : '') . $days . ' day', $stamp));
}

function cafeteria_guide_load($file, $fallback) {
    if (function_exists('cafeteria_configured') && cafeteria_configured() && cafeteria_id_from_path($file) !== null) {
        $loaded = cafeteria_load($file);
        if (!is_array($loaded) || ($loaded['state'] ?? '') === 'error') {
            return ['ok' => false, 'data' => $fallback, 'error' => cafeteria_last_error()];
        }
        if (($loaded['state'] ?? '') !== 'ok' || !is_array($loaded['data'])) {
            return ['ok' => true, 'data' => $fallback, 'error' => ''];
        }
        return ['ok' => true, 'data' => $loaded['data'], 'error' => ''];
    }
    if (is_file($file)) {
        $raw = file_get_contents($file);
        $json = json_decode((string) $raw, true);
        if (is_array($json)) {
            return ['ok' => true, 'data' => $json, 'error' => ''];
        }
    }
    return ['ok' => true, 'data' => $fallback, 'error' => ''];
}

function cafeteria_guide_facts($today = null) {
    $today = is_string($today) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) ? $today : date('Y-m-d');
    $dir = line_data_dir();
    $holidays = cafeteria_guide_load($dir . '/holidays.json', []);
    $daily = cafeteria_guide_load($dir . '/daily-menu.json', []);
    $events = cafeteria_guide_load($dir . '/events.json', []);
    $menus = cafeteria_guide_load($dir . '/menu.json', []);
    $allergies = cafeteria_guide_load($dir . '/allergies.json', []);
    $times = cafeteria_guide_load($dir . '/reservation-times.json', []);
    $failed = [];
    foreach (['holidays' => $holidays, 'daily' => $daily, 'events' => $events, 'menus' => $menus, 'allergies' => $allergies, 'times' => $times] as $key => $row) {
        if (empty($row['ok'])) {
            $failed[] = $key;
        }
    }
    $holidayMap = [];
    foreach (is_array($holidays['data']) ? $holidays['data'] : [] as $row) {
        if (is_array($row) && !empty($row['date'])) {
            $holidayMap[$row['date']] = (string) ($row['reason'] ?? '休み');
        }
    }
    $foodMap = [];
    foreach (is_array($daily['data']) ? $daily['data'] : [] as $row) {
        if (is_array($row) && !empty($row['date'])) {
            $foodMap[$row['date']] = trim((string) ($row['food'] ?? ''));
        }
    }
    $notices = [];
    foreach (is_array($events['data']) ? $events['data'] : [] as $row) {
        if (!is_array($row) || empty($row['date'])) {
            continue;
        }
        $notices[] = ['date' => (string) $row['date'], 'message' => trim((string) ($row['message'] ?? ''))];
    }
    usort($notices, function ($a, $b) {
        return strcmp($a['date'], $b['date']);
    });
    $menuNames = [];
    foreach (is_array($menus['data']) ? $menus['data'] : [] as $row) {
        if (is_array($row) && trim((string) ($row['name'] ?? '')) !== '') {
            $menuNames[] = (string) $row['name'];
        }
    }
    $allergyRows = [];
    $allergyData = is_array($allergies['data']) ? $allergies['data'] : [];
    foreach (($allergyData['allergies'] ?? []) as $row) {
        if (is_array($row)) {
            $allergyRows[] = $row;
        }
    }
    $slots = [];
    $timeData = is_array($times['data']) ? $times['data'] : [];
    if (!empty($timeData['enabled'])) {
        foreach (($timeData['timeSlots'] ?? []) as $slot) {
            $start = trim((string) ($slot['startTime'] ?? ''));
            $end = trim((string) ($slot['endTime'] ?? ''));
            if ($start !== '' && $end !== '') {
                $slots[] = $start . '〜' . $end;
            }
        }
    }
    return [
        'today' => $today,
        'failed' => $failed,
        'holidays' => $holidayMap,
        'foods' => $foodMap,
        'notices' => $notices,
        'menus' => $menuNames,
        'allergies' => $allergyRows,
        'slots' => $slots,
        'timeNote' => trim((string) ($timeData['message'] ?? '')),
        'hoursOpen' => $slots === [],
    ];
}

function cafeteria_guide_closed($facts, $date) {
    $stamp = strtotime($date . ' 00:00:00');
    if ($stamp === false) {
        return '日付を確認できません';
    }
    $week = (int) date('w', $stamp);
    if ($week === 0 || $week === 6) {
        return $week === 0 ? '日曜日' : '土曜日';
    }
    if (isset($facts['holidays'][$date])) {
        return $facts['holidays'][$date] !== '' ? $facts['holidays'][$date] : '休み';
    }
    return null;
}

function cafeteria_guide_caption($date) {
    return line_date_caption($date);
}

function cafeteria_guide_next_weekday($today, $week) {
    for ($i = 0; $i < 7; $i++) {
        $date = cafeteria_guide_shift($today, $i);
        if ((int) date('w', strtotime($date . ' 00:00:00')) === $week) {
            return $date;
        }
    }
    return $today;
}

function cafeteria_guide_dates($text, $today) {
    $dates = [];
    if (preg_match('/今日|きょう/u', $text)) {
        $dates[] = $today;
    }
    if (preg_match('/明後日|あさって/u', $text)) {
        $dates[] = cafeteria_guide_shift($today, 2);
    } elseif (preg_match('/明日|あした/u', $text)) {
        $dates[] = cafeteria_guide_shift($today, 1);
    }
    $names = ['日曜' => 0, '月曜' => 1, '火曜' => 2, '水曜' => 3, '木曜' => 4, '金曜' => 5, '土曜' => 6];
    foreach ($names as $label => $week) {
        if (mb_strpos($text, $label) !== false) {
            $dates[] = cafeteria_guide_next_weekday($today, $week);
        }
    }
    if (mb_strpos($text, '土日') !== false) {
        $dates[] = cafeteria_guide_next_weekday($today, 6);
        $dates[] = cafeteria_guide_next_weekday($today, 0);
    }
    $dates = array_values(array_unique($dates));
    return $dates;
}

function cafeteria_guide_blob($text, $memory) {
    $text = trim((string) $text);
    $prev = trim((string) ($memory['guideText'] ?? ''));
    $history = '';
    foreach ((array) ($memory['history'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $history .= ' ' . trim((string) ($row['content'] ?? $row['text'] ?? ''));
    }
    $short = mb_strlen($text) <= 16;
    $follow = $short && preg_match('/じゃあ|それ|明日|あした|あさって|平日|土日|月曜|火曜|水曜|木曜|金曜|土曜|日曜/u', $text);
    if ($follow && ($prev !== '' || trim($history) !== '')) {
        return trim($prev . ' ' . $history . ' ' . $text);
    }
    return $text;
}

function cafeteria_guide_is_hours_question($text) {
    return (bool) preg_match('/予約.*(時間|何時|締切)|何時まで|何時から|予約可能|いつ予約|予約は何時|時間は何時|平日の予約/u', $text);
}

function cafeteria_guide_action($text) {
    $text = trim((string) $text);
    if ($text === '' || cafeteria_guide_is_hours_question($text)) {
        return '';
    }
    if (preg_match('/ヘルプ|使い方|何ができる|できること/u', $text)) {
        return 'help';
    }
    if (preg_match('/カレンダー|予定表|予約できる日|定食カレンダー/u', $text)) {
        return 'calendar';
    }
    if (preg_match('/今日の予約|きょうの予約/u', $text)) {
        return 'check';
    }
    if (preg_match('/明日の予約|あしたの予約/u', $text)) {
        return 'tomorrow-reserve';
    }
    if (preg_match('/^(予約|予約する|予約したい|予約して)$/u', $text)) {
        return 'reserve';
    }
    if (preg_match('/予約(したい|する|して|ページ|画面|開始)|食堂を予約|ごはんを予約|ご飯を予約/u', $text)
        && !preg_match('/時間|何時|締切|確認|番号|定食は|休み|お知らせ|混雑|混んで/u', $text)) {
        return 'reserve';
    }
    return '';
}

function cafeteria_guide_help() {
    return "こんなふうに聞いてね。\n"
        . "・カレンダー\n"
        . "・予約したい\n"
        . "・今日の定食は？\n"
        . "・明日の定食は？\n"
        . "・土日は休み？\n"
        . "・予約は何時まで？\n"
        . "・今日のお知らせは？\n"
        . "・今日の混雑は？\n"
        . "・この定食に卵は入っている？";
}

function cafeteria_guide_hours_text($facts) {
    if (in_array('times', $facts['failed'], true)) {
        return '予約時間を取得できませんでした。食堂の人に確認してください。';
    }
    if (!empty($facts['hoursOpen']) || count($facts['slots']) === 0) {
        return '予約時間の制限は、いま登録されていません。営業日なら予約できます。';
    }
    $text = '平日など営業日の予約できる時間は ' . implode('、', $facts['slots']) . ' です。';
    if ($facts['timeNote'] !== '') {
        $text .= "\n" . $facts['timeNote'];
    }
    return $text;
}

function cafeteria_guide_food_line($facts, $date) {
    if (in_array('daily', $facts['failed'], true) || in_array('holidays', $facts['failed'], true)) {
        return cafeteria_guide_caption($date) . 'の定食は、データを取得できませんでした。';
    }
    $closed = cafeteria_guide_closed($facts, $date);
    $food = $facts['foods'][$date] ?? '';
    if ($closed !== null) {
        $line = cafeteria_guide_caption($date) . 'は休みです。理由: ' . $closed . '。';
        if ($food !== '') {
            $line .= '登録されている定食名は「' . $food . '」です。この日は予約できません。';
        }
        return $line;
    }
    if ($food === '') {
        return cafeteria_guide_caption($date) . 'は営業日です。定食はまだ登録されていません。';
    }
    return cafeteria_guide_caption($date) . 'の定食は「' . $food . '」です。';
}

function cafeteria_guide_allergy_answer($facts, $text, $dates) {
    if (!preg_match('/アレルギ|卵|乳|小麦|えび|エビ|かに|カニ|そば|落花生|くるみ|大豆/u', $text)) {
        return null;
    }
    if (!preg_match('/入って|含ま|アレルギ/u', $text)) {
        return null;
    }
    if (in_array('allergies', $facts['failed'], true)) {
        return 'アレルギー情報を取得できませんでした。登録がない、とは別の状態です。食堂の人に確認してください。';
    }
    $needle = '';
    foreach (['卵', '乳', '小麦', 'えび', 'エビ', 'かに', 'カニ', 'そば', '落花生', 'くるみ', '大豆'] as $word) {
        if (mb_strpos($text, $word) !== false) {
            $needle = $word === 'エビ' ? 'えび' : ($word === 'カニ' ? 'かに' : $word);
            break;
        }
    }
    $food = '';
    if (preg_match('/「([^」]+)」/u', $text, $m)) {
        $food = $m[1];
    }
    foreach ($facts['menus'] as $name) {
        $plain = preg_replace('/（[^）]*）/u', '', $name);
        if ($plain !== '' && mb_strpos($text, $plain) !== false) {
            $food = $plain;
            break;
        }
    }
    if ($food === '') {
        $date = $dates[0] ?? $facts['today'];
        $food = $facts['foods'][$date] ?? '';
    }
    if ($food === '') {
        return 'どの定食か特定できません。現在の登録情報では確認できません。定食名を入れて、もう一度聞いてください。';
    }
    $found = null;
    foreach ($facts['allergies'] as $row) {
        $menu = trim((string) ($row['menu'] ?? ''));
        if ($menu !== '' && (mb_strpos($food, $menu) !== false || mb_strpos($menu, $food) !== false)) {
            $found = $row;
            break;
        }
    }
    if ($found === null) {
        return '「' . $food . '」のアレルギーは、現在登録されている情報では確認できません。入っていない、とは判断できません。詳しくは食堂の人に確認してください。';
    }
    $list = [];
    foreach (($found['allergens'] ?? []) as $item) {
        $item = trim((string) $item);
        if ($item !== '') {
            $list[] = $item;
        }
    }
    if ($needle === '') {
        return '「' . $food . '」の登録されているアレルギーは、' . (count($list) ? implode('、', $list) : 'なし') . 'です。登録されていない原材料や調理器具の共用までは保証できません。';
    }
    $hit = false;
    foreach ($list as $item) {
        if (mb_strpos($item, $needle) !== false || mb_strpos($needle, $item) !== false) {
            $hit = true;
        }
    }
    if ($hit) {
        return '登録されている情報では、「' . $food . '」に' . $needle . 'が含まれています。調理器具の共用までは、この情報だけでは確認できません。';
    }
    return '登録されている「' . $food . '」のアレルギーは、' . (count($list) ? implode('、', $list) : 'なし') . 'です。' . $needle . 'は、この登録にはありません。ただし原材料の変更や調理器具の共用は保証できません。心配なときは食堂の人に確認してください。';
}

function cafeteria_guide_crowd_answer($facts, $text, $dates) {
    if (!preg_match('/混雑|混んで|空いて|来客|込み/u', $text)) {
        return null;
    }
    $date = $dates[0] ?? $facts['today'];
    $closed = cafeteria_guide_closed($facts, $date);
    if ($closed !== null && !preg_match('/何時|時間帯/u', $text)) {
        return cafeteria_guide_caption($date) . 'は休みです。理由: ' . $closed . '。この日の混雑予測はありません。';
    }
    if (!function_exists('crowd_prediction_payload')) {
        $file = __DIR__ . '/crowd-predict.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
    if (!function_exists('crowd_prediction_payload')) {
        return '混雑予測を取得できませんでした。数字は作りません。';
    }
    try {
        $payload = crowd_prediction_payload($date);
    } catch (Throwable $e) {
        return '混雑予測を取得できませんでした。数字は作りません。';
    }
    $number = is_array($payload) ? ($payload['predictionNumber'] ?? null) : null;
    $label = is_array($payload) ? trim((string) ($payload['congestion']['text'] ?? '')) : '';
    if (preg_match('/何時|時間帯|空いて/u', $text)) {
        $base = '時間帯ごとの空き具合は登録されていません。空いている時刻は作りません。';
        if ($number !== null) {
            $base .= "\n" . cafeteria_guide_caption($date) . 'の来客見込みは約' . $number . '人です。';
        }
        return $base;
    }
    if ($number === null && $label === '') {
        return cafeteria_guide_caption($date) . 'の混雑予測は、まだ登録されていません。適当な混雑状況は作りません。';
    }
    $textOut = cafeteria_guide_caption($date) . 'の混雑予測は';
    if ($label !== '') {
        $textOut .= $label . 'です。';
    }
    if ($number !== null) {
        $textOut .= '来客見込みは約' . $number . '人です。';
    }
    return $textOut;
}

function cafeteria_guide_notice_answer($facts, $text, $dates) {
    if (!preg_match('/お知らせ|連絡事項|重要/u', $text)) {
        return null;
    }
    if (in_array('events', $facts['failed'], true)) {
        return 'お知らせを取得できませんでした。登録がない、とは別の状態です。';
    }
    $want = $dates[0] ?? '';
    $lines = [];
    foreach ($facts['notices'] as $notice) {
        if ($notice['message'] === '') {
            continue;
        }
        if ($want !== '' && $notice['date'] !== $want) {
            continue;
        }
        if ($want === '' && $notice['date'] < $facts['today']) {
            continue;
        }
        $lines[] = cafeteria_guide_caption($notice['date']) . ' ' . $notice['message'];
    }
    if (!count($lines)) {
        return '対象の日に、登録されているお知らせはありません。';
    }
    return "お知らせです。\n" . implode("\n", array_slice($lines, 0, 5));
}

function cafeteria_guide_answer($text, $memory = [], $today = null) {
    $today = is_string($today) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) ? $today : date('Y-m-d');
    $blob = cafeteria_guide_blob($text, is_array($memory) ? $memory : []);
    $facts = cafeteria_guide_facts($today);
    $dates = cafeteria_guide_dates($blob, $today);
    if (cafeteria_guide_is_hours_question($blob)) {
        $answer = cafeteria_guide_hours_text($facts);
        $focus = $dates[0] ?? '';
        if ($focus !== '') {
            $closed = cafeteria_guide_closed($facts, $focus);
            if ($closed !== null) {
                $answer .= "\n" . cafeteria_guide_caption($focus) . 'は休みです。理由: ' . $closed . '。予約はその日になってから、上の時間にできます。';
            } elseif (in_array('holidays', $facts['failed'], true)) {
                $answer .= "\n" . cafeteria_guide_caption($focus) . 'が営業日かどうかは、取得できませんでした。';
            } else {
                $answer .= "\n" . cafeteria_guide_caption($focus) . 'は営業日です。上の時間に予約できます。';
            }
        } elseif (cafeteria_guide_closed($facts, $today) !== null && mb_strpos($blob, '平日') !== false) {
            $answer .= "\n今日は休みですが、上の時間は営業日の予約時間です。";
        }
        return $answer;
    }
    $allergy = cafeteria_guide_allergy_answer($facts, $blob, $dates);
    if ($allergy !== null) {
        return $allergy;
    }
    $crowd = cafeteria_guide_crowd_answer($facts, $blob, $dates);
    if ($crowd !== null) {
        return $crowd;
    }
    $notice = cafeteria_guide_notice_answer($facts, $blob, $dates);
    if ($notice !== null) {
        return $notice;
    }
    if (preg_match('/休み|休業|営業|開い/u', $blob)) {
        if (in_array('holidays', $facts['failed'], true)) {
            return '営業日の情報を取得できませんでした。休みかどうかは、未登録とは別に判断できません。';
        }
        $use = count($dates) ? $dates : [$today];
        if (mb_strpos($blob, '土日') !== false && !count($dates)) {
            $use = [cafeteria_guide_next_weekday($today, 6), cafeteria_guide_next_weekday($today, 0)];
        }
        $lines = [];
        foreach ($use as $date) {
            $closed = cafeteria_guide_closed($facts, $date);
            $lines[] = $closed !== null
                ? cafeteria_guide_caption($date) . 'は休みです。理由: ' . $closed . '。'
                : cafeteria_guide_caption($date) . 'は営業日です。';
        }
        return implode("\n", $lines);
    }
    if (preg_match('/定食|メニュー/u', $blob)) {
        if (preg_match('/メニュー/u', $blob) && !preg_match('/定食|今日|明日|あした|月|火|水|木|金|土|日/u', $blob)) {
            if (in_array('menus', $facts['failed'], true)) {
                return 'メニュー一覧を取得できませんでした。';
            }
            if (!count($facts['menus'])) {
                return '登録されているメニューはありません。';
            }
            return "登録されているメニューです。\n" . implode("\n", $facts['menus']);
        }
        $use = count($dates) ? $dates : [$today];
        $lines = [];
        foreach ($use as $date) {
            $lines[] = cafeteria_guide_food_line($facts, $date);
        }
        return implode("\n", $lines);
    }
    return null;
}

function cafeteria_guide_prompt($today = null) {
    $facts = cafeteria_guide_facts($today);
    $lines = ['【管理者サイトの最新データ。この文章だけを根拠にする。無いことは作らない。】'];
    if (count($facts['failed'])) {
        $lines[] = '取得に失敗した項目: ' . implode('、', $facts['failed']) . '。失敗した項目は「登録されていない」と言わない。';
    }
    $lines[] = '今日: ' . $facts['today'];
    $lines[] = cafeteria_guide_hours_text($facts);
    $lines[] = '今日が休みでも、質問が平日・明日・特定の曜日なら、その対象を先に答える。';
    for ($i = 0; $i < 14; $i++) {
        $date = cafeteria_guide_shift($facts['today'], $i);
        $lines[] = cafeteria_guide_food_line($facts, $date);
    }
    if (count($facts['notices'])) {
        $lines[] = 'お知らせ:';
        foreach (array_slice($facts['notices'], 0, 8) as $notice) {
            $lines[] = $notice['date'] . ' ' . $notice['message'];
        }
    } else {
        $lines[] = 'お知らせの登録: なし';
    }
    $lines[] = 'アレルギーは登録されたメニューだけ答える。未登録なら、入っていないと断定しない。';
    return implode("\n", $lines);
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $today = '2026-11-29';
    $hours = cafeteria_guide_answer('今日は休日だけど、平日の予約可能時間を教えて', [], $today);
    $tomorrow = cafeteria_guide_answer('明日の定食は？', [], $today);
    $weekend = cafeteria_guide_answer('土日は休みなの？', [], $today);
    $timeQuestion = cafeteria_guide_action('予約時間は？');
    $reserve = cafeteria_guide_action('予約したい');
    $calendar = cafeteria_guide_action('カレンダーを見せて');
    $follow = cafeteria_guide_answer('じゃあ明日は？', ['guideText' => '今日の定食は？'], $today);
    $egg = cafeteria_guide_answer('この定食に卵は入っている？', [], '2026-11-30');
    $failed = [];
    if (mb_strpos($hours, '休業日のため予約できません') !== false || mb_strpos($hours, '〜') === false) $failed[] = 'hours';
    if (mb_strpos($tomorrow, '11月30日') === false) $failed[] = 'tomorrow';
    if (mb_strpos($weekend, '休み') === false) $failed[] = 'weekend';
    if ($timeQuestion !== '' || $reserve !== 'reserve' || $calendar !== 'calendar') $failed[] = 'action';
    if (mb_strpos($follow, '11月30日') === false) $failed[] = 'follow';
    if (mb_strpos($egg, '確認できません') === false && mb_strpos($egg, '登録') === false) $failed[] = 'egg';
    echo json_encode(['ok' => count($failed) === 0, 'failed' => $failed, 'hours' => $hours, 'tomorrow' => $tomorrow, 'weekend' => $weekend, 'follow' => $follow, 'egg' => $egg], JSON_UNESCAPED_UNICODE);
}
