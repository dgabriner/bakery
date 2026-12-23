<?php
/**
 * Bake-day cover windows — which production run feeds which delivery dates.
 *
 * Plans, inventory, and Daily Production stay keyed on the delivery date.
 * This helper only names the bakery's real bake calendar so Production Center
 * can show the cover window instead of treating every delivery day as its own bake.
 *
 * Daily family (Pan Dulce and other non–Sour Flour lines): produce Mon–Fri.
 * Friday's bake covers Saturday (including Markets), Sunday, and Monday.
 * Monday's bake is for Tuesday. Sunday deliveries are usually none; Sunday
 * production is minimal (not a typical pan dulce bake day).
 *
 * Sour Flour is a separate line: Tuesday and Friday for the following days'
 * deliveries, plus a Sunday run for Monday.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

const BAKERY_PRODUCTION_CADENCE_DAILY = 'daily';
const BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR = 'sour_flour';
/** ISO weekday of the first covered delivery. Tuesday follows a Monday bake. */
const BAKERY_PRODUCTION_MAKE_AHEAD_WEEK_START = 2;

/**
 * Bake weekday (1=Mon … 7=Sun) → delivery weekdays that run covers.
 *
 * @return array<string, array<int, list<int>>>
 */
function bakery_production_cadence_cover_map(): array
{
    return [
        BAKERY_PRODUCTION_CADENCE_DAILY => [
            1 => [2],
            2 => [3],
            3 => [4],
            4 => [5],
            5 => [6, 7, 1],
        ],
        BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR => [
            // Following days after Tuesday's run, until Friday's Sour Flour bake.
            2 => [3, 4, 5],
            // Following days after Friday's run. Monday is the Sunday special.
            5 => [6, 7],
            7 => [1],
        ],
    ];
}

function bakery_production_cadence_family(?string $productLineName): string
{
    $name = strtolower(trim((string)$productLineName));
    if ($name === 'sour flour' || strpos($name, 'sour flour') === 0) {
        return BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR;
    }
    return BAKERY_PRODUCTION_CADENCE_DAILY;
}

function bakery_production_cadence_parse_date(string $date): ?DateTime
{
    $dt = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dt || $dt->format('Y-m-d') !== $date) {
        return null;
    }
    return $dt;
}

function bakery_production_cadence_weekday(string $date): int
{
    $dt = bakery_production_cadence_parse_date($date);
    if ($dt instanceof DateTime) {
        return (int)$dt->format('N');
    }
    if (function_exists('bakery_standing_day_from_date')) {
        return (int)bakery_standing_day_from_date($date);
    }
    return (int)date('N', strtotime($date));
}

/**
 * @return list<int>
 */
function bakery_production_cadence_cover_weekdays(string $family, int $bakeWeekday): array
{
    $bakeWeekday = $bakeWeekday === 0 ? 7 : $bakeWeekday;
    $map = bakery_production_cadence_cover_map();
    return $map[$family][$bakeWeekday] ?? [];
}

/**
 * Typical production weekdays for a family (not "we never bake", just the usual run).
 *
 * @return list<int>
 */
function bakery_production_cadence_typical_bake_weekdays(string $family): array
{
    return array_map('intval', array_keys(bakery_production_cadence_cover_map()[$family] ?? []));
}

function bakery_production_cadence_is_typical_bake_weekday(string $family, int $weekday): bool
{
    $weekday = $weekday === 0 ? 7 : $weekday;
    return in_array($weekday, bakery_production_cadence_typical_bake_weekdays($family), true);
}

/**
 * Bake weekday that produces a delivery weekday, or null when this family
 * has no dedicated run for that delivery day (e.g. Sour Flour on Tuesday).
 */
function bakery_production_cadence_bake_weekday_for_delivery(string $family, int $deliveryWeekday): ?int
{
    $deliveryWeekday = $deliveryWeekday === 0 ? 7 : $deliveryWeekday;
    foreach (bakery_production_cadence_cover_map()[$family] ?? [] as $bakeWeekday => $cover) {
        if (in_array($deliveryWeekday, $cover, true)) {
            return (int)$bakeWeekday;
        }
    }
    return null;
}

/**
 * Delivery dates covered by baking on $bakeDate, wrapping into the next week
 * when Friday covers Monday.
 *
 * @return list<string>
 */
function bakery_production_cadence_cover_dates(string $family, string $bakeDate): array
{
    $bake = bakery_production_cadence_parse_date($bakeDate);
    if (!$bake) {
        return [];
    }
    $bakeWeekday = (int)$bake->format('N');
    $dates = [];
    foreach (bakery_production_cadence_cover_weekdays($family, $bakeWeekday) as $coverWeekday) {
        $delta = (int)$coverWeekday - $bakeWeekday;
        if ($delta <= 0) {
            $delta += 7;
        }
        $day = clone $bake;
        $day->modify('+' . $delta . ' days');
        $dates[] = $day->format('Y-m-d');
    }
    sort($dates);
    return $dates;
}

