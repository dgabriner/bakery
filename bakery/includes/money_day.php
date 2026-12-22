<?php
/**
 * One day's money, per driver and per store: ordered, billed, expected cash,
 * and cash recorded.
 *
 * Ordered is quantity times the booked unit price on non-credit lines.
 * An unpriced chargeable line is not a $0 line.
 * Billed is the delivery snapshot, and only after delivery_confirmed_at.
 * Expected cash is that billed amount on a delivered cash stop.
 * Collected is amount_collected once a stop is confirmed. A later switch
 * away from COD does not erase cash that was recorded at confirm.
 * A pending or unconfirmed stop is not cash. Square-prepaid stops stay out
 * of cash unless a COD override reason is set. Catalog prices are never read.
 *
 * A fixed number of queries per day. No query inside the stop loop.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/billing.php';
require_once __DIR__ . '/order_goods.php';
require_once __DIR__ . '/billing_header.php';
require_once __DIR__ . '/cod_square_guard.php';
require_once __DIR__ . '/payment_terms.php';
require_once __DIR__ . '/cod_turnins.php';
require_once __DIR__ . '/sfb_origin.php';

/**
 * Cash recorded and the turn-in disagree by more than one dollar.
 */
function bakery_money_day_variance_is_real(?float $collectedRecorded, ?float $turninAmount): bool
{
    if ($collectedRecorded === null || $turninAmount === null) {
        return false;
    }
    return abs(round($collectedRecorded - $turninAmount, 2)) > 1.0;
}

/**
 * @return array{
 *   date:string,
 *   ordered:?float,
 *   ordered_partial:bool,
 *   billed:?float,
 *   collected_recorded:?float,
 *   cod_expected:?float,
 *   unconfirmed:int,
 *   failed:int,
 *   drivers:list<array<string,mixed>>
 * }
 */
