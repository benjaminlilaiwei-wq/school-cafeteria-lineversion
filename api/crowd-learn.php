<?php
/**
 * 混雑予測の比較と学習。
 * 時系列の順に、予測日より前の実績だけで検証する。
 * 結果は Supabase の crowd-model.json に保存し、Render の一時ディスクには置かない。
 */
require_once __DIR__ . '/crowd-predict.php';

function crowd_model_file() {
    return crowd_data_dir() . '/crowd-model.json';
}

function crowd_model_label($id) {
    $labels = [
        'regression' => '今の回帰を含む計算',
        'weekday' => '同じ曜日の平均',
        'ridge' => '線形の機械学習',
        'forest' => '複数の木による機械学習',
        'boost' => '段階的に木を足す機械学習',
    ];
    return $labels[$id] ?? '今の回帰を含む計算';
}

function crowd_model_load() {
    if (array_key_exists('crowd_model_cache', $GLOBALS)) {
        return $GLOBALS['crowd_model_cache'];
    }
    $data = crowd_read_json(crowd_model_file(), []);
    $GLOBALS['crowd_model_cache'] = is_array($data) && isset($data['adopted']) ? $data : null;
    return $GLOBALS['crowd_model_cache'];
}

function crowd_model_summary($saved) {
    if (!is_array($saved)) {
        return null;
    }
    $metrics = [];
    foreach (($saved['metrics'] ?? []) as $name => $row) {
        if (!is_array($row)) {
            continue;
        }
        $metrics[$name] = [
            'label' => crowd_model_label((string) $name),
            'mae' => isset($row['mae']) ? round((float) $row['mae'], 1) : null,
            'rmse' => isset($row['rmse']) ? round((float) $row['rmse'], 1) : null,
            'n' => (int) ($row['n'] ?? 0),
            'foldsWon' => (int) ($row['foldsWon'] ?? 0),
        ];
    }
    return [
        'adopted' => (string) ($saved['adopted'] ?? 'regression'),
        'label' => crowd_model_label((string) ($saved['adopted'] ?? 'regression')),
        'reason' => (string) ($saved['reason'] ?? ''),
        'trainedAt' => (string) ($saved['trainedAt'] ?? ''),
        'counts' => is_array($saved['counts'] ?? null) ? $saved['counts'] : null,
        'metrics' => $metrics,
        'weekday' => is_array($saved['weekday'] ?? null) ? $saved['weekday'] : null,
        'holdoutDays' => (int) ($saved['holdoutDays'] ?? 0),
        'trainDays' => (int) ($saved['trainDays'] ?? 0),
        'preference' => (string) ($saved['preference'] ?? 'auto'),
        'band' => isset($saved['band']) ? round((float) $saved['band'], 1) : null,
        'stale' => !empty($saved['stale']),
    ];
}

function crowd_count_origins($rows) {
    $total = 0;
    $legacy = 0;
    $production = 0;
    $held = 0;
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $date = (string) ($row['date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            continue;
        }
        $total++;
        if (!crowd_is_trainable($row)) {
            $held++;
            continue;
        }
        $elig = (string) ($row['eligibility'] ?? '');
        if ($elig === 'production' || $elig === 'eligible') {
            $production++;
        } else {
            $legacy++;
        }
    }
    return [
        'total' => $total,
        'legacyTrainable' => $legacy,
        'productionTrainable' => $production,
        'held' => $held,
    ];
}

function crowd_fingerprint_from_records($records) {
    $holidayMap = crowd_holiday_map();
    $n = 0;
    $sum = 0;
    $last = '';
    foreach ($records as $row) {
        if (!is_array($row) || !crowd_is_trainable($row)) {
            continue;
        }
        if (!crowd_is_business_day($row, $holidayMap)) {
            continue;
        }
        $n++;
        $sum += (int) ($row['attendance'] ?? 0);
        $date = (string) ($row['date'] ?? '');
        if ($date > $last) {
            $last = $date;
        }
    }
    return $n . ':' . $last . ':' . $sum;
}

