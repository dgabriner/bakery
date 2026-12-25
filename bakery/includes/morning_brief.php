<?php
/**
 * Light morning brief for the owner and the manager.
 *
 * Read-only. About ten queries, none inside a loop. Does not build Daily Run
 * or the demand review. Yesterday is the Pacific operating day before today.
 * Screens call this with no date. A date argument is for tests only.
 *
 * Owner decisions stay constants:
 *   BAKERY_MORNING_BRIEF_LAPSE_DAYS: standing-order store with no confirmed
 *     delivery in this many days. Default 14. Account Health uses 56.
 *   BAKERY_MORNING_BRIEF_LONG_SHIFT_HOURS: a shift longer than this is
 *     listed. Same 12 hour line as the time clock. Exactly 12 hours is not long.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/operating_today.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/sfb_origin.php';
require_once __DIR__ . '/order_goods.php';
require_once __DIR__ . '/time_clock.php';

/** Owner decision: days without a confirmed delivery before a standing store is listed. */
const BAKERY_MORNING_BRIEF_LAPSE_DAYS = 14;

/** Owner decision: hours that make a shift worth listing on the morning brief. */
const BAKERY_MORNING_BRIEF_LONG_SHIFT_HOURS = BAKERY_TIME_CLOCK_LONG_SHIFT_HOURS;

function bakery_morning_brief_h($value): string
{
    return bakery_ui_h($value);
}

function bakery_morning_brief_dt(string $raw, DateTimeZone $tz): ?DateTimeImmutable
{
    $raw = substr(trim($raw), 0, 19);
    if ($raw === '') {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw, $tz);
    return $dt instanceof DateTimeImmutable ? $dt : null;
}

/**
 * Translate, and keep replacement values on screen when the key is not in
 * the catalog yet (bakery_t then returns the key and drops the values).
 *
 * @param array<string,scalar|null> $params
 */
function bakery_morning_brief_t(string $key, array $params = []): string
{
    $text = function_exists('bakery_t') ? bakery_t($key, $params) : $key;
    foreach ($params as $name => $value) {
        $token = ltrim((string)$name, ':');
        if ($token === '') {
            continue;
        }
        $needle = (string)$value;
        if ($needle !== '' && strpos($text, $needle) === false) {
            $text .= ' ' . $needle;
        }
    }
    return $text;
}

function bakery_morning_brief_base(): string
{
    return defined('BASE_URL') ? BASE_URL : '';
}

/**
 * Weekday label for yesterday. Same shape as the Manager Kitchen day label,
 * kept here so the dashboard does not load the manager phone include.
 */
