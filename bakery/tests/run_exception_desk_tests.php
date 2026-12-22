<?php
/**
 * Mobile exception desk contracts.
 * Usage: php tests/run_exception_desk_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);

$root = dirname(__DIR__);
putenv('USE_PROD_DB=false');
$_ENV['USE_PROD_DB'] = 'false';
$_SERVER['USE_PROD_DB'] = 'false';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$_SESSION['user_id'] = 1;
$_SESSION['user_email'] = 'desk@test';
$_SESSION['user_display_name'] = 'Desk';
$_SESSION['user_role_slug'] = 'manager';

require_once $root . '/includes/config.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/exception_desk.php';

$failed = 0;
$passed = 0;
function desk_assert(bool $condition, string $message): void
{
    global $passed, $failed;
    if ($condition) {
        echo "PASS  {$message}\n";
        $passed++;
        return;
    }
    fwrite(STDERR, "FAIL  {$message}\n");
    $failed++;
}

$managerPage = (string)file_get_contents($root . '/manager.php');
// Since P8 both roles get the desk from the Missed tab card (includes/manager_phone.php).
desk_assert(
    strpos((string)file_get_contents($root . '/includes/manager_phone.php'), 'bakery_exception_desk_render') !== false,
    'Manager Mode inserts the shared desk renderer'
);
desk_assert(
    strpos($managerPage, 'manager-desktop-only') !== false,
    'dense Manager Mode forms are marked desktop-only'
);
desk_assert(
    strpos($managerPage, 'Manager attention queue') !== false,
    'desktop attention queue remains in Manager Mode'
);
desk_assert(
    strpos($managerPage, 'Failed-stop recovery') !== false,
    'desktop failed-stop recovery remains in Manager Mode'
);
desk_assert(
    is_file($root . '/css/exception_desk.css'),
    'desk stylesheet exists'
);
$css = (string)file_get_contents($root . '/css/exception_desk.css');
desk_assert(
    strpos($css, '@media (max-width: 720px)') !== false,
    'desk CSS uses the existing 720px breakpoint'
);

$exception = bakery_ops_exception([
    'type' => 'demand_missing_daily',
    'severity' => 'critical',
    'category' => 'demand',
    'title' => 'Missing dated orders',
    'detail' => 'Two standing customers have no dated order.',
    'href' => '/daily_orders.php?date=2099-08-17&review=missing',
    'action' => 'Review orders',
    'work_key' => 'desk-test-key',
    'work' => null,
]);
$_SESSION['user_id'] = 1;
$_SESSION['user_role_slug'] = 'manager';

$html = bakery_exception_desk_manager_markup(null, '2099-08-17', [$exception], [
    'recovery_cases' => [],
    'untriaged' => [],
    'drivers' => [],
]);
desk_assert(strpos($html, 'exception-desk--manager') !== false, 'manager desk markup renders');
desk_assert(strpos($html, 'due_at') === false, 'desk HTML omits due_at');
desk_assert(stripos($html, 'due-at') === false, 'desk HTML omits due-at');
desk_assert(stripos($html, 'bulk') === false, 'desk HTML omits bulk controls');
desk_assert(
    strpos($html, 'name="acknowledge"') !== false && strpos($html, 'assigned_to_user_id') !== false,
    'desk offers Mine'
);
desk_assert(strpos($html, 'datetime-local') === false, 'default exception cards omit datetime pickers');

$driverHtml = bakery_exception_desk_driver_fail_form([
    'assignment_id' => 9,
    'daily_order_id' => 12,
    'customer_name' => 'Cafe Luna',
    'delivery_status' => 'pending',
]);
desk_assert(strpos($driverHtml, 'reason_code') !== false, 'driver fail form uses recovery reason chips');
desk_assert(strpos($driverHtml, 'billing_handoff') === false, 'driver form omits billing handoff');
desk_assert(strpos($driverHtml, 'to_driver_id') === false, 'driver form omits reassign');
desk_assert(strpos($driverHtml, 'recovery_action') === false, 'driver form omits manager recovery actions');
desk_assert(strpos($driverHtml, 'retry_at') === false, 'driver form omits retry');

// Untracked-process alarms (P3): grouped in one collapsed row, never dropped.
$untrackedInput = [
    bakery_ops_exception([
        'type' => 'production_fg_shortfall', 'severity' => 'critical', 'category' => 'production',
        'title' => 'Finished-goods shortfall', 'detail' => 'Short on paper.', 'work' => null,
    ]),
    bakery_ops_exception([
        'type' => 'load_incomplete', 'severity' => 'warning', 'category' => 'load',
        'title' => 'Incomplete driver pickup loads', 'detail' => 'No load saved.', 'work' => null,
    ]),
    $exception,
];
// bakery_ops_exception does not keep work_key; the manager page adds it when it enriches the queue.
foreach (['desk-fg-key', 'desk-load-key', 'desk-test-key'] as $i => $workKey) {
    $untrackedInput[$i]['work_key'] = $workKey;
}
$untrackedOptions = [
    'recovery_cases' => [],
    'untriaged' => [],
    'drivers' => [],
    'untracked_types' => ['production_fg_shortfall', 'load_incomplete', 'route_unreconciled'],
];
$groupedHtml = bakery_exception_desk_manager_markup(null, '2099-08-17', $untrackedInput, $untrackedOptions);
$groupAt = strpos($groupedHtml, '<details class="exception-desk__untracked">');
desk_assert($groupAt !== false, 'untracked alarms are grouped in one collapsed details row');
desk_assert(substr_count($groupedHtml, 'exception-desk__untracked') === 1, 'there is exactly one untracked group');
desk_assert(
    strpos($groupedHtml, bakery_exception_desk_h(bakery_t('ux.manager.untracked_group', ['n' => 2]))) !== false,
    'the untracked group names how many alarms it holds'
);
foreach (['desk-fg-key', 'desk-load-key', 'desk-test-key'] as $keptKey) {
    desk_assert(strpos($groupedHtml, $keptKey) !== false, 'grouping keeps exception ' . $keptKey . ' in the markup');
}
desk_assert(
    $groupAt !== false
        && strpos($groupedHtml, 'desk-test-key') < $groupAt
        && strpos($groupedHtml, 'desk-fg-key') > $groupAt
        && strpos($groupedHtml, 'desk-load-key') > $groupAt,
    'real decisions stay above the group; untracked alarms sit inside it'
);
$ungroupedHtml = bakery_exception_desk_manager_markup(null, '2099-08-17', $untrackedInput, [
    'recovery_cases' => [],
    'untriaged' => [],
    'drivers' => [],
]);
desk_assert(strpos($ungroupedHtml, 'exception-desk__untracked') === false, 'without untracked types nothing is grouped');
desk_assert(strpos($css, '.exception-desk__untracked') !== false, 'desk CSS styles the untracked group');

$sorted = bakery_exception_desk_sort([
    ['severity' => 'warning', 'title' => 'B'],
    ['severity' => 'critical', 'title' => 'A'],
    ['severity' => 'info', 'title' => 'C'],
]);
desk_assert(($sorted[0]['severity'] ?? '') === 'critical', 'desk sorts critical before warning');

echo "\n=== Isolated write-path checks ===\n";
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/product_inventory.php';
/** @var PDO $db */
$db = check_mysql_connection();
bakery_assert_local_test_target($db);
if (function_exists('bakery_ensure_baker_user')) {
    bakery_ensure_baker_user($db);
}

