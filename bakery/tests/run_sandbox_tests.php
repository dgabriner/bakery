<?php
/**
 * Sandbox map checks. No database.
 * Usage: php tests/run_sandbox_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);

require_once dirname(__DIR__) . '/includes/i18n.php';
require_once dirname(__DIR__) . '/includes/navigation_catalog.php';
require_once dirname(__DIR__) . '/includes/sandbox.php';

$passed = 0;
$failed = 0;

function sandbox_test_assert($condition, $message): void
{
    global $passed, $failed;
    if ($condition) {
        echo "PASS  $message\n";
        $passed++;
        return;
    }
    fwrite(STDERR, "FAIL  $message\n");
    $failed++;
}

$areas = bakery_sandbox_areas();
$keys = array_column($areas, 'key');
sandbox_test_assert($keys === [
    'driver',
    'driver_manager',
    'customer_orders',
    'production',
    'sales',
    'sales_manager',
], 'sandbox lists the six starter seats');

$emails = bakery_sandbox_practice_emails();
sandbox_test_assert(
    bakery_sandbox_home_for_user(['email' => $emails['jasmine'], 'role_slug' => 'manager']) === 'sandbox.php',
    'Jasmine lands on the Sandbox'
);
sandbox_test_assert(
    bakery_sandbox_home_for_user(['email' => 'laura@sourflour.local', 'role_slug' => 'manager']) === null,
    'another manager keeps the normal home'
);
sandbox_test_assert(
    bakery_sandbox_home_for_user(['email' => strtoupper($emails['jasmine'])]) === 'sandbox.php',
    'Jasmine email match ignores case'
);

$root = dirname(__DIR__);
foreach ($areas as $area) {
    sandbox_test_assert($area['links'] !== [], $area['key'] . ' has a screen');
    foreach ($area['links'] as $link) {
        $href = (string)$link['href'];
        sandbox_test_assert(is_file($root . DIRECTORY_SEPARATOR . $href), $href . ' exists');
    }
}

$sandboxRoles = bakery_navigation_roles_for_script('sandbox.php');
sort($sandboxRoles);
sandbox_test_assert($sandboxRoles === ['administrator', 'manager'], 'Sandbox is manager and administrator only');

sandbox_test_assert(in_array('sales_home.php', array_column($areas[4]['links'], 'href'), true), 'Sales opens Sales Home');
sandbox_test_assert($areas[4]['seat'] === 'sales', 'Sales seat uses the Sales login');
sandbox_test_assert($areas[5]['seat'] === 'jasmine', 'Sales Manager uses the Jasmine login');
sandbox_test_assert($areas[0]['seat'] === 'driver', 'Driver uses the Driver login');

$loginSrc = (string)file_get_contents($root . DIRECTORY_SEPARATOR . 'login.php');
sandbox_test_assert(strpos($loginSrc, 'bakery_sandbox_home_for_user') !== false, 'login sends Jasmine to the Sandbox');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
