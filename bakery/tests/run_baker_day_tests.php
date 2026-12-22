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
require_once $root . '/includes/production_plan.php';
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
$aheadDated = [];
$aheadCleanup = static function (PDO $db, array $dates, int $productId) use ($aheadCustomer, $otherProduct, &$standingSnapshot, &$aheadDated, $standingRead): void {
    foreach ($dates as $coverDate) {
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE order_date = ? AND customer_id = ?)')->execute([$coverDate, $aheadCustomer]);
        $db->prepare('DELETE FROM daily_orders WHERE order_date = ? AND customer_id = ?')->execute([$coverDate, $aheadCustomer]);
    }
    foreach ($aheadDated as $savedItem) {
        $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?)')
            ->execute([
                (int)$savedItem['daily_order_id'],
                (int)$savedItem['product_id'],
                (int)$savedItem['quantity'],
                $savedItem['unit_price'],
                $savedItem['line_total'],
            ]);
    }
    $aheadDated = [];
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
    foreach ($coverDates as $coverDate) {
        $day = (int)date('N', strtotime($coverDate));
        $otherStanding = $db->prepare('SELECT customer_id, product_id, day_of_week, quantity FROM standing_orders WHERE product_id = ? AND day_of_week = ? AND customer_id <> ?');
        $otherStanding->execute([$aheadProduct, $day, $aheadCustomer]);
        foreach ($otherStanding->fetchAll(PDO::FETCH_ASSOC) as $standingRow) {
            $rememberStanding($db, (int)$standingRow['customer_id'], $aheadProduct, $day);
        }
        $db->prepare('DELETE FROM standing_orders WHERE product_id = ? AND day_of_week = ? AND customer_id <> ?')
            ->execute([$aheadProduct, $day, $aheadCustomer]);
        $otherItems = $db->prepare(
            'SELECT doi.daily_order_id, doi.product_id, doi.quantity, doi.unit_price, doi.line_total
             FROM daily_order_items doi
             JOIN daily_orders d ON d.id = doi.daily_order_id
             WHERE d.order_date = ? AND doi.product_id = ? AND d.customer_id <> ?'
        );
        $otherItems->execute([$coverDate, $aheadProduct, $aheadCustomer]);
        foreach ($otherItems->fetchAll(PDO::FETCH_ASSOC) as $savedItem) {
            $aheadDated[] = $savedItem;
        }
        $db->prepare(
            'DELETE FROM daily_order_items WHERE product_id = ? AND daily_order_id IN (SELECT id FROM daily_orders WHERE order_date = ? AND customer_id <> ?)'
        )->execute([$aheadProduct, $coverDate, $aheadCustomer]);
    }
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

$fridayBake = '2026-12-11';
$fridayCover = ['2026-12-12', '2026-12-13', '2026-12-14'];
$conchaId = (int)$db->query("SELECT id FROM products WHERE name = 'Demo Concha' LIMIT 1")->fetchColumn();
assert_true($conchaId > 0, 'Demo Concha exists for the Friday bake split');
$fridayCustomer = (int)$db->query('SELECT id FROM customers WHERE COALESCE(is_active, 1) = 1 ORDER BY id LIMIT 1')->fetchColumn();
$fridayStanding = [];
$fridayDated = [];
$fridayInventory = null;
$fridayCleanup = static function () use ($db, $fridayCover, $conchaId, $fridayCustomer, &$fridayStanding, &$fridayDated, &$fridayInventory): void {
    foreach ($fridayCover as $coverDate) {
        $db->prepare('DELETE FROM daily_order_items WHERE product_id = ? AND daily_order_id IN (SELECT id FROM daily_orders WHERE order_date = ?)')->execute([$conchaId, $coverDate]);
    }
    $keptOrders = [];
    foreach ($fridayDated as $savedItem) {
        $keptOrders[(int)$savedItem['daily_order_id']] = true;
        $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?)')
            ->execute([
                (int)$savedItem['daily_order_id'],
                (int)$savedItem['product_id'],
                (int)$savedItem['quantity'],
                $savedItem['unit_price'],
                $savedItem['line_total'],
            ]);
    }
    $fridayDated = [];
    foreach ($fridayCover as $coverDate) {
        $orderRead = $db->prepare('SELECT id FROM daily_orders WHERE order_date = ? AND customer_id = ?');
        $orderRead->execute([$coverDate, $fridayCustomer]);
        foreach ($orderRead->fetchAll(PDO::FETCH_COLUMN) as $orderId) {
            if (!isset($keptOrders[(int)$orderId])) {
                $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([(int)$orderId]);
            }
        }
    }
    foreach ($fridayStanding as $row) {
        $db->prepare('DELETE FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week = ?')
            ->execute([(int)$row['customer_id'], (int)$row['product_id'], (int)$row['day_of_week']]);
        if ($row['quantity'] !== null) {
            $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)')
                ->execute([(int)$row['customer_id'], (int)$row['product_id'], (int)$row['day_of_week'], (int)$row['quantity']]);
        }
    }
    $fridayStanding = [];
    if (is_array($fridayInventory) && table_exists($db, 'product_inventory_days')) {
        $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?')->execute(['2026-12-12', $conchaId]);
        $db->prepare(
            'INSERT INTO product_inventory_days (delivery_date, product_id, available_quantity, produced_quantity, counted_quantity, loaded_quantity)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            '2026-12-12',
            $conchaId,
            (int)$fridayInventory['available_quantity'],
            (int)$fridayInventory['produced_quantity'],
            (int)$fridayInventory['counted_quantity'],
            (int)$fridayInventory['loaded_quantity'],
        ]);
        $fridayInventory = null;
    } elseif ($fridayInventory === false && table_exists($db, 'product_inventory_days')) {
        $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?')->execute(['2026-12-12', $conchaId]);
        $fridayInventory = null;
    }
    if (column_exists($db, 'products', 'make_ahead_days')) {
        $db->prepare('UPDATE products SET make_ahead_days = 0 WHERE id = ?')->execute([$conchaId]);
        bakery_production_make_ahead_forget();
    }
    $cache = &bakery_baker_day_bake_list_cache();
    $cache = [];
};

