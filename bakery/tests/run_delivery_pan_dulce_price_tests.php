<?php
/**
 * A stored $0 Pan Dulce line is never repriced from today's store or catalog
 * price at confirm. When it is the only chargeable line, the driver gets the
 * price prompt and the typed price fills it. A store price of 0.00 is not
 * set. An explicit no-charge line stays $0.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';

// Prefer a fresh demo-fixture DB when no production snapshot is present.
$nightly = $root . '/storage/dumps/nightly';
$snapshots = glob($nightly . '/live_*.sql.gz') ?: [];
if ($snapshots) {
    bakery_reset_isolated_test_db($root);
} else {
    putenv('USE_PROD_DB=false');
    $_ENV['USE_PROD_DB'] = 'false';
    $_SERVER['USE_PROD_DB'] = 'false';
    putenv('DB_NAME=bakerysf_test');
    $_ENV['DB_NAME'] = 'bakerysf_test';
    $_SERVER['DB_NAME'] = 'bakerysf_test';
}

define('ACCESS_ALLOWED', true);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/complete_delivery.php';
require_once $root . '/includes/customer_portal.php';

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        echo "PASS  $msg\n";
        $pass++;
        return;
    }
    echo "FAIL  $msg\n";
    $fail++;
};

$customerId = (int)$db->query(
    "SELECT id FROM customers WHERE default_pan_dulce_price IS NOT NULL AND default_pan_dulce_price > 0 ORDER BY id LIMIT 1"
)->fetchColumn();
$assert($customerId > 0, 'fixture customer with default pan dulce price');

$storePrice = (float)$db->query(
    "SELECT default_pan_dulce_price FROM customers WHERE id = {$customerId}"
)->fetchColumn();
$assert($storePrice > 0, 'store default pan dulce price is positive');

$productId = (int)$db->query(
    "SELECT p.id
     FROM products p
     JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id
     WHERE pl.name = 'Pan Dulce'
     ORDER BY p.id LIMIT 1"
)->fetchColumn();
$assert($productId > 0, 'pan dulce product exists');

$date = '2099-12-15';
$db->prepare('DELETE doi FROM daily_order_items doi INNER JOIN daily_orders do ON do.id = doi.daily_order_id WHERE do.customer_id = ? AND do.order_date = ?')
    ->execute([$customerId, $date]);
$db->prepare('DELETE FROM daily_orders WHERE customer_id = ? AND order_date = ?')
    ->execute([$customerId, $date]);

$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)")
    ->execute([$customerId, $date]);
$orderId = (int)$db->lastInsertId();
$assert($orderId > 0, 'daily order created');

// Stored $0 with quantity. Confirm must not replace it from today's catalog
// or from the store price. The line is flagged missing price and, as the only
// line on the stop, the driver is asked to type the price.
$db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
     VALUES (?, ?, 12, 0, 0)'
)->execute([$orderId, $productId]);
$beforeLine = (float)$db->query(
    "SELECT line_total FROM daily_order_items WHERE daily_order_id = {$orderId} LIMIT 1"
)->fetchColumn();
$assert(abs($beforeLine - 0.0) < 0.005, 'before confirm the line total is $0.00');

$preview = bakery_delivery_invoice($db, $orderId);
$assert(bakery_delivery_pricing_missing($preview), 'an all-$0 stop asks the driver for a price (pricing_missing)');
$assert((int)($preview['items'][0]['missing_price'] ?? 0) === 1, 'preview flags the stored $0 line as missing price');
$assert(abs((float)$preview['items'][0]['unit_price'] - 0.0) < 0.005, 'preview line stays $0.00');
$assert(abs((float)$preview['order_total'] - 0.0) < 0.005, 'preview total stays $0.00');

$summary = bakery_delivery_summary($db, $orderId);
$assert($summary['pricing_missing'] === true, 'summary sends pricing_missing so the phone shows the price prompt');

$saved = (float)$db->query(
    "SELECT unit_price FROM daily_order_items WHERE daily_order_id = {$orderId} LIMIT 1"
)->fetchColumn();
$assert(abs($saved - 0.0) < 0.005, 'repair does not write the store price onto the stored $0 line');

$typedRefused = false;
try {
    bakery_confirm_delivery($db, $orderId, 12, 0, ['amount_collected' => 0]);
} catch (Exception $e) {
    $typedRefused = strpos($e->getMessage(), 'price per piece') !== false;
}
$assert($typedRefused, 'confirm without a typed price is refused instead of billing $0 or the store price');
$typed = round($storePrice + 0.25, 2);
$result = bakery_confirm_delivery($db, $orderId, 12, 0, ['amount_collected' => round(12 * $typed, 2), 'price_per_piece' => $typed]);
$assert(!empty($result['success']), 'confirm succeeds with the typed price');
$assert(abs((float)$result['total'] - round(12 * $typed, 2)) < 0.005, 'after confirm the total is 12 x the typed price, not the store price');
$afterLine = (float)$db->query(
    "SELECT line_total FROM daily_order_items WHERE daily_order_id = {$orderId} LIMIT 1"
)->fetchColumn();
$assert(abs($afterLine - round(12 * $typed, 2)) < 0.005, 'after confirm the line total is 12 x the typed price');

// Resolve helper: blank catalog + store default still prices the line.
$resolved = bakery_resolve_customer_price($db, [
    'id' => $customerId,
    'pricing_tier' => 'retail',
    'default_pan_dulce_price' => $storePrice,
], [
    'id' => $productId,
    'price' => 0,
    'product_line_name' => 'Pan Dulce',
]);
$assert(abs($resolved - $storePrice) < 0.005, 'resolve_customer_price prefers store default over zero catalog');

$resolvedMissingLine = bakery_resolve_customer_price($db, [
    'id' => $customerId,
    'pricing_tier' => 'retail',
    'default_pan_dulce_price' => $storePrice,
], [
    'id' => $productId,
    'price' => 0,
    'product_line_name' => '',
]);
$assert(abs($resolvedMissingLine - $storePrice) < 0.005, 'resolve_customer_price falls back to store default when product line missing');

// Standard-pricing store (no custom default): zero lines inherit catalog price.
$standardCustomerId = (int)$db->query(
    "SELECT id FROM customers
     WHERE default_pan_dulce_price IS NULL OR default_pan_dulce_price = '' OR default_pan_dulce_price = 0
     ORDER BY id LIMIT 1"
)->fetchColumn();
$assert($standardCustomerId > 0, 'fixture customer on standard pricing');
$catalogPrice = (float)$db->query("SELECT price FROM products WHERE id = {$productId}")->fetchColumn();
$assert($catalogPrice > 0, 'pan dulce catalog price is positive');

$stdDate = '2099-12-16';
$db->prepare('DELETE doi FROM daily_order_items doi INNER JOIN daily_orders do ON do.id = doi.daily_order_id WHERE do.customer_id = ? AND do.order_date = ?')
    ->execute([$standardCustomerId, $stdDate]);
$db->prepare('DELETE FROM daily_orders WHERE customer_id = ? AND order_date = ?')
    ->execute([$standardCustomerId, $stdDate]);
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)")
    ->execute([$standardCustomerId, $stdDate]);
$stdOrderId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
     VALUES (?, ?, 10, 0, 0)'
)->execute([$stdOrderId, $productId]);

$stdBefore = (float)$db->query(
    "SELECT line_total FROM daily_order_items WHERE daily_order_id = {$stdOrderId} LIMIT 1"
)->fetchColumn();
$assert(abs($stdBefore - 0.0) < 0.005, 'before confirm the standard-store line total is $0.00');
$stdPreview = bakery_delivery_invoice($db, $stdOrderId);
$assert((int)($stdPreview['items'][0]['missing_price'] ?? 0) === 1, 'standard store $0 line is flagged missing price');
$assert(abs((float)$stdPreview['items'][0]['unit_price'] - 0.0) < 0.005, 'standard store preview does not use today\'s catalog');

$assert(bakery_delivery_pricing_missing($stdPreview), 'standard store all-$0 stop asks the driver for a price');
$stdResult = bakery_confirm_delivery($db, $stdOrderId, 10, 0, [
    'amount_collected' => 22.50,
    'price_per_piece' => 2.25,
]);
$assert(!empty($stdResult['success']), 'standard store confirm succeeds with the typed price');
$assert(abs((float)$stdResult['total'] - 22.50) < 0.005, 'after confirm the standard-store total is 10 x $2.25 = $22.50');
$stdAfter = (float)$db->query(
    "SELECT unit_price FROM daily_order_items WHERE daily_order_id = {$stdOrderId} LIMIT 1"
)->fetchColumn();
$assert(abs($stdAfter - 2.25) < 0.005, 'after confirm the standard-store line is the typed $2.25, not the catalog price');

require_once $root . '/includes/pan_dulce_standards.php';
$stamp = 'pdzero' . bin2hex(random_bytes(3));
$db->prepare(
    'INSERT INTO customers (name, zone, email, address, phone, is_active, default_pan_dulce_price)
     VALUES (?, ?, ?, ?, ?, 1, 0.00)'
)->execute([$stamp, 'North Zone', $stamp . '@example.test', '1 Standard Street', '555-0108']);
$zeroStoreId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, '2099-12-17', 'pending', 0)")
    ->execute([$zeroStoreId]);
$zeroStoreOrder = (int)$db->lastInsertId();
$beforeLines = (int)$db->query(
    "SELECT COUNT(*) FROM daily_order_items WHERE daily_order_id = {$zeroStoreOrder}"
)->fetchColumn();
$assert($beforeLines === 0, 'before the standard apply the order has no line dollars');
$applied = bakery_apply_pan_dulce_daily_standard($db, $zeroStoreOrder, 1.0);
$assert((int)$applied['updated'] > 0, 'a 0.00 store price still writes the Pan Dulce standard quantities');
$catalogLine = $db->prepare(
    'SELECT doi.quantity, doi.unit_price, doi.line_total, p.price
     FROM daily_order_items doi
     JOIN products p ON p.id = doi.product_id
     WHERE doi.daily_order_id = ? AND doi.product_id = ?'
);
$catalogLine->execute([$zeroStoreOrder, $productId]);
$catalogRow = $catalogLine->fetch(PDO::FETCH_ASSOC);
$assert(is_array($catalogRow), 'the Pan Dulce product is on the dated order');
$expectedCatalogTotal = round((int)$catalogRow['quantity'] * $catalogPrice, 2);
$assert(abs((float)$catalogRow['unit_price'] - $catalogPrice) < 0.005, 'a store price of 0.00 uses the catalog price, not $0.00');
$assert(abs((float)$catalogRow['line_total'] - $expectedCatalogTotal) < 0.005, 'after apply the line total is quantity times the catalog price');

$markId = (int)$db->query(
    "SELECT id FROM daily_order_items WHERE daily_order_id = {$zeroStoreOrder} AND product_id = {$productId}"
)->fetchColumn();
$db->prepare('UPDATE daily_order_items SET is_no_charge = 1, unit_price = 0, line_total = 0 WHERE id = ?')
    ->execute([$markId]);
$markedBefore = (float)$db->query("SELECT line_total FROM daily_order_items WHERE id = {$markId}")->fetchColumn();
$assert(abs($markedBefore - 0.0) < 0.005, 'before the next apply the no-charge line total is $0.00');
$db->prepare('UPDATE customers SET default_pan_dulce_price = ? WHERE id = ?')->execute([2.50, $zeroStoreId]);
bakery_apply_pan_dulce_daily_standard($db, $zeroStoreOrder, 1.0);
$markedAfter = $db->query(
    "SELECT quantity, unit_price, line_total, is_no_charge FROM daily_order_items WHERE id = {$markId}"
)->fetch(PDO::FETCH_ASSOC);
$assert((int)$markedAfter['is_no_charge'] === 1, 'the no-charge mark stays on the line');
$assert(abs((float)$markedAfter['unit_price'] - 0.0) < 0.005, 'a no-charge line stays $0.00 when the store price is $2.50');
$assert(abs((float)$markedAfter['line_total'] - 0.0) < 0.005, 'after apply the no-charge line total is still $0.00');
$db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$zeroStoreOrder]);
$db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$zeroStoreOrder]);
$db->prepare('DELETE FROM customers WHERE id = ?')->execute([$zeroStoreId]);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
