<?php
/**
 * Driver Assignment action handlers — pure functions for page and API dispatch.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/route_load.php';
require_once __DIR__ . '/driver_assignments.php';
require_once __DIR__ . '/common_functions.php';
require_once __DIR__ . '/route_stop_changes.php';

function bakery_driver_assignment_action_assign_orders(PDO $db, array $input, ?array $user = null): array
{
    $driverId = (int)($input['driver_id'] ?? 0);
    $deliveryDate = (string)($input['delivery_date'] ?? '');
    $assignments = json_decode($input['assignments'] ?? '[]', true);
    // replace = full route rewrite (edit modal)
    // reorder = change visit order without dropping omitted stops (optimize)
    // append = add selected orders without clearing existing ones
    $mode = strtolower(trim((string)($input['mode'] ?? 'replace')));
    if (!in_array($mode, ['replace', 'append', 'reorder'], true)) {
        $mode = 'replace';
    }

    if (!is_array($assignments)) {
        throw new Exception('Invalid assignments');
    }

    $options = [];
    if (!empty($input['expect_unassigned'])) {
        $options['expect_unassigned'] = true;
    }
    if (isset($input['seen_order_ids'])) {
        $seen = json_decode((string)$input['seen_order_ids'], true);
        if (is_array($seen)) {
            $options['seen_order_ids'] = array_values(array_map('intval', $seen));
        }
    }

    $result = bakery_driver_assign_orders($db, $driverId, $deliveryDate, $assignments, $mode, $options);
    $stale = $result['stale_order_ids'] ?? [];

    return [
        'stale_order_ids' => $stale,
        'warning' => $stale !== [] ? bakery_driver_route_changed_message() : '',
        'success' => true,
        'message' => $result['mode'] === 'append'
            ? ($result['stop_count'] > 0
                ? $result['stop_count'] . ' stop' . ($result['stop_count'] === 1 ? '' : 's') . ' added to ' . $result['driver_name']
                : 'Those stops are already on ' . $result['driver_name'] . '\'s route')
            : ($result['mode'] === 'reorder'
                ? 'Route order saved for ' . $result['driver_name']
                : ($result['stop_count'] > 0
                    ? 'Route saved for ' . $result['driver_name']
                    : 'Route cleared for ' . $result['driver_name'])),
        'mode' => $result['mode'],
        'stop_count' => $result['stop_count'],
    ];
}

function bakery_driver_assignment_action_get_optimized_route(PDO $db, array $input, ?array $user = null): array
{
    $driverId = (int)$input['driver_id'];
    $deliveryDate = $input['delivery_date'];

    $stmt = $db->prepare("
        SELECT 
            do.id as daily_order_id,
            do.customer_id,
            c.name as customer_name,
            c.address,
            c.deliver_by,
            c.deliver_after,
            COALESCE(c.delivery_time, 20) as delivery_time,
            c.latitude,
            c.longitude,
            doa.route_order
        FROM daily_orders do
        JOIN customers c ON do.customer_id = c.id
        " . bakery_sfb_ops_origin_clause('c', $db) . "
        JOIN daily_order_assignments doa ON doa.daily_order_id = do.id
            AND doa.delivery_date = do.order_date
        WHERE do.order_date = ?
          AND doa.driver_id = ?
          AND doa.delivery_date = ?
        ORDER BY doa.route_order, do.id
    ");
    $stmt->execute([$deliveryDate, $driverId, $deliveryDate]);
    $orders = bakery_route_suggest_deliver_by_order($stmt->fetchAll());

    return ['success' => true, 'orders' => $orders, 'suggested' => true];
}

function bakery_driver_assignment_action_update_delivery_time(PDO $db, array $input, ?array $user = null): array
{
    $customerId = (int)$input['customer_id'];
    $deliveryTime = (int)$input['delivery_time'];

    if ($deliveryTime >= 1 && $deliveryTime <= 120) {
        $stmt = $db->prepare('UPDATE customers SET delivery_time = ? WHERE id = ?');
        $success = $stmt->execute([$deliveryTime, $customerId]);

        return ['success' => $success];
    }

    return ['success' => false, 'error' => 'Invalid delivery time'];
}

function bakery_driver_assignment_action_remove_assignment(PDO $db, array $input, ?array $user = null): array
{
    $dailyOrderId = (int)($input['daily_order_id'] ?? 0);
    $driverId = (int)($input['driver_id'] ?? 0);
    $deliveryDate = (string)($input['delivery_date'] ?? '');

    bakery_driver_remove_assignment($db, $dailyOrderId, $driverId, $deliveryDate);

    return ['success' => true, 'message' => 'Stop unassigned; the dated order and quantities were kept'];
}

function bakery_driver_assignment_action_transfer_assignments(PDO $db, array $input, ?array $user = null): array
{
    $toDriverId = (int)$input['to_driver_id'];
    $deliveryDate = $input['delivery_date'];
    $fromDriverId = isset($input['from_driver_id']) && $input['from_driver_id'] !== ''
        ? (int)$input['from_driver_id']
        : null;
    $dailyOrderIds = json_decode($input['daily_order_ids'] ?? '[]', true);
    if (!is_array($dailyOrderIds)) {
        throw new Exception('Invalid daily_order_ids');
    }

    // expected_from: {daily_order_id: driver_id} as the screen showed it.
    // A stop that has since moved to someone else is left alone.
    $expectedFrom = [];
    if (isset($input['expected_from'])) {
        $decoded = json_decode((string)$input['expected_from'], true);
        if (is_array($decoded)) {
            $expectedFrom = $decoded;
        }
    }

    $result = bakery_driver_transfer_assignments(
        $db,
        $dailyOrderIds,
        $toDriverId,
        $deliveryDate,
        $fromDriverId,
        false,
        $expectedFrom,
        bakery_route_change_set_id((string)($input['change_set'] ?? ''))
    );

    $message = $result['transferred_count'] . ' stop'
        . ($result['transferred_count'] === 1 ? '' : 's')
        . ' moved to ' . $result['to_driver_name'];
    if (!empty($result['skipped'])) {
        $message .= ' (' . count($result['skipped']) . ' skipped)';
    }

    return [
        'success' => true,
        'message' => $message,
        'transferred_count' => $result['transferred_count'],
        'skipped' => $result['skipped'],
        'skipped_text' => bakery_driver_assignment_skipped_text($db, $result['skipped']),
        'empty_order_ids' => $result['empty_order_ids'] ?? [],
        'empty_text' => bakery_driver_assignment_empty_text($db, $result['empty_order_ids'] ?? []),
        'change_set' => $result['change_set'] ?? null,
        'already_applied' => !empty($result['already_applied']),
    ];
}

function bakery_driver_assignment_action_save_as_standing_route(PDO $db, array $input, ?array $user = null): array
{
    $deliveryDate = bakery_driver_validate_delivery_date((string)($input['delivery_date'] ?? ''));
    $dayOfWeek = bakery_standing_day_from_date($deliveryDate);
    $stmt = $db->prepare("
        SELECT doa.driver_id, do.customer_id, doa.route_order, doa.daily_order_id
        FROM daily_order_assignments doa
        JOIN daily_orders do ON do.id = doa.daily_order_id
        WHERE doa.delivery_date = ? AND do.order_date = ?
          AND COALESCE(doa.delivery_status, 'pending') <> 'cancelled'
        ORDER BY doa.driver_id, doa.route_order, do.customer_id
    ");
    $stmt->execute([$deliveryDate, $deliveryDate]);
    $currentRoute = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($currentRoute === []) {
        throw new RuntimeException('There are no dated route assignments to save for this day.');
    }

    require_once __DIR__ . '/standing_route_analysis.php';

    $daySql = $dayOfWeek === 7 ? 'day_of_week IN (0, 7)' : 'day_of_week = ?';
    $dayParams = $dayOfWeek === 7 ? [] : [$dayOfWeek];
    $keptStmt = $db->prepare(
        "SELECT driver_id, customer_id, route_order
         FROM standing_routes
         WHERE $daySql
         ORDER BY driver_id, COALESCE(route_order, 2147483647), customer_id"
    );
    $keptStmt->execute($dayParams);
    $standingBefore = $keptStmt->fetchAll(PDO::FETCH_ASSOC);

    $todayCustomers = [];
    $todayByDriver = [];
    foreach ($currentRoute as $stop) {
        $customerId = (int)$stop['customer_id'];
        $driverId = (int)$stop['driver_id'];
        $todayCustomers[$customerId] = true;
        $todayByDriver[$driverId][] = $customerId;
    }

    // A store with no usual route on this weekday is a one-time stop today.
    // Saving the day as usual must not make it a weekly delivery (and a
    // weekly bake). The manager makes one regular on purpose with Add stop.
    $usualCustomers = [];
    foreach ($standingBefore as $row) {
        $usualCustomers[(int)$row['customer_id']] = true;
    }
    $oneOffOrderIds = [];

    $keptByDriver = [];
    foreach ($standingBefore as $row) {
        $customerId = (int)$row['customer_id'];
        if (isset($todayCustomers[$customerId])) {
            continue;
        }
        $keptByDriver[(int)$row['driver_id']][] = $customerId;
    }

    $savedCount = 0;
    $skippedCount = 0;
    $db->beginTransaction();
    try {
        foreach ($currentRoute as $stop) {
            $customerId = (int)$stop['customer_id'];
            $driverId = (int)$stop['driver_id'];
            $driverRow = bakery_get_driver_by_id($db, $driverId);
            $archived = is_array($driverRow) && (int)($driverRow['archived'] ?? 0) === 1;
            $allowed = !function_exists('bakery_sfb_ops_customer_allowed')
                || bakery_sfb_ops_customer_allowed($db, $customerId);
            $oneOff = !isset($usualCustomers[$customerId]);
            if ($oneOff && $allowed && !$archived) {
                $oneOffOrderIds[] = (int)$stop['daily_order_id'];
            }
            if ($archived || !$allowed || $oneOff) {
                if (!$oneOff) {
                    $skippedCount++;
                }
                if (isset($todayByDriver[$driverId])) {
                    $todayByDriver[$driverId] = array_values(array_filter(
                        $todayByDriver[$driverId],
                        static fn(int $id): bool => $id !== $customerId
                    ));
                }
                continue;
            }
            bakery_standing_route_save($db, $customerId, $driverId, $dayOfWeek);
            $savedCount++;
        }

        $afterStmt = $db->prepare(
            "SELECT driver_id, customer_id
             FROM standing_routes
             WHERE $daySql"
        );
        $afterStmt->execute($dayParams);
        $standingAfter = [];
        foreach ($afterStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $standingAfter[(int)$row['driver_id']][] = (int)$row['customer_id'];
        }

        $orderDrivers = array_unique(array_merge(array_keys($todayByDriver), array_keys($keptByDriver), array_keys($standingAfter)));
        foreach ($orderDrivers as $driverId) {
            $driverId = (int)$driverId;
            if ($driverId <= 0) {
                continue;
            }
            $currentIds = $standingAfter[$driverId] ?? [];
            if ($currentIds === []) {
                continue;
            }
            $saveIds = [];
            foreach ($todayByDriver[$driverId] ?? [] as $customerId) {
                if (in_array((int)$customerId, $currentIds, true) && !in_array((int)$customerId, $saveIds, true)) {
                    $saveIds[] = (int)$customerId;
                }
            }
            foreach ($keptByDriver[$driverId] ?? [] as $customerId) {
                if (in_array((int)$customerId, $currentIds, true) && !in_array((int)$customerId, $saveIds, true)) {
                    $saveIds[] = (int)$customerId;
                }
            }
            foreach ($currentIds as $customerId) {
                if (!in_array($customerId, $saveIds, true)) {
                    $saveIds[] = $customerId;
                }
            }
            bakery_standing_route_save_order($db, $driverId, $dayOfWeek, $saveIds);
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    $keptCount = $skippedCount;
    foreach ($keptByDriver as $ids) {
        $keptCount += count($ids);
    }
    $dayName = bakery_driver_assignment_day_name($deliveryDate);
    $doneFallback = (function_exists('bakery_locale') && bakery_locale() === 'es')
        ? 'Se guardaron ' . $savedCount . ' paradas como la ruta habitual del ' . $dayName . '. Se conservaron ' . $keptCount . ' tiendas.'
        : 'Saved ' . $savedCount . ' stops as the usual ' . $dayName . ' route. Kept ' . $keptCount . ' stores.';

    $message = bakery_route_load_text(
        'driver_assignment.ui.save_weekday_done',
        [
            'count' => (string)$savedCount,
            'day' => $dayName,
            'kept' => (string)$keptCount,
        ],
        $doneFallback
    );
    $oneOffNames = array_values(bakery_driver_assignment_order_names($db, $oneOffOrderIds));
    if ($oneOffNames !== []) {
        $message .= ' ' . bakery_route_load_text(
            'driver_assignment.ui.save_weekday_one_offs',
            ['stores' => implode(', ', $oneOffNames), 'day' => $dayName],
            'One-time stops stayed one-time: ' . implode(', ', $oneOffNames)
                . '. To deliver one every ' . $dayName . ', use Add stop and choose every week.'
        );
    }

    return [
        'success' => true,
        'message' => $message,
        'saved_count' => $savedCount,
        'kept_count' => $keptCount,
        'one_off_names' => $oneOffNames,
    ];
}

function bakery_driver_assignment_day_name(string $deliveryDate): string
{
    $dayOfWeek = bakery_standing_day_from_date($deliveryDate);
    $names = function_exists('bakery_day_names') ? bakery_day_names(false) : [];
    $dayName = (string)($names[$dayOfWeek] ?? date('l', strtotime($deliveryDate)));
    if (function_exists('bakery_locale') && bakery_locale() === 'es') {
        $dayName = function_exists('mb_strtolower') ? mb_strtolower($dayName, 'UTF-8') : strtolower($dayName);
    }
    return $dayName;
}

function bakery_driver_assignment_action_sync_driver_route(PDO $db, array $input, ?array $user = null): array
{
    $driverId = (int)$input['driver_id'];
    $deliveryDate = $input['delivery_date'];
    $driverRow = bakery_get_driver_by_id($db, $driverId);
    if (!$driverRow) {
        throw new Exception("Driver ID $driverId does not exist in the drivers table");
    }
    if ((int)($driverRow['archived'] ?? 0) === 1) {
        throw new Exception('Cannot modify routes for an archived driver. Restore the driver first.');
    }

    $dayOfWeek = date('N', strtotime($deliveryDate));
    $stmt = $db->prepare(" 
        SELECT sr.customer_id, c.name AS customer_name, sr.route_order
        FROM standing_routes sr
        JOIN customers c ON c.id = sr.customer_id
        " . bakery_sfb_ops_origin_clause('c', $db) . "
        WHERE sr.driver_id = ?
          AND CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END = ?
        ORDER BY COALESCE(sr.route_order, 2147483647), c.name
    ");
    $stmt->execute([$driverId, $dayOfWeek]);
    $routeStops = $stmt->fetchAll();
    if (empty($routeStops)) {
        throw new Exception('This driver has no standing-route stops for ' . date('l', strtotime($deliveryDate)) . '.');
    }

    $restoreLabels = [];
    $missingStops = [];
    foreach (bakery_route_missing_standing_by_driver($db, $deliveryDate) as $group) {
        if ((int)$group['driver_id'] === $driverId) {
            $restoreLabels = $group['labels'];
            $missingStops = $group['stops'];
            break;
        }
    }

    if ($missingStops === []) {
        return [
            'success' => true,
            'message' => bakery_t('driver_assignment.restore_done_none', [
                'driver' => (string)$driverRow['name'],
            ]),
            'stores' => [],
        ];
    }

    $assignments = [];
    foreach ($missingStops as $stop) {
        $customerId = (int)($stop['customer_id'] ?? 0);
        if ($customerId <= 0) {
            continue;
        }
        bakery_generate_daily_orders_from_standing($db, $deliveryDate, [
            'overwrite_changed' => false,
            'record_event' => false,
            'assign_routes' => false,
            'only_customer_id' => $customerId,
        ]);
        $dailyOrderId = bakery_daily_order_find_or_create($db, $customerId, $deliveryDate);
        $assignments[] = [
            'daily_order_id' => $dailyOrderId,
            'route_order' => (int)($stop['route_order'] ?? 0),
        ];
    }

    bakery_driver_assign_orders($db, $driverId, $deliveryDate, $assignments, 'append');

    $message = bakery_route_restore_done_message($restoreLabels, (string)$driverRow['name']);

    return [
        'success' => true,
        'message' => $message,
        'stores' => $restoreLabels,
    ];
}

function bakery_driver_assignment_action_create_orders_and_assign(PDO $db, array $input, ?array $user = null): array
{
    $deliveryDate = $input['delivery_date'];
    $result = bakery_driver_assign_from_standing_routes($db, $deliveryDate);
    $message = bakery_t('driver_assignment.build_success', [
        'count' => $result['stop_count'],
        'date' => date('l, F j, Y', strtotime($deliveryDate)),
    ]);
    $kept = array_values(bakery_driver_assignment_order_names($db, $result['kept_by_hand_order_ids'] ?? []));
    if ($kept !== []) {
        $message .= ' ' . bakery_route_load_text(
            'driver_assignment.ui.build_kept_by_hand',
            ['stores' => implode(', ', $kept)],
            'Kept where you moved them: :stores.'
        );
    }

    return [
        'success' => true,
        'message' => $message,
        'kept_by_hand' => $kept,
        'assignments' => $result['assignments'],
        'demand' => $result['demand'],
    ];
}

function bakery_driver_assignment_action_save_standing_route(PDO $db, array $input, ?array $user = null): array
{
    $customerId = (int)$input['customer_id'];
    $dayOfWeek = bakery_normalize_standing_day((int)$input['day_of_week']);
    $driverId = (int)$input['driver_id'];

    if ($customerId <= 0) {
        throw new Exception('Invalid customer ID');
    }
    if ($dayOfWeek < 1 || $dayOfWeek > 7) {
        throw new Exception('Invalid day of week');
    }

    if ($driverId > 0) {
        $driverRow = bakery_get_driver_by_id($db, $driverId);
        if (!$driverRow) {
            throw new Exception('Invalid driver selected');
        }
        if ((int)($driverRow['archived'] ?? 0) === 1) {
            throw new Exception('Cannot assign an archived driver to a standing route');
        }
    }

    // The one writer for a store's standing driver per weekday: it keeps the stop's
    // place for the same driver, puts it at the end of a new driver's route, and
    // starts a new route day from the store's regular order.
    require_once __DIR__ . '/standing_route_analysis.php';
    bakery_standing_route_save($db, $customerId, max(0, $driverId), $dayOfWeek);

    return ['success' => true];
}

function bakery_driver_assignment_action_add_customer_to_route(PDO $db, array $input, ?array $user = null): array
{
    $customerId = (int)$input['customer_id'];
    $driverId = (int)$input['driver_id'];
    $deliveryDate = $input['delivery_date'] ?? '';
    // A customer added from the dated route is a one-time stop unless
    // the dispatcher explicitly chooses to make it recurring.
    $saveStandingRoute = ($input['save_standing_route'] ?? '0') === '1';
    $applyPanDulce = $saveStandingRoute && ($input['apply_pan_dulce'] ?? '0') === '1';
    $standingOrderLines = json_decode($input['standing_order_lines'] ?? '[]', true);
    if (!is_array($standingOrderLines)) {
        $standingOrderLines = [];
    }
    if (!$saveStandingRoute) {
        $standingOrderLines = [];
    }
    $options = [];
    if ((string)($input['restore_standing'] ?? '0') === '1') {
        $options['restore_standing'] = true;
    }
    if ((string)($input['keep_empty'] ?? '0') === '1') {
        $options['keep_empty'] = true;
    }

    $result = bakery_driver_add_customer_to_route(
        $db,
        $customerId,
        $driverId,
        $deliveryDate,
        $saveStandingRoute,
        $standingOrderLines,
        $applyPanDulce,
        $options
    );
    if (!empty($result['needs_restore'])) {
        return [
            'success' => false,
            'needs_restore' => true,
            'message' => $result['message'],
            'daily_order_id' => $result['daily_order_id'],
            'customer_name' => $result['customer_name'] ?? '',
        ];
    }

    return [
        'success' => true,
        'message' => $result['message'],
        'daily_order_id' => $result['daily_order_id'],
    ];
}

function bakery_driver_assignment_action_remove_daily_order(PDO $db, array $input, ?array $user = null): array
{
    $dailyOrderId = (int)$input['daily_order_id'];
    $deliveryDate = $input['delivery_date'] ?? '';
    $confirmed = ($input['confirm_delivered'] ?? '0') === '1';
    $result = bakery_remove_empty_dated_order($db, $dailyOrderId, $deliveryDate, $confirmed);
    if ($result['requires_confirmation']) {
        return [
            'success' => false,
            'requires_delivered_confirmation' => true,
            'status' => $result['status'],
        ];
    }

    return ['success' => true, 'message' => $result['message']];
}

/**
 * Goods pieces for dated orders, plus open special-order units. Credit lines do not count.
 *
 * @param list<int> $orderIds
 * @return array<int,int> daily_order_id => pieces
 */
