<?php
/**
 * Planning Console, part 16 of 16: 4.9 Results lens.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.9 Results lens
 * --------------------------------------------------------------------- */

/* ------------------------------------------------------------------------
 * Lens: results. How we did over the 12 ISO weeks before D's week, plus D's
 * week so far. Everything comes from the core series and orders (carries kept
 * apart), the product-line trend (L13), the row summaries and the insights the
 * build already made. No query of its own.
 * --------------------------------------------------------------------- */

/**
 * The results numbers. Pure: reads $m only, never the database, never HTML.
 *
 * Weeks run Monday to Sunday from the first Monday on or after model_from (never more
 * than results_weeks before D's week) through D's week. Only dates before today count as
 * recorded. A week with hatch_week_days or more under-recorded days is hatched and left
 * out of every average and the chart's average line. Carries never enter a total.
 * Cash and door credits count closed, routed, non-carry orders only; a week with closed stops
 * and no cash written down is not recorded, never $0. A lapsing (R5) row carries the next date
 * still on the books or forecast for that customer (from its row summary), or null.
 *
 * @return array{weeks:array<string,array>,avg:array,lead:?string,lead_delta:array,chart:array,
 *   weekday:array<int,array>,drivers:list<array>,lines:array,movers:array,lapsing:array,keeps:array,
 *   trust:array,first_monday:string,d_week:string,last_recorded:?string}
 */