function bakery_morning_brief_day_label(string $date): string
{
    if (function_exists('bakery_manager_phone_day_label')) {
        return bakery_manager_phone_day_label($date);
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$dt) {
        return $date;
    }
    $es = function_exists('bakery_locale') && bakery_locale() === 'es';
    if (class_exists('IntlDateFormatter')) {
        $fmt = new IntlDateFormatter($es ? 'es_MX' : 'en_US', IntlDateFormatter::NONE, IntlDateFormatter::NONE, null, null, $es ? 'EEE d MMM' : 'EEE MMM d');
        $label = $fmt ? $fmt->format($dt) : false;
        if (is_string($label) && $label !== '') {
            return str_replace('.', '', $label);
        }
    }
    if ($es) {
        $days = ['lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
        $months = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        return $days[(int)$dt->format('N') - 1] . ' ' . $dt->format('j') . ' ' . $months[(int)$dt->format('n') - 1];
    }
    return $dt->format('D M j');
}

/**
 * @return array<string,mixed>
 */
function bakery_morning_brief_shell(string $date, string $yesterday): array
{
    return [
        'date' => $date,
        'yesterday' => $yesterday,
        'available' => false,
        'stops' => [
            'available' => false,
            'drivers' => [],
            'href' => bakery_morning_brief_base() . 'manager.php?date=' . rawurlencode($yesterday) . '&view=routes',
        ],
        'cash' => [
            'available' => false,
            'amount' => null,
            'recorded' => false,
            'label' => 'recorded',
            'source' => 'stops',
            'href' => bakery_morning_brief_base() . 'route_manager.php?date=' . rawurlencode($yesterday),
            'gaps' => [],
            'gaps_href' => bakery_morning_brief_base() . 'manager.php?date=' . rawurlencode($yesterday) . '&view=routes',
        ],
        'clock' => [
            'available' => false,
            'open_earlier' => [],
            'long_shifts' => [],
            'href' => bakery_morning_brief_base() . 'time_clock.php',
        ],
        'lapsed' => [
            'available' => false,
            'days' => BAKERY_MORNING_BRIEF_LAPSE_DAYS,
            'stores' => [],
            'count' => 0,
            'href' => bakery_morning_brief_base() . 'customers.php',
            'differs_from_account_health' => true,
        ],
        'bake' => [
            'available' => false,
            'state' => 'unavailable',
            'baked' => null,
            'ordered' => null,
            'href' => bakery_morning_brief_base() . 'production.php?date=' . rawurlencode($date),
        ],
    ];
}

/**
 * Yesterday's close, recorded cash, open and long punches, lapsed stores,
 * and today's bake. Writes nothing.
 *
 * @return array<string,mixed>
 */
function bakery_morning_brief(PDO $db, ?string $date = null): array
{
    // Screens never pass the page date. Tests may pin the operating day.
    $today = bakery_operating_today_date();
    if (is_string($date) && $date !== '') {
        $valid = bakery_operating_valid_date($date);
        if ($valid !== null) {
            $today = $valid;
        }
    }
    $date = $today;
    $yesterdayDt = DateTimeImmutable::createFromFormat('!Y-m-d', $date, bakery_operating_timezone());
    $yesterday = $yesterdayDt ? $yesterdayDt->modify('-1 day')->format('Y-m-d') : $date;
    $brief = bakery_morning_brief_shell($date, $yesterday);
    if (!function_exists('table_exists')) {
        return $brief;
    }
    try {
        $brief['stops'] = bakery_morning_brief_stops($db, $yesterday);
        $brief['cash'] = bakery_morning_brief_cash($db, $yesterday);
        $brief['clock'] = bakery_morning_brief_clock($db, $date);
        $brief['lapsed'] = bakery_morning_brief_lapsed($db, $date);
        $brief['bake'] = bakery_morning_brief_bake($db, $date);
        $brief['available'] = true;
    } catch (Throwable $e) {
        error_log('morning brief: ' . $e->getMessage());
    }
    return $brief;
}

/**
 * Closed means a recorded outcome: delivered, failed, or a confirm stamp.
 * A driver whose stops have no outcome is "nothing recorded", never 0 of N.
 *
 * @return array<string,mixed>
 */
function bakery_morning_brief_stops(PDO $db, string $yesterday): array
{
    $empty = bakery_morning_brief_shell($yesterday, $yesterday)['stops'];
    if (!table_exists($db, 'daily_order_assignments') || !table_exists($db, 'daily_orders') || !table_exists($db, 'customers')) {
        return $empty;
    }
    $origin = bakery_sfb_ops_origin_clause('c', $db);
    $hasConfirmed = function_exists('column_exists') && column_exists($db, 'daily_orders', 'delivery_confirmed_at');
    $confirmedSelect = $hasConfirmed ? 'do.delivery_confirmed_at' : 'NULL';
    $sql = "SELECT doa.driver_id, COALESCE(d.name, '') AS driver_name,
                   COALESCE(doa.delivery_status, 'pending') AS delivery_status,
                   {$confirmedSelect} AS delivery_confirmed_at
            FROM daily_order_assignments doa
            JOIN daily_orders do ON do.id = doa.daily_order_id AND do.order_date = doa.delivery_date
            JOIN customers c ON c.id = do.customer_id
            LEFT JOIN drivers d ON d.id = doa.driver_id
            WHERE doa.delivery_date = ?
              AND COALESCE(doa.delivery_status, 'pending') <> 'cancelled'
              {$origin}";
    $stmt = $db->prepare($sql);
    $stmt->execute([$yesterday]);
    $byDriver = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $driverId = (int)($row['driver_id'] ?? 0);
        if (!isset($byDriver[$driverId])) {
            $byDriver[$driverId] = [
                'driver_id' => $driverId,
                'name' => trim((string)($row['driver_name'] ?? '')),
                'stops' => 0,
                'closed' => 0,
                'not_recorded' => 0,
                'state' => 'nothing_recorded',
            ];
        }
        $name = trim((string)($row['driver_name'] ?? ''));
        if ($name !== '') {
            $byDriver[$driverId]['name'] = $name;
        }
        $byDriver[$driverId]['stops']++;
        if (bakery_morning_brief_stop_closed($row)) {
            $byDriver[$driverId]['closed']++;
        } else {
            $byDriver[$driverId]['not_recorded']++;
        }
    }
    $drivers = [];
    foreach ($byDriver as $driver) {
        if ((int)$driver['stops'] <= 0) {
            continue;
        }
        if ((int)$driver['closed'] <= 0) {
            $driver['state'] = 'nothing_recorded';
        } elseif ((int)$driver['closed'] >= (int)$driver['stops']) {
            $driver['state'] = 'closed';
        } else {
            $driver['state'] = 'partial';
        }
        if ($driver['name'] === '') {
            $driver['name'] = '#' . (int)$driver['driver_id'];
        }
        $drivers[] = $driver;
    }
    usort($drivers, static function (array $a, array $b): int {
        return strcasecmp((string)$a['name'], (string)$b['name']);
    });
    return [
        'available' => true,
        'drivers' => $drivers,
        'href' => bakery_morning_brief_base() . 'manager.php?date=' . rawurlencode($yesterday) . '&view=routes',
    ];
}

/**
 * @param array<string,mixed> $row
 */