try {
    $fridayCleanup();
    $otherStanding = $db->prepare('SELECT customer_id, product_id, day_of_week, quantity FROM standing_orders WHERE product_id = ? AND day_of_week IN (1, 6, 7) AND customer_id <> ?');
    $otherStanding->execute([$conchaId, $fridayCustomer]);
    foreach ($otherStanding->fetchAll(PDO::FETCH_ASSOC) as $otherRow) {
        $fridayStanding[] = [
            'customer_id' => (int)$otherRow['customer_id'],
            'product_id' => (int)$otherRow['product_id'],
            'day_of_week' => (int)$otherRow['day_of_week'],
            'quantity' => (int)$otherRow['quantity'],
        ];
        $db->prepare('DELETE FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week = ?')
            ->execute([(int)$otherRow['customer_id'], (int)$otherRow['product_id'], (int)$otherRow['day_of_week']]);
    }
    $want = ['2026-12-12' => 300, '2026-12-13' => 220, '2026-12-14' => 260];
    foreach ($fridayCover as $coverDate) {
        $day = (int)date('N', strtotime($coverDate));
        $standingRows = $db->prepare('SELECT customer_id, product_id, day_of_week, quantity FROM standing_orders WHERE product_id = ? AND day_of_week = ?');
        $standingRows->execute([$conchaId, $day]);
        foreach ($standingRows->fetchAll(PDO::FETCH_ASSOC) as $standingRow) {
            $fridayStanding[] = $standingRow;
        }
        $db->prepare('DELETE FROM standing_orders WHERE product_id = ? AND day_of_week = ?')->execute([$conchaId, $day]);
        $itemRead = $db->prepare(
            'SELECT doi.daily_order_id, doi.product_id, doi.quantity, doi.unit_price, doi.line_total
             FROM daily_order_items doi
             JOIN daily_orders d ON d.id = doi.daily_order_id
             WHERE d.order_date = ? AND doi.product_id = ?'
        );
        $itemRead->execute([$coverDate, $conchaId]);
        foreach ($itemRead->fetchAll(PDO::FETCH_ASSOC) as $savedItem) {
            $fridayDated[] = $savedItem;
        }
        $db->prepare('DELETE FROM daily_order_items WHERE product_id = ? AND daily_order_id IN (SELECT id FROM daily_orders WHERE order_date = ?)')
            ->execute([$conchaId, $coverDate]);
    }
    if (table_exists($db, 'product_inventory_days')) {
        $invRead = $db->prepare('SELECT available_quantity, produced_quantity, counted_quantity, loaded_quantity FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?');
        $invRead->execute(['2026-12-12', $conchaId]);
        $invRow = $invRead->fetch(PDO::FETCH_ASSOC);
        $fridayInventory = is_array($invRow) ? $invRow : false;
        $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?')->execute(['2026-12-12', $conchaId]);
    }
    foreach ($want as $coverDate => $qty) {
        $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)")
            ->execute([$fridayCustomer, $coverDate]);
        $orderId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 1.00, ?)')
            ->execute([$orderId, $conchaId, $qty, $qty]);
    }
    if (!column_exists($db, 'products', 'make_ahead_days')) {
        $db->exec((string)file_get_contents($root . '/database/schema/131_product_make_ahead.sql'));
        bakery_forget_column_exists('products', 'make_ahead_days');
    }
    $db->prepare('UPDATE products SET make_ahead_days = 3 WHERE id = ?')->execute([$conchaId]);
    bakery_production_make_ahead_forget();
    $cache = &bakery_baker_day_bake_list_cache();
    $cache = [];
    $satBake = bakery_production_bake_list($db, '2026-12-12');
    $satItem = null;
    foreach ($satBake['items'] ?? [] as $satRow) {
        if ((int)($satRow['product_id'] ?? 0) === $conchaId) {
            $satItem = $satRow;
            break;
        }
    }
    assert_true(is_array($satItem), 'Saturday bake list includes the make-ahead concha');
    $satPooled = (int)($satItem['ahead_quantity'] ?? $satItem['bake_quantity'] ?? -1);
    assert_eq(780, (int)($satItem['bake_quantity'] ?? -1), 'Saturday bake_quantity is the pooled Friday bake of 780');
    assert_eq(780, $satPooled, 'Saturday ahead_quantity matches the pooled bake of 780');
    if (table_exists($db, 'product_inventory_days')) {
        $satNeed = (int)(bakery_operating_demand_by_product($db, '2026-12-12')['by_product'][$conchaId] ?? 0);
        $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?')->execute(['2026-12-12', $conchaId]);
        $db->prepare('INSERT INTO product_inventory_days (delivery_date, product_id, available_quantity, produced_quantity, loaded_quantity) VALUES (?, ?, ?, 0, 0)')
            ->execute(['2026-12-12', $conchaId, max(0, $satNeed)]);
    }
    $fridayView = bakery_baker_day_view($db, '2026-12-12', null, false);
    $split = $fridayView['bake_splits'][$conchaId] ?? null;
    assert_true(is_array($split), 'Friday bake lists a split for make-ahead conchas');
    $labels = [];
    $partQty = [];
    foreach (($split['parts'] ?? []) as $part) {
        $labels[] = (string)$part['label'];
        $partQty[] = (int)$part['quantity'];
    }
    assert_eq(['Sat', 'Sun', 'Mon'], $labels, 'the Friday concha split names Sat, Sun, and Mon');
    assert_eq([300, 220, 260], $partQty, 'the Friday concha split parts are 300, 220, and 260');
    assert_eq(780, (int)($split['total'] ?? -1), 'the Friday concha split total is 780');
    assert_eq(780, $satPooled, 'the split total equals Saturday bake-list pooled quantity');
    assert_eq(780, (int)($satItem['bake_quantity'] ?? -1), 'Saturday bake quantity is the pooled 780');
    assert_eq(780, (int)($satItem['ahead_quantity'] ?? -1), 'Saturday ahead quantity is the pooled 780');
    assert_true(strpos((string)($split['text'] ?? ''), 'Sat 300') !== false && strpos((string)$split['text'], 'Sun 220') !== false && strpos((string)$split['text'], 'Mon 260') !== false, 'the bake split text shows Sat 300 + Sun 220 + Mon 260');
    assert_true(strpos((string)$split['text'], '780') !== false, 'the bake split text ends with 780');
    $shapeText = '';
    $conchaShort = null;
    $conchaNeeded = 0;
    $conchaMade = 0;
    foreach ($fridayView['batches'] as $batch) {
        foreach ($batch['products'] as $product) {
            if ((int)$product['product_id'] === $conchaId) {
                $shapeText = (string)($product['bake_split_text'] ?? '');
                $conchaShort = !empty($product['short_flag']);
                $conchaNeeded = max(0, (int)($product['planned_quantity'] ?? 0));
                $conchaMade = max(0, (int)($product['made_quantity'] ?? 0));
            }
        }
    }
    assert_eq((string)$split['text'], $shapeText, 'Mix and Shape read the same bake split');
    assert_true($conchaNeeded > 0 && $conchaMade === 0, 'Friday concha has a bake target and nothing made yet');
    $handlerQuiet = bakery_exception_desk_product_shortages($db, '2026-12-12', [$conchaId]);
    assert_eq([], $handlerQuiet, 'the shortage handler stays quiet when Saturday stock already covers demand');
    assert_true($conchaShort === false, 'nothing made yet is not flagged when the shortage handler is quiet');
    if (table_exists($db, 'product_inventory_days')) {
        $db->prepare('UPDATE product_inventory_days SET available_quantity = 0, loaded_quantity = 0 WHERE delivery_date = ? AND product_id = ?')
            ->execute(['2026-12-12', $conchaId]);
    }
    $handlerShort = bakery_exception_desk_product_shortages($db, '2026-12-12', [$conchaId]);
    assert_true($handlerShort !== [], 'the shortage handler reports a Saturday concha shortage when stock is empty');
    $shortView = bakery_baker_day_view($db, '2026-12-12', null, false);
    $handlerFlag = null;
    foreach ($shortView['batches'] as $batch) {
        foreach ($batch['products'] as $product) {
            if ((int)$product['product_id'] === $conchaId) {
                $handlerFlag = !empty($product['short_flag']);
            }
        }
    }
    assert_true($handlerFlag === true, 'Baker Day sets short_flag when the shortage handler reports a shortage');
    $christmasView = bakery_baker_day_view($db, '2026-12-26', null, false);
    $holidayNames = array_column($christmasView['holidays'] ?? [], 'name');
    assert_true(in_array('Christmas', $holidayNames, true) || in_array('Navidad', $holidayNames, true), 'a Friday Christmas bake shows a holiday chip on Saturday');
} finally {
    $fridayCleanup();
}