function bakery_planning_results_model(array $m): array
{
    $th = ($m['th'] ?? []) + bakery_planning_thresholds();
    $core = $m['core'] ?? [];
    $series = $core['series'] ?? [];
    $today = (string)($m['today'] ?? date('Y-m-d'));
    $D = (string)($m['req']['date'] ?? $today);
    $dWeek = bakery_planning_week_start($D);
    $floor = bakery_planning_add_days($dWeek, -7 * (int)$th['results_weeks']);
    $from = (string)($m['window']['model_from'] ?? $floor);
    $first = bakery_planning_week_start($from);
    if ($first < $from) {
        $first = bakery_planning_add_days($first, 7);
    }
    if ($first < $floor) {
        $first = $floor;
    }
    $hatchDays = max(1, (int)$th['hatch_week_days']);

    // 1. Weeks from the series, recorded dates only.
    $weeks = [];
    $weekOf = [];
    $lastRecorded = null;
    for ($mon = $first; $mon <= $dWeek; $mon = bakery_planning_add_days($mon, 7)) {
        $rec = [];
        foreach (bakery_planning_date_range($mon, bakery_planning_add_days($mon, 6)) as $d) {
            if ($d < $today && isset($series[$d])) {
                $rec[] = $d;
                $weekOf[$d] = $mon;
                if ($lastRecorded === null || $d > $lastRecorded) {
                    $lastRecorded = $d;
                }
            }
        }
        $w = [
            'monday' => $mon,
            'sunday' => bakery_planning_add_days($mon, 6),
            'is_d_week' => $mon === $dWeek,
            'days_recorded' => count($rec),
            'recorded_dates' => $rec,
            'state' => $rec === [] ? 'ahead' : (count($rec) < 7 ? 'partial' : 'full'),
            'orders' => 0,
            'orders_pcs' => 0,
            'pcs' => 0,
            'ordered_value' => null,
            'unpriced_lines' => 0,
            'stops' => 0,
            'closed' => null,
            'closed_pct' => null,
            'closed_state' => 'none',
            'confirmed_value' => null,
            'cash_value' => null,
            'cash_n' => 0,
            'cash_pct' => null,
            'cash_state' => 'none',
            'credits_pcs' => null,
            'orders_carry' => 0,
            'pcs_carry' => 0,
            'under_days' => 0,
            'under_dates' => [],
            'nothing' => false,
            'hatched' => false,
            'clean' => false,
        ];
        $closed = 0;
        $confirmed = 0.0;
        foreach ($rec as $d) {
            $s = $series[$d];
            $w['orders'] += (int)($s['orders_nc'] ?? 0);
            $w['orders_pcs'] += (int)($s['orders_nc_pcs'] ?? 0);
            $w['pcs'] += (int)($s['pcs'] ?? 0);
            if (($s['ordered_value'] ?? null) !== null) {
                $w['ordered_value'] = round((float)($w['ordered_value'] ?? 0.0) + (float)$s['ordered_value'], 2);
            }
            $w['unpriced_lines'] += (int)($s['unpriced_lines'] ?? 0);
            $w['stops'] += (int)($s['stops_nc'] ?? 0);
            $closed += (int)($s['closed_nc'] ?? 0);
            $confirmed += (float)($s['confirmed_value'] ?? 0);
            $w['orders_carry'] += (int)($s['orders_carry'] ?? 0);
            $w['pcs_carry'] += (int)($s['pcs_carry'] ?? 0);
            if (!empty($s['under_recorded'])) {
                $w['under_days']++;
                $w['under_dates'][] = $d;
            }
        }
        if ($rec !== []) {
            $w['closed'] = $closed;
            $w['nothing'] = $w['orders'] === 0;
            if ($w['stops'] > 0 && $closed > 0) {
                $w['closed_state'] = 'pct';
                $w['closed_pct'] = (int)round(100 * $closed / $w['stops']);
            } elseif ($w['stops'] > 0) {
                // Stops and nothing closed: the app was not used, which is never 0%.
                $w['closed_state'] = 'not_recorded';
            }
            if ($closed > 0 && $confirmed > 0) {
                $w['confirmed_value'] = round($confirmed, 2);
            }
            $w['hatched'] = $w['under_days'] >= $hatchDays || $w['nothing'];
            $w['clean'] = $w['state'] === 'full' && !$w['hatched'];
        }
        $weeks[$mon] = $w;
    }

    // 2. Orders: cash, door credits and drivers on recorded, non-carry, routed orders.
    $acc = [];
    $drivers = [];
    $cashLast = null;
    foreach (($core['orders'] ?? []) as $o) {
        $d = (string)($o['order_date'] ?? '');
        if (!isset($weekOf[$d]) || bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null) {
            continue;
        }
        $mon = $weekOf[$d];
        $isClosed = bakery_planning_order_closed($o);
        if ($isClosed) {
            $acc[$mon]['credits'] = ($acc[$mon]['credits'] ?? 0) + (int)($o['credits_taken_back'] ?? 0);
            if (($o['amount_collected'] ?? null) !== null) {
                $acc[$mon]['cash_n'] = ($acc[$mon]['cash_n'] ?? 0) + 1;
                $acc[$mon]['cash'] = ($acc[$mon]['cash'] ?? 0.0) + (float)$o['amount_collected'];
                if ((float)$o['amount_collected'] > 0 && ($cashLast === null || $d > $cashLast)) {
                    $cashLast = $d;
                }
            }
        }
        if (($o['driver_id'] ?? null) !== null) {
            $did = (int)$o['driver_id'];
            if (!isset($drivers[$did])) {
                $drivers[$did] = ['id' => $did, 'name' => bakery_planning_driver_name($m, $did), 'stops' => 0, 'closed' => 0, 'last_date' => $d, 'weeks' => []];
            }
            $drivers[$did]['stops']++;
            $drivers[$did]['closed'] += $isClosed ? 1 : 0;
            if ($d > $drivers[$did]['last_date']) {
                $drivers[$did]['last_date'] = $d;
            }
            $cell = $drivers[$did]['weeks'][$mon] ?? ['stops' => 0, 'closed' => 0];
            $cell['stops']++;
            $cell['closed'] += $isClosed ? 1 : 0;
            $drivers[$did]['weeks'][$mon] = $cell;
        }
    }
    foreach ($weeks as $mon => &$w) {
        if ($w['state'] === 'ahead' || (int)$w['closed'] <= 0) {
            continue;
        }
        $w['credits_pcs'] = (int)($acc[$mon]['credits'] ?? 0);
        $w['cash_n'] = (int)($acc[$mon]['cash_n'] ?? 0);
        // Closed stops and no cash written down: not recorded, never $0 and never 0%.
        $w['cash_state'] = 'not_recorded';
        if ($w['cash_n'] > 0) {
            $w['cash_value'] = round((float)$acc[$mon]['cash'], 2);
            $w['cash_pct'] = (int)round(100 * $w['cash_n'] / (int)$w['closed']);
            $w['cash_state'] = $w['cash_n'] * 2 >= (int)$w['closed'] ? 'ok' : 'partial';
        }
    }
    unset($w);

    // 3. Averages over clean weeks only.
    $avg = ['n' => 0, 'orders' => null, 'pcs' => null, 'ordered_value' => null, 'stops' => null, 'closed_pct' => null, 'confirmed_value' => null];
    $sum = ['orders' => 0, 'pcs' => 0, 'stops' => 0, 'ov' => 0.0, 'ov_n' => 0, 'cl' => 0, 'cl_stops' => 0, 'cv' => 0.0, 'cv_n' => 0];
    foreach ($weeks as $w) {
        if (!$w['clean']) {
            continue;
        }
        $avg['n']++;
        $sum['orders'] += $w['orders'];
        $sum['pcs'] += $w['pcs'];
        $sum['stops'] += $w['stops'];
        if ($w['ordered_value'] !== null) {
            $sum['ov'] += $w['ordered_value'];
            $sum['ov_n']++;
        }
        if ($w['closed_state'] === 'pct') {
            $sum['cl'] += (int)$w['closed'];
            $sum['cl_stops'] += $w['stops'];
        }
        if ($w['confirmed_value'] !== null) {
            $sum['cv'] += $w['confirmed_value'];
            $sum['cv_n']++;
        }
    }
    if ($avg['n'] > 0) {
        $avg['orders'] = round($sum['orders'] / $avg['n'], 1);
        $avg['pcs'] = round($sum['pcs'] / $avg['n'], 1);
        $avg['stops'] = round($sum['stops'] / $avg['n'], 1);
        $avg['ordered_value'] = $sum['ov_n'] > 0 ? round($sum['ov'] / $sum['ov_n'], 2) : null;
        $avg['closed_pct'] = $sum['cl_stops'] > 0 ? (int)round(100 * $sum['cl'] / $sum['cl_stops']) : null;
        $avg['confirmed_value'] = $sum['cv_n'] > 0 ? round($sum['cv'] / $sum['cv_n'], 2) : null;
    }

    // 4. The lead week: the latest week with every day recorded.
    $lead = null;
    foreach ($weeks as $mon => $w) {
        if ($w['state'] === 'full') {
            $lead = $mon;
        }
    }
    $leadDelta = ['pcs' => null, 'ordered_value' => null];
    if ($lead !== null && $weeks[$lead]['clean']) {
        $lw = $weeks[$lead];
        if ($avg['pcs'] !== null && $avg['pcs'] > 0) {
            $leadDelta['pcs'] = (int)round(($lw['pcs'] / $avg['pcs'] - 1) * 100);
        }
        if ($avg['ordered_value'] !== null && $avg['ordered_value'] > 0 && $lw['ordered_value'] !== null) {
            $leadDelta['ordered_value'] = (int)round(($lw['ordered_value'] / $avg['ordered_value'] - 1) * 100);
        }
    }

    // 5. Weekday typical against the last two clean dates of that weekday.
    $before = min($today, bakery_planning_add_days($dWeek, 7));
    $weekday = [];
    for ($dow = 1; $dow <= 7; $dow++) {
        $typ = ($core['typical'][$dow] ?? []) + ['pcs' => null, 'stops' => null, 'n_used' => 0, 'thin' => true, 'dates' => []];
        $recent = [];
        foreach (bakery_planning_clean_dates($series, $before, $dow, 2) as $d) {
            $recent[] = ['date' => $d, 'pcs' => (int)$series[$d]['pcs'], 'stops' => (int)$series[$d]['stops_nc']];
        }
        $recentAvg = $recent === [] ? null : array_sum(array_column($recent, 'pcs')) / count($recent);
        $delta = null;
        if (empty($typ['thin']) && $typ['pcs'] !== null && (float)$typ['pcs'] > 0 && $recentAvg !== null) {
            $delta = (int)round(($recentAvg / (float)$typ['pcs'] - 1) * 100);
        }
        $weekday[$dow] = [
            'dow' => $dow,
            'typical_pcs' => (empty($typ['thin']) && $typ['pcs'] !== null) ? (int)round((float)$typ['pcs']) : null,
            'typical_stops' => (empty($typ['thin']) && $typ['stops'] !== null) ? (int)round((float)$typ['stops']) : null,
            'n_used' => (int)$typ['n_used'],
            'thin' => !empty($typ['thin']),
            'recent' => $recent,
            'recent_avg' => $recentAvg === null ? null : (int)round($recentAvg),
            'delta_pct' => $delta,
        ];
    }

    // 6. Drivers: stops and closed per week. Stops with nothing closed are not recorded.
    foreach ($drivers as &$dr) {
        $dr['state'] = $dr['closed'] > 0 ? 'pct' : 'not_recorded';
        $dr['pct'] = $dr['closed'] > 0 ? (int)round(100 * $dr['closed'] / $dr['stops']) : null;
        foreach ($dr['weeks'] as $mon => &$cell) {
            $cell['state'] = $cell['closed'] > 0 ? 'pct' : 'not_recorded';
            $cell['pct'] = $cell['closed'] > 0 ? (int)round(100 * $cell['closed'] / $cell['stops']) : null;
        }
        unset($cell);
    }
    unset($dr);
    $drivers = array_values($drivers);
    usort($drivers, static function ($a, $b) {
        return [$b['stops'], $a['name'], $a['id']] <=> [$a['stops'], $b['name'], $b['id']];
    });

    // 7. Product lines per week (L13 has carries and store credit left out already).
    $trend = $m['lens_data']['line_trend'] ?? [];
    // The same cut-off as the weeks table: D's whole week, recorded days only (before today).
    $lineEnd = min(bakery_planning_add_days(bakery_planning_week_start($D), 6), bakery_planning_add_days($today, -1));
    $sortOf = [];
    foreach (($m['lens_data']['products'] ?? []) as $p) {
        $name = trim((string)($p['line'] ?? ''));
        $sortOf[$name] = min($sortOf[$name] ?? 999, (int)($p['line_sort'] ?? 999));
    }
    $lineRows = [];
    $lineTotals = [];
    $cut = [];
    foreach ($weeks as $mon => $w) {
        foreach ($w['recorded_dates'] as $d) {
            if ($d > $lineEnd) {
                $cut[$mon] = true;
                continue;
            }
            foreach (($trend[$d] ?? []) as $line => $pcs) {
                $line = trim((string)$line);
                $lineRows[$line]['weeks'][$mon] = ($lineRows[$line]['weeks'][$mon] ?? 0) + (int)$pcs;
                $lineTotals[$mon] = ($lineTotals[$mon] ?? 0) + (int)$pcs;
            }
        }
    }
    $cleanUncut = [];
    foreach ($weeks as $mon => $w) {
        if ($w['clean'] && empty($cut[$mon])) {
            $cleanUncut[] = $mon;
        }
    }
    $avgSum = 0.0;
    foreach ($lineRows as $line => &$row) {
        $row['line'] = (string)$line;
        $row['sort'] = $sortOf[(string)$line] ?? 999;
        $row['avg'] = null;
        if ($cleanUncut !== []) {
            $s = 0;
            foreach ($cleanUncut as $mon) {
                $s += (int)($row['weeks'][$mon] ?? 0);
            }
            $row['avg'] = round($s / count($cleanUncut), 1);
            $avgSum += $row['avg'];
        }
    }
    unset($row);
    foreach ($lineRows as &$row) {
        $row['share_pct'] = ($row['avg'] !== null && $avgSum > 0) ? (int)round(100 * $row['avg'] / $avgSum) : null;
    }
    unset($row);
    $lineRows = array_values($lineRows);
    usort($lineRows, static function ($a, $b) {
        return [$a['line'] === '' ? 1 : 0, $a['sort'], $a['line']] <=> [$b['line'] === '' ? 1 : 0, $b['sort'], $b['line']];
    });

    // 8. Customers: movers from the row summaries, lapsing (R5), keeps less (R6).
    // A summary looks at the 8 weeks before D. For a D after today those weeks hold days
    // nobody has delivered yet, so the same pure summary is taken again as of today, when
    // the loaded orders reach back far enough; otherwise movers are not shown.
    $arrow = (int)$th['trend_arrow_pct'];
    $asOf = min($D, $today);
    $moversState = 'ok';
    $under = [];
    if ($D > $today) {
        $needFrom = bakery_planning_add_days($asOf, -7 * (int)$th['sparkline_weeks']);
        $moversState = $from <= $needFrom ? 'as_of_today' : 'unavailable';
        foreach ($series as $d => $s) {
            if (!empty($s['under_recorded'])) {
                $under[(string)$d] = true;
            }
        }
    }
    $movers = [];
    foreach (($moversState === 'unavailable' ? [] : ($core['rows_all'] ?? [])) as $cid => $row) {
        $cid = (int)$cid;
        $c = $row['customer'] ?? ($core['customers'][$cid] ?? []);
        if ((int)($c['is_active'] ?? 1) !== 1) {
            continue;
        }
        $s = $row['summary'] ?? null;
        if ($moversState === 'as_of_today') {
            $s = bakery_planning_row_summary(
                $core['orders_idx'][$cid] ?? [],
                $core['photo_days'][$cid] ?? [],
                $under,
                $core['standing']['pcs'][$cid] ?? [],
                [],
                $asOf,
                $th,
                false,
                $today
            );
            $s['next'] = $row['summary']['next'] ?? null;
        }
        if (!is_array($s) || ($s['trend_pct'] ?? null) === null || ($s['typical_week'] ?? null) === null) {
            continue;
        }
        $t = (int)$s['trend_pct'];
        if ($t > -$arrow && $t < $arrow) {
            continue;
        }
        $clean = [];
        $buckets = $s['buckets'] ?? [];
        ksort($buckets);
        foreach ($buckets as $b) {
            if (empty($b['hatched']) && ($b['ordered'] ?? null) !== null) {
                $clean[] = (int)$b['ordered'];
            }
        }
        $typical = (float)$s['typical_week'];
        $recent = count($clean) >= 2 ? ($clean[0] + $clean[1]) / 2 : $typical * (1 + $t / 100);
        $next = $s['next']['date'] ?? null;
        $movers[] = [
            'customer_id' => $cid,
            'name' => (string)($c['name'] ?? ('#' . $cid)),
            'trend_pct' => $t,
            'typical_week' => (int)round($typical),
            'recent' => (int)round($recent),
            'stake' => (int)round(abs($recent - $typical)),
            'on' => is_string($next) && $next !== '' ? $next : $D,
        ];
    }
    usort($movers, static function ($a, $b) {
        return [$b['stake'], $a['name']] <=> [$a['stake'], $b['name']];
    });
    $lapsing = [];
    $keeps = [];
    foreach (($m['insights'] ?? []) as $item) {
        $rule = (string)($item['rule'] ?? '');
        if ($rule !== 'R5' && $rule !== 'R6') {
            continue;
        }
        $row = [
            'customer_id' => (int)($item['customer_id'] ?? 0),
            'name' => (string)($item['params']['customer'] ?? ''),
            'key' => (string)($item['key'] ?? ''),
            'params' => (array)($item['params'] ?? []),
            'date' => $item['date'] ?? null,
            'links' => (array)($item['links'] ?? []),
        ];
        if ($rule === 'R5') {
            $row['gate'] = !empty($item['gate']);
            $row['pieces'] = (int)($item['params']['pieces'] ?? 0);
            // What is still being baked for them: the next date in the summary, on the books
            // or forecast. Standing with no order on a generated date is neither, so it is left out.
            $next = $core['rows_all'][$row['customer_id']]['summary']['next'] ?? null;
            $row['next'] = null;
            if (is_array($next) && (string)($next['date'] ?? '') !== '' && (int)($next['pcs'] ?? 0) > 0 && ($next['basis'] ?? '') !== 'missing') {
                $row['next'] = [
                    'date' => (string)$next['date'],
                    'pcs' => (int)$next['pcs'],
                    'driver_id' => ($next['driver_id'] ?? null) === null ? null : (int)$next['driver_id'],
                    'basis' => ($next['basis'] ?? '') === 'forecast' ? 'forecast' : 'committed',
                ];
            }
            $lapsing[] = $row;
        } else {
            $row['ordered'] = (int)($item['params']['ordered'] ?? 0);
            $keeps[] = $row;
        }
    }
    usort($lapsing, static function ($a, $b) {
        return [$b['gate'], $b['pieces'], $a['name']] <=> [$a['gate'], $a['pieces'], $b['name']];
    });
    usort($keeps, static function ($a, $b) {
        return [$b['ordered'], $a['name']] <=> [$a['ordered'], $b['name']];
    });
    $top = static function (array $list): array {
        return ['items' => array_slice($list, 0, 10), 'rest' => max(0, count($list) - 10), 'total' => count($list)];
    };
    $moversOut = $top($movers);
    $moversOut['up'] = count(array_filter($movers, static function ($r) {
        return $r['trend_pct'] > 0;
    }));
    $moversOut['down'] = count($movers) - $moversOut['up'];
    $moversOut['state'] = $moversState;
    $moversOut['through'] = bakery_planning_add_days($asOf, -1);

    // 9. Data trust: close share, recording gaps, and when cash stopped being recorded.
    $cashState = 'none';
    $cashSince = null;
    $lastGood = null;
    $seenGood = false;
    $lastWithClosed = null;
    foreach ($weeks as $mon => $w) {
        if ($w['cash_state'] === 'none') {
            continue;
        }
        $lastWithClosed = $mon;
        if ($w['cash_state'] === 'ok') {
            $seenGood = true;
            $lastGood = $mon;
        }
    }
    if ($seenGood && $lastGood === $lastWithClosed) {
        $cashState = 'ok';
    } elseif ($seenGood) {
        $cashState = 'since';
        foreach ($weeks as $mon => $w) {
            if ($mon > $lastGood && $w['cash_state'] !== 'none') {
                $cashSince = $mon;
                break;
            }
        }
    }
    $hatchedWeeks = 0;
    $underTotal = 0;
    $recordedWeeks = 0;
    foreach ($weeks as $w) {
        if ($w['state'] === 'ahead') {
            continue;
        }
        $recordedWeeks++;
        $hatchedWeeks += $w['hatched'] ? 1 : 0;
        $underTotal += $w['under_days'];
    }

    return [
        'first_monday' => $first,
        'd_week' => $dWeek,
        'last_recorded' => $lastRecorded,
        'weeks' => $weeks,
        'avg' => $avg,
        'lead' => $lead,
        'lead_delta' => $leadDelta,
        'chart' => bakery_planning_results_chart_geometry($weeks, $avg['pcs']),
        'weekday' => $weekday,
        'drivers' => $drivers,
        'lines' => ['rows' => $lineRows, 'totals' => $lineTotals, 'cut' => $cut, 'end' => $lineEnd, 'clean_weeks' => count($cleanUncut)],
        'movers' => $moversOut,
        'lapsing' => $top($lapsing),
        'keeps' => $top($keeps),
        'trust' => [
            'cash_state' => $cashState,
            'cash_since' => $cashSince,
            'cash_last' => $cashLast,
            'hatched_weeks' => $hatchedWeeks,
            'recorded_weeks' => $recordedWeeks,
            'under_days' => $underTotal,
            'under_pct' => (int)round(100 * (float)$th['under_recorded_ratio']),
            'hatch_days' => $hatchDays,
        ],
    ];
}