$manager = $db->query(
    "SELECT u.id, u.email, u.display_name, r.slug
     FROM users u JOIN roles r ON r.id = u.role_id
     WHERE r.slug IN ('administrator', 'manager') AND u.is_active = 1
     ORDER BY r.slug = 'manager' DESC, u.id ASC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
desk_assert(is_array($manager), 'test database has a manager user');

if (is_array($manager)) {
    $_SESSION['user_id'] = (int)$manager['id'];
    $_SESSION['user_email'] = (string)$manager['email'];
    $_SESSION['user_display_name'] = (string)$manager['display_name'];
    $_SESSION['user_role_slug'] = (string)$manager['slug'];
    $mineException = bakery_ops_exception([
        'type' => 'demand_missing_daily',
        'severity' => 'critical',
        'category' => 'demand',
        'title' => 'Missing dated orders',
        'detail' => 'Test missing demand.',
        'context' => ['customer_id' => 1],
    ]);
    bakery_manager_exception_save($db, $mineException, '2099-08-17', bakery_exception_desk_mine_input($mineException));
    $key = bakery_manager_exception_key($mineException, '2099-08-17');
    $work = $db->prepare('SELECT acknowledged_at, assigned_to_user_id FROM manager_exception_work WHERE exception_key = ?');
    $work->execute([$key]);
    $row = $work->fetch(PDO::FETCH_ASSOC);
    desk_assert(is_array($row) && !empty($row['acknowledged_at']), 'manager Mine acknowledges the work row');
    desk_assert(is_array($row) && (int)$row['assigned_to_user_id'] === (int)$manager['id'], 'manager Mine assigns to the current user');
}

$baker = $db->query(
    "SELECT u.id, u.email, u.display_name
     FROM users u JOIN roles r ON r.id = u.role_id
     WHERE r.slug = 'baker' AND u.is_active = 1
     ORDER BY u.id ASC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$product = $db->query(
    'SELECT p.id, p.name, p.dough_type_id, dt.product_line_id
     FROM products p
     LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
     ORDER BY (dt.product_line_id IS NULL) ASC, p.id ASC
     LIMIT 1'
)->fetch(PDO::FETCH_ASSOC);
desk_assert(is_array($baker), 'test database has a baker user');
desk_assert(is_array($product), 'test database has a product');

if (is_array($baker) && is_array($product) && bakery_inventory_ready($db)) {
    $_SESSION['user_id'] = (int)$baker['id'];
    $_SESSION['user_email'] = (string)$baker['email'];
    $_SESSION['user_display_name'] = (string)$baker['display_name'];
    $_SESSION['user_role_slug'] = 'baker';
    $productId = (int)$product['id'];
    $lineId = (int)($product['product_line_id'] ?? 0);
    if (table_exists($db, 'baker_product_lines') && $lineId > 0) {
        $db->prepare('INSERT IGNORE INTO baker_product_lines (baker_user_id, product_line_id) VALUES (?, ?)')
            ->execute([(int)$baker['id'], $lineId]);
    }
    bakery_inventory_ensure_day($db, '2099-08-17', $productId);
    $db->prepare('UPDATE product_inventory_days SET available_quantity = 7 WHERE delivery_date = ? AND product_id = ?')
        ->execute(['2099-08-17', $productId]);
$qtyStmt = $db->prepare('SELECT available_quantity FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?');
    $qtyStmt->execute(['2099-08-17', $productId]);
    $qtyBefore = (int)$qtyStmt->fetchColumn();

    $noteBlocked = false;
    try {
        bakery_exception_desk_flag_shortage($db, '2099-08-17', $productId, '', (string)$product['name']);
    } catch (Throwable $e) {
        $noteBlocked = true;
    }
    desk_assert($noteBlocked, 'baker flag requires a note');

    bakery_exception_desk_flag_shortage($db, '2099-08-17', $productId, 'Short 4 loaves on the morning bake.', (string)$product['name']);
    $qtyStmt->execute(['2099-08-17', $productId]);
    $qtyAfter = (int)$qtyStmt->fetchColumn();
    desk_assert($qtyAfter === $qtyBefore, 'baker flag does not change available_quantity');
}

$recoveryHtml = bakery_exception_desk_recovery_card([
    'id' => 3,
    'customer_name' => 'Cafe Luna',
    'failure_reason' => 'access_issue',
    'workflow_state' => 'open',
    'active_driver_name' => 'Ana',
    'manager_note' => '',
    'customer_communication_status' => 'pending',
    'billing_handoff' => 'review_needed',
], [['id' => 2, 'name' => 'Ana']], '2099-08-17');
desk_assert(strpos($recoveryHtml, 'value="text_customer"') !== false, 'recovery card offers Text customer');
desk_assert(strpos($recoveryHtml, 'value="create_credit"') !== false, 'recovery card offers Create credit');
desk_assert(strpos($managerPage, 'value="text_customer"') !== false, 'Manager Mode desktop recovery offers Text customer');
desk_assert(strpos($managerPage, 'value="create_credit"') !== false, 'Manager Mode desktop recovery offers Create credit');

$_SESSION['user_role_slug'] = 'driver';
$_SESSION['user_driver_id'] = 1;
$driverApplyBlocked = false;
try {
    bakery_delivery_recovery_apply($db, 1, 'resolve', ['manager_note' => 'close it']);
} catch (Throwable $e) {
    $driverApplyBlocked = strpos($e->getMessage(), 'Only managers') !== false;
}
desk_assert($driverApplyBlocked, 'driver cannot complete recovery on the live apply path');
$driverBillBlocked = false;
try {
    bakery_delivery_recovery_apply($db, 1, 'update_handoffs', [
        'manager_note' => 'invoice it',
        'communication_status' => 'not_needed',
        'billing_handoff' => 'credit_issued',
    ]);
} catch (Throwable $e) {
    $driverBillBlocked = strpos($e->getMessage(), 'Only managers') !== false;
}
desk_assert($driverBillBlocked, 'driver cannot mark invoiced via recovery handoff');

echo "\n=== Stop closeout ===\n";
require_once $root . '/includes/stop_closeout.php';
require_once $root . '/complete_delivery.php';
desk_assert(strpos($managerPage, 'includes/stop_closeout.php') !== false, 'manager.php loads the close-out helper');
desk_assert(strpos($managerPage, 'stop_closeout_deliver') !== false, 'manager.php dispatch accepts delivered-as-planned');
desk_assert(strpos((string)file_get_contents($root . '/includes/exception_desk.php'), 'bakery_stop_closeout_section_html') !== false, 'the Exception Desk renders the close-out section');

$window = bakery_stop_closeout_window('2026-12-21');
desk_assert($window['end'] === '2026-12-20' && $window['start'] === '2026-12-14', 'the default window is yesterday and the 6 days before it');
desk_assert(bakery_stop_closeout_lookback_days() === 7, 'the lookback stays one constant, default 7');

$_SESSION['user_role_slug'] = 'manager';
$_SESSION['user_id'] = (int)($manager['id'] ?? 1);
$listToday = '2026-12-21';
$inWindow = '2026-12-20';
$tooOld = '2026-12-13';
$todayOpen = '2026-12-21';
$panId = (int)$db->query(
    "SELECT p.id FROM products p
     JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id
     WHERE LOWER(pl.name) = 'pan dulce' ORDER BY p.id LIMIT 1"
)->fetchColumn();
desk_assert($panId > 0, 'close-out fixtures have a pan dulce product');

$closePrefix = 'StopClose ';
$closeCustomers = [];
$closeDrivers = [];
$closeCleanup = static function () use ($db, $closePrefix, &$closeCustomers, &$closeDrivers): void {
    $names = $db->prepare('SELECT id FROM customers WHERE name LIKE ?');
    $names->execute([$closePrefix . '%']);
    $closeCustomers = array_map('intval', $names->fetchAll(PDO::FETCH_COLUMN));
    $driverNames = $db->prepare('SELECT id FROM drivers WHERE name LIKE ?');
    $driverNames->execute([$closePrefix . '%']);
    $closeDrivers = array_map('intval', $driverNames->fetchAll(PDO::FETCH_COLUMN));
    if ($closeCustomers !== []) {
        $in = implode(',', $closeCustomers);
        $orderIds = $db->query("SELECT id FROM daily_orders WHERE customer_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
        if ($orderIds) {
            $orderIn = implode(',', array_map('intval', $orderIds));
            $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ($orderIn)");
            $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($orderIn)");
            if (table_exists($db, 'delivery_recovery_cases')) {
                $db->exec("DELETE FROM delivery_recovery_cases WHERE daily_order_id IN ($orderIn)");
            }
            if (table_exists($db, 'operational_events')) {
                $db->exec("DELETE FROM operational_events WHERE daily_order_id IN ($orderIn) OR customer_id IN ($in)");
            }
            $db->exec("DELETE FROM daily_orders WHERE id IN ($orderIn)");
        }
        if (table_exists($db, 'route_carry_forwards')) {
            $db->exec("DELETE FROM route_carry_forwards WHERE customer_id IN ($in)");
        }
        if (table_exists($db, 'driver_photos')) {
            $db->exec("DELETE FROM driver_photos WHERE customer_id IN ($in)");
        }
        $db->exec("DELETE FROM customers WHERE id IN ($in)");
    }
    if ($closeDrivers !== []) {
        $driverIn = implode(',', $closeDrivers);
        $db->exec("DELETE FROM daily_order_assignments WHERE driver_id IN ($driverIn)");
        $db->exec("DELETE FROM drivers WHERE id IN ($driverIn)");
    }
};
register_shutdown_function($closeCleanup);
$closeCleanup();

$db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute([$closePrefix . 'Ana']);
$closeDriver = (int)$db->lastInsertId();
$insertCloseCustomer = static function (string $name) use ($db, $closePrefix): int {
    $db->prepare('INSERT INTO customers (name, zone, is_active, payment_collection) VALUES (?, ?, 1, ?)')
        ->execute([$closePrefix . $name, 'North Zone', 'cod']);
    return (int)$db->lastInsertId();
};
$closeRoute = [];
$insertCloseStop = static function (int $customerId, string $date, int $qty, float $price, string $status = 'pending') use ($db, $closeDriver, $panId, &$closeRoute): array {
    $closeRoute[$date] = (int)($closeRoute[$date] ?? 0) + 1;
    $db->prepare('INSERT INTO daily_orders (customer_id, order_date, driver_id, status, total_amount) VALUES (?, ?, ?, ?, ?)')
        ->execute([$customerId, $date, $closeDriver, 'pending', round($qty * $price, 2)]);
    $orderId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?)')
        ->execute([$orderId, $panId, $qty, $price, round($qty * $price, 2)]);
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([$orderId, $closeDriver, $date, $closeRoute[$date], $status]);
    return ['order_id' => $orderId, 'assignment_id' => (int)$db->lastInsertId()];
};

$keepStore = $insertCloseCustomer('Keep');
$keepStop = $insertCloseStop($keepStore, $inWindow, 6, 2.50);
$oldStore = $insertCloseCustomer('Too Old');
$insertCloseStop($oldStore, $tooOld, 3, 2.50);
$todayStore = $insertCloseCustomer('Still Today');
$insertCloseStop($todayStore, $todayOpen, 3, 2.50);
$creditStore = $insertCloseCustomer('Credit Pieces');
$creditStop = $insertCloseStop($creditStore, $inWindow, 6, 2.50);
if (column_exists($db, 'daily_order_items', 'is_store_credit')) {
    $creditProduct = (int)$db->query("SELECT id FROM products WHERE name = 'Store credit' LIMIT 1")->fetchColumn();
    if ($creditProduct <= 0) {
        $db->prepare('INSERT INTO products (name, price, description) VALUES (?, 0, ?)')
            ->execute(['Store credit', 'test credit']);
        $creditProduct = (int)$db->lastInsertId();
    }
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit)
         VALUES (?, ?, 2, 2.50, -5.00, 1)'
    )->execute([(int)$creditStop['order_id'], $creditProduct]);
}

