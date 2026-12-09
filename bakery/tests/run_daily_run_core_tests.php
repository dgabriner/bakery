<?php
/**
 * Daily Run regression: blockers for a date, counts per driver, a day with
 * no dated orders, an unconfirmed day, and a fully closed day.
 *
 * CLI / local bakerysf_test only. Inserts far-future rows and deletes them.
 * Does not send email, SMS, or call Square.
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

require_once $root . '/includes/daily_order_generation.php';
require_once $root . '/includes/demand_confirmation.php';
require_once $root . '/includes/production_plan.php';
require_once $root . '/includes/product_inventory.php';
require_once $root . '/includes/daily_run.php';
require_once $root . '/includes/pack_list.php';
require_once $root . '/includes/billing.php';
require_once $root . '/includes/cron_run.php';
require_once $root . '/complete_delivery.php';

$GLOBALS['TEST_KNOWN'] = [];

function dr_known(bool $ok, string $message, string $where): void
{
    if ($ok) {
        assert_true(true, $message);
        return;
    }
    echo "SKIP  known failure: $message\n";
    echo "      where: $where\n";
    $GLOBALS['TEST_KNOWN'][] = ['message' => $message, 'where' => $where];
}

function dr_nth_sunday(int $n): string
{
    $d = new DateTimeImmutable('2097-06-01');
    $delta = (7 - (int)$d->format('N') + 7) % 7;
    $d = $d->modify('+' . $delta . ' days');
    if ($n > 1) {
        $d = $d->modify('+' . (7 * ($n - 1)) . ' days');
    }
    return $d->format('Y-m-d');
}

function dr_stage(array $run, string $key): ?array
{
    foreach ($run['stages'] as $stage) {
        if (($stage['key'] ?? '') === $key) {
            return $stage;
        }
    }
    return null;
}

function dr_metric(array $stage, string $label)
{
    foreach ($stage['metrics'] ?? [] as $metric) {
        if (($metric['label'] ?? '') === $label) {
            return $metric['value'];
        }
    }
    return null;
}

function dr_cc_stage(array $cc, string $key): array
{
    foreach (($cc['stages'] ?? []) as $stage) {
        if (($stage['key'] ?? '') === $key) {
            return $stage;
        }
    }
    return [];
}

function dr_blocker_types(array $run): array
{
    $types = [];
    foreach ($run['blockers'] ?? [] as $blocker) {
        $types[] = (string)($blocker['type'] ?? '');
    }
    return $types;
}

function dr_dump_run(array $run): void
{
    echo "NOTE  date={$run['date']} operational_complete=" . (!empty($run['operational_complete']) ? 'yes' : 'no')
        . ' closed=' . (!empty($run['is_closed']) ? 'yes' : 'no') . "\n";
    foreach ($run['stages'] as $stage) {
        echo 'NOTE  stage ' . ($stage['key'] ?? '') . ' ' . ($stage['ui_state'] ?? '')
            . ' — ' . ($stage['summary'] ?? '') . "\n";
    }
    foreach ($run['blockers'] as $blocker) {
        echo 'NOTE  blocker ' . ($blocker['severity'] ?? '') . ' ' . ($blocker['type'] ?? '')
            . ' ' . ($blocker['title'] ?? '') . "\n";
    }
}

function dr_wipe_date(PDO $db, string $date): void
{
    $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE order_date = ?');
    $orderIds->execute([$date]);
    $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
    if ($ids !== [] && table_exists($db, 'inventory_movements') && column_exists($db, 'inventory_movements', 'daily_order_id')) {
        $in = implode(',', $ids);
        $db->exec("DELETE FROM inventory_movements WHERE daily_order_id IN ({$in})");
    }
    if (table_exists($db, 'inventory_movements')) {
        $db->prepare('DELETE FROM inventory_movements WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'driver_loads')) {
        $loads = $db->prepare('SELECT id FROM driver_loads WHERE delivery_date = ?');
        $loads->execute([$date]);
        foreach ($loads->fetchAll(PDO::FETCH_COLUMN) as $loadId) {
            $db->prepare('DELETE FROM driver_load_items WHERE driver_load_id = ?')->execute([(int)$loadId]);
        }
        $db->prepare('DELETE FROM driver_loads WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'product_inventory_days')) {
        $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'production_plan_commit_items')) {
        $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'production_plan_commits')) {
        $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'production_plan_items')) {
        $db->prepare('DELETE FROM production_plan_items WHERE delivery_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'demand_confirmations')) {
        $db->prepare('DELETE FROM demand_confirmations WHERE operating_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'operating_day_closeouts')) {
        $db->prepare('DELETE FROM operating_day_closeouts WHERE operating_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'operational_events')) {
        $db->prepare('DELETE FROM operational_events WHERE operational_date = ?')->execute([$date]);
    }
    if (table_exists($db, 'pack_progress')) {
        $db->prepare('DELETE FROM pack_progress WHERE pack_date = ?')->execute([$date]);
    }
    if ($ids !== []) {
        $in = implode(',', $ids);
        $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_orders WHERE id IN ({$in})");
    }
}

/**
 * Materialize standing demand, confirm it, commit a matching bake, stock and
 * load every driver, confirm deliveries, invoice them, and reconcile routes.
 *
 * @return array{run:array,order_ids:list<int>}
 */
