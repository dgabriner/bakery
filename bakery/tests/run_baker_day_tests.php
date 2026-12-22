<?php
/**
 * Danny's baker day: batch scaling, pack piles, and publish.
 * Juan's mix page is not involved. Database: bakerysf_test only.
 *
 * Usage: php tests/run_baker_day_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
/** @var PDO $db */
$db = require __DIR__ . '/harness.php';

require_once $root . '/includes/i18n.php';
require_once $root . '/includes/baker_day.php';
require_once $root . '/includes/ingredient_requirements.php';
require_once $root . '/includes/production_cadence.php';
require_once $root . '/includes/admin_workspace_mode.php';

$_SESSION['user_id'] = 1;
$_SESSION['user_role_slug'] = 'administrator';
$_SESSION['user_display_name'] = 'Danny';

assert_true(bakery_admin_craft_preview_allowed(['role_slug' => 'administrator', 'display_name' => 'Danny']), 'Danny’s admin profile can open the baker day');
assert_true(bakery_admin_craft_preview_allowed(['role_slug' => 'administrator', 'display_name' => 'Danny Gabriner']), 'a longer Danny name still matches');
assert_true(!bakery_admin_craft_preview_allowed(['role_slug' => 'administrator', 'display_name' => 'Pat']), 'another administrator does not get the preview');
assert_true(!bakery_admin_craft_preview_allowed(['role_slug' => 'baker', 'display_name' => 'Danny']), 'a baker named Danny does not get the preview');
assert_true(!bakery_admin_craft_preview_allowed(null), 'signed out does not get the preview');

$fridayEvening = bakery_baker_day_open_delivery('2026-12-11 18:43:00');
$fridayMorning = bakery_baker_day_open_delivery('2026-12-11 08:05:00');
assert_eq('2026-12-11', $fridayEvening['today'], 'Friday evening is still Friday in the bakery clock');
assert_eq('2026-12-12', $fridayEvening['delivery_date'], 'Friday evening opens Saturday, the first delivery of Friday\'s bake');
assert_eq('Saturday', $fridayEvening['day_name'], 'the open sheet is named Saturday, not Friday');
assert_eq($fridayMorning['delivery_date'], $fridayEvening['delivery_date'], 'Friday morning and Friday evening name the same delivery day');
$fridayBakeLabel = bakery_baker_day_tomorrow_bake_label('2026-12-11 18:43:00');
assert_true(strpos($fridayBakeLabel, 'Friday') !== false, 'Friday evening label follows the Friday bake day, not calendar Saturday');
assert_true(strpos($fridayBakeLabel, 'Saturday') === false, 'Friday evening label does not name the Saturday delivery as the bake day');
assert_true(strpos(bakery_baker_day_tomorrow_bake_label('2026-12-11 23:59:00'), 'Saturday') === false, 'late Friday still names the Friday bake day');
assert_true(strpos(bakery_baker_day_tomorrow_bake_label('2026-12-14 06:30:00'), 'Monday') !== false, 'Monday morning label follows the Monday bake day');
assert_true(strpos(bakery_baker_day_tomorrow_bake_label(null, '2026-12-10'), bakery_baker_day_delivery_day_name('2026-12-10')) !== false, 'an explicit bake date names that bake day');

$saturdayNight = bakery_baker_day_open_delivery('2026-12-12 23:10:00');
$sundayEvening = bakery_baker_day_open_delivery('2026-12-13 19:00:00');
$mondayMorning = bakery_baker_day_open_delivery('2026-12-14 06:30:00');
assert_eq('2026-12-13', $saturdayNight['delivery_date'], 'Saturday night opens Sunday');
assert_eq('Sunday', $saturdayNight['day_name'], 'Saturday night names Sunday');
assert_eq('2026-12-14', $sundayEvening['delivery_date'], 'Sunday evening opens Monday');
assert_eq('Monday', $sundayEvening['day_name'], 'Sunday evening names Monday, the last day of Friday\'s bake');
assert_eq('2026-12-15', $mondayMorning['delivery_date'], 'Monday morning opens Tuesday');
assert_eq('Tuesday', bakery_baker_day_delivery_day_name('2026-12-15'), 'Tuesday is named from the delivery date');

