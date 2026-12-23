<?php
/**
 * Planning Console, part 9 of 16: 4.7 Orchestrators.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.7 Orchestrators
 * --------------------------------------------------------------------- */

function bakery_planning_zone_label(array $customer): string
{
    $label = trim((string)($customer['zone_label'] ?? ''));
    return $label === '' ? '__none' : $label;
}

/** Read-only page model. Row filters (zone, driver) apply after rows are computed. */
function bakery_planning_build(PDO $db, array $req, ?string $today = null): array
{
    $today = bakery_planning_valid_ymd((string)$today) ?? date('Y-m-d');
    $th = bakery_planning_thresholds();
    $D = bakery_planning_valid_ymd((string)($req['date'] ?? '')) ?? $today;
    $lens = in_array((string)($req['lens'] ?? ''), bakery_planning_lenses(), true) ? (string)$req['lens'] : 'today';
    $span = ($req['span'] ?? 'next') === 'last' && $lens === 'week' ? 'last' : 'next';
    $view = ($req['view'] ?? 'matrix') === 'zones' ? 'zones' : 'matrix';
    $req['date'] = $D;
    $req['lens'] = $lens;
    $req['span'] = $span;
    $req['view'] = $view;
    $win = bakery_planning_window($D, $span, $today, $lens);
    $horizonEnd = $win['horizon_end'];

    // L1..L9, once each.
    $customersList = bakery_planning_load_customers($db, $win['strip_from'], $win['strip_to']);
    $catalog = bakery_zones_catalog($db);
    $drivers = bakery_planning_load_drivers($db);
    $routes = bakery_planning_load_standing_routes($db);
    $sLines = bakery_planning_load_standing_lines($db);
    $orders = bakery_planning_load_orders($db, $win['model_from'], $win['model_to']);
    $matrixDates = $win['matrix_dates'];
    $matrixFrom = $matrixDates[0];
    $matrixTo = $matrixDates[count($matrixDates) - 1];
    $lines = bakery_planning_load_lines($db, $win['lines_from'], $win['lines_to']);
    $seriesTo = $win['series_to'];
    $absFrom = min($win['strip_from'], $matrixFrom);
    $absRows = bakery_planning_load_absences($db, $absFrom, $seriesTo);
    $photoDays = bakery_planning_load_photo_days($db, $win['photo_from'], $win['photo_to']);

    // Index.
    $customers = [];
    foreach ($customersList as $c) {
        $customers[(int)$c['id']] = $c;
    }
    $standing = bakery_planning_index_standing($sLines, $routes);
    foreach ($customers as $cid => $c) {
        $standing['active'][$cid] = (int)$c['is_active'] === 1;
    }
    $ordersIdx = bakery_planning_index_orders($orders);
    $linesByOrder = [];
    foreach ($lines as $line) {
        $linesByOrder[(int)$line['daily_order_id']][] = $line;
    }
    $absence = bakery_planning_absence_map($absRows, bakery_planning_date_range($absFrom, $seriesTo));
    $seriesDates = bakery_planning_date_range($win['model_from'], $seriesTo);
    $series = bakery_planning_series($orders, $seriesDates, $standing, $absence, $today, $horizonEnd);
    $typical = bakery_planning_typical($series, $standing['customers_by_dow'], $D, $th, $today);

    $strip = [];
    foreach ($win['strip_dates'] as $d) {
        $dow = bakery_planning_dow($d);
        $agg = $series[$d];
        $typ = $typical[$dow];
        $compare = null;
        if ((int)$agg['orders_nc'] > 0) {
            $compare = (int)$agg['pcs'];
        } elseif ($d >= $today) {
            $compare = (int)$agg['standing_pcs_forecast'];
        }
        $delta = null;
        if (!$typ['thin'] && $typ['pcs'] !== null && $typ['pcs'] > 0 && $compare !== null && !$agg['under_recorded']) {
            $delta = (int)round(($compare / $typ['pcs'] - 1) * 100);
        }
        $strip[$d] = $agg + [
            'typical' => $typ,
            'delta_pct' => $delta,
            'dow' => $dow,
            'is_today' => $d === $today,
            'is_past' => $d < $today,
            'after_horizon' => $d > $horizonEnd,
        ];
    }

    // Zones and usual drivers.
    $zoneOf = [];
    foreach ($customers as $cid => $c) {
        $zoneOf[$cid] = bakery_planning_zone_label($c);
    }
    $histEnd = bakery_planning_hist_end($D, $today);
    $mix = bakery_planning_usual_mix($orders, bakery_planning_add_days($histEnd, 1 - (int)$th['usual_window_days']), $histEnd, $drivers);
    $usual = [];
    foreach ($customers as $cid => $c) {
        for ($dow = 1; $dow <= 7; $dow++) {
            $sd = $standing['route'][$cid][$dow] ?? null;
            $has = (int)($standing['pcs'][$cid][$dow] ?? 0) > 0;
            $mixRow = $mix[$cid][$dow] ?? [];
            if (!$has && $sd === null && $mixRow === []) {
                continue;
            }
            $usual[$cid][$dow] = bakery_planning_usual_decide($sd !== null ? (int)$sd : null, $mixRow, $dow, $zoneOf[$cid] === '__none' ? '' : $zoneOf[$cid], $has, $drivers);
        }
    }

    // Cells.
    $rows = [];
    foreach ($customers as $cid => $c) {
        $cells = [];
        foreach ($matrixDates as $d) {
            $dow = bakery_planning_dow($d);
            $order = $ordersIdx[$cid][$d] ?? null;
            $cells[$d] = bakery_planning_cell([
                'customer' => $c,
                'date' => $d,
                'dow' => $dow,
                'today' => $today,
                'horizon_end' => $horizonEnd,
                'not_generated' => !empty($series[$d]['not_generated']),
                'standing_qty' => $standing['qty'][$cid][$dow] ?? [],
                'standing_route_driver' => $standing['route'][$cid][$dow] ?? null,
                'order' => $order,
                'lines' => $order !== null ? ($linesByOrder[(int)$order['id']] ?? []) : [],
                'absence' => $absence[$cid][$d] ?? [],
                'photo_day' => $photoDays[$cid][$d] ?? null,
                'drivers' => $drivers,
            ]);
        }
        $rows[$cid] = [
            'customer' => $c,
            'zone' => $zoneOf[$cid],
            'zone_color' => $zoneOf[$cid] === '__none' ? '' : bakery_zone_color($catalog, $zoneOf[$cid], (string)($c['zone_color'] ?? '')),
            'pcs_week' => array_sum(array_map('intval', $standing['pcs'][$cid] ?? [])),
            'standing_pcs_by_dow' => $standing['pcs'][$cid] ?? [],
            'standing_driver_by_dow' => $standing['route'][$cid] ?? [],
            'icons' => [],
            'summary' => null,
            'cells' => $cells,
        ];
    }

    // Trust, summaries, insights.
    $maxStops = (int)(bakery_route_load_settings($db)['max_stops'] ?? 15);
    $m = [
        'D' => $D,
        'today' => $today,
        'horizon_end' => $horizonEnd,
        'customers' => $customers,
        'zone_of' => $zoneOf,
        'drivers' => $drivers,
        'standing' => $standing,
        'orders' => $orders,
        'series' => $series,
        'usual' => $usual,
        'photo_days' => $photoDays,
        'absence' => $absence,
        'max_stops' => $maxStops,
        'summaries' => [],
    ];
    $trust = bakery_planning_trust($m, $th);
    $under = [];
    foreach ($series as $d => $agg) {
        if (!empty($agg['under_recorded'])) {
            $under[$d] = true;
        }
    }
    foreach ($rows as $cid => &$row) {
        $row['summary'] = bakery_planning_row_summary(
            $ordersIdx[$cid] ?? [],
            $photoDays[$cid] ?? [],
            $under,
            $standing['pcs'][$cid] ?? [],
            $row['cells'],
            $D,
            $th,
            $trust !== null,
            $today
        );
        $m['summaries'][$cid] = $row['summary'];
    }
    unset($row);
    $insights = bakery_planning_insights($m, $th);
    foreach ($insights as $item) {
        $cid = $item['customer_id'] ?? null;
        if ($cid === null || !isset($rows[$cid])) {
            continue;
        }
        if ($item['rule'] === 'R5' && !empty($item['gate'])) {
            $rows[$cid]['icons']['icon_lapsed'] = true;
        } elseif ($item['rule'] === 'R6') {
            $rows[$cid]['icons']['icon_sell'] = true;
        } elseif ($item['rule'] === 'R9') {
            $rows[$cid]['icons']['icon_late'] = true;
        }
        if (($item['rule'] === 'R5' || $item['rule'] === 'T10') && empty($rows[$cid]['lapse'])) {
            $rows[$cid]['lapse'] = [
                'rule' => (string)$item['rule'],
                'gate' => $item['rule'] !== 'R5' || !empty($item['gate']),
                'standing_week' => (int)$rows[$cid]['pcs_week'],
            ];
        }
    }
    $lastConfirmed = [];
    foreach ($orders as $o) {
        if (bakery_planning_is_carry($o) || !bakery_planning_order_confirmed($o)) {
            continue;
        }
        $d = (string)$o['order_date'];
        if ($d > $histEnd) {
            continue;
        }
        $cid = (int)$o['customer_id'];
        if (!isset($lastConfirmed[$cid]) || $d > $lastConfirmed[$cid]) {
            $lastConfirmed[$cid] = $d;
        }
    }
    foreach ($rows as $cid => &$row) {
        $row['last_confirmed'] = $lastConfirmed[$cid] ?? null;
        if (!empty($row['lapse'])) {
            $row['lapse']['last_confirmed'] = $row['last_confirmed'];
        }
    }
    unset($row);
    foreach ($rows as $cid => &$row) {
        $c = $row['customer'];
        if ((int)$c['is_active'] === 1 && !empty($standing['route'][$cid]) && (empty($c['has_geo']) || $c['zone_id'] === null)) {
            $row['icons']['icon_location'] = true;
        }
        if ((int)$c['is_active'] !== 1) {
            $row['icons']['state_inactive'] = true;
        }
        $row['icons'] = array_keys($row['icons']);
    }
    unset($row);

    // Footers: driver load per matrix date (all rows, before filters). Carry and skipped are left out.
    $footers = [];
    foreach ($matrixDates as $d) {
        $footers[$d] = [];
    }
    foreach ($rows as $row) {
        foreach ($row['cells'] as $d => $cell) {
            if ($cell['driver_id'] === null || in_array($cell['state'], ['skipped', 'inactive', 'carry', 'none'], true)) {
                continue;
            }
            $did = (int)$cell['driver_id'];
            if (!isset($footers[$d][$did])) {
                $footers[$d][$did] = ['stops' => 0, 'pcs' => 0, 'over_max' => false, 'finish' => null, 'over_time' => false];
            }
            $footers[$d][$did]['stops']++;
            $footers[$d][$did]['pcs'] += (int)$cell['eff_qty'];
        }
    }
    foreach ($footers as $d => &$byDriver) {
        foreach ($byDriver as &$f) {
            $f['over_max'] = $f['stops'] > $maxStops;
        }
        unset($f);
    }
    unset($byDriver);
    $hasAssignmentsOnD = false;
    foreach ($ordersIdx as $byDate) {
        if (isset($byDate[$D]) && ($byDate[$D]['assignment_id'] ?? null) !== null) {
            $hasAssignmentsOnD = true;
            break;
        }
    }
    if ($D >= $today && $hasAssignmentsOnD && isset($footers[$D])) {
        $report = bakery_route_load_report($db, $D);
        foreach ($report['drivers'] ?? [] as $r) {
            $did = (int)($r['driver_id'] ?? 0);
            if (!isset($footers[$D][$did])) {
                continue;
            }
            $footers[$D][$did]['finish'] = (string)($r['finish_label'] ?? '') !== '' ? (string)$r['finish_label'] : null;
            $footers[$D][$did]['over_time'] = !empty($r['over_time']);
        }
    }

    // Zones in catalog order, extra labels, then __none.
    $zoneLabelsSeen = [];
    foreach ($rows as $cid => $row) {
        $zoneLabelsSeen[$row['zone']][] = (int)$cid;
    }
    $zones = [];
    $placed = [];
    foreach ($catalog as $z) {
        foreach ($zoneLabelsSeen as $label => $ids) {
            if ($label !== '__none' && strtolower($label) === strtolower((string)$z['name']) && !isset($placed[$label])) {
                $zones[] = ['name' => $label, 'color' => (string)$z['color'], 'customer_ids' => $ids];
                $placed[$label] = true;
            }
        }
    }
    $extra = array_diff(array_keys($zoneLabelsSeen), array_keys($placed), ['__none']);
    sort($extra, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($extra as $label) {
        $zones[] = ['name' => (string)$label, 'color' => bakery_zone_color($catalog, (string)$label, ''), 'customer_ids' => $zoneLabelsSeen[$label]];
    }
    if (isset($zoneLabelsSeen['__none'])) {
        $zones[] = ['name' => '__none', 'color' => '', 'customer_ids' => $zoneLabelsSeen['__none']];
    }

    $zoneSummary = $view === 'zones' ? bakery_planning_zone_summary($m) : null;

    // Today and tomorrow read Manager's assignment rows. Two queries, today lens only.
    // Pieces per order come from L6, which already holds both dates; no query per row.
    $routeStops = [];
    if ($lens === 'today') {
        foreach ([$D, bakery_planning_add_days($D, 1)] as $routeDate) {
            $pcsByOrder = [];
            foreach ($orders as $o) {
                if ((string)$o['order_date'] === $routeDate) {
                    $pcsByOrder[(int)$o['id']] = (int)$o['pcs'];
                }
            }
            try {
                $routeStops[$routeDate] = bakery_planning_manager_route_load(
                    bakery_planning_load_manager_stops($db, $routeDate),
                    $pcsByOrder
                );
            } catch (Throwable $e) {
                error_log('planning console route stops: ' . $e->getMessage());
            }
        }
    }

    // Row filters after compute.
    $zoneFilter = (string)($req['zone'] ?? '');
    $known = array_column($zones, 'name');
    if ($zoneFilter !== '' && !in_array($zoneFilter, $known, true)) {
        // Case-insensitive match against the zones actually built (catalog plus text labels).
        $match = '';
        foreach ($known as $label) {
            if (strtolower(trim((string)$label)) === strtolower(trim($zoneFilter))) {
                $match = (string)$label;
                break;
            }
        }
        $zoneFilter = $match;
        $req['zone'] = $match;
    }
    $driverFilter = (int)($req['driver_id'] ?? 0);
    $visible = [];
    foreach ($rows as $cid => $row) {
        if ($zoneFilter !== '' && $row['zone'] !== $zoneFilter) {
            continue;
        }
        if ($driverFilter > 0) {
            $hit = in_array($driverFilter, array_map('intval', array_values($row['standing_driver_by_dow'])), true);
            if (!$hit) {
                foreach ($row['cells'] as $cell) {
                    if ((int)($cell['driver_id'] ?? 0) === $driverFilter) {
                        $hit = true;
                        break;
                    }
                }
            }
            if (!$hit) {
                continue;
            }
        }
        $visible[$cid] = $row;
    }
    foreach ($zones as $i => $z) {
        $zones[$i]['customer_ids'] = array_values(array_filter($z['customer_ids'], static function ($id) use ($visible) {
            return isset($visible[$id]);
        }));
    }
    $zones = array_values(array_filter($zones, static function ($z) {
        return $z['customer_ids'] !== [];
    }));

    // v2 lens data: each lens reads only what it shows, one query per loader.
    $lensData = [];
    if ($lens !== 'week') {
        $lensData['products'] = bakery_planning_load_product_meta($db, $lens === 'kitchen');
    }
    if ($lens === 'plan') {
        $lensData['last_prices'] = bakery_planning_load_last_prices($db, $win['model_from'], $today);
    } elseif ($lens === 'kitchen') {
        // The list reaches back kitchen_ahead_days - 1 days before D's first cover, for products made ahead.
        $kitchenRead = bakery_planning_load_kitchen_records($db, $D, $win['lines_to'],
            bakery_planning_add_days($D, -max(0, (int)(bakery_planning_thresholds()['kitchen_ahead_days'] ?? 3) - 1)));
        $lensData['kitchen_records'] = $kitchenRead['records'];
        $lensData['kitchen_list'] = $kitchenRead['list'];
    } elseif ($lens === 'results') {
        $lensData['line_trend'] = bakery_planning_load_line_trend($db, $win['model_from'],
            min(bakery_planning_add_days(bakery_planning_week_start($D), 6), bakery_planning_add_days($today, -1)));
    }

    return [
        'req' => $req,
        'lens' => $lens,
        'lens_data' => $lensData,
        'core' => [
            'customers' => $customers,
            'orders' => $orders,
            'orders_idx' => $ordersIdx,
            'lines_by_order' => $linesByOrder,
            'lines_from' => $win['lines_from'],
            'lines_to' => $win['lines_to'],
            'standing' => $standing,
            'absence' => $absence,
            'series' => $series,
            'typical' => $typical,
            'usual' => $usual,
            'photo_days' => $photoDays,
            'zone_of' => $zoneOf,
            'rows_all' => $rows,
        ],
        'today' => $today,
        'horizon_end' => $horizonEnd,
        'window' => $win,
        'th' => $th,
        'zones' => $zones,
        'zone_names' => $known,
        'zone_catalog' => $catalog,
        'drivers' => $drivers,
        'dates' => $matrixDates,
        'strip' => $strip,
        'rows' => $visible,
        'row_count_all' => count($rows),
        'footers' => $footers,
        'insights' => $insights,
        'owner_cards' => bakery_planning_owner_cards(),
        'trust' => $trust,
        'zone_summary' => $zoneSummary,
        'max_stops' => $maxStops,
        'carry_today' => bakery_planning_schema($db)['has_carry'] && in_array($today, $win['strip_dates'], true),
        'route_stops' => $routeStops,
    ];
}

/**
 * One read for the drawer: standing customers expected that weekday, and how many
 * already hold a non-carry dated order. Outside the horizon both counts are 0.
 *
 * @return array{expected:int,with_order:int,not_generated:bool}
 */
function bakery_planning_date_generation_counts(PDO $db, string $on, string $today, string $horizonEnd): array
{
    $empty = ['expected' => 0, 'with_order' => 0, 'not_generated' => false];
    if ($on < $today || $on > $horizonEnd) {
        return $empty;
    }
    $s = bakery_planning_schema($db);
    $origin = bakery_planning_origin($db);
    $notCarry = $s['has_carry']
        ? " AND NOT EXISTS (SELECT 1 FROM route_carry_forwards r WHERE r.target_daily_order_id = o.id
                             AND r.status = 'active' AND r.outcome IN ('carried', 'restored'))"
        : '';
    $sql = "SELECT COUNT(*) AS expected, COALESCE(SUM(x.has_order), 0) AS with_order
            FROM (SELECT so.customer_id, MAX(o.id IS NOT NULL) AS has_order
                  FROM standing_orders so
                  JOIN customers c ON c.id = so.customer_id AND c.is_active = 1 {$origin}
                  LEFT JOIN daily_orders o ON o.customer_id = so.customer_id AND o.order_date = ?{$notCarry}
                  WHERE so.quantity > 0 AND (CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END) = ?
                  GROUP BY so.customer_id) x";
    $stmt = $db->prepare($sql);
    $stmt->execute([$on, bakery_planning_dow($on)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['expected' => 0, 'with_order' => 0];
    $expected = (int)$row['expected'];
    $with = (int)$row['with_order'];
    return [
        'expected' => $expected,
        'with_order' => $with,
        'not_generated' => bakery_planning_is_not_generated($expected, $with, (float)bakery_planning_thresholds()['not_generated_ratio']),
    ];
}

/**
 * One read for the drawer: is this horizon date still waiting for generation? Counts the
 * active standing customers of that weekday and how many hold a non-carry dated order.
 */
function bakery_planning_date_not_generated(PDO $db, string $on, string $today, string $horizonEnd): bool
{
    return !empty(bakery_planning_date_generation_counts($db, $on, $today, $horizonEnd)['not_generated']);
}

/** Drawer model for one customer and date. Null when the customer is not visible. */
function bakery_planning_drawer(PDO $db, int $customerId, string $on, ?string $today = null): ?array
{
    $today = bakery_planning_valid_ymd((string)$today) ?? date('Y-m-d');
    $on = bakery_planning_valid_ymd($on);
    if ($customerId <= 0 || $on === null) {
        return null;
    }
    $th = bakery_planning_thresholds();
    $list = bakery_planning_load_customers($db, $on, $on, $customerId);
    if ($list === []) {
        return null;
    }
    $customer = $list[0];
    $dow = bakery_planning_dow($on);
    $drivers = bakery_planning_load_drivers($db);
    $routes = bakery_planning_load_standing_routes($db, $customerId);
    $sLines = bakery_planning_load_standing_lines($db, $customerId, true);
    $modelTo = bakery_planning_add_days(max($on, $today), 14);
    $orders = bakery_planning_load_orders($db, bakery_planning_add_days($on, -84), $modelTo, $customerId);
    $lines = bakery_planning_load_lines($db, $on, $on, $customerId, true);
    $absRows = bakery_planning_load_absences($db, $on, $on, $customerId);

    $standing = bakery_planning_index_standing($sLines, $routes);
    $ordersIdx = bakery_planning_index_orders($orders)[$customerId] ?? [];
    $order = $ordersIdx[$on] ?? null;
    $absence = bakery_planning_absence_map($absRows, [$on]);

    $historyDates = [];
    $histLimit = min($on, $today);
    $sameDow = array_reverse(array_values(array_filter($orders, static function ($o) use ($dow, $histLimit) {
        return (string)$o['order_date'] < $histLimit && bakery_planning_dow((string)$o['order_date']) === $dow;
    })));
    $history = array_slice($sameDow, 0, 4);
    foreach ($history as $o) {
        $historyDates[] = (string)$o['order_date'];
    }
    $photos = bakery_planning_load_drawer_photos($db, $customerId, array_merge([$on], $historyDates));
    $undo = $order !== null ? bakery_daily_order_skip_undo_ids($db, [(int)$order['id']]) : [];

    $photoDay = null;
    if (!empty($photos[$on])) {
        $photoDay = ['n' => 0, 'n_after' => 0, 'n_before' => 0, 'n_pod' => 0];
        foreach ($photos[$on] as $p) {
            $photoDay['n']++;
            $type = strtolower((string)$p['photo_type']);
            $photoDay['n_after'] += $type === 'after' ? 1 : 0;
            $photoDay['n_before'] += $type === 'before' ? 1 : 0;
            $photoDay['n_pod'] += ($type === 'after' || $type === 'receipt') ? 1 : 0;
        }
    }
    $standingQty = $standing['qty'][$customerId][$dow] ?? [];
    $standingDriver = $standing['route'][$customerId][$dow] ?? null;
    $horizonEnd = bakery_planning_add_days($today, bakery_demand_horizon_days() - 1);
    $cell = bakery_planning_cell([
        'customer' => $customer,
        'date' => $on,
        'dow' => $dow,
        'today' => $today,
        'horizon_end' => $horizonEnd,
        // Same test as the strip, so the drawer and the matrix agree on a date not generated yet.
        'not_generated' => bakery_planning_date_not_generated($db, $on, $today, $horizonEnd),
        'standing_qty' => $standingQty,
        'standing_route_driver' => $standingDriver,
        'order' => $order,
        'lines' => $lines,
        'absence' => $absence[$customerId][$on] ?? [],
        'photo_day' => $photoDay,
        'drivers' => $drivers,
    ]);

    $productNames = [];
    foreach ($sLines as $l) {
        $productNames[(int)$l['product_id']] = (string)($l['product_name'] ?? '');
    }
    $lineOut = [];
    foreach ($standingQty as $pid => $q) {
        $lineOut[(int)$pid] = ['product_id' => (int)$pid, 'name' => $productNames[(int)$pid] ?? ('#' . $pid), 'standing_qty' => (int)$q, 'dated_qty' => null, 'delivered_qty' => null, 'estimated' => false];
    }
    if ($order !== null) {
        foreach ($lines as $l) {
            $pid = (int)$l['product_id'];
            if (!isset($lineOut[$pid])) {
                $lineOut[$pid] = ['product_id' => $pid, 'name' => (string)($l['product_name'] ?? ('#' . $pid)), 'standing_qty' => null, 'dated_qty' => null, 'delivered_qty' => null, 'estimated' => false];
            }
            $lineOut[$pid]['dated_qty'] = (int)($lineOut[$pid]['dated_qty'] ?? 0) + (int)$l['quantity'];
            if (($l['delivered_quantity'] ?? null) !== null) {
                $lineOut[$pid]['delivered_qty'] = (int)($lineOut[$pid]['delivered_qty'] ?? 0) + (int)$l['delivered_quantity'];
            }
            $lineOut[$pid]['estimated'] = $lineOut[$pid]['estimated'] || !empty($l['delivered_quantity_estimated']);
        }
    }
    // Products in the bakery's own order: product line, dough, then name.
    $meta = bakery_planning_load_product_meta($db);
    uasort($lineOut, static function ($a, $b) use ($meta) {
        $ma = $meta[(int)$a['product_id']] ?? ['line_sort' => 999, 'line' => '', 'dough' => ''];
        $mb = $meta[(int)$b['product_id']] ?? ['line_sort' => 999, 'line' => '', 'dough' => ''];
        return [(int)$ma['line_sort'], (string)$ma['line'], (string)$ma['dough'], strtolower((string)$a['name'])]
            <=> [(int)$mb['line_sort'], (string)$mb['line'], (string)$mb['dough'], strtolower((string)$b['name'])];
    });

    $histEnd = bakery_planning_hist_end($on, $today);
    $lastConfirmed = null;
    $confirmed28 = 0;
    $routed56 = 0;
    $lookFrom = bakery_planning_add_days($histEnd, 1);
    $confirmFrom = bakery_planning_add_days($lookFrom, -(int)$th['lapse_confirm_days']);
    $routedFrom = bakery_planning_add_days($lookFrom, -(int)$th['lapse_routed_days']);
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if (bakery_planning_is_carry($o) || $d > $histEnd) {
            continue;
        }
        if (bakery_planning_order_confirmed($o) && ($lastConfirmed === null || $d > $lastConfirmed)) {
            $lastConfirmed = $d;
        }
        if ($d >= $confirmFrom && bakery_planning_order_confirmed($o)) {
            $confirmed28++;
        }
        if (($o['assignment_id'] ?? null) !== null && $d >= $routedFrom && $d <= $histEnd) {
            $routed56++;
        }
    }
    $standingWeek = array_sum(array_map('intval', $standing['pcs'][$customerId] ?? []));
    $lapsed = bakery_planning_lapse_matches(
        (int)($customer['is_active'] ?? 0) === 1,
        $standingWeek,
        $routed56,
        $confirmed28,
        $th
    );
    $mix = bakery_planning_usual_mix($orders, bakery_planning_add_days($on, -(int)$th['usual_window_days']), $histEnd, $drivers);
    $zone = bakery_planning_zone_label($customer);
    $usual = bakery_planning_usual_decide(
        $standingDriver !== null ? (int)$standingDriver : null,
        $mix[$customerId][$dow] ?? [],
        $dow,
        $zone === '__none' ? '' : $zone,
        array_sum($standingQty) > 0,
        $drivers
    );

    $historyOut = [];
    foreach ($history as $o) {
        $d = (string)$o['order_date'];
        $dayPhotos = $photos[$d] ?? [];
        $pd = null;
        if ($dayPhotos !== []) {
            $pd = ['n' => count($dayPhotos), 'n_after' => 0, 'n_before' => 0, 'n_pod' => 0];
            foreach ($dayPhotos as $p) {
                $type = strtolower((string)$p['photo_type']);
                $pd['n_after'] += $type === 'after' ? 1 : 0;
                $pd['n_before'] += $type === 'before' ? 1 : 0;
                $pd['n_pod'] += ($type === 'after' || $type === 'receipt') ? 1 : 0;
            }
        }
        $outcome = 'no_driver';
        $visitKey = null;
        if (($o['assignment_id'] ?? null) !== null) {
            $status = (string)($o['delivery_status'] ?? 'pending');
            if ($status === 'delivered' || bakery_planning_order_confirmed($o)) {
                $visit = 'delivered';
                $outcome = 'delivered';
            } elseif ($status === 'failed') {
                $visit = 'failed';
                $outcome = 'failed';
            } else {
                $visit = bakery_route_stop_visit_state($status, (int)($pd['n_before'] ?? 0) > 0, (int)($pd['n_pod'] ?? 0) > 0);
                $outcome = $visit === 'arrived_not_closed' ? 'arrived_not_closed' : 'not_recorded';
            }
            $visitKey = bakery_route_summary_visit_status_key($visit);
        }
        $kept = null;
        if (bakery_planning_order_confirmed($o) && ($o['delivered_pieces'] ?? null) !== null) {
            $kept = (int)$o['delivered_pieces'] - (int)($o['credits_taken_back'] ?? 0);
        }
        $classified = bakery_route_summary_classify_photos($dayPhotos);
        $hero = bakery_route_summary_choose_hero_photo($dayPhotos);
        $historyOut[] = [
            'date' => $d,
            'order_id' => (int)$o['id'],
            'driver_id' => ($o['assignment_id'] ?? null) !== null ? (int)$o['driver_id'] : null,
            'driver' => ($o['assignment_id'] ?? null) !== null ? (string)($drivers[(int)$o['driver_id']]['name'] ?? ('#' . (int)$o['driver_id'])) : null,
            'outcome' => $outcome,
            'visit_key' => $visitKey,
            'pcs' => (int)$o['pcs'],
            'money' => bakery_planning_money($o, true),
            'unpriced' => (int)($o['unpriced_lines'] ?? 0),
            'kept' => $kept,
            'credits' => $o['credits_taken_back'],
            'carry' => bakery_planning_is_carry($o),
            'removed' => ($o['removal_id'] ?? null) !== null,
            'photos' => array_map(static function ($p) {
                return ['id' => (int)$p['id'], 'thumb' => (string)$p['thumb'], 'full' => (string)$p['full'], 'type' => (string)$p['photo_type'], 'driver_id' => (int)$p['credited_driver_id']];
            }, $dayPhotos),
            'n_arrival' => count($classified['arrival']),
            'n_pod' => count($classified['pod']),
            'hero' => $hero !== null ? ['id' => (int)$hero['id'], 'thumb' => (string)$hero['thumb'], 'full' => (string)$hero['full'], 'type' => (string)$hero['photo_type']] : null,
        ];
    }

    $accFrom = bakery_planning_add_days($on, -(int)$th['history_days']);
    $acc = ['n' => 0, 'kept' => 0, 'pcs' => 0, 'est' => 0, 'dlv' => 0];
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if (bakery_planning_is_carry($o) || $d < $accFrom || $d > $histEnd || bakery_planning_dow($d) !== $dow
            || !bakery_planning_order_confirmed($o) || ($o['delivered_pieces'] ?? null) === null) {
            continue;
        }
        $acc['n']++;
        $acc['kept'] += (int)$o['delivered_pieces'] - (int)($o['credits_taken_back'] ?? 0);
        $acc['pcs'] += (int)$o['pcs'];
        $acc['est'] += (int)$o['est_lines'];
        $acc['dlv'] += (int)$o['dlv_lines'];
    }
    $acceptance = null;
    if ($acc['n'] > 0) {
        $acceptance = [
            'pct' => ($acc['n'] >= (int)$th['kept_min_n'] && $acc['pcs'] > 0) ? (int)round(100 * $acc['kept'] / $acc['pcs']) : null,
            'n' => $acc['n'],
            'est_pct' => $acc['dlv'] > 0 ? (int)round(100 * $acc['est'] / $acc['dlv']) : null,
        ];
    }

    $unchanged = [];
    $planned = [];
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if ($d < $today || bakery_planning_dow($d) !== $dow || bakery_planning_is_carry($o)) {
            continue;
        }
        $unchanged[] = $d;
        if (($o['assignment_id'] ?? null) !== null) {
            $planned[] = $d;
        }
    }

    $orderId = $order !== null ? (int)$order['id'] : 0;
    $links = [];
    $links[] = bakery_planning_link_pair('hub', ['customer_id' => $customerId, 'date' => $on]);
    $links[] = bakery_planning_link_pair('daily_orders', ['date' => $on, 'view' => 'edit', 'review' => 'all', 'customer' => (string)$customer['name'], 'order_id' => $orderId]);
    $links[] = bakery_planning_link_pair('som', ['customer_id' => $customerId, 'day' => $dow]);
    $links[] = bakery_planning_link_pair('driver_assignment', ['date' => $on]);
    if ($on <= $today && $cell['driver_id'] !== null) {
        $links[] = bakery_planning_link_pair('route_summary', ['date' => $on, 'driver_id' => (int)$cell['driver_id']]);
    }
    if ($order !== null && $on < $today && bakery_planning_order_confirmed($order)) {
        $links[] = bakery_planning_link_pair('invoice', ['daily_order_id' => $orderId]);
    }
    $links[] = bakery_planning_link_pair('billing', ['panel' => 'invoices', 'customer_id' => $customerId]);

    $d = [
        'customer' => $customer,
        'date' => $on,
        'dow' => $dow,
        'today' => $today,
        'cell' => $cell,
        'order' => $order,
        'lines' => $lineOut,
        'standing_driver' => $standingDriver !== null ? ['id' => (int)$standingDriver, 'name' => (string)($drivers[(int)$standingDriver]['name'] ?? ('#' . $standingDriver))] : null,
        'dated_driver' => $cell['assignment_id'] !== null && $cell['driver_id'] !== null ? ['id' => (int)$cell['driver_id'], 'name' => (string)$cell['driver_name']] : null,
        'usual' => $usual,
        'history' => $historyOut,
        'acceptance' => $acceptance,
        'removal' => $cell['removal'],
        'can_undo_skip' => $orderId > 0 && isset($undo[$orderId]),
        'unchanged_dates' => $unchanged,
        'planned_driver_dates' => $planned,
        'drivers' => $drivers,
        'links' => $links,
        'last_confirmed' => $lastConfirmed,
        'standing_week' => $standingWeek,
        'lapse' => $lapsed
            ? ['last_confirmed' => $lastConfirmed, 'standing_week' => $standingWeek]
            : null,
    ];
    $d['actions'] = bakery_planning_drawer_actions($d);
    return $d;
}