$driverEmail = 'loop12-driver@example.test';
$driverRoleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'driver' LIMIT 1")->fetchColumn();
$driverRowId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
if (table_exists($db, 'time_clock_punches')) {
    $db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (SELECT id FROM users WHERE email = ?)')->execute([$driverEmail]);
}
$db->prepare('DELETE FROM users WHERE email = ?')->execute([$driverEmail]);
$createdDriverUserId = 0;
if ($driverRoleId > 0) {
    try {
        if (column_exists($db, 'users', 'driver_id') && $driverRowId > 0) {
            $db->prepare('INSERT INTO users (email, password_hash, login_code, display_name, role_id, driver_id, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)')
                ->execute([$driverEmail, 'x', '9913', 'Loop Driver', $driverRoleId, $driverRowId]);
        } else {
            $db->prepare('INSERT INTO users (email, password_hash, login_code, display_name, role_id, is_active) VALUES (?, ?, ?, ?, ?, 1)')
                ->execute([$driverEmail, 'x', '9913', 'Loop Driver', $driverRoleId]);
        }
        $createdDriverUserId = (int)$db->lastInsertId();
    } catch (Throwable $e) {
        $createdDriverUserId = 0;
        finding('error', 'Baker Day suite could not create its driver user: ' . $e->getMessage());
    }
}
$driverUserId = $createdDriverUserId;
assert_true($driverUserId > 0, 'the suite created its own driver user for the by-when median');
$clockDays = ['2026-11-14', '2026-11-21', '2026-11-28', '2026-12-05'];
$clockTimes = ['05:00:00', '05:10:00', '05:20:00', '05:40:00'];
$clockCleanup = static function () use ($db, $driverUserId, $clockDays): void {
    if ($driverUserId <= 0 || !table_exists($db, 'time_clock_punches')) {
        return;
    }
    foreach ($clockDays as $clockDay) {
        $db->prepare('DELETE FROM time_clock_punches WHERE user_id = ? AND clock_in_at >= ? AND clock_in_at < ?')
            ->execute([$driverUserId, $clockDay . ' 00:00:00', $clockDay . ' 23:59:59']);
    }
};
try {
    if ($driverUserId > 0) {
        $clockCleanup();
        foreach ($clockDays as $index => $clockDay) {
            $db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
                ->execute([$driverUserId, $clockDay . ' ' . $clockTimes[$index], $clockDay . ' 12:00:00']);
        }
        $byWhen = bakery_baker_day_by_when($db, '2026-12-12');
        assert_true(is_array($byWhen), 'the by-when line appears when driver clock-ins exist');
        assert_eq(315, (int)($byWhen['median_minutes'] ?? -1), 'the by-when median of 5:00, 5:10, 5:20, and 5:40 is 5:15');
        $savedRoute = null;
        if (table_exists($db, 'route_load_settings')) {
            $savedRoute = $db->query('SELECT * FROM route_load_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC) ?: null;
            try {
                $db->exec('DELETE FROM route_load_settings WHERE id = 1');
                $noRoute = bakery_baker_day_by_when($db, '2026-12-12');
                assert_eq('', (string)($noRoute['route_start_label'] ?? 'missing'), 'no saved route_load_settings row drops the route-start half');
                $db->prepare('INSERT INTO route_load_settings (id, route_start) VALUES (1, ?)')->execute(['08:00:00']);
                $defaultRoute = bakery_baker_day_by_when($db, '2026-12-12');
                assert_eq('', (string)($defaultRoute['route_start_label'] ?? 'missing'), 'the seeded 08:00:00 route start is not shown');
                assert_eq(315, (int)($defaultRoute['median_minutes'] ?? -1), 'the usual-start median stays when the route start is only the default');
                $db->prepare('UPDATE route_load_settings SET route_start = ? WHERE id = 1')->execute(['06:40:00']);
                $setRoute = bakery_baker_day_by_when($db, '2026-12-12');
                assert_true((string)($setRoute['route_start_label'] ?? '') !== '', 'a saved non-empty route_start shows beside the driver median');
            } finally {
                $db->exec('DELETE FROM route_load_settings WHERE id = 1');
                if (is_array($savedRoute)) {
                    $cols = array_keys($savedRoute);
                    $marks = implode(',', array_fill(0, count($cols), '?'));
                    $db->prepare('INSERT INTO route_load_settings (`' . implode('`,`', $cols) . '`) VALUES (' . $marks . ')')
                        ->execute(array_values($savedRoute));
                }
            }
        }
        $emptyWhen = bakery_baker_day_by_when($db, '2026-12-16');
        assert_true($emptyWhen === null, 'a weekday with no driver clock-ins shows no by-when line');
    } else {
        assert_true(false, 'the by-when median needs the suite driver user');
    }
} catch (Throwable $e) {
    assert_true(false, 'the by-when clock-in probe stayed runnable: ' . $e->getMessage());
} finally {
    $clockCleanup();
    if ($createdDriverUserId > 0) {
        if (table_exists($db, 'time_clock_punches')) {
            $db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$createdDriverUserId]);
        }
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([$createdDriverUserId]);
    }
}

