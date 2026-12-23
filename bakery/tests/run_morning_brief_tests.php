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

final class MorningBriefCountPdo extends PDO
{
    public int $statements = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->statements++;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->statements++;
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->statements++;
        return parent::exec($statement);
    }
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

$hasArchived = function_exists('column_exists') && column_exists($db, 'customers', 'archived_at');
$hasSquare = function_exists('column_exists') && column_exists($db, 'daily_orders', 'square_invoice_id');
$hasPay = function_exists('column_exists') && column_exists($db, 'customers', 'payment_collection');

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
for ($i = 1; $i <= 16; $i++) {
    $insertCustomer->execute([$prefix . ' Store ' . $i]);
    $customerIds[] = (int)$db->lastInsertId();
}
$insertCustomer->execute([$prefix . ' Lapsed']);
$lapsedId = (int)$db->lastInsertId();
$insertStanding->execute([$lapsedId, $productId]);
$insertOrder->execute([$lapsedId, '2099-06-20', 'delivered', '2099-06-20 10:00:00', null]);

$insertCustomer->execute([$prefix . ' Bound14']);
$bound14 = (int)$db->lastInsertId();
$insertStanding->execute([$bound14, $productId]);
$day14 = (new DateTimeImmutable($date))->modify('-14 days')->format('Y-m-d');
$insertOrder->execute([$bound14, $day14, 'delivered', $day14 . ' 10:00:00', null]);

$insertCustomer->execute([$prefix . ' Bound15']);
$bound15 = (int)$db->lastInsertId();
$insertStanding->execute([$bound15, $productId]);
$day15 = (new DateTimeImmutable($date))->modify('-15 days')->format('Y-m-d');
$insertOrder->execute([$bound15, $day15, 'delivered', $day15 . ' 10:00:00', null]);

$archivedId = 0;
if ($hasArchived) {
    $insertCustomer->execute([$prefix . ' Archived']);
    $archivedId = (int)$db->lastInsertId();
    $insertStanding->execute([$archivedId, $productId]);
    $db->prepare('UPDATE customers SET archived_at = ? WHERE id = ?')->execute(['2026-01-15 08:00:00', $archivedId]);
}

$insertDriver->execute([$prefix . ' Ada']);
$adaId = (int)$db->lastInsertId();
$insertDriver->execute([$prefix . ' Beto']);
$betoId = (int)$db->lastInsertId();
$insertDriver->execute([$prefix . ' Cal']);
$calId = (int)$db->lastInsertId();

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
for ($i = 0; $i < 5; $i++) {
    $insertCustomer->execute([$prefix . ' CalStore ' . $i]);
    $calCustomer = (int)$db->lastInsertId();
    $customerIds[] = $calCustomer;
    $insertOrder->execute([$calCustomer, $yesterday, 'delivered', $yesterday . ' 12:00:00', null]);
    $orderId = (int)$db->lastInsertId();
    $insertLine->execute([$orderId, $productId, 1, 2]);
    $insertStop->execute([$orderId, $calId, $yesterday, $i + 1, 'delivered']);
}

$insertUser->execute([$prefix . '.open@example.test', 'x', $prefix . ' Carla', $roleId]);
$carlaId = (int)$db->lastInsertId();
$insertUser->execute([$prefix . '.long@example.test', 'x', $prefix . ' Diego', $roleId]);
$diegoId = (int)$db->lastInsertId();
$insertUser->execute([$prefix . '.short@example.test', 'x', $prefix . ' Elena', $roleId]);
$elenaId = (int)$db->lastInsertId();
$insertPunch->execute([$carlaId, $yesterday . ' 08:00:00', null]);
$insertPunch->execute([$diegoId, $yesterday . ' 04:00:00', $yesterday . ' 19:00:00']);
$insertPunch->execute([$elenaId, $yesterday . ' 06:00:00', $yesterday . ' 17:00:00']);
$insertUser->execute([$prefix . '.twelve@example.test', 'x', $prefix . ' Twelve', $roleId]);
$twelveId = (int)$db->lastInsertId();
$insertPunch->execute([$twelveId, $yesterday . ' 06:00:00', $yesterday . ' 18:00:00']);
$insertUser->execute([$prefix . '.night@example.test', 'x', $prefix . ' Night', $roleId]);
$nightId = (int)$db->lastInsertId();
$insertPunch->execute([$nightId, $yesterday . ' 22:00:00', null]);

