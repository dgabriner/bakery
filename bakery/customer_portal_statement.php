<?php
/**
 * Customer portal statement — print/PDF-friendly, scoped to authenticated customer.
 */
define('ACCESS_ALLOWED', true);
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/customer_billing.php';

$customer = bakery_portal_require_customer($db);
$customerId = (int)$customer['id'];

$startDate = trim((string)($_GET['start_date'] ?? date('Y-m-01')));
$endDate = trim((string)($_GET['end_date'] ?? date('Y-m-d')));
$statementDate = trim((string)($_GET['statement_date'] ?? date('Y-m-d')));
$record = isset($_GET['record']) && (string)$_GET['record'] === '1';
$currentLocale = bakery_locale();

$loadError = '';
$statement = null;
try {
    $statement = bakery_portal_billing_statement($db, $customerId, $startDate, $endDate, $statementDate);
} catch (Throwable $e) {
    error_log('customer_portal_statement: ' . $e->getMessage());
    $loadError = bakery_portal_copy(
        'portal.statement_load_error',
        [],
        'We could not load this statement right now. Please try again.',
        'No pudimos cargar este estado de cuenta. Inténtelo de nuevo.'
    );
}

if ($statement && $record) {
    $recordKey = 'portal_stmt_' . $customerId . '_' . $startDate . '_' . $endDate;
    if (empty($_SESSION[$recordKey])) {
        if (bakery_billing_tables_ready($db)) {
            bakery_billing_record_statement($db, [
                'customer_id' => $customerId,
                'period_start' => $startDate,
                'period_end' => $endDate,
                'statement_date' => $statementDate,
                'invoice_count' => $statement['invoice_count'],
                'total_amount' => $statement['total_amount'],
                'sent_at' => null,
                'sent_by_user_id' => null,
                'sent_to_email' => null,
            ], null);
        }
        bakery_portal_billing_log_event($db, $customerId, 'portal_statement_generated', 'Customer generated statement for ' . $startDate . ' ' . bakery_locale_range_word() . ' ' . $endDate, [
            'period_start' => $startDate,
            'period_end' => $endDate,
            'invoice_count' => $statement['invoice_count'],
            'total_amount' => $statement['total_amount'],
        ]);
        $_SESSION[$recordKey] = time();
    }
}

