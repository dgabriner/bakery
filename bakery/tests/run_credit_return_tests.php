<?php
/**
 * Door credits as finished-goods returns.
 *
 * Usage: php tests/run_credit_return_tests.php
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

require_once $root . '/includes/product_inventory.php';
require_once $root . '/complete_delivery.php';

$date = '2099-09-22';
$driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
$customerId = (int)$db->query('SELECT id FROM customers WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
$products = $db->query(
    'SELECT id, price FROM products WHERE price > 0 ORDER BY id LIMIT 2'
)->fetchAll(PDO::FETCH_ASSOC);
if ($driverId <= 0 || $customerId <= 0 || count($products) < 2) {
    throw new RuntimeException('Production-derived test clone lacks driver/customer/products for credit returns');
}
$productA = (int)$products[0]['id'];
$productB = (int)$products[1]['id'];
$priceA = round((float)$products[0]['price'], 2);
$priceB = round((float)$products[1]['price'], 2);

function credit_wipe_date(PDO $db, string $date): void
{
    $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE order_date = ?');
    $orderIds->execute([$date]);
    $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
    if ($ids) {
        $in = implode(',', $ids);
        $db->exec("DELETE FROM inventory_movements WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_orders WHERE id IN ({$in})");
    }
    $db->prepare('DELETE FROM inventory_movements WHERE delivery_date = ?')->execute([$date]);
    $loadIds = $db->prepare('SELECT id FROM driver_loads WHERE delivery_date = ?');
    $loadIds->execute([$date]);
    foreach ($loadIds->fetchAll(PDO::FETCH_COLUMN) as $loadId) {
        $db->prepare('DELETE FROM driver_load_items WHERE driver_load_id = ?')->execute([(int)$loadId]);
    }
    $db->prepare('DELETE FROM driver_loads WHERE delivery_date = ?')->execute([$date]);
    $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ?')->execute([$date]);
}

function credit_available(PDO $db, string $date, int $productId): int
{
    $stmt = $db->prepare(
        'SELECT available_quantity FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?'
    );
    $stmt->execute([$date, $productId]);
    $val = $stmt->fetchColumn();
    return $val === false ? 0 : (int)$val;
}

function credit_loaded(PDO $db, string $date, int $productId): int
{
    $stmt = $db->prepare(
        'SELECT loaded_quantity FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?'
    );
    $stmt->execute([$date, $productId]);
    $val = $stmt->fetchColumn();
    return $val === false ? 0 : (int)$val;
}

function credit_return_sum(PDO $db, string $date, int $orderId): int
{
    $stmt = $db->prepare(
        "SELECT COALESCE(SUM(quantity_delta), 0)
         FROM inventory_movements
         WHERE delivery_date = ?
           AND movement_type = 'return'
           AND notes = ?"
    );
    $stmt->execute([$date, bakery_inventory_credit_return_note($orderId)]);
    return (int)$stmt->fetchColumn();
}

function credit_closeout_return_sum(PDO $db, string $date, int $driverId): int
{
    $stmt = $db->prepare(
        "SELECT COALESCE(SUM(quantity_delta), 0)
         FROM inventory_movements
         WHERE delivery_date = ?
           AND driver_id = ?
           AND movement_type = 'return'
           AND (notes IS NULL OR notes NOT LIKE '%credit taken back%')"
    );
    $stmt->execute([$date, $driverId]);
    return (int)$stmt->fetchColumn();
}

function credit_make_order(PDO $db, int $customerId, string $date, array $lines): int
{
    $total = 0.0;
    foreach ($lines as $line) {
        $total += round((int)$line['qty'] * (float)$line['price'], 2);
    }
    $ins = $db->prepare(
        "INSERT INTO daily_orders (customer_id, order_date, status, total_amount)
         VALUES (?, ?, 'pending', ?)"
    );
    $ins->execute([$customerId, $date, $total]);
    $orderId = (int)$db->lastInsertId();
    $item = $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
         VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($lines as $line) {
        $qty = (int)$line['qty'];
        $price = round((float)$line['price'], 2);
        $item->execute([$orderId, (int)$line['product_id'], $qty, $price, round($qty * $price, 2)]);
    }
    return $orderId;
}

function credit_assign(PDO $db, int $orderId, int $driverId, string $date, int $routeOrder = 1): void
{
    $db->prepare(
        "INSERT INTO daily_order_assignments
         (daily_order_id, driver_id, delivery_date, route_order, scheduled_delivery_time, delivery_status)
         VALUES (?, ?, ?, ?, '08:00:00', 'pending')"
    )->execute([$orderId, $driverId, $date, $routeOrder]);
}

function credit_stock_and_load(PDO $db, string $date, int $driverId, array $quantities): void
{
    foreach ($quantities as $productId => $qty) {
        bakery_inventory_record_production($db, $date, (int)$productId, (int)$qty, 'credit-return test bake');
    }
    bakery_inventory_save_driver_load($db, $date, $driverId, $quantities, 'credit-return test load');
}

function credit_confirm(PDO $db, int $orderId, int $delivered, int $credits, float $cash): array
{
    return bakery_confirm_delivery($db, $orderId, $delivered, $credits, [
        'amount_collected' => $cash,
        'price_per_piece' => 1.00,
    ]);
}

credit_wipe_date($db, $date);

echo "\n=== Confirm with credits posts FG returns ===\n";
credit_stock_and_load($db, $date, $driverId, [$productA => 10]);
$orderCredit = credit_make_order($db, $customerId, $date, [
    ['product_id' => $productA, 'qty' => 10, 'price' => $priceA],
]);
credit_assign($db, $orderCredit, $driverId, $date, 1);
$availableAfterLoad = credit_available($db, $date, $productA);
assert_eq(0, $availableAfterLoad, 'load reserves all produced units');
$confirmed = credit_confirm($db, $orderCredit, 10, 2, 0.00);
assert_eq(2, (int)$confirmed['credits_taken_back'], 'confirm stores credits_taken_back');
assert_eq(8, (int)$confirmed['billable_pieces'], 'billable is delivered minus credits');
assert_float_near(round(8 * $priceA, 2), (float)$confirmed['total'], 'snapshot total uses billable pieces');
assert_eq(2, credit_return_sum($db, $date, $orderCredit), 'return movements total credited pieces');
assert_eq(2, credit_available($db, $date, $productA), 'available_quantity increases by credits');
assert_eq(8, credit_loaded($db, $date, $productA), 'credited pieces leave loaded custody');

$header = $db->prepare('SELECT delivered_pieces, credits_taken_back, total_amount FROM daily_orders WHERE id = ?');
$header->execute([$orderCredit]);
$headerRow = $header->fetch(PDO::FETCH_ASSOC);
assert_eq(10, (int)$headerRow['delivered_pieces'], 'header delivered_pieces unchanged by stock posting');
assert_eq(2, (int)$headerRow['credits_taken_back'], 'header credits_taken_back stored');
assert_float_near(round(8 * $priceA, 2), (float)$headerRow['total_amount'], 'frozen snapshot is delivered minus credits');

echo "\n=== Replay confirm does not double-return ===\n";
$replay = credit_confirm($db, $orderCredit, 10, 2, 0.00);
assert_eq(8, (int)$replay['billable_pieces'], 'replay keeps billable math');
assert_eq(2, credit_return_sum($db, $date, $orderCredit), 'replay does not add a second return of N');
assert_eq(2, credit_available($db, $date, $productA), 'replay does not double available_quantity');

echo "\n=== Credits = 0 posts no return ===\n";
credit_wipe_date($db, $date);
credit_stock_and_load($db, $date, $driverId, [$productA => 10]);
$orderZero = credit_make_order($db, $customerId, $date, [
    ['product_id' => $productA, 'qty' => 10, 'price' => $priceA],
]);
credit_assign($db, $orderZero, $driverId, $date, 1);
$zero = credit_confirm($db, $orderZero, 10, 0, 0.00);
assert_eq(0, (int)$zero['credits_taken_back'], 'zero-credit confirm stores 0');
assert_eq(10, (int)$zero['billable_pieces'], 'zero-credit billable equals delivered');
assert_eq(0, credit_return_sum($db, $date, $orderZero), 'zero credits post no credit-return movement');
assert_eq(0, credit_available($db, $date, $productA), 'zero credits leave available at post-load amount');

echo "\n=== Closeout does not return the same credited units ===\n";
credit_wipe_date($db, $date);
credit_stock_and_load($db, $date, $driverId, [$productA => 12]);
$orderClose = credit_make_order($db, $customerId, $date, [
    ['product_id' => $productA, 'qty' => 10, 'price' => $priceA],
]);
credit_assign($db, $orderClose, $driverId, $date, 1);
credit_confirm($db, $orderClose, 10, 2, 0.00);
assert_eq(2, credit_available($db, $date, $productA), 'credits already in FG before closeout');
assert_eq(10, credit_loaded($db, $date, $productA), 'loaded after credit return is original minus credits');

$closeLines = bakery_inventory_closeout_lines($db, $date, $driverId);
$lineA = null;
foreach ($closeLines as $line) {
    if ((int)$line['product_id'] === $productA) {
        $lineA = $line;
        break;
    }
}
assert_true($lineA !== null, 'closeout line exists for credited product');
assert_eq(8, (int)$lineA['delivered_quantity'], 'closeout delivered is net of door credits');
assert_eq(2, (int)$lineA['credits_quantity'], 'closeout shows door credits already returned at confirm');
assert_eq(2, (int)$lineA['suggested_returned'], 'van leftover is loaded minus net delivered minus credits');

$doubleCountBlocked = false;
try {
    bakery_inventory_reconcile_driver_load($db, $date, $driverId, [
        $productA => ['returned' => 4, 'wasted' => 0],
    ], 'QA would double-count credits');
} catch (RuntimeException $e) {
    $doubleCountBlocked = strpos($e->getMessage(), 'must balance') !== false;
}
assert_true($doubleCountBlocked, 'closeout rejects leftover that includes already-returned credits');

$reconcilePayload = [
    $productA => [
        'returned' => (int)$lineA['suggested_returned'],
        'wasted' => 0,
    ],
];
bakery_inventory_reconcile_driver_load($db, $date, $driverId, $reconcilePayload, 'QA leftover only');
assert_eq(2, credit_return_sum($db, $date, $orderClose), 'confirm credit returns stay at N after closeout');
assert_eq(2, credit_closeout_return_sum($db, $date, $driverId), 'closeout returns only van leftover, not the credited N');
assert_eq(4, credit_available($db, $date, $productA), 'available is credits plus leftover, not double-counted credits');
assert_eq(0, credit_loaded($db, $date, $productA), 'route loaded custody is cleared');

echo "\n=== Multi-product allocation follows id ASC ===\n";
credit_wipe_date($db, $date);
credit_stock_and_load($db, $date, $driverId, [$productA => 5, $productB => 3]);
$orderMixed = credit_make_order($db, $customerId, $date, [
    ['product_id' => $productA, 'qty' => 5, 'price' => $priceA],
    ['product_id' => $productB, 'qty' => 3, 'price' => $priceB],
]);
credit_assign($db, $orderMixed, $driverId, $date, 1);
$itemIds = $db->prepare(
    'SELECT id, product_id FROM daily_order_items WHERE daily_order_id = ? ORDER BY id ASC'
);
$itemIds->execute([$orderMixed]);
$mixedLines = $itemIds->fetchAll(PDO::FETCH_ASSOC);
assert_eq($productA, (int)$mixedLines[0]['product_id'], 'first line is product A (stable insert order)');
assert_eq($productB, (int)$mixedLines[1]['product_id'], 'second line is product B');

$mixed = credit_confirm($db, $orderMixed, 8, 3, 0.00);
assert_eq(5, (int)$mixed['billable_pieces'], 'mixed-order billable is 8 delivered minus 3 credits');
$alloc = bakery_inventory_allocate_delivery_credits($db, $orderMixed, 3);
assert_eq(0, (int)$alloc['remaining'], 'all header credits allocated to lines');
assert_eq(3, (int)$alloc['lines'][0]['credit_quantity'], 'first line (id ASC) takes credits up to delivered qty');
assert_eq(0, (int)$alloc['lines'][1]['credit_quantity'], 'later line is untouched when the first line can absorb the credits');
assert_eq(3, (int)($alloc['by_product'][$productA] ?? 0), 'product A receives the three credited units');
assert_eq(0, (int)($alloc['by_product'][$productB] ?? 0), 'product B receives none under the documented rule');
assert_eq(3, credit_available($db, $date, $productA), 'FG return lands on the allocated product');
assert_eq(0, credit_available($db, $date, $productB), 'unallocated mixed-order SKU is not credited');

$overflowAlloc = bakery_inventory_allocate_delivery_credits($db, $orderMixed, 6);
assert_eq(5, (int)$overflowAlloc['lines'][0]['credit_quantity'], 'first line cannot take more than its delivered pieces');
assert_eq(1, (int)$overflowAlloc['lines'][1]['credit_quantity'], 'remainder continues to the next line in id order');

echo "\n=== External load source stays balanced through closeout ===\n";
credit_wipe_date($db, $date);
bakery_inventory_record_production($db, $date, $productA, 1, 'one warehouse unit');
bakery_inventory_save_driver_load($db, $date, $driverId, [$productA => 3], 'two units supplied externally');
assert_eq(0, credit_available($db, $date, $productA), 'external source units move directly through available into the load');
assert_eq(3, credit_loaded($db, $date, $productA), 'loaded custody includes warehouse and externally supplied units');

$sourceCount = $db->prepare(
    "SELECT COALESCE(SUM(quantity_delta), 0)
     FROM inventory_movements
     WHERE delivery_date = ? AND product_id = ? AND movement_type = 'count'"
);
$sourceCount->execute([$date, $productA]);
assert_eq(2, (int)$sourceCount->fetchColumn(), 'ledger counts externally supplied units into custody');

bakery_inventory_reconcile_driver_load($db, $date, $driverId, [
    $productA => ['returned' => 3, 'wasted' => 0],
], 'external source closeout');
assert_eq(3, credit_available($db, $date, $productA), 'all externally sourced load can return to available stock');
assert_eq(0, credit_loaded($db, $date, $productA), 'external source closeout never drives loaded custody negative');

credit_wipe_date($db, $date);

echo "\n=== Goods counts ignore a door-credit line ===\n";
require_once $root . '/includes/order_goods.php';
require_once $root . '/includes/route_manager.php';
require_once $root . '/includes/account_health.php';
require_once $root . '/includes/daily_brief.php';
require_once $root . '/includes/portal_command_center.php';
require_once $root . '/includes/customer_order_mutations.php';

$goodsDate = '2099-09-23';
$reorderDate = date('Y-m-d', strtotime('+21 days'));
credit_wipe_date($db, $goodsDate);
$db->prepare("INSERT INTO customers (name, address, is_active, sfb_origin) VALUES ('Goods Count Cafe', '23 Goods Lane', 1, 'human')")
    ->execute();
$goodsCustomerId = (int)$db->lastInsertId();
$goodsCustomer = $db->query('SELECT * FROM customers WHERE id = ' . $goodsCustomerId)->fetch(PDO::FETCH_ASSOC);
$creditProductId = (int)$db->query("SELECT id FROM products WHERE name = 'Store credit' LIMIT 1")->fetchColumn();
if ($creditProductId <= 0) {
    $db->prepare("INSERT INTO products (name, price, description) VALUES ('Store credit', 0.00, ?)")
        ->execute(['Negative line for credits taken back at the door']);
    $creditProductId = (int)$db->lastInsertId();
}
$goodsOrderId = credit_make_order($db, $goodsCustomerId, $goodsDate, [
    ['product_id' => $productA, 'qty' => 10, 'price' => $priceA],
]);
$db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit)
     VALUES (?, ?, ?, ?, ?, 1)'
)->execute([$goodsOrderId, $creditProductId, 4, $priceA, round(-4 * $priceA, 2)]);
credit_assign($db, $goodsOrderId, $driverId, $goodsDate, 1);

$deliveries = route_manager_fetch_deliveries($db, $goodsDate, [$driverId]);
$gotItemCount = null;
foreach ($deliveries as $driverBlock) {
    foreach ($driverBlock['deliveries'] ?? [] as $delivery) {
        if ((int)($delivery['daily_order_id'] ?? 0) === $goodsOrderId) {
            $gotItemCount = (int)$delivery['item_count'];
        }
    }
}
assert_eq(10, $gotItemCount, 'route manager item_count is the 10 goods pieces, not 14');

$driverLoadSrc = (string)file_get_contents($root . '/driver_load.php');
assert_true(
    strpos($driverLoadSrc, 'bakery_order_goods_only_sql($db, \'doi\')') !== false
        && strpos($driverLoadSrc, 'AS required_quantity') !== false
        && strpos($driverLoadSrc, '{$goodsSql}') !== false,
    'source check: driver_load.php required_quantity query uses the goods helper'
);

$healthRows = bakery_account_health_rows($db, $goodsDate);
$healthOrdered = null;
foreach ($healthRows as $healthRow) {
    if ((int)($healthRow['customer_id'] ?? 0) === $goodsCustomerId) {
        $healthOrdered = (int)($healthRow['share_ordered_units'] ?? 0);
    }
}
assert_eq(10, $healthOrdered, 'account health ordered units ignore the door-credit quantity');

$brief = bakery_daily_brief_drivers($db, $goodsDate, ['links' => []], ['available' => false]);
$briefUnits = null;
foreach ($brief['routes'] as $route) {
    if ((int)$route['driver_id'] === $driverId) {
        $briefUnits = (int)$route['units'];
    }
}
assert_eq(10, $briefUnits, 'daily brief units per driver ignore door credits');

$reorderWeekday = bakery_standing_day_from_date($reorderDate);
$db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)'
)->execute([$goodsCustomerId, $productA, $reorderWeekday, 6]);
bakery_portal_cmd_apply_reorder($db, $goodsCustomer, $goodsOrderId, $reorderDate);
$reorderOrder = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ?');
$reorderOrder->execute([$goodsCustomerId, $reorderDate]);
$reorderOrderId = (int)$reorderOrder->fetchColumn();
$reorderCreditProduct = $db->prepare(
    'SELECT COUNT(*) FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?'
);
$reorderCreditProduct->execute([$reorderOrderId, $creditProductId]);
assert_eq(0, (int)$reorderCreditProduct->fetchColumn(), 'portal reorder copies no store-credit product line');
$reorderLineCount = $db->prepare('SELECT COUNT(*) FROM daily_order_items WHERE daily_order_id = ?');
$reorderLineCount->execute([$reorderOrderId]);
assert_eq(1, (int)$reorderLineCount->fetchColumn(), 'portal reorder target has exactly 1 line');
$reorderGoods = $db->prepare(
    'SELECT quantity FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?'
);
$reorderGoods->execute([$reorderOrderId, $productA]);
assert_eq(10, (int)$reorderGoods->fetchColumn(), 'portal reorder copies the 10 goods pieces');

if ($reorderOrderId > 0) {
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$reorderOrderId]);
    $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$reorderOrderId]);
}
$db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$goodsCustomerId]);
credit_wipe_date($db, $goodsDate);
$db->prepare('DELETE FROM customers WHERE id = ?')->execute([$goodsCustomerId]);

echo "\n=== Credit-only dated order on a standing customer is changed ===\n";
require_once $root . '/includes/customer_record.php';
require_once $root . '/includes/demand_review.php';
$creditOnlyDate = '2099-09-24';
$creditOnlyWeekday = bakery_standing_day_from_date($creditOnlyDate);
credit_wipe_date($db, $creditOnlyDate);
$db->prepare("INSERT INTO customers (name, address, is_active, sfb_origin) VALUES ('Credit Only Hub Cafe', '24 Credit Lane', 1, 'human')")
    ->execute();
$creditOnlyCustomerId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)'
)->execute([$creditOnlyCustomerId, $productA, $creditOnlyWeekday, 8]);
$db->prepare(
    "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'delivered', ?)"
)->execute([$creditOnlyCustomerId, $creditOnlyDate, round(-4 * $priceA, 2)]);
$creditOnlyOrderId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit)
     VALUES (?, ?, 4, ?, ?, 1)'
)->execute([$creditOnlyOrderId, $creditProductId, $priceA, round(-4 * $priceA, 2)]);

$hub = bakery_customer_record_date_context(
    $db,
    $creditOnlyCustomerId,
    $creditOnlyDate,
    $creditOnlyWeekday,
    bakery_customer_record_standing_routes($db, $creditOnlyCustomerId)
);
assert_eq('changed', (string)($hub['state'] ?? ''), 'customer hub classifies a credit-only dated order as changed');

$review = bakery_demand_review_build($db, $creditOnlyDate, []);
$reviewState = null;
foreach ($review['customers'] as $customer) {
    if ((int)$customer['customer_id'] === $creditOnlyCustomerId) {
        $reviewState = (string)$customer['state'];
    }
}
assert_eq('changed', (string)$reviewState, 'demand review classifies the same credit-only dated order as changed');

$db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$creditOnlyOrderId]);
$db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$creditOnlyOrderId]);
$db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$creditOnlyCustomerId]);
credit_wipe_date($db, $creditOnlyDate);
$db->prepare('DELETE FROM customers WHERE id = ?')->execute([$creditOnlyCustomerId]);

echo "\n=== Summary ===\n";
echo "Passed: {$GLOBALS['TEST_PASS']}\n";
echo "Failed: {$GLOBALS['TEST_FAIL']}\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);

function assert_float_near($expected, $actual, $message, $epsilon = 0.01) {
    assert_true(abs((float)$expected - (float)$actual) <= $epsilon, $message);
}
