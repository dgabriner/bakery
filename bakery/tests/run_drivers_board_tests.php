<?php
/**
 * Driver Management board (drivers.php, includes/drivers_board.php, includes/drivers.js).
 *
 * A. URL state: main driver, other lanes, day, focused customer, list filter.
 * B. Data on bakerysf_test: stops by driver and day, a customer's week across
 *    drivers, standing-order days, the customer list and the customer panel data.
 *    Uses its own tagged rows and removes them; it does not reset the database.
 * C. Page contract: one meaning for color, writes stay on the two existing
 *    handlers, every string in both languages.
 *
 * Usage: php tests/run_drivers_board_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

putenv('USE_PROD_DB=false');
$_ENV['USE_PROD_DB'] = 'false';
$_SERVER['USE_PROD_DB'] = 'false';

$root = dirname(__DIR__);
// Point at bakerysf_test. No reset: this suite adds its own tagged rows and removes them.
require_once $root . '/tests/isolate_test_db.php';
/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
require_once $root . '/includes/drivers_board.php';

echo "\n=== A. URL state ===\n";
$active = [
    11 => ['name' => 'Ana', 'color' => '#007bff', 'archived' => false],
    12 => ['name' => 'Beto', 'color' => '#28a745', 'archived' => false],
    13 => ['name' => 'Caro', 'color' => '#dc3545', 'archived' => false],
];
$archived = [
    21 => ['name' => 'Dora', 'color' => BAKERY_DRIVERS_BOARD_ARCHIVED_COLOR, 'archived' => true, 'archived_at' => null],
    22 => ['name' => 'Eli', 'color' => BAKERY_DRIVERS_BOARD_ARCHIVED_COLOR, 'archived' => true, 'archived_at' => null],
];
$stopsFixture = [21 => [3 => [['customer_id' => 1]]]];

$state = bakery_drivers_board_state([], $active, $archived, $stopsFixture);
assert_eq(11, $state['selected_driver_id'], 'no driver_id opens the first active driver');
assert_eq([11], $state['shown_driver_ids'], 'only the main driver is shown by default');
assert_eq([11, 12, 13, 21], $state['lane_driver_ids'], 'lanes: main, other active drivers, then archived drivers who still hold stops');
assert_eq(0, $state['view_day'], 'whole week by default');
assert_eq('off', $state['list_filter'], 'customer list starts on Not on these routes');
assert_eq(0, $state['focus_customer_id'], 'no customer in focus by default');

$state = bakery_drivers_board_state(['driver_id' => '12', 'with' => '13,11,13,12,99,21,abc', 'day' => '3', 'customer' => '55', 'list' => 'needs'], $active, $archived, $stopsFixture);
assert_eq(12, $state['selected_driver_id'], 'driver_id picks the main driver');
assert_eq([12, 13, 11], $state['shown_driver_ids'], 'with adds active drivers once, after the main one, and drops unknown or archived ids');
assert_eq([12, 11, 13, 21], $state['lane_driver_ids'], 'the main driver lane comes first');
assert_eq(3, $state['view_day'], 'day=3 opens Wednesday');
assert_eq(55, $state['focus_customer_id'], 'customer= keeps a customer in focus');
assert_eq('needs', $state['list_filter'], 'list=needs is kept');

$state = bakery_drivers_board_state(['driver_id' => '999', 'day' => '9', 'customer' => '-4', 'list' => 'everything'], $active, $archived, $stopsFixture);
assert_eq(11, $state['selected_driver_id'], 'an unknown driver falls back to the first active driver');
assert_eq(0, $state['view_day'], 'an out-of-range day falls back to the whole week');
assert_eq(0, $state['focus_customer_id'], 'a negative customer id is ignored');
assert_eq('off', $state['list_filter'], 'an unknown list filter falls back to the default');

$state = bakery_drivers_board_state(['driver_id' => '22', 'with' => '11,12'], $active, $archived, $stopsFixture);
assert_true($state['viewing_archived'], 'an archived driver opens read-only');
assert_eq([22], $state['shown_driver_ids'], 'an archived driver is shown alone');
assert_eq([22, 21], $state['lane_driver_ids'], 'no active lanes on an archived driver page');

$state = bakery_drivers_board_state(['driver_id' => '3'], [], [], []);
assert_eq(0, $state['selected_driver_id'], 'no drivers at all: no main driver');
assert_eq([], $state['lane_driver_ids'], 'no drivers at all: no lanes');

echo "\n=== B. Data on bakerysf_test ===\n";
$tag = 'Db' . substr(md5((string)microtime(true)), 0, 6);
$driverIds = [];
$customerIds = [];
$hasActive = column_exists($db, 'customers', 'is_active');
$hasArchivedAt = column_exists($db, 'customers', 'archived_at');
bakery_ensure_drivers_archived_column($db);
bakery_ensure_standing_routes_order_column($db);

try {
    $insertDriver = $db->prepare('INSERT INTO drivers (name, archived) VALUES (?, ?)');
    foreach ([['A Lane', 0], ['B Lane', 0], ['Z Gone', 1]] as [$suffix, $isArchived]) {
        $insertDriver->execute([$tag . ' ' . $suffix, $isArchived]);
        $driverIds[$suffix] = (int)$db->lastInsertId();
    }
    $insertCustomer = $db->prepare('INSERT INTO customers (name, zone, address) VALUES (?, ?, ?)');
    foreach ([['Split', 'Mission'], ['Quiet', ''], ['Closed', 'Centro'], ['Later', 'Mission'], ['First', 'Mission']] as [$suffix, $zone]) {
        $insertCustomer->execute([$tag . ' ' . $suffix, $zone, '1 Test St']);
        $customerIds[$suffix] = (int)$db->lastInsertId();
    }
    if ($hasActive) {
        $db->prepare('UPDATE customers SET is_active = 0 WHERE id = ?')->execute([$customerIds['Closed']]);
    }

    $a = $driverIds['A Lane'];
    $b = $driverIds['B Lane'];
    $gone = $driverIds['Z Gone'];
    $route = $db->prepare('INSERT INTO standing_routes (driver_id, customer_id, day_of_week, route_order) VALUES (?, ?, ?, ?)');
    // Split: Monday with A, Wednesday with B, legacy Sunday (0) with an archived driver.
    $route->execute([$a, $customerIds['Split'], 1, 2]);
    $route->execute([$b, $customerIds['Split'], 3, null]);
    $route->execute([$gone, $customerIds['Split'], 0, 1]);
    // Monday on A: First (order 1), Split (order 2), Later (no order) -> that order.
    $route->execute([$a, $customerIds['Later'], 1, null]);
    $route->execute([$a, $customerIds['First'], 1, 1]);
    // An inactive customer still on a route.
    $route->execute([$a, $customerIds['Closed'], 2, 1]);

    if (table_exists($db, 'standing_orders')) {
        $productId = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
        if ($productId > 0) {
            $order = $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)');
            $order->execute([$customerIds['Split'], $productId, 1, 6]);
            $order->execute([$customerIds['Split'], $productId, 5, 4]);
            $order->execute([$customerIds['Quiet'], $productId, 2, 0]);
        }
    }

    $board = bakery_drivers_board_load($db);

    assert_true(isset($board['drivers'][$a], $board['drivers'][$b]), 'active drivers are loaded');
    assert_true(!isset($board['drivers'][$gone]) && isset($board['archived_drivers'][$gone]), 'an archived driver is kept apart');
    assert_eq(BAKERY_DRIVERS_BOARD_ARCHIVED_COLOR, $board['archived_drivers'][$gone]['color'], 'an archived driver is drawn grey');
    $activeColors = array_column($board['drivers'], 'color');
    assert_eq(count($activeColors) > 10 ? 10 : count($activeColors), count(array_unique($activeColors)), 'active drivers get distinct colors (up to the palette size)');
    assert_true(in_array($board['drivers'][$a]['color'], bakery_drivers_board_palette(), true), 'driver colors come from the shared palette');

    $mondayA = array_column($board['stops'][$a][1] ?? [], 'customer_id');
    $tagged = array_values(array_intersect($mondayA, [$customerIds['First'], $customerIds['Split'], $customerIds['Later']]));
    assert_eq([$customerIds['First'], $customerIds['Split'], $customerIds['Later']], $tagged, 'stops follow route order, stops with no order last');

    $splitWeek = $board['route_driver'][$customerIds['Split']] ?? [];
    ksort($splitWeek);
    assert_eq([1 => $a, 3 => $b, 7 => $gone], $splitWeek, 'a customer split between drivers shows each day with its driver; legacy Sunday 0 reads as 7');
    assert_true(isset($board['stops'][$gone][7]), 'the archived driver\'s legacy Sunday stop sits on Sunday');
    assert_eq(4, $board['driver_stats'][$a] ?? 0, 'a driver\'s stop count covers every weekday');

    $listIds = array_map('intval', array_column($board['customers'], 'id'));
    assert_true(in_array($customerIds['Split'], $listIds, true) && in_array($customerIds['Quiet'], $listIds, true), 'active customers are in the list');
    if ($hasActive) {
        assert_true(!in_array($customerIds['Closed'], $listIds, true), 'an inactive customer is left out of the list');
        $closedStop = array_values(array_filter($board['stops'][$a][2] ?? [], fn($s) => $s['customer_id'] === $customerIds['Closed']));
        assert_true($closedStop && $closedStop[0]['is_active'] === false, 'an inactive customer on a route still shows there, marked inactive');
    }
    if ($hasArchivedAt) {
        $db->prepare('UPDATE customers SET archived_at = NOW() WHERE id = ?')->execute([$customerIds['Quiet']]);
        $again = bakery_drivers_board_load($db);
        assert_true(!in_array($customerIds['Quiet'], array_map('intval', array_column($again['customers'], 'id')), true), 'an archived customer is left out of the list');
    }

    if (!empty($productId)) {
        assert_eq([1 => 6, 5 => 4], $board['order_units'][$customerIds['Split']] ?? null, 'standing-order days carry their units');
        assert_true(!isset($board['order_units'][$customerIds['Quiet']]), 'a zero-quantity standing order is not an order day');
    }

    $panel = bakery_drivers_board_customer_data($board, 'No zone');
    assert_eq('No zone', $panel[$customerIds['Quiet']]['zone'] ?? null, 'a customer with no zone reads No zone');
    assert_eq('Mission', $panel[$customerIds['Split']]['zone'] ?? null, 'the panel keeps the zone as a label');
    assert_true(isset($panel[$customerIds['Closed']]) && $panel[$customerIds['Closed']]['active'] === false, 'the panel knows an inactive customer on a route');
    $json = json_encode($panel[$customerIds['Quiet']]['orders']);
    assert_eq('{}', $json, 'a customer with no order days sends an empty object, not a list');

    $state = bakery_drivers_board_state(['driver_id' => (string)$a, 'with' => (string)$b], $board['drivers'], $board['archived_drivers'], $board['stops']);
    assert_true(in_array($gone, $state['lane_driver_ids'], true), 'an archived driver who still holds stops gets a hidden lane');
    assert_eq([$a, $b], $state['shown_driver_ids'], 'with shows another driver beside the main one');
} finally {
    if ($customerIds) {
        $in = implode(',', array_map('intval', $customerIds));
        $db->exec("DELETE FROM standing_routes WHERE customer_id IN ($in)");
        if (table_exists($db, 'standing_orders')) {
            $db->exec("DELETE FROM standing_orders WHERE customer_id IN ($in)");
        }
        $db->exec("DELETE FROM customers WHERE id IN ($in)");
    }
    if ($driverIds) {
        $in = implode(',', array_map('intval', $driverIds));
        $db->exec("DELETE FROM standing_routes WHERE driver_id IN ($in)");
        $db->exec("DELETE FROM drivers WHERE id IN ($in)");
    }
}

echo "\n=== C. Page contract ===\n";
$page = (string)file_get_contents($root . '/drivers.php');
$js = (string)file_get_contents($root . '/includes/drivers.js');
$css = (string)file_get_contents($root . '/css/drivers.css');

preg_match_all("/case '([a-z_]+)':/", $page, $actions);
assert_eq(['create', 'update', 'archive', 'unarchive', 'delete', 'save_route', 'save_route_order', 'fill_route_order'], $actions[1], 'write actions: driver records, save_route, save_route_order, and fill_route_order (which writes through the same stop-order writer)');
assert_true(strpos($page, 'bakery_standing_route_fill_all_missing_order($db)') !== false, 'fill_route_order goes through the standing route helpers');
assert_true(strpos($page, 'bakery_standing_route_save($db, $customerId, $driverId, $dayOfWeek)') !== false, 'save_route still goes through bakery_standing_route_save');
preg_match_all("/action: '([a-z_]+)'/", $js, $jsActions);
assert_eq(['save_route_order', 'save_route', 'save_route_order', 'fill_route_order'], $jsActions[1], 'the board posts save_route, save_route_order, and the one-time fill_route_order');
assert_true(strpos($js, 'driver_id: cell.dataset.driverId') !== false, 'a reorder saves to the driver of the lane it happened in');
assert_true(strpos($js, '!daysInView.every(day => week[day] && state.shown.has(week[day]))') !== false, '#221: the whole-week list keeps a store that is on these routes some days, so it can be added to another day');

assert_true(preg_match('/\.zone-(centro|mission|ruta-sour-flour|daly-city|north-bay|east-bay|no-zone)\b/', $css) !== 1, 'no zone color classes in the page CSS');
assert_true(strpos($css, 'var(--driver-color') !== false, 'stops, lanes and week squares take the driver color');
assert_true(preg_match('/class="[^"]*\bzone-(centro|mission|no-zone|north-bay|east-bay)/', $page) !== 1, 'no zone color classes in the page markup');
assert_true(strpos($page, 'id="assignment-modal"') === false, 'the old assign modal is gone; the customer panel replaces it');
assert_true(strpos($page, 'id="customer-focus"') !== false, 'the page has the customer week panel');
assert_true(strpos($page, 'data-swap') !== false && strpos($js, '[data-swap]') !== false, 'the board refreshes its own regions after a save');
assert_true(strpos($js, "localStorage.removeItem('preserveFilterDay')") !== false, 'the old saved day filter is cleared; the URL keeps the board state');
assert_true(strpos($page, 'with=2,3&day=2&customer=55') !== false || strpos((string)file_get_contents($root . '/includes/drivers_board.php'), 'with=2,3&day=2&customer=55') !== false, 'board state is documented as URL parameters');

echo "\n=== C. Strings ===\n";
$en = require $root . '/lang/en.php';
$es = require $root . '/lang/es.php';
preg_match_all("/'(drivers\.[a-z_]+)'/", $page, $keys);
$keys = array_values(array_unique($keys[1]));
assert_true(count($keys) > 60, 'the page reads its text from drivers.* keys (' . count($keys) . ')');
$missingEn = array_values(array_filter($keys, fn($k) => !isset($en[$k])));
$missingEs = array_values(array_filter($keys, fn($k) => !isset($es[$k])));
assert_eq([], $missingEn, 'every drivers.* key the page uses is in lang/en.php');
assert_eq([], $missingEs, 'every drivers.* key the page uses is in lang/es.php');
$definedEn = array_values(array_filter(array_keys($en), fn($k) => strpos($k, 'drivers.') === 0));
assert_eq([], array_values(array_diff($definedEn, $keys)), 'no unused drivers.* keys');
assert_eq(count($definedEn), count(array_filter(array_keys($es), fn($k) => strpos($k, 'drivers.') === 0)), 'en and es carry the same drivers.* keys');
foreach (['drivers.focus_stop' => [':n', ':total'], 'drivers.move_confirm' => [':customer', ':driver', ':day', ':target'], 'drivers.focus_show_all' => [':names']] as $key => $tokens) {
    foreach ($tokens as $token) {
        assert_true(strpos($en[$key], $token) !== false && strpos($es[$key], $token) !== false, "$key keeps $token in both languages");
    }
}

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
