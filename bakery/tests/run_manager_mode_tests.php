<?php
/**
 * Non-destructive Manager Mode contracts.
 * Usage: php tests/run_manager_mode_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
define('BASE_URL', '/');

require_once dirname(__DIR__) . '/includes/operational_exceptions.php';
require_once dirname(__DIR__) . '/includes/navigation_catalog.php';

$failed = 0;
function manager_mode_assert(bool $condition, string $message): void
{
    global $failed;
    if ($condition) {
        echo "PASS  {$message}\n";
        return;
    }
    fwrite(STDERR, "FAIL  {$message}\n");
    $failed++;
}

$managerItems = [];
foreach (bakery_navigation_groups_for_role('manager') as $group) {
    $managerItems = array_merge($managerItems, array_column($group['items'], 'href'));
}
$adminItems = [];
foreach (bakery_navigation_groups_for_role('administrator') as $group) {
    $adminItems = array_merge($adminItems, array_column($group['items'], 'href'));
}

manager_mode_assert(in_array('manager.php', $managerItems, true), 'Manager Mode is available to managers');
manager_mode_assert(in_array('manager.php', $adminItems, true), 'Manager Mode is available to administrators');
manager_mode_assert(
    bakery_ops_return_resolve('manager', '2099-08-17')['href'] === '/manager.php?date=2099-08-17',
    'Manager Mode is a safe dated return target'
);

$page = file_get_contents(dirname(__DIR__) . '/manager.php');
$phone = file_get_contents(dirname(__DIR__) . '/includes/manager_phone.php');
$css = file_get_contents(dirname(__DIR__) . '/css/manager.css');
$phoneCss = file_get_contents(dirname(__DIR__) . '/css/manager_phone.css');
// Since P8 both roles render the registry cards (bakery_manager_card_registry in
// includes/manager_phone.php); administrators add their own cards below.
manager_mode_assert($page !== false && strpos($page, 'Manager attention queue') !== false, 'Manager page exposes an exception queue');
manager_mode_assert($page !== false && strpos($page, 'Driver board') !== false, 'Manager page exposes driver oversight');
manager_mode_assert($phone !== false && strpos($phone, 'route_closeout.php') !== false, 'Manager views link delivery reconciliation (the Routes close sheet posts to route_closeout.php)');
manager_mode_assert($page !== false && strpos($page, 'Baker app activity') !== false, 'Manager page exposes baker workflow activity');
manager_mode_assert($page !== false && strpos($page, 'Recent workflow audit') !== false, 'Manager page exposes workflow audit records');
manager_mode_assert($page !== false && strpos($page, 'Route planning') !== false, 'Manager page exposes route planning');
manager_mode_assert($page !== false && strpos($page, 'Failed-stop recovery') !== false, 'Manager page exposes failed-stop recovery');
manager_mode_assert($page !== false && strpos($page, 'bakery_manager_exception_save') !== false, 'Manager page uses shared exception work service');
foreach (['next', 'scores', 'driver_missions', 'kitchen_bake', 'kitchen_pack', 'missed_buckets', 'exception_desk', 'exception_workshop', 'recovery', 'route_planning', 'driver_board', 'baker_activity', 'workflow_audit', 'deploy_board'] as $cardId) {
    manager_mode_assert($phone !== false && strpos($phone, "\$card('" . $cardId . "',") !== false, 'card registry lists ' . $cardId);
}
foreach (['exception_workshop', 'recovery', 'route_planning', 'driver_board', 'baker_activity', 'workflow_audit'] as $adminCard) {
    manager_mode_assert($page !== false && strpos($page, "bakery_manager_card_shown(\$phoneCtx, '" . $adminCard . "')") !== false, 'administrator card ' . $adminCard . ' is gated by the registry');
}
foreach (['What is going to production', 'Packing readiness', 'Manager tool suite', 'What the manager owns', 'manager-scorecard'] as $retired) {
    manager_mode_assert($page !== false && strpos($page, $retired) === false, 'duplicate desktop section retired: ' . $retired);
}
manager_mode_assert($css !== false && strpos($css, '.manager-section') !== false, 'administrator cards keep their section styling');
manager_mode_assert($phoneCss !== false && strpos($phoneCss, '@media (min-width: 900px)') !== false && strpos($phoneCss, 'grid-template-columns: repeat(2, minmax(0, 1fr))') !== false, 'Manager views use a two-column grid at 900px and wider');

exit($failed === 0 ? 0 : 1);
