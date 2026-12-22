<?php
/**
 * Production plan commit ritual: save is not bake-list truth; commit reaches the baker;
 * post-commit demand drift is loud; re-commit preserves produced_quantity.
 *
 * CLI / local bakerysf_test only. Cleans up the synthetic future date it uses.
 * Does not reset the disposable snapshot.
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
require_once $root . '/includes/auth.php';
require_once $root . '/includes/production_plan.php';
require_once $root . '/includes/daily_run.php';
require_once $root . '/includes/product_inventory.php';
require_once $root . '/includes/operational_timeline.php';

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

$focusWeek = bakery_production_center_resolve_focus('', '2026-08-20', '2026-08-17');
$assert($focusWeek['date'] === '2026-08-20', 'week= operating date opens that delivery day');
$assert($focusWeek['week_start'] === '2026-08-17', 'week start is Monday of the focused day');
$focusDateWins = bakery_production_center_resolve_focus('2026-08-21', '2026-08-17', '2026-08-17');
$assert($focusDateWins['date'] === '2026-08-21', 'date= wins over week=');
$focusToday = bakery_production_center_resolve_focus('', '', '2026-08-20');
$assert($focusToday['date'] === '2026-08-20', 'empty params use today');

$findBake = static function (array $bakeList, int $productId): ?array {
    foreach ($bakeList['items'] as $item) {
        if ((int)$item['product_id'] === $productId) {
            return $item;
        }
    }
    return null;
};

$date = date('Y-m-d', strtotime('+40 days'));
echo "Test date: $date\n";

$customerId = (int)$db->query(
    "SELECT id FROM customers WHERE COALESCE(is_active, 1) = 1 ORDER BY id LIMIT 1"
)->fetchColumn();
$productId = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
if ($customerId <= 0 || $productId <= 0) {
    fwrite(STDERR, "Need at least one customer and product on bakerysf_test\n");
    exit(1);
}

$cleanup = static function (PDO $db, string $date) use ($productId): void {
    if (table_exists($db, 'production_plan_commit_items')) {
        $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date=?')->execute([$date]);
    }
    if (table_exists($db, 'production_plan_commits')) {
        $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date=?')->execute([$date]);
    }
    if (table_exists($db, 'production_plan_items')) {
        $db->prepare('DELETE FROM production_plan_items WHERE delivery_date=?')->execute([$date]);
    }
    if (table_exists($db, 'inventory_movements')) {
        $db->prepare('DELETE FROM inventory_movements WHERE delivery_date=?')->execute([$date]);
    }
    if (table_exists($db, 'product_inventory_days')) {
        $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date=? AND product_id=?')
            ->execute([$date, $productId]);
    }
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE order_date=?)')
        ->execute([$date]);
    if (table_exists($db, 'daily_order_assignments')) {
        $db->prepare('DELETE FROM daily_order_assignments WHERE delivery_date=?')->execute([$date]);
    }
    $db->prepare('DELETE FROM daily_orders WHERE order_date=?')->execute([$date]);
    if (function_exists('bakery_operational_events_ready') && bakery_operational_events_ready($db)) {
        $db->prepare('DELETE FROM operational_events WHERE operational_date=?')->execute([$date]);
    }
};

$cleanup($db, $date);
bakery_production_plan_commits_ensure($db);
$assert(bakery_production_plan_commits_ready($db), 'production_plan_commits table available');
$assert(bakery_production_plan_commit_items_ready($db), 'production_plan_commit_items table available');

$insertOrder = $db->prepare(
    "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)"
);
$insertOrder->execute([$customerId, $date]);
$orderId = (int)$db->lastInsertId();
$assert($orderId > 0, 'dated order created');

$demandQtySeed = 5;
$db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
     VALUES (?, ?, ?, 1.00, ?)'
)->execute([$orderId, $productId, $demandQtySeed, $demandQtySeed * 1.00]);
$db->prepare('UPDATE daily_orders SET total_amount=? WHERE id=?')->execute([$demandQtySeed * 1.00, $orderId]);

$demand = bakery_operating_demand_by_product($db, $date);
$demandQty = (int)($demand['by_product'][$productId] ?? 0);
$assert($demandQty >= $demandQtySeed, 'operating demand includes the dated line');

$planQty = $demandQty + 17;
$savedDraft = bakery_production_plan_save_targets($db, [$date => [$productId => $planQty]], [$productId => true], null);
$assert($savedDraft === 1, 'save_targets writes one draft quantity');
$draftAfterSave = bakery_production_plan_draft_quantities($db, $date);
$assert((int)($draftAfterSave[$productId] ?? 0) === $planQty, 'draft quantity matches the autosave helper');

$casQty = $planQty + 3;
$casSaved = bakery_production_plan_save_target_cas($db, $date, $productId, $casQty, [$productId => true], null, true, $planQty);
$assert((int)$casSaved['planned_quantity'] === $casQty, 'conflict-safe autosave accepts the value the browser read');
$conflictCaught = false;
try {
    bakery_production_plan_save_target_cas($db, $date, $productId, $casQty + 4, [$productId => true], null, true, $planQty);
} catch (RuntimeException $e) {
    $conflictCaught = str_starts_with($e->getMessage(), 'production_plan_conflict:');
}
$assert($conflictCaught, 'stale autosave is rejected instead of overwriting newer work');
$draftAfterConflict = bakery_production_plan_draft_quantities($db, $date);
$assert((int)($draftAfterConflict[$productId] ?? 0) === $casQty, 'stale autosave leaves the newer target intact');
$planQty = $casQty;

$bakeUncommitted = bakery_production_bake_list($db, $date);
$uncommittedItem = $findBake($bakeUncommitted, $productId);
$assert($uncommittedItem !== null, 'uncommitted bake list still shows the demanded product');
$assert((int)$uncommittedItem['demand_quantity'] === $demandQty, 'uncommitted demand is readable');
$assert((int)$uncommittedItem['bake_quantity'] === $demandQty, 'save without commit does not become bake-list truth');
$assert((int)$uncommittedItem['bake_quantity'] !== $planQty, 'saved target is not the uncommitted bake quantity');
$assert(empty($bakeUncommitted['committed']), 'date is not committed after save');

$runUncommitted = bakery_daily_run_build($db, $date);
$planStage = null;
foreach ($runUncommitted['stages'] as $stage) {
    if (($stage['key'] ?? '') === 'production_plan') {
        $planStage = $stage;
        break;
    }
}
$assert(is_array($planStage), 'Commit Production Plan stage present');
$assert(($planStage['ui_state'] ?? '') !== 'complete', 'stage 2 is not complete without commit');
$hasUncommitted = false;
foreach ($runUncommitted['blockers'] as $blocker) {
    if (($blocker['type'] ?? '') === 'production_plan_uncommitted') {
        $hasUncommitted = true;
        break;
    }
}
$assert($hasUncommitted, 'critical production_plan_uncommitted blocker present');
$assert(empty($runUncommitted['operational_complete']), 'day not operationally complete while uncommitted');

$closeFailed = false;
try {
    bakery_daily_run_close_day($db, $date, null, 'premature commit-plan test');
} catch (RuntimeException $e) {
    $closeFailed = true;
}
$assert($closeFailed, 'closeout rejected without plan commit');

bakery_production_plan_commit($db, $date, null);
sleep(1);
$bakeCommitted = bakery_production_bake_list($db, $date);
$committedItem = $findBake($bakeCommitted, $productId);
$assert(!empty($bakeCommitted['committed']), 'date is committed');
$assert($committedItem !== null, 'committed bake list includes the product');
$assert((int)$committedItem['bake_quantity'] === $planQty, 'baker quantity equals committed plan');
$assert((int)$committedItem['demand_quantity'] === $demandQty, 'demand still readable after commit');
$assert((string)$committedItem['source'] === 'committed_plan', 'bake source is committed_plan');

$produceTargets = bakery_production_produce_targets_by_product($db, $date);
$assert(!empty($produceTargets['committed']), 'produce targets mark the date committed');
$assert((int)($produceTargets['by_product'][$productId] ?? 0) === $planQty, 'produce targets use committed bake qty');

$runAfterCommit = bakery_daily_run_build($db, $date);
$produceStageAfterCommit = null;
foreach ($runAfterCommit['stages'] as $stage) {
    if (($stage['key'] ?? '') === 'produce') {
        $produceStageAfterCommit = $stage;
        break;
    }
}
$assert(($produceStageAfterCommit['target_source'] ?? '') === 'committed_plan', 'Daily Run Produce measures against committed bake');

$producedQty = 3;
$producedStmt = $db->prepare(
    'SELECT produced_quantity FROM product_inventory_days WHERE delivery_date=? AND product_id=?'
);
if (bakery_inventory_ready($db)) {
    bakery_inventory_record_production($db, $date, $productId, $producedQty, 'commit-plan test');
    $producedStmt->execute([$date, $productId]);
    $assert((int)$producedStmt->fetchColumn() === $producedQty, 'produced_quantity recorded before drift');
} else {
    $assert(false, 'finished-goods inventory is required to prove produced_quantity is preserved');
}

$newLineQty = $demandQtySeed + 8;
$db->prepare('UPDATE daily_order_items SET quantity=?, line_total=quantity*unit_price WHERE daily_order_id=? AND product_id=?')
    ->execute([$newLineQty, $orderId, $productId]);
bakery_record_operational_event(
    $db,
    BAKERY_OP_DAILY_ORDER_QUANTITY_CHANGED,
    'Test: dated demand changed after plan commit',
    ['operational_date' => $date, 'daily_order_id' => $orderId, 'product_id' => $productId]
);

$demandAfter = bakery_operating_demand_by_product($db, $date);
$demandQtyAfter = (int)($demandAfter['by_product'][$productId] ?? 0);
$assert($demandQtyAfter !== $demandQty, 'dated demand moved after commit');

$bakeAfterDrift = bakery_production_bake_list($db, $date);
$driftItem = $findBake($bakeAfterDrift, $productId);
$assert($driftItem !== null, 'bake list still has the product after demand change');
$assert((int)$driftItem['bake_quantity'] === $planQty, 'bake list stays on committed plan after demand change');
$assert((int)$driftItem['demand_quantity'] === $demandQtyAfter, 'new demand is visible beside committed bake qty');
$assert((int)($bakeAfterDrift['changed_since']['count'] ?? 0) > 0, 'changed_since count is non-zero after demand event');

$runDrift = bakery_daily_run_build($db, $date);
$hasDrift = false;
foreach ($runDrift['blockers'] as $blocker) {
    if (($blocker['type'] ?? '') === 'production_plan_drift') {
        $hasDrift = true;
        break;
    }
}
$cc = bakery_dashboard_command_center($db, $date);
foreach ($cc['exceptions'] as $ex) {
    if (($ex['type'] ?? '') === 'production_plan_drift') {
        $hasDrift = true;
        break;
    }
}
$assert($hasDrift, 'plan-drift exception exists on Daily Run or dashboard');
$driftStage = null;
foreach ($runDrift['stages'] as $stage) {
    if (($stage['key'] ?? '') === 'production_plan') {
        $driftStage = $stage;
        break;
    }
}
$assert(($driftStage['ui_state'] ?? '') !== 'complete', 'stage 2 reopens on post-commit demand drift');

$recommitQty = $planQty + 4;
$db->prepare(
    'UPDATE production_plan_items SET planned_quantity=? WHERE delivery_date=? AND product_id=?'
)->execute([$recommitQty, $date, $productId]);
bakery_production_plan_commit($db, $date, null);

$bakeRecommit = bakery_production_bake_list($db, $date);
$recommitItem = $findBake($bakeRecommit, $productId);
$assert($recommitItem !== null, 'bake list present after re-commit');
$assert((int)$recommitItem['bake_quantity'] === $recommitQty, 'baker quantities update on re-commit');
$producedStmt->execute([$date, $productId]);
$assert((int)$producedStmt->fetchColumn() === $producedQty, 'produced_quantity is not zeroed on re-commit');

$runAfterRecommit = bakery_daily_run_build($db, $date);
$hasDriftAfter = false;
foreach ($runAfterRecommit['blockers'] as $blocker) {
    if (($blocker['type'] ?? '') === 'production_plan_drift') {
        $hasDriftAfter = true;
        break;
    }
}
$assert(!$hasDriftAfter, 're-commit clears plan-drift until demand moves again');

$assert(!in_array('production_center.php', bakery_baker_scripts(), true), 'baker role still cannot open Production Center');
$assert(in_array('production.php', bakery_baker_scripts(), true), 'baker role still opens Daily Production');

// Pack-time truth: portal +12 and a day skip are two listed changes, late is a label,
// and drift count equals the listed changes.
$types = bakery_demand_change_event_types();
$assert(in_array('daily_order_day_skipped', $types, true), 'drift reads day skip events');
$assert(in_array('daily_order_day_unskipped', $types, true), 'drift reads day unskip events');
$assert(in_array('production_cut', $types, true), 'drift reads production cut events');
$assert(in_array('production_assigned', $types, true), 'drift reads production assign events');

$truthDate = date('Y-m-d', strtotime('+41 days'));
$cleanup($db, $truthDate);
require_once $root . '/includes/customer_order_mutations.php';
require_once $root . '/includes/daily_order_skip.php';
require_once $root . '/includes/demand_confirmation.php';

$truthCustomers = $db->query(
    "SELECT id, name FROM customers WHERE COALESCE(is_active, 1) = 1 ORDER BY id LIMIT 2"
)->fetchAll(PDO::FETCH_ASSOC);
$assert(count($truthCustomers) >= 2, 'two fixture stores exist for pack-time truth');
$storeA = $truthCustomers[0];
$storeB = $truthCustomers[1];
$conchaId = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
$conchaName = (string)$db->query('SELECT name FROM products WHERE id = ' . $conchaId)->fetchColumn();

$insertTruthOrder = $db->prepare(
    "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)"
);
$insertTruthItem = $db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
     VALUES (?, ?, ?, 1.00, ?)'
);
$insertTruthOrder->execute([(int)$storeA['id'], $truthDate]);
$orderA = (int)$db->lastInsertId();
$insertTruthItem->execute([$orderA, $conchaId, 10, 10]);
$insertTruthOrder->execute([(int)$storeB['id'], $truthDate]);
$orderB = (int)$db->lastInsertId();
$insertTruthItem->execute([$orderB, $conchaId, 8, 8]);

bakery_production_plan_save_targets($db, [$truthDate => [$conchaId => 18]], [$conchaId => true], null);
bakery_production_plan_commit($db, $truthDate, null);
sleep(1);

$customerARow = $db->prepare('SELECT * FROM customers WHERE id = ?');
$customerARow->execute([(int)$storeA['id']]);
$customerA = $customerARow->fetch(PDO::FETCH_ASSOC);
bakery_customer_save_daily_line($db, $customerA, $truthDate, $conchaId, 22);

$staff = ['id' => 1, 'role_slug' => 'administrator'];
bakery_daily_order_skip($db, $orderB, $truthDate, $staff);

$lateDay = date('Y-m-d', strtotime($truthDate . ' -1 day')) . ' 09:15:00';
$db->prepare(
    "UPDATE operational_events SET occurred_at = ? WHERE operational_date = ? AND event_type = 'portal_daily_changed'"
)->execute([$lateDay, $truthDate]);

$sheet = bakery_pack_sheet_changes($db, $truthDate);
$assert((int)$sheet['count'] === 2, 'portal edit and skip list as two changes');
$assert((int)$sheet['count'] === count($sheet['changes']), 'drift count equals the number of listed changes');
$deltas = [];
foreach ($sheet['changes'] as $change) {
    $deltas[] = (int)$change['pieces_delta'];
}
sort($deltas);
$assert($deltas === [-8, 12], 'listed changes keep the +12 and -8 signs');
$lateTagged = 0;
foreach ($sheet['changes'] as $change) {
    if (!empty($change['late']) && (int)$change['pieces_delta'] === 12) {
        $lateTagged++;
    }
}
$assert($lateTagged === 1, 'a change on the day before delivery is tagged late');
$assert((int)$sheet['late_count'] === 1, 'late count is 1 when only the portal edit is late');
$bakeTruth = bakery_production_bake_list($db, $truthDate);
$assert((int)($bakeTruth['changed_since']['count'] ?? 0) === 2, 'bake list drift count equals the two listed changes');
$assert($conchaName !== '', 'fixture product has a name for the change list');

$cleanup($db, $truthDate);

// Staff skip, staff unskip, then a later portal skip must not reuse the old snapshot.
$portalDate = date('Y-m-d', strtotime('+44 days'));
$cleanup($db, $portalDate);
$insertTruthOrder->execute([(int)$storeA['id'], $portalDate]);
$portalOrder = (int)$db->lastInsertId();
$insertTruthItem->execute([$portalOrder, $conchaId, 10, 10]);
bakery_production_plan_save_targets($db, [$portalDate => [$conchaId => 10]], [$conchaId => true], null);
bakery_production_plan_commit($db, $portalDate, null);
sleep(1);
bakery_daily_order_skip($db, $portalOrder, $portalDate, $staff);
bakery_daily_order_undo_skip($db, $portalOrder, $portalDate, $staff);
$portalCustomer = $customerA;
bakery_customer_skip_delivery($db, $portalCustomer, $portalDate, 'portal skip after staff undo');
$portalSheet = bakery_pack_sheet_changes($db, $portalDate);
$portalSkipDelta = null;
$unskipDelta = null;
foreach ($portalSheet['changes'] as $change) {
    if (($change['event_type'] ?? '') === 'portal_delivery_skipped') {
        $portalSkipDelta = (int)$change['pieces_delta'];
    }
    if (($change['event_type'] ?? '') === 'daily_order_day_unskipped') {
        $unskipDelta = (int)$change['pieces_delta'];
    }
}
$assert($unskipDelta === 10, 'staff unskip lists the +10 pieces restored from the skip snapshot');
$assert($portalSkipDelta === 0, 'a later portal skip lists 0 pieces, not the old staff snapshot');
$cleanup($db, $portalDate);
if (table_exists($db, 'customer_delivery_skips')) {
    $db->prepare('DELETE FROM customer_delivery_skips WHERE customer_id = ? AND skip_date = ?')
        ->execute([(int)$storeA['id'], $portalDate]);
}

// Production cut across two stores: listed deltas add up to -cut_units, summary not counted again.
$cutDate = date('Y-m-d', strtotime('+45 days'));
$cleanup($db, $cutDate);
require_once $root . '/includes/production_assign.php';
$insertTruthOrder->execute([(int)$storeA['id'], $cutDate]);
$cutOrderA = (int)$db->lastInsertId();
$insertTruthItem->execute([$cutOrderA, $conchaId, 10, 10]);
$insertTruthOrder->execute([(int)$storeB['id'], $cutDate]);
$cutOrderB = (int)$db->lastInsertId();
$insertTruthItem->execute([$cutOrderB, $conchaId, 8, 8]);
bakery_production_plan_save_targets($db, [$cutDate => [$conchaId => 18]], [$conchaId => true], null);
bakery_production_plan_commit($db, $cutDate, null);
sleep(1);
$cutResult = bakery_production_cut_apply($db, $cutDate, $conchaId, [
    ['customer_id' => (int)$storeA['id'], 'quantity' => 7],
    ['customer_id' => (int)$storeB['id'], 'quantity' => 5],
], null);
$cutSheet = bakery_pack_sheet_changes($db, $cutDate);
$cutDeltaSum = 0;
$cutSummaryRows = 0;
foreach ($cutSheet['changes'] as $change) {
    $cutDeltaSum += (int)$change['pieces_delta'];
    if (($change['event_type'] ?? '') === 'production_cut') {
        $cutSummaryRows++;
    }
}
$assert((int)$cutResult['cut_units'] === 6, 'cut across two stores removes 6 pieces');
$assert($cutDeltaSum === -6, 'listed cut deltas add up to -6');
$assert($cutSummaryRows === 0, 'production_cut summary row is not counted again');
$assert((int)$cutSheet['count'] === count($cutSheet['changes']), 'cut drift count equals the listed changes');
$cleanup($db, $cutDate);

// Re-commit diff helper: bakers see what changed between the previous commit
// and the live one. Table-missing degradation is asserted as a source
// contract because bakerysf_test installs the real commit tables.
$diffSource = (string)file_get_contents($root . '/includes/production_plan.php');
$assert(strpos($diffSource, 'function bakery_production_commit_diff(PDO $db, string $date)') !== false, 'commit diff helper exists with the canonical signature');
$assert(strpos($diffSource, "if (!bakery_production_plan_commits_ready(\$db) || !bakery_production_plan_commit_items_ready(\$db))") !== false, 'commit diff returns empty when commit tables are missing');
$assert(strpos($diffSource, '!bakery_operational_events_ready($db)') !== false, 'commit diff returns empty when operational_events is missing');

// Baker UX contract: bakers live in the committed plan on their own sheet.
// The committed bake target sits beside Left/Made only after commit, the
// fresh-commit stamp names when the manager set the numbers, and an
// uncommitted date says so plainly instead of a vague manager note.
$productionSource = (string)file_get_contents($root . '/production.php');
$assert(strpos($productionSource, "'production.bake_target'") !== false, 'baker qty grid renders the committed bake target label');
$assert(
    preg_match('/if \(\$planCommitted\):\s*\?>\s*<div class="bp-qty-target">/', $productionSource) === 1,
    'bake target cell renders only when the date is committed'
);
$assert(strpos($productionSource, 'bp-qty-grid--baker-committed') !== false, 'committed baker grid switches to the three-cell layout');
$assert(strpos($productionSource, "bakery_t('production.baker_committed_stamp'") !== false, 'baker focus strip stamps when the manager set the numbers');
$assert(strpos($productionSource, "'production.baker_uncommitted_summary'") !== false, 'uncommitted dates say so on the sheet summary');
$assert(strpos($productionSource, 'baker_plan_note') === false, 'retired vague plan-note key is gone from the page');

$langEn = require $root . '/lang/en.php';
$langEs = require $root . '/lang/es.php';
foreach (['production.bake_target', 'production.baker_committed_stamp', 'production.baker_uncommitted_summary'] as $i18nKey) {
    $assert(isset($langEn[$i18nKey], $langEs[$i18nKey]), "i18n key present in both languages: $i18nKey");
}
$assert(
    !isset($langEn['production.baker_plan_note'], $langEs['production.baker_plan_note']),
    'retired plan-note key removed from both languages'
);


$dateB = date('Y-m-d', strtotime('+41 days'));
echo "Diff test date: $dateB\n";
$cleanup($db, $dateB);
bakery_production_plan_commits_ensure($db);

$diffProductIds = array_map('intval', $db->query('SELECT id FROM products ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
$diffProductA = $diffProductIds[0] ?? 0;
$diffProductB = $diffProductIds[1] ?? 0;
$assert($diffProductA > 0, 'diff fixture has at least one product');

$assert(bakery_production_commit_diff($db, $dateB) === [], 'zero commits yield an empty re-commit diff');

bakery_production_plan_save_targets(
    $db,
    [$dateB => [$diffProductA => 100]],
    array_fill_keys($diffProductIds, true),
    null
);
bakery_production_plan_commit($db, $dateB, null);
$assert(bakery_production_commit_diff($db, $dateB) === [], 'a single commit yields an empty re-commit diff');

$secondDraft = [$diffProductA => 80];
if ($diffProductB > 0) {
    $secondDraft[$diffProductB] = 30;
}
bakery_production_plan_save_targets($db, [$dateB => $secondDraft], array_fill_keys($diffProductIds, true), null);
bakery_production_plan_commit($db, $dateB, null);

$commitDiff = bakery_production_commit_diff($db, $dateB);
$diffByProduct = [];
foreach ($commitDiff as $diffRow) {
    $diffByProduct[(int)$diffRow['product_id']] = $diffRow;
}
$assert(isset($diffByProduct[$diffProductA]), 're-commit diff reports the changed product');
$assert((int)$diffByProduct[$diffProductA]['previous_quantity'] === 100, 're-commit diff carries the previous quantity');
$assert((int)$diffByProduct[$diffProductA]['new_quantity'] === 80, 're-commit diff carries the new quantity');
if ($diffProductB > 0) {
    $assert(isset($diffByProduct[$diffProductB]), 'product appearing only in the newer commit is reported sanely');
    $assert((int)$diffByProduct[$diffProductB]['previous_quantity'] === 0, 'newer-only product diffs from zero');
    $assert((int)$diffByProduct[$diffProductB]['new_quantity'] === 30, 'newer-only product shows its committed quantity');
    $assert(trim((string)$diffByProduct[$diffProductB]['product_name']) !== '', 'diff rows carry a product name');
}

if ($diffProductB > 0) {
    $db->prepare('DELETE FROM production_plan_items WHERE delivery_date=? AND product_id=?')
        ->execute([$dateB, $diffProductB]);
    bakery_production_plan_commit($db, $dateB, null);
    $commitDiffAfterRemoval = bakery_production_commit_diff($db, $dateB);
    $removalRow = null;
    foreach ($commitDiffAfterRemoval as $diffRow) {
        if ((int)$diffRow['product_id'] === $diffProductB) {
            $removalRow = $diffRow;
            break;
        }
    }
    $assert($removalRow !== null, 'product removed on re-commit is reported');
    $assert($removalRow !== null && (int)$removalRow['new_quantity'] === 0, 'removed product diffs down to zero');
}

// Working-plan 1-click commit + customer order change summary + sync-to-demand:
$dateC = date('Y-m-d', strtotime('+42 days'));
$cleanup($db, $dateC);
if ($diffProductB > 0) {
    $db->prepare(
        "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 25)"
    )->execute([$customerId, $dateC]);
    $orderIdC = (int)$db->lastInsertId();
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 15, 1.00, 15.00), (?, ?, 10, 1.00, 10.00)'
    )->execute([$orderIdC, $diffProductA, $orderIdC, $diffProductB]);

    // Customize ONLY product A (to 22), leaving product B unsaved (defaults to demand >= 10):
    bakery_production_plan_save_targets($db, [$dateC => [$diffProductA => 22]], [$diffProductA => true], null);
    $commitWorking = bakery_production_plan_commit_working($db, $dateC, null);
    $committedC = bakery_production_plan_committed_quantities($db, $dateC);
    $assert((int)($committedC[$diffProductA] ?? 0) === 22, 'commit_working preserves customized target on product A');
    $assert((int)($committedC[$diffProductB] ?? 0) >= 10, 'commit_working materializes unedited demanded product B instead of zeroing it');

    // Sync to customer orders + re-commit:
    $syncedC = bakery_production_plan_sync_to_demand($db, $dateC, null, true);
    $committedAfterSync = bakery_production_plan_committed_quantities($db, $dateC);
    $demandMapC = bakery_operating_demand_by_product($db, $dateC)['by_product'];
    $assert(!empty($syncedC['committed']), 'sync_to_demand commits when commitAfter=true');
    $assert((int)($committedAfterSync[$diffProductA] ?? 0) === (int)($demandMapC[$diffProductA] ?? -1), 'sync_to_demand aligns product A back to operating demand');

    // Record partial output below customer orders and verify output_short_products detection:
    if (bakery_inventory_ready($db)) {
        $shortMade = max(1, (int)($demandMapC[$diffProductA] ?? 15) - 3);
        bakery_inventory_record_production($db, $dateC, $diffProductA, $shortMade, 'short bake test', 0);
        $orderSummaryC = bakery_production_order_changes_summary($db, $dateC, [$diffProductA, $diffProductB]);
        $foundOutputShort = false;
        foreach ($orderSummaryC['output']['output_short_products'] ?? [] as $oshRow) {
            if ((int)$oshRow['product_id'] === $diffProductA) {
                $foundOutputShort = ((int)$oshRow['short_qty'] === 3);
                break;
            }
        }
        $assert($foundOutputShort, 'order_changes_summary flags product whose confirmed output is short of customer orders');
        $db->prepare('DELETE FROM inventory_movements WHERE delivery_date=?')->execute([$dateC]);
        $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date=?')->execute([$dateC]);
    }
}

$cleanup($db, $dateC);
$cleanup($db, $dateB);
$cleanup($db, $date);

require_once $root . '/includes/production_cadence.php';
$commitSource = (string)file_get_contents($root . '/includes/production_plan.php');
$assert(strpos($commitSource, 'ahead_quantity') !== false, 'bake list can carry ahead_quantity');
$assert(strpos($commitSource, 'INSERT INTO production_plan_commit_items (delivery_date, product_id, committed_quantity)') !== false, 'commit still stores only the committed quantity');

$aheadBake = '2027-03-01';
$aheadWindow = bakery_production_make_ahead_window(2, '2027-03-02');
$aheadCover = $aheadWindow['cover_dates'] ?? [];
$assert($aheadBake === '2027-03-01' && $aheadCover === ['2027-03-02', '2027-03-03', '2027-03-04'], 'Monday 2027-03-01 bakes Tuesday through Thursday');
$assert(($aheadWindow['bake_date'] ?? '') === $aheadBake, 'commit suite found a make-ahead bake day');

$aheadCleanup = static function (PDO $db, array $dates, int $productId) use ($customerId): void {
    foreach ($dates as $coverDate) {
        if (table_exists($db, 'production_plan_commit_items')) {
            $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date=?')->execute([$coverDate]);
        }
        if (table_exists($db, 'production_plan_commits')) {
            $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date=?')->execute([$coverDate]);
        }
        if (table_exists($db, 'production_plan_items')) {
            $db->prepare('DELETE FROM production_plan_items WHERE delivery_date=?')->execute([$coverDate]);
        }
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE order_date=? AND customer_id=?)')->execute([$coverDate, $customerId]);
        $db->prepare('DELETE FROM daily_orders WHERE order_date=? AND customer_id=?')->execute([$coverDate, $customerId]);
    }
    if (column_exists($db, 'products', 'make_ahead_days')) {
        $db->prepare('UPDATE products SET make_ahead_days = 0 WHERE id = ?')->execute([$productId]);
        bakery_production_make_ahead_forget();
    }
};

if (!column_exists($db, 'products', 'make_ahead_days')) {
    $beforeColumn = bakery_production_bake_list($db, $aheadCover[0]);
    $assert(is_array($beforeColumn['items']), 'bake list works before make_ahead_days exists');
    $db->exec((string)file_get_contents($root . '/database/schema/131_product_make_ahead.sql'));
    bakery_forget_column_exists('products', 'make_ahead_days');
}

try {
    $aheadCleanup($db, $aheadCover, $productId);
    $plainBefore = bakery_production_bake_list($db, $aheadCover[0]);
    $plainItem = $findBake($plainBefore, $productId);

    foreach ($aheadCover as $index => $coverDate) {
        $qty = 10 + $index;
        $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', ?)")
            ->execute([$customerId, $coverDate, $qty]);
        $oid = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 1.00, ?)')
            ->execute([$oid, $productId, $qty, $qty]);
    }

    $db->prepare('UPDATE products SET make_ahead_days = 2 WHERE id = ?')->execute([$productId]);
    bakery_production_make_ahead_forget();
    $pooledList = bakery_production_bake_list($db, $aheadCover[0]);
    $pooledItem = $findBake($pooledList, $productId);
    $assert($pooledItem !== null, 'make-ahead product appears on the first covered day');
    $assert((int)($pooledItem['ahead_quantity'] ?? 0) === 10 + 11 + 12, 'N = 2 pools three dated quantities: 10 + 11 + 12');
    $assert((int)($pooledItem['bake_quantity'] ?? 0) === 33, 'uncommitted bake quantity is the pooled 33');
    $assert((int)($pooledItem['demand_quantity'] ?? 0) === (int)(bakery_operating_demand_by_product($db, $aheadCover[0])['by_product'][$productId] ?? -1), 'demand_quantity stays the single delivery day');

    $laterItem = $findBake(bakery_production_bake_list($db, $aheadCover[1]), $productId);
    $assert($laterItem !== null && (int)$laterItem['bake_quantity'] === 0, 'the next covered day does not bake the product again');
    $assert((string)($laterItem['made_on'] ?? '') === $aheadBake, 'the next covered day records the bake day');

    bakery_production_plan_commit_working($db, $aheadCover[0], null);
    $workingFirst = bakery_production_plan_committed_quantities($db, $aheadCover[0]);
    $assert((int)($workingFirst[$productId] ?? -1) === 33, 'commit_working on the first covered day saves the pooled 33');
    bakery_production_plan_commit_working($db, $aheadCover[1], null);
    $workingLater = bakery_production_plan_committed_quantities($db, $aheadCover[1]);
    $assert((int)($workingLater[$productId] ?? -1) === 0, 'commit_working on the next covered day saves 0');
    bakery_production_plan_sync_to_demand($db, $aheadCover[2], null, true);
    $workingLast = bakery_production_plan_committed_quantities($db, $aheadCover[2]);
    $assert((int)($workingLast[$productId] ?? -1) === 0, 'sync_to_demand on the last covered day saves 0');

    $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date=?')->execute([$aheadCover[0]]);
    $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date=?')->execute([$aheadCover[0]]);
    $db->prepare('DELETE FROM production_plan_items WHERE delivery_date=?')->execute([$aheadCover[0]]);
    bakery_production_plan_save_targets($db, [$aheadCover[0] => [$productId => 10]], [$productId => true], null);
    bakery_production_plan_commit($db, $aheadCover[0], null);
    $mismatchItem = $findBake(bakery_production_bake_list($db, $aheadCover[0]), $productId);
    $assert(!empty($mismatchItem['make_ahead_mismatch']), 'a date published at 10 before make-ahead is flagged');

    bakery_production_plan_save_targets($db, [$aheadCover[0] => [$productId => 33]], [$productId => true], null);
    bakery_production_plan_commit($db, $aheadCover[0], null);
    $committedAhead = $findBake(bakery_production_bake_list($db, $aheadCover[0]), $productId);
    $assert((int)($committedAhead['bake_quantity'] ?? 0) === 33, 'commit stores the bake quantity the manager saved');
    $assert((int)($committedAhead['ahead_quantity'] ?? 0) === 33, 'committed bake list still carries ahead_quantity');
    $stored = bakery_production_plan_committed_quantities($db, $aheadCover[0]);
    $assert((int)($stored[$productId] ?? 0) === 33, 'commit snapshot stores the quantity, not a separate ahead column');

    $db->prepare('UPDATE products SET make_ahead_days = 0 WHERE id = ?')->execute([$productId]);
    bakery_production_make_ahead_forget();
    $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date=?')->execute([$aheadCover[0]]);
    $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date=?')->execute([$aheadCover[0]]);
    $db->prepare('DELETE FROM production_plan_items WHERE delivery_date=?')->execute([$aheadCover[0]]);
    $plainAfter = $findBake(bakery_production_bake_list($db, $aheadCover[0]), $productId);
    $assert($plainAfter !== null && (int)$plainAfter['bake_quantity'] === (int)$plainAfter['demand_quantity'], 'N = 0 returns to one delivery day of demand');
    $assert(!isset($plainAfter['ahead_quantity']), 'N = 0 rows do not carry ahead_quantity');
    unset($plainBefore, $plainItem);
} finally {
    $aheadCleanup($db, $aheadCover, $productId);
}

echo "\nPassed: $pass\nFailed: $fail\n";
exit($fail > 0 ? 1 : 0);