$customerRow = $statement['customer'] ?? $customer;
$pageTitle = bakery_portal_copy('portal.statement_title', [], 'Statement', 'Estado de cuenta');
?>
<!DOCTYPE html>
<html lang="<?php echo bakery_ui_h($currentLocale); ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo bakery_ui_h($pageTitle); ?>. <?php echo bakery_ui_h($customerRow['name'] ?? ''); ?></title>
  <style>
    body { font-family: Georgia, 'Times New Roman', serif; max-width: 820px; margin: 0 auto; padding: 28px; color: #2b1c15; line-height: 1.45; }
    .toolbar { position: sticky; top: 0; display: flex; flex-wrap: wrap; gap: 8px; font-family: system-ui, sans-serif; margin-bottom: 16px; }
    .toolbar button, .toolbar a { min-height: 44px; padding: 10px 14px; border: 1px solid #d9d3ce; border-radius: 8px; background: #fff; text-decoration: none; color: #4a3124; font-size: 16px; cursor: pointer; display: inline-flex; align-items: center; }
    .toolbar .primary { background: #0f7941; color: #fff; border-color: #0f7941; }
    .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 3px solid #0f7941; padding-bottom: 20px; margin-bottom: 24px; gap: 16px; }
    .brand-logo { display: block; height: auto; margin: 0 0 8px; max-width: 220px; mix-blend-mode: multiply; width: min(52vw, 220px); }
    .tagline { color: #8d7c6e; font-style: italic; margin: 4px 0 0; font-size: 14px; }
    .stmt-meta { text-align: right; font-size: 14px; }
    .stmt-meta h1 { margin: 0 0 8px; font-size: 22px; letter-spacing: 0.06em; }
    .bill-to { margin-bottom: 24px; }
    .bill-to h2 { font-size: 12px; text-transform: uppercase; letter-spacing: 0.08em; color: #8d7c6e; margin: 0 0 6px; }
    table { width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 14px; }
    th, td { border-bottom: 1px solid #eee6d7; padding: 10px 8px; text-align: left; }
    th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.05em; color: #8d7c6e; border-bottom-width: 2px; }
    .num { text-align: right; font-variant-numeric: tabular-nums; }
    tfoot td { font-weight: bold; border-top: 2px solid #0f7941; font-size: 16px; }
    .totals { margin: 18px 0; }
    .totals div { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #eee6d7; }
    .note { margin-top: 28px; padding-top: 16px; border-top: 1px solid #eee6d7; font-size: 12px; color: #8d7c6e; font-family: system-ui, sans-serif; }
    .pay-now { font-family: system-ui, sans-serif; }
    @media print { .toolbar { display: none; } body { padding: 0; } }
    @media (max-width: 640px) {
      body { padding: 16px; }
      .header { flex-direction: column; }
      .stmt-meta { text-align: left; }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <button type="button" class="primary" onclick="window.print()"><?php echo bakery_ui_h(bakery_portal_copy('portal.statement_print', [], 'Print / Save PDF', 'Imprimir / Guardar PDF')); ?></button>
    <a href="customer_portal_billing.php"><?php echo bakery_ui_h(bakery_portal_copy('portal.statement_back', [], 'Back to billing', 'Volver a facturación')); ?></a>
  </div>

  <?php if ($loadError !== '' || !$statement): ?>
    <p><?php echo bakery_ui_h($loadError !== '' ? $loadError : bakery_portal_copy('portal.statement_load_error', [], 'We could not load this statement right now. Please try again.', 'No pudimos cargar este estado de cuenta. Inténtelo de nuevo.')); ?></p>
  <?php else: ?>
  <header class="header">
    <div>
      <?php echo bakery_sour_flour_logo_img('brand-logo'); ?>
      <p class="tagline"><?php echo bakery_ui_h($statement['company']['tagline']); ?></p>
    </div>
    <div class="stmt-meta">
      <h1><?php echo bakery_ui_h(bakery_portal_copy('portal.statement_heading', [], 'STATEMENT', 'ESTADO DE CUENTA')); ?></h1>
      <div><?php echo bakery_ui_h(bakery_portal_copy('portal.statement_date_label', [], 'Statement date', 'Fecha del estado')); ?>: <?php echo bakery_ui_h(bakery_portal_format_date($statementDate, true)); ?></div>
      <div><?php echo bakery_ui_h(bakery_portal_copy('portal.statement_period_label', [], 'Period', 'Período')); ?>: <?php echo bakery_ui_h(bakery_portal_format_date($startDate, true)); ?> <?php echo bakery_ui_h(bakery_locale_range_word()); ?> <?php echo bakery_ui_h(bakery_portal_format_date($endDate, true)); ?></div>
    </div>
  </header>

  <section class="bill-to">
    <h2><?php echo bakery_ui_h(bakery_portal_copy('portal.statement_account', [], 'Account', 'Cuenta')); ?></h2>
    <strong><?php echo bakery_ui_h($customerRow['name']); ?></strong><br>
    <?php if (!empty($customerRow['address'])): ?>
      <?php echo nl2br(bakery_ui_h($customerRow['address'])); ?><br>
    <?php endif; ?>
    <?php if (!empty($customerRow['email'])): ?>
      <?php echo bakery_ui_h($customerRow['email']); ?><br>
    <?php endif; ?>
    <?php if (!empty($customerRow['phone'])): ?>
      <?php echo bakery_ui_h($customerRow['phone']); ?>
    <?php endif; ?>
  </section>

  <?php if (!$statement['invoices']): ?>
    <p><?php echo bakery_ui_h(bakery_portal_copy('portal.statement_empty', [], 'No confirmed delivery invoices in this period. Go back to billing and choose another month.', 'No hay facturas de entregas confirmadas en este período. Vuelva a facturación y elija otro mes.')); ?></p>
  <?php else: ?>
    <table>
      <thead>
        <tr>
          <th><?php echo bakery_ui_h(bakery_portal_copy('portal.billing_invoice_number', [], 'Invoice #', 'Factura #')); ?></th>
          <th><?php echo bakery_ui_h(bakery_portal_copy('portal.billing_delivery_date', [], 'Delivery', 'Entrega')); ?></th>
          <th><?php echo bakery_ui_h(bakery_portal_copy('portal.billing_status', [], 'Status', 'Estado')); ?></th>
          <th class="num"><?php echo bakery_ui_h(bakery_portal_copy('portal.billing_amount', [], 'Amount', 'Importe')); ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($statement['invoices'] as $line): ?>
        <?php $payment = $line['customer_payment']; ?>
        <tr>
          <td>
            <?php if (!empty($line['sendable'])): ?>
              <a href="customer_invoice.php?daily_order_id=<?php echo (int)$line['daily_order_id']; ?>" style="color:#0f7941">
                <?php echo bakery_ui_h($line['invoice_number']); ?>
              </a>
            <?php else: ?>
              <?php echo bakery_ui_h($line['invoice_number']); ?>
            <?php endif; ?>
          </td>
          <td><?php echo bakery_ui_h($line['order_date_label']); ?></td>
          <td>
            <?php if (($payment['key'] ?? '') !== 'pay_now' || ($payment['pay_url'] ?? '') === ''): ?>
              <?php echo bakery_ui_h($payment['label']); ?>
            <?php endif; ?>
            <?php if (($payment['key'] ?? '') === 'pay_now' && ($payment['pay_url'] ?? '') !== ''): ?>
              <div><a class="pay-now" href="<?php echo bakery_ui_h($payment['pay_url']); ?>" target="_blank" rel="noopener"><?php echo bakery_ui_h($payment['label']); ?></a></div>
            <?php endif; ?>
          </td>
          <td class="num">$<?php echo number_format((float)$line['amount'], 2); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <div class="totals">
      <div><span><?php echo bakery_ui_h(bakery_portal_copy('portal.statement_delivered', [], 'Delivered', 'Entregado')); ?></span><strong>$<?php echo number_format((float)$statement['delivered_total'], 2); ?></strong></div>
      <div><span><?php echo bakery_ui_h(bakery_portal_copy('portal.statement_collected', [], 'Collected', 'Cobrado')); ?></span><strong>$<?php echo number_format((float)$statement['collected_total'], 2); ?></strong></div>
      <div><span><?php echo bakery_ui_h(bakery_portal_copy('portal.statement_open', [], 'Open', 'Pendiente')); ?></span><strong>$<?php echo number_format((float)$statement['open_total'], 2); ?></strong></div>
    </div>
  <?php endif; ?>

  <p class="note">
    <?php echo bakery_ui_h($statement['balance_note']); ?>
  </p>
  <?php endif; ?>
</body>
</html>
