<?php
/**
 * Route writes keep their promises.
 *
 * A route edit (move, reorder, save as usual) never changes what the bakery
 * makes, never loses a delivered or skipped stop, and never overwrites work
 * done on another screen since this one loaded. Each case names the morning
 * it protects.
 *
 * CLI / bakerysf_test only.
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

/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
bakery_assert_local_test_target($db);

require_once $root . '/includes/driver_assignment_actions.php';
require_once $root . '/includes/standing_route_analysis.php';

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        echo "PASS  $msg\n";
        $pass++;
    } else {
        echo "FAIL  $msg\n";
        $fail++;
    }
};
$assert_eq = static function ($expected, $actual, string $msg) use ($assert): void {
    $ok = $expected === $actual;
    if (!$ok) {
        $msg .= ' (expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true) . ')';
    }
    $assert($ok, $msg);
};
$throws = static function (callable $fn): string {
    try {
        $fn();
    } catch (Throwable $e) {
        return $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
    }
    return '';
};

$date = '2099-09-15';
$weekday = bakery_standing_day_from_date($date);
echo "Test date: $date weekday $weekday\n";

$_SESSION['user_id'] = 1;
$_SESSION['user_role_slug'] = 'administrator';
$_SESSION['user_email'] = 'route-safety@example.test';
$_SESSION['user_display_name'] = 'Route Safety';
$_SESSION['locale'] = 'en';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}

$product = $db->query(
    'SELECT p.id, p.price
     FROM products p
     JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id
     WHERE p.price > 0
     ORDER BY p.id
     LIMIT 1'
)->fetch(PDO::FETCH_ASSOC);
if (!$product) {
    throw new RuntimeException('bakerysf_test lacks a priced product');
}
$productId = (int)$product['id'];
$price = round((float)$product['price'], 2);

$customerIds = [];
$driverIds = [];
$cleanup = static function () use ($db, &$customerIds, &$driverIds, $date): void {
    if ($customerIds !== []) {
        $in = implode(',', array_map('intval', $customerIds));
        $orderIds = $db->query("SELECT id FROM daily_orders WHERE customer_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
        if ($orderIds) {
            $orderIn = implode(',', array_map('intval', $orderIds));
            $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ($orderIn)");
            $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($orderIn)");
            if (table_exists($db, 'operational_events')) {
                $db->exec("DELETE FROM operational_events WHERE daily_order_id IN ($orderIn)");
            }
            $db->exec("DELETE FROM daily_orders WHERE id IN ($orderIn)");
        }
        $db->exec("DELETE FROM standing_orders WHERE customer_id IN ($in)");
        $db->exec("DELETE FROM standing_routes WHERE customer_id IN ($in)");
        foreach (['dated_route_removals', 'dated_route_removal_log'] as $table) {
            if (table_exists($db, $table)) {
                $db->exec("DELETE FROM $table WHERE customer_id IN ($in)");
            }
        }
        if (table_exists($db, 'standing_route_audit')) {
            $db->exec("DELETE FROM standing_route_audit WHERE customer_id IN ($in)");
        }
        if (table_exists($db, 'operational_events')) {
            $db->exec("DELETE FROM operational_events WHERE customer_id IN ($in)");
        }
        $db->exec("DELETE FROM customers WHERE id IN ($in)");
    }
    if ($driverIds !== []) {
        $in = implode(',', array_map('intval', $driverIds));
        if (table_exists($db, 'operational_events')) {
            $db->exec("DELETE FROM operational_events WHERE driver_id IN ($in)");
        }
        $db->exec("DELETE FROM daily_order_assignments WHERE driver_id IN ($in)");
        $db->exec("DELETE FROM standing_routes WHERE driver_id IN ($in)");
        $db->exec("DELETE FROM drivers WHERE id IN ($in)");
    }
};
register_shutdown_function($cleanup);

$newDriver = static function (string $name) use ($db, &$driverIds): int {
    $db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute(['RouteSafety ' . $name]);
    $id = (int)$db->lastInsertId();
    $driverIds[] = $id;
    return $id;
};
$newCustomer = static function (string $name) use ($db, &$customerIds): int {
    $db->prepare(
        'INSERT INTO customers (name, zone, email, address, phone, payment_collection, is_active)
         VALUES (?, ?, ?, ?, ?, ?, 1)'
    )->execute([
        'RouteSafety ' . $name,
        'North Zone',
        strtolower(str_replace(' ', '-', $name)) . '@route-safety.test',
        '1 Route Safety Street',
        '555-0101',
        'signature',
    ]);
    $id = (int)$db->lastInsertId();
    $customerIds[] = $id;
    return $id;
};
$standing = static function (int $customerId, int $qty) use ($db, $productId, $weekday): void {
    $db->prepare(
        'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)'
    )->execute([$customerId, $productId, $weekday, $qty]);
};
$order = static function (int $customerId, int $qty, bool $fillBlocked = false) use ($db, $date, $productId, $price): int {
    $total = round($qty * $price, 2);
    $db->prepare(
        "INSERT INTO daily_orders (customer_id, order_date, status, total_amount, standing_fill_blocked)
         VALUES (?, ?, 'pending', ?, ?)"
    )->execute([$customerId, $date, $total, $fillBlocked ? 1 : 0]);
    $id = (int)$db->lastInsertId();
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?)'
    )->execute([$id, $productId, $qty, $price, $total]);
    return $id;
};
$route = static function (int $orderId, int $driverId, string $status = 'pending', ?string $notes = null) use ($db, $date): int {
    $max = $db->prepare('SELECT COALESCE(MAX(route_order), 0) FROM daily_order_assignments WHERE driver_id = ? AND delivery_date = ?');
    $max->execute([$driverId, $date]);
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status, notes)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$orderId, $driverId, $date, (int)$max->fetchColumn() + 1, $status, $notes]);
    return (int)$db->lastInsertId();
};
$qty = static function (int $orderId) use ($db): int {
    $stmt = $db->prepare('SELECT COALESCE(SUM(quantity), 0) FROM daily_order_items WHERE daily_order_id = ?');
    $stmt->execute([$orderId]);
    return (int)$stmt->fetchColumn();
};
$dayDemand = static function () use ($db, $date, &$customerIds): int {
    $in = implode(',', array_map('intval', $customerIds));
    return (int)$db->query(
        "SELECT COALESCE(SUM(doi.quantity), 0)
         FROM daily_order_items doi JOIN daily_orders do ON do.id = doi.daily_order_id
         WHERE do.order_date = " . $db->quote($date) . " AND do.customer_id IN ($in)"
    )->fetchColumn();
};
$holder = static function (int $orderId) use ($db, $date): array {
    $stmt = $db->prepare('SELECT id, driver_id, delivery_status, notes FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ? ORDER BY id');
    $stmt->execute([$orderId, $date]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
};
$routeIds = static function (int $driverId) use ($db, $date): array {
    $stmt = $db->prepare('SELECT daily_order_id FROM daily_order_assignments WHERE driver_id = ? AND delivery_date = ? ORDER BY route_order');
    $stmt->execute([$driverId, $date]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
};
$standingQty = static function (int $customerId) use ($db, $productId, $weekday): ?int {
    $stmt = $db->prepare('SELECT quantity FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week = ?');
    $stmt->execute([$customerId, $productId, $weekday]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (int)$value;
};

$ana = $newDriver('Ana');
$bob = $newDriver('Bob');
$cruz = $newDriver('Cruz');

// Five stores on Ana's route. Closed is zeroed for the day by the manager
// (all lines 0, fill blocked) while its usual order is 8.
$open1 = $newCustomer('Open One');
$open2 = $newCustomer('Open Two');
$open3 = $newCustomer('Open Three');
$closed = $newCustomer('Closed Today');
$standing($open1, 10);
$standing($open2, 12);
$standing($open3, 14);
$standing($closed, 8);
$o1 = $order($open1, 10);
$o2 = $order($open2, 12);
$o3 = $order($open3, 14);
$oClosed = $order($closed, 0, true);
$route($o1, $ana);
$route($oClosed, $ana);
$route($o2, $ana);
$route($o3, $ana);
$demandBefore = $dayDemand();
$assert_eq(36, $demandBefore, 'setup: 36 pieces ordered for the day (10 + 12 + 14 + closed 0)');

echo "\n=== A route-only edit never changes demand (scenario 18) ===\n";
bakery_driver_reorder_remaining_stops($db, $ana, $date, [$o3, $o2, $oClosed, $o1]);
$assert_eq([$o3, $o2, $oClosed, $o1], $routeIds($ana), 'driver reorder saves the new order');
$assert_eq(0, $qty($oClosed), 'driver reorder keeps the manager zero at 0 (was refilled to 8)');
$assert_eq(36, $dayDemand(), 'driver reorder leaves day demand at 36');

bakery_driver_assign_orders($db, $ana, $date, [
    ['daily_order_id' => $o1, 'route_order' => 1],
    ['daily_order_id' => $oClosed, 'route_order' => 2],
    ['daily_order_id' => $o2, 'route_order' => 3],
    ['daily_order_id' => $o3, 'route_order' => 4],
], 'reorder');
$assert_eq(0, $qty($oClosed), 'manager drag reorder keeps the zero at 0');

$moved = bakery_driver_transfer_assignments($db, [$oClosed, $o2], $bob, $date, $ana);
$assert_eq(2, (int)$moved['transferred_count'], 'two stops move from Ana to Bob');
$assert_eq(0, $qty($oClosed), 'moving the closed store keeps it at 0');
$assert_eq([$oClosed], $moved['empty_order_ids'], 'the move names the closed store as empty');
$assert_eq(36, $dayDemand(), 'moves leave day demand at 36');
$assert_eq([$o1, $o3], $routeIds($ana), 'Ana keeps her other stops, renumbered');
$assert_eq([$oClosed, $o2], $routeIds($bob), 'Bob gets the moved stops at the end of his route');

echo "\n=== A move keeps the stop's record and respects finished work ===\n";
$o4 = $order($newCustomer('Notes Kept'), 5);
$o4Assignment = $route($o4, $ana, 'pending', 'Use back door');
$oDone = $order($newCustomer('Already Delivered'), 6);
$route($oDone, $ana, 'delivered');
$oSkip = $order($newCustomer('Skipped Today'), 7);
$route($oSkip, $ana, 'cancelled');
$oFailed = $order($newCustomer('Failed Once'), 3);
$failedAssignment = $route($oFailed, $ana, 'failed');
$moved = bakery_driver_transfer_assignments($db, [$o4, $oDone, $oSkip, $oFailed], $cruz, $date, $ana);
$assert_eq(2, (int)$moved['transferred_count'], 'only the pending and failed stops move');
$after = $holder($o4);
$assert_eq(1, count($after), 'the moved stop has exactly one assignment');
$assert_eq($o4Assignment, (int)$after[0]['id'], 'the moved stop keeps its assignment id');
$assert_eq('Use back door', (string)$after[0]['notes'], 'the moved stop keeps its notes');
$assert_eq($cruz, (int)$after[0]['driver_id'], 'the moved stop is on Cruz');
$failedAfter = $holder($oFailed);
$assert_eq(1, count($failedAfter), 'the failed stop has one assignment after the move');
$assert($failedAssignment !== (int)$failedAfter[0]['id'], 'the second try gets a fresh row, so a second failure is recorded on its own');
$assert_eq('pending', (string)$failedAfter[0]['delivery_status'], 'the failed stop is pending again for its second try');
$assert_eq($cruz, (int)$failedAfter[0]['driver_id'], 'the second try is on Cruz');
$assert_eq('delivered', (string)$holder($oDone)[0]['delivery_status'], 'the delivered stop stays delivered');
$assert_eq($ana, (int)$holder($oDone)[0]['driver_id'], 'the delivered stop stays with Ana');
$assert_eq('cancelled', (string)$holder($oSkip)[0]['delivery_status'], 'the skipped stop stays skipped');
$assert_eq($ana, (int)$holder($oSkip)[0]['driver_id'], 'the skipped stop stays with Ana');
$reasons = array_column($moved['skipped'], 'reason', 'daily_order_id');
$assert_eq('status_delivered', $reasons[$oDone] ?? '', 'the delivered stop is reported as kept');
$assert_eq('status_cancelled', $reasons[$oSkip] ?? '', 'the skipped stop is reported as kept');
$text = bakery_driver_assignment_skipped_text($db, $moved['skipped']);
$assert(strpos($text, 'Already Delivered') !== false && strpos($text, 'Skipped Today') !== false, 'the manager is told which stores did not move');

echo "\n=== A stale screen never undoes another manager's move (scenarios 11 and 12) ===\n";
// Manager 2 moves Open Three from Ana to Cruz. Manager 1's screen still shows
// it on Ana and drags Ana's route into a new order.
bakery_driver_transfer_assignments($db, [$o3], $cruz, $date, $ana);
$result = bakery_driver_assign_orders($db, $ana, $date, [
    ['daily_order_id' => $o3, 'route_order' => 1],
    ['daily_order_id' => $o1, 'route_order' => 2],
], 'reorder');
$assert_eq($cruz, (int)$holder($o3)[0]['driver_id'], 'the stale reorder leaves Open Three on Cruz');
$assert_eq([$o3], $result['stale_order_ids'], 'the stale reorder reports the stop it did not take');
$assert(in_array($o1, $routeIds($ana), true), 'Ana still has Open One');

// The same stale screen moves Open Three to Bob, believing it is on Ana.
$moved = $throws(static fn() => bakery_driver_transfer_assignments(
    $db, [$o3], $bob, $date, null, false, [$o3 => $ana]
));
$assert($moved !== '', 'a move from a stale screen is refused when nothing else moves');
$assert_eq($cruz, (int)$holder($o3)[0]['driver_id'], 'Open Three is still on Cruz');

// The same click sent twice: the second finds nothing left to move.
bakery_driver_transfer_assignments($db, [$o1], $bob, $date, null, false, [$o1 => $ana]);
$second = $throws(static fn() => bakery_driver_transfer_assignments(
    $db, [$o1], $bob, $date, null, false, [$o1 => $ana]
));
$assert($second !== '', 'a repeated move is refused instead of applied twice');
$assert_eq(1, count($holder($o1)), 'Open One has one assignment after the double submit');
$assert_eq($bob, (int)$holder($o1)[0]['driver_id'], 'Open One is on Bob once');

echo "\n=== The unrouted list never takes a store off another route ===\n";
$late = $newCustomer('Late Add');
$oLate = $order($late, 4);
// Manager 2 routes it to Cruz while manager 1 still sees it unrouted.
$route($oLate, $cruz);
$refused = $throws(static fn() => bakery_driver_assign_orders($db, $ana, $date, [
    ['daily_order_id' => $oLate, 'route_order' => 0],
], 'append', ['expect_unassigned' => true]));
$assert(strpos($refused, 'RouteSafety Cruz') !== false, 'adding an already-routed store names the driver who has it');
$assert_eq($cruz, (int)$holder($oLate)[0]['driver_id'], 'the store stays on Cruz');

// A store left on an archived driver's route is still recoverable.
$gone = $newDriver('Gone');
$orphan = $newCustomer('Orphaned');
$oOrphan = $order($orphan, 9);
$route($oOrphan, $gone);
$db->prepare('UPDATE drivers SET archived = 1 WHERE id = ?')->execute([$gone]);
bakery_driver_assign_orders($db, $ana, $date, [
    ['daily_order_id' => $oOrphan, 'route_order' => 0],
], 'append', ['expect_unassigned' => true]);
$assert_eq($ana, (int)$holder($oOrphan)[0]['driver_id'], 'a stop on an archived driver can be picked up from the unrouted list (scenario 5)');
$assert_eq(1, count($holder($oOrphan)), 'the recovered stop has one assignment');
$assert_eq(9, $qty($oOrphan), 'recovering the stop keeps its 9 pieces');

echo "\n=== A stale edit never deletes a stop it did not show ===\n";
$seen = $routeIds($ana);
$extra = $order($newCustomer('Added Elsewhere'), 2);
$route($extra, $ana);
$refused = $throws(static fn() => bakery_driver_assign_orders($db, $ana, $date, array_map(
    static fn(int $id, int $i): array => ['daily_order_id' => $id, 'route_order' => $i + 1],
    $seen,
    array_keys($seen)
), 'replace', ['seen_order_ids' => $seen]));
$assert($refused !== '', 'saving the edit dialog is refused when the route gained a stop');
$assert(in_array($extra, $routeIds($ana), true), 'the stop added elsewhere is still on the route');

// The edit dialog showed Late Add's neighbour on Ana; someone moved it to
// Cruz since. Saving the dialog must not pull it back.
$movedAway = $order($newCustomer('Moved Away'), 3);
$route($movedAway, $ana);
$seen = $routeIds($ana);
bakery_driver_transfer_assignments($db, [$movedAway], $cruz, $date, $ana);
$refused = $throws(static fn() => bakery_driver_assign_orders($db, $ana, $date, array_map(
    static fn(int $id, int $i): array => ['daily_order_id' => $id, 'route_order' => $i + 1],
    array_values(array_filter($seen, static fn(int $id): bool => $id !== $extra)),
    array_keys(array_values(array_filter($seen, static fn(int $id): bool => $id !== $extra)))
), 'replace', ['seen_order_ids' => $seen]));
$assert(strpos($refused, 'RouteSafety Cruz') !== false, 'saving the edit dialog refuses a stop that moved to Cruz since');
$assert_eq($cruz, (int)$holder($movedAway)[0]['driver_id'], 'the moved stop stays on Cruz');

echo "\n=== The driver survey reorder never refills a zero ===\n";
require_once $root . '/includes/survey_route_order.php';
$sv = $newDriver('Survey');
$svOpen = $order($newCustomer('Survey Open'), 4);
$svClosedCustomer = $newCustomer('Survey Closed');
$standing($svClosedCustomer, 9);
$svClosed = $order($svClosedCustomer, 0, true);
$route($svOpen, $sv);
$route($svClosed, $sv);
$applied = bakery_survey_route_order_apply($db, $sv, $date, [$svClosed, $svOpen]);
$assert(!empty($applied['ok']), 'the survey reorder saves');
$assert_eq(0, $qty($svClosed), 'the survey reorder keeps the closed store at 0 (was refilled to 9)');

echo "\n=== Add stop leaves delivered work alone ===\n";
$deliveredElsewhere = $newCustomer('Delivered By Bob');
$oDelivered = $order($deliveredElsewhere, 6);
$route($oDelivered, $bob, 'delivered');
$refused = $throws(static fn() => bakery_driver_add_customer_to_route($db, $deliveredElsewhere, $ana, $date));
$assert($refused !== '', 'adding a store already delivered by another driver is refused');
$assert_eq('delivered', (string)$holder($oDelivered)[0]['delivery_status'], 'the delivery record is unchanged');
$assert_eq($bob, (int)$holder($oDelivered)[0]['driver_id'], 'the delivery stays with Bob');

echo "\n=== Duplicate stops collapse to one on move ===\n";
$dup = $order($newCustomer('Doubled'), 5);
$route($dup, $ana);
$route($dup, $bob);
bakery_driver_transfer_assignments($db, [$dup], $cruz, $date);
$assert_eq(1, count($holder($dup)), 'a doubled stop ends with one assignment');
$assert_eq($cruz, (int)$holder($dup)[0]['driver_id'], 'and it is on the driver it was moved to');

echo "\n=== A standing driver change never writes standing demand ===\n";
$paused = $newCustomer('Paused Tuesday');
$standing($paused, 0);
$db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)'
)->execute([$paused, $productId, $weekday === 1 ? 2 : 1, 11]);
$db->prepare('INSERT INTO standing_routes (driver_id, customer_id, day_of_week, route_order) VALUES (?, ?, ?, 1)')
    ->execute([$ana, $paused, $weekday]);
bakery_standing_route_save($db, $paused, $bob, $weekday);
$assert_eq(0, $standingQty($paused), 'moving the usual driver keeps the all-zero weekday at 0 (was seeded to 11)');
$newDay = $newCustomer('New Route Day');
$db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)'
)->execute([$newDay, $productId, $weekday === 1 ? 2 : 1, 11]);
bakery_standing_route_save($db, $newDay, $bob, $weekday);
$assert_eq(11, $standingQty($newDay), 'a brand-new route day still starts from the regular order (11)');

echo "\n=== Save as usual route keeps one-time stops one-time (scenario 13) ===\n";
$usual = $newCustomer('Usual Store');
$oneOff = $newCustomer('Catering Once');
$standing($usual, 6);
$db->prepare('INSERT INTO standing_routes (driver_id, customer_id, day_of_week, route_order) VALUES (?, ?, ?, 1)')
    ->execute([$ana, $usual, $weekday]);
$oUsual = $order($usual, 6);
$oOneOff = $order($oneOff, 20);
// Today Bob covers Usual Store, and Catering Once rides along once.
$route($oUsual, $bob);
$route($oOneOff, $bob);
$saved = bakery_driver_assignment_action_save_as_standing_route($db, ['delivery_date' => $date]);
$assert_eq(true, $saved['success'], 'save as usual route succeeds');
$routesFor = static function (int $customerId) use ($db, $weekday): array {
    $stmt = $db->prepare('SELECT driver_id FROM standing_routes WHERE customer_id = ? AND day_of_week = ?');
    $stmt->execute([$customerId, $weekday]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
};
$assert_eq([$bob], $routesFor($usual), 'the usual store now has Bob as its usual driver');
$assert_eq([], $routesFor($oneOff), 'the one-time catering stop did not become a weekly route');
$assert_eq(null, $standingQty($oneOff), 'the one-time stop got no standing order');
$assert(in_array('RouteSafety Catering Once', $saved['one_off_names'], true), 'the manager is told the one-time stop stayed one-time');

echo "\nRoute write safety: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
