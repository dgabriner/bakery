<?php
/**
 * Who used which screen, how fast it was, and on what phone: a read-only
 * summary of request_log (schema 120).
 *
 *   php scripts/usage_report.php              last 30 days, people only
 *   php scripts/usage_report.php --days=7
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

$days = 30;
foreach ($argv as $arg) {
    if (preg_match('/^--days=(\d{1,3})$/', $arg, $m)) {
        $days = (int)$m[1];
    }
}
$json = in_array('--json', $argv, true);
$peopleOnly = !in_array('--all', $argv, true);

try {
    $db = check_mysql_connection();
    if (!table_exists($db, 'request_log')) {
        fwrite(STDERR, "request_log does not exist in this database yet (schema 120 not applied).\n");
        exit(2);
    }
    $summary = bakery_request_log_summary($db, $days, $peopleOnly);
} catch (Throwable $e) {
    fwrite(STDERR, 'Usage report failed: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($json) {
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    echo bakery_request_log_summary_text($summary);
}