/**
 * Calendar date of the bake that feeds this delivery date for a family.
 */
function bakery_production_cadence_bake_date_for_delivery(string $family, string $deliveryDate): ?string
{
    $delivery = bakery_production_cadence_parse_date($deliveryDate);
    if (!$delivery) {
        return null;
    }
    $deliveryWeekday = (int)$delivery->format('N');
    $bakeWeekday = bakery_production_cadence_bake_weekday_for_delivery($family, $deliveryWeekday);
    if ($bakeWeekday === null) {
        return null;
    }
    $delta = $deliveryWeekday - $bakeWeekday;
    if ($delta <= 0) {
        $delta += 7;
    }
    $bake = clone $delivery;
    $bake->modify('-' . $delta . ' days');
    return $bake->format('Y-m-d');
}

/**
 * Bake runs whose bake day or cover window touches the week.
 *
 * @return list<array{family:string,bake_date:string,bake_weekday:int,cover_dates:list<string>}>
 */
function bakery_production_cadence_runs_for_week(string $weekStart, string $weekEnd): array
{
    $start = bakery_production_cadence_parse_date($weekStart);
    $end = bakery_production_cadence_parse_date($weekEnd);
    if (!$start || !$end || $weekEnd < $weekStart) {
        return [];
    }
    $cursor = clone $start;
    $cursor->modify('-6 days');
    $map = bakery_production_cadence_cover_map();
    $runs = [];
    while ($cursor <= $end) {
        $bakeDate = $cursor->format('Y-m-d');
        $dow = (int)$cursor->format('N');
        foreach ($map as $family => $byBake) {
            if (!isset($byBake[$dow])) {
                continue;
            }
            $coverDates = bakery_production_cadence_cover_dates($family, $bakeDate);
            $touches = ($bakeDate >= $weekStart && $bakeDate <= $weekEnd);
            if (!$touches) {
                foreach ($coverDates as $coverDate) {
                    if ($coverDate >= $weekStart && $coverDate <= $weekEnd) {
                        $touches = true;
                        break;
                    }
                }
            }
            if (!$touches) {
                continue;
            }
            $runs[] = [
                'family' => $family,
                'bake_date' => $bakeDate,
                'bake_weekday' => $dow,
                'cover_dates' => $coverDates,
            ];
        }
        $cursor->modify('+1 day');
    }
    return $runs;
}

/**
 * Which bake feeds this delivery date, per family that has a mapping.
 *
 * @return list<array{family:string,bake_date:string,cover_dates:list<string>}>
 */
function bakery_production_cadence_delivery_legs(string $deliveryDate): array
{
    $legs = [];
    foreach ([BAKERY_PRODUCTION_CADENCE_DAILY, BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR] as $family) {
        $bakeDate = bakery_production_cadence_bake_date_for_delivery($family, $deliveryDate);
        if ($bakeDate === null) {
            continue;
        }
        $legs[] = [
            'family' => $family,
            'bake_date' => $bakeDate,
            'cover_dates' => bakery_production_cadence_cover_dates($family, $bakeDate),
        ];
    }
    return $legs;
}

/**
 * Production Manager links for one delivery date.
 * Pan dulce and Sour Flour keep their own bake day when those days differ.
 *
 * @return list<array{bake_date:string,families:list<string>}>
 */
function bakery_production_cadence_manager_bake_links(string $deliveryDate): array
{
    $grouped = [];
    foreach ([BAKERY_PRODUCTION_CADENCE_DAILY, BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR] as $family) {
        $bakeDate = bakery_production_cadence_bake_date_for_delivery($family, $deliveryDate);
        if ($bakeDate === null) {
            continue;
        }
        $grouped[$bakeDate][] = $family;
    }
    $links = [];
    foreach ($grouped as $bakeDate => $families) {
        $links[] = [
            'bake_date' => (string)$bakeDate,
            'families' => array_values($families),
        ];
    }
    return $links;
}

/**
 * products.make_ahead_days is optional until migration 131 runs.
 */
function bakery_production_make_ahead_ready(PDO $db): bool
{
    return function_exists('column_exists') && column_exists($db, 'products', 'make_ahead_days');
}

/**
 * How many delivery days one bake covers. 0 keeps a single delivery day.
 * N = 2 covers the next delivery day and 2 more days (3 days).
 */
function bakery_production_make_ahead_cover_length(int $days): int
{
    if ($days <= 0) {
        return 1;
    }
    if ($days > 6) {
        $days = 6;
    }
    return $days + 1;
}