function crowd_business_series($records, $holidayMap, $beforeDate) {
    $by = [];
    foreach ($records as $row) {
        if (!is_array($row)) {
            continue;
        }
        $date = (string) ($row['date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            continue;
        }
        if ($beforeDate !== null && $date >= $beforeDate) {
            continue;
        }
        if (!crowd_is_trainable($row)) {
            continue;
        }
        if (!isset($row['day']) || $row['day'] === '') {
            $row['day'] = crowd_dow($date);
        }
        $row['attendance'] = (int) ($row['attendance'] ?? 0);
        if (!isset($row['menuSales']) || !is_array($row['menuSales'])) {
            $row['menuSales'] = [];
        }
        if (!crowd_is_business_day($row, $holidayMap)) {
            continue;
        }
        $by[$date] = $row;
    }
    ksort($by);
    return array_values($by);
}

function crowd_features_from_past($past, $targetDate, $foodMap) {
    $dow = crowd_dow($targetDate);
    $dowNum = ['月' => 1, '火' => 2, '水' => 3, '木' => 4, '金' => 5, '土' => 6, '日' => 7][$dow] ?? 0;
    $month = (int) substr($targetDate, 5, 2);
    $same = [];
    $all = [];
    foreach ($past as $row) {
        if ((string) ($row['date'] ?? '') >= $targetDate) {
            continue;
        }
        $value = (float) ($row['attendance'] ?? 0);
        $all[] = $value;
        if (($row['day'] ?? '') === $dow) {
            $same[] = $value;
        }
    }
    $global = count($all) > 0 ? array_sum($all) / count($all) : 0.0;
    $lag = count($same) > 0 ? $same[count($same) - 1] : $global;
    $last4 = array_slice($same, -4);
    $mean4 = count($last4) > 0 ? array_sum($last4) / count($last4) : $global;
    $last5 = array_slice($all, -5);
    $mean5 = count($last5) > 0 ? array_sum($last5) / count($last5) : $global;
    $trendSrc = array_slice($same, -8);
    $trend = count($trendSrc) >= 4 ? (float) crowd_regression_next($trendSrc) : $lag;
    $food = (string) ($foodMap[$targetDate] ?? '');
    $foodVals = [];
    if ($food !== '') {
        foreach ($past as $row) {
            if ((string) ($row['date'] ?? '') >= $targetDate) {
                continue;
            }
            $pastFood = (string) ($foodMap[$row['date']] ?? '');
            if ($pastFood !== '' && $pastFood === $food) {
                $foodVals[] = (float) ($row['attendance'] ?? 0);
            }
        }
    }
    $foodMean = count($foodVals) >= 2 ? array_sum($foodVals) / count($foodVals) : $mean4;
    return [1.0, (float) $dowNum, (float) $month, (float) $lag, (float) $mean4, (float) $mean5, (float) $trend, (float) $foodMean];
}

function crowd_solve_linear($matrix, $vector) {
    $n = count($vector);
    $a = [];
    for ($i = 0; $i < $n; $i++) {
        $row = $matrix[$i];
        $row[] = $vector[$i];
        $a[] = $row;
    }
    for ($col = 0; $col < $n; $col++) {
        $pivot = $col;
        for ($r = $col + 1; $r < $n; $r++) {
            if (abs($a[$r][$col]) > abs($a[$pivot][$col])) {
                $pivot = $r;
            }
        }
        if (abs($a[$pivot][$col]) < 1e-10) {
            return null;
        }
        if ($pivot !== $col) {
            $tmp = $a[$col];
            $a[$col] = $a[$pivot];
            $a[$pivot] = $tmp;
        }
        $div = $a[$col][$col];
        for ($c = $col; $c <= $n; $c++) {
            $a[$col][$c] /= $div;
        }
        for ($r = 0; $r < $n; $r++) {
            if ($r === $col) {
                continue;
            }
            $factor = $a[$r][$col];
            if ($factor == 0.0) {
                continue;
            }
            for ($c = $col; $c <= $n; $c++) {
                $a[$r][$c] -= $factor * $a[$col][$c];
            }
        }
    }
    $x = [];
    for ($i = 0; $i < $n; $i++) {
        $x[] = (float) $a[$i][$n];
    }
    return $x;
}

function crowd_training_matrix($past, $foodMap) {
    $x = [];
    $y = [];
    $n = count($past);
    for ($i = 12; $i < $n; $i++) {
        $prior = array_slice($past, 0, $i);
        $x[] = crowd_features_from_past($prior, $past[$i]['date'], $foodMap);
        $y[] = (float) $past[$i]['attendance'];
    }
    return [$x, $y];
}

function crowd_fit_ridge($x, $y) {
    $n = count($y);
    if ($n === 0 || !isset($x[0]) || !is_array($x[0])) {
        return null;
    }
    $p = count($x[0]);
    if ($n < $p + 2) {
        return null;
    }
    $mean = array_fill(0, $p, 0.0);
    for ($j = 1; $j < $p; $j++) {
        $sum = 0.0;
        foreach ($x as $row) {
            $sum += $row[$j];
        }
        $mean[$j] = $sum / $n;
    }
    $std = array_fill(0, $p, 1.0);
    for ($j = 1; $j < $p; $j++) {
        $ss = 0.0;
        foreach ($x as $row) {
            $d = $row[$j] - $mean[$j];
            $ss += $d * $d;
        }
        $sd = sqrt($ss / $n);
        $std[$j] = $sd < 1e-8 ? 1.0 : $sd;
    }
    $z = [];
    foreach ($x as $row) {
        $zr = [1.0];
        for ($j = 1; $j < $p; $j++) {
            $zr[] = ($row[$j] - $mean[$j]) / $std[$j];
        }
        $z[] = $zr;
    }
    $a = [];
    $b = [];
    for ($c = 0; $c < $p; $c++) {
        $row = array_fill(0, $p, 0.0);
        $rhs = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $rhs += $z[$i][$c] * $y[$i];
            for ($k = 0; $k < $p; $k++) {
                $row[$k] += $z[$i][$c] * $z[$i][$k];
            }
        }
        if ($c > 0) {
            $row[$c] += 3.0;
        }
        $a[] = $row;
        $b[] = $rhs;
    }
    $beta = crowd_solve_linear($a, $b);
    if ($beta === null) {
        return null;
    }
    return ['beta' => $beta, 'mean' => $mean, 'std' => $std];
}