$standingCustomer = (int)$db->query('SELECT id FROM customers WHERE COALESCE(is_active, 1) = 1 ORDER BY id LIMIT 1')->fetchColumn();
$standingProduct = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
$standingDate = '2099-11-17';
$standingDay = (int)date('N', strtotime($standingDate));
$standingRouteBackup = null;
if (table_exists($db, 'standing_routes')) {
    $routeRead = $db->prepare('SELECT driver_id, route_order FROM standing_routes WHERE customer_id = ? AND day_of_week = ?');
    $routeRead->execute([$standingCustomer, $standingDay]);
    $standingRouteBackup = $routeRead->fetch(PDO::FETCH_ASSOC) ?: null;
}
try {
    if (table_exists($db, 'daily_orders')) {
        $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE order_date = ? AND customer_id = ?)')->execute([$standingDate, $standingCustomer]);
    }
    $routes = bakery_baker_day_customer_routes($db, $standingDate);
    if (isset($routes[$standingCustomer]) && ($routes[$standingCustomer]['source'] ?? '') === 'standing') {
        $packLines = [[
            'customer_id' => $standingCustomer,
            'customer_name' => 'Standing Stop',
            'product_id' => $standingProduct,
            'product_name' => 'Country',
            'quantity' => 8,
        ]];
        $packedStanding = bakery_baker_day_pack_products($packLines, $routes);
        $flagged = false;
        $qty = 0;
        foreach ($packedStanding[0]['piles'] ?? [] as $pile) {
            $qty += (int)$pile['quantity'];
            foreach ($pile['stops'] as $stop) {
                if (!empty($stop['standing_fallback'])) {
                    $flagged = true;
                }
            }
        }
        assert_true($flagged, 'a standing-route pile marks the stop as no stop yet');
        assert_eq(8, $qty, 'the standing-fallback chip does not change the piece count');
    } else {
        require_once $root . '/includes/standing_route_analysis.php';
        $driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
        $_SESSION['user_id'] = 1;
        $_SESSION['user_role_slug'] = 'administrator';
        $_SESSION['user_display_name'] = 'Danny';
        bakery_standing_route_save($db, $standingCustomer, $driverId, $standingDay);
        if (table_exists($db, 'daily_order_assignments') && table_exists($db, 'daily_orders')) {
            $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE order_date = ? AND customer_id = ?)')->execute([$standingDate, $standingCustomer]);
        }
        $routes = bakery_baker_day_customer_routes($db, $standingDate);
        $packLines = [[
            'customer_id' => $standingCustomer,
            'customer_name' => 'Standing Stop',
            'product_id' => $standingProduct,
            'product_name' => 'Country',
            'quantity' => 8,
        ]];
        $packedStanding = bakery_baker_day_pack_products($packLines, $routes);
        $flagged = false;
        $qty = 0;
        foreach ($packedStanding[0]['piles'] ?? [] as $pile) {
            $qty += (int)$pile['quantity'];
            foreach ($pile['stops'] as $stop) {
                if (!empty($stop['standing_fallback'])) {
                    $flagged = true;
                }
            }
        }
        assert_true($flagged, 'a standing-route pile marks the stop as no stop yet');
        assert_eq(8, $qty, 'the standing-fallback chip does not change the piece count');
        if ($standingRouteBackup === null) {
            bakery_standing_route_save($db, $standingCustomer, 0, $standingDay);
        } else {
            bakery_standing_route_save($db, $standingCustomer, (int)$standingRouteBackup['driver_id'], $standingDay);
        }
    }
} finally {
    if (is_array($standingRouteBackup) && table_exists($db, 'standing_routes')) {
        // Counts and standing routes stay as they were; this probe only reads.
    }
}

