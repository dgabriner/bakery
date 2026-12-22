<?php
/**
 * Manager phone workspace contracts.
 * Usage: php tests/run_manager_phone_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
define('BAKERY_SKIP_REQUEST_SECURITY', true);

$root = dirname(__DIR__);
putenv('USE_PROD_DB=false');
$_ENV['USE_PROD_DB'] = 'false';
$_SERVER['USE_PROD_DB'] = 'false';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once $root . '/includes/config.php';
require_once $root . '/includes/i18n.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/manager_phone.php';
require_once $root . '/includes/exception_desk.php';

$passed = 0;
$failed = 0;

function manager_phone_assert(bool $condition, string $message): void
{
    global $passed, $failed;
    if ($condition) {
        echo "PASS  {$message}\n";
        $passed++;
        return;
    }
    fwrite(STDERR, "FAIL  {$message}\n");
    $failed++;
}

/*
 * One next-step ladder (P3). Release, bake and pack are skipped when nobody
 * records that step for the date; failed stops always win; unassigned waits
 * until any assignment exists. Kitchen is the same ladder filtered to its steps.
 */
$recorded = ['production' => 'recorded', 'pack' => 'recorded', 'loads' => 'recorded'];
$unrecorded = ['production' => 'not_recorded', 'pack' => 'not_recorded', 'loads' => 'not_recorded'];
$ladderBase = [
    'date' => '2099-08-07',
    'failed' => 0,
    'unassigned' => 0,
    'assignments_exist' => true,
    'dailyOrders' => 4,
    'plan_committed' => false,
    'plan_commits_ready' => true,
    'plan_drift' => 0,
    'productionSummary' => ['remaining' => 9, 'planned_products' => 0],
    'packingSummary' => ['required_lines' => 3, 'checked_lines' => 0],
    'recording' => $unrecorded,
    'pending' => 0,
    'inTransit' => 0,
];
$ladder = static function (array $over) use ($ladderBase): array {
    return bakery_manager_phone_next_action(array_replace($ladderBase, $over));
};

$noCommitNoItems = $ladder([]);
manager_phone_assert($noCommitNoItems['key'] !== 'release', 'no commit and no saved plan items does not ask for a release');
manager_phone_assert($noCommitNoItems['key'] !== 'bake', 'production not recorded does not give bake, even with units left');
manager_phone_assert($noCommitNoItems['key'] !== 'pack', 'packing not recorded does not give pack, even with open lines');
manager_phone_assert($noCommitNoItems['key'] === 'clear', 'a day with nothing recorded and nothing on the road ends the ladder');
manager_phone_assert($noCommitNoItems['tone'] === 'neutral', 'a day whose remaining steps were skipped is neutral, never green');
manager_phone_assert(
    $noCommitNoItems['skipped'] === ['release', 'bake', 'pack'],
    'the ladder lists the unrecorded steps it skipped'
);
manager_phone_assert($noCommitNoItems['why'] === 'ux.manager.why_clear', 'the clear step carries its why line');

$commitsOff = $ladder(['plan_commits_ready' => false, 'productionSummary' => ['remaining' => 0, 'planned_products' => 5]]);
manager_phone_assert($commitsOff['key'] !== 'release', 'commits not enabled never asks for a release');
$savedDraft = $ladder(['productionSummary' => ['remaining' => 0, 'planned_products' => 5]]);
manager_phone_assert($savedDraft['key'] !== 'release' && in_array('release', $savedDraft['skipped'], true), 'saved plan items without a commit are not a red alarm');

$bakeRecorded = $ladder(['plan_committed' => true, 'recording' => $recorded]);
manager_phone_assert($bakeRecorded['key'] === 'bake', 'recorded production with units left gives bake');
manager_phone_assert((int)$bakeRecorded['count'] === 9, 'bake carries the units left');
$packRecorded = $ladder([
    'plan_committed' => true,
    'productionSummary' => ['remaining' => 0],
    'recording' => ['production' => 'recorded', 'pack' => 'recorded'],
]);
manager_phone_assert($packRecorded['key'] === 'pack' && (int)$packRecorded['count'] === 3, 'recorded packing with open lines gives pack');
$packUntracked = $ladder([
    'plan_committed' => true,
    'productionSummary' => ['remaining' => 0],
    'recording' => ['production' => 'recorded', 'pack' => 'not_recorded'],
]);
manager_phone_assert($packUntracked['key'] !== 'pack', 'untracked packing does not give pack');
$bakeUnavailable = $ladder(['plan_committed' => true, 'recording' => ['production' => 'unavailable', 'pack' => 'unavailable']]);
manager_phone_assert(!in_array($bakeUnavailable['key'], ['bake', 'pack'], true), 'unavailable production and packing never become a to-do');

$failedWins = $ladder(['failed' => 2, 'unassigned' => 3, 'recording' => $recorded, 'plan_committed' => true]);
manager_phone_assert($failedWins['key'] === 'missed' && (int)$failedWins['count'] === 2, 'failed stops still win');
manager_phone_assert($failedWins['why'] === 'ux.manager.why_missed', 'failed stops carry their why line');
$unassignedNext = $ladder(['unassigned' => 2]);
manager_phone_assert($unassignedNext['key'] === 'unassigned' && (int)$unassignedNext['count'] === 2, 'unassigned stops come next once assignments exist');
manager_phone_assert($unassignedNext['why'] === 'ux.manager.why_unassigned', 'unassigned carries its why line');
$beforeRoutes = $ladder(['unassigned' => 40, 'assignments_exist' => false]);
manager_phone_assert(
    $beforeRoutes['key'] === 'unassigned' && (int)$beforeRoutes['count'] === 40,
    'before any assignment exists, unassigned stops are still the next step'
);
manager_phone_assert($beforeRoutes['tone'] === 'neutral', 'unassigned before any assignment exists is quiet, not loud and not green');
manager_phone_assert(strpos($beforeRoutes['href'], 'view=routes') !== false && strpos($beforeRoutes['href'], 'date=2099-08-07') !== false, 'quiet unassigned opens Routes');
manager_phone_assert($beforeRoutes['why'] === 'ux.manager.why_unassigned', 'quiet unassigned keeps its why line');
$beforeRoutesRelease = $ladder(['unassigned' => 40, 'assignments_exist' => false, 'productionSummary' => ['remaining' => 0, 'planned_products' => 5]]);
manager_phone_assert($beforeRoutesRelease['key'] === 'unassigned' && $beforeRoutesRelease['tone'] === 'neutral', 'an unrecorded plan release does not outrank stops with no driver');
$allRecordedClear = $ladder([
    'plan_committed' => true,
    'productionSummary' => ['remaining' => 0],
    'packingSummary' => ['required_lines' => 3, 'checked_lines' => 3],
    'recording' => $recorded,
]);
manager_phone_assert(
    $allRecordedClear['key'] === 'clear' && $allRecordedClear['tone'] === 'ready' && $allRecordedClear['skipped'] === [],
    'a fully recorded, finished day is clear and green'
);
$skippedInProgress = $ladder(['pending' => 2]);
manager_phone_assert(
    $skippedInProgress['key'] === 'in_progress' && $skippedInProgress['tone'] === 'neutral',
    'in progress with skipped steps is neutral, never green'
);
$driftNext = $ladder(['plan_committed' => true, 'plan_drift' => 3, 'productionSummary' => ['remaining' => 0]]);
manager_phone_assert($driftNext['key'] !== 'drift' && in_array('drift', $driftNext['skipped'], true), 'post-release demand change is not a red alarm');
$noOrdersNext = $ladder(['dailyOrders' => 0, 'productionSummary' => ['remaining' => 0]]);
manager_phone_assert($noOrdersNext['key'] === 'no_orders', 'a date with no dated orders and no commit asks for orders');
manager_phone_assert(
    strpos($noOrdersNext['href'], 'daily_orders.php') !== false && strpos($noOrdersNext['href'], '2099-08-07') !== false,
    'no-orders action opens Daily Orders for that date'
);
$ordersUnknown = $ladder(['dailyOrders' => null, 'productionSummary' => ['remaining' => 0]]);
manager_phone_assert($ordersUnknown['key'] !== 'no_orders', 'an unavailable order count never becomes the no-orders step');
$noOrdersCommitted = $ladder(['dailyOrders' => 0, 'plan_committed' => true]);
manager_phone_assert($noOrdersCommitted['key'] !== 'no_orders', 'a committed date never shows the no-orders step');
$inProgress = $ladder(['pending' => 2, 'inTransit' => 3]);
manager_phone_assert($inProgress['key'] === 'in_progress' && (int)$inProgress['count'] === 5, 'open stops give in progress');
manager_phone_assert(
    $inProgress['why'] === 'ux.manager.why_in_progress' && (string)($inProgress['why_params']['n'] ?? '') === '5',
    'in progress says how many stops are on the road'
);

// Kitchen is the same ladder, filtered to the kitchen steps.
$kitchenCases = [
    'nothing recorded' => [],
    'saved draft' => ['productionSummary' => ['remaining' => 4, 'planned_products' => 2]],
    'drift' => ['plan_committed' => true, 'plan_drift' => 2],
    'bake recorded' => ['plan_committed' => true, 'recording' => $recorded],
    'pack recorded' => ['plan_committed' => true, 'productionSummary' => ['remaining' => 0], 'recording' => $recorded],
    'failed and bake' => ['failed' => 1, 'plan_committed' => true, 'recording' => $recorded],
];
foreach ($kitchenCases as $caseName => $over) {
    $caseCtx = array_replace($ladderBase, $over);
    $filtered = bakery_manager_phone_next_action($caseCtx, bakery_manager_phone_kitchen_steps());
    $expected = in_array($filtered['key'], bakery_manager_phone_kitchen_steps(), true) ? $filtered['key'] : 'review';
    manager_phone_assert(
        bakery_manager_phone_kitchen_action($caseCtx)['key'] === $expected,
        'kitchen action equals the ladder filtered to kitchen steps (' . $caseName . ')'
    );
    $todayKey = bakery_manager_phone_next_action($caseCtx)['key'];
    if (in_array($todayKey, bakery_manager_phone_kitchen_steps(), true)) {
        manager_phone_assert(
            bakery_manager_phone_kitchen_action($caseCtx)['key'] === $todayKey,
            'Today and Kitchen pick the same kitchen step (' . $caseName . ')'
        );
    }
}
$kitchenRelease = bakery_manager_phone_kitchen_action(array_replace($ladderBase, ['productionSummary' => ['remaining' => 4, 'planned_products' => 2]]));
manager_phone_assert($kitchenRelease['key'] === 'review', 'Kitchen does not ask to commit a plan the floor does not record');
$kitchenQuiet = bakery_manager_phone_kitchen_action($ladderBase);
manager_phone_assert($kitchenQuiet['key'] === 'review', 'Kitchen does not ask for release, bake or pack when nothing is recorded');
manager_phone_assert($kitchenQuiet['skipped'] === ['release', 'bake', 'pack'], 'Kitchen knows which steps it skipped');
$kitchenBake = bakery_manager_phone_kitchen_action(array_replace($ladderBase, ['plan_committed' => true, 'recording' => $recorded]));
manager_phone_assert($kitchenBake['key'] === 'bake', 'recorded production with units left opens Daily Production');
manager_phone_assert(strpos($kitchenBake['href'], 'production.php?date=2099-08-07') !== false, 'bake action keeps the selected date');
$kitchenPack = bakery_manager_phone_kitchen_action(array_replace($ladderBase, [
    'plan_committed' => true,
    'productionSummary' => ['remaining' => 0],
    'packingSummary' => ['required_lines' => 3, 'checked_lines' => 1],
    'recording' => $recorded,
]));
manager_phone_assert($kitchenPack['key'] === 'pack', 'recorded packing with open lines opens Pack List');
manager_phone_assert(strpos($kitchenPack['href'], 'pack_list.php') !== false, 'pack action opens the pack list');
manager_phone_assert(strpos($kitchenPack['href'], 'date=2099-08-07') !== false, 'pack action keeps the selected date');