$coverNames = [
    bakery_baker_day_delivery_day_name('2026-12-12'),
    bakery_baker_day_delivery_day_name('2026-12-13'),
    bakery_baker_day_delivery_day_name('2026-12-14'),
];
assert_eq(['Saturday', 'Sunday', 'Monday'], $coverNames, 'Friday\'s Saturday-to-Monday deliveries keep their own day names');
$saturdayBake = bakery_production_cadence_bake_date_for_delivery(BAKERY_PRODUCTION_CADENCE_DAILY, '2026-12-12');
assert_eq('2026-12-11', $saturdayBake, 'Saturday pan dulce is baked on Friday');
assert_true(
    bakery_baker_day_delivery_day_name('2026-12-12') !== bakery_baker_day_delivery_day_name((string)$saturdayBake),
    'the sheet names the delivery day, not the Friday bake'
);

$notices = bakery_ingredient_missing_formula_notices([
    [
        'ingredients' => [],
        'formula' => ['total_percentage' => 0],
        'products' => [
            ['product_id' => 9, 'product_name' => 'Budín', 'planned_quantity' => 40],
            ['product_id' => 10, 'product_name' => 'Picon', 'planned_quantity' => 0],
        ],
    ],
    [
        'ingredients' => [['name' => 'Flour']],
        'formula' => ['total_percentage' => 165],
        'products' => [
            ['product_id' => 1, 'product_name' => 'Country', 'planned_quantity' => 12],
        ],
    ],
]);
assert_eq(1, count($notices), 'only pieces with no formula are listed');
assert_eq(40, $notices[0]['pieces'], 'the notice keeps the piece count');
assert_eq('Budín', $notices[0]['product_name'], 'the notice names the product');
assert_eq('40 pieces of Budín have no formula', bakery_ingredient_missing_formula_text(40, 'Budín'), 'a missing formula names the pieces and the product');
assert_eq('1 piece of Puerco has no formula', bakery_ingredient_missing_formula_text(1, 'Puerco'), 'one piece uses the singular sentence');

foreach (['baker_day.php', 'baker_mix.php', 'pack_list.php'] as $memoPage) {
    $memoSource = (string)file_get_contents($root . '/' . $memoPage);
    assert_true(strpos($memoSource, 'bakery_demand_review_memo_enable()') !== false, $memoPage . ' turns the demand memo on');
    assert_true(strpos($memoSource, "'GET', 'HEAD'") !== false, $memoPage . ' turns the memo on for reads only');
}

$scaled = bakery_baker_day_scale_quantities([1 => 10, 2 => 4, 3 => 2], 2.0, 1.0, 16.0);
assert_eq([1 => 20, 2 => 8, 3 => 4], $scaled, 'doubling a batch doubles each shape');

$remainder = bakery_baker_day_scale_quantities([1 => 10, 2 => 1], 1.0, 1.0, 12.0);
assert_eq([1 => 11, 2 => 1], $remainder, 'a leftover piece stays on the largest shape');

$half = bakery_baker_day_scale_quantities([1 => 6, 2 => 4], 0.5, 1.0, 10.0);
assert_eq([1 => 3, 2 => 2], $half, 'a half batch keeps the same split');

$cleared = bakery_baker_day_scale_quantities([1 => 6, 2 => 4], 0.0, 1.0, 10.0);
assert_eq([1 => 0, 2 => 0], $cleared, 'zero batches clears every shape');

assert_eq(2.0, bakery_baker_day_step_batches(1.5, 0.5), 'plus steps up by half a batch');
assert_eq(1.0, bakery_baker_day_step_batches(1.5, -0.5), 'minus steps down by half a batch');
assert_eq(0.0, bakery_baker_day_step_batches(0.5, -0.5), 'minus does not go below zero');

