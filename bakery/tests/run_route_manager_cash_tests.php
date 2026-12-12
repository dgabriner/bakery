<?php
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

// The cash row shaper loads cod_square_guard.php, which needs the app guard.
define('ACCESS_ALLOWED', true);
require_once dirname(__DIR__) . '/includes/route_manager_cash.php';

function route_manager_cash_assert_same($expected, $actual, string $message): void
{
    if ($expected === $actual) {
        echo "PASS  {$message}\n";
        return;
    }

    fwrite(STDERR, "FAIL  {$message}\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
    exit(1);
}

$summary = route_manager_compute_cash_summary([
    ['payment_collection' => 'cod', 'delivery_status' => 'delivered', 'amount_collected' => 11.25, 'total_amount' => 99],
    ['payment_collection' => 'cod', 'delivery_status' => 'delivered', 'amount_collected' => null, 'total_amount' => 88, 'delivery_order_total' => 85.50],
    ['payment_collection' => 'cod', 'delivery_status' => 'pending', 'total_amount' => 8],
    ['payment_collection' => 'signature', 'delivery_status' => 'delivered', 'amount_collected' => 100, 'total_amount' => 100],
]);

route_manager_cash_assert_same([
    'cod_stop_count' => 2,
    'cod_delivered_count' => 2,
    'cash_recorded_count' => 1,
    'cash_unrecorded_count' => 1,
    'cash_on_hand' => 96.75,
    'expected_remaining' => 0.0,
    'turn_in_total' => 96.75,
    'cash_turned_in' => null,
    'cash_still_owed' => 96.75,
    'total_sold' => 196.75,
    'prepaid_stop_count' => 0,
    'collected_recorded' => 11.25,
    'collected_estimated' => 85.5,
], $summary, 'Route Manager includes completed Pan Dulce cash and leaves an unconfirmed Pending stop out');

$pendingKept = route_manager_compute_cash_summary([
    ['payment_collection' => 'cod', 'delivery_status' => 'pending', 'assignment_status' => 'pending', 'total_amount' => 8, 'delivery_confirmed_at' => '2026-12-09 15:00:00', 'amount_collected' => 8],
    ['payment_collection' => 'cod', 'delivery_status' => 'delivered', 'assignment_status' => 'pending', 'order_status' => 'pending', 'total_amount' => 9],
    ['payment_collection' => 'cod', 'delivery_status' => 'delivered', 'total_amount' => 4, 'amount_collected' => 4],
    ['payment_collection' => 'cod', 'delivery_status' => 'in_transit', 'order_status' => 'out_for_delivery', 'total_amount' => 3],
    ['payment_collection' => 'cod', 'delivery_status' => 'in_transit', 'order_status' => 'pending', 'total_amount' => 6],
]);
route_manager_cash_assert_same(12.0, $pendingKept['collected_recorded'], 'a Pending stop with a delivery confirmation still counts as collected cash');
route_manager_cash_assert_same(0.0, $pendingKept['collected_estimated'], 'an unconfirmed store that is still Pending is not estimated into cash');
route_manager_cash_assert_same(3.0, $pendingKept['expected_remaining'], 'a stop out for delivery still counts; one whose order is still Pending does not');
route_manager_cash_assert_same(15.0, $pendingKept['total_sold'], 'an unconfirmed Pending store is left out of the cash total');
route_manager_cash_assert_same(3, $pendingKept['cod_stop_count'], 'unconfirmed Pending stores are left out of the COD stop count');

$defaultCod = route_manager_compute_cash_summary([
    // Missing payment_collection must default to COD (schema default), not signature.
    ['delivery_status' => 'delivered', 'amount_collected' => 12.5, 'total_amount' => 12.5],
    ['delivery_status' => 'cancelled', 'amount_collected' => 50, 'total_amount' => 50],
]);

route_manager_cash_assert_same([
    'cod_stop_count' => 1,
    'cod_delivered_count' => 1,
    'cash_recorded_count' => 1,
    'cash_unrecorded_count' => 0,
    'cash_on_hand' => 12.5,
    'expected_remaining' => 0.0,
    'turn_in_total' => 12.5,
    'cash_turned_in' => null,
    'cash_still_owed' => 12.5,
    'total_sold' => 12.5,
    'prepaid_stop_count' => 0,
    'collected_recorded' => 12.5,
    'collected_estimated' => 0.0,
], $defaultCod, 'Missing payment_collection defaults to COD and cancelled stops are excluded from sold');

$withTurnin = route_manager_compute_cash_summary([
    ['payment_collection' => 'cod', 'delivery_status' => 'delivered', 'amount_collected' => 40.00, 'total_amount' => 40],
], 25.00);
route_manager_cash_assert_same(25.0, $withTurnin['cash_turned_in'], 'cash summary accepts recorded turn-in amount');
route_manager_cash_assert_same(15.0, $withTurnin['cash_still_owed'], 'still owed is collected minus turned in');

$shaped = route_manager_cash_shape_row(['amount_collected' => null, 'payment_collection' => '', 'square_invoice_id' => 'inv_1', 'square_status' => null, 'square_paid_at' => null, 'cod_square_override_reason' => null]);
route_manager_cash_assert_same(
    ['amount_collected' => null, 'payment_collection' => 'cod', 'square_invoice_id' => 'inv_1', 'square_status' => '', 'square_paid_at' => '', 'cod_override_reason' => '', 'square_prepaid' => true],
    $shaped,
    'shared row shaper derives square_prepaid and cod_override_reason and defaults blank payment to COD'
);
$prepaidExcluded = route_manager_compute_cash_summary([
    route_manager_cash_shape_row(['amount_collected' => null, 'payment_collection' => 'cod', 'square_invoice_id' => 'inv_1']) + ['delivery_status' => 'delivered', 'total_amount' => 30],
    route_manager_cash_shape_row(['amount_collected' => null, 'payment_collection' => 'cod']) + ['delivery_status' => 'delivered', 'total_amount' => 9],
    route_manager_cash_shape_row(['amount_collected' => '4.50', 'payment_collection' => 'cod']) + ['delivery_status' => 'delivered', 'total_amount' => 5],
]);
route_manager_cash_assert_same(
    [2, 1, 1, 4.5, 9.0, 13.5],
    [$prepaidExcluded['cod_stop_count'], $prepaidExcluded['prepaid_stop_count'], $prepaidExcluded['cash_unrecorded_count'], $prepaidExcluded['collected_recorded'], $prepaidExcluded['collected_estimated'], $prepaidExcluded['cash_on_hand']],
    'a shaped Square-prepaid row is excluded; a NULL amount adds to the estimate and the unrecorded count, never to recorded cash'
);
route_manager_cash_assert_same(
    "CASE WHEN doa.delivery_status = 'delivered' OR do.status IN ('delivered', 'invoiced') OR do.delivery_confirmed_at IS NOT NULL THEN 'delivered' ELSE COALESCE(doa.delivery_status, 'pending') END",
    route_manager_cash_delivered_status_sql(true),
    'shared delivered rule matches Route Manager'
);

$codSrc = (string)file_get_contents(dirname(__DIR__) . '/includes/cod_turnins.php');
route_manager_cash_assert_same(
    true,
    strpos($codSrc, 'function bakery_cod_turnin_record') !== false
        && is_file(dirname(__DIR__) . '/database/schema/080_cod_turnins.sql'),
    'COD turn-in helper and migration 080 exist'
);

$phone = (string)file_get_contents(dirname(__DIR__) . '/includes/manager_phone.php');
$closeout = (string)file_get_contents(dirname(__DIR__) . '/route_closeout.php');
route_manager_cash_assert_same(
    true,
    strpos($phone, 'bakery_inventory_reconcile_driver_load') === false
        && strpos($phone, 'route_closeout.php') !== false
        && strpos($closeout, 'bakery_inventory_reconcile_driver_load') !== false
        && strpos($phone, 'data-van-math="loaded - delivered - credits - returned - wasted"') !== false,
    'phone close reuses route_closeout reconcile helper and asserts van math by name'
);
route_manager_cash_assert_same(
    true,
    strpos($phone, 'phone_cod_turnin') !== false
        && strpos($phone, 'ux.manager.cash_recorded') !== false
        && strpos($phone, 'ux.manager.turnin_recorded_by') !== false,
    'manager phone Routes shows recorded cash, who recorded the turn-in, and records turn-in'
);

$rmPhp = (string)file_get_contents(dirname(__DIR__) . '/route_manager.php');
route_manager_cash_assert_same(
    true,
    strpos($rmPhp, 'record_cod_turnin') !== false,
    'Route Manager can record COD turn-in'
);

echo "All route manager cash checks passed\n";
