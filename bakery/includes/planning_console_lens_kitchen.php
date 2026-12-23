<?php
/**
 * Planning Console, part 15 of 16: 4.9 Kitchen lens.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.9 Kitchen lens
 * --------------------------------------------------------------------- */

/* ------------------------------------------------------------------------
 * 8.k Kitchen lens: what the orders say to bake, per bake run.
 * A pure model (numbers only) and its renderers. Everything comes from $m:
 * no queries, no globals. Committed pieces and forecast pieces stay two
 * numbers; carried copies stay out of every total and are shown apart.
 * --------------------------------------------------------------------- */

/**
 * One date's pieces as two sides that are never added together. Dated lines are on the books.
 * Standing is the forecast side: after the horizon, and on any date for an empty order (no
 * lines yet), because nothing is on the books for it until generation adds the lines.
 *
 * @return array{book:int,forecast:int}
 */
function bakery_planning_kitchen_split(array $dm): array
{
    return ['book' => (int)($dm['dated_pcs'] ?? 0), 'forecast' => (int)($dm['forecast_pcs'] ?? 0)];
}

/**
 * Per product, the same two sides for one date. $family null keeps every family.
 *
 * @return array<int,array{book:int,forecast:int}>
 */
function bakery_planning_kitchen_product_split(array $dm, ?string $family, array $meta): array
{
    $daily = defined('BAKERY_PRODUCTION_CADENCE_DAILY') ? BAKERY_PRODUCTION_CADENCE_DAILY : 'daily';
    $out = [];
    $add = static function (int $pid, int $q, string $side) use (&$out, $family, $meta, $daily): void {
        if ($q <= 0) {
            return;
        }
        if ($family !== null && (string)($meta[$pid]['family'] ?? $daily) !== $family) {
            return;
        }
        if (!isset($out[$pid])) {
            $out[$pid] = ['book' => 0, 'forecast' => 0];
        }
        $out[$pid][$side] += $q;
    };
    foreach ($dm['dated_products'] ?? [] as $pid => $q) {
        $add((int)$pid, (int)$q, 'book');
    }
    foreach ($dm['forecast_products'] ?? [] as $pid => $q) {
        $add((int)$pid, (int)$q, 'forecast');
    }
    return $out;
}

/**
 * Line, dough and product groups in the bakery's line order, each with both sides.
 *
 * @param array<int,array{book:int,forecast:int}> $split
 * @return list<array{line:string,book:int,forecast:int,doughs:list<array{dough:string,book:int,forecast:int,products:list<array{id:int,name:string,book:int,forecast:int}>}>}>
 */
function bakery_planning_kitchen_group(array $split, array $meta): array
{
    $sum = [];
    foreach ($split as $pid => $s) {
        $sum[(int)$pid] = (int)$s['book'] + (int)$s['forecast'];
    }
    $out = [];
    foreach (bakery_planning_group_products($sum, $meta) as $g) {
        $line = ['line' => (string)$g['line'], 'book' => 0, 'forecast' => 0, 'doughs' => []];
        foreach ($g['doughs'] as $dg) {
            $dough = ['dough' => (string)$dg['dough'], 'book' => 0, 'forecast' => 0, 'products' => []];
            foreach ($dg['products'] as $p) {
                $pid = (int)$p['id'];
                $b = (int)($split[$pid]['book'] ?? 0);
                $f = (int)($split[$pid]['forecast'] ?? 0);
                $dough['products'][] = ['id' => $pid, 'name' => (string)$p['name'], 'book' => $b, 'forecast' => $f];
                $dough['book'] += $b;
                $dough['forecast'] += $f;
            }
            $line['book'] += $dough['book'];
            $line['forecast'] += $dough['forecast'];
            $line['doughs'][] = $dough;
        }
        $out[] = $line;
    }
    return $out;
}

/**
 * The chip for a figure shown as its two sides. Both sides: part forecast. Only the forecast
 * side: forecast. Only pieces on the books on a forecast date (a hand order past the
 * generated dates): on the books. Otherwise the date's own basis.
 */
function bakery_planning_kitchen_side_basis(string $basis, int $book, int $forecast): string
{
    if ($forecast > 0) {
        return $book > 0 ? 'mixed' : 'forecast';
    }
    if ($book > 0 && $basis === 'forecast') {
        return 'committed';
    }
    return $basis;
}

/** A share of a whole as a .pc-meter data-w step (0..100 by 5). */
function bakery_planning_kitchen_step(int $part, int $whole): int
{
    if ($whole <= 0 || $part <= 0) {
        return 0;
    }
    return (int)max(0, min(100, round($part / $whole * 20) * 5));
}

/**
 * The kitchen lens in numbers. Bake runs for bake dates D..D+6 (both families, from the
 * cadence), the delivery days they cover with what the kitchen recorded, and a product by
 * day table for delivery dates D..D+6. Pure: reads only $m.
 *
 * @return array{D:string,today:string,bake_from:string,bake_to:string,built_through:?string,
 *   list:array,runs:list<array>,days:array<string,array>,table:array}
 */
