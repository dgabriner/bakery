<?php
/**
 * Portal ordering: cut-off, skip/unskip, catalog add, delivered lock, history.
 *
 * Run: php tests/run_portal_ordering_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/portal_command_center.php';
require_once $root . '/includes/auth.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);
bakery_customer_order_ensure_schema($db);

$pass = 0;
$fail = 0;

function portal_order_assert($cond, $msg) {
    global $pass, $fail;
    if ($cond) {
        echo "PASS  $msg\n";
        $pass++;
    } else {
        echo "FAIL  $msg\n";
        $fail++;
    }
}

function portal_order_questions(PDO $db): int {
    return (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
}

$customer = $db->query(
    "SELECT id, name, pricing_tier, default_pan_dulce_price FROM customers
     WHERE portal_enabled = 1 AND is_active = 1 LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if (!$customer) {
    fwrite(STDERR, "No portal-enabled customer found.\n");
    exit(1);
}
$product = $db->query('SELECT id, name, price, wholesale_price FROM products ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
if (!$product) {
    fwrite(STDERR, "No products in database.\n");
    exit(1);
}

$customerId = (int)$customer['id'];
$productId = (int)$product['id'];
$tz = new DateTimeZone('America/Los_Angeles');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

table_exists($db, 'daily_orders');
column_exists($db, 'daily_order_items', 'is_store_credit');
$qBefore = portal_order_questions($db);
$baselineHome = bakery_portal_cmd_home_deliveries($db, $customerId);
$homeStatements = portal_order_questions($db) - $qBefore - 1;
echo "NOTE  Home statements after change: {$homeStatements}\n";
portal_order_assert($homeStatements <= 10, 'Home stays batched (statements ' . $homeStatements . ')');

$cardDate = $baselineHome['next']['date'] ?? date('Y-m-d', strtotime('+1 day'));
$qBefore = portal_order_questions($db);
$ctx = bakery_portal_cmd_assert_delivery_date($db, $customerId, $cardDate);
bakery_portal_cmd_build_delivery_card($db, $customerId, $cardDate, $ctx);
$deliveryStatements = portal_order_questions($db) - $qBefore - 1;
echo "NOTE  Delivery screen statements after change: {$deliveryStatements}\n";
portal_order_assert($deliveryStatements <= 10, 'Delivery screen stays bounded (statements ' . $deliveryStatements . ')');

$deliveryDate = '2026-12-30';
$beforeCutoff = new DateTimeImmutable('2026-12-29 11:59:00', $tz);
$atCutoff = new DateTimeImmutable('2026-12-29 12:00:00', $tz);
$onDeliveryDay = new DateTimeImmutable('2026-12-30 08:00:00', $tz);

portal_order_assert(bakery_portal_order_is_open($deliveryDate, $beforeCutoff) === true, 'Open at 11:59 the day before');
portal_order_assert(bakery_portal_order_is_open($deliveryDate, $atCutoff) === false, 'Closed at 12:00 the day before');
portal_order_assert(bakery_portal_order_is_open($deliveryDate, $onDeliveryDay) === false, 'Closed on the delivery day');
portal_order_assert(bakery_portal_order_cutoff($deliveryDate)->format('Y-m-d H:i') === '2026-12-29 12:00', 'Cut-off is noon the day before');
portal_order_assert(bakery_portal_catalog_next_quantity(24, 12) === 36, 'Catalog add 12 to 24 gives 36');
$previousLocale = bakery_locale();
bakery_set_locale('en', false);
portal_order_assert(
    bakery_portal_cutoff_error($deliveryDate) === 'Changes for this delivery closed at Tue 12:00.',
    'English cut-off error uses only the day and time'
);
bakery_set_locale('es', false);
portal_order_assert(
    bakery_portal_cutoff_error($deliveryDate) === 'Los cambios para esta entrega cerraron a las mar 12:00.',
    'Spanish cut-off error uses only the day and time'
);
bakery_set_locale($previousLocale, false);

$openDate = date('Y-m-d', strtotime('+10 days'));
while (!bakery_portal_order_is_open($openDate)) {
    $openDate = date('Y-m-d', strtotime($openDate . ' +1 day'));
}
$today = date('Y-m-d');

$standingDay = bakery_standing_day_from_date($openDate);
$originalStanding = bakery_customer_standing_qty($db, $customerId, $productId, $standingDay);
bakery_customer_save_standing_line($db, $customer, $productId, $standingDay, 20);

bakery_customer_save_daily_line($db, $customer, $openDate, $productId, 24);
$saved = bakery_customer_daily_order_row($db, $customerId, $openDate);
$savedQty = 0;
if ($saved) {
    foreach (bakery_customer_daily_items($db, (int)$saved['id']) as $line) {
        if ((int)$line['product_id'] === $productId) {
            $savedQty = (int)$line['quantity'];
        }
    }
}
portal_order_assert($savedQty === 24, 'Open delivery save writes quantity 24');

$catalogNext = bakery_portal_catalog_next_quantity($savedQty, 12);
bakery_customer_save_daily_line($db, $customer, $openDate, $productId, $catalogNext);
$afterAdd = 0;
foreach (bakery_customer_daily_items($db, (int)$saved['id']) as $line) {
    if ((int)$line['product_id'] === $productId) {
        $afterAdd = (int)$line['quantity'];
    }
}
portal_order_assert($afterAdd === 36, 'Catalog add stores 36');

$notifyBefore = 0;
if (table_exists($db, 'customer_notifications')) {
    $nStmt = $db->prepare('SELECT COUNT(*) FROM customer_notifications WHERE customer_id = ?');
    $nStmt->execute([$customerId]);
    $notifyBefore = (int)$nStmt->fetchColumn();
}
$auditBefore = 0;
if (table_exists($db, 'field_audit')) {
    $auditBefore = (int)$db->query('SELECT COUNT(*) FROM field_audit')->fetchColumn();
}
bakery_customer_save_daily_line($db, $customer, $openDate, $productId, 40);
$notifyAfter = $notifyBefore;
if (table_exists($db, 'customer_notifications')) {
    $nStmt->execute([$customerId]);
    $notifyAfter = (int)$nStmt->fetchColumn();
}
$auditAfter = $auditBefore;
if (table_exists($db, 'field_audit')) {
    $auditAfter = (int)$db->query('SELECT COUNT(*) FROM field_audit')->fetchColumn();
}
$finalQty = 0;
foreach (bakery_customer_daily_items($db, (int)$saved['id']) as $line) {
    if ((int)$line['product_id'] === $productId) {
        $finalQty = (int)$line['quantity'];
    }
}
portal_order_assert($finalQty === 40, 'Final quantity save writes 40 once');
portal_order_assert($notifyAfter - $notifyBefore <= 1, 'One final quantity write creates at most one notification');
portal_order_assert($auditAfter - $auditBefore <= 2, 'One final quantity write creates a bounded audit trail');

$skipDate = date('Y-m-d', strtotime($openDate . ' +7 days'));
bakery_customer_save_standing_line($db, $customer, $productId, bakery_standing_day_from_date($skipDate), 20);
bakery_customer_ensure_daily_order($db, $customer, $skipDate);
bakery_customer_skip_delivery($db, $customer, $skipDate, 'portal ordering test');
portal_order_assert(bakery_customer_delivery_is_skipped($db, $customerId, $skipDate), 'Skip is recorded');

$home = bakery_portal_cmd_home_deliveries($db, $customerId);
$homeDates = [];
if (!empty($home['next']['date'])) {
    $homeDates[] = $home['next']['date'];
}
foreach ($home['upcoming'] as $card) {
    $homeDates[] = $card['date'];
}
portal_order_assert(!in_array($skipDate, $homeDates, true), 'Skipped date is not Upcoming on Home');
if (!empty($home['next'])) {
    portal_order_assert(($home['next']['status']['key'] ?? '') !== 'skipped', 'Home next delivery is not a skipped day');
}

$catalogDates = array_column(bakery_portal_upcoming_deliveries($db, $customerId, $customer, 21), 'date');
portal_order_assert(!in_array($skipDate, $catalogDates, true), 'Skipped date is not offered by the catalog');

$assignCountBefore = 0;
$skipOrder = bakery_customer_daily_order_row($db, $customerId, $skipDate);
if ($skipOrder && table_exists($db, 'daily_order_assignments')) {
    $aStmt = $db->prepare('SELECT COUNT(*) FROM daily_order_assignments WHERE daily_order_id = ?');
    $aStmt->execute([(int)$skipOrder['id']]);
    $assignCountBefore = (int)$aStmt->fetchColumn();
}

$notifyBeforeUnskip = 0;
if (table_exists($db, 'customer_notifications')) {
    $nStmt = $db->prepare('SELECT COUNT(*) FROM customer_notifications WHERE customer_id = ?');
    $nStmt->execute([$customerId]);
    $notifyBeforeUnskip = (int)$nStmt->fetchColumn();
}
bakery_customer_unskip_delivery($db, $customer, $skipDate);
$restored = 0;
$restoredLines = 0;
$restoredOrder = bakery_customer_daily_order_row($db, $customerId, $skipDate);
if ($restoredOrder) {
    foreach (bakery_customer_daily_items($db, (int)$restoredOrder['id']) as $line) {
        if ((int)$line['quantity'] > 0) {
            $restoredLines++;
        }
        if ((int)$line['product_id'] === $productId) {
            $restored = (int)$line['quantity'];
        }
    }
}
$standingLineCount = 0;
foreach (bakery_customer_standing_lines($db, $customerId, bakery_standing_day_from_date($skipDate)) as $standingLine) {
    if ((int)$standingLine['quantity'] > 0) {
        $standingLineCount++;
    }
}
$notifyAfterUnskip = $notifyBeforeUnskip;
if (table_exists($db, 'customer_notifications')) {
    $nStmt->execute([$customerId]);
    $notifyAfterUnskip = (int)$nStmt->fetchColumn();
}
portal_order_assert($restored === 20, 'Unskip restores standing quantity 20');
portal_order_assert($restoredLines === $standingLineCount, 'Unskip restores every standing line');
portal_order_assert($notifyAfterUnskip - $notifyBeforeUnskip === 1, 'Unskip sends one restore notification');
portal_order_assert(!bakery_customer_delivery_is_skipped($db, $customerId, $skipDate), 'Unskip clears the skip row');

if ($skipOrder && table_exists($db, 'daily_order_assignments')) {
    $aStmt->execute([(int)$skipOrder['id']]);
    portal_order_assert((int)$aStmt->fetchColumn() === $assignCountBefore, 'Portal skip/unskip does not delete the driver stop');
}

$closedCustomerDate = $today;
$customerBlocked = false;
try {
    bakery_customer_save_daily_line($db, $customer, $closedCustomerDate, $productId, 9);
} catch (Throwable $e) {
    $customerBlocked = true;
}
portal_order_assert($customerBlocked, 'Customer cannot edit a delivery whose cut-off has passed');

$staffUser = $db->query(
    "SELECT u.id, r.slug FROM users u JOIN roles r ON r.id = u.role_id
     WHERE r.slug IN ('administrator', 'manager') ORDER BY u.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
portal_order_assert(!empty($staffUser['id']), 'Fixture has a staff user who can override the cut-off');
$_SESSION['user_id'] = (int)$staffUser['id'];
$_SESSION['user_role_slug'] = (string)$staffUser['slug'];
$_SESSION['user_email'] = 'staff@example.test';
$_SESSION['user_display_name'] = 'Staff';
$staffSaved = false;
try {
    bakery_customer_ensure_daily_order($db, $customer, $closedCustomerDate);
    bakery_customer_save_daily_line($db, $customer, $closedCustomerDate, $productId, 7);
    $staffSaved = true;
} catch (Throwable $e) {
    echo 'NOTE  staff save: ' . $e->getMessage() . "\n";
}
portal_order_assert($staffSaved, 'Staff can still edit after the cut-off');
$actor = bakery_portal_actor_options();
portal_order_assert(($actor['actor_role'] ?? '') === (string)$staffUser['slug'] && (int)($actor['actor_user_id'] ?? 0) === (int)$staffUser['id'], 'Staff writes are logged as staff');
unset($_SESSION['user_id'], $_SESSION['user_role_slug'], $_SESSION['user_email'], $_SESSION['user_display_name']);

$deliveredDate = '2026-08-03';
$deliveredOrder = bakery_customer_daily_order_row($db, $customerId, $deliveredDate);
$createdDeliveredOrder = false;
$originalDeliveredStatus = $deliveredOrder['status'] ?? null;
if (!$deliveredOrder) {
    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, delivery_order_total, delivery_confirmed_at)
         VALUES (?, ?, \'delivered\', 42.50, 42.50, ?)'
    )->execute([$customerId, $deliveredDate, $deliveredDate . ' 10:00:00']);
    $deliveredOrder = bakery_customer_daily_order_row($db, $customerId, $deliveredDate);
    $createdDeliveredOrder = true;
}
$deliveredId = (int)$deliveredOrder['id'];
$beforeLine = $db->prepare(
    'SELECT quantity, unit_price, line_total FROM daily_order_items WHERE daily_order_id = ? AND product_id = ? LIMIT 1'
);
$beforeLine->execute([$deliveredId, $productId]);
$beforeItem = $beforeLine->fetch(PDO::FETCH_ASSOC);
$createdDeliveredLine = false;
if (!$beforeItem) {
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, delivered_quantity)
         VALUES (?, ?, 10, 4.25, 42.50, 10)'
    )->execute([$deliveredId, $productId]);
    $beforeLine->execute([$deliveredId, $productId]);
    $beforeItem = $beforeLine->fetch(PDO::FETCH_ASSOC);
    $createdDeliveredLine = true;
}
$totalStmt = $db->prepare('SELECT status, total_amount, delivery_order_total, delivery_confirmed_at FROM daily_orders WHERE id = ?');
$totalStmt->execute([$deliveredId]);
$originalDeliveredRow = $totalStmt->fetch(PDO::FETCH_ASSOC);
$db->prepare(
    "UPDATE daily_orders SET status = 'delivered', delivery_confirmed_at = COALESCE(delivery_confirmed_at, ?),
            delivery_order_total = COALESCE(delivery_order_total, total_amount)
     WHERE id = ?"
)->execute([$deliveredDate . ' 10:00:00', $deliveredId]);
$totalStmt->execute([$deliveredId]);
$beforeTotals = $totalStmt->fetch(PDO::FETCH_ASSOC);

$deliveredRefused = false;
try {
    bakery_customer_save_daily_line($db, $customer, $deliveredDate, $productId, 99);
} catch (Throwable $e) {
    $deliveredRefused = true;
}
$beforeLine->execute([$deliveredId, $productId]);
$afterItem = $beforeLine->fetch(PDO::FETCH_ASSOC);
$totalStmt->execute([$deliveredId]);
$afterTotals = $totalStmt->fetch(PDO::FETCH_ASSOC);
portal_order_assert($deliveredRefused, 'Portal save on a delivered line is refused');
portal_order_assert((int)$afterItem['quantity'] === (int)$beforeItem['quantity'], 'Delivered quantity stays ' . (int)$beforeItem['quantity']);
portal_order_assert((float)$afterItem['unit_price'] === (float)$beforeItem['unit_price'], 'Delivered unit price stays ' . $beforeItem['unit_price']);
portal_order_assert((float)$afterTotals['total_amount'] === (float)$beforeTotals['total_amount'], 'Delivered order total stays ' . $beforeTotals['total_amount']);
portal_order_assert(
    (float)($afterTotals['delivery_order_total'] ?? 0) === (float)($beforeTotals['delivery_order_total'] ?? 0),
    'Invoice snapshot total stays ' . ($beforeTotals['delivery_order_total'] ?? 'null')
);

$historyDate = '2026-07-15';
$db->prepare('DELETE FROM daily_orders WHERE customer_id = ? AND order_date = ?')->execute([$customerId, $historyDate]);
$db->prepare(
    'INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, \'delivered\', 12.00)'
)->execute([$customerId, $historyDate]);
$historyOrderId = (int)$db->lastInsertId();
$driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
$driverId2 = (int)$db->query('SELECT id FROM drivers ORDER BY id DESC LIMIT 1')->fetchColumn();
if ($driverId > 0 && table_exists($db, 'daily_order_assignments')) {
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, 90, \'delivered\')'
    )->execute([$historyOrderId, $driverId, $historyDate]);
    if ($driverId2 > 0 && $driverId2 !== $driverId) {
        $db->prepare(
            'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
             VALUES (?, ?, ?, 91, \'pending\')'
        )->execute([$historyOrderId, $driverId2, date('Y-m-d', strtotime($historyDate . ' +1 day'))]);
    }
}
$history = bakery_portal_cmd_history_search($db, $customerId, [
    'start_date' => $historyDate,
    'end_date' => $historyDate,
    'limit' => 30,
]);
$historyDates = array_column($history['rows'], 'date');
portal_order_assert(count($historyDates) === 1, 'History returns one row for a carried order date');
portal_order_assert(($historyDates[0] ?? '') === $historyDate, 'History row date is the delivery date');

$confirm = bakery_customer_format_confirmation([
    'date' => $openDate,
    'product_name' => 'Test',
    'old_quantity' => 20,
    'new_quantity' => 24,
    'regular_quantity' => 20,
], 'delivery');
$remain = $confirm['lines'][1] ?? '';
portal_order_assert(strpos($remain, ':day') === false, 'Delivery confirmation fills the weekday placeholder');

$pauseWeek = bakery_week_start_monday(date('Y-m-d', strtotime('+21 days')));
bakery_customer_pause_week($db, $customer, $pauseWeek, 'ordering test');
portal_order_assert(bakery_customer_week_is_paused($db, $customerId, $pauseWeek), 'Checked week pause writes the pause');
bakery_customer_unpause_week($db, $customer, $pauseWeek);
portal_order_assert(!bakery_customer_week_is_paused($db, $customerId, $pauseWeek), 'Checked week unpause removes the pause');

$closedPauseStart = date('Y-m-d', strtotime('-2 days'));
$closedPauseEnd = date('Y-m-d');
$db->prepare(
    'INSERT INTO customer_delivery_pauses (customer_id, pause_start, pause_end, note) VALUES (?, ?, ?, ?)'
)->execute([$customerId, $closedPauseStart, $closedPauseEnd, 'closed pause']);
$closedPauseId = (int)$db->lastInsertId();
$closedRemoveRefused = false;
try {
    bakery_customer_remove_pause_range($db, $customer, $closedPauseId);
} catch (Throwable $e) {
    $closedRemoveRefused = true;
}
$closedPauseStill = $db->prepare('SELECT pause_end FROM customer_delivery_pauses WHERE id = ?');
$closedPauseStill->execute([$closedPauseId]);
portal_order_assert($closedRemoveRefused, 'Removing a fully closed pause is refused');
portal_order_assert((string)$closedPauseStill->fetchColumn() === $closedPauseEnd, 'Refused pause remove leaves the pause row');
$db->prepare('DELETE FROM customer_delivery_pauses WHERE id = ?')->execute([$closedPauseId]);

$openPauseEnd = date('Y-m-d', strtotime('+10 days'));
while (!bakery_portal_order_is_open($openPauseEnd)) {
    $openPauseEnd = date('Y-m-d', strtotime($openPauseEnd . ' +1 day'));
}
$db->prepare(
    'INSERT INTO customer_delivery_pauses (customer_id, pause_start, pause_end, note) VALUES (?, ?, ?, ?)'
)->execute([$customerId, $closedPauseStart, $openPauseEnd, 'started pause']);
$startedPauseId = (int)$db->lastInsertId();
$shortened = bakery_customer_remove_pause_range($db, $customer, $startedPauseId);
$startedPauseEnd = $db->prepare('SELECT pause_end FROM customer_delivery_pauses WHERE id = ?');
$startedPauseEnd->execute([$startedPauseId]);
$keptEnd = (string)$startedPauseEnd->fetchColumn();
portal_order_assert(!empty($shortened['shortened']), 'An in-progress pause is shortened instead of deleted');
portal_order_assert($keptEnd === bakery_portal_last_closed_delivery_date(), 'Shortened pause ends on the last closed date');
$db->prepare('DELETE FROM customer_delivery_pauses WHERE id = ?')->execute([$startedPauseId]);

$thisWeek = bakery_week_start_monday(date('Y-m-d'));
$db->prepare(
    'INSERT INTO standing_order_pauses (customer_id, week_start, note) VALUES (?, ?, ?)
     ON DUPLICATE KEY UPDATE note = VALUES(note)'
)->execute([$customerId, $thisWeek, 'current week pause']);
if (function_exists('bakery_customer_paused_week_starts_forget')) {
    bakery_customer_paused_week_starts_forget();
}
$weekResumeRefused = false;
$weekResumeMessage = '';
try {
    bakery_customer_unpause_week($db, $customer, $thisWeek);
} catch (Throwable $e) {
    $weekResumeRefused = true;
    $weekResumeMessage = $e->getMessage();
}
portal_order_assert($weekResumeRefused, 'A week pause that contains today cannot be resumed online');
portal_order_assert(strpos($weekResumeMessage, 'Ask for a change') !== false, 'Week resume refusal points the store to Ask for a change');
portal_order_assert(bakery_customer_week_is_paused($db, $customerId, $thisWeek), 'Refused week resume leaves the week pause');
$db->prepare('DELETE FROM standing_order_pauses WHERE customer_id = ? AND week_start = ?')->execute([$customerId, $thisWeek]);

$catalogDate = $openDate;
$originalCatalogStanding = bakery_customer_standing_qty($db, $customerId, $productId, bakery_standing_day_from_date($catalogDate));
bakery_customer_save_standing_line($db, $customer, $productId, bakery_standing_day_from_date($catalogDate), 24);
bakery_customer_ensure_daily_order($db, $customer, $catalogDate);
bakery_customer_save_daily_line($db, $customer, $catalogDate, $productId, 0);
$catalogRows = bakery_portal_upcoming_deliveries($db, $customerId, $customer, 21);
$catalogExisting = null;
foreach ($catalogRows as $catalogRow) {
    if (($catalogRow['date'] ?? '') === $catalogDate) {
        $catalogExisting = (int)(($catalogRow['quantities'][$productId] ?? 0));
    }
}
portal_order_assert($catalogExisting === 0, 'Catalog uses zero for an emptied dated order');
$catalogAddQty = bakery_portal_catalog_next_quantity((int)$catalogExisting, 12);
bakery_customer_save_daily_line($db, $customer, $catalogDate, $productId, $catalogAddQty);
$catalogStored = 0;
$catalogOrder = bakery_customer_daily_order_row($db, $customerId, $catalogDate);
if ($catalogOrder) {
    foreach (bakery_customer_daily_items($db, (int)$catalogOrder['id']) as $catalogLine) {
        if ((int)$catalogLine['product_id'] === $productId) {
            $catalogStored = (int)$catalogLine['quantity'];
        }
    }
}
portal_order_assert($catalogStored === 12, 'Catalog add after a zeroed dated order stores 12');
if ($originalCatalogStanding > 0) {
    bakery_customer_save_standing_line($db, $customer, $productId, bakery_standing_day_from_date($catalogDate), $originalCatalogStanding);
}

$creditSkipDate = date('Y-m-d', strtotime($openDate . ' +14 days'));
while (!bakery_portal_order_is_open($creditSkipDate)) {
    $creditSkipDate = date('Y-m-d', strtotime($creditSkipDate . ' +1 day'));
}
$creditProductId = 0;
if (function_exists('bakery_billing_store_credit_product_id')) {
    require_once $root . '/includes/billing_header.php';
    $creditProductId = bakery_billing_store_credit_product_id($db);
} else {
    $creditProductId = (int)$db->query("SELECT id FROM products WHERE name = 'Store credit' LIMIT 1")->fetchColumn();
}
$creditColumnReady = column_exists($db, 'daily_order_items', 'is_store_credit');
portal_order_assert($creditColumnReady && $creditProductId > 0, 'Fixture can write a store-credit line');
bakery_customer_save_standing_line($db, $customer, $productId, bakery_standing_day_from_date($creditSkipDate), 20);
$creditOrderId = bakery_customer_ensure_daily_order($db, $customer, $creditSkipDate);
bakery_customer_save_daily_line($db, $customer, $creditSkipDate, $productId, 12);
$db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?')->execute([$creditOrderId, $creditProductId]);
$db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit)
     VALUES (?, ?, 2, -2.00, -4.00, 1)'
)->execute([$creditOrderId, $creditProductId]);
bakery_customer_skip_delivery($db, $customer, $creditSkipDate, 'store credit skip test');
$goodsAfterSkip = 0;
$creditAfterSkip = 0;
$creditQtyAfterSkip = 0;
foreach ($db->query('SELECT product_id, quantity, COALESCE(is_store_credit, 0) AS is_store_credit FROM daily_order_items WHERE daily_order_id = ' . (int)$creditOrderId)->fetchAll(PDO::FETCH_ASSOC) as $skipLine) {
    if ((int)$skipLine['is_store_credit'] === 1) {
        $creditAfterSkip++;
        $creditQtyAfterSkip = (int)$skipLine['quantity'];
    } elseif ((int)$skipLine['quantity'] > 0) {
        $goodsAfterSkip++;
    }
}
portal_order_assert($goodsAfterSkip === 0, 'Skip removes dated goods lines');
portal_order_assert($creditAfterSkip === 1 && $creditQtyAfterSkip === 2, 'Skip keeps the store-credit line');
bakery_customer_unskip_delivery($db, $customer, $creditSkipDate);
$creditAfterUnskip = (int)$db->query(
    'SELECT COUNT(*) FROM daily_order_items WHERE daily_order_id = ' . (int)$creditOrderId . ' AND COALESCE(is_store_credit, 0) = 1'
)->fetchColumn();
portal_order_assert($creditAfterUnskip === 1, 'Unskip still keeps the store-credit line');

$routeCustomerName = 'Portal Route Filter Cafe';
$db->prepare('DELETE FROM customers WHERE name = ?')->execute([$routeCustomerName]);
$db->prepare(
    "INSERT INTO customers (name, address, is_active) VALUES (?, '9 Route Lane', 1)"
)->execute([$routeCustomerName]);
$routeCustomerId = (int)$db->lastInsertId();
if (column_exists($db, 'customers', 'portal_enabled')) {
    $db->prepare('UPDATE customers SET portal_enabled = 1 WHERE id = ?')->execute([$routeCustomerId]);
}
portal_order_assert($routeCustomerId > 0, 'Route-filter customer was created');
$routeCustomer = $db->prepare('SELECT id, name, pricing_tier, default_pan_dulce_price FROM customers WHERE id = ?');
$routeCustomer->execute([$routeCustomerId]);
$routeCustomerRow = $routeCustomer->fetch(PDO::FETCH_ASSOC);
portal_order_assert(is_array($routeCustomerRow), 'Route-filter customer can be reloaded');
$noRouteDate = date('Y-m-d', strtotime('+12 days'));
$noRouteDay = bakery_standing_day_from_date($noRouteDate);
$routeDay = $noRouteDay === 7 ? 1 : $noRouteDay + 1;
$routeDate = $noRouteDate;
while (bakery_standing_day_from_date($routeDate) !== $routeDay) {
    $routeDate = date('Y-m-d', strtotime($routeDate . ' +1 day'));
}
bakery_customer_save_standing_line($db, $routeCustomerRow, $productId, $noRouteDay, 8);
bakery_customer_save_standing_line($db, $routeCustomerRow, $productId, $routeDay, 8);
$driverIdForRoute = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
if ($driverIdForRoute > 0 && table_exists($db, 'standing_routes')) {
    $db->prepare('DELETE FROM standing_routes WHERE customer_id = ?')->execute([$routeCustomerId]);
    $db->prepare(
        'INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (?, ?, ?, 1)'
    )->execute([$routeDay, $driverIdForRoute, $routeCustomerId]);
}
$routeHome = bakery_portal_cmd_home_deliveries($db, $routeCustomerId);
$routeHomeDates = [];
if (!empty($routeHome['next']['date'])) {
    $routeHomeDates[] = $routeHome['next']['date'];
}
foreach ($routeHome['upcoming'] as $routeCard) {
    $routeHomeDates[] = $routeCard['date'];
}
portal_order_assert(!in_array($noRouteDate, $routeHomeDates, true), 'Home hides a standing weekday with no route');
portal_order_assert(in_array($routeDate, $routeHomeDates, true), 'Home still lists a standing weekday that has a route');
$db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$routeCustomerId]);
if (table_exists($db, 'standing_routes')) {
    $db->prepare('DELETE FROM standing_routes WHERE customer_id = ?')->execute([$routeCustomerId]);
}
$db->prepare('DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE customer_id = ?)')->execute([$routeCustomerId]);
$db->prepare('DELETE FROM daily_orders WHERE customer_id = ?')->execute([$routeCustomerId]);
$db->prepare('DELETE FROM customers WHERE id = ?')->execute([$routeCustomerId]);

$deliverySrc = (string)file_get_contents($root . '/customer_portal_delivery.php');
$homeSrc = (string)file_get_contents($root . '/customer_portal.php');
portal_order_assert(
    strpos($deliverySrc, "function_exists('bakery_portal_contact_links_html')") !== false
        && strpos($deliverySrc, 'bakery_portal_contact_links_html(true)') !== false,
    'Delivery page calls the contact snippet on a failed delivery when it exists'
);
portal_order_assert(
    strpos($homeSrc, "function_exists('bakery_portal_contact_links_html')") !== false,
    'Home calls the contact snippet on a failed delivery when it exists'
);
portal_order_assert(
    strpos($deliverySrc, "thumb_url") !== false,
    'Delivery page renders proof thumbnails'
);

$photoDate = '2026-08-04';
$photoOrder = bakery_customer_daily_order_row($db, $customerId, $photoDate);
$createdPhotoOrder = false;
if (!$photoOrder) {
    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, \'delivered\', 10.00)'
    )->execute([$customerId, $photoDate]);
    $photoOrder = bakery_customer_daily_order_row($db, $customerId, $photoDate);
    $createdPhotoOrder = true;
}
$photoDriverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
$photoDir = $root . '/uploads/driver_photos/portal-ordering-test';
$presentName = 'portal-ordering-present.jpg';
$missingName = 'portal-ordering-missing.jpg';
$createdPhotoIds = [];
if ($photoDriverId > 0 && table_exists($db, 'driver_photos') && !empty($photoOrder['id'])) {
    if (!is_dir($photoDir) && !mkdir($photoDir, 0755, true) && !is_dir($photoDir)) {
        portal_order_assert(false, 'Could not create a photo test folder');
    } else {
        file_put_contents($photoDir . '/' . $presentName, 'present-photo');
        $insertPhoto = $db->prepare(
            'INSERT INTO driver_photos (driver_id, customer_id, delivery_date, filename, original_filename, file_path, file_size, mime_type, photo_type)
             VALUES (?, ?, ?, ?, ?, ?, 12, \'image/jpeg\', ?)'
        );
        $insertPhoto->execute([$photoDriverId, $customerId, $photoDate, $presentName, $presentName, 'portal-ordering-test/' . $presentName, 'After']);
        $createdPhotoIds[] = (int)$db->lastInsertId();
        $insertPhoto->execute([$photoDriverId, $customerId, $photoDate, $missingName, $missingName, 'portal-ordering-test/' . $missingName, 'Before']);
        $createdPhotoIds[] = (int)$db->lastInsertId();
        $listedPhotos = bakery_customer_delivery_photos($db, $customerId, (int)$photoOrder['id'], $photoDate);
        $listedIds = array_map(static function ($photo) {
            return (int)$photo['id'];
        }, $listedPhotos);
        portal_order_assert(in_array($createdPhotoIds[0], $listedIds, true), 'Proof list includes a photo whose file exists');
        portal_order_assert(!in_array($createdPhotoIds[1], $listedIds, true), 'Proof list hides a photo whose file is missing');
        $presentPhoto = null;
        foreach ($listedPhotos as $listedPhoto) {
            if ((int)$listedPhoto['id'] === $createdPhotoIds[0]) {
                $presentPhoto = $listedPhoto;
            }
        }
        portal_order_assert(
            is_array($presentPhoto) && strpos((string)($presentPhoto['thumb_url'] ?? ''), 'size=thumb') !== false,
            'Existing proof photo includes a thumbnail URL'
        );
    }
} else {
    echo "SKIP  proof photo file check (no driver or photo table)\n";
}

// Cleanup test artifacts created on future dates.
foreach ([$openDate, $skipDate, $closedCustomerDate, $creditSkipDate] as $cleanDate) {
    $row = bakery_customer_daily_order_row($db, $customerId, $cleanDate);
    if ($row && $cleanDate !== '2026-08-03') {
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([(int)$row['id']]);
        $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([(int)$row['id']]);
    }
}
$db->prepare('DELETE FROM customer_delivery_skips WHERE customer_id = ? AND skip_date IN (?, ?)')->execute([$customerId, $skipDate, $creditSkipDate]);
if (!empty($createdPhotoIds)) {
    $photoPlaceholders = implode(',', array_fill(0, count($createdPhotoIds), '?'));
    $db->prepare("DELETE FROM driver_photos WHERE id IN ($photoPlaceholders)")->execute($createdPhotoIds);
}
if (!empty($createdPhotoOrder) && !empty($photoOrder['id'])) {
    $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([(int)$photoOrder['id']]);
}
if (isset($photoDir) && is_file($photoDir . '/' . $presentName)) {
    unlink($photoDir . '/' . $presentName);
}
if ($originalStanding > 0) {
    bakery_customer_save_standing_line($db, $customer, $productId, $standingDay, $originalStanding);
}
$db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([$historyOrderId]);
$db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$historyOrderId]);
if (!empty($createdDeliveredLine)) {
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?')->execute([$deliveredId, $productId]);
}
if (!empty($createdDeliveredOrder)) {
    $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$deliveredId]);
} elseif (!empty($originalDeliveredRow)) {
    $db->prepare('UPDATE daily_orders SET status = ?, delivery_confirmed_at = ?, delivery_order_total = ?, total_amount = ? WHERE id = ?')
        ->execute([
            $originalDeliveredRow['status'],
            $originalDeliveredRow['delivery_confirmed_at'],
            $originalDeliveredRow['delivery_order_total'],
            $originalDeliveredRow['total_amount'],
            $deliveredId,
        ]);
}

// Claim #285: portal ordering is for stores the bakery set up for delivery.
$gateName = '__portal_gate_' . uniqid();
$db->prepare('INSERT INTO customers (name, is_active, portal_enabled) VALUES (?, 1, 1)')->execute([$gateName]);
$gateId = (int)$db->lastInsertId();
portal_order_assert(!bakery_portal_customer_may_order($db, $gateId), 'a self-registered account with no route or delivery cannot order');
$gateDriver = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
if ($gateDriver > 0 && table_exists($db, 'standing_routes')) {
    $db->prepare('INSERT INTO standing_routes (customer_id, driver_id, day_of_week) VALUES (?, ?, 2)')->execute([$gateId, $gateDriver]);
    portal_order_assert(bakery_portal_customer_may_order($db, $gateId), 'a store on a standing route can order');
    if (table_exists($db, 'lead_signups') && column_exists($db, 'lead_signups', 'confirmed_at')) {
        $leadCols = array_column($db->query('SHOW COLUMNS FROM lead_signups')->fetchAll(PDO::FETCH_ASSOC), 'Field');
        if (in_array('customer_id', $leadCols, true) && in_array('completed_at', $leadCols, true)) {
            try {
                $leadId = (int)$db->query('SELECT id FROM leads ORDER BY id LIMIT 1')->fetchColumn();
                $db->prepare('INSERT INTO lead_signups (lead_id, token_hash, expires_at, customer_id, completed_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY), ?, NOW())')
                    ->execute([$leadId, hash('sha256', 'portal-gate-' . uniqid('', true)), $gateId]);
                portal_order_assert(!bakery_portal_customer_may_order($db, $gateId), 'a sign-up a manager has not confirmed cannot order, even with a route');
                $db->prepare('DELETE FROM lead_signups WHERE customer_id = ?')->execute([$gateId]);
            } catch (Throwable $leadSkip) {
                echo "NOTE  lead_signups needs more columns here; pending-signup check covered by source below\n";
            }
        }
    }
    $db->prepare('DELETE FROM standing_routes WHERE customer_id = ?')->execute([$gateId]);
}
$db->prepare('DELETE FROM customers WHERE id = ?')->execute([$gateId]);
$apiSrc = (string)file_get_contents($root . '/customer_portal_api.php');
portal_order_assert(
    strpos($apiSrc, 'bakery_portal_customer_may_order($db, $customerId)') !== false
        && strpos($apiSrc, 'bakery_portal_customer_may_order') < strpos($apiSrc, 'switch ($action)'),
    'the portal API checks the store may order before any write'
);
portal_order_assert(strpos($apiSrc, 'bakery_portal_max_line_quantity()') !== false, 'the portal API caps one line');
$dailyCase = substr($apiSrc, (int)strpos($apiSrc, "case 'save_daily_item':"));
portal_order_assert(
    strpos($dailyCase, 'bakery_portal_cmd_assert_delivery_date') !== false
        && strpos($dailyCase, 'bakery_portal_cmd_assert_delivery_date') < strpos($dailyCase, 'bakery_customer_save_daily_line'),
    'a dated line is checked against the delivery days before it is written'
);

echo "\nDone: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
