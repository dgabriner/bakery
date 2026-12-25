<?php
/** Staff page for portal invites: in-person QR and a 72-hour texted link. */
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/customer_qr_login.php';
require_once __DIR__ . '/includes/ui.php';

bakery_require_role(['administrator', 'manager', 'driver', 'driver_assistant']);
$user = bakery_current_user();
$isDriver = bakery_is_driver_route_role($user['role_slug'] ?? '');
$customers = [];
$selectedCustomer = null;
$invite = null;
$error = '';
$accessList = [];

if ($isDriver) {
    $selectedCustomer = bakery_customer_qr_current_stop($db, bakery_route_worker_driver_id($db, $user, date('Y-m-d')));
} else {
    $accessList = bakery_customer_qr_access_list($db);
    $customers = $accessList;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customerId = $isDriver ? (int)($selectedCustomer['id'] ?? 0) : (int)($_POST['customer_id'] ?? 0);
    $action = (string)($_POST['invite_action'] ?? 'qr');
    if ($customerId <= 0) {
        $error = $isDriver ? bakery_t('qr.staff_no_stop') : bakery_t('qr.staff_choose_store');
    } else {
        try {
            if (!$isDriver) {
                foreach ($customers as $customer) {
                    if ((int)$customer['id'] === $customerId) { $selectedCustomer = $customer; break; }
                }
                if (!$selectedCustomer) throw new RuntimeException(bakery_t('qr.staff_store_missing'));
            }
            $ttl = (!$isDriver && $action === 'text')
                ? BAKERY_CUSTOMER_INVITE_TTL_MINUTES
                : BAKERY_CUSTOMER_QR_TTL_MINUTES;
            $invite = bakery_customer_qr_create_invite($db, $customerId, $user, $ttl);
        } catch (Throwable $e) {
            error_log('Generate customer QR error: ' . $e->getMessage());
            $error = $e->getMessage() === 'Customer QR Login is not installed yet.'
                ? bakery_t('qr.staff_needs_update')
                : bakery_t('qr.staff_create_failed');
        }
    }
}

$page_title = bakery_t('qr.staff_title');
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/nav.php';
$inviteUrl = '';
$smsHref = '';
if ($invite) {
    $invitePath = BASE_URL . 'customer_qr_login.php?token=' . rawurlencode($invite['token']);
    $inviteUrl = $invitePath;
    $smsHref = bakery_customer_qr_sms_href((string)($invite['customer_phone'] ?? ''), $invitePath);
}
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/qr_login.css'); ?>">
<style>
  .qr-access-table { border-collapse: collapse; margin-top: 18px; width: 100%; }
  .qr-access-table th, .qr-access-table td { border-bottom: 1px solid var(--qr-line); padding: 10px 8px; text-align: left; vertical-align: middle; }
  .qr-access-table button, .qr-access-actions button, .qr-staff-page .qr-primary-button, .qr-staff-page .qr-secondary-button { min-height: 44px; }
  .qr-access-actions { display: flex; flex-wrap: wrap; gap: 8px; }
  .qr-staff-page input, .qr-staff-page select { font-size: 16px; }
  @media (max-width: 720px) {
    .qr-access-table, .qr-access-table thead, .qr-access-table tbody, .qr-access-table th, .qr-access-table td, .qr-access-table tr { display: block; }
    .qr-access-table thead { display: none; }
    .qr-access-table tr { border: 1px solid var(--qr-line); border-radius: 12px; margin: 0 0 12px; padding: 10px; }
  }