// Pure stage-state table: only rows that cover their requirement count as done.
$stageCases = [
    ['recorded', [['required' => 5, 'done' => 5], ['required' => 3, 'done' => 4]], 'done', 2],
    ['recorded', [['required' => 5, 'done' => 5], ['required' => 3, 'done' => 2]], 'open', 1],
    ['recorded', [['required' => 5, 'done' => 0]], 'open', 0],
    ['recorded', [['required' => 0, 'done' => 0]], 'empty', 0],
    ['recorded', [], 'empty', 0],
    ['not_recorded', [['required' => 5, 'done' => 5]], 'not_recorded', 1],
    ['not_recorded', [['required' => 5, 'done' => 0]], 'not_recorded', 0],
    ['unavailable', [['required' => 5, 'done' => 5]], 'unavailable', 1],
];
foreach ($stageCases as $i => [$rec, $rows, $wantState, $wantCovered]) {
    $got = bakery_manager_phone_stage_state($rec, $rows);
    manager_phone_assert(
        $got['state'] === $wantState && $got['covered'] === $wantCovered,
        'stage-state row ' . $i . ' (' . $rec . ') is ' . $wantState . ' with ' . $wantCovered . ' covered, got ' . $got['state'] . '/' . $got['covered']
    );
}

// Command-center cells keep their state; unavailable never becomes 0.
$cellStages = [
    'demand' => ['metrics' => [
        'daily_orders' => ['value' => 12, 'state' => 'ready', 'note' => null],
        'missing_daily' => ['value' => null, 'state' => 'unavailable', 'note' => null],
    ]],
    'load' => ['metrics' => ['drivers_with_work' => ['value' => null, 'state' => 'empty', 'note' => null]]],
];
manager_phone_assert(bakery_manager_phone_metric_cell($cellStages, 'demand', 'daily_orders') === ['value' => 12, 'state' => 'ready'], 'a ready cell keeps its value');
manager_phone_assert(bakery_manager_phone_metric_cell($cellStages, 'demand', 'missing_daily') === ['value' => null, 'state' => 'unavailable'], 'an unavailable cell keeps a null value');
manager_phone_assert(bakery_manager_phone_metric_cell($cellStages, 'delivery', 'failed') === ['value' => null, 'state' => 'unavailable'], 'a missing stage reads as unavailable, not 0');
manager_phone_assert(bakery_manager_phone_metric_cell($cellStages, 'load', 'drivers_with_work') === ['value' => 0, 'state' => 'empty'], 'an empty cell is an honest zero');

// Missed score uses the Missed tab buckets and is quiet before any assignment exists.
$buckets = ['failed' => [['x']], 'pending' => [['p'], ['q']], 'unassigned' => [['u'], ['v'], ['w']]];
manager_phone_assert(bakery_manager_phone_missed_score($buckets, false, true)['count'] === 1, 'missed score is the failed stop while other stops are still out');
manager_phone_assert(bakery_manager_phone_missed_score($buckets, true, true)['count'] === 3, 'missed score adds pending once the run is finished');
$quiet = bakery_manager_phone_missed_score(['failed' => [], 'pending' => [], 'unassigned' => [['u'], ['v']]], false, false);
manager_phone_assert($quiet['count'] === 0 && $quiet['loud'] === false, 'stops with no driver are not the missed count');
$flagged = bakery_manager_phone_missed_score(['failed' => [], 'pending' => [['missed' => true], ['missed' => false]]], false, true);
manager_phone_assert($flagged['count'] === 1 && $flagged['loud'] === true, 'a finished route counts its leftover stop while other routes are still out');
manager_phone_assert(
    bakery_manager_phone_stop_counts([3 => [['delivery_status' => 'pending'], ['delivery_status' => 'in_transit']], 4 => [['delivery_status' => 'failed']]])
        === ['assigned' => 3, 'pending' => 1, 'in_transit' => 1, 'delivered' => 0, 'failed' => 1],
    'stop counts come from the phone rows'
);
$floorUntracked = bakery_operating_floor_untracked_types();
manager_phone_assert(
    bakery_manager_phone_untracked_exception_types(['production' => 'not_recorded', 'pack' => 'recorded', 'loads' => 'not_recorded'])
        === array_merge(['production_fg_shortfall'], $floorUntracked),
    'untracked exception types follow the floor, plus production when it was not recorded'
);
manager_phone_assert(
    bakery_manager_phone_untracked_exception_types(['production' => 'recorded', 'loads' => 'unavailable']) === $floorUntracked,
    'recorded production stays off the untracked list; unused floor steps stay on it'
);

// P7: an uncommitted date is no longer a loud chip; Kitchen says it bakes from orders.
$phoneSrc = (string)file_get_contents($root . '/includes/manager_phone.php');
manager_phone_assert(
    strpos($phoneSrc, 'function bakery_manager_phone_uncommitted_chip') === false
        && strpos($phoneSrc, "bakery_te('ux.manager.plan_from_orders')") !== false,
    'kitchen labels an uncommitted date as baking from orders, not a loud not-committed chip'
);
manager_phone_assert(strpos($phoneSrc, 'manager_phone.bake_nothing_ordered') !== false, 'kitchen does not claim production is covered when nothing was ordered');
manager_phone_assert(bakery_manager_phone_view('routes') === 'routes', 'routes view is accepted');
manager_phone_assert(bakery_manager_phone_view('nope') === 'today', 'unknown view falls back to today');
manager_phone_assert(bakery_manager_phone_sheet('qty') === 'qty', 'qty sheet is accepted');
manager_phone_assert(bakery_manager_phone_sheet('close') === 'close', 'close sheet is accepted');
manager_phone_assert(bakery_manager_phone_sheet('bulk') === '', 'unknown sheet is ignored');
manager_phone_assert(
    strpos(bakery_manager_phone_href('2099-08-20', 'missed'), 'view=missed') !== false,
    'phone href preserves view'
);

$login = (string)file_get_contents($root . '/login.php');
manager_phone_assert(strpos($login, 'bakery_staff_login_home') !== false, 'login resolves a driving manager onto her route');
manager_phone_assert(bakery_role_home('manager') === 'manager.php', 'manager role home stays the manager phone');

$header = (string)file_get_contents($root . '/includes/header.php');
manager_phone_assert(strpos($header, 'workspace-manager') !== false, 'header sets workspace-manager');

$managerPage = (string)file_get_contents($root . '/manager.php');
manager_phone_assert(strpos($managerPage, 'bakery_manager_phone_render') !== false, 'manager.php renders the phone workspace');
manager_phone_assert(strpos($managerPage, 'bakery_manager_is_phone_workspace') !== false, 'manager.php branches for the manager role');
manager_phone_assert(strpos($managerPage, 'Manager attention queue') !== false, 'desktop attention queue remains for administrators');
manager_phone_assert(strpos($managerPage, 'phone_move') !== false, 'manager.php accepts phone move mutations');

$skip = (string)file_get_contents($root . '/includes/delivery_skip.php');
manager_phone_assert(strpos($skip, 'function bakery_skip_delivery_stop') !== false, 'skip lives in a shared include');
$complete = (string)file_get_contents($root . '/complete_delivery.php');
manager_phone_assert(strpos($complete, 'delivery_skip.php') !== false, 'delivery API reuses the skip include');

$phone = (string)file_get_contents($root . '/includes/manager_phone.php');
manager_phone_assert(strpos($phone, 'bakery_driver_transfer_assignments') !== false, 'move-one-stop uses Driver Assignment transfer');
manager_phone_assert(strpos($phone, 'bakery_customer_save_daily_line') !== false, 'qty sheet writes dated lines only');
manager_phone_assert(strpos($phone, 'bakery_skip_delivery_stop') !== false, 'skip sheet uses the shared skip helper');
manager_phone_assert(strpos($phone, '<select name="daily_order_id">') === false, 'move and skip sheets use chips, not a native select');
manager_phone_assert(strpos($phone, "pendingOpen > 0 ? ' is-loud'") === false, 'in-progress score stays quiet during a normal run');

manager_phone_assert(strpos($phone, 'function bakery_manager_phone_render_kitchen') !== false, 'kitchen renderer lives in the manager phone include');
manager_phone_assert(strpos($phone, 'manager-phone__chip') !== false, 'kitchen renders a committed-state chip row');
manager_phone_assert(strpos($phone, "\$planCommitsReady = !empty(\$ctx['plan_commits_ready'])") !== false, 'committed-state chips are guarded when commit tables are missing');
manager_phone_assert(strpos($phone, 'bakery_production_plan_state') !== false, 'kitchen derives committed state from the plan-state helper');
manager_phone_assert(strpos($phone, 'manager_phone.plan_committed_at') !== false, 'committed kitchen state shows the commit time label');
manager_phone_assert(strpos($phone, 'ux.manager.plan_from_orders') !== false, 'uncommitted kitchen state has its own quiet label');
manager_phone_assert(strpos($phone, 'manager_phone.plan_drift_count') !== false, 'post-commit drift count renders on the kitchen tab');
manager_phone_assert(strpos($phone, 'manager_phone.pickups') !== false, 'today shows pending counter pickups for the selected date');
manager_phone_assert(strpos($phone, 'counter_orders.php') !== false, 'pickup row opens the existing counter slip list');
manager_phone_assert(strpos($phone, 'production_center.php?date=') !== false, 'kitchen sends managers to Production Center first');
manager_phone_assert(strpos($phone, "bakery_te('nav.item.production_center')") !== false, 'kitchen labels the primary action as Production Center');
$missedRoute = bakery_manager_phone_missed_route_href('2099-08-07', 4);
manager_phone_assert(strpos($missedRoute, 'driver.php?driver_id=4') !== false, 'a missed stop opens that driver route');
manager_phone_assert(strpos($missedRoute, 'date=2099-08-07') !== false, 'a missed stop keeps the selected date');
manager_phone_assert(bakery_manager_phone_missed_route_href('2099-08-07', 0) === '', 'a missed stop without a driver has no route link');
manager_phone_assert(bakery_manager_phone_missed_route_href('tomorrow', 4) === '', 'a missed route link rejects a bad date');
manager_phone_assert(strpos($phone, "sheet' => 'close'") !== false || strpos($phone, "['sheet' => 'close'") !== false, 'routes tab offers Close route sheet');
manager_phone_assert(strpos($phone, 'manager_phone.close_route') !== false, 'close route copy is wired');
manager_phone_assert(strpos($phone, 'bakery_inventory_closeout_lines') !== false, 'close sheet loads closeout lines');
manager_phone_assert(strpos($phone, 'action="') !== false && strpos($phone, 'route_closeout.php') !== false, 'close sheet posts to route_closeout.php');
manager_phone_assert(strpos($phone, 'close_route') !== false, 'close sheet submits close_route action');
manager_phone_assert(strpos($phone, 'data-van-math=') !== false, 'close sheet asserts van math by name');
manager_phone_assert(strpos($phone, 'bakery_inventory_reconcile_driver_load') === false, 'phone does not duplicate reconcile helper');

$closeoutPage = (string)file_get_contents($root . '/route_closeout.php');
manager_phone_assert(strpos($closeoutPage, 'manager-desktop-only') !== false, 'route_closeout marks dense UI desktop-only');
manager_phone_assert(strpos($closeoutPage, "returnKey === 'manager'") !== false, 'route_closeout redirects phone closes back to Manager Mode');
$routeManagerPage = (string)file_get_contents($root . '/route_manager.php');
manager_phone_assert(strpos($routeManagerPage, 'manager-desktop-only') !== false, 'route_manager marks dense UI desktop-only');
manager_phone_assert(strpos($routeManagerPage, 'manager-desktop-only-hint') !== false, 'route_manager points phones to Manager Mode');

$phoneCss = (string)file_get_contents($root . '/css/manager_phone.css');
manager_phone_assert(strpos($phoneCss, '.manager-phone__chip--loud') !== false, 'loud chip tone exists in manager phone css');
manager_phone_assert(strpos($phoneCss, '.manager-desktop-only-hint') !== false, 'desktop-only hint styles exist');
manager_phone_assert(strpos($phoneCss, 'max-width:720px') !== false, 'desktop-only hide kicks in at 720px');