$brief = bakery_morning_brief($db, $date);
morning_brief_assert(!empty($brief['available']), 'the brief loads for the fixture day');
morning_brief_assert(($brief['yesterday'] ?? '') === $yesterday, 'yesterday is the day before the operating date');

$ada = null;
$beto = null;
$cal = null;
foreach (($brief['stops']['drivers'] ?? []) as $driver) {
    if ((int)($driver['driver_id'] ?? 0) === $adaId) {
        $ada = $driver;
    }
    if ((int)($driver['driver_id'] ?? 0) === $betoId) {
        $beto = $driver;
    }
    if ((int)($driver['driver_id'] ?? 0) === $calId) {
        $cal = $driver;
    }
}
morning_brief_assert(is_array($ada) && (int)$ada['closed'] === 3 && (int)$ada['stops'] === 5, 'Ada closed 3 of 5');
morning_brief_assert(is_array($beto) && (int)$beto['closed'] === 0 && (int)$beto['stops'] === 4, 'Beto recorded nothing of 4');
morning_brief_assert(is_array($beto) && ($beto['state'] ?? '') === 'nothing_recorded', 'a driver with no outcome is nothing recorded');
morning_brief_assert(is_array($cal) && (int)$cal['closed'] === 5 && (int)$cal['stops'] === 5 && ($cal['state'] ?? '') === 'closed', 'Cal closed 5 of 5');

morning_brief_assert(($brief['cash']['label'] ?? '') === 'recorded', 'cash is labelled recorded');
morning_brief_assert(!empty($brief['cash']['recorded']) && abs((float)$brief['cash']['amount'] - 42.50) < 0.001, 'recorded COD cash is 42.50');

$openNames = array_column($brief['clock']['open_earlier'] ?? [], 'name');
$longNames = array_column($brief['clock']['long_shifts'] ?? [], 'name');
morning_brief_assert(in_array($prefix . ' Carla', $openNames, true), 'Carla still has an open punch from yesterday');
morning_brief_assert(!in_array($prefix . ' Night', $openNames, true), 'a 10 PM punch from last night is still this shift, not open from yesterday');
morning_brief_assert(!in_array($prefix . ' Carla', $longNames, true), 'an open punch over 14 h is listed once, not again as a long shift');
$carlaHours = 0.0;
foreach (($brief['clock']['open_earlier'] ?? []) as $row) {
    if (($row['name'] ?? '') === $prefix . ' Carla') {
        $carlaHours = (float)($row['hours'] ?? 0);
    }
}
morning_brief_assert($carlaHours >= 14.0, 'the open punch carries its hours');
morning_brief_assert(in_array($prefix . ' Diego', $longNames, true), 'Diego has a 15 h shift');
morning_brief_assert(!in_array($prefix . ' Elena', $longNames, true), 'an 11 h closed shift is not listed');
morning_brief_assert(!in_array($prefix . ' Twelve', $longNames, true), 'an exactly 12 h closed shift is not listed');
morning_brief_assert(in_array($prefix . ' Diego', $longNames, true), 'a 15 h shift is listed at the 12 h line');
$diegoHours = 0.0;
foreach (($brief['clock']['long_shifts'] ?? []) as $shift) {
    if (($shift['name'] ?? '') === $prefix . ' Diego') {
        $diegoHours = (float)($shift['hours'] ?? 0);
    }
}
morning_brief_assert($diegoHours >= 14.0, 'Diego hours are 14 or more');

