<?php
/**
 * Login page: 4-digit code sign-in (public exception to auth gate).
 */
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/staff_driver_profile.php';
if (is_file(__DIR__ . '/includes/sandbox.php')) {
    require_once __DIR__ . '/includes/sandbox.php';
}

// Already logged in → home. Jasmine's practice login opens the Sandbox.
// A manager who drives (Laura) opens her route; other roles keep their home.
if ($existingUser = bakery_current_user()) {
    $existingDb = null;
    try {
        $existingDb = check_mysql_connection();
    } catch (Throwable $e) {
        $existingDb = null;
    }
    $sandboxHome = function_exists('bakery_sandbox_home_for_user') ? bakery_sandbox_home_for_user($existingUser) : null;
    $existingHome = $sandboxHome ?? bakery_staff_login_home($existingDb, $existingUser);
    if ($sandboxHome === null && ($existingUser['role_slug'] ?? '') === 'administrator' && function_exists('bakery_admin_workspace_mode_home')) {
        $existingHome = bakery_admin_workspace_mode_home(bakery_admin_workspace_mode());
    }
    header('Location: ' . BASE_URL . $existingHome);
    exit;
}

/**
 * Same-site path only. Rejects protocol-relative URLs and header injection.
 */
function bakery_login_safe_next(string $candidate, string $fallback): string
{
    // Any control character (TAB included) or DEL is refused: browsers drop
    // some of them, which can turn "/<TAB>/host" into "//host".
    if ($candidate === '' || preg_match('/[\x00-\x1F\x7F]/', $candidate)) {
        return $fallback;
    }
    if ($candidate[0] !== '/' || (isset($candidate[1]) && ($candidate[1] === '/' || $candidate[1] === '\\'))) {
        return $fallback;
    }
    if (strpos($candidate, '\\') !== false || strpos($candidate, '://') !== false) {
        return $fallback;
    }
    return $candidate;
}

/**
 * True when a focused role may land on the page it asked for after signing in
 * (a shared route_summary link, a baker's counter orders). Anything the role
 * cannot open, the bare site root, and sign-in pages fall back to its home.
 */
function bakery_login_next_allowed_for_role(string $dest, string $role): bool
{
    if ($role === '') {
        return false;
    }
    $path = parse_url($dest, PHP_URL_PATH);
    $script = basename(is_string($path) ? $path : '');
    if ($script === '' || substr($script, -4) !== '.php'
        || in_array($script, ['index.php', 'login.php', 'logout.php'], true)
        || in_array($script, bakery_diagnostic_scripts(), true)
    ) {
        return false;
    }
    if ($role === 'sales' && !in_array($script, bakery_sales_page_scripts(), true)) {
        return false;
    }
    return in_array($role, bakery_navigation_roles_for_script($script), true);
}

$error = '';
$nextInput = $_GET['next'] ?? (BASE_URL . 'index.php');
$next = bakery_login_safe_next(is_string($nextInput) ? $nextInput : '', BASE_URL . 'index.php');
if (function_exists('bakery_served_at_app_root') && bakery_served_at_app_root() && strpos($next, '/bakery/') === 0) {
    $next = substr($next, 7) ?: '/';
}

