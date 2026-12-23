<?php
/**
 * Planning Console, part 14 of 16: 4.9 Plan lens.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.9 Plan lens
 * --------------------------------------------------------------------- */

/* ------------------------------------------------------------------------
 * 4.9c Plan lens: the next 4 weeks.
 *
 * Read only and pure: everything comes from $m (bakery_planning_build with lens=plan).
 * Rules kept here:
 *  - Dated beats standing per customer (bakery_planning_demand_for_date).
 *  - Recorded, on the books and forecast are separate numbers, never added together.
 *  - Carried copies are out of every total.
 *  - Money is stored line value only: ordered_value on the books, and for a forecast the
 *    customer's last stored line price (lens_data.last_prices). Pieces with no stored price
 *    are counted and shown, never priced at $0.
 *  - Likely extras are a band beside a forecast, never added to it.
 *  - A past day with nothing recorded says "Not recorded", never 0.
 * --------------------------------------------------------------------- */

/**
 * Stored-price money for standing pieces of one customer.
 *
 * @param array<int,int> $products product_id => pieces
 * @param array<int,float> $customerPrices product_id => last stored unit price
 * @return array{money:float,priced_pcs:int,unpriced_pcs:int}
 */
function bakery_planning_plan_price(array $products, array $customerPrices): array
{
    $money = 0.0;
    $priced = 0;
    $unpriced = 0;
    foreach ($products as $pid => $q) {
        $q = (int)$q;
        if ($q <= 0) {
            continue;
        }
        $price = $customerPrices[(int)$pid] ?? null;
        if ($price !== null && (float)$price > 0) {
            $money += $q * (float)$price;
            $priced += $q;
        } else {
            $unpriced += $q;
        }
    }
    return ['money' => round($money, 2), 'priced_pcs' => $priced, 'unpriced_pcs' => $unpriced];
}

/**
 * Pieces per bake family for one delivery date: dated lines, standing used, and dated
 * pieces whose lines are not loaded (family unknown).
 *
 * @return array{dated:array<string,int>,forecast:array<string,int>,unknown:int}
 */
function bakery_planning_plan_family_pcs(array $demand, array $meta): array
{
    $out = ['dated' => [], 'forecast' => [], 'unknown' => (int)($demand['no_lines_pcs'] ?? 0)];
    foreach (['dated' => 'dated_products', 'forecast' => 'forecast_products'] as $k => $src) {
        foreach ($demand[$src] ?? [] as $pid => $q) {
            $fam = (string)($meta[(int)$pid]['family'] ?? BAKERY_PRODUCTION_CADENCE_DAILY);
            $out[$k][$fam] = ($out[$k][$fam] ?? 0) + (int)$q;
        }
    }
    return $out;
}

/** Drivers by stops, most first, each against their own usual maximum and the upper limit ($cap, 0 = none). */
function bakery_planning_plan_driver_list(array $stopsByDriver, array $ownMax, bool $flagOver, int $cap = 0): array
{
    $list = [];
    foreach ($stopsByDriver as $did => $stops) {
        $own = isset($ownMax[(int)$did]) ? (int)$ownMax[(int)$did]['max'] : null;
        $list[] = [
            'driver_id' => (int)$did,
            'stops' => (int)$stops,
            'own_max' => $own,
            'over' => $flagOver && $own !== null && (int)$stops > $own,
            'over_cap' => $flagOver && $cap > 0 && (int)$stops > $cap,
        ];
    }
    usort($list, static function ($a, $b) {
        return [$b['stops'], $a['driver_id']] <=> [$a['stops'], $b['driver_id']];
    });
    return $list;
}

/**
 * One calendar day. $dm is bakery_planning_demand_for_date for $d and $s its series row.
 * Context: today, D, prices, standing, own_max, bands, routed ([driver_id] => routed
 * non-carry stops that day), meta.
 */
function bakery_planning_plan_day(string $d, array $dm, array $s, array $ctx): array
{
    $basis = (string)$dm['basis'];
    $dow = bakery_planning_dow($d);
    $isPast = $basis === 'past';
    $prices = $ctx['prices'] ?? [];
    $routeOf = $ctx['standing']['route'] ?? [];
    $ordersNc = (int)($s['orders_nc'] ?? 0);

    // On the books: dated non-carry orders at their stored value. All lines unpriced is not $0.
    $booksMoney = array_key_exists('ordered_value', $s) && $s['ordered_value'] !== null ? round((float)$s['ordered_value'], 2) : null;
    $unpricedLines = (int)($s['unpriced_lines'] ?? 0);
    if ($booksMoney !== null && $booksMoney <= 0 && $unpricedLines > 0) {
        $booksMoney = null;
    }

    $forecastMoney = 0.0;
    $forecastPriced = 0;
    $forecastUnpriced = 0;
    $drivers = [];
    $noDriver = 0;
    $noDriverPcs = 0;
    foreach ($dm['by_customer'] ?? [] as $cid => $c) {
        $cid = (int)$cid;
        $driver = $c['driver_id'] ?? null;
        if (($c['basis'] ?? '') === 'dated') {
            // A dated order made ahead of generation routes to the standing driver when the
            // generator reaches its date (the "planned" state).
            if ($driver === null && $basis === 'forecast' && isset($routeOf[$cid][$dow])) {
                $driver = (int)$routeOf[$cid][$dow];
            }
        } else {
            $p = bakery_planning_plan_price($c['products'] ?? [], $prices[$cid] ?? []);
            $forecastMoney += $p['money'];
            $forecastPriced += $p['priced_pcs'];
            $forecastUnpriced += $p['unpriced_pcs'];
        }
        if ($basis === 'forecast') {
            if ($driver === null) {
                $noDriver++;
                $noDriverPcs += (int)$c['pcs'];
            } else {
                $drivers[(int)$driver] = ($drivers[(int)$driver] ?? 0) + 1;
            }
        }
    }
    if ($basis !== 'forecast') {
        $drivers = $ctx['routed'] ?? [];
        $noDriver = (int)($s['unrouted'] ?? 0);
        $noDriverPcs = (int)($s['unrouted_pcs'] ?? 0);
    }
    $driverList = bakery_planning_plan_driver_list($drivers, $ctx['own_max'] ?? [], !$isPast, (int)($ctx['cap'] ?? 0));

    $holidayBakes = [];
    if (!$isPast) {
        $fam = bakery_planning_plan_family_pcs($dm, $ctx['meta'] ?? []);
        foreach ([BAKERY_PRODUCTION_CADENCE_DAILY, BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR] as $family) {
            $bake = bakery_production_cadence_bake_date_for_delivery($family, $d);
            if ($bake === null || !bakery_planning_is_holiday($bake)) {
                continue;
            }
            $famPcs = (int)($fam['dated'][$family] ?? 0) + (int)($fam['forecast'][$family] ?? 0);
            if ($famPcs > 0 || $fam['unknown'] > 0) {
                $holidayBakes[] = ['family' => $family, 'bake_date' => $bake];
            }
        }
    }

    $band = null;
    $bandRow = $ctx['bands'][$dow] ?? null;
    if ($basis === 'forecast' && is_array($bandRow) && (int)$bandRow['n'] > 0 && $bandRow['pcs'] !== null) {
        $band = (int)$bandRow['pcs'];
    }

    return [
        'date' => $d,
        'dow' => $dow,
        'basis' => $basis,
        'is_today' => $d === (string)($ctx['today'] ?? ''),
        'is_focus' => $d === (string)($ctx['D'] ?? ''),
        'not_recorded' => $isPast && $ordersNc === 0,
        'under_recorded' => $isPast && !empty($s['under_recorded']),
        'not_generated' => !$isPast && !empty($s['not_generated']),
        'holiday' => bakery_planning_is_holiday($d),
        'holiday_bakes' => $holidayBakes,
        'books_pcs' => (int)$dm['dated_pcs'],
        'books_orders' => $ordersNc,
        'books_money' => $booksMoney,
        'books_unpriced_lines' => $unpricedLines,
        'forecast_pcs' => $isPast ? 0 : (int)$dm['forecast_pcs'],
        'forecast_money' => !$isPast && $forecastPriced > 0 ? round($forecastMoney, 2) : null,
        'forecast_unpriced_pcs' => $isPast ? 0 : $forecastUnpriced,
        'shell_pcs' => (int)($dm['shell_pcs'] ?? 0),
        'stops' => $basis === 'forecast' ? array_sum($drivers) : (int)($s['stops_nc'] ?? 0),
        'closed' => $isPast && ($s['closed_nc'] ?? null) !== null ? (int)$s['closed_nc'] : null,
        'carry_orders' => (int)($s['orders_carry'] ?? 0),
        'carry_pcs' => (int)($s['pcs_carry'] ?? 0),
        'missing' => $basis === 'committed' ? (int)$dm['missing'] : 0,
        'missing_pcs' => $basis === 'committed' ? (int)$dm['missing_pcs'] : 0,
        'removed_open' => $basis === 'committed' ? (int)($s['removed_open'] ?? 0) : 0,
        'no_driver' => $isPast ? 0 : $noDriver,
        'no_driver_pcs' => $isPast ? 0 : $noDriverPcs,
        'band' => $band,
        'drivers' => $driverList,
        'over' => count(array_filter($driverList, static function ($r) {
            return $r['over'];
        })),
        'over_cap' => count(array_filter($driverList, static function ($r) {
            return $r['over_cap'];
        })),
    ];
}

/**
 * Calendar weeks: recorded (past days), on the books (dated orders) and forecast (standing
 * used) as separate sums. Likely extras are summed apart and never added.
 *
 * @param list<array> $days in date order
 */
