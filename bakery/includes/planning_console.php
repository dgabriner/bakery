<?php
/**
 * Planning Console: one read-only week board of customers by zone and driver,
 * standing and dated orders, past deliveries and the week ahead.
 *
 * Contract (docs/PLANNING_CONSOLE.md):
 *  - GET never writes. No generation, horizon fill, ensure or DDL from here.
 *    That is why drivers, delivery state and the store-credit product are read
 *    with local SELECTs instead of bakery_get_drivers and friends.
 *  - Dated beats standing per customer and date, never all-or-nothing per date.
 *  - Money is the stored line price or the confirmed delivery total. Never the
 *    live catalog price.
 *  - "Not recorded" is never 0 and never green.
 *  - Carry-forward targets are shown apart and left out of every total.
 *  - In-page writes go only through daily_orders_api.php, the standing orders
 *    manager save_order action and standing_routes.php save_route. This file
 *    only builds their payloads.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/demand_review.php';
require_once __DIR__ . '/standing_route_analysis.php';
require_once __DIR__ . '/zones_catalog.php';
require_once __DIR__ . '/route_summary.php';
require_once __DIR__ . '/photo_handler.php';
require_once __DIR__ . '/route_load.php';
require_once __DIR__ . '/daily_order_generation.php';
require_once __DIR__ . '/daily_order_skip.php';
require_once __DIR__ . '/operational_exceptions.php';
require_once __DIR__ . '/customer_record.php';
if (!function_exists('bakery_sfb_ops_origin_clause')) {
    require_once __DIR__ . '/sfb_origin.php';
}
if (!function_exists('bakery_customer_zone_join_sql')) {
    require_once __DIR__ . '/common_functions.php';
}

/* ------------------------------------------------------------------------
 * 4.1 Config and pure helpers
 * --------------------------------------------------------------------- */

/** Every rule reads its thresholds from here. */
function bakery_planning_thresholds(): array
{
    return [
        'under_recorded_ratio' => 0.8,
        'typical_dates' => 8,
        'typical_min' => 3,
        'trend_arrow_pct' => 20,
        'history_days' => 84,
        'sparkline_weeks' => 8,
        'kept_min_n' => 4,
        'closeout_days' => 7,
        'closeout_min_stops' => 10,
        'closeout_low' => 0.40,
        'trust_low' => 0.80,
        'lapse_routed_days' => 56,
        'lapse_routed_min' => 6,
        'lapse_confirm_days' => 28,
        'lapse_driver_gate' => 0.25,
        'gap_drop_min_orders' => 4,
        'gap_window_days' => 56,
        'fill_keep' => 0.50,
        'fill_min_visits' => 4,
        'fill_window_days' => 84,
        'sell_window_days' => 84,
        'sell_min_stops' => 8,
        'sell_kept_low' => 0.60,
        'sell_factor' => 1.1,
        'sell_round' => 5,
        'late_window_days' => 56,
        'late_min_days' => 6,
        'late_share' => 0.60,
        'split_zone_drivers' => 3,
        'spread_zones' => 4,
        'light_route_stops' => 2,
        'ondemand_typical_min' => 100,
        'ondemand_quiet_days' => 14,
        'tiny_value' => 35.0,
        'tiny_min_stops' => 4,
        'tiny_window_days' => 56,
        'holiday_lookahead_days' => 13,
        'not_generated_high_days' => 1,
        // A date in the horizon counts as not generated while fewer than this share of its
        // expected standing customers hold a dated order, so one hand-made order does not flip it.
        'not_generated_ratio' => 0.2,
        'usual_window_days' => 56,
    ];
}

/** Strict Y-m-d, or null. */
function bakery_planning_valid_ymd($raw): ?string
{
    if (!is_string($raw) && !is_int($raw)) {
        return null;
    }
    $raw = trim((string)$raw);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    if (!$dt || $dt->format('Y-m-d') !== $raw) {
        return null;
    }
    return $raw;
}

function bakery_planning_add_days(string $ymd, int $days): string
{
    $dt = new DateTimeImmutable($ymd);
    if ($days === 0) {
        return $dt->format('Y-m-d');
    }
    return $dt->modify(($days > 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

/** @return list<string> inclusive */
function bakery_planning_date_range(string $from, string $to): array
{
    $out = [];
    if ($from > $to) {
        return $out;
    }
    $cursor = new DateTimeImmutable($from);
    $end = new DateTimeImmutable($to);
    while ($cursor <= $end) {
        $out[] = $cursor->format('Y-m-d');
        $cursor = $cursor->modify('+1 day');
    }
    return $out;
}

/** ISO weekday 1 (Mon) .. 7 (Sun). SQL uses WEEKDAY(d)+1. */
function bakery_planning_dow(string $ymd): int
{
    return (int)date('N', strtotime($ymd));
}

/** Standing day 0 is legacy Sunday. */
function bakery_planning_norm_dow($day): int
{
    $day = (int)$day;
    return $day === 0 ? 7 : $day;
}

/** @param list<int|float> $values */
function bakery_planning_median(array $values): ?float
{
    $values = array_values(array_map('floatval', $values));
    $n = count($values);
    if ($n === 0) {
        return null;
    }
    sort($values);
    $mid = intdiv($n, 2);
    if ($n % 2 === 1) {
        return $values[$mid];
    }
    return ($values[$mid - 1] + $values[$mid]) / 2;
}

/** The last history day for focus date D: never after yesterday. */
function bakery_planning_hist_end(string $D, string $today): string
{
    $a = bakery_planning_add_days($D, -1);
    $b = bakery_planning_add_days($today, -1);
    return $a < $b ? $a : $b;
}

/**
 * @param array<string,mixed> $get
 * @param list<string>|null $zoneNames catalog plus customer zone labels; null skips the zone check
 */
function bakery_planning_parse_request(array $get, string $today, ?array $zoneNames = null): array
{
    $today = bakery_planning_valid_ymd($today) ?? date('Y-m-d');
    $min = bakery_planning_add_days($today, -180);
    $max = bakery_planning_add_days($today, 60);
    $clamp = static function ($raw) use ($min, $max): ?string {
        $d = bakery_planning_valid_ymd($raw);
        if ($d === null || $d < $min || $d > $max) {
            return null;
        }
        return $d;
    };
    $str = static function ($raw): string {
        return is_scalar($raw) ? trim((string)$raw) : '';
    };
    $int = static function ($raw): int {
        if (!is_scalar($raw)) {
            return 0;
        }
        $v = filter_var(trim((string)$raw), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $v === false ? 0 : (int)$v;
    };

    $date = $clamp($get['date'] ?? null) ?? $today;
    $span = $str($get['span'] ?? '');
    $span = in_array($span, ['next', 'last'], true) ? $span : 'next';
    $view = $str($get['view'] ?? '');
    $view = in_array($view, ['matrix', 'zones'], true) ? $view : 'matrix';

    $zone = $str($get['zone'] ?? '');
    if (function_exists('mb_substr')) {
        $zone = mb_substr($zone, 0, 120);
    } else {
        $zone = substr($zone, 0, 120);
    }
    if ($zone !== '' && $zone !== '__none' && $zoneNames !== null) {
        $ok = false;
        foreach ($zoneNames as $name) {
            if (strtolower(trim((string)$name)) === strtolower($zone)) {
                $zone = trim((string)$name);
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            $zone = '';
        }
    }

    $state = $str($get['state'] ?? '');
    $state = in_array($state, ['attention', 'unrouted', 'missing', 'changed', 'carry', 'route_empty', 'not_recorded'], true) ? $state : '';

    $q = $str($get['q'] ?? '');
    $q = preg_replace('/[\x00-\x1F\x7F]/u', '', $q) ?? '';
    $q = function_exists('mb_substr') ? mb_substr($q, 0, 80) : substr($q, 0, 80);

    $part = $str($get['part'] ?? '');
    $part = in_array($part, ['drawer', 'carry'], true) ? $part : '';

    return [
        'date' => $date,
        'span' => $span,
        'view' => $view,
        'zone' => $zone,
        'driver_id' => $int($get['driver'] ?? ($get['driver_id'] ?? null)),
        'state' => $state,
        'q' => $q,
        'customer_id' => $int($get['customer_id'] ?? null),
        'on' => $clamp($get['on'] ?? null) ?? '',
        'part' => $part,
    ];
}

function bakery_planning_window(string $D, string $span, string $today): array
{
    $matrixFrom = $span === 'last' ? bakery_planning_add_days($D, -7) : $D;
    $matrixTo = $span === 'last' ? bakery_planning_add_days($D, -1) : bakery_planning_add_days($D, 6);
    $photoTo = $D;
    // A past "next" span still needs the photos of its own dates.
    $spanPastEnd = min(bakery_planning_add_days($D, 6), $today);
    if ($spanPastEnd > $photoTo) {
        $photoTo = $spanPastEnd;
    }
    return [
        'matrix_dates' => bakery_planning_date_range($matrixFrom, $matrixTo),
        'strip_from' => bakery_planning_add_days($D, -7),
        'strip_to' => bakery_planning_add_days($D, 6),
        'strip_dates' => bakery_planning_date_range(bakery_planning_add_days($D, -7), bakery_planning_add_days($D, 6)),
        'model_from' => bakery_planning_add_days($D, -84),
        'model_to' => bakery_planning_add_days($D, 6),
        'photo_from' => bakery_planning_add_days($D, -56),
        'photo_to' => $photoTo,
        'horizon_end' => bakery_planning_add_days($today, bakery_demand_horizon_days() - 1),
    ];
}

/** Table and column facts, cached per connection. Missing columns read as NULL, never 0. */
function bakery_planning_schema(PDO $db): array
{
    static $cache = [];
    $key = spl_object_id($db);
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $col = static function (string $table, string $column) use ($db): bool {
        return table_exists($db, $table) && column_exists($db, $table, $column);
    };
    $orderCol = static function (string $column) use ($col): string {
        return $col('daily_orders', $column) ? 'o.' . $column : 'NULL';
    };
    $schema = [
        'has_carry' => table_exists($db, 'route_carry_forwards'),
        'has_removals' => table_exists($db, 'dated_route_removals'),
        'has_skips' => table_exists($db, 'customer_delivery_skips'),
        'has_range_pauses' => table_exists($db, 'customer_delivery_pauses'),
        'has_week_pauses' => table_exists($db, 'standing_order_pauses'),
        'has_is_bot' => $col('users', 'is_bot'),
        'has_archived' => $col('drivers', 'archived'),
        'has_photos' => table_exists($db, 'driver_photos'),
        'has_users' => table_exists($db, 'users'),
        'frag' => [
            'fill_blocked' => $col('daily_orders', 'standing_fill_blocked') ? 'o.standing_fill_blocked' : '0',
            'not_credit' => $col('daily_order_items', 'is_store_credit') ? 'COALESCE(i.is_store_credit,0)=0' : '1=1',
            'no_charge' => $col('daily_order_items', 'is_no_charge') ? 'COALESCE(i.is_no_charge,0)' : '0',
            'est' => $col('daily_order_items', 'delivered_quantity_estimated') ? 'COALESCE(i.delivered_quantity_estimated,0)' : '0',
            'delivered_quantity' => $col('daily_order_items', 'delivered_quantity') ? 'i.delivered_quantity' : 'NULL',
            'amount_collected' => $orderCol('amount_collected'),
            'credits' => $orderCol('credits_taken_back'),
            'delivered_pieces' => $orderCol('delivered_pieces'),
            'delivery_order_total' => $orderCol('delivery_order_total'),
            'confirmed_at' => $orderCol('delivery_confirmed_at'),
        ],
    ];
    $schema['has_carry'] = $schema['has_carry'] && $col('route_carry_forwards', 'target_daily_order_id');
    $cache[$key] = $schema;
    return $schema;
}

/**
 * Order money from stored order values only: never the catalog price or line_total.
 *
 * @return array{ordered:?float,ordered_partial:bool,confirmed:?float,cash:?float}
 */
function bakery_planning_money(array $orderRow, bool $isPastOrToday): array
{
    $ordered = ((int)($orderRow['n_lines'] ?? 0) > 0) ? round((float)($orderRow['ordered_value'] ?? 0), 2) : null;
    // An unpriced line is not a $0 line. Every chargeable line unpriced: the value was never
    // recorded. Some unpriced: the figure is a floor and says so.
    $unpriced = (int)($orderRow['unpriced_lines'] ?? 0);
    $partial = false;
    if ($ordered !== null && $unpriced > 0) {
        if ($ordered <= 0) {
            $ordered = null;
        } else {
            $partial = true;
        }
    }
    $confirmed = null;
    $confirmedAt = $orderRow['delivery_confirmed_at'] ?? null;
    if ($isPastOrToday && $confirmedAt !== null && $confirmedAt !== '') {
        $total = $orderRow['delivery_order_total'] ?? null;
        if ($total === null || $total === '') {
            $total = $orderRow['total_amount'] ?? null;
        }
        $confirmed = ($total === null || $total === '') ? null : round((float)$total, 2);
    }
    $cashRaw = $orderRow['amount_collected'] ?? null;
    $cash = ($cashRaw === null || $cashRaw === '') ? null : round((float)$cashRaw, 2);
    return ['ordered' => $ordered, 'ordered_partial' => $partial, 'confirmed' => $confirmed, 'cash' => $cash];
}

function bakery_planning_is_under_recorded(int $ordersNcPcs, int $standingCustomers, float $ratio): bool
{
    return $standingCustomers > 0 && $ordersNcPcs < round($ratio * $standingCustomers, 6);
}

/**
 * A date the generator has not filled yet: fewer than the ratio of its expected standing
 * customers hold a dated order. Counting only expected customers keeps a one-off order
 * for someone else, or one order made by hand, from marking the date as generated.
 */
function bakery_planning_is_not_generated(int $expectedCustomers, int $expectedWithOrder, float $ratio): bool
{
    return $expectedCustomers > 0 && $expectedWithOrder < round($ratio * $expectedCustomers, 6);
}

/** @return array<string,string> date => holiday id */
function bakery_planning_holidays(int $year): array
{
    $thanks = date('Y-m-d', strtotime('fourth thursday of november ' . $year));
    $out = [
        sprintf('%04d-01-01', $year) => 'new_year',
        sprintf('%04d-07-04', $year) => 'independence_day',
        $thanks => 'thanksgiving',
        sprintf('%04d-12-24', $year) => 'christmas_eve',
        sprintf('%04d-12-25', $year) => 'christmas',
        sprintf('%04d-12-31', $year) => 'new_years_eve',
    ];
    ksort($out);
    return $out;
}

function bakery_planning_is_holiday(string $ymd): bool
{
    static $byYear = [];
    $year = (int)substr($ymd, 0, 4);
    if (!isset($byYear[$year])) {
        $byYear[$year] = bakery_planning_holidays($year);
    }
    return isset($byYear[$year][$ymd]);
}

function bakery_planning_driver_palette(int $driverId): int
{
    return (($driverId % 8) + 8) % 8;
}

/* ------------------------------------------------------------------------
 * 9. Links out (allowlisted)
 * --------------------------------------------------------------------- */

/**
 * @return array<string,array{path:string,keys:list<string>,return:bool,label:string}>
 */
function bakery_planning_link_targets(): array
{
    return [
        'self' => ['path' => 'planning_console.php', 'keys' => ['date', 'span', 'view', 'zone', 'driver', 'state', 'q', 'customer_id', 'on'], 'return' => false, 'label' => 'page.planning_console'],
        'hub' => ['path' => 'customer_record.php', 'keys' => ['customer_id', 'date'], 'return' => true, 'label' => 'nav.item.customer_record'],
        'daily_orders' => ['path' => 'daily_orders.php', 'keys' => ['date', 'view', 'review', 'customer', 'driver_id', 'zone'], 'return' => true, 'label' => 'nav.item.daily_orders'],
        'som' => ['path' => 'standing_orders_manager.php', 'keys' => ['customer_id', 'day', 'full_week'], 'return' => false, 'label' => 'nav.item.standing_orders_manager'],
        'route_summary' => ['path' => 'route_summary.php', 'keys' => ['date', 'driver_id', 'filter'], 'return' => false, 'label' => 'nav.item.route_summary'],
        'journey' => ['path' => 'route_photo_journey.php', 'keys' => ['date', 'driver_id'], 'return' => false, 'label' => 'nav.item.route_photo_journey'],
        'driver_assignment' => ['path' => 'driver_assignment.php', 'keys' => ['date', 'filter', 'attention'], 'return' => true, 'label' => 'nav.item.driver_assignment'],
        'closeout' => ['path' => 'route_closeout.php', 'keys' => ['date', 'driver_id', 'attention'], 'return' => true, 'label' => 'nav.item.route_closeout'],
        'standing_routes' => ['path' => 'standing_routes.php', 'keys' => ['view'], 'return' => false, 'label' => 'nav.item.standing_routes'],
        'review' => ['path' => 'delivery_manager_review.php', 'keys' => ['view', 'customer', 'driver', 'from', 'to'], 'return' => false, 'label' => 'nav.item.delivery_manager_review'],
        'invoice' => ['path' => 'customer_invoice.php', 'keys' => ['daily_order_id'], 'return' => false, 'label' => 'planning_console.link_invoice'],
        'billing' => ['path' => 'billing_center.php', 'keys' => ['panel', 'customer_id'], 'return' => true, 'label' => 'nav.item.billing_center'],
        'daily_run' => ['path' => 'daily_run.php', 'keys' => ['date'], 'return' => false, 'label' => 'nav.item.daily_run'],
        'customers' => ['path' => 'customers.php', 'keys' => ['q', 'highlight'], 'return' => false, 'label' => 'nav.item.customers'],
        'zones' => ['path' => 'zones.php', 'keys' => [], 'return' => false, 'label' => 'nav.item.zones'],
        'photo' => ['path' => 'driver_photo.php', 'keys' => ['id', 'size'], 'return' => false, 'label' => 'planning_console.link_photo'],
    ];
}

/**
 * Allowlisted URL builder. Unknown targets return ''. Unknown params are
 * dropped. Empty values are dropped. Targets that honor return= get
 * return=planning. daily_orders takes order_id as its #order-ID anchor.
 */
function bakery_planning_link(string $target, array $params = []): string
{
    $targets = bakery_planning_link_targets();
    if (!isset($targets[$target])) {
        return '';
    }
    $spec = $targets[$target];
    if ($target === 'som') {
        $params['full_week'] = 1;
    }
    if ($target === 'standing_routes' && !isset($params['view'])) {
        $params['view'] = 'stores';
    }
    $query = [];
    foreach ($spec['keys'] as $key) {
        if (!array_key_exists($key, $params)) {
            continue;
        }
        $value = $params[$key];
        if ($value === null || $value === '' || $value === false || (is_int($value) && $value === 0 && $key !== 'full_week')) {
            continue;
        }
        if (!is_scalar($value)) {
            continue;
        }
        $query[$key] = (string)$value;
    }
    $base = defined('BASE_URL') ? (string)BASE_URL : '';
    $href = $base . $spec['path'];
    if ($query !== []) {
        $href .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    if ($spec['return']) {
        if (function_exists('bakery_ops_return_targets') && isset(bakery_ops_return_targets()['planning'])) {
            $href = bakery_ops_link_append_return($href, 'planning');
        } elseif (preg_match('/(?:^|[?&])return=/', $href) !== 1) {
            $href .= (strpos($href, '?') !== false ? '&' : '?') . 'return=planning';
        }
    }
    if ($target === 'daily_orders' && !empty($params['order_id']) && (int)$params['order_id'] > 0) {
        $href .= '#order-' . (int)$params['order_id'];
    }
    return $href;
}

/** [label_key, href] pair for the rail and the drawer. */
function bakery_planning_link_pair(string $target, array $params = [], ?string $labelKey = null): array
{
    $targets = bakery_planning_link_targets();
    $label = $labelKey ?? ($targets[$target]['label'] ?? $target);
    return [$label, bakery_planning_link($target, $params)];
}

/* ------------------------------------------------------------------------
 * 4.2 Loaders (read-only SQL)
 * --------------------------------------------------------------------- */

function bakery_planning_origin(PDO $db): string
{
    return bakery_sfb_ops_origin_clause('c', $db);
}

/** L1 */
function bakery_planning_load_customers(PDO $db, string $stripFrom, string $stripTo, int $customerId = 0): array
{
    $origin = bakery_planning_origin($db);
    $zoneJoin = bakery_customer_zone_join_sql();
    $params = [];
    $sql = "SELECT c.id, c.name, c.is_active, c.deliver_after, c.deliver_by, c.zone_id,
                   (c.latitude IS NOT NULL AND c.longitude IS NOT NULL) AS has_geo,
                   COALESCE(z.name, NULLIF(c.zone, '')) AS zone_label, z.color AS zone_color
            FROM customers c
            {$zoneJoin}
            WHERE 1=1 {$origin}";
    if ($customerId > 0) {
        $sql .= ' AND c.id = ?';
        $params[] = $customerId;
    } else {
        $sql .= " AND ( (c.is_active = 1 AND (EXISTS (SELECT 1 FROM standing_orders so WHERE so.customer_id = c.id AND so.quantity > 0)
                                          OR EXISTS (SELECT 1 FROM standing_routes sr WHERE sr.customer_id = c.id)))
                     OR EXISTS (SELECT 1 FROM daily_orders o WHERE o.customer_id = c.id AND o.order_date BETWEEN ? AND ?)
                     OR (c.is_active = 0 AND EXISTS (SELECT 1 FROM standing_orders so2 WHERE so2.customer_id = c.id AND so2.quantity > 0)) )";
        $params[] = $stripFrom;
        $params[] = $stripTo;
    }
    $sql .= ' ORDER BY c.name, c.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        if (isset($out[$id])) {
            continue;
        }
        $label = trim((string)($row['zone_label'] ?? ''));
        $out[$id] = [
            'id' => $id,
            'name' => trim((string)$row['name']),
            'is_active' => (int)$row['is_active'] === 1 ? 1 : 0,
            'deliver_after' => $row['deliver_after'] !== null && $row['deliver_after'] !== '' ? (string)$row['deliver_after'] : null,
            'deliver_by' => $row['deliver_by'] !== null && $row['deliver_by'] !== '' ? (string)$row['deliver_by'] : null,
            'zone_id' => $row['zone_id'] !== null ? (int)$row['zone_id'] : null,
            'has_geo' => (int)$row['has_geo'] === 1,
            'zone_label' => $label === '' ? null : $label,
            'zone_color' => $row['zone_color'] !== null ? (string)$row['zone_color'] : null,
        ];
    }
    return array_values($out);
}

/** L3: own SELECT; bakery_get_drivers can run an ALTER. Archived drivers are kept for history names. */
function bakery_planning_load_drivers(PDO $db): array
{
    $schema = bakery_planning_schema($db);
    $archived = $schema['has_archived'] ? 'archived' : '0';
    $out = [];
    foreach ($db->query("SELECT id, name, {$archived} AS archived FROM drivers ORDER BY name, id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        $out[$id] = [
            'id' => $id,
            'name' => (string)$row['name'],
            'archived' => (int)$row['archived'] === 1,
            'palette' => bakery_planning_driver_palette($id),
        ];
    }
    return $out;
}

/** L4 */
function bakery_planning_load_standing_routes(PDO $db, int $customerId = 0): array
{
    $origin = bakery_planning_origin($db);
    $sql = "SELECT sr.id, sr.customer_id, CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END AS dow,
                   sr.driver_id, sr.route_order, c.is_active
            FROM standing_routes sr
            JOIN customers c ON c.id = sr.customer_id {$origin}";
    $params = [];
    if ($customerId > 0) {
        $sql .= ' WHERE sr.customer_id = ?';
        $params[] = $customerId;
    }
    $sql .= ' ORDER BY sr.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = [
            'id' => (int)$row['id'],
            'customer_id' => (int)$row['customer_id'],
            'dow' => bakery_planning_norm_dow($row['dow']),
            'driver_id' => (int)$row['driver_id'],
            'route_order' => $row['route_order'] !== null ? (int)$row['route_order'] : null,
            'is_active' => (int)$row['is_active'] === 1 ? 1 : 0,
        ];
    }
    return $out;
}

