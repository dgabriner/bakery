<?php
/**
 * Customer portal sign-in and instant account creation.
 */
define('ACCESS_ALLOWED', true);
define('BAKERY_SKIP_REQUEST_SECURITY', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/customer_portal.php';
require_once __DIR__ . '/includes/ui.php';

bakery_portal_apply_signin_locale();
bakery_portal_restore_trusted_device($db);

$error = '';
$next = bakery_portal_safe_next($_GET['next'] ?? '', BASE_URL . 'customer_portal.php');

$nextPath = (string)(parse_url($next, PHP_URL_PATH) ?: '');
$nextBase = basename($nextPath);
$starterReturn = $nextBase === 'starter.php';
$keepNextBases = ['starter.php', 'sfb_offerings.php'];

if (bakery_portal_customer_id() > 0) {
    header('Location: ' . $next);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!bakery_verify_csrf()) {
        $error = bakery_t('common.error_csrf');
    } else {
        $mode = ($_POST['mode'] ?? 'signin') === 'create' ? 'create' : 'signin';
        $phone = $_POST['phone'] ?? '';
        $code = $_POST['code'] ?? '';
        try {
            $result = $mode === 'create'
                ? bakery_portal_sign_in_or_register($db, $phone, $code)
                : ['success' => bakery_portal_login($db, $phone, $code), 'first_batch' => false];
            if (!empty($result['success'])) {
                // An education invite claims exactly one new baker.
                if (!empty($result['first_batch']) && function_exists('bakery_sfb_invite_lookup')) {
                    require_once __DIR__ . '/includes/sf_baker.php';
                    $claimedInvite = bakery_sfb_invite_lookup($db, (string)($_POST['invite'] ?? ''));
                    if ($claimedInvite) {
                        bakery_sfb_mark_invite_used($db, (int)$claimedInvite['id'], (int)$result['customer']['id']);
                    }
                }
                $dest = bakery_portal_safe_next($_POST['next'] ?? $next, BASE_URL . 'sfb_batches.php?welcome=1');
                // A new account starts at first batch unless returning to a
                // paid funnel (starter jar / workshops) that already holds details.
                if (!empty($result['first_batch'])) {
                    $destPath = (string)(parse_url($dest, PHP_URL_PATH) ?: '');
                    $destBase = basename($destPath);
                    if (!in_array($destBase, $keepNextBases, true)) {
                        $dest = BASE_URL . 'sfb_batches.php?welcome=1';
                    }
                }
                $destBase = basename((string)(parse_url($dest, PHP_URL_PATH) ?: ''));
                if ($destBase === 'customer_portal.php' || $destBase === '') {
                    require_once __DIR__ . '/includes/sf_baker.php';
                    $signedInId = function_exists('bakery_portal_customer_id') ? bakery_portal_customer_id() : 0;
                    if ($signedInId > 0 && bakery_sfb_intensive_ready($db)) {
                        $intensiveCard = bakery_sfb_intensive_home_card($db, $signedInId);
                        if ($intensiveCard && ($intensiveCard['prominence'] ?? '') === 'primary') {
                            $dest = BASE_URL . 'sfb_intensive.php';
                        }
                    }
                }
                if (bakery_portal_wants_remember_device()) {
                    bakery_portal_issue_trusted_device($db, bakery_portal_customer_id());
                }
                header('Location: ' . $dest);
                exit;
            }
            $error = (string)($result['error'] ?? bakery_t('portal.error_wrong_code'));
            $failurePrincipal = $mode === 'create' ? 'Customer portal signup' : 'Customer portal login';
            // A sign-in failure counts against the account that phone opens,
            // which is what locks that account after repeated guesses.
            $attemptedCustomerId = $mode === 'create' ? null : bakery_portal_attempted_customer_id($db, $phone);
            bakery_login_audit_record_failure($db, 'customer', $failurePrincipal, (string)$code, $attemptedCustomerId);
            $pressure = function_exists('bakery_login_failure_pressure')
                ? bakery_login_failure_pressure($db, 'customer')
                : ['locked' => false, 'failures' => 0];
            if (!empty($pressure['locked'])) {
                $error = bakery_t('login.lockout', ['minutes' => (int)$pressure['window_minutes']]);
            } elseif ((int)($pressure['failures'] ?? 0) >= 3) {
                $error .= ' ' . bakery_t('login.lockout_warning', [
                    'failures' => (int)$pressure['failures'],
                    'limit' => (int)$pressure['limit'],
                    'minutes' => (int)$pressure['window_minutes'],
                ]);
            }
            usleep(300000);
        } catch (Exception $e) {
            $error = bakery_t('portal.error_unavailable');
            error_log('Customer login error: ' . $e->getMessage());
        }
    }
}

