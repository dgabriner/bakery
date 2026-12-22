<?php
/**
 * Manager close-out of stops nobody recorded.
 * Usage: php tests/stop_closeout_cases.php
 * Also required from tests/run_route_load_carry_tests.php so CI runs these cases.
 * Database: bakerysf_test only.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
if (!isset($db) || !$db instanceof PDO) {
    require_once $root . '/tests/isolate_test_db.php';
    $db = require $root . '/tests/harness.php';
}
require_once $root . '/includes/auth.php';
require_once $root . '/includes/stop_closeout.php';
require_once $root . '/complete_delivery.php';

$closeoutFail = 0;
$assert = static function (bool $ok, string $label) use (&$closeoutFail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n";
    if (!$ok) {
        $closeoutFail++;
    }
};

$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$yesterday = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
$tooOld = (new DateTimeImmutable($today))->modify('-8 days')->format('Y-m-d');
$window = bakery_stop_closeout_window($today);
$assert($window['end'] === $yesterday, 'the window ends yesterday');
$assert(bakery_stop_closeout_lookback_days() === 7, 'the lookback stays one constant, default 7');

$manager = $db->query(
    "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id
     WHERE r.slug IN ('administrator', 'manager') AND u.is_active = 1
     ORDER BY u.id ASC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$assert(is_array($manager), 'test database has a manager user');
$_SESSION['user_id'] = (int)($manager['id'] ?? 1);
$_SESSION['user_role_slug'] = 'manager';
$_SESSION['user_display_name'] = 'Closeout Manager';

$panId = (int)$db->query(
    "SELECT p.id FROM products p
     JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id
     WHERE LOWER(pl.name) = 'pan dulce' ORDER BY p.id LIMIT 1"
)->fetchColumn();
$otherId = (int)$db->query(
    'SELECT id FROM products WHERE id <> ' . (int)$panId . ' ORDER BY id LIMIT 1'
)->fetchColumn();
$assert($panId > 0 && $otherId > 0, 'fixtures have a pan dulce product and another product');

$prefix = 'StopClose ';
$cleanup = static function () use ($db, $prefix): void {
    $names = $db->prepare('SELECT id FROM customers WHERE name LIKE ?');
    $names->execute([$prefix . '%']);
    $customerIds = array_map('intval', $names->fetchAll(PDO::FETCH_COLUMN));
    $driverNames = $db->prepare('SELECT id FROM drivers WHERE name LIKE ?');
    $driverNames->execute([$prefix . '%']);
    $driverIds = array_map('intval', $driverNames->fetchAll(PDO::FETCH_COLUMN));
    if ($customerIds !== []) {
        $in = implode(',', $customerIds);
        $orderIds = $db->query("SELECT id FROM daily_orders WHERE customer_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
        if ($orderIds) {
            $orderIn = implode(',', array_map('intval', $orderIds));
            $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ($orderIn)");
            $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($orderIn)");
            if (table_exists($db, 'delivery_recovery_cases')) {
                $db->exec("DELETE FROM delivery_recovery_cases WHERE daily_order_id IN ($orderIn)");
            }
            if (table_exists($db, 'operational_events')) {
                $db->exec("DELETE FROM operational_events WHERE daily_order_id IN ($orderIn) OR customer_id IN ($in)");
            }
            $db->exec("DELETE FROM daily_orders WHERE id IN ($orderIn)");
        }
        if (table_exists($db, 'route_carry_forwards')) {
            $db->exec("DELETE FROM route_carry_forwards WHERE customer_id IN ($in)");
        }
        $db->exec("DELETE FROM customers WHERE id IN ($in)");
    }
    if ($driverIds !== []) {
        $driverIn = implode(',', $driverIds);
        $db->exec("DELETE FROM daily_order_assignments WHERE driver_id IN ($driverIn)");
        $db->exec("DELETE FROM drivers WHERE id IN ($driverIn)");
    }
};
register_shutdown_function($cleanup);
$cleanup();

$db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute([$prefix . 'Ana']);
$driverId = (int)$db->lastInsertId();
$route = [];
$insertCustomer = static function (string $name, string $pay = 'cod') use ($db, $prefix): int {
    $db->prepare('INSERT INTO customers (name, zone, is_active, payment_collection) VALUES (?, ?, 1, ?)')
        ->execute([$prefix . $name, 'North Zone', $pay]);
    return (int)$db->lastInsertId();
};
$insertStop = static function (int $customerId, string $date, int $qty, float $price, string $status = 'pending') use ($db, $driverId, $panId, &$route): array {
    $route[$date] = (int)($route[$date] ?? 0) + 1;
    $db->prepare('INSERT INTO daily_orders (customer_id, order_date, driver_id, status, total_amount) VALUES (?, ?, ?, ?, ?)')
        ->execute([$customerId, $date, $driverId, 'pending', round($qty * $price, 2)]);
    $orderId = (int)$db->lastInsertId();
    if ($qty > 0) {
        $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?)')
            ->execute([$orderId, $panId, $qty, $price, round($qty * $price, 2)]);
    }
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([$orderId, $driverId, $date, $route[$date], $status]);
    return ['order_id' => $orderId, 'assignment_id' => (int)$db->lastInsertId()];
};
$listed = static function (array $list): array {
    $ids = [];
    $pieces = [];
    foreach ($list['days'] as $day) {
        foreach ($day['drivers'] as $driverRow) {
            foreach ($driverRow['stops'] as $stopRow) {
                $ids[] = (int)$stopRow['customer_id'];
                $pieces[(int)$stopRow['customer_id']] = (int)$stopRow['planned_pieces'];
            }
        }
    }
    return [$ids, $pieces];
};

$keepStore = $insertCustomer('Keep');
$keepStop = $insertStop($keepStore, $yesterday, 6, 2.50);
$oldStore = $insertCustomer('Too Old');
$oldStop = $insertStop($oldStore, $tooOld, 3, 2.50);
$todayStore = $insertCustomer('Still Today');
$todayStop = $insertStop($todayStore, $today, 3, 2.50);

$creditStore = $insertCustomer('Credit Pieces');
$creditStop = $insertStop($creditStore, $yesterday, 6, 2.50);
$savedSeparate = null;
if (column_exists($db, 'products', 'counted_separately')) {
    $savedSeparate = (int)$db->query('SELECT counted_separately FROM products WHERE id = ' . (int)$otherId)->fetchColumn();
    $db->prepare('UPDATE products SET counted_separately = 1 WHERE id = ?')->execute([$otherId]);
    if (function_exists('bakery_counted_separately_forget')) {
        bakery_counted_separately_forget();
    }
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 2, 4.00, 8.00)')
        ->execute([(int)$creditStop['order_id'], $otherId]);
}
if (column_exists($db, 'daily_order_items', 'is_store_credit')) {
    $creditProduct = (int)$db->query("SELECT id FROM products WHERE name = 'Store credit' LIMIT 1")->fetchColumn();
    if ($creditProduct <= 0) {
        $db->prepare('INSERT INTO products (name, price, description) VALUES (?, 0, ?)')->execute(['Store credit', 'test credit']);
        $creditProduct = (int)$db->lastInsertId();
    }
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit)
         VALUES (?, ?, 2, 2.50, -5.00, 1)'
    )->execute([(int)$creditStop['order_id'], $creditProduct]);
}

$list = bakery_stop_closeout_list($db, $today);
$assert(!empty($list['available']), 'the 7-day close-out list is available');
[$listedIds, $listedPieces] = $listed($list);
$assert(in_array($keepStore, $listedIds, true), 'yesterday\'s unclosed stop is on the 7-day list');
$assert(!in_array($oldStore, $listedIds, true), 'a stop from 8 days ago is not on the list');
$assert(!in_array($todayStore, $listedIds, true), 'today\'s open stop is not on the list');
$assert(($listedPieces[$keepStore] ?? 0) === 6, 'planned pieces are the goods count');
$assert(($listedPieces[$creditStore] ?? 0) === 6, 'credit and counted-separately lines do not add planned pieces');

$html = bakery_stop_closeout_section_html($db, $today, $today);
$assert(strpos($html, 'stop-closeout') !== false, 'the close-out section renders');
$assert(strpos($html, 'stop_closeout_deliver') !== false, 'each stop has a delivered-as-planned button');
$assert(strpos($html, '<details') !== false, 'earlier detail and not-delivered reasons sit in details');
$assert(stripos($html, 'bulk') === false, 'close-out markup has no bulk confirm');
$assert(strpos($html, $yesterday) === false, 'the section does not print a raw ISO date');

$todayRefused = false;
try {
    bakery_stop_closeout_assert_open($db, (int)$todayStop['assignment_id'], $today);
} catch (Throwable $e) {
    $todayRefused = true;
}
$assert($todayRefused, 'today\'s stop is refused');
$oldRefused = false;
try {
    bakery_stop_closeout_assert_open($db, (int)$oldStop['assignment_id'], $today);
} catch (Throwable $e) {
    $oldRefused = true;
}
$assert($oldRefused, 'a stop from 8 days ago is refused');

$deliverStore = $insertCustomer('Deliver COD');
$deliverStop = $insertStop($deliverStore, $yesterday, 6, 2.50);
bakery_stop_closeout_deliver($db, (int)$deliverStop['assignment_id'], [
    'amount_collected' => '15.00',
    'proof_skip_reason' => 'camera_broken',
]);
$saved = $db->prepare('SELECT delivered_pieces, credits_taken_back, amount_collected, status FROM daily_orders WHERE id = ?');
$saved->execute([(int)$deliverStop['order_id']]);
$savedRow = $saved->fetch(PDO::FETCH_ASSOC) ?: [];
$assert((int)($savedRow['delivered_pieces'] ?? 0) === 6, 'delivered-as-planned writes the 6 goods pieces');
$assert((int)($savedRow['credits_taken_back'] ?? -1) === 0, 'delivered-as-planned writes 0 credits');
$assert(abs((float)($savedRow['amount_collected'] ?? 0) - 15.00) < 0.001, 'delivered-as-planned writes the COD cash');
$eventCount = $db->prepare('SELECT COUNT(*) FROM operational_events WHERE daily_order_id = ? AND event_type = ?');
$eventCount->execute([(int)$deliverStop['order_id'], 'delivery_completed']);
$assert((int)$eventCount->fetchColumn() === 1, 'the first close writes one delivery event');
$secondRefused = false;
try {
    bakery_stop_closeout_deliver($db, (int)$deliverStop['assignment_id'], [
        'amount_collected' => '15.00',
        'proof_skip_reason' => 'camera_broken',
    ]);
} catch (Throwable $e) {
    $secondRefused = true;
}
$assert($secondRefused, 'a second deliver is refused');
$eventCount->execute([(int)$deliverStop['order_id'], 'delivery_completed']);
$assert((int)$eventCount->fetchColumn() === 1, 'a second deliver does not write another delivery event');

$prepaidStore = $insertCustomer('Prepaid COD');
$prepaidStop = $insertStop($prepaidStore, $yesterday, 4, 2.50);
if (column_exists($db, 'daily_orders', 'square_invoice_id')) {
    $db->prepare('UPDATE daily_orders SET square_invoice_id = ? WHERE id = ?')
        ->execute(['sq_test_prepaid', (int)$prepaidStop['order_id']]);
    $prepaidHtml = bakery_stop_closeout_section_html($db, $today, $today);
    $assert(strpos($prepaidHtml, 'driver.prepaid_square') !== false || strpos($prepaidHtml, 'prepaid in Square') !== false || strpos($prepaidHtml, 'pagada en Square') !== false, 'a prepaid stop shows the Square prepaid line');
    bakery_stop_closeout_deliver($db, (int)$prepaidStop['assignment_id'], [
        'proof_skip_reason' => 'camera_broken',
    ]);
    $prepaidCash = $db->prepare('SELECT amount_collected, status FROM daily_orders WHERE id = ?');
    $prepaidCash->execute([(int)$prepaidStop['order_id']]);
    $prepaidRow = $prepaidCash->fetch(PDO::FETCH_ASSOC) ?: [];
    $assert((string)($prepaidRow['status'] ?? '') === 'delivered', 'a prepaid COD stop can be closed');
    $assert($prepaidRow['amount_collected'] === null, 'a prepaid COD stop closes with no cash collected');
}

$invoiceStore = $insertCustomer('Already Invoiced');
$invoiceStop = $insertStop($invoiceStore, $yesterday, 4, 2.50);
$db->prepare("UPDATE daily_orders SET status = 'invoiced' WHERE id = ?")->execute([(int)$invoiceStop['order_id']]);
$invoiceRefused = false;
try {
    bakery_stop_closeout_deliver($db, (int)$invoiceStop['assignment_id'], [
        'amount_collected' => '10.00',
        'proof_skip_reason' => 'other',
    ]);
} catch (Throwable $e) {
    $invoiceRefused = true;
}
$assert($invoiceRefused, 'an invoiced stop is refused');

$emptyStore = $insertCustomer('Empty Order');
$emptyStop = $insertStop($emptyStore, $yesterday, 0, 2.50);
$emptyRefused = false;
try {
    bakery_stop_closeout_deliver($db, (int)$emptyStop['assignment_id'], [
        'amount_collected' => '0',
        'proof_skip_reason' => 'other',
    ]);
} catch (Throwable $e) {
    $emptyRefused = true;
}
$assert($emptyRefused, 'an empty order is refused');

$failStore = $insertCustomer('Need Reason');
$failStop = $insertStop($failStore, $yesterday, 4, 2.50);
$reasonBlocked = false;
try {
    bakery_stop_closeout_fail($db, (int)$failStop['assignment_id'], ['reason_code' => '', 'manager_note' => '']);
} catch (Throwable $e) {
    $reasonBlocked = true;
}
$assert($reasonBlocked, 'not-delivered needs a reason');
bakery_stop_closeout_fail($db, (int)$failStop['assignment_id'], [
    'reason_code' => 'access_issue',
    'manager_note' => 'Gate locked',
]);
$failStatus = $db->prepare('SELECT delivery_status FROM daily_order_assignments WHERE id = ?');
$failStatus->execute([(int)$failStop['assignment_id']]);
$assert((string)$failStatus->fetchColumn() === 'failed', 'not-delivered marks the assignment failed');

$carryStore = $insertCustomer('Carry Now');
$carryStop = $insertStop($carryStore, $yesterday, 5, 2.25);
$carried = bakery_stop_closeout_carry($db, (int)$carryStop['assignment_id'], (int)($manager['id'] ?? 1));
$carryTarget = (string)($carried['target_date'] ?? '');
$assert($carryTarget > $today, 'carry targets the next service day after today');
$carryCount = $db->prepare(
    'SELECT COUNT(*) FROM daily_order_assignments doa
     JOIN daily_orders dor ON dor.id = doa.daily_order_id
     WHERE dor.customer_id = ? AND doa.delivery_date = ?'
);
$carryCount->execute([$carryStore, $carryTarget]);
$assert((int)$carryCount->fetchColumn() === 1, 'carry places the pan stop at once');
$carryThenDeliver = false;
try {
    bakery_stop_closeout_deliver($db, (int)$carryStop['assignment_id'], [
        'amount_collected' => '11.25',
        'proof_skip_reason' => 'other',
    ]);
} catch (Throwable $e) {
    $carryThenDeliver = true;
}
$assert($carryThenDeliver, 'deliver after carry is refused');

$_SESSION['user_role_slug'] = 'driver';
$driverBlocked = false;
$driverCode = 0;
try {
    bakery_stop_closeout_handle_post($db, [
        'manager_mutation' => 'stop_closeout_deliver',
        'assignment_id' => (int)$keepStop['assignment_id'],
        'proof_skip_reason' => 'other',
        'amount_collected' => '15.00',
    ]);
} catch (Throwable $e) {
    $driverBlocked = true;
    $driverCode = (int)$e->getCode();
}
$assert($driverBlocked && $driverCode === 403, 'a driver role gets 403');
$_SESSION['user_role_slug'] = 'manager';

if ($savedSeparate !== null) {
    $db->prepare('UPDATE products SET counted_separately = ? WHERE id = ?')->execute([$savedSeparate, $otherId]);
    if (function_exists('bakery_counted_separately_forget')) {
        bakery_counted_separately_forget();
    }
}

echo "\nStop closeout tests: " . ($closeoutFail === 0 ? 'OK' : 'FAILED') . " failures=$closeoutFail\n";
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit($closeoutFail === 0 ? 0 : 1);
}
