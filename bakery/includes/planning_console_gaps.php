<?php
/**
 * Planning Console, part 10 of 16: 4.7b Planning gaps, keep table, generation check, data-quality lists.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.7b Planning gaps, keep table, generation check, data-quality lists.
 * Pure: they read $m (or the drawer model) and never query.
 * --------------------------------------------------------------------- */

/** Next 7 delivery days for the gaps list: D..D+6, never before today. */
function bakery_planning_gaps_dates(array $m): array
{
    $today = (string)($m['today'] ?? date('Y-m-d'));
    $D = (string)($m['req']['date'] ?? $m['D'] ?? $today);
    if ($D < $today) {
        return [];
    }
    return bakery_planning_date_range($D, bakery_planning_add_days($D, 6));
}

/**
 * One list for the next 7 days: orders with no driver, and drivers with no order.
 * Drop follows R3a kind=drop. A dated order set to 0 is not a Drop.
 *
 * @return array{dates:list<string>,before_today:bool,order_no_driver:list<array>,driver_no_order:list<array>}
 */
function bakery_planning_gaps_model(array $m): array
{
    $today = (string)($m['today'] ?? date('Y-m-d'));
    $D = (string)($m['req']['date'] ?? $m['D'] ?? $today);
    $core = $m['core'] ?? [];
    $rows = $core['rows_all'] ?? ($m['rows'] ?? []);
    $standing = $core['standing'] ?? ($m['standing'] ?? []);
    $usual = $core['usual'] ?? ($m['usual'] ?? []);
    $drivers = $m['drivers'] ?? [];
    $dates = bakery_planning_gaps_dates($m);
    $r3a = [];
    foreach ($m['insights'] ?? [] as $item) {
        if (($item['rule'] ?? '') === 'R3a') {
            $r3a[(int)($item['customer_id'] ?? 0) . '-' . (int)($item['dow'] ?? 0)] = $item;
        }
    }
    $orderNoDriver = [];
    $driverNoOrder = [];
    foreach ($rows as $cid => $row) {
        $cid = (int)$cid;
        $cust = $row['customer'] ?? [];
        if ((int)($cust['is_active'] ?? 0) !== 1) {
            continue;
        }
        $name = (string)($cust['name'] ?? ('#' . $cid));
        foreach ($dates as $d) {
            $cell = $row['cells'][$d] ?? null;
            if (!is_array($cell)) {
                continue;
            }
            $state = (string)($cell['state'] ?? '');
            if (in_array($state, ['inactive', 'skipped', 'carry', 'planned'], true)) {
                continue;
            }
            $dow = (int)($cell['dow'] ?? bakery_planning_dow($d));
            $standingPcs = (int)($cell['standing_pcs'] ?? 0);
            $eff = (int)($cell['eff_qty'] ?? 0);
            $hasDriver = ($cell['driver_id'] ?? null) !== null;
            $standingDriver = $standing['route'][$cid][$dow] ?? null;
            $pieces = $eff > 0 ? $eff : $standingPcs;
            $zeroedDated = ($cell['order_id'] ?? null) !== null && (int)($cell['dated_pcs'] ?? 0) === 0;

            $needsRoute = $pieces > 0 && !$hasDriver && $state !== 'removed_open'
                && ($state === 'unrouted' || !empty($cell['marks']['no_route']) || ($state === 'missing' && $standingDriver === null)
                    || ($state === 'forecast' && $standingDriver === null));
            if ($needsRoute) {
                $datedOpen = ($cell['order_id'] ?? null) !== null && ($cell['assignment_id'] ?? null) === null
                    && empty($cell['forecast_only']);
                $decide = $usual[$cid][$dow] ?? null;
                $suggest = null;
                if (is_array($decide) && ($decide['status'] ?? '') === 'add'
                    && ($decide['reason_key'] ?? '') === 'standing_routes.reason_usual'
                    && ($decide['suggest_driver_id'] ?? null) !== null
                    && empty($drivers[(int)$decide['suggest_driver_id']]['archived'])) {
                    $suggest = (int)$decide['suggest_driver_id'];
                }
                $insight = $r3a[$cid . '-' . $dow] ?? null;
                $kind = is_array($insight) ? (string)($insight['kind'] ?? '') : '';
                $drops = [];
                $action = null;
                if (!$datedOpen && !$zeroedDated && $standingPcs > 0 && ($cell['order_id'] ?? null) === null) {
                    if ($kind === 'drop') {
                        foreach ($standing['qty'][$cid][$dow] ?? [] as $pid => $q) {
                            if ((int)$q > 0) {
                                $drops[] = bakery_planning_action_save_order($cid, (int)$pid, $dow, 0);
                            }
                        }
                    } elseif ($kind === 'route' && $suggest !== null) {
                        $action = bakery_planning_action_save_route($cid, $suggest, $dow);
                    }
                }
                $orderNoDriver[] = [
                    'customer_id' => $cid,
                    'name' => $name,
                    'date' => $d,
                    'dow' => $dow,
                    'pieces' => $pieces,
                    'dated' => $datedOpen || $zeroedDated,
                    'suggest_driver_id' => $suggest,
                    'suggest_driver' => $suggest !== null ? (string)($drivers[$suggest]['name'] ?? ('#' . $suggest)) : null,
                    'action' => $action,
                    'drops' => $drops,
                    'kind' => $kind,
                ];
            }

            $routeNoOrder = $standingDriver !== null && $standingPcs <= 0 && ($cell['order_id'] ?? null) === null
                && in_array($state, ['route_empty', 'none', 'empty', 'forecast'], true);
            if ($state === 'route_empty' || $routeNoOrder || ($zeroedDated && ($hasDriver || $standingDriver !== null))) {
                $driverNoOrder[] = [
                    'customer_id' => $cid,
                    'name' => $name,
                    'date' => $d,
                    'dow' => $dow,
                    'pieces' => $standingPcs,
                    'driver_id' => $hasDriver ? (int)$cell['driver_id'] : (int)$standingDriver,
                    'dated_zero' => $zeroedDated,
                    'drops' => [],
                ];
            }
        }
    }
    return [
        'dates' => $dates,
        'before_today' => $D < $today,
        'order_no_driver' => $orderNoDriver,
        'driver_no_order' => $driverNoOrder,
    ];
}