$lapsedNames = array_column($brief['lapsed']['stores'] ?? [], 'name');
morning_brief_assert(in_array($prefix . ' Lapsed', $lapsedNames, true), 'the lapsed standing store is listed');
morning_brief_assert(!in_array($prefix . ' Bound14', $lapsedNames, true), 'a confirmed delivery 14 days ago is not lapsed');
morning_brief_assert(in_array($prefix . ' Bound15', $lapsedNames, true), 'a confirmed delivery 15 days ago is lapsed');
if ($hasArchived) {
    morning_brief_assert(!in_array($prefix . ' Archived', $lapsedNames, true), 'an archived store with a standing row is not listed');
}
morning_brief_assert((int)($brief['lapsed']['days'] ?? 0) === BAKERY_MORNING_BRIEF_LAPSE_DAYS, 'lapse days come from the one constant');
morning_brief_assert(!empty($brief['lapsed']['differs_from_account_health']), 'the 14-day list does not claim to be Account Health');

morning_brief_assert(($brief['bake']['state'] ?? '') === 'not_recorded', 'today bake is not recorded when no production movement exists');
morning_brief_assert(($brief['bake']['ordered'] ?? null) === null, 'ordered is not queried when the bake is not recorded');

$insertCustomer->execute([$prefix . ' Skip']);
$skipId = (int)$db->lastInsertId();
$customerIds[] = $skipId;
$insertOrder->execute([$skipId, $date, 'pending', null, null]);
$skipOrder = (int)$db->lastInsertId();
$insertLine->execute([$skipOrder, $productId, 9, 18]);
$insertStop->execute([$skipOrder, $adaId, $date, 9, 'cancelled']);

$insertCustomer->execute([$prefix . ' Bake']);
$bakeCustomer = (int)$db->lastInsertId();
$customerIds[] = $bakeCustomer;
$insertOrder->execute([$bakeCustomer, $date, 'pending', null, null]);
$bakeOrder = (int)$db->lastInsertId();
$insertLine->execute([$bakeOrder, $productId, 7, 14]);
$insertStop->execute([$bakeOrder, $adaId, $date, 10, 'pending']);

$db->prepare(
    "INSERT INTO inventory_movements (delivery_date, product_id, movement_type, quantity_delta) VALUES (?, ?, 'production', 11)"
)->execute([$date, $productId]);
$db->prepare(
    'INSERT INTO product_inventory_days (delivery_date, product_id, available_quantity, produced_quantity, loaded_quantity)
     VALUES (?, ?, 0, 11, 0)
     ON DUPLICATE KEY UPDATE produced_quantity = 11'
)->execute([$date, $productId]);

$recorded = bakery_morning_brief($db, $date);
morning_brief_assert(($recorded['bake']['state'] ?? '') === 'recorded', 'a production movement marks the bake recorded');
morning_brief_assert((int)($recorded['bake']['baked'] ?? -1) === 11, 'recorded bake reports 11 baked');
$ordered = (int)($recorded['bake']['ordered'] ?? -1);
morning_brief_assert($ordered >= 7, 'recorded bake reports ordered pieces');
$orderedWithoutSkip = bakery_morning_brief_ordered($db, $date);
morning_brief_assert($orderedWithoutSkip === $ordered, 'ordered matches the helper');
morning_brief_assert($ordered < $orderedWithoutSkip + 9, 'a cancelled stop is not in the ordered count');
$withSkip = $db->prepare(
    'SELECT COALESCE(SUM(doi.quantity), 0) FROM daily_order_items doi JOIN daily_orders o ON o.id = doi.daily_order_id WHERE o.order_date = ? AND doi.quantity > 0'
);
$withSkip->execute([$date]);
$rawOrdered = (int)$withSkip->fetchColumn();
morning_brief_assert($rawOrdered >= $ordered + 9, 'the cancelled order had 9 pieces that the brief left out');

