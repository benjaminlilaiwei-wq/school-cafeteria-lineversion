<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/crowd-learn.php';

function crowd_fail($message) {
    fwrite(STDERR, "FAIL " . $message . "\n");
    exit(1);
}

$legacy = ['date' => '2025-01-08', 'day' => '水', 'attendance' => 40];
if (!crowd_is_trainable($legacy)) {
    crowd_fail('legacy without flag');
}
$held = ['date' => '2025-02-01', 'attendance' => 10, 'useForPrediction' => false, 'eligibility' => 'saved-only'];
if (crowd_is_trainable($held)) {
    crowd_fail('saved-only was trainable');
}
$forced = ['date' => '2025-02-02', 'attendance' => 10, 'useForPrediction' => false, 'eligibility' => 'legacy-excluded'];
if (!crowd_is_trainable($forced)) {
    crowd_fail('legacy-excluded was dropped');
}
echo "ok trainable rules\n";

$doc = [
    'attendance' => [1, 2, 3],
    'dailyRecords' => [
        ['date' => '2025-01-08', 'day' => '水', 'attendance' => 40, 'menuSales' => ['日替定食' => 20]],
        ['date' => '2025-01-09', 'day' => '木', 'attendance' => 41, 'menuSales' => []],
        ['date' => '2025-01-10', 'day' => '金', 'attendance' => 42, 'menuSales' => []],
    ],
];
$before = count($doc['dailyRecords']);
$opts = ['replace' => false, 'train' => true, 'useActuals' => false, 'now' => '2026-12-17T10:00:00+09:00', 'actor' => 'sub-admin', 'actorName' => '管理者'];
$dup = crowd_apply_actual($doc, '2025-01-08', 40, $opts);
if (empty($dup['ok']) || ($dup['status'] ?? '') !== 'duplicate') {
    crowd_fail('duplicate');
}
if (count($dup['doc']['dailyRecords']) !== $before) {
    crowd_fail('duplicate changed count');
}
$blocked = crowd_apply_actual($doc, '2025-01-08', 55, $opts);
if (!empty($blocked['ok']) || ($blocked['code'] ?? '') !== 'exists') {
    crowd_fail('overwrite without confirm');
}
$created = crowd_apply_actual($doc, '2025-03-02', 33, $opts);
if (empty($created['ok']) || ($created['status'] ?? '') !== 'created') {
    crowd_fail('create');
}
$newRow = $created['doc']['dailyRecords'][count($created['doc']['dailyRecords']) - 1];
if (($newRow['date'] ?? '') !== '2025-03-02' || ($newRow['recordedAt'] ?? '') !== '2026-12-17T10:00:00+09:00') {
    crowd_fail('target date mixed with recordedAt');
}
if (crowd_is_trainable($newRow)) {
    crowd_fail('new row trained while useActuals off');
}
if (count($created['doc']['dailyRecords']) !== $before + 1) {
    crowd_fail('create count');
}
$optsOn = $opts;
$optsOn['useActuals'] = true;
$optsOn['replace'] = true;
$edited = crowd_apply_actual($doc, '2025-01-09', 50, $optsOn);
if (empty($edited['ok']) || count($edited['doc']['dailyRecords']) !== $before) {
    crowd_fail('legacy edit count');
}
$legacyRow = null;
foreach ($edited['doc']['dailyRecords'] as $row) {
    if ($row['date'] === '2025-01-08') {
        $legacyRow = $row;
    }
    if ($row['date'] === '2025-01-09' && array_key_exists('useForPrediction', $row)) {
        crowd_fail('legacy flag was added');
    }
}
if (!is_array($legacyRow) || array_key_exists('useForPrediction', $legacyRow) || (int) $legacyRow['menuSales']['日替定食'] !== 20) {
    crowd_fail('legacy row was rewritten');
}
$future = crowd_apply_actual($doc, '2099-01-01', 10, $opts);
if (!empty($future['ok'])) {
    crowd_fail('future actual accepted');
}
echo "ok actual rules\n";

$past = [];
for ($i = 0; $i < 12; $i++) {
    $past[] = ['date' => sprintf('2025-01-%02d', $i + 6), 'day' => '月', 'attendance' => 30 + $i];
}
$target = ['date' => '2025-02-03', 'day' => '月', 'attendance' => 80];
$a = crowd_features_from_past($past, $target['date'], []);
$changed = $past;
$changed[count($changed) - 1]['attendance'] = 999;
$b = crowd_features_from_past($changed, $target['date'], []);
if ($a === $b) {
    crowd_fail('past change did not affect features');
}
$withFuture = $past;
$withFuture[] = ['date' => '2025-03-01', 'day' => '土', 'attendance' => 1];
$c = crowd_features_from_past($withFuture, $target['date'], []);
if ($a !== $c) {
    crowd_fail('future row leaked into features');
}
echo "ok no leakage\n";