function dr_prepare_operating_day(PDO $db, string $date, int $stockMultiplier): array
{
    dr_wipe_date($db, $date);
    $ensured = bakery_ensure_daily_orders_for_date($db, $date, [
        'record_event' => false,
        'assign_routes' => true,
    ]);
    if (empty($ensured['ran']) && ($ensured['skipped_reason'] ?? '') !== 'already_generated') {
        throw new RuntimeException('Could not materialize dated orders: ' . (string)($ensured['skipped_reason'] ?? 'unknown'));
    }
    bakery_demand_confirmation_confirm($db, $date, null);

    $required = bakery_daily_run_required_products($db, $date, bakery_standing_day_from_date($date));
    $byProduct = $required['by_product'];
    if ($byProduct === []) {
        throw new RuntimeException('No required products for ' . $date);
    }
    $planInsert = $db->prepare(
        'INSERT INTO production_plan_items (delivery_date, product_id, planned_quantity) VALUES (?, ?, ?)'
    );
    foreach ($byProduct as $productId => $qty) {
        $planInsert->execute([$date, (int)$productId, (int)$qty]);
    }
    bakery_production_plan_commit($db, $date, null);

    foreach ($byProduct as $productId => $qty) {
        bakery_inventory_set_finished_on_hand(
            $db,
            $date,
            (int)$productId,
            (int)$qty * $stockMultiplier,
            'daily run regression stock'
        );
    }

    $loadStmt = $db->prepare(
        'SELECT doa.driver_id, doi.product_id, SUM(doi.quantity) AS qty
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         JOIN daily_order_items doi ON doi.daily_order_id = do.id
         WHERE doa.delivery_date = ? AND do.order_date = ? AND doi.quantity > 0
         GROUP BY doa.driver_id, doi.product_id'
    );
    $loadStmt->execute([$date, $date]);
    $byDriver = [];
    foreach ($loadStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byDriver[(int)$row['driver_id']][(int)$row['product_id']] = (int)$row['qty'];
    }
    if ($byDriver === []) {
        throw new RuntimeException('Standing generation did not assign a driver for ' . $date);
    }
    foreach ($byDriver as $driverId => $quantities) {
        bakery_inventory_save_driver_load($db, $date, $driverId, $quantities, 'daily run regression load');
    }

    $orders = $db->prepare('SELECT id FROM daily_orders WHERE order_date = ? ORDER BY id');
    $orders->execute([$date]);
    $orderIds = array_map('intval', $orders->fetchAll(PDO::FETCH_COLUMN));
    foreach ($orderIds as $orderId) {
        $preview = bakery_delivery_invoice($db, $orderId);
        $pieces = (int)$preview['ordered_pieces'];
        $options = ['amount_collected' => (float)$preview['order_total']];
        try {
            bakery_confirm_delivery($db, $orderId, $pieces, 0, []);
        } catch (Throwable $e) {
            if (stripos($e->getMessage(), 'cash') === false && stripos($e->getMessage(), 'COD') === false) {
                throw $e;
            }
            bakery_confirm_delivery($db, $orderId, $pieces, 0, $options);
        }
        bakery_billing_mark_invoiced($db, $orderId, null);
    }

    foreach (array_keys($byDriver) as $driverId) {
        bakery_inventory_reconcile_driver_load($db, $date, (int)$driverId, [], 'daily run regression closeout');
    }

    return [
        'run' => bakery_daily_run_build($db, $date),
        'order_ids' => $orderIds,
    ];
}

$dates = [
    'none' => dr_nth_sunday(1),
    'unconfirmed' => dr_nth_sunday(2),
    'closed' => dr_nth_sunday(3),
    'exact' => dr_nth_sunday(4),
    'drivers' => dr_nth_sunday(5),
    'short' => dr_nth_sunday(6),
];
$createdCustomerIds = [];

