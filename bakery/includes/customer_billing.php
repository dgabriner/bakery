<?php
/**
 * Customer portal billing — self-service invoices, statements, and exports.
 *
 * Reuses canonical billing helpers from includes/billing.php.
 * All queries are scoped to the authenticated portal customer.
 * Amounts come from the delivery snapshot, never today's catalog.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/billing.php';
require_once __DIR__ . '/billing_aging.php';
require_once __DIR__ . '/photo_handler.php';
require_once __DIR__ . '/ui.php';

/**
 * Catalog string when the integrator has added the key; otherwise the
 * English or Spanish fallback so the portal stays readable before merge.
 *
 * @param array<string, scalar|null> $params
 */
function bakery_portal_copy(string $key, array $params, string $en, string $es): string {
    $text = function_exists('bakery_t') ? bakery_t($key, $params) : $key;
    if ($text !== $key) {
        return $text;
    }
    $text = (function_exists('bakery_locale') && bakery_locale() === 'es') ? $es : $en;
    foreach ($params as $name => $value) {
        $token = ltrim((string)$name, ':');
        if ($token === '') {
            continue;
        }
        $text = str_replace(':' . $token, (string)$value, $text);
    }
    return $text;
}

/**
 * Localized calendar date for portal billing, history, and statements.
 */
function bakery_portal_format_date($ymd, bool $withYear = true, bool $withWeekday = false): string {
    $ymd = trim((string)$ymd);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
    if (!$date || $date->format('Y-m-d') !== $ymd) {
        return $ymd;
    }
    if (function_exists('bakery_localized_date_label')) {
        return bakery_localized_date_label($date, $withYear, $withWeekday);
    }
    return $ymd;
}

/**
 * Snapshot dollars for a confirmed delivery. Never reads live catalog prices.
 */
function bakery_portal_billing_snapshot_amount(array $invoice): float {
    if (array_key_exists('delivery_order_total', $invoice)
        && $invoice['delivery_order_total'] !== null
        && $invoice['delivery_order_total'] !== ''
    ) {
        return round((float)$invoice['delivery_order_total'], 2);
    }
    if (!empty($invoice['amount_is_billable'])) {
        return round((float)($invoice['billable_amount'] ?? 0), 2);
    }
    return round((float)($invoice['display_amount'] ?? $invoice['total_amount'] ?? 0), 2);
}

function bakery_portal_billing_money($amount): string {
    return '$' . number_format((float)$amount, 2);
}

/**
 * Square statuses that still need the customer to pay.
 *
 * @return list<string>
 */
function bakery_portal_billing_square_unpaid_statuses(): array {
    return ['UNPAID', 'PARTIALLY_PAID', 'PAYMENT_PENDING'];
}

function bakery_portal_billing_is_cod(array $order, array $customer = []): bool {
    if (array_key_exists('is_cod', $order)) {
        return !empty($order['is_cod']);
    }
    $terms = $order['payment_terms']
        ?? $customer['payment_terms']
        ?? $order['payment_collection']
        ?? $customer['payment_collection']
        ?? 'signature';
    if (function_exists('bakery_payment_terms_is_cod')) {
        return bakery_payment_terms_is_cod($terms);
    }
    return strtolower(trim((string)$terms)) === 'cod';
}

/**
 * Customer-facing payment label for one confirmed delivery.
 *
 * @return array{key:string,label:string,detail:string,pay_url:string,open_invoice:bool}
 */
function bakery_portal_billing_settlement(array $order): array {
    if (!empty($order['settlement']) && is_array($order['settlement'])) {
        return $order['settlement'];
    }
    return bakery_billing_settlement_row($order);
}

