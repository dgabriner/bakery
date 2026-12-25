<?php
/**
 * Planning Console: one read-only week board of customers by zone and driver,
 * standing and dated orders, past deliveries and the week ahead.
 *
 * GET only. part=drawer and part=carry answer JSON. The page never calls a
 * writer: in-page changes post from includes/planning_console.js to the
 * existing endpoints (daily_orders_api.php, standing_orders_manager_api.php
 * save_order, standing_routes.php save_route). See docs/PLANNING_CONSOLE.md.
 */
define('ACCESS_ALLOWED', true);
require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/planning_console.php';

$user = bakery_current_user();
if ($user && bakery_is_driver_route_role($user['role_slug'] ?? '')) {
    header('Location: ' . BASE_URL . 'driver.php');
    exit;
}
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

// GET hygiene (manager.php pattern): token first, then release the session lock for a long read.
bakery_csrf_token();
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
if (function_exists('bakery_demand_review_memo_enable')) {
    bakery_demand_review_memo_enable();
}
if (function_exists('bakery_daily_run_memo_enable')) {
    bakery_daily_run_memo_enable();
}

/**
 * Delivery and Production modes refuse some pages. Links to them show as
 * plain text so a tap does not bounce to the mode home. Full Admin and
 * non-admins are unchanged.
 */
$pcModeLinks = static function (string $html): string {
    if (!function_exists('bakery_admin_workspace_mode_allows_href') || !function_exists('bakery_admin_workspace_mode')
        || bakery_admin_workspace_mode() === 'full') {
        return $html;
    }
    $out = preg_replace_callback('~<a\b([^>]*)>(.*?)</a>~s', static function (array $m): string {
        if (!preg_match('~\bhref\s*=\s*"([^"]*)"~i', $m[1], $hm)) {
            return $m[0];
        }
        if (bakery_admin_workspace_mode_allows_href(html_entity_decode($hm[1], ENT_QUOTES, 'UTF-8'))) {
            return $m[0];
        }
        return '<span class="pc-link-off">' . $m[2] . '</span>';
    }, $html);
    if (!is_string($out)) {
        return $html;
    }
    // A link list item or links line holding only a refused link is dropped.
    $dropped = preg_replace(
        ['~<li>\s*<span class="pc-link-off">[^<]*</span>\s*</li>~', '~<p class="pc-links">\s*<span class="pc-link-off">[^<]*</span>\s*</p>~'],
        ['', ''],
        $out
    );
    return is_string($dropped) ? $dropped : $out;
};

$today = date('Y-m-d');
$req = bakery_planning_parse_request($_GET, $today);
bakery_planning_link_context(['lens' => $req['lens'], 'date' => $req['date']]);

// JSON fragments: part=drawer (customer_id + on) and part=carry (date = today).
if ($req['part'] !== '') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $out = $req['part'] === 'drawer'
            ? bakery_planning_drawer_response($db, $req, $today)
            : bakery_planning_carry_response($db, $req, $today);
    } catch (Throwable $e) {
        error_log('planning console ' . $req['part'] . ': ' . $e->getMessage());
        $out = ['status' => 500, 'body' => ['ok' => false, 'error' => bakery_error_message_for_user($e)]];
    }
    if (isset($out['body']['html']) && is_string($out['body']['html'])) {
        $out['body']['html'] = $pcModeLinks($out['body']['html']);
    }
    http_response_code($out['status']);
    echo json_encode($out['body']);
    exit;
}

$model = null;
$drawer = null;
$pageError = '';
try {
    $model = bakery_planning_build($db, $req, $today);
    if ($req['customer_id'] > 0 && $req['on'] !== '') {
        $drawer = bakery_planning_drawer($db, $req['customer_id'], $req['on'], $today);
    }
} catch (Throwable $e) {
    error_log('planning console: ' . $e->getMessage());
    $pageError = bakery_error_message_for_user($e);
}
$boot = $model !== null ? bakery_planning_bootstrap($model, $today) : null;

$page_title = bakery_t('page.planning_console');
require_once 'includes/header.php';
require_once 'includes/nav.php';
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/planning_console.css'); ?>">
<?php if ($model === null): ?>
<main class="pc" data-pc-root>
  <h1><?php bakery_te('page.planning_console'); ?></h1>
  <p class="pc-banner" role="alert"><?php echo htmlspecialchars($pageError, ENT_QUOTES, 'UTF-8'); ?></p>
</main>
<?php else: ?>
<?php echo $pcModeLinks(bakery_planning_render_page($model, $drawer, [])); ?>
<script>window.__PLANNING_CONSOLE__ = <?php echo json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
<?php require_once 'includes/ui.php'; echo bakery_ui_script_tag(); ?>
<script src="<?php echo bakery_asset_href('includes/planning_console.js'); ?>" defer></script>
<?php endif; ?>
<?php require_once 'includes/footer.php'; ?>
