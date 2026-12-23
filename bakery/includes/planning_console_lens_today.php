<?php
/**
 * Planning Console, part 13 of 16: 4.9 Today lens.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.9 Today lens
 * --------------------------------------------------------------------- */

/* ------------------------------------------------------------------------
 * Lens: today (the cockpit and the role home).
 *
 * For D, top to bottom: did the day before close, who is on the road on D, is D+1
 * ready, what bakes on D, the next 7 days, quick links. The rail (R1, R2, R3a, R4,
 * T15, NG) sits beside it, so nothing here repeats a rail item as a section.
 *
 * bakery_planning_today_model() is pure and numbers only: it reads $m and nothing
 * else (no query, no global). The renderers only format what the model returns.
 * Rules kept here: carries are out of every total and shown apart; a driver or day
 * with nothing closed says "Not recorded", never 0 and never green; money is the
 * stored order value only; committed and forecast pieces are never one number.
 * --------------------------------------------------------------------- */

/** Basis of one delivery date: past, committed (dated and generated) or forecast. */
function bakery_planning_today_basis(string $d, string $today, string $horizonEnd, array $agg): string
{
    if ($d < $today) {
        return 'past';
    }
    if ($d > $horizonEnd || !empty($agg['not_generated']) || (int)($agg['orders_nc'] ?? 0) === 0) {
        return 'forecast';
    }
    return 'committed';
}

/**
 * The last horizon date the generator filled: not "not generated" and holding orders.
 * $loadedTo is the last date whose orders were loaded. Null when the loaded data stops
 * before the horizon and the answer could be later (a D far in the past).
 */
function bakery_planning_today_built_through(array $series, string $horizonEnd, string $loadedTo = '9999-12-31'): ?string
{
    $dates = array_map('strval', array_keys($series));
    if ($dates === []) {
        return null;
    }
    sort($dates);
    $last = min($dates[count($dates) - 1], $loadedTo);
    $found = null;
    foreach ($dates as $d) {
        if ($d > $horizonEnd || $d > $last) {
            break;
        }
        $agg = $series[$d];
        if ((int)($agg['orders_nc'] ?? 0) > 0 && empty($agg['not_generated'])) {
            $found = $d;
        }
    }
    if ($found === null || ($last < $horizonEnd && $found === $last)) {
        return null;
    }
    return $found;
}

/**
 * Ordered money for one date from the stored order values. Null when nothing is priced:
 * an order whose every line has no price is not a $0 order. Partial when some lines have
 * no price, so the figure is a floor.
 *
 * @return array{value:?float,partial:bool,unpriced:int}
 */
function bakery_planning_today_ordered_value(array $agg): array
{
    $unpriced = (int)($agg['unpriced_lines'] ?? 0);
    $raw = $agg['ordered_value'] ?? null;
    $value = $raw === null ? null : round((float)$raw, 2);
    if ($value !== null && $value <= 0.0 && $unpriced > 0) {
        $value = null;
    }
    return ['value' => $value, 'partial' => $value !== null && $unpriced > 0, 'unpriced' => $unpriced];
}

/** Bar width in 5% steps for .pc-meter data-w. */
function bakery_planning_today_meter(int $part, int $whole): int
{
    if ($whole <= 0 || $part <= 0) {
        return 0;
    }
    $w = (int)(round(($part / $whole) * 20) * 5);
    return max(0, min(100, $w));
}

/** Drivers sorted by stops (dated plus standing), most first, then by name. */
function bakery_planning_today_sort_drivers(array $rows): array
{
    $rows = array_values($rows);
    usort($rows, static function ($a, $b) {
        $sa = (int)$a['stops'] + (int)($a['standing_stops'] ?? 0);
        $sb = (int)$b['stops'] + (int)($b['standing_stops'] ?? 0);
        return [$sb, (string)$a['name']] <=> [$sa, (string)$b['name']];
    });
    return $rows;
}

/**
 * Cells of one matrix date in the given states, for the "who" lists.
 *
 * @return array<string,list<array{customer_id:int,name:string,state:string,standing_pcs:int,dated_pcs:?int,eff_qty:int}>>
 */
function bakery_planning_today_cells(array $m, string $d, array $states, bool $routedOnlyEmpty = true): array
{
    $out = array_fill_keys($states, []);
    foreach (($m['core']['rows_all'] ?? []) as $cid => $row) {
        $cell = $row['cells'][$d] ?? null;
        if (!is_array($cell)) {
            continue;
        }
        $state = (string)($cell['state'] ?? '');
        if (!isset($out[$state])) {
            continue;
        }
        // Route stops with no pieces: only routed orders, the same count as the series.
        if ($state === 'route_empty' && $routedOnlyEmpty && ($cell['assignment_id'] ?? null) === null) {
            continue;
        }
        $out[$state][] = [
            'customer_id' => (int)$cid,
            'name' => (string)($cell['customer_name'] ?? ($row['customer']['name'] ?? '')),
            'state' => $state,
            'standing_pcs' => (int)($cell['standing_pcs'] ?? 0),
            'dated_pcs' => ($cell['dated_pcs'] ?? null) !== null ? (int)$cell['dated_pcs'] : null,
            'eff_qty' => (int)($cell['eff_qty'] ?? 0),
        ];
    }
    foreach ($out as $state => $list) {
        usort($list, static function ($a, $b) {
            return strnatcasecmp($a['name'], $b['name']);
        });
        $out[$state] = $list;
    }
    return $out;
}

/** Section 1: routed, non-carry stops on the day before D, one row per driver. */
function bakery_planning_today_closed(array $m, string $y): array
{
    $today = (string)$m['today'];
    $agg = $m['core']['series'][$y] ?? [];
    $out = [
        'date' => $y,
        'ready' => $y < $today,
        'under_recorded' => !empty($agg['under_recorded']),
        'drivers' => [],
        'stops' => 0,
        'closed' => 0,
        'confirmed' => 0,
        'confirmed_value' => null,
        'photo_stops' => 0,
        'carry_orders' => 0,
        'carry_pcs' => 0,
        'state' => 'none',
    ];
    if (!$out['ready']) {
        $out['state'] = 'not_yet';
        return $out;
    }
    $photos = $m['core']['photo_days'] ?? [];
    $rows = [];
    foreach (($m['core']['orders'] ?? []) as $o) {
        if ((string)$o['order_date'] !== $y) {
            continue;
        }
        if (bakery_planning_is_carry($o)) {
            $out['carry_orders']++;
            $out['carry_pcs'] += (int)$o['pcs'];
            continue;
        }
        if (($o['assignment_id'] ?? null) === null) {
            continue;
        }
        $did = ($o['driver_id'] ?? null) !== null ? (int)$o['driver_id'] : 0;
        if (!isset($rows[$did])) {
            $rows[$did] = [
                'driver_id' => $did > 0 ? $did : null,
                'name' => $did > 0 ? bakery_planning_driver_name($m, $did) : '',
                'stops' => 0,
                'closed' => 0,
                'open' => 0,
                'confirmed' => 0,
                'confirmed_value' => null,
                'photo_stops' => 0,
                'photo_day' => false,
                'state' => 'not_recorded',
                'tone' => 'warn',
                'meter' => 0,
            ];
        }
        $r = &$rows[$did];
        $r['stops']++;
        if (bakery_planning_order_closed($o)) {
            $r['closed']++;
        }
        if (bakery_planning_order_confirmed($o)) {
            $r['confirmed']++;
            // The stored confirmed total only; a confirmation with no total adds no money.
            $money = bakery_planning_money($o, true);
            if ($money['confirmed'] !== null) {
                $r['confirmed_value'] = round(($r['confirmed_value'] ?? 0.0) + (float)$money['confirmed'], 2);
            }
        }
        if ((int)($photos[(int)$o['customer_id']][$y]['n'] ?? 0) > 0) {
            $r['photo_stops']++;
        }
        unset($r);
    }
    foreach ($rows as &$r) {
        $r['open'] = $r['stops'] - $r['closed'];
        $r['photo_day'] = $r['photo_stops'] > 0;
        // Stops and nothing closed: not recorded, never 0% and never green.
        $r['state'] = $r['closed'] === 0 ? 'not_recorded' : ($r['closed'] >= $r['stops'] ? 'closed' : 'partial');
        $r['tone'] = $r['state'] === 'not_recorded' ? 'warn' : ($r['state'] === 'closed' ? 'ok' : '');
        $r['meter'] = bakery_planning_today_meter($r['closed'], $r['stops']);
        $out['stops'] += $r['stops'];
        $out['closed'] += $r['closed'];
        $out['confirmed'] += $r['confirmed'];
        $out['photo_stops'] += $r['photo_stops'];
        if ($r['confirmed_value'] !== null) {
            $out['confirmed_value'] = round(($out['confirmed_value'] ?? 0.0) + $r['confirmed_value'], 2);
        }
    }
    unset($r);
    $out['drivers'] = bakery_planning_today_sort_drivers($rows);
    if ($out['stops'] === 0) {
        $out['state'] = $out['under_recorded'] ? 'not_recorded' : 'none';
    } else {
        $out['state'] = $out['closed'] === 0 ? 'not_recorded' : ($out['closed'] >= $out['stops'] ? 'closed' : 'partial');
    }
    return $out;
}