function bakery_planning_kitchen_model(array $m): array
{
    $th = $m['th'] ?? bakery_planning_thresholds();
    $today = (string)$m['today'];
    $D = (string)($m['req']['date'] ?? $today);
    $horizonEnd = (string)($m['horizon_end'] ?? $today);
    $bakeDays = max(1, (int)($th['kitchen_bake_days'] ?? 7));
    $bakeTo = bakery_planning_add_days($D, $bakeDays - 1);
    $meta = $m['lens_data']['products'] ?? [];
    $records = $m['lens_data']['kitchen_records'] ?? [];
    $core = $m['core'] ?? [];
    $daily = defined('BAKERY_PRODUCTION_CADENCE_DAILY') ? BAKERY_PRODUCTION_CADENCE_DAILY : 'daily';

    // One demand pass for every date shown: the table (D..D+6) and the run covers (a Friday
    // run on D+6 reaches Monday, three days on).
    $demand = bakery_planning_demand_dates($m, bakery_planning_date_range($D, bakery_planning_add_days($bakeTo, 3)));
    $runsRaw = bakery_planning_kitchen_runs($m, $D, $bakeTo, $demand);

    // Likely extras per weekday, from clean past days only. A band, never added.
    $bands = [];
    $before = bakery_planning_history_before($m);
    $bandFor = static function (string $d) use (&$bands, $core, $before, $th): ?array {
        $dow = bakery_planning_dow($d);
        if (!array_key_exists($dow, $bands)) {
            $b = bakery_planning_extras_band($core['orders'] ?? [], $core['standing'] ?? [], $core['series'] ?? [], $dow, $before, $th);
            $bands[$dow] = ($b['pcs'] !== null && (int)$b['pcs'] > 0) ? ['pcs' => (int)$b['pcs'], 'n' => (int)$b['n']] : null;
        }
        return $bands[$dow];
    };

    // A recorded sum that is not above 0 (only negative adjustments) is not a count: it reads
    // as not recorded, never as 0.
    $intOrNull = static function ($v): ?int {
        return ($v === null || $v === '' || (int)$v <= 0) ? null : (int)$v;
    };
    $dates = [];
    foreach ($demand as $d => $dm) {
        $d = (string)$d;
        $split = bakery_planning_kitchen_split($dm);
        $rec = $records[$d] ?? [];
        $dates[$d] = [
            'basis' => (string)$dm['basis'],
            'book' => $split['book'],
            'forecast' => $split['forecast'],
            'chip' => bakery_planning_kitchen_side_basis((string)$dm['basis'], $split['book'], $split['forecast']),
            'holiday' => bakery_planning_is_holiday($d),
            'carry_orders' => (int)($dm['carry_orders'] ?? 0),
            'carry_pcs' => (int)($dm['carry_pcs'] ?? 0),
            'missing' => (int)($dm['missing'] ?? 0),
            'missing_pcs' => (int)($dm['missing_pcs'] ?? 0),
            'removed_open' => (int)($dm['removed_open'] ?? 0),
            'removed_pcs' => (int)($dm['removed_pcs'] ?? 0),
            'unrouted' => (int)($dm['unrouted'] ?? 0),
            'unrouted_pcs' => (int)($dm['unrouted_pcs'] ?? 0),
            'shell' => (int)($dm['shell'] ?? 0),
            'shell_pcs' => (int)($dm['shell_pcs'] ?? 0),
            'band' => (string)$dm['basis'] === 'forecast' ? $bandFor($d) : null,
            // Null means nothing recorded: never read as 0.
            'record' => [
                'committed_at' => isset($rec['committed_at']) && (string)$rec['committed_at'] !== '' ? (string)$rec['committed_at'] : null,
                'made' => $intOrNull($rec['made'] ?? null),
                'counted' => $intOrNull($rec['counted'] ?? null),
                'loaded' => $intOrNull($rec['loaded'] ?? null),
            ],
        ];
    }

    // The band counts every line, so a run card shows it only on the daily run (every delivery
    // date has exactly one); the delivery days table shows it for each forecast date.
    $runs = [];
    $covered = [];
    foreach ($runsRaw as $r) {
        $family = (string)$r['family'];
        $split = [];
        $days = [];
        $book = 0;
        $fc = 0;
        $actDate = null;
        $bookPastOnly = true;
        foreach ($r['covers'] as $d) {
            $d = (string)$d;
            $covered[$d] = true;
            $b = 0;
            $f = 0;
            foreach (bakery_planning_kitchen_product_split($demand[$d], $family, $meta) as $pid => $s) {
                if (!isset($split[$pid])) {
                    $split[$pid] = ['book' => 0, 'forecast' => 0];
                }
                $split[$pid]['book'] += $s['book'];
                $split[$pid]['forecast'] += $s['forecast'];
                $b += $s['book'];
                $f += $s['forecast'];
            }
            $days[$d] = [
                'book' => $b,
                'forecast' => $f,
                'basis' => (string)$demand[$d]['basis'],
                'chip' => bakery_planning_kitchen_side_basis((string)$demand[$d]['basis'], $b, $f),
                'holiday' => $dates[$d]['holiday'],
                'band' => $family === $daily ? $dates[$d]['band'] : null,
            ];
            if ($b > 0 && (string)$demand[$d]['basis'] !== 'past') {
                $bookPastOnly = false;
            }
            $book += $b;
            $fc += $f;
            if ($actDate === null && $dates[$d]['unrouted'] + $dates[$d]['removed_open'] > 0) {
                $actDate = $d;
            }
        }
        $total = $book + $fc;
        $lines = [];
        $doughs = [];
        $products = [];
        foreach (bakery_planning_kitchen_group($split, $meta) as $g) {
            $lines[] = [
                'line' => $g['line'],
                'book' => $g['book'],
                'forecast' => $g['forecast'],
                'share' => bakery_planning_kitchen_step($g['book'] + $g['forecast'], $total),
            ];
            foreach ($g['doughs'] as $dg) {
                $doughs[] = ['line' => $g['line'], 'dough' => $dg['dough'], 'book' => $dg['book'], 'forecast' => $dg['forecast']];
                foreach ($dg['products'] as $p) {
                    $products[] = $p + ['line' => $g['line'], 'dough' => $dg['dough']];
                }
            }
        }
        $runs[] = [
            'bake_date' => (string)$r['bake_date'],
            'family' => $family,
            'covers' => array_values(array_map('strval', $r['covers'])),
            'holiday_bake' => !empty($r['holiday_bake']),
            'basis' => (string)$r['basis'],
            // The chip for the pieces on the books: recorded only when every such day is past.
            // kitchen_runs calls a run over past and committed days "mixed"; that is no forecast.
            'book_basis' => ($book > 0 ? $bookPastOnly : (string)$r['basis'] === 'past') ? 'past' : 'committed',
            'book_pcs' => $book,
            'forecast_pcs' => $fc,
            'unrouted_pcs' => (int)$r['unrouted_pcs'],
            'shell_pcs' => (int)$r['shell_pcs'],
            'unrouted_date' => $actDate,
            'days' => $days,
            'lines' => $lines,
            'doughs' => $doughs,
            'products' => $products,
        ];
    }
    ksort($covered);
    $days = [];
    foreach (array_keys($covered) as $d) {
        $days[(string)$d] = $dates[(string)$d];
    }

    // Product x delivery day, D..D+6. Carries never enter a cell; they get their own row.
    $tableDates = bakery_planning_date_range($D, $bakeTo);
    $zero = ['book' => 0, 'forecast' => 0];
    $byPid = [];
    $cols = [];
    foreach ($tableDates as $d) {
        $cols[$d] = [
            'basis' => $dates[$d]['basis'],
            'holiday' => $dates[$d]['holiday'],
            'carry_pcs' => $dates[$d]['carry_pcs'],
            'cell' => $zero,
        ];
        foreach (bakery_planning_kitchen_product_split($demand[$d], null, $meta) as $pid => $s) {
            $byPid[$pid][$d] = $s;
        }
    }
    $sum = [];
    foreach ($byPid as $pid => $byDate) {
        $sum[$pid] = 0;
        foreach ($byDate as $s) {
            $sum[$pid] += $s['book'] + $s['forecast'];
        }
    }
    $addCell = static function (array $a, array $b): array {
        return ['book' => $a['book'] + $b['book'], 'forecast' => $a['forecast'] + $b['forecast']];
    };
    $emptyCells = array_fill_keys($tableDates, $zero);
    $tLines = [];
    $grand = $zero;
    foreach (bakery_planning_group_products($sum, $meta) as $g) {
        $line = ['line' => (string)$g['line'], 'cells' => $emptyCells, 'total' => $zero, 'doughs' => []];
        foreach ($g['doughs'] as $dg) {
            $dough = ['dough' => (string)$dg['dough'], 'cells' => $emptyCells, 'total' => $zero, 'products' => []];
            foreach ($dg['products'] as $p) {
                $pid = (int)$p['id'];
                $row = ['id' => $pid, 'name' => (string)$p['name'], 'cells' => $emptyCells, 'total' => $zero];
                foreach ($tableDates as $d) {
                    $c = $byPid[$pid][$d] ?? $zero;
                    $row['cells'][$d] = $c;
                    $row['total'] = $addCell($row['total'], $c);
                    $dough['cells'][$d] = $addCell($dough['cells'][$d], $c);
                    $line['cells'][$d] = $addCell($line['cells'][$d], $c);
                    $cols[$d]['cell'] = $addCell($cols[$d]['cell'], $c);
                }
                $dough['total'] = $addCell($dough['total'], $row['total']);
                $dough['products'][] = $row;
            }
            $line['total'] = $addCell($line['total'], $dough['total']);
            $line['doughs'][] = $dough;
        }
        $grand = $addCell($grand, $line['total']);
        $tLines[] = $line;
    }
    $carryTotal = 0;
    foreach ($cols as $d => $c) {
        $carryTotal += $c['carry_pcs'];
        $cols[$d]['chip'] = bakery_planning_kitchen_side_basis($c['basis'], $c['cell']['book'], $c['cell']['forecast']);
    }

    // The last horizon date generation has filled.
    $built = null;
    foreach ($core['series'] ?? [] as $d => $agg) {
        $d = (string)$d;
        if ($d >= $today && $d <= $horizonEnd && (int)($agg['orders_nc'] ?? 0) > 0 && empty($agg['not_generated'])
            && ($built === null || $d > $built)) {
            $built = $d;
        }
    }

    return [
        'D' => $D,
        'today' => $today,
        'bake_from' => $D,
        'bake_to' => $bakeTo,
        'built_through' => $built,
        'list' => bakery_planning_kitchen_list_model($m, $demand, $runsRaw),
        'runs' => $runs,
        'days' => $days,
        'table' => [
            'dates' => $tableDates,
            'cols' => $cols,
            'lines' => $tLines,
            'total' => $grand,
            'carry_total' => $carryTotal,
        ],
    ];
}

/**
 * Pieces in the kitchen's own unit, the way Production Center reads a kitchen list: gallons
 * of dough, trays or barras. Null when the product has no yield, counts in pieces, or one
 * piece is one unit. Mirrors
 * bakery_pack_to_pieces, without its dough-type fallback (no query here).
 *
 * @param array{unit:string,per_input:?float,trays_per_gallon:?float,per_tray:?int}|null $yield
 * @return array{qty:float,unit:string}|null
 */
function bakery_planning_batch_units(int $pcs, ?array $yield): ?array
{
    if ($yield === null || $pcs < 0) {
        return null;
    }
    $unit = strtolower(trim((string)($yield['unit'] ?? '')));
    $perInput = (float)($yield['per_input'] ?? 0);
    $tpg = (float)($yield['trays_per_gallon'] ?? 0);
    $perTray = (float)($yield['per_tray'] ?? 0);
    $per = 0.0;
    if ($unit === 'gallon') {
        if ($perInput > 0 && $tpg <= 0) {
            $per = $perInput;
        } elseif ($tpg > 0) {
            $per = $tpg * ($perTray > 0 ? $perTray : 20.0);
        }
    } elseif ($unit === 'tray') {
        $per = $perInput > 0 ? $perInput : ($perTray > 0 ? $perTray : 20.0);
    } elseif ($unit === 'barra') {
        $per = $perInput > 0 ? $perInput : 1.0;
    }
    // One piece per unit (barras) says nothing the piece count does not.
    if ($per <= 0 || abs($per - 1.0) < 0.000001) {
        return null;
    }
    return ['qty' => $pcs / $per, 'unit' => $unit];
}

