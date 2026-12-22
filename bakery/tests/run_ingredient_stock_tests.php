<?php
/**
 * Ingredient stock counts, receipts, Baker Day Inventario tab.
 *
 * Usage: php tests/run_ingredient_stock_tests.php
 * Database: bakerysf_test only.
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
require_once $root . '/includes/schema_sql.php';
require_once $root . '/includes/hosted_migration_runtime.php';
require_once $root . '/includes/ingredient_prices.php';
require_once $root . '/includes/ingredient_stock.php';
require_once $root . '/includes/baker_stock.php';
require_once $root . '/includes/operational_timeline.php';
require_once $root . '/includes/ingredient_purchase_notes.php';

$db = check_mysql_connection();
bakery_assert_local_test_target($db);
$GLOBALS['db'] = $db;

$fail = 0;
$assert = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . PHP_EOL;
    if (!$ok) {
        $fail++;
    }
};
$near = static function ($expected, $actual, string $label, float $epsilon = 0.0005) use ($assert): void {
    $assert(abs((float)$expected - (float)$actual) <= $epsilon, $label . ' (expected=' . $expected . ' actual=' . $actual . ')');
};

$migration = $root . '/database/schema/136_ingredient_stock_fields.sql';
$migrationSql = (string)file_get_contents($migration);
[$safe, $safeMessage] = bakery_hosted_migration_sql_safe($migrationSql);
$assert($safe, '136 is an additive hosted migration: ' . $safeMessage);
$assert(strpos($migrationSql, 'ADD COLUMN IF NOT EXISTS') === false, '136 does not use ADD COLUMN IF NOT EXISTS');
$assert(strpos($migrationSql, 'counted_at') !== false, '136 adds counted_at');
$assert(strpos($migrationSql, 'counted_by_user_id') !== false, '136 adds counted_by_user_id');
$assert(strpos($migrationSql, 'name_es') !== false, '136 adds name_es');
$assert(strpos($migrationSql, 'item_kind') !== false, '136 adds item_kind');

$stockColumns = ['counted_at', 'counted_by_user_id', 'name_es', 'item_kind'];
$forgetStockColumns = static function () use ($stockColumns): void {
    foreach ($stockColumns as $column) {
        bakery_forget_column_exists('ingredients', $column);
    }
};
$dropStockColumns = static function () use ($db, $stockColumns, $forgetStockColumns): void {
    foreach ($stockColumns as $column) {
        if (column_exists($db, 'ingredients', $column)) {
            $db->exec('ALTER TABLE ingredients DROP COLUMN `' . str_replace('`', '``', $column) . '`');
        }
    }
    $forgetStockColumns();
};
$applyStockMigration = static function () use ($db, $migration, $forgetStockColumns): void {
    if (!column_exists($db, 'ingredients', 'counted_at')) {
        bakery_run_sql_file($db, $migration);
    }
    $forgetStockColumns();
};

$userId = (int)$db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$assert($userId > 0, 'a user exists to stamp counts');

echo "\n=== Count, receive, mark out, and list work before migration 136 ===\n";
$dropStockColumns();
$assert(!bakery_ingredient_stock_fields_ready($db), 'stock fields are absent before migration 136');
$prePrefix = 'zzs-pre-' . bin2hex(random_bytes(3)) . '-';
$db->prepare('DELETE FROM ingredients WHERE name LIKE ?')->execute([$prePrefix . '%']);
$preInsert = $db->prepare(
    'INSERT INTO ingredients (name, unit, quantity_on_hand, reorder_level, package_size, supplier_name)
     VALUES (?, ?, ?, ?, ?, ?)'
);
$preInsert->execute([$prePrefix . 'flour', 'kg', 10, 20, 25, 'Molino']);
$preFlourId = (int)$db->lastInsertId();
$preInsert->execute([$prePrefix . 'salt', 'kg', 4, 2, 1, '']);
$preSaltId = (int)$db->lastInsertId();
$preZero = bakery_ingredient_stock_count($db, $preSaltId, 0.0, $userId);
$assert(!empty($preZero['ok']) && !empty($preZero['changed']), 'count works before migration 136');
$preSaltQty = $db->prepare('SELECT quantity_on_hand FROM ingredients WHERE id = ?');
$preSaltQty->execute([$preSaltId]);
$near(0, $preSaltQty->fetchColumn(), 'count 0 stores 0 before migration 136');
$preRecv = bakery_ingredient_stock_receive($db, $preFlourId, 3.0, $userId, null);
$near(85, $preRecv['quantity_on_hand'], 'receive works before migration 136');
$preOut = bakery_ingredient_stock_mark_out($db, $preFlourId, $userId);
$near(0, $preOut['quantity_on_hand'], 'mark out works before migration 136');
$preList = bakery_ingredient_stock_list($db, ['include_inactive' => true]);
$preById = [];
foreach ($preList as $row) {
    $preById[(int)$row['id']] = $row;
}
$assert(isset($preById[$preFlourId]), 'list works before migration 136');
$assert(($preById[$preFlourId]['counted_at'] ?? null) === null, 'list leaves counted_at empty before migration 136');
$_GET['stage'] = 'inventory';
ob_start();
bakery_baker_stock_render_panel($db, ['id' => $userId, 'role_slug' => 'baker'], null, date('Y-m-d'));
$preHtml = (string)ob_get_clean();
$assert(strpos($preHtml, 'id="bakerStockPanel"') !== false, 'Inventario tab renders before migration 136');
unset($_GET['stage']);
$db->prepare('DELETE FROM ingredients WHERE name LIKE ?')->execute([$prePrefix . '%']);

$applyStockMigration();
$assert(bakery_ingredient_stock_fields_ready($db), 'stock fields exist on bakerysf_test');

$gitIds = include $root . '/includes/schema_git_ids.php';
$assert(in_array('136_ingredient_stock_fields', $gitIds, true), 'schema_git_ids lists 136_ingredient_stock_fields');

$prefix = 'zzs-' . bin2hex(random_bytes(3)) . '-';
$cleanup = $db->prepare('DELETE FROM ingredients WHERE name LIKE ?');
$cleanup->execute([$prefix . '%']);

$insert = $db->prepare(
    'INSERT INTO ingredients (name, name_es, unit, quantity_on_hand, reorder_level, package_size, supplier_name, item_kind, counted_at, counted_by_user_id)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$insert->execute([$prefix . 'flour', 'Harina', 'kg', 10, 20, 25, 'Molino', 'ingredient', '2026-12-01 08:00:00', $userId]);
$flourId = (int)$db->lastInsertId();
$insert->execute([$prefix . 'salt', 'Sal', 'kg', 4, 2, 1, '', 'ingredient', '2026-12-20 08:00:00', $userId]);
$saltId = (int)$db->lastInsertId();
$insert->execute([$prefix . 'bags', 'Bolsas', 'pc', 3, 10, 50, '', 'packaging', null, null]);
$bagsId = (int)$db->lastInsertId();
$insert->execute([$prefix . 'oil', 'Aceite', 'L', 8, 2, 4, '', 'ingredient', date('Y-m-d H:i:s'), $userId]);
$oilId = (int)$db->lastInsertId();
$insert->execute([$prefix . 'untouched', 'Sin tocar', 'kg', 7, 1, 1, '', 'ingredient', '2026-12-10 09:15:00', $userId]);
$untouchedId = (int)$db->lastInsertId();

echo "\n=== Count 0 stores 0, untouched rows stay put ===\n";
$beforeUntouched = $db->prepare('SELECT quantity_on_hand, counted_at FROM ingredients WHERE id = ?');
$beforeUntouched->execute([$untouchedId]);
$untouchedBefore = $beforeUntouched->fetch(PDO::FETCH_ASSOC);

$zero = bakery_ingredient_stock_count($db, $saltId, 0.0, $userId);
$assert(!empty($zero['ok']) && !empty($zero['changed']), 'counting 0 writes the salt row');
$saltRow = $db->prepare('SELECT quantity_on_hand, counted_at, counted_by_user_id FROM ingredients WHERE id = ?');
$saltRow->execute([$saltId]);
$saltStored = $saltRow->fetch(PDO::FETCH_ASSOC);
$assert($saltStored['quantity_on_hand'] !== null && $saltStored['quantity_on_hand'] !== '', 'count 0 is not stored as NULL');
$near(0, $saltStored['quantity_on_hand'], 'count 0 stores 0');
$assert((int)$saltStored['counted_by_user_id'] === $userId, 'count 0 records who counted');
$assert(!empty($saltStored['counted_at']), 'count 0 records when');

$same = bakery_ingredient_stock_save_counts($db, [
    $untouchedId => '7',
    $flourId => '10',
], $userId, [
    $untouchedId => '7',
    $flourId => '10',
]);
$assert(($same['updated'] ?? -1) === 0, 'saving the same numbers updates no rows');
$beforeUntouched->execute([$untouchedId]);
$untouchedAfter = $beforeUntouched->fetch(PDO::FETCH_ASSOC);
$assert(($untouchedAfter['counted_at'] ?? '') === ($untouchedBefore['counted_at'] ?? ''), 'untouched counted_at does not change');
$near(7, $untouchedAfter['quantity_on_hand'], 'untouched quantity stays 7');

echo "\n=== Save counts skips a row the page did not change ===\n";
$seenFlour = '10';
bakery_ingredient_stock_count($db, $flourId, 12.5, $userId);
$staleSave = bakery_ingredient_stock_save_counts($db, [
    $flourId => $seenFlour,
    $untouchedId => '7',
], $userId, [
    $flourId => $seenFlour,
    $untouchedId => '7',
]);
$flourAfterStale = $db->prepare('SELECT quantity_on_hand FROM ingredients WHERE id = ?');
$flourAfterStale->execute([$flourId]);
$near(12.5, $flourAfterStale->fetchColumn(), 'untouched stale save does not overwrite a newer count');
$assert(($staleSave['updated'] ?? -1) === 0, 'stale save updates no rows');
bakery_ingredient_stock_count($db, $flourId, 10.0, $userId);

echo "\n=== Receive 3 bags of 25 kg flour ===\n";
$flourCountedBefore = $db->prepare('SELECT counted_at FROM ingredients WHERE id = ?');
$flourCountedBefore->execute([$flourId]);
$countedAtBeforeReceive = (string)$flourCountedBefore->fetchColumn();
$eventsBefore = (int)$db->query("SELECT COUNT(*) FROM operational_events WHERE event_type = 'ingredient_stock_receive'")->fetchColumn();
$priceBefore = (int)$db->query('SELECT COUNT(*) FROM ingredient_price_history WHERE ingredient_id = ' . $flourId)->fetchColumn();
$recv = bakery_ingredient_stock_receive($db, $flourId, 3.0, $userId, null);
$near(85, $recv['quantity_on_hand'], 'receive 3 × 25 kg adds 75 kg to 10 kg on hand');
$near(75, $recv['added'], 'receive reports 75 kg added');
$flourQty = $db->prepare('SELECT quantity_on_hand FROM ingredients WHERE id = ?');
$flourQty->execute([$flourId]);
$near(85, $flourQty->fetchColumn(), 'stored flour quantity is 85 kg');
$eventsAfter = (int)$db->query("SELECT COUNT(*) FROM operational_events WHERE event_type = 'ingredient_stock_receive'")->fetchColumn();
$assert($eventsAfter === $eventsBefore + 1, 'receive records one event');
$event = $db->query("SELECT metadata FROM operational_events WHERE event_type = 'ingredient_stock_receive' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$meta = json_decode((string)($event['metadata'] ?? ''), true);
$assert(is_array($meta) && (int)($meta['ingredient_id'] ?? 0) === $flourId, 'receive event names the flour');
$near(10, $meta['old_qty'] ?? -1, 'receive event stores the old quantity');
$near(85, $meta['new_qty'] ?? -1, 'receive event stores the new quantity');
$priceAfter = (int)$db->query('SELECT COUNT(*) FROM ingredient_price_history WHERE ingredient_id = ' . $flourId)->fetchColumn();
$assert($priceAfter === $priceBefore, 'receive without a price writes no price-history row');
$flourCounted = $db->prepare('SELECT counted_at, quantity_on_hand FROM ingredients WHERE id = ?');
$flourCounted->execute([$flourId]);
$flourAfterFirstRecv = $flourCounted->fetch(PDO::FETCH_ASSOC);
$assert(($flourAfterFirstRecv['counted_at'] ?? '') === $countedAtBeforeReceive, 'receive does not stamp counted_at');

$qtyBeforeFailedPrice = (float)$flourAfterFirstRecv['quantity_on_hand'];
$db->exec('RENAME TABLE ingredient_price_history TO ingredient_price_history_zz');
$priceFailed = false;
try {
    bakery_ingredient_stock_receive($db, $flourId, 1.0, $userId, 40.0);
} catch (Throwable $e) {
    $priceFailed = true;
} finally {
    $db->exec('RENAME TABLE ingredient_price_history_zz TO ingredient_price_history');
}
$assert($priceFailed, 'receive with a price fails when price history cannot be written');
$flourQtyAfterFail = $db->prepare('SELECT quantity_on_hand FROM ingredients WHERE id = ?');
$flourQtyAfterFail->execute([$flourId]);
$near($qtyBeforeFailedPrice, $flourQtyAfterFail->fetchColumn(), 'failed price write leaves on-hand unchanged');

$recvPrice = bakery_ingredient_stock_receive($db, $flourId, 1.0, $userId, 40.0);
$near(110, $recvPrice['quantity_on_hand'], 'second receive adds another 25 kg');
$priceAfter2 = (int)$db->query('SELECT COUNT(*) FROM ingredient_price_history WHERE ingredient_id = ' . $flourId)->fetchColumn();
$assert($priceAfter2 === $priceBefore + 1, 'receive with a price writes one price-history row');
$priceRow = bakery_ingredient_current_price($db, $flourId);
$near(40, $priceRow['pack_price'] ?? 0, 'price-history pack price is 40');
$near(25000, $priceRow['pack_size_grams'] ?? 0, '25 kg pack is stored as 25000 g');

$noteDate = date('Y-m-d');
bakery_ingredient_purchase_note_upsert($db, $oilId, $noteDate, ['ordered' => 1, 'received' => 0, 'note' => 'today'], $userId);
$oilRecv = bakery_ingredient_stock_receive($db, $oilId, 2.0, $userId, null);
$assert(!empty($oilRecv['note_ticked']), 'receive ticks today\'s purchase note when one exists');
$note = bakery_ingredient_purchase_note_get($db, $oilId, $noteDate);
$assert(!empty($note['received']), 'purchase note received flag is on');
$near(16, $oilRecv['quantity_on_hand'], '2 packs of 4 L oil add 8 L');

echo "\n=== Mark out tops the low list ===\n";
bakery_ingredient_stock_count($db, $flourId, 50.0, $userId);
$out = bakery_ingredient_stock_mark_out($db, $flourId, $userId);
$near(0, $out['quantity_on_hand'], 'mark out sets on hand to 0');
$flourOut = $db->prepare('SELECT quantity_on_hand FROM ingredients WHERE id = ?');
$flourOut->execute([$flourId]);
$near(0, $flourOut->fetchColumn(), 'stored flour quantity is 0 after mark out');
$list = bakery_ingredient_stock_list($db, ['include_inactive' => true]);
$soon = bakery_ingredient_stock_soon_list($list);
$assert($soon !== [] && (int)$soon[0]['id'] === $flourId, 'marked-out flour tops the low list');
$assert(!empty($soon[0]['out']), 'top low-list row is flagged out');
$outEvent = $db->query("SELECT metadata FROM operational_events WHERE event_type = 'ingredient_stock_count' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$outMeta = json_decode((string)($outEvent['metadata'] ?? ''), true);
$assert(is_array($outMeta) && !empty($outMeta['out']), 'mark out records out=true on the count event');

echo "\n=== List order, packaging, volume, Spanish name ===\n";
$byId = [];
foreach ($list as $row) {
    $byId[(int)$row['id']] = $row;
}
$assert(($byId[$bagsId]['group'] ?? '') === 'packaging', 'bags are grouped as packaging');
$assert(($byId[$bagsId]['item_kind'] ?? '') === 'packaging', 'bags keep item_kind packaging');
$assert(!empty($byId[$oilId]['volume']), 'litre oil is marked as a volume item');
$assert(($byId[$oilId]['runs_out_label'] ?? '') === '', 'volume items are not compared to grams for a run-out day');
$_SESSION['locale'] = 'es';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}
$assert(bakery_ingredient_stock_display_name(['name' => 'Flour', 'name_es' => 'Harina']) === 'Harina', 'Spanish locale prefers name_es');
$_SESSION['locale'] = 'en';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}

echo "\n=== Planner usage call matches loop 15 and never fatals ===\n";
$usageSrc = (string)file_get_contents($root . '/includes/ingredient_stock.php');
$assert(strpos($usageSrc, 'bakery_ingredient_plan_usage($db, [$date])') !== false, 'plan usage is called with an array of dates');
$assert(strpos($usageSrc, 'bakery_ingredient_plan_usage($db, $date)') === false, 'plan usage is not called with a string date');
$plannerDoc = (string)file_get_contents($root . '/includes/ingredient_requirements.php');
$assert(strpos($plannerDoc, 'by_date: array<string, float>') !== false || !function_exists('bakery_ingredient_plan_usage'), 'planner documents by_date grams when loop 15 is present');
$missingMap = bakery_ingredient_stock_plan_usage_map($db, date('Y-m-d'));
if (!function_exists('bakery_ingredient_plan_usage')) {
    $assert($missingMap === [], 'missing planner returns an empty usage map');
    $GLOBALS['zz_plan_usage_mode'] = 'data';
    $GLOBALS['zz_plan_usage_id'] = $flourId;
    function bakery_ingredient_plan_usage(PDO $db, array $dates): array
    {
        $mode = (string)($GLOBALS['zz_plan_usage_mode'] ?? 'data');
        if ($mode === 'throw') {
            throw new RuntimeException('planner failed');
        }
        if ($mode === 'empty') {
            return [
                'dates' => $dates,
                'ingredients' => [],
                'by_date' => [],
                'exceptions' => [],
            ];
        }
        $date = (string)($dates[0] ?? '');
        $id = (int)($GLOBALS['zz_plan_usage_id'] ?? 0);
        return [
            'dates' => array_values($dates),
            'ingredients' => [
                $id => [
                    'ingredient_id' => $id,
                    'ingredient_name' => 'stub flour',
                    'catalogue_unit' => 'kg',
                    'by_date' => [$date => 4000.0],
                    'total_grams' => 4000.0,
                    'by_date_base' => [$date => 4.0],
                    'total_base' => 4.0,
                ],
            ],
            'by_date' => [
                $date => [
                    'committed' => false,
                    'units' => 100,
                    'products' => 1,
                    'ingredient_grams' => [$id => 4000.0],
                ],
            ],
            'exceptions' => [],
        ];
    }
}
bakery_ingredient_stock_count($db, $flourId, 10.0, $userId);
$today = date('Y-m-d');
if (isset($GLOBALS['zz_plan_usage_mode'])) {
    $GLOBALS['zz_plan_usage_mode'] = 'data';
}
$usageMap = bakery_ingredient_stock_plan_usage_map($db, $today);
if (isset($GLOBALS['zz_plan_usage_id'])) {
    $near(4000, $usageMap[$flourId] ?? 0, 'planner array signature fills daily grams');
    $wrongDate = bakery_ingredient_stock_plan_usage_from_planner(bakery_ingredient_plan_usage($db, [$today]), '1999-01-01');
    $assert($wrongDate === [], 'planner grams keyed by another bake date are not used');
}
$usageList = bakery_ingredient_stock_list($db, ['include_inactive' => true, 'date' => $today]);
$assert($usageList !== [], 'list still works when the planner returns usage');
if (isset($GLOBALS['zz_plan_usage_mode'])) {
    $GLOBALS['zz_plan_usage_mode'] = 'empty';
    $assert(bakery_ingredient_stock_plan_usage_map($db, $today) === [], 'empty planner return does not fatal');
    $emptyList = bakery_ingredient_stock_list($db, ['include_inactive' => true, 'date' => $today]);
    $assert($emptyList !== [], 'list still works when the planner returns empty');
    $GLOBALS['zz_plan_usage_mode'] = 'throw';
    $assert(bakery_ingredient_stock_plan_usage_map($db, $today) === [], 'planner exception does not fatal');
    $throwList = bakery_ingredient_stock_list($db, ['include_inactive' => true, 'date' => $today]);
    $assert($throwList !== [], 'list still works when the planner throws');
}

echo "\n=== edit_ingredient routes quantity through the stock writer ===\n";
$pageSrc = (string)file_get_contents($root . '/ingredients.php');
$editBlock = '';
if (preg_match("/case 'edit_ingredient':(.*?)case 'add_ingredient_price':/s", $pageSrc, $editMatch) === 1) {
    $editBlock = $editMatch[1];
}
$assert($editBlock !== '', 'ingredients.php has an edit_ingredient case');
$assert(strpos($editBlock, 'quantity_on_hand') === false, 'edit_ingredient UPDATE does not write quantity_on_hand');
$assert(strpos($editBlock, 'ingredients_apply_posted_count') !== false, 'edit_ingredient applies the posted count through the stock writer');
$addBlock = '';
if (preg_match("/case 'add_ingredient':(.*?)case 'edit_ingredient':/s", $pageSrc, $addMatch) === 1) {
    $addBlock = $addMatch[1];
}
$assert($addBlock !== '' && strpos($addBlock, 'quantity_on_hand') === false, 'add_ingredient INSERT does not write quantity_on_hand');
$assert(strpos($addBlock, 'ingredients_apply_posted_count') !== false, 'add_ingredient applies the posted count through the stock writer');
$assert(strpos($pageSrc, 'counts_seen[') !== false, 'count page posts the quantity it showed');
$assert(strpos($pageSrc, 'ingredients.php?view=manage?kind=') === false, 'Manage tab does not use a second question mark');
$assert(strpos($pageSrc, 'view=manage') !== false && strpos($pageSrc, '&kind=') !== false, 'Manage tab keeps kind with an ampersand');
$jsSrc = (string)file_get_contents($root . '/includes/baker_stock.js');
$assert(strpos($jsSrc, 'saveCount(item);') !== false, 'Inventario retries a save when the box differs from data-saved');
$assert(strpos($jsSrc, "addEventListener('input'") === false, 'typed quantity does not save on every input event');
$cssSrc = (string)file_get_contents($root . '/css/baker_stock.css');
$assert(strpos($cssSrc, 'bs-inventory-open') === false, 'Inventario CSS does not hide Baker Day siblings');
$assert(strpos($cssSrc, 'font-size: 0.82rem') === false, 'Inventario CSS does not restyle Baker Day tabs');

echo "\n=== Formulas hide packaging ===\n";
$formulasSrc = (string)file_get_contents($root . '/formulas.php');
$assert(strpos($formulasSrc, "item_kind") !== false, 'formulas ingredient list checks item_kind');
$assert(strpos($formulasSrc, "packaging") !== false, 'formulas ingredient list excludes packaging');

echo "\n=== Baker Day hooks and closed-tab statement count ===\n";
$pageSrc = (string)file_get_contents($root . '/baker_day.php');
$assert(substr_count($pageSrc, 'inventory-tab: button') === 1, 'baker_day.php has the inventory button hook');
$assert(substr_count($pageSrc, 'inventory-tab: panel') === 1, 'baker_day.php has the inventory panel hook');
$assert(substr_count($pageSrc, 'inventory-tab: post') === 1, 'baker_day.php has the inventory post hook');
$stockSrc = (string)file_get_contents($root . '/includes/baker_stock.php');
$assert(strpos($stockSrc, 'bakery_ingredient_stock_list') !== false, 'open tab loads the stock list');
$assert(strpos($stockSrc, 'if (!$open)') !== false, 'closed tab returns before the stock list');
$assert(strpos($pageSrc, "strncmp(\$action, 'ingredient_stock_', 17)") !== false, 'POST hook uses a 17-character ingredient_stock_ prefix');
$assert(strpos($pageSrc, "['mix', 'shape', 'pack', 'inventory']") !== false, 'Baker Day allows the inventory stage');

$_GET = [];
$questions = static function (PDO $db): int {
    return (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
};
$beforeClosed = $questions($db);
ob_start();
bakery_baker_stock_render_panel($db, ['id' => $userId, 'role_slug' => 'baker'], null, date('Y-m-d'));
$closedHtml = (string)ob_get_clean();
$closedDelta = $questions($db) - $beforeClosed - 1;
$assert($closedDelta <= 3, 'closed Inventario tab adds at most 3 statements (delta=' . $closedDelta . ')');
$assert(strpos($closedHtml, 'bakerStockPanel') === false, 'closed tab does not render the count panel');

echo "\n=== Inventario tab renders fixture items and the soon strip ===\n";
$_GET['stage'] = 'inventory';
$_SESSION['locale'] = 'es';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}
ob_start();
bakery_baker_stock_render_tab_button(date('Y-m-d'));
$buttonHtml = (string)ob_get_clean();
$assert(strpos($buttonHtml, 'stage=inventory') !== false, 'Inventario button opens the tab');
ob_start();
bakery_baker_stock_render_panel($db, ['id' => $userId, 'role_slug' => 'baker'], null, date('Y-m-d'));
$openHtml = (string)ob_get_clean();
$assert(strpos($openHtml, 'id="bakerStockPanel"') !== false, 'open tab renders the Inventario panel');
$assert(strpos($openHtml, 'Harina') !== false || strpos($openHtml, $prefix . 'flour') !== false, 'tab lists the flour fixture');
$assert(strpos($openHtml, 'Bolsas') !== false || strpos($openHtml, $prefix . 'bags') !== false, 'tab lists the packaging fixture');
$assert(strpos($openHtml, 'bs-soon') !== false, 'tab renders the running-out-soon strip');
$assert(strpos($openHtml, $prefix . 'flour') !== false || strpos($openHtml, 'Harina') !== false, 'soon strip can name the out flour');
$assert(strpos($openHtml, 'Recibí') !== false || strpos($openHtml, 'baker_stock.receive') !== false, 'tab shows Recibí (or the key until strings merge)');
$assert(strpos($openHtml, 'Se acabó') !== false || strpos($openHtml, 'baker_stock.ran_out') !== false, 'tab shows Se acabó (or the key until strings merge)');
$es = require $root . '/lang/es.php';
if (isset($es['baker_stock.tab'])) {
    $assert(strpos($openHtml, $es['baker_stock.tab']) !== false, 'Spanish catalog string appears on the tab');
    $assert(strpos($buttonHtml, $es['baker_stock.tab']) !== false, 'Spanish tab label is Inventario');
} else {
    echo "NOTE  baker_stock strings are not in lang/es.php yet; merge adds them from the PR.\n";
}

echo "\n=== HTTP: baker can count and receive; driver cannot ===\n";
$db->exec("INSERT IGNORE INTO roles (slug, name, description) VALUES ('baker', 'Baker', 'Production and pack list only')");
$db->exec("INSERT IGNORE INTO roles (slug, name, description) VALUES ('driver', 'Driver', 'Delivery routes')");
$roleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'baker'")->fetchColumn();
$driverRole = (int)$db->query("SELECT id FROM roles WHERE slug = 'driver'")->fetchColumn();
$assert($roleId > 0 && $driverRole > 0, 'baker and driver roles exist');

$freeCode = static function (PDO $db): string {
    for ($i = 0; $i < 40; $i++) {
        $candidate = (string)random_int(1000, 9999);
        $taken = $db->prepare('SELECT id FROM users WHERE login_code = ?');
        $taken->execute([$candidate]);
        if (!$taken->fetchColumn()) {
            return $candidate;
        }
    }
    return '';
};
$bakerCode = $freeCode($db);
$assert($bakerCode !== '', 'found a free baker login code');
$bakerEmail = $prefix . 'baker@example.test';
$db->prepare('DELETE FROM users WHERE email = ?')->execute([$bakerEmail]);
$db->prepare('INSERT INTO users (email, password_hash, login_code, display_name, role_id, is_active) VALUES (?, ?, ?, ?, ?, 1)')
    ->execute([$bakerEmail, password_hash('x', PASSWORD_DEFAULT), $bakerCode, 'Loop14 Baker', $roleId]);
$bakerUserId = (int)$db->lastInsertId();

$port = 8115;
$cmd = 'exec ' . escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root);
$spec = [
    0 => ['pipe', 'r'],
    1 => ['file', '/tmp/ingredient-stock-server.log', 'w'],
    2 => ['file', '/tmp/ingredient-stock-server.log', 'a'],
];
$env = $_ENV;
$env['DB_NAME'] = 'bakerysf_test';
$env['USE_PROD_DB'] = 'false';
$env['APP_ENV'] = 'local';
$proc = proc_open($cmd, $spec, $pipes, $root, $env);
$assert(is_resource($proc), 'stock page server started');

$httpFactory = static function (string $cookie) {
    return static function (string $url, ?array $post = null, array $headers = []) use ($cookie): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_COOKIEJAR => $cookie,
            CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 20,
        ]);
        if ($headers !== []) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $raw = is_string($raw) ? $raw : '';
        $split = strpos($raw, "\r\n\r\n");
        $body = $split === false ? $raw : substr($raw, $split + 4);
        $head = $split === false ? '' : substr($raw, 0, $split);
        $location = '';
        if (preg_match('/^Location:\s*(\S+)/mi', $head, $match) === 1) {
            $location = $match[1];
        }
        return ['status' => $status, 'body' => $body, 'location' => $location];
    };
};

$base = 'http://127.0.0.1:' . $port;
if (is_resource($proc)) {
    $cookieBaker = '/tmp/ingredient-stock-baker.txt';
    @unlink($cookieBaker);
    $http = $httpFactory($cookieBaker);
    $up = false;
    for ($i = 0; $i < 40; $i++) {
        $ping = $http($base . '/login.php');
        if ($ping['status'] === 200) {
            $up = true;
            break;
        }
        usleep(100000);
    }
    $assert($up, 'page server answers login');
    $login = $http($base . '/login.php');
    $token = '';
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $login['body'], $match) === 1) {
        $token = $match[1];
    }
    $signed = $http($base . '/login.php', ['csrf_token' => $token, 'code' => $bakerCode, 'next' => '/baker_day.php']);
    $assert($signed['status'] === 302, 'baker login redirects');

    $day = $http($base . '/baker_day.php?stage=inventory');
    $assert($day['status'] === 200, 'baker can open the Inventario tab');
    $assert(strpos($day['body'], 'bakerStockPanel') !== false, 'baker Inventario tab includes the stock panel');
    $csrf = '';
    if (preg_match('/data-csrf="([^"]+)"/', $day['body'], $match) === 1) {
        $csrf = $match[1];
    }
    $assert($csrf !== '', 'baker day page exposes a CSRF token');

    $countPost = $http(
        $base . '/baker_day.php',
        [
            'csrf_token' => $csrf,
            'action' => 'ingredient_stock_count',
            'ingredient_id' => (string)$saltId,
            'quantity' => '2.5',
            'stage' => 'inventory',
            'date' => date('Y-m-d'),
        ],
        ['Accept: application/json', 'X-CSRF-TOKEN: ' . $csrf]
    );
    $assert($countPost['status'] === 200, 'baker count POST returns 200');
    $countJson = json_decode($countPost['body'], true);
    $assert(is_array($countJson) && !empty($countJson['ok']), 'baker count POST succeeds');
    $saltAfter = $db->prepare('SELECT quantity_on_hand FROM ingredients WHERE id = ?');
    $saltAfter->execute([$saltId]);
    $near(2.5, $saltAfter->fetchColumn(), 'baker count stores 2.5');

    $flourBeforeRecv = $db->prepare('SELECT quantity_on_hand FROM ingredients WHERE id = ?');
    $flourBeforeRecv->execute([$flourId]);
    $flourStart = (float)$flourBeforeRecv->fetchColumn();
    $recvPost = $http(
        $base . '/baker_day.php',
        [
            'csrf_token' => $csrf,
            'action' => 'ingredient_stock_receive',
            'ingredient_id' => (string)$flourId,
            'packs' => '1',
            'stage' => 'inventory',
            'date' => date('Y-m-d'),
        ],
        ['Accept: application/json', 'X-CSRF-TOKEN: ' . $csrf]
    );
    $recvJson = json_decode($recvPost['body'], true);
    $assert($recvPost['status'] === 200 && is_array($recvJson) && !empty($recvJson['ok']), 'baker receive POST succeeds');
    $flourBeforeRecv->execute([$flourId]);
    $near($flourStart + 25, $flourBeforeRecv->fetchColumn(), 'baker receive adds one 25 kg bag');

    $closed = $http($base . '/baker_day.php');
    $assert($closed['status'] === 200, 'baker day still opens with the tab closed');
    $assert(strpos($closed['body'], 'inventory-tab: button') !== false || strpos($closed['body'], 'stage=inventory') !== false, 'closed baker day still shows the Inventario tab button');
    $assert(strpos($closed['body'], 'bakerStockPanel') === false, 'closed baker day does not render the Inventario panel');
    $assert(strpos($day['body'], 'bd-stage-lead') === false || strpos($day['body'], 'bakerStockPanel') !== false, 'open Inventario tab renders the stock panel');
    $mix = $http($base . '/baker_day.php?stage=mix');
    $assert($mix['status'] === 200 && strpos($mix['body'], 'bakerStockPanel') === false, 'Mix stage does not render the Inventario panel');

    $driverCode = (string)$db->query("SELECT login_code FROM users WHERE role_id = {$driverRole} AND is_active = 1 AND login_code IS NOT NULL AND login_code <> '' LIMIT 1")->fetchColumn();
    $driverEmail = $prefix . 'driver@example.test';
    $createdDriverId = 0;
    if ($driverCode === '') {
        $driverCode = $freeCode($db);
        $db->prepare('DELETE FROM users WHERE email = ?')->execute([$driverEmail]);
        $db->prepare('INSERT INTO users (email, password_hash, login_code, display_name, role_id, is_active) VALUES (?, ?, ?, ?, ?, 1)')
            ->execute([$driverEmail, password_hash('x', PASSWORD_DEFAULT), $driverCode, 'Loop14 Driver', $driverRole]);
        $createdDriverId = (int)$db->lastInsertId();
    }
    $assert($driverCode !== '', 'a driver login code exists');
    $cookieDriver = '/tmp/ingredient-stock-driver.txt';
    @unlink($cookieDriver);
    $httpDriver = $httpFactory($cookieDriver);
    $driverLoginPage = $httpDriver($base . '/login.php');
    $driverToken = '';
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $driverLoginPage['body'], $match) === 1) {
        $driverToken = $match[1];
    }
    $driverSigned = $httpDriver($base . '/login.php', ['csrf_token' => $driverToken, 'code' => $driverCode, 'next' => '/driver.php']);
    $assert($driverSigned['status'] === 302, 'driver login redirects');
    $driverDay = $httpDriver($base . '/baker_day.php');
    $assert($driverDay['status'] === 403, 'driver cannot open Baker Day (403)');
    $driverPost = $httpDriver(
        $base . '/baker_day.php',
        [
            'csrf_token' => $driverToken,
            'action' => 'ingredient_stock_count',
            'ingredient_id' => (string)$saltId,
            'quantity' => '9',
        ],
        ['Accept: application/json']
    );
    $assert($driverPost['status'] === 403, 'driver cannot count through Baker Day (403)');
    $saltAfter->execute([$saltId]);
    $near(2.5, $saltAfter->fetchColumn(), 'driver POST does not change salt');

    $adminCode = (string)$db->query("SELECT u.login_code FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.slug = 'administrator' AND u.is_active = 1 AND u.login_code IS NOT NULL AND u.login_code <> '' LIMIT 1")->fetchColumn();
    $assert($adminCode !== '', 'an administrator login code exists');
    $cookieAdmin = '/tmp/ingredient-stock-admin.txt';
    @unlink($cookieAdmin);
    $httpAdmin = $httpFactory($cookieAdmin);
    $adminLoginPage = $httpAdmin($base . '/login.php');
    $adminToken = '';
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $adminLoginPage['body'], $match) === 1) {
        $adminToken = $match[1];
    }
    $adminSigned = $httpAdmin($base . '/login.php', ['csrf_token' => $adminToken, 'code' => $adminCode, 'next' => '/ingredients.php']);
    $assert($adminSigned['status'] === 302, 'administrator login redirects');
    $manage = $httpAdmin($base . '/ingredients.php?view=manage');
    $assert($manage['status'] === 200, 'administrator can open Ingredients manage');
    $adminCsrf = '';
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $manage['body'], $match) === 1) {
        $adminCsrf = $match[1];
    }
    $assert($adminCsrf !== '', 'ingredients page exposes a CSRF token');
    $editName = $prefix . 'salt-edited';
    $editPost = $httpAdmin(
        $base . '/ingredients.php',
        [
            'csrf_token' => $adminCsrf,
            'action' => 'edit_ingredient',
            'id' => (string)$saltId,
            'name' => $editName,
            'unit' => 'kg',
            'quantity_on_hand' => '6.25',
            'reorder_level' => '2',
            'supplier_name' => '',
            'package_size' => '1',
            'unit_cost' => '',
            'item_kind' => 'ingredient',
            'name_es' => 'Sal',
        ]
    );
    $assert($editPost['status'] === 302, 'edit_ingredient redirects after save');
    $saltEdited = $db->prepare('SELECT name, quantity_on_hand, counted_at, counted_by_user_id FROM ingredients WHERE id = ?');
    $saltEdited->execute([$saltId]);
    $saltEditedRow = $saltEdited->fetch(PDO::FETCH_ASSOC);
    $assert(($saltEditedRow['name'] ?? '') === $editName, 'edit_ingredient saves the new name');
    $near(6.25, $saltEditedRow['quantity_on_hand'] ?? -1, 'edit_ingredient stores quantity through the stock writer');
    $assert(!empty($saltEditedRow['counted_at']), 'edit_ingredient stamps counted_at through the stock writer');
    $assert((int)($saltEditedRow['counted_by_user_id'] ?? 0) > 0, 'edit_ingredient stamps who counted');

    proc_terminate($proc);
    proc_close($proc);
}

$db->prepare('DELETE FROM users WHERE id = ?')->execute([$bakerUserId]);
if (!empty($createdDriverId)) {
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$createdDriverId]);
}
$cleanup->execute([$prefix . '%']);
$db->prepare('DELETE FROM ingredient_purchase_notes WHERE ingredient_id = ?')->execute([$oilId]);

echo $fail . " failed\n";
exit($fail === 0 ? 0 : 1);
