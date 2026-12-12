<?php
/**
 * DreamHost cron: keep dated orders materialized from standing orders.
 *
 * Unforced runs are production (bakerysf) or DreamHost staging.
 * Local one-shot: php scripts/demand_scheduler.php --force
 *
 * DreamHost (daily, early morning):
 *   /usr/local/bin/php /home/YOUR_USER/bakery.sourflour.org/bake/scripts/demand_scheduler.php
 *
 * Safe to run twice. The lock is shared with the page self-heal. A second
 * run on the same Pacific sell day logs one line and does not build again.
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
require_once $root . '/includes/daily_order_generation.php';
require_once $root . '/includes/operational_timeline.php';
require_once $root . '/includes/cron_run.php';
require_once $root . '/includes/pan_carry.php';
require_once $root . '/includes/time_clock.php';

$force = in_array('--force', $argv, true);
$json = in_array('--json', $argv, true);
$backfill = in_array('--backfill', $argv, true);

$db = null;
$exitCode = 0;
try {
    $db = check_mysql_connection();
    $GLOBALS['db'] = $db;
    bakery_demand_scheduler_assert_cli($db, $force);
    $clockClose = bakery_time_clock_autoclose_stale($db, null, $backfill);
    $result = bakery_demand_overnight_run($db, bakery_cron_now(), [
        'source' => 'cron',
        'time_clock_closed' => count($clockClose['closed']),
        'time_clock_reported' => count($clockClose['reported']),
        'time_clock_backfill' => $backfill,
    ]);
    $dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    if ($json) {
        echo json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        echo bakery_demand_overnight_log_line($result, $dbName);
    }
} catch (Throwable $e) {
    $exitCode = 1;
    if (!bakery_demand_overnight_failure_recorded()) {
        $meta = ['error' => substr($e->getMessage(), 0, 200)];
        if ($db instanceof PDO) {
            bakery_cron_record_run($db, 'demand_scheduler', 'failed', $meta);
        } else {
            bakery_cron_record_run(null, 'demand_scheduler', 'failed', $meta);
        }
    }
    fwrite(STDERR, $e->getMessage() . "\n");
}
exit($exitCode);
