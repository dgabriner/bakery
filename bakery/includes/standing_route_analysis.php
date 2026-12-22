<?php
/**
 * Store-by-store standing route analysis: history vs standing vs leftover.
 * Writes stay on standing_routes.php — dated orders still beat standing per customer.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/sf_baker.php';
require_once __DIR__ . '/audit_log.php';

/**
 * Last 56 completed days (yesterday back). Future generated assignments are excluded.
 *
 * @return array{0:string,1:string}
 */
function bakery_standing_route_history_bounds(): array
{
    $to = new DateTimeImmutable('yesterday');
    $from = $to->modify('-55 days');
    return [$from->format('Y-m-d'), $to->format('Y-m-d')];
}

function bakery_standing_zone_key(string $zone): string
{
    $z = strtolower(trim($zone));
    if ($z === '' || $z === 'no zone') {
        return 'unzoned';
    }
    if (strpos($z, 'centro') !== false) {
        return 'centro';
    }
    if (strpos($z, 'mission') !== false) {
        return 'mission';
    }
    if (strpos($z, 'daly') !== false) {
        return 'daly';
    }
    if (strpos($z, 'east') !== false) {
        return 'east';
    }
    if (strpos($z, 'north') !== false) {
        return 'north';
    }
    if (strpos($z, 'sour') !== false) {
        return 'sour';
    }
    return 'other';
}

function bakery_standing_zone_is_fuzzy(int $dow, string $zoneKey): bool
{
    return ($dow === 2 || $dow === 6) && $zoneKey === 'mission';
}

/**
 * Connection for helpers that used to be pure. Pages already have $db;
 * CLI tests load database.php, which leaves $db in the caller, not here.
 */
function bakery_standing_route_pdo(?PDO $db = null): ?PDO
{
    if ($db instanceof PDO) {
        return $db;
    }
    if (isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
        return $GLOBALS['db'];
    }
    if (function_exists('check_mysql_connection')) {
        try {
            $connected = check_mysql_connection();
            return $connected instanceof PDO ? $connected : null;
        } catch (Throwable $e) {
            return null;
        }
    }
    return null;
}

/** Drop the cached zone-winner map after a test seeds new dated routes. */
function bakery_standing_zone_fallback_reset(): void
{
    bakery_standing_zone_fallback_map(null, true);
    bakery_standing_route_fill_driver_ids(null, true);
}

/**
 * Cover drivers: active drivers who delivered in the last 8 weeks and hold
 * no standing routes. Empty when nobody holds a standing route yet, so a
 * new board can still suggest a driver.
 *
 * @return list<int>
 */
function bakery_standing_route_fill_driver_ids(?PDO $db = null, bool $reset = false): array
{
    static $cache = null;
    static $cacheKey = '';
    if ($reset) {
        $cache = null;
        $cacheKey = '';
        return [];
    }
    $db = bakery_standing_route_pdo($db);
    if (!$db instanceof PDO) {
        return [];
    }
    $key = spl_object_hash($db);
    if (is_array($cache) && $cacheKey === $key) {
        return $cache;
    }

    $standingIds = [];
    if (function_exists('table_exists') && table_exists($db, 'standing_routes')) {
        foreach ($db->query('SELECT DISTINCT driver_id FROM standing_routes WHERE driver_id IS NOT NULL AND driver_id > 0') as $row) {
            $standingIds[(int)$row['driver_id']] = true;
        }
    }
    if (!$standingIds) {
        $cache = [];
        $cacheKey = $key;
        return [];
    }

    [$from, $to] = bakery_standing_route_history_bounds();
    $archiveSql = (function_exists('bakery_drivers_support_archive_column') && bakery_drivers_support_archive_column($db))
        ? ' AND COALESCE(d.archived, 0) = 0'
        : '';
    $stmt = $db->prepare(
        "SELECT DISTINCT doa.driver_id
         FROM daily_order_assignments doa
         JOIN drivers d ON d.id = doa.driver_id
         WHERE doa.delivery_date BETWEEN ? AND ?
           AND COALESCE(doa.delivery_status, 'pending') <> 'cancelled'
           $archiveSql"
    );
    $stmt->execute([$from, $to]);

    $fill = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $driverId) {
        $id = (int)$driverId;
        if ($id > 0 && !isset($standingIds[$id])) {
            $fill[] = $id;
        }
    }
    $cache = $fill;
    $cacheKey = $key;
    return $fill;
}

/**
 * Older callers still pass one fill id. Store analysis passes the data-driven list.
 *
 * @param int|list<int>|null $fillDriverIds
 * @return list<int>
 */
