<?php
/**
 * Planning Console, part 4 of 16: 4.3 Pure derivations.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.3 Pure derivations
 * --------------------------------------------------------------------- */

function bakery_planning_index_standing(array $lines, array $routes): array
{
    $idx = [
        'qty' => [],
        'pcs' => [],
        'route' => [],
        'route_rows' => [],
        'dups' => [],
        'route_order_null' => 0,
        'route_order_null_rows' => [],
        'customers_by_dow' => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0],
        'active' => [],
    ];
    foreach ($lines as $line) {
        $cid = (int)$line['customer_id'];
        $dow = bakery_planning_norm_dow($line['dow'] ?? $line['day_of_week'] ?? 0);
        $pid = (int)$line['product_id'];
        $q = (int)$line['quantity'];
        if ($q <= 0 || $dow < 1 || $dow > 7) {
            continue;
        }
        $idx['qty'][$cid][$dow][$pid] = ($idx['qty'][$cid][$dow][$pid] ?? 0) + $q;
        $idx['pcs'][$cid][$dow] = ($idx['pcs'][$cid][$dow] ?? 0) + $q;
        if (array_key_exists('is_active', $line)) {
            $idx['active'][$cid] = (int)$line['is_active'] === 1;
        }
    }
    usort($routes, static function ($a, $b) {
        return (int)$a['id'] <=> (int)$b['id'];
    });
    foreach ($routes as $route) {
        $cid = (int)$route['customer_id'];
        $dow = bakery_planning_norm_dow($route['dow'] ?? $route['day_of_week'] ?? 0);
        if (array_key_exists('is_active', $route)) {
            $idx['active'][$cid] = (int)$route['is_active'] === 1;
        }
        $active = $idx['active'][$cid] ?? true;
        if (!isset($idx['route'][$cid][$dow])) {
            $idx['route'][$cid][$dow] = (int)$route['driver_id'];
        }
        $idx['route_rows'][$cid][$dow][] = (int)$route['driver_id'];
        if ($active && ($route['route_order'] ?? null) === null) {
            $idx['route_order_null']++;
            $idx['route_order_null_rows'][] = [
                'cid' => $cid,
                'dow' => $dow,
                'driver_id' => (int)$route['driver_id'],
            ];
        }
    }
    foreach ($idx['route_rows'] as $cid => $byDow) {
        foreach ($byDow as $dow => $drivers) {
            if (count($drivers) > 1) {
                $idx['dups'][] = ['cid' => (int)$cid, 'dow' => (int)$dow, 'drivers' => $drivers];
            }
        }
    }
    foreach ($idx['pcs'] as $cid => $byDow) {
        if (!($idx['active'][$cid] ?? true)) {
            continue;
        }
        foreach ($byDow as $dow => $pcs) {
            if ($pcs > 0) {
                $idx['customers_by_dow'][$dow]++;
            }
        }
    }
    return $idx;
}

/** @return array<int,array<string,array>> [cid][Y-m-d] => row (UNIQUE(customer_id, order_date) holds). */
function bakery_planning_index_orders(array $orders): array
{
    $out = [];
    foreach ($orders as $row) {
        $out[(int)$row['customer_id']][(string)$row['order_date']] = $row;
    }
    return $out;
}

/** @return array<int,array<string,array{skip:bool,range:bool,week:bool}>> */
function bakery_planning_absence_map(array $rows, array $dates): array
{
    $dates = array_values(array_unique($dates));
    sort($dates);
    $out = [];
    foreach ($rows as $row) {
        $kind = (string)$row['kind'];
        if (!in_array($kind, ['skip', 'range', 'week'], true)) {
            continue;
        }
        $cid = (int)$row['customer_id'];
        $from = (string)$row['d_from'];
        $to = (string)$row['d_to'];
        foreach ($dates as $d) {
            if ($d < $from) {
                continue;
            }
            if ($d > $to) {
                break;
            }
            if (!isset($out[$cid][$d])) {
                $out[$cid][$d] = ['skip' => false, 'range' => false, 'week' => false];
            }
            $out[$cid][$d][$kind] = true;
        }
    }
    return $out;
}

function bakery_planning_is_absent(array $absence, int $cid, string $date): bool
{
    $a = $absence[$cid][$date] ?? null;
    return $a !== null && (!empty($a['skip']) || !empty($a['range']) || !empty($a['week']));
}

function bakery_planning_order_closed(array $order): bool
{
    return ($order['delivery_status'] ?? null) === 'delivered'
        || (($order['delivery_confirmed_at'] ?? null) !== null && $order['delivery_confirmed_at'] !== '');
}

function bakery_planning_order_confirmed(array $order): bool
{
    return ($order['delivery_confirmed_at'] ?? null) !== null && $order['delivery_confirmed_at'] !== '';
}

function bakery_planning_is_carry(array $order): bool
{
    return ($order['carry_id'] ?? null) !== null;
}

