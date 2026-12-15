<?php
/**
 * DreamHost cron: refresh the Delivery Manager's route suggestions overnight.
 *
 * Recomputes every suggestion from the last 8 weeks of routes (includes/delivery_manager.php)
 * and writes only the suggestion ledger (delivery_route_suggestions) plus one
 * delivery_route_refreshes row. It never changes a route: a manager applies a
 * suggestion on delivery_manager.php. A dismissed suggestion stays quiet, a snoozed
 * one comes back after its date, and one that no longer applies is marked expired.
 *
 * Unforced runs are production (bakerysf) or DreamHost staging.
 * Local one-shot: php scripts/delivery_manager_suggestions.php --force --json
 *
 * DreamHost (nightly, after the demand scheduler):
 *   15 3 * * * /usr/local/bin/php /home/YOUR_USER/bakery.sourflour.org/bake/scripts/delivery_manager_suggestions.php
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
require_once $root . '/includes/delivery_manager.php';
require_once $root . '/includes/cron_run.php';

$force = in_array('--force', $argv, true);
$json = in_array('--json', $argv, true);

try {
    $db = check_mysql_connection();
    $GLOBALS['db'] = $db;
    bakery_demand_scheduler_assert_cli($db, $force);
    $today = bakery_cron_now()->format('Y-m-d');
    $ready = bakery_dm_ready($db);
    if (!$ready['suggestions']) {
        $result = ['status' => 'unavailable', 'reason' => 'migration 126_delivery_manager_routes is not applied'];
        bakery_cron_record_run($db, 'delivery_manager_suggestions', 'skipped', $result);
        echo $json ? json_encode($result) . "\n" : "Skipped: suggestion tables are not installed.\n";
        exit(0);
    }
    // The nightly run has time; give each route a longer search than a page view.
    $data = bakery_dm_load_data($db, $today);
    $data['budget'] = 60.0;
    $data['route_budget'] = 2.0;
    $refresh = bakery_dm_suggestions_refresh($db, $today, 'cron', $data);
    $result = [
        'status' => 'ok',
        'date' => $today,
        'open' => (int)$refresh['open'],
        'new' => (int)$refresh['new'],
        'expired' => (int)$refresh['expired'],
    ];
    bakery_cron_record_run($db, 'delivery_manager_suggestions', 'ok', $result);
    if ($json) {
        echo json_encode($result) . "\n";
    } else {
        echo 'Route suggestions refreshed for ' . $today . ': ' . $result['open'] . ' open, '
            . $result['new'] . ' new, ' . $result['expired'] . " expired.\n";
    }
    exit(0);
} catch (Throwable $e) {
    error_log('delivery_manager_suggestions: ' . $e->getMessage());
    if (isset($db) && $db instanceof PDO) {
        bakery_cron_record_run($db, 'delivery_manager_suggestions', 'error', ['error' => substr($e->getMessage(), 0, 300)]);
    }
    fwrite(STDERR, 'delivery_manager_suggestions failed: ' . $e->getMessage() . "\n");
    exit(1);
}