function crowd_predict_ridge($model, $row) {
    $z = [1.0];
    $p = count($row);
    for ($j = 1; $j < $p; $j++) {
        $sd = (float) ($model['std'][$j] ?? 1.0);
        if ($sd < 1e-8) {
            $sd = 1.0;
        }
        $z[] = ($row[$j] - (float) ($model['mean'][$j] ?? 0)) / $sd;
    }
    $sum = 0.0;
    foreach ($model['beta'] as $j => $weight) {
        $sum += (float) $weight * $z[$j];
    }
    return $sum;
}

function crowd_sse($values) {
    if (count($values) === 0) {
        return 0.0;
    }
    $mean = array_sum($values) / count($values);
    $sum = 0.0;
    foreach ($values as $value) {
        $d = $value - $mean;
        $sum += $d * $d;
    }
    return $sum;
}

function crowd_rng_next(&$seed) {
    $seed = (int) (($seed * 1103515245 + 12345) & 0x7fffffff);
    return $seed;
}

function crowd_tree_fit($x, $y, $depth, $maxDepth, $minLeaf, &$seed) {
    $n = count($y);
    $mean = $n > 0 ? array_sum($y) / $n : 0.0;
    if ($n < $minLeaf * 2 || $depth >= $maxDepth) {
        return ['v' => $mean];
    }
    $p = count($x[0]);
    $candidates = [];
    for ($j = 1; $j < $p; $j++) {
        $candidates[] = $j;
    }
    for ($i = count($candidates) - 1; $i > 0; $i--) {
        $pick = crowd_rng_next($seed) % ($i + 1);
        $tmp = $candidates[$i];
        $candidates[$i] = $candidates[$pick];
        $candidates[$pick] = $tmp;
    }
    $candidates = array_slice($candidates, 0, min(3, count($candidates)));
    $bestScore = null;
    $best = null;
    foreach ($candidates as $feature) {
        $vals = [];
        foreach ($x as $row) {
            $vals[] = $row[$feature];
        }
        sort($vals);
        $thresholds = [];
        $steps = min(6, $n - 1);
        for ($s = 1; $s <= $steps; $s++) {
            $idx = (int) floor($s * ($n - 1) / ($steps + 1));
            $left = $vals[max(0, $idx - 1)];
            $right = $vals[$idx];
            if ($right > $left) {
                $thresholds[] = ($left + $right) / 2;
            }
        }
        $thresholds = array_values(array_unique($thresholds));
        foreach ($thresholds as $threshold) {
            $leftY = [];
            $rightY = [];
            foreach ($x as $i => $row) {
                if ($row[$feature] <= $threshold) {
                    $leftY[] = $y[$i];
                } else {
                    $rightY[] = $y[$i];
                }
            }
            if (count($leftY) < $minLeaf || count($rightY) < $minLeaf) {
                continue;
            }
            $score = crowd_sse($leftY) + crowd_sse($rightY);
            if ($bestScore === null || $score < $bestScore) {
                $bestScore = $score;
                $best = [$feature, $threshold];
            }
        }
    }
    if ($best === null) {
        return ['v' => $mean];
    }
    $leftX = [];
    $leftY = [];
    $rightX = [];
    $rightY = [];
    foreach ($x as $i => $row) {
        if ($row[$best[0]] <= $best[1]) {
            $leftX[] = $row;
            $leftY[] = $y[$i];
        } else {
            $rightX[] = $row;
            $rightY[] = $y[$i];
        }
    }
    return [
        'f' => $best[0],
        't' => $best[1],
        'l' => crowd_tree_fit($leftX, $leftY, $depth + 1, $maxDepth, $minLeaf, $seed),
        'r' => crowd_tree_fit($rightX, $rightY, $depth + 1, $maxDepth, $minLeaf, $seed),
    ];
}

function crowd_tree_predict($node, $row) {
    if (isset($node['v'])) {
        return (float) $node['v'];
    }
    if ($row[$node['f']] <= $node['t']) {
        return crowd_tree_predict($node['l'], $row);
    }
    return crowd_tree_predict($node['r'], $row);
}

