<?php
/**
 * Screen use logging (schema 139): ui_page_views, ui_events, the ui_batch
 * beacon and the Screen use report. CLI / local bakerysf_test only.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/ui_activity_log.php';
require_once $root . '/includes/ui_activity_report.php';
require_once $root . '/includes/login_history_insights.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$results = [];
$assert = static function (bool $ok, string $msg) use (&$results): void {
    $results[] = [$ok, $msg];
};

// ---- Label hash: PHP and the browser must agree -----------------------------

$assert(bakery_ui_log_label_hash('a') === 0xe40c292c, 'FNV-1a 32 of "a" is the published value');
$assert(bakery_ui_log_label_hash('') === null, 'an empty label has no hash');
$assert(
    bakery_ui_log_label_normalize('Delivery Manager (3 suggestions)') === bakery_ui_log_label_normalize('Delivery Manager (:count suggestions)'),
    'a rendered label with a number meets its lang template with a :placeholder'
);
$assert(bakery_ui_log_label_normalize('  Ya   LLEGUÉ ✓ ') === 'ya llegué', 'labels are lower case, single spaced, symbols removed, accents kept');
$assert(bakery_ui_log_label_normalize('Mañana · 12/25') === 'mañana', 'digits and punctuation are dropped');
$assert(strlen(bakery_ui_log_label_normalize(str_repeat('pan ', 40))) <= 60, 'a label is cut to 60 characters');
$js = (string)file_get_contents($root . '/includes/login_audit.js');
$assert(strpos($js, ".replace(/[^a-z\\u00e0-\\u00ff ]+/g, ' ')") !== false, 'the browser strips the same characters before hashing');
$assert(strpos($js, '0x811c9dc5') !== false && strpos($js, '0x01000193') !== false, 'the browser uses the same FNV-1a offset and prime');
$assert(strpos($js, '.slice(0, 60)') !== false, 'the browser cuts labels to the same 60 characters');
$assert(strpos($js, "event_type: 'ui_batch'") !== false, 'the browser sends ui_batch posts');
$assert(!preg_match('/\?\.|\?\?|\b(let|const)\s|=>/', substr($js, (int)strpos($js, '// ---- Screen use'), 40000)), 'the screen-use script stays ES5 for old Samsung phones (no ?. ?? let const =>)');

// ---- Untrusted input --------------------------------------------------------

$assert(bakery_ui_log_clean_target('#stop-n') === '#stop-n', 'an id key is kept');
$assert(bakery_ui_log_clean_target('act:save_amounts') === 'act:save_amounts', 'an action key is kept');
$assert(bakery_ui_log_clean_target('Panaderia Luna') === '', 'text with spaces is dropped');
$assert(bakery_ui_log_clean_target('#row-0123456789abcdef01') === '', 'a token-like run is dropped');
$assert(bakery_ui_log_clean_target('#customer-48213') === '', 'a long number is dropped');
$assert(bakery_ui_log_clean_target(['x']) === '', 'a non-scalar is dropped');
$assert(bakery_ui_log_page_key('https://evil.example/driver.php') === null, 'another site is not a page');
$assert(bakery_ui_log_page_key('//evil.example/x') === null, 'a protocol-relative URL is not a page');
$base = bakery_request_log_base_path();
$assert(bakery_ui_log_page_key($base . 'driver.php?driver_id=4&t=abc') === 'driver', 'a path becomes a page key without its query');

$summary = bakery_ui_log_sanitize_summary(json_encode([
    'nav' => 'teleport', 'exit' => 'link', 'exit_to' => $base . 'manager.php', 'vis' => -5, 'act' => 999999999999,
    'scr' => 140, 'taps' => 12, 'zoom' => 100, 'ovf' => 0, 'vw' => 360, 'ori' => 'portrait', 'age' => 4500,
]));
$assert($summary['nav_type'] === null, 'an unknown navigation type is dropped');
$assert($summary['exit_kind'] === 'link' && $summary['exit_to'] === 'manager', 'a link exit keeps its page key');
$assert($summary['visible_ms'] === 0 && $summary['active_ms'] === 86400000, 'times are clamped');
$assert($summary['max_scroll_pct'] === 100, 'scroll is clamped to 100%');
$assert($summary['zoom_pct'] === null && $summary['overflow_px'] === null, 'no zoom and no sideways scroll stay empty, not zero');
$assert($summary['orientation'] === 'p' && $summary['age_s'] === 4, 'orientation and age are reduced');

$events = bakery_ui_log_sanitize_events(json_encode([
    ['k' => 'tap', 't' => '#next-stop', 'r' => '#route', 'h' => 123, 'at' => 900, 'x' => 50, 'y' => 101],
    ['k' => 'keylog', 't' => 'x'],
    ['k' => 'tap', 't' => 'Hello there', 'xt' => 'tel'],
    ['k' => 'dead', 'h' => 99999999999],
    ['k' => 'tap', 'to' => 'https://maps.google.com/x', 'xt' => 'maps'],
]));
$assert(count($events) === 4, 'an unknown event kind is dropped');
$assert($events[0]['target'] === '#next-stop' && $events[0]['region'] === '#route' && $events[0]['y_pct'] === 100, 'a tap keeps its control, region and clamped position');
$assert($events[1]['target'] === '' && $events[1]['to_page'] === 'ext:tel', 'free text is never a target; a phone link is kept as its kind');
$assert($events[2]['label_hash'] === null, 'an out-of-range hash is dropped');
$assert($events[3]['to_page'] === 'ext:maps', 'a map link is kept as its kind only');
$many = array_fill(0, 200, ['k' => 'tap', 't' => '#x']);
$assert(count(bakery_ui_log_sanitize_events($many)) === 60, 'one post carries at most 60 events');

$session = [];
$allowed = 0;
for ($i = 0; $i < 45; $i++) {
    if (bakery_ui_log_rate_ok($session, 1)) {
        $allowed++;
    }
}
$assert($allowed === 40, 'at most 40 posts per session per minute');
$session = [];
$assert(!bakery_ui_log_rate_ok($session, 601), 'at most 600 events per session per minute');

// ---- Database ---------------------------------------------------------------

$assert(bakery_ui_log_ensure($db), 'the tables exist or are created from schema 139');
$assert(bakery_ui_log_ready($db), 'ui_page_views and ui_events are ready');
$auditId = 990000000 + random_int(1, 999999);
$viewId = bin2hex(random_bytes(6));
$userId = (int)$db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
try {
    $session = ['user_id' => $userId, 'user_role_slug' => 'driver'];
    $screenUseLabel = bakery_t('login_history.view_screens');
    $first = bakery_ui_log_record_batch($db, $auditId, $session, [
        'vid' => $viewId,
        'page_path' => $base . 'driver.php',
        'rl' => 'abcdefabcdef',
        'vk' => 'route',
        'sum' => json_encode(['nav' => 'navigate', 'from' => $base . 'index.php', 'vis' => 5000, 'act' => 2000, 'taps' => 3, 'dead' => 1, 'vw' => 360, 'ovf' => 0, 'age' => 6000]),
        'ev' => json_encode([
            ['k' => 'tap', 't' => '#next-stop', 'r' => '#route', 'h' => bakery_ui_log_label_hash(bakery_ui_log_label_normalize($screenUseLabel)), 'at' => 1000, 'ago' => 3000],
            ['k' => 'dead', 't' => 'div.stop-card', 'r' => '#route', 'at' => 2000, 'x' => 40, 'y' => 60, 'ago' => 2000],
            ['k' => 'form_start', 't' => 'form:complete_delivery', 'at' => 2500],
        ]),
    ]);
    $assert($first['ok'] && $first['view'] && $first['events'] === 3, 'a first post writes the view and its events');
    $second = bakery_ui_log_record_batch($db, $auditId, $session, [
        'vid' => $viewId,
        'page_path' => $base . 'driver.php',
        'sum' => json_encode(['nav' => 'navigate', 'exit' => 'hidden', 'hid' => 1, 'vis' => 9000, 'act' => 1500, 'taps' => 5, 'dead' => 1, 'zoom' => 160, 'ovf' => 24, 'vw' => 360, 'age' => 12000]),
    ]);
    $assert($second['ok'] && $second['view'] && $second['events'] === 0, 'a later post updates the same view');
    $row = $db->prepare('SELECT * FROM ui_page_views WHERE login_audit_id = ? AND view_id = ?');
    $row->execute([$auditId, $viewId]);
    $rows = $row->fetchAll(PDO::FETCH_ASSOC);
    $v = $rows[0] ?? [];
    $assert(count($rows) === 1, 'one row per page view');
    $assert(($v['page'] ?? '') === 'driver' && ($v['from_page'] ?? '') === 'index' && ($v['view_key'] ?? '') === 'route', 'page, entry screen and view are kept');
    $assert((int)($v['visible_ms'] ?? 0) === 9000 && (int)($v['active_ms'] ?? 0) === 2000, 'running totals only grow (GREATEST)');
    $assert((int)($v['taps'] ?? 0) === 5 && (int)($v['hidden_count'] ?? 0) === 1 && ($v['exit_kind'] ?? '') === 'hidden', 'taps, trips to another app and the exit are updated');
    $assert((int)($v['zoom_pct'] ?? 0) === 160 && (int)($v['overflow_px'] ?? 0) === 24, 'zoom and sideways scroll are recorded');
    $assert(($v['role'] ?? '') === 'driver' && (int)($v['user_id'] ?? 0) === $userId, 'the person and role come from the session, not the browser');

    $cleanView = bin2hex(random_bytes(6));
    bakery_ui_log_record_batch($db, $auditId, $session, ['vid' => $cleanView, 'page_path' => $base . 'baker_day.php', 'sum' => json_encode(['vis' => 1000, 'ovf' => 0, 'zoom' => 0])]);
    bakery_ui_log_record_batch($db, $auditId, $session, ['vid' => $cleanView, 'page_path' => $base . 'baker_day.php', 'sum' => json_encode(['vis' => 2000, 'ovf' => 0, 'zoom' => 0])]);
    $fit = $db->prepare('SELECT overflow_px, zoom_pct, worst_tap_ms FROM ui_page_views WHERE login_audit_id = ? AND view_id = ?');
    $fit->execute([$auditId, $cleanView]);
    $fitRow = $fit->fetch(PDO::FETCH_ASSOC) ?: [];
    $assert(array_key_exists('overflow_px', $fitRow) && $fitRow['overflow_px'] === null && $fitRow['zoom_pct'] === null && $fitRow['worst_tap_ms'] === null, 'an update with no zoom or sideways scroll leaves them empty, not zero');

    $bad = bakery_ui_log_record_batch($db, $auditId, $session, ['vid' => 'not-a-view', 'page_path' => $base . 'driver.php']);
    $assert(!$bad['ok'] && $bad['reason'] === 'bad_view', 'a malformed view id is refused');
    $noSession = bakery_ui_log_record_batch($db, 0, $session, ['vid' => $viewId, 'page_path' => $base . 'driver.php']);
    $assert(!$noSession['ok'] && $noSession['reason'] === 'no_session', 'a post without a signed-in session is refused');

    $ev = $db->prepare('SELECT kind, target, region, page, label_hash FROM ui_events WHERE login_audit_id = ? ORDER BY at_ms');
    $ev->execute([$auditId]);
    $evRows = $ev->fetchAll(PDO::FETCH_ASSOC);
    $assert(count($evRows) === 3 && $evRows[0]['page'] === 'driver' && $evRows[1]['kind'] === 'dead', 'events are stored in order with their page');

    // ---- Report ------------------------------------------------------------
    $report = bakery_ui_report($db, ['from' => date('Y-m-d', strtotime('-1 day')), 'until' => date('Y-m-d'), 'user_id' => $userId, 'people_only' => false]);
    $assert(!empty($report['ready']), 'the report sees the tables');
    $assert((int)($report['totals']['views'] ?? 0) >= 2, 'the report counts the page views');
    $pagesByKey = [];
    foreach ($report['pages'] as $p) {
        $pagesByKey[$p['page']] = $p;
    }
    $assert(isset($pagesByKey['driver']) && (int)$pagesByKey['driver']['dead'] >= 1, 'the screen table carries friction');
    $assert(isset($pagesByKey['baker_day']) && (int)$pagesByKey['baker_day']['overflow_views'] === 0, 'a view that fit is not counted as not fitting');
    $control = null;
    foreach ($report['controls'] as $c) {
        if ($c['target'] === '#next-stop') {
            $control = $c;
        }
    }
    $assert($control !== null && bakery_ui_report_control_label($control) === bakery_t('login_history.view_screens'), 'a hashed label is turned back into the app\'s own wording');
    $assert(bakery_ui_report_control_label(['target' => 'div.stop-card', 'label_hash' => 12345]) === 'div.stop-card', 'an unknown hash falls back to the control key');
    $assert(!empty($report['forms']) && (int)$report['forms'][0]['starts'] >= 1, 'forms started are reported');
    $text = bakery_ui_report_text($report);
    $assert(strpos($text, '== Screen use') !== false && strpos($text, 'driver') !== false, 'the CLI text report renders');
    ob_start();
    bakery_ui_report_render($report, static function (array $replace): string {
        return 'login_history.php?' . http_build_query($replace);
    });
    $html = (string)ob_get_clean();
    $assert(strpos($html, 'id="screen-use"') !== false && strpos($html, 'ui-log-table') !== false, 'the Screen use panels render');
    $assert(strpos($html, '<script') === false, 'the panels carry no script');

    // ---- Prune -------------------------------------------------------------
    $db->prepare('UPDATE ui_events SET occurred_at = DATE_SUB(NOW(), INTERVAL 400 DAY) WHERE login_audit_id = ?')->execute([$auditId]);
    $db->prepare('UPDATE ui_page_views SET opened_at = DATE_SUB(NOW(), INTERVAL 400 DAY) WHERE login_audit_id = ?')->execute([$auditId]);
    $pruned = bakery_ui_log_prune($db, 180, 10000);
    $assert($pruned['events'] >= 3 && $pruned['views'] >= 2, 'rows past retention are pruned');
} finally {
    $db->prepare('DELETE FROM ui_events WHERE login_audit_id = ?')->execute([$auditId]);
    $db->prepare('DELETE FROM ui_page_views WHERE login_audit_id = ?')->execute([$auditId]);
}

// ---- Wiring -------------------------------------------------------------------

$api = (string)file_get_contents($root . '/login_audit_api.php');
$assert(strpos($api, "\$eventType === 'ui_batch'") !== false && strpos($api, 'bakery_ui_log_record_batch(') !== false, 'login_audit_api.php routes ui_batch');
$retention = (string)file_get_contents($root . '/scripts/log_retention.php');
$assert(strpos($retention, "'ui_events'") !== false && strpos($retention, "'ui_page_views'") !== false, 'log_retention.php prunes both screen-use tables');
$assert(in_array('screens', bakery_login_history_views(), true), 'Login History has a Screen use view');
$assert(bakery_login_history_access(['role_slug' => 'manager'], 'screens', 'GET', '')['allowed'] === false, 'only administrators open Screen use');
$schema = (string)file_get_contents($root . '/database/schema/139_ui_activity_log.sql');
$assert(stripos($schema, 'IF NOT EXISTS ui_page_views') !== false && stripos($schema, 'ADD COLUMN IF NOT EXISTS') === false, 'schema 139 uses DDL that MySQL accepts');

$failed = array_filter($results, static function ($r) {
    return !$r[0];
});
foreach ($failed as [$ok, $msg]) {
    echo "FAIL  $msg\n";
}
foreach ($results as [$ok, $msg]) {
    if ($ok) {
        echo "PASS  $msg\n";
    }
}
echo sprintf("\n%d passed, %d failed\n", count($results) - count($failed), count($failed));
exit($failed ? 1 : 0);