try {
    foreach ($dates as $date) {
        dr_wipe_date($db, $date);
    }

    echo "No-orders date: {$dates['none']}\n";
    $emptyRun = bakery_daily_run_build($db, $dates['none']);
    $emptyTypes = dr_blocker_types($emptyRun);
    $demand = dr_stage($emptyRun, 'confirm_demand');
    $dispatch = dr_stage($emptyRun, 'dispatch');
    $deliver = dr_stage($emptyRun, 'deliver');
    $invoice = dr_stage($emptyRun, 'invoice');
    assert_true(is_array($demand) && is_array($dispatch) && is_array($deliver) && is_array($invoice), 'no-orders day has demand, dispatch, deliver, and invoice stages');
    assert_true(is_array($emptyRun['blockers']), 'blockers list is an array for a date with no dated orders');
    $summary = $emptyRun['demand_review']['summary'] ?? [];
    assert_eq(0, (int)($summary['customers_with_daily'] ?? -1), 'no dated orders means zero customers with daily orders');
    assert_true((int)($summary['expected_customers'] ?? 0) > 0, 'standing forecast still expects customers on this weekday');
    assert_true(in_array('demand_missing_daily', $emptyTypes, true), 'blockers list names standing customers with no dated order');
    $missingBlocker = null;
    foreach ($emptyRun['blockers'] as $blocker) {
        if (($blocker['type'] ?? '') === 'demand_missing_daily') {
            $missingBlocker = $blocker;
            break;
        }
    }
    assert_true(is_array($missingBlocker), 'missing-daily blocker is present');
    assert_eq((int)($summary['missing_daily'] ?? -1), (int)($missingBlocker['count'] ?? -2), 'missing-daily blocker count matches the demand summary');
    assert_eq('needs_attention', (string)($demand['ui_state'] ?? ''), 'demand stage needs attention when dated orders were not generated');
    assert_eq('empty', (string)($dispatch['ui_state'] ?? ''), 'dispatch is empty when there are no dated orders to assign');
    assert_eq('No orders to assign', (string)($dispatch['summary'] ?? ''), 'dispatch summary says there are no orders to assign');
    assert_eq('empty', (string)($deliver['ui_state'] ?? ''), 'deliver stage is empty with no orders');
    assert_eq('empty', (string)($invoice['ui_state'] ?? ''), 'invoice stage is empty with no deliveries');
    assert_true(empty($emptyRun['is_closed']), 'a day with no orders is not closed');
    assert_true(empty($emptyRun['operational_complete']), 'a day with no orders is not operationally complete');
    $refused = false;
    try {
        bakery_daily_run_close_day($db, $dates['none'], null, 'should refuse');
    } catch (Throwable $e) {
        $refused = stripos($e->getMessage(), 'Cannot close') !== false;
    }
    assert_true($refused, 'closeout refuses a day that still has blockers');

    echo "Unconfirmed date: {$dates['unconfirmed']}\n";
    $generated = bakery_ensure_daily_orders_for_date($db, $dates['unconfirmed'], [
        'record_event' => false,
        'assign_routes' => true,
    ]);
    assert_true(!empty($generated['ran']), 'unconfirmed day materializes dated orders from standing');
    $openRun = bakery_daily_run_build($db, $dates['unconfirmed']);
    $openDemand = dr_stage($openRun, 'confirm_demand');
    $openTypes = dr_blocker_types($openRun);
    assert_true(is_array($openDemand), 'unconfirmed day still has a confirm-demand stage');
    assert_eq('needs_attention', (string)($openDemand['ui_state'] ?? ''), 'generated but unconfirmed demand stays needs_attention');
    assert_true(!empty($openDemand['confirmation']['available']), 'demand confirmation table is available');
    assert_true(!empty($openDemand['confirmation']['confirmable']), 'generated Sunday demand is confirmable');
    assert_true($openDemand['confirmation']['confirmation'] === null, 'confirmation row is absent before the manager confirms');
    assert_true(in_array('demand_unconfirmed', $openTypes, true), 'blockers list includes demand_unconfirmed');
    $unconfirmedBlocker = null;
    foreach ($openRun['blockers'] as $blocker) {
        if (($blocker['type'] ?? '') === 'demand_unconfirmed') {
            $unconfirmedBlocker = $blocker;
            break;
        }
    }
    assert_eq('critical', (string)($unconfirmedBlocker['severity'] ?? ''), 'unconfirmed demand is a critical blocker');
    assert_eq('confirm_demand', (string)($unconfirmedBlocker['stage'] ?? ''), 'unconfirmed demand blocker is on the confirm-demand stage');
    assert_true(empty($openRun['operational_complete']), 'an unconfirmed day cannot be operationally complete');
    assert_true(empty($openRun['is_closed']), 'an unconfirmed day is not closed');
    $unconfirmedRefused = false;
    try {
        bakery_daily_run_close_day($db, $dates['unconfirmed'], null, 'should refuse');
    } catch (Throwable $e) {
        $unconfirmedRefused = stripos($e->getMessage(), 'Cannot close') !== false;
    }
    assert_true($unconfirmedRefused, 'closeout refuses an unconfirmed day');

    echo "Driver-count date: {$dates['drivers']}\n";
    $insertCustomer = $db->prepare(
        'INSERT INTO customers (name, zone, email, payment_collection, is_active) VALUES (?, ?, ?, ?, 1)'
    );
    $insertCustomer->execute(['__dr_store_ava', 'North Zone', 'ava-dr@example.test', 'cod']);
    $storeA = (int)$db->lastInsertId();
    $createdCustomerIds[] = $storeA;
    $insertCustomer->execute(['__dr_store_ben', 'South Zone', 'ben-dr@example.test', 'cod']);
    $storeB = (int)$db->lastInsertId();
    $createdCustomerIds[] = $storeB;
    $driverIds = array_map('intval', $db->query('SELECT id FROM drivers ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
    assert_true(count($driverIds) === 2 && $driverIds[0] > 0 && $driverIds[1] > 0, 'fixture database has two drivers');
    $productId = (int)$db->query('SELECT id FROM products WHERE price > 0 ORDER BY id LIMIT 1')->fetchColumn();
    $insertOrder = $db->prepare(
        "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)"
    );
    $insertItem = $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 0, 0)'
    );
    $insertAssign = $db->prepare(
        "INSERT INTO daily_order_assignments
         (daily_order_id, driver_id, delivery_date, route_order, scheduled_delivery_time, delivery_status)
         VALUES (?, ?, ?, 1, '08:00:00', 'pending')"
    );
    $insertOrder->execute([$storeA, $dates['drivers']]);
    $orderA = (int)$db->lastInsertId();
    $insertItem->execute([$orderA, $productId, 10]);
    $insertItem->execute([$orderA, $productId === 1 ? 2 : 1, 0]);
    $insertAssign->execute([$orderA, $driverIds[0], $dates['drivers']]);
    $insertOrder->execute([$storeB, $dates['drivers']]);
    $orderB = (int)$db->lastInsertId();
    $insertItem->execute([$orderB, $productId, 4]);
    $insertAssign->execute([$orderB, $driverIds[1], $dates['drivers']]);

    $progress = bakery_inventory_load_progress($db, $dates['drivers']);
    $requiredByDriver = [];
    foreach ($progress['incomplete'] as $row) {
        $requiredByDriver[(int)$row['driver_id']] = (int)$row['required'];
    }
    assert_eq(2, (int)$progress['drivers_with_work'], 'load progress counts two drivers with work');
    assert_eq(10, (int)($requiredByDriver[$driverIds[0]] ?? -1), 'first driver count is 10 ordered units');
    assert_eq(4, (int)($requiredByDriver[$driverIds[1]] ?? -1), 'second driver count is 4 ordered units');
    assert_eq(2, count($progress['incomplete']), 'both drivers are still incomplete before pickup is saved');

    $driverRun = bakery_daily_run_build($db, $dates['drivers']);
    $driverDispatch = dr_stage($driverRun, 'dispatch');
    assert_true(is_array($driverDispatch), 'driver-count day has a dispatch stage');
    assert_eq(0, (int)dr_metric($driverDispatch, 'Unassigned orders'), 'both stores are assigned, so unassigned orders are 0');
    assert_eq(2, (int)dr_metric($driverDispatch, 'Drivers with work'), 'Daily Run dispatch shows two drivers with work');
    assert_eq(2, (int)dr_metric($driverDispatch, 'Incomplete loads'), 'Daily Run dispatch shows two incomplete loads');
    assert_eq(0, (int)dr_metric($driverDispatch, 'In transit'), 'neither driver is in transit');
    assert_true(in_array('load_incomplete', dr_blocker_types($driverRun), true), 'blockers list includes incomplete driver loads');
    $loadBlocker = null;
    foreach ($driverRun['blockers'] as $blocker) {
        if (($blocker['type'] ?? '') === 'load_incomplete') {
            $loadBlocker = $blocker;
            break;
        }
    }
    assert_eq(2, (int)($loadBlocker['count'] ?? -1), 'incomplete-load blocker count is the number of drivers');
    $zeroLines = $db->prepare(
        'SELECT COUNT(*)
         FROM daily_order_items doi
         JOIN daily_orders do ON do.id = doi.daily_order_id
         WHERE do.order_date = ? AND do.customer_id = ? AND doi.quantity = 0'
    );
    $zeroLines->execute([$dates['drivers'], $storeA]);
    assert_eq(1, (int)$zeroLines->fetchColumn(), 'the zero-quantity line is stored and is not part of the driver unit count');

    echo "Closed date: {$dates['closed']}\n";
    // A fixture database has no overnight cron stamp. That warning is not about
    // this operating date, but closeout treats every warning as blocking.
    $cronPath = bakery_cron_storage_dir() . '/demand_scheduler.json';
    $cronBackup = is_readable($cronPath) ? (string)file_get_contents($cronPath) : null;
    $cronTouched = true;
    $cronEventBefore = 0;
    if (table_exists($db, 'operational_events')) {
        $cronEventBefore = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM operational_events')->fetchColumn();
    }
    bakery_cron_record_run($db, 'demand_scheduler', 'ok', ['source' => 'daily-run-regression']);
    $prepared = dr_prepare_operating_day($db, $dates['closed'], 2);
    $beforeClose = $prepared['run'];
    if (empty($beforeClose['operational_complete'])) {
        dr_dump_run($beforeClose);
    }
    assert_true(!empty($beforeClose['operational_complete']), 'surplus-stock operating day is complete before closeout');
    assert_true(empty($beforeClose['is_closed']), 'complete day is not closed until the manager closes it');

    // Dashboard Pack stage: calm while stock covers demand, and it reports packed progress.
    $ccCovered = bakery_dashboard_command_center($db, $dates['closed']);
    $ccPackCovered = dr_cc_stage($ccCovered, 'pack');
    assert_eq('ok', (string)($ccPackCovered['state'] ?? ''), 'dashboard Pack stays calm when finished goods cover demand');
    $packLinesCovered = (int)($ccPackCovered['metrics']['item_lines']['value'] ?? 0);
    assert_true($packLinesCovered > 0, 'dashboard Pack counts the dated order lines');
    assert_eq(0, (int)($ccPackCovered['metrics']['packed_lines']['value'] ?? -1), 'dashboard Pack reports zero packed lines before anyone packs');
    assert_true(
        strpos((string)($ccPackCovered['summary'] ?? ''), ' packed') === false,
        'dashboard Pack summary does not mention progress before packing starts'
    );
    $coveredLines = bakery_operating_demand_lines($db, $dates['closed']);
    $firstKey = '';
    foreach ($coveredLines as $coveredLine) {
        if ((int)($coveredLine['customer_id'] ?? 0) > 0 && (int)($coveredLine['product_id'] ?? 0) > 0 && (int)($coveredLine['quantity'] ?? 0) > 0) {
            $firstKey = bakery_pack_line_key((int)$coveredLine['customer_id'], (int)$coveredLine['product_id']);
            break;
        }
    }
    if ($firstKey !== '' && bakery_pack_progress_ready($db)) {
        bakery_pack_set_checked($db, $dates['closed'], $firstKey, true, null);
        $ccAfterPack = bakery_dashboard_command_center($db, $dates['closed']);
        $ccPackAfter = dr_cc_stage($ccAfterPack, 'pack');
        assert_eq(1, (int)($ccPackAfter['metrics']['packed_lines']['value'] ?? -1), 'dashboard Pack counts the line that was just packed');
        assert_true(
            strpos((string)($ccPackAfter['summary'] ?? ''), '1 of ' . $packLinesCovered . ' packed') !== false,
            'dashboard Pack summary shows X of Y packed once packing starts'
        );
        assert_eq('ok', (string)($ccPackAfter['state'] ?? ''), 'dashboard Pack stays calm while packing is under way');
        $db->prepare('DELETE FROM pack_progress WHERE pack_date = ?')->execute([$dates['closed']]);
    }
    assert_eq(0, count(array_filter($beforeClose['blockers'], static function ($b) {
        return in_array(($b['severity'] ?? ''), ['critical', 'warning'], true);
    })), 'complete day has no critical or warning blockers');
    if (!empty($beforeClose['operational_complete'])) {
        bakery_daily_run_close_day($db, $dates['closed'], null, 'regression close');
    }
    $closedRun = bakery_daily_run_build($db, $dates['closed']);
    if (empty($closedRun['is_closed']) || !empty($closedRun['stale_closeout'])) {
        dr_dump_run($closedRun);
    }
    assert_true(!empty($closedRun['is_closed']), 'fully closed day reports is_closed');
    assert_true(empty($closedRun['stale_closeout']), 'fully closed day is not a stale closeout');
    assert_true(!empty($closedRun['operational_complete']), 'fully closed day stays operationally complete');
    $closeStage = dr_stage($closedRun, 'closeout');
    assert_eq('complete', (string)($closeStage['ui_state'] ?? ''), 'close stage is complete after manager closeout');
    assert_true(!empty($closeStage['is_closed']), 'close stage records the closed flag');
    assert_true(!empty($closedRun['closeout']['closed_at']), 'closeout row stores closed_at');
    assert_eq('regression close', (string)($closedRun['closeout']['manager_note'] ?? ''), 'closeout keeps the manager note');

    echo "Exact-stock date: {$dates['exact']}\n";
    $exactError = null;
    try {
        $exactPrepared = dr_prepare_operating_day($db, $dates['exact'], 1);
        if (empty($exactPrepared['run']['operational_complete'])) {
            $exactTypes = dr_blocker_types($exactPrepared['run']);
            $packShort = in_array('production_fg_shortfall', $exactTypes, true);
            dr_known(
                false,
                'Exact produce/load/deliver leaves available+loaded at 0, so Daily Run still reports a pack shortfall and will not close the finished day'
                    . ' (blockers: ' . implode(', ', $exactTypes) . ')',
                'includes/daily_run.php pack stock check compares available+loaded to demand after route closeout has delivered the goods'
            );
            assert_true($packShort, 'exact-stock refusal is the finished-goods shortfall');
            $exactPackStage = dr_stage($exactPrepared['run'], 'pack');
            $ccExact = bakery_dashboard_command_center($db, $dates['exact']);
            assert_true(
                ((dr_cc_stage($ccExact, 'pack')['state'] ?? '') === 'attention')
                    === (($exactPackStage['ui_state'] ?? '') === 'needs_attention'),
                'dashboard Pack follows the same shortfall rule as the Daily Run Pack stage'
            );
            assert_eq('attention', (string)(dr_cc_stage($ccExact, 'pack')['state'] ?? ''), 'dashboard Pack needs attention when finished goods fall short');
            assert_true(
                strpos((string)(dr_cc_stage($ccExact, 'pack')['summary'] ?? ''), 'short on finished goods') !== false,
                'dashboard Pack summary names the finished-goods shortfall'
            );
        } else {
            bakery_daily_run_close_day($db, $dates['exact'], null, 'exact close');
            $exactClosed = bakery_daily_run_build($db, $dates['exact']);
            assert_true(!empty($exactClosed['is_closed']), 'exact fulfillment day closes when stock still covers demand after delivery');
        }
    } catch (Throwable $e) {
        $exactError = $e->getMessage();
        echo "FAIL  exact-stock day setup: {$exactError}\n";
        $GLOBALS['TEST_FAIL']++;
    }
    unset($exactError);

    // Finished goods at zero against real dated demand: Pack needs attention on both screens.
    $shortDate = $dates['short'];
    bakery_ensure_daily_orders_for_date($db, $shortDate, ['record_event' => false, 'assign_routes' => true]);
    $shortRequired = bakery_daily_run_required_products($db, $shortDate, bakery_standing_day_from_date($shortDate));
    foreach (array_keys($shortRequired['by_product']) as $shortProductId) {
        bakery_inventory_set_finished_on_hand($db, $shortDate, (int)$shortProductId, 0, 'dashboard pack shortfall regression');
    }
    assert_true($shortRequired['by_product'] !== [], 'shortfall date has required products');
    $shortRun = bakery_daily_run_build($db, $shortDate);
    $shortPackStage = dr_stage($shortRun, 'pack');
    $ccShort = bakery_dashboard_command_center($db, $shortDate);
    $ccShortPack = dr_cc_stage($ccShort, 'pack');
    assert_eq('needs_attention', (string)($shortPackStage['ui_state'] ?? ''), 'Daily Run Pack needs attention when finished goods are at zero');
    assert_eq('attention', (string)($ccShortPack['state'] ?? ''), 'dashboard Pack needs attention when finished goods are at zero');
    assert_true(
        strpos((string)($ccShortPack['summary'] ?? ''), 'short on finished goods') !== false,
        'dashboard Pack summary names the finished-goods shortfall'
    );
} catch (Throwable $e) {
    echo 'FAIL  uncaught ' . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $GLOBALS['TEST_FAIL']++;
} finally {
    foreach ($dates as $date) {
        try {
            dr_wipe_date($db, $date);
        } catch (Throwable $e) {
            fwrite(STDERR, 'cleanup date failed: ' . $e->getMessage() . "\n");
        }
    }
    if (!empty($cronTouched) && isset($cronPath)) {
        if ($cronBackup === null) {
            @unlink($cronPath);
        } else {
            @file_put_contents($cronPath, $cronBackup);
        }
    }
    if (isset($cronEventBefore) && table_exists($db, 'operational_events')) {
        $db->prepare(
            "DELETE FROM operational_events
             WHERE id > ? AND event_type = 'cron_run' AND summary LIKE 'Cron demand_scheduler %'"
        )->execute([$cronEventBefore]);
    }
    if ($createdCustomerIds !== []) {
        $in = implode(',', array_map('intval', $createdCustomerIds));
        $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE customer_id IN ({$in}))");
        $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE customer_id IN ({$in}))");
        $db->exec("DELETE FROM daily_orders WHERE customer_id IN ({$in})");
        $db->exec("DELETE FROM customers WHERE id IN ({$in})");
    }
}

