<?php
/**
 * Ingredient planner calculation tests (CLI).
 *
 * Usage: php tests/run_ingredient_planner_tests.php
 */
define('ACCESS_ALLOWED', true);

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/ingredient_units.php';
require_once $root . '/includes/ingredient_requirements.php';
require_once $root . '/includes/formula_structure.php';
require_once $root . '/includes/production_cadence.php';

$db = check_mysql_connection();
bakery_assert_local_test_target($db);
$GLOBALS['db'] = $db;

$GLOBALS['TEST_PASS'] = 0;
$GLOBALS['TEST_FAIL'] = 0;

function assert_true($condition, $message) {
    if ($condition) {
        $GLOBALS['TEST_PASS']++;
        echo "  PASS: {$message}\n";
    } else {
        $GLOBALS['TEST_FAIL']++;
        echo "  FAIL: {$message}\n";
    }
}

function assert_eq($expected, $actual, $message) {
    assert_true($expected === $actual, $message . " (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")");
}

function assert_float_near($expected, $actual, $message, $epsilon = 0.01) {
    assert_true(abs((float)$expected - (float)$actual) <= $epsilon, $message);
}

echo "=== Ingredient unit conversion ===\n";
assert_float_near(1000.0, bakery_ingredient_unit_to_grams(1, 'kg'), '1 kg to grams');
assert_float_near(453.59237, bakery_ingredient_unit_to_grams(1, 'lb'), '1 lb to grams');
assert_float_near(1.0, bakery_ingredient_grams_to_unit(1000, 'kg'), '1000 g to kg');
assert_true(bakery_ingredient_unit_to_grams(5, 'each') === null, 'each is not converted');
assert_true(bakery_ingredient_stock_unit_comparable('kg'), 'kg comparable');
assert_true(!bakery_ingredient_stock_unit_comparable('bag'), 'bag not comparable');

echo "\n=== Batch math ===\n";
$batch = bakery_ingredient_requirements_product_batches(120, 500, 60000, 18000);
assert_true($batch['batch_reference_configured'], 'batch reference configured');
assert_float_near(36.0, $batch['reference_yield_units'], '18000g batch / 500g loaf = 36 units');
assert_float_near(3.333333, $batch['theoretical_product_batches'], '120 / 36 batches', 0.001);
assert_eq(4, $batch['suggested_whole_product_batches'], 'ceil(3.33) = 4 whole batches');

echo "\n=== Formula explosion (shared ingredient) ===\n";
$products = [
    [
        'product_id' => 1,
        'product_name' => 'Sourdough',
        'quantity' => 120,
        'weight_grams' => 500,
        'dough_type_id' => 10,
        'dough_type_name' => 'Sourdough',
        'standard_batch_dough_grams' => 18000,
        'demand_quantity' => 100,
        'quantity_basis' => 'production_plan',
        'plan_vs_demand_delta' => 20,
    ],
    [
        'product_id' => 2,
        'product_name' => 'Baguette',
        'quantity' => 60,
        'weight_grams' => 300,
        'dough_type_id' => 11,
        'dough_type_name' => 'Baguette',
        'standard_batch_dough_grams' => null,
        'demand_quantity' => 60,
        'quantity_basis' => 'production_plan',
        'plan_vs_demand_delta' => 0,
    ],
];
$formulas = [
    10 => [
        ['ingredient_id' => 1, 'ingredient_name' => 'Flour', 'unit' => 'kg', 'percentage' => 100.0],
        ['ingredient_id' => 2, 'ingredient_name' => 'Salt', 'unit' => 'g', 'percentage' => 2.2],
    ],
    11 => [
        ['ingredient_id' => 1, 'ingredient_name' => 'Flour', 'unit' => 'kg', 'percentage' => 100.0],
        ['ingredient_id' => 2, 'ingredient_name' => 'Salt', 'unit' => 'g', 'percentage' => 2.0],
    ],
];
$exploded = bakery_ingredient_requirements_explode($products, $formulas);
$flour = null;
$salt = null;
foreach ($exploded['ingredients'] as $row) {
    if ((int)$row['ingredient_id'] === 1) {
        $flour = $row;
    }
    if ((int)$row['ingredient_id'] === 2) {
        $salt = $row;
    }
}
assert_true($flour !== null, 'flour aggregated across products');
assert_float_near(76355.5, (float)$flour['required_grams'], 'flour total grams', 1.0);
assert_true(count($flour['contributors']) === 2, 'flour has two product contributors');
assert_true($salt !== null, 'salt aggregated');
assert_eq(2, (int)$exploded['totals']['products'], 'two products exploded');
assert_eq(0, (int)$exploded['totals']['exceptions'], 'no blocking config errors');
assert_true(count($exploded['exceptions']) >= 1, 'informational batch reference notice present');