/**
 * Batch units summed over [product_id => pieces] when every product with pieces has the same
 * unit (a dough's gallons), else null.
 *
 * @return array{qty:float,unit:string}|null
 */
function bakery_planning_batch_units_sum(array $pcsByPid, array $meta): ?array
{
    $unit = null;
    $qty = 0.0;
    foreach ($pcsByPid as $pid => $pcs) {
        if ((int)$pcs <= 0) {
            continue;
        }
        $u = bakery_planning_batch_units((int)$pcs, $meta[(int)$pid]['yield'] ?? null);
        if ($u === null || ($unit !== null && $u['unit'] !== $unit)) {
            return null;
        }
        $unit = $u['unit'];
        $qty += $u['qty'];
    }
    return $unit === null ? null : ['qty' => $qty, 'unit' => $unit];
}

/**
 * How far a kitchen list quantity goes against the orders, one delivery date at a time from
 * the first. through: the last date it fully covers, days with no orders included (null when
 * the first date is already short); short: the date it runs short on; past: it covers every
 * date given; none: no orders on any date given.
 *
 * @param array<string,int> $needs [Y-m-d] => pieces, in date order
 * @return array{through:?string,short:?string,past:bool,none:bool}
 */
function bakery_planning_kitchen_lasts(int $list, array $needs): array
{
    $left = max(0, $list);
    $through = null;
    $total = 0;
    foreach ($needs as $d => $n) {
        $n = max(0, (int)$n);
        $total += $n;
        if ($n > $left) {
            return ['through' => $through, 'short' => (string)$d, 'past' => false, 'none' => false];
        }
        $left -= $n;
        $through = (string)$d;
        if ($left === 0 && $n > 0) {
            // Used up exactly: the days after are not covered, even with no orders yet.
            return ['through' => $through, 'short' => null, 'past' => false, 'none' => false];
        }
    }
    if ($total === 0) {
        return ['through' => null, 'short' => null, 'past' => false, 'none' => true];
    }
    return ['through' => $through, 'short' => null, 'past' => $left > 0, 'none' => false];
}

/**
 * Orders against the kitchen list for the runs baked on D. Per product: what the orders say
 * for the run's delivery days (on the books and forecast apart), the next kitchen_ahead_days
 * delivery days for products made ahead, the kitchen list (Production Center targets; a
 * product with no row is not on the list, never 0), list minus orders, and how far the list
 * lasts. A Sour Flour run shows only when something of it is on the list: Sour Flour bakes to
 * its orders, Pan Dulce to Laura's list (owner, 2026-12-03). Pure: reads only $m.
 *
 * @param array<string,array> $demand bakery_planning_demand_for_date per date, D..D+9
 * @param list<array> $runsRaw bakery_planning_kitchen_runs
 * @return array{bake_date:string,ahead_days:int,lasts_days:int,runs_on_d:int,runs:list<array>}
 */
function bakery_planning_kitchen_list_model(array $m, array $demand, array $runsRaw): array
{
    $th = ($m['th'] ?? []) + bakery_planning_thresholds();
    $today = (string)$m['today'];
    $D = (string)($m['req']['date'] ?? $today);
    $meta = $m['lens_data']['products'] ?? [];
    $list = $m['lens_data']['kitchen_list'] ?? [];
    $ahead = max(1, (int)$th['kitchen_ahead_days']);
    $lastsDays = max(1, (int)$th['kitchen_lasts_days']);
    $daily = defined('BAKERY_PRODUCTION_CADENCE_DAILY') ? BAKERY_PRODUCTION_CADENCE_DAILY : 'daily';
    $familyOf = static function (int $pid) use ($meta, $daily): string {
        return (string)($meta[$pid]['family'] ?? $daily);
    };
    $within = static function (array $dates) use ($demand): array {
        return array_values(array_filter($dates, static function ($d) use ($demand) {
            return isset($demand[$d]);
        }));
    };
    $zero = ['book' => 0, 'forecast' => 0];
    $runs = [];
    $runsOnD = 0;
    foreach ($runsRaw as $r) {
        if ((string)$r['bake_date'] !== $D) {
            continue;
        }
        $family = (string)$r['family'];
        $covers = array_values(array_map('strval', $r['covers']));
        if ($covers === []) {
            continue;
        }
        $runsOnD++;
        $first = $covers[0];

        // The list for the run's delivery days, this family only. Production Center saves one
        // delivery day at a time, so a run over several days can have some of them saved.
        $onList = [];
        $listDates = [];
        foreach ($covers as $d) {
            foreach ($list[$d] ?? [] as $pid => $row) {
                $pid = (int)$pid;
                if ($familyOf($pid) !== $family) {
                    continue;
                }
                $onList[$pid] = ($onList[$pid] ?? 0) + (int)$row['qty'];
                $at = $row['at'] ?? null;
                if (!array_key_exists($d, $listDates) || ($at !== null && ($listDates[$d] === null || (string)$at > (string)$listDates[$d]))) {
                    $listDates[$d] = $at !== null ? (string)$at : null;
                }
            }
        }
        ksort($listDates);
        // How far a list lasts is read from the first day it was saved for.
        $listStart = $listDates !== [] ? (string)array_key_first($listDates) : $first;
        $aheadDates = $within(bakery_planning_date_range($first, bakery_planning_add_days($first, $ahead - 1)));
        $lastsDates = $within(bakery_planning_date_range($listStart, bakery_planning_add_days($listStart, $lastsDays - 1)));
        $byDate = [];
        foreach (array_unique(array_merge($covers, $aheadDates, $lastsDates)) as $d) {
            $byDate[$d] = isset($demand[$d]) ? bakery_planning_kitchen_product_split($demand[$d], $family, $meta) : [];
        }
        $sumOver = static function (array $dates) use ($byDate, $zero): array {
            $out = [];
            foreach ($dates as $d) {
                foreach ($byDate[$d] ?? [] as $pid => $sd) {
                    $out[$pid] = $out[$pid] ?? $zero;
                    $out[$pid]['book'] += (int)$sd['book'];
                    $out[$pid]['forecast'] += (int)$sd['forecast'];
                }
            }
            return $out;
        };
        $need = $sumOver($covers);
        $aheadSplit = $sumOver($aheadDates);
        // Delivery days of the run with orders for this family and no list saved. They are never
        // read as a list of 0; a day with no orders (often Sunday) needs no list.
        $unlisted = array_values(array_filter(array_diff($covers, array_keys($listDates)), static function ($d) use ($byDate) {
            return ($byDate[$d] ?? []) !== [];
        }));

        if ($family !== $daily && $onList === []) {
            continue;
        }
        if ($need === [] && $aheadSplit === [] && $onList === []) {
            continue;
        }
        // An earlier list (the days just before the first delivery day) for products made ahead.
        $earlierDates = [];
        for ($k = 1; $k < $ahead; $k++) {
            $earlierDates[] = bakery_planning_add_days($first, -$k);
        }

        // A row for every product with orders on the run's days or the next days (made ahead), or on the list.
        $sortPcs = [];
        foreach ([$need, $aheadSplit] as $side) {
            foreach ($side as $pid => $sd) {
                $sortPcs[(int)$pid] = ($sortPcs[(int)$pid] ?? 0) + (int)$sd['book'] + (int)$sd['forecast'];
            }
        }
        foreach ($onList as $pid => $q) {
            $sortPcs[$pid] = ($sortPcs[$pid] ?? 0) + max(0, $q);
        }
        $lines = [];
        $withOrders = 0;
        $listedWithOrders = 0;
        foreach (bakery_planning_group_products($sortPcs, $meta) as $g) {
            $line = ['line' => (string)$g['line'], 'doughs' => []];
            foreach ($g['doughs'] as $dg) {
                $dough = ['dough' => (string)$dg['dough'], 'products' => [], 'book' => 0, 'forecast' => 0, 'ahead' => 0,
                    'list' => 0, 'all_listed' => true, 'need_by_pid' => [], 'ahead_by_pid' => [], 'list_by_pid' => []];
                foreach ($dg['products'] as $p) {
                    $pid = (int)$p['id'];
                    $yield = $meta[$pid]['yield'] ?? null;
                    $b = (int)($need[$pid]['book'] ?? 0);
                    $f = (int)($need[$pid]['forecast'] ?? 0);
                    $ab = (int)($aheadSplit[$pid]['book'] ?? 0);
                    $af = (int)($aheadSplit[$pid]['forecast'] ?? 0);
                    $l = array_key_exists($pid, $onList) ? (int)$onList[$pid] : null;
                    $needPcs = $b + $f;
                    $unlistedNeed = 0;
                    foreach ($unlisted as $ud) {
                        $unlistedNeed += (int)($byDate[$ud][$pid]['book'] ?? 0) + (int)($byDate[$ud][$pid]['forecast'] ?? 0);
                    }
                    // On the list, but some of the run's days with orders for it have no list yet.
                    $part = $l !== null && $unlistedNeed > 0;
                    // Made ahead: no row, or a row below the day's orders (often a saved 0), with an
                    // earlier list in the days just before.
                    $earlier = null;
                    if ($l === null || (!$part && $l < $needPcs)) {
                        foreach ($earlierDates as $ed) {
                            if ((int)($list[$ed][$pid]['qty'] ?? 0) > 0) {
                                $earlier = $ed;
                                break;
                            }
                        }
                    }
                    $lasts = null;
                    if ($l !== null) {
                        $needs = [];
                        foreach ($lastsDates as $ld) {
                            $needs[$ld] = (int)($byDate[$ld][$pid]['book'] ?? 0) + (int)($byDate[$ld][$pid]['forecast'] ?? 0);
                        }
                        $lasts = bakery_planning_kitchen_lasts($l, $needs);
                    }
                    if ($needPcs > 0) {
                        $withOrders++;
                        if ($l !== null) {
                            $listedWithOrders++;
                        }
                    }
                    $dough['products'][] = [
                        'id' => $pid,
                        'name' => (string)$p['name'],
                        'book' => $b,
                        'forecast' => $f,
                        'need_units' => $needPcs > 0 ? bakery_planning_batch_units($needPcs, $yield) : null,
                        'ahead_book' => $ab,
                        'ahead_forecast' => $af,
                        'ahead_units' => $ab + $af > 0 ? bakery_planning_batch_units($ab + $af, $yield) : null,
                        'list' => $l,
                        'list_units' => $l !== null && $l > 0 ? bakery_planning_batch_units($l, $yield) : null,
                        'list_part' => $part,
                        'diff' => ($l !== null && !$part) ? $l - $needPcs : null,
                        'lasts' => $lasts,
                        'earlier' => $earlier,
                    ];
                    $dough['book'] += $b;
                    $dough['forecast'] += $f;
                    $dough['ahead'] += $ab + $af;
                    $dough['need_by_pid'][$pid] = $needPcs;
                    $dough['ahead_by_pid'][$pid] = $ab + $af;
                    if ($l !== null) {
                        $dough['list'] += $l;
                        $dough['list_by_pid'][$pid] = $l;
                    } elseif ($needPcs > 0) {
                        $dough['all_listed'] = false;
                    }
                    if ($part) {
                        $dough['all_listed'] = false;
                    }
                }
                $dough['ahead_book'] = array_sum(array_map(static function ($p) {
                    return (int)$p['ahead_book'];
                }, $dough['products']));
                $dough['ahead_forecast'] = $dough['ahead'] - $dough['ahead_book'];
                $dough['need_units'] = bakery_planning_batch_units_sum($dough['need_by_pid'], $meta);
                $dough['ahead_units'] = bakery_planning_batch_units_sum($dough['ahead_by_pid'], $meta);
                $listed = $dough['list_by_pid'] !== [];
                $dough['list_units'] = $listed && $dough['all_listed'] ? bakery_planning_batch_units_sum($dough['list_by_pid'], $meta) : null;
                $dough['listed'] = $listed;
                $dough['diff'] = $listed && $dough['all_listed'] ? $dough['list'] - ($dough['book'] + $dough['forecast']) : null;
                unset($dough['need_by_pid'], $dough['ahead_by_pid'], $dough['list_by_pid']);
                $line['doughs'][] = $dough;
            }
            $lines[] = $line;
        }
        $runs[] = [
            'family' => $family,
            'covers' => $covers,
            'first' => $first,
            'ahead_dates' => $aheadDates,
            'lasts_to' => $lastsDates !== [] ? (string)$lastsDates[count($lastsDates) - 1] : $first,
            'entered' => $onList !== [],
            'list_dates' => $listDates,
            'missing_dates' => $unlisted,
            'listed' => count($onList),
            'with_orders' => $withOrders,
            'listed_with_orders' => $listedWithOrders,
            'lines' => $lines,
        ];
    }
    return ['bake_date' => $D, 'ahead_days' => $ahead, 'lasts_days' => $lastsDays, 'runs_on_d' => $runsOnD, 'runs' => $runs];
}

