<?php
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

// Get current page name to determine if tracking should be enabled
$current_page = basename($_SERVER['PHP_SELF'], '.php');
// time_clock.php sends a bar punch back with ?clock=in|out. nav.php shows the
// toast once; drop the flag from the server's copy of this address first, so
// no link built below (language switch, punch return) brings the toast back.
if (!function_exists('bakery_shell_take_clock_flag')) {
    function bakery_shell_take_clock_flag(): string {
        static $flag = null;
        if ($flag !== null) {
            return $flag;
        }
        $flag = (string)($_GET['clock'] ?? '');
        if (isset($_GET['clock'])) {
            unset($_GET['clock']);
            $uri = (string)preg_replace('/([?&])clock=[^&]*(?:&|$)/', '$1', (string)($_SERVER['REQUEST_URI'] ?? ''));
            $_SERVER['REQUEST_URI'] = rtrim($uri, '?&');
        }
        return $flag;
    }
}
bakery_shell_take_clock_flag();
$authUser = function_exists('bakery_current_user') ? bakery_current_user() : null;
$authRoleSlug = $authUser['role_slug'] ?? '';
$isBakerUser = $authUser && $authRoleSlug === 'baker';
$isDriverUser = $authUser && bakery_is_driver_route_role($authRoleSlug);
$isManagerUser = $authUser && $authRoleSlug === 'manager';
$isCashierUser = $authUser && $authRoleSlug === 'cashier';
$isSalesUser = $authUser && $authRoleSlug === 'sales';
$isFocusedWorkspaceUser = $isBakerUser || $isDriverUser || $isManagerUser || $isCashierUser || $isSalesUser;
$showLocalDebugBanner = defined('IS_LOCAL') && IS_LOCAL && !$isBakerUser;
$showStagingBanner = defined('IS_STAGING') && IS_STAGING;
$workspaceBodyClass = $isDriverUser
    ? 'workspace-driver'
    : ($isBakerUser ? 'workspace-baker' : ($isManagerUser ? 'workspace-manager' : ($isCashierUser ? 'workspace-cashier' : ($isSalesUser ? 'workspace-sales' : ($authUser ? 'workspace-ops' : '')))));
if (!function_exists('bakery_user_can_control_auto_push')) {
    $autoPushControlPath = __DIR__ . '/auto_push_control.php';
    if (is_file($autoPushControlPath)) {
        require_once $autoPushControlPath;
    }
}
$canControlAutoPush = function_exists('bakery_user_can_control_auto_push')
    && bakery_user_can_control_auto_push($authUser);
$autoPushEnabled = $canControlAutoPush && function_exists('bakery_auto_push_is_enabled')
    ? bakery_auto_push_is_enabled()
    : false;
