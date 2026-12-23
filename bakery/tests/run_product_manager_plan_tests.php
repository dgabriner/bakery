<?php
/**
 * Product Manager Plan Center board helper.
 *
 * CLI / local bakerysf_test only.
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
require_once $root . '/includes/product_manager_plan.php';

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

$assert(bakery_product_manager_plan_resolve_date('2026-08-22') === '2026-08-22', 'resolve valid date');
$assert(bakery_product_manager_plan_resolve_date('nope', '2026-08-20') === '2026-08-20', 'resolve falls back');
$assert(bakery_product_manager_plan_normalize_family('daily') === BAKERY_PRODUCTION_CADENCE_DAILY, 'family daily');
$assert(bakery_product_manager_plan_normalize_family('sf') === BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR, 'family sf');
$assert(bakery_product_manager_plan_normalize_family('') === 'all', 'family empty → all');

// Friday bake covers Sat–Mon for daily family.
$board = bakery_product_manager_plan_board($db, '2026-08-22', BAKERY_PRODUCTION_CADENCE_DAILY);
$assert($board['delivery_date'] === '2026-08-22', 'board delivery date');
$assert($board['bake_date'] === '2026-08-21', 'Sat delivery baked Friday');
$assert($board['cover_dates'] === ['2026-08-22', '2026-08-23', '2026-08-24'], 'Fri cover Sat-Sun-Mon');
$assert(isset($board['summary']['focus_demand']), 'summary present');
$assert(is_array($board['rows']), 'rows array');

// Row shape when products exist
if ($board['rows'] !== []) {
    $row = $board['rows'][0];
    $assert(isset($row['standard_quantity'], $row['standing_quantity'], $row['focus_demand'], $row['cover_demand'], $row['make_need']), 'row fields');
    $assert(isset($row['demand_by_date']['2026-08-22']), 'per-date demand');
}

$sunday = '2026-08-23';
$productId = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
$activeCustomer = (int)$db->query('SELECT id FROM customers WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
$inactiveId = 0;
$standingSunday0 = false;
$standingInactive = false;
$savedSundayRows = [];
try {
    $savedStmt = $db->prepare('SELECT day_of_week, quantity FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week IN (0, 7)');
    $savedStmt->execute([$activeCustomer, $productId]);
    $savedSundayRows = $savedStmt->fetchAll(PDO::FETCH_ASSOC);
    $beforeBoard = bakery_product_manager_plan_board($db, $sunday, 'all');
    $beforeStanding = 0;
    foreach ($beforeBoard['rows'] as $sundayRow) {
        if ((int)$sundayRow['product_id'] === $productId) {
            $beforeStanding = (int)$sundayRow['standing_quantity'];
        }
    }
    $db->prepare('DELETE FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week IN (0, 7)')
        ->execute([$activeCustomer, $productId]);
    $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, 0, 9)')
        ->execute([$activeCustomer, $productId]);
    $standingSunday0 = true;
    $sundayBoard = bakery_product_manager_plan_board($db, $sunday, 'all');
    $sundayStanding = 0;
    foreach ($sundayBoard['rows'] as $sundayRow) {
        if ((int)$sundayRow['product_id'] === $productId) {
            $sundayStanding = (int)$sundayRow['standing_quantity'];
        }
    }
    $removed = 0;
    foreach ($savedSundayRows as $savedRow) {
        $removed += (int)$savedRow['quantity'];
    }
    $assert($sundayStanding === $beforeStanding - $removed + 9, 'Sunday standing stored as 0 is counted (got ' . $sundayStanding . ')');

    $db->prepare("INSERT INTO customers (name, address, phone, email, is_active) VALUES ('Inactive Plan Fixture', '1 Fixture St', '555-0199', 'inactive-plan@fixture.test', 0)")
        ->execute();
    $inactiveId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, 7, 40)')
        ->execute([$inactiveId, $productId]);
    $standingInactive = true;
    $afterInactive = bakery_product_manager_plan_board($db, $sunday, 'all');
    $afterStanding = 0;
    foreach ($afterInactive['rows'] as $sundayRow) {
        if ((int)$sundayRow['product_id'] === $productId) {
            $afterStanding = (int)$sundayRow['standing_quantity'];
        }
    }
    $assert($afterStanding === $sundayStanding, 'inactive customer standing is left out of the Sunday total');
} finally {
    if ($standingInactive && $inactiveId > 0) {
        $db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$inactiveId]);
        $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$inactiveId]);
    }
    if ($standingSunday0) {
        $db->prepare('DELETE FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week IN (0, 7)')
            ->execute([$activeCustomer, $productId]);
        $restore = $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)');
        foreach ($savedSundayRows as $savedRow) {
            $restore->execute([$activeCustomer, $productId, (int)$savedRow['day_of_week'], (int)$savedRow['quantity']]);
        }
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