/* ---------- Kitchen lens: renderers ---------- */

/** "Sat Dec 5" in English, "sáb 5 dic" in Spanish. */
function bakery_planning_kitchen_day(string $d): string
{
    $name = bakery_planning_day_name(bakery_planning_dow($d), true);
    if (bakery_planning_is_es()) {
        $name = bakery_planning_lower($name);
    }
    return $name . ' ' . bakery_planning_date_compact($d);
}

/** A forecast figure: "≈1,234" or "≈1,234 pcs". Plain text. */
function bakery_planning_kitchen_approx(int $n, bool $noun): string
{
    return bakery_t('planning_console.kitchen_approx', ['value' => $noun ? bakery_planning_n('pieces', $n) : bakery_planning_num($n)]);
}

/** Both sides as plain text, never one blended number: "6", "≈9" or "6 + ≈9". */
function bakery_planning_kitchen_pair_text(int $book, int $forecast, bool $noun = false): string
{
    $fmt = static function (int $n) use ($noun): string {
        return $noun ? bakery_planning_n('pieces', $n) : bakery_planning_num($n);
    };
    if ($forecast <= 0) {
        return $fmt($book);
    }
    if ($book <= 0) {
        return bakery_planning_kitchen_approx($forecast, $noun);
    }
    return bakery_t('planning_console.kitchen_book_plus', ['book' => $fmt($book), 'forecast' => bakery_planning_kitchen_approx($forecast, $noun)]);
}

/** Both sides as escaped HTML; the forecast side carries its own class. Blank when $blank and both are 0. */
function bakery_planning_kitchen_pair(int $book, int $forecast, bool $noun = false, bool $blank = false): string
{
    $h = 'bakery_planning_h';
    if ($book <= 0 && $forecast <= 0) {
        return $blank ? '' : '<span class="pc-kitchen-n">' . $h($noun ? bakery_planning_n('pieces', 0) : bakery_planning_num(0)) . '</span>';
    }
    $fc = $forecast > 0 ? '<span class="pc-kitchen-n pc-kitchen-fc">' . $h(bakery_planning_kitchen_approx($forecast, $noun)) . '</span>' : '';
    if ($forecast <= 0) {
        return '<span class="pc-kitchen-n">' . $h($noun ? bakery_planning_n('pieces', $book) : bakery_planning_num($book)) . '</span>';
    }
    if ($book <= 0) {
        return $fc;
    }
    $tpl = $h(bakery_t('planning_console.kitchen_book_plus', ['book' => '%BOOK%', 'forecast' => '%FC%']));
    $bookHtml = '<span class="pc-kitchen-n">' . $h($noun ? bakery_planning_n('pieces', $book) : bakery_planning_num($book)) . '</span>';
    return str_replace(['%BOOK%', '%FC%'], [$bookHtml, $fc], $tpl);
}

/** The basis chip. Mixed reads as part forecast and is drawn like a forecast. */
function bakery_planning_kitchen_chip(string $basis): string
{
    static $keys = [
        'past' => 'planning_console.basis_past',
        'committed' => 'planning_console.basis_committed',
        'forecast' => 'planning_console.basis_forecast',
        'mixed' => 'planning_console.basis_mixed',
        'shell' => 'planning_console.basis_shell',
    ];
    static $cls = ['past' => 'past', 'committed' => 'committed', 'forecast' => 'forecast', 'mixed' => 'forecast', 'shell' => 'committed'];
    $b = isset($keys[$basis]) ? $basis : 'committed';
    return '<span class="pc-basis pc-basis--' . bakery_planning_h($cls[$b]) . '">' . bakery_planning_h(bakery_t($keys[$b])) . '</span>';
}

/** The likely-extras band beside a forecast. Never added to it. */
function bakery_planning_kitchen_band(?array $band): string
{
    if ($band === null || (int)($band['pcs'] ?? 0) <= 0) {
        return '';
    }
    $h = 'bakery_planning_h';
    return '<span class="pc-band" title="' . $h(bakery_t('planning_console.band_extras_note')) . '">'
        . $h(bakery_planning_t('planning_console.band_extras', ['count' => bakery_planning_num((int)$band['pcs'])])) . '</span>';
}

