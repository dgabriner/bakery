<?php
/**
 * request_log (schema 120) and the login telemetry fixes that feed it.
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
require_once $root . '/includes/request_log.php';
require_once $root . '/includes/request_log_report.php';
require_once $root . '/includes/login_audit.php';
require_once $root . '/includes/audit_log.php';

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

// ---- Pure helpers ----------------------------------------------------------

$assert(bakery_request_log_page_from_path('/bake/driver.php', '/bake/') === 'driver', 'page key strips the app folder and .php');
$assert(bakery_request_log_page_from_path('/bake/', '/bake/') === 'index', 'the app root is index');
$assert(bakery_request_log_page_from_path('/driver.php?driver_id=4&t=abc', '/') === 'driver', 'page key drops the query string');
$assert(bakery_request_log_page_from_path('/bake/portal/pay.php', '/bake/') === 'portal/pay', 'a subfolder page keeps its folder');
$assert(bakery_request_log_page_from_path('/bake/driver.php', '/') === 'bake/driver', 'without a base the folder stays (server and beacon use the same base)');

$assert(bakery_request_log_view_key('GET', ['view' => 'route'], []) === 'route', 'GET view is the view key');
$assert(bakery_request_log_view_key('GET', ['view' => '12'], []) === null, 'a numeric view is not kept');
$assert(bakery_request_log_view_key('GET', ['t' => 'abcdef0123', 'customer' => 'Panaderia Luna'], []) === null, 'tokens and names are never a view key');
$assert(bakery_request_log_view_key('GET', ['tab' => 'Ruta Larga'], []) === null, 'free text with spaces is dropped');
$assert(bakery_request_log_view_key('POST', ['view' => 'route'], ['action' => 'complete_stop']) === 'complete_stop', 'POST action wins over the GET view');
$assert(bakery_request_log_view_key('POST', ['view' => 'route'], ['note' => 'x']) === 'route', 'POST without action falls back to the GET view');

$assert(bakery_request_log_kind('driver', 'GET', ['HTTP_SEC_FETCH_DEST' => 'document']) === 'page', 'a document GET is a page');
$assert(bakery_request_log_kind('driver', 'POST', ['HTTP_SEC_FETCH_DEST' => 'document']) === 'save', 'a document POST is a save');
$assert(bakery_request_log_kind('driver', 'POST', ['HTTP_SEC_FETCH_DEST' => 'empty']) === 'api', 'a fetch POST is api');
$assert(bakery_request_log_kind('route_manager', 'POST', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']) === 'api', 'an XHR is api');
$assert(bakery_request_log_kind('staff_alerts_api', 'GET', []) === 'api', 'an *_api page is api');
$assert(bakery_request_log_kind('demand_self_heal', 'POST', ['HTTP_SEC_FETCH_DEST' => 'empty']) === 'job', 'self-heal is a job');
$assert(bakery_request_log_kind('driver_photo', 'GET', ['HTTP_SEC_FETCH_DEST' => 'image']) === 'media', 'an <img> request for a PHP photo is media, not a page');
$assert(bakery_request_log_kind('route_summary', 'GET', ['HTTP_SEC_FETCH_DEST' => 'script']) === 'media', 'any sub-resource Sec-Fetch-Dest is media');
$assert(bakery_request_log_kind('text_media', 'GET', ['HTTP_ACCEPT' => 'image/webp,image/apng,image/*,*/*;q=0.8']) === 'media', 'without Sec-Fetch-Dest an image-only Accept is media');
$assert(bakery_request_log_kind('customer_portal_delivery_photo', 'GET', ['HTTP_SEC_FETCH_DEST' => 'document']) === 'media', 'a photo page opened in its own tab is still media');
$assert(bakery_request_log_kind('driver', 'GET', ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml,image/webp,*/*;q=0.8']) === 'page', 'an old browser loading a page is still a page');
$assert(bakery_request_log_kind('driver', 'GET', ['HTTP_SEC_FETCH_DEST' => 'iframe']) === 'page', 'a page in a frame is a page');

$reducedAndroid = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/156.0.0.0 Mobile Safari/537.36';
$c = bakery_request_log_client(['HTTP_USER_AGENT' => $reducedAndroid]);
$assert($c['device'] === 'phone' && $c['os'] === 'android' && $c['os_major'] === null, 'the frozen "Android 10; K" is not reported as Android 10');
$assert($c['browser'] === 'chrome' && $c['browser_major'] === 156, 'Chrome major version is read');
$c = bakery_request_log_client(['HTTP_USER_AGENT' => $reducedAndroid, 'HTTP_SEC_CH_UA_PLATFORM_VERSION' => '"13.0.0"', 'HTTP_SEC_CH_UA_MOBILE' => '?1', 'HTTP_ECT' => '3g', 'HTTP_SAVE_DATA' => 'on']);
$assert($c['os_major'] === 13 && $c['ect'] === '3g' && $c['save_data'] === 1, 'client hints give the real Android version, network class and Save-Data');
$c = bakery_request_log_client(['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 9; SM-J530F) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/23.0 Chrome/115.0.0.0 Mobile Safari/537.36']);
$assert($c['os_major'] === 9 && $c['browser'] === 'samsung' && $c['browser_major'] === 23, 'an unfrozen old Android and Samsung Internet are read');
$c = bakery_request_log_client(['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 12; K; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/150.0.0.0 Mobile Safari/537.36']);
$assert($c['browser'] === 'webview', 'an Android WebView is told apart from Chrome');
$c = bakery_request_log_client(['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.7 Mobile/15E148 Safari/604.1']);
$assert($c['device'] === 'phone' && $c['os'] === 'ios' && $c['os_major'] === 18 && $c['browser'] === 'safari' && $c['browser_major'] === 18, 'iPhone Safari is read');
$c = bakery_request_log_client(['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1']);
$assert($c['device'] === 'tablet' && $c['os'] === 'ios', 'an iPad is a tablet');
$c = bakery_request_log_client(['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/156.0.0.0 Safari/537.36']);
$assert($c['device'] === 'tablet', 'Android without "Mobile" is a tablet');
$c = bakery_request_log_client(['HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/156.0.0.0 Safari/537.36 Edg/156.0.0.0']);
$assert($c['device'] === 'desktop' && $c['os'] === 'windows' && $c['browser'] === 'edge', 'Edge on Windows is a desktop');
$c = bakery_request_log_client(['HTTP_USER_AGENT' => 'curl/8.5.0']);
$assert($c['device'] === 'bot', 'curl is a bot');

$safe = bakery_log_safe_url('/bake/survey.php?t=0123456789abcdef0123456789abcdef&view=store#top');
$assert($safe === '/bake/survey.php?t=redacted&view=store#top', 'the survey token is redacted and named choices stay');
$safe = bakery_log_safe_url('https://bakery.sourflour.org/bake/customer_qr_login.php?token=abc&next=portal');
$assert(strpos($safe, 'abc') === false && strpos($safe, 'next=portal') !== false, 'the QR token is redacted');
$assert(bakery_log_safe_url('/bake/driver.php') === '/bake/driver.php', 'a URL without a query is unchanged');
$assert(bakery_log_safe_url('/x.php?api_key=1&csrf_token=2&date=2026-12-01') === '/x.php?api_key=redacted&csrf_token=redacted&date=2026-12-01', 'keys and *_token values are redacted');

$_SERVER['REQUEST_URI'] = '/bake/survey.php?t=0123456789abcdef0123456789abcdef';
$assert(bakery_audit_request_path() === '/bake/survey.php?t=redacted', 'field_audit request_path no longer stores the survey token');
$_SERVER['HTTP_REFERER'] = 'https://bakery.sourflour.org/bake/customer_qr_login.php?token=secret123';
$ctx = bakery_login_audit_request_context();
$assert(strpos((string)$ctx['request_uri'], '0123456789abcdef') === false && strpos((string)$ctx['referer'], 'secret123') === false, 'login_audit and survey_interactions store redacted URI and referer');
unset($_SERVER['HTTP_REFERER']);

// ---- Row building ------------------------------------------------------------

$state = ['active' => true, 'skip' => false, 'start' => 1000.0, 'token' => 'aaaaaaaaaaaa', 'error' => null, 'error_id' => null, 'warnings' => 2];
$server = [
    'REQUEST_METHOD' => 'GET',
    'SCRIPT_NAME' => bakery_request_log_base_path() . 'driver.php',
    'REQUEST_URI' => bakery_request_log_base_path() . 'driver.php?view=route&t=secret',
    'HTTP_USER_AGENT' => $reducedAndroid,
    'HTTP_SEC_FETCH_DEST' => 'document',
    'REMOTE_ADDR' => '203.0.113.9',
];
$session = ['user_id' => 999001, 'user_role_slug' => 'driver', 'user_display_name' => 'New Bot', 'login_audit_id' => 77];
$row = bakery_request_log_build_row($state, $server, ['view' => 'route', 't' => 'secret'], [], $session, 200, null, 1000.25);
$assert(is_array($row) && $row['page'] === 'driver' && $row['view_key'] === 'route' && $row['kind'] === 'page', 'a driver page load becomes one row');
$assert(is_array($row) && $row['server_ms'] === 250 && $row['warnings'] === 2 && $row['status'] === 200, 'server time, warnings and status are kept');
$assert(is_array($row) && $row['actor'] === 'bot' && ($session['request_log_actor'] ?? '') === '999001:bot', 'a known bot name is tagged bot and cached in the session');
$flat = json_encode($row);
$assert(strpos((string)$flat, 'secret') === false && strpos((string)$flat, '203.0.113') === false && strpos((string)$flat, 'Mozilla') === false, 'the row holds no query value, IP or user agent');

$quietServer = ['REQUEST_METHOD' => 'POST', 'SCRIPT_NAME' => '/login_audit_api.php', 'HTTP_USER_AGENT' => $reducedAndroid];
$sessionCopy = $session;
$assert(bakery_request_log_build_row($state, $quietServer, [], [], $sessionCopy, 200, null, 1000.1) === null, 'a fast beacon to login_audit_api is not logged');
$assert(is_array(bakery_request_log_build_row($state, $quietServer, [], [], $sessionCopy, 200, null, 1003.0)), 'a slow beacon is logged');
$assert(is_array(bakery_request_log_build_row($state, $quietServer, [], [], $sessionCopy, 500, null, 1000.1)), 'a failed beacon is logged');
$errState = $state;
$errState['error'] = 'exception';
$errState['error_id'] = '1203-ABC123';
$errRow = bakery_request_log_build_row($errState, $quietServer, [], [], $sessionCopy, 200, null, 1000.1);
$assert(is_array($errRow) && $errRow['error_id'] === '1203-ABC123', 'an error on a quiet endpoint is logged with its error id');
$photoServer = ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/driver_photo.php', 'HTTP_SEC_FETCH_DEST' => 'image', 'HTTP_USER_AGENT' => $reducedAndroid];
$assert(bakery_request_log_build_row($state, $photoServer, [], [], $sessionCopy, 200, null, 1000.1) === null, 'a fast photo served through PHP is not logged');
$assert(bakery_request_log_build_row($state, $photoServer, [], [], $sessionCopy, 404, null, 1000.1) === null, 'a missing photo (404) is not logged');
$slowPhoto = bakery_request_log_build_row($state, $photoServer, [], [], $sessionCopy, 200, null, 1002.0);
$assert(is_array($slowPhoto) && $slowPhoto['kind'] === 'media', 'a slow photo is logged as media');
$assert(is_array(bakery_request_log_build_row($state, $photoServer, [], [], $sessionCopy, 500, null, 1000.1)), 'a failed photo is logged');
$pollServer = ['REQUEST_METHOD' => 'POST', 'SCRIPT_NAME' => '/route_manager.php', 'HTTP_SEC_FETCH_DEST' => 'empty'];
$assert(bakery_request_log_build_row($state, $pollServer, [], ['action' => 'get_deliveries'], $sessionCopy, 200, null, 1000.1) === null, 'the route manager 60-second poll is quiet');
$skipState = $state;
$skipState['skip'] = true;
$assert(bakery_request_log_build_row($skipState, $server, [], [], $sessionCopy, 200, null, 1000.1) === null, 'a skipped request is not logged');
$assert(bakery_request_log_build_row($state, ['REQUEST_METHOD' => 'OPTIONS'] + $server, [], [], $sessionCopy, 200, null, 1000.1) === null, 'OPTIONS is not logged');
$anon = [];
$anonRow = bakery_request_log_build_row($state, $server, [], [], $anon, 200, null, 1000.1);
$assert(is_array($anonRow) && $anonRow['actor'] === 'anon' && $anonRow['user_id'] === null && $anonRow['role'] === '', 'a signed-out visit is anon');
$customer = ['portal_customer_id' => 12, 'login_audit_auth_type' => 'customer'];
$custRow = bakery_request_log_build_row($state, $server, [], [], $customer, 200, null, 1000.1);
$assert(is_array($custRow) && $custRow['actor'] === 'customer' && $custRow['role'] === 'customer', 'a portal visit is a customer');

$errorBoundary = (string)file_get_contents($root . '/includes/error_boundary.php');
$assert(strpos($errorBoundary, "require_once __DIR__ . '/request_log.php'") !== false && strpos($errorBoundary, 'bakery_request_log_begin();') !== false, 'the error boundary starts the request log');
$assert(substr_count($errorBoundary, 'bakery_request_log_note_error(') >= 3 && strpos($errorBoundary, 'bakery_request_log_note_warning();') !== false, 'exceptions, fatals and warnings reach the request log');
$assert(strrpos($errorBoundary, 'bakery_request_log_begin();') > strrpos($errorBoundary, 'register_shutdown_function'), 'the request log shutdown runs after the fatal handler');
$requestLogSource = (string)file_get_contents($root . '/includes/request_log.php');
$assert((bool)preg_match('/if \(defined\(\'USE_PROD_DB\'\) && USE_PROD_DB\) \{\s*return;/', $requestLogSource), 'a laptop pointed at the Live database does not write request_log rows');
$finishAt = strpos($requestLogSource, 'function bakery_request_log_finish(): void');
$finishBody = $finishAt !== false ? substr($requestLogSource, $finishAt, 3000) : '';
$assert((bool)preg_match("/\\\$state\['deferred'\] = true;\s*register_shutdown_function\('bakery_request_log_finish'\);\s*return;/", $finishBody), 'the request log moves itself to the end of shutdown, after every other shutdown function');
$releaseAt = strpos($finishBody, 'bakery_request_log_release_client();');
$assert($releaseAt !== false && $releaseAt < strpos($finishBody, 'bakery_request_log_connection(') && $releaseAt < strpos($finishBody, 'bakery_request_log_build_row(') && $releaseAt < strpos($finishBody, 'bakery_request_log_insert('), 'the response is released to the phone before the bot lookup, INSERT and prune');
$assert(strpos($requestLogSource, "function_exists('fastcgi_finish_request')") !== false && strpos($requestLogSource, "function_exists('litespeed_finish_request')") !== false, 'releasing the response works on PHP-FPM and LiteSpeed and is skipped elsewhere');
$oc = bakery_request_log_opcache_token();
$assert($oc === '0' || $oc === '1' || $oc === '?', 'the OPcache token is 0, 1, or ?');
$assert(strpos($requestLogSource, 'oc;desc="') !== false && strpos($requestLogSource, 'bakery_request_log_opcache_token()') !== false, 'Server-Timing carries the OPcache token beside the request token');
$assert(strpos((string)file_get_contents($root . '/includes/login_audit.js'), "marks[i].name === 'rl'") !== false, 'the browser still reads the rl Server-Timing token');

// ---- Database ----------------------------------------------------------------

$tokens = [];
$auditIds = [];
$newToken = static function () use (&$tokens): string {
    $t = bin2hex(random_bytes(6));
    $tokens[] = $t;
    return $t;
};

try {
    $assert(bakery_request_log_create_table($db), 'request_log is created from schema 120 where DDL is allowed');
    $columns = array_column($db->query('SHOW COLUMNS FROM request_log')->fetchAll(PDO::FETCH_ASSOC), 'Field');
    $assert(!array_intersect(['ip', 'ip_address', 'user_agent', 'request_uri', 'referer', 'query'], $columns), 'request_log has no IP, user agent or URL column');

    $db->prepare("INSERT INTO login_audit (auth_type, user_id, principal, outcome, login_at, last_seen_at, client_metadata)
                  VALUES ('staff', NULL, 'request-log-test', 'success', NOW(), NOW(), ?)")
        ->execute([json_encode(['started_by' => 'request_log_test'])]);
    $auditId = (int)$db->lastInsertId();
    $auditIds[] = $auditId;
    $db->prepare("INSERT INTO login_audit (auth_type, user_id, principal, outcome, login_at, last_seen_at)
                  VALUES ('staff', NULL, 'request-log-test-other', 'success', NOW(), NOW())")->execute();
    $otherAuditId = (int)$db->lastInsertId();
    $auditIds[] = $otherAuditId;

    $row['req_token'] = $newToken();
    $row['login_audit_id'] = $auditId;
    $row['user_id'] = null;
    // The parse checks above tag this session bot; the stored fixture is a
    // person so the people-only usage summary below can count it.
    $row['actor'] = 'human';
    $assert(bakery_request_log_insert($db, $row), 'a row is inserted');
    $stored = $db->prepare('SELECT * FROM request_log WHERE req_token = ?');
    $stored->execute([$row['req_token']]);
    $got = $stored->fetch(PDO::FETCH_ASSOC);
    $assert($got && $got['page'] === 'driver' && (int)$got['server_ms'] === 250 && $got['device'] === 'phone', 'the stored row reads back');

    $timing = ['rl' => $row['req_token'], 't_ttfb' => '412', 't_dom' => '1830', 't_load' => '2950', 't_kb' => '640', 't_req' => '23', 'vw' => '360', 'mem' => '2', 'net' => '3g'];
    $assert(!bakery_request_log_client_timing($db, $otherAuditId, $timing), 'another session cannot write timing onto this row');
    $assert(bakery_request_log_client_timing($db, $auditId, $timing), 'the page_view beacon fills client timing by token');
    $stored->execute([$row['req_token']]);
    $got = $stored->fetch(PDO::FETCH_ASSOC);
    $assert((int)$got['client_load_ms'] === 2950 && (int)$got['client_kb'] === 640 && (int)$got['client_viewport_w'] === 360 && $got['client_net'] === '3g' && (float)$got['client_mem_gb'] === 2.0, 'timing, page weight, viewport, network and memory are stored');
    $assert(!bakery_request_log_client_timing($db, $auditId, ['t_load' => '1'] + $timing), 'a second beacon does not overwrite the timing');
    $assert(!bakery_request_log_client_timing($db, $auditId, ['rl' => 'zz', 't_load' => 'abc']), 'garbage timing is ignored');

    // Staging and Live get schema 120 from the migration, not at runtime.
    // Until it is applied, the beacon must not try an UPDATE on every page.
    $flag = bakery_request_log_missing_flag();
    $flagWasThere = is_file($flag);
    if (!is_dir(dirname($flag))) {
        @mkdir(dirname($flag), 0775, true);
    }
    $flagRow = $row;
    $flagRow['req_token'] = $newToken();
    bakery_request_log_insert($db, $flagRow);
    @touch($flag);
    try {
        $assert(is_file($flag) && !bakery_request_log_client_timing($db, $auditId, ['rl' => $flagRow['req_token'], 't_load' => '900']), 'while request_log is known missing the page-view beacon does nothing');
    } finally {
        if (!$flagWasThere) {
            @unlink($flag);
        }
    }
    $assert(bakery_request_log_client_timing($db, $auditId, ['rl' => $flagRow['req_token'], 't_load' => '900']), 'once the table is there the beacon fills timing again');

    $fallback = $row;
    $fallback['req_token'] = $newToken();
    $fallback['page'] = 'time_clock';
    bakery_request_log_insert($db, $fallback);
    $assert(bakery_request_log_client_timing($db, $auditId, ['page_path' => bakery_request_log_base_path() . 'time_clock.php', 't_load' => '1500']), 'without Server-Timing the newest untimed load of that page is matched');

    $old = $row;
    $old['req_token'] = $newToken();
    bakery_request_log_insert($db, $old);
    $db->prepare('UPDATE request_log SET occurred_at = DATE_SUB(NOW(), INTERVAL 200 DAY) WHERE req_token = ?')->execute([$old['req_token']]);
    bakery_request_log_prune($db, 90, 2000);
    $count = $db->prepare('SELECT COUNT(*) FROM request_log WHERE req_token IN (?, ?)');
    $count->execute([$old['req_token'], $row['req_token']]);
    $assert((int)$count->fetchColumn() === 1, 'prune removes rows past retention and keeps recent ones');

    $missing = false;
    try {
        $db->query('SELECT 1 FROM request_log_does_not_exist_xyz');
    } catch (Throwable $e) {
        $missing = bakery_request_log_is_missing_table($e);
    }
    $assert($missing, 'a missing table is recognised so the insert can create it or back off');

    $summary = bakery_request_log_summary($db, 1, true);
    $assert(isset($summary['pages']['driver']) && $summary['pages']['driver']['load_p50'] !== null, 'the usage report summarises page loads with client timing');
    $assert(strpos(bakery_request_log_summary_text($summary), 'Pages') !== false, 'the usage report renders as text');
    $assert(bakery_request_log_percentile([100, 200, 300, 400, 1000], 90) === 1000 && bakery_request_log_percentile([], 50) === null, 'percentiles are nearest-rank');

    // ---- login_audit touch fixes ------------------------------------------
    $_SESSION = ['login_audit_id' => $auditId, 'login_audit_meta_base' => ['started_by' => 'request_log_test']];
    $read = $db->prepare('SELECT page_views_count, location_status, client_metadata, last_page_path FROM login_audit WHERE id = ?');

    bakery_login_audit_touch($db, ['event_type' => 'heartbeat']);
    $read->execute([$auditId]);
    $a = $read->fetch(PDO::FETCH_ASSOC);
    $assert((int)$a['page_views_count'] === 0 && strpos((string)$a['client_metadata'], 'request_log_test') !== false, 'a heartbeat neither counts a page nor replaces client_metadata');

    bakery_login_audit_touch($db, ['event_type' => 'page_view', 'page_path' => '/bake/driver.php', 'viewport' => '360x740', 'platform' => 'Linux armv8l']);
    bakery_login_audit_touch($db, ['event_type' => 'page_view', 'page_path' => '/bake/driver.php']);
    $read->execute([$auditId]);
    $a = $read->fetch(PDO::FETCH_ASSOC);
    $meta = json_decode((string)$a['client_metadata'], true);
    $assert((int)$a['page_views_count'] === 1, 'one page load counts once, even if the beacon repeats within 2 seconds');
    $assert(($meta['started_by'] ?? '') === 'request_log_test' && ($meta['viewport'] ?? '') === '360x740', 'device fields merge into client_metadata and keep started_by');
    $assert($a['last_page_path'] === '/bake/driver.php', 'the page view sets the last page');

    bakery_login_audit_touch($db, ['event_type' => 'location', 'location_status' => 'denied']);
    bakery_login_audit_touch($db, ['event_type' => 'page_view', 'page_path' => '/bake/time_clock.php', 'location_status' => 'not_requested']);
    $read->execute([$auditId]);
    $a = $read->fetch(PDO::FETCH_ASSOC);
    $assert($a['location_status'] === 'denied' && (int)$a['page_views_count'] === 2, 'a later page view no longer resets a denied location to not_requested');
    $act = $db->prepare("SELECT COUNT(*) FROM login_audit_activity WHERE login_audit_id = ? AND event_type = 'page_view'");
    $act->execute([$auditId]);
    $assert((int)$act->fetchColumn() === 2, 'activity has one page_view row per page load');

    // One count per page load, keyed by the load's Server-Timing token.
    $views = static function () use ($read, $auditId): int {
        $read->execute([$auditId]);
        return (int)$read->fetch(PDO::FETCH_ASSOC)['page_views_count'];
    };
    $before = $views();
    bakery_login_audit_touch($db, ['event_type' => 'page_view', 'page_path' => '/bake/route_summary.php', 'rl' => 'abcdefabcdef']);
    $_SESSION['login_audit_last_pv']['at'] -= 10;
    bakery_login_audit_touch($db, ['event_type' => 'page_view', 'page_path' => '/bake/route_summary.php', 'rl' => 'abcdefabcdef']);
    $assert($views() === $before + 1, 'a page load counts once by its token, even when the repeat comes 10 seconds later');
    bakery_login_audit_touch($db, ['event_type' => 'page_view', 'page_path' => '/bake/route_summary.php', 'rl' => '0123456789ab']);
    $assert($views() === $before + 2, 'a reload has its own token and counts, even within 2 seconds');
    bakery_login_audit_touch($db, ['event_type' => 'page_view', 'page_path' => '/bake/guias.php']);
    $firstAt = (float)$_SESSION['login_audit_last_pv']['at'] - 1.5;
    $_SESSION['login_audit_last_pv']['at'] = $firstAt;
    bakery_login_audit_touch($db, ['event_type' => 'page_view', 'page_path' => '/bake/guias.php']);
    $assert($views() === $before + 3 && abs((float)$_SESSION['login_audit_last_pv']['at'] - $firstAt) < 0.001, 'without a token a repeat within 2 seconds is dropped and does not slide the window');
    $_SESSION['login_audit_last_pv']['at'] = $firstAt - 1.0;
    bakery_login_audit_touch($db, ['event_type' => 'page_view', 'page_path' => '/bake/guias.php']);
    $assert($views() === $before + 4, 'without a token a view 2.5 seconds after the counted one counts');

    // The page view is dated when the page was opened, like the taps on it.
    bakery_login_audit_touch($db, ['event_type' => 'page_view', 'page_path' => '/bake/time_clock.php', 'rl' => 'fedcbafedcba', 'ago' => '90000']);
    $pvAge = $db->prepare("SELECT TIMESTAMPDIFF(SECOND, occurred_at, NOW()) FROM login_audit_activity WHERE login_audit_id = ? AND event_type = 'page_view' ORDER BY id DESC LIMIT 1");
    $pvAge->execute([$auditId]);
    $age = (int)$pvAge->fetchColumn();
    $assert($age >= 88 && $age <= 95, 'a page view is dated from its "ago" (when the page was opened), not when the beacon arrived');
    bakery_login_audit_touch($db, ['event_type' => 'page_view', 'page_path' => '/bake/time_clock.php', 'rl' => '00000000000a', 'ago' => '99999999']);
    $pvAge->execute([$auditId]);
    $age = (int)$pvAge->fetchColumn();
    $assert($age >= 3595 && $age <= 3610, 'a page view is back-dated at most one hour');

    // ---- usage batch ---------------------------------------------------------
    bakery_login_usage_ensure($db);
    if (bakery_login_usage_ready($db)) {
        $_SESSION['login_usage_rl'] = null;
        $batch = json_encode([
            ['a' => 'photo_step', 'o' => 'started', 'c' => ['step' => 'photo', 'note' => 'private'], 'ago' => 125000],
            ['a' => 'photo_step', 'o' => 'finished', 'd' => 9000, 'ago' => 116000],
            ['a' => 'Free Text', 'o' => 'started', 'ago' => 1000],
        ]);
        // CI runs PHP and MariaDB in different zones. Put PHP 14 hours away
        // from the database so a PHP-made timestamp would fail here too.
        $phpZone = date_default_timezone_get();
        date_default_timezone_set('Pacific/Kiritimati');
        try {
            $stored = bakery_login_usage_record_batch($db, ['page_path' => '/bake/driver.php', 'usage_batch' => $batch]);
        } finally {
            date_default_timezone_set($phpZone);
        }
        $assert($stored === 2, 'a batch stores its named steps and drops free text');
        $steps = $db->prepare('SELECT action_key, outcome, duration_ms, choices_json, TIMESTAMPDIFF(SECOND, occurred_at, NOW()) AS age FROM login_audit_actions WHERE login_audit_id = ? ORDER BY id');
        $steps->execute([$auditId]);
        $list = $steps->fetchAll(PDO::FETCH_ASSOC);
        $assert(count($list) === 2 && (int)$list[0]['age'] >= 120 && (int)$list[0]['age'] <= 135, 'each step keeps its tap time, not the send time');
        $assert(strpos((string)$list[0]['choices_json'], 'private') === false && (int)$list[1]['duration_ms'] === 9000, 'choices stay named-only and durations are kept');
        $many = [];
        for ($i = 0; $i < 60; $i++) {
            $many[] = ['a' => 'tap_' . $i, 'o' => 'started', 'ago' => 0];
        }
        $_SESSION['login_usage_rl'] = null;
        $assert(bakery_login_usage_record_batch($db, ['page_path' => '/bake/driver.php', 'usage_batch' => json_encode($many)]) === 40, 'a batch is capped at 40 steps');
    } else {
        $assert(false, 'login_audit_actions (schema 117) is available on the test database');
    }
} catch (Throwable $e) {
    $assert(false, 'database section threw: ' . $e->getMessage());
} finally {
    try {
        if ($tokens) {
            $in = implode(',', array_fill(0, count($tokens), '?'));
            $db->prepare("DELETE FROM request_log WHERE req_token IN ($in)")->execute($tokens);
        }
        if ($auditIds) {
            $in = implode(',', array_fill(0, count($auditIds), '?'));
            if (table_exists($db, 'login_audit_actions')) {
                $db->prepare("DELETE FROM login_audit_actions WHERE login_audit_id IN ($in)")->execute($auditIds);
            }
            $db->prepare("DELETE FROM login_audit_activity WHERE login_audit_id IN ($in)")->execute($auditIds);
            $db->prepare("DELETE FROM login_audit WHERE id IN ($in)")->execute($auditIds);
        }
    } catch (Throwable $cleanup) {
        echo 'cleanup: ' . $cleanup->getMessage() . "\n";
    }
}

// ---- Browser script ------------------------------------------------------------

$js = (string)file_get_contents($root . '/includes/login_audit.js');
$assert(!preg_match('/\},\s*60000\)/', $js) && strpos($js, 'HEARTBEAT_MS = 240000') !== false, 'the heartbeat runs every 4 minutes, not every minute');
$assert(strpos($js, "if (document.hidden) return;") !== false, 'no heartbeat while the page is hidden');
$assert(strpos($js, 'not_requested') === false, 'page views no longer send location_status=not_requested');
$assert(strpos($js, 'serverTiming') !== false && strpos($js, "event_type: 'page_view'") !== false, 'the page_view beacon carries the Server-Timing token and load timing');
$assert(strpos($js, 'sessionFlag(deviceKey)') !== false, 'device fields go only with the first page view of a tab');
$assert(strpos($js, "event_type: 'usage_batch'") !== false && strpos($js, 'sendBeacon') !== false, 'taps are queued and flushed with sendBeacon when the page hides');
$assert(strpos($js, '__bakeryLoginAuditLoaded') !== false, 'the script runs once even if a page includes it twice');
$leaveAt = strpos($js, 'function touchOnLeave()');
$assert($leaveAt !== false && (bool)preg_match("/function touchOnLeave\(\) \{\s*if \(Date\.now\(\) - lastSentAt < 30000\) return;\s*send\(\{ event_type: 'heartbeat' \}, true\);/", $js), 'leaving a page with nothing else to send still moves last_seen_at, at most once per 30 seconds');
$assert(substr_count($js, 'touchOnLeave();') === 2, 'both pagehide and the switch to hidden send that leave touch');
$assert(strpos($js, 'ago: pageAge()') !== false && strpos($js, 'performance.now() - (entry.fetchStart || 0)') !== false, 'the page view carries how long ago its page was opened');
$api = (string)file_get_contents($root . '/login_audit_api.php');
$assert(strpos($api, 'bakery_login_usage_record_batch') !== false && strpos($api, 'bakery_request_log_client_timing') !== false, 'the telemetry endpoint takes batches and page timing in the same request');

// ---- Per-request schema probes ---------------------------------------------
// table_exists() and column_exists() read the table list, and each table's
// columns, once per request. A miss is still checked live, so a table or
// column created later in the request is found, and the forget helpers make
// a dropped one read as missing again.
require_once $root . '/includes/customer_portal.php';
$statements = static function (PDO $db): int {
    return (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
};
$tableCache = &bakery_table_exists_cache();
$tableCache = [];
bakery_forget_table_exists('zz_probe_cache');
$before = $statements($db);
$found = 0;
foreach (['customers', 'standing_orders', 'daily_orders', 'daily_order_items', 'daily_order_assignments', 'products'] as $table) {
    $found += table_exists($db, $table) ? 1 : 0;
}
$used = $statements($db) - $before - 1;
$assert($found === 6, 'six core tables are found');
$assert($used <= 1, "six table checks use one statement (used {$used})");

$columnCache = &bakery_schema_column_cache();
$columnCache = [];
bakery_forget_column_exists('customers', 'id');
$before = $statements($db);
$found = 0;
foreach (['id', 'name', 'address', 'is_active', 'zone'] as $column) {
    $found += column_exists($db, 'customers', $column) ? 1 : 0;
}
$used = $statements($db) - $before - 1;
$assert($found === 5, 'five customer columns are found');
$assert($used <= 1, "five column checks on one table use one statement (used {$used})");
$assert(column_exists($db, 'customers', 'NAME'), 'column names match regardless of case, as SHOW COLUMNS LIKE did');
$assert(!column_exists($db, 'customers', 'zz_no_such_column'), 'a missing column reads as missing');
$assert(
    bakery_portal_column_exists($db, 'customers', 'portal_code') === column_exists($db, 'customers', 'portal_code'),
    'the portal column check gives the shared cached answer'
);

$db->exec('DROP TABLE IF EXISTS zz_probe_cache');
try {
    $db->exec('CREATE TABLE zz_probe_cache (id INT NOT NULL PRIMARY KEY)');
    $assert(table_exists($db, 'zz_probe_cache'), 'a table created after the list was read is still found');
    $assert(column_exists($db, 'zz_probe_cache', 'id'), 'its columns are found');
    $db->exec('ALTER TABLE zz_probe_cache ADD COLUMN note VARCHAR(10) NULL');
    $assert(column_exists($db, 'zz_probe_cache', 'note'), 'a column added after the table was read is still found');
    $db->exec('ALTER TABLE zz_probe_cache DROP COLUMN note');
    bakery_forget_column_exists('zz_probe_cache', 'note');
    $assert(!column_exists($db, 'zz_probe_cache', 'note'), 'a dropped column reads as missing after the forget call');
} finally {
    $db->exec('DROP TABLE IF EXISTS zz_probe_cache');
    bakery_forget_table_exists('zz_probe_cache');
}
$assert(!table_exists($db, 'zz_probe_cache'), 'a dropped table reads as missing after the forget call');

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