/**
 * Section 8 payload builders. Only the 7 allowlisted actions, only when the guard holds.
 *
 * @return list<array{action:string,endpoint:string,payload:array,label_key:string,label_params:array,confirm_key:?string,confirm_params:array,product_id:?int}>
 */
function bakery_planning_drawer_actions(array $d): array
{
    $cell = $d['cell'];
    $cid = (int)$d['customer']['id'];
    $date = (string)$d['date'];
    $dow = (int)$d['dow'];
    $active = (int)($d['customer']['is_active'] ?? 0) === 1;
    $dayName = bakery_planning_day_param($dow);
    $out = [];
    $make = static function (string $action, string $endpoint, array $payload, string $labelKey, array $labelParams = [], ?string $confirmKey = null, array $confirmParams = [], ?int $productId = null): array {
        return [
            'action' => $action,
            'endpoint' => $endpoint,
            'payload' => ['action' => $action] + $payload,
            'label_key' => $labelKey,
            'label_params' => $labelParams,
            'confirm_key' => $confirmKey,
            'confirm_params' => $confirmParams,
            'product_id' => $productId,
        ];
    };
    if (!empty($cell['editable'])) {
        foreach ($d['lines'] as $pid => $line) {
            $out[] = $make('set_dated_quantity', 'daily', [
                'customer_id' => $cid,
                'date' => $date,
                'product_id' => (int)$pid,
                'quantity' => (int)($line['dated_qty'] ?? $line['standing_qty'] ?? 0),
            ], 'planning_console.action_save_dated', [], null, [], (int)$pid);
        }
        // The writer only adds standing products that have no dated line; it never resets a
        // quantity. So it is offered, and labelled, only for absent lines. Putting differing
        // quantities back runs set_dated_quantity per line from the drawer (data-pc-restore).
        $absentStanding = false;
        foreach ($d['lines'] as $line) {
            if ((int)($line['standing_qty'] ?? 0) > 0 && $line['dated_qty'] === null) {
                $absentStanding = true;
            }
        }
        if ($cell['order_id'] !== null && $absentStanding) {
            $a = $make('apply_standing_to_dated', 'daily', ['customer_id' => $cid, 'date' => $date], 'planning_console.action_add_missing_standing');
            $a['none_text_key'] = 'planning_console.nothing_changed';
            $out[] = $a;
        }
        // A dated order is created only on a generated date. On a forecast date (past the
        // horizon or not generated yet) the generator will make it.
        if ($cell['state'] === 'missing' && empty($cell['forecast_only'])) {
            $out[] = $make('create_dated_order', 'daily', ['customer_id' => $cid, 'date' => $date], 'planning_console.action_create_dated');
        }
        if ($cell['order_id'] !== null && (int)$cell['n_lines'] > 0 && empty($d['can_undo_skip'])) {
            $out[] = $make('skip_dated_day', 'daily', ['order_id' => (int)$cell['order_id'], 'date' => $date], 'planning_console.action_skip_day', [], 'planning_console.confirm_skip', ['date' => bakery_planning_date_short($date)]);
        }
    }
    // Undo rewrites quantities with no status guard of its own, so an order that is out or
    // delivered never gets it, whatever lock a skip or pause shows first.
    $advanced = ($cell['order_id'] ?? null) !== null
        && bakery_demand_review_is_advanced_status($cell['order_status'] ?? null, $cell['assignment_status'] ?? null);
    if (!empty($d['can_undo_skip']) && $cell['order_id'] !== null && $active && $date > (string)($d['today'] ?? date('Y-m-d'))
        && !$advanced && ($cell['carry_id'] ?? null) === null
        && !in_array($cell['lock'], ['lock_carry', 'lock_advanced', 'lock_inactive'], true)) {
        $out[] = $make('undo_skip_dated_day', 'daily', ['order_id' => (int)$cell['order_id'], 'date' => $date], 'planning_console.action_undo_skip');
    }
    if ($active) {
        foreach ($d['lines'] as $pid => $line) {
            $out[] = $make('save_order', 'som', [
                'customer_id' => $cid,
                'product_id' => (int)$pid,
                'day_of_week' => $dow,
                'quantity' => (int)($line['standing_qty'] ?? 0),
            ], 'planning_console.action_save_standing', ['day' => $dayName], 'planning_console.confirm_standing_ahead', ['day' => bakery_planning_day_param($dow, true), 'customer' => (string)$d['customer']['name']], (int)$pid);
        }
        $standingId = $d['standing_driver']['id'] ?? null;
        $usual = $d['usual'] ?? [];
        $suggest = $usual['suggest_driver_id'] ?? null;
        if ($suggest !== null && ($usual['reason_key'] ?? '') === 'standing_routes.reason_usual'
            && in_array($usual['status'] ?? '', ['add', 'change'], true)
            && empty($d['drivers'][(int)$suggest]['archived'])) {
            $out[] = $make('save_route', 'routes', ['customer_id' => $cid, 'driver_id' => (int)$suggest, 'day_of_week' => $dow], 'planning_console.action_apply_usual', ['driver' => (string)($d['drivers'][(int)$suggest]['name'] ?? ('#' . $suggest))]);
        }
        $out[] = $make('save_route', 'routes', ['customer_id' => $cid, 'driver_id' => (int)($standingId ?? 0), 'day_of_week' => $dow], 'planning_console.action_set_driver');
        if ($standingId !== null) {
            $remove = $make('save_route', 'routes', ['customer_id' => $cid, 'driver_id' => 0, 'day_of_week' => $dow], 'planning_console.action_remove_route', ['day' => $dayName], 'planning_console.confirm_remove_route', ['customer' => (string)$d['customer']['name'], 'day' => $dayName]);
            $remove['variant'] = 'danger';
            $out[] = $remove;
        }
    }
    return $out;
}

