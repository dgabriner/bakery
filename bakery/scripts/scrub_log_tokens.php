<?php
/**
 * Redact old survey and QR tokens already stored in log tables.
 *
 * Dry-run by default. Pass --apply to write. Prints counts only, never values.
 * Uses bakery_log_safe_url(), the same redaction new rows already get.
 *
 * Local: DB_NAME=bakerysf_test USE_PROD_DB=false php scripts/scrub_log_tokens.php
 * Apply:  php scripts/scrub_log_tokens.php --apply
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
require_once $root . '/includes/request_log.php';

$apply = in_array('--apply', $argv, true);
$json = in_array('--json', $argv, true);

/**
 * @return array{table:string,column:string,matched:int,updated:int,skipped:bool}
 */
function bakery_scrub_log_column(PDO $db, string $table, string $column, bool $apply): array
{
    $out = [
        'table' => $table,
        'column' => $column,
        'matched' => 0,
        'updated' => 0,
        'skipped' => false,
    ];
    if (!function_exists('table_exists') || !table_exists($db, $table)
        || !function_exists('column_exists') || !column_exists($db, $table, $column)) {
        $out['skipped'] = true;
        return $out;
    }
    $select = $db->query("SELECT id, `{$column}` AS url FROM `{$table}` WHERE `{$column}` LIKE '%?%'");
    $update = $apply ? $db->prepare("UPDATE `{$table}` SET `{$column}` = ? WHERE id = ?") : null;
    while ($row = $select->fetch(PDO::FETCH_ASSOC)) {
        $before = (string)($row['url'] ?? '');
        $after = bakery_log_safe_url($before);
        if ($after === null || $after === $before) {
            continue;
        }
        $out['matched']++;
        if ($apply && $update) {
            $update->execute([$after, (int)$row['id']]);
            $out['updated'] += $update->rowCount();
        }
    }
    return $out;
}

try {
    $db = check_mysql_connection();
    $dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    if ($dbName === 'bakerysf_local') {
        fwrite(STDERR, "Refusing bakerysf_local\n");
        exit(1);
    }

    $targets = [
        ['field_audit', 'request_path'],
        ['survey_interactions', 'request_uri'],
        ['survey_interactions', 'referer'],
        ['login_audit', 'request_uri'],
        ['login_audit', 'referer'],
        ['login_audit_activity', 'page_path'],
        ['client_errors', 'page_href'],
    ];
    $rows = [];
    foreach ($targets as [$table, $column]) {
        $rows[] = bakery_scrub_log_column($db, $table, $column, $apply);
    }
    $matched = 0;
    $updated = 0;
    foreach ($rows as $row) {
        $matched += (int)$row['matched'];
        $updated += (int)$row['updated'];
    }
    $report = [
        'mode' => $apply ? 'apply' : 'dry-run',
        'database' => $dbName,
        'matched' => $matched,
        'updated' => $updated,
        'columns' => $rows,
    ];
    if ($json) {
        echo json_encode($report, JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }
    echo ($apply ? 'APPLY' : 'DRY-RUN') . " database={$dbName} matched={$matched} updated={$updated}\n";
    foreach ($rows as $row) {
        if (!empty($row['skipped'])) {
            echo $row['table'] . '.' . $row['column'] . " skipped\n";
            continue;
        }
        echo $row['table'] . '.' . $row['column'] . ' matched=' . $row['matched'] . ' updated=' . $row['updated'] . "\n";
    }
    exit(0);
} catch (Throwable $e) {
    $sqlState = ($e instanceof PDOException && isset($e->errorInfo[0])) ? (string)$e->errorInfo[0] : '';
    fwrite(STDERR, get_class($e) . ($sqlState !== '' ? ' SQLSTATE ' . $sqlState : '') . ' ' . $e->getMessage() . "\n");
    exit(1);
}