$currentLocale = function_exists('bakery_locale') ? bakery_locale() : 'en';
// Decide and remember the self-heal beacon before any HTML, so a page that
// already closed the session (Bakery Manager GET) can still save the mark.
$selfHealBeaconHtml = '';
if ($authUser && in_array((string)$authRoleSlug, ['administrator', 'manager', 'driver', 'driver_assistant', 'sales'], true)) {
    require_once __DIR__ . '/self_heal_day.php';
    $selfHealNow = function_exists('bakery_cron_now') ? bakery_cron_now() : null;
    $selfHealDay = ($selfHealNow instanceof DateTimeImmutable && function_exists('bakery_demand_self_heal_sell_day'))
        ? bakery_demand_self_heal_sell_day($selfHealNow)
        : '';
    $selfHealWindowOpen = $selfHealNow instanceof DateTimeImmutable
        && function_exists('bakery_demand_self_heal_window_open')
        && bakery_demand_self_heal_window_open($selfHealNow);
    if ($selfHealDay !== '' && $selfHealWindowOpen && function_exists('bakery_self_heal_beacon_should_fire') && bakery_self_heal_beacon_should_fire($selfHealDay)) {
        require_once __DIR__ . '/daily_order_generation.php';
        ob_start();
        bakery_demand_self_heal_render_beacon();
        $capturedHealHtml = ob_get_clean();
        if (trim((string)$capturedHealHtml) !== '') {
            $selfHealBeaconHtml = $capturedHealHtml;
            $selfHealStartedSession = false;
            if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
                $selfHealStartedSession = session_start();
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                bakery_self_heal_beacon_mark_fired($selfHealDay);
            }
            if ($selfHealStartedSession) {
                session_write_close();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($currentLocale, ENT_QUOTES, 'UTF-8'); ?>">
<head>
    <meta charset="UTF-8">
    <script>/* Queue browser errors until the deferred shell.js reports them (at most 20). */window.__sfErrQ=[];window.addEventListener('error',function(e){var q=window.__sfErrQ;if(q&&q.length<20)q.push({t:'error',e:e});},true);window.addEventListener('unhandledrejection',function(e){var q=window.__sfErrQ;if(q&&q.length<20)q.push({t:'rejection',e:e});});</script>
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="app-base-url" content="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>">
    <?php
    // Baker, driver and cashier screens are drawn light only. Samsung Internet
    // and Chrome "auto-dark" invert them otherwise (amber active tabs went
    // unreadable). Plain "light" does not opt out of that; "only light" does.
    if (empty($pageColorScheme) && ($isBakerUser || $isDriverUser || $isCashierUser)) {
        $pageColorScheme = 'only light';
    } elseif (isset($pageColorScheme) && $pageColorScheme === 'light') {
        $pageColorScheme = 'only light';
    }
    ?>
    <?php if (!empty($pageColorScheme)): ?>
    <meta name="color-scheme" content="<?php echo htmlspecialchars((string)$pageColorScheme, ENT_QUOTES, 'UTF-8'); ?>">
    <?php endif; ?>
    <?php require __DIR__ . '/client_refresh.php'; ?>
    <?php require_once __DIR__ . '/google_analytics.php'; ?>
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <?php if (!defined('IS_LOCAL') || !IS_LOCAL): ?>
    <meta http-equiv="Content-Security-Policy" content="upgrade-insecure-requests">
    <?php endif; ?>
    <?php if ($authUser && function_exists('bakery_csrf_token')): ?>
    <meta name="csrf-token" content="<?php echo htmlspecialchars(bakery_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="login-audit-session" content="<?php echo (int)bakery_login_audit_current_id(); ?>">
    <script src="<?php echo bakery_asset_href('includes/csrf.js'); ?>"></script>
    <?php endif; ?>
    <?php
    if ($selfHealBeaconHtml !== '') {
        echo $selfHealBeaconHtml;
    }
    ?>
    <title><?php echo isset($page_title) ? $page_title . ' - ' : ''; ?><?php echo SITE_NAME; ?></title>
    <link rel="stylesheet" href="<?php echo bakery_asset_href('css/tokens.css'); ?>">
    <link rel="stylesheet" href="<?php echo bakery_asset_href('css/base.css'); ?>">
    <link rel="stylesheet" href="<?php echo bakery_asset_href('css/nav.css'); ?>">
    <link rel="stylesheet" href="<?php echo bakery_asset_href('css/kitchen.css'); ?>">
    <link rel="stylesheet" href="<?php echo bakery_asset_href('css/styles.css'); ?>">
    <?php if (in_array($current_page, ['sales_home', 'leads'], true)): ?>
    <link rel="stylesheet" href="<?php echo bakery_asset_href('css/sales_home.css'); ?>">
    <?php endif; ?>
    <?php if ($current_page === 'sandbox'): ?>
    <link rel="stylesheet" href="<?php echo bakery_asset_href('css/sandbox.css'); ?>">
    <?php endif; ?>
    <script defer src="<?php echo bakery_asset_href('includes/shell.js'); ?>"></script>
    <?php if ($authUser): ?>
    <script>
    (function () {
      function removeLegacyLocationPrompt() {
        document.querySelectorAll('[data-login-location-choice]').forEach(function (node) { node.remove(); });
      }
      removeLegacyLocationPrompt();
      document.addEventListener('DOMContentLoaded', removeLegacyLocationPrompt);
      if (typeof MutationObserver === 'function') {
        document.addEventListener('DOMContentLoaded', function () {
          if (document.body) {
            new MutationObserver(removeLegacyLocationPrompt).observe(document.body, { childList: true, subtree: true });
          }
        });
      }
      window.setTimeout(removeLegacyLocationPrompt, 900);
      window.setTimeout(removeLegacyLocationPrompt, 1500);
    }());
    </script>
    <script defer src="<?php echo bakery_asset_href('includes/login_audit.js'); ?>"></script>
    <?php endif; ?>
    <?php if ($authUser && in_array($authRoleSlug, ['administrator', 'manager'], true)): ?>
    <script defer src="<?php echo bakery_asset_href('includes/staff_alerts.js'); ?>"></script>
    <?php endif; ?>
    <script>window.__BAKERY_LOCALE__ = <?php echo json_encode($currentLocale); ?>;
    window.bakeryLocaleTime = function (value, withSeconds) {
      var date = value instanceof Date ? value : new Date(value);
      if (isNaN(date.getTime())) {
        return '';
      }
      var hour24 = date.getHours();
      var hour12 = hour24 % 12;
      if (hour12 === 0) {
        hour12 = 12;
      }
      var clock = String(hour12) + ':' + String(date.getMinutes()).padStart(2, '0');
      if (withSeconds) {
        clock += ':' + String(date.getSeconds()).padStart(2, '0');
      }
      var suffix = window.__BAKERY_LOCALE__ === 'es'
        ? (hour24 < 12 ? 'a. m.' : 'p. m.')
        : (hour24 < 12 ? 'AM' : 'PM');
      return clock + ' ' + suffix;
    };
    window.__BAKERY_I18N__ = <?php echo json_encode([
        'saving' => bakery_t('common.saving'),
        'loading' => bakery_t('common.loading'),
        'cancel' => bakery_t('common.cancel'),
        'save' => bakery_t('common.save'),
        'today' => bakery_t('common.today'),
        'previous' => bakery_t('ui.previous'),
        'next' => bakery_t('ui.next'),
        'loading_order' => bakery_t('driver.loading_order'),
        'loading_order_details' => bakery_t('driver.loading_order_details'),
        'loading_photos' => bakery_t('driver.loading_photos'),
        'something_failed' => bakery_t('error.something_failed'),
    ], JSON_UNESCAPED_UNICODE); ?>;</script>

    <?php if ($current_page === 'driver'): ?>
    <!-- GPS Tracking Script (Driver Page Only) -->
    <script src="<?php echo bakery_asset_href('includes/global_tracking.js'); ?>"></script>
    <?php endif; ?>
</head>
<body<?php echo $workspaceBodyClass !== '' ? ' class="' . htmlspecialchars($workspaceBodyClass, ENT_QUOTES, 'UTF-8') . '"' : ''; ?>>
<?php if ($showStagingBanner): ?>
<div class="local-env-banner staging-env-banner" role="alert">
  <div class="local-env-banner-row">
    <span><?php echo htmlspecialchars(bakery_t('env.staging', ['db' => defined('DB_NAME') ? DB_NAME : 'unknown', 'host' => defined('DB_HOST') ? DB_HOST : 'unknown'])); ?></span>
    <?php if (($authRoleSlug ?? '') === 'administrator' && function_exists('bakery_csrf_field')): ?>
      <?php
        require_once __DIR__ . '/staging_live_approval.php';
        echo bakery_staging_live_files_banner_controls();
      ?>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php if ($showLocalDebugBanner): ?>
<?php if (defined('USE_PROD_DB') && USE_PROD_DB): ?>
<div class="local-env-banner prod-db-banner" role="alert">
  <div class="local-env-banner-row">
    <span><?php echo htmlspecialchars(bakery_t('env.prod_db', ['db' => defined('DB_NAME') ? DB_NAME : 'unknown', 'host' => defined('DB_HOST') ? DB_HOST : 'unknown'])); ?></span>
    <button type="button" class="local-env-banner-dismiss" data-dismiss-prod-db-banner aria-label="<?php bakery_te('common.hide_warning'); ?>"><?php bakery_te('common.hide_warning'); ?></button>
    <?php if ($canControlAutoPush): ?>
    <div id="auto-push-controls" class="auto-push-controls <?php echo $autoPushEnabled ? 'auto-push-on' : 'auto-push-off'; ?>" data-base-url="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>" data-status-unavailable="<?php echo htmlspecialchars(bakery_t('auto_push.status_unavailable'), ENT_QUOTES, 'UTF-8'); ?>">
      <span class="auto-push-label"><?php bakery_te('env.auto_push'); ?></span>
      <label class="auto-push-switch" title="<?php bakery_te('env.auto_push_title'); ?>">
        <input type="checkbox" id="auto-push-toggle" <?php echo $autoPushEnabled ? 'checked' : ''; ?> aria-checked="<?php echo $autoPushEnabled ? 'true' : 'false'; ?>">
        <span class="auto-push-slider"></span>
      </label>
      <button type="button" class="auto-push-sync<?php echo $autoPushEnabled ? '' : ' auto-push-sync-emphasis'; ?>" id="auto-push-sync"><?php bakery_te('env.sync_live'); ?></button>
      <span class="auto-push-status auto-push-status--muted" id="auto-push-status"></span>
    </div>
    <?php endif; ?>
  </div>
</div>
<script>
  (function () {
    var storageKey = 'bakery-hide-prod-db-banner';
    var banner = document.querySelector('.prod-db-banner');
    var dismissButton = document.querySelector('[data-dismiss-prod-db-banner]');
    if (!banner || !dismissButton) {
      return;
    }

    try {
      if (window.sessionStorage.getItem(storageKey) === '1') {
        banner.hidden = true;
      }
    } catch (error) {
      // The dismiss action still works when browser storage is unavailable.
    }

    dismissButton.addEventListener('click', function () {
      banner.hidden = true;
      try {
        window.sessionStorage.setItem(storageKey, '1');
      } catch (error) {
        // The banner remains hidden until this page is reloaded.
      }
    });
  }());
</script>
<?php else: ?>
<div class="local-env-banner" role="status">
  <div class="local-env-banner-row">
    <span><?php echo htmlspecialchars(bakery_t('env.local', ['db' => defined('DB_NAME') ? DB_NAME : 'unknown', 'host' => defined('DB_HOST') ? DB_HOST : 'unknown'])); ?></span>
    <?php if (isset($db) && $db instanceof PDO && function_exists('bakery_local_using_demo_fixtures') && bakery_local_using_demo_fixtures($db)): ?>
    <span><?php bakery_te('env.demo_fixtures'); ?></span>
    <?php endif; ?>
    <?php if ($canControlAutoPush): ?>
    <div id="auto-push-controls" class="auto-push-controls <?php echo $autoPushEnabled ? 'auto-push-on' : 'auto-push-off'; ?>" data-base-url="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>" data-status-unavailable="<?php echo htmlspecialchars(bakery_t('auto_push.status_unavailable'), ENT_QUOTES, 'UTF-8'); ?>">
      <span class="auto-push-label"><?php bakery_te('env.auto_push'); ?></span>
      <label class="auto-push-switch" title="<?php bakery_te('env.auto_push_title'); ?>">
        <input type="checkbox" id="auto-push-toggle" <?php echo $autoPushEnabled ? 'checked' : ''; ?> aria-checked="<?php echo $autoPushEnabled ? 'true' : 'false'; ?>">
        <span class="auto-push-slider"></span>
      </label>
      <button type="button" class="auto-push-sync<?php echo $autoPushEnabled ? '' : ' auto-push-sync-emphasis'; ?>" id="auto-push-sync"><?php bakery_te('env.sync_live'); ?></button>
      <span class="auto-push-status auto-push-status--muted" id="auto-push-status"></span>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php if ($canControlAutoPush): ?>
<script src="<?php echo bakery_asset_href('includes/auto_push_control.js'); ?>"></script>
<?php endif; ?>
<?php endif; ?>
<?php if ($authUser && !$isFocusedWorkspaceUser): ?>
<?php
  $authSelectedDriverName = function_exists('bakery_get_selected_driver_name') ? bakery_get_selected_driver_name() : '';
  $authSelectedDriverId = function_exists('bakery_get_selected_driver_id') ? bakery_get_selected_driver_id() : 0;
?>
<div class="auth-bar">
    <span><?php echo htmlspecialchars($authUser['display_name'] . ' (' . $authUser['role_slug'] . ')'); ?></span>
  <?php if ($authSelectedDriverId > 0 && in_array($current_page, ['driver', 'driver_stops'], true)): ?>
  <div class="auth-bar-driver">
    <?php echo htmlspecialchars(bakery_t('role.driving_as')); ?> <strong><?php echo htmlspecialchars($authSelectedDriverName !== '' ? $authSelectedDriverName : ('#' . $authSelectedDriverId)); ?></strong>
    <?php if ($authRoleSlug === 'administrator' && function_exists('bakery_csrf_field') && function_exists('bakery_admin_leave_driver_view_label')): ?>
    <form method="post" action="<?php echo htmlspecialchars(BASE_URL); ?>index.php">
      <?php echo bakery_csrf_field(); ?>
      <input type="hidden" name="admin_craft_preview" value="exit">
      <button type="submit" style="min-height:44px;padding:0 14px;font-size:16px"><?php echo htmlspecialchars(bakery_admin_leave_driver_view_label(), ENT_QUOTES, 'UTF-8'); ?></button>
    </form>
    <?php endif; ?>
    · <a href="<?php echo htmlspecialchars(BASE_URL); ?>driver.php?change_driver=1"><?php bakery_te('common.change'); ?></a>
  </div>
  <?php endif; ?>
  <?php $langSwitchVariant = 'inline'; require __DIR__ . '/language_switch.php'; ?>
  <form method="post" action="<?php echo htmlspecialchars(BASE_URL); ?>logout.php">
    <?php echo bakery_csrf_field(); ?>
    <button type="submit"><?php bakery_te('common.log_out'); ?></button>
  </form>
</div>
<?php endif; ?>