$list = bakery_stop_closeout_list($db, $listToday);
desk_assert(!empty($list['available']), 'the 7-day close-out list is available');
$listedIds = [];
$listedPieces = [];
$listedDollars = [];
foreach ($list['days'] as $day) {
    foreach ($day['drivers'] as $driverRow) {
        foreach ($driverRow['stops'] as $stopRow) {
            $listedIds[] = (int)$stopRow['customer_id'];
            $listedPieces[(int)$stopRow['customer_id']] = (int)$stopRow['planned_pieces'];
            $listedDollars[(int)$stopRow['customer_id']] = (float)$stopRow['planned_dollars'];
        }
    }
}
desk_assert(in_array($keepStore, $listedIds, true), 'yesterday\'s unclosed stop is on the 7-day list');
desk_assert(!in_array($oldStore, $listedIds, true), 'a stop older than 7 days is not on the list');
desk_assert(!in_array($todayStore, $listedIds, true), 'today\'s open stop is not on the list');
desk_assert(($listedPieces[$keepStore] ?? 0) === 6, 'planned pieces are the goods count');
desk_assert(abs(($listedDollars[$keepStore] ?? 0) - 15.00) < 0.001, 'planned dollars are 6 x $2.50');
desk_assert(($listedPieces[$creditStore] ?? 0) === 6, 'a credit line does not add planned pieces');
desk_assert(abs(($listedDollars[$creditStore] ?? 0) - 15.00) < 0.001, 'a credit line does not change planned goods dollars');