/**
 * Driver load on one matrix date: the footer, split by basis. A footer counts every cell
 * with a driver that is not skipped, inactive, carried or empty; here a cell holding a dated
 * order is a stop, and a cell with no order is standing with no order yet (a forecast on a
 * date not built, "missing" on a built one), so the two are never one number. On a past
 * date a cell with no order was no delivery, so it is left out. Finish times come from the
 * footer; closed counts the orders on that date. When Manager's rows are loaded (today lens,
 * D and D+1), stops, pcs and closed all come from those rows; cap_stops keeps the grid count.
 *
 * @return array<int,array{stops:int,pcs:int,standing_stops:int,standing_pcs:int,closed:int,cap_stops:int,footer_stops:int,finish:?string,over_time:bool}>
 */
function bakery_planning_today_driver_load(array $m, string $d): array
{
    $today = (string)$m['today'];
    $footers = $m['footers'][$d] ?? [];
    $blank = ['stops' => 0, 'pcs' => 0, 'standing_stops' => 0, 'standing_pcs' => 0, 'closed' => 0, 'footer_stops' => 0, 'finish' => null, 'over_time' => false];
    $rows = [];
    foreach ($footers as $did => $f) {
        $rows[(int)$did] = $blank;
        $rows[(int)$did]['footer_stops'] = (int)($f['stops'] ?? 0);
        $rows[(int)$did]['finish'] = ($f['finish'] ?? null) !== null ? (string)$f['finish'] : null;
        $rows[(int)$did]['over_time'] = !empty($f['over_time']);
    }
    foreach (($m['core']['rows_all'] ?? []) as $cid => $row) {
        $cell = $row['cells'][$d] ?? null;
        if (!is_array($cell) || ($cell['driver_id'] ?? null) === null
            || in_array((string)($cell['state'] ?? ''), ['skipped', 'inactive', 'carry', 'none'], true)) {
            continue;
        }
        $did = (int)$cell['driver_id'];
        if (!isset($rows[$did])) {
            $rows[$did] = $blank;
        }
        if (($cell['order_id'] ?? null) !== null) {
            $rows[$did]['stops']++;
            $rows[$did]['pcs'] += (int)($cell['eff_qty'] ?? 0);
            $order = $m['core']['orders_idx'][(int)$cid][$d] ?? null;
            if (is_array($order) && bakery_planning_order_closed($order)) {
                $rows[$did]['closed']++;
            }
        } elseif ($d >= $today) {
            $rows[$did]['standing_stops']++;
            $rows[$did]['standing_pcs'] += (int)($cell['eff_qty'] ?? 0);
        }
    }
    // The 15-stop cap and the own-max ceiling keep counting live stops only (skipped and
    // carried stops stay out). Whether skipped stops should count there is the owner's call.
    foreach ($rows as $did => &$r) {
        $r['cap_stops'] = $r['stops'];
    }
    unset($r);
    // Manager's rows replace stops, pieces and closed together, so one card reads one set of
    // stops. Standing with no order stays apart.
    $managed = $m['route_stops'][$d] ?? null;
    if (is_array($managed)) {
        foreach ($rows as $did => &$r) {
            $load = $managed[(int)$did] ?? null;
            $r['stops'] = (int)($load['stops'] ?? 0);
            $r['pcs'] = (int)($load['pcs'] ?? 0);
            $r['closed'] = (int)($load['closed'] ?? 0);
        }
        unset($r);
        foreach ($managed as $did => $load) {
            $did = (int)$did;
            if ((int)($load['stops'] ?? 0) <= 0 || isset($rows[$did])) {
                continue;
            }
            $rows[$did] = $blank;
            $rows[$did]['cap_stops'] = 0;
            $rows[$did]['stops'] = (int)$load['stops'];
            $rows[$did]['pcs'] = (int)($load['pcs'] ?? 0);
            $rows[$did]['closed'] = (int)($load['closed'] ?? 0);
        }
    }
    foreach ($rows as $did => $r) {
        if ($r['stops'] === 0 && $r['standing_stops'] === 0) {
            unset($rows[$did]);
        }
    }
    return $rows;
}

/**
 * Drivers on one date with each driver's own usual ceiling. The ceiling comes from recorded
 * days before min(D, today), so stops already planned ahead never raise it.
 *
 * @return list<array>
 */
function bakery_planning_today_drivers(array $m, string $d, array $own): array
{
    $today = (string)$m['today'];
    $cap = (int)($m['max_stops'] ?? 0);
    $out = [];
    foreach (bakery_planning_today_driver_load($m, $d) as $did => $r) {
        $max = isset($own[$did]) ? (int)$own[$did]['max'] : null;
        // Ceilings compare live stops only, as before Manager's count was shown.
        $total = $r['cap_stops'] + $r['standing_stops'];
        $above = $max !== null && $total > $max;
        $overCap = $cap > 0 && $did > 0 && $d >= $today && $total > $cap;
        $closed = $d <= $today ? $r['closed'] : null;
        $state = 'ok';
        if ($d < $today && $r['stops'] > 0 && $r['closed'] === 0) {
            $state = 'not_recorded';
        } elseif ($above || $overCap || $r['over_time']) {
            $state = 'warn';
        }
        $out[] = [
            'driver_id' => $did > 0 ? (int)$did : null,
            'name' => $did > 0 ? bakery_planning_driver_name($m, (int)$did) : '',
            'stops' => $r['stops'],
            'pcs' => $r['pcs'],
            'standing_stops' => $r['standing_stops'],
            'standing_pcs' => $r['standing_pcs'],
            'closed' => $closed,
            'finish' => $r['finish'],
            'over_time' => $r['over_time'],
            'own_max' => $max,
            'above_own_max' => $above,
            'max_stops' => $cap > 0 ? $cap : null,
            'over_cap' => $overCap,
            'state' => $state,
        ];
    }
    return bakery_planning_today_sort_drivers($out);
}

/** Section 2: drivers on D, unrouted orders on D, the carry control. */
function bakery_planning_today_road(array $m, string $D): array
{
    $today = (string)$m['today'];
    $horizonEnd = (string)$m['horizon_end'];
    $th = $m['th'] ?? bakery_planning_thresholds();
    $agg = $m['core']['series'][$D] ?? [];
    $basis = bakery_planning_today_basis($D, $today, $horizonEnd, $agg);
    $own = bakery_planning_driver_own_max($m['core']['orders'] ?? [], $m['core']['series'] ?? [], min($D, $today), $th);
    $drivers = bakery_planning_today_drivers($m, $D, $own);
    $tot = ['stops' => 0, 'pcs' => 0, 'standing_stops' => 0, 'standing_pcs' => 0, 'closed' => 0];
    foreach ($drivers as $r) {
        foreach (['stops', 'pcs', 'standing_stops', 'standing_pcs'] as $k) {
            $tot[$k] += (int)$r[$k];
        }
        $tot['closed'] += (int)$r['closed'];
    }
    $who = bakery_planning_today_cells($m, $D, ['unrouted', 'missing']);
    // Orders taken off the route that still hold pieces: neither a stop nor unrouted.
    $removed = 0;
    $removedPcs = 0;
    foreach (($m['core']['orders'] ?? []) as $o) {
        if ((string)$o['order_date'] === $D && !bakery_planning_is_carry($o) && ($o['assignment_id'] ?? null) === null
            && ($o['removal_id'] ?? null) !== null && (int)$o['pcs'] > 0) {
            $removed++;
            $removedPcs += (int)$o['pcs'];
        }
    }
    // A forecast day: standing pieces whose customer has no standing driver are on no route.
    $noRoute = 0;
    $noRoutePcs = 0;
    if ($basis === 'forecast') {
        foreach (($m['core']['rows_all'] ?? []) as $row) {
            $cell = $row['cells'][$D] ?? null;
            if (is_array($cell) && !empty($cell['marks']['no_route'])) {
                $noRoute++;
                $noRoutePcs += (int)($cell['standing_pcs'] ?? 0);
            }
        }
    }
    return [
        'date' => $D,
        'basis' => $basis,
        'is_today' => $D === $today,
        'holiday' => !empty($agg['holiday']),
        'drivers' => $drivers,
        'stops' => $tot['stops'],
        'pcs' => $tot['pcs'],
        'standing_stops' => $tot['standing_stops'],
        'standing_pcs' => $tot['standing_pcs'],
        'closed' => $D <= $today ? $tot['closed'] : null,
        'unrouted' => (int)($agg['unrouted'] ?? 0),
        'unrouted_pcs' => (int)($agg['unrouted_pcs'] ?? 0),
        'unrouted_who' => $who['unrouted'],
        'removed_open' => $removed,
        'removed_pcs' => $removedPcs,
        'no_route' => $noRoute,
        'no_route_pcs' => $noRoutePcs,
        // Standing customers with no order on a generated date.
        'missing' => $basis === 'committed' ? (int)($agg['missing'] ?? 0) : 0,
        'missing_who' => $basis === 'committed' ? $who['missing'] : [],
        'carry_orders' => (int)($agg['orders_carry'] ?? 0),
        'carry_pcs' => (int)($agg['pcs_carry'] ?? 0),
        'carry_button' => $D === $today && !empty($m['carry_today']),
    ];
}