function bakery_planning_kitchen_family_label(string $family): string
{
    $sour = defined('BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR') ? BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR : 'sour_flour';
    return $family === $sour ? bakery_t('planning_console.family_sour_flour') : bakery_t('planning_console.family_daily');
}

/** One recorded figure against what the orders say, or "Not recorded" (never 0, never green). */
function bakery_planning_kitchen_recorded(?int $done, string $totalText): string
{
    $h = 'bakery_planning_h';
    if ($done === null) {
        return '<span class="pc-nr">' . $h(bakery_t('planning_console.not_recorded')) . '</span>';
    }
    return '<span class="pc-kitchen-rec">' . $h(bakery_t('planning_console.recorded_of', ['done' => bakery_planning_num($done), 'total' => $totalText])) . '</span>';
}

/** A small link button. Every href comes from the allowlisted builders. */
function bakery_planning_kitchen_btn(string $href, string $label): string
{
    if ($href === '') {
        return '';
    }
    return '<a class="pc-btn pc-btn--sm" href="' . bakery_planning_h($href) . '">' . bakery_planning_h($label) . '</a>';
}

function bakery_planning_kitchen_render_intro(array $m, array $k): string
{
    $h = 'bakery_planning_h';
    $html = '<div class="pc-kitchen-intro"><p>' . $h(bakery_t('planning_console.kitchen_intro')) . '</p>';
    if ($k['built_through'] !== null) {
        $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.built_through', ['date' => bakery_planning_kitchen_day((string)$k['built_through'])])) . '</p>';
    }
    return $html . '</div>';
}

function bakery_planning_kitchen_render_run(array $m, array $run): string
{
    $h = 'bakery_planning_h';
    $today = (string)$m['today'];
    $book = (int)$run['book_pcs'];
    $fc = (int)$run['forecast_pcs'];
    $bookBasis = (string)($run['book_basis'] ?? ((string)$run['basis'] === 'past' ? 'past' : 'committed'));
    // The card is drawn as a forecast only when it holds forecast pieces: a run over a past
    // day and a day on the books is "mixed" in kitchen_runs, but nothing in it is a forecast.
    $classes = ['pc-card', 'pc-kitchen-run'];
    if ($fc > 0) {
        $classes[] = 'pc-card--forecast';
    } elseif ($bookBasis === 'past') {
        $classes[] = 'pc-card--past';
    }
    if (!empty($run['holiday_bake'])) {
        $classes[] = 'pc-card--holiday';
    }
    $html = '<article class="' . $h(implode(' ', $classes)) . '" data-pc-bake="' . $h($run['bake_date']) . '" data-pc-family="' . $h($run['family']) . '">';
    $html .= '<div class="pc-kitchen-run__head"><h3>' . $h(bakery_t('planning_console.kitchen_run_title', [
        'day' => bakery_planning_kitchen_day((string)$run['bake_date']),
        'family' => bakery_planning_kitchen_family_label((string)$run['family']),
    ])) . '</h3>';
    if (!empty($run['holiday_bake'])) {
        $html .= '<span class="pc-flag pc-flag--info">' . $h(bakery_t('planning_console.holiday_bake')) . '</span>';
    }
    $html .= '</div>';

    // First line: the number that matters, with where it comes from. Two numbers when both sides exist.
    // A run that covers more than one delivery day is a cycle total. Each night is listed below.
    $html .= '<div class="pc-kitchen-run__total">';
    if (count($run['covers']) > 1) {
        $html .= '<p class="pc-muted">' . $h(bakery_planning_cycle_label()) . '</p>';
    }
    if ($book > 0 && $fc > 0) {
        $html .= '<p><span class="pc-big">' . $h(bakery_planning_n('pieces', $book)) . '</span> ' . bakery_planning_kitchen_chip($bookBasis) . '</p>'
            . '<p><span class="pc-big pc-approx">' . $h(bakery_planning_kitchen_approx($fc, true)) . '</span> ' . bakery_planning_kitchen_chip('forecast') . '</p>';
    } elseif ($fc > 0) {
        $html .= '<p><span class="pc-big pc-approx">' . $h(bakery_planning_kitchen_approx($fc, true)) . '</span> ' . bakery_planning_kitchen_chip('forecast') . '</p>';
    } else {
        $html .= '<p><span class="pc-big">' . $h(bakery_planning_n('pieces', $book)) . '</span> ' . bakery_planning_kitchen_chip($bookBasis) . '</p>';
    }
    $html .= '</div>';
    $covers = array_map('bakery_planning_kitchen_day', $run['covers']);
    $html .= '<p class="pc-kitchen-run__covers">' . $h(bakery_t('planning_console.kitchen_covers', ['dates' => implode(', ', $covers)])) . '</p>';

    // Pieces inside the total that a person should know about.
    $notes = '';
    if ((int)$run['unrouted_pcs'] > 0) {
        $warn = (string)$run['bake_date'] >= $today;
        $notes .= '<li class="pc-kitchen-note' . ($warn ? ' pc-kitchen-note--warn' : '') . '">' . $h(bakery_t('planning_console.kitchen_unrouted_in', ['pieces' => bakery_planning_n('pieces', (int)$run['unrouted_pcs'])]));
        if ($warn && $run['unrouted_date'] !== null) {
            $notes .= ' ' . bakery_planning_kitchen_btn(bakery_planning_link('driver_assignment', ['date' => (string)$run['unrouted_date']]), bakery_t('nav.item.driver_assignment'));
        }
        $notes .= '</li>';
    }
    if ((int)$run['shell_pcs'] > 0) {
        $notes .= '<li class="pc-kitchen-note">' . $h(bakery_t('planning_console.kitchen_shell_in', ['pieces' => bakery_planning_n('pieces', (int)$run['shell_pcs'])])) . '</li>';
    }
    if (count($run['covers']) > 1) {
        $notes .= '<li class="pc-kitchen-note pc-muted">' . $h(bakery_t('planning_console.kitchen_multi_day')) . '</li>';
    }
    if ($notes !== '') {
        $html .= '<ul class="pc-kitchen-notes">' . $notes . '</ul>';
    }

    // By line, with a share bar.
    if ($run['lines'] !== []) {
        $html .= '<h4 class="pc-kitchen-h4">' . $h(bakery_t('planning_console.kitchen_by_line')) . '</h4><ul class="pc-kitchen-lines">';
        foreach ($run['lines'] as $line) {
            $name = (string)$line['line'] !== '' ? (string)$line['line'] : bakery_t('planning_console.kitchen_no_line');
            $html .= '<li><span class="pc-kitchen-lines__name">' . $h($name) . '</span>'
                . '<span class="pc-kitchen-lines__n">' . bakery_planning_kitchen_pair((int)$line['book'], (int)$line['forecast']) . '</span>'
                . '<span class="pc-meter' . ((int)$line['book'] <= 0 ? ' pc-kitchen-meter--fc' : '') . '" aria-hidden="true"><span data-w="' . $h((string)(int)$line['share']) . '"></span></span></li>';
        }
        $html .= '</ul>';
    }

    // By delivery day, each with its own Production, Pack List and Mix Today (all keyed on the delivery date).
    $html .= '<h4 class="pc-kitchen-h4">' . $h(bakery_t('planning_console.kitchen_by_day')) . '</h4><ul class="pc-kitchen-days">';
    foreach ($run['days'] as $d => $day) {
        $d = (string)$d;
        $html .= '<li class="pc-kitchen-day"><div class="pc-kitchen-day__line">'
            . '<span class="pc-kitchen-day__name">' . $h(bakery_planning_kitchen_day($d)) . '</span> '
            . '<span class="pc-kitchen-day__n">' . bakery_planning_kitchen_pair((int)$day['book'], (int)$day['forecast'], true) . '</span> '
            . bakery_planning_kitchen_chip((string)($day['chip'] ?? $day['basis']));
        if (!empty($day['holiday'])) {
            $html .= ' <span class="pc-flag pc-flag--info">' . $h(bakery_t('planning_console.holiday_delivery')) . '</span>';
        }
        $band = bakery_planning_kitchen_band($day['band']);
        if ($band !== '') {
            $html .= ' ' . $band;
        }
        $html .= '</div><div class="pc-kitchen-day__links">'
            . bakery_planning_kitchen_btn(bakery_planning_link('production', ['date' => $d]), bakery_t('nav.item.production'))
            . bakery_planning_kitchen_btn(bakery_planning_link('pack_list', ['date' => $d]), bakery_t('nav.item.pack_list'))
            . bakery_planning_kitchen_btn(bakery_planning_link('baker_mix', ['date' => $d]), bakery_t('nav.item.baker_mix'))
            . '</div></li>';
    }
    $html .= '</ul>';

    if ($run['doughs'] !== []) {
        $html .= '<details class="pc-kitchen-more"><summary>' . $h(bakery_t('planning_console.kitchen_by_dough', ['count' => count($run['doughs'])])) . '</summary><dl class="pc-kv">';
        foreach ($run['doughs'] as $dg) {
            $name = (string)$dg['dough'] !== '' ? (string)$dg['dough'] : bakery_t('planning_console.kitchen_no_dough');
            $html .= '<dt>' . $h($name) . '</dt><dd>' . bakery_planning_kitchen_pair((int)$dg['book'], (int)$dg['forecast']) . '</dd>';
        }
        $html .= '</dl></details>';
    }
    if ($run['products'] !== []) {
        $html .= '<details class="pc-kitchen-more"><summary>' . $h(bakery_t('planning_console.kitchen_products', ['count' => count($run['products'])])) . '</summary><dl class="pc-kv">';
        foreach ($run['products'] as $p) {
            $html .= '<dt>' . $h((string)$p['name']) . '</dt><dd>' . bakery_planning_kitchen_pair((int)$p['book'], (int)$p['forecast']) . '</dd>';
        }
        $html .= '</dl></details>';
    }
    $first = (string)($run['covers'][0] ?? $run['bake_date']);
    $html .= '<ul class="pc-linklist"><li>' . bakery_planning_kitchen_btn(bakery_planning_link('production_center', ['date' => $first]), bakery_t('nav.item.production_center')) . '</li></ul>';
    return $html . '</article>';
}