function bakery_planning_plan_weeks(array $days, array $th): array
{
    $out = [];
    foreach (array_chunk($days, 7) as $week) {
        $row = [
            'from' => (string)$week[0]['date'],
            'to' => (string)$week[count($week) - 1]['date'],
            'past_days' => 0,
            'recorded_pcs' => 0,
            'recorded_money' => null,
            'recorded_days' => 0,
            'under_days' => 0,
            'books_days' => 0,
            'books_pcs' => 0,
            'books_money' => null,
            'books_unpriced_lines' => 0,
            'forecast_days' => 0,
            'forecast_pcs' => 0,
            'forecast_money' => null,
            'forecast_unpriced_pcs' => 0,
            'band_pcs' => 0,
            'hatched' => false,
        ];
        foreach ($week as $day) {
            if ($day['basis'] === 'past') {
                $row['past_days']++;
                if (!$day['not_recorded']) {
                    $row['recorded_days']++;
                    $row['recorded_pcs'] += (int)$day['books_pcs'];
                    if ($day['books_money'] !== null) {
                        $row['recorded_money'] = round(($row['recorded_money'] ?? 0.0) + (float)$day['books_money'], 2);
                    }
                }
                if ($day['under_recorded'] || $day['not_recorded']) {
                    $row['under_days']++;
                }
                continue;
            }
            if ($day['basis'] === 'committed') {
                $row['books_days']++;
            } else {
                $row['forecast_days']++;
            }
            $row['books_pcs'] += (int)$day['books_pcs'];
            if ($day['books_money'] !== null) {
                $row['books_money'] = round(($row['books_money'] ?? 0.0) + (float)$day['books_money'], 2);
            }
            $row['books_unpriced_lines'] += (int)$day['books_unpriced_lines'];
            $row['forecast_pcs'] += (int)$day['forecast_pcs'];
            if ($day['forecast_money'] !== null) {
                $row['forecast_money'] = round(($row['forecast_money'] ?? 0.0) + (float)$day['forecast_money'], 2);
            }
            $row['forecast_unpriced_pcs'] += (int)$day['forecast_unpriced_pcs'];
            $row['band_pcs'] += (int)($day['band'] ?? 0);
        }
        $row['hatched'] = $row['under_days'] >= (int)($th['hatch_week_days'] ?? 2);
        $out[] = $row;
    }
    return $out;
}

/**
 * The standing book, one row per weekday, as the plan stands today.
 *
 * @return array{rows:array<int,array>,lines:list<string>,total:array}
 */
function bakery_planning_plan_book(array $standing, array $meta, array $prices, array $series, array $bands, array $ctx, array $th): array
{
    $today = (string)$ctx['today'];
    $horizonEnd = (string)$ctx['horizon_end'];
    $before = (string)$ctx['before'];
    $active = $standing['active'] ?? [];
    $lineSort = [];
    $rows = [];
    $weekCustomers = [];
    for ($dow = 1; $dow <= 7; $dow++) {
        $rows[$dow] = [
            'dow' => $dow,
            'customers' => 0,
            'stops' => 0,
            'pcs' => 0,
            'by_line' => [],
            'money' => null,
            'unpriced_pcs' => 0,
            'no_route_pcs' => 0,
            'no_route_customers' => 0,
            'route_empty' => 0,
            'next_date' => null,
            'next_pcs' => null,
            'next_shell_pcs' => 0,
            'gap' => null,
            'reliability' => null,
            'wape' => null,
            'band' => null,
        ];
    }
    foreach ($standing['pcs'] ?? [] as $cid => $byDow) {
        $cid = (int)$cid;
        if (!($active[$cid] ?? true)) {
            continue;
        }
        foreach ($byDow as $dow => $pcs) {
            $dow = (int)$dow;
            $pcs = (int)$pcs;
            if ($pcs <= 0 || !isset($rows[$dow])) {
                continue;
            }
            $r = &$rows[$dow];
            $r['customers']++;
            $weekCustomers[$cid] = true;
            $r['pcs'] += $pcs;
            $qty = $standing['qty'][$cid][$dow] ?? [];
            foreach ($qty as $pid => $q) {
                $line = (string)($meta[(int)$pid]['line'] ?? '');
                $lineSort[$line] = (int)($meta[(int)$pid]['line_sort'] ?? 999);
                $r['by_line'][$line] = ($r['by_line'][$line] ?? 0) + (int)$q;
            }
            $p = bakery_planning_plan_price($qty, $prices[$cid] ?? []);
            if ($p['priced_pcs'] > 0) {
                $r['money'] = round(($r['money'] ?? 0.0) + $p['money'], 2);
            }
            $r['unpriced_pcs'] += $p['unpriced_pcs'];
            if (!isset($standing['route'][$cid][$dow])) {
                $r['no_route_pcs'] += $pcs;
                $r['no_route_customers']++;
            }
            unset($r);
        }
    }
    foreach ($standing['route'] ?? [] as $cid => $byDow) {
        $cid = (int)$cid;
        if (!($active[$cid] ?? true)) {
            continue;
        }
        foreach ($byDow as $dow => $did) {
            $dow = (int)$dow;
            if (!isset($rows[$dow])) {
                continue;
            }
            $rows[$dow]['stops']++;
            if ((int)($standing['pcs'][$cid][$dow] ?? 0) <= 0) {
                $rows[$dow]['route_empty']++;
            }
        }
    }
    // The next generated copy of each weekday: the first date from today on that the
    // generator has filled. A D far from today loads a series that does not reach the
    // horizon; then the copy is unknown, not "not generated".
    $known = isset($series[$today]) && isset($series[$horizonEnd]);
    for ($dow = 1; $dow <= 7; $dow++) {
        $rows[$dow]['next_known'] = $known;
    }
    foreach ($known ? bakery_planning_date_range($today, $horizonEnd) : [] as $d) {
        $dow = bakery_planning_dow($d);
        $s = $series[$d] ?? null;
        if ($rows[$dow]['next_date'] !== null || $s === null || !empty($s['not_generated']) || (int)($s['orders_nc'] ?? 0) === 0) {
            continue;
        }
        // An empty order counts its standing pieces (the demand rule), so it is not a gap.
        $shellPcs = (int)($ctx['shell_pcs'][$d] ?? 0);
        $rows[$dow]['next_date'] = $d;
        $rows[$dow]['next_pcs'] = (int)$s['pcs'];
        $rows[$dow]['next_shell_pcs'] = $shellPcs;
        $rows[$dow]['gap'] = (int)$s['pcs'] + $shellPcs - $rows[$dow]['pcs'];
    }
    for ($dow = 1; $dow <= 7; $dow++) {
        $rel = bakery_planning_reliability($series, $dow, $before, $th);
        $rows[$dow]['reliability'] = $rel['word'];
        $rows[$dow]['wape'] = $rel['wape'];
        $bandRow = $bands[$dow] ?? null;
        $rows[$dow]['band'] = is_array($bandRow) && (int)$bandRow['n'] > 0 ? $bandRow['pcs'] : null;
    }
    $lines = array_keys($lineSort);
    usort($lines, static function ($a, $b) use ($lineSort) {
        return [$lineSort[$a], $a === '' ? 1 : 0, $a] <=> [$lineSort[$b], $b === '' ? 1 : 0, $b];
    });
    $total = ['customers' => count($weekCustomers), 'stops' => 0, 'pcs' => 0, 'by_line' => [], 'money' => null, 'unpriced_pcs' => 0,
        'no_route_pcs' => 0, 'route_empty' => 0];
    foreach ($rows as $r) {
        $total['stops'] += $r['stops'];
        $total['pcs'] += $r['pcs'];
        foreach ($r['by_line'] as $line => $q) {
            $total['by_line'][$line] = ($total['by_line'][$line] ?? 0) + $q;
        }
        if ($r['money'] !== null) {
            $total['money'] = round(($total['money'] ?? 0.0) + $r['money'], 2);
        }
        $total['unpriced_pcs'] += $r['unpriced_pcs'];
        $total['no_route_pcs'] += $r['no_route_pcs'];
        $total['route_empty'] += $r['route_empty'];
    }
    return ['rows' => $rows, 'lines' => $lines, 'total' => $total];
}

/**
 * Driver x weekday standing stops (customers with standing pieces on that driver's
 * standing route), each driver against their own max and the upper limit ($cap, 0 = none).
 * Route-only stops are counted apart.
 */
function bakery_planning_plan_load(array $standing, array $ownMax, int $cap = 0): array
{
    $active = $standing['active'] ?? [];
    $drivers = [];
    $noDriver = array_fill(1, 7, 0);
    foreach ($standing['route'] ?? [] as $cid => $byDow) {
        $cid = (int)$cid;
        if (!($active[$cid] ?? true)) {
            continue;
        }
        foreach ($byDow as $dow => $did) {
            $did = (int)$did;
            $dow = (int)$dow;
            if (!isset($drivers[$did])) {
                $drivers[$did] = ['driver_id' => $did, 'stops' => array_fill(1, 7, 0), 'route_only' => array_fill(1, 7, 0), 'total' => 0,
                    'own_max' => isset($ownMax[$did]) ? (int)$ownMax[$did]['max'] : null, 'own_days' => isset($ownMax[$did]) ? (int)$ownMax[$did]['days'] : 0, 'over' => [], 'over_cap' => []];
            }
            if ((int)($standing['pcs'][$cid][$dow] ?? 0) > 0) {
                $drivers[$did]['stops'][$dow]++;
                $drivers[$did]['total']++;
            } else {
                $drivers[$did]['route_only'][$dow]++;
            }
        }
    }
    foreach ($standing['pcs'] ?? [] as $cid => $byDow) {
        $cid = (int)$cid;
        if (!($active[$cid] ?? true)) {
            continue;
        }
        foreach ($byDow as $dow => $pcs) {
            if ((int)$pcs > 0 && !isset($standing['route'][$cid][(int)$dow])) {
                $noDriver[(int)$dow]++;
            }
        }
    }
    foreach ($drivers as $did => &$row) {
        for ($dow = 1; $dow <= 7; $dow++) {
            if ($row['own_max'] !== null && $row['stops'][$dow] > $row['own_max']) {
                $row['over'][] = $dow;
            }
            if ($cap > 0 && $row['driver_id'] > 0 && $row['stops'][$dow] > $cap) {
                $row['over_cap'][] = $dow;
            }
        }
    }
    unset($row);
    $list = array_values($drivers);
    usort($list, static function ($a, $b) {
        return [$b['total'], $a['driver_id']] <=> [$a['total'], $b['driver_id']];
    });
    return ['drivers' => $list, 'no_driver' => $noDriver];
}

/**
 * A customer's next standing day in $range (standing pieces that weekday, active, not away)
 * and what that date holds, dated beating standing:
 *  - dated: a dated order with pieces (its basis is the date's);
 *  - forecast: standing used (after the horizon, not generated, or an order with no lines yet);
 *  - missing: a generated date with no dated order;
 *  - empty: a dated order emptied to 0 (a skip wins over standing).
 * A date that holds only a carried copy is passed over.
 *
 * @param callable(string):array $demandOf cached bakery_planning_demand_for_date
 * @return array{date:string,standing_pcs:int,pcs:?int,basis:string,state:string}|null
 */
