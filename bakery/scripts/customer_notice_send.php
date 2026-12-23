<?php
/**
 * DreamHost cron: send one daily digest email per customer for queued notices.
 *
 * Dry-run by default. Pass --send to deliver. Pass --prune to delete notices
 * older than 180 days. Queued notices older than 48 hours are expired, never sent.
 *
 * Local one-shot:
 *   DB_NAME=bakerysf_test USE_PROD_DB=false php scripts/customer_notice_send.php --force
 *   DB_NAME=bakerysf_test USE_PROD_DB=false php scripts/customer_notice_send.php --force --send --json
 *
 * This line is NOT installed on DreamHost until the owner adds it.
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
require_once $root . '/includes/customer_notifications.php';
require_once $root . '/includes/cron_run.php';

$force = in_array('--force', $argv, true);
$json = in_array('--json', $argv, true);
$send = in_array('--send', $argv, true);
$prune = in_array('--prune', $argv, true);

try {
    $db = check_mysql_connection();
    $GLOBALS['db'] = $db;
    bakery_demand_scheduler_assert_cli($db, $force);

    $result = bakery_customer_notice_send_run($db, [
        'send' => $send,
        'prune' => $prune,
    ]);
    $result['db'] = (string)$db->query('SELECT DATABASE()')->fetchColumn();

    bakery_cron_record_run($db, 'customer_notice_send', 'ok', [
        'dry_run' => !empty($result['dry_run']),
        'expired' => (int)$result['expired'],
        'pruned' => (int)$result['pruned'],
        'digests' => (int)$result['digests'],
        'failed' => (int)$result['failed'],
        'notices' => (int)$result['notices'],
    ]);

    if ($json) {
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    } else {
        echo sprintf(
            "customer notices dry_run=%s notices=%d customers=%d digests=%d expired=%d pruned=%d failed=%d skipped=%d db=%s\n",
            !empty($result['dry_run']) ? '1' : '0',
            (int)$result['notices'],
            (int)$result['customers'],
            (int)$result['digests'],
            (int)$result['expired'],
            (int)$result['pruned'],
            (int)$result['failed'],
            (int)$result['skipped'],
            $result['db']
        );
        if (empty($result['ready']['ready'])) {
            echo 'email: ' . (string)($result['ready']['reason'] ?? 'not ready') . "\n";
        }
    }
    exit(((int)$result['failed'] > 0 && $send) ? 1 : 0);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && function_exists('bakery_cron_record_run')) {
        bakery_cron_record_run($db, 'customer_notice_send', 'failed', [
            'error' => substr($e->getMessage(), 0, 200),
        ]);
    }
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
