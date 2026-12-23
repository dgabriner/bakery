<?php
/**
 * Service Issues — manager queue for customer delivery issue resolution.
 */
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/customer_delivery_issues.php';
require_once __DIR__ . '/includes/operational_exceptions.php';
require_once __DIR__ . '/includes/ui.php';

bakery_require_role(['administrator', 'manager']);

$page_title = bakery_t('page.service_issues');
$view = trim((string)($_GET['view'] ?? 'issues'));
if (!in_array($view, ['issues', 'requests', 'stops'], true)) {
    $view = 'issues';
}
$statusFilter = trim((string)($_GET['status'] ?? 'open'));
$issueId = (int)($_GET['id'] ?? 0);
$requestId = (int)($_GET['request_id'] ?? 0);
$stopOrderId = (int)($_GET['order_id'] ?? 0);
$customerFilterId = max(0, (int)($_GET['customer_id'] ?? 0));
$flash = trim((string)($_GET['flash'] ?? ''));
$returnTarget = bakery_ops_return_resolve($_GET['return'] ?? null, date('Y-m-d'));
$attentionLabel = $statusFilter === 'open' ? 'Showing open customer issues' : '';
if ($customerFilterId > 0) {
    $attentionLabel = ($attentionLabel !== '' ? $attentionLabel . ' · ' : '') . 'Filtered to one customer';
}