$html = bakery_exception_desk_manager_markup($db, $listToday, [], [
    'recovery_cases' => [],
    'untriaged' => [],
    'drivers' => [],
]);
desk_assert(strpos($html, 'stop-closeout') !== false, 'manager desk markup includes the close-out section');
desk_assert(strpos($html, 'stop_closeout_deliver') !== false, 'each stop has a delivered-as-planned button');
desk_assert(strpos($html, 'stop_closeout_fail') !== false, 'each stop has a not-delivered button');
desk_assert(strpos($html, 'stop_closeout_carry') !== false, 'a pan dulce stop has a carry button');
desk_assert(stripos($html, 'bulk') === false, 'close-out markup has no bulk confirm');
desk_assert(strpos($html, 'name="amount_collected"') !== false, 'a COD stop asks for cash collected');

$deliverStore = $insertCloseCustomer('Deliver COD');
$deliverStop = $insertCloseStop($deliverStore, $inWindow, 6, 2.50);
$delivered = bakery_stop_closeout_deliver($db, (int)$deliverStop['assignment_id'], [
    'amount_collected' => '15.00',
    'proof_skip_reason' => 'camera_broken',
]);
$saved = $db->prepare('SELECT delivered_pieces, credits_taken_back, amount_collected, status FROM daily_orders WHERE id = ?');
$saved->execute([(int)$deliverStop['order_id']]);
$savedRow = $saved->fetch(PDO::FETCH_ASSOC) ?: [];
desk_assert((int)($savedRow['delivered_pieces'] ?? 0) === 6, 'delivered-as-planned writes the 6 goods pieces');
desk_assert((int)($savedRow['credits_taken_back'] ?? -1) === 0, 'delivered-as-planned writes 0 credits');
desk_assert(abs((float)($savedRow['amount_collected'] ?? 0) - 15.00) < 0.001, 'delivered-as-planned writes the COD cash');
desk_assert((string)($savedRow['status'] ?? '') === 'delivered', 'delivered-as-planned marks the order delivered');
desk_assert((int)($delivered['delivered_pieces'] ?? 0) === 6, 'the confirm result reports 6 pieces');

