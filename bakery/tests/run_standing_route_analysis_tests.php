<?php
/**
 * Standing route store analysis — decide + save.
 * Usage: php tests/run_standing_route_analysis_tests.php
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

$_SESSION['user_id'] = 1;
$_SESSION['user_email'] = 'standing-route-analysis@example.test';
$_SESSION['user_display_name'] = 'Standing Route Analysis';
$_SESSION['user_role_slug'] = 'administrator';

$names = ['marcos' => 4, 'sergio' => 1, 'laura' => 2, 'marisol' => 6, 'juan' => 7];

echo "\n=== Decide: usual driver vs standing ===\n";
$sergioUsual = [['driver_id' => 1, 'name' => 'Sergio', 'visits' => 3]];
$add = bakery_standing_route_decide(null, $sergioUsual, 5, 'Daly City/San Mateo', true, 7, $names);
assert_eq('add', $add['status'], 'Friday Daly leftover with usual Sergio is add');
assert_eq(1, $add['suggest_driver_id'], 'suggest Sergio');
assert_true($add['applyable'], 'add is applyable');

$match = bakery_standing_route_decide(1, $sergioUsual, 5, 'Daly City/San Mateo', true, 7, $names);
assert_eq('match', $match['status'], 'standing Sergio matches usual');
assert_true(!$match['applyable'], 'match is not applyable');

$change = bakery_standing_route_decide(4, $sergioUsual, 5, 'Daly City/San Mateo', true, 7, $names);
assert_eq('change', $change['status'], 'standing Marcos vs usual Sergio is change');
assert_eq(1, $change['suggest_driver_id'], 'change still suggests Sergio');

echo "\n=== Decide: fuzzy Mission and cover fill ===\n";
$split = bakery_standing_route_decide(null, [
    ['driver_id' => 2, 'name' => 'Laura', 'visits' => 2],
    ['driver_id' => 4, 'name' => 'Marcos', 'visits' => 2],
], 2, 'Mission', true, 7, $names);
assert_eq('ask', $split['status'], 'Tuesday Mission split is ask');
assert_true(!$split['applyable'], 'do not auto-lock Tuesday Mission');

$fillStamp = 'SRFill ' . substr(bin2hex(random_bytes(4)), 0, 8);
$db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute([$fillStamp . ' Cover']);
$fillDriver = (int)$db->lastInsertId();
$db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute([$fillStamp . ' Juan Regular']);
$namedJuanDriver = (int)$db->lastInsertId();
$db->prepare('INSERT INTO customers (name, zone, is_active) VALUES (?, ?, 1)')->execute([$fillStamp . ' Store', 'Mission']);
$fillCustomer = (int)$db->lastInsertId();
bakery_ensure_standing_routes_order_column($db);
$db->prepare('INSERT INTO standing_routes (driver_id, customer_id, day_of_week, route_order) VALUES (?, ?, 1, 1)')
    ->execute([$namedJuanDriver, $fillCustomer]);
$fillDay = new DateTimeImmutable('yesterday');
while ((int)$fillDay->format('N') !== 2) {
    $fillDay = $fillDay->modify('-1 day');
}
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)")
    ->execute([$fillCustomer, $fillDay->format('Y-m-d')]);
$fillOrderId = (int)$db->lastInsertId();
$db->prepare(
    "INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
     VALUES (?, ?, ?, 1, 'delivered')"
)->execute([$fillOrderId, $fillDriver, $fillDay->format('Y-m-d')]);
bakery_standing_zone_fallback_reset();
$fillIds = bakery_standing_route_fill_driver_ids($db);
assert_true(in_array($fillDriver, $fillIds, true), 'a driver with deliveries and no standing routes is a cover driver');
assert_true(!in_array($namedJuanDriver, $fillIds, true), 'a driver named Juan who holds standing routes is not a cover driver');
$fillNames = [];
foreach (bakery_get_drivers($db) as $driver) {
    $fillNames[strtolower((string)$driver['name'])] = (int)$driver['id'];
}
$fill = bakery_standing_route_decide(null, [
    ['driver_id' => $fillDriver, 'name' => $fillStamp . ' Cover', 'visits' => 4],
], 2, 'Mission', true, $fillIds, $fillNames);
assert_eq('fill', $fill['status'], 'a cover driver who is usual is fill, not standing');
assert_true(!$fill['applyable'], 'a cover driver is not written to standing');
$namedUsual = bakery_standing_route_decide(null, [
    ['driver_id' => $namedJuanDriver, 'name' => $fillStamp . ' Juan Regular', 'visits' => 4],
], 5, 'Daly City/San Mateo', true, $fillIds, $fillNames);
assert_eq('add', $namedUsual['status'], 'a driver named Juan with standing routes can still be suggested');
assert_eq($namedJuanDriver, $namedUsual['suggest_driver_id'], 'the standing Juan driver is the usual suggestion');

echo "\n=== Decide: zone fallback ===\n";
$zoneStamp = 'SRZone ' . substr(bin2hex(random_bytes(4)), 0, 8);
$db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute([$zoneStamp . ' East']);
$zoneEastDriver = (int)$db->lastInsertId();
$db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute([$zoneStamp . ' Other']);
$zoneOtherDriver = (int)$db->lastInsertId();
$zoneCustomers = [];
foreach (['A', 'B', 'C'] as $letter) {
    $db->prepare('INSERT INTO customers (name, zone, is_active) VALUES (?, ?, 1)')
        ->execute([$zoneStamp . ' ' . $letter, 'East Bay']);
    $zoneCustomers[$letter] = (int)$db->lastInsertId();
}
bakery_ensure_standing_routes_order_column($db);
$db->prepare('INSERT INTO standing_routes (driver_id, customer_id, day_of_week, route_order) VALUES (?, ?, 1, 1)')
    ->execute([$zoneEastDriver, $zoneCustomers['A']]);
$db->prepare('INSERT INTO standing_routes (driver_id, customer_id, day_of_week, route_order) VALUES (?, ?, 1, 1)')
    ->execute([$zoneOtherDriver, $zoneCustomers['C']]);
$zoneHistoryIds = [];
$zoneDay = new DateTimeImmutable('yesterday');
while ((int)$zoneDay->format('N') !== 1) {
    $zoneDay = $zoneDay->modify('-1 day');
}
$insertZoneVisit = static function (int $customerId, int $driverId, string $date) use ($db, &$zoneHistoryIds): void {
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)")
        ->execute([$customerId, $date]);
    $orderId = (int)$db->lastInsertId();
    $zoneHistoryIds[] = $orderId;
    $db->prepare(
        "INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, 1, 'delivered')"
    )->execute([$orderId, $driverId, $date]);
};
$mondayA = $zoneDay->format('Y-m-d');
$mondayB = $zoneDay->modify('-7 days')->format('Y-m-d');
$mondayC = $zoneDay->modify('-14 days')->format('Y-m-d');
$insertZoneVisit($zoneCustomers['A'], $zoneEastDriver, $mondayA);
$insertZoneVisit($zoneCustomers['B'], $zoneEastDriver, $mondayB);
$insertZoneVisit($zoneCustomers['C'], $zoneOtherDriver, $mondayC);
bakery_standing_zone_fallback_reset();
$zonePick = bakery_standing_zone_fallback_driver(1, 'East Bay', $db);
assert_eq($zoneEastDriver, (int)($zonePick['id'] ?? 0), 'Monday East Bay fallback is the driver who served that zone most');
assert_eq(2, (int)($zonePick['visits'] ?? 0), 'the winning driver has two Monday East Bay visits');

$zoneNames = [];
foreach (bakery_get_drivers($db) as $driver) {
    $zoneNames[strtolower((string)$driver['name'])] = (int)$driver['id'];
}
$mon = bakery_standing_route_decide(null, [], 1, 'East Bay', true, null, $zoneNames);
assert_eq($zoneEastDriver, $mon['suggest_driver_id'], 'Monday East Bay leftover uses the data-driven zone driver');
assert_eq('standing_routes.reason_zone', $mon['reason_key'], 'zone fallback reason');
assert_eq('add', $mon['status'], 'zone fallback with demand is add');

$srcAnalysis = (string)file_get_contents($root . '/includes/standing_route_analysis.php');
assert_true(!preg_match('/\b(marcos|sergio|marisol|laura|juan)\b/i', $srcAnalysis), 'zone fallback source has no hard-coded driver first names');
assert_true(strpos($srcAnalysis, 'bakery_standing_route_fill_driver_ids') !== false, 'fill exclusion uses the data-driven cover-driver list');

echo "\n=== Decide: zone fallback only where there is demand ===\n";
$quiet = bakery_standing_route_decide(null, [], 1, 'East Bay', false, null, $zoneNames);
assert_eq('empty', $quiet['status'], 'no orders and no deliveries that day: no zone suggestion');
assert_eq(null, $quiet['suggest_driver_id'], 'quiet day suggests nobody');
assert_true(!$quiet['applyable'], 'quiet day is not applyable');

$quietStanding = bakery_standing_route_decide($zoneOtherDriver, [], 1, 'East Bay', false, null, $zoneNames);
assert_eq('keep', $quietStanding['status'], 'standing on a quiet day is kept, not switched by zone');

$oneVisit = bakery_standing_route_decide(null, [['driver_id' => $zoneOtherDriver, 'name' => 'Other', 'visits' => 1]], 1, 'East Bay', false, null, $zoneNames);
assert_eq('add', $oneVisit['status'], 'one delivery that day still lets the zone suggest');
assert_eq($zoneEastDriver, $oneVisit['suggest_driver_id'], 'Monday East Bay zone is the driver who served it most');

echo "\n=== Decide: a standing driver who delivers is not overruled by zone ===\n";
$splitStanding = bakery_standing_route_decide($zoneOtherDriver, [
    ['driver_id' => $zoneOtherDriver, 'name' => 'Other', 'visits' => 3],
    ['driver_id' => $zoneEastDriver, 'name' => 'East', 'visits' => 3],
], 1, 'East Bay', true, null, $zoneNames);
assert_eq('keep', $splitStanding['status'], 'standing driver drove half the visits: keep, no zone switch');
assert_true(!$splitStanding['applyable'], 'no switch offered');

$zoneAgrees = bakery_standing_route_decide($zoneEastDriver, [
    ['driver_id' => $zoneEastDriver, 'name' => 'East', 'visits' => 1],
    ['driver_id' => $zoneOtherDriver, 'name' => 'Other', 'visits' => 1],
], 1, 'East Bay', true, null, $zoneNames);
assert_eq('match', $zoneAgrees['status'], 'zone agrees with a standing driver who delivers: match');

echo "\n=== Decide: archived drivers are never suggested ===\n";
$active = ['marcos' => 4, 'sergio' => 1, 'laura' => 2, 'marisol' => 6];
$wed = new DateTimeImmutable('yesterday');
while ((int)$wed->format('N') !== 3) {
    $wed = $wed->modify('-1 day');
}
$db->prepare('INSERT INTO customers (name, zone, is_active) VALUES (?, ?, 1)')->execute([$zoneStamp . ' Mission', 'Mission']);
$missionCustomer = (int)$db->lastInsertId();
$insertZoneVisit($missionCustomer, $zoneEastDriver, $wed->format('Y-m-d'));
$insertZoneVisit($missionCustomer, $zoneEastDriver, $wed->modify('-7 days')->format('Y-m-d'));
bakery_standing_zone_fallback_reset();
$active = [];
foreach (bakery_get_drivers($db) as $driver) {
    $active[strtolower((string)$driver['name'])] = (int)$driver['id'];
}
$archivedUsual = bakery_standing_route_decide(null, [['driver_id' => 7, 'name' => 'Juan', 'visits' => 3]], 3, 'Mission', true, null, $active);
assert_true($archivedUsual['usual_archived'], 'usual driver flagged archived');
assert_true((int)$archivedUsual['suggest_driver_id'] !== 7, 'archived usual driver is not suggested');
assert_eq($zoneEastDriver, $archivedUsual['suggest_driver_id'], 'Wednesday Mission falls to the zone driver instead');

$archivedNoZone = bakery_standing_route_decide(null, [['driver_id' => 7, 'name' => 'Juan', 'visits' => 3]], 2, 'Mission', false, null, $active);
assert_eq('ask', $archivedNoZone['status'], 'archived usual with no zone answer asks a person');
assert_eq('standing_routes.reason_usual_archived', $archivedNoZone['reason_key'], 'reason names the archived driver');
assert_true(!$archivedNoZone['applyable'], 'nothing to apply');

echo "\n=== Save standing route ===\n";
$stamp = 'SRAnal ' . substr(bin2hex(random_bytes(4)), 0, 8);
$db->prepare('INSERT INTO customers (name, zone, is_active) VALUES (?, ?, 1)')->execute([$stamp, 'Centro']);
$customerId = (int)$db->lastInsertId();
assert_true($customerId > 0, 'test customer inserted');

$driverId = (int)$db->query("SELECT id FROM drivers ORDER BY id LIMIT 1")->fetchColumn();
assert_true($driverId > 0, 'fixture has a driver');

$_SERVER['REQUEST_URI'] = '/standing_routes.php';
$auditCount = static function (int $customerId) use ($db): int {
    $stmt = $db->prepare("SELECT COUNT(*) FROM field_audit WHERE entity_type = 'standing_route' AND entity_id = ?");
    $stmt->execute([$customerId]);
    return (int)$stmt->fetchColumn();
};
$beforeAudit = $auditCount($customerId);
bakery_standing_route_save($db, $customerId, $driverId, 1);
$stmt = $db->prepare('SELECT driver_id FROM standing_routes WHERE customer_id = ? AND day_of_week = 1');
$stmt->execute([$customerId]);
assert_eq($driverId, (int)$stmt->fetchColumn(), 'Monday standing saved');
assert_eq($beforeAudit + 1, $auditCount($customerId), 'adding a standing driver writes one audit row');

$secondDriver = (int)$db->query('SELECT id FROM drivers WHERE id <> ' . (int)$driverId . ' ORDER BY id LIMIT 1')->fetchColumn();
assert_true($secondDriver > 0, 'fixture has a second driver');
bakery_standing_route_save($db, $customerId, $secondDriver, 1);
assert_eq($beforeAudit + 2, $auditCount($customerId), 'changing the standing driver writes one more audit row');
$lastMove = $db->prepare("SELECT old_value, new_value FROM field_audit WHERE entity_type = 'standing_route' AND entity_id = ? ORDER BY id DESC LIMIT 1");
$lastMove->execute([$customerId]);
$moveRow = $lastMove->fetch(PDO::FETCH_ASSOC) ?: [];
$oldMove = json_decode((string)($moveRow['old_value'] ?? ''), true) ?: [];
$newMove = json_decode((string)($moveRow['new_value'] ?? ''), true) ?: [];
assert_eq($driverId, (int)($oldMove['driver_id'] ?? 0), 'the audit row keeps the old driver');
assert_eq($secondDriver, (int)($newMove['driver_id'] ?? 0), 'the audit row keeps the new driver');
$actorName = (string)$db->query('SELECT display_name FROM users WHERE id = 1')->fetchColumn();
assert_true($actorName !== '', 'fixture user 1 has a display name');
$lastChanges = bakery_standing_route_last_changes($db, $customerId);
$lastLabel = (string)($lastChanges[$customerId][1]['label'] ?? '');
assert_true(strpos($lastLabel, 'Moved from ') === 0, 'the last-change label starts with Moved from');
assert_true(strpos($lastLabel, ' to ') !== false, 'the last-change label says who the store moved to');
assert_true(strpos($lastLabel, $actorName) !== false, 'the last-change label names the person who made the change');
assert_true((bool)preg_match('/\d{1,2}:\d{2}/', $lastLabel), 'the last-change label carries the time of the change');
assert_eq($actorName, (string)($lastChanges[$customerId][1]['actor_name'] ?? ''), 'the last-change row keeps the actor display name');

bakery_standing_route_save($db, $customerId, $secondDriver, 1);
assert_eq($beforeAudit + 2, $auditCount($customerId), 'saving the same driver writes no audit row');

bakery_standing_route_save($db, $customerId, 0, 1);
$stmt->execute([$customerId]);
assert_eq(false, $stmt->fetchColumn(), 'clearing driver removes standing row');

echo "\n=== Store analysis: one store, archived standing driver ===\n";
if (bakery_drivers_support_archive_column($db)) {
    $db->prepare('INSERT INTO drivers (name, archived) VALUES (?, 1)')->execute(['Gone ' . $stamp]);
    $goneId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO standing_routes (driver_id, customer_id, day_of_week) VALUES (?, ?, 2)')->execute([$goneId, $customerId]);
    $one = bakery_standing_route_store_analysis($db, $customerId);
    assert_eq(1, count($one['stores']), 'scoped analysis returns just that store');
    assert_eq($customerId, (int)($one['stores'][0]['id'] ?? 0), 'scoped analysis is the requested store');
    $cell = $one['stores'][0]['days'][2] ?? [];
    assert_true(!empty($cell['standing_archived']), 'standing on an archived driver is flagged');
    assert_eq('change', $cell['status'] ?? '', 'archived standing needs a new driver');
    assert_eq('standing_routes.reason_standing_archived', $cell['reason_key'] ?? '', 'reason says the driver is archived');
    assert_eq('Gone ' . $stamp, $one['driver_names'][$goneId] ?? null, 'archived driver keeps its name');
    $offered = array_map(static function ($d) { return (int)$d['id']; }, $one['drivers']);
    assert_true(!in_array($goneId, $offered, true), 'archived driver is not offered in the dropdown list');
    assert_eq(0, bakery_standing_route_apply_suggestions($db, $customerId), 'apply never writes an archived driver');
    $db->prepare('DELETE FROM standing_routes WHERE customer_id = ?')->execute([$customerId]);
    $db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$goneId]);
    $gone = bakery_standing_route_store_analysis($db, $customerId);
    assert_eq(0, count($gone['stores']), 'a store with no standing, orders or history drops out of the scoped analysis');
} else {
    echo "SKIP  drivers.archived column missing\n";
}

$src = (string)file_get_contents($root . '/standing_routes.php');
assert_true(strpos(ltrim($src), '<?php') === 0, 'standing_routes.php starts with PHP so POST JSON is clean');
assert_true(strpos($src, "bakery_asset_href('css/standing_routes.css')") !== false, 'page still links standing_routes.css');
assert_true(strpos($src, 'view=stores') !== false, 'Standing Routes has By store view');
assert_true(strpos($src, 'bakery_standing_route_store_analysis') !== false, 'page uses analysis helper');
assert_true(strpos($src, 'standing_routes.php?view=stores') !== false, 'store tab stays on standing_routes.php');

echo "\n=== Stop order: stops with no place get one from recent routes ===\n";
$orderStamp = 'SROrder ' . substr(bin2hex(random_bytes(4)), 0, 8);
$db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute(['Driver ' . $orderStamp]);
$orderDriver = (int)$db->lastInsertId();
$orderCustomers = [];
foreach (['A', 'B', 'C', 'E', 'F', 'G', 'H'] as $letter) {
    $db->prepare('INSERT INTO customers (name, zone, is_active) VALUES (?, ?, ?)')
        ->execute([$orderStamp . ' ' . $letter, 'Centro', $letter === 'G' ? 0 : 1]);
    $orderCustomers[$letter] = (int)$db->lastInsertId();
}
// Monday route: A and B have places; C, E and F have none; G is an inactive store.
$insertRoute = $db->prepare('INSERT INTO standing_routes (driver_id, customer_id, day_of_week, route_order) VALUES (?, ?, 1, ?)');
$insertRoute->execute([$orderDriver, $orderCustomers['A'], 1]);
$insertRoute->execute([$orderDriver, $orderCustomers['B'], 2]);
foreach (['C', 'E', 'F', 'G'] as $letter) {
    $insertRoute->execute([$orderDriver, $orderCustomers[$letter], null]);
}
// Two recent Mondays: C first then A, B, E; and A, C, B, E. F was never on a route.
$orderToday = '2030-01-07';
assert_eq(1, (int)date('N', strtotime($orderToday)), '2030-01-07 is a Monday');
$historyOrderIds = [];
foreach (['2029-12-31' => ['C', 'A', 'B', 'E'], '2029-12-24' => ['A', 'C', 'B', 'E']] as $date => $sequence) {
    foreach ($sequence as $position => $letter) {
        $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)")
            ->execute([$orderCustomers[$letter], $date]);
        $historyOrderId = (int)$db->lastInsertId();
        $historyOrderIds[] = $historyOrderId;
        $db->prepare(
            "INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
             VALUES (?, ?, ?, ?, 'delivered')"
        )->execute([$historyOrderId, $orderDriver, $date, $position + 1]);
    }
}

$missingRows = array_values(array_filter(
    bakery_standing_route_missing_order($db),
    static fn(array $row): bool => $row['driver_id'] === $orderDriver
));
assert_eq(1, count($missingRows), 'the route day with unplaced stops is listed once');
assert_eq(3, (int)($missingRows[0]['missing'] ?? 0), 'three active stops have no place (the inactive store is not counted)');
assert_eq(5, (int)($missingRows[0]['stops'] ?? 0), 'the route has five active stops');
assert_eq(3, bakery_standing_route_next_order($db, $orderDriver, 1), 'the next place is after the last placed stop');

$expected = array_map(static fn(string $l): int => $orderCustomers[$l], ['A', 'C', 'B', 'E', 'F', 'G']);
assert_eq($expected, bakery_standing_route_order_from_history($db, $orderDriver, 1, 8, $orderToday),
    'placed stops keep their order, unplaced stops go where the driver delivers them, never-routed and inactive go last');

assert_eq(4, bakery_standing_route_fill_missing_order($db, $orderDriver, 1, $orderToday),
    'filling reports every unplaced row, inactive included');
$saved = $db->prepare('SELECT customer_id FROM standing_routes WHERE driver_id = ? AND day_of_week = 1 ORDER BY route_order');
$saved->execute([$orderDriver]);
assert_eq($expected, array_map('intval', $saved->fetchAll(PDO::FETCH_COLUMN)), 'the filled route is saved in that order');
$nullLeft = $db->prepare('SELECT COUNT(*) FROM standing_routes WHERE driver_id = ? AND route_order IS NULL');
$nullLeft->execute([$orderDriver]);
assert_eq(0, (int)$nullLeft->fetchColumn(), 'no stop on the route is left without a place');
assert_eq(0, bakery_standing_route_fill_missing_order($db, $orderDriver, 1, $orderToday), 'a second fill changes nothing');

$orderAuditBefore = (int)$db->query("SELECT COUNT(*) FROM field_audit WHERE entity_type = 'standing_route' AND field = 'day_1'")->fetchColumn();
$saved->execute([$orderDriver]);
$currentOrder = array_map('intval', $saved->fetchAll(PDO::FETCH_COLUMN));
$swapped = $currentOrder;
$tmp = $swapped[0];
$swapped[0] = $swapped[count($swapped) - 1];
$swapped[count($swapped) - 1] = $tmp;
bakery_standing_route_save_order($db, $orderDriver, 1, $swapped);
$moved = 0;
foreach ($currentOrder as $index => $cid) {
    if ((int)$swapped[$index] !== (int)$cid) {
        $moved++;
    }
}
$orderAuditAfter = (int)$db->query("SELECT COUNT(*) FROM field_audit WHERE entity_type = 'standing_route' AND field = 'day_1'")->fetchColumn();
assert_eq($moved, $orderAuditAfter - $orderAuditBefore, 'a stop-order change writes one audit row per moved stop');
bakery_standing_route_save_order($db, $orderDriver, 1, $swapped);
assert_eq($orderAuditAfter, (int)$db->query("SELECT COUNT(*) FROM field_audit WHERE entity_type = 'standing_route' AND field = 'day_1'")->fetchColumn(), 'saving the same stop order writes no audit row');

echo "\n=== Stop order: every route save gives the stop a place ===\n";
require_once $root . '/includes/driver_assignment_actions.php';
bakery_driver_assignment_action_save_standing_route($db, [
    'customer_id' => $orderCustomers['H'],
    'day_of_week' => 1,
    'driver_id' => $orderDriver,
]);
$place = $db->prepare('SELECT route_order FROM standing_routes WHERE customer_id = ? AND day_of_week = 1');
$place->execute([$orderCustomers['H']]);
assert_eq(7, (int)$place->fetchColumn(), 'a store added on Driver Assignment goes to the end of the route');
bakery_driver_assignment_action_save_standing_route($db, [
    'customer_id' => $orderCustomers['C'],
    'day_of_week' => 1,
    'driver_id' => $orderDriver,
]);
$place->execute([$orderCustomers['C']]);
assert_eq(2, (int)$place->fetchColumn(), 'saving the same driver keeps the stop\'s place');
bakery_driver_assignment_action_save_standing_route($db, [
    'customer_id' => $orderCustomers['H'],
    'day_of_week' => 1,
    'driver_id' => 0,
]);
$place->execute([$orderCustomers['H']]);
assert_eq(false, $place->fetchColumn(), 'driver 0 removes the route day');

foreach (['customer_overview.php', 'customer_schedule.php', 'includes/driver_assignment_actions.php'] as $writerFile) {
    $writerSrc = (string)file_get_contents($root . '/' . $writerFile);
    assert_true(strpos($writerSrc, 'bakery_standing_route_save(') !== false, $writerFile . ' saves standing drivers through the one writer');
}
foreach (['customer_overview.php', 'customer_schedule.php'] as $writerFile) {
    $writerSrc = (string)file_get_contents($root . '/' . $writerFile);
    assert_true(stripos($writerSrc, 'INSERT INTO standing_routes') === false, $writerFile . ' no longer inserts a route row without a place');
}
$driversSrc = (string)file_get_contents($root . '/drivers.php');
assert_true(strpos($driversSrc, "case 'fill_route_order':") !== false, 'Driver Management can fill missing stop places');
assert_true(strpos($driversSrc, 'bakery_standing_route_missing_order(') !== false, 'Driver Management shows how many stops have no place');
$driversJs = (string)file_get_contents($root . '/includes/drivers.js');
assert_true(strpos($driversJs, "action: 'fill_route_order'") !== false, 'the fill button posts the fill action');
assert_true(strpos($driversJs, 'window.confirm(S.orderFillConfirm)') !== false, 'the fill asks before it writes');

if ($historyOrderIds) {
    $in = implode(',', array_map('intval', $historyOrderIds));
    $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($in)");
    $db->exec("DELETE FROM daily_orders WHERE id IN ($in)");
}
if (!empty($zoneHistoryIds)) {
    $in = implode(',', array_map('intval', $zoneHistoryIds));
    $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($in)");
    $db->exec("DELETE FROM daily_orders WHERE id IN ($in)");
}
if (!empty($zoneCustomers)) {
    foreach ($zoneCustomers as $zoneCustomerId) {
        $db->prepare('DELETE FROM standing_routes WHERE customer_id = ?')->execute([$zoneCustomerId]);
        $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$zoneCustomerId]);
    }
}
if (!empty($missionCustomer)) {
    $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$missionCustomer]);
}
if (!empty($zoneEastDriver)) {
    $db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$zoneEastDriver]);
}
if (!empty($zoneOtherDriver)) {
    $db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$zoneOtherDriver]);
}
if (!empty($fillOrderId)) {
    $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([$fillOrderId]);
    $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$fillOrderId]);
}
if (!empty($fillCustomer)) {
    $db->prepare('DELETE FROM standing_routes WHERE customer_id = ?')->execute([$fillCustomer]);
    $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$fillCustomer]);
}
if (!empty($fillDriver)) {
    $db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$fillDriver]);
}
if (!empty($namedJuanDriver)) {
    $db->prepare('DELETE FROM standing_routes WHERE driver_id = ?')->execute([$namedJuanDriver]);
    $db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$namedJuanDriver]);
}
bakery_standing_zone_fallback_reset();
$db->prepare('DELETE FROM standing_routes WHERE driver_id = ?')->execute([$orderDriver]);
foreach ($orderCustomers as $orderCustomerId) {
    $db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$orderCustomerId]);
    $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$orderCustomerId]);
}
$db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$orderDriver]);

echo "\n=== Zone helpers ===\n";
assert_eq('daly', bakery_standing_zone_key('Daly City/San Mateo'), 'Daly zone key');
assert_true(bakery_standing_zone_is_fuzzy(2, 'mission'), 'Tue Mission fuzzy');
assert_true(bakery_standing_zone_is_fuzzy(6, 'mission'), 'Sat Mission fuzzy');
assert_true(!bakery_standing_zone_is_fuzzy(4, 'mission'), 'Thu Mission is not fuzzy');

$db->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);

$standingJs = (string)file_get_contents($root . '/includes/standing_routes.js');
assert_true(strpos($standingJs, 'function bakeryWarnStandingStopLimit') !== false, 'standing routes warn before saving an over-limit day');
assert_true(strpos($standingJs, 'stops, limit ') !== false, 'the standing-route warning names the stop limit');
assert_true(strpos($src, 'bakery_driver_last_app_use(') !== false, 'standing routes show each driver\'s last app use');
assert_true(strpos($src, "(string)(\$_POST['render'] ?? '') === 'row'") !== false, 'a By store save returns just the re-rendered row');
assert_true(strpos($standingJs, "render: 'row'") !== false, 'By store saves ask for the row instead of reloading the page');
assert_true(strpos($standingJs, 'window.location.reload') === false, 'no full-page reload after a save');
assert_true(strpos($standingJs, 'window.confirm(') !== false, 'removing a stop on the Driver board asks first');
assert_true(strpos($standingJs, 'window.alert(') === false, 'stop-limit warning no longer blocks with an alert');
assert_true(strpos($src, 'onclick=') === false, 'no inline click handlers on the page');
assert_true(strpos($src, 'standing_orders_manager.php?customer_id=') !== false, 'a store links to its own standing orders');
assert_true(strpos($src, 'standing_routes.archived') !== false, 'an archived standing driver is shown by name');

echo "\n=== Spanish fallbacks ===\n";
$_SESSION['locale'] = 'es';
bakery_reset_locale_cache();
assert_eq('Último cambio', bakery_standing_route_plain('standing_routes.last_change', 'Last change', [], 'Último cambio'), 'Standing Routes last-change fallback is Spanish');
assert_eq('Todavía no hay un cambio registrado para este día.', bakery_standing_route_plain('standing_routes.last_none', 'No change recorded for this day yet.', [], 'Todavía no hay un cambio registrado para este día.'), 'Standing Routes empty last-change fallback is Spanish');
assert_eq('Pasó de Ava a Ben · mar · Laura, 22 dic 5:40', bakery_standing_route_plain('standing_routes.last_moved', 'Moved from :from to :to · :day · :who, :when', ['from' => 'Ava', 'to' => 'Ben', 'day' => 'mar', 'who' => 'Laura', 'when' => '22 dic 5:40'], 'Pasó de :from a :to · :day · :who, :when'), 'Standing Routes moved fallback is Spanish');
assert_eq('Mostrando solo a Ava', bakery_standing_route_plain('standing_routes.filter_driver', 'Showing :driver only', ['driver' => 'Ava'], 'Mostrando solo a :driver'), 'Standing Routes driver filter fallback is Spanish');
assert_true(strpos($src, 'Último cambio') !== false, 'standing_routes.php carries the Spanish last-change fallback');
assert_true(strpos($src, 'Mostrar todos los repartidores') !== false, 'standing_routes.php carries the Spanish clear-filter fallback');
assert_true(strpos($src, 'Si una tienda tiene poco historial') !== false, 'standing_routes.php carries the Spanish zone-help fallback');
$_SESSION['locale'] = 'en';
bakery_reset_locale_cache();

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
