<?php
/**
 * Who used which screen, how fast it was, on what phone, and how they used it:
 * a read-only summary of request_log (schema 120) and of the screen-use tables
 * ui_page_views / ui_events (schema 139).
 *
 *   php scripts/usage_report.php              last 30 days, people only
 *   php scripts/usage_report.php --days=14
 *   php scripts/usage_report.php --screens    only screen use (taps, time, friction)
 *   php scripts/usage_report.php --screens --user=5 --page=driver
 *   php scripts/usage_report.php --screens --role=baker
 *   php scripts/usage_report.php --all        include bots and signed-out visits
 *   php scripts/usage_report.php --json
 *
 * It reads whatever database includes/config.php points at (on the laptop,
 * the bakerysf_local mirror) and runs SELECT queries only.
 */
define('ACCESS_ALLOWED', true);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
chdir($root);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/request_log_report.php';
require_once $root . '/includes/ui_activity_report.php';
if (is_readable($root . '/includes/login_history_insights.php')) {
    require_once $root . '/includes/login_history_insights.php';
}

$days = 30;
$userId = 0;
$role = '';
$page = '';
foreach ($argv as $arg) {
    if (preg_match('/^--days=(\d{1,3})$/', $arg, $m)) {
        $days = (int)$m[1];
    } elseif (preg_match('/^--user=(\d{1,9})$/', $arg, $m)) {
        $userId = (int)$m[1];
    } elseif (preg_match('/^--role=([a-z_]{1,24})$/', $arg, $m)) {
        $role = $m[1];
    } elseif (preg_match('/^--page=([a-z0-9_\/.-]{1,80})$/', $arg, $m)) {
        $page = $m[1];
    }
}
$json = in_array('--json', $argv, true);
$peopleOnly = !in_array('--all', $argv, true);
$screensOnly = in_array('--screens', $argv, true);

try {
    $db = check_mysql_connection();
    $out = [];
    if (!$screensOnly) {
        if (!table_exists($db, 'request_log')) {
            fwrite(STDERR, "request_log does not exist in this database yet (schema 120 not applied).\n");
        } else {
            $out['requests'] = bakery_request_log_summary($db, $days, $peopleOnly);
        }
    }
    $out['screens'] = bakery_ui_report($db, [
        'from' => date('Y-m-d', strtotime('-' . max(0, $days - 1) . ' days')),
        'until' => date('Y-m-d'),
        'user_id' => $userId,
        'role' => $role,
        'page' => $page,
        'people_only' => $peopleOnly,
    ], 40);
} catch (Throwable $e) {
    fwrite(STDERR, 'Usage report failed: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($json) {
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}
if (isset($out['requests'])) {
    echo bakery_request_log_summary_text($out['requests']);
    echo "\n";
}
echo bakery_ui_report_text($out['screens']);
