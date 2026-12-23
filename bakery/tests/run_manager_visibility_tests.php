<?php
/**
 * Manager visibility (#289 PR 4): what a manager must not have to hunt for.
 *
 * - The morning brief names each driver whose cash from yesterday is not
 *   reconciled (recorded but not turned in, or more than $1 apart).
 * - Bakery Manager's Routes board keeps an archived driver who still holds
 *   stops, shows stops against the stop limit, and lists order and route
 *   changes since 6 PM yesterday.
 *
 * CLI / bakerysf_test only.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

putenv('USE_PROD_DB=false');
$_ENV['USE_PROD_DB'] = 'false';
$_SERVER['USE_PROD_DB'] = 'false';

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';

/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
bakery_assert_local_test_target($db);

require_once $root . '/includes/morning_brief.php';

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $msg . "\n";
    $ok ? $pass++ : $fail++;
};
$assert_eq = static function ($expected, $actual, string $msg) use ($assert): void {
    $ok = $expected === $actual;
    if (!$ok) {
        $msg .= ' (expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true) . ')';
    }
    $assert($ok, $msg);
};
$_SESSION['locale'] = 'en';

echo "\n=== Cash to reconcile ===\n";
$money = ['drivers' => [
    ['driver_name' => 'Ana', 'collected_recorded' => 56.50, 'turnin' => null],
    ['driver_name' => 'Bob', 'collected_recorded' => 40.00, 'turnin' => ['amount' => 35.00]],
    ['driver_name' => 'Cruz', 'collected_recorded' => 20.00, 'turnin' => ['amount' => 19.50]],
    ['driver_name' => 'Dee', 'collected_recorded' => 0.0, 'turnin' => null],
    ['driver_name' => 'Eli', 'collected_recorded' => null, 'turnin' => null],
]];
$gaps = bakery_morning_brief_cash_gaps($money);
$assert_eq(['Ana', 'Bob'], array_column($gaps, 'driver_name'), 'Ana (nothing turned in) and Bob ($5 short) need reconciling');
$assert_eq(56.5, $gaps[0]['gap'], 'Ana: $56.50 not turned in');
$assert_eq(null, $gaps[0]['turned_in'], 'Ana turned in nothing');
$assert_eq(5.0, $gaps[1]['gap'], 'Bob: $5.00 short');
$assert(!in_array('Cruz', array_column($gaps, 'driver_name'), true), 'a 50-cent difference is within the money day rule ($1)');
$assert(!in_array('Dee', array_column($gaps, 'driver_name'), true), 'no recorded cash, nothing to reconcile');

$brief = [
    'cash' => [
        'available' => true, 'recorded' => true, 'amount' => 116.50, 'label' => 'recorded', 'source' => 'money_day',
        'href' => '#', 'gaps' => $gaps, 'gaps_href' => 'manager.php?date=2026-12-22&view=routes',
    ],
];
$html = bakery_morning_brief_html($brief + bakery_morning_brief_shell('2026-12-23', '2026-12-22'), false);
$assert(strpos($html, 'data-brief-cash-gaps') !== false, 'the brief shows a Cash to reconcile row');
$assert(strpos($html, 'Ana recorded $56.50, nothing turned in') !== false, 'the row names Ana and the amount');
$assert(strpos($html, 'Bob recorded $40.00, turned in $35.00') !== false, 'the row names Bob, recorded and turned in');
$assert(strpos($html, 'manager.php?date=2026-12-22&amp;view=routes') !== false, 'the row opens yesterday\'s routes, where turn-ins are recorded');
$noGaps = bakery_morning_brief_html(['cash' => ['gaps' => []] + $brief['cash']] + bakery_morning_brief_shell('2026-12-23', '2026-12-22'), false);
$assert(strpos($noGaps, 'data-brief-cash-gaps') === false, 'no row when every driver is reconciled');

echo "\n=== Routes board ===\n";
$page = (string)file_get_contents($root . '/manager.php');
$assert(strpos($page, 'bakery_get_drivers($db, true)') !== false, 'the board loads archived drivers who hold stops that day');
$assert(strpos($page, "'archived' => (int)(\$driver['archived'] ?? 0) === 1") !== false, 'each row knows whether its driver is archived');
$assert(strpos($page, 'manager.routes_archived_driver') !== false && strpos($page, '#unassigned-orders') !== false, 'an archived driver with open stops links to the stops that need a person');
$assert(strpos($page, "bakery_route_load_settings(\$db)['max_stops']") !== false, 'stops are shown against the stop limit setting');
$assert(strpos($page, 'manager.routes_over_limit') !== false, 'an over-limit driver gets a badge');
$assert(strpos($page, "'since' => \$recentSince") !== false && strpos($page, "date('Y-m-d 18:00:00', strtotime('-1 day'))") !== false, 'recent changes start at 6 PM yesterday');
$assert(strpos($page, 'manager.recent_changes') !== false, 'the board lists recent order and route changes');
foreach (['manager.routes_over_limit', 'manager.routes_archived_driver', 'manager.recent_changes', 'manager.recent_changes_all', 'morning_brief.cash_gaps', 'morning_brief.cash_gap_missing', 'morning_brief.cash_gap_differs'] as $key) {
    $_SESSION['locale'] = 'es';
    if (function_exists('bakery_reset_locale_cache')) {
        bakery_reset_locale_cache();
    }
    $es = bakery_t($key, ['count' => 2, 'limit' => 15, 'driver' => 'Ana', 'recorded' => '1.00', 'turned_in' => '0.50']);
    $_SESSION['locale'] = 'en';
    if (function_exists('bakery_reset_locale_cache')) {
        bakery_reset_locale_cache();
    }
    $en = bakery_t($key, ['count' => 2, 'limit' => 15, 'driver' => 'Ana', 'recorded' => '1.00', 'turned_in' => '0.50']);
    $assert($es !== $key && $en !== $key && $es !== $en, $key . ' has English and Spanish');
}

echo "\nManager visibility: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