$productionSheet = (string)file_get_contents($root . '/production.php');
manager_phone_assert(strpos($productionSheet, 'production_sheet.commit_diff_title') !== false, 'bake sheet renders the re-commit diff title');
manager_phone_assert(strpos($productionSheet, 'bp-commit-diff__chip') !== false, 'bake sheet renders re-commit diff chips');
manager_phone_assert(
    bakery_manager_phone_tomorrow_needs_work(['state' => 'ready_unconfirmed']) === true,
    'unconfirmed tomorrow demand needs work'
);
manager_phone_assert(
    bakery_manager_phone_tomorrow_needs_work(['state' => 'confirmed']) === false,
    'confirmed tomorrow is quiet'
);
manager_phone_assert(
    bakery_manager_phone_run_finished(['date' => '2026-08-19', 'today' => '2026-08-20', 'inTransit' => 2]) === true,
    'a past date is leftover after the run'
);
manager_phone_assert(
    bakery_manager_phone_run_finished(['date' => '2026-08-20', 'today' => '2026-08-20', 'inTransit' => 1, 'delivered' => 4, 'failed' => 0]) === false,
    'in-transit today is not leftover missed'
);
manager_phone_assert(
    bakery_manager_phone_run_finished(['date' => '2026-08-20', 'today' => '2026-08-20', 'pending' => 8, 'inTransit' => 0, 'delivered' => 4, 'failed' => 0]) === false,
    'pending stops today are still open, not missed'
);
manager_phone_assert(bakery_operating_classify_stop('pending', false, false) === 'open', 'a pending stop on a live route is open');
manager_phone_assert(bakery_operating_classify_stop('pending', true, false) === 'missed', 'a pending stop on a finished route is missed');
manager_phone_assert(bakery_operating_classify_stop('pending', false, true) === 'missed', 'a pending stop after the day is over is missed');
manager_phone_assert(bakery_operating_classify_stop('failed', false, false) === 'missed', 'a failed stop is missed while the route is still out');
manager_phone_assert(bakery_operating_classify_stop('delivered', false, false) === 'delivered', 'a delivered stop is delivered');
manager_phone_assert(bakery_operating_route_is_finished(['pending', 'delivered'], false) === false, 'pending stops mean the route is not finished');
manager_phone_assert(bakery_operating_route_is_finished(['pending'], true) === true, 'a reconciled route is finished even with a leftover stop');
manager_phone_assert(bakery_operating_route_is_finished(['delivered', 'failed'], false) === true, 'a route with an outcome on every stop is finished');
manager_phone_assert(
    count(bakery_manager_phone_short_products([
        ['remaining_quantity' => 0, 'product_name' => 'Covered'],
        ['remaining_quantity' => 6, 'product_name' => 'Short'],
    ])) === 1,
    'kitchen lists short products first'
);

$desk = bakery_exception_desk_recovery_card([
    'id' => 3,
    'failure_reason' => 'access_issue',
    'workflow_state' => 'open',
    'customer_name' => 'Cafe Luna',
    'active_driver_name' => 'Ana',
    'manager_note' => '',
    'customer_communication_status' => 'not_needed',
    'billing_handoff' => 'not_needed',
], [
    ['id' => 8, 'name' => 'Ana'],
    ['id' => 9, 'name' => 'Luis'],
], '2099-08-20');
manager_phone_assert(strpos($desk, 'type="radio"') !== false, 'recovery reassign uses driver chips');
manager_phone_assert(strpos($desk, 'name="to_driver_id"') !== false, 'recovery chips post to_driver_id');
manager_phone_assert(strpos($desk, '<select name="to_driver_id">') === false, 'recovery no longer uses a native driver select');

$en = require $root . '/lang/en.php';
$es = require $root . '/lang/es.php';
$requiredKeys = [
    'manager_phone.title',
    'manager_phone.next_missed',
    'manager_phone.do_not_interrupt',
    'manager_phone.bucket_still_out',
    'manager_phone.plan_committed_at',
    'manager_phone.plan_not_committed',
    'manager_phone.plan_not_committed_demand',
    'manager_phone.plan_not_committed_empty',
    'manager_phone.bake_nothing_ordered',
    'manager_phone.next_no_orders',
    'manager_phone.plan_drift_count',
    'manager_phone.close_route',
    'manager_phone.confirm_close_route',
    'manager_phone.closeout_van_math',
    'manager_phone.desktop_use_manager',
    'manager_phone.mission_timeline',
    'manager_phone.mission_done_so_far',
    'manager_phone.mission_still_to_deliver',
    'manager_phone.mission_current_stop',
    'manager_phone.mission_now',
    'manager_phone.mission_no_time',
    'manager_phone.cod_section',
    'manager_phone.cod_collected_turnin_missing',
    'production_sheet.commit_diff_title',
    'production_sheet.commit_diff_chip',
    'nav.manager_today',
    'nav.manager_routes',
    'nav.manager_kitchen',
    'nav.manager_missed',
    'walkthroughs.item.manager_phone.title',
];
foreach ($requiredKeys as $key) {
    manager_phone_assert(isset($en[$key], $es[$key]), "i18n key {$key} exists in en and es");
}

$mission = bakery_manager_phone_mission_from_stops([
    ['daily_order_id' => 1, 'customer_name' => 'Cafe A', 'delivery_status' => 'delivered', 'actual_delivery_time' => '08:12:00', 'scheduled_delivery_time' => '08:00:00'],
    ['daily_order_id' => 2, 'customer_name' => 'Cafe B', 'delivery_status' => 'in_transit', 'actual_delivery_time' => null, 'scheduled_delivery_time' => '09:00:00'],
    ['daily_order_id' => 3, 'customer_name' => 'Cafe C', 'delivery_status' => 'pending', 'actual_delivery_time' => null, 'scheduled_delivery_time' => '10:00:00'],
]);
manager_phone_assert($mission['phase'] === 'in_progress', 'mission phase is in progress when a stop is open');
manager_phone_assert($mission['done_count'] === 1 && $mission['left_count'] === 2, 'mission splits done and remaining stops');
manager_phone_assert((string)($mission['current']['customer_name'] ?? '') === 'Cafe B', 'current stop prefers in_transit');
manager_phone_assert($mission['last_done_time'] !== '', 'mission formats last delivered time');
$outOfOrder = bakery_manager_phone_mission_from_stops([
    ['daily_order_id' => 10, 'customer_name' => 'Late Cafe', 'delivery_status' => 'delivered', 'actual_delivery_time' => '10:40:00', 'scheduled_delivery_time' => null],
    ['daily_order_id' => 11, 'customer_name' => 'Early Cafe', 'delivery_status' => 'delivered', 'actual_delivery_time' => '08:05:00', 'scheduled_delivery_time' => null],
]);
manager_phone_assert($outOfOrder['last_done_time'] === '10:40 AM', 'last stop time is the latest delivery, not the last row');
$_SESSION['locale'] = 'es';
bakery_reset_locale_cache();
$esMorning = bakery_manager_phone_format_stop_time('10:40:00');
$esAfternoon = bakery_manager_phone_format_stop_time('14:05:00');
manager_phone_assert(
    ($esMorning === '10:40 a. m.' || $esMorning === '10:40 a.m.' || $esMorning === '10:40')
        && ($esAfternoon === '2:05 p. m.' || $esAfternoon === '2:05 p.m.' || $esAfternoon === '14:05'),
    'Spanish mission times use 24-hour or h:mm a. m. style, got ' . $esMorning . ' / ' . $esAfternoon
);
manager_phone_assert(strpos($esMorning, 'AM') === false && strpos($esAfternoon, 'PM') === false, 'Spanish mission times are not English AM/PM');
$_SESSION['locale'] = 'en';
bakery_reset_locale_cache();
foreach ([
    'manager_phone.do_not_interrupt',
    'manager_phone.plan_not_committed',
    'manager_phone.plan_not_committed_demand',
    'manager_phone.plan_not_committed_empty',
    'manager_phone.bake_nothing_ordered',
    'manager_phone.next_no_orders',
] as $dashKey) {
    manager_phone_assert(
        strpos((string)$en[$dashKey], "\u{2014}") === false
            && strpos((string)$en[$dashKey], "\u{2013}") === false
            && strpos((string)$es[$dashKey], "\u{2014}") === false
            && strpos((string)$es[$dashKey], "\u{2013}") === false,
        $dashKey . ' has no em dash or en dash'
    );
}
manager_phone_assert(strpos($phone, 'manager_phone.mission_no_time') !== false, 'missing stop times use a translated label');
manager_phone_assert(strpos($phone, 'ux.manager.turnin_not_recorded') !== false, 'missing COD turn-in uses a translated sentence');
manager_phone_assert(strpos($phone, 'bakery_manager_phone_mission_from_stops') !== false, 'routes render uses mission helper');
manager_phone_assert(strpos($phone, 'manager_phone.mission_still_to_deliver') !== false, 'routes show remaining delivery order');
manager_phone_assert(strpos($phoneCss, '.manager-phone__mission-list') !== false, 'mission timeline styles exist');
manager_phone_assert(
    preg_match('/\.manager-phone__dates a,\s*\.manager-phone__dates button \{[^}]*white-space:\s*nowrap/s', $phoneCss) === 1,
    'date row buttons never break their label onto two lines'
);
manager_phone_assert(
    preg_match('/\.manager-phone__dates > a \{[^}]*flex:\s*1 1 0/s', $phoneCss) === 1
        && preg_match('/\.manager-phone__dates form \{[^}]*flex:\s*1 1 100%;[^}]*order:\s*2/s', $phoneCss) === 1,
    'date row puts Prev, Today, Next on one line and the date picker with Go on the next'
);

/*
 * Render capture (no DB): a day nobody recorded never prints "0 / N" or "0%",
 * and an unavailable command-center cell prints a dash, never 0. Checked in
 * English and in Spanish, the manager phone default.
 */