function bakery_planning_kitchen_render_runs(array $m, array $k): string
{
    $h = 'bakery_planning_h';
    $html = '<section class="pc-section" aria-labelledby="pc-kitchen-runs-h"><div class="pc-section__head">'
        . '<h2 id="pc-kitchen-runs-h">' . $h(bakery_t('planning_console.kitchen_runs_title')) . '</h2>'
        . '<p>' . $h(bakery_t('planning_console.kitchen_runs_sub', [
            'from' => bakery_planning_kitchen_day((string)$k['bake_from']),
            'to' => bakery_planning_kitchen_day((string)$k['bake_to']),
        ])) . '</p></div>';
    if ($k['runs'] === []) {
        return $html . '<p class="pc-muted">' . $h(bakery_t('planning_console.kitchen_runs_none')) . '</p></section>';
    }
    $html .= '<div class="pc-cards pc-kitchen-runs">';
    foreach ($k['runs'] as $run) {
        $html .= bakery_planning_kitchen_render_run($m, $run);
    }
    return $html . '</div></section>';
}

/** Delivery days the runs cover: what the orders say, what the kitchen recorded, and the date-wide facts. */
function bakery_planning_kitchen_render_days(array $m, array $k): string
{
    $h = 'bakery_planning_h';
    if ($k['days'] === []) {
        return '';
    }
    $today = (string)$m['today'];
    $html = '<section class="pc-section" aria-labelledby="pc-kitchen-days-h"><div class="pc-section__head">'
        . '<h2 id="pc-kitchen-days-h">' . $h(bakery_t('planning_console.kitchen_days_title')) . '</h2>'
        . '<p>' . $h(bakery_t('planning_console.kitchen_days_sub')) . '</p></div>';
    $html .= '<div class="pc-table-wrap"><table class="pc-table pc-kitchen-rec-table"><thead><tr>'
        . '<th scope="col">' . $h(bakery_t('planning_console.kitchen_col_day')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.kitchen_col_orders')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.kitchen_col_plan')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.kitchen_col_made')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.kitchen_col_counted')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.kitchen_col_loaded')) . '</th>'
        . '<th scope="col" class="pc-kitchen-notes-cell">' . $h(bakery_t('planning_console.kitchen_col_notes')) . '</th>'
        . '</tr></thead><tbody>';
    foreach ($k['days'] as $d => $day) {
        $d = (string)$d;
        $ahead = $d >= $today;
        $totalText = bakery_planning_kitchen_pair_text((int)$day['book'], (int)$day['forecast']);
        $rec = $day['record'];
        $html .= '<tr' . ($day['basis'] === 'forecast' ? ' class="pc-kitchen-row--fc"' : '') . '>';
        $html .= '<th scope="row"><a href="' . $h(bakery_planning_link('production', ['date' => $d])) . '">' . $h(bakery_planning_kitchen_day($d)) . '</a>';
        if (!empty($day['holiday'])) {
            $html .= ' <span class="pc-flag pc-flag--info">' . $h(bakery_t('planning_console.holiday_delivery')) . '</span>';
        }
        $html .= '</th>';
        $band = bakery_planning_kitchen_band($day['band']);
        $html .= '<td>' . bakery_planning_kitchen_pair((int)$day['book'], (int)$day['forecast']) . ' ' . bakery_planning_kitchen_chip((string)($day['chip'] ?? $day['basis']))
            . ($band !== '' ? ' ' . $band : '') . '</td>';
        if ($rec['committed_at'] !== null) {
            $at = (string)$rec['committed_at'];
            $when = bakery_planning_date_compact(substr($at, 0, 10)) . (strlen($at) >= 16 ? ' ' . substr($at, 11, 5) : '');
            $html .= '<td>' . $h(bakery_t('planning_console.kitchen_plan_yes', ['when' => $when])) . '</td>';
        } else {
            $html .= '<td class="pc-muted">' . $h(bakery_t('planning_console.kitchen_plan_no')) . '</td>';
        }
        foreach (['made', 'counted', 'loaded'] as $f) {
            $html .= '<td>' . bakery_planning_kitchen_recorded($rec[$f], $totalText) . '</td>';
        }
        $chips = [];
        if ((int)$day['carry_pcs'] > 0) {
            $chips[] = '<span class="pc-flag pc-flag--carry">' . $h(bakery_t('planning_console.kitchen_carried', ['pieces' => bakery_planning_n('pieces', (int)$day['carry_pcs'])])) . '</span>';
        }
        if ((int)$day['missing'] > 0) {
            $chips[] = '<span class="pc-flag' . ($ahead ? ' pc-flag--warn' : '') . '">' . $h(bakery_planning_t('planning_console.kitchen_missing', [
                'count' => (int)$day['missing'],
                'pieces' => bakery_planning_n('pieces', (int)$day['missing_pcs']),
            ])) . '</span>';
        }
        if ((int)$day['shell_pcs'] > 0) {
            $chips[] = '<span class="pc-flag pc-flag--approx">' . $h(bakery_t('planning_console.kitchen_shell_in', ['pieces' => bakery_planning_n('pieces', (int)$day['shell_pcs'])])) . '</span>';
        }
        if ((int)$day['removed_open'] > 0) {
            $chips[] = '<span class="pc-flag' . ($ahead ? ' pc-flag--warn' : '') . '">' . $h(bakery_planning_t('planning_console.kitchen_removed', [
                'count' => (int)$day['removed_open'],
                'pieces' => bakery_planning_n('pieces', (int)$day['removed_pcs']),
            ])) . '</span>';
        }
        $html .= '<td class="pc-kitchen-notes-cell">' . implode(' ', $chips) . '</td></tr>';
    }
    $html .= '</tbody></table></div>';
    $html .= '<p class="pc-note pc-kitchen-caveat">' . $h(bakery_t('planning_console.kitchen_bot_note')) . '</p>';
    $first = (string)array_key_first($k['days']);
    $html .= '<ul class="pc-linklist"><li>' . bakery_planning_kitchen_btn(bakery_planning_link('production_center', ['date' => $first]), bakery_t('nav.item.production_center')) . '</li></ul>';
    return $html . '</section>';
}

/** One table row: a name cell, one cell per delivery day and a total. */
function bakery_planning_kitchen_table_row(string $name, array $cells, array $total, array $cols, string $class = ''): string
{
    $h = 'bakery_planning_h';
    $html = '<tr' . ($class !== '' ? ' class="' . $h($class) . '"' : '') . '><th scope="row">' . $h($name) . '</th>';
    foreach ($cells as $d => $c) {
        $fcCol = ($cols[$d]['basis'] ?? '') === 'forecast';
        $html .= '<td' . ($fcCol ? ' class="pc-kitchen-col--fc"' : '') . '>' . bakery_planning_kitchen_pair((int)$c['book'], (int)$c['forecast'], false, true) . '</td>';
    }
    return $html . '<td class="pc-kitchen-col--total">' . bakery_planning_kitchen_pair((int)$total['book'], (int)$total['forecast'], false, true) . '</td></tr>';
}