function bakery_driver_assignment_goods_pieces(PDO $db, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn(int $id): bool => $id > 0)));
    $pieces = [];
    foreach ($orderIds as $orderId) {
        $pieces[$orderId] = 0;
    }
    if ($orderIds === [] || !table_exists($db, 'daily_order_items')) {
        return $pieces;
    }
    require_once __DIR__ . '/order_goods.php';
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $stmt = $db->prepare(
        "SELECT daily_order_id, COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END), 0) AS pieces
         FROM daily_order_items
         WHERE daily_order_id IN ($placeholders)" . bakery_order_goods_only_sql($db) . '
         GROUP BY daily_order_id'
    );
    $stmt->execute($orderIds);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $pieces[(int)$row['daily_order_id']] = (int)$row['pieces'];
    }
    $specialPath = __DIR__ . '/special_orders.php';
    if (is_file($specialPath)) {
        require_once $specialPath;
    }
    if (function_exists('bakery_special_orders_ready') && bakery_special_orders_ready($db)) {
        $special = $db->prepare(
            "SELECT so.daily_order_id, COALESCE(SUM(sol.quantity), 0) AS units
             FROM special_orders so
             JOIN special_order_lines sol ON sol.special_order_id = so.id
             WHERE so.daily_order_id IN ($placeholders) AND so.status = 'open' AND sol.quantity > 0
             GROUP BY so.daily_order_id"
        );
        $special->execute($orderIds);
        foreach ($special->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $orderId = (int)$row['daily_order_id'];
            $pieces[$orderId] = ($pieces[$orderId] ?? 0) + (int)$row['units'];
        }
    }
    return $pieces;
}

