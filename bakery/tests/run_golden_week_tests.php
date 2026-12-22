<?php
/** CLI only. This suite destroys and reseeds the disposable local test database. */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
// Some page guards exit directly. Never let an early exit look like a green suite.
$finished = false;
register_shutdown_function(static function () use (&$finished) {
    if (!$finished) {
        fwrite(STDERR, "FAIL  Golden Week stopped before the final reconciliation.\n");
        exit(1);
    }
});
$root = dirname(__DIR__);
require_once __DIR__ . '/isolate_test_db.php';
if (glob($root . '/storage/dumps/nightly/live_*.sql.gz')) {
    fwrite(STDERR, "Refusing a snapshot reset. Use a fixture-only worktree.\n");
    exit(1);
}
// Check both the configured and actual target before reset, then reconnect.
// The setup script checks its own loopback connection before DROP DATABASE.
$db = require __DIR__ . '/harness.php';
if (!IS_LOCAL || USE_PROD_DB || DB_NAME !== 'bakerysf_test' || $db->query('SELECT DATABASE()')->fetchColumn() !== DB_NAME) {
    throw new RuntimeException('Refusing any target other than local bakerysf_test');
}
unset($db);
ob_start();
bakery_reset_isolated_test_db($root);
$resetLog = ob_get_clean();
if (str_contains($resetLog, 'run_migrations.php exited with code')) {
    throw new RuntimeException('GW fixture migrations failed');
}
unset($resetLog);
$db = check_mysql_connection();
bakery_assert_local_test_target($db);

require_once $root . '/includes/daily_run.php';
require_once $root . '/includes/planning_console.php';
require_once $root . '/includes/production_cadence.php';
require_once $root . '/includes/ingredient_requirements.php';
require_once $root . '/includes/pack_list.php';
require_once $root . '/includes/order_reprice.php';
require_once $root . '/includes/money_day.php';
require_once $root . '/includes/customer_billing.php';
require_once $root . '/includes/billing_aging.php';
require_once $root . '/complete_delivery.php';
require_once __DIR__ . '/golden_week/checks.php';
require_once __DIR__ . '/golden_week/fixture.php';
require_once __DIR__ . '/golden_week/orders.php';
require_once __DIR__ . '/golden_week/kitchen.php';
require_once __DIR__ . '/golden_week/delivery.php';
require_once __DIR__ . '/golden_week/billing.php';
require_once __DIR__ . '/golden_week/week.php';

$expected = require __DIR__ . '/golden_week/expected.php';
$known = require __DIR__ . '/golden_week/known_failures.php';
$seen = [];
$passed = $failed = $skips = $shelf = 0;
$date = 'setup';
try {
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $level)) {
            return false;
        }
        throw new ErrorException($message, 0, $level, $file, $line);
    }, E_WARNING | E_NOTICE);
    $f = gw_seed($db);
    gw_check('2025-12-21 bakery Sunday just before midnight', '2025-12-15', bakery_week_start_monday('2025-12-22T07:59:59Z'));
    gw_check('2025-12-22 bakery Monday midnight', '2025-12-22', bakery_week_start_monday('2025-12-22T08:00:00Z'));
    gw_check('2025-12-25 store 4 Christmas', true, bakery_planning_is_holiday('2025-12-25'));
    gw_check('2025-12-26 pan dulce Friday cover', ['2025-12-27', '2025-12-28', '2025-12-29'],
        bakery_production_cadence_cover_dates(BAKERY_PRODUCTION_CADENCE_DAILY, '2025-12-26'));
    foreach ($expected['days'] as $date => $day) {
        foreach (['goods', 'bake'] as $key) {
            $day[$key] = array_combine($expected['products'], $day[$key]);
        }
        $routes = gw_generate($db, $f, $date, $day, $expected);
        gw_plan($db, $f, $date, $day, $shelf);
        $loads = gw_load($db, $f, $date, $day, $routes);
        gw_deliver($db, $f, $date, $day, $expected, $routes, $loads);
        gw_bill($db, $f, $date, $day, $expected);
    }
    gw_check('Week cookie shelf remaining', 0, $shelf);
    $date = 'week';
    gw_week($db, $f, $expected);
    gw_replay_history($db, $f);
    restore_error_handler();
    gw_check('Week known checks not reached', [], array_keys(array_diff_key($known, $seen)));
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL  $date " . basename($e->getFile()) . ":{$e->getLine()} " . $e->getMessage() . "\n");
    exit(1);
}
$finished = true;
echo "Golden Week: $passed passed, $failed failed, $skips known failures\n";
exit($failed === 0 ? 0 : 1);
