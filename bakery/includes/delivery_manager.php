<?php
/**
 * Delivery Manager: what the routes did, what they should do, and what to change.
 *
 * One library for delivery_manager.php, scripts/delivery_manager_suggestions.php
 * and tests/run_delivery_manager_tests.php. Read docs/DELIVERY_MANAGER.md first.
 *
 * Time model: includes/route_load.php. A stop takes its learned service minutes
 * (or the manager override, or the default). A leg takes its learned drive
 * minutes once there are enough samples, else a straight line at the configured
 * speed, else the default. Manager knowledge (delivery_route_rules) adds time
 * windows, pins, precedence, driver locks and a route start point.
 *
 * Writes go through the existing writers only: bakery_standing_route_save,
 * bakery_standing_route_save_order, bakery_driver_reorder_remaining_stops and
 * bakery_driver_transfer_assignments. Dated beats standing: a standing change
 * reaches a route that is already built only when the manager asks for it, only
 * for later dates, and never moves a stop that is delivered, skipped or at the door.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/route_load.php';
require_once __DIR__ . '/standing_route_analysis.php';
require_once __DIR__ . '/driver_assignments.php';
require_once __DIR__ . '/photo_handler.php';
require_once __DIR__ . '/operating_today.php';
require_once __DIR__ . '/order_goods.php';

/* ------------------------------------------------------------------ */
/* Settings, parsing, access                                           */
/* ------------------------------------------------------------------ */

/**
 * Tuning for the suggestion engine. One place so the docs and tests read the same numbers.
 *
 * @return array<string, int|float>
 */
function bakery_dm_thresholds(): array
{
    return [
        'lookback_days' => 56,
        'min_saving_minutes' => 8,
        'min_saving_share' => 0.05,
        'move_net_minutes' => 15,
        'match_min_runs' => 3,
        'match_min_stops' => 3,
        'match_standing_below' => 0.70,
        'match_learned_at_least' => 0.75,
        'usual_share' => 0.70,
        'usual_min_visits' => 3,
        'late_grace_minutes' => 5,
        'late_share' => 0.50,
        'late_min_visits' => 3,
        'miss_window' => 4,
        'miss_count' => 3,
        'refresh_hours' => 6,
        'snooze_days' => 14,
        'today_min_saving' => 10,
        'route_budget_seconds' => 0.35,
        'refresh_budget_seconds' => 8.0,
        'not_started_grace_minutes' => 20,
        'usual_start_weekdays' => 4,
        'silent_minutes' => 45,
        'stop_limit_warning' => 15,
    ];
}

/** How many times the suggestion engine ran in this request. */
function bakery_dm_suggest_runs(): int
{
    return (int)($GLOBALS['bakery_dm_suggest_runs'] ?? 0);
}

/** @return list<string> */
function bakery_dm_views(): array
{
    return ['today', 'suggestions', 'routes', 'history', 'knowledge'];
}

function bakery_dm_parse_view(string $raw): string
{
    $raw = strtolower(trim($raw));
    return in_array($raw, bakery_dm_views(), true) ? $raw : 'today';
}

function bakery_dm_parse_date(string $raw, string $fallback): string
{
    $raw = trim($raw);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    return ($date && $date->format('Y-m-d') === $raw) ? $raw : $fallback;
}

/**
 * Weekday 1 (Monday) to 7 (Sunday). Legacy 0 is Sunday.
 *
 * @param mixed $raw
 */
function bakery_dm_parse_day($raw, int $fallback): int
{
    if (is_string($raw)) {
        $raw = trim($raw);
    }
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return $fallback;
    }
    $day = (int)$raw;
    if ($day === 0) {
        $day = 7;
    }
    return ($day >= 1 && $day <= 7) ? $day : $fallback;
}

/** @param mixed $raw */
function bakery_dm_parse_weeks($raw): int
{
    $weeks = is_numeric($raw) ? (int)$raw : 0;
    return in_array($weeks, [4, 8, 12], true) ? $weeks : 8;
}

function bakery_dm_day_of_date(string $date): int
{
    return (int)(new DateTimeImmutable($date))->format('N');
}

function bakery_dm_access_status(?array $user): int
{
    if ($user === null) {
        return 302;
    }
    $role = strtolower(trim((string)($user['role_slug'] ?? '')));
    return ($role === 'administrator' || $role === 'manager') ? 200 : 403;
}

/** @param array<string, mixed> $params */
function bakery_dm_href(array $params): string
{
    $base = defined('BASE_URL') ? (string)BASE_URL : '';
    $clean = [];
    foreach ($params as $key => $value) {
        if ($value === null || $value === '' || $value === false) {
            continue;
        }
        $clean[(string)$key] = $value;
    }
    if (($clean['view'] ?? '') === 'today') {
        unset($clean['view']);
    }
    $query = http_build_query($clean);
    return $base . 'delivery_manager.php' . ($query === '' ? '' : '?' . $query);
}

/**
 * Minutes from midnight for "HH:MM[:SS]" or "Y-m-d HH:MM:SS". Null when empty.
 *
 * @param mixed $value
 */
function bakery_dm_clock_to_minutes($value): ?int
{
    $value = trim((string)$value);
    if ($value === '' || $value === '0000-00-00 00:00:00') {
        return null;
    }
    if (preg_match('/(\d{1,2}):(\d{2})(?::\d{2})?$/', $value, $match) !== 1) {
        return null;
    }
    $hour = (int)$match[1];
    $minute = (int)$match[2];
    if ($hour > 23 || $minute > 59) {
        return null;
    }
    return $hour * 60 + $minute;
}

function bakery_dm_format_clock(?int $minutes): string
{
    return $minutes === null ? '' : bakery_route_load_format_clock($minutes);
}

/** "1 h 25 min" / "40 min". */
function bakery_dm_format_duration(?int $minutes): string
{
    if ($minutes === null) {
        return '';
    }
    $minutes = max(0, $minutes);
    $hours = intdiv($minutes, 60);
    $rest = $minutes % 60;
    if ($hours === 0) {
        return bakery_t('delivery_manager.duration_min', ['min' => $rest]);
    }
    return bakery_t('delivery_manager.duration_h_min', ['h' => $hours, 'min' => $rest]);
}

function bakery_dm_day_name(int $day, bool $short = false): string
{
    $names = function_exists('bakery_day_names') ? bakery_day_names($short) : [];
    return (string)($names[$day] ?? (string)$day);
}

/** Day name inside a sentence. Spanish writes weekdays in lowercase there ('la ruta del martes'). */
function bakery_dm_day_word(int $day): string
{
    $name = bakery_dm_day_name($day);
    if (function_exists('bakery_locale') && bakery_locale() === 'es') {
        return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    }
    return $name;
}

/* ------------------------------------------------------------------ */
/* Loaders                                                             */
/* ------------------------------------------------------------------ */

/** @return array<string, bool> */
function bakery_dm_ready(PDO $db): array
{
    $has = static function (string $table) use ($db): bool {
        return function_exists('table_exists') && table_exists($db, $table);
    };
    return [
        'rules' => $has('delivery_route_rules'),
        'suggestions' => $has('delivery_route_suggestions'),
        'changes' => $has('delivery_route_changes'),
        'refreshes' => $has('delivery_route_refreshes'),
        'standing' => $has('standing_routes'),
        'assignments' => $has('daily_order_assignments') && $has('daily_orders'),
        'photos' => $has('driver_photos'),
    ];
}

function bakery_dm_origin(PDO $db): string
{
    return function_exists('bakery_sfb_ops_origin_clause') ? bakery_sfb_ops_origin_clause('c', $db) : '';
}

/** @return array<int, string> drivers that can take routes (not archived), id => name */
function bakery_dm_active_drivers(PDO $db): array
{
    $out = [];
    if (!function_exists('bakery_get_drivers')) {
        return $out;
    }
    foreach (bakery_get_drivers($db) as $row) {
        $out[(int)$row['id']] = (string)$row['name'];
    }
    return $out;
}

/** @return array<int, string> every driver, archived included, id => name */
function bakery_dm_all_driver_names(PDO $db): array
{
    if (!table_exists($db, 'drivers')) {
        return [];
    }
    $out = [];
    foreach ($db->query('SELECT id, name FROM drivers ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['id']] = (string)$row['name'];
    }
    return $out;
}

/**
 * @return array<int, array{id:int,name:string,zone:string,lat:?float,lng:?float,by:?int,after:?int,active:bool}>
 */
function bakery_dm_customers(PDO $db): array
{
    if (!table_exists($db, 'customers')) {
        return [];
    }
    $origin = bakery_dm_origin($db);
    $active = column_exists($db, 'customers', 'is_active') ? 'c.is_active' : '1';
    $rows = $db->query(
        "SELECT c.id, c.name, COALESCE(c.zone, '') AS zone, c.latitude, c.longitude,
                c.deliver_by, c.deliver_after, {$active} AS is_active
         FROM customers c
         WHERE 1=1 {$origin}
         ORDER BY c.name, c.id"
    )->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) {
        $out[(int)$row['id']] = bakery_dm_customer_row($row);
    }
    return $out;
}

/**
 * @param array<string, mixed> $row
 * @return array{id:int,name:string,zone:string,lat:?float,lng:?float,by:?int,after:?int,active:bool}
 */
function bakery_dm_customer_row(array $row): array
{
    $coord = static function ($value): ?float {
        if ($value === null || $value === '') {
            return null;
        }
        return (float)$value;
    };
    $lat = $coord($row['latitude'] ?? null);
    $lng = $coord($row['longitude'] ?? null);
    if ($lat !== null && $lng !== null && abs($lat) < 0.000001 && abs($lng) < 0.000001) {
        $lat = null;
        $lng = null;
    }
    return [
        'id' => (int)($row['id'] ?? 0),
        'name' => (string)($row['name'] ?? ''),
        'zone' => (string)($row['zone'] ?? ''),
        'lat' => $lat,
        'lng' => $lng,
        'by' => bakery_route_deliver_by_minutes($row['deliver_by'] ?? null),
        'after' => bakery_route_deliver_by_minutes($row['deliver_after'] ?? null),
        'active' => (int)($row['is_active'] ?? 1) === 1,
    ];
}

/**
 * Standing routes in stop order.
 *
 * @return array{routes: array<int, array<int, list<int>>>, by_customer: array<int, array<int, int>>}
 *         routes[day][driver] = customer ids in order; by_customer[day][customer] = driver
 */
function bakery_dm_standing_routes(PDO $db): array
{
    $routes = [];
    $byCustomer = [];
    if (!table_exists($db, 'standing_routes')) {
        return ['routes' => $routes, 'by_customer' => $byCustomer];
    }
    $origin = bakery_dm_origin($db);
    $order = column_exists($db, 'standing_routes', 'route_order') ? 'COALESCE(sr.route_order, 2147483647), ' : '';
    $rows = $db->query(
        "SELECT sr.day_of_week, sr.driver_id, sr.customer_id
         FROM standing_routes sr
         JOIN customers c ON c.id = sr.customer_id
         WHERE 1=1 {$origin}
         ORDER BY sr.day_of_week, sr.driver_id, {$order}sr.id"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $day = (int)$row['day_of_week'];
        if ($day === 0) {
            $day = 7;
        }
        $customerId = (int)$row['customer_id'];
        $driverId = (int)$row['driver_id'];
        if ($day < 1 || $day > 7 || isset($byCustomer[$day][$customerId])) {
            continue;
        }
        $byCustomer[$day][$customerId] = $driverId;
        $routes[$day][$driverId][] = $customerId;
    }
    return ['routes' => $routes, 'by_customer' => $byCustomer];
}

/** @return array<int, array<int, int>> customer => weekday => standing units */
function bakery_dm_standing_order_days(PDO $db): array
{
    if (!table_exists($db, 'standing_orders')) {
        return [];
    }
    $origin = bakery_dm_origin($db);
    $rows = $db->query(
        "SELECT so.customer_id, so.day_of_week, SUM(so.quantity) AS units
         FROM standing_orders so
         JOIN customers c ON c.id = so.customer_id
         WHERE so.quantity > 0 {$origin}
         GROUP BY so.customer_id, so.day_of_week"
    )->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) {
        $day = (int)$row['day_of_week'];
        if ($day === 0) {
            $day = 7;
        }
        $customerId = (int)$row['customer_id'];
        $out[$customerId][$day] = ($out[$customerId][$day] ?? 0) + (int)$row['units'];
    }
    return $out;
}

/* ------------------------------------------------------------------ */
/* Manager knowledge (rules)                                           */
/* ------------------------------------------------------------------ */

/**
 * Rule type => fields it needs. customer, driver, other (a second store),
 * time, note, place (latitude and longitude).
 *
 * @return array<string, list<string>>
 */
function bakery_dm_rule_types(): array
{
    return [
        'pin_first' => ['customer'],
        'pin_last' => ['customer'],
        'arrive_by' => ['customer', 'time'],
        'arrive_after' => ['customer', 'time'],
        'keep_driver' => ['customer', 'driver'],
        'avoid_driver' => ['customer', 'driver'],
        'visit_before' => ['customer', 'other'],
        'lock_order' => ['driver'],
        'note' => ['customer', 'note'],
        'route_start' => ['place'],
    ];
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function bakery_dm_rule_normalize(array $row): array
{
    $day = $row['day_of_week'] ?? null;
    $day = ($day === null || $day === '') ? null : (int)$day;
    if ($day === 0) {
        $day = 7;
    }
    $coord = static function ($value): ?float {
        return ($value === null || $value === '') ? null : (float)$value;
    };
    return [
        'id' => (int)($row['id'] ?? 0),
        'type' => (string)($row['rule_type'] ?? ''),
        'customer_id' => (int)($row['customer_id'] ?? 0),
        'driver_id' => (int)($row['driver_id'] ?? 0),
        'day' => $day,
        'other_customer_id' => (int)($row['other_customer_id'] ?? 0),
        'time' => bakery_dm_clock_to_minutes($row['time_value'] ?? null),
        'lat' => $coord($row['latitude'] ?? null),
        'lng' => $coord($row['longitude'] ?? null),
        'note' => (string)($row['note'] ?? ''),
        'active' => (int)($row['is_active'] ?? 1) === 1,
        'created_at' => (string)($row['created_at'] ?? ''),
    ];
}

/** @return list<array<string, mixed>> */
function bakery_dm_rules_load(PDO $db, bool $includeInactive = false): array
{
    if (!table_exists($db, 'delivery_route_rules')) {
        return [];
    }
    $sql = 'SELECT * FROM delivery_route_rules' . ($includeInactive ? '' : ' WHERE is_active = 1') . ' ORDER BY id';
    $out = [];
    foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = bakery_dm_rule_normalize($row);
    }
    return $out;
}

/** @param array<string, mixed> $rule */
function bakery_dm_rule_applies(array $rule, int $day): bool
{
    return $rule['day'] === null || (int)$rule['day'] === $day;
}

/**
 * Create one rule from the Knowledge form. Returns the new id.
 *
 * @param array<string, mixed> $input
 */
function bakery_dm_rule_save(PDO $db, array $input, ?int $userId): int
{
    bakery_require_role(['administrator', 'manager']);
    if (!table_exists($db, 'delivery_route_rules')) {
        throw new RuntimeException(bakery_t('delivery_manager.error.rules_unavailable'));
    }
    $type = trim((string)($input['rule_type'] ?? ''));
    $types = bakery_dm_rule_types();
    if (!isset($types[$type])) {
        throw new InvalidArgumentException(bakery_t('delivery_manager.error.rule_type'));
    }
    $needs = $types[$type];
    $customerId = (int)($input['customer_id'] ?? 0);
    $driverId = (int)($input['driver_id'] ?? 0);
    $otherId = (int)($input['other_customer_id'] ?? 0);
    $dayRaw = $input['day_of_week'] ?? '';
    $day = ($dayRaw === '' || $dayRaw === null) ? null : bakery_dm_parse_day($dayRaw, 0);
    if ($day === 0) {
        $day = null;
    }
    $note = trim((string)($input['note'] ?? ''));
    if (function_exists('mb_substr')) {
        $note = mb_substr($note, 0, 500);
    } else {
        $note = substr($note, 0, 500);
    }
    $time = null;
    $lat = null;
    $lng = null;

    $customerExists = static function (int $id) use ($db): bool {
        if ($id <= 0) {
            return false;
        }
        $stmt = $db->prepare('SELECT 1 FROM customers WHERE id = ?');
        $stmt->execute([$id]);
        return (bool)$stmt->fetchColumn();
    };

    if (in_array('customer', $needs, true)) {
        if (!$customerExists($customerId)) {
            throw new InvalidArgumentException(bakery_t('delivery_manager.error.rule_store'));
        }
    } else {
        $customerId = 0;
    }
    if (in_array('driver', $needs, true)) {
        $driver = $driverId > 0 ? bakery_get_driver_by_id($db, $driverId) : null;
        if (!$driver || (int)($driver['archived'] ?? 0) === 1) {
            throw new InvalidArgumentException(bakery_t('delivery_manager.error.rule_driver'));
        }
    } else {
        $driverId = 0;
    }
    if (in_array('other', $needs, true)) {
        if (!$customerExists($otherId) || $otherId === $customerId) {
            throw new InvalidArgumentException(bakery_t('delivery_manager.error.rule_other'));
        }
        foreach (bakery_dm_rules_load($db) as $rule) {
            if ($rule['type'] === 'visit_before'
                && $rule['customer_id'] === $otherId
                && $rule['other_customer_id'] === $customerId
            ) {
                throw new InvalidArgumentException(bakery_t('delivery_manager.error.rule_cycle'));
            }
        }
    } else {
        $otherId = 0;
    }
    if (in_array('time', $needs, true)) {
        $time = bakery_route_load_normalize_time((string)($input['time_value'] ?? ''), '');
        if ($time === '') {
            throw new InvalidArgumentException(bakery_t('delivery_manager.error.rule_time'));
        }
    }
    if (in_array('note', $needs, true) && $note === '') {
        throw new InvalidArgumentException(bakery_t('delivery_manager.error.rule_note'));
    }
    if (in_array('place', $needs, true)) {
        $latRaw = trim((string)($input['latitude'] ?? ''));
        $lngRaw = trim((string)($input['longitude'] ?? ''));
        if (!is_numeric($latRaw) || !is_numeric($lngRaw)) {
            throw new InvalidArgumentException(bakery_t('delivery_manager.error.rule_place'));
        }
        $lat = (float)$latRaw;
        $lng = (float)$lngRaw;
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || (abs($lat) < 0.000001 && abs($lng) < 0.000001)) {
            throw new InvalidArgumentException(bakery_t('delivery_manager.error.rule_place'));
        }
        $day = null;
    }

    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        if ($type === 'route_start') {
            $db->prepare("UPDATE delivery_route_rules SET is_active = 0 WHERE rule_type = 'route_start' AND is_active = 1")
                ->execute();
        }
        $db->prepare(
            'INSERT INTO delivery_route_rules
                (rule_type, customer_id, driver_id, day_of_week, other_customer_id, time_value,
                 latitude, longitude, note, is_active, created_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)'
        )->execute([
            $type,
            $customerId > 0 ? $customerId : null,
            $driverId > 0 ? $driverId : null,
            $day,
            $otherId > 0 ? $otherId : null,
            $time,
            $lat,
            $lng,
            $note === '' ? null : $note,
            $userId,
        ]);
        $id = (int)$db->lastInsertId();
        $rule = bakery_dm_rule_normalize([
            'id' => $id,
            'rule_type' => $type,
            'customer_id' => $customerId,
            'driver_id' => $driverId,
            'day_of_week' => $day,
            'other_customer_id' => $otherId,
            'time_value' => $time,
            'latitude' => $lat,
            'longitude' => $lng,
            'note' => $note,
        ]);
        bakery_dm_log_change($db, [
            'change_kind' => 'rule_add',
            'day_of_week' => $day,
            'driver_id' => $driverId > 0 ? $driverId : null,
            'customer_id' => $customerId > 0 ? $customerId : null,
            'summary' => bakery_dm_rule_label($rule, bakery_dm_names_for_rule($db, $rule), bakery_dm_all_driver_names($db)),
            'user_id' => $userId,
        ]);
        if ($own) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return $id;
}

function bakery_dm_rule_remove(PDO $db, int $ruleId, ?int $userId): void
{
    bakery_require_role(['administrator', 'manager']);
    if (!table_exists($db, 'delivery_route_rules')) {
        throw new RuntimeException(bakery_t('delivery_manager.error.rules_unavailable'));
    }
    $stmt = $db->prepare('SELECT * FROM delivery_route_rules WHERE id = ? AND is_active = 1');
    $stmt->execute([$ruleId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException(bakery_t('delivery_manager.error.rule_missing'));
    }
    $rule = bakery_dm_rule_normalize($row);
    $db->prepare('UPDATE delivery_route_rules SET is_active = 0 WHERE id = ?')->execute([$ruleId]);
    bakery_dm_log_change($db, [
        'change_kind' => 'rule_remove',
        'day_of_week' => $rule['day'],
        'driver_id' => $rule['driver_id'] > 0 ? $rule['driver_id'] : null,
        'customer_id' => $rule['customer_id'] > 0 ? $rule['customer_id'] : null,
        'summary' => bakery_dm_rule_label($rule, bakery_dm_names_for_rule($db, $rule), bakery_dm_all_driver_names($db)),
        'user_id' => $userId,
    ]);
}

/**
 * @param array<string, mixed> $rule
 * @return array<int, string>
 */
function bakery_dm_names_for_rule(PDO $db, array $rule): array
{
    $ids = array_values(array_filter([(int)$rule['customer_id'], (int)$rule['other_customer_id']]));
    if ($ids === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT id, name FROM customers WHERE id IN ($placeholders)");
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['id']] = (string)$row['name'];
    }
    return $out;
}

/**
 * One plain sentence per rule, in the viewer's language.
 *
 * @param array<string, mixed> $rule
 * @param array<int, string> $customerNames
 * @param array<int, string> $driverNames
 */
function bakery_dm_rule_label(array $rule, array $customerNames, array $driverNames): string
{
    $store = $customerNames[(int)$rule['customer_id']] ?? ('#' . (int)$rule['customer_id']);
    $other = $customerNames[(int)$rule['other_customer_id']] ?? ('#' . (int)$rule['other_customer_id']);
    $driver = $driverNames[(int)$rule['driver_id']] ?? ('#' . (int)$rule['driver_id']);
    $params = [
        'store' => $store,
        'other' => $other,
        'driver' => $driver,
        'time' => bakery_dm_format_clock($rule['time']),
        'note' => (string)$rule['note'],
        'place' => ($rule['lat'] !== null && $rule['lng'] !== null)
            ? sprintf('%.5f, %.5f', (float)$rule['lat'], (float)$rule['lng'])
            : '',
    ];
    $text = bakery_t('delivery_manager.rule.' . (string)$rule['type'], $params);
    if ((string)$rule['type'] === 'route_start') {
        return $text;
    }
    $when = $rule['day'] === null
        ? bakery_t('delivery_manager.rule.day_every')
        : bakery_t('delivery_manager.rule.day_only', ['day' => bakery_dm_day_word((int)$rule['day'])]);
    return $text . ' · ' . $when;
}