/**
 * Why a dated order is not on a route, and which active driver to offer.
 *
 * @param list<array<string,mixed>> $unassignedOrders
 * @param array<int, list<array<string,mixed>>> $stopsByDriver
 * @return array{rows:list<array<string,mixed>>,hidden_zero:int}
 */
function bakery_driver_assignment_unrouted_board(
    PDO $db,
    string $deliveryDate,
    array $unassignedOrders,
    array $stopsByDriver
): array {
    $deliveryDate = bakery_driver_validate_delivery_date($deliveryDate);
    $dayOfWeek = bakery_standing_day_from_date($deliveryDate);
    $orderIds = [];
    foreach ($unassignedOrders as $order) {
        $orderIds[] = (int)($order['id'] ?? 0);
    }
    $piecesByOrder = bakery_driver_assignment_goods_pieces($db, $orderIds);

    $visible = [];
    $hiddenZero = 0;
    foreach ($unassignedOrders as $order) {
        $orderId = (int)($order['id'] ?? 0);
        $pieces = (int)($piecesByOrder[$orderId] ?? 0);
        if ($pieces <= 0) {
            $hiddenZero++;
            continue;
        }
        $order['pieces'] = $pieces;
        $visible[] = $order;
    }

    $activeDrivers = bakery_get_drivers($db);
    $activeById = [];
    foreach ($activeDrivers as $driver) {
        $activeById[(int)$driver['id']] = $driver;
    }

    $customerIds = [];
    foreach ($visible as $order) {
        $customerIds[] = (int)$order['customer_id'];
    }
    $customerIds = array_values(array_unique($customerIds));

    $standingToday = [];
    $standingAny = [];
    $archivedName = [];
    if ($customerIds !== []) {
        $placeholders = implode(',', array_fill(0, count($customerIds), '?'));
        $stand = $db->prepare(
            "SELECT sr.customer_id, sr.day_of_week, sr.driver_id, d.name AS driver_name, COALESCE(d.archived, 0) AS archived
             FROM standing_routes sr
             LEFT JOIN drivers d ON d.id = sr.driver_id
             WHERE sr.customer_id IN ($placeholders)"
        );
        $stand->execute($customerIds);
        foreach ($stand->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $customerId = (int)$row['customer_id'];
            $standingAny[$customerId] = true;
            $routeDay = bakery_normalize_standing_day((int)$row['day_of_week']);
            if ($routeDay !== $dayOfWeek) {
                continue;
            }
            $standingToday[$customerId] = [
                'driver_id' => (int)$row['driver_id'],
                'driver_name' => (string)($row['driver_name'] ?? ''),
                'archived' => (int)$row['archived'] === 1,
            ];
            if ((int)$row['archived'] === 1) {
                $archivedName[(int)$row['driver_id']] = (string)($row['driver_name'] ?? '');
            }
        }
    }

    $removedBy = [];
    if ($customerIds !== [] && table_exists($db, 'dated_route_removals')) {
        $placeholders = implode(',', array_fill(0, count($customerIds), '?'));
        $removed = $db->prepare(
            "SELECT r.customer_id, r.removed_by_user_id, u.display_name
             FROM dated_route_removals r
             LEFT JOIN users u ON u.id = r.removed_by_user_id
             WHERE r.delivery_date = ? AND r.customer_id IN ($placeholders)"
        );
        $removed->execute(array_merge([$deliveryDate], $customerIds));
        foreach ($removed->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $removedBy[(int)$row['customer_id']] = trim((string)($row['display_name'] ?? ''));
        }
    }

    $restored = [];
    if ($customerIds !== [] && table_exists($db, 'operational_events')) {
        $placeholders = implode(',', array_fill(0, count($customerIds), '?'));
        $events = $db->prepare(
            "SELECT DISTINCT customer_id
             FROM operational_events
             WHERE operational_date = ? AND event_type = 'standing_order_restored'
               AND customer_id IN ($placeholders)"
        );
        $events->execute(array_merge([$deliveryDate], $customerIds));
        foreach ($events->fetchAll(PDO::FETCH_COLUMN) as $customerId) {
            $restored[(int)$customerId] = true;
        }
    }

    $coords = [];
    if ($customerIds !== []) {
        $placeholders = implode(',', array_fill(0, count($customerIds), '?'));
        $coordStmt = $db->prepare("SELECT id, latitude, longitude FROM customers WHERE id IN ($placeholders)");
        $coordStmt->execute($customerIds);
        foreach ($coordStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $coords[(int)$row['id']] = $row;
        }
    }

    $model = bakery_route_load_model_maps($db);
    $limit = (int)($model['settings']['max_stops'] ?? 15);
    $GLOBALS['bakery_driver_assignment_route_model'] = $model;
    $routeStops = [];
    foreach ($stopsByDriver as $driverId => $stops) {
        $routeStops[(int)$driverId] = [];
        foreach ($stops as $stop) {
            $routeStops[(int)$driverId][] = [
                'customer_id' => (int)($stop['customer_id'] ?? 0),
                'latitude' => $stop['latitude'] ?? null,
                'longitude' => $stop['longitude'] ?? null,
                'daily_order_id' => (int)($stop['id'] ?? $stop['daily_order_id'] ?? 0),
            ];
        }
    }

    $rows = [];
    foreach ($visible as $order) {
        $customerId = (int)$order['customer_id'];
        $standing = $standingToday[$customerId] ?? null;
        $reasonKey = 'no_standing';
        $reasonParams = [];
        $datedArchived = !empty($order['dated_driver_archived']);
        if (array_key_exists($customerId, $removedBy)) {
            $reasonKey = 'removed_prep';
            $who = $removedBy[$customerId];
            $reasonParams = ['name' => $who !== '' ? $who : bakery_route_load_text('driver_assignment.ui.someone', [], 'someone')];
        } elseif ($datedArchived || (is_array($standing) && !empty($standing['archived']))) {
            $reasonKey = 'driver_archived';
            $reasonParams = ['name' => $datedArchived
                ? (string)($order['dated_driver_name'] ?? '')
                : (string)$standing['driver_name']];
        } elseif (isset($restored[$customerId])) {
            $reasonKey = 'skip_restored';
        } elseif (!is_array($standing) && empty($standingAny[$customerId])) {
            $reasonKey = 'new_store';
        } elseif (!is_array($standing)) {
            $reasonKey = 'no_standing';
        } else {
            $reasonKey = 'not_on_route';
        }

        $suggestId = 0;
        $suggestName = '';
        if (is_array($standing) && empty($standing['archived']) && isset($activeById[(int)$standing['driver_id']])) {
            $suggestId = (int)$standing['driver_id'];
            $suggestName = (string)$activeById[$suggestId]['name'];
        } else {
            $newStop = [
                'customer_id' => $customerId,
                'latitude' => $coords[$customerId]['latitude'] ?? ($order['latitude'] ?? null),
                'longitude' => $coords[$customerId]['longitude'] ?? ($order['longitude'] ?? null),
            ];
            $bestAdded = null;
            // Prefer drivers already working today (Delivery Manager's rule). Only
            // when no route exists yet for the day does every active driver count.
            $anyRouteToday = false;
            foreach ($activeById as $activeDriverId => $unused) {
                if (($routeStops[$activeDriverId] ?? []) !== []) {
                    $anyRouteToday = true;
                    break;
                }
            }
            foreach ($activeById as $driverId => $driver) {
                if ($anyRouteToday && ($routeStops[$driverId] ?? []) === []) {
                    continue;
                }
                $insert = bakery_route_load_cheapest_insert($model, $routeStops[$driverId] ?? [], $newStop);
                if ($bestAdded === null || $insert['added'] < $bestAdded || ($insert['added'] === $bestAdded && $driverId < $suggestId)) {
                    $bestAdded = $insert['added'];
                    $suggestId = (int)$driverId;
                    $suggestName = (string)$driver['name'];
                }
            }
        }

        $currentStops = $suggestId > 0 ? count($routeStops[$suggestId] ?? []) : 0;
        $nextStops = $currentStops + 1;
        $rows[] = [
            'order' => $order,
            'reason_key' => $reasonKey,
            'reason_params' => $reasonParams,
            'suggest_driver_id' => $suggestId,
            'suggest_driver_name' => $suggestName,
            'next_stops' => $nextStops,
            'limit' => $limit,
            'limit_label' => $limit > 0 ? ($nextStops . '/' . $limit) : (string)$nextStops,
        ];
    }

    return [
        'rows' => $rows,
        'hidden_zero' => $hiddenZero,
    ];
}