$lines = [
    ['customer_id' => 1, 'customer_name' => "Civic Center Farmer's Market", 'product_id' => 9, 'product_name' => 'Country', 'quantity' => 10],
    ['customer_id' => 2, 'customer_name' => 'Corner Store', 'product_id' => 9, 'product_name' => 'Country', 'quantity' => 6],
    ['customer_id' => 3, 'customer_name' => 'Capp', 'product_id' => 9, 'product_name' => 'Country', 'quantity' => 4],
    ['customer_id' => 4, 'customer_name' => "Noe Valley Farmer's Market", 'product_id' => 9, 'product_name' => 'Country', 'quantity' => 5],
    ['customer_id' => 5, 'customer_name' => 'Walk-in', 'product_id' => 9, 'product_name' => 'Country', 'quantity' => 2],
];
$routes = [
    1 => ['driver_id' => 4, 'driver_name' => 'Ana'],
    2 => ['driver_id' => 4, 'driver_name' => 'Ana'],
    3 => ['driver_id' => 5, 'driver_name' => 'Luis'],
    4 => ['driver_id' => 5, 'driver_name' => 'Luis'],
];
$packed = bakery_baker_day_pack_products($lines, $routes);
assert_eq(1, count($packed), 'one product stays one pack row');
assert_eq(27, $packed[0]['ordered'], 'pile quantities add up to the order');
$byKind = [];
foreach ($packed[0]['piles'] as $pile) {
    $byKind[$pile['kind']] = ($byKind[$pile['kind']] ?? 0) + (int)$pile['quantity'];
}
assert_eq(6, $byKind['driver'] ?? 0, 'the driver pile keeps only the route stops');
assert_eq(10, $byKind['civic_center'] ?? 0, 'Civic Center is its own pile');
assert_eq(5, $byKind['noe_valley'] ?? 0, 'Noe Valley is its own pile');
assert_eq(4, $byKind['capp'] ?? 0, 'Capp is its own pile');
assert_eq(2, $byKind['unassigned'] ?? 0, 'a stop with no driver is unassigned');
$civic = null;
foreach ($packed[0]['piles'] as $pile) {
    if ($pile['kind'] === 'civic_center') {
        $civic = $pile;
    }
}
assert_eq('Ana', $civic['stops'][0]['driver_name'] ?? '', 'the market pile still names the driver who carries it');
$destinations = bakery_baker_day_pack_destinations($packed);
$destByKind = [];
foreach ($destinations as $group) {
    $destByKind[$group['kind']] = ($destByKind[$group['kind']] ?? 0) + (int)$group['quantity'];
}
assert_eq(6, $destByKind['driver'] ?? 0, 'the driver sheet keeps only route pieces');
assert_eq(10, $destByKind['civic_center'] ?? 0, 'the driver sheet still shows Civic Center');
assert_eq(5, $destByKind['noe_valley'] ?? 0, 'the driver sheet still shows Noe Valley');
assert_eq(4, $destByKind['capp'] ?? 0, 'the driver sheet still shows Capp');
assert_eq(27, array_sum($destByKind), 'driver and product sheets count the same pieces');
$ana = null;
foreach ($destinations as $group) {
    if ($group['kind'] === 'driver') {
        $ana = $group;
    }
}
assert_eq('Ana', $ana['driver_name'] ?? '', 'the driver sheet names the driver');
assert_eq('Country', $ana['products'][0]['product_name'] ?? '', 'the driver sheet lists the product under that driver');

foreach (['baker_mix.php', 'production.php', 'pack_list.php'] as $page) {
    $source = (string)file_get_contents($root . '/' . $page);
    assert_true(strpos($source, 'baker_day') === false, $page . ' does not mention the new baker day');
}
$navSource = (string)file_get_contents($root . '/includes/nav.php');
assert_true(strpos($navSource, "elseif (\$navRole === 'baker')") !== false, 'Juan’s baker nav branch is still there');
assert_true(strpos($navSource, 'production.php?date=') !== false, 'Juan’s nav still opens Daily Production');

$manifest = (string)file_get_contents($root . '/scripts/deploy_manifest.ps1');
assert_true(strpos($manifest, "'baker_day.php'") !== false, 'baker_day.php is on the deploy root list');

