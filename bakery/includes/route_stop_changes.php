<?php
/**
 * Route command center: spread a driver's stops across other drivers, keep a
 * history of every hand move, and undo one action on the server.
 *
 * - Plan and apply share one deterministic planner, so the preview the
 *   manager approves is exactly what is written.
 * - Apply locks the routes involved, compares them with the preview's
 *   signature, and refuses if anything changed in between.
 * - Every stop moved here or by Driver Assignment's Move gets a
 *   route_stop_changes row (schema 138). Undo reverses one change set, only
 *   for stops still where that action put them, and keeps the rows.
 * - Route-only: nothing here changes quantities, prices or standing routes.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/driver_assignments.php';
require_once __DIR__ . '/route_load.php';

const BAKERY_ROUTE_LOCKED_STATUSES = ['delivered', 'in_transit', 'cancelled'];
/** Minutes of penalty for each stop above the stop limit when choosing a driver. */
const BAKERY_ROUTE_SPLIT_OVER_LIMIT_PENALTY = 60;
/** Minutes of penalty for each stop above an even share of the moved work. */
const BAKERY_ROUTE_SPLIT_BALANCE_PENALTY = 20;

function bakery_route_stop_changes_ready(PDO $db): bool
{
    return function_exists('table_exists') && table_exists($db, 'route_stop_changes');
}

/** A 16-character change-set id: the caller's if well formed, else a new one. */
function bakery_route_change_set_id(?string $given = null): string
{
    $given = strtolower(trim((string)$given));
    if (preg_match('/^[a-f0-9]{16}$/', $given)) {
        return $given;
    }
    return bin2hex(random_bytes(8));
}

/**
 * Stops on the given drivers' routes for a date, in route order.
 * With $lock the assignment rows are locked (lowest driver first) before
 * they are read; joined tables are never locked.
 *
 * @param list<int> $driverIds
 * @return array<int, list<array<string,mixed>>> driver_id => stops
 */
