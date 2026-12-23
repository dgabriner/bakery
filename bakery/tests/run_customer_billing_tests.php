<?php
/**
 * Customer portal billing — authorization and payment-label tests.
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
require_once $root . '/includes/customer_billing.php';
require_once $root . '/includes/square_invoices.php';

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$GLOBALS['TEST_PASS'] = 0;
$GLOBALS['TEST_FAIL'] = 0;

function assert_true($condition, $message) {
    if ($condition) {
        echo "PASS  $message\n";
        $GLOBALS['TEST_PASS']++;
        return true;
    }
    echo "FAIL  $message\n";
    $GLOBALS['TEST_FAIL']++;
    return false;
}

// ── Money visibility phase 1: computed read-first balances + AR aging ────────
require_once $root . '/includes/billing_aging.php';

$agingSource = (string)@file_get_contents($root . '/includes/billing_aging.php');
assert_true($agingSource !== '', 'Aging source readable');
assert_true(
    strpos($agingSource, "column_exists(\$db, 'daily_orders', 'square_status')") !== false,
    'Aging source guards square_status behind a column_exists check'
);
assert_true(strpos($agingSource, "= 'PAID'") !== false, 'Settlement test is Square status PAID');
assert_true(
    strpos($agingSource, 'INSERT INTO') === false
        && strpos($agingSource, 'UPDATE ') === false
        && strpos($agingSource, 'DELETE FROM') === false,
    'Aging helpers are pure reads (no INSERT/UPDATE/DELETE)'
);
assert_true(
    strpos($agingSource, "status IN ('delivered', 'invoiced')") !== false,
    'Balances count delivered and invoiced statuses only'
);
assert_true(strpos($agingSource, '0.005') !== false, 'Cent tolerance 0.005 is pinned in aging source');

$agingOrderIds = [];
$agingCustomerIds = [];
try {
    bakery_square_ensure_schema($db);
    $squareColReady = column_exists($db, 'daily_orders', 'square_status');

    $custInsert = static function (PDO $db, $name) use (&$agingCustomerIds) {
        $db->prepare('INSERT INTO customers (name, zone, payment_collection, is_active) VALUES (?, ?, ?, 1)')
            ->execute([$name, 'Test Zone', 'cod']);
        $id = (int)$db->lastInsertId();
        $agingCustomerIds[] = $id;
        return $id;
    };
    $orderInsert = static function (
        PDO $db,
        $customerId,
        $orderDate,
        $status,
        $total,
        $collected,
        $squareStatus,
        $confirmed = true
    ) use (&$agingOrderIds) {
        $cols = 'customer_id, order_date, status, total_amount, delivery_order_total, delivery_pricing_label';
        $marks = '?, ?, ?, ?, ?, ?';
        $params = [$customerId, $orderDate, $status, $total, $total, 'aging test snapshot'];
        if ($confirmed) {
            $cols .= ', delivered_pieces, delivery_confirmed_at';
            $marks .= ', ?, ?';
            $params[] = 12;
            $params[] = $orderDate . ' 09:00:00';
        }
        if ($collected !== null && column_exists($db, 'daily_orders', 'amount_collected')) {
            $cols .= ', amount_collected';
            $marks .= ', ?';
            $params[] = $collected;
        }
        if ($squareStatus !== null && column_exists($db, 'daily_orders', 'square_status')) {
            $cols .= ', square_status';
            $marks .= ', ?';
            $params[] = $squareStatus;
        }
        $db->prepare("INSERT INTO daily_orders ($cols) VALUES ($marks)")->execute($params);
        $orderId = (int)$db->lastInsertId();
        $agingOrderIds[] = $orderId;
        return $orderId;
    };

    $customerA = $custInsert($db, '__aging_a_' . uniqid());
    $customerB = $custInsert($db, '__aging_b_' . uniqid());
    $customerC = $custInsert($db, '__aging_c_' . uniqid());

    $oldDate = (new DateTimeImmutable('-45 days'))->format('Y-m-d');
    $newDate = (new DateTimeImmutable('-10 days'))->format('Y-m-d');

    // Customer A: partial COD collection + fresh uncollected delivery.
    $ordA1 = $orderInsert($db, $customerA, $oldDate, 'delivered', 100.00, 40.00, null);
    $ordA2 = $orderInsert($db, $customerA, $newDate, 'delivered', 50.00, null, null);

    // Customer B: Square-settled / tolerance edge / invoiced-but-unpaid.
    $bOld2 = (new DateTimeImmutable('-44 days'))->format('Y-m-d');
    $bOld3 = (new DateTimeImmutable('-43 days'))->format('Y-m-d');
    $bOld4 = (new DateTimeImmutable('-42 days'))->format('Y-m-d');
    $ordB1 = $orderInsert($db, $customerB, $oldDate, 'delivered', 75.00, null, 'PAID');
    $ordB2 = $orderInsert($db, $customerB, $bOld2, 'delivered', 33.33, 33.32, null);
    $ordB3 = $orderInsert($db, $customerB, $bOld3, 'delivered', 10.00, 9.996, null);
    $ordB4 = $orderInsert($db, $customerB, $bOld4, 'invoiced', 20.00, null, 'UNPAID');

    // Customer C: only an unconfirmed order — never counted.
    $orderInsert($db, $customerC, $oldDate, 'ready', 500.00, null, null, false);

    $loadOrder = static function (PDO $db, $orderId) {
        $stmt = $db->prepare('SELECT * FROM daily_orders WHERE id = ?');
        $stmt->execute([$orderId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    };

    assert_true(abs(bakery_billing_order_outstanding($loadOrder($db, $ordA1)) - 60.00) < 0.001, 'Per-order outstanding subtracts COD collected');
    assert_true(abs(bakery_billing_order_outstanding($loadOrder($db, $ordA2)) - 50.00) < 0.001, 'Null amount_collected counts full snapshot total');

    $settleA1 = bakery_billing_settlement_row($loadOrder($db, $ordA1));
    assert_true(
        abs((float)$settleA1['snapshot_total'] - (float)$loadOrder($db, $ordA1)['delivery_order_total']) < 0.001
            && abs((float)$settleA1['cod_collected'] - 40.00) < 0.001
            && abs((float)$settleA1['open_balance'] - 60.00) < 0.001,
        'Settlement row exposes snapshot · COD · open balance from existing fields'
    );
    assert_true(bakery_billing_square_status_failed('CANCELED'), 'Canceled Square counts as failed for filters');
    assert_true(!bakery_billing_square_status_failed('UNPAID'), 'Unpaid Square is not a failed filter');

    if ($squareColReady) {
        assert_true(bakery_billing_order_outstanding($loadOrder($db, $ordB1)) === 0.0, 'Square PAID delivery settles fully');
        assert_true(abs(bakery_billing_order_outstanding($loadOrder($db, $ordB4)) - 20.00) < 0.001, 'Invoiced-but-unpaid stays outstanding');
        assert_true(bakery_billing_order_outstanding(['delivery_order_total' => 75.00], true) === 0.0, 'Explicit settled override zeroes remainder');
    } else {
        echo "SKIP  square_status column missing; PAID-exclusion covered by source contract\n";
    }

    assert_true(abs(bakery_billing_order_outstanding($loadOrder($db, $ordB2)) - 0.01) < 0.0005, 'One-cent remainder survives cent tolerance');
    assert_true(bakery_billing_order_outstanding($loadOrder($db, $ordB3)) <= bakery_billing_outstanding_tolerance(), 'Sub-cent remainder treated as settled');

    $balances = bakery_billing_customer_balances($db);
    $rowA = $balances[$customerA] ?? null;
    $rowB = $balances[$customerB] ?? null;

    assert_true(is_array($rowA), 'Customer A appears in balances aggregation');
    if (is_array($rowA)) {
        assert_true(abs((float)$rowA['outstanding_total'] - 110.00) < 0.001, 'Customer A outstanding totals 60 + 50 = 110.00');
        assert_true((int)$rowA['outstanding_count'] === 2, 'Customer A has two outstanding deliveries');
        assert_true((int)$rowA['settled_count'] === 0, 'Customer A has no settled deliveries');
        assert_true(
            $rowA['oldest_outstanding_date'] === $oldDate,
            'Oldest outstanding date is the oldest unpaid confirmation'
        );
        assert_true(
            (int)$rowA['oldest_days'] >= 44 && (int)$rowA['oldest_days'] <= 46,
            'Oldest days computed from oldest confirmation (~45)'
        );
    }

    assert_true(is_array($rowB), 'Customer B appears in balances aggregation');
    if (is_array($rowB)) {
        assert_true(abs((float)$rowB['outstanding_total'] - 20.01) < 0.001, 'Customer B outstanding is 0.01 + 20.00 (Square-settled excluded)');
        assert_true((int)$rowB['outstanding_count'] === 2, 'Customer B has two outstanding deliveries');
        assert_true((int)$rowB['settled_count'] === 2, 'Customer B settled_count covers Square-PAID plus sub-cent rows');
    }

    assert_true(!isset($balances[$customerC]), 'Unconfirmed-only customer never appears in balances');

    $balanceC = bakery_billing_customer_balance($db, $customerC);
    assert_true((float)$balanceC['outstanding_total'] === 0.0 && (int)$balanceC['outstanding_count'] === 0, 'Scoped balance returns zeros for clean customer');
    assert_true(trim((string)$balanceC['customer_name']) !== '', 'Scoped balance still resolves customer name when clean');
    assert_true((int)$balanceC['settled_count'] === 0, 'Unconfirmed order does not count as settled context either');

    $balanceMissing = bakery_billing_customer_balance($db, 999999999);
    assert_true(
        (float)$balanceMissing['outstanding_total'] === 0.0
            && (int)$balanceMissing['outstanding_count'] === 0
            && $balanceMissing['customer_name'] === '',
        'Unknown customer gets null-safe zero balance'
    );
} catch (Throwable $e) {
    assert_true(false, 'Aging fixture: ' . $e->getMessage());
} finally {
    if ($agingOrderIds) {
        $in = implode(',', array_map('intval', $agingOrderIds));
        $db->exec('DELETE FROM daily_order_items WHERE daily_order_id IN (' . $in . ')');
        $db->exec('DELETE FROM daily_orders WHERE id IN (' . $in . ')');
    }
    if ($agingCustomerIds) {
        $inC = implode(',', array_map('intval', $agingCustomerIds));
        $db->exec('DELETE FROM daily_orders WHERE customer_id IN (' . $inC . ')');
        $db->exec('DELETE FROM customers WHERE id IN (' . $inC . ')');
    }
}

// ── Aging i18n parity (en + es) ──────────────────────────────────────────────
$agingEn = include $root . '/lang/en.php';
$agingEs = include $root . '/lang/es.php';
$agingKeys = [
    'billing.balances_aria',
    'billing.balances_chip_all',
    'billing.balances_chip_outstanding',
    'billing.balances_chip_aging30',
    'billing.balances_chip_unpaid14',
    'billing.balances_chip_cod_turnin',
    'billing.balances_chip_square_failed',
    'billing.settlement_row',
    'billing.balances_summary',
    'billing.balances_none',
    'hub.balance_label',
    'hub.balance_due',
    'hub.balance_current',
    'hub.balance_none',
    'billing.export_bad_range',
    'billing.export_failed',
];
foreach ($agingKeys as $agingKey) {
    assert_true(isset($agingEn[$agingKey]) && trim((string)$agingEn[$agingKey]) !== '', "en key exists: {$agingKey}");
    assert_true(
        isset($agingEs[$agingKey]) && trim((string)$agingEs[$agingKey]) !== '' && $agingEs[$agingKey] !== $agingEn[$agingKey],
        "es key exists and is a genuine translation: {$agingKey}"
    );
}
assert_true(
    isset($agingEn['billing.balances_summary'])
        && strpos((string)$agingEn['billing.balances_summary'], ':n') !== false
        && strpos((string)$agingEn['billing.balances_summary'], ':total') !== false
        && strpos((string)$agingEn['billing.balances_summary'], ':m') !== false,
    'Summary key carries :n/:total/:m params'
);
assert_true(
    isset($agingEn['hub.balance_due'], $agingEs['hub.balance_due'])
        && strpos((string)$agingEn['hub.balance_due'], ':total') !== false
        && strpos((string)$agingEn['hub.balance_due'], ':days') !== false
        && strpos((string)$agingEs['hub.balance_due'], ':total') !== false
        && strpos((string)$agingEs['hub.balance_due'], ':days') !== false,
    'Hub balance-due key carries :total/:days params in both languages'
);
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('en', false);
$balanceColon = bakery_t('hub.balance_due', [':total' => '$12.50', ':days' => 6]);
$balancePlain = bakery_t('hub.balance_due', ['total' => '$12.50', 'days' => 6]);
assert_true($balanceColon === 'Balance due $12.50 · oldest 6 d', 'English balance-due line fills :total and :days');
assert_true($balancePlain === $balanceColon, 'Balance params accept total and :total');
assert_true(bakery_t('hub.balance_current') === 'Balance current', 'A known zero balance stays Balance current');
assert_true(bakery_t('hub.balance_none') === 'No balance on file', 'Missing balance uses a clear English string');
bakery_set_locale('es', false);
$balanceEs = bakery_t('hub.balance_due', ['total' => '$12.50', 'days' => 6]);
assert_true($balanceEs === 'Saldo pendiente $12.50 · más antiguo 6 d', 'Spanish balance-due line fills :total and :days');
assert_true(bakery_t('hub.balance_current') === 'Saldo al día', 'Spanish zero balance stays current');
$hubSrc = (string)file_get_contents($root . '/customer_record.php');
assert_true(
    strpos($hubSrc, "bakery_t('hub.balance_due'") !== false
        && strpos($hubSrc, "'total' =>") !== false
        && strpos($hubSrc, "'days' =>") !== false
        && strpos($hubSrc, "':total'") === false
        && strpos($hubSrc, 'hub.balance_current') !== false
        && strpos($hubSrc, 'hub.balance_none') !== false,
    'Customer Hub due branch passes total and days'
);

$badRange = bakery_billing_export_normalize_range('', '2026-10-07');
assert_true($badRange['ok'] === false, 'Unconfirmed empty export dates are rejected');
$swappedOk = bakery_billing_export_normalize_range('2026-13-01', '2026-10-07');
assert_true($swappedOk['ok'] === false, 'Impossible calendar dates are rejected');
$goodRange = bakery_billing_export_normalize_range('2098-01-01', '2098-01-02');
assert_true($goodRange['ok'] === true, 'A real unused range is accepted');
try {
    $emptyUnconfirmed = bakery_billing_export_rows($db, [
        'start_date' => '2098-01-01',
        'end_date' => '2098-01-02',
        'customer_id' => 0,
        'status' => 'all',
        'confirmed_only' => false,
        'sort' => 'date_asc',
    ]);
    assert_true($emptyUnconfirmed === [], 'Unconfirmed empty range exports no rows and does not throw');
    $badRows = bakery_billing_export_rows($db, [
        'start_date' => 'not-a-date',
        'end_date' => '2098-01-02',
        'confirmed_only' => false,
    ]);
    assert_true($badRows === [], 'Invalid export dates return an empty row set');
} catch (Throwable $e) {
    assert_true(false, 'Export range handling threw: ' . $e->getMessage());
}

$zeroCustomerId = 0;
$zeroOrderId = 0;
$zeroProductIds = [];
try {
    $db->prepare('INSERT INTO customers (name, zone, payment_collection, is_active) VALUES (?, ?, ?, 1)')
        ->execute(['Export Zero Lines', 'Test Zone', 'cod']);
    $zeroCustomerId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO products (name, price) VALUES (?, ?)')->execute(['Export Priced Loaf', 2.25]);
    $zeroProductIds[] = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO products (name, price) VALUES (?, ?)')->execute(['Export Zero Sample', 0]);
    $zeroProductIds[] = (int)$db->lastInsertId();
    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, delivery_order_total, delivery_pricing_label, delivered_pieces, delivery_confirmed_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$zeroCustomerId, '2097-04-04', 'delivered', 4.50, 4.50, 'export snapshot', 5, '2097-04-04 09:00:00']);
    $zeroOrderId = (int)$db->lastInsertId();
    $itemInsert = $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, delivered_quantity, unit_price, line_total)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $itemInsert->execute([$zeroOrderId, $zeroProductIds[0], 2, 2, 2.25, 4.50]);
    $itemInsert->execute([$zeroOrderId, $zeroProductIds[1], 3, 3, 0, 0]);
    $zeroRows = bakery_billing_export_rows($db, [
        'start_date' => '2097-04-04',
        'end_date' => '2097-04-04',
        'customer_id' => $zeroCustomerId,
        'status' => 'all',
        'confirmed_only' => true,
        'sort' => 'date_asc',
    ]);
    $zeroLineCount = 0;
    foreach ($zeroRows as $zeroRow) {
        if ((int)$zeroRow['daily_order_id'] === $zeroOrderId && (float)$zeroRow['line_total'] == 0.0) {
            $zeroLineCount++;
        }
    }
    assert_true(count($zeroRows) === 2, 'Export keeps every line, including the zero-dollar line');
    assert_true($zeroLineCount === 1, 'The zero-dollar line is present so counts reconcile');

    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, delivery_order_total, delivery_pricing_label)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$zeroCustomerId, '2097-04-05', 'pending', 0, 0, '']);
    $openOrderId = (int)$db->lastInsertId();
    $itemInsert->execute([$openOrderId, $zeroProductIds[1], 1, null, 0, 0]);
    $openRows = bakery_billing_export_rows($db, [
        'start_date' => '2097-04-05',
        'end_date' => '2097-04-05',
        'customer_id' => $zeroCustomerId,
        'status' => 'all',
        'confirmed_only' => false,
        'sort' => 'date_asc',
    ]);
    assert_true(count($openRows) === 1 && (float)$openRows[0]['line_total'] == 0.0, 'Unconfirmed range exports its zero line without throwing');
    $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$openOrderId]);
} catch (Throwable $e) {
    assert_true(false, 'Zero-line export fixture: ' . $e->getMessage());
} finally {
    if ($zeroOrderId > 0) {
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$zeroOrderId]);
        $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$zeroOrderId]);
    }
    if ($zeroCustomerId > 0) {
        $db->prepare('DELETE FROM daily_orders WHERE customer_id = ?')->execute([$zeroCustomerId]);
        $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$zeroCustomerId]);
    }
    if ($zeroProductIds !== []) {
        $inProducts = implode(',', array_map('intval', $zeroProductIds));
        $db->exec('DELETE FROM daily_order_items WHERE product_id IN (' . $inProducts . ')');
        $db->exec('DELETE FROM products WHERE id IN (' . $inProducts . ')');
    }
}

$exportSrc = (string)file_get_contents($root . '/billing_export.php');
assert_true(strpos($exportSrc, 'http_response_code(500)') === false, 'billing_export.php never sets HTTP 500');
assert_true(strpos($exportSrc, 'billing.export_bad_range') !== false, 'billing_export.php explains a bad date range');
$billingSrc = (string)file_get_contents($root . '/includes/billing.php');
assert_true(strpos($billingSrc, 'invoiceTotal <= 0') === false, 'export no longer drops zero-dollar invoices');
$panelSrc = (string)file_get_contents($root . '/includes/billing_panel_invoices.php');
assert_true(strpos($panelSrc, 'bakery_billing_settlement_row') !== false, 'Billing Center list renders settlement rows');
assert_true(
    strpos($panelSrc, 'unpaid14') !== false
        && strpos($panelSrc, 'cod_not_turned_in') !== false
        && strpos($panelSrc, 'square_failed') !== false,
    'Settlement filters are wired'
);

// Find two customers with confirmed deliveries if possible.
$customers = $db->query(
    'SELECT DISTINCT c.id
     FROM customers c
     JOIN daily_orders do ON do.customer_id = c.id
     WHERE do.delivery_confirmed_at IS NOT NULL
     ORDER BY c.id
     LIMIT 2'
)->fetchAll(PDO::FETCH_COLUMN);

if (count($customers) < 2) {
    echo "SKIP  Need at least two customers with confirmed deliveries\n";
} else {

$customerA = (int)$customers[0];
$customerB = (int)$customers[1];

$orderA = $db->prepare(
    'SELECT id FROM daily_orders
     WHERE customer_id = ? AND delivery_confirmed_at IS NOT NULL
     ORDER BY id DESC LIMIT 1'
);
$orderA->execute([$customerA]);
$orderAId = (int)$orderA->fetchColumn();

assert_true($orderAId > 0, 'Fixture: customer A has a confirmed order');
assert_true(
    bakery_portal_billing_verify_order($db, $customerA, $orderAId),
    'Ownership: customer A can access own order'
);
assert_true(
    !bakery_portal_billing_verify_order($db, $customerB, $orderAId),
    'IDOR: customer B cannot access customer A order'
);

$foreignInvoice = bakery_portal_billing_load_invoice($db, $customerB, $orderAId);
assert_true($foreignInvoice === null, 'IDOR: load_invoice returns null for wrong customer');

$ownInvoice = bakery_portal_billing_load_invoice($db, $customerA, $orderAId);
assert_true($ownInvoice !== null, 'Load invoice succeeds for owning customer');

$forbiddenLabels = ['Past Due', 'Unpaid', 'Balance Due', 'past due', 'unpaid', 'balance due'];
if ($ownInvoice) {
    $label = bakery_portal_billing_payment_label($ownInvoice, $ownInvoice['customer'] ?? []);
    foreach ($forbiddenLabels as $bad) {
        assert_true(
            stripos($label['label'], $bad) === false && stripos($label['detail'], $bad) === false,
            'Payment label does not contain forbidden AR term: ' . $bad
        );
    }
    assert_true(
        in_array($label['key'], ['paid', 'pay_now', 'cod_collected', 'cod_due', 'being_checked', 'delivered'], true),
        'Payment label uses customer-safe key'
    );
}

$start = date('Y-m-01', strtotime('-6 months'));
$end = date('Y-m-d');
$accountA = bakery_portal_billing_account($db, $customerA, $start, $end);
foreach ($accountA['invoices'] as $inv) {
    assert_true(
        (int)($inv['customer_id'] ?? $customerA) === $customerA || !isset($inv['customer_id']),
        'Account list scoped to requested customer'
    );
    assert_true(bakery_portal_billing_invoice_visible($inv), 'Account list only includes visible invoices');
}

$summaryRows = bakery_portal_billing_summary_export_rows($db, $customerA, $start, $end);
foreach ($summaryRows as $row) {
    assert_true(!array_key_exists('customer_id', $row), 'Summary CSV excludes customer_id');
    assert_true(!array_key_exists('customer_name', $row), 'Summary CSV excludes customer_name');
    assert_true(array_key_exists('invoice_id', $row), 'Summary CSV includes invoice_id');
}

$lineRows = bakery_portal_billing_line_export_rows($db, $customerA, $start, $end);
foreach ($lineRows as $row) {
    assert_true(!array_key_exists('pricing_label', $row), 'Line CSV excludes internal pricing_label');
    assert_true(!array_key_exists('memo', $row), 'Line CSV excludes internal memo');
}

}

$deliveryUrl = bakery_portal_delivery_url('2024-06-15', 42);
assert_true(
    strpos($deliveryUrl, 'customer_portal_delivery.php?id=42') !== false,
    'Delivery URL uses portal delivery page with order id'
);

// ── Loop 02: what do I owe ──────────────────────────────────────────────────
bakery_set_locale('en', false);
$oweCustomerIds = [];
$oweOrderIds = [];
$oweProductIds = [];
try {
    bakery_square_ensure_schema($db);

    $mkCustomer = static function (PDO $db, $name, $terms) use (&$oweCustomerIds) {
        $collection = $terms === 'cod' ? 'cod' : 'signature';
        $db->prepare('INSERT INTO customers (name, zone, payment_collection, payment_terms, is_active, portal_enabled) VALUES (?, ?, ?, ?, 1, 1)')
            ->execute([$name, 'Test Zone', $collection, $terms]);
        $id = (int)$db->lastInsertId();
        $oweCustomerIds[] = $id;
        return $id;
    };

    $db->prepare('INSERT INTO products (name, price) VALUES (?, ?)')->execute(['Portal Billing Loaf', 9.99]);
    $productId = (int)$db->lastInsertId();
    $oweProductIds[] = $productId;

    $mkOrder = static function (
        PDO $db,
        $customerId,
        $orderDate,
        $snapshot,
        $collected,
        $squareStatus,
        $squareUrl,
        $unitPrice,
        $qty
    ) use ($productId, &$oweOrderIds) {
        $cols = 'customer_id, order_date, status, total_amount, delivery_order_total, delivery_pricing_label, delivered_pieces, delivery_confirmed_at';
        $marks = '?, ?, ?, ?, ?, ?, ?, ?';
        $params = [$customerId, $orderDate, 'delivered', $snapshot, $snapshot, 'portal billing snapshot', $qty, $orderDate . ' 09:00:00'];
        if ($collected !== null) {
            $cols .= ', amount_collected';
            $marks .= ', ?';
            $params[] = $collected;
        }
        if ($squareStatus !== null && column_exists($db, 'daily_orders', 'square_status')) {
            $cols .= ', square_status, square_public_url, square_invoice_id';
            $marks .= ', ?, ?, ?';
            $params[] = $squareStatus;
            $params[] = $squareUrl;
            $params[] = 'sqinv_' . uniqid();
        }
        $db->prepare("INSERT INTO daily_orders ($cols) VALUES ($marks)")->execute($params);
        $orderId = (int)$db->lastInsertId();
        $oweOrderIds[] = $orderId;
        $db->prepare(
            'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, delivered_quantity, unit_price, line_total)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$orderId, $productId, $qty, $qty, $unitPrice, round($unitPrice * $qty, 2)]);
        return $orderId;
    };

    $codCustomer = $mkCustomer($db, '__portal_cod_' . uniqid(), 'cod');
    $invoiceCustomer = $mkCustomer($db, '__portal_inv_' . uniqid(), 'invoice');
    $codDate = (new DateTimeImmutable('-3 days'))->format('Y-m-d');
    $dueDate = (new DateTimeImmutable('-2 days'))->format('Y-m-d');
    $monthStartDt = new DateTimeImmutable('first day of last month');
    $monthStart = $monthStartDt->format('Y-m-d');
    $monthEnd = $monthStartDt->format('Y-m-t');
    $d1 = $monthStartDt->format('Y-m-d');
    $d2 = $monthStartDt->modify('+1 day')->format('Y-m-d');
    $d3 = $monthStartDt->modify('+2 days')->format('Y-m-d');

    $codCollectedId = $mkOrder($db, $codCustomer, $codDate, 42.50, 42.50, null, null, 8.50, 5);
    $codDueId = $mkOrder($db, $codCustomer, $dueDate, 42.50, null, null, null, 8.50, 5);

    $codAccount = bakery_portal_billing_account($db, $codCustomer, $codDate, $dueDate);
    $byId = [];
    foreach ($codAccount['invoices'] as $inv) {
        $byId[(int)$inv['id']] = $inv;
    }
    assert_true(isset($byId[$codCollectedId]), 'COD collected delivery stays on the billing list');
    bakery_set_locale('en', false);
    assert_true(
        ($byId[$codCollectedId]['customer_payment']['label'] ?? '') === 'COD collected $42.50',
        'COD collected $42.50 label'
    );
    assert_true(abs((float)$byId[$codCollectedId]['display_total'] - 42.50) < 0.001, 'COD collected row uses snapshot 42.50');
    assert_true(isset($byId[$codDueId]), 'COD due delivery stays on the billing list');
    assert_true(
        ($byId[$codDueId]['customer_payment']['key'] ?? '') === 'cod_due',
        'COD with nothing recorded shows COD due'
    );
    assert_true(
        ($byId[$codDueId]['customer_payment']['label'] ?? '') === 'COD due $42.50',
        'COD due label includes the snapshot total 42.50'
    );

    $db->prepare('UPDATE products SET price = 99.00 WHERE id = ?')->execute([$productId]);
    $afterCatalog = bakery_portal_billing_account($db, $codCustomer, $codDate, $codDate);
    assert_true(
        abs((float)$afterCatalog['invoices'][0]['display_total'] - 42.50) < 0.001,
        'Changing today catalog price does not reprice a delivered snapshot'
    );

    $paidId = $mkOrder($db, $invoiceCustomer, $d1, 10.00, null, 'PAID', 'https://squareup.com/pay/PAID', 10.00, 1);
    $unpaidId = $mkOrder($db, $invoiceCustomer, $d2, 20.00, null, 'UNPAID', 'https://squareup.com/pay/UNPAID', 20.00, 1);
    $codMonthId = $mkOrder($db, $invoiceCustomer, $d3, 30.00, 30.00, null, null, 30.00, 1);
    // The mixed-month customer is invoice-path; force the $30 row to read as COD collected.
    $db->prepare('UPDATE customers SET payment_terms = ?, payment_collection = ? WHERE id = ?')
        ->execute(['cod', 'cod', $invoiceCustomer]);

    $mixed = bakery_portal_billing_account($db, $invoiceCustomer, $monthStart, $monthEnd);
    $mixedById = [];
    foreach ($mixed['invoices'] as $inv) {
        $mixedById[(int)$inv['id']] = $inv;
    }
    assert_true(($mixedById[$paidId]['customer_payment']['key'] ?? '') === 'paid', 'Paid Square invoice shows Paid');
    assert_true(($mixedById[$paidId]['customer_payment']['label'] ?? '') === 'Paid', 'Paid Square invoice label is Paid');
    assert_true(($mixedById[$unpaidId]['customer_payment']['key'] ?? '') === 'pay_now', 'Unpaid Square invoice shows Pay now');
    assert_true(
        ($mixedById[$unpaidId]['customer_payment']['pay_url'] ?? '') === 'https://squareup.com/pay/UNPAID',
        'Unpaid Square invoice keeps the existing pay link'
    );
    assert_true((int)$mixed['open_invoice_count'] === 1, 'Open invoices counts the unpaid Square invoice once');
    $paidCounted = 0;
    foreach ($mixed['invoices'] as $inv) {
        if (!empty($inv['customer_payment']['open_invoice']) && (int)$inv['id'] === $paidId) {
            $paidCounted++;
        }
    }
    assert_true($paidCounted === 0, 'Paid Square invoice is not counted in Open invoices');

    $statement = bakery_portal_billing_statement($db, $invoiceCustomer, $monthStart, $monthEnd, $monthEnd);
    assert_true(abs((float)$statement['delivered_total'] - 60.00) < 0.001, 'Statement delivered total is 60.00');
    assert_true(abs((float)$statement['collected_total'] - 40.00) < 0.001, 'Statement collected total is 40.00');
    assert_true(abs((float)$statement['open_total'] - 20.00) < 0.001, 'Statement open total is 20.00');
    assert_true(
        abs(((float)$statement['collected_total'] + (float)$statement['open_total']) - (float)$statement['delivered_total']) < 0.001,
        'Statement delivered equals collected plus open'
    );

    $zeroCustomer = $mkCustomer($db, '__portal_zero_' . uniqid(), 'invoice');
    $zeroDate = (new DateTimeImmutable('-4 days'))->format('Y-m-d');
    $zeroId = $mkOrder($db, $zeroCustomer, $zeroDate, 0.00, null, null, null, 0.00, 2);
    $issueDate = (new DateTimeImmutable('-5 days'))->format('Y-m-d');
    $issueId = $mkOrder($db, $zeroCustomer, $issueDate, 12.00, null, null, null, 0.00, 2);
    $zeroAccount = bakery_portal_billing_account($db, $zeroCustomer, $issueDate, $zeroDate);
    $zeroById = [];
    foreach ($zeroAccount['invoices'] as $inv) {
        $zeroById[(int)$inv['id']] = $inv;
    }
    assert_true(isset($zeroById[$zeroId]), '$0 delivery stays on the billing list');
    assert_true(($zeroById[$zeroId]['customer_payment']['key'] ?? '') === 'being_checked', '$0 line shows Being checked');
    assert_true(($zeroById[$zeroId]['customer_payment']['label'] ?? '') === 'Being checked', '$0 line uses the Being checked label');
    assert_true(isset($zeroById[$issueId]), 'Pricing-issue delivery stays on the billing list');
    assert_true(($zeroById[$issueId]['customer_payment']['key'] ?? '') === 'being_checked', 'Pricing-issue line shows Being checked');
    $zeroStatement = bakery_portal_billing_statement($db, $zeroCustomer, $issueDate, $zeroDate, $zeroDate);
    assert_true(abs((float)$zeroAccount['period_total'] - (float)$zeroAccount['delivered_total']) < 0.001, 'Billing period total matches statement delivered total');
    assert_true(abs((float)$zeroAccount['delivered_total'] - (float)$zeroStatement['delivered_total']) < 0.001, 'Billing delivered total matches statement delivered total');
    assert_true(abs((float)$zeroAccount['delivered_total'] - 0.00) < 0.001, 'Being checked rows stay out of the delivered total');
    assert_true((int)$zeroAccount['invoice_count'] === (int)$zeroStatement['invoice_count'], 'Billing invoice count matches statement invoice count');
    assert_true((int)$zeroAccount['invoice_count'] === 0, 'Being checked rows stay out of invoice_count');
    assert_true(count($zeroAccount['invoices']) === 2, 'Being checked rows stay on the billing list');

    bakery_set_locale('es', false);
    $esLabel = bakery_portal_billing_payment_label($mixedById[$paidId], ['payment_terms' => 'invoice']);
    assert_true($esLabel['label'] === 'Pagado', 'Spanish Paid label');
    $esDate = bakery_portal_format_date($d1, true);
    foreach (['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'] as $enMonth) {
        assert_true(preg_match('/\b' . $enMonth . '\b/', $esDate) !== 1, 'Spanish date has no English month ' . $enMonth);
    }
    assert_true(strpos($esDate, ' de ') !== false, 'Spanish date uses day de month wording');
    $partialCustomer = $mkCustomer($db, '__portal_partial_' . uniqid(), 'cod');
    $partialDate = (new DateTimeImmutable('-7 days'))->format('Y-m-d');
    $partialId = $mkOrder($db, $partialCustomer, $partialDate, 30.00, 20.00, null, null, 6.00, 5);
    $partialAccount = bakery_portal_billing_account($db, $partialCustomer, $partialDate, $partialDate);
    $partialStatement = bakery_portal_billing_statement($db, $partialCustomer, $partialDate, $partialDate, $partialDate);
    assert_true(($partialAccount['invoices'][0]['customer_payment']['key'] ?? '') === 'cod_partial', 'Partial COD shows collected and due');
    bakery_set_locale('en', false);
    $partialEn = bakery_portal_billing_account($db, $partialCustomer, $partialDate, $partialDate);
    assert_true(
        ($partialEn['invoices'][0]['customer_payment']['label'] ?? '') === 'Collected $20.00, due $10.00',
        'Partial COD label shows collected $20.00 and due $10.00'
    );
    assert_true(abs((float)$partialStatement['delivered_total'] - 30.00) < 0.001, 'Partial COD delivered is 30.00');
    assert_true(abs((float)$partialStatement['collected_total'] - 20.00) < 0.001, 'Partial COD collected is 20.00');
    assert_true(abs((float)$partialStatement['open_total'] - 10.00) < 0.001, 'Partial COD open is 10.00');
    assert_true(
        abs(((float)$partialStatement['collected_total'] + (float)$partialStatement['open_total']) - (float)$partialStatement['delivered_total']) < 0.001,
        'Partial COD collected plus open equals delivered'
    );
    assert_true((int)$partialAccount['invoice_count'] === (int)$partialStatement['invoice_count'], 'Partial COD invoice count matches the statement');
    assert_true((int)$partialId > 0, 'Partial COD fixture order exists');

    $paidIssueCustomer = $mkCustomer($db, '__portal_paid_issue_' . uniqid(), 'invoice');
    $paidIssueDate = (new DateTimeImmutable('-8 days'))->format('Y-m-d');
    $paidIssueId = $mkOrder($db, $paidIssueCustomer, $paidIssueDate, 15.00, null, 'PAID', 'https://squareup.com/pay/PAID-ISSUE', 0.00, 2);
    $paidIssueAccount = bakery_portal_billing_account($db, $paidIssueCustomer, $paidIssueDate, $paidIssueDate);
    $paidIssueStatement = bakery_portal_billing_statement($db, $paidIssueCustomer, $paidIssueDate, $paidIssueDate, $paidIssueDate);
    assert_true(($paidIssueAccount['invoices'][0]['customer_payment']['key'] ?? '') === 'paid', 'Paid Square row with a pricing flag still shows Paid');
    assert_true(abs((float)$paidIssueStatement['collected_total'] - 15.00) < 0.001, 'Paid Square row with a pricing flag counts as collected 15.00');
    assert_true(abs((float)$paidIssueStatement['delivered_total'] - 15.00) < 0.001, 'Paid Square row with a pricing flag stays in delivered');
    assert_true(abs((float)$paidIssueStatement['open_total'] - 0.00) < 0.001, 'Paid Square row with a pricing flag has open 0.00');
    assert_true(
        abs(((float)$paidIssueStatement['collected_total'] + (float)$paidIssueStatement['open_total']) - (float)$paidIssueStatement['delivered_total']) < 0.001,
        'Paid Square pricing-flag collected plus open equals delivered'
    );
    assert_true((int)$paidIssueAccount['invoice_count'] === (int)$paidIssueStatement['invoice_count'], 'Paid pricing-flag invoice count matches the statement');
    assert_true((int)$paidIssueStatement['invoice_count'] === 1, 'Statement invoice count matches the delivered rows');
    assert_true((int)$paidIssueId > 0, 'Paid pricing-flag fixture order exists');

    bakery_set_locale('en', false);
} catch (Throwable $e) {
    assert_true(false, 'Portal owe fixture: ' . $e->getMessage());
} finally {
    if ($oweOrderIds) {
        $in = implode(',', array_map('intval', $oweOrderIds));
        $db->exec('DELETE FROM daily_order_items WHERE daily_order_id IN (' . $in . ')');
        $db->exec('DELETE FROM daily_orders WHERE id IN (' . $in . ')');
    }
    if ($oweCustomerIds) {
        $inC = implode(',', array_map('intval', $oweCustomerIds));
        $db->exec('DELETE FROM daily_orders WHERE customer_id IN (' . $inC . ')');
        $db->exec('DELETE FROM customers WHERE id IN (' . $inC . ')');
    }
    if ($oweProductIds) {
        $inP = implode(',', array_map('intval', $oweProductIds));
        $db->exec('DELETE FROM daily_order_items WHERE product_id IN (' . $inP . ')');
        $db->exec('DELETE FROM products WHERE id IN (' . $inP . ')');
    }
}

$billingPageSrc = (string)file_get_contents($root . '/customer_portal_billing.php');
assert_true(strpos($billingPageSrc, 'htmlspecialchars($e->getMessage())') === false, 'Billing page does not print raw exceptions');
assert_true(strpos($billingPageSrc, "date('M j") === false, 'Billing page does not use English date(M j)');
assert_true(strpos($billingPageSrc, 'bakery_portal_copy(') !== false, 'Billing page keeps English/Spanish fallbacks');
$statementPageSrc = (string)file_get_contents($root . '/customer_portal_statement.php');
assert_true(strpos($statementPageSrc, 'htmlspecialchars($e->getMessage())') === false, 'Statement page does not print raw exceptions');
assert_true(strpos($statementPageSrc, 'bakery_portal_billing_statement') !== false, 'Statement page uses portal statement helper');
assert_true(strpos($statementPageSrc, 'bakery_portal_copy(') !== false, 'Statement page keeps English/Spanish fallbacks');
assert_true(strpos($statementPageSrc, "bakery_t('portal.statement_title')") === false, 'Statement page does not show the raw statement title key');
$historyPageSrc = (string)file_get_contents($root . '/customer_portal_history.php');
assert_true(strpos($historyPageSrc, 'bakery_portal_format_date') !== false, 'History page translates dates');
assert_true(strpos($historyPageSrc, 'bakery_portal_history_proof_photos') !== false, 'History page loads proof photos only when files exist');
$billingHelperSrc = (string)file_get_contents($root . '/includes/customer_billing.php');
assert_true(strpos($billingHelperSrc, 'function bakery_portal_copy(') !== false, 'Portal copy helper keeps English/Spanish fallbacks');
assert_true(strpos($billingHelperSrc, 'bakery_localized_date_label') !== false, 'Date helper wraps bakery_localized_date_label');
bakery_set_locale('en', false);
assert_true(
    bakery_portal_copy('portal.billing_status_paid', [], 'Paid', 'Pagado') === 'Paid',
    'Missing catalog key falls back to English'
);
bakery_set_locale('es', false);
assert_true(
    bakery_portal_copy('portal.billing_status_paid', [], 'Paid', 'Pagado') === 'Pagado',
    'Missing catalog key falls back to Spanish'
);
bakery_set_locale('en', false);

echo "\nPassed: {$GLOBALS['TEST_PASS']}  Failed: {$GLOBALS['TEST_FAIL']}\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