/* ------------------------------------------------------------------ */
/* Time model                                                          */
/* ------------------------------------------------------------------ */

/**
 * @param list<array<string, mixed>>|null $rules
 * @return array<string, mixed>
 */
function bakery_dm_model(PDO $db, ?array $rules = null): array
{
    return bakery_dm_model_build([
        'settings' => bakery_route_load_settings($db),
        'overrides' => bakery_route_load_overrides($db),
        'service_stats' => bakery_route_load_service_stat_map($db),
        'drive_stats' => bakery_route_load_drive_stat_map($db),
        'customers' => bakery_dm_customers($db),
        'rules' => $rules ?? bakery_dm_rules_load($db),
    ]);
}

/**
 * Build a model from plain arrays (tests and the page use the same shape).
 *
 * @param array<string, mixed> $parts
 * @return array<string, mixed>
 */
function bakery_dm_model_build(array $parts): array
{
    $settings = array_merge(bakery_route_load_defaults(), (array)($parts['settings'] ?? []));
    $rules = array_values((array)($parts['rules'] ?? []));
    $depot = null;
    foreach ($rules as $rule) {
        if (($rule['type'] ?? '') === 'route_start' && ($rule['lat'] ?? null) !== null && ($rule['lng'] ?? null) !== null) {
            $depot = ['lat' => (float)$rule['lat'], 'lng' => (float)$rule['lng']];
        }
    }
    return [
        'settings' => $settings,
        'overrides' => (array)($parts['overrides'] ?? []),
        'service_stats' => (array)($parts['service_stats'] ?? []),
        'drive_stats' => (array)($parts['drive_stats'] ?? []),
        'customers' => (array)($parts['customers'] ?? []),
        'rules' => $rules,
        'depot' => $depot,
    ];
}

/** @param array<string, mixed> $model */
function bakery_dm_service_minutes(array $model, int $customerId): int
{
    $stat = $model['service_stats'][$customerId] ?? null;
    $override = array_key_exists($customerId, $model['overrides']) ? (int)$model['overrides'][$customerId] : null;
    $choice = bakery_route_load_stored_service(
        is_array($stat) ? $stat : null,
        $override,
        (int)$model['settings']['default_service_minutes'],
        (int)$model['settings']['min_service_samples']
    );
    return max(0, (int)$choice['minutes']);
}

/**
 * Drive minutes for one leg. From 0 means from the route start point.
 *
 * @param array<string, mixed> $model
 * @return array{minutes:int, source:string}
 */
function bakery_dm_drive(array $model, int $fromId, int $toId): array
{
    if ($fromId === $toId) {
        return ['minutes' => 0, 'source' => 'same'];
    }
    $settings = $model['settings'];
    $mph = (float)$settings['drive_speed_mph'];
    $to = $model['customers'][$toId] ?? null;
    if ($fromId === 0) {
        if ($model['depot'] === null) {
            return ['minutes' => 0, 'source' => 'first'];
        }
        $minutes = bakery_route_load_haversine_minutes(
            (float)$model['depot']['lat'],
            (float)$model['depot']['lng'],
            is_array($to) ? $to['lat'] : null,
            is_array($to) ? $to['lng'] : null,
            $mph
        );
        if ($minutes === null) {
            return ['minutes' => (int)$settings['default_drive_minutes'], 'source' => 'default'];
        }
        return ['minutes' => $minutes, 'source' => 'distance'];
    }
    $from = $model['customers'][$fromId] ?? null;
    $straight = bakery_route_load_haversine_minutes(
        is_array($from) ? $from['lat'] : null,
        is_array($from) ? $from['lng'] : null,
        is_array($to) ? $to['lat'] : null,
        is_array($to) ? $to['lng'] : null,
        $mph
    );
    $stat = $model['drive_stats'][$fromId . ':' . $toId] ?? null;
    $choice = bakery_route_load_stored_drive(
        is_array($stat) ? $stat : null,
        (int)$settings['min_drive_samples'],
        $straight,
        (int)$settings['default_drive_minutes']
    );
    return ['minutes' => (int)$choice['minutes'], 'source' => (string)$choice['source']];
}

/**
 * Leg and stop minutes for a set of stores, start point included as 0.
 *
 * @param array<string, mixed> $model
 * @param list<int> $customerIds
 * @return array{drive: array<int, array<int, int>>, source: array<int, array<int, string>>, service: array<int, int>, default_drive:int}
 */
function bakery_dm_matrix(array $model, array $customerIds): array
{
    $ids = array_values(array_unique(array_map('intval', $customerIds)));
    $drive = [];
    $source = [];
    $service = [];
    foreach ($ids as $to) {
        $service[$to] = bakery_dm_service_minutes($model, $to);
        $leg = bakery_dm_drive($model, 0, $to);
        $drive[0][$to] = $leg['minutes'];
        $source[0][$to] = $leg['source'];
    }
    foreach ($ids as $from) {
        foreach ($ids as $to) {
            if ($from === $to) {
                continue;
            }
            $leg = bakery_dm_drive($model, $from, $to);
            $drive[$from][$to] = $leg['minutes'];
            $source[$from][$to] = $leg['source'];
        }
    }
    return [
        'drive' => $drive,
        'source' => $source,
        'service' => $service,
        'default_drive' => (int)$model['settings']['default_drive_minutes'],
        'default_service' => (int)$model['settings']['default_service_minutes'],
    ];
}

/**
 * Arrive-by and arrive-after minutes for stores on one weekday. The tighter of
 * the customer record and the manager's rules wins.
 *
 * @param array<string, mixed> $model
 * @param list<int> $customerIds
 * @return array{by: array<int, int>, after: array<int, int>}
 */
function bakery_dm_windows(array $model, array $customerIds, int $day): array
{
    $set = array_flip(array_map('intval', $customerIds));
    $by = [];
    $after = [];
    foreach (array_keys($set) as $customerId) {
        $customer = $model['customers'][$customerId] ?? null;
        if (!is_array($customer)) {
            continue;
        }
        if ($customer['by'] !== null) {
            $by[$customerId] = (int)$customer['by'];
        }
        if ($customer['after'] !== null) {
            $after[$customerId] = (int)$customer['after'];
        }
    }
    foreach ($model['rules'] as $rule) {
        $customerId = (int)($rule['customer_id'] ?? 0);
        if (!isset($set[$customerId]) || $rule['time'] === null || !bakery_dm_rule_applies($rule, $day)) {
            continue;
        }
        if ($rule['type'] === 'arrive_by') {
            $by[$customerId] = isset($by[$customerId]) ? min($by[$customerId], (int)$rule['time']) : (int)$rule['time'];
        } elseif ($rule['type'] === 'arrive_after') {
            $after[$customerId] = isset($after[$customerId]) ? max($after[$customerId], (int)$rule['time']) : (int)$rule['time'];
        }
    }
    return ['by' => $by, 'after' => $after];
}

/**
 * Order rules for one driver's route on one weekday.
 *
 * @param array<string, mixed> $model
 * @param list<int> $customerIds
 * @return array{locked:bool, first: array<int, bool>, last: array<int, bool>, before: list<array{0:int,1:int}>}
 */
function bakery_dm_constraints(array $model, int $driverId, int $day, array $customerIds): array
{
    $set = array_flip(array_map('intval', $customerIds));
    $out = ['locked' => false, 'first' => [], 'last' => [], 'before' => []];
    foreach ($model['rules'] as $rule) {
        if (!bakery_dm_rule_applies($rule, $day)) {
            continue;
        }
        $customerId = (int)($rule['customer_id'] ?? 0);
        switch ((string)$rule['type']) {
            case 'lock_order':
                if ((int)$rule['driver_id'] === $driverId) {
                    $out['locked'] = true;
                }
                break;
            case 'pin_first':
                if (isset($set[$customerId])) {
                    $out['first'][$customerId] = true;
                    unset($out['last'][$customerId]);
                }
                break;
            case 'pin_last':
                if (isset($set[$customerId]) && !isset($out['first'][$customerId])) {
                    $out['last'][$customerId] = true;
                }
                break;
            case 'visit_before':
                $other = (int)$rule['other_customer_id'];
                if (isset($set[$customerId], $set[$other]) && $customerId !== $other) {
                    $out['before'][] = [$customerId, $other];
                }
                break;
        }
    }
    return $out;
}

/**
 * Keep and avoid rules for one store on one weekday.
 *
 * @param array<string, mixed> $model
 * @return array{keep: ?int, avoid: list<int>}
 */
function bakery_dm_driver_rules(array $model, int $customerId, int $day): array
{
    $keep = null;
    $avoid = [];
    foreach ($model['rules'] as $rule) {
        if ((int)($rule['customer_id'] ?? 0) !== $customerId || !bakery_dm_rule_applies($rule, $day)) {
            continue;
        }
        if ($rule['type'] === 'keep_driver' && (int)$rule['driver_id'] > 0) {
            $keep = (int)$rule['driver_id'];
        } elseif ($rule['type'] === 'avoid_driver' && (int)$rule['driver_id'] > 0) {
            $avoid[] = (int)$rule['driver_id'];
        }
    }
    return ['keep' => $keep, 'avoid' => array_values(array_unique($avoid))];
}

/**
 * Walk a route in order: drive, wait for an arrive-after window, serve.
 *
 * @param array<string, mixed> $matrix
 * @param list<int> $order
 * @param array{by: array<int, int>, after: array<int, int>} $windows
 * @return array<string, mixed>
 */
function bakery_dm_simulate(array $matrix, array $order, int $start, array $windows): array
{
    $clock = $start;
    $previous = 0;
    $drive = 0;
    $service = 0;
    $wait = 0;
    $late = 0;
    $lateMinutes = 0;
    $stops = [];
    $defaultDrive = (int)($matrix['default_drive'] ?? 15);
    $defaultService = (int)($matrix['default_service'] ?? 20);
    foreach ($order as $customerId) {
        $customerId = (int)$customerId;
        $leg = (int)($matrix['drive'][$previous][$customerId] ?? ($previous === 0 ? 0 : $defaultDrive));
        $clock += $leg;
        $drive += $leg;
        $waited = 0;
        if (isset($windows['after'][$customerId]) && $clock < $windows['after'][$customerId]) {
            $waited = $windows['after'][$customerId] - $clock;
            $clock += $waited;
            $wait += $waited;
        }
        $arrive = $clock;
        $lateBy = 0;
        if (isset($windows['by'][$customerId]) && $arrive > $windows['by'][$customerId]) {
            $lateBy = $arrive - $windows['by'][$customerId];
            $late++;
            $lateMinutes += $lateBy;
        }
        $serve = (int)($matrix['service'][$customerId] ?? $defaultService);
        $clock += $serve;
        $service += $serve;
        $stops[] = [
            'customer_id' => $customerId,
            'drive' => $leg,
            'wait' => $waited,
            'arrive' => $arrive,
            'service' => $serve,
            'depart' => $clock,
            'late' => $lateBy,
        ];
        $previous = $customerId;
    }
    return [
        'start' => $start,
        'finish' => $clock,
        'total' => $clock - $start,
        'drive' => $drive,
        'service' => $service,
        'wait' => $wait,
        'late_count' => $late,
        'late_minutes' => $lateMinutes,
        'stops' => $stops,
    ];
}

/** Lateness costs far more than a minute of driving. @param array<string, mixed> $sim */
function bakery_dm_cost(array $sim): float
{
    return (float)$sim['total'] + 3.0 * (float)$sim['late_minutes'] + 25.0 * (float)$sim['late_count'];
}

/**
 * bakery_dm_cost(bakery_dm_simulate(...)) without building the stop list.
 * The optimizer calls this thousands of times per route.
 *
 * @param array<string, mixed> $matrix
 * @param list<int> $order
 * @param array{by: array<int, int>, after: array<int, int>} $windows
 */
function bakery_dm_quick_cost(array $matrix, array $order, int $start, array $windows): float
{
    $drive = $matrix['drive'];
    $service = $matrix['service'];
    $by = $windows['by'];
    $after = $windows['after'];
    $defaultDrive = (int)($matrix['default_drive'] ?? 15);
    $defaultService = (int)($matrix['default_service'] ?? 20);
    $clock = $start;
    $previous = 0;
    $late = 0;
    $lateMinutes = 0;
    foreach ($order as $customerId) {
        $clock += $drive[$previous][$customerId] ?? ($previous === 0 ? 0 : $defaultDrive);
        if (isset($after[$customerId]) && $clock < $after[$customerId]) {
            $clock = $after[$customerId];
        }
        if (isset($by[$customerId]) && $clock > $by[$customerId]) {
            $late++;
            $lateMinutes += $clock - $by[$customerId];
        }
        $clock += $service[$customerId] ?? $defaultService;
        $previous = $customerId;
    }
    return (float)($clock - $start) + 3.0 * $lateMinutes + 25.0 * $late;
}

/**
 * Driving plus stop minutes, without waiting. Waiting for an arrive-after time
 * is idle, so a stop added during a wait still costs its own drive and stop.
 *
 * @param array<string, mixed> $sim
 */
function bakery_dm_work(array $sim): int
{
    return (int)$sim['drive'] + (int)$sim['service'];
}

/** Work minutes plus the same lateness weights as bakery_dm_cost. @param array<string, mixed> $sim */
function bakery_dm_work_cost(array $sim): float
{
    return (float)bakery_dm_work($sim) + 3.0 * (float)$sim['late_minutes'] + 25.0 * (float)$sim['late_count'];
}

/**
 * @param list<int> $order
 * @param list<array{0:int,1:int}> $before
 */
function bakery_dm_precedence_ok(array $order, array $before): bool
{
    if ($before === []) {
        return true;
    }
    $position = array_flip($order);
    foreach ($before as $pair) {
        [$a, $b] = $pair;
        if (isset($position[$a], $position[$b]) && $position[$a] > $position[$b]) {
            return false;
        }
    }
    return true;
}

/**
 * Stable order that honors every "visit A before B" it can. A cycle keeps the input order.
 *
 * @param list<int> $order
 * @param list<array{0:int,1:int}> $before
 * @return list<int>
 */
function bakery_dm_precedence_repair(array $order, array $before): array
{
    if ($before === [] || bakery_dm_precedence_ok($order, $before)) {
        return array_values($order);
    }
    $present = array_flip($order);
    $preds = [];
    foreach ($before as $pair) {
        [$a, $b] = $pair;
        if (isset($present[$a], $present[$b])) {
            $preds[$b][$a] = true;
        }
    }
    $out = [];
    $placed = [];
    $remaining = array_values($order);
    while ($remaining !== []) {
        $picked = null;
        foreach ($remaining as $index => $customerId) {
            $ready = true;
            foreach (array_keys($preds[$customerId] ?? []) as $pred) {
                if (!isset($placed[$pred])) {
                    $ready = false;
                    break;
                }
            }
            if ($ready) {
                $picked = $index;
                break;
            }
        }
        if ($picked === null) {
            foreach ($remaining as $customerId) {
                $out[] = $customerId;
            }
            break;
        }
        $out[] = $remaining[$picked];
        $placed[$remaining[$picked]] = true;
        array_splice($remaining, $picked, 1);
    }
    return $out;
}

/**
 * Pinned-first stores lead, pinned-last stores close, precedence is repaired.
 *
 * @param list<int> $order
 * @param array<string, mixed> $constraints
 * @return list<int>
 */
function bakery_dm_apply_constraints(array $order, array $constraints): array
{
    $first = [];
    $last = [];
    $middle = [];
    foreach ($order as $customerId) {
        if (isset($constraints['first'][$customerId])) {
            $first[] = $customerId;
        } elseif (isset($constraints['last'][$customerId])) {
            $last[] = $customerId;
        } else {
            $middle[] = $customerId;
        }
    }
    return array_merge($first, bakery_dm_precedence_repair($middle, $constraints['before'] ?? []), $last);
}

/**
 * @param list<int> $order
 * @param array<string, mixed> $constraints
 */
function bakery_dm_order_breaks_rules(array $order, array $constraints): bool
{
    $order = array_values($order);
    $firstCount = count($constraints['first'] ?? []);
    for ($i = 0; $i < $firstCount; $i++) {
        if (!isset($order[$i]) || !isset($constraints['first'][$order[$i]])) {
            return true;
        }
    }
    $lastCount = count($constraints['last'] ?? []);
    $n = count($order);
    for ($i = 0; $i < $lastCount; $i++) {
        $index = $n - 1 - $i;
        if ($index < 0 || !isset($constraints['last'][$order[$index]])) {
            return true;
        }
    }
    return !bakery_dm_precedence_ok($order, $constraints['before'] ?? []);
}

/**
 * Greedy nearest next stop.
 *
 * @param array<string, mixed> $matrix
 * @param list<int> $ids
 * @return list<int>
 */
function bakery_dm_nearest_neighbor(array $matrix, array $ids, int $from): array
{
    $left = array_values($ids);
    $out = [];
    $current = $from;
    while ($left !== []) {
        $bestIndex = 0;
        $bestMinutes = PHP_INT_MAX;
        foreach ($left as $index => $customerId) {
            $minutes = (int)($matrix['drive'][$current][$customerId] ?? PHP_INT_MAX);
            if ($minutes < $bestMinutes) {
                $bestMinutes = $minutes;
                $bestIndex = $index;
            }
        }
        $current = $left[$bestIndex];
        $out[] = $current;
        array_splice($left, $bestIndex, 1);
    }
    return $out;
}

/**
 * Earliest arrive-by first; stores without one keep their order after them.
 *
 * @param list<int> $ids
 * @param array{by: array<int, int>, after: array<int, int>} $windows
 * @return list<int>
 */
function bakery_dm_deadline_order(array $ids, array $windows): array
{
    $indexed = [];
    foreach (array_values($ids) as $index => $customerId) {
        $indexed[] = ['id' => $customerId, 'by' => $windows['by'][$customerId] ?? PHP_INT_MAX, 'index' => $index];
    }
    usort($indexed, static function (array $a, array $b): int {
        return ($a['by'] <=> $b['by']) ?: ($a['index'] <=> $b['index']);
    });
    return array_map(static fn(array $row): int => (int)$row['id'], $indexed);
}

/**
 * Best-improvement local search: each pass takes the single best move of one
 * to three stops, or the best reversed stretch, until nothing helps.
 * Taking the best move (not the first) keeps proposals close to the current
 * route: a late stop moves to the front instead of the whole route reshuffling.
 *
 * @param callable(list<int>):float $evaluate
 * @param list<int> $seq
 * @return array{0: list<int>, 1: float}
 */
function bakery_dm_local_search(callable $evaluate, array $seq, float $deadline): array
{
    $best = array_values($seq);
    $bestCost = $evaluate($best);
    $n = count($best);
    if ($n < 2) {
        return [$best, $bestCost];
    }
    for ($pass = 0; $pass < 80; $pass++) {
        $passBest = null;
        $passCost = $bestCost;
        for ($len = 1; $len <= 3; $len++) {
            for ($i = 0; $i + $len <= $n; $i++) {
                $segment = array_slice($best, $i, $len);
                $rest = array_merge(array_slice($best, 0, $i), array_slice($best, $i + $len));
                $restCount = count($rest);
                for ($j = 0; $j <= $restCount; $j++) {
                    if ($j === $i) {
                        continue;
                    }
                    $candidate = array_merge(array_slice($rest, 0, $j), $segment, array_slice($rest, $j));
                    $cost = $evaluate($candidate);
                    if ($cost < $passCost - 0.0001) {
                        $passBest = $candidate;
                        $passCost = $cost;
                    }
                }
            }
            if (microtime(true) > $deadline) {
                break;
            }
        }
        for ($i = 0; $i < $n - 1; $i++) {
            for ($j = $i + 2; $j < $n; $j++) {
                $candidate = array_merge(
                    array_slice($best, 0, $i),
                    array_reverse(array_slice($best, $i, $j - $i + 1)),
                    array_slice($best, $j + 1)
                );
                $cost = $evaluate($candidate);
                if ($cost < $passCost - 0.0001) {
                    $passBest = $candidate;
                    $passCost = $cost;
                }
            }
        }
        if ($passBest === null) {
            break;
        }
        $best = $passBest;
        $bestCost = $passCost;
        if (microtime(true) > $deadline) {
            break;
        }
    }
    return [$best, $bestCost];
}

/**
 * How far an order moved stops from where they were. Used only to break ties
 * (0.001 a position never outweighs a real minute).
 *
 * @param array<int, int> $originalPosition customer => index
 * @param list<int> $order
 */
function bakery_dm_displacement(array $originalPosition, array $order): int
{
    $moved = 0;
    foreach (array_values($order) as $index => $customerId) {
        if (isset($originalPosition[$customerId])) {
            $moved += abs($originalPosition[$customerId] - $index);
        }
    }
    return $moved;
}

/**
 * Best stop order for one route under the manager's rules. Deterministic.
 * Among orders that cost the same, the one closest to the current order wins,
 * so a suggestion never churns a route for nothing.
 *
 * @param array<string, mixed> $matrix
 * @param list<int> $order
 * @param array{by: array<int, int>, after: array<int, int>} $windows
 * @param array<string, mixed> $constraints
 * @return array{order: list<int>, sim: array<string, mixed>, cost: float}
 */
function bakery_dm_optimize(array $matrix, array $order, int $start, array $windows, array $constraints, float $deadline): array
{
    $order = array_values(array_map('intval', $order));
    $first = [];
    $last = [];
    $middle = [];
    foreach ($order as $customerId) {
        if (isset($constraints['first'][$customerId])) {
            $first[] = $customerId;
        } elseif (isset($constraints['last'][$customerId])) {
            $last[] = $customerId;
        } else {
            $middle[] = $customerId;
        }
    }
    $middleSet = array_flip($middle);
    $before = [];
    foreach ($constraints['before'] ?? [] as $pair) {
        if (isset($middleSet[$pair[0]], $middleSet[$pair[1]])) {
            $before[] = $pair;
        }
    }
    $originalPosition = array_flip($middle);
    $evaluate = static function (array $mid) use ($matrix, $first, $last, $start, $windows, $before, $originalPosition): float {
        if (!bakery_dm_precedence_ok($mid, $before)) {
            return INF;
        }
        $full = ($first === [] && $last === []) ? $mid : array_merge($first, $mid, $last);
        return bakery_dm_quick_cost($matrix, $full, $start, $windows)
            + 0.001 * bakery_dm_displacement($originalPosition, $mid);
    };
    $from = $first === [] ? 0 : (int)$first[count($first) - 1];
    $seeds = [
        bakery_dm_precedence_repair($middle, $before),
        bakery_dm_precedence_repair(bakery_dm_nearest_neighbor($matrix, $middle, $from), $before),
    ];
    foreach ($middle as $customerId) {
        if (isset($windows['by'][$customerId])) {
            // Only a route with an arrive-by time needs the deadline-first start.
            $seeds[] = bakery_dm_precedence_repair(bakery_dm_deadline_order($middle, $windows), $before);
            break;
        }
    }
    $bestMid = $seeds[0];
    $bestCost = $evaluate($bestMid);
    $seen = [];
    foreach ($seeds as $seed) {
        $signature = implode(',', $seed);
        if (isset($seen[$signature])) {
            continue;
        }
        $seen[$signature] = true;
        [$candidate, $cost] = bakery_dm_local_search($evaluate, $seed, $deadline);
        if ($cost < $bestCost - 0.0001) {
            $bestMid = $candidate;
            $bestCost = $cost;
        }
        if (microtime(true) > $deadline) {
            break;
        }
    }
    $bestOrder = array_merge($first, $bestMid, $last);
    $sim = bakery_dm_simulate($matrix, $bestOrder, $start, $windows);
    return ['order' => $bestOrder, 'sim' => $sim, 'cost' => bakery_dm_cost($sim)];
}

