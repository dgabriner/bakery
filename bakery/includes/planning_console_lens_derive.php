<?php
/**
 * Planning Console, part 5 of 16: 4.3b Lens derivations (pure).
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.3b Lens derivations (pure). Shared by the today, plan, kitchen and results lenses.
 * --------------------------------------------------------------------- */

/**
 * Past dates before $before that recorded enough orders to compare against, most recent
 * first. $dow 0 means every weekday. Under-recorded dates (the recording gap) never count.
 *
 * @return list<string>
 */
function bakery_planning_clean_dates(array $series, string $before, int $dow = 0, int $limit = 0, string $from = ''): array
{
    $dates = array_keys($series);
    rsort($dates);
    $out = [];
    foreach ($dates as $d) {
        $d = (string)$d;
        if ($d >= $before || ($from !== '' && $d < $from)) {
            continue;
        }
        $agg = $series[$d];
        if ((int)($agg['orders_nc'] ?? 0) === 0 || !empty($agg['under_recorded'])) {
            continue;
        }
        if ($dow > 0 && bakery_planning_dow($d) !== $dow) {
            continue;
        }
        $out[] = $d;
        if ($limit > 0 && count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

/**
 * Likely extras for a weekday: orders from customers with no standing pieces that weekday,
 * over the last clean same weekdays. It is a band shown beside a forecast, never added to it.
 * Riders are the customers seen on at least two of those dates.
 *
 * @return array{pcs:?int,orders:?float,n:int,dates:list<string>,riders:array<int,array{hits:int,pcs:int}>}
 */
function bakery_planning_extras_band(array $orders, array $standingIdx, array $series, int $dow, string $before, array $th): array
{
    $dates = bakery_planning_clean_dates($series, $before, $dow, (int)$th['extras_dates']);
    $want = array_fill_keys($dates, true);
    $pcsByDate = array_fill_keys($dates, 0);
    $ordersByDate = array_fill_keys($dates, 0);
    $riderPcs = [];
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if (!isset($want[$d]) || bakery_planning_is_carry($o)) {
            continue;
        }
        $pcs = (int)$o['pcs'];
        $cid = (int)$o['customer_id'];
        if ($pcs <= 0 || (int)($standingIdx['pcs'][$cid][$dow] ?? 0) > 0) {
            continue;
        }
        $pcsByDate[$d] += $pcs;
        $ordersByDate[$d]++;
        $riderPcs[$cid][] = $pcs;
    }
    $riders = [];
    foreach ($riderPcs as $cid => $list) {
        if (count($list) >= 2) {
            $riders[(int)$cid] = ['hits' => count($list), 'pcs' => (int)round((float)bakery_planning_median($list))];
        }
    }
    uasort($riders, static function ($a, $b) {
        return [$b['hits'], $b['pcs']] <=> [$a['hits'], $a['pcs']];
    });
    $n = count($dates);
    return [
        'pcs' => $n > 0 ? (int)round((float)bakery_planning_median(array_values($pcsByDate))) : null,
        'orders' => $n > 0 ? (float)bakery_planning_median(array_values($ordersByDate)) : null,
        'n' => $n,
        'dates' => $dates,
        'riders' => $riders,
    ];
}

/**
 * Each driver's own usual ceiling: the most routed, non-carry stops on one clean day over the
 * last own_max_dates days. A forecast or a plan above it is marked. The max_stops route
 * setting (15) is the upper limit per driver (owner, 2026-12-03): above it is flagged.
 *
 * @return array<int,array{max:int,days:int}>
 */
function bakery_planning_driver_own_max(array $orders, array $series, string $before, array $th): array
{
    $from = bakery_planning_add_days($before, -(int)$th['own_max_dates']);
    $clean = array_fill_keys(bakery_planning_clean_dates($series, $before, 0, 0, $from), true);
    $count = [];
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if (!isset($clean[$d]) || bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null || ($o['driver_id'] ?? null) === null) {
            continue;
        }
        $did = (int)$o['driver_id'];
        $count[$did][$d] = ($count[$did][$d] ?? 0) + 1;
    }
    $out = [];
    foreach ($count as $did => $byDate) {
        $out[(int)$did] = ['max' => max($byDate), 'days' => count($byDate)];
    }
    return $out;
}

/**
 * How far a weekday's standing book has been from what was actually ordered, over the last
 * clean same weekdays (weighted absolute error and bias). firm under 3%, usually under 8%,
 * extras otherwise; null when there are too few dates to say.
 *
 * @return array{word:?string,wape:?float,bias:?float,n:int}
 */
function bakery_planning_reliability(array $series, int $dow, string $before, array $th): array
{
    $dates = bakery_planning_clean_dates($series, $before, $dow, (int)$th['typical_dates']);
    $abs = 0;
    $signed = 0;
    $actual = 0;
    foreach ($dates as $d) {
        $f = (int)$series[$d]['standing_pcs_forecast'];
        $a = (int)$series[$d]['pcs'];
        $abs += abs($f - $a);
        $signed += $f - $a;
        $actual += $a;
    }
    $n = count($dates);
    if ($n < (int)$th['typical_min'] || $actual <= 0) {
        return ['word' => null, 'wape' => null, 'bias' => null, 'n' => $n];
    }
    $wape = $abs / $actual;
    $word = $wape < (float)$th['reliability_firm'] ? 'firm' : ($wape < (float)$th['reliability_usual'] ? 'usually' : 'extras');
    return ['word' => $word, 'wape' => round($wape, 4), 'bias' => round($signed / $actual, 4), 'n' => $n];
}

/**
 * Customers whose first non-carry order in the loaded window falls on or after $since.
 * The window starts 84 days back, so "new" means no order in the 84 days before that.
 *
 * @return array<int,string> customer_id => first order date
 */
function bakery_planning_new_customers(array $orders, string $modelFrom, string $since): array
{
    $first = [];
    foreach ($orders as $o) {
        if (bakery_planning_is_carry($o) || (int)$o['pcs'] <= 0) {
            continue;
        }
        $cid = (int)$o['customer_id'];
        $d = (string)$o['order_date'];
        if (!isset($first[$cid]) || $d < $first[$cid]) {
            $first[$cid] = $d;
        }
    }
    $out = [];
    foreach ($first as $cid => $d) {
        if ($d >= $since && $d > $modelFrom) {
            $out[$cid] = $d;
        }
    }
    return $out;
}

/**
 * What the orders say to make for one delivery date, per product. Dated beats standing per
 * customer: a customer with a dated (non-carry) order counts its stored lines; a customer
 * with no order counts standing only on a forecast date (after the horizon, or a horizon
 * date the generator has not filled), and is counted as missing on a generated date.
 * Carry targets are kept apart. Store credit never counts (L7 holds no credit lines).
 *
 * $core keys: customers, orders_idx, lines_by_order, lines_from, lines_to, standing,
 * absence, series. Pure: no database.
 *
 * @return array{date:string,basis:string,products:array<int,int>,dated_products:array<int,int>,
 *   forecast_products:array<int,int>,dated_pcs:int,forecast_pcs:int,customers:int,missing:int,
 *   missing_pcs:int,carry_orders:int,carry_pcs:int,unrouted:int,unrouted_pcs:int,removed_open:int,
 *   removed_pcs:int,no_lines_pcs:int,shell:int,shell_pcs:int,by_customer:array<int,array{pcs:int,basis:string,driver_id:?int,routed:bool,removed?:bool,products:array<int,int>}>}
 */
function bakery_planning_demand_for_date(array $core, string $d, string $today, string $horizonEnd): array
{
    $dow = bakery_planning_dow($d);
    $isPast = $d < $today;
    $forecastDate = !$isPast && ($d > $horizonEnd || !empty($core['series'][$d]['not_generated']));
    $linesLoaded = $d >= (string)($core['lines_from'] ?? '9999') && $d <= (string)($core['lines_to'] ?? '0000');
    $out = [
        'date' => $d,
        'basis' => $isPast ? 'past' : ($forecastDate ? 'forecast' : 'committed'),
        'products' => [],
        'dated_products' => [],
        'forecast_products' => [],
        'dated_pcs' => 0,
        'forecast_pcs' => 0,
        'customers' => 0,
        'missing' => 0,
        'missing_pcs' => 0,
        'carry_orders' => 0,
        'carry_pcs' => 0,
        'unrouted' => 0,
        'unrouted_pcs' => 0,
        'removed_open' => 0,
        'removed_pcs' => 0,
        'no_lines_pcs' => 0,
        'shell' => 0,
        'shell_pcs' => 0,
        'by_customer' => [],
    ];
    $standing = $core['standing'] ?? [];
    $cids = array_keys($core['customers'] ?? []);
    foreach (($core['orders_idx'] ?? []) as $cid => $byDate) {
        if (isset($byDate[$d]) && !isset(($core['customers'] ?? [])[$cid])) {
            $cids[] = (int)$cid;
        }
    }
    foreach ($cids as $cid) {
        $cid = (int)$cid;
        $order = $core['orders_idx'][$cid][$d] ?? null;
        if ($order !== null && bakery_planning_is_carry($order)) {
            $out['carry_orders']++;
            $out['carry_pcs'] += (int)$order['pcs'];
            continue;
        }
        // A credit-only order is a dated zero, as operating demand counts it
        // (includes/demand_review.php): only an order with no line at all is a shell.
        $shell = $order !== null && (int)$order['pcs'] <= 0 && (int)($order['n_lines'] ?? 0) === 0
            && (int)($order['credit_lines'] ?? 0) === 0
            && (int)($order['standing_fill_blocked'] ?? 0) !== 1;
        if ($order !== null && !$shell) {
            $pcs = (int)$order['pcs'];
            if ($pcs <= 0) {
                // A staff skip or an emptied order: its zeros win over standing.
                continue;
            }
            $products = [];
            if ($linesLoaded) {
                foreach ($core['lines_by_order'][(int)$order['id']] ?? [] as $line) {
                    $q = (int)$line['quantity'];
                    if ($q > 0) {
                        $pid = (int)$line['product_id'];
                        $products[$pid] = ($products[$pid] ?? 0) + $q;
                    }
                }
            } else {
                $out['no_lines_pcs'] += $pcs;
            }
            foreach ($products as $pid => $q) {
                $out['products'][$pid] = ($out['products'][$pid] ?? 0) + $q;
                $out['dated_products'][$pid] = ($out['dated_products'][$pid] ?? 0) + $q;
            }
            $routed = ($order['assignment_id'] ?? null) !== null;
            if (!$routed && ($order['removal_id'] ?? null) !== null) {
                $out['removed_open']++;
                $out['removed_pcs'] += $pcs;
            } elseif (!$routed) {
                $out['unrouted']++;
                $out['unrouted_pcs'] += $pcs;
            }
            $out['dated_pcs'] += $pcs;
            $out['customers']++;
            $out['by_customer'][$cid] = [
                'pcs' => $pcs,
                'basis' => 'dated',
                'driver_id' => $routed && ($order['driver_id'] ?? null) !== null ? (int)$order['driver_id'] : null,
                'routed' => $routed,
                'removed' => !$routed && ($order['removal_id'] ?? null) !== null,
                'products' => $products,
            ];
            continue;
        }
        if ($isPast) {
            continue;
        }
        $pcs = (int)($standing['pcs'][$cid][$dow] ?? 0);
        if ($pcs <= 0 || !($standing['active'][$cid] ?? true) || bakery_planning_is_absent($core['absence'] ?? [], $cid, $d)) {
            continue;
        }
        if ($shell) {
            // An order with no lines yet: generation adds the standing lines on its next run,
            // and Daily Production already counts them. Counted as standing, labelled apart.
            $out['shell']++;
            $out['shell_pcs'] += $pcs;
        } elseif (!$forecastDate) {
            $out['missing']++;
            $out['missing_pcs'] += $pcs;
            continue;
        }
        $products = [];
        foreach ($standing['qty'][$cid][$dow] ?? [] as $pid => $q) {
            if ((int)$q > 0) {
                $products[(int)$pid] = (int)$q;
                $out['products'][(int)$pid] = ($out['products'][(int)$pid] ?? 0) + (int)$q;
                $out['forecast_products'][(int)$pid] = ($out['forecast_products'][(int)$pid] ?? 0) + (int)$q;
            }
        }
        $driver = $standing['route'][$cid][$dow] ?? null;
        if ($shell && ($order['assignment_id'] ?? null) !== null) {
            $driver = ($order['driver_id'] ?? null) !== null ? (int)$order['driver_id'] : $driver;
        }
        $out['forecast_pcs'] += $pcs;
        $out['customers']++;
        $out['by_customer'][$cid] = [
            'pcs' => $pcs,
            'basis' => $shell ? 'shell' : 'forecast',
            'driver_id' => $driver !== null ? (int)$driver : null,
            'routed' => $driver !== null,
            'products' => $products,
        ];
    }
    return $out;
}

/**
 * Pieces grouped by product line, dough type and product, in the bakery's line order.
 *
 * @param array<int,int> $products product_id => pieces
 * @return list<array{line:string,family:string,pcs:int,doughs:list<array{dough:string,pcs:int,products:list<array{id:int,name:string,pcs:int}>}>}>
 */
function bakery_planning_group_products(array $products, array $meta): array
{
    $lines = [];
    foreach ($products as $pid => $q) {
        $q = (int)$q;
        if ($q <= 0) {
            continue;
        }
        $p = $meta[(int)$pid] ?? ['name' => '#' . (int)$pid, 'line' => '', 'line_sort' => 999, 'dough' => '', 'family' => 'daily'];
        $line = (string)$p['line'] !== '' ? (string)$p['line'] : '';
        $dough = (string)$p['dough'] !== '' ? (string)$p['dough'] : '';
        if (!isset($lines[$line])) {
            $lines[$line] = ['line' => $line, 'family' => (string)($p['family'] ?? 'daily'), 'sort' => (int)($p['line_sort'] ?? 999), 'pcs' => 0, 'doughs' => []];
        }
        $lines[$line]['pcs'] += $q;
        if (!isset($lines[$line]['doughs'][$dough])) {
            $lines[$line]['doughs'][$dough] = ['dough' => $dough, 'pcs' => 0, 'products' => []];
        }
        $lines[$line]['doughs'][$dough]['pcs'] += $q;
        $lines[$line]['doughs'][$dough]['products'][] = ['id' => (int)$pid, 'name' => (string)$p['name'], 'pcs' => $q];
    }
    uasort($lines, static function ($a, $b) {
        return [$a['sort'], $a['line'] === '' ? 1 : 0, $a['line']] <=> [$b['sort'], $b['line'] === '' ? 1 : 0, $b['line']];
    });
    $out = [];
    foreach ($lines as $l) {
        $doughs = array_values($l['doughs']);
        usort($doughs, static function ($a, $b) {
            return [$b['pcs'], $a['dough']] <=> [$a['pcs'], $b['dough']];
        });
        foreach ($doughs as &$dg) {
            usort($dg['products'], static function ($a, $b) {
                return [$b['pcs'], $a['name']] <=> [$a['pcs'], $b['name']];
            });
        }
        unset($dg);
        unset($l['sort']);
        $l['doughs'] = $doughs;
        $out[] = $l;
    }
    return $out;
}

/**
 * The rail rules each lens shows. null shows every rule; an empty list hides the rail.
 *
 * @return list<string>|null
 */
function bakery_planning_lens_rules(string $lens): ?array
{
    switch ($lens) {
        case 'today':
            return ['R1', 'R2', 'R3a', 'R4', 'T15', 'NG'];
        case 'plan':
            return ['R3a', 'R3b', 'R5', 'T10', 'R6', 'R7', 'R8', 'R10', 'R11', 'R12', 'T21', 'I9', 'NG'];
        case 'kitchen':
            return [];
        case 'results':
            return ['R1', 'R5', 'T10', 'R6', 'R9', 'I9', 'T21'];
        default:
            return null;
    }
}

/** Insights for one lens. Today keeps only items dated on or before D+1 for the date rules. */
function bakery_planning_lens_insights(array $insights, string $lens, string $D): array
{
    $rules = bakery_planning_lens_rules($lens);
    if ($rules === null) {
        return $insights;
    }
    $allow = array_fill_keys($rules, true);
    $tomorrow = bakery_planning_add_days($D, 1);
    $out = [];
    foreach ($insights as $item) {
        $rule = (string)($item['rule'] ?? '');
        if (!isset($allow[$rule])) {
            continue;
        }
        if ($lens === 'today' && in_array($rule, ['R3a', 'R4'], true) && ($item['date'] ?? null) !== null && (string)$item['date'] > $tomorrow) {
            continue;
        }
        $out[] = $item;
    }
    return $out;
}

/**
 * Demand for several delivery dates, each computed once per request.
 *
 * @param list<string> $dates
 * @return array<string,array> date => bakery_planning_demand_for_date()
 */
function bakery_planning_demand_dates(array $m, array $dates): array
{
    $out = [];
    foreach ($dates as $d) {
        $out[$d] = bakery_planning_demand_for_date($m['core'] ?? [], $d, (string)$m['today'], (string)$m['horizon_end']);
    }
    return $out;
}

/**
 * Bake runs whose bake date falls in [$bakeFrom, $bakeTo], both families, from the
 * production cadence (Friday's daily run covers Saturday, Sunday and Monday; Sour Flour
 * bakes Tuesday for Wednesday to Friday). Pieces come from the console's own demand rule
 * (dated beats standing, carries apart); nothing here calls the Production builders.
 * A family's pieces are its products' pieces; date-wide flags stay on the date.
 *
 * @return list<array{bake_date:string,family:string,covers:list<string>,holiday_bake:bool,
 *   pcs:int,dated_pcs:int,forecast_pcs:int,unrouted_pcs:int,removed_pcs:int,shell_pcs:int,basis:string,
 *   products:array<int,int>,by_date:array<string,array{pcs:int,dated_pcs:int,forecast_pcs:int,basis:string,holiday:bool}>,
 *   groups:list<array>}>
 */
function bakery_planning_kitchen_runs(array $m, string $bakeFrom, string $bakeTo, ?array $demand = null): array
{
    $meta = $m['lens_data']['products'] ?? [];
    $families = [BAKERY_PRODUCTION_CADENCE_DAILY, BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR];
    $runs = [];
    $need = [];
    foreach (bakery_planning_date_range($bakeFrom, $bakeTo) as $b) {
        foreach ($families as $family) {
            $covers = bakery_production_cadence_cover_dates($family, $b);
            if ($covers === []) {
                continue;
            }
            $runs[] = ['bake_date' => $b, 'family' => $family, 'covers' => array_values($covers)];
            foreach ($covers as $d) {
                $need[$d] = true;
            }
        }
    }
    $missingDates = array_values(array_diff(array_keys($need), array_keys($demand ?? [])));
    sort($missingDates);
    $demand = ($demand ?? []) + bakery_planning_demand_dates($m, $missingDates);
    $familyOf = static function (int $pid) use ($meta): string {
        return (string)($meta[$pid]['family'] ?? BAKERY_PRODUCTION_CADENCE_DAILY);
    };
    $out = [];
    foreach ($runs as $run) {
        $family = $run['family'];
        $row = $run + [
            'holiday_bake' => bakery_planning_is_holiday($run['bake_date']),
            'pcs' => 0,
            'dated_pcs' => 0,
            'forecast_pcs' => 0,
            'unrouted_pcs' => 0,
            'removed_pcs' => 0,
            'shell_pcs' => 0,
            'basis' => 'committed',
            'products' => [],
            'by_date' => [],
            'groups' => [],
        ];
        $bases = [];
        foreach ($run['covers'] as $d) {
            $dm = $demand[$d];
            $day = ['pcs' => 0, 'dated_pcs' => 0, 'forecast_pcs' => 0, 'basis' => (string)$dm['basis'], 'holiday' => bakery_planning_is_holiday($d)];
            foreach ($dm['dated_products'] as $pid => $q) {
                if ($familyOf((int)$pid) === $family) {
                    $day['dated_pcs'] += (int)$q;
                    $row['products'][(int)$pid] = ($row['products'][(int)$pid] ?? 0) + (int)$q;
                }
            }
            foreach ($dm['forecast_products'] as $pid => $q) {
                if ($familyOf((int)$pid) === $family) {
                    $day['forecast_pcs'] += (int)$q;
                    $row['products'][(int)$pid] = ($row['products'][(int)$pid] ?? 0) + (int)$q;
                }
            }
            foreach ($dm['by_customer'] as $c) {
                $famPcs = 0;
                foreach ($c['products'] as $pid => $q) {
                    if ($familyOf((int)$pid) === $family) {
                        $famPcs += (int)$q;
                    }
                }
                if ($c['basis'] === 'dated' && !$c['routed'] && !empty($c['removed'])) {
                    $row['removed_pcs'] += $famPcs;
                } elseif ($c['basis'] === 'dated' && !$c['routed']) {
                    $row['unrouted_pcs'] += $famPcs;
                } elseif ($c['basis'] === 'shell') {
                    $row['shell_pcs'] += $famPcs;
                }
            }
            $day['pcs'] = $day['dated_pcs'] + $day['forecast_pcs'];
            $row['dated_pcs'] += $day['dated_pcs'];
            $row['forecast_pcs'] += $day['forecast_pcs'];
            $row['by_date'][$d] = $day;
            if ($day['pcs'] > 0) {
                $bases[$day['basis'] === 'forecast' && $day['dated_pcs'] > 0 ? 'mixed' : $day['basis']] = true;
            }
        }
        $row['pcs'] = $row['dated_pcs'] + $row['forecast_pcs'];
        if (count($bases) > 1) {
            $row['basis'] = 'mixed';
        } elseif ($bases !== []) {
            $row['basis'] = (string)array_key_first($bases);
        } else {
            $row['basis'] = $run['bake_date'] < (string)$m['today'] ? 'past' : 'committed';
        }
        $row['groups'] = bakery_planning_group_products($row['products'], $meta);
        $out[] = $row;
    }
    return $out;
}