/** Product x delivery day for D..D+6, grouped by line then dough. Carries sit in their own row, outside every total. */
function bakery_planning_kitchen_render_table(array $m, array $k): string
{
    $h = 'bakery_planning_h';
    $t = $k['table'];
    $dates = $t['dates'];
    $html = '<section class="pc-section" aria-labelledby="pc-kitchen-table-h"><div class="pc-section__head">'
        . '<h2 id="pc-kitchen-table-h">' . $h(bakery_t('planning_console.kitchen_table_title')) . '</h2>'
        . '<p>' . $h(bakery_t('planning_console.kitchen_table_sub', [
            'from' => bakery_planning_kitchen_day((string)$dates[0]),
            'to' => bakery_planning_kitchen_day((string)$dates[count($dates) - 1]),
        ])) . '</p></div>';
    if ($t['lines'] === []) {
        $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.kitchen_table_none')) . '</p>';
    } else {
        $html .= '<div class="pc-table-wrap"><table class="pc-table pc-kitchen-grid"><thead><tr><th scope="col">' . $h(bakery_t('planning_console.kitchen_col_product')) . '</th>';
        foreach ($dates as $d) {
            $col = $t['cols'][$d];
            $html .= '<th scope="col"' . ($col['basis'] === 'forecast' ? ' class="pc-kitchen-col--fc"' : '') . '>'
                . '<a href="' . $h(bakery_planning_self_link($m, ['lens' => 'week', 'date' => $d])) . '">' . $h(bakery_planning_kitchen_day($d)) . '</a>'
                . '<span class="pc-kitchen-th-chip">' . bakery_planning_kitchen_chip((string)($col['chip'] ?? $col['basis'])) . '</span></th>';
        }
        $html .= '<th scope="col" class="pc-kitchen-col--total">' . $h(bakery_t('planning_console.kitchen_col_total')) . '</th></tr></thead><tbody>';
        foreach ($t['lines'] as $line) {
            $lineName = (string)$line['line'] !== '' ? (string)$line['line'] : bakery_t('planning_console.kitchen_no_line');
            $html .= bakery_planning_kitchen_table_row($lineName, $line['cells'], $line['total'], $t['cols'], 'is-group pc-kitchen-line-row');
            foreach ($line['doughs'] as $dg) {
                $doughName = (string)$dg['dough'] !== '' ? (string)$dg['dough'] : bakery_t('planning_console.kitchen_no_dough');
                $html .= bakery_planning_kitchen_table_row($doughName, $dg['cells'], $dg['total'], $t['cols'], 'is-group pc-kitchen-dough-row');
                foreach ($dg['products'] as $p) {
                    $html .= bakery_planning_kitchen_table_row((string)$p['name'], $p['cells'], $p['total'], $t['cols'], 'pc-kitchen-product-row');
                }
            }
        }
        $html .= '</tbody><tfoot>';
        $totals = [];
        foreach ($dates as $d) {
            $totals[$d] = $t['cols'][$d]['cell'];
        }
        $html .= bakery_planning_kitchen_table_row(bakery_t('planning_console.kitchen_total_row'), $totals, $t['total'], $t['cols']);
        if ((int)$t['carry_total'] > 0) {
            $html .= '<tr class="pc-kitchen-carry-row"><th scope="row">' . $h(bakery_t('planning_console.kitchen_carry_row')) . '</th>';
            foreach ($dates as $d) {
                $c = (int)$t['cols'][$d]['carry_pcs'];
                $html .= '<td>' . ($c > 0 ? $h(bakery_planning_num($c)) : '') . '</td>';
            }
            $html .= '<td class="pc-kitchen-col--total">' . $h(bakery_planning_num((int)$t['carry_total'])) . '</td></tr>';
        }
        $html .= '</tfoot></table></div>';
    }
    $html .= '<ul class="pc-linklist"><li>' . bakery_planning_kitchen_btn(bakery_planning_link('production', ['date' => (string)$dates[0]]), bakery_t('nav.item.production')) . '</li>'
        . '<li>' . bakery_planning_kitchen_btn(bakery_planning_self_link($m, ['lens' => 'week', 'date' => (string)$dates[0]]), bakery_t('planning_console.open_week')) . '</li></ul>';
    return $html . '</section>';
}

/** Batch units as text: "5.6 gal", "12 trays", "0.03 gal". '' when there are none; a real order never reads as 0. */
function bakery_planning_kitchen_units_text(?array $u): string
{
    if ($u === null) {
        return '';
    }
    $q = (float)$u['qty'];
    $unit = (string)$u['unit'];
    if ($q <= 0) {
        return '';
    }
    if ($unit !== 'gallon' && $q >= 0.95 && abs($q - round($q)) < 0.05) {
        $whole = (int)round($q);
        if ($unit === 'tray') {
            return bakery_planning_t('planning_console.kitchen_unit_trays', ['count' => $whole]);
        }
        return $unit === 'barra' ? bakery_planning_t('planning_console.kitchen_unit_barras', ['count' => $whole]) : '';
    }
    $text = number_format($q, $q >= 0.095 ? 1 : 2);
    if ((float)$text <= 0) {
        return '';
    }
    switch ($unit) {
        case 'gallon':
            return bakery_t('planning_console.kitchen_unit_gal', ['qty' => $text]);
        case 'tray':
            return bakery_t('planning_console.kitchen_unit_trays', ['count' => $text]);
        case 'barra':
            return bakery_t('planning_console.kitchen_unit_barras', ['count' => $text]);
    }
    return '';
}

/** A figure with its batch units under it. $figure is escaped HTML. */
function bakery_planning_kitchen_with_units(string $figure, ?array $units): string
{
    $text = bakery_planning_kitchen_units_text($units);
    return $figure . ($text !== '' ? '<span class="pc-kitchen-unit">' . bakery_planning_h($text) . '</span>' : '');
}

/** "Saved Dec 3 16:41" for a list's latest save time, or '' when the time is unknown. */
function bakery_planning_kitchen_when(?string $at): string
{
    if ($at === null || strlen($at) < 10) {
        return '';
    }
    return bakery_planning_date_compact(substr($at, 0, 10)) . (strlen($at) >= 16 ? ' ' . substr($at, 11, 5) : '');
}

/** One comparison row: a product, or a dough's subtotal when $isDough. */
function bakery_planning_kitchen_list_row(array $m, array $run, array $row, bool $isDough, string $name): string
{
    $h = 'bakery_planning_h';
    $today = (string)$m['today'];
    $entered = !empty($run['entered']);
    $html = '<tr class="' . ($isDough ? 'is-group pc-kitchen-dough-row' : 'pc-kitchen-product-row') . '"><th scope="row">' . $h($name) . '</th>';
    $html .= '<td>' . bakery_planning_kitchen_with_units(bakery_planning_kitchen_pair((int)$row['book'], (int)$row['forecast'], false, false), $row['need_units']) . '</td>';
    $html .= '<td>' . bakery_planning_kitchen_with_units(bakery_planning_kitchen_pair((int)$row['ahead_book'], (int)$row['ahead_forecast'], false, true), $row['ahead_units']) . '</td>';
    if (!$entered) {
        return $html . '</tr>';
    }
    if ($isDough) {
        if (empty($row['listed'])) {
            return $html . '<td></td><td></td><td></td></tr>';
        }
        if ($row['diff'] === null) {
            return $html . '<td class="pc-muted">' . $h(bakery_t('planning_console.kitchen_list_part')) . '</td><td></td><td></td></tr>';
        }
        $html .= '<td>' . bakery_planning_kitchen_with_units('<span class="pc-kitchen-n">' . $h(bakery_planning_num((int)$row['list'])) . '</span>', $row['list_units']) . '</td>';
        $html .= '<td>' . $h(bakery_planning_plan_signed_pcs((int)$row['diff'])) . '</td><td></td></tr>';
        return $html;
    }
    $earlierText = $row['earlier'] !== null
        ? bakery_t('planning_console.kitchen_list_earlier', ['day' => bakery_planning_kitchen_day((string)$row['earlier'])])
        : '';
    if ($row['list'] === null) {
        $text = $earlierText !== '' ? $earlierText : bakery_t('planning_console.kitchen_list_not_on');
        return $html . '<td class="pc-muted">' . $h($text) . '</td><td></td><td></td></tr>';
    }
    $html .= '<td>' . bakery_planning_kitchen_with_units('<span class="pc-kitchen-n">' . $h(bakery_planning_num((int)$row['list'])) . '</span>', $row['list_units']) . '</td>';
    $lasts = $row['lasts'];
    // Short on one of the run's own delivery days, still ahead, and not made ahead on an earlier
    // list: worth a look. Never red: the kitchen may know better.
    $short = $lasts !== null && $earlierText === '' && $lasts['short'] !== null
        && in_array((string)$lasts['short'], $run['covers'], true) && (string)$run['first'] >= $today;
    if (!empty($row['list_part'])) {
        $html .= '<td class="pc-muted">' . $h(bakery_t('planning_console.kitchen_list_some_days')) . '</td>';
    } else {
        $html .= '<td' . ($short ? ' class="pc-kitchen-short"' : '') . '>' . $h(bakery_planning_plan_signed_pcs((int)$row['diff'])) . '</td>';
    }
    if ($earlierText !== '') {
        return $html . '<td class="pc-muted">' . $h($earlierText) . '</td></tr>';
    }
    $lastsText = '';
    if ($lasts !== null) {
        if ($lasts['none']) {
            $lastsText = bakery_t('planning_console.kitchen_lasts_none', ['day' => bakery_planning_kitchen_day((string)$run['lasts_to'])]);
        } elseif ($lasts['past']) {
            $lastsText = bakery_t('planning_console.kitchen_lasts_past', ['day' => bakery_planning_kitchen_day((string)$run['lasts_to'])]);
        } elseif ($lasts['through'] !== null) {
            $lastsText = bakery_t('planning_console.kitchen_lasts_through', ['day' => bakery_planning_kitchen_day((string)$lasts['through'])]);
        } elseif ($lasts['short'] !== null) {
            $lastsText = bakery_t('planning_console.kitchen_lasts_short', ['day' => bakery_planning_kitchen_day((string)$lasts['short'])]);
        }
    }
    return $html . '<td' . ($short ? ' class="pc-kitchen-short"' : '') . '>' . $h($lastsText) . '</td></tr>';
}