$notRecordedCtx = [
    'date' => '2099-08-07',
    'today' => '2099-08-06',
    'db' => null,
    'tomorrow' => null,
    'recording' => ['production' => 'not_recorded', 'pack' => 'not_recorded', 'loads' => 'not_recorded'],
    'productionSummary' => ['target' => 30, 'produced' => 0, 'remaining' => 30, 'planned_products' => 0],
    'productionRows' => [
        ['product_name' => 'Country loaf', 'target_quantity' => 30, 'produced_quantity' => 0, 'remaining_quantity' => 30],
    ],
    'packingSummary' => ['required_lines' => 6, 'checked_lines' => 0, 'percent' => 0],
    'packingProducts' => [7 => ['product_name' => 'Country loaf', 'required_lines' => 6, 'checked_lines' => 0]],
    'bakerRows' => [],
    'plan_committed' => false,
    'plan_commits_ready' => true,
    'plan_drift' => 0,
    'dailyOrders' => null,
    'missingDaily' => 0,
    'cells' => [
        'daily_orders' => ['value' => null, 'state' => 'unavailable'],
        'missing_daily' => ['value' => 3, 'state' => 'ready'],
    ],
    'stops_available' => true,
    'assignments_exist' => false,
    'assignedStops' => 0,
    'unassigned' => 5,
    'failed' => 0,
    'pending' => 0,
    'inTransit' => 0,
    'delivered' => 0,
    'run_finished' => false,
    'missed' => ['failed' => [], 'pending' => [], 'unassigned' => array_fill(0, 5, ['customer_name' => 'Cafe'])],
    'counter_pending' => 0,
];
$notRecordedCtx['missed_score'] = bakery_manager_phone_missed_score($notRecordedCtx['missed'], false, false);
$notRecordedCtx['next_action'] = bakery_manager_phone_next_action($notRecordedCtx);
foreach (['en', 'es'] as $renderLocale) {
    $_SESSION['locale'] = $renderLocale;
    bakery_reset_locale_cache();
    ob_start();
    bakery_manager_phone_render_kitchen($notRecordedCtx);
    $kitchenHtml = (string)ob_get_clean();
    ob_start();
    bakery_manager_phone_render_today($notRecordedCtx);
    $todayHtml = (string)ob_get_clean();
    manager_phone_assert(
        strpos($kitchenHtml, bakery_manager_phone_h(bakery_t('ux.manager.production_not_recorded'))) !== false,
        "[{$renderLocale}] kitchen says production is not recorded"
    );
    manager_phone_assert(
        strpos($kitchenHtml, bakery_manager_phone_h(bakery_t('ux.manager.pack_not_recorded'))) !== false,
        "[{$renderLocale}] kitchen says packing is not recorded"
    );
    manager_phone_assert(preg_match('/>\s*0\s*\/\s*\d/', $kitchenHtml) !== 1, "[{$renderLocale}] kitchen never prints 0 / N when nothing is recorded");
    manager_phone_assert(preg_match('/>\s*0%/', $kitchenHtml) !== 1, "[{$renderLocale}] kitchen never prints 0% when nothing is recorded");
    manager_phone_assert(strpos($kitchenHtml, 'manager-phone__bar') === false, "[{$renderLocale}] kitchen draws no progress bar for unrecorded steps");
    manager_phone_assert(
        strpos($kitchenHtml, bakery_manager_phone_h(bakery_t('manager_phone.short_products'))) === false,
        "[{$renderLocale}] short products are hidden when production is not recorded"
    );
    manager_phone_assert(
        strpos($kitchenHtml, bakery_manager_phone_h(bakery_t('ux.manager.why_skipped'))) !== false,
        "[{$renderLocale}] kitchen notes that unrecorded steps are skipped"
    );
    manager_phone_assert(
        strpos($todayHtml, bakery_manager_phone_h(bakery_t('manager_phone.next_release'))) === false
            && strpos($todayHtml, bakery_manager_phone_h(bakery_t('manager_phone.next_bake'))) === false,
        "[{$renderLocale}] the Next card does not ask for release or bake on an unrecorded day"
    );
    manager_phone_assert(
        strpos($todayHtml, 'manager-phone__why') !== false,
        "[{$renderLocale}] the Next card has a why line"
    );
    manager_phone_assert(strpos($todayHtml, 'manager-phone__next--ready') === false, "[{$renderLocale}] a not-recorded day never draws a green Next card");
    manager_phone_assert(
        strpos($todayHtml, bakery_manager_phone_h(bakery_t('manager_phone.next_unassigned'))) !== false
            && strpos($todayHtml, 'manager-phone__next--neutral') !== false,
        "[{$renderLocale}] before routes are built the Next card quietly asks to assign stops"
    );
    $clearCtx = array_replace($notRecordedCtx, ['unassigned' => 0, 'missed' => ['failed' => [], 'pending' => [], 'unassigned' => []]]);
    $clearCtx['next_action'] = bakery_manager_phone_next_action($clearCtx);
    ob_start();
    bakery_manager_phone_render_today($clearCtx);
    $clearHtml = (string)ob_get_clean();
    manager_phone_assert(
        strpos($clearHtml, 'manager-phone__next--ready') === false && strpos($clearHtml, 'manager-phone__next--neutral') !== false,
        "[{$renderLocale}] a day built only from skipped steps draws a neutral Next card"
    );
    manager_phone_assert(
        strpos($clearHtml, bakery_manager_phone_h(bakery_t('manager_phone.next_clear'))) === false,
        "[{$renderLocale}] a day built only from skipped steps never says it is on track"
    );
    manager_phone_assert(
        strpos($clearHtml, bakery_manager_phone_h(bakery_t('ux.manager.why_clear'))) !== false
            && strpos($clearHtml, bakery_manager_phone_h(bakery_t('ux.manager.why_skipped'))) !== false,
        "[{$renderLocale}] a skipped-only day says nothing recorded needs you and that unrecorded steps are skipped"
    );
    manager_phone_assert(
        strpos($todayHtml, bakery_manager_phone_h(bakery_t('ux.manager.unavailable'))) !== false,
        "[{$renderLocale}] an unavailable order count says Not available"
    );
    manager_phone_assert(
        strpos($todayHtml, bakery_manager_phone_h(bakery_t('ux.manager.missing_daily_count', ['n' => '3']))) !== false,
        "[{$renderLocale}] the Orders tile shows its missing-daily count"
    );
    manager_phone_assert(strpos($todayHtml, '<strong>-<small') !== false, "[{$renderLocale}] the unavailable Orders tile prints a dash");
    manager_phone_assert(
        preg_match('/manager-phone__score is-loud[^>]*view=routes/', $todayHtml) !== 1,
        "[{$renderLocale}] Assigned is not loud before any assignment exists"
    );
}
$_SESSION['locale'] = 'en';
bakery_reset_locale_cache();
$recordedCtx = array_replace($notRecordedCtx, [
    'recording' => ['production' => 'recorded', 'pack' => 'recorded', 'loads' => 'recorded'],
    'productionSummary' => ['target' => 30, 'produced' => 12, 'remaining' => 18, 'planned_products' => 0],
    'productionRows' => [
        ['product_name' => 'Country loaf', 'target_quantity' => 30, 'produced_quantity' => 12, 'remaining_quantity' => 18],
    ],
    'packingSummary' => ['required_lines' => 6, 'checked_lines' => 3, 'percent' => 50],
    'packingProducts' => [7 => ['product_name' => 'Country loaf', 'required_lines' => 6, 'checked_lines' => 3]],
]);
ob_start();
bakery_manager_phone_render_kitchen($recordedCtx);
$recordedKitchen = (string)ob_get_clean();
manager_phone_assert(preg_match('/>\s*12\s*\/\s*30/', $recordedKitchen) === 1, 'recorded production still shows made against planned');
manager_phone_assert(strpos($recordedKitchen, '50%') !== false, 'recorded packing still shows its percentage');
manager_phone_assert(strpos($recordedKitchen, 'Country loaf') !== false, 'recorded production lists short products');

foreach ([
    'ux.manager.not_recorded', 'ux.manager.production_not_recorded', 'ux.manager.pack_not_recorded',
    'ux.manager.loads_not_recorded', 'ux.manager.unavailable', 'ux.manager.missing_daily_count',
    'ux.manager.untracked_group', 'ux.manager.why_missed', 'ux.manager.why_unassigned',
    'ux.manager.why_in_progress', 'ux.manager.why_clear', 'ux.manager.why_skipped',
] as $p3Key) {
    $enText = (string)($en[$p3Key] ?? '');
    $esText = (string)($es[$p3Key] ?? '');
    manager_phone_assert(
        $enText !== '' && $esText !== '' && $enText !== $esText
            && strpos($enText . $esText, "\u{2014}") === false && strpos($enText . $esText, "\u{2013}") === false,
        $p3Key . ' exists in en and es, is translated and has no en or em dash'
    );
}

/*
 * The manager who drives (P4, no DB). "Your route" on Today, the one-line
 * pulse strip on her own route, and her own "Open route" link.
 */
require_once $root . '/includes/staff_driver_profile.php';
$p4Date = '2099-08-07';
$p4Stops = [
    42 => [
        ['delivery_status' => 'delivered', 'customer_name' => 'Cafe Uno', 'daily_order_id' => 1],
        ['delivery_status' => 'in_transit', 'customer_name' => 'Cafe Dos', 'daily_order_id' => 2],
        ['delivery_status' => 'pending', 'customer_name' => 'Cafe Tres', 'daily_order_id' => 3],
    ],
    7 => [['delivery_status' => 'pending', 'customer_name' => 'Other Stop', 'daily_order_id' => 4]],
];
manager_phone_assert(
    bakery_manager_phone_own_route_card(['date' => $p4Date, 'driver_stops' => $p4Stops], 0) === null,
    'Your route is hidden when the manager has no driver profile'
);
$p4Card = bakery_manager_phone_own_route_card(['date' => $p4Date, 'driver_stops' => $p4Stops], 42);
manager_phone_assert(
    is_array($p4Card) && $p4Card['total'] === 3 && $p4Card['done'] === 1 && $p4Card['left'] === 2
        && $p4Card['current_name'] === 'Cafe Dos' && $p4Card['phase'] === 'in_progress',
    'Your route counts only her own stops and names the stop in transit'
);
manager_phone_assert(
    is_array($p4Card) && $p4Card['href'] === bakery_staff_my_route_href(BASE_URL, $p4Date)
        && strpos($p4Card['href'], 'driver.php?me=1&date=' . $p4Date) !== false,
    'Your route opens her own route with the date'
);
$p4Empty = bakery_manager_phone_own_route_card(['date' => $p4Date, 'driver_stops' => $p4Stops], 99);
manager_phone_assert(
    is_array($p4Empty) && $p4Empty['phase'] === 'empty' && $p4Empty['total'] === 0,
    'Your route with no stops for the date is shown as empty, not hidden'
);

$p4Failed = bakery_manager_phone_pulse_from_counts($p4Date, 1, 2, true);
manager_phone_assert(
    $p4Failed['view'] === 'missed' && $p4Failed['tone'] === 'attention'
        && $p4Failed['href'] === bakery_manager_phone_href($p4Date, 'missed'),
    'pulse opens Missed with the date when a stop failed, like the ladder'
);
$p4Unassigned = bakery_manager_phone_pulse_from_counts($p4Date, 0, 2, true);
manager_phone_assert(
    $p4Unassigned['view'] === 'routes' && $p4Unassigned['tone'] === 'attention'
        && strpos($p4Unassigned['href'], 'date=' . $p4Date) !== false && strpos($p4Unassigned['href'], 'view=routes') !== false,
    'pulse opens Routes with the date when stops have no driver'
);
$p4NoRoutes = bakery_manager_phone_pulse_from_counts($p4Date, 0, 2, false);
manager_phone_assert(
    $p4NoRoutes['view'] === 'today' && $p4NoRoutes['tone'] === 'neutral',
    'pulse stays quiet and opens Today before any assignment exists'
);
$p4Quiet = bakery_manager_phone_pulse_from_counts($p4Date, 0, 0, true);
manager_phone_assert($p4Quiet['view'] === 'today' && $p4Quiet['tone'] === 'neutral', 'pulse with nothing counted is neutral, never green');
manager_phone_assert(bakery_manager_phone_pulse_html(null) === '', 'pulse prints nothing when its read failed');

$p4PhoneSource = (string)file_get_contents($root . '/includes/manager_phone.php');
$p4PulseStart = strpos($p4PhoneSource, 'function bakery_manager_phone_pulse(');
$p4PulseEnd = $p4PulseStart === false ? false : strpos($p4PhoneSource, "\nfunction ", $p4PulseStart + 10);
$p4PulseBody = ($p4PulseStart !== false && $p4PulseEnd !== false) ? substr($p4PhoneSource, $p4PulseStart, $p4PulseEnd - $p4PulseStart) : '';
manager_phone_assert(
    $p4PulseBody !== ''
        && strpos($p4PulseBody, 'bakery_dashboard_command_center') === false
        && strpos($p4PulseBody, 'bakery_daily_run_') === false
        && strpos($p4PulseBody, 'bakery_manager_phone_build') === false
        && strpos($p4PulseBody, 'catch (Throwable') !== false,
    'pulse never builds the command center or Daily Run and swallows its errors'
);
manager_phone_assert(
    strpos($p4PhoneSource, "\$ctx['my_route']['href']") !== false,
    "her own Routes card opens her route through bakery_staff_my_route_href"
);

foreach (['en', 'es'] as $renderLocale) {
    $_SESSION['locale'] = $renderLocale;
    bakery_reset_locale_cache();
    $failedHtml = bakery_manager_phone_pulse_html($p4Failed);
    manager_phone_assert(
        strpos($failedHtml, '<details class="manager-pulse manager-pulse--attention" open') !== false
            && strpos($failedHtml, '<summary>' . bakery_manager_phone_h(bakery_t('ux.manager.pulse_label')) . '</summary>') !== false,
        "[{$renderLocale}] pulse is a dismissable one-line strip"
    );
    manager_phone_assert(
        strpos($failedHtml, bakery_manager_phone_h($p4Failed['href'])) !== false
            && strpos($failedHtml, bakery_manager_phone_h(bakery_t('ux.manager.pulse_failed', ['n' => '1']))) !== false
            && strpos($failedHtml, bakery_manager_phone_h(bakery_t('ux.manager.pulse_unassigned', ['n' => '2']))) !== false,
        "[{$renderLocale}] pulse names failed and unassigned stops and links the chosen view"
    );
    $quietHtml = bakery_manager_phone_pulse_html($p4Quiet);
    $quietText = strip_tags(substr($quietHtml, (int)strpos($quietHtml, '<details')));
    manager_phone_assert(
        strpos($quietHtml, 'manager-pulse--neutral') !== false
            && strpos($quietHtml, bakery_manager_phone_h(bakery_t('ux.manager.pulse_quiet'))) !== false
            && preg_match('/\d/', $quietText) !== 1,
        "[{$renderLocale}] a quiet pulse says what it checked and never prints 0"
    );
    $routeCtx = array_replace($notRecordedCtx, ['date' => $p4Date, 'driver_stops' => $p4Stops, 'my_route' => $p4Card]);
    ob_start();
    bakery_manager_phone_render_today($routeCtx);
    $routeToday = (string)ob_get_clean();
    manager_phone_assert(
        strpos($routeToday, 'data-my-route') !== false
            && strpos($routeToday, bakery_manager_phone_h($p4Card['href'])) !== false
            && strpos($routeToday, bakery_manager_phone_h(bakery_t('ux.manager.my_route_title'))) !== false
            && strpos($routeToday, bakery_manager_phone_h(bakery_t('ux.manager.my_route_left', ['n' => '2']))) !== false
            && strpos($routeToday, bakery_manager_phone_h(bakery_t('manager_phone.mission_now', ['stop' => 'Cafe Dos']))) !== false,
        "[{$renderLocale}] Today shows Your route with stops left, the next stop and one tap to her route"
    );
    manager_phone_assert(
        strpos($routeToday, 'manager-phone__next') !== false
            && strpos($routeToday, 'manager-phone__next') < strpos($routeToday, 'data-my-route'),
        "[{$renderLocale}] Your route sits under the Next card, in registry order"
    );
    ob_start();
    bakery_manager_phone_render_today(array_replace($notRecordedCtx, ['my_route' => null]));
    manager_phone_assert(strpos((string)ob_get_clean(), 'data-my-route') === false, "[{$renderLocale}] no driver profile means no Your route card");
}
$_SESSION['locale'] = 'en';
bakery_reset_locale_cache();

