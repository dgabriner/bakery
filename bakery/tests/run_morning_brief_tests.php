<?php
/**
 * Morning brief: yesterday by driver, recorded cash, clock, lapsed stores, bake.
 * Usage: php tests/run_morning_brief_tests.php
 * Database: bakerysf_test only.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
$db = require $root . '/tests/harness.php';
require_once $root . '/includes/morning_brief.php';
require_once $root . '/includes/i18n.php';

$passed = 0;
$failed = 0;

function morning_brief_assert(bool $ok, string $message): void
{
    global $passed, $failed;
    if ($ok) {
        echo "PASS  {$message}\n";
        $passed++;
        return;
    }
    fwrite(STDERR, "FAIL  {$message}\n");
    $failed++;
}

$date = '2099-07-16';
$yesterday = '2099-07-15';
$prefix = 'Brief ' . bin2hex(random_bytes(3));

$product = $db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
morning_brief_assert(is_array($product) && (int)$product['id'] > 0, 'fixture catalog has a product');
$productId = (int)$product['id'];

$roleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'cashier' LIMIT 1")->fetchColumn();
if ($roleId <= 0) {
    $roleId = (int)$db->query('SELECT id FROM roles ORDER BY id LIMIT 1')->fetchColumn();
}
morning_brief_assert($roleId > 0, 'a role exists for punch users');

$insertCustomer = $db->prepare(
    "INSERT INTO customers (name, address, is_active, sfb_origin) VALUES (?, '1 Test St', 1, 'human')"
);
$insertDriver = $db->prepare('INSERT INTO drivers (name) VALUES (?)');
$insertOrder = $db->prepare(
    "INSERT INTO daily_orders (customer_id, order_date, status, total_amount, delivery_confirmed_at, amount_collected)
     VALUES (?, ?, ?, 0, ?, ?)"
);
$insertLine = $db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 2, ?)'
);
$insertStop = $db->prepare(
    "INSERT INTO daily_order_assignments
        (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
     VALUES (?, ?, ?, ?, ?)"
);
$insertStanding = $db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, 1, 4)'
);
$insertUser = $db->prepare(
    'INSERT INTO users (email, password_hash, display_name, role_id, is_active) VALUES (?, ?, ?, ?, 1)'
);
$insertPunch = $db->prepare(
    'INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)'
);

$customerIds = [];
for ($i = 1; $i <= 10; $i++) {
    $insertCustomer->execute([$prefix . ' Store ' . $i]);
    $customerIds[] = (int)$db->lastInsertId();
}
$insertCustomer->execute([$prefix . ' Lapsed']);
$lapsedId = (int)$db->lastInsertId();
$insertStanding->execute([$lapsedId, $productId]);
$insertOrder->execute([$lapsedId, '2099-06-20', 'delivered', '2099-06-20 10:00:00', null]);

$insertDriver->execute([$prefix . ' Ada']);
$adaId = (int)$db->lastInsertId();
$insertDriver->execute([$prefix . ' Beto']);
$betoId = (int)$db->lastInsertId();

for ($i = 0; $i < 5; $i++) {
    $status = $i < 3 ? 'delivered' : 'pending';
    $confirmed = $i < 3 ? $yesterday . ' 11:0' . $i . ':00' : null;
    $cash = $i === 0 ? 42.50 : null;
    $insertOrder->execute([$customerIds[$i], $yesterday, $i < 3 ? 'delivered' : 'pending', $confirmed, $cash]);
    $orderId = (int)$db->lastInsertId();
    $insertLine->execute([$orderId, $productId, 3, 6]);
    $insertStop->execute([$orderId, $adaId, $yesterday, $i + 1, $status]);
}
for ($i = 0; $i < 4; $i++) {
    $insertOrder->execute([$customerIds[5 + $i], $yesterday, 'pending', null, null]);
    $orderId = (int)$db->lastInsertId();
    $insertLine->execute([$orderId, $productId, 2, 4]);
    $insertStop->execute([$orderId, $betoId, $yesterday, $i + 1, 'pending']);
}

$insertUser->execute([$prefix . '.open@example.test', 'x', $prefix . ' Carla', $roleId]);
$carlaId = (int)$db->lastInsertId();
$insertUser->execute([$prefix . '.long@example.test', 'x', $prefix . ' Diego', $roleId]);
$diegoId = (int)$db->lastInsertId();
$insertPunch->execute([$carlaId, $yesterday . ' 08:00:00', null]);
$insertPunch->execute([$diegoId, $yesterday . ' 04:00:00', $yesterday . ' 19:00:00']);

$brief = bakery_morning_brief($db, $date);
morning_brief_assert(!empty($brief['available']), 'the brief loads for the fixture day');
morning_brief_assert(($brief['yesterday'] ?? '') === $yesterday, 'yesterday is the day before the operating date');

$ada = null;
$beto = null;
foreach (($brief['stops']['drivers'] ?? []) as $driver) {
    if ((int)($driver['driver_id'] ?? 0) === $adaId) {
        $ada = $driver;
    }
    if ((int)($driver['driver_id'] ?? 0) === $betoId) {
        $beto = $driver;
    }
}
morning_brief_assert(is_array($ada) && (int)$ada['closed'] === 3 && (int)$ada['stops'] === 5, 'Ada closed 3 of 5');
morning_brief_assert(is_array($beto) && (int)$beto['closed'] === 0 && (int)$beto['stops'] === 4, 'Beto recorded nothing of 4');
morning_brief_assert(is_array($beto) && ($beto['state'] ?? '') === 'nothing_recorded', 'a driver with no outcome is nothing recorded');

morning_brief_assert(($brief['cash']['label'] ?? '') === 'recorded', 'cash is labelled recorded');
morning_brief_assert(!empty($brief['cash']['recorded']) && abs((float)$brief['cash']['amount'] - 42.50) < 0.001, 'recorded COD cash is 42.50');

$openNames = array_column($brief['clock']['open_earlier'] ?? [], 'name');
$longNames = array_column($brief['clock']['long_shifts'] ?? [], 'name');
morning_brief_assert(in_array($prefix . ' Carla', $openNames, true), 'Carla still has an open punch from yesterday');
morning_brief_assert(in_array($prefix . ' Diego', $longNames, true), 'Diego has a 15 h shift');
$diegoHours = 0.0;
foreach (($brief['clock']['long_shifts'] ?? []) as $shift) {
    if (($shift['name'] ?? '') === $prefix . ' Diego') {
        $diegoHours = (float)($shift['hours'] ?? 0);
    }
}
morning_brief_assert($diegoHours >= 14.0, 'Diego hours are 14 or more');

$lapsedNames = array_column($brief['lapsed']['stores'] ?? [], 'name');
morning_brief_assert(in_array($prefix . ' Lapsed', $lapsedNames, true), 'the lapsed standing store is listed');
morning_brief_assert((int)($brief['lapsed']['days'] ?? 0) === BAKERY_MORNING_BRIEF_LAPSE_DAYS, 'lapse days come from the one constant');

morning_brief_assert(($brief['bake']['state'] ?? '') === 'not_recorded', 'today bake is not recorded when no production movement exists');

$_SESSION['locale'] = 'en';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}
$html = bakery_morning_brief_html($brief, false);
morning_brief_assert(strpos($html, 'data-cash-label="recorded"') !== false, 'the card labels cash as recorded');
morning_brief_assert(strpos($html, 'data-closed="3"') !== false && strpos($html, 'data-stops="5"') !== false, 'the card prints Ada 3 of 5');
morning_brief_assert(strpos($html, 'data-state="nothing_recorded"') !== false, 'the card prints nothing recorded for Beto');
morning_brief_assert(strpos($html, '0 of 0') === false, 'the card never prints 0 of 0');
morning_brief_assert(strpos($html, $prefix . ' Carla') !== false && strpos($html, $prefix . ' Diego') !== false, 'the card names the open punch and the long shift');
morning_brief_assert(strpos($html, $prefix . ' Lapsed') !== false, 'the card names the lapsed store');
morning_brief_assert(strpos($html, 'route_manager.php') !== false && strpos($html, 'time_clock.php') !== false, 'cash and clock link to the screens that fix them');

$index = (string)file_get_contents($root . '/index.php');
morning_brief_assert(substr_count($index, 'bakery_morning_brief_print(') === 1, 'index.php has one morning brief call');
$source = (string)file_get_contents($root . '/includes/morning_brief.php');
morning_brief_assert(strpos($source, 'bakery_daily_run_build') === false, 'the brief does not build Daily Run');
morning_brief_assert(strpos($source, 'bakery_operating_demand') === false, 'the brief does not build the demand review');
morning_brief_assert(strpos($source, 'INSERT ') === false && strpos($source, 'UPDATE ') === false, 'the brief writes nothing');

$cleanupUsers = [$carlaId, $diegoId];
$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (' . implode(',', $cleanupUsers) . ')')->execute();
$db->prepare('DELETE FROM users WHERE id IN (' . implode(',', $cleanupUsers) . ')')->execute();
$allCustomers = array_merge($customerIds, [$lapsedId]);
$inCustomers = implode(',', array_map('intval', $allCustomers));
$db->exec('DELETE FROM daily_order_assignments WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE customer_id IN (' . $inCustomers . '))');
$db->exec('DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE customer_id IN (' . $inCustomers . '))');
$db->exec('DELETE FROM daily_orders WHERE customer_id IN (' . $inCustomers . ')');
$db->exec('DELETE FROM standing_orders WHERE customer_id IN (' . $inCustomers . ')');
$db->exec('DELETE FROM customers WHERE id IN (' . $inCustomers . ')');
$db->prepare('DELETE FROM drivers WHERE id IN (?, ?)')->execute([$adaId, $betoId]);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