$postedCode = $_POST['code'] ?? '';
$code = is_string($postedCode) ? $postedCode : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!bakery_verify_csrf()) {
        $error = bakery_t('common.error_csrf');
    } else {
        try {
            $db = check_mysql_connection();
            if (bakery_login($db, $code)) {
                $destInput = $_POST['next'] ?? $next;
                $dest = bakery_login_safe_next(is_string($destInput) ? $destInput : '', BASE_URL . 'index.php');
                $wantsDefaultHome = $dest === BASE_URL . 'index.php';
                if (function_exists('bakery_served_at_app_root') && bakery_served_at_app_root() && strpos($dest, '/bakery/') === 0) {
                    $dest = substr($dest, 7) ?: '/';
                }
                // Focused workspaces land on their dedicated home, not the ops
                // dashboard, unless they asked for a page their role may open.
                $user = bakery_current_user();
                $role = (string)($user['role_slug'] ?? '');
                if ($user && bakery_role_uses_dedicated_home($role)
                    && ($wantsDefaultHome || !bakery_login_next_allowed_for_role($dest, $role))
                ) {
                    $dest = BASE_URL . bakery_staff_login_home($db, $user);
                } elseif ($user && $role === 'administrator' && $wantsDefaultHome && function_exists('bakery_admin_workspace_mode_home')) {
                    // No page asked for: Full Admin's home, which is the Planning
                    // Console on a computer and the Operations Dashboard on a phone.
                    $dest = BASE_URL . bakery_admin_workspace_mode_home(bakery_admin_workspace_mode());
                }
                $sandboxHome = function_exists('bakery_sandbox_home_for_user') ? bakery_sandbox_home_for_user($user) : null;
                if ($sandboxHome !== null) {
                    $dest = BASE_URL . $sandboxHome;
                }
                header('Location: ' . $dest);
                exit;
            }
            bakery_login_audit_record_failure($db, 'staff', 'Staff login', $code);
            $pressure = bakery_login_failure_pressure($db, 'staff');
            if (!empty($pressure['locked'])) {
                $error = bakery_t('login.lockout', ['minutes' => (int)$pressure['window_minutes']]);
            } else {
                $error = bakery_t('login.error_wrong');
                if ((int)$pressure['failures'] >= 3) {
                    $error .= ' ' . bakery_t('login.lockout_warning', [
                        'failures' => (int)$pressure['failures'],
                        'limit' => (int)$pressure['limit'],
                        'minutes' => (int)$pressure['window_minutes'],
                    ]);
                }
            }
            // Slow down brute force slightly
            usleep(300000);
        } catch (Exception $e) {
            $error = bakery_t('login.error_unavailable');
            error_log('Login error: ' . $e->getMessage());
        }
    }
}

$page_title = bakery_t('login.title');
$currentLocale = bakery_locale();
$loginUi = [];
foreach (['product', 'show', 'hide', 'show_label', 'hide_label', 'sign_in'] as $loginUiKey) {
    $loginUi[$loginUiKey] = bakery_t('login.' . $loginUiKey);
}
$codeDescribedBy = $error !== '' ? ' aria-invalid="true" aria-describedby="login-error"' : '';
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($currentLocale, ENT_QUOTES, 'UTF-8'); ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo htmlspecialchars($loginUi['product'] . ': ' . $page_title, ENT_QUOTES, 'UTF-8'); ?></title>
  <?php require __DIR__ . '/includes/client_refresh.php'; ?>
  <?php require_once __DIR__ . '/includes/google_analytics.php'; ?>
  <link rel="stylesheet" href="<?php echo bakery_asset_href('css/tokens.css'); ?>">
  <link rel="stylesheet" href="<?php echo bakery_asset_href('css/login.css'); ?>">
</head>
<body class="login-body">
<?php if (defined('IS_STAGING') && IS_STAGING): ?>
  <div class="local-env-banner staging-env-banner" role="alert">
    <?php // Signed-out visitors see Staging and its database name (the deploy smoke
          // check reads it), never the database host. ?>
    <?php echo htmlspecialchars(bakery_t('env.staging_db', ['db' => defined('DB_NAME') ? DB_NAME : 'unknown'])); ?>
  </div>