function bakery_standing_route_normalize_fill_ids($fillDriverIds): array
{
    if (is_array($fillDriverIds)) {
        $ids = [];
        foreach ($fillDriverIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }
    if ($fillDriverIds !== null && (int)$fillDriverIds > 0) {
        return [(int)$fillDriverIds];
    }
    return [];
}

/**
 * Active driver who served each zone most on each weekday in the last 8 weeks.
 * One query. Archived drivers and cover drivers with no standing routes are left out.
 *
 * @return array<int, array<string, array{id:int,name:string,visits:int}>>
 */
function bakery_standing_zone_fallback_map(?PDO $db = null, bool $reset = false): array
{
    static $cache = null;
    static $cacheKey = '';
    if ($reset) {
        $cache = null;
        $cacheKey = '';
        return [];
    }
    $db = bakery_standing_route_pdo($db);
    if (!$db instanceof PDO) {
        return [];
    }
    $key = spl_object_hash($db);
    if (is_array($cache) && $cacheKey === $key) {
        return $cache;
    }

    [$from, $to] = bakery_standing_route_history_bounds();
    $origin = function_exists('bakery_sfb_ops_origin_clause') ? bakery_sfb_ops_origin_clause('c', $db) : '';
    $archiveSql = (function_exists('bakery_drivers_support_archive_column') && bakery_drivers_support_archive_column($db))
        ? ' AND COALESCE(d.archived, 0) = 0'
        : '';
    $stmt = $db->prepare(
        "SELECT WEEKDAY(doa.delivery_date) + 1 AS dow,
                COALESCE(c.zone, '') AS zone,
                doa.driver_id,
                COALESCE(d.name, '') AS name,
                COUNT(*) AS visits,
                MAX(doa.delivery_date) AS last_date
         FROM daily_order_assignments doa
         JOIN daily_orders ord ON ord.id = doa.daily_order_id
         JOIN customers c ON c.id = ord.customer_id
         JOIN drivers d ON d.id = doa.driver_id
         WHERE doa.delivery_date BETWEEN ? AND ?
           AND COALESCE(doa.delivery_status, 'pending') <> 'cancelled'
           $archiveSql
           $origin
         GROUP BY WEEKDAY(doa.delivery_date) + 1, COALESCE(c.zone, ''), doa.driver_id, d.name"
    );
    $stmt->execute([$from, $to]);

    $fillIds = array_fill_keys(bakery_standing_route_fill_driver_ids($db), true);
    $best = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dow = (int)$row['dow'];
        $zoneKey = bakery_standing_zone_key((string)$row['zone']);
        $driverId = (int)$row['driver_id'];
        $name = (string)$row['name'];
        $visits = (int)$row['visits'];
        if ($dow < 1 || $dow > 7 || $driverId <= 0 || $visits <= 0) {
            continue;
        }
        if (isset($fillIds[$driverId])) {
            continue;
        }
        $last = (string)$row['last_date'];
        $current = $best[$dow][$zoneKey] ?? null;
        $better = $current === null
            || $visits > (int)$current['visits']
            || ($visits === (int)$current['visits'] && $last > (string)$current['last_date'])
            || ($visits === (int)$current['visits'] && $last === (string)$current['last_date'] && $driverId < (int)$current['id']);
        if ($better) {
            $best[$dow][$zoneKey] = [
                'id' => $driverId,
                'name' => $name,
                'visits' => $visits,
                'last_date' => $last,
            ];
        }
    }

    $map = [];
    foreach ($best as $dow => $zones) {
        foreach ($zones as $zoneKey => $pick) {
            $map[(int)$dow][$zoneKey] = [
                'id' => (int)$pick['id'],
                'name' => (string)$pick['name'],
                'visits' => (int)$pick['visits'],
            ];
        }
    }
    $cache = $map;
    $cacheKey = $key;
    return $map;
}

/**
 * The active driver who most often served this zone on this weekday.
 * Null when nobody did, or when the day is a fuzzy Mission day.
 *
 * @return array{id:int,name:string,visits:int}|null
 */
function bakery_standing_zone_fallback_driver(int $dow, string $zone, ?PDO $db = null): ?array
{
    $dow = bakery_normalize_standing_day($dow);
    $zoneKey = bakery_standing_zone_key($zone);
    if (bakery_standing_zone_is_fuzzy($dow, $zoneKey)) {
        return null;
    }
    $map = bakery_standing_zone_fallback_map($db);
    return $map[$dow][$zoneKey] ?? null;
}

/**
 * Lowercase driver name for callers that still look a driver up by name
 * (lead signup). Null = do not guess.
 */
function bakery_standing_zone_fallback_name(int $dow, string $zoneKey): ?string
{
    $pick = bakery_standing_zone_fallback_driver($dow, $zoneKey);
    if ($pick === null) {
        return null;
    }
    $name = strtolower(trim((string)$pick['name']));
    return $name !== '' ? $name : null;
}

/**
 * Encode one standing-route snapshot for the audit row.
 *
 * @param array{driver_id:?int,route_order:?int,day:int} $snap
 */
function bakery_standing_route_audit_pack(array $snap): string
{
    return (string)json_encode([
        'day' => (int)$snap['day'],
        'driver_id' => $snap['driver_id'] === null ? null : (int)$snap['driver_id'],
        'route_order' => $snap['route_order'] === null ? null : (int)$snap['route_order'],
    ], JSON_UNESCAPED_UNICODE);
}

/**
 * @return array{day:int,driver_id:?int,route_order:?int}
 */
function bakery_standing_route_audit_unpack(?string $raw, int $day): array
{
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($decoded)) {
        return ['day' => $day, 'driver_id' => null, 'route_order' => null];
    }
    return [
        'day' => isset($decoded['day']) ? (int)$decoded['day'] : $day,
        'driver_id' => array_key_exists('driver_id', $decoded) && $decoded['driver_id'] !== null ? (int)$decoded['driver_id'] : null,
        'route_order' => array_key_exists('route_order', $decoded) && $decoded['route_order'] !== null ? (int)$decoded['route_order'] : null,
    ];
}

/**
 * One field_audit row for a real standing-route change. Same driver and
 * same stop position write nothing.
 */
function bakery_standing_route_audit_write(
    PDO $db,
    int $customerId,
    int $dayOfWeek,
    ?int $oldDriverId,
    ?int $newDriverId,
    $oldOrder,
    $newOrder
): void {
    $dayOfWeek = bakery_normalize_standing_day($dayOfWeek);
    $oldOrder = $oldOrder === null || $oldOrder === '' ? null : (int)$oldOrder;
    $newOrder = $newOrder === null || $newOrder === '' ? null : (int)$newOrder;
    $oldDriverId = $oldDriverId !== null && $oldDriverId > 0 ? $oldDriverId : null;
    $newDriverId = $newDriverId !== null && $newDriverId > 0 ? $newDriverId : null;
    if ($oldDriverId === $newDriverId && $oldOrder === $newOrder) {
        return;
    }
    if ($customerId <= 0 || $dayOfWeek < 1 || $dayOfWeek > 7) {
        return;
    }
    $action = 'update';
    if ($oldDriverId === null && $newDriverId !== null) {
        $action = 'add';
    } elseif ($oldDriverId !== null && $newDriverId === null) {
        $action = 'remove';
    }
    bakery_audit_write(
        $db,
        'standing_route',
        $customerId,
        $action,
        'day_' . $dayOfWeek,
        bakery_standing_route_audit_pack(['day' => $dayOfWeek, 'driver_id' => $oldDriverId, 'route_order' => $oldOrder]),
        bakery_standing_route_audit_pack(['day' => $dayOfWeek, 'driver_id' => $newDriverId, 'route_order' => $newOrder])
    );
}

/**
 * Latest standing-route change per store and weekday.
 *
 * @return array<int, array<int, array<string,mixed>>>
 */
