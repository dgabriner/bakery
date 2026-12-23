<?php
/**
 * Customer-facing QR activation and sign-in.
 * ?signup=TOKEN is a sales lead's sign-up link: our catalog and self-setup
 * for a new customer (includes/lead_signup_page.php).
 */
define('ACCESS_ALLOWED', true);
define('BAKERY_SKIP_REQUEST_SECURITY', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/customer_qr_login.php';

// A sales lead's sign-up link: catalog plus self-setup for a new customer (#229).
if (isset($_GET['signup']) || isset($_POST['signup'])) {
    require __DIR__ . '/includes/lead_signup_page.php';
    exit;
}

require_once __DIR__ . '/includes/ui.php';
bakery_portal_apply_signin_locale();

$token = strtolower(trim((string)($_GET['token'] ?? $_POST['token'] ?? '')));
$status = bakery_customer_qr_invite_status($db, $token);
$invite = ($status['state'] === 'valid') ? $status['invite'] : null;
$error = '';

// A valid invite for a different store wins over a remembered session.
// Don't restore a remembered phone while an invite is open: restoring starts
// a new session (new CSRF token), so the invite form could never be submitted.
// Clear only the session so the other store's device row stays.
if (!$invite) {
    bakery_portal_restore_trusted_device($db);
}
if ($invite && bakery_portal_customer_id() > 0 && bakery_portal_customer_id() !== (int)$invite['customer_id']) {
    bakery_portal_clear_session();
} elseif (bakery_portal_customer_id() > 0) {
    header('Location: ' . BASE_URL . 'customer_portal.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!bakery_verify_csrf()) {
        $error = bakery_t('common.error_csrf');
    } elseif (!$invite) {
        $error = $status['state'] === 'used'
            ? bakery_t('qr.invite_used')
            : bakery_t('qr.invite_expired');
    } else {
        try {
            $result = bakery_customer_qr_complete($db, $token, (string)($_POST['code'] ?? ''), (string)($_POST['code_confirmation'] ?? ''));
            if (!empty($result['success'])) {
                bakery_portal_issue_trusted_device($db, (int)$result['customer_id'], true);
                header('Location: ' . BASE_URL . 'customer_portal.php');
                exit;
            }
            $error = (string)($result['error'] ?? bakery_t('qr.error_signin'));
            usleep(300000);
            $status = bakery_customer_qr_invite_status($db, $token);
            $invite = ($status['state'] === 'valid') ? $status['invite'] : null;
        } catch (Throwable $e) {
            error_log('Customer QR login error: ' . $e->getMessage());
            $error = bakery_t('portal.error_unavailable');
        }
    }
}

$currentLocale = bakery_locale();
$inactiveTitle = bakery_t('qr.invite_missing');
$inactiveLede = bakery_t('qr.ask_bakery');
if ($status['state'] === 'used') {
    $inactiveTitle = bakery_t('qr.invite_used');
    $inactiveLede = bakery_t('qr.ask_bakery');
} elseif ($status['state'] === 'expired') {
    $inactiveTitle = bakery_t('qr.invite_expired');
    $inactiveLede = bakery_t('qr.ask_bakery');
}
?>
<!DOCTYPE html>
<html lang="<?php echo bakery_ui_h($currentLocale); ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php bakery_te('portal.title_sign_in'); ?></title>
  <?php require __DIR__ . '/includes/client_refresh.php'; ?>
  <?php require_once __DIR__ . '/includes/google_analytics.php'; ?>
  <link rel="stylesheet" href="<?php echo bakery_asset_href('css/qr_login.css'); ?>">
  <style>
    .portal-lang { display:flex; gap:8px; justify-content:flex-end; margin:0 0 12px; }
    .portal-lang a { border:1px solid #e9dfc9; border-radius:8px; color:#512d1b; min-height:44px; min-width:44px; padding:10px 12px; text-decoration:none; }
    .portal-lang a[aria-current="true"] { background:#24784b; border-color:#24784b; color:#fff; }
    .qr-code-form input, .qr-code-form button { font-size:16px; min-height:44px; }
  </style>
</head>
<body class="qr-customer-body">
  <main class="qr-customer-card">
    <div class="portal-lang" role="group" aria-label="<?php bakery_te('lang.switch_aria'); ?>">
      <a href="<?php echo bakery_ui_h(bakery_locale_switch_url('en')); ?>" hreflang="en" lang="en"<?php echo $currentLocale === 'en' ? ' aria-current="true"' : ''; ?>><?php bakery_te('lang.en'); ?></a>
      <a href="<?php echo bakery_ui_h(bakery_locale_switch_url('es')); ?>" hreflang="es" lang="es"<?php echo $currentLocale === 'es' ? ' aria-current="true"' : ''; ?>><?php bakery_te('lang.es'); ?></a>
    </div>
    <?php echo bakery_sour_flour_logo_img('qr-customer-logo'); ?>
    <?php if (!$invite): ?>
      <div class="qr-status-icon qr-status-icon--muted" aria-hidden="true">!</div>
      <p class="qr-eyebrow"><?php bakery_te('portal.heading'); ?></p>
      <h1><?php echo bakery_ui_h($inactiveTitle); ?></h1>
      <p class="qr-lede"><?php echo bakery_ui_h($inactiveLede); ?> <?php echo bakery_ui_h(BAKERY_PUBLIC_PHONE); ?></p>
    <?php else: ?>
      <div class="qr-status-icon" aria-hidden="true">&#10003;</div>
      <p class="qr-eyebrow"><?php echo bakery_ui_h(bakery_t('qr.welcome', ['name' => (string)$invite['name']])); ?></p>
      <h1><?php bakery_te('qr.choose_code'); ?></h1>
      <p class="qr-lede"><?php bakery_te('qr.choose_code_lede'); ?></p>
      <?php if ($error): ?><div class="qr-alert" role="alert"><?php echo bakery_ui_h($error); ?></div><?php endif; ?>
      <form method="post" class="qr-code-form">
        <?php echo bakery_csrf_field(); ?>
        <input type="hidden" name="token" value="<?php echo bakery_ui_h($token); ?>">
        <label for="code"><?php bakery_te('qr.new_code'); ?></label>
        <input type="tel" id="code" name="code" required inputmode="numeric" pattern="[0-9]{4}" maxlength="4" minlength="4" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" autofocus aria-describedby="codeHint">
        <span id="codeHint" class="qr-field-hint"><?php bakery_te('qr.four_numbers'); ?></span>
        <label for="code_confirmation"><?php bakery_te('qr.enter_again'); ?></label>
        <input type="tel" id="code_confirmation" name="code_confirmation" required inputmode="numeric" pattern="[0-9]{4}" maxlength="4" minlength="4" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false">
        <button type="submit"><?php bakery_te('qr.save_and_enter'); ?></button>
      </form>
      <p class="qr-privacy-note"><?php bakery_te('qr.keep_private'); ?></p>
    <?php endif; ?>
  </main>
  <script>
  document.querySelectorAll('.qr-code-form input[type="tel"]').forEach(function (input) {
    input.addEventListener('input', function () { input.value = input.value.replace(/\D/g, '').slice(0, 4); });
  });
  var qrForm = document.querySelector('.qr-code-form');
  if (qrForm) qrForm.addEventListener('submit', function () {
    var button = qrForm.querySelector('button');
    if (button) button.disabled = true;
  });
  </script>
</body>
</html>