echo "\n=== Stock enrichment ===\n";
$inventory = [
    1 => [
        'ingredient_id' => 1,
        'ingredient_name' => 'Flour',
        'catalogue_unit' => 'kg',
        'quantity_on_hand' => 50.0,
        'on_hand_grams' => 50000.0,
        'stock_unit_comparable' => true,
        'package_size' => 25.0,
    ],
];
$enriched = bakery_ingredient_requirements_enrich_stock([$flour], $inventory);
$row = $enriched[0];
assert_true($row['stock_trustworthy'], 'flour stock comparable');
assert_float_near(26355.5, (float)$row['shortage_grams'], 'shortage grams', 1.0);
assert_true(strpos((string)$row['suggested_purchase'], '×') !== false, 'package-based purchase suggestion');

echo "\n=== Default source ===\n";
assert_eq('bake', bakery_ingredient_requirements_resolve_source(null), 'default source is the bake list');
assert_eq('bake', bakery_ingredient_requirements_resolve_source(''), 'empty resolves to the bake list');
assert_eq('plan', bakery_ingredient_requirements_resolve_source('plan'), 'saved drafts stay available as a secondary source');

echo "\n=== Canonical piece grams: 100 conchas ===\n";
$conchaProducts = [[
    'product_id' => 90,
    'product_name' => 'Concha',
    'quantity' => 100,
    'weight_grams' => 60,
    'dough_type_id' => 90,
    'dough_type_name' => 'Concha dough',
    'standard_batch_dough_grams' => null,
    'demand_quantity' => 100,
    'quantity_basis' => 'bake_list',
    'plan_vs_demand_delta' => 0,
]];
$conchaFormulas = [
    90 => [
        ['ingredient_id' => 11, 'ingredient_name' => 'Flour', 'unit' => 'kg', 'percentage' => 50.0],
        ['ingredient_id' => 12, 'ingredient_name' => 'Sugar', 'unit' => 'kg', 'percentage' => 20.0],
    ],
];
$conchaPiece = bakery_formula_product_piece_grams($conchaFormulas[90], [], [], 60.0);
$pieceFlour = null;
$pieceSugar = null;
foreach ($conchaPiece['ingredients'] as $line) {
    if ((int)$line['ingredient_id'] === 11) {
        $pieceFlour = (float)$line['grams'];
    }
    if ((int)$line['ingredient_id'] === 12) {
        $pieceSugar = (float)$line['grams'];
    }
}
assert_float_near(42.857142, $pieceFlour, 'one 60 g concha uses 42.857 g flour at 50/70', 0.001);
assert_float_near(17.142857, $pieceSugar, 'one 60 g concha uses 17.143 g sugar at 20/70', 0.001);
$conchaExploded = bakery_ingredient_requirements_explode($conchaProducts, $conchaFormulas);
$conchaFlour = null;
$conchaSugar = null;
foreach ($conchaExploded['ingredients'] as $row) {
    if ((int)$row['ingredient_id'] === 11) {
        $conchaFlour = $row;
    }
    if ((int)$row['ingredient_id'] === 12) {
        $conchaSugar = $row;
    }
}
assert_float_near(4285.714, (float)$conchaFlour['required_grams'], '100 conchas need 4285.714 g flour', 0.01);
assert_float_near(1714.286, (float)$conchaSugar['required_grams'], '100 conchas need 1714.286 g sugar', 0.01);
assert_float_near($pieceFlour * 100, (float)$conchaFlour['required_grams'], 'planner flour total matches canonical piece grams × 100', 0.01);
assert_float_near($pieceSugar * 100, (float)$conchaSugar['required_grams'], 'planner sugar total matches canonical piece grams × 100', 0.01);