function bakery_morning_brief_stop_closed(array $row): bool
{
    $status = strtolower(trim((string)($row['delivery_status'] ?? '')));
    if ($status === 'delivered' || $status === 'failed') {
        return true;
    }
    $confirmed = $row['delivery_confirmed_at'] ?? null;
    return $confirmed !== null && $confirmed !== '';
}

/**
 * Recorded COD cash only. Loop 06's bakery_money_day() wins when it exists.
 *
 * @return array<string,mixed>
 */
function bakery_morning_brief_cash(PDO $db, string $yesterday): array
{
    $cash = bakery_morning_brief_shell($yesterday, $yesterday)['cash'];
    $fromMoneyDay = bakery_morning_brief_cash_from_money_day($db, $yesterday);
    if ($fromMoneyDay !== null) {
        return $fromMoneyDay;
    }
    if (!table_exists($db, 'daily_orders') || !table_exists($db, 'customers')) {
        return $cash;
    }
    if (!function_exists('column_exists') || !column_exists($db, 'daily_orders', 'amount_collected')) {
        return $cash;
    }
    if (!function_exists('bakery_payment_terms_pan_dulce_collection_sql')) {
        require_once __DIR__ . '/payment_terms.php';
    }
    $origin = bakery_sfb_ops_origin_clause('c', $db);
    $paymentSql = function_exists('bakery_payment_terms_pan_dulce_collection_sql')
        ? bakery_payment_terms_pan_dulce_collection_sql($db)
        : "'cod'";
    $hasConfirmed = column_exists($db, 'daily_orders', 'delivery_confirmed_at');
    $confirmedSql = $hasConfirmed
        ? "(do.delivery_confirmed_at IS NOT NULL OR do.status IN ('delivered', 'invoiced'))"
        : "do.status IN ('delivered', 'invoiced')";
    $prepaidSql = bakery_morning_brief_prepaid_exclude_sql($db);
    $sql = "SELECT COALESCE(SUM(do.amount_collected), 0) AS cash_total,
                   COUNT(*) AS recorded_stops
            FROM daily_orders do
            JOIN customers c ON c.id = do.customer_id
            WHERE do.order_date = ?
              AND do.amount_collected IS NOT NULL
              AND {$confirmedSql}
              AND ({$paymentSql}) = 'cod'
              {$prepaidSql}
              {$origin}";
    $stmt = $db->prepare($sql);
    $stmt->execute([$yesterday]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $recordedStops = (int)($row['recorded_stops'] ?? 0);
    $cash['available'] = true;
    $cash['source'] = 'stops';
    $cash['label'] = 'recorded';
    $cash['recorded_stops'] = $recordedStops;
    if ($recordedStops <= 0) {
        $cash['recorded'] = false;
        $cash['amount'] = null;
        return $cash;
    }
    $cash['recorded'] = true;
    $cash['amount'] = round((float)($row['cash_total'] ?? 0), 2);
    return $cash;
}

/**
 * Square-paid stops are not COD cash unless a manager recorded an override.
 */
function bakery_morning_brief_prepaid_exclude_sql(PDO $db): string
{
    if (!function_exists('column_exists') || !column_exists($db, 'daily_orders', 'square_invoice_id')) {
        return '';
    }
    $prepaid = "(COALESCE(do.square_invoice_id, '') <> ''
        OR UPPER(COALESCE(do.square_status, '')) IN ('PAID', 'PARTIALLY_PAID')
        OR do.square_paid_at IS NOT NULL)";
    if (column_exists($db, 'daily_orders', 'cod_square_override_reason')) {
        return " AND NOT ({$prepaid} AND COALESCE(do.cod_square_override_reason, '') = '')";
    }
    return " AND NOT {$prepaid}";
}

/**
 * @return array<string,mixed>|null
 */
function bakery_morning_brief_cash_from_money_day(PDO $db, string $yesterday): ?array
{
    // TODO(loop 06): bakery_money_day() returns collected_recorded per driver.
    // The brief needs that recorded COD total for the day, under collected_recorded
    // (a day number, or the sum of each driver's collected_recorded).
    if (!function_exists('bakery_money_day')) {
        return null;
    }
    try {
        $money = bakery_money_day($db, $yesterday);
    } catch (Throwable $e) {
        error_log('morning brief money day: ' . $e->getMessage());
        return null;
    }
    if (!is_array($money)) {
        return null;
    }
    $amount = bakery_morning_brief_money_day_amount($money);
    if ($amount === null) {
        return null;
    }
    $cash = bakery_morning_brief_shell($yesterday, $yesterday)['cash'];
    $cash['available'] = true;
    $cash['source'] = 'money_day';
    $cash['label'] = 'recorded';
    $cash['recorded'] = true;
    $cash['amount'] = round($amount, 2);
    $cash['gaps'] = bakery_morning_brief_cash_gaps($money);
    return $cash;
}