function bakery_planning_plan_next_standing(array $core, int $cid, array $range, callable $demandOf): ?array
{
    $standing = $core['standing'] ?? [];
    if (!($standing['active'][$cid] ?? true)) {
        return null;
    }
    foreach ($range as $d) {
        $spcs = (int)($standing['pcs'][$cid][bakery_planning_dow($d)] ?? 0);
        if ($spcs <= 0 || bakery_planning_is_absent($core['absence'] ?? [], $cid, $d)) {
            continue;
        }
        $dm = $demandOf($d);
        $basis = (string)$dm['basis'];
        $c = $dm['by_customer'][$cid] ?? null;
        if ($c !== null) {
            $dated = ($c['basis'] ?? '') === 'dated';
            return ['date' => $d, 'standing_pcs' => $spcs, 'pcs' => (int)$c['pcs'], 'basis' => $dated ? $basis : 'forecast', 'state' => $dated ? 'dated' : 'forecast'];
        }
        $order = $core['orders_idx'][$cid][$d] ?? null;
        if ($order !== null && bakery_planning_is_carry($order)) {
            continue;
        }
        if ($basis === 'past') {
            continue;
        }
        return ['date' => $d, 'standing_pcs' => $spcs, 'pcs' => $order !== null ? 0 : null, 'basis' => $basis, 'state' => $order !== null ? 'empty' : 'missing'];
    }
    return null;
}

/**
 * Coming up from max(D, today) to D+27, one list in date order. Each item names its basis.
 *
 * @param callable(string):array $demandOf cached bakery_planning_demand_for_date
 */
function bakery_planning_plan_upcoming(array $m, callable $demandOf, array $bands, string $upFrom, string $upTo, array $th): array
{
    $core = $m['core'] ?? [];
    $standing = $core['standing'] ?? [];
    $ordersIdx = $core['orders_idx'] ?? [];
    $customers = $core['customers'] ?? [];
    $absence = $core['absence'] ?? [];
    $meta = $m['lens_data']['products'] ?? [];
    $today = (string)$m['today'];
    $horizonEnd = (string)$m['horizon_end'];
    $D = (string)($m['req']['date'] ?? $today);
    $active = static function (int $cid) use ($standing): bool {
        return (bool)($standing['active'][$cid] ?? true);
    };
    $name = static function (int $cid) use ($customers): string {
        return (string)($customers[$cid]['name'] ?? ('#' . $cid));
    };
    $items = [];
    if ($upFrom > $upTo) {
        return $items;
    }
    $range = bakery_planning_date_range($upFrom, $upTo);
    $chip = static function (string $basis): string {
        return $basis === 'past' ? 'past' : ($basis === 'committed' ? 'committed' : 'forecast');
    };
    // A date builds when generation reaches it: today + (horizon_end - today) days.
    $lead = (int)round((strtotime($horizonEnd) - strtotime($today)) / 86400);

    foreach ($range as $d) {
        $dm = $demandOf($d);
        $basis = (string)$dm['basis'];
        $dow = bakery_planning_dow($d);

        // Holiday deliveries.
        if (bakery_planning_is_holiday($d) && ((int)$dm['dated_pcs'] > 0 || (int)$dm['forecast_pcs'] > 0)) {
            $builds = bakery_planning_add_days($d, -$lead);
            $items[] = [
                'kind' => 'holiday',
                'date' => $d,
                'basis' => $chip($basis),
                'books_pcs' => (int)$dm['dated_pcs'],
                // On a generated date this is standing used for orders with no lines yet.
                'forecast_pcs' => (int)$dm['forecast_pcs'],
                'builds_on' => $basis === 'forecast' && $builds > $today ? $builds : null,
            ];
        }

        // Holiday bakes: the bake on $d is a holiday and covers later delivery dates.
        if (bakery_planning_is_holiday($d)) {
            foreach ([BAKERY_PRODUCTION_CADENCE_DAILY, BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR] as $family) {
                $covers = bakery_production_cadence_cover_dates($family, $d);
                if ($covers === []) {
                    continue;
                }
                $books = 0;
                $forecast = 0;
                $unknown = 0;
                $bases = [];
                foreach ($covers as $c) {
                    $cdm = $demandOf($c);
                    $fam = bakery_planning_plan_family_pcs($cdm, $meta);
                    $books += (int)($fam['dated'][$family] ?? 0);
                    $forecast += (int)($fam['forecast'][$family] ?? 0);
                    $unknown += $fam['unknown'];
                    $bases[$chip((string)$cdm['basis'])] = true;
                }
                if ($books + $forecast + $unknown <= 0) {
                    continue;
                }
                $items[] = [
                    'kind' => 'holiday_bake',
                    'date' => $d,
                    'basis' => count($bases) > 1 ? 'mixed' : (string)array_key_first($bases),
                    'family' => $family,
                    'covers' => array_values($covers),
                    'books_pcs' => $books,
                    'forecast_pcs' => $forecast,
                    'unknown_pcs' => $unknown,
                ];
            }
        }

        // Dated differs from standing on a generated date.
        if ($basis === 'committed') {
            $rows = [];
            $counts = ['missing' => 0, 'empty' => 0, 'changed' => 0];
            $net = 0;
            foreach ($standing['pcs'] ?? [] as $cid => $byDow) {
                $cid = (int)$cid;
                $pcs = (int)($byDow[$dow] ?? 0);
                if ($pcs <= 0 || !$active($cid) || bakery_planning_is_absent($absence, $cid, $d)) {
                    continue;
                }
                $order = $ordersIdx[$cid][$d] ?? null;
                if ($order !== null && bakery_planning_is_carry($order)) {
                    continue;
                }
                if ($order === null) {
                    $state = 'missing';
                    $dated = null;
                } elseif ((int)$order['pcs'] <= 0) {
                    if ((int)($order['n_lines'] ?? 0) === 0 && (int)($order['credit_lines'] ?? 0) === 0
                        && (int)($order['standing_fill_blocked'] ?? 0) !== 1) {
                        // An order with no lines yet: generation fills it with standing, and the
                        // demand rule already counts its standing (the day card shows it apart).
                        continue;
                    }
                    $state = 'empty';
                    $dated = 0;
                } elseif ((int)$order['pcs'] !== $pcs) {
                    $state = 'changed';
                    $dated = (int)$order['pcs'];
                } else {
                    continue;
                }
                $counts[$state]++;
                $delta = (int)($dated ?? 0) - $pcs;
                $net += $delta;
                $rows[] = ['customer_id' => $cid, 'name' => $name($cid), 'state' => $state, 'standing' => $pcs, 'dated' => $dated, 'delta' => $delta];
            }
            if ($rows !== []) {
                usort($rows, static function ($a, $b) {
                    return [abs($b['delta']), $a['name']] <=> [abs($a['delta']), $b['name']];
                });
                $items[] = [
                    'kind' => 'differs',
                    'date' => $d,
                    'basis' => 'committed',
                    'count' => count($rows),
                    'counts' => $counts,
                    'net' => $net,
                    'rows' => $rows,
                ];
            }
        }
    }

    // Per weekday, placed on its next date in the window.
    $nextOf = [];
    foreach ($range as $d) {
        $dow = bakery_planning_dow($d);
        if (!isset($nextOf[$dow])) {
            $nextOf[$dow] = $d;
        }
    }
    $noDriver = [];
    $routeEmpty = [];
    foreach ($standing['pcs'] ?? [] as $cid => $byDow) {
        $cid = (int)$cid;
        if (!$active($cid)) {
            continue;
        }
        foreach ($byDow as $dow => $pcs) {
            if ((int)$pcs > 0 && !isset($standing['route'][$cid][(int)$dow])) {
                $noDriver[(int)$dow][] = ['customer_id' => $cid, 'name' => $name($cid), 'pcs' => (int)$pcs];
            }
        }
    }
    foreach ($standing['route'] ?? [] as $cid => $byDow) {
        $cid = (int)$cid;
        if (!$active($cid)) {
            continue;
        }
        foreach ($byDow as $dow => $did) {
            if ((int)($standing['pcs'][$cid][(int)$dow] ?? 0) <= 0) {
                $routeEmpty[(int)$dow][] = ['customer_id' => $cid, 'name' => $name($cid), 'driver_id' => (int)$did];
            }
        }
    }
    for ($dow = 1; $dow <= 7; $dow++) {
        $d = $nextOf[$dow] ?? null;
        if ($d === null) {
            continue;
        }
        $basis = $chip((string)$demandOf($d)['basis']);
        if (!empty($noDriver[$dow])) {
            $list = $noDriver[$dow];
            usort($list, static function ($a, $b) {
                return [$b['pcs'], $a['name']] <=> [$a['pcs'], $b['name']];
            });
            $items[] = ['kind' => 'no_driver', 'date' => $d, 'dow' => $dow, 'basis' => $basis, 'count' => count($list),
                'pcs' => array_sum(array_column($list, 'pcs')), 'rows' => $list];
        }
        if (!empty($routeEmpty[$dow])) {
            $list = $routeEmpty[$dow];
            usort($list, static function ($a, $b) {
                return strnatcasecmp($a['name'], $b['name']);
            });
            $items[] = ['kind' => 'route_empty', 'date' => $d, 'dow' => $dow, 'basis' => $basis, 'count' => count($list), 'rows' => $list];
        }
        $band = $bands[$dow] ?? null;
        if (is_array($band) && !empty($band['riders'])) {
            $rows = [];
            foreach ($band['riders'] as $cid => $r) {
                $order = $ordersIdx[(int)$cid][$d] ?? null;
                $rows[] = [
                    'customer_id' => (int)$cid,
                    'name' => $name((int)$cid),
                    'hits' => (int)$r['hits'],
                    'pcs' => (int)$r['pcs'],
                    'booked' => $order !== null && !bakery_planning_is_carry($order) && (int)$order['pcs'] > 0,
                ];
            }
            $items[] = ['kind' => 'riders', 'date' => $d, 'dow' => $dow, 'basis' => 'forecast', 'count' => count($rows),
                'band' => $band['pcs'] !== null ? (int)$band['pcs'] : null, 'n' => (int)$band['n'], 'rows' => $rows];
        }
    }

    // The next delivery for one customer in the window: dated beats standing.
    $nextFor = static function (int $cid) use ($range, $demandOf, $chip): ?array {
        foreach ($range as $d) {
            $dm = $demandOf($d);
            if (isset($dm['by_customer'][$cid])) {
                $c = $dm['by_customer'][$cid];
                return ['date' => $d, 'pcs' => (int)$c['pcs'], 'basis' => $c['basis'] === 'dated' ? $chip((string)$dm['basis']) : 'forecast'];
            }
        }
        return null;
    };

    // Lapsing customers (R5: routed often, nothing confirmed lately), grouped on their next
    // standing day. Those with no standing day in the window sit on the first date.
    $lapsing = [];
    foreach ($m['insights'] ?? [] as $item) {
        if (($item['rule'] ?? '') !== 'R5' || ($item['customer_id'] ?? null) === null) {
            continue;
        }
        $cid = (int)$item['customer_id'];
        $next = bakery_planning_plan_next_standing($core, $cid, $range, $demandOf);
        $lapsing[$next['date'] ?? $upFrom][] = [
            'customer_id' => $cid,
            'name' => $name($cid),
            'key' => (string)$item['key'],
            'params' => (array)($item['params'] ?? []),
            'gate' => !empty($item['gate']),
            'next' => $next,
        ];
    }
    foreach ($lapsing as $d => $rows) {
        usort($rows, static function ($a, $b) {
            return [$b['gate'] ? 1 : 0, $a['name']] <=> [$a['gate'] ? 1 : 0, $b['name']];
        });
        $items[] = [
            'kind' => 'lapsing',
            'date' => (string)$d,
            'basis' => $chip((string)$demandOf((string)$d)['basis']),
            'count' => count($rows),
            'days' => (int)$th['lapse_confirm_days'],
            'no_order' => count(array_filter($rows, static function ($r) {
                return $r['next'] !== null && in_array($r['next']['state'], ['missing', 'empty'], true);
            })),
            'rows' => $rows,
        ];
    }

    // New customers: first order within new_customer_days of D.
    $since = bakery_planning_add_days($D, -(int)$th['new_customer_days']);
    $modelFrom = (string)($m['window']['model_from'] ?? bakery_planning_add_days($D, -(int)$th['history_days']));
    foreach (bakery_planning_new_customers($core['orders'] ?? [], $modelFrom, $since) as $cid => $first) {
        $next = $nextFor((int)$cid);
        $items[] = [
            'kind' => 'new',
            'date' => max((string)$first, $upFrom),
            // Their first order is on the books; the chip follows the next delivery when there is one.
            'basis' => $next['basis'] ?? 'committed',
            'customer_id' => (int)$cid,
            'first' => (string)$first,
            'next' => $next,
        ];
    }

    $rank = ['holiday' => 0, 'holiday_bake' => 1, 'differs' => 2, 'no_driver' => 3, 'route_empty' => 4, 'riders' => 5, 'lapsing' => 6, 'new' => 7];
    foreach ($items as $i => &$it) {
        $it['_k'] = [(string)$it['date'], $rank[$it['kind']] ?? 9, $i];
    }
    unset($it);
    usort($items, static function ($a, $b) {
        return $a['_k'] <=> $b['_k'];
    });
    foreach ($items as &$it) {
        unset($it['_k']);
    }
    unset($it);
    return $items;
}

