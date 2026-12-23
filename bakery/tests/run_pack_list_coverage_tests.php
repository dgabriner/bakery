<?php
/**
 * Pack List regression: per-product ordered vs produced vs still-short,
 * multiple stores and drivers, a saved pack list, and zero-quantity lines.
 *
 * CLI / local bakerysf_test only. Renders pack_list.php in-process (no HTTP)
 * and deletes the far-future rows it inserts.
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

require_once $root . '/includes/pack_list.php';
require_once $root . '/includes/product_inventory.php';
require_once $root . '/includes/demand_review.php';

function pack_coverage_capture(string $date, array $query = [], ?array $session = null): array
{
    global $db;
    $_GET = array_merge(['date' => $date, 'view' => 'route'], $query);
    $_REQUEST = $_GET;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['PHP_SELF'] = '/pack_list.php';
    $previousSession = $_SESSION ?? [];
    if (is_array($session)) {
        $_SESSION = $session;
    }
    $previous = getcwd();
    chdir(dirname(__DIR__));
    ob_start();
    try {
        @include 'pack_list.php';
    } finally {
        $html = (string)ob_get_clean();
        if ($previous !== false) {
            chdir($previous);
        }
    }
    $_SESSION = $previousSession;
    return [
        'html' => $html,
        'by_product' => $byProduct ?? [],
        'by_route' => $byRouteList ?? [],
        'by_customer' => $byCustomer ?? [],
        'produced' => $producedByProduct ?? [],
        'error' => $error ?? null,
    ];
}

function pack_coverage_index_products(array $byProduct): array
{
    $out = [];
    foreach ($byProduct as $row) {
        $out[(int)$row['product_id']] = $row;
    }
    return $out;
}

function pack_coverage_wipe(PDO $db, string $date, array $customerIds, array $productIds): void
{
    if (table_exists($db, 'pack_progress')) {
        $db->prepare('DELETE FROM pack_progress WHERE pack_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'inventory_movements')) {
        $db->prepare('DELETE FROM inventory_movements WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'product_inventory_days') && $productIds !== []) {
        $in = implode(',', array_map('intval', $productIds));
        $db->exec("DELETE FROM product_inventory_days WHERE delivery_date = " . $db->quote($date) . " AND product_id IN ({$in})");
    }
    $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE order_date = ?');
    $orderIds->execute([$date]);
    $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
    if ($customerIds !== []) {
        $cin = implode(',', array_map('intval', $customerIds));
        $extra = $db->query("SELECT id FROM daily_orders WHERE customer_id IN ({$cin})")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($extra as $id) {
            $ids[] = (int)$id;
        }
        $ids = array_values(array_unique($ids));
    }
    if ($ids !== []) {
        $in = implode(',', $ids);
        if (table_exists($db, 'inventory_movements') && column_exists($db, 'inventory_movements', 'daily_order_id')) {
            $db->exec("DELETE FROM inventory_movements WHERE daily_order_id IN ({$in})");
        }
        $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_orders WHERE id IN ({$in})");
    }
    if ($customerIds !== []) {
        $cin = implode(',', array_map('intval', $customerIds));
        $db->exec("DELETE FROM customers WHERE id IN ({$cin})");
    }
    if ($productIds !== []) {
        $pin = implode(',', array_map('intval', $productIds));
        $db->exec("DELETE FROM products WHERE id IN ({$pin}) AND name LIKE '\\_\\_pack\\_%'");
    }
}

$date = '2097-08-17';
$customerIds = [];
$createdProductIds = [];
$createdDriverUserId = 0;
$createdManagerUserId = 0;
$createdSalesUserId = 0;
$createdBakerUserId = 0;

try {
    $weekday = (int)date('N', strtotime($date));
    assert_true($weekday >= 1 && $weekday <= 7, 'pack coverage date is a real weekday');

    $drivers = array_map('intval', $db->query('SELECT id FROM drivers ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
    assert_eq(2, count($drivers), 'two fixture drivers are available for pack routes');
    $productIds = array_map('intval', $db->query('SELECT id FROM products ORDER BY id LIMIT 3')->fetchAll(PDO::FETCH_COLUMN));
    $productA = (int)($productIds[0] ?? 0);
    $productB = (int)($productIds[1] ?? 0);
    $productC = (int)($productIds[2] ?? 0);
    assert_true($productA > 0 && $productB > 0 && $productC > 0, 'three fixture products are available');

    pack_coverage_wipe($db, $date, [], []);

    $insertCustomer = $db->prepare(
        'INSERT INTO customers (name, zone, email, payment_collection, is_active) VALUES (?, ?, ?, ?, 1)'
    );
    $insertCustomer->execute(['__pack_store_north', 'North Zone', 'pack-north@example.test', 'signature']);
    $storeNorth = (int)$db->lastInsertId();
    $customerIds[] = $storeNorth;
    $insertCustomer->execute(['__pack_store_south', 'South Zone', 'pack-south@example.test', 'cod']);
    $storeSouth = (int)$db->lastInsertId();
    $customerIds[] = $storeSouth;
    $insertCustomer->execute(['__pack_store_loose', 'Loose Zone', 'pack-loose@example.test', 'signature']);
    $storeLoose = (int)$db->lastInsertId();
    $customerIds[] = $storeLoose;

    $insertOrder = $db->prepare(
        "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)"
    );
    $insertItem = $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 1.00, 0)'
    );
    $insertAssign = $db->prepare(
        "INSERT INTO daily_order_assignments
         (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, ?, 'pending')"
    );

    $insertOrder->execute([$storeNorth, $date]);
    $orderNorth = (int)$db->lastInsertId();
    $insertItem->execute([$orderNorth, $productA, 6]);
    $insertItem->execute([$orderNorth, $productB, 2]);
    $insertItem->execute([$orderNorth, $productC, 0]);
    $insertAssign->execute([$orderNorth, $drivers[0], $date, 1]);

    $insertOrder->execute([$storeSouth, $date]);
    $orderSouth = (int)$db->lastInsertId();
    $insertItem->execute([$orderSouth, $productA, 3]);
    $insertAssign->execute([$orderSouth, $drivers[1], $date, 1]);

    $insertOrder->execute([$storeLoose, $date]);
    $orderLoose = (int)$db->lastInsertId();
    $insertItem->execute([$orderLoose, $productB, 5]);

    $lines = bakery_operating_demand_lines($db, $date);
    $ordered = [];
    $zeroSeen = false;
    foreach ($lines as $line) {
        $pid = (int)$line['product_id'];
        $qty = (int)$line['quantity'];
        if ($qty <= 0) {
            $zeroSeen = true;
        }
        $ordered[$pid] = ($ordered[$pid] ?? 0) + $qty;
    }
    assert_true(!$zeroSeen, 'operating demand lines omit zero-quantity rows');
    assert_true(($ordered[$productA] ?? 0) >= 9, 'product A ordered total includes both stores (6 + 3) plus any standing');
    assert_true(($ordered[$productB] ?? 0) >= 2, 'product B ordered total includes the north store');

    bakery_inventory_ensure_day($db, $date, $productA);
    bakery_inventory_ensure_day($db, $date, $productB);
    $db->prepare(
        'UPDATE product_inventory_days
         SET available_quantity = ?, produced_quantity = ?, loaded_quantity = ?
         WHERE delivery_date = ? AND product_id = ?'
    )->execute([1, 4, 2, $date, $productA]);
    $db->prepare(
        'UPDATE product_inventory_days
         SET available_quantity = ?, produced_quantity = ?, loaded_quantity = ?
         WHERE delivery_date = ? AND product_id = ?'
    )->execute([100000, 100000, 0, $date, $productB]);

    $countRows = bakery_pack_day_count_rows($db, $date);
    $countById = [];
    foreach ($countRows as $row) {
        $countById[(int)$row['product_id']] = $row;
    }
    assert_true(isset($countById[$productA]), 'pack count rows include product A');
    $rowA = $countById[$productA];
    $expectedShortA = max(0, (int)$ordered[$productA] - (1 + 2));
    assert_eq((int)$ordered[$productA], (int)$rowA['supposed'], 'product A supposed matches ordered demand');
    assert_eq(4, (int)$rowA['produced'], 'product A produced quantity is the inventory produced_quantity');
    assert_eq(3, (int)$rowA['covered'], 'product A covered is available plus loaded');
    assert_eq($expectedShortA, (int)$rowA['short'], 'product A still-short is ordered minus covered');
    assert_true($expectedShortA > 0, 'fixture plus the two stores leaves product A short');
    assert_eq(false, (bool)$rowA['matches'], 'a short product does not match');
    if (isset($countById[$productB])) {
        assert_eq((int)$ordered[$productB], (int)$countById[$productB]['supposed'], 'product B supposed matches ordered demand');
        assert_eq(100000, (int)$countById[$productB]['produced'], 'product B produced quantity is recorded');
        assert_eq(0, (int)$countById[$productB]['short'], 'product B is not short when covered stock meets the order');
    }

    $page = pack_coverage_capture($date);
    assert_true($page['error'] === null, 'pack list page loads the date without an error');
    $pageProducts = pack_coverage_index_products($page['by_product']);
    assert_true(isset($pageProducts[$productA]), 'pack list product view includes product A');
    assert_eq((int)$ordered[$productA], (int)$pageProducts[$productA]['total'], 'pack list product total equals ordered units');
    assert_eq($expectedShortA, (int)($pageProducts[$productA]['short'] ?? -1), 'pack list still-short matches ordered minus on-hand and loaded');
    assert_eq(4, (int)($page['produced'][$productA] ?? -1), 'pack list produced column reads produced_quantity');
    assert_true(isset($pageProducts[$productB]), 'pack list product view includes product B');
    assert_eq((int)$ordered[$productB], (int)$pageProducts[$productB]['total'], 'pack list product B total equals ordered units');

    // Live review wave 1: first line, confirm, and quiet pack-all before a plan is committed.
    $commitsReady = bakery_production_plan_commits_ready($db);
    if ($commitsReady) {
        $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date = ?')->execute([$date]);
        $uncommittedPage = pack_coverage_capture($date);
        assert_true(
            strpos($uncommittedPage['html'], 'class="pack-plan-note"') !== false,
            'uncommitted date shows the plan-not-committed first line'
        );
        assert_true(
            strpos($uncommittedPage['html'], bakery_t('pack_list.plan_not_committed')) !== false,
            'plan-not-committed first line uses the localized text'
        );
    }
    $packAllForm = '';
    if (preg_match('/<form method="post" class="pack-all-form"[^>]*>(?:(?!<\/form>).)*name="action" value="pack_all"/s', $page['html'], $packAllMatch)) {
        $packAllForm = $packAllMatch[0];
    }
    assert_true($packAllForm !== '', 'pack list renders a pack-all form with unpacked lines');
    assert_true(strpos($packAllForm, 'onsubmit="return confirm(') !== false, 'pack-all form asks for confirmation');
    assert_true(
        strpos($page['html'], 'class="pack-btn pack-btn--primary">' . bakery_t('pack_list.pack_all')) === false,
        'pack-all is not the primary button'
    );
    if ($commitsReady) {
        $db->prepare('INSERT INTO production_plan_commits (delivery_date, committed_at, committed_by_user_id, products_count, units_count) VALUES (?, NOW(), NULL, 0, 0)')
            ->execute([$date]);
        $committedPage = pack_coverage_capture($date);
        assert_true(
            strpos($committedPage['html'], 'pack-sheet-changes') === false,
            'committed date with no later changes hides the sheet-change banner'
        );
        assert_true(
            strpos($committedPage['html'], 'class="pack-plan-note"') === false,
            'committed date drops the plan-not-committed first line'
        );
        $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date = ?')->execute([$date]);
    }

    $northLines = 0;
    $southLines = 0;
    foreach ($pageProducts[$productA]['customers'] as $customerLine) {
        if ((int)$customerLine['customer_id'] === $storeNorth) {
            $northLines++;
            assert_eq(6, (int)$customerLine['quantity'], 'north store product A line is 6, ignoring the zero-quantity duplicate');
        }
        if ((int)$customerLine['customer_id'] === $storeSouth) {
            $southLines++;
            assert_eq(3, (int)$customerLine['quantity'], 'south store product A line is 3');
        }
        assert_true((int)$customerLine['quantity'] > 0, 'pack list drops zero-quantity lines from the product');
    }
    assert_eq(1, $northLines, 'north store appears once on product A');
    assert_eq(1, $southLines, 'south store appears once on product A');

    $routes = [];
    foreach ($page['by_route'] as $route) {
        $routes[(int)$route['driver_id']] = $route;
    }
    assert_true(isset($routes[$drivers[0]]) && isset($routes[$drivers[1]]), 'pack list groups stops under both drivers');
    $customerOnRoute = static function (array $route, int $customerId): ?array {
        foreach ($route['customers'] as $customer) {
            if ((int)$customer['customer_id'] === $customerId) {
                return $customer;
            }
        }
        return null;
    };
    $northOnA = $customerOnRoute($routes[$drivers[0]], $storeNorth);
    $southOnA = $customerOnRoute($routes[$drivers[0]], $storeSouth);
    $northOnB = $customerOnRoute($routes[$drivers[1]], $storeNorth);
    $southOnB = $customerOnRoute($routes[$drivers[1]], $storeSouth);
    assert_true(is_array($northOnA), 'driver A route lists the north store');
    assert_true($southOnA === null, 'driver A route does not list the south store');
    assert_true(is_array($southOnB), 'driver B route lists the south store');
    assert_true($northOnB === null, 'driver B route does not list the north store');
    assert_eq(8, (int)$northOnA['total'], 'north store route total is 6 + 2 and excludes the zero line');
    assert_eq(3, (int)$southOnB['total'], 'south store route total is 3');
    $northProductIds = array_map(static function ($line) {
        return (int)$line['product_id'];
    }, $northOnA['products']);
    assert_true(in_array($productA, $northProductIds, true) && in_array($productB, $northProductIds, true), 'north store lists both positive products');
    assert_true(!in_array($productC, $northProductIds, true), 'north store omits the zero-quantity product');
    assert_eq(2, count($northOnA['products']), 'north store pack lines are the two positive quantities only');

    $lineKey = bakery_pack_line_key($storeNorth, $productA);
    assert_true(bakery_pack_progress_ready($db), 'pack_progress table is installed');
    bakery_pack_set_checked($db, $date, $lineKey, true, null);
    $saved = $db->prepare('SELECT COUNT(*) FROM pack_progress WHERE pack_date = ? AND line_key = ?');
    $saved->execute([$date, $lineKey]);
    assert_eq(1, (int)$saved->fetchColumn(), 'saved pack list stores the checked line');
    $savedPage = pack_coverage_capture($date);
    assert_true(
        strpos($savedPage['html'], 'data-check-key="' . $lineKey . '"') !== false
            && strpos($savedPage['html'], 'pack-line--checked') !== false,
        'saved pack list renders the line as checked'
    );
    bakery_pack_set_checked($db, $date, $lineKey, false, null);
    $saved->execute([$date, $lineKey]);
    assert_eq(0, (int)$saved->fetchColumn(), 'clearing a saved pack line removes the row');

    $marked = bakery_pack_mark_keys($db, $date, [$lineKey, bakery_pack_line_key($storeSouth, $productA), 'bad'], null);
    assert_true($marked >= 2, 'pack-all saves the remaining store lines and ignores a bad key');
    $keys = $db->prepare('SELECT line_key FROM pack_progress WHERE pack_date = ? ORDER BY line_key');
    $keys->execute([$date]);
    $found = $keys->fetchAll(PDO::FETCH_COLUMN);
    assert_true(in_array($lineKey, $found, true), 'saved pack list keeps the north line');
    assert_true(in_array(bakery_pack_line_key($storeSouth, $productA), $found, true), 'saved pack list keeps the south line');
    assert_true(!in_array('bad', $found, true), 'saved pack list rejects an invalid line key');

    $productPage = pack_coverage_capture($date, ['view' => 'product']);
    $northKey = bakery_pack_line_key($storeNorth, $productA);
    $southKey = bakery_pack_line_key($storeSouth, $productA);
    assert_eq(1, substr_count($productPage['html'], 'data-check-key="' . $northKey . '"'), 'product view contains the north product A line once');
    assert_eq(1, substr_count($productPage['html'], 'data-check-key="' . $southKey . '"'), 'product view contains the south product A line once');
    assert_true(strpos($productPage['html'], 'pack-route-sheet') === false, 'product view does not also render the hidden route sheets');

    $printPage = pack_coverage_capture($date, ['view' => 'product', 'print' => '1']);
    assert_true(strpos($printPage['html'], 'pack-route-sheet') !== false, 'print=1 still contains the route sheets');
    assert_true(strpos($printPage['html'], 'pack-routes--print-only') !== false, 'print=1 keeps the route sheets in the print-only wrapper');

    $driverUserId = (int)$db->query("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.slug = 'driver' AND u.driver_id = " . (int)$drivers[0] . " LIMIT 1")->fetchColumn();
    $createdDriverUserId = 0;
    if ($driverUserId <= 0) {
        require_once $root . '/includes/auth.php';
        $driverRoleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'driver' LIMIT 1")->fetchColumn();
        if ($driverRoleId <= 0) {
            $db->exec("INSERT INTO roles (slug, name, description) VALUES ('driver', 'Driver', 'Route delivery')");
            $driverRoleId = (int)$db->lastInsertId();
        }
        $db->prepare(
            'INSERT INTO users (email, password_hash, login_code, display_name, role_id, driver_id, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        )->execute([
            'pack-coverage-driver@example.test',
            password_hash('0000', PASSWORD_DEFAULT),
            '0199',
            'Pack Coverage Driver',
            $driverRoleId,
            (int)$drivers[0],
        ]);
        $createdDriverUserId = (int)$db->lastInsertId();
        $driverUserId = $createdDriverUserId;
    }
    assert_true($driverUserId > 0, 'a fixture driver login exists for the pack list role check');
    $driverPage = pack_coverage_capture($date, ['view' => 'route'], [
        'user_id' => $driverUserId,
        'user_role_slug' => 'driver',
        'user_driver_id' => (int)$drivers[0],
        'user_display_name' => 'Pack Driver',
        'user_email' => 'pack-driver@example.test',
    ]);
    $northProductName = (string)$db->query('SELECT name FROM products WHERE id = ' . (int)$productA)->fetchColumn();
    assert_true(strpos($driverPage['html'], 'pack-van') !== false, 'driver pack list renders the van checklist');
    assert_true($northProductName !== '' && strpos($driverPage['html'], htmlspecialchars($northProductName, ENT_QUOTES, 'UTF-8')) !== false, 'driver pack list names a product on that driver van');
    assert_true(strpos($driverPage['html'], 'customer_record.php') === false, 'driver pack list HTML contains no customer_record.php link');
    assert_true(strpos($driverPage['html'], 'driver_load.php') === false, 'driver pack list HTML contains no driver_load.php link');
    assert_true(strpos($driverPage['html'], 'id="pack-route-' . (int)$drivers[1] . '"') === false, 'driver pack list does not render the other driver route id');
    assert_true(strpos($driverPage['html'], 'data-check-key="' . $southKey . '"') === false, 'driver pack list does not render the other driver check key');

    $managerUserId = (int)$db->query("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.slug = 'manager' ORDER BY u.id LIMIT 1")->fetchColumn();
    $createdManagerUserId = 0;
    if ($managerUserId <= 0) {
        $managerRoleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'manager' LIMIT 1")->fetchColumn();
        $db->prepare(
            'INSERT INTO users (email, password_hash, login_code, display_name, role_id, driver_id, is_active)
             VALUES (?, ?, ?, ?, ?, NULL, 1)'
        )->execute([
            'pack-coverage-manager@example.test',
            password_hash('0198', PASSWORD_DEFAULT),
            '0198',
            'Pack Coverage Manager',
            $managerRoleId,
        ]);
        $createdManagerUserId = (int)$db->lastInsertId();
        $managerUserId = $createdManagerUserId;
    }
    $managerSession = [
        'user_id' => $managerUserId,
        'user_role_slug' => 'manager',
        'user_display_name' => 'Pack Coverage Manager',
        'user_email' => 'pack-manager@example.test',
    ];
    $managerPage = pack_coverage_capture($date, ['view' => 'route'], $managerSession);
    assert_true(strpos($managerPage['html'], 'customer_record.php') !== false, 'manager pack list links the customer hub');
    assert_true(strpos($managerPage['html'], 'driver_load.php') !== false, 'manager pack list links driver pickup loads');
    assert_true(strpos($managerPage['html'], 'id="pack-route-0"') !== false, 'manager pack list still renders the unassigned route sheet');
    assert_true(strpos($managerPage['html'], '__pack_store_loose') !== false, 'manager pack list names the unassigned store');

    $driverModePage = pack_coverage_capture($date, ['view' => 'route'], $managerSession + [
        'bakery_staff_driver_mode' => (int)$drivers[0],
    ]);
    assert_true(strpos($driverModePage['html'], 'id="pack-route-' . (int)$drivers[0] . '"') !== false, 'driver workspace renders that driver route sheet');
    assert_true(strpos($driverModePage['html'], 'data-check-key="' . $northKey . '"') !== false, 'driver workspace renders that driver check key');
    assert_true(strpos($driverModePage['html'], '__pack_store_north') !== false, 'driver workspace names that driver store');
    assert_true(strpos($driverModePage['html'], 'id="pack-route-' . (int)$drivers[1] . '"') === false, 'driver workspace does not render the other driver route id');
    assert_true(strpos($driverModePage['html'], 'data-check-key="' . $southKey . '"') === false, 'driver workspace does not render the other driver check key');

    $salesUserId = (int)$db->query("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.slug = 'sales' ORDER BY u.id LIMIT 1")->fetchColumn();
    $createdSalesUserId = 0;
    if ($salesUserId <= 0) {
        $salesRoleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'sales' LIMIT 1")->fetchColumn();
        if ($salesRoleId <= 0) {
            $db->exec("INSERT INTO roles (slug, name, description) VALUES ('sales', 'Sales', 'Customer lookup')");
            $salesRoleId = (int)$db->lastInsertId();
        }
        $db->prepare(
            'INSERT INTO users (email, password_hash, login_code, display_name, role_id, driver_id, is_active)
             VALUES (?, ?, ?, ?, ?, NULL, 1)'
        )->execute([
            'pack-coverage-sales@example.test',
            password_hash('0197', PASSWORD_DEFAULT),
            '0197',
            'Pack Coverage Sales',
            $salesRoleId,
        ]);
        $createdSalesUserId = (int)$db->lastInsertId();
        $salesUserId = $createdSalesUserId;
    }
    $salesPage = pack_coverage_capture($date, ['view' => 'product'], [
        'user_id' => $salesUserId,
        'user_role_slug' => 'sales',
        'user_display_name' => 'Pack Coverage Sales',
        'user_email' => 'pack-sales@example.test',
    ]);
    assert_true(strpos($salesPage['html'], 'customer_record.php') !== false, 'sales pack list links the customer hub');
    assert_true(strpos($salesPage['html'], 'driver_load.php') === false, 'sales pack list does not link driver pickup loads');

    $bakerUserId = (int)$db->query("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.slug = 'baker' ORDER BY u.id LIMIT 1")->fetchColumn();
    $createdBakerUserId = 0;
    if ($bakerUserId <= 0) {
        $bakerRoleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'baker' LIMIT 1")->fetchColumn();
        if ($bakerRoleId <= 0) {
            $db->exec("INSERT INTO roles (slug, name, description) VALUES ('baker', 'Baker', 'Production and pack list only')");
            $bakerRoleId = (int)$db->lastInsertId();
        }
        $db->prepare(
            'INSERT INTO users (email, password_hash, login_code, display_name, role_id, driver_id, is_active)
             VALUES (?, ?, ?, ?, ?, NULL, 1)'
        )->execute([
            'pack-coverage-baker@example.test',
            password_hash('0196', PASSWORD_DEFAULT),
            '0196',
            'Pack Coverage Baker',
            $bakerRoleId,
        ]);
        $createdBakerUserId = (int)$db->lastInsertId();
        $bakerUserId = $createdBakerUserId;
    }
    if (table_exists($db, 'baker_product_lines')) {
        foreach ($db->query('SELECT id FROM product_lines') as $lineRow) {
            $db->prepare('INSERT IGNORE INTO baker_product_lines (baker_user_id, product_line_id) VALUES (?, ?)')
                ->execute([$bakerUserId, (int)$lineRow['id']]);
        }
    }
    $classicFile = dirname(__DIR__) . '/storage/baker_nav_classic';
    $classicExisted = is_file($classicFile);
    if (!$classicExisted) {
        if (!is_dir(dirname($classicFile))) {
            mkdir(dirname($classicFile), 0775, true);
        }
        file_put_contents($classicFile, "classic\n");
    }
    $bakerPage = pack_coverage_capture($date, ['view' => 'product'], [
        'user_id' => $bakerUserId,
        'user_role_slug' => 'baker',
        'user_display_name' => 'Pack Coverage Baker',
        'user_email' => 'pack-baker@example.test',
    ]);
    if (!$classicExisted && is_file($classicFile)) {
        unlink($classicFile);
    }
    assert_true(strpos($bakerPage['html'], 'customer_record.php') === false, 'baker pack list does not link the customer hub');
    assert_true(strpos($bakerPage['html'], 'driver_load.php') === false, 'baker pack list does not link driver pickup loads');
    assert_true(strpos($bakerPage['html'], '__pack_store_north') !== false, 'baker pack list shows the store name as plain text');
    assert_true(strpos($bakerPage['html'], 'pack-customer-link') === false, 'baker pack list does not wrap the store name in a customer link');

    $dannyId = (int)$db->query("SELECT id FROM users WHERE display_name = 'Danny' ORDER BY id LIMIT 1")->fetchColumn();
    assert_true($dannyId > 0, 'Danny admin fixture can open Baker Day pack');
    $previousSession = $_SESSION ?? [];
    $_SESSION = [
        'user_id' => $dannyId,
        'user_role_slug' => 'administrator',
        'user_display_name' => 'Danny',
        'user_email' => 'danny@example.test',
    ];
    $_GET = ['date' => $date, 'stage' => 'pack'];
    $_REQUEST = $_GET;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['PHP_SELF'] = '/baker_day.php';
    $previousCwd = getcwd();
    chdir(dirname(__DIR__));
    ob_start();
    try {
        @include 'baker_day.php';
    } finally {
        $bakerDayHtml = (string)ob_get_clean();
        if ($previousCwd !== false) {
            chdir($previousCwd);
        }
    }
    $_SESSION = $previousSession;
    $packKeys = [];
    if (preg_match_all('/data-check-key="(c\d+_p\d+)"/', $managerPage['html'], $packKeyMatch)) {
        $packKeys = array_values(array_unique($packKeyMatch[1]));
    }
    $bakerKeys = [];
    if (preg_match_all('/data-toggle-pack="(c\d+_p\d+)"/', $bakerDayHtml, $bakerKeyMatch)) {
        $bakerKeys = array_values(array_unique($bakerKeyMatch[1]));
    }
    sort($packKeys);
    sort($bakerKeys);
    assert_true($packKeys !== [] && $packKeys === $bakerKeys, 'Baker Day pack stage renders the same pack line keys as Pack List');

    if ($createdDriverUserId > 0) {
        $db->prepare('DELETE FROM users WHERE id = ? AND email = ?')->execute([$createdDriverUserId, 'pack-coverage-driver@example.test']);
    }
    if ($createdManagerUserId > 0) {
        $db->prepare('DELETE FROM users WHERE id = ? AND email = ?')->execute([$createdManagerUserId, 'pack-coverage-manager@example.test']);
    }
    if ($createdSalesUserId > 0) {
        $db->prepare('DELETE FROM users WHERE id = ? AND email = ?')->execute([$createdSalesUserId, 'pack-coverage-sales@example.test']);
    }
    if ($createdBakerUserId > 0) {
        if (table_exists($db, 'baker_product_lines')) {
            $db->prepare('DELETE FROM baker_product_lines WHERE baker_user_id = ?')->execute([$createdBakerUserId]);
        }
        $db->prepare('DELETE FROM users WHERE id = ? AND email = ?')->execute([$createdBakerUserId, 'pack-coverage-baker@example.test']);
    }
} catch (Throwable $e) {
    echo 'FAIL  uncaught ' . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $GLOBALS['TEST_FAIL']++;
} finally {
    try {
        if (bakery_production_plan_commits_ready($db)) {
            $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date = ?')->execute([$date]);
        }
        pack_coverage_wipe($db, $date, $customerIds, $createdProductIds);
        if (!empty($createdDriverUserId)) {
            $db->prepare('DELETE FROM users WHERE id = ? AND email = ?')->execute([(int)$createdDriverUserId, 'pack-coverage-driver@example.test']);
        }
        if (!empty($createdManagerUserId)) {
            $db->prepare('DELETE FROM users WHERE id = ? AND email = ?')->execute([(int)$createdManagerUserId, 'pack-coverage-manager@example.test']);
        }
        if (!empty($createdSalesUserId)) {
            $db->prepare('DELETE FROM users WHERE id = ? AND email = ?')->execute([(int)$createdSalesUserId, 'pack-coverage-sales@example.test']);
        }
        if (!empty($createdBakerUserId)) {
            if (table_exists($db, 'baker_product_lines')) {
                $db->prepare('DELETE FROM baker_product_lines WHERE baker_user_id = ?')->execute([(int)$createdBakerUserId]);
            }
            $db->prepare('DELETE FROM users WHERE id = ? AND email = ?')->execute([(int)$createdBakerUserId, 'pack-coverage-baker@example.test']);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'pack cleanup failed: ' . $e->getMessage() . "\n");
    }
}

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
