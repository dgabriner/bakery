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

require_once __DIR__ . '/ui.php';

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
require_once __DIR__ . '/production_cadence.php';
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
        // v2 lenses.
        'plan_weeks' => 4,
        'extras_dates' => 4,
        'own_max_dates' => 56,
        'reliability_firm' => 0.03,
        'reliability_usual' => 0.08,
        'results_weeks' => 12,
        'hatch_week_days' => 2,
        'new_customer_days' => 28,
        'kitchen_bake_days' => 7,
        // Delivery days the "next days" column sums, for products made ahead (cookies, puercos).
        'kitchen_ahead_days' => 3,
        // Delivery days a kitchen list quantity is followed forward to say how far it goes.
        'kitchen_lasts_days' => 7,
    ];
}

// bakery_planning_lenses() (the five lenses, in lens-bar order) lives in
// operational_exceptions.php, so a return link can check a lens without this file.

/**
 * The lens and date the page is showing. The page sets it once, so every
 * return link it builds brings the user back to the same lens and date.
 *
 * @return array{lens:string, date:string}
 */
function bakery_planning_link_context(?array $set = null): array
{
    static $ctx = ['lens' => '', 'date' => ''];
    if ($set !== null) {
        $lens = is_string($set['lens'] ?? null) ? $set['lens'] : '';
        $ctx = [
            'lens' => in_array($lens, bakery_planning_lenses(), true) ? $lens : '',
            'date' => bakery_planning_valid_ymd($set['date'] ?? null) ?? '',
        ];
    }
    return $ctx;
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
    $lens = $str($get['lens'] ?? '');
    $lens = in_array($lens, bakery_planning_lenses(), true) ? $lens : 'today';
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
        'lens' => $lens,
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

/** Monday of the ISO week that holds $ymd. */
function bakery_planning_week_start(string $ymd): string
{
    return bakery_planning_add_days($ymd, 1 - bakery_planning_dow($ymd));
}

/**
 * Date windows for one request. The lens only widens reads that stay one query each:
 * plan reads orders and the series to the end of its 4-week grid, kitchen reads lines to
 * the last delivery date its bake runs cover, results starts on a Monday 12 weeks back.
 */
function bakery_planning_window(string $D, string $span, string $today, string $lens = 'week'): array
{
    $th = bakery_planning_thresholds();
    $matrixFrom = $span === 'last' ? bakery_planning_add_days($D, -7) : $D;
    $matrixTo = $span === 'last' ? bakery_planning_add_days($D, -1) : bakery_planning_add_days($D, 6);
    if ($lens !== 'week') {
        // Only the week lens has a "last 7 days" span.
        $matrixFrom = $D;
        $matrixTo = bakery_planning_add_days($D, 6);
    }
    $photoTo = $D;
    // A past "next" span still needs the photos of its own dates.
    $spanPastEnd = min(bakery_planning_add_days($D, 6), $today);
    if ($spanPastEnd > $photoTo) {
        $photoTo = $spanPastEnd;
    }
    // Look-back rules end at yesterday for a future D, so history loads from min(D, today).
    $anchor = min($D, $today);
    $modelFrom = bakery_planning_add_days($anchor, -84);
    $modelTo = bakery_planning_add_days($D, 6);
    $seriesTo = bakery_planning_add_days($D, (int)$th['holiday_lookahead_days']);
    $linesFrom = $matrixFrom;
    $linesTo = $matrixTo;
    $planFrom = null;
    $planTo = null;
    if ($lens === 'plan') {
        $planFrom = bakery_planning_week_start($D);
        $planTo = bakery_planning_add_days($planFrom, 7 * (int)$th['plan_weeks'] - 1);
        // "Coming up" runs D..D+27, and a bake on its last day can cover three more days.
        $planReach = max($planTo, bakery_planning_add_days($D, 7 * (int)$th['plan_weeks'] - 1 + 3));
        $modelTo = max($modelTo, $planReach);
        $seriesTo = max($seriesTo, $planReach);
    } elseif ($lens === 'kitchen') {
        // The bake on D+6 can be a Friday run that covers Monday: three days past it.
        $linesTo = bakery_planning_add_days($D, (int)$th['kitchen_bake_days'] - 1 + 3);
        $modelTo = max($modelTo, $linesTo);
        $seriesTo = max($seriesTo, $linesTo);
    } elseif ($lens === 'results') {
        $modelFrom = min($modelFrom, bakery_planning_add_days(bakery_planning_week_start($D), -7 * (int)$th['results_weeks']));
    }
    return [
        'matrix_dates' => bakery_planning_date_range($matrixFrom, $matrixTo),
        'strip_from' => bakery_planning_add_days($D, -7),
        'strip_to' => bakery_planning_add_days($D, 6),
        'strip_dates' => bakery_planning_date_range(bakery_planning_add_days($D, -7), bakery_planning_add_days($D, 6)),
        'model_from' => $modelFrom,
        'model_to' => $modelTo,
        'series_to' => $seriesTo,
        'lines_from' => $linesFrom,
        'lines_to' => $linesTo,
        'plan_from' => $planFrom,
        'plan_to' => $planTo,
        'photo_from' => bakery_planning_add_days($anchor, -56),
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

/** Schema facts only the lens loaders need, probed on first use so the week board pays nothing. */
function bakery_planning_schema_lens(PDO $db): array
{
    static $cache = [];
    $key = spl_object_id($db);
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $col = static function (string $table, string $column) use ($db): bool {
        return table_exists($db, $table) && column_exists($db, $table, $column);
    };
    $cache[$key] = [
        'has_dough' => $col('products', 'dough_type_id') && table_exists($db, 'dough_types'),
        'has_product_lines' => $col('dough_types', 'product_line_id') && table_exists($db, 'product_lines'),
        'has_plan_commits' => $col('production_plan_commits', 'delivery_date'),
        'has_inventory_days' => $col('product_inventory_days', 'produced_quantity'),
    ];
    return $cache[$key];
}

/**
 * Schema facts only the kitchen lens needs: the kitchen list and batch yields. Probed on the
 * kitchen lens only, since each probe is a query on a fresh request.
 */
function bakery_planning_schema_kitchen(PDO $db): array
{
    static $cache = [];
    $key = spl_object_id($db);
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $col = static function (string $table, string $column) use ($db): bool {
        return table_exists($db, $table) && column_exists($db, $table, $column);
    };
    $cache[$key] = [
        // The kitchen list: Production Center targets per delivery date and product, in pieces.
        'has_plan_items' => $col('production_plan_items', 'planned_quantity') && column_exists($db, 'production_plan_items', 'product_id'),
        'has_plan_items_at' => $col('production_plan_items', 'updated_at'),
        // Batch yields (gallons, trays, barras), read only: never bakery_pack_ensure_defaults, which writes.
        'has_pack_yields' => $col('product_pack_yields', 'input_unit') && column_exists($db, 'product_pack_yields', 'pieces_per_input')
            && column_exists($db, 'product_pack_yields', 'trays_per_gallon') && column_exists($db, 'product_pack_yields', 'pieces_per_tray'),
    ];
    return $cache[$key];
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
        'self' => ['path' => 'planning_console.php', 'keys' => ['lens', 'date', 'span', 'view', 'zone', 'driver', 'state', 'q', 'customer_id', 'on'], 'return' => false, 'label' => 'page.planning_console'],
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
        'production' => ['path' => 'production.php', 'keys' => ['date'], 'return' => true, 'label' => 'nav.item.production'],
        'pack_list' => ['path' => 'pack_list.php', 'keys' => ['date'], 'return' => true, 'label' => 'nav.item.pack_list'],
        'production_center' => ['path' => 'production_center.php', 'keys' => ['date'], 'return' => true, 'label' => 'nav.item.production_center'],
        'baker_mix' => ['path' => 'baker_mix.php', 'keys' => ['date'], 'return' => false, 'label' => 'nav.item.baker_mix'],
        'manager' => ['path' => 'manager.php', 'keys' => ['view', 'date'], 'return' => false, 'label' => 'nav.item.manager'],
        'daily_brief' => ['path' => 'daily_brief.php', 'keys' => [], 'return' => false, 'label' => 'nav.item.daily_brief'],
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
        // Back from the target page reopens the console on this lens and date.
        $ctx = bakery_planning_link_context();
        $href = bakery_ops_link_append_return($href, bakery_ops_return_value('planning', $ctx['lens'], $ctx['date']));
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
    $sql .= ' ORDER BY so.customer_id, dow, so.product_id';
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

/**
 * The assignment rows Manager counts for one date: every row on that date, skipped
 * stops and carry-forward targets included. This read is Manager's list, unchanged.
 *
 * @return array<int,list<array<string,mixed>>>
 */
function bakery_planning_load_manager_stops(PDO $db, string $date): array
{
    if (!function_exists('bakery_manager_phone_driver_stops')) {
        require_once __DIR__ . '/manager_phone.php';
    }
    return bakery_manager_phone_driver_stops($db, $date);
}

/**
 * One driver's route from Manager's rows, counted the way Manager counts it: every row is a
 * stop, skipped and carried ones included. Pieces and closed come from those same rows, so
 * the three numbers on a driver card describe one set of stops. Pieces are the order's
 * non-credit pieces from L6 ($pcsByOrder); closed is delivered or confirmed, never a skipped row.
 *
 * @param array<int,list<array<string,mixed>>> $stopsByDriver
 * @param array<int,int> $pcsByOrder
 * @return array<int,array{stops:int,pcs:int,closed:int}>
 */
function bakery_planning_manager_route_load(array $stopsByDriver, array $pcsByOrder): array
{
    $out = [];
    foreach ($stopsByDriver as $driverId => $stops) {
        $load = ['stops' => 0, 'pcs' => 0, 'closed' => 0];
        foreach ($stops as $stop) {
            if (!is_array($stop)) {
                continue;
            }
            $load['stops']++;
            $load['pcs'] += (int)($pcsByOrder[(int)($stop['daily_order_id'] ?? 0)] ?? 0);
            // A skipped row was not delivered on this route, even when another driver confirmed the order.
            if ((string)($stop['delivery_status'] ?? '') !== 'cancelled' && bakery_planning_order_closed($stop)) {
                $load['closed']++;
            }
        }
        if ($load['stops'] > 0) {
            $out[(int)$driverId] = $load;
        }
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

/**
 * L11: product names with their dough type and product line (names only, never a price).
 * Line sort order puts Pan Dulce, Sour Flour and the rest in the bakery's own order.
 *
 * With $withYields (the kitchen lens) the batch yield rides on the same read (a LEFT JOIN on
 * product_pack_yields), so a piece count can be said in the kitchen's own unit without
 * another query. Other lenses and the drawer leave yield null.
 *
 * @return array<int,array{id:int,name:string,dough_id:?int,dough:string,line_id:?int,line:string,line_sort:int,family:string,
 *   yield:?array{unit:string,per_input:?float,trays_per_gallon:?float,per_tray:?int}}>
 */
function bakery_planning_load_product_meta(PDO $db, bool $withYields = false): array
{
    $s = bakery_planning_schema_lens($db);
    $withY = $withYields && bakery_planning_schema_kitchen($db)['has_pack_yields'];
    $withLines = $s['has_dough'] && $s['has_product_lines'];
    $doughSel = $s['has_dough'] ? 'p.dough_type_id AS dough_id, dt.name AS dough' : 'NULL AS dough_id, NULL AS dough';
    $doughJoin = $s['has_dough'] ? ' LEFT JOIN dough_types dt ON dt.id = p.dough_type_id' : '';
    $lineSel = $withLines ? 'pl.id AS line_id, pl.name AS line, pl.sort_order AS line_sort' : 'NULL AS line_id, NULL AS line, NULL AS line_sort';
    $lineJoin = $withLines ? ' LEFT JOIN product_lines pl ON pl.id = dt.product_line_id' : '';
    $yieldSel = $withY
        ? ', y.input_unit AS y_unit, y.pieces_per_input AS y_per_input, y.trays_per_gallon AS y_tpg, y.pieces_per_tray AS y_per_tray'
        : '';
    $yieldJoin = $withY ? ' LEFT JOIN product_pack_yields y ON y.product_id = p.id' : '';
    $rows = $db->query("SELECT p.id, p.name, {$doughSel}, {$lineSel}{$yieldSel} FROM products p{$doughJoin}{$lineJoin}{$yieldJoin} ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) {
        $line = trim((string)($row['line'] ?? ''));
        $yield = null;
        if (isset($row['y_unit']) && trim((string)$row['y_unit']) !== '') {
            $yield = [
                'unit' => strtolower(trim((string)$row['y_unit'])),
                'per_input' => $row['y_per_input'] !== null ? (float)$row['y_per_input'] : null,
                'trays_per_gallon' => $row['y_tpg'] !== null ? (float)$row['y_tpg'] : null,
                'per_tray' => $row['y_per_tray'] !== null ? (int)$row['y_per_tray'] : null,
            ];
        }
        $out[(int)$row['id']] = [
            'id' => (int)$row['id'],
            'name' => trim((string)$row['name']),
            'dough_id' => $row['dough_id'] !== null ? (int)$row['dough_id'] : null,
            'dough' => trim((string)($row['dough'] ?? '')),
            'line_id' => $row['line_id'] !== null ? (int)$row['line_id'] : null,
            'line' => $line,
            'line_sort' => $row['line_sort'] !== null ? (int)$row['line_sort'] : 999,
            'family' => bakery_production_cadence_family($line),
            'yield' => $yield,
        ];
    }
    return $out;
}

/**
 * L12: the last stored unit price per customer and product, from lines dated before $before.
 * Forecast money ("≈$") multiplies standing pieces by this. Never the catalog price.
 *
 * @return array<int,array<int,float>> [customer_id][product_id] => unit price
 */
function bakery_planning_load_last_prices(PDO $db, string $from, string $before): array
{
    $s = bakery_planning_schema($db);
    $f = $s['frag'];
    $origin = bakery_planning_origin($db);
    $stmt = $db->prepare(
        "SELECT o.customer_id, i.product_id,
                SUBSTRING_INDEX(GROUP_CONCAT(i.unit_price ORDER BY o.order_date DESC, i.id DESC), ',', 1) AS last_price
         FROM daily_order_items i
         JOIN daily_orders o ON o.id = i.daily_order_id
         JOIN customers c ON c.id = o.customer_id {$origin}
         WHERE o.order_date BETWEEN ? AND ? AND {$f['not_credit']} AND {$f['no_charge']} = 0
           AND i.quantity > 0 AND COALESCE(i.unit_price, 0) > 0
         GROUP BY o.customer_id, i.product_id"
    );
    $stmt->execute([$from, bakery_planning_add_days($before, -1)]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['customer_id']][(int)$row['product_id']] = round((float)$row['last_price'], 4);
    }
    return $out;
}

/**
 * L13: pieces per delivery date and product line for the results lens. Carry targets and
 * store credit are left out. One grouped read, never one per day.
 *
 * @return array<string,array<string,int>> [Y-m-d][line name] => pieces
 */
function bakery_planning_load_line_trend(PDO $db, string $from, string $to): array
{
    $s = bakery_planning_schema_lens($db);
    $core = bakery_planning_schema($db);
    $f = $core['frag'];
    $origin = bakery_planning_origin($db);
    $withLines = $s['has_dough'] && $s['has_product_lines'];
    $lineName = $withLines ? "COALESCE(pl.name, '')" : "''";
    $joins = $s['has_dough'] ? ' LEFT JOIN dough_types dt ON dt.id = p.dough_type_id' : '';
    if ($withLines) {
        $joins .= ' LEFT JOIN product_lines pl ON pl.id = dt.product_line_id';
    }
    $carry = $core['has_carry']
        ? " AND NOT EXISTS (SELECT 1 FROM route_carry_forwards r WHERE r.target_date = o.order_date AND r.customer_id = o.customer_id
                AND r.target_daily_order_id = o.id AND r.status = 'active' AND r.outcome IN ('carried', 'restored'))"
        : '';
    $stmt = $db->prepare(
        "SELECT o.order_date AS d, {$lineName} AS line, SUM(i.quantity) AS pcs
         FROM daily_order_items i
         JOIN daily_orders o ON o.id = i.daily_order_id
         JOIN customers c ON c.id = o.customer_id {$origin}
         JOIN products p ON p.id = i.product_id{$joins}
         WHERE o.order_date BETWEEN ? AND ? AND {$f['not_credit']} AND i.quantity > 0{$carry}
         GROUP BY o.order_date, line"
    );
    $stmt->execute([$from, $to]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(string)$row['d']][trim((string)$row['line'])] = (int)$row['pcs'];
    }
    return $out;
}

/**
 * L14: what the kitchen recorded per delivery date: the committed plan, and made, counted
 * and loaded sums. A date with nothing recorded stays null, never 0. Also the kitchen list
 * (the Production Center targets in production_plan_items, in pieces) per delivery date and
 * product from $listFrom: a product with no row is not on the list, never 0. The commits and
 * the list are one read (UNION ALL), the inventory sums a second.
 *
 * @return array{records:array<string,array{committed_at:?string,committed_units:?int,made:?int,counted:?int,loaded:?int}>,
 *   list:array<string,array<int,array{qty:int,at:?string}>>}
 */
function bakery_planning_load_kitchen_records(PDO $db, string $from, string $to, ?string $listFrom = null): array
{
    $s = bakery_planning_schema_lens($db);
    $k = bakery_planning_schema_kitchen($db);
    $out = [];
    $list = [];
    $blank = ['committed_at' => null, 'committed_units' => null, 'made' => null, 'counted' => null, 'loaded' => null];
    $listFrom = ($listFrom !== null && $listFrom < $from) ? $listFrom : $from;
    $parts = [];
    $params = [];
    if ($s['has_plan_commits']) {
        $parts[] = "SELECT 'c' AS k, delivery_date, NULL AS product_id, committed_at AS at, units_count AS qty
             FROM production_plan_commits WHERE delivery_date BETWEEN ? AND ?";
        array_push($params, $from, $to);
    }
    if ($k['has_plan_items']) {
        $at = $k['has_plan_items_at'] ? 'updated_at' : 'NULL';
        $parts[] = "SELECT 'p' AS k, delivery_date, product_id, {$at} AS at, planned_quantity AS qty
             FROM production_plan_items WHERE delivery_date BETWEEN ? AND ? AND planned_quantity >= 0";
        array_push($params, $listFrom, $to);
    }
    if ($parts !== []) {
        $stmt = $db->prepare(implode(' UNION ALL ', $parts));
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $d = (string)$row['delivery_date'];
            if ((string)$row['k'] === 'p') {
                $list[$d][(int)$row['product_id']] = [
                    'qty' => max(0, (int)$row['qty']),
                    'at' => $row['at'] !== null ? (string)$row['at'] : null,
                ];
                continue;
            }
            $out[$d] = $out[$d] ?? $blank;
            $out[$d]['committed_at'] = $row['at'] !== null ? (string)$row['at'] : null;
            $out[$d]['committed_units'] = $row['qty'] !== null ? (int)$row['qty'] : null;
        }
    }
    if ($s['has_inventory_days']) {
        $stmt = $db->prepare(
            'SELECT delivery_date, SUM(GREATEST(COALESCE(produced_quantity, 0), 0)) AS made,
                    SUM(GREATEST(COALESCE(counted_quantity, 0), 0)) AS counted, SUM(GREATEST(COALESCE(loaded_quantity, 0), 0)) AS loaded,
                    SUM(produced_quantity IS NOT NULL AND produced_quantity > 0) AS made_n,
                    SUM(counted_quantity IS NOT NULL AND counted_quantity > 0) AS counted_n,
                    SUM(loaded_quantity IS NOT NULL AND loaded_quantity > 0) AS loaded_n
             FROM product_inventory_days WHERE delivery_date BETWEEN ? AND ? GROUP BY delivery_date'
        );
        $stmt->execute([$from, $to]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $d = (string)$row['delivery_date'];
            $out[$d] = $out[$d] ?? $blank;
            $out[$d]['made'] = (int)$row['made_n'] > 0 ? (int)$row['made'] : null;
            $out[$d]['counted'] = (int)$row['counted_n'] > 0 ? (int)$row['counted'] : null;
            $out[$d]['loaded'] = (int)$row['loaded_n'] > 0 ? (int)$row['loaded'] : null;
        }
    }
    ksort($list);
    return ['records' => $out, 'list' => $list];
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
        $shell = $order !== null && (int)$order['pcs'] <= 0 && (int)($order['n_lines'] ?? 0) === 0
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
        // One made ahead of generation (after the horizon, or on a horizon date not built
        // yet) routes to its standing driver when generation reaches the date: planned.
        $state = ($forecastOnly && $srd !== null) ? 'planned' : 'unrouted';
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
        if (in_array($cell['state'] ?? '', ['matches', 'changed', 'one_off', 'missing', 'forecast', 'unrouted', 'planned'], true)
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

/* ------------------------------------------------------------------------
 * 4.8 Renderers. All text through bakery_t, all values escaped.
 * --------------------------------------------------------------------- */

function bakery_planning_h($value): string
{
    return bakery_ui_h($value);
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
        'planned' => 'planning_console.state_planned',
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
    $html .= bakery_planning_lapse_html(
        is_array($d['lapse'] ?? null) ? $d['lapse'] : null,
        isset($d['last_confirmed']) && is_string($d['last_confirmed']) ? $d['last_confirmed'] : null,
        (int)($d['standing_week'] ?? 0)
    );

    // Order changes close the day before delivery (today is already locked): tomorrow's drawer says so.
    if (!empty($cell['editable']) && $date === bakery_planning_add_days((string)($d['today'] ?? $date), 1)) {
        $html .= '<p class="pc-note pc-drawer__cutoff">' . $h(bakery_t('planning_console.today_ready_cutoff_today')) . '</p>';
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
                . ' data-confirm-one="' . $h(bakery_t('planning_console.confirm_standing_ahead_batch_one', ['count' => 1] + $confirmParams)) . '"'
                . ' data-confirm-many="' . $h(bakery_t('planning_console.confirm_standing_ahead_batch', ['count' => '%COUNT%'] + $confirmParams)) . '">'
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

/** Filters that every console link carries (lens, date, span, view, zone, driver, state, search). */
function bakery_planning_self_params(array $m): array
{
    $req = $m['req'] ?? [];
    return [
        'lens' => (string)($m['lens'] ?? ($req['lens'] ?? 'today')),
        'date' => (string)($req['date'] ?? ''),
        'span' => (string)($req['span'] ?? 'next'),
        'view' => (string)($req['view'] ?? 'matrix'),
        'zone' => (string)($req['zone'] ?? ''),
        'driver' => (int)($req['driver_id'] ?? 0),
        'state' => (string)($req['state'] ?? ''),
        'q' => (string)($req['q'] ?? ''),
    ];
}

function bakery_planning_self_link(array $m, array $override = []): string
{
    $params = array_merge(bakery_planning_self_params($m), $override);
    if (($params['lens'] ?? '') === 'today') {
        unset($params['lens']);
    }
    // Span, view and the state chip belong to the week lens only.
    if (($params['lens'] ?? 'today') !== 'week') {
        unset($params['span'], $params['view'], $params['state']);
    }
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
        'lens' => (string)($m['lens'] ?? 'today'),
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
    $lens = (string)($m['lens'] ?? ($req['lens'] ?? 'week'));
    $step = in_array($lens, ['today', 'kitchen'], true) ? 1 : 7;
    $html = '<header class="pc-head"><div class="pc-head__copy">'
        . '<p class="pc-eyebrow">' . $h(bakery_t('planning_console.eyebrow')) . '</p>'
        . '<h1>' . $h(bakery_t('page.planning_console')) . '</h1>'
        . '<p class="pc-subtitle">' . $h(bakery_planning_date_label($D)) . '</p></div>';

    $html .= '<nav class="pc-head__nav" aria-label="' . $h(bakery_t('planning_console.date_label')) . '">'
        . '<div class="pc-seg">'
        . '<a class="pc-btn" href="' . $h(bakery_planning_self_link($m, ['date' => bakery_planning_add_days($D, -$step)])) . '">'
        . $h(bakery_t($step === 1 ? 'planning_console.back_1' : 'planning_console.back_7')) . '</a>'
        . '<a class="pc-btn' . ($D === $today ? ' is-current' : '') . '" href="' . $h(bakery_planning_self_link($m, ['date' => $today])) . '"' . ($D === $today ? ' aria-current="date"' : '') . '>' . $h(bakery_t('common.today')) . '</a>'
        . '<a class="pc-btn" href="' . $h(bakery_planning_self_link($m, ['date' => bakery_planning_add_days($D, $step)])) . '">'
        . $h(bakery_t($step === 1 ? 'planning_console.ahead_1' : 'planning_console.ahead_7')) . '</a>'
        . '</div>';
    if ($lens === 'week') {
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
    }
    $html .= '</nav>';

    // Trust: a short chip; the full sentence opens under it.
    if (!empty($m['trust'])) {
        $html .= '<details class="pc-trust"><summary>' . $h(bakery_t('planning_console.trust_chip', ['pct' => (int)$m['trust']['pct']])) . '</summary>'
            . '<p>' . $h(bakery_t('planning_console.trust_banner', [
                'closed' => (int)$m['trust']['closed'],
                'total' => (int)$m['trust']['total'],
            ])) . '</p></details>';
    }
    $html .= '</header>';
    $html .= bakery_planning_render_lens_bar($m);

    if ($lens === 'week') {
        $html .= bakery_planning_render_filters($m);
    }
    if (in_array($lens, ['week', 'results'], true)) {
        $html .= '<details class="pc-howto"><summary>' . $h(bakery_t('planning_console.how_to_read')) . '</summary>'
            . '<p class="pc-note">' . $h(bakery_t('planning_console.money_note')) . '</p>'
            . '<p class="pc-note">' . $h(bakery_t('planning_console.carry_note')) . '</p></details>';
    }
    return $html;
}

/** Five lenses on one URL. Each link keeps the date and the zone, driver and search filters. */
function bakery_planning_render_lens_bar(array $m): string
{
    $h = 'bakery_planning_h';
    $lens = (string)($m['lens'] ?? 'week');
    static $keys = [
        'today' => 'planning_console.lens_today',
        'week' => 'planning_console.lens_week',
        'plan' => 'planning_console.lens_plan',
        'kitchen' => 'planning_console.lens_kitchen',
        'results' => 'planning_console.lens_results',
    ];
    $html = '<nav class="pc-lenses" aria-label="' . $h(bakery_t('planning_console.lens_label')) . '"><ul>';
    foreach (bakery_planning_lenses() as $id) {
        $on = $id === $lens;
        $html .= '<li><a class="pc-lens' . ($on ? ' is-current' : '') . '" data-pc-lens="' . $h($id) . '" href="'
            . $h(bakery_planning_self_link($m, ['lens' => $id])) . '"' . ($on ? ' aria-current="page"' : '') . '>'
            . $h(bakery_t($keys[$id])) . '</a></li>';
    }
    return $html . '</ul></nav>';
}

/** GET filter form for the week lens: zone, driver, search. */
function bakery_planning_render_filters(array $m): string
{
    $h = 'bakery_planning_h';
    $req = $m['req'];
    $D = (string)$req['date'];
    $action = (defined('BASE_URL') ? (string)BASE_URL : '') . 'planning_console.php';
    $html = '<form class="pc-filters" method="get" action="' . $h($action) . '">'
        . '<input type="hidden" name="lens" value="week">'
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
    return $html . '<button type="submit" class="pc-btn pc-btn--primary">' . $h(bakery_t('planning_console.apply')) . '</button></form>';
}

/**
 * Week lens: one line of totals over the strip. Past days count recorded pieces, confirmed
 * money and closed stops; days ahead keep orders on the books apart from the standing forecast.
 */
function bakery_planning_render_week_totals(array $m): string
{
    $h = 'bakery_planning_h';
    $today = (string)$m['today'];
    $D = (string)($m['req']['date'] ?? $today);
    // The strip is D-7..D+6. Days before today are recorded; days from today on are planned.
    // Each part names its own dates, so a past or future D never mislabels the span.
    $lastFrom = bakery_planning_add_days($D, -7);
    $lastTo = min(bakery_planning_add_days($D, 6), bakery_planning_add_days($today, -1));
    $nextFrom = max($lastFrom, $today);
    $nextTo = bakery_planning_add_days($D, 6);
    $last = ['pcs' => 0, 'confirmed' => 0.0, 'has_confirmed' => false, 'closed' => 0, 'stops' => 0, 'gap' => 0, 'days' => 0];
    $next = ['pcs' => 0, 'ordered' => 0.0, 'forecast' => 0, 'has_ordered' => false, 'days' => 0];
    foreach ($m['strip'] ?? [] as $d => $s) {
        $d = (string)$d;
        if ($d >= $lastFrom && $d <= $lastTo) {
            $last['days']++;
            $last['pcs'] += (int)$s['pcs'];
            $last['confirmed'] += (float)($s['confirmed_value'] ?? 0);
            $last['has_confirmed'] = $last['has_confirmed'] || (float)($s['confirmed_value'] ?? 0) > 0;
            $last['closed'] += (int)($s['closed_nc'] ?? 0);
            $last['stops'] += (int)$s['stops_nc'];
            $last['gap'] += !empty($s['under_recorded']) ? 1 : 0;
            continue;
        }
        if ($d < $nextFrom || $d > $nextTo) {
            continue;
        }
        // Dated beats standing per customer; standing counts only where no dated order exists yet.
        $dm = bakery_planning_demand_for_date($m['core'] ?? [], $d, $today, (string)$m['horizon_end']);
        $next['days']++;
        $next['pcs'] += (int)$dm['dated_pcs'];
        $next['forecast'] += (int)$dm['forecast_pcs'];
        if ((int)$dm['dated_pcs'] > 0 && $s['ordered_value'] !== null) {
            $next['ordered'] += (float)$s['ordered_value'];
            $next['has_ordered'] = true;
        }
    }
    $html = '<p class="pc-totals">';
    if ($last['days'] > 0) {
        // Nothing confirmed in the app is not $0: the sentence leaves the money out.
        $params = [
            'from' => bakery_planning_date_short($lastFrom),
            'to' => bakery_planning_date_short($lastTo),
            'pieces' => bakery_planning_n('pieces', $last['pcs']),
            'closed' => bakery_planning_num($last['closed']),
            'stops' => bakery_planning_n('stops', $last['stops']),
        ];
        $html .= '<span class="pc-totals__part">' . $h($last['has_confirmed']
            ? bakery_t('planning_console.totals_last', $params + ['money' => bakery_planning_money_short($last['confirmed'])])
            : bakery_t('planning_console.totals_last_no_money', $params)) . '</span>';
        if ($last['gap'] > 0) {
            $html .= ' <span class="pc-flag pc-flag--warn">' . $h(bakery_planning_t('planning_console.totals_gap', ['count' => $last['gap']])) . '</span>';
        }
    }
    if ($next['days'] > 0) {
        $params = [
            'from' => bakery_planning_date_short($nextFrom),
            'to' => bakery_planning_date_short($nextTo),
            'pieces' => bakery_planning_n('pieces', $next['pcs']),
        ];
        $html .= '<span class="pc-totals__part">' . $h($next['has_ordered']
            ? bakery_t('planning_console.totals_next', $params + ['money' => bakery_planning_money_short($next['ordered'])])
            : bakery_t('planning_console.totals_next_no_money', $params)) . '</span>';
        if ($next['forecast'] > 0) {
            $html .= ' <span class="pc-totals__part pc-muted">' . $h(bakery_t('planning_console.totals_forecast', [
                'pieces' => bakery_planning_n('pieces', $next['forecast']),
            ])) . '</span>';
        }
    }
    return $html . '</p>';
}

/** The carry-tonight estimate button. Today only; the JS fetches part=carry on click. */
function bakery_planning_render_carry_button(string $d): string
{
    $h = 'bakery_planning_h';
    $tpl = bakery_t('planning_console.carry_tonight', ['stops' => '%STOPS%', 'pieces' => '%PIECES%', 'date' => '%DATE%']);
    return '<div class="pc-carry"><button type="button" class="pc-btn pc-btn--sm" data-pc-carry="' . $h($d) . '"'
        . ' data-tpl-some="' . $h($tpl) . '" data-tpl-none="' . $h(bakery_t('planning_console.carry_tonight_none')) . '"'
        . ' data-tpl-unavailable="' . $h(bakery_t('planning_console.carry_tonight_unavailable')) . '"'
        . ' data-tpl-stops-one="' . $h(bakery_t('planning_console.n_stops_one', ['count' => '%N%'])) . '"'
        . ' data-tpl-stops-many="' . $h(bakery_t('planning_console.n_stops_many', ['count' => '%N%'])) . '"'
        . ' data-tpl-pieces-one="' . $h(bakery_t('planning_console.n_pieces_one', ['count' => '%N%'])) . '"'
        . ' data-tpl-pieces-many="' . $h(bakery_t('planning_console.n_pieces_many', ['count' => '%N%'])) . '"'
        . ' title="' . $h(bakery_t('planning_console.carry_tonight_note')) . '">'
        . $h(bakery_t('planning_console.carry_tonight_button')) . '</button>'
        . '<span class="pc-carry__out" data-pc-carry-out aria-live="polite"></span>'
        . '<p class="pc-note pc-carry__rule" data-pc-carry-note hidden></p></div>';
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
            // The chip says generation will fill the full standing order. The bakery stays open on
            // holidays, so it is information, not a warning.
            if (!empty($s['holiday'])) {
                $flags[] = ['info', bakery_t('planning_console.flag_holiday')];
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
            $html .= bakery_planning_render_carry_button($d);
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
    $html .= bakery_planning_lapse_html($row['lapse'] ?? null, $row['last_confirmed'] ?? null, (int)($row['lapse']['standing_week'] ?? $row['pcs_week'] ?? 0));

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
                    if ((int)($order['n_lines'] ?? 0) === 0 && (int)($order['standing_fill_blocked'] ?? 0) !== 1) {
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