</style>
<main class="qr-staff-page">
  <header class="qr-page-header">
    <p class="qr-eyebrow"><?php echo bakery_ui_h($isDriver ? bakery_t('qr.staff_current_stop') : bakery_t('qr.staff_access')); ?></p>
    <h1><?php bakery_te('qr.staff_title'); ?></h1>
    <p><?php bakery_te('qr.staff_lede'); ?></p>
  </header>
  <?php if ($error): ?><div class="qr-staff-alert" role="alert"><?php echo bakery_ui_h($error); ?></div><?php endif; ?>

  <?php if ($invite): ?>
    <section class="qr-result-card" aria-labelledby="qrResultTitle">
      <div class="qr-result-copy">
        <p class="qr-eyebrow"><?php bakery_te($invite['kind'] === 'invite' ? 'qr.staff_ready_text' : 'qr.staff_ready_scan'); ?></p>
        <h2 id="qrResultTitle"><?php echo bakery_ui_h($invite['customer_name']); ?></h2>
        <p><?php echo bakery_ui_h($invite['kind'] === 'invite'
            ? bakery_t('qr.staff_text_expires', ['hours' => 72])
            : bakery_t('qr.staff_qr_expires', ['minutes' => (int)$invite['expires_minutes']])); ?></p>
      </div>
      <?php if ($invite['kind'] !== 'invite'): ?>
      <div class="qr-code-shell">
        <div id="customerQrCode" class="qr-code-image" data-invite-path="<?php echo bakery_ui_h($inviteUrl); ?>" aria-label="<?php echo bakery_ui_h(bakery_t('qr.staff_qr_for', ['name' => $invite['customer_name']])); ?>"></div>
        <p id="qrLoadMessage" class="qr-load-message"><?php bakery_te('qr.staff_preparing'); ?></p>
      </div>
      <?php endif; ?>
      <div class="qr-result-actions">
        <?php if ($invite['kind'] === 'invite'): ?>
          <a class="qr-primary-button" data-sms-link href="<?php echo bakery_ui_h($smsHref); ?>"><?php bakery_te('qr.staff_text_link'); ?></a>
        <?php endif; ?>
        <button type="button" class="qr-secondary-button" data-copy-qr-link><?php bakery_te('qr.staff_copy_link'); ?></button>
        <a class="qr-secondary-button" data-open-qr-link href="<?php echo bakery_ui_h($inviteUrl); ?>" target="_blank" rel="noopener"><?php bakery_te('qr.staff_open_login'); ?></a>
      </div>
      <p class="qr-copy-status" role="status" aria-live="polite"></p>
    </section>
  <?php elseif ($isDriver): ?>
    <section class="qr-generator-card">
      <?php if ($selectedCustomer): ?>
        <div class="qr-customer-summary">
          <span class="qr-customer-avatar" aria-hidden="true"><?php echo bakery_ui_h(function_exists('mb_substr') ? mb_strtoupper(mb_substr((string)$selectedCustomer['name'], 0, 1, 'UTF-8'), 'UTF-8') : strtoupper(substr((string)$selectedCustomer['name'], 0, 1))); ?></span>
          <div><strong><?php echo bakery_ui_h($selectedCustomer['name']); ?></strong><span><?php echo bakery_ui_h($selectedCustomer['address'] ?: bakery_t('qr.staff_current_customer')); ?></span></div>
        </div>
        <form method="post"><?php echo bakery_csrf_field(); ?><button type="submit" class="qr-primary-button"><?php bakery_te('qr.staff_generate_stop'); ?></button></form>
      <?php else: ?>
        <div class="qr-empty-state"><strong><?php bakery_te('qr.staff_no_stop_title'); ?></strong><p><?php bakery_te('qr.staff_no_stop_next'); ?></p></div>
      <?php endif; ?>
    </section>
  <?php else: ?>
    <section class="qr-generator-card">
      <form method="post" class="qr-admin-form" id="qrInviteForm">
        <?php echo bakery_csrf_field(); ?>
        <input type="hidden" name="invite_action" id="inviteAction" value="qr">
        <label for="customerSearch"><?php bakery_te('qr.staff_select_store'); ?></label>
        <input type="search" id="customerSearch" placeholder="<?php echo bakery_ui_h(bakery_t('qr.staff_search')); ?>" autocomplete="off" aria-controls="customerPicker">
        <select id="customerPicker" name="customer_id" required size="8" aria-label="<?php echo bakery_ui_h(bakery_t('qr.staff_select_store')); ?>">
          <?php foreach ($customers as $customer): ?>
            <option value="<?php echo (int)$customer['id']; ?>" data-search="<?php echo bakery_ui_h(strtolower($customer['name'] . ' ' . ($customer['address'] ?? ''))); ?>"><?php echo bakery_ui_h($customer['name'] . (!empty($customer['portal_enabled']) ? ' · ' . bakery_t('qr.staff_portal_on') : ' · ' . bakery_t('qr.staff_portal_off'))); ?></option>
          <?php endforeach; ?>
        </select>
        <p class="qr-picker-count"><span data-customer-count><?php echo count($customers); ?></span> <?php bakery_te('qr.staff_stores'); ?></p>
        <div class="qr-access-actions">
          <button type="submit" class="qr-primary-button" data-invite-action="qr"><?php bakery_te('qr.staff_generate_qr'); ?></button>
          <button type="submit" class="qr-secondary-button" data-invite-action="text"><?php bakery_te('qr.staff_make_text'); ?></button>
        </div>
      </form>
    </section>
    <section class="qr-generator-card" style="margin-top:18px;">
      <h2><?php bakery_te('qr.staff_list_title'); ?></h2>
      <?php if (!$accessList): ?>
        <p><?php bakery_te('qr.staff_list_empty'); ?></p>
      <?php else: ?>
        <table class="qr-access-table">
          <thead>
            <tr>
              <th><?php bakery_te('qr.staff_col_store'); ?></th>
              <th><?php bakery_te('qr.staff_col_portal'); ?></th>
              <th><?php bakery_te('qr.staff_col_last'); ?></th>
              <th><?php bakery_te('qr.staff_col_invite'); ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($accessList as $store): ?>
              <tr>
                <td><?php echo bakery_ui_h($store['name']); ?></td>
                <td><?php echo bakery_ui_h(!empty($store['portal_enabled']) ? bakery_t('qr.staff_portal_on') : bakery_t('qr.staff_portal_off')); ?></td>
                <td><?php echo bakery_ui_h(!empty($store['last_sign_in']) ? (string)$store['last_sign_in'] : bakery_t('qr.staff_never')); ?></td>
                <td>
                  <form method="post" class="qr-access-actions">
                    <?php echo bakery_csrf_field(); ?>
                    <input type="hidden" name="customer_id" value="<?php echo (int)$store['id']; ?>">
                    <button type="submit" name="invite_action" value="qr" class="qr-secondary-button"><?php bakery_te('qr.staff_invite_qr'); ?></button>
                    <button type="submit" name="invite_action" value="text" class="qr-secondary-button"><?php bakery_te('qr.staff_invite'); ?></button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</main>
