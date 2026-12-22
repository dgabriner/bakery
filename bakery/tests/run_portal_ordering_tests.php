<?php
/**
 * Portal ordering: cut-off, skip/unskip, catalog add, delivered lock, history.
 *
 * Run: php tests/run_portal_ordering_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/portal_command_center.php';
require_once $root . '/includes/auth.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);
bakery_customer_order_ensure_schema($db);

$pass = 0;
$fail = 0;

function portal_order_assert($cond, $msg) {
    global $pass, $fail;
    if ($cond) {
        echo "PASS  $msg\n";
        $pass++;
    } else {
        echo "FAIL  $msg\n";
        $fail++;
    }
}

function portal_order_questions(PDO $db): int {
    return (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
}

$customer = $db->query(
    "SELECT id, name, pricing_tier, default_pan_dulce_price FROM customers
     WHERE portal_enabled = 1 AND is_active = 1 LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if (!$customer) {
    fwrite(STDERR, "No portal-enabled customer found.\n");
    exit(1);
}
$product = $db->query('SELECT id, name, price, wholesale_price FROM products ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
if (!$product) {
    fwrite(STDERR, "No products in database.\n");
    exit(1);
}

$customerId = (int)$customer['id'];
$productId = (int)$product['id'];
$tz = new DateTimeZone('America/Los_Angeles');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

table_exists($db, 'daily_orders');
column_exists($db, 'daily_order_items', 'is_store_credit');
$qBefore = portal_order_questions($db);
$baselineHome = bakery_portal_cmd_home_deliveries($db, $customerId);
$homeStatements = portal_order_questions($db) - $qBefore - 1;
echo "NOTE  Home statements after change: {$homeStatements}\n";
portal_order_assert($homeStatements <= 20, 'Home stays batched (statements ' . $homeStatements . ')');

$cardDate = $baselineHome['next']['date'] ?? date('Y-m-d', strtotime('+1 day'));
$qBefore = portal_order_questions($db);
$ctx = bakery_portal_cmd_assert_delivery_date($db, $customerId, $cardDate);
bakery_portal_cmd_build_delivery_card($db, $customerId, $cardDate, $ctx);
$deliveryStatements = portal_order_questions($db) - $qBefore - 1;
echo "NOTE  Delivery screen statements after change: {$deliveryStatements}\n";
portal_order_assert($deliveryStatements <= 25, 'Delivery screen stays bounded (statements ' . $deliveryStatements . ')');

$deliveryDate = '2026-12-30';
$beforeCutoff = new DateTimeImmutable('2026-12-29 11:59:00', $tz);
$atCutoff = new DateTimeImmutable('2026-12-29 12:00:00', $tz);
$onDeliveryDay = new DateTimeImmutable('2026-12-30 08:00:00', $tz);

portal_order_assert(bakery_portal_order_is_open($deliveryDate, $beforeCutoff) === true, 'Open at 11:59 the day before');
portal_order_assert(bakery_portal_order_is_open($deliveryDate, $atCutoff) === false, 'Closed at 12:00 the day before');
portal_order_assert(bakery_portal_order_is_open($deliveryDate, $onDeliveryDay) === false, 'Closed on the delivery day');
portal_order_assert(bakery_portal_order_cutoff($deliveryDate)->format('Y-m-d H:i') === '2026-12-29 12:00', 'Cut-off is noon the day before');
portal_order_assert(bakery_portal_catalog_next_quantity(24, 12) === 36, 'Catalog add 12 to 24 gives 36');

$openDate = date('Y-m-d', strtotime('+10 days'));
while (!bakery_portal_order_is_open($openDate)) {
    $openDate = date('Y-m-d', strtotime($openDate . ' +1 day'));
}
$today = date('Y-m-d');

$standingDay = bakery_standing_day_from_date($openDate);
$originalStanding = bakery_customer_standing_qty($db, $customerId, $productId, $standingDay);
bakery_customer_save_standing_line($db, $customer, $productId, $standingDay, 20);

bakery_customer_save_daily_line($db, $customer, $openDate, $productId, 24);
$saved = bakery_customer_daily_order_row($db, $customerId, $openDate);
$savedQty = 0;
if ($saved) {
    foreach (bakery_customer_daily_items($db, (int)$saved['id']) as $line) {
        if ((int)$line['product_id'] === $productId) {
            $savedQty = (int)$line['quantity'];
        }
    }
}
portal_order_assert($savedQty === 24, 'Open delivery save writes quantity 24');

$catalogNext = bakery_portal_catalog_next_quantity($savedQty, 12);
bakery_customer_save_daily_line($db, $customer, $openDate, $productId, $catalogNext);
$afterAdd = 0;
foreach (bakery_customer_daily_items($db, (int)$saved['id']) as $line) {
    if ((int)$line['product_id'] === $productId) {
        $afterAdd = (int)$line['quantity'];
    }
}
portal_order_assert($afterAdd === 36, 'Catalog add stores 36');

$notifyBefore = 0;
if (table_exists($db, 'customer_notifications')) {
    $nStmt = $db->prepare('SELECT COUNT(*) FROM customer_notifications WHERE customer_id = ?');
    $nStmt->execute([$customerId]);
    $notifyBefore = (int)$nStmt->fetchColumn();
}
$auditBefore = 0;
if (table_exists($db, 'field_audit')) {
    $auditBefore = (int)$db->query('SELECT COUNT(*) FROM field_audit')->fetchColumn();
}
bakery_customer_save_daily_line($db, $customer, $openDate, $productId, 40);
$notifyAfter = $notifyBefore;
if (table_exists($db, 'customer_notifications')) {
    $nStmt->execute([$customerId]);
    $notifyAfter = (int)$nStmt->fetchColumn();
}
$auditAfter = $auditBefore;
if (table_exists($db, 'field_audit')) {
    $auditAfter = (int)$db->query('SELECT COUNT(*) FROM field_audit')->fetchColumn();
}
$finalQty = 0;
foreach (bakery_customer_daily_items($db, (int)$saved['id']) as $line) {
    if ((int)$line['product_id'] === $productId) {
        $finalQty = (int)$line['quantity'];
    }
}
portal_order_assert($finalQty === 40, 'Final quantity save writes 40 once');
portal_order_assert($notifyAfter - $notifyBefore <= 1, 'One final quantity write creates at most one notification');
portal_order_assert($auditAfter - $auditBefore <= 2, 'One final quantity write creates a bounded audit trail');

$skipDate = date('Y-m-d', strtotime($openDate . ' +7 days'));
bakery_customer_save_standing_line($db, $customer, $productId, bakery_standing_day_from_date($skipDate), 20);
bakery_customer_ensure_daily_order($db, $customer, $skipDate);
bakery_customer_skip_delivery($db, $customer, $skipDate, 'portal ordering test');
portal_order_assert(bakery_customer_delivery_is_skipped($db, $customerId, $skipDate), 'Skip is recorded');

$home = bakery_portal_cmd_home_deliveries($db, $customerId);
$homeDates = [];
if (!empty($home['next']['date'])) {
    $homeDates[] = $home['next']['date'];
}
foreach ($home['upcoming'] as $card) {
    $homeDates[] = $card['date'];
}
portal_order_assert(!in_array($skipDate, $homeDates, true), 'Skipped date is not Upcoming on Home');
if (!empty($home['next'])) {
    portal_order_assert(($home['next']['status']['key'] ?? '') !== 'skipped', 'Home next delivery is not a skipped day');
}

$catalogDates = array_column(bakery_portal_upcoming_deliveries($db, $customerId, $customer, 21), 'date');
portal_order_assert(!in_array($skipDate, $catalogDates, true), 'Skipped date is not offered by the catalog');

$assignCountBefore = 0;
$skipOrder = bakery_customer_daily_order_row($db, $customerId, $skipDate);
if ($skipOrder && table_exists($db, 'daily_order_assignments')) {
    $aStmt = $db->prepare('SELECT COUNT(*) FROM daily_order_assignments WHERE daily_order_id = ?');
    $aStmt->execute([(int)$skipOrder['id']]);
    $assignCountBefore = (int)$aStmt->fetchColumn();
}

bakery_customer_unskip_delivery($db, $customer, $skipDate);
$restored = 0;
$restoredOrder = bakery_customer_daily_order_row($db, $customerId, $skipDate);
if ($restoredOrder) {
    foreach (bakery_customer_daily_items($db, (int)$restoredOrder['id']) as $line) {
        if ((int)$line['product_id'] === $productId) {
            $restored = (int)$line['quantity'];
        }
    }
}
portal_order_assert($restored === 20, 'Unskip restores standing quantity 20');
portal_order_assert(!bakery_customer_delivery_is_skipped($db, $customerId, $skipDate), 'Unskip clears the skip row');

if ($skipOrder && table_exists($db, 'daily_order_assignments')) {
    $aStmt->execute([(int)$skipOrder['id']]);
    portal_order_assert((int)$aStmt->fetchColumn() === $assignCountBefore, 'Portal skip/unskip does not delete the driver stop');
}

$closedCustomerDate = $today;
$customerBlocked = false;
try {
    bakery_customer_save_daily_line($db, $customer, $closedCustomerDate, $productId, 9);
} catch (Throwable $e) {
    $customerBlocked = true;
}
portal_order_assert($customerBlocked, 'Customer cannot edit a delivery whose cut-off has passed');

$staffUser = $db->query(
    "SELECT u.id, r.slug FROM users u JOIN roles r ON r.id = u.role_id
     WHERE r.slug IN ('administrator', 'manager') ORDER BY u.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
portal_order_assert(!empty($staffUser['id']), 'Fixture has a staff user who can override the cut-off');
$_SESSION['user_id'] = (int)$staffUser['id'];
$_SESSION['user_role_slug'] = (string)$staffUser['slug'];
$_SESSION['user_email'] = 'staff@example.test';
$_SESSION['user_display_name'] = 'Staff';
$staffSaved = false;
try {
    bakery_customer_ensure_daily_order($db, $customer, $closedCustomerDate);
    bakery_customer_save_daily_line($db, $customer, $closedCustomerDate, $productId, 7);
    $staffSaved = true;
} catch (Throwable $e) {
    echo 'NOTE  staff save: ' . $e->getMessage() . "\n";
}
portal_order_assert($staffSaved, 'Staff can still edit after the cut-off');
$actor = bakery_portal_actor_options();
portal_order_assert(($actor['actor_role'] ?? '') === (string)$staffUser['slug'] && (int)($actor['actor_user_id'] ?? 0) === (int)$staffUser['id'], 'Staff writes are logged as staff');
unset($_SESSION['user_id'], $_SESSION['user_role_slug'], $_SESSION['user_email'], $_SESSION['user_display_name']);

$deliveredDate = '2026-08-03';
$deliveredOrder = bakery_customer_daily_order_row($db, $customerId, $deliveredDate);
$createdDeliveredOrder = false;
$originalDeliveredStatus = $deliveredOrder['status'] ?? null;
if (!$deliveredOrder) {
    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, delivery_order_total, delivery_confirmed_at)
         VALUES (?, ?, \'delivered\', 42.50, 42.50, ?)'
    )->execute([$customerId, $deliveredDate, $deliveredDate . ' 10:00:00']);
    $deliveredOrder = bakery_customer_daily_order_row($db, $customerId, $deliveredDate);
    $createdDeliveredOrder = true;
}
$deliveredId = (int)$deliveredOrder['id'];
$beforeLine = $db->prepare(
    'SELECT quantity, unit_price, line_total FROM daily_order_items WHERE daily_order_id = ? AND product_id = ? LIMIT 1'
);
$beforeLine->execute([$deliveredId, $productId]);
$beforeItem = $beforeLine->fetch(PDO::FETCH_ASSOC);
$createdDeliveredLine = false;
if (!$beforeItem) {
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, delivered_quantity)
         VALUES (?, ?, 10, 4.25, 42.50, 10)'
    )->execute([$deliveredId, $productId]);
    $beforeLine->execute([$deliveredId, $productId]);
    $beforeItem = $beforeLine->fetch(PDO::FETCH_ASSOC);
    $createdDeliveredLine = true;
}
$totalStmt = $db->prepare('SELECT status, total_amount, delivery_order_total, delivery_confirmed_at FROM daily_orders WHERE id = ?');
$totalStmt->execute([$deliveredId]);
$originalDeliveredRow = $totalStmt->fetch(PDO::FETCH_ASSOC);
$db->prepare(
    "UPDATE daily_orders SET status = 'delivered', delivery_confirmed_at = COALESCE(delivery_confirmed_at, ?),
            delivery_order_total = COALESCE(delivery_order_total, total_amount)
     WHERE id = ?"
)->execute([$deliveredDate . ' 10:00:00', $deliveredId]);
$totalStmt->execute([$deliveredId]);
$beforeTotals = $totalStmt->fetch(PDO::FETCH_ASSOC);

$deliveredRefused = false;
try {
    bakery_customer_save_daily_line($db, $customer, $deliveredDate, $productId, 99);
} catch (Throwable $e) {
    $deliveredRefused = true;
}
$beforeLine->execute([$deliveredId, $productId]);
$afterItem = $beforeLine->fetch(PDO::FETCH_ASSOC);
$totalStmt->execute([$deliveredId]);
$afterTotals = $totalStmt->fetch(PDO::FETCH_ASSOC);
portal_order_assert($deliveredRefused, 'Portal save on a delivered line is refused');
portal_order_assert((int)$afterItem['quantity'] === (int)$beforeItem['quantity'], 'Delivered quantity stays ' . (int)$beforeItem['quantity']);
portal_order_assert((float)$afterItem['unit_price'] === (float)$beforeItem['unit_price'], 'Delivered unit price stays ' . $beforeItem['unit_price']);
portal_order_assert((float)$afterTotals['total_amount'] === (float)$beforeTotals['total_amount'], 'Delivered order total stays ' . $beforeTotals['total_amount']);
portal_order_assert(
    (float)($afterTotals['delivery_order_total'] ?? 0) === (float)($beforeTotals['delivery_order_total'] ?? 0),
    'Invoice snapshot total stays ' . ($beforeTotals['delivery_order_total'] ?? 'null')
);

$historyDate = '2026-07-15';
$db->prepare('DELETE FROM daily_orders WHERE customer_id = ? AND order_date = ?')->execute([$customerId, $historyDate]);
$db->prepare(
    'INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, \'delivered\', 12.00)'
)->execute([$customerId, $historyDate]);
$historyOrderId = (int)$db->lastInsertId();
$driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
$driverId2 = (int)$db->query('SELECT id FROM drivers ORDER BY id DESC LIMIT 1')->fetchColumn();
if ($driverId > 0 && table_exists($db, 'daily_order_assignments')) {
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, 90, \'delivered\')'
    )->execute([$historyOrderId, $driverId, $historyDate]);
    if ($driverId2 > 0 && $driverId2 !== $driverId) {
        $db->prepare(
            'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
             VALUES (?, ?, ?, 91, \'pending\')'
        )->execute([$historyOrderId, $driverId2, date('Y-m-d', strtotime($historyDate . ' +1 day'))]);
    }
}
$history = bakery_portal_cmd_history_search($db, $customerId, [
    'start_date' => $historyDate,
    'end_date' => $historyDate,
    'limit' => 30,
]);
$historyDates = array_column($history['rows'], 'date');
portal_order_assert(count($historyDates) === 1, 'History returns one row for a carried order date');
portal_order_assert(($historyDates[0] ?? '') === $historyDate, 'History row date is the delivery date');

$confirm = bakery_customer_format_confirmation([
    'date' => $openDate,
    'product_name' => 'Test',
    'old_quantity' => 20,
    'new_quantity' => 24,
    'regular_quantity' => 20,
], 'delivery');
$remain = $confirm['lines'][1] ?? '';
portal_order_assert(strpos($remain, ':day') === false, 'Delivery confirmation fills the weekday placeholder');

$pauseWeek = bakery_week_start_monday(date('Y-m-d', strtotime('+21 days')));
bakery_customer_pause_week($db, $customer, $pauseWeek, 'ordering test');
portal_order_assert(bakery_customer_week_is_paused($db, $customerId, $pauseWeek), 'Checked week pause writes the pause');
bakery_customer_unpause_week($db, $customer, $pauseWeek);
portal_order_assert(!bakery_customer_week_is_paused($db, $customerId, $pauseWeek), 'Checked week unpause removes the pause');

// Cleanup test artifacts created on future dates.
foreach ([$openDate, $skipDate, $closedCustomerDate] as $cleanDate) {
    $row = bakery_customer_daily_order_row($db, $customerId, $cleanDate);
    if ($row && $cleanDate !== '2026-08-03') {
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([(int)$row['id']]);
        $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([(int)$row['id']]);
    }
}
$db->prepare('DELETE FROM customer_delivery_skips WHERE customer_id = ? AND skip_date = ?')->execute([$customerId, $skipDate]);
if ($originalStanding > 0) {
    bakery_customer_save_standing_line($db, $customer, $productId, $standingDay, $originalStanding);
}
$db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([$historyOrderId]);
$db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$historyOrderId]);
if (!empty($createdDeliveredLine)) {
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?')->execute([$deliveredId, $productId]);
}
if (!empty($createdDeliveredOrder)) {
    $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$deliveredId]);
} elseif (!empty($originalDeliveredRow)) {
    $db->prepare('UPDATE daily_orders SET status = ?, delivery_confirmed_at = ?, delivery_order_total = ?, total_amount = ? WHERE id = ?')
        ->execute([
            $originalDeliveredRow['status'],
            $originalDeliveredRow['delivery_confirmed_at'],
            $originalDeliveredRow['delivery_order_total'],
            $originalDeliveredRow['total_amount'],
            $deliveredId,
        ]);
}

echo "\nDone: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