/**
 * The plan lens model: numbers only, no HTML. Unit-testable with a hand-built $m.
 */
function bakery_planning_plan_model(array $m): array
{
    $th = (array)($m['th'] ?? []) + bakery_planning_thresholds();
    $today = (string)$m['today'];
    $horizonEnd = (string)$m['horizon_end'];
    $D = (string)($m['req']['date'] ?? $today);
    $core = $m['core'] ?? [];
    $series = $core['series'] ?? [];
    $standing = $core['standing'] ?? [];
    $orders = $core['orders'] ?? [];
    $meta = $m['lens_data']['products'] ?? [];
    $prices = $m['lens_data']['last_prices'] ?? [];
    $before = bakery_planning_history_before($m);
    $weeks = max(1, (int)$th['plan_weeks']);
    $from = (string)($m['window']['plan_from'] ?? '');
    $from = $from !== '' ? $from : bakery_planning_week_start($D);
    $to = (string)($m['window']['plan_to'] ?? '');
    $to = $to !== '' ? $to : bakery_planning_add_days($from, 7 * $weeks - 1);
    $dates = bakery_planning_date_range($from, $to);
    $upFrom = max($D, $today);
    $upTo = bakery_planning_add_days($D, 7 * $weeks - 1);

    $cache = [];
    $demandOf = static function (string $d) use (&$cache, $core, $today, $horizonEnd): array {
        if (!isset($cache[$d])) {
            $cache[$d] = bakery_planning_demand_for_date($core, $d, $today, $horizonEnd);
        }
        return $cache[$d];
    };

    $own = bakery_planning_driver_own_max($orders, $series, $before, $th);
    $bands = [];
    for ($dow = 1; $dow <= 7; $dow++) {
        $bands[$dow] = bakery_planning_extras_band($orders, $standing, $series, $dow, $before, $th);
    }
    $routed = [];
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if ($d < $from || $d > $to || bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null || ($o['driver_id'] ?? null) === null) {
            continue;
        }
        $routed[$d][(int)$o['driver_id']] = ($routed[$d][(int)$o['driver_id']] ?? 0) + 1;
    }

    $ctx = ['today' => $today, 'D' => $D, 'prices' => $prices, 'standing' => $standing, 'own_max' => $own, 'bands' => $bands, 'meta' => $meta,
        'cap' => (int)($m['max_stops'] ?? 0)];
    $days = [];
    foreach ($dates as $d) {
        $days[] = bakery_planning_plan_day($d, $demandOf($d), $series[$d] ?? [], ['routed' => $routed[$d] ?? []] + $ctx);
    }

    $head = ['books_days' => 0, 'books_pcs' => 0, 'books_money' => null, 'books_unpriced_lines' => 0, 'forecast_days' => 0, 'forecast_pcs' => 0,
        'forecast_money' => null, 'forecast_unpriced_pcs' => 0, 'band_pcs' => 0, 'carry_pcs' => 0, 'from' => null, 'to' => $to];
    foreach ($days as $day) {
        if ($day['basis'] === 'past') {
            continue;
        }
        $head['from'] = $head['from'] ?? $day['date'];
        $head[$day['basis'] === 'committed' ? 'books_days' : 'forecast_days']++;
        $head['carry_pcs'] += (int)$day['carry_pcs'];
        $head['books_pcs'] += $day['books_pcs'];
        if ($day['books_money'] !== null) {
            $head['books_money'] = round(($head['books_money'] ?? 0.0) + $day['books_money'], 2);
        }
        $head['books_unpriced_lines'] += $day['books_unpriced_lines'];
        $head['forecast_pcs'] += $day['forecast_pcs'];
        if ($day['forecast_money'] !== null) {
            $head['forecast_money'] = round(($head['forecast_money'] ?? 0.0) + $day['forecast_money'], 2);
        }
        $head['forecast_unpriced_pcs'] += $day['forecast_unpriced_pcs'];
        $head['band_pcs'] += (int)($day['band'] ?? 0);
    }

    // Orders built through: the last generated date from today to the horizon. Empty orders
    // on those dates feed the standing book's gap.
    $built = null;
    $shellPcs = [];
    foreach (bakery_planning_date_range($today, $horizonEnd) as $d) {
        $s = $series[$d] ?? null;
        if ($s !== null && empty($s['not_generated']) && (int)($s['orders_nc'] ?? 0) > 0) {
            $built = $d;
            $shellPcs[$d] = (int)$demandOf($d)['shell_pcs'];
        }
    }

    return [
        'from' => $from,
        'to' => $to,
        'up_from' => $upFrom,
        'up_to' => $upTo,
        'before' => $before,
        'built_through' => $built,
        'max_stops' => (int)($m['max_stops'] ?? 0),
        'own_max_days' => (int)$th['own_max_dates'],
        'head' => $head,
        'days' => $days,
        'weeks' => bakery_planning_plan_weeks($days, $th),
        'upcoming' => bakery_planning_plan_upcoming($m, $demandOf, $bands, $upFrom, $upTo, $th),
        'book' => bakery_planning_plan_book($standing, $meta, $prices, $series, $bands,
            ['today' => $today, 'horizon_end' => $horizonEnd, 'before' => $before, 'shell_pcs' => $shellPcs], $th),
        'load' => bakery_planning_plan_load($standing, $own, (int)($m['max_stops'] ?? 0)),
    ];
}

/* ---------------- Plan lens renderers ---------------- */

/** "≈" before a forecast number. */
function bakery_planning_plan_approx(string $value): string
{
    return bakery_t('planning_console.plan_approx', ['value' => $value]);
}

function bakery_planning_plan_basis_chip(string $basis): string
{
    static $keys = [
        'past' => 'planning_console.basis_past',
        'committed' => 'planning_console.basis_committed',
        'forecast' => 'planning_console.basis_forecast',
        'mixed' => 'planning_console.basis_mixed',
    ];
    $basis = isset($keys[$basis]) ? $basis : 'forecast';
    $cls = $basis === 'mixed' ? 'forecast' : $basis;
    return '<span class="pc-basis pc-basis--' . $cls . '">' . bakery_planning_h(bakery_t($keys[$basis])) . '</span>';
}

/** Weekday and compact date: "Wed Dec 2", "mié 2 dic". */
function bakery_planning_plan_day_label(string $d): string
{
    $name = bakery_planning_day_name(bakery_planning_dow($d), true);
    if (bakery_planning_is_es()) {
        $name = bakery_planning_lower($name);
    }
    return $name . ' ' . bakery_planning_date_compact($d);
}

function bakery_planning_plan_range_label(string $from, string $to): string
{
    if ($from === $to) {
        return bakery_planning_plan_day_label($from);
    }
    return bakery_t('planning_console.plan_range', ['from' => bakery_planning_plan_day_label($from), 'to' => bakery_planning_plan_day_label($to)]);
}

/** Signed pieces, e.g. "+120 pcs" or "-187 pcs". */
function bakery_planning_plan_signed_pcs(int $n): string
{
    return ($n > 0 ? '+' : '') . bakery_planning_n('pieces', $n);
}

/**
 * A driver chip with a stop count. Above the driver's own max it is marked; the card's flag
 * list says so in words, so the chip does not repeat it.
 */
function bakery_planning_plan_driver_chip(array $m, array $row): string
{
    $h = 'bakery_planning_h';
    $did = (int)$row['driver_id'];
    $label = bakery_t('planning_console.plan_driver_stops', [
        'stops' => bakery_planning_num((int)$row['stops']),
        'driver' => bakery_planning_driver_name($m, $did),
    ]);
    $cls = !empty($row['over_cap']) ? ' pc-plan-over pc-plan-over--cap' : (!empty($row['over']) ? ' pc-plan-over' : '');
    return '<span class="pc-chip' . $cls . '" data-palette="' . bakery_planning_driver_palette($did) . '">' . $h($label) . '</span>';
}