$pageSource = (string)file_get_contents($root . '/baker_day.php');
assert_true(strpos($pageSource, '// inventory-tab: button') !== false, 'Baker Day marks the inventory tab button hook');
assert_true(strpos($pageSource, '// inventory-tab: panel') !== false, 'Baker Day marks the inventory tab panel hook');
assert_true(strpos($pageSource, '// inventory-tab: post') !== false, 'Baker Day marks the inventory tab POST hook');
assert_true(strpos($pageSource, "\$craftRole !== 'administrator'") !== false, 'plan edits check the administrator role');
assert_true(strpos($pageSource, "Drivers usually start about :time") !== false, 'Baker Day keeps the English driver-start fallback');
assert_true(strpos($pageSource, 'Los conductores suelen empezar hacia las :time') !== false, 'Baker Day keeps the Spanish driver-start fallback');
assert_true(strpos($pageSource, 'Route start :time') !== false && strpos($pageSource, 'Salida de ruta :time') !== false, 'Baker Day keeps the English and Spanish route-start fallbacks');
assert_true(strpos($pageSource, "'Short?'") !== false && strpos($pageSource, "'¿Falta?'") !== false, 'Baker Day keeps the English and Spanish short-flag fallbacks');
assert_true(strpos($pageSource, "'no stop yet'") !== false && strpos($pageSource, "'sin parada aún'") !== false, 'Baker Day keeps the English and Spanish no-stop fallbacks');
assert_true(strpos($pageSource, 'Changing the bake stays with the admin.') !== false && strpos($pageSource, 'Cambiar el horneado se queda con el admin.') !== false, 'Baker Day keeps the English and Spanish plan-admin fallbacks');
$helperSource = (string)file_get_contents($root . '/includes/baker_day.php');
assert_true(strpos($helperSource, 'function bakery_baker_day_label') !== false, 'Baker Day keeps the English and Spanish label fallbacks');
assert_true(strpos($helperSource, "\$role !== 'administrator'") !== false, 'plan writers stay administrator-only');
assert_true(strpos($helperSource, "\$role !== 'manager'") === false && strpos($pageSource, "craftRole !== 'manager'") === false, 'plan edits are not widened to manager');
assert_true(strpos($helperSource, 'bakery_exception_desk_product_shortages') !== false, 'Baker Day shortage flags read the exception-desk handler');
assert_true(strpos($helperSource, '$neededNow > 0 && $madeNow < $neededNow') === false, 'Baker Day does not flag Short? merely because nothing is made yet');

