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
$guardPassed = false;
$result = null;
try {
    $db = check_mysql_connection();
    $GLOBALS['db'] = $db;
    bakery_demand_scheduler_assert_cli($db, $force);
    $guardPassed = true;
    $result = bakery_demand_overnight_run($db, bakery_cron_now(), [
        'source' => 'cron',
    ]);
} catch (Throwable $e) {
    $exitCode = 1;
    if (!bakery_demand_overnight_failure_recorded()) {
        try {
            bakery_cron_record_run($db instanceof PDO ? $db : null, 'demand_scheduler', 'failed', [
                'error' => substr($e->getMessage(), 0, 200),
            ]);
        } catch (Throwable $inner) {
            fwrite(STDERR, 'failed stamp: ' . $inner->getMessage() . "\n");
        }
    }
    fwrite(STDERR, $e->getMessage() . "\n");
    $result = bakery_demand_overnight_blank(
        bakery_demand_self_heal_sell_day(bakery_cron_now()),
        'cron',
        []
    );
    // refused: connected, but the database guard said no. failed: anything else.
    $result['ok'] = false;
    $result['reason'] = ($db instanceof PDO && !$guardPassed) ? 'refused' : 'failed';
}

// Stale punches close after the build, and only on a run that built. A time
// clock error is logged and does not undo or block the orders. A locked or
// already-built run does not close punches again.
if ($db instanceof PDO && !empty($result['ran'])) {
    try {
        $clockClose = bakery_time_clock_autoclose_stale($db, null, $backfill);
        $result['time_clock_closed'] = count($clockClose['closed']);
        $result['time_clock_reported'] = count($clockClose['reported']);
    } catch (Throwable $e) {
        error_log('demand scheduler time clock: ' . $e->getMessage());
        fwrite(STDERR, 'time clock: ' . $e->getMessage() . "\n");
    }
}

$dbName = '';
if ($db instanceof PDO) {
    try {
        $dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    } catch (Throwable $e) {
        $dbName = '';
    }
}
// One result line on every path, so grep "^sell_day=" shows a bad night too.
if ($json) {
    echo json_encode($result + ['db' => $dbName], JSON_UNESCAPED_SLASHES) . "\n";
} else {
    echo bakery_demand_overnight_log_line($result, $dbName);
}
exit($exitCode);
