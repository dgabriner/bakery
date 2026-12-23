<?php
/**
 * Dated beats standing per customer — never all-or-nothing per date.
 * Usage: php tests/run_operating_demand_tests.php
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
require_once $root . '/includes/demand_review.php';
require_once $root . '/includes/daily_order_generation.php';
require_once $root . '/includes/customer_order_mutations.php';
require_once $root . '/includes/ingredient_requirements.php';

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

$productId = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
if ($productId <= 0) {
    fwrite(STDERR, "Need at least one product on bakerysf_test\n");
    exit(1);
}

$date = date('Y-m-d', strtotime('+45 days'));
$weekday = bakery_standing_day_from_date($date);
echo "Test date: $date (weekday $weekday) product $productId\n";

// An interrupted earlier run leaves the named fixture customers behind and
// every rerun then double-counts them. Clear any orphans before inserting.
$orphanCleanup = static function () use ($db): void {
    $stale = $db->query(
        "SELECT id FROM customers WHERE name IN ('Demand Flip Cafe', 'Demand Flip Market')"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($stale as $cid) {
        $cid = (int)$cid;
        $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ?');
        $orderIds->execute([$cid]);
        $ids = $orderIds->fetchAll(PDO::FETCH_COLUMN);
        if ($ids) {
            $oph = implode(',', array_fill(0, count($ids), '?'));
            $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($oph)")->execute($ids);
            $db->prepare("DELETE FROM daily_orders WHERE id IN ($oph)")->execute($ids);
        }
        $db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$cid]);
        $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$cid]);
    }
};
$orphanCleanup();

// The snapshot may already carry real standing demand for this product on
// this weekday. Assert our fixtures' contribution as a delta, never absolute.
$baselineQty = (int)(bakery_operating_demand_by_product($db, $date)['by_product'][$productId] ?? 0);

$customerIds = [];
$cleanup = static function () use ($db, $date, &$customerIds): void {
    if ($customerIds === []) {
        return;
    }
    $ph = implode(',', array_fill(0, count($customerIds), '?'));
    $orderIds = $db->prepare("SELECT id FROM daily_orders WHERE customer_id IN ($ph) AND order_date = ?");
    $orderIds->execute(array_merge($customerIds, [$date]));
    $ids = $orderIds->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) {
        $oph = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($oph)")->execute($ids);
        $db->prepare("DELETE FROM daily_orders WHERE id IN ($oph)")->execute($ids);
    }
    $db->prepare("DELETE FROM standing_orders WHERE customer_id IN ($ph)")->execute($customerIds);
    $db->prepare("DELETE FROM customers WHERE id IN ($ph)")->execute($customerIds);
    $customerIds = [];
};

try {
    $insertCustomer = $db->prepare(
        "INSERT INTO customers (name, address, is_active, sfb_origin) VALUES (?, ?, 1, 'human')"
    );
    $insertCustomer->execute(['Demand Flip Cafe', '1 Merge Lane']);
    $datedCustomer = (int)$db->lastInsertId();
    $insertCustomer->execute(['Demand Flip Market', '2 Standing Lane']);
    $standingCustomer = (int)$db->lastInsertId();
    $customerIds = [$datedCustomer, $standingCustomer];
    $assert($datedCustomer > 0 && $standingCustomer > 0, 'synthetic customers inserted');

    $standing = $db->prepare(
        'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)'
    );
    $standing->execute([$datedCustomer, $productId, $weekday, 10]);
    $standing->execute([$standingCustomer, $productId, $weekday, 7]);

    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount)
         VALUES (?, ?, ?, 0)'
    )->execute([$datedCustomer, $date, 'pending']);
    $orderId = (int)$db->lastInsertId();
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
         VALUES (?, ?, ?, 0, 0)'
    )->execute([$orderId, $productId, 3]);

    $demand = bakery_operating_demand_by_product($db, $date);
    $got = (int)($demand['by_product'][$productId] ?? 0);
    $assert($got === $baselineQty + 10, 'mixed date adds dated 3 + standing 7 on top of baseline (got ' . $got . ', baseline ' . $baselineQty . ')');
    $assert(($demand['mix']['mode'] ?? '') === 'merged', 'mix mode is merged when both sources exist');
    $assert(!empty($demand['has_daily']), 'has_daily is true when any dated line exists');
    $assert(($demand['sources'][$productId] ?? '') === 'mixed', 'product source is mixed, not last-write daily');

    $customers = bakery_operating_demand_customers_for_product($db, $date, $productId);
    $byId = [];
    foreach ($customers as $row) {
        $byId[(int)$row['id']] = $row;
    }
    $assert(isset($byId[$datedCustomer], $byId[$standingCustomer]), 'explorer lists both customers');
    $assert((int)$byId[$datedCustomer]['quantity'] === 3 && $byId[$datedCustomer]['source'] === 'daily', 'dated customer contributes 3 as daily');
    $assert((int)$byId[$standingCustomer]['quantity'] === 7 && $byId[$standingCustomer]['source'] === 'standing', 'standing-only customer still contributes 7');
    $assert((int)($byId[$datedCustomer]['daily_order_id'] ?? 0) === $orderId, 'dated explorer row carries the daily order id');
    $assert(strpos((string)$byId[$datedCustomer]['origin_href'], 'daily_orders.php') !== false, 'dated origin opens Daily Orders');
    $assert(strpos((string)$byId[$datedCustomer]['origin_href'], '#order-' . $orderId) !== false, 'dated origin opens that order');
    $assert(strpos((string)$byId[$datedCustomer]['origin_href'], 'product_id=' . $productId) !== false, 'dated origin keeps the product');
    $assert(strpos((string)$byId[$standingCustomer]['origin_href'], 'standing_orders_manager.php') !== false, 'standing origin opens Standing Orders');
    $assert(strpos((string)$byId[$standingCustomer]['origin_href'], 'customer_id=' . $standingCustomer) !== false, 'standing origin names the customer');
    $assert(strpos((string)$byId[$datedCustomer]['customer_href'], 'customer_record.php?customer_id=' . $datedCustomer) !== false, 'customer name opens the customer record');

    $page = file_get_contents($root . DIRECTORY_SEPARATOR . 'product_distribution.php');
    $assert(
        is_string($page) && strpos($page, 'bakery_operating_demand_by_product') !== false,
        'product_distribution uses operating demand helper'
    );
    $assert(
        is_string($page) && strpos($page, '$demand[\'has_daily\']') === false,
        'product_distribution chip is not the old all-or-nothing has_daily flag'
    );
    $assert(
        is_string($page) && strpos($page, 'bakery_distribution_required_origins_html') !== false,
        'product_distribution shows where each required quantity comes from'
    );
    $assert(
        is_string($page) && strpos($page, 'customer.customer_href') !== false
            && strpos($page, 'customer.origin_href') !== false,
        'product explorer links each customer to the order source'
    );

    $standard = bakery_distribution_origin_links($date, [
        'source' => 'pan_dulce_standard',
        'customer_id' => $standingCustomer,
        'customer_name' => 'Demand Flip Market',
        'product_id' => $productId,
    ]);
    $assert(
        $standard['origin_href'] === 'pan_dulce_quantities.php#product-' . $productId,
        'standard origin opens that Pan Dulce standard'
    );
    $standingList = bakery_distribution_source_list_href('standing', $date, $productId, $weekday, 'Pan Dulce');
    $assert(
        strpos($standingList, 'day=' . $weekday) !== false && strpos($standingList, 'product_line=Pan+Dulce') !== false,
        'standing list link keeps the weekday and product line'
    );
    $html = bakery_distribution_required_origins_html(3, [
        'totals' => ['daily' => 3, 'standing' => 0, 'pan_dulce_standard' => 0],
        'rows' => [[
            'name' => '<Cafe & Co>',
            'zone' => 'No Zone',
            'quantity' => 3,
            'source' => 'daily',
            'customer_href' => 'customer_record.php?customer_id=9',
            'origin_href' => 'daily_orders.php?date=' . $date . '#order-9',
        ]],
    ], $date, $productId, $weekday, 'Pan Dulce');
    $assert(strpos($html, '<Cafe') === false && strpos($html, '&lt;Cafe &amp; Co&gt;') !== false, 'source list escapes customer names');
    $assert(
        strpos($html, 'Where this comes from') !== false || strpos($html, 'De dónde sale') !== false,
        'required cell says where the quantity comes from'
    );
    $assert(strpos($html, 'daily_orders.php') !== false, 'required cell links the dated total');

    $managerJs = file_get_contents($root . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'standing_orders_manager.js');
    $assert(is_string($managerJs) && strpos($managerJs, "params.get('day')") !== false, 'standing manager accepts a day link');
    $assert(is_string($managerJs) && strpos($managerJs, "params.get('product_line')") !== false, 'standing manager accepts a product line link');
    $standards = file_get_contents($root . DIRECTORY_SEPARATOR . 'pan_dulce_quantities.php');
    $assert(is_string($standards) && strpos($standards, 'id="product-') !== false, 'Pan Dulce standard rows can be opened from a product link');

    $loaded = bakery_ingredient_requirements_load_products($db, $date, 'demand');
    $ingQty = null;
    foreach ($loaded['products'] as $row) {
        if ((int)$row['product_id'] === $productId) {
            $ingQty = (int)$row['demand_quantity'];
            break;
        }
    }
    $assert($ingQty === $baselineQty + 10, 'ingredient demand source uses merged operating demand (got ' . var_export($ingQty, true) . ', baseline ' . $baselineQty . ')');
    $assert(
        ($loaded['demand_mode'] ?? '') === 'merged',
        'ingredient demand_mode is merged, not daily_orders-only (got ' . (string)($loaded['demand_mode'] ?? '') . ')'
    );

    bakery_demand_review_memo_enable();
    try {
        $memoBefore = (int)(bakery_operating_demand_by_product($db, $date)['by_product'][$productId] ?? 0);
        $db->prepare('UPDATE daily_order_items SET quantity = quantity + 4 WHERE daily_order_id = ? AND product_id = ?')
            ->execute([$orderId, $productId]);
        $memoHeld = (int)(bakery_operating_demand_by_product($db, $date)['by_product'][$productId] ?? 0);
        $assert($memoHeld === $memoBefore, 'one read reuses the demand snapshot after a later write');
        bakery_demand_review_memo_clear();
        $memoAfter = (int)(bakery_operating_demand_by_product($db, $date)['by_product'][$productId] ?? 0);
        $assert($memoAfter === $memoBefore + 4, 'clearing the snapshot sees the new dated quantity');
    } finally {
        bakery_demand_review_memo_disable();
    }
} catch (Throwable $e) {
    echo 'FAIL  ' . $e->getMessage() . "\n";
    $fail++;
} finally {
    $cleanup();
}

$lifeDate = date('Y-m-d', strtotime('+52 days'));
$lifeWeekday = bakery_standing_day_from_date($lifeDate);
$pastDate = date('Y-m-d', strtotime('-12 days'));
$lifeIds = [];
$lifeCleanup = static function () use ($db, $lifeDate, $pastDate, &$lifeIds): void {
    if ($lifeIds === []) {
        return;
    }
    $ph = implode(',', array_fill(0, count($lifeIds), '?'));
    $orderIds = $db->prepare("SELECT id FROM daily_orders WHERE customer_id IN ($ph) AND order_date IN (?, ?)");
    $orderIds->execute(array_merge($lifeIds, [$lifeDate, $pastDate]));
    $ids = $orderIds->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) {
        $oph = implode(',', array_fill(0, count($ids), '?'));
        if (table_exists($db, 'daily_order_assignments')) {
            $db->prepare("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($oph)")->execute($ids);
        }
        $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($oph)")->execute($ids);
        $db->prepare("DELETE FROM daily_orders WHERE id IN ($oph)")->execute($ids);
    }
    if (table_exists($db, 'standing_order_pauses')) {
        $db->prepare("DELETE FROM standing_order_pauses WHERE customer_id IN ($ph)")->execute($lifeIds);
    }
    $db->prepare("DELETE FROM standing_orders WHERE customer_id IN ($ph)")->execute($lifeIds);
    if (table_exists($db, 'standing_routes')) {
        $db->prepare("DELETE FROM standing_routes WHERE customer_id IN ($ph)")->execute($lifeIds);
    }
    $db->prepare("DELETE FROM customers WHERE id IN ($ph)")->execute($lifeIds);
    $lifeIds = [];
};
$lifeCleanup();

try {
    $insertLife = $db->prepare(
        "INSERT INTO customers (name, address, is_active, sfb_origin) VALUES (?, ?, 1, 'human')"
    );
    $insertLife->execute(['Inactive Future Cafe', '10 Close Lane']);
    $genId = (int)$db->lastInsertId();
    $insertLife->execute(['Inactive History Cafe', '11 History Lane']);
    $histId = (int)$db->lastInsertId();
    $insertLife->execute(['Inactive Edited Cafe', '12 Edit Lane']);
    $editId = (int)$db->lastInsertId();
    $insertLife->execute(['Inactive Pause Cafe', '13 Pause Lane']);
    $pauseId = (int)$db->lastInsertId();
    $lifeIds = [$genId, $histId, $editId, $pauseId];
    $assert($genId > 0 && $histId > 0 && $editId > 0 && $pauseId > 0, 'inactive-lifecycle fixture customers inserted');

    $standingLife = $db->prepare(
        'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)'
    );
    $standingLife->execute([$genId, $productId, $lifeWeekday, 9]);
    $standingLife->execute([$editId, $productId, $lifeWeekday, 9]);
    $standingLife->execute([$pauseId, $productId, $lifeWeekday, 4]);

    if (table_exists($db, 'standing_order_pauses')) {
        $db->prepare('INSERT INTO standing_order_pauses (customer_id, week_start) VALUES (?, ?)')
            ->execute([$pauseId, bakery_week_start_monday($lifeDate)]);
        // A raw insert bypasses the writer, which refreshes the request cache.
        bakery_customer_paused_week_starts_forget();
    }

    $driverId = 0;
    if (table_exists($db, 'drivers')) {
        $driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
    }

    bakery_generate_daily_orders_from_standing($db, $lifeDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => $driverId > 0,
    ]);

    $orderFor = static function (int $cid) use ($db, $lifeDate): int {
        $st = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ?');
        $st->execute([$cid, $lifeDate]);
        return (int)$st->fetchColumn();
    };
    $genOrderId = $orderFor($genId);
    $editOrderId = $orderFor($editId);
    $assert($genOrderId > 0, 'scenario A generated a future dated order while active');
    $assert($editOrderId > 0, 'scenario C generated a future dated order to edit');

    $db->prepare('UPDATE daily_order_items SET quantity = 15, line_total = 0 WHERE daily_order_id = ? AND product_id = ?')
        ->execute([$editOrderId, $productId]);

    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, ?, 0)'
    )->execute([$histId, $pastDate, 'delivered']);
    $histOrderId = (int)$db->lastInsertId();
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 0, 0)'
    )->execute([$histOrderId, $productId, 6]);

    $retA = bakery_customer_apply_active_status($db, $genId, false, 'closed for season');
    $assert((int)$retA['retired']['orders_retired'] >= 1, 'scenario A retired the generated future order');
    $itemCount = $db->prepare('SELECT COUNT(*) FROM daily_order_items WHERE daily_order_id = ?');
    $itemCount->execute([$genOrderId]);
    $assert((int)$itemCount->fetchColumn() === 0, 'scenario A cleared future items, kept the dated shell');
    $shell = $db->prepare('SELECT id FROM daily_orders WHERE id = ?');
    $shell->execute([$genOrderId]);
    $assert((int)$shell->fetchColumn() === $genOrderId, 'scenario A did not delete the dated order row');

    $lifeById = [];
    foreach (bakery_operating_demand_customers_for_product($db, $lifeDate, $productId) as $row) {
        $lifeById[(int)$row['id']] = $row;
    }
    $assert(!isset($lifeById[$genId]), 'scenario A inactive generated demand is out of operating demand');

    bakery_generate_daily_orders_from_standing($db, $lifeDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => false,
    ]);
    $itemCount->execute([$genOrderId]);
    $assert((int)$itemCount->fetchColumn() === 0, 'scenario A regeneration does not recreate inactive demand');

    $retB = bakery_customer_apply_active_status($db, $histId, false, 'closed');
    $histItems = $db->prepare('SELECT quantity FROM daily_order_items WHERE daily_order_id = ?');
    $histItems->execute([$histOrderId]);
    $assert((int)$histItems->fetchColumn() === 6, 'scenario B historical delivered items unchanged');
    $histById = [];
    foreach (bakery_operating_demand_customers_for_product($db, $pastDate, $productId) as $row) {
        $histById[(int)$row['id']] = $row;
    }
    $assert(isset($histById[$histId]) && (int)$histById[$histId]['quantity'] === 6, 'scenario B historical demand still visible on its date');
    $assert((int)($retB['retired']['orders_retired'] ?? 0) === 0, 'scenario B retired no historical orders');

    $retC = bakery_customer_apply_active_status($db, $editId, false, 'moved away');
    $assert((int)$retC['retired']['orders_retired'] >= 1, 'scenario C retires future manually edited demand');
    $itemCount->execute([$editOrderId]);
    $assert((int)$itemCount->fetchColumn() === 0, 'scenario C cleared edited future items');
    $editCust = [];
    foreach (bakery_operating_demand_customers_for_product($db, $lifeDate, $productId) as $row) {
        $editCust[(int)$row['id']] = true;
    }
    $assert(!isset($editCust[$editId]), 'scenario C edited future demand is out of operating demand');

    $pauseSeen = false;
    foreach (bakery_operating_demand_customers_for_product($db, $lifeDate, $productId) as $row) {
        if ((int)$row['id'] === $pauseId) {
            $pauseSeen = true;
        }
    }
    $assert(!$pauseSeen, 'scenario D paused active customer has no operating demand');
    $pauseActive = (int)$db->query('SELECT is_active FROM customers WHERE id = ' . (int)$pauseId)->fetchColumn();
    $assert($pauseActive === 1, 'scenario D pause is not inactivity');
    $pauseHasDaily = $db->prepare('SELECT COUNT(*) FROM daily_orders WHERE customer_id = ? AND order_date = ?');
    $pauseHasDaily->execute([$pauseId, $lifeDate]);
    $assert((int)$pauseHasDaily->fetchColumn() === 0, 'scenario D pause never materialized a dated order');

    if ($driverId > 0 && table_exists($db, 'daily_order_assignments') && $genOrderId > 0) {
        $assignCount = $db->prepare('SELECT COUNT(*) FROM daily_order_assignments WHERE daily_order_id = ?');
        $assignCount->execute([$genOrderId]);
        $assert((int)$assignCount->fetchColumn() === 0, 'scenario E pending future assignment removed on deactivate');
    } else {
        echo "NOTE  no driver/assignments table — skip scenario E assignment assert\n";
    }

    $again = bakery_customer_apply_active_status($db, $genId, false, 'closed for season');
    $assert((int)$again['retired']['orders_retired'] === 0, 'scenario F second deactivate is a no-op');
    $itemCount->execute([$genOrderId]);
    $assert((int)$itemCount->fetchColumn() === 0, 'scenario F remains retired');

    bakery_customer_apply_active_status($db, $genId, true, '');
    $activeAgain = (int)$db->query('SELECT is_active FROM customers WHERE id = ' . (int)$genId)->fetchColumn();
    $assert($activeAgain === 1, 'scenario G customer is active again');
    $itemCount->execute([$genOrderId]);
    $assert((int)$itemCount->fetchColumn() === 0, 'scenario G does not auto-revive retired items');
    bakery_generate_daily_orders_from_standing($db, $lifeDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => false,
    ]);
    $itemCount->execute([$genOrderId]);
    $assert((int)$itemCount->fetchColumn() === 1, 'scenario G generation recreates standing-derived items on the existing shell');
    $qtyStmt = $db->prepare('SELECT quantity FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
    $qtyStmt->execute([$genOrderId, $productId]);
    $assert((int)$qtyStmt->fetchColumn() === 9, 'scenario G regenerated quantity matches standing');

    if (bakery_customer_archive_ready($db)) {
        $archState = $db->prepare('SELECT is_active, archived_at, inactive_reason FROM customers WHERE id = ?');
        $notArchived = $db->prepare(
            'SELECT COUNT(*) FROM customers c WHERE c.id = ? AND ' . bakery_customer_not_archived_sql($db, 'c')
        );

        $arch = bakery_customer_set_archived($db, $genId, true, 'store closed');
        $archState->execute([$genId]);
        $row = $archState->fetch(PDO::FETCH_ASSOC);
        $assert((int)$row['is_active'] === 0, 'scenario H archiving an active customer makes them inactive');
        $assert($row['archived_at'] !== null, 'scenario H archive stamps archived_at');
        $assert($row['inactive_reason'] === 'store closed', 'scenario H archive reason is kept as the inactive reason');
        $assert((int)($arch['retired']['orders_retired'] ?? 0) >= 1, 'scenario H archive retires future demand');
        $itemCount->execute([$genOrderId]);
        $assert((int)$itemCount->fetchColumn() === 0, 'scenario H archive cleared future items');
        $notArchived->execute([$genId]);
        $assert((int)$notArchived->fetchColumn() === 0, 'scenario H list filter leaves the archived customer out');
        $stampedAt = $row['archived_at'];

        $archAgain = bakery_customer_set_archived($db, $genId, true, 'store closed');
        $archState->execute([$genId]);
        $assert($archAgain['retired'] === null && $archState->fetch(PDO::FETCH_ASSOC)['archived_at'] === $stampedAt,
            'scenario H second archive is a no-op');

        bakery_customer_set_archived($db, $genId, false);
        $archState->execute([$genId]);
        $row = $archState->fetch(PDO::FETCH_ASSOC);
        $assert($row['archived_at'] === null, 'scenario H unarchive clears archived_at');
        $assert((int)$row['is_active'] === 0, 'scenario H unarchive leaves the customer inactive');
        $notArchived->execute([$genId]);
        $assert((int)$notArchived->fetchColumn() === 1, 'scenario H unarchived customer is back in lists');

        bakery_customer_set_archived($db, $genId, true, '');
        bakery_customer_apply_active_status($db, $genId, true, '');
        $archState->execute([$genId]);
        $row = $archState->fetch(PDO::FETCH_ASSOC);
        $assert((int)$row['is_active'] === 1 && $row['archived_at'] === null, 'scenario H reactivating also unarchives');
    } else {
        echo "NOTE  customers.archived_at missing (migration 127) — skip archive scenario H\n";
    }

    bakery_customer_apply_active_status($db, $editId, true, '');
    $db->prepare('UPDATE daily_orders SET status = ? WHERE id = ?')->execute(['out_for_delivery', $editOrderId]);
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 0, 0)'
    )->execute([$editOrderId, $productId, 2]);
    $prot = bakery_customer_apply_active_status($db, $editId, false, 'closed while rolling');
    $assert((int)$prot['retired']['orders_protected'] >= 1, 'in-progress future order is protected');
    $qtyStmt->execute([$editOrderId, $productId]);
    $assert((int)$qtyStmt->fetchColumn() === 2, 'protected in-progress items are not cleared');
} catch (Throwable $e) {
    echo 'FAIL  inactive lifecycle: ' . $e->getMessage() . "\n";
    $fail++;
} finally {
    $lifeCleanup();
}

$assert(bakery_order_line_is_goods(['quantity' => 10, 'is_store_credit' => 0]) === true, 'a normal line is goods');
$assert(bakery_order_line_is_goods(['quantity' => 4]) === true, 'a line with no credit flag is goods');
$assert(bakery_order_line_is_goods(['quantity' => 143, 'is_store_credit' => 1]) === false, 'a door-credit line is not goods');
$assert(bakery_order_line_is_goods(['is_store_credit' => '1']) === false, 'a credit flag stored as text is not goods');
$goodsSql = bakery_order_goods_only_sql($db, 'doi');
$assert(strpos($goodsSql, 'doi.is_store_credit') !== false && strpos($goodsSql, 'COALESCE') !== false, 'goods SQL keeps credit lines out of a doi query');
$assert(bakery_order_goods_only_sql($db) !== '' && strpos(bakery_order_goods_only_sql($db), 'doi.') === false, 'goods SQL without an alias names the column alone');
$goodsCondition = bakery_order_goods_condition_sql($db, 'doi');
$assert($goodsCondition !== '' && strpos($goodsCondition, 'AND') === false, 'bare goods condition has no leading AND');
$assert(bakery_order_goods_only_sql($db, 'doi') === ' AND ' . $goodsCondition, 'AND goods SQL is the bare condition with AND');

$creditDate = '2099-06-04';
$creditCustomerId = 0;
$creditOrderId = 0;
try {
    $goodsProductId = (int)$db->query('SELECT id FROM products WHERE name <> \'Store credit\' ORDER BY id LIMIT 1')->fetchColumn();
    $assert($goodsProductId > 0, 'a real product exists for the credit check');
    bakery_demand_review_memo_disable();
    $piecesBeforeOrder = (int)(bakery_operating_demand_by_product($db, $creditDate)['by_product'][$goodsProductId] ?? 0);
    $creditProductId = (int)$db->query("SELECT id FROM products WHERE name = 'Store credit' LIMIT 1")->fetchColumn();
    if ($creditProductId <= 0) {
        $db->prepare("INSERT INTO products (name, price, description) VALUES ('Store credit', 0.00, ?)")
            ->execute(['Negative line for credits taken back at the door']);
        $creditProductId = (int)$db->lastInsertId();
    }
    $db->prepare("INSERT INTO customers (name, address, is_active, sfb_origin) VALUES ('Door Credit Cafe', '9 Credit Lane', 1, 'human')")
        ->execute();
    $creditCustomerId = (int)$db->lastInsertId();
    $headerDollars = 25.00;
    $db->prepare('INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, ?, ?)')
        ->execute([$creditCustomerId, $creditDate, 'pending', $headerDollars]);
    $creditOrderId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit) VALUES (?, ?, ?, ?, ?, 0)')
        ->execute([$creditOrderId, $goodsProductId, 10, 4.00, 40.00]);
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit) VALUES (?, ?, ?, ?, ?, 1)')
        ->execute([$creditOrderId, $creditProductId, 143, 4.00, -15.00]);

    $rawPieces = (int)$db->query('SELECT COALESCE(SUM(quantity), 0) FROM daily_order_items WHERE daily_order_id = ' . $creditOrderId)->fetchColumn();
    $rawDollars = round((float)$db->query('SELECT COALESCE(SUM(line_total), 0) FROM daily_order_items WHERE daily_order_id = ' . $creditOrderId)->fetchColumn(), 2);
    $headerBefore = round((float)$db->query('SELECT total_amount FROM daily_orders WHERE id = ' . $creditOrderId)->fetchColumn(), 2);
    $assert($rawPieces === 153, 'before the goods filter the order sums 10 pieces plus 143 credits (got ' . $rawPieces . ')');
    $assert($rawDollars === 25.00, 'line dollars are 40 minus 15');
    $assert($headerBefore === $headerDollars, 'header dollars start at 25.00');

    bakery_demand_review_memo_disable();
    $demand = bakery_operating_demand_by_product($db, $creditDate);
    $goodsPieces = (int)($demand['by_product'][$goodsProductId] ?? 0);
    $creditPieces = (int)($demand['by_product'][$creditProductId] ?? 0);
    $assert($goodsPieces === $piecesBeforeOrder + 10, 'operating demand keeps the 10 goods pieces and drops the 143 credits (got ' . $goodsPieces . ', before ' . $piecesBeforeOrder . ')');
    $assert($creditPieces === 0, 'store credit does not become a product to bake');

    $loaded = bakery_ingredient_requirements_load_products($db, $creditDate, 'demand');
    $ingredientPieces = null;
    foreach ($loaded['products'] as $row) {
        if ((int)$row['product_id'] === $creditProductId) {
            $ingredientPieces = (int)$row['demand_quantity'];
        }
    }
    $assert($ingredientPieces === null || $ingredientPieces === 0, 'the ingredient pull does not take flour for store credit');

    $headerAfter = round((float)$db->query('SELECT total_amount FROM daily_orders WHERE id = ' . $creditOrderId)->fetchColumn(), 2);
    $lineDollarsAfter = round((float)$db->query('SELECT COALESCE(SUM(line_total), 0) FROM daily_order_items WHERE daily_order_id = ' . $creditOrderId)->fetchColumn(), 2);
    $assert($headerAfter === $headerBefore && $lineDollarsAfter === $rawDollars, 'reading demand does not change header or line dollars');

    $mixedCustomerDemand = [];
    foreach (bakery_operating_demand_customers_for_product($db, $creditDate, $goodsProductId) as $row) {
        $mixedCustomerDemand[(int)$row['id']] = $row;
    }
    $assert(
        isset($mixedCustomerDemand[$creditCustomerId]) && (int)$mixedCustomerDemand[$creditCustomerId]['quantity'] === 10,
        'mixed goods+credit stop contributes the 10 goods pieces, not 153'
    );

    require_once $root . '/includes/product_inventory.php';
    $driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
    if ($driverId > 0 && bakery_inventory_ready($db)) {
        $db->prepare(
            "INSERT INTO daily_order_assignments
             (daily_order_id, driver_id, delivery_date, route_order, scheduled_delivery_time, delivery_status)
             VALUES (?, ?, ?, 1, '08:00:00', 'pending')"
        )->execute([$creditOrderId, $driverId, $creditDate]);
        $progress = bakery_inventory_load_progress($db, $creditDate);
        $required = 0;
        foreach ($progress['incomplete'] as $row) {
            if ((int)$row['driver_id'] === $driverId) {
                $required = (int)$row['required'];
            }
        }
        $assert($required === 10, 'driver load need is the 10 goods pieces, not 153 (got ' . $required . ')');
    }

    $questionCount = static function (PDO $db): int {
        $row = $db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_ASSOC);
        return (int)($row['Value'] ?? 0);
    };
    bakery_demand_review_memo_disable();
    $tallyOffStart = bakery_demand_review_tally();
    $questionsOffStart = $questionCount($db);
    $offPieces = null;
    for ($i = 0; $i < 7; $i++) {
        $offPieces = (int)(bakery_operating_demand_by_product($db, $creditDate)['by_product'][$goodsProductId] ?? 0);
    }
    $tallyOff = bakery_demand_review_tally();
    $questionsOff = $questionCount($db) - $questionsOffStart;
    $buildsOff = (int)$tallyOff['review_builds'] - (int)$tallyOffStart['review_builds'];

    bakery_demand_review_memo_enable();
    $tallyOnStart = bakery_demand_review_tally();
    $questionsOnStart = $questionCount($db);
    $onPieces = null;
    for ($i = 0; $i < 7; $i++) {
        $onPieces = (int)(bakery_operating_demand_by_product($db, $creditDate)['by_product'][$goodsProductId] ?? 0);
    }
    $tallyOn = bakery_demand_review_tally();
    $questionsOn = $questionCount($db) - $questionsOnStart;
    $buildsOn = (int)$tallyOn['review_builds'] - (int)$tallyOnStart['review_builds'];
    $assert($buildsOff === 7, 'without the memo the same day is built 7 times (got ' . $buildsOff . ')');
    $assert($buildsOn === 1, 'with the memo the same day is built once (got ' . $buildsOn . ')');
    $assert($questionsOn < $questionsOff, 'the memo cuts statements (' . $questionsOn . ' vs ' . $questionsOff . ')');
    $assert($onPieces === $offPieces, 'the memo returns the same piece count');
    echo 'Demand builds ' . $buildsOff . ' -> ' . $buildsOn . '; statements ' . $questionsOff . ' -> ' . $questionsOn . "\n";
} catch (Throwable $e) {
    echo 'FAIL  door credit: ' . $e->getMessage() . "\n";
    $fail++;
} finally {
    bakery_demand_review_memo_disable();
    if ($creditOrderId > 0) {
        if (table_exists($db, 'daily_order_assignments')) {
            $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([$creditOrderId]);
        }
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$creditOrderId]);
        $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$creditOrderId]);
    }
    if ($creditCustomerId > 0) {
        $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$creditCustomerId]);
    }
}

$creditOnlyDate = '2099-06-11';
$creditOnlyWeekday = bakery_standing_day_from_date($creditOnlyDate);
$creditOnlyCustomerId = 0;
$creditOnlyOrderId = 0;
try {
    bakery_demand_review_memo_disable();
    $goodsProductId = (int)$db->query('SELECT id FROM products WHERE name <> \'Store credit\' ORDER BY id LIMIT 1')->fetchColumn();
    $creditProductId = (int)$db->query("SELECT id FROM products WHERE name = 'Store credit' LIMIT 1")->fetchColumn();
    if ($creditProductId <= 0) {
        $db->prepare("INSERT INTO products (name, price, description) VALUES ('Store credit', 0.00, ?)")
            ->execute(['Negative line for credits taken back at the door']);
        $creditProductId = (int)$db->lastInsertId();
    }
    $standingBefore = (int)(bakery_operating_demand_by_product($db, $creditOnlyDate)['by_product'][$goodsProductId] ?? 0);
    $db->prepare("INSERT INTO customers (name, address, is_active, sfb_origin) VALUES ('Credit Only Cafe', '11 Credit Zero Lane', 1, 'human')")
        ->execute();
    $creditOnlyCustomerId = (int)$db->lastInsertId();
    $db->prepare(
        'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)'
    )->execute([$creditOnlyCustomerId, $goodsProductId, $creditOnlyWeekday, 8]);
    $db->prepare('INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, ?, ?)')
        ->execute([$creditOnlyCustomerId, $creditOnlyDate, 'delivered', -6.00]);
    $creditOnlyOrderId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit) VALUES (?, ?, ?, ?, ?, 1)')
        ->execute([$creditOnlyOrderId, $creditProductId, 3, 2.00, -6.00]);

    bakery_demand_review_memo_disable();
    $creditOnlyDemand = bakery_operating_demand_by_product($db, $creditOnlyDate);
    $creditOnlyPieces = (int)($creditOnlyDemand['by_product'][$goodsProductId] ?? 0);
    $assert(
        $creditOnlyPieces === $standingBefore,
        'credit-only dated stop does not fall back to standing 8 (got ' . $creditOnlyPieces . ', standing baseline ' . $standingBefore . ')'
    );
    $creditOnlyCustomers = [];
    foreach (bakery_operating_demand_customers_for_product($db, $creditOnlyDate, $goodsProductId) as $row) {
        $creditOnlyCustomers[(int)$row['id']] = $row;
    }
    $assert(!isset($creditOnlyCustomers[$creditOnlyCustomerId]), 'credit-only dated stop contributes 0 goods pieces');
    $review = bakery_demand_review_build($db, $creditOnlyDate, []);
    $creditOnlyState = null;
    foreach ($review['customers'] as $customer) {
        if ((int)$customer['customer_id'] === $creditOnlyCustomerId) {
            $creditOnlyState = (string)$customer['state'];
            $assert(!empty($customer['has_credit_line']), 'credit-only review row carries the has-credit-line flag');
            $assert((int)$customer['daily_units'] === 0, 'credit-only review daily units stay 0');
        }
    }
    $assert($creditOnlyState === 'changed', 'credit-only dated zero classifies as changed against standing (got ' . var_export($creditOnlyState, true) . ')');
} catch (Throwable $e) {
    echo 'FAIL  credit-only stop: ' . $e->getMessage() . "\n";
    $fail++;
} finally {
    bakery_demand_review_memo_disable();
    if ($creditOnlyOrderId > 0) {
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$creditOnlyOrderId]);
        $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$creditOnlyOrderId]);
    }
    if ($creditOnlyCustomerId > 0) {
        $db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$creditOnlyCustomerId]);
        $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$creditOnlyCustomerId]);
    }
}

foreach ([
    'production.php',
    'production_manager.php',
    'production_center.php',
    'product_manager_plan.php',
    'product_distribution.php',
] as $memoPage) {
    $memoSource = (string)file_get_contents($root . '/' . $memoPage);
    $assert(strpos($memoSource, 'bakery_demand_review_memo_enable()') !== false, $memoPage . ' turns the demand memo on');
    $assert(
        strpos($memoSource, "['GET', 'HEAD']") !== false,
        $memoPage . ' turns the demand memo on only for GET and HEAD'
    );
}

echo $fail === 0 ? "\n$pass passed, 0 failed\n" : "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