$roleBaker = (int)$db->query("SELECT id FROM roles WHERE slug = 'baker' LIMIT 1")->fetchColumn();
if ($roleBaker <= 0) {
    try {
        $db->exec(
            "INSERT INTO roles (slug, name, description) VALUES
             ('baker', 'Baker', 'Production and pack list only')
             ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description)"
        );
        $roleBaker = (int)$db->query("SELECT id FROM roles WHERE slug = 'baker' LIMIT 1")->fetchColumn();
    } catch (Throwable $e) {
        $roleBaker = 0;
        finding('error', 'Baker Day suite could not create the baker role: ' . $e->getMessage());
    }
}
assert_true($roleBaker > 0, 'the suite created the baker role for its own baker user');
if (table_exists($db, 'baker_product_lines')) {
    $db->prepare('DELETE FROM baker_product_lines WHERE baker_user_id IN (SELECT id FROM users WHERE email = ?)')->execute(['loop12-baker@example.test']);
}
$db->prepare('DELETE FROM users WHERE email = ?')->execute(['loop12-baker@example.test']);
$bakerUserId = 0;
if ($roleBaker > 0) {
    try {
        $db->prepare('INSERT INTO users (email, password_hash, login_code, display_name, role_id, is_active) VALUES (?, ?, ?, ?, ?, 1)')
            ->execute(['loop12-baker@example.test', 'x', '9912', 'Loop Baker', $roleBaker]);
        $bakerUserId = (int)$db->lastInsertId();
    } catch (Throwable $e) {
        $bakerUserId = 0;
        finding('error', 'Baker Day suite could not create its baker user: ' . $e->getMessage());
    }
}
assert_true($bakerUserId > 0, 'the suite created its own baker user');
if ($bakerUserId > 0 && table_exists($db, 'baker_product_lines') && table_exists($db, 'product_lines')) {
    foreach ($db->query('SELECT id FROM product_lines') as $lineRow) {
        $db->prepare('INSERT INTO baker_product_lines (baker_user_id, product_line_id) VALUES (?, ?)')
            ->execute([$bakerUserId, (int)$lineRow['id']]);
    }
}
$postDate = '2099-11-17';
$postProduct = (int)$db->query('SELECT id FROM products WHERE dough_type_id IS NOT NULL ORDER BY id LIMIT 1')->fetchColumn();
$postDough = (int)$db->query('SELECT dough_type_id FROM products WHERE id = ' . $postProduct)->fetchColumn();
$cleanup($db, $postDate);
bakery_baker_day_save_products($db, $postDate, [$postProduct => 12], null);
bakery_production_plan_commit($db, $postDate, null);
bakery_baker_day_forget_bake_lists();

$adminCode = (string)$db->query('SELECT login_code FROM users WHERE id = 1')->fetchColumn();
$port = 8122;
$serverLog = '/tmp/baker-day-loop12-server.log';
$cmd = 'exec ' . escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root);
$serverProc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']], $serverPipes, $root, [
    'DB_NAME' => 'bakerysf_test',
    'USE_PROD_DB' => 'false',
    'APP_ENV' => 'local',
    'MAIL_DRIVER' => 'log',
] + $_ENV);
assert_true(is_resource($serverProc), 'Baker Day test server started');
$serverReady = false;
for ($i = 0; $i < 40; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) {
        fclose($fp);
        $serverReady = true;
        break;
    }
    usleep(100000);
}
assert_true($serverReady, 'Baker Day test server accepted a connection');

$http = static function (string $url, ?array $post, string $cookie) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $split = strpos($raw, "\r\n\r\n");
    $body = $split === false ? $raw : substr($raw, $split + 4);
    return ['status' => $status, 'body' => $body];
};
$loginAs = static function (string $code, string $cookie) use ($http, $port): void {
    @unlink($cookie);
    $loginPage = $http('http://127.0.0.1:' . $port . '/login.php', null, $cookie);
    preg_match('/name="csrf_token" value="([^"]+)"/', $loginPage['body'], $csrfMatch);
    $http('http://127.0.0.1:' . $port . '/login.php', [
        'code' => $code,
        'csrf_token' => (string)($csrfMatch[1] ?? ''),
    ], $cookie);
};
$csrfFrom = static function (string $html): string {
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $html, $match) === 1) {
        return (string)$match[1];
    }
    if (preg_match('/data-csrf="([^"]+)"/', $html, $match) === 1) {
        return (string)$match[1];
    }
    return '';
};