function bakery_planning_series(array $orders, array $dates, array $standingIdx, array $absence, string $today, string $horizonEnd): array
{
    $th = bakery_planning_thresholds();
    $series = [];
    foreach ($dates as $d) {
        $isPast = $d < $today;
        $series[$d] = [
            'orders_nc' => 0,
            'orders_nc_pcs' => 0,
            'pcs' => 0,
            'pcs_carry' => 0,
            'orders_carry' => 0,
            'ordered_value' => null,
            'confirmed_value' => $isPast ? 0.0 : null,
            'stops_nc' => 0,
            'closed_nc' => $isPast ? 0 : null,
            'unrouted' => 0,
            'unrouted_pcs' => 0,
            'planned' => 0,
            'planned_pcs' => 0,
            'removed_open' => 0,
            'routed_empty' => 0,
            'blocked_with_pcs' => 0,
            'unpriced_lines' => 0,
            'missing' => 0,
            'expected_customers' => 0,
            'expected_with_order' => 0,
            'standing_pcs_forecast' => 0,
            'under_recorded' => false,
            'not_generated' => false,
            'holiday' => bakery_planning_is_holiday($d),
        ];
    }
    $hasOrder = [];
    $hasNcOrder = [];
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if (!isset($series[$d])) {
            continue;
        }
        $hasOrder[(int)$o['customer_id']][$d] = true;
        $agg = &$series[$d];
        if (bakery_planning_is_carry($o)) {
            $agg['orders_carry']++;
            $agg['pcs_carry'] += (int)$o['pcs'];
            unset($agg);
            continue;
        }
        $pcs = (int)$o['pcs'];
        $hasNcOrder[(int)$o['customer_id']][$d] = true;
        $agg['orders_nc']++;
        if ($pcs > 0) {
            $agg['orders_nc_pcs']++;
        }
        $agg['pcs'] += $pcs;
        if ((int)$o['n_lines'] > 0) {
            $agg['ordered_value'] = round(($agg['ordered_value'] ?? 0.0) + (float)$o['ordered_value'], 2);
        }
        if ($agg['confirmed_value'] !== null) {
            $money = bakery_planning_money($o, true);
            if ($money['confirmed'] !== null) {
                $agg['confirmed_value'] = round($agg['confirmed_value'] + $money['confirmed'], 2);
            }
        }
        $routed = ($o['assignment_id'] ?? null) !== null;
        if ($routed) {
            $agg['stops_nc']++;
            if ($agg['closed_nc'] !== null && bakery_planning_order_closed($o)) {
                $agg['closed_nc']++;
            }
            if ($pcs <= 0) {
                $agg['routed_empty']++;
            }
        } elseif ($pcs > 0) {
            if (($o['removal_id'] ?? null) !== null) {
                $agg['removed_open']++;
            } elseif ($d >= $today && isset($standingIdx['route'][(int)$o['customer_id']][bakery_planning_dow($d)])) {
                // Routes to the standing driver when generation reaches it, unless the date is
                // already generated (checked after the loop).
                $agg['planned']++;
                $agg['planned_pcs'] += $pcs;
            } else {
                $agg['unrouted']++;
                $agg['unrouted_pcs'] += $pcs;
            }
        }
        if ((int)($o['standing_fill_blocked'] ?? 0) === 1 && $pcs > 0) {
            $agg['blocked_with_pcs']++;
        }
        $agg['unpriced_lines'] += (int)$o['unpriced_lines'];
        unset($agg);
    }
    $active = $standingIdx['active'] ?? [];
    foreach ($series as $d => &$agg) {
        $dow = bakery_planning_dow($d);
        foreach (($standingIdx['pcs'] ?? []) as $cid => $byDow) {
            $pcs = (int)($byDow[$dow] ?? 0);
            if ($pcs <= 0 || !($active[$cid] ?? true)) {
                continue;
            }
            if (bakery_planning_is_absent($absence, (int)$cid, $d)) {
                continue;
            }
            $agg['expected_customers']++;
            $agg['standing_pcs_forecast'] += $pcs;
            if (!empty($hasNcOrder[$cid][$d])) {
                $agg['expected_with_order']++;
            }
            if ($d >= $today && $d <= $horizonEnd && empty($hasOrder[$cid][$d])) {
                $agg['missing']++;
            }
        }
        if ($d < $today) {
            $agg['under_recorded'] = bakery_planning_is_under_recorded(
                (int)$agg['orders_nc_pcs'],
                (int)($standingIdx['customers_by_dow'][$dow] ?? 0),
                (float)$th['under_recorded_ratio']
            );
        }
        $agg['not_generated'] = $d >= $today && $d <= $horizonEnd
            && bakery_planning_is_not_generated((int)$agg['expected_customers'], (int)$agg['expected_with_order'], (float)$th['not_generated_ratio']);
        if ($agg['planned'] > 0 && $d <= $horizonEnd && !$agg['not_generated']) {
            // A generated date: an order with no driver is unrouted after all.
            $agg['unrouted'] += $agg['planned'];
            $agg['unrouted_pcs'] += $agg['planned_pcs'];
            $agg['planned'] = 0;
            $agg['planned_pcs'] = 0;
        }
        if ($agg['orders_nc'] === 0) {
            $agg['ordered_value'] = null;
        }
    }
    unset($agg);
    return $series;
}

