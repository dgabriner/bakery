<?php
/**
 * Hold the bakerysf_test lock for a whole test gate (see includes/test_target_guard.php).
 *
 *   php scripts/gate_db_lock.php hold [--wait=SECONDS] [--label=TEXT]
 *       Prints LOCKED and keeps the lock until its standard input closes,
 *       which happens when the gate that started it exits or dies.
 *       Prints "BUSY held by ..." and exits 3 while another run holds it.
 *   php scripts/gate_db_lock.php status
 *       Prints FREE, or "HELD by ...", and exits 0.
 *
 * Local only: it refuses anything but loopback with USE_PROD_DB=false.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
define('ACCESS_ALLOWED', true);
$root = dirname(__DIR__);
putenv('DB_NAME=bakerysf_test');
$_ENV['DB_NAME'] = 'bakerysf_test';
$_SERVER['DB_NAME'] = 'bakerysf_test';
require_once $root . '/includes/config.php';
require_once $root . '/includes/test_target_guard.php';

$command = $argv[1] ?? '';
$wait = 0;
$label = 'gate_db_lock.php in ' . $root;
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--wait=')) {
        $wait = max(0, (int)substr($arg, 7));
    } elseif (str_starts_with($arg, '--label=')) {
        $label = substr($arg, 8);
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\n");
        exit(2);
    }
}
if (!in_array($command, ['hold', 'status'], true)) {
    fwrite(STDERR, "Usage: php scripts/gate_db_lock.php hold [--wait=SECONDS] [--label=TEXT] | status\n");
    exit(2);
}

try {
    $lockDb = bakery_test_db_lock_connect();
} catch (Throwable $e) {
    echo 'FAIL ' . $e->getMessage() . "\n";
    exit(1);
}

if ($command === 'status') {
    $stmt = $lockDb->prepare('SELECT IS_FREE_LOCK(?)');
    $stmt->execute([BAKERY_TEST_DB_LOCK_NAME]);
    echo ((int)$stmt->fetchColumn() === 1) ? "FREE\n" : 'HELD by ' . bakery_test_db_lock_holder_text($lockDb) . "\n";
    exit(0);
}

$result = bakery_test_db_lock_try($lockDb, $wait, $label);
if (!$result['acquired']) {
    echo 'BUSY held by ' . $result['holder'] . "\n";
    exit(3);
}
echo "LOCKED\n";
fflush(STDOUT);
// Keep this connection, and so the lock, until whoever started us closes our
// standard input. What it sends is ignored; only end-of-file matters.
while (fgets(STDIN) !== false) {
}
exit(0);