/**
 * Drivers whose recorded cash yesterday is not reconciled: cash recorded and
 * nothing turned in, or a turn-in that differs by more than $1 (the money
 * day's own rule). Short or over, both need a look.
 *
 * @param array<string,mixed> $money
 * @return list<array{driver_name:string, recorded:float, turned_in:?float, gap:float}>
 */
function bakery_morning_brief_cash_gaps(array $money): array
{
    $gaps = [];
    foreach ((array)($money['drivers'] ?? []) as $driver) {
        if (!is_array($driver) || !isset($driver['collected_recorded']) || !is_numeric($driver['collected_recorded'])) {
            continue;
        }
        $recorded = round((float)$driver['collected_recorded'], 2);
        if ($recorded <= 0.0) {
            continue;
        }
        $turnedIn = isset($driver['turnin']['amount']) && is_numeric($driver['turnin']['amount'])
            ? round((float)$driver['turnin']['amount'], 2)
            : null;
        // The money day's rule: more than $1 apart is a real difference.
        $differs = $turnedIn === null ? true : (function_exists('bakery_money_day_variance_is_real')
            ? bakery_money_day_variance_is_real($recorded, $turnedIn)
            : abs(round($recorded - $turnedIn, 2)) > 1.0);
        if (!$differs) {
            continue;
        }
        $gaps[] = [
            'driver_name' => (string)($driver['driver_name'] ?? ''),
            'recorded' => $recorded,
            'turned_in' => $turnedIn,
            'gap' => round($recorded - (float)($turnedIn ?? 0.0), 2),
        ];
    }
    return $gaps;
}

/**
 * @param array<string,mixed> $money
 */
function bakery_morning_brief_money_day_amount(array $money): ?float
{
    if (isset($money['collected_recorded']) && is_numeric($money['collected_recorded'])) {
        return (float)$money['collected_recorded'];
    }
    $rows = $money['drivers'] ?? $money['by_driver'] ?? null;
    if (!is_array($rows)) {
        return null;
    }
    $sum = 0.0;
    $seen = false;
    foreach ($rows as $row) {
        if (!is_array($row) || !isset($row['collected_recorded']) || !is_numeric($row['collected_recorded'])) {
            continue;
        }
        $sum += (float)$row['collected_recorded'];
        $seen = true;
    }
    return $seen ? $sum : null;
}

/**
 * Open punches from earlier days, and shifts of LONG_SHIFT_HOURS or more.
 *
 * @return array<string,mixed>
 */
function bakery_morning_brief_clock(PDO $db, string $date): array
{
    $clock = bakery_morning_brief_shell($date, $date)['clock'];
    if (!table_exists($db, 'time_clock_punches') || !table_exists($db, 'users')) {
        return $clock;
    }
    $tz = bakery_operating_timezone();
    $dayStart = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
    if (!$dayStart) {
        return $clock;
    }
    $yesterdayStart = $dayStart->modify('-1 day')->format('Y-m-d') . ' 00:00:00';
    $stmt = $db->prepare(
        'SELECT p.user_id, p.clock_in_at, p.clock_out_at, u.display_name
         FROM time_clock_punches p
         JOIN users u ON u.id = p.user_id
         WHERE p.clock_out_at IS NULL
            OR p.clock_in_at >= ?
            OR p.clock_out_at >= ?
         ORDER BY p.clock_in_at ASC, u.display_name ASC'
    );
    $stmt->execute([$yesterdayStart, $yesterdayStart]);
    $now = bakery_operating_now();
    if ($date !== bakery_operating_today_date()) {
        // A pinned test day measures open punches at 8:00 that morning.
        $pinned = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
        if ($pinned) {
            $now = $pinned->setTime(8, 0);
        }
    }
    $openEarlier = [];
    $longShifts = [];
    $longSeconds = BAKERY_MORNING_BRIEF_LONG_SHIFT_HOURS * 3600;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = trim((string)($row['display_name'] ?? ''));
        if ($name === '') {
            $name = '#' . (int)($row['user_id'] ?? 0);
        }
        $inRaw = (string)($row['clock_in_at'] ?? '');
        $in = bakery_morning_brief_dt($inRaw, $tz);
        if (!$in) {
            continue;
        }
        $outRaw = $row['clock_out_at'] ?? null;
        $open = $outRaw === null || $outRaw === '';
        $end = $open ? $now : bakery_morning_brief_dt((string)$outRaw, $tz);
        if (!$end) {
            continue;
        }
        $seconds = max(0, $end->getTimestamp() - $in->getTimestamp());
        $hours = round($seconds / 3600, 1);
        $inDay = $in->format('Y-m-d');
        $inTs = strtotime($inRaw);
        $inOpDay = ($inTs !== false && function_exists('bakery_time_clock_operating_day'))
            ? bakery_time_clock_operating_day($inTs)
            : $inDay;
        if ($open && $inOpDay < $date) {
            $openEarlier[] = [
                'user_id' => (int)($row['user_id'] ?? 0),
                'name' => $name,
                'clock_in_at' => $inRaw,
                'hours' => $hours,
            ];
        }
        // Open punches stay in open_earlier only, even when they have already run long.
        if ($open) {
            continue;
        }
        $yesterday = $dayStart->modify('-1 day')->format('Y-m-d');
        $touchesYesterday = $inDay === $yesterday || $end->format('Y-m-d') === $yesterday;
        if ($seconds > $longSeconds && $touchesYesterday) {
            $longShifts[] = [
                'user_id' => (int)($row['user_id'] ?? 0),
                'name' => $name,
                'clock_in_at' => $inRaw,
                'clock_out_at' => (string)$outRaw,
                'hours' => $hours,
                'open' => false,
            ];
        }
    }
    return [
        'available' => true,
        'open_earlier' => $openEarlier,
        'long_shifts' => $longShifts,
        'href' => bakery_morning_brief_base() . 'time_clock.php',
    ];
}