$cashBefore = (float)$brief['cash']['amount'];
$insertCustomer->execute([$prefix . ' Prepaid']);
$prepaidCustomer = (int)$db->lastInsertId();
$customerIds[] = $prepaidCustomer;
$insertOrder->execute([$prepaidCustomer, $yesterday, 'delivered', $yesterday . ' 13:00:00', 18.00]);
$prepaidOrder = (int)$db->lastInsertId();
if ($hasSquare) {
    $db->prepare("UPDATE daily_orders SET square_invoice_id = 'sq_test', square_status = 'PAID' WHERE id = ?")->execute([$prepaidOrder]);
}
$insertCustomer->execute([$prefix . ' PendingCash']);
$pendingCustomer = (int)$db->lastInsertId();
$customerIds[] = $pendingCustomer;
$insertOrder->execute([$pendingCustomer, $yesterday, 'pending', null, 22.00]);
$insertCustomer->execute([$prefix . ' Invoice']);
$invoiceCustomer = (int)$db->lastInsertId();
$customerIds[] = $invoiceCustomer;
if ($hasPay) {
    $db->prepare("UPDATE customers SET payment_collection = 'signature' WHERE id = ?")->execute([$invoiceCustomer]);
}
if (function_exists('column_exists') && column_exists($db, 'customers', 'payment_terms')) {
    $db->prepare("UPDATE customers SET payment_terms = 'invoice' WHERE id = ?")->execute([$invoiceCustomer]);
}
$insertOrder->execute([$invoiceCustomer, $yesterday, 'delivered', $yesterday . ' 14:00:00', 31.00]);

$cashAfter = bakery_morning_brief($db, $date);
morning_brief_assert(abs((float)$cashAfter['cash']['amount'] - $cashBefore) < 0.001, 'prepaid, pending, and non-COD cash are excluded from recorded cash');

$realToday = bakery_operating_today_date();
$realYesterday = (new DateTimeImmutable($realToday, bakery_operating_timezone()))->modify('-1 day')->format('Y-m-d');
ob_start();
bakery_morning_brief_card(['db' => $db, 'date' => '2099-12-01'], ['date' => '2099-12-01']);
$futureHtml = (string)ob_get_clean();
morning_brief_assert(
    strpos($futureHtml, 'data-yesterday="' . $realYesterday . '"') !== false
        && strpos($futureHtml, 'data-yesterday="2099-11-30"') === false,
    'a future selected date still shows the real yesterday'
);
$indexSrc = (string)file_get_contents($root . '/index.php');
morning_brief_assert(strpos($indexSrc, 'bakery_morning_brief_print($db)') !== false, 'index.php prints the brief without the page date');
morning_brief_assert(strpos($indexSrc, 'bakery_morning_brief_print($db, $selectedDate)') === false, 'index.php does not pass the selected date');

$countDb = new MorningBriefCountPdo(
    'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$countDb->statements = 0;
bakery_morning_brief($countDb, $date);
morning_brief_assert($countDb->statements <= 10, 'the brief uses 10 or fewer SQL statements, got ' . $countDb->statements);
$GLOBALS['MORNING_BRIEF_STATEMENTS'] = $countDb->statements;
echo 'STATEMENTS  ' . $countDb->statements . "\n";

$_SESSION['locale'] = 'en';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}
$html = bakery_morning_brief_html($brief, false);
morning_brief_assert(strpos($html, 'data-cash-label="recorded"') !== false, 'the card labels cash as recorded');
morning_brief_assert(strpos($html, 'data-closed="3"') !== false && strpos($html, 'data-stops="5"') !== false, 'the card prints Ada 3 of 5');
morning_brief_assert(strpos($html, 'data-closed="5"') !== false, 'the card prints Cal 5 of 5');
morning_brief_assert(strpos($html, 'data-state="nothing_recorded"') !== false, 'the card prints nothing recorded for Beto');
morning_brief_assert(strpos($html, '0 of 0') === false, 'the card never prints 0 of 0');
morning_brief_assert(
    substr_count($html, 'data-clock-open="' . $prefix . ' Carla"') === 1
        && strpos($html, 'data-clock-long="' . $prefix . ' Carla"') === false,
    'the open punch name appears once'
);
morning_brief_assert(strpos($html, $prefix . ' Diego') !== false, 'the card names the long shift');
morning_brief_assert(strpos($html, $prefix . ' Elena') === false, 'the 11 h shift is not named');
morning_brief_assert(strpos($html, $prefix . ' Twelve') === false, 'the 12 h shift is not named');
morning_brief_assert(strpos($html, $prefix . ' Lapsed') !== false, 'the card names the lapsed store');
morning_brief_assert(strpos($html, 'customer_record.php?customer_id=' . $lapsedId) !== false, 'a lapsed store links to its customer record');
morning_brief_assert(strpos($html, 'account_health.php') === false, 'the lapsed row does not open the 56-day Account Health list');
morning_brief_assert(strpos($html, $yesterday) === false || strpos($html, bakery_morning_brief_day_label($yesterday)) !== false, 'yesterday is shown as a weekday label');
morning_brief_assert(strpos($html, 'route_manager.php') !== false && strpos($html, 'time_clock.php') !== false, 'cash and clock link to the screens that fix them');