echo "\n=== Volume conversion ===\n";
$milkGalGrams = 8.6 * BAKERY_GRAMS_PER_LB;
assert_float_near($milkGalGrams, bakery_ingredient_quantity_to_grams(1, 'gal', 'Whole Milk'), '1 gallon of milk uses the 8.6 lb/gal density', 0.001);
assert_float_near($milkGalGrams / 4.0, bakery_ingredient_quantity_to_grams(1, 'qt', 'Whole Milk'), '1 quart of milk is a quarter gallon', 0.001);
assert_float_near($milkGalGrams / BAKERY_LITRES_PER_US_GALLON, bakery_ingredient_quantity_to_grams(1, 'L', 'Whole Milk'), '1 litre of milk uses the same density', 0.01);
assert_true(bakery_ingredient_quantity_to_grams(1, 'gal', 'House Glaze') === null, 'a liquid with no named density does not convert');
assert_true(!bakery_ingredient_stock_unit_comparable('gal', 'House Glaze'), 'unknown liquid gallon is not comparable');
assert_true(bakery_ingredient_stock_unit_comparable('gal', 'Whole Milk'), 'milk gallons are comparable');

echo "\n=== Demand labels ===\n";
assert_eq('Dated orders', bakery_ingredient_requirements_demand_mode_label('dated'), 'dated mode label');
assert_eq('Dated orders and standing forecast', bakery_ingredient_requirements_demand_mode_label('merged'), 'merged mode label');
assert_eq('Standing forecast', bakery_ingredient_requirements_demand_mode_label('standing'), 'standing mode label');
$plannerPage = (string)file_get_contents($root . '/ingredient_requirements.php');
assert_true(strpos($plannerPage, "demand_mode'] === 'daily_orders'") === false, 'planner no longer tests the unused daily_orders mode');
assert_true(strpos($plannerPage, 'bakery_ingredient_requirements_demand_mode_label') !== false, 'planner uses the demand-mode label helper');

echo "\n=== Run-out estimate ===\n";
assert_eq(3, bakery_ingredient_run_out_day(10000.0, [4000.0, 4000.0, 4000.0, 4000.0]), '10 kg on hand and 4 kg/day runs out on day 3');
assert_eq(null, bakery_ingredient_run_out_day(10000.0, [1000.0, 1000.0, 1000.0]), 'stock that lasts the horizon has no run-out day');
assert_eq(null, bakery_ingredient_run_out_day(null, [4000.0, 4000.0]), 'incomparable on-hand has no run-out day');

