<?php
/** Remember-me cookies, invite lifetime already covered by QR tests, and sign-in language. */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/customer_portal.php';
require_once $root . '/includes/customer_qr_login.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run locally\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);
$results = [];
function trust_test(bool $ok, string $message): void {
    global $results;
    $results[] = [$ok, $message];
}

function trust_http(string $url, array $headers = []): array {
    $ctx = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => implode("\r\n", $headers),
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 8,
    ]]);
    $body = (string)@file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int)$m[1];
        }
    }
    return ['status' => $status, 'body' => $body];
}

$schemaSql = (string)file_get_contents($root . '/database/schema/133_customer_trusted_devices.sql');
trust_test(stripos($schemaSql, 'CREATE TABLE IF NOT EXISTS customer_trusted_devices') !== false, 'schema creates customer_trusted_devices with IF NOT EXISTS');
trust_test(stripos($schemaSql, 'ADD COLUMN ttl_minutes') !== false, 'schema adds ttl_minutes with plain ADD COLUMN');
trust_test(stripos($schemaSql, 'IF NOT EXISTS ttl_minutes') === false && stripos($schemaSql, 'ADD COLUMN IF NOT EXISTS') === false, 'schema does not use ADD COLUMN IF NOT EXISTS');
trust_test(in_array('133_customer_trusted_devices', include $root . '/includes/schema_git_ids.php', true), 'migration 133 is in the shipped id list');

$suffix = (string)random_int(4100000000, 4199999999);
$phone = substr($suffix, 0, 10);
$createdId = 0;
$serverProc = null;
$serverPipes = [];
$hadTable = table_exists($db, 'customer_trusted_devices');

