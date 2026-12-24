<?php
/**
 * Prune old log rows and close stale sign-in sessions.
 *
 * Dry-run by default. Pass --apply to delete and to close sessions.
 * Deletes in batches of 2,000 by the indexed time column, oldest first.
 *
 * Local: DB_NAME=bakerysf_test USE_PROD_DB=false php scripts/log_retention.php
 * Apply:  php scripts/log_retention.php --apply
 *
 * DreamHost:
 *   /usr/local/bin/php /home/dh_dp755h/bakery.sourflour.org/bake/scripts/log_retention.php --apply
 */
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

const BAKERY_LOG_RETENTION_BATCH = 2000;
const BAKERY_LOG_RETENTION_CLIENT_ERRORS_DAYS = 180;
const BAKERY_LOG_RETENTION_LOGIN_AUDIT_ACTIVITY_DAYS = 400;
const BAKERY_LOG_RETENTION_LOGIN_AUDIT_DAYS = 400;
/** Screen use: ui_page_views and ui_events (schema 139). */
const BAKERY_LOG_RETENTION_UI_ACTIVITY_DAYS = 180;
/** 0 = off until the owner decides. */
const BAKERY_LOG_RETENTION_FIELD_AUDIT_DAYS = 0;
/** 0 = off until the owner decides. */
const BAKERY_LOG_RETENTION_OPERATIONAL_EVENTS_DAYS = 0;
const BAKERY_LOG_RETENTION_STALE_SESSION_DAYS = 1;

$root = dirname(__DIR__);
chdir($root);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/login_audit.php';

$apply = in_array('--apply', isset($argv) && is_array($argv) ? $argv : [], true);
$json = in_array('--json', isset($argv) && is_array($argv) ? $argv : [], true);

/**
 * @return array{table:string,days:int,column:string,matched:int,deleted:int,skipped:bool,reason:string}
 */
function bakery_log_retention_table(PDO $db, string $table, string $column, int $days, bool $apply): array
{
    $out = [
        'table' => $table,
        'days' => $days,
        'column' => $column,
        'matched' => 0,
        'deleted' => 0,
        'skipped' => false,
        'reason' => '',
    ];
    if ($days <= 0) {
        $out['skipped'] = true;
        $out['reason'] = 'off';
        return $out;
    }
    if ($days < 30) {
        $out['skipped'] = true;
        $out['reason'] = 'too_low';
        return $out;
    }
    if (!function_exists('table_exists') || !table_exists($db, $table)) {
        $out['skipped'] = true;
        $out['reason'] = 'missing';
        return $out;
    }
    $count = $db->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` < DATE_SUB(NOW(), INTERVAL ? DAY)");
    $count->execute([$days]);
    $out['matched'] = (int)$count->fetchColumn();
    if (!$apply || $out['matched'] === 0) {
        return $out;
    }
    $deleted = 0;
    $sql = "DELETE FROM `{$table}` WHERE `{$column}` < DATE_SUB(NOW(), INTERVAL ? DAY) ORDER BY `{$column}` ASC, id ASC LIMIT " . (int)BAKERY_LOG_RETENTION_BATCH;
    $stmt = $db->prepare($sql);
    do {
        $stmt->execute([$days]);
        $n = $stmt->rowCount();
        $deleted += $n;
    } while ($n >= BAKERY_LOG_RETENTION_BATCH);
    $out['deleted'] = $deleted;
    return $out;
}

if (defined('BAKERY_LOG_RETENTION_NO_RUN') && BAKERY_LOG_RETENTION_NO_RUN) {
    return;
}

try {
    $db = check_mysql_connection();
    $GLOBALS['db'] = $db;
    $dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    if ($dbName === 'bakerysf_local') {
        fwrite(STDERR, "Refusing bakerysf_local\n");
        exit(1);
    }

    $staleMatched = 0;
    $staleClosed = 0;
    if (function_exists('table_exists') && table_exists($db, 'login_audit')) {
        $staleStmt = $db->prepare(
            'SELECT COUNT(*) FROM login_audit
             WHERE outcome = \'success\'
               AND logout_at IS NULL
               AND COALESCE(last_seen_at, login_at) < DATE_SUB(NOW(), INTERVAL ? DAY)'
        );
        $staleStmt->execute([BAKERY_LOG_RETENTION_STALE_SESSION_DAYS]);
        $staleMatched = (int)$staleStmt->fetchColumn();
        if ($apply && $staleMatched > 0) {
            $staleClosed = bakery_login_audit_close_stale($db, BAKERY_LOG_RETENTION_STALE_SESSION_DAYS);
        }
    }

    // Activity before login_audit: login_audit_activity has a foreign key to login_audit.
    $tables = [
        bakery_log_retention_table($db, 'client_errors', 'created_at', BAKERY_LOG_RETENTION_CLIENT_ERRORS_DAYS, $apply),
        bakery_log_retention_table($db, 'ui_events', 'occurred_at', BAKERY_LOG_RETENTION_UI_ACTIVITY_DAYS, $apply),
        bakery_log_retention_table($db, 'ui_page_views', 'opened_at', BAKERY_LOG_RETENTION_UI_ACTIVITY_DAYS, $apply),
        bakery_log_retention_table($db, 'login_audit_activity', 'occurred_at', BAKERY_LOG_RETENTION_LOGIN_AUDIT_ACTIVITY_DAYS, $apply),
        bakery_log_retention_table($db, 'login_audit', 'login_at', BAKERY_LOG_RETENTION_LOGIN_AUDIT_DAYS, $apply),
        bakery_log_retention_table($db, 'field_audit', 'created_at', BAKERY_LOG_RETENTION_FIELD_AUDIT_DAYS, $apply),
        bakery_log_retention_table($db, 'operational_events', 'occurred_at', BAKERY_LOG_RETENTION_OPERATIONAL_EVENTS_DAYS, $apply),
    ];

    $report = [
        'mode' => $apply ? 'apply' : 'dry-run',
        'database' => $dbName,
        'batch' => BAKERY_LOG_RETENTION_BATCH,
        'stale_sessions' => [
            'matched' => $staleMatched,
            'closed' => $staleClosed,
            'days' => BAKERY_LOG_RETENTION_STALE_SESSION_DAYS,
        ],
        'tables' => $tables,
    ];

    if ($json) {
        echo json_encode($report, JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }

    echo ($apply ? 'APPLY' : 'DRY-RUN') . " database={$dbName} batch=" . BAKERY_LOG_RETENTION_BATCH . "\n";
    echo 'stale_sessions matched=' . $staleMatched . ' closed=' . $staleClosed . "\n";
    foreach ($tables as $row) {
        if (!empty($row['skipped'])) {
            echo $row['table'] . ' skipped=' . $row['reason'] . "\n";
            continue;
        }
        echo $row['table'] . ' days=' . $row['days'] . ' matched=' . $row['matched'] . ' deleted=' . $row['deleted'] . "\n";
    }
    exit(0);
} catch (Throwable $e) {
    $sqlState = ($e instanceof PDOException && isset($e->errorInfo[0])) ? (string)$e->errorInfo[0] : '';
    fwrite(STDERR, get_class($e) . ($sqlState !== '' ? ' SQLSTATE ' . $sqlState : '') . ' ' . $e->getMessage() . "\n");
    exit(1);
}