/** Customer drawer link over the plan lens. */
function bakery_planning_plan_drawer_link(array $m, int $cid, string $on, string $text): string
{
    $h = 'bakery_planning_h';
    return '<a data-pc-open-drawer data-customer="' . $cid . '" data-date="' . $h($on) . '" href="'
        . $h(bakery_planning_self_link($m, ['customer_id' => $cid, 'on' => $on])) . '">' . $h($text) . '</a>';
}

function bakery_planning_plan_render_day(array $m, array $day): string
{
    $h = 'bakery_planning_h';
    $d = (string)$day['date'];
    $basis = (string)$day['basis'];
    $classes = ['pc-card', 'pc-plan-day'];
    if ($basis === 'past') {
        $classes[] = 'pc-card--past';
    } elseif ($basis === 'forecast') {
        $classes[] = 'pc-card--forecast';
    }
    if ($day['under_recorded'] || $day['not_recorded']) {
        $classes[] = 'pc-card--hatched';
    }
    if ($day['holiday']) {
        $classes[] = 'pc-card--holiday';
    }
    if ($day['is_today']) {
        $classes[] = 'pc-plan-day--today';
    }
    if ($day['is_focus']) {
        $classes[] = 'pc-plan-day--focus';
    }
    $html = '<li class="' . $h(implode(' ', $classes)) . '">';
    $html .= '<h3 class="pc-plan-day__head"><a href="' . $h(bakery_planning_self_link($m, ['lens' => 'week', 'date' => $d])) . '"'
        . ($day['is_today'] ? ' aria-current="date"' : '') . '>' . $h(bakery_planning_plan_day_label($d))
        . '<span class="pc-vh"> (' . $h(bakery_t('planning_console.open_week')) . ')</span></a> '
        . bakery_planning_plan_basis_chip($basis) . '</h3>';

    $lines = [];
    if ($basis === 'past') {
        if ($day['not_recorded']) {
            $html .= '<span class="pc-big pc-nr">' . $h(bakery_t('planning_console.not_recorded')) . '</span>';
        } else {
            $html .= '<span class="pc-big">' . $h(bakery_planning_n('pieces', (int)$day['books_pcs'])) . '</span>';
            $lines[] = ['', bakery_planning_n('stops', (int)$day['stops'])];
            if ($day['books_money'] !== null) {
                $lines[] = ['', bakery_t('planning_console.plan_money_ordered', ['amount' => bakery_planning_money_short((float)$day['books_money'])])];
            }
            if ((int)$day['stops'] > 0 && $day['closed'] !== null) {
                // Stops with nothing closed in the app read "not recorded", never "0 of N".
                $lines[] = (int)$day['closed'] > 0
                    ? ['pc-muted', bakery_t('planning_console.strip_closed', ['closed' => (int)$day['closed'], 'stops' => (int)$day['stops']])]
                    : ['pc-nr', bakery_t('planning_console.plan_closed_nr')];
            }
        }
    } elseif ($basis === 'committed') {
        $html .= '<span class="pc-big">' . $h(bakery_planning_n('pieces', (int)$day['books_pcs'])) . '</span>';
        $lines[] = ['', bakery_planning_n('stops', (int)$day['stops'])];
        $lines[] = $day['books_money'] !== null
            ? ['', bakery_t('planning_console.plan_money_ordered', ['amount' => bakery_planning_money_short((float)$day['books_money'])])]
            : ['pc-muted', bakery_t('planning_console.plan_money_none')];
        if ((int)$day['books_unpriced_lines'] > 0) {
            $lines[] = ['pc-muted', bakery_planning_t('planning_console.flag_unpriced', ['count' => (int)$day['books_unpriced_lines']])];
        }
        if ((int)$day['forecast_pcs'] > 0) {
            $lines[] = ['pc-approx', bakery_t('planning_console.plan_shell', ['pieces' => bakery_planning_n('pieces', (int)$day['forecast_pcs'])])];
        }
    } else {
        $html .= '<span class="pc-big pc-approx">' . $h(bakery_planning_plan_approx(bakery_planning_n('pieces', (int)$day['forecast_pcs']))) . '</span>';
        $lines[] = ['pc-approx', bakery_planning_plan_approx(bakery_planning_n('stops', (int)$day['stops']))];
        if ($day['forecast_money'] !== null) {
            $lines[] = ['pc-approx', bakery_t('planning_console.plan_money_forecast', ['amount' => bakery_planning_money_short((float)$day['forecast_money'])])];
        } elseif ((int)$day['forecast_pcs'] > 0) {
            $lines[] = ['pc-muted', bakery_t('planning_console.plan_money_none')];
        }
        if ((int)$day['forecast_unpriced_pcs'] > 0) {
            $lines[] = ['pc-muted', bakery_planning_t('planning_console.plan_unpriced', ['count' => bakery_planning_num((int)$day['forecast_unpriced_pcs'])])];
        }
        if ((int)$day['books_pcs'] > 0) {
            $lines[] = ['', bakery_t('planning_console.plan_books_extra', ['pieces' => bakery_planning_n('pieces', (int)$day['books_pcs'])])];
        }
    }
    foreach ($lines as $line) {
        $html .= '<span class="pc-plan-day__line' . ($line[0] !== '' ? ' ' . $line[0] : '') . '">' . $h($line[1]) . '</span>';
    }
    if ($basis === 'forecast' && $day['band'] !== null && (int)$day['band'] > 0) {
        $html .= '<span class="pc-plan-day__line"><span class="pc-band" title="' . $h(bakery_t('planning_console.band_extras_note')) . '">'
            . $h(bakery_planning_t('planning_console.band_extras', ['count' => bakery_planning_num((int)$day['band'])])) . '</span></span>';
    }

    $flags = [];
    if ($basis !== 'past') {
        if ($day['holiday']) {
            $flags[] = ['info', bakery_t('planning_console.holiday_delivery')];
        }
        // Both families can bake on the same holiday: one flag per bake date.
        foreach (array_unique(array_column($day['holiday_bakes'], 'bake_date')) as $bake) {
            $flags[] = ['info', bakery_t('planning_console.plan_flag_holiday_bake', ['date' => bakery_planning_plan_day_label((string)$bake)])];
        }
        if ($day['not_generated']) {
            $flags[] = ['warn', bakery_t('planning_console.flag_not_generated')];
        }
        if ((int)$day['no_driver'] > 0) {
            $flags[] = [$basis === 'committed' ? 'bad' : 'warn', bakery_planning_t('planning_console.flag_unrouted', ['count' => (int)$day['no_driver']])];
        }
        if ((int)$day['removed_open'] > 0) {
            $flags[] = ['bad', bakery_planning_t('planning_console.flag_removed_open', ['count' => (int)$day['removed_open']])];
        }
        if ((int)$day['missing'] > 0) {
            $flags[] = ['warn', bakery_planning_t('planning_console.flag_missing', ['count' => (int)$day['missing']])];
        }
        foreach ($day['drivers'] as $row) {
            if (!empty($row['over_cap'])) {
                $flags[] = ['bad', bakery_t('planning_console.plan_flag_over_cap', [
                    'max' => (int)($m['max_stops'] ?? 0),
                    'stops' => bakery_planning_n('stops', (int)$row['stops']),
                    'driver' => bakery_planning_driver_name($m, (int)$row['driver_id']),
                ])];
            } elseif (!empty($row['over'])) {
                $flags[] = ['warn', bakery_t('planning_console.plan_flag_over', [
                    'max' => (int)$row['own_max'],
                    'stops' => bakery_planning_n('stops', (int)$row['stops']),
                    'driver' => bakery_planning_driver_name($m, (int)$row['driver_id']),
                ])];
            }
        }
    } elseif ($day['under_recorded'] && !$day['not_recorded']) {
        $flags[] = ['nr', bakery_t('planning_console.flag_under_recorded')];
    }
    // Carried copies are never in the day's numbers; they are shown apart.
    if ((int)$day['carry_orders'] > 0) {
        $flags[] = ['carry', bakery_planning_t('planning_console.flag_carry', ['count' => (int)$day['carry_orders']])];
    }
    if ($flags !== []) {
        $html .= '<ul class="pc-plan-flags">';
        foreach ($flags as $f) {
            $html .= '<li class="pc-flag pc-flag--' . $h($f[0]) . '">' . $h($f[1]) . '</li>';
        }
        $html .= '</ul>';
    }
    $top = array_slice($day['drivers'], 0, 3);
    $rest = array_slice($day['drivers'], 3);
    if ($top !== []) {
        $html .= '<ul class="pc-plan-drivers" aria-label="' . $h(bakery_t('planning_console.plan_drivers_label')) . '">';
        foreach ($top as $row) {
            $html .= '<li>' . bakery_planning_plan_driver_chip($m, $row) . '</li>';
        }
        if ($rest !== []) {
            // The chips add up to the day's stops: the drivers past the third are named here.
            $names = [];
            foreach ($rest as $row) {
                $names[] = bakery_t('planning_console.plan_driver_stops', [
                    'stops' => bakery_planning_num((int)$row['stops']),
                    'driver' => bakery_planning_driver_name($m, (int)$row['driver_id']),
                ]);
            }
            $list = implode(', ', $names);
            $html .= '<li><span class="pc-flag pc-flag--more" title="' . $h($list) . '"><span aria-hidden="true">+' . count($rest) . '</span>'
                . '<span class="pc-vh">' . $h($list) . '</span></span></li>';
        }
        $html .= '</ul>';
    }
    return $html . '</li>';
}

