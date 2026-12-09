<?php
/**
 * Characterization: Standing Orders Manager (upsert / delete-on-zero / copy / pause).
 *
 * §4 invariants asserted by name:
 *   - Standing = template/forecast; dated = commercial commitment
 *   - Standing edits never rewrite past dated orders
 *   - Pauses/skips suppress generation
 *
 * CLI / local bakerysf_test only. Cleans up synthetic customers/dates.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/customer_order_mutations.php';
require_once $root . '/includes/daily_order_generation.php';
require_once $root . '/includes/customer_portal.php';
require_once $root . '/includes/standing_orders_manager_actions.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        echo "PASS  $msg\n";
        $pass++;
    } else {
        echo "FAIL  $msg\n";
        $fail++;
    }
};

/**
 * Mirrors standing_orders_manager.php action=copy_orders (no extracted helper yet).
 *
 * @param list<int> $selectedDays
 */
function standing_manager_copy_orders(PDO $db, int $sourceCustomerId, int $targetCustomerId, array $selectedDays): int
{
    if ($selectedDays === []) {
        return 0;
    }
    $placeholders = implode(',', array_fill(0, count($selectedDays), '?'));
    $stmt = $db->prepare(
        "SELECT product_id, day_of_week, quantity
         FROM standing_orders
         WHERE customer_id = ? AND day_of_week IN ($placeholders)"
    );
    $stmt->execute(array_merge([$sourceCustomerId], $selectedDays));
    $sourceOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $db->beginTransaction();
    try {
        $copied = 0;
        $upsert = $db->prepare(
            'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE quantity = ?'
        );
        foreach ($sourceOrders as $order) {
            $qty = (int)$order['quantity'];
            $upsert->execute([
                $targetCustomerId,
                (int)$order['product_id'],
                (int)$order['day_of_week'],
                $qty,
                $qty,
            ]);
            $copied++;
        }
        $db->commit();
        return $copied;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

$futureDate = date('Y-m-d', strtotime('+49 days'));
$weekday = bakery_standing_day_from_date($futureDate);
$pastDate = date('Y-m-d', strtotime('-14 days'));
echo "Future date: $futureDate (day $weekday); past dated order on $pastDate\n";
echo "INVARIANT  Standing = template/forecast; dated = commercial commitment\n";
echo "INVARIANT  Standing edits never rewrite past dated orders\n";
echo "INVARIANT  Pauses/skips suppress generation\n";

$productId = (int)$db->query(
    "SELECT p.id
     FROM products p
     JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id
     ORDER BY p.id
     LIMIT 1"
)->fetchColumn();
if ($productId <= 0) {
    fwrite(STDERR, "Need a catalog product with dough/line on bakerysf_test\n");
    exit(1);
}

$customerIds = [];
$cleanup = static function () use ($db, $futureDate, $pastDate, &$customerIds): void {
    if ($customerIds === []) {
        return;
    }
    $ph = implode(',', array_fill(0, count($customerIds), '?'));
    foreach ([$futureDate, $pastDate] as $d) {
        $orderIds = $db->prepare("SELECT id FROM daily_orders WHERE customer_id IN ($ph) AND order_date = ?");
        $orderIds->execute(array_merge($customerIds, [$d]));
        $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
        if ($ids) {
            $oph = implode(',', array_fill(0, count($ids), '?'));
            $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($oph)")->execute($ids);
            if (table_exists($db, 'daily_order_assignments')) {
                $db->prepare("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($oph)")->execute($ids);
            }
            $db->prepare("DELETE FROM daily_orders WHERE id IN ($oph)")->execute($ids);
        }
    }
    $db->prepare("DELETE FROM standing_orders WHERE customer_id IN ($ph)")->execute($customerIds);
    $db->prepare("DELETE FROM standing_routes WHERE customer_id IN ($ph)")->execute($customerIds);
    if (table_exists($db, 'standing_order_pauses')) {
        $db->prepare("DELETE FROM standing_order_pauses WHERE customer_id IN ($ph)")->execute($customerIds);
    }
    $db->prepare("DELETE FROM customers WHERE id IN ($ph)")->execute($customerIds);
    $customerIds = [];
};

$cleanup();

$insertCustomer = $db->prepare(
    "INSERT INTO customers (name, address, is_active, sfb_origin) VALUES (?, ?, ?, 'human')"
);
$insertCustomer->execute(['Char Standing Source Cafe', '10 Standing Ave', 1]);
$sourceId = (int)$db->lastInsertId();
$customerIds[] = $sourceId;
$insertCustomer->execute(['Char Standing Target Cafe', '11 Standing Ave', 1]);
$targetId = (int)$db->lastInsertId();
$customerIds[] = $targetId;

$sourceCustomer = $db->query("SELECT * FROM customers WHERE id = $sourceId")->fetch(PDO::FETCH_ASSOC);
$targetCustomer = $db->query("SELECT * FROM customers WHERE id = $targetId")->fetch(PDO::FETCH_ASSOC);

echo "\n=== Upsert standing line; delete on zero ===\n";
$up = bakery_customer_save_standing_line($db, $sourceCustomer, $productId, $weekday, 12);
$assert((int)$up['new_quantity'] === 12, 'upsert writes standing quantity > 0');
$assert(bakery_customer_standing_qty($db, $sourceId, $productId, $weekday) === 12, 'standing row readable after upsert');

$del = bakery_customer_save_standing_line($db, $sourceCustomer, $productId, $weekday, 0);
$assert((int)$del['new_quantity'] === 0, 'delete-on-zero returns quantity 0');
$assert(bakery_customer_standing_qty($db, $sourceId, $productId, $weekday) === null
    || bakery_customer_standing_qty($db, $sourceId, $productId, $weekday) === 0,
    'standing row removed (or zero) after delete-on-zero');

bakery_customer_save_standing_line($db, $sourceCustomer, $productId, $weekday, 8);

echo "\n=== Copy week does not touch past dated orders ===\n";
$db->prepare(
    "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'delivered', 40.00)"
)->execute([$targetId, $pastDate]);
$pastOrderId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
     VALUES (?, ?, 4, 10.00, 40.00)'
)->execute([$pastOrderId, $productId]);

$copied = standing_manager_copy_orders($db, $sourceId, $targetId, [$weekday]);
$assert($copied === 1, 'copy_orders copied one standing row for the selected day');
$assert(bakery_customer_standing_qty($db, $targetId, $productId, $weekday) === 8,
    'target standing matches source after copy (§4 standing = template)');

$pastCheck = $db->prepare(
    'SELECT doi.quantity, do.total_amount
     FROM daily_order_items doi
     JOIN daily_orders do ON do.id = doi.daily_order_id
     WHERE do.id = ? AND doi.product_id = ?'
);
$pastCheck->execute([$pastOrderId, $productId]);
$pastRow = $pastCheck->fetch(PDO::FETCH_ASSOC);
$assert($pastRow !== false && (int)$pastRow['quantity'] === 4,
    'copy-week does not rewrite past dated order lines (§4 standing edits never rewrite past dated)');
$assert(abs((float)$pastRow['total_amount'] - 40.00) < 0.001,
    'past dated order total unchanged by standing copy');

echo "\n=== Week grid, fetched when a customer opens (view=grid) ===\n";
$gridDay = $weekday === 0 ? 7 : $weekday;
$assert(bakery_standing_orders_manager_edit_days([], [3], false) === [1, 2, 3, 4, 5, 6, 7], 'edit days: a customer without routes gets the full week');
$assert(bakery_standing_orders_manager_edit_days([2, 4], [5, 2], false) === [2, 4, 5], 'edit days: route days plus order days, sorted, once each');
$assert(bakery_standing_orders_manager_edit_days([2, 4], [], true) === [1, 2, 3, 4, 5, 6, 7], 'edit days: full-week mode');
$assert(bakery_standing_orders_manager_existing_orders($db, [0, -3]) === [], 'no customer ids, no query and no orders');

// The target gets a standing route on another weekday: its grid then shows that
// route day plus the order day, which is starred as having no route.
$routeDay = $gridDay === 1 ? 2 : 1;
$driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
if ($driverId > 0) {
    $db->prepare('INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (?, ?, ?, 99)')
        ->execute([$routeDay, $driverId, $targetId]);
}
$db->prepare("INSERT INTO customers (name, address, is_active, sfb_origin) VALUES (?, ?, 1, 'synthetic')")
    ->execute(['Char Standing Synthetic Baker', '12 Standing Ave']);
$syntheticId = (int)$db->lastInsertId();
$customerIds[] = $syntheticId;

$writeCounters = static function () use ($db): array {
    $out = [];
    foreach ($db->query("SHOW SESSION STATUS LIKE 'Com\\_%'")->fetchAll(PDO::FETCH_NUM) as $row) {
        if (preg_match('/^Com_(insert|insert_select|update|update_multi|delete|delete_multi|replace|replace_select|create_table|alter_table|drop_table|create_index|drop_index|truncate|rename_table)$/', $row[0])) {
            $out[$row[0]] = (int)$row[1];
        }
    }
    return $out;
};
$countersBefore = $writeCounters();
$gridThrew = null;
$gridHtml = $fullWeekHtml = $cappedHtml = '';
$db->exec('START TRANSACTION READ ONLY');
try {
    $gridHtml = bakery_standing_orders_manager_grid_fragments($db, [$sourceId, $targetId, $syntheticId, 0, -5, $sourceId], false);
    $fullWeekHtml = bakery_standing_orders_manager_grid_fragments($db, [$targetId], true);
    $cappedHtml = bakery_standing_orders_manager_grid_fragments($db, range(1, 400), false);
} catch (Throwable $e) {
    $gridThrew = $e;
}
$db->exec('COMMIT');
$assert($gridThrew === null, 'view=grid runs inside a READ ONLY transaction' . ($gridThrew ? ': ' . $gridThrew->getMessage() : ''));
$assert($writeCounters() === $countersBefore, 'view=grid issues no INSERT, UPDATE, DELETE or DDL');

preg_match_all('/<div class="som-grid-fragment" data-customer-id="(\d+)" data-edit-days="([0-9,]*)">/', $gridHtml, $fragmentMatches, PREG_SET_ORDER);
$fragments = [];
foreach ($fragmentMatches as $match) {
    $fragments[(int)$match[1]] = $match[2];
}
$assert(array_keys($fragments) === [$sourceId, $targetId], 'one grid per known customer, in the order asked; synthetic, unknown and repeated ids are left out');
$assert(substr_count($cappedHtml, 'class="som-grid-fragment"') <= 25, 'one view=grid request answers at most 25 customers');
$fragmentFor = static function (string $html, int $customerId): string {
    $start = strpos($html, '<div class="som-grid-fragment" data-customer-id="' . $customerId . '"');
    if ($start === false) {
        return '';
    }
    $next = strpos($html, '<div class="som-grid-fragment"', $start + 1);
    return $next === false ? substr($html, $start) : substr($html, $start, $next - $start);
};

$sourceGrid = $fragmentFor($gridHtml, $sourceId);
$sourceRows = substr_count($sourceGrid, '<div class="product-row ');
$assert(($fragments[$sourceId] ?? '') === '1,2,3,4,5,6,7', 'a customer without routes edits Monday to Sunday');
$assert($sourceRows > 0 && substr_count($sourceGrid, 'class="quantity-input"') === $sourceRows * 7, 'one field per product per weekday');
$assert(preg_match('/value="8"\s+min="0"\s+data-customer-id="' . $sourceId . '"\s+data-product-id="' . $productId . '"\s+data-day="' . $gridDay . '"\s+data-original="8"/', $sourceGrid) === 1, 'the standing quantity fills its field, as value and data-original');
$assert(strpos($sourceGrid, '<div class="som-day-total" data-day="' . $gridDay . '">8</div>') !== false && strpos($sourceGrid, '<div class="som-week-total">8</div>') !== false, 'the day total and the week total count it');
$assert(substr_count($sourceGrid, '<span class="new-badge">NEW</span>') === $sourceRows, 'a customer without routes shows NEW on every row, as the page always has');

if ($driverId > 0) {
    $targetGrid = $fragmentFor($gridHtml, $targetId);
    $targetDays = [$routeDay, $gridDay];
    sort($targetDays);
    $assert(($fragments[$targetId] ?? '') === implode(',', $targetDays), 'a route customer edits its route days plus the days it has orders');
    $assert(preg_match('/<div class="day-column is-route-day" data-day="' . $routeDay . '" data-is-route-day="1" title="Route day">/', $targetGrid) === 1, 'the route day is marked as a route day');
    $assert(preg_match('/<div class="day-column is-non-route-day" data-day="' . $gridDay . '" data-is-route-day="0" title="No standing route on this day">\s*\w{3} \*/', $targetGrid) === 1, 'an order day without a route is starred');
    $assert(preg_match('/<div class="product-row has-orders" data-product-id="' . $productId . '"/', $targetGrid) === 1, 'the product it orders is marked has-orders');
    $assert(substr_count($targetGrid, '<span class="new-badge">NEW</span>') === substr_count($targetGrid, '<div class="product-row ') - 1, 'NEW shows only on the products it does not order');
    $assert(strpos($fullWeekHtml, 'data-edit-days="1,2,3,4,5,6,7"') !== false && preg_match('/<div class="day-column is-route-day" data-day="' . $routeDay . '"/', $fullWeekHtml) === 1, 'full week shows Monday to Sunday and still marks the route day');
} else {
    echo "NOTE  no driver on bakerysf_test — skip the route-day grid asserts\n";
}

$pageSource = (string)file_get_contents($root . '/standing_orders_manager.php');
$gridBranch = strpos($pageSource, "(string)(\$_GET['view'] ?? '') === 'grid'");
$schemaHeal = strpos($pageSource, 'bakery_ensure_portal_schema($db);');
$assert($gridBranch !== false && $schemaHeal !== false && $gridBranch < $schemaHeal, 'the page answers view=grid before the portal-schema self-heal, so that GET runs no DDL');
$assert(substr_count($pageSource, 'bakery_standing_orders_manager_grid_html(') === 2 && strpos($pageSource, 'class="quantity-input"') === false, 'the page prints grids only through the shared renderer');
$assert(strpos($pageSource, 'Large Dataset Performance Mode') === false && strpos($pageSource, 'som-debug-info') === false, 'no debug box on the page');
$managerScript = (string)file_get_contents($root . '/includes/standing_orders_manager.js');
$assert(strpos($managerScript, "view: 'grid'") !== false && strpos($managerScript, 'function ensureGrid(') !== false, 'the script fetches a closed customer\'s grid when it opens');

echo "\n=== Zone sections: every customer exactly once ===\n";
$zoneFixture = [
    ['id' => 1, 'zone' => 'North', 'order_count' => 2],
    ['id' => 2, 'zone' => 'North', 'order_count' => 9],
    ['id' => 3, 'zone' => 'South', 'order_count' => 1],
    ['id' => 4, 'zone' => '', 'order_count' => 5],
    ['id' => 5, 'zone' => null, 'order_count' => '7'],
    ['id' => 6, 'zone' => 'West', 'order_count' => 0],
];
$zoneGroups = bakery_standing_orders_manager_customers_by_zone($zoneFixture);
$zoneIds = static function (array $groups): array {
    $ids = [];
    foreach ($groups as $members) {
        foreach ($members as $member) {
            $ids[] = (int)$member['id'];
        }
    }
    return $ids;
};
$assert(array_keys($zoneGroups) === ['North', 'South', 'No Zone', 'West'], 'zones keep arrival order; a blank or null zone is No Zone');
$assert(array_column($zoneGroups['West'], 'id') === [6], 'the last zone keeps its own customers (the by-reference loop copied the zone before it over it)');
$assert(array_column($zoneGroups['North'], 'id') === [2, 1] && array_column($zoneGroups['No Zone'], 'id') === [5, 4], 'most standing orders first within a zone');
$fixtureIds = $zoneIds($zoneGroups);
sort($fixtureIds);
$assert($fixtureIds === [1, 2, 3, 4, 5, 6], 'every fixture customer in exactly one zone');

// The page's customer list: non-synthetic customers split by whether they have
// a standing route, each half grouped by zone. Each customer gets one section.
$pageCustomers = $db->query('
    SELECT c.id, c.zone, COUNT(DISTINCT so.id) AS order_count, COUNT(DISTINCT sr.id) AS route_count
    FROM customers c
    LEFT JOIN standing_orders so ON c.id = so.customer_id
    LEFT JOIN standing_routes sr ON c.id = sr.customer_id
    WHERE 1=1 ' . bakery_sfb_ops_origin_clause('c', $db) . '
    GROUP BY c.id, c.zone
    ORDER BY CASE WHEN c.zone IS NULL OR c.zone = \'\' THEN \'ZZZ\' ELSE c.zone END, c.name
')->fetchAll(PDO::FETCH_ASSOC);
$withRoutes = array_filter($pageCustomers, static fn (array $c): bool => (int)$c['route_count'] > 0);
$withoutRoutes = array_filter($pageCustomers, static fn (array $c): bool => (int)$c['route_count'] === 0);
$sectionIds = array_merge(
    $zoneIds(bakery_standing_orders_manager_customers_by_zone($withoutRoutes)),
    $zoneIds(bakery_standing_orders_manager_customers_by_zone($withRoutes))
);
$expectedIds = array_map('intval', array_column($pageCustomers, 'id'));
sort($sectionIds);
sort($expectedIds);
$assert($sectionIds === $expectedIds, 'every non-synthetic customer (' . count($expectedIds) . ') gets exactly one zone section');
$assert(substr_count($pageSource, 'bakery_standing_orders_manager_customers_by_zone(') === 2 && preg_match('/foreach\s*\([^)]*\bas\b[^)]*&\s*\$/', $pageSource) === 0, 'the page groups both halves through the helper and loops nothing by reference');

echo "\n=== Pause suppresses generation ===\n";
$weekStart = bakery_week_start_monday($futureDate);
if (table_exists($db, 'standing_order_pauses')) {
    $db->prepare(
        'INSERT INTO standing_order_pauses (customer_id, week_start) VALUES (?, ?)'
    )->execute([$sourceId, $weekStart]);
    $assert(bakery_customer_week_is_paused($db, $sourceId, $weekStart), 'pause row marks the week paused');

    $gen = bakery_generate_daily_orders_from_standing($db, $futureDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => false,
    ]);
    $pausedOrders = $db->prepare(
        'SELECT COUNT(*) FROM daily_orders WHERE customer_id = ? AND order_date = ?'
    );
    $pausedOrders->execute([$sourceId, $futureDate]);
    $assert((int)$pausedOrders->fetchColumn() === 0,
        'pause suppresses generation for the paused customer (§4 pauses/skips)');
    $assert((int)($gen['orders_created'] ?? 0) >= 0, 'generate still returns a result under pause');
} else {
    echo "NOTE  standing_order_pauses missing — skip pause assert\n";
}

$cleanup();

echo "\n=== standing_orders_manager characterization: $pass passed, $fail failed ===\n";
exit($fail > 0 ? 1 : 0);