$bakerCookie = '/tmp/baker-day-loop12-baker.cookie';
$adminCookie = '/tmp/baker-day-loop12-admin.cookie';
$loginAs('9912', $bakerCookie);
$bakerPage = $http('http://127.0.0.1:' . $port . '/baker_day.php?date=' . rawurlencode($postDate) . '&stage=mix', null, $bakerCookie);
$beforeDraft = bakery_production_plan_draft_quantities($db, $postDate);
$bakerPost = $http('http://127.0.0.1:' . $port . '/baker_day.php', [
    'csrf_token' => $csrfFrom($bakerPage['body']),
    'action' => 'set_batches',
    'date' => $postDate,
    'stage' => 'mix',
    'dough_type_id' => $postDough,
    'batches' => '3',
], $bakerCookie);
$afterBakerDraft = bakery_production_plan_draft_quantities($db, $postDate);
assert_eq($beforeDraft, $afterBakerDraft, 'a baker POST to set_batches does not change the plan');
assert_true(
    strpos($bakerPost['body'], 'Changing the bake stays with the admin.') !== false || strpos($bakerPost['body'], 'Cambiar el horneado se queda con el admin.') !== false,
    'a baker POST to set_batches is refused with the admin-only message'
);
$bakerShapePost = $http('http://127.0.0.1:' . $port . '/baker_day.php', [
    'csrf_token' => $csrfFrom($bakerPage['body']),
    'action' => 'set_shape',
    'date' => $postDate,
    'stage' => 'shape',
    'product_id' => $postProduct,
    'quantity' => '99',
], $bakerCookie);
$afterShapeDraft = bakery_production_plan_draft_quantities($db, $postDate);
assert_eq($beforeDraft, $afterShapeDraft, 'a baker POST to set_shape does not change the plan');
assert_true(
    strpos($bakerShapePost['body'], 'Changing the bake stays with the admin.') !== false || strpos($bakerShapePost['body'], 'Cambiar el horneado se queda con el admin.') !== false,
    'a baker POST to set_shape is refused with the admin-only message'
);
$bakerDoughPost = $http('http://127.0.0.1:' . $port . '/baker_day.php', [
    'csrf_token' => $csrfFrom($bakerPage['body']),
    'action' => 'add_dough',
    'date' => $postDate,
    'stage' => 'mix',
    'dough_type_id' => $postDough,
], $bakerCookie);
$afterDoughDraft = bakery_production_plan_draft_quantities($db, $postDate);
assert_eq($beforeDraft, $afterDoughDraft, 'a baker POST to add_dough does not change the plan');
assert_true(
    strpos($bakerDoughPost['body'], 'Changing the bake stays with the admin.') !== false || strpos($bakerDoughPost['body'], 'Cambiar el horneado se queda con el admin.') !== false,
    'a baker POST to add_dough is refused with the admin-only message'
);
$bakerSession = $_SESSION;
$_SESSION['user_id'] = $bakerUserId;
$_SESSION['user_role_slug'] = 'baker';
$_SESSION['user_display_name'] = 'Loop Baker';
$helperRefused = false;
try {
    bakery_baker_day_apply_shape($db, $postDate, $postProduct, 99, $bakerUserId, null);
} catch (RuntimeException $e) {
    $helperRefused = $e->getMessage() === 'Changing the bake stays with the admin.' || $e->getMessage() === 'Cambiar el horneado se queda con el admin.';
}
$_SESSION = $bakerSession;
assert_true($helperRefused, 'the shape writer itself refuses a baker and throws a readable error');
assert_eq($beforeDraft, bakery_production_plan_draft_quantities($db, $postDate), 'the refused shape write leaves the plan unchanged');

$loginAs($adminCode, $adminCookie);
$adminPage = $http('http://127.0.0.1:' . $port . '/baker_day.php?date=' . rawurlencode($postDate) . '&stage=mix', null, $adminCookie);
assert_true(strpos($adminPage['body'], 'bd-bake-splits') !== false, 'stage=mix still renders the Mix bake-split block');
$inventoryPage = $http('http://127.0.0.1:' . $port . '/baker_day.php?date=' . rawurlencode($postDate) . '&stage=inventory', null, $adminCookie);
assert_true(strpos($inventoryPage['body'], 'bd-screen') !== false, 'stage=inventory still renders Baker Day');
assert_true(strpos($inventoryPage['body'], 'bd-bake-splits') === false, 'stage=inventory renders without the Mix bake-split block');
assert_true(strpos($inventoryPage['body'], 'bd-shapes') === false, 'stage=inventory renders without the Shape block');
assert_true(strpos($inventoryPage['body'], 'bd-pack-view') === false, 'stage=inventory renders without the Pack block');
assert_true(strpos($inventoryPage['body'], 'class="bd-add"') === false, 'stage=inventory hides the admin add-dough form');
assert_true(strpos($inventoryPage['body'], 'bd-progress__cta') === false, 'stage=inventory hides the all-done banner');
$adminPost = $http('http://127.0.0.1:' . $port . '/baker_day.php', [
    'csrf_token' => $csrfFrom($adminPage['body']),
    'action' => 'set_batches',
    'date' => $postDate,
    'stage' => 'mix',
    'dough_type_id' => $postDough,
    'batches' => '2',
], $adminCookie);
$afterAdminDraft = bakery_production_plan_draft_quantities($db, $postDate);
assert_true($afterAdminDraft !== [] && $afterAdminDraft != $beforeDraft, 'an administrator POST to set_batches saves a draft');

if (bakery_inventory_ready($db)) {
    $madeBefore = (int)(bakery_baker_day_produced($db, $postDate)[$postProduct] ?? 0);
    $bakerShape = $http('http://127.0.0.1:' . $port . '/baker_day.php?date=' . rawurlencode($postDate) . '&stage=shape', null, $bakerCookie);
    $http('http://127.0.0.1:' . $port . '/baker_day.php', [
        'csrf_token' => $csrfFrom($bakerShape['body']),
        'action' => 'confirm_product',
        'date' => $postDate,
        'stage' => 'shape',
        'product_id' => $postProduct,
        'quantity' => 4,
        'waste' => 0,
        'expected_produced' => $madeBefore,
    ], $bakerCookie);
    $madeAfter = (int)(bakery_baker_day_produced($db, $postDate)[$postProduct] ?? 0);
    assert_eq($madeBefore + 4, $madeAfter, 'a baker can still mark pieces made');
}