function crowd_fit_forest($x, $y) {
    $n = count($y);
    if ($n < 20) {
        return null;
    }
    $trees = [];
    $seed = 20251209;
    for ($t = 0; $t < 16; $t++) {
        $sampleX = [];
        $sampleY = [];
        for ($i = 0; $i < $n; $i++) {
            $j = crowd_rng_next($seed) % $n;
            $sampleX[] = $x[$j];
            $sampleY[] = $y[$j];
        }
        $trees[] = crowd_tree_fit($sampleX, $sampleY, 0, 3, 8, $seed);
    }
    return $trees;
}

function crowd_predict_forest($trees, $row) {
    if (!is_array($trees) || count($trees) === 0) {
        return null;
    }
    $sum = 0.0;
    foreach ($trees as $tree) {
        $sum += crowd_tree_predict($tree, $row);
    }
    return $sum / count($trees);
}

function crowd_best_stump($x, $resid) {
    $n = count($resid);
    $p = count($x[0]);
    $best = null;
    $bestScore = null;
    for ($feature = 1; $feature < $p; $feature++) {
        $vals = [];
        foreach ($x as $row) {
            $vals[] = $row[$feature];
        }
        sort($vals);
        $steps = min(6, $n - 1);
        for ($s = 1; $s <= $steps; $s++) {
            $idx = (int) floor($s * ($n - 1) / ($steps + 1));
            $leftVal = $vals[max(0, $idx - 1)];
            $rightVal = $vals[$idx];
            if ($rightVal <= $leftVal) {
                continue;
            }
            $threshold = ($leftVal + $rightVal) / 2;
            $left = [];
            $right = [];
            foreach ($x as $i => $row) {
                if ($row[$feature] <= $threshold) {
                    $left[] = $resid[$i];
                } else {
                    $right[] = $resid[$i];
                }
            }
            if (count($left) < 8 || count($right) < 8) {
                continue;
            }
            $score = crowd_sse($left) + crowd_sse($right);
            if ($bestScore === null || $score < $bestScore) {
                $bestScore = $score;
                $best = [
                    'f' => $feature,
                    't' => $threshold,
                    'left' => array_sum($left) / count($left),
                    'right' => array_sum($right) / count($right),
                ];
            }
        }
    }
    return $best;
}

function crowd_fit_boost($x, $y) {
    $n = count($y);
    if ($n < 20) {
        return null;
    }
    $base = array_sum($y) / $n;
    $pred = array_fill(0, $n, $base);
    $stumps = [];
    $lr = 0.12;
    for ($round = 0; $round < 20; $round++) {
        $resid = [];
        for ($i = 0; $i < $n; $i++) {
            $resid[] = $y[$i] - $pred[$i];
        }
        $stump = crowd_best_stump($x, $resid);
        if ($stump === null) {
            break;
        }
        $stump['lr'] = $lr;
        $stumps[] = $stump;
        for ($i = 0; $i < $n; $i++) {
            $pred[$i] += $lr * ($x[$i][$stump['f']] <= $stump['t'] ? $stump['left'] : $stump['right']);
        }
    }
    if (count($stumps) === 0) {
        return null;
    }
    return ['base' => $base, 'stumps' => $stumps];
}

function crowd_predict_boost($model, $row) {
    $value = (float) $model['base'];
    foreach ($model['stumps'] as $stump) {
        $leaf = $row[$stump['f']] <= $stump['t'] ? $stump['left'] : $stump['right'];
        $value += (float) $stump['lr'] * (float) $leaf;
    }
    return $value;
}

function crowd_fit_pack($past, $foodMap) {
    list($x, $y) = crowd_training_matrix($past, $foodMap);
    if (count($y) < 20) {
        return null;
    }
    return [
        'ridge' => crowd_fit_ridge($x, $y),
        'forest' => crowd_fit_forest($x, $y),
        'boost' => crowd_fit_boost($x, $y),
    ];
}

function crowd_predict_pack($pack, $name, $row) {
    if (!is_array($pack)) {
        return null;
    }
    if ($name === 'ridge' && is_array($pack['ridge'])) {
        return crowd_predict_ridge($pack['ridge'], $row);
    }
    if ($name === 'forest' && is_array($pack['forest'])) {
        return crowd_predict_forest($pack['forest'], $row);
    }
    if ($name === 'boost' && is_array($pack['boost'])) {
        return crowd_predict_boost($pack['boost'], $row);
    }
    return null;
}

function crowd_error_stats($rows) {
    $n = count($rows);
    if ($n === 0) {
        return ['mae' => null, 'rmse' => null, 'n' => 0];
    }
    $abs = 0.0;
    $sq = 0.0;
    foreach ($rows as $row) {
        $err = (float) $row['err'];
        $abs += abs($err);
        $sq += $err * $err;
    }
    return ['mae' => $abs / $n, 'rmse' => sqrt($sq / $n), 'n' => $n];
}