/**
 * Bar geometry for the weekly pieces chart, oldest week on the left. Pure.
 * A hatched week (or one with nothing recorded) is drawn full height, never low; a week
 * ahead of today draws no bar. The average line uses clean weeks only.
 *
 * @param array<string,array> $weeks from bakery_planning_results_model
 * @return array{width:int,height:int,base_y:float,label_y:float,max:float,avg_y:?float,bars:list<array>}
 */
function bakery_planning_results_chart_geometry(array $weeks, ?float $avg, int $width = 640, int $height = 200): array
{
    // Side room keeps the first and last week labels inside the box on a phone.
    $padX = 24;
    $top = 8;
    $labelH = 24;
    $plotH = $height - $top - $labelH;
    $list = array_values($weeks);
    $n = count($list);
    $kindOf = static function (array $w): string {
        if (($w['state'] ?? 'ahead') === 'ahead') {
            return 'ahead';
        }
        if (!empty($w['hatched'])) {
            return 'hatched';
        }
        return ($w['state'] ?? '') === 'partial' ? 'partial' : 'clean';
    };
    $max = 0.0;
    foreach ($list as $w) {
        if (in_array($kindOf($w), ['clean', 'partial'], true)) {
            $max = max($max, (float)$w['pcs']);
        }
    }
    if ($avg !== null) {
        $max = max($max, $avg);
    }
    $max *= 1.08;
    $slot = $n > 0 ? ($width - 2 * $padX) / $n : 0;
    $barW = round($slot * 0.68, 1);
    $base = $top + $plotH;
    $bars = [];
    foreach ($list as $i => $w) {
        $kind = $kindOf($w);
        $h = 0.0;
        if ($kind === 'hatched') {
            $h = (float)$plotH;
        } elseif ($kind !== 'ahead' && $max > 0) {
            $h = round((float)$w['pcs'] / $max * $plotH, 1);
        }
        $x = round($padX + $i * $slot + ($slot - $barW) / 2, 1);
        $bars[] = [
            'monday' => (string)$w['monday'],
            'kind' => $kind,
            'pcs' => (int)$w['pcs'],
            'x' => $x,
            'y' => round($base - $h, 1),
            'w' => $barW,
            'h' => $h,
            'cx' => round($padX + $i * $slot + $slot / 2, 1),
            // Phone shows every other label, counted from the newest week.
            'alt' => (($n - 1 - $i) % 2) === 1,
        ];
    }
    return [
        'width' => $width,
        'height' => $height,
        'base_y' => (float)$base,
        'label_y' => (float)($height - 7),
        'max' => round($max, 1),
        'avg_y' => ($avg !== null && $max > 0) ? round($base - $avg / $max * $plotH, 1) : null,
        'bars' => $bars,
    ];
}

