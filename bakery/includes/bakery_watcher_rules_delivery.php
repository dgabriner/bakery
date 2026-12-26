<?php
/**
 * Bakery Watcher rules: delivery (claim #304).
 *
 * Routes, stops, proof photos and drivers. Every rule reads what the app
 * already records; none writes. Shared definitions come from
 * bakery_watcher_facts.php:
 * - Delivered/closed is any one of three signals: the order is delivered or
 *   invoiced, it has a closeout time, or its assignment says delivered.
 * - An open stop follows the Stop closeout list (bakery_watcher_sql_open_stop):
 *   removed, skipped and carried stops are not open.
 * - Upcoming days ask the OPERATIONAL question (a working, non-archived
 *   driver; GW-2/GW-3). Look-backs that judge a driver's days ask the
 *   HISTORICAL one: a driver archived later still drove the days before the
 *   archive day, so those stops stay on that driver.
 * - A stop counts only when the store wanted bread that day: not an empty or
 *   zeroed dated order, not a skipped or paused store (wants_delivery).
 * - Synthetic stores are left out everywhere; inactive stores where it matters.
 * - Barras and bolillos are counted separately from pieces, as Stop closeout
 *   does. The order header's delivered_pieces included them before 2026-12-21.
 * - A photo or close at a store counts whoever's phone sent it, so a shared
 *   phone does not make a driver look silent.
 * - Missing app records never prove a missed store or a fault: the sentences
 *   say what was not recorded, not what happened.
 * - Rules whose source (stops, orders, visits) is empty for their period end
 *   in `src LEFT JOIN (findings) ON 1 = 1` and throw 'no source data', so the
 *   engine keeps the old notes instead of clearing them.
 * Text lives in lang/en.php and lang/es.php under watcher.r.<id>.*.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/bakery_watcher_facts.php';

/** A clock time for a sentence: 4:02 PM. Accepts H:i[:s] or a full datetime. */
function bakery_watcher_delivery_time(?string $value): string
{
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }
    if (preg_match('/(\d{1,2}):(\d{2})(?::\d{2})?$/', $value, $m) !== 1) {
        return $value;
    }
    $h = (int)$m[1] % 24;
    return ($h % 12 === 0 ? 12 : $h % 12) . ':' . $m[2] . ' ' . ($h < 12 ? 'AM' : 'PM');
}

/** Minutes after midnight as a clock time: 810 -> 1:30 PM. */
function bakery_watcher_delivery_minute_time($minutes): string
{
    $m = max(0, min(1439, (int)round((float)$minutes)));
    return bakery_watcher_delivery_time(sprintf('%02d:%02d', intdiv($m, 60), $m % 60));
}

/**
 * The row of a `src LEFT JOIN (findings) ON 1 = 1` query: throws 'no source
 * data' when the source was empty, and says whether this is the empty filler
 * row (no finding) so the hit mapper returns null.
 */
function bakery_watcher_delivery_no_finding(array $r, string $keyColumn, string $what): bool
{
    if ((int)($r['source_rows'] ?? 1) === 0) {
        throw new RuntimeException('no source data: ' . $what);
    }
    return !isset($r[$keyColumn]) || $r[$keyColumn] === null;
}

/** A rule's own tables plus the tables of the facts it uses. */
function bakery_watcher_delivery_requires(array $tables, string ...$facts): array
{
    return array_values(array_unique(array_merge($tables, $facts === [] ? [] : bakery_watcher_facts_requires(...$facts))));
}

