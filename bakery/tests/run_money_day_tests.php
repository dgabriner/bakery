<?php
/**
 * Ordered, billed, and cash recorded for one fixture day.
 * Made-up stores and round dollars. bakerysf_test only.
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

require_once $root . '/includes/money_day.php';
require_once $root . '/includes/cod_turnins.php';

function money_float($expected, $actual, string $message): void
{
    if ($expected === null || $actual === null) {
        assert_true($expected === null && $actual === null, $message . ' (expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true) . ')');
        return;
    }
    assert_true(abs((float)$expected - (float)$actual) < 0.005, $message . " (expected={$expected} actual={$actual})");
}

function money_questions(PDO $db): int
{
    $row = $db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM);
    return (int)($row[1] ?? 0);
}

echo "Variance rule\n";
assert_true(!bakery_money_day_variance_is_real(null, 10.00), 'no recorded cash is not a real variance');
assert_true(!bakery_money_day_variance_is_real(10.00, null), 'no turn-in is not a real variance');
assert_true(!bakery_money_day_variance_is_real(10.00, 9.00), 'a one dollar gap is not painted as a real variance');
assert_true(bakery_money_day_variance_is_real(10.00, 8.99), 'a gap over one dollar is a real variance');

$src = (string)file_get_contents($root . '/includes/money_day.php');
assert_true(strpos($src, 'products.price') === false, 'money day never reads the catalog price');
assert_true(strpos($src, 'route_manager_estimate_amount') === false, 'money day does not reuse the mixed route estimate');
assert_true(substr_count($src, '->prepare(') + substr_count($src, '->query(') <= 6, 'money day source keeps a fixed set of queries');

$date = '2019-07-07';
$suffix = substr(uniqid('', true), -8);
$panId = (int)$db->query(
    "SELECT p.id FROM products p
     INNER JOIN dough_types dt ON dt.id = p.dough_type_id
     INNER JOIN product_lines pl ON pl.id = dt.product_line_id
     WHERE pl.name = 'Pan Dulce' ORDER BY p.id LIMIT 1"
)->fetchColumn();
assert_true($panId > 0, 'a Pan Dulce product exists for the fixture lines');
$creditId = (int)$db->query("SELECT id FROM products WHERE name = 'Store credit' LIMIT 1")->fetchColumn();
assert_true($creditId > 0, 'the store credit product exists');

$db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute(['North Driver ' . $suffix]);
$northId = (int)$db->lastInsertId();
$db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute(['South Driver ' . $suffix]);
$southId = (int)$db->lastInsertId();

$driverRole = (int)$db->query("SELECT id FROM roles WHERE slug = 'driver' LIMIT 1")->fetchColumn();
$managerRole = (int)$db->query("SELECT id FROM roles WHERE slug = 'manager' LIMIT 1")->fetchColumn();
$db->prepare(
    'INSERT INTO users (email, password_hash, display_name, role_id, driver_id, is_active)
     VALUES (?, ?, ?, ?, ?, 1)'
)->execute(['north-driver-' . $suffix . '@sourflour.test', 'test-hash', 'North Driver User', $driverRole, $northId]);
$driverUserId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO users (email, password_hash, display_name, role_id, is_active)
     VALUES (?, ?, ?, ?, 1)'
)->execute(['south-manager-' . $suffix . '@sourflour.test', 'test-hash', 'South Manager User', $managerRole]);
$managerUserId = (int)$db->lastInsertId();

$insertCustomer = static function (string $name, string $terms) use ($db, $suffix): int {
    $collection = $terms === 'cod' ? 'cod' : 'signature';
    $db->prepare(
        'INSERT INTO customers (name, zone, email, address, phone, payment_collection, payment_terms, is_active)
         VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
    )->execute([
        $name,
        'North Zone',
        strtolower(str_replace(' ', '-', $name)) . '-' . $suffix . '@sourflour.test',
        '1 Fixture Street',
        '555-0100',
        $collection,
        $terms,
    ]);
    return (int)$db->lastInsertId();
};

$cashStore = $insertCustomer('Oak Cash Stop ' . $suffix, 'cod');
$openCashStore = $insertCustomer('Pine Open Cash ' . $suffix, 'cod');
$invoiceStore = $insertCustomer('Maple Invoice Stop ' . $suffix, 'invoice');
$unconfirmedStore = $insertCustomer('Cedar Unconfirmed ' . $suffix, 'cod');
$prepaidStore = $insertCustomer('Birch Prepaid Stop ' . $suffix, 'cod');
$southStore = $insertCustomer('Elm South Stop ' . $suffix, 'cod');

$insertStop = static function (
    int $customerId,
    int $driverId,
    float $orderedQty,
    float $unit,
    ?float $billed,
    ?float $collected,
    bool $confirmed,
    string $status
) use ($db, $date, $panId): int {
    $header = $billed !== null ? $billed : round($orderedQty * $unit, 2);
    if ($confirmed) {
        $db->prepare(
            'INSERT INTO daily_orders
                (customer_id, order_date, status, total_amount, delivery_order_total, delivery_confirmed_at, driver_id, amount_collected, credits_taken_back)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)'
        )->execute([$customerId, $date, $status, $header, $billed, $date . ' 15:00:00', $driverId, $collected]);
    } else {
        $db->prepare(
            'INSERT INTO daily_orders
                (customer_id, order_date, status, total_amount, driver_id, amount_collected)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$customerId, $date, $status, $header, $driverId, $collected]);
    }
    $orderId = (int)$db->lastInsertId();
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, delivered_quantity, unit_price, line_total)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([
        $orderId,
        $panId,
        (int)$orderedQty,
        $confirmed ? (int)$orderedQty : null,
        $unit,
        round($orderedQty * $unit, 2),
    ]);
    static $routeOrder = [];
    $routeOrder[$driverId] = ($routeOrder[$driverId] ?? 0) + 1;
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([$orderId, $driverId, $date, $routeOrder[$driverId], $confirmed ? 'delivered' : 'pending']);
    return $orderId;
};

$createdOrders = [];
$createdCustomers = [$cashStore, $openCashStore, $invoiceStore, $unconfirmedStore, $prepaidStore, $southStore];
$createdUsers = [$driverUserId, $managerUserId];
$createdDrivers = [$northId, $southId];

try {
$cashOrder = $insertStop($cashStore, $northId, 4, 5.00, 16.00, 16.00, true, 'delivered');
$createdOrders[] = $cashOrder;
$db->prepare('UPDATE daily_orders SET credits_taken_back = 2 WHERE id = ?')->execute([$cashOrder]);
$db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit)
     VALUES (?, ?, 2, 2.00, -4.00, 1)'
)->execute([$cashOrder, $creditId]);

$openCashOrder = $insertStop($openCashStore, $northId, 3, 4.00, 12.00, null, true, 'delivered');
$invoiceOrder = $insertStop($invoiceStore, $northId, 3, 10.00, 30.00, null, true, 'delivered');
$unconfirmedOrder = $insertStop($unconfirmedStore, $northId, 2, 4.00, null, null, false, 'pending');
$prepaidOrder = $insertStop($prepaidStore, $northId, 2, 5.00, 10.00, null, true, 'delivered');
$db->prepare('UPDATE daily_orders SET square_invoice_id = ?, square_status = ? WHERE id = ?')
    ->execute(['sq_money_day_prepaid', 'PAID', $prepaidOrder]);
$southOrder = $insertStop($southStore, $southId, 4, 5.00, 20.00, 20.00, true, 'delivered');
array_push($createdOrders, $openCashOrder, $invoiceOrder, $unconfirmedOrder, $prepaidOrder, $southOrder);

bakery_cod_turnin_record($db, $northId, $date, 16.00, $driverUserId);
bakery_cod_turnin_record($db, $southId, $date, 18.00, $managerUserId);

$before = money_questions($db);
$day = bakery_money_day($db, $date);
$after = money_questions($db);
$queryDelta = $after - $before;
assert_true($queryDelta > 0 && $queryDelta <= 12, 'money day uses a fixed handful of queries (delta=' . $queryDelta . ')');

$byDriver = [];
foreach ($day['drivers'] as $row) {
    $byDriver[(int)$row['driver_id']] = $row;
}
assert_true(isset($byDriver[$northId]), 'north driver is on the day');
assert_true(isset($byDriver[$southId]), 'south driver is on the day');

$storeByOrder = static function (array $driver) use (&$storeByOrder): array {
    $out = [];
    foreach ($driver['stores'] as $store) {
        $out[(int)$store['order_id']] = $store;
    }
    return $out;
};

$north = $byDriver[$northId];
$northStores = $storeByOrder($north);
assert_eq('Oak Cash Stop ' . $suffix, (string)$northStores[$cashOrder]['store_name'], 'cash stop keeps the made-up store name');
money_float(20.00, $northStores[$cashOrder]['ordered'], 'door-credit stop ordered stays the goods before the credit');
money_float(16.00, $northStores[$cashOrder]['billed'], 'door-credit stop billed is the snapshot after the credit');
money_float(16.00, $northStores[$cashOrder]['collected_recorded'], 'door-credit stop collected is the recorded cash');
money_float(16.00, $northStores[$cashOrder]['cod_expected'], 'door-credit stop expected cash is the billed snapshot');
assert_true(empty($northStores[$cashOrder]['unconfirmed']), 'the cash stop is confirmed');

money_float(12.00, $northStores[$openCashOrder]['ordered'], 'COD stop without cash still has an ordered amount');
money_float(12.00, $northStores[$openCashOrder]['billed'], 'COD stop without cash still has a billed snapshot');
money_float(null, $northStores[$openCashOrder]['collected_recorded'], 'delivered COD with no cash recorded is not zero');
assert_eq('not_recorded', (string)$northStores[$openCashOrder]['cash_state'], 'missing cash is not recorded');
money_float(12.00, $northStores[$openCashOrder]['cod_expected'], 'expected cash still uses the billed snapshot when cash was not typed');

money_float(30.00, $northStores[$invoiceOrder]['ordered'], 'invoice stop ordered');
money_float(30.00, $northStores[$invoiceOrder]['billed'], 'invoice stop billed');
money_float(null, $northStores[$invoiceOrder]['collected_recorded'], 'invoice stop has no cash');
assert_eq('not_cash', (string)$northStores[$invoiceOrder]['cash_state'], 'invoice stop is not a cash stop');
money_float(null, $northStores[$invoiceOrder]['cod_expected'], 'invoice stop is not COD expected cash');

money_float(8.00, $northStores[$unconfirmedOrder]['ordered'], 'unconfirmed stop still shows what was ordered');
money_float(null, $northStores[$unconfirmedOrder]['billed'], 'unconfirmed stop billed is not recorded');
money_float(null, $northStores[$unconfirmedOrder]['collected_recorded'], 'unconfirmed stop is not cash');
assert_eq('not_recorded', (string)$northStores[$unconfirmedOrder]['cash_state'], 'unconfirmed cash is not recorded');
assert_true(!empty($northStores[$unconfirmedOrder]['unconfirmed']), 'unconfirmed stop is counted');
money_float(null, $northStores[$unconfirmedOrder]['cod_expected'], 'unconfirmed stop is not expected cash');

money_float(10.00, $northStores[$prepaidOrder]['ordered'], 'prepaid stop still shows ordered');
money_float(10.00, $northStores[$prepaidOrder]['billed'], 'prepaid stop still shows billed');
assert_eq('not_cash', (string)$northStores[$prepaidOrder]['cash_state'], 'Square prepaid without a reason is not cash');
money_float(null, $northStores[$prepaidOrder]['cod_expected'], 'Square prepaid stays out of expected cash');
assert_true(!empty($northStores[$prepaidOrder]['square_prepaid_excluded']), 'prepaid stop is marked excluded');

money_float(80.00, $north['ordered'], 'north ordered sums every store');
money_float(68.00, $north['billed'], 'north billed sums confirmed snapshots only');
money_float(16.00, $north['collected_recorded'], 'north collected is only the recorded cash');
money_float(28.00, $north['cod_expected'], 'north expected cash is billed COD stops that were delivered');
assert_eq(1, (int)$north['unconfirmed'], 'north has one unconfirmed stop');
assert_true(is_array($north['turnin']), 'north has a turn-in');
money_float(16.00, $north['turnin']['amount'], 'north turn-in amount');
assert_eq('driver', (string)$north['turnin']['recorded_by_role'], 'north turn-in was recorded by the driver');
assert_eq('North Driver User', (string)$north['turnin']['recorded_by_name'], 'north turn-in names the driver user');
assert_true(trim((string)$north['turnin']['recorded_at']) !== '', 'north turn-in has a time');
money_float(0.00, $north['variance'], 'north recorded cash matches the turn-in');
assert_true(empty($north['variance_alert']), 'a matching turn-in is not a red variance');

$south = $byDriver[$southId];
$southStores = $storeByOrder($south);
money_float(20.00, $southStores[$southOrder]['ordered'], 'south ordered');
money_float(20.00, $southStores[$southOrder]['billed'], 'south billed');
money_float(20.00, $southStores[$southOrder]['collected_recorded'], 'south collected');
money_float(20.00, $south['ordered'], 'south driver ordered');
money_float(20.00, $south['billed'], 'south driver billed');
money_float(20.00, $south['collected_recorded'], 'south driver collected');
money_float(20.00, $south['cod_expected'], 'south expected cash');
assert_eq(0, (int)$south['unconfirmed'], 'south has no unconfirmed stop');
assert_eq('manager', (string)$south['turnin']['recorded_by_role'], 'south turn-in was recorded by the manager');
assert_eq('South Manager User', (string)$south['turnin']['recorded_by_name'], 'south turn-in names the manager');
money_float(18.00, $south['turnin']['amount'], 'south turn-in amount');
money_float(2.00, $south['variance'], 'south variance is recorded cash minus the turn-in');
assert_true(!empty($south['variance_alert']), 'a two dollar gap is a real variance');

money_float(100.00, $day['ordered'], 'day ordered');
money_float(88.00, $day['billed'], 'day billed');
money_float(36.00, $day['collected_recorded'], 'day collected recorded');
money_float(48.00, $day['cod_expected'], 'day expected cash');
assert_eq(1, (int)$day['unconfirmed'], 'day unconfirmed count');

$db->prepare('UPDATE daily_orders SET amount_collected = 8.00 WHERE id = ?')->execute([$unconfirmedOrder]);
$db->prepare('UPDATE daily_orders SET amount_collected = 10.00 WHERE id = ?')->execute([$prepaidOrder]);
$afterCash = bakery_money_day($db, $date);
money_float(36.00, $afterCash['collected_recorded'], 'cash typed on an unconfirmed stop and a prepaid stop does not change collected');
money_float(48.00, $afterCash['cod_expected'], 'cash typed on an unconfirmed stop and a prepaid stop does not change expected cash');
$afterNorth = null;
foreach ($afterCash['drivers'] as $row) {
    if ((int)$row['driver_id'] === $northId) {
        $afterNorth = $row;
        break;
    }
}
$afterStores = $storeByOrder($afterNorth);
money_float(null, $afterStores[$unconfirmedOrder]['collected_recorded'], 'unconfirmed cash stays excluded');
money_float(null, $afterStores[$prepaidOrder]['collected_recorded'], 'prepaid cash stays excluded');

$overrideStore = $insertCustomer('Override Prepaid ' . $suffix, 'cod');
$unpricedStore = $insertCustomer('Unpriced Stop ' . $suffix, 'cod');
$emptyStore = $insertCustomer('Empty Unconfirmed ' . $suffix, 'cod');
$switchedStore = $insertCustomer('Switched Terms ' . $suffix, 'cod');
$failedStore = $insertCustomer('Failed Stop ' . $suffix, 'cod');
array_push($createdCustomers, $overrideStore, $unpricedStore, $emptyStore, $switchedStore, $failedStore);

$overrideOrder = $insertStop($overrideStore, $northId, 2, 5.00, 10.00, 10.00, true, 'delivered');
$db->prepare('UPDATE daily_orders SET square_invoice_id = ?, square_status = ?, cod_square_override_reason = ? WHERE id = ?')
    ->execute(['sq_money_day_override', 'PAID', 'Cash after the Square link failed', $overrideOrder]);
$unpricedOrder = $insertStop($unpricedStore, $northId, 2, 0.00, 0.00, null, true, 'delivered');
$db->prepare('UPDATE daily_order_items SET unit_price = 0, line_total = 0 WHERE daily_order_id = ?')->execute([$unpricedOrder]);
$db->prepare(
    'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, driver_id)
     VALUES (?, ?, ?, 0, ?)'
)->execute([$emptyStore, $date, 'pending', $northId]);
$emptyOrder = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
     VALUES (?, ?, ?, 20, ?)'
)->execute([$emptyOrder, $northId, $date, 'pending']);
$switchedOrder = $insertStop($switchedStore, $northId, 2, 7.00, 14.00, 14.00, true, 'delivered');
$db->prepare("UPDATE customers SET payment_terms = 'invoice', payment_collection = 'signature' WHERE id = ?")->execute([$switchedStore]);
$failedOrder = $insertStop($failedStore, $northId, 2, 6.00, 12.00, 12.00, true, 'delivered');
$db->prepare("UPDATE daily_order_assignments SET delivery_status = 'failed' WHERE daily_order_id = ?")->execute([$failedOrder]);
array_push($createdOrders, $overrideOrder, $unpricedOrder, $emptyOrder, $switchedOrder, $failedOrder);

$extra = bakery_money_day($db, $date);
$extraNorth = null;
foreach ($extra['drivers'] as $row) {
    if ((int)$row['driver_id'] === $northId) {
        $extraNorth = $row;
        break;
    }
}
$extraStores = $storeByOrder($extraNorth);
money_float(10.00, $extraStores[$overrideOrder]['collected_recorded'], 'a prepaid stop with an override and cash counts');
money_float(10.00, $extraStores[$overrideOrder]['cod_expected'], 'a prepaid override still has expected cash');
money_float(null, $extraStores[$unpricedOrder]['ordered'], 'an unpriced stop has no ordered amount');
assert_true(!isset($extraStores[$emptyOrder]), 'an unconfirmed stop with no pieces is left off the day');
money_float(14.00, $extraStores[$switchedOrder]['collected_recorded'], 'cash recorded at confirm still counts after the store moves to invoice');
assert_true(!empty($extraStores[$switchedOrder]['terms_changed']), 'the later terms change is flagged');
assert_true(!empty($extraStores[$failedOrder]['failed']), 'a failed stop stays on the driver');
money_float(null, $extraStores[$failedOrder]['billed'], 'a failed stop is kept out of billed');
money_float(null, $extraStores[$failedOrder]['collected_recorded'], 'a failed stop is kept out of cash');
assert_eq(1, (int)$extraNorth['failed'], 'north counts the failed stop');
assert_eq(1, (int)$extraNorth['unconfirmed'], 'the empty unconfirmed stop is not counted as not closed');
money_float(40.00, $extraNorth['collected_recorded'], 'north collected adds the override cash and the switched-terms cash');

$one = bakery_cod_turnin_get_with_recorder($db, $northId, $date);
assert_true(is_array($one), 'turn-in helper returns the north row');
assert_eq('driver', (string)$one['recorded_by_role'], 'turn-in helper returns the recorder role');
$forDate = bakery_cod_turnins_with_recorder_for_date($db, $date);
assert_eq('manager', (string)$forDate[$southId]['recorded_by_role'], 'date helper returns the manager role');

$_GET['cod_date'] = $date;
ob_start();
require $root . '/includes/billing_panel_cod_day.php';
$html = (string)ob_get_clean();
assert_true(strpos($html, 'Oak Cash Stop ' . $suffix) !== false, 'panel lists the cash store under the driver');
assert_true(strpos($html, 'Pine Open Cash ' . $suffix) !== false, 'panel lists the COD store with no cash recorded');
assert_true(strpos($html, bakery_t('billing.money_not_recorded')) !== false, 'panel says not recorded instead of $0');
assert_true(strpos($html, 'bc-variance-alert') !== false, 'panel paints the real variance');
assert_true(strpos($html, 'North Driver User') !== false, 'panel shows who recorded the driver turn-in');
assert_true(strpos($html, 'South Manager User') !== false, 'panel shows who recorded the manager turn-in');
assert_true(strpos($html, bakery_t('billing.money_expected')) !== false, 'panel shows expected cash');
$unrecordedDrivers = 0;
$unrecordedShown = true;
foreach ($extra['drivers'] as $unrecordedRow) {
    $unrecordedN = (int)($unrecordedRow['cash_unrecorded'] ?? 0);
    if ($unrecordedN > 0) {
        $unrecordedDrivers++;
        if (strpos($html, bakery_t('ux.manager.cash_unrecorded_stops', ['n' => (string)$unrecordedN])) === false) {
            $unrecordedShown = false;
        }
    }
}
assert_true($unrecordedDrivers > 0 && $unrecordedShown, 'panel names how many stops per driver have no cash recorded');
assert_true(strpos($html, bakery_t('billing.money_collected') . ': ' . bakery_t('billing.money_not_recorded')) === false, 'panel does not say collected and not recorded together');
assert_true(strpos($html, 'name="cod_date"') !== false, 'panel keeps the date picker');
assert_true(preg_match('/Pine Open Cash ' . preg_quote($suffix, '/') . '[\\s\\S]{0,900}' . preg_quote(bakery_t('billing.money_not_recorded'), '/') . '/', $html) === 1, 'the COD store with no cash shows not recorded');
assert_true(strpos($html, (string)$extraNorth['turnin']['recorded_at']) === false, 'panel shows the turn-in as a clock time');

$panelSrc = (string)file_get_contents($root . '/includes/billing_panel_cod_day.php');
assert_true(strpos($panelSrc, 'bakery_money_day') !== false, 'COD panel reads the money day helper');
assert_true(strpos($panelSrc, 'UPDATE ') === false, 'COD panel does not write');

} finally {
    $orderIds = array_values(array_filter(array_map('intval', $createdOrders)));
    if ($orderIds !== []) {
        $in = implode(',', $orderIds);
        $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_orders WHERE id IN ({$in})");
    }
    $db->prepare('DELETE FROM cod_turnins WHERE turnin_date = ? AND driver_id IN (?, ?)')->execute([$date, $northId, $southId]);
    foreach ($createdCustomers as $customerId) {
        $db->prepare('DELETE FROM customers WHERE id = ?')->execute([(int)$customerId]);
    }
    foreach ($createdUsers as $userId) {
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([(int)$userId]);
    }
    foreach ($createdDrivers as $driverId) {
        $db->prepare('DELETE FROM drivers WHERE id = ?')->execute([(int)$driverId]);
    }
}

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