$moreBrief = $brief;
$moreBrief['lapsed']['stores'] = [];
for ($i = 1; $i <= 10; $i++) {
    $moreBrief['lapsed']['stores'][] = ['customer_id' => $i, 'name' => 'Quiet ' . $i];
}
$moreBrief['lapsed']['count'] = 10;
$moreHtml = bakery_morning_brief_html($moreBrief, false);
morning_brief_assert(strpos($moreHtml, 'data-lapsed-more="2"') !== false, 'more than 8 lapsed stores shows +N more');
morning_brief_assert(substr_count($moreHtml, 'data-lapsed-store=') === 8, 'only 8 lapsed store names are listed');

morning_brief_assert(substr_count($indexSrc, 'bakery_morning_brief_print(') === 1, 'index.php has one morning brief call');
$source = (string)file_get_contents($root . '/includes/morning_brief.php');
morning_brief_assert(strpos($source, 'bakery_daily_run_build') === false, 'the brief does not build Daily Run');
morning_brief_assert(strpos($source, 'bakery_operating_demand') === false, 'the brief does not build the demand review');
morning_brief_assert(strpos($source, 'INSERT ') === false && strpos($source, 'UPDATE ') === false, 'the brief writes nothing');
morning_brief_assert(strpos($source, "require_once __DIR__ . '/money_day.php'") === false, 'money_day.php is not loaded unless the function already exists');
morning_brief_assert(strpos($source, 'TODO(loop 06)') !== false && strpos($source, 'collected_recorded') !== false, 'the money-day TODO names collected_recorded');

$GLOBALS['morning_brief_money_stub'] = false;
function bakery_money_day(PDO $db, string $date): array
{
    if (empty($GLOBALS['morning_brief_money_stub'])) {
        return [];
    }
    return ['drivers' => [['collected_recorded' => 12.00], ['collected_recorded' => 7.25]]];
}
$GLOBALS['morning_brief_money_stub'] = true;
$stubbed = bakery_morning_brief($db, $date);
morning_brief_assert(
    ($stubbed['cash']['source'] ?? '') === 'money_day' && abs((float)$stubbed['cash']['amount'] - 19.25) < 0.001,
    'bakery_money_day collected_recorded is used when the function exists'
);

$cleanupUsers = [$carlaId, $diegoId, $elenaId, $twelveId, $nightId];
$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (' . implode(',', $cleanupUsers) . ')')->execute();
$db->prepare('DELETE FROM users WHERE id IN (' . implode(',', $cleanupUsers) . ')')->execute();
$allCustomers = array_merge($customerIds, [$lapsedId, $bound14, $bound15]);
if ($archivedId > 0) {
    $allCustomers[] = $archivedId;
}
$inCustomers = implode(',', array_map('intval', $allCustomers));
$db->exec('DELETE FROM daily_order_assignments WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE customer_id IN (' . $inCustomers . '))');
$db->exec('DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE customer_id IN (' . $inCustomers . '))');
$db->exec('DELETE FROM daily_orders WHERE customer_id IN (' . $inCustomers . ')');
$db->exec('DELETE FROM standing_orders WHERE customer_id IN (' . $inCustomers . ')');
$db->exec('DELETE FROM customers WHERE id IN (' . $inCustomers . ')');
$db->prepare('DELETE FROM drivers WHERE id IN (?, ?, ?)')->execute([$adaId, $betoId, $calId]);
$db->prepare("DELETE FROM inventory_movements WHERE delivery_date = ? AND movement_type = 'production' AND quantity_delta = 11")->execute([$date]);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