$failStore = $insertCloseCustomer('Need Reason');
$failStop = $insertCloseStop($failStore, $inWindow, 4, 2.50);
$reasonBlocked = false;
try {
    bakery_stop_closeout_fail($db, (int)$failStop['assignment_id'], ['reason_code' => '', 'manager_note' => '']);
} catch (Throwable $e) {
    $reasonBlocked = true;
}
desk_assert($reasonBlocked, 'not-delivered needs a reason');
$otherBlocked = false;
try {
    bakery_stop_closeout_fail($db, (int)$failStop['assignment_id'], ['reason_code' => 'other', 'manager_note' => '']);
} catch (Throwable $e) {
    $otherBlocked = true;
}
desk_assert($otherBlocked, 'Other needs a note');
$failResult = bakery_stop_closeout_fail($db, (int)$failStop['assignment_id'], [
    'reason_code' => 'access_issue',
    'manager_note' => 'Gate locked',
]);
$failStatus = $db->prepare('SELECT delivery_status FROM daily_order_assignments WHERE id = ?');
$failStatus->execute([(int)$failStop['assignment_id']]);
desk_assert((string)$failStatus->fetchColumn() === 'failed', 'not-delivered marks the assignment failed');
desk_assert((string)($failResult['failure_reason'] ?? '') === 'access_issue', 'not-delivered stores the chosen reason');