/**
 * Cheapest place to add one store to a route. The place is the one that keeps
 * the route shortest and on time; the cost reported is the added driving and
 * stop minutes (delta) and that plus lateness (cost_delta), so a stop slipped
 * into a wait for an arrive-after store is not counted as free.
 *
 * @param array<string, mixed> $matrix
 * @param list<int> $ids
 * @param array<string, mixed> $constraints for the route with the store in it
 * @return array{order: list<int>, sim: array<string, mixed>, delta: int, cost_delta: float}|null
 */
function bakery_dm_best_insertion(array $matrix, array $ids, int $customerId, int $start, array $windows, array $constraints): ?array
{
    $base = bakery_dm_simulate($matrix, $ids, $start, $windows);
    $best = null;
    $count = count($ids);
    for ($position = 0; $position <= $count; $position++) {
        $candidate = array_merge(array_slice($ids, 0, $position), [$customerId], array_slice($ids, $position));
        if (bakery_dm_order_breaks_rules($candidate, $constraints)) {
            continue;
        }
        $sim = bakery_dm_simulate($matrix, $candidate, $start, $windows);
        $cost = bakery_dm_cost($sim) + 0.001 * bakery_dm_work($sim);
        if ($best === null || $cost < $best['cost'] - 0.0001) {
            $best = ['order' => $candidate, 'sim' => $sim, 'cost' => $cost];
        }
    }
    if ($best === null) {
        return null;
    }
    return [
        'order' => $best['order'],
        'sim' => $best['sim'],
        'delta' => bakery_dm_work($best['sim']) - bakery_dm_work($base),
        'cost_delta' => bakery_dm_work_cost($best['sim']) - bakery_dm_work_cost($base),
    ];
}

/**
 * Fraction of store pairs that two orders put the same way round. Null under two shared stores.
 *
 * @param list<int> $reference
 * @param list<int> $observed
 */
function bakery_dm_order_agreement(array $reference, array $observed): ?float
{
    $position = [];
    foreach (array_values($reference) as $index => $customerId) {
        if (!isset($position[$customerId])) {
            $position[$customerId] = $index;
        }
    }
    $seq = [];
    $seen = [];
    foreach ($observed as $customerId) {
        if (isset($position[$customerId]) && !isset($seen[$customerId])) {
            $seq[] = $customerId;
            $seen[$customerId] = true;
        }
    }
    $n = count($seq);
    if ($n < 2) {
        return null;
    }
    $agree = 0;
    $total = 0;
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $total++;
            if ($position[$seq[$i]] < $position[$seq[$j]]) {
                $agree++;
            }
        }
    }
    return $agree / $total;
}

/**
 * @param list<int> $reference
 * @param list<list<int>> $runs
 */
function bakery_dm_mean_agreement(array $reference, array $runs): ?float
{
    $values = [];
    foreach ($runs as $run) {
        $value = bakery_dm_order_agreement($reference, $run);
        if ($value !== null) {
            $values[] = $value;
        }
    }
    return $values === [] ? null : array_sum($values) / count($values);
}

/**
 * The order drivers actually run: each store's average relative position over
 * the runs (stores never visited keep their standing position).
 *
 * @param list<list<int>> $runs
 * @param list<int> $universe the standing order
 * @return array{order: list<int>, runs: int, agreement: ?float}
 */
function bakery_dm_learned_order(array $runs, array $universe): array
{
    $universe = array_values(array_unique(array_map('intval', $universe)));
    $n = count($universe);
    $fallback = [];
    foreach ($universe as $index => $customerId) {
        $fallback[$customerId] = $n > 1 ? $index / ($n - 1) : 0.0;
    }
    $sum = [];
    $count = [];
    $used = [];
    foreach ($runs as $run) {
        $seq = [];
        $seen = [];
        foreach ($run as $customerId) {
            $customerId = (int)$customerId;
            if (isset($fallback[$customerId]) && !isset($seen[$customerId])) {
                $seq[] = $customerId;
                $seen[$customerId] = true;
            }
        }
        $m = count($seq);
        if ($m < 2) {
            continue;
        }
        $used[] = $seq;
        foreach ($seq as $index => $customerId) {
            $sum[$customerId] = ($sum[$customerId] ?? 0.0) + $index / ($m - 1);
            $count[$customerId] = ($count[$customerId] ?? 0) + 1;
        }
    }
    $score = [];
    foreach ($universe as $customerId) {
        $score[$customerId] = isset($count[$customerId]) ? $sum[$customerId] / $count[$customerId] : $fallback[$customerId];
    }
    $order = $universe;
    usort($order, static function (int $a, int $b) use ($score, $fallback): int {
        $cmp = $score[$a] <=> $score[$b];
        if (abs($score[$a] - $score[$b]) < 0.000001) {
            $cmp = 0;
        }
        return $cmp !== 0 ? $cmp : ($fallback[$a] <=> $fallback[$b]);
    });
    return [
        'order' => $order,
        'runs' => count($used),
        'agreement' => bakery_dm_mean_agreement($order, $used),
    ];
}

/**
 * How much of a route's legs come from learned history.
 *
 * @param array<string, mixed> $matrix
 * @param list<int> $order
 */
function bakery_dm_confidence(array $matrix, array $order): string
{
    $legs = 0;
    $learned = 0;
    $previous = null;
    foreach ($order as $customerId) {
        if ($previous !== null) {
            $legs++;
            if (($matrix['source'][$previous][$customerId] ?? '') === 'history') {
                $learned++;
            }
        }
        $previous = $customerId;
    }
    if ($legs === 0) {
        return 'estimate';
    }
    $share = $learned / $legs;
    if ($share >= 0.6) {
        return 'learned';
    }
    return $share >= 0.25 ? 'mixed' : 'estimate';
}

/**
 * Stores whose position changes between two orders.
 *
 * @param list<int> $current
 * @param list<int> $proposed
 * @return list<int>
 */
function bakery_dm_moved_stops(array $current, array $proposed): array
{
    $moved = [];
    $proposedPosition = array_flip(array_values($proposed));
    foreach (array_values($current) as $index => $customerId) {
        if (($proposedPosition[$customerId] ?? -1) !== $index) {
            $moved[] = (int)$customerId;
        }
    }
    return $moved;
}

/* ------------------------------------------------------------------ */
/* History: what actually happened                                     */
/* ------------------------------------------------------------------ */

/** Filename type wins over the column (same rule as Route photo journey). @param array<string, mixed> $photo */
function bakery_dm_photo_type(array $photo): string
{
    foreach (['filename', 'file_path'] as $key) {
        $parsed = function_exists('bakery_driver_photo_parse_filename')
            ? bakery_driver_photo_parse_filename((string)($photo[$key] ?? ''))
            : null;
        if ($parsed !== null) {
            return (string)$parsed['photo_type'];
        }
    }
    $raw = (string)($photo['photo_type'] ?? '');
    foreach (['Before', 'After', 'Receipt'] as $type) {
        if (strcasecmp($raw, $type) === 0) {
            return $type;
        }
    }
    return $raw;
}

/** @return array<string, array<int, string>> date => driver => first clock-in */
function bakery_dm_clock_ins_range(PDO $db, string $from, string $to): array
{
    if (!table_exists($db, 'time_clock_punches') || !table_exists($db, 'users') || !column_exists($db, 'users', 'driver_id')) {
        return [];
    }
    $start = $from . ' 00:00:00';
    $end = (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
    $stmt = $db->prepare(
        'SELECT u.driver_id, DATE(p.clock_in_at) AS work_date, MIN(p.clock_in_at) AS first_in
         FROM time_clock_punches p
         INNER JOIN users u ON u.id = p.user_id
         WHERE u.driver_id IS NOT NULL AND u.driver_id > 0
           AND p.clock_in_at >= ? AND p.clock_in_at < ?
         GROUP BY u.driver_id, DATE(p.clock_in_at)'
    );
    $stmt->execute([$start, $end]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(string)$row['work_date']][(int)$row['driver_id']] = (string)$row['first_in'];
    }
    return $out;
}

/**
 * Every dated route between two dates, with what the driver actually did.
 * Visit times come from photos first (Before = arrival, After/Receipt = done),
 * then the delivery confirmation, then the assignment's actual time.
 *
 * @return array<string, array<string, mixed>> keyed "date|driver"
 */