echo "\n=== Purchase notes (Mission 63A) ===\n";
require_once $root . '/includes/ingredient_purchase_notes.php';
$notesSrc = (string)file_get_contents($root . '/includes/ingredient_purchase_notes.php');
assert_true(strpos($notesSrc, 'function bakery_ingredient_purchase_note_upsert') !== false, 'upsert helper exists');
assert_true(is_file($root . '/database/schema/081_ingredient_purchase_notes.sql'), 'migration 081 exists');
$unmarked = bakery_ingredient_purchase_notes_unmarked_needed(
    [
        ['ingredient_id' => 1, 'ingredient_name' => 'Flour', 'required_grams' => 1000, 'shortage_grams' => 500, 'suggested_purchase' => '1 × 25 kg'],
        ['ingredient_id' => 2, 'ingredient_name' => 'Salt', 'required_grams' => 10, 'shortage_grams' => 0, 'suggested_purchase' => null],
        ['ingredient_id' => 3, 'ingredient_name' => 'Water', 'required_grams' => 0, 'shortage_grams' => 0, 'suggested_purchase' => null],
    ],
    [
        2 => ['ordered' => 1, 'received' => 0],
    ]
);
assert_eq(1, count($unmarked), 'only unmarked needed ingredients surface');
assert_eq(1, (int)$unmarked[0]['ingredient_id'], 'flour remains unmarked');
$plannerPage = (string)file_get_contents($root . '/ingredient_requirements.php');
assert_true(strpos($plannerPage, 'save_purchase_note') !== false, 'planner can save purchase notes');
assert_true(strpos($plannerPage, 'bakery_ui_h(') !== false, 'planner escapes with the shared UI helper');
assert_true(strpos($plannerPage, 'bakery_ui_script_tag()') !== false, 'planner loads the shared UI script');
assert_true(strpos((string)file_get_contents($root . '/includes/ingredient_requirements.php'), 'bakery_formula_product_piece_grams') !== false, 'planner uses the canonical piece-grams function');
assert_true(strpos((string)file_get_contents($root . '/includes/ingredient_requirements.php'), 'bakery_production_bake_list') !== false, 'planner calls the bake list');
$pcPage = (string)file_get_contents($root . '/production_center.php');
assert_true(strpos($pcPage, 'ingredient_unmarked_chip') !== false, 'Production Center shows unmarked ingredient chip');

echo "\n=== Bake-list plan usage fixture ===\n";
$fixture = [
    'dough' => 9101,
    'product' => 9101,
    'flour' => 9101,
    'sugar' => 9102,
    'customer' => 1,
];
$cleanup = static function () use ($db, $fixture): void {
    $db->prepare('DELETE FROM standing_orders WHERE product_id = ?')->execute([$fixture['product']]);
    $db->prepare('DELETE FROM formula_ingredients WHERE dough_type_id = ?')->execute([$fixture['dough']]);
    $db->prepare('DELETE FROM products WHERE id = ?')->execute([$fixture['product']]);
    $db->prepare('DELETE FROM dough_types WHERE id = ?')->execute([$fixture['dough']]);
    $db->prepare('DELETE FROM ingredients WHERE id IN (?, ?)')->execute([$fixture['flour'], $fixture['sugar']]);
    if (function_exists('bakery_production_make_ahead_forget')) {
        bakery_production_make_ahead_forget();
    }
    if (function_exists('bakery_ingredient_bake_list_forget')) {
        bakery_ingredient_bake_list_forget();
    }
};
$cleanup();
try {
$db->prepare('INSERT INTO ingredients (id, name, description, is_active, unit, quantity_on_hand) VALUES (?, ?, ?, 1, ?, ?)')
    ->execute([$fixture['flour'], 'Planner Flour', 'loop 15 fixture', 'kg', 10]);
$db->prepare('INSERT INTO ingredients (id, name, description, is_active, unit, quantity_on_hand) VALUES (?, ?, ?, 1, ?, ?)')
    ->execute([$fixture['sugar'], 'Planner Sugar', 'loop 15 fixture', 'kg', 10]);
$db->prepare('INSERT INTO dough_types (id, name, description, product_line_id) VALUES (?, ?, ?, 2)')
    ->execute([$fixture['dough'], 'Planner Concha Dough', 'loop 15 fixture']);
$productSql = 'INSERT INTO products (id, name, dough_type_id, price, weight_grams, description,
  default_quantity_monday, default_quantity_tuesday, default_quantity_wednesday,
  default_quantity_thursday, default_quantity_friday, default_quantity_saturday, default_quantity_sunday';
$productVals = [$fixture['product'], 'Planner Concha', $fixture['dough'], 2.25, 60, 'loop 15 fixture', 0, 0, 0, 0, 0, 0, 0];
if (column_exists($db, 'products', 'make_ahead_days')) {
    $productSql .= ', make_ahead_days) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
    $productVals[] = 0;
} else {
    $productSql .= ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
}
$db->prepare($productSql)->execute($productVals);
$db->prepare('INSERT INTO formula_ingredients (dough_type_id, ingredient_id, percentage) VALUES (?, ?, ?), (?, ?, ?)')
    ->execute([$fixture['dough'], $fixture['flour'], 50.0, $fixture['dough'], $fixture['sugar'], 20.0]);

$bakeDate = '2026-12-23';
$weekday = bakery_standing_day_from_date($bakeDate);
$db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)')
    ->execute([$fixture['customer'], $fixture['product'], $weekday, 100]);