/** Diagonal stripes inside one bar, as one path (geometry only; color comes from a class). */
function bakery_planning_results_stripes(float $x, float $y, float $w, float $h, float $step = 7.0): string
{
    $d = '';
    if ($w <= 0 || $h <= 0) {
        return $d;
    }
    for ($s = $x + $y + $step; $s < $x + $w + $y + $h; $s += $step) {
        $lo = max($x, $s - $y - $h);
        $hi = min($x + $w, $s - $y);
        if ($hi - $lo < 0.5) {
            continue;
        }
        $d .= 'M' . round($lo, 1) . ' ' . round($s - $lo, 1) . 'L' . round($hi, 1) . ' ' . round($s - $hi, 1);
    }
    return $d;
}

/** "45%", "+12%", "↓-35%". */
function bakery_planning_results_pct(int $pct, bool $signed = false, int $arrowAt = 0): string
{
    $text = ($signed && $pct > 0 ? '+' : '') . $pct;
    if ($arrowAt > 0 && abs($pct) >= $arrowAt) {
        $text = ($pct > 0 ? "\u{2191}" : "\u{2193}") . $text;
    }
    return bakery_t('planning_console.results_pct', ['pct' => $text]);
}

function bakery_planning_results_nr(): string
{
    return '<span class="pc-nr">' . bakery_planning_h(bakery_t('planning_console.not_recorded')) . '</span>';
}

/** Stored money, whole dollars. Unpriced lines make it a floor, marked "+", never $0. */
function bakery_planning_results_money(?float $amount, int $unpriced = 0): string
{
    $h = 'bakery_planning_h';
    if ($amount === null) {
        return bakery_planning_results_nr();
    }
    if ($unpriced > 0 && $amount <= 0) {
        // Every chargeable line unpriced: the value was never recorded, so it is not $0.
        return bakery_planning_results_nr() . '<span class="pc-results-sub">'
            . $h(bakery_planning_t('planning_console.flag_unpriced', ['count' => $unpriced])) . '</span>';
    }
    $text = bakery_planning_money_short($amount);
    if ($unpriced <= 0) {
        return $h($text);
    }
    $note = bakery_planning_t('planning_console.flag_unpriced', ['count' => $unpriced]);
    return '<span class="pc-floor" title="' . $h($note) . '">' . $h($text) . '+<span class="pc-vh"> (' . $h($note) . ')</span></span>';
}

function bakery_planning_results_basis(): string
{
    return '<span class="pc-basis pc-basis--past">' . bakery_planning_h(bakery_t('planning_console.basis_past')) . '</span>';
}

/** A section with its heading, a one-line note and a basis chip. */
function bakery_planning_results_section(string $id, string $titleKey, string $note, string $body, array $links = []): string
{
    $h = 'bakery_planning_h';
    $html = '<section class="pc-section" aria-labelledby="' . $h($id) . '"><div class="pc-section__head"><h2 id="' . $h($id) . '">'
        . $h(bakery_t($titleKey)) . ' ' . bakery_planning_results_basis() . '</h2>';
    if ($note !== '') {
        $html .= '<p>' . $h($note) . '</p>';
    }
    $html .= '</div>' . $body;
    $items = '';
    foreach ($links as $pair) {
        if (is_array($pair) && count($pair) >= 2 && (string)$pair[1] !== '') {
            $items .= '<li><a class="pc-link" href="' . $h($pair[1]) . '">' . $h(bakery_t((string)$pair[0])) . '</a></li>';
        }
    }
    if ($items !== '') {
        $html .= '<ul class="pc-linklist">' . $items . '</ul>';
    }
    return $html . '</section>';
}

/** Link to the customer drawer over this lens, plus the Customer Hub. */
function bakery_planning_results_customer_links(array $m, int $cid, string $name, string $on): array
{
    $h = 'bakery_planning_h';
    $drawer = '<a class="pc-results-who" data-pc-open-drawer data-customer="' . $cid . '" data-date="' . $h($on) . '" href="'
        . $h(bakery_planning_self_link($m, ['customer_id' => $cid, 'on' => $on])) . '">' . $h($name) . '</a>';
    $hub = bakery_planning_link('hub', ['customer_id' => $cid, 'date' => (string)($m['req']['date'] ?? '')]);
    $hubHtml = $hub === '' ? '' : '<a class="pc-link" href="' . $h($hub) . '">' . $h(bakery_t('nav.item.customer_record')) . '</a>';
    return [$drawer, $hubHtml];
}

/** Lead cards: the last full week against the clean-week average. */
function bakery_planning_results_render_cards(array $m, array $rm): string
{
    $h = 'bakery_planning_h';
    $th = ($m['th'] ?? []) + bakery_planning_thresholds();
    $avg = $rm['avg'];
    $html = '<div class="pc-cards pc-results-cards">';
    $lead = $rm['lead'] !== null ? $rm['weeks'][$rm['lead']] : null;
    if ($lead === null) {
        $html .= '<div class="pc-card pc-card--past"><span class="pc-big pc-nr">' . $h(bakery_t('planning_console.results_no_full_week')) . '</span></div>';
    } else {
        $date = bakery_planning_date_short((string)$lead['monday']);
        $vs = static function (?int $delta, string $value) use ($avg, $h): string {
            if ($avg['n'] === 0 || $delta === null) {
                return '<p class="pc-note">' . $h(bakery_t('planning_console.results_vs_avg_none')) . '</p>';
            }
            return '<p class="pc-note">' . $h(bakery_planning_t('planning_console.results_vs_avg', [
                'count' => (int)$avg['n'],
                'pct' => bakery_planning_results_pct($delta, true),
                'value' => $value,
            ])) . '</p>';
        };
        $hatched = !empty($lead['hatched']);
        $cls = $hatched ? ' pc-card--hatched' : ' pc-card--past';
        // Pieces.
        $html .= '<div class="pc-card' . $cls . '"><p class="pc-card__title">' . $h(bakery_t('planning_console.results_card_pieces', ['date' => $date])) . '</p>';
        if ($hatched) {
            $html .= '<span class="pc-big pc-nr">' . $h(bakery_t('planning_console.results_hatched_flag')) . '</span>'
                . '<p class="pc-note">' . $h(bakery_t('planning_console.results_hatched_recorded', ['pieces' => bakery_planning_n('pieces', (int)$lead['pcs'])])) . '</p>';
        } else {
            $html .= '<span class="pc-big">' . $h(bakery_planning_n('pieces', (int)$lead['pcs'])) . '</span>'
                . $vs($rm['lead_delta']['pcs'], $avg['pcs'] !== null ? bakery_planning_num((int)round($avg['pcs'])) : '');
        }
        $html .= '</div>';
        // Ordered money at stored prices.
        $html .= '<div class="pc-card' . $cls . '"><p class="pc-card__title">' . $h(bakery_t('planning_console.results_card_ordered', ['date' => $date])) . '</p>'
            . '<span class="pc-big">' . bakery_planning_results_money($lead['ordered_value'], (int)$lead['unpriced_lines']) . '</span>';
        if (!$hatched) {
            $html .= $vs($rm['lead_delta']['ordered_value'], $avg['ordered_value'] !== null ? bakery_planning_money_short((float)$avg['ordered_value']) : '');
        }
        $html .= '</div>';
        // Closed in the app.
        $low = $lead['closed_state'] === 'pct' && (int)$lead['closed_pct'] < (int)round(100 * (float)$th['trust_low']);
        $html .= '<div class="pc-card pc-card--past' . ($low ? ' pc-card--warn' : '') . '"><p class="pc-card__title">' . $h(bakery_t('planning_console.results_card_closed', ['date' => $date])) . '</p>';
        if ($lead['closed_state'] === 'pct') {
            $html .= '<span class="pc-big">' . $h(bakery_planning_results_pct((int)$lead['closed_pct'])) . '</span>'
                . '<p class="pc-note">' . $h(bakery_t('planning_console.results_closed_of', [
                    'closed' => bakery_planning_num((int)$lead['closed']),
                    'stops' => bakery_planning_n('stops', (int)$lead['stops']),
                ])) . '</p>';
        } else {
            $html .= '<span class="pc-big">' . bakery_planning_results_nr() . '</span>';
        }
        $html .= '</div>';
    }
    // Recording gaps.
    $t = $rm['trust'];
    $html .= '<div class="pc-card pc-card--past"><p class="pc-card__title">' . $h(bakery_t('planning_console.results_card_hatched')) . '</p>'
        . '<span class="pc-big">' . $h(bakery_t('planning_console.results_hatched_count', [
            'count' => (int)$t['hatched_weeks'],
            'weeks' => bakery_planning_t('planning_console.results_n_weeks', ['count' => (int)$t['recorded_weeks']]),
        ])) . '</span>'
        . '<p class="pc-note">' . $h(bakery_t('planning_console.results_hatched_note')) . '</p></div>';
    return $html . '</div>';
}