/** L5 */
function bakery_planning_load_standing_lines(PDO $db, int $customerId = 0, bool $withNames = false): array
{
    $origin = bakery_planning_origin($db);
    $names = $withNames ? ', p.name AS product_name' : '';
    $join = $withNames ? ' JOIN products p ON p.id = so.product_id' : '';
    $sql = "SELECT so.customer_id, CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END AS dow,
                   so.product_id, so.quantity, c.is_active{$names}
            FROM standing_orders so
            JOIN customers c ON c.id = so.customer_id {$origin}{$join}
            WHERE so.quantity > 0";
    $params = [];
    if ($customerId > 0) {
        $sql .= ' AND so.customer_id = ?';
        $params[] = $customerId;
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $line = [
            'customer_id' => (int)$row['customer_id'],
            'dow' => bakery_planning_norm_dow($row['dow']),
            'product_id' => (int)$row['product_id'],
            'quantity' => (int)$row['quantity'],
            'is_active' => (int)$row['is_active'] === 1 ? 1 : 0,
        ];
        if ($withNames) {
            $line['product_name'] = (string)($row['product_name'] ?? '');
        }
        $out[] = $line;
    }
    return $out;
}

/** Cast one L6 row to typed values. NULL stays NULL. */
function bakery_planning_normalize_order(array $row): array
{
    $intOrNull = static function ($v): ?int {
        return ($v === null || $v === '') ? null : (int)$v;
    };
    $floatOrNull = static function ($v): ?float {
        return ($v === null || $v === '') ? null : (float)$v;
    };
    $strOrNull = static function ($v): ?string {
        return ($v === null || $v === '') ? null : (string)$v;
    };
    return [
        'id' => (int)$row['id'],
        'customer_id' => (int)$row['customer_id'],
        'order_date' => (string)$row['order_date'],
        'status' => $strOrNull($row['status'] ?? null),
        'created_at' => $strOrNull($row['created_at'] ?? null),
        'standing_fill_blocked' => (int)($row['standing_fill_blocked'] ?? 0),
        'total_amount' => $floatOrNull($row['total_amount'] ?? null),
        'delivery_order_total' => $floatOrNull($row['delivery_order_total'] ?? null),
        'delivery_confirmed_at' => $strOrNull($row['delivery_confirmed_at'] ?? null),
        'delivered_pieces' => $intOrNull($row['delivered_pieces'] ?? null),
        'credits_taken_back' => $intOrNull($row['credits_taken_back'] ?? null),
        'amount_collected' => $floatOrNull($row['amount_collected'] ?? null),
        'assignment_id' => $intOrNull($row['assignment_id'] ?? null),
        'driver_id' => $intOrNull($row['driver_id'] ?? null),
        'delivery_status' => $strOrNull($row['delivery_status'] ?? null),
        'route_order' => $intOrNull($row['route_order'] ?? null),
        'pcs' => (int)($row['pcs'] ?? 0),
        'ordered_value' => round((float)($row['ordered_value'] ?? 0), 2),
        'n_lines' => (int)($row['n_lines'] ?? 0),
        'unpriced_lines' => (int)($row['unpriced_lines'] ?? 0),
        'est_lines' => (int)($row['est_lines'] ?? 0),
        'dlv_lines' => (int)($row['dlv_lines'] ?? 0),
        'carry_id' => $intOrNull($row['carry_id'] ?? null),
        'carry_source_date' => $strOrNull($row['carry_source_date'] ?? null),
        'carry_backdated' => (int)($row['carry_backdated'] ?? 0) === 1,
        'carry_chained' => (int)($row['carry_chained'] ?? 0) === 1,
        'removal_id' => $intOrNull($row['removal_id'] ?? null),
        'removed_by_user_id' => $intOrNull($row['removed_by_user_id'] ?? null),
        'removed_by_name' => $strOrNull($row['removed_by_name'] ?? null),
        'removed_by_bot' => (int)($row['removed_by_bot'] ?? 0) === 1,
    ];
}

/** L6: the order-level model, one row per daily_orders row. */
function bakery_planning_load_orders(PDO $db, string $from, string $to, int $customerId = 0): array
{
    $s = bakery_planning_schema($db);
    $f = $s['frag'];
    $origin = bakery_planning_origin($db);
    $cidItems = $customerId > 0 ? ' AND o2.customer_id = ?' : '';
    $params = [];

    $carrySelect = 'NULL AS carry_id, NULL AS carry_source_date, 0 AS carry_backdated, 0 AS carry_chained';
    $carryJoin = '';
    if ($s['has_carry']) {
        $carrySelect = 'cf.carry_id, cf.source_date AS carry_source_date, cf.backdated AS carry_backdated, cf.chained AS carry_chained';
        $carryJoin = "LEFT JOIN (SELECT r.target_daily_order_id, MIN(r.id) AS carry_id, MIN(r.source_date) AS source_date,
                                        MAX(DATE(r.created_at) > r.target_date) AS backdated, MAX(p.id IS NOT NULL) AS chained
                                 FROM route_carry_forwards r
                                 LEFT JOIN route_carry_forwards p ON p.target_assignment_id = r.source_assignment_id
                                      AND p.status = 'active' AND p.outcome IN ('carried', 'restored')
                                 WHERE r.status = 'active' AND r.outcome IN ('carried', 'restored') AND r.target_date BETWEEN ? AND ?
                                 GROUP BY r.target_daily_order_id) cf ON cf.target_daily_order_id = o.id";
    }
    $removalSelect = 'NULL AS removal_id, NULL AS removed_by_user_id, NULL AS removed_by_name, 0 AS removed_by_bot';
    $removalJoin = '';
    if ($s['has_removals']) {
        $isBot = ($s['has_users'] && $s['has_is_bot']) ? 'COALESCE(u.is_bot, 0)' : '0';
        $userName = $s['has_users'] ? 'u.display_name' : 'NULL';
        $removalSelect = "rm.id AS removal_id, rm.removed_by_user_id, {$userName} AS removed_by_name, {$isBot} AS removed_by_bot";
        $removalJoin = "LEFT JOIN (SELECT customer_id, delivery_date, MIN(id) AS id FROM dated_route_removals
                                   WHERE delivery_date BETWEEN ? AND ? GROUP BY customer_id, delivery_date) rm1
                             ON rm1.customer_id = o.customer_id AND rm1.delivery_date = o.order_date
                        LEFT JOIN dated_route_removals rm ON rm.id = rm1.id";
        if ($s['has_users']) {
            $removalJoin .= ' LEFT JOIN users u ON u.id = rm.removed_by_user_id';
        }
    }

    $sql = "SELECT o.id, o.customer_id, o.order_date, o.status, o.created_at, {$f['fill_blocked']} AS standing_fill_blocked,
                   o.total_amount, {$f['delivery_order_total']} AS delivery_order_total, {$f['confirmed_at']} AS delivery_confirmed_at,
                   {$f['delivered_pieces']} AS delivered_pieces, {$f['credits']} AS credits_taken_back, {$f['amount_collected']} AS amount_collected,
                   a.id AS assignment_id, a.driver_id, a.delivery_status, a.route_order,
                   COALESCE(it.pcs, 0) AS pcs, COALESCE(it.ordv, 0) AS ordered_value, COALESCE(it.n_lines, 0) AS n_lines,
                   COALESCE(it.unpriced, 0) AS unpriced_lines, COALESCE(it.est_lines, 0) AS est_lines, COALESCE(it.dlv_lines, 0) AS dlv_lines,
                   {$carrySelect},
                   {$removalSelect}
            FROM daily_orders o
            JOIN customers c ON c.id = o.customer_id {$origin}
            LEFT JOIN (SELECT i.daily_order_id,
                              SUM(CASE WHEN {$f['not_credit']} THEN i.quantity ELSE 0 END) AS pcs,
                              SUM(CASE WHEN {$f['not_credit']} THEN i.quantity * COALESCE(i.unit_price, 0) ELSE 0 END) AS ordv,
                              SUM({$f['not_credit']}) AS n_lines,
                              SUM(({$f['not_credit']}) AND {$f['no_charge']} = 0 AND i.quantity > 0 AND COALESCE(i.unit_price, 0) <= 0) AS unpriced,
                              SUM(({$f['not_credit']}) AND {$f['est']} = 1) AS est_lines,
                              SUM(({$f['not_credit']}) AND {$f['delivered_quantity']} IS NOT NULL) AS dlv_lines
                       FROM daily_order_items i
                       JOIN daily_orders o2 ON o2.id = i.daily_order_id
                       WHERE o2.order_date BETWEEN ? AND ?{$cidItems}
                       GROUP BY i.daily_order_id) it ON it.daily_order_id = o.id
            LEFT JOIN (SELECT daily_order_id, delivery_date, MIN(id) AS id FROM daily_order_assignments
                       WHERE COALESCE(delivery_status, 'pending') <> 'cancelled' AND delivery_date BETWEEN ? AND ?
                       GROUP BY daily_order_id, delivery_date) a1 ON a1.daily_order_id = o.id AND a1.delivery_date = o.order_date
            LEFT JOIN daily_order_assignments a ON a.id = a1.id
            {$carryJoin}
            {$removalJoin}
            WHERE o.order_date BETWEEN ? AND ?";
    $params[] = $from;
    $params[] = $to;
    if ($customerId > 0) {
        $params[] = $customerId;
    }
    $params[] = $from;
    $params[] = $to;
    if ($s['has_carry']) {
        $params[] = $from;
        $params[] = $to;
    }
    if ($s['has_removals']) {
        $params[] = $from;
        $params[] = $to;
    }
    $params[] = $from;
    $params[] = $to;
    if ($customerId > 0) {
        $sql .= ' AND o.customer_id = ?';
        $params[] = $customerId;
    }
    $sql .= ' ORDER BY o.order_date, o.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = bakery_planning_normalize_order($row);
    }
    return $out;
}

