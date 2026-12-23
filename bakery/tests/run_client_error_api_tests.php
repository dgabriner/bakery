<?php
/**
 * client_error_api.php auth / rate-limit / same-origin contracts.
 * CLI / local bakerysf_test only.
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
require_once $root . '/includes/client_errors.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        echo "PASS  $msg\n";
        $pass++;
    } else {
        echo "FAIL  $msg\n";
        $fail++;
    }
};

$api = (string)file_get_contents($root . '/client_error_api.php');
$assert(strpos($api, 'BAKERY_SKIP_REQUEST_SECURITY') !== false, 'API is CSRF-exempt for sendBeacon');
$assert(strpos($api, 'bakery_client_error_rate_limit') !== false, 'API rate-limits beacons');
$assert(strpos($api, 'bakery_client_error_same_origin') !== false, 'API checks same-origin');
$assert(strpos($api, 'bakery_current_user()') !== false, 'API requires a logged-in session');

// Rate-limit helper keys off $_SESSION; avoid session_start after CLI output.
if (session_status() !== PHP_SESSION_ACTIVE) {
    $_SESSION = [];
}
$_SESSION['client_error_rl'] = null;
$first = bakery_client_error_rate_limit(3);
$assert($first['allowed'] === true, 'first beacon in window is allowed');
$second = bakery_client_error_rate_limit(3);
$third = bakery_client_error_rate_limit(3);
$blocked = bakery_client_error_rate_limit(3);
$assert($second['allowed'] && $third['allowed'], 'beacons under the cap are allowed');
$assert($blocked['allowed'] === false, '21st/cap+1 beacon is rate-limited');

bakery_client_errors_ensure($db);
$assert(bakery_client_errors_ready($db), 'client_errors table available');
$id = bakery_client_error_record($db, [
    'user_id' => null,
    'kind' => 'unhandledrejection',
    'message' => 'characterization beacon',
    'stack_head' => 'Error: characterization beacon',
    'page_path' => '/driver.php',
    'build_id' => 'test',
]);
$assert($id > 0, 'beacon row inserts');
$recent = bakery_client_errors_recent($db, 5);
$assert($recent !== [] && (string)$recent[0]['message'] === 'characterization beacon', 'recent list returns the beacon');
$db->prepare('DELETE FROM client_errors WHERE id = ?')->execute([$id]);

$userId = (int)$db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$assert($userId > 0, 'a user exists for client error filters');
$today = (new DateTimeImmutable('now'))->format('Y-m-d');
$refId = bakery_client_error_record($db, [
    'user_id' => $userId,
    'kind' => 'error',
    'message' => 'delivery photo modal missing',
    'page_path' => '/driver.php',
    'reference' => 'ab12cd',
]);
$assert($refId > 0, 'reference beacon inserts');
$matched = bakery_client_errors_search($db, [
    'user_id' => $userId,
    'page_path' => 'driver.php',
    'from' => $today,
    'until' => $today,
], 20);
$found = null;
foreach ($matched as $row) {
    if ((int)$row['id'] === $refId) {
        $found = $row;
        break;
    }
}
$assert(is_array($found), 'search finds the beacon by user, page, and date');
$assert(($found['reference_code'] ?? '') === 'AB12CD', 'search shows the reference code');
$assert(strpos((string)($found['message'] ?? ''), 'Ref AB12CD') === 0, 'reference is stored in the message');
$otherUser = bakery_client_errors_search($db, [
    'user_id' => $userId + 999999,
    'page_path' => 'driver.php',
    'from' => $today,
    'until' => $today,
], 20);
$assert($otherUser === [], 'another user does not see this beacon');
$otherPage = bakery_client_errors_search($db, [
    'user_id' => $userId,
    'page_path' => 'pack_list.php',
    'from' => $today,
    'until' => $today,
], 20);
$assert($otherPage === [], 'another page does not match this beacon');
$otherDay = bakery_client_errors_search($db, [
    'user_id' => $userId,
    'page_path' => 'driver.php',
    'from' => '2001-01-01',
    'until' => '2001-01-01',
], 20);
$assert($otherDay === [], 'another date does not match this beacon');
$assert(bakery_client_error_normalize_reference('no') === '', 'short references are dropped');
$db->prepare('DELETE FROM client_errors WHERE id = ?')->execute([$refId]);

// Failed script loads and cross-origin "Script error." keep their own kinds;
// anything else still files as a plain error.
$kindIds = [];
foreach (['resource' => 'resource', 'third_party' => 'third_party', 'made_up' => 'error'] as $sent => $expected) {
    $kindId = bakery_client_error_record($db, [
        'user_id' => null,
        'kind' => $sent,
        'message' => 'kind check ' . $sent,
        'page_path' => '/driver.php',
        'build_id' => 'test',
    ]);
    $kindIds[] = $kindId;
    $stored = $db->prepare('SELECT kind FROM client_errors WHERE id = ?');
    $stored->execute([$kindId]);
    $assert((string)$stored->fetchColumn() === $expected, "a beacon sent as '$sent' is stored as '$expected'");
}
if ($kindIds !== []) {
    $db->exec('DELETE FROM client_errors WHERE id IN (' . implode(',', array_map('intval', $kindIds)) . ')');
}

// The browser half: errors before the deferred shell.js are queued, and a
// report says where it happened when the stack cannot.
$shell = (string)file_get_contents($root . '/includes/shell.js');
$header = (string)file_get_contents($root . '/includes/header.php');
$queuePos = strpos($header, 'window.__sfErrQ=[]');
$shellPos = strpos($header, "bakery_asset_href('includes/shell.js')");
$assert($queuePos !== false && $shellPos !== false && $queuePos < $shellPos, 'header queues errors before any script, ahead of shell.js');
$assert(strpos($header, 'q.length<20') !== false, 'the early queue is capped');
$assert(strpos($shell, 'var early = window.__sfErrQ;') !== false && strpos($shell, 'window.__sfErrQ = null;') !== false, 'shell.js reports the queued errors once and stops the queue');
$assert(strpos($shell, "window.addEventListener('error', handleErrorEvent, true)") !== false, 'shell.js listens in the capture phase, so failed script loads are seen');
$assert(strpos($shell, "'@ ' + urlWithoutQuery(event.filename)") !== false, 'a stackless error records file, line and column');
$assert(strpos($shell, "split('?')[0]") !== false, 'logged URLs drop their query string (no keys or tokens)');
$assert(strpos($shell, "sendClientErrorBeacon('third_party'") !== false, 'cross-origin "Script error." is filed as third_party, without a toast');
$assert(strpos($shell, "name + ': ' + message") !== false, 'a rejection names its error type (Safari DOMExceptions have no stack)');

// Markup that throws in the browser: JSON written straight into a double-quoted
// on* attribute ends the attribute at its first quote, so confirm() never runs
// and the form posts without asking. bakery_json_for_attr() escapes it.
$attrOffenders = [];
foreach (array_merge(glob($root . '/*.php') ?: [], glob($root . '/includes/*.php') ?: []) as $phpPath) {
    $lines = preg_split("/\r\n|\n|\r/", (string)file_get_contents($phpPath)) ?: [];
    foreach ($lines as $i => $line) {
        if (preg_match('/\b[a-z][a-z0-9:_-]*="[^"]*(?:\'\s*\.\s*json_encode\(|<\?(?:=|php echo)\s*json_encode\()/i', $line)) {
            $attrOffenders[] = basename($phpPath) . ':' . ($i + 1);
        }
    }
}
$assert($attrOffenders === [], 'no double-quoted attribute gets raw json_encode output (' . implode(', ', $attrOffenders) . ')');

$manifest = (string)file_get_contents($root . '/scripts/deploy_manifest.ps1');
$assert(strpos($manifest, 'client_error_api.php') !== false, 'client_error_api.php is in the deploy root whitelist');

$auth = (string)file_get_contents($root . '/includes/auth.php');
$assert(strpos($auth, "'client_error_api.php'") !== false, 'client_error_api is in the public/skip gate list');

echo "\n=== client_error_api characterization: $pass passed, $fail failed ===\n";
exit($fail > 0 ? 1 : 0);
