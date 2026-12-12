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
assert_eq('Tomorrow bake: Saturday', bakery_baker_day_tomorrow_bake_label('2026-12-11 18:43:00'), 'Tomorrow bake names Saturday on Friday evening');
assert_true(strpos(bakery_baker_day_tomorrow_bake_label('2026-12-11 23:59:00'), 'Friday') === false, 'late Friday does not label the bake Friday');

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

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