/**
 * Active stores with a standing order and no confirmed delivery in N days.
 *
 * @return array<string,mixed>
 */
function bakery_morning_brief_lapsed(PDO $db, string $date): array
{
    $lapsed = bakery_morning_brief_shell($date, $date)['lapsed'];
    $lapsed['days'] = BAKERY_MORNING_BRIEF_LAPSE_DAYS;
    if (!table_exists($db, 'customers') || !table_exists($db, 'standing_orders') || !table_exists($db, 'daily_orders')) {
        return $lapsed;
    }
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $date, bakery_operating_timezone());
    if (!$end) {
        return $lapsed;
    }
    $since = $end->modify('-' . BAKERY_MORNING_BRIEF_LAPSE_DAYS . ' days')->format('Y-m-d');
    $origin = bakery_sfb_ops_origin_clause('c', $db);
    $archivedSql = (function_exists('column_exists') && column_exists($db, 'customers', 'archived_at'))
        ? ' AND c.archived_at IS NULL'
        : '';
    $hasConfirmed = function_exists('column_exists') && column_exists($db, 'daily_orders', 'delivery_confirmed_at');
    $confirmedSql = $hasConfirmed
        ? "(done.status IN ('delivered', 'invoiced') OR done.delivery_confirmed_at IS NOT NULL)"
        : "done.status IN ('delivered', 'invoiced')";
    $sql = "SELECT c.id, c.name
            FROM customers c
            WHERE c.is_active = 1
              {$archivedSql}
              {$origin}
              AND EXISTS (
                  SELECT 1 FROM standing_orders so
                  WHERE so.customer_id = c.id AND so.quantity > 0
              )
              AND NOT EXISTS (
                  SELECT 1 FROM daily_orders done
                  WHERE done.customer_id = c.id
                    AND done.order_date >= ?
                    AND done.order_date <= ?
                    AND {$confirmedSql}
              )
            ORDER BY c.name ASC, c.id ASC";
    $stmt = $db->prepare($sql);
    $stmt->execute([$since, $date]);
    $stores = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $stores[] = [
            'customer_id' => (int)($row['id'] ?? 0),
            'name' => (string)($row['name'] ?? ''),
        ];
    }
    return [
        'available' => true,
        'days' => BAKERY_MORNING_BRIEF_LAPSE_DAYS,
        'stores' => $stores,
        'count' => count($stores),
        'href' => bakery_morning_brief_base() . 'customers.php',
        'differs_from_account_health' => true,
    ];
}

/**
 * Today's baked vs ordered. Production is recorded only when a production
 * movement exists for the date.
 *
 * @return array<string,mixed>
 */
function bakery_morning_brief_bake(PDO $db, string $date): array
{
    $bake = bakery_morning_brief_shell($date, $date)['bake'];
    $bake['href'] = bakery_morning_brief_base() . 'production.php?date=' . rawurlencode($date);
    if (!table_exists($db, 'inventory_movements')) {
        return $bake;
    }
    $recordedStmt = $db->prepare(
        "SELECT 1 FROM inventory_movements WHERE delivery_date = ? AND movement_type = 'production' LIMIT 1"
    );
    $recordedStmt->execute([$date]);
    $bake['available'] = true;
    if ($recordedStmt->fetchColumn() === false) {
        $bake['state'] = 'not_recorded';
        $bake['baked'] = null;
        $bake['ordered'] = null;
        return $bake;
    }
    $baked = 0;
    if (table_exists($db, 'product_inventory_days')) {
        $bakedStmt = $db->prepare(
            'SELECT COALESCE(SUM(produced_quantity), 0) FROM product_inventory_days WHERE delivery_date = ?'
        );
        $bakedStmt->execute([$date]);
        $baked = (int)$bakedStmt->fetchColumn();
    }
    $bake['state'] = 'recorded';
    $bake['baked'] = $baked;
    $bake['ordered'] = bakery_morning_brief_ordered($db, $date);
    return $bake;
}

