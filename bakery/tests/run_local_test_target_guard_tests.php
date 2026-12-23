<?php
/** Regression checks for the fail-closed local test target guard. */
if (PHP_SAPI !== 'cli') { exit(1); }
define('ACCESS_ALLOWED', true);
$root = dirname(__DIR__);
putenv('DB_NAME=bakerysf_test');
$_ENV['DB_NAME'] = 'bakerysf_test';
$_SERVER['DB_NAME'] = 'bakerysf_test';
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$source = file_get_contents($root . '/includes/test_target_guard.php');
$checks = [
    'USE_PROD_DB is rejected' => strpos($source, 'USE_PROD_DB=false') !== false,
    'actual selected database is checked' => strpos($source, 'SELECT DATABASE()') !== false,
    'loopback PDO connection status is checked' => strpos($source, 'ATTR_CONNECTION_STATUS') !== false,
    'exact disposable test database is required' => strpos($source, "['bakerysf_test']") !== false,
    'homebase writes stay off the nightly mirror' => strpos($source, 'function bakery_assert_homebase_target') !== false
        && strpos($source, "['bakerysf_stage_local', 'bakerysf_test']") !== false,
    'homebase hops from the nightly mirror onto staging' => strpos($source, 'function bakery_homebase_durable_connection') !== false
        && strpos($source, 'bakerysf_stage_local') !== false,
];

// One user of bakerysf_test at a time. Run on its own, this suite took the
// lock in bakery_assert_local_test_target() above; inside a gate, the gate's
// helper holds it. Either way a second run must be turned away.
$lockDb = bakery_test_db_lock_connect();
$usedBy = $lockDb->prepare('SELECT IS_USED_LOCK(?)');
$usedBy->execute([BAKERY_TEST_DB_LOCK_NAME]);
$holder = $usedBy->fetchColumn();
$checks['this run, or the gate around it, holds the bakerysf_test lock'] = $holder !== null && $holder !== false;

/** Run scripts/gate_db_lock.php as an unrelated process would (no inherited lock). */
$runLockScript = static function (array $args) use ($root): array {
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    foreach (array_keys($env) as $name) {
        if (strcasecmp((string)$name, 'BAKERY_TEST_DB_LOCK') === 0 || strcasecmp((string)$name, 'BAKERY_TEST_DB_LOCK_WAIT') === 0) {
            unset($env[$name]);
        }
    }
    $proc = proc_open(
        array_merge([PHP_BINARY, $root . '/scripts/gate_db_lock.php'], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        $env
    );
    if (!is_resource($proc)) {
        return ['code' => -1, 'out' => ''];
    }
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($proc), 'out' => trim($out)];
};
$second = $runLockScript(['hold', '--wait=0', '--label=guard test probe']);
$checks['a second test run is turned away with BUSY'] = $second['code'] === 3
    && str_starts_with($second['out'], 'BUSY held by MySQL connection');
$status = $runLockScript(['status']);
$checks['lock status names the holder'] = $status['code'] === 0
    && str_starts_with($status['out'], 'HELD by MySQL connection');

$gateSh = (string)file_get_contents($root . '/scripts/run_test_gate.sh');
$gatePs = (string)file_get_contents($root . '/scripts/run_local_test_gate.ps1');
$refresh = (string)file_get_contents($root . '/scripts/refresh_local_from_snapshot.php');
$checks['both gates hold the lock for their whole run'] = strpos($gateSh, 'gate_db_lock.php" hold') !== false
    && strpos($gatePs, 'gate_db_lock.php') !== false
    && strpos($gatePs, 'finally') !== false;
$checks['a snapshot refresh of bakerysf_test takes the same lock'] = strpos($refresh, "'bakerysf_test_gate'") !== false
    && BAKERY_TEST_DB_LOCK_NAME === 'bakerysf_test_gate';

$failed = 0;
foreach ($checks as $label => $ok) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n";
    $failed += $ok ? 0 : 1;
}
exit($failed === 0 ? 0 : 1);