/** Section 3: is D+1 ready? Counts from the series, changed from the matrix cells. */
function bakery_planning_today_ready(array $m, string $t): array
{
    $today = (string)$m['today'];
    $horizonEnd = (string)$m['horizon_end'];
    $th = $m['th'] ?? bakery_planning_thresholds();
    $agg = $m['core']['series'][$t] ?? [];
    $basis = bakery_planning_today_basis($t, $today, $horizonEnd, $agg);
    $cells = bakery_planning_today_cells($m, $t, ['missing', 'unrouted', 'route_empty', 'changed', 'one_off']);
    $own = bakery_planning_driver_own_max($m['core']['orders'] ?? [], $m['core']['series'] ?? [], min($t, $today), $th);
    $money = bakery_planning_today_ordered_value($agg);
    // An empty order counts its standing pieces (the demand rule, as in the bake section), so it
    // is listed apart and not as a route stop with no pieces.
    $dmT = bakery_planning_demand_for_date($m['core'] ?? [], $t, $today, $horizonEnd);
    $shellCids = [];
    foreach ($dmT['by_customer'] as $cid => $c) {
        if ($c['basis'] === 'shell') {
            $shellCids[(int)$cid] = true;
        }
    }
    $routeEmpty = array_values(array_filter($cells['route_empty'], static function (array $r) use ($shellCids): bool {
        return !isset($shellCids[(int)$r['customer_id']]);
    }));
    $routedEmpty = max(0, (int)($agg['routed_empty'] ?? 0) - (count($cells['route_empty']) - count($routeEmpty)));
    $out = [
        'date' => $t,
        'basis' => $basis,
        'holiday' => !empty($agg['holiday']),
        'not_generated' => !empty($agg['not_generated']),
        'orders' => (int)($agg['orders_nc'] ?? 0),
        'pcs' => (int)($agg['pcs'] ?? 0),
        'forecast_pcs' => (int)($agg['standing_pcs_forecast'] ?? 0),
        'expected' => (int)($agg['expected_customers'] ?? 0),
        // Null means no stored price yet: never shown as $0.
        'ordered_value' => $money['value'],
        'ordered_partial' => $money['partial'],
        'unpriced_lines' => $money['unpriced'],
        'missing' => (int)($agg['missing'] ?? 0),
        'unrouted' => (int)($agg['unrouted'] ?? 0),
        'unrouted_pcs' => (int)($agg['unrouted_pcs'] ?? 0),
        'routed_empty' => $routedEmpty,
        'shell' => (int)$dmT['shell'],
        'shell_pcs' => (int)$dmT['shell_pcs'],
        'changed' => count($cells['changed']),
        'one_off' => count($cells['one_off']),
        'carry_orders' => (int)($agg['orders_carry'] ?? 0),
        'drivers' => bakery_planning_today_drivers($m, $t, $own),
        'who' => [
            'missing' => $cells['missing'],
            'unrouted' => $cells['unrouted'],
            'route_empty' => $routeEmpty,
            'changed' => $cells['changed'],
        ],
        'stops' => (int)($agg['stops_nc'] ?? 0),
        'closed' => ($agg['closed_nc'] ?? null) !== null ? (int)$agg['closed_nc'] : null,
        'checks' => 0,
        'answer' => 'ready',
        'built_on' => null,
        'band' => null,
    ];
    if ($basis === 'committed') {
        // Route stops with no pieces are listed, not counted: most are on-demand stops.
        $out['checks'] = $out['missing'] + $out['unrouted'];
        $out['answer'] = $out['checks'] > 0 ? 'check' : 'ready';
    } elseif ($basis === 'forecast') {
        $out['answer'] = ($t <= $horizonEnd && $out['not_generated']) ? 'not_generated' : 'forecast';
        if ($t > $horizonEnd) {
            // Generation fills a date once it enters the horizon (today to horizon_end).
            $span = (int)(new DateTimeImmutable($today))->diff(new DateTimeImmutable($horizonEnd))->days;
            $out['built_on'] = bakery_planning_add_days($t, -$span);
        }
        $band = bakery_planning_extras_band($m['core']['orders'] ?? [], $m['core']['standing'] ?? [], $m['core']['series'] ?? [], bakery_planning_dow($t), $today, $th);
        if ($band['pcs'] !== null && (int)$band['pcs'] > 0) {
            $out['band'] = ['pcs' => (int)$band['pcs'], 'n' => (int)$band['n']];
        }
    } else {
        $out['answer'] = 'past';
    }
    return $out;
}

/** Words already on the screen: a multi-day bake's sum is a cycle total, not one night. */
function bakery_planning_cycle_label(): string
{
    return bakery_t('baker_day.cycle_label') . ' · ' . bakery_t('planning_console.kitchen_col_total');
}

/**
 * Section 4: the bake runs whose bake date is D. Pieces split by basis per line, so on the
 * books, standing forecast and empty-order standing pieces are never one number.
 */
function bakery_planning_today_bake(array $m, string $D): array
{
    $meta = $m['lens_data']['products'] ?? [];
    $covers = [];
    foreach ([BAKERY_PRODUCTION_CADENCE_DAILY, BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR] as $family) {
        foreach (bakery_production_cadence_cover_dates($family, $D) as $d) {
            $covers[$d] = true;
        }
    }
    $coverDates = array_keys($covers);
    sort($coverDates);
    $demand = bakery_planning_demand_dates($m, $coverDates);
    // Carried copies are not split by family, so the note counts the daily run's dates only:
    // the Sour Flour covers overlap the next daily runs and would count a carry twice.
    $carry = 0;
    foreach (bakery_production_cadence_cover_dates(BAKERY_PRODUCTION_CADENCE_DAILY, $D) as $d) {
        $carry += (int)($demand[$d]['carry_pcs'] ?? 0);
    }
    $runs = [];
    foreach (bakery_planning_kitchen_runs($m, $D, $D, $demand) as $run) {
        $family = (string)$run['family'];
        // The run's line groups, each split by where its pieces come from.
        $lines = [];
        foreach ($run['groups'] as $g) {
            $lines[(string)$g['line']] = ['line' => (string)$g['line'], 'dated' => 0, 'forecast' => 0, 'shell' => 0];
        }
        foreach ($run['covers'] as $d) {
            foreach (($demand[$d]['by_customer'] ?? []) as $c) {
                $b = in_array($c['basis'], ['dated', 'forecast', 'shell'], true) ? (string)$c['basis'] : 'forecast';
                foreach ($c['products'] as $pid => $q) {
                    $p = $meta[(int)$pid] ?? null;
                    if ((string)($p['family'] ?? BAKERY_PRODUCTION_CADENCE_DAILY) !== $family || (int)$q <= 0) {
                        continue;
                    }
                    $line = (string)($p['line'] ?? '');
                    if (!isset($lines[$line])) {
                        $lines[$line] = ['line' => $line, 'dated' => 0, 'forecast' => 0, 'shell' => 0];
                    }
                    $lines[$line][$b] += (int)$q;
                }
            }
        }
        $familyOf = static function (int $pid) use ($meta): string {
            return (string)($meta[$pid]['family'] ?? BAKERY_PRODUCTION_CADENCE_DAILY);
        };
        $days = [];
        foreach ($run['covers'] as $d) {
            $dated = 0;
            $forecast = 0;
            $shell = 0;
            foreach (($demand[$d]['by_customer'] ?? []) as $c) {
                $fam = 0;
                foreach ($c['products'] as $pid => $q) {
                    if ($familyOf((int)$pid) === $family) {
                        $fam += (int)$q;
                    }
                }
                if ($c['basis'] === 'dated') {
                    $dated += $fam;
                } elseif ($c['basis'] === 'shell') {
                    $shell += $fam;
                } else {
                    $forecast += $fam;
                }
            }
            $days[(string)$d] = ['dated' => $dated, 'forecast' => $forecast, 'shell' => $shell];
        }
        $runs[] = [
            'bake_date' => (string)$run['bake_date'],
            'family' => $family,
            'covers' => array_values($run['covers']),
            'first_cover' => (string)($run['covers'][0] ?? $D),
            'basis' => (string)$run['basis'],
            'holiday_bake' => !empty($run['holiday_bake']),
            'dated_pcs' => (int)$run['dated_pcs'],
            // Empty-order standing pieces sit inside the run's forecast; named apart here.
            'forecast_pcs' => max(0, (int)$run['forecast_pcs'] - (int)$run['shell_pcs']),
            'shell_pcs' => (int)$run['shell_pcs'],
            'unrouted_pcs' => (int)$run['unrouted_pcs'],
            'days' => $days,
            'lines' => array_values(array_filter($lines, static function ($l) {
                return $l['dated'] + $l['forecast'] + $l['shell'] > 0;
            })),
        ];
    }
    return ['date' => $D, 'runs' => $runs, 'carry_pcs' => $carry, 'cover_dates' => $coverDates];
}

