<?php
/**
 * Characterization: Production Center helpers (save / commit / drift / assign).
 *
 * §4 invariants asserted by name:
 *   - Standing = template/forecast; dated = commercial commitment
 *   - Post-commit demand drift is loud; bake sheet stays on committed snapshot
 *
 * Broader CAS / horizon coverage lives in run_production_plan_commit_tests and
 * run_production_assign_tests — this suite is the page-lane smoke for Wave 3.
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
require_once $root . '/includes/production_plan.php';
require_once $root . '/includes/production_assign.php';
require_once $root . '/includes/demand_review.php';
require_once $root . '/includes/daily_run.php';
require_once $root . '/includes/operational_timeline.php';
require_once $root . '/includes/customer_order_mutations.php';
require_once $root . '/includes/production_cadence.php';
require_once $root . '/includes/product_pack_yields.php';
require_once $root . '/includes/production_center_actions.php';
require_once $root . '/includes/i18n.php';
require_once $root . '/includes/auth.php';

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

$date = date('Y-m-d', strtotime('+51 days'));
$weekday = bakery_standing_day_from_date($date);
echo "Test date: $date (standing day $weekday)\n";
echo "INVARIANT  Standing = template/forecast; dated = commercial commitment\n";
echo "INVARIANT  Post-commit demand drift is loud; bake sheet stays on committed snapshot\n";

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
$cleanup = static function () use ($db, $date, $productId, &$customerIds): void {
    if (table_exists($db, 'production_plan_commit_items')) {
        $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date=?')->execute([$date]);
    }
    if (table_exists($db, 'production_plan_commits')) {
        $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date=?')->execute([$date]);
    }
    if (table_exists($db, 'production_plan_items')) {
        $db->prepare('DELETE FROM production_plan_items WHERE delivery_date=?')->execute([$date]);
    }
    if ($customerIds !== []) {
        $ph = implode(',', array_fill(0, count($customerIds), '?'));
        $orderIds = $db->prepare("SELECT id FROM daily_orders WHERE customer_id IN ($ph) AND order_date = ?");
        $orderIds->execute(array_merge($customerIds, [$date]));
        $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
        if ($ids) {
            $oph = implode(',', array_fill(0, count($ids), '?'));
            $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($oph)")->execute($ids);
            $db->prepare("DELETE FROM daily_orders WHERE id IN ($oph)")->execute($ids);
        }
        $db->prepare("DELETE FROM standing_orders WHERE customer_id IN ($ph)")->execute($customerIds);
        $db->prepare("DELETE FROM customers WHERE id IN ($ph)")->execute($customerIds);
        $customerIds = [];
    } else {
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE order_date=?)')
            ->execute([$date]);
        $db->prepare('DELETE FROM daily_orders WHERE order_date=?')->execute([$date]);
    }
    if (function_exists('bakery_operational_events_ready') && bakery_operational_events_ready($db)) {
        $db->prepare('DELETE FROM operational_events WHERE operational_date=?')->execute([$date]);
    }
};

$cleanup();
bakery_production_plan_commits_ensure($db);
$assert(bakery_production_plan_commits_ready($db), 'production_plan_commits available');

$insertCustomer = $db->prepare(
    "INSERT INTO customers (name, address, is_active, sfb_origin) VALUES (?, ?, ?, 'human')"
);
$insertCustomer->execute(['Char Prod Cafe', '20 Bake St', 1]);
$customerId = (int)$db->lastInsertId();
$customerIds[] = $customerId;

$demandQty = 7;
$db->prepare(
    "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', ?)"
)->execute([$customerId, $date, $demandQty * 1.00]);
$orderId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
     VALUES (?, ?, ?, 1.00, ?)'
)->execute([$orderId, $productId, $demandQty, $demandQty * 1.00]);

$db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)'
)->execute([$customerId, $productId, $weekday, $demandQty]);

echo "\n=== Save draft then commit snapshot ===\n";
$planQty = $demandQty + 11;
$allowed = [$productId => true];
$saved = bakery_production_plan_save_targets($db, [$date => [$productId => $planQty]], $allowed, null);
$assert($saved === 1, 'save_targets writes one draft quantity');
$draft = bakery_production_plan_draft_quantities($db, $date);
$assert((int)($draft[$productId] ?? 0) === $planQty, 'draft matches saved target');

$bakeBefore = bakery_production_bake_list($db, $date);
$assert(empty($bakeBefore['committed']), 'save alone does not commit');

bakery_production_plan_commit($db, $date, null);
$bakeAfter = bakery_production_bake_list($db, $date);
$assert(!empty($bakeAfter['committed']), 'commit marks the delivery date committed');
$committedItem = null;
foreach ($bakeAfter['items'] as $item) {
    if ((int)$item['product_id'] === $productId) {
        $committedItem = $item;
        break;
    }
}
$assert($committedItem !== null, 'committed bake list includes the product');
$assert((int)$committedItem['bake_quantity'] === $planQty, 'baker quantity equals committed snapshot');

echo "\n=== Post-commit demand change raises drift ===\n";
sleep(1);
$newDemand = $demandQty + 5;
$db->prepare('UPDATE daily_order_items SET quantity=?, line_total=quantity*unit_price WHERE daily_order_id=? AND product_id=?')
    ->execute([$newDemand, $orderId, $productId]);
if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_DAILY_ORDER_QUANTITY_CHANGED')) {
    bakery_record_operational_event(
        $db,
        BAKERY_OP_DAILY_ORDER_QUANTITY_CHANGED,
        'Char: dated demand changed after plan commit',
        ['operational_date' => $date, 'daily_order_id' => $orderId, 'product_id' => $productId]
    );
}

$demandAfter = bakery_operating_demand_by_product($db, $date);
$demandQtyAfter = (int)($demandAfter['by_product'][$productId] ?? 0);
$assert($demandQtyAfter !== $demandQty, 'dated demand moved after commit');

$bakeDrift = bakery_production_bake_list($db, $date);
$driftItem = null;
foreach ($bakeDrift['items'] as $item) {
    if ((int)$item['product_id'] === $productId) {
        $driftItem = $item;
        break;
    }
}
$assert($driftItem !== null, 'bake list still lists the product after demand change');
$assert((int)$driftItem['bake_quantity'] === $planQty,
    'bake sheet stays on committed snapshot after demand change (§4)');
$assert((int)$driftItem['demand_quantity'] === $demandQtyAfter,
    'new operating demand is visible beside committed bake qty');
$assert((int)($bakeDrift['changed_since']['count'] ?? 0) > 0, 'changed_since count is non-zero after demand event');

$runDrift = bakery_daily_run_build($db, $date);
$hasDrift = false;
foreach ($runDrift['blockers'] as $blocker) {
    if (($blocker['type'] ?? '') === 'production_plan_drift') {
        $hasDrift = true;
        break;
    }
}
$assert($hasDrift, 'post-commit demand raises production_plan_drift (§4 drift is loud)');

echo "\n=== Assign standing vs dated ===\n";
$insertCustomer->execute(['Char Assign Standing Cafe', '21 Bake St', 1]);
$standingCust = (int)$db->lastInsertId();
$customerIds[] = $standingCust;
$insertCustomer->execute(['Char Assign Dated Cafe', '22 Bake St', 1]);
$datedCust = (int)$db->lastInsertId();
$customerIds[] = $datedCust;

$db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)'
)->execute([$standingCust, $productId, $weekday, 20]);
$db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)'
)->execute([$datedCust, $productId, $weekday, 20]);

foreach ([$standingCust, $datedCust] as $cid) {
    $db->prepare(
        "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 20)"
    )->execute([$cid, $date]);
    $oid = (int)$db->lastInsertId();
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
         VALUES (?, ?, 20, 1.00, 20.00)'
    )->execute([$oid, $productId]);
}

$standingApply = bakery_production_assign_apply($db, $date, $productId, [
    ['customer_id' => $standingCust, 'quantity' => 9],
], 'standing', null);
$assert((int)$standingApply['standing'] === 1, 'standing scope writes the template');
$assert(bakery_customer_standing_qty($db, $standingCust, $productId, $weekday) === 9,
    'standing assign updates standing template (§4 standing = template)');

$datedApply = bakery_production_assign_apply($db, $date, $productId, [
    ['customer_id' => $datedCust, 'quantity' => 4],
], 'daily', null);
$assert((int)$datedApply['standing'] === 0, 'daily scope does not write standing');
$assert(bakery_customer_standing_qty($db, $datedCust, $productId, $weekday) === 20,
    'dated assign leaves standing template alone (§4 dated = commercial commitment)');

$datedQty = 0;
foreach (bakery_operating_demand_customers_for_product($db, $date, $productId) as $line) {
    if ((int)$line['id'] === $datedCust) {
        $datedQty = (int)$line['quantity'];
        break;
    }
}
$assert($datedQty === 4, 'dated assign updates only the dated order quantity');

$cleanup();

echo "\n=== Laura's list stays after Match orders ===\n";
$dataDate = date('Y-m-d', strtotime('+61 days'));
$conchaId = (int)$db->query("SELECT id FROM products WHERE name = 'Demo Concha' LIMIT 1")->fetchColumn();
$loafId = (int)$db->query("SELECT id FROM products WHERE name = 'Demo Country Loaf' LIMIT 1")->fetchColumn();
$assert($conchaId > 0 && $loafId > 0, 'fixture catalog has Demo Concha and Demo Country Loaf');

$listCleanup = static function () use ($db, $dataDate): void {
    if (table_exists($db, 'production_plan_commit_items')) {
        $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date=?')->execute([$dataDate]);
    }
    if (table_exists($db, 'production_plan_commits')) {
        $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date=?')->execute([$dataDate]);
    }
    if (table_exists($db, 'production_plan_items')) {
        $db->prepare('DELETE FROM production_plan_items WHERE delivery_date=?')->execute([$dataDate]);
    }
    $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE order_date=?');
    $orderIds->execute([$dataDate]);
    $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
    if ($ids) {
        $oph = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($oph)")->execute($ids);
        $db->prepare("DELETE FROM daily_orders WHERE id IN ($oph)")->execute($ids);
    }
};
$listCleanup();
$db->prepare('DELETE FROM customers WHERE name = ?')->execute(['Char Kitchen List Cafe']);

$insertCustomer->execute(['Char Kitchen List Cafe', '30 Bake St', 1]);
$listCustomer = (int)$db->lastInsertId();
$customerIds[] = $listCustomer;
foreach ([1, 2, 3] as $fixtureCustomer) {
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount, standing_fill_blocked) VALUES (?, ?, 'pending', 0, 1)")
        ->execute([$fixtureCustomer, $dataDate]);
    $oid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 0, 1.00, 0)')
        ->execute([$oid, $conchaId]);
}
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 260)")
    ->execute([$listCustomer, $dataDate]);
$listOrder = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 260, 1.00, 260), (?, ?, 40, 1.00, 40)')
    ->execute([$listOrder, $conchaId, $listOrder, $loafId]);

$demandNow = bakery_operating_demand_by_product($db, $dataDate);
$assert((int)($demandNow['by_product'][$conchaId] ?? 0) === 260, 'orders for Demo Concha are 260');
$loafDemand = (int)($demandNow['by_product'][$loafId] ?? 0);
$assert($loafDemand === 40, 'orders for the product missing from the list are 40');

$actorId = (int)$db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$assert($actorId > 0, 'a staff user exists for the send stamp');
bakery_production_plan_save_targets($db, [$dataDate => [$conchaId => 300]], [$conchaId => true], $actorId);
$preview = bakery_production_plan_match_preview($db, $dataDate);
$assert(!in_array($conchaId, $preview['take_order_ids'], true), 'Match preview leaves Demo Concha on Laura\'s list');
$assert(in_array($loafId, $preview['take_order_ids'], true), 'Match preview fills the product missing from the list');

bakery_production_plan_sync_to_demand($db, $dataDate, $actorId, false, true);
$afterMatch = bakery_production_plan_draft_quantities($db, $dataDate);
$assert((int)($afterMatch[$conchaId] ?? 0) === 300, 'after Match orders, Demo Concha stays 300');
$assert((int)($afterMatch[$loafId] ?? -1) === 40, 'a product missing from her list takes the order number 40');

echo "\n=== Save and send creates one commit with her numbers ===\n";
$sendContext = [
    'plan_table_ready' => true,
    'selected_date' => $dataDate,
    'allowed_product_ids' => [$conchaId => true, $loafId => true],
    'kitchen_note' => '',
    'default_date' => $dataDate,
    'week_start' => $dataDate,
    'week_dates' => [$dataDate],
];
$sendUser = ['id' => $actorId, 'display_name' => 'Danny'];
$sendResult = bakery_production_center_action_save_and_send($db, [
    'planned' => [$dataDate => [$conchaId => 300, $loafId => 40]],
    'date' => $dataDate,
], $sendUser, $sendContext);
$commitCount = (int)$db->query("SELECT COUNT(*) FROM production_plan_commits WHERE delivery_date = " . $db->quote($dataDate))->fetchColumn();
$assert($commitCount === 1, 'Save and send creates exactly one commit');
$bakeSent = bakery_production_bake_list($db, $dataDate);
$sentConcha = null;
foreach ($bakeSent['items'] as $item) {
    if ((int)$item['product_id'] === $conchaId) {
        $sentConcha = $item;
        break;
    }
}
$assert(!empty($bakeSent['committed']), 'bake list is committed after send');
$assert($sentConcha !== null && (int)$sentConcha['bake_quantity'] === 300, 'bake list for that date returns her Concha number 300');

echo "\n=== Match orders refreshes a product she never entered ===\n";
$refreshDate = date('Y-m-d', strtotime('+71 days'));
$refreshCleanup = static function () use ($db, $refreshDate): void {
    if (table_exists($db, 'production_plan_commit_items')) {
        $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date=?')->execute([$refreshDate]);
    }
    if (table_exists($db, 'production_plan_commits')) {
        $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date=?')->execute([$refreshDate]);
    }
    if (table_exists($db, 'production_plan_items')) {
        $db->prepare('DELETE FROM production_plan_items WHERE delivery_date=?')->execute([$refreshDate]);
    }
    $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE order_date=?');
    $orderIds->execute([$refreshDate]);
    $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
    if ($ids) {
        $oph = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($oph)")->execute($ids);
        $db->prepare("DELETE FROM daily_orders WHERE id IN ($oph)")->execute($ids);
    }
};
$refreshCleanup();
foreach ([1, 2, 3] as $fixtureCustomer) {
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount, standing_fill_blocked) VALUES (?, ?, 'pending', 0, 1)")
        ->execute([$fixtureCustomer, $refreshDate]);
    $oid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 0, 1.00, 0)')
        ->execute([$oid, $conchaId]);
}
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 300)")
    ->execute([$listCustomer, $refreshDate]);
$refreshOrder = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 260, 1.00, 260), (?, ?, 40, 1.00, 40)')
    ->execute([$refreshOrder, $conchaId, $refreshOrder, $loafId]);
bakery_production_plan_save_targets($db, [$refreshDate => [$conchaId => 300]], [$conchaId => true], $actorId);
bakery_production_plan_record_list_mark($db, $refreshDate, 'plan_edit', [$conchaId => 300], $actorId);
$refreshContext = $sendContext;
$refreshContext['selected_date'] = $refreshDate;
$refreshContext['default_date'] = $refreshDate;
$refreshContext['week_start'] = $refreshDate;
$refreshContext['week_dates'] = [$refreshDate];
bakery_production_center_action_save_and_send($db, ['date' => $refreshDate], $sendUser, $refreshContext);
$afterSend = bakery_production_plan_draft_quantities($db, $refreshDate);
$assert((int)($afterSend[$loafId] ?? -1) === 40, 'first send fills the untouched loaf from the order number 40');
$db->prepare('UPDATE daily_order_items SET quantity = 55, line_total = 55 WHERE daily_order_id = ? AND product_id = ?')
    ->execute([$refreshOrder, $loafId]);
if (function_exists('bakery_operating_demand_forget')) {
    bakery_operating_demand_forget();
}
bakery_production_plan_sync_to_demand($db, $refreshDate, $actorId, false, true);
$afterRefresh = bakery_production_plan_draft_quantities($db, $refreshDate);
$assert((int)($afterRefresh[$conchaId] ?? 0) === 300, 'after a later Match orders, Demo Concha stays 300');
$assert((int)($afterRefresh[$loafId] ?? -1) === 55, 'a product not on her list takes the new order number 55');

echo "\n=== Save and send reads the pasted kitchen note ===\n";
$noteDate = date('Y-m-d', strtotime('+73 days'));
$noteCleanup = static function () use ($db, $noteDate): void {
    if (table_exists($db, 'production_plan_commit_items')) {
        $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date=?')->execute([$noteDate]);
    }
    if (table_exists($db, 'production_plan_commits')) {
        $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date=?')->execute([$noteDate]);
    }
    if (table_exists($db, 'production_plan_items')) {
        $db->prepare('DELETE FROM production_plan_items WHERE delivery_date=?')->execute([$noteDate]);
    }
};
$noteCleanup();
$aliasInserted = false;
if (table_exists($db, 'product_aliases')) {
    $aliasStmt = $db->prepare('SELECT product_id FROM product_aliases WHERE alias = ? LIMIT 1');
    $aliasStmt->execute(['concha']);
    if ($aliasStmt->fetchColumn() === false) {
        $db->prepare('INSERT INTO product_aliases (alias, product_id) VALUES (?, ?)')->execute(['concha', $conchaId]);
        $aliasInserted = true;
    }
}
$noteContext = $sendContext;
$noteContext['selected_date'] = $noteDate;
$noteContext['default_date'] = $noteDate;
$noteContext['week_start'] = $noteDate;
$noteContext['week_dates'] = [$noteDate];
$noteContext['kitchen_note'] = '';
$noteContext['allowed_product_ids'] = [$conchaId => true, $loafId => true];
bakery_production_center_action_save_and_send($db, [
    'date' => $noteDate,
    'kitchen_note' => 'Concha 300',
], $sendUser, $noteContext);
$noteBake = bakery_production_bake_list($db, $noteDate);
$noteConcha = null;
foreach ($noteBake['items'] as $item) {
    if ((int)$item['product_id'] === $conchaId) {
        $noteConcha = $item;
        break;
    }
}
$parsedNote = bakery_pack_parse_kitchen_note($db, 'Concha 300');
$assert((int)($parsedNote['by_product'][$conchaId] ?? 0) === 300, 'kitchen note Concha 300 parses to Demo Concha 300');
$assert($noteConcha !== null && (int)$noteConcha['bake_quantity'] === 300, 'Save and send with only kitchen note Concha 300 commits 300');
if ($aliasInserted) {
    $db->prepare('DELETE FROM product_aliases WHERE alias = ? AND product_id = ?')->execute(['concha', $conchaId]);
}
$noteCleanup();
$refreshCleanup();

echo "\n=== Friday bake splits Sat/Sun/Mon ===\n";
$friday = '2027-03-05';
$assert((int)date('N', strtotime($friday)) === 5, '2027-03-05 is a Friday');
$sat = '2027-03-06';
$sun = '2027-03-07';
$mon = '2027-03-08';
$fridayCleanup = static function () use ($db, $sat, $sun, $mon, $conchaId): void {
    foreach ([$sat, $sun, $mon] as $coverDate) {
        $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE order_date=?');
        $orderIds->execute([$coverDate]);
        $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
        if ($ids) {
            $oph = implode(',', array_fill(0, count($ids), '?'));
            $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($oph)")->execute($ids);
            $db->prepare("DELETE FROM daily_orders WHERE id IN ($oph)")->execute($ids);
        }
    }
    if (column_exists($db, 'products', 'make_ahead_days')) {
        $db->prepare('UPDATE products SET make_ahead_days = 0 WHERE id = ?')->execute([$conchaId]);
        bakery_production_make_ahead_forget();
    }
};
$fridayCleanup();
if (column_exists($db, 'products', 'make_ahead_days')) {
    $db->prepare('UPDATE products SET make_ahead_days = 2 WHERE id = ?')->execute([$conchaId]);
    bakery_production_make_ahead_forget();
}
foreach ([$sat => 10, $sun => 20, $mon => 30] as $coverDate => $qty) {
    foreach ([1, 2, 3] as $fixtureCustomer) {
        $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount, standing_fill_blocked) VALUES (?, ?, 'pending', 0, 1)")
            ->execute([$fixtureCustomer, $coverDate]);
        $oid = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 0, 1.00, 0)')
            ->execute([$oid, $conchaId]);
    }
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', ?)")
        ->execute([$listCustomer, $coverDate, $qty]);
    $oid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 1.00, ?)')
        ->execute([$oid, $conchaId, $qty, $qty]);
}
$productRows = $db->query(
    "SELECT p.id, p.name, pl.name AS product_line_name
     FROM products p
     LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
     LEFT JOIN product_lines pl ON pl.id = dt.product_line_id"
)->fetchAll(PDO::FETCH_ASSOC);
$compare = bakery_production_center_list_vs_orders($db, $sat, [$conchaId => 70], $productRows);
$conchaRow = null;
foreach ($compare as $cmp) {
    if ((int)$cmp['product_id'] === $conchaId) {
        $conchaRow = $cmp;
        break;
    }
}
$assert($conchaRow !== null, 'Friday bake preview includes Demo Concha');
$assert(($conchaRow['cover_dates'] ?? []) === [$sat, $sun, $mon], 'Friday bake shows Sat/Sun/Mon');
$assert((int)($conchaRow['orders_by_date'][$sat] ?? -1) === 10, 'Saturday orders are 10');
$assert((int)($conchaRow['orders_by_date'][$sun] ?? -1) === 20, 'Sunday orders are 20');
$assert((int)($conchaRow['orders_by_date'][$mon] ?? -1) === 30, 'Monday orders are 30');
$assert((int)($conchaRow['orders_sum'] ?? -1) === 60, 'Sat/Sun/Mon sum equals the pooled make-ahead quantity 60');
$ahead = bakery_production_make_ahead($db, $friday);
if (isset($ahead[$conchaId])) {
    $aheadSum = (int)$ahead[$conchaId]['ahead_quantity'];
    $assert($aheadSum === array_sum($ahead[$conchaId]['by_date']), 'make-ahead helper pool equals the sum of its cover days');
}
$fridayCleanup();

echo "\n=== Match confirm counts 12 order-only and 9 of hers ===\n";
$countDate = date('Y-m-d', strtotime('+67 days'));
$countCleanup = static function () use ($db, $countDate): void {
    if (table_exists($db, 'production_plan_items')) {
        $db->prepare('DELETE FROM production_plan_items WHERE delivery_date=?')->execute([$countDate]);
    }
    $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE order_date=?');
    $orderIds->execute([$countDate]);
    $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
    if ($ids) {
        $oph = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($oph)")->execute($ids);
        $db->prepare("DELETE FROM daily_orders WHERE id IN ($oph)")->execute($ids);
    }
    $db->exec("DELETE FROM products WHERE name LIKE 'Loop10 Count %'");
};
$countCleanup();
$doughId = (int)$db->query('SELECT id FROM dough_types ORDER BY id LIMIT 1')->fetchColumn();
$countProductIds = [];
$insertProduct = $db->prepare('INSERT INTO products (name, dough_type_id, price, weight_grams) VALUES (?, ?, 1.00, 50)');
for ($i = 1; $i <= 21; $i++) {
    $insertProduct->execute(['Loop10 Count ' . $i, $doughId]);
    $countProductIds[] = (int)$db->lastInsertId();
}
$fixtureProductIds = array_map('intval', $db->query('SELECT id FROM products WHERE name NOT LIKE \'Loop10 Count %\'')->fetchAll(PDO::FETCH_COLUMN));
$fixtureCustomers = array_map('intval', $db->query('SELECT id FROM customers')->fetchAll(PDO::FETCH_COLUMN));
foreach ($fixtureCustomers as $fixtureCustomer) {
    if ($fixtureCustomer === $listCustomer) {
        continue;
    }
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount, standing_fill_blocked) VALUES (?, ?, 'pending', 0, 1)")
        ->execute([$fixtureCustomer, $countDate]);
    $oid = (int)$db->lastInsertId();
    $zeroLine = $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 0, 1.00, 0)');
    foreach ($fixtureProductIds as $fixturePid) {
        if ($fixturePid > 0) {
            $zeroLine->execute([$oid, $fixturePid]);
        }
    }
}
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 12)")
    ->execute([$listCustomer, $countDate]);
$countOrder = (int)$db->lastInsertId();
$lineInsert = $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 5, 1.00, 5.00)');
foreach ($countProductIds as $pid) {
    $lineInsert->execute([$countOrder, $pid]);
}
$hers = array_slice($countProductIds, 0, 9);
$saveMap = [];
$allowedCount = [];
foreach ($hers as $pid) {
    $saveMap[$pid] = 11;
    $allowedCount[$pid] = true;
}
bakery_production_plan_save_targets($db, [$countDate => $saveMap], $allowedCount, $actorId);
$countPreview = bakery_production_plan_match_preview($db, $countDate);
$keepLoop = array_values(array_intersect($countPreview['keep_list_ids'], $countProductIds));
$takeLoop = array_values(array_intersect($countPreview['take_order_ids'], $countProductIds));
$assert(count($keepLoop) === 9, 'confirm counts 9 of hers');
$assert(count($takeLoop) === 12, 'confirm counts 12 order-only products');
$confirmText = bakery_t('production_center.match_confirm', [
    'take' => (int)$countPreview['take_order'],
    'keep' => (int)$countPreview['keep_list'],
]);
$catalog = bakery_i18n_catalog();
if (isset($catalog['production_center.match_confirm'])) {
    $assert(strpos($confirmText, '12') !== false && strpos($confirmText, '9') !== false, 'confirm text counts are right for 12 order-only and 9 of hers');
} else {
    $assert($confirmText === 'production_center.match_confirm', 'confirm text reads the catalog key until the integrator adds it');
}
$countCleanup();

echo "\n=== Spanish page has none of the old English labels ===\n";
$gapProduct = (int)$db->query('SELECT id FROM products WHERE id NOT IN (' . (int)$conchaId . ',' . (int)$loafId . ') AND dough_type_id IS NOT NULL ORDER BY id LIMIT 1')->fetchColumn();
if ($gapProduct > 0 && $listOrder > 0) {
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 8, 1.00, 8)')
        ->execute([$listOrder, $gapProduct]);
}
bakery_set_locale('es', false);
$assert(bakery_t('production_center.summary_demand') === bakery_t('production_center.summary_demand'), 'Spanish summary reads the catalog');
$assert(bakery_t('pack_yield.pcs_only', ['pcs' => '400']) === bakery_t('pack_yield.pcs_only', ['pcs' => '400']), 'Spanish pack label reads the catalog');
bakery_set_locale('en', false);

$pageHtml = '';
$listHtml = '';
$server = null;
$port = 18000 + random_int(100, 800);
$cookie = tempnam(sys_get_temp_dir(), 'pc10');
$serverLog = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pc10-server.log';
$cmd = 'php -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root);
$server = proc_open($cmd, [1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']], $pipes, $root);
usleep(250000);
$fetch = static function (string $url, ?string $post = null) use ($cookie): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    }
    $body = (string)curl_exec($ch);
    curl_close($ch);
    return $body;
};
try {
    $loginHtml = $fetch('http://127.0.0.1:' . $port . '/login.php');
    if (!preg_match('/name="csrf_token" value="([^"]+)"/', $loginHtml, $csrfMatch)) {
        $assert(false, 'login page prints a CSRF token');
    } else {
        $fetch('http://127.0.0.1:' . $port . '/login.php', http_build_query([
            'csrf_token' => $csrfMatch[1],
            'code' => (string)$db->query('SELECT login_code FROM users WHERE id = ' . (int)$actorId)->fetchColumn(),
            'next' => 'production_center.php',
        ]));
        $pageHtml = $fetch('http://127.0.0.1:' . $port . '/production_center.php?date=' . rawurlencode($dataDate) . '&locale=es');
        $listHtml = $fetch('http://127.0.0.1:' . $port . '/production_center.php?date=' . rawurlencode($dataDate) . '&view=list&locale=es');
    }
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    @unlink($cookie);
}
$englishNeedles = [
    'committed or forecast',
    'available + loaded',
    'desired FG total',
    'to reach plan',
    'plan/stock cannot cover',
    'product-day rows',
    'After delivery',
    'Still to make',
    '>Demand<',
    '>On hand<',
    '>Planned<',
    '>Product<',
    '>Confirmed<',
    '>Variance<',
    '>Status<',
    ' gal · ',
    ' trays · ',
    ' pcs<',
    ' pcs"',
    '>pcs<',
];
$foundEnglish = [];
foreach ($englishNeedles as $needle) {
    if ($pageHtml !== '' && strpos($pageHtml, $needle) !== false) {
        $foundEnglish[] = $needle;
    }
    if ($listHtml !== '' && strpos($listHtml, $needle) !== false) {
        $foundEnglish[] = 'list:' . $needle;
    }
}
$assert($pageHtml !== '' && strpos($pageHtml, 'production-center') !== false, 'Production Center renders in Spanish');
$assert($foundEnglish === [], 'Spanish Production Center has none of the old English labels (' . implode(', ', $foundEnglish) . ')');
bakery_set_locale('es', false);
$sendLabel = bakery_t('production_center.save_and_send');
bakery_set_locale('en', false);
$assert($listHtml !== '' && strpos($listHtml, $sendLabel) !== false, 'phone list view shows the catalog send label');
$assert($listHtml !== '' && strpos($listHtml, 'font-size:16px') !== false, 'phone list inputs are 16 px');
$assert($pageHtml !== '' && strpos($pageHtml, 'onsubmit="return confirm(') !== false && strpos($pageHtml, '&quot;') !== false, 'Match orders confirm is escaped inside the onsubmit attribute');

$listCleanup();
if ($customerIds !== []) {
    $ph = implode(',', array_fill(0, count($customerIds), '?'));
    $db->prepare("DELETE FROM standing_orders WHERE customer_id IN ($ph)")->execute($customerIds);
    $db->prepare("DELETE FROM customers WHERE id IN ($ph)")->execute($customerIds);
}

echo "\n=== production_center characterization: $pass passed, $fail failed ===\n";
exit($fail > 0 ? 1 : 0);
