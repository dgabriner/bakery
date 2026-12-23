<?php
/**
 * Customer billing home — invoices, statements, and downloadable records.
 */
define('ACCESS_ALLOWED', true);
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/customer_billing.php';

$customer = bakery_portal_require_customer($db);
$customerId = (int)$customer['id'];

$preset = trim((string)($_GET['preset'] ?? 'current_month'));
$customRange = isset($_GET['start_date'], $_GET['end_date']);

if ($customRange) {
    $startDate = trim((string)$_GET['start_date']);
    $endDate = trim((string)$_GET['end_date']);
    $rangeLabel = bakery_portal_format_date($startDate, true) . ' ' . bakery_locale_range_word() . ' ' . bakery_portal_format_date($endDate, true);
} else {
    $range = bakery_portal_billing_date_preset($preset);
    $startDate = $range['start_date'];
    $endDate = $range['end_date'];
    $rangeLabel = $range['label'];
}

$searchQ = trim((string)($_GET['q'] ?? ''));
$loadError = '';

try {
    $account = bakery_portal_billing_account($db, $customerId, $startDate, $endDate, $searchQ);
} catch (Throwable $e) {
    error_log('customer_portal_billing: ' . $e->getMessage());
    $loadError = bakery_portal_copy(
        'portal.billing_load_error',
        [],
        'We could not load your billing right now. Please try again.',
        'No pudimos cargar su facturación. Inténtelo de nuevo.'
    );
    $account = [
        'invoices' => [],
        'invoice_count' => 0,
        'open_invoice_count' => 0,
        'period_total' => 0,
        'delivered_total' => 0,
        'statements' => [],
        'payment_note' => '',
    ];
}

$exportBase = 'customer_billing_export.php?start_date=' . urlencode($startDate) . '&end_date=' . urlencode($endDate);
$statementUrl = 'customer_portal_statement.php?start_date=' . urlencode($startDate)
    . '&end_date=' . urlencode($endDate) . '&record=1';

