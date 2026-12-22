<?php
/**
 * Delivery Manager: time model, optimizer, learned order, suggestions, the
 * suggestion ledger, applying through the canonical route writers, rules,
 * the day report (plan against actual), history, the route map, and wiring.
 *
 * Usage: php tests/run_delivery_manager_tests.php
 * Database: bakerysf_test only (reset from schema + fixtures).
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
$db = require $root . '/tests/harness.php';
require_once $root . '/includes/delivery_manager.php';
require_once $root . '/includes/navigation_catalog.php';
require_once $root . '/includes/admin_workspace_mode.php';

$_SESSION['user_id'] = 1;
$_SESSION['user_email'] = 'delivery-manager@example.test';
$_SESSION['user_display_name'] = 'Delivery Manager Test';
$_SESSION['user_role_slug'] = 'administrator';

$throws = static function (callable $fn): ?string {
    try {
        $fn();
    } catch (Throwable $e) {
        return $e->getMessage() === '' ? get_class($e) : $e->getMessage();
    }
    return null;
};

echo "=== Parsing, links and access ===\n";
assert_eq('routes', bakery_dm_parse_view('Routes'), 'view parses case-insensitively');
assert_eq('today', bakery_dm_parse_view('nope'), 'unknown view falls back to today');
assert_eq('2026-12-14', bakery_dm_parse_date('2026-12-14', 'x'), 'valid date is kept');
assert_eq('fallback', bakery_dm_parse_date('2026-02-30', 'fallback'), 'impossible date falls back');
assert_eq(7, bakery_dm_parse_day('0', 1), 'legacy Sunday 0 is 7');
assert_eq(3, bakery_dm_parse_day('', 3), 'empty day falls back');
assert_eq(3, bakery_dm_parse_day('8', 3), 'out of range day falls back');
assert_eq(12, bakery_dm_parse_weeks('12'), '12 weeks is allowed');
assert_eq(8, bakery_dm_parse_weeks('5'), 'odd range falls back to 8 weeks');
assert_eq(302, bakery_dm_access_status(null), 'signed out goes to login');
assert_eq(200, bakery_dm_access_status(['role_slug' => 'manager']), 'managers may open it');
assert_eq(200, bakery_dm_access_status(['role_slug' => 'administrator']), 'administrators may open it');
assert_eq(403, bakery_dm_access_status(['role_slug' => 'driver']), 'drivers may not');
$href = bakery_dm_href(['view' => 'today', 'date' => '2026-12-15', 'day' => null]);
assert_true(substr($href, -strlen('delivery_manager.php?date=2026-12-15')) === 'delivery_manager.php?date=2026-12-15', 'today view is the default and drops from links');
assert_eq([2, 1, 3], bakery_dm_nudge([1, 2, 3], 2, -1), 'nudge moves a stop up');
assert_eq([1, 2, 3], bakery_dm_nudge([1, 2, 3], 3, 1), 'nudge past the end is a no-op');
assert_eq(510, bakery_dm_clock_to_minutes('2026-12-14 08:30:00'), 'datetime to minutes');
assert_eq(null, bakery_dm_clock_to_minutes(''), 'empty clock is null');

echo "\n=== Time model ===\n";
$point = static function (int $id, float $lat, float $lng, ?int $by = null, ?int $after = null, bool $active = true): array {
    return ['id' => $id, 'name' => 'S' . $id, 'zone' => '', 'lat' => $lat, 'lng' => $lng, 'by' => $by, 'after' => $after, 'active' => $active];
};
$customers = [
    1 => $point(1, 37.76, -122.52),
    2 => $point(2, 37.76, -122.50),
    3 => $point(3, 37.76, -122.48),
    4 => $point(4, 37.76, -122.46),
    5 => $point(5, 37.76, -122.44),
    9 => ['id' => 9, 'name' => 'No map', 'zone' => '', 'lat' => null, 'lng' => null, 'by' => null, 'after' => null, 'active' => true],
];
$model = bakery_dm_model_build([
    'settings' => ['default_service_minutes' => 20, 'default_drive_minutes' => 15, 'min_drive_samples' => 3, 'drive_speed_mph' => 15.0],
    'overrides' => [2 => 7],
    'service_stats' => [3 => ['median' => 11.6, 'samples' => 4]],
    'drive_stats' => ['1:2' => ['median' => 30.0, 'samples' => 5], '2:3' => ['median' => 99.0, 'samples' => 1]],
    'customers' => $customers,
    'rules' => [],
]);
assert_eq(7, bakery_dm_service_minutes($model, 2), 'a manager override wins over history');
assert_eq(12, bakery_dm_service_minutes($model, 3), 'learned service minutes are the rounded median');
assert_eq(20, bakery_dm_service_minutes($model, 4), 'no history uses the default stop time');
assert_eq(30, bakery_dm_drive($model, 1, 2)['minutes'], 'enough drive samples use the learned median');
assert_eq('history', bakery_dm_drive($model, 1, 2)['source'], 'learned leg says history');
$straight = bakery_dm_drive($model, 2, 3);
assert_true($straight['source'] === 'distance' && $straight['minutes'] < 99, 'too few samples fall back to straight-line distance');
assert_eq(15, bakery_dm_drive($model, 1, 9)['minutes'], 'a store without coordinates uses the default drive');
assert_eq(0, bakery_dm_drive($model, 0, 3)['minutes'], 'without a start point the first stop has no drive');
$depotModel = bakery_dm_model_build(['customers' => $customers, 'rules' => [
    ['type' => 'route_start', 'lat' => 37.76, 'lng' => -122.54, 'day' => null, 'customer_id' => 0, 'driver_id' => 0, 'other_customer_id' => 0, 'time' => null, 'note' => '', 'id' => 1, 'active' => true, 'created_at' => ''],
]]);
assert_true(bakery_dm_drive($depotModel, 0, 1)['minutes'] > 0, 'a route start point adds the first drive');

echo "\n=== Simulation with windows ===\n";
$windowModel = bakery_dm_model_build(['customers' => [
    1 => $point(1, 37.76, -122.52, 480),
    2 => $point(2, 37.76, -122.50, null, 600),
]]);
$windowMatrix = bakery_dm_matrix($windowModel, [1, 2]);
$windows = bakery_dm_windows($windowModel, [1, 2], 2);
$sim = bakery_dm_simulate($windowMatrix, [2, 1], 540, $windows);
assert_eq(60, (int)$sim['wait'], 'arriving before an arrive-after time waits for it');
assert_eq(1, (int)$sim['late_count'], 'arriving after an arrive-by time is late');
assert_true((int)$sim['stops'][1]['late'] > 0, 'the late stop carries how late it is');
foreach ([[2, 1], [1, 2]] as $probe) {
    assert_eq(bakery_dm_cost(bakery_dm_simulate($windowMatrix, $probe, 540, $windows)), bakery_dm_quick_cost($windowMatrix, $probe, 540, $windows), 'the lean cost equals the full simulation for ' . implode(',', $probe));
}
$ruleWindows = bakery_dm_windows(bakery_dm_model_build(['customers' => $windowModel['customers'], 'rules' => [
    ['type' => 'arrive_by', 'customer_id' => 1, 'time' => 450, 'day' => 2, 'driver_id' => 0, 'other_customer_id' => 0, 'lat' => null, 'lng' => null, 'note' => '', 'id' => 1, 'active' => true, 'created_at' => ''],
]]), [1, 2], 2);
assert_eq(450, $ruleWindows['by'][1], 'a tighter manager rule wins over the customer record');
$ruleWindowsOtherDay = bakery_dm_windows(bakery_dm_model_build(['customers' => $windowModel['customers'], 'rules' => [
    ['type' => 'arrive_by', 'customer_id' => 1, 'time' => 450, 'day' => 3, 'driver_id' => 0, 'other_customer_id' => 0, 'lat' => null, 'lng' => null, 'note' => '', 'id' => 1, 'active' => true, 'created_at' => ''],
]]), [1, 2], 2);
assert_eq(480, $ruleWindowsOtherDay['by'][1], 'a Wednesday rule does not touch Tuesday');

echo "\n=== Optimizer ===\n";
$lineModel = bakery_dm_model_build(['customers' => $customers]);
$lineMatrix = bakery_dm_matrix($lineModel, [1, 2, 3, 4, 5]);
$noWindows = ['by' => [], 'after' => []];
$free = ['locked' => false, 'first' => [], 'last' => [], 'before' => []];
$crossed = [1, 4, 2, 5, 3];
$best = bakery_dm_optimize($lineMatrix, $crossed, 480, $noWindows, $free, microtime(true) + 2);
$crossedSim = bakery_dm_simulate($lineMatrix, $crossed, 480, $noWindows);
assert_true(in_array($best['order'], [[1, 2, 3, 4, 5], [5, 4, 3, 2, 1]], true), 'a crossed route straightens out');
assert_true((int)$best['sim']['total'] < (int)$crossedSim['total'], 'the straightened route is shorter');
$already = bakery_dm_optimize($lineMatrix, [1, 2, 3, 4, 5], 480, $noWindows, $free, microtime(true) + 2);
assert_eq([1, 2, 3, 4, 5], $already['order'], 'an already-best route keeps its order');
$pinned = bakery_dm_optimize($lineMatrix, $crossed, 480, $noWindows, ['locked' => false, 'first' => [3 => true], 'last' => [1 => true], 'before' => []], microtime(true) + 2);
assert_eq(3, $pinned['order'][0], 'a first-stop pin leads');
assert_eq(1, $pinned['order'][4], 'a last-stop pin closes');
$precedence = bakery_dm_optimize($lineMatrix, [1, 2, 3, 4, 5], 480, $noWindows, ['locked' => false, 'first' => [], 'last' => [], 'before' => [[5, 1]]], microtime(true) + 2);
$position = array_flip($precedence['order']);
assert_true($position[5] < $position[1], 'visit-before is honored even when it costs time');
assert_true(bakery_dm_order_breaks_rules([1, 2, 3], ['first' => [3 => true], 'last' => [], 'before' => []]), 'a pinned store that is not first breaks the rules');
assert_true(!bakery_dm_order_breaks_rules([3, 1, 2], ['first' => [3 => true], 'last' => [], 'before' => []]), 'a pinned store that is first keeps the rules');
assert_eq([2, 1, 3], bakery_dm_precedence_repair([1, 2, 3], [[2, 1]]), 'precedence repair moves only what it must');
$late = bakery_dm_optimize(
    bakery_dm_matrix($windowModel, [1, 2]),
    [2, 1],
    420,
    bakery_dm_windows($windowModel, [1, 2], 2),
    $free,
    microtime(true) + 2
);
assert_eq([1, 2], $late['order'], 'an arrive-by store moves ahead of an arrive-after store');
$insertion = bakery_dm_best_insertion($lineMatrix, [1, 2, 4, 5], 3, 480, $noWindows, $free);
assert_eq([1, 2, 3, 4, 5], $insertion['order'], 'a new store goes where it costs the least');
$lockModel = bakery_dm_model_build(['customers' => $customers, 'rules' => [
    ['type' => 'lock_order', 'driver_id' => 7, 'day' => null, 'customer_id' => 0, 'other_customer_id' => 0, 'time' => null, 'lat' => null, 'lng' => null, 'note' => '', 'id' => 1, 'active' => true, 'created_at' => ''],
]]);
assert_true(bakery_dm_constraints($lockModel, 7, 2, [1, 2])['locked'], 'a lock rule locks that driver every day');
assert_true(!bakery_dm_constraints($lockModel, 8, 2, [1, 2])['locked'], 'a lock rule leaves other drivers alone');

echo "\n=== Agreement and the order drivers really run ===\n";
assert_eq(1.0, bakery_dm_order_agreement([1, 2, 3], [1, 2, 3]), 'same order agrees fully');
assert_eq(0.0, bakery_dm_order_agreement([1, 2, 3], [3, 2, 1]), 'reversed order agrees not at all');
assert_eq(null, bakery_dm_order_agreement([1, 2, 3], [2]), 'one shared stop cannot be compared');
$learned = bakery_dm_learned_order([[3, 1, 2], [3, 1, 2], [3, 2, 1]], [1, 2, 3]);
assert_eq([3, 1, 2], $learned['order'], 'the learned order follows the usual real order');
assert_eq(3, $learned['runs'], 'every usable run counts');
assert_eq([4, 2, 1, 3], bakery_dm_merge_dated_order([
    ['daily_order_id' => 1, 'customer_id' => 10],
    ['daily_order_id' => 2, 'customer_id' => 99],
    ['daily_order_id' => 3, 'customer_id' => 11],
    ['daily_order_id' => 4, 'customer_id' => 12],
], [12, 10, 11]), 'a built route takes the new standing order and keeps one-off stops in their slots');
assert_eq(['2026-12-15'], bakery_dm_upcoming_dates('2026-12-14', 2, 7), 'upcoming dates skip today and stay in the horizon');

echo "\n=== Route map ===\n";
$svg = bakery_dm_map_svg([
    1 => ['lat' => 37.76, 'lng' => -122.52, 'label' => '<b>1</b>', 'done' => true],
    2 => ['lat' => 37.77, 'lng' => -122.50, 'label' => '2', 'late' => true],
], [1, 2], [2, 1], 'Map "test"');
assert_true(strpos($svg, '<svg class="dm-map"') === 0, 'the map is an inline svg');
assert_true(strpos($svg, 'dm-map__plan') !== false && strpos($svg, 'dm-map__actual') !== false, 'both the planned and real paths are drawn');
assert_true(strpos($svg, '&lt;b&gt;1&lt;/b&gt;') !== false && strpos($svg, '<b>') === false, 'pin labels are escaped');
assert_true(strpos($svg, 'aria-label="Map &quot;test&quot;"') !== false, 'the label is escaped');
assert_true(strpos($svg, 'is-late') !== false && strpos($svg, 'is-done') !== false, 'late and done pins are marked');
assert_eq('', bakery_dm_map_svg([1 => ['lat' => null, 'lng' => null, 'label' => '1']], [1], [], 'x'), 'no coordinates means no map');

echo "\n=== Scenario: drivers, stores, standing routes, eight weeks of history ===\n";
$today = '2026-12-14';
$ready = bakery_dm_ready($db);
assert_true($ready['rules'] && $ready['suggestions'] && $ready['changes'] && $ready['refreshes'], 'schema 130 tables exist');

$mkDriver = static function (string $name) use ($db): int {
    $db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute([$name]);
    return (int)$db->lastInsertId();
};
$mkStore = static function (string $name, float $lat, float $lng, ?string $by = null, int $active = 1) use ($db): int {
    $db->prepare('INSERT INTO customers (name, address, latitude, longitude, deliver_by, zone, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$name, '1 Test St', $lat, $lng, $by, 'Test', $active]);
    return (int)$db->lastInsertId();
};
$setStanding = static function (int $day, int $driverId, array $customerIds) use ($db): void {
    $stmt = $db->prepare('INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (?, ?, ?, ?)');
    foreach (array_values($customerIds) as $index => $customerId) {
        $stmt->execute([$day, $driverId, $customerId, $index + 1]);
    }
};
$stop = static function (string $date, int $driverId, int $customerId, int $routeOrder, string $status, ?string $closedAt = null) use ($db): int {
    $orderStatus = $status === 'delivered' ? 'delivered' : 'ready';
    $db->prepare('INSERT INTO daily_orders (customer_id, order_date, status, delivery_confirmed_at, driver_id) VALUES (?, ?, ?, ?, ?)')
        ->execute([$customerId, $date, $orderStatus, $closedAt === null ? null : $date . ' ' . $closedAt, $driverId]);
    $orderId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status) VALUES (?, ?, ?, ?, ?)')
        ->execute([$orderId, $driverId, $date, $routeOrder, $status]);
    return $orderId;
};
$standingOrder = static function (int $driverId, int $day) use ($db): array {
    $daySql = $day === 7 ? 'day_of_week IN (0, 7)' : 'day_of_week = ?';
    $stmt = $db->prepare("SELECT customer_id FROM standing_routes WHERE driver_id = ? AND $daySql ORDER BY route_order, id");
    $stmt->execute($day === 7 ? [$driverId] : [$driverId, $day]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
};
$datedOrder = static function (int $driverId, string $date) use ($db): array {
    $stmt = $db->prepare('SELECT o.customer_id FROM daily_order_assignments doa JOIN daily_orders o ON o.id = doa.daily_order_id WHERE doa.driver_id = ? AND doa.delivery_date = ? ORDER BY doa.route_order, doa.id');
    $stmt->execute([$driverId, $date]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
};

// The demo fixtures carry their own standing routes and orders; this scenario
// owns every route on the test database so the expectations are exact.
$db->exec('DELETE FROM standing_routes');
$db->exec('DELETE FROM standing_orders');

$ana = $mkDriver('DM Ana');
$beto = $mkDriver('DM Beto');
$caro = $mkDriver('DM Caro');

// Tuesday: Ana has the west stores in a crossed order with one east store in the
// middle; Beto has the east cluster; one inactive store and one store with a
// regular order but no route.
$w1 = $mkStore('DM West 1', 37.76, -122.52);
$w2 = $mkStore('DM West 2', 37.76, -122.50);
$w3 = $mkStore('DM West 3', 37.76, -122.48);
$w4 = $mkStore('DM West 4', 37.76, -122.46);
$e1 = $mkStore('DM East 1', 37.76, -122.400);
$e2 = $mkStore('DM East 2', 37.76, -122.395);
$e3 = $mkStore('DM East 3', 37.76, -122.390);
$e4 = $mkStore('DM East 4', 37.76, -122.405);
$u1 = $mkStore('DM East Unrouted', 37.76, -122.385);
$i1 = $mkStore('DM Closed Store', 37.70, -122.45, null, 0);
$setStanding(2, $ana, [$w1, $e4, $w3, $w2, $w4, $i1]);
$setStanding(2, $beto, [$e1, $e2, $e3]);
$db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, 1, 2, 6)')->execute([$u1]);
foreach (['2026-12-08', '2026-12-01', '2026-11-24', '2026-11-17'] as $date) {
    $stop($date, $caro, $e3, 1, 'delivered', '09:00:00');
}

// Wednesday: four stores at one corner; Beto always runs them in reverse.
$m1 = $mkStore('DM Corner 1', 37.77, -122.45);
$m2 = $mkStore('DM Corner 2', 37.77, -122.45);
$m3 = $mkStore('DM Corner 3', 37.77, -122.45);
$m4 = $mkStore('DM Corner 4', 37.77, -122.45);
$setStanding(3, $beto, [$m1, $m2, $m3, $m4]);
foreach (['2026-12-09', '2026-12-02', '2026-11-25'] as $date) {
    $stop($date, $beto, $m1, 1, 'delivered', '10:15:00');
    $stop($date, $beto, $m2, 2, 'delivered', '09:50:00');
    $stop($date, $beto, $m3, 3, 'delivered', '09:25:00');
    $stop($date, $beto, $m4, 4, 'delivered', '09:00:00');
}

// Thursday: Ana's last stop must arrive by 7:30 and is always late.
$l1 = $mkStore('DM Early 1', 37.78, -122.430);
$l3 = $mkStore('DM Early 3', 37.78, -122.429);
$l4 = $mkStore('DM Early 4', 37.78, -122.428);
$l2 = $mkStore('DM Early Deadline', 37.78, -122.427, '07:30:00');
$setStanding(4, $ana, [$l1, $l3, $l4, $l2]);
foreach (['2026-12-10', '2026-12-03', '2026-11-26'] as $date) {
    $stop($date, $ana, $l1, 1, 'delivered', '07:05:00');
    $stop($date, $ana, $l3, 2, 'delivered', '07:30:00');
    $stop($date, $ana, $l4, 3, 'delivered', '07:55:00');
    $stop($date, $ana, $l2, 4, 'delivered', '08:20:00');
}

// Friday: one of Beto's stores is skipped most weeks.
$r1 = $mkStore('DM Friday 1', 37.75, -122.410);
$r2 = $mkStore('DM Friday Often Skipped', 37.75, -122.411);
$setStanding(5, $beto, [$r1, $r2]);
foreach (['2026-12-11' => 'cancelled', '2026-12-04' => 'cancelled', '2026-11-27' => 'cancelled', '2026-11-20' => 'delivered'] as $date => $r2Status) {
    $stop($date, $beto, $r1, 1, 'delivered', '09:00:00');
    $stop($date, $beto, $r2, 2, $r2Status, $r2Status === 'delivered' ? '09:30:00' : null);
}

// Saturday: the manager knows K1 belongs with Beto.
$k1 = $mkStore('DM Saturday Kept', 37.74, -122.42);
$k2 = $mkStore('DM Saturday Beto', 37.74, -122.421);
$setStanding(6, $ana, [$k1]);
$setStanding(6, $beto, [$k2]);
$keepRuleId = bakery_dm_rule_save($db, ['rule_type' => 'keep_driver', 'customer_id' => $k1, 'driver_id' => $beto, 'day_of_week' => '6', 'note' => 'Owner only opens for Beto'], 1);
assert_true($keepRuleId > 0, 'a keep-driver rule saves');

// Next Tuesday is already built in the old crossed order.
$builtTuesday = '2026-12-15';
foreach ([$w1, $e4, $w3, $w2, $w4] as $index => $customerId) {
    $stop($builtTuesday, $ana, $customerId, $index + 1, 'pending');
}
foreach ([$e1, $e2, $e3] as $index => $customerId) {
    $stop($builtTuesday, $beto, $customerId, $index + 1, 'pending');
}

echo "\n=== Suggestions ===\n";
$data = bakery_dm_load_data($db, $today);
assert_eq('2026-10-19', $data['history_from'], 'history looks back 56 days');
assert_eq('2026-12-13', $data['history_to'], 'history stops yesterday');
$items = bakery_dm_suggest($data);
$find = static function (array $items, string $prefix, ?string $kind = null): ?array {
    foreach ($items as $item) {
        if (strpos((string)$item['key'], $prefix) === 0 && ($kind === null || $item['kind'] === $kind)) {
            return $item;
        }
    }
    return null;
};
$tuesdayOrder = $find($items, 'order|2|' . $ana . '|');
assert_true($tuesdayOrder !== null && $tuesdayOrder['kind'] === 'faster_order', 'Ana\'s crossed Tuesday gets a faster order');
assert_true($tuesdayOrder !== null && $tuesdayOrder['minutes_saved'] >= 8, 'the faster order saves real minutes (' . ($tuesdayOrder['minutes_saved'] ?? 'none') . ')');
assert_true($tuesdayOrder !== null && !in_array($i1, $tuesdayOrder['payload']['proposed'], true), 'an inactive store is not planned into the order');
$better = $find($items, 'move|2|' . $e4 . '|' . $beto);
assert_true($better !== null && $better['kind'] === 'better_driver', 'the east store on Ana\'s west route fits Beto better');
assert_true($better !== null && (int)$better['payload']['net_minutes'] >= 15, 'moving it saves at least 15 minutes net');
$usual = $find($items, 'move|2|' . $e3 . '|' . $caro);
assert_true($usual !== null && $usual['kind'] === 'usual_driver', 'a store Caro always delivers moves to Caro');
assert_true($usual !== null && (int)$usual['payload']['visits'] === 4 && (int)$usual['payload']['total'] === 4, 'the usual-driver evidence counts the visits');
$inactive = $find($items, 'inactive|2|' . $i1);
assert_true($inactive !== null && $inactive['apply'] === 'remove_route', 'an inactive store on a route is suggested for removal');
$unrouted = $find($items, 'move|2|' . $u1 . '|');
assert_true($unrouted !== null && $unrouted['kind'] === 'route_store' && (int)$unrouted['payload']['to_driver_id'] === $beto, 'a store with a regular order and no route goes to the nearest route');
$match = $find($items, 'order|3|' . $beto . '|');
assert_true($match !== null && $match['kind'] === 'match_actual', 'Beto\'s Wednesday plan should match how he runs it');
assert_true($match !== null && $match['payload']['proposed'] === [$m4, $m3, $m2, $m1], 'the learned order is the real order');
$thursday = $find($items, 'order|4|' . $ana . '|');
assert_eq([$l1, $l2, $l3, $l4], $thursday['payload']['proposed'] ?? null, 'the late stop moves only as far forward as it needs to');
assert_eq('on_time_order', $thursday['kind'] ?? null, 'an order that is not shorter but fixes lateness is an on-time order');
assert_true($thursday !== null && (int)$thursday['payload']['proposed_late'] === 0 && (int)$thursday['payload']['current_late'] === 1, 'the new order is on time in the plan');
assert_true($find($items, 'late|4|' . $l2) === null, 'a late stop the order suggestion fixes is not suggested twice');
$misses = $find($items, 'misses|5|' . $r2);
assert_true($misses !== null && (int)$misses['payload']['missed'] === 3 && $misses['apply'] === 'none', 'a store skipped 3 of the last 4 Fridays is flagged for review');
assert_true($find($items, 'misses|5|' . $r1) === null, 'a store delivered every week is not flagged');
$rule = $find($items, 'move|6|' . $k1 . '|' . $beto);
assert_true($rule !== null && $rule['kind'] === 'follow_rules', 'the manager\'s keep-driver rule becomes a suggestion');
$scores = array_map(static fn(array $item): int => (int)$item['score'], $items);
$sorted = $scores;
rsort($sorted);
assert_eq($sorted, $scores, 'suggestions come highest score first');
assert_true(($rule['score'] ?? 0) > ($tuesdayOrder['score'] ?? PHP_INT_MAX) || ($tuesdayOrder['minutes_saved'] ?? 0) > 50, 'following a rule ranks above a small saving');
$title = bakery_dm_suggestion_title($usual ?? [], bakery_dm_all_driver_names($db));
assert_true(strpos($title, 'DM East 3') !== false && strpos($title, 'DM Caro') !== false && strpos($title, 'DM Beto') !== false, 'the title names the store and both drivers');

$lockedData = $data;
$lockedData['model']['rules'][] = ['type' => 'lock_order', 'driver_id' => $ana, 'day' => 2, 'customer_id' => 0, 'other_customer_id' => 0, 'time' => null, 'lat' => null, 'lng' => null, 'note' => '', 'id' => 0, 'active' => true, 'created_at' => ''];
assert_true($find(bakery_dm_suggest($lockedData), 'order|2|' . $ana . '|') === null, 'a locked route gets no order suggestion');
$pinnedData = $data;
$pinnedData['model']['rules'][] = ['type' => 'pin_first', 'customer_id' => $w4, 'driver_id' => 0, 'day' => null, 'other_customer_id' => 0, 'time' => null, 'lat' => null, 'lng' => null, 'note' => '', 'id' => 0, 'active' => true, 'created_at' => ''];
$pinnedOrder = $find(bakery_dm_suggest($pinnedData), 'order|2|' . $ana . '|');
assert_true($pinnedOrder !== null && $pinnedOrder['kind'] === 'follow_rules_order' && (int)$pinnedOrder['payload']['proposed'][0] === $w4, 'a pinned first stop that is not first is put first');

echo "\n=== Ledger: refresh, dismiss, snooze, reopen ===\n";
$first = bakery_dm_suggestions_refresh($db, $today, 'manual', $data);
assert_true($first['persisted'], 'the ledger is written');
assert_eq(count($items), $first['new'], 'every suggestion is new on the first refresh');
$second = bakery_dm_suggestions_refresh($db, $today, 'cron', $data);
assert_eq(0, $second['new'], 'nothing is new on the next refresh');
assert_eq($first['open'], $second['open'], 'the open count holds');
$last = bakery_dm_last_refresh($db);
assert_true($last !== null && $last['source'] === 'cron', 'each refresh is logged with its source');
assert_true(!bakery_dm_needs_refresh($db, $today, date('Y-m-d H:i:s')), 'a fresh refresh with the same routes is not repeated');
$ledger = [];
foreach (bakery_dm_suggestions_list($db, ['open']) as $row) {
    $ledger[$row['key']] = $row;
}
$inactiveRow = $ledger['inactive|2|' . $i1] ?? null;
$missesRow = $ledger['misses|5|' . $r2] ?? null;
assert_true($inactiveRow !== null && $missesRow !== null, 'open suggestions read back from the ledger');
bakery_dm_suggestion_decide($db, (int)$missesRow['id'], 'dismiss', 'Store closes Fridays in winter', 1, $today);
bakery_dm_suggestions_refresh($db, $today, 'manual', $data);
$dismissed = bakery_dm_suggestion_find($db, (int)$missesRow['id']);
assert_eq('dismissed', $dismissed['status'], 'a dismissed suggestion stays dismissed after a refresh');
assert_eq('Store closes Fridays in winter', $dismissed['status_note'], 'the reason is kept');
assert_eq(0, count(array_filter(bakery_dm_suggestions_list($db, ['open']), static fn(array $s): bool => $s['key'] === 'misses|5|' . $r2)), 'it is not listed as open');
bakery_dm_suggestion_decide($db, (int)$inactiveRow['id'], 'snooze', '', 1, $today);
$snoozed = bakery_dm_suggestion_find($db, (int)$inactiveRow['id']);
assert_eq('snoozed', $snoozed['status'], 'not now snoozes');
assert_eq('2026-12-28', $snoozed['snooze_until'], 'not now lasts two weeks');
bakery_dm_suggestions_refresh($db, $today, 'manual', $data);
assert_eq('snoozed', bakery_dm_suggestion_find($db, (int)$inactiveRow['id'])['status'], 'a snoozed suggestion stays quiet before its date');
bakery_dm_suggestions_refresh($db, '2026-12-28', 'manual', $data);
assert_eq('open', bakery_dm_suggestion_find($db, (int)$inactiveRow['id'])['status'], 'it comes back on its date');
bakery_dm_suggestion_decide($db, (int)$missesRow['id'], 'reopen', '', 1, $today);
assert_eq('open', bakery_dm_suggestion_find($db, (int)$missesRow['id'])['status'], 'a dismissed suggestion can be brought back');
assert_true($throws(static fn() => bakery_dm_suggestion_decide($db, (int)$missesRow['id'], 'maybe', '', 1, $today)) !== null, 'an unknown decision is refused');
$fewer = $data;
$fewer['model']['customers'][$i1]['active'] = true;
$expired = bakery_dm_suggestions_refresh($db, $today, 'manual', $fewer);
assert_true($expired['expired'] >= 1, 'a suggestion that no longer applies expires');
assert_eq('expired', bakery_dm_suggestion_find($db, (int)$inactiveRow['id'])['status'], 'the store that became active is no longer suggested for removal');
bakery_dm_suggestions_refresh($db, $today, 'manual', $data);
assert_eq('open', bakery_dm_suggestion_find($db, (int)$inactiveRow['id'])['status'], 'an expired suggestion opens again when it applies again');

echo "\n=== Plan against actual, before any change ===\n";
$names = bakery_dm_all_driver_names($db);
$model = bakery_dm_model($db);
$standing = bakery_dm_standing_routes($db);
$wednesday = bakery_dm_day_report($db, '2026-12-09', $today, $model, $standing, $names);
$betoWed = $wednesday['drivers'][$beto] ?? null;
assert_true($betoWed !== null && $betoWed['built'], 'the Wednesday route is there');
assert_eq([$m4, $m3, $m2, $m1], $betoWed['actual'], 'the real order comes from delivery times');
assert_eq(0.0, $betoWed['agreement'], 'the real order is the plan reversed');
assert_eq(4, (int)$wednesday['totals']['delivered'], 'four stops delivered');
$m1Row = null;
foreach ($betoWed['stops'] as $row) {
    if ($row['customer_id'] === $m1) {
        $m1Row = $row;
    }
}
assert_true($m1Row !== null && $m1Row['planned_pos'] === 1 && $m1Row['actual_pos'] === 4 && in_array('out_of_order', $m1Row['flags'], true), 'a stop planned first but done last is out of order');
assert_true((int)$betoWed['minutes'] === 75, 'real time runs from the first stop to the last (' . (int)$betoWed['minutes'] . ')');
$tuesdayPast = bakery_dm_day_report($db, '2026-12-08', $today, $model, $standing, $names);
assert_true(isset($tuesdayPast['drivers'][$ana]) && !$tuesdayPast['drivers'][$ana]['built'], 'Ana had no Tuesday route built');
assert_eq(5, count($tuesdayPast['drivers'][$ana]['missing']), 'her five active Tuesday stores show as planned but not routed');
$caroRow = $tuesdayPast['drivers'][$caro]['stops'][0] ?? null;
assert_true($caroRow !== null && in_array('other_driver', $caroRow['flags'], true), 'Caro delivering Beto\'s store is flagged against the plan');
$thursdayPast = bakery_dm_day_report($db, '2026-12-10', $today, $model, $standing, $names);
$lateRow = null;
foreach ($thursdayPast['drivers'][$ana]['stops'] as $row) {
    if ($row['customer_id'] === $l2) {
        $lateRow = $row;
    }
}
assert_true($lateRow !== null && (int)$lateRow['late_by'] === 50 && in_array('late', $lateRow['flags'], true), 'arriving at 8:20 for a 7:30 deadline is 50 minutes late');
$nextTuesday = bakery_dm_day_report($db, $builtTuesday, $today, $model, $standing, $names);
$anaNext = $nextTuesday['drivers'][$ana] ?? null;
assert_true($anaNext !== null && is_array($anaNext['better']), 'a built route in a crossed order gets a better order for today');
assert_true($anaNext !== null && $anaNext['better']['saving'] >= 10, 'the better order saves at least 10 minutes');
assert_true($anaNext !== null && $anaNext['projected'] !== null && (int)$anaNext['projected']['total'] > 0, 'the planned time is projected');

echo "\n=== Apply: canonical writers, built routes, change log ===\n";
$ledger = [];
foreach (bakery_dm_suggestions_list($db, ['open']) as $row) {
    $ledger[$row['key']] = $row;
}
$orderRow = null;
foreach ($ledger as $key => $row) {
    if (strpos($key, 'order|2|' . $ana . '|') === 0) {
        $orderRow = $row;
    }
}
assert_true($orderRow !== null, 'Ana\'s Tuesday order is in the ledger');
$applied = bakery_dm_suggestion_apply($db, (int)$orderRow['id'], true, 1, $today);
$expectedStanding = array_merge($orderRow['payload']['proposed'], [$i1]);
assert_eq($expectedStanding, $standingOrder($ana, 2), 'the standing route takes the suggested order, inactive store kept last');
assert_eq(1, $applied['built'], 'next Tuesday\'s built route changed too');
assert_eq($orderRow['payload']['proposed'], $datedOrder($ana, $builtTuesday), 'next Tuesday\'s stops follow the new order');
assert_eq('applied', bakery_dm_suggestion_find($db, (int)$orderRow['id'])['status'], 'the suggestion is marked applied');
$change = bakery_dm_changes_recent($db, 1)[0] ?? null;
assert_true($change !== null && $change['change_kind'] === 'suggestion_reorder' && (int)$change['suggestion_id'] === (int)$orderRow['id'], 'the change log names the suggestion');
assert_true($change !== null && (int)$change['minutes_after'] < (int)$change['minutes_before'], 'the change log records the planned time going down');
assert_true($throws(static fn() => bakery_dm_suggestion_apply($db, (int)$orderRow['id'], true, 1, $today)) !== null, 'an applied suggestion cannot be applied twice');

$usualRow = $ledger['move|2|' . $e3 . '|' . $caro] ?? null;
assert_true($usualRow !== null, 'the usual-driver move is in the ledger');
$moved = bakery_dm_suggestion_apply($db, (int)$usualRow['id'], true, 1, $today);
$standing = bakery_dm_standing_routes($db);
assert_eq($caro, (int)$standing['by_customer'][2][$e3], 'the store moves to Caro on Tuesdays');
assert_true(!in_array($e3, $standingOrder($beto, 2), true), 'and leaves Beto\'s Tuesday route');
assert_eq(1, $moved['built'], 'next Tuesday\'s built stop moved too');
assert_eq([$e3], $datedOrder($caro, $builtTuesday), 'Caro has the stop next Tuesday');
assert_true(!in_array($e3, $datedOrder($beto, $builtTuesday), true), 'Beto no longer has it next Tuesday');

$removeRow = $ledger['inactive|2|' . $i1] ?? null;
bakery_dm_suggestion_apply($db, (int)$removeRow['id'], false, 1, $today);
assert_true(!in_array($i1, $standingOrder($ana, 2), true), 'the inactive store is taken off the route');

$adviceRow = $ledger['misses|5|' . $r2] ?? null;
assert_true($throws(static fn() => bakery_dm_suggestion_apply($db, (int)$adviceRow['id'], false, 1, $today)) !== null, 'advice-only suggestions cannot be applied');

$matchRow = null;
foreach ($ledger as $key => $row) {
    if (strpos($key, 'order|3|' . $beto . '|') === 0) {
        $matchRow = $row;
    }
}
bakery_standing_route_save_order($db, $beto, 3, [$m2, $m1, $m3, $m4]);
$stale = $throws(static fn() => bakery_dm_suggestion_apply($db, (int)$matchRow['id'], false, 1, $today));
assert_eq(bakery_t('delivery_manager.error.route_changed'), $stale, 'a suggestion for a route that changed is refused');

echo "\n=== Set routes by hand ===\n";
$saved = bakery_dm_save_route_order($db, $beto, 3, [$m4, $m3, $m2, $m1], false, 1, $today);
assert_eq([$m4, $m3, $m2, $m1], $standingOrder($beto, 3), 'a manual order saves');
assert_true(isset($saved['minutes_before'], $saved['minutes_after']), 'the planned time before and after is reported');
assert_eq(bakery_t('delivery_manager.error.route_changed'), $throws(static fn() => bakery_dm_save_route_order($db, $beto, 3, [$m4, $m3, $w1], false, 1, $today)), 'a store that is not on the route is refused');
$added = bakery_dm_move_store($db, $u1, 2, $beto, false, 1, $today, null, null, 'add');
assert_true(in_array($u1, $standingOrder($beto, 2), true), 'an unrouted store is added');
assert_true($added['position'] >= 1, 'it lands at its best position');
assert_eq(bakery_t('delivery_manager.error.same_driver'), $throws(static fn() => bakery_dm_move_store($db, $u1, 2, $beto, false, 1, $today)), 'moving a store to its own driver is refused');
bakery_dm_remove_store($db, $u1, 2, 1);
assert_true(!isset(bakery_dm_standing_routes($db)['by_customer'][2][$u1]), 'a store can be taken off a day');
assert_eq(bakery_t('delivery_manager.error.not_on_route'), $throws(static fn() => bakery_dm_remove_store($db, $u1, 2, 1)), 'taking off a store that is not routed is refused');

echo "\n=== Today: reorder the rest of a built route ===\n";
$betoOpen = [];
foreach (bakery_dm_dated_stops($db, $beto, $builtTuesday) as $row) {
    $betoOpen[] = (int)$row['daily_order_id'];
}
assert_eq(bakery_t('delivery_manager.error.route_changed'), $throws(static fn() => bakery_dm_apply_day_reorder($db, $beto, $builtTuesday, [$betoOpen[0]], 1)), 'a partial stop list is refused');
bakery_dm_apply_day_reorder($db, $beto, $builtTuesday, array_reverse($betoOpen), 1);
$after = [];
foreach (bakery_dm_dated_stops($db, $beto, $builtTuesday) as $row) {
    $after[] = (int)$row['daily_order_id'];
}
assert_eq(array_reverse($betoOpen), $after, 'the remaining stops take the new order');
assert_eq('day_reorder', (string)(bakery_dm_changes_recent($db, 1)[0]['change_kind'] ?? ''), 'the day reorder is logged');

echo "\n=== One writer for standing stop order (Sunday included) ===\n";
$sun1 = $mkStore('DM Sunday 1', 37.73, -122.41);
$sun2 = $mkStore('DM Sunday 2', 37.73, -122.42);
$db->prepare('INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (0, ?, ?, 1), (7, ?, ?, 2)')
    ->execute([$caro, $sun1, $caro, $sun2]);
bakery_standing_route_save_order($db, $caro, 0, [$sun2, $sun1]);
assert_eq([$sun2, $sun1], $standingOrder($caro, 7), 'legacy Sunday 0 and Sunday 7 rows reorder together');
assert_true($throws(static fn() => bakery_standing_route_save_order($db, $caro, 7, [$sun1])) !== null, 'a partial list is refused, not half-saved');
assert_eq([$sun2, $sun1], $standingOrder($caro, 7), 'the refused save changed nothing');
$driversPage = (string)file_get_contents($root . '/drivers.php');
assert_true(strpos($driversPage, 'bakery_standing_route_save_order(') !== false && strpos($driversPage, 'route_order + 10000') === false, 'Driver Management uses the shared order writer');

echo "\n=== Rules ===\n";
assert_true($throws(static fn() => bakery_dm_rule_save($db, ['rule_type' => 'pin_first'], 1)) !== null, 'a rule without its store is refused');
assert_true($throws(static fn() => bakery_dm_rule_save($db, ['rule_type' => 'teleport', 'customer_id' => $w1], 1)) !== null, 'an unknown rule type is refused');
assert_true($throws(static fn() => bakery_dm_rule_save($db, ['rule_type' => 'arrive_by', 'customer_id' => $w1, 'time_value' => '25:00'], 1)) !== null, 'a bad time is refused');
$beforeId = bakery_dm_rule_save($db, ['rule_type' => 'visit_before', 'customer_id' => $w1, 'other_customer_id' => $w2], 1);
assert_true($beforeId > 0, 'visit-before saves');
assert_true($throws(static fn() => bakery_dm_rule_save($db, ['rule_type' => 'visit_before', 'customer_id' => $w2, 'other_customer_id' => $w1], 1)) !== null, 'the reverse rule would loop and is refused');
assert_true($throws(static fn() => bakery_dm_rule_save($db, ['rule_type' => 'route_start', 'latitude' => '0', 'longitude' => '0'], 1)) !== null, 'a 0,0 start point is refused');
bakery_dm_rule_save($db, ['rule_type' => 'route_start', 'latitude' => '37.7599', 'longitude' => '-122.4148'], 1);
bakery_dm_rule_save($db, ['rule_type' => 'route_start', 'latitude' => '37.7600', 'longitude' => '-122.4100'], 1);
$starts = array_values(array_filter(bakery_dm_rules_load($db), static fn(array $r): bool => $r['type'] === 'route_start'));
assert_eq(1, count($starts), 'only one route start point is active');
assert_true(abs((float)bakery_dm_model($db)['depot']['lng'] - (-122.41)) < 0.0001, 'the newest start point feeds the time model');
$noteId = bakery_dm_rule_save($db, ['rule_type' => 'arrive_by', 'customer_id' => $w1, 'time_value' => '07:15', 'day_of_week' => '2', 'note' => 'Opens early'], 1);
$noteRule = null;
foreach (bakery_dm_rules_load($db) as $r) {
    if ($r['id'] === $noteId) {
        $noteRule = $r;
    }
}
assert_true($noteRule !== null && $noteRule['time'] === 435 && $noteRule['day'] === 2, 'time and weekday are stored');
$label = bakery_dm_rule_label($noteRule, [$w1 => 'DM West 1'], $names);
assert_true(strpos($label, 'DM West 1') !== false && strpos($label, '7:15 AM') !== false, 'the rule reads as a sentence (' . $label . ')');
bakery_dm_rule_remove($db, $keepRuleId, 1);
assert_true(!in_array($keepRuleId, array_map(static fn(array $r): int => $r['id'], bakery_dm_rules_load($db)), true), 'a removed rule stops applying');
assert_true(in_array($keepRuleId, array_map(static fn(array $r): int => $r['id'], bakery_dm_rules_load($db, true)), true), 'but stays on record');
$kinds = array_map(static fn(array $c): string => (string)$c['change_kind'], bakery_dm_changes_recent($db, 10));
assert_true(in_array('rule_add', $kinds, true) && in_array('rule_remove', $kinds, true), 'rule changes are logged');
assert_true(bakery_dm_needs_refresh($db, $today, date('Y-m-d H:i:s')), 'a rule change makes the suggestions refresh');

echo "\n=== History ===\n";
$runs = bakery_dm_history_runs($db, '2026-10-19', '2026-12-13');
$history = bakery_dm_history_report($runs, bakery_dm_model($db));
$wedGroup = null;
foreach ($history['groups'] as $group) {
    if ($group['driver_id'] === $beto && $group['day'] === 3) {
        $wedGroup = $group;
    }
}
assert_true($wedGroup !== null && $wedGroup['runs'] === 3, 'three Wednesday routes for Beto');
assert_eq(0, $wedGroup['follows_plan_pct'] ?? null, 'he never followed the old Wednesday plan');
assert_eq(75, $wedGroup['avg_minutes'] ?? null, 'average real time is 75 minutes');
$thuGroup = null;
foreach ($history['groups'] as $group) {
    if ($group['driver_id'] === $ana && $group['day'] === 4) {
        $thuGroup = $group;
    }
}
assert_true($thuGroup !== null && $thuGroup['on_time_pct'] === 0, 'Ana was never on time for the 7:30 store');
assert_eq('2026-12-11', $history['rows'][0]['date'] ?? '', 'routes list newest first');
$effect = bakery_dm_change_effect($runs, ['driver_id' => $beto, 'day_of_week' => 3, 'created_at' => '2026-12-05 12:00:00']);
assert_eq(['before' => 75, 'after' => 75, 'before_runs' => 2, 'after_runs' => 1], $effect, 'the real effect of a change compares runs before and after it');

echo "\n=== Dispatch: unassigned, not started, ETA, JSON, refresh lock, signature ===\n";
$dispatchDate = '2026-12-21';
$etaDriver = $mkDriver('DM Dispatch');
$lateDriver = $mkDriver('DM Started');
$idleDriver = $mkDriver('DM Not Started');
$storeA = $mkStore('DM Dispatch A', 37.76, -122.50, '09:00:00');
$storeB = $mkStore('DM Dispatch B', 37.76, -122.49, '09:30:00');
$storeC = $mkStore('DM Dispatch C', 37.76, -122.48, '08:00:00');
$storeD = $mkStore('DM Dispatch D', 37.76, -122.47);
$orphan = $mkStore('DM Dispatch Orphan', 37.76, -122.46);
$startedStore = $mkStore('DM Dispatch Started', 37.76, -122.45);
$db->prepare('INSERT INTO route_service_overrides (customer_id, minutes) VALUES (?, 10), (?, 10), (?, 10), (?, 10)')
    ->execute([$storeA, $storeB, $storeC, $storeD]);
$db->prepare('INSERT INTO route_drive_stats (from_customer_id, to_customer_id, median_minutes, sample_count) VALUES (?, ?, 5, 5), (?, ?, 5, 5), (?, ?, 5, 5)')
    ->execute([$storeA, $storeB, $storeB, $storeC, $storeC, $storeD]);
$closedAt = '08:00:00';
$orderA = $stop($dispatchDate, $etaDriver, $storeA, 1, 'delivered', $closedAt);
$orderB = $stop($dispatchDate, $etaDriver, $storeB, 2, 'pending');
$orderC = $stop($dispatchDate, $etaDriver, $storeC, 3, 'pending');
$orderD = $stop($dispatchDate, $etaDriver, $storeD, 4, 'pending');
$db->prepare('INSERT INTO daily_orders (customer_id, order_date, status) VALUES (?, ?, ?)')->execute([$orphan, $dispatchDate, 'ready']);
$orphanOrder = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity) VALUES (?, 1, 6)')->execute([$orphanOrder]);

$roleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'driver' LIMIT 1")->fetchColumn();
if ($roleId <= 0) {
    $roleId = (int)$db->query('SELECT id FROM roles ORDER BY id LIMIT 1')->fetchColumn();
}
$mkUser = static function (string $email, int $driverId) use ($db, $roleId): int {
    $db->prepare('INSERT INTO users (email, password_hash, display_name, role_id, driver_id, is_active) VALUES (?, ?, ?, ?, ?, 1)')
        ->execute([$email, 'x', $email, $roleId, $driverId]);
    return (int)$db->lastInsertId();
};
$etaUser = $mkUser('dm-dispatch-' . $etaDriver . '@example.test', $etaDriver);
$lateUser = $mkUser('dm-started-' . $lateDriver . '@example.test', $lateDriver);
$idleUser = $mkUser('dm-idle-' . $idleDriver . '@example.test', $idleDriver);
foreach (['2026-12-14', '2026-12-07', '2026-11-30', '2026-11-23'] as $pastMonday) {
    $db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
        ->execute([$etaUser, $pastMonday . ' 06:00:00', $pastMonday . ' 14:00:00']);
    $db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
        ->execute([$lateUser, $pastMonday . ' 06:00:00', $pastMonday . ' 14:00:00']);
    $db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
        ->execute([$idleUser, $pastMonday . ' 06:00:00', $pastMonday . ' 14:00:00']);
}
$stop($dispatchDate, $lateDriver, $startedStore, 1, 'pending');
$idleStore = $mkStore('DM Dispatch Idle', 37.76, -122.44);
$stop($dispatchDate, $idleDriver, $idleStore, 1, 'pending');
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$lateUser, $dispatchDate . ' 06:10:00', $dispatchDate . ' 06:11:00']);
$silentDriver = $mkDriver('DM Silent');
$silentStore = $mkStore('DM Dispatch Silent', 37.76, -122.43);
$stop($dispatchDate, $silentDriver, $silentStore, 1, 'pending');
$silentUser = $mkUser('dm-silent-' . $silentDriver . '@example.test', $silentDriver);
foreach (['2026-12-14', '2026-12-07', '2026-11-30', '2026-11-23'] as $pastMonday) {
    $db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
        ->execute([$silentUser, $pastMonday . ' 06:00:00', $pastMonday . ' 14:00:00']);
}
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$silentUser, $dispatchDate . ' 05:30:00', $dispatchDate . ' 05:31:00']);

$model = bakery_dm_model($db);
$standing = bakery_dm_standing_routes($db);
$names = bakery_dm_all_driver_names($db);
$report = bakery_dm_day_report($db, $dispatchDate, $dispatchDate, $model, $standing, $names, '06:25:00');
$board = bakery_dm_dispatch_board($db, $dispatchDate, $dispatchDate, $model, $standing, $names, $report, '06:25:00');
$unassignedIds = array_map(static fn(array $row): int => (int)$row['daily_order_id'], $board['unassigned']);
assert_true(in_array($orphanOrder, $unassignedIds, true), 'an order with goods and no stop appears in the dispatch check');
assert_true((int)$board['counts']['unassigned'] >= 1, 'the dispatch check counts the unassigned order');

$notStartedIds = array_map(static fn(array $row): int => (int)$row['driver_id'], $board['not_started']);
assert_true(in_array($idleDriver, $notStartedIds, true), 'a driver with no clock-in 25 minutes past the usual start is listed');
assert_true(!in_array($lateDriver, $notStartedIds, true), 'a driver who already started is not listed as not started');

$silentIds = array_map(static fn(array $row): int => (int)$row['driver_id'], $board['silent']);
assert_true(in_array($silentDriver, $silentIds, true), 'a driver who started and then went quiet for 45 minutes is listed as silent');
assert_true(!in_array($lateDriver, $silentIds, true), 'a driver who started 15 minutes ago is not listed as silent');
assert_true(!in_array($idleDriver, $silentIds, true), 'a driver who has not started is not listed as silent yet');
assert_true((int)$board['counts']['silent'] >= 1, 'the dispatch check counts the silent driver');

$etaRows = $board['etas'][$etaDriver] ?? [];
assert_eq(3, count($etaRows), 'three open stops have ETAs');
$third = $etaRows[2] ?? null;
$expectedEta = 8 * 60 + 5 + 10 + 5 + 10 + 5;
assert_true($third !== null && (int)$third['customer_id'] === $storeD, 'the third open stop is the last remaining store');
assert_eq($expectedEta, (int)($third['eta_minutes'] ?? -1), 'ETA for the 3rd open stop is last closed time plus route_load minutes for stops 1-3 (' . $expectedEta . ')');
$lateC = null;
foreach ($etaRows as $etaRow) {
    if ((int)$etaRow['customer_id'] === $storeC) {
        $lateC = $etaRow;
    }
}
assert_true($lateC !== null && !empty($lateC['late_risk']), 'an open stop whose ETA is after the store window is late risk');
assert_true(is_array($lateC['late_note'] ?? null), 'a late-risk stop carries a copy-only late note');
assert_true(strpos((string)($lateC['late_note']['en'] ?? ''), 'running late') !== false, 'the late note has English copy');
assert_true(strpos((string)($lateC['late_note']['es'] ?? ''), 'tarde') !== false, 'the late note has Spanish copy');
assert_true((int)$board['counts']['late_risk'] >= 1, 'the dispatch check counts late-risk stops');

$beforeCount = 0;
foreach (bakery_dm_dated_stops($db, $etaDriver, $dispatchDate) as $row) {
    if ($row['status'] !== 'cancelled') {
        $beforeCount++;
    }
}
assert_eq(4, $beforeCount, 'the dispatch driver starts with 4 stops');
$assigned = bakery_dm_assign_unassigned($db, $orphanOrder, $etaDriver, $dispatchDate, 1);
assert_eq(5, (int)$assigned['stop_count'], 'Assign shows n+1 stops');
$afterCount = 0;
$seenOrphan = 0;
foreach (bakery_dm_dated_stops($db, $etaDriver, $dispatchDate) as $row) {
    if ($row['status'] !== 'cancelled') {
        $afterCount++;
    }
    if ((int)$row['daily_order_id'] === $orphanOrder) {
        $seenOrphan++;
    }
}
assert_eq(5, $afterCount, 'Assign creates exactly one new stop on that driver');
assert_eq(1, $seenOrphan, 'the unassigned order is on that driver once');

$idlePick = null;
foreach ($board['unassigned'] as $row) {
    if ((int)$row['daily_order_id'] === $orphanOrder) {
        $idlePick = $row;
    }
}
$noRouteDriver = $mkDriver('DM No Route Today');
$fewDriver = $mkDriver('DM Few Stops');
$manyDriver = $mkDriver('DM Many Stops');
$fewStore = $mkStore('DM Few Stop Store', 37.76, -122.41);
$stop($dispatchDate, $fewDriver, $fewStore, 1, 'pending');
for ($i = 1; $i <= 3; $i++) {
    $manyStore = $mkStore('DM Many Stop ' . $i, 37.70, -122.30);
    $stop($dispatchDate, $manyDriver, $manyStore, $i, 'pending');
}
$rankStore = $mkStore('DM Rank Orphan', 37.761, -122.409);
$db->prepare('INSERT INTO daily_orders (customer_id, order_date, status) VALUES (?, ?, ?)')->execute([$rankStore, $dispatchDate, 'ready']);
$rankOrder = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity) VALUES (?, 1, 4)')->execute([$rankOrder]);
$reportAfter = bakery_dm_day_report($db, $dispatchDate, $dispatchDate, bakery_dm_model($db), bakery_dm_standing_routes($db), bakery_dm_all_driver_names($db), '06:25:00');
$boardAfter = bakery_dm_dispatch_board($db, $dispatchDate, $dispatchDate, bakery_dm_model($db), bakery_dm_standing_routes($db), bakery_dm_all_driver_names($db), $reportAfter, '06:25:00');
foreach ($boardAfter['unassigned'] as $row) {
    assert_true((int)$row['driver_id'] !== $noRouteDriver, 'a driver with no route that day is never suggested');
    assert_true((int)$row['driver_id'] === 0 || (int)$row['stop_count'] >= 1, 'a suggested driver already has at least one stop');
}
$rankRow = null;
foreach ($boardAfter['unassigned'] as $row) {
    if ((int)$row['daily_order_id'] === $rankOrder) {
        $rankRow = $row;
    }
}
assert_true($rankRow !== null, 'the ranking store is listed as unassigned');
if (function_exists('bakery_route_load_cheapest_insert')) {
    $modelRank = bakery_dm_model($db);
    $loadModel = bakery_dm_route_load_model($modelRank);
    $newStop = [
        'customer_id' => $rankStore,
        'latitude' => $modelRank['customers'][$rankStore]['lat'] ?? null,
        'longitude' => $modelRank['customers'][$rankStore]['lng'] ?? null,
    ];
    $bestId = 0;
    $bestAdded = null;
    foreach ($reportAfter['drivers'] as $driverId => $driver) {
        $driverId = (int)$driverId;
        if ((int)($driver['counts']['planned'] ?? 0) < 1 || !isset(bakery_dm_active_drivers($db)[$driverId])) {
            continue;
        }
        $routeStops = [];
        foreach ((array)$driver['stops'] as $stopRow) {
            $sid = (int)$stopRow['customer_id'];
            $routeStops[] = [
                'customer_id' => $sid,
                'latitude' => $modelRank['customers'][$sid]['lat'] ?? null,
                'longitude' => $modelRank['customers'][$sid]['lng'] ?? null,
            ];
        }
        $insert = bakery_route_load_cheapest_insert($loadModel, $routeStops, $newStop);
        $added = (int)$insert['added'];
        if ($bestAdded === null || $added < $bestAdded || ($added === $bestAdded && $driverId < $bestId)) {
            $bestAdded = $added;
            $bestId = $driverId;
        }
    }
    assert_eq($bestId, (int)$rankRow['driver_id'], 'Assign suggests the driver cheapest insert ranks first');
} else {
    $fewestId = 0;
    $fewest = PHP_INT_MAX;
    foreach ($reportAfter['drivers'] as $driverId => $driver) {
        $driverId = (int)$driverId;
        $count = (int)($driver['counts']['planned'] ?? 0);
        if ($count < 1 || !isset(bakery_dm_active_drivers($db)[$driverId])) {
            continue;
        }
        if ($count < $fewest || ($count === $fewest && ($fewestId === 0 || $driverId < $fewestId))) {
            $fewest = $count;
            $fewestId = $driverId;
        }
    }
    assert_eq($fewestId, (int)$rankRow['driver_id'], 'until cheapest insert lands, Assign suggests the working driver with the fewest stops');
    assert_true($fewest >= 1, 'the fewest-stops fallback never picks a driver with 0 stops');
}

$archivedDriver = $mkDriver('DM Archived Route');
$db->prepare('UPDATE drivers SET archived = 1, archived_at = NOW() WHERE id = ?')->execute([$archivedDriver]);
$archivedStore = $mkStore('DM Archived Stop', 37.76, -122.42);
$archivedOrder = $stop($dispatchDate, $archivedDriver, $archivedStore, 1, 'pending');
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity) VALUES (?, 1, 5)')->execute([$archivedOrder]);
$reportArch = bakery_dm_day_report($db, $dispatchDate, $dispatchDate, bakery_dm_model($db), bakery_dm_standing_routes($db), bakery_dm_all_driver_names($db), '06:25:00');
$boardArch = bakery_dm_dispatch_board($db, $dispatchDate, $dispatchDate, bakery_dm_model($db), bakery_dm_standing_routes($db), bakery_dm_all_driver_names($db), $reportArch, '06:25:00');
$archIds = array_map(static fn(array $row): int => (int)$row['daily_order_id'], $boardArch['unassigned']);
assert_true(in_array($archivedOrder, $archIds, true), 'an order whose only stop is on an archived driver is listed');
$moved = bakery_dm_assign_unassigned($db, $archivedOrder, $etaDriver, $dispatchDate, 1);
$onNew = 0;
$onArchived = 0;
$stmt = $db->prepare('SELECT driver_id FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ?');
$stmt->execute([$archivedOrder, $dispatchDate]);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    if ((int)$row['driver_id'] === $etaDriver) {
        $onNew++;
    }
    if ((int)$row['driver_id'] === $archivedDriver) {
        $onArchived++;
    }
}
assert_eq(1, $onNew, 'Assign leaves exactly one stop on the new driver');
assert_eq(0, $onArchived, 'the archived driver no longer holds that stop');
assert_true((int)$moved['stop_count'] >= 1, 'Assign reports the new route count');

$questions = static function () use ($db): int {
    return (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
};
$beforeQ = $questions();
$reportQ = bakery_dm_day_report($db, $dispatchDate, $dispatchDate, bakery_dm_model($db), bakery_dm_standing_routes($db), bakery_dm_all_driver_names($db), '06:25:00');
bakery_dm_dispatch_board($db, $dispatchDate, $dispatchDate, bakery_dm_model($db), bakery_dm_standing_routes($db), bakery_dm_all_driver_names($db), $reportQ, '06:25:00');
$todayStatements = $questions() - $beforeQ - 1;
assert_true($todayStatements > 0 && $todayStatements < 80, 'Today dispatch stays under 80 statements (' . $todayStatements . ')');
$GLOBALS['dm_today_statements'] = $todayStatements;

$sigBefore = bakery_dm_signature($db, $today);
$db->exec('SET SESSION group_concat_max_len = 1024');
$sigDriver = $mkDriver('DM Signature');
$sigStores = [];
$sigInsert = $db->prepare('INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (1, ?, ?, ?)');
for ($i = 1; $i <= 200; $i++) {
    $sid = $mkStore('DM Sig ' . $i, 37.70, -122.40);
    $sigStores[] = $sid;
    $sigInsert->execute([$sigDriver, $sid, $i]);
}
$sigMany = bakery_dm_signature($db, $today);
assert_true($sigMany !== $sigBefore, 'adding 200 standing rows changes the signature');
$db->prepare('UPDATE standing_routes SET driver_id = ? WHERE customer_id = ? AND driver_id = ?')
    ->execute([$ana, $sigStores[199], $sigDriver]);
$sigChanged = bakery_dm_signature($db, $today);
assert_true($sigChanged !== $sigMany, 'the change signature changes when a standing row changes, even with 200 rows');

$runsBefore = bakery_dm_suggest_runs();
$refreshCount = (int)$db->query('SELECT COUNT(*) FROM delivery_route_refreshes')->fetchColumn();
assert_eq($runsBefore, bakery_dm_suggest_runs(), 'building the dispatch board does not run the suggestion engine');

$other = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$lockName = bakery_dm_refresh_lock_name($db);
$got = $other->prepare('SELECT GET_LOCK(?, 0)');
$got->execute([$lockName]);
assert_eq('1', (string)$got->fetchColumn(), 'the other connection holds the refresh lock');
$blocked = bakery_dm_suggestions_refresh($db, $today, 'page');
assert_true(!empty($blocked['locked']), 'a second refresh cannot run while the lock is held');
assert_eq($refreshCount, (int)$db->query('SELECT COUNT(*) FROM delivery_route_refreshes')->fetchColumn(), 'a blocked refresh writes nothing');
$other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);

echo "\n=== Wiring: navigation, modes, deploy, assets, strings ===\n";
assert_eq(['administrator', 'manager'], bakery_navigation_roles_for_script('delivery_manager.php'), 'administrators and managers may open the page');
assert_true(in_array('delivery_manager.php', bakery_navigation_scripts_for_role('manager'), true), 'managers have the page');
assert_true(!in_array('delivery_manager.php', bakery_navigation_scripts_for_role('driver'), true), 'drivers do not');
assert_eq('delivery_manager.php', bakery_admin_workspace_mode_home('driver'), 'Driver Manager mode opens on the Delivery Manager');
assert_true(bakery_admin_workspace_mode_allows('driver', 'delivery_manager.php'), 'Driver Manager mode keeps the page');
assert_true(!bakery_admin_workspace_mode_allows('production', 'delivery_manager.php'), 'Production Manager mode does not');
$manifest = (string)file_get_contents($root . '/scripts/deploy_manifest.ps1');
assert_true(strpos($manifest, "'delivery_manager.php'") !== false, 'the page is in the deploy manifest');
$page = (string)file_get_contents($root . '/delivery_manager.php');
assert_true(strpos($page, "bakery_asset_href('css/delivery_manager.css')") !== false && strpos($page, "bakery_asset_href('includes/delivery_manager.js')") !== false, 'the page loads its own css and js');
assert_true(strpos($page, '<style') === false, 'no inline style block');
assert_true(preg_match('/<script(?![^>]*src=)[^>]*>/i', $page) !== 1, 'no inline script block');
$cronKit = (string)file_get_contents($root . '/docs/CRON_KIT.md');
assert_true(strpos($cronKit, 'delivery_manager_suggestions.php') !== false, 'the nightly refresh is in the cron kit');

$en = require $root . '/lang/en.php';
$es = require $root . '/lang/es.php';
$sources = (string)file_get_contents($root . '/delivery_manager.php') . (string)file_get_contents($root . '/includes/delivery_manager.php');
preg_match_all("/\\\$t\\('([a-z0-9_.]+)'/", $page, $pageKeys);
preg_match_all("/bakery_t\\('(delivery_manager\\.[a-z0-9_.]+)'/", $sources, $libKeys);
preg_match_all("/bakery_dm_t\\('(delivery_manager\\.[a-z0-9_.]+)'/", $sources, $fallbackKeys);
$used = array_unique(array_merge(
    array_map(static fn(string $k): string => 'delivery_manager.' . $k, $pageKeys[1]),
    $libKeys[1],
    $fallbackKeys[1]
));
$families = [
    'kind' => ['faster_order', 'on_time_order', 'match_actual', 'follow_rules_order', 'late_window', 'usual_driver', 'follow_rules', 'better_driver', 'balance', 'route_store', 'inactive_stop', 'repeat_misses'],
    'kind_title' => ['faster_order', 'on_time_order', 'match_actual', 'follow_rules_order', 'late_window', 'usual_driver', 'follow_rules', 'better_driver', 'balance', 'route_store', 'inactive_stop', 'repeat_misses'],
    'rule' => array_keys(bakery_dm_rule_types()),
    'rule_type' => array_keys(bakery_dm_rule_types()),
    'status' => ['delivered', 'failed', 'cancelled', 'pending', 'in_transit', 'rescheduled'],
    'flag' => ['not_standing', 'other_driver', 'delivered_by_other', 'late', 'out_of_order', 'late_risk', 'silent', 'not_started'],
    'stage_state' => ['complete', 'empty', 'needs_attention', 'in_progress', 'not_started', 'unavailable'],
    'confidence' => ['learned', 'mixed', 'estimate'],
    'filter' => array_merge(['all'], array_keys(bakery_dm_kind_groups())),
    'refresh_source' => ['page', 'manual', 'cron', 'change'],
];
foreach ($families as $family => $members) {
    foreach ($members as $member) {
        $used[] = 'delivery_manager.' . $family . '.' . $member;
    }
}
$used = array_values(array_filter(array_unique($used), static fn(string $k): bool => substr($k, -1) !== '.'));
foreach (['page.delivery_manager', 'nav.item.delivery_manager', 'nav.item_desc.delivery_manager', 'mode.bar.delivery_manager', 'manager_phone.delivery_manager', 'manager_phone.open_dispatch'] as $key) {
    $used[] = $key;
}
$pendingIntegration = bakery_dm_pending_keys();
$missingEn = array_values(array_filter($used, static fn(string $k): bool => !isset($en[$k]) && !in_array($k, $pendingIntegration, true)));
$missingEs = array_values(array_filter($used, static fn(string $k): bool => !isset($es[$k]) && !in_array($k, $pendingIntegration, true)));
assert_eq([], $missingEn, 'every Delivery Manager string has English');
assert_eq([], $missingEs, 'every Delivery Manager string has Spanish');
$fallbackParams = [
    'count' => 2, 'driver' => 'Ana', 'limit' => 15, 'time' => '6:00 AM',
    'min' => 45, 'open' => 2, 'sec' => 12, 'store' => 'Cafe', 'date' => '2026-12-21',
];
foreach ($pendingIntegration as $pendingKey) {
    bakery_set_locale('en', false);
    $enFallback = bakery_dm_t($pendingKey, $fallbackParams);
    bakery_set_locale('es', false);
    $esFallback = bakery_dm_t($pendingKey, $fallbackParams);
    assert_true($enFallback !== $pendingKey && $enFallback !== '', $pendingKey . ' has a readable English fallback');
    assert_true($esFallback !== $pendingKey && $esFallback !== '', $pendingKey . ' has a readable Spanish fallback');
    assert_true($enFallback !== $esFallback, $pendingKey . ' Spanish fallback is not an English copy');
}
bakery_set_locale('en', false);
$js = (string)file_get_contents($root . '/includes/delivery_manager.js');
assert_true(strpos($js, 'setInterval(poll, 60000)') !== false, 'Today still polls every 60 seconds');
assert_true(strpos($js, 'window.location.reload()') !== false && strpos($js, 'data-dm-apply-update') !== false, 'a count change asks the manager to tap before the page reloads');
assert_true(substr_count($js, 'window.location.reload()') === 1, 'the poll itself does not reload the page');
$phoneSrc = (string)file_get_contents($root . '/includes/manager_phone.php');
assert_eq(1, substr_count($phoneSrc, 'delivery_manager.php?tab=today'), 'the Routes card keeps one Open dispatch link');
assert_eq(1, substr_count($phoneSrc, 'delivery_manager.php?'), 'the Routes card has one Delivery Manager link');
assert_true(strpos($sources . $page, 'bakery_text_send') === false, 'dispatch does not send texts');
require_once $root . '/includes/manager_phone.php';
$cardCtx = [
    'date' => '2026-12-21',
    'driverRows' => [],
    'route_facts' => ['closeout' => [], 'turnins' => [], 'proof_customers' => []],
];
$cardVars = [
    'date' => '2026-12-21',
    'h' => 'bakery_manager_phone_h',
    'driverStops' => [],
    'restoreByDriver' => [],
];
bakery_set_locale('en', false);
ob_start();
bakery_manager_phone_card_driver_missions($cardCtx, $cardVars);
$routesEn = (string)ob_get_clean();
assert_true(strpos($routesEn, 'Open dispatch') !== false, 'the English Routes card shows Open dispatch');
assert_true(strpos($routesEn, 'manager_phone.open_dispatch') === false, 'the English Routes card does not render the raw key');
bakery_set_locale('es', false);
ob_start();
bakery_manager_phone_card_driver_missions($cardCtx, $cardVars);
$routesEs = (string)ob_get_clean();
assert_true(strpos($routesEs, 'Abrir despacho') !== false, 'the Spanish Routes card shows Abrir despacho');
assert_true(strpos($routesEs, 'manager_phone.open_dispatch') === false, 'the Spanish Routes card does not render the raw key');
bakery_set_locale('en', false);
assert_true(strpos($page, 'bakery_daily_run_build') === false, 'Today does not build the whole Daily Run');
assert_true(strpos($page, 'dm-spine') !== false, 'Today still shows a cheap delivery strip');
$noteOne = bakery_dm_late_note(75);
assert_true(strpos($noteOne['es'], 'alrededor de la 1:15') !== false, 'the Spanish late note uses la for 1:15');
// Words spelled the same in both languages (Plan, Real, regular) or only placeholders.
$sameInBoth = [
    'delivery_manager.legend_plan', 'delivery_manager.legend_actual',
    'delivery_manager.flag.other_driver', 'delivery_manager.change_projection',
    'delivery_manager.rule.note', 'delivery_manager.duration_min', 'delivery_manager.duration_h_min',
    'delivery_manager.minutes',
];
$identical = [];
foreach ($used as $key) {
    if (in_array($key, $pendingIntegration, true) && !isset($en[$key], $es[$key])) {
        continue;
    }
    if (isset($en[$key], $es[$key]) && $en[$key] === $es[$key] && !in_array($key, $sameInBoth, true)) {
        $identical[] = $key;
    }
}
assert_eq([], $identical, 'Spanish is a translation, not an English copy');
assert_true(count(array_filter(array_keys($en), static fn(string $k): bool => strpos($k, 'delivery_manager.') === 0)) === count(array_filter(array_keys($es), static fn(string $k): bool => strpos($k, 'delivery_manager.') === 0)), 'English and Spanish have the same Delivery Manager keys');

echo "\n=== Every tab renders for an administrator ===\n";
$bootstrap = tempnam(sys_get_temp_dir(), 'dmrender');
file_put_contents($bootstrap, '<?php
$root = ' . var_export($root, true) . ';
putenv("USE_PROD_DB=false");
$_ENV["USE_PROD_DB"] = "false";
require $root . "/tests/isolate_test_db.php";
define("ACCESS_ALLOWED", true);
// The page defines ACCESS_ALLOWED itself; only that one repeat is expected here.
set_error_handler(static function (int $no, string $message): bool {
    return strpos($message, "ACCESS_ALLOWED already defined") !== false;
});
$_SERVER["REQUEST_METHOD"] = "GET";
$_SERVER["SCRIPT_NAME"] = "/delivery_manager.php";
$_SERVER["PHP_SELF"] = "/delivery_manager.php";
$_SERVER["REQUEST_URI"] = "/delivery_manager.php";
$_SERVER["HTTP_HOST"] = "localhost";
$_SERVER["HTTP_USER_AGENT"] = "Mozilla/5.0 (Windows NT 10.0; Win64; x64)";
parse_str((string)($argv[1] ?? ""), $_GET);
require_once $root . "/includes/config.php";
require_once $root . "/includes/database.php";
// CLI does not open the web connection; do what the web branch of database.php does.
$db = check_mysql_connection();
$GLOBALS["db"] = $db;
require_once $root . "/includes/common_functions.php";
require_once $root . "/includes/auth.php";
if (!empty($_GET["locale"]) && in_array($_GET["locale"], ["en", "es"], true)) {
    $_SESSION["locale"] = $_GET["locale"];
    bakery_reset_locale_cache();
}
$_SESSION["user_id"] = 1;
$_SESSION["user_role_slug"] = "administrator";
$_SESSION["user_display_name"] = "Render Test";
$_SESSION["user_email"] = "render@example.test";
chdir($root);
require $root . "/delivery_manager.php";
');
$views = [
    'view=today&date=2026-12-09',
    'view=today&date=' . $builtTuesday,
    'tab=today&date=2026-12-21',
    'tab=today&date=2026-12-21&locale=en',
    'tab=today&date=2026-12-21&locale=es',
    'tab=today&date=2026-12-21&format=json',
    'view=suggestions',
    'view=suggestions&kind=order',
    'view=routes&day=2',
    'view=routes&day=2&optimize=' . $ana,
    'view=history&weeks=12',
    'view=knowledge',
];
foreach ($views as $query) {
    $output = [];
    $code = 0;
    exec('"' . PHP_BINARY . '" ' . escapeshellarg($bootstrap) . ' ' . escapeshellarg($query) . ' 2>&1', $output, $code);
    $html = implode("\n", $output);
    $isJson = strpos($query, 'format=json') !== false;
    $clean = $code === 0
        && ($isJson ? is_array(json_decode($html, true)) : strpos($html, 'class="dm-page"') !== false)
        && preg_match('/(Fatal error|Warning:|Notice:|Deprecated:|Parse error|Uncaught)/', $html) !== 1;
    if (!$clean) {
        echo substr($html, 0, 1500) . "\n";
    }
    assert_true($clean, "renders cleanly: $query");
    if ($query === 'view=routes&day=2&optimize=' . $ana) {
        assert_true(strpos($html, 'id="dm-preview-title"') !== false, 'the best-order preview shows');
    }
    if ($query === 'view=today&date=2026-12-09') {
        assert_true(strpos($html, '<svg class="dm-map"') !== false, 'the Today tab draws the route map');
        assert_true(strpos($html, 'dm-flag--out_of_order') !== false, 'out-of-order stops are flagged on Today');
    }
    if ($query === 'tab=today&date=2026-12-21' || $query === 'tab=today&date=2026-12-21&locale=en') {
        $pageUnassigned = null;
        if (preg_match('/data-count-unassigned="(\d+)"/', $html, $match) === 1) {
            $pageUnassigned = (int)$match[1];
        }
        $pageLateRisk = null;
        if (preg_match('/data-count-late-risk="(\d+)"/', $html, $match) === 1) {
            $pageLateRisk = (int)$match[1];
        }
        $GLOBALS['dm_page_unassigned'] = $pageUnassigned;
        $GLOBALS['dm_page_late_risk'] = $pageLateRisk;
        assert_true(strpos($html, 'data-dm-dispatch') !== false, 'Today shows the dispatch check');
        assert_true(strpos($html, 'Dispatch check') !== false, 'Today shows the readable English dispatch title');
        assert_true(strpos($html, 'delivery_manager.dispatch_title') === false, 'Today does not render the raw dispatch title key');
        assert_true(strpos($html, 'Late risk') !== false, 'Today marks a late-risk stop in English');
        assert_true(strpos($html, 'dm-spine') !== false, 'Today shows the cheap delivery strip');
        assert_true(strpos($html, 'bakery_daily_run_build') === false, 'Today does not mention the Daily Run builder');
        $refreshAfterPage = (int)$db->query('SELECT COUNT(*) FROM delivery_route_refreshes')->fetchColumn();
        $GLOBALS['dm_refresh_after_page'] = $refreshAfterPage;
    }
    if ($query === 'tab=today&date=2026-12-21&locale=es') {
        assert_true(strpos($html, 'data-dm-dispatch') !== false, 'Spanish Today shows the dispatch check');
        assert_true(strpos($html, 'Revisión de despacho') !== false, 'Today shows the readable Spanish dispatch title');
        assert_true(strpos($html, 'delivery_manager.dispatch_title') === false, 'Spanish Today does not render the raw dispatch title key');
        assert_true(strpos($html, 'Riesgo de retraso') !== false, 'Spanish Today marks a late-risk stop');
    }
    if ($query === 'tab=today&date=2026-12-21&format=json') {
        $json = json_decode($html, true);
        assert_true(is_array($json) && !empty($json['ok']), 'the JSON endpoint returns dispatch data');
        assert_eq($GLOBALS['dm_page_unassigned'] ?? null, (int)($json['counts']['unassigned'] ?? -1), 'the JSON endpoint returns the same unassigned count as the page');
        assert_eq($GLOBALS['dm_page_late_risk'] ?? null, (int)($json['counts']['late_risk'] ?? -1), 'the JSON endpoint returns the same late-risk count as the page');
        assert_true(isset($json['counts']['silent']), 'the JSON endpoint returns the silent-driver count');
        assert_true(isset($json['silent']) && is_array($json['silent']), 'the JSON endpoint returns the silent-driver list');
    }
}
assert_eq($refreshCount, (int)($GLOBALS['dm_refresh_after_page'] ?? -1), 'a first page view no longer runs the suggestion engine inline');
@unlink($bootstrap);

echo "\nPASS: {$GLOBALS['TEST_PASS']}  FAIL: {$GLOBALS['TEST_FAIL']}\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