function bakery_planning_plan_render_calendar(array $m, array $pm): string
{
    $h = 'bakery_planning_h';
    $head = $pm['head'];
    $html = '<section class="pc-section pc-plan-cal" aria-labelledby="pc-plan-cal-title"><div class="pc-section__head">'
        . '<h2 id="pc-plan-cal-title">' . $h(bakery_t('planning_console.plan_cal_title')) . '</h2>';
    if ($pm['built_through'] !== null) {
        $html .= '<p>' . $h(bakery_t('planning_console.built_through', ['date' => bakery_planning_date_label((string)$pm['built_through'])])) . '</p>';
    }
    $html .= '</div>';

    // The answer first: what is on the books, and what the standing book forecasts after it.
    if ($head['from'] !== null) {
        $html .= '<div class="pc-plan-head">';
        $html .= '<div class="pc-plan-head__item">' . bakery_planning_plan_basis_chip('committed');
        if ((int)$head['books_days'] === 0 && (int)$head['books_pcs'] === 0) {
            // Nothing in these weeks is generated yet: no number, not a zero.
            $html .= '<span class="pc-big pc-muted">' . $h(bakery_t('planning_console.plan_none_yet')) . '</span>';
        } else {
            $html .= '<span class="pc-big">' . $h(bakery_planning_n('pieces', (int)$head['books_pcs'])) . '</span>'
                . '<span class="pc-plan-head__sub">' . $h($head['books_money'] !== null
                    ? bakery_t('planning_console.plan_money_ordered', ['amount' => bakery_planning_money_short((float)$head['books_money'])])
                    : bakery_t('planning_console.plan_money_none')) . '</span>';
            if ((int)$head['books_unpriced_lines'] > 0) {
                $html .= '<span class="pc-plan-head__sub pc-muted">' . $h(bakery_planning_t('planning_console.flag_unpriced', ['count' => (int)$head['books_unpriced_lines']])) . '</span>';
            }
        }
        $html .= '</div>';
        $html .= '<div class="pc-plan-head__item">' . bakery_planning_plan_basis_chip('forecast')
            . '<span class="pc-big pc-approx">' . $h(bakery_planning_plan_approx(bakery_planning_n('pieces', (int)$head['forecast_pcs']))) . '</span>'
            . '<span class="pc-plan-head__sub">' . $h($head['forecast_money'] !== null
                ? bakery_t('planning_console.plan_money_forecast', ['amount' => bakery_planning_money_short((float)$head['forecast_money'])])
                : bakery_t('planning_console.plan_money_none')) . '</span>';
        if ((int)$head['forecast_unpriced_pcs'] > 0) {
            $html .= '<span class="pc-plan-head__sub pc-muted">' . $h(bakery_planning_t('planning_console.plan_unpriced', ['count' => bakery_planning_num((int)$head['forecast_unpriced_pcs'])])) . '</span>';
        }
        $html .= '</div>';
        if ((int)$head['band_pcs'] > 0) {
            $html .= '<div class="pc-plan-head__item"><span class="pc-band" title="' . $h(bakery_t('planning_console.band_extras_note')) . '">'
                . $h(bakery_planning_t('planning_console.band_extras', ['count' => bakery_planning_num((int)$head['band_pcs'])])) . '</span>'
                . '<span class="pc-plan-head__sub pc-muted">' . $h(bakery_t('planning_console.band_extras_note')) . '</span></div>';
        }
        $html .= '</div>';
        $html .= '<p class="pc-plan-note pc-muted">' . $h(bakery_t('planning_console.plan_head_range', [
            'from' => bakery_planning_plan_day_label((string)$head['from']),
            'to' => bakery_planning_plan_day_label((string)$head['to']),
        ])) . '</p>';
    }

    $html .= '<div class="pc-plan-cal__scroll"><ol class="pc-plan-dows" aria-hidden="true">';
    for ($dow = 1; $dow <= 7; $dow++) {
        $html .= '<li>' . $h(bakery_planning_day_name($dow, true)) . '</li>';
    }
    $html .= '</ol>';
    foreach (array_chunk($pm['days'], 7) as $week) {
        $label = bakery_planning_plan_range_label((string)$week[0]['date'], (string)$week[count($week) - 1]['date']);
        $html .= '<ol class="pc-plan-grid" aria-label="' . $h($label) . '">';
        foreach ($week as $day) {
            $html .= bakery_planning_plan_render_day($m, $day);
        }
        $html .= '</ol>';
    }
    $html .= '</div>';
    $html .= bakery_planning_render_links([
        bakery_planning_link_pair('daily_orders', ['date' => $pm['up_from'], 'view' => 'edit']),
        bakery_planning_link_pair('daily_run', ['date' => $pm['up_from']]),
    ]);
    return $html . '</section>';
}

/** Week rows: three separate buckets, each with its own money. */
function bakery_planning_plan_render_weeks(array $m, array $pm): string
{
    $h = 'bakery_planning_h';
    $html = '<section class="pc-section pc-plan-weeks" aria-labelledby="pc-plan-weeks-title"><div class="pc-section__head">'
        . '<h2 id="pc-plan-weeks-title">' . $h(bakery_t('planning_console.plan_weeks_title')) . '</h2>'
        . '<p>' . $h(bakery_t('planning_console.plan_weeks_note')) . '</p></div>';
    $html .= '<div class="pc-table-wrap"><table class="pc-table pc-plan-table"><thead><tr>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_week')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.basis_past')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.basis_committed')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.basis_forecast')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_extras')) . '</th>'
        . '</tr></thead><tbody>';
    $cell = static function (array $parts) use ($h): string {
        $out = '<td>';
        foreach ($parts as $p) {
            $out .= '<span class="pc-plan-cell' . ($p[0] !== '' ? ' ' . $p[0] : '') . '">' . $h($p[1]) . '</span>';
        }
        return $out . '</td>';
    };
    foreach ($pm['weeks'] as $w) {
        // The week lens opens on the first day still ahead in that week, or its Monday.
        $open = ((string)$pm['up_from'] >= (string)$w['from'] && (string)$pm['up_from'] <= (string)$w['to']) ? (string)$pm['up_from'] : (string)$w['from'];
        $html .= '<tr' . ($w['hatched'] ? ' class="is-hatched"' : '') . '><th scope="row"><a href="'
            . $h(bakery_planning_self_link($m, ['lens' => 'week', 'date' => $open]))
            . '">' . $h(bakery_planning_plan_range_label((string)$w['from'], (string)$w['to'])) . '</a></th>';
        // Recorded.
        $parts = [];
        if ($w['past_days'] > 0) {
            if ($w['recorded_days'] === 0) {
                $parts[] = ['pc-nr', bakery_t('planning_console.not_recorded')];
            } else {
                $parts[] = ['', bakery_planning_n('pieces', (int)$w['recorded_pcs'])];
                if ($w['recorded_money'] !== null) {
                    $parts[] = ['pc-muted', bakery_t('planning_console.plan_money_ordered', ['amount' => bakery_planning_money_short((float)$w['recorded_money'])])];
                }
            }
            if ($w['under_days'] > 0) {
                $parts[] = ['pc-muted', bakery_planning_t('planning_console.totals_gap', ['count' => (int)$w['under_days']])];
            }
        }
        $html .= $cell($parts);
        // On the books.
        $parts = [];
        if ($w['books_days'] + $w['forecast_days'] > 0) {
            if ((int)$w['books_pcs'] > 0) {
                $parts[] = ['', bakery_planning_n('pieces', (int)$w['books_pcs'])];
                $parts[] = $w['books_money'] !== null
                    ? ['pc-muted', bakery_t('planning_console.plan_money_ordered', ['amount' => bakery_planning_money_short((float)$w['books_money'])])]
                    : ['pc-muted', bakery_t('planning_console.plan_money_none')];
                if ((int)$w['books_unpriced_lines'] > 0) {
                    $parts[] = ['pc-muted', bakery_planning_t('planning_console.flag_unpriced', ['count' => (int)$w['books_unpriced_lines']])];
                }
            } else {
                $parts[] = ['pc-muted', bakery_t('planning_console.plan_none_yet')];
            }
        }
        $html .= $cell($parts);
        // Forecast.
        $parts = [];
        if ((int)$w['forecast_pcs'] > 0) {
            $parts[] = ['pc-approx', bakery_planning_plan_approx(bakery_planning_n('pieces', (int)$w['forecast_pcs']))];
            if ($w['forecast_money'] !== null) {
                $parts[] = ['pc-muted', bakery_t('planning_console.plan_money_forecast', ['amount' => bakery_planning_money_short((float)$w['forecast_money'])])];
            }
            if ((int)$w['forecast_unpriced_pcs'] > 0) {
                $parts[] = ['pc-muted', bakery_planning_t('planning_console.plan_unpriced', ['count' => bakery_planning_num((int)$w['forecast_unpriced_pcs'])])];
            }
        }
        $html .= $cell($parts);
        $html .= '<td>' . ((int)$w['band_pcs'] > 0 ? '<span class="pc-band">' . $h(bakery_planning_t('planning_console.band_extras', ['count' => bakery_planning_num((int)$w['band_pcs'])])) . '</span>' : '') . '</td>';
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div></section>';
}