/** Section 5: seven mini days D..D+6 from the strip. Dated or forecast, never blended. */
function bakery_planning_today_week(array $m, string $D): array
{
    $today = (string)$m['today'];
    $horizonEnd = (string)$m['horizon_end'];
    $out = [];
    foreach (bakery_planning_date_range($D, bakery_planning_add_days($D, 6)) as $d) {
        $s = $m['strip'][$d] ?? ($m['core']['series'][$d] ?? []);
        $basis = bakery_planning_today_basis($d, $today, $horizonEnd, $s);
        $isPast = $basis === 'past';
        $notRecorded = $isPast && (int)($s['orders_nc'] ?? 0) === 0;
        $bookPcs = 0;
        if ($basis === 'forecast') {
            // Dated beats standing per customer: hand orders already in stay on the books, apart.
            $dm = bakery_planning_demand_for_date($m['core'] ?? [], $d, $today, $horizonEnd);
            $pcs = (int)$dm['forecast_pcs'];
            $bookPcs = (int)$dm['dated_pcs'];
            $stops = 0;
            foreach ($dm['by_customer'] as $c) {
                $stops += !empty($c['routed']) ? 1 : 0;
            }
        } else {
            $pcs = $notRecorded ? null : (int)($s['pcs'] ?? 0);
            $stops = $notRecorded ? null : (int)($s['stops_nc'] ?? 0);
        }
        $flags = [];
        if (!$isPast && (int)($s['unrouted'] ?? 0) > 0) {
            $flags[] = ['kind' => 'unrouted', 'tone' => 'bad', 'count' => (int)$s['unrouted']];
        }
        if (!$isPast && !empty($s['not_generated'])) {
            $flags[] = ['kind' => 'not_generated', 'tone' => 'warn', 'count' => 0];
        }
        if (!empty($s['holiday'])) {
            $flags[] = ['kind' => 'holiday', 'tone' => 'info', 'count' => 0];
        }
        if ($isPast && !empty($s['under_recorded'])) {
            $flags[] = ['kind' => 'under_recorded', 'tone' => 'nr', 'count' => 0];
        }
        $out[] = [
            'date' => $d,
            'dow' => bakery_planning_dow($d),
            'basis' => $basis,
            'pcs' => $pcs,
            'book_pcs' => $bookPcs,
            'stops' => $stops,
            'not_recorded' => $notRecorded,
            'hatched' => $isPast && !empty($s['under_recorded']),
            'holiday' => !empty($s['holiday']),
            'is_today' => $d === $today,
            'flags' => array_slice($flags, 0, 2),
            'more_flags' => max(0, count($flags) - 2),
        ];
    }
    return $out;
}

/**
 * The day that history figures (own max, likely extras, reliability) are read before: today,
 * so every lens agrees for the same forecast date. A D far in the past loads orders only up to
 * its own window, so the figures then end where the loaded orders end.
 */
function bakery_planning_history_before(array $m): string
{
    $today = (string)$m['today'];
    $to = (string)($m['window']['model_to'] ?? '');
    return $to !== '' ? min($today, bakery_planning_add_days($to, 1)) : $today;
}

/**
 * The today lens model. Pure: numbers and names from $m only.
 *
 * @return array{date:string,today:string,horizon_end:string,built_through:?string,closed:array,road:array,ready:array,bake:array,week:list<array>}
 */
function bakery_planning_today_model(array $m): array
{
    $today = (string)$m['today'];
    $D = (string)($m['req']['date'] ?? $today);
    return [
        'date' => $D,
        'today' => $today,
        'horizon_end' => (string)$m['horizon_end'],
        'built_through' => bakery_planning_today_built_through($m['core']['series'] ?? [], (string)$m['horizon_end'], (string)($m['window']['model_to'] ?? '9999-12-31')),
        'closed' => bakery_planning_today_closed($m, bakery_planning_add_days($D, -1)),
        'road' => bakery_planning_today_road($m, $D),
        'ready' => bakery_planning_today_ready($m, bakery_planning_add_days($D, 1)),
        'bake' => bakery_planning_today_bake($m, $D),
        'week' => bakery_planning_today_week($m, $D),
    ];
}

/* ---------- Renderers ---------- */

/** Basis chip. Every number in the lens names where it comes from. */
function bakery_planning_today_chip(string $basis): string
{
    static $keys = [
        'past' => 'planning_console.basis_past',
        'committed' => 'planning_console.basis_committed',
        'forecast' => 'planning_console.basis_forecast',
        'mixed' => 'planning_console.basis_mixed',
        'shell' => 'planning_console.basis_shell',
    ];
    $basis = isset($keys[$basis]) ? $basis : 'committed';
    $class = in_array($basis, ['past', 'committed'], true) ? $basis : 'forecast';
    return '<span class="pc-basis pc-basis--' . $class . '">' . bakery_planning_h(bakery_t($keys[$basis])) . '</span>';
}

/** A counted phrase, prefixed "≈" when it is a forecast. */
function bakery_planning_today_count(string $noun, int $n, bool $approx): string
{
    return ($approx ? '<span class="pc-approx">≈</span>' : '') . bakery_planning_h(bakery_planning_n($noun, $n));
}

/** "≈3 stops, ≈560 pcs": standing stops and pieces, always marked as a forecast. */
function bakery_planning_today_standing_pair(int $stops, int $pcs): string
{
    return bakery_planning_today_count('stops', $stops, true) . ', ' . bakery_planning_today_count('pieces', $pcs, true);
}

function bakery_planning_today_link(string $href, string $label, string $class = 'pc-link'): string
{
    if ($href === '') {
        return '';
    }
    return '<a class="' . bakery_planning_h($class) . '" href="' . bakery_planning_h($href) . '">' . bakery_planning_h($label) . '</a>';
}

/** @param list<array{0:string,1:string}> $links [href, label] */
function bakery_planning_today_linklist(array $links, string $class = 'pc-link'): string
{
    $items = '';
    foreach ($links as $pair) {
        $a = bakery_planning_today_link((string)$pair[0], (string)$pair[1], $class);
        if ($a !== '') {
            $items .= '<li>' . $a . '</li>';
        }
    }
    return $items === '' ? '' : '<ul class="pc-linklist">' . $items . '</ul>';
}

function bakery_planning_today_head(string $id, string $title, string $sub): string
{
    return '<div class="pc-section__head"><h2 id="' . bakery_planning_h($id) . '">' . bakery_planning_h($title) . '</h2>'
        . ($sub !== '' ? '<p>' . $sub . '</p>' : '') . '</div>';
}

function bakery_planning_today_driver_head(?int $driverId, string $name, string $extra = ''): string
{
    $chip = $driverId === null
        ? bakery_planning_driver_chip(null, null)
        : bakery_planning_driver_chip($driverId, $name !== '' ? $name : ('#' . $driverId));
    return '<h3 class="pc-today-card__head">' . $chip . $extra . '</h3>';
}

/** The "over the upper limit" flag, else the "above own max" flag, or ''. */
function bakery_planning_today_own_max_flag(array $d): string
{
    if (!empty($d['over_cap']) && (int)($d['max_stops'] ?? 0) > 0) {
        return ' <span class="pc-flag pc-flag--bad">' . bakery_planning_h(bakery_t('planning_console.over_max_stops', ['max' => bakery_planning_num((int)$d['max_stops'])])) . '</span>';
    }
    if (empty($d['above_own_max']) || $d['own_max'] === null) {
        return '';
    }
    return ' <span class="pc-flag pc-flag--warn">' . bakery_planning_h(bakery_t('planning_console.over_own_max', ['max' => bakery_planning_num((int)$d['own_max'])])) . '</span>';
}

/** Customers behind a count, each opening the drawer for that day. */
function bakery_planning_today_who(array $m, string $d, array $groups): string
{
    $total = 0;
    foreach ($groups as $g) {
        $total += count($g[1]);
    }
    if ($total === 0) {
        return '';
    }
    $html = '<details class="pc-today-who"><summary>' . bakery_planning_h(bakery_planning_t('planning_console.today_who', ['count' => $total])) . '</summary>';
    foreach ($groups as $g) {
        [$label, $list] = $g;
        if ($list === []) {
            continue;
        }
        $html .= '<h4 class="pc-today-who__head">' . bakery_planning_h($label) . '</h4><ul class="pc-today-who__list">';
        foreach ($list as $c) {
            $qty = bakery_planning_cell_pieces_text([
                'state' => $c['state'],
                'dated_pcs' => $c['dated_pcs'],
                'standing_pcs' => $c['standing_pcs'],
            ]);
            $html .= '<li><a href="' . bakery_planning_h(bakery_planning_self_link($m, ['customer_id' => $c['customer_id'], 'on' => $d])) . '">'
                . bakery_planning_h($c['name']) . '</a>'
                . ($qty !== '' && $qty !== '0' ? ' <span class="pc-muted">' . bakery_planning_h($qty) . '</span>' : '') . '</li>';
        }
        $html .= '</ul>';
    }
    return $html . '</details>';
}