$date = '2099-11-17';
$productIds = $db->query('SELECT id FROM products ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
$productA = (int)($productIds[0] ?? 0);
$productB = (int)($productIds[1] ?? 0);
assert_true($productA > 0 && $productB > 0 && $productA !== $productB, 'two products exist for the publish check');

$cleanup = static function (PDO $db, string $date): void {
    if (table_exists($db, 'production_plan_commit_items')) {
        $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'production_plan_commits')) {
        $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'production_plan_items')) {
        $db->prepare('DELETE FROM production_plan_items WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'inventory_movements')) {
        $db->prepare('DELETE FROM inventory_movements WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'product_inventory_days')) {
        $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'pack_progress')) {
        $db->prepare('DELETE FROM pack_progress WHERE pack_date = ?')->execute([$date]);
    }
    if (function_exists('bakery_operational_events_ready') && bakery_operational_events_ready($db)) {
        $db->prepare('DELETE FROM operational_events WHERE operational_date = ?')->execute([$date]);
    }
};

$byCustomer = bakery_baker_day_pack_customers($lines, $routes);
assert_eq(5, count($byCustomer), 'customer pack view groups the five stops');
$custSum = 0;
foreach ($byCustomer as $custRow) {
    $custSum += (int)$custRow['quantity'];
}
assert_eq(27, $custSum, 'customer pack view sums to the same 27 ordered pieces');
assert_eq('c2_p9', $packed[0]['piles'][0]['stops'][0]['line_key'] ?? '', 'product pack stops carry shared pack_progress line_key');

try {
    $cleanup($db, $date);
    bakery_production_plan_commits_ensure($db);
    bakery_baker_day_save_products($db, $date, [$productA => 10, $productB => 6], null);
    bakery_production_plan_commit($db, $date, null);
    bakery_baker_day_save_products($db, $date, [$productA => 20], null);
    $working = bakery_baker_day_working_quantities($db, $date);
    assert_eq(20, (int)($working[$productA] ?? 0), 'the draft replaces only the edited product');
    assert_eq(6, (int)($working[$productB] ?? 0), 'the other product stays on the published bake');

    // Baker view ($useDraftOverlay = false) reads the published 10 + 6, not the unpublished 20 draft!
    $bakerViewBeforePublish = bakery_baker_day_view($db, $date, null, false);
    assert_eq(10, (int)($bakerViewBeforePublish['working'][$productA] ?? 0), 'bakers read the published bake, not an unpublished draft');
    $adminViewBeforePublish = bakery_baker_day_view($db, $date, null, true);
    assert_eq(20, (int)($adminViewBeforePublish['working'][$productA] ?? 0), 'Danny admin view sees the working draft before publish');

    bakery_baker_day_publish($db, $date, null);
    $committed = bakery_production_plan_committed_quantities($db, $date);
    assert_eq(20, (int)($committed[$productA] ?? 0), 'publish updates the edited product on the bake Juan reads');
    assert_eq(6, (int)($committed[$productB] ?? 0), 'publish keeps the product that was not edited');

    $bakerViewAfterPublish = bakery_baker_day_view($db, $date, null, false);
    assert_eq(20, (int)($bakerViewAfterPublish['working'][$productA] ?? 0), 'bakers see 20 after publish');
    assert_eq(26, (int)($bakerViewAfterPublish['progress']['target_units'] ?? 0), 'baker progress tracks all 26 committed units');
    assert_eq(0, (int)($bakerViewAfterPublish['progress']['made_units'] ?? -1), 'baker progress starts at 0 made');

    if (bakery_inventory_ready($db)) {
        $c1 = bakery_baker_day_confirm_product($db, $date, $productA, 20, 0, 1, null);
        assert_eq(20, (int)$c1['produced_now'], '1-tap product confirm records 20 sellable pieces');
        assert_eq(1, (int)$c1['saved_waste'], 'batch waste is recorded alongside good output');

        $staleCaught = false;
        try {
            bakery_baker_day_confirm_product($db, $date, $productA, 5, 0, 0, null);
        } catch (RuntimeException $e) {
            $staleCaught = $e->getMessage() === 'stale_production_count';
        }
        assert_true($staleCaught, 'baker day confirm rejects stale expected_produced');

        $adj = bakery_baker_day_set_produced($db, $date, $productA, 18, 20, null);
        assert_eq(18, (int)$adj['produced_now'], 'baker day Correct Made adjusts total produced to 18');
        assert_eq(18, (int)$adj['available_now'], 'available FG adjusts down with Correct Made');

        $allRem = bakery_baker_day_confirm_all_remaining($db, $date, null, false);
        assert_eq(8, (int)$allRem['saved_units'], 'confirm all remaining adds 2 on A and 6 on B');
        $afterAll = bakery_baker_day_view($db, $date, null, false);
        assert_true(!empty($afterAll['progress']['all_complete']), 'progress marks all_complete once 26 of 26 are confirmed');
    }

    if (bakery_pack_progress_ready($db)) {
        bakery_pack_set_checked($db, $date, 'c2_p' . $productA, true, null);
        $checkedCount = (int)$db->query("SELECT COUNT(*) FROM pack_progress WHERE pack_date = " . $db->quote($date))->fetchColumn();
        assert_eq(1, $checkedCount, 'baker day pack check-offs share the pack_progress table');
    }
} finally {
    $cleanup($db, $date);
}