/** L7: non-credit lines for a date range. */
function bakery_planning_load_lines(PDO $db, string $from, string $to, int $customerId = 0, bool $withNames = false): array
{
    $s = bakery_planning_schema($db);
    $f = $s['frag'];
    $origin = bakery_planning_origin($db);
    $extra = $withNames
        ? ", p.name AS product_name, {$f['delivered_quantity']} AS delivered_quantity, {$f['est']} AS delivered_quantity_estimated"
        : '';
    $join = $withNames ? ' JOIN products p ON p.id = i.product_id' : '';
    $sql = "SELECT i.daily_order_id, i.product_id, i.quantity, i.unit_price, i.line_total, {$f['no_charge']} AS is_no_charge{$extra}
            FROM daily_order_items i
            JOIN daily_orders o ON o.id = i.daily_order_id
            JOIN customers c ON c.id = o.customer_id {$origin}{$join}
            WHERE o.order_date BETWEEN ? AND ? AND {$f['not_credit']}";
    $params = [$from, $to];
    if ($customerId > 0) {
        $sql .= ' AND o.customer_id = ?';
        $params[] = $customerId;
    }
    $sql .= ' ORDER BY i.daily_order_id, i.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $line = [
            'daily_order_id' => (int)$row['daily_order_id'],
            'product_id' => (int)$row['product_id'],
            'quantity' => (int)$row['quantity'],
            'unit_price' => $row['unit_price'] !== null ? (float)$row['unit_price'] : null,
            'line_total' => $row['line_total'] !== null ? (float)$row['line_total'] : null,
            'is_no_charge' => (int)$row['is_no_charge'] === 1,
        ];
        if ($withNames) {
            $line['product_name'] = (string)($row['product_name'] ?? '');
            $line['delivered_quantity'] = $row['delivered_quantity'] !== null ? (int)$row['delivered_quantity'] : null;
            $line['delivered_quantity_estimated'] = (int)($row['delivered_quantity_estimated'] ?? 0) === 1;
        }
        $out[] = $line;
    }
    return $out;
}

/** L8: skips, date-range pauses and week pauses that exist. */
function bakery_planning_load_absences(PDO $db, string $from, string $to, int $customerId = 0): array
{
    $s = bakery_planning_schema($db);
    $parts = [];
    $params = [];
    $cid = $customerId > 0 ? ' AND customer_id = ?' : '';
    if ($s['has_skips']) {
        $parts[] = "SELECT 'skip' AS kind, customer_id, skip_date AS d_from, skip_date AS d_to FROM customer_delivery_skips WHERE skip_date BETWEEN ? AND ?{$cid}";
        array_push($params, $from, $to);
        if ($customerId > 0) {
            $params[] = $customerId;
        }
    }
    if ($s['has_range_pauses']) {
        $parts[] = "SELECT 'range' AS kind, customer_id, pause_start AS d_from, pause_end AS d_to FROM customer_delivery_pauses WHERE pause_start <= ? AND pause_end >= ?{$cid}";
        array_push($params, $to, $from);
        if ($customerId > 0) {
            $params[] = $customerId;
        }
    }
    if ($s['has_week_pauses']) {
        $monday = bakery_planning_add_days($from, -(bakery_planning_dow($from) - 1));
        $parts[] = "SELECT 'week' AS kind, customer_id, week_start AS d_from, DATE_ADD(week_start, INTERVAL 6 DAY) AS d_to FROM standing_order_pauses WHERE week_start BETWEEN ? AND ?{$cid}";
        array_push($params, $monday, $to);
        if ($customerId > 0) {
            $params[] = $customerId;
        }
    }
    if ($parts === []) {
        return [];
    }
    $stmt = $db->prepare(implode(' UNION ALL ', $parts));
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = [
            'kind' => (string)$row['kind'],
            'customer_id' => (int)$row['customer_id'],
            'd_from' => substr((string)$row['d_from'], 0, 10),
            'd_to' => substr((string)$row['d_to'], 0, 10),
        ];
    }
    return $out;
}

/** L9: photo days keyed by customer, so a substitute driver's photos count. */
function bakery_planning_load_photo_days(PDO $db, string $from, string $to): array
{
    if (!bakery_planning_schema($db)['has_photos']) {
        return [];
    }
    $stmt = $db->prepare(
        "SELECT p.customer_id, p.delivery_date, COUNT(*) AS n, SUM(p.photo_type = 'After') AS n_after,
                SUM(p.photo_type = 'Before') AS n_before, SUM(p.photo_type IN ('After', 'Receipt')) AS n_pod,
                MAX(CASE WHEN p.photo_type = 'After' THEN p.id END) AS after_id, MAX(p.id) AS any_id,
                MIN(CASE WHEN DATE(p.created_at) = p.delivery_date THEN TIME(p.created_at) END) AS first_at
         FROM driver_photos p
         WHERE p.customer_id IS NOT NULL AND p.delivery_date BETWEEN ? AND ?
         GROUP BY p.customer_id, p.delivery_date"
    );
    $stmt->execute([$from, $to]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['customer_id']][(string)$row['delivery_date']] = [
            'n' => (int)$row['n'],
            'n_after' => (int)$row['n_after'],
            'n_before' => (int)$row['n_before'],
            'n_pod' => (int)$row['n_pod'],
            'after_id' => $row['after_id'] !== null ? (int)$row['after_id'] : null,
            'any_id' => $row['any_id'] !== null ? (int)$row['any_id'] : null,
            'first_at' => $row['first_at'] !== null ? (string)$row['first_at'] : null,
        ];
    }
    return $out;
}

/** L10: drawer photos. Never constructs PhotoHandler (it mkdirs). */
function bakery_planning_load_drawer_photos(PDO $db, int $customerId, array $dates): array
{
    $dates = array_values(array_unique(array_filter(array_map('strval', $dates), static function ($d) {
        return bakery_planning_valid_ymd($d) !== null;
    })));
    if ($customerId <= 0 || $dates === [] || !bakery_planning_schema($db)['has_photos']) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($dates), '?'));
    $stmt = $db->prepare(
        "SELECT p.id, p.driver_id, p.customer_id, p.delivery_date, p.photo_type, p.filename, p.original_filename,
                p.file_path, p.created_at
         FROM driver_photos p WHERE p.customer_id = ? AND p.delivery_date IN ({$marks}) ORDER BY p.created_at, p.id"
    );
    $stmt->execute(array_merge([$customerId], $dates));
    $base = defined('BASE_URL') ? (string)BASE_URL : '';
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        $row['id'] = $id;
        $row['credited_driver_id'] = bakery_driver_photo_credited_driver_id($row);
        $row['thumb'] = $base . 'driver_photo.php?id=' . $id . '&size=thumb';
        $row['full'] = $base . 'driver_photo.php?id=' . $id;
        $out[(string)$row['delivery_date']][] = $row;
    }
    return $out;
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

/* ------------------------------------------------------------------------
 * 4.4 Cell resolver and lock
 * --------------------------------------------------------------------- */

/** Pure. Dated beats standing for this customer and date. */
function bakery_planning_cell(array $in): array
{
    $customer = $in['customer'] ?? [];
    $cid = (int)($customer['id'] ?? 0);
    $isActive = (int)($customer['is_active'] ?? 1) === 1;
    $date = (string)$in['date'];
    $dow = (int)($in['dow'] ?? bakery_planning_dow($date));
    $today = (string)$in['today'];
    $horizonEnd = (string)($in['horizon_end'] ?? $today);
    // Past the horizon, or on a horizon date the generator has not filled yet, a missing
    // order is expected: the cell is the standing forecast, never an attention state.
    $forecastOnly = $date >= $today && ($date > $horizonEnd || !empty($in['not_generated']));
    $standingQty = [];
    foreach (($in['standing_qty'] ?? []) as $pid => $q) {
        if ((int)$q > 0) {
            $standingQty[(int)$pid] = (int)$q;
        }
    }
    $standingPcs = array_sum($standingQty);
    $srd = (isset($in['standing_route_driver']) && $in['standing_route_driver'] !== null) ? (int)$in['standing_route_driver'] : null;
    $order = (isset($in['order']) && is_array($in['order'])) ? $in['order'] : null;
    $lines = is_array($in['lines'] ?? null) ? $in['lines'] : [];
    $abs = is_array($in['absence'] ?? null) ? $in['absence'] : [];
    $skip = !empty($abs['skip']);
    $paused = !empty($abs['range']) || !empty($abs['week']);
    $photo = is_array($in['photo_day'] ?? null) ? $in['photo_day'] : null;
    $fillBlocked = $order !== null && (int)($order['standing_fill_blocked'] ?? 0) === 1;

    $c = bakery_demand_review_empty_customer([
        'customer_id' => $cid,
        'customer_name' => (string)($customer['name'] ?? ''),
        'zone' => (string)($customer['zone_label'] ?? ''),
        'zone_label' => (string)($customer['zone_label'] ?? ''),
    ]);
    $c['has_standing'] = $standingPcs > 0;
    $c['has_daily'] = $order !== null;
    $c['standing_fill_blocked'] = $fillBlocked ? 1 : 0;
    $c['paused'] = $paused;
    $c['customer_skipped'] = $skip;
    $c['on_standing_route'] = $srd !== null;
    $c['special_units'] = 0;
    $lineMap = [];
    if ($c['has_standing']) {
        foreach ($standingQty as $pid => $q) {
            $lineMap[$pid] = ['standing_qty' => $q, 'daily_qty' => null, 'unit_price' => null, 'line_total' => null];
        }
    }
    if ($order !== null) {
        foreach ($lines as $line) {
            $pid = (int)$line['product_id'];
            if (!isset($lineMap[$pid])) {
                $lineMap[$pid] = ['standing_qty' => null, 'daily_qty' => null, 'unit_price' => null, 'line_total' => null];
            }
            $lineMap[$pid]['daily_qty'] = (int)($lineMap[$pid]['daily_qty'] ?? 0) + (int)$line['quantity'];
            $lineMap[$pid]['unit_price'] = $line['unit_price'] ?? null;
            if (array_key_exists('line_total', $line) && $line['line_total'] !== null) {
                $lineMap[$pid]['line_total'] = (float)($lineMap[$pid]['line_total'] ?? 0) + (float)$line['line_total'];
            }
        }
    }
    $c['line_map'] = $lineMap;
    $base = bakery_demand_review_classify_customer($c);

    $datedPcs = $order !== null ? (int)($order['pcs'] ?? 0) : null;
    $assignmentId = ($order !== null && ($order['assignment_id'] ?? null) !== null) ? (int)$order['assignment_id'] : null;
    $driverId = null;
    $ghostDriverId = null;
    if ($assignmentId !== null) {
        $driverId = ($order['driver_id'] ?? null) !== null ? (int)$order['driver_id'] : null;
    } elseif ($order === null) {
        $driverId = $srd;
    } else {
        $ghostDriverId = $srd;
    }
    $effQty = $order !== null ? (int)$datedPcs : $standingPcs;
    $carryId = ($order !== null && ($order['carry_id'] ?? null) !== null) ? (int)$order['carry_id'] : null;
    $removalId = ($order !== null && ($order['removal_id'] ?? null) !== null) ? (int)$order['removal_id'] : null;

    if (!$isActive && ($date >= $today || $order === null)) {
        // An inactive customer with no order on a past date had no delivery. Its old
        // standing pieces are not a quantity for that day.
        $state = $date >= $today ? 'inactive' : 'none';
        if ($order === null) {
            $effQty = 0;
            $driverId = null;
        }
    } elseif ($skip || ($paused && $order === null) || ($fillBlocked && (int)$datedPcs === 0)) {
        $state = 'skipped';
    } elseif ($order === null && $forecastOnly) {
        if ($standingPcs > 0) {
            $state = 'forecast';
        } else {
            // An on-demand route stop with nothing expected yet: neutral, the driver as a ghost.
            $state = 'none';
            $ghostDriverId = $driverId;
            $driverId = null;
            $effQty = 0;
        }
    } elseif ($order === null && $date < $today && $standingPcs > 0 && $srd === null) {
        // No order and no standing driver on a past date: nobody was expected to deliver.
        $state = 'none';
        $effQty = 0;
    } elseif ($removalId !== null && (int)$datedPcs > 0 && $assignmentId === null) {
        $state = 'removed_open';
    } elseif ($carryId !== null) {
        $state = 'carry';
    } elseif ($order !== null && $effQty > 0 && $driverId === null) {
        // A real order with pieces and no driver. With no order there is nothing to route.
        $state = 'unrouted';
    } elseif ($base === 'missing_daily' && $date >= $today && $date <= $horizonEnd) {
        $state = 'missing';
    } elseif ($base === 'missing_daily' && $date > $horizonEnd) {
        $state = 'forecast';
    } elseif ($base === 'missing_daily' && $date < $today) {
        $state = 'not_recorded';
    } elseif ($base === 'changed' || $base === 'one_off') {
        $state = $base;
    } elseif ($driverId !== null && $effQty === 0) {
        $state = 'route_empty';
    } elseif ($order === null && $standingPcs === 0 && $driverId === null) {
        $state = 'none';
    } elseif ($base === 'empty_daily') {
        // An order with no billable line. With pieces and a driver it is an unpriced order, not a match.
        $state = 'empty';
    } else {
        $state = 'matches';
    }

    $outcome = null;
    $visit = null;
    $visitKey = null;
    if ($date < $today && $assignmentId !== null) {
        $status = (string)($order['delivery_status'] ?? 'pending');
        if ($status === 'delivered' || bakery_planning_order_confirmed($order)) {
            $outcome = 'delivered';
            $visit = 'delivered';
        } elseif ($status === 'failed') {
            $outcome = 'failed';
            $visit = 'failed';
        } else {
            $nAll = (int)($photo['n'] ?? 0);
            $nAfter = (int)($photo['n_after'] ?? 0);
            $hasArrival = array_key_exists('n_before', $photo ?? []) ? (int)$photo['n_before'] > 0 : $nAll > $nAfter;
            $hasPod = array_key_exists('n_pod', $photo ?? []) ? (int)$photo['n_pod'] > 0 : $nAfter > 0;
            $visit = bakery_route_stop_visit_state($status, $hasArrival, $hasPod);
            if ($visit === 'arrived_not_closed') {
                $outcome = 'arrived_not_closed';
            } else {
                $outcome = 'not_recorded';
                if (in_array($state, ['matches', 'changed', 'one_off', 'route_empty', 'empty'], true)) {
                    $state = 'not_recorded';
                }
            }
        }
        $visitKey = bakery_route_summary_visit_status_key($visit);
    }

    $removal = null;
    if ($removalId !== null) {
        $removal = [
            'by_name' => $order['removed_by_name'] ?? null,
            'bot' => !empty($order['removed_by_bot']),
        ];
    }
    $drivers = is_array($in['drivers'] ?? null) ? $in['drivers'] : [];
    $driverName = static function (?int $id) use ($drivers): ?string {
        if ($id === null) {
            return null;
        }
        $d = $drivers[$id] ?? null;
        if (is_array($d)) {
            return (string)($d['name'] ?? ('#' . $id));
        }
        return is_string($d) ? $d : ('#' . $id);
    };

    $cell = [
        'customer_id' => $cid,
        'customer_name' => (string)($customer['name'] ?? ''),
        'date' => $date,
        'today' => $today,
        'dow' => $dow,
        'state' => $state,
        'base' => $base,
        'outcome' => $outcome,
        'visit_key' => $visitKey,
        'driver_id' => $driverId,
        'driver_name' => $driverName($driverId),
        'ghost_driver_id' => $ghostDriverId,
        'ghost_driver_name' => $driverName($ghostDriverId),
        'standing_pcs' => $standingPcs,
        'dated_pcs' => $datedPcs,
        'eff_qty' => $effQty,
        'order_id' => $order !== null ? (int)$order['id'] : null,
        'assignment_id' => $assignmentId,
        'order_status' => $order['status'] ?? null,
        'assignment_status' => $assignmentId !== null ? ($order['delivery_status'] ?? null) : null,
        'n_lines' => $order !== null ? (int)($order['n_lines'] ?? count($lines)) : 0,
        'fill_blocked' => $fillBlocked,
        'carry_id' => $carryId,
        'carry_source' => $carryId !== null ? ($order['carry_source_date'] ?? null) : null,
        'removal' => $removal,
        'skip' => $skip,
        'paused' => $paused,
        'forecast_only' => $forecastOnly,
        'marks' => [
            'photo' => $photo !== null && (int)($photo['n'] ?? 0) > 0,
            'confirmed' => $order !== null && bakery_planning_order_confirmed($order),
            // The real count, so the mark can say how many lines have no price.
            'unpriced' => $order !== null ? (int)($order['unpriced_lines'] ?? 0) : 0,
            'paused' => $paused,
            // Standing pieces ahead with no standing driver: a neutral note, not an order.
            'no_route' => $order === null && $isActive && $date >= $today && $standingPcs > 0 && $srd === null
                && in_array($state, ['forecast', 'missing'], true),
        ],
    ];
    $cell['attention'] = in_array($state, ['removed_open', 'carry', 'unrouted', 'missing', 'not_recorded', 'changed', 'route_empty'], true)
        || $outcome === 'failed';
    $cell['lock'] = bakery_planning_lock($cell, $customer, $today);
    $cell['editable'] = $cell['lock'] === null;
    return $cell;
}

/** First matching lock key, or null. Dated writers are offered only for tomorrow onward. */
function bakery_planning_lock(array $cell, array $customer, string $today): ?string
{
    if ((int)($customer['is_active'] ?? 1) !== 1) {
        return 'lock_inactive';
    }
    $date = (string)($cell['date'] ?? '');
    if ($date < $today) {
        return 'lock_past';
    }
    if ($date === $today) {
        return 'lock_today';
    }
    if (($cell['carry_id'] ?? null) !== null) {
        return 'lock_carry';
    }
    // An order that is out or delivered stays locked even when a skip or pause covers its day.
    if (($cell['order_id'] ?? null) !== null
        && bakery_demand_review_is_advanced_status($cell['order_status'] ?? null, $cell['assignment_status'] ?? null)) {
        return 'lock_advanced';
    }
    if (!empty($cell['skip'])) {
        return 'lock_skipped';
    }
    if (!empty($cell['paused'])) {
        return 'lock_paused';
    }
    return null;
}

