<?php
/**
 * Non-destructive role-navigation contract checks.
 * Usage: php tests/run_navigation_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);

require_once dirname(__DIR__) . '/includes/i18n.php';
require_once dirname(__DIR__) . '/includes/navigation_catalog.php';
require_once dirname(__DIR__) . '/includes/auth.php';

$passed = 0;
$failed = 0;

function navigation_test_assert($condition, $message) {
    global $passed, $failed;
    if ($condition) {
        echo "PASS  $message\n";
        $passed++;
        return;
    }
    fwrite(STDERR, "FAIL  $message\n");
    $failed++;
}

function navigation_test_group_keys($role) {
    return array_column(bakery_navigation_groups_for_role($role), 'key');
}

if (!defined('BASE_URL')) {
    define('BASE_URL', '/');
}
function navigation_test_render_nav($role, $page = 'index', $mode = 'full', array $extraSession = []) {
    $_SESSION = array_merge([
        'user_id' => 999,
        'user_role_slug' => $role,
        'user_display_name' => 'Navigation Test',
        'admin_workspace_mode' => $mode,
    ], $extraSession);
    $_SERVER['PHP_SELF'] = '/' . $page . '.php';
    ob_start();
    include dirname(__DIR__) . '/includes/nav.php';
    return ob_get_clean();
}

$adminGroups = navigation_test_group_keys('administrator');
$managerGroups = navigation_test_group_keys('manager');
$adminSections = bakery_navigation_sections_for_role('administrator');
$managerSections = bakery_navigation_sections_for_role('manager');

navigation_test_assert(in_array('administration', $adminGroups, true), 'administrators receive Administration');
navigation_test_assert(!in_array('administration', $managerGroups, true), 'managers do not receive Administration');
navigation_test_assert(count($managerGroups) === 6, 'managers receive all six operational areas');
navigation_test_assert(array_column($adminSections, 'key') === ['primary', 'extras'], 'administrators receive Primary work and Extras sections');
navigation_test_assert(array_column($managerSections, 'key') === ['primary', 'extras'], 'managers receive Primary work and Extras sections');

$adminItems = [];
foreach (bakery_navigation_groups_for_role('administrator') as $group) {
    $adminItems = array_merge($adminItems, array_column($group['items'], 'href'));
}
navigation_test_assert(in_array('agent_homebase.php', $adminItems, true), 'administrators receive Agent Homebase');
navigation_test_assert(in_array('users.php', $adminItems, true), 'administrators receive User Management');
navigation_test_assert(in_array('historical_navigation.php', $adminItems, true), 'administrators receive Historical Navigation');
navigation_test_assert(in_array('manager.php', $adminItems, true), 'administrators receive Manager Mode');
navigation_test_assert(in_array('route_summary.php', $adminItems, true), 'administrators receive Route Summary');
navigation_test_assert(in_array('walkthroughs.php', $adminItems, true), 'administrators receive Walkthroughs');
navigation_test_assert(in_array('driver.php?change_driver=1', $adminItems, true), 'administrators receive My Route');
navigation_test_assert(in_array('text_comms.php?view=surveys', $adminItems, true), 'administrators receive Survey Center');

$surveyCenterLabels = [];
foreach (bakery_navigation_groups_for_role('manager') as $group) {
    foreach ($group['items'] as $item) {
        if (($item['href'] ?? '') === 'text_comms.php?view=surveys') {
            $surveyCenterLabels[] = (string)($item['label'] ?? '');
        }
    }
}
navigation_test_assert($surveyCenterLabels !== [] && !in_array('nav.item.survey_center', $surveyCenterLabels, true), 'Survey Center translates via nav_key');
navigation_test_assert(in_array('Survey Center', $surveyCenterLabels, true), 'Survey Center label resolves in English');

navigation_test_assert(in_array('production.php', bakery_baker_scripts(), true), 'bakers can access Daily Production');
navigation_test_assert(in_array('baker_mix.php', bakery_baker_scripts(), true), 'bakers can access Mix Today');
navigation_test_assert(in_array('pack_list.php', bakery_baker_scripts(), true), 'bakers can access Pack List');
navigation_test_assert(!in_array('index.php', bakery_baker_scripts(), true), 'bakers cannot access the operations dashboard');
navigation_test_assert(!in_array('production_center.php', bakery_baker_scripts(), true), 'bakers cannot access Production Center');
navigation_test_assert(!in_array('production_manager.php', bakery_baker_scripts(), true), 'bakers cannot access Production Manager Dashboard');
navigation_test_assert(in_array('driver.php', bakery_driver_scripts(), true), 'drivers can access My Route');
navigation_test_assert(in_array('qr_login.php', bakery_driver_scripts(), true), 'drivers can access Customer QR Login');
navigation_test_assert(in_array('call_headquarters.php', bakery_driver_scripts(), true), 'drivers can access Call HQ');

$managerNav = navigation_test_render_nav('manager', 'production');
navigation_test_assert(strpos($managerNav, 'bakery-nav--manager') !== false, 'manager navigation uses the focused manager shell');
navigation_test_assert(strpos($managerNav, 'bakery-nav--focused') !== false, 'manager navigation is a focused workspace');
navigation_test_assert(strpos($managerNav, 'bakery-nav__menu-toggle') === false, 'manager phone navigation has no hamburger');
navigation_test_assert(strpos($managerNav, 'bakery-nav__more') !== false, 'manager navigation keeps critical operations and account controls in More');
navigation_test_assert(strpos($managerNav, 'data-nav-tools-filter') === false, 'manager More does not reopen the all-tools catalog');
navigation_test_assert(strpos($managerNav, 'bakery-nav__more-catalog') === false, 'manager navigation has no nested all-tools catalog');
navigation_test_assert(strpos($managerNav, 'view=routes') !== false, 'manager navigation includes Routes');
navigation_test_assert(strpos($managerNav, 'view=kitchen') !== false, 'manager navigation includes Kitchen');
navigation_test_assert(strpos($managerNav, 'view=missed') !== false, 'manager navigation includes Missed');
navigation_test_assert(strpos($managerNav, 'counter_orders.php?view=pending') !== false, 'manager navigation includes pending counter orders');
navigation_test_assert(preg_match_all('/class="bakery-nav__direct /', $managerNav) === 6, 'manager phone bar is Today, Routes, Kitchen, Missed, Clock, and More');
navigation_test_assert(preg_match('/<a class="bakery-nav__direct [^"]*" href="[^"]*time_clock\.php"/', $managerNav) === 1, 'manager navigation has a direct time clock button');
$managerClockNav = navigation_test_render_nav('manager', 'time_clock');
navigation_test_assert(preg_match('/bakery-nav__direct bakery-nav__direct--active" href="[^"]*time_clock\.php"[^>]*aria-current="page"/', $managerClockNav) === 1, 'manager time clock button is active on the clock page');
foreach ([
    'delivery_manager.php', 'driver_assignment.php', 'route_manager.php', 'route_summary.php',
    'route_closeout.php', 'drivers.php', 'standing_routes.php', 'route_analysis.php', 'driver.php?change_driver=1',
    'production_manager.php', 'production_center.php', 'product_manager_plan.php', 'production.php',
    'pack_list.php', 'inventory.php', 'driver_load.php', 'ingredient_requirements.php',
    'daily_run.php', 'daily_brief.php', 'index.php', 'daily_orders.php', 'planning_console.php',
] as $criticalManagerTool) {
    navigation_test_assert(strpos($managerNav, $criticalManagerTool) !== false, 'manager More includes critical tool ' . $criticalManagerTool);
}
navigation_test_assert(strpos($managerNav, 'text_comms.php?view=surveys') === false, 'manager navigation omits Survey Center');
navigation_test_assert(strpos($managerNav, 'survey.php') !== false, 'manager More includes the route survey');
$managerSheetPos = strpos($managerNav, 'bakery-nav__more-sheet');
$managerSurveyPos = strpos($managerNav, 'survey.php');
$managerFirstToolPos = strpos($managerNav, 'driver_assignment.php');
navigation_test_assert($managerSurveyPos !== false && $managerSheetPos !== false && $managerSurveyPos > $managerSheetPos, 'manager route survey sits inside More');
navigation_test_assert($managerFirstToolPos !== false && $managerSurveyPos < $managerFirstToolPos, 'manager route survey is the first More shortcut');
$managerSurveyNav = navigation_test_render_nav('manager', 'survey');
navigation_test_assert(strpos($managerSurveyNav, 'bakery-nav__more--active') !== false, 'manager More is active on the route survey');
navigation_test_assert(strpos($managerNav, 'billing_center.php') === false, 'manager navigation omits Billing Center');
navigation_test_assert(strpos($managerNav, 'bakery-nav--ops') === false, 'manager focused nav is not the admin ops shell');

$adminNav = navigation_test_render_nav('administrator', 'users');
navigation_test_assert(strpos($adminNav, 'bakery-nav--ops') !== false, 'administrator navigation uses the operations mobile shell');
navigation_test_assert(strpos($adminNav, 'bakery-nav__billing-shortcut') !== false, 'administrator navigation includes a Billing Center shortcut');
navigation_test_assert(strpos($adminNav, 'billing_center.php') !== false, 'administrator navigation links to Billing Center');
navigation_test_assert(strpos($adminNav, 'Staff') !== false, 'administrator navigation includes Staff');
navigation_test_assert(strpos($adminNav, 'users.php') !== false, 'administrator navigation links Staff to users.php');
navigation_test_assert(strpos($managerNav, 'users.php') === false, 'manager navigation omits Staff');
navigation_test_assert(strpos($adminNav, 'Shop Photos') !== false, 'administrator navigation labels Shop Photos');
navigation_test_assert(strpos($adminNav, 'nav.item.cashier_shop_photos') === false, 'administrator navigation does not show the Shop Photos translation key');
navigation_test_assert(strpos($adminNav, 'call_headquarters.php') !== false, 'administrator navigation includes Call Headquarters');
navigation_test_assert(strpos($adminNav, 'sfb_admin_learn.php') !== false, 'administrator navigation includes Learning Center');
navigation_test_assert(strpos($adminNav, 'bakery-nav__section--primary') !== false, 'administrator navigation marks Primary work');
navigation_test_assert(strpos($adminNav, 'bakery-nav__section--extras') !== false, 'administrator navigation marks Extras & setup');
navigation_test_assert(strpos($adminNav, 'bakery-nav__usage-legend') !== false, 'administrator navigation includes usage legend');
navigation_test_assert(strpos($adminNav, 'bakery-nav__usage-mark') !== false, 'administrator navigation includes usage color marks');
navigation_test_assert(strpos($adminNav, 'bakery-nav__usage-legend-slot--drawer') !== false, 'administrator navigation keeps a mobile drawer legend slot');
navigation_test_assert(strpos($adminNav, 'bakery-nav__usage-legend-slot--panel') !== false, 'administrator navigation keeps a desktop panel legend slot');
navigation_test_assert(strpos($adminNav, 'bakery-nav__item--usage-everyday') !== false, 'administrator navigation marks everyday items');
navigation_test_assert(strpos($adminNav, 'bakery-nav__item--usage-moderate') !== false, 'administrator navigation marks moderate items');
navigation_test_assert(strpos($adminNav, 'bakery-nav__item--usage-occasional') !== false, 'administrator navigation marks occasional items');
navigation_test_assert(strpos($adminNav, 'Everyday') === false && strpos($adminNav, 'Moderate') === false && strpos($adminNav, 'Occasional') === false, 'administrator navigation omits usage words');
$navCss = file_get_contents(dirname(__DIR__) . '/css/nav.css');
navigation_test_assert(preg_match('/\.bakery-nav--manager \.bakery-nav__more-sheet \{\s*position: absolute;/', $navCss) === 1, 'manager More opens as an overlay instead of stretching the bar');
navigation_test_assert(preg_match('/\.bakery-nav--manager \.bakery-nav__groups \{\s*grid-template-columns: repeat\(6, minmax\(0, 1fr\)\);/', $navCss) === 1, 'manager phone bar keeps Clock on one row with the other tabs');
navigation_test_assert(strpos($navCss, '.bakery-nav:not(.bakery-nav--focused) .bakery-nav__billing-shortcut') !== false, 'ops phone bar can hide shortcuts that crowd out Menu');
navigation_test_assert(strpos($navCss, '.bakery-nav__alerts-toggle[hidden]') !== false, 'alert bell stays hidden until it has something to show');
navigation_test_assert(strpos($navCss, '.bakery-nav--ops .bakery-nav__usage-mark') !== false, 'nav.css styles the usage mark for ops nav');
navigation_test_assert(strpos($navCss, '.bakery-nav--ops .bakery-nav__item--usage-everyday') !== false, 'nav.css tints everyday ops items');
navigation_test_assert(strpos($navCss, '.bakery-nav__group[open] > .bakery-nav__panel') !== false, 'nav.css only shows panels when a group is open');
navigation_test_assert(strpos($navCss, '@media (max-width: 1180px)') !== false, 'ops navigation uses a tablet-width drawer instead of overlapping the top bar');
navigation_test_assert(strpos($adminNav, 'data-drawer-breakpoint="1180"') !== false, 'ops navigation exposes the drawer breakpoint to script');

$usageCounts = ['everyday' => 0, 'moderate' => 0, 'occasional' => 0];
$adminItemCount = 0;
foreach (bakery_navigation_groups_for_role('administrator') as $group) {
    foreach ($group['items'] as $item) {
        $adminItemCount++;
        $usage = bakery_navigation_normalize_usage($item['usage'] ?? '');
        $usageCounts[$usage]++;
    }
}
navigation_test_assert($adminItemCount > 0 && array_sum($usageCounts) === $adminItemCount, 'all administrator items carry a usage level');
navigation_test_assert($usageCounts['everyday'] >= 10, 'everyday bucket includes the core operating tabs');
navigation_test_assert($usageCounts['occasional'] >= 10, 'occasional bucket includes setup and admin tabs');

navigation_test_assert(function_exists('bakery_role_home'), 'role home helper exists');
navigation_test_assert(bakery_role_home('cashier') === 'time_clock.php', 'cashier home is the time clock');
navigation_test_assert(bakery_role_home('sales') === 'sales_home.php', 'sales home is Sales Home');
navigation_test_assert(bakery_ops_index_bypass_home('sales') === 'sales_home.php', 'sales hitting the ops dashboard land on Sales Home');
navigation_test_assert(bakery_role_uses_dedicated_home('cashier') === true, 'cashier login must not keep a default next of index.php');
navigation_test_assert(bakery_role_uses_dedicated_home('administrator') === false, 'administrators keep the requested next URL');
navigation_test_assert(bakery_ops_index_bypass_home('cashier') === 'time_clock.php', 'cashiers hitting the ops dashboard are sent to the time clock');
navigation_test_assert(bakery_ops_index_bypass_home('administrator') === null, 'administrators may open the ops dashboard');
navigation_test_assert(isset(bakery_assignable_role_labels()['cashier']), 'User Management can assign the cashier type');
$loginSrc = (string)file_get_contents(dirname(__DIR__) . '/login.php');
$usersSrc = (string)file_get_contents(dirname(__DIR__) . '/users.php');
navigation_test_assert(strpos($loginSrc, 'bakery_staff_login_home') !== false, 'login sends a driving manager to her route and other staff through their role home');
navigation_test_assert(strpos((string)file_get_contents(dirname(__DIR__) . '/includes/staff_driver_profile.php'), 'bakery_role_home') !== false, 'staff login home still uses bakery_role_home');
navigation_test_assert(strpos($usersSrc, 'bakery_assignable_role_labels') !== false, 'users.php validates types via bakery_assignable_role_labels');

$cashierNav = navigation_test_render_nav('cashier', 'product_photos');
navigation_test_assert(strpos($cashierNav, 'bakery-nav bakery-nav--focused bakery-nav--cashier') !== false, 'cashier navigation uses the focused cashier shell');
navigation_test_assert(strpos($cashierNav, 'bakery-nav--ops') === false, 'cashier navigation is not the admin ops shell');
navigation_test_assert(strpos($cashierNav, 'time_clock.php') !== false, 'cashier navigation links Time Clock');
navigation_test_assert(strpos($cashierNav, 'product_photos.php') !== false, 'cashier navigation links Product Photos');
navigation_test_assert(strpos($cashierNav, 'cashier_shop_photos.php') !== false, 'cashier navigation links Shop Photos');
navigation_test_assert(strpos($cashierNav, 'cashier_add_product.php') !== false, 'cashier navigation links Add Product');
navigation_test_assert(strpos($cashierNav, 'counter_orders.php') !== false, 'cashier navigation links counter orders');
navigation_test_assert(strpos($cashierNav, 'href="' . BASE_URL . 'index.php"') === false, 'cashier navigation does not link the ops dashboard');
navigation_test_assert(strpos($cashierNav, 'manager.php') === false, 'cashier navigation does not link Manager Mode');
navigation_test_assert(strpos($cashierNav, 'bakery-nav__logout') !== false, 'cashier navigation includes logout in the focused bar');

$headerSrc = (string)file_get_contents(dirname(__DIR__) . '/includes/header.php');
navigation_test_assert(strpos($headerSrc, 'workspace-cashier') !== false, 'header treats cashier as a focused workspace');
$navCss = (string)file_get_contents(dirname(__DIR__) . '/css/nav.css');
navigation_test_assert(strpos($navCss, '.bakery-nav--cashier .bakery-nav__groups') !== false, 'nav.css lays out the cashier focused bar');
$phoneNavCss = (string)(preg_split('/@media \(max-width: 720px\)(?:, \(\(pointer: coarse\) and \(max-height: 499px\)\))? \{\s*body\.workspace-driver,/', $navCss)[1] ?? '');
navigation_test_assert(
    strpos($phoneNavCss, '--sf-manager-bell-reserve: 56px') !== false
        && preg_match('/body\.workspace-manager \{[^}]*padding-bottom:\s*calc\(92px \+ var\(--sf-manager-bell-reserve\)/s', $phoneNavCss) === 1,
    'nav.css reserves bottom space for the manager alert bell on phones'
);
navigation_test_assert(
    preg_match('/body\.workspace-manager\.driver-workflow-page \.route-sticky-dock,\s*body\.workspace-manager\.driver-workflow-page \.route-adjust-dock \{[^}]*bottom:\s*calc\(var\(--sf-manager-bar-h\) \+ var\(--sf-manager-bell-reserve\)\)/s', $phoneNavCss) === 1,
    'nav.css lifts the view-as-driver docks above the manager bar and bell'
);
$managerPhoneCss = (string)file_get_contents(dirname(__DIR__) . '/css/manager_phone.css');
navigation_test_assert(
    preg_match('/body\.workspace-manager \{[^}]*padding-bottom:\s*calc\(92px \+ var\(--sf-manager-bell-reserve, 56px\)/s', $managerPhoneCss) === 1,
    'manager_phone.css keeps the bell reserve instead of overriding it back to 92px'
);

if (is_file(bakery_baker_classic_nav_file())) {
    unlink(bakery_baker_classic_nav_file());
}
$bakerNav = navigation_test_render_nav('baker', 'baker_day');
navigation_test_assert(strpos($bakerNav, 'baker_day.php') !== false, 'baker navigation opens the new baker day');
// F21: the stage tabs (Mix, Shape, Pack) live at the top of Baker Day, not in the bar.
navigation_test_assert(strpos($bakerNav, 'baker_day.php?date=') !== false, 'baker bar links My day for today');
navigation_test_assert(strpos($bakerNav, bakery_t('nav.baker_bar_day')) !== false, 'baker bar shows My day');
navigation_test_assert(preg_match('/<details class="bakery-nav__more[^"]*">.*bakery-lang-switch.*bakery-nav__logout.*<\/details>/s', $bakerNav) === 1, 'baker More holds the language switch and Log out');
navigation_test_assert(preg_match_all('/class="bakery-nav__direct(?:\s|")/', $bakerNav) === 3, 'baker bar: My day, Orders, More');
navigation_test_assert(strpos($bakerNav, 'stage=') === false, 'stage tabs live on Baker Day, not in the bar');
navigation_test_assert(strpos($bakerNav, 'counter_orders.php?view=pending') !== false, 'baker navigation links counter orders');
navigation_test_assert(strpos($bakerNav, 'Production Center') === false, 'baker navigation omits Production Center');
navigation_test_assert(strpos($bakerNav, 'bakery-nav--craft-baker') !== false, 'baker navigation uses the new baker bar');
navigation_test_assert(strpos($bakerNav, 'bakery-nav__logout') !== false, 'baker navigation includes logout in the focused bar');
navigation_test_assert(strpos($bakerNav, 'bakery-nav__label-short') !== false, 'baker navigation includes compact mobile labels');
navigation_test_assert(strpos($bakerNav, 'time_clock.php') !== false, 'baker navigation posts to the time clock');
navigation_test_assert(strpos($bakerNav, 'value="clock_in"') !== false, 'baker clock in is the punch action');
navigation_test_assert(in_array('time_clock.php', bakery_baker_scripts(), true), 'baker may open the time clock');
navigation_test_assert(bakery_time_clock_safe_return('/production.php?date=2099-11-20') === '/production.php?date=2099-11-20', 'baker punch returns to daily production');
navigation_test_assert(strpos((string)file_get_contents(dirname(__DIR__) . '/time_clock.php'), "'baker'") !== false, 'time clock allows the baker role');
navigation_test_assert(strpos((string)file_get_contents(dirname(__DIR__) . '/time_clock.php'), "['administrator', 'manager']") !== false, 'time clock hours board stays manager-only');
require_once dirname(__DIR__) . '/includes/kitchen_segments.php';
navigation_test_assert(strpos(bakery_role_home('baker'), 'baker_day.php?date=' . bakery_baker_home_delivery_date()) !== false, 'baker login opens tomorrow on the new baker day');
$navDateBefore = $_GET['date'] ?? null;
$_GET['date'] = '2099-08-07';
$_GET['line'] = '4';
$bakerKept = navigation_test_render_nav('baker', 'baker_day');
navigation_test_assert(strpos($bakerKept, 'baker_day.php?date=2099-08-07') !== false, 'baker workspace keeps the selected delivery date');
navigation_test_assert(strpos($bakerKept, 'counter_orders.php?view=pending&amp;date=2099-08-07') !== false || strpos($bakerKept, 'counter_orders.php?view=pending&date=2099-08-07') !== false, 'baker orders link keeps the delivery date');
bakery_baker_classic_nav_set(true);
$bakerClassic = navigation_test_render_nav('baker', 'production');
navigation_test_assert(strpos($bakerClassic, 'bakery-nav--baker') !== false && strpos($bakerClassic, 'production.php?date=') !== false, 'classic flag restores the stored baker view');
navigation_test_assert(strpos(bakery_role_home('baker'), 'production.php?date=') !== false, 'classic flag sends baker login to Daily Production');
bakery_baker_classic_nav_set(false);
$bakerSegments = bakery_kitchen_segments_html('mix', '2099-08-07');
navigation_test_assert(strpos($bakerSegments, 'baker_mix.php?') !== false && strpos($bakerSegments, 'date=2099-08-07') !== false, 'mix segment keeps the selected date');
navigation_test_assert(strpos($bakerSegments, 'production.php?') !== false && substr_count($bakerSegments, 'date=2099-08-07') >= 3, 'bake and pack segments keep the selected date');
navigation_test_assert(strpos($bakerSegments, 'line=4') !== false, 'segment hop keeps the line filter');
$saturdayAria = bakery_baker_delivery_aria('2026-10-17');
navigation_test_assert(strpos($saturdayAria, 'Oct 17') !== false && strpos($saturdayAria, 'Oct 16') !== false, 'Saturday delivery names the Friday pan dulce bake');
$_GET['date'] = '2099-08-08';
$driverKept = navigation_test_render_nav('driver', 'driver');
navigation_test_assert(strpos($driverKept, 'driver.php?date=2099-08-08') !== false, 'driver My Route keeps the selected date');
navigation_test_assert(strpos($driverKept, 'pack_list.php?date=2099-08-08') !== false, 'driver pack shortcut uses the selected route date');
navigation_test_assert(strpos($driverKept, 'pack_list.php?date=' . date('Y-m-d')) === false, 'driver pack shortcut does not open calendar today');
$_GET['date'] = 'not-a-date';
$driverBad = navigation_test_render_nav('driver', 'driver');
navigation_test_assert(strpos($driverBad, 'pack_list.php?date=' . rawurlencode(date('Y-m-d'))) !== false, 'invalid driver date falls back to today');
if ($navDateBefore === null) {
    unset($_GET['date']);
} else {
    $_GET['date'] = $navDateBefore;
}
unset($_GET['line']);

$driverNav = navigation_test_render_nav('driver', 'driver');
navigation_test_assert(strpos($driverNav, 'bakery-nav--driver') !== false, 'driver navigation uses the compact mobile bar');
navigation_test_assert(strpos($driverNav, 'bakery-nav__logout') !== false, 'driver navigation includes logout in the focused bar');
navigation_test_assert(strpos($navCss, 'position: fixed') !== false, 'focused navigation docks to the bottom on small screens');
navigation_test_assert(strpos($driverNav, 'bakery-nav__tomorrow') !== false, 'driver navigation includes a Tomorrow shortcut');
navigation_test_assert(strpos($driverNav, 'bakery-nav__live-dot') !== false, 'driver navigation includes the live status dot');
navigation_test_assert(strpos($driverNav, 'routeDateNavToggle') !== false, 'driver My Route navigation includes a date toggle');
navigation_test_assert(strpos($driverNav, 'bakery-nav--with-date') !== false, 'driver My Route navigation marks the date-capable bar');
navigation_test_assert(strpos($driverNav, 'bakery-nav__more') !== false, 'driver navigation parks Pack, Stops, and QR behind More');
navigation_test_assert(strpos($driverNav, 'time_clock.php') !== false, 'driver More includes the time clock');
navigation_test_assert(strpos($adminNav, 'time_clock.php') !== false, 'administrator navigation includes Time Clock');
navigation_test_assert(strpos($driverNav, 'survey.php') !== false, 'driver primary nav includes Survey');
$driverSurveyPos = strpos($driverNav, 'survey.php');
$driverMorePos = strpos($driverNav, 'bakery-nav__more');
navigation_test_assert($driverSurveyPos !== false && $driverMorePos !== false && $driverSurveyPos < $driverMorePos, 'driver Survey is a primary direct link before More');
navigation_test_assert(strpos($driverNav, 'driver_stops.php') !== false, 'Stops remains reachable from More');
navigation_test_assert(strpos($navCss, '.bakery-nav--driver.bakery-nav--with-date .bakery-nav__groups') !== false && strpos($navCss, 'repeat(5, minmax(0, 1fr))') !== false, 'driver date bar keeps My Route, Date, Survey, Call HQ, and More');

$driverHqNav = navigation_test_render_nav('driver', 'call_headquarters');
navigation_test_assert(strpos($driverHqNav, 'routeDateNavToggle') === false, 'driver Call HQ navigation omits the route date toggle');
navigation_test_assert(strpos($driverHqNav, 'survey.php') !== false, 'driver Call HQ bar still includes Survey');
$driverHqGroups = '';
if (preg_match('/bakery-nav__groups">(.*?)<\/div>\s*<\/div>\s*<\/nav>/s', $driverHqNav, $driverHqMatch)) {
    $driverHqGroups = $driverHqMatch[1];
}
navigation_test_assert(substr_count($driverHqGroups, 'bakery-nav__direct') >= 4, 'driver non-date bar has Survey among primary directs');
$surveyBeforePhone = strstr($driverNav, 'bakery-nav__more-link--survey-phone', true);
navigation_test_assert($surveyBeforePhone !== false && substr_count($surveyBeforePhone, 'survey.php') === 1, 'driver More does not list Survey twice');
navigation_test_assert(strpos($driverNav, 'bakery-nav__more-link--survey-phone') !== false, 'phone route bar keeps one Survey fallback in More');

$driverToolSession = ['bakery_staff_driver_mode' => 7];
foreach (['pack_list', 'call_headquarters', 'survey', 'driver_stops'] as $driverToolPage) {
    $toolNav = navigation_test_render_nav('manager', $driverToolPage, 'full', $driverToolSession);
    navigation_test_assert(strpos($toolNav, 'bakery-nav--driver') !== false, 'manager driving as self keeps the driver bar on ' . $driverToolPage);
    navigation_test_assert(strpos($toolNav, 'bakery-nav--manager') === false, 'manager driving as self does not switch to the manager bar on ' . $driverToolPage);
}
$managerPack = navigation_test_render_nav('manager', 'pack_list');
navigation_test_assert(strpos($managerPack, 'bakery-nav--manager') !== false, 'a manager outside driver mode keeps the manager bar on pack list');
navigation_test_assert(strpos($managerPack, 'bakery-nav--driver') === false, 'a manager outside driver mode does not see the driver bar on pack list');
navigation_test_render_nav('manager', 'manager', 'full', $driverToolSession);
navigation_test_assert(empty($_SESSION['bakery_staff_driver_mode']), 'opening the manager workspace leaves driver mode');

$stopsNav = navigation_test_render_nav('driver', 'driver_stops');
navigation_test_assert(strpos($stopsNav, 'bakery-nav--driver-route') !== false, 'driver stops uses the same route chrome as My Route');
navigation_test_assert(strpos($stopsNav, 'view=route') !== false, 'driver stops Route tab returns to the route list');
navigation_test_assert(strpos($stopsNav, 'problem=1') !== false, 'driver stops Problem tab returns to the route problem sheet');
$stopsSrc = (string)file_get_contents(dirname(__DIR__) . '/driver_stops.php');
navigation_test_assert(strpos($stopsSrc, 'Generate customer QR login') === false, 'driver stops does not hard-code the English QR action');
$stopsCss = (string)file_get_contents(dirname(__DIR__) . '/css/driver_stops.css');
navigation_test_assert(substr_count($stopsCss, '-webkit-line-clamp: 2') >= 2, 'stop names and addresses wrap to two lines');
navigation_test_assert(strpos($stopsCss, 'text-overflow: ellipsis') === false, 'stop names are not truncated with an ellipsis');

$packSrc = (string)file_get_contents(dirname(__DIR__) . '/pack_list.php');
navigation_test_assert(strpos($packSrc, 'bakery_pack_list_default_date($packForDriver)') !== false, 'driver pack list defaults to today\'s sell date');
navigation_test_assert(strpos($packSrc, 'if (!$packForDriver)') !== false, 'driver pack list skips the manager command center and commit strip');
navigation_test_assert(strpos($packSrc, 'bakery_ops_exceptions_for_date') !== false, 'manager pack list still loads row actions');

echo "=== Catalog is the role allowlist ===\n";
require_once dirname(__DIR__) . '/includes/customer_portal.php';
require_once dirname(__DIR__) . '/includes/sf_baker.php';
$rootDir = dirname(__DIR__);
$exemptScripts = array_values(array_unique(array_merge(
    bakery_public_scripts(),
    bakery_diagnostic_scripts(),
    bakery_customer_portal_scripts(),
    bakery_sfb_portal_scripts(),
    bakery_sfb_community_scripts()
)));
$unresolved = [];
foreach (glob($rootDir . '/*.php') as $path) {
    $script = basename($path);
    if (in_array($script, $exemptScripts, true) || strpos($script, 'customer_portal_') === 0) {
        continue;
    }
    if (in_array($script, bakery_navigation_disabled_scripts(), true)) {
        continue;
    }
    if (bakery_navigation_roles_for_script($script) === []) {
        $unresolved[] = $script;
    }
}
navigation_test_assert($unresolved === [], 'every non-public/portal root page resolves to at least one catalog or registry role' . ($unresolved ? (': ' . implode(', ', $unresolved)) : ''));
navigation_test_assert(bakery_navigation_roles_for_script('users.php') === ['administrator'], 'User Management stays administrator-only from the catalog');
navigation_test_assert(bakery_navigation_roles_for_script('generate_invoice_simple.php') === ['administrator', 'manager'], 'simple invoice bookmark redirects for billing roles');
navigation_test_assert(bakery_navigation_roles_for_script('simple_invoice.php') === ['administrator', 'manager'], 'printable invoice bookmark redirects for billing roles');
navigation_test_assert(bakery_navigation_roles_for_script('products_new.php') === ['administrator'], 'old product editor stays administrator-only');
navigation_test_assert(bakery_navigation_roles_for_script('get_customers_no_address.php') === [], 'disabled address utility is not granted a role');
navigation_test_assert(in_array('get_customers_no_address.php', bakery_navigation_disabled_scripts(), true), 'disabled address utility is an explicit coverage exception');
navigation_test_assert(bakery_navigation_roles_for_script('planning_console.php') === ['administrator', 'manager'], 'Planning Console is administrator and manager only');
$catalogHrefs = [];
foreach (bakery_navigation_catalog() as $section) {
    foreach ($section['items'] ?? [] as $item) {
        $catalogHrefs[] = (string)($item['href'] ?? '');
    }
}
navigation_test_assert(!in_array('products_new.php', $catalogHrefs, true), 'old product editor stays off the menu');
navigation_test_assert(!in_array('get_customers_no_address.php', $catalogHrefs, true), 'disabled address utility stays off the menu');
navigation_test_assert(!in_array('generate_invoice_simple.php', $catalogHrefs, true), 'quarantined invoice generator stays off the menu');
navigation_test_assert(!in_array('simple_invoice.php', $catalogHrefs, true), 'quarantined printable invoice stays off the menu');
navigation_test_assert(in_array('baker_mix.php', bakery_navigation_scripts_for_role('baker'), true), 'catalog grants bakers Mix Today');
navigation_test_assert(!in_array('daily_orders.php', bakery_navigation_scripts_for_role('driver'), true), 'catalog does not grant drivers Daily Orders');

$moduleGuideSrc = file_get_contents($rootDir . '/module_guide.php');
navigation_test_assert(strpos($moduleGuideSrc, 'Mix Today') !== false, 'module guide baker blurb includes Mix Today');
$accessGuideSrc = file_get_contents($rootDir . '/docs/MODULE_ACCESS_GUIDE.md');
navigation_test_assert(strpos($accessGuideSrc, 'Mix Today') !== false, 'MODULE_ACCESS_GUIDE documents Mix Today for bakers');

navigation_test_assert(bakery_admin_workspace_mode_allows('full', 'billing_center.php'), 'full admin mode keeps every screen');
navigation_test_assert(bakery_admin_workspace_mode_allows('driver', 'route_manager.php'), 'driver manager mode keeps the route board');
navigation_test_assert(bakery_admin_workspace_mode_allows('driver', 'driver_assignment.php'), 'driver manager mode keeps route planning');
navigation_test_assert(bakery_admin_workspace_mode_allows('driver', 'complete_delivery.php'), 'driver manager mode keeps delivery confirmation');
navigation_test_assert(!bakery_admin_workspace_mode_allows('driver', 'billing_center.php'), 'driver manager mode strips billing');
navigation_test_assert(!bakery_admin_workspace_mode_allows('driver', 'production_center.php'), 'driver manager mode strips the bake hub');
navigation_test_assert(bakery_admin_workspace_mode_allows('production', 'standing_orders_manager.php'), 'production manager mode keeps standing orders');
navigation_test_assert(bakery_admin_workspace_mode_allows('production', 'daily_orders.php'), 'production manager mode keeps daily orders');
navigation_test_assert(bakery_admin_workspace_mode_allows('production', 'production_center.php'), 'production manager mode keeps the bake hub');
navigation_test_assert(!bakery_admin_workspace_mode_allows('production', 'route_manager.php'), 'production manager mode strips the route board');
navigation_test_assert(!bakery_admin_workspace_mode_allows('production', 'billing_center.php'), 'production manager mode strips billing');
navigation_test_assert(bakery_admin_workspace_mode_home('driver') === 'delivery_manager.php', 'driver manager mode opens on the Delivery Manager');
navigation_test_assert(bakery_admin_workspace_mode_allows('driver', 'route_manager.php'), 'driver manager mode still keeps the route board');
navigation_test_assert(bakery_admin_workspace_mode_home('production') === 'standing_orders_manager.php', 'production manager mode opens on standing orders');
// F04/F35/F79: focused modes keep the steps their own screens link to.
navigation_test_assert(bakery_admin_workspace_mode_allows('production', 'daily_run.php'), 'production manager mode can confirm demand on the Daily Run');
navigation_test_assert(bakery_admin_workspace_mode_allows('driver', 'daily_orders.php'), 'driver manager mode can open the dated order from Driver Assignment');
navigation_test_assert(bakery_admin_workspace_mode_allows('production', 'upload_shop_photo.php'), 'production manager mode can save a store photo from the Photo button');
navigation_test_assert(in_array('driver.php', array_column(bakery_admin_workspace_mode_shortcuts('driver'), 'href'), true), 'driver manager shortcut opens My Route without the driver picker');
navigation_test_assert(!in_array('driver.php?change_driver=1', array_column(bakery_admin_workspace_mode_shortcuts('driver'), 'href'), true), 'driver manager shortcut no longer forces Change driver');
// F06: bakers who open the ops dashboard land on their own home.
$bakerBypass = (string)bakery_ops_index_bypass_home('baker');
navigation_test_assert(strpos($bakerBypass, 'baker_day.php') === 0 || strpos($bakerBypass, 'production.php') === 0, 'bakers hitting the ops dashboard land on their home');
navigation_test_assert(bakery_ops_index_bypass_home('manager') === null, 'managers keep the ops dashboard');
navigation_test_assert(bakery_ops_index_bypass_home('driver') === null, 'drivers are not bounced off the ops dashboard by this helper');

$driverModeNav = navigation_test_render_nav('administrator', 'route_manager', 'driver');
navigation_test_assert(strpos($driverModeNav, 'name="bakery_admin_mode"') !== false, 'administrator navigation can switch workspace mode');
navigation_test_assert(strpos($driverModeNav, 'value="driver"') !== false, 'driver manager mode is one of the switches');
navigation_test_assert(strpos($driverModeNav, 'billing_center.php') === false, 'driver manager navigation hides billing');
navigation_test_assert(strpos($driverModeNav, 'production_center.php') === false, 'driver manager navigation hides the bake hub');
navigation_test_assert(strpos($driverModeNav, 'route_manager.php') !== false, 'driver manager navigation keeps the route board');
navigation_test_assert(strpos($driverModeNav, 'delivery_manager_review.php') !== false, 'driver manager bar keeps delivery review');
navigation_test_assert(strpos($driverModeNav, 'driver.php?change_driver=1') !== false, 'driver manager bar keeps my route');
navigation_test_assert(strpos($driverModeNav, 'text_comms.php"') === false, 'driver manager navigation drops the full text center');
navigation_test_assert(strpos($driverModeNav, 'text_comms.php?view=surveys') !== false, 'driver manager navigation keeps Survey Center');
navigation_test_assert(strpos($driverModeNav, 'map.php') !== false, 'driver manager still links the map under More');
navigation_test_assert(strpos($driverModeNav, 'drivers.php') !== false, 'driver manager still links driver records under More');
navigation_test_assert(substr_count($driverModeNav, '<details class="bakery-nav__group') === 2, 'driver manager menu is Today plus More');
navigation_test_assert(strpos($driverModeNav, 'bakery-nav__group--mode_focus') !== false, 'driver manager keeps Today for the phone menu');
navigation_test_assert(strpos($navCss, '.bakery-nav__group--mode_focus') !== false, 'wide screens hide Today because the bar already shows it');
navigation_test_assert(bakery_admin_workspace_mode_allows('driver', 'map.php'), 'hiding the map from the bar does not close the page');

$productionModeNav = navigation_test_render_nav('administrator', 'standing_orders_manager', 'production');
navigation_test_assert(strpos($productionModeNav, 'standing_orders_manager.php') !== false, 'production manager navigation keeps standing orders');
navigation_test_assert(strpos($productionModeNav, 'daily_orders.php') !== false, 'production manager navigation keeps daily orders');
navigation_test_assert(strpos($productionModeNav, 'production_manager.php') !== false, 'production manager bar keeps the dough board');
navigation_test_assert(strpos($productionModeNav, 'production_center.php') !== false, 'production manager bar keeps the bake hub');
navigation_test_assert(strpos($productionModeNav, 'pack_list.php') !== false, 'production manager bar keeps packing');
navigation_test_assert(strpos($productionModeNav, 'ingredient_requirements.php') !== false, 'production manager still links the ingredient planner under More');
navigation_test_assert(strpos($productionModeNav, 'special_orders.php') !== false, 'production manager still links special orders under More');
navigation_test_assert(strpos($productionModeNav, 'route_manager.php') === false, 'production manager navigation hides the route board');
navigation_test_assert(strpos($productionModeNav, 'users.php') === false, 'production manager navigation hides staff admin');
navigation_test_assert(substr_count($productionModeNav, '<details class="bakery-nav__group') === 2, 'production manager menu is Today plus More');
navigation_test_assert(bakery_admin_workspace_mode_allows('production', 'ingredient_requirements.php'), 'hiding the ingredient planner from the bar does not close the page');

$fullModeNav = navigation_test_render_nav('administrator', 'index', 'full');
navigation_test_assert(substr_count($fullModeNav, '<details class="bakery-nav__group') > 3, 'full admin keeps the grouped menu');

$managerWithMode = navigation_test_render_nav('manager', 'manager', 'driver');
navigation_test_assert(strpos($managerWithMode, 'name="bakery_admin_mode"') === false, 'manager navigation does not offer admin workspace modes');

// #233: every menu stays inside the screen; the long admin menu can be searched.
$menusJs = (string)file_get_contents(dirname(__DIR__) . '/includes/nav_menus.js');
$navCssAll = (string)file_get_contents(dirname(__DIR__) . '/css/nav.css');
navigation_test_assert(strpos($fullModeNav, 'data-nav-find-input') !== false, 'admin menu has Find a page');
navigation_test_assert(strpos($fullModeNav, 'includes/nav_menus.js') !== false && strpos($managerNav, 'includes/nav_menus.js') !== false, 'staff menus load nav_menus.js');
navigation_test_assert(strpos($fullModeNav, 'bakery-nav__panel--wide') !== false, 'admin groups with more than eight pages open wide');
navigation_test_assert(preg_match('/class="bakery-nav__panel[^"]*" data-nav-popover/', $fullModeNav) === 1, 'admin dropdown panels are fitted to the screen');
navigation_test_assert(strpos($managerNav, 'bakery-nav__more-sheet bakery-nav__more-sheet--manager" data-nav-popover') !== false, 'manager More is fitted to the screen');
navigation_test_assert(substr_count($managerNav, 'class="bakery-nav__more-column"') === 4, 'manager More shows one column per tool group (Orders and customers added, F31)');
foreach (['sales_home.php', 'leads.php?view=pipeline', 'customers.php', 'customer_pricing.php', 'standing_orders_manager.php'] as $managerMoreHref) {
    navigation_test_assert(strpos($managerNav, $managerMoreHref) !== false, 'manager More links ' . $managerMoreHref);
}
navigation_test_assert(strpos($managerNav, 'billing_center.php') === false, 'manager More still leaves out the Billing Center');
navigation_test_assert(strpos($menusJs, '--nav-pop-max') !== false && strpos($menusJs, '--sf-nav-bottom') !== false, 'nav_menus.js measures the room left on screen');
navigation_test_assert(preg_match('/\.bakery-nav--ops \.bakery-nav__panel \{[^}]*max-height:\s*var\(--nav-pop-max[^}]*overflow-y:\s*auto/s', $navCssAll) === 1, 'admin dropdown panels scroll inside the screen');
navigation_test_assert(preg_match('/\.bakery-nav--manager \.bakery-nav__more-sheet \{[^}]*max-height:\s*var\(--nav-pop-max/s', $navCssAll) === 1, 'manager More scrolls inside the screen');

exit($failed === 0 ? 0 : 1);