bakery_ingredient_bake_list_forget();

$usage = bakery_ingredient_plan_usage($db, [$bakeDate]);
$usageFlour = $usage['ingredients'][$fixture['flour']] ?? null;
$usageSugar = $usage['ingredients'][$fixture['sugar']] ?? null;
assert_true($usageFlour !== null, 'plan usage includes fixture flour');
assert_true($usageSugar !== null, 'plan usage includes fixture sugar');
assert_float_near(4285.714, (float)$usageFlour['by_date'][$bakeDate], 'bake-list usage: 100 conchas → 4285.714 g flour', 0.05);
assert_float_near(1714.286, (float)$usageSugar['by_date'][$bakeDate], 'bake-list usage: 100 conchas → 1714.286 g sugar', 0.05);
$bakeList = bakery_production_bake_list($db, $bakeDate);
$fixtureBakeQty = 0;
foreach ($bakeList['items'] as $item) {
    if ((int)$item['product_id'] === $fixture['product']) {
        $fixtureBakeQty = (int)$item['bake_quantity'];
    }
}
assert_eq(100, $fixtureBakeQty, 'bake list counts 100 fixture conchas');
$bakePlan = bakery_ingredient_requirements_build($db, $bakeDate, 'bake');
$fixtureRow = null;
foreach ($bakePlan['production_rows'] as $row) {
    if ((int)$row['product_id'] === $fixture['product']) {
        $fixtureRow = $row;
        break;
    }
}
assert_true($fixtureRow !== null, 'bake planner includes the fixture concha');
assert_eq(100, (int)$fixtureRow['planned_quantity'], 'planner bake row shows 100 conchas');
assert_eq(100 - (int)$fixtureRow['demand_quantity'], (int)$fixtureRow['plan_vs_demand_delta'], 'bake minus demand uses the bake quantity, not the saved draft');