function bakery_standing_route_last_changes(PDO $db, ?int $onlyCustomerId = null): array
{
    if (!bakery_audit_ready($db)) {
        return [];
    }
    $sql = "SELECT a.entity_id, a.field, a.old_value, a.new_value, a.created_at,
                   a.actor_user_id, a.request_path, a.action
            FROM field_audit a
            INNER JOIN (
                SELECT entity_id, field, MAX(id) AS id
                FROM field_audit
                WHERE entity_type = 'standing_route'";
    $params = [];
    if ($onlyCustomerId !== null && $onlyCustomerId > 0) {
        $sql .= ' AND entity_id = ?';
        $params[] = $onlyCustomerId;
    }
    $sql .= ' GROUP BY entity_id, field
            ) latest ON latest.id = a.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $driverNames = [];
    foreach (bakery_get_drivers($db, true) as $driver) {
        $driverNames[(int)$driver['id']] = (string)$driver['name'];
    }
    $dayShort = function_exists('bakery_day_names') ? bakery_day_names(true) : [];
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $actorIds = [];
    foreach ($rows as $row) {
        $actorId = $row['actor_user_id'] !== null ? (int)$row['actor_user_id'] : 0;
        if ($actorId > 0) {
            $actorIds[$actorId] = $actorId;
        }
    }
    $actorNames = bakery_standing_route_actor_names($db, array_values($actorIds));
    $unknownWho = bakery_standing_route_plain('standing_routes.last_who_unknown', 'Someone', [], 'Alguien');

    $out = [];
    foreach ($rows as $row) {
        $customerId = (int)$row['entity_id'];
        $field = (string)$row['field'];
        if (!preg_match('/^day_([1-7])$/', $field, $match)) {
            continue;
        }
        $day = (int)$match[1];
        $old = bakery_standing_route_audit_unpack($row['old_value'] !== null ? (string)$row['old_value'] : null, $day);
        $new = bakery_standing_route_audit_unpack($row['new_value'] !== null ? (string)$row['new_value'] : null, $day);
        $actorId = $row['actor_user_id'] !== null ? (int)$row['actor_user_id'] : 0;
        $who = $actorId > 0 ? (string)($actorNames[$actorId] ?? $unknownWho) : $unknownWho;
        $when = bakery_standing_route_last_change_when((string)$row['created_at']);
        $out[$customerId][$day] = [
            'customer_id' => $customerId,
            'day' => $day,
            'old_driver_id' => $old['driver_id'],
            'new_driver_id' => $new['driver_id'],
            'old_route_order' => $old['route_order'],
            'new_route_order' => $new['route_order'],
            'old_driver_name' => $old['driver_id'] ? ($driverNames[$old['driver_id']] ?? ('#' . $old['driver_id'])) : '',
            'new_driver_name' => $new['driver_id'] ? ($driverNames[$new['driver_id']] ?? ('#' . $new['driver_id'])) : '',
            'created_at' => (string)$row['created_at'],
            'actor_user_id' => $actorId > 0 ? $actorId : null,
            'actor_name' => $who,
            'request_path' => (string)($row['request_path'] ?? ''),
            'action' => (string)$row['action'],
            'label' => bakery_standing_route_last_change_label(
                $old,
                $new,
                $driverNames,
                (string)($dayShort[$day] ?? $day),
                $who,
                $when
            ),
        ];
    }
    return $out;
}

/**
 * One users lookup for every actor on the latest standing-route rows.
 *
 * @param list<int> $userIds
 * @return array<int,string>
 */
function bakery_standing_route_actor_names(PDO $db, array $userIds): array
{
    $ids = [];
    foreach ($userIds as $userId) {
        $userId = (int)$userId;
        if ($userId > 0) {
            $ids[$userId] = $userId;
        }
    }
    if (!$ids || !function_exists('table_exists') || !table_exists($db, 'users')) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT id, display_name FROM users WHERE id IN ($placeholders)");
    $stmt->execute(array_values($ids));
    $names = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = trim((string)($row['display_name'] ?? ''));
        if ($name !== '') {
            $names[(int)$row['id']] = $name;
        }
    }
    return $names;
}

/** Short date and time for a last-change label, for example "Dec 22 5:40". */
function bakery_standing_route_last_change_when(string $createdAt): string
{
    $moment = function_exists('bakery_locale_moment') ? bakery_locale_moment($createdAt) : null;
    if (!$moment) {
        try {
            $moment = new DateTimeImmutable($createdAt);
        } catch (Throwable $e) {
            return $createdAt;
        }
    }
    $date = function_exists('bakery_localized_compact_date')
        ? bakery_localized_compact_date($moment)
        : $moment->format('M j');
    $hour12 = ((int)$moment->format('G')) % 12;
    if ($hour12 === 0) {
        $hour12 = 12;
    }
    return $date . ' ' . $hour12 . ':' . $moment->format('i');
}

/**
 * @param array{day:int,driver_id:?int,route_order:?int} $old
 * @param array{day:int,driver_id:?int,route_order:?int} $new
 * @param array<int,string> $driverNames
 */
function bakery_standing_route_last_change_label(
    array $old,
    array $new,
    array $driverNames,
    string $dayLabel,
    string $who = '',
    string $when = ''
): string {
    $oldName = $old['driver_id'] ? ($driverNames[$old['driver_id']] ?? ('#' . $old['driver_id'])) : '';
    $newName = $new['driver_id'] ? ($driverNames[$new['driver_id']] ?? ('#' . $new['driver_id'])) : '';
    $none = bakery_standing_route_plain('standing_routes.no_driver', 'No driver', [], 'Sin repartidor');
    $who = $who !== '' ? $who : bakery_standing_route_plain('standing_routes.last_who_unknown', 'Someone', [], 'Alguien');
    if ($old['driver_id'] !== $new['driver_id']) {
        if ($old['driver_id'] === null) {
            return bakery_standing_route_plain('standing_routes.last_added', 'Added to :to · :day · :who, :when', [
                'to' => $newName !== '' ? $newName : $none,
                'day' => $dayLabel,
                'who' => $who,
                'when' => $when,
            ], 'Se agregó a :to · :day · :who, :when');
        }
        if ($new['driver_id'] === null) {
            return bakery_standing_route_plain('standing_routes.last_removed', 'Taken off :from · :day · :who, :when', [
                'from' => $oldName !== '' ? $oldName : $none,
                'day' => $dayLabel,
                'who' => $who,
                'when' => $when,
            ], 'Se quitó de :from · :day · :who, :when');
        }
        return bakery_standing_route_plain('standing_routes.last_moved', 'Moved from :from to :to · :day · :who, :when', [
            'from' => $oldName,
            'to' => $newName,
            'day' => $dayLabel,
            'who' => $who,
            'when' => $when,
        ], 'Pasó de :from a :to · :day · :who, :when');
    }
    return bakery_standing_route_plain('standing_routes.last_reordered', 'Stop :from_pos → :to_pos · :day · :who, :when', [
        'from_pos' => $old['route_order'] === null ? '–' : (string)$old['route_order'],
        'to_pos' => $new['route_order'] === null ? '–' : (string)$new['route_order'],
        'day' => $dayLabel,
        'who' => $who,
        'when' => $when,
    ], 'Parada :from_pos → :to_pos · :day · :who, :when');
}

