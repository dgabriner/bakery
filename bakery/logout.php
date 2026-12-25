<?php
/**
 * Logout — destroys session and returns to login.
 *
 * Only a POST with a valid CSRF token logs out. A plain GET (an old bookmark,
 * a link prefetch, or another site's link) shows a one-button confirm page
 * instead, so nobody can be logged out by a link they did not mean to tap.
 */
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!bakery_verify_csrf()) {
        http_response_code(403);
        echo "Invalid CSRF token";
        exit;
    }
} elseif (!empty($_SESSION['user_id'])) {
    $logoutUser = bakery_current_user();
    $logoutHome = BASE_URL . bakery_role_home((string)($logoutUser['role_slug'] ?? ''));
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=UTF-8');
    $h = static function (string $s): string {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    };
    ?><!DOCTYPE html>
<html lang="<?php echo $h(bakery_locale()); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo $h(bakery_t('logout.confirm_title')); ?></title>
<style>
body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f6f1e7;color:#2b2118;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px;box-sizing:border-box}
main{background:#fff;border-radius:14px;padding:24px 20px;max-width:360px;width:100%;box-shadow:0 2px 10px rgba(0,0,0,.08);text-align:center}
h1{font-size:1.35rem;margin:0 0 8px}
p{margin:0 0 20px;line-height:1.4}
button,a.stay{display:block;width:100%;box-sizing:border-box;min-height:48px;border-radius:10px;font-size:1.05rem;font-weight:600;padding:12px;margin:0 0 12px}
button{background:#8a2d1f;color:#fff;border:0}
a.stay{color:#2b2118;border:2px solid #d8cbb3;text-decoration:none;margin:0}
</style>
</head>
<body>
<main>
  <h1><?php echo $h(bakery_t('logout.confirm_title')); ?></h1>
  <p><?php echo $h(bakery_t('logout.confirm_lead')); ?></p>
  <form method="post" action="<?php echo $h(BASE_URL . 'logout.php'); ?>">
    <?php echo bakery_csrf_field(); ?>
    <button type="submit"><?php echo $h(bakery_t('common.log_out')); ?></button>
  </form>
  <a class="stay" href="<?php echo $h($logoutHome); ?>"><?php echo $h(bakery_t('logout.stay')); ?></a>
</main>
</body>
</html>
<?php
    exit;
}

bakery_logout();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Location: ' . BASE_URL . 'login.php');
exit;
