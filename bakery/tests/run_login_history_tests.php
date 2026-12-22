<?php
/**
 * Login History insight contracts.
 * Usage: php tests/run_login_history_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
if (!defined('BASE_URL')) {
    define('BASE_URL', '/');
}
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once dirname(__DIR__) . '/includes/i18n.php';
require_once dirname(__DIR__) . '/includes/navigation_catalog.php';
require_once dirname(__DIR__) . '/includes/login_history_insights.php';

$failed = 0;
function login_history_assert($condition, $message): void
{
    global $failed;
    if ($condition) {
        echo "PASS  {$message}\n";
        return;
    }
    fwrite(STDERR, "FAIL  {$message}\n");
    $failed++;
}

login_history_assert(bakery_login_history_page_key('/bakery/production.php?date=2026-08-17') === 'production', 'page key strips path, query, and suffix');
login_history_assert(bakery_login_history_page_key('pack_list.php') === 'pack_list', 'page key accepts a bare script name');
login_history_assert(bakery_login_history_page_key('') === '', 'empty path has no page key');

$filters = bakery_login_history_parse_filters(['range' => '7d', 'page' => 2], '2026-08-17');
login_history_assert($filters['from'] === '2026-08-11' && $filters['until'] === '2026-08-17', '7-day range fills from/until');
login_history_assert($filters['view'] === 'overview', 'missing view defaults to overview');
login_history_assert($filters['page'] === 2, 'pagination page is kept separate from module filter');

$moduleFilters = bakery_login_history_parse_filters(['module' => 'Daily_Orders.php', 'subject' => 's-4', 'view' => 'usage']);
login_history_assert($moduleFilters['module'] === 'daily_orders', 'module filter normalizes to a page key');
login_history_assert($moduleFilters['user_id'] === 4 && $moduleFilters['subject'] === 's-4', 'staff subject maps to user_id');

$customerFilters = bakery_login_history_parse_filters(['subject' => 'c-9']);
login_history_assert($customerFilters['customer_id'] === 9 && $customerFilters['user_id'] === 0, 'customer subject maps to customer_id');

login_history_assert(bakery_login_history_duration(12) === '12 sec' || bakery_login_history_duration(12) === bakery_t('login_history.duration_sec', ['n' => 12]), 'short duration uses seconds');
login_history_assert(bakery_login_history_is_live(['outcome' => 'success', 'logout_at' => null, 'last_seen_at' => date('Y-m-d H:i:s')], time()), 'recent successful session is live');
login_history_assert(!bakery_login_history_is_live(['outcome' => 'success', 'logout_at' => date('Y-m-d H:i:s'), 'last_seen_at' => date('Y-m-d H:i:s')]), 'logged-out session is not live');

$days = bakery_login_history_fill_days('2026-08-01', '2026-08-03', ['2026-08-02' => ['signins' => 4]], ['signins' => 0, 'pages' => 0]);
login_history_assert(count($days) === 3 && (int)$days[1]['signins'] === 4 && (int)$days[0]['signins'] === 0, 'daily series fills missing days');

$heat = bakery_login_history_heatmap_grid([['weekday' => 0, 'hour' => 6, 'n' => 5], ['weekday' => 0, 'hour' => 6, 'n' => 2]]);
login_history_assert($heat['grid'][0][6] === 7 && $heat['max'] === 7, 'heatmap accumulates matching cells and tracks max');

$transitions = bakery_login_history_transitions_from_paths([
    ['production', 'production', 'pack_list', 'driver_load'],
    ['production', 'pack_list'],
]);
login_history_assert($transitions[0]['from'] === 'production' && $transitions[0]['to'] === 'pack_list' && $transitions[0]['n'] === 2, 'workflow transitions collapse repeats and count pairs');

$url = bakery_login_history_url(['view' => 'overview', 'user_id' => 0], ['view' => 'time', 'q' => 'Ana']);
login_history_assert(strpos($url, 'view=') === false && strpos($url, 'q=Ana') !== false, 'overview view is omitted from URLs and empty ids drop');

$defaultFilters = bakery_login_history_parse_filters([], '2026-08-17');
login_history_assert($defaultFilters['range'] === '14d' && $defaultFilters['from'] === '2026-08-04' && $defaultFilters['until'] === '2026-08-17', 'empty GET defaults to the last 14 days');
login_history_assert(!bakery_login_history_has_filters($defaultFilters), 'default 14-day window is not treated as an extra filter');

$prev = bakery_login_history_previous_window($defaultFilters);
login_history_assert($prev !== null && $prev['from'] === '2026-07-21' && $prev['until'] === '2026-08-03' && (int)$prev['days'] === 14, 'previous window is the equal-length period before from');

$deltaUp = bakery_login_history_delta(12, 8);
login_history_assert($deltaUp['direction'] === 'up' && $deltaUp['pct'] === 50, 'delta reports percent up versus previous');
$deltaFlat = bakery_login_history_delta(100, 99);
login_history_assert($deltaFlat['direction'] === 'flat', 'delta treats a 1% change as flat');

login_history_assert(in_array('login_audit_api', bakery_login_history_noise_pages(), true), 'heartbeat and API pages are treated as telemetry noise');
login_history_assert(in_array('client_error_api', bakery_login_history_noise_pages(), true), 'client error beacon is treated as telemetry noise');
login_history_assert(bakery_login_history_screen_href('login_audit_api') === '', 'noise pages do not get an open-screen link');
login_history_assert(strpos(bakery_login_history_screen_href('production'), 'production.php') !== false, 'real screens get an open-screen href');

$pageSource = (string)file_get_contents(dirname(__DIR__) . '/login_history.php');
$en = require dirname(__DIR__) . '/lang/en.php';
$es = require dirname(__DIR__) . '/lang/es.php';
login_history_assert(strpos($pageSource, 'browser-errors') !== false, 'Login History overview has a browser errors section');
login_history_assert(in_array('client_errors', bakery_login_history_views(), true), 'client errors is a login history view');
$clientErrorFilters = bakery_login_history_parse_filters([
    'view' => 'client_errors',
    'page_path' => "driver.php\n",
    'user_id' => 2,
    'from' => '2026-10-14',
    'until' => '2026-10-14',
], '2026-10-14');
login_history_assert(
    $clientErrorFilters['view'] === 'client_errors'
        && $clientErrorFilters['page_path'] === 'driver.php'
        && $clientErrorFilters['user_id'] === 2
        && $clientErrorFilters['from'] === '2026-10-14',
    'client errors filters keep user, page, and date'
);
login_history_assert(bakery_login_history_has_filters($clientErrorFilters), 'a page path counts as an active filter');
login_history_assert(strpos($pageSource, "'client_errors'") !== false && strpos($pageSource, 'name="page_path"') !== false, 'client errors tab and page filter are on Login History');
login_history_assert(isset($en['login_history.view_client_errors'], $es['login_history.view_client_errors'], $en['login_history.client_errors_reference'], $es['login_history.client_errors_reference']), 'client errors i18n keys exist in EN and ES');
login_history_assert(isset($en['login_history.browser_errors']) && isset($es['login_history.browser_errors']), 'browser errors i18n keys exist in EN and ES');
login_history_assert(isset($en['error.something_failed']) && isset($es['error.something_failed']), 'shell toast i18n keys exist in EN and ES');

$grouped = bakery_login_history_group_timeline([
    ['timestamp' => strtotime('2026-08-17 08:00:00'), 'title' => 'a'],
    ['timestamp' => strtotime('2026-08-17 09:00:00'), 'title' => 'b'],
    ['timestamp' => strtotime('2026-08-16 18:00:00'), 'title' => 'c'],
]);
login_history_assert(count($grouped) === 2 && count($grouped['2026-08-17']) === 2 && count($grouped['2026-08-16']) === 1, 'investigation timeline groups by calendar day');

$matched = bakery_login_history_match_workflows([
    ['from_key' => 'production', 'to_key' => 'pack_list', 'n' => 4],
    ['from_key' => 'other', 'to_key' => 'nowhere', 'n' => 9],
]);
login_history_assert(count($matched) === 1 && $matched[0]['from_key'] === 'production', 'known bakery workflows match consecutive screen pairs');

$ago = bakery_login_history_ago(date('Y-m-d H:i:s', time() - 30), time());
login_history_assert($ago === 'Just now' || $ago === bakery_t('login_history.ago_just_now'), 'relative time uses just-now for recent events');

$csv = bakery_login_history_csv_row([
    'login_at' => '2026-08-17 08:00:00',
    'display_name' => 'Ana',
    'gps_latitude' => '32.1',
    'gps_longitude' => '-110.9',
]);
login_history_assert(!in_array('32.1', $csv, true) && !in_array('-110.9', $csv, true), 'CSV export does not include GPS coordinates');

$brief = bakery_login_history_briefing_lines([
    'live_count' => 0,
    'failures' => 3,
    'peak_hour' => 0,
    'quiet_roles' => ['Bakers'],
    'delta_signins' => ['direction' => 'down', 'pct' => 20],
]);
login_history_assert(count($brief) >= 3, 'briefing covers quiet floor, failures, peak hour, and comparison');

$production = bakery_login_history_page_meta('production.php');
login_history_assert($production['key'] === 'production' && $production['area'] === 'production', 'catalog maps Daily Production into the production area');
$portal = bakery_login_history_page_meta('customer_portal_calendar.php');
login_history_assert($portal['area'] === 'customer_portal', 'customer portal screens have their own area');

$root = dirname(__DIR__);
$page = file_get_contents($root . '/login_history.php');
$css = file_get_contents($root . '/css/login_history.css');
$insights = file_get_contents($root . '/includes/login_history_insights.php');
login_history_assert($page !== false && strpos($page, 'login_history_insights.php') !== false, 'portal loads insight helpers');
login_history_assert($page !== false && strpos($page, "view' => 'time'") !== false, 'portal exposes an over-time layer');
login_history_assert($page !== false && strpos($page, "view' => 'usage'") !== false, 'portal exposes a usage and workflow layer');
login_history_assert($page !== false && strpos($page, "view' => 'live'") !== false, 'portal exposes a live-session layer');
login_history_assert($page !== false && strpos($page, 'css/login_history.css') !== false, 'portal uses extracted login history CSS');
login_history_assert($css !== false && strpos($css, '.login-history-heat') !== false, 'CSS includes the weekday/hour heatmap');
login_history_assert($insights !== false && strpos($insights, 'LAG(') !== false, 'workflow query uses consecutive page steps');
login_history_assert($insights !== false && strpos($insights, "'skip_time' => true") !== false, 'live presence ignores the historical date window');
login_history_assert($page !== false && strpos($page, 'login-history-briefing') !== false, 'portal renders a briefing strip');
login_history_assert($page !== false && strpos($page, "export' => 'csv'") !== false, 'portal exposes CSV export');
login_history_assert($page !== false && strpos($page, 'login-history-roles') !== false, 'portal exposes a role presence board');
login_history_assert($page !== false && strpos($page, 'history-day') !== false, 'investigation timeline is grouped by day');
login_history_assert($page !== false && strpos($page, 'login-history-filters__more') !== false, 'advanced filters sit behind a collapsed details block');
login_history_assert($page !== false && strpos($page, "'timeline' => \$filterKey") !== false, 'timeline filter is URL-backed');
login_history_assert($page !== false && strpos($page, 'login_history.load_older') !== false, 'older events can be loaded');
login_history_assert($page !== false && strpos($page, 'login_history.investigate_actions') !== false, 'session cards link to action history');
login_history_assert($page !== false && strpos($page, 'login_history.show_session_trail') !== false, 'session cards can expand a trail');
login_history_assert($css !== false && strpos($css, '.login-history-briefing') !== false, 'CSS includes briefing chrome');
login_history_assert($css !== false && strpos($css, '.login-history-session-trail') !== false, 'CSS includes session trail chrome');
login_history_assert($insights !== false && strpos($insights, 'bakery_login_history_load_dwell') !== false, 'dwell time is aggregated from consecutive page views');
login_history_assert($insights !== false && strpos($insights, 'function bakery_login_history_load_session_trail') !== false, 'session trail helper exists');
$trailAt = strpos((string)$insights, 'function bakery_login_history_load_session_trail');
$dwellAt = strpos((string)$insights, 'function bakery_login_history_load_dwell');
$trailSection = ($trailAt !== false && $dwellAt > $trailAt) ? substr((string)$insights, $trailAt, $dwellAt - $trailAt) : '';
login_history_assert(
    strpos($trailSection, "bakery_login_history_translate('login_history.activity_action'") !== false
        && strpos($trailSection, 'ucwords(') === false,
    'session trail titles without a page name use the translated activity label'
);
login_history_assert($insights !== false && strpos($insights, "'timeline' =>") !== false, 'filters parse timeline kind');

$timelineFilters = bakery_login_history_parse_filters(['timeline' => 'action', 'timeline_offset' => 500, 'user_id' => 3], '2026-08-17');
login_history_assert($timelineFilters['timeline'] === 'action' && $timelineFilters['timeline_offset'] === 500, 'timeline filter and offset parse');
login_history_assert(strpos(bakery_login_history_url(['timeline' => 'action'], $timelineFilters), 'timeline=action') !== false, 'action timeline stays in URLs');

$auditHelper = file_get_contents($root . '/includes/login_audit.php');
$migrations = file_get_contents($root . '/scripts/run_migrations.php');
login_history_assert($auditHelper !== false && strpos($auditHelper, '036_login_audit_activity.sql') !== false, 'runtime schema ensure can create login_audit_activity');
login_history_assert($migrations !== false && strpos($migrations, 'Applying migration 036_login_audit_activity (table missing despite applied flag)') !== false, 'migration 036 recreates the activity table if the applied flag is stale');

$en = include $root . '/lang/en.php';
$es = include $root . '/lang/es.php';
$enKeys = array_values(array_filter(array_keys($en), static function ($key) {
    return strpos((string)$key, 'login_history.') === 0 || $key === 'page.login_history';
}));
$missingEs = [];
foreach ($enKeys as $key) {
    if (!array_key_exists($key, $es)) {
        $missingEs[] = $key;
    }
}
login_history_assert($missingEs === [], 'login history i18n keys exist in es.php' . ($missingEs ? (' missing: ' . implode(',', $missingEs)) : ''));
login_history_assert(($en['page.login_history'] ?? '') === 'Login History', 'English page title exists');
login_history_assert(bakery_login_history_event_type_label('delivery_completed') === 'Delivery completed', 'event type titles use the English lang key');
$_SESSION['locale'] = 'es';
bakery_reset_locale_cache();
login_history_assert(bakery_login_history_event_type_label('delivery_completed') === 'Entrega completada', 'event type titles use the Spanish lang key');
$unknownEvent = bakery_login_history_event_type_label('not_a_known_type');
login_history_assert(
    $unknownEvent === 'Acción registrada (not_a_known_type)' && strpos($unknownEvent, 'Not A Known') === false,
    'unknown event types are not title-cased in English'
);
$_SESSION['locale'] = 'en';
bakery_reset_locale_cache();
foreach (['login_history.actions_lead', 'login_history.browser_errors_lead'] as $dashKey) {
    login_history_assert(
        strpos((string)($en[$dashKey] ?? ''), "\u{2014}") === false
            && strpos((string)($en[$dashKey] ?? ''), "\u{2013}") === false
            && strpos((string)($es[$dashKey] ?? ''), "\u{2014}") === false
            && strpos((string)($es[$dashKey] ?? ''), "\u{2013}") === false,
        $dashKey . ' has no em dash or en dash'
    );
}
login_history_assert(
    strpos((string)$insights, "ucwords(str_replace('_', ' ', (string)\$row['event_type']))") === false
        && strpos((string)$insights, "ucwords(str_replace('_', ' ', (string)\$action['event_type']))") === false
        && strpos((string)$insights, 'function bakery_login_history_event_type_label') !== false,
    'event type titles go through lang keys'
);

$adminItems = [];
foreach (bakery_navigation_groups_for_role('administrator') as $group) {
    $adminItems = array_merge($adminItems, array_column($group['items'], 'href'));
}
login_history_assert(in_array('login_history.php', $adminItems, true), 'administrators still receive Login History in the Administration');

require_once dirname(__DIR__) . '/includes/login_usage.php';
$keptChoices = bakery_login_usage_sanitize_choices([
    'date' => '2026-11-18',
    'tab' => 'Route',
    'view' => 'surveys',
    'filter' => '12',
    'step' => 'photo',
    'status' => 'in',
    'note' => 'Ana wrote a private note',
    'quantity' => '40',
]);
login_history_assert(
    bakery_login_usage_sanitize_choices('{"date":"2026-11-18","note":"secret note","step":"photo"}')
        === ['date' => '2026-11-18', 'step' => 'photo'],
    'a browser JSON choice string keeps the date and step and drops free text'
);
login_history_assert(bakery_login_usage_sanitize_action('delivery_completed') === 'delivery_completed', 'a slug action is kept');
login_history_assert(bakery_login_usage_sanitize_action('Customer Secret') === '', 'free text is not an action name');
login_history_assert(bakery_login_usage_sanitize_outcome('finished') === 'finished', 'finished is an outcome');
login_history_assert(bakery_login_usage_sanitize_outcome('typed') === '', 'unknown outcomes are dropped');
login_history_assert(
    bakery_login_usage_collapse_labels(['Pack', 'Pack', 'Pack', 'Route']) === ['Pack ×3', 'Route'],
    'repeated in-page steps collapse to a count'
);
$usageJs = (string)file_get_contents(dirname(__DIR__) . '/includes/login_audit.js');
login_history_assert(strpos($usageJs, 'usage_batch') !== false && strpos($usageJs, 'bakeryUsageTrack') !== false, 'the browser records in-page steps (queued into one usage_batch beacon)');
login_history_assert(strpos($pageSource, 'usage-friction') !== false && strpos($pageSource, 'usage-stream') !== false, 'Login History Usage shows friction and the step stream');
login_history_assert(isset($en['login_history.usage_friction_title'], $es['login_history.usage_friction_title'], $en['login_history.schema_usage'], $es['login_history.schema_usage']), 'usage step i18n keys exist in EN and ES');

require_once dirname(__DIR__) . '/tests/isolate_test_db.php';
require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/database.php';
require_once dirname(__DIR__) . '/includes/test_target_guard.php';
require_once dirname(__DIR__) . '/includes/login_audit.php';
$db = check_mysql_connection();
bakery_assert_local_test_target($db);
login_history_assert((string)$db->query('SELECT DATABASE()')->fetchColumn() === 'bakerysf_test', 'login history retention tests use bakerysf_test');

$retentionSrc = (string)file_get_contents(dirname(__DIR__) . '/scripts/log_retention.php');
login_history_assert(strpos($retentionSrc, '--apply') !== false && strpos($retentionSrc, 'DRY-RUN') !== false, 'log retention is dry-run unless --apply is passed');
login_history_assert(strpos($retentionSrc, 'LIMIT " . (int)BAKERY_LOG_RETENTION_BATCH') !== false || strpos($retentionSrc, 'LIMIT 2000') !== false, 'log retention deletes in batches of 2000');
login_history_assert(
    strpos($retentionSrc, "bakery_log_retention_table(\$db, 'login_audit_activity'") < strpos($retentionSrc, "bakery_log_retention_table(\$db, 'login_audit',"),
    'retention lists login_audit_activity before login_audit'
);
define('BAKERY_LOG_RETENTION_NO_RUN', true);
require_once dirname(__DIR__) . '/scripts/log_retention.php';
$tooLow = bakery_log_retention_table($db, 'client_errors', 'created_at', 5, false);
login_history_assert(!empty($tooLow['skipped']) && ($tooLow['reason'] ?? '') === 'too_low', 'a 5-day retention value is refused as too_low');

$userId = (int)$db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$oldLogin = $db->prepare(
    'INSERT INTO login_audit (auth_type, user_id, principal, outcome, login_at, last_seen_at, logout_at)
     VALUES (\'staff\', ?, \'Retention Probe\', \'success\', DATE_SUB(NOW(), INTERVAL 500 DAY), DATE_SUB(NOW(), INTERVAL 500 DAY), DATE_SUB(NOW(), INTERVAL 500 DAY))'
);
$oldLogin->execute([$userId]);
$oldAuditId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO login_audit_activity (login_audit_id, event_type, page_path, occurred_at)
     VALUES (?, \'page_view\', \'driver.php\', DATE_SUB(NOW(), INTERVAL 500 DAY))'
)->execute([$oldAuditId]);
$activityId = (int)$db->lastInsertId();

$stale = $db->prepare(
    'INSERT INTO login_audit (auth_type, user_id, principal, outcome, login_at, last_seen_at, logout_at)
     VALUES (\'staff\', ?, \'Stale Probe\', \'success\', DATE_SUB(NOW(), INTERVAL 3 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY), NULL)'
);
$stale->execute([$userId]);
$staleId = (int)$db->lastInsertId();

$fresh = $db->prepare(
    'INSERT INTO login_audit (auth_type, user_id, principal, outcome, login_at, last_seen_at, logout_at)
     VALUES (\'staff\', ?, \'Fresh Probe\', \'success\', NOW(), NOW(), NULL)'
);
$fresh->execute([$userId]);
$freshId = (int)$db->lastInsertId();

$oldErrorIds = [];
if (table_exists($db, 'client_errors')) {
    $insertError = $db->prepare(
        'INSERT INTO client_errors (kind, message, created_at) VALUES (\'error\', \'retention-batch-probe\', DATE_SUB(NOW(), INTERVAL 200 DAY))'
    );
    for ($i = 0; $i < 2001; $i++) {
        $insertError->execute();
        $oldErrorIds[] = (int)$db->lastInsertId();
    }
}

$beforeAudit = (int)$db->query('SELECT COUNT(*) FROM login_audit WHERE id IN (' . $oldAuditId . ',' . $staleId . ',' . $freshId . ')')->fetchColumn();
$beforeActivity = (int)$db->query('SELECT COUNT(*) FROM login_audit_activity WHERE id = ' . $activityId)->fetchColumn();
$dry = [];
exec('php ' . escapeshellarg(dirname(__DIR__) . '/scripts/log_retention.php') . ' --json', $dry, $dryCode);
$dryReport = json_decode(implode("\n", $dry), true);
login_history_assert($dryCode === 0 && is_array($dryReport) && ($dryReport['mode'] ?? '') === 'dry-run', 'retention dry-run exits 0 and reports dry-run');
login_history_assert((int)$db->query('SELECT COUNT(*) FROM login_audit WHERE id IN (' . $oldAuditId . ',' . $staleId . ',' . $freshId . ')')->fetchColumn() === $beforeAudit, 'retention dry-run deletes no login_audit rows');
login_history_assert((int)$db->query('SELECT COUNT(*) FROM login_audit_activity WHERE id = ' . $activityId)->fetchColumn() === $beforeActivity, 'retention dry-run deletes no activity rows');
login_history_assert($db->query('SELECT logout_at FROM login_audit WHERE id = ' . $staleId)->fetchColumn() === null, 'retention dry-run leaves a stale session open');

$applyOut = [];
exec('php ' . escapeshellarg(dirname(__DIR__) . '/scripts/log_retention.php') . ' --apply --json', $applyOut, $applyCode);
$applyReport = json_decode(implode("\n", $applyOut), true);
login_history_assert($applyCode === 0 && is_array($applyReport) && ($applyReport['mode'] ?? '') === 'apply', 'retention --apply exits 0');
login_history_assert((int)$db->query('SELECT COUNT(*) FROM login_audit_activity WHERE id = ' . $activityId)->fetchColumn() === 0, 'apply deletes activity older than 400 days');
login_history_assert((int)$db->query('SELECT COUNT(*) FROM login_audit WHERE id = ' . $oldAuditId)->fetchColumn() === 0, 'apply deletes login_audit older than 400 days after activity');
$staleRow = $db->query('SELECT logout_at, last_seen_at FROM login_audit WHERE id = ' . $staleId)->fetch(PDO::FETCH_ASSOC);
login_history_assert(is_array($staleRow) && $staleRow['logout_at'] !== null && $staleRow['logout_at'] === $staleRow['last_seen_at'], 'apply closes a stale session with logout_at = last_seen_at');
login_history_assert($db->query('SELECT logout_at FROM login_audit WHERE id = ' . $freshId)->fetchColumn() === null, 'apply leaves a session seen today open');
if ($oldErrorIds !== []) {
    $left = (int)$db->query("SELECT COUNT(*) FROM client_errors WHERE message = 'retention-batch-probe'")->fetchColumn();
    login_history_assert($left === 0, 'apply deletes more than one batch of old client_errors');
}

$_SESSION = [];
bakery_login_audit_start($db, 'staff', [
    'user_id' => $userId,
    'principal' => 'Start Probe',
    'credential_code' => '',
]);
$newId = bakery_login_audit_current_id();
login_history_assert($newId > 0, 'login_audit_start inserts a new row');
login_history_assert($db->query('SELECT logout_at FROM login_audit WHERE id = ' . $freshId)->fetchColumn() !== null, 'a new sign-in closes that user\'s older open rows');
login_history_assert($db->query('SELECT logout_at FROM login_audit WHERE id = ' . $newId)->fetchColumn() === null, 'the new sign-in row stays open');

$otherUserId = (int)$db->query('SELECT id FROM users WHERE id <> ' . (int)$userId . ' ORDER BY id LIMIT 1')->fetchColumn();
$otherOpenId = 0;
if ($otherUserId > 0) {
    $other = $db->prepare(
        'INSERT INTO login_audit (auth_type, user_id, principal, outcome, login_at, last_seen_at, logout_at)
         VALUES (\'staff\', ?, \'Other Probe\', \'success\', NOW(), NOW(), NULL)'
    );
    $other->execute([$otherUserId]);
    $otherOpenId = (int)$db->lastInsertId();
    bakery_login_audit_close_older_open($db, 'staff', $userId, null, $newId);
    login_history_assert($db->query('SELECT logout_at FROM login_audit WHERE id = ' . $otherOpenId)->fetchColumn() === null, 'another user\'s open row stays open');
}

$impersonationOpen = $db->prepare(
    'INSERT INTO login_audit (auth_type, user_id, principal, outcome, login_at, last_seen_at, logout_at)
     VALUES (\'staff\', ?, \'Impersonation Probe\', \'success\', NOW(), NOW(), NULL)'
);
$impersonationOpen->execute([$userId]);
$impersonationOpenId = (int)$db->lastInsertId();
$_SESSION = [];
bakery_login_audit_start($db, 'staff', [
    'user_id' => $userId,
    'principal' => 'Impersonation Start',
    'credential_code' => '',
    'impersonated_by_user_id' => $userId,
    'impersonated_by' => 'SFAdmin',
]);
$impersonationNewId = bakery_login_audit_current_id();
login_history_assert($db->query('SELECT logout_at FROM login_audit WHERE id = ' . $impersonationOpenId)->fetchColumn() === null, 'close_older_open does nothing when impersonating');

$db->prepare('UPDATE login_audit SET logout_at = last_seen_at WHERE id = ?')->execute([$newId]);
$_SESSION['login_audit_id'] = $newId;
bakery_login_audit_touch($db, ['event_type' => 'heartbeat']);
login_history_assert($db->query('SELECT logout_at FROM login_audit WHERE id = ' . $newId)->fetchColumn() === null, 'a row closed by close_stale reopens after a touch');

$db->prepare('UPDATE login_audit SET logout_at = last_seen_at WHERE id = ?')->execute([$newId]);
$_SESSION['login_audit_id'] = $newId;
bakery_login_usage_record_client($db, ['page_path' => 'driver.php', 'action' => 'open_route', 'outcome' => 'started']);
login_history_assert($db->query('SELECT logout_at FROM login_audit WHERE id = ' . $newId)->fetchColumn() === null, 'a row closed by close_stale reopens after a usage post');

$cleanupIds = array_values(array_filter([$staleId, $freshId, $newId, $otherOpenId, $impersonationOpenId, $impersonationNewId]));
if ($cleanupIds !== []) {
    $marks = implode(',', array_fill(0, count($cleanupIds), '?'));
    $db->prepare("DELETE FROM login_audit_activity WHERE login_audit_id IN ($marks)")->execute($cleanupIds);
    if (table_exists($db, 'login_audit_actions')) {
        $db->prepare("DELETE FROM login_audit_actions WHERE login_audit_id IN ($marks)")->execute($cleanupIds);
    }
    $db->prepare("DELETE FROM login_audit WHERE id IN ($marks) OR principal IN ('Retention Probe', 'Stale Probe', 'Fresh Probe', 'Start Probe', 'Other Probe', 'Impersonation Probe', 'Impersonation Start')")->execute($cleanupIds);
}
if (table_exists($db, 'client_errors')) {
    $db->exec("DELETE FROM client_errors WHERE message = 'retention-batch-probe'");
}

exit($failed > 0 ? 1 : 0);