$carryStore = $insertCloseCustomer('Carry Now');
$carryStop = $insertCloseStop($carryStore, $inWindow, 5, 2.25);
$carried = bakery_stop_closeout_carry($db, (int)$carryStop['assignment_id'], (int)($manager['id'] ?? 1));
$carryTarget = (string)($carried['target_date'] ?? '');
$carryCount = $db->prepare(
    'SELECT COUNT(*) FROM daily_order_assignments doa
     JOIN daily_orders dor ON dor.id = doa.daily_order_id
     WHERE dor.customer_id = ? AND doa.delivery_date = ?'
);
$carryCount->execute([$carryStore, $carryTarget]);
desk_assert($carryTarget !== '' && (int)$carryCount->fetchColumn() === 1, 'carry places the pan stop at once');
$carryRow = bakery_pan_carry_find($db, $inWindow, $carryStore);
desk_assert(is_array($carryRow) && (string)($carryRow['outcome'] ?? '') !== 'requested', 'the carry is placed, not left as a request');

$_SESSION['user_role_slug'] = 'driver';
$driverBlocked = false;
$driverCode = 0;
try {
    bakery_stop_closeout_handle_post($db, [
        'manager_mutation' => 'stop_closeout_deliver',
        'assignment_id' => (int)$keepStop['assignment_id'],
        'proof_skip_reason' => 'other',
        'amount_collected' => '15.00',
    ]);
} catch (Throwable $e) {
    $driverBlocked = true;
    $driverCode = (int)$e->getCode();
}
desk_assert($driverBlocked && $driverCode === 403, 'a driver role gets 403');
$_SESSION['user_role_slug'] = 'manager';

$after = bakery_stop_closeout_list($db, $listToday);
$afterIds = [];
foreach ($after['days'] as $day) {
    foreach ($day['drivers'] as $driverRow) {
        foreach ($driverRow['stops'] as $stopRow) {
            $afterIds[] = (int)$stopRow['assignment_id'];
        }
    }
}
desk_assert(!in_array((int)$deliverStop['assignment_id'], $afterIds, true), 'a delivered stop leaves the unclosed list');
desk_assert(!in_array((int)$failStop['assignment_id'], $afterIds, true), 'a not-delivered stop leaves the unclosed list');
desk_assert(!in_array((int)$carryStop['assignment_id'], $afterIds, true), 'a carried stop leaves the unclosed list');

echo "\nException desk tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