$keep = crowd_decide_model([
    'regression' => ['mae' => 8.0],
    'ridge' => ['mae' => 7.2, 'foldsWon' => 4, 'worstFoldGap' => 0],
], 'auto');
if ($keep['adopted'] !== 'regression') {
    crowd_fail('small gain adopted');
}
$win = crowd_decide_model([
    'regression' => ['mae' => 8.0],
    'ridge' => ['mae' => 5.0, 'foldsWon' => 4, 'worstFoldGap' => 0.2],
    'forest' => ['mae' => 6.5, 'foldsWon' => 3, 'worstFoldGap' => 0.4],
    'boost' => ['mae' => 4.0, 'foldsWon' => 2, 'worstFoldGap' => 3],
], 'auto');
if ($win['adopted'] !== 'ridge') {
    crowd_fail('expected ridge, got ' . $win['adopted']);
}
$forcedReg = crowd_decide_model([
    'regression' => ['mae' => 8.0],
    'ridge' => ['mae' => 3.0, 'foldsWon' => 4, 'worstFoldGap' => 0],
], 'regression');
if ($forcedReg['adopted'] !== 'regression') {
    crowd_fail('preference ignored');
}
echo "ok adoption rule\n";

$series = [];
$cursor = new DateTime('2025-04-01');
$made = 0;
while ($made < 70) {
    $w = (int) $cursor->format('w');
    if ($w !== 0 && $w !== 6) {
        $days = ['日', '月', '火', '水', '木', '金', '土'];
        $base = 36 + ($w * 3);
        $series[] = [
            'date' => $cursor->format('Y-m-d'),
            'day' => $days[$w],
            'attendance' => $base + ($made % 5),
            'menuSales' => [],
        ];
        $made++;
    }
    $cursor->modify('+1 day');
}
$eval = crowd_run_evaluation($series, [], [], 'auto');
$regMae = $eval['metrics']['regression']['mae'] ?? null;
$adoptedMae = $eval['metrics'][$eval['adopted']]['mae'] ?? null;
if ($regMae === null || $adoptedMae === null) {
    crowd_fail('evaluation missing mae');
}
if ($eval['adopted'] !== 'regression' && $adoptedMae > $regMae - 1.0) {
    crowd_fail('adopted a model that is not clearly better');
}
echo "ok evaluation adopted=" . $eval['adopted'] . " regressionMae=" . round($regMae, 2) . "\n";

$dataPath = null;
foreach ($argv as $arg) {
    if (strpos($arg, '--data=') === 0) {
        $dataPath = substr($arg, 7);
    }
}
if ($dataPath !== null) {
    $raw = json_decode((string) file_get_contents($dataPath), true);
    $rows = is_array($raw['dailyRecords'] ?? null) ? $raw['dailyRecords'] : [];
    $holidayRows = [];
    $holidayFile = dirname($dataPath) . '/holidays.json';
    if (is_file($holidayFile)) {
        $decoded = json_decode((string) file_get_contents($holidayFile), true);
        if (is_array($decoded)) {
            $holidayRows = $decoded;
        }
    }
    $holidayMap = [];
    foreach ($holidayRows as $row) {
        if (is_array($row) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($row['date'] ?? ''))) {
            $holidayMap[(string) $row['date']] = (string) ($row['reason'] ?? '休業日');
        }
    }
    $foodMap = [];
    $menuFile = dirname($dataPath) . '/daily-menu.json';
    if (is_file($menuFile)) {
        $decoded = json_decode((string) file_get_contents($menuFile), true);
        if (is_array($decoded)) {
            foreach ($decoded as $row) {
                if (is_array($row)) {
                    $foodDate = (string) ($row['date'] ?? '');
                    $food = trim((string) ($row['food'] ?? ''));
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $foodDate) && $food !== '') {
                        $foodMap[$foodDate] = $food;
                    }
                }
            }
        }
    }
    $counts = crowd_count_origins($rows);
    $real = crowd_run_evaluation($rows, $holidayMap, $foodMap, 'auto');
    $out = [
        'counts' => $counts,
        'adopted' => $real['adopted'],
        'reason' => $real['reason'],
        'trainDays' => $real['trainDays'],
        'holdoutDays' => $real['holdoutDays'],
        'metrics' => [],
        'weekday' => $real['weekday'],
    ];
    foreach ($real['metrics'] as $name => $row) {
        $out['metrics'][$name] = [
            'mae' => $row['mae'] === null ? null : round((float) $row['mae'], 2),
            'rmse' => $row['rmse'] === null ? null : round((float) $row['rmse'], 2),
            'n' => $row['n'],
            'foldsWon' => $row['foldsWon'],
            'worstFoldGap' => round((float) $row['worstFoldGap'], 2),
        ];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
}
echo "all passed\n";