/** Translate when the key is already in the catalog; otherwise use the locale fallback. */
function bakery_standing_route_plain(string $key, string $fallback, array $params = [], string $fallbackEs = ''): string
{
    if (function_exists('bakery_t')) {
        $text = bakery_t($key, $params);
        if ($text !== $key) {
            return $text;
        }
    }
    if ($fallbackEs !== '' && function_exists('bakery_locale') && bakery_locale() === 'es') {
        $fallback = $fallbackEs;
    }
    foreach ($params as $name => $value) {
        $fallback = str_replace(':' . ltrim((string)$name, ':'), (string)$value, $fallback);
    }
    return $fallback;
}

/**
 * A usual driver is suggested only while active ($driversByName lists active
 * drivers), so "Apply" never targets an archived driver. The zone fallback is
 * suggested only on a day the store actually has deliveries or standing orders
 * (a store that is never delivered on Sunday gets no Sunday suggestion), and
 * never against a standing driver who has delivered there in the window.
 *
 * @param int|list<int>|null $fillDriverIds cover drivers with deliveries and no standing routes
 * @param array<string,int> $driversByName lowercase name => id, active drivers only
 * @param list<array{driver_id:int,name:string,visits:int}> $mix
 * @return array{
 *   status:string,
 *   suggest_driver_id:?int,
 *   reason_key:string,
 *   reason_params:array<string,string|int>,
 *   applyable:bool,
 *   usual_share:float,
 *   usual_visits:int,
 *   usual_driver_id:?int,
 *   usual_name:?string
 * }
 */
function bakery_standing_route_decide(
    ?int $standingDriverId,
    array $mix,
    int $dow,
    string $zone,
    bool $hasStandingOrders,
    $fillDriverIds,
    array $driversByName
): array {
    $fillIds = bakery_standing_route_normalize_fill_ids($fillDriverIds);
    $zoneKey = bakery_standing_zone_key($zone);
    $total = 0;
    foreach ($mix as $row) {
        $total += (int)$row['visits'];
    }
    usort($mix, static function ($a, $b) {
        return ((int)$b['visits'] <=> (int)$a['visits']);
    });
    $top = $mix[0] ?? null;
    $share = ($top && $total > 0) ? ((int)$top['visits'] / $total) : 0.0;
    $usualId = null;
    $usualName = null;
    $usualVisits = 0;
    if ($top && $total >= 2 && $share >= 0.70) {
        $usualId = (int)$top['driver_id'];
        $usualName = (string)$top['name'];
        $usualVisits = (int)$top['visits'];
    }

    $fallbackPick = bakery_standing_zone_fallback_driver($dow, $zone);
    $fallbackId = $fallbackPick !== null ? (int)$fallbackPick['id'] : null;
    $fallbackName = $fallbackPick !== null ? (string)$fallbackPick['name'] : null;
    $activeIds = array_map('intval', array_values($driversByName));
    if ($fallbackId !== null && !in_array($fallbackId, $activeIds, true)) {
        $fallbackId = null;
        $fallbackName = null;
    }
    $fuzzy = bakery_standing_zone_is_fuzzy($dow, $zoneKey);

    $usualActive = $usualId !== null && in_array($usualId, array_map('intval', array_values($driversByName)), true);
    $hasDemand = $total > 0 || $hasStandingOrders;
    // A standing driver who really delivers here is not overruled by a zone guess.
    $standingDrives = false;
    foreach ($mix as $row) {
        if ($standingDriverId !== null && (int)$row['driver_id'] === $standingDriverId && (int)$row['visits'] > 0) {
            $standingDrives = true;
        }
    }
    $zoneMaySuggest = $hasDemand && (!$standingDrives || $fallbackId === $standingDriverId);

    $base = [
        'usual_share' => $share,
        'usual_visits' => $usualVisits,
        'usual_driver_id' => $usualId,
        'usual_name' => $usualName,
        'usual_archived' => $usualId !== null && !$usualActive,
    ];

    if ($usualId !== null && in_array($usualId, $fillIds, true)) {
        return array_merge($base, [
            'status' => 'fill',
            'suggest_driver_id' => null,
            'reason_key' => 'standing_routes.reason_fill',
            'reason_params' => [],
            'applyable' => false,
        ]);
    }

    $suggestId = null;
    $reasonKey = 'standing_routes.reason_empty';
    $reasonParams = [];

    if ($usualId !== null && $usualActive && !in_array($usualId, $fillIds, true)) {
        $suggestId = $usualId;
        $reasonKey = 'standing_routes.reason_usual';
        $reasonParams = [
            'driver' => (string)$usualName,
            'visits' => $usualVisits,
            'total' => $total,
        ];
    } elseif ($fuzzy) {
        $reasonKey = 'standing_routes.reason_fuzzy';
    } elseif ($fallbackId !== null && !in_array($fallbackId, $fillIds, true) && $zoneMaySuggest) {
        $suggestId = $fallbackId;
        $reasonKey = 'standing_routes.reason_zone';
        $reasonParams = ['driver' => $fallbackName !== null ? $fallbackName : ''];
    } elseif ($total > 0 && $share < 0.70) {
        $reasonKey = 'standing_routes.reason_split';
    } elseif ($hasStandingOrders && $standingDriverId === null) {
        $reasonKey = 'standing_routes.reason_orders';
    }

    if ($suggestId === null) {
        $status = 'empty';
        if ($standingDriverId !== null) {
            $status = 'keep';
            $reasonKey = 'standing_routes.reason_keep';
        } elseif ($usualId !== null && !$usualActive && !in_array($usualId, $fillIds, true)) {
            // The usual driver has been archived and nothing else stands out.
            $status = 'ask';
            $reasonKey = 'standing_routes.reason_usual_archived';
            $reasonParams = ['driver' => (string)$usualName];
        } elseif ($fuzzy || $reasonKey === 'standing_routes.reason_split' || $reasonKey === 'standing_routes.reason_fuzzy') {
            $status = 'ask';
        } elseif ($hasStandingOrders) {
            $status = 'orders';
        }
        return array_merge($base, [
            'status' => $status,
            'suggest_driver_id' => null,
            'reason_key' => $reasonKey,
            'reason_params' => $reasonParams,
            'applyable' => false,
        ]);
    }

    if ($standingDriverId === $suggestId) {
        return array_merge($base, [
            'status' => 'match',
            'suggest_driver_id' => $suggestId,
            'reason_key' => $reasonKey,
            'reason_params' => $reasonParams,
            'applyable' => false,
        ]);
    }
    if ($standingDriverId === null) {
        return array_merge($base, [
            'status' => 'add',
            'suggest_driver_id' => $suggestId,
            'reason_key' => $reasonKey,
            'reason_params' => $reasonParams,
            'applyable' => true,
        ]);
    }
    return array_merge($base, [
        'status' => 'change',
        'suggest_driver_id' => $suggestId,
        'reason_key' => $reasonKey,
        'reason_params' => $reasonParams,
        'applyable' => true,
    ]);
}