function bakery_route_driver_stops(PDO $db, array $driverIds, string $date, bool $lock = false): array
{
    $driverIds = array_values(array_unique(array_filter(array_map('intval', $driverIds), static fn(int $id): bool => $id > 0)));
    sort($driverIds);
    $byDriver = [];
    foreach ($driverIds as $id) {
        $byDriver[$id] = [];
    }
    if ($driverIds === []) {
        return $byDriver;
    }
    $placeholders = implode(',', array_fill(0, count($driverIds), '?'));
    $params = array_merge([$date], $driverIds);
    if ($lock) {
        // Same order as every other route writer: drivers (lowest first),
        // then their dated orders, then the stops. The stop rows come from a
        // locking read, which always sees the latest committed rows (a plain
        // read could return an older snapshot under REPEATABLE READ).
        bakery_driver_route_mutex($db, $driverIds);
        $orderStmt = $db->prepare(
            "SELECT daily_order_id FROM daily_order_assignments
             WHERE delivery_date = ? AND driver_id IN ($placeholders)
             FOR UPDATE"
        );
        $orderStmt->execute($params);
        bakery_driver_lock_orders($db, array_map('intval', $orderStmt->fetchAll(PDO::FETCH_COLUMN)));
    }
    $stmt = $db->prepare(
        "SELECT id AS assignment_id, daily_order_id, driver_id, route_order,
                COALESCE(delivery_status, 'pending') AS delivery_status
         FROM daily_order_assignments
         WHERE delivery_date = ? AND driver_id IN ($placeholders)
         ORDER BY driver_id, route_order, id" . ($lock ? ' FOR UPDATE' : '')
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stores = [];
    $orderIds = array_values(array_unique(array_map(static fn(array $r): int => (int)$r['daily_order_id'], $rows)));
    if ($orderIds !== []) {
        $storePlaceholders = implode(',', array_fill(0, count($orderIds), '?'));
        $storeStmt = $db->prepare(
            "SELECT do.id, do.customer_id, c.name, c.latitude, c.longitude
             FROM daily_orders do JOIN customers c ON c.id = do.customer_id
             WHERE do.id IN ($storePlaceholders)"
        );
        $storeStmt->execute($orderIds);
        foreach ($storeStmt->fetchAll(PDO::FETCH_ASSOC) as $store) {
            $stores[(int)$store['id']] = $store;
        }
    }
    foreach ($rows as $row) {
        $store = $stores[(int)$row['daily_order_id']] ?? [];
        $byDriver[(int)$row['driver_id']][] = [
            'assignment_id' => (int)$row['assignment_id'],
            'daily_order_id' => (int)$row['daily_order_id'],
            'driver_id' => (int)$row['driver_id'],
            'route_order' => (int)$row['route_order'],
            'delivery_status' => (string)$row['delivery_status'],
            'customer_id' => (int)($store['customer_id'] ?? 0),
            'customer_name' => (string)($store['name'] ?? ''),
            'latitude' => $store['latitude'] ?? null,
            'longitude' => $store['longitude'] ?? null,
        ];
    }
    return $byDriver;
}

/**
 * A short fingerprint of the routes as they stand. A preview carries it; apply
 * refuses when the routes no longer match.
 *
 * @param array<int, list<array<string,mixed>>> $stopsByDriver
 */
function bakery_route_signature(array $stopsByDriver): string
{
    ksort($stopsByDriver);
    $parts = [];
    foreach ($stopsByDriver as $driverId => $stops) {
        $bits = [];
        foreach ($stops as $stop) {
            $bits[] = (int)$stop['assignment_id'] . ':' . (int)$stop['daily_order_id'] . ':' . (string)$stop['delivery_status'];
        }
        $parts[] = (int)$driverId . '=' . implode(',', $bits);
    }
    return substr(sha1(implode('|', $parts)), 0, 16);
}

function bakery_route_stop_is_locked(array $stop): bool
{
    return in_array((string)($stop['delivery_status'] ?? 'pending'), BAKERY_ROUTE_LOCKED_STATUSES, true);
}

/**
 * Drive and stop minutes for a route, skipping stops that will not be driven
 * (skipped). Delivered stops still count: the day already spent that time.
 *
 * @param list<array<string,mixed>> $stops
 */
function bakery_route_split_minutes(array $model, array $stops): int
{
    $driven = array_values(array_filter($stops, static fn(array $s): bool => (string)($s['delivery_status'] ?? '') !== 'cancelled'));
    return $driven === [] ? 0 : bakery_route_load_minutes_for_stops($model, $driven);
}

/**
 * The planner. Pure: the same inputs always give the same plan.
 *
 * Each stop to move goes, in its current route order, to the receiving
 * driver where it adds the fewest minutes, never in front of a stop that is
 * already delivered or skipped. Each stop above an even share of the day's
 * open stops costs 20 minutes and each stop above the stop limit costs 60,
 * so loads stay even and a full van is chosen only when it is much closer.
 * Ties go to the driver with fewer stops, then the lower id. An override
 * (daily_order_id => driver_id) pins a stop to a driver.
 *
 * @param list<array<string,mixed>> $fromStops
 * @param array<int, list<array<string,mixed>>> $receiverStops
 * @param list<int> $moveOrderIds stops to move (already filtered to movable)
 * @param array<int,int> $overrides
 * @return array{routes: array<int, list<array<string,mixed>>>, placed: array<int,int>}
 */
function bakery_route_split_compute(
    array $fromStops,
    array $receiverStops,
    array $moveOrderIds,
    array $model,
    int $maxStops,
    array $overrides = []
): array {
    ksort($receiverStops);
    $routes = $receiverStops;
    $placed = [];
    $moveLookup = array_fill_keys(array_map('intval', $moveOrderIds), true);
    $openTotal = count($moveLookup);
    foreach ($receiverStops as $route) {
        $openTotal += count(array_filter($route, static fn(array $s): bool => (string)$s['delivery_status'] !== 'cancelled'));
    }
    $evenShare = $receiverStops === [] ? 0 : (int)ceil($openTotal / count($receiverStops));
    foreach ($fromStops as $stop) {
        $orderId = (int)$stop['daily_order_id'];
        if (!isset($moveLookup[$orderId])) {
            continue;
        }
        $best = null;
        foreach ($routes as $driverId => $route) {
            if (isset($overrides[$orderId]) && (int)$overrides[$orderId] !== (int)$driverId) {
                continue;
            }
            $firstOpen = 0;
            foreach ($route as $index => $existing) {
                if (bakery_route_stop_is_locked($existing)) {
                    $firstOpen = $index + 1;
                }
            }
            $base = bakery_route_split_minutes($model, $route);
            $bestIndex = count($route);
            $bestAdded = null;
            for ($index = $firstOpen; $index <= count($route); $index++) {
                $trial = $route;
                array_splice($trial, $index, 0, [$stop]);
                $added = bakery_route_split_minutes($model, $trial) - $base;
                if ($bestAdded === null || $added < $bestAdded) {
                    $bestAdded = $added;
                    $bestIndex = $index;
                }
            }
            $openCount = count(array_filter($route, static fn(array $s): bool => (string)$s['delivery_status'] !== 'cancelled'));
            $over = $maxStops > 0 ? max(0, $openCount + 1 - $maxStops) : 0;
            $aboveShare = max(0, $openCount + 1 - $evenShare);
            $score = (int)$bestAdded
                + $aboveShare * BAKERY_ROUTE_SPLIT_BALANCE_PENALTY
                + $over * BAKERY_ROUTE_SPLIT_OVER_LIMIT_PENALTY;
            $candidate = [$score, $openCount, (int)$driverId, $bestIndex];
            if ($best === null || $candidate < $best) {
                $best = $candidate;
            }
        }
        if ($best === null) {
            continue;
        }
        [, , $driverId, $index] = $best;
        array_splice($routes[$driverId], $index, 0, [$stop]);
        $placed[$orderId] = $driverId;
    }
    return ['routes' => $routes, 'placed' => $placed];
}

/**
 * Everything a preview or an apply needs, read from the routes as they are.
 *
 * @param array{receivers?:list<int>, only?:list<int>|null, overrides?:array<int,int>} $options
 */
function bakery_route_split_build(PDO $db, int $fromDriverId, string $date, array $options, bool $lock): array
{
    $date = bakery_driver_validate_delivery_date($date);
    $fromRow = bakery_get_driver_by_id($db, $fromDriverId);
    if (!$fromRow) {
        throw new RuntimeException('Driver not found');
    }

    $receivers = array_values(array_unique(array_filter(
        array_map('intval', $options['receivers'] ?? []),
        static fn(int $id): bool => $id > 0 && $id !== $fromDriverId
    )));
    $active = [];
    foreach (bakery_get_drivers($db, false) as $driver) {
        if ((int)($driver['archived'] ?? 0) !== 1) {
            $active[(int)$driver['id']] = (string)$driver['name'];
        }
    }
    if ($receivers === []) {
        // Default: the active drivers already working that day.
        $stmt = $db->prepare(
            "SELECT DISTINCT driver_id FROM daily_order_assignments
             WHERE delivery_date = ? AND driver_id <> ? AND COALESCE(delivery_status, 'pending') <> 'cancelled'"
        );
        $stmt->execute([$date, $fromDriverId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (isset($active[(int)$id])) {
                $receivers[] = (int)$id;
            }
        }
        sort($receivers);
    }
    foreach ($receivers as $id) {
        if (!isset($active[$id])) {
            throw new RuntimeException(bakery_route_split_text(
                'driver_assignment.ui.split_pick_active',
                [],
                'Pick active drivers to take the stops.'
            ));
        }
    }
    if ($receivers === []) {
        throw new RuntimeException(bakery_route_split_text(
            'driver_assignment.ui.split_no_receivers',
            [],
            'No other driver has stops on this day. Pick the drivers who will take these stops.'
        ));
    }

    $stopsByDriver = bakery_route_driver_stops($db, array_merge([$fromDriverId], $receivers), $date, $lock);
    $fromStops = $stopsByDriver[$fromDriverId] ?? [];
    $receiverStops = [];
    foreach ($receivers as $id) {
        $receiverStops[$id] = $stopsByDriver[$id] ?? [];
    }

    $only = isset($options['only']) && is_array($options['only'])
        ? array_fill_keys(array_map('intval', $options['only']), true)
        : null;
    $move = [];
    $kept = [];
    foreach ($fromStops as $stop) {
        $orderId = (int)$stop['daily_order_id'];
        if ($only !== null && !isset($only[$orderId])) {
            continue;
        }
        if (bakery_route_stop_is_locked($stop)) {
            $kept[] = $stop;
            continue;
        }
        $move[] = $orderId;
    }
    if ($move === []) {
        throw new RuntimeException(bakery_route_split_text(
            'driver_assignment.ui.split_nothing',
            [],
            'There are no open stops to move.'
        ));
    }

    $overrides = [];
    foreach (($options['overrides'] ?? []) as $orderId => $driverId) {
        if ((int)$orderId > 0 && in_array((int)$driverId, $receivers, true)) {
            $overrides[(int)$orderId] = (int)$driverId;
        }
    }

    $model = bakery_route_load_model_maps($db);
    $maxStops = (int)($model['settings']['max_stops'] ?? 15);
    $plan = bakery_route_split_compute($fromStops, $receiverStops, $move, $model, $maxStops, $overrides);

    $moveLookup = array_fill_keys($move, true);
    $fromAfter = array_values(array_filter($fromStops, static fn(array $s): bool => !isset($moveLookup[(int)$s['daily_order_id']])));

    return [
        'date' => $date,
        'from_driver_id' => $fromDriverId,
        'from_name' => (string)($fromRow['name'] ?? ''),
        'receivers' => $receivers,
        'names' => $active + [$fromDriverId => (string)($fromRow['name'] ?? '')],
        'stops_by_driver' => $stopsByDriver,
        'from_stops' => $fromStops,
        'from_after' => $fromAfter,
        'receiver_stops' => $receiverStops,
        'routes_after' => $plan['routes'],
        'placed' => $plan['placed'],
        'move' => $move,
        'kept' => $kept,
        'model' => $model,
        'max_stops' => $maxStops,
        'signature' => bakery_route_signature($stopsByDriver),
    ];
}

function bakery_route_split_text(string $key, array $params, string $fallback): string
{
    return bakery_route_load_text($key, $params, $fallback);
}

/**
 * The before-and-after preview a manager approves.
 *
 * @param array{receivers?:list<int>, only?:list<int>|null, overrides?:array<int,int>} $options
 */
function bakery_route_split_plan(PDO $db, int $fromDriverId, string $date, array $options = []): array
{
    bakery_require_role(['administrator', 'manager']);
    $build = bakery_route_split_build($db, $fromDriverId, $date, $options, false);
    return bakery_route_split_summary($db, $build);
}

/** Shape a build into the preview the page shows. */
function bakery_route_split_summary(PDO $db, array $build): array
{
    require_once __DIR__ . '/driver_assignment_actions.php';
    $allOrderIds = [];
    foreach ($build['stops_by_driver'] as $stops) {
        foreach ($stops as $stop) {
            $allOrderIds[] = (int)$stop['daily_order_id'];
        }
    }
    $pieces = bakery_driver_assignment_goods_pieces($db, $allOrderIds);
    $start = bakery_route_load_clock_minutes((string)($build['model']['settings']['route_start'] ?? '08:00:00'));

    $side = static function (array $stops) use ($pieces, $build, $start): array {
        $open = array_values(array_filter($stops, static fn(array $s): bool => (string)$s['delivery_status'] !== 'cancelled'));
        $total = 0;
        foreach ($open as $stop) {
            $total += (int)($pieces[(int)$stop['daily_order_id']] ?? 0);
        }
        $minutes = bakery_route_split_minutes($build['model'], $stops);
        return [
            'stops' => count($open),
            'pieces' => $total,
            'finish' => $open === [] ? '' : bakery_route_load_format_clock($start + $minutes),
        ];
    };

    $drivers = [];
    $fromBefore = $side($build['from_stops']);
    $fromAfter = $side($build['from_after']);
    $drivers[] = [
        'driver_id' => $build['from_driver_id'],
        'name' => $build['from_name'],
        'role' => 'from',
        'before' => $fromBefore,
        'after' => $fromAfter,
        'over_limit' => false,
        'added' => [],
    ];
    $movedPieces = 0;
    foreach ($build['receivers'] as $driverId) {
        $before = $side($build['receiver_stops'][$driverId] ?? []);
        $after = $side($build['routes_after'][$driverId] ?? []);
        $added = [];
        foreach ($build['routes_after'][$driverId] ?? [] as $position => $stop) {
            $orderId = (int)$stop['daily_order_id'];
            if (($build['placed'][$orderId] ?? 0) === $driverId) {
                $added[] = [
                    'daily_order_id' => $orderId,
                    'name' => (string)$stop['customer_name'],
                    'pieces' => (int)($pieces[$orderId] ?? 0),
                    'position' => $position + 1,
                ];
                $movedPieces += (int)($pieces[$orderId] ?? 0);
            }
        }
        $drivers[] = [
            'driver_id' => $driverId,
            'name' => (string)($build['names'][$driverId] ?? ''),
            'role' => 'to',
            'before' => $before,
            'after' => $after,
            'over_limit' => $build['max_stops'] > 0 && $after['stops'] > $build['max_stops'],
            'added' => $added,
        ];
    }
    $kept = array_map(static fn(array $s): array => [
        'daily_order_id' => (int)$s['daily_order_id'],
        'name' => (string)$s['customer_name'],
        'status' => (string)$s['delivery_status'],
    ], $build['kept']);

    return [
        'success' => true,
        'date' => $build['date'],
        'from_driver_id' => $build['from_driver_id'],
        'signature' => $build['signature'],
        'max_stops' => $build['max_stops'],
        'moved_stops' => count($build['placed']),
        'moved_pieces' => $movedPieces,
        'drivers' => $drivers,
        'kept' => $kept,
        'receivers' => $build['receivers'],
    ];
}

/**
 * Apply a previewed split in one transaction.
 *
 * Refuses with "route changed" when any route involved differs from the
 * preview. A repeated call with the same change set returns the first
 * result and moves nothing.
 *
 * @param array{receivers?:list<int>, only?:list<int>|null, overrides?:array<int,int>} $options
 */
function bakery_route_split_apply(
    PDO $db,
    int $fromDriverId,
    string $date,
    array $options,
    string $signature,
    string $changeSet
): array {
    bakery_require_role(['administrator', 'manager']);
    $changeSet = bakery_route_change_set_id($changeSet);
    bakery_dated_route_removal_log_ready($db);
    $ready = bakery_route_stop_changes_ready($db);
    $alreadyApplied = static function () use ($db, $ready, $changeSet): ?array {
        if (!$ready) {
            return null;
        }
        $done = bakery_route_change_set_rows($db, $changeSet);
        return $done === [] ? null : [
            'success' => true,
            'already_applied' => true,
            'change_set' => $changeSet,
            'moved_stops' => count($done),
            'undo_available' => true,
        ];
    };
    if (($done = $alreadyApplied()) !== null) {
        return $done;
    }
    // Which drivers are involved, worked out before the transaction. Inside
    // it the driver lock is the first statement, so every read that decides
    // the write sees the routes as they are once nobody else can change them.
    $scope = bakery_route_split_build($db, $fromDriverId, $date, $options, false);
    $options['receivers'] = $scope['receivers'];

    $db->beginTransaction();
    try {
        bakery_driver_route_mutex($db, array_merge([$fromDriverId], $scope['receivers']));
        if (($done = $alreadyApplied()) !== null) {
            $db->rollBack();
            return $done;
        }

        $build = bakery_route_split_build($db, $fromDriverId, $date, $options, true);
        if (!hash_equals($build['signature'], (string)$signature)) {
            throw new RuntimeException(bakery_driver_route_changed_message());
        }
        $summary = bakery_route_split_summary($db, $build);

        // Two phases for the one-position-per-driver key: park every row of
        // the routes involved, then number each final route from 1.
        $involved = array_merge([$build['from_driver_id']], $build['receivers']);
        $placeholders = implode(',', array_fill(0, count($involved), '?'));
        $db->prepare(
            "UPDATE daily_order_assignments SET route_order = -id
             WHERE delivery_date = ? AND driver_id IN ($placeholders)"
        )->execute(array_merge([$build['date']], $involved));

        // A moved stop that failed earlier gets a fresh pending row for its
        // second try (the failed row is the failure on record), the same as a
        // single Move. Nothing else changes status.
        $retryInsert = $db->prepare(
            "INSERT INTO daily_order_assignments (
                daily_order_id, driver_id, delivery_date, route_order,
                scheduled_delivery_time, delivery_status, notes
             )
             SELECT daily_order_id, ?, delivery_date, ?, scheduled_delivery_time, 'pending', notes
             FROM daily_order_assignments WHERE id = ?"
        );
        $retryDelete = $db->prepare('DELETE FROM daily_order_assignments WHERE id = ?');
        foreach ($build['routes_after'] as $driverId => $stops) {
            foreach ($stops as $index => $stop) {
                $orderId = (int)$stop['daily_order_id'];
                if (($build['placed'][$orderId] ?? 0) === (int)$driverId && (string)$stop['delivery_status'] === 'failed') {
                    $retryInsert->execute([(int)$driverId, -1000000 - (int)$stop['assignment_id'], (int)$stop['assignment_id']]);
                    $newId = (int)$db->lastInsertId();
                    $retryDelete->execute([(int)$stop['assignment_id']]);
                    $build['routes_after'][$driverId][$index]['assignment_id'] = $newId;
                    $build['routes_after'][$driverId][$index]['delivery_status'] = 'pending';
                }
            }
        }
        $setStmt = $db->prepare('UPDATE daily_order_assignments SET driver_id = ?, route_order = ? WHERE id = ?');
        $legacyStmt = $db->prepare('UPDATE daily_orders SET driver_id = ? WHERE id = ?');
        $fromOrderById = [];
        foreach ($build['from_stops'] as $position => $stop) {
            $fromOrderById[(int)$stop['daily_order_id']] = (int)$stop['route_order'];
        }

        $logRows = [];
        $finalRoutes = [$build['from_driver_id'] => $build['from_after']] + $build['routes_after'];
        foreach ($finalRoutes as $driverId => $stops) {
            foreach (array_values($stops) as $index => $stop) {
                $setStmt->execute([(int)$driverId, $index + 1, (int)$stop['assignment_id']]);
                $orderId = (int)$stop['daily_order_id'];
                if (($build['placed'][$orderId] ?? 0) === (int)$driverId) {
                    $legacyStmt->execute([(int)$driverId, $orderId]);
                    bakery_dated_route_log_removal(
                        $db,
                        $build['date'],
                        (int)$stop['customer_id'],
                        $build['from_driver_id'],
                        $orderId,
                        'moved_to_other_driver',
                        'route_split_apply',
                        false
                    );
                    $logRows[] = [
                        'assignment_id' => (int)$stop['assignment_id'],
                        'daily_order_id' => $orderId,
                        'customer_id' => (int)$stop['customer_id'],
                        'from_driver_id' => $build['from_driver_id'],
                        'to_driver_id' => (int)$driverId,
                        'from_route_order' => $fromOrderById[$orderId] ?? null,
                        'to_route_order' => $index + 1,
                    ];
                }
            }
        }
        if ($ready) {
            bakery_route_change_set_log($db, $changeSet, $build['date'], $logRows, 'driver_out_split');
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_DRIVER_ROUTE_ASSIGNED')) {
        bakery_record_operational_event(
            $db,
            BAKERY_OP_DRIVER_ROUTE_ASSIGNED,
            'Spread ' . count($logRows) . ' stops from ' . $build['from_name'] . ' to other drivers on '
                . date('M j, Y', strtotime($build['date'])),
            [
                'operational_date' => $build['date'],
                'driver_id' => $build['from_driver_id'],
                'metadata' => [
                    'source' => 'driver_out_split',
                    'change_set' => $changeSet,
                    'moves' => array_map(static fn(array $r): array => [
                        'daily_order_id' => $r['daily_order_id'],
                        'to_driver_id' => $r['to_driver_id'],
                    ], $logRows),
                ],
            ]
        );
    }

    $summary['change_set'] = $ready ? $changeSet : null;
    $summary['undo_available'] = $ready;
    return $summary;
}

/**
 * @param list<array{assignment_id:int,daily_order_id:int,customer_id:int,from_driver_id:?int,to_driver_id:?int,from_route_order:?int,to_route_order:?int}> $rows
 */
function bakery_route_change_set_log(PDO $db, string $changeSet, string $date, array $rows, string $source): void
{
    if ($rows === [] || !bakery_route_stop_changes_ready($db)) {
        return;
    }
    $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    $stmt = $db->prepare(
        'INSERT INTO route_stop_changes
            (change_set, delivery_date, assignment_id, daily_order_id, customer_id,
             from_driver_id, to_driver_id, from_route_order, to_route_order, source, changed_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($rows as $row) {
        $stmt->execute([
            $changeSet,
            $date,
            (int)$row['assignment_id'],
            (int)$row['daily_order_id'],
            (int)$row['customer_id'],
            $row['from_driver_id'] ?? null,
            $row['to_driver_id'] ?? null,
            $row['from_route_order'] ?? null,
            $row['to_route_order'] ?? null,
            substr($source, 0, 40),
            $userId ?: null,
        ]);
    }
}

/** @return list<array<string,mixed>> */
function bakery_route_change_set_rows(PDO $db, string $changeSet): array
{
    if (!bakery_route_stop_changes_ready($db)) {
        return [];
    }
    $stmt = $db->prepare('SELECT * FROM route_stop_changes WHERE change_set = ? ORDER BY id');
    $stmt->execute([$changeSet]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Undo one action. A stop goes back to its old driver, at its old place,
 * only if it is still on the driver the action moved it to and is not
 * delivered or skipped. Rows are marked undone, never deleted.
 *
 * @return array{success:bool, restored:int, kept:list<array{daily_order_id:int,reason:string}>, already_undone:bool}
 */
function bakery_route_change_set_undo(PDO $db, string $changeSet): array
{
    bakery_require_role(['administrator', 'manager']);
    if (!bakery_route_stop_changes_ready($db)) {
        throw new RuntimeException(bakery_route_split_text(
            'driver_assignment.ui.undo_unavailable',
            [],
            'Undo is not available yet: the route history table is not installed.'
        ));
    }
    $changeSet = bakery_route_change_set_id($changeSet);
    // Same lock order as every route writer: learn the drivers first, take
    // the driver lock, then read the history rows and the routes under it.
    $peek = $db->prepare('SELECT from_driver_id, to_driver_id FROM route_stop_changes WHERE change_set = ?');
    $peek->execute([$changeSet]);
    $lockDrivers = [];
    foreach ($peek->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $lockDrivers[] = (int)$row['from_driver_id'];
        $lockDrivers[] = (int)$row['to_driver_id'];
    }
    if ($lockDrivers === []) {
        throw new RuntimeException(bakery_route_split_text('driver_assignment.ui.undo_nothing', [], 'Nothing to undo.'));
    }
    $db->beginTransaction();
    try {
        bakery_driver_route_mutex($db, $lockDrivers);
        $stmt = $db->prepare('SELECT * FROM route_stop_changes WHERE change_set = ? ORDER BY id FOR UPDATE');
        $stmt->execute([$changeSet]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $open = array_values(array_filter($rows, static fn(array $r): bool => $r['undone_at'] === null));
        if ($open === []) {
            $db->rollBack();
            return ['success' => true, 'restored' => 0, 'kept' => [], 'already_undone' => true];
        }
        $date = (string)$open[0]['delivery_date'];
        $drivers = [];
        foreach ($open as $row) {
            $drivers[] = (int)$row['from_driver_id'];
            $drivers[] = (int)$row['to_driver_id'];
        }
        $stopsByDriver = bakery_route_driver_stops($db, $drivers, $date, true);
        $current = [];
        foreach ($stopsByDriver as $driverId => $stops) {
            foreach ($stops as $stop) {
                $current[(int)$stop['assignment_id']] = $stop;
            }
        }

        // A later action that is still in force placed the stop after this
        // one: undoing this one must not reverse it.
        $laterStmt = $db->prepare(
            'SELECT COUNT(*) FROM route_stop_changes
             WHERE daily_order_id = ? AND delivery_date = ? AND id > ? AND undone_at IS NULL AND change_set <> ?
             FOR UPDATE'
        );
        $kept = [];
        $back = [];
        foreach ($open as $row) {
            $laterStmt->execute([(int)$row['daily_order_id'], $date, (int)$row['id'], $changeSet]);
            if ((int)$laterStmt->fetchColumn() > 0) {
                $kept[] = ['daily_order_id' => (int)$row['daily_order_id'], 'reason' => 'moved_since'];
                continue;
            }
            $assignmentId = (int)$row['assignment_id'];
            $stop = $current[$assignmentId] ?? null;
            $fromDriver = (int)$row['from_driver_id'];
            if ($stop === null || (int)$stop['driver_id'] !== (int)$row['to_driver_id']) {
                $kept[] = ['daily_order_id' => (int)$row['daily_order_id'], 'reason' => 'moved_since'];
                continue;
            }
            if (bakery_route_stop_is_locked($stop)) {
                $kept[] = ['daily_order_id' => (int)$row['daily_order_id'], 'reason' => 'status_' . $stop['delivery_status']];
                continue;
            }
            $fromRow = bakery_get_driver_by_id($db, $fromDriver);
            if (!$fromRow || (int)($fromRow['archived'] ?? 0) === 1) {
                $kept[] = ['daily_order_id' => (int)$row['daily_order_id'], 'reason' => 'driver_archived'];
                continue;
            }
            $back[] = $row + ['stop' => $stop];
        }

        if ($back !== []) {
            // Rebuild each affected route: take the stops out, put each back
            // at its old number on its old driver (clamped, after any
            // delivered or skipped stop at the front).
            $routes = $stopsByDriver;
            $backIds = array_fill_keys(array_map(static fn(array $r): int => (int)$r['assignment_id'], $back), true);
            foreach ($routes as $driverId => $stops) {
                $routes[$driverId] = array_values(array_filter($stops, static fn(array $s): bool => !isset($backIds[(int)$s['assignment_id']])));
            }
            usort($back, static fn(array $a, array $b): int => [(int)$a['from_route_order'], (int)$a['id']] <=> [(int)$b['from_route_order'], (int)$b['id']]);
            foreach ($back as $row) {
                $driverId = (int)$row['from_driver_id'];
                $route = $routes[$driverId] ?? [];
                $firstOpen = 0;
                foreach ($route as $index => $existing) {
                    if (bakery_route_stop_is_locked($existing)) {
                        $firstOpen = $index + 1;
                    }
                }
                $at = max($firstOpen, min(count($route), max(0, (int)$row['from_route_order'] - 1)));
                array_splice($route, $at, 0, [$row['stop']]);
                $routes[$driverId] = $route;
            }
            $involved = array_keys($routes);
            $placeholders = implode(',', array_fill(0, count($involved), '?'));
            $db->prepare(
                "UPDATE daily_order_assignments SET route_order = -id
                 WHERE delivery_date = ? AND driver_id IN ($placeholders)"
            )->execute(array_merge([$date], $involved));
            $setStmt = $db->prepare('UPDATE daily_order_assignments SET driver_id = ?, route_order = ? WHERE id = ?');
            $legacyStmt = $db->prepare('UPDATE daily_orders SET driver_id = ? WHERE id = ?');
            foreach ($routes as $driverId => $stops) {
                foreach (array_values($stops) as $index => $stop) {
                    $setStmt->execute([(int)$driverId, $index + 1, (int)$stop['assignment_id']]);
                }
            }
            $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
            $markStmt = $db->prepare('UPDATE route_stop_changes SET undone_at = CURRENT_TIMESTAMP, undone_by_user_id = ? WHERE id = ?');
            foreach ($back as $row) {
                $legacyStmt->execute([(int)$row['from_driver_id'], (int)$row['daily_order_id']]);
                $markStmt->execute([$userId ?: null, (int)$row['id']]);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    if ($back !== [] && function_exists('bakery_record_operational_event') && defined('BAKERY_OP_DRIVER_ROUTE_ASSIGNED')) {
        bakery_record_operational_event(
            $db,
            BAKERY_OP_DRIVER_ROUTE_ASSIGNED,
            'Undid a route change: ' . count($back) . ' stop' . (count($back) === 1 ? '' : 's') . ' back on their drivers',
            [
                'operational_date' => $date,
                'metadata' => ['source' => 'route_change_undo', 'change_set' => $changeSet, 'kept' => count($kept)],
            ]
        );
    }

    return ['success' => true, 'restored' => count($back), 'kept' => $kept, 'already_undone' => false];
}