function bakery_planning_today_render_closed(array $m, array $c): string
{
    $h = 'bakery_planning_h';
    $y = (string)$c['date'];
    $D = (string)$m['req']['date'];
    $isToday = $D === (string)$m['today'];
    $title = bakery_t($isToday ? 'planning_console.today_closed_title' : 'planning_console.today_closed_title_other');
    $html = '<section class="pc-section pc-today-sec" aria-labelledby="pc-today-closed">';
    if (empty($c['ready'])) {
        $html .= bakery_planning_today_head('pc-today-closed', $title, $h(bakery_planning_date_label($y)));
        return $html . '<p class="pc-muted">' . $h(bakery_t('planning_console.today_closed_nothing', ['date' => bakery_planning_date_label($y)])) . '</p></section>';
    }
    $sub = $h(bakery_planning_date_label($y)) . ' ' . bakery_planning_today_chip('past');
    if ((int)$c['stops'] > 0) {
        $sub .= ' · ' . ((int)$c['closed'] > 0
            ? $h(bakery_t('planning_console.today_closed_summary', ['closed' => bakery_planning_num((int)$c['closed']), 'stops' => bakery_planning_n('stops', (int)$c['stops'])]))
            : '<span class="pc-nr">' . $h(bakery_t('planning_console.not_recorded')) . '</span>');
        $sub .= ' · ' . ($c['confirmed_value'] !== null
            ? $h(bakery_t('planning_console.today_confirmed_total', ['money' => bakery_planning_money_short((float)$c['confirmed_value'])]))
            : $h(bakery_t('planning_console.today_kv_confirmed')) . ' <span class="pc-nr">' . $h(bakery_t('planning_console.not_recorded')) . '</span>');
    }
    $html .= bakery_planning_today_head('pc-today-closed', $title, $sub);
    if ($c['drivers'] === []) {
        $key = $c['state'] === 'not_recorded' ? 'planning_console.not_recorded' : 'planning_console.today_closed_none';
        $html .= '<p class="' . ($c['state'] === 'not_recorded' ? 'pc-nr' : 'pc-muted') . '">' . $h(bakery_t($key, ['date' => bakery_planning_date_label($y)])) . '</p>';
    } else {
        $html .= '<div class="pc-cards">';
        foreach ($c['drivers'] as $r) {
            $nr = $r['state'] === 'not_recorded';
            $html .= '<article class="pc-card pc-card--past' . ($nr ? ' pc-card--warn' : '') . '">'
                . bakery_planning_today_driver_head($r['driver_id'], (string)$r['name']);
            if ($nr) {
                $html .= '<p class="pc-big pc-nr">' . $h(bakery_t('planning_console.not_recorded')) . '</p>'
                    . '<span class="pc-meter pc-meter--nr" aria-hidden="true"><span data-w="100"></span></span>';
            } else {
                $html .= '<p class="pc-big">' . $h(bakery_t('planning_console.today_closed_big', ['closed' => bakery_planning_num((int)$r['closed']), 'total' => bakery_planning_num((int)$r['stops'])])) . '</p>'
                    . '<span class="pc-meter" aria-hidden="true"><span data-w="' . (int)$r['meter'] . '"></span></span>';
            }
            $photo = $r['photo_day']
                ? bakery_planning_t('planning_console.today_photos_yes', ['count' => (int)$r['photo_stops']])
                : bakery_t('planning_console.today_photos_no');
            $html .= '<dl class="pc-kv">'
                . '<dt>' . $h(bakery_t('planning_console.today_kv_stops')) . '</dt><dd>' . $h(bakery_planning_num((int)$r['stops'])) . '</dd>'
                . '<dt>' . $h(bakery_t('planning_console.today_kv_closed')) . '</dt><dd>'
                . ($nr ? '<span class="pc-nr">' . $h(bakery_t('planning_console.not_recorded')) . '</span>' : $h(bakery_planning_num((int)$r['closed']))) . '</dd>'
                . '<dt>' . $h(bakery_t('planning_console.today_kv_open')) . '</dt><dd>' . $h(bakery_planning_num((int)$r['open'])) . '</dd>'
                . '<dt>' . $h(bakery_t('planning_console.today_kv_photos')) . '</dt><dd>' . $h($photo) . '</dd>'
                . '<dt>' . $h(bakery_t('planning_console.today_kv_confirmed')) . '</dt><dd>'
                . ($r['confirmed_value'] !== null ? $h(bakery_planning_money_short((float)$r['confirmed_value'])) : '<span class="pc-nr">' . $h(bakery_t('planning_console.not_recorded')) . '</span>')
                . '</dd></dl>';
            $did = $r['driver_id'] !== null ? (int)$r['driver_id'] : 0;
            $html .= bakery_planning_today_linklist([
                [bakery_planning_link('closeout', ['date' => $y, 'driver_id' => $did]), bakery_t('nav.item.route_closeout')],
                [bakery_planning_link('route_summary', ['date' => $y, 'driver_id' => $did]), bakery_t('nav.item.route_summary')],
            ]);
            $html .= '</article>';
        }
        $html .= '</div>';
    }
    if ((int)$c['carry_orders'] > 0) {
        $html .= '<p class="pc-note pc-today-apart">' . $h(bakery_t('planning_console.today_carry_apart', [
            'stops' => bakery_planning_n('stops', (int)$c['carry_orders']),
            'pieces' => bakery_planning_n('pieces', (int)$c['carry_pcs']),
        ])) . '</p>';
    }
    $html .= bakery_planning_today_linklist([
        [bakery_planning_link('closeout', ['date' => $y]), bakery_t('nav.item.route_closeout')],
    ]);
    return $html . '</section>';
}

/** One driver card for D. Dated stops and standing with no order stay apart. */
function bakery_planning_today_render_driver(array $m, array $r, array $d): string
{
    $h = 'bakery_planning_h';
    $D = (string)$r['date'];
    $dated = (int)$d['stops'] > 0 || (int)$d['standing_stops'] === 0;
    $classes = 'pc-card';
    if (!$dated) {
        $classes .= ' pc-card--forecast';
    } elseif ($r['basis'] === 'past') {
        $classes .= ' pc-card--past';
    }
    if ($d['state'] === 'warn' || $d['state'] === 'not_recorded') {
        $classes .= ' pc-card--warn';
    }
    $html = '<article class="' . $classes . '">' . bakery_planning_today_driver_head($d['driver_id'], (string)$d['name'], bakery_planning_today_own_max_flag($d));
    if ($dated) {
        $html .= '<p class="pc-big">' . bakery_planning_today_count('stops', (int)$d['stops'], false) . '</p>'
            . '<dl class="pc-kv"><dt>' . $h(bakery_t('planning_console.today_kv_pieces')) . '</dt><dd>' . bakery_planning_today_count('pieces', (int)$d['pcs'], false) . '</dd>';
        if ((int)$d['standing_stops'] > 0) {
            $label = $r['basis'] === 'forecast' ? 'planning_console.basis_forecast' : 'planning_console.today_kv_missing';
            $html .= '<dt>' . $h(bakery_t($label)) . '</dt><dd>' . bakery_planning_today_standing_pair((int)$d['standing_stops'], (int)$d['standing_pcs']) . '</dd>';
        }
    } else {
        $html .= '<p class="pc-big">' . bakery_planning_today_count('stops', (int)$d['standing_stops'], true) . '</p>'
            . '<dl class="pc-kv"><dt>' . $h(bakery_t('planning_console.today_kv_pieces')) . '</dt><dd>' . bakery_planning_today_count('pieces', (int)$d['standing_pcs'], true) . '</dd>';
    }
    if ($d['closed'] !== null && (int)$d['stops'] > 0) {
        if ((int)$d['closed'] > 0) {
            $closedText = $h(bakery_planning_num((int)$d['closed']));
        } elseif ($d['state'] === 'not_recorded') {
            $closedText = '<span class="pc-nr">' . $h(bakery_t('planning_console.not_recorded')) . '</span>';
        } else {
            $closedText = '<span class="pc-nr">' . $h(bakery_t('planning_console.today_closed_none_yet')) . '</span>';
        }
        $html .= '<dt>' . $h(bakery_t(!empty($r['is_today']) ? 'planning_console.today_kv_closed_so_far' : 'planning_console.today_kv_closed')) . '</dt><dd>' . $closedText . '</dd>';
    }
    if ($d['finish'] !== null) {
        $html .= '<dt>' . $h(bakery_t('planning_console.today_kv_finish')) . '</dt><dd' . (!empty($d['over_time']) ? ' class="pc-late"' : '') . '>'
            . $h(bakery_t(!empty($d['over_time']) ? 'planning_console.finish_late' : 'planning_console.finish', ['time' => (string)$d['finish']])) . '</dd>';
    }
    $html .= '</dl>';
    if ($d['driver_id'] !== null && $dated) {
        $html .= bakery_planning_today_linklist([
            [bakery_planning_link('route_summary', ['date' => $D, 'driver_id' => (int)$d['driver_id']]), bakery_t('nav.item.route_summary')],
        ]);
    }
    return $html . '</article>';
}