function crowd_decide_model($metrics, $preference) {
    if ($preference === 'regression') {
        return [
            'adopted' => 'regression',
            'reason' => '管理者が、今の回帰を含む計算に戻しています。比較結果は残しています。',
        ];
    }
    $base = $metrics['regression']['mae'] ?? null;
    if ($base === null) {
        return [
            'adopted' => 'regression',
            'reason' => '今の計算と比べられなかったので、今の回帰を含む計算のままです。',
        ];
    }
    $best = null;
    $bestMae = null;
    foreach (['ridge', 'forest', 'boost'] as $name) {
        $mae = $metrics[$name]['mae'] ?? null;
        $wins = (int) ($metrics[$name]['foldsWon'] ?? 0);
        $worst = (float) ($metrics[$name]['worstFoldGap'] ?? 0);
        if ($mae === null) {
            continue;
        }
        if ($mae > $base - 1.0) {
            continue;
        }
        if ($wins < 3) {
            continue;
        }
        if ($worst > 1.5) {
            continue;
        }
        if ($best === null || $mae < $bestMae) {
            $best = $name;
            $bestMae = $mae;
        }
    }
    if ($best === null) {
        return [
            'adopted' => 'regression',
            'reason' => '機械学習は、今の回帰を含む計算より平均誤差が安定して1人以上小さくならなかったので、今の計算を続けます。',
        ];
    }
    $diff = round($base - $bestMae, 1);
    return [
        'adopted' => $best,
        'reason' => crowd_model_label($best) . 'の方が、日付の順に検証した平均誤差が約' . $diff . '人小さく、複数の期間で安定していたので、こちらを使います。',
    ];
}

function crowd_run_evaluation($records, $holidayMap, $foodMap, $preference) {
    $today = crowd_today();
    $series = crowd_business_series($records, $holidayMap, $today);
    $n = count($series);
    $emptyMetrics = [
        'regression' => ['mae' => null, 'rmse' => null, 'n' => 0, 'foldsWon' => 0, 'worstFoldGap' => 0],
        'weekday' => ['mae' => null, 'rmse' => null, 'n' => 0, 'foldsWon' => 0, 'worstFoldGap' => 0],
        'ridge' => ['mae' => null, 'rmse' => null, 'n' => 0, 'foldsWon' => 0, 'worstFoldGap' => 0],
        'forest' => ['mae' => null, 'rmse' => null, 'n' => 0, 'foldsWon' => 0, 'worstFoldGap' => 0],
        'boost' => ['mae' => null, 'rmse' => null, 'n' => 0, 'foldsWon' => 0, 'worstFoldGap' => 0],
    ];
    if ($n < 48) {
        $decision = [
            'adopted' => 'regression',
            'reason' => '営業日の実績が' . $n . '日分で、日付をずらした比較をするには少ないため、今の回帰を含む計算を続けます。',
        ];
        return [
            'adopted' => $decision['adopted'],
            'reason' => $decision['reason'],
            'metrics' => $emptyMetrics,
            'weekday' => [],
            'holdoutDays' => 0,
            'trainDays' => $n,
            'fit' => null,
            'band' => null,
        ];
    }
    $hold = $n >= 80 ? 32 : 20;
    $start = $n - $hold;
    $names = ['regression', 'weekday', 'ridge', 'forest', 'boost'];
    $errors = [];
    foreach ($names as $name) {
        $errors[$name] = [];
    }
    $foldSize = (int) ceil($hold / 4);
    $treePack = null;
    $treePackAt = -999;
    for ($i = $start; $i < $n; $i++) {
        $past = array_slice($series, 0, $i);
        $target = $series[$i];
        $actual = (int) $target['attendance'];
        $base = crowd_base_from_records($target['date'], $past, $holidayMap, $foodMap);
        if ($base['prediction'] === null) {
            continue;
        }
        $fold = (int) floor(($i - $start) / $foldSize);
        if ($fold > 3) {
            $fold = 3;
        }
        list($matrixX, $matrixY) = crowd_training_matrix($past, $foodMap);
        if (!isset($treePack) || ($i - $treePackAt) >= 4) {
            $treePack = [
                'forest' => crowd_fit_forest($matrixX, $matrixY),
                'boost' => crowd_fit_boost($matrixX, $matrixY),
            ];
            $treePackAt = $i;
        }
        $pack = [
            'ridge' => crowd_fit_ridge($matrixX, $matrixY),
            'forest' => $treePack['forest'],
            'boost' => $treePack['boost'],
        ];
        $features = crowd_features_from_past($past, $target['date'], $foodMap);
        $same = [];
        foreach ($past as $row) {
            if (($row['day'] ?? '') === ($target['day'] ?? '')) {
                $same[] = (int) $row['attendance'];
            }
        }
        $weekdayMean = count($same) > 0 ? array_sum($same) / count($same) : null;
        $preds = [
            'regression' => (float) $base['prediction'],
            'weekday' => $weekdayMean,
            'ridge' => crowd_predict_pack($pack, 'ridge', $features),
            'forest' => crowd_predict_pack($pack, 'forest', $features),
            'boost' => crowd_predict_pack($pack, 'boost', $features),
        ];
        foreach ($preds as $name => $pred) {
            if ($pred === null) {
                continue;
            }
            $pred = (int) round($pred);
            if ($pred < 0) {
                $pred = 0;
            }
            $errors[$name][] = [
                'err' => $pred - $actual,
                'day' => (string) ($target['day'] ?? ''),
                'fold' => $fold,
            ];
        }
    }
    $metrics = [];
    $regByFold = [];
    foreach ($errors['regression'] as $row) {
        $regByFold[$row['fold']][] = $row;
    }
    foreach ($names as $name) {
        $stats = crowd_error_stats($errors[$name]);
        $wins = 0;
        $worst = 0.0;
        for ($fold = 0; $fold < 4; $fold++) {
            $mine = [];
            foreach ($errors[$name] as $row) {
                if ($row['fold'] === $fold) {
                    $mine[] = $row;
                }
            }
            $regRows = $regByFold[$fold] ?? [];
            $myMae = crowd_error_stats($mine)['mae'];
            $regMae = crowd_error_stats($regRows)['mae'];
            if ($myMae === null || $regMae === null) {
                continue;
            }
            $gap = $myMae - $regMae;
            if ($gap > $worst) {
                $worst = $gap;
            }
            if ($name !== 'regression' && $myMae < $regMae) {
                $wins++;
            }
        }
        $metrics[$name] = [
            'mae' => $stats['mae'],
            'rmse' => $stats['rmse'],
            'n' => $stats['n'],
            'foldsWon' => $wins,
            'worstFoldGap' => $worst,
        ];
    }
    $decision = crowd_decide_model($metrics, $preference);
    $finalPast = $series;
    $fit = null;
    if ($decision['adopted'] !== 'regression') {
        $fit = crowd_fit_pack($finalPast, $foodMap);
        if ($fit === null || empty($fit[$decision['adopted']])) {
            $decision = [
                'adopted' => 'regression',
                'reason' => '機械学習の学習結果を保存できなかったので、今の回帰を含む計算を続けます。',
            ];
            $fit = null;
        }
    }
    $weekday = [];
    $adoptedErrors = $errors[$decision['adopted']] ?? [];
    foreach ($adoptedErrors as $row) {
        $weekday[$row['day']][] = abs((float) $row['err']);
    }
    $weekdayOut = [];
    foreach ($weekday as $day => $vals) {
        $count = count($vals);
        $weekdayOut[$day] = [
            'mae' => $count > 0 ? round(array_sum($vals) / $count, 1) : null,
            'n' => $count,
            'small' => $count < 12,
        ];
    }
    $band = $metrics[$decision['adopted']]['mae'] ?? null;
    return [
        'adopted' => $decision['adopted'],
        'reason' => $decision['reason'],
        'metrics' => $metrics,
        'weekday' => $weekdayOut,
        'holdoutDays' => $hold,
        'trainDays' => $n,
        'fit' => $fit,
        'band' => $band,
    ];
}