<?php endif; ?>
  <main class="login-shell">
    <header class="login-brand">
      <div class="login-brand__logos">
        <img class="login-brand__partner" src="<?php echo bakery_asset_href('assets/logos/la-victoria-336.png'); ?>" alt="La Victoria San Francisco" width="336" height="131" fetchpriority="high" decoding="async">
        <img class="login-brand__mark" src="<?php echo bakery_asset_href('assets/logos/sour-flour-mark-324.png'); ?>" alt="Sour Flour" width="324" height="224" decoding="async">
      </div>
      <h1 class="login-brand__name"><?php echo htmlspecialchars($loginUi['product'], ENT_QUOTES, 'UTF-8'); ?></h1>
    </header>
    <div class="login-card">
      <?php if ($error !== ''): ?>
        <p class="login-error" id="login-error" role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p>
      <?php endif; ?>
      <form method="post" action="">
        <?php echo bakery_csrf_field(); ?>
        <input type="hidden" name="next" value="<?php echo htmlspecialchars($next, ENT_QUOTES, 'UTF-8'); ?>">
        <div class="login-field">
          <label for="code"><?php bakery_te('login.label'); ?></label>
          <div class="login-control">
            <input class="login-code" type="password" id="code" name="code" required
                   inputmode="numeric" pattern="[0-9]{4}" maxlength="4" minlength="4"
                   autocomplete="current-password" autocapitalize="off" autocorrect="off" spellcheck="false"
                   enterkeyhint="done"<?php echo $codeDescribedBy; ?>
                   value="<?php echo htmlspecialchars($code, ENT_QUOTES, 'UTF-8'); ?>">
            <button type="button" class="login-reveal" id="login-reveal" aria-controls="code" aria-pressed="false"
                    aria-label="<?php echo htmlspecialchars($loginUi['show_label'], ENT_QUOTES, 'UTF-8'); ?>"
                    data-show-label="<?php echo htmlspecialchars($loginUi['show_label'], ENT_QUOTES, 'UTF-8'); ?>"
                    data-hide-label="<?php echo htmlspecialchars($loginUi['hide_label'], ENT_QUOTES, 'UTF-8'); ?>"
                    data-show-text="<?php echo htmlspecialchars($loginUi['show'], ENT_QUOTES, 'UTF-8'); ?>"
                    data-hide-text="<?php echo htmlspecialchars($loginUi['hide'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($loginUi['show'], ENT_QUOTES, 'UTF-8'); ?></button>
          </div>
        </div>
        <button type="submit" class="login-submit"><?php echo htmlspecialchars($loginUi['sign_in'], ENT_QUOTES, 'UTF-8'); ?></button>
      </form>
      <div class="login-lang"><?php $langSwitchVariant = 'inline'; require __DIR__ . '/includes/language_switch.php'; ?></div>
      <p class="login-portal"><a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>customer_login.php"><?php bakery_te('login.customer_portal_link'); ?></a></p>
    </div>
  </main>
  <script>
    (function () {
      var input = document.getElementById('code');
      var reveal = document.getElementById('login-reveal');
      var form = input ? input.form : null;
      if (!input || !form) return;

      if (reveal) {
        reveal.addEventListener('click', function () {
          var show = input.type === 'password';
          var value = input.value;
          input.type = show ? 'text' : 'password';
          if (input.value !== value) {
            input.value = value;
          }
          reveal.setAttribute('aria-pressed', show ? 'true' : 'false');
          reveal.setAttribute('aria-label', show ? reveal.getAttribute('data-hide-label') : reveal.getAttribute('data-show-label'));
          reveal.textContent = show ? reveal.getAttribute('data-hide-text') : reveal.getAttribute('data-show-text');
          try {
            input.focus({ preventScroll: true });
          } catch (focusError) {
            input.focus();
          }
        });
      }

      try {
        input.focus({ preventScroll: true });
      } catch (focusError) {
        input.focus();
      }

      var posted = false;
      form.addEventListener('submit', function (event) {
        if (posted) {
          event.preventDefault();
          return;
        }
        posted = true;
      });
      input.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && posted) {
          event.preventDefault();
        }
      });
      input.addEventListener('input', function () {
        this.value = this.value.replace(/\D/g, '').slice(0, 4);
        if (this.value.length === 4 && !posted && form.checkValidity()) {
          if (form.requestSubmit) {
            form.requestSubmit();
          } else {
            posted = true;
            form.submit();
          }
        }
      });
    })();
  </script>
</body>
</html>