if (is_resource($serverProc)) {
    $status = proc_get_status($serverProc);
    if (!empty($status['pid'])) {
        posix_kill((int)$status['pid'], 15);
    }
    proc_terminate($serverProc);
    proc_close($serverProc);
}
@unlink($bakerCookie);
@unlink($adminCookie);

$db->prepare('DELETE FROM baker_product_lines WHERE baker_user_id = ?')->execute([$bakerUserId]);
$db->prepare('DELETE FROM users WHERE id = ?')->execute([$bakerUserId]);
$cleanup($db, $postDate);

$_SESSION['user_id'] = 1;
$_SESSION['user_role_slug'] = 'administrator';
$_SESSION['user_display_name'] = 'Danny';
$_GET = ['date' => '2026-12-12', 'stage' => 'mix'];
$_REQUEST = $_GET;
$_POST = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['PHP_SELF'] = '/baker_day.php';
$_SERVER['SCRIPT_NAME'] = '/baker_day.php';
$questions = static function (PDO $db): int {
    return (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
};
$beforeCount = $questions($db);
$previousCwd = getcwd();
chdir($root);
ob_start();
include 'baker_day.php';
$html = (string)ob_get_clean();
if ($previousCwd !== false) {
    chdir($previousCwd);
}
$afterCount = $questions($db);
$pageStatements = $afterCount - $beforeCount - 1;
echo "Baker Day statement count: {$pageStatements}\n";
assert_true($pageStatements > 0 && $pageStatements <= 74, 'Baker Day statement count stays within 2 of the previous 72, got ' . $pageStatements);
assert_true(strpos($html, 'bd-screen') !== false, 'Baker Day still renders after the bake-split changes');

$savedRouteRow = null;
if (table_exists($db, 'route_load_settings')) {
    $savedRouteRow = $db->query('SELECT * FROM route_load_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC) ?: null;
}
$routeDriverEmail = 'loop12-route-driver@example.test';
$routeDriverRole = (int)$db->query("SELECT id FROM roles WHERE slug = 'driver' LIMIT 1")->fetchColumn();
$db->prepare('DELETE FROM users WHERE email = ?')->execute([$routeDriverEmail]);
$db->prepare('INSERT INTO users (email, password_hash, login_code, display_name, role_id, is_active) VALUES (?, ?, ?, ?, ?, 1)')
    ->execute([$routeDriverEmail, 'x', '9914', 'Route Driver', $routeDriverRole]);
$routeDriverId = (int)$db->lastInsertId();
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$routeDriverId, '2026-12-05 05:10:00', '2026-12-05 12:00:00']);
try {
    if (is_array($savedRouteRow)) {
        $db->exec('DELETE FROM route_load_settings WHERE id = 1');
    }
    $blankRoute = bakery_baker_day_by_when($db, '2026-12-12');
    assert_true(is_array($blankRoute), 'the by-when line still appears when no route start is saved');
    assert_eq('', (string)($blankRoute['route_start_label'] ?? 'missing'), 'a missing route-start row is not shown as the 8:00 default');
    if (table_exists($db, 'route_load_settings')) {
        $db->prepare('INSERT INTO route_load_settings (id, route_start) VALUES (1, ?)')->execute(['08:00:00']);
        $defaultSaved = bakery_baker_day_by_when($db, '2026-12-12');
        assert_eq('', (string)($defaultSaved['route_start_label'] ?? 'missing'), 'the seeded 08:00:00 route start stays hidden beside the driver time');
        $db->prepare('UPDATE route_load_settings SET route_start = ? WHERE id = 1')->execute(['06:40:00']);
        $savedRoute = bakery_baker_day_by_when($db, '2026-12-12');
        assert_true((string)($savedRoute['route_start_label'] ?? '') !== '', 'a person-set route start is shown beside the driver time');
    }
} finally {
    if (is_array($savedRouteRow)) {
        $db->exec('DELETE FROM route_load_settings WHERE id = 1');
        $columns = array_keys($savedRouteRow);
        $placeholders = implode(',', array_fill(0, count($columns), '?'));
        $db->prepare('INSERT INTO route_load_settings (`' . implode('`,`', $columns) . '`) VALUES (' . $placeholders . ')')
            ->execute(array_values($savedRouteRow));
    }
    $db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$routeDriverId]);
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$routeDriverId]);
}

$_GET = ['date' => '2026-12-12', 'stage' => 'inventory'];
$_REQUEST = $_GET;
$_POST = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
chdir($root);
ob_start();
include 'baker_day.php';
$inventoryHtml = (string)ob_get_clean();
if ($previousCwd !== false) {
    chdir($previousCwd);
}
assert_true(strpos($inventoryHtml, 'bd-screen') !== false, 'stage=inventory still renders Baker Day');
assert_true(strpos($inventoryHtml, 'bd-bake-splits') === false, 'stage=inventory does not render the Mix bake splits');
assert_true(strpos($inventoryHtml, 'data-planned=') === false, 'stage=inventory does not render Shape product cards');
assert_true(strpos($inventoryHtml, 'bd-pack-view') === false, 'stage=inventory does not render the Pack views');
assert_true(strpos($inventoryHtml, 'bd-add') === false, 'stage=inventory does not render the add-dough form');

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
