<?php
/**
 * Planning Console, part 8 of 16: 4.6 Insight rules.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.6 Insight rules (pure threshold helpers first, so edges are testable)
 * --------------------------------------------------------------------- */

/** R1: null, 'medium' or 'high'. */
function bakery_planning_closeout_severity(int $stops, int $closed, array $th): ?string
{
    if ($stops < (int)$th['closeout_min_stops'] || $stops <= 0) {
        return null;
    }
    if ($closed / $stops >= (float)$th['closeout_low']) {
        return null;
    }
    return $closed === 0 ? 'high' : 'medium';
}

/** T1 */
function bakery_planning_trust_applies(int $closed, int $total, array $th): bool
{
    return $total > 0 && ($closed / $total) < (float)$th['trust_low'];
}

/**
 * R5 lapse test, shared by the insight and the drawer.
 * Active, standing pieces on the books, enough routed stops, and no confirmation in the window.
 */
function bakery_planning_lapse_matches(bool $active, int $weekly, int $routed, int $confirmed, array $th): bool
{
    return $active
        && $weekly > 0
        && $routed >= (int)$th['lapse_routed_min']
        && $confirmed === 0;
}

/** R5 gate: every driver with a stop closed at least the gate share of their own stops. */
function bakery_planning_lapse_gate(array $driverStats, array $th): bool
{
    foreach ($driverStats as $stat) {
        $stops = (int)($stat['stops'] ?? 0);
        if ($stops <= 0) {
            continue;
        }
        if (((int)($stat['closed'] ?? 0) / $stops) < (float)$th['lapse_driver_gate']) {
            return false;
        }
    }
    return true;
}

/** R6 */
function bakery_planning_sell_flag(int $n, float $keptShare, array $th): bool
{
    return $n >= (int)$th['sell_min_stops'] && $keptShare < (float)$th['sell_kept_low'];
}

/** R6 suggested standing: ceil(factor x median(kept per stop) / round) x round. */
function bakery_planning_sell_suggest(array $keptPerStop, array $th): ?int
{
    $median = bakery_planning_median($keptPerStop);
    if ($median === null) {
        return null;
    }
    $round = max(1, (int)$th['sell_round']);
    return (int)(ceil(round((float)$th['sell_factor'] * $median, 6) / $round) * $round);
}

/** R9 */
function bakery_planning_late_flag(int $days, int $late, array $th): bool
{
    return $days >= (int)$th['late_min_days'] && $days > 0 && ($late / $days) >= (float)$th['late_share'];
}

/** R3a: 'drop' or 'route'. */
function bakery_planning_gap_kind(int $orders, int $routed, int $confirmed, array $th): string
{
    return ($orders >= (int)$th['gap_drop_min_orders'] && $routed === 0 && $confirmed === 0) ? 'drop' : 'route';
}

/** R12 with the T22 suppression. Zone fallback, fill and add are never shown. */
function bakery_planning_usual_flag(array $decide, int $standingPcs, ?int $standingDriverId, ?int $newestAssignDriverId): bool
{
    if (($decide['status'] ?? '') !== 'change' || ($decide['reason_key'] ?? '') !== 'standing_routes.reason_usual') {
        return false;
    }
    if ($standingPcs <= 0) {
        return false;
    }
    if ($standingDriverId !== null && $newestAssignDriverId !== null && $newestAssignDriverId === $standingDriverId) {
        return false;
    }
    return true;
}

function bakery_planning_insight(string $rule, string $id, string $severity, string $key, array $params = [], array $extra = []): array
{
    return array_merge([
        'id' => $id,
        'rule' => $rule,
        'severity' => $severity,
        'key' => $key,
        'params' => $params,
        'sub' => [],
        'n' => null,
        'customer_id' => null,
        'date' => null,
        'driver_id' => null,
        'dow' => null,
        'action' => null,
        'links' => [],
    ], $extra);
}

function bakery_planning_money_label(?float $amount): string
{
    if ($amount === null) {
        return bakery_t('route_health.not_recorded');
    }
    return bakery_route_summary_format_money($amount);
}

function bakery_planning_day_name(int $dow, bool $short = false): string
{
    $names = bakery_day_names($short);
    return (string)($names[$dow] ?? (string)$dow);
}

function bakery_planning_is_es(): bool
{
    return function_exists('bakery_locale') && bakery_locale() === 'es';
}

function bakery_planning_lower(string $text): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
}

/**
 * A weekday bound as a mid-sentence :day. Spanish writes it in lower case, and the plural
 * form ("todos los sábados") only changes sábado and domingo. English keeps the name.
 */
function bakery_planning_day_param(int $dow, bool $plural = false): string
{
    $name = bakery_planning_day_name($dow);
    if (!bakery_planning_is_es()) {
        return $name;
    }
    $name = bakery_planning_lower($name);
    if ($plural && substr($name, -1) === 'o') {
        $name .= 's';
    }
    return $name;
}

/** Thousands separator for counts, the same as the money labels. */
function bakery_planning_num(int $n): string
{
    return number_format($n);
}

/**
 * A counted noun phrase ("1 stop", "3 stops", "1 parada"). Every phrase key is listed here so
 * the i18n checks see it.
 */
function bakery_planning_n(string $noun, int $n): string
{
    static $keys = [
        'stops' => ['planning_console.n_stops_one', 'planning_console.n_stops_many'],
        'pieces' => ['planning_console.n_pieces_one', 'planning_console.n_pieces_many'],
        'visits' => ['planning_console.n_visits_one', 'planning_console.n_visits_many'],
        'orders' => ['planning_console.n_orders_one', 'planning_console.n_orders_many'],
        'confirmed' => ['planning_console.n_confirmed_one', 'planning_console.n_confirmed_many'],
        'closed_stops' => ['planning_console.n_closed_stops_one', 'planning_console.n_closed_stops_many'],
        'lines' => ['planning_console.n_lines_one', 'planning_console.n_lines_many'],
        'products' => ['planning_console.n_products_one', 'planning_console.n_products_many'],
    ];
    $pair = $keys[$noun] ?? $keys['pieces'];
    return bakery_t($n === 1 ? $pair[0] : $pair[1], ['count' => bakery_planning_num($n)]);
}