function bakery_morning_brief_ordered(PDO $db, string $date): ?int
{
    if (!table_exists($db, 'daily_orders') || !table_exists($db, 'daily_order_items') || !table_exists($db, 'customers')) {
        return null;
    }
    $origin = bakery_sfb_ops_origin_clause('c', $db);
    $goods = bakery_order_goods_only_sql($db, 'doi');
    // Same cancelled filter as bakery_operating_today: a skipped stop is cancelled.
    $skipSql = '';
    if (table_exists($db, 'daily_order_assignments')) {
        $skipSql = " AND NOT EXISTS (
            SELECT 1 FROM daily_order_assignments skip_doa
            WHERE skip_doa.daily_order_id = do.id
              AND skip_doa.delivery_date = do.order_date
              AND COALESCE(skip_doa.delivery_status, 'pending') = 'cancelled'
        )";
    }
    $sql = "SELECT COALESCE(SUM(doi.quantity), 0)
            FROM daily_order_items doi
            JOIN daily_orders do ON do.id = doi.daily_order_id
            JOIN customers c ON c.id = do.customer_id
            WHERE do.order_date = ?
              AND doi.quantity > 0
              {$skipSql}
              {$goods}
              {$origin}";
    $stmt = $db->prepare($sql);
    $stmt->execute([$date]);
    return (int)$stmt->fetchColumn();
}

function bakery_morning_brief_stops_text(array $driver): string
{
    $stops = (int)($driver['stops'] ?? 0);
    $closed = (int)($driver['closed'] ?? 0);
    if ($stops <= 0 || $closed <= 0) {
        return bakery_morning_brief_t('morning_brief.nothing_recorded');
    }
    return bakery_morning_brief_t('morning_brief.closed_of', [
        'closed' => (string)$closed,
        'stops' => (string)$stops,
    ]);
}

/**
 * False only when an administrator's focused mode (Production, Delivery) would
 * refuse this link (F04). Every other role, and Full mode, gets true.
 */
function bakery_morning_brief_link_ok(string $href): bool
{
    return !function_exists('bakery_admin_workspace_mode_allows_href')
        || bakery_admin_workspace_mode_allows_href($href);
}

/**
 * A brief row is a link when the viewer may open it, else a plain block.
 */
function bakery_morning_brief_row_tag(string $href): string
{
    return bakery_morning_brief_link_ok($href) ? 'a' : 'div';
}

function bakery_morning_brief_row_open(string $tag, string $class, string $attrs, string $href): string
{
    $h = 'bakery_morning_brief_h';
    return '<' . $tag . ' class="' . $h($class) . '" ' . $attrs
        . ($tag === 'a' ? ' href="' . $h($href) . '"' : '') . '>';
}

/**
 * @param array<string,mixed> $brief
 */