<?php echo bakery_ui_script_tag(); ?>

<?php if ($invite): ?>
<script src="<?php echo bakery_asset_href('assets/js/qrcode.min.js'); ?>" integrity="sha384-3zSEDfvllQohrq0PHL1fOXJuC/jSOO34H46t6UQfobFOmxE5BpjjaIJY5F2/bMnU"></script>
<script>
(function () {
  var holder = document.getElementById('customerQrCode');
  var message = document.getElementById('qrLoadMessage');
  var invitePath = <?php echo json_encode($inviteUrl, JSON_UNESCAPED_UNICODE); ?>;
  var absoluteUrl = new URL(invitePath, window.location.href).href;
  var openLink = document.querySelector('[data-open-qr-link]');
  if (openLink) openLink.href = absoluteUrl;
  var smsLink = document.querySelector('[data-sms-link]');
  if (smsLink) {
    var phone = <?php echo json_encode((string)($invite['customer_phone'] ?? ''), JSON_UNESCAPED_UNICODE); ?>;
    var digits = String(phone).replace(/\D/g, '');
    if (digits.length === 11 && digits.charAt(0) === '1') digits = digits.slice(1);
    var body = <?php echo json_encode(bakery_t('qr.sms_body', ['url' => '__URL__']), JSON_UNESCAPED_UNICODE); ?>.replace('__URL__', absoluteUrl);
    smsLink.href = 'sms:' + (digits.length === 10 ? digits : '') + '?body=' + encodeURIComponent(body);
  }
  if (holder && window.QRCode) {
    new QRCode(holder, { text: absoluteUrl, width: 240, height: 240, colorDark: '#183c38', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
    if (message) message.hidden = true;
  } else if (message) message.textContent = <?php echo json_encode(bakery_t('qr.staff_qr_failed'), JSON_UNESCAPED_UNICODE); ?>;
  var copyButton = document.querySelector('[data-copy-qr-link]');
  var status = document.querySelector('.qr-copy-status');
  var copied = <?php echo json_encode(bakery_t('qr.staff_copied'), JSON_UNESCAPED_UNICODE); ?>;
  if (copyButton) copyButton.addEventListener('click', function () {
    navigator.clipboard.writeText(absoluteUrl).then(function () {
      if (status) status.textContent = copied;
      if (window.BakeryUI && BakeryUI.toast) BakeryUI.toast(copied);
    }, function () { if (status) status.textContent = absoluteUrl; });
  });
}());
</script>
<?php elseif (!$isDriver): ?>
<script>
(function () {
  var search = document.getElementById('customerSearch');
  var picker = document.getElementById('customerPicker');
  var count = document.querySelector('[data-customer-count]');
  var form = document.getElementById('qrInviteForm');
  var actionInput = document.getElementById('inviteAction');
  if (form) {
    form.querySelectorAll('[data-invite-action]').forEach(function (button) {
      button.addEventListener('click', function () {
        if (actionInput) actionInput.value = button.getAttribute('data-invite-action') || 'qr';
      });
    });
    form.addEventListener('submit', function () {
      form.querySelectorAll('button').forEach(function (button) { button.disabled = true; });
    });
  }
  if (!search || !picker) return;
  var options = Array.prototype.slice.call(picker.options);
  search.addEventListener('input', function () {
    var query = search.value.trim().toLowerCase();
    var visible = 0;
    options.forEach(function (option) {
      var match = !query || option.dataset.search.indexOf(query) !== -1;
      option.hidden = !match;
      if (match) visible++;
    });
    if (count) count.textContent = visible;
  });
}());
</script>
<?php endif; ?>