$page_title = bakery_t('page.portal_billing');
$currentLocale = bakery_locale();
$portalActivePage = 'billing';
$portalCustomerName = $customer['name'];
?>
<!DOCTYPE html>
<html lang="<?php echo bakery_ui_h($currentLocale); ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo bakery_ui_h($page_title); ?></title>
  <?php require __DIR__ . '/includes/portal_styles.php'; ?>
  <style>
    .page-intro { margin-bottom: 18px; }
    .btn-teal { background: #0f7941; color: #fff; }
    .note { color: var(--muted); font-size: .82rem; line-height: 1.45; margin: 0 0 12px; }
    .actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
    .empty { color: var(--muted); font-size: .9rem; padding: 12px 0; }
    .card > h2 { padding: 16px 16px 0; }
    .pay-now { min-height: 44px; }
    .status-detail { display: block; color: var(--muted); font-size: .78rem; margin-top: 4px; }
    .invoice-cards { display: grid; gap: 12px; padding: 0 16px 16px; }
    .invoice-card { border: 1px solid var(--border); border-radius: 12px; padding: 12px; background: #fff; }
    .invoice-card-top { display: flex; justify-content: space-between; gap: 10px; align-items: flex-start; }
    .invoice-card h3 { margin: 0; font-size: 1rem; font-weight: 600; }
    .invoice-card .muted { color: var(--muted); font-size: .82rem; margin: 4px 0 0; }
    .invoice-card .amount { font-variant-numeric: tabular-nums; font-weight: 700; }
    .invoice-table { display: none; }
    @media (min-width: 760px) {
      .invoice-cards { display: none; }
      .invoice-table { display: block; }
    }
  </style>
</head>
<body>
  <?php require __DIR__ . '/includes/portal_header.php'; ?>

  <main class="container container--wide">
    <p class="page-intro"><?php bakery_te('portal.billing_intro'); ?></p>

    <?php if ($loadError !== ''): ?>
      <p class="empty"><?php echo bakery_ui_h($loadError); ?></p>
    <?php else: ?>
    <section class="card">
      <h2><?php bakery_te('portal.billing_period'); ?></h2>
      <div class="preset-links">
        <a href="?preset=current_month"<?php echo !$customRange && $preset === 'current_month' ? ' class="active"' : ''; ?>><?php bakery_te('portal.billing_current_month'); ?></a>
        <a href="?preset=prev_month"<?php echo !$customRange && $preset === 'prev_month' ? ' class="active"' : ''; ?>><?php bakery_te('portal.billing_prev_month'); ?></a>
      </div>
      <form method="get" class="filter-row">
        <label><?php bakery_te('portal.billing_from'); ?>
          <input type="date" name="start_date" value="<?php echo bakery_ui_h($startDate); ?>" required>
        </label>
        <label><?php bakery_te('portal.billing_through'); ?>
          <input type="date" name="end_date" value="<?php echo bakery_ui_h($endDate); ?>" required>
        </label>
        <label><?php bakery_te('portal.billing_search'); ?>
          <input type="search" name="q" value="<?php echo bakery_ui_h($searchQ); ?>" placeholder="<?php bakery_te('portal.billing_search_ph'); ?>">
        </label>
        <button type="submit" class="btn"><?php bakery_te('portal.billing_apply'); ?></button>
      </form>
      <p class="note"><?php echo bakery_ui_h($rangeLabel); ?> · <?php echo bakery_ui_h($account['payment_note']); ?></p>

      <div class="metrics">
        <div class="metric"><strong><?php echo number_format((int)$account['invoice_count']); ?></strong><span><?php bakery_te('portal.billing_invoices'); ?></span></div>
        <div class="metric"><strong><?php echo number_format((int)$account['open_invoice_count']); ?></strong><span><?php echo bakery_ui_h(bakery_portal_copy('portal.billing_open_invoices', [], 'Open invoices', 'Facturas pendientes')); ?></span></div>
        <div class="metric"><strong>$<?php echo number_format((float)$account['delivered_total'], 2); ?></strong><span><?php bakery_te('portal.billing_period_total'); ?></span></div>
      </div>
    </section>

    <section class="card">
      <h2><?php bakery_te('portal.billing_invoices_heading'); ?></h2>
      <?php if (!$account['invoices']): ?>
        <p class="empty"><?php echo bakery_ui_h(bakery_portal_copy('portal.billing_no_invoices', [], 'No confirmed invoices in this period. Choose another month, or check back after the next delivery.', 'No hay facturas confirmadas en este período. Elija otro mes o vuelva después de la próxima entrega.')); ?></p>
      <?php else: ?>
        <div class="invoice-cards">
          <?php foreach ($account['invoices'] as $inv): ?>
            <?php
              $payment = $inv['customer_payment'];
              $sendable = bakery_portal_billing_invoice_sendable($inv);
            ?>
            <article class="invoice-card">
              <div class="invoice-card-top">
                <div>
                  <h3><?php echo bakery_ui_h($inv['order_date_label']); ?></h3>
                  <p class="muted"><?php echo bakery_ui_h($inv['invoice_number']); ?></p>
                </div>
                <div class="amount">$<?php echo number_format((float)$inv['display_total'], 2); ?></div>
              </div>
              <?php if (($payment['key'] ?? '') === 'pay_now' && ($payment['pay_url'] ?? '') !== ''): ?>
                <p class="status-detail"><?php echo bakery_ui_h($payment['detail']); ?></p>
              <?php else: ?>
                <p class="muted"><?php echo bakery_ui_h($payment['label']); ?></p>
                <p class="status-detail"><?php echo bakery_ui_h($payment['detail']); ?></p>
              <?php endif; ?>
              <div class="actions">
                <?php if (($payment['key'] ?? '') === 'pay_now' && ($payment['pay_url'] ?? '') !== ''): ?>
                  <a class="btn btn-teal pay-now" href="<?php echo bakery_ui_h($payment['pay_url']); ?>" target="_blank" rel="noopener"><?php echo bakery_ui_h($payment['label']); ?></a>
                <?php endif; ?>
                <?php if ($sendable): ?>
                  <a class="btn btn-secondary" href="customer_invoice.php?daily_order_id=<?php echo (int)$inv['id']; ?>"><?php bakery_te('portal.billing_view'); ?></a>
                <?php else: ?>
                  <a class="btn btn-secondary" href="<?php echo bakery_ui_h(bakery_portal_delivery_url($inv['order_date'], (int)$inv['id'])); ?>"><?php bakery_te('portal.view_delivery'); ?></a>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
        <div class="table-scroll invoice-table">
        <table>
          <thead>
            <tr>
              <th><?php bakery_te('portal.billing_delivery_date'); ?></th>
              <th><?php bakery_te('portal.billing_invoice_number'); ?></th>
              <th><?php bakery_te('portal.billing_invoice_date'); ?></th>
              <th class="num"><?php bakery_te('portal.billing_amount'); ?></th>
              <th><?php bakery_te('portal.billing_status'); ?></th>
              <th></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($account['invoices'] as $inv): ?>
            <?php
              $payment = $inv['customer_payment'];
              $sendable = bakery_portal_billing_invoice_sendable($inv);
            ?>
            <tr>
              <td><?php echo bakery_ui_h($inv['order_date_label']); ?></td>
              <td><?php echo bakery_ui_h($inv['invoice_number']); ?></td>
              <td><?php echo bakery_ui_h($inv['invoice_date_label']); ?></td>
              <td class="num">$<?php echo number_format((float)$inv['display_total'], 2); ?></td>
              <td>
                <?php if (($payment['key'] ?? '') !== 'pay_now' || ($payment['pay_url'] ?? '') === ''): ?>
                  <?php echo bakery_ui_h($payment['label']); ?>
                <?php endif; ?>
                <span class="status-detail"><?php echo bakery_ui_h($payment['detail']); ?></span>
                <?php if (($payment['key'] ?? '') === 'pay_now' && ($payment['pay_url'] ?? '') !== ''): ?>
                  <div class="actions">
                    <a class="btn btn-teal pay-now" href="<?php echo bakery_ui_h($payment['pay_url']); ?>" target="_blank" rel="noopener"><?php echo bakery_ui_h($payment['label']); ?></a>
                  </div>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($sendable): ?>
                  <a class="btn btn-secondary" href="customer_invoice.php?daily_order_id=<?php echo (int)$inv['id']; ?>"><?php bakery_te('portal.billing_view'); ?></a>
                <?php else: ?>
                  <a class="btn btn-secondary" href="<?php echo bakery_ui_h(bakery_portal_delivery_url($inv['order_date'], (int)$inv['id'])); ?>"><?php bakery_te('portal.view_delivery'); ?></a>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      <?php endif; ?>
    </section>

    <section class="card">
      <h2><?php bakery_te('portal.billing_statements_heading'); ?></h2>
      <p class="note"><?php bakery_te('portal.billing_statements_note'); ?></p>
      <div class="actions">
        <a class="btn btn-teal" target="_blank" rel="noopener" href="<?php echo bakery_ui_h($statementUrl); ?>"><?php bakery_te('portal.billing_generate_statement'); ?></a>
      </div>
      <?php if ($account['statements']): ?>
        <table style="margin-top:14px">
          <thead>
            <tr>
              <th><?php bakery_te('portal.billing_statement_date'); ?></th>
              <th><?php bakery_te('portal.billing_period'); ?></th>
              <th class="num"><?php bakery_te('portal.billing_amount'); ?></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($account['statements'] as $st): ?>
            <tr>
              <td><?php echo bakery_ui_h(bakery_portal_format_date((string)$st['statement_date'], true)); ?></td>
              <td><?php echo bakery_ui_h(bakery_portal_format_date((string)$st['period_start'], true) . ' ' . bakery_locale_range_word() . ' ' . bakery_portal_format_date((string)$st['period_end'], true)); ?></td>
              <td class="num">$<?php echo number_format((float)$st['total_amount'], 2); ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </section>

    <section class="card">
      <h2><?php bakery_te('portal.billing_downloads_heading'); ?></h2>
      <p class="note"><?php bakery_te('portal.billing_downloads_note'); ?></p>
      <div class="download-grid">
        <div class="download-item">
          <strong><?php bakery_te('portal.billing_download_summary'); ?></strong>
          <p><?php bakery_te('portal.billing_download_summary_desc'); ?></p>
          <a class="btn btn-secondary" href="<?php echo bakery_ui_h($exportBase . '&format=summary'); ?>"><?php bakery_te('portal.billing_download_csv'); ?></a>
        </div>
        <div class="download-item">
          <strong><?php bakery_te('portal.billing_download_lines'); ?></strong>
          <p><?php bakery_te('portal.billing_download_lines_desc'); ?></p>
          <a class="btn btn-secondary" href="<?php echo bakery_ui_h($exportBase . '&format=lines'); ?>"><?php bakery_te('portal.billing_download_csv'); ?></a>
        </div>
        <div class="download-item">
          <strong><?php bakery_te('portal.billing_download_bundle'); ?></strong>
          <p><?php bakery_te('portal.billing_download_bundle_desc'); ?></p>
          <div class="actions">
            <a class="btn btn-secondary" href="<?php echo bakery_ui_h($exportBase . '&format=summary'); ?>"><?php bakery_te('portal.billing_invoice_csv'); ?></a>
            <a class="btn btn-teal" target="_blank" rel="noopener" href="<?php echo bakery_ui_h($statementUrl); ?>"><?php bakery_te('portal.billing_statement_pdf'); ?></a>
          </div>
        </div>
      </div>
    </section>
    <?php endif; ?>
  </main>
  <?php require __DIR__ . '/includes/portal_nav.php'; ?>
</body>
</html>