/**
 * Orders vs the kitchen list for the bake on D: what the orders say (and what the kitchen
 * would need without a list), beside Laura's list from Production Center.
 */
function bakery_planning_kitchen_render_list(array $m, array $k): string
{
    $h = 'bakery_planning_h';
    $L = $k['list'] ?? ['runs' => []];
    $today = (string)$m['today'];
    $html = '<section class="pc-section pc-kitchen-list" aria-labelledby="pc-kitchen-list-h"><div class="pc-section__head">'
        . '<h2 id="pc-kitchen-list-h">' . $h(bakery_t('planning_console.kitchen_list_title')) . '</h2>'
        . '<p>' . $h(bakery_t('planning_console.kitchen_list_sub', ['day' => bakery_planning_kitchen_day((string)$L['bake_date'])])) . '</p></div>';
    if ($L['runs'] === []) {
        // A run on D with nothing to compare (Sour Flour bakes to its orders) is not "no bake run".
        $key = (int)($L['runs_on_d'] ?? 0) > 0 ? 'planning_console.kitchen_list_nothing' : 'planning_console.kitchen_runs_none';
        return $html . '<p class="pc-muted">' . $h(bakery_t($key)) . '</p></section>';
    }
    $anyEntered = false;
    foreach ($L['runs'] as $run) {
        $anyEntered = $anyEntered || !empty($run['entered']);
        $first = (string)$run['first'];
        $coverText = implode(', ', array_map('bakery_planning_kitchen_day', $run['covers']));
        $html .= '<div class="pc-kitchen-list__run" data-pc-family="' . $h($run['family']) . '">';
        $html .= '<h3>' . $h(bakery_t('planning_console.kitchen_run_title', [
            'day' => bakery_planning_kitchen_day((string)$L['bake_date']),
            'family' => bakery_planning_kitchen_family_label((string)$run['family']),
        ])) . ' <span class="pc-muted">' . $h(bakery_t('planning_console.kitchen_covers', ['dates' => $coverText])) . '</span></h3>';

        // Is the list in? Not entered is never read as a list of zeros.
        $status = '';
        if (!empty($run['entered'])) {
            $ats = array_filter($run['list_dates'], static function ($a) {
                return $a !== null;
            });
            $latest = $ats !== [] ? max($ats) : null;
            $when = bakery_planning_kitchen_when($latest);
            $status .= '<p>' . $h(bakery_t($when !== '' ? 'planning_console.kitchen_list_entered' : 'planning_console.kitchen_list_entered_no_time', [
                'when' => $when,
                'listed' => bakery_planning_num((int)$run['listed_with_orders']),
                'ordered' => bakery_planning_n('products', (int)$run['with_orders']),
            ])) . '</p>';
            if ($run['missing_dates'] !== []) {
                $status .= '<p><span class="pc-flag' . ($first >= $today ? ' pc-flag--warn' : '') . '">' . $h(bakery_t('planning_console.kitchen_list_missing', [
                    'dates' => implode(', ', array_map('bakery_planning_kitchen_day', $run['missing_dates'])),
                ])) . '</span></p>';
            }
        } else {
            $status .= '<p><span class="pc-flag' . ($first >= $today ? ' pc-flag--warn' : '') . '">' . $h(bakery_t($first >= $today ? 'planning_console.kitchen_list_none' : 'planning_console.kitchen_list_none_past', ['dates' => $coverText])) . '</span></p>';
        }
        $status .= '<ul class="pc-linklist"><li>' . bakery_planning_kitchen_btn(bakery_planning_link('production_center', ['date' => $first]), bakery_t('nav.item.production_center')) . '</li></ul>';
        $html .= '<div class="pc-kitchen-list__status">' . $status . '</div>';

        if ($run['lines'] === []) {
            $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.kitchen_table_none')) . '</p></div>';
            continue;
        }
        $aheadDates = $run['ahead_dates'];
        $aheadHead = $aheadDates === [] ? '' : bakery_t('planning_console.kitchen_list_col_ahead', [
            'from' => bakery_planning_kitchen_day((string)$aheadDates[0]),
            'to' => bakery_planning_kitchen_day((string)$aheadDates[count($aheadDates) - 1]),
        ]);
        $html .= '<div class="pc-table-wrap"><table class="pc-table pc-kitchen-list-table"><thead><tr>'
            . '<th scope="col">' . $h(bakery_t('planning_console.kitchen_col_product')) . '</th>'
            . '<th scope="col">' . $h(bakery_t('planning_console.kitchen_col_orders')) . '</th>'
            . '<th scope="col">' . $h($aheadHead) . '</th>';
        if (!empty($run['entered'])) {
            $html .= '<th scope="col">' . $h(bakery_t('planning_console.kitchen_list_col_list')) . '</th>'
                . '<th scope="col">' . $h(bakery_t('planning_console.kitchen_list_col_diff')) . '</th>'
                . '<th scope="col">' . $h(bakery_t('planning_console.kitchen_list_col_lasts')) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        $span = !empty($run['entered']) ? 6 : 3;
        foreach ($run['lines'] as $line) {
            $lineName = (string)$line['line'] !== '' ? (string)$line['line'] : bakery_t('planning_console.kitchen_no_line');
            $html .= '<tr class="is-group pc-kitchen-line-row"><th scope="rowgroup" colspan="' . $span . '">' . $h($lineName) . '</th></tr>';
            foreach ($line['doughs'] as $dg) {
                if (count($dg['products']) > 1) {
                    $doughName = (string)$dg['dough'] !== '' ? (string)$dg['dough'] : bakery_t('planning_console.kitchen_no_dough');
                    $html .= bakery_planning_kitchen_list_row($m, $run, $dg, true, $doughName);
                }
                foreach ($dg['products'] as $p) {
                    $html .= bakery_planning_kitchen_list_row($m, $run, $p, false, (string)$p['name']);
                }
            }
        }
        $html .= '</tbody></table></div></div>';
    }
    if ($anyEntered) {
        $html .= '<p class="pc-note pc-kitchen-caveat">' . $h(bakery_t('planning_console.kitchen_list_note', ['count' => (int)$L['ahead_days']])) . '</p>';
    }
    return $html . '</section>';
}

/** Kitchen lens: orders vs the kitchen list, bake runs, the delivery days they cover with what was recorded, and products by day. */
function bakery_planning_render_lens_kitchen(array $m, array $ctx = []): string
{
    $k = bakery_planning_kitchen_model($m);
    return '<div class="pc-kitchen">'
        . bakery_planning_kitchen_render_intro($m, $k)
        . bakery_planning_kitchen_render_list($m, $k)
        . bakery_planning_kitchen_render_runs($m, $k)
        . bakery_planning_kitchen_render_days($m, $k)
        . bakery_planning_kitchen_render_table($m, $k)
        . '</div>';
}