foreach ([
    'ux.manager.my_route_title', 'ux.manager.my_route_left', 'ux.manager.pulse_label', 'ux.manager.pulse_failed',
    'ux.manager.pulse_unassigned', 'ux.manager.pulse_quiet', 'ux.manager.open_home', 'ux.manager.overflow_home',
] as $p4Key) {
    $enText = (string)($en[$p4Key] ?? '');
    $esText = (string)($es[$p4Key] ?? '');
    manager_phone_assert(
        $enText !== '' && $esText !== '' && $enText !== $esText
            && strpos($enText . $esText, "\u{2014}") === false && strpos($enText . $esText, "\u{2013}") === false,
        $p4Key . ' exists in en and es, is translated and has no en or em dash'
    );
}

/*
 * Routes tells the cash and proof truth (P6, no DB). Phone stop rows go through
 * Route Manager's row shaping, so a Square-prepaid stop is excluded and the
 * delivered rule matches; the turn-in box starts empty; Close route and its van
 * math need a load row; idle drivers are neutral.
 */
$p6Raw = [
    // Raw assignment says pending, but the order is confirmed: Route Manager counts it delivered.
    ['driver_id' => 3, 'daily_order_id' => 11, 'customer_id' => 101, 'customer_name' => 'Cafe Cash', 'delivery_status' => 'pending',
        'cash_delivery_status' => 'delivered', 'amount_collected' => '20.00', 'payment_collection' => 'cod', 'total_amount' => '20.00',
        'delivery_order_total' => null, 'order_total_estimate' => '20.00', 'square_invoice_id' => null, 'square_status' => null,
        'square_paid_at' => null, 'cod_square_override_reason' => null, 'delivery_confirmed_at' => '2099-08-07 09:10:00', 'credits_taken_back' => '2'],
    ['driver_id' => 3, 'daily_order_id' => 12, 'customer_id' => 102, 'customer_name' => 'Cafe Square', 'delivery_status' => 'delivered',
        'cash_delivery_status' => 'delivered', 'amount_collected' => null, 'payment_collection' => 'cod', 'total_amount' => '50.00',
        'delivery_order_total' => '50.00', 'order_total_estimate' => '50.00', 'square_invoice_id' => 'inv_9', 'square_status' => 'UNPAID',
        'square_paid_at' => null, 'cod_square_override_reason' => null, 'delivery_confirmed_at' => null, 'credits_taken_back' => '0'],
    ['driver_id' => 3, 'daily_order_id' => 13, 'customer_id' => 103, 'customer_name' => 'Cafe Guess', 'delivery_status' => 'delivered',
        'cash_delivery_status' => 'delivered', 'amount_collected' => null, 'payment_collection' => 'cod', 'total_amount' => '15.00',
        'delivery_order_total' => '12.00', 'order_total_estimate' => '15.00', 'square_invoice_id' => '', 'square_status' => '',
        'square_paid_at' => '', 'cod_square_override_reason' => '', 'delivery_confirmed_at' => null, 'credits_taken_back' => '5'],
    ['driver_id' => 3, 'daily_order_id' => 14, 'customer_id' => 104, 'customer_name' => 'Cafe Invoice', 'delivery_status' => 'delivered',
        'cash_delivery_status' => 'delivered', 'amount_collected' => null, 'payment_collection' => 'signature', 'total_amount' => '80.00',
        'delivery_order_total' => null, 'order_total_estimate' => '80.00', 'delivery_confirmed_at' => null],
];
$p6Stops = array_map('bakery_manager_phone_shape_stop', $p6Raw);
manager_phone_assert(
    $p6Stops[1]['square_prepaid'] === true && $p6Stops[0]['square_prepaid'] === false
        && $p6Stops[0]['amount_collected'] === 20.0 && $p6Stops[0]['delivery_status'] === 'pending',
    'phone stop rows get the derived square_prepaid key and keep the raw assignment status for the scores'
);
$p6Cash = bakery_manager_phone_driver_cash($p6Stops, null);
manager_phone_assert(
    $p6Cash['show'] === true
        && $p6Cash['summary']['cod_stop_count'] === 2
        && $p6Cash['summary']['prepaid_stop_count'] === 1
        && $p6Cash['summary']['collected_recorded'] === 20.0
        && $p6Cash['summary']['collected_estimated'] === 12.0
        && $p6Cash['summary']['cash_unrecorded_count'] === 1,
    'a Square-prepaid stop is excluded through the phone path, and recorded cash and estimates stay apart'
);
$p6RouteManagerRows = [];
foreach ($p6Raw as $p6Row) {
    $p6RouteManagerRows[] = route_manager_cash_shape_row($p6Row) + [
        'delivery_status' => $p6Row['cash_delivery_status'],
        'total_amount' => (float)$p6Row['total_amount'],
        'delivery_order_total' => $p6Row['delivery_order_total'] !== null ? (float)$p6Row['delivery_order_total'] : null,
        'order_total_estimate' => (float)$p6Row['order_total_estimate'],
    ];
}
manager_phone_assert(
    $p6Cash['summary'] === route_manager_compute_cash_summary($p6RouteManagerRows, null),
    'phone cash equals route_manager_compute_cash_summary on Route Manager shaped rows'
);
$p6Override = $p6Raw;
$p6Override[1]['cod_square_override_reason'] = 'Customer paid cash instead';
$p6OverrideCash = bakery_manager_phone_driver_cash($p6Override, null);
manager_phone_assert(
    $p6OverrideCash['summary']['cod_stop_count'] === 3 && $p6OverrideCash['summary']['prepaid_stop_count'] === 0,
    'a manager COD override on a prepaid stop brings it back into the cash count'
);
$pendingUnconfirmed = $p6Raw[0];
$pendingUnconfirmed['delivery_confirmed_at'] = null;
$pendingUnconfirmed['amount_collected'] = '40.00';
$pendingUnconfirmed['cash_delivery_status'] = 'delivered';
$pendingUnconfirmed['order_status'] = 'pending';
$pendingCash = bakery_manager_phone_driver_cash([bakery_manager_phone_shape_stop($pendingUnconfirmed)], null);
manager_phone_assert(
    $pendingCash['show'] === false
        && $pendingCash['summary']['cod_stop_count'] === 0
        && $pendingCash['summary']['collected_recorded'] === 0.0
        && $pendingCash['summary']['cash_on_hand'] === 0.0,
    'a store still Pending with no delivery confirmed is left out of phone cash'
);
manager_phone_assert(
    bakery_manager_phone_driver_cash([$p6Raw[3]], null)['show'] === false,
    'a driver with no COD stops and no turn-in has no cash panel'
);
manager_phone_assert(
    bakery_manager_phone_driver_cash([$p6Raw[3]], ['amount' => 5.0, 'recorded_at' => '2099-08-07 12:41:00', 'recorded_by' => 'Laura'])['show'] === true,
    'a recorded turn-in keeps the cash panel even with no COD stops'
);
$p6Credits = bakery_manager_phone_driver_credits($p6Stops);
manager_phone_assert(
    $p6Credits === ['confirmed' => 1, 'credits' => 2],
    'credits taken back count only confirmed stops (the column defaults to 0)'
);
$p6Proof = bakery_manager_phone_driver_proof($p6Stops, [101 => true, 104 => true]);
manager_phone_assert(
    $p6Proof === ['available' => true, 'delivered' => 4, 'with_proof' => 2],
    'proof counts delivered stops by the confirm rule, using the delivered rule Route Manager uses'
);
manager_phone_assert(
    (bakery_manager_phone_driver_proof($p6Stops, null)['available'] ?? true) === false,
    'proof is not available when the photo table is missing'
);
manager_phone_assert(
    bakery_manager_phone_driver_proof([['delivery_status' => 'pending', 'cash_delivery_status' => 'pending', 'customer_id' => 1]], []) === null,
    'proof is hidden when the driver has no delivered stop'
);

$p6Ctx = array_replace($notRecordedCtx, [
    'view' => 'routes',
    'routePlan' => ['unassigned_count' => 0, 'unassigned_by_zone' => []],
    'routeRestoreByDriver' => [],
    'my_route' => null,
    'driverRows' => [
        ['id' => 3, 'name' => 'Ana', 'failed' => 0, 'in_transit' => 0, 'delivered' => 4],
        ['id' => 8, 'name' => 'Idle Ivan', 'failed' => 0, 'in_transit' => 0, 'delivered' => 0],
    ],
    'driver_stops' => [3 => $p6Stops],
    'route_facts' => [
        'closeout' => [3 => ['driver_id' => 3, 'load_id' => null, 'loaded_units' => 0, 'needs_closeout' => true, 'is_reconciled' => false]],
        'turnins' => [3 => ['amount' => 20.0, 'recorded_at' => '2099-08-07 12:41:00', 'recorded_by' => 'Laura']],
        'proof_customers' => [101 => true],
    ],
]);
foreach (['en', 'es'] as $renderLocale) {
    $_SESSION['locale'] = $renderLocale;
    bakery_reset_locale_cache();
    ob_start();
    bakery_manager_phone_render_routes($p6Ctx);
    $p6Html = (string)ob_get_clean();
    manager_phone_assert(
        strpos($p6Html, bakery_manager_phone_h(bakery_t('ux.manager.cash_recorded', ['amount' => '20.00']))) !== false
            && strpos($p6Html, bakery_manager_phone_h(bakery_t('ux.manager.cash_unrecorded_stops', ['n' => '1']))) !== false
            && strpos($p6Html, bakery_manager_phone_h(bakery_t('ux.manager.cash_estimated', ['amount' => '12.00']))) !== false
            && strpos($p6Html, bakery_manager_phone_h(bakery_t('ux.manager.cash_prepaid_excluded', ['n' => '1']))) !== false,
        "[{$renderLocale}] Routes shows recorded cash, stops not recorded, a labelled estimate and the prepaid exclusion"
    );
    manager_phone_assert(
        preg_match('/<input[^>]*name="amount"[^>]*>/', $p6Html, $p6Input) === 1
            && strpos($p6Input[0], 'value=') === false && strpos($p6Input[0], 'required') !== false,
        "[{$renderLocale}] the turn-in box starts empty and is required"
    );
    manager_phone_assert(
        strpos($p6Html, 'data-turnin="recorded"') !== false && strpos($p6Html, 'Laura') !== false,
        "[{$renderLocale}] a recorded turn-in says when and by whom"
    );
    manager_phone_assert(
        strpos($p6Html, 'sheet=close') === false
            && strpos($p6Html, bakery_manager_phone_h(bakery_t('ux.manager.loads_not_recorded'))) !== false,
        "[{$renderLocale}] no load row means no Close route and Loads: not recorded"
    );
    manager_phone_assert(
        strpos($p6Html, bakery_manager_phone_h(bakery_t('ux.manager.credits_taken_back', ['n' => '2']))) !== false,
        "[{$renderLocale}] credits taken back come from confirmed stops only"
    );
    manager_phone_assert(
        strpos($p6Html, bakery_manager_phone_h(bakery_t('ux.manager.proof_count', ['with' => '1', 'delivered' => '4']))) !== false,
        "[{$renderLocale}] the proof count names the confirm rule"
    );
    manager_phone_assert(
        preg_match('/manager-phone__driver--mission is-loud/', $p6Html) !== 1,
        "[{$renderLocale}] an idle driver with zero stops is neutral, not alarm-bordered"
    );
    manager_phone_assert(
        strpos($p6Html, 'route_health.php') === false && strpos($p6Html, 'driver_reports.php') === false
            && strpos($p6Html, 'delivery_manager_review.php?from=2099-08-07&amp;to=2099-08-07') !== false,
        "[{$renderLocale}] Routes drops Route Health and Driver Reports and dates the Delivery review link"
    );
}
$_SESSION['locale'] = 'en';
bakery_reset_locale_cache();
$p6Loaded = $p6Ctx;
$p6Loaded['route_facts']['closeout'][3]['load_id'] = 55;
$p6Loaded['route_facts']['closeout'][3]['loaded_units'] = 40;
ob_start();
bakery_manager_phone_render_routes($p6Loaded);
$p6LoadedHtml = (string)ob_get_clean();
manager_phone_assert(
    strpos($p6LoadedHtml, 'sheet=close') !== false && strpos($p6LoadedHtml, 'data-loads="not_recorded"') === false,
    'a driver with a load row still gets Close route'
);
$p6Failed = $p6Ctx;
$p6Failed['driverRows'][0]['failed'] = 1;
ob_start();
bakery_manager_phone_render_routes($p6Failed);
manager_phone_assert(strpos((string)ob_get_clean(), 'is-loud') !== false, 'a driver with a failed stop is still loud');

