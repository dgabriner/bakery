<?php
/**
 * Planning Console, part 1 of 16: 4.1 Config and pure helpers.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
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