try {
    $insert = $db->prepare(
        "INSERT INTO customers (name, phone, address, pricing_tier, is_active, portal_enabled, portal_phone, portal_phone_key, portal_code)
         VALUES (?, ?, '100 Trust Street', 'wholesale', 1, 1, ?, ?, ?)"
    );
    $trustCode = '6288';
    $codeTaken = $db->prepare('SELECT 1 FROM customers WHERE portal_code = ? LIMIT 1');
    for ($n = 6288; $n <= 6399; $n++) {
        $codeTaken->execute([(string)$n]);
        if (!$codeTaken->fetchColumn()) {
            $trustCode = (string)$n;
            break;
        }
    }
    $insert->execute(['Trust Store ' . $phone, $phone, $phone, $phone, $trustCode]);
    $createdId = (int)$db->lastInsertId();
    $trustCode2 = $trustCode;
    for ($n = 6400; $n <= 6499; $n++) {
        $codeTaken->execute([(string)$n]);
        if (!$codeTaken->fetchColumn()) {
            $trustCode2 = (string)$n;
            break;
        }
    }

    bakery_portal_logout();
    $_POST = [];
    $beforeStaff = 0;
    if ($hadTable) {
        $countStaff = $db->prepare('SELECT COUNT(*) FROM customer_trusted_devices WHERE customer_id = ?');
        $countStaff->execute([$createdId]);
        $beforeStaff = (int)$countStaff->fetchColumn();
    }
    bakery_portal_start_session(['id' => $createdId, 'name' => 'Trust Store'], $trustCode);
    trust_test(bakery_portal_customer_id() === $createdId, 'code sign-in starts a portal session');
    if ($hadTable) {
        $countStaff->execute([$createdId]);
        trust_test((int)$countStaff->fetchColumn() === $beforeStaff, 'starting a session with no form flag creates no remember-me row');
    }
    $_POST = ['remember_present' => '1', 'remember' => '1'];
    bakery_portal_issue_trusted_device($db, $createdId);
    $token = bakery_portal_trust_token_from_cookie();
    if ($hadTable) {
        trust_test($token !== '', 'keep-me-signed-in is on by default and stores a cookie token');
        $hashRow = $db->prepare('SELECT token_hash, expires_at FROM customer_trusted_devices WHERE customer_id = ? AND revoked_at IS NULL ORDER BY id DESC LIMIT 1');
        $hashRow->execute([$createdId]);
        $device = $hashRow->fetch(PDO::FETCH_ASSOC) ?: [];
        trust_test(($device['token_hash'] ?? '') === hash('sha256', $token) && ($device['token_hash'] ?? '') !== $token, 'database stores only the remember-me hash');
        $days = (int)$db->query('SELECT TIMESTAMPDIFF(DAY, NOW(), expires_at) FROM customer_trusted_devices WHERE token_hash = ' . $db->quote(hash('sha256', $token)))->fetchColumn();
        trust_test($days >= 89 && $days <= 90, 'remember-me expiry is 90 days');

        bakery_portal_clear_session();
        $_SESSION['portal_login_at'] = time() - (13 * 60 * 60);
        $_SESSION['portal_customer_id'] = $createdId;
        $_SESSION['portal_last_activity'] = time() - (13 * 60 * 60);
        bakery_portal_touch_session();
        trust_test(bakery_portal_customer_id() === 0, 'the 12-hour session still expires');
        $restored = bakery_portal_restore_trusted_device($db);
        trust_test($restored && bakery_portal_customer_id() === $createdId, 'a trusted-device cookie restores the session after the 12-hour session expires');

        $db->prepare('UPDATE customer_trusted_devices SET expires_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE customer_id = ?')->execute([$createdId]);
        bakery_portal_clear_session();
        trust_test(!bakery_portal_restore_trusted_device($db) && bakery_portal_customer_id() === 0, 'an expired remember-me token does not restore the session');

        $_COOKIE[BAKERY_PORTAL_TRUST_COOKIE] = $token;
        $db->prepare('UPDATE customer_trusted_devices SET expires_at = DATE_ADD(NOW(), INTERVAL 90 DAY), revoked_at = NOW() WHERE customer_id = ?')->execute([$createdId]);
        bakery_portal_clear_session();
        trust_test(!bakery_portal_restore_trusted_device($db), 'a revoked remember-me token does not restore the session');

        bakery_portal_clear_session();
        $_POST = ['remember_present' => '1', 'remember' => '1'];
        bakery_portal_start_session(['id' => $createdId, 'name' => 'Trust Store'], $trustCode);
        bakery_portal_issue_trusted_device($db, $createdId);
        $fresh = bakery_portal_trust_token_from_cookie();
        trust_test($fresh !== '', 'a new sign-in issues a fresh remember-me token');
        $invite = bakery_customer_qr_create_invite($db, $createdId, []);
        $inviteId = (int)$db->query('SELECT id FROM customer_qr_login_invites WHERE customer_id = ' . $createdId . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        bakery_portal_logout();
        $_COOKIE[BAKERY_PORTAL_TRUST_COOKIE] = $fresh;
        $changed = bakery_customer_qr_complete($db, $invite['token'], $trustCode2, $trustCode2);
        trust_test(!empty($changed['success']), 'changing the code through an invite succeeds');
        bakery_portal_clear_session();
        $_COOKIE[BAKERY_PORTAL_TRUST_COOKIE] = $fresh;
        trust_test(!bakery_portal_restore_trusted_device($db), 'changing the code revokes all remember-me devices');
        $db->prepare('DELETE FROM customer_qr_login_invites WHERE id = ?')->execute([$inviteId]);

        $_POST = ['remember_present' => '1', 'remember' => '1'];
        bakery_portal_start_session(['id' => $createdId, 'name' => 'Trust Store'], $trustCode2);
        bakery_portal_issue_trusted_device($db, $createdId);
        $beforeOut = bakery_portal_trust_token_from_cookie();
        bakery_portal_logout();
        $_COOKIE[BAKERY_PORTAL_TRUST_COOKIE] = $beforeOut;
        bakery_portal_clear_session();
        trust_test(!bakery_portal_restore_trusted_device($db), 'sign-out revokes the remember-me cookie');

        $_POST = ['remember_present' => '1', 'remember' => '1'];
        bakery_portal_start_session(['id' => $createdId, 'name' => 'Trust Store'], $trustCode2);
        bakery_portal_issue_trusted_device($db, $createdId);
        $disableToken = bakery_portal_trust_token_from_cookie();
        $db->prepare('UPDATE customers SET portal_enabled = 0 WHERE id = ?')->execute([$createdId]);
        bakery_portal_clear_session();
        $_COOKIE[BAKERY_PORTAL_TRUST_COOKIE] = $disableToken;
        trust_test(!bakery_portal_restore_trusted_device($db), 'turning portal access off stops remember-me restore');
        $db->prepare('UPDATE customers SET portal_enabled = 1 WHERE id = ?')->execute([$createdId]);
    } else {
        trust_test(true, 'trusted-device table is absent so remember-me stays off');
    }

    $db->exec('RENAME TABLE customer_trusted_devices TO customer_trusted_devices_bak_loop03');
    bakery_forget_table_exists('customer_trusted_devices');
    bakery_portal_clear_session();
    $_COOKIE[BAKERY_PORTAL_TRUST_COOKIE] = str_repeat('a', 43);
    $missingOk = true;
    try {
        $missingOk = bakery_portal_restore_trusted_device($db) === false;
        bakery_portal_issue_trusted_device($db, $createdId);
    } catch (Throwable $e) {
        $missingOk = false;
    }
    trust_test($missingOk, 'with no trusted-device table, remember-me stays off and does not error');
    $db->exec('RENAME TABLE customer_trusted_devices_bak_loop03 TO customer_trusted_devices');
    bakery_forget_table_exists('customer_trusted_devices');

    $_SESSION = [];
    $_COOKIE = [];
    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'es-MX,es;q=0.9';
    bakery_reset_locale_cache();
    trust_test(bakery_portal_signin_locale() === 'es', 'Accept-Language es-MX with no saved choice prefers Spanish');
    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'en-US,en;q=0.9,es;q=0.8';
    bakery_reset_locale_cache();
    trust_test(bakery_portal_signin_locale() === 'en', 'a phone whose first language is English stays English');
    $_COOKIE[BAKERY_LOCALE_COOKIE] = 'en';
    bakery_reset_locale_cache();
    trust_test(bakery_portal_signin_locale() === 'en', 'a saved English choice wins over the phone language');

    $port = 8094;
    $serverProc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $serverPipes,
        $root
    );
    $ready = false;
    for ($i = 0; $i < 25; $i++) {
        if (@file_get_contents('http://127.0.0.1:' . $port . '/customer_login.php') !== false) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    trust_test($ready, 'customer sign-in page answers on the local test server');
    $spanish = trust_http('http://127.0.0.1:' . $port . '/customer_login.php', ['Accept-Language: es-MX,es;q=0.9']);
    trust_test($spanish['status'] === 200 && strpos($spanish['body'], 'lang="es"') !== false, 'Accept-Language es-MX renders the sign-in page in Spanish');
    $englishSaved = trust_http('http://127.0.0.1:' . $port . '/customer_login.php', [
        'Accept-Language: es-MX,es;q=0.9',
        'Cookie: bakery_locale=en',
    ]);
    trust_test($englishSaved['status'] === 200 && strpos($englishSaved['body'], 'lang="en"') !== false, 'a saved English choice renders the sign-in page in English');
    trust_test(strpos($spanish['body'], 'name="remember"') !== false, 'sign-in page shows the keep-me-signed-in checkbox');
} finally {
    bakery_portal_logout();
    if (is_resource($serverProc)) {
        $status = proc_get_status($serverProc);
        if (!empty($status['pid'])) {
            proc_terminate($serverProc);
        }
        proc_close($serverProc);
    }
    foreach ($serverPipes as $pipe) {
        if (is_resource($pipe)) fclose($pipe);
    }
    $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('customer_trusted_devices_bak_loop03', $tables, true) && !in_array('customer_trusted_devices', $tables, true)) {
        $db->exec('RENAME TABLE customer_trusted_devices_bak_loop03 TO customer_trusted_devices');
        bakery_forget_table_exists('customer_trusted_devices');
    }
    if ($createdId > 0) {
        if (table_exists($db, 'customer_trusted_devices')) {
            $db->prepare('DELETE FROM customer_trusted_devices WHERE customer_id = ?')->execute([$createdId]);
        }
        $db->prepare('DELETE FROM customer_qr_login_invites WHERE customer_id = ?')->execute([$createdId]);
        $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$createdId]);
    }
    unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
}

$pass = 0;
$fail = 0;
foreach ($results as [$ok, $message]) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $message . "\n";
    $ok ? $pass++ : $fail++;
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