$bakerDaySource = (string)file_get_contents($root . '/includes/baker_day.php');
$pageSource = (string)file_get_contents($root . '/baker_day.php');
foreach ([
    'That dough is not on your sheet.',
    'Choose a dough.',
    'That dough is not on this day.',
    'Piece counts must be zero or more.',
    'That dough has no products to bake.',
    'Nothing to publish for this day.',
    'Clock must be Y-m-d or Y-m-d H:i:s',
] as $rawEnglish) {
    assert_true(strpos($bakerDaySource, $rawEnglish) === false, 'baker day helper no longer throws raw English: ' . $rawEnglish);
}
assert_true(strpos($pageSource, 'Invalid pack line.') === false, 'baker day page no longer shows the raw pack-line English');
assert_true(strpos($bakerDaySource, "bakery_t('baker_day.error_choose_dough')") !== false, 'choose-dough errors use a language key');

$aheadBake = '2026-12-21';
$aheadWindow = bakery_production_make_ahead_window(2, '2026-12-22');
$coverDates = $aheadWindow['cover_dates'];
assert_eq(['2026-12-22', '2026-12-23', '2026-12-24'], $coverDates, 'N = 2 covers Tuesday through Thursday');
assert_eq('2026-12-21', $aheadWindow['bake_date'], 'that window is baked on Monday');

$sfOnly = bakery_baker_day_bake_day_names('2026-12-14', [BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR]);
assert_eq(['Sunday'], $sfOnly, 'a Sour Flour baker on Monday sees the Sunday bake');
$mixed = bakery_baker_day_bake_day_names('2026-12-14', [BAKERY_PRODUCTION_CADENCE_DAILY, BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR]);
assert_true(in_array('Friday', $mixed, true) && in_array('Sunday', $mixed, true), 'a mixed baker on Monday sees both bake days');
$laterAhead = [
    'make_ahead_days' => 2,
    'ahead_cover_dates' => ['2026-12-22', '2026-12-23', '2026-12-24'],
    'ahead_quantity' => 120,
    'made_on' => '2026-12-21',
];
$firstAhead = $laterAhead;
$firstAhead['made_on'] = null;
assert_true(!bakery_baker_day_pack_gap(0, 40, $laterAhead), 'a later covered day has no pack gap line');
assert_true(bakery_baker_day_pack_gap(80, 40, $firstAhead), 'shaped 80 of a 120 make-ahead total shows the pack gap');
assert_true(!bakery_baker_day_pack_gap(120, 40, $firstAhead), 'shaped 120 of a 120 make-ahead total has no pack gap');

