<?php
/**
 * Data-integrity guards on three write paths that used to bypass the rules.
 *
 * §4 invariants asserted by name:
 *   - Billing Center marks and sends; it doesn't invent amounts (an invoiced
 *     delivery is never re-confirmed back to "delivered" with new totals)
 *   - Generation preserves dated edits, including a one-day removal stored as 0
 *     (portal and production-assign removals no longer delete the line)
 *   - Two status enums advance on their own write paths (Daily Orders cannot
 *     hand-set out_for_delivery / delivered / invoiced)
 *
 * CLI / local bakerysf_test only. Uses a throwaway customer and a 2099 date.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

putenv('USE_PROD_DB=false');
$_ENV['USE_PROD_DB'] = 'false';
$_SERVER['USE_PROD_DB'] = 'false';

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';

/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
bakery_assert_local_test_target($db);

require_once $root . '/includes/product_inventory.php';
require_once $root . '/includes/customer_order_mutations.php';
require_once $root . '/includes/daily_order_generation.php';
require_once $root . '/includes/production_assign.php';
require_once $root . '/includes/daily_orders_actions.php';
require_once $root . '/complete_delivery.php';

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $msg . "\n";
    $ok ? $pass++ : $fail++;
};
$throws = static function (callable $fn): ?string {
    try {
        $fn();
        return null;
    } catch (Throwable $e) {
        return $e->getMessage();
    }
};

echo "INVARIANT  Invoiced deliveries are never re-confirmed\n";
echo "INVARIANT  Generation preserves a one-day removal stored as 0\n";
echo "INVARIANT  Order and assignment statuses advance on their own write paths\n";

// A Wednesday far in the future, so no real orders share the date.
$date = '2099-11-11';
$weekday = bakery_standing_day_from_date($date);

$product = $db->query('SELECT id, name, price, wholesale_price FROM products WHERE price > 0 ORDER BY id LIMIT 1')
    ->fetch(PDO::FETCH_ASSOC);
$driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
if (!$product || $driverId <= 0) {
    throw new RuntimeException('bakerysf_test lacks a priced product or a driver');
}
$productId = (int)$product['id'];
$price = round((float)$product['price'], 2);

$db->prepare(
    "INSERT INTO customers (name, pricing_tier, is_active, portal_enabled)
     VALUES (?, 'retail', 1, 1)"
)->execute(['Integrity guard test ' . bin2hex(random_bytes(3))]);
$customerId = (int)$db->lastInsertId();
$customer = $db->query('SELECT * FROM customers WHERE id = ' . $customerId)->fetch(PDO::FETCH_ASSOC);

$wipe = static function () use ($db, $date, $customerId): void {
    $ids = $db->prepare('SELECT id FROM daily_orders WHERE order_date = ? AND customer_id = ?');
    $ids->execute([$date, $customerId]);
    foreach (array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN)) as $id) {
        $db->prepare('DELETE FROM inventory_movements WHERE daily_order_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$id]);
    }
};
$lineQty = static function (int $orderId) use ($db, $productId): ?int {
    $stmt = $db->prepare('SELECT quantity FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
    $stmt->execute([$orderId, $productId]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : (int)$v;
};

try {
    echo "\n=== Portal removal survives standing generation ===\n";
    bakery_customer_save_standing_line($db, $customer, $productId, $weekday, 6);
    bakery_customer_save_daily_line($db, $customer, $date, $productId, 0);
    $orderId = (int)$db->query(
        'SELECT id FROM daily_orders WHERE customer_id = ' . $customerId . " AND order_date = '{$date}'"
    )->fetchColumn();
    $assert($orderId > 0, 'removing a line creates the dated order from standing');
    $assert($lineQty($orderId) === 0, 'removed line is kept as quantity 0, not deleted');
    bakery_generate_daily_orders_from_standing($db, $date, [
        'only_customer_id' => $customerId,
        'record_event' => false,
        'assign_routes' => false,
    ]);
    $assert($lineQty($orderId) === 0, 'standing generation does not put the removed line back');

    echo "\n=== Production assign cut survives standing generation ===\n";
    bakery_customer_save_daily_line($db, $customer, $date, $productId, 4);
    bakery_production_assign_save_daily_line($db, $customer, $product, $date, 0, null, false);
    $assert($lineQty($orderId) === 0, 'production-assign cut keeps a 0 line');
    bakery_generate_daily_orders_from_standing($db, $date, [
        'only_customer_id' => $customerId,
        'record_event' => false,
        'assign_routes' => false,
    ]);
    $assert($lineQty($orderId) === 0, 'standing generation keeps the production cut');

    echo "\n=== Daily Orders status dropdown ===\n";
    $db->prepare('UPDATE daily_order_items SET quantity = 4, line_total = ? WHERE daily_order_id = ? AND product_id = ?')
        ->execute([round(4 * $price, 2), $orderId, $productId]);
    $db->prepare("UPDATE daily_orders SET status = 'pending' WHERE id = ?")->execute([$orderId]);
    $ok = bakery_daily_orders_action_update_status($db, ['order_id' => $orderId, 'status' => 'ready']);
    $statusNow = (string)$db->query('SELECT status FROM daily_orders WHERE id = ' . $orderId)->fetchColumn();
    $assert(!empty($ok['success']) && $statusNow === 'ready', 'pending to ready is still a hand step');
    foreach (['out_for_delivery', 'delivered', 'invoiced'] as $routeStatus) {
        $err = $throws(fn () => bakery_daily_orders_action_update_status($db, ['order_id' => $orderId, 'status' => $routeStatus]));
        $statusNow = (string)$db->query('SELECT status FROM daily_orders WHERE id = ' . $orderId)->fetchColumn();
        $assert($err !== null && $statusNow === 'ready', "dropdown refuses {$routeStatus}");
    }
    $db->prepare("UPDATE daily_orders SET status = 'out_for_delivery' WHERE id = ?")->execute([$orderId]);
    $err = $throws(fn () => bakery_daily_orders_action_update_status($db, ['order_id' => $orderId, 'status' => 'pending']));
    $statusNow = (string)$db->query('SELECT status FROM daily_orders WHERE id = ' . $orderId)->fetchColumn();
    $assert($err !== null && $statusNow === 'out_for_delivery', 'an order on the route cannot be pulled back by hand');

    echo "\n=== Invoiced delivery cannot be re-confirmed ===\n";
    $db->prepare(
        "INSERT INTO daily_order_assignments
         (daily_order_id, driver_id, delivery_date, route_order, scheduled_delivery_time, delivery_status)
         VALUES (?, ?, ?, 9001, '08:00:00', 'pending')"
    )->execute([$orderId, $driverId, $date]);
    bakery_confirm_delivery($db, $orderId, 4, 0, ['amount_collected' => round(4 * $price, 2), 'price_per_piece' => $price]);
    $db->prepare("UPDATE daily_orders SET status = 'invoiced' WHERE id = ?")->execute([$orderId]);
    $before = $db->query('SELECT status, delivered_pieces, total_amount, delivery_order_total FROM daily_orders WHERE id = ' . $orderId)
        ->fetch(PDO::FETCH_ASSOC);
    $err = $throws(fn () => bakery_confirm_delivery($db, $orderId, 2, 0, [
        'amount_collected' => round(2 * $price, 2),
        'price_per_piece' => $price,
    ]));
    $after = $db->query('SELECT status, delivered_pieces, total_amount, delivery_order_total FROM daily_orders WHERE id = ' . $orderId)
        ->fetch(PDO::FETCH_ASSOC);
    $assert($err !== null, 're-confirm of an invoiced delivery is refused');
    $assert($after == $before, 'invoiced status and frozen totals are unchanged');
    $assert(!$db->inTransaction(), 'refused confirm leaves no open transaction');

    $db->prepare("UPDATE daily_orders SET status = 'invoiced' WHERE id = ?")->execute([$orderId]);
    bakery_mark_delivery_delivered($db, $orderId);
    $statusNow = (string)$db->query('SELECT status FROM daily_orders WHERE id = ' . $orderId)->fetchColumn();
    $assert($statusNow === 'invoiced', 'mark-delivered never pulls an invoiced order back');

    echo "\n=== Door credits after closeout ===\n";
    $db->prepare("DELETE FROM driver_loads WHERE driver_id = ? AND delivery_date = ?")->execute([$driverId, $date]);
    $db->prepare("INSERT INTO driver_loads (driver_id, delivery_date, status) VALUES (?, ?, 'reconciled')")
        ->execute([$driverId, $date]);
    $err = $throws(fn () => bakery_inventory_record_delivery_credit_returns($db, $orderId, 1, $driverId));
    $assert($err !== null && stripos($err, 'closed out') !== false, 'changing door credits after route closeout is refused');
    $err = $throws(fn () => bakery_inventory_record_delivery_credit_returns($db, $orderId, 0, $driverId));
    $assert($err === null, 'unchanged door credits after closeout are still accepted');
    $db->prepare("DELETE FROM driver_loads WHERE driver_id = ? AND delivery_date = ?")->execute([$driverId, $date]);

    echo "\n=== Dashboard and Daily Run agree on missing dated orders ===\n";
    require_once $root . '/includes/dashboard_command_center.php';
    require_once $root . '/includes/demand_review.php';
    $pausedDate = '2099-11-25';
    bakery_customer_save_standing_line($db, $customer, $productId, bakery_standing_day_from_date($pausedDate), 5);
    bakery_customer_create_pause_range($db, $customer, $pausedDate, $pausedDate, 'integrity guard test');
    $cc = bakery_dashboard_command_center($db, $pausedDate);
    $ccMissing = null;
    foreach ($cc['stages'] as $stage) {
        if (($stage['key'] ?? '') === 'demand') {
            $ccMissing = $stage['metrics']['missing_daily']['value'] ?? null;
        }
    }
    $reviewMissing = (int)(bakery_demand_review_build($db, $pausedDate, [])['summary']['missing_daily'] ?? -1);
    $assert($ccMissing !== null && (int)$ccMissing === $reviewMissing, "dashboard missing count matches the demand review ({$ccMissing} vs {$reviewMissing}) with a date-range pause");
    $db->prepare('DELETE FROM customer_delivery_pauses WHERE customer_id = ?')->execute([$customerId]);

    echo "\n=== Standing route save keeps or appends the stop position ===\n";
    require_once $root . '/includes/standing_route_analysis.php';
    $_SESSION['user_id'] = 1;
    $_SESSION['user_role_slug'] = 'administrator';
    $_SESSION['user_email'] = 'integrity-guard@example.test';
    $_SESSION['user_display_name'] = 'Integrity Guard';
    $drivers = array_map('intval', $db->query('SELECT id FROM drivers WHERE COALESCE(archived, 0) = 0 ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
    if (count($drivers) === 2) {
        [$driverA, $driverB] = $drivers;
        $routeRow = static function () use ($db, $customerId, $weekday): ?array {
            $stmt = $db->prepare('SELECT driver_id, route_order FROM standing_routes WHERE customer_id = ? AND day_of_week = ?');
            $stmt->execute([$customerId, $weekday]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return count($rows) === 1 ? $rows[0] : null;
        };
        bakery_standing_route_save($db, $customerId, $driverA, $weekday);
        $first = $routeRow();
        $db->prepare('UPDATE standing_routes SET route_order = 3 WHERE customer_id = ? AND day_of_week = ?')
            ->execute([$customerId, $weekday]);
        bakery_standing_route_save($db, $customerId, $driverA, $weekday);
        $same = $routeRow();
        $assert($first !== null && $same !== null && (int)$same['route_order'] === 3, 're-saving the same driver keeps the stop position');
        $maxB = $db->prepare('SELECT COALESCE(MAX(route_order), 0) FROM standing_routes WHERE driver_id = ? AND day_of_week = ?');
        $maxB->execute([$driverB, $weekday]);
        $expectedB = (int)$maxB->fetchColumn() + 1;
        bakery_standing_route_save($db, $customerId, $driverB, $weekday);
        $moved = $routeRow();
        $assert($moved !== null && (int)$moved['driver_id'] === $driverB && (int)$moved['route_order'] === $expectedB, 'moving to another driver appends at the end of that route');
        bakery_standing_route_save($db, $customerId, 0, $weekday);
        $assert($routeRow() === null, 'clearing the driver removes the standing stop');
    } else {
        $assert(false, 'test database needs two active drivers for the standing route check');
    }
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $wipe();
    $db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$customerId]);
    $db->prepare('DELETE FROM standing_routes WHERE customer_id = ?')->execute([$customerId]);
    $db->prepare('DELETE FROM driver_loads WHERE driver_id = ? AND delivery_date = ?')->execute([$driverId, $date]);
    $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