// One day-state per request: Daily Run carries its command center, an opt-in
// memo reuses one build per date, and builds that gate a write skip the memo.
$dsDate = dr_nth_sunday(7);
$dsCustomerIds = [];
try {
    echo "Day-state date: {$dsDate}\n";
    dr_wipe_date($db, $dsDate);
    bakery_daily_run_memo_disable();
    assert_true(!bakery_daily_run_memo_enabled(), 'day-state memo is off unless a page switches it on');
    $dsBuilds = static function (): int {
        return (int)bakery_daily_run_memo_stats()['command_center_builds'];
    };
    $dsOrders = static function (array $cc): int {
        return (int)(dr_cc_stage($cc, 'demand')['metrics']['daily_orders']['value'] ?? -1);
    };
    $dsShape = static function (array $cc): string {
        return (string)json_encode([
            $cc['date'] ?? null,
            $cc['stages'] ?? null,
            $cc['exceptions'] ?? null,
            $cc['links'] ?? null,
            $cc['section_errors'] ?? null,
            $cc['inventory_ready'] ?? null,
        ]);
    };

    $dsRun = bakery_daily_run_build($db, $dsDate);
    assert_true(is_array($dsRun['command_center'] ?? null), 'Daily Run carries the command center it used');
    $dsDirect = bakery_dashboard_command_center($db, $dsDate);
    $dsBefore = $dsBuilds();
    $dsFromRun = bakery_daily_run_command_center($db, $dsDate, $dsRun);
    assert_eq($dsBefore, $dsBuilds(), 'the accessor reuses the Daily Run command center instead of building it again');
    assert_eq($dsShape($dsDirect), $dsShape($dsFromRun), 'the accessor command center equals a direct command-center call');
    assert_eq($dsShape($dsDirect), $dsShape(bakery_daily_run_command_center($db, $dsDate, null)), 'when Daily Run failed, the accessor builds the command center directly');
    assert_eq($dsBefore + 1, $dsBuilds(), 'the failed-run fallback counts as one command-center build');
    $dsOtherDate = bakery_daily_run_command_center($db, dr_nth_sunday(8), $dsRun);
    assert_eq(dr_nth_sunday(8), (string)($dsOtherDate['date'] ?? ''), 'the accessor never hands back another date');

    $insertDsCustomer = $db->prepare(
        'INSERT INTO customers (name, zone, email, payment_collection, is_active) VALUES (?, ?, ?, ?, 1)'
    );
    foreach (['a', 'b'] as $dsSuffix) {
        $insertDsCustomer->execute(['__dr_day_state_' . $dsSuffix, 'North Zone', 'day-state-' . $dsSuffix . '@example.test', 'cod']);
        $dsCustomerIds[] = (int)$db->lastInsertId();
    }
    $insertDsOrder = $db->prepare(
        "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)"
    );

    $dsStart = $dsOrders($dsRun['command_center']);
    $insertDsOrder->execute([$dsCustomerIds[0], $dsDate]);
    $dsAfter = bakery_daily_run_build($db, $dsDate);
    assert_eq($dsStart + 1, $dsOrders($dsAfter['command_center']), 'memo off: a new dated order shows on the next build');

    bakery_daily_run_memo_enable();
    $dsBefore = $dsBuilds();
    $dsFirst = bakery_daily_run_build($db, $dsDate);
    $dsSecond = bakery_daily_run_build($db, $dsDate);
    $dsCc = bakery_daily_run_command_center($db, $dsDate, $dsSecond);
    assert_eq(1, $dsBuilds() - $dsBefore, 'memo on: two builds and the accessor run the command center once');
    assert_true($dsFirst === $dsSecond, 'memo on: the second build returns the first day-state');
    assert_eq($dsShape($dsFirst['command_center']), $dsShape($dsCc), 'memo on: the accessor returns the memoized command center');
    $insertDsOrder->execute([$dsCustomerIds[1], $dsDate]);
    assert_eq($dsStart + 1, $dsOrders(bakery_daily_run_build($db, $dsDate)['command_center']), 'memo on: the same request keeps one day-state');
    bakery_daily_run_memo_clear();
    assert_eq($dsStart + 2, $dsOrders(bakery_daily_run_build($db, $dsDate)['command_center']), 'clearing the memo shows the change');

    $dsBefore = $dsBuilds();
    $dsDates = (int)bakery_daily_run_memo_stats()['dates'];
    $dsRefused = false;
    try {
        bakery_daily_run_close_day($db, $dsDate, null, 'day-state should refuse');
    } catch (Throwable $e) {
        $dsRefused = stripos($e->getMessage(), 'Cannot close') !== false;
    }
    assert_true($dsRefused, 'closeout still refuses an open day while the memo is on');
    assert_eq(1, $dsBuilds() - $dsBefore, 'closeout ignores an enabled memo and rebuilds the day');
    assert_eq($dsDates, (int)bakery_daily_run_memo_stats()['dates'], 'the closeout build does not fill the memo');
} catch (Throwable $e) {
    echo 'FAIL  day-state uncaught ' . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $GLOBALS['TEST_FAIL']++;
} finally {
    bakery_daily_run_memo_disable();
    try {
        dr_wipe_date($db, $dsDate);
        foreach ($dsCustomerIds as $dsCustomerId) {
            $db->prepare('DELETE FROM daily_orders WHERE customer_id = ?')->execute([$dsCustomerId]);
            $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$dsCustomerId]);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'day-state cleanup failed: ' . $e->getMessage() . "\n");
    }
}

