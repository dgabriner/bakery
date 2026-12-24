<?php
/**
 * Delivery: the pan dulce split by product, and items counted apart (#213).
 *
 * - A total above or below the order is split in the order's mix, marked
 *   estimated, and every piece is billed. Nothing is left unallocated.
 * - Barras and bolillos (products.counted_separately, migration 128) stay out
 *   of the piece total, the piece price, the split and door credits. Each is
 *   counted and billed on its own line at its own price.
 * - A store price (customer_product_prices) applies on any tier, and makes
 *   the driver ask for that item at the store.
 *
 * CLI / local bakerysf_test only. Cleans up its own rows.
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
require_once $root . '/includes/hosted_migration_runtime.php';

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $msg . "\n";
    if ($ok) {
        $pass++;
    } else {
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
$assert_money = static function (float $expected, float $actual, string $msg) use ($assert): void {
    $assert(abs($expected - $actual) < 0.005, $msg . " (expected=$expected actual=$actual)");
};

$assert(bakery_counted_separately_ready($db), 'migration 128 added products.counted_separately');

// --- The split, short and over -----------------------------------------------
$plan = bakery_delivery_quantity_plan([
    ['id' => 1, 'quantity' => 45],
    ['id' => 2, 'quantity' => 10],
], 80);
$assert_eq([65, 15], array_column($plan['lines'], 'delivered'), 'over total: 80 in a 45 + 10 mix is 65 and 15');
$assert_eq([1, 1], array_column($plan['lines'], 'estimated'), 'over total: the split is marked estimated');
$assert_eq(0, $plan['unallocated'], 'over total: nothing is left unallocated');

$plan = bakery_delivery_quantity_plan([
    ['id' => 1, 'quantity' => 45],
    ['id' => 2, 'quantity' => 10],
], 40);
$assert_eq([33, 7], array_column($plan['lines'], 'delivered'), 'short total: 40 in a 45 + 10 mix is 33 and 7');
$assert_eq([1, 1], array_column($plan['lines'], 'estimated'), 'short total: the split is marked estimated');

$plan = bakery_delivery_quantity_plan([
    ['id' => 1, 'quantity' => 45],
    ['id' => 2, 'quantity' => 10],
], 55);
$assert_eq([45, 10], array_column($plan['lines'], 'delivered'), 'exact total keeps the order');
$assert_eq([0, 0], array_column($plan['lines'], 'estimated'), 'exact total is not an estimate');

$plan = bakery_delivery_quantity_plan([
    ['id' => 5, 'quantity' => 1],
    ['id' => 3, 'quantity' => 1],
], 1);
$assert_eq([0, 1], array_column($plan['lines'], 'delivered'), 'a tie goes to the lower line id, as on the driver sheet');

$plan = bakery_delivery_quantity_plan([
    ['id' => 1, 'quantity' => 0],
], 12);
$assert_eq(12, $plan['unallocated'], 'with nothing ordered to split by, the pieces stay unallocated');

// --- Fixtures ----------------------------------------------------------------
$tag = 'CS' . getmypid();
$panDough = (int)$db->query(
    "SELECT dt.id FROM dough_types dt JOIN product_lines pl ON pl.id = dt.product_line_id
     WHERE pl.name = 'Pan Dulce' ORDER BY dt.id LIMIT 1"
)->fetchColumn();
$otherDough = (int)$db->query(
    "SELECT dt.id FROM dough_types dt JOIN product_lines pl ON pl.id = dt.product_line_id
     WHERE pl.name <> 'Pan Dulce' ORDER BY dt.id LIMIT 1"
)->fetchColumn();
$driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
if ($panDough <= 0 || $otherDough <= 0 || $driverId <= 0) {
    throw new RuntimeException('bakerysf_test lacks a Pan Dulce dough type, another dough type, or a driver');
}

$addProduct = static function (string $name, int $dough, float $price, int $separate) use ($db): int {
    $db->prepare('INSERT INTO products (name, dough_type_id, price, counted_separately) VALUES (?, ?, ?, ?)')
        ->execute([$name, $dough, $price, $separate]);
    return (int)$db->lastInsertId();
};
$addCustomer = static function (string $name, ?float $panPrice) use ($db): int {
    $db->prepare(
        "INSERT INTO customers (name, zone, payment_collection, is_active, pricing_tier, default_pan_dulce_price)
         VALUES (?, 'Test', 'cod', 1, 'retail', ?)"
    )->execute([$name, $panPrice]);
    return (int)$db->lastInsertId();
};

$pdOne = $addProduct($tag . ' PD One', $panDough, 0.69, 0);
$pdTwo = $addProduct($tag . ' PD Two', $panDough, 0.69, 0);
$barra = $addProduct($tag . ' Barra', $panDough, 5.00, 1);
$bolillo = $addProduct($tag . ' Bolillo', $otherDough, 0.75, 1);
$storeA = $addCustomer($tag . ' Store A', 0.70);
$storeB = $addCustomer($tag . ' Store B', null);
$db->prepare('INSERT INTO customer_product_prices (customer_id, product_id, unit_price) VALUES (?, ?, ?)')
    ->execute([$storeA, $bolillo, 0.50]);
bakery_counted_separately_forget();
bakery_customer_product_prices_forget();

$orderIds = [];
$date = '2099-10-0';
$day = 1;
$makeOrder = static function (int $customerId, array $lines) use ($db, $driverId, &$orderIds, &$day, $date): int {
    $orderDate = $date . $day;
    $day++;
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'out_for_delivery', 0)")
        ->execute([$customerId, $orderDate]);
    $id = (int)$db->lastInsertId();
    $orderIds[] = $id;
    $item = $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($lines as [$productId, $qty, $price]) {
        $item->execute([$id, $productId, $qty, $price, $price === null ? null : round($qty * $price, 2)]);
    }
    $db->prepare(
        "INSERT INTO daily_order_assignments
         (daily_order_id, driver_id, delivery_date, route_order, scheduled_delivery_time, delivery_status)
         VALUES (?, ?, ?, 1, '08:00:00', 'pending')"
    )->execute([$id, $driverId, $orderDate]);
    return $id;
};
$lines = static function (int $orderId) use ($db): array {
    $stmt = $db->prepare(
        'SELECT product_id, quantity, delivered_quantity, delivered_quantity_estimated, unit_price, line_total
         FROM daily_order_items WHERE daily_order_id = ? AND COALESCE(is_store_credit, 0) = 0'
    );
    $stmt->execute([$orderId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['product_id']] = $row;
    }
    return $out;
};
$header = static function (int $orderId) use ($db): array {
    $stmt = $db->prepare('SELECT delivered_pieces, delivery_order_total, total_amount, unallocated_delivered_pieces FROM daily_orders WHERE id = ?');
    $stmt->execute([$orderId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
};

try {
    // --- Prices ---------------------------------------------------------------
    $custA = ['id' => $storeA, 'pricing_tier' => 'retail', 'default_pan_dulce_price' => 0.70];
    $custB = ['id' => $storeB, 'pricing_tier' => 'retail', 'default_pan_dulce_price' => null];
    $assert_money(0.70, (float)bakery_resolve_customer_price($db, $custA, ['id' => $pdOne, 'price' => 0.69, 'product_line_name' => 'Pan Dulce']), 'a pan dulce piece takes the store pan dulce price');
    $assert_money(5.00, (float)bakery_resolve_customer_price($db, $custA, ['id' => $barra, 'price' => 5.00, 'product_line_name' => 'Pan Dulce']), 'a barra never takes the store pan dulce piece price');
    $assert_money(5.00, (float)bakery_resolve_customer_price($db, $custA, ['id' => $barra]), 'a barra without a price in the probe takes its catalog price');
    $assert_money(0.50, (float)bakery_resolve_customer_price($db, $custA, ['id' => $bolillo, 'price' => 0.75]), 'a store price applies on the retail tier');
    $assert_money(0.75, (float)bakery_resolve_customer_price($db, $custB, ['id' => $bolillo, 'price' => 0.75]), 'a store with no price of its own takes the catalog price');

    // --- Store A: over total, barras on the order, bolillos asked by store price ---
    $a1 = $makeOrder($storeA, [[$pdOne, 30, 0.70], [$pdTwo, 20, 0.70], [$barra, 4, 5.00]]);
    $invoice = bakery_delivery_invoice($db, $a1);
    $assert_eq(50, (int)$invoice['ordered_pieces'], 'barras are not pan dulce pieces in the ordered count');
    $assert_money(0.70, (float)$invoice['average_price'], 'the piece price is the pan dulce lines only');
    $separate = [];
    foreach ($invoice['separate_items'] as $row) {
        $separate[(int)$row['product_id']] = $row;
    }
    $assert(isset($separate[$barra], $separate[$bolillo]), 'the sheet lists every counted-apart product');
    $assert($separate[$barra]['ask'] === true && (int)$separate[$barra]['quantity'] === 4, 'barras on the order are asked, with the ordered count');
    $assert($separate[$bolillo]['ask'] === true && (int)$separate[$bolillo]['line_id'] === 0, 'a store price asks for bolillos with no line on the order');
    $assert_money(0.50, (float)$separate[$bolillo]['unit_price'], 'the bolillo question shows the store price');

    bakery_confirm_delivery($db, $a1, 60, 2, [
        'amount_collected' => 70.60,
        'separate_quantities' => [$barra => 5, $bolillo => 10],
    ]);
    $rows = $lines($a1);
    $assert_eq(36, (int)$rows[$pdOne]['delivered_quantity'], 'over total split: 60 in a 30 + 20 mix gives 36');
    $assert_eq(24, (int)$rows[$pdTwo]['delivered_quantity'], 'over total split: and 24');
    $assert_eq(1, (int)$rows[$pdOne]['delivered_quantity_estimated'], 'the split pan dulce lines are estimated');
    $assert_eq(5, (int)$rows[$barra]['delivered_quantity'], 'the driver barras count is booked on the barras line');
    $assert_eq(0, (int)$rows[$barra]['delivered_quantity_estimated'], 'a barras count is the driver count, not an estimate');
    $assert_money(25.00, (float)$rows[$barra]['line_total'], 'barras bill at $5 each');
    $assert(isset($rows[$bolillo]), 'a bolillos count with no line adds a line');
    $assert_eq(10, (int)$rows[$bolillo]['delivered_quantity'], 'the added bolillos line carries the count');
    $assert_money(0.50, (float)$rows[$bolillo]['unit_price'], 'the added bolillos line takes the store price');
    $h = $header($a1);
    $assert_eq(60, (int)$h['delivered_pieces'], 'delivered pieces are pan dulce only');
    $assert_eq(0, (int)$h['unallocated_delivered_pieces'], 'no pan dulce pieces are unallocated');
    // 36 * .70 + 24 * .70 + 5 * 5 + 10 * .50 - 2 * .70
    $assert_money(70.60, (float)$h['delivery_order_total'], 'the stop total is every line, less door credits at the piece price');
    $alloc = bakery_inventory_allocate_delivery_credits($db, $a1, 2);
    $assert(!isset($alloc['by_product'][$barra]) && !isset($alloc['by_product'][$bolillo]), 'door credits never land on barras or bolillos');
    $assert_eq(2, array_sum($alloc['by_product']), 'both door credits land on pan dulce');

    // --- Store B: nothing asked, one tap adds barras at this stop ------------------
    $b1 = $makeOrder($storeB, [[$pdOne, 10, 0.69]]);
    $invoice = bakery_delivery_invoice($db, $b1);
    $asked = array_filter($invoice['separate_items'], static function ($row) { return $row['ask'] === true; });
    $assert_eq(0, count($asked), 'a store with no barras or bolillos is not asked for them');
    bakery_confirm_delivery($db, $b1, 10, 0, [
        'amount_collected' => 16.90,
        'separate_quantities' => [$barra => 2],
    ]);
    $rows = $lines($b1);
    $assert_eq(2, (int)($rows[$barra]['delivered_quantity'] ?? 0), 'barras added at the door are booked');
    $assert_money(5.00, (float)($rows[$barra]['unit_price'] ?? 0), 'barras added at the door take the catalog price');
    $assert(!isset($rows[$bolillo]), 'a product the driver did not add gets no line');
    $assert_money(16.90, (float)$header($b1)['delivery_order_total'], 'the stop total carries the added barras');

    // --- A stop that took only barras is not empty ---------------------------------
    $b2 = $makeOrder($storeB, [[$barra, 3, 5.00]]);
    $invoice = bakery_delivery_invoice($db, $b2);
    $assert(!bakery_delivery_order_is_empty($invoice), 'an order with only barras is not empty');
    bakery_confirm_delivery($db, $b2, 0, 0, ['amount_collected' => 15.00, 'separate_quantities' => [$barra => 3]]);
    $assert_money(15.00, (float)$header($b2)['delivery_order_total'], 'a barras-only stop bills the barras');

    $a2 = $makeOrder($storeA, []);
    $refused = false;
    try {
        bakery_confirm_delivery($db, $a2, 0, 0, ['amount_collected' => 0]);
    } catch (Throwable $e) {
        $refused = true;
    }
    $assert($refused, 'an empty stop with nothing typed is still refused');
    bakery_confirm_delivery($db, $a2, 0, 0, ['amount_collected' => 3.00, 'separate_quantities' => [$bolillo => 6]]);
    $rows = $lines($a2);
    $assert_eq(6, (int)($rows[$bolillo]['delivered_quantity'] ?? 0), 'an empty stop that took bolillos is booked');
    $assert_money(3.00, (float)$header($a2)['delivery_order_total'], 'and billed at the store price');

    // --- Typed piece price and price repair leave barras alone ---------------------
    $b3 = $makeOrder($storeB, [[$pdOne, 10, 0.69], [$barra, 2, 5.00]]);
    bakery_apply_driver_price($db, $b3, 0.80);
    $rows = $lines($b3);
    $assert_money(0.80, (float)$rows[$pdOne]['unit_price'], 'a typed piece price prices the pan dulce');
    $assert_money(5.00, (float)$rows[$barra]['unit_price'], 'a typed piece price never reprices barras');

    $a3 = $makeOrder($storeA, [[$pdOne, 10, null], [$barra, 2, null]]);
    bakery_delivery_repair_missing_item_prices($db, $a3);
    $rows = $lines($a3);
    $assert_money(0.70, (float)$rows[$pdOne]['unit_price'], 'an unset pan dulce price fills from the store price');
    $assert_money(5.00, (float)$rows[$barra]['unit_price'], 'an unset barras price fills from its catalog price, not the piece price');

    // --- An unanswered barras line keeps its ordered count ---------------------------
    $a4 = $makeOrder($storeA, [[$pdOne, 12, 0.70], [$barra, 3, 5.00]]);
    bakery_confirm_delivery($db, $a4, 12, 0, ['amount_collected' => 23.40]);
    $rows = $lines($a4);
    $assert_eq(3, (int)$rows[$barra]['delivered_quantity'], 'barras nobody answered are delivered as ordered');
    $assert_money(23.40, (float)$header($a4)['delivery_order_total'], 'and billed');
} finally {
    if ($orderIds) {
        $in = implode(',', array_map('intval', $orderIds));
        $db->exec("DELETE FROM inventory_movements WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_orders WHERE id IN ({$in})");
    }
    $productIds = [$pdOne, $pdTwo, $barra, $bolillo];
    // Door credits post stock rows for the test products.
    foreach (['inventory_movements', 'product_inventory_days'] as $stockTable) {
        if (table_exists($db, $stockTable)) {
            $db->prepare("DELETE FROM {$stockTable} WHERE product_id IN (?, ?, ?, ?)")->execute($productIds);
        }
    }
    $db->prepare('DELETE FROM customer_product_prices WHERE customer_id IN (?, ?)')->execute([$storeA, $storeB]);
    $db->prepare('DELETE FROM customers WHERE id IN (?, ?)')->execute([$storeA, $storeB]);
    $db->prepare('DELETE FROM products WHERE id IN (?, ?, ?, ?)')->execute($productIds);
}

// --- Migration, sheet and copy ----------------------------------------------------
$migration = (string)file_get_contents($root . '/database/schema/128_counted_separately_items.sql');
[$safe] = bakery_hosted_migration_sql_safe($migration);
$assert($safe === true, 'migration 128 passes the Live additive SQL check');
$assert(bakery_hosted_migration_sql_user_refusal($migration) === '', 'migration 128 does not touch users');
$assert(in_array('128_counted_separately_items', include $root . '/includes/schema_git_ids.php', true), 'migration 128 is in the shipped id list');

$driverPage = (string)file_get_contents($root . '/driver.php');
foreach (['deliveryProductCountsToggle', 'deliveryProductCountsReset', 'deliverySeparateCounts', 'deliverySeparateCountList', 'deliverySeparateAdd'] as $id) {
    $assert(strpos($driverPage, 'id="' . $id . '"') !== false, 'driver sheet has #' . $id);
}
$script = (string)file_get_contents($root . '/includes/driver_delivery.js');
$assert(strpos($script, 'separate_delivered[') !== false, 'the sheet posts barras and bolillos counts');
$assert(strpos($script, 'function estimateProductCounts') !== false, 'the sheet previews the same split the server books');

// #300: drivers could not get past a blank bolillo box. Each row is a − / +
// stepper that starts at the ordered count or 0, never blank, right under the pieces.
$separatePos = strpos($driverPage, 'id="deliverySeparateCounts"');
$splitPos = strpos($driverPage, 'id="deliveryProductCountsToggle"');
$piecesPos = strpos($driverPage, 'id="deliveryPiecesInput"');
$assert($separatePos !== false && $piecesPos !== false && $splitPos !== false
    && $piecesPos < $separatePos && $separatePos < $splitPos, 'barras and bolillos sit right under the pieces count');
$assert(strpos($driverPage, "bakery_te('driver.separate_heading_apart')") !== false, 'the box says they are not in the pieces');
$assert(strpos($driverPage, "'separate_less' => bakery_t('driver.separate_less')") !== false
    && strpos($driverPage, "'separate_more' => bakery_t('driver.separate_more')") !== false, 'the sheet gets the stepper labels');
$assert(preg_match("/function separateRowValue\\(item\\) \\{.*?return '0';\\s*\\}/s", $script) === 1, 'a barras or bolillos row starts at 0, not blank');
$assert(strpos($script, 'data-separate-step="-1"') !== false && strpos($script, 'data-separate-step="1"') !== false, 'each row has − and +');
$assert(strpos($script, 'function stepSeparateCount') !== false, 'the − and + change the row count');
$assert(preg_match("/function readSeparateCounts\\(\\) \\{.*?parsed\\.state === 'empty'.*?value: 0/s", $script) === 1, 'an emptied box saves as 0 instead of stopping Save');
$assert(strpos($script, "field.value = '1'") !== false, 'one tap on + Bolillo adds one');
$assert(strpos($script, 'separateTotalsSuffix()') !== false, 'the top line names the barras and bolillos counts');

$en = require $root . '/lang/en.php';
$es = require $root . '/lang/es.php';
foreach ([
    'driver.split_toggle_estimate', 'driver.split_toggle_typed', 'driver.split_estimate_hint',
    'driver.split_typed_hint', 'driver.split_use_estimate', 'driver.separate_heading',
    'driver.separate_question', 'driver.separate_each', 'driver.separate_add', 'driver.separate_required',
    'driver.separate_heading_apart', 'driver.separate_less', 'driver.separate_more',
] as $key) {
    $assert(isset($en[$key], $es[$key]) && $en[$key] !== $es[$key], 'English and Spanish copy: ' . $key);
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