/** True when the catalog (or the English fallback) holds the key. */
function bakery_planning_has_key(string $key): bool
{
    static $en = null;
    $catalog = function_exists('bakery_i18n_catalog') ? bakery_i18n_catalog() : [];
    if (isset($catalog[$key])) {
        return true;
    }
    if ($en === null) {
        $en = function_exists('bakery_load_lang_catalog') ? bakery_load_lang_catalog('en') : [];
    }
    return isset($en[$key]);
}

/**
 * bakery_t with the singular: when :count is exactly 1 and "<key>_one" exists, that key is
 * used (the bakery_t_count convention, with the plural kept on the base key).
 */
function bakery_planning_t(string $key, array $params = []): string
{
    if (array_key_exists('count', $params) && is_numeric($params['count']) && (int)$params['count'] === 1
        && (string)(int)$params['count'] === (string)$params['count'] && bakery_planning_has_key($key . '_one')) {
        return bakery_t($key . '_one', $params);
    }
    return bakery_t($key, $params);
}

/** Month and day: "December 2" in English, "2 de diciembre" in Spanish. */
function bakery_planning_date_short(string $ymd): string
{
    if (bakery_planning_valid_ymd($ymd) === null) {
        return $ymd;
    }
    $dt = new DateTimeImmutable($ymd);
    if (bakery_planning_is_es()) {
        $months = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        return $dt->format('j') . ' de ' . $months[(int)$dt->format('n')];
    }
    return bakery_localized_date_label($dt);
}

/** Weekday and date: "Wed December 2" in English, "mié 2 de diciembre" in Spanish. */
function bakery_planning_date_label(string $ymd): string
{
    if (bakery_planning_valid_ymd($ymd) === null) {
        return $ymd;
    }
    $dow = bakery_planning_day_name(bakery_planning_dow($ymd), true);
    if (bakery_planning_is_es()) {
        $dow = bakery_planning_lower($dow);
    }
    return $dow . ' ' . bakery_planning_date_short($ymd);
}

/** Short date for narrow column heads: "Dec 7" in English, "7 dic" in Spanish. */
function bakery_planning_date_compact(string $ymd): string
{
    if (bakery_planning_valid_ymd($ymd) === null) {
        return $ymd;
    }
    $dt = new DateTimeImmutable($ymd);
    $month = bakery_localized_month_short($dt);
    return bakery_planning_is_es() ? $dt->format('j') . ' ' . $month : $month . ' ' . $dt->format('j');
}

/** Next date >= $from with this weekday. */
function bakery_planning_next_dow_date(string $from, int $dow): string
{
    $delta = ($dow - bakery_planning_dow($from) + 7) % 7;
    return bakery_planning_add_days($from, $delta);
}

/** Action payload for the standing driver writer (standing_routes.php save_route). */
function bakery_planning_action_save_route(int $customerId, int $driverId, int $dow): array
{
    return [
        'kind' => 'save_route',
        'endpoint' => 'routes',
        'payload' => [
            'action' => 'save_route',
            'customer_id' => $customerId,
            'driver_id' => $driverId,
            'day_of_week' => bakery_planning_norm_dow($dow),
        ],
    ];
}

/** Action payload for the standing quantity writer (standing_orders_manager_api.php save_order). */
function bakery_planning_action_save_order(int $customerId, int $productId, int $dow, int $quantity): array
{
    return [
        'kind' => 'save_order',
        'endpoint' => 'som',
        'payload' => [
            'action' => 'save_order',
            'customer_id' => $customerId,
            'product_id' => $productId,
            'day_of_week' => bakery_planning_norm_dow($dow),
            'quantity' => $quantity,
        ],
    ];
}

function bakery_planning_action_drawer(int $customerId, string $on): array
{
    return [
        'kind' => 'drawer',
        'endpoint' => 'self',
        'payload' => ['customer_id' => $customerId, 'on' => $on],
    ];
}

function bakery_planning_action_skip_dated_day(int $orderId, string $date): array
{
    return [
        'kind' => 'skip_dated_day',
        'endpoint' => 'daily',
        'payload' => ['action' => 'skip_dated_day', 'order_id' => $orderId, 'date' => $date],
    ];
}

/**
 * @param array $m facts from bakery_planning_build (see bakery_planning_facts)
 */