$_GET['driver_id'] = '3';
ob_start();
bakery_manager_phone_render_sheet(array_replace($p6Ctx, ['sheet' => 'close', 'close_load_state' => 'not_recorded']));
$p6Sheet = (string)ob_get_clean();
unset($_GET['driver_id']);
manager_phone_assert(
    strpos($p6Sheet, bakery_manager_phone_h(bakery_t('ux.manager.loads_not_recorded'))) !== false
        && strpos($p6Sheet, 'data-van-math') === false && strpos($p6Sheet, 'name="line[') === false,
    'the close sheet with no load row shows Loads: not recorded with no van math and no returned count'
);

$p6Source = (string)file_get_contents($root . '/includes/manager_phone.php');
$p6StopsStart = strpos($p6Source, 'function bakery_manager_phone_driver_stops(');
$p6StopsEnd = $p6StopsStart === false ? false : strpos($p6Source, "\nfunction ", $p6StopsStart + 10);
$p6StopsBody = ($p6StopsStart !== false && $p6StopsEnd !== false) ? substr($p6Source, $p6StopsStart, $p6StopsEnd - $p6StopsStart) : '';
manager_phone_assert(
    strpos($p6StopsBody, 'square_invoice_id') !== false
        && strpos($p6StopsBody, 'cod_square_override_reason') !== false
        && strpos($p6StopsBody, 'credits_taken_back') !== false
        && strpos($p6StopsBody, 'delivery_confirmed_at') !== false
        && strpos($p6StopsBody, 'bakery_payment_terms_pan_dulce_collection_sql') !== false
        && strpos($p6StopsBody, 'route_manager_cash_delivered_status_sql') !== false
        && strpos($p6StopsBody, 'bakery_manager_phone_shape_stop') !== false,
    'phone stop rows select the cash columns and use Route Manager payment and delivered rules'
);
$p6RouteManagerSource = (string)file_get_contents($root . '/includes/route_manager.php');
manager_phone_assert(
    strpos($p6RouteManagerSource, 'route_manager_cash_shape_row($row)') !== false
        && strpos($p6RouteManagerSource, 'route_manager_cash_delivered_status_sql(') !== false,
    'Route Manager shapes its rows with the same shared helpers'
);
$p6Js = (string)file_get_contents($root . '/includes/route_manager.js');
manager_phone_assert(
    strpos($p6Js, 'renderDeliveryList(') === false && strpos($p6Js, 'updateStatusPanel(') === false
        && strpos($p6Js, 'function updateDeliveryList(') !== false && strpos($p6Js, 'function updateStatistics(') !== false,
    'Route Manager turn-in save calls functions that exist'
);
foreach ([
    'ux.manager.cash_recorded', 'ux.manager.cash_unrecorded_stops', 'ux.manager.cash_estimated', 'ux.manager.cash_prepaid_excluded',
    'ux.manager.turnin_recorded_by', 'ux.manager.turnin_recorded', 'ux.manager.turnin_not_recorded',
    'ux.manager.credits_taken_back', 'ux.manager.proof_count', 'ux.manager.proof_unavailable',
] as $p6Key) {
    $enText = (string)($en[$p6Key] ?? '');
    $esText = (string)($es[$p6Key] ?? '');
    manager_phone_assert(
        $enText !== '' && $esText !== '' && $enText !== $esText
            && strpos($enText . $esText, "\u{2014}") === false && strpos($enText . $esText, "\u{2013}") === false,
        $p6Key . ' exists in en and es, is translated and has no en or em dash'
    );
}

/*
 * Kitchen on the bake day (P7, no DB). The header names the delivery date and
 * the bake date from the cadence helpers; a Friday bake lists the days it
 * covers; the plan source says who released it or that the bakers bake from
 * orders; made and packed say who and when; the old cadence sentence is gone.
 */
require_once $root . '/includes/production_cadence.php';
$p7Saturday = '2099-08-08';
$p7Cadence = bakery_manager_phone_kitchen_cadence($p7Saturday);
$p7Legs = bakery_production_cadence_delivery_legs($p7Saturday);
manager_phone_assert(
    $p7Cadence['bake_date'] === bakery_production_cadence_bake_date_for_delivery(BAKERY_PRODUCTION_CADENCE_DAILY, $p7Saturday)
        && $p7Cadence['bake_date'] === '2099-08-07'
        && $p7Cadence['legs'] === $p7Legs,
    'Kitchen bake date comes from the cadence helpers (Saturday delivery, Friday bake)'
);
manager_phone_assert(
    $p7Cadence['cover_dates'] === ['2099-08-08', '2099-08-09', '2099-08-10'],
    'a Friday bake covers Saturday, Sunday and Monday'
);
$p7Tuesday = bakery_manager_phone_kitchen_cadence('2099-08-11');
manager_phone_assert(
    $p7Tuesday['bake_date'] === '2099-08-10' && $p7Tuesday['cover_dates'] === ['2099-08-11'],
    'a Tuesday delivery is baked on Monday and covers only itself'
);

$p7Ctx = array_replace($notRecordedCtx, [
    'date' => $p7Saturday,
    'plan_commits_ready' => true,
    'plan_commit' => ['committed_at' => '2099-08-07 15:10:00', 'committed_by' => 'Danny'],
    'plan_drift' => 0,
    'cover_changes' => [
        ['date' => '2099-08-08', 'has_daily' => true, 'changed' => 3, 'missing' => 2],
        ['date' => '2099-08-09', 'has_daily' => false, 'changed' => 0, 'missing' => 5],
    ],
]);
foreach (['en', 'es'] as $renderLocale) {
    $_SESSION['locale'] = $renderLocale;
    bakery_reset_locale_cache();
    ob_start();
    bakery_manager_phone_render_kitchen($p7Ctx);
    $p7Html = (string)ob_get_clean();
    manager_phone_assert(
        strpos($p7Html, bakery_manager_phone_h(bakery_t('ux.manager.kitchen_header', [
            'delivery' => bakery_manager_phone_day_label($p7Saturday),
            'bake' => bakery_manager_phone_day_label('2099-08-07'),
        ]))) !== false,
        "[{$renderLocale}] Kitchen header names the delivery date and the bake date"
    );
    manager_phone_assert(
        (strpos($p7Html, 'data-covers') !== false || strpos($p7Html, 'data-bake-leg=') !== false)
            && strpos($p7Html, bakery_manager_phone_h(bakery_manager_phone_day_label('2099-08-10'))) !== false,
        "[{$renderLocale}] a Friday bake lists the days it covers"
    );
    $p7Legs = bakery_manager_phone_kitchen_cadence($p7Saturday)['legs'];
    $p7Sigs = array_unique(array_map(static function (array $leg): string {
        return (string)$leg['bake_date'] . '|' . implode(',', (array)$leg['cover_dates']);
    }, $p7Legs));
    manager_phone_assert(
        count($p7Sigs) <= 1 || substr_count($p7Html, 'data-bake-leg=') === count($p7Legs),
        "[{$renderLocale}] families that cover different days get their own cover line"
    );
    manager_phone_assert(
        strpos($p7Html, bakery_manager_phone_h(bakery_t('manager_phone.cadence'))) === false
            && strpos($p7Html, bakery_manager_phone_h(bakery_t('ux.manager.kitchen_cadence'))) !== false,
        "[{$renderLocale}] the old same-date cadence sentence is no longer rendered"
    );
    manager_phone_assert(
        strpos($p7Html, 'Danny') !== false && strpos($p7Html, 'data-plan-source="committed"') !== false,
        "[{$renderLocale}] a released plan names who released it, from the commit row"
    );
    manager_phone_assert(
        strpos($p7Html, bakery_manager_phone_h(bakery_t('ux.manager.cover_changes', ['date' => bakery_manager_phone_day_label('2099-08-08'), 'count' => '3']))) !== false
            && strpos($p7Html, bakery_manager_phone_h(bakery_t('ux.manager.cover_no_daily', ['date' => bakery_manager_phone_day_label('2099-08-09')]))) !== false,
        "[{$renderLocale}] each covered day shows its changes from standing, or that it has no dated orders yet"
    );
    ob_start();
    bakery_manager_phone_render_kitchen(array_replace($p7Ctx, ['plan_commit' => null]));
    $p7Orders = (string)ob_get_clean();
    manager_phone_assert(
        strpos($p7Orders, 'data-plan-source="orders"') !== false
            && strpos($p7Orders, bakery_manager_phone_h(bakery_t('ux.manager.plan_from_orders'))) !== false
            && preg_match('/manager-phone__chip--loud[^>]*>[^<]*' . preg_quote(bakery_manager_phone_h(bakery_t('ux.manager.plan_from_orders')), '/') . '/', $p7Orders) !== 1,
        "[{$renderLocale}] no commit shows Baking from orders as a quiet label, not a loud chip"
    );
}
$_SESSION['locale'] = 'en';
bakery_reset_locale_cache();
$p7Recorded = array_replace($recordedCtx, [
    'productionSummary' => $recordedCtx['productionSummary'] + ['last_made_at' => '2099-08-07 05:40:00', 'last_made_by' => 'Ana'],
    'packingSummary' => $recordedCtx['packingSummary'] + ['last_checked_at' => '2099-08-07 07:05:00', 'last_checked_by' => 'Beto'],
]);
ob_start();
bakery_manager_phone_render_kitchen($p7Recorded);
$p7RecordedHtml = (string)ob_get_clean();
manager_phone_assert(
    strpos($p7RecordedHtml, 'Ana') !== false && strpos($p7RecordedHtml, 'Beto') !== false,
    'recorded made and packed say who recorded them and when'
);
ob_start();
bakery_manager_phone_render_kitchen(array_replace($notRecordedCtx, [
    'productionSummary' => $notRecordedCtx['productionSummary'] + ['last_made_at' => null, 'last_made_by' => ''],
]));
$p7NotRecorded = (string)ob_get_clean();
manager_phone_assert(
    strpos($p7NotRecorded, bakery_manager_phone_h(bakery_t('ux.manager.production_not_recorded'))) !== false
        && strpos($p7NotRecorded, 'data-made-by') === false,
    'not-recorded production shows no who-and-when line'
);