/* ------------------------------------------------------------------------
 * 4.5 Row summary and sparkline
 * --------------------------------------------------------------------- */

function bakery_planning_row_summary(
    array $customerOrders,
    array $photoDays,
    array $underRecordedDates,
    array $standingPcsByDow,
    array $cellsForward,
    string $D,
    array $th,
    bool $partial,
    ?string $today = null
): array {
    $today = $today ?? date('Y-m-d');
    $onDemand = array_sum(array_map('intval', $standingPcsByDow)) <= 0;
    $weeks = (int)$th['sparkline_weeks'];
    $buckets = [];
    for ($k = 0; $k < $weeks; $k++) {
        $from = bakery_planning_add_days($D, -7 * ($k + 1));
        $to = bakery_planning_add_days($D, -7 * $k - 1);
        $hatched = false;
        foreach (bakery_planning_date_range($from, $to) as $d) {
            if (empty($underRecordedDates[$d])) {
                continue;
            }
            if ($onDemand || (int)($standingPcsByDow[bakery_planning_dow($d)] ?? 0) > 0) {
                $hatched = true;
                break;
            }
        }
        $ordered = 0;
        $kept = null;
        // Kept is only comparable with the pieces of the same closed stops. A stop never
        // closed out adds its pieces to ordered but nothing to kept, so it is counted apart.
        $orderedConfirmed = 0;
        $keptN = 0;
        $stopsN = 0;
        foreach ($customerOrders as $d => $o) {
            $d = (string)($o['order_date'] ?? $d);
            if ($d < $from || $d > $to || bakery_planning_is_carry($o)) {
                continue;
            }
            $ordered += (int)$o['pcs'];
            if ((int)$o['pcs'] > 0) {
                $stopsN++;
            }
            if (bakery_planning_order_confirmed($o) && ($o['delivered_pieces'] ?? null) !== null) {
                $kept = (int)($kept ?? 0) + (int)$o['delivered_pieces'] - (int)($o['credits_taken_back'] ?? 0);
                $orderedConfirmed += (int)$o['pcs'];
                $keptN++;
            }
        }
        $noKept = $hatched || $kept === null;
        $buckets[$k] = [
            'from' => $from,
            'to' => $to,
            'ordered' => $hatched ? null : $ordered,
            'kept' => $hatched ? null : $kept,
            'ordered_confirmed' => $noKept ? null : $orderedConfirmed,
            'kept_n' => $noKept ? null : $keptN,
            'stops_n' => $hatched ? null : $stopsN,
            'hatched' => $hatched,
        ];
    }
    $clean = [];
    foreach ($buckets as $b) {
        if (!$b['hatched']) {
            $clean[] = (int)$b['ordered'];
        }
    }
    $typicalWeek = count($clean) >= (int)$th['typical_min'] ? bakery_planning_median($clean) : null;
    $trend = null;
    if ($typicalWeek !== null && $typicalWeek > 0 && count($clean) >= 2) {
        $recent = ($clean[0] + $clean[1]) / 2;
        $trend = (int)round(($recent / $typicalWeek - 1) * 100);
    }

    $histFrom = bakery_planning_add_days($D, -(int)$th['history_days']);
    $histTo = bakery_planning_add_days($D, -1);
    $keptN = 0;
    $sumKept = 0;
    $sumPcs = 0;
    $sumCredits = 0;
    $sumDelivered = 0;
    $last = null;
    $lastLimit = min($D, $today);
    foreach ($customerOrders as $o) {
        $d = (string)$o['order_date'];
        if (bakery_planning_is_carry($o)) {
            continue;
        }
        if ($d >= $histFrom && $d <= $histTo && bakery_planning_order_confirmed($o) && ($o['delivered_pieces'] ?? null) !== null) {
            $keptN++;
            $sumKept += (int)$o['delivered_pieces'] - (int)($o['credits_taken_back'] ?? 0);
            $sumPcs += (int)$o['pcs'];
            $sumCredits += (int)($o['credits_taken_back'] ?? 0);
            $sumDelivered += (int)$o['delivered_pieces'];
        }
        if ($d < $lastLimit && (int)$o['pcs'] > 0 && ($last === null || $d > $last['date'])) {
            $outcome = 'no_driver';
            if (($o['assignment_id'] ?? null) !== null) {
                $outcome = bakery_planning_order_closed($o) ? 'closed' : 'not_closed';
            }
            $pd = $photoDays[$d] ?? null;
            $last = [
                'date' => $d,
                'pcs' => (int)$o['pcs'],
                'driver_id' => ($o['assignment_id'] ?? null) !== null ? (int)$o['driver_id'] : null,
                'outcome' => $outcome,
                'photo_id' => $pd !== null ? ($pd['after_id'] ?? $pd['any_id'] ?? null) : null,
            ];
        }
    }
    $thin = $keptN < (int)$th['kept_min_n'];
    $keptPct = (!$thin && $sumPcs > 0) ? (int)round(100 * $sumKept / $sumPcs) : null;
    $returnsPct = (!$thin && $sumDelivered > 0) ? (int)round(100 * $sumCredits / $sumDelivered) : null;

    $next = null;
    $nextFrom = max($D, $today);
    ksort($cellsForward);
    foreach ($cellsForward as $d => $cell) {
        $d = (string)($cell['date'] ?? $d);
        if ($d < $nextFrom) {
            continue;
        }
        if (in_array($cell['state'] ?? '', ['matches', 'changed', 'one_off', 'missing', 'forecast', 'unrouted'], true)
            && (int)($cell['eff_qty'] ?? 0) > 0) {
            $next = [
                'date' => $d,
                'pcs' => (int)$cell['eff_qty'],
                'driver_id' => $cell['driver_id'] ?? null,
                'basis' => (string)$cell['state'],
            ];
            break;
        }
    }

    return [
        'buckets' => $buckets,
        'typical_week' => $typicalWeek,
        'trend_pct' => $trend,
        'kept_n' => $keptN,
        'kept_pct' => $keptPct,
        'returns_pct' => $returnsPct,
        'last' => $last,
        'next' => $next,
        'partial' => $partial,
    ];
}

/** Server-rendered 8-week bars. A hatched week is full height and never drawn as 0. */
function bakery_planning_sparkline_svg(array $buckets): string
{
    $ordered = $buckets;
    krsort($ordered);
    $ordered = array_values($ordered);
    $max = 0;
    foreach ($ordered as $b) {
        if (empty($b['hatched']) && $b['ordered'] !== null) {
            $max = max($max, (int)$b['ordered']);
        }
    }
    $e = static function ($v): string {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    };
    $svg = '<svg class="pc-spark" viewBox="0 0 88 24" width="88" height="24" role="img" aria-label="'
        . $e(bakery_t('planning_console.sparkline_label')) . '">';
    foreach ($ordered as $i => $b) {
        $x = (int)($i * 11);
        $fromLabel = bakery_planning_date_short((string)$b['from']);
        if (!empty($b['hatched'])) {
            $svg .= '<rect class="pc-spark__na" x="' . $x . '" y="2" width="10" height="22"><title>'
                . $e(bakery_t('planning_console.sparkline_bar_unrecorded', ['date' => $fromLabel])) . '</title></rect>';
            continue;
        }
        $ord = (int)$b['ordered'];
        $kept = $b['kept'];
        // Kept against the pieces of the same closed stops (older buckets carry no such field).
        $oc = array_key_exists('ordered_confirmed', $b) ? $b['ordered_confirmed'] : ($kept !== null ? $ord : null);
        $keptN = array_key_exists('kept_n', $b) ? $b['kept_n'] : null;
        $stopsN = array_key_exists('stops_n', $b) ? $b['stops_n'] : null;
        $partialWeek = $kept !== null && $keptN !== null && $stopsN !== null && (int)$keptN < (int)$stopsN;
        if ($kept === null) {
            $title = bakery_t('planning_console.sparkline_bar_no_kept', ['date' => $fromLabel, 'pieces' => bakery_planning_num($ord)]);
        } elseif ($partialWeek) {
            $title = bakery_t('planning_console.sparkline_bar_partial', [
                'date' => $fromLabel,
                'pieces' => bakery_planning_num($ord),
                'kept' => bakery_planning_num((int)$kept),
                'confirmed' => bakery_planning_num((int)$oc),
                'stops' => bakery_planning_n('closed_stops', (int)$keptN),
            ]);
        } else {
            $title = bakery_t('planning_console.sparkline_bar', [
                'date' => $fromLabel,
                'pieces' => bakery_planning_num($ord),
                'kept' => bakery_planning_num((int)$kept),
            ]);
        }
        if ($ord <= 0 || $max <= 0) {
            $svg .= '<rect class="pc-spark__zero" x="' . $x . '" y="23" width="10" height="1"><title>' . $e($title) . '</title></rect>';
            continue;
        }
        $h = max(1, (int)round($ord / $max * 22));
        $svg .= '<g><title>' . $e($title) . '</title>'
            . '<rect class="pc-spark__bar" x="' . $x . '" y="' . (int)(24 - $h) . '" width="10" height="' . $h . '"></rect>';
        if ($kept !== null && (int)$kept > 0 && $oc !== null && (int)$oc > 0) {
            // The inner bar's share of the week bar is kept / pieces of the closed stops.
            $kh = max(1, min($h, (int)round($h * min((int)$kept, (int)$oc) / (int)$oc)));
            $svg .= '<rect class="pc-spark__kept' . ($partialWeek ? ' pc-spark__kept--partial' : '') . '" x="' . ($x + 2) . '" y="' . (int)(24 - $kh) . '" width="6" height="' . $kh . '"></rect>';
        }
        $svg .= '</g>';
    }
    return $svg . '</svg>';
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
    $closeFrom = bakery_planning_add_days($D, -(int)$th['closeout_days']);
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
    $gapFrom = bakery_planning_add_days($D, -(int)$th['gap_window_days']);
    $fillFrom = bakery_planning_add_days($D, -(int)$th['fill_window_days']);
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
    $confirmFrom = bakery_planning_add_days($D, -(int)$th['lapse_confirm_days']);
    $routedFrom = bakery_planning_add_days($D, -(int)$th['lapse_routed_days']);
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

    $sellFrom = bakery_planning_add_days($D, -(int)$th['sell_window_days']);
    $lateFrom = bakery_planning_add_days($D, -(int)$th['late_window_days']);
    $tinyFrom = bakery_planning_add_days($D, -(int)$th['tiny_window_days']);
    $quietFrom = bakery_planning_add_days($D, -(int)$th['ondemand_quiet_days']);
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
            if ($routed56 >= (int)$th['lapse_routed_min'] && $confirmed28 === 0) {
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
                $item['links'][] = bakery_planning_link_pair('self', ['date' => $D, 'view' => 'zones'], 'planning_console.view_zones');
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
        $item = bakery_planning_insight('R10', 'R10-' . $d, 'high', 'planning_console.ins_holiday', [
            'date' => bakery_planning_date_label($d),
            'pieces' => bakery_planning_num($pieces),
        ], ['n' => $pieces, 'date' => $d]);
        $item['sub'][] = ['planning_console.ins_holiday_note', []];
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
        $item['links'][] = bakery_planning_link_pair('zones');
        $item['links'][] = bakery_planning_link_pair('customers');
        $items[] = $item;
    }
    if ($inactiveCount > 0) {
        $item = bakery_planning_insight('R11', 'R11-inactive', 'info', 'planning_console.ins_inactive', [
            'count' => $inactiveCount,
            'pieces' => $inactivePcs,
        ], ['n' => $inactiveCount]);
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
    $from = bakery_planning_add_days($D, -(int)$th['closeout_days']);
    $to = bakery_planning_hist_end($D, $today);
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
    $span = ($req['span'] ?? 'next') === 'last' ? 'last' : 'next';
    $view = ($req['view'] ?? 'matrix') === 'zones' ? 'zones' : 'matrix';
    $req['date'] = $D;
    $req['span'] = $span;
    $req['view'] = $view;
    $win = bakery_planning_window($D, $span, $today);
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
    $lines = bakery_planning_load_lines($db, $matrixFrom, $matrixTo);
    $seriesTo = bakery_planning_add_days($D, (int)$th['holiday_lookahead_days']);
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
    $mix = bakery_planning_usual_mix($orders, bakery_planning_add_days($D, -(int)$th['usual_window_days']), $histEnd, $drivers);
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
    }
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

    return [
        'req' => $req,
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
    ];
}

/**
 * One read for the drawer: is this horizon date still waiting for generation? Counts the
 * active standing customers of that weekday and how many hold a non-carry dated order.
 */
function bakery_planning_date_not_generated(PDO $db, string $on, string $today, string $horizonEnd): bool
{
    if ($on < $today || $on > $horizonEnd) {
        return false;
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
    return bakery_planning_is_not_generated((int)$row['expected'], (int)$row['with_order'], (float)bakery_planning_thresholds()['not_generated_ratio']);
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
        'not_generated' => $order === null && bakery_planning_date_not_generated($db, $on, $today, $horizonEnd),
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

    $histEnd = bakery_planning_hist_end($on, $today);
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
            ], 'planning_console.action_save_standing', ['day' => $dayName], 'planning_console.confirm_standing', ['day' => bakery_planning_day_param($dow, true), 'customer' => (string)$d['customer']['name']], (int)$pid);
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

/** Tonight's carry estimate for today's open stops. Reads only. */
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
    foreach (bakery_pan_carry_source_stops($db, $date) as $stop) {
        $cid = (int)$stop['customer_id'];
        if (!isset($allowed[$cid])) {
            continue;
        }
        if (bakery_pan_carry_find($db, $date, $cid)) {
            continue;
        }
        if (!bakery_pan_carry_stop_is_eligible($db, $stop)) {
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
    ];
}

/* ------------------------------------------------------------------------
 * 4.8 Renderers. All text through bakery_t, all values escaped.
 * --------------------------------------------------------------------- */

function bakery_planning_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function bakery_planning_state_text(array $cell): string
{
    $state = (string)($cell['state'] ?? '');
    if ($state === 'not_recorded') {
        return bakery_t('route_health.not_recorded');
    }
    if ($state === 'carry') {
        return bakery_t('planning_console.state_carry', ['date' => bakery_planning_date_short((string)($cell['carry_source'] ?? ''))]);
    }
    if ($state === 'skipped' && !empty($cell['paused'])) {
        return bakery_t('planning_console.state_paused');
    }
    // A past "same as standing" with no outcome had no route stop: no delivery, never a match.
    if ($state === 'matches' && ($cell['outcome'] ?? null) === null
        && isset($cell['date'], $cell['today']) && (string)$cell['date'] < (string)$cell['today']) {
        return bakery_t('planning_console.state_none');
    }
    $keys = [
        'matches' => 'planning_console.state_matches',
        'changed' => 'planning_console.state_changed',
        'one_off' => 'planning_console.state_one_off',
        'missing' => 'planning_console.state_missing',
        'forecast' => 'planning_console.state_forecast',
        'unrouted' => 'planning_console.state_unrouted',
        'route_empty' => 'planning_console.state_route_empty',
        'empty' => 'planning_console.state_empty',
        'skipped' => 'planning_console.state_skipped',
        'removed_open' => 'planning_console.state_removed_open',
        'inactive' => 'planning_console.state_inactive',
        'none' => 'planning_console.state_none',
    ];
    return bakery_t($keys[$state] ?? 'planning_console.state_none');
}

function bakery_planning_lock_text(?string $lock): string
{
    $keys = [
        'lock_past' => 'planning_console.lock_past',
        'lock_today' => 'planning_console.lock_today',
        'lock_advanced' => 'planning_console.lock_advanced',
        'lock_skipped' => 'planning_console.lock_skipped',
        'lock_paused' => 'planning_console.lock_paused',
        'lock_carry' => 'planning_console.lock_carry',
        'lock_inactive' => 'planning_console.lock_inactive',
    ];
    return $lock !== null && isset($keys[$lock]) ? bakery_t($keys[$lock]) : '';
}

function bakery_planning_driver_chip(?int $driverId, ?string $name, bool $ghost = false): string
{
    if ($driverId === null) {
        return '<span class="pc-chip pc-chip--none">' . bakery_planning_h(bakery_t('planning_console.no_driver')) . '</span>';
    }
    $label = $ghost ? bakery_t('planning_console.ghost_standing', ['driver' => (string)$name]) : (string)$name;
    return '<span class="pc-chip' . ($ghost ? ' pc-chip--ghost' : '') . '" data-palette="' . bakery_planning_driver_palette($driverId) . '">'
        . bakery_planning_h($label) . '</span>';
}

/** Cell pieces text. Not recorded is never 0. */
function bakery_planning_cell_pieces_text(array $cell): string
{
    $state = (string)$cell['state'];
    $dated = $cell['dated_pcs'];
    $standing = (int)$cell['standing_pcs'];
    if ($state === 'not_recorded' && ($dated === null || (int)$dated <= 0)) {
        return bakery_t('route_health.not_recorded');
    }
    if (in_array($state, ['skipped', 'inactive', 'none'], true)) {
        return '';
    }
    if ($dated === null) {
        return $standing > 0 ? (string)$standing : '';
    }
    if ($standing > 0 && (int)$dated !== $standing) {
        return $standing . "\u{2192}" . (int)$dated;
    }
    return (string)(int)$dated;
}

/**
 * State and outcome classes for a cell. A past cell takes its outcome color:
 * the green matches class is only emitted with no outcome on a date >= today.
 */