function bakery_dm_history_runs(PDO $db, string $from, string $to): array
{
    $runs = [];
    if (!table_exists($db, 'daily_order_assignments') || !table_exists($db, 'daily_orders')) {
        return $runs;
    }
    $origin = bakery_dm_origin($db);
    $confirmed = column_exists($db, 'daily_orders', 'delivery_confirmed_at') ? 'o.delivery_confirmed_at' : 'NULL';
    $stmt = $db->prepare(
        "SELECT doa.daily_order_id, doa.driver_id, doa.delivery_date, doa.route_order, doa.delivery_status,
                doa.actual_delivery_time, o.customer_id, {$confirmed} AS delivery_confirmed_at
         FROM daily_order_assignments doa
         JOIN daily_orders o ON o.id = doa.daily_order_id
         JOIN customers c ON c.id = o.customer_id
         WHERE doa.delivery_date BETWEEN ? AND ? {$origin}
         ORDER BY doa.delivery_date, doa.driver_id, doa.route_order, doa.id"
    );
    $stmt->execute([$from, $to]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $photos = [];
    if (table_exists($db, 'driver_photos')) {
        $photoStmt = $db->prepare(
            'SELECT driver_id, customer_id, delivery_date, photo_type, created_at, filename, file_path, original_filename
             FROM driver_photos
             WHERE delivery_date BETWEEN ? AND ? AND customer_id IS NOT NULL
             ORDER BY created_at, id'
        );
        $photoStmt->execute([$from, $to]);
        foreach ($photoStmt->fetchAll(PDO::FETCH_ASSOC) as $photo) {
            $photo['photo_type'] = bakery_dm_photo_type($photo);
            $photos[(string)$photo['delivery_date'] . '|' . (int)$photo['customer_id']][] = $photo;
        }
    }
    $clockIns = bakery_dm_clock_ins_range($db, $from, $to);

    foreach ($rows as $row) {
        $date = (string)$row['delivery_date'];
        $driverId = (int)$row['driver_id'];
        $customerId = (int)$row['customer_id'];
        $key = $date . '|' . $driverId;
        if (!isset($runs[$key])) {
            $runs[$key] = [
                'date' => $date,
                'day' => bakery_dm_day_of_date($date),
                'driver_id' => $driverId,
                'clock_in' => $clockIns[$date][$driverId] ?? null,
                'stops' => [],
            ];
        }
        $status = (string)($row['delivery_status'] ?? 'pending');
        $stopPhotos = $photos[$date . '|' . $customerId] ?? [];
        $visit = bakery_route_load_visit_times($stopPhotos, [
            'delivery_confirmed_at' => $row['delivery_confirmed_at'] ?? null,
            'delivery_status' => $status,
            'actual_delivery_time' => $row['actual_delivery_time'] ?? null,
            'delivery_date' => $date,
        ]);
        $photoDriver = 0;
        foreach ($stopPhotos as $photo) {
            $photoDriver = function_exists('bakery_driver_photo_credited_driver_id')
                ? bakery_driver_photo_credited_driver_id($photo)
                : (int)($photo['driver_id'] ?? 0);
            if ($photoDriver > 0) {
                break;
            }
        }
        $runs[$key]['stops'][] = [
            'customer_id' => $customerId,
            'daily_order_id' => (int)$row['daily_order_id'],
            'route_order' => (int)$row['route_order'],
            'status' => $status,
            'arrival' => $visit['arrival'],
            'close' => $visit['close'],
            'service' => $visit['service'],
            'photo_driver_id' => $photoDriver,
        ];
    }
    foreach ($runs as $key => $run) {
        $runs[$key] = bakery_dm_run_finish($run);
    }
    return $runs;
}

/**
 * Planned order, actual visit order, counts and times for one dated route.
 *
 * @param array<string, mixed> $run
 * @return array<string, mixed>
 */
function bakery_dm_run_finish(array $run): array
{
    $planned = [];
    $timed = [];
    $counts = ['planned' => 0, 'delivered' => 0, 'failed' => 0, 'skipped' => 0, 'open' => 0];
    foreach ($run['stops'] as $stop) {
        $status = (string)$stop['status'];
        if ($status === 'cancelled' || $status === 'rescheduled') {
            $counts['skipped']++;
        } else {
            $planned[] = (int)$stop['customer_id'];
            $counts['planned']++;
        }
        if ($status === 'delivered') {
            $counts['delivered']++;
        } elseif ($status === 'failed') {
            $counts['failed']++;
        } elseif ($status === 'pending' || $status === 'in_transit') {
            $counts['open']++;
        }
        $at = $stop['arrival'] ?? $stop['close'];
        if ($at !== null && $status !== 'cancelled') {
            $timed[] = [
                'customer_id' => (int)$stop['customer_id'],
                'at' => strtotime((string)$at) ?: 0,
                'arrival' => $stop['arrival'],
                'close' => $stop['close'],
            ];
        }
    }
    usort($timed, static function (array $a, array $b): int {
        return $a['at'] <=> $b['at'];
    });
    $firstAt = null;
    $lastAt = null;
    foreach ($timed as $visit) {
        $start = (string)($visit['arrival'] ?? $visit['close']);
        $end = (string)($visit['close'] ?? $visit['arrival']);
        if ($firstAt === null || strtotime($start) < strtotime($firstAt)) {
            $firstAt = $start;
        }
        if ($lastAt === null || strtotime($end) > strtotime($lastAt)) {
            $lastAt = $end;
        }
    }
    $minutes = null;
    if ($firstAt !== null && $lastAt !== null && count($timed) >= 2) {
        $minutes = bakery_route_load_minutes_between($firstAt, $lastAt);
    }
    $run['planned'] = $planned;
    $run['actual'] = array_map(static fn(array $visit): int => (int)$visit['customer_id'], $timed);
    $run['first_at'] = $firstAt;
    $run['last_at'] = $lastAt;
    $run['minutes'] = $minutes;
    $run['counts'] = $counts;
    $run['agreement'] = bakery_dm_order_agreement($planned, $run['actual']);
    return $run;
}

/**
 * Where a driver's day usually starts: median first visit minus the leg from
 * the start point. Default: the Route load start time.
 *
 * @param array<string, mixed> $model
 * @param array<string, mixed> $matrix
 * @param list<array<string, mixed>> $runs
 * @param list<int> $ids
 */
function bakery_dm_typical_start(array $model, array $matrix, array $runs, array $ids): int
{
    $default = bakery_route_load_clock_minutes((string)$model['settings']['route_start']);
    $firsts = [];
    foreach ($runs as $run) {
        $minutes = $run['first_at'] !== null ? bakery_dm_clock_to_minutes($run['first_at']) : null;
        if ($minutes !== null) {
            $firsts[] = (float)$minutes;
        }
    }
    if (count($firsts) < 2 || $ids === []) {
        return $default;
    }
    $median = (int)round((float)bakery_route_load_median($firsts));
    $leg = (int)($matrix['drive'][0][(int)$ids[0]] ?? 0);
    return max(0, $median - $leg);
}

/* ------------------------------------------------------------------ */
/* Suggestion engine                                                   */
/* ------------------------------------------------------------------ */

function bakery_dm_score(string $kind, int $minutes, int $lateGain = 0): int
{
    $base = [
        'follow_rules' => 600,
        'balance' => 400,
        'route_store' => 350,
        'late_window' => 300,
        'usual_driver' => 250,
        'match_actual' => 200,
        'inactive_stop' => 150,
        'repeat_misses' => 120,
        'better_driver' => 100,
        'faster_order' => 100,
        'on_time_order' => 300,
    ];
    return ($base[$kind] ?? 50) + max(0, $minutes) * 10 + max(0, $lateGain) * 50;
}

/** @param list<int> $ids */
function bakery_dm_set_hash(array $ids): string
{
    $sorted = array_map('intval', $ids);
    sort($sorted);
    return substr(sha1(implode(',', $sorted)), 0, 10);
}

/**
 * Suggestion kinds that change one driver's stop order.
 *
 * @return list<string>
 */
function bakery_dm_order_kinds(): array
{
    return ['faster_order', 'on_time_order', 'match_actual', 'follow_rules_order', 'late_window'];
}

/**
 * Compute every suggestion from plain data. No database access, no writes.
 *
 * @param array<string, mixed> $data model, standing, order_days, runs, drivers, today
 * @return list<array<string, mixed>>
 */
function bakery_dm_suggest(array $data): array
{
    $GLOBALS['bakery_dm_suggest_runs'] = bakery_dm_suggest_runs() + 1;
    $model = $data['model'];
    $th = array_merge(bakery_dm_thresholds(), (array)($data['thresholds'] ?? []));
    $routes = (array)($data['standing']['routes'] ?? []);
    $byCustomer = (array)($data['standing']['by_customer'] ?? []);
    $orderDays = (array)($data['order_days'] ?? []);
    $drivers = (array)($data['drivers'] ?? []);
    $runs = (array)($data['runs'] ?? []);
    $deadline = microtime(true) + (float)($data['budget'] ?? $th['refresh_budget_seconds']);
    $routeBudget = (float)($data['route_budget'] ?? $th['route_budget_seconds']);
    $settings = $model['settings'];
    $finishLimit = bakery_route_load_clock_minutes((string)$settings['finish_after']);
    $maxStops = (int)$settings['max_stops'];
    $customers = $model['customers'];

    $runsByDayDriver = [];
    $visits = [];
    $outcomes = [];
    $arrivals = [];
    $routeDates = [];
    foreach ($runs as $run) {
        $day = (int)$run['day'];
        $driverId = (int)$run['driver_id'];
        $runsByDayDriver[$day][$driverId][] = $run;
        $routeDates[$day][(string)$run['date']] = true;
        foreach ($run['stops'] as $stop) {
            $customerId = (int)$stop['customer_id'];
            $status = (string)$stop['status'];
            $outcomes[$day][$customerId][(string)$run['date']] = $status;
            if ($status === 'cancelled') {
                continue;
            }
            $visits[$day][$customerId][$driverId] = ($visits[$day][$customerId][$driverId] ?? 0) + 1;
            $at = $stop['arrival'] ?? $stop['close'];
            $minutes = $at !== null ? bakery_dm_clock_to_minutes($at) : null;
            if ($minutes !== null) {
                $arrivals[$day][$customerId][] = ['date' => (string)$run['date'], 'minutes' => $minutes, 'driver_id' => $driverId];
            }
        }
    }

    $isActive = static function (int $customerId) use ($customers): bool {
        return isset($customers[$customerId]) && !empty($customers[$customerId]['active']);
    };
    $name = static function (int $customerId) use ($customers): string {
        return (string)($customers[$customerId]['name'] ?? ('#' . $customerId));
    };

    $items = [];
    for ($day = 1; $day <= 7; $day++) {
        $dayRoutes = (array)($routes[$day] ?? []);
        $live = [];
        $allIds = [];
        foreach ($dayRoutes as $driverId => $ids) {
            foreach ($ids as $customerId) {
                $allIds[] = (int)$customerId;
                if ($isActive((int)$customerId)) {
                    $live[(int)$driverId][] = (int)$customerId;
                }
            }
            if (!isset($live[(int)$driverId])) {
                $live[(int)$driverId] = [];
            }
        }
        $unrouted = [];
        foreach ($orderDays as $customerId => $days) {
            $customerId = (int)$customerId;
            if (!empty($days[$day]) && !isset($byCustomer[$day][$customerId]) && $isActive($customerId)) {
                $unrouted[] = $customerId;
            }
        }
        if ($allIds === [] && $unrouted === []) {
            continue;
        }
        $dayIds = array_values(array_unique(array_merge($allIds, $unrouted)));
        $matrix = bakery_dm_matrix($model, $dayIds);
        $windows = bakery_dm_windows($model, $dayIds, $day);
        $starts = [];
        $sims = [];
        foreach ($live as $driverId => $ids) {
            $starts[$driverId] = bakery_dm_typical_start($model, $matrix, $runsByDayDriver[$day][$driverId] ?? [], $ids);
            $sims[$driverId] = bakery_dm_simulate($matrix, $ids, $starts[$driverId], $windows);
        }
        $handledMove = [];
        $orderProposal = [];

        // 1. Stop order per driver.
        foreach ($live as $driverId => $ids) {
            if (!isset($drivers[$driverId]) || count($ids) < 2) {
                continue;
            }
            $constraints = bakery_dm_constraints($model, $driverId, $day, $ids);
            if ($constraints['locked']) {
                continue;
            }
            $current = $sims[$driverId];
            $breaks = bakery_dm_order_breaks_rules($ids, $constraints);
            $opt = bakery_dm_optimize(
                $matrix,
                $ids,
                $starts[$driverId],
                $windows,
                $constraints,
                min($deadline, microtime(true) + $routeBudget)
            );
            $learned = null;
            $actualRuns = [];
            foreach ($runsByDayDriver[$day][$driverId] ?? [] as $run) {
                $seq = array_values(array_filter($run['actual'], static fn(int $id): bool => in_array($id, $ids, true)));
                if (count($seq) >= (int)$th['match_min_stops']) {
                    $actualRuns[] = $seq;
                }
            }
            $standingAgreement = bakery_dm_mean_agreement($ids, $actualRuns);
            if (count($actualRuns) >= (int)$th['match_min_runs']) {
                $learnedResult = bakery_dm_learned_order($actualRuns, $ids);
                $learnedOrder = bakery_dm_apply_constraints($learnedResult['order'], $constraints);
                if ($learnedOrder !== $ids
                    && $standingAgreement !== null
                    && $standingAgreement < (float)$th['match_standing_below']
                    && ($learnedResult['agreement'] ?? 0) >= (float)$th['match_learned_at_least']
                    && !bakery_dm_order_breaks_rules($learnedOrder, $constraints)
                ) {
                    $learned = [
                        'order' => $learnedOrder,
                        'sim' => bakery_dm_simulate($matrix, $learnedOrder, $starts[$driverId], $windows),
                        'agreement' => (float)$learnedResult['agreement'],
                    ];
                }
            }
            $minSaving = max((int)$th['min_saving_minutes'], (int)ceil((float)$th['min_saving_share'] * (int)$current['total']));
            $optSaving = (int)$current['total'] - (int)$opt['sim']['total'];
            $optLateGain = (int)$current['late_count'] - (int)$opt['sim']['late_count'];
            $faster = $opt['order'] !== $ids
                && is_finite($opt['cost'])
                && (
                    ($optSaving >= $minSaving && $optLateGain >= 0)
                    || ($optLateGain > 0 && $optSaving >= -5)
                );
            $kind = null;
            $proposal = null;
            if ($breaks && $opt['order'] !== $ids && is_finite($opt['cost']) && !bakery_dm_order_breaks_rules($opt['order'], $constraints)) {
                $kind = 'follow_rules_order';
                $proposal = $opt;
            } elseif ($learned !== null) {
                $learnedSaving = (int)$current['total'] - (int)$learned['sim']['total'];
                $learnedNoWorse = bakery_dm_cost($learned['sim']) <= bakery_dm_cost($current) + 2.0;
                if ($faster && ($optSaving - $learnedSaving) >= (int)$th['min_saving_minutes']) {
                    $kind = 'faster_order';
                    $proposal = $opt;
                } elseif ($learnedNoWorse) {
                    $kind = 'match_actual';
                    $proposal = ['order' => $learned['order'], 'sim' => $learned['sim']];
                } elseif ($faster) {
                    $kind = 'faster_order';
                    $proposal = $opt;
                }
            } elseif ($faster) {
                $kind = 'faster_order';
                $proposal = $opt;
            }
            if ($kind === null || $proposal === null) {
                continue;
            }
            $saved = (int)$current['total'] - (int)$proposal['sim']['total'];
            $lateGain = (int)$current['late_count'] - (int)$proposal['sim']['late_count'];
            if ($kind === 'faster_order' && $saved < $minSaving && $lateGain > 0) {
                // Not shorter, but every stop gets there in time.
                $kind = 'on_time_order';
            }
            $orderProposal[$driverId] = $proposal;
            $names = [];
            foreach ($ids as $customerId) {
                $names[$customerId] = $name($customerId);
            }
            $items[] = [
                'key' => 'order|' . $day . '|' . $driverId . '|' . bakery_dm_set_hash($ids),
                'kind' => $kind,
                'day' => $day,
                'driver_id' => $driverId,
                'customer_id' => null,
                'minutes_saved' => max(0, $saved),
                'score' => bakery_dm_score($kind === 'follow_rules_order' ? 'follow_rules' : $kind, $saved, $lateGain),
                'apply' => 'standing_order',
                'payload' => [
                    'current' => $ids,
                    'proposed' => $proposal['order'],
                    'moved' => bakery_dm_moved_stops($ids, $proposal['order']),
                    'names' => $names,
                    'start' => (int)$current['start'],
                    'current_minutes' => (int)$current['total'],
                    'proposed_minutes' => (int)$proposal['sim']['total'],
                    'current_finish' => (int)$current['finish'],
                    'proposed_finish' => (int)$proposal['sim']['finish'],
                    'current_late' => (int)$current['late_count'],
                    'proposed_late' => (int)$proposal['sim']['late_count'],
                    'confidence' => bakery_dm_confidence($matrix, $proposal['order']),
                    'runs' => count($actualRuns),
                    'standing_agreement' => $standingAgreement === null ? null : (int)round($standingAgreement * 100),
                    'learned_agreement' => $learned === null ? null : (int)round($learned['agreement'] * 100),
                ],
            ];
        }

        // 2. Inactive stores still on a standing route.
        foreach ($dayRoutes as $driverId => $ids) {
            foreach ($ids as $customerId) {
                $customerId = (int)$customerId;
                if (!isset($customers[$customerId]) || $isActive($customerId)) {
                    continue;
                }
                $items[] = [
                    'key' => 'inactive|' . $day . '|' . $customerId,
                    'kind' => 'inactive_stop',
                    'day' => $day,
                    'driver_id' => (int)$driverId,
                    'customer_id' => $customerId,
                    'minutes_saved' => 0,
                    'score' => bakery_dm_score('inactive_stop', 0),
                    'apply' => 'remove_route',
                    'payload' => ['from_driver_id' => (int)$driverId, 'names' => [$customerId => $name($customerId)]],
                ];
                $handledMove[$customerId] = true;
            }
        }

        $routeDrivers = array_values(array_filter(array_keys($live), static fn(int $id): bool => isset($drivers[$id])));
        $moveItem = static function (string $kind, int $customerId, int $fromDriver, int $toDriver, array $evidence)
            use ($day, $live, $matrix, $starts, $windows, $model, $name, $sims, $drivers): ?array {
            $toIds = array_values(array_filter($live[$toDriver] ?? [], static fn(int $id): bool => $id !== $customerId));
            $toStart = $starts[$toDriver] ?? bakery_route_load_clock_minutes((string)$model['settings']['route_start']);
            $toConstraints = bakery_dm_constraints($model, $toDriver, $day, array_merge($toIds, [$customerId]));
            $insertion = bakery_dm_best_insertion($matrix, $toIds, $customerId, $toStart, $windows, $toConstraints);
            if ($insertion === null) {
                return null;
            }
            $fromIds = $live[$fromDriver] ?? [];
            $fromAfter = array_values(array_filter($fromIds, static fn(int $id): bool => $id !== $customerId));
            $fromBefore = $fromDriver > 0 && isset($sims[$fromDriver]) ? $sims[$fromDriver] : null;
            $fromAfterSim = $fromDriver > 0
                ? bakery_dm_simulate($matrix, $fromAfter, $starts[$fromDriver] ?? $toStart, $windows)
                : null;
            $saved = $fromBefore !== null && $fromAfterSim !== null
                ? bakery_dm_work($fromBefore) - bakery_dm_work($fromAfterSim)
                : 0;
            $net = $saved - (int)$insertion['delta'];
            $names = [$customerId => $name($customerId)];
            foreach ($insertion['order'] as $id) {
                $names[$id] = $name($id);
            }
            return [
                'key' => 'move|' . $day . '|' . $customerId . '|' . $toDriver,
                'kind' => $kind,
                'day' => $day,
                'driver_id' => $toDriver,
                'customer_id' => $customerId,
                'minutes_saved' => max(0, $net),
                'score' => bakery_dm_score($kind, $net),
                'apply' => 'move_driver',
                'payload' => array_merge([
                    'from_driver_id' => $fromDriver,
                    'to_driver_id' => $toDriver,
                    'to_order_before' => $toIds,
                    'to_order_after' => $insertion['order'],
                    'position' => (int)array_search($customerId, $insertion['order'], true) + 1,
                    'net_minutes' => $net,
                    'from_minutes_saved' => $saved,
                    'to_minutes_added' => (int)$insertion['delta'],
                    'to_finish_after' => (int)$insertion['sim']['finish'],
                    'names' => $names,
                ], $evidence),
            ];
        };

        // 3. Driver per store: the manager's rules first, then what history says.
        foreach ($live as $fromDriver => $ids) {
            foreach ($ids as $customerId) {
                if (isset($handledMove[$customerId])) {
                    continue;
                }
                $rules = bakery_dm_driver_rules($model, $customerId, $day);
                $target = null;
                $kind = null;
                $evidence = [];
                if ($rules['keep'] !== null && $rules['keep'] !== $fromDriver && isset($drivers[$rules['keep']])) {
                    $target = $rules['keep'];
                    $kind = 'follow_rules';
                    $evidence = ['rule' => 'keep_driver'];
                } elseif (in_array($fromDriver, $rules['avoid'], true)) {
                    $best = null;
                    foreach ($routeDrivers as $candidate) {
                        if ($candidate === $fromDriver || in_array($candidate, $rules['avoid'], true)) {
                            continue;
                        }
                        $toIds = $live[$candidate] ?? [];
                        $insertion = bakery_dm_best_insertion(
                            $matrix,
                            $toIds,
                            $customerId,
                            $starts[$candidate],
                            $windows,
                            bakery_dm_constraints($model, $candidate, $day, array_merge($toIds, [$customerId]))
                        );
                        if ($insertion !== null && ($best === null || $insertion['cost_delta'] < $best['cost'])) {
                            $best = ['driver' => $candidate, 'cost' => $insertion['cost_delta']];
                        }
                    }
                    if ($best !== null) {
                        $target = (int)$best['driver'];
                        $kind = 'follow_rules';
                        $evidence = ['rule' => 'avoid_driver'];
                    }
                } elseif ($rules['keep'] === null) {
                    $mix = $visits[$day][$customerId] ?? [];
                    $total = array_sum($mix);
                    if ($total >= (int)$th['usual_min_visits']) {
                        arsort($mix);
                        $topDriver = (int)array_key_first($mix);
                        $share = $mix[$topDriver] / $total;
                        if ($topDriver !== $fromDriver
                            && $share >= (float)$th['usual_share']
                            && isset($drivers[$topDriver])
                            && !in_array($topDriver, $rules['avoid'], true)
                        ) {
                            $target = $topDriver;
                            $kind = 'usual_driver';
                            $evidence = ['visits' => (int)$mix[$topDriver], 'total' => (int)$total, 'share' => (int)round($share * 100)];
                        }
                    }
                }
                if ($target === null || $kind === null) {
                    continue;
                }
                $item = $moveItem($kind, $customerId, (int)$fromDriver, (int)$target, $evidence);
                if ($item !== null) {
                    $items[] = $item;
                    $handledMove[$customerId] = true;
                }
            }
        }

        // 4. Stores with standing orders that day but no route.
        foreach ($unrouted as $customerId) {
            $rules = bakery_dm_driver_rules($model, $customerId, $day);
            $target = null;
            $evidence = [];
            if ($rules['keep'] !== null && isset($drivers[$rules['keep']])) {
                $target = $rules['keep'];
                $evidence = ['rule' => 'keep_driver'];
            } else {
                $mix = $visits[$day][$customerId] ?? [];
                $total = array_sum($mix);
                if ($total >= 2) {
                    arsort($mix);
                    $topDriver = (int)array_key_first($mix);
                    if ($mix[$topDriver] / $total >= (float)$th['usual_share'] && isset($drivers[$topDriver]) && !in_array($topDriver, $rules['avoid'], true)) {
                        $target = $topDriver;
                        $evidence = ['visits' => (int)$mix[$topDriver], 'total' => (int)$total];
                    }
                }
                if ($target === null) {
                    $best = null;
                    foreach ($routeDrivers as $candidate) {
                        if (in_array($candidate, $rules['avoid'], true)) {
                            continue;
                        }
                        $toIds = $live[$candidate] ?? [];
                        $insertion = bakery_dm_best_insertion(
                            $matrix,
                            $toIds,
                            $customerId,
                            $starts[$candidate],
                            $windows,
                            bakery_dm_constraints($model, $candidate, $day, array_merge($toIds, [$customerId]))
                        );
                        if ($insertion !== null && ($best === null || $insertion['cost_delta'] < $best['cost'])) {
                            $best = ['driver' => $candidate, 'cost' => $insertion['cost_delta']];
                        }
                    }
                    if ($best !== null) {
                        $target = (int)$best['driver'];
                        $evidence = ['cheapest' => true];
                    }
                }
            }
            if ($target === null) {
                continue;
            }
            $item = $moveItem('route_store', $customerId, 0, (int)$target, $evidence + ['units' => (int)($orderDays[$customerId][$day] ?? 0)]);
            if ($item !== null) {
                $item['minutes_saved'] = 0;
                $item['score'] = bakery_dm_score('route_store', 0);
                $items[] = $item;
            }
        }

        // 5. Efficiency: a store that fits another driver's route much better.
        foreach ($live as $fromDriver => $ids) {
            if (!isset($drivers[$fromDriver]) || count($ids) < 2) {
                continue;
            }
            $fromSim = $sims[$fromDriver];
            $overloaded = (int)$fromSim['finish'] > $finishLimit || count($ids) > $maxStops;
            $candidates = [];
            foreach ($ids as $customerId) {
                if (isset($handledMove[$customerId]) || microtime(true) > $deadline) {
                    continue;
                }
                $rules = bakery_dm_driver_rules($model, $customerId, $day);
                if ($rules['keep'] !== null) {
                    continue;
                }
                $fromAfter = array_values(array_filter($ids, static fn(int $id): bool => $id !== $customerId));
                $removal = bakery_dm_work($fromSim) - bakery_dm_work(bakery_dm_simulate($matrix, $fromAfter, $starts[$fromDriver], $windows));
                $best = null;
                foreach ($routeDrivers as $toDriver) {
                    if ($toDriver === $fromDriver || in_array($toDriver, $rules['avoid'], true)) {
                        continue;
                    }
                    $toIds = $live[$toDriver] ?? [];
                    $toConstraints = bakery_dm_constraints($model, $toDriver, $day, array_merge($toIds, [$customerId]));
                    if ($toConstraints['locked']) {
                        continue;
                    }
                    $insertion = bakery_dm_best_insertion($matrix, $toIds, $customerId, $starts[$toDriver], $windows, $toConstraints);
                    if ($insertion === null) {
                        continue;
                    }
                    $toBefore = $sims[$toDriver];
                    $overBefore = (int)$toBefore['finish'] > $finishLimit || count($toIds) > $maxStops;
                    $overAfter = (int)$insertion['sim']['finish'] > $finishLimit || count($toIds) + 1 > $maxStops;
                    if (($overAfter && !$overBefore) || (int)$insertion['sim']['late_count'] > (int)$toBefore['late_count']) {
                        continue;
                    }
                    $net = $removal - (int)$insertion['delta'];
                    $threshold = ($overloaded && !$overAfter) ? 0 : (int)$th['move_net_minutes'];
                    if ($net < $threshold) {
                        continue;
                    }
                    if ($best === null || $net > $best['net']) {
                        $best = ['driver' => $toDriver, 'net' => $net];
                    }
                }
                if ($best !== null) {
                    $candidates[] = ['customer_id' => $customerId, 'driver' => (int)$best['driver'], 'net' => (int)$best['net']];
                }
            }
            usort($candidates, static fn(array $a, array $b): int => ($b['net'] <=> $a['net']) ?: ($a['customer_id'] <=> $b['customer_id']));
            foreach (array_slice($candidates, 0, 3) as $candidate) {
                $item = $moveItem(
                    $overloaded ? 'balance' : 'better_driver',
                    (int)$candidate['customer_id'],
                    (int)$fromDriver,
                    (int)$candidate['driver'],
                    ['overloaded' => $overloaded, 'from_finish' => (int)$fromSim['finish'], 'from_stops' => count($ids)]
                );
                if ($item !== null) {
                    $items[] = $item;
                    $handledMove[(int)$candidate['customer_id']] = true;
                }
            }
        }

        // 6. Stores the driver keeps reaching after their arrive-by time.
        foreach ($live as $driverId => $ids) {
            if (!isset($drivers[$driverId])) {
                continue;
            }
            $constraints = bakery_dm_constraints($model, $driverId, $day, $ids);
            foreach ($ids as $customerId) {
                $by = $windows['by'][$customerId] ?? null;
                if ($by === null) {
                    continue;
                }
                $list = array_values(array_filter(
                    $arrivals[$day][$customerId] ?? [],
                    static fn(array $visit): bool => (int)$visit['driver_id'] === (int)$driverId
                ));
                $visitCount = count($list);
                if ($visitCount < (int)$th['late_min_visits']) {
                    continue;
                }
                $lateMinutes = [];
                foreach ($list as $visit) {
                    if ((int)$visit['minutes'] > $by + (int)$th['late_grace_minutes']) {
                        $lateMinutes[] = (int)$visit['minutes'] - $by;
                    }
                }
                if (count($lateMinutes) / $visitCount < (float)$th['late_share']) {
                    continue;
                }
                $evidence = [
                    'by' => $by,
                    'late_visits' => count($lateMinutes),
                    'visits' => $visitCount,
                    'avg_late' => (int)round(array_sum($lateMinutes) / max(1, count($lateMinutes))),
                    'names' => [$customerId => $name($customerId)],
                ];
                if (isset($orderProposal[$driverId])) {
                    foreach ($orderProposal[$driverId]['sim']['stops'] as $stop) {
                        if ((int)$stop['customer_id'] === $customerId && (int)$stop['late'] === 0) {
                            continue 2;
                        }
                    }
                }
                $proposed = null;
                if (!$constraints['locked']) {
                    $without = array_values(array_filter($ids, static fn(int $id): bool => $id !== $customerId));
                    $bestCost = null;
                    for ($position = 0; $position <= count($without); $position++) {
                        $candidate = array_merge(array_slice($without, 0, $position), [$customerId], array_slice($without, $position));
                        if (bakery_dm_order_breaks_rules($candidate, $constraints)) {
                            continue;
                        }
                        $sim = bakery_dm_simulate($matrix, $candidate, $starts[$driverId], $windows);
                        $onTime = true;
                        foreach ($sim['stops'] as $stop) {
                            if ((int)$stop['customer_id'] === $customerId && (int)$stop['late'] > 0) {
                                $onTime = false;
                            }
                        }
                        if (!$onTime) {
                            continue;
                        }
                        $cost = bakery_dm_cost($sim);
                        if ($bestCost === null || $cost < $bestCost - 0.001) {
                            $bestCost = $cost;
                            $proposed = ['order' => $candidate, 'sim' => $sim];
                        }
                    }
                }
                if ($proposed !== null && $proposed['order'] === $ids) {
                    $proposed = null;
                }
                $item = [
                    'key' => 'late|' . $day . '|' . $customerId,
                    'kind' => 'late_window',
                    'day' => $day,
                    'driver_id' => (int)$driverId,
                    'customer_id' => $customerId,
                    'minutes_saved' => 0,
                    'score' => bakery_dm_score('late_window', 0, count($lateMinutes)),
                    'apply' => $proposed === null ? 'none' : 'standing_order',
                    'payload' => $evidence,
                ];
                if ($proposed !== null) {
                    $names = [];
                    foreach ($ids as $id) {
                        $names[$id] = $name($id);
                    }
                    $item['payload'] = array_merge($evidence, [
                        'current' => $ids,
                        'proposed' => $proposed['order'],
                        'moved' => bakery_dm_moved_stops($ids, $proposed['order']),
                        'names' => $names,
                        'current_minutes' => (int)$sims[$driverId]['total'],
                        'proposed_minutes' => (int)$proposed['sim']['total'],
                        'current_finish' => (int)$sims[$driverId]['finish'],
                        'proposed_finish' => (int)$proposed['sim']['finish'],
                    ]);
                }
                $items[] = $item;
            }
        }

        // 7. Stores skipped or not delivered most of the recent weeks.
        $recentDates = array_keys($routeDates[$day] ?? []);
        rsort($recentDates);
        $recentDates = array_slice($recentDates, 0, (int)$th['miss_window']);
        if (count($recentDates) >= (int)$th['miss_window']) {
            foreach ($live as $driverId => $ids) {
                foreach ($ids as $customerId) {
                    $missed = [];
                    foreach ($recentDates as $date) {
                        $status = $outcomes[$day][$customerId][$date] ?? null;
                        if ($status === 'cancelled' || $status === 'failed') {
                            $missed[] = $date;
                        }
                    }
                    if (count($missed) < (int)$th['miss_count']) {
                        continue;
                    }
                    sort($missed);
                    $items[] = [
                        'key' => 'misses|' . $day . '|' . $customerId,
                        'kind' => 'repeat_misses',
                        'day' => $day,
                        'driver_id' => (int)$driverId,
                        'customer_id' => $customerId,
                        'minutes_saved' => 0,
                        'score' => bakery_dm_score('repeat_misses', 0),
                        'apply' => 'none',
                        'payload' => [
                            'missed' => count($missed),
                            'of' => count($recentDates),
                            'dates' => $missed,
                            'names' => [$customerId => $name($customerId)],
                        ],
                    ];
                }
            }
        }
    }

    usort($items, static function (array $a, array $b): int {
        return ((int)$b['score'] <=> (int)$a['score']) ?: strcmp((string)$a['key'], (string)$b['key']);
    });
    return $items;
}

/**
 * Filter groups on the Suggestions tab.
 *
 * @return array<string, list<string>>
 */
function bakery_dm_kind_groups(): array
{
    return [
        'order' => ['faster_order', 'on_time_order', 'match_actual', 'follow_rules_order', 'late_window'],
        'driver' => ['usual_driver', 'follow_rules', 'better_driver', 'balance', 'route_store'],
        'store' => ['inactive_stop', 'repeat_misses'],
    ];
}

/**
 * One plain sentence for a suggestion, in the viewer's language. Not escaped.
 *
 * @param array<string, mixed> $suggestion
 * @param array<int, string> $driverNames
 */
function bakery_dm_suggestion_title(array $suggestion, array $driverNames): string
{
    $payload = (array)($suggestion['payload'] ?? []);
    $names = (array)($payload['names'] ?? []);
    $customerId = (int)($suggestion['customer_id'] ?? 0);
    $driverName = static function (int $id) use ($driverNames): string {
        return (string)($driverNames[$id] ?? ('#' . $id));
    };
    $kind = (string)($suggestion['kind'] ?? '');
    $params = [
        'driver' => $driverName((int)($suggestion['driver_id'] ?? 0)),
        'day' => bakery_dm_day_word((int)($suggestion['day'] ?? 0)),
        'store' => (string)($names[$customerId] ?? $names[(string)$customerId] ?? ('#' . $customerId)),
        'min' => bakery_dm_format_duration((int)($suggestion['minutes_saved'] ?? 0)),
        'from' => $driverName((int)($payload['from_driver_id'] ?? 0)),
        'to' => $driverName((int)($payload['to_driver_id'] ?? 0)),
        'time' => bakery_dm_format_clock(isset($payload['by']) ? (int)$payload['by'] : null),
        'late' => (int)($payload['late_visits'] ?? 0),
        'visits' => (int)($payload['visits'] ?? 0),
        'total' => (int)($payload['total'] ?? 0),
        'missed' => (int)($payload['missed'] ?? 0),
        'of' => (int)($payload['of'] ?? 0),
    ];
    if ($kind === 'usual_driver') {
        $params['visits'] = (int)($payload['visits'] ?? 0);
    }
    return bakery_t('delivery_manager.kind_title.' . $kind, $params);
}

/* ------------------------------------------------------------------ */
/* Suggestion ledger                                                   */
/* ------------------------------------------------------------------ */

/**
 * Everything the engine reads, from the database.
 *
 * @return array<string, mixed>
 */
function bakery_dm_load_data(PDO $db, string $today): array
{
    $th = bakery_dm_thresholds();
    $todayDate = new DateTimeImmutable($today);
    $from = $todayDate->modify('-' . (int)$th['lookback_days'] . ' days')->format('Y-m-d');
    $to = $todayDate->modify('-1 day')->format('Y-m-d');
    return [
        'model' => bakery_dm_model($db),
        'standing' => bakery_dm_standing_routes($db),
        'order_days' => bakery_dm_standing_order_days($db),
        'runs' => bakery_dm_history_runs($db, $from, $to),
        'drivers' => bakery_dm_active_drivers($db),
        'today' => $today,
        'history_from' => $from,
        'history_to' => $to,
    ];
}

/**
 * Changes when the standing routes, the rules, the time settings or the day change.
 * Hashes every row in PHP so a change past MySQL's GROUP_CONCAT cap still shows.
 */
function bakery_dm_signature(PDO $db, string $today): string
{
    $hash = hash_init('sha1');
    hash_update($hash, 'today:' . $today . "\n");
    if (table_exists($db, 'standing_routes')) {
        $order = column_exists($db, 'standing_routes', 'route_order') ? 'route_order' : '0';
        $stmt = $db->query(
            "SELECT id, day_of_week, driver_id, customer_id, COALESCE({$order}, '') AS route_order
             FROM standing_routes
             ORDER BY id"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            hash_update(
                $hash,
                's:' . (int)$row['id'] . ':' . (int)$row['day_of_week'] . ':' . (int)$row['driver_id']
                    . ':' . (int)$row['customer_id'] . ':' . (string)$row['route_order'] . "\n"
            );
        }
    }
    if (table_exists($db, 'delivery_route_rules')) {
        $stmt = $db->query('SELECT id, is_active, updated_at FROM delivery_route_rules ORDER BY id');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            hash_update(
                $hash,
                'r:' . (int)$row['id'] . ':' . (int)$row['is_active'] . ':' . (string)$row['updated_at'] . "\n"
            );
        }
    }
    if (table_exists($db, 'route_load_settings')) {
        $settings = $db->query('SELECT * FROM route_load_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        hash_update($hash, 't:' . (string)json_encode($settings) . "\n");
    }
    if (table_exists($db, 'customers')) {
        $row = $db->query('SELECT COUNT(*), SUM(is_active), MAX(id) FROM customers')->fetch(PDO::FETCH_NUM);
        hash_update($hash, 'c:' . (string)json_encode($row) . "\n");
    }
    return hash_final($hash);
}