$queueFilters = [
    'status' => $statusFilter,
    'limit' => 100,
];
if ($customerFilterId > 0) {
    $queueFilters['customer_id'] = $customerFilterId;
}
$queue = bakery_delivery_issues_manager_queue($db, $queueFilters);
$requestFilters = [
    'status' => $statusFilter === 'all' ? 'all' : 'open',
    'limit' => 100,
];
if ($customerFilterId > 0) {
    $requestFilters['customer_id'] = $customerFilterId;
}
$requestQueue = bakery_change_requests_manager_list($db, $requestFilters);
$skipStops = bakery_portal_skip_stops_still_on_route($db);
$filterCustomerName = '';
if ($customerFilterId > 0) {
    try {
        $nameStmt = $db->prepare('SELECT name FROM customers WHERE id = ? LIMIT 1');
        $nameStmt->execute([$customerFilterId]);
        $filterCustomerName = (string)($nameStmt->fetchColumn() ?: '');
    } catch (Throwable $e) {
        $filterCustomerName = '';
    }
}
$detail = null;
if ($issueId > 0) {
    try {
        $detail = bakery_delivery_issue_get_manager($db, $issueId);
    } catch (Throwable $e) {
        $detail = null;
    }
}
$requestDetail = null;
if ($requestId > 0) {
    try {
        $requestDetail = bakery_change_request_get_manager($db, $requestId);
    } catch (Throwable $e) {
        $requestDetail = null;
    }
}
$stopDetail = null;
if ($stopOrderId > 0) {
    foreach ($skipStops as $stopRow) {
        if ((int)$stopRow['daily_order_id'] === $stopOrderId) {
            $stopDetail = $stopRow;
            break;
        }
    }
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/nav.php';
?>
<style>
.service-issues { max-width: 1200px; margin: 0 auto; padding: 16px; }
.service-issues__grid { display: grid; grid-template-columns: 1fr 1.2fr; gap: 20px; }
@media (max-width: 900px) { .service-issues__grid { grid-template-columns: 1fr; } }
.issue-queue-item { display: block; padding: 12px; border: 1px solid var(--border, #e8dcc5); border-radius: 8px; margin-bottom: 8px; text-decoration: none; color: inherit; }
.issue-queue-item.is-active { border-color: #c84d42; background: #fdf8f6; }
.issue-queue-item:hover { background: #fcfaf6; }
.issue-meta { font-size: .85rem; color: #716458; margin-top: 4px; }
.issue-detail dl { display: grid; grid-template-columns: 140px 1fr; gap: 8px 12px; font-size: .92rem; }
.issue-detail dt { color: #716458; }
.issue-links { display: flex; flex-wrap: wrap; gap: 8px; margin: 16px 0; }
.issue-links a { font-size: .88rem; }
.flash-ok { background: #e7f5ed; padding: 10px 14px; border-radius: 8px; margin-bottom: 16px; }
.flash-error { background: #fde8e7; padding: 10px 14px; border-radius: 8px; margin-bottom: 16px; }
.credit-note { background: #fff8de; border: 1px solid #e9d7b4; padding: 10px 14px; border-radius: 8px; font-size: .88rem; margin: 12px 0; }
.service-tabs { display: flex; flex-wrap: wrap; gap: 8px; margin: 0 0 16px; }
.service-tabs a { display: inline-flex; align-items: center; min-height: 44px; padding: 8px 14px; border: 1px solid var(--border, #e8dcc5); border-radius: 999px; text-decoration: none; color: inherit; font-size: 16px; }
.service-tabs a.is-active { border-color: #c84d42; background: #fdf8f6; font-weight: 600; }
.issue-resolve-form textarea, .issue-resolve-form input, .issue-resolve-form select,
.request-form textarea { font-size: 16px; min-height: 44px; }
.issue-resolve-form button, .request-form button, .stop-remove-form button { min-height: 44px; font-size: 16px; }
.service-issues .btn { background: #c84d42; border: 0; border-radius: 8px; color: #fff; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; padding: 10px 16px; text-decoration: none; }
.service-issues .btn-secondary { background: #fff; border: 1px solid #e8dcc5; color: #37241b; }
.request-actions { display: grid; gap: 16px; margin-top: 16px; }
.skip-stop-card { border: 1px solid #e9d7b4; background: #fff8de; border-radius: 8px; padding: 12px; margin-bottom: 10px; }
</style>

<div class="service-issues">
  <?php echo bakery_ops_render_return_banner($returnTarget, $attentionLabel); ?>
  <header style="margin-bottom:20px">
    <h1><?php bakery_te('page.service_issues'); ?></h1>
    <p><?php bakery_te('issue.manager_intro'); ?></p>
  </header>

  <?php if ($flash === 'resolved'): ?>
    <div class="flash-ok"><?php bakery_te('issue.manager_resolved_flash'); ?></div>
  <?php elseif ($flash === 'request_done'): ?>
    <div class="flash-ok"><?php bakery_service_issues_te('issue.request_done_flash', 'Request marked done. The store was notified.', 'Solicitud marcada como hecha. Se avisó a la tienda.'); ?></div>
  <?php elseif ($flash === 'request_declined'): ?>
    <div class="flash-ok"><?php bakery_service_issues_te('issue.request_declined_flash', 'Request closed. The store was notified.', 'Solicitud cerrada. Se avisó a la tienda.'); ?></div>
  <?php elseif ($flash === 'stop_removed'): ?>
    <div class="flash-ok"><?php bakery_service_issues_te('issue.skip_stop_removed_flash', 'Stop removed from the route.', 'Parada quitada de la ruta.'); ?></div>
  <?php elseif ($flash === 'error'): ?>
    <div class="flash-error"><?php bakery_te('issue.manager_error_flash'); ?></div>
  <?php endif; ?>

  <nav class="service-tabs" aria-label="<?php echo bakery_ui_h(bakery_t('page.service_issues')); ?>">
    <a href="service_issues.php?view=issues&amp;status=<?php echo urlencode($statusFilter); ?>" class="<?php echo $view === 'issues' ? 'is-active' : ''; ?>"><?php bakery_service_issues_te('issue.tab_issues', 'Issues', 'Problemas'); ?></a>
    <a href="service_issues.php?view=requests&amp;status=<?php echo urlencode($statusFilter); ?>" class="<?php echo $view === 'requests' ? 'is-active' : ''; ?>"><?php bakery_service_issues_te('issue.tab_requests', 'Requests', 'Solicitudes'); ?> (<?php echo (int)bakery_change_requests_open_count($db); ?>)</a>
    <a href="service_issues.php?view=stops" class="<?php echo $view === 'stops' ? 'is-active' : ''; ?>"><?php bakery_service_issues_te('issue.tab_stops', 'Stops still on a route', 'Paradas que siguen en la ruta'); ?> (<?php echo count($skipStops); ?>)</a>
  </nav>

  <?php if ($view === 'requests'): ?>
  <div class="service-issues__grid">
    <div>
      <h2><?php bakery_service_issues_te('issue.requests_heading', 'Store requests', 'Solicitudes de tiendas'); ?></h2>
      <p class="issue-meta"><?php bakery_service_issues_te('issue.requests_intro', 'Stores asked for a change. Mark each one done, or say you cannot do it.', 'Una tienda pidió un cambio. Márcala como hecha, o di que no se puede.'); ?></p>
      <div style="margin:12px 0">
        <a href="service_issues.php?view=requests&amp;status=open"<?php echo $statusFilter !== 'all' ? ' style="font-weight:600"' : ''; ?>><?php bakery_te('issue.filter_open'); ?></a>
        &nbsp;|&nbsp;
        <a href="service_issues.php?view=requests&amp;status=all"<?php echo $statusFilter === 'all' ? ' style="font-weight:600"' : ''; ?>><?php bakery_te('issue.filter_all'); ?></a>
      </div>
      <?php if (!$requestQueue): ?>
        <p class="issue-meta"><?php bakery_service_issues_te('issue.requests_empty', 'No open requests. When a store asks for a change, it will show up here.', 'No hay solicitudes abiertas. Cuando una tienda pida un cambio, aparecerá aquí.'); ?></p>
      <?php else: ?>
        <?php foreach ($requestQueue as $item): ?>
          <a href="service_issues.php?view=requests&amp;request_id=<?php echo (int)$item['id']; ?>&amp;status=<?php echo urlencode($statusFilter); ?>"
             class="issue-queue-item<?php echo $requestDetail && (int)$requestDetail['id'] === (int)$item['id'] ? ' is-active' : ''; ?>">
            <strong><?php echo bakery_ui_h($item['customer_name']); ?></strong>
            <span class="badge"><?php echo bakery_ui_h($item['status_label']); ?></span>
            <div class="issue-meta">
              <?php echo bakery_ui_h(bakery_service_issues_date_label((string)$item['order_date'], false, true)); ?>
              · <?php echo bakery_ui_h($item['request_type_label']); ?>
              · <?php echo bakery_ui_h($item['created_at_label']); ?>
            </div>
            <div class="issue-meta"><?php echo bakery_ui_h($item['message']); ?></div>
          </a>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
    <div>
      <?php if ($requestDetail): ?>
        <h2><?php bakery_service_issues_te('issue.request_detail_heading', 'Request', 'Solicitud'); ?></h2>
        <div class="issue-detail">
          <dl>
            <dt><?php bakery_te('issue.customer'); ?></dt>
            <dd><a href="<?php echo bakery_ui_h($requestDetail['customer_url']); ?>"><?php echo bakery_ui_h($requestDetail['customer_name']); ?></a></dd>
            <dt><?php bakery_te('issue.delivery_date'); ?></dt>
            <dd><?php echo bakery_ui_h(bakery_service_issues_date_label((string)$requestDetail['order_date'], true, true)); ?></dd>
            <dt><?php bakery_service_issues_te('issue.request_asked_label', 'What they asked', 'Lo que pidieron'); ?></dt>
            <dd><?php echo nl2br(bakery_ui_h($requestDetail['message'])); ?></dd>
            <dt><?php bakery_service_issues_te('issue.request_when_label', 'When they asked', 'Cuándo lo pidieron'); ?></dt>
            <dd><?php echo bakery_ui_h($requestDetail['created_at_label']); ?></dd>
            <dt><?php bakery_te('issue.status_label'); ?></dt>
            <dd><?php echo bakery_ui_h($requestDetail['status_label']); ?></dd>
          </dl>
        </div>
        <?php if ($requestDetail['is_open']): ?>
          <div class="request-actions">
            <form method="post" action="service_issues_api.php" class="request-form">
              <input type="hidden" name="csrf_token" value="<?php echo bakery_ui_h(bakery_csrf_token()); ?>">
              <input type="hidden" name="action" value="request_done">
              <input type="hidden" name="request_id" value="<?php echo (int)$requestDetail['id']; ?>">
              <input type="hidden" name="redirect" value="service_issues.php?view=requests&amp;request_id=<?php echo (int)$requestDetail['id']; ?>&amp;flash=request_done">
              <label><?php bakery_service_issues_te('issue.request_done_note_label', 'Note to the store (optional)', 'Nota para la tienda (opcional)'); ?></label>
              <textarea name="note" rows="3" style="width:100%;margin:8px 0 10px"></textarea>
              <button type="submit" class="btn"><?php bakery_service_issues_te('issue.request_done', 'Done', 'Hecho'); ?></button>
            </form>
            <form method="post" action="service_issues_api.php" class="request-form">
              <input type="hidden" name="csrf_token" value="<?php echo bakery_ui_h(bakery_csrf_token()); ?>">
              <input type="hidden" name="action" value="request_decline">
              <input type="hidden" name="request_id" value="<?php echo (int)$requestDetail['id']; ?>">
              <input type="hidden" name="redirect" value="service_issues.php?view=requests&amp;request_id=<?php echo (int)$requestDetail['id']; ?>&amp;flash=request_declined">
              <label><?php bakery_service_issues_te('issue.request_decline_reason_label', 'Why you cannot do it', 'Por qué no se puede'); ?></label>
              <textarea name="reason" required rows="3" style="width:100%;margin:8px 0 10px"></textarea>
              <button type="submit" class="btn btn-secondary"><?php bakery_service_issues_te('issue.request_decline', 'Can\'t do it', 'No se puede'); ?></button>
            </form>
          </div>
        <?php elseif ($requestDetail['staff_note'] !== ''): ?>
          <p><?php echo nl2br(bakery_ui_h($requestDetail['staff_note'])); ?></p>
        <?php endif; ?>
      <?php else: ?>
        <p class="issue-meta"><?php bakery_service_issues_te('issue.request_select', 'Select a request from the list.', 'Elige una solicitud de la lista.'); ?></p>
      <?php endif; ?>
    </div>
  </div>

  <?php elseif ($view === 'stops'): ?>
  <h2><?php bakery_service_issues_te('issue.stops_heading', 'Stops still on a route', 'Paradas que siguen en la ruta'); ?></h2>
  <p class="issue-meta"><?php bakery_service_issues_te('issue.stops_intro', 'A store skipped or paused, but the driver still has the stop. Remove it so the driver does not go.', 'Una tienda saltó o pausó, pero el repartidor todavía tiene la parada. Quítala para que no vaya.'); ?></p>
  <?php if (!$skipStops): ?>
    <p class="issue-meta"><?php bakery_service_issues_te('issue.stops_empty', 'No leftover stops. A skip or pause with a stop still on a route will show up here.', 'No hay paradas de más. Si un salto o una pausa deja una parada en la ruta, aparecerá aquí.'); ?></p>
  <?php else: ?>
    <?php foreach ($skipStops as $stopRow): ?>
      <div class="skip-stop-card<?php echo $stopDetail && (int)$stopDetail['daily_order_id'] === (int)$stopRow['daily_order_id'] ? ' is-active' : ''; ?>">
        <strong><?php echo bakery_ui_h($stopRow['customer_name']); ?></strong>
        <div class="issue-meta">
          <?php echo bakery_ui_h(bakery_service_issues_text(
              $stopRow['kind'] === 'pause' ? 'issue.stop_pause_detail' : 'issue.stop_skip_detail',
              [
                  'store' => $stopRow['customer_name'],
                  'day' => bakery_service_issues_date_label((string)$stopRow['delivery_date'], true, false),
                  'driver' => $stopRow['driver_name'],
              ],
              $stopRow['kind'] === 'pause'
                  ? ':store paused :day; the stop is still on :driver\'s route'
                  : ':store skipped :day; the stop is still on :driver\'s route',
              $stopRow['kind'] === 'pause'
                  ? ':store pausó el :day; la parada sigue en la ruta de :driver'
                  : ':store saltó el :day; la parada sigue en la ruta de :driver'
          )); ?>
        </div>
        <form method="post" action="service_issues_api.php" class="stop-remove-form" style="margin-top:10px">
          <input type="hidden" name="csrf_token" value="<?php echo bakery_ui_h(bakery_csrf_token()); ?>">
          <input type="hidden" name="action" value="remove_stop">
          <input type="hidden" name="daily_order_id" value="<?php echo (int)$stopRow['daily_order_id']; ?>">
          <input type="hidden" name="redirect" value="service_issues.php?view=stops&amp;flash=stop_removed">
          <button type="submit" class="btn"><?php bakery_service_issues_te('issue.remove_stop', 'Remove stop', 'Quitar parada'); ?></button>
        </form>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>

  <?php else: ?>

  <div style="margin-bottom:16px">
    <?php
      $statusQs = $customerFilterId > 0 ? '&customer_id=' . $customerFilterId : '';
    ?>
    <a href="service_issues.php?status=open<?php echo $statusQs; ?>"<?php echo $statusFilter === 'open' ? ' style="font-weight:600"' : ''; ?>><?php bakery_te('issue.filter_open'); ?></a>
    &nbsp;|&nbsp;
    <a href="service_issues.php?status=all<?php echo $statusQs; ?>"<?php echo $statusFilter === 'all' ? ' style="font-weight:600"' : ''; ?>><?php bakery_te('issue.filter_all'); ?></a>
    &nbsp;|&nbsp;
    <span><?php echo htmlspecialchars(bakery_t('issue.open_count', ['count' => bakery_delivery_issues_open_count($db)])); ?></span>
    <?php if ($customerFilterId > 0): ?>
      <div class="issue-meta" style="margin-top:8px">
        Filtered to
        <a href="customer_record.php?customer_id=<?php echo $customerFilterId; ?>">
          <?php echo htmlspecialchars($filterCustomerName !== '' ? $filterCustomerName : ('Customer #' . $customerFilterId)); ?>
        </a>
        · <a href="service_issues.php?status=<?php echo urlencode($statusFilter); ?>">Clear customer filter</a>
      </div>
    <?php endif; ?>
  </div>

  <div class="service-issues__grid">
    <div>
      <h2><?php bakery_te('issue.queue_heading'); ?></h2>
      <?php if (!$queue): ?>
        <p class="issue-meta"><?php bakery_te('issue.queue_empty'); ?></p>
      <?php else: ?>
        <?php foreach ($queue as $item): ?>
          <a href="service_issues.php?id=<?php echo (int)$item['id']; ?>&status=<?php echo urlencode($statusFilter); ?><?php echo $customerFilterId > 0 ? '&customer_id=' . $customerFilterId : ''; ?>"
             class="issue-queue-item<?php echo $detail && (int)$detail['id'] === (int)$item['id'] ? ' is-active' : ''; ?>">
            <strong><?php echo htmlspecialchars($item['customer_name']); ?></strong>
            <span class="badge"><?php echo htmlspecialchars($item['status_label']); ?></span>
            <div class="issue-meta">
              <?php echo htmlspecialchars(format_date($item['order_date'], 'M j, Y')); ?>
              · <?php echo htmlspecialchars($item['category_label']); ?>
              <?php if ($item['product_name']): ?> · <?php echo htmlspecialchars($item['product_name']); ?><?php endif; ?>
            </div>
          </a>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div>
      <?php if ($detail): ?>
        <h2><?php bakery_te('issue.detail_heading'); ?> #<?php echo (int)$detail['id']; ?></h2>
        <div class="issue-detail">
          <dl>
            <dt><?php bakery_te('issue.customer'); ?></dt>
            <dd>
              <a href="<?php echo htmlspecialchars($detail['customer_url'] ?? ('customer_record.php?customer_id=' . (int)$detail['customer_id'])); ?>">
                <?php echo htmlspecialchars($detail['customer_name']); ?>
              </a>
            </dd>
            <dt><?php bakery_te('issue.delivery_date'); ?></dt>
            <dd><?php echo htmlspecialchars(format_date($detail['order_date'], 'l, M j, Y')); ?></dd>
            <dt><?php bakery_te('issue.category_label'); ?></dt>
            <dd><?php echo htmlspecialchars($detail['category_label']); ?></dd>
            <?php if ($detail['product_name']): ?>
              <dt><?php bakery_te('issue.product_label'); ?></dt>
              <dd><?php echo htmlspecialchars($detail['product_name']); ?></dd>
            <?php endif; ?>
            <?php if ($detail['ordered_quantity'] !== null): ?>
              <dt><?php bakery_te('delivery.ordered'); ?></dt>
              <dd><?php echo (int)$detail['ordered_quantity']; ?></dd>
            <?php endif; ?>
            <?php if ($detail['driver_delivered_quantity'] !== null): ?>
              <dt><?php bakery_te('issue.driver_recorded'); ?></dt>
              <dd><?php echo (int)$detail['driver_delivered_quantity']; ?></dd>
            <?php endif; ?>
            <?php if ($detail['customer_reported_quantity'] !== null): ?>
              <dt><?php bakery_te('issue.customer_reported'); ?></dt>
              <dd><?php echo (int)$detail['customer_reported_quantity']; ?></dd>
            <?php endif; ?>
            <dt><?php bakery_te('issue.description_label'); ?></dt>
            <dd><?php echo nl2br(htmlspecialchars($detail['description'])); ?></dd>
            <dt><?php bakery_te('issue.status_label'); ?></dt>
            <dd><?php echo htmlspecialchars($detail['status_label']); ?></dd>
          </dl>
        </div>

        <div class="issue-links">
          <a href="<?php echo htmlspecialchars($detail['delivery_url'] ?? '#'); ?>" target="_blank"><?php bakery_te('issue.link_delivery'); ?></a>
          <a href="<?php echo htmlspecialchars($detail['customer_url'] ?? ('customer_record.php?customer_id=' . (int)$detail['customer_id'])); ?>"><?php bakery_te('issue.link_customer'); ?></a>
          <a href="<?php echo htmlspecialchars($detail['invoice_url'] ?? '#'); ?>"><?php bakery_te('issue.link_invoice'); ?></a>
          <a href="operational_timeline.php?daily_order_id=<?php echo (int)$detail['daily_order_id']; ?>"><?php bakery_te('issue.link_timeline'); ?></a>
        </div>

        <div class="credit-note"><?php bakery_te('issue.credit_billing_note'); ?></div>

        <?php if ($detail['status'] === 'submitted'): ?>
          <form method="post" action="service_issues_api.php" style="margin-bottom:12px">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(bakery_csrf_token()); ?>">
            <input type="hidden" name="action" value="start_review">
            <input type="hidden" name="issue_id" value="<?php echo (int)$detail['id']; ?>">
            <input type="hidden" name="redirect" value="service_issues.php?id=<?php echo (int)$detail['id']; ?>">
            <button type="submit" class="btn btn-secondary"><?php bakery_te('issue.start_review'); ?></button>
          </form>
        <?php endif; ?>

        <?php if (in_array($detail['status'], ['submitted', 'under_review'], true)): ?>
          <form method="post" action="service_issues_api.php" class="issue-resolve-form">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(bakery_csrf_token()); ?>">
            <input type="hidden" name="action" value="resolve">
            <input type="hidden" name="issue_id" value="<?php echo (int)$detail['id']; ?>">
            <input type="hidden" name="redirect" value="service_issues.php?id=<?php echo (int)$detail['id']; ?>&flash=resolved">

            <h3><?php bakery_te('issue.resolve_heading'); ?></h3>
            <label><?php bakery_te('issue.resolution_note_label'); ?></label>
            <textarea name="resolution_note" required rows="3" style="width:100%;margin-bottom:10px"></textarea>

            <label><?php bakery_te('issue.internal_note_label'); ?></label>
            <textarea name="internal_note" rows="2" style="width:100%;margin-bottom:10px" placeholder="<?php bakery_te('issue.internal_note_placeholder'); ?>"></textarea>

            <label><?php bakery_te('issue.credit_recommendation_label'); ?></label>
            <select name="credit_recommendation" style="width:100%;margin-bottom:10px;padding:6px">
              <option value="none"<?php echo $detail['credit_recommendation'] === 'none' ? ' selected' : ''; ?>><?php bakery_te('issue.credit_none'); ?></option>
              <option value="requested"<?php echo $detail['credit_recommendation'] === 'requested' ? ' selected' : ''; ?>><?php bakery_te('issue.credit_requested'); ?></option>
              <option value="recommended"<?php echo $detail['credit_recommendation'] === 'recommended' ? ' selected' : ''; ?>><?php bakery_te('issue.credit_recommended'); ?></option>
            </select>

            <label><?php bakery_te('issue.credit_pieces_label'); ?></label>
            <input type="number" name="credit_pieces" min="0" value="<?php echo $detail['credit_pieces'] !== null ? (int)$detail['credit_pieces'] : ''; ?>" style="width:100%;margin-bottom:10px;padding:6px">

            <label><?php bakery_te('issue.resolution_status_label'); ?></label>
            <select name="status" style="width:100%;margin-bottom:12px;padding:6px">
              <option value="resolved"><?php bakery_te('issue.status_resolved'); ?></option>
              <option value="closed"><?php bakery_te('issue.status_closed'); ?></option>
            </select>

            <button type="submit" class="btn"><?php bakery_te('issue.resolve_submit'); ?></button>
          </form>
        <?php elseif (!empty($detail['resolution_note'])): ?>
          <h3><?php bakery_te('issue.resolution_heading'); ?></h3>
          <p><?php echo nl2br(htmlspecialchars($detail['resolution_note'])); ?></p>
          <?php if (!empty($detail['internal_note'])): ?>
            <p class="issue-meta"><strong><?php bakery_te('issue.internal_note_label'); ?>:</strong> <?php echo nl2br(htmlspecialchars($detail['internal_note'])); ?></p>
          <?php endif; ?>
        <?php endif; ?>
      <?php else: ?>
        <p class="issue-meta"><?php bakery_te('issue.select_from_queue'); ?></p>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
</div>
<script>
(function () {
  document.querySelectorAll('form.request-form, form.stop-remove-form, form.issue-resolve-form').forEach(function (form) {
    form.addEventListener('submit', function () {
      var button = form.querySelector('button[type="submit"]');
      if (button) {
        button.disabled = true;
      }
    });
  });
}());
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