function bakery_money_day(PDO $db, string $date): array
{
    $empty = [
        'date' => $date,
        'ordered' => null,
        'ordered_partial' => false,
        'billed' => null,
        'collected_recorded' => null,
        'cod_expected' => null,
        'unconfirmed' => 0,
        'failed' => 0,
        'drivers' => [],
    ];
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        return $empty;
    }
    if (!function_exists('table_exists') || !table_exists($db, 'daily_orders') || !table_exists($db, 'daily_order_items')) {
        return $empty;
    }

    $has = static function (string $table, string $column) use ($db): bool {
        return function_exists('column_exists') && column_exists($db, $table, $column);
    };

    $confirmedSql = $has('daily_orders', 'delivery_confirmed_at') ? 'do.delivery_confirmed_at' : 'NULL';
    $snapshotSql = $has('daily_orders', 'delivery_order_total') ? 'do.delivery_order_total' : 'NULL';
    $cashSql = $has('daily_orders', 'amount_collected') ? 'do.amount_collected' : 'NULL';
    $squareSql = $has('daily_orders', 'square_invoice_id')
        ? 'do.square_invoice_id, do.square_status, do.square_paid_at'
        : 'NULL AS square_invoice_id, NULL AS square_status, NULL AS square_paid_at';
    $overrideSql = $has('daily_orders', 'cod_square_override_reason')
        ? 'do.cod_square_override_reason'
        : 'NULL AS cod_square_override_reason';
    $collectionSql = bakery_payment_terms_pan_dulce_collection_sql($db);
    $origin = bakery_sfb_ops_origin_clause('c', $db);
    // Goods lines only (door credits are not ordered goods); the shared helper is column-guarded.
    $goodsSql = bakery_order_goods_condition_sql($db, 'i');
    if ($goodsSql === '') {
        $goodsSql = '1=1';
    }
    $noChargeSql = $has('daily_order_items', 'is_no_charge')
        ? 'COALESCE(i.is_no_charge, 0)'
        : '0';

    $orderStmt = $db->prepare(
        "SELECT do.id, do.customer_id, do.order_date, do.status, do.total_amount,
                {$snapshotSql} AS delivery_order_total,
                {$confirmedSql} AS delivery_confirmed_at,
                {$cashSql} AS amount_collected,
                {$squareSql},
                {$overrideSql},
                c.name AS customer_name,
                c.email AS customer_email,
                {$collectionSql} AS effective_collection,
                asn.delivery_status AS assignment_delivery_status,
                COALESCE(asn_drv.name, legacy_drv.name, '') AS driver_name,
                COALESCE(asn.driver_id, do.driver_id, 0) AS driver_id
         FROM daily_orders do
         JOIN customers c ON c.id = do.customer_id
         LEFT JOIN (
             SELECT doa1.daily_order_id, doa1.delivery_status, doa1.driver_id
             FROM daily_order_assignments doa1
             INNER JOIN (
                 SELECT daily_order_id, MAX(id) AS max_id
                 FROM daily_order_assignments
                 WHERE delivery_date = ?
                 GROUP BY daily_order_id
             ) latest ON latest.daily_order_id = doa1.daily_order_id AND latest.max_id = doa1.id
         ) asn ON asn.daily_order_id = do.id
         LEFT JOIN drivers asn_drv ON asn_drv.id = asn.driver_id
         LEFT JOIN drivers legacy_drv ON legacy_drv.id = do.driver_id
         WHERE do.order_date = ?{$origin}
         ORDER BY driver_name, c.name, do.id"
    );
    $orderStmt->execute([$date, $date]);
    $orders = $orderStmt->fetchAll(PDO::FETCH_ASSOC);

    $lineStmt = $db->prepare(
        "SELECT i.daily_order_id,
                SUM(CASE WHEN {$goodsSql} THEN i.quantity ELSE 0 END) AS pieces,
                SUM(CASE WHEN {$goodsSql} THEN i.quantity * COALESCE(i.unit_price, 0) ELSE 0 END) AS ordered_value,
                SUM(CASE WHEN {$goodsSql} THEN 1 ELSE 0 END) AS n_lines,
                SUM(CASE WHEN {$goodsSql} AND {$noChargeSql} = 0 AND i.quantity > 0 AND COALESCE(i.unit_price, 0) <= 0 THEN 1 ELSE 0 END) AS unpriced_lines
         FROM daily_order_items i
         INNER JOIN daily_orders o ON o.id = i.daily_order_id
         WHERE o.order_date = ?
         GROUP BY i.daily_order_id"
    );
    $lineStmt->execute([$date]);
    $linesByOrder = [];
    foreach ($lineStmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
        $linesByOrder[(int)$line['daily_order_id']] = $line;
    }

    $turnins = bakery_cod_turnins_with_recorder_for_date($db, $date);

    $drivers = [];
    foreach ($orders as $order) {
        if (bakery_billing_is_fixture_noise($order)) {
            continue;
        }
        $assignmentStatus = strtolower(trim((string)($order['assignment_delivery_status'] ?? '')));
        if ($assignmentStatus === 'cancelled') {
            continue;
        }

        $orderId = (int)$order['id'];
        $line = $linesByOrder[$orderId] ?? null;
        $pieces = is_array($line) ? (int)($line['pieces'] ?? 0) : 0;
        $confirmedAt = trim((string)($order['delivery_confirmed_at'] ?? ''));
        $confirmed = $confirmedAt !== '';
        $failed = $assignmentStatus === 'failed';

        if (!$confirmed && !$failed && $pieces <= 0) {
            continue;
        }

        $ordered = null;
        $orderedPartial = false;
        if (is_array($line) && (int)($line['n_lines'] ?? 0) > 0) {
            $ordered = round((float)$line['ordered_value'], 2);
            $unpriced = (int)($line['unpriced_lines'] ?? 0);
            if ($unpriced > 0) {
                if ($ordered <= 0) {
                    $ordered = null;
                } else {
                    $orderedPartial = true;
                }
            }
        }

        $billed = null;
        if ($confirmed && !$failed) {
            $snapshot = $order['delivery_order_total'] ?? null;
            $header = ($snapshot !== null && $snapshot !== '') ? $snapshot : ($order['total_amount'] ?? null);
            if ($header !== null && $header !== '') {
                $billed = bakery_billing_stored_header_amount($order);
            }
        }

        $unconfirmed = !$confirmed && !$failed;
        $effective = strtolower(trim((string)($order['effective_collection'] ?? '')));
        $isCod = $effective === 'cod';
        $prepaid = bakery_stop_square_prepaid($order);
        $override = trim((string)($order['cod_square_override_reason'] ?? ''));
        $prepaidExcluded = $prepaid && $override === '';
        $rawCash = $order['amount_collected'] ?? null;
        $cashRecorded = $confirmed && !$failed && $rawCash !== null && $rawCash !== '';
        $termsChanged = $cashRecorded && !$isCod;

        $collected = null;
        $cashState = 'not_cash';
        $expectedState = 'not_cash';
        if (!$failed && !$prepaidExcluded && ($isCod || $cashRecorded)) {
            if (!$confirmed) {
                $cashState = 'not_recorded';
                $expectedState = 'not_recorded';
            } else {
                $expectedState = $billed === null ? 'not_recorded' : 'recorded';
                if ($cashRecorded) {
                    $collected = round((float)$rawCash, 2);
                    $cashState = 'recorded';
                } else {
                    $cashState = 'not_recorded';
                }
            }
        }

        $codExpected = null;
        if ($expectedState === 'recorded' && $billed !== null && ($isCod || $termsChanged) && !$prepaidExcluded && !$failed) {
            $codExpected = $billed;
        }

        $driverId = (int)($order['driver_id'] ?? 0);
        $driverName = trim((string)($order['driver_name'] ?? ''));
        if ($driverName === '' && isset($turnins[$driverId]['driver_name'])) {
            $driverName = trim((string)$turnins[$driverId]['driver_name']);
        }
        if ($driverName === '') {
            $driverName = function_exists('bakery_t') ? bakery_t('billing.cod_unassigned') : 'Unassigned';
        }
        if (!isset($drivers[$driverId])) {
            $drivers[$driverId] = bakery_money_day_blank_driver($driverId, $driverName);
        }

        $store = [
            'order_id' => $orderId,
            'customer_id' => (int)($order['customer_id'] ?? 0),
            'store_name' => (string)($order['customer_name'] ?? ''),
            'ordered' => $ordered,
            'ordered_partial' => $orderedPartial,
            'billed' => $billed,
            'collected_recorded' => $collected,
            'cash_state' => $cashState,
            'expected_state' => $expectedState,
            'cod_expected' => $codExpected,
            'unconfirmed' => $unconfirmed,
            'failed' => $failed,
            'is_cod' => $isCod,
            'terms_changed' => $termsChanged,
            'square_prepaid_excluded' => $prepaidExcluded,
            'pieces' => $pieces,
        ];
        $drivers[$driverId]['stores'][] = $store;
        bakery_money_day_add_store($drivers[$driverId], $store);
    }

    foreach ($turnins as $driverId => $turnin) {
        $driverId = (int)$driverId;
        if (!isset($drivers[$driverId])) {
            $driverName = trim((string)($turnin['driver_name'] ?? ''));
            if ($driverName === '') {
                $driverName = function_exists('bakery_t') ? bakery_t('billing.cod_unassigned') : 'Unassigned';
            }
            $drivers[$driverId] = bakery_money_day_blank_driver($driverId, $driverName);
        }
        $drivers[$driverId]['turnin'] = $turnin;
    }

    $day = $empty;
    foreach ($drivers as $driverId => $driver) {
        $turninAmount = isset($driver['turnin']['amount']) ? (float)$driver['turnin']['amount'] : null;
        $collected = $driver['collected_recorded'];
        $variance = null;
        if ($collected !== null && $turninAmount !== null) {
            $variance = round($collected - $turninAmount, 2);
        }
        $driver['variance'] = $variance;
        $driver['variance_alert'] = bakery_money_day_variance_is_real($collected, $turninAmount);
        $drivers[$driverId] = $driver;

        $day['unconfirmed'] += (int)$driver['unconfirmed'];
        $day['failed'] += (int)$driver['failed'];
        if (!empty($driver['ordered_partial'])) {
            $day['ordered_partial'] = true;
        }
        bakery_money_day_add_nullable($day['ordered'], $driver['ordered']);
        bakery_money_day_add_nullable($day['billed'], $driver['billed']);
        bakery_money_day_add_nullable($day['collected_recorded'], $driver['collected_recorded']);
        bakery_money_day_add_nullable($day['cod_expected'], $driver['cod_expected']);
    }

    $rows = array_values($drivers);
    usort($rows, static function (array $a, array $b): int {
        return strcasecmp((string)$a['driver_name'], (string)$b['driver_name']);
    });
    $day['drivers'] = $rows;
    return $day;
}