$page_title = bakery_t('portal.title_sign_in');
$createFlag = (string)($_POST['mode'] ?? ($_GET['create'] ?? ''));
$createMode = ($createFlag === 'create' || $createFlag === '1');
$inviteQ = (string)($_GET['invite'] ?? '');
$toggleHref = '?' . http_build_query(array_filter([
    'create' => $createMode ? null : '1',
    'next' => $next,
    'invite' => $inviteQ !== '' ? $inviteQ : null,
]));
$rememberChecked = $_SERVER['REQUEST_METHOD'] !== 'POST' || !empty($_POST['remember']) || !isset($_POST['remember_present']);

if ($starterReturn && $createMode) {
    $heading = bakery_t('sfb.starter_jar_login_heading');
    $subtitleCreate = bakery_t('sfb.starter_jar_login_create_copy');
    $subtitleSignin = bakery_t('sfb.starter_jar_login_signin_copy');
    $submitCreate = bakery_t('sfb.starter_jar_login_create_cta');
    $submitSignin = bakery_t('sfb.starter_jar_login_signin_cta');
} elseif ($starterReturn) {
    $heading = bakery_t('sfb.starter_jar_login_heading');
    $subtitleCreate = bakery_t('sfb.starter_jar_login_create_copy');
    $subtitleSignin = bakery_t('sfb.starter_jar_login_signin_copy');
    $submitCreate = bakery_t('sfb.starter_jar_login_create_cta');
    $submitSignin = bakery_t('sfb.starter_jar_login_signin_cta');
} else {
    $heading = bakery_t('portal.heading');
    $subtitleCreate = bakery_t('portal.signin_create_copy');
    $subtitleSignin = bakery_t('portal.signin_code_copy');
    $submitCreate = bakery_t('portal.signin_create_cta');
    $submitSignin = bakery_t('portal.signin_submit');
}
$subtitle = $createMode ? $subtitleCreate : $subtitleSignin;
$submitLabel = $createMode ? $submitCreate : $submitSignin;
$currentLocale = bakery_locale();
$codeLabelCreate = bakery_t('portal.signin_choose_code');
$codeLabelSignin = bakery_t('portal.signin_your_code');
$toggleToSignin = bakery_t('portal.signin_have_account');
$toggleToCreate = bakery_t('portal.signin_first_time');
?>
<!DOCTYPE html>
<html lang="<?php echo bakery_ui_h($currentLocale); ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?php echo bakery_ui_h(bakery_csrf_token()); ?>">
  <?php require __DIR__ . '/includes/client_refresh.php'; ?>
  <?php require_once __DIR__ . '/includes/google_analytics.php'; ?>
  <script src="<?php echo bakery_asset_href('includes/csrf.js'); ?>"></script>
  <title><?php echo bakery_ui_h($page_title); ?></title>
  <style>
    :root { color-scheme: light; --ink: #35231a; --cream: #fffaf6; --terracotta: #c97740; --muted: #867769; }
    * { box-sizing: border-box; }
    body { align-items: center; background: var(--cream); color: var(--ink); display: flex; font-family: Georgia, 'Times New Roman', serif; justify-content: center; margin: 0; min-height: 100vh; min-height: 100svh; padding: 24px; }
    .wrap { max-width: 420px; text-align: center; width: 100%; }
    .logo { display: block; height: auto; margin: 0 auto 20px; max-width: 220px; mix-blend-mode: multiply; width: 60vw; }
    h1 { font-size: 1.35rem; font-weight: normal; margin: 0 0 8px; }
    .subtitle { color: var(--muted); font-size: .92rem; margin: 0 0 28px; }
    label { display: block; font-size: .88rem; margin-bottom: 8px; }
    input[type=tel] { background: transparent; border: 0; border-bottom: 2px solid #d9b49c; border-radius: 0; color: var(--ink); display: block; font-family: inherit; font-size: 16px; margin: 0 auto 22px; max-width: 300px; outline: none; padding: 10px 8px; text-align: center; width: 100%; min-height: 44px; }
    input[type=tel]:focus { border-bottom-color: var(--terracotta); }
    #phone { font-size: 1.25rem; letter-spacing: .05em; }
    #code { font-size: 2rem; letter-spacing: .45em; max-width: 220px; padding-left: 12px; }
    button { background: var(--terracotta); border: 0; border-radius: 8px; color: #fff; cursor: pointer; font: inherit; font-size: 1rem; min-height: 44px; padding: 12px 18px; width: 100%; }
    .privacy { color: var(--muted); font-size: .78rem; line-height: 1.4; margin: 18px auto 0; max-width: 320px; }
    .error { color: #9a352c; font-size: .9rem; margin: 0 0 18px; }
    .staff-link { color: var(--muted); display: block; font-size: .85rem; margin-top: 32px; }
    .staff-link a { color: var(--terracotta); }
    .remember { align-items: center; display: flex; gap: 10px; justify-content: center; margin: 0 0 18px; min-height: 44px; }
    .remember input { height: 22px; width: 22px; }
    .remember label { margin: 0; }
    .portal-lang { display: flex; gap: 8px; justify-content: flex-end; margin: 0 0 12px; }
    .portal-lang a { border: 1px solid #d9b49c; border-radius: 8px; color: var(--ink); min-height: 44px; min-width: 44px; padding: 10px 12px; text-decoration: none; }
    .portal-lang a[aria-current="true"] { background: var(--terracotta); border-color: var(--terracotta); color: #fff; }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="portal-lang" role="group" aria-label="<?php bakery_te('lang.switch_aria'); ?>">
      <a href="<?php echo bakery_ui_h(bakery_locale_switch_url('en')); ?>" hreflang="en" lang="en"<?php echo $currentLocale === 'en' ? ' aria-current="true"' : ''; ?>><?php bakery_te('lang.en'); ?></a>
      <a href="<?php echo bakery_ui_h(bakery_locale_switch_url('es')); ?>" hreflang="es" lang="es"<?php echo $currentLocale === 'es' ? ' aria-current="true"' : ''; ?>><?php bakery_te('lang.es'); ?></a>
    </div>
    <?php echo bakery_sour_flour_logo_img('logo'); ?>
    <h1><?php echo bakery_ui_h($heading); ?></h1>
    <p class="subtitle" id="signinCopy"><?php echo bakery_ui_h($subtitle); ?></p>
    <?php if ($error): ?>
      <div class="error" role="alert"><?php echo bakery_ui_h($error); ?></div>
    <?php endif; ?>
    <form method="post" action="" id="customerLoginForm">
      <?php echo bakery_csrf_field(); ?>
      <input type="hidden" name="next" value="<?php echo bakery_ui_h($next); ?>">
      <input type="hidden" name="mode" id="mode" value="<?php echo $createMode ? 'create' : 'signin'; ?>">
      <input type="hidden" name="invite" value="<?php echo bakery_ui_h($inviteQ); ?>">
      <input type="hidden" name="remember_present" value="1">
      <div id="phoneField">
      <label for="phone"><?php bakery_te('portal.signin_phone'); ?></label>
      <input type="tel" id="phone" name="phone" required
             inputmode="tel" autocomplete="tel-national" placeholder="(555) 555-5555"
             value="<?php echo bakery_ui_h($_POST['phone'] ?? ''); ?>">
      </div>
      <label for="code" id="codeLabel"><?php echo bakery_ui_h($createMode ? $codeLabelCreate : $codeLabelSignin); ?></label>
      <input type="tel" id="code" name="code" required
             inputmode="numeric" pattern="[0-9]{4}" maxlength="4" minlength="4"
             autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false"
             value="<?php echo bakery_ui_h($_POST['code'] ?? ''); ?>">
      <div class="remember">
        <input type="checkbox" id="remember" name="remember" value="1"<?php echo $rememberChecked ? ' checked' : ''; ?>>
        <label for="remember"><?php bakery_te('portal.signin_remember'); ?></label>
      </div>
      <button type="submit" id="submitButton"><?php echo bakery_ui_h($submitLabel); ?></button>
    </form>
    <p class="privacy"><a href="<?php echo bakery_ui_h($toggleHref); ?>" id="createLink"><?php echo bakery_ui_h($createMode ? $toggleToSignin : $toggleToCreate); ?></a></p>
    <a class="staff-link" href="<?php echo bakery_ui_h(BASE_URL); ?>login.php"><?php bakery_te('portal.staff_link'); ?></a>
  </div>
  <script>
    (function () {
      var phoneInput = document.getElementById('phone');
      var codeInput = document.getElementById('code');
      var form = codeInput ? codeInput.form : null;
      var modeInput = document.getElementById('mode');
      var createLink = document.getElementById('createLink');
      var submitButton = document.getElementById('submitButton');
      var codeLabel = document.getElementById('codeLabel');
      var signinCopy = document.getElementById('signinCopy');
      var copyCreate = <?php echo json_encode($subtitleCreate, JSON_UNESCAPED_UNICODE); ?>;
      var copySignin = <?php echo json_encode($subtitleSignin, JSON_UNESCAPED_UNICODE); ?>;
      var ctaCreate = <?php echo json_encode($submitCreate, JSON_UNESCAPED_UNICODE); ?>;
      var ctaSignin = <?php echo json_encode($submitSignin, JSON_UNESCAPED_UNICODE); ?>;
      var labelCreate = <?php echo json_encode($codeLabelCreate, JSON_UNESCAPED_UNICODE); ?>;
      var labelSignin = <?php echo json_encode($codeLabelSignin, JSON_UNESCAPED_UNICODE); ?>;
      var toggleSignin = <?php echo json_encode($toggleToSignin, JSON_UNESCAPED_UNICODE); ?>;
      var toggleCreate = <?php echo json_encode($toggleToCreate, JSON_UNESCAPED_UNICODE); ?>;
      var nextParam = <?php echo json_encode($next, JSON_UNESCAPED_UNICODE); ?>;
      var inviteParam = <?php echo json_encode($inviteQ, JSON_UNESCAPED_UNICODE); ?>;
      if (!codeInput || !form) return;
      codeInput.addEventListener('input', function () {
        this.value = this.value.replace(/\D/g, '').slice(0, 4);
      });
      if (phoneInput) phoneInput.addEventListener('input', function () {
        this.value = this.value.replace(/[^0-9+()\-\s]/g, '');
      });
      form.addEventListener('submit', function () {
        submitButton.disabled = true;
      });
      if (createLink) createLink.addEventListener('click', function (event) {
        event.preventDefault();
        var creating = modeInput.value !== 'create';
        modeInput.value = creating ? 'create' : 'signin';
        codeLabel.textContent = creating ? labelCreate : labelSignin;
        submitButton.textContent = creating ? ctaCreate : ctaSignin;
        signinCopy.textContent = creating ? copyCreate : copySignin;
        createLink.textContent = creating ? toggleSignin : toggleCreate;
        var q = [];
        if (creating) q.push('create=1');
        if (nextParam) q.push('next=' + encodeURIComponent(nextParam));
        if (inviteParam) q.push('invite=' + encodeURIComponent(inviteParam));
        createLink.setAttribute('href', '?' + q.join('&'));
        if (window.history && window.history.replaceState) {
          window.history.replaceState(null, '', createLink.getAttribute('href'));
        }
        (creating ? phoneInput : codeInput).focus();
      });
    })();
  </script>
</body>
</html>
