<?php
/**
 * Compute COD cash totals for a driver's deliveries on a route.
 *
 * Pan Dulce routes are cash by default. When a driver finishes a stop, use the
 * recorded cash amount when available; older completed stops fall back to their
 * delivery total so the route manager can still reconcile the driver's cash.
 */

/**
 * Best-known dollar amount for a stop (confirmed cash, then order totals).
 */
function route_manager_estimate_amount(array $delivery): float
{
    if (($delivery['amount_collected'] ?? null) !== null && $delivery['amount_collected'] !== '') {
        // Recorded cash is authoritative for that stop once collected.
        if (($delivery['delivery_status'] ?? '') === 'delivered'
            && (($delivery['payment_collection'] ?? 'cod') === 'cod')) {
            return (float)$delivery['amount_collected'];
        }
    }

    $amount = (float)($delivery['delivery_order_total'] ?? 0);
    if ($amount <= 0) {
        $amount = (float)($delivery['total_amount'] ?? 0);
    }
    if ($amount <= 0) {
        $amount = (float)($delivery['order_total_estimate'] ?? 0);
    }
    return $amount;
}

/**
 * SQL for a stop's delivery status with Route Manager's delivered rule: the
 * assignment says delivered, the order is delivered or invoiced, or the stop
 * was confirmed. Expects the aliases doa (daily_order_assignments) and do
 * (daily_orders). Route Manager and the manager phone both use it, so their
 * cash panels count the same stops as delivered.
 */
function route_manager_cash_delivered_status_sql(bool $hasDeliveryConfirmedAt): string
{
    $deliveredCondition = "doa.delivery_status = 'delivered' OR do.status IN ('delivered', 'invoiced')";
    if ($hasDeliveryConfirmedAt) {
        $deliveredCondition .= ' OR do.delivery_confirmed_at IS NOT NULL';
    }
    return "CASE WHEN {$deliveredCondition} THEN 'delivered' ELSE COALESCE(doa.delivery_status, 'pending') END";
}

/**
 * Shape the cash keys of one stop row the way route_manager_compute_cash_summary
 * reads them. The row carries raw columns (amount_collected, payment_collection,
 * square_invoice_id, square_status, square_paid_at, cod_square_override_reason);
 * the result adds the derived square_prepaid and cod_override_reason keys and
 * normalizes payment_collection and amount_collected. Route Manager and the
 * manager phone both shape rows here, so a Square-prepaid stop is excluded on
 * both.
 *
 * @param array<string,mixed> $row
 * @return array{amount_collected:?float,payment_collection:string,square_invoice_id:string,square_status:string,square_paid_at:string,cod_override_reason:string,square_prepaid:bool}
 */
function route_manager_cash_shape_row(array $row): array
{
    if (!function_exists('bakery_stop_square_prepaid')) {
        require_once __DIR__ . '/cod_square_guard.php';
    }
    $amount = $row['amount_collected'] ?? null;
    $payment = (string)($row['payment_collection'] ?? '');
    return [
        'amount_collected' => $amount !== null && $amount !== '' ? (float)$amount : null,
        // Schema default is COD; never treat a missing/blank value as signature
        // or cash totals silently drop every stop.
        'payment_collection' => in_array($payment, ['cod', 'signature'], true) ? $payment : 'cod',
        'square_invoice_id' => trim((string)($row['square_invoice_id'] ?? '')),
        'square_status' => trim((string)($row['square_status'] ?? '')),
        'square_paid_at' => trim((string)($row['square_paid_at'] ?? '')),
        'cod_override_reason' => trim((string)($row['cod_square_override_reason'] ?? ($row['cod_override_reason'] ?? ''))),
        'square_prepaid' => bakery_stop_square_prepaid([
            'square_invoice_id' => $row['square_invoice_id'] ?? '',
            'square_status' => $row['square_status'] ?? '',
            'square_paid_at' => $row['square_paid_at'] ?? '',
        ]),
    ];
}

/**
 * A store still Pending, with no delivery confirmation, is not cash yet.
 * A confirmation stamp counts even when the assignment status is still pending.
 * An older stop already marked delivered, with no stamp, still counts.
 */
function route_manager_cash_is_unconfirmed_pending(array $delivery): bool
{
    if (trim((string)($delivery['delivery_confirmed_at'] ?? '')) !== '') {
        return false;
    }
    $sawStatus = false;
    foreach (['delivery_status', 'assignment_status', 'order_status'] as $key) {
        if (!array_key_exists($key, $delivery)) {
            continue;
        }
        $sawStatus = true;
        if (strtolower(trim((string)$delivery[$key])) === 'pending') {
            return true;
        }
    }
    return !$sawStatus;
}

function route_manager_compute_cash_summary(array $deliveries, ?float $cashTurnedIn = null): array
{
    $collected = 0.0;
    $collectedRecorded = 0.0;
    $collectedEstimated = 0.0;
    $expectedRemaining = 0.0;
    $totalSold = 0.0;
    $codStopCount = 0;
    $codDeliveredCount = 0;
    $cashRecordedCount = 0;
    $cashUnrecordedCount = 0;
    $prepaidStopCount = 0;

    foreach ($deliveries as $delivery) {
        if (route_manager_cash_is_unconfirmed_pending($delivery)) {
            continue;
        }
        $status = (string)($delivery['delivery_status'] ?? 'pending');
        if (trim((string)($delivery['delivery_confirmed_at'] ?? '')) !== '' && $status === 'pending') {
            $status = 'delivered';
        }
        if ($status === 'cancelled' || $status === 'failed') {
            continue;
        }

        $payment = $delivery['payment_collection'] ?? 'cod';
        $estimate = route_manager_estimate_amount($delivery);
        $totalSold += $estimate;

        $prepaid = !empty($delivery['square_prepaid'])
            && trim((string)($delivery['cod_override_reason'] ?? '')) === '';
        if ($prepaid) {
            $prepaidStopCount++;
        }
        if ($payment !== 'cod' || $prepaid) {
            continue;
        }

        $codStopCount++;

        if ($status === 'delivered') {
            $codDeliveredCount++;
            if (($delivery['amount_collected'] ?? null) !== null && $delivery['amount_collected'] !== '') {
                $collected += (float)$delivery['amount_collected'];
                $collectedRecorded += (float)$delivery['amount_collected'];
                $cashRecordedCount++;
            } else {
                $collected += $estimate;
                $collectedEstimated += $estimate;
                $cashUnrecordedCount++;
            }
        } else {
            $expectedRemaining += $estimate;
        }
    }

    $cashOnHand = round($collected, 2);
    $turnedIn = $cashTurnedIn !== null ? round($cashTurnedIn, 2) : null;
    $stillOwed = $turnedIn === null ? $cashOnHand : round(max(0, $cashOnHand - $turnedIn), 2);

    return [
        'cod_stop_count' => $codStopCount,
        'cod_delivered_count' => $codDeliveredCount,
        'cash_recorded_count' => $cashRecordedCount,
        'cash_unrecorded_count' => $cashUnrecordedCount,
        'cash_on_hand' => $cashOnHand,
        'expected_remaining' => round($expectedRemaining, 2),
        'turn_in_total' => round($collected + $expectedRemaining, 2),
        'cash_turned_in' => $turnedIn,
        'cash_still_owed' => $stillOwed,
        'total_sold' => round($totalSold, 2),
        'prepaid_stop_count' => $prepaidStopCount,
        // Recorded cash and estimates kept apart, so a screen never mixes them.
        'collected_recorded' => round($collectedRecorded, 2),
        'collected_estimated' => round($collectedEstimated, 2),
    ];
}