/**
 * Two cheapest stops to give away from each route over the stop limit.
 *
 * @param array<int, list<array<string,mixed>>> $stopsByDriver
 * @return array<int, list<array{customer_id:int,customer_name:string,daily_order_id:int,added:int,to_driver_id:int,to_driver_name:string}>>
 */
function bakery_driver_assignment_giveaway_advice(PDO $db, string $deliveryDate, array $stopsByDriver): array
{
    $deliveryDate = bakery_driver_validate_delivery_date($deliveryDate);
    $warnings = bakery_route_date_stop_limit_warnings($db, $deliveryDate);
    if ($warnings === []) {
        return [];
    }
    $limit = (int)(bakery_route_load_settings($db)['max_stops'] ?? 15);
    $activeDrivers = bakery_get_drivers($db);
    $activeById = [];
    foreach ($activeDrivers as $driver) {
        $activeById[(int)$driver['id']] = (string)$driver['name'];
    }
    $model = is_array($GLOBALS['bakery_driver_assignment_route_model'] ?? null)
        ? $GLOBALS['bakery_driver_assignment_route_model']
        : bakery_route_load_model_maps($db);
    $routeStops = [];
    foreach ($stopsByDriver as $driverId => $stops) {
        $routeStops[(int)$driverId] = [];
        foreach ($stops as $stop) {
            $routeStops[(int)$driverId][] = [
                'customer_id' => (int)($stop['customer_id'] ?? 0),
                'customer_name' => (string)($stop['customer_name'] ?? ''),
                'latitude' => $stop['latitude'] ?? null,
                'longitude' => $stop['longitude'] ?? null,
                'daily_order_id' => (int)($stop['id'] ?? $stop['daily_order_id'] ?? 0),
                'delivery_status' => (string)($stop['delivery_status'] ?? 'pending'),
            ];
        }
    }

    $advice = [];
    foreach ($routeStops as $driverId => $stops) {
        if ($limit < 1 || count($stops) <= $limit) {
            continue;
        }
        $scored = [];
        foreach ($stops as $index => $stop) {
            $status = (string)($stop['delivery_status'] ?? 'pending');
            if (in_array($status, ['delivered', 'in_transit'], true)) {
                continue;
            }
            $bestAdded = null;
            $bestDriver = 0;
            foreach ($activeById as $otherId => $otherName) {
                if ((int)$otherId === (int)$driverId) {
                    continue;
                }
                $insert = bakery_route_load_cheapest_insert($model, $routeStops[$otherId] ?? [], $stop);
                if ($bestAdded === null || $insert['added'] < $bestAdded) {
                    $bestAdded = $insert['added'];
                    $bestDriver = (int)$otherId;
                }
            }
            if ($bestDriver <= 0 || $bestAdded === null) {
                continue;
            }
            $scored[] = [
                'customer_id' => (int)$stop['customer_id'],
                'customer_name' => (string)$stop['customer_name'],
                'daily_order_id' => (int)$stop['daily_order_id'],
                'added' => (int)$bestAdded,
                'to_driver_id' => $bestDriver,
                'to_driver_name' => (string)$activeById[$bestDriver],
                'route_index' => $index,
            ];
        }
        usort($scored, static function (array $a, array $b): int {
            $added = $a['added'] <=> $b['added'];
            if ($added !== 0) {
                return $added;
            }
            return $a['customer_id'] <=> $b['customer_id'];
        });
        $advice[$driverId] = array_slice($scored, 0, 2);
    }
    return $advice;
}