/**
 * Median of up to typical_dates most recent clean past dates per weekday.
 *
 * @return array<int,array{pcs:?float,stops:?float,ordered_value:?float,n_used:int,thin:bool,dates:list<string>}>
 */
function bakery_planning_typical(array $series, array $customersByDow, string $D, array $th, ?string $today = null): array
{
    $from = bakery_planning_add_days($D, -(int)$th['history_days']);
    $limit = $D;
    if ($today !== null && $today < $limit) {
        $limit = $today;
    }
    $byDow = [];
    $dates = array_keys($series);
    rsort($dates);
    foreach ($dates as $d) {
        if ($d >= $limit || $d < $from) {
            continue;
        }
        $agg = $series[$d];
        if ((int)$agg['orders_nc'] === 0) {
            continue;
        }
        $dow = bakery_planning_dow($d);
        $under = array_key_exists('under_recorded', $agg) && $agg['under_recorded'] !== null
            ? (bool)$agg['under_recorded']
            : bakery_planning_is_under_recorded((int)$agg['orders_nc_pcs'], (int)($customersByDow[$dow] ?? 0), (float)$th['under_recorded_ratio']);
        if ($under) {
            continue;
        }
        if (count($byDow[$dow] ?? []) >= (int)$th['typical_dates']) {
            continue;
        }
        $byDow[$dow][] = $d;
    }
    $out = [];
    for ($dow = 1; $dow <= 7; $dow++) {
        $used = $byDow[$dow] ?? [];
        $pcs = [];
        $stops = [];
        $values = [];
        foreach ($used as $d) {
            $pcs[] = (int)$series[$d]['pcs'];
            $stops[] = (int)$series[$d]['stops_nc'];
            $values[] = (float)($series[$d]['ordered_value'] ?? 0);
        }
        $n = count($used);
        $thin = $n < (int)$th['typical_min'];
        $out[$dow] = [
            'pcs' => $thin ? null : bakery_planning_median($pcs),
            'stops' => $thin ? null : bakery_planning_median($stops),
            'ordered_value' => $thin ? null : bakery_planning_median($values),
            'n_used' => $n,
            'thin' => $thin,
            'dates' => $used,
        ];
    }
    return $out;
}

/**
 * Usual driver mix from non-carry routed orders in [from, to].
 *
 * @return array<int,array<int,list<array{driver_id:int,name:string,visits:int}>>>
 */
function bakery_planning_usual_mix(array $orders, string $from, string $to, array $drivers = []): array
{
    $counts = [];
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if ($d < $from || $d > $to || bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null) {
            continue;
        }
        $cid = (int)$o['customer_id'];
        $dow = bakery_planning_dow($d);
        $did = (int)$o['driver_id'];
        $counts[$cid][$dow][$did] = ($counts[$cid][$dow][$did] ?? 0) + 1;
    }
    $out = [];
    foreach ($counts as $cid => $byDow) {
        foreach ($byDow as $dow => $byDriver) {
            arsort($byDriver);
            foreach ($byDriver as $did => $visits) {
                $out[$cid][$dow][] = [
                    'driver_id' => (int)$did,
                    'name' => (string)($drivers[$did]['name'] ?? ('#' . $did)),
                    'visits' => (int)$visits,
                ];
            }
        }
    }
    return $out;
}

/** Wraps the pure bakery_standing_route_decide without its carry-polluted history. */
function bakery_planning_usual_decide(?int $standingDriverId, array $mix, int $dow, string $zone, bool $hasStanding, array $drivers): array
{
    $juanId = null;
    $driversByName = [];
    foreach ($drivers as $id => $driver) {
        $name = strtolower(trim((string)($driver['name'] ?? '')));
        if ($name === 'juan' && $juanId === null) {
            $juanId = (int)$id;
        }
        if (empty($driver['archived']) && $name !== '' && !isset($driversByName[$name])) {
            $driversByName[$name] = (int)$id;
        }
    }
    foreach ($mix as &$row) {
        if (($row['name'] ?? '') === '' && isset($drivers[(int)$row['driver_id']])) {
            $row['name'] = (string)$drivers[(int)$row['driver_id']]['name'];
        }
    }
    unset($row);
    $decide = bakery_standing_route_decide($standingDriverId, $mix, $dow, $zone, $hasStanding, $juanId, $driversByName);
    $decide['mix'] = $mix;
    $decide['standing_driver_id'] = $standingDriverId;
    $decide['total'] = array_sum(array_map(static function ($r) {
        return (int)$r['visits'];
    }, $mix));
    return $decide;
}