function bakery_planning_cell_class(array $cell): string
{
    $state = preg_replace('/[^a-z_]/', '', (string)($cell['state'] ?? ''));
    $outcome = ($cell['outcome'] ?? null) !== null ? preg_replace('/[^a-z_]/', '', (string)$cell['outcome']) : '';
    $isPast = isset($cell['date'], $cell['today']) && (string)$cell['date'] < (string)$cell['today'];
    $stateClass = ($state === 'matches' && ($outcome !== '' || $isPast)) ? 'past' : $state;
    return 'pc-cell--' . $stateClass . ($outcome !== '' ? ' pc-cell--' . $outcome : '');
}

function bakery_planning_render_cell(array $cell, array $ctx = []): string
{
    $state = preg_replace('/[^a-z_]/', '', (string)$cell['state']);
    $name = (string)($ctx['customer_name'] ?? $cell['customer_name'] ?? '');
    $aria = $name . ', ' . bakery_planning_date_label((string)$cell['date']) . ', ' . bakery_planning_state_text($cell);
    $class = 'pc-cell ' . bakery_planning_cell_class($cell);
    $html = '<button type="button" class="' . bakery_planning_h($class) . '" data-pc-cell'
        . ' data-customer="' . (int)$cell['customer_id'] . '" data-date="' . bakery_planning_h($cell['date']) . '"'
        . ' data-state="' . bakery_planning_h($state) . '" data-attention="' . (!empty($cell['attention']) ? '1' : '0') . '"'
        . ' aria-label="' . bakery_planning_h($aria) . '">';
    if ($cell['driver_id'] !== null) {
        $html .= bakery_planning_driver_chip((int)$cell['driver_id'], (string)$cell['driver_name']);
    } elseif ($cell['ghost_driver_id'] !== null) {
        $html .= bakery_planning_driver_chip((int)$cell['ghost_driver_id'], (string)$cell['ghost_driver_name'], true);
    }
    $pieces = bakery_planning_cell_pieces_text($cell);
    if ($pieces !== '') {
        $html .= '<span class="pc-cell__qty">' . bakery_planning_h($pieces) . '</span>';
    }
    // Only exceptions print a word: an empty, inactive or future same-as-standing cell keeps
    // its state in the aria-label and its color.
    $isPast = (string)$cell['date'] < (string)($cell['today'] ?? '');
    $quiet = in_array($state, ['none', 'inactive'], true)
        || ($state === 'matches' && ($cell['outcome'] ?? null) === null && !$isPast);
    if (!$quiet) {
        $html .= '<span class="pc-cell__state">' . bakery_planning_h(bakery_planning_state_text($cell)) . '</span>';
    }
    if (!empty($cell['marks']['no_route'])) {
        $html .= '<span class="pc-cell__note">' . bakery_planning_h(bakery_t('planning_console.no_standing_route')) . '</span>';
    }
    $marks = '';
    if (!empty($cell['marks']['photo'])) {
        $marks .= '<span class="pc-mark pc-mark--photo" title="' . bakery_planning_h(bakery_t('planning_console.mark_photo')) . '"></span>';
    }
    if (!empty($cell['marks']['confirmed'])) {
        $marks .= '<span class="pc-mark pc-mark--confirmed" title="' . bakery_planning_h(bakery_t('planning_console.mark_confirmed')) . '"></span>';
    }
    if (!empty($cell['marks']['unpriced'])) {
        $marks .= '<span class="pc-mark pc-mark--unpriced" title="' . bakery_planning_h(bakery_planning_t('planning_console.flag_unpriced', ['count' => (int)$cell['marks']['unpriced']])) . '"></span>';
    }
    if ($marks !== '') {
        $html .= '<span class="pc-cell__marks">' . $marks . '</span>';
    }
    return $html . '</button>';
}

function bakery_planning_render_action(array $action, string $extraAttrs = ''): string
{
    $label = bakery_t($action['label_key'], $action['label_params'] ?? []);
    $attrs = ' data-pc-action="' . bakery_planning_h($action['action'] ?? ($action['kind'] ?? '')) . '"'
        . ' data-pc-endpoint="' . bakery_planning_h($action['endpoint'] ?? '') . '"'
        . ' data-pc-payload="' . bakery_planning_h(json_encode($action['payload'] ?? [], JSON_UNESCAPED_UNICODE)) . '"';
    // The shared route writer re-inserts the row, so any driver change sends the stop to the
    // end of that driver's route. Say so before every driver change, one-click rail buttons included.
    if (empty($action['confirm_key']) && ($action['action'] ?? ($action['kind'] ?? '')) === 'save_route') {
        $action['confirm_key'] = 'planning_console.confirm_route_change';
        $action['confirm_params'] = ['day' => bakery_planning_day_param((int)($action['payload']['day_of_week'] ?? 1))];
    }
    if (!empty($action['confirm_key'])) {
        $attrs .= ' data-confirm="' . bakery_planning_h(bakery_t($action['confirm_key'], $action['confirm_params'] ?? [])) . '"';
    }
    $variant = preg_replace('/[^a-z]/', '', (string)($action['variant'] ?? ''));
    return '<button type="button" class="pc-btn' . ($variant !== '' ? ' pc-btn--' . $variant : '') . '"' . $attrs . $extraAttrs . '>' . bakery_planning_h($label) . '</button>';
}

function bakery_planning_render_links(array $links): string
{
    $html = '';
    foreach ($links as $pair) {
        if (!is_array($pair) || count($pair) < 2 || (string)$pair[1] === '') {
            continue;
        }
        $html .= '<a class="pc-link" href="' . bakery_planning_h($pair[1]) . '">' . bakery_planning_h(bakery_t((string)$pair[0])) . '</a>';
    }
    return $html === '' ? '' : '<p class="pc-links">' . $html . '</p>';
}