/**
 * Append one unrouted order, then reorder that driver's remaining stops so the
 * new store sits at the cheapest insertion point.
 *
 * @return array{success:bool,message:string,stop_count:int,limit:int,limit_label:string,driver_name:string}
 */
function bakery_driver_assignment_action_assign_unrouted(PDO $db, array $input, ?array $user = null): array
{
    $driverId = (int)($input['driver_id'] ?? 0);
    $deliveryDate = bakery_driver_validate_delivery_date((string)($input['delivery_date'] ?? ''));
    $dailyOrderId = (int)($input['daily_order_id'] ?? 0);
    if ($driverId <= 0 || $dailyOrderId <= 0) {
        throw new RuntimeException('Pick a store and a driver.');
    }

    bakery_driver_assign_orders($db, $driverId, $deliveryDate, [
        ['daily_order_id' => $dailyOrderId, 'route_order' => 0],
    ], 'append', ['expect_unassigned' => true]);

    $stmt = $db->prepare(
        "SELECT doa.daily_order_id, do.customer_id, c.latitude, c.longitude, doa.delivery_status, doa.route_order
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         JOIN customers c ON c.id = do.customer_id
         WHERE doa.driver_id = ? AND doa.delivery_date = ?
           AND COALESCE(doa.delivery_status, 'pending') <> 'cancelled'
         ORDER BY doa.route_order, doa.id"
    );
    $stmt->execute([$driverId, $deliveryDate]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $newStop = null;
    $wholeRoute = [];
    $locked = ['delivered', 'in_transit', 'cancelled'];
    foreach ($rows as $row) {
        $stop = [
            'customer_id' => (int)$row['customer_id'],
            'latitude' => $row['latitude'],
            'longitude' => $row['longitude'],
            'daily_order_id' => (int)$row['daily_order_id'],
            'delivery_status' => (string)($row['delivery_status'] ?? 'pending'),
        ];
        if ((int)$row['daily_order_id'] === $dailyOrderId) {
            $newStop = $stop;
            continue;
        }
        $wholeRoute[] = $stop;
    }
    if ($newStop !== null) {
        $model = bakery_route_load_model_maps($db);
        $insert = bakery_route_load_cheapest_insert($model, $wholeRoute, $newStop);
        $ordered = $wholeRoute;
        array_splice($ordered, (int)$insert['index'], 0, [$newStop]);
        $movableIds = [];
        foreach ($ordered as $stop) {
            if (!in_array((string)$stop['delivery_status'], $locked, true)) {
                $movableIds[] = (int)$stop['daily_order_id'];
            }
        }
        if ($movableIds !== []) {
            try {
                bakery_driver_reorder_remaining_stops($db, $driverId, $deliveryDate, $movableIds);
            } catch (Throwable $reorderError) {
                error_log('driver assignment add reorder: ' . $reorderError->getMessage());
            }
        }
    }

    $driver = bakery_get_driver_by_id($db, $driverId);
    $driverName = (string)($driver['name'] ?? '');
    $storeName = '';
    $storeStmt = $db->prepare(
        'SELECT c.name FROM daily_orders do JOIN customers c ON c.id = do.customer_id WHERE do.id = ?'
    );
    $storeStmt->execute([$dailyOrderId]);
    $storeName = (string)$storeStmt->fetchColumn();
    $stopCount = bakery_driver_dated_stop_count($db, $driverId, $deliveryDate);
    $limit = (int)(bakery_route_load_settings($db)['max_stops'] ?? 15);

    return [
        'success' => true,
        'message' => bakery_route_load_text(
            'driver_assignment.ui.assigned_one',
            ['store' => $storeName, 'driver' => $driverName],
            'Put ' . $storeName . ' on ' . $driverName . '\'s route'
        ),
        'stop_count' => $stopCount,
        'limit' => $limit,
        'limit_label' => $limit > 0 ? ($stopCount . '/' . $limit) : (string)$stopCount,
        'driver_name' => $driverName,
    ];
}

/**
 * Store names for a list of dated orders, in the order given.
 *
 * @param list<int> $orderIds
 * @return array<int,string>
 */
function bakery_driver_assignment_order_names(PDO $db, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
    if ($orderIds === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $stmt = $db->prepare(
        "SELECT do.id, c.name FROM daily_orders do JOIN customers c ON c.id = do.customer_id WHERE do.id IN ($placeholders)"
    );
    $stmt->execute($orderIds);
    $names = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $names[(int)$row['id']] = (string)$row['name'];
    }
    $ordered = [];
    foreach ($orderIds as $id) {
        if (isset($names[$id])) {
            $ordered[$id] = $names[$id];
        }
    }
    return $ordered;
}

/**
 * One line saying which stops a move left alone and why.
 *
 * @param list<array{daily_order_id:int, reason:string}> $skipped
 */
function bakery_driver_assignment_skipped_text(PDO $db, array $skipped): string
{
    $kept = [];
    foreach ($skipped as $row) {
        $reason = (string)($row['reason'] ?? '');
        if ($reason === 'already_on_target_driver') {
            continue;
        }
        $kept[] = (int)($row['daily_order_id'] ?? 0);
    }
    if ($kept === []) {
        return '';
    }
    $names = implode(', ', bakery_driver_assignment_order_names($db, $kept));
    return bakery_route_load_text(
        'driver_assignment.ui.move_kept',
        ['stores' => $names],
        'Not moved: ' . $names . '. They are delivered, skipped, or were moved on another screen.'
    );
}

/**
 * One line naming moved stops that have nothing on them today.
 *
 * @param list<int> $orderIds
 */
function bakery_driver_assignment_empty_text(PDO $db, array $orderIds): string
{
    if ($orderIds === []) {
        return '';
    }
    $names = implode(', ', bakery_driver_assignment_order_names($db, $orderIds));
    return bakery_route_load_text(
        'driver_assignment.ui.move_empty',
        ['stores' => $names],
        $names . ': nothing ordered for this day. Moving the stop did not add bread; change the order in Daily Orders if they need some.'
    );
}

/**
 * Options shared by the split preview and apply: receivers, only, overrides.
 *
 * @return array{receivers:list<int>, only:?list<int>, overrides:array<int,int>}
 */
function bakery_driver_assignment_split_options(array $input): array
{
    $decode = static function ($raw) {
        if (is_array($raw)) {
            return $raw;
        }
        $value = json_decode((string)$raw, true);
        return is_array($value) ? $value : null;
    };
    $receivers = $decode($input['receivers'] ?? '[]') ?? [];
    $only = $decode($input['only'] ?? 'null');
    $overrides = $decode($input['overrides'] ?? '{}') ?? [];
    return [
        'receivers' => array_values(array_map('intval', $receivers)),
        'only' => is_array($only) ? array_values(array_map('intval', $only)) : null,
        'overrides' => array_map('intval', $overrides),
    ];
}

function bakery_driver_assignment_action_split_plan(PDO $db, array $input, ?array $user = null): array
{
    return bakery_route_split_plan(
        $db,
        (int)($input['from_driver_id'] ?? 0),
        (string)($input['delivery_date'] ?? ''),
        bakery_driver_assignment_split_options($input)
    );
}

function bakery_driver_assignment_action_split_apply(PDO $db, array $input, ?array $user = null): array
{
    $result = bakery_route_split_apply(
        $db,
        (int)($input['from_driver_id'] ?? 0),
        (string)($input['delivery_date'] ?? ''),
        bakery_driver_assignment_split_options($input),
        (string)($input['signature'] ?? ''),
        (string)($input['change_set'] ?? '')
    );
    $count = (int)($result['moved_stops'] ?? 0);
    $result['message'] = $count === 1
        ? bakery_route_load_text('driver_assignment.ui.split_done_one', [], '1 stop moved.')
        : bakery_route_load_text('driver_assignment.ui.split_done', ['count' => (string)$count], ':count stops moved.');
    return $result;
}

function bakery_driver_assignment_action_undo_change_set(PDO $db, array $input, ?array $user = null): array
{
    $result = bakery_route_change_set_undo($db, (string)($input['change_set'] ?? ''));
    $keptIds = array_map(static fn(array $row): int => (int)$row['daily_order_id'], $result['kept']);
    $result['message'] = $result['already_undone']
        ? bakery_route_load_text('driver_assignment.ui.undo_already', [], 'That change was already undone.')
        : ((int)$result['restored'] === 1
            ? bakery_route_load_text('driver_assignment.ui.undo_done_one', [], '1 stop is back where it was.')
            : bakery_route_load_text(
                'driver_assignment.ui.undo_done',
                ['count' => (string)$result['restored']],
                ':count stops are back where they were.'
            ));
    $result['kept_text'] = $keptIds === [] ? '' : bakery_route_load_text(
        'driver_assignment.ui.undo_kept',
        ['stores' => implode(', ', bakery_driver_assignment_order_names($db, $keptIds))],
        'Left where they are: :stores. They were delivered, skipped or moved again since.'
    );
    return $result;
}

function bakery_driver_assignment_dispatch(PDO $db, array $input, ?array $user = null): array
{
    $action = (string)($input['action'] ?? '');
    switch ($action) {
        case 'split_plan':
            return bakery_driver_assignment_action_split_plan($db, $input, $user);
        case 'split_apply':
            return bakery_driver_assignment_action_split_apply($db, $input, $user);
        case 'undo_change_set':
            return bakery_driver_assignment_action_undo_change_set($db, $input, $user);
        case 'assign_orders':
            return bakery_driver_assignment_action_assign_orders($db, $input, $user);
        case 'assign_unrouted':
            return bakery_driver_assignment_action_assign_unrouted($db, $input, $user);
        case 'get_optimized_route':
            return bakery_driver_assignment_action_get_optimized_route($db, $input, $user);
        case 'update_delivery_time':
            return bakery_driver_assignment_action_update_delivery_time($db, $input, $user);
        case 'remove_assignment':
            return bakery_driver_assignment_action_remove_assignment($db, $input, $user);
        case 'transfer_assignments':
            return bakery_driver_assignment_action_transfer_assignments($db, $input, $user);
        case 'save_as_standing_route':
            return bakery_driver_assignment_action_save_as_standing_route($db, $input, $user);
        case 'sync_driver_route':
            return bakery_driver_assignment_action_sync_driver_route($db, $input, $user);
        case 'create_orders_and_assign':
            return bakery_driver_assignment_action_create_orders_and_assign($db, $input, $user);
        case 'save_standing_route':
            return bakery_driver_assignment_action_save_standing_route($db, $input, $user);
        case 'add_customer_to_route':
            return bakery_driver_assignment_action_add_customer_to_route($db, $input, $user);
        case 'remove_daily_order':
            return bakery_driver_assignment_action_remove_daily_order($db, $input, $user);
        case 'driver_last_used':
            bakery_require_role(['administrator', 'manager']);
            return [
                'success' => true,
                'drivers' => bakery_driver_last_used_rows($db),
                'max_stops' => (int)bakery_route_load_settings($db)['max_stops'],
                'stop_limit' => bakery_route_load_text(
                    'route_load.stop_limit',
                    ['name' => '__NAME__', 'stops' => '__STOPS__', 'limit' => '__LIMIT__'],
                    '__NAME__: __STOPS__ stops, limit __LIMIT__'
                ),
            ];
        default:
            throw new Exception('Invalid action');
    }
}