/**
 * Non-overlapping window that contains this delivery date.
 * Windows start on Tuesday and stay inside one Tuesday–Monday week.
 * The last window of the week ends on Monday. Bake day is the day before
 * the first covered delivery.
 *
 * @return array{bake_date:string,cover_dates:list<string>,first_delivery:string,later_covered:bool}|null
 */
function bakery_production_make_ahead_window(int $days, string $deliveryDate): ?array
{
    if ($days <= 0) {
        return null;
    }
    $delivery = bakery_production_cadence_parse_date($deliveryDate);
    if (!$delivery) {
        return null;
    }
    $length = bakery_production_make_ahead_cover_length($days);
    $weekday = (int)$delivery->format('N');
    $daysSince = $weekday - BAKERY_PRODUCTION_MAKE_AHEAD_WEEK_START;
    if ($daysSince < 0) {
        $daysSince += 7;
    }
    $weekStart = clone $delivery;
    if ($daysSince > 0) {
        $weekStart->modify('-' . $daysSince . ' days');
    }
    $index = intdiv($daysSince, $length);
    $startOffset = $index * $length;
    $endOffset = min($startOffset + $length - 1, 6);
    $cover = [];
    for ($offset = $startOffset; $offset <= $endOffset; $offset++) {
        $day = clone $weekStart;
        if ($offset > 0) {
            $day->modify('+' . $offset . ' days');
        }
        $cover[] = $day->format('Y-m-d');
    }
    $first = clone $weekStart;
    if ($startOffset > 0) {
        $first->modify('+' . $startOffset . ' days');
    }
    $bake = clone $first;
    $bake->modify('-1 day');
    $firstDelivery = $first->format('Y-m-d');

    return [
        'bake_date' => $bake->format('Y-m-d'),
        'cover_dates' => $cover,
        'first_delivery' => $firstDelivery,
        'later_covered' => $deliveryDate !== $firstDelivery,
    ];
}

/**
 * @return array{days:?array<int,int>,ahead:array<string,array<int,array<string,mixed>>>}
 */
function &bakery_production_make_ahead_cache(): array
{
    static $cache = ['days' => null, 'ahead' => [], 'demand' => []];
    return $cache;
}

function bakery_production_make_ahead_forget(): void
{
    $cache = &bakery_production_make_ahead_cache();
    $cache['days'] = null;
    $cache['ahead'] = [];
    $cache['demand'] = [];
    if (function_exists('bakery_production_plan_read_forget')) {
        bakery_production_plan_read_forget();
    }
}

/**
 * product_id => make_ahead_days. Missing column or N = 0 products are omitted.
 *
 * @return array<int,int>
 */
function bakery_production_make_ahead_days_map(PDO $db): array
{
    $cache = &bakery_production_make_ahead_cache();
    if (is_array($cache['days'])) {
        return $cache['days'];
    }
    if (!bakery_production_make_ahead_ready($db) || !table_exists($db, 'products')) {
        $cache['days'] = [];
        return [];
    }
    $stmt = $db->query('SELECT id, make_ahead_days FROM products WHERE make_ahead_days > 0');
    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $days = (int)$row['make_ahead_days'];
        if ($days > 6) {
            $days = 6;
        }
        if ($days > 0) {
            $map[(int)$row['id']] = $days;
        }
    }
    $cache['days'] = $map;
    return $map;
}

/**
 * Operating demand pooled for products baked on $bakeDate.
 * Dated demand beats standing demand on each covered day, via bakery_operating_demand_by_product.
 *
 * @return array<int,array{product_id:int,make_ahead_days:int,bake_date:string,cover_dates:list<string>,ahead_quantity:int,by_date:array<string,int>}>
 */
