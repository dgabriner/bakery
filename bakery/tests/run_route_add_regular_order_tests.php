<?php
/**
 * A store put on a route day with no standing order starts from its regular
 * order (other days), else the Pan Dulce standard for a Pan Dulce store,
 * else nothing.
 * Usage: php tests/run_route_add_regular_order_tests.php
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
bakery_reset_isolated_test_db($root);

/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
require_once $root . '/includes/standing_route_analysis.php';
require_once $root . '/includes/customer_order_mutations.php';
require_once $root . '/includes/pan_dulce_standards.php';
require_once $root . '/includes/driver_assignments.php';

$_SESSION['user_id'] = 1;
$_SESSION['user_email'] = 'route-add-regular@example.test';
$_SESSION['user_display_name'] = 'Route Add Regular';
$_SESSION['user_role_slug'] = 'administrator';

$driverId = (int)$db->query('SELECT id FROM drivers WHERE COALESCE(archived, 0) = 0 ORDER BY id LIMIT 1')->fetchColumn();
assert_true($driverId > 0, 'fixture has an active driver');

$panProducts = bakery_pan_dulce_standard_products($db);
assert_true($panProducts !== [], 'fixture has Pan Dulce products');
$bread = $db->query(
    "SELECT p.id FROM products p
     JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id
     WHERE pl.name <> 'Pan Dulce'
     ORDER BY p.id LIMIT 2"
)->fetchAll(PDO::FETCH_COLUMN);
assert_true(count($bread) === 2, 'fixture has two non-Pan Dulce products');
[$breadA, $breadB] = array_map('intval', $bread);

function route_add_test_customer(PDO $db, string $name, ?float $panPrice = null): int
{
    $db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute([$name]);
    $id = (int)$db->lastInsertId();
    if ($panPrice !== null) {
        $db->prepare('UPDATE customers SET default_pan_dulce_price = ? WHERE id = ?')->execute([$panPrice, $id]);
    }
    return $id;
}

function route_add_test_standing(PDO $db, int $customerId, int $day): array
{
    $out = [];
    foreach (bakery_customer_standing_lines($db, $customerId, $day) as $line) {
        if ((int)$line['quantity'] > 0) {
            $out[(int)$line['product_id']] = (int)$line['quantity'];
        }
    }
    ksort($out);
    return $out;
}

function route_add_test_dated(PDO $db, int $orderId): array
{
    $stmt = $db->prepare('SELECT product_id, quantity FROM daily_order_items WHERE daily_order_id = ? AND quantity > 0');
    $stmt->execute([$orderId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['product_id']] = (int)$row['quantity'];
    }
    ksort($out);
    return $out;
}

$regular = route_add_test_customer($db, 'Route Add Regular Store');
bakery_standing_order_upsert($db, $regular, $breadA, 1, 10);
bakery_standing_order_upsert($db, $regular, $breadB, 1, 5);
bakery_standing_order_upsert($db, $regular, $breadA, 3, 10);
bakery_standing_order_upsert($db, $regular, $breadB, 3, 5);
bakery_standing_order_upsert($db, $regular, $breadA, 5, 20);
$regularOrder = [$breadA => 10, $breadB => 5];
ksort($regularOrder);

echo "\n=== Regular order picks the order most days share ===\n";
$pick = bakery_customer_regular_standing_day($db, $regular, 2);
assert_eq(1, $pick['day'], 'Mon/Wed share an order; Monday is the regular day');
$regularPanOnly = route_add_test_customer($db, 'Route Add Bigger Day');
bakery_standing_order_upsert($db, $regularPanOnly, $breadA, 2, 30);
bakery_standing_order_upsert($db, $regularPanOnly, $breadA, 4, 8);
$tie = bakery_customer_regular_standing_day($db, $regularPanOnly, 6);
assert_eq(4, $tie['day'], 'a tie goes to the smaller order');

echo "\n=== Standing route save seeds a new weekday ===\n";
bakery_standing_route_save($db, $regular, $driverId, 2);
assert_eq($regularOrder, route_add_test_standing($db, $regular, 2), 'Tuesday copies the regular order');
bakery_standing_route_save($db, $regular, $driverId, 5);
assert_eq([$breadA => 20], route_add_test_standing($db, $regular, 5), 'Friday keeps its own standing order');

$pan = route_add_test_customer($db, 'Route Add Pan Dulce Store', 3.25);
bakery_standing_route_save($db, $pan, $driverId, 2);
$expectedPan = [];
foreach (bakery_pan_dulce_standard_demand_lines($db) as $line) {
    $expectedPan[(int)$line['product_id']] = (int)$line['quantity'];
}
ksort($expectedPan);
assert_eq($expectedPan, route_add_test_standing($db, $pan, 2), 'Pan Dulce store starts from the 1x standard');

$plain = route_add_test_customer($db, 'Route Add New Bread Store');
bakery_standing_route_save($db, $plain, $driverId, 2);
assert_eq([], route_add_test_standing($db, $plain, 2), 'a store with no orders and no Pan Dulce stays empty');

$removed = route_add_test_customer($db, 'Route Add Removed Day', 3.25);
bakery_standing_route_save($db, $removed, 0, 2);
assert_eq([], route_add_test_standing($db, $removed, 2), 'taking a store off a day writes nothing');

echo "\n=== Add customer to route (dated) ===\n";
$thursday = date('Y-m-d', strtotime('next thursday'));
$datedOnly = bakery_driver_add_customer_to_route($db, $regular, $driverId, $thursday, false, [], false, []);
assert_eq('regular_day', $datedOnly['starting_order'], 'this-day add starts from the regular order');
assert_eq($regularOrder, route_add_test_dated($db, (int)$datedOnly['daily_order_id']), 'dated order has the regular order');
assert_eq([], route_add_test_standing($db, $regular, 4), 'this-day add does not write Thursday standing');

$plainDated = bakery_driver_add_customer_to_route($db, $plain, $driverId, $thursday, false, [], false, []);
assert_eq('none', $plainDated['starting_order'], 'new bread store has no starting order');
assert_eq([], route_add_test_dated($db, (int)$plainDated['daily_order_id']), 'new bread store dated order stays empty');

$saturday = date('Y-m-d', strtotime('next saturday'));
$saved = bakery_driver_add_customer_to_route($db, $regular, $driverId, $saturday, true, [], false, []);
assert_eq('regular_day', $saved['starting_order'], 'saved route day starts from the regular order');
assert_eq($regularOrder, route_add_test_standing($db, $regular, 6), 'Saturday standing copies the regular order');
assert_eq($regularOrder, route_add_test_dated($db, (int)$saved['daily_order_id']), 'Saturday dated order is filled');

$panDay = route_add_test_customer($db, 'Route Add Pan Dulce Day Only', 2.75);
$panDated = bakery_driver_add_customer_to_route($db, $panDay, $driverId, $saturday, false, [], false, []);
assert_eq('pan_dulce_1x', $panDated['starting_order'], 'Pan Dulce store this-day add uses the standard');
assert_eq($expectedPan, route_add_test_dated($db, (int)$panDated['daily_order_id']), 'Pan Dulce dated order has the standard');

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