function bakery_planning_today_render_road(array $m, array $r): string
{
    $h = 'bakery_planning_h';
    $D = (string)$r['date'];
    $title = bakery_t(!empty($r['is_today']) ? 'planning_console.today_road_title' : 'planning_console.today_road_title_other');
    $sub = $h(bakery_planning_date_label($D)) . ' ' . bakery_planning_today_chip((string)$r['basis']);
    if (!empty($r['holiday'])) {
        $sub .= ' <span class="pc-flag pc-flag--info">' . $h(bakery_t('planning_console.holiday_delivery')) . '</span>';
    }
    if ((int)$r['stops'] > 0) {
        $sub .= ' · ' . bakery_planning_today_count('stops', (int)$r['stops'], false) . ', ' . bakery_planning_today_count('pieces', (int)$r['pcs'], false);
    }
    if ((int)$r['standing_stops'] > 0) {
        $sub .= ' · ' . ($r['basis'] === 'forecast' && (int)$r['stops'] === 0
            ? bakery_planning_today_standing_pair((int)$r['standing_stops'], (int)$r['standing_pcs'])
            : $h(bakery_t($r['basis'] === 'forecast' ? 'planning_console.basis_forecast' : 'planning_console.today_kv_missing')) . ' '
                . bakery_planning_today_standing_pair((int)$r['standing_stops'], (int)$r['standing_pcs']));
    }
    $html = '<section class="pc-section pc-today-sec" aria-labelledby="pc-today-road">' . bakery_planning_today_head('pc-today-road', $title, $sub);
    if ($r['drivers'] === []) {
        $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.today_road_none', ['date' => bakery_planning_date_label($D)])) . '</p>';
    } else {
        $html .= '<div class="pc-cards">';
        foreach ($r['drivers'] as $d) {
            $html .= bakery_planning_today_render_driver($m, $r, $d);
        }
        $html .= '</div>';
    }
    // Orders with no driver on D.
    $assign = bakery_planning_link('driver_assignment', ['date' => $D]);
    if ((int)$r['unrouted'] > 0) {
        $html .= '<div class="pc-today-alert"><p><span class="pc-flag pc-flag--bad">'
            . $h(bakery_planning_t('planning_console.today_unrouted', ['count' => (int)$r['unrouted'], 'pieces' => bakery_planning_n('pieces', (int)$r['unrouted_pcs'])]))
            . '</span> ' . bakery_planning_today_link($assign, bakery_t('nav.item.driver_assignment')) . '</p>'
            . bakery_planning_today_who($m, $D, [[bakery_t('planning_console.state_unrouted'), $r['unrouted_who']]]) . '</div>';
    } elseif ($r['basis'] !== 'forecast') {
        $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.today_unrouted_none')) . ' '
            . bakery_planning_today_link($assign, bakery_t('nav.item.driver_assignment')) . '</p>';
    }
    if ((int)$r['removed_open'] > 0) {
        $html .= '<p class="pc-today-alert"><span class="pc-flag pc-flag--warn">'
            . $h(bakery_planning_t('planning_console.today_removed_open', ['count' => (int)$r['removed_open'], 'pieces' => bakery_planning_n('pieces', (int)$r['removed_pcs'])])) . '</span> '
            . bakery_planning_today_link(bakery_planning_link('daily_orders', ['date' => $D]), bakery_t('nav.item.daily_orders')) . '</p>';
    }
    if ((int)$r['no_route'] > 0) {
        // Standing pieces on a forecast day: they carry the forecast mark like every forecast number.
        $text = $h(bakery_planning_t('planning_console.today_no_route', ['count' => (int)$r['no_route'], 'pieces' => '%PCS%']));
        $html .= '<p class="pc-muted">' . str_replace('%PCS%', bakery_planning_today_count('pieces', (int)$r['no_route_pcs'], true), $text) . '</p>';
    }
    if ($r['basis'] === 'forecast') {
        // Nothing is on the books yet: routes are planned on the standing book.
        $html .= bakery_planning_today_linklist([
            [bakery_planning_link('standing_routes'), bakery_t('nav.item.standing_routes')],
        ]);
    }
    if ((int)$r['missing'] > 0) {
        $html .= '<div class="pc-today-alert"><p><span class="pc-flag pc-flag--warn">'
            . $h(bakery_planning_t('planning_console.today_missing', ['count' => (int)$r['missing']])) . '</span> '
            . bakery_planning_today_link(bakery_planning_link('daily_orders', ['date' => $D]), bakery_t('nav.item.daily_orders')) . '</p>'
            . bakery_planning_today_who($m, $D, [[bakery_t('planning_console.today_kv_missing'), $r['missing_who']]]) . '</div>';
    }
    if ((int)$r['carry_orders'] > 0) {
        $html .= '<p class="pc-note pc-today-apart">' . $h(bakery_t('planning_console.today_carry_apart', [
            'stops' => bakery_planning_n('stops', (int)$r['carry_orders']),
            'pieces' => bakery_planning_n('pieces', (int)$r['carry_pcs']),
        ])) . '</p>';
    }
    if (!empty($r['carry_button'])) {
        $html .= bakery_planning_render_carry_button($D);
    }
    return $html . '</section>';
}