function bakery_morning_brief_html(array $brief, bool $includeCss = true): string
{
    $h = 'bakery_morning_brief_h';
    $html = '';
    if ($includeCss && function_exists('bakery_asset_href')) {
        $html .= '<link rel="stylesheet" href="' . $h(bakery_asset_href('css/manager_phone.css')) . '">';
    }
    $yesterday = (string)($brief['yesterday'] ?? '');
    $yesterdayLabel = bakery_morning_brief_day_label($yesterday);
    $html .= '<section class="morning-brief" data-morning-brief data-yesterday="' . $h($yesterday) . '">';
    $html .= '<h2 class="morning-brief__title">' . $h(bakery_morning_brief_t('morning_brief.title')) . '</h2>';
    $html .= '<p class="morning-brief__when">' . $h(bakery_morning_brief_t('morning_brief.yesterday', ['date' => $yesterdayLabel])) . '</p>';

    $stops = is_array($brief['stops'] ?? null) ? $brief['stops'] : [];
    $stopsTag = bakery_morning_brief_row_tag((string)($stops['href'] ?? '#'));
    $html .= bakery_morning_brief_row_open($stopsTag, 'morning-brief__row', 'data-brief-stops', (string)($stops['href'] ?? '#'));
    $html .= '<span>' . $h(bakery_morning_brief_t('morning_brief.stops')) . '</span>';
    $drivers = is_array($stops['drivers'] ?? null) ? $stops['drivers'] : [];
    if (empty($stops['available'])) {
        $html .= '<strong>' . $h(bakery_morning_brief_t('ux.manager.unavailable')) . '</strong>';
    } elseif ($drivers === []) {
        $html .= '<strong data-brief-nothing>' . $h(bakery_morning_brief_t('morning_brief.nothing_recorded')) . '</strong>';
    } else {
        $html .= '<ul class="morning-brief__list">';
        foreach ($drivers as $driver) {
            $state = (string)($driver['state'] ?? '');
            $html .= '<li data-driver-id="' . (int)($driver['driver_id'] ?? 0) . '" data-closed="' . (int)($driver['closed'] ?? 0)
                . '" data-stops="' . (int)($driver['stops'] ?? 0) . '" data-state="' . $h($state) . '">';
            $html .= '<span>' . $h((string)($driver['name'] ?? '')) . '</span> ';
            $html .= '<strong>' . $h(bakery_morning_brief_stops_text($driver)) . '</strong>';
            $html .= '</li>';
        }
        $html .= '</ul>';
    }
    $html .= '</' . $stopsTag . '>';

    $cash = is_array($brief['cash'] ?? null) ? $brief['cash'] : [];
    $cashLabel = (string)($cash['label'] ?? 'recorded');
    $cashTag = bakery_morning_brief_row_tag((string)($cash['href'] ?? '#'));
    $html .= bakery_morning_brief_row_open($cashTag, 'morning-brief__row', 'data-brief-cash data-cash-label="' . $h($cashLabel) . '"', (string)($cash['href'] ?? '#'));
    $html .= '<span>' . $h(bakery_morning_brief_t('morning_brief.cash')) . '</span>';
    if (empty($cash['available'])) {
        $html .= '<strong>' . $h(bakery_morning_brief_t('ux.manager.unavailable')) . '</strong>';
    } elseif (empty($cash['recorded']) || $cash['amount'] === null) {
        $html .= '<strong>' . $h(bakery_morning_brief_t('morning_brief.cash_not_recorded')) . '</strong>';
    } else {
        $amount = number_format((float)$cash['amount'], 2, '.', '');
        $html .= '<strong data-cash-amount="' . $h($amount) . '">'
            . $h(bakery_morning_brief_t('morning_brief.cash_recorded', ['amount' => $amount]))
            . '</strong>';
    }
    $html .= '</' . $cashTag . '>';
    $gaps = is_array($cash['gaps'] ?? null) ? $cash['gaps'] : [];
    if ($gaps !== []) {
        $bits = [];
        foreach ($gaps as $gap) {
            $recorded = number_format((float)$gap['recorded'], 2, '.', '');
            $bits[] = $gap['turned_in'] === null
                ? bakery_morning_brief_t('morning_brief.cash_gap_missing', ['driver' => (string)$gap['driver_name'], 'recorded' => $recorded])
                : bakery_morning_brief_t('morning_brief.cash_gap_differs', [
                    'driver' => (string)$gap['driver_name'],
                    'recorded' => $recorded,
                    'turned_in' => number_format((float)$gap['turned_in'], 2, '.', ''),
                ]);
        }
        $gapsTag = bakery_morning_brief_row_tag((string)($cash['gaps_href'] ?? '#'));
        $html .= bakery_morning_brief_row_open($gapsTag, 'morning-brief__row morning-brief__row--warn', 'data-brief-cash-gaps', (string)($cash['gaps_href'] ?? '#'));
        $html .= '<span>' . $h(bakery_morning_brief_t('morning_brief.cash_gaps')) . '</span>';
        $html .= '<strong>' . $h(implode('; ', $bits)) . '</strong>';
        $html .= '</' . $gapsTag . '>';
    }

    $clock = is_array($brief['clock'] ?? null) ? $brief['clock'] : [];
    $clockTag = bakery_morning_brief_row_tag((string)($clock['href'] ?? '#'));
    $html .= bakery_morning_brief_row_open($clockTag, 'morning-brief__row', 'data-brief-clock', (string)($clock['href'] ?? '#'));
    $html .= '<span>' . $h(bakery_morning_brief_t('morning_brief.clock')) . '</span>';
    if (empty($clock['available'])) {
        $html .= '<strong>' . $h(bakery_morning_brief_t('ux.manager.unavailable')) . '</strong>';
    } else {
        $open = is_array($clock['open_earlier'] ?? null) ? $clock['open_earlier'] : [];
        $long = is_array($clock['long_shifts'] ?? null) ? $clock['long_shifts'] : [];
        if ($open === [] && $long === []) {
            $html .= '<strong>' . $h(bakery_morning_brief_t('morning_brief.clock_clear')) . '</strong>';
        } else {
            $html .= '<ul class="morning-brief__list">';
            foreach ($open as $row) {
                $html .= '<li data-clock-open="' . $h((string)($row['name'] ?? '')) . '" data-hours="'
                    . $h((string)($row['hours'] ?? '')) . '">'
                    . $h(bakery_morning_brief_t('morning_brief.clock_open', [
                        'name' => (string)($row['name'] ?? ''),
                        'hours' => (string)($row['hours'] ?? ''),
                    ]))
                    . '</li>';
            }
            foreach ($long as $row) {
                $html .= '<li data-clock-long="' . $h((string)($row['name'] ?? '')) . '" data-hours="'
                    . $h((string)($row['hours'] ?? '')) . '">'
                    . $h(bakery_morning_brief_t('morning_brief.clock_long', [
                        'name' => (string)($row['name'] ?? ''),
                        'hours' => (string)($row['hours'] ?? ''),
                    ]))
                    . '</li>';
            }
            $html .= '</ul>';
        }
    }
    $html .= '</' . $clockTag . '>';

    $lapsed = is_array($brief['lapsed'] ?? null) ? $brief['lapsed'] : [];
    $html .= '<div class="morning-brief__row" data-brief-lapsed data-lapsed-count="' . (int)($lapsed['count'] ?? 0) . '">';
    $html .= '<span>' . $h(bakery_morning_brief_t('morning_brief.lapsed', ['days' => (string)($lapsed['days'] ?? BAKERY_MORNING_BRIEF_LAPSE_DAYS)])) . '</span>';
    $html .= '<p class="morning-brief__note">' . $h(bakery_morning_brief_t('morning_brief.lapsed_differs')) . '</p>';
    if (empty($lapsed['available'])) {
        $html .= '<strong>' . $h(bakery_morning_brief_t('ux.manager.unavailable')) . '</strong>';
    } elseif ((int)($lapsed['count'] ?? 0) <= 0) {
        $html .= '<strong>' . $h(bakery_morning_brief_t('morning_brief.lapsed_none')) . '</strong>';
    } else {
        $html .= '<strong>' . $h(bakery_morning_brief_t('morning_brief.lapsed_count', [
            'count' => (string)(int)$lapsed['count'],
        ])) . '</strong>';
        $html .= '<ul class="morning-brief__list">';
        $shown = 0;
        $stores = (array)($lapsed['stores'] ?? []);
        foreach ($stores as $store) {
            if ($shown >= 8) {
                break;
            }
            $href = bakery_morning_brief_base() . 'customer_record.php?customer_id=' . (int)($store['customer_id'] ?? 0);
            $html .= '<li data-lapsed-store="' . $h((string)($store['name'] ?? '')) . '">'
                . (bakery_morning_brief_link_ok($href)
                    ? '<a href="' . $h($href) . '">' . $h((string)($store['name'] ?? '')) . '</a>'
                    : $h((string)($store['name'] ?? '')))
                . '</li>';
            $shown++;
        }
        $more = count($stores) - $shown;
        if ($more > 0) {
            $html .= '<li data-lapsed-more="' . $more . '">'
                . $h(bakery_morning_brief_t('morning_brief.lapsed_more', ['count' => (string)$more]))
                . '</li>';
        }
        $html .= '</ul>';
    }
    $html .= '</div>';

    $bake = is_array($brief['bake'] ?? null) ? $brief['bake'] : [];
    $bakeTag = bakery_morning_brief_row_tag((string)($bake['href'] ?? '#'));
    $html .= bakery_morning_brief_row_open($bakeTag, 'morning-brief__row', 'data-brief-bake data-bake-state="' . $h((string)($bake['state'] ?? '')) . '"', (string)($bake['href'] ?? '#'));
    $html .= '<span>' . $h(bakery_morning_brief_t('morning_brief.bake')) . '</span>';
    if (($bake['state'] ?? '') === 'recorded') {
        $html .= '<strong data-baked="' . (int)($bake['baked'] ?? 0) . '" data-ordered="' . (int)($bake['ordered'] ?? 0) . '">'
            . $h(bakery_morning_brief_t('morning_brief.bake_counts', [
                'baked' => (string)(int)($bake['baked'] ?? 0),
                'ordered' => (string)(int)($bake['ordered'] ?? 0),
            ]))
            . '</strong>';
    } elseif (($bake['state'] ?? '') === 'not_recorded') {
        $html .= '<strong>' . $h(bakery_morning_brief_t('morning_brief.bake_not_recorded')) . '</strong>';
    } else {
        $html .= '<strong>' . $h(bakery_morning_brief_t('ux.manager.unavailable')) . '</strong>';
    }
    $html .= '</' . $bakeTag . '>';
    $html .= '</section>';
    return $html;
}

