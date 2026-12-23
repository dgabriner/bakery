<?php
/**
 * My stores: piece windows, store-credit exclusion, Growing and Lapsed.
 * bakerysf_test only. Units, never dollars.
 *
 * Usage: php tests/run_sales_accounts_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
define('ACCESS_ALLOWED', true);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/sales_accounts.php';

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$passed = 0;
$failed = 0;

function sales_accounts_assert($ok, $message): void
{
    global $passed, $failed;
    if ($ok) {
        echo "PASS  $message\n";
        $passed++;
        return;
    }
    fwrite(STDERR, "FAIL  $message\n");
    $failed++;
}

$asOf = '2026-12-22';
$windows = bakery_sales_accounts_windows($asOf);
sales_accounts_assert($windows['recent_start'] === '2026-11-25', 'recent window is 28 days ending on the as-of date');
sales_accounts_assert($windows['prior_start'] === '2026-10-28' && $windows['prior_end'] === '2026-11-24', 'prior window is the 28 days before that');
sales_accounts_assert(BAKERY_SALES_ACCOUNTS_WINDOW_DAYS === 28 && BAKERY_SALES_ACCOUNTS_LAPSE_DAYS === 28, 'store windows live in one constant block');

$tag = 'SA' . substr(bin2hex(random_bytes(3)), 0, 6);
$customerIds = [];
$orderIds = [];
$leadIds = [];
$productId = 0;
$creditProductId = 0;
$creditProductId = 0;

$cleanup = static function () use ($db, &$customerIds, &$orderIds, &$leadIds, &$productId, &$creditProductId, $tag): void {
    if ($leadIds !== []) {
        $marks = implode(',', array_fill(0, count($leadIds), '?'));
        $db->prepare("DELETE FROM lead_activity WHERE lead_id IN ({$marks})")->execute($leadIds);
        $db->prepare("DELETE FROM leads WHERE id IN ({$marks})")->execute($leadIds);
    }
    if ($orderIds !== []) {
        $marks = implode(',', array_fill(0, count($orderIds), '?'));
        $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ({$marks})")->execute($orderIds);
        $db->prepare("DELETE FROM daily_orders WHERE id IN ({$marks})")->execute($orderIds);
    }
    if ($customerIds !== []) {
        $marks = implode(',', array_fill(0, count($customerIds), '?'));
        $db->prepare("DELETE FROM standing_orders WHERE customer_id IN ({$marks})")->execute($customerIds);
        $db->prepare("DELETE FROM customers WHERE id IN ({$marks})")->execute($customerIds);
    }
    if ($productId > 0) {
        $db->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
    }
    if ($creditProductId > 0) {
        $db->prepare('DELETE FROM products WHERE id = ?')->execute([$creditProductId]);
    }
    $db->prepare('DELETE FROM leads WHERE customer_name LIKE ?')->execute([$tag . '%']);
    $db->prepare('DELETE FROM customers WHERE name LIKE ?')->execute([$tag . '%']);
};

try {
    $db->prepare('INSERT INTO products (name, price) VALUES (?, 1.00)')->execute([$tag . ' pan']);
    $productId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO products (name, price) VALUES (?, 1.00)')->execute([$tag . ' credit']);
    $creditProductId = (int)$db->lastInsertId();

    $makeCustomer = static function (string $name, int $portal) use ($db, &$customerIds): int {
        $db->prepare('INSERT INTO customers (name, zone, is_active, portal_enabled) VALUES (?, ?, 1, ?)')
            ->execute([$name, 'Sales Stores', $portal]);
        $id = (int)$db->lastInsertId();
        $customerIds[] = $id;
        return $id;
    };
    $makeLead = static function (string $name, int $customerId) use ($db, &$leadIds, $tag): int {
        $db->prepare(
            'INSERT INTO leads (customer_name, contact_name, phone, address, notes, status, stage, customer_id, external_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$name, 'Pat', '', '', '', 'converted', 'Won', $customerId, $tag . '-' . $customerId]);
        $id = (int)$db->lastInsertId();
        $leadIds[] = $id;
        return $id;
    };
    $makeOrder = static function (int $customerId, string $date, int $pieces, int $creditQty = 0) use ($db, &$orderIds, $productId, &$creditProductId): int {
        $db->prepare(
            "INSERT INTO daily_orders (customer_id, order_date, status, total_amount, delivered_pieces, delivery_confirmed_at)
             VALUES (?, ?, 'delivered', 0, ?, ?)"
        )->execute([$customerId, $date, $pieces, $date . ' 10:00:00']);
        $orderId = (int)$db->lastInsertId();
        $orderIds[] = $orderId;
        $db->prepare(
            'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, delivered_quantity, unit_price, line_total)
             VALUES (?, ?, ?, ?, 1, ?)'
        )->execute([$orderId, $productId, $pieces, $pieces, $pieces]);
        if ($creditQty > 0 && column_exists($db, 'daily_order_items', 'is_store_credit')) {
            $db->prepare(
                'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, delivered_quantity, unit_price, line_total, is_store_credit)
                 VALUES (?, ?, ?, ?, 1, ?, 1)'
            )->execute([$orderId, $creditProductId, $creditQty, $creditQty, -1 * $creditQty]);
        }
        return $orderId;
    };

    $growingId = $makeCustomer($tag . ' Growing', 1);
    $lapsedId = $makeCustomer($tag . ' Lapsed', 0);
    $creditId = $makeCustomer($tag . ' Credit', 1);
    $makeLead($tag . ' Growing', $growingId);
    $makeLead($tag . ' Lapsed', $lapsedId);
    $makeLead($tag . ' Credit', $creditId);

    $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, 2, 20)')
        ->execute([$growingId, $productId]);
    $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, 5, 20)')
        ->execute([$growingId, $productId]);

    $makeOrder($growingId, '2026-12-10', 60);
    $makeOrder($growingId, '2026-12-18', 40);
    $makeOrder($growingId, '2026-11-10', 50);

    $makeOrder($lapsedId, '2026-11-10', 50);

    $makeOrder($creditId, '2026-12-12', 100, 40);
    $makeOrder($creditId, '2026-11-10', 50);

    $rows = bakery_sales_accounts_rows($db, $asOf);
    $byId = [];
    foreach ($rows as $row) {
        $byId[(int)$row['customer_id']] = $row;
    }

    sales_accounts_assert(isset($byId[$growingId]), 'a linked growing store is listed');
    sales_accounts_assert((int)($byId[$growingId]['recent_pieces'] ?? -1) === 100, 'growing store has 100 pieces in the last 28 days');
    sales_accounts_assert((int)($byId[$growingId]['prior_pieces'] ?? -1) === 50, 'growing store has 50 pieces in the 28 days before');
    sales_accounts_assert(($byId[$growingId]['status'] ?? '') === 'growing', '100 pieces versus 50 shows Growing');
    sales_accounts_assert(!empty($byId[$growingId]['portal_on']), 'portal on is reported');
    sales_accounts_assert(($byId[$growingId]['delivery_days'] ?? []) === [2, 5], 'delivery days come from the standing order');
    sales_accounts_assert(($byId[$growingId]['first_delivery'] ?? '') === '2026-11-10', 'first delivery is the earliest completed stop');
    sales_accounts_assert(($byId[$growingId]['last_delivery'] ?? '') === '2026-12-18', 'last delivery is the latest completed stop');

    sales_accounts_assert((int)($byId[$lapsedId]['recent_pieces'] ?? -1) === 0, 'lapsed store has 0 pieces in the last 28 days');
    sales_accounts_assert(($byId[$lapsedId]['status'] ?? '') === 'lapsed', '0 pieces in the last 28 days shows Lapsed');
    sales_accounts_assert(empty($byId[$lapsedId]['portal_on']), 'portal off is reported');

    sales_accounts_assert((int)($byId[$creditId]['recent_pieces'] ?? -1) === 100, 'a store-credit line does not count as pieces');
    sales_accounts_assert(($byId[$creditId]['status'] ?? '') === 'growing', 'credit store still grows on the goods pieces');

    ob_start();
    bakery_sales_accounts_render(array_values($byId));
    $html = (string)ob_get_clean();
    sales_accounts_assert(strpos($html, 'customer_record.php?customer_id=' . $growingId) !== false, 'tapping a store opens the read-only customer page');
    sales_accounts_assert(strpos($html, '$') === false, 'My stores shows units and never dollars');
    sales_accounts_assert(strpos($html, 'data-sales-stores="1"') !== false, 'My stores card renders');

    $src = (string)file_get_contents($root . '/includes/sales_accounts.php');
    sales_accounts_assert(strpos($src, 'bakery_order_goods_only_sql') !== false, 'piece counts use the goods helper');
    sales_accounts_assert(strpos($src, 'bakery_account_health_status') !== false, 'status uses the account health rules');
} catch (Throwable $e) {
    sales_accounts_assert(false, 'stores fixture ran (' . $e->getMessage() . ')');
}

$cleanup();

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