function bakery_production_make_ahead(PDO $db, string $bakeDate): array
{
    $bake = bakery_production_cadence_parse_date($bakeDate);
    if (!$bake) {
        return [];
    }
    $cache = &bakery_production_make_ahead_cache();
    if (!function_exists('bakery_demand_review_memo_enabled')) {
        require_once __DIR__ . '/demand_review.php';
    }
    $aheadMemo = bakery_demand_review_memo_enabled();
    if ($aheadMemo && isset($cache['ahead'][$bakeDate])) {
        return $cache['ahead'][$bakeDate];
    }
    $daysMap = bakery_production_make_ahead_days_map($db);
    if ($daysMap === []) {
        if ($aheadMemo) {
            $cache['ahead'][$bakeDate] = [];
        }
        return [];
    }
    if (!function_exists('bakery_operating_demand_by_product')) {
        require_once __DIR__ . '/demand_review.php';
    }

    $first = clone $bake;
    $first->modify('+1 day');
    $firstDelivery = $first->format('Y-m-d');

    $neededDates = [];
    $windows = [];
    foreach ($daysMap as $productId => $days) {
        $window = bakery_production_make_ahead_window($days, $firstDelivery);
        if ($window === null || $window['bake_date'] !== $bakeDate) {
            continue;
        }
        $windows[$productId] = $window;
        foreach ($window['cover_dates'] as $coverDate) {
            $neededDates[$coverDate] = true;
        }
    }
    if ($windows === []) {
        if ($aheadMemo) {
            $cache['ahead'][$bakeDate] = [];
        }
        return [];
    }

    $demandByDate = [];
    $demandMemo = $aheadMemo;
    foreach (array_keys($neededDates) as $coverDate) {
        if ($demandMemo && isset($cache['demand'][$coverDate])) {
            $demandByDate[$coverDate] = $cache['demand'][$coverDate];
            continue;
        }
        $demandByDate[$coverDate] = bakery_operating_demand_by_product($db, $coverDate);
        if ($demandMemo) {
            $cache['demand'][$coverDate] = $demandByDate[$coverDate];
        }
    }

    $out = [];
    foreach ($windows as $productId => $window) {
        $byDate = [];
        $sum = 0;
        foreach ($window['cover_dates'] as $coverDate) {
            $qty = (int)($demandByDate[$coverDate]['by_product'][$productId] ?? 0);
            $byDate[$coverDate] = $qty;
            $sum += $qty;
        }
        $out[$productId] = [
            'product_id' => $productId,
            'make_ahead_days' => (int)$daysMap[$productId],
            'bake_date' => $bakeDate,
            'cover_dates' => $window['cover_dates'],
            'ahead_quantity' => $sum,
            'by_date' => $byDate,
        ];
    }
    if ($aheadMemo) {
        $cache['ahead'][$bakeDate] = $out;
    }
    return $out;
}

/**
 * Bake quantities for one delivery date. N = 0 products keep the quantity
 * passed in. N > 0 products get the pooled total on the first covered day,
 * even when that day's own demand is 0, and 0 on later covered days.
 * A one-day leftover window keeps that day's own quantity.
 *
 * @param array<int,int> $byProduct product_id => quantity
 * @return array<int,int>
 */
function bakery_production_make_ahead_bake_map(PDO $db, string $date, array $byProduct): array
{
    $out = [];
    foreach ($byProduct as $productId => $quantity) {
        $out[(int)$productId] = (int)$quantity;
    }
    $daysMap = bakery_production_make_ahead_days_map($db);
    if ($daysMap === []) {
        return $out;
    }
    $aheadByBake = [];
    foreach ($daysMap as $productId => $days) {
        $window = bakery_production_make_ahead_window((int)$days, $date);
        if ($window === null || count($window['cover_dates']) <= 1) {
            continue;
        }
        $bakeDate = $window['bake_date'];
        if (!isset($aheadByBake[$bakeDate])) {
            $aheadByBake[$bakeDate] = bakery_production_make_ahead($db, $bakeDate);
        }
        $pooled = (int)($aheadByBake[$bakeDate][$productId]['ahead_quantity'] ?? 0);
        $out[$productId] = !empty($window['later_covered']) ? 0 : $pooled;
    }
    return $out;
}

/**
 * Named holiday on this calendar date, or null on an ordinary day.
 * Information only: the bakery stays open.
 *
 * @return array{date:string,id:string,name_en:string,name_es:string}|null
 */
function bakery_production_holiday_for_date(string $date): ?array
{
    $parsed = bakery_production_cadence_parse_date($date);
    if (!$parsed instanceof DateTime) {
        return null;
    }
    $year = (int)$parsed->format('Y');
    $thanks = date('Y-m-d', strtotime('fourth thursday of november ' . $year));
    $holidays = [
        sprintf('%04d-01-01', $year) => ['new_year', "New Year's Day", 'Año Nuevo'],
        sprintf('%04d-07-04', $year) => ['independence_day', 'Independence Day', 'Día de la Independencia'],
        $thanks => ['thanksgiving', 'Thanksgiving', 'Día de Acción de Gracias'],
        sprintf('%04d-12-24', $year) => ['christmas_eve', 'Christmas Eve', 'Nochebuena'],
        sprintf('%04d-12-25', $year) => ['christmas', 'Christmas', 'Navidad'],
        sprintf('%04d-12-31', $year) => ['new_years_eve', "New Year's Eve", 'Fin de Año'],
    ];
    if (!isset($holidays[$date])) {
        return null;
    }

    return [
        'date' => $date,
        'id' => $holidays[$date][0],
        'name_en' => $holidays[$date][1],
        'name_es' => $holidays[$date][2],
    ];
}