function bakery_planning_render_drawer(array $d, array $ctx = []): string
{
    $cell = $d['cell'];
    $cust = $d['customer'];
    $cid = (int)$cust['id'];
    $date = (string)$d['date'];
    $dow = (int)$d['dow'];
    $dayName = bakery_planning_day_name($dow);
    $dayParam = bakery_planning_day_param($dow);
    $h = 'bakery_planning_h';
    $html = '<section class="pc-drawer__body" data-pc-drawer-body data-customer="' . $cid . '" data-date="' . $h($date) . '"'
        . ' data-pc-dirty-text="' . $h(bakery_t('planning_console.drawer_dirty')) . '"'
        . ' data-pc-other-dirty-text="' . $h(bakery_t('planning_console.other_column_dirty')) . '"'
        . ' data-pc-none-text="' . $h(bakery_t('planning_console.nothing_changed')) . '">';
    $html .= '<header class="pc-drawer__head"><h2><a href="' . $h(bakery_planning_link('hub', ['customer_id' => $cid, 'date' => $date])) . '">'
        . $h($cust['name']) . '</a></h2>'
        . '<p class="pc-drawer__date">' . $h(bakery_planning_date_label($date)) . '</p>'
        . '<p class="pc-drawer__state ' . $h(bakery_planning_cell_class($cell)) . '">' . $h(bakery_planning_state_text($cell)) . '</p>'
        . '<button type="button" class="pc-btn pc-drawer__close" data-pc-close>' . $h(bakery_t('common.close')) . '</button></header>';

    // 1. Summary: standing against this day, and the stored order value.
    $parts = [];
    if ((int)$cell['standing_pcs'] > 0) {
        $parts[] = bakery_t('planning_console.summary_standing', ['pieces' => bakery_planning_n('pieces', (int)$cell['standing_pcs'])]);
    }
    if ($cell['order_id'] !== null && $cell['dated_pcs'] !== null) {
        $parts[] = bakery_t('planning_console.summary_dated', ['pieces' => bakery_planning_n('pieces', (int)$cell['dated_pcs'])]);
    }
    if (is_array($d['order'] ?? null)) {
        $money = bakery_planning_money($d['order'], $date <= (string)($d['today'] ?? $date));
        $parts[] = bakery_t('planning_console.strip_ordered', ['amount' => bakery_planning_money_label($money['ordered'])])
            . (!empty($money['ordered_partial']) ? ' (' . bakery_planning_t('planning_console.flag_unpriced', ['count' => (int)($d['order']['unpriced_lines'] ?? 0)]) . ')' : '');
    }
    if (!empty($cell['marks']['no_route'])) {
        $parts[] = bakery_t('planning_console.no_standing_route');
    }
    if ($parts !== []) {
        $html .= '<p class="pc-drawer__summary">' . $h(implode(' · ', $parts)) . '</p>';
    }

    if ($cell['lock'] !== null) {
        $html .= '<p class="pc-lock">' . $h(bakery_planning_lock_text($cell['lock'])) . '</p>';
        if ($cell['lock'] === 'lock_carry') {
            $html .= bakery_planning_render_links([bakery_planning_link_pair('driver_assignment', ['date' => $date], 'planning_console.action_remove_carry')]);
        } else {
            $html .= bakery_planning_render_links([bakery_planning_link_pair('daily_orders', ['date' => $date, 'view' => 'edit', 'review' => 'all', 'customer' => (string)$cust['name'], 'order_id' => (int)($cell['order_id'] ?? 0)])]);
        }
    }

    $actionsByProduct = [];
    $otherActions = [];
    foreach ($d['actions'] ?? [] as $a) {
        if ($a['product_id'] !== null) {
            $actionsByProduct[(int)$a['product_id']][$a['action']] = $a;
        } else {
            $otherActions[] = $a;
        }
    }

    // 2. What happened on this weekday: photos, amounts, outcome.
    $html .= '<h3>' . $h(bakery_t('planning_console.drawer_history', ['day' => bakery_planning_day_param($dow, true)])) . '</h3>';
    if (empty($d['history'])) {
        $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.history_none')) . '</p>';
    } else {
        $html .= '<ul class="pc-history">';
        foreach ($d['history'] as $hst) {
            $outcomeText = $hst['visit_key'] !== null ? bakery_t((string)$hst['visit_key'])
                : bakery_t('planning_console.last_no_driver');
            if ($hst['outcome'] === 'not_recorded') {
                $outcomeText = bakery_t('route_health.not_recorded');
            }
            $html .= '<li class="pc-history__item pc-cell--' . $h($hst['outcome']) . '">';
            if ($hst['hero'] !== null) {
                $html .= '<a href="' . $h($hst['hero']['full']) . '"><img src="' . $h($hst['hero']['thumb']) . '" width="40" height="40" loading="lazy" alt="' . $h(bakery_t('planning_console.link_photo')) . '"></a>';
            }
            $html .= '<strong>' . $h(bakery_planning_date_label($hst['date'])) . '</strong> ';
            $html .= bakery_planning_driver_chip($hst['driver_id'], $hst['driver']) . ' <span>' . $h($outcomeText) . '</span>';
            if ($hst['carry']) {
                $html .= ' <span class="pc-tag">' . $h(bakery_t('planning_console.state_carry', ['date' => ''])) . '</span>';
            }
            $money = $hst['money'];
            $amount = bakery_planning_money_label($money['ordered']);
            if (!empty($money['ordered_partial'])) {
                $amount .= ' (' . bakery_planning_t('planning_console.flag_unpriced', ['count' => (int)($hst['unpriced'] ?? 0)]) . ')';
            }
            $html .= '<br><span>' . $h(bakery_t('planning_console.history_ordered', ['pieces' => bakery_planning_n('pieces', (int)$hst['pcs']), 'amount' => $amount])) . '</span>';
            $html .= ' <span>' . $h($money['confirmed'] !== null ? bakery_t('planning_console.history_confirmed', ['amount' => bakery_route_summary_format_money($money['confirmed'])]) : bakery_t('planning_console.history_unconfirmed')) . '</span>';
            if ($money['cash'] !== null) {
                $html .= ' <span>' . $h(bakery_t('planning_console.history_cash', ['amount' => bakery_route_summary_format_money($money['cash'])])) . '</span>';
            }
            if ($hst['kept'] !== null) {
                $html .= ' <span>' . $h(bakery_t('planning_console.history_kept', ['kept' => bakery_planning_num((int)$hst['kept']), 'ordered' => bakery_planning_num((int)$hst['pcs'])])) . '</span>';
            }
            if ($hst['credits'] !== null && (int)$hst['credits'] > 0) {
                $html .= ' <span>' . $h(bakery_planning_t('planning_console.history_credits', ['count' => (int)$hst['credits']])) . '</span>';
            }
            $html .= ' <span>' . $h($hst['photos'] !== [] ? bakery_planning_t('planning_console.history_photos', ['count' => count($hst['photos'])]) : bakery_t('planning_console.history_no_photo')) . '</span>';
            if ($hst['money']['confirmed'] !== null) {
                $html .= ' <a class="pc-link" href="' . $h(bakery_planning_link('invoice', ['daily_order_id' => (int)$hst['order_id']])) . '">' . $h(bakery_t('planning_console.link_invoice')) . '</a>';
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
    }
    $acc = $d['acceptance'];
    if ($acc === null || $acc['pct'] === null) {
        $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.acceptance_thin')) . '</p>';
    } else {
        $html .= '<p>' . $h(bakery_planning_t('planning_console.acceptance', ['pct' => (int)$acc['pct'], 'count' => (int)$acc['n']])) . '</p>';
        if ($acc['est_pct'] !== null && $acc['est_pct'] > 0) {
            $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.acceptance_estimated', ['pct' => (int)$acc['est_pct']])) . '</p>';
        }
    }

    // 3. Route.
    $html .= '<h3>' . $h(bakery_t('planning_console.drawer_route')) . '</h3><dl class="pc-route">';
    $sd = $d['standing_driver'];
    $html .= '<dt>' . $h(bakery_t('planning_console.standing_driver', ['day' => $dayParam])) . '</dt><dd>'
        . bakery_planning_driver_chip($sd['id'] ?? null, $sd['name'] ?? null) . '</dd>';
    $dd = $d['dated_driver'];
    $html .= '<dt>' . $h(bakery_t('planning_console.dated_driver')) . '</dt><dd>' . bakery_planning_driver_chip($dd['id'] ?? null, $dd['name'] ?? null) . '</dd>';
    $usual = $d['usual'] ?? [];
    if (($usual['usual_driver_id'] ?? null) !== null) {
        $html .= '<dt></dt><dd>' . $h(bakery_t('planning_console.usual_driver', [
            'driver' => (string)$usual['usual_name'],
            'visits' => (int)$usual['usual_visits'],
            'total' => (int)($usual['total'] ?? 0),
        ])) . '</dd>';
    }
    $html .= '</dl>';
    if (!empty($d['removal'])) {
        $r = $d['removal'];
        $text = !empty($r['bot']) ? bakery_t('planning_console.removed_by_bot')
            : (($r['by_name'] ?? null) !== null ? bakery_t('planning_console.removed_by', ['name' => (string)$r['by_name']]) : bakery_t('planning_console.removed_by_unknown'));
        $html .= '<p class="pc-note">' . $h($text) . '</p>';
    }
    $routeActions = array_values(array_filter($otherActions, static function ($a) {
        return $a['action'] === 'save_route';
    }));
    if ($routeActions !== []) {
        $selId = 'pc-drv-' . $cid . '-' . $dow;
        $html .= '<p class="pc-route-edit"><select id="' . $h($selId) . '" class="pc-select" aria-label="' . $h(bakery_t('planning_console.standing_driver', ['day' => $dayParam])) . '">';
        $html .= '<option value="0">' . $h(bakery_t('planning_console.no_driver')) . '</option>';
        foreach ($d['drivers'] ?? [] as $drv) {
            if (!empty($drv['archived'])) {
                continue;
            }
            $selected = (int)($sd['id'] ?? 0) === (int)$drv['id'] ? ' selected' : '';
            $html .= '<option value="' . (int)$drv['id'] . '"' . $selected . '>' . $h($drv['name']) . '</option>';
        }
        $html .= '</select>';
        $danger = '';
        foreach ($routeActions as $a) {
            if (($a['variant'] ?? '') === 'danger') {
                $danger .= bakery_planning_render_action($a);
                continue;
            }
            $extra = $a['label_key'] === 'planning_console.action_set_driver' ? ' data-pc-input="' . $h($selId) . '" data-pc-input-field="driver_id"' : '';
            $html .= bakery_planning_render_action($a, $extra);
        }
        $html .= '</p>';
        if ($danger !== '') {
            // Kept apart from the select so it never reads as one of its values.
            $html .= '<p class="pc-route-remove">' . $danger . '</p>';
        }
        if (!empty($d['planned_driver_dates'])) {
            $pairs = [];
            foreach ($d['planned_driver_dates'] as $pd) {
                $pairs[] = '<a class="pc-link" href="' . $h(bakery_planning_link('driver_assignment', ['date' => $pd])) . '">' . $h(bakery_planning_date_short($pd)) . '</a>';
            }
            $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.notice_planned_driver')) . ' ' . implode(' ', $pairs) . '</p>';
        }
    }

    // 4. Products: one compact table, one pair of save buttons for the changed lines.
    $html .= '<h3>' . $h(bakery_t('planning_console.drawer_lines')) . '</h3>';
    $showDelivered = false;
    foreach ($d['lines'] as $line) {
        $showDelivered = $showDelivered || $line['delivered_qty'] !== null;
    }
    $html .= '<table class="pc-lines' . ($showDelivered ? ' pc-lines--delivered' : '') . '"><thead><tr><th>' . $h(bakery_t('planning_console.col_product')) . '</th><th>'
        . $h(bakery_t('planning_console.col_standing', ['day' => $dayParam])) . '</th><th>' . $h(bakery_t('planning_console.col_dated')) . '</th>'
        . ($showDelivered ? '<th>' . $h(bakery_t('planning_console.col_delivered')) . '</th>' : '') . '</tr></thead><tbody>';
    $hasStandingInputs = false;
    $hasDatedInputs = false;
    $restoreDiffers = false;
    $standingPositive = false;
    $input = static function (string $id, string $field, int $pid, int $value, array $action, string $label, ?int $standingValue = null) use ($h): string {
        return '<input type="number" min="0" step="1" inputmode="numeric" class="pc-qty" id="' . $h($id) . '"'
            . ' value="' . $value . '" data-orig="' . $value . '" data-pc-line="' . $pid . '" data-pc-field="' . $h($field) . '"'
            . ($standingValue !== null ? ' data-standing="' . $standingValue . '"' : '')
            . ' data-pc-line-action="' . $h($action['action']) . '" data-pc-line-endpoint="' . $h($action['endpoint']) . '"'
            . ' data-pc-payload="' . $h(json_encode($action['payload'], JSON_UNESCAPED_UNICODE)) . '"'
            . ' aria-label="' . $h($label) . '">';
    };
    foreach ($d['lines'] as $pid => $line) {
        $pid = (int)$pid;
        $base = 'pc-q-' . $cid . '-' . preg_replace('/[^0-9]/', '', $date) . '-' . $pid;
        $standingQty = $line['standing_qty'] === null ? 0 : (int)$line['standing_qty'];
        $standingPositive = $standingPositive || $standingQty > 0;
        $html .= '<tr data-pc-product="' . $h($line['name']) . '"><td>' . $h($line['name']) . '</td>';
        if (isset($actionsByProduct[$pid]['save_order'])) {
            $hasStandingInputs = true;
            $html .= '<td>' . $input($base . '-s', 'standing', $pid, $standingQty, $actionsByProduct[$pid]['save_order'],
                bakery_t('planning_console.col_standing', ['day' => $dayParam]) . ' ' . $line['name']) . '</td>';
        } else {
            $html .= '<td>' . $h($line['standing_qty'] === null ? '' : bakery_planning_num((int)$line['standing_qty'])) . '</td>';
        }
        if (isset($actionsByProduct[$pid]['set_dated_quantity'])) {
            $hasDatedInputs = true;
            if ($line['dated_qty'] === null ? $standingQty > 0 : (int)$line['dated_qty'] !== $standingQty) {
                $restoreDiffers = true;
            }
            $html .= '<td>' . $input($base . '-d', 'dated', $pid, (int)($line['dated_qty'] ?? $line['standing_qty'] ?? 0), $actionsByProduct[$pid]['set_dated_quantity'],
                bakery_t('planning_console.col_dated') . ' ' . $line['name'], $standingQty) . '</td>';
        } else {
            $html .= '<td>' . $h($line['dated_qty'] === null ? '' : bakery_planning_num((int)$line['dated_qty'])) . '</td>';
        }
        $delivered = $line['delivered_qty'] === null ? '' : bakery_planning_num((int)$line['delivered_qty']) . ($line['estimated'] ? ' (' . bakery_t('planning_console.estimated') . ')' : '');
        $html .= ($showDelivered ? '<td>' . $h($delivered) . '</td>' : '') . '</tr>';
    }
    $html .= '</tbody></table>';
    if ($hasStandingInputs || $hasDatedInputs) {
        $html .= '<p class="pc-batch">';
        if ($hasStandingInputs) {
            $confirmParams = ['day' => bakery_planning_day_param($dow, true), 'customer' => (string)$cust['name']];
            $html .= '<button type="button" class="pc-btn pc-btn--primary" data-pc-batch="standing"'
                . ' data-confirm-one="' . $h(bakery_t('planning_console.confirm_standing_batch_one', ['count' => 1] + $confirmParams)) . '"'
                . ' data-confirm-many="' . $h(bakery_t('planning_console.confirm_standing_batch', ['count' => '%COUNT%'] + $confirmParams)) . '">'
                . $h(bakery_t('planning_console.action_save_standing', ['day' => $dayParam])) . '</button>';
            $html .= '<button type="button" class="pc-btn" data-pc-zero="standing">' . $h(bakery_t('planning_console.action_zero_standing', ['day' => $dayParam])) . '</button>';
        }
        if ($hasDatedInputs) {
            $html .= '<button type="button" class="pc-btn pc-btn--primary" data-pc-batch="dated">' . $h(bakery_t('planning_console.action_save_dated')) . '</button>';
            // Every differing line goes back to its standing quantity (0 for lines not in standing),
            // one set_dated_quantity per line. Offered only when a line differs.
            if ($cell['order_id'] !== null && $standingPositive && $restoreDiffers) {
                $html .= '<button type="button" class="pc-btn" data-pc-restore>' . $h(bakery_t('planning_console.action_restore_standing')) . '</button>';
            }
        }
        $html .= '</p>';
    }
    $html .= bakery_planning_render_links([bakery_planning_link_pair('som', ['customer_id' => $cid, 'day' => $dow], 'planning_console.other_products')]);
    // Generated dated orders keep their quantities when standing changes, the drawer's own date included.
    $unchanged = array_values($d['unchanged_dates'] ?? []);
    if ($unchanged !== []) {
        $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.notice_unchanged_days', ['dates' => implode(', ', array_map('bakery_planning_date_short', $unchanged))])) . '</p>';
    }

    // 5. Day actions.
    $dayActions = array_values(array_filter($otherActions, static function ($a) {
        return $a['action'] !== 'save_route';
    }));
    if ($dayActions !== []) {
        $html .= '<p class="pc-actions">';
        foreach ($dayActions as $a) {
            $extra = !empty($a['none_text_key']) ? ' data-pc-none-text="' . $h(bakery_t((string)$a['none_text_key'])) . '"' : '';
            $html .= bakery_planning_render_action($a, $extra);
        }
        $html .= '</p>';
    }
    $html .= bakery_planning_render_links($d['links'] ?? []);
    return $html . '</section>';
}

function bakery_planning_insight_text(string $key, array $params): string
{
    return bakery_planning_t($key, $params);
}

function bakery_planning_render_insight(array $item, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $sev = preg_replace('/[^a-z]/', '', (string)$item['severity']);
    $html = '<li class="pc-ins pc-ins--' . $h($sev) . '" data-pc-insight="' . $h($item['id']) . '"'
        . ($item['customer_id'] !== null ? ' data-customer="' . (int)$item['customer_id'] . '"' : '')
        . ($item['date'] !== null ? ' data-date="' . $h($item['date']) . '"' : '') . '>';
    $html .= '<p class="pc-ins__text">' . $h(bakery_planning_insight_text((string)$item['key'], $item['params'] ?? [])) . '</p>';
    foreach ($item['sub'] ?? [] as $sub) {
        $html .= '<p class="pc-ins__sub">' . $h(bakery_planning_t((string)$sub[0], $sub[1] ?? [])) . '</p>';
    }
    $action = $item['action'] ?? null;
    if (is_array($action)) {
        if ($action['kind'] === 'drawer') {
            $href = bakery_planning_link('self', array_merge($ctx['self_params'] ?? [], [
                'customer_id' => (int)$action['payload']['customer_id'],
                'on' => (string)$action['payload']['on'],
            ]));
            // Say what the click does and whom it opens, not just a date.
            $on = (string)$action['payload']['on'];
            $cust = trim((string)($item['params']['customer'] ?? ''));
            $label = $cust === ''
                ? bakery_planning_date_label($on)
                : bakery_t((string)($action['label_key'] ?? 'planning_console.action_open_day'), ['customer' => $cust, 'date' => bakery_planning_date_label($on)]);
            $html .= '<p><a class="pc-btn" data-pc-open-drawer data-customer="' . (int)$action['payload']['customer_id'] . '" data-date="'
                . $h($on) . '" href="' . $h($href) . '" aria-label="' . $h($label) . '">' . $h($label) . '</a></p>';
        } else {
            $html .= '<p>' . bakery_planning_render_action([
                'action' => $action['kind'],
                'endpoint' => $action['endpoint'],
                'payload' => $action['payload'],
                'label_key' => $action['label_key'] ?? ($action['kind'] === 'save_route' ? 'planning_console.action_set_driver' : 'planning_console.action_skip_day'),
                'label_params' => $action['label_params'] ?? [],
                'confirm_key' => $action['confirm_key'] ?? null,
                'confirm_params' => $action['confirm_params'] ?? [],
            ]) . '</p>';
        }
    }
    $html .= bakery_planning_render_links($item['links'] ?? []);
    return $html . '</li>';
}

/* ------------------------------------------------------------------------
 * Page renderers (section 3). The page script only echoes these, so the
 * whole body can be rendered and checked from the test suite.
 * --------------------------------------------------------------------- */

/** Whole-dollar label for the narrow strip cards. Display only, from stored values. */
function bakery_planning_money_short(float $amount): string
{
    return '$' . number_format(round($amount), 0);
}

/** Filters that every console link carries (date, span, view, zone, driver). */
function bakery_planning_self_params(array $m): array
{
    $req = $m['req'] ?? [];
    return [
        'date' => (string)($req['date'] ?? ''),
        'span' => (string)($req['span'] ?? 'next'),
        'view' => (string)($req['view'] ?? 'matrix'),
        'zone' => (string)($req['zone'] ?? ''),
        'driver' => (int)($req['driver_id'] ?? 0),
    ];
}

function bakery_planning_self_link(array $m, array $override = []): string
{
    $params = array_merge(bakery_planning_self_params($m), $override);
    if (($params['span'] ?? '') === 'next') {
        unset($params['span']);
    }
    if (($params['view'] ?? '') === 'matrix') {
        unset($params['view']);
    }
    return bakery_planning_link('self', $params);
}

/** The matrix column shown on a phone: D, or the last date of a "last" span. */
function bakery_planning_active_date(array $m): string
{
    $dates = $m['dates'] ?? [];
    $D = (string)($m['req']['date'] ?? '');
    if (in_array($D, $dates, true)) {
        return $D;
    }
    return $dates !== [] ? (string)$dates[count($dates) - 1] : $D;
}

function bakery_planning_zone_display(string $zone): string
{
    return $zone === '__none' ? bakery_t('planning_console.no_zone') : $zone;
}

function bakery_planning_safe_color(string $color): string
{
    $color = strtolower(trim($color));
    return preg_match('/^#[0-9a-f]{6}$/', $color) === 1 ? $color : '';
}

function bakery_planning_driver_name(array $m, ?int $driverId): string
{
    if ($driverId === null) {
        return '';
    }
    return (string)($m['drivers'][$driverId]['name'] ?? ('#' . $driverId));
}

/** Page bootstrap for window.__PLANNING_CONSOLE__. Kept small: the inline script must stay under 2,000 chars. */
function bakery_planning_bootstrap(array $m, string $today): array
{
    $req = $m['req'] ?? [];
    $base = defined('BASE_URL') ? (string)BASE_URL : '';
    return [
        'date' => (string)($req['date'] ?? $today),
        'today' => $today,
        'span' => (string)($req['span'] ?? 'next'),
        'view' => (string)($req['view'] ?? 'matrix'),
        'state' => (string)($req['state'] ?? ''),
        'q' => (string)($req['q'] ?? ''),
        'dates' => array_values($m['dates'] ?? []),
        'urls' => [
            'self' => $base . 'planning_console.php',
            'daily' => $base . 'daily_orders_api.php',
            'som' => $base . 'standing_orders_manager_api.php',
            'routes' => $base . 'standing_routes.php',
        ],
        'i18n' => [
            'saving' => bakery_t('planning_console.saving'),
            'saved' => bakery_t('planning_console.saved'),
            'save_failed' => bakery_t('planning_console.save_failed'),
            'session_expired' => bakery_t('planning_console.session_expired'),
            'network_error' => bakery_t('planning_console.network_error'),
            'loading' => bakery_t('planning_console.loading'),
            'row_stale' => bakery_t('planning_console.row_stale'),
        ],
    ];
}

function bakery_planning_render_header(array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $req = $m['req'];
    $D = (string)$req['date'];
    $today = (string)$m['today'];
    $html = '';
    if (!empty($m['trust'])) {
        $html .= '<p class="pc-banner" role="note">' . $h(bakery_t('planning_console.trust_banner', [
            'closed' => (int)$m['trust']['closed'],
            'total' => (int)$m['trust']['total'],
        ])) . '</p>';
    }
    $html .= '<header class="pc-head"><div class="pc-head__copy">'
        . '<p class="pc-eyebrow">' . $h(bakery_t('planning_console.eyebrow')) . '</p>'
        . '<h1>' . $h(bakery_t('page.planning_console')) . '</h1>'
        . '<p class="pc-subtitle">' . $h(bakery_t('planning_console.subtitle')) . '</p></div>';

    $html .= '<nav class="pc-head__nav" aria-label="' . $h(bakery_t('planning_console.date_label')) . '">'
        . '<div class="pc-seg">'
        . '<a class="pc-btn" href="' . $h(bakery_planning_self_link($m, ['date' => bakery_planning_add_days($D, -7)])) . '">' . $h(bakery_t('planning_console.back_7')) . '</a>'
        . '<a class="pc-btn' . ($D === $today ? ' is-current' : '') . '" href="' . $h(bakery_planning_self_link($m, ['date' => $today])) . '"' . ($D === $today ? ' aria-current="date"' : '') . '>' . $h(bakery_t('common.today')) . '</a>'
        . '<a class="pc-btn" href="' . $h(bakery_planning_self_link($m, ['date' => bakery_planning_add_days($D, 7)])) . '">' . $h(bakery_t('planning_console.ahead_7')) . '</a>'
        . '</div>';
    $toggle = static function (string $key, string $current, array $options) use ($m, $h): string {
        $out = '<div class="pc-seg" role="group">';
        foreach ($options as $value => $labelKey) {
            $on = $current === $value;
            $out .= '<a class="pc-btn' . ($on ? ' is-current' : '') . '" href="' . $h(bakery_planning_self_link($m, [$key => $value])) . '"'
                . ($on ? ' aria-current="page"' : '') . '>' . $h(bakery_t($labelKey)) . '</a>';
        }
        return $out . '</div>';
    };
    $html .= $toggle('span', (string)$req['span'], ['next' => 'planning_console.span_next', 'last' => 'planning_console.span_last']);
    $html .= $toggle('view', (string)$req['view'], ['matrix' => 'planning_console.view_matrix', 'zones' => 'planning_console.view_zones']);
    $html .= '</nav>';

    // GET filter form: zone, driver, search.
    $action = (defined('BASE_URL') ? (string)BASE_URL : '') . 'planning_console.php';
    $html .= '<form class="pc-filters" method="get" action="' . $h($action) . '">'
        . '<input type="hidden" name="date" value="' . $h($D) . '">';
    if ($req['span'] !== 'next') {
        $html .= '<input type="hidden" name="span" value="' . $h($req['span']) . '">';
    }
    if ($req['view'] !== 'matrix') {
        $html .= '<input type="hidden" name="view" value="' . $h($req['view']) . '">';
    }
    $zoneNames = [];
    foreach ($m['zone_catalog'] ?? [] as $z) {
        $zoneNames[strtolower((string)$z['name'])] = (string)$z['name'];
    }
    foreach ($m['zone_names'] ?? [] as $name) {
        if ($name !== '__none' && !isset($zoneNames[strtolower((string)$name)])) {
            $zoneNames[strtolower((string)$name)] = (string)$name;
        }
    }
    $html .= '<label class="pc-field"><span>' . $h(bakery_t('planning_console.filter_zone')) . '</span><select name="zone">'
        . '<option value="">' . $h(bakery_t('planning_console.filter_zone_all')) . '</option>';
    foreach ($zoneNames as $name) {
        $html .= '<option value="' . $h($name) . '"' . ((string)$req['zone'] === $name ? ' selected' : '') . '>' . $h($name) . '</option>';
    }
    $html .= '<option value="__none"' . ((string)$req['zone'] === '__none' ? ' selected' : '') . '>' . $h(bakery_t('planning_console.no_zone')) . '</option></select></label>';
    $html .= '<label class="pc-field"><span>' . $h(bakery_t('planning_console.filter_driver')) . '</span><select name="driver">'
        . '<option value="0">' . $h(bakery_t('planning_console.filter_driver_all')) . '</option>';
    foreach ($m['drivers'] ?? [] as $drv) {
        if (!empty($drv['archived']) && (int)$drv['id'] !== (int)$req['driver_id']) {
            continue;
        }
        $html .= '<option value="' . (int)$drv['id'] . '"' . ((int)$drv['id'] === (int)$req['driver_id'] ? ' selected' : '') . '>' . $h($drv['name']) . '</option>';
    }
    $html .= '</select></label>';
    $html .= '<label class="pc-field pc-field--search"><span>' . $h(bakery_t('planning_console.search_placeholder')) . '</span>'
        . '<input type="search" name="q" value="' . $h($req['q']) . '" placeholder="' . $h(bakery_t('planning_console.search_placeholder')) . '" autocomplete="off" data-pc-search></label>';
    $html .= '<button type="submit" class="pc-btn pc-btn--primary">' . $h(bakery_t('planning_console.apply')) . '</button></form>';

    $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.integration_note')) . '</p>'
        . '<p class="pc-note">' . $h(bakery_t('planning_console.money_note')) . '</p>';
    return $html . '</header>';
}

/** 14-day strip, D-7..D+6. Not recorded is never 0: a past day with no stops says so. */
function bakery_planning_render_strip(array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $th = $m['th'] ?? bakery_planning_thresholds();
    $today = (string)$m['today'];
    $matrixDates = $m['dates'] ?? [];
    $active = bakery_planning_active_date($m);
    $html = '<section class="pc-strip" aria-label="' . $h(bakery_t('planning_console.date_label')) . '"><ol class="pc-strip__list">';
    foreach ($m['strip'] as $d => $s) {
        $d = (string)$d;
        $isPast = !empty($s['is_past']);
        $gap = $isPast && !empty($s['under_recorded']);
        $classes = ['pc-day'];
        if (!empty($s['is_today'])) {
            $classes[] = 'pc-day--today';
        }
        if ($isPast) {
            $classes[] = 'pc-day--past';
        }
        if ($gap) {
            $classes[] = 'pc-day--hatched';
        }
        if (in_array($d, $matrixDates, true)) {
            $classes[] = 'pc-day--in-matrix';
        }
        if ($d === $active) {
            $classes[] = 'is-active';
        }
        $html .= '<li class="' . $h(implode(' ', $classes)) . '" data-pc-day="' . $h($d) . '">';
        $html .= '<a class="pc-day__link" data-pc-strip="' . $h($d) . '" href="' . $h(bakery_planning_self_link($m, ['date' => $d, 'span' => 'next'])) . '"'
            . (!empty($s['is_today']) ? ' aria-current="date"' : '') . '>';
        // Line 1: the day.
        $html .= '<span class="pc-day__name">' . $h(bakery_planning_day_name((int)$s['dow'], true)) . ' <b>' . (int)substr($d, 8, 2) . '</b></span>';

        $ordersNc = (int)$s['orders_nc'];
        $stops = bakery_planning_n('stops', (int)$s['stops_nc']);
        $pieces = bakery_planning_n('pieces', (int)$s['pcs']);
        // A date the generator has not filled yet is still a forecast, even with a hand-made order.
        $forecastOnly = $d >= $today && ($ordersNc === 0 || !empty($s['not_generated']));
        $notRecordedShown = false;
        // Line 2: volume. A recording gap never prints a bare 0 as the day's quantity.
        if ($forecastOnly) {
            $html .= '<span class="pc-day__line pc-muted">' . $h(bakery_t('planning_console.strip_forecast_pieces', ['pieces' => bakery_planning_n('pieces', (int)$s['standing_pcs_forecast'])])) . '</span>';
        } elseif ($gap && $ordersNc === 0) {
            $html .= '<span class="pc-day__line pc-nr">' . $h(bakery_t('route_health.not_recorded')) . '</span>';
            $notRecordedShown = true;
        } elseif ($gap) {
            $html .= '<span class="pc-day__line pc-muted">' . $h(bakery_t('planning_console.strip_recorded_partial', ['stops' => $stops, 'pieces' => $pieces])) . '</span>';
        } else {
            $html .= '<span class="pc-day__line">' . $h(bakery_t('planning_console.strip_volume', ['stops' => $stops, 'pieces' => $pieces])) . '</span>';
        }
        // Line 3: against a typical day of this weekday.
        $typ = $s['typical'] ?? null;
        if (is_array($typ)) {
            if (!empty($typ['thin']) || $typ['pcs'] === null) {
                $html .= '<span class="pc-day__line pc-muted">' . $h(bakery_t('planning_console.strip_typical_thin')) . '</span>';
            } else {
                $typPcs = bakery_planning_num((int)round((float)$typ['pcs']));
                if ($s['delta_pct'] !== null) {
                    $pct = (int)$s['delta_pct'];
                    $arrow = abs($pct) >= (int)$th['trend_arrow_pct'] ? ($pct > 0 ? "\u{2191}" : "\u{2193}") : '';
                    $line = bakery_t('planning_console.strip_vs_typical', ['pct' => $arrow . ($pct > 0 ? '+' : '') . $pct, 'pieces' => $typPcs]);
                } else {
                    $line = bakery_t('planning_console.strip_typical', ['pieces' => $typPcs]);
                }
                $html .= '<span class="pc-day__line pc-day__typical">' . $h($line) . '</span>';
            }
        }
        // Line 4: money. Ahead: what was ordered. Past: what was confirmed and closed.
        $unpriced = (int)$s['unpriced_lines'];
        $moneyMark = static function (string $amount) use ($unpriced, $h): string {
            if ($unpriced <= 0) {
                return $h($amount);
            }
            $note = bakery_planning_t('planning_console.flag_unpriced', ['count' => $unpriced]);
            return '<span class="pc-floor" title="' . $h($note) . '">' . $h($amount) . '+<span class="pc-vh"> (' . $h($note) . ')</span></span>';
        };
        if (!$isPast) {
            if (!$forecastOnly && $ordersNc > 0 && $s['ordered_value'] !== null) {
                $html .= '<span class="pc-day__line">' . str_replace('%AMOUNT%', $moneyMark(bakery_planning_money_short((float)$s['ordered_value'])),
                    $h(bakery_t('planning_console.strip_ordered', ['amount' => '%AMOUNT%']))) . '</span>';
            }
        } elseif ((int)$s['stops_nc'] > 0 && $s['closed_nc'] !== null) {
            $closed = ['closed' => (int)$s['closed_nc'], 'stops' => (int)$s['stops_nc']];
            $muted = $gap ? ' pc-muted' : '';
            if ($s['confirmed_value'] !== null && (float)$s['confirmed_value'] > 0) {
                $html .= '<span class="pc-day__line' . $muted . '">' . str_replace('%AMOUNT%', $moneyMark(bakery_planning_money_short((float)$s['confirmed_value'])),
                    $h(bakery_t('planning_console.strip_past_money', ['amount' => '%AMOUNT%'] + $closed))) . '</span>';
            } else {
                $html .= '<span class="pc-day__line' . $muted . '">' . $h(bakery_t('planning_console.strip_closed', $closed)) . '</span>';
            }
        } elseif (!$notRecordedShown) {
            $html .= '<span class="pc-day__line pc-nr">' . $h(bakery_t('route_health.not_recorded')) . '</span>';
        }

        // Chips: worst first, at most 2, the rest behind "+N". Past days keep only what
        // happened (off-route open orders, carries, recording gaps); planning chips are for ahead.
        $flags = [];
        if (!$isPast) {
            if (!empty($s['not_generated'])) {
                $flags[] = ['warn', bakery_t('planning_console.flag_not_generated')];
            }
            if ((int)$s['missing'] > 0 && empty($s['not_generated'])) {
                $flags[] = ['warn', bakery_planning_t('planning_console.flag_missing', ['count' => (int)$s['missing']])];
            }
            if ((int)$s['unrouted'] > 0) {
                $flags[] = ['bad', bakery_planning_t('planning_console.flag_unrouted', ['count' => (int)$s['unrouted']])];
            }
            if ((int)$s['routed_empty'] > 0) {
                $flags[] = ['info', bakery_planning_t('planning_console.flag_route_empty', ['count' => (int)$s['routed_empty']])];
            }
            // The chip warns that generation will fill the full standing order.
            if (!empty($s['holiday'])) {
                $flags[] = ['warn', bakery_t('planning_console.flag_holiday')];
            }
        }
        if ((int)$s['orders_carry'] > 0) {
            $flags[] = ['carry', bakery_planning_t('planning_console.flag_carry', ['count' => (int)$s['orders_carry']])];
        }
        if ((int)$s['removed_open'] > 0) {
            $flags[] = ['bad', bakery_planning_t('planning_console.flag_removed_open', ['count' => (int)$s['removed_open']])];
        }
        if ($gap) {
            $flags[] = ['nr', bakery_t('planning_console.flag_under_recorded')];
        }
        if ($flags !== []) {
            $rank = ['bad' => 0, 'nr' => 1, 'warn' => 2, 'carry' => 3, 'info' => 4];
            $keyed = [];
            foreach ($flags as $i => $f) {
                $keyed[] = [$rank[$f[0]] ?? 5, $i, $f];
            }
            usort($keyed, static function ($a, $b) {
                return [$a[0], $a[1]] <=> [$b[0], $b[1]];
            });
            $flags = array_column($keyed, 2);
            $shown = array_slice($flags, 0, 2);
            $rest = array_slice($flags, 2);
            $html .= '<span class="pc-day__flags">';
            foreach ($shown as $f) {
                $html .= '<span class="pc-flag pc-flag--' . $h($f[0]) . '">' . $h($f[1]) . '</span>';
            }
            if ($rest !== []) {
                $restText = implode(', ', array_column($rest, 1));
                $html .= '<span class="pc-flag pc-flag--more" title="' . $h($restText) . '">+' . count($rest)
                    . '<span class="pc-vh">: ' . $h($restText) . '</span></span>';
            }
            $html .= '</span>';
        }
        $html .= '</a>';
        if (!empty($s['is_today']) && !empty($m['carry_today'])) {
            $tpl = bakery_t('planning_console.carry_tonight', ['stops' => '%STOPS%', 'pieces' => '%PIECES%', 'date' => '%DATE%']);
            $html .= '<div class="pc-carry"><button type="button" class="pc-btn pc-btn--sm" data-pc-carry="' . $h($d) . '"'
                . ' data-tpl-some="' . $h($tpl) . '" data-tpl-none="' . $h(bakery_t('planning_console.carry_tonight_none')) . '"'
                . ' data-tpl-unavailable="' . $h(bakery_t('planning_console.carry_tonight_unavailable')) . '"'
                . ' data-tpl-stops-one="' . $h(bakery_t('planning_console.n_stops_one', ['count' => '%N%'])) . '"'
                . ' data-tpl-stops-many="' . $h(bakery_t('planning_console.n_stops_many', ['count' => '%N%'])) . '"'
                . ' data-tpl-pieces-one="' . $h(bakery_t('planning_console.n_pieces_one', ['count' => '%N%'])) . '"'
                . ' data-tpl-pieces-many="' . $h(bakery_t('planning_console.n_pieces_many', ['count' => '%N%'])) . '"'
                . ' title="' . $h(bakery_t('planning_console.carry_tonight_note')) . '">'
                . $h(bakery_t('planning_console.carry_tonight_button')) . '</button>'
                . '<span class="pc-carry__out" data-pc-carry-out aria-live="polite"></span></div>';
        }
        $html .= '</li>';
    }
    return $html . '</ol></section>';
}

/** Client filter chips; counts come from the visible matrix rows. */
function bakery_planning_render_state_chips(array $m): string
{
    $h = 'bakery_planning_h';
    $counts = ['attention' => 0, 'unrouted' => 0, 'missing' => 0, 'changed' => 0, 'carry' => 0, 'route_empty' => 0, 'not_recorded' => 0];
    foreach ($m['rows'] as $row) {
        $attention = false;
        $seen = [];
        foreach ($row['cells'] as $cell) {
            $attention = $attention || !empty($cell['attention']);
            $seen[(string)$cell['state']] = true;
        }
        $counts['attention'] += $attention ? 1 : 0;
        foreach (['unrouted', 'missing', 'changed', 'carry', 'route_empty', 'not_recorded'] as $s) {
            $counts[$s] += isset($seen[$s]) ? 1 : 0;
        }
    }
    $labels = [
        '' => bakery_t('planning_console.filter_state_all'),
        'attention' => bakery_t('planning_console.filter_attention'),
        'unrouted' => bakery_t('planning_console.state_unrouted'),
        'missing' => bakery_t('planning_console.state_missing'),
        'changed' => bakery_t('planning_console.state_changed'),
        'carry' => bakery_planning_t('planning_console.flag_carry', ['count' => $counts['carry']]),
        'route_empty' => bakery_t('planning_console.state_route_empty'),
        'not_recorded' => bakery_t('route_health.not_recorded'),
    ];
    $current = (string)($m['req']['state'] ?? '');
    $html = '<div class="pc-chips" role="group" aria-label="' . $h(bakery_t('planning_console.filter_attention')) . '">';
    foreach ($labels as $state => $label) {
        $n = $state === '' ? count($m['rows']) : $counts[$state];
        if ($state !== '' && $state !== 'attention' && $state !== $current && $n === 0) {
            continue;
        }
        $on = $current === $state;
        $html .= '<button type="button" class="pc-chipbtn' . ($state !== '' ? ' pc-chipbtn--' . $h($state) : '') . ($on ? ' is-on' : '') . '"'
            . ' data-pc-filter="' . $h($state) . '" aria-pressed="' . ($on ? 'true' : 'false') . '">' . $h($label)
            . ($state !== 'carry' ? ' <span class="pc-chipbtn__n">' . (int)$n . '</span>' : '') . '</button>';
    }
    return $html . '</div>';
}

/** Row header: name, standing load, sparkline, typical and trend, kept, last and next, icons. */
function bakery_planning_render_rowhead(array $row, array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $th = $m['th'] ?? bakery_planning_thresholds();
    $c = $row['customer'];
    $cid = (int)$c['id'];
    $s = $row['summary'] ?? [];
    $D = (string)$m['req']['date'];
    $html = '<div class="pc-rh__top"><a class="pc-rh__name" href="' . $h(bakery_planning_link('hub', ['customer_id' => $cid, 'date' => $D])) . '">' . $h($c['name']) . '</a>';
    if ((int)$row['pcs_week'] > 0) {
        $html .= '<span class="pc-rh__load">' . $h(bakery_t('planning_console.per_week', ['pieces' => bakery_planning_num((int)$row['pcs_week'])])) . '</span>';
    }
    $icons = [
        'icon_lapsed' => 'planning_console.icon_lapsed',
        'icon_sell' => 'planning_console.icon_sell',
        'icon_late' => 'planning_console.icon_late',
        'icon_location' => 'planning_console.icon_location',
        'state_inactive' => 'planning_console.state_inactive',
    ];
    foreach ($row['icons'] ?? [] as $icon) {
        if (!isset($icons[$icon])) {
            continue;
        }
        $text = bakery_t($icons[$icon]);
        $html .= '<span class="pc-icon pc-icon--' . $h(str_replace('_', '-', $icon)) . '" title="' . $h($text) . '" role="img" aria-label="' . $h($text) . '"></span>';
    }
    $html .= '</div>';

    $html .= '<div class="pc-rh__mid">' . bakery_planning_sparkline_svg($s['buckets'] ?? []);
    $partial = !empty($s['partial']) ? ' ' . bakery_t('planning_console.partial') : '';
    $html .= '<span class="pc-rh__facts pc-rh__more pc-rh__wide">';
    if (($s['typical_week'] ?? null) !== null) {
        $html .= '<span>' . $h(bakery_t('planning_console.typical_week', ['pieces' => bakery_planning_num((int)round((float)$s['typical_week']))])) . '</span>';
        $trend = $s['trend_pct'] ?? null;
        if ($trend !== null && abs((int)$trend) >= (int)$th['trend_arrow_pct']) {
            $html .= '<span class="pc-trend">' . $h(bakery_t((int)$trend > 0 ? 'planning_console.trend_up' : 'planning_console.trend_down', ['pct' => abs((int)$trend)])) . '</span>';
        }
    } else {
        $html .= '<span class="pc-muted">' . $h(bakery_t('planning_console.history_thin')) . '</span>';
    }
    if (($s['kept_pct'] ?? null) !== null) {
        $html .= '<span>' . $h(bakery_t('planning_console.kept', ['pct' => (int)$s['kept_pct'], 'count' => (int)$s['kept_n']]) . $partial) . '</span>';
        if (($s['returns_pct'] ?? null) !== null) {
            $html .= '<span>' . $h(bakery_t('planning_console.returns', ['pct' => (int)$s['returns_pct']]) . $partial) . '</span>';
        }
    }
    $html .= '</span></div>';

    $html .= '<div class="pc-rh__bottom">';
    $last = $s['last'] ?? null;
    $html .= '<span class="pc-rh__last pc-rh__more">';
    if ($last === null) {
        $html .= '<span class="pc-muted">' . $h(bakery_t('planning_console.last_none')) . '</span>';
    } else {
        if (($last['photo_id'] ?? null) !== null) {
            $pid = (int)$last['photo_id'];
            $html .= '<a class="pc-thumb" href="' . $h(bakery_planning_link('photo', ['id' => $pid])) . '"><img src="'
                . $h(bakery_planning_link('photo', ['id' => $pid, 'size' => 'thumb'])) . '" width="40" height="40" loading="lazy" alt="'
                . $h(bakery_t('planning_console.link_photo')) . '"></a>';
        }
        $html .= '<span>' . $h(bakery_t('planning_console.last_delivery', ['date' => bakery_planning_date_short((string)$last['date'])])) . '</span>';
        $outKeys = ['closed' => 'planning_console.last_closed', 'not_closed' => 'planning_console.last_not_closed', 'no_driver' => 'planning_console.last_no_driver'];
        $outcome = (string)($last['outcome'] ?? 'no_driver');
        $outcome = isset($outKeys[$outcome]) ? $outcome : 'no_driver';
        $html .= '<span class="pc-tag pc-tag--' . $h($outcome) . '">' . $h(bakery_t($outKeys[$outcome])) . '</span>';
    }
    $html .= '</span>';
    $next = $s['next'] ?? null;
    $html .= '<span class="pc-rh__next">';
    if ($next === null) {
        $html .= '<span class="pc-muted">' . $h(bakery_t('planning_console.next_none')) . '</span>';
    } else {
        $nd = $next['driver_id'] !== null ? (int)$next['driver_id'] : null;
        $html .= '<span>' . $h(bakery_t('planning_console.next_expected', ['date' => bakery_planning_date_label((string)$next['date'])])) . '</span>'
            . '<span>' . $h(bakery_planning_n('pieces', (int)$next['pcs'])) . '</span>'
            . bakery_planning_driver_chip($nd, bakery_planning_driver_name($m, $nd))
            . '<span class="pc-tag pc-tag--' . $h(preg_replace('/[^a-z_]/', '', (string)$next['basis'])) . '">' . $h(bakery_planning_state_text(['state' => (string)$next['basis']])) . '</span>';
    }
    $html .= '</span></div>';
    return $html;
}

/** Customer x day matrix grouped by zone, with a driver-load footer. */
function bakery_planning_render_matrix(array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $dates = $m['dates'];
    $D = (string)$m['req']['date'];
    $today = (string)$m['today'];
    $active = bakery_planning_active_date($m);
    $colClass = static function (string $d) use ($active, $today): string {
        return 'pc-col' . ($d === $active ? ' is-active' : '') . ($d === $today ? ' is-today' : '') . ($d < $today ? ' is-past' : '');
    };
    $html = bakery_planning_render_state_chips($m);
    if ($m['rows'] === []) {
        return $html . '<p class="pc-empty">' . $h(bakery_t('planning_console.no_rows')) . '</p>';
    }
    $html .= '<p class="pc-empty" data-pc-empty hidden>' . $h(bakery_t('planning_console.no_rows')) . '</p>';
    $html .= '<div class="pc-matrix-wrap" data-pc-matrix><table class="pc-matrix">';
    $html .= '<thead><tr><th scope="col" class="pc-corner">' . $h(bakery_t('planning_console.col_customer')) . '</th>';
    foreach ($dates as $d) {
        $html .= '<th scope="col" class="' . $colClass($d) . '" data-pc-col="' . $h($d) . '"><span class="pc-col__dow">'
            . $h(bakery_planning_day_name(bakery_planning_dow($d), true)) . '</span> <span class="pc-col__date">' . $h(bakery_planning_date_compact($d)) . '</span></th>';
    }
    $html .= '</tr></thead>';

    foreach ($m['zones'] as $zone) {
        $zname = (string)$zone['name'];
        $color = bakery_planning_safe_color((string)$zone['color']);
        $ids = $zone['customer_ids'];
        usort($ids, static function ($a, $b) use ($m) {
            return strnatcasecmp((string)$m['rows'][$a]['customer']['name'], (string)$m['rows'][$b]['customer']['name']);
        });
        $html .= '<tbody class="pc-zone" data-pc-zone="' . $h($zname) . '"' . ($color !== '' ? ' style="--pc-zone-color: ' . $h($color) . '"' : '') . '>';
        $html .= '<tr class="pc-zone__head"><th scope="rowgroup" class="pc-zone__label"><span class="pc-zone__bar" aria-hidden="true"></span>'
            . '<span class="pc-zone__name">' . $h(bakery_planning_zone_display($zname)) . '</span> '
            . '<span class="pc-muted">' . $h(bakery_planning_t('planning_console.zone_customers', ['count' => count($ids)])) . '</span></th>';
        foreach ($dates as $d) {
            $drv = [];
            foreach ($ids as $cid) {
                $cell = $m['rows'][$cid]['cells'][$d] ?? null;
                if ($cell !== null && $cell['driver_id'] !== null && !in_array($cell['state'], ['skipped', 'inactive', 'carry', 'none'], true)) {
                    $drv[(int)$cell['driver_id']] = true;
                }
            }
            $html .= '<td class="' . $colClass($d) . '" data-pc-col="' . $h($d) . '">'
                . (count($drv) >= 2 ? '<span class="pc-flag pc-flag--warn">' . $h(bakery_t('planning_console.zone_split', ['count' => count($drv)])) . '</span>' : '')
                . '</td>';
        }
        $html .= '</tr>';
        foreach ($ids as $cid) {
            $row = $m['rows'][$cid];
            $attention = false;
            foreach ($row['cells'] as $cell) {
                $attention = $attention || !empty($cell['attention']);
            }
            $name = (string)$row['customer']['name'];
            $lname = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
            $html .= '<tr class="pc-row' . ((int)$row['customer']['is_active'] !== 1 ? ' pc-row--inactive' : '') . '" data-pc-row data-customer="' . (int)$cid . '"'
                . ' data-name="' . $h($lname) . '" data-attention="' . ($attention ? '1' : '0') . '">';
            $html .= '<th scope="row" class="pc-rowhead">' . bakery_planning_render_rowhead($row, $m, $ctx) . '</th>';
            foreach ($dates as $d) {
                $html .= '<td class="' . $colClass($d) . '" data-pc-col="' . $h($d) . '">'
                    . (isset($row['cells'][$d]) ? bakery_planning_render_cell($row['cells'][$d], ['customer_name' => $name]) : '') . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody>';
    }

    // Footer: driver load per date. Column D adds the finish estimate when the route load report ran.
    $html .= '<tfoot><tr class="pc-foot"><th scope="row" class="pc-foot__label">' . $h(bakery_t('planning_console.drawer_route')) . '</th>';
    $maxStops = (int)($m['max_stops'] ?? 15);
    foreach ($dates as $d) {
        $html .= '<td class="' . $colClass($d) . '" data-pc-col="' . $h($d) . '"><ul class="pc-load">';
        $byDriver = $m['footers'][$d] ?? [];
        uasort($byDriver, static function ($a, $b) {
            return (int)$b['stops'] <=> (int)$a['stops'];
        });
        foreach ($byDriver as $did => $f) {
            $did = (int)$did;
            $over = !empty($f['over_max']);
            $html .= '<li class="pc-load__item' . ($over ? ' pc-load__item--over' : '') . '">'
                . bakery_planning_driver_chip($did, bakery_planning_driver_name($m, $did))
                . '<span>' . $h(bakery_t('planning_console.driver_load', ['stops' => bakery_planning_n('stops', (int)$f['stops']), 'pieces' => bakery_planning_n('pieces', (int)$f['pcs'])])) . '</span>';
            if ($over) {
                $html .= '<span class="pc-flag pc-flag--bad">' . $h(bakery_t('planning_console.over_max_stops', ['max' => $maxStops])) . '</span>';
            }
            if ($d === $D && ($f['finish'] ?? null) !== null) {
                $html .= '<span class="pc-muted' . (!empty($f['over_time']) ? ' pc-late' : '') . '">'
                    . $h(bakery_t(!empty($f['over_time']) ? 'planning_console.finish_late' : 'planning_console.finish', ['time' => (string)$f['finish']])) . '</span>';
            }
            $html .= '</li>';
        }
        $html .= '</ul></td>';
    }
    $html .= '</tr></tfoot></table></div>';
    return $html;
}

/** Zone x weekday summary of the standing plan and actual stops. */
function bakery_planning_render_zones(array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $summary = $m['zone_summary'] ?? [];
    $D = (string)$m['req']['date'];
    $html = '<h2 class="pc-h2">' . $h(bakery_t('planning_console.zones_title')) . '</h2>';
    if ($summary === []) {
        return $html . '<p class="pc-empty">' . $h(bakery_t('planning_console.no_rows')) . '</p>';
    }
    $order = [];
    foreach ($m['zone_catalog'] ?? [] as $z) {
        foreach (array_keys($summary) as $label) {
            $label = (string)$label;
            if ($label !== '__none' && strtolower($label) === strtolower((string)$z['name']) && !in_array($label, $order, true)) {
                $order[] = $label;
            }
        }
    }
    $rest = array_values(array_diff(array_map('strval', array_keys($summary)), $order, ['__none']));
    sort($rest, SORT_NATURAL | SORT_FLAG_CASE);
    $order = array_merge($order, $rest, isset($summary['__none']) ? ['__none'] : []);
    $zoneFilter = (string)($m['req']['zone'] ?? '');

    $html .= '<div class="pc-matrix-wrap"><table class="pc-zones"><thead><tr><th scope="col" class="pc-corner">'
        . $h(bakery_t('planning_console.view_zones')) . '</th>';
    for ($dow = 1; $dow <= 7; $dow++) {
        $html .= '<th scope="col">' . $h(bakery_planning_day_name($dow, true)) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($order as $zone) {
        if ($zoneFilter !== '' && $zone !== $zoneFilter) {
            continue;
        }
        $color = bakery_planning_safe_color(bakery_zone_color($m['zone_catalog'] ?? [], $zone, ''));
        $html .= '<tr class="pc-zrow"' . ($color !== '' ? ' style="--pc-zone-color: ' . $h($color) . '"' : '') . '><th scope="row" class="pc-zone__label"><span class="pc-zone__bar" aria-hidden="true"></span>'
            . $h(bakery_planning_zone_display($zone)) . '</th>';
        for ($dow = 1; $dow <= 7; $dow++) {
            $cell = $summary[$zone][$dow] ?? null;
            if ($cell === null) {
                $html .= '<td class="pc-zcell pc-zcell--blank" data-dow="' . $dow . '"></td>';
                continue;
            }
            $nDrivers = count($cell['drivers']);
            $cls = 'pc-zcell' . ($nDrivers >= 3 ? ' pc-zcell--split3' : ($nDrivers === 2 ? ' pc-zcell--split2' : ''));
            $href = bakery_planning_self_link($m, ['view' => 'matrix', 'zone' => $zone, 'date' => bakery_planning_next_dow_date($D, $dow)]);
            $html .= '<td class="' . $cls . '" data-dow="' . $dow . '"><a class="pc-zcell__link" href="' . $h($href) . '">'
                . '<span class="pc-zcell__day">' . $h(bakery_planning_day_name($dow, true)) . '</span>';
            $byDriver = $cell['drivers'];
            arsort($byDriver);
            foreach ($byDriver as $did => $n) {
                $html .= bakery_planning_driver_chip((int)$did, bakery_planning_driver_name($m, (int)$did) . ' ' . "\u{00D7}" . (int)$n);
            }
            $html .= '<span class="pc-zcell__line">' . $h(bakery_t('planning_console.driver_load', ['stops' => bakery_planning_n('stops', (int)$cell['standing_stops']), 'pieces' => bakery_planning_n('pieces', (int)$cell['standing_pcs'])])) . '</span>';
            $actual = $cell['actual_per_week'];
            $html .= '<span class="pc-zcell__line pc-muted">' . $h($actual === null
                ? bakery_t('route_health.not_recorded')
                : bakery_t('planning_console.zones_actual', ['count' => rtrim(rtrim(number_format((float)$actual, 1), '0'), '.')])) . '</span>';
            if ((int)$cell['gap_no_route'] > 0) {
                $html .= '<span class="pc-flag pc-flag--bad">' . $h(bakery_planning_t('planning_console.zones_gap', ['count' => (int)$cell['gap_no_route']])) . '</span>';
            }
            $html .= '</a></td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}

/** Short heading for each rule group in the rail. Every key is listed so the i18n checks see it. */
function bakery_planning_rule_label(string $rule): string
{
    static $keys = [
        'R1' => 'planning_console.rule_r1',
        'R2' => 'planning_console.rule_r2',
        'R3a' => 'planning_console.rule_r3a',
        'R3b' => 'planning_console.rule_r3b',
        'R4' => 'planning_console.rule_r4',
        'T15' => 'planning_console.rule_t15',
        'R5' => 'planning_console.rule_r5',
        'T10' => 'planning_console.rule_t10',
        'R6' => 'planning_console.rule_r6',
        'R9' => 'planning_console.rule_r9',
        'I9' => 'planning_console.rule_i9',
        'R7' => 'planning_console.rule_r7',
        'R8' => 'planning_console.rule_r8',
        'T21' => 'planning_console.rule_t21',
        'R10' => 'planning_console.rule_r10',
        'NG' => 'planning_console.rule_ng',
        'R11' => 'planning_console.rule_r11',
        'R12' => 'planning_console.rule_r12',
    ];
    return isset($keys[$rule]) ? bakery_t($keys[$rule]) : $rule;
}

/**
 * Severity groups, then one group per rule inside them: the 3 items with the most at stake
 * show, the rest fold behind "Show N more". Rule groups with the most at stake come first.
 *
 * @return array<string,list<array{rule:string,items:list<array>,stake:int}>>
 */
function bakery_planning_rail_groups(array $insights): array
{
    $groups = ['high' => [], 'medium' => [], 'info' => []];
    foreach ($insights as $item) {
        $sev = (string)($item['severity'] ?? 'info');
        $sev = isset($groups[$sev]) ? $sev : 'info';
        $rule = (string)($item['rule'] ?? '');
        $groups[$sev][$rule][] = $item;
    }
    $stakeOf = static function (array $item): int {
        return (int)($item['n'] ?? 0);
    };
    $out = [];
    foreach ($groups as $sev => $byRule) {
        $list = [];
        foreach ($byRule as $rule => $items) {
            usort($items, static function ($a, $b) use ($stakeOf) {
                $c = $stakeOf($b) <=> $stakeOf($a);
                if ($c !== 0) {
                    return $c;
                }
                $c = strcmp((string)($a['date'] ?? '9999'), (string)($b['date'] ?? '9999'));
                if ($c !== 0) {
                    return $c;
                }
                return strnatcasecmp((string)($a['params']['customer'] ?? ''), (string)($b['params']['customer'] ?? ''));
            });
            $list[] = ['rule' => (string)$rule, 'items' => $items, 'stake' => array_sum(array_map($stakeOf, $items))];
        }
        usort($list, static function ($a, $b) {
            return [$b['stake'], count($b['items']), $a['rule']] <=> [$a['stake'], count($a['items']), $b['rule']];
        });
        $out[$sev] = $list;
    }
    return $out;
}

/** The "Needs attention" rail and the static owner cards. */
function bakery_planning_render_rail(array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $top = 3;
    $html = '<aside class="pc-rail" aria-labelledby="pc-rail-title"><h2 class="pc-h2" id="pc-rail-title">' . $h(bakery_t('planning_console.insights_title')) . '</h2>';
    $groups = bakery_planning_rail_groups($m['insights'] ?? []);
    if ($groups['high'] === [] && $groups['medium'] === [] && $groups['info'] === []) {
        $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.insights_none')) . '</p>';
    }
    $ctx['self_params'] = bakery_planning_self_params($m);
    $sevKeys = ['high' => 'planning_console.severity_high', 'medium' => 'planning_console.severity_medium', 'info' => 'planning_console.severity_info'];
    foreach ($groups as $sev => $rules) {
        if ($rules === []) {
            continue;
        }
        $total = 0;
        foreach ($rules as $g) {
            $total += count($g['items']);
        }
        $html .= '<details class="pc-rail__group pc-rail__group--' . $sev . '" data-pc-rail-group' . ($sev === 'high' ? ' open' : '') . '>'
            . '<summary>' . $h(bakery_t($sevKeys[$sev])) . ' <span class="pc-chipbtn__n">' . $total . '</span></summary>';
        foreach ($rules as $g) {
            $items = $g['items'];
            $html .= '<section class="pc-rule" data-pc-rule="' . $h($g['rule']) . '"><h3 class="pc-rule__head">'
                . $h(bakery_planning_rule_label($g['rule'])) . ' <span class="pc-chipbtn__n">' . count($items) . '</span></h3>'
                . '<ul class="pc-ins-list">';
            foreach (array_slice($items, 0, $top) as $item) {
                $html .= bakery_planning_render_insight($item, $ctx);
            }
            $html .= '</ul>';
            $rest = array_slice($items, $top);
            if ($rest !== []) {
                $html .= '<details class="pc-rail__more"><summary>' . $h(bakery_planning_t('planning_console.show_more', ['count' => count($rest)])) . '</summary><ul class="pc-ins-list">';
                foreach ($rest as $item) {
                    $html .= bakery_planning_render_insight($item, $ctx);
                }
                $html .= '</ul></details>';
            }
            $html .= '</section>';
        }
        $html .= '</details>';
    }
    $html .= '<details class="pc-rail__group pc-rail__group--owner" data-pc-rail-group><summary>' . $h(bakery_t('planning_console.owner_title')) . '</summary><ul class="pc-owner">';
    foreach ($m['owner_cards'] ?? [] as $key) {
        $html .= '<li>' . $h(bakery_t((string)$key)) . '</li>';
    }
    return $html . '</ul></details></aside>';
}

/**
 * The whole page body: <main> with header, strip, matrix or zones, rail,
 * drawer slot and toast. $drawer is the server-rendered deep-link drawer.
 */
function bakery_planning_render_page(array $m, ?array $drawer = null, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $req = $m['req'];
    $html = '<main class="pc" data-pc-root data-date="' . $h($req['date']) . '" data-today="' . $h($m['today']) . '" data-view="' . $h($req['view']) . '">';
    $html .= bakery_planning_render_header($m, $ctx);
    $html .= bakery_planning_render_strip($m, $ctx);
    $html .= '<div class="pc-body"><div class="pc-main">';
    $html .= $req['view'] === 'zones' ? bakery_planning_render_zones($m, $ctx) : bakery_planning_render_matrix($m, $ctx);
    $html .= '</div>' . bakery_planning_render_rail($m, $ctx) . '</div>';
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
    return ['status' => 200, 'body' => ['ok' => true] + bakery_planning_carry_exposure($db, $today, $today)];
}