/**
 * Ordered, kept and credited per customer and weekday over the sell-through window.
 * Sorted by the lowest keep rate. Fewer than 8 closed stops is marked thin.
 *
 * @return list<array{customer_id:int,name:string,dow:int,n:int,ordered:int,kept:int,credited:int,keep_pct:?int,thin:bool}>
 */
function bakery_planning_keep_table(array $m): array
{
    $th = ($m['th'] ?? []) + bakery_planning_thresholds();
    $core = $m['core'] ?? [];
    $orders = $core['orders'] ?? ($m['orders'] ?? []);
    $customers = $core['customers'] ?? ($m['customers'] ?? []);
    $D = (string)($m['req']['date'] ?? $m['D'] ?? ($m['today'] ?? date('Y-m-d')));
    $today = (string)($m['today'] ?? date('Y-m-d'));
    $histEnd = bakery_planning_hist_end($D, $today);
    $lookFrom = bakery_planning_add_days($histEnd, 1);
    $sellFrom = bakery_planning_add_days($lookFrom, -(int)$th['sell_window_days']);
    $sell = [];
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if (bakery_planning_is_carry($o) || $d < $sellFrom || $d > $histEnd
            || !bakery_planning_order_confirmed($o) || ($o['delivered_pieces'] ?? null) === null) {
            continue;
        }
        $cid = (int)$o['customer_id'];
        if ((int)($customers[$cid]['is_active'] ?? 1) !== 1) {
            continue;
        }
        $dow = bakery_planning_dow($d);
        $credited = (int)($o['credits_taken_back'] ?? 0);
        $kept = (int)$o['delivered_pieces'] - $credited;
        $sell[$cid][$dow]['n'] = ($sell[$cid][$dow]['n'] ?? 0) + 1;
        $sell[$cid][$dow]['ordered'] = ($sell[$cid][$dow]['ordered'] ?? 0) + (int)$o['pcs'];
        $sell[$cid][$dow]['kept'] = ($sell[$cid][$dow]['kept'] ?? 0) + $kept;
        $sell[$cid][$dow]['credited'] = ($sell[$cid][$dow]['credited'] ?? 0) + $credited;
    }
    $rows = [];
    foreach ($sell as $cid => $byDow) {
        foreach ($byDow as $dow => $s) {
            $ordered = (int)$s['ordered'];
            if ($ordered <= 0) {
                continue;
            }
            $n = (int)$s['n'];
            $kept = (int)$s['kept'];
            $rows[] = [
                'customer_id' => (int)$cid,
                'name' => (string)($customers[$cid]['name'] ?? ('#' . $cid)),
                'dow' => (int)$dow,
                'n' => $n,
                'ordered' => $ordered,
                'kept' => $kept,
                'credited' => (int)$s['credited'],
                'keep_pct' => (int)round(100 * $kept / $ordered),
                'thin' => $n < (int)$th['sell_min_stops'],
            ];
        }
    }
    usort($rows, static function ($a, $b) {
        return [$a['keep_pct'], $a['name'], $a['dow']] <=> [$b['keep_pct'], $b['name'], $b['dow']];
    });
    return $rows;
}