echo "\n=== Make-ahead pooled once ===\n";
if (!column_exists($db, 'products', 'make_ahead_days')) {
    assert_true(false, 'make_ahead_days column is required for the pooled-bake test');
} else {
    $db->prepare('DELETE FROM standing_orders WHERE product_id = ?')->execute([$fixture['product']]);
    $db->prepare('UPDATE products SET make_ahead_days = 2 WHERE id = ?')->execute([$fixture['product']]);
    bakery_production_make_ahead_forget();
    bakery_ingredient_bake_list_forget();

    $friday = '2026-12-25';
    $window = bakery_production_make_ahead_window(2, $friday);
    assert_true(is_array($window), 'make-ahead window exists for the Friday fixture date');
    $cover = $window['cover_dates'];
    $qtyByDate = [];
    $pooled = 0;
    foreach ($cover as $coverDate) {
        $qty = 10 + (int)date('N', strtotime($coverDate));
        $qtyByDate[$coverDate] = $qty;
        $pooled += $qty;
        $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)')
            ->execute([$fixture['customer'], $fixture['product'], bakery_standing_day_from_date($coverDate), $qty]);
    }
    bakery_ingredient_bake_list_forget();
    $first = $cover[0];
    $firstBake = bakery_production_bake_list($db, $first);
    $pooledBake = 0;
    foreach ($firstBake['items'] as $item) {
        if ((int)$item['product_id'] === $fixture['product']) {
            $pooledBake = (int)$item['bake_quantity'];
        }
    }
    assert_true($pooledBake > 0, 'first covered day bake list carries a pooled quantity');
    $naive = 0;
    foreach ($cover as $coverDate) {
        $dayBake = bakery_production_bake_list($db, $coverDate);
        foreach ($dayBake['items'] as $item) {
            if ((int)$item['product_id'] === $fixture['product']) {
                $naive += (int)$item['bake_quantity'];
            }
        }
    }
    assert_eq($pooledBake, $naive, 'summing bake-list quantities across cover days equals the pooled bake once');
    $coverUsage = bakery_ingredient_plan_usage($db, $cover);
    $flourTotal = (float)($coverUsage['ingredients'][$fixture['flour']]['total_grams'] ?? 0);
    $pieceFlourGrams = 42.857142;
    $expectedOnce = $pieceFlourGrams * $pooledBake;
    assert_float_near($expectedOnce, $flourTotal, 'pooled make-ahead flour is counted once across the cover days', 0.2);
    assert_float_near($expectedOnce, (float)$coverUsage['ingredients'][$fixture['flour']]['by_date'][$first], 'first covered day carries the pooled flour', 0.2);
    for ($i = 1; $i < count($cover); $i++) {
        assert_float_near(0.0, (float)($coverUsage['ingredients'][$fixture['flour']]['by_date'][$cover[$i]] ?? 0), 'later covered day ' . $cover[$i] . ' adds no flour', 0.05);
    }
    unset($qtyByDate, $pooled);
}

echo "\n=== Horizon run-out from fixture stock ===\n";
$db->prepare('DELETE FROM standing_orders WHERE product_id = ?')->execute([$fixture['product']]);
if (column_exists($db, 'products', 'make_ahead_days')) {
    $db->prepare('UPDATE products SET make_ahead_days = 0 WHERE id = ?')->execute([$fixture['product']]);
}
if (function_exists('bakery_production_make_ahead_forget')) {
    bakery_production_make_ahead_forget();
}
$db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)')
    ->execute([$fixture['customer'], $fixture['product'], bakery_standing_day_from_date($bakeDate), 100]);
bakery_ingredient_bake_list_forget();
$db->prepare('UPDATE ingredients SET quantity_on_hand = 10 WHERE id = ?')->execute([$fixture['flour']]);
$horizon = bakery_ingredient_horizon_estimate($db, $bakeDate, 7);
$horizonFlour = null;
foreach ($horizon['ingredients'] as $row) {
    if ((int)$row['ingredient_id'] === $fixture['flour']) {
        $horizonFlour = $row;
        break;
    }
}
assert_true($horizonFlour !== null, 'horizon includes fixture flour');
assert_true(!empty($horizon['estimate']), 'horizon is labelled an estimate');
assert_float_near(10000.0, (float)($horizonFlour['on_hand_grams'] ?? 0), 'horizon flour on hand is 10 kg', 0.01);
assert_float_near(5714.286, (float)($horizonFlour['by_date'][$bakeDate]['remaining_grams'] ?? 0), 'remaining flour after the start day is 5714.286 g', 0.05);
assert_true(array_key_exists('run_out_day', $horizonFlour) && $horizonFlour['run_out_day'] === null, '10 kg flour covering 100 conchas a day does not run out in 7 days');

$db->prepare('UPDATE products SET weight_grams = 40 WHERE id = ?')->execute([$fixture['product']]);
$db->prepare('UPDATE formula_ingredients SET percentage = 100 WHERE dough_type_id = ? AND ingredient_id = ?')
    ->execute([$fixture['dough'], $fixture['flour']]);
$db->prepare('UPDATE formula_ingredients SET percentage = 0 WHERE dough_type_id = ? AND ingredient_id = ?')
    ->execute([$fixture['dough'], $fixture['sugar']]);
