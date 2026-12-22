<?php
/**
 * One-tap lead touches and sales lead-page saves.
 * bakerysf_test only. Asserts stored values.
 *
 * Usage: php tests/run_sales_touch_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
$db = require $root . '/tests/harness.php';
require_once $root . '/includes/sales_leads.php';
require_once $root . '/includes/sales_touch.php';
require_once $root . '/includes/hosted_migration_runtime.php';

$dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
assert_eq('bakerysf_test', $dbName, 'tests use bakerysf_test');

$sql = (string)file_get_contents($root . '/database/schema/135_lead_activity_kind.sql');
[$safe, $why] = bakery_hosted_migration_sql_safe($sql);
assert_true($safe, 'migration 135 passes the hosted additive policy (' . $why . ')');
assert_true(stripos($sql, 'ADD COLUMN kind VARCHAR(16)') !== false, 'migration adds nullable kind VARCHAR(16)');
assert_true(stripos($sql, 'ADD COLUMN IF') === false, 'migration uses plain ALTER TABLE ADD COLUMN');
assert_true(in_array('135_lead_activity_kind', include $root . '/includes/schema_git_ids.php', true), 'migration 135 is in the shipped id list');

if (!column_exists($db, 'lead_activity', 'kind')) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run_migrations.php');
    passthru($cmd, $migrateCode);
    assert_eq(0, $migrateCode, 'migrations apply on bakerysf_test');
    bakery_forget_column_exists('lead_activity', 'kind');
}
assert_true(column_exists($db, 'lead_activity', 'kind'), 'lead_activity.kind exists after migration');

$touchSrc = (string)file_get_contents($root . '/includes/sales_touch.php');
assert_true(strpos($touchSrc, "column_exists(\$db, 'lead_activity', 'kind')") !== false, 'touch logging checks whether kind exists');

function touch_session(string $role, int $userId): void
{
    $_SESSION = [
        'user_id' => $userId,
        'user_role_slug' => $role,
        'user_display_name' => 'Touch Test',
        'locale' => 'en',
    ];
}

function touch_user(PDO $db, string $roleSlug): int
{
    $role = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
    $role->execute([$roleSlug]);
    $roleId = (int)$role->fetchColumn();
    $stmt = $db->prepare(
        'INSERT INTO users (email, password_hash, display_name, role_id, is_active) VALUES (?, ?, ?, ?, 1)'
    );
    $stmt->execute([
        'touch-test-' . $roleSlug . '-' . bin2hex(random_bytes(3)) . '@example.test',
        password_hash('x', PASSWORD_DEFAULT),
        'Touch Test ' . $roleSlug,
        $roleId,
    ]);
    return (int)$db->lastInsertId();
}

$salesId = touch_user($db, 'sales');
touch_session('sales', $salesId);

$marker = 'SFL-TOUCH';
$db->prepare('DELETE FROM lead_activity WHERE lead_id IN (SELECT id FROM leads WHERE external_id LIKE ?)')->execute([$marker . '%']);
$db->prepare('DELETE FROM leads WHERE external_id LIKE ?')->execute([$marker . '%']);

$db->prepare(
    'INSERT INTO leads (customer_name, contact_name, phone, email, address, notes, status, stage, external_id, contact_channel, next_action, next_action_date)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    'Touch Test Bakery',
    'Touch Test Bakery',
    '4155550188',
    'touch@example.test',
    '10 Touch Street',
    'Keep this note',
    'new',
    'New',
    $marker . '-A',
    'IG @touchbakery ask for Rosa',
    'Bring samples Tuesday',
    date('Y-m-d', strtotime('+10 days')),
]);
$leadId = (int)$db->lastInsertId();

$before = $db->prepare('SELECT * FROM leads WHERE id = ?');
$before->execute([$leadId]);
$beforeRow = $before->fetch(PDO::FETCH_ASSOC);
$activityBefore = (int)$db->query('SELECT COUNT(*) FROM lead_activity WHERE lead_id = ' . $leadId)->fetchColumn();

$today = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime($today . ' +1 day'));
$logged = bakery_sales_touch_apply($db, [
    'internal_id' => (string)$leadId,
    'kind' => 'visit',
    'note' => 'Stopped by with a card',
    'activity_date' => $today,
    'followup' => 'tomorrow',
    'stage' => 'Contacted',
], $salesId);
assert_true(!empty($logged['ok']), 'one log_touch saves (' . (string)($logged['error'] ?? '') . ')');

$after = $db->prepare('SELECT * FROM leads WHERE id = ?');
$after->execute([$leadId]);
$afterRow = $after->fetch(PDO::FETCH_ASSOC);
assert_eq('Contacted', (string)$afterRow['stage'], 'touch sets the stage');
assert_eq($tomorrow, substr((string)$afterRow['next_action_date'], 0, 10), 'touch sets the next action date');
assert_eq('Bring samples Tuesday', (string)$afterRow['next_action'], 'touch keeps the existing next action text');
assert_eq((string)$beforeRow['phone'], (string)$afterRow['phone'], 'touch leaves phone alone');
assert_eq((string)$beforeRow['email'], (string)$afterRow['email'], 'touch leaves email alone');
assert_eq((string)$beforeRow['contact_channel'], (string)$afterRow['contact_channel'], 'touch leaves contact channel alone');
assert_eq((string)$beforeRow['notes'], (string)$afterRow['notes'], 'touch leaves notes alone');
assert_eq((string)$beforeRow['address'], (string)$afterRow['address'], 'touch leaves address alone');
assert_eq((string)$beforeRow['customer_name'], (string)$afterRow['customer_name'], 'touch leaves the business name alone');

$activityAfter = (int)$db->query('SELECT COUNT(*) FROM lead_activity WHERE lead_id = ' . $leadId)->fetchColumn();
assert_eq($activityBefore + 1, $activityAfter, 'one log_touch writes one activity row');
$act = $db->prepare('SELECT kind, note, stage_from, stage_to, activity_date FROM lead_activity WHERE lead_id = ? ORDER BY id DESC LIMIT 1');
$act->execute([$leadId]);
$actRow = $act->fetch(PDO::FETCH_ASSOC);
assert_eq('visit', (string)$actRow['kind'], 'activity stores the kind');
assert_eq('Stopped by with a card', (string)$actRow['note'], 'activity stores the note');
assert_eq('New', (string)$actRow['stage_from'], 'activity records the previous stage');
assert_eq('Contacted', (string)$actRow['stage_to'], 'activity records the new stage');
assert_eq($today, (string)$actRow['activity_date'], 'activity date is the touch date');

$kept = bakery_sales_leads_save($db, bakery_sales_leads_workspace_input($db, [
    'internal_id' => (string)$leadId,
    'name' => 'Touch Test Bakery',
    'contact_name' => 'Rosa',
    'phone' => '4155550188',
    'email' => 'touch@example.test',
    'contact_channel' => 'IG @touchbakery ask for Rosa',
    'address' => '10 Touch Street',
    'neighborhood' => '',
    'zone_id' => '',
    'stage' => 'Contacted',
    'next_action' => 'Visit',
    'next_action_date' => $tomorrow,
    'notes' => 'Keep this note',
]), $salesId);
assert_true(!empty($kept['ok']), 'sales form save succeeds');
$keptRow = $db->prepare('SELECT contact_channel, phone, email, contact_name FROM leads WHERE id = ?');
$keptRow->execute([$leadId]);
$keptData = $keptRow->fetch(PDO::FETCH_ASSOC);
assert_eq('IG @touchbakery ask for Rosa', (string)$keptData['contact_channel'], 'unchanged phone and email keep imported contact channel text');
assert_eq('Rosa', (string)$keptData['contact_name'], 'contact person is stored in contact_name');
assert_eq('Touch Test Bakery', (string)$db->query('SELECT customer_name FROM leads WHERE id = ' . $leadId)->fetchColumn(), 'business name stays on the lead name');

$cleared = bakery_sales_leads_save($db, bakery_sales_leads_workspace_input($db, [
    'internal_id' => (string)$leadId,
    'name' => 'Touch Test Bakery',
    'contact_name' => 'Rosa',
    'phone' => '',
    'email' => 'touch@example.test',
    'contact_channel' => 'IG @touchbakery ask for Rosa',
    'address' => '10 Touch Street',
    'stage' => 'Contacted',
    'next_action' => 'Visit',
    'next_action_date' => $tomorrow,
    'notes' => 'Keep this note',
]), $salesId);
assert_true(!empty($cleared['ok']), 'clearing the phone saves');
$clearedPhone = $db->query('SELECT phone, contact_channel FROM leads WHERE id = ' . $leadId)->fetch(PDO::FETCH_ASSOC);
assert_true($clearedPhone['phone'] === null || (string)$clearedPhone['phone'] === '', 'clearing the phone clears it');
assert_eq('IG @touchbakery ask for Rosa', (string)$clearedPhone['contact_channel'], 'clearing the phone still keeps imported channel text');

$customerId = (int)$db->query('SELECT id FROM customers ORDER BY id ASC LIMIT 1')->fetchColumn();
assert_true($customerId > 0, 'a customer exists to link');
$db->prepare("UPDATE leads SET customer_id = ?, stage = 'Won', status = 'converted' WHERE id = ?")->execute([$customerId, $leadId]);
$blocked = bakery_sales_leads_save($db, bakery_sales_leads_workspace_input($db, [
    'internal_id' => (string)$leadId,
    'name' => 'Touch Test Bakery',
    'contact_name' => 'Rosa',
    'phone' => '',
    'email' => 'touch@example.test',
    'contact_channel' => 'IG @touchbakery ask for Rosa',
    'address' => '10 Touch Street',
    'stage' => 'Contacted',
    'notes' => 'Keep this note',
]), $salesId);
assert_eq('linked_won', (string)($blocked['error'] ?? ''), 'a lead linked to a customer cannot leave Won through the sales form');
assert_eq('Won', (string)$db->query('SELECT stage FROM leads WHERE id = ' . $leadId)->fetchColumn(), 'linked lead stays Won');
assert_true(bakery_sales_leads_sales_write_blocked($db, [
    'action' => 'save',
    'internal_id' => (string)$leadId,
    'stage' => 'Lost',
], ''), 'write guard blocks leaving Won on a linked lead');
assert_true(!bakery_sales_leads_sales_write_blocked($db, [
    'action' => 'log_touch',
    'internal_id' => (string)$leadId,
    'kind' => 'visit',
    'stage' => '',
], ''), 'sales may still log a visit on a linked Won lead');
assert_true(!bakery_sales_leads_sales_write_blocked($db, [
    'action' => 'log_touch',
    'internal_id' => (string)$leadId,
    'kind' => 'not_interested',
    'note' => 'Closed',
], ''), 'a not-interested touch on a linked Won lead is not a bare refusal');
$lostTouch = bakery_sales_touch_apply($db, [
    'internal_id' => (string)$leadId,
    'kind' => 'not_interested',
    'note' => 'They closed',
    'activity_date' => $today,
], $salesId);
assert_eq('linked_won', (string)($lostTouch['error'] ?? ''), 'not interested cannot move a linked Won lead to Lost');
assert_eq('Won', (string)$db->query('SELECT stage FROM leads WHERE id = ' . $leadId)->fetchColumn(), 'linked lead stays Won after a refused not-interested touch');

$managerId = touch_user($db, 'manager');
touch_session('manager', $managerId);
$managerMove = bakery_sales_leads_save($db, [
    'internal_id' => (string)$leadId,
    'external_id' => $marker . '-A',
    'name' => 'Touch Test Bakery',
    'stage' => 'Contacted',
    'notes' => 'Keep this note',
], $managerId);
assert_true(!empty($managerMove['ok']), 'a manager save can still move a linked lead out of Won (' . (string)($managerMove['error'] ?? '') . ')');
assert_eq('Contacted', (string)$db->query('SELECT stage FROM leads WHERE id = ' . $leadId)->fetchColumn(), 'manager save moved the linked lead out of Won');
$db->prepare('DELETE FROM users WHERE id = ?')->execute([$managerId]);
touch_session('sales', $salesId);

$created = bakery_sales_leads_save($db, bakery_sales_leads_workspace_input($db, [
    'name' => 'Touch Test New Shop',
    'contact_name' => 'Luis',
    'phone' => '4155550177',
    'email' => '',
    'address' => '2 New Street',
    'stage' => 'New',
]), $salesId);
assert_true(!empty($created['ok']), 'sales can add a lead');
$newRow = $db->prepare('SELECT customer_name, contact_name FROM leads WHERE id = ?');
$newRow->execute([(int)$created['id']]);
$newData = $newRow->fetch(PDO::FETCH_ASSOC);
assert_eq('Touch Test New Shop', (string)$newData['customer_name'], 'new lead keeps the business name');
assert_eq('Luis', (string)$newData['contact_name'], 'new lead stores the contact person, not the business name');

$oldDate = bakery_sales_touch_apply($db, [
    'internal_id' => (string)$created['id'],
    'kind' => 'call',
    'note' => '',
    'activity_date' => date('Y-m-d', strtotime($today . ' -8 days')),
    'followup' => 'tomorrow',
], $salesId);
assert_eq('bad_touch_date', (string)($oldDate['error'] ?? ''), 'a touch older than 7 days is refused');

if (column_exists($db, 'lead_activity', 'kind')) {
    $db->exec('ALTER TABLE lead_activity DROP COLUMN kind');
    bakery_forget_column_exists('lead_activity', 'kind');
}
assert_true(!column_exists($db, 'lead_activity', 'kind'), 'kind column can be absent before the migration');
$fallbackLead = bakery_sales_leads_save($db, bakery_sales_leads_workspace_input($db, [
    'name' => 'Touch Test Fallback',
    'phone' => '4155550166',
    'stage' => 'New',
]), $salesId);
assert_true(!empty($fallbackLead['ok']), 'fallback lead saves');
$fallbackId = (int)$fallbackLead['id'];
$fallbackTouch = bakery_sales_touch_apply($db, [
    'internal_id' => (string)$fallbackId,
    'kind' => 'call',
    'note' => 'Left a message',
    'activity_date' => $today,
    'followup' => 'tomorrow',
], $salesId);
assert_true(!empty($fallbackTouch['ok']), 'a touch still saves before the kind column exists (' . (string)($fallbackTouch['error'] ?? '') . ')');
$fallbackNote = (string)$db->query('SELECT note FROM lead_activity WHERE lead_id = ' . $fallbackId . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
assert_true(strpos($fallbackNote, 'Left a message') !== false, 'the pre-migration touch still writes an activity note');
assert_eq($tomorrow, substr((string)$db->query('SELECT next_action_date FROM leads WHERE id = ' . $fallbackId)->fetchColumn(), 0, 10), 'the pre-migration touch still sets the follow-up date');
$db->exec('ALTER TABLE lead_activity ADD COLUMN kind VARCHAR(16) NULL');
bakery_forget_column_exists('lead_activity', 'kind');
assert_true(column_exists($db, 'lead_activity', 'kind'), 'kind column is restored after the fallback check');

$_SESSION['locale'] = 'en';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}
assert_eq('Log a touch', bakery_sales_copy('sales_touch.title'), 'English fallback shows Log a touch before the catalog key exists');
assert_eq('Visit', bakery_sales_touch_kind_label('visit'), 'English kind fallback is Visit, not the raw key');
$_SESSION['locale'] = 'es';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}
assert_eq('Registrar visita', bakery_sales_copy('sales_touch.title'), 'Spanish fallback shows Registrar visita before the catalog key exists');
assert_eq('Visita', bakery_sales_touch_kind_label('visit'), 'Spanish kind fallback is Visita, not the raw key');
$_SESSION['locale'] = 'en';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}

$pageSrc = (string)file_get_contents($root . '/includes/sales_workspace_page.php');
assert_true(strpos($pageSrc, "bakery_sales_copy('sales_touch.title')") !== false, 'lead page uses the copy helper for the touch title');
assert_true(strpos($pageSrc, "bakery_t('sales_touch.title')") === false, 'lead page does not print the raw sales_touch.title key');
assert_true(strpos($pageSrc, "bakery_t('leads.activity_title')") !== false, 'activity heading uses leads.activity_title');
assert_true(strpos($pageSrc, 'leads.stage.') !== false, 'activity stage names go through the language catalog');
assert_true(strpos($pageSrc, '$_POST') !== false, 'a failed save can re-show typed values');
assert_true(strpos($pageSrc, 'tel:') !== false && strpos($pageSrc, 'sms:') !== false, 'lead page has tap-to-call and text links');
assert_true(strpos($pageSrc, 'google.com/maps/dir/') !== false, 'lead page has a Maps directions link');

$db->prepare('DELETE FROM lead_activity WHERE lead_id IN (SELECT id FROM leads WHERE external_id LIKE ? OR customer_name LIKE ?)')
    ->execute([$marker . '%', 'Touch Test%']);
$db->prepare('UPDATE leads SET customer_id = NULL WHERE customer_name LIKE ?')->execute(['Touch Test%']);
$db->prepare('DELETE FROM leads WHERE external_id LIKE ? OR customer_name LIKE ?')->execute([$marker . '%', 'Touch Test%']);
$db->prepare('DELETE FROM users WHERE id = ?')->execute([$salesId]);

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