/**
 * @return array<string, mixed>
 */
function bakery_money_day_blank_driver(int $driverId, string $driverName): array
{
    return [
        'driver_id' => $driverId,
        'driver_name' => $driverName,
        'ordered' => null,
        'ordered_partial' => false,
        'billed' => null,
        'collected_recorded' => null,
        'cod_expected' => null,
        'unconfirmed' => 0,
        'failed' => 0,
        'cash_unrecorded' => 0,
        'turnin' => null,
        'variance' => null,
        'variance_alert' => false,
        'stores' => [],
    ];
}

/**
 * @param array<string, mixed> $driver
 * @param array<string, mixed> $store
 */
function bakery_money_day_add_store(array &$driver, array $store): void
{
    if (!empty($store['unconfirmed'])) {
        $driver['unconfirmed']++;
    }
    if (!empty($store['failed'])) {
        $driver['failed']++;
    }
    if (($store['cash_state'] ?? '') === 'not_recorded') {
        $driver['cash_unrecorded']++;
    }
    if (!empty($store['ordered_partial'])) {
        $driver['ordered_partial'] = true;
    }
    bakery_money_day_add_nullable($driver['ordered'], $store['ordered']);
    bakery_money_day_add_nullable($driver['billed'], $store['billed']);
    bakery_money_day_add_nullable($driver['collected_recorded'], $store['collected_recorded']);
    bakery_money_day_add_nullable($driver['cod_expected'], $store['cod_expected']);
}

function bakery_money_day_add_nullable(?float &$total, $amount): void
{
    if ($amount === null || $amount === '') {
        return;
    }
    $total = round(($total ?? 0) + (float)$amount, 2);
}