$aheadProduct = (int)$db->query('SELECT id FROM products WHERE id <> 5 ORDER BY id LIMIT 1')->fetchColumn();
$otherProduct = (int)$db->query('SELECT id FROM products WHERE id <> 5 AND id <> ' . $aheadProduct . ' ORDER BY id LIMIT 1')->fetchColumn();
$aheadCustomer = (int)$db->query('SELECT id FROM customers WHERE COALESCE(is_active, 1) = 1 ORDER BY id LIMIT 1')->fetchColumn();
assert_true($aheadProduct > 0 && $otherProduct > 0 && $aheadCustomer > 0, 'make-ahead fixture has a product, a second product, and a customer');

$standingSnapshot = [];
$standingRead = $db->prepare('SELECT quantity FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week = ?');
$aheadCleanup = static function (PDO $db, array $dates, int $productId) use ($aheadCustomer, $otherProduct, &$standingSnapshot, $standingRead): void {
    foreach ($dates as $coverDate) {
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE order_date = ? AND customer_id = ?)')->execute([$coverDate, $aheadCustomer]);
        $db->prepare('DELETE FROM daily_orders WHERE order_date = ? AND customer_id = ?')->execute([$coverDate, $aheadCustomer]);
    }
    foreach ($standingSnapshot as $standingRow) {
        $db->prepare('DELETE FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week = ?')
            ->execute([(int)$standingRow['customer_id'], (int)$standingRow['product_id'], (int)$standingRow['day_of_week']]);
        if ($standingRow['quantity'] !== null) {
            $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)')
                ->execute([(int)$standingRow['customer_id'], (int)$standingRow['product_id'], (int)$standingRow['day_of_week'], (int)$standingRow['quantity']]);
        }
    }
    $standingSnapshot = [];
    if (column_exists($db, 'products', 'make_ahead_days')) {
        $db->prepare('UPDATE products SET make_ahead_days = 0 WHERE id = ?')->execute([$productId]);
        bakery_production_make_ahead_forget();
    }
};
$rememberStanding = static function (PDO $db, int $customerId, int $productId, int $day) use (&$standingSnapshot, $standingRead): void {
    foreach ($standingSnapshot as $standingRow) {
        if ((int)$standingRow['customer_id'] === $customerId && (int)$standingRow['product_id'] === $productId && (int)$standingRow['day_of_week'] === $day) {
            return;
        }
    }
    $standingRead->execute([$customerId, $productId, $day]);
    $qty = $standingRead->fetchColumn();
    $standingSnapshot[] = [
        'customer_id' => $customerId,
        'product_id' => $productId,
        'day_of_week' => $day,
        'quantity' => $qty === false ? null : (int)$qty,
    ];
};

$columnWasMissing = !column_exists($db, 'products', 'make_ahead_days');
if ($columnWasMissing) {
    $beforeMissing = bakery_production_bake_list($db, $coverDates[0]);
    $missingAhead = bakery_production_make_ahead($db, $aheadBake);
    assert_eq([], $missingAhead, 'make-ahead returns nothing while the column is missing');
    assert_true(is_array($beforeMissing['items']), 'bake list still builds while the column is missing');
    $db->exec((string)file_get_contents($root . '/database/schema/131_product_make_ahead.sql'));
    bakery_forget_column_exists('products', 'make_ahead_days');
}
assert_true(column_exists($db, 'products', 'make_ahead_days'), 'make_ahead_days column is available for the pooling check');