function bakery_planning_insights(array $m, array $th): array
{
    $items = [];
    $D = (string)$m['D'];
    $today = (string)$m['today'];
    $histEnd = bakery_planning_hist_end($D, $today);
    // Every look-back window ends at histEnd, so it starts from min(D, today). A future D
    // keeps the same history as today instead of a shrinking window.
    $lookFrom = bakery_planning_add_days($histEnd, 1);
    $customers = $m['customers'] ?? [];
    $drivers = $m['drivers'] ?? [];
    $standing = $m['standing'] ?? ['pcs' => [], 'route' => [], 'route_rows' => [], 'dups' => [], 'route_order_null' => 0, 'qty' => []];
    $orders = $m['orders'] ?? [];
    $series = $m['series'] ?? [];
    $usual = $m['usual'] ?? [];
    $photoDays = $m['photo_days'] ?? [];
    $summaries = $m['summaries'] ?? [];
    $maxStops = (int)($m['max_stops'] ?? 15);
    $zoneOf = $m['zone_of'] ?? [];
    $stripFrom = bakery_planning_add_days($D, -7);
    $stripTo = bakery_planning_add_days($D, 6);
    $driverName = static function ($id) use ($drivers): string {
        $id = (int)$id;
        return (string)($drivers[$id]['name'] ?? ('#' . $id));
    };
    $custName = static function ($cid) use ($customers): string {
        return (string)($customers[(int)$cid]['name'] ?? ('#' . (int)$cid));
    };
    $isActive = static function ($cid) use ($customers): bool {
        return (int)($customers[(int)$cid]['is_active'] ?? 0) === 1;
    };
    $inRange = static function (string $d, string $from, string $to): bool {
        return $d >= $from && $d <= $to;
    };

    // Per-customer views of the order model.
    $byCustomer = [];
    foreach ($orders as $o) {
        $byCustomer[(int)$o['customer_id']][] = $o;
    }

    // ---- R1 close-out per driver over [D-7, histEnd]
    $closeFrom = bakery_planning_add_days($lookFrom, -(int)$th['closeout_days']);
    $driverClose = [];
    $lastClosed = [];
    foreach ($orders as $o) {
        if (bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null) {
            continue;
        }
        $d = (string)$o['order_date'];
        $did = (int)$o['driver_id'];
        if ($d <= $histEnd && bakery_planning_order_closed($o) && (!isset($lastClosed[$did]) || $d > $lastClosed[$did])) {
            $lastClosed[$did] = $d;
        }
        if ($inRange($d, $closeFrom, $histEnd)) {
            $driverClose[$did]['stops'] = ($driverClose[$did]['stops'] ?? 0) + 1;
            $driverClose[$did]['closed'] = ($driverClose[$did]['closed'] ?? 0) + (bakery_planning_order_closed($o) ? 1 : 0);
        }
    }
    foreach ($driverClose as $did => $stat) {
        $sev = bakery_planning_closeout_severity((int)$stat['stops'], (int)$stat['closed'], $th);
        if ($sev === null) {
            continue;
        }
        $item = bakery_planning_insight('R1', 'R1-' . $did, $sev, 'planning_console.ins_closeout', [
            'driver' => $driverName($did),
            'closed' => (int)$stat['closed'],
            'stops' => (int)$stat['stops'],
        ], ['n' => (int)$stat['stops'], 'driver_id' => (int)$did, 'date' => $histEnd]);
        $item['sub'][] = isset($lastClosed[$did])
            ? ['planning_console.ins_closeout_last', ['date' => bakery_planning_date_short($lastClosed[$did])]]
            : ['planning_console.ins_closeout_never', []];
        $item['sub'][] = ['planning_console.ins_closeout_note', []];
        $item['links'][] = bakery_planning_link_pair('closeout', ['date' => $histEnd, 'driver_id' => (int)$did, 'attention' => 'open']);
        $item['links'][] = bakery_planning_link_pair('route_summary', ['date' => $histEnd, 'driver_id' => (int)$did, 'filter' => 'pending']);
        $items[] = $item;
    }

    // ---- R2 carry targets in the strip
    $carry = ['count' => 0, 'pieces' => 0, 'amount' => 0.0, 'chained' => 0, 'backdated' => 0, 'offday' => 0, 'latest_future' => null];
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if (!bakery_planning_is_carry($o) || !$inRange($d, $stripFrom, $stripTo)) {
            continue;
        }
        $carry['count']++;
        $carry['pieces'] += (int)$o['pcs'];
        $carry['amount'] += (float)$o['ordered_value'];
        $carry['chained'] += !empty($o['carry_chained']) ? 1 : 0;
        $carry['backdated'] += !empty($o['carry_backdated']) ? 1 : 0;
        if (!isset($standing['route'][(int)$o['customer_id']][bakery_planning_dow($d)])) {
            $carry['offday']++;
        }
        if ($d >= $today && ($carry['latest_future'] === null || $d > $carry['latest_future'])) {
            $carry['latest_future'] = $d;
        }
    }
    if ($carry['count'] > 0) {
        $item = bakery_planning_insight('R2', 'R2', 'high', 'planning_console.ins_carry', [
            'count' => $carry['count'],
            'pieces' => bakery_planning_n('pieces', (int)$carry['pieces']),
            'amount' => bakery_route_summary_format_money($carry['amount']),
        ], ['n' => $carry['count']]);
        if ($carry['chained'] > 0) {
            $item['sub'][] = ['planning_console.ins_carry_chain', ['count' => $carry['chained']]];
        }
        if ($carry['backdated'] > 0) {
            $item['sub'][] = ['planning_console.ins_carry_backdated', ['count' => $carry['backdated']]];
        }
        if ($carry['offday'] > 0) {
            $item['sub'][] = ['planning_console.ins_carry_offday', ['count' => $carry['offday']]];
        }
        $item['sub'][] = ['planning_console.ins_carry_note', []];
        $item['links'][] = bakery_planning_link_pair('driver_assignment', ['date' => $carry['latest_future'] ?? $D], 'planning_console.action_remove_carry');
        $items[] = $item;
    }

    // ---- R3a / R3b / R12 per active customer and weekday
    $gapFrom = bakery_planning_add_days($lookFrom, -(int)$th['gap_window_days']);
    $fillFrom = bakery_planning_add_days($lookFrom, -(int)$th['fill_window_days']);
    $nextFrom = max($D, $today);
    foreach ($customers as $cid => $cust) {
        $cid = (int)$cid;
        if (!$isActive($cid)) {
            continue;
        }
        for ($dow = 1; $dow <= 7; $dow++) {
            $pcs = (int)($standing['pcs'][$cid][$dow] ?? 0);
            $routeDriver = $standing['route'][$cid][$dow] ?? null;
            $on = bakery_planning_next_dow_date($nextFrom, $dow);
            if ($pcs > 0 && $routeDriver === null) {
                $hist = ['orders' => 0, 'routed' => 0, 'confirmed' => 0];
                foreach ($byCustomer[$cid] ?? [] as $o) {
                    $d = (string)$o['order_date'];
                    if (bakery_planning_is_carry($o) || !$inRange($d, $gapFrom, $histEnd) || bakery_planning_dow($d) !== $dow) {
                        continue;
                    }
                    $hist['orders']++;
                    $hist['routed'] += ($o['assignment_id'] ?? null) !== null ? 1 : 0;
                    $hist['confirmed'] += bakery_planning_order_confirmed($o) ? 1 : 0;
                }
                $kind = bakery_planning_gap_kind($hist['orders'], $hist['routed'], $hist['confirmed'], $th);
                $item = bakery_planning_insight('R3a', 'R3a-' . $cid . '-' . $dow, 'high', 'planning_console.ins_gap_no_route', [
                    'customer' => (string)$cust['name'],
                    'pieces' => $pcs,
                    'day' => bakery_planning_day_param($dow),
                ], ['n' => $pcs, 'customer_id' => $cid, 'dow' => $dow, 'date' => $on, 'kind' => $kind]);
                $item['sub'][] = ['planning_console.ins_gap_history', [
                    'orders' => bakery_planning_n('orders', (int)$hist['orders']),
                    'routed' => (int)$hist['routed'],
                    'confirmed' => bakery_planning_n('confirmed', (int)$hist['confirmed']),
                ]];
                if ($kind === 'drop') {
                    $item['sub'][] = ['planning_console.ins_gap_drop', []];
                    $item['action'] = bakery_planning_action_drawer($cid, $on) + ['label_key' => 'planning_console.action_review_drop'];
                    $item['links'][] = bakery_planning_link_pair('som', ['customer_id' => $cid, 'day' => $dow]);
                } else {
                    $item['sub'][] = ['planning_console.ins_gap_route', []];
                    $decide = $usual[$cid][$dow] ?? null;
                    if (is_array($decide) && ($decide['status'] ?? '') === 'add'
                        && ($decide['reason_key'] ?? '') === 'standing_routes.reason_usual'
                        && ($decide['suggest_driver_id'] ?? null) !== null) {
                        $sid = (int)$decide['suggest_driver_id'];
                        $item['action'] = bakery_planning_action_save_route($cid, $sid, $dow)
                            + ['label_key' => 'planning_console.action_apply_usual', 'label_params' => ['driver' => $driverName($sid)]];
                        $item['driver_id'] = $sid;
                    } else {
                        $item['action'] = bakery_planning_action_drawer($cid, $on) + ['label_key' => 'planning_console.action_set_driver_for'];
                    }
                }
                $items[] = $item;
            }
            if ($pcs === 0 && $routeDriver !== null) {
                $visits = 0;
                $with = 0;
                foreach ($byCustomer[$cid] ?? [] as $o) {
                    $d = (string)$o['order_date'];
                    if (bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null
                        || !$inRange($d, $fillFrom, $histEnd) || bakery_planning_dow($d) !== $dow) {
                        continue;
                    }
                    $visits++;
                    $with += (int)$o['pcs'] > 0 ? 1 : 0;
                }
                $item = bakery_planning_insight('R3b', 'R3b-' . $cid . '-' . $dow, 'info', 'planning_console.ins_route_no_order', [
                    'customer' => (string)$cust['name'],
                    'driver' => $driverName($routeDriver),
                    'day' => bakery_planning_day_param($dow),
                ], ['n' => $visits, 'customer_id' => $cid, 'dow' => $dow, 'driver_id' => (int)$routeDriver, 'date' => $on]);
                $item['sub'][] = ['planning_console.ins_fill_rate', ['with' => $with, 'total' => bakery_planning_n('visits', $visits)]];
                $item['action'] = bakery_planning_action_drawer($cid, $on) + ['label_key' => 'planning_console.action_add_order_for'];
                $items[] = $item;
            }
            $decide = $usual[$cid][$dow] ?? null;
            if (is_array($decide)) {
                $newest = null;
                $newestDate = '';
                foreach ($byCustomer[$cid] ?? [] as $o) {
                    $d = (string)$o['order_date'];
                    if (bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null || bakery_planning_dow($d) !== $dow) {
                        continue;
                    }
                    if ($d > $newestDate) {
                        $newestDate = $d;
                        $newest = (int)$o['driver_id'];
                    }
                }
                if (bakery_planning_usual_flag($decide, $pcs, $routeDriver !== null ? (int)$routeDriver : null, $newest)) {
                    $uid = (int)$decide['suggest_driver_id'];
                    $item = bakery_planning_insight('R12', 'R12-' . $cid . '-' . $dow, 'info', 'planning_console.ins_usual', [
                        'customer' => (string)$cust['name'],
                        'day' => bakery_planning_day_param($dow),
                        'standing' => $driverName($routeDriver),
                        'usual' => $driverName($uid),
                    ], ['n' => (int)($decide['usual_visits'] ?? 0), 'customer_id' => $cid, 'dow' => $dow, 'driver_id' => $uid, 'date' => $on]);
                    $item['sub'][] = ['planning_console.ins_usual_note', []];
                    $item['action'] = bakery_planning_action_save_route($cid, $uid, $dow)
                        + ['label_key' => 'planning_console.action_apply_usual', 'label_params' => ['driver' => $driverName($uid)]];
                    $items[] = $item;
                }
            }
        }
    }

    // ---- R4 off route, order still open; T15 emptied order with pieces
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if (bakery_planning_is_carry($o) || !$inRange($d, $stripFrom, $stripTo)) {
            continue;
        }
        $cid = (int)$o['customer_id'];
        $pcs = (int)$o['pcs'];
        if ($pcs > 0 && ($o['assignment_id'] ?? null) === null && ($o['removal_id'] ?? null) !== null) {
            $item = bakery_planning_insight('R4', 'R4-' . (int)$o['id'], 'high', 'planning_console.ins_removed_open', [
                'customer' => $custName($cid),
                'date' => bakery_planning_date_short($d),
                'pieces' => $pcs,
            ], ['n' => $pcs, 'customer_id' => $cid, 'date' => $d]);
            if (!empty($o['removed_by_bot'])) {
                $item['sub'][] = ['planning_console.removed_by_bot', []];
            } elseif (($o['removed_by_name'] ?? null) !== null) {
                $item['sub'][] = ['planning_console.removed_by', ['name' => (string)$o['removed_by_name']]];
            } else {
                $item['sub'][] = ['planning_console.removed_by_unknown', []];
            }
            $abs = $m['absence'][$cid][$d] ?? [];
            $lock = bakery_planning_lock([
                'date' => $d,
                'carry_id' => null,
                'skip' => !empty($abs['skip']),
                'paused' => !empty($abs['range']) || !empty($abs['week']),
                'order_id' => (int)$o['id'],
                'order_status' => $o['status'] ?? null,
                'assignment_status' => null,
            ], $customers[$cid] ?? ['is_active' => 1], $today);
            if ($d > $today && $lock === null) {
                $item['action'] = bakery_planning_action_skip_dated_day((int)$o['id'], $d)
                    + ['label_key' => 'planning_console.action_skip_day', 'confirm_key' => 'planning_console.confirm_skip', 'confirm_params' => ['date' => bakery_planning_date_short($d)]];
            } else {
                $item['links'][] = bakery_planning_link_pair('daily_orders', ['date' => $d, 'view' => 'edit', 'review' => 'all', 'customer' => $custName($cid), 'order_id' => (int)$o['id']]);
            }
            $items[] = $item;
        }
        if ((int)($o['standing_fill_blocked'] ?? 0) === 1 && $pcs > 0) {
            $item = bakery_planning_insight('T15', 'T15-' . (int)$o['id'], 'medium', 'planning_console.ins_blocked_with_pieces', [
                'customer' => $custName($cid),
                'date' => bakery_planning_date_short($d),
                'pieces' => $pcs,
            ], ['n' => $pcs, 'customer_id' => $cid, 'date' => $d]);
            $item['links'][] = bakery_planning_link_pair('daily_orders', ['date' => $d, 'view' => 'edit', 'review' => 'all', 'customer' => $custName($cid), 'order_id' => (int)$o['id']]);
            $items[] = $item;
        }
    }

    // ---- Per-driver share over [D-28, histEnd] for the R5 gate
    $confirmFrom = bakery_planning_add_days($lookFrom, -(int)$th['lapse_confirm_days']);
    $routedFrom = bakery_planning_add_days($lookFrom, -(int)$th['lapse_routed_days']);
    $driver28 = [];
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if (bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null || !$inRange($d, $confirmFrom, $histEnd)) {
            continue;
        }
        $did = (int)$o['driver_id'];
        $driver28[$did]['stops'] = ($driver28[$did]['stops'] ?? 0) + 1;
        $driver28[$did]['closed'] = ($driver28[$did]['closed'] ?? 0) + (bakery_planning_order_closed($o) ? 1 : 0);
    }

    $sellFrom = bakery_planning_add_days($lookFrom, -(int)$th['sell_window_days']);
    $lateFrom = bakery_planning_add_days($lookFrom, -(int)$th['late_window_days']);
    $tinyFrom = bakery_planning_add_days($lookFrom, -(int)$th['tiny_window_days']);
    $quietFrom = bakery_planning_add_days($lookFrom, -(int)$th['ondemand_quiet_days']);
    foreach ($customers as $cid => $cust) {
        $cid = (int)$cid;
        if (!$isActive($cid)) {
            continue;
        }
        $weekly = array_sum(array_map('intval', $standing['pcs'][$cid] ?? []));
        $list = $byCustomer[$cid] ?? [];

        // R5 lapse
        if ($weekly > 0) {
            $routed56 = 0;
            $confirmed28 = 0;
            $lastConfirmed = null;
            $driversSeen = [];
            foreach ($list as $o) {
                $d = (string)$o['order_date'];
                if (bakery_planning_is_carry($o)) {
                    continue;
                }
                if ($d <= $histEnd && bakery_planning_order_confirmed($o) && ($lastConfirmed === null || $d > $lastConfirmed)) {
                    $lastConfirmed = $d;
                }
                if (($o['assignment_id'] ?? null) !== null && $inRange($d, $routedFrom, $histEnd)) {
                    $routed56++;
                }
                if ($inRange($d, $confirmFrom, $histEnd)) {
                    if (bakery_planning_order_confirmed($o)) {
                        $confirmed28++;
                    }
                    if (($o['assignment_id'] ?? null) !== null) {
                        $driversSeen[(int)$o['driver_id']] = true;
                    }
                }
            }
            if (bakery_planning_lapse_matches(true, $weekly, $routed56, $confirmed28, $th)) {
                $stats = [];
                foreach (array_keys($driversSeen) as $did) {
                    $stats[$did] = $driver28[$did] ?? ['stops' => 0, 'closed' => 0];
                }
                $gate = bakery_planning_lapse_gate($stats, $th);
                $params = ['customer' => (string)$cust['name'], 'pieces' => $weekly];
                if (!$gate) {
                    $key = 'planning_console.ins_lapsed_unknown';
                } elseif ($lastConfirmed !== null) {
                    $key = 'planning_console.ins_lapsed';
                    $params['date'] = bakery_planning_date_short($lastConfirmed);
                } else {
                    $key = 'planning_console.ins_lapsed_never';
                }
                $item = bakery_planning_insight('R5', 'R5-' . $cid, 'medium', $key, $params, [
                    'n' => $routed56,
                    'customer_id' => $cid,
                    'gate' => $gate,
                ]);
                $item['links'][] = bakery_planning_link_pair('hub', ['customer_id' => $cid, 'date' => $D]);
                $item['links'][] = bakery_planning_link_pair('som', ['customer_id' => $cid, 'day' => bakery_planning_dow($D)]);
                $items[] = $item;
            }
        }

        // T10 on-demand lapse
        if ($weekly === 0) {
            $typicalWeek = $summaries[$cid]['typical_week'] ?? null;
            if ($typicalWeek !== null && $typicalWeek >= (float)$th['ondemand_typical_min']) {
                $recent = 0;
                foreach ($list as $o) {
                    $d = (string)$o['order_date'];
                    if (!bakery_planning_is_carry($o) && $inRange($d, $quietFrom, $histEnd)) {
                        $recent += (int)$o['pcs'];
                    }
                }
                if ($recent === 0) {
                    $item = bakery_planning_insight('T10', 'T10-' . $cid, 'medium', 'planning_console.ins_ondemand_lapse', [
                        'customer' => (string)$cust['name'],
                        'pieces' => (int)round((float)$typicalWeek),
                    ], ['n' => (int)round((float)$typicalWeek), 'customer_id' => $cid]);
                    $item['links'][] = bakery_planning_link_pair('hub', ['customer_id' => $cid, 'date' => $D]);
                    $items[] = $item;
                }
            }
        }

        // R6 sell-through per weekday
        $sell = [];
        foreach ($list as $o) {
            $d = (string)$o['order_date'];
            if (bakery_planning_is_carry($o) || !$inRange($d, $sellFrom, $histEnd)
                || !bakery_planning_order_confirmed($o) || ($o['delivered_pieces'] ?? null) === null) {
                continue;
            }
            $dow = bakery_planning_dow($d);
            $kept = (int)$o['delivered_pieces'] - (int)($o['credits_taken_back'] ?? 0);
            $sell[$dow]['n'] = ($sell[$dow]['n'] ?? 0) + 1;
            $sell[$dow]['pcs'] = ($sell[$dow]['pcs'] ?? 0) + (int)$o['pcs'];
            $sell[$dow]['kept'] = ($sell[$dow]['kept'] ?? 0) + $kept;
            $sell[$dow]['per_stop'][] = $kept;
            $sell[$dow]['est'] = ($sell[$dow]['est'] ?? 0) + (int)$o['est_lines'];
            $sell[$dow]['dlv'] = ($sell[$dow]['dlv'] ?? 0) + (int)$o['dlv_lines'];
            if (($o['driver_id'] ?? null) !== null) {
                $sell[$dow]['drivers'][(int)$o['driver_id']] = true;
            }
        }
        foreach ($sell as $dow => $s) {
            if ((int)$s['pcs'] <= 0) {
                continue;
            }
            $share = (int)$s['kept'] / (int)$s['pcs'];
            if (!bakery_planning_sell_flag((int)$s['n'], $share, $th)) {
                continue;
            }
            $item = bakery_planning_insight('R6', 'R6-' . $cid . '-' . $dow, 'medium', 'planning_console.ins_sell_through', [
                'customer' => (string)$cust['name'],
                'day' => bakery_planning_day_param((int)$dow),
                'pct' => (int)round($share * 100),
                'ordered' => (int)$s['pcs'],
                'count' => (int)$s['n'],
                'suggest' => (int)bakery_planning_sell_suggest($s['per_stop'], $th),
            ], ['n' => (int)$s['n'], 'customer_id' => $cid, 'dow' => (int)$dow, 'date' => bakery_planning_next_dow_date($nextFrom, (int)$dow)]);
            $names = array_map($driverName, array_keys($s['drivers'] ?? []));
            if ($names !== []) {
                $item['sub'][] = ['planning_console.ins_drivers', ['names' => implode(', ', $names)]];
            }
            if ((int)($s['dlv'] ?? 0) > 0 && (int)($s['est'] ?? 0) > 0) {
                $item['sub'][] = ['planning_console.acceptance_estimated', ['pct' => (int)round(100 * (int)$s['est'] / (int)$s['dlv'])]];
            }
            $item['sub'][] = ['planning_console.ins_sell_note', []];
            $item['action'] = bakery_planning_action_drawer($cid, (string)$item['date']) + ['label_key' => 'planning_console.action_review_standing'];
            $items[] = $item;
        }

        // R9 late against the delivery window
        $by = $cust['deliver_by'] ?? null;
        if ($by !== null && $by !== '' && preg_match('/^\d{1,2}:\d{2}/', (string)$by) === 1) {
            $byTime = strlen((string)$by) === 5 ? $by . ':00' : substr((string)$by, 0, 8);
            $days = 0;
            $late = 0;
            foreach ($photoDays[$cid] ?? [] as $d => $pd) {
                if (!$inRange((string)$d, $lateFrom, $histEnd) || ($pd['first_at'] ?? null) === null) {
                    continue;
                }
                $days++;
                if ((string)$pd['first_at'] > $byTime) {
                    $late++;
                }
            }
            if (bakery_planning_late_flag($days, $late, $th)) {
                $item = bakery_planning_insight('R9', 'R9-' . $cid, 'medium', 'planning_console.ins_late', [
                    'customer' => (string)$cust['name'],
                    'by' => substr($byTime, 0, 5),
                    'late' => $late,
                    'days' => $days,
                ], ['n' => $days, 'customer_id' => $cid]);
                $item['sub'][] = ['planning_console.ins_late_note', []];
                $item['links'][] = bakery_planning_link_pair('hub', ['customer_id' => $cid, 'date' => $D]);
                $items[] = $item;
            }
        }

        // I9 tiny stops
        $values = [];
        foreach ($list as $o) {
            $d = (string)$o['order_date'];
            if (bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null || !$inRange($d, $tinyFrom, $histEnd)) {
                continue;
            }
            // An order with an unpriced line has no full value: it never counts as a small stop.
            if ((int)($o['unpriced_lines'] ?? 0) > 0) {
                continue;
            }
            $money = bakery_planning_money($o, true);
            if ($money['ordered'] !== null) {
                $values[] = $money['ordered'];
            }
        }
        if (count($values) >= (int)$th['tiny_min_stops']) {
            $median = bakery_planning_median($values);
            if ($median !== null && $median < (float)$th['tiny_value']) {
                $items[] = bakery_planning_insight('I9', 'I9-' . $cid, 'info', 'planning_console.ins_tiny', [
                    'customer' => (string)$cust['name'],
                    'amount' => bakery_route_summary_format_money($median),
                    'count' => count($values),
                ], ['n' => count($values), 'customer_id' => $cid]);
            }
        }
    }

    // ---- R7 load and spread, R8 split zone, T21 light route
    $loadEnd = bakery_planning_add_days($D, 6);
    $datedByDate = [];
    foreach ($orders as $o) {
        $d = (string)$o['order_date'];
        if (bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null || !$inRange($d, $D, $loadEnd)) {
            continue;
        }
        $datedByDate[$d][(int)$o['driver_id']] = ($datedByDate[$d][(int)$o['driver_id']] ?? 0) + 1;
    }
    $standingByDow = [];
    $zonesByDriverDow = [];
    $driversByZoneDow = [];
    foreach ($standing['route'] ?? [] as $cid => $byDow) {
        if (!$isActive($cid)) {
            continue;
        }
        foreach ($byDow as $dow => $did) {
            $standingByDow[$dow][$did] = ($standingByDow[$dow][$did] ?? 0) + 1;
            $zone = (string)($zoneOf[$cid] ?? '__none');
            if ($zone !== '__none') {
                $zonesByDriverDow[$did][$dow][$zone] = true;
                $driversByZoneDow[$zone][$dow][$did] = true;
            }
        }
    }
    foreach (bakery_planning_date_range($D, $loadEnd) as $d) {
        $counts = $datedByDate[$d] ?? ($standingByDow[bakery_planning_dow($d)] ?? []);
        foreach ($counts as $did => $stops) {
            if ($stops > $maxStops) {
                $item = bakery_planning_insight('R7', 'R7-' . $did . '-' . $d, 'info', 'planning_console.ins_load', [
                    'driver' => $driverName($did),
                    'date' => bakery_planning_date_label($d),
                    'stops' => $stops,
                    'max' => $maxStops,
                ], ['n' => $stops, 'driver_id' => (int)$did, 'date' => $d]);
                $item['sub'][] = ['planning_console.ins_spread_note', []];
                $item['links'][] = bakery_planning_link_pair('driver_assignment', ['date' => $d]);
                $items[] = $item;
            }
        }
    }
    foreach ($zonesByDriverDow as $did => $byDow) {
        foreach ($byDow as $dow => $zones) {
            if (count($zones) >= (int)$th['spread_zones']) {
                $item = bakery_planning_insight('R7', 'R7s-' . $did . '-' . $dow, 'info', 'planning_console.ins_spread', [
                    'driver' => $driverName($did),
                    'day' => bakery_planning_day_param((int)$dow),
                    'zones' => count($zones),
                ], ['n' => count($zones), 'driver_id' => (int)$did, 'dow' => (int)$dow]);
                $item['sub'][] = ['planning_console.ins_spread_note', []];
                $item['links'][] = bakery_planning_link_pair('driver_assignment', ['date' => bakery_planning_next_dow_date($nextFrom, (int)$dow)]);
                $items[] = $item;
            }
        }
    }
    foreach ($driversByZoneDow as $zone => $byDow) {
        foreach ($byDow as $dow => $ds) {
            if (count($ds) >= (int)$th['split_zone_drivers']) {
                $item = bakery_planning_insight('R8', 'R8-' . md5((string)$zone) . '-' . $dow, 'info', 'planning_console.ins_split_zone', [
                    'zone' => (string)$zone,
                    'day' => bakery_planning_day_param((int)$dow),
                    'count' => count($ds),
                ], ['n' => count($ds), 'dow' => (int)$dow, 'zone' => (string)$zone]);
                $item['links'][] = bakery_planning_link_pair('self', ['lens' => 'week', 'date' => $D, 'view' => 'zones'], 'planning_console.view_zones');
                $items[] = $item;
            }
        }
    }
    foreach ($standingByDow as $dow => $byDriver) {
        foreach ($byDriver as $did => $stops) {
            if ($stops >= 1 && $stops <= (int)$th['light_route_stops']) {
                $items[] = bakery_planning_insight('T21', 'T21-' . $did . '-' . $dow, 'info', 'planning_console.ins_light_route', [
                    'driver' => $driverName($did),
                    'stops' => bakery_planning_n('stops', (int)$stops),
                    'day' => bakery_planning_day_param((int)$dow),
                ], ['n' => $stops, 'driver_id' => (int)$did, 'dow' => (int)$dow]);
            }
        }
    }

    // ---- R10 holiday in D..D+13
    $holidayEnd = bakery_planning_add_days($D, (int)$th['holiday_lookahead_days']);
    foreach (bakery_planning_date_range($D, $holidayEnd) as $d) {
        if (!bakery_planning_is_holiday($d)) {
            continue;
        }
        $agg = $series[$d] ?? null;
        $pieces = 0;
        if ($agg !== null) {
            $pieces = (int)$agg['orders_nc'] > 0 ? (int)$agg['pcs'] : (int)$agg['standing_pcs_forecast'];
        }
        if ($pieces <= 0) {
            continue;
        }
        // The bakery does not close on holidays (owner, 2026-12-03): information, not a warning.
        $item = bakery_planning_insight('R10', 'R10-' . $d, 'info', 'planning_console.ins_holiday_open', [
            'date' => bakery_planning_date_label($d),
            'pieces' => bakery_planning_num($pieces),
        ], ['n' => $pieces, 'date' => $d]);
        $item['sub'][] = ['planning_console.ins_holiday_open_note', []];
        $item['links'][] = bakery_planning_link_pair('daily_orders', ['date' => $d, 'view' => 'edit']);
        $items[] = $item;
    }

    // ---- NG not generated, R11 unpriced (dates >= today)
    $ngHigh = bakery_planning_add_days($today, (int)$th['not_generated_high_days']);
    foreach (bakery_planning_date_range($stripFrom, $stripTo) as $d) {
        $agg = $series[$d] ?? null;
        if ($agg === null) {
            continue;
        }
        if (!empty($agg['not_generated'])) {
            $item = bakery_planning_insight('NG', 'NG-' . $d, $d <= $ngHigh ? 'high' : 'info', 'planning_console.ins_not_generated', [
                'date' => bakery_planning_date_label($d),
                'count' => (int)$agg['expected_customers'],
            ], ['n' => (int)$agg['expected_customers'], 'date' => $d]);
            $item['links'][] = bakery_planning_link_pair('daily_orders', ['date' => $d]);
            $items[] = $item;
        }
        if ($d >= $today && (int)$agg['unpriced_lines'] > 0) {
            $item = bakery_planning_insight('R11', 'R11u-' . $d, 'info', 'planning_console.ins_unpriced', [
                'count' => (int)$agg['unpriced_lines'],
                'date' => bakery_planning_date_label($d),
            ], ['n' => (int)$agg['unpriced_lines'], 'date' => $d]);
            $item['links'][] = bakery_planning_link_pair('daily_orders', ['date' => $d, 'view' => 'edit', 'review' => 'all']);
            $items[] = $item;
        }
    }

    // ---- R11 data quality (current plan)
    if ((int)($standing['route_order_null'] ?? 0) > 0) {
        $item = bakery_planning_insight('R11', 'R11-route-order', 'info', 'planning_console.ins_route_order', [
            'count' => (int)$standing['route_order_null'],
        ], ['n' => (int)$standing['route_order_null']]);
        $item['links'][] = ['planning_console.quality_open_list', bakery_planning_link('self', ['lens' => 'plan', 'date' => $D]) . '#pc-dq-route-order'];
        $item['links'][] = bakery_planning_link_pair('standing_routes', ['view' => 'stores']);
        $items[] = $item;
    }
    $noLocation = 0;
    $inactiveCount = 0;
    $inactivePcs = 0;
    foreach ($customers as $cid => $cust) {
        $cid = (int)$cid;
        if ($isActive($cid)) {
            if (!empty($standing['route'][$cid]) && (empty($cust['has_geo']) || ($cust['zone_id'] ?? null) === null)) {
                $noLocation++;
            }
        } else {
            $pcs = array_sum(array_map('intval', $standing['pcs'][$cid] ?? []));
            if ($pcs > 0) {
                $inactiveCount++;
                $inactivePcs += $pcs;
            }
        }
    }
    if ($noLocation > 0) {
        $item = bakery_planning_insight('R11', 'R11-location', 'info', 'planning_console.ins_location', ['count' => $noLocation], ['n' => $noLocation]);
        $item['links'][] = ['planning_console.quality_open_list', bakery_planning_link('self', ['lens' => 'plan', 'date' => $D]) . '#pc-dq-location'];
        $item['links'][] = bakery_planning_link_pair('zones');
        $item['links'][] = bakery_planning_link_pair('customers');
        $items[] = $item;
    }
    if ($inactiveCount > 0) {
        $item = bakery_planning_insight('R11', 'R11-inactive', 'info', 'planning_console.ins_inactive', [
            'count' => $inactiveCount,
            'pieces' => $inactivePcs,
        ], ['n' => $inactiveCount]);
        $item['links'][] = ['planning_console.quality_open_list', bakery_planning_link('self', ['lens' => 'plan', 'date' => $D]) . '#pc-dq-inactive'];
        $item['links'][] = bakery_planning_link_pair('customers');
        $items[] = $item;
    }
    foreach ($standing['dups'] ?? [] as $dup) {
        $cid = (int)$dup['cid'];
        $item = bakery_planning_insight('R11', 'R11-dup-' . $cid . '-' . (int)$dup['dow'], 'info', 'planning_console.ins_duplicate_route', [
            'customer' => $custName($cid),
            'count' => count($dup['drivers']),
            'day' => bakery_planning_day_param((int)$dup['dow']),
        ], ['n' => count($dup['drivers']), 'customer_id' => $cid, 'dow' => (int)$dup['dow']]);
        $item['links'][] = ['planning_console.quality_open_list', bakery_planning_link('self', ['lens' => 'plan', 'date' => $D]) . '#pc-dq-dups'];
        $item['links'][] = bakery_planning_link_pair('standing_routes', ['view' => 'stores']);
        $items[] = $item;
    }

    $rank = ['high' => 0, 'medium' => 1, 'info' => 2];
    $order = [];
    foreach ($items as $i => $item) {
        $order[$i] = [$rank[$item['severity']] ?? 3, $i];
    }
    uksort($items, static function ($a, $b) use ($order) {
        return $order[$a] <=> $order[$b];
    });
    return array_values($items);
}

