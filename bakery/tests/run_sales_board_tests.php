<?php
/**
 * Owner sales board and manager leads statement count.
 * bakerysf_test only.
 *
 * Usage: php tests/run_sales_board_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
$db = require $root . '/tests/harness.php';
require_once $root . '/includes/sales_leads.php';
require_once $root . '/includes/sales_board.php';

function sales_board_session(string $role, int $userId = 50): void
{
    $_SESSION = [
        'user_id' => $userId,
        'user_email' => 'sales-board@example.test',
        'user_display_name' => 'Sales Board',
        'user_role_slug' => $role,
    ];
}

function sales_board_cleanup(PDO $db): void
{
    $db->exec("DELETE FROM leads WHERE external_id LIKE 'SFL-BD%' OR customer_name LIKE 'SalesBoard Test %'");
    $db->exec("DELETE FROM users WHERE email LIKE 'sales-board-%@example.test'");
}

$dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
assert_eq('bakerysf_test', $dbName, 'tests use bakerysf_test');

if (!bakery_sales_leads_ready($db)) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run_migrations.php');
    passthru($cmd, $migrateCode);
    assert_eq(0, $migrateCode, 'sales lead migrations apply on bakerysf_test');
    bakery_forget_table_exists('lead_activity');
}
assert_true(bakery_sales_leads_ready($db), 'sales lead activity table is present');

sales_board_cleanup($db);

$today = '2026-12-22';
$week = bakery_sales_board_window($today, 7);
assert_eq('2026-12-16', $week['start'], '7-day window starts six days before today');
assert_eq($today, $week['end'], '7-day window ends today');

$roleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'sales' LIMIT 1")->fetchColumn();
assert_true($roleId > 0, 'sales role exists');
$db->prepare(
    'INSERT INTO users (email, password_hash, display_name, role_id, is_active) VALUES (?, ?, ?, ?, 1)'
)->execute(['sales-board-rep@example.test', 'test', 'SalesBoard Rep', $roleId]);
$repId = (int)$db->lastInsertId();

$db->prepare(
    "INSERT INTO leads (customer_name, contact_name, status, stage, external_id, priority)
     VALUES ('SalesBoard Test Cafe', 'Casey', 'new', 'New', 'SFL-BD1', 'A')"
)->execute();
$leadId = (int)$db->lastInsertId();
$six = date('Y-m-d', strtotime($today . ' -6 days'));
$eight = date('Y-m-d', strtotime($today . ' -8 days'));
$log = $db->prepare('INSERT INTO lead_activity (lead_id, activity_date, user_id, note) VALUES (?, ?, ?, ?)');
$log->execute([$leadId, $six, $repId, 'Called six days ago']);
$log->execute([$leadId, $eight, $repId, 'Called eight days ago']);
$db->prepare(
    "INSERT INTO leads (customer_name, contact_name, status, stage, external_id, priority)
     VALUES ('SalesBoard Test Import', 'Casey', 'new', 'New', 'SFL-BD2', 'B')"
)->execute();
$importLeadId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO lead_activity (lead_id, activity_date, user_id, note, stage_from, stage_to) VALUES (?, ?, ?, NULL, NULL, ?)'
)->execute([$importLeadId, $today, $repId, 'New']);
$managerRoleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'manager' LIMIT 1")->fetchColumn();
assert_true($managerRoleId > 0, 'manager role exists');
$db->prepare(
    'INSERT INTO users (email, password_hash, display_name, role_id, is_active) VALUES (?, ?, ?, ?, 1)'
)->execute(['sales-board-mgr-touch@example.test', 'test', 'SalesBoard Touch Manager', $managerRoleId]);
$touchManagerId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO lead_activity (lead_id, activity_date, user_id, note) VALUES (?, ?, ?, ?)'
)->execute([$importLeadId, $today, $touchManagerId, 'Zone set to North Zone']);
$db->prepare(
    "INSERT INTO leads (customer_name, contact_name, status, stage, external_id, priority)
     VALUES ('SalesBoard Test Stale', 'Casey', 'new', 'New', 'SFL-BD3', 'A')"
)->execute();
$staleLeadId = (int)$db->lastInsertId();
$forty = date('Y-m-d', strtotime($today . ' -40 days'));
$log->execute([$staleLeadId, $forty, $repId, 'Called forty days ago']);
$db->prepare(
    'INSERT INTO lead_activity (lead_id, activity_date, user_id, note) VALUES (?, ?, ?, ?)'
)->execute([$staleLeadId, $today, $touchManagerId, 'Linked to customer #9 Archive']);
$db->prepare(
    "INSERT INTO leads (customer_name, contact_name, status, stage, external_id, priority)
     VALUES ('SalesBoard Test Fresh', 'Casey', 'new', 'Contacted', 'SFL-BD4', 'B')"
)->execute();
$freshLeadId = (int)$db->lastInsertId();
$log->execute([$freshLeadId, $six, $repId, 'Called six days ago']);

sales_board_session('sales', $repId);
assert_eq(null, bakery_sales_board_load($db, $today), 'sales does not receive the board');
sales_board_session('driver', $repId);
assert_eq(null, bakery_sales_board_load($db, $today), 'a driver does not receive the board');

sales_board_session('manager', $repId);
$board = bakery_sales_board_load($db, $today);
assert_true(is_array($board), 'a manager receives the board');
$windowRows = 0;
$windowRows = bakery_sales_board_activity_count($db, $today, 7);
$fixtureInWindow = (int)$db->query(
    "SELECT COUNT(*) FROM lead_activity WHERE lead_id = {$leadId} AND activity_date = " . $db->quote($six)
)->fetchColumn();
$fixtureOut = (int)$db->query(
    "SELECT COUNT(*) FROM lead_activity WHERE lead_id = {$leadId} AND activity_date = " . $db->quote($eight)
)->fetchColumn();
assert_eq(1, $fixtureInWindow, 'the six-day fixture row is stored');
assert_eq(1, $fixtureOut, 'the eight-day fixture row is stored');
assert_true(is_array($board) && (int)$board['activity_7'] === $windowRows, 'the board 7-day count equals the activity rows in the window');
$repSeven = 0;
if (is_array($board)) {
    foreach ($board['reps'] as $rep) {
        if ((int)$rep['user_id'] === $repId) {
            $repSeven = (int)$rep['days7'];
        }
    }
}
assert_eq(2, $repSeven, 'the rep 7-day count includes both sales notes from 6 days ago and not the row from 8 days ago');
$touches = is_array($board) ? ($board['last_touches'] ?? []) : [];
assert_true(!isset($touches[$importLeadId]), 'an import row and a zone clean-up row are not touches');
assert_eq($forty, (string)($touches[$staleLeadId] ?? ''), 'a manager clean-up row does not replace the last sales touch');
assert_eq($six, (string)($touches[$freshLeadId] ?? ''), 'a sales note six days ago is the last touch');
assert_eq($six, (string)($touches[$leadId] ?? ''), 'the cafe last touch is the sales note from six days ago');
require_once $root . '/includes/sales_data_checks.php';
$never = bakery_sales_data_counts($db, is_array($touches) ? $touches : []);
assert_true((int)$never['never_contacted'] >= 1, 'Never contacted counts an imported lead nobody has visited');
assert_true(bakery_sales_data_missing(['id' => $importLeadId], 'never', $touches), 'the imported lead is in the Never contacted filter');
assert_true(bakery_sales_board_is_stale($touches[$importLeadId] ?? null, $today), 'Stale includes an imported lead with no sales touch');
assert_true(bakery_sales_board_is_stale($touches[$staleLeadId] ?? null, $today), 'Stale includes a lead whose last sales touch is 40 days ago');
assert_true(!bakery_sales_board_is_stale($touches[$freshLeadId] ?? null, $today), 'Stale leaves out a lead touched six days ago');
assert_true(!bakery_sales_board_is_stale($touches[$leadId] ?? null, $today), 'Stale leaves out the cafe touched six days ago');
$touchSql = bakery_sales_touch_where_sql('a', $db);
assert_true(strpos($touchSql, 'a.user_id IS NOT NULL') !== false, 'the shared touch rule counts any signed-in person');
assert_true(strpos($touchSql, "Zone set to %") !== false, 'the shared touch rule leaves out clean-up rows');
assert_true(strpos($touchSql, "sr.slug = 'sales'") === false, 'the shared touch rule does not require the sales role');
$_SESSION['locale'] = 'en';
if (function_exists('bakery_locale')) {
    bakery_locale(true);
}
assert_eq(bakery_t('sales_touch.kind.visit'), bakery_sales_board_kind_label('visit'), 'an English kind label comes from the lang file');
assert_true(bakery_sales_board_kind_label('visit') !== 'visit', 'a kind label is not only the raw code');
$_SESSION['locale'] = 'es';
if (function_exists('bakery_locale')) {
    bakery_locale(true);
}
assert_eq(bakery_t('sales_touch.kind.visit'), bakery_sales_board_kind_label('visit'), 'a Spanish kind label comes from the lang file');
$_SESSION['locale'] = 'en';
if (function_exists('bakery_locale')) {
    bakery_locale(true);
}
$_SERVER['SCRIPT_NAME'] = '/leads.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$dupPlain = bakery_sales_leads_duplicate_index($db);
$_GET = ['cleanup' => '1'];
$dupCleanup = bakery_sales_leads_duplicate_index($db);
$_GET = [];
assert_eq($dupPlain, $dupCleanup, 'duplicate matching does not depend on the request URL');

$html = is_array($board) ? bakery_sales_board_html($board) : '';
assert_true(strpos($html, 'data-sales-board="1"') !== false, 'the board markup is marked for the manager page');

$leadsPage = (string)file_get_contents($root . '/leads.php');
assert_true(strpos($leadsPage, 'sales_board.php') !== false, 'the manager leads page loads the board');
assert_true(strpos($leadsPage, 'sales_data_checks.php') !== false, 'the manager leads page loads the clean-up checks');
assert_true(strpos($leadsPage, 'recordWonReadOnly') !== false, 'shared setup still names the sales read-only flag');
$managerView = substr($leadsPage, (int)strpos($leadsPage, 'class="container sales-leads"'));
assert_true(strpos($managerView, 'recordWonReadOnly') === false, 'the manager view no longer has the dead sales read-only branch');
assert_true(strpos($managerView, 'showWriterTools') === false, 'the manager view no longer has the dead sales writer branch');
assert_true(strpos($managerView, 'sales_board.last_touched') !== false, 'the manager table has a last-touched column');
assert_true(strpos($managerView, 'name="stale"') !== false, 'the manager table has a stale filter');

echo "\n=== Manager leads statement count ===\n";
$port = 8096;
$cmd = 'exec ' . escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root);
$spec = [
    0 => ['pipe', 'r'],
    1 => ['file', '/tmp/sales-board-server.log', 'w'],
    2 => ['file', '/tmp/sales-board-server.log', 'a'],
];
$env = $_ENV;
$env['DB_NAME'] = 'bakerysf_test';
$env['USE_PROD_DB'] = 'false';
$env['APP_ENV'] = 'local';
$proc = proc_open($cmd, $spec, $pipes, $root, $env);
assert_true(is_resource($proc), 'board page server started');
$cookie = '/tmp/sales-board-cookies.txt';
@unlink($cookie);
$base = 'http://127.0.0.1:' . $port;
$http = static function (string $url, ?array $post = null) use ($cookie): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $raw = is_string($raw) ? $raw : '';
    $split = strpos($raw, "\r\n\r\n");
    return [
        'status' => $status,
        'body' => $split === false ? '' : substr($raw, $split + 4),
    ];
};

$code = '';
$managerId = (int)$db->query("SELECT id FROM users WHERE email = 'sales-board-mgr@example.test'")->fetchColumn();
if ($managerId > 0) {
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$managerId]);
}
$managerRole = (int)$db->query("SELECT id FROM roles WHERE slug = 'manager' LIMIT 1")->fetchColumn();
for ($try = 0; $try < 40; $try++) {
    $candidate = (string)random_int(1000, 9999);
    $taken = $db->prepare('SELECT id FROM users WHERE login_code = ?');
    $taken->execute([$candidate]);
    if (!$taken->fetchColumn()) {
        $code = $candidate;
        break;
    }
}
assert_true($code !== '', 'found an unused manager code');
$db->prepare(
    'INSERT INTO users (email, password_hash, login_code, display_name, role_id, is_active) VALUES (?, ?, ?, ?, ?, 1)'
)->execute(['sales-board-mgr@example.test', 'test', $code, 'SalesBoard Manager', $managerRole]);

if (is_resource($proc)) {
    $up = false;
    for ($i = 0; $i < 30; $i++) {
        if ($http($base . '/ping.php')['status'] === 200) {
            $up = true;
            break;
        }
        usleep(100000);
    }
    assert_true($up, 'page server answers ping');
    $login = $http($base . '/login.php');
    $token = '';
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $login['body'], $match) === 1) {
        $token = $match[1];
    }
    $signed = $http($base . '/login.php', ['csrf_token' => $token, 'code' => $code, 'next' => '/leads.php']);
    assert_true($signed['status'] === 302, 'manager login redirects');
    $http($base . '/leads.php');
    $before = (int)$db->query("SHOW GLOBAL STATUS LIKE 'Questions'")->fetchColumn(1);
    $page = $http($base . '/leads.php');
    $after = (int)$db->query("SHOW GLOBAL STATUS LIKE 'Questions'")->fetchColumn(1);
    $used = $after - $before - 1;
    $baseline = 18;
    echo "STATEMENTS before={$baseline} after={$used}\n";
    assert_eq(200, $page['status'], 'manager leads page loads');
    assert_true(strpos($page['body'], 'data-sales-board="1"') !== false, 'manager leads page shows the sales board');
    assert_true($used <= 17, 'manager leads page runs 17 or fewer statements (now ' . $used . ', was ' . $baseline . ')');
    assert_true(strpos($page['body'], 'leads.duplicate_flag') === false, 'the manager list does not show a duplicate badge');
    proc_terminate($proc);
    proc_close($proc);
}

sales_board_cleanup($db);
$db->exec("DELETE FROM users WHERE email IN ('sales-board-mgr@example.test', 'sales-board-mgr-touch@example.test')");

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