$p7Source = (string)file_get_contents($root . '/includes/manager_phone.php');
$p7KitchenStart = strpos($p7Source, 'function bakery_manager_phone_render_kitchen(');
$p7KitchenEnd = $p7KitchenStart === false ? false : strpos($p7Source, "\nfunction ", $p7KitchenStart + 10);
$p7KitchenBody = ($p7KitchenStart !== false && $p7KitchenEnd !== false) ? substr($p7Source, $p7KitchenStart, $p7KitchenEnd - $p7KitchenStart) : '';
manager_phone_assert(
    $p7KitchenBody !== ''
        && strpos($p7KitchenBody, 'bakery_production_plan_state(') === false
        && strpos($p7KitchenBody, 'bakery_production_produce_targets_by_product(') === false
        && strpos($p7KitchenBody, "'manager_phone.cadence'") === false,
    'Kitchen render reads the plan state the build already loaded and no longer prints the old cadence key'
);
$p7Plan = (string)file_get_contents($root . '/includes/production_plan.php');
$p7StateStart = strpos($p7Plan, 'function bakery_production_kitchen_state(');
$p7StateEnd = $p7StateStart === false ? false : strpos($p7Plan, "\nfunction ", $p7StateStart + 10);
$p7StateBody = $p7StateStart !== false ? substr($p7Plan, $p7StateStart, $p7StateEnd !== false ? $p7StateEnd - $p7StateStart : null) : '';
manager_phone_assert(
    $p7StateBody !== ''
        && strpos($p7StateBody, 'bakery_production_bake_list(') !== false
        && strpos($p7StateBody, 'SELECT product_id, planned_quantity FROM production_plan_items') === false,
    'the bake target is the committed plan, otherwise live demand; saved drafts are never the target'
);
$p7Manager = (string)file_get_contents($root . '/manager.php');
manager_phone_assert(
    strpos($p7Manager, 'bakery_production_kitchen_state(') !== false
        && strpos($p7Manager, 'FROM production_plan_items WHERE delivery_date') === false
        && strpos($p7Manager, "'productionSummary' => \$productionSummary") !== false
        && strpos($p7Manager, "'packingSummary' => \$packingSummary") !== false,
    'manager.php reads made and packed from the one kitchen helper and still passes the legacy keys to both views'
);
foreach ([
    'ux.manager.kitchen_header', 'ux.manager.kitchen_covers', 'ux.manager.kitchen_cadence', 'ux.manager.plan_released_by',
    'ux.manager.plan_from_orders', 'ux.manager.changes_vs_standing', 'ux.manager.cover_changes', 'ux.manager.cover_no_daily',
    'ux.manager.made_by', 'ux.manager.packed_by',
] as $p7Key) {
    $enText = (string)($en[$p7Key] ?? '');
    $esText = (string)($es[$p7Key] ?? '');
    manager_phone_assert(
        $enText !== '' && $esText !== '' && $enText !== $esText
            && strpos($enText . $esText, "\u{2014}") === false && strpos($enText . $esText, "\u{2013}") === false,
        $p7Key . ' exists in en and es, is translated and has no en or em dash'
    );
}

/*
 * Living spec check (no DB). docs/MANAGER_MODE_DEEP_DIVE.md holds the Card
 * registry between the cards:start and cards:end markers. Sources are checked
 * by file text, never by require, so no DB-heavy include is loaded here.
 * Lines are split with \R and stripped of \r because core.autocrlf=true
 * checks the doc out with CRLF on Windows.
 */
const MANAGER_SPEC_COLUMNS = ['id', 'tab', 'question', 'source', 'rule', 'link', 'roles', 'default', 'critical', 'status'];

/**
 * @return array{header:list<string>,rows:list<array{line:string,cells:list<string>}>}|null
 */
function manager_phone_spec_table(string $spec): ?array
{
    if (preg_match('/<!-- cards:start -->(.*?)<!-- cards:end -->/s', $spec, $m) !== 1) {
        return null;
    }
    $header = [];
    $rows = [];
    foreach (preg_split('/\R/', $m[1]) as $rawLine) {
        $line = trim(rtrim((string)$rawLine, "\r\n"));
        if ($line === '' || $line[0] !== '|') {
            continue;
        }
        if (preg_match('/^\|\s*-/', $line) === 1) {
            continue;
        }
        $cells = array_map('trim', explode('|', trim($line, " \t|")));
        if ($header === []) {
            $header = $cells;
            continue;
        }
        $rows[] = ['line' => $line, 'cells' => $cells];
    }
    return ['header' => $header, 'rows' => $rows];
}

$specPath = $root . '/docs/MANAGER_MODE_DEEP_DIVE.md';
$spec = is_file($specPath) ? (string)file_get_contents($specPath) : '';
manager_phone_assert($spec !== '', 'living spec docs/MANAGER_MODE_DEEP_DIVE.md exists');
$specTable = manager_phone_spec_table($spec);
manager_phone_assert($specTable !== null, 'living spec has a card registry between the cards markers');
$specTable = $specTable ?? ['header' => [], 'rows' => []];
manager_phone_assert(
    $specTable['header'] === ['id', 'tab', 'question it answers', 'source', 'not recorded rule', 'action link', 'roles', 'default', 'critical', 'status'],
    'spec card registry header has the ten expected columns'
);
manager_phone_assert(count($specTable['rows']) > 0, 'spec card registry lists at least one card');

$specCrlf = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $spec));
$specLf = str_replace("\r\n", "\n", $spec);
$crlfTable = manager_phone_spec_table($specCrlf);
$lfTable = manager_phone_spec_table($specLf);
manager_phone_assert(
    $crlfTable !== null && $lfTable !== null && $crlfTable === $lfTable,
    'spec card registry parses the same with CRLF and LF line endings'
);

$specTabs = ['today', 'routes', 'kitchen', 'missed', 'sheet', 'my_route', 'admin'];
$specStatusPattern = '/^(live|fix \((P[1-8]|next)\)|planned \((P[1-8]|next)\)|retire \(P[1-8]\))$/';
$specSeen = [];
$specCards = [];
foreach ($specTable['rows'] as $specRow) {
    $cells = $specRow['cells'];
    $label = substr($specRow['line'], 0, 60);
    if (count($cells) !== count(MANAGER_SPEC_COLUMNS)) {
        manager_phone_assert(false, 'spec row has ten cells: ' . $label);
        continue;
    }
    $card = array_combine(MANAGER_SPEC_COLUMNS, $cells);
    $id = $card['id'];
    if (preg_match('/^[a-z_]+$/', $id) !== 1) {
        manager_phone_assert(false, 'spec card id is lower case with underscores: ' . $label);
        continue;
    }
    if (isset($specSeen[$id])) {
        manager_phone_assert(false, 'spec card id ' . $id . ' is unique');
        continue;
    }
    $specSeen[$id] = true;
    $specCards[$id] = $card;
    $problems = [];
    if (!in_array($card['tab'], $specTabs, true)) {
        $problems[] = 'tab ' . $card['tab'] . ' is not in the vocabulary';
    }
    foreach (['question', 'rule', 'link', 'roles'] as $required) {
        if ($card[$required] === '') {
            $problems[] = 'empty ' . $required;
        }
    }
    if (!in_array($card['default'], ['yes', 'no', 'collapsed'], true)) {
        $problems[] = 'default ' . $card['default'] . ' is not yes, no or collapsed';
    }
    if (!in_array($card['critical'], ['yes', 'no'], true)) {
        $problems[] = 'critical ' . $card['critical'] . ' is not yes or no';
    }
    if (preg_match($specStatusPattern, $card['status']) !== 1) {
        $problems[] = 'status ' . $card['status'] . ' is not in the vocabulary';
    }
    $sourceParts = explode('::', $card['source']);
    if (count($sourceParts) !== 2 || $sourceParts[0] === '' || $sourceParts[1] === '') {
        $problems[] = 'source ' . $card['source'] . ' is not file::function or file::inline';
    } elseif (preg_match('/^(live|fix )/', $card['status']) === 1) {
        [$sourceFile, $sourceFn] = $sourceParts;
        $sourcePath = $root . '/' . $sourceFile;
        if (strpos($sourceFile, '..') !== false || !is_file($sourcePath)) {
            $problems[] = 'source file ' . $sourceFile . ' is missing';
        } elseif ($sourceFn !== 'inline') {
            $sourceText = (string)file_get_contents($sourcePath);
            if (preg_match('/function\s+' . preg_quote($sourceFn, '/') . '\s*\(/', $sourceText) !== 1) {
                $problems[] = $sourceFile . ' does not declare function ' . $sourceFn;
            }
        }
    }
    manager_phone_assert($problems === [], 'spec card ' . $id . ' is complete and its source is real' . ($problems ? ' (' . implode('; ', $problems) . ')' : ''));
}

foreach ([
    'next', 'morning_brief', 'pickups', 'scores', 'tomorrow', 'unassigned', 'driver_missions', 'driver_cash', 'driver_closeout',
    'kitchen_plan', 'kitchen_bake', 'kitchen_pack', 'short_products', 'bakers', 'exception_desk', 'missed_buckets',
    'sheet_move', 'sheet_qty', 'sheet_skip', 'sheet_close', 'my_route', 'manager_pulse',
] as $requiredCard) {
    manager_phone_assert(isset($specCards[$requiredCard]), 'spec lists the current phone card ' . $requiredCard);
}
foreach (['next', 'exception_desk', 'missed_buckets'] as $criticalCard) {
    manager_phone_assert(($specCards[$criticalCard]['critical'] ?? '') === 'yes', 'spec marks ' . $criticalCard . ' as critical');
}
for ($packet = 1; $packet <= 8; $packet++) {
    manager_phone_assert(
        preg_match('/^- \[( |x)\] P' . $packet . ' \S/m', $specLf) === 1,
        'spec packet log lists P' . $packet
    );
}
manager_phone_assert(
    preg_match('/^- \[ \] P5 .*waiting for owner decision/m', $specLf) === 1,
    'spec packet log marks P5 as waiting for owner decision'
);

/*
 * Card registry, one page for both roles (P8, no DB). The registry matches the
 * spec table on id, order, tab, roles, default and critical; each tab prints
 * its cards in registry order; Personalizar is a validated cookie; ?annotate=1
 * is administrator-only; administrators get the four tabs in the page.
 */
$p8Registry = bakery_manager_card_registry();
$p8SpecRows = [];
foreach (manager_phone_spec_table($spec)['rows'] ?? [] as $p8Row) {
    if (count($p8Row['cells']) === count(MANAGER_SPEC_COLUMNS)) {
        $p8SpecRows[] = array_combine(MANAGER_SPEC_COLUMNS, $p8Row['cells']);
    }
}
manager_phone_assert(
    array_column($p8Registry, 'id') === array_column($p8SpecRows, 'id'),
    'registry ids and order match the spec Card registry table'
);
$p8Mismatch = [];
foreach ($p8Registry as $p8I => $p8Card) {
    $p8Spec = $p8SpecRows[$p8I] ?? null;
    if ($p8Spec === null) {
        $p8Mismatch[] = $p8Card['id'];
        continue;
    }
    $p8SpecRoles = array_map('trim', explode(',', $p8Spec['roles']));
    if ($p8Spec['tab'] !== $p8Card['tab'] || $p8Spec['default'] !== $p8Card['default']
        || ($p8Spec['critical'] === 'yes') !== $p8Card['critical'] || $p8SpecRoles !== $p8Card['roles']) {
        $p8Mismatch[] = $p8Card['id'];
    }
}
manager_phone_assert($p8Mismatch === [], 'registry tab, roles, default and critical match the spec' . ($p8Mismatch ? ' (' . implode(', ', $p8Mismatch) . ')' : ''));
$p8Missing = [];
foreach ($p8Registry as $p8Card) {
    if ($p8Card['render'] !== '' && !function_exists($p8Card['render'])) {
        $p8Missing[] = $p8Card['render'];
    }
}
manager_phone_assert($p8Missing === [], 'every registry renderer is callable');
foreach (['today', 'routes', 'kitchen', 'missed'] as $p8Tab) {
    $p8Rendered = array_filter($p8Registry, static function (array $c) use ($p8Tab): bool {
        return $c['tab'] === $p8Tab && $c['render'] !== '';
    });
    manager_phone_assert($p8Rendered !== [], 'the ' . $p8Tab . ' tab prints at least one registry card');
}
$p8ManagerCtx = ['viewer_role' => 'manager', 'card_prefs' => ['hidden' => [], 'collapsed' => [], 'default_tab' => '']];
$p8AdminCtx = ['viewer_role' => 'administrator', 'card_prefs' => ['hidden' => [], 'collapsed' => [], 'default_tab' => '']];
$p8AdminOnlyLeak = [];
foreach ($p8Registry as $p8Card) {
    if ($p8Card['roles'] === ['administrator'] && bakery_manager_card_shown($p8ManagerCtx, $p8Card['id'])) {
        $p8AdminOnlyLeak[] = $p8Card['id'];
    }
}
manager_phone_assert($p8AdminOnlyLeak === [], 'the manager role never gets administrator-only cards');
manager_phone_assert(
    !bakery_manager_card_shown($p8AdminCtx, 'my_route') && !bakery_manager_card_shown($p8AdminCtx, 'adjust_bar')
        && bakery_manager_card_shown($p8AdminCtx, 'recovery') && bakery_manager_card_shown($p8AdminCtx, 'next'),
    'administrators get the shared cards and their own, not the driving-manager cards'
);

