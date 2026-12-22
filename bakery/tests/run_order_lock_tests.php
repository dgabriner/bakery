<?php
/**
 * Delivered and invoiced Daily Orders stay true.
 *
 * Delivered lines keep the booked unit price. Invoiced orders refuse writes
 * and change only through a credit request. Totals follow allowed delivered edits.
 *
 * Usage: php tests/run_order_lock_tests.php
 * Database: bakerysf_test only. Never Staging or Live.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';

/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
bakery_assert_local_test_target($db);

require_once $root . '/includes/auth.php';
require_once $root . '/includes/customer_portal.php';
require_once $root . '/includes/operational_timeline.php';
require_once $root . '/includes/daily_orders_actions.php';
require_once $root . '/includes/demand_review.php';
require_once $root . '/includes/pan_dulce_standards.php';
require_once $root . '/includes/customer_delivery_issues.php';
require_once $root . '/includes/zazie_weekly_sheet.php';
require_once $root . '/includes/billing_header.php';
require_once $root . '/includes/daily_order_generation.php';
require_once $root . '/includes/daily_order_skip.php';

if (function_exists('bakery_set_locale')) {
    $GLOBALS['bakery_i18n_catalog'] = null;
    bakery_set_locale('en', false);
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function ol_money(float $expected, $actual, string $message): void
{
    $actualFloat = $actual === null ? 0.0 : (float)$actual;
    assert_true(abs($expected - $actualFloat) < 0.005, $message . " (expected={$expected} actual={$actualFloat})");
}

function ol_line(PDO $db, int $orderId, int $productId): ?array
{
    $stmt = $db->prepare(
        'SELECT id, quantity, unit_price, line_total, delivered_quantity
         FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?'
    );
    $stmt->execute([$orderId, $productId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function ol_order(PDO $db, int $orderId): array
{
    $stmt = $db->prepare('SELECT status, total_amount, delivery_order_total FROM daily_orders WHERE id = ?');
    $stmt->execute([$orderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: [];
}

$stamp = 'ol' . bin2hex(random_bytes(3));
$customerIds = [];
$productIds = [];
$orderIds = [];
$userIds = [];

$cleanup = static function () use ($db, &$customerIds, &$productIds, &$orderIds, &$userIds): void {
    if ($orderIds !== []) {
        $in = implode(',', array_map('intval', $orderIds));
        if (table_exists($db, 'customer_delivery_issues')) {
            $db->exec("DELETE FROM customer_delivery_issues WHERE daily_order_id IN ($in)");
        }
        if (table_exists($db, 'billing_invoice_sends')) {
            $db->exec("DELETE FROM billing_invoice_sends WHERE daily_order_id IN ($in)");
        }
        $db->exec("DELETE FROM operational_events WHERE daily_order_id IN ($in)");
        $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ($in)");
        $db->exec("DELETE FROM daily_orders WHERE id IN ($in)");
    }
    if ($customerIds !== []) {
        $in = implode(',', array_map('intval', $customerIds));
        $db->exec("DELETE FROM standing_orders WHERE customer_id IN ($in)");
        $db->exec("DELETE FROM customers WHERE id IN ($in)");
    }
    if ($productIds !== []) {
        $in = implode(',', array_map('intval', $productIds));
        $db->exec("DELETE FROM products WHERE id IN ($in)");
    }
    if ($userIds !== []) {
        $in = implode(',', array_map('intval', $userIds));
        $db->exec("DELETE FROM users WHERE id IN ($in)");
    }
};

try {
    $doughId = (int)$db->query("SELECT id FROM dough_types WHERE name = 'Demo Sweet Dough' LIMIT 1")->fetchColumn();
    if ($doughId <= 0) {
        $doughId = (int)$db->query('SELECT id FROM dough_types ORDER BY id LIMIT 1')->fetchColumn();
    }
    $adminRole = (int)$db->query("SELECT id FROM roles WHERE slug = 'administrator' LIMIT 1")->fetchColumn();
    $managerRole = (int)$db->query("SELECT id FROM roles WHERE slug = 'manager' LIMIT 1")->fetchColumn();
    assert_true($doughId > 0 && $adminRole > 0 && $managerRole > 0, 'fixtures provide dough and staff roles');
    $db->exec("DELETE FROM daily_orders WHERE order_date BETWEEN '2098-06-01' AND '2098-06-11'");

    $insertUser = $db->prepare(
        'INSERT INTO users (email, password_hash, login_code, display_name, role_id) VALUES (?, ?, ?, ?, ?)'
    );
    $insertUser->execute([$stamp . '-admin@example.test', 'x', substr(bin2hex(random_bytes(2)), 0, 4), $stamp . ' admin', $adminRole]);
    $adminId = (int)$db->lastInsertId();
    $userIds[] = $adminId;
    $insertUser->execute([$stamp . '-mgr@example.test', 'x', substr(bin2hex(random_bytes(2)), 0, 4), $stamp . ' manager', $managerRole]);
    $managerId = (int)$db->lastInsertId();
    $userIds[] = $managerId;
    $admin = ['id' => $adminId, 'role_slug' => 'administrator'];
    $manager = ['id' => $managerId, 'role_slug' => 'manager'];

    $_SESSION['user_id'] = $adminId;
    $_SESSION['user_email'] = $stamp . '-admin@example.test';
    $_SESSION['user_display_name'] = $stamp . ' admin';
    $_SESSION['user_role_slug'] = 'administrator';

    $insertCustomer = $db->prepare(
        'INSERT INTO customers (name, zone, email, address, phone, payment_collection, is_active, pricing_tier, default_pan_dulce_price)
         VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)'
    );
    $insertCustomer->execute([$stamp . ' store', 'North Zone', $stamp . '@example.test', '1 Lock Street', '555-0100', 'signature', 'retail', 0.69]);
    $customerId = (int)$db->lastInsertId();
    $customerIds[] = $customerId;

    $insertProduct = $db->prepare(
        'INSERT INTO products (name, dough_type_id, price, wholesale_price, weight_grams, description) VALUES (?, ?, ?, ?, 80, ?)'
    );
    $insertProduct->execute([$stamp . ' concha', $doughId, 0.69, null, 'lock fixture']);
    $conchaId = (int)$db->lastInsertId();
    $productIds[] = $conchaId;
    $sourdoughId = (int)$db->query("SELECT id FROM dough_types WHERE name = 'Demo Sourdough' LIMIT 1")->fetchColumn();
    if ($sourdoughId <= 0) {
        $sourdoughId = $doughId;
    }
    $insertProduct->execute([$stamp . ' bolillo', $sourdoughId, 0.80, null, 'second lock fixture']);
    $bolilloId = (int)$db->lastInsertId();
    $productIds[] = $bolilloId;

    $insertOrder = $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, delivery_order_total, delivery_confirmed_at, square_invoice_id)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $insertItem = $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, delivered_quantity)
         VALUES (?, ?, ?, ?, ?, ?)'
    );

    $make = static function (
        string $date,
        string $status,
        int $productId,
        int $qty,
        float $price,
        $snapshot = null,
        ?string $confirmedAt = null,
        ?string $square = null,
        ?int $deliveredQty = null,
        ?int $forCustomerId = null
    ) use ($insertOrder, $insertItem, $customerId, &$orderIds): int {
        $insertOrder->execute([$forCustomerId ?: $customerId, $date, $status, round($qty * $price, 2), $snapshot, $confirmedAt, $square]);
        $orderId = (int)$GLOBALS['db']->lastInsertId();
        $orderIds[] = $orderId;
        $insertItem->execute([$orderId, $productId, $qty, $price, round($qty * $price, 2), $deliveredQty]);
        return $orderId;
    };
    $GLOBALS['db'] = $db;

    echo "=== Lock classifier ===\n";
    $openId = $make('2098-06-01', 'pending', $conchaId, 24, 0.69);
    $deliveredId = $make('2098-06-02', 'delivered', $conchaId, 24, 0.69, 16.56, '2098-06-02 08:00:00', null, 24);
    $invoicedId = $make('2098-06-03', 'invoiced', $conchaId, 24, 0.69, 16.56, '2098-06-03 08:00:00', null, 24);
    $squareId = $make('2098-06-04', 'delivered', $conchaId, 10, 0.69, 6.90, '2098-06-04 08:00:00', 'sq_lock_test', 10);
    $sentId = $make('2098-06-05', 'delivered', $conchaId, 10, 0.69, 6.90, '2098-06-05 08:00:00', null, 10);
    $db->prepare(
        'INSERT INTO billing_invoice_sends (daily_order_id, invoice_number, amount, channel, status)
         VALUES (?, ?, 6.90, ?, ?)'
    )->execute([$sentId, 'INV-' . $stamp, 'log', 'logged']);

    $openLock = bakery_order_lock_state($db, $openId);
    assert_eq('open', $openLock['level'], 'pending order is open');
    assert_true($openLock['locked'] === false, 'open order is not locked');
    $deliveredLock = bakery_order_lock_state($db, $deliveredId);
    assert_eq('delivered', $deliveredLock['level'], 'delivery snapshot marks the order delivered');
    $invoicedLock = bakery_order_lock_state($db, $invoicedId);
    assert_eq('invoiced', $invoicedLock['level'], 'invoiced status wins over the delivery snapshot');
    assert_eq('invoiced', bakery_order_lock_state($db, $squareId)['level'], 'a Square invoice id is invoiced');
    assert_eq('invoiced', bakery_order_lock_state($db, $sentId)['level'], 'a recorded invoice send is invoiced');
    $driverIds = $db->query('SELECT id FROM drivers ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
    $driverId = (int)($driverIds[0] ?? 0);
    $secondDriverId = (int)($driverIds[1] ?? 0);
    assert_true($driverId > 0 && $secondDriverId > 0 && $secondDriverId !== $driverId, 'fixtures provide two drivers');
    $reassignedId = $make('2098-06-10', 'ready', $conchaId, 6, 0.69);
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, 9101, ?), (?, ?, ?, 9102, ?)'
    )->execute([$reassignedId, $driverId, '2098-06-10', 'delivered', $reassignedId, $secondDriverId, '2098-06-10', 'cancelled']);
    assert_eq(
        'delivered',
        bakery_order_lock_state($db, $reassignedId)['level'],
        'a delivered assignment still locks after a newer cancelled assignment'
    );

    echo "\n=== Delivered quantity keeps the booked price ===\n";
    $db->prepare('UPDATE products SET price = 0.75 WHERE id = ?')->execute([$conchaId]);
    $line = ol_line($db, $deliveredId, $conchaId);
    $qtyEdit = bakery_daily_orders_action_update_quantity($db, [
        'item_id' => (int)$line['id'],
        'quantity' => 20,
    ], $admin);
    assert_true(($qtyEdit['success'] ?? false) === true, 'delivered quantity edit is allowed');
    $after = ol_line($db, $deliveredId, $conchaId);
    assert_eq(20, (int)$after['quantity'], 'delivered quantity becomes 20');
    assert_eq(20, (int)$after['delivered_quantity'], 'delivered edit changes the billed delivered count to 20');
    ol_money(0.69, $after['unit_price'], 'delivered unit price stays $0.69 after the catalog moves to $0.75');
    ol_money(13.80, $after['line_total'], 'delivered line total is 20 × 0.69');
    $deliveredOrder = ol_order($db, $deliveredId);
    ol_money(13.80, $deliveredOrder['total_amount'], 'delivered order total becomes $13.80');
    ol_money(13.80, $deliveredOrder['delivery_order_total'], 'delivery snapshot follows the allowed edit');
    $billLines = $db->prepare(
        'SELECT quantity, delivered_quantity, unit_price, line_total, is_no_charge, is_store_credit
         FROM daily_order_items WHERE daily_order_id = ?'
    );
    $billLines->execute([$deliveredId]);
    $billHeader = bakery_billing_header_from_lines($billLines->fetchAll(PDO::FETCH_ASSOC), [
        'status' => 'delivered',
        'delivery_confirmed_at' => '2098-06-02 08:00:00',
    ]);
    assert_true(
        bakery_billing_money_same($billHeader, $deliveredOrder['delivery_order_total']),
        'Billing line header equals the stored delivered header after the 24 to 20 edit'
    );

    echo "\n=== Add item on a delivered order ===\n";
    $db->prepare('UPDATE products SET price = 1.10 WHERE id = ?')->execute([$bolilloId]);
    $customerPrice = round((float)bakery_resolve_customer_price($db, [
        'id' => $customerId,
        'pricing_tier' => 'retail',
        'default_pan_dulce_price' => 0.69,
    ], [
        'id' => $bolilloId,
        'price' => 1.10,
        'wholesale_price' => null,
        'product_line_name' => 'Sourdough',
    ]), 2);
    $added = bakery_daily_orders_action_add_item($db, [
        'order_id' => $deliveredId,
        'product_id' => $bolilloId,
        'quantity' => 2,
    ], $admin);
    assert_true(($added['success'] ?? false) === true, 'add_item on a delivered order succeeds');
    $kept = ol_line($db, $deliveredId, $conchaId);
    ol_money(0.69, $kept['unit_price'], 'existing delivered line is not repriced from the catalog');
    $newLine = ol_line($db, $deliveredId, $bolilloId);
    assert_true($newLine !== null, 'new delivered line is inserted');
    ol_money($customerPrice, $newLine['unit_price'], 'new line uses the customer price');
    ol_money(round(2 * $customerPrice, 2), $newLine['line_total'], 'new line total is 2 times the customer price');
    $afterAdd = ol_order($db, $deliveredId);
    ol_money(round(13.80 + (2 * $customerPrice), 2), $afterAdd['total_amount'], 'delivered total follows the kept line plus the new line');

    echo "\n=== Short delivery keeps the billed pieces ===\n";
    $shortId = $make('2098-06-09', 'delivered', $conchaId, 24, 0.69, 13.80, '2098-06-09 08:00:00', null, 20);
    $shortAdd = bakery_daily_orders_action_add_item($db, [
        'order_id' => $shortId,
        'product_id' => $bolilloId,
        'quantity' => 2,
    ], $admin);
    assert_true(($shortAdd['success'] ?? false) === true, 'add_item on a short-delivered order succeeds');
    $shortKept = ol_line($db, $shortId, $conchaId);
    assert_eq(24, (int)$shortKept['quantity'], 'short-delivered ordered quantity stays 24');
    assert_eq(20, (int)$shortKept['delivered_quantity'], 'short-delivered billed count stays 20');
    $shortOrder = ol_order($db, $shortId);
    ol_money(round(13.80 + (2 * $customerPrice), 2), $shortOrder['delivery_order_total'], 'short-delivered snapshot stays $13.80 plus the new line only');
    $shortLines = $db->prepare(
        'SELECT quantity, delivered_quantity, unit_price, line_total, is_no_charge, is_store_credit
         FROM daily_order_items WHERE daily_order_id = ?'
    );
    $shortLines->execute([$shortId]);
    $shortBill = bakery_billing_header_from_lines($shortLines->fetchAll(PDO::FETCH_ASSOC), [
        'status' => 'delivered',
        'delivery_confirmed_at' => '2098-06-09 08:00:00',
    ]);
    assert_true(
        bakery_billing_money_same($shortBill, $shortOrder['delivery_order_total']),
        'Billing line header equals the short-delivered stored header after add_item'
    );

    echo "\n=== Invoiced orders refuse Daily Orders writes ===\n";
    $invLine = ol_line($db, $invoicedId, $conchaId);
    $invQty = bakery_daily_orders_action_update_quantity($db, [
        'item_id' => (int)$invLine['id'],
        'quantity' => 20,
    ], $admin);
    assert_true(($invQty['success'] ?? true) === false, 'invoiced update_quantity is refused');
    assert_eq(24, (int)ol_line($db, $invoicedId, $conchaId)['quantity'], 'invoiced quantity stays 24');
    ol_money(0.69, ol_line($db, $invoicedId, $conchaId)['unit_price'], 'invoiced unit price stays $0.69');

    $invAdd = bakery_daily_orders_action_add_item($db, [
        'order_id' => $invoicedId,
        'product_id' => $bolilloId,
        'quantity' => 3,
    ], $admin);
    assert_true(($invAdd['success'] ?? true) === false, 'invoiced add_item is refused');
    assert_true(ol_line($db, $invoicedId, $bolilloId) === null, 'invoiced add does not insert a line');

    $emptyInvoiced = $make('2098-06-06', 'invoiced', $conchaId, 0, 0.69, 0.00, '2098-06-06 08:00:00', null, 0);
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$emptyInvoiced]);
    $invRemoveThrew = false;
    $invRemove = ['success' => true];
    try {
        $invRemove = bakery_daily_orders_action_remove_order($db, [
            'order_id' => $emptyInvoiced,
            'date' => '2098-06-06',
            'confirm_delivered' => '1',
            'reason' => 'should not delete invoiced',
        ], $admin);
    } catch (RuntimeException $e) {
        $invRemoveThrew = true;
    }
    assert_true($invRemoveThrew || (($invRemove['success'] ?? true) === false), 'invoiced remove is refused');
    $stillThere = (int)$db->query('SELECT COUNT(*) FROM daily_orders WHERE id = ' . (int)$emptyInvoiced)->fetchColumn();
    assert_eq(1, $stillThere, 'invoiced empty order is kept');

    echo "\n=== Clear day keeps invoiced orders ===\n";
    $clearDate = '2098-06-07';
    $insertCustomer->execute([$stamp . ' open a', 'North Zone', $stamp . '-a@example.test', '2 Lock Street', '555-0101', 'signature', 'retail', null]);
    $openACustomer = (int)$db->lastInsertId();
    $customerIds[] = $openACustomer;
    $insertCustomer->execute([$stamp . ' open b', 'North Zone', $stamp . '-b@example.test', '3 Lock Street', '555-0102', 'signature', 'retail', null]);
    $openBCustomer = (int)$db->lastInsertId();
    $customerIds[] = $openBCustomer;
    $insertCustomer->execute([$stamp . ' invoiced', 'North Zone', $stamp . '-i@example.test', '4 Lock Street', '555-0103', 'signature', 'retail', null]);
    $invCustomer = (int)$db->lastInsertId();
    $customerIds[] = $invCustomer;
    $openA = $make($clearDate, 'pending', $conchaId, 4, 0.69, null, null, null, null, $openACustomer);
    $openB = $make($clearDate, 'confirmed', $conchaId, 5, 0.69, null, null, null, null, $openBCustomer);
    $keptInv = $make($clearDate, 'invoiced', $conchaId, 6, 0.69, 4.14, '2098-06-07 08:00:00', null, 6, $invCustomer);
    $cleared = bakery_daily_orders_action_clear_day($db, ['date' => $clearDate], $admin);
    assert_true(($cleared['success'] ?? false) === true, 'clear day succeeds when only invoiced orders need keeping');
    assert_eq(2, (int)($cleared['deleted_count'] ?? -1), 'clear day deletes the 2 open orders');
    assert_eq(1, (int)($cleared['kept_invoiced'] ?? -1), 'clear day reports 1 invoiced order kept');
    assert_true(strpos((string)($cleared['message'] ?? ''), '1') !== false, 'clear day message names the kept invoiced count');
    $left = $db->prepare('SELECT id, status FROM daily_orders WHERE order_date = ?');
    $left->execute([$clearDate]);
    $leftRows = $left->fetchAll(PDO::FETCH_ASSOC);
    assert_eq(1, count($leftRows), 'only the invoiced order remains on the cleared date');
    assert_eq($keptInv, (int)$leftRows[0]['id'], 'the kept order is the invoiced one');
    assert_eq(0, (int)$db->query('SELECT COUNT(*) FROM daily_orders WHERE id IN (' . (int)$openA . ',' . (int)$openB . ')')->fetchColumn(), 'open orders are gone');

    echo "\n=== Demand writers leave delivered and invoiced orders alone ===\n";
    $beforeDeliveredQty = (int)ol_line($db, $deliveredId, $conchaId)['quantity'];
    $beforeDeliveredPrice = (float)ol_line($db, $deliveredId, $conchaId)['unit_price'];
    $setDatedThrew = false;
    try {
        bakery_demand_set_dated_quantity($db, $customerId, '2098-06-02', $conchaId, 3, [
            'source' => 'zazie_weekly_sheet',
            'summary' => 'Zazie weekly sheet set lock fixture',
        ]);
    } catch (RuntimeException $e) {
        $setDatedThrew = true;
    }
    assert_true($setDatedThrew, 'set dated refuses a delivered order, including the Zazie path');
    assert_eq($beforeDeliveredQty, (int)ol_line($db, $deliveredId, $conchaId)['quantity'], 'set dated does not change delivered quantity');
    ol_money($beforeDeliveredPrice, ol_line($db, $deliveredId, $conchaId)['unit_price'], 'set dated does not reprice a delivered line');

    $invSetThrew = false;
    try {
        bakery_demand_set_dated_quantity($db, $customerId, '2098-06-03', $conchaId, 3);
    } catch (RuntimeException $e) {
        $invSetThrew = true;
    }
    assert_true($invSetThrew, 'set dated refuses an invoiced order');
    assert_eq(24, (int)ol_line($db, $invoicedId, $conchaId)['quantity'], 'invoiced quantity stays after set dated');

    $copyThrew = false;
    try {
        bakery_demand_copy_prior_quantities_to_dated($db, $customerId, '2098-06-03');
    } catch (RuntimeException $e) {
        $copyThrew = true;
    }
    assert_true($copyThrew, 'copy prior refuses an invoiced order');
    assert_eq(24, (int)ol_line($db, $invoicedId, $conchaId)['quantity'], 'copy prior leaves the invoiced quantity');

    $db->prepare(
        'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, 12)'
    )->execute([$customerId, $bolilloId, bakery_standing_day_from_date('2098-06-02')]);
    $standingThrew = false;
    try {
        bakery_demand_apply_standing_to_dated($db, $customerId, '2098-06-02');
    } catch (RuntimeException $e) {
        $standingThrew = true;
    }
    assert_true($standingThrew, 'apply standing refuses a delivered order');
    assert_true(ol_line($db, $deliveredId, $bolilloId) !== null, 'apply standing does not rewrite delivered lines');

    $panThrew = false;
    try {
        bakery_apply_pan_dulce_daily_standard($db, $deliveredId, 1.0);
    } catch (RuntimeException $e) {
        $panThrew = true;
    }
    assert_true($panThrew, 'Pan Dulce standard refuses a delivered order');
    ol_money(0.69, ol_line($db, $deliveredId, $conchaId)['unit_price'], 'Pan Dulce standard does not reprice a delivered line');

    echo "\n=== Request credit opens one service issue ===\n";
    $credit = bakery_daily_orders_action_request_credit($db, [
        'order_id' => $invoicedId,
        'product_id' => $conchaId,
        'credit_pieces' => 4,
        'description' => 'Four pieces arrived crushed.',
    ], $admin);
    assert_true(($credit['success'] ?? false) === true, 'request credit succeeds on an invoiced order');
    assert_eq(4, (int)($credit['credit_pieces'] ?? 0), 'credit request stores 4 pieces');
    $issueCount = $db->prepare('SELECT COUNT(*) FROM customer_delivery_issues WHERE daily_order_id = ?');
    $issueCount->execute([$invoicedId]);
    assert_eq(1, (int)$issueCount->fetchColumn(), 'request credit creates one service issue');
    $issue = $db->prepare('SELECT credit_pieces, credit_recommendation, product_id FROM customer_delivery_issues WHERE daily_order_id = ?');
    $issue->execute([$invoicedId]);
    $issueRow = $issue->fetch(PDO::FETCH_ASSOC);
    assert_eq(4, (int)$issueRow['credit_pieces'], 'the service issue stores 4 credit pieces');
    assert_eq('requested', (string)$issueRow['credit_recommendation'], 'the service issue asks for a credit');
    assert_eq($conchaId, (int)$issueRow['product_id'], 'the service issue names the product');
    assert_eq(24, (int)ol_line($db, $invoicedId, $conchaId)['quantity'], 'the credit request does not rewrite the invoiced line');
    ol_money(16.56, ol_order($db, $invoicedId)['total_amount'], 'the invoiced total stays $16.56');

    echo "\n=== Request credit refuses a store-credit line ===\n";
    $creditOnlyId = $make('2098-06-11', 'invoiced', $conchaId, 4, 0.69, 2.76, '2098-06-11 08:00:00', null, 4);
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$creditOnlyId]);
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, delivered_quantity, is_store_credit)
         VALUES (?, ?, 2, -0.69, -1.38, 2, 1)'
    )->execute([$creditOnlyId, $bolilloId]);
    $creditOnCredit = bakery_daily_orders_action_request_credit($db, [
        'order_id' => $creditOnlyId,
        'product_id' => $bolilloId,
        'credit_pieces' => 1,
        'description' => 'Do not credit a store-credit line.',
    ], $admin);
    assert_true(($creditOnCredit['success'] ?? true) === false, 'request credit refuses a store-credit line');
    $creditIssueCount = $db->prepare('SELECT COUNT(*) FROM customer_delivery_issues WHERE daily_order_id = ?');
    $creditIssueCount->execute([$creditOnlyId]);
    assert_eq(0, (int)$creditIssueCount->fetchColumn(), 'a refused store-credit request creates no service issue');

    echo "\n=== Delivered delete needs an administrator and a typed reason ===\n";
    $emptyDelivered = $make('2098-06-08', 'delivered', $conchaId, 0, 0.69, 0.00, '2098-06-08 08:00:00', null, 0);
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$emptyDelivered]);
    $managerRemoveThrew = false;
    $managerRemove = ['success' => true];
    try {
        $managerRemove = bakery_daily_orders_action_remove_order($db, [
            'order_id' => $emptyDelivered,
            'date' => '2098-06-08',
            'confirm_delivered' => '1',
            'reason' => 'manager should not delete',
        ], $manager);
    } catch (RuntimeException $e) {
        $managerRemoveThrew = true;
    }
    assert_true($managerRemoveThrew || (($managerRemove['success'] ?? true) === false), 'a manager cannot remove a delivered order');
    assert_eq(1, (int)$db->query('SELECT COUNT(*) FROM daily_orders WHERE id = ' . (int)$emptyDelivered)->fetchColumn(), 'manager refusal leaves the delivered order');
    $needsReason = bakery_daily_orders_action_remove_order($db, [
        'order_id' => $emptyDelivered,
        'date' => '2098-06-08',
        'confirm_delivered' => '1',
    ], $admin);
    assert_true(($needsReason['success'] ?? true) === false, 'admin remove without a reason is refused');
    $removed = bakery_daily_orders_action_remove_order($db, [
        'order_id' => $emptyDelivered,
        'date' => '2098-06-08',
        'confirm_delivered' => '1',
        'reason' => 'Empty delivered shell after a cancelled stop',
    ], $admin);
    assert_true(($removed['success'] ?? false) === true, 'admin remove with a typed reason succeeds');
    assert_eq(0, (int)$db->query('SELECT COUNT(*) FROM daily_orders WHERE id = ' . (int)$emptyDelivered)->fetchColumn(), 'delivered empty order is removed after the admin reason');

    echo "\n=== Skip and generate leave an invoiced order unchanged ===\n";
    $skipDate = '2098-06-03';
    $insertCustomer->execute([$stamp . ' skip open', 'North Zone', $stamp . '-skip@example.test', '5 Lock Street', '555-0104', 'signature', 'retail', null]);
    $skipOpenCustomer = (int)$db->lastInsertId();
    $customerIds[] = $skipOpenCustomer;
    $skipOpenId = $make($skipDate, 'pending', $conchaId, 8, 0.69, null, null, null, null, $skipOpenCustomer);
    $invBeforeSkip = ol_line($db, $invoicedId, $conchaId);
    $invHeaderBeforeSkip = ol_order($db, $invoicedId);

    $skipActionThrew = false;
    $skipAction = ['success' => true];
    try {
        $skipAction = bakery_daily_orders_action_skip_dated_day($db, [
            'order_id' => $invoicedId,
            'date' => $skipDate,
        ], $admin);
    } catch (RuntimeException $e) {
        $skipActionThrew = true;
    }
    assert_true($skipActionThrew || (($skipAction['success'] ?? true) === false), 'Daily Orders skip refuses an invoiced order');
    assert_eq(24, (int)ol_line($db, $invoicedId, $conchaId)['quantity'], 'skip dated day leaves the invoiced quantity at 24');
    ol_money(0.69, ol_line($db, $invoicedId, $conchaId)['unit_price'], 'skip dated day leaves the invoiced unit price');
    ol_money((float)$invHeaderBeforeSkip['total_amount'], ol_order($db, $invoicedId)['total_amount'], 'skip dated day leaves the invoiced total');

    $bulkSkip = bakery_daily_orders_action_skip_unassigned($db, [
        'date' => $skipDate,
        'order_ids' => $invoicedId . ',' . $skipOpenId,
    ], $admin);
    assert_true(($bulkSkip['success'] ?? false) === true, 'skip unassigned stops succeeds when an invoiced stop is kept');
    assert_eq(1, (int)($bulkSkip['kept_invoiced'] ?? 0), 'skip unassigned reports the kept invoiced order');
    assert_eq(24, (int)ol_line($db, $invoicedId, $conchaId)['quantity'], 'skip_unassigned_stops leaves the invoiced quantity at 24');
    ol_money(0.69, ol_line($db, $invoicedId, $conchaId)['unit_price'], 'skip_unassigned_stops leaves the invoiced unit price');
    ol_money((float)$invHeaderBeforeSkip['total_amount'], ol_order($db, $invoicedId)['total_amount'], 'skip_unassigned_stops leaves the invoiced total');
    assert_eq(0, (int)ol_line($db, $skipOpenId, $conchaId)['quantity'], 'skip_unassigned_stops still zeros the open unassigned order');
    assert_eq((int)$invBeforeSkip['quantity'], (int)ol_line($db, $invoicedId, $conchaId)['quantity'], 'invoiced line matches the snapshot taken before skip');

    $standingDay = bakery_standing_day_from_date($skipDate);
    $db->prepare(
        'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, 12)'
    )->execute([$customerId, $conchaId, $standingDay]);
    $db->prepare('UPDATE products SET price = 0.99 WHERE id = ?')->execute([$conchaId]);
    $generated = bakery_daily_orders_action_generate_from_standing($db, [
        'date' => $skipDate,
        'overwrite_changed' => '1',
    ], $admin);
    assert_true(($generated['success'] ?? false) === true, 'generate from standing overwrite succeeds on a day with an invoiced order');
    assert_eq(24, (int)ol_line($db, $invoicedId, $conchaId)['quantity'], 'generate_from_standing overwrite leaves the invoiced quantity at 24');
    ol_money(0.69, ol_line($db, $invoicedId, $conchaId)['unit_price'], 'generate_from_standing overwrite leaves the invoiced unit price');
    ol_money((float)$invHeaderBeforeSkip['total_amount'], ol_order($db, $invoicedId)['total_amount'], 'generate_from_standing overwrite leaves the invoiced total');
    assert_eq('invoiced', (string)ol_order($db, $invoicedId)['status'], 'generate_from_standing overwrite leaves the invoiced status');

    echo "\n=== Spanish lock fallbacks ===\n";
    if (function_exists('bakery_set_locale')) {
        bakery_set_locale('es', false);
        $spanishLock = bakery_order_lock_state($db, $invoicedId);
        assert_true(
            strpos((string)$spanishLock['reason'], 'facturado') !== false,
            'Spanish invoiced refusal uses the Spanish fallback sentence'
        );
        $spanishDelivered = bakery_order_lock_text(
            'order_lock.delivered_warn',
            'Delivered: the price stays as delivered.'
        );
        assert_true(
            strpos($spanishDelivered, 'Entregado') !== false,
            'Spanish delivered warning uses the Spanish fallback sentence'
        );
        bakery_set_locale('en', false);
    }

} catch (Throwable $e) {
    $cleanup();
    fwrite(STDERR, 'ERROR ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
}

$cleanup();

echo "\nPASS {$GLOBALS['TEST_PASS']}  FAIL {$GLOBALS['TEST_FAIL']}\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