$db->prepare('DELETE FROM standing_orders WHERE product_id = ?')->execute([$fixture['product']]);
for ($i = 0; $i < 3; $i++) {
    $day = date('Y-m-d', strtotime($bakeDate . ' +' . $i . ' days'));
    $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)')
        ->execute([$fixture['customer'], $fixture['product'], bakery_standing_day_from_date($day), 100]);
}
bakery_ingredient_bake_list_forget();
$db->prepare('UPDATE ingredients SET quantity_on_hand = 10 WHERE id = ?')->execute([$fixture['flour']]);
$shortHorizon = bakery_ingredient_horizon_estimate($db, $bakeDate, 3);
$shortFlour = null;
foreach ($shortHorizon['ingredients'] as $row) {
    if ((int)$row['ingredient_id'] === $fixture['flour']) {
        $shortFlour = $row;
        break;
    }
}
assert_true($shortFlour !== null, '3-day horizon includes fixture flour');
assert_float_near(4000.0, (float)($shortFlour['by_date'][$bakeDate]['needed_grams'] ?? 0), '3-day fixture uses 4 kg flour on the start day', 0.05);
assert_eq(3, $shortFlour['run_out_day'] ?? null, '10 kg on hand and 4 kg/day runs out on horizon day 3');

$milkId = 9103;
$db->prepare('DELETE FROM formula_ingredients WHERE ingredient_id = ?')->execute([$milkId]);
$db->prepare('DELETE FROM ingredients WHERE id = ?')->execute([$milkId]);
$db->prepare('INSERT INTO ingredients (id, name, description, is_active, unit, quantity_on_hand) VALUES (?, ?, ?, 1, ?, ?)')
    ->execute([$milkId, 'Whole Milk', 'loop 15 fixture', 'gal', 1]);
$db->prepare('INSERT INTO formula_ingredients (dough_type_id, ingredient_id, percentage) VALUES (?, ?, ?)')
    ->execute([$fixture['dough'], $milkId, 10.0]);
bakery_ingredient_bake_list_forget();
$milkHorizon = bakery_ingredient_horizon_estimate($db, $bakeDate, 3);
$milkRow = null;
foreach ($milkHorizon['ingredients'] as $row) {
    if ((int)$row['ingredient_id'] === $milkId) {
        $milkRow = $row;
        break;
    }
}
$milkGalGrams = 8.6 * BAKERY_GRAMS_PER_LB;
assert_true($milkRow !== null, 'horizon includes gallon milk');
assert_float_near($milkGalGrams, (float)($milkRow['on_hand_grams'] ?? 0), '1 gallon of milk on hand converts with the 8.6 lb/gal density', 0.01);
assert_true(empty($milkRow['cant_compare']), 'named milk gallons are comparable on the horizon');

} finally {
    $db->prepare('DELETE FROM formula_ingredients WHERE ingredient_id = ?')->execute([9103]);
    $db->prepare('DELETE FROM ingredients WHERE id = ?')->execute([9103]);
    $cleanup();
}

echo "\n=== Spanish planner fallbacks ===\n";
$plannerPage = (string)file_get_contents($root . '/ingredient_requirements.php');
$includeSrc = (string)file_get_contents($root . '/includes/ingredient_requirements.php');
assert_true(strpos($includeSrc, 'function bakery_ingredient_planner_fallbacks') !== false, 'include owns the bilingual planner fallbacks');
assert_true(strpos($plannerPage, 'show the English fallback') === false, 'planner page no longer documents an English-only fallback');
assert_true(strpos($plannerPage, 'bakery_day_names(true)') !== false, 'horizon day headers follow the active locale');
assert_true(strpos($plannerPage, 'run_out_date') !== false && strpos($plannerPage, 'bakery_ui_h($runOutLabel)') !== false, 'run-out day is shown as a localized weekday and date');
assert_true(strpos($includeSrc, 'function bakery_ingredient_bake_list_for_date') !== false, 'planner reuses the bake list for a date inside one request');