/**
 * Card `morning_brief` on the Today tab. Reads $ctx['morning_brief'] when a
 * test supplies it; otherwise loads the brief from $ctx['db'].
 *
 * @param array<string,mixed> $ctx
 * @param array<string,mixed> $v
 */
function bakery_morning_brief_card(array $ctx, array $v): void
{
    $brief = is_array($ctx['morning_brief'] ?? null) ? $ctx['morning_brief'] : null;
    if ($brief === null) {
        $db = $ctx['db'] ?? null;
        if ($db instanceof PDO) {
            $brief = bakery_morning_brief($db);
        }
    }
    if (!is_array($brief)) {
        return;
    }
    echo bakery_morning_brief_html($brief, false);
}

/**
 * One call for the Operations Dashboard. Managers and administrators only.
 */
function bakery_morning_brief_print(?PDO $db = null): void
{
    $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
    $role = (string)($user['role_slug'] ?? '');
    if (!in_array($role, ['administrator', 'manager'], true)) {
        return;
    }
    if (!$db instanceof PDO) {
        $db = ($GLOBALS['db'] ?? null) instanceof PDO ? $GLOBALS['db'] : null;
    }
    if (!$db instanceof PDO) {
        return;
    }
    echo bakery_morning_brief_html(bakery_morning_brief($db), true);
}