function crowd_refresh_model($force) {
    $records = crowd_load_records();
    if (count($records) === 0 && cafeteria_last_error() !== '') {
        return ['ok' => false, 'error' => '来客記録を読めませんでした。' . cafeteria_last_error()];
    }
    $holidayMap = crowd_holiday_map();
    $foodMap = crowd_food_map();
    $fingerprint = crowd_fingerprint_from_records($records);
    $preference = (string) (crowd_settings()['modelPreference'] ?? 'auto');
    $existing = crowd_model_load();
    if (!$force && is_array($existing) && ($existing['fingerprint'] ?? '') === $fingerprint && ($existing['preference'] ?? 'auto') === $preference) {
        $existing['stale'] = false;
        return ['ok' => true, 'skipped' => true, 'summary' => crowd_model_summary($existing), 'saved' => $existing];
    }
    $result = crowd_run_evaluation($records, $holidayMap, $foodMap, $preference);
    $result['fingerprint'] = $fingerprint;
    $result['preference'] = $preference;
    $result['trainedAt'] = crowd_now_iso();
    $result['counts'] = crowd_count_origins($records);
    $result['stale'] = false;
    if (!crowd_write_json(crowd_model_file(), $result)) {
        return ['ok' => false, 'error' => '比較結果を保存できませんでした。' . cafeteria_last_error()];
    }
    $GLOBALS['crowd_model_cache'] = $result;
    return ['ok' => true, 'skipped' => false, 'summary' => crowd_model_summary($result), 'saved' => $result];
}

