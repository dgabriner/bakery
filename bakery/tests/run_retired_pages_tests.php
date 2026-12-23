<?php
/**
 * Retired screens stay tiny redirects into the screen that owns the job.
 *
 * Deploys never delete files on a host, so a retired page must overwrite its
 * old code with a redirect instead of disappearing. Live menus and links must
 * not send anyone into a retired page.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $msg . "\n";
    $ok ? $pass++ : $fail++;
};

$retired = [
    'orders.php' => 'daily_orders.php',
    'bread_distribution.php' => 'product_distribution.php',
    'standing_orders.php' => 'standing_orders_manager.php',
    'products_new.php' => 'products.php',
    'driver_overview.php' => 'standing_routes.php',
    'driver_list.php' => 'driver.php',
    'daily_route.php' => 'driver_assignment.php',
];

foreach ($retired as $page => $target) {
    $src = (string)@file_get_contents($root . '/' . $page);
    $assert($src !== '', "$page still exists for old bookmarks");
    $assert(substr_count($src, "\n") < 40, "$page is a short redirect, not a screen");
    $assert(strpos($src, "'" . $target . "'") !== false && strpos($src, 'Location:') !== false, "$page redirects to $target");
    $assert(strpos($src, 'includes/database.php') === false && stripos($src, 'SELECT ') === false, "$page touches no data");
    $assert(strpos($src, '$_GET[$key]') === false || strpos($src, 'http_build_query') !== false, "$page passes parameters through http_build_query");
}

// Live navigation and in-app links never point at a retired page.
$liveSources = [
    'includes/nav.php',
    'includes/dashboard_command_center.php',
    'includes/production_manager_dashboard.php',
    'includes/daily_brief.php',
    'daily_brief.php',
    'manager.php',
    'customer_record.php',
    'planning_console.php',
    'includes/planning_console.php',
];
foreach (glob($root . '/includes/planning_console_*.php') ?: [] as $partPath) {
    $liveSources[] = 'includes/' . basename($partPath);
}
foreach ($liveSources as $file) {
    $src = (string)@file_get_contents($root . '/' . $file);
    foreach (array_keys($retired) as $page) {
        $pattern = '/(?<![A-Za-z_])' . preg_quote($page, '/') . '/';
        $assert(!preg_match($pattern, $src), "$file does not link to retired $page");
    }
}

define('ACCESS_ALLOWED', true);
require_once $root . '/includes/navigation_catalog.php';
if (function_exists('bakery_navigation_catalog')) {
    $hrefs = [];
    foreach (bakery_navigation_catalog() as $section) {
        foreach (($section['items'] ?? []) as $item) {
            $hrefs[] = strtok((string)($item['href'] ?? ''), '?');
        }
    }
    foreach (array_keys($retired) as $page) {
        $assert(!in_array($page, $hrefs, true), "menu catalog does not list retired $page");
    }
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