/** The weekly pieces chart: inline SVG, geometry attributes only, colors from classes. */
function bakery_planning_results_render_chart(array $m, array $rm): string
{
    $h = 'bakery_planning_h';
    $g = $rm['chart'];
    if ($g['bars'] === []) {
        return '';
    }
    $num = static function (float $v): string {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    };
    $hasPartial = in_array('partial', array_column($g['bars'], 'kind'), true);
    $desc = bakery_t('planning_console.results_chart_desc') . ($hasPartial ? ' ' . bakery_t('planning_console.results_chart_desc_partial') : '');
    $svg = '<svg class="pc-results-chart" viewBox="0 0 ' . (int)$g['width'] . ' ' . (int)$g['height'] . '" role="img"'
        . ' aria-labelledby="pc-results-chart-t pc-results-chart-d" focusable="false">'
        . '<title id="pc-results-chart-t">' . $h(bakery_t('planning_console.results_chart_title')) . '</title>'
        . '<desc id="pc-results-chart-d">' . $h($desc) . '</desc>'
        . '<line class="pc-results-chart__base" x1="0" y1="' . $num($g['base_y']) . '" x2="' . (int)$g['width'] . '" y2="' . $num($g['base_y']) . '"/>';
    foreach ($g['bars'] as $b) {
        $date = bakery_planning_date_short($b['monday']);
        $w = $rm['weeks'][$b['monday']] ?? [];
        switch ($b['kind']) {
            case 'hatched':
                $tip = bakery_t('planning_console.results_chart_bar_hatched', ['date' => $date, 'pieces' => bakery_planning_n('pieces', $b['pcs'])]);
                break;
            case 'partial':
                $tip = bakery_t('planning_console.results_chart_bar_partial', ['date' => $date, 'pieces' => bakery_planning_n('pieces', $b['pcs']),
                    'done' => (int)($w['days_recorded'] ?? 0), 'total' => 7]);
                break;
            case 'ahead':
                $tip = bakery_t('planning_console.results_chart_bar_ahead', ['date' => $date]);
                break;
            default:
                $tip = bakery_t('planning_console.results_chart_bar', ['date' => $date, 'pieces' => bakery_planning_n('pieces', $b['pcs'])]);
        }
        $svg .= '<g class="pc-results-chart__wk">';
        if ($b['kind'] === 'ahead') {
            // A slot with no bar keeps its tooltip on an invisible hit area.
            $svg .= '<rect class="pc-results-bar pc-results-bar--ahead" x="' . $num($b['x']) . '" y="' . $num($g['base_y'] - 2) . '" width="' . $num($b['w']) . '" height="2"><title>' . $h($tip) . '</title></rect>';
        } else {
            $svg .= '<rect class="pc-results-bar pc-results-bar--' . $h($b['kind']) . '" x="' . $num($b['x']) . '" y="' . $num($b['y']) . '" width="' . $num($b['w']) . '" height="' . $num($b['h']) . '"><title>' . $h($tip) . '</title></rect>';
            if ($b['kind'] === 'hatched') {
                $svg .= '<path class="pc-results-bar__stripes" d="' . $h(bakery_planning_results_stripes($b['x'], $b['y'], $b['w'], $b['h'])) . '"/>';
            }
        }
        $svg .= '<text class="pc-results-chart__lbl' . ($b['alt'] ? ' pc-results-chart__lbl--alt' : '') . '" x="' . $num($b['cx']) . '" y="' . $num($g['label_y']) . '">'
            . $h(bakery_planning_date_compact($b['monday'])) . '</text></g>';
    }
    if ($g['avg_y'] !== null) {
        $svg .= '<line class="pc-results-chart__avg" x1="0" y1="' . $num($g['avg_y']) . '" x2="' . (int)$g['width'] . '" y2="' . $num($g['avg_y']) . '"/>';
    }
    $svg .= '</svg>';
    $legend = '<ul class="pc-results-legend">'
        . '<li><span class="pc-results-swatch pc-results-swatch--clean" aria-hidden="true"></span>' . $h(bakery_t('planning_console.results_legend_clean')) . '</li>'
        . '<li><span class="pc-results-swatch pc-results-swatch--hatched" aria-hidden="true"></span>' . $h(bakery_t('planning_console.results_legend_hatched')) . '</li>';
    if ($hasPartial) {
        $legend .= '<li><span class="pc-results-swatch pc-results-swatch--partial" aria-hidden="true"></span>' . $h(bakery_t('planning_console.results_legend_partial')) . '</li>';
    }
    if ($rm['avg']['pcs'] !== null) {
        $legend .= '<li><span class="pc-results-swatch pc-results-swatch--avg" aria-hidden="true"></span>'
            . $h(bakery_planning_t('planning_console.results_legend_avg', ['pieces' => bakery_planning_n('pieces', (int)round($rm['avg']['pcs'])), 'count' => (int)$rm['avg']['n']])) . '</li>';
    }
    $legend .= '</ul>';
    return '<figure class="pc-results-figure">' . $svg . '<figcaption>' . $legend . '</figcaption></figure>';
}