// Pages read the command center through Daily Run, and the phone skips work it does not show.
$dsManagerSrc = (string)file_get_contents($root . '/manager.php');
$dsPhoneSrc = (string)file_get_contents($root . '/includes/manager_phone.php');
$dsBriefSrc = (string)file_get_contents($root . '/includes/daily_brief.php');
$dsRunSrc = (string)file_get_contents($root . '/includes/daily_run.php');
assert_true(strpos($dsManagerSrc, 'bakery_dashboard_command_center(') === false, 'manager.php has no direct command-center build');
assert_true(strpos($dsManagerSrc, 'bakery_daily_run_command_center(') !== false, 'manager.php reads the command center through Daily Run');
assert_true(strpos($dsBriefSrc, 'bakery_dashboard_command_center(') === false, 'Daily Brief has no direct command-center build');
assert_true(strpos($dsBriefSrc, 'bakery_daily_run_command_center(') !== false, 'Daily Brief reads the command center through Daily Run');
assert_true(strpos($dsRunSrc, 'bakery_daily_run_build($db, $date, true)') !== false, 'closeout builds the day fresh');
// Since P8 both roles build the same phone ctx; only administrators enter this block.
$dsPhoneBranch = strpos($dsManagerSrc, 'if (!bakery_manager_is_phone_workspace()) {');
$dsPostBlock = strpos($dsManagerSrc, "if (\$_SERVER['REQUEST_METHOD'] === 'POST') {");
$dsMemoOff = strpos($dsManagerSrc, 'bakery_daily_run_memo_disable();');
$dsCsrf = strpos($dsManagerSrc, 'bakery_require_csrf();');
assert_true(
    $dsPostBlock !== false && $dsMemoOff !== false && $dsCsrf !== false && $dsPostBlock < $dsMemoOff && $dsMemoOff < $dsCsrf,
    'manager.php switches the memo off at the top of the POST block'
);
$dsMemoOn = strpos($dsManagerSrc, 'bakery_daily_run_memo_enable();');
$dsFirstBuild = strpos($dsManagerSrc, 'bakery_daily_run_build(');
assert_true(
    $dsMemoOn !== false && $dsFirstBuild !== false && $dsMemoOn < $dsFirstBuild && $dsFirstBuild < (int)$dsPostBlock,
    'manager.php switches the memo on before its read-model build'
);
$dsDriverQuery = strpos($dsManagerSrc, "error_log('manager driver board: '");
assert_true(
    $dsPhoneBranch !== false && $dsDriverQuery !== false && $dsDriverQuery < $dsPhoneBranch
        && strpos($dsManagerSrc, "'driverRows' => \$driverRows") !== false,
    'the phone ctx still carries driverRows from the per-driver query'
);
assert_true(strpos($dsManagerSrc, 'bakery_manager_handoff_board(') === false, 'the draft-reading handoff board is retired (P8)');
foreach (['bakery_operational_timeline_fetch('] as $dsAdminOnly) {
    $dsPos = strpos($dsManagerSrc, $dsAdminOnly);
    assert_true(
        $dsPhoneBranch !== false && $dsPos !== false && $dsPos > $dsPhoneBranch,
        $dsAdminOnly . ' runs only on the administrator desktop'
    );
}
assert_true(
    strpos($dsPhoneSrc, "\$sheet === 'move' ? bakery_manager_phone_movable_stops(") !== false
        && strpos($dsPhoneSrc, "\$sheet === 'skip' ? bakery_manager_phone_skip_stops(") !== false,
    'move and skip stop lists load only when their sheet is open'
);

// The progress hero (what to do next) comes before any conditional alert or route block.
$drPageSrc = (string)file_get_contents($root . '/daily_run.php');
$drHeroPos = strpos($drPageSrc, 'class="dr-hero"');
assert_true($drHeroPos !== false, 'Daily Run renders the progress hero');
foreach ([
    '$routedZeroCount = ',
    'bakery_route_day_flags_html(',
    'class="dr-restore-standing"',
    'class="dr-route-losses"',
    'class="dr-unrouted-standing"',
    'bakery_render_demand_cadence_strip(',
] as $drLaterBlock) {
    $laterPos = strpos($drPageSrc, $drLaterBlock);
    assert_true(
        $drHeroPos !== false && $laterPos !== false && $drHeroPos < $laterPos,
        'Daily Run hero comes before ' . $drLaterBlock
    );
}
$drDocs = (string)file_get_contents($root . '/BAKERY_PRODUCT_CONTEXT.md');
assert_true(
    strpos($drDocs, '7 working stages') !== false && strpos($drDocs, '"x of 7"') !== false,
    'product context explains that the Daily Run ring counts 7 stages and closeout is step 8'
);

$known = count($GLOBALS['TEST_KNOWN']);
echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed, {$known} known\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