function bakery_planning_today_render_ready(array $m, array $t): string
{
    $h = 'bakery_planning_h';
    $d = (string)$t['date'];
    $D = (string)$m['req']['date'];
    $isToday = $D === (string)$m['today'];
    $title = bakery_t($isToday ? 'planning_console.today_ready_title' : 'planning_console.today_ready_title_other');
    $sub = $h(bakery_planning_date_label($d)) . ' ' . bakery_planning_today_chip((string)$t['basis']);
    if (!empty($t['holiday'])) {
        $sub .= ' <span class="pc-flag pc-flag--info">' . $h(bakery_t('planning_console.holiday_delivery')) . '</span>';
    }
    $html = '<section class="pc-section pc-today-sec" aria-labelledby="pc-today-ready">' . bakery_planning_today_head('pc-today-ready', $title, $sub);
    $answer = (string)$t['answer'];
    if ($answer === 'check') {
        $answerText = $h(bakery_planning_t('planning_console.today_ready_check', ['count' => (int)$t['checks']]));
    } elseif ($answer === 'not_generated') {
        $answerText = $h(bakery_t('planning_console.flag_not_generated'));
    } elseif ($answer === 'forecast' && $t['built_on'] !== null) {
        $answerText = $h(bakery_t('planning_console.today_ready_built_on', ['date' => bakery_planning_date_label((string)$t['built_on'])]));
    } elseif ($answer === 'forecast') {
        $answerText = $h(bakery_t('planning_console.basis_forecast'));
    } elseif ($answer === 'past') {
        $answerText = (int)$t['stops'] > 0 && (int)$t['closed'] > 0
            ? $h(bakery_t('planning_console.today_closed_summary', ['closed' => bakery_planning_num((int)$t['closed']), 'stops' => bakery_planning_n('stops', (int)$t['stops'])]))
            : '<span class="pc-nr">' . $h(bakery_t('planning_console.not_recorded')) . '</span>';
    } else {
        $answerText = $h(bakery_t('planning_console.today_ready_ok'));
    }
    $warn = in_array($answer, ['check', 'not_generated'], true);
    $classes = 'pc-card' . ($t['basis'] === 'forecast' ? ' pc-card--forecast' : ($t['basis'] === 'past' ? ' pc-card--past' : '')) . ($warn ? ' pc-card--warn' : '');
    $html .= '<div class="pc-cards"><article class="' . $classes . '">'
        . '<h3>' . $answerText . '</h3>';
    // Order changes close the day before delivery, with exceptions (owner, 2026-12-03).
    if ($t['basis'] !== 'past') {
        $cut = bakery_planning_add_days($d, -1);
        $todayR = (string)$m['today'];
        if ($d <= $todayR) {
            $cutText = bakery_t('planning_console.today_ready_cutoff_past');
        } elseif ($cut === $todayR) {
            $cutText = bakery_t('planning_console.today_ready_cutoff_today');
        } else {
            $cutText = bakery_t('planning_console.today_ready_cutoff', ['day' => bakery_planning_date_label($cut)]);
        }
        $html .= '<p class="pc-muted pc-today-cutoff">' . $h($cutText) . '</p>';
    }
    if ($t['basis'] === 'forecast') {
        $html .= '<p class="pc-big">' . bakery_planning_today_count('pieces', (int)$t['forecast_pcs'], true) . '</p>'
            . '<p class="pc-muted">' . $h(bakery_planning_t('planning_console.today_ready_forecast_note', ['count' => (int)$t['expected']])) . '</p>';
        if ($t['band'] !== null) {
            $html .= '<p><span class="pc-band" title="' . $h(bakery_t('planning_console.band_extras_note')) . '">'
                . $h(bakery_planning_t('planning_console.band_extras', ['count' => bakery_planning_num((int)$t['band']['pcs'])])) . '</span></p>';
        }
        if ((int)$t['orders'] > 0) {
            $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.today_ready_hand_orders', [
                'orders' => bakery_planning_n('orders', (int)$t['orders']),
                'pieces' => bakery_planning_n('pieces', (int)$t['pcs']),
            ])) . '</p>';
        }
    } else {
        $html .= '<p class="pc-big">' . $h(bakery_planning_n('orders', (int)$t['orders'])) . ' · ' . $h(bakery_planning_n('pieces', (int)$t['pcs'])) . '</p>';
        $unpricedNote = (int)$t['unpriced_lines'] > 0 ? bakery_planning_t('planning_console.flag_unpriced', ['count' => (int)$t['unpriced_lines']]) : '';
        if ($t['ordered_value'] === null) {
            $money = '<span class="pc-nr">' . $h(bakery_t('planning_console.today_no_price')) . '</span>'
                . ($unpricedNote !== '' ? ' <span class="pc-muted">(' . $h($unpricedNote) . ')</span>' : '');
        } elseif (!empty($t['ordered_partial'])) {
            $money = '<span class="pc-floor" title="' . $h($unpricedNote) . '">' . $h(bakery_planning_money_short((float)$t['ordered_value'])) . '+<span class="pc-vh"> (' . $h($unpricedNote) . ')</span></span>';
        } else {
            $money = $h(bakery_planning_money_short((float)$t['ordered_value']));
        }
        $html .= '<dl class="pc-kv"><dt>' . $h(bakery_t('planning_console.today_kv_ordered')) . '</dt><dd>' . $money . '</dd>';
        if ($t['basis'] === 'committed') {
            $rows = [
                ['planning_console.today_kv_missing', (int)$t['missing'], ''],
                ['planning_console.today_kv_unrouted', (int)$t['unrouted'], (int)$t['unrouted'] > 0 ? bakery_planning_n('pieces', (int)$t['unrouted_pcs']) : ''],
                ['planning_console.today_kv_routed_empty', (int)$t['routed_empty'], ''],
                ['planning_console.basis_shell', (int)($t['shell'] ?? 0), (int)($t['shell'] ?? 0) > 0 ? '≈' . bakery_planning_n('pieces', (int)$t['shell_pcs']) : ''],
                ['planning_console.today_kv_changed', (int)$t['changed'], ''],
                ['planning_console.state_one_off', (int)$t['one_off'], ''],
            ];
            foreach ($rows as $row) {
                $html .= '<dt>' . $h(bakery_t($row[0])) . '</dt><dd>' . $h(bakery_planning_num($row[1]))
                    . ($row[2] !== '' ? ' <span class="pc-muted">(' . $h($row[2]) . ')</span>' : '') . '</dd>';
            }
        }
        $html .= '</dl>';
    }
    $html .= bakery_planning_today_linklist([
        [bakery_planning_link('daily_orders', ['date' => $d]), bakery_t('nav.item.daily_orders')],
        [bakery_planning_link('driver_assignment', ['date' => $d]), bakery_t('nav.item.driver_assignment')],
    ]);
    $html .= '</article>';
    // Drivers with stops on D+1, dated and standing apart.
    $html .= '<article class="pc-card' . ($t['basis'] === 'forecast' ? ' pc-card--forecast' : '') . '"><h3>' . $h(bakery_t('planning_console.today_kv_drivers')) . '</h3>';
    if ($t['drivers'] === []) {
        $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.today_drivers_none')) . '</p>';
    } else {
        $html .= '<ul class="pc-today-drivers">';
        foreach ($t['drivers'] as $dr) {
            $chip = $dr['driver_id'] === null ? bakery_planning_driver_chip(null, null) : bakery_planning_driver_chip((int)$dr['driver_id'], (string)$dr['name']);
            $parts = [];
            if ((int)$dr['stops'] > 0) {
                $parts[] = bakery_planning_today_count('stops', (int)$dr['stops'], false);
            }
            if ((int)$dr['standing_stops'] > 0) {
                $parts[] = ($parts !== [] ? '+' : '') . bakery_planning_today_count('stops', (int)$dr['standing_stops'], true);
            }
            $html .= '<li>' . $chip . ' <span>' . implode(' ', $parts) . '</span>' . bakery_planning_today_own_max_flag($dr) . '</li>';
        }
        $html .= '</ul>';
    }
    $html .= '</article></div>';
    if ($t['basis'] === 'committed') {
        $html .= bakery_planning_today_who($m, $d, [
            [bakery_t('planning_console.today_kv_missing'), $t['who']['missing']],
            [bakery_t('planning_console.today_kv_unrouted'), $t['who']['unrouted']],
            [bakery_t('planning_console.today_kv_routed_empty'), $t['who']['route_empty']],
            [bakery_t('planning_console.today_kv_changed'), $t['who']['changed']],
        ]);
    }
    return $html . '</section>';
}

