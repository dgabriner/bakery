<?php
/**
 * Sales Home today's plan: groups, last touch, snooze, statement count.
 * bakerysf_test only.
 *
 * Usage: php tests/run_sales_queue_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
define('ACCESS_ALLOWED', true);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/sales_queue.php';
require_once $root . '/includes/lead_signup.php';
require_once $root . '/includes/users_admin.php';

$db = check_mysql_connection();
$GLOBALS['db'] = $db;
bakery_assert_local_test_target($db);

$passed = 0;
$failed = 0;

function sales_queue_assert($ok, $message): void
{
    global $passed, $failed;
    if ($ok) {
        echo "PASS  $message\n";
        $passed++;
        return;
    }
    fwrite(STDERR, "FAIL  $message\n");
    $failed++;
}

$today = '2026-12-22';
$marker = 'SFL-Q-';
$userMarker = 'sfl-q-';
$db->prepare('DELETE FROM lead_activity WHERE lead_id IN (SELECT id FROM leads WHERE external_id LIKE ?)')->execute([$marker . '%']);
$db->prepare('DELETE FROM leads WHERE external_id LIKE ?')->execute([$marker . '%']);
$db->prepare('DELETE FROM users WHERE email LIKE ?')->execute([$userMarker . '%']);

$salesRoleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'sales' LIMIT 1")->fetchColumn();
$managerRoleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'manager' LIMIT 1")->fetchColumn();
sales_queue_assert($salesRoleId > 0, 'sales role exists for last-touch fixtures');
sales_queue_assert($managerRoleId > 0, 'manager role exists for last-touch fixtures');
$userInsert = $db->prepare(
    'INSERT INTO users (email, password_hash, display_name, role_id, is_active) VALUES (?, ?, ?, ?, 1)'
);
$userInsert->execute([$userMarker . 'sales@example.test', 'test', 'Queue Sales', $salesRoleId]);
$salesUserId = (int)$db->lastInsertId();
$userInsert->execute([$userMarker . 'manager@example.test', 'test', 'Queue Manager', $managerRoleId]);
$managerUserId = (int)$db->lastInsertId();

$insert = $db->prepare(
    'INSERT INTO leads (customer_name, contact_name, phone, email, contact_channel, address, neighborhood, notes, status, stage, external_id, next_action, next_action_date)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$insert->execute(['Queue Today', 'Ann', '4155550201', 'ann@example.test', 'Ann 4155550201', '10 Mission St', 'Mission', 'Keep today notes', 'new', 'New', $marker . 'TODAY', 'Call', $today]);
$todayId = (int)$db->lastInsertId();
$insert->execute(['Queue Overdue', 'Ben', '4155550202', 'ben@example.test', 'Ben 4155550202', '20 Valencia St', 'Mission', 'Keep overdue notes', 'contacted', 'Contacted', $marker . 'OVER', 'Call', '2026-12-19']);
$overdueId = (int)$db->lastInsertId();
$insert->execute(['Queue Long', 'Cam', '', '', '', '', 'Mission', '', 'new', 'New', $marker . 'LONG', 'Call', '2026-11-22']);
$longId = (int)$db->lastInsertId();
$insert->execute(['Queue Next', 'Dee', '4155550204', '', '', '40 Folsom St', 'SoMa', '', 'new', 'New', $marker . 'NEXT', 'Call', '2026-12-27']);
$nextId = (int)$db->lastInsertId();
$insert->execute(['Queue Never', 'Eve', '4155550205', '', '', '50 Howard St', 'SoMa', '', 'new', 'New', $marker . 'NEVER', 'Call', $today]);
$neverId = (int)$db->lastInsertId();
$insert->execute(['Queue Touch', 'Fay', '4155550207', '', '', '70 Mission St', 'Mission', '', 'new', 'New', $marker . 'TOUCH', 'Call', $today]);
$touchId = (int)$db->lastInsertId();

$activity = $db->prepare(
    'INSERT INTO lead_activity (lead_id, activity_date, user_id, note, stage_from, stage_to) VALUES (?, ?, ?, ?, ?, ?)'
);
$activity->execute([$todayId, '2026-12-01', $salesUserId, 'Older visit', 'New', 'New']);
$activity->execute([$todayId, '2026-12-10', $salesUserId, 'Newest visit', 'New', 'New']);
$activity->execute([$overdueId, '2026-12-18', $salesUserId, 'Called', 'Contacted', 'Contacted']);
$activity->execute([$touchId, '2026-12-22', $salesUserId, null, null, 'New']);
$activity->execute([$touchId, '2026-12-22', $managerUserId, 'Manager applied a zone', 'New', 'New']);
$activity->execute([$touchId, '2026-12-10', $salesUserId, 'Sales visit', 'New', 'New']);
$activity->execute([$neverId, '2026-12-22', null, null, null, 'New']);
$activity->execute([$neverId, '2026-12-21', $managerUserId, 'Imported cleanup', 'New', 'New']);

sales_queue_assert(bakery_sales_queue_bucket(['next_action_date' => $today], $today) === 'today', 'a lead due today lands in Today');
sales_queue_assert(bakery_sales_queue_bucket(['next_action_date' => '2026-12-19'], $today) === 'overdue', 'a lead due 3 days ago lands in Overdue');
sales_queue_assert(bakery_sales_queue_bucket(['next_action_date' => '2026-12-08'], $today) === 'overdue', 'a lead due 14 days ago stays in Overdue');
sales_queue_assert(bakery_sales_queue_bucket(['next_action_date' => '2026-12-07'], $today) === 'long', 'a lead due 15 days ago is Long overdue');
sales_queue_assert(bakery_sales_queue_bucket(['next_action_date' => '2026-11-22'], $today) === 'long', 'a lead due 30 days ago is Long overdue');
sales_queue_assert(bakery_sales_queue_bucket(['next_action_date' => '2026-12-27'], $today) === 'next', 'a lead due in 5 days lands in Next 7 days');
sales_queue_assert(bakery_sales_queue_bucket(['next_action_date' => '2026-12-29'], $today) === 'next', 'a lead due in 7 days stays in Next 7 days');
sales_queue_assert(bakery_sales_queue_bucket(['next_action_date' => '2026-12-30'], $today) === '', 'a lead due in 8 days stays off the plan');

$plan = bakery_sales_queue_plan($db, $today, false);
$idsIn = static function (array $groups): array {
    $ids = [];
    foreach ($groups as $rows) {
        foreach ($rows as $row) {
            $ids[] = (int)$row['id'];
        }
    }
    return $ids;
};
sales_queue_assert(in_array($todayId, $idsIn($plan['today']), true), 'Today group holds the lead due today');
sales_queue_assert(in_array($overdueId, $idsIn($plan['overdue']), true), 'Overdue group holds the lead due 3 days ago');
sales_queue_assert(in_array($nextId, $idsIn($plan['next']), true), 'Next 7 days holds the lead due in 5 days');
$longIds = [];
foreach (bakery_sales_queue_rows($db, $today) as $queueRow) {
    if (($queueRow['bucket'] ?? '') === 'long' && strpos((string)($queueRow['external_id'] ?? ''), $marker) === 0) {
        $longIds[] = (int)$queueRow['id'];
    }
}
sales_queue_assert($longIds === [$longId], 'the 30-day fixture is the long-overdue lead');
sales_queue_assert($plan['long_count'] >= 1, 'Long overdue shows a count only');
sales_queue_assert($plan['long'] === [], 'Long overdue stays collapsed until asked');
sales_queue_assert(!in_array($longId, $idsIn($plan['today']), true) && !in_array($longId, $idsIn($plan['overdue']), true), 'the 30-day lead is not listed in Today or Overdue');

$shown = bakery_sales_queue_plan($db, $today, true);
sales_queue_assert(in_array($longId, $idsIn($shown['long']), true), 'show lists the long-overdue lead');

$byId = [];
foreach (bakery_sales_queue_rows($db, $today) as $row) {
    $byId[(int)$row['id']] = $row;
}
sales_queue_assert(substr((string)($byId[$todayId]['last_touch'] ?? ''), 0, 10) === '2026-12-10', 'last touch is the newest sales activity row');
sales_queue_assert(($byId[$todayId]['touch_label'] ?? '') === bakery_t('sales_home.touch_days', ['days' => '12']), 'newest activity 12 days ago reads as 12 days');
sales_queue_assert(($byId[$neverId]['touch_label'] ?? '') === bakery_t('sales_home.touch_never'), 'a lead with no sales touch shows never');
sales_queue_assert(substr((string)($byId[$touchId]['last_touch'] ?? ''), 0, 10) === '2026-12-10', 'import-style and manager rows do not count as last touch');
sales_queue_assert(($byId[$touchId]['touch_label'] ?? '') === bakery_t('sales_home.touch_days', ['days' => '12']), 'a sales visit 12 days ago still reads as 12 days when later system rows exist');
sales_queue_assert(($byId[$longId]['phone_display'] ?? 'x') === '', 'a lead with no phone is marked');
sales_queue_assert(($byId[$longId]['address_display'] ?? 'x') === '', 'a lead with no address is marked');

$route = bakery_sales_queue_route_url(['10 Mission St', '20 Valencia St', '40 Folsom St']);
sales_queue_assert(strpos($route, 'https://www.google.com/maps/dir/') === 0, 'route link is a plain Maps directions URL');
sales_queue_assert(strpos($route, 'key=') === false, 'route link has no API key');
$many = [];
for ($i = 1; $i <= 12; $i++) {
    $many[] = $i . ' Stop St';
}
$capped = bakery_sales_queue_route_url($many);
sales_queue_assert(substr_count($capped, 'Stop') === BAKERY_SALES_QUEUE_ROUTE_STOPS, 'route link keeps at most 9 stops');

$beforeLead = $db->query('SELECT phone, email, contact_channel, contact_name, next_action, stage, notes, last_updated FROM leads WHERE id = ' . $todayId)->fetch(PDO::FETCH_ASSOC);
$beforeActs = (int)$db->query('SELECT COUNT(*) FROM lead_activity WHERE lead_id = ' . $todayId)->fetchColumn();
$beforeDate = (string)$db->query('SELECT next_action_date FROM leads WHERE id = ' . $todayId)->fetchColumn();
$snooze = bakery_sales_queue_snooze($db, $todayId, $salesUserId, $today);
$afterLead = $db->query('SELECT phone, email, contact_channel, contact_name, next_action, stage, notes, last_updated, next_action_date FROM leads WHERE id = ' . $todayId)->fetch(PDO::FETCH_ASSOC);
$afterDate = substr((string)($afterLead['next_action_date'] ?? ''), 0, 10);
$afterActs = (int)$db->query('SELECT COUNT(*) FROM lead_activity WHERE lead_id = ' . $todayId)->fetchColumn();
sales_queue_assert(!empty($snooze['ok']), 'snooze succeeds');
sales_queue_assert($beforeDate === $today && $afterDate === '2026-12-29', 'snooze moves a lead due today by 7 days');
sales_queue_assert($afterActs === $beforeActs + 1, 'snooze writes exactly one activity row');
sales_queue_assert(substr((string)($afterLead['last_updated'] ?? ''), 0, 10) === $today, 'snooze sets last_updated');
sales_queue_assert(
    (string)($afterLead['phone'] ?? '') === (string)($beforeLead['phone'] ?? '')
    && (string)($afterLead['email'] ?? '') === (string)($beforeLead['email'] ?? '')
    && (string)($afterLead['contact_channel'] ?? '') === (string)($beforeLead['contact_channel'] ?? '')
    && (string)($afterLead['contact_name'] ?? '') === (string)($beforeLead['contact_name'] ?? '')
    && (string)($afterLead['next_action'] ?? '') === (string)($beforeLead['next_action'] ?? '')
    && (string)($afterLead['stage'] ?? '') === (string)($beforeLead['stage'] ?? '')
    && (string)($afterLead['notes'] ?? '') === (string)($beforeLead['notes'] ?? ''),
    'snooze leaves phone, email, contact_channel, contact_name, next_action, stage, and notes unchanged'
);
$overdueBefore = $db->query('SELECT phone, email, contact_channel, contact_name, next_action, stage, notes FROM leads WHERE id = ' . $overdueId)->fetch(PDO::FETCH_ASSOC);
$overdueSnooze = bakery_sales_queue_snooze($db, $overdueId, $salesUserId, $today);
$overdueAfter = $db->query('SELECT phone, email, contact_channel, contact_name, next_action, stage, notes, next_action_date FROM leads WHERE id = ' . $overdueId)->fetch(PDO::FETCH_ASSOC);
$overdueDate = substr((string)($overdueAfter['next_action_date'] ?? ''), 0, 10);
sales_queue_assert(!empty($overdueSnooze['ok']), 'snooze succeeds for an overdue lead');
sales_queue_assert($overdueDate === '2026-12-29', 'an overdue lead snoozes to today + 7');
sales_queue_assert(
    (string)($overdueAfter['phone'] ?? '') === (string)($overdueBefore['phone'] ?? '')
    && (string)($overdueAfter['email'] ?? '') === (string)($overdueBefore['email'] ?? '')
    && (string)($overdueAfter['contact_channel'] ?? '') === (string)($overdueBefore['contact_channel'] ?? '')
    && (string)($overdueAfter['contact_name'] ?? '') === (string)($overdueBefore['contact_name'] ?? '')
    && (string)($overdueAfter['next_action'] ?? '') === (string)($overdueBefore['next_action'] ?? '')
    && (string)($overdueAfter['stage'] ?? '') === (string)($overdueBefore['stage'] ?? '')
    && (string)($overdueAfter['notes'] ?? '') === (string)($overdueBefore['notes'] ?? ''),
    'snooze on an overdue lead leaves contact and stage fields unchanged'
);
$nextDate = substr((string)$db->query('SELECT next_action_date FROM leads WHERE id = ' . $nextId)->fetchColumn(), 0, 10);
sales_queue_assert($nextDate === '2026-12-27', 'snooze does not change a different lead');

$homeSrc = (string)file_get_contents($root . '/sales_home.php');
$boardSrc = (string)file_get_contents($root . '/includes/sales_pipeline_board.php');
sales_queue_assert(strpos($homeSrc, 'bakery_sales_search_render') !== false, 'Sales Home uses the shared search block');
sales_queue_assert(strpos($boardSrc, 'bakery_sales_search_render') !== false, 'the pipeline board uses the shared search block');
sales_queue_assert(substr_count($homeSrc, 'name="q"') === 0, 'Sales Home does not keep a second search form');
sales_queue_assert(strpos($homeSrc, 'bakery_sales_pipeline_list') === false, 'Sales Home no longer loads the unlimited due list');

$thresholds = bakery_sales_queue_thresholds();
sales_queue_assert(
    $thresholds['overdue_days'] === 14 && $thresholds['next_days'] === 7 && $thresholds['route_stops'] === 9 && $thresholds['snooze_days'] === 7,
    'queue thresholds live in one constant block'
);

// Statement count: old Sales Home data path versus the new one, same connection.
$questions = static function (PDO $db): int {
    $row = $db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_ASSOC);
    return (int)($row['Value'] ?? 0);
};
$measure = static function (PDO $db, callable $work) use ($questions): int {
    $start = $questions($db);
    $work();
    $end = $questions($db);
    // The closing SHOW SESSION STATUS is itself one question.
    return $end - $start - 1;
};
$oldCount = $measure($db, static function () use ($db, $today): void {
    bakery_lead_signup_waiting($db);
    bakery_sales_home_counts($db);
    bakery_sales_pipeline_list($db, ['due' => '1'], $today);
});
require_once $root . '/includes/sales_accounts.php';
// Warm schema caches so the two counts below see the same statements.
bakery_sales_accounts_rows($db, $today);
$newCount = $measure($db, static function () use ($db, $today): void {
    bakery_lead_signup_waiting($db);
    bakery_sales_queue_plan($db, $today, false);
    bakery_sales_accounts_rows($db, $today);
});
$insert->execute(['Queue Extra', 'Fay', '4155550206', '', '', '60 Mission St', 'Mission', '', 'new', 'New', $marker . 'EXTRA', 'Call', $today]);
$extraCount = $measure($db, static function () use ($db, $today): void {
    bakery_lead_signup_waiting($db);
    bakery_sales_queue_plan($db, $today, false);
    bakery_sales_accounts_rows($db, $today);
});
echo "NOTE  old Sales Home data statements: {$oldCount}\n";
echo "NOTE  new Sales Home data statements: {$newCount}\n";
echo "NOTE  Sales Home request statements on main: " . BAKERY_SALES_HOME_STATEMENTS_BEFORE . "\n";
sales_queue_assert($newCount === $extraCount, 'adding a lead does not add a Sales Home query');
sales_queue_assert($newCount <= 6, 'new Sales Home data path stays a small fixed statement count');
sales_queue_assert(BAKERY_SALES_HOME_STATEMENTS_BEFORE === 12, 'before count recorded from the main Sales Home request is 12');

$db->prepare('DELETE FROM lead_activity WHERE lead_id IN (SELECT id FROM leads WHERE external_id LIKE ?)')->execute([$marker . '%']);
$db->prepare('DELETE FROM leads WHERE external_id LIKE ?')->execute([$marker . '%']);
$db->prepare('DELETE FROM users WHERE email LIKE ?')->execute([$userMarker . '%']);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