try {
    $aheadCleanup($db, $coverDates, $aheadProduct);
    $standingQty = [40, 40, 40];
    foreach ($coverDates as $index => $coverDate) {
        $day = (int)date('N', strtotime($coverDate));
        $rememberStanding($db, $aheadCustomer, $aheadProduct, $day);
        $db->prepare('DELETE FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week = ?')
            ->execute([$aheadCustomer, $aheadProduct, $day]);
        $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)')
            ->execute([$aheadCustomer, $aheadProduct, $day, $standingQty[$index]]);
    }
    // Dated demand beats standing on the middle day only.
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)")
        ->execute([$aheadCustomer, $coverDates[1]]);
    $datedOrderId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 7, 1.00, 7.00)')
        ->execute([$datedOrderId, $aheadProduct]);

    $db->prepare('UPDATE products SET make_ahead_days = 2 WHERE id = ?')->execute([$aheadProduct]);
    bakery_production_make_ahead_forget();
    $demandBeforeHide = bakery_operating_demand_by_product($db, $coverDates[0]);
    $oneDayDemand = (int)($demandBeforeHide['by_product'][$aheadProduct] ?? 0);
    $db->exec('ALTER TABLE products DROP COLUMN make_ahead_days');
    bakery_forget_column_exists('products', 'make_ahead_days');
    bakery_production_make_ahead_forget();
    $listWithoutColumn = bakery_production_bake_list($db, $coverDates[0]);
    $rowWithout = null;
    foreach ($listWithoutColumn['items'] as $item) {
        if ((int)$item['product_id'] === $aheadProduct) {
            $rowWithout = $item;
        }
    }
    assert_true($rowWithout !== null, 'bake list still returns the product when the column is missing');
    assert_eq($oneDayDemand, (int)($rowWithout['bake_quantity'] ?? -1), 'with the column hidden, bake quantity is that one day of demand');
    assert_true(!isset($rowWithout['ahead_quantity']), 'missing column does not add ahead_quantity');
    $db->exec('ALTER TABLE products ADD COLUMN make_ahead_days TINYINT UNSIGNED NOT NULL DEFAULT 0');
    bakery_forget_column_exists('products', 'make_ahead_days');
    bakery_production_make_ahead_forget();

    $otherDay = (int)date('N', strtotime($coverDates[0]));
    $rememberStanding($db, $aheadCustomer, $otherProduct, $otherDay);
    $db->prepare('DELETE FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week = ?')
        ->execute([$aheadCustomer, $otherProduct, $otherDay]);
    $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, 15)')
        ->execute([$aheadCustomer, $otherProduct, $otherDay]);
    $baselineOther = bakery_production_bake_list($db, $coverDates[0]);
    $otherBefore = null;
    foreach ($baselineOther['items'] as $item) {
        if ((int)$item['product_id'] === $otherProduct) {
            $otherBefore = $item;
        }
    }
    assert_true($otherBefore !== null, 'the N = 0 comparison product has demand on the bake delivery day');

    $db->prepare('UPDATE products SET make_ahead_days = 2 WHERE id = ?')->execute([$aheadProduct]);
    bakery_production_make_ahead_forget();
    $pooled = bakery_production_make_ahead($db, $aheadBake);
    $expectedParts = [];
    $expectedSum = 0;
    foreach ($coverDates as $coverDate) {
        $demand = bakery_operating_demand_by_product($db, $coverDate);
        $qty = (int)($demand['by_product'][$aheadProduct] ?? 0);
        $expectedParts[$coverDate] = $qty;
        $expectedSum += $qty;
    }
    assert_eq(7, $expectedParts[$coverDates[1]], 'dated demand beats standing on the middle covered day');
    assert_eq($expectedSum, (int)($pooled[$aheadProduct]['ahead_quantity'] ?? -1), 'N = 2 pools the three covered delivery days');
    assert_eq($expectedParts, $pooled[$aheadProduct]['by_date'] ?? [], 'the pool keeps the per-date breakdown');

    $bakeDayList = bakery_production_bake_list($db, $coverDates[0]);
    $bakeDayRow = null;
    $otherAfter = null;
    foreach ($bakeDayList['items'] as $item) {
        if ((int)$item['product_id'] === $aheadProduct) {
            $bakeDayRow = $item;
        }
        if ((int)$item['product_id'] === $otherProduct) {
            $otherAfter = $item;
        }
    }
    assert_true($bakeDayRow !== null, 'the first covered day lists the make-ahead product');
    assert_eq($expectedSum, (int)($bakeDayRow['bake_quantity'] ?? -1), 'the bake day asks for the pooled quantity');
    assert_eq($expectedSum, (int)($bakeDayRow['ahead_quantity'] ?? -1), 'ahead_quantity is the pooled total');
    assert_true($otherBefore !== null && $otherAfter !== null, 'the N = 0 product is still on the bake list');
    assert_eq((int)$otherBefore['demand_quantity'], (int)$otherAfter['demand_quantity'], 'an N = 0 product keeps the same demand');
    assert_eq((int)$otherBefore['bake_quantity'], (int)$otherAfter['bake_quantity'], 'an N = 0 product keeps the same bake quantity');
    assert_true(!isset($otherAfter['ahead_quantity']), 'an N = 0 product does not gain ahead_quantity');

    foreach ([$coverDates[1], $coverDates[2]] as $laterDate) {
        $laterList = bakery_production_bake_list($db, $laterDate);
        $laterRow = null;
        foreach ($laterList['items'] as $item) {
            if ((int)$item['product_id'] === $aheadProduct) {
                $laterRow = $item;
            }
        }
        assert_true($laterRow !== null, 'a later covered day still lists the make-ahead product');
        assert_eq(0, (int)($laterRow['bake_quantity'] ?? -1), 'a later covered day does not bake the product again');
        assert_eq($aheadBake, (string)($laterRow['made_on'] ?? ''), 'a later covered day names the bake day');
        $madeOnText = bakery_baker_day_make_ahead_text($laterRow);
        assert_true(strpos($madeOnText, bakery_baker_day_delivery_day_name($aheadBake)) !== false || strpos($madeOnText, 'baker_day.make_ahead_made_on') !== false, 'the baker line says the product was made on the bake day');
    }

    $bakeText = bakery_baker_day_make_ahead_text($bakeDayRow);
    assert_true($bakeText !== '', 'the bake day has a make-ahead line for the baker');

    $emptyDate = '2026-12-23';
    $savedItems = [];
    foreach ($coverDates as $coverDate) {
        $itemRead = $db->prepare(
            'SELECT doi.daily_order_id, doi.product_id, doi.quantity, doi.unit_price, doi.line_total
             FROM daily_order_items doi
             JOIN daily_orders d ON d.id = doi.daily_order_id
             WHERE d.order_date = ? AND doi.product_id = ?'
        );
        $itemRead->execute([$coverDate, $aheadProduct]);
        foreach ($itemRead->fetchAll(PDO::FETCH_ASSOC) as $savedItem) {
            $savedItems[] = $savedItem;
        }
        $db->prepare(
            'DELETE FROM daily_order_items WHERE product_id = ? AND daily_order_id IN (SELECT id FROM daily_orders WHERE order_date = ?)'
        )->execute([$aheadProduct, $coverDate]);
        $emptyDay = (int)date('N', strtotime($coverDate));
        $standingForDay = $db->prepare('SELECT customer_id FROM standing_orders WHERE product_id = ? AND day_of_week = ?');
        $standingForDay->execute([$aheadProduct, $emptyDay]);
        foreach ($standingForDay->fetchAll(PDO::FETCH_COLUMN) as $standingCustomer) {
            $rememberStanding($db, (int)$standingCustomer, $aheadProduct, $emptyDay);
        }
        $db->prepare('DELETE FROM standing_orders WHERE product_id = ? AND day_of_week = ?')->execute([$aheadProduct, $emptyDay]);
    }
    bakery_production_make_ahead_forget();
    $emptyList = bakery_production_bake_list($db, $emptyDate);
    $emptyRow = null;
    foreach ($emptyList['items'] as $item) {
        if ((int)$item['product_id'] === $aheadProduct) {
            $emptyRow = $item;
        }
    }
    assert_true($emptyRow === null || bakery_baker_day_make_ahead_text($emptyRow) === '', 'a make-ahead product with no orders shows no made-on line');
    $restoreItem = $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($savedItems as $savedItem) {
        $restoreItem->execute([
            (int)$savedItem['daily_order_id'],
            (int)$savedItem['product_id'],
            (int)$savedItem['quantity'],
            $savedItem['unit_price'],
            $savedItem['line_total'],
        ]);
    }
} finally {
    if (!column_exists($db, 'products', 'make_ahead_days')) {
        $db->exec('ALTER TABLE products ADD COLUMN make_ahead_days TINYINT UNSIGNED NOT NULL DEFAULT 0');
        bakery_forget_column_exists('products', 'make_ahead_days');
    }
    $aheadCleanup($db, $coverDates, $aheadProduct);
}

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