/** Static owner cards, no buttons. */
function bakery_planning_owner_cards(): array
{
    return [
        'planning_console.owner_carry',
        'planning_console.owner_closeout',
        'planning_console.owner_history',
        'planning_console.owner_absences',
        'planning_console.owner_holidays',
    ];
}

/** T1: {closed, total, pct} when the banner applies, else null. */
function bakery_planning_trust(array $m, array $th): ?array
{
    $D = (string)$m['D'];
    $today = (string)$m['today'];
    $to = bakery_planning_hist_end($D, $today);
    $from = bakery_planning_add_days($to, 1 - (int)$th['closeout_days']);
    $closed = 0;
    $total = 0;
    foreach ($m['orders'] ?? [] as $o) {
        $d = (string)$o['order_date'];
        if ($d < $from || $d > $to || bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null) {
            continue;
        }
        $total++;
        $closed += bakery_planning_order_closed($o) ? 1 : 0;
    }
    if (!bakery_planning_trust_applies($closed, $total, $th)) {
        return null;
    }
    return ['closed' => $closed, 'total' => $total, 'pct' => (int)round(100 * $closed / $total)];
}

/** Zone x weekday: standing drivers, stops, pieces, actual stops per clean week and gaps. */
function bakery_planning_zone_summary(array $m): array
{
    $D = (string)$m['D'];
    $today = (string)$m['today'];
    $customers = $m['customers'] ?? [];
    $standing = $m['standing'] ?? [];
    $zoneOf = $m['zone_of'] ?? [];
    $series = $m['series'] ?? [];
    $out = [];
    $ensure = static function (array &$out, string $zone, int $dow): void {
        if (!isset($out[$zone][$dow])) {
            $out[$zone][$dow] = ['drivers' => [], 'standing_stops' => 0, 'standing_pcs' => 0, 'actual_per_week' => null, 'gap_no_route' => 0, 'actual_stops' => 0];
        }
    };
    foreach ($customers as $cid => $cust) {
        $cid = (int)$cid;
        if ((int)($cust['is_active'] ?? 0) !== 1) {
            continue;
        }
        $zone = (string)($zoneOf[$cid] ?? '__none');
        for ($dow = 1; $dow <= 7; $dow++) {
            $pcs = (int)($standing['pcs'][$cid][$dow] ?? 0);
            $did = $standing['route'][$cid][$dow] ?? null;
            if ($pcs <= 0 && $did === null) {
                continue;
            }
            $ensure($out, $zone, $dow);
            $out[$zone][$dow]['standing_pcs'] += $pcs;
            if ($did !== null) {
                $out[$zone][$dow]['standing_stops']++;
                $out[$zone][$dow]['drivers'][(int)$did] = ($out[$zone][$dow]['drivers'][(int)$did] ?? 0) + 1;
            } elseif ($pcs > 0) {
                $out[$zone][$dow]['gap_no_route']++;
            }
        }
    }
    $from = bakery_planning_add_days($D, -56);
    $to = bakery_planning_hist_end($D, $today);
    $cleanDates = [];
    foreach ($series as $d => $agg) {
        if ($d >= $from && $d <= $to && empty($agg['under_recorded'])) {
            $cleanDates[bakery_planning_dow((string)$d)][$d] = true;
        }
    }
    $actual = [];
    foreach ($m['orders'] ?? [] as $o) {
        $d = (string)$o['order_date'];
        if ($d < $from || $d > $to || bakery_planning_is_carry($o) || ($o['assignment_id'] ?? null) === null) {
            continue;
        }
        $dow = bakery_planning_dow($d);
        if (!isset($cleanDates[$dow][$d])) {
            continue;
        }
        $zone = (string)($zoneOf[(int)$o['customer_id']] ?? '__none');
        $actual[$zone][$dow] = ($actual[$zone][$dow] ?? 0) + 1;
    }
    $zones = array_unique(array_merge(array_keys($out), array_keys($actual)));
    foreach ($zones as $zone) {
        for ($dow = 1; $dow <= 7; $dow++) {
            if (!isset($out[$zone][$dow]) && !isset($actual[$zone][$dow])) {
                continue;
            }
            $ensure($out, (string)$zone, $dow);
            $n = count($cleanDates[$dow] ?? []);
            $out[$zone][$dow]['actual_stops'] = (int)($actual[$zone][$dow] ?? 0);
            $out[$zone][$dow]['actual_per_week'] = $n > 0 ? round(($actual[$zone][$dow] ?? 0) / $n, 1) : null;
        }
        ksort($out[$zone]);
    }
    return $out;
}