/**
 * Standing customers expected vs dated orders generated, D..D+6.
 *
 * @return list<array{date:string,expected:int,generated:int,missing:int,not_generated:bool,called_out:bool}>
 */
function bakery_planning_generation_week(array $m): array
{
    $core = $m['core'] ?? [];
    $series = $core['series'] ?? ($m['series'] ?? []);
    $today = (string)($m['today'] ?? date('Y-m-d'));
    $D = (string)($m['req']['date'] ?? $today);
    $horizonEnd = (string)($m['horizon_end'] ?? bakery_planning_add_days($today, 6));
    $from = $D >= $today ? $D : $today;
    $out = [];
    foreach (bakery_planning_date_range($from, bakery_planning_add_days($from, 6)) as $d) {
        $agg = $series[$d] ?? [];
        $expected = (int)($agg['expected_customers'] ?? 0);
        $generated = (int)($agg['expected_with_order'] ?? 0);
        $afterHorizon = $d > $horizonEnd;
        $missing = $afterHorizon ? 0 : max(0, $expected - $generated);
        $notGen = !$afterHorizon && !empty($agg['not_generated']);
        $out[] = [
            'date' => $d,
            'expected' => $expected,
            'generated' => $generated,
            'missing' => $missing,
            'not_generated' => $notGen,
            'not_generated_yet' => $afterHorizon,
            'called_out' => !$afterHorizon && ($notGen || $missing > 0),
        ];
    }
    return $out;
}

/**
 * R11 lists from data already loaded. Each row names where it is fixed.
 *
 * @return array{route_order:list<array>,location:list<array>,inactive:list<array>,dups:list<array>}
 */
function bakery_planning_quality_lists(array $m): array
{
    $core = $m['core'] ?? [];
    $standing = $core['standing'] ?? ($m['standing'] ?? []);
    $customers = $core['customers'] ?? ($m['customers'] ?? []);
    $drivers = $m['drivers'] ?? [];
    $nameOf = static function (int $cid) use ($customers): string {
        return (string)($customers[$cid]['name'] ?? ('#' . $cid));
    };
    $driverName = static function (int $id) use ($drivers): string {
        return (string)($drivers[$id]['name'] ?? ('#' . $id));
    };
    $routeOrder = [];
    foreach ($standing['route_order_null_rows'] ?? [] as $r) {
        $cid = (int)$r['cid'];
        $routeOrder[] = [
            'customer_id' => $cid,
            'name' => $nameOf($cid),
            'dow' => (int)$r['dow'],
            'driver_id' => (int)$r['driver_id'],
            'driver' => $driverName((int)$r['driver_id']),
            'href' => bakery_planning_link('standing_routes', ['view' => 'stores']),
        ];
    }
    $location = [];
    $inactive = [];
    foreach ($customers as $cid => $cust) {
        $cid = (int)$cid;
        if ((int)($cust['is_active'] ?? 0) === 1) {
            if (!empty($standing['route'][$cid]) && (empty($cust['has_geo']) || ($cust['zone_id'] ?? null) === null)) {
                $location[] = [
                    'customer_id' => $cid,
                    'name' => $nameOf($cid),
                    'no_geo' => empty($cust['has_geo']),
                    'no_zone' => ($cust['zone_id'] ?? null) === null,
                    'href' => bakery_planning_link('customers', ['q' => $nameOf($cid), 'highlight' => $cid]),
                    'zone_href' => bakery_planning_link('zones'),
                ];
            }
        } else {
            $pcs = array_sum(array_map('intval', $standing['pcs'][$cid] ?? []));
            if ($pcs > 0) {
                $inactive[] = [
                    'customer_id' => $cid,
                    'name' => $nameOf($cid),
                    'pieces' => $pcs,
                    'href' => bakery_planning_link('som', ['customer_id' => $cid, 'day' => 1]),
                ];
            }
        }
    }
    $dups = [];
    foreach ($standing['dups'] ?? [] as $dup) {
        $cid = (int)$dup['cid'];
        $dups[] = [
            'customer_id' => $cid,
            'name' => $nameOf($cid),
            'dow' => (int)$dup['dow'],
            'count' => count($dup['drivers']),
            'href' => bakery_planning_link('standing_routes', ['view' => 'stores']),
        ];
    }
    return [
        'route_order' => $routeOrder,
        'location' => $location,
        'inactive' => $inactive,
        'dups' => $dups,
    ];
}