/** Tonight's carry estimate: not-delivered stops and manager requests. Reads only. */
function bakery_planning_carry_exposure(PDO $db, string $date, string $today): array
{
    if ($date !== $today) {
        return ['ready' => false];
    }
    require_once __DIR__ . '/pan_carry.php';
    if (!bakery_pan_carry_ready($db) || !table_exists($db, 'daily_order_assignments')) {
        return ['ready' => false];
    }
    $target = bakery_pan_carry_next_service_date($db, $date);
    $origin = bakery_planning_origin($db);
    $allowed = [];
    $stmt = $db->prepare("SELECT c.id FROM customers c WHERE 1=1 {$origin}");
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $allowed[(int)$id] = true;
    }
    $stops = 0;
    $pieces = 0;
    $rows = [];
    $deduped = 0;
    $blocked = 0;
    $targetStmt = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ? LIMIT 1');
    $onlyReal = bakery_pan_carry_only_real_misses($db);
    $recordedDrivers = $onlyReal ? [] : bakery_pan_carry_recorded_drivers($db, $date);
    foreach (bakery_pan_carry_source_stops($db, $date) as $stop) {
        $cid = (int)$stop['customer_id'];
        if (!isset($allowed[$cid])) {
            continue;
        }
        $existing = bakery_pan_carry_find($db, $date, $cid);
        $requested = bakery_pan_carry_manager_requested_row($existing);
        if ($existing && !$requested) {
            continue;
        }
        if (bakery_pan_carry_was_carried_in($db, $cid, $date) && !$requested) {
            continue;
        }
        if ($onlyReal) {
            $copy = bakery_pan_carry_real_miss_will_copy($db, $stop, $requested);
        } elseif (!$requested && !isset($recordedDrivers[(int)$stop['driver_id']])) {
            continue;
        } else {
            $copy = $requested
                ? bakery_pan_carry_real_miss_will_copy($db, $stop, true)
                : bakery_pan_carry_stop_is_eligible($db, $stop);
        }
        if (!$copy) {
            continue;
        }
        $pan = bakery_pan_carry_pan_counts($db, (int)$stop['daily_order_id']);
        $targetStmt->execute([$cid, $target]);
        $targetOrderId = (int)($targetStmt->fetchColumn() ?: 0);
        if ($targetOrderId > 0) {
            $targetPan = bakery_pan_carry_pan_counts($db, $targetOrderId);
            if ((int)$targetPan['pan_qty'] > 0) {
                $deduped++;
                continue;
            }
            if (bakery_pan_carry_target_blocked($db, $cid, $target, $targetOrderId)) {
                $blocked++;
                continue;
            }
        }
        $stops++;
        $pieces += (int)$pan['pan_qty'];
        $rows[] = [
            'customer_id' => $cid,
            'name' => (string)($stop['customer_name'] ?? ''),
            'driver_id' => (int)$stop['driver_id'],
            'pieces' => (int)$pan['pan_qty'],
        ];
    }
    return [
        'ready' => true,
        'date' => $date,
        'target_date' => $target,
        'stops' => $stops,
        'pieces' => $pieces,
        'deduped' => $deduped,
        'blocked' => $blocked,
        'rows' => $rows,
        'real_miss' => $onlyReal,
    ];
}