function bakery_portal_billing_payment_label(array $order, array $customer = []) {
    $settlement = bakery_portal_billing_settlement($order);
    $snapshot = (float)$settlement['snapshot_total'];
    $openBalance = (float)$settlement['open_balance'];
    $squareStatus = strtoupper(trim((string)($settlement['square_status'] ?? $order['square_status'] ?? '')));
    $payUrl = trim((string)($order['square_public_url'] ?? ''));
    $collected = $settlement['cod_collected'];

    if ($squareStatus === 'PAID') {
        return [
            'key' => 'paid',
            'label' => bakery_portal_copy('portal.billing_status_paid', [], 'Paid', 'Pagado'),
            'detail' => bakery_portal_copy(
                'portal.billing_status_paid_detail',
                [],
                'This invoice is paid.',
                'Esta factura está pagada.'
            ),
            'pay_url' => '',
            'open_invoice' => false,
        ];
    }

    if (in_array($squareStatus, bakery_portal_billing_square_unpaid_statuses(), true)) {
        return [
            'key' => 'pay_now',
            'label' => bakery_portal_copy('portal.billing_status_pay_now', [], 'Pay now', 'Pagar ahora'),
            'detail' => bakery_portal_copy(
                'portal.billing_status_pay_now_detail',
                [],
                'Open the payment link to pay this invoice.',
                'Abra el enlace de pago para pagar esta factura.'
            ),
            'pay_url' => preg_match('#^https://#i', $payUrl) ? $payUrl : '',
            'open_invoice' => true,
        ];
    }

    $beingChecked = !empty($order['pricing_issue']) || $snapshot <= 0;
    if ($beingChecked) {
        return [
            'key' => 'being_checked',
            'label' => bakery_portal_copy(
                'portal.billing_status_being_checked',
                [],
                'Being checked',
                'En revisión'
            ),
            'detail' => bakery_portal_copy(
                'portal.billing_status_being_checked_detail',
                [],
                'The bakery is checking this delivery before it is billed.',
                'La panadería está revisando esta entrega antes de cobrarla.'
            ),
            'pay_url' => '',
            'open_invoice' => false,
        ];
    }

    if (bakery_portal_billing_is_cod($order, $customer) && !empty($order['delivery_confirmed_at'])) {
        if ($collected !== null && $collected > 0 && $openBalance > 0.005) {
            $params = [
                'collected' => bakery_portal_billing_money($collected),
                'due' => bakery_portal_billing_money($openBalance),
            ];
            return [
                'key' => 'cod_partial',
                'label' => bakery_portal_copy(
                    'portal.billing_status_cod_partial',
                    $params,
                    'Collected :collected, due :due',
                    'Cobrado :collected, pendiente :due'
                ),
                'detail' => bakery_portal_copy(
                    'portal.billing_status_cod_partial_detail',
                    $params,
                    'The driver recorded :collected. :due is still due.',
                    'El repartidor registró :collected. Aún se deben :due.'
                ),
                'pay_url' => '',
                'open_invoice' => false,
            ];
        }
        if ($collected !== null && $collected > 0) {
            $amount = bakery_portal_billing_money($collected);
            return [
                'key' => 'cod_collected',
                'label' => bakery_portal_copy(
                    'portal.billing_status_cod_collected',
                    ['amount' => $amount],
                    'COD collected :amount',
                    'Cobrado en entrega :amount'
                ),
                'detail' => bakery_portal_copy(
                    'portal.billing_status_cod_collected_detail',
                    ['amount' => $amount],
                    'The driver recorded :amount at delivery.',
                    'El repartidor registró :amount en la entrega.'
                ),
                'pay_url' => '',
                'open_invoice' => false,
            ];
        }
        $due = bakery_portal_billing_money($openBalance > 0 ? $openBalance : $snapshot);
        return [
            'key' => 'cod_due',
            'label' => bakery_portal_copy(
                'portal.billing_status_cod_due',
                ['amount' => $due],
                'COD due :amount',
                'Pago contra entrega :amount'
            ),
            'detail' => bakery_portal_copy(
                'portal.billing_status_cod_due_detail',
                ['amount' => $due],
                'This delivery is cash on delivery. :amount is due.',
                'Esta entrega se paga contra entrega. Se deben :amount.'
            ),
            'pay_url' => '',
            'open_invoice' => false,
        ];
    }

    return [
        'key' => 'delivered',
        'label' => bakery_portal_copy('portal.billing_status_delivered', [], 'Delivered', 'Entregado'),
        'detail' => bakery_portal_copy(
            'portal.billing_status_delivered_detail',
            [],
            'This delivery is on your account.',
            'Esta entrega está en su cuenta.'
        ),
        'pay_url' => '',
        'open_invoice' => false,
    ];
}