function bakery_planning_plan_render_upcoming(array $m, array $pm): string
{
    $h = 'bakery_planning_h';
    $html = '<section class="pc-section pc-plan-up" aria-labelledby="pc-plan-up-title"><div class="pc-section__head">'
        . '<h2 id="pc-plan-up-title">' . $h(bakery_t('planning_console.plan_up_title')) . '</h2>';
    if ($pm['up_from'] <= $pm['up_to']) {
        $html .= '<p>' . $h(bakery_t('planning_console.plan_up_note', [
            'from' => bakery_planning_plan_day_label((string)$pm['up_from']),
            'to' => bakery_planning_plan_day_label((string)$pm['up_to']),
        ])) . '</p>';
    }
    $html .= '</div>';
    if ($pm['upcoming'] === []) {
        return $html . '<p class="pc-muted">' . $h(bakery_t('planning_console.plan_up_none')) . '</p></section>';
    }
    $html .= '<ol class="pc-plan-up__list">';
    foreach ($pm['upcoming'] as $it) {
        $d = (string)$it['date'];
        $kind = (string)$it['kind'];
        $text = '';
        $subs = [];
        $links = [];
        $names = '';
        $band = '';
        switch ($kind) {
            case 'holiday':
                if ($it['basis'] === 'forecast') {
                    $text = bakery_t('planning_console.plan_up_holiday_forecast', ['pieces' => bakery_planning_n('pieces', (int)$it['forecast_pcs'])]);
                    if ($it['builds_on'] !== null) {
                        $subs[] = bakery_t('planning_console.plan_up_builds_on', ['date' => bakery_planning_date_label((string)$it['builds_on'])]);
                    }
                    if ((int)$it['books_pcs'] > 0) {
                        $subs[] = bakery_t('planning_console.plan_books_extra', ['pieces' => bakery_planning_n('pieces', (int)$it['books_pcs'])]);
                    }
                    $links[] = ['planning_console.open_week', bakery_planning_self_link($m, ['lens' => 'week', 'date' => $d])];
                } else {
                    $text = bakery_t('planning_console.plan_up_holiday_books', ['pieces' => bakery_planning_n('pieces', (int)$it['books_pcs'])]);
                    if ((int)$it['forecast_pcs'] > 0) {
                        // Orders with no lines yet: standing used, kept apart from the dated pieces.
                        $subs[] = bakery_t('planning_console.plan_shell', ['pieces' => bakery_planning_n('pieces', (int)$it['forecast_pcs'])]);
                    }
                    $links[] = bakery_planning_link_pair('daily_orders', ['date' => $d, 'view' => 'edit']);
                }
                break;
            case 'holiday_bake':
                // On the books and forecast stay two numbers.
                $books = (int)$it['books_pcs'] + (int)$it['unknown_pcs'];
                $pcsText = $books > 0
                    ? bakery_planning_n('pieces', $books)
                    : bakery_planning_plan_approx(bakery_planning_n('pieces', (int)$it['forecast_pcs']));
                $text = bakery_t('planning_console.plan_up_holiday_bake', [
                    'pieces' => $pcsText,
                    'covers' => bakery_planning_plan_range_label((string)$it['covers'][0], (string)$it['covers'][count($it['covers']) - 1]),
                    'family' => bakery_t($it['family'] === BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR ? 'planning_console.family_sour_flour' : 'planning_console.family_daily'),
                ]);
                if ($books > 0 && (int)$it['forecast_pcs'] > 0) {
                    $subs[] = bakery_t('planning_console.plan_up_bake_forecast', ['pieces' => bakery_planning_n('pieces', (int)$it['forecast_pcs'])]);
                }
                $links[] = ['planning_console.lens_kitchen', bakery_planning_self_link($m, ['lens' => 'kitchen', 'date' => $d])];
                break;
            case 'differs':
                $text = bakery_planning_t('planning_console.plan_up_differs', ['count' => (int)$it['count']]);
                $parts = [];
                if ($it['counts']['missing'] > 0) {
                    $parts[] = bakery_planning_t('planning_console.flag_missing', ['count' => (int)$it['counts']['missing']]);
                }
                if ($it['counts']['empty'] > 0) {
                    $parts[] = bakery_planning_t('planning_console.plan_up_empty', ['count' => (int)$it['counts']['empty']]);
                }
                if ($it['counts']['changed'] > 0) {
                    $parts[] = bakery_planning_t('planning_console.plan_up_changed', ['count' => (int)$it['counts']['changed']]);
                }
                $subs[] = implode(', ', $parts);
                $subs[] = bakery_t('planning_console.plan_up_net', ['pieces' => bakery_planning_plan_signed_pcs((int)$it['net'])]);
                $names = '<details class="pc-plan-up__more"><summary>' . $h(bakery_planning_t('planning_console.plan_up_show', ['count' => count($it['rows'])])) . '</summary><ul>';
                foreach ($it['rows'] as $r) {
                    $names .= '<li>' . bakery_planning_plan_drawer_link($m, (int)$r['customer_id'], $d, bakery_t('planning_console.plan_up_row', [
                        'standing' => bakery_planning_num((int)$r['standing']),
                        'dated' => $r['dated'] === null ? bakery_t('planning_console.plan_up_no_order') : bakery_planning_num((int)$r['dated']),
                        'customer' => (string)$r['name'],
                    ])) . '</li>';
                }
                $names .= '</ul></details>';
                $links[] = bakery_planning_link_pair('daily_orders', ['date' => $d, 'review' => 'differences']);
                break;
            case 'no_driver':
                $text = bakery_planning_t('planning_console.plan_up_no_driver', [
                    'count' => (int)$it['count'],
                    'pieces' => bakery_planning_n('pieces', (int)$it['pcs']),
                    'day' => bakery_planning_day_param((int)$it['dow']),
                ]);
                $names = '<details class="pc-plan-up__more"><summary>' . $h(bakery_planning_t('planning_console.plan_up_show', ['count' => count($it['rows'])])) . '</summary><ul>';
                foreach ($it['rows'] as $r) {
                    $names .= '<li>' . bakery_planning_plan_drawer_link($m, (int)$r['customer_id'], $d, bakery_t('planning_console.plan_up_named_pcs', [
                        'pieces' => bakery_planning_n('pieces', (int)$r['pcs']),
                        'customer' => (string)$r['name'],
                    ])) . '</li>';
                }
                $names .= '</ul></details>';
                $links[] = bakery_planning_link_pair('standing_routes', ['view' => 'stores']);
                break;
            case 'route_empty':
                $text = bakery_planning_t('planning_console.plan_up_route_empty', [
                    'count' => (int)$it['count'],
                    'day' => bakery_planning_day_param((int)$it['dow']),
                ]);
                $names = '<details class="pc-plan-up__more"><summary>' . $h(bakery_planning_t('planning_console.plan_up_show', ['count' => count($it['rows'])])) . '</summary><ul>';
                foreach ($it['rows'] as $r) {
                    $names .= '<li>' . bakery_planning_plan_drawer_link($m, (int)$r['customer_id'], $d, bakery_t('planning_console.plan_up_named_driver', [
                        'driver' => bakery_planning_driver_name($m, (int)$r['driver_id']),
                        'customer' => (string)$r['name'],
                    ])) . '</li>';
                }
                $names .= '</ul></details>';
                $links[] = bakery_planning_link_pair('standing_routes', ['view' => 'stores']);
                break;
            case 'riders':
                $text = bakery_planning_t('planning_console.plan_up_riders', [
                    'count' => (int)$it['count'],
                    'day' => bakery_planning_day_param((int)$it['dow']),
                ]);
                if ($it['band'] !== null && (int)$it['band'] > 0) {
                    $band = '<span class="pc-band" title="' . $h(bakery_t('planning_console.band_extras_note')) . '">'
                        . $h(bakery_planning_t('planning_console.band_extras', ['count' => bakery_planning_num((int)$it['band'])])) . '</span>';
                }
                $names = '<details class="pc-plan-up__more"><summary>' . $h(bakery_planning_t('planning_console.plan_up_show', ['count' => count($it['rows'])])) . '</summary><ul>';
                foreach ($it['rows'] as $r) {
                    $names .= '<li>' . bakery_planning_plan_drawer_link($m, (int)$r['customer_id'], $d, bakery_t('planning_console.plan_rider', [
                        'hits' => (int)$r['hits'],
                        'total' => (int)$it['n'],
                        'pieces' => bakery_planning_n('pieces', (int)$r['pcs']),
                        'customer' => (string)$r['name'],
                    ])) . ($r['booked'] ? ' ' . bakery_planning_plan_basis_chip('committed') : '') . '</li>';
                }
                $names .= '</ul></details>';
                $links[] = ['planning_console.open_week', bakery_planning_self_link($m, ['lens' => 'week', 'date' => $d])];
                break;
            case 'lapsing':
                $text = bakery_planning_t('planning_console.plan_up_lapsing', ['count' => (int)$it['count'], 'days' => (int)$it['days']]);
                $names = '<details class="pc-plan-up__more"><summary>' . $h(bakery_planning_t('planning_console.plan_up_show', ['count' => count($it['rows'])])) . '</summary><ul>';
                foreach ($it['rows'] as $r) {
                    $next = $r['next'];
                    if ($next === null) {
                        $state = bakery_t('planning_console.plan_up_next_standing_none');
                    } elseif ($next['state'] === 'missing' || $next['state'] === 'empty') {
                        $state = bakery_t($next['state'] === 'missing' ? 'planning_console.plan_up_lapse_missing' : 'planning_console.plan_up_lapse_empty',
                            ['pieces' => bakery_planning_n('pieces', (int)$next['standing_pcs'])]);
                    } else {
                        $pcs = bakery_planning_n('pieces', (int)$next['pcs']);
                        $state = bakery_t('planning_console.plan_up_lapse_pcs', ['pieces' => $next['state'] === 'forecast' ? bakery_planning_plan_approx($pcs) : $pcs]);
                    }
                    $names .= '<li>' . bakery_planning_plan_drawer_link($m, (int)$r['customer_id'], (string)($next['date'] ?? $d), bakery_planning_insight_text($r['key'], $r['params']))
                        . '<span class="pc-plan-up__rowsub">' . $h($state) . '</span></li>';
                }
                $names .= '</ul></details>';
                if ((int)$it['no_order'] > 0) {
                    $links[] = bakery_planning_link_pair('daily_orders', ['date' => $d, 'review' => 'differences']);
                }
                $links[] = ['planning_console.open_week', bakery_planning_self_link($m, ['lens' => 'week', 'date' => $d])];
                break;
            case 'new':
                $text = bakery_t('planning_console.plan_up_new', [
                    'date' => bakery_planning_date_label((string)$it['first']),
                    'customer' => (string)(($m['core']['customers'][(int)$it['customer_id']]['name'] ?? null) ?? ('#' . (int)$it['customer_id'])),
                ]);
                $subs[] = $it['next'] !== null
                    ? bakery_t('planning_console.plan_up_next', [
                        'pieces' => $it['next']['basis'] === 'forecast'
                            ? bakery_planning_plan_approx(bakery_planning_n('pieces', (int)$it['next']['pcs']))
                            : bakery_planning_n('pieces', (int)$it['next']['pcs']),
                        'date' => bakery_planning_date_label((string)$it['next']['date']),
                    ])
                    : bakery_t('planning_console.plan_up_next_none');
                $links[] = bakery_planning_link_pair('hub', ['customer_id' => (int)$it['customer_id'], 'date' => $d]);
                break;
        }
        $html .= '<li class="pc-plan-up__item pc-plan-up__item--' . $h($kind) . '">'
            . '<p class="pc-plan-up__head"><span class="pc-plan-up__date">' . $h(bakery_planning_plan_day_label($d)) . '</span> '
            . bakery_planning_plan_basis_chip((string)$it['basis']) . '</p>';
        if ($kind === 'new') {
            $on = $it['next']['date'] ?? $d;
            $html .= '<p class="pc-plan-up__text">' . bakery_planning_plan_drawer_link($m, (int)$it['customer_id'], (string)$on, $text) . '</p>';
        } else {
            $html .= '<p class="pc-plan-up__text">' . $h($text) . ($band !== '' ? ' ' . $band : '') . '</p>';
        }
        foreach ($subs as $s) {
            if ($s !== '') {
                $html .= '<p class="pc-plan-up__sub">' . $h($s) . '</p>';
            }
        }
        $html .= $names . bakery_planning_render_links($links) . '</li>';
    }
    return $html . '</ol></section>';
}