/** Week-by-week table, newest first, plus the clean-week average. */
function bakery_planning_results_render_weekly(array $m, array $rm): string
{
    $h = 'bakery_planning_h';
    $num = 'bakery_planning_num';
    $nr = bakery_planning_results_nr();
    $cols = [
        'planning_console.results_col_week', 'planning_console.results_col_days', 'planning_console.results_col_orders',
        'planning_console.results_col_pieces', 'planning_console.results_col_ordered', 'planning_console.results_col_routed',
        'planning_console.results_col_closed', 'planning_console.results_col_closed_pct', 'planning_console.results_col_confirmed',
        'planning_console.results_col_cash', 'planning_console.results_col_credits', 'planning_console.results_col_carry',
        'planning_console.results_col_under',
    ];
    $html = '<div class="pc-table-wrap"><table class="pc-table pc-results-weekly"><caption class="pc-vh">' . $h(bakery_t('planning_console.results_weekly_title')) . '</caption><thead><tr>';
    foreach ($cols as $i => $key) {
        $html .= '<th scope="col">' . $h(bakery_t($key)) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach (array_reverse($rm['weeks'], true) as $mon => $w) {
        $label = '<th scope="row">' . $h(bakery_planning_date_compact((string)$mon));
        if ($w['state'] === 'partial') {
            $label .= ' <span class="pc-flag pc-flag--info">' . $h(bakery_t('planning_console.results_partial_flag')) . '</span>';
        }
        if ($w['hatched']) {
            $label .= ' <span class="pc-flag pc-flag--nr">' . $h(bakery_t('planning_console.results_hatched_flag')) . '</span>';
        }
        $label .= '</th>';
        if ($w['state'] === 'ahead') {
            $html .= '<tr class="pc-results-ahead">' . $label . '<td colspan="' . (count($cols) - 1) . '"><span class="pc-muted">'
                . $h(bakery_t('planning_console.results_week_ahead')) . '</span> <a class="pc-link" href="'
                . $h(bakery_planning_self_link($m, ['lens' => 'week', 'date' => (string)$mon])) . '">' . $h(bakery_t('planning_console.open_week')) . '</a></td></tr>';
            continue;
        }
        $html .= '<tr' . ($w['hatched'] ? ' class="is-hatched"' : '') . '>' . $label;
        $html .= '<td>' . ($w['state'] === 'partial'
            ? $h(bakery_t('planning_console.recorded_of', ['done' => (int)$w['days_recorded'], 'total' => 7]))
            : $h($num(7))) . '</td>';
        if ($w['nothing']) {
            // Orders through door credits: every column between Days and Carried.
            $html .= '<td colspan="' . (count($cols) - 4) . '">' . $nr . '</td>';
        } else {
            $html .= '<td>' . $h($num((int)$w['orders'])) . '</td>'
                . '<td>' . $h($num((int)$w['pcs'])) . '</td>'
                . '<td>' . bakery_planning_results_money($w['ordered_value'], (int)$w['unpriced_lines']) . '</td>'
                . '<td>' . $h($num((int)$w['stops'])) . '</td>'
                . '<td>' . ($w['closed_state'] === 'pct' ? $h($num((int)$w['closed'])) : $nr) . '</td>'
                . '<td>' . ($w['closed_state'] === 'pct' ? $h(bakery_planning_results_pct((int)$w['closed_pct'])) : $nr) . '</td>'
                . '<td>' . bakery_planning_results_money($w['confirmed_value']) . '</td>';
            $cash = bakery_planning_results_money($w['cash_value']);
            if ($w['cash_state'] === 'partial') {
                $cash .= '<span class="pc-results-sub">' . $h(bakery_t('planning_console.results_cash_on', [
                    'done' => bakery_planning_num((int)$w['cash_n']),
                    'stops' => bakery_planning_n('closed_stops', (int)$w['closed']),
                ])) . '</span>';
            }
            $html .= '<td>' . $cash . '</td>'
                . '<td>' . ($w['credits_pcs'] === null ? $nr : $h($num((int)$w['credits_pcs']))) . '</td>';
        }
        $html .= '<td class="pc-muted">' . ((int)$w['orders_carry'] > 0
                ? $h(bakery_t('planning_console.results_carry_cell', ['orders' => bakery_planning_n('orders', (int)$w['orders_carry']), 'pieces' => bakery_planning_n('pieces', (int)$w['pcs_carry'])]))
                : $h($num(0))) . '</td>'
            . '<td>' . $h($num((int)$w['under_days'])) . '</td></tr>';
    }
    $html .= '</tbody>';
    $avg = $rm['avg'];
    if ($avg['n'] > 0) {
        $html .= '<tfoot><tr><th scope="row">' . $h(bakery_planning_t('planning_console.results_avg_row', ['count' => (int)$avg['n']])) . '</th><td></td>'
            . '<td>' . $h($num((int)round((float)$avg['orders']))) . '</td>'
            . '<td>' . $h($num((int)round((float)$avg['pcs']))) . '</td>'
            . '<td>' . bakery_planning_results_money($avg['ordered_value']) . '</td>'
            . '<td>' . $h($num((int)round((float)$avg['stops']))) . '</td><td></td>'
            . '<td>' . ($avg['closed_pct'] !== null ? $h(bakery_planning_results_pct((int)$avg['closed_pct'])) : $nr) . '</td>'
            . '<td>' . bakery_planning_results_money($avg['confirmed_value']) . '</td>'
            . '<td></td><td></td><td></td><td></td></tr></tfoot>';
    }
    return $html . '</table></div>';
}

/** Weekday typical against the last two clean dates of each weekday. */
function bakery_planning_results_render_weekday(array $m, array $rm): string
{
    $h = 'bakery_planning_h';
    $th = ($m['th'] ?? []) + bakery_planning_thresholds();
    $html = '<div class="pc-table-wrap"><table class="pc-table"><caption class="pc-vh">' . $h(bakery_t('planning_console.results_weekday_title')) . '</caption><thead><tr>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_weekday')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_typical')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_recent')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_change')) . '</th></tr></thead><tbody>';
    foreach ($rm['weekday'] as $dow => $r) {
        $html .= '<tr><th scope="row">' . $h(bakery_planning_day_name((int)$dow)) . '</th><td>';
        if ($r['typical_pcs'] === null) {
            $html .= '<span class="pc-muted">' . $h(bakery_t('planning_console.reliability_thin')) . '</span>';
        } else {
            $html .= $h(bakery_planning_n('pieces', (int)$r['typical_pcs']))
                . '<span class="pc-results-sub">' . $h(bakery_planning_t('planning_console.results_typical_n', ['count' => (int)$r['n_used']])) . '</span>';
        }
        $html .= '</td><td>';
        if ($r['recent'] === []) {
            $html .= bakery_planning_results_nr();
        } else {
            $parts = [];
            foreach ($r['recent'] as $x) {
                $parts[] = '<a href="' . $h(bakery_planning_self_link($m, ['lens' => 'week', 'date' => (string)$x['date']])) . '">'
                    . $h(bakery_t('planning_console.results_recent_item', ['date' => bakery_planning_date_compact((string)$x['date']), 'pieces' => bakery_planning_num((int)$x['pcs'])])) . '</a>';
            }
            $html .= implode('<br>', $parts);
        }
        $html .= '</td><td>' . ($r['delta_pct'] === null ? '' : $h(bakery_planning_results_pct((int)$r['delta_pct'], true, (int)$th['trend_arrow_pct']))) . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}

/** One driver-week cell: closed share and stops, or not recorded. Never 0%. */
function bakery_planning_results_driver_cell(?array $cell, bool $hatchedWeek): string
{
    $h = 'bakery_planning_h';
    $cls = $hatchedWeek ? ' class="pc-results-wk--hatched"' : '';
    if ($cell === null || (int)$cell['stops'] === 0) {
        return '<td' . $cls . '></td>';
    }
    $stops = '<span class="pc-results-sub">' . $h(bakery_planning_n('stops', (int)$cell['stops'])) . '</span>';
    if ($cell['state'] !== 'pct') {
        return '<td class="pc-results-nrcell">' . bakery_planning_results_nr() . $stops . '</td>';
    }
    return '<td' . $cls . '>' . $h(bakery_planning_results_pct((int)$cell['pct'])) . $stops . '</td>';
}