/**
 * Whether a confirmed delivery should appear on the customer portal list.
 * Pricing-issue and $0 rows stay visible as "Being checked".
 */
function bakery_portal_billing_invoice_visible(array $invoice) {
    return !empty($invoice['delivery_confirmed_at']);
}

/**
 * Whether staff can send or the portal invoice document can open this row.
 * Kept separate so $0 / pricing-issue rows can still appear on the list.
 */
function bakery_portal_billing_invoice_sendable(array $invoice) {
    if (empty($invoice['delivery_confirmed_at'])) {
        return false;
    }
    if (!empty($invoice['pricing_issue'])) {
        return false;
    }
    return bakery_portal_billing_snapshot_amount($invoice) > 0;
}

/**
 * Verify that a daily order belongs to the portal customer and is customer-visible.
 */
function bakery_portal_billing_verify_order(PDO $db, $customerId, $orderId) {
    $customerId = (int)$customerId;
    $orderId = (int)$orderId;
    if ($customerId <= 0 || $orderId <= 0) {
        return false;
    }
    $stmt = $db->prepare(
        'SELECT do.id FROM daily_orders do
         WHERE do.id = ? AND do.customer_id = ? AND do.delivery_confirmed_at IS NOT NULL
         LIMIT 1'
    );
    $stmt->execute([$orderId, $customerId]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Load one customer-visible invoice with line items and historical snapshot pricing.
 *
 * @return array|null
 */
function bakery_portal_billing_load_invoice(PDO $db, $customerId, $orderId) {
    if (!bakery_portal_billing_verify_order($db, $customerId, $orderId)) {
        return null;
    }

    $orders = bakery_billing_query_orders($db, [
        'start_date' => '2000-01-01',
        'end_date' => '2099-12-31',
        'customer_id' => (int)$customerId,
        'status' => 'all',
    ]);
    $order = null;
    foreach ($orders as $row) {
        if ((int)$row['id'] === (int)$orderId) {
            $order = $row;
            break;
        }
    }
    if (!$order) {
        return null;
    }

    $itemsByOrder = bakery_billing_load_items($db, [(int)$orderId]);
    $enriched = bakery_billing_enrich_orders([$order], $itemsByOrder);
    $invoice = $enriched[0] ?? null;
    if (!$invoice || !bakery_portal_billing_invoice_sendable($invoice)) {
        return null;
    }

    $customer = bakery_customer_record_load_customer($db, (int)$customerId);
    $invoice['customer'] = $customer;
    $invoice['customer_payment'] = bakery_portal_billing_payment_label($invoice, $customer ?: []);
    $invoice['invoice_total'] = bakery_portal_billing_snapshot_amount($invoice);

    return $invoice;
}

/**
 * Customer billing account summary for a date range (portal-safe filtering).
 *
 * @return array<string, mixed>
 */
function bakery_portal_billing_account(PDO $db, $customerId, $startDate, $endDate, $searchQ = '') {
    $account = bakery_billing_customer_account($db, (int)$customerId, $startDate, $endDate);
    $customer = $account['customer'];

    $visible = array_values(array_filter($account['invoices'], 'bakery_portal_billing_invoice_visible'));
    if ($searchQ !== '') {
        $visible = bakery_billing_filter_search($visible, $searchQ);
    }

    $openInvoiceCount = 0;
    $deliveredTotal = 0.0;
    $collectedTotal = 0.0;
    $openTotal = 0.0;
    $countedInvoiceCount = 0;

    foreach ($visible as &$inv) {
        $inv['settlement'] = bakery_portal_billing_settlement($inv);
        $inv['customer_payment'] = bakery_portal_billing_payment_label($inv, $customer);
        $inv['display_total'] = (float)$inv['settlement']['snapshot_total'];
        $inv['order_date_label'] = bakery_portal_format_date((string)$inv['order_date'], true);
        $inv['invoice_date_label'] = bakery_portal_format_date((string)$inv['invoice_date'], true);
        $statusKey = (string)($inv['customer_payment']['key'] ?? '');
        if ($statusKey === 'being_checked') {
            continue;
        }
        $countedInvoiceCount++;
        $deliveredTotal += (float)$inv['display_total'];
        $collectedTotal += bakery_portal_billing_collected_amount($inv);
        if (!empty($inv['customer_payment']['open_invoice'])) {
            $openInvoiceCount++;
        }
        // Every counted row adds what is still owed, so Delivered = Collected + Open
        // also holds for invoice-terms rows not yet sent to Square.
        $openTotal += max(0.0, (float)($inv['settlement']['open_balance'] ?? 0));
    }
    unset($inv);

    return [
        'customer' => $customer,
        'start_date' => $startDate,
        'end_date' => $endDate,
        'invoices' => $visible,
        'period_total' => round($deliveredTotal, 2),
        'invoice_count' => $countedInvoiceCount,
        'counted_invoice_count' => $countedInvoiceCount,
        'open_invoice_count' => $openInvoiceCount,
        'delivered_total' => round($deliveredTotal, 2),
        'collected_total' => round($collectedTotal, 2),
        'open_total' => round($openTotal, 2),
        'statements' => $account['statements'],
        'payment_note' => bakery_portal_copy(
            'portal.billing_payment_note',
            [],
            'Amounts come from the confirmed delivery. Pay now opens the existing payment link. Nothing is charged automatically.',
            'Los importes salen de la entrega confirmada. Pagar ahora abre el enlace de pago existente. No se cobra nada automáticamente.'
        ),
    ];
}

/**
 * Money already collected for one delivery: Square paid snapshot, or COD recorded.
 */
function bakery_portal_billing_collected_amount(array $invoice): float {
    $statusKey = (string)(($invoice['customer_payment']['key'] ?? ''));
    if ($statusKey === '') {
        $labeled = bakery_portal_billing_payment_label($invoice);
        $statusKey = (string)($labeled['key'] ?? '');
        $invoice['customer_payment'] = $labeled;
    }
    $settlement = bakery_portal_billing_settlement($invoice);
    if ($statusKey === 'paid') {
        return (float)$settlement['snapshot_total'];
    }
    if (in_array($statusKey, ['cod_collected', 'cod_partial'], true)) {
        return round((float)($settlement['cod_collected'] ?? 0), 2);
    }
    return 0.0;
}

/**
 * Portal statement for one customer and period, with collected and open amounts.
 *
 * @return array<string, mixed>
 */
function bakery_portal_billing_statement(PDO $db, $customerId, $startDate, $endDate, $statementDate = null) {
    $account = bakery_portal_billing_account($db, (int)$customerId, $startDate, $endDate);
    $lines = [];
    foreach ($account['invoices'] as $inv) {
        $lines[] = [
            'daily_order_id' => (int)$inv['id'],
            'invoice_number' => $inv['invoice_number'],
            'order_date' => $inv['order_date'],
            'invoice_date' => $inv['invoice_date'],
            'order_date_label' => $inv['order_date_label'],
            'invoice_date_label' => $inv['invoice_date_label'],
            'amount' => (float)$inv['display_total'],
            'status' => $inv['status'],
            'customer_payment' => $inv['customer_payment'],
            'amount_collected' => $inv['amount_collected'] ?? null,
            'square_status' => $inv['square_status'] ?? '',
            'square_public_url' => $inv['square_public_url'] ?? '',
            'sendable' => bakery_portal_billing_invoice_sendable($inv),
        ];
    }

    return [
        'customer' => $account['customer'],
        'period_start' => $startDate,
        'period_end' => $endDate,
        'statement_date' => $statementDate ?: date('Y-m-d'),
        'invoices' => $lines,
        'invoice_count' => (int)$account['invoice_count'],
        'total_amount' => $account['delivered_total'],
        'delivered_total' => $account['delivered_total'],
        'collected_total' => $account['collected_total'],
        'open_total' => $account['open_total'],
        'open_invoice_count' => $account['open_invoice_count'],
        'balance_note' => bakery_portal_copy(
            'portal.statement_balance_note',
            [],
            'Delivered, collected, and open amounts cover confirmed deliveries in this period. A running balance for invoice accounts is not shown here.',
            'Los importes entregados, cobrados y pendientes cubren las entregas confirmadas de este período. Aquí no se muestra un saldo acumulado de las cuentas a factura.'
        ),
        'company' => [
            'name' => defined('SITE_NAME') ? SITE_NAME : 'Sour Flour Bakery',
            'tagline' => bakery_portal_copy(
                'portal.statement_tagline',
                [],
                'Artisan Breads & Pastries',
                'Panes y pan dulce artesanales'
            ),
        ],
    ];
}

/**
 * Resolve preset date ranges for customer billing filters.
 *
 * @return array{start_date:string,end_date:string,label:string}
 */
function bakery_portal_billing_date_preset($preset) {
    $today = date('Y-m-d');
    switch ($preset) {
        case 'prev_month':
            $start = date('Y-m-01', strtotime('first day of previous month'));
            $end = date('Y-m-t', strtotime('last day of previous month'));
            return [
                'start_date' => $start,
                'end_date' => $end,
                'label' => bakery_portal_copy('portal.billing_prev_month', [], 'Previous month', 'Mes anterior'),
            ];
        case 'current_month':
        default:
            return [
                'start_date' => date('Y-m-01'),
                'end_date' => $today,
                'label' => bakery_portal_copy('portal.billing_current_month', [], 'Current month', 'Mes actual'),
            ];
    }
}

/**
 * Customer-safe invoice summary CSV rows.
 *
 * @return array<int, array<string, scalar|null>>
 */
function bakery_portal_billing_summary_export_rows(PDO $db, $customerId, $startDate, $endDate) {
    $account = bakery_portal_billing_account($db, $customerId, $startDate, $endDate);
    $rows = [];
    foreach ($account['invoices'] as $inv) {
        $rows[] = [
            'invoice_id' => $inv['invoice_number'],
            'invoice_date' => $inv['invoice_date'],
            'delivery_date' => $inv['order_date'],
            'amount' => $inv['display_total'],
        ];
    }
    return $rows;
}

/**
 * Customer-safe line-item CSV rows (historical snapshot pricing only).
 *
 * @return array<int, array<string, scalar|null>>
 */
function bakery_portal_billing_line_export_rows(PDO $db, $customerId, $startDate, $endDate) {
    $account = bakery_portal_billing_account($db, $customerId, $startDate, $endDate);
    $rows = [];
    foreach ($account['invoices'] as $inv) {
        foreach ($inv['items'] as $line) {
            $qty = $line['delivered_quantity'] ?? $line['quantity'];
            if ((int)$qty <= 0) {
                continue;
            }
            $unitPrice = (float)$line['unit_price'];
            $lineTotal = $line['delivered_quantity'] !== null
                ? round($unitPrice * (int)$line['delivered_quantity'], 2)
                : (float)$line['line_total'];
            $noChargeLabel = function_exists('bakery_billing_line_no_charge_label')
                ? bakery_billing_line_no_charge_label($line)
                : '';
            if ($unitPrice <= 0 && $lineTotal <= 0 && $noChargeLabel === '') {
                continue;
            }
            $product = (string)$line['product_name'];
            if ($noChargeLabel !== '') {
                $product .= ' - ' . $noChargeLabel;
            }
            $rows[] = [
                'invoice_id' => $inv['invoice_number'],
                'delivery_date' => $inv['order_date'],
                'product' => $product,
                'quantity' => (int)$qty,
                'unit_price' => $unitPrice,
                'line_amount' => $lineTotal,
            ];
        }
    }
    return $rows;
}

/**
 * Encode rows as CSV string.
 *
 * @param array<int, string> $headers
 * @param array<int, array<string, scalar|null>> $rows
 */
function bakery_portal_billing_csv_content(array $headers, array $rows) {
    $lines = [implode(',', $headers)];
    foreach ($rows as $row) {
        $fields = [];
        foreach ($headers as $h) {
            $val = $row[$h] ?? '';
            if ($val === null) {
                $fields[] = '';
                continue;
            }
            $str = (string)$val;
            if (strpos($str, ',') !== false || strpos($str, '"') !== false || strpos($str, "\n") !== false) {
                $str = '"' . str_replace('"', '""', $str) . '"';
            }
            $fields[] = $str;
        }
        $lines[] = implode(',', $fields);
    }
    return implode("\r\n", $lines) . "\r\n";
}

/**
 * Stable delivery detail URL for Agent 4 integration.
 */
function bakery_portal_delivery_url($orderDate, $dailyOrderId = null) {
    if ($dailyOrderId !== null && (int)$dailyOrderId > 0) {
        return 'customer_portal_delivery.php?id=' . (int)$dailyOrderId;
    }
    return 'customer_portal_delivery.php?date=' . urlencode((string)$orderDate);
}

/**
 * Log meaningful customer billing self-service events (not page views).
 */
function bakery_portal_billing_log_event(PDO $db, $customerId, $eventType, $summary, array $meta = []) {
    if (!function_exists('bakery_record_operational_event')) {
        return;
    }
    bakery_record_operational_event($db, $eventType, $summary, [
        'customer_id' => (int)$customerId,
        'daily_order_id' => isset($meta['daily_order_id']) ? (int)$meta['daily_order_id'] : null,
        'invoice_ref' => $meta['invoice_ref'] ?? null,
        'actor_role' => 'customer_portal',
        'metadata' => $meta,
    ]);
}

/**
 * Disk path for a stored driver photo, using the same helper staff pages use.
 */
function bakery_portal_photo_disk_path(array $photo): string {
    return bakery_driver_photo_disk_path((string)($photo['file_path'] ?? ''));
}

function bakery_portal_photo_file_exists(array $photo): bool {
    return bakery_portal_photo_disk_path($photo) !== '';
}

function bakery_portal_photo_url(int $photoId, bool $thumb = false): string {
    $url = 'customer_portal_delivery_photo.php?id=' . $photoId;
    if ($thumb) {
        $url .= '&size=thumb';
    }
    return $url;
}

/**
 * Proof photos for history rows, one query for the listed dates.
 * A thumbnail is returned only when the file is on disk.
 *
 * @param array<int, array<string, mixed>> $historyRows
 * @return array<int, array<int, array<string, mixed>>> keyed by daily_order_id
 */
function bakery_portal_history_proof_photos(PDO $db, int $customerId, array $historyRows): array {
    $byOrder = [];
    if ($customerId <= 0 || !$historyRows || !function_exists('table_exists') || !table_exists($db, 'driver_photos')) {
        return $byOrder;
    }

    $dates = [];
    $orderByDate = [];
    foreach ($historyRows as $row) {
        $orderId = (int)($row['daily_order_id'] ?? 0);
        $date = (string)($row['date'] ?? '');
        if ($orderId <= 0 || $date === '') {
            continue;
        }
        $dates[$date] = true;
        $orderByDate[$date][] = $orderId;
        $byOrder[$orderId] = [];
    }
    if (!$dates) {
        return $byOrder;
    }

    $dateList = array_keys($dates);
    $marks = implode(',', array_fill(0, count($dateList), '?'));
    $stmt = $db->prepare(
        "SELECT id, delivery_date, file_path, photo_type, mime_type
         FROM driver_photos
         WHERE customer_id = ? AND delivery_date IN ({$marks})
         ORDER BY created_at DESC, id DESC"
    );
    $stmt->execute(array_merge([$customerId], $dateList));
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $photo) {
        if (!bakery_portal_photo_file_exists($photo)) {
            continue;
        }
        $date = (string)$photo['delivery_date'];
        foreach ($orderByDate[$date] ?? [] as $orderId) {
            $byOrder[$orderId][] = [
                'id' => (int)$photo['id'],
                'photo_type' => (string)($photo['photo_type'] ?? 'After'),
                'url' => bakery_portal_photo_url((int)$photo['id'], false),
                'thumb_url' => bakery_portal_photo_url((int)$photo['id'], true),
            ];
        }
    }
    return $byOrder;
}

/**
 * Confirm a photo belongs to this customer and to one of their deliveries.
 *
 * @return array<string, mixed>|null
 */
function bakery_portal_photo_for_customer_delivery(PDO $db, int $customerId, int $photoId) {
    if (!function_exists('table_exists') || !table_exists($db, 'driver_photos') || $customerId <= 0 || $photoId <= 0) {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT p.id, p.customer_id, p.delivery_date, p.file_path, p.mime_type, p.photo_type
         FROM driver_photos p
         INNER JOIN daily_orders o
           ON o.customer_id = p.customer_id AND o.order_date = p.delivery_date
         WHERE p.id = ? AND p.customer_id = ?
         LIMIT 1'
    );
    $stmt->execute([$photoId, $customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