function bakery_watcher_rules_delivery(): array
{
    // Pieces and dollars still on an order: goods lines only (no store
    // credit), pieces without barras and bolillos, money from the stored
    // line totals, never from today's catalog.
    $orderGoods = static function (string $from, string $to, string $andWhere = ''): string {
        return "SELECT doi.daily_order_id,
                    SUM(CASE WHEN doi.quantity > 0 AND COALESCE(doi.is_store_credit, 0) = 0 THEN doi.quantity ELSE 0 END) AS goods,
                    SUM(CASE WHEN doi.quantity > 0 AND COALESCE(doi.is_store_credit, 0) = 0
                             AND COALESCE(p.counted_separately, 0) = 0 THEN doi.quantity ELSE 0 END) AS pieces,
                    SUM(CASE WHEN doi.quantity > 0 AND COALESCE(doi.is_store_credit, 0) = 0 THEN doi.line_total ELSE 0 END) AS dollars
                FROM daily_order_items doi
                JOIN daily_orders og ON og.id = doi.daily_order_id
                LEFT JOIN products p ON p.id = doi.product_id
                WHERE og.order_date BETWEEN {$from} AND {$to}{$andWhere}
                GROUP BY doi.daily_order_id";
    };

    $realC = bakery_watcher_sql_real_customer('c');
    $removedO = bakery_watcher_sql_removed_for_day('o');
    $wantsO = bakery_watcher_sql_wants_delivery('o');
    $deliveredO = bakery_watcher_sql_delivered('o');
    $deliveredODoa = bakery_watcher_sql_delivered('o', 'doa');
    $assignedO = bakery_watcher_sql_assigned_ever('o');
    $carriedFromO = bakery_watcher_sql_carried_from('o');
    $absentO = bakery_watcher_sql_customer_absent('o.customer_id', 'o.order_date');
    $notCarryO = bakery_watcher_sql_not_carry('o');
    $needsO = bakery_watcher_sql_needs_driver('o');
    $workD = bakery_watcher_sql_driver_working('d');
    $workDr = bakery_watcher_sql_driver_working('dr');
    $workOnDr = bakery_watcher_sql_driver_working_on('dr', 'doa.delivery_date');
    $humanU = bakery_watcher_sql_human_user('u');
    // $wantsO (bakery_watcher_sql_wants_delivery) with its goods test written
    // as a one-row lookup per order. Same rows. As an EXISTS inside the OR,
    // MariaDB turns it into one IN list built from every order line in the
    // table (about 100k rows, twice per pass); the lookup reads a few lines
    // per order through the daily_order_id index. MySQL 8 runs both forms as
    // per-order lookups.
    $wantsLookupO = "(((SELECT 1 FROM daily_order_items wf_i
                         WHERE wf_i.daily_order_id = o.id AND wf_i.quantity > 0
                           AND COALESCE(wf_i.is_store_credit, 0) = 0 LIMIT 1) IS NOT NULL
                       OR " . bakery_watcher_sql_has_special('o') . ")
                      AND NOT {$absentO})";

    // The stops a driver held on each day of a look-back: a non-cancelled
    // assignment on the order date, a real active store that wanted bread
    // that day, not removed for the day. $driverCond decides which drivers
    // count (working that day for look-backs, working now for live views).
    $routeStops = static function (string $from, string $to, string $driverCond) use ($realC, $removedO, $wantsO, $deliveredODoa): string {
        $openStop = bakery_watcher_sql_open_stop('doa', 'o');
        return "SELECT doa.delivery_date, doa.driver_id, o.id AS order_id, o.customer_id,
                       {$deliveredODoa} AS closed,
                       {$openStop} AS still_open
                FROM daily_order_assignments doa
                JOIN daily_orders o ON o.id = doa.daily_order_id AND o.order_date = doa.delivery_date
                JOIN customers c ON c.id = o.customer_id AND c.is_active = 1 AND {$realC}
                JOIN drivers dr ON dr.id = doa.driver_id AND {$driverCond}
                WHERE doa.delivery_date BETWEEN {$from} AND {$to} AND doa.delivery_status <> 'cancelled'
                  AND NOT {$removedO} AND {$wantsO}";
    };

    // Photos at each store and day, from any phone.
    $storePhotos = static function (string $from, string $to): string {
        return "SELECT customer_id, delivery_date, COUNT(*) AS photos, MAX(photo_type = 'After') AS has_after
                FROM driver_photos WHERE delivery_date BETWEEN {$from} AND {$to}
                GROUP BY customer_id, delivery_date";
    };

    // The last time each driver's own login used the app: a sign-in or the
    // last heartbeat of a session (a long-lived session never signs in again).
    $lastAppUse = "la AS (
                    SELECT user_id, MAX(COALESCE(last_seen_at, login_at)) AS last_seen FROM login_audit
                    WHERE auth_type = 'staff' AND outcome = 'success' AND user_id IS NOT NULL
                    GROUP BY user_id
                ), login AS (
                    SELECT u.driver_id,
                           CAST(NULLIF(MAX(GREATEST(COALESCE(u.last_login_at, '1970-01-01 00:00:00'),
                                                    COALESCE(la.last_seen, '1970-01-01 00:00:00'))),
                                       '1970-01-01 00:00:00') AS DATETIME) AS last_use
                    FROM users u
                    LEFT JOIN la ON la.user_id = u.id
                    WHERE u.driver_id IS NOT NULL AND u.is_active = 1 AND {$humanU}
                    GROUP BY u.driver_id
                )";

    $stopTables = ['daily_order_assignments', 'daily_orders', 'daily_order_items', 'products', 'customers', 'drivers'];

    return [
        'delivery_open_stops_after_day' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Stop closeout definition of open; days before a driver was archived still count; empty and paused-store stops left out; says records are missing, not that bread was unpaid.',
            'evidence' => 'missing',
            'window' => 'before_billing',
            'group' => 'unclosed_stops',
            'requires' => bakery_watcher_delivery_requires(array_merge($stopTables, ['driver_photos']),
                'real_customer', 'wants_delivery', 'removed_for_day', 'open_stop', 'delivered', 'driver_working_on'),
            'limit' => 8,
            // Days where nothing at all was recorded belong to
            // delivery_silent_route; this rule counts the partly closed days.
            // Stops with an After photo are counted here too (the photo is the
            // best sign the bread arrived), so there is no separate photo note.
            // A driver archived since keeps the days before the archive day;
            // stops left on the driver from the archive day on are the
            // archived-driver question, not this one.
            'sql' => "WITH st AS (" . $routeStops(':d7ago', ':yesterday', $workOnDr) . "
                ), pa AS (" . $storePhotos(':d7ago', ':yesterday') . "
                ), x AS (" . $orderGoods(':d7ago', ':yesterday', ' AND og.delivery_confirmed_at IS NULL') . "
                ), dayv AS (
                    SELECT st.driver_id, st.delivery_date, COUNT(*) AS stops, SUM(st.closed) AS closed,
                           SUM(COALESCE(pa.photos, 0)) AS photos
                    FROM st
                    LEFT JOIN pa ON pa.customer_id = st.customer_id AND pa.delivery_date = st.delivery_date
                    GROUP BY st.driver_id, st.delivery_date
                ), op AS (
                    SELECT st.driver_id, st.delivery_date, COUNT(*) AS open_stops,
                           SUM(COALESCE(x.pieces, 0)) AS pieces, SUM(COALESCE(x.dollars, 0)) AS dollars,
                           SUM(COALESCE(pa.has_after, 0)) AS with_photo
                    FROM st
                    LEFT JOIN x ON x.daily_order_id = st.order_id
                    LEFT JOIN pa ON pa.customer_id = st.customer_id AND pa.delivery_date = st.delivery_date
                    WHERE st.still_open = 1
                    GROUP BY st.driver_id, st.delivery_date
                ), kept AS (
                    SELECT op.*, dayv.stops,
                           ROW_NUMBER() OVER (PARTITION BY op.driver_id ORDER BY op.dollars DESC, op.delivery_date DESC) AS rn
                    FROM op
                    JOIN dayv ON dayv.driver_id = op.driver_id AND dayv.delivery_date = op.delivery_date
                    WHERE NOT (dayv.stops >= 5 AND dayv.closed = 0 AND dayv.photos = 0)
                ), f AS (
                    SELECT k.driver_id, SUBSTRING_INDEX(TRIM(d.name), ' ', 1) AS driver_name,
                           COUNT(*) AS open_days, SUM(k.open_stops) AS open_stops, SUM(k.stops) AS stops,
                           SUM(k.with_photo) AS with_photo,
                           SUM(k.pieces) AS pieces, ROUND(SUM(k.dollars), 2) AS dollars,
                           MAX(CASE WHEN k.rn = 1 THEN k.delivery_date END) AS worst_day,
                           MAX(CASE WHEN k.rn = 1 THEN k.open_stops END) AS worst_open,
                           MAX(CASE WHEN k.rn = 1 THEN k.dollars END) AS worst_dollars
                    FROM kept k
                    JOIN drivers d ON d.id = k.driver_id
                    GROUP BY k.driver_id, d.name
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM st
                )
                SELECT f.*, src.source_rows
                FROM src
                LEFT JOIN f ON 1 = 1
                ORDER BY f.dollars DESC, f.driver_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'driver_id', 'no route stops in the last 7 days')
                    || (int)$r['open_stops'] <= 0) {
                    return null;
                }
                return [
                    'subject' => 'driver:' . (int)$r['driver_id'],
                    'params' => [
                        'driver' => (string)$r['driver_name'],
                        'open_stops' => bakery_watcher_num($r['open_stops']),
                        'stops' => bakery_watcher_num($r['stops']),
                        'open_days' => bakery_watcher_num($r['open_days']),
                        'with_photo' => bakery_watcher_num($r['with_photo']),
                        'dollars' => bakery_watcher_money(round((float)$r['dollars'])),
                        'worst_day' => (string)$r['worst_day'],
                        'worst_open' => bakery_watcher_num($r['worst_open']),
                        'worst_dollars' => bakery_watcher_money(round((float)$r['worst_dollars'])),
                    ],
                    // Urgent when a single day holds $500 or more of booked orders with no bill.
                    'severity' => (float)$r['worst_dollars'] >= 500 ? 3 : ((float)$r['dollars'] >= 100 ? 2 : 1),
                    'link' => 'manager.php?view=missed',
                    'score' => (float)$r['dollars'],
                    // Booked value of the open stops: what has no bill or cash
                    // record yet, not money known to be lost.
                    'amount' => round((float)$r['dollars'], 2),
                    'pieces' => (int)$r['pieces'],
                ];
            },
        ],

        'delivery_silent_route' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Days before a driver was archived still count; photos from any phone count; empty and paused-store stops left out; no grouped subquery; wording says nothing was recorded, not that nothing was delivered.',
            'evidence' => 'missing',
            'window' => 'before_billing',
            'group' => 'unclosed_stops',
            'requires' => bakery_watcher_delivery_requires(array_merge($stopTables, ['driver_photos', 'users', 'login_audit']),
                'real_customer', 'wants_delivery', 'removed_for_day', 'open_stop', 'delivered', 'driver_working_on', 'human_user'),
            'limit' => 6,
            // A driver whose own login has not been used in two weeks is
            // delivery_driver_not_signed_in instead, so one problem is one note.
            'sql' => "WITH st AS (" . $routeStops(':d7ago', ':yesterday', $workOnDr) . "
                ), pa AS (" . $storePhotos(':d7ago', ':yesterday') . "
                ), x AS (" . $orderGoods(':d7ago', ':yesterday', ' AND og.delivery_confirmed_at IS NULL') . "
                ), dayv AS (
                    SELECT st.driver_id, st.delivery_date, COUNT(*) AS stops, SUM(st.closed) AS closed,
                           SUM(COALESCE(pa.photos, 0)) AS photos, SUM(COALESCE(x.dollars, 0)) AS dollars,
                           SUM(COALESCE(x.pieces, 0)) AS pieces
                    FROM st
                    LEFT JOIN pa ON pa.customer_id = st.customer_id AND pa.delivery_date = st.delivery_date
                    LEFT JOIN x ON x.daily_order_id = st.order_id
                    GROUP BY st.driver_id, st.delivery_date
                ), rd AS (
                    SELECT driver_id, COUNT(DISTINCT delivery_date) AS route_days FROM st GROUP BY driver_id
                ), {$lastAppUse}, f AS (
                    SELECT dv.driver_id, SUBSTRING_INDEX(TRIM(d.name), ' ', 1) AS driver_name, rd.route_days,
                           COUNT(*) AS silent_days, SUM(dv.stops) AS stops, ROUND(SUM(dv.dollars), 2) AS dollars,
                           SUM(dv.pieces) AS pieces, MAX(dv.delivery_date) AS last_day
                    FROM dayv dv
                    JOIN rd ON rd.driver_id = dv.driver_id
                    JOIN drivers d ON d.id = dv.driver_id
                    LEFT JOIN login l ON l.driver_id = dv.driver_id
                    WHERE dv.stops >= 5 AND dv.closed = 0 AND dv.photos = 0
                      AND NOT (l.last_use IS NOT NULL AND l.last_use < TIMESTAMP(:d14ago))
                    GROUP BY dv.driver_id, d.name, rd.route_days
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM st
                )
                SELECT f.*, src.source_rows
                FROM src
                LEFT JOIN f ON 1 = 1
                ORDER BY f.stops DESC, f.driver_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'driver_id', 'no route stops in the last 7 days')) {
                    return null;
                }
                return [
                    'subject' => 'driver:' . (int)$r['driver_id'],
                    'params' => [
                        'driver' => (string)$r['driver_name'],
                        'silent_days' => bakery_watcher_num($r['silent_days']),
                        'route_days' => bakery_watcher_num($r['route_days']),
                        'stops' => bakery_watcher_num($r['stops']),
                        'dollars' => bakery_watcher_money(round((float)$r['dollars'])),
                        'last_day' => (string)$r['last_day'],
                    ],
                    'severity' => (float)$r['dollars'] >= 500 ? 3 : 2,
                    'link' => 'manager.php?view=missed',
                    'score' => (float)$r['dollars'],
                    'amount' => round((float)$r['dollars'], 2),
                    'pieces' => (int)$r['pieces'],
                ];
            },
        ],

        'delivery_driver_not_signed_in' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Last use counts session heartbeats, not only sign-ins; stops recorded from any phone count; empty and paused-store stops left out; wording says records are missing and few or none get billed.',
            'evidence' => 'missing',
            'window' => 'this_week',
            'group' => 'unclosed_stops',
            'requires' => bakery_watcher_delivery_requires(array_merge($stopTables, ['driver_photos', 'users', 'login_audit']),
                'real_customer', 'wants_delivery', 'removed_for_day', 'open_stop', 'delivered', 'driver_working', 'human_user'),
            'limit' => 4,
            // About a driver who works now: an archived driver needs no phone.
            'sql' => "WITH st AS (" . $routeStops(':d14ago', ':yesterday', $workDr) . "
                ), pa AS (
                    SELECT DISTINCT customer_id, delivery_date FROM driver_photos WHERE delivery_date BETWEEN :d14ago AND :yesterday
                ), s AS (
                    SELECT st.driver_id, COUNT(DISTINCT st.delivery_date) AS route_days, COUNT(*) AS stops,
                           SUM(st.closed) AS closed, SUM(st.closed = 1 OR pa.customer_id IS NOT NULL) AS recorded
                    FROM st
                    LEFT JOIN pa ON pa.customer_id = st.customer_id AND pa.delivery_date = st.delivery_date
                    GROUP BY st.driver_id
                ), {$lastAppUse}, f AS (
                    SELECT s.driver_id, SUBSTRING_INDEX(TRIM(d.name), ' ', 1) AS driver_name, s.route_days, s.stops, s.closed,
                           DATE(l.last_use) AS last_sign_in_day
                    FROM s
                    JOIN login l ON l.driver_id = s.driver_id
                    JOIN drivers d ON d.id = s.driver_id
                    WHERE l.last_use IS NOT NULL AND l.last_use < TIMESTAMP(:d14ago)
                      AND s.stops >= 5 AND s.recorded < 0.2 * s.stops
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM st
                )
                SELECT f.*, src.source_rows
                FROM src
                LEFT JOIN f ON 1 = 1
                ORDER BY f.stops DESC, f.driver_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'driver_id', 'no route stops in the last 14 days')) {
                    return null;
                }
                return [
                    'subject' => 'driver:' . (int)$r['driver_id'],
                    'params' => [
                        'driver' => (string)$r['driver_name'],
                        'stops' => bakery_watcher_num($r['stops']),
                        'route_days' => bakery_watcher_num($r['route_days']),
                        'closed' => bakery_watcher_num($r['closed']),
                        'last_sign_in_day' => (string)$r['last_sign_in_day'],
                    ],
                    'severity' => 2,
                    'link' => 'manager.php?view=missed',
                    'score' => (float)$r['stops'],
                ];
            },
        ],

        'delivery_same_day_route_drop' => [
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Carried stops use the Stop closeout outcomes; paused or skipped stores left out; delivered by any signal; wording no longer says the driver removed them.',
            'evidence' => 'question',
            'window' => 'before_billing',
            'group' => 'unclosed_stops',
            'requires' => bakery_watcher_delivery_requires(['dated_route_removal_log', 'daily_orders', 'daily_order_items', 'products', 'customers',
                'drivers', 'daily_order_assignments', 'driver_photos', 'route_carry_forwards'],
                'real_customer', 'delivered', 'assigned_ever', 'carried_from', 'customer_absent'),
            'limit' => 4,
            // Morning drops of a few stores are the per-store pattern
            // (delivery_store_repeatedly_removed); this asks about afternoon
            // clean-ups and big drops, where the bread drops off every list.
            // One running note per driver for the last week, so a daily habit
            // is one note that updates, not a new note every morning. The log's
            // driver is the route the stop came off, not who removed it.
            'sql' => "WITH x AS (" . $orderGoods(':d7ago', ':yesterday', " AND og.delivery_confirmed_at IS NULL
                    AND EXISTS (SELECT 1 FROM dated_route_removal_log lx WHERE lx.customer_id = og.customer_id
                                AND lx.delivery_date = og.order_date AND lx.reason = 'driver_removed')") . "
                ), r AS (
                    SELECT l.delivery_date, l.driver_id, l.customer_id, o.id AS order_id, MAX(l.removed_at) AS removed_at
                    FROM dated_route_removal_log l
                    JOIN customers c ON c.id = l.customer_id AND c.is_active = 1 AND {$realC}
                    JOIN daily_orders o ON o.customer_id = l.customer_id AND o.order_date = l.delivery_date
                    WHERE l.delivery_date BETWEEN :d7ago AND :yesterday
                      AND l.reason = 'driver_removed' AND DATE(l.removed_at) = l.delivery_date
                      AND NOT {$deliveredO}
                      AND NOT {$assignedO}
                      AND NOT EXISTS (SELECT 1 FROM driver_photos dp WHERE dp.customer_id = l.customer_id AND dp.delivery_date = l.delivery_date)
                      AND NOT {$carriedFromO}
                      AND NOT {$absentO}
                    GROUP BY l.delivery_date, l.driver_id, l.customer_id, o.id
                ), dd AS (
                    SELECT r.delivery_date, r.driver_id, COUNT(DISTINCT r.customer_id) AS stores,
                           SUM(x.pieces) AS pieces, SUM(x.dollars) AS dollars, MAX(TIME(r.removed_at)) AS last_drop
                    FROM r
                    JOIN x ON x.daily_order_id = r.order_id AND x.goods > 0
                    GROUP BY r.delivery_date, r.driver_id
                    HAVING MAX(TIME(r.removed_at)) >= '12:00:00' OR COUNT(DISTINCT r.customer_id) >= 5
                ), ranked AS (
                    SELECT dd.*, ROW_NUMBER() OVER (PARTITION BY dd.driver_id ORDER BY dd.delivery_date DESC) AS rn FROM dd
                ), f AS (
                    SELECT k.driver_id, SUBSTRING_INDEX(TRIM(d.name), ' ', 1) AS driver_name,
                           COUNT(*) AS drop_days, SUM(k.stores) AS stores, SUM(k.pieces) AS pieces, ROUND(SUM(k.dollars), 2) AS dollars,
                           MAX(CASE WHEN k.rn = 1 THEN k.delivery_date END) AS last_day,
                           MAX(CASE WHEN k.rn = 1 THEN k.stores END) AS last_stores,
                           MAX(CASE WHEN k.rn = 1 THEN k.last_drop END) AS last_drop
                    FROM ranked k
                    JOIN drivers d ON d.id = k.driver_id
                    GROUP BY k.driver_id, d.name
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM daily_order_assignments WHERE delivery_date BETWEEN :d7ago AND :yesterday
                )
                SELECT f.*, src.source_rows
                FROM src
                LEFT JOIN f ON 1 = 1
                ORDER BY f.dollars DESC, f.driver_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'driver_id', 'no route stops in the last 7 days')) {
                    return null;
                }
                return [
                    'subject' => 'driver:' . (int)$r['driver_id'],
                    'params' => [
                        'driver' => (string)$r['driver_name'],
                        'drop_days' => bakery_watcher_num($r['drop_days']),
                        'stores' => bakery_watcher_num($r['stores']),
                        'pieces' => bakery_watcher_num($r['pieces']),
                        'dollars' => bakery_watcher_money(round((float)$r['dollars'])),
                        'drop_day' => (string)$r['last_day'],
                        'day_stores' => bakery_watcher_num($r['last_stores']),
                        'drop_time' => bakery_watcher_delivery_time((string)$r['last_drop']),
                    ],
                    'severity' => ((int)$r['stores'] >= 10 || (int)$r['last_stores'] >= 5) ? 2 : 1,
                    'link' => 'route_summary.php?date=' . $r['last_day'] . '&driver_id=' . (int)$r['driver_id'],
                    'score' => (float)$r['dollars'],
                    // Booked value still on the removed orders: what may be
                    // unbilled bread or bread baked for nothing.
                    'amount' => round((float)$r['dollars'], 2),
                    'pieces' => (int)$r['pieces'],
                ];
            },
        ],

        'delivery_over_stop_limit_upcoming' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Counts live stops only (no empty, paused-store or carry stops); the coming week starts tomorrow, since today\'s van is already packed.',
            'evidence' => 'verified',
            'window' => 'before_routes',
            'requires' => bakery_watcher_delivery_requires(['daily_order_assignments', 'daily_orders', 'customers', 'drivers', 'route_load_settings'],
                'real_customer', 'wants_delivery', 'removed_for_day', 'not_carry', 'driver_working'),
            'limit' => 4,
            // One note per driver for the coming week (tomorrow to 7 days out),
            // with the last four weeks for the trend, so a habit shows once and
            // not every day. Stops counted as Planning Console's cap counts them:
            // live stops only. Today is neither: its van left or is packed.
            // "Wants bread" uses the one-row goods lookup ($wantsLookupO) for speed.
            'sql' => "WITH lim AS (
                    SELECT COALESCE(MAX(max_stops), 15) AS max_stops FROM route_load_settings WHERE id = 1
                ), dd AS (
                    SELECT doa.delivery_date, doa.driver_id, COUNT(*) AS stops,
                           CASE WHEN doa.delivery_date >= :tomorrow THEN 1 WHEN doa.delivery_date < :today THEN 0 ELSE 2 END AS phase
                    FROM daily_order_assignments doa
                    JOIN daily_orders o ON o.id = doa.daily_order_id AND o.order_date = doa.delivery_date
                    JOIN customers c ON c.id = o.customer_id AND c.is_active = 1 AND {$realC}
                    JOIN drivers d ON d.id = doa.driver_id AND {$workD}
                    WHERE doa.delivery_date BETWEEN :d28ago AND :d7ahead AND doa.delivery_status <> 'cancelled'
                      AND NOT {$removedO} AND {$wantsLookupO} AND {$notCarryO}
                    GROUP BY doa.delivery_date, doa.driver_id
                ), ranked AS (
                    SELECT dd.*,
                           ROW_NUMBER() OVER (PARTITION BY dd.driver_id, dd.phase ORDER BY dd.stops DESC, dd.delivery_date) AS rn
                    FROM dd
                ), f AS (
                    SELECT r.driver_id, SUBSTRING_INDEX(TRIM(d.name), ' ', 1) AS driver_name, lim.max_stops,
                           SUM(r.phase = 1 AND r.stops > lim.max_stops) AS days_over_ahead,
                           MAX(CASE WHEN r.phase = 1 AND r.rn = 1 THEN r.stops END) AS peak_stops,
                           MAX(CASE WHEN r.phase = 1 AND r.rn = 1 THEN r.delivery_date END) AS peak_day,
                           MIN(CASE WHEN r.phase = 1 AND r.stops > lim.max_stops THEN r.delivery_date END) AS first_over_day,
                           SUM(r.phase = 1 AND r.stops > lim.max_stops AND r.delivery_date = :tomorrow) AS over_soon,
                           SUM(r.phase = 0 AND r.stops > lim.max_stops) AS days_over_past,
                           SUM(r.phase = 0) AS route_days_past,
                           ROUND(AVG(CASE WHEN r.phase = 0 THEN r.stops END), 1) AS avg_past
                    FROM ranked r
                    CROSS JOIN lim
                    JOIN drivers d ON d.id = r.driver_id
                    GROUP BY r.driver_id, d.name, lim.max_stops
                    HAVING days_over_ahead > 0
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM dd WHERE phase = 1
                )
                SELECT f.*, src.source_rows
                FROM src
                LEFT JOIN f ON 1 = 1
                ORDER BY f.peak_stops DESC, f.driver_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'driver_id', 'no stops on any route in the coming week')) {
                    return null;
                }
                return [
                    'subject' => 'driver:' . (int)$r['driver_id'],
                    'params' => [
                        'driver' => (string)$r['driver_name'],
                        'limit' => bakery_watcher_num($r['max_stops']),
                        'days_over' => bakery_watcher_num($r['days_over_ahead']),
                        'peak_stops' => bakery_watcher_num($r['peak_stops']),
                        'peak_day' => (string)$r['peak_day'],
                        'past_over' => bakery_watcher_num($r['days_over_past']),
                        'past_days' => bakery_watcher_num($r['route_days_past']),
                        'avg_stops' => $r['avg_past'] === null ? '0' : number_format((float)$r['avg_past'], 1),
                    ],
                    // The limit is soft: worth a look only when tomorrow is over.
                    'severity' => (int)$r['over_soon'] > 0 ? 2 : 1,
                    'link' => 'driver_assignment.php?date=' . $r['peak_day'],
                    'score' => (float)$r['peak_stops'] + ((int)$r['over_soon'] > 0 ? 100 : 0),
                    'act_by' => (string)$r['first_over_day'],
                ];
            },
        ],

        'delivery_unrouted_orders_upcoming' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Uses the shared needs-a-driver test: paused stores, special-order-only orders and skipped stops on a working driver handled as Driver Assignment does; urgent from noon the day before.',
            'evidence' => 'verified',
            'window' => 'before_routes',
            'protected' => true,
            'group' => 'standing_vs_routes',
            'requires' => bakery_watcher_delivery_requires(['daily_orders', 'daily_order_items', 'products', 'customers', 'special_orders', 'special_order_lines'],
                'real_customer', 'needs_driver', 'delivered'),
            'limit' => 10,
            // One running note per store for today and the next two days, about
            // its first order that needs a driver (operational coverage): the
            // store wants bread, no working driver holds a stop, nobody removed
            // it for the day. A stop on an archived driver counts as no driver,
            // as on Driver Assignment (GW-2/GW-3). Special-order lines are goods
            // only (that table has no is_store_credit column), so no credit
            // filter applies to them.
            'sql' => "WITH sp AS (
                    SELECT so.daily_order_id,
                           SUM(CASE WHEN sol.quantity > 0 THEN sol.quantity ELSE 0 END) AS sp_pieces,
                           SUM(CASE WHEN sol.quantity > 0 THEN sol.line_total ELSE 0 END) AS sp_dollars
                    FROM special_orders so
                    JOIN special_order_lines sol ON sol.special_order_id = so.id
                    WHERE so.status = 'open' AND so.delivery_date BETWEEN :today AND DATE_ADD(:tomorrow, INTERVAL 1 DAY)
                    GROUP BY so.daily_order_id
                ), x AS (" . $orderGoods(':today', 'DATE_ADD(:tomorrow, INTERVAL 1 DAY)') . "
                ), u AS (
                    SELECT o.id AS order_id, o.order_date, o.customer_id,
                           COALESCE(x.goods, 0) + COALESCE(sp.sp_pieces, 0) AS goods,
                           COALESCE(x.dollars, 0) + COALESCE(sp.sp_dollars, 0) AS dollars,
                           ROW_NUMBER() OVER (PARTITION BY o.customer_id ORDER BY o.order_date) AS rn
                    FROM daily_orders o
                    JOIN customers c ON c.id = o.customer_id AND c.is_active = 1 AND {$realC}
                    LEFT JOIN x ON x.daily_order_id = o.id
                    LEFT JOIN sp ON sp.daily_order_id = o.id
                    WHERE o.order_date BETWEEN :today AND DATE_ADD(:tomorrow, INTERVAL 1 DAY)
                      AND {$needsO}
                      AND NOT {$deliveredO}
                ), f AS (
                    SELECT u.customer_id, c.name AS store, COUNT(*) AS days,
                           MAX(CASE WHEN u.rn = 1 THEN u.order_id END) AS order_id,
                           MAX(CASE WHEN u.rn = 1 THEN u.order_date END) AS order_date,
                           MAX(CASE WHEN u.rn = 1 THEN u.goods END) AS pieces,
                           ROUND(MAX(CASE WHEN u.rn = 1 THEN u.dollars END), 2) AS dollars
                    FROM u
                    JOIN customers c ON c.id = u.customer_id
                    GROUP BY u.customer_id, c.name
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM daily_orders
                    WHERE order_date BETWEEN :today AND DATE_ADD(:tomorrow, INTERVAL 1 DAY)
                )
                SELECT f.*, src.source_rows
                FROM src
                LEFT JOIN f ON 1 = 1
                ORDER BY f.order_date, f.dollars DESC, f.customer_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'customer_id', 'no orders built for today or the next two days')) {
                    return null;
                }
                $p = $ctx['params'];
                $date = (string)$r['order_date'];
                // The bake for tomorrow starts around noon today, so from then
                // on (and on the day itself) the bread is already being made.
                $late = $date === $p['today'] || ($date === $p['tomorrow'] && (int)$p['hour'] >= 12);
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'order_day' => $date,
                        'pieces' => bakery_watcher_num($r['pieces']),
                        'dollars' => bakery_watcher_money($r['dollars']),
                        'days' => bakery_watcher_num($r['days']),
                    ],
                    // Urgent only once the bread is being made and the order is real money.
                    'severity' => $late && (float)$r['dollars'] >= 50 ? 3 : 2,
                    'link' => 'driver_assignment.php?date=' . $date,
                    'score' => ($late ? 10000 : 0) + (float)$r['dollars'] * (int)$r['days'],
                    // Upcoming order at the store's own booked line prices.
                    'amount' => round((float)$r['dollars'], 2),
                    'pieces' => (int)$r['pieces'],
                    'act_by' => $date,
                    'entities' => ['customer' => (int)$r['customer_id'], 'order' => (int)$r['order_id'], 'day' => $date],
                ];
            },
        ],

        'delivery_batch_closeout' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Drivers archived since are left out; the why now says queued closes from a phone without signal arrive together.',
            'evidence' => 'question',
            'window' => 'this_week',
            'requires' => ['daily_order_assignments', 'daily_orders', 'customers', 'drivers'],
            'limit' => 4,
            // A close is timed when the server receives it (NOW() on arrival),
            // so a phone that was offline sends its queued closes together.
            'sql' => "WITH c AS (
                    SELECT doa.driver_id, doa.delivery_date, o.delivery_confirmed_at AS t
                    FROM daily_order_assignments doa
                    JOIN daily_orders o ON o.id = doa.daily_order_id AND o.order_date = doa.delivery_date
                    JOIN customers cu ON cu.id = o.customer_id AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                    WHERE doa.delivery_date BETWEEN :d7ago AND :yesterday AND doa.delivery_status <> 'cancelled'
                      AND o.delivery_confirmed_at IS NOT NULL
                ), w AS (
                    SELECT driver_id, delivery_date, t,
                           COUNT(*) OVER (PARTITION BY driver_id, delivery_date ORDER BY UNIX_TIMESTAMP(t)
                                          RANGE BETWEEN CURRENT ROW AND 600 FOLLOWING) AS n10,
                           MAX(t) OVER (PARTITION BY driver_id, delivery_date ORDER BY UNIX_TIMESTAMP(t)
                                        RANGE BETWEEN CURRENT ROW AND 600 FOLLOWING) AS t_end,
                           COUNT(*) OVER (PARTITION BY driver_id, delivery_date) AS day_closed
                    FROM c
                ), dayv AS (
                    SELECT driver_id, delivery_date, MAX(n10) AS best, MAX(day_closed) AS day_closed FROM w GROUP BY driver_id, delivery_date
                ), top1 AS (
                    SELECT w.*, ROW_NUMBER() OVER (PARTITION BY w.driver_id ORDER BY w.n10 DESC, w.delivery_date DESC, w.t) AS rn
                    FROM w
                ), f AS (
                    SELECT dv.driver_id, SUBSTRING_INDEX(TRIM(d.name), ' ', 1) AS driver_name,
                           COUNT(*) AS closed_days, SUM(dv.best >= 4) AS batch_days,
                           MAX(CASE WHEN t1.rn = 1 THEN t1.n10 END) AS top_n,
                           MAX(CASE WHEN t1.rn = 1 THEN t1.delivery_date END) AS top_day,
                           MAX(CASE WHEN t1.rn = 1 THEN TIME(t1.t) END) AS top_from,
                           MAX(CASE WHEN t1.rn = 1 THEN TIME(t1.t_end) END) AS top_to,
                           MAX(CASE WHEN t1.rn = 1 THEN dv.day_closed END) AS top_day_closed
                    FROM dayv dv
                    JOIN drivers d ON d.id = dv.driver_id AND {$workD}
                    LEFT JOIN top1 t1 ON t1.driver_id = dv.driver_id AND t1.delivery_date = dv.delivery_date AND t1.rn = 1
                    GROUP BY dv.driver_id, d.name
                    HAVING batch_days >= 2
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM daily_order_assignments WHERE delivery_date BETWEEN :d7ago AND :yesterday
                )
                SELECT f.*, src.source_rows
                FROM src
                LEFT JOIN f ON 1 = 1
                ORDER BY f.batch_days DESC, f.driver_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'driver_id', 'no route stops in the last 7 days')) {
                    return null;
                }
                return [
                    'subject' => 'driver:' . (int)$r['driver_id'],
                    'params' => [
                        'driver' => (string)$r['driver_name'],
                        'batch_days' => bakery_watcher_num($r['batch_days']),
                        'closed_days' => bakery_watcher_num($r['closed_days']),
                        'top_n' => bakery_watcher_num($r['top_n']),
                        'top_day' => (string)$r['top_day'],
                        'top_from' => bakery_watcher_delivery_time((string)$r['top_from']),
                        'top_to' => bakery_watcher_delivery_time((string)$r['top_to']),
                    ],
                    'severity' => 1,
                    'link' => 'route_photo_journey.php?date=' . $r['top_day'] . '&driver_id=' . (int)$r['driver_id'],
                    'score' => (float)$r['batch_days'] * 100 + (float)$r['top_n'],
                ];
            },
        ],

        'delivery_driver_proof_scorecard' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Drivers archived since are left out.',
            'evidence' => 'missing',
            'window' => 'this_week',
            'requires' => ['daily_order_assignments', 'daily_orders', 'customers', 'drivers', 'driver_photos', 'operational_events'],
            'limit' => 5,
            // GPS is left out of the trigger on purpose: a phone without
            // location is a one-time setting, not a weekly score. An After
            // photo from any phone at the store counts.
            'sql' => "WITH s AS (
                    SELECT doa.driver_id, COUNT(*) AS delivered,
                           SUM(NOT EXISTS (SELECT 1 FROM driver_photos dp WHERE dp.customer_id = o.customer_id
                                           AND dp.delivery_date = doa.delivery_date AND dp.photo_type = 'After')) AS no_after
                    FROM daily_order_assignments doa
                    JOIN daily_orders o ON o.id = doa.daily_order_id AND o.order_date = doa.delivery_date
                    JOIN customers c ON c.id = o.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                    WHERE doa.delivery_date BETWEEN :d7ago AND :yesterday AND doa.delivery_status <> 'cancelled'
                      AND (doa.delivery_status = 'delivered' OR o.status IN ('delivered', 'invoiced') OR o.delivery_confirmed_at IS NOT NULL)
                    GROUP BY doa.driver_id
                ), p AS (
                    SELECT driver_id, COUNT(*) AS photos,
                           SUM(integrity_flags LIKE '%\"cluster\"%') AS cluster_flagged,
                           SUM(integrity_flags LIKE '%\"reused\"%') AS reused_flagged
                    FROM driver_photos WHERE delivery_date BETWEEN :d7ago AND :yesterday GROUP BY driver_id
                ), k AS (
                    SELECT driver_id, COUNT(*) AS skipped_photo FROM operational_events
                    WHERE event_type = 'delivery_proof_photo_skipped'
                      AND occurred_at >= TIMESTAMP(:d7ago) AND occurred_at < TIMESTAMP(:today)
                    GROUP BY driver_id
                ), f AS (
                    SELECT s.driver_id, SUBSTRING_INDEX(TRIM(d.name), ' ', 1) AS driver_name, s.delivered, s.no_after,
                           COALESCE(p.photos, 0) AS photos, COALESCE(p.cluster_flagged, 0) AS cluster_flagged,
                           COALESCE(p.reused_flagged, 0) AS reused_flagged, COALESCE(k.skipped_photo, 0) AS skipped_photo
                    FROM s
                    JOIN drivers d ON d.id = s.driver_id AND {$workD}
                    LEFT JOIN p ON p.driver_id = s.driver_id
                    LEFT JOIN k ON k.driver_id = s.driver_id
                    WHERE s.delivered >= 5
                      AND (s.no_after >= 0.2 * s.delivered OR COALESCE(p.cluster_flagged, 0) >= 0.2 * COALESCE(p.photos, 0) + 1
                           OR COALESCE(p.reused_flagged, 0) > 0)
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM daily_order_assignments WHERE delivery_date BETWEEN :d7ago AND :yesterday
                )
                SELECT f.*, src.source_rows
                FROM src
                LEFT JOIN f ON 1 = 1
                ORDER BY f.no_after / f.delivered DESC, f.driver_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'driver_id', 'no route stops in the last 7 days')) {
                    return null;
                }
                $delivered = max(1, (int)$r['delivered']);
                return [
                    'subject' => 'driver:' . (int)$r['driver_id'],
                    'params' => [
                        'driver' => (string)$r['driver_name'],
                        'no_after' => bakery_watcher_num($r['no_after']),
                        'delivered' => bakery_watcher_num($r['delivered']),
                        'pct_no_after' => bakery_watcher_pct((int)$r['no_after'] / $delivered),
                        'photos' => bakery_watcher_num($r['photos']),
                        'cluster' => bakery_watcher_num($r['cluster_flagged']),
                        'reused' => bakery_watcher_num($r['reused_flagged']),
                        'skipped' => bakery_watcher_num($r['skipped_photo']),
                    ],
                    'severity' => 1,
                    'link' => 'route_health.php',
                    'score' => (int)$r['no_after'] / $delivered * 100 + (int)$r['reused_flagged'],
                ];
            },
        ],

        'delivery_store_late_vs_deliver_by' => [
            'kind' => 'risk',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'An empty visit record for the period keeps the notes (no source data) instead of clearing them; the route start is joined, not a grouped subquery; the sentence says visits are the recorded ones (photo or same-day close).',
            'evidence' => 'verified',
            'window' => 'this_week',
            'requires' => ['daily_orders', 'customers', 'driver_photos', 'route_load_settings'],
            'limit' => 6,
            // Arrival = the first photo of any kind that day, or the same-day
            // closeout if earlier (Planning Console uses the same arrival
            // time). A visit with photos but no closeout still counts.
            'sql' => "WITH ph AS (
                    SELECT customer_id, delivery_date, MIN(created_at) AS first_photo FROM driver_photos
                    WHERE delivery_date BETWEEN :d28ago AND :yesterday AND DATE(created_at) = delivery_date
                    GROUP BY customer_id, delivery_date
                ), v0 AS (
                    SELECT o.customer_id, o.order_date, ph.first_photo,
                           CASE WHEN DATE(o.delivery_confirmed_at) = o.order_date THEN o.delivery_confirmed_at END AS closed_at
                    FROM daily_orders o
                    LEFT JOIN ph ON ph.customer_id = o.customer_id AND ph.delivery_date = o.order_date
                    WHERE o.order_date BETWEEN :d28ago AND :yesterday
                ), v AS (
                    SELECT customer_id, order_date,
                           LEAST(COALESCE(first_photo, closed_at), COALESCE(closed_at, first_photo)) AS arrived
                    FROM v0 WHERE first_photo IS NOT NULL OR closed_at IS NOT NULL
                ), rs AS (
                    SELECT COALESCE(MAX(route_start), '08:00:00') AS route_start FROM route_load_settings WHERE id = 1
                ), f AS (
                    SELECT v.customer_id, c.name AS store, c.deliver_by, COUNT(*) AS visits,
                           SUM(TIME(v.arrived) > c.deliver_by) AS late_visits,
                           ROUND(AVG(CASE WHEN TIME(v.arrived) > c.deliver_by
                                          THEN TIMESTAMPDIFF(MINUTE, TIMESTAMP(v.order_date, c.deliver_by), v.arrived) END)) AS avg_late_min,
                           (c.deliver_by <= rs.route_start) AS before_start
                    FROM v
                    JOIN customers c ON c.id = v.customer_id AND c.is_active = 1 AND c.deliver_by IS NOT NULL
                         AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                    CROSS JOIN rs
                    GROUP BY v.customer_id, c.name, c.deliver_by, rs.route_start
                    HAVING late_visits >= 3 AND late_visits >= 0.5 * visits
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM v
                )
                SELECT f.*, src.source_rows
                FROM src
                LEFT JOIN f ON 1 = 1
                ORDER BY f.late_visits DESC, f.customer_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'customer_id', 'no recorded store visits in the last 4 weeks')) {
                    return null;
                }
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => (string)$r['store'],
                        'deliver_by' => bakery_watcher_delivery_time((string)$r['deliver_by']),
                        'late_visits' => bakery_watcher_num($r['late_visits']),
                        'visits' => bakery_watcher_num($r['visits']),
                        'late_min' => bakery_watcher_num(max(0, (int)$r['avg_late_min'])),
                    ],
                    // A deadline at or before the route start is a data question first.
                    'severity' => (int)$r['before_start'] === 1 ? 1 : 2,
                    'link' => 'customer_record.php?customer_id=' . (int)$r['customer_id'],
                    'score' => (float)$r['late_visits'] * 100 + (float)$r['avg_late_min'],
                ];
            },
        ],

        'delivery_store_drop_time_drift' => [
            'kind' => 'idea',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'An empty visit record for the period keeps the notes (no source data) instead of clearing them.',
            'evidence' => 'opportunity',
            'window' => 'anytime',
            'requires' => ['daily_orders', 'customers', 'driver_photos'],
            'limit' => 5,
            // Same arrival time as delivery_store_late_vs_deliver_by. A store
            // whose recent time is already past its own deadline is left out:
            // the late note covers it.
            'sql' => "WITH ph AS (
                    SELECT customer_id, delivery_date, MIN(created_at) AS first_photo FROM driver_photos
                    WHERE delivery_date BETWEEN :d90ago AND :yesterday AND DATE(created_at) = delivery_date
                    GROUP BY customer_id, delivery_date
                ), v0 AS (
                    SELECT o.customer_id, o.order_date, ph.first_photo,
                           CASE WHEN DATE(o.delivery_confirmed_at) = o.order_date THEN o.delivery_confirmed_at END AS closed_at
                    FROM daily_orders o
                    LEFT JOIN ph ON ph.customer_id = o.customer_id AND ph.delivery_date = o.order_date
                    WHERE o.order_date BETWEEN :d90ago AND :yesterday
                ), v AS (
                    SELECT customer_id, order_date,
                           TIME_TO_SEC(TIME(LEAST(COALESCE(first_photo, closed_at), COALESCE(closed_at, first_photo)))) / 60 AS mod_min
                    FROM v0 WHERE first_photo IS NOT NULL OR closed_at IS NOT NULL
                ), s AS (
                    SELECT v.customer_id,
                           SUM(v.order_date >= :d14ago) AS recent_n,
                           AVG(CASE WHEN v.order_date >= :d14ago THEN v.mod_min END) AS recent_min,
                           SUM(v.order_date < :d14ago) AS base_n,
                           AVG(CASE WHEN v.order_date < :d14ago THEN v.mod_min END) AS base_min
                    FROM v GROUP BY v.customer_id
                ), f AS (
                    SELECT s.customer_id, c.name AS store, s.recent_n, s.base_n, ROUND(s.recent_min) AS recent_min,
                           ROUND(s.base_min) AS base_min, c.deliver_by
                    FROM s
                    JOIN customers c ON c.id = s.customer_id AND c.is_active = 1 AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                    WHERE s.recent_n >= 3 AND s.base_n >= 4 AND s.recent_min - s.base_min >= 60
                      AND (c.deliver_by IS NULL OR s.recent_min <= TIME_TO_SEC(c.deliver_by) / 60)
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM v
                )
                SELECT f.*, src.source_rows
                FROM src
                LEFT JOIN f ON 1 = 1
                ORDER BY f.recent_min - f.base_min DESC, f.customer_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'customer_id', 'no recorded store visits in the last 90 days')) {
                    return null;
                }
                $shift = (int)$r['recent_min'] - (int)$r['base_min'];
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => (string)$r['store'],
                        'base_time' => bakery_watcher_delivery_minute_time($r['base_min']),
                        'recent_time' => bakery_watcher_delivery_minute_time($r['recent_min']),
                        'shift_min' => bakery_watcher_num($shift),
                        'recent_n' => bakery_watcher_num($r['recent_n']),
                    ],
                    'severity' => 1,
                    'link' => 'customer_record.php?customer_id=' . (int)$r['customer_id'],
                    'score' => (float)$shift,
                ];
            },
        ],

        'delivery_route_suggestions_waiting' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'evidence' => 'opportunity',
            'window' => 'this_week',
            'requires' => ['delivery_route_suggestions', 'delivery_route_refreshes'],
            'limit' => 1,
            'sql' => "SELECT COUNT(*) AS open_ideas,
                       SUM(s.kind = 'balance') AS balance_ideas,
                       SUM(s.kind = 'faster_order') AS faster_ideas,
                       COALESCE(SUM(s.minutes_saved), 0) AS minutes_saved,
                       DATE(MIN(s.first_seen_at)) AS oldest_day,
                       (SELECT DATE(MAX(r.refreshed_at)) FROM delivery_route_refreshes r) AS refresh_day,
                       (SELECT COUNT(*) FROM delivery_route_suggestions s2 WHERE s2.decided_at >= NOW() - INTERVAL 14 DAY) AS decided_14d
                FROM delivery_route_suggestions s
                WHERE s.status = 'open' AND (s.snooze_until IS NULL OR s.snooze_until <= :today)
                  AND s.first_seen_at < NOW() - INTERVAL 3 DAY
                HAVING open_ideas > 0 AND decided_14d = 0",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'all',
                    'params' => [
                        'open_ideas' => bakery_watcher_num($r['open_ideas']),
                        'balance' => bakery_watcher_num($r['balance_ideas']),
                        'faster' => bakery_watcher_num($r['faster_ideas']),
                        'minutes' => bakery_watcher_num($r['minutes_saved']),
                        'oldest_day' => (string)$r['oldest_day'],
                        'refresh_day' => (string)($r['refresh_day'] ?? $r['oldest_day']),
                    ],
                    'severity' => 1,
                    'link' => 'delivery_manager.php?tab=suggestions',
                    'score' => (float)$r['minutes_saved'],
                ];
            },
        ],

        'delivery_store_repeatedly_removed' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Carried, paused and skipped days left out; delivered by any signal; the driver is picked from the counted days without a grouped subquery and named as most often, not mostly.',
            'evidence' => 'question',
            'window' => 'this_week',
            'group' => 'standing_vs_routes',
            'requires' => bakery_watcher_delivery_requires(['dated_route_removal_log', 'daily_orders', 'daily_order_items', 'products', 'customers',
                'drivers', 'daily_order_assignments', 'driver_photos', 'route_carry_forwards'],
                'real_customer', 'delivered', 'assigned_ever', 'carried_from', 'customer_absent'),
            'limit' => 8,
            // td names the route the store came off most often, over the same
            // days the note counts (orders that still held bread). A tie picks
            // the lower driver id, so the sentence says "most often".
            'sql' => "WITH x AS (" . $orderGoods(':d28ago', ':yesterday', " AND og.delivery_confirmed_at IS NULL
                    AND EXISTS (SELECT 1 FROM dated_route_removal_log lx WHERE lx.customer_id = og.customer_id
                                AND lx.delivery_date = og.order_date AND lx.reason = 'driver_removed')") . "
                ), r AS (
                    SELECT DISTINCT l.customer_id, l.delivery_date, l.driver_id, o.id AS order_id
                    FROM dated_route_removal_log l
                    JOIN daily_orders o ON o.customer_id = l.customer_id AND o.order_date = l.delivery_date
                    WHERE l.delivery_date BETWEEN :d28ago AND :yesterday AND l.reason = 'driver_removed'
                      AND NOT {$deliveredO}
                      AND NOT {$assignedO}
                      AND NOT EXISTS (SELECT 1 FROM driver_photos dp WHERE dp.customer_id = l.customer_id AND dp.delivery_date = l.delivery_date)
                      AND NOT {$carriedFromO}
                      AND NOT {$absentO}
                ), od AS (
                    SELECT DISTINCT customer_id, delivery_date, order_id FROM r
                ), td AS (
                    SELECT r.customer_id, r.driver_id,
                           ROW_NUMBER() OVER (PARTITION BY r.customer_id ORDER BY COUNT(*) DESC, r.driver_id) AS rn
                    FROM r
                    JOIN x ON x.daily_order_id = r.order_id AND x.goods > 0
                    GROUP BY r.customer_id, r.driver_id
                ), f AS (
                    SELECT od.customer_id, c.name AS store, COUNT(*) AS days_removed, MAX(od.delivery_date) AS last_day,
                           SUM(x.pieces) AS pieces, ROUND(SUM(x.dollars), 2) AS dollars
                    FROM od
                    JOIN x ON x.daily_order_id = od.order_id AND x.goods > 0
                    JOIN customers c ON c.id = od.customer_id AND c.is_active = 1 AND {$realC}
                    GROUP BY od.customer_id, c.name
                    HAVING days_removed >= 4
                ), g AS (
                    SELECT f.*, td.driver_id, SUBSTRING_INDEX(TRIM(d.name), ' ', 1) AS driver_name
                    FROM f
                    LEFT JOIN td ON td.customer_id = f.customer_id AND td.rn = 1
                    LEFT JOIN drivers d ON d.id = td.driver_id
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM daily_order_assignments WHERE delivery_date BETWEEN :d28ago AND :yesterday
                )
                SELECT g.*, src.source_rows
                FROM src
                LEFT JOIN g ON 1 = 1
                ORDER BY g.days_removed DESC, g.dollars DESC, g.customer_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'customer_id', 'no route stops in the last 4 weeks')) {
                    return null;
                }
                $entities = ['customer' => (int)$r['customer_id']];
                if ($r['driver_id'] !== null) {
                    $entities['driver'] = (int)$r['driver_id'];
                }
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'days' => bakery_watcher_num($r['days_removed']),
                        'driver' => (string)$r['driver_name'],
                        'pieces' => bakery_watcher_num($r['pieces']),
                        'dollars' => bakery_watcher_money(round((float)$r['dollars'])),
                        'last_day' => (string)$r['last_day'],
                    ],
                    'severity' => (int)$r['days_removed'] >= 6 ? 2 : 1,
                    'link' => 'standing_orders_manager.php?customer_id=' . (int)$r['customer_id'],
                    'score' => (float)$r['days_removed'] * 1000 + (float)$r['dollars'],
                    // Booked value still on the removed days' orders.
                    'amount' => round((float)$r['dollars'], 2),
                    'pieces' => (int)$r['pieces'],
                    'entities' => $entities,
                ];
            },
        ],

        'delivery_driver_topups' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Before 2026-12-21 the stop count included barras and bolillos, so those stops are compared with the full goods order; drivers archived since are left out.',
            'evidence' => 'question',
            'window' => 'this_week',
            'group' => 'orders_vs_kept',
            'requires' => ['daily_orders', 'daily_order_items', 'products', 'customers', 'drivers', 'daily_order_assignments'],
            'limit' => 4,
            // Pieces left against the order at each closed stop: the header's
            // delivered_pieces against the ordered goods, by the driver the stop
            // was assigned to. delivered_pieces included barras and bolillos
            // before 2026-12-21 and leaves them out from then on, so the order
            // side follows the same split. Both directions are shown: drivers
            // usually leave less than the order, so extra at some stores is
            // bread moved between stores, not extra bread overall.
            'sql' => "WITH x AS (" . $orderGoods(':d28ago', ':yesterday', ' AND og.delivery_confirmed_at IS NOT NULL') . "
                ), st AS (
                    SELECT o.id, o.customer_id, MIN(doa.driver_id) AS driver_id, o.delivered_pieces,
                           CASE WHEN o.order_date < '2026-12-21' THEN x.goods ELSE x.pieces END AS ordered
                    FROM daily_orders o
                    JOIN x ON x.daily_order_id = o.id AND x.goods > 0
                    JOIN customers c ON c.id = o.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                    JOIN daily_order_assignments doa ON doa.daily_order_id = o.id AND doa.delivery_date = o.order_date
                         AND doa.delivery_status <> 'cancelled'
                    WHERE o.order_date BETWEEN :d28ago AND :yesterday AND o.delivery_confirmed_at IS NOT NULL
                      AND o.delivered_pieces IS NOT NULL
                    GROUP BY o.id, o.customer_id, o.delivered_pieces, o.order_date, x.goods, x.pieces
                ), f AS (
                    SELECT st.driver_id, SUBSTRING_INDEX(TRIM(d.name), ' ', 1) AS driver_name,
                           COUNT(*) AS closed_stops,
                           SUM(st.delivered_pieces > st.ordered) AS over_stops,
                           COUNT(DISTINCT CASE WHEN st.delivered_pieces > st.ordered THEN st.customer_id END) AS over_stores,
                           SUM(GREATEST(st.delivered_pieces - st.ordered, 0)) AS extra_pieces,
                           SUM(st.delivered_pieces < st.ordered) AS under_stops,
                           SUM(GREATEST(st.ordered - st.delivered_pieces, 0)) AS short_pieces,
                           SUM(st.ordered) AS ordered_pieces
                    FROM st
                    JOIN drivers d ON d.id = st.driver_id AND {$workD}
                    WHERE st.ordered > 0
                    GROUP BY st.driver_id, d.name
                    HAVING extra_pieces >= 200 AND over_stops >= 5 AND extra_pieces >= 0.05 * ordered_pieces
                ), src AS (
                    SELECT COUNT(*) AS source_rows FROM st
                )
                SELECT f.*, src.source_rows
                FROM src
                LEFT JOIN f ON 1 = 1
                ORDER BY f.extra_pieces DESC, f.driver_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if (bakery_watcher_delivery_no_finding($r, 'driver_id', 'no closed stops with a piece count in the last 4 weeks')) {
                    return null;
                }
                return [
                    'subject' => 'driver:' . (int)$r['driver_id'],
                    'params' => [
                        'driver' => (string)$r['driver_name'],
                        'extra' => bakery_watcher_num($r['extra_pieces']),
                        'over_stops' => bakery_watcher_num($r['over_stops']),
                        'over_stores' => bakery_watcher_num($r['over_stores']),
                        'closed_stops' => bakery_watcher_num($r['closed_stops']),
                        'under_stops' => bakery_watcher_num($r['under_stops']),
                        'short' => bakery_watcher_num($r['short_pieces']),
                    ],
                    'severity' => 1,
                    'link' => 'route_summary.php?driver_id=' . (int)$r['driver_id'],
                    'score' => (float)$r['extra_pieces'],
                    'pieces' => (int)$r['extra_pieces'],
                ];
            },
        ],

        'delivery_today_progress' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Worth a look only for drivers who usually record in the app, measured from their usual first stop; app use and photos from any phone count; empty and paused-store stops left out.',
            'evidence' => 'context',
            'window' => 'now',
            'group' => 'today_feed',
            'requires' => bakery_watcher_delivery_requires(['daily_order_assignments', 'daily_orders', 'customers', 'drivers', 'driver_photos',
                'users', 'login_audit'], 'real_customer', 'wants_delivery', 'removed_for_day', 'delivered', 'driver_working'),
            'limit' => 8,
            // Activity = a close, a photo at one of the driver's stores (any
            // phone) or the driver's own app heartbeat, as Delivery Manager's
            // "gone quiet" uses. The usual first record comes from the last 4
            // weeks of this driver's route days.
            'sql' => "WITH st AS (
                    SELECT doa.driver_id, o.customer_id, o.delivery_confirmed_at, o.amount_collected,
                           {$deliveredODoa} AS closed
                    FROM daily_order_assignments doa
                    JOIN daily_orders o ON o.id = doa.daily_order_id AND o.order_date = doa.delivery_date
                    JOIN customers c ON c.id = o.customer_id AND c.is_active = 1 AND {$realC}
                    JOIN drivers dr ON dr.id = doa.driver_id AND {$workDr}
                    WHERE doa.delivery_date = :today AND doa.delivery_status <> 'cancelled'
                      AND NOT {$removedO} AND {$wantsO}
                ), ph AS (
                    SELECT customer_id, MAX(created_at) AS last_photo, MAX(photo_type = 'After') AS has_after
                    FROM driver_photos WHERE delivery_date = :today GROUP BY customer_id
                ), agg AS (
                    SELECT st.driver_id, COUNT(*) AS stops, SUM(st.closed) AS done,
                           SUM(st.closed = 0 AND COALESCE(ph.has_after, 0) = 1) AS photo_open,
                           ROUND(SUM(CASE WHEN st.closed = 1 THEN COALESCE(st.amount_collected, 0) ELSE 0 END), 2) AS cash,
                           MAX(st.delivery_confirmed_at) AS last_close, MAX(ph.last_photo) AS last_photo
                    FROM st LEFT JOIN ph ON ph.customer_id = st.customer_id
                    GROUP BY st.driver_id
                ), ping AS (
                    SELECT u.driver_id, MAX(COALESCE(la.last_seen_at, la.login_at)) AS last_ping
                    FROM login_audit la
                    JOIN users u ON u.id = la.user_id
                    WHERE u.driver_id IS NOT NULL AND la.auth_type = 'staff' AND la.outcome = 'success'
                      AND COALESCE(la.last_seen_at, la.login_at) >= TIMESTAMP(:today)
                    GROUP BY u.driver_id
                ), hp AS (
                    SELECT customer_id, delivery_date, MIN(created_at) AS first_photo FROM driver_photos
                    WHERE delivery_date BETWEEN :d28ago AND :yesterday AND DATE(created_at) = delivery_date
                    GROUP BY customer_id, delivery_date
                ), hs AS (
                    SELECT doa.driver_id, doa.delivery_date, hp.first_photo,
                           CASE WHEN DATE(o.delivery_confirmed_at) = o.order_date THEN o.delivery_confirmed_at END AS closed_at
                    FROM daily_order_assignments doa
                    JOIN daily_orders o ON o.id = doa.daily_order_id AND o.order_date = doa.delivery_date
                    LEFT JOIN hp ON hp.customer_id = o.customer_id AND hp.delivery_date = doa.delivery_date
                    WHERE doa.delivery_date BETWEEN :d28ago AND :yesterday AND doa.delivery_status <> 'cancelled'
                ), hd AS (
                    SELECT driver_id, delivery_date,
                           MIN(LEAST(COALESCE(first_photo, closed_at), COALESCE(closed_at, first_photo))) AS first_at
                    FROM hs GROUP BY driver_id, delivery_date
                ), hist AS (
                    SELECT driver_id, COUNT(*) AS route_days, COUNT(first_at) AS app_days,
                           ROUND(AVG(TIME_TO_SEC(TIME(first_at)) / 60)) AS usual_first_min
                    FROM hd GROUP BY driver_id
                )
                SELECT a.*, SUBSTRING_INDEX(TRIM(d.name), ' ', 1) AS driver_name,
                       COALESCE(h.route_days, 0) AS route_days, COALESCE(h.app_days, 0) AS app_days, h.usual_first_min,
                       NULLIF(GREATEST(COALESCE(a.last_close, '1970-01-01 00:00:00'), COALESCE(a.last_photo, '1970-01-01 00:00:00'),
                                       COALESCE(pg.last_ping, '1970-01-01 00:00:00')),
                              '1970-01-01 00:00:00') AS last_activity
                FROM agg a
                JOIN drivers d ON d.id = a.driver_id
                LEFT JOIN ping pg ON pg.driver_id = a.driver_id
                LEFT JOIN hist h ON h.driver_id = a.driver_id
                ORDER BY a.driver_id",
            'hit' => static function (array $r, array $ctx): ?array {
                $now = $ctx['now'];
                $nowMin = (int)$now->format('G') * 60 + (int)$now->format('i');
                $left = (int)$r['stops'] - (int)$r['done'];
                $last = $r['last_activity'] !== null ? (string)$r['last_activity'] : '';
                $quietMin = null;
                if ($last !== '') {
                    try {
                        $quietMin = (int)floor(($now->getTimestamp()
                            - (new DateTimeImmutable($last, bakery_watcher_timezone()))->getTimestamp()) / 60);
                    } catch (Throwable $e) {
                        $quietMin = null;
                    }
                }
                // Worth a look only for a driver who usually records stops in
                // the app (on at least 3 and half of their recent route days):
                // stops left, before 7 PM, and either no activity for 45 minutes
                // (Delivery Manager's "gone quiet") or nothing yet 45 minutes
                // after their usual first record. A driver who works on paper is
                // never flagged here; silence is their normal day.
                $habit = (int)$r['app_days'] >= 3 && (int)$r['app_days'] * 2 >= (int)$r['route_days'];
                $quiet = false;
                if ($habit && $left > 0 && $nowMin < 19 * 60) {
                    if ($quietMin !== null) {
                        $quiet = $quietMin >= 45;
                    } elseif ($r['usual_first_min'] !== null) {
                        $quiet = $nowMin >= (int)$r['usual_first_min'] + 45;
                    }
                }
                return [
                    'subject' => 'driver:' . (int)$r['driver_id'] . ':' . $ctx['params']['today'],
                    'params' => [
                        'driver' => (string)$r['driver_name'],
                        'done' => bakery_watcher_num($r['done']),
                        'stops' => bakery_watcher_num($r['stops']),
                        'photo_open' => bakery_watcher_num($r['photo_open']),
                        'cash' => bakery_watcher_money($r['cash']),
                        'last_time' => $last === '' ? '–' : bakery_watcher_delivery_time($last),
                    ],
                    'severity' => $quiet ? 2 : 1,
                    'link' => 'delivery_manager.php?tab=today',
                    'score' => (float)$left,
                    'act_by' => $ctx['params']['today'],
                ];
            },
        ],

        'delivery_route_changes_today' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'A stop moved to another driver is no longer also counted as added; automatic retirement of closed stores is not a route change.',
            'evidence' => 'context',
            'window' => 'now',
            'group' => 'today_feed',
            'requires' => ['dated_route_removal_log', 'daily_order_assignments', 'daily_orders', 'route_stop_changes'],
            'limit' => 1,
            // Changes made today to today's and tomorrow's routes only: the
            // nightly build adds the stops six days ahead, and that is not a
            // change anyone made. A move between drivers can be logged in the
            // removal log, in route_stop_changes and as a new assignment, so
            // each store and day is counted once, as moved. Stop reorders are
            // not logged here. Afternoon removals from today's own route are the
            // clean-up worth a look. Retiring a closed store's future stops is
            // automatic and left out.
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t, CAST(:tomorrow AS DATE) AS t1),
                ev AS (
                    SELECT CASE WHEN l.reason = 'moved_to_other_driver' THEN 'moved' ELSE 'removed' END AS kind,
                           CONCAT(l.customer_id, '|', l.delivery_date) AS k, l.removed_at AS at,
                           (l.delivery_date = p.t AND TIME(l.removed_at) >= '14:00:00' AND l.reason = 'driver_removed') AS late_drop
                    FROM dated_route_removal_log l CROSS JOIN p
                    WHERE l.removed_at >= TIMESTAMP(p.t) AND l.delivery_date BETWEEN p.t AND p.t1
                      AND l.reason <> 'customer_inactive'
                    UNION ALL
                    SELECT 'moved', CONCAT(rs.customer_id, '|', rs.delivery_date), rs.created_at, 0
                    FROM route_stop_changes rs CROSS JOIN p
                    WHERE rs.created_at >= TIMESTAMP(p.t) AND rs.delivery_date BETWEEN p.t AND p.t1 AND rs.undone_at IS NULL
                    UNION ALL
                    SELECT 'added', CONCAT(o.customer_id, '|', a.delivery_date), a.created_at, 0
                    FROM daily_order_assignments a
                    JOIN daily_orders o ON o.id = a.daily_order_id
                    CROSS JOIN p
                    WHERE a.delivery_date BETWEEN p.t AND p.t1 AND a.created_at >= TIMESTAMP(p.t)
                ), mv AS (
                    SELECT DISTINCT k FROM ev WHERE kind = 'moved'
                )
                SELECT COUNT(DISTINCT CASE WHEN ev.kind = 'added' AND mv.k IS NULL THEN ev.k END) AS added,
                       COUNT(DISTINCT CASE WHEN ev.kind = 'removed' THEN ev.k END) AS removed,
                       COUNT(DISTINCT CASE WHEN ev.kind = 'moved' THEN ev.k END) AS moved,
                       COUNT(DISTINCT CASE WHEN ev.late_drop = 1 THEN ev.k END) AS late_drops, MAX(ev.at) AS last_at
                FROM ev
                LEFT JOIN mv ON mv.k = ev.k
                HAVING COUNT(*) > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'day:' . $ctx['params']['today'],
                    'params' => [
                        'added' => bakery_watcher_num($r['added']),
                        'removed' => bakery_watcher_num($r['removed']),
                        'moved' => bakery_watcher_num($r['moved']),
                        'late_drops' => bakery_watcher_num($r['late_drops']),
                        'last_time' => bakery_watcher_delivery_time((string)$r['last_at']),
                    ],
                    'severity' => (int)$r['late_drops'] >= 5 ? 2 : 1,
                    'link' => 'driver_assignment.php?date=' . $ctx['params']['today'],
                    'score' => (float)$r['removed'] + (float)$r['moved'],
                    'act_by' => $ctx['params']['today'],
                ];
            },
        ],
    ];
}