function bakery_planning_results_render_drivers(array $m, array $rm): string
{
    $h = 'bakery_planning_h';
    if ($rm['drivers'] === []) {
        return '<p class="pc-muted">' . $h(bakery_t('planning_console.results_drivers_none')) . '</p>';
    }
    $weeks = array_reverse(array_filter($rm['weeks'], static function ($w) {
        return $w['state'] !== 'ahead';
    }), true);
    $html = '<div class="pc-table-wrap"><table class="pc-table pc-results-grid"><caption class="pc-vh">' . $h(bakery_t('planning_console.results_drivers_title')) . '</caption><thead><tr>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_driver')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_all_weeks')) . '</th>';
    foreach ($weeks as $mon => $w) {
        $html .= '<th scope="col"' . ($w['hatched'] ? ' class="pc-results-wk--hatched"' : '') . '>' . $h(bakery_planning_date_compact((string)$mon))
            . ($w['hatched'] ? '<span class="pc-vh"> (' . $h(bakery_t('planning_console.results_hatched_flag')) . ')</span>' : '') . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($rm['drivers'] as $dr) {
        $link = bakery_planning_link('closeout', ['date' => (string)$dr['last_date'], 'driver_id' => (int)$dr['id'], 'attention' => 'open']);
        $html .= '<tr><th scope="row"><a href="' . $h($link) . '">' . $h($dr['name']) . '</a></th>'
            . bakery_planning_results_driver_cell(['stops' => $dr['stops'], 'state' => $dr['state'], 'pct' => $dr['pct']], false);
        foreach ($weeks as $mon => $w) {
            $html .= bakery_planning_results_driver_cell($dr['weeks'][$mon] ?? null, !empty($w['hatched']));
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}

function bakery_planning_results_render_lines(array $m, array $rm): string
{
    $h = 'bakery_planning_h';
    $lines = $rm['lines'];
    if ($lines['rows'] === []) {
        return '<p class="pc-muted">' . $h(bakery_t('planning_console.results_lines_none')) . '</p>';
    }
    $weeks = array_reverse(array_filter($rm['weeks'], static function ($w) {
        return $w['state'] !== 'ahead';
    }), true);
    $html = '<div class="pc-table-wrap"><table class="pc-table pc-results-grid"><caption class="pc-vh">' . $h(bakery_t('planning_console.results_lines_title')) . '</caption><thead><tr>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_line')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_avg')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_share')) . '</th>';
    foreach ($weeks as $mon => $w) {
        $flag = !empty($lines['cut'][$mon]) ? ' *' : '';
        $html .= '<th scope="col"' . ($w['hatched'] ? ' class="pc-results-wk--hatched"' : '') . '>' . $h(bakery_planning_date_compact((string)$mon) . $flag)
            . ($w['hatched'] ? '<span class="pc-vh"> (' . $h(bakery_t('planning_console.results_hatched_flag')) . ')</span>' : '') . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($lines['rows'] as $row) {
        $name = $row['line'] === '' ? bakery_t('planning_console.results_line_none') : $row['line'];
        $html .= '<tr><th scope="row">' . $h($name) . '</th>'
            . '<td>' . ($row['avg'] === null ? bakery_planning_results_nr() : $h(bakery_planning_num((int)round((float)$row['avg'])))) . '</td>'
            . '<td>' . ($row['share_pct'] === null ? '' : $h(bakery_planning_results_pct((int)$row['share_pct']))) . '</td>';
        foreach ($weeks as $mon => $w) {
            $cls = !empty($w['hatched']) ? ' class="pc-results-wk--hatched"' : '';
            // A week with no recorded pieces at all is not recorded, never 0.
            $html .= '<td' . $cls . '>' . (isset($lines['totals'][$mon]) ? $h(bakery_planning_num((int)($row['weeks'][$mon] ?? 0))) : bakery_planning_results_nr()) . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</tbody><tfoot><tr><th scope="row">' . $h(bakery_t('planning_console.results_lines_total')) . '</th><td></td><td></td>';
    foreach ($weeks as $mon => $w) {
        $html .= '<td>' . (isset($lines['totals'][$mon]) ? $h(bakery_planning_num((int)$lines['totals'][$mon])) : bakery_planning_results_nr()) . '</td>';
    }
    $html .= '</tr></tfoot></table></div>';
    if ($lines['cut'] !== []) {
        $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.results_lines_cut', ['date' => bakery_planning_date_short((string)$lines['end'])])) . '</p>';
    }
    return $html;
}

/** One customer list card: at most 10 rows, the rest counted. */
function bakery_planning_results_list_card(string $title, array $block, string $noneText, callable $row, string $footHtml = ''): string
{
    $h = 'bakery_planning_h';
    $html = '<div class="pc-card"><h3>' . $h($title) . ' <span class="pc-chipbtn__n">' . (int)$block['total'] . '</span></h3>';
    if ($block['items'] === []) {
        return $html . '<p class="pc-muted">' . $h($noneText) . '</p>' . $footHtml . '</div>';
    }
    $html .= '<ul class="pc-results-list">';
    foreach ($block['items'] as $item) {
        $html .= '<li>' . $row($item) . '</li>';
    }
    $html .= '</ul>';
    if ((int)$block['rest'] > 0) {
        $html .= '<p class="pc-note">' . $h(bakery_planning_t('planning_console.results_rest', ['count' => (int)$block['rest']])) . '</p>';
    }
    return $html . $footHtml . '</div>';
}

function bakery_planning_results_render_customers(array $m, array $rm): string
{
    $h = 'bakery_planning_h';
    $th = ($m['th'] ?? []) + bakery_planning_thresholds();
    $D = (string)($m['req']['date'] ?? '');
    $arrow = (int)$th['trend_arrow_pct'];
    $html = '<div class="pc-cards pc-results-customers">';
    $mv = $rm['movers'];
    if (($mv['state'] ?? 'ok') === 'unavailable') {
        $moversNone = bakery_t('planning_console.results_movers_unavailable');
        $moversFoot = '<p class="pc-links"><a class="pc-link" href="' . $h(bakery_planning_self_link($m, ['date' => (string)$m['today']])) . '">'
            . $h(bakery_t('planning_console.results_open_today')) . '</a></p>';
    } else {
        $moversNone = bakery_t('planning_console.results_movers_none', ['pct' => $arrow]);
        $moversFoot = '<p class="pc-note">' . $h(bakery_t('planning_console.results_movers_through', ['date' => bakery_planning_date_short((string)$mv['through'])])) . '</p>';
    }
    $html .= bakery_planning_results_list_card(
        bakery_t('planning_console.results_movers_title', ['pct' => $arrow]),
        $mv,
        $moversNone,
        static function (array $r) use ($m, $h, $arrow): string {
            [$who, $hub] = bakery_planning_results_customer_links($m, (int)$r['customer_id'], (string)$r['name'], (string)$r['on']);
            $dir = $r['trend_pct'] < 0 ? 'down' : 'up';
            return '<p>' . $who . ' <span class="pc-results-move pc-results-move--' . $dir . '">' . $h(bakery_planning_results_pct((int)$r['trend_pct'], true, $arrow)) . '</span></p>'
                . '<p class="pc-note">' . $h(bakery_t('planning_console.results_mover_line', [
                    'typical' => bakery_planning_n('pieces', (int)$r['typical_week']),
                    'recent' => bakery_planning_n('pieces', (int)$r['recent']),
                ])) . '</p>' . ($hub !== '' ? '<p class="pc-links">' . $hub . '</p>' : '');
        },
        $moversFoot
    );
    // The insight sentence already names the customer: it reads as plain text, and the links
    // under it open the customer's day over this lens and the Customer Hub.
    $insightRow = static function (array $r) use ($m, $h, $D): string {
        $cid = (int)$r['customer_id'];
        $next = $r['next'] ?? null;
        $on = is_array($next) ? (string)$next['date'] : (is_string($r['date'] ?? null) && $r['date'] !== '' ? (string)$r['date'] : $D);
        $html = '<p class="pc-results-said">' . $h(bakery_planning_insight_text((string)$r['key'], (array)$r['params'])) . '</p>';
        if (is_array($next)) {
            $forecast = $next['basis'] === 'forecast';
            $html .= '<p class="pc-results-next">'
                . '<span class="pc-basis pc-basis--' . ($forecast ? 'forecast' : 'committed') . '">' . $h(bakery_t($forecast ? 'planning_console.basis_forecast' : 'planning_console.basis_committed')) . '</span> '
                . $h(bakery_t($forecast ? 'planning_console.results_next_forecast' : 'planning_console.results_next_committed', [
                    'date' => bakery_planning_date_label((string)$next['date']),
                    'pieces' => bakery_planning_n('pieces', (int)$next['pcs']),
                ]));
            if (!$forecast) {
                $html .= ' ' . bakery_planning_driver_chip($next['driver_id'], bakery_planning_driver_name($m, $next['driver_id']));
            }
            $html .= '</p>';
        }
        $name = trim((string)($r['name'] ?? ''));
        $label = $name === ''
            ? bakery_planning_date_label($on)
            : bakery_t('planning_console.action_open_day', ['customer' => $name, 'date' => bakery_planning_date_label($on)]);
        $links = '<a class="pc-link" data-pc-open-drawer data-customer="' . $cid . '" data-date="' . $h($on) . '" href="'
            . $h(bakery_planning_self_link($m, ['customer_id' => $cid, 'on' => $on])) . '">' . $h($label) . '</a>';
        $hub = bakery_planning_link('hub', ['customer_id' => $cid, 'date' => $D]);
        if ($hub !== '') {
            $links .= ' <a class="pc-link" href="' . $h($hub) . '">' . $h(bakery_t('nav.item.customer_record')) . '</a>';
        }
        return $html . '<p class="pc-links">' . $links . '</p>';
    };
    $html .= bakery_planning_results_list_card(bakery_t('planning_console.rule_r5'), $rm['lapsing'], bakery_t('planning_console.results_lapsing_none'), $insightRow);
    $html .= bakery_planning_results_list_card(bakery_t('planning_console.rule_r6'), $rm['keeps'], bakery_t('planning_console.results_keeps_none'), $insightRow);
    return $html . '</div>';
}

/** Data trust ledger: close share per week, recording gaps and the cash note. */
function bakery_planning_results_render_trust(array $m, array $rm): string
{
    $h = 'bakery_planning_h';
    $meter = static function (?int $pct) use ($h): string {
        if ($pct === null) {
            return '<span class="pc-meter pc-meter--nr" aria-hidden="true"><span data-w="100"></span></span>';
        }
        $w = (int)(round(max(0, min(100, $pct)) / 5) * 5);
        return '<span class="pc-meter" aria-hidden="true"><span data-w="' . $w . '"></span></span>';
    };
    $html = '<div class="pc-table-wrap"><table class="pc-table pc-results-trust"><caption class="pc-vh">' . $h(bakery_t('planning_console.results_trust_title')) . '</caption><thead><tr>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_week')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_close_share')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_under')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.results_col_cash_share')) . '</th></tr></thead><tbody>';
    foreach (array_reverse($rm['weeks'], true) as $mon => $w) {
        if ($w['state'] === 'ahead') {
            continue;
        }
        $html .= '<tr' . ($w['hatched'] ? ' class="is-hatched"' : '') . '><th scope="row">' . $h(bakery_planning_date_compact((string)$mon)) . '</th><td>';
        if ($w['closed_state'] === 'pct') {
            $html .= $meter((int)$w['closed_pct']) . '<span class="pc-results-sub">' . $h(bakery_planning_results_pct((int)$w['closed_pct']) . ', '
                . bakery_t('planning_console.results_closed_of', ['closed' => bakery_planning_num((int)$w['closed']), 'stops' => bakery_planning_n('stops', (int)$w['stops'])])) . '</span>';
        } else {
            $html .= $meter(null) . bakery_planning_results_nr();
        }
        $html .= '</td><td>';
        if ((int)$w['under_days'] > 0) {
            $days = array_map(static function ($d) {
                return bakery_planning_date_compact((string)$d);
            }, $w['under_dates']);
            $html .= $h(bakery_planning_num((int)$w['under_days'])) . '<span class="pc-results-sub">' . $h(implode(', ', $days)) . '</span>';
        } else {
            $html .= $h(bakery_planning_num(0));
        }
        $html .= '</td><td>';
        if ($w['cash_state'] === 'none' || $w['cash_state'] === 'not_recorded' || $w['cash_pct'] === null) {
            $html .= $meter(null) . bakery_planning_results_nr();
        } else {
            $html .= $meter((int)$w['cash_pct']) . '<span class="pc-results-sub">' . $h(bakery_t('planning_console.results_cash_on', [
                'done' => bakery_planning_num((int)$w['cash_n']),
                'stops' => bakery_planning_n('closed_stops', (int)$w['closed']),
            ])) . '</span>';
        }
        $html .= '</td></tr>';
    }
    $html .= '</tbody></table></div>';
    $t = $rm['trust'];
    $notes = [];
    if ($t['cash_state'] === 'since' && $t['cash_since'] !== null) {
        $notes[] = bakery_t('planning_console.results_cash_note_since', ['date' => bakery_planning_date_short((string)$t['cash_since'])]);
    } elseif ($t['cash_state'] === 'ok') {
        $notes[] = bakery_t('planning_console.results_cash_note_ok');
    } else {
        $notes[] = bakery_t('planning_console.results_cash_note_none');
    }
    if ($t['cash_last'] !== null) {
        $notes[] = bakery_t('planning_console.results_cash_last', ['date' => bakery_planning_date_short((string)$t['cash_last'])]);
    }
    $notes[] = bakery_t('planning_console.results_confirmed_note');
    $notes[] = bakery_planning_t('planning_console.results_under_note', ['pct' => (int)$t['under_pct'], 'count' => (int)$t['hatch_days']]);
    $notes[] = bakery_t('planning_console.ins_closeout_note');
    $html .= '<ul class="pc-results-notes">';
    foreach ($notes as $n) {
        $html .= '<li class="pc-note">' . $h($n) . '</li>';
    }
    return $html . '</ul>';
}