function crowd_model_status() {
    $records = crowd_load_records();
    if (count($records) === 0 && cafeteria_last_error() !== '') {
        return ['ok' => false, 'error' => '来客記録を読めませんでした。' . cafeteria_last_error()];
    }
    $fingerprint = crowd_fingerprint_from_records($records);
    $saved = crowd_model_load();
    $summary = crowd_model_summary($saved);
    $stale = !is_array($saved) || (string) ($saved['fingerprint'] ?? '') !== $fingerprint;
    if (is_array($summary)) {
        $summary['stale'] = $stale;
    }
    $settings = crowd_settings();
    return [
        'ok' => true,
        'stale' => $stale,
        'evaluated' => is_array($saved),
        'summary' => $summary,
        'counts' => crowd_count_origins($records),
        'useActuals' => !empty($settings['useActuals']),
        'modelPreference' => (string) ($settings['modelPreference'] ?? 'auto'),
        'fingerprint' => $fingerprint,
    ];
}

function crowd_active_model($targetDate, $records, $holidayMap) {
    if ($targetDate < crowd_today()) {
        return null;
    }
    if ((crowd_settings()['modelPreference'] ?? 'auto') === 'regression') {
        return null;
    }
    $saved = crowd_model_load();
    if (!is_array($saved)) {
        return null;
    }
    $adopted = (string) ($saved['adopted'] ?? 'regression');
    if ($adopted === 'regression' || $adopted === 'weekday' || $adopted === '') {
        return null;
    }
    if (crowd_fingerprint_from_records($records) !== (string) ($saved['fingerprint'] ?? '')) {
        return null;
    }
    $past = crowd_business_series($records, $holidayMap, $targetDate);
    if (count($past) < 24 || !is_array($saved['fit'] ?? null)) {
        return null;
    }
    $features = crowd_features_from_past($past, $targetDate, crowd_food_map());
    $value = crowd_predict_pack($saved['fit'], $adopted, $features);
    if ($value === null) {
        return null;
    }
    $label = crowd_model_label($adopted);
    $band = isset($saved['metrics'][$adopted]['mae']) ? (float) $saved['metrics'][$adopted]['mae'] : null;
    $reg = isset($saved['metrics']['regression']['mae']) ? (float) $saved['metrics']['regression']['mae'] : null;
    $sentence = '人数の土台は' . $label . 'です。';
    if ($band !== null && $reg !== null && $reg > $band) {
        $sentence .= '今の回帰を含む計算より、日付の順に検証した平均誤差が約' . round($reg - $band, 1) . '人小さくなりました。';
    }
    if ($band !== null) {
        $sentence .= 'その検証での平均誤差は約' . round($band, 1) . '人です。';
    }
    $sentence .= '昼の天気と、その日にすでに入っている予約は、この人数のあとに反映します。';
    return [
        'value' => $value,
        'method' => $adopted,
        'label' => $label,
        'sentence' => $sentence,
        'band' => $band,
        'trainedAt' => (string) ($saved['trainedAt'] ?? ''),
        'trainDays' => (int) ($saved['trainDays'] ?? 0),
    ];
}

function crowd_predict_one_public($saved, $adopted, $features) {
    if (!is_array($saved)) {
        return null;
    }
    return crowd_predict_pack($saved['fit'] ?? null, $adopted, $features);
}