function bakery_dm_refresh_lock_name(PDO $db): string
{
    $name = '';
    try {
        $name = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    } catch (Throwable $e) {
        error_log('delivery manager lock name: ' . $e->getMessage());
    }
    return substr('bakery_dm_refresh:' . $name, 0, 64);
}

function bakery_dm_refresh_acquire(PDO $db, int $waitSeconds = 0): bool
{
    try {
        $stmt = $db->prepare('SELECT GET_LOCK(?, ?)');
        $stmt->execute([bakery_dm_refresh_lock_name($db), max(0, $waitSeconds)]);
        return (string)$stmt->fetchColumn() === '1';
    } catch (Throwable $e) {
        error_log('delivery manager lock: ' . $e->getMessage());
        return false;
    }
}

function bakery_dm_refresh_release(PDO $db): void
{
    try {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([bakery_dm_refresh_lock_name($db)]);
    } catch (Throwable $e) {
        error_log('delivery manager unlock: ' . $e->getMessage());
    }
}

/** @return array<string, mixed>|null */
function bakery_dm_last_refresh(PDO $db): ?array
{
    if (!table_exists($db, 'delivery_route_refreshes')) {
        return null;
    }
    $row = $db->query('SELECT * FROM delivery_route_refreshes ORDER BY refreshed_at DESC, id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function bakery_dm_needs_refresh(PDO $db, string $today, ?string $now = null): bool
{
    $last = bakery_dm_last_refresh($db);
    if ($last === null) {
        return true;
    }
    $now = $now ?? date('Y-m-d H:i:s');
    $age = (strtotime($now) ?: 0) - (strtotime((string)$last['refreshed_at']) ?: 0);
    if ($age > (int)bakery_dm_thresholds()['refresh_hours'] * 3600) {
        return true;
    }
    return (string)$last['signature'] !== bakery_dm_signature($db, $today);
}

/**
 * Recompute suggestions and write the ledger. A dismissed suggestion stays
 * dismissed; a snoozed one returns after its date; one that no longer applies
 * is marked expired.
 *
 * @return array{persisted:bool, open:int, new:int, expired:int, items: list<array<string, mixed>>}
 */
function bakery_dm_suggestions_refresh(PDO $db, string $today, string $source, ?array $data = null): array
{
    $started = microtime(true);
    if (!bakery_dm_refresh_acquire($db, 0)) {
        return [
            'persisted' => false,
            'open' => bakery_dm_open_count($db),
            'new' => 0,
            'expired' => 0,
            'items' => [],
            'locked' => true,
        ];
    }
    try {
        return bakery_dm_suggestions_refresh_held($db, $today, $source, $data, $started);
    } finally {
        bakery_dm_refresh_release($db);
    }
}

/**
 * @param array<string, mixed>|null $data
 * @return array{persisted:bool, open:int, new:int, expired:int, items: list<array<string, mixed>>, locked?:bool}
 */
function bakery_dm_suggestions_refresh_held(PDO $db, string $today, string $source, ?array $data, float $started): array
{
    $data = $data ?? bakery_dm_load_data($db, $today);
    $items = bakery_dm_suggest($data);
    $ready = bakery_dm_ready($db);
    if (!$ready['suggestions']) {
        return ['persisted' => false, 'open' => count($items), 'new' => 0, 'expired' => 0, 'items' => $items];
    }
    $now = date('Y-m-d H:i:s');
    $existing = [];
    foreach ($db->query('SELECT id, suggestion_key, status, snooze_until FROM delivery_route_suggestions')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $existing[(string)$row['suggestion_key']] = $row;
    }
    $new = 0;
    $seen = [];
    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        $insert = $db->prepare(
            'INSERT INTO delivery_route_suggestions
                (suggestion_key, kind, day_of_week, driver_id, customer_id, minutes_saved, score, payload,
                 status, first_seen_at, last_seen_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'open\', ?, ?)'
        );
        $refreshOpen = $db->prepare(
            'UPDATE delivery_route_suggestions
             SET kind = ?, day_of_week = ?, driver_id = ?, customer_id = ?, minutes_saved = ?, score = ?, payload = ?,
                 last_seen_at = ?
             WHERE id = ?'
        );
        $reopen = $db->prepare(
            'UPDATE delivery_route_suggestions
             SET kind = ?, day_of_week = ?, driver_id = ?, customer_id = ?, minutes_saved = ?, score = ?, payload = ?,
                 status = \'open\', status_note = NULL, snooze_until = NULL, first_seen_at = ?, last_seen_at = ?,
                 decided_at = NULL, decided_by_user_id = NULL
             WHERE id = ?'
        );
        $touch = $db->prepare('UPDATE delivery_route_suggestions SET last_seen_at = ?, payload = ? WHERE id = ?');
        foreach ($items as $item) {
            $key = (string)$item['key'];
            $seen[$key] = true;
            $payload = (string)json_encode($item['payload'] + ['apply' => $item['apply']]);
            $fields = [
                (string)$item['kind'],
                $item['day'],
                $item['driver_id'],
                $item['customer_id'],
                (int)$item['minutes_saved'],
                (int)$item['score'],
                $payload,
            ];
            $row = $existing[$key] ?? null;
            if ($row === null) {
                $insert->execute(array_merge([$key], $fields, [$now, $now]));
                $new++;
                continue;
            }
            $status = (string)$row['status'];
            if ($status === 'open') {
                $refreshOpen->execute(array_merge($fields, [$now, (int)$row['id']]));
            } elseif ($status === 'snoozed') {
                $until = (string)($row['snooze_until'] ?? '');
                if ($until !== '' && $until <= $today) {
                    $reopen->execute(array_merge($fields, [$now, $now, (int)$row['id']]));
                    $new++;
                } else {
                    $touch->execute([$now, $payload, (int)$row['id']]);
                }
            } elseif ($status === 'dismissed') {
                $touch->execute([$now, $payload, (int)$row['id']]);
            } else {
                $reopen->execute(array_merge($fields, [$now, $now, (int)$row['id']]));
                $new++;
            }
        }
        $expired = 0;
        $expire = $db->prepare("UPDATE delivery_route_suggestions SET status = 'expired', decided_at = ? WHERE id = ?");
        foreach ($existing as $key => $row) {
            if (!isset($seen[$key]) && in_array((string)$row['status'], ['open', 'snoozed'], true)) {
                $expire->execute([$now, (int)$row['id']]);
                $expired++;
            }
        }
        $open = (int)$db->query("SELECT COUNT(*) FROM delivery_route_suggestions WHERE status = 'open'")->fetchColumn();
        if (table_exists($db, 'delivery_route_refreshes')) {
            $db->prepare(
                'INSERT INTO delivery_route_refreshes (source, signature, open_count, new_count, duration_ms, refreshed_at)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                substr($source, 0, 16),
                bakery_dm_signature($db, $today),
                $open,
                $new,
                (int)round((microtime(true) - $started) * 1000),
                $now,
            ]);
        }
        if ($own) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return ['persisted' => true, 'open' => $open, 'new' => $new, 'expired' => $expired, 'items' => $items];
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function bakery_dm_suggestion_from_row(array $row): array
{
    $payload = json_decode((string)($row['payload'] ?? ''), true);
    $payload = is_array($payload) ? $payload : [];
    return [
        'id' => (int)$row['id'],
        'key' => (string)$row['suggestion_key'],
        'kind' => (string)$row['kind'],
        'day' => $row['day_of_week'] === null ? null : (int)$row['day_of_week'],
        'driver_id' => $row['driver_id'] === null ? null : (int)$row['driver_id'],
        'customer_id' => $row['customer_id'] === null ? null : (int)$row['customer_id'],
        'minutes_saved' => (int)$row['minutes_saved'],
        'score' => (int)$row['score'],
        'apply' => (string)($payload['apply'] ?? 'none'),
        'payload' => $payload,
        'status' => (string)$row['status'],
        'status_note' => (string)($row['status_note'] ?? ''),
        'snooze_until' => (string)($row['snooze_until'] ?? ''),
        'first_seen_at' => (string)$row['first_seen_at'],
        'last_seen_at' => (string)$row['last_seen_at'],
        'decided_at' => (string)($row['decided_at'] ?? ''),
    ];
}

/**
 * @param list<string> $statuses
 * @return list<array<string, mixed>>
 */
function bakery_dm_suggestions_list(PDO $db, array $statuses = ['open']): array
{
    if (!table_exists($db, 'delivery_route_suggestions') || $statuses === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($statuses), '?'));
    $stmt = $db->prepare(
        "SELECT * FROM delivery_route_suggestions WHERE status IN ($placeholders)
         ORDER BY score DESC, minutes_saved DESC, id ASC"
    );
    $stmt->execute(array_values($statuses));
    return array_map('bakery_dm_suggestion_from_row', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function bakery_dm_open_count(PDO $db): int
{
    if (!table_exists($db, 'delivery_route_suggestions')) {
        return 0;
    }
    return (int)$db->query("SELECT COUNT(*) FROM delivery_route_suggestions WHERE status = 'open'")->fetchColumn();
}

/**
 * Move one store a place up (-1) or down (+1) in an order. No-op at the ends.
 *
 * @param list<int> $ids
 * @return list<int>
 */
function bakery_dm_nudge(array $ids, int $customerId, int $direction): array
{
    $ids = array_values(array_map('intval', $ids));
    $index = array_search($customerId, $ids, true);
    if ($index === false || $direction === 0) {
        return $ids;
    }
    $target = $index + ($direction < 0 ? -1 : 1);
    if ($target < 0 || $target >= count($ids)) {
        return $ids;
    }
    [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
    return $ids;
}

/** @return array<string, mixed>|null */
function bakery_dm_suggestion_find(PDO $db, int $id): ?array
{
    if (!table_exists($db, 'delivery_route_suggestions') || $id <= 0) {
        return null;
    }
    $stmt = $db->prepare('SELECT * FROM delivery_route_suggestions WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? bakery_dm_suggestion_from_row($row) : null;
}

/**
 * Not now (snooze), don't suggest again (dismiss), or bring back (reopen).
 */
function bakery_dm_suggestion_decide(PDO $db, int $id, string $decision, string $note, ?int $userId, string $today): void
{
    bakery_require_role(['administrator', 'manager']);
    $suggestion = bakery_dm_suggestion_find($db, $id);
    if ($suggestion === null) {
        throw new RuntimeException(bakery_t('delivery_manager.error.suggestion_missing'));
    }
    $note = trim($note);
    $note = function_exists('mb_substr') ? mb_substr($note, 0, 500) : substr($note, 0, 500);
    $now = date('Y-m-d H:i:s');
    if ($decision === 'snooze') {
        $until = (new DateTimeImmutable($today))->modify('+' . (int)bakery_dm_thresholds()['snooze_days'] . ' days')->format('Y-m-d');
        $db->prepare(
            "UPDATE delivery_route_suggestions SET status = 'snoozed', snooze_until = ?, status_note = ?, decided_at = ?, decided_by_user_id = ? WHERE id = ?"
        )->execute([$until, $note === '' ? null : $note, $now, $userId, $id]);
        return;
    }
    if ($decision === 'dismiss') {
        $db->prepare(
            "UPDATE delivery_route_suggestions SET status = 'dismissed', snooze_until = NULL, status_note = ?, decided_at = ?, decided_by_user_id = ? WHERE id = ?"
        )->execute([$note === '' ? null : $note, $now, $userId, $id]);
        return;
    }
    if ($decision === 'reopen') {
        $db->prepare(
            "UPDATE delivery_route_suggestions SET status = 'open', snooze_until = NULL, status_note = NULL, decided_at = NULL, decided_by_user_id = NULL, first_seen_at = ? WHERE id = ?"
        )->execute([$now, $id]);
        return;
    }
    throw new InvalidArgumentException(bakery_t('delivery_manager.error.decision'));
}

/* ------------------------------------------------------------------ */
/* Writes: standing routes and the routes already built                */
/* ------------------------------------------------------------------ */

/** @param array<string, mixed> $change */
function bakery_dm_log_change(PDO $db, array $change): void
{
    if (!table_exists($db, 'delivery_route_changes')) {
        return;
    }
    $json = static function ($value): ?string {
        return $value === null ? null : (string)json_encode($value);
    };
    $summary = (string)($change['summary'] ?? '');
    $summary = function_exists('mb_substr') ? mb_substr($summary, 0, 500) : substr($summary, 0, 500);
    $db->prepare(
        'INSERT INTO delivery_route_changes
            (change_kind, day_of_week, driver_id, customer_id, delivery_date, suggestion_id,
             before_json, after_json, minutes_before, minutes_after, summary, user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        substr((string)$change['change_kind'], 0, 32),
        $change['day_of_week'] ?? null,
        $change['driver_id'] ?? null,
        $change['customer_id'] ?? null,
        $change['delivery_date'] ?? null,
        $change['suggestion_id'] ?? null,
        $json($change['before'] ?? null),
        $json($change['after'] ?? null),
        $change['minutes_before'] ?? null,
        $change['minutes_after'] ?? null,
        $summary,
        $change['user_id'] ?? null,
    ]);
}

/** @return list<array<string, mixed>> */
function bakery_dm_changes_recent(PDO $db, int $limit = 40): array
{
    if (!table_exists($db, 'delivery_route_changes')) {
        return [];
    }
    $limit = max(1, min(200, $limit));
    $rows = $db->query("SELECT * FROM delivery_route_changes ORDER BY created_at DESC, id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['before'] = json_decode((string)($row['before_json'] ?? ''), true);
        $row['after'] = json_decode((string)($row['after_json'] ?? ''), true);
    }
    unset($row);
    return $rows;
}

/**
 * Projected minutes for one standing route, for the change log and the Routes tab.
 *
 * @param array<string, mixed> $model
 * @param list<int> $ids
 * @param list<array<string, mixed>> $runs this driver's runs on this weekday
 */
function bakery_dm_route_projection(array $model, int $day, array $ids, array $runs = []): array
{
    $live = array_values(array_filter($ids, static function (int $id) use ($model): bool {
        return !isset($model['customers'][$id]) || !empty($model['customers'][$id]['active']);
    }));
    $matrix = bakery_dm_matrix($model, $live);
    $windows = bakery_dm_windows($model, $live, $day);
    $start = bakery_dm_typical_start($model, $matrix, $runs, $live);
    $sim = bakery_dm_simulate($matrix, $live, $start, $windows);
    $sim['matrix'] = $matrix;
    $sim['windows'] = $windows;
    $sim['live'] = $live;
    return $sim;
}

/**
 * Put dated stops in the new standing order. Stops that are not on the
 * standing route keep their own slots, so one-off and carried stops stay put.
 *
 * @param list<array{daily_order_id:int, customer_id:int}> $datedStops in route order
 * @param list<int> $standingOrder
 * @return list<int> daily order ids
 */
function bakery_dm_merge_dated_order(array $datedStops, array $standingOrder): array
{
    $rank = array_flip(array_values($standingOrder));
    $standingStops = [];
    foreach ($datedStops as $stop) {
        if (isset($rank[(int)$stop['customer_id']])) {
            $standingStops[] = $stop;
        }
    }
    usort($standingStops, static function (array $a, array $b) use ($rank): int {
        return $rank[(int)$a['customer_id']] <=> $rank[(int)$b['customer_id']];
    });
    $out = [];
    $next = 0;
    foreach ($datedStops as $stop) {
        if (isset($rank[(int)$stop['customer_id']])) {
            $out[] = (int)$standingStops[$next]['daily_order_id'];
            $next++;
        } else {
            $out[] = (int)$stop['daily_order_id'];
        }
    }
    return $out;
}

/**
 * Upcoming dates (after today, within the build horizon) on this weekday.
 *
 * @return list<string>
 */
function bakery_dm_upcoming_dates(string $today, int $day, int $horizonDays = 8): array
{
    $out = [];
    $date = new DateTimeImmutable($today);
    for ($i = 1; $i <= $horizonDays; $i++) {
        $candidate = $date->modify('+' . $i . ' days');
        if ((int)$candidate->format('N') === $day) {
            $out[] = $candidate->format('Y-m-d');
        }
    }
    return $out;
}

/** @return list<array{daily_order_id:int, customer_id:int, status:string}> */
function bakery_dm_dated_stops(PDO $db, int $driverId, string $date): array
{
    $stmt = $db->prepare(
        'SELECT doa.daily_order_id, o.customer_id, doa.delivery_status
         FROM daily_order_assignments doa
         JOIN daily_orders o ON o.id = doa.daily_order_id
         WHERE doa.driver_id = ? AND doa.delivery_date = ?
         ORDER BY doa.route_order, doa.id'
    );
    $stmt->execute([$driverId, $date]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = [
            'daily_order_id' => (int)$row['daily_order_id'],
            'customer_id' => (int)$row['customer_id'],
            'status' => (string)$row['delivery_status'],
        ];
    }
    return $out;
}

/**
 * Carry a standing stop order to routes already built for later dates.
 * Returns how many dated routes changed.
 *
 * @param list<int> $standingOrder
 */
function bakery_dm_reorder_built_routes(PDO $db, int $driverId, int $day, array $standingOrder, string $today): int
{
    if (!table_exists($db, 'daily_order_assignments')) {
        return 0;
    }
    $changed = 0;
    foreach (bakery_dm_upcoming_dates($today, $day) as $date) {
        $stops = bakery_dm_dated_stops($db, $driverId, $date);
        $open = array_values(array_filter($stops, static function (array $stop): bool {
            return !in_array($stop['status'], ['delivered', 'cancelled', 'in_transit'], true);
        }));
        if (count($open) < 2) {
            continue;
        }
        $ordered = bakery_dm_merge_dated_order($open, $standingOrder);
        $currentIds = array_map(static fn(array $stop): int => (int)$stop['daily_order_id'], $open);
        if ($ordered === $currentIds) {
            continue;
        }
        try {
            bakery_driver_reorder_remaining_stops($db, $driverId, $date, $ordered);
            $changed++;
        } catch (Throwable $e) {
            error_log('delivery manager reorder ' . $date . ': ' . $e->getMessage());
        }
    }
    return $changed;
}

/**
 * Move a store's stop on built routes for later dates, then put it where the
 * new standing order wants it. Returns how many dated routes changed.
 *
 * @param list<int> $toStandingOrder
 */
function bakery_dm_move_built_routes(PDO $db, int $customerId, int $fromDriverId, int $toDriverId, int $day, array $toStandingOrder, string $today): int
{
    if (!table_exists($db, 'daily_order_assignments') || $fromDriverId <= 0) {
        return 0;
    }
    $changed = 0;
    foreach (bakery_dm_upcoming_dates($today, $day) as $date) {
        $target = null;
        foreach (bakery_dm_dated_stops($db, $fromDriverId, $date) as $stop) {
            if ((int)$stop['customer_id'] === $customerId && in_array($stop['status'], ['pending', 'failed'], true)) {
                $target = $stop;
                break;
            }
        }
        if ($target === null) {
            continue;
        }
        try {
            bakery_driver_transfer_assignments($db, [(int)$target['daily_order_id']], $toDriverId, $date, $fromDriverId);
            $changed++;
            $open = array_values(array_filter(bakery_dm_dated_stops($db, $toDriverId, $date), static function (array $stop): bool {
                return !in_array($stop['status'], ['delivered', 'cancelled', 'in_transit'], true);
            }));
            if (count($open) >= 2) {
                bakery_driver_reorder_remaining_stops($db, $toDriverId, $date, bakery_dm_merge_dated_order($open, $toStandingOrder));
            }
        } catch (Throwable $e) {
            error_log('delivery manager move ' . $date . ': ' . $e->getMessage());
        }
    }
    return $changed;
}

/**
 * Save one driver's standing stop order (Routes tab and order suggestions).
 * Stores that are on the route but not in $order (inactive ones) keep their
 * relative order after the others.
 *
 * @param list<int> $order
 * @return array{built:int, minutes_before:int, minutes_after:int}
 */
function bakery_dm_save_route_order(PDO $db, int $driverId, int $day, array $order, bool $alsoBuilt, ?int $userId, string $today, ?int $suggestionId = null, string $kind = 'reorder'): array
{
    bakery_require_role(['administrator', 'manager']);
    $standing = bakery_dm_standing_routes($db);
    $current = array_values($standing['routes'][$day][$driverId] ?? []);
    if ($current === []) {
        throw new RuntimeException(bakery_t('delivery_manager.error.route_empty'));
    }
    $order = array_values(array_unique(array_map('intval', $order)));
    $currentSet = array_flip($current);
    foreach ($order as $customerId) {
        if (!isset($currentSet[$customerId])) {
            throw new RuntimeException(bakery_t('delivery_manager.error.route_changed'));
        }
    }
    $final = $order;
    $inOrder = array_flip($order);
    foreach ($current as $customerId) {
        if (!isset($inOrder[$customerId])) {
            $final[] = $customerId;
        }
    }
    $model = bakery_dm_model($db);
    $before = bakery_dm_route_projection($model, $day, $current);
    $after = bakery_dm_route_projection($model, $day, $final);
    bakery_standing_route_save_order($db, $driverId, $day, $final);
    bakery_dm_log_change($db, [
        'change_kind' => $kind,
        'day_of_week' => $day,
        'driver_id' => $driverId,
        'suggestion_id' => $suggestionId,
        'before' => $current,
        'after' => $final,
        'minutes_before' => (int)$before['total'],
        'minutes_after' => (int)$after['total'],
        'summary' => bakery_t('delivery_manager.change.reorder', [
            'driver' => bakery_dm_all_driver_names($db)[$driverId] ?? ('#' . $driverId),
            'day' => bakery_dm_day_word($day),
            'before' => bakery_dm_format_duration((int)$before['total']),
            'after' => bakery_dm_format_duration((int)$after['total']),
        ]),
        'user_id' => $userId,
    ]);
    $built = $alsoBuilt ? bakery_dm_reorder_built_routes($db, $driverId, $day, $final, $today) : 0;
    return ['built' => $built, 'minutes_before' => (int)$before['total'], 'minutes_after' => (int)$after['total']];
}

/**
 * Give a store to another driver on one weekday, at the cheapest place in
 * that driver's route (or the position the caller asks for).
 *
 * @param list<int>|null $toOrder full target order with the store in it
 * @return array{built:int, position:int}
 */
function bakery_dm_move_store(PDO $db, int $customerId, int $day, int $toDriverId, bool $alsoBuilt, ?int $userId, string $today, ?array $toOrder = null, ?int $suggestionId = null, string $kind = 'move'): array
{
    bakery_require_role(['administrator', 'manager']);
    $standing = bakery_dm_standing_routes($db);
    $fromDriverId = (int)($standing['by_customer'][$day][$customerId] ?? 0);
    if ($fromDriverId === $toDriverId) {
        throw new RuntimeException(bakery_t('delivery_manager.error.same_driver'));
    }
    $model = bakery_dm_model($db);
    $toBefore = array_values($standing['routes'][$day][$toDriverId] ?? []);
    if ($toOrder === null || array_diff($toOrder, array_merge($toBefore, [$customerId])) !== [] || count(array_unique($toOrder)) !== count($toBefore) + 1) {
        $live = array_values(array_filter($toBefore, static function (int $id) use ($model): bool {
            return !isset($model['customers'][$id]) || !empty($model['customers'][$id]['active']);
        }));
        $matrix = bakery_dm_matrix($model, array_merge($live, [$customerId]));
        $windows = bakery_dm_windows($model, array_merge($live, [$customerId]), $day);
        $start = bakery_dm_typical_start($model, $matrix, [], $live);
        $insertion = bakery_dm_best_insertion(
            $matrix,
            $live,
            $customerId,
            $start,
            $windows,
            bakery_dm_constraints($model, $toDriverId, $day, array_merge($live, [$customerId]))
        );
        $toOrder = $insertion !== null ? $insertion['order'] : array_merge($live, [$customerId]);
        foreach ($toBefore as $id) {
            if (!in_array($id, $toOrder, true)) {
                $toOrder[] = $id;
            }
        }
    }
    $fromBefore = $fromDriverId > 0 ? array_values($standing['routes'][$day][$fromDriverId] ?? []) : [];
    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        bakery_standing_route_save($db, $customerId, $toDriverId, $day);
        bakery_standing_route_save_order($db, $toDriverId, $day, $toOrder);
        if ($own) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    $names = bakery_dm_all_driver_names($db);
    $customerName = (string)($model['customers'][$customerId]['name'] ?? ('#' . $customerId));
    bakery_dm_log_change($db, [
        'change_kind' => $kind,
        'day_of_week' => $day,
        'driver_id' => $toDriverId,
        'customer_id' => $customerId,
        'suggestion_id' => $suggestionId,
        'before' => ['from_driver_id' => $fromDriverId, 'from' => $fromBefore, 'to' => $toBefore],
        'after' => ['to_driver_id' => $toDriverId, 'to' => $toOrder],
        'summary' => $fromDriverId > 0
            ? bakery_t('delivery_manager.change.move', [
                'store' => $customerName,
                'from' => $names[$fromDriverId] ?? ('#' . $fromDriverId),
                'to' => $names[$toDriverId] ?? ('#' . $toDriverId),
                'day' => bakery_dm_day_word($day),
            ])
            : bakery_t('delivery_manager.change.add', [
                'store' => $customerName,
                'to' => $names[$toDriverId] ?? ('#' . $toDriverId),
                'day' => bakery_dm_day_word($day),
            ]),
        'user_id' => $userId,
    ]);
    $built = $alsoBuilt && $fromDriverId > 0
        ? bakery_dm_move_built_routes($db, $customerId, $fromDriverId, $toDriverId, $day, $toOrder, $today)
        : 0;
    return ['built' => $built, 'position' => (int)array_search($customerId, $toOrder, true) + 1];
}

function bakery_dm_remove_store(PDO $db, int $customerId, int $day, ?int $userId, ?int $suggestionId = null): void
{
    bakery_require_role(['administrator', 'manager']);
    $standing = bakery_dm_standing_routes($db);
    $fromDriverId = (int)($standing['by_customer'][$day][$customerId] ?? 0);
    if ($fromDriverId <= 0) {
        throw new RuntimeException(bakery_t('delivery_manager.error.not_on_route'));
    }
    bakery_standing_route_save($db, $customerId, 0, $day);
    $stmt = $db->prepare('SELECT name FROM customers WHERE id = ?');
    $stmt->execute([$customerId]);
    bakery_dm_log_change($db, [
        'change_kind' => 'remove',
        'day_of_week' => $day,
        'driver_id' => $fromDriverId,
        'customer_id' => $customerId,
        'suggestion_id' => $suggestionId,
        'before' => $standing['routes'][$day][$fromDriverId] ?? [],
        'summary' => bakery_t('delivery_manager.change.remove', [
            'store' => (string)($stmt->fetchColumn() ?: ('#' . $customerId)),
            'from' => bakery_dm_all_driver_names($db)[$fromDriverId] ?? ('#' . $fromDriverId),
            'day' => bakery_dm_day_word($day),
        ]),
        'user_id' => $userId,
    ]);
}

/**
 * Apply one open suggestion through the writers above. Refuses a suggestion
 * whose route changed since it was made.
 *
 * @return array{message:string, built:int}
 */
function bakery_dm_suggestion_apply(PDO $db, int $id, bool $alsoBuilt, ?int $userId, string $today): array
{
    bakery_require_role(['administrator', 'manager']);
    $suggestion = bakery_dm_suggestion_find($db, $id);
    if ($suggestion === null || !in_array($suggestion['status'], ['open', 'snoozed'], true)) {
        throw new RuntimeException(bakery_t('delivery_manager.error.suggestion_missing'));
    }
    $payload = $suggestion['payload'];
    $day = (int)$suggestion['day'];
    $built = 0;
    $standing = bakery_dm_standing_routes($db);
    switch ($suggestion['apply']) {
        case 'standing_order':
            $driverId = (int)$suggestion['driver_id'];
            $model = bakery_dm_model($db);
            $currentLive = array_values(array_filter(
                $standing['routes'][$day][$driverId] ?? [],
                static fn(int $cid): bool => !isset($model['customers'][$cid]) || !empty($model['customers'][$cid]['active'])
            ));
            if ($currentLive !== array_map('intval', (array)($payload['current'] ?? []))) {
                throw new RuntimeException(bakery_t('delivery_manager.error.route_changed'));
            }
            $result = bakery_dm_save_route_order(
                $db,
                $driverId,
                $day,
                array_map('intval', (array)$payload['proposed']),
                $alsoBuilt,
                $userId,
                $today,
                $id,
                'suggestion_reorder'
            );
            $built = $result['built'];
            break;
        case 'move_driver':
            $customerId = (int)$suggestion['customer_id'];
            $from = (int)($payload['from_driver_id'] ?? 0);
            $currentDriver = (int)($standing['by_customer'][$day][$customerId] ?? 0);
            if ($currentDriver !== $from) {
                throw new RuntimeException(bakery_t('delivery_manager.error.route_changed'));
            }
            $result = bakery_dm_move_store(
                $db,
                $customerId,
                $day,
                (int)$payload['to_driver_id'],
                $alsoBuilt,
                $userId,
                $today,
                null,
                $id,
                $from > 0 ? 'suggestion_move' : 'suggestion_add'
            );
            $built = $result['built'];
            break;
        case 'remove_route':
            bakery_dm_remove_store($db, (int)$suggestion['customer_id'], $day, $userId, $id);
            break;
        default:
            throw new RuntimeException(bakery_t('delivery_manager.error.not_appliable'));
    }
    $db->prepare(
        "UPDATE delivery_route_suggestions SET status = 'applied', decided_at = ?, decided_by_user_id = ? WHERE id = ?"
    )->execute([date('Y-m-d H:i:s'), $userId, $id]);
    return [
        'message' => $built > 0
            ? bakery_t_count('delivery_manager.flash.applied_built_one', 'delivery_manager.flash.applied_built', $built)
            : bakery_t('delivery_manager.flash.applied'),
        'built' => $built,
    ];
}

/* ------------------------------------------------------------------ */
/* One day: plan against actual                                        */
/* ------------------------------------------------------------------ */

/**
 * What should happen and what happened on one date, per driver.
 *
 * @param array<string, mixed> $model
 * @param array<string, mixed> $standing
 * @param array<int, string> $driverNames
 * @return array<string, mixed>
 */
function bakery_dm_day_report(PDO $db, string $date, string $today, array $model, array $standing, array $driverNames, ?string $now = null): array
{
    $day = bakery_dm_day_of_date($date);
    $runs = bakery_dm_history_runs($db, $date, $date);
    $th = bakery_dm_thresholds();
    $byCustomer = (array)($standing['by_customer'][$day] ?? []);
    $onAnyRoute = [];
    foreach ($runs as $run) {
        foreach ($run['stops'] as $stop) {
            $onAnyRoute[(int)$stop['customer_id']] = (int)$run['driver_id'];
        }
    }
    $allIds = array_keys($onAnyRoute);
    foreach ($byCustomer as $customerId => $driverId) {
        $allIds[] = (int)$customerId;
    }
    $matrix = bakery_dm_matrix($model, $allIds);
    $windows = bakery_dm_windows($model, $allIds, $day);
    $nowMinutes = bakery_dm_clock_to_minutes($now ?? date('H:i:s'));
    $drivers = [];
    $totals = ['stops' => 0, 'delivered' => 0, 'open' => 0, 'skipped' => 0, 'failed' => 0, 'late' => 0, 'missing' => 0, 'off_plan' => 0];

    $driverIds = [];
    foreach ($runs as $run) {
        $driverIds[(int)$run['driver_id']] = true;
    }
    foreach ((array)($standing['routes'][$day] ?? []) as $driverId => $ids) {
        $driverIds[(int)$driverId] = true;
    }

    foreach (array_keys($driverIds) as $driverId) {
        $run = $runs[$date . '|' . $driverId] ?? null;
        $standingIds = array_values((array)($standing['routes'][$day][$driverId] ?? []));
        $standingPos = array_flip($standingIds);
        $stops = [];
        $actualPos = [];
        if ($run !== null) {
            foreach ($run['actual'] as $index => $customerId) {
                $actualPos[(int)$customerId] = $index + 1;
            }
            $plannedIndex = 0;
            foreach ($run['stops'] as $stop) {
                $customerId = (int)$stop['customer_id'];
                $status = (string)$stop['status'];
                $skipped = $status === 'cancelled' || $status === 'rescheduled';
                if (!$skipped) {
                    $plannedIndex++;
                }
                $arrivalMinutes = bakery_dm_clock_to_minutes($stop['arrival'] ?? $stop['close']);
                $by = $windows['by'][$customerId] ?? null;
                $after = $windows['after'][$customerId] ?? null;
                $lateBy = ($by !== null && $arrivalMinutes !== null && $arrivalMinutes > $by + (int)$th['late_grace_minutes'])
                    ? $arrivalMinutes - $by
                    : 0;
                $standingDriver = (int)($byCustomer[$customerId] ?? 0);
                $flags = [];
                if ($standingDriver === 0) {
                    $flags[] = 'not_standing';
                } elseif ($standingDriver !== $driverId) {
                    $flags[] = 'other_driver';
                }
                if ((int)$stop['photo_driver_id'] > 0 && (int)$stop['photo_driver_id'] !== $driverId) {
                    $flags[] = 'delivered_by_other';
                }
                if ($lateBy > 0) {
                    $flags[] = 'late';
                }
                if (isset($actualPos[$customerId]) && !$skipped && abs($actualPos[$customerId] - $plannedIndex) >= 2) {
                    $flags[] = 'out_of_order';
                }
                $stops[] = [
                    'customer_id' => $customerId,
                    'daily_order_id' => (int)$stop['daily_order_id'],
                    'name' => (string)($model['customers'][$customerId]['name'] ?? ('#' . $customerId)),
                    'zone' => (string)($model['customers'][$customerId]['zone'] ?? ''),
                    'planned_pos' => $skipped ? null : $plannedIndex,
                    'standing_pos' => isset($standingPos[$customerId]) ? $standingPos[$customerId] + 1 : null,
                    'actual_pos' => $actualPos[$customerId] ?? null,
                    'status' => $status,
                    'arrival' => $stop['arrival'],
                    'close' => $stop['close'],
                    'arrival_minutes' => $arrivalMinutes,
                    'by' => $by,
                    'after' => $after,
                    'late_by' => $lateBy,
                    'standing_driver_id' => $standingDriver,
                    'photo_driver_id' => (int)$stop['photo_driver_id'],
                    'flags' => $flags,
                ];
                $totals['stops'] += $skipped ? 0 : 1;
                if ($status === 'delivered') {
                    $totals['delivered']++;
                } elseif ($status === 'failed') {
                    $totals['failed']++;
                } elseif ($skipped) {
                    $totals['skipped']++;
                } else {
                    $totals['open']++;
                }
                if ($lateBy > 0) {
                    $totals['late']++;
                }
                if (in_array('not_standing', $flags, true) || in_array('other_driver', $flags, true)) {
                    $totals['off_plan']++;
                }
            }
        }
        $missing = [];
        foreach ($standingIds as $customerId) {
            if (isset($onAnyRoute[$customerId])) {
                continue;
            }
            $customer = $model['customers'][$customerId] ?? null;
            if (!is_array($customer) || empty($customer['active'])) {
                continue;
            }
            $missing[] = [
                'customer_id' => (int)$customerId,
                'name' => (string)$customer['name'],
                'zone' => (string)$customer['zone'],
            ];
        }
        $totals['missing'] += count($missing);

        $plannedIds = $run !== null ? $run['planned'] : [];
        $clockIn = $run !== null && $run['clock_in'] !== null ? bakery_dm_clock_to_minutes($run['clock_in']) : null;
        $firstVisit = $run !== null && $run['first_at'] !== null ? bakery_dm_clock_to_minutes($run['first_at']) : null;
        $firstLeg = $plannedIds !== [] ? (int)($matrix['drive'][0][(int)$plannedIds[0]] ?? 0) : 0;
        // The plan starts when the driver really started, so plan and reality line up.
        $start = $firstVisit !== null
            ? max(0, $firstVisit - $firstLeg)
            : ($clockIn ?? bakery_route_load_clock_minutes((string)$model['settings']['route_start']));
        $projected = $plannedIds !== [] ? bakery_dm_simulate($matrix, $plannedIds, $start, $windows) : null;
        if ($projected !== null) {
            // First stop to last stop, the same span as the real time.
            $projected['span'] = (int)$projected['finish'] - (int)($projected['stops'][0]['arrive'] ?? $projected['start']);
        }

        $better = null;
        if ($run !== null && $date >= $today) {
            $openIds = [];
            $openOrders = [];
            $lastDone = 0;
            foreach ($run['stops'] as $stop) {
                if (in_array($stop['status'], ['pending', 'failed'], true)) {
                    $openIds[] = (int)$stop['customer_id'];
                    $openOrders[(int)$stop['customer_id']] = (int)$stop['daily_order_id'];
                }
            }
            if ($run['actual'] !== []) {
                $lastDone = (int)$run['actual'][count($run['actual']) - 1];
            }
            if (count($openIds) >= 3) {
                $openStart = ($date === $today && $nowMinutes !== null) ? max($start, $nowMinutes) : $start;
                $subMatrix = $matrix;
                if ($lastDone > 0) {
                    foreach ($openIds as $customerId) {
                        $subMatrix['drive'][0][$customerId] = (int)($matrix['drive'][$lastDone][$customerId] ?? $subMatrix['drive'][0][$customerId] ?? 0);
                    }
                }
                $constraints = bakery_dm_constraints($model, $driverId, $day, $openIds);
                if (!$constraints['locked']) {
                    $currentOpen = bakery_dm_simulate($subMatrix, $openIds, $openStart, $windows);
                    $opt = bakery_dm_optimize($subMatrix, $openIds, $openStart, $windows, $constraints, microtime(true) + (float)$th['route_budget_seconds']);
                    $saving = (int)$currentOpen['total'] - (int)$opt['sim']['total'];
                    if ($opt['order'] !== $openIds && $saving >= (int)$th['today_min_saving'] && (int)$opt['sim']['late_count'] <= (int)$currentOpen['late_count']) {
                        $better = [
                            'order' => $opt['order'],
                            'daily_order_ids' => array_map(static fn(int $cid): int => $openOrders[$cid], $opt['order']),
                            'current' => $openIds,
                            'saving' => $saving,
                            'finish_before' => (int)$currentOpen['finish'],
                            'finish_after' => (int)$opt['sim']['finish'],
                        ];
                    }
                }
            }
        }

        $drivers[$driverId] = [
            'driver_id' => $driverId,
            'name' => (string)($driverNames[$driverId] ?? ('#' . $driverId)),
            'built' => $run !== null,
            'standing_ids' => $standingIds,
            'stops' => $stops,
            'missing' => $missing,
            'counts' => $run !== null ? $run['counts'] : ['planned' => 0, 'delivered' => 0, 'failed' => 0, 'skipped' => 0, 'open' => 0],
            'actual' => $run !== null ? $run['actual'] : [],
            'planned' => $plannedIds,
            'first_at' => $run['first_at'] ?? null,
            'last_at' => $run['last_at'] ?? null,
            'minutes' => $run['minutes'] ?? null,
            'clock_in' => $run['clock_in'] ?? null,
            'agreement' => $run['agreement'] ?? null,
            'projected' => $projected,
            'better' => $better,
        ];
    }
    uasort($drivers, static function (array $a, array $b): int {
        return strcasecmp((string)$a['name'], (string)$b['name']);
    });
    return ['date' => $date, 'day' => $day, 'drivers' => $drivers, 'totals' => $totals];
}

/**
 * Reorder the open stops of one built route (Today tab). Checks the open
 * stops are the ones the suggestion saw.
 *
 * @param list<int> $dailyOrderIds
 */
function bakery_dm_apply_day_reorder(PDO $db, int $driverId, string $date, array $dailyOrderIds, ?int $userId): void
{
    bakery_require_role(['administrator', 'manager']);
    $dailyOrderIds = array_values(array_unique(array_map('intval', $dailyOrderIds)));
    $open = array_values(array_filter(bakery_dm_dated_stops($db, $driverId, $date), static function (array $stop): bool {
        return in_array($stop['status'], ['pending', 'failed'], true);
    }));
    $openIds = array_map(static fn(array $stop): int => (int)$stop['daily_order_id'], $open);
    $sortedOpen = $openIds;
    $sortedNew = $dailyOrderIds;
    sort($sortedOpen);
    sort($sortedNew);
    if ($sortedOpen !== $sortedNew) {
        throw new RuntimeException(bakery_t('delivery_manager.error.route_changed'));
    }
    bakery_driver_reorder_remaining_stops($db, $driverId, $date, $dailyOrderIds);
    bakery_dm_log_change($db, [
        'change_kind' => 'day_reorder',
        'day_of_week' => bakery_dm_day_of_date($date),
        'driver_id' => $driverId,
        'delivery_date' => $date,
        'before' => $openIds,
        'after' => $dailyOrderIds,
        'summary' => bakery_t('delivery_manager.change.day_reorder', [
            'driver' => bakery_dm_all_driver_names($db)[$driverId] ?? ('#' . $driverId),
            'date' => $date,
        ]),
        'user_id' => $userId,
    ]);
}

/* ------------------------------------------------------------------ */
/* History                                                             */
/* ------------------------------------------------------------------ */

/**
 * Route by route for a range, plus per driver and weekday averages.
 *
 * @param array<string, array<string, mixed>> $runs
 * @param array<string, mixed> $model
 * @return array{rows: list<array<string, mixed>>, groups: list<array<string, mixed>>}
 */
function bakery_dm_history_report(array $runs, array $model): array
{
    $th = bakery_dm_thresholds();
    $rows = [];
    $groups = [];
    foreach ($runs as $run) {
        $day = (int)$run['day'];
        $ids = $run['planned'];
        $matrix = bakery_dm_matrix($model, $ids);
        $windows = bakery_dm_windows($model, $ids, $day);
        $late = 0;
        $timedWindow = 0;
        foreach ($run['stops'] as $stop) {
            $by = $windows['by'][(int)$stop['customer_id']] ?? null;
            $at = bakery_dm_clock_to_minutes($stop['arrival'] ?? $stop['close']);
            if ($by === null || $at === null) {
                continue;
            }
            $timedWindow++;
            if ($at > $by + (int)$th['late_grace_minutes']) {
                $late++;
            }
        }
        $start = $run['first_at'] !== null ? (int)bakery_dm_clock_to_minutes($run['first_at']) : bakery_route_load_clock_minutes((string)$model['settings']['route_start']);
        $projected = $ids !== [] ? bakery_dm_simulate($matrix, $ids, $start - (int)($matrix['drive'][0][$ids[0]] ?? 0), $windows) : null;
        $row = [
            'date' => (string)$run['date'],
            'day' => $day,
            'driver_id' => (int)$run['driver_id'],
            'counts' => $run['counts'],
            'first_at' => $run['first_at'],
            'last_at' => $run['last_at'],
            'minutes' => $run['minutes'],
            'projected_minutes' => $projected !== null ? (int)$projected['finish'] - (int)($projected['stops'][0]['arrive'] ?? $projected['start']) : null,
            'late' => $late,
            'timed_window' => $timedWindow,
            'agreement' => $run['agreement'],
        ];
        $rows[] = $row;
        $key = (int)$run['driver_id'] . '|' . $day;
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'driver_id' => (int)$run['driver_id'],
                'day' => $day,
                'runs' => 0,
                'stops' => 0,
                'delivered' => 0,
                'minutes' => [],
                'projected' => [],
                'late' => 0,
                'timed_window' => 0,
                'agreement' => [],
            ];
        }
        $group = &$groups[$key];
        $group['runs']++;
        // Skipped stops count: a store skipped every week should not read as 100% delivered.
        $group['stops'] += (int)$run['counts']['planned'] + (int)$run['counts']['skipped'];
        $group['delivered'] += (int)$run['counts']['delivered'];
        if ($run['minutes'] !== null) {
            $group['minutes'][] = (int)$run['minutes'];
        }
        if ($row['projected_minutes'] !== null) {
            $group['projected'][] = (int)$row['projected_minutes'];
        }
        $group['late'] += $late;
        $group['timed_window'] += $timedWindow;
        if ($run['agreement'] !== null) {
            $group['agreement'][] = (float)$run['agreement'];
        }
        unset($group);
    }
    usort($rows, static function (array $a, array $b): int {
        return strcmp($b['date'], $a['date']) ?: ($a['driver_id'] <=> $b['driver_id']);
    });
    $out = [];
    foreach ($groups as $group) {
        $avg = static fn(array $values): ?int => $values === [] ? null : (int)round(array_sum($values) / count($values));
        $out[] = [
            'driver_id' => $group['driver_id'],
            'day' => $group['day'],
            'runs' => $group['runs'],
            'avg_stops' => $group['runs'] > 0 ? round($group['stops'] / $group['runs'], 1) : 0,
            'delivered_pct' => $group['stops'] > 0 ? (int)round(100 * $group['delivered'] / $group['stops']) : null,
            'avg_minutes' => $avg($group['minutes']),
            'avg_projected' => $avg($group['projected']),
            'on_time_pct' => $group['timed_window'] > 0 ? (int)round(100 * ($group['timed_window'] - $group['late']) / $group['timed_window']) : null,
            'follows_plan_pct' => $group['agreement'] === [] ? null : (int)round(100 * array_sum($group['agreement']) / count($group['agreement'])),
        ];
    }
    usort($out, static function (array $a, array $b): int {
        return ($a['day'] <=> $b['day']) ?: ($a['driver_id'] <=> $b['driver_id']);
    });
    return ['rows' => $rows, 'groups' => $out];
}

/**
 * Average real minutes for one driver and weekday before and after a change.
 *
 * @param array<string, array<string, mixed>> $runs
 * @param array<string, mixed> $change
 * @return array{before:?int, after:?int, before_runs:int, after_runs:int}
 */
function bakery_dm_change_effect(array $runs, array $change): array
{
    $driverId = (int)($change['driver_id'] ?? 0);
    $day = (int)($change['day_of_week'] ?? 0);
    $at = substr((string)($change['created_at'] ?? ''), 0, 10);
    $before = [];
    $after = [];
    foreach ($runs as $run) {
        if ((int)$run['driver_id'] !== $driverId || (int)$run['day'] !== $day || $run['minutes'] === null) {
            continue;
        }
        if ((string)$run['date'] < $at) {
            $before[] = (int)$run['minutes'];
        } elseif ((string)$run['date'] > $at) {
            $after[] = (int)$run['minutes'];
        }
    }
    $before = array_slice($before, -4);
    $after = array_slice($after, 0, 4);
    $avg = static fn(array $values): ?int => $values === [] ? null : (int)round(array_sum($values) / count($values));
    return ['before' => $avg($before), 'after' => $avg($after), 'before_runs' => count($before), 'after_runs' => count($after)];
}

/* ------------------------------------------------------------------ */
/* Small map                                                           */
/* ------------------------------------------------------------------ */

/**
 * A small SVG of one route: planned path dashed, actual path solid, numbered
 * pins. No map service, so it works offline and in tests. Empty without coordinates.
 *
 * @param array<int, array{lat:?float, lng:?float, label:string, late?:bool, done?:bool}> $points
 * @param list<int> $planned
 * @param list<int> $actual
 */
function bakery_dm_map_svg(array $points, array $planned, array $actual, string $ariaLabel): string
{
    $usable = [];
    foreach ($points as $customerId => $point) {
        if (($point['lat'] ?? null) === null || ($point['lng'] ?? null) === null) {
            continue;
        }
        $usable[(int)$customerId] = $point;
    }
    if ($usable === []) {
        return '';
    }
    $width = 320;
    $height = 200;
    $pad = 16;
    $lats = array_map(static fn(array $p): float => (float)$p['lat'], $usable);
    $lngs = array_map(static fn(array $p): float => (float)$p['lng'], $usable);
    $minLat = min($lats);
    $maxLat = max($lats);
    $minLng = min($lngs);
    $maxLng = max($lngs);
    $scaleX = cos(deg2rad(($minLat + $maxLat) / 2));
    $realSpanX = ($maxLng - $minLng) * $scaleX;
    $realSpanY = $maxLat - $minLat;
    $scale = min(($width - 2 * $pad) / max(0.0005, $realSpanX), ($height - 2 * $pad) / max(0.0005, $realSpanY));
    // Center what is really there, so one store (or one corner) sits mid-map.
    $offsetX = ($width - $realSpanX * $scale) / 2;
    $offsetY = ($height - $realSpanY * $scale) / 2;
    $xy = [];
    $seenAt = [];
    foreach ($usable as $customerId => $point) {
        $x = $offsetX + ((float)$point['lng'] - $minLng) * $scaleX * $scale;
        $y = $offsetY + ($maxLat - (float)$point['lat']) * $scale;
        // Stores at the same address fan out around it so every pin stays readable.
        $spot = round($x) . ':' . round($y);
        $nth = $seenAt[$spot] ?? 0;
        $seenAt[$spot] = $nth + 1;
        if ($nth > 0) {
            $angle = deg2rad(-90 + 60 * ($nth - 1));
            $x += cos($angle) * 21;
            $y += sin($angle) * 21;
        }
        $xy[$customerId] = [
            round(max(10, min($width - 10, $x)), 1),
            round(max(10, min($height - 10, $y)), 1),
        ];
    }
    $path = static function (array $order) use ($xy): string {
        $coords = [];
        foreach ($order as $customerId) {
            if (isset($xy[(int)$customerId])) {
                $coords[] = $xy[(int)$customerId][0] . ',' . $xy[(int)$customerId][1];
            }
        }
        return count($coords) >= 2 ? implode(' ', $coords) : '';
    };
    $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $svg = '<svg class="dm-map" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . $h($ariaLabel) . '">';
    $plannedPath = $path($planned);
    if ($plannedPath !== '') {
        $svg .= '<polyline class="dm-map__plan" points="' . $plannedPath . '" />';
    }
    $actualPath = $path($actual);
    if ($actualPath !== '') {
        $svg .= '<polyline class="dm-map__actual" points="' . $actualPath . '" />';
    }
    foreach ($xy as $customerId => [$x, $y]) {
        $point = $usable[$customerId];
        $class = 'dm-map__pin' . (!empty($point['late']) ? ' is-late' : '') . (!empty($point['done']) ? ' is-done' : '');
        $svg .= '<g class="' . $class . '"><circle cx="' . $x . '" cy="' . $y . '" r="9" />'
            . '<text x="' . $x . '" y="' . ($y + 3.5) . '" text-anchor="middle">' . $h((string)$point['label']) . '</text></g>';
    }
    return $svg . '</svg>';
}

/* ------------------------------------------------------------------ */
/* Today dispatch: 5-7 AM control room                                 */
/* ------------------------------------------------------------------ */

/**
 * English and Spanish copy used until Integration adds the catalog keys.
 * Catalog strings win once lang/en.php and lang/es.php have the keys.
 *
 * @return array<string, array{en:string, es:string}>
 */
function bakery_dm_pending_copy(): array
{
    return [
        'delivery_manager.refreshing' => ['en' => 'Refreshing suggestions…', 'es' => 'Actualizando sugerencias…'],
        'delivery_manager.updated_now' => ['en' => 'Updated just now', 'es' => 'Actualizado ahora'],
        'delivery_manager.updated_ago' => ['en' => 'Updated :sec s ago', 'es' => 'Actualizado hace :sec s'],
        'delivery_manager.dispatch_aria' => ['en' => 'Morning dispatch check', 'es' => 'Revisión de despacho de la mañana'],
        'delivery_manager.dispatch_title' => ['en' => 'Dispatch check', 'es' => 'Revisión de despacho'],
        'delivery_manager.dispatch_body' => ['en' => 'What still needs a driver, a start, or a look before the vans leave.', 'es' => 'Lo que todavía necesita repartidor, salida o una mirada antes de que salgan las camionetas.'],
        'delivery_manager.dispatch_clear' => ['en' => 'Nothing waiting. Every dated order with goods has a driver, and no route is over the limit.', 'es' => 'Nada pendiente. Cada pedido del día con mercancía tiene repartidor y ninguna ruta pasa del límite.'],
        'delivery_manager.dispatch_changed' => ['en' => 'New changes. Tap to update.', 'es' => 'Hay cambios nuevos. Toque para actualizar.'],
        'delivery_manager.dispatch.unassigned' => ['en' => ':count orders with no driver', 'es' => ':count pedidos sin repartidor'],
        'delivery_manager.dispatch.unassigned_one' => ['en' => '1 order with no driver', 'es' => '1 pedido sin repartidor'],
        'delivery_manager.dispatch.reason.no_stop' => ['en' => 'This dated order has goods and no stop.', 'es' => 'Este pedido del día tiene mercancía y no tiene parada.'],
        'delivery_manager.dispatch.reason.no_standing' => ['en' => 'This store has no regular driver today.', 'es' => 'Esta tienda no tiene repartidor regular hoy.'],
        'delivery_manager.dispatch.reason.archived_standing' => ['en' => 'The regular driver for this store is archived.', 'es' => 'El repartidor regular de esta tienda está archivado.'],
        'delivery_manager.dispatch.reason.route_not_built' => ['en' => 'The regular driver has no route built yet.', 'es' => 'El repartidor regular todavía no tiene ruta armada.'],
        'delivery_manager.dispatch.assign_preview' => ['en' => 'Assign to :driver · :count of :limit stops', 'es' => 'Asignar a :driver · :count de :limit paradas'],
        'delivery_manager.dispatch.assign' => ['en' => 'Assign', 'es' => 'Asignar'],
        'delivery_manager.dispatch.over_limit' => ['en' => ':count routes over the limit', 'es' => ':count rutas sobre el límite'],
        'delivery_manager.dispatch.over_limit_one' => ['en' => '1 route over the limit', 'es' => '1 ruta sobre el límite'],
        'delivery_manager.dispatch.over_limit_detail' => ['en' => ':count stops (limit :limit)', 'es' => ':count paradas (límite :limit)'],
        'delivery_manager.dispatch.archived' => ['en' => ':count routes still on archived drivers', 'es' => ':count rutas siguen con repartidores archivados'],
        'delivery_manager.dispatch.archived_one' => ['en' => '1 route still on an archived driver', 'es' => '1 ruta sigue con un repartidor archivado'],
        'delivery_manager.dispatch.archived_detail' => ['en' => ':count stops still on this archived driver', 'es' => ':count paradas siguen con este repartidor archivado'],
        'delivery_manager.dispatch.not_started' => ['en' => ':count drivers not started', 'es' => ':count repartidores sin salir'],
        'delivery_manager.dispatch.not_started_one' => ['en' => '1 driver not started', 'es' => '1 repartidor sin salir'],
        'delivery_manager.dispatch.not_started_detail' => ['en' => 'Usual start :time, and no clock-in or app activity yet', 'es' => 'Salida habitual :time, y todavía no hay reloj ni actividad en la app'],
        'delivery_manager.dispatch.silent' => ['en' => ':count drivers gone quiet', 'es' => ':count repartidores sin actividad'],
        'delivery_manager.dispatch.silent_one' => ['en' => '1 driver gone quiet', 'es' => '1 repartidor sin actividad'],
        'delivery_manager.dispatch.silent_detail' => ['en' => 'No stop, photo, or ping for :min min · :open stops still open', 'es' => 'Sin parada, foto ni aviso desde hace :min min · :open paradas abiertas'],
        'delivery_manager.flag.late_risk' => ['en' => 'Late risk', 'es' => 'Riesgo de retraso'],
        'delivery_manager.flag.silent' => ['en' => 'Gone quiet', 'es' => 'Sin actividad'],
        'delivery_manager.flag.not_started' => ['en' => 'Not started', 'es' => 'Sin salir'],
        'delivery_manager.copy_note' => ['en' => 'Copy late note', 'es' => 'Copiar aviso de retraso'],
        'delivery_manager.flash.assigned' => ['en' => 'Stop added. This route now has :count of :limit stops.', 'es' => 'Parada agregada. Esta ruta ahora tiene :count de :limit paradas.'],
        'delivery_manager.error.order_missing' => ['en' => 'Choose the order to assign.', 'es' => 'Elija el pedido a asignar.'],
        'delivery_manager.error.order_no_goods' => ['en' => 'That order has no goods to deliver.', 'es' => 'Ese pedido no tiene mercancía para entregar.'],
        'delivery_manager.error.already_assigned' => ['en' => 'That order already has a driver.', 'es' => 'Ese pedido ya tiene repartidor.'],
        'delivery_manager.error.no_driver' => ['en' => 'Choose an active driver.', 'es' => 'Elija un repartidor activo.'],
        'delivery_manager.error.assign_failed' => ['en' => 'The stop was not added. Try again.', 'es' => 'No se agregó la parada. Intente de nuevo.'],
        'delivery_manager.change.dispatch_assign' => ['en' => 'Assigned :store to :driver on :date', 'es' => 'Se asignó :store a :driver el :date'],
        'manager_phone.open_dispatch' => ['en' => 'Open dispatch', 'es' => 'Abrir despacho'],
    ];
}

/** @return list<string> Keys Integration still needs to add to the catalogs. */
function bakery_dm_pending_keys(): array
{
    return array_keys(bakery_dm_pending_copy());
}

/**
 * Translate a Delivery Manager string. Falls back to readable English or
 * Spanish when Integration has not added the catalog key yet.
 *
 * @param array<string, scalar|null> $params
 */
function bakery_dm_t(string $key, array $params = []): string
{
    $catalog = bakery_t($key);
    if ($catalog !== $key) {
        return bakery_t($key, $params);
    }
    $pending = bakery_dm_pending_copy();
    if (!isset($pending[$key])) {
        return bakery_t($key, $params);
    }
    $locale = (function_exists('bakery_locale') && bakery_locale() === 'es') ? 'es' : 'en';
    $text = (string)($pending[$key][$locale] ?? $pending[$key]['en']);
    foreach ($params as $name => $value) {
        $token = ltrim((string)$name, ':');
        if ($token === '') {
            continue;
        }
        $text = str_replace(':' . $token, (string)$value, $text);
    }
    return $text;
}

/**
 * Dated orders with goods and no real driver. Uses the shared unassigned list.
 *
 * @return list<array<string, mixed>>
 */
function bakery_dm_unassigned_orders(PDO $db, string $date): array
{
    $out = [];
    $seen = [];
    foreach (bakery_unassigned_for_date($db, $date) as $row) {
        if ((int)($row['pieces'] ?? 0) <= 0) {
            continue;
        }
        $orderId = (int)($row['daily_order_id'] ?? 0);
        if ($orderId <= 0 || isset($seen[$orderId])) {
            continue;
        }
        $seen[$orderId] = true;
        $out[] = [
            'daily_order_id' => $orderId,
            'customer_id' => (int)($row['id'] ?? 0),
            'name' => (string)($row['name'] ?? ''),
            'zone' => (string)($row['zone'] ?? ''),
        ];
    }
    // Loop 17's shared list will treat an archived driver as no driver.
    // Until that lands, keep those stores on this board so Assign can move them.
    if (table_exists($db, 'daily_order_assignments') && table_exists($db, 'drivers')
        && function_exists('bakery_drivers_support_archive_column')
        && bakery_drivers_support_archive_column($db)
    ) {
        $origin = bakery_dm_origin($db);
        $goodsSql = bakery_order_goods_only_sql($db, 'doi');
        $stmt = $db->prepare(
            "SELECT do.id AS daily_order_id, do.customer_id, c.name AS customer_name,
                    COALESCE(NULLIF(c.zone, ''), '') AS zone
             FROM daily_orders do
             JOIN customers c ON c.id = do.customer_id
             WHERE do.order_date = ?
               {$origin}
               AND EXISTS (
                   SELECT 1 FROM daily_order_items doi
                   WHERE doi.daily_order_id = do.id AND doi.quantity > 0{$goodsSql}
               )
               AND EXISTS (
                   SELECT 1 FROM daily_order_assignments doa
                   JOIN drivers d ON d.id = doa.driver_id
                   WHERE doa.daily_order_id = do.id
                     AND doa.delivery_date = do.order_date
                     AND COALESCE(d.archived, 0) = 1
                     AND COALESCE(doa.delivery_status, 'pending') NOT IN ('delivered', 'in_transit', 'cancelled')
               )
               AND NOT EXISTS (
                   SELECT 1 FROM daily_order_assignments doa
                   JOIN drivers d ON d.id = doa.driver_id
                   WHERE doa.daily_order_id = do.id
                     AND doa.delivery_date = do.order_date
                     AND COALESCE(d.archived, 0) = 0
                     AND COALESCE(doa.delivery_status, 'pending') <> 'cancelled'
               )
             ORDER BY c.name, do.id"
        );
        $stmt->execute([$date]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $orderId = (int)$row['daily_order_id'];
            if ($orderId <= 0 || isset($seen[$orderId])) {
                continue;
            }
            $seen[$orderId] = true;
            $out[] = [
                'daily_order_id' => $orderId,
                'customer_id' => (int)$row['customer_id'],
                'name' => (string)$row['customer_name'],
                'zone' => (string)$row['zone'],
            ];
        }
    }
    return $out;
}

/**
 * Median first activity on the last N same weekdays. Falls back to route start.
 *
 * @param array<string, array<int, string>> $clockIns date => driver => datetime
 * @param array<string, array<string, mixed>> $historyRuns
 */
function bakery_dm_usual_start_minutes(
    array $clockIns,
    array $historyRuns,
    int $driverId,
    string $date,
    int $fallback
): int {
    $want = (int)bakery_dm_thresholds()['usual_start_weekdays'];
    $day = bakery_dm_day_of_date($date);
    $samples = [];
    $cursor = new DateTimeImmutable($date);
    for ($i = 0; $i < 42 && count($samples) < $want; $i++) {
        $cursor = $cursor->modify('-1 day');
        if ((int)$cursor->format('N') !== $day) {
            continue;
        }
        $past = $cursor->format('Y-m-d');
        $clock = $clockIns[$past][$driverId] ?? null;
        $first = $historyRuns[$past . '|' . $driverId]['first_at'] ?? null;
        $at = $clock ?: $first;
        $minutes = $at !== null ? bakery_dm_clock_to_minutes($at) : null;
        if ($minutes !== null) {
            $samples[] = (float)$minutes;
        }
    }
    if ($samples === []) {
        return $fallback;
    }
    return (int)round((float)bakery_route_load_median($samples));
}

/**
 * Last time this driver closed a stop, took a photo, or pinged.
 *
 * @return array<int, string> driver_id => datetime
 */
function bakery_dm_driver_last_activity(PDO $db, string $date): array
{
    $last = [];
    $touch = static function (array &$last, int $driverId, ?string $at): void {
        $at = trim((string)$at);
        if ($driverId <= 0 || $at === '' || $at === '0000-00-00 00:00:00') {
            return;
        }
        if (!isset($last[$driverId]) || strtotime($at) > strtotime($last[$driverId])) {
            $last[$driverId] = $at;
        }
    };
    if (table_exists($db, 'daily_order_assignments') && table_exists($db, 'daily_orders')) {
        $confirmed = column_exists($db, 'daily_orders', 'delivery_confirmed_at') ? 'o.delivery_confirmed_at' : 'NULL';
        $stmt = $db->prepare(
            "SELECT doa.driver_id, {$confirmed} AS closed_at, doa.actual_delivery_time, doa.delivery_status
             FROM daily_order_assignments doa
             JOIN daily_orders o ON o.id = doa.daily_order_id
             WHERE doa.delivery_date = ?"
        );
        $stmt->execute([$date]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $status = (string)($row['delivery_status'] ?? '');
            if (!in_array($status, ['delivered', 'failed'], true)) {
                continue;
            }
            $at = (string)($row['closed_at'] ?? '');
            if ($at === '' && (string)($row['actual_delivery_time'] ?? '') !== '') {
                $at = $date . ' ' . (string)$row['actual_delivery_time'];
            }
            $touch($last, (int)$row['driver_id'], $at);
        }
    }
    if (table_exists($db, 'driver_photos')) {
        $stmt = $db->prepare(
            'SELECT driver_id, MAX(created_at) AS last_at
             FROM driver_photos
             WHERE delivery_date = ?
             GROUP BY driver_id'
        );
        $stmt->execute([$date]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $touch($last, (int)$row['driver_id'], (string)$row['last_at']);
        }
    }
    if (table_exists($db, 'login_audit') && table_exists($db, 'users') && column_exists($db, 'users', 'driver_id')) {
        $start = $date . ' 00:00:00';
        $end = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        $stmt = $db->prepare(
            'SELECT u.driver_id, MAX(COALESCE(la.last_seen_at, la.login_at)) AS last_at
             FROM login_audit la
             INNER JOIN users u ON u.id = la.user_id
             WHERE u.driver_id IS NOT NULL AND u.driver_id > 0
               AND la.auth_type = \'staff\' AND la.outcome = \'success\'
               AND COALESCE(la.last_seen_at, la.login_at) >= ?
               AND COALESCE(la.last_seen_at, la.login_at) < ?
             GROUP BY u.driver_id'
        );
        $stmt->execute([$start, $end]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $touch($last, (int)$row['driver_id'], (string)$row['last_at']);
        }
    }
    return $last;
}

/** @return array{en:string, es:string} */
function bakery_dm_late_note(int $etaMinutes): array
{
    $clock = bakery_dm_format_clock($etaMinutes);
    $clockEs = $clock;
    $article = 'las';
    if (preg_match('/^(\d{1,2}:\d{2}) (AM|PM)$/', $clock, $match) === 1) {
        $clockEs = $match[1];
        if ((int)$match[1] === 1) {
            $article = 'la';
        }
    }
    return [
        'en' => 'We\'re running late today, around ' . $clock . '.',
        'es' => 'Hoy llegamos tarde, alrededor de ' . $article . ' ' . $clockEs . '.',
    ];
}

/**
 * Arrival times for open stops: last close (or now, or the driver's start)
 * plus route_load drive and stop minutes.
 *
 * @param array<string, mixed> $model
 * @param array<string, mixed> $driver day-report driver row
 * @return list<array<string, mixed>>
 */
function bakery_dm_open_stop_etas(array $model, array $driver, string $date, string $today, ?string $now): array
{
    $stops = (array)($driver['stops'] ?? []);
    $open = [];
    $lastClosedId = 0;
    $lastClosedAt = null;
    foreach ($stops as $stop) {
        $status = (string)($stop['status'] ?? '');
        if (in_array($status, ['delivered', 'failed'], true)) {
            $lastClosedId = (int)$stop['customer_id'];
            $lastClosedAt = $stop['close'] ?? $stop['arrival'] ?? $lastClosedAt;
        } elseif (in_array($status, ['pending', 'in_transit'], true)) {
            $open[] = $stop;
        }
    }
    if ($open === []) {
        return [];
    }
    $ids = [];
    foreach ($stops as $stop) {
        if (!in_array((string)$stop['status'], ['cancelled', 'rescheduled'], true)) {
            $ids[] = (int)$stop['customer_id'];
        }
    }
    $matrix = bakery_dm_matrix($model, $ids);
    $windows = bakery_dm_windows($model, $ids, bakery_dm_day_of_date($date));
    $nowMinutes = bakery_dm_clock_to_minutes($now ?? '');
    $clockIn = isset($driver['clock_in']) ? bakery_dm_clock_to_minutes($driver['clock_in']) : null;
    $usual = (int)($driver['usual_start'] ?? bakery_route_load_clock_minutes((string)$model['settings']['route_start']));
    $driverStart = $clockIn ?? $usual;
    $lastClosedMinutes = $lastClosedAt !== null ? bakery_dm_clock_to_minutes($lastClosedAt) : null;
    if ($lastClosedMinutes !== null) {
        $start = $lastClosedMinutes;
        if ($date === $today && $nowMinutes !== null) {
            $start = max($start, $nowMinutes);
        }
    } elseif ($date === $today && $nowMinutes !== null) {
        $start = max($driverStart, $nowMinutes);
    } else {
        $start = $driverStart;
    }
    $openIds = array_map(static fn(array $stop): int => (int)$stop['customer_id'], $open);
    $sub = $matrix;
    if ($lastClosedId > 0) {
        foreach ($openIds as $customerId) {
            $sub['drive'][0][$customerId] = (int)($matrix['drive'][$lastClosedId][$customerId] ?? $sub['default_drive'] ?? 15);
        }
    }
    $sim = bakery_dm_simulate($sub, $openIds, $start, $windows);
    $byCustomer = [];
    foreach ($sim['stops'] as $row) {
        $byCustomer[(int)$row['customer_id']] = $row;
    }
    $out = [];
    foreach ($open as $stop) {
        $customerId = (int)$stop['customer_id'];
        $simStop = $byCustomer[$customerId] ?? null;
        $eta = is_array($simStop) ? (int)$simStop['arrive'] : null;
        $by = $stop['by'] ?? ($windows['by'][$customerId] ?? null);
        $lateRisk = $eta !== null && $by !== null && $eta > (int)$by;
        $note = $lateRisk && $eta !== null ? bakery_dm_late_note($eta) : null;
        $out[] = [
            'daily_order_id' => (int)$stop['daily_order_id'],
            'customer_id' => $customerId,
            'name' => (string)$stop['name'],
            'eta_minutes' => $eta,
            'late_risk' => $lateRisk,
            'late_note' => $note,
            'window_by' => $by !== null ? (int)$by : null,
        ];
    }
    return $out;
}

/**
 * Model keys bakery_route_load_cheapest_insert expects.
 *
 * @param array<string, mixed> $model
 * @return array{settings:array<string,mixed>,overrides:array<int,int>,service:array<int,array{median:float,samples:int}>,drive:array<string,array{median:float,samples:int}>}
 */
function bakery_dm_route_load_model(array $model): array
{
    return [
        'settings' => (array)($model['settings'] ?? []),
        'overrides' => (array)($model['overrides'] ?? []),
        'service' => (array)($model['service'] ?? $model['service_stats'] ?? []),
        'drive' => (array)($model['drive'] ?? $model['drive_stats'] ?? []),
    ];
}

/**
 * Suggest a driver for an unassigned store. Same ranking as Driver Assignment
 * once bakery_route_load_cheapest_insert exists: fewest added drive minutes
 * among active drivers who already have at least one stop that day.
 * Until then, fewest stops among those drivers. Never a driver with 0 stops,
 * and never an archived driver.
 *
 * @param array<string, mixed> $model
 * @param array<string, mixed> $standing
 * @param array<int, string> $activeDrivers
 * @param array<int, int> $stopCounts
 * @param array<int, list<array<string, mixed>>> $routesByDriver
 * @return array{driver_id:int, reason:string}
 */
function bakery_dm_suggest_assign_driver(
    array $model,
    array $standing,
    array $activeDrivers,
    array $stopCounts,
    int $customerId,
    int $day,
    array $builtDriverIds = [],
    array $routesByDriver = []
): array {
    $standingDriver = (int)($standing['by_customer'][$day][$customerId] ?? 0);
    if ($standingDriver > 0 && !isset($activeDrivers[$standingDriver])) {
        $reason = 'archived_standing';
    } elseif ($standingDriver === 0) {
        $reason = 'no_standing';
    } else {
        $reason = 'no_stop';
    }
    $candidates = [];
    $pool = $builtDriverIds !== [] ? $builtDriverIds : array_keys($stopCounts);
    foreach ($pool as $driverId) {
        $driverId = (int)$driverId;
        $count = (int)($stopCounts[$driverId] ?? count((array)($routesByDriver[$driverId] ?? [])));
        if ($driverId > 0 && isset($activeDrivers[$driverId]) && $count >= 1) {
            $candidates[$driverId] = $count;
        }
    }
    if ($candidates === []) {
        return ['driver_id' => 0, 'reason' => $reason];
    }
    if (function_exists('bakery_route_load_cheapest_insert')) {
        $customer = (array)($model['customers'][$customerId] ?? []);
        $newStop = [
            'customer_id' => $customerId,
            'latitude' => $customer['latitude'] ?? $customer['lat'] ?? null,
            'longitude' => $customer['longitude'] ?? $customer['lng'] ?? null,
        ];
        $loadModel = bakery_dm_route_load_model($model);
        $bestId = 0;
        $bestAdded = null;
        foreach (array_keys($candidates) as $driverId) {
            $routeStops = [];
            foreach ((array)($routesByDriver[$driverId] ?? []) as $stop) {
                $stopId = (int)($stop['customer_id'] ?? 0);
                $coords = (array)($model['customers'][$stopId] ?? []);
                $routeStops[] = [
                    'customer_id' => $stopId,
                    'latitude' => $stop['latitude'] ?? $coords['latitude'] ?? $coords['lat'] ?? null,
                    'longitude' => $stop['longitude'] ?? $coords['longitude'] ?? $coords['lng'] ?? null,
                ];
            }
            $insert = bakery_route_load_cheapest_insert($loadModel, $routeStops, $newStop);
            $added = (int)($insert['added'] ?? 0);
            if ($bestAdded === null || $added < $bestAdded || ($added === $bestAdded && $driverId < $bestId)) {
                $bestAdded = $added;
                $bestId = $driverId;
            }
        }
        return ['driver_id' => $bestId, 'reason' => $reason];
    }
    $bestId = 0;
    $bestCount = PHP_INT_MAX;
    foreach ($candidates as $driverId => $count) {
        if ($count < $bestCount || ($count === $bestCount && ($bestId === 0 || $driverId < $bestId))) {
            $bestCount = $count;
            $bestId = $driverId;
        }
    }
    return ['driver_id' => $bestId, 'reason' => $reason];
}

/**
 * Append one unassigned order, then place it among remaining stops.
 *
 * @return array{driver_id:int, stop_count:int, max_stops:int, daily_order_id:int}
 */
function bakery_dm_assign_unassigned(PDO $db, int $dailyOrderId, int $driverId, string $date, ?int $userId): array
{
    bakery_require_role(['administrator', 'manager']);
    $date = bakery_driver_validate_delivery_date($date);
    if ($dailyOrderId <= 0) {
        throw new RuntimeException(bakery_dm_t('delivery_manager.error.order_missing'));
    }
    if (!bakery_dated_order_has_positive_goods($db, $dailyOrderId)) {
        throw new RuntimeException(bakery_dm_t('delivery_manager.error.order_no_goods'));
    }
    $open = bakery_dm_unassigned_orders($db, $date);
    $found = null;
    foreach ($open as $row) {
        if ((int)$row['daily_order_id'] === $dailyOrderId) {
            $found = $row;
            break;
        }
    }
    if ($found === null) {
        throw new RuntimeException(bakery_dm_t('delivery_manager.error.already_assigned'));
    }
    $model = bakery_dm_model($db);
    $standing = bakery_dm_standing_routes($db);
    $active = bakery_dm_active_drivers($db);
    $day = bakery_dm_day_of_date($date);
    $counts = [];
    if (table_exists($db, 'daily_order_assignments')) {
        $stmt = $db->prepare(
            "SELECT driver_id, COUNT(*) AS n FROM daily_order_assignments
             WHERE delivery_date = ? AND COALESCE(delivery_status, 'pending') <> 'cancelled'
             GROUP BY driver_id"
        );
        $stmt->execute([$date]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(int)$row['driver_id']] = (int)$row['n'];
        }
    }
    if ($driverId <= 0) {
        $built = [];
        $routes = [];
        foreach ($counts as $id => $n) {
            $id = (int)$id;
            if ((int)$n > 0 && isset($active[$id])) {
                $built[] = $id;
                $routes[$id] = bakery_dm_dated_stops($db, $id, $date);
            }
        }
        $pick = bakery_dm_suggest_assign_driver($model, $standing, $active, $counts, (int)$found['customer_id'], $day, $built, $routes);
        $driverId = (int)$pick['driver_id'];
    }
    if ($driverId <= 0 || !isset($active[$driverId])) {
        throw new RuntimeException(bakery_dm_t('delivery_manager.error.no_driver'));
    }
    $before = (int)($counts[$driverId] ?? 0);
    bakery_driver_assign_orders($db, $driverId, $date, [['daily_order_id' => $dailyOrderId]], 'append');
    $stops = bakery_dm_dated_stops($db, $driverId, $date);
    $remaining = [];
    $remainingCustomers = [];
    $orderByCustomer = [];
    foreach ($stops as $stop) {
        if (in_array($stop['status'], ['delivered', 'cancelled', 'in_transit'], true)) {
            continue;
        }
        $remaining[] = $stop;
        $remainingCustomers[] = (int)$stop['customer_id'];
        $orderByCustomer[(int)$stop['customer_id']] = (int)$stop['daily_order_id'];
    }
    $newCustomer = (int)$found['customer_id'];
    $others = array_values(array_filter($remainingCustomers, static fn(int $id): bool => $id !== $newCustomer));
    if ($others !== [] && isset($model['customers'][$newCustomer])) {
        $matrix = bakery_dm_matrix($model, array_merge($others, [$newCustomer]));
        $windows = bakery_dm_windows($model, array_merge($others, [$newCustomer]), $day);
        $start = bakery_route_load_clock_minutes((string)$model['settings']['route_start']);
        $constraints = bakery_dm_constraints($model, $driverId, $day, array_merge($others, [$newCustomer]));
        $placed = bakery_dm_best_insertion($matrix, $others, $newCustomer, $start, $windows, $constraints);
        if (is_array($placed)) {
            $ordered = [];
            foreach ($placed['order'] as $customerId) {
                if (isset($orderByCustomer[(int)$customerId])) {
                    $ordered[] = $orderByCustomer[(int)$customerId];
                }
            }
            if ($ordered !== []) {
                // Append and reorder are separate transactions. If reorder fails,
                // the new stop stays at the end of the route.
                bakery_driver_reorder_remaining_stops($db, $driverId, $date, $ordered);
            }
        }
    }
    $afterStops = bakery_dm_dated_stops($db, $driverId, $date);
    $after = 0;
    $seen = [];
    foreach ($afterStops as $stop) {
        if ($stop['status'] === 'cancelled') {
            continue;
        }
        $after++;
        $seen[(int)$stop['daily_order_id']] = true;
    }
    if (!isset($seen[$dailyOrderId])) {
        throw new RuntimeException(bakery_dm_t('delivery_manager.error.assign_failed'));
    }
    bakery_dm_log_change($db, [
        'change_kind' => 'dispatch_assign',
        'day_of_week' => $day,
        'driver_id' => $driverId,
        'delivery_date' => $date,
        'before' => [$before],
        'after' => [$after],
        'summary' => bakery_dm_t('delivery_manager.change.dispatch_assign', [
            'store' => (string)$found['name'],
            'driver' => $active[$driverId],
            'date' => $date,
        ]),
        'user_id' => $userId,
    ]);
    $maxStops = (int)($model['settings']['max_stops'] ?? bakery_dm_thresholds()['stop_limit_warning']);
    return [
        'driver_id' => $driverId,
        'stop_count' => $after,
        'max_stops' => $maxStops,
        'daily_order_id' => $dailyOrderId,
        'before' => $before,
    ];
}

/**
 * Dispatch board for one date: unassigned orders, overloaded and archived
 * routes, drivers who have not started, silent drivers, and open-stop ETAs.
 *
 * @param array<string, mixed> $model
 * @param array<string, mixed> $standing
 * @param array<int, string> $driverNames
 * @param array<string, mixed>|null $report from bakery_dm_day_report
 * @return array<string, mixed>
 */
function bakery_dm_dispatch_board(
    PDO $db,
    string $date,
    string $today,
    array $model,
    array $standing,
    array $driverNames,
    ?array $report,
    ?string $now = null
): array {
    $th = bakery_dm_thresholds();
    $day = bakery_dm_day_of_date($date);
    $settings = $model['settings'];
    $maxStops = (int)($settings['max_stops'] ?? $th['stop_limit_warning']);
    $finishLimit = bakery_route_load_clock_minutes((string)$settings['finish_after']);
    $active = bakery_dm_active_drivers($db);
    $archived = [];
    if (table_exists($db, 'drivers') && function_exists('bakery_drivers_support_archive_column') && bakery_drivers_support_archive_column($db)) {
        foreach ($db->query('SELECT id, name FROM drivers WHERE archived = 1')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $archived[(int)$row['id']] = (string)$row['name'];
        }
    }
    $unassigned = bakery_dm_unassigned_orders($db, $date);
    $stopCounts = [];
    $builtDriverIds = [];
    $routesByDriver = [];
    $driversReport = is_array($report) ? (array)($report['drivers'] ?? []) : [];
    foreach ($driversReport as $driverId => $driver) {
        $driverId = (int)$driverId;
        $stopCounts[$driverId] = (int)($driver['counts']['planned'] ?? 0);
        if ($stopCounts[$driverId] >= 1 && isset($active[$driverId])) {
            $builtDriverIds[] = $driverId;
        }
        $routesByDriver[$driverId] = array_values((array)($driver['stops'] ?? []));
    }
    foreach ($unassigned as $index => $row) {
        $pick = bakery_dm_suggest_assign_driver(
            $model,
            $standing,
            $active,
            $stopCounts,
            (int)$row['customer_id'],
            $day,
            $builtDriverIds,
            $routesByDriver
        );
        $driverId = (int)$pick['driver_id'];
        $count = (int)($stopCounts[$driverId] ?? 0);
        $unassigned[$index]['reason'] = (string)$pick['reason'];
        $unassigned[$index]['driver_id'] = $driverId;
        $unassigned[$index]['driver_name'] = (string)($active[$driverId] ?? '');
        $unassigned[$index]['stop_count'] = $count;
        $unassigned[$index]['after_count'] = $count + 1;
        $unassigned[$index]['max_stops'] = $maxStops;
        $standingDriver = (int)($standing['by_customer'][$day][(int)$row['customer_id']] ?? 0);
        $unassigned[$index]['standing_driver_id'] = $standingDriver;
        if ($standingDriver > 0 && isset($archived[$standingDriver])) {
            $unassigned[$index]['reason'] = 'archived_standing';
        } elseif ($standingDriver > 0 && ($driversReport[$standingDriver]['built'] ?? false) === false) {
            $unassigned[$index]['reason'] = 'route_not_built';
        } elseif ($pick['reason'] === 'standing') {
            $unassigned[$index]['reason'] = 'no_stop';
        }
    }

    $overLimit = [];
    $archivedRoutes = [];
    foreach ($driversReport as $driverId => $driver) {
        $driverId = (int)$driverId;
        if (empty($driver['built'])) {
            continue;
        }
        $count = (int)($driver['counts']['planned'] ?? 0);
        $projected = is_array($driver['projected'] ?? null) ? $driver['projected'] : null;
        $overStops = $count > $maxStops;
        $overTime = $projected !== null && (int)($projected['finish'] ?? 0) > $finishLimit;
        if ($overStops || $overTime) {
            $overLimit[] = [
                'driver_id' => $driverId,
                'name' => (string)$driver['name'],
                'stops' => $count,
                'max_stops' => $maxStops,
                'over_stops' => $overStops,
                'over_time' => $overTime,
                'finish' => $projected !== null ? (int)$projected['finish'] : null,
            ];
        }
        if (isset($archived[$driverId])) {
            $archivedRoutes[] = [
                'driver_id' => $driverId,
                'name' => (string)($archived[$driverId] ?? $driver['name']),
                'stops' => $count,
            ];
        }
    }

    $lookbackFrom = (new DateTimeImmutable($date))->modify('-42 days')->format('Y-m-d');
    $yesterday = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    $clockIns = bakery_dm_clock_ins_range($db, $lookbackFrom, $date);
    $history = [];
    $needHistory = false;
    foreach ($builtDriverIds as $driverId) {
        $samples = 0;
        $cursor = new DateTimeImmutable($date);
        for ($i = 0; $i < 42 && $samples < (int)$th['usual_start_weekdays']; $i++) {
            $cursor = $cursor->modify('-1 day');
            if ((int)$cursor->format('N') !== $day) {
                continue;
            }
            if (isset($clockIns[$cursor->format('Y-m-d')][$driverId])) {
                $samples++;
            }
        }
        if ($samples < (int)$th['usual_start_weekdays']) {
            $needHistory = true;
            break;
        }
    }
    if ($needHistory && $yesterday >= $lookbackFrom) {
        $history = bakery_dm_history_runs($db, $lookbackFrom, $yesterday);
    }
    $activity = bakery_dm_driver_last_activity($db, $date);
    $nowAt = $now ?? date('H:i:s');
    $nowMinutes = bakery_dm_clock_to_minutes($date . ' ' . $nowAt) ?? bakery_dm_clock_to_minutes($nowAt);
    $nowStamp = strtotime($date . ' ' . (strlen($nowAt) <= 8 ? $nowAt : substr($nowAt, -8))) ?: time();
    $fallbackStart = bakery_route_load_clock_minutes((string)$settings['route_start']);
    $notStarted = [];
    $silent = [];
    $etas = [];
    $lateRisk = 0;
    foreach ($driversReport as $driverId => $driver) {
        $driverId = (int)$driverId;
        if (empty($driver['built']) || isset($archived[$driverId])) {
            continue;
        }
        $usual = bakery_dm_usual_start_minutes($clockIns, $history, $driverId, $date, $fallbackStart);
        $driversReport[$driverId]['usual_start'] = $usual;
        $clockIn = $driver['clock_in'] ?? ($clockIns[$date][$driverId] ?? null);
        $hasActivity = $clockIn !== null || isset($activity[$driverId]) || !empty($driver['first_at']);
        if ($date === $today && !$hasActivity && $nowMinutes !== null
            && $nowMinutes >= $usual + (int)$th['not_started_grace_minutes']
            && (int)($driver['counts']['open'] ?? 0) > 0
        ) {
            $notStarted[] = [
                'driver_id' => $driverId,
                'name' => (string)$driver['name'],
                'usual_start' => $usual,
                'due' => $usual + (int)$th['not_started_grace_minutes'],
            ];
        }
        $openCount = (int)($driver['counts']['open'] ?? 0);
        if ($date === $today && $openCount > 0) {
            $lastAt = $activity[$driverId] ?? null;
            if ($lastAt === null && $clockIn !== null) {
                $lastAt = (string)$clockIn;
            }
            $anchor = $lastAt !== null ? (strtotime($lastAt) ?: 0) : strtotime($date . ' ' . sprintf('%02d:%02d:00', intdiv($usual, 60), $usual % 60));
            if ($anchor > 0 && ($nowStamp - $anchor) >= (int)$th['silent_minutes'] * 60 && ($hasActivity || ($nowMinutes !== null && $nowMinutes >= $usual + (int)$th['silent_minutes']))) {
                $silent[] = [
                    'driver_id' => $driverId,
                    'name' => (string)$driver['name'],
                    'open' => $openCount,
                    'last_at' => $lastAt,
                    'silent_minutes' => (int)floor(($nowStamp - $anchor) / 60),
                ];
            }
        }
        $driverEtas = bakery_dm_open_stop_etas($model, $driversReport[$driverId] + ['clock_in' => $clockIn, 'usual_start' => $usual], $date, $today, $date === $today ? $nowAt : null);
        $etas[$driverId] = $driverEtas;
        foreach ($driverEtas as $eta) {
            if (!empty($eta['late_risk'])) {
                $lateRisk++;
            }
        }
    }

    $totals = is_array($report) ? (array)($report['totals'] ?? []) : [];
    return [
        'date' => $date,
        'day' => $day,
        'updated_at' => date('c'),
        'max_stops' => $maxStops,
        'unassigned' => $unassigned,
        'over_limit' => $overLimit,
        'archived_routes' => $archivedRoutes,
        'not_started' => $notStarted,
        'silent' => $silent,
        'etas' => $etas,
        'counts' => [
            'unassigned' => count($unassigned),
            'over_limit' => count($overLimit),
            'archived' => count($archivedRoutes),
            'not_started' => count($notStarted),
            'silent' => count($silent),
            'late_risk' => $lateRisk,
            'stops' => (int)($totals['stops'] ?? 0),
            'delivered' => (int)($totals['delivered'] ?? 0),
            'open' => (int)($totals['open'] ?? 0),
            'missing' => (int)($totals['missing'] ?? 0),
        ],
        'needs_refresh' => bakery_dm_ready($db)['suggestions'] && bakery_dm_needs_refresh($db, $today),
        'strip' => bakery_dm_today_strip($db, $date, $report, [
            'unassigned' => count($unassigned),
            'open' => (int)($totals['open'] ?? 0),
            'delivered' => (int)($totals['delivered'] ?? 0),
        ]),
    ];
}

/**
 * Cheap Today strip: assign, deliver, close. Does not build the Daily Run.
 *
 * @param array<string, mixed>|null $report
 * @param array{unassigned:int, open:int, delivered:int} $counts
 * @return array{stages: list<array<string, mixed>>, next_action: ?array<string, mixed>}
 */
function bakery_dm_today_strip(PDO $db, string $date, ?array $report, array $counts): array
{
    $q = rawurlencode($date);
    $base = defined('BASE_URL') ? (string)BASE_URL : '';
    $unassigned = (int)$counts['unassigned'];
    $open = (int)$counts['open'];
    $delivered = (int)$counts['delivered'];
    $closed = false;
    if (table_exists($db, 'operating_day_closeouts')) {
        $stmt = $db->prepare('SELECT 1 FROM operating_day_closeouts WHERE operating_date = ? AND reopened_at IS NULL LIMIT 1');
        $stmt->execute([$date]);
        $closed = (bool)$stmt->fetchColumn();
    }
    $assignState = $unassigned > 0 ? 'needs_attention' : (((int)($report['totals']['stops'] ?? 0) > 0) ? 'complete' : 'empty');
    $deliverState = $open > 0 ? 'in_progress' : ($delivered > 0 ? 'complete' : 'not_started');
    $closeState = $closed ? 'complete' : (($delivered > 0 && $open === 0) ? 'needs_attention' : 'not_started');
    $stages = [
        [
            'key' => 'dispatch',
            'step' => 5,
            'label' => bakery_t('ux.stage.assign_load'),
            'ui_state' => $assignState,
            'href' => $base . 'driver_assignment.php?date=' . $q,
        ],
        [
            'key' => 'deliver',
            'step' => 6,
            'label' => bakery_t('ux.stage.deliver'),
            'ui_state' => $deliverState,
            'href' => $base . 'route_manager.php?date=' . $q,
        ],
        [
            'key' => 'closeout',
            'step' => 8,
            'label' => bakery_t('ux.stage.close_day'),
            'ui_state' => $closeState,
            'href' => $base . 'route_closeout.php?date=' . $q,
        ],
    ];
    $next = null;
    foreach ($stages as $stage) {
        if (!in_array($stage['ui_state'], ['complete', 'empty'], true)) {
            $next = $stage;
            break;
        }
    }
    return ['stages' => $stages, 'next_action' => $next];
}

/**
 * JSON the Today tab polls. Same counts as the page.
 *
 * @param array<string, mixed> $board
 * @return array<string, mixed>
 */
function bakery_dm_dispatch_json(array $board): array
{
    return [
        'ok' => true,
        'date' => (string)$board['date'],
        'updated_at' => (string)$board['updated_at'],
        'counts' => $board['counts'],
        'unassigned' => $board['unassigned'],
        'over_limit' => $board['over_limit'],
        'archived_routes' => $board['archived_routes'],
        'not_started' => $board['not_started'],
        'silent' => $board['silent'],
        'etas' => $board['etas'],
        'needs_refresh' => !empty($board['needs_refresh']),
        'max_stops' => (int)$board['max_stops'],
    ];
}