function bakery_standing_route_save(PDO $db, int $customerId, int $driverId, int $dayOfWeek): void
{
    bakery_require_role(['administrator', 'manager']);
    $dayOfWeek = bakery_normalize_standing_day($dayOfWeek);
    if ($customerId < 1 || $dayOfWeek < 1 || $dayOfWeek > 7) {
        throw new InvalidArgumentException('Invalid standing route');
    }
    if (!bakery_sfb_ops_customer_allowed($db, $customerId)) {
        throw new RuntimeException('Synthetic SF Bakers cannot be added to standing routes');
    }
    if ($driverId > 0) {
        $driver = bakery_get_driver_by_id($db, $driverId);
        if (!$driver) {
            throw new RuntimeException('Driver not found');
        }
        if ((int)($driver['archived'] ?? 0) === 1) {
            throw new RuntimeException('Cannot assign standing routes to an archived driver');
        }
    }

    // One customer has at most one standing driver per weekday. Replace it in
    // one transaction so a failure never leaves the customer off every route.
    // Same driver keeps its stop position; a new driver gets the stop at the
    // end of that driver's day instead of a blank position.
    $dayClause = $dayOfWeek === 7 ? 'IN (0, 7)' : '= ?';
    $dayParams = $dayOfWeek === 7 ? [] : [$dayOfWeek];
    $hasOrder = function_exists('column_exists') && column_exists($db, 'standing_routes', 'route_order');

    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        $current = $db->prepare(
            'SELECT driver_id' . ($hasOrder ? ', route_order' : '') . "
             FROM standing_routes WHERE customer_id = ? AND day_of_week $dayClause
             ORDER BY id LIMIT 1 FOR UPDATE"
        );
        $current->execute(array_merge([$customerId], $dayParams));
        $currentRow = $current->fetch(PDO::FETCH_ASSOC) ?: null;
        $oldDriverId = $currentRow ? (int)$currentRow['driver_id'] : null;
        $oldOrder = ($hasOrder && $currentRow && $currentRow['route_order'] !== null)
            ? (int)$currentRow['route_order']
            : null;

        $stmt = $db->prepare("DELETE FROM standing_routes WHERE customer_id = ? AND day_of_week $dayClause");
        $stmt->execute(array_merge([$customerId], $dayParams));

        $newOrder = null;
        if ($driverId > 0) {
            if ($hasOrder) {
                if ($currentRow && (int)$currentRow['driver_id'] === $driverId && $currentRow['route_order'] !== null) {
                    $newOrder = (int)$currentRow['route_order'];
                } else {
                    $newOrder = bakery_standing_route_next_order($db, $driverId, $dayOfWeek);
                }
                $db->prepare(
                    'INSERT INTO standing_routes (driver_id, customer_id, day_of_week, route_order) VALUES (?, ?, ?, ?)'
                )->execute([$driverId, $customerId, $dayOfWeek, $newOrder]);
            } else {
                $db->prepare(
                    'INSERT INTO standing_routes (driver_id, customer_id, day_of_week) VALUES (?, ?, ?)'
                )->execute([$driverId, $customerId, $dayOfWeek]);
            }
            // A new route day starts from the store's regular order.
            require_once __DIR__ . '/customer_order_mutations.php';
            bakery_customer_seed_route_day_standing($db, $customerId, $dayOfWeek);
        }
        bakery_standing_route_audit_write(
            $db,
            $customerId,
            $dayOfWeek,
            $oldDriverId,
            $driverId > 0 ? $driverId : null,
            $oldOrder,
            $driverId > 0 ? $newOrder : null
        );
        if ($own) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Save the stop order of one driver's standing route for one weekday.
 *
 * The one writer for standing stop order (Driver Management and the Delivery
 * Manager). The submitted stores must be exactly the stores on that route now,
 * so a route that changed while someone reordered it is refused, not half-saved.
 * Sunday is 7; legacy Sunday rows stored as 0 are included.
 *
 * @param list<int> $customerIds stores in the new visit order
 */
function bakery_standing_route_save_order(PDO $db, int $driverId, int $dayOfWeek, array $customerIds): void
{
    bakery_require_role(['administrator', 'manager']);
    if ($dayOfWeek === 0) {
        $dayOfWeek = 7;
    }
    if ($driverId <= 0 || $dayOfWeek < 1 || $dayOfWeek > 7) {
        throw new InvalidArgumentException('Invalid route order request');
    }
    $customerIds = array_values(array_unique(array_filter(
        array_map('intval', $customerIds),
        static fn(int $id): bool => $id > 0
    )));
    $daySql = $dayOfWeek === 7 ? 'day_of_week IN (0, 7)' : 'day_of_week = ?';
    $params = $dayOfWeek === 7 ? [$driverId] : [$driverId, $dayOfWeek];

    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        $hasOrder = function_exists('column_exists') && column_exists($db, 'standing_routes', 'route_order');
        $check = $db->prepare(
            'SELECT customer_id' . ($hasOrder ? ', route_order' : '') . " FROM standing_routes WHERE driver_id = ? AND $daySql FOR UPDATE"
        );
        $check->execute($params);
        $beforeOrder = [];
        foreach ($check->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cid = (int)$row['customer_id'];
            if ($cid > 0 && !isset($beforeOrder[$cid])) {
                $beforeOrder[$cid] = ($hasOrder && $row['route_order'] !== null) ? (int)$row['route_order'] : null;
            }
        }
        $existingIds = array_map('intval', array_keys($beforeOrder));
        sort($existingIds);
        $submittedIds = $customerIds;
        sort($submittedIds);
        if ($existingIds !== $submittedIds) {
            throw new RuntimeException('The route changed while it was being reordered. Refresh and try again.');
        }
        $db->prepare("UPDATE standing_routes SET route_order = route_order + 10000 WHERE driver_id = ? AND $daySql")
            ->execute($params);
        $update = $db->prepare("UPDATE standing_routes SET route_order = ? WHERE driver_id = ? AND customer_id = ? AND $daySql");
        foreach ($customerIds as $index => $customerId) {
            $newPos = $index + 1;
            $update->execute($dayOfWeek === 7
                ? [$newPos, $driverId, $customerId]
                : [$newPos, $driverId, $customerId, $dayOfWeek]);
            bakery_standing_route_audit_write(
                $db,
                $customerId,
                $dayOfWeek,
                $driverId,
                $driverId,
                $beforeOrder[$customerId] ?? null,
                $newPos
            );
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
}

/**
 * The position at the end of one driver's standing route for a weekday.
 * Sunday is 7; legacy Sunday rows stored as 0 count too.
 */
function bakery_standing_route_next_order(PDO $db, int $driverId, int $dayOfWeek): int
{
    $dayOfWeek = bakery_normalize_standing_day($dayOfWeek);
    $daySql = $dayOfWeek === 7 ? 'day_of_week IN (0, 7)' : 'day_of_week = ?';
    $stmt = $db->prepare("SELECT COALESCE(MAX(route_order), 0) FROM standing_routes WHERE driver_id = ? AND $daySql");
    $stmt->execute($dayOfWeek === 7 ? [$driverId] : [$driverId, $dayOfWeek]);
    return (int)$stmt->fetchColumn() + 1;
}

/**
 * Standing route days with stops that have no position in the route.
 *
 * The overnight build puts those stops last, in the order they were added, so the
 * driver's route starts out of order. Counts only active stores (the stops the build uses).
 *
 * @return list<array{driver_id:int, driver_name:string, day_of_week:int, missing:int, stops:int}>
 */
function bakery_standing_route_missing_order(PDO $db): array
{
    if (!table_exists($db, 'standing_routes') || !column_exists($db, 'standing_routes', 'route_order')) {
        return [];
    }
    $rows = $db->query(
        "SELECT sr.driver_id, COALESCE(d.name, '') AS driver_name,
                CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END AS dow,
                SUM(CASE WHEN sr.route_order IS NULL THEN 1 ELSE 0 END) AS missing,
                COUNT(*) AS stops
         FROM standing_routes sr
         JOIN customers c ON c.id = sr.customer_id AND c.is_active = 1
         LEFT JOIN drivers d ON d.id = sr.driver_id
         WHERE sr.driver_id > 0
         GROUP BY sr.driver_id, d.name, CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END
         HAVING SUM(CASE WHEN sr.route_order IS NULL THEN 1 ELSE 0 END) > 0
         ORDER BY d.name, dow"
    )->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) {
        $out[] = [
            'driver_id' => (int)$row['driver_id'],
            'driver_name' => (string)$row['driver_name'],
            'day_of_week' => (int)$row['dow'],
            'missing' => (int)$row['missing'],
            'stops' => (int)$row['stops'],
        ];
    }
    return $out;
}

/**
 * A visit order for one driver's weekday route that gives every stop a position.
 *
 * Stops that already have a position keep their order. A stop without one goes
 * where this driver has recently delivered it on this weekday: its average place in
 * the dated routes of the last $weeks weeks. Each place is relative to that day's
 * route, so a long and a short day count the same. Stops not on any recent route go
 * after the rest, by name; inactive stores go last. Every row on the route is in the
 * result, so it can be passed to bakery_standing_route_save_order.
 *
 * @return list<int> customer ids in visit order
 */
function bakery_standing_route_order_from_history(PDO $db, int $driverId, int $dayOfWeek, int $weeks = 8, ?string $today = null): array
{
    $dayOfWeek = bakery_normalize_standing_day($dayOfWeek);
    $daySql = $dayOfWeek === 7 ? 'sr.day_of_week IN (0, 7)' : 'sr.day_of_week = ?';
    $stmt = $db->prepare(
        "SELECT sr.customer_id, sr.route_order, COALESCE(c.name, '') AS name, COALESCE(c.is_active, 0) AS is_active
         FROM standing_routes sr
         LEFT JOIN customers c ON c.id = sr.customer_id
         WHERE sr.driver_id = ? AND $daySql
         ORDER BY sr.id"
    );
    $stmt->execute($dayOfWeek === 7 ? [$driverId] : [$driverId, $dayOfWeek]);
    $stops = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cid = (int)$row['customer_id'];
        if ($cid <= 0 || isset($stops[$cid])) {
            continue;
        }
        $stops[$cid] = [
            'id' => $cid,
            'order' => $row['route_order'] === null ? null : (int)$row['route_order'],
            'name' => (string)$row['name'],
            'active' => (int)$row['is_active'] === 1,
        ];
    }
    if ($stops === []) {
        return [];
    }

    // Recent places: each dated route of this driver on this weekday, positions scaled to 0..1.
    $today = $today ?? (function_exists('bakery_operating_today_date') ? bakery_operating_today_date() : date('Y-m-d'));
    $from = (new DateTimeImmutable($today))->modify('-' . max(1, $weeks) . ' weeks')->format('Y-m-d');
    $history = $db->prepare(
        "SELECT doa.delivery_date, do.customer_id
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         WHERE doa.driver_id = ? AND doa.delivery_date >= ? AND doa.delivery_date < ?
           AND doa.route_order IS NOT NULL
         ORDER BY doa.delivery_date, doa.route_order, doa.id"
    );
    $history->execute([$driverId, $from, $today]);
    $routes = [];
    foreach ($history->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $date = (string)$row['delivery_date'];
        if ((int)date('N', strtotime($date)) !== $dayOfWeek) {
            continue;
        }
        $cid = (int)$row['customer_id'];
        if (!in_array($cid, $routes[$date] ?? [], true)) {
            $routes[$date][] = $cid;
        }
    }
    $sum = [];
    $count = [];
    foreach ($routes as $route) {
        $n = count($route);
        foreach ($route as $index => $cid) {
            $sum[$cid] = ($sum[$cid] ?? 0.0) + ($n > 1 ? $index / ($n - 1) : 0.5);
            $count[$cid] = ($count[$cid] ?? 0) + 1;
        }
    }
    $place = static function (int $cid) use ($sum, $count): ?float {
        return isset($count[$cid]) ? $sum[$cid] / $count[$cid] : null;
    };

    $placed = [];
    $waiting = [];
    $unknown = [];
    $inactive = [];
    foreach ($stops as $stop) {
        if (!$stop['active']) {
            $inactive[] = $stop;
        } elseif ($stop['order'] !== null) {
            $placed[] = $stop;
        } elseif ($place($stop['id']) !== null) {
            $waiting[] = $stop + ['place' => $place($stop['id'])];
        } else {
            $unknown[] = $stop;
        }
    }
    usort($placed, static fn(array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
    usort($waiting, static fn(array $a, array $b): int => [$a['place'], $a['name']] <=> [$b['place'], $b['name']]);
    $byName = static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id'];
    usort($unknown, $byName);
    usort($inactive, $byName);

    // Keep the placed stops in their order. Before each placed stop with a recent place,
    // put the waiting stops the driver has been reaching earlier than it.
    $result = [];
    foreach ($placed as $stop) {
        $anchor = $place($stop['id']);
        if ($anchor !== null) {
            while ($waiting !== [] && $waiting[0]['place'] < $anchor) {
                $result[] = array_shift($waiting)['id'];
            }
        }
        $result[] = $stop['id'];
    }
    foreach (array_merge($waiting, $unknown, $inactive) as $stop) {
        $result[] = $stop['id'];
    }
    return $result;
}

/**
 * Give every stop on one driver's weekday route a position, from recent routes.
 * Writes through bakery_standing_route_save_order. Returns how many stops had none.
 */
function bakery_standing_route_fill_missing_order(PDO $db, int $driverId, int $dayOfWeek, ?string $today = null): int
{
    $dayOfWeek = bakery_normalize_standing_day($dayOfWeek);
    if ($driverId <= 0 || $dayOfWeek < 1 || $dayOfWeek > 7) {
        throw new InvalidArgumentException('Invalid route');
    }
    $daySql = $dayOfWeek === 7 ? 'day_of_week IN (0, 7)' : 'day_of_week = ?';
    $count = $db->prepare("SELECT COUNT(*) FROM standing_routes WHERE driver_id = ? AND $daySql AND route_order IS NULL");
    $count->execute($dayOfWeek === 7 ? [$driverId] : [$driverId, $dayOfWeek]);
    $missing = (int)$count->fetchColumn();
    if ($missing === 0) {
        return 0;
    }
    bakery_standing_route_save_order($db, $driverId, $dayOfWeek, bakery_standing_route_order_from_history($db, $driverId, $dayOfWeek, 8, $today));
    return $missing;
}

/**
 * Fill the missing positions on every standing route day that has any.
 *
 * @return array{routes:int, stops:int}
 */
function bakery_standing_route_fill_all_missing_order(PDO $db, ?string $today = null): array
{
    bakery_require_role(['administrator', 'manager']);
    if (!table_exists($db, 'standing_routes') || !column_exists($db, 'standing_routes', 'route_order')) {
        return ['routes' => 0, 'stops' => 0];
    }
    $days = $db->query(
        "SELECT DISTINCT driver_id, CASE WHEN day_of_week = 0 THEN 7 ELSE day_of_week END AS dow
         FROM standing_routes WHERE route_order IS NULL AND driver_id > 0"
    )->fetchAll(PDO::FETCH_ASSOC);
    $routes = 0;
    $stops = 0;
    foreach ($days as $day) {
        $filled = bakery_standing_route_fill_missing_order($db, (int)$day['driver_id'], (int)$day['dow'], $today);
        if ($filled > 0) {
            $routes++;
            $stops += $filled;
        }
    }
    return ['routes' => $routes, 'stops' => $stops];
}

/**
 * Store-by-store comparison of standing, usual driver and standing orders.
 * Pass $onlyCustomerId to analyse one store (the page re-renders one row after a save).
 *
 * @return array{
 *   bounds: array{0:string,1:string},
 *   stores: list<array<string,mixed>>,
 *   summary: array<string,int>,
 *   drivers: list<array<string,mixed>>,
 *   driver_names: array<int,string>,
 *   archived_ids: array<int,bool>
 * }
 */
function bakery_standing_route_store_analysis(PDO $db, ?int $onlyCustomerId = null): array
{
    [$from, $to] = bakery_standing_route_history_bounds();
    $origin = bakery_sfb_ops_origin_clause('c', $db);
    $only = $onlyCustomerId !== null ? ' AND c.id = ' . (int)$onlyCustomerId . ' ' : '';

    // Active drivers are the only ones offered or suggested. Archived drivers
    // still need a name: history and old standing rows can point at them.
    $drivers = bakery_get_drivers($db);
    $driverNames = [];
    $archivedIds = [];
    foreach (bakery_get_drivers($db, true) as $driver) {
        $driverNames[(int)$driver['id']] = (string)$driver['name'];
        if ((int)($driver['archived'] ?? 0) === 1) {
            $archivedIds[(int)$driver['id']] = true;
        }
    }
    $driversByName = [];
    foreach ($drivers as $driver) {
        $id = (int)$driver['id'];
        $name = (string)$driver['name'];
        $driverNames[$id] = $name;
        $driversByName[strtolower($name)] = $id;
    }
    $fillIds = bakery_standing_route_fill_driver_ids($db);

    $customers = $db->query("
        SELECT c.id, c.name, COALESCE(c.zone, '') AS zone
        FROM customers c
        WHERE c.is_active = 1 $origin $only
        ORDER BY
            CASE WHEN c.zone IS NULL OR c.zone = '' THEN 'ZZZ' ELSE c.zone END,
            c.name
    ")->fetchAll(PDO::FETCH_ASSOC);

    $standing = [];
    $standingRows = $db->query("
        SELECT sr.customer_id, sr.driver_id, sr.day_of_week
        FROM standing_routes sr
        JOIN customers c ON c.id = sr.customer_id
        WHERE 1=1 $origin $only
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($standingRows as $row) {
        $day = bakery_normalize_standing_day((int)$row['day_of_week']);
        $standing[(int)$row['customer_id']][$day] = (int)$row['driver_id'];
    }

    $orderDays = [];
    $orderUnits = [];
    if (table_exists($db, 'standing_orders')) {
        $orderRows = $db->query("
            SELECT so.customer_id, so.day_of_week, SUM(so.quantity) AS units
            FROM standing_orders so
            JOIN customers c ON c.id = so.customer_id
            WHERE so.quantity > 0 $origin $only
            GROUP BY so.customer_id, so.day_of_week
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($orderRows as $row) {
            $day = bakery_normalize_standing_day((int)$row['day_of_week']);
            $cid = (int)$row['customer_id'];
            $orderDays[$cid][$day] = true;
            $orderUnits[$cid][$day] = (int)$row['units'];
        }
    }

    bakery_standing_zone_fallback_map($db);

    $history = [];
    $histStmt = $db->prepare("
        SELECT WEEKDAY(doa.delivery_date) + 1 AS dow,
               ord.customer_id,
               doa.driver_id,
               COUNT(*) AS visits
        FROM daily_order_assignments doa
        JOIN daily_orders ord ON ord.id = doa.daily_order_id
        JOIN customers c ON c.id = ord.customer_id
        WHERE doa.delivery_date BETWEEN ? AND ?
          AND COALESCE(doa.delivery_status, 'pending') <> 'cancelled'
          $origin $only
        GROUP BY WEEKDAY(doa.delivery_date) + 1, ord.customer_id, doa.driver_id
    ");
    $histStmt->execute([$from, $to]);
    foreach ($histStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cid = (int)$row['customer_id'];
        $dow = (int)$row['dow'];
        $did = (int)$row['driver_id'];
        $history[$cid][$dow][] = [
            'driver_id' => $did,
            'name' => $driverNames[$did] ?? ('#' . $did),
            'visits' => (int)$row['visits'],
        ];
    }

    $summary = [
        'stores' => 0,
        'match' => 0,
        'add' => 0,
        'change' => 0,
        'ask' => 0,
        'orders' => 0,
        'fill' => 0,
    ];
    $stores = [];
    foreach ($customers as $customer) {
        $cid = (int)$customer['id'];
        $hasAny = isset($standing[$cid]) || isset($orderDays[$cid]) || isset($history[$cid]);
        if (!$hasAny) {
            continue;
        }
        $days = [];
        $storeAdd = 0;
        for ($dow = 1; $dow <= 7; $dow++) {
            $standingId = $standing[$cid][$dow] ?? null;
            $mix = $history[$cid][$dow] ?? [];
            $hasOrders = !empty($orderDays[$cid][$dow]);
            $cell = bakery_standing_route_decide(
                $standingId,
                $mix,
                $dow,
                (string)$customer['zone'],
                $hasOrders,
                $fillIds,
                $driversByName
            );
            $standingArchived = $standingId !== null && isset($archivedIds[$standingId]);
            if ($standingArchived) {
                // Standing still names an archived driver. The route builder
                // cannot use it, so this day always needs a new driver.
                $cell['status'] = 'change';
                $cell['reason_key'] = 'standing_routes.reason_standing_archived';
                $cell['reason_params'] = ['driver' => $driverNames[$standingId] ?? ('#' . $standingId)];
                $cell['applyable'] = !empty($cell['suggest_driver_id'])
                    && (int)$cell['suggest_driver_id'] !== $standingId;
            }
            $cell['standing_driver_id'] = $standingId;
            $cell['standing_name'] = $standingId ? ($driverNames[$standingId] ?? null) : null;
            $cell['standing_archived'] = $standingArchived;
            $cell['has_orders'] = $hasOrders;
            $cell['order_units'] = $orderUnits[$cid][$dow] ?? 0;
            $cell['mix'] = $mix;
            $days[$dow] = $cell;
            $st = $cell['status'];
            if (isset($summary[$st])) {
                $summary[$st]++;
            }
            if ($cell['applyable']) {
                $storeAdd++;
            }
        }
        $summary['stores']++;
        $stores[] = [
            'id' => $cid,
            'name' => (string)$customer['name'],
            'zone' => (string)$customer['zone'],
            'days' => $days,
            'applyable_count' => $storeAdd,
        ];
    }

    return [
        'bounds' => [$from, $to],
        'stores' => $stores,
        'summary' => $summary,
        'drivers' => $drivers,
        'driver_names' => $driverNames,
        'archived_ids' => $archivedIds,
    ];
}

function bakery_standing_route_apply_suggestions(PDO $db, int $customerId, ?int $onlyDay = null): int
{
    bakery_require_role(['administrator', 'manager']);
    $analysis = bakery_standing_route_store_analysis($db, $customerId);
    $applied = 0;
    foreach ($analysis['stores'] as $store) {
        if ((int)$store['id'] !== $customerId) {
            continue;
        }
        foreach ($store['days'] as $dow => $cell) {
            if ($onlyDay !== null && (int)$dow !== bakery_normalize_standing_day($onlyDay)) {
                continue;
            }
            if (!$cell['applyable'] || empty($cell['suggest_driver_id'])) {
                continue;
            }
            bakery_standing_route_save($db, $customerId, (int)$cell['suggest_driver_id'], (int)$dow);
            $applied++;
        }
    }
    return $applied;
}