/** The results lens: lead cards, the weekly chart and table, then the breakdowns. */
function bakery_planning_render_lens_results(array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $rm = bakery_planning_results_model($m);
    $D = (string)($m['req']['date'] ?? '');
    $first = (string)$rm['first_monday'];
    $last = (string)($rm['last_recorded'] ?? $first);
    $html = '<div class="pc-results">';
    // D's week is partial today, complete for a past D, and not started for a D ahead.
    $dState = (string)($rm['weeks'][$rm['d_week']]['state'] ?? 'ahead');
    $introKey = ['partial' => 'planning_console.results_intro', 'full' => 'planning_console.results_intro_full'][$dState] ?? 'planning_console.results_intro_ahead';
    $html .= '<p class="pc-results-intro">' . $h(bakery_planning_t($introKey, [
        'count' => count($rm['weeks']) - 1,
        'date' => bakery_planning_date_short((string)$rm['d_week']),
    ])) . '</p>';
    $html .= bakery_planning_results_render_cards($m, $rm);
    $html .= bakery_planning_results_section('pc-results-weekly', 'planning_console.results_weekly_title', bakery_t('planning_console.results_weekly_note'),
        bakery_planning_results_render_chart($m, $rm) . bakery_planning_results_render_weekly($m, $rm),
        [
            bakery_planning_link_pair('review', ['from' => $first, 'to' => $last]),
            bakery_planning_link_pair('billing', []),
        ]);
    $html .= bakery_planning_results_section('pc-results-weekday', 'planning_console.results_weekday_title', bakery_t('planning_console.results_weekday_note'),
        bakery_planning_results_render_weekday($m, $rm),
        [['planning_console.open_week', bakery_planning_self_link($m, ['lens' => 'week', 'date' => $D])]]);
    $html .= bakery_planning_results_section('pc-results-drivers', 'planning_console.results_drivers_title', bakery_t('planning_console.results_drivers_note'),
        bakery_planning_results_render_drivers($m, $rm),
        [
            bakery_planning_link_pair('closeout', ['date' => $last, 'attention' => 'open']),
            bakery_planning_link_pair('route_summary', ['date' => $last]),
        ]);
    $html .= bakery_planning_results_section('pc-results-lines', 'planning_console.results_lines_title', bakery_t('planning_console.results_lines_note'),
        bakery_planning_results_render_lines($m, $rm),
        [
            bakery_planning_link_pair('production', ['date' => $D]),
            bakery_planning_link_pair('production_center', ['date' => $D]),
        ]);
    $html .= bakery_planning_render_keep_table($m);
    $html .= bakery_planning_results_section('pc-results-customers', 'planning_console.results_customers_title', bakery_t('planning_console.results_customers_note'),
        bakery_planning_results_render_customers($m, $rm),
        [
            bakery_planning_link_pair('customers', []),
            bakery_planning_link_pair('standing_routes', []),
        ]);
    $html .= bakery_planning_results_section('pc-results-trust', 'planning_console.results_trust_title', bakery_t('planning_console.results_trust_note'),
        bakery_planning_results_render_trust($m, $rm),
        [
            bakery_planning_link_pair('closeout', ['date' => $last, 'attention' => 'open']),
            bakery_planning_link_pair('review', ['from' => $first, 'to' => $last]),
        ]);
    return $html . '</div>';
}

/**
 * The whole page body: <main> with the header, the lens bar, the active lens only, its
 * rail, the drawer slot and the toast. $drawer is the server-rendered deep-link drawer.
 * The week lens is the v1 board (strip, matrix or zones, full rail).
 */
function bakery_planning_render_page(array $m, ?array $drawer = null, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $req = $m['req'];
    $lens = (string)($m['lens'] ?? 'week');
    $html = '<main class="pc pc--' . $h($lens) . '" data-pc-root data-lens="' . $h($lens) . '" data-date="' . $h($req['date']) . '" data-today="' . $h($m['today']) . '" data-view="' . $h($req['view']) . '">';
    $html .= bakery_planning_render_header($m, $ctx);
    $rules = bakery_planning_lens_rules($lens);
    $railModel = $m;
    $railModel['insights'] = bakery_planning_lens_insights($m['insights'] ?? [], $lens, (string)$req['date']);
    $rail = $rules === [] ? '' : bakery_planning_render_rail($railModel, $ctx);
    if ($lens === 'week') {
        $html .= bakery_planning_render_week_totals($m);
        $html .= bakery_planning_render_strip($m, $ctx);
        $html .= '<div class="pc-body"><div class="pc-main">';
        $html .= $req['view'] === 'zones' ? bakery_planning_render_zones($m, $ctx) : bakery_planning_render_matrix($m, $ctx);
        $html .= '</div>' . $rail . '</div>';
    } else {
        $fn = 'bakery_planning_render_lens_' . $lens;
        $body = function_exists($fn) ? (string)$fn($m, $ctx) : '';
        $html .= '<div class="pc-body' . ($rail === '' ? ' pc-body--full' : '') . '"><div class="pc-main">' . $body . '</div>' . $rail . '</div>';
    }
    $html .= '<div class="pc-drawer" data-pc-drawer role="dialog" aria-modal="false" aria-label="' . $h(bakery_t('planning_console.drawer_lines')) . '"' . ($drawer === null ? ' hidden' : '') . '>'
        . ($drawer !== null ? bakery_planning_render_drawer($drawer, $ctx) : '') . '</div>';
    $html .= '<div class="pc-toast" data-pc-toast role="status" aria-live="polite" hidden></div>';
    return $html . '</main>';
}

/**
 * JSON answer for part=drawer. Read only.
 *
 * @return array{status:int,body:array}
 */
function bakery_planning_drawer_response(PDO $db, array $req, string $today): array
{
    $d = bakery_planning_drawer($db, (int)($req['customer_id'] ?? 0), (string)($req['on'] ?? ''), $today);
    if ($d === null) {
        return ['status' => 404, 'body' => ['ok' => false, 'error' => bakery_t('planning_console.no_rows')]];
    }
    return ['status' => 200, 'body' => [
        'ok' => true,
        'customer_id' => (int)$req['customer_id'],
        'on' => (string)$req['on'],
        'html' => bakery_planning_render_drawer($d, []),
        'cell_html' => bakery_planning_render_cell($d['cell'], []),
    ]];
}

/**
 * JSON answer for part=carry. Today only. Read only.
 *
 * @return array{status:int,body:array}
 */
function bakery_planning_carry_response(PDO $db, array $req, string $today): array
{
    if ((string)($req['date'] ?? '') !== $today) {
        return ['status' => 400, 'body' => ['ok' => false, 'error' => 'today_only']];
    }
    $exposure = bakery_planning_carry_exposure($db, $today, $today);
    $body = ['ok' => true] + $exposure;
    if (!empty($exposure['real_miss'])) {
        $body['real_miss_note'] = bakery_t('planning_console.carry_real_miss_note');
    }
    return ['status' => 200, 'body' => $body];
}