function crowd_apply_actual($doc, $date, $attendance, $opts) {
    if (!is_array($doc)) {
        $doc = [];
    }
    if (!isset($doc['dailyRecords']) || !is_array($doc['dailyRecords'])) {
        $doc['dailyRecords'] = [];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date . ' 12:00:00') === false) {
        return ['ok' => false, 'error' => '日付の形式が正しくありません。'];
    }
    $date = date('Y-m-d', strtotime($date . ' 12:00:00'));
    if ($date > crowd_today()) {
        return ['ok' => false, 'error' => 'まだ来ていない日の実績は登録できません。'];
    }
    $attendance = (int) $attendance;
    if ($attendance < 0 || $attendance > 500) {
        return ['ok' => false, 'error' => '人数は0から500までにしてください。'];
    }
    $before = count($doc['dailyRecords']);
    $index = null;
    foreach ($doc['dailyRecords'] as $i => $row) {
        if (is_array($row) && (string) ($row['date'] ?? '') === $date) {
            $index = $i;
            break;
        }
    }
    $now = (string) ($opts['now'] ?? crowd_now_iso());
    $actor = (string) ($opts['actor'] ?? '');
    $actorName = (string) ($opts['actorName'] ?? '');
    $wantTrain = !empty($opts['train']);
    $useActuals = !empty($opts['useActuals']);
    $replace = !empty($opts['replace']);
    if ($index === null) {
        $trainable = $wantTrain && $useActuals;
        $doc['dailyRecords'][] = [
            'date' => $date,
            'day' => crowd_dow($date),
            'attendance' => $attendance,
            'menuSales' => [],
            'useForPrediction' => $trainable,
            'eligibility' => $trainable ? 'production' : 'saved-only',
            'savedAt' => $now,
            'recordedAt' => $now,
            'recordedBy' => $actor,
            'recordedByName' => $actorName,
        ];
        if (count($doc['dailyRecords']) < $before) {
            return ['ok' => false, 'error' => '既存の来客記録を消さずに保存できませんでした。'];
        }
        return [
            'ok' => true,
            'status' => 'created',
            'doc' => $doc,
            'trainable' => $trainable,
            'message' => $trainable
                ? 'この日の実績を保存し、次回の学習に使える状態にしました。'
                : 'この日の実績は保存しました。予測への反映がOFFか、予測に使わない指定なので、学習には入れません。',
        ];
    }
    $old = $doc['dailyRecords'][$index];
    if (!is_array($old)) {
        return ['ok' => false, 'error' => 'この日の記録を読めませんでした。'];
    }
    $sameCount = (int) ($old['attendance'] ?? -1) === $attendance;
    if (!$replace) {
        if ($sameCount) {
            return ['ok' => true, 'status' => 'duplicate', 'doc' => $doc, 'trainable' => crowd_is_trainable($old), 'message' => '同じ日の同じ人数が既にあるので、上書きしませんでした。'];
        }
        return ['ok' => false, 'code' => 'exists', 'error' => 'この日の実績は既にあります。人数を変える場合は「この日の人数を修正する」にチェックを入れてください。'];
    }
    $elig = (string) ($old['eligibility'] ?? '');
    $legacy = !array_key_exists('useForPrediction', $old) || $elig === '' || $elig === 'legacy' || $elig === 'legacy-excluded';
    $old['attendance'] = $attendance;
    $old['recordedAt'] = $now;
    $old['revisedAt'] = $now;
    $old['recordedBy'] = $actor;
    $old['recordedByName'] = $actorName;
    if ($legacy) {
        if (!$wantTrain) {
            $old['useForPrediction'] = false;
            $old['eligibility'] = 'admin-off';
        } elseif (array_key_exists('useForPrediction', $old) && empty($old['useForPrediction']) && $elig !== 'legacy-excluded') {
            $old['useForPrediction'] = true;
            if ($elig === '' || $elig === 'legacy') {
                $old['eligibility'] = 'legacy';
            }
        }
    } elseif ($wantTrain && $useActuals) {
        $old['useForPrediction'] = true;
        $old['eligibility'] = 'production';
        $old['eligibleAt'] = $now;
    } elseif (!$wantTrain) {
        $old['useForPrediction'] = false;
        $old['eligibility'] = $elig === 'production' ? 'production-held' : 'saved-only';
    }
    $doc['dailyRecords'][$index] = $old;
    if (count($doc['dailyRecords']) !== $before) {
        return ['ok' => false, 'error' => '既存の来客記録の件数が変わったため、保存を中止しました。'];
    }
    $trainable = crowd_is_trainable($old);
    $message = 'この日の実績を修正しました。対象日は' . $date . 'のままです。';
    if ($wantTrain && !$useActuals && !$legacy && !$trainable) {
        $message .= '予測への反映がOFFなので、学習には入れません。';
    }
    return [
        'ok' => true,
        'status' => 'updated',
        'doc' => $doc,
        'trainable' => $trainable,
        'message' => $message,
    ];
}

function crowd_store_actual($date, $attendance, $opts) {
    $file = crowd_data_dir() . '/attendance-data.json';
    $loaded = cafeteria_load($file);
    if ($loaded['state'] !== 'ok') {
        return ['ok' => false, 'error' => '来客記録を読めませんでした。既存のデータは変更していません。' . cafeteria_last_error()];
    }
    $doc = $loaded['data'];
    if (!is_array($doc)) {
        return ['ok' => false, 'error' => '来客記録の形式を確認できなかったので、保存しませんでした。'];
    }
    $before = is_array($doc['dailyRecords'] ?? null) ? count($doc['dailyRecords']) : 0;
    $applied = crowd_apply_actual($doc, $date, $attendance, $opts);
    if (empty($applied['ok'])) {
        return $applied;
    }
    if (($applied['status'] ?? '') === 'duplicate') {
        return $applied;
    }
    $after = count($applied['doc']['dailyRecords']);
    if ($after < $before) {
        return ['ok' => false, 'error' => '既存の来客記録が減るため、保存しませんでした。'];
    }
    if (!cafeteria_write($file, $applied['doc'])) {
        return ['ok' => false, 'error' => '保存できませんでした。既存のデータは書き換わっていないはずです。' . cafeteria_last_error()];
    }
    cafeteria_cache_forget($file);
    $applied['retrained'] = false;
    if (!empty($applied['trainable']) || ($applied['status'] ?? '') === 'updated') {
        $refresh = crowd_refresh_model(false);
        $applied['retrained'] = !empty($refresh['ok']) && empty($refresh['skipped']);
        $applied['model'] = $refresh['summary'] ?? null;
        if (empty($refresh['ok'])) {
            $applied['message'] .= '実績は保存しましたが、精度の再計算はできませんでした。';
        }
    }
    return $applied;
}