function bakery_planning_plan_render_book(array $m, array $pm): string
{
    $h = 'bakery_planning_h';
    $book = $pm['book'];
    $lines = $book['lines'];
    $relKeys = [
        'firm' => 'planning_console.reliability_firm',
        'usually' => 'planning_console.reliability_usual',
        'extras' => 'planning_console.reliability_extras',
    ];
    $html = '<section class="pc-section pc-plan-book" aria-labelledby="pc-plan-book-title"><div class="pc-section__head">'
        . '<h2 id="pc-plan-book-title">' . $h(bakery_t('planning_console.plan_book_title')) . '</h2>'
        . '<p>' . $h(bakery_t('planning_console.plan_book_note')) . '</p></div>';
    $html .= '<div class="pc-table-wrap"><table class="pc-table pc-plan-table"><thead><tr>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_day')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_customers')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_stops')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_pieces')) . '</th>';
    foreach ($lines as $line) {
        $html .= '<th scope="col">' . $h($line === '' ? bakery_t('planning_console.plan_line_none') : $line) . '</th>';
    }
    $html .= '<th scope="col">' . $h(bakery_t('planning_console.plan_col_money')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_no_route')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_route_empty')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_next')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_gap')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_extras')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_reliability')) . '</th>'
        . '</tr></thead><tbody>';
    $moneyCell = static function (?float $money, int $unpriced) use ($h): string {
        $out = '<td>';
        $out .= $money !== null
            ? '<span class="pc-plan-cell pc-approx">' . $h(bakery_planning_plan_approx(bakery_planning_money_short($money))) . '</span>'
            : '<span class="pc-plan-cell pc-muted">' . $h(bakery_t('planning_console.plan_money_none')) . '</span>';
        if ($unpriced > 0) {
            $out .= '<span class="pc-plan-cell pc-muted">' . $h(bakery_planning_t('planning_console.plan_unpriced', ['count' => bakery_planning_num($unpriced)])) . '</span>';
        }
        return $out . '</td>';
    };
    foreach ($book['rows'] as $dow => $r) {
        $html .= '<tr><th scope="row"><a href="' . $h(bakery_planning_link('som', ['day' => (int)$dow])) . '">' . $h(bakery_planning_day_name((int)$dow)) . '</a></th>'
            . '<td>' . $h(bakery_planning_num((int)$r['customers'])) . '</td>'
            . '<td>' . $h(bakery_planning_num((int)$r['stops'])) . '</td>'
            . '<td><b>' . $h(bakery_planning_num((int)$r['pcs'])) . '</b></td>';
        foreach ($lines as $line) {
            $q = (int)($r['by_line'][$line] ?? 0);
            $html .= '<td>' . ($q > 0 ? $h(bakery_planning_num($q)) : '') . '</td>';
        }
        $html .= $moneyCell($r['money'], (int)$r['unpriced_pcs']);
        $html .= '<td>' . ((int)$r['no_route_pcs'] > 0 ? '<span class="pc-flag pc-flag--warn">' . $h(bakery_planning_num((int)$r['no_route_pcs'])) . '</span>' : '') . '</td>';
        $html .= '<td>' . ((int)$r['route_empty'] > 0 ? $h(bakery_planning_num((int)$r['route_empty'])) : '') . '</td>';
        if ($r['next_date'] !== null) {
            $html .= '<td><a href="' . $h(bakery_planning_self_link($m, ['lens' => 'week', 'date' => (string)$r['next_date']])) . '">'
                . $h(bakery_t('planning_console.plan_next_copy', [
                    'pieces' => bakery_planning_n('pieces', (int)$r['next_pcs']),
                    'date' => bakery_planning_date_compact((string)$r['next_date']),
                ])) . '</a>'
                . ((int)($r['next_shell_pcs'] ?? 0) > 0 ? ' <span class="pc-approx pc-muted">' . $h(bakery_t('planning_console.plan_shell', ['pieces' => bakery_planning_n('pieces', (int)$r['next_shell_pcs'])])) . '</span>' : '')
                . '</td>'
                . '<td>' . $h(bakery_planning_plan_signed_pcs((int)$r['gap'])) . '</td>';
        } elseif (!empty($r['next_known'])) {
            $html .= '<td class="pc-muted">' . $h(bakery_t('planning_console.flag_not_generated')) . '</td><td></td>';
        } else {
            $html .= '<td></td><td></td>';
        }
        $html .= '<td>' . ($r['band'] !== null && (int)$r['band'] > 0
            ? '<span class="pc-band">' . $h(bakery_planning_t('planning_console.band_extras', ['count' => bakery_planning_num((int)$r['band'])])) . '</span>' : '') . '</td>';
        $word = $r['reliability'];
        $html .= '<td>' . $h(bakery_t($word !== null && isset($relKeys[$word]) ? $relKeys[$word] : 'planning_console.reliability_thin'));
        if ($r['wape'] !== null) {
            $html .= ' <span class="pc-muted">' . $h(bakery_t('planning_console.plan_wape', ['pct' => (int)round((float)$r['wape'] * 100)])) . '</span>';
        }
        $html .= '</td></tr>';
    }
    $t = $book['total'];
    $html .= '</tbody><tfoot><tr><th scope="row">' . $h(bakery_t('planning_console.plan_col_week')) . '</th>'
        . '<td>' . $h(bakery_planning_num((int)$t['customers'])) . '</td>'
        . '<td>' . $h(bakery_planning_num((int)$t['stops'])) . '</td>'
        . '<td>' . $h(bakery_planning_num((int)$t['pcs'])) . '</td>';
    foreach ($lines as $line) {
        $html .= '<td>' . $h(bakery_planning_num((int)($t['by_line'][$line] ?? 0))) . '</td>';
    }
    $html .= $moneyCell($t['money'], (int)$t['unpriced_pcs'])
        . '<td>' . ((int)$t['no_route_pcs'] > 0 ? $h(bakery_planning_num((int)$t['no_route_pcs'])) : '') . '</td>'
        . '<td>' . ((int)$t['route_empty'] > 0 ? $h(bakery_planning_num((int)$t['route_empty'])) : '') . '</td>'
        . '<td></td><td></td><td></td><td></td></tr></tfoot></table></div>';
    $html .= bakery_planning_render_links([
        bakery_planning_link_pair('som', []),
        bakery_planning_link_pair('standing_routes', ['view' => 'stores']),
    ]);
    return $html . '</section>';
}

function bakery_planning_plan_render_load(array $m, array $pm): string
{
    $h = 'bakery_planning_h';
    $load = $pm['load'];
    $html = '<section class="pc-section pc-plan-load" aria-labelledby="pc-plan-load-title"><div class="pc-section__head">'
        . '<h2 id="pc-plan-load-title">' . $h(bakery_t('planning_console.plan_load_title')) . '</h2>'
        . '<p>' . $h(bakery_t('planning_console.plan_load_note', ['days' => (int)$pm['own_max_days']])) . '</p></div>';
    $html .= '<div class="pc-table-wrap"><table class="pc-table pc-plan-table"><thead><tr>'
        . '<th scope="col">' . $h(bakery_t('planning_console.plan_col_driver')) . '</th>';
    for ($dow = 1; $dow <= 7; $dow++) {
        $html .= '<th scope="col">' . $h(bakery_planning_day_name($dow, true)) . '</th>';
    }
    $html .= '<th scope="col">' . $h(bakery_t('planning_console.plan_col_own_max')) . '</th></tr></thead><tbody>';
    foreach ($load['drivers'] as $row) {
        $did = (int)$row['driver_id'];
        $html .= '<tr><th scope="row"><span class="pc-chip" data-palette="' . bakery_planning_driver_palette($did) . '">'
            . $h(bakery_planning_driver_name($m, $did)) . '</span></th>';
        for ($dow = 1; $dow <= 7; $dow++) {
            $stops = (int)$row['stops'][$dow];
            $only = (int)$row['route_only'][$dow];
            $over = in_array($dow, $row['over'], true);
            $overCap = in_array($dow, $row['over_cap'] ?? [], true);
            $html .= '<td' . ($overCap ? ' class="pc-plan-over pc-plan-over--cap"' : ($over ? ' class="pc-plan-over"' : '')) . '>';
            if ($stops > 0) {
                $html .= '<b>' . $h(bakery_planning_num($stops)) . '</b>';
                if ($overCap) {
                    $html .= '<span class="pc-vh"> (' . $h(bakery_t('planning_console.over_max_stops', ['max' => (int)$pm['max_stops']])) . ')</span>';
                } elseif ($over) {
                    $html .= '<span class="pc-vh"> (' . $h(bakery_t('planning_console.over_own_max', ['max' => (int)$row['own_max']])) . ')</span>';
                }
            }
            if ($only > 0) {
                $html .= ' <span class="pc-plan-cell pc-muted">' . $h(bakery_planning_t('planning_console.plan_route_only', ['count' => $only])) . '</span>';
            }
            $html .= '</td>';
        }
        $html .= $row['own_max'] !== null
            ? '<td>' . $h(bakery_planning_num((int)$row['own_max'])) . '</td>'
            : '<td class="pc-nr">' . $h(bakery_t('planning_console.not_recorded')) . '</td>';
        $html .= '</tr>';
    }
    if (array_sum($load['no_driver']) > 0) {
        $html .= '<tr><th scope="row">' . bakery_planning_driver_chip(null, null) . '</th>';
        for ($dow = 1; $dow <= 7; $dow++) {
            $n = (int)$load['no_driver'][$dow];
            $html .= '<td>' . ($n > 0 ? '<span class="pc-flag pc-flag--warn">' . $h(bakery_planning_num($n)) . '</span>' : '') . '</td>';
        }
        $html .= '<td></td></tr>';
    }
    $html .= '</tbody></table></div>';
    if ((int)$pm['max_stops'] > 0) {
        $html .= '<p class="pc-plan-note pc-muted">' . $h(bakery_t('planning_console.plan_load_cap', ['stops' => bakery_planning_n('stops', (int)$pm['max_stops'])])) . '</p>';
    }
    $html .= bakery_planning_render_links([
        bakery_planning_link_pair('standing_routes', ['view' => 'stores']),
        bakery_planning_link_pair('driver_assignment', ['date' => $pm['up_from']]),
    ]);
    return $html . '</section>';
}

/** The plan lens body: calendar, week rows, coming up, standing book, driver load. */
function bakery_planning_render_lens_plan(array $m, array $ctx = []): string
{
    $pm = bakery_planning_plan_model($m);
    return '<div class="pc-plan">'
        . bakery_planning_render_gaps($m)
        . bakery_planning_render_generation_week($m)
        . bakery_planning_render_quality_lists($m)
        . bakery_planning_plan_render_calendar($m, $pm)
        . bakery_planning_plan_render_weeks($m, $pm)
        . bakery_planning_plan_render_upcoming($m, $pm)
        . bakery_planning_plan_render_book($m, $pm)
        . bakery_planning_plan_render_load($m, $pm)
        . '</div>';
}

