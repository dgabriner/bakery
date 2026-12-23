<?php
/**
 * Build route plan keeps what the manager did by hand for that date.
 *
 * Scenarios from the route command center brief (#289): 3 a customer cancels
 * the whole day, 13 a recurring assignment changed for one day only,
 * 14 a route rebuilt after manual changes. Dated beats standing.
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
require_once $root . '/includes/route_stop_changes.php';

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $msg . "\n";
    $ok ? $pass++ : $fail++;
};
$assert_eq = static function ($expected, $actual, string $msg) use ($assert): void {
    $ok = $expected === $actual;
    if (!$ok) {
        $msg .= ' (expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true) . ')';
    }
    $assert($ok, $msg);
};

if (!bakery_route_stop_changes_ready($db)) {
    $db->exec((string)file_get_contents($root . '/database/schema/138_route_stop_changes.sql'));
    bakery_forget_table_exists('route_stop_changes');
}

$date = '2099-11-03';
$weekday = bakery_standing_day_from_date($date);
$_SESSION['user_id'] = 1;
$_SESSION['user_role_slug'] = 'administrator';
$_SESSION['locale'] = 'en';

$productId = (int)$db->query(
    'SELECT p.id FROM products p JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id WHERE p.price > 0 ORDER BY p.id LIMIT 1'
)->fetchColumn();

// Only this suite's stores take part: the fixture stores sit out this weekday.
$parked = $db->prepare('SELECT id, driver_id, customer_id, day_of_week, route_order FROM standing_routes WHERE day_of_week = ?');
$parked->execute([$weekday]);
$parkedRows = $parked->fetchAll(PDO::FETCH_ASSOC);
$db->prepare('DELETE FROM standing_routes WHERE day_of_week = ?')->execute([$weekday]);

$customerIds = [];
$driverIds = [];
register_shutdown_function(static function () use ($db, &$customerIds, &$driverIds, $parkedRows): void {
    if ($customerIds !== []) {
        $in = implode(',', array_map('intval', $customerIds));
        $orders = $db->query("SELECT id FROM daily_orders WHERE customer_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
        if ($orders) {
            $oin = implode(',', array_map('intval', $orders));
            $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ($oin)");
            $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($oin)");
            $db->exec("DELETE FROM route_stop_changes WHERE daily_order_id IN ($oin)");
            if (table_exists($db, 'operational_events')) {
                $db->exec("DELETE FROM operational_events WHERE daily_order_id IN ($oin)");
            }
            $db->exec("DELETE FROM daily_orders WHERE id IN ($oin)");
        }
        foreach (['dated_route_removal_log', 'dated_route_removals', 'standing_orders', 'standing_routes'] as $table) {
            if (table_exists($db, $table)) {
                $db->exec("DELETE FROM $table WHERE customer_id IN ($in)");
            }
        }
        if (table_exists($db, 'operational_events')) {
            $db->exec("DELETE FROM operational_events WHERE customer_id IN ($in)");
        }
        $db->exec("DELETE FROM customers WHERE id IN ($in)");
    }
    if ($driverIds !== []) {
        $din = implode(',', array_map('intval', $driverIds));
        $db->exec("DELETE FROM daily_order_assignments WHERE driver_id IN ($din)");
        $db->exec("DELETE FROM drivers WHERE id IN ($din)");
    }
    $restore = $db->prepare('INSERT INTO standing_routes (id, driver_id, customer_id, day_of_week, route_order) VALUES (?, ?, ?, ?, ?)');
    foreach ($parkedRows as $row) {
        $restore->execute([$row['id'], $row['driver_id'], $row['customer_id'], $row['day_of_week'], $row['route_order']]);
    }
});

$newDriver = static function (string $name) use ($db, &$driverIds): int {
    $db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute(['Rebuild ' . $name]);
    $id = (int)$db->lastInsertId();
    $driverIds[] = $id;
    return $id;
};
$usualStore = static function (string $name, int $driverId, int $position, int $qty) use ($db, $weekday, $productId, &$customerIds): int {
    $db->prepare('INSERT INTO customers (name, zone, email, address, phone, payment_collection, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)')
        ->execute(['Rebuild ' . $name, 'North Zone', strtolower(str_replace(' ', '-', $name)) . '@rebuild.test', '1 Rebuild St', '555-0103', 'signature']);
    $id = (int)$db->lastInsertId();
    $customerIds[] = $id;
    $db->prepare('INSERT INTO standing_routes (driver_id, customer_id, day_of_week, route_order) VALUES (?, ?, ?, ?)')
        ->execute([$driverId, $id, $weekday, $position]);
    $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)')
        ->execute([$id, $productId, $weekday, $qty]);
    return $id;
};
$orderOf = static function (int $customerId) use ($db, $date): int {
    $stmt = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ?');
    $stmt->execute([$customerId, $date]);
    return (int)$stmt->fetchColumn();
};
$driverOf = static function (int $customerId) use ($db, $date, $orderOf): ?int {
    $stmt = $db->prepare('SELECT driver_id FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ?');
    $stmt->execute([$orderOf($customerId), $date]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (int)$value;
};
$qty = static function (int $customerId) use ($db, $orderOf): int {
    $stmt = $db->prepare('SELECT COALESCE(SUM(quantity), 0) FROM daily_order_items WHERE daily_order_id = ?');
    $stmt->execute([$orderOf($customerId)]);
    return (int)$stmt->fetchColumn();
};

$ana = $newDriver('Ana');
$bob = $newDriver('Bob');
$s1 = $usualStore('One', $ana, 1, 10);
$s2 = $usualStore('Two', $ana, 2, 12);
$s3 = $usualStore('Three', $bob, 1, 14);
$s4 = $usualStore('Four', $bob, 2, 8);

echo "\n=== First build follows the usual routes ===\n";
$built = bakery_driver_assign_from_standing_routes($db, $date);
$assert_eq(4, $built['stop_count'], 'four stops built');
$assert_eq($ana, $driverOf($s2), 'Two is on Ana as usual');

echo "\n=== A one-day move survives a rebuild (scenarios 13 and 14) ===\n";
$changeSet = bakery_route_change_set_id(null);
bakery_driver_transfer_assignments($db, [$orderOf($s2)], $bob, $date, $ana, false, [], $changeSet);
$assert_eq($bob, $driverOf($s2), 'Two is moved to Bob for this date');
$rebuilt = bakery_driver_assign_from_standing_routes($db, $date);
$assert_eq($bob, $driverOf($s2), 'after Build route plan, Two is still on Bob (dated beats standing)');
$assert_eq([$orderOf($s2)], $rebuilt['kept_by_hand_order_ids'], 'the rebuild reports the stop it kept');
$usualDriver = $db->prepare('SELECT driver_id FROM standing_routes WHERE customer_id = ? AND day_of_week = ?');
$usualDriver->execute([$s2, $weekday]);
$assert_eq($ana, (int)$usualDriver->fetchColumn(), 'the usual route still has Two on Ana (one day only)');
$message = bakery_driver_assignment_action_create_orders_and_assign($db, ['delivery_date' => $date])['message'];
$assert(strpos($message, 'Rebuild Two') !== false, 'the build message names the stop kept where it was moved');

echo "\n=== Undo hands the stop back to the usual route ===\n";
bakery_route_change_set_undo($db, $changeSet);
$assert_eq($ana, $driverOf($s2), 'undo puts Two back on Ana');
bakery_driver_assign_from_standing_routes($db, $date);
$assert_eq($ana, $driverOf($s2), 'a rebuild after undo follows the usual route');

echo "\n=== A store that cancels the whole day keeps its zero (scenario 3) ===\n";
$o4 = $orderOf($s4);
$db->prepare('UPDATE daily_order_items SET quantity = 0, line_total = 0 WHERE daily_order_id = ?')->execute([$o4]);
$db->prepare('UPDATE daily_orders SET standing_fill_blocked = 1, total_amount = 0 WHERE id = ?')->execute([$o4]);
bakery_driver_assign_from_standing_routes($db, $date);
$assert_eq(0, $qty($s4), 'the cancelled store keeps 0 pieces after a rebuild');
$assert_eq(10 + 12 + 14, $qty($s1) + $qty($s2) + $qty($s3), 'the other stores keep their pieces');

echo "\n=== A started route still refuses a rebuild ===\n";
$db->prepare("UPDATE daily_order_assignments SET delivery_status = 'delivered' WHERE daily_order_id = ? AND delivery_date = ?")
    ->execute([$orderOf($s1), $date]);
$refused = '';
try {
    bakery_driver_assign_from_standing_routes($db, $date);
} catch (Throwable $e) {
    $refused = $e->getMessage();
}
$assert($refused !== '', 'Build route plan is refused once a stop is delivered');
$assert_eq($ana, $driverOf($s1), 'the delivered stop is untouched');

echo "\nRoute rebuild: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
