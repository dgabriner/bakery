<?php
/**
 * Driver route control stays on the signed-in driver's route for today.
 *
 * Usage: php tests/run_driver_route_control_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

putenv('USE_PROD_DB=false');
$_ENV['USE_PROD_DB'] = 'false';
$_SERVER['USE_PROD_DB'] = 'false';
putenv('DB_NAME=bakerysf_test');
$_ENV['DB_NAME'] = 'bakerysf_test';
$_SERVER['DB_NAME'] = 'bakerysf_test';

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';

/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
bakery_assert_local_test_target($db);
require_once $root . '/includes/driver_route_control.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (function_exists('bakery_set_locale')) {
    bakery_set_locale('en', false);
}

$failures = 0;

function control_assert($expected, $actual, string $label): void
{
    global $failures;
    if ($expected === $actual) {
        echo "PASS  {$label}\n";
        return;
    }
    echo "FAIL  {$label}\n";
    fwrite(STDERR, '  expected ' . var_export($expected, true) . "\n  actual   " . var_export($actual, true) . "\n");
    $failures++;
}

function control_throws(callable $fn, string $needle, string $label): void
{
    try {
        $fn();
        control_assert(true, false, $label);
    } catch (Throwable $e) {
        control_assert(true, strpos($e->getMessage(), $needle) !== false, $label . ' (' . $e->getMessage() . ')');
    }
}

function control_login(int $driverId): void
{
    $_SESSION['user_id'] = 1;
    $_SESSION['user_email'] = 'driver-control@example.test';
    $_SESSION['user_display_name'] = 'Driver Control';
    $_SESSION['user_role_slug'] = 'driver';
    $_SESSION['user_driver_id'] = $driverId;
}

$drivers = $db->query('SELECT id FROM drivers ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
$productId = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
if (count($drivers) < 2 || $productId <= 0) {
    fwrite(STDERR, "FAIL  need two drivers and a product\n");
    exit(1);
}
$driverA = (int)$drivers[0];
$driverB = (int)$drivers[1];
$today = date('Y-m-d');
$yesterday = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');

$stale = $db->query("SELECT id FROM customers WHERE name LIKE 'Control Customer %'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($stale as $staleId) {
    $orders = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ?');
    $orders->execute([(int)$staleId]);
    foreach ($orders->fetchAll(PDO::FETCH_COLUMN) as $staleOrder) {
        $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([(int)$staleOrder]);
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([(int)$staleOrder]);
        $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([(int)$staleOrder]);
    }
    $db->prepare('DELETE FROM customers WHERE id = ?')->execute([(int)$staleId]);
}

$hasOrigin = function_exists('column_exists') && column_exists($db, 'customers', 'sfb_origin');
$insertCustomer = $hasOrigin
    ? $db->prepare('INSERT INTO customers (name, zone, is_active, sfb_origin) VALUES (?, ?, 1, ?)')
    : $db->prepare('INSERT INTO customers (name, zone, is_active) VALUES (?, ?, 1)');
$customerIds = [];
for ($i = 1; $i <= 3; $i++) {
    if ($hasOrigin) {
        $insertCustomer->execute(['Control Customer ' . $i, 'Test', 'human']);
    } else {
        $insertCustomer->execute(['Control Customer ' . $i, 'Test']);
    }
    $customerIds[] = (int)$db->lastInsertId();
}

$createdOrders = [];
$routeOrders = [];
$makeOrder = static function (PDO $db, int $customerId, string $date, int $driverId, string $status, int $productId, int $qty) use (&$createdOrders, &$routeOrders): int {
    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, credits_taken_back)
         VALUES (?, ?, ?, 0, 0)'
    )->execute([$customerId, $date, $status === 'delivered' ? 'delivered' : 'pending']);
    $orderId = (int)$db->lastInsertId();
    $createdOrders[] = $orderId;
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
         VALUES (?, ?, ?, 1, ?)'
    )->execute([$orderId, $productId, $qty, $qty]);
    $routeKey = $driverId . '|' . $date;
    $routeOrders[$routeKey] = ($routeOrders[$routeKey] ?? 80) + 1;
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([$orderId, $driverId, $date, $routeOrders[$routeKey], $status]);
    return $orderId;
};

try {
$pendingA = $makeOrder($db, $customerIds[0], $today, $driverA, 'pending', $productId, 2);
$cancelledA = $makeOrder($db, $customerIds[1], $today, $driverA, 'cancelled', $productId, 1);
$cancelledYesterday = $makeOrder($db, $customerIds[2], $yesterday, $driverA, 'cancelled', $productId, 1);
$cancelledB = $makeOrder($db, $customerIds[0], $yesterday, $driverB, 'cancelled', $productId, 1);
$deliveredA = $makeOrder($db, $customerIds[2], $today, $driverA, 'delivered', $productId, 1);

control_login($driverA);

control_throws(
    static function () use ($db, $pendingA): void {
        bakery_driver_route_control_unskip($db, $pendingA);
    },
    'restore',
    'undo skip rejects a stop that is not skipped'
);
control_throws(
    static function () use ($db, $cancelledYesterday): void {
        bakery_driver_route_control_unskip($db, $cancelledYesterday);
    },
    'today',
    'undo skip rejects another date'
);
control_login($driverB);
control_throws(
    static function () use ($db, $cancelledA): void {
        bakery_driver_route_control_unskip($db, $cancelledA);
    },
    'own route',
    'undo skip rejects another driver route'
);
control_login($driverA);
bakery_driver_route_control_unskip($db, $cancelledA);
$statusStmt = $db->prepare('SELECT delivery_status FROM daily_order_assignments WHERE daily_order_id = ? ORDER BY id DESC LIMIT 1');
$statusStmt->execute([$cancelledA]);
control_assert('pending', (string)$statusStmt->fetchColumn(), 'undo skip restores today\'s cancelled stop');

control_throws(
    static function () use ($db): void {
        bakery_driver_route_control_reopen($db, '2099-01-02', '1');
    },
    'today',
    'reopen rejects another date'
);
control_throws(
    static function () use ($db, $today): void {
        bakery_driver_route_control_reopen($db, $today, '');
    },
    'Confirm',
    'reopen requires confirm'
);

control_throws(
    static function () use ($db, $pendingA): void {
        bakery_driver_route_control_save_quantities($db, $pendingA, [1 => '']);
    },
    'whole number',
    'quantity edit rejects an empty value'
);
control_throws(
    static function () use ($db, $pendingA, $productId): void {
        bakery_driver_route_control_save_quantities($db, $pendingA, [$productId => '-1']);
    },
    'whole number',
    'quantity edit rejects a negative number'
);
control_throws(
    static function () use ($db, $deliveredA, $productId): void {
        bakery_driver_route_control_save_quantities($db, $deliveredA, [$productId => '3']);
    },
    'delivered',
    'quantity edit rejects a delivered stop'
);
// Emptying the stop is the dated decision for the day: it is marked so
// standing never refills it, and a later positive edit clears the mark.
$fillColumn = function_exists('bakery_daily_order_standing_fill_column_ready') && bakery_daily_order_standing_fill_column_ready($db);
$goodsLines = $db->prepare('SELECT product_id FROM daily_order_items WHERE daily_order_id = ? AND quantity > 0');
$goodsLines->execute([$pendingA]);
$emptyAll = [];
foreach ($goodsLines->fetchAll(PDO::FETCH_COLUMN) as $lineProduct) {
    $emptyAll[(int)$lineProduct] = '0';
}
$emptyAll[$productId] = '0';
bakery_driver_route_control_save_quantities($db, $pendingA, $emptyAll);
if ($fillColumn) {
    $blocked = $db->prepare('SELECT standing_fill_blocked FROM daily_orders WHERE id = ?');
    $blocked->execute([$pendingA]);
    control_assert(1, (int)$blocked->fetchColumn(), 'a stop emptied in driver mode is marked so standing does not refill it');
}
bakery_driver_route_control_save_quantities($db, $pendingA, [$productId => '4']);
$qtyStmt = $db->prepare('SELECT quantity FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
$qtyStmt->execute([$pendingA, $productId]);
control_assert(4, (int)$qtyStmt->fetchColumn(), 'quantity edit saves a whole number on today\'s stop');
if ($fillColumn) {
    $blocked->execute([$pendingA]);
    control_assert(0, (int)$blocked->fetchColumn(), 'putting pieces back on the stop clears the mark');
}

// The owner's "Drive as" phone shows these controls so the screen matches the
// driver's. A save still belongs to the driver on the route.
$_SESSION['user_role_slug'] = 'administrator';
control_throws(
    static function () use ($db, $pendingA, $productId): void {
        bakery_driver_route_control_save_quantities($db, $pendingA, [$productId => '9']);
    },
    'own route',
    'quantity edit rejects an administrator previewing the driver phone'
);
$qtyStmt->execute([$pendingA, $productId]);
control_assert(4, (int)$qtyStmt->fetchColumn(), 'the previewing administrator changed nothing');
control_login($driverA);

control_throws(
    static function () use ($db, $deliveredA, $driverB): void {
        bakery_driver_route_control_move($db, $deliveredA, $driverB);
    },
    'Delivered',
    'move rejects a delivered stop'
);
control_login($driverB);
control_throws(
    static function () use ($db, $pendingA, $driverA): void {
        bakery_driver_route_control_move($db, $pendingA, $driverA);
    },
    'own route',
    'move rejects another driver route'
);
control_login($driverA);
bakery_driver_route_control_move($db, $pendingA, $driverB);
$statusStmt->execute([$pendingA]);
$moved = $db->prepare('SELECT driver_id FROM daily_order_assignments WHERE daily_order_id = ? ORDER BY id DESC LIMIT 1');
$moved->execute([$pendingA]);
control_assert($driverB, (int)$moved->fetchColumn(), 'move puts the stop on the other driver for the same date');

control_throws(
    static function () use ($db): void {
        bakery_driver_route_control_turnin($db, '2099-01-03', '5');
    },
    'today',
    'cash turn-in rejects another date'
);
control_throws(
    static function () use ($db, $today): void {
        bakery_driver_route_control_save_load($db, '2099-01-04', [1 => '1']);
    },
    'today',
    'pickup load edit rejects another date'
);
control_throws(
    static function () use ($db, $today): void {
        bakery_driver_route_control_turnin($db, $today, '');
    },
    'amount',
    'cash turn-in rejects an empty amount'
);

$event = $db->prepare(
    "SELECT metadata FROM operational_events
     WHERE event_type = 'driver_stop_moved' AND daily_order_id = ?
     ORDER BY id DESC LIMIT 1"
);
$event->execute([$pendingA]);
$metadata = json_decode((string)$event->fetchColumn(), true);
control_assert(true, is_array($metadata) && isset($metadata['before'], $metadata['after']), 'move writes before and after for the office');

echo "Zero quantity stays dated\n";
if ($hasOrigin) {
    $insertCustomer->execute(['Control Customer zero', 'Test', 'human']);
} else {
    $insertCustomer->execute(['Control Customer zero', 'Test']);
}
$zeroCustomer = (int)$db->lastInsertId();
$customerIds[] = $zeroCustomer;
$zeroUnit = 1.50;
$zeroQtyBefore = 4;
$zeroOrder = $makeOrder($db, $zeroCustomer, $today, $driverA, 'pending', $productId, $zeroQtyBefore);
$db->prepare('UPDATE daily_order_items SET unit_price = ?, line_total = ? WHERE daily_order_id = ? AND product_id = ?')
    ->execute([$zeroUnit, round($zeroQtyBefore * $zeroUnit, 2), $zeroOrder, $productId]);
$beforeMoney = $db->prepare('SELECT quantity, unit_price, line_total FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
$beforeMoney->execute([$zeroOrder, $productId]);
$beforeRow = $beforeMoney->fetch(PDO::FETCH_ASSOC);
control_assert(4, (int)$beforeRow['quantity'], 'before the zero edit the dated quantity is 4');
control_assert(1.50, round((float)$beforeRow['unit_price'], 2), 'before the zero edit the unit price is $1.50');
control_assert(6.00, round((float)$beforeRow['line_total'], 2), 'before the zero edit the line total is $6.00');
bakery_driver_route_control_save_quantities($db, $zeroOrder, [$productId => '0']);
$afterZero = $db->prepare('SELECT id, quantity, unit_price, line_total FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
$afterZero->execute([$zeroOrder, $productId]);
$zeroRow = $afterZero->fetch(PDO::FETCH_ASSOC);
control_assert(true, is_array($zeroRow), 'setting the quantity to 0 keeps the dated line');
control_assert(0, (int)($zeroRow['quantity'] ?? -1), 'the dated quantity is 0');
control_assert(1.50, round((float)($zeroRow['unit_price'] ?? 0), 2), 'the unit price stays $1.50');
control_assert(0.00, round((float)($zeroRow['line_total'] ?? -1), 2), 'after the zero edit the line total is $0.00');
$standingDay = function_exists('bakery_standing_day_from_date') ? bakery_standing_day_from_date($today) : (int)date('N', strtotime($today));
$db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, 8)')
    ->execute([$zeroCustomer, $productId, $standingDay]);
require_once $root . '/includes/daily_order_generation.php';
bakery_generate_daily_orders_from_standing($db, $today, [
    'only_customer_id' => $zeroCustomer,
    'assign_routes' => false,
    'record_event' => false,
]);
$afterSync = $db->prepare('SELECT quantity, unit_price, line_total FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
$afterSync->execute([$zeroOrder, $productId]);
$syncRow = $afterSync->fetch(PDO::FETCH_ASSOC);
control_assert(0, (int)($syncRow['quantity'] ?? -1), 'standing sync leaves the dated quantity at 0');
control_assert(1.50, round((float)($syncRow['unit_price'] ?? 0), 2), 'standing sync leaves the unit price at $1.50');
control_assert(0.00, round((float)($syncRow['line_total'] ?? -1), 2), 'standing sync leaves the line total at $0.00');

echo "Store Pan Dulce price\n";
$panRows = $db->query(
    "SELECT p.id, p.price
     FROM products p
     JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id
     WHERE pl.name = 'Pan Dulce' AND p.price > 0
     ORDER BY p.id
     LIMIT 2"
)->fetchAll(PDO::FETCH_ASSOC);
control_assert(true, count($panRows) >= 1, 'a priced Pan Dulce product exists');
if (count($panRows) >= 1) {
    $panId = (int)$panRows[0]['id'];
    $panCatalog = round((float)$panRows[0]['price'], 2);
    $storePrice = round($panCatalog + 0.50, 2);
    $db->prepare('UPDATE customers SET default_pan_dulce_price = ? WHERE id = ?')->execute([$storePrice, $zeroCustomer]);
    $panOrder = $zeroOrder;
    if ($panId === $productId) {
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?')->execute([$panOrder, $panId]);
    }
    $panBefore = $db->prepare('SELECT COALESCE(SUM(line_total), 0) FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
    $panBefore->execute([$panOrder, $panId]);
    control_assert(0.00, round((float)$panBefore->fetchColumn(), 2), 'before the new line the Pan Dulce dollars are $0.00');
    bakery_driver_route_control_save_quantities($db, $panOrder, [$panId => '3']);
    $panAfter = $db->prepare('SELECT quantity, unit_price, line_total FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
    $panAfter->execute([$panOrder, $panId]);
    $panLine = $panAfter->fetch(PDO::FETCH_ASSOC);
    control_assert(3, (int)($panLine['quantity'] ?? 0), 'the new Pan Dulce quantity is 3');
    control_assert($storePrice, round((float)($panLine['unit_price'] ?? 0), 2), 'the new line uses the store Pan Dulce price');
    control_assert(round(3 * $storePrice, 2), round((float)($panLine['line_total'] ?? 0), 2), 'the new line total is 3 times the store price');
    $doughTypeId = (int)$db->query('SELECT dough_type_id FROM products WHERE id = ' . $panId)->fetchColumn();
    $db->prepare(
        'INSERT INTO products (name, dough_type_id, price, weight_grams, description) VALUES (?, ?, 4.00, 40, ?)'
    )->execute(['Control zero store', $doughTypeId, 'store price 0.00 must not win']);
    $secondId = (int)$db->lastInsertId();
    $db->prepare('UPDATE customers SET default_pan_dulce_price = 0.00 WHERE id = ?')->execute([$zeroCustomer]);
    $secondBefore = $db->prepare('SELECT COALESCE(SUM(line_total), 0) FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
    $secondBefore->execute([$panOrder, $secondId]);
    control_assert(0.00, round((float)$secondBefore->fetchColumn(), 2), 'before the 0.00 store line its dollars are $0.00');
    bakery_driver_route_control_save_quantities($db, $panOrder, [$secondId => '2']);
    $secondAfter = $db->prepare('SELECT unit_price, line_total FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
    $secondAfter->execute([$panOrder, $secondId]);
    $secondLine = $secondAfter->fetch(PDO::FETCH_ASSOC);
    control_assert(4.00, round((float)($secondLine['unit_price'] ?? 0), 2), 'a store price of 0.00 does not replace the $4.00 catalog price');
    control_assert(8.00, round((float)($secondLine['line_total'] ?? 0), 2), 'the 0.00-store line total is 2 times $4.00');
    $db->prepare('DELETE FROM daily_order_items WHERE product_id = ?')->execute([$secondId]);
    $db->prepare('DELETE FROM products WHERE id = ?')->execute([$secondId]);

    echo "Removed line taken at the door\n";
    // The store dropped the Pan Dulce line in the portal: it is kept as
    // 0 pieces at $0 (bakery_daily_order_zero_line). At the door the store
    // takes 6, so the driver enters 6.
    $db->prepare('UPDATE customers SET default_pan_dulce_price = 2.25 WHERE id = ?')->execute([$zeroCustomer]);
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?')->execute([$panOrder, $panId]);
    bakery_daily_order_zero_line($db, $panOrder, $panId, null, 6);
    $removedBefore = $db->prepare('SELECT id, quantity, unit_price, line_total FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
    $removedBefore->execute([$panOrder, $panId]);
    $removedRow = $removedBefore->fetch(PDO::FETCH_ASSOC);
    control_assert(0, (int)($removedRow['quantity'] ?? -1), 'before the door edit the removed line is 0 pieces');
    control_assert(0.00, round((float)($removedRow['unit_price'] ?? -1), 2), 'before the door edit the removed line is $0.00');
    bakery_driver_route_control_save_quantities($db, $panOrder, [$panId => '6']);
    $removedBefore->execute([$panOrder, $panId]);
    $doorRow = $removedBefore->fetch(PDO::FETCH_ASSOC);
    control_assert(6, (int)($doorRow['quantity'] ?? 0), 'the driver raises the removed line to 6');
    control_assert(2.25, round((float)($doorRow['unit_price'] ?? 0), 2), 'the removed line is priced at the store Pan Dulce $2.25');
    control_assert(13.50, round((float)($doorRow['line_total'] ?? 0), 2), '6 x $2.25 = $13.50, not $0.00');

    // A line that already has a real price keeps it (repricing is an owner decision).
    $db->prepare('UPDATE daily_order_items SET quantity = 0, unit_price = 1.75, line_total = 0 WHERE id = ?')
        ->execute([(int)$doorRow['id']]);
    bakery_driver_route_control_save_quantities($db, $panOrder, [$panId => '4']);
    $removedBefore->execute([$panOrder, $panId]);
    $keptRow = $removedBefore->fetch(PDO::FETCH_ASSOC);
    control_assert(1.75, round((float)($keptRow['unit_price'] ?? 0), 2), 'a line priced $1.75 keeps $1.75 when raised');
    control_assert(7.00, round((float)($keptRow['line_total'] ?? 0), 2), '4 x $1.75 = $7.00');

    if (column_exists($db, 'daily_order_items', 'is_no_charge')) {
        $db->prepare('UPDATE daily_order_items SET quantity = 0, unit_price = 0, line_total = 0, is_no_charge = 1 WHERE id = ?')
            ->execute([(int)$keptRow['id']]);
        bakery_driver_route_control_save_quantities($db, $panOrder, [$panId => '2']);
        $removedBefore->execute([$panOrder, $panId]);
        $freeRow = $removedBefore->fetch(PDO::FETCH_ASSOC);
        control_assert(0.00, round((float)($freeRow['unit_price'] ?? -1), 2), 'a no-charge line stays $0.00 when raised');
        control_assert(0.00, round((float)($freeRow['line_total'] ?? -1), 2), 'a no-charge line total stays $0.00');
    }
}

// ---- A stop whose order has no lines still takes pieces ---------------------
// The driver's only stop had no order, so today's pickup load was empty and
// Change quantities had nothing to add. The store's usual products fill it.
$driverPhpSource = (string)file_get_contents($root . '/driver.php');
$usualPos = strpos($driverPhpSource, 'function bakery_driver_route_stop_usual_products(');
control_assert(true, $usualPos !== false, 'driver.php lists each stop\'s usual products');
if ($usualPos !== false && !function_exists('bakery_driver_route_stop_usual_products')) {
    if (preg_match('/\r?\n\}\r?\n/', $driverPhpSource, $usualEndMatch, PREG_OFFSET_CAPTURE, $usualPos) === 1) {
        $usualEnd = (int)$usualEndMatch[0][1] + strlen($usualEndMatch[0][0]);
        eval(substr($driverPhpSource, $usualPos, $usualEnd - $usualPos));
    }
}
$secondProductStmt = $db->prepare('SELECT id FROM products WHERE id <> ? ORDER BY id LIMIT 1');
$secondProductStmt->execute([$productId]);
$secondProductId = (int)$secondProductStmt->fetchColumn();
$unusedProductStmt = $db->prepare('SELECT id FROM products WHERE id NOT IN (?, ?) ORDER BY id LIMIT 1');
$unusedProductStmt->execute([$productId, $secondProductId]);
$unusedProductId = (int)$unusedProductStmt->fetchColumn();
if (function_exists('bakery_driver_route_stop_usual_products') && $secondProductId > 0) {
    if ($hasOrigin) {
        $insertCustomer->execute(['Control Customer Empty', 'Test', 'human']);
    } else {
        $insertCustomer->execute(['Control Customer Empty', 'Test']);
    }
    $emptyCustomer = (int)$db->lastInsertId();
    $customerIds[] = $emptyCustomer;
    $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, 1, 5)')
        ->execute([$emptyCustomer, $productId]);
    $lastWeek = (new DateTimeImmutable($today))->modify('-7 days')->format('Y-m-d');
    $makeOrder($db, $emptyCustomer, $lastWeek, $driverA, 'delivered', $secondProductId, 3);
    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, credits_taken_back)
         VALUES (?, ?, \'pending\', 0, 0)'
    )->execute([$emptyCustomer, $today]);
    $emptyOrder = (int)$db->lastInsertId();
    $createdOrders[] = $emptyOrder;
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, 99, \'pending\')'
    )->execute([$emptyOrder, $driverA, $today]);

    $usualByOrder = bakery_driver_route_stop_usual_products($db, $driverA, $today);
    $usualIds = array_map(static function (array $row): int {
        return (int)$row['product_id'];
    }, $usualByOrder[$emptyOrder] ?? []);
    sort($usualIds);
    $expectedUsual = [$productId, $secondProductId];
    sort($expectedUsual);
    control_assert($expectedUsual, $usualIds, 'an order with no lines offers the store\'s standing and recent products');
    if ($unusedProductId > 0) {
        control_assert(false, in_array($unusedProductId, $usualIds, true), 'a product the store never takes is not offered');
    }
    control_assert([], bakery_driver_route_stop_usual_products($db, $driverB, $today)[$emptyOrder] ?? [], 'another driver\'s route does not list this stop');

    bakery_driver_route_control_save_quantities($db, $emptyOrder, [$productId => '6', $secondProductId => '0']);
    $emptyLines = $db->prepare('SELECT product_id, quantity, unit_price, line_total FROM daily_order_items WHERE daily_order_id = ? ORDER BY product_id');
    $emptyLines->execute([$emptyOrder]);
    $emptyRows = $emptyLines->fetchAll(PDO::FETCH_ASSOC);
    control_assert(1, count($emptyRows), 'saving the usual list adds only the product with pieces');
    control_assert(6, (int)($emptyRows[0]['quantity'] ?? 0), 'the empty order now has the 6 pieces the driver typed');
    control_assert(
        round(6 * (float)($emptyRows[0]['unit_price'] ?? 0), 2),
        round((float)($emptyRows[0]['line_total'] ?? -1), 2),
        'the new line is priced for this customer'
    );
}

} finally {
foreach ($createdOrders as $orderId) {
    $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([$orderId]);
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$orderId]);
    $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$orderId]);
}
if ($createdOrders !== [] && table_exists($db, 'operational_events')) {
    $db->prepare("DELETE FROM operational_events WHERE event_type IN ('driver_stop_moved', 'driver_stop_quantity_changed', 'delivery_unskipped') AND daily_order_id IN (" . implode(',', array_map('intval', $createdOrders)) . ")")->execute();
}
foreach ($customerIds as $customerId) {
    $db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$customerId]);
    $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);
}
}

$source = (string)file_get_contents($root . '/includes/driver_route_control.php')
    . (string)file_get_contents($root . '/includes/customer_order_mutations.php');
control_assert(true, strpos($source, 'bakery_customer_notify_daily_changed') === false || strpos((string)file_get_contents($root . '/includes/driver_route_control.php'), 'bakery_customer_notify') === false, 'driver quantity edits do not call customer notify');
control_assert(true, strpos((string)file_get_contents($root . '/includes/driver_route.js'), "name === 'control'") !== false, 'Back closes the driver control sheet');

// ---- The sheet on a phone (static) ------------------------------------------
$routeJs = (string)file_get_contents($root . '/includes/driver_route.js');
$driverPhp = (string)file_get_contents($root . '/driver.php');
$driverCss = (string)file_get_contents($root . '/css/driver.css');
$navPhp = (string)file_get_contents($root . '/includes/nav.php');
$sheetZ = preg_match('/\.driver-control-sheet \{[^}]*z-index:\s*(\d+)/', $driverCss, $m) ? (int)$m[1] : 0;
$backdropZ = preg_match('/\.driver-control-backdrop \{[^}]*z-index:\s*(\d+)/', $driverCss, $m) ? (int)$m[1] : 0;
control_assert(true, $sheetZ > 1250 && $backdropZ > 1250 && $sheetZ > $backdropZ, 'the sheet and its backdrop sit above the bottom bar, the Navigate dock and an open More menu (' . $backdropZ . ' < ' . $sheetZ . ')');
control_assert(true, strpos($driverPhp, 'id="driverControlBackdrop"') !== false && strpos($driverPhp, 'role="dialog" aria-modal="true" aria-labelledby="driverControlTitle"') !== false, 'the sheet is a dialog with a backdrop');
control_assert(true, strpos($driverPhp, 'class="driver-control-footer"') !== false && preg_match('/\.driver-control-body \{[^}]*overflow-y:\s*auto/', $driverCss) === 1, 'the list scrolls and Save stays at the bottom of the sheet');
control_assert(true, strpos($driverCss, '--driver-control-vh') !== false && strpos($routeJs, 'function syncDriverControlViewport()') !== false, 'the sheet follows the visible screen when the keyboard opens');
control_assert(true, strpos($routeJs, "closeMoreMenuForLayer('control')") !== false, 'opening a sheet from More closes the More menu that covered it');
control_assert(true, strpos($driverPhp, 'id="driverControlStore"') !== false, 'the sheet names the store it is changing');
control_assert(true, strpos($driverPhp, 'function bakery_driver_route_stop_edit_lines(') !== false && strpos($driverPhp, 'data-edit-lines="') !== false && strpos($routeJs, "getAttribute('data-edit-lines')") !== false, 'Change quantities lists the lines at 0, not only the lines with pieces');
control_assert(true, strpos($routeJs, 'id="driverControlAddPick"') !== false && strpos($routeJs, 'function addDriverControlProduct(') !== false, 'Change quantities can add a product from the pickup load');
control_assert(true, strpos($driverPhp, 'data-usual-products="') !== false && strpos($routeJs, "getAttribute('data-usual-products')") !== false && strpos($routeJs, 'canSave = lines.length > 0 || prefilled > 0;') !== false, 'an order with no lines lists the store\'s usual products at 0 and can be saved');
control_assert(true, strpos($routeJs, '(config.load || []).concat(driverControlUsual)') !== false, 'a usual product that is not on the van can be added');
control_assert(true, strpos($routeJs, 'data-control-step') !== false && strpos($routeJs, 'inputmode="numeric"') !== false, 'each count has − and + and a number keypad');
control_assert(true, strpos($routeJs, 'function driverControlButtonsHtml(') !== false, 'a stop card redrawn on the phone keeps Move stop and Change quantities');

// ---- Store-credit lines are not products, and sweep cash ignores them --------
require_once $root . '/includes/order_goods.php';
$driverPhpForLines = (string)file_get_contents($root . '/driver.php');
foreach ([
    'bakery_driver_route_stop_line_rows',
    'bakery_driver_route_stop_lines',
    'bakery_driver_route_stop_edit_lines',
    'bakery_driver_sweep_cash_by_order',
] as $lineFn) {
    if (function_exists($lineFn)) {
        continue;
    }
    $fnPos = strpos($driverPhpForLines, 'function ' . $lineFn . '(');
    if ($fnPos !== false && preg_match('/\r?\n\}\r?\n/', $driverPhpForLines, $fnEndMatch, PREG_OFFSET_CAPTURE, $fnPos) === 1) {
        $fnEnd = (int)$fnEndMatch[0][1] + strlen($fnEndMatch[0][0]);
        eval(substr($driverPhpForLines, $fnPos, $fnEnd - $fnPos));
    }
}
$creditProductId = (int)$db->query("SELECT id FROM products WHERE name = 'Store credit' LIMIT 1")->fetchColumn();
$separateProductId = (int)$db->query('SELECT id FROM products WHERE id <> ' . (int)$productId . ' AND id <> ' . (int)$creditProductId . ' ORDER BY id LIMIT 1')->fetchColumn();
if ($creditProductId > 0 && $separateProductId > 0 && function_exists('bakery_driver_route_stop_lines') && function_exists('bakery_driver_sweep_cash_by_order') && column_exists($db, 'daily_order_items', 'is_store_credit')) {
    $hadSeparate = column_exists($db, 'products', 'counted_separately');
    $separateWas = $hadSeparate
        ? (int)$db->query('SELECT counted_separately FROM products WHERE id = ' . $separateProductId)->fetchColumn()
        : 0;
    if ($hadSeparate) {
        $db->prepare('UPDATE products SET counted_separately = 1 WHERE id = ?')->execute([$separateProductId]);
    }
    if ($hasOrigin) {
        $insertCustomer->execute(['Control Customer Credit', 'Test', 'human']);
    } else {
        $insertCustomer->execute(['Control Customer Credit', 'Test']);
    }
    $creditCustomer = (int)$db->lastInsertId();
    $customerIds[] = $creditCustomer;
    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, credits_taken_back)
         VALUES (?, ?, \'pending\', 8.00, 2)'
    )->execute([$creditCustomer, $today]);
    $creditOrder = (int)$db->lastInsertId();
    $createdOrders[] = $creditOrder;
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit)
         VALUES (?, ?, 6, 2.00, 12.00, 0)'
    )->execute([$creditOrder, $productId]);
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit)
         VALUES (?, ?, 2, 3.00, 6.00, 0)'
    )->execute([$creditOrder, $separateProductId]);
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit)
         VALUES (?, ?, 2, -2.00, -4.00, 1)'
    )->execute([$creditOrder, $creditProductId]);
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, 120, \'pending\')'
    )->execute([$creditOrder, $driverA, $today]);

    $cardLines = bakery_driver_route_stop_lines($db, $driverA, $today);
    $cardNames = array_map(static function (array $line): string {
        return (string)$line[0];
    }, $cardLines[$creditOrder] ?? []);
    $editLines = bakery_driver_route_stop_edit_lines($db, $driverA, $today);
    $editNames = array_map(static function (array $line): string {
        return (string)$line['name'];
    }, $editLines[$creditOrder] ?? []);
    control_assert(false, in_array('Store credit', $cardNames, true), 'a door credit is not a product on the stop card');
    control_assert(false, in_array('Store credit', $editNames, true), 'Change quantities does not offer the store-credit line');
    control_assert(true, in_array($db->query('SELECT name FROM products WHERE id = ' . (int)$productId)->fetchColumn(), $cardNames, true), 'the goods line stays on the stop card');

    $cash = bakery_driver_sweep_cash_by_order($db, [$creditOrder]);
    control_assert(18.00, round((float)($cash[$creditOrder] ?? 0), 2), 'sweep cash is goods plus the separately counted line, not the header and not the credit');
    control_assert(false, abs(((float)($cash[$creditOrder] ?? 0)) - 8.00) < 0.001, 'sweep cash is not the stale order header');

    $db->prepare('UPDATE daily_order_items SET unit_price = NULL WHERE daily_order_id = ? AND product_id = ? AND is_store_credit = 0')
        ->execute([$creditOrder, $productId]);
    bakery_driver_sweep_cash_by_order($db, [$creditOrder]);
    control_assert(true, !empty($GLOBALS['bakery_driver_sweep_needs_sheet'][$creditOrder]), 'a goods line with no unit price sets the needs-sheet flag');

    if ($hadSeparate) {
        $db->prepare('UPDATE products SET counted_separately = ? WHERE id = ?')->execute([$separateWas, $separateProductId]);
    }
    $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([$creditOrder]);
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$creditOrder]);
    $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$creditOrder]);
    $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$creditCustomer]);
} else {
    control_assert(true, false, 'credit-line fixture needs a Store credit product and the cash helper');
}

control_assert(true, strpos($driverPhp, 'name="return_view" id="driverControlReturnView"') !== false && strpos($driverPhp, "\$driverControlReturn['view'] = 'route';") !== false && strpos($routeJs, 'returnView.value = currentRouteView();') !== false, 'a save returns to the list it was made from, not to the Now card');
control_assert(true, strpos($driverPhp, 'class="exception-desk__reported driver-saved-notice"') !== false && preg_match('/body\.driver-workflow-page \.driver-saved-notice \{[^}]*font-weight:\s*750/', $driverCss) === 1, 'the saved confirmation is a readable notice');

// ---- The owner's "Drive as" phone is view-only ------------------------------
control_assert(true, strpos($driverPhp, "\$driverPreviewControls = !\$isAuthenticatedDriver") !== false && strpos($driverPhp, "bakery_admin_craft_preview() === 'driver'") !== false, 'only the Drive as preview turns the view-only controls on');
control_assert(true, strpos($driverPhp, "id=\"driverControlSubmit\"<?php echo \$driverPreviewControls ? ' disabled' : ''; ?>") !== false, 'Save is disabled in the preview');
control_assert(true, strpos($routeJs, 'submit.disabled = !!config.preview') !== false && strpos($routeJs, '(window.__DRIVER_CONTROL__ || {}).preview) event.preventDefault();') !== false, 'the preview never posts a driver change');
control_assert(true, strpos($navPhp, "!empty(\$driverPreviewControls)") !== false, 'the preview shows Edit pickup load in More');
$controlEn = include $root . '/lang/en.php';
$controlEs = include $root . '/lang/es.php';
foreach ([
    'driver.control_preview_note', 'driver.control_step_down', 'driver.control_step_up',
    'driver.qty_add_product', 'driver.qty_add_pick', 'driver.qty_empty_order',
    'driver.qty_no_products', 'driver.load_no_products',
] as $controlKey) {
    control_assert(true, !empty($controlEn[$controlKey]) && !empty($controlEs[$controlKey]), "EN and ES have {$controlKey}");
}

if ($failures > 0) {
    echo "{$failures} failed\n";
    exit(1);
}
echo "driver route control checks passed\n";
exit(0);