function bakery_planning_today_render_bake(array $m, array $b): string
{
    $h = 'bakery_planning_h';
    $D = (string)$b['date'];
    $isToday = $D === (string)$m['today'];
    $title = bakery_t($isToday ? 'planning_console.today_bake_title' : 'planning_console.today_bake_title_other');
    $html = '<section class="pc-section pc-today-sec" aria-labelledby="pc-today-bake">'
        . bakery_planning_today_head('pc-today-bake', $title, $h(bakery_planning_date_label($D)));
    $first = (string)($b['cover_dates'][0] ?? bakery_planning_add_days($D, 1));
    if ($b['runs'] === []) {
        $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.today_bake_none', ['date' => bakery_planning_date_label($D)])) . '</p>';
    } else {
        $html .= '<div class="pc-cards pc-today-bake">';
        foreach ($b['runs'] as $run) {
            $forecastOnly = (int)$run['dated_pcs'] === 0 && ((int)$run['forecast_pcs'] > 0 || (int)$run['shell_pcs'] > 0);
            $classes = 'pc-card' . ($forecastOnly ? ' pc-card--forecast' : '') . (!empty($run['holiday_bake']) ? ' pc-card--holiday' : '');
            $family = $run['family'] === BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR ? 'planning_console.family_sour_flour' : 'planning_console.family_daily';
            $html .= '<article class="' . $classes . '"><h3 class="pc-today-card__head">' . $h(bakery_t($family))
                . (!empty($run['holiday_bake']) ? ' <span class="pc-flag pc-flag--info">' . $h(bakery_t('planning_console.holiday_bake')) . '</span>' : '') . '</h3>';
            // Pieces by basis: on the books, standing forecast, empty orders. Never summed.
            $multi = count($run['covers']) > 1;
            if ($multi) {
                $html .= '<p class="pc-muted">' . $h(bakery_planning_cycle_label()) . '</p>';
            }
            $parts = [];
            if ((int)$run['dated_pcs'] > 0) {
                $parts[] = [(int)$run['dated_pcs'], $run['basis'] === 'past' ? 'past' : 'committed', false];
            }
            if ((int)$run['forecast_pcs'] > 0) {
                $parts[] = [(int)$run['forecast_pcs'], 'forecast', true];
            }
            if ((int)$run['shell_pcs'] > 0) {
                $parts[] = [(int)$run['shell_pcs'], 'shell', false];
            }
            if ($parts === []) {
                $html .= '<p class="pc-big">' . $h(bakery_planning_n('pieces', 0)) . '</p>';
            }
            foreach ($parts as $i => $p) {
                $text = bakery_planning_today_count('pieces', $p[0], $p[2]);
                $html .= '<p class="' . ($i === 0 ? 'pc-big' : 'pc-today-part') . '">' . ($i > 0 ? '+' : '') . $text . ' ' . bakery_planning_today_chip($p[1]) . '</p>';
            }
            $covers = implode(', ', array_map('bakery_planning_date_label', $run['covers']));
            $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.today_bake_covers', ['dates' => $covers])) . '</p>';
            if ($multi) {
                $html .= '<ul class="pc-kitchen-days">';
                foreach ($run['covers'] as $d) {
                    $d = (string)$d;
                    $day = $run['days'][$d] ?? ['dated' => 0, 'forecast' => 0, 'shell' => 0];
                    // A night with only empty-order pieces shows the chip alone, not "0 pieces" first.
                    $night = bakery_planning_kitchen_pair((int)$day['dated'], (int)$day['forecast'], true, (int)$day['shell'] > 0);
                    if ((int)$day['shell'] > 0) {
                        $night .= ($night !== '' ? ' ' : '') . bakery_planning_today_chip('shell') . ' ' . $h(bakery_planning_n('pieces', (int)$day['shell']));
                    }
                    $html .= '<li class="pc-kitchen-day"><div class="pc-kitchen-day__line"><span class="pc-kitchen-day__name">'
                        . $h(bakery_planning_date_label($d)) . '</span> <span class="pc-kitchen-day__n">' . $night . '</span></div></li>';
                }
                $html .= '</ul>';
            }
            if ((int)$run['unrouted_pcs'] > 0) {
                $html .= '<p><span class="pc-flag pc-flag--warn">' . $h(bakery_t('planning_console.today_bake_unrouted', ['pieces' => bakery_planning_n('pieces', (int)$run['unrouted_pcs'])])) . '</span></p>';
            }
            if ($run['lines'] !== []) {
                $hasF = (int)$run['forecast_pcs'] > 0;
                $hasS = (int)$run['shell_pcs'] > 0;
                $hasD = (int)$run['dated_pcs'] > 0 || (!$hasF && !$hasS);
                $html .= '<div class="pc-table-wrap pc-today-lines"><table class="pc-table"><thead><tr><th scope="col">' . $h(bakery_t('planning_console.today_col_line')) . '</th>'
                    . ($hasD ? '<th scope="col">' . $h(bakery_t($run['basis'] === 'past' ? 'planning_console.basis_past' : 'planning_console.basis_committed')) . '</th>' : '')
                    . ($hasF ? '<th scope="col">' . $h(bakery_t('planning_console.basis_forecast')) . '</th>' : '')
                    . ($hasS ? '<th scope="col">' . $h(bakery_t('planning_console.today_col_shell')) . '</th>' : '')
                    . '</tr></thead><tbody>';
                foreach ($run['lines'] as $l) {
                    $name = (string)$l['line'] !== '' ? (string)$l['line'] : bakery_t('planning_console.today_line_none');
                    $html .= '<tr><th scope="row">' . $h($name) . '</th>'
                        . ($hasD ? '<td>' . $h(bakery_planning_num((int)$l['dated'])) . '</td>' : '')
                        . ($hasF ? '<td><span class="pc-approx">≈</span>' . $h(bakery_planning_num((int)$l['forecast'])) . '</td>' : '')
                        . ($hasS ? '<td>' . $h(bakery_planning_num((int)$l['shell'])) . '</td>' : '')
                        . '</tr>';
                }
                $html .= '</tbody></table></div>';
            }
            $html .= '</article>';
        }
        $html .= '</div>';
    }
    if ((int)$b['carry_pcs'] > 0) {
        $html .= '<p class="pc-note pc-today-apart">' . $h(bakery_t('planning_console.today_bake_carry', ['pieces' => bakery_planning_n('pieces', (int)$b['carry_pcs'])])) . '</p>';
    }
    $html .= bakery_planning_today_linklist([
        [bakery_planning_self_link($m, ['lens' => 'kitchen', 'date' => $D]), bakery_t('planning_console.today_open_kitchen')],
        [bakery_planning_link('production', ['date' => $first]), bakery_t('nav.item.production')],
        [bakery_planning_link('pack_list', ['date' => $first]), bakery_t('nav.item.pack_list')],
        [bakery_planning_link('baker_mix', ['date' => $D]), bakery_t('nav.item.baker_mix')],
    ]);
    return $html . '</section>';
}

function bakery_planning_today_render_week(array $m, array $days): string
{
    $h = 'bakery_planning_h';
    $D = (string)$m['req']['date'];
    $flagKeys = [
        'unrouted' => 'planning_console.flag_unrouted',
        'not_generated' => 'planning_console.flag_not_generated',
        'holiday' => 'planning_console.holiday_delivery',
        'under_recorded' => 'planning_console.flag_under_recorded',
    ];
    $html = '<section class="pc-section pc-today-sec" aria-labelledby="pc-today-week">'
        . bakery_planning_today_head('pc-today-week', bakery_t('planning_console.span_next'), bakery_planning_today_link(bakery_planning_self_link($m, ['lens' => 'week', 'date' => $D]), bakery_t('planning_console.open_week')))
        . '<ol class="pc-today-days">';
    foreach ($days as $d) {
        $classes = 'pc-card pc-today-day';
        if ($d['basis'] === 'forecast') {
            $classes .= ' pc-card--forecast';
        } elseif ($d['basis'] === 'past') {
            $classes .= !empty($d['hatched']) ? ' pc-card--hatched' : ' pc-card--past';
        }
        if (!empty($d['holiday'])) {
            $classes .= ' pc-card--holiday';
        }
        $approx = $d['basis'] === 'forecast';
        $html .= '<li><a class="' . $classes . '" href="' . $h(bakery_planning_self_link($m, ['lens' => 'week', 'date' => (string)$d['date']])) . '"'
            . (!empty($d['is_today']) ? ' aria-current="date"' : '') . '>'
            . '<span class="pc-today-day__name">' . $h(bakery_planning_day_name((int)$d['dow'], true)) . ' <b>' . (int)substr((string)$d['date'], 8, 2) . '</b></span>';
        if (!empty($d['not_recorded'])) {
            $html .= '<span class="pc-today-day__pcs pc-nr">' . $h(bakery_t('planning_console.not_recorded')) . '</span>';
        } else {
            $html .= '<span class="pc-today-day__pcs">' . bakery_planning_today_count('pieces', (int)$d['pcs'], $approx) . '</span>'
                . '<span class="pc-muted">' . bakery_planning_today_count('stops', (int)$d['stops'], $approx) . '</span>';
            if ((int)($d['book_pcs'] ?? 0) > 0) {
                $html .= '<span class="pc-muted">' . $h(bakery_t('planning_console.plan_books_extra', ['pieces' => bakery_planning_n('pieces', (int)$d['book_pcs'])])) . '</span>';
            }
        }
        $html .= '<span>' . bakery_planning_today_chip((string)$d['basis']) . '</span>';
        if ($d['flags'] !== []) {
            $html .= '<span class="pc-today-day__flags">';
            foreach ($d['flags'] as $f) {
                $text = $f['kind'] === 'unrouted'
                    ? bakery_planning_t($flagKeys['unrouted'], ['count' => (int)$f['count']])
                    : bakery_t($flagKeys[$f['kind']] ?? 'planning_console.holiday_delivery');
                $html .= '<span class="pc-flag pc-flag--' . $h($f['tone']) . '">' . $h($text) . '</span>';
            }
            if ((int)$d['more_flags'] > 0) {
                $html .= '<span class="pc-flag pc-flag--more">+' . (int)$d['more_flags'] . '</span>';
            }
            $html .= '</span>';
        }
        $html .= '</a></li>';
    }
    return $html . '</ol></section>';
}

function bakery_planning_today_render_links(array $m): string
{
    $D = (string)$m['req']['date'];
    return '<section class="pc-section pc-today-sec" aria-labelledby="pc-today-links">'
        . bakery_planning_today_head('pc-today-links', bakery_t('planning_console.today_links_title'), '')
        . bakery_planning_today_linklist([
            [bakery_planning_link('daily_run', ['date' => $D]), bakery_t('nav.item.daily_run')],
            [bakery_planning_link('daily_brief'), bakery_t('nav.item.daily_brief')],
            [bakery_planning_link('manager', ['view' => 'routes', 'date' => $D]), bakery_t('planning_console.today_link_manager_routes')],
            [bakery_planning_link('manager', ['view' => 'missed', 'date' => $D]), bakery_t('planning_console.today_link_manager_missed')],
            [bakery_planning_link('daily_orders', ['date' => $D]), bakery_t('nav.item.daily_orders')],
            [bakery_planning_link('driver_assignment', ['date' => $D]), bakery_t('nav.item.driver_assignment')],
        ], 'pc-btn')
        . '</section>';
}

/** The today lens body. Everything from $m; no query. */
function bakery_planning_render_lens_today(array $m, array $ctx = []): string
{
    $t = bakery_planning_today_model($m);
    $html = '<div class="pc-today">';
    if ($t['built_through'] !== null) {
        $html .= '<p class="pc-today-built pc-muted">' . bakery_planning_h(bakery_t('planning_console.built_through', ['date' => bakery_planning_date_label((string)$t['built_through'])])) . '</p>';
    }
    $html .= bakery_planning_today_render_closed($m, $t['closed']);
    $html .= bakery_planning_today_render_road($m, $t['road']);
    $html .= bakery_planning_today_render_ready($m, $t['ready']);
    $html .= bakery_planning_today_render_bake($m, $t['bake']);
    $html .= bakery_planning_today_render_week($m, $t['week']);
    $html .= bakery_planning_today_render_links($m);
    return $html . '</div>';
}

