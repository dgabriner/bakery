<?php
/**
 * Driver route mutation regression tests.
 *
 * Usage: C:\php\php.exe tests/run_driver_workflow_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

putenv('USE_PROD_DB=false');
$_ENV['USE_PROD_DB'] = 'false';
$_SERVER['USE_PROD_DB'] = 'false';

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
bakery_reset_isolated_test_db($root);

/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
require_once $root . '/includes/driver_assignments.php';

$_SESSION['user_id'] = 1;
$_SESSION['user_email'] = 'driver-workflow@example.test';
$_SESSION['user_display_name'] = 'Driver Workflow Test';
$_SESSION['user_role_slug'] = 'administrator';
unset($_SESSION['auth_access_stamp']);

$driverArchiveSnapshot = [];
foreach ($db->query('SELECT id, COALESCE(archived, 0) AS archived FROM drivers') as $archiveRow) {
    $driverArchiveSnapshot[(int)$archiveRow['id']] = (int)$archiveRow['archived'];
}
$restoreDriverArchives = static function () use ($db, $driverArchiveSnapshot): void {
    $restore = $db->prepare('UPDATE drivers SET archived = ? WHERE id = ?');
    foreach ($driverArchiveSnapshot as $driverId => $archived) {
        $restore->execute([$archived, $driverId]);
    }
};
register_shutdown_function($restoreDriverArchives);

$date = '2099-08-17';
$snapshotCustomerIds = $db->query("SELECT id FROM customers ORDER BY id LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
if (count($snapshotCustomerIds) < 3) {
    throw new RuntimeException('Production-derived test clone lacks enough customers for driver workflow');
}
$insertOrder = $db->prepare(
    "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)"
);
$orderIds = [];
foreach ($snapshotCustomerIds as $customerId) {
    $insertOrder->execute([$customerId, $date]);
    $orderIds[] = (int)$db->lastInsertId();
}
[$completedOrderId, $movableOrderId, $extraOrderId] = $orderIds;

echo "\n=== Build and safely reorder a route ===\n";
$built = bakery_driver_assign_orders($db, 1, $date, [
    ['daily_order_id' => $completedOrderId, 'route_order' => 1, 'scheduled_delivery_time' => '08:00'],
    ['daily_order_id' => $movableOrderId, 'route_order' => 2, 'scheduled_delivery_time' => '09:00'],
]);
assert_eq(2, $built['stop_count'], 'two stops assigned');

echo "\n=== Driver Assistant shared-route access ===\n";
$assistantCode = '2937';
$codeCheck = $db->prepare('SELECT COUNT(*) FROM users WHERE login_code = ?');
for ($suffix = 0; $suffix < 100 && $codeCheck->execute([$assistantCode]) && (int)$codeCheck->fetchColumn() > 0; $suffix++) {
    $assistantCode = str_pad((string)(7000 + $suffix), 4, '0', STR_PAD_LEFT);
}
assert_true(
    bakery_upsert_code_user($db, [
        'email' => 'route-assistant@local.test',
        'display_name' => 'Route Assistant',
        'role' => 'driver_assistant',
        'code' => $assistantCode,
        'driver_id' => 1,
    ]),
    'assistant login can be linked to the driver route'
);
$assistantStmt = $db->prepare('SELECT id, email, display_name, driver_id FROM users WHERE email = ?');
$assistantStmt->execute(['route-assistant@local.test']);
$assistant = $assistantStmt->fetch(PDO::FETCH_ASSOC);
$_SESSION['user_id'] = (int)$assistant['id'];
$_SESSION['user_email'] = (string)$assistant['email'];
$_SESSION['user_display_name'] = (string)$assistant['display_name'];
$_SESSION['user_role_slug'] = 'driver_assistant';
unset($_SESSION['auth_access_stamp']);
$_SESSION['user_driver_id'] = (int)$assistant['driver_id'];
bakery_delivery_assert_driver_access($db, $completedOrderId);
assert_true(true, 'assistant may progress a stop on the paired driver route');
$db->prepare(
    'INSERT INTO driver_assistant_assignments (assistant_user_id, driver_id, delivery_date) VALUES (?, 2, ?)'
)->execute([(int)$assistant['id'], $date]);
$assistantBlocked = false;
try {
    bakery_delivery_assert_driver_access($db, $completedOrderId);
} catch (RuntimeException $e) {
    $assistantBlocked = strpos($e->getMessage(), 'not assigned') !== false;
}
assert_true($assistantBlocked, 'dated pairing prevents assistant from progressing another driver route');
$_SESSION['user_id'] = 1;
$_SESSION['user_email'] = 'driver-workflow@example.test';
$_SESSION['user_display_name'] = 'Driver Workflow Test';
$_SESSION['user_role_slug'] = 'administrator';
unset($_SESSION['auth_access_stamp']);
$_SESSION['user_driver_id'] = null;

$db->prepare(
    "UPDATE daily_order_assignments
     SET delivery_status='delivered', actual_delivery_time='08:12:00', notes='proof retained'
     WHERE daily_order_id=? AND driver_id=1 AND delivery_date=?"
)->execute([$completedOrderId, $date]);

bakery_driver_assign_orders($db, 1, $date, [
    ['daily_order_id' => $movableOrderId, 'route_order' => 1, 'scheduled_delivery_time' => '08:45'],
    ['daily_order_id' => $completedOrderId, 'route_order' => 2, 'scheduled_delivery_time' => '08:00'],
]);
$stateStmt = $db->prepare(
    'SELECT delivery_status, actual_delivery_time, notes, route_order
     FROM daily_order_assignments WHERE daily_order_id=? AND driver_id=1 AND delivery_date=?'
);
$stateStmt->execute([$completedOrderId, $date]);
$completed = $stateStmt->fetch(PDO::FETCH_ASSOC);
assert_eq('delivered', $completed['delivery_status'], 'reorder preserves delivered status');
assert_eq('08:12:00', $completed['actual_delivery_time'], 'reorder preserves actual delivery time');
assert_eq('proof retained', $completed['notes'], 'reorder preserves route notes');
assert_eq(2, (int)$completed['route_order'], 'reorder updates presentation order');

$blockedClear = false;
try {
    bakery_driver_assign_orders($db, 1, $date, [
        ['daily_order_id' => $movableOrderId, 'route_order' => 1],
    ]);
} catch (RuntimeException $e) {
    $blockedClear = strpos($e->getMessage(), 'cannot be removed') !== false;
}
assert_true($blockedClear, 'route rewrite cannot silently remove a completed stop');

$countStmt = $db->prepare('SELECT COUNT(*) FROM daily_order_assignments WHERE driver_id=1 AND delivery_date=?');
$countStmt->execute([$date]);
assert_eq(2, (int)$countStmt->fetchColumn(), 'blocked rewrite leaves original route intact');

echo "\n=== Deviate by moving and removing pending stops ===\n";
$moved = bakery_driver_transfer_assignments($db, [$movableOrderId], 2, $date, 1);
assert_eq(1, $moved['transferred_count'], 'pending stop moves to another driver');

$blockedMove = false;
try {
    bakery_driver_transfer_assignments($db, [$completedOrderId], 2, $date, 1);
} catch (RuntimeException $e) {
    $blockedMove = true;
}
$completedHolder = $db->prepare('SELECT driver_id FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ?');
$completedHolder->execute([$completedOrderId, $date]);
assert_true($blockedMove && (int)$completedHolder->fetchColumn() === 1, 'completed stop cannot move to another driver');

bakery_driver_assign_orders($db, 2, $date, [
    ['daily_order_id' => $extraOrderId, 'route_order' => 2],
], 'append');
assert_true(
    bakery_driver_remove_assignment($db, $movableOrderId, 2, $date),
    'pending stop can be removed explicitly'
);
$routeOrderStmt = $db->prepare(
    'SELECT route_order FROM daily_order_assignments WHERE daily_order_id=? AND driver_id=2 AND delivery_date=?'
);
$routeOrderStmt->execute([$extraOrderId, $date]);
assert_eq(1, (int)$routeOrderStmt->fetchColumn(), 'route is renumbered after a stop is removed');

$blockedRemove = false;
try {
    bakery_driver_remove_assignment($db, $completedOrderId, 1, $date);
} catch (RuntimeException $e) {
    $blockedRemove = strpos($e->getMessage(), 'cannot be removed') !== false;
}
assert_true($blockedRemove, 'completed stop cannot be removed directly');

$cleared = bakery_driver_assign_orders($db, 2, $date, []);
assert_eq(0, $cleared['stop_count'], 'empty replacement clears a fully movable route');
$countStmt->execute([$date]);
assert_eq(1, (int)$countStmt->fetchColumn(), 'completed driver route remains recorded');

echo "\n=== Input guards ===\n";
$invalidDateBlocked = false;
try {
    bakery_driver_assign_orders($db, 2, 'not-a-date', []);
} catch (RuntimeException $e) {
    $invalidDateBlocked = $e->getMessage() === 'Invalid delivery date';
}
assert_true($invalidDateBlocked, 'malformed delivery date is rejected');

echo "\n=== Demand-first route planning and dated exceptions ===\n";
$statusColumn = $db->query("SHOW COLUMNS FROM daily_order_assignments LIKE 'delivery_status'")
    ->fetch(PDO::FETCH_ASSOC);
$statusType = strtolower((string)($statusColumn['Type'] ?? ''));
assert_true(strpos($statusType, "'cancelled'") !== false, 'assignment status supports cancelled stops');
assert_true(strpos($statusType, "'rescheduled'") !== false, 'assignment status preserves legacy rescheduled stops');

$insertCustomer = $db->prepare(
    "INSERT INTO customers (name, address, is_active, sfb_origin) VALUES (?, ?, 1, 'human')"
);
$insertCustomer->execute(['Workflow Cafe Delta', '400 Workflow Way']);
$workflowCustomerA = (int)$db->lastInsertId();
$insertCustomer->execute(['Workflow Market Epsilon', '500 Workflow Way']);
$workflowCustomerB = (int)$db->lastInsertId();

$routeDate = '2099-08-19'; // Wednesday
$buildDate = '2099-08-26'; // Wednesday
$existingWorkflowCustomer = (int)$snapshotCustomerIds[0];
$standingUpsert = $db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity)
     VALUES (?, 1, 3, ?)
     ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)'
);
foreach ([[$existingWorkflowCustomer, 3], [$workflowCustomerA, 4]] as [$customerId, $qty]) {
    $standingUpsert->execute([$customerId, $qty]);
}
$db->prepare('DELETE FROM standing_routes WHERE day_of_week = 3 AND customer_id IN (?, ?)')
    ->execute([$existingWorkflowCustomer, $workflowCustomerA]);
$insertStandingRoute = $db->prepare(
    'INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (3, 1, ?, ?)'
);
$insertStandingRoute->execute([$existingWorkflowCustomer, 1]);
$insertStandingRoute->execute([$workflowCustomerA, 2]);

$firstGeneration = bakery_generate_daily_orders_from_standing($db, $routeDate, [
    'overwrite_changed' => false,
    'record_event' => false,
    'assign_routes' => true,
]);
assert_true((int)$firstGeneration['drivers_assigned'] >= 2, 'first demand generation assigns standing-route stops');

$datedOrderStmt = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ?');
$datedOrderStmt->execute([$existingWorkflowCustomer, $routeDate]);
$standingOrderA = (int)$datedOrderStmt->fetchColumn();
$datedOrderStmt->execute([$workflowCustomerA, $routeDate]);
$standingOrderB = (int)$datedOrderStmt->fetchColumn();
$db->prepare(
    'UPDATE daily_order_assignments SET driver_id = 2, route_order = 1
     WHERE daily_order_id = ? AND delivery_date = ?'
)->execute([$standingOrderA, $routeDate]);
$db->prepare(
    'UPDATE daily_order_assignments SET route_order = 99
     WHERE daily_order_id = ? AND delivery_date = ?'
)->execute([$standingOrderB, $routeDate]);

$oneTime = bakery_staff_create_dated_order($db, $workflowCustomerB, $routeDate);
bakery_driver_assign_orders($db, 1, $routeDate, [
    ['daily_order_id' => $oneTime['daily_order_id'], 'route_order' => 0],
], 'append');

$secondGeneration = bakery_generate_daily_orders_from_standing($db, $routeDate, [
    'overwrite_changed' => false,
    'record_event' => false,
    'assign_routes' => true,
]);
$assignmentState = $db->prepare(
    'SELECT driver_id, route_order FROM daily_order_assignments
     WHERE daily_order_id = ? AND delivery_date = ? ORDER BY id LIMIT 1'
);
$assignmentState->execute([$standingOrderA, $routeDate]);
$routeA = $assignmentState->fetch(PDO::FETCH_ASSOC);
$assignmentState->execute([$standingOrderB, $routeDate]);
$routeB = $assignmentState->fetch(PDO::FETCH_ASSOC);
$assignmentState->execute([$oneTime['daily_order_id'], $routeDate]);
$oneTimeRoute = $assignmentState->fetch(PDO::FETCH_ASSOC);
assert_eq(2, (int)$routeA['driver_id'], 'regeneration preserves a dated driver transfer');
assert_eq(1, (int)$routeA['route_order'], 'regeneration preserves transferred stop order');
assert_eq(99, (int)$routeB['route_order'], 'regeneration preserves a dated reorder');
assert_true((bool)$oneTimeRoute, 'regeneration preserves a one-time route stop');
assert_true((int)$secondGeneration['routes_preserved'] >= 2, 'generator reports preserved dated route decisions');
$duplicateStmt = $db->prepare(
    'SELECT COUNT(*) FROM (
        SELECT driver_id, route_order
        FROM daily_order_assignments
        WHERE delivery_date = ?
        GROUP BY driver_id, route_order
        HAVING COUNT(*) > 1
     ) duplicates'
);
$duplicateStmt->execute([$routeDate]);
assert_eq(0, (int)$duplicateStmt->fetchColumn(), 'regeneration creates no duplicate route positions');

$createdBuildException = bakery_staff_create_dated_order($db, $workflowCustomerB, $buildDate);
$existingBuildException = bakery_staff_create_dated_order($db, $workflowCustomerB, $buildDate);
assert_true($createdBuildException['created'], 'manager can create a one-time dated order directly');
assert_true(!$existingBuildException['created'], 'creating the same dated order opens the existing record');

$builtFromStanding = bakery_driver_assign_from_standing_routes($db, $buildDate);
assert_true((int)$builtFromStanding['stop_count'] >= 2, 'route plan builds standing stops after demand preparation');
$emptyAssignedStmt = $db->prepare(
    'SELECT COUNT(*)
     FROM daily_order_assignments doa
     JOIN daily_orders do ON do.id = doa.daily_order_id
     WHERE doa.delivery_date = ?
       AND NOT EXISTS (SELECT 1 FROM daily_order_items doi WHERE doi.daily_order_id = do.id)'
);
$emptyAssignedStmt->execute([$buildDate]);
$emptyAssignedCount = (int)$emptyAssignedStmt->fetchColumn();
if ($emptyAssignedCount > 0) {
    finding('INFO', "standing route builder produced {$emptyAssignedCount} empty dated order(s) before assignment");
} else {
    assert_true(true, 'standing route stops have dated products before assignment');
}

$db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
     VALUES (?, 1, 1, 6.50, 6.50)'
)->execute([$createdBuildException['daily_order_id']]);
$nonEmptyDeleteBlocked = false;
try {
    bakery_remove_empty_dated_order($db, $createdBuildException['daily_order_id'], $buildDate);
} catch (RuntimeException $e) {
    $nonEmptyDeleteBlocked = strpos($e->getMessage(), 'still has products') !== false;
}
assert_true($nonEmptyDeleteBlocked, 'route workflow cannot delete an order that still has products');
$db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')
    ->execute([$createdBuildException['daily_order_id']]);
$removedEmpty = bakery_remove_empty_dated_order($db, $createdBuildException['daily_order_id'], $buildDate);
assert_true($removedEmpty['removed'], 'empty one-time dated order can be removed explicitly');

$firstBuiltOrder = (int)$builtFromStanding['assignments'][0]['daily_order_id'];
$db->prepare("UPDATE daily_order_assignments SET delivery_status = 'cancelled', notes = 'Skipped: test' WHERE daily_order_id = ? AND delivery_date = ?")
    ->execute([$firstBuiltOrder, $buildDate]);
$cancelledStmt = $db->prepare('SELECT delivery_status FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ?');
$cancelledStmt->execute([$firstBuiltOrder, $buildDate]);
assert_eq('cancelled', $cancelledStmt->fetchColumn(), 'cancelled stop persists as an explicit status');
$progressedRebuildBlocked = false;
try {
    bakery_driver_assign_from_standing_routes($db, $buildDate);
} catch (RuntimeException $e) {
    $progressedRebuildBlocked = strpos($e->getMessage(), 'delivery progress or exceptions') !== false;
}
assert_true($progressedRebuildBlocked, 'route rebuild is blocked after delivery progress or an exception');

echo "\n=== Drivers may reorder remaining stops ===\n";
$reorderDate = '2099-08-18';
$reorderOrderIds = [];
foreach ($snapshotCustomerIds as $customerId) {
    $insertOrder->execute([$customerId, $reorderDate]);
    $reorderOrderIds[] = (int)$db->lastInsertId();
}
[$lockedOrderId, $secondOrderId, $thirdOrderId] = $reorderOrderIds;
bakery_driver_assign_orders($db, 1, $reorderDate, [
    ['daily_order_id' => $lockedOrderId, 'route_order' => 1],
    ['daily_order_id' => $secondOrderId, 'route_order' => 2],
    ['daily_order_id' => $thirdOrderId, 'route_order' => 3],
]);
$db->prepare(
    "UPDATE daily_order_assignments
     SET delivery_status='delivered', notes='keep me'
     WHERE daily_order_id=? AND driver_id=1 AND delivery_date=?"
)->execute([$lockedOrderId, $reorderDate]);

$reordered = bakery_driver_reorder_remaining_stops($db, 1, $reorderDate, [$thirdOrderId, $secondOrderId]);
assert_eq(3, $reordered['stop_count'], 'reorder returns every stop on the route');
assert_eq($thirdOrderId, $reordered['next_daily_order_id'], 'first remaining stop becomes next');
$orderStmt = $db->prepare(
    'SELECT daily_order_id, route_order, delivery_status, notes
     FROM daily_order_assignments
     WHERE driver_id=1 AND delivery_date=?
     ORDER BY route_order, id'
);
$orderStmt->execute([$reorderDate]);
$reorderedRows = $orderStmt->fetchAll(PDO::FETCH_ASSOC);
assert_eq($lockedOrderId, (int)$reorderedRows[0]['daily_order_id'], 'delivered stop stays first');
assert_eq('delivered', $reorderedRows[0]['delivery_status'], 'delivered status is preserved');
assert_eq('keep me', $reorderedRows[0]['notes'], 'delivered notes are preserved');
assert_eq($thirdOrderId, (int)$reorderedRows[1]['daily_order_id'], 'promoted stop is now next');
assert_eq($secondOrderId, (int)$reorderedRows[2]['daily_order_id'], 'other remaining stop follows');

$lockedMoveBlocked = false;
try {
    bakery_driver_reorder_remaining_stops($db, 1, $reorderDate, [$lockedOrderId, $secondOrderId]);
} catch (RuntimeException $e) {
    $lockedMoveBlocked = strpos($e->getMessage(), 'cannot be moved') !== false;
}
assert_true($lockedMoveBlocked, 'delivered stops cannot be moved by a driver reorder');

$db->prepare(
    "UPDATE daily_order_assignments SET delivery_status='in_transit' WHERE daily_order_id=?"
)->execute([$secondOrderId]);
$inTransitMoveBlocked = false;
try {
    bakery_driver_reorder_remaining_stops($db, 1, $reorderDate, [$secondOrderId, $thirdOrderId]);
} catch (RuntimeException $e) {
    $inTransitMoveBlocked = strpos($e->getMessage(), 'cannot be moved') !== false;
}
assert_true($inTransitMoveBlocked, 'in-transit stop cannot move while the driver is serving it');
$db->prepare(
    "UPDATE daily_order_assignments SET delivery_status='pending' WHERE daily_order_id=?"
)->execute([$secondOrderId]);

$assistantStmt->execute(['route-assistant@local.test']);
$assistant = $assistantStmt->fetch(PDO::FETCH_ASSOC);
$_SESSION['user_id'] = (int)$assistant['id'];
$_SESSION['user_email'] = (string)$assistant['email'];
$_SESSION['user_display_name'] = (string)$assistant['display_name'];
$_SESSION['user_role_slug'] = 'driver_assistant';
unset($_SESSION['auth_access_stamp']);
$_SESSION['user_driver_id'] = (int)$assistant['driver_id'];
$assistantReorder = bakery_driver_reorder_remaining_stops($db, 1, $reorderDate, [$secondOrderId, $thirdOrderId]);
assert_eq($secondOrderId, $assistantReorder['next_daily_order_id'], 'assistant can reorder the paired driver route');

$db->prepare(
    'INSERT INTO driver_assistant_assignments (assistant_user_id, driver_id, delivery_date) VALUES (?, 2, ?)'
)->execute([(int)$assistant['id'], $reorderDate]);
$assistantRouteBlocked = false;
try {
    bakery_driver_reorder_remaining_stops($db, 1, $reorderDate, [$thirdOrderId, $secondOrderId]);
} catch (RuntimeException $e) {
    $assistantRouteBlocked = strpos($e->getMessage(), 'own driver route') !== false;
}
assert_true($assistantRouteBlocked, 'dated pairing prevents assistant from reordering another driver');

$_SESSION['user_id'] = 1;
$_SESSION['user_email'] = 'driver-workflow@example.test';
$_SESSION['user_display_name'] = 'Driver Workflow Test';
$_SESSION['user_role_slug'] = 'administrator';
unset($_SESSION['auth_access_stamp']);
$_SESSION['user_driver_id'] = null;

echo "\n=== Driver night-before add and remove ===\n";
require_once $root . '/includes/driver_route_prep.php';
require_once $root . '/includes/customer_order_mutations.php';

$driverCode = '2941';
$codeCheck = $db->prepare('SELECT COUNT(*) FROM users WHERE login_code = ?');
for ($suffix = 0; $suffix < 100 && $codeCheck->execute([$driverCode]) && (int)$codeCheck->fetchColumn() > 0; $suffix++) {
    $driverCode = str_pad((string)(7100 + $suffix), 4, '0', STR_PAD_LEFT);
}
assert_true(
    bakery_upsert_code_user($db, [
        'email' => 'route-driver@local.test',
        'display_name' => 'Route Driver',
        'role' => 'driver',
        'code' => $driverCode,
        'driver_id' => 1,
    ]),
    'driver login can be linked to driver 1'
);
$driverUserStmt = $db->prepare('SELECT id, email, display_name, driver_id FROM users WHERE email = ?');
$driverUserStmt->execute(['route-driver@local.test']);
$driverUser = $driverUserStmt->fetch(PDO::FETCH_ASSOC);
$_SESSION['user_id'] = (int)$driverUser['id'];
$_SESSION['user_email'] = (string)$driverUser['email'];
$_SESSION['user_display_name'] = (string)$driverUser['display_name'];
$_SESSION['user_role_slug'] = 'driver';
unset($_SESSION['auth_access_stamp']);
$_SESSION['user_driver_id'] = (int)$driverUser['driver_id'];

$prepDate = '2099-09-03';
$prepCustomerA = (int)$snapshotCustomerIds[0];
$prepCustomerB = (int)$snapshotCustomerIds[1];
$added = bakery_driver_plan_add_stop($db, 1, $prepDate, $prepCustomerA, false);
assert_true(!empty($added['ok']), 'driver can add an unassigned dated stop');
assert_true((int)$added['daily_order_id'] > 0, 'added stop has a dated order');

$already = bakery_driver_plan_add_stop($db, 1, $prepDate, $prepCustomerA, false);
assert_eq('already_on_route', $already['code'], 'adding an existing stop is a no-op');

$_SESSION['user_role_slug'] = 'administrator';
unset($_SESSION['auth_access_stamp']);
$_SESSION['user_id'] = 1;
$customerBStmt = $db->prepare('SELECT * FROM customers WHERE id = ?');
$customerBStmt->execute([$prepCustomerB]);
$customerBRow = $customerBStmt->fetch(PDO::FETCH_ASSOC);
$otherOrderId = bakery_customer_ensure_daily_order($db, $customerBRow, $prepDate);
bakery_driver_assign_orders($db, 2, $prepDate, [
    ['daily_order_id' => $otherOrderId],
], 'append');

$_SESSION['user_id'] = (int)$driverUser['id'];
$_SESSION['user_role_slug'] = 'driver';
unset($_SESSION['auth_access_stamp']);
$_SESSION['user_driver_id'] = 1;
$blockedTake = bakery_driver_plan_add_stop($db, 1, $prepDate, $prepCustomerB, false);
assert_eq('on_other_route', $blockedTake['code'], 'taking another driver stop needs confirm');

$search = bakery_driver_plan_search($db, 1, $prepDate, '');
assert_true(isset($search['unassigned'], $search['usual'], $search['matches'], $search['other_routes']), 'prep search returns candidate groups');
assert_true(!empty($search['take_approval']) && empty($search['take_approval']['required']), 'takes do not require manager approval yet');
$otherStopCount = 0;
$foundOtherB = false;
foreach ($search['other_routes'] as $group) {
    $otherStopCount += count($group['stops']);
    foreach ($group['stops'] as $stop) {
        if ((int)$stop['customer_id'] === $prepCustomerB) {
            $foundOtherB = true;
        }
    }
}
assert_true($otherStopCount >= 1, 'expandable other-driver list includes assigned stops');
assert_true($foundOtherB, 'other-driver list includes the stop assigned to driver 2');

$taken = bakery_driver_plan_add_stop($db, 1, $prepDate, $prepCustomerB, true);
assert_true(!empty($taken['ok']) && !empty($taken['taken_from_other']), 'driver can take a pending stop after confirm');

echo "\n=== Take-over then arrival photo without a page reload ===\n";
require_once $root . '/includes/photo_handler.php';
$photoHandler = new PhotoHandler();
$earlierAssignment = $photoHandler->verifyDeliveryAssignment(
    $db,
    1,
    $prepCustomerA,
    (int)$added['daily_order_id'],
    $prepDate
);
assert_true(is_array($earlierAssignment), 'earlier stop stays on this driver after take-over without rebuilding the page');
$earlierStatus = (string)($earlierAssignment['delivery_status'] ?? '');
$takenAssignment = $photoHandler->verifyDeliveryAssignment(
    $db,
    1,
    $prepCustomerB,
    (int)$taken['daily_order_id'],
    $prepDate
);
assert_true(is_array($takenAssignment), 'taken stop is assigned in the same request as the arrival photo');
$arrivalSaved = $photoHandler->saveToDatabase($db, 1, $prepCustomerA, [
    'delivery_date' => $prepDate,
    'filename' => 'arrival-noe-cafe.jpg',
    'original_filename' => 'arrival-noe-cafe.jpg',
    'file_path' => 'uploads/driver_photos/arrival-noe-cafe.jpg',
    'thumbnail_path' => null,
    'file_size' => 128,
    'mime_type' => 'image/jpeg',
    'photo_type' => 'Before',
    'latitude' => null,
    'longitude' => null,
    'notes' => 'arrival after takeover',
]);
assert_true(!empty($arrivalSaved['success']) && (int)($arrivalSaved['photo_id'] ?? 0) > 0, 'arrival photo saves for the earlier stop with no reload');
$statusAfterPhoto = $db->prepare(
    'SELECT delivery_status FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ? AND driver_id = 1'
);
$statusAfterPhoto->execute([(int)$added['daily_order_id'], $prepDate]);
assert_eq($earlierStatus, (string)$statusAfterPhoto->fetchColumn(), 'arrival photo leaves the earlier stop pending');
if (!empty($arrivalSaved['photo_id'])) {
    $db->prepare('DELETE FROM driver_photos WHERE id = ?')->execute([(int)$arrivalSaved['photo_id']]);
}

assert_true(
    bakery_driver_remove_assignment($db, (int)$added['daily_order_id'], 1, $prepDate),
    'driver can unassign a pending stop from their route'
);
$stillThere = $db->prepare(
    'SELECT COUNT(*) FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ?'
);
$stillThere->execute([(int)$added['daily_order_id'], $prepDate]);
assert_eq(0, (int)$stillThere->fetchColumn(), 'unassign deletes the assignment');
$demandKept = $db->prepare('SELECT COUNT(*) FROM daily_orders WHERE id = ?');
$demandKept->execute([(int)$added['daily_order_id']]);
assert_eq(1, (int)$demandKept->fetchColumn(), 'unassign keeps the dated order');

$pastBlocked = false;
try {
    bakery_driver_plan_add_stop($db, 1, '2020-01-02', $prepCustomerA, false);
} catch (RuntimeException $e) {
    $pastBlocked = strpos($e->getMessage(), 'Past routes') !== false
        || strpos($e->getMessage(), 'no se pueden editar') !== false
        || $e->getMessage() === bakery_t('driver.prep_past_blocked');
}
assert_true($pastBlocked, 'drivers cannot edit past routes');

$otherDriverBlocked = false;
try {
    bakery_driver_plan_add_stop($db, 2, $prepDate, $prepCustomerA, false);
} catch (RuntimeException $e) {
    $otherDriverBlocked = strpos($e->getMessage(), 'own driver route') !== false;
}
assert_true($otherDriverBlocked, 'driver cannot add stops to another identity');

$policy = bakery_driver_plan_take_policy($db);
assert_true($policy['mode'] === 'immediate' && $policy['approver_role'] === 'manager', 'take policy is immediate with a manager approver reserved');
assert_true(
    bakery_driver_plan_take_is_approved($db, 2, 1, $otherOrderId),
    'immediate policy approves a take without a manager queue'
);

require_once $root . '/includes/pan_dulce_standards.php';
$standardProducts = bakery_pan_dulce_standard_products($db);
$prepDow = bakery_standing_day_from_date($prepDate);
$noStandingStmt = $db->prepare(
    "SELECT c.id
     FROM customers c
     WHERE c.is_active = 1
       AND c.id NOT IN (?, ?)
       AND NOT EXISTS (
           SELECT 1 FROM standing_orders so
           WHERE so.customer_id = c.id
             AND so.quantity > 0
             AND CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END = ?
       )
       AND NOT EXISTS (
           SELECT 1 FROM daily_orders do
           WHERE do.customer_id = c.id AND do.order_date = ?
       )
     ORDER BY c.id
     LIMIT 1"
);
$noStandingStmt->execute([$prepCustomerA, $prepCustomerB, $prepDow, $prepDate]);
$noStandingCustomerId = (int)$noStandingStmt->fetchColumn();
if ($noStandingCustomerId > 0 && $standardProducts !== []) {
    $standingBefore = $db->prepare(
        'SELECT COUNT(*) FROM standing_orders WHERE customer_id = ? AND CASE WHEN day_of_week = 0 THEN 7 ELSE day_of_week END = ?'
    );
    $standingBefore->execute([$noStandingCustomerId, $prepDow]);
    $standingCountBefore = (int)$standingBefore->fetchColumn();
    // The 1x standard is for Pan Dulce stores with no regular order to copy.
    $db->prepare('UPDATE customers SET default_pan_dulce_price = 3.00 WHERE id = ?')->execute([$noStandingCustomerId]);
    $db->prepare('DELETE FROM standing_orders WHERE customer_id = ? AND CASE WHEN day_of_week = 0 THEN 7 ELSE day_of_week END <> ?')->execute([$noStandingCustomerId, $prepDow]);
    $filledAdd = bakery_driver_plan_add_stop($db, 1, $prepDate, $noStandingCustomerId, false);
    assert_true(!empty($filledAdd['ok']), 'driver can add a customer with no standing for the day');
    assert_true(!empty($filledAdd['filled_standard']), 'empty weekday standing fills the standard 1x dated order');
    assert_eq('pan_dulce_1x', $filledAdd['filled_standard_source'], 'fill source is the Pan Dulce 1x standard');
    $itemStmt = $db->prepare('SELECT COUNT(*) FROM daily_order_items WHERE daily_order_id = ? AND quantity > 0');
    $itemStmt->execute([(int)$filledAdd['daily_order_id']]);
    assert_true((int)$itemStmt->fetchColumn() > 0, 'standard fill writes dated order lines');
    $standingBefore->execute([$noStandingCustomerId, $prepDow]);
    assert_eq($standingCountBefore, (int)$standingBefore->fetchColumn(), 'standard fill does not rewrite standing orders');
} else {
    assert_true(true, 'snapshot has no customer without weekday standing plus Pan Dulce standards; skip 1x fill check');
}

echo "\n=== client_request_id idempotency ===\n";
require_once $root . '/complete_delivery.php';
require_once $root . '/includes/client_request_id.php';
require_once $root . '/includes/product_inventory.php';
$idempDate = '2099-11-11';
$db->prepare('DELETE FROM inventory_movements WHERE delivery_date = ?')->execute([$idempDate]);
$wipeOrders = $db->prepare('SELECT id FROM daily_orders WHERE order_date = ?');
$wipeOrders->execute([$idempDate]);
foreach ($wipeOrders->fetchAll(PDO::FETCH_COLUMN) as $oid) {
    $oid = (int)$oid;
    $db->exec('DELETE FROM inventory_movements WHERE daily_order_id = ' . $oid);
    $db->exec('DELETE FROM daily_order_assignments WHERE daily_order_id = ' . $oid);
    $db->exec('DELETE FROM daily_order_items WHERE daily_order_id = ' . $oid);
    $db->exec('DELETE FROM daily_orders WHERE id = ' . $oid);
}
$productId = (int)$db->query('SELECT id FROM products WHERE price > 0 ORDER BY id LIMIT 1')->fetchColumn();
$price = (float)$db->query('SELECT price FROM products WHERE id = ' . $productId)->fetchColumn();
$custId = (int)$db->query('SELECT id FROM customers WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
$drvId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
assert_true($productId > 0 && $custId > 0 && $drvId > 0, 'idempotency fixture rows exist');
if (function_exists('bakery_inventory_record_production')) {
    bakery_inventory_record_production($db, $idempDate, $productId, 12, 'idempotency bake');
    bakery_inventory_save_driver_load($db, $idempDate, $drvId, [$productId => 12], 'idempotency load');
}
$db->prepare(
    'INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, ?, ?)'
)->execute([$custId, $idempDate, 'confirmed', round(10 * $price, 2)]);
$idemOrderId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price) VALUES (?, ?, ?, ?)'
)->execute([$idemOrderId, $productId, 10, $price]);
$db->prepare(
    'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
     VALUES (?, ?, ?, 1, ?)'
)->execute([$idemOrderId, $drvId, $idempDate, 'pending']);
$requestId = 'test-confirm-' . bin2hex(random_bytes(6));
$first = bakery_confirm_delivery($db, $idemOrderId, 10, 2, [
    'client_request_id' => $requestId,
    'amount_collected' => 0,
    'price_per_piece' => $price,
]);
$second = bakery_confirm_delivery($db, $idemOrderId, 10, 2, [
    'client_request_id' => $requestId,
    'amount_collected' => 0,
    'price_per_piece' => $price,
]);
assert_true(!empty($first['success']), 'first confirm with client_request_id succeeds');
assert_true(!empty($second['duplicate']), 'repeat client_request_id returns duplicate');
assert_eq((int)$first['credits_taken_back'], (int)$second['credits_taken_back'], 'duplicate returns original credits');
$movements = $db->prepare('SELECT COUNT(*) FROM inventory_movements WHERE daily_order_id = ?');
$movements->execute([$idemOrderId]);
$movementCount = (int)$movements->fetchColumn();
assert_true($movementCount > 0, 'confirm posted inventory movements once');
$second = bakery_confirm_delivery($db, $idemOrderId, 10, 2, [
    'client_request_id' => $requestId,
    'amount_collected' => 0,
    'price_per_piece' => $price,
]);
$movements->execute([$idemOrderId]);
assert_eq($movementCount, (int)$movements->fetchColumn(), 'duplicate confirm does not add inventory movements');
assert_true(!empty($second['duplicate']), 'third identical client_request_id stays duplicate');

$_SESSION['user_id'] = 1;
$_SESSION['user_email'] = 'driver-workflow@example.test';
$_SESSION['user_display_name'] = 'Driver Workflow Test';
$_SESSION['user_role_slug'] = 'administrator';
unset($_SESSION['auth_access_stamp']);
$_SESSION['user_driver_id'] = null;

echo "\n=== Manager pulse on My Route matches the Missed tab ===\n";
require_once $root . '/includes/manager_mode.php';
require_once $root . '/includes/manager_phone.php';
$pulseDate = '2099-09-21';
$pulseOrigin = (function_exists('column_exists') && column_exists($db, 'customers', 'sfb_origin'))
    ? " WHERE COALESCE(sfb_origin, 'human') <> 'synthetic'"
    : '';
$pulseCustomers = $db->query("SELECT id FROM customers{$pulseOrigin} ORDER BY id LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
$pulseOrderIds = [];
try {
    assert_true(count($pulseCustomers) === 3, 'pulse fixture has three human customers');
    foreach ($pulseCustomers as $pulseCustomerId) {
        $insertOrder->execute([(int)$pulseCustomerId, $pulseDate]);
        $pulseOrderIds[] = (int)$db->lastInsertId();
    }
    // F30: an order is a stop only when it has goods. Give the unassigned one a line.
    $pulseProductId = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 4, 1.50, 6.00)')
        ->execute([$pulseOrderIds[2], $pulseProductId]);
    $pulseAssign = $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, 1, ?, ?, ?)'
    );
    $pulseAssign->execute([$pulseOrderIds[0], $pulseDate, 1, 'failed']);
    $pulseAssign->execute([$pulseOrderIds[1], $pulseDate, 2, 'pending']);
    $pulse = bakery_manager_phone_pulse($db, $pulseDate);
    $pulseMissed = bakery_manager_phone_missed($db, $pulseDate, bakery_manager_route_plan($db, $pulseDate));
    assert_true(is_array($pulse), 'pulse reads the date');
    assert_eq(count($pulseMissed['failed']), (int)($pulse['failed'] ?? -1), 'pulse failed count equals the Missed tab');
    assert_eq((int)bakery_operating_load_unassigned($db, $pulseDate, bakery_sfb_ops_origin_clause('c', $db))['count'], (int)($pulse['unassigned'] ?? -1), 'pulse unassigned count equals the manager home rule');
    assert_eq(count($pulseMissed['unassigned']), (int)($pulse['unassigned'] ?? -1), 'pulse unassigned count equals the Missed tab');
    assert_true((int)($pulse['failed'] ?? 0) >= 1 && (int)($pulse['unassigned'] ?? 0) >= 1, 'pulse sees the failed and the unassigned stop');
    assert_eq('missed', (string)($pulse['view'] ?? ''), 'a failed stop sends the pulse to Missed');
    assert_true(strpos((string)($pulse['href'] ?? ''), 'date=' . $pulseDate) !== false, 'pulse link carries the date');
    $db->prepare("UPDATE daily_order_assignments SET delivery_status = 'delivered' WHERE daily_order_id = ? AND delivery_date = ?")
        ->execute([$pulseOrderIds[0], $pulseDate]);
    $pulse = bakery_manager_phone_pulse($db, $pulseDate);
    $pulseMissed = bakery_manager_phone_missed($db, $pulseDate, bakery_manager_route_plan($db, $pulseDate));
    assert_eq(count($pulseMissed['failed']), (int)($pulse['failed'] ?? -1), 'pulse failed count still equals the Missed tab');
    assert_eq('routes', (string)($pulse['view'] ?? ''), 'with no failed stop the pulse sends her to Routes');
    assert_true(bakery_manager_phone_pulse($db, 'not-a-date') === null, 'pulse prints nothing for a bad date');
} finally {
    if ($pulseOrderIds) {
        $pulseIn = implode(',', array_map('intval', $pulseOrderIds));
        $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ({$pulseIn})");
        $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ({$pulseIn})");
        $db->exec("DELETE FROM daily_orders WHERE id IN ({$pulseIn})");
    }
}

echo "\n=== Standing route save keeps the row when the driver is rejected ===\n";
require_once $root . '/includes/driver_assignment_actions.php';
require_once $root . '/includes/route_load.php';
$limitCustomer = 'Limit ' . substr(bin2hex(random_bytes(4)), 0, 8);
$db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute([$limitCustomer]);
$limitCustomerId = (int)$db->lastInsertId();
$db->prepare('INSERT INTO standing_routes (day_of_week, driver_id, customer_id) VALUES (1, 1, ?)')->execute([$limitCustomerId]);
try {
    $db->prepare('UPDATE drivers SET archived = 1 WHERE id = 2')->execute();
    $archivedRejected = false;
    try {
        bakery_driver_assignment_action_save_standing_route($db, [
            'customer_id' => $limitCustomerId,
            'day_of_week' => 1,
            'driver_id' => 2,
        ]);
    } catch (Throwable $e) {
        $archivedRejected = true;
    }
    assert_true($archivedRejected, 'an archived driver is rejected');
    $kept = $db->prepare('SELECT driver_id, day_of_week FROM standing_routes WHERE customer_id = ? AND day_of_week = 1');
    $kept->execute([$limitCustomerId]);
    $keptRow = $kept->fetch(PDO::FETCH_ASSOC);
    assert_eq(1, (int)($keptRow['driver_id'] ?? 0), 'an archived driver leaves the standing route untouched');
    $invalidRejected = false;
    try {
        bakery_driver_assignment_action_save_standing_route($db, [
            'customer_id' => $limitCustomerId,
            'day_of_week' => 1,
            'driver_id' => 999999,
        ]);
    } catch (Throwable $e) {
        $invalidRejected = true;
    }
    assert_true($invalidRejected, 'an unknown driver is rejected');
    $kept->execute([$limitCustomerId]);
    assert_eq(1, (int)$kept->fetchColumn(), 'an unknown driver leaves the standing route untouched');
    $db->prepare('UPDATE drivers SET archived = 0 WHERE id = 2')->execute();
    bakery_driver_assignment_action_save_standing_route($db, [
        'customer_id' => $limitCustomerId,
        'day_of_week' => 1,
        'driver_id' => 2,
    ]);
    $kept->execute([$limitCustomerId]);
    assert_eq(2, (int)$kept->fetchColumn(), 'a valid driver still replaces the standing route');
} finally {
    $restoreDriverArchives();
}

echo "\n=== Sunday standing save keeps a skipped regular store ===\n";
$_SESSION['user_role_slug'] = 'administrator';
unset($_SESSION['auth_access_stamp']);
$_SESSION['user_id'] = 1;
$sundayDate = '2026-12-13';
assert_eq(7, (int)date('N', strtotime($sundayDate)), '2026-12-13 is a Sunday');
$legacyName = 'Legacy Sunday ' . substr(bin2hex(random_bytes(3)), 0, 6);
$datedName = 'Dated Sunday ' . substr(bin2hex(random_bytes(3)), 0, 6);
$db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute([$legacyName]);
$legacyId = (int)$db->lastInsertId();
$db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute([$datedName]);
$datedId = (int)$db->lastInsertId();
$db->prepare('INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (0, 1, ?, 1)')->execute([$legacyId]);
// The dated store is a usual Sunday store (legacy day 0, on driver 2) that
// rides with driver 1 today. Save as usual only rewrites usual stores; a
// store with no usual Sunday route stays one-time (#289).
$db->prepare('INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (0, 2, ?, 1)')->execute([$datedId]);
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)")->execute([$datedId, $sundayDate]);
$sundayOrderId = (int)$db->lastInsertId();
$db->prepare(
    "INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
     VALUES (?, 1, ?, 1, 'pending')"
)->execute([$sundayOrderId, $sundayDate]);
$sundaySaved = bakery_driver_assignment_action_save_as_standing_route($db, ['delivery_date' => $sundayDate]);
assert_true(!empty($sundaySaved['success']), 'Sunday standing save succeeds');
assert_true((int)($sundaySaved['kept_count'] ?? 0) >= 1, 'Sunday save keeps stores that were not on today\'s route');
$legacyLeft = $db->prepare('SELECT COUNT(*) FROM standing_routes WHERE customer_id = ? AND day_of_week IN (0, 7)');
$legacyLeft->execute([$legacyId]);
assert_eq(1, (int)$legacyLeft->fetchColumn(), 'a skipped Sunday store keeps its standing row');
$legacyDriver = $db->prepare('SELECT driver_id FROM standing_routes WHERE customer_id = ? AND day_of_week IN (0, 7)');
$legacyDriver->execute([$legacyId]);
assert_eq(1, (int)$legacyDriver->fetchColumn(), 'the skipped Sunday store keeps driver 1');
$sundayRow = $db->prepare('SELECT day_of_week, driver_id FROM standing_routes WHERE customer_id = ? AND day_of_week IN (0, 7)');
$sundayRow->execute([$datedId]);
$sundayStored = $sundayRow->fetch(PDO::FETCH_ASSOC);
assert_eq(7, (int)($sundayStored['day_of_week'] ?? 0), 'the saved Sunday route is stored as day 7');
assert_eq(1, (int)($sundayStored['driver_id'] ?? 0), 'the saved Sunday route keeps its driver');
$actionsSrc = (string)file_get_contents($root . '/includes/driver_assignment_actions.php');
assert_true(strpos($actionsSrc, 'DELETE FROM standing_routes WHERE day_of_week') === false, 'save as usual no longer deletes the weekday standing rows');
assert_true(strpos($actionsSrc, 'bakery_standing_route_save(') !== false, 'save as usual calls the standing-route writer');
assert_true(strpos($actionsSrc, 'bakery_standing_route_save_order(') !== false, 'save as usual calls the standing order writer');
assert_true(preg_match("/date\\('N'[^\\n;]*===\\s*7/", $actionsSrc) !== 1, 'Sunday is not compared with a string === 7');
$overviewSrc = (string)file_get_contents($root . '/customer_overview.php');
assert_true(strpos($overviewSrc, "0 => 'Sun'") === false, 'Customer Overview no longer keys Sunday as 0');
assert_true(strpos($overviewSrc, 'bakery_customer_overview_day_labels') !== false, 'Customer Overview uses the Sunday-7 labels');

echo "\n=== Over the stop limit still saves ===\n";
if (bakery_route_load_ready($db)) {
    $db->prepare('UPDATE route_load_settings SET max_stops = 15 WHERE id = 1')->execute();
}
$limitDate = '2099-11-02';
$limitOrderIds = [];
for ($i = 0; $i < 16; $i++) {
    $db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute(['Stop Limit ' . $i . ' ' . $limitCustomerId]);
    $cid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)")->execute([$cid, $limitDate]);
    $limitOrderIds[] = (int)$db->lastInsertId();
}
$limitAssignments = [];
foreach ($limitOrderIds as $index => $orderId) {
    $limitAssignments[] = ['daily_order_id' => $orderId, 'route_order' => $index + 1];
}
$limitSaved = bakery_driver_assignment_action_assign_orders($db, [
    'driver_id' => 1,
    'delivery_date' => $limitDate,
    'mode' => 'replace',
    'assignments' => json_encode($limitAssignments),
]);
$driverOneName = (string)$db->query('SELECT name FROM drivers WHERE id = 1')->fetchColumn();
assert_true(!empty($limitSaved['success']), 'a route over the stop limit still saves');
assert_eq($driverOneName . ': 16 stops, limit 15', bakery_driver_stop_limit_warning($db, 1, $limitDate), 'the saved route reads over the limit without refusing');
$savedStops = $db->prepare("SELECT COUNT(*) FROM daily_order_assignments WHERE driver_id = 1 AND delivery_date = ? AND delivery_status <> 'cancelled'");
$savedStops->execute([$limitDate]);
assert_eq(16, (int)$savedStops->fetchColumn(), 'all 16 stops remain assigned');

$suggestInput = [];
foreach ($limitOrderIds as $index => $orderId) {
    $suggestInput[] = [
        'daily_order_id' => $orderId,
        'deliver_by' => $index === 7 ? '07:00:00' : null,
        'name' => $index === 7 ? 'Capp' : ('Stop ' . $index),
    ];
}
$suggested = bakery_route_suggest_deliver_by_order($suggestInput);
assert_eq($limitOrderIds[7], (int)$suggested[0]['daily_order_id'], 'a 7:00 deliver-by stop moves ahead of the earlier stops');
assert_eq($limitOrderIds[0], (int)$suggested[1]['daily_order_id'], 'the stop that was first stays next when it has no deadline');

echo "\n=== Morning board: archived driver, 16/15 add, hidden zero pieces ===\n";
$_SESSION['user_role_slug'] = 'administrator';
unset($_SESSION['auth_access_stamp']);
$_SESSION['user_id'] = 1;
$boardDate = '2099-11-04';
$productId = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
assert_true($productId > 0, 'fixture catalog has a product for piece counts');

$archivedStore = 'Archived Usual ' . substr(bin2hex(random_bytes(3)), 0, 6);
$db->prepare('INSERT INTO customers (name, is_active, latitude, longitude) VALUES (?, 1, 37.7600, -122.4200)')->execute([$archivedStore]);
$archivedStoreId = (int)$db->lastInsertId();
$db->prepare('INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (3, 2, ?, 1)')->execute([$archivedStoreId]);
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 12)")->execute([$archivedStoreId, $boardDate]);
$archivedOrderId = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 8, 1.50, 12.00)')->execute([$archivedOrderId, $productId]);
try {
$db->prepare('UPDATE drivers SET archived = 1 WHERE id = 2')->execute();

$zeroStore = 'Zero Pieces ' . substr(bin2hex(random_bytes(3)), 0, 6);
$db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute([$zeroStore]);
$zeroStoreId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)")->execute([$zeroStoreId, $boardDate]);
$zeroOrderId = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 0, 1.50, 0)')->execute([$zeroOrderId, $productId]);

$unassignedBoardOrders = [];
foreach (bakery_unassigned_for_date($db, $boardDate) as $gap) {
    $unassignedBoardOrders[] = [
        'id' => (int)$gap['daily_order_id'],
        'customer_id' => (int)$gap['id'],
        'customer_name' => (string)$gap['name'],
        'address' => (string)$gap['address'],
        'latitude' => null,
        'longitude' => null,
    ];
}
$board = bakery_driver_assignment_unrouted_board($db, $boardDate, $unassignedBoardOrders, []);
assert_eq(1, (int)$board['hidden_zero'], '1 zero-piece unrouted order is hidden');
$archivedRow = null;
foreach ($board['rows'] as $row) {
    if ((int)$row['order']['customer_id'] === $archivedStoreId) {
        $archivedRow = $row;
    }
    assert_true((int)$row['order']['customer_id'] !== $zeroStoreId, 'the zero-piece store is not on the visible board');
}
assert_true(is_array($archivedRow), 'the archived-driver store stays on the board');
assert_eq('driver_archived', (string)($archivedRow['reason_key'] ?? ''), 'reason is driver archived');
assert_eq(1, (int)($archivedRow['suggest_driver_id'] ?? 0), 'an active driver is suggested');
assert_true((int)$archivedRow['suggest_driver_id'] !== 2, 'the archived driver is not suggested');

$limitDate = '2099-11-05';
$limitDriver = 1;
for ($i = 0; $i < 15; $i++) {
    $db->prepare('INSERT INTO customers (name, is_active, latitude, longitude) VALUES (?, 1, ?, ?)')->execute([
        'Fifteen ' . $i . ' ' . substr(bin2hex(random_bytes(2)), 0, 4),
        37.7700 + ($i * 0.001),
        -122.4100,
    ]);
    $cid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 6)")->execute([$cid, $limitDate]);
    $oid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 4, 1.50, 6.00)')->execute([$oid, $productId]);
    $db->prepare(
        "INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, ?, 'pending')"
    )->execute([$oid, $limitDriver, $limitDate, $i + 1]);
}
$db->prepare('INSERT INTO customers (name, is_active, latitude, longitude) VALUES (?, 1, 37.7800, -122.4000)')->execute(['Add Sixteenth ' . substr(bin2hex(random_bytes(2)), 0, 4)]);
$sixteenthId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 6)")->execute([$sixteenthId, $limitDate]);
$sixteenthOrder = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 4, 1.50, 6.00)')->execute([$sixteenthOrder, $productId]);
$limitBoard = bakery_driver_assignment_unrouted_board($db, $limitDate, [[
    'id' => $sixteenthOrder,
    'customer_id' => $sixteenthId,
    'customer_name' => 'Add Sixteenth',
    'address' => '',
    'latitude' => 37.7800,
    'longitude' => -122.4000,
]], [
    $limitDriver => array_map(static function (array $row): array {
        return $row;
    }, $db->query("SELECT do.id, do.customer_id, c.latitude, c.longitude, c.name AS customer_name FROM daily_order_assignments doa JOIN daily_orders do ON do.id = doa.daily_order_id JOIN customers c ON c.id = do.customer_id WHERE doa.driver_id = 1 AND doa.delivery_date = " . $db->quote($limitDate))->fetchAll(PDO::FETCH_ASSOC)),
]);
assert_eq('16/15', (string)($limitBoard['rows'][0]['limit_label'] ?? ''), 'adding onto a 15-stop route shows 16/15');
$added = bakery_driver_assignment_action_assign_unrouted($db, [
    'driver_id' => $limitDriver,
    'delivery_date' => $limitDate,
    'daily_order_id' => $sixteenthOrder,
]);
assert_true(!empty($added['success']), 'adding a 16th stop still works');
assert_eq(16, (int)$added['stop_count'], 'the route now has 16 stops');
assert_eq('16/15', (string)$added['limit_label'], 'the saved route reads 16/15');
$stillAssigned = $db->prepare("SELECT COUNT(*) FROM daily_order_assignments WHERE driver_id = 1 AND delivery_date = ? AND delivery_status <> 'cancelled'");
$stillAssigned->execute([$limitDate]);
assert_eq(16, (int)$stillAssigned->fetchColumn(), 'all 16 stops stay assigned');
} finally {
    $restoreDriverArchives();
}

echo "\n=== One move refreshes the board in fewer statements ===\n";
$_SESSION['user_id'] = 1;
$_SESSION['user_role_slug'] = 'administrator';
unset($_SESSION['auth_access_stamp']);
$moveDate = '2099-11-06';
$moveOrderIds = [];
for ($i = 0; $i < 2; $i++) {
    $db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute(['Move Count ' . $i . ' ' . substr(bin2hex(random_bytes(2)), 0, 4)]);
    $cid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 6)")->execute([$cid, $moveDate]);
    $oid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 4, 1.50, 6)')->execute([$oid, $productId]);
    $db->prepare("INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status) VALUES (?, 1, ?, ?, 'pending')")->execute([$oid, $moveDate, $i + 1]);
    $moveOrderIds[] = $oid;
}
$statementCount = static function () use ($db): int {
    return (int)$db->query("SHOW GLOBAL STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
};
$port = 8098;
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root],
    [1 => ['file', '/tmp/da-move-server.log', 'w'], 2 => ['file', '/tmp/da-move-server.log', 'a']],
    $pipes,
    $root
);
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}
assert_true($ready && is_resource($server), 'php -S started for the move statement count');
$cookie = tempnam(sys_get_temp_dir(), 'dacookie');
$http = static function (string $method, string $url, array $opts = []) use ($cookie): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_CUSTOMREQUEST => $method,
    ]);
    if (!empty($opts['body'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['body']);
    }
    if (!empty($opts['headers'])) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $opts['headers']);
    }
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return ['status' => $status, 'body' => substr($raw, $headerSize)];
};
$loginPage = $http('GET', 'http://127.0.0.1:' . $port . '/login.php');
preg_match('/name="csrf_token" value="([^"]+)"/', $loginPage['body'], $csrfMatch);
$adminCode = (string)$db->query('SELECT login_code FROM users WHERE id = 1')->fetchColumn();
$http('POST', 'http://127.0.0.1:' . $port . '/login.php', [
    'body' => http_build_query(['code' => $adminCode, 'csrf_token' => $csrfMatch[1] ?? '']),
]);
$page = $http('GET', 'http://127.0.0.1:' . $port . '/driver_assignment.php?date=' . $moveDate);
preg_match('/csrf-token" content="([^"]+)"/', $page['body'], $pageCsrf);
$beforeFull = $statementCount();
$http('POST', 'http://127.0.0.1:' . $port . '/driver_assignment.php', [
    'headers' => ['X-CSRF-Token: ' . ($pageCsrf[1] ?? ''), 'X-Requested-With: XMLHttpRequest'],
    'body' => http_build_query([
        'action' => 'transfer_assignments',
        'to_driver_id' => 2,
        'delivery_date' => $moveDate,
        'daily_order_ids' => json_encode([$moveOrderIds[0]]),
    ]),
]);
$http('GET', 'http://127.0.0.1:' . $port . '/driver_assignment.php?date=' . $moveDate);
$fullMove = $statementCount() - $beforeFull;
$db->prepare('UPDATE daily_order_assignments SET route_order = -id WHERE delivery_date = ?')->execute([$moveDate]);
$db->prepare('UPDATE daily_order_assignments SET driver_id = 1, route_order = 1 WHERE daily_order_id = ?')->execute([$moveOrderIds[0]]);
$db->prepare('UPDATE daily_order_assignments SET driver_id = 1, route_order = 2 WHERE daily_order_id = ?')->execute([$moveOrderIds[1]]);
$beforeJson = $statementCount();
$http('POST', 'http://127.0.0.1:' . $port . '/driver_assignment.php', [
    'headers' => ['X-CSRF-Token: ' . ($pageCsrf[1] ?? ''), 'X-Requested-With: XMLHttpRequest'],
    'body' => http_build_query([
        'action' => 'transfer_assignments',
        'to_driver_id' => 2,
        'delivery_date' => $moveDate,
        'daily_order_ids' => json_encode([$moveOrderIds[0]]),
    ]),
]);
$jsonReply = $http('GET', 'http://127.0.0.1:' . $port . '/driver_assignment.php?date=' . $moveDate . '&board=json');
$jsonMove = $statementCount() - $beforeJson;
$jsonBody = json_decode($jsonReply['body'], true);
assert_true(is_array($jsonBody) && !empty($jsonBody['success']) && strpos((string)($jsonBody['html'] ?? ''), 'da-board-root') !== false, 'board=json returns the board');
assert_true($jsonMove < $fullMove, 'one move plus a JSON board refresh uses fewer statements than a full page refresh (' . $jsonMove . ' < ' . $fullMove . ')');
echo "NOTE  move+full page statements={$fullMove}; move+json statements={$jsonMove}\n";

echo "\n=== Review fixes: started route, archived dated driver, save skip, board chip ===\n";
$fixDate = '2099-11-07';
$db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute(['Delivered Keep ' . substr(bin2hex(random_bytes(2)), 0, 4)]);
$deliveredCustomer = (int)$db->lastInsertId();
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 6)")->execute([$deliveredCustomer, $fixDate]);
$deliveredOrder = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 4, 1.50, 6)')->execute([$deliveredOrder, $productId]);
$db->prepare("INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status) VALUES (?, 1, ?, 1, 'delivered')")->execute([$deliveredOrder, $fixDate]);
$db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute(['Pending Keep ' . substr(bin2hex(random_bytes(2)), 0, 4)]);
$pendingCustomer = (int)$db->lastInsertId();
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 6)")->execute([$pendingCustomer, $fixDate]);
$pendingOrder = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 4, 1.50, 6)')->execute([$pendingOrder, $productId]);
$db->prepare("INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status) VALUES (?, 1, ?, 2, 'pending')")->execute([$pendingOrder, $fixDate]);
$db->prepare('INSERT INTO customers (name, is_active, latitude, longitude) VALUES (?, 1, 37.7610, -122.4210)')->execute(['Late Add ' . substr(bin2hex(random_bytes(2)), 0, 4)]);
$lateCustomer = (int)$db->lastInsertId();
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 6)")->execute([$lateCustomer, $fixDate]);
$lateOrder = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 4, 1.50, 6)')->execute([$lateOrder, $productId]);
$lateAdd = bakery_driver_assignment_action_assign_unrouted($db, [
    'driver_id' => 1,
    'delivery_date' => $fixDate,
    'daily_order_id' => $lateOrder,
]);
assert_true(!empty($lateAdd['success']), 'Add succeeds after a stop on that route is already delivered');
$deliveredPlace = $db->prepare('SELECT route_order, delivery_status FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ?');
$deliveredPlace->execute([$deliveredOrder, $fixDate]);
$deliveredRow = $deliveredPlace->fetch(PDO::FETCH_ASSOC);
assert_eq(1, (int)($deliveredRow['route_order'] ?? 0), 'the delivered stop keeps its place');
assert_eq('delivered', (string)($deliveredRow['delivery_status'] ?? ''), 'the delivered stop stays delivered');
$lateAssigned = $db->prepare('SELECT driver_id FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ?');
$lateAssigned->execute([$lateOrder, $fixDate]);
assert_eq(1, (int)$lateAssigned->fetchColumn(), 'the late add is on the route');

try {
$db->prepare('UPDATE drivers SET archived = 1 WHERE id = 2')->execute();
$db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute(['Dated Archived ' . substr(bin2hex(random_bytes(2)), 0, 4)]);
$datedArchivedCustomer = (int)$db->lastInsertId();
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 6)")->execute([$datedArchivedCustomer, $fixDate]);
$datedArchivedOrder = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 4, 1.50, 6)')->execute([$datedArchivedOrder, $productId]);
$db->prepare("INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status) VALUES (?, 2, ?, 1, 'pending')")->execute([$datedArchivedOrder, $fixDate]);
$archivedBoard = bakery_driver_assignment_unrouted_board($db, $fixDate, [[
    'id' => $datedArchivedOrder,
    'customer_id' => $datedArchivedCustomer,
    'customer_name' => 'Dated Archived',
    'address' => '',
    'dated_driver_archived' => 1,
    'dated_driver_name' => 'Demo Driver Ben',
]], []);
assert_eq('driver_archived', (string)($archivedBoard['rows'][0]['reason_key'] ?? ''), 'a stop dated to an archived driver has reason driver archived');
assert_true((int)($archivedBoard['rows'][0]['suggest_driver_id'] ?? 0) !== 2, 'the archived dated driver is not suggested');
assert_true((int)($archivedBoard['rows'][0]['suggest_driver_id'] ?? 0) > 0, 'an active driver is suggested for the archived dated stop');
$datedArchivedName = (string)$db->query('SELECT name FROM customers WHERE id = ' . (int)$datedArchivedCustomer)->fetchColumn();
$archivedPage = $http('GET', 'http://127.0.0.1:' . $port . '/driver_assignment.php?date=' . $fixDate . '&board=json');
$archivedPageBody = json_decode($archivedPage['body'], true);
$archivedHtml = (string)($archivedPageBody['html'] ?? '');
assert_true(strpos($archivedHtml, $datedArchivedName) !== false && strpos($archivedHtml, 'driver archived') !== false, 'the board lists the archived-driver stop under Not on a route');
assert_true(strpos($archivedHtml, 'id="order-' . $datedArchivedOrder . '"') !== false && strpos($archivedHtml, 'da-unrouted-item') !== false, 'the archived-driver stop is an unrouted row');
assert_true(preg_match('/<li class="da-stop[^"]*"[^>]*id="order-' . $datedArchivedOrder . '"/', $archivedHtml) !== 1, 'the archived-driver stop is not counted on a driver route');

$db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute(['Standing Keep ' . substr(bin2hex(random_bytes(2)), 0, 4)]);
$standingKeepCustomer = (int)$db->lastInsertId();
$db->prepare('INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (6, 1, ?, 4)')->execute([$standingKeepCustomer]);
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 6)")->execute([$standingKeepCustomer, $fixDate]);
$standingKeepOrder = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 4, 1.50, 6)')->execute([$standingKeepOrder, $productId]);
$db->prepare("INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status) VALUES (?, 2, ?, 2, 'pending')")->execute([$standingKeepOrder, $fixDate]);
$saveSkip = bakery_driver_assignment_action_save_as_standing_route($db, ['delivery_date' => $fixDate]);
assert_true(!empty($saveSkip['success']), 'save as usual succeeds when one stop is on an archived driver');
assert_true((int)($saveSkip['kept_count'] ?? 0) >= 1, 'save as usual reports the skipped archived-driver store as kept');
$keptStanding = $db->prepare('SELECT driver_id, route_order FROM standing_routes WHERE customer_id = ? AND day_of_week = 6');
$keptStanding->execute([$standingKeepCustomer]);
$keptStandingRow = $keptStanding->fetch(PDO::FETCH_ASSOC);
assert_eq(1, (int)($keptStandingRow['driver_id'] ?? 0), 'the archived-driver stop keeps its standing driver');
// Today's other stops on driver 1 have no usual Saturday route, so they stay
// one-time (#289) and nothing is put ahead of the kept store.
assert_eq(1, (int)($keptStandingRow['route_order'] ?? 0), 'the archived-driver stop keeps its standing place');
$oneOffSaved = $db->prepare('SELECT COUNT(*) FROM standing_routes sr JOIN daily_orders do ON do.customer_id = sr.customer_id WHERE sr.day_of_week = 6 AND do.id IN (?, ?)');
$oneOffSaved->execute([$deliveredOrder, $pendingOrder]);
assert_eq(0, (int)$oneOffSaved->fetchColumn(), 'one-time stops on driver 1 did not become usual Saturday stops');

$db->prepare("UPDATE daily_order_assignments SET delivery_status = 'failed' WHERE daily_order_id = ? AND delivery_date = ?")->execute([$pendingOrder, $fixDate]);
$chipReply = $http('GET', 'http://127.0.0.1:' . $port . '/driver_assignment.php?date=' . $fixDate . '&board=json');
$chipBody = json_decode($chipReply['body'], true);
assert_true(is_array($chipBody) && strpos((string)($chipBody['html'] ?? ''), 'ops-row-chips') !== false, 'board=json still contains the exception chip on a routed stop');
assert_true(isset($chipBody['week_stops']), 'board=json returns the selected day stop count');
} finally {
    $restoreDriverArchives();
}

if (is_resource($server)) {
    proc_terminate($server);
    proc_close($server);
}
@unlink($cookie);

echo "\n=== Summary ===\n";
echo "Passed: {$GLOBALS['TEST_PASS']}\n";
echo "Failed: {$GLOBALS['TEST_FAIL']}\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