function bakery_planning_render_gaps(array $m): string
{
    $h = 'bakery_planning_h';
    $g = bakery_planning_gaps_model($m);
    $html = '<section class="pc-section pc-gaps" aria-labelledby="pc-gaps-title">'
        . '<h2 class="pc-h2" id="pc-gaps-title">' . $h(bakery_t('planning_console.gaps_title')) . '</h2>'
        . '<p class="pc-note">' . $h(bakery_t('planning_console.gaps_note')) . '</p>';
    if (!empty($g['before_today'])) {
        $html .= '<p class="pc-note"><a class="pc-link" href="' . $h(bakery_planning_self_link($m, ['lens' => 'plan', 'date' => (string)$m['today']])) . '">'
            . $h(bakery_t('planning_console.gaps_open_today')) . '</a></p>';
        return $html . '</section>';
    }
    $html .= '<h3>' . $h(bakery_t('planning_console.gaps_order_no_driver')) . '</h3>';
    if ($g['order_no_driver'] === []) {
        $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.gaps_none')) . '</p>';
    } else {
        $html .= '<ul class="pc-gaps__list">';
        foreach ($g['order_no_driver'] as $row) {
            $html .= '<li class="pc-gaps__row" data-customer="' . (int)$row['customer_id'] . '" data-date="' . $h($row['date']) . '">';
            $html .= '<p><a class="pc-link" href="' . $h(bakery_planning_link('hub', ['customer_id' => (int)$row['customer_id'], 'date' => (string)$row['date']])) . '">'
                . $h($row['name']) . '</a> · ' . $h(bakery_planning_date_label((string)$row['date']))
                . ' · ' . $h(bakery_planning_n('pieces', (int)$row['pieces'])) . '</p>';
            if (!empty($row['dated'])) {
                $html .= '<p class="pc-links"><a class="pc-btn" href="' . $h(bakery_planning_link('driver_assignment', ['date' => (string)$row['date'], 'filter' => 'unassigned'])) . '">'
                    . $h(bakery_t('planning_console.gaps_dated_driver')) . '</a></p>';
            } elseif (!empty($row['drops'])) {
                $payloads = [];
                foreach ($row['drops'] as $drop) {
                    $payloads[] = $drop['payload'];
                }
                $confirm = bakery_t('planning_console.confirm_drop_standing', [
                    'customer' => (string)$row['name'],
                    'day' => bakery_planning_day_param((int)$row['dow']),
                    'pieces' => bakery_planning_n('pieces', (int)$row['pieces']),
                ]);
                $html .= '<p><button type="button" class="pc-btn pc-btn--danger" data-pc-drop="'
                    . $h(json_encode($payloads, JSON_UNESCAPED_UNICODE)) . '" data-pc-endpoint="som" data-confirm="'
                    . $h($confirm) . '">' . $h(bakery_t('planning_console.action_drop')) . '</button></p>';
            } elseif (is_array($row['action'])) {
                $html .= '<p>' . bakery_planning_render_action([
                    'action' => 'save_route',
                    'endpoint' => 'routes',
                    'payload' => $row['action']['payload'],
                    'label_key' => 'planning_console.action_route_it',
                    'label_params' => ['driver' => (string)$row['suggest_driver']],
                ]) . '</p>';
            } else {
                $href = bakery_planning_link('self', [
                    'lens' => (string)($m['lens'] ?? 'plan'),
                    'date' => (string)($m['req']['date'] ?? $row['date']),
                    'customer_id' => (int)$row['customer_id'],
                    'on' => (string)$row['date'],
                ]);
                $html .= '<p><a class="pc-btn" data-pc-open-drawer data-customer="' . (int)$row['customer_id'] . '" data-date="'
                    . $h($row['date']) . '" href="' . $h($href) . '">' . $h(bakery_t('planning_console.action_set_driver_for', [
                        'customer' => (string)$row['name'],
                        'date' => bakery_planning_date_label((string)$row['date']),
                    ])) . '</a></p>';
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
    }
    $html .= '<h3>' . $h(bakery_t('planning_console.gaps_driver_no_order')) . '</h3>';
    if ($g['driver_no_order'] === []) {
        $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.gaps_none')) . '</p>';
    } else {
        $html .= '<ul class="pc-gaps__list">';
        foreach ($g['driver_no_order'] as $row) {
            $html .= '<li class="pc-gaps__row" data-customer="' . (int)$row['customer_id'] . '" data-date="' . $h($row['date']) . '">';
            $html .= '<p><a class="pc-link" href="' . $h(bakery_planning_link('hub', ['customer_id' => (int)$row['customer_id'], 'date' => (string)$row['date']])) . '">'
                . $h($row['name']) . '</a> · ' . $h(bakery_planning_date_label((string)$row['date']))
                . ' · ' . $h(bakery_planning_driver_name($m, (int)$row['driver_id'])) . '</p>';
            $links = [
                bakery_planning_link_pair('standing_routes', ['view' => 'stores']),
                bakery_planning_link_pair('som', ['customer_id' => (int)$row['customer_id'], 'day' => (int)$row['dow']]),
            ];
            if (!empty($row['dated_zero'])) {
                $links[] = bakery_planning_link_pair('driver_assignment', ['date' => (string)$row['date']]);
            }
            $html .= bakery_planning_render_links($links);
            $html .= '</li>';
        }
        $html .= '</ul>';
    }
    return $html . '</section>';
}

function bakery_planning_render_generation_week(array $m): string
{
    $h = 'bakery_planning_h';
    $days = bakery_planning_generation_week($m);
    $html = '<section class="pc-section pc-genweek" aria-labelledby="pc-genweek-title">'
        . '<h2 class="pc-h2" id="pc-genweek-title">' . $h(bakery_t('planning_console.genweek_title')) . '</h2>'
        . '<div class="pc-table-wrap"><table class="pc-table"><thead><tr>'
        . '<th scope="col">' . $h(bakery_t('planning_console.genweek_day')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.genweek_expected')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.genweek_generated')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.genweek_missing')) . '</th>'
        . '</tr></thead><tbody>';
    foreach ($days as $day) {
        $cls = !empty($day['called_out']) ? ' class="pc-genweek--missing"' : '';
        $html .= '<tr' . $cls . '><th scope="row">' . $h(bakery_planning_date_label((string)$day['date'])) . '</th>'
            . '<td>' . (int)$day['expected'] . '</td>'
            . '<td>' . (int)$day['generated'] . '</td>'
            . '<td>';
        if (!empty($day['not_generated_yet'])) {
            $html .= $h(bakery_t('planning_console.genweek_not_yet'));
        } else {
            $html .= (int)$day['missing'];
            if (!empty($day['called_out'])) {
                $html .= ' <span class="pc-flag pc-flag--warn">' . $h(bakery_t('planning_console.genweek_missing_flag')) . '</span>';
            }
        }
        $html .= '</td></tr>';
    }
    return $html . '</tbody></table></div></section>';
}

function bakery_planning_render_quality_lists(array $m): string
{
    $h = 'bakery_planning_h';
    $q = bakery_planning_quality_lists($m);
    $html = '<section class="pc-section pc-quality" aria-labelledby="pc-quality-title">'
        . '<h2 class="pc-h2" id="pc-quality-title">' . $h(bakery_t('planning_console.rule_r11')) . '</h2>';
    $blocks = [
        'route-order' => ['planning_console.quality_route_order', $q['route_order']],
        'location' => ['planning_console.quality_location', $q['location']],
        'inactive' => ['planning_console.quality_inactive', $q['inactive']],
        'dups' => ['planning_console.quality_dups', $q['dups']],
    ];
    foreach ($blocks as $id => [$titleKey, $rows]) {
        $html .= '<details class="pc-quality__block" id="pc-dq-' . $h($id) . '">'
            . '<summary>' . $h(bakery_t($titleKey, ['count' => count($rows)])) . '</summary>';
        if ($rows === []) {
            $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.quality_none')) . '</p></details>';
            continue;
        }
        $html .= '<ul class="pc-quality__list">';
        foreach ($rows as $row) {
            $html .= '<li>';
            $html .= '<a class="pc-link" href="' . $h((string)$row['href']) . '">' . $h((string)$row['name']) . '</a>';
            if (isset($row['dow'])) {
                $html .= ' · ' . $h(bakery_planning_day_param((int)$row['dow']));
            }
            if (isset($row['driver'])) {
                $html .= ' · ' . $h((string)$row['driver']);
            }
            if (isset($row['pieces'])) {
                $html .= ' · ' . $h(bakery_planning_n('pieces', (int)$row['pieces']));
            }
            if (!empty($row['no_zone']) && !empty($row['zone_href'])) {
                $html .= ' · <a class="pc-link" href="' . $h((string)$row['zone_href']) . '">' . $h(bakery_t('nav.item.zones')) . '</a>';
            }
            $html .= '</li>';
        }
        $html .= '</ul></details>';
    }
    return $html . '</section>';
}

function bakery_planning_render_keep_table(array $m): string
{
    $h = 'bakery_planning_h';
    $rows = bakery_planning_keep_table($m);
    $html = '<section class="pc-section pc-keep" aria-labelledby="pc-keep-title">'
        . '<h2 class="pc-h2" id="pc-keep-title">' . $h(bakery_t('planning_console.keep_title')) . '</h2>'
        . '<p class="pc-note">' . $h(bakery_t('planning_console.keep_note')) . '</p>';
    if ($rows === []) {
        return $html . '<p class="pc-muted">' . $h(bakery_t('planning_console.keep_none')) . '</p></section>';
    }
    $html .= '<div class="pc-table-wrap"><table class="pc-table"><thead><tr>'
        . '<th scope="col">' . $h(bakery_t('planning_console.keep_customer')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.keep_day')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.keep_ordered')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.keep_kept')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.keep_credited')) . '</th>'
        . '<th scope="col">' . $h(bakery_t('planning_console.keep_rate')) . '</th>'
        . '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr' . (!empty($row['thin']) ? ' class="pc-keep--thin"' : '') . '>'
            . '<th scope="row"><a class="pc-link" href="' . $h(bakery_planning_link('hub', ['customer_id' => (int)$row['customer_id'], 'date' => (string)($m['req']['date'] ?? '')])) . '">'
            . $h((string)$row['name']) . '</a></th>'
            . '<td>' . $h(bakery_planning_day_param((int)$row['dow'])) . '</td>'
            . '<td>' . (int)$row['ordered'] . '</td>'
            . '<td>' . (int)$row['kept'] . '</td>'
            . '<td>' . (int)$row['credited'] . '</td>'
            . '<td>' . (int)$row['keep_pct'] . '%';
        if (!empty($row['thin'])) {
            $html .= ' <span class="pc-muted">' . $h(bakery_t('planning_console.keep_few')) . '</span>';
        }
        $html .= '</td></tr>';
    }
    return $html . '</tbody></table></div></section>';
}

function bakery_planning_lapse_html(?array $lapse, ?string $lastConfirmed, int $standingWeek): string
{
    if ($lapse === null) {
        return '';
    }
    $date = $lastConfirmed !== null && $lastConfirmed !== ''
        ? bakery_planning_date_short($lastConfirmed)
        : bakery_t('planning_console.lapse_never');
    $html = '<p class="pc-lapse">' . bakery_planning_h(bakery_t('planning_console.lapse_last', ['date' => $date]));
    if ($standingWeek > 0) {
        $html .= ' · ' . bakery_planning_h(bakery_t('planning_console.lapse_standing', ['pieces' => bakery_planning_n('pieces', $standingWeek)]));
    }
    return $html . '</p>';
}