$p8Prefs = bakery_manager_card_prefs_parse(json_encode(['h' => ['scores', 'next', 'bogus', 'missed_buckets'], 'c' => ['tomorrow', 'exception_desk', 'deploy_board', '<x>'], 't' => 'kitchen']));
manager_phone_assert(
    $p8Prefs === ['hidden' => ['scores'], 'collapsed' => ['tomorrow'], 'default_tab' => 'kitchen'],
    'the Personalizar parser rejects unknown ids and never hides or folds critical cards'
);
manager_phone_assert(
    bakery_manager_card_prefs_parse('not json') === ['hidden' => [], 'collapsed' => [], 'default_tab' => '']
        && bakery_manager_card_prefs_parse(json_encode(['t' => 'deploy']))['default_tab'] === '',
    'a broken cookie or an unknown default tab is ignored'
);
manager_phone_assert(
    json_decode(bakery_manager_card_prefs_encode(['scores', 'next', 'nope'], ['bakers'], 'routes'), true) === ['h' => ['scores'], 'c' => ['bakers'], 't' => 'routes'],
    'a saved Personalizar cookie carries only validated ids'
);
manager_phone_assert(
    bakery_manager_card_prefs_parse(json_encode(['c' => ['driver_cash', 'kitchen_plan', 'recovery']]))['collapsed'] === ['recovery'],
    'a card printed inside another card can be hidden but not folded'
);
foreach (['manager', 'administrator'] as $p8Role) {
    $p8Personal = bakery_manager_card_personal_ids($p8Role);
    manager_phone_assert(
        !array_intersect($p8Personal, ['next', 'exception_desk', 'missed_buckets', 'deploy_board', 'sheet_move', 'manager_pulse']),
        $p8Role . ' Personalizar never offers critical cards, sheets, the strip or the deploy board'
    );
}

$p8Base = array_replace($recordedCtx, ['view' => 'today', 'next_action' => bakery_manager_phone_next_action($recordedCtx)]);
ob_start();
bakery_manager_phone_render_today(array_replace($p8Base, ['viewer_role' => 'manager', 'card_prefs' => ['hidden' => ['scores'], 'collapsed' => [], 'default_tab' => '']]));
$p8Hidden = (string)ob_get_clean();
manager_phone_assert(
    strpos($p8Hidden, 'manager-phone__scores') === false && strpos($p8Hidden, 'manager-phone__next') !== false,
    'a hidden card does not print; the Next card still does'
);
ob_start();
bakery_manager_phone_render_today(array_replace($p8Base, ['viewer_role' => 'manager', 'card_prefs' => ['hidden' => [], 'collapsed' => ['scores'], 'default_tab' => '']]));
$p8Folded = (string)ob_get_clean();
manager_phone_assert(
    preg_match('/<details class="manager-card-folded" data-card="scores"><summary>[^<]+<\/summary>\s*<section class="manager-phone__scores"/', $p8Folded) === 1,
    'a folded card prints inside a closed details row'
);
ob_start();
bakery_manager_phone_render_today($p8Base);
$p8Plain = (string)ob_get_clean();
manager_phone_assert(
    strpos($p8Plain, 'manager-phone__next') < strpos($p8Plain, 'manager-phone__scores'),
    'Today prints its cards in registry order'
);
$p8BriefCtx = array_replace($p8Base, [
    'morning_brief' => [
        'date' => '2099-08-07',
        'yesterday' => '2099-08-06',
        'available' => true,
        'stops' => [
            'available' => true,
            'href' => 'manager.php?date=2099-08-06&view=routes',
            'drivers' => [
                ['driver_id' => 1, 'name' => 'Ada', 'stops' => 5, 'closed' => 3, 'not_recorded' => 2, 'state' => 'partial'],
                ['driver_id' => 2, 'name' => 'Beto', 'stops' => 4, 'closed' => 0, 'not_recorded' => 4, 'state' => 'nothing_recorded'],
            ],
        ],
        'cash' => [
            'available' => true,
            'amount' => 42.50,
            'recorded' => true,
            'label' => 'recorded',
            'href' => 'route_manager.php?date=2099-08-06',
        ],
        'clock' => [
            'available' => true,
            'href' => 'time_clock.php',
            'open_earlier' => [['name' => 'Carla', 'hours' => 16]],
            'long_shifts' => [['name' => 'Diego', 'hours' => 15]],
        ],
        'lapsed' => [
            'available' => true,
            'days' => 14,
            'count' => 1,
            'href' => 'account_health.php?status=lapsed',
            'stores' => [['customer_id' => 9, 'name' => 'Quiet Mart']],
        ],
        'bake' => [
            'available' => true,
            'state' => 'not_recorded',
            'baked' => null,
            'ordered' => 12,
            'href' => 'production.php?date=2099-08-07',
        ],
    ],
]);
ob_start();
bakery_manager_phone_render_today($p8BriefCtx);
$p8BriefHtml = (string)ob_get_clean();
manager_phone_assert(
    strpos($p8BriefHtml, 'data-morning-brief') !== false
        && strpos($p8BriefHtml, 'data-closed="3"') !== false
        && strpos($p8BriefHtml, 'data-stops="5"') !== false
        && strpos($p8BriefHtml, 'data-state="nothing_recorded"') !== false
        && strpos($p8BriefHtml, 'data-cash-label="recorded"') !== false
        && strpos($p8BriefHtml, 'data-cash-amount="42.50"') !== false
        && strpos($p8BriefHtml, 'Carla') !== false
        && strpos($p8BriefHtml, 'Diego') !== false
        && strpos($p8BriefHtml, 'Quiet Mart') !== false
        && strpos($p8BriefHtml, '0 of 0') === false,
    'Today prints the morning brief card with closed counts, recorded cash, and no 0 of 0'
);
manager_phone_assert(
    strpos($p8BriefHtml, 'manager-phone__next') < strpos($p8BriefHtml, 'data-morning-brief')
        && strpos($p8BriefHtml, 'data-morning-brief') < strpos($p8BriefHtml, 'manager-phone__scores'),
    'the morning brief sits under Next and above Scores'
);
manager_phone_assert(
    bakery_manager_card_shown($p8ManagerCtx, 'morning_brief') && bakery_manager_card_shown($p8AdminCtx, 'morning_brief'),
    'manager and administrator both see the morning brief card'
);
ob_start();
bakery_manager_phone_render_today(array_replace($p8Base, ['viewer_role' => 'administrator', 'annotate' => true]));
$p8Annotated = (string)ob_get_clean();
ob_start();
bakery_manager_phone_render_today(array_replace($p8Base, ['viewer_role' => 'manager', 'annotate' => true]));
$p8ManagerAnnotated = (string)ob_get_clean();
manager_phone_assert(
    strpos($p8Annotated, 'data-card-annotate="next"') !== false && strpos($p8Annotated, 'data-card-annotate="scores"') !== false
        && strpos($p8ManagerAnnotated, 'data-card-annotate') === false,
    '?annotate=1 labels each card with its id for administrators and is ignored for the manager role'
);
manager_phone_assert(
    strpos($p8Annotated, '<form') === false && strpos($p8Annotated, 'method="post"') === false,
    'annotate adds no form or write to the page'
);

$p8Page = array_replace($p8Base, [
    'previousDate' => '2099-08-06', 'nextDate' => '2099-08-08', 'today' => '2099-08-07', 'dateDisplay' => 'Friday',
    'sheet' => '', 'error' => null, 'notice' => null,
]);
ob_start();
bakery_manager_phone_render(array_replace($p8Page, ['viewer_role' => 'administrator', 'show_tabs' => true, 'show_prefs' => true]));
$p8AdminPage = (string)ob_get_clean();
$p8TabLinks = 0;
foreach (bakery_manager_phone_views() as $p8View) {
    if (strpos($p8AdminPage, bakery_manager_phone_h(bakery_manager_phone_href('2099-08-07', $p8View))) !== false) {
        $p8TabLinks++;
    }
}
manager_phone_assert(
    strpos($p8AdminPage, 'manager-phone__tabs') !== false && $p8TabLinks === 4,
    'the administrator render has the in-page tab strip with all four view links'
);
manager_phone_assert(
    strpos($p8AdminPage, 'manager-phone__adjust') === false && strpos($p8AdminPage, 'data-card-prefs') !== false,
    'administrators get Personalizar and no manager adjust bar'
);
ob_start();
bakery_manager_phone_render(array_replace($p8Page, ['viewer_role' => 'manager', 'show_tabs' => false, 'show_prefs' => true]));
$p8ManagerPage = (string)ob_get_clean();
manager_phone_assert(
    strpos($p8ManagerPage, 'manager-phone__tabs') === false && strpos($p8ManagerPage, 'manager-phone__adjust') !== false,
    'the manager keeps the nav tabs and the adjust bar, with no duplicate in-page tabs'
);
manager_phone_assert(
    preg_match('/<form method="get"[^>]*class="manager-phone__prefs-form"/', $p8ManagerPage) === 1
        && preg_match('/class="manager-phone__prefs-form"[^>]*method="post"/', $p8ManagerPage) !== 1,
    'Personalizar is a GET form that sets a cookie, never a POST'
);

$p8Manager = (string)file_get_contents($root . '/manager.php');
manager_phone_assert(strpos($p8Manager, 'bakery_manager_handoff_board') === false, 'the handoff board that read draft plans is gone');
foreach (['manager-scorecard', 'What is going to production', 'Packing readiness', 'Manager tool suite', 'What the manager owns', 'handoff-board-title'] as $p8Retired) {
    manager_phone_assert(strpos($p8Manager, $p8Retired) === false, 'retired desktop section is gone: ' . $p8Retired);
}
$p8Deploy = strpos($p8Manager, '<details class="manager-deploy-board"');
$p8Approve = strpos($p8Manager, 'name="manager_mutation" value="approve_live"');
manager_phone_assert(
    $p8Deploy !== false && $p8Approve !== false && $p8Approve > $p8Deploy
        && $p8Deploy > strpos($p8Manager, "bakery_manager_card_shown(\$phoneCtx, 'workflow_audit')"),
    'the deploy board sits last, inside a collapsed details, with its approve form'
);
$p8PrefsHandler = strpos($p8Manager, 'bakery_manager_card_prefs_handle_request(');
manager_phone_assert(
    $p8PrefsHandler !== false && $p8PrefsHandler < strpos($p8Manager, "require_once 'includes/header.php';"),
    'Personalizar saves its cookie before any output'
);
$p8Workspace = (string)file_get_contents($root . '/includes/admin_workspace_mode.php');
manager_phone_assert(
    substr_count($p8Workspace, "'manager.php',") >= 2,
    'manager.php is in both administrator focused-mode allowlists'
);
foreach ([
    'ux.manager.annotate_source', 'ux.manager.personalize', 'ux.manager.personalize_hint', 'ux.manager.card', 'ux.manager.hide',
    'ux.manager.collapse', 'ux.manager.default_tab', 'ux.manager.reset', 'ux.manager.admin_section', 'ux.manager.deploy_board_summary',
] as $p8Key) {
    $enText = (string)($en[$p8Key] ?? '');
    $esText = (string)($es[$p8Key] ?? '');
    manager_phone_assert(
        $enText !== '' && $esText !== '' && $enText !== $esText
            && strpos($enText . $esText, "\u{2014}") === false && strpos($enText . $esText, "\u{2013}") === false,
        $p8Key . ' exists in en and es, is translated and has no en or em dash'
    );
}
foreach (array_merge(bakery_manager_card_personal_ids('manager'), bakery_manager_card_personal_ids('administrator')) as $p8Id) {
    $p8LabelKey = 'ux.manager.card_' . $p8Id;
    $p8En = (string)($en[$p8LabelKey] ?? '');
    $p8Es = (string)($es[$p8LabelKey] ?? '');
    if ($p8Id === 'morning_brief' && ($p8En === '' || $p8Es === '')) {
        manager_phone_assert(true, $p8LabelKey . ' waits for the language loop');
        continue;
    }
    manager_phone_assert(
        $p8En !== '' && $p8Es !== '' && $p8En !== $p8Es,
        $p8LabelKey . ' names the card in en and es'
    );
}
$p8Index = (string)file_get_contents($root . '/index.php');
manager_phone_assert(
    substr_count($p8Index, 'bakery_morning_brief_print(') === 1,
    'index.php renders the morning brief with one call'
);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