$fallbacks = bakery_ingredient_planner_fallbacks();
preg_match_all("/ingredient_planner\\.[a-z0-9_]+/", $plannerPage, $pageKeys);
$pageKeyList = array_values(array_unique($pageKeys[0]));
foreach ($pageKeyList as $pageKey) {
    if ($pageKey === 'ingredient_planner.source_') {
        continue;
    }
    assert_true(isset($fallbacks[$pageKey]['es']) && $fallbacks[$pageKey]['es'] !== '', 'Spanish fallback exists for ' . $pageKey);
}
foreach (['bake', 'plan', 'demand', 'to_produce'] as $sourceKey) {
    assert_true(isset($fallbacks['ingredient_planner.source_' . $sourceKey]['es']), 'Spanish fallback exists for source ' . $sourceKey);
    assert_true(isset($fallbacks['ingredient_planner.source_' . $sourceKey . '_detail']['es']), 'Spanish fallback exists for source detail ' . $sourceKey);
}

$previousLocale = $_SESSION['locale'] ?? null;
$_SESSION['locale'] = 'en';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}
assert_eq('Standing forecast', bakery_ingredient_requirements_demand_mode_label('standing'), 'English standing label stays English');
assert_eq('Next 7 bake days', bakery_ingredient_planner_text('ingredient_planner.horizon_title', 'Next 7 bake days'), 'English horizon title stays English');

$_SESSION['locale'] = 'es';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}
assert_eq('es', bakery_locale(), 'planner tests can switch locale to Spanish');
assert_eq('Pronóstico fijo', bakery_ingredient_requirements_demand_mode_label('standing'), 'Spanish standing label');
assert_eq('Pedidos con fecha', bakery_ingredient_requirements_demand_mode_label('dated'), 'Spanish dated label');
assert_eq('Pedidos con fecha y pronóstico fijo', bakery_ingredient_requirements_demand_mode_label('merged'), 'Spanish merged label');
assert_eq('Próximos 7 días de horneado', bakery_ingredient_planner_text('ingredient_planner.horizon_title', 'Next 7 bake days'), 'Spanish horizon title');
assert_eq('Lo que van a hornear', bakery_ingredient_planner_text('ingredient_planner.source_bake', 'What bakers will make'), 'Spanish bake-list source label');
assert_eq(
    'No se puede comparar: lo disponible está en gal y esa unidad no se puede pasar a gramos con honestidad.',
    bakery_ingredient_planner_text('ingredient_planner.cant_compare_unit', 'Can\'t compare: on hand is in :unit, and that unit has no honest conversion to grams.', ['unit' => 'gal']),
    'Spanish can\'t-compare sentence keeps the unit token'
);
$esPlan = bakery_ingredient_requirements_build($db, date('Y-m-d', strtotime('+1 day')), 'bake');
assert_true(strpos((string)$esPlan['source_label'], 'hornear') !== false, 'Spanish bake source label is readable');
assert_true(
    strpos((string)$esPlan['source_detail'], 'Lista de horneado') !== false
        || strpos((string)$esPlan['source_detail'], 'confirmada') !== false,
    'Spanish bake source detail is readable'
);
assert_true(strpos((string)$esPlan['yield_note'], 'gramos') !== false, 'Spanish yield note is readable');
assert_true(strpos((string)$esPlan['unit_note'], 'gramos') !== false, 'Spanish unit note is readable');
assert_eq('1 pieza de Concha no tiene fórmula', bakery_ingredient_missing_formula_text(1, 'Concha'), 'Spanish missing-formula singular');

if ($previousLocale === null) {
    unset($_SESSION['locale']);
} else {
    $_SESSION['locale'] = $previousLocale;
}
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}

echo "\n=== Summary ===\n";
echo "Passed: {$GLOBALS['TEST_PASS']}\n";
echo "Failed: {$GLOBALS['TEST_FAIL']}\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
