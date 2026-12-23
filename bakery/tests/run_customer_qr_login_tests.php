<?php
/** Customer QR login integration tests. Run against the local database only. */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/customer_qr_login.php';
require_once $root . '/includes/auth.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);
$results = [];
function qr_test(bool $condition, string $message): void {
    global $results;
    $results[] = [$condition, $message];
}

function qr_unused_code(PDO $db, int $customerId): string {
    for ($candidate = 6200; $candidate <= 6399; $candidate++) {
        $candidateCode = (string)$candidate;
        if (bakery_customer_portal_code_available($db, $customerId, $candidateCode)) {
            return $candidateCode;
        }
    }
    throw new RuntimeException('No available test code.');
}

function qr_http(string $url, array $opts = []): array {
    $headers = $opts['headers'] ?? [];
    $cookie = $opts['cookie'] ?? '';
    $headerLines = $headers;
    if ($cookie !== '') {
        $headerLines[] = 'Cookie: ' . $cookie;
    }
    $http = [
        'method' => $opts['method'] ?? 'GET',
        'header' => implode("\r\n", $headerLines),
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 8,
    ];
    if (!empty($opts['body'])) {
        $http['content'] = $opts['body'];
        $http['header'] .= ($http['header'] !== '' ? "\r\n" : '') . "Content-Type: application/x-www-form-urlencoded";
    }
    $ctx = stream_context_create(['http' => $http]);
    $body = (string)@file_get_contents($url, false, $ctx);
    $status = 0;
    $setCookie = '';
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int)$m[1];
        }
        if (stripos($line, 'Set-Cookie:') === 0 && preg_match('/PHPSESSID=([^;]+)/', $line, $m)) {
            $setCookie = 'PHPSESSID=' . $m[1];
        }
    }
    return ['status' => $status, 'body' => $body, 'cookie' => $setCookie !== '' ? $setCookie : $cookie];
}

$customer = $db->query('SELECT id, name, portal_code, portal_enabled, portal_code_hash FROM customers WHERE is_active = 1 ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
if (!$customer) {
    fwrite(STDERR, "No active customer found.\n");
    exit(1);
}

$customerId = (int)$customer['id'];
$originalCode = $customer['portal_code'];
$originalEnabled = (int)$customer['portal_enabled'];
$originalHash = $customer['portal_code_hash'] ?? null;
$createdInviteIds = [];
$createdUserIds = [];
$otherId = 0;
$serverProc = null;
$serverPipes = [];

try {
    $db->prepare('UPDATE customers SET portal_code = NULL, portal_enabled = 0 WHERE id = ?')->execute([$customerId]);
    $invite = bakery_customer_qr_create_invite($db, $customerId, []);
    $inviteRow = bakery_customer_qr_find_invite($db, $invite['token']);
    qr_test(strlen($invite['token']) === 48, 'generated invitation uses a strong random token');
    qr_test($inviteRow && (int)$inviteRow['customer_id'] === $customerId, 'generated invitation resolves to its customer');
    qr_test((int)$invite['expires_minutes'] === 30, 'in-person QR lasts 30 minutes');

    $enabled = $db->prepare('SELECT portal_enabled FROM customers WHERE id = ?');
    $enabled->execute([$customerId]);
    qr_test((int)$enabled->fetchColumn() === 1, 'making an invite turns portal access on for a store that had none');

    $stored = $db->prepare('SELECT id, token_hash, expires_at, ttl_minutes FROM customer_qr_login_invites WHERE customer_id = ? ORDER BY id DESC LIMIT 1');
    $stored->execute([$customerId]);
    $storedRow = $stored->fetch(PDO::FETCH_ASSOC);
    $createdInviteIds[] = (int)$storedRow['id'];
    qr_test($storedRow['token_hash'] !== $invite['token'] && $storedRow['token_hash'] === hash('sha256', $invite['token']), 'database stores only the token digest');
    $qrTtl = (int)$db->query("SELECT TIMESTAMPDIFF(MINUTE, NOW(), expires_at) FROM customer_qr_login_invites WHERE id = " . (int)$storedRow['id'])->fetchColumn();
    qr_test($qrTtl >= 28 && $qrTtl <= 30, '30-minute QR expiry is about 30 minutes from now');

    $code = qr_unused_code($db, $customerId);
    $mismatch = bakery_customer_qr_complete($db, $invite['token'], $code, '9999');
    qr_test(empty($mismatch['success']), 'new-code flow rejects a mismatched confirmation');
    qr_test((bool)bakery_customer_qr_find_invite($db, $invite['token']), 'failed attempt does not consume invitation');

    $created = bakery_customer_qr_complete($db, $invite['token'], $code, $code);
    qr_test(!empty($created['success']), 'first scan sets the code and signs in');
    qr_test(!bakery_customer_qr_find_invite($db, $invite['token']), 'successful login consumes invitation');
    $used = bakery_customer_qr_invite_status($db, $invite['token']);
    qr_test(($used['state'] ?? '') === 'used', 'a used invite reports that it was already used');
    $reuse = bakery_customer_qr_complete($db, $invite['token'], $code, $code);
    qr_test(empty($reuse['success']), 'a used invite cannot sign in again');

    bakery_portal_logout();
    $returnInvite = bakery_customer_qr_create_invite($db, $customerId, []);
    $stored->execute([$customerId]);
    $createdInviteIds[] = (int)$stored->fetch(PDO::FETCH_ASSOC)['id'];
    $newCode = qr_unused_code($db, $customerId);
    $reset = bakery_customer_qr_complete($db, $returnInvite['token'], $newCode, $newCode);
    qr_test(!empty($reset['success']), 'a valid invite lets the store choose a new code without the old one');
    $saved = $db->prepare('SELECT portal_code FROM customers WHERE id = ?');
    $saved->execute([$customerId]);
    qr_test((string)$saved->fetchColumn() === $newCode, 'invite reset stores the new 4-digit code');

    bakery_portal_logout();
    $textInvite = bakery_customer_qr_create_invite($db, $customerId, [], BAKERY_CUSTOMER_INVITE_TTL_MINUTES);
    $stored->execute([$customerId]);
    $textRow = $stored->fetch(PDO::FETCH_ASSOC);
    $createdInviteIds[] = (int)$textRow['id'];
    qr_test((int)$textInvite['expires_minutes'] === 4320, 'texted invite lasts 72 hours');
    $textTtl = (int)$db->query('SELECT TIMESTAMPDIFF(HOUR, NOW(), expires_at) FROM customer_qr_login_invites WHERE id = ' . (int)$textRow['id'])->fetchColumn();
    qr_test($textTtl >= 70 && $textTtl <= 72, '72-hour invite expiry is about 72 hours from now');
    $textCode = qr_unused_code($db, $customerId);
    $textOk = bakery_customer_qr_complete($db, $textInvite['token'], $textCode, $textCode);
    qr_test(!empty($textOk['success']), 'a 72-hour invite works once');
    $textAgain = bakery_customer_qr_complete($db, $textInvite['token'], $textCode, $textCode);
    qr_test(empty($textAgain['success']), 'a 72-hour invite says it is already used the second time');

    bakery_portal_logout();
    $shortInvite = bakery_customer_qr_create_invite($db, $customerId, []);
    $stored->execute([$customerId]);
    $shortRow = $stored->fetch(PDO::FETCH_ASSOC);
    $createdInviteIds[] = (int)$shortRow['id'];
    $db->prepare('UPDATE customer_qr_login_invites SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?')->execute([(int)$shortRow['id']]);
    $expiredStatus = bakery_customer_qr_invite_status($db, $shortInvite['token']);
    qr_test(($expiredStatus['state'] ?? '') === 'expired', 'a 30-minute QR expires at 30 minutes');
    qr_test(!bakery_customer_qr_find_invite($db, $shortInvite['token']), 'an expired QR is no longer a valid invite');

    $pageSrc = (string)file_get_contents($root . '/qr_login.php');
    qr_test(strpos($pageSrc, "bakery_require_role(['administrator', 'manager', 'driver', 'driver_assistant'])") !== false, 'qr_login.php lets a manager open the invite page');
    qr_test(strpos($pageSrc, 'sms:') !== false || strpos($pageSrc, 'data-sms-link') !== false, 'staff page offers Text the link');
    qr_test(strpos((string)file_get_contents($root . '/customer_qr_login.php'), "isset(\$_GET['signup'])") !== false, 'lead sign-up branch stays on customer_qr_login.php');

    $otherPhone = (string)random_int(4200000000, 4299999999);
    $db->prepare(
        "INSERT INTO customers (name, phone, address, pricing_tier, is_active, portal_enabled, portal_code)
         VALUES (?, ?, '300 Invite Street', 'wholesale', 1, 1, NULL)"
    )->execute(['Invite other store ' . $otherPhone, $otherPhone]);
    $otherId = (int)$db->lastInsertId();
    $otherInvite = bakery_customer_qr_create_invite($db, $otherId, []);
    $otherInviteId = (int)$db->query('SELECT id FROM customer_qr_login_invites WHERE customer_id = ' . $otherId . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    $createdInviteIds[] = $otherInviteId;

    $roleIds = [];
    foreach ($db->query('SELECT id, slug FROM roles') as $roleRow) {
        $roleIds[$roleRow['slug']] = (int)$roleRow['id'];
    }
    $insertUser = $db->prepare(
        'INSERT INTO users (email, password_hash, login_code, display_name, role_id, is_active)
         VALUES (?, ?, ?, ?, ?, 1)'
    );
    $bakerCode = '9014';
    $salesCode = '9015';
    $codeTaken = $db->prepare('SELECT 1 FROM users WHERE login_code = ? LIMIT 1');
    foreach (['9014', '9016', '9018'] as $try) {
        $codeTaken->execute([$try]);
        if (!$codeTaken->fetchColumn()) { $bakerCode = $try; break; }
    }
    foreach (['9015', '9017', '9019'] as $try) {
        $codeTaken->execute([$try]);
        if (!$codeTaken->fetchColumn()) { $salesCode = $try; break; }
    }
    $managerCode = '9013';
    foreach (['9013', '9021', '9022'] as $try) {
        $codeTaken->execute([$try]);
        if (!$codeTaken->fetchColumn()) { $managerCode = $try; break; }
    }
    $insertUser->execute(['baker-invite-test@example.test', password_hash('unused', PASSWORD_DEFAULT), $bakerCode, 'Invite Baker', $roleIds['baker']]);
    $createdUserIds[] = (int)$db->lastInsertId();
    $insertUser->execute(['sales-invite-test@example.test', password_hash('unused', PASSWORD_DEFAULT), $salesCode, 'Invite Sales', $roleIds['sales']]);
    $createdUserIds[] = (int)$db->lastInsertId();
    $insertUser->execute(['manager-invite-test@example.test', password_hash('unused', PASSWORD_DEFAULT), $managerCode, 'Invite Manager', $roleIds['manager']]);
    $createdUserIds[] = (int)$db->lastInsertId();

    $port = 8093;
    $serverProc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $serverPipes,
        $root
    );
    qr_test(is_resource($serverProc), 'php built-in server starts for role checks');
    $ready = false;
    for ($i = 0; $i < 25; $i++) {
        $ping = @file_get_contents('http://127.0.0.1:' . $port . '/login.php');
        if ($ping !== false) { $ready = true; break; }
        usleep(100000);
    }
    qr_test($ready, 'login page answers on the local test server');

    $loginAs = function (string $code) use ($port): array {
        $get = qr_http('http://127.0.0.1:' . $port . '/login.php');
        $token = '';
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $get['body'], $m)) {
            $token = $m[1];
        }
        return qr_http('http://127.0.0.1:' . $port . '/login.php', [
            'method' => 'POST',
            'cookie' => $get['cookie'],
            'body' => http_build_query(['csrf_token' => $token, 'code' => $code, 'next' => '/qr_login.php']),
        ]);
    };

    $managerLogin = $loginAs($managerCode);
    $managerPage = qr_http('http://127.0.0.1:' . $port . '/qr_login.php', ['cookie' => $managerLogin['cookie']]);
    qr_test($managerPage['status'] === 200 && strpos($managerPage['body'], 'qr-staff-page') !== false, 'a manager can open qr_login.php');

    $bakerLogin = $loginAs($bakerCode);
    $bakerPage = qr_http('http://127.0.0.1:' . $port . '/qr_login.php', ['cookie' => $bakerLogin['cookie']]);
    qr_test(in_array($bakerPage['status'], [302, 403], true) || strpos($bakerPage['body'], 'qr-staff-page') === false, 'a baker cannot open qr_login.php');

    $salesLogin = $loginAs($salesCode);
    $salesPage = qr_http('http://127.0.0.1:' . $port . '/qr_login.php', ['cookie' => $salesLogin['cookie']]);
    qr_test(in_array($salesPage['status'], [302, 403], true) || strpos($salesPage['body'], 'qr-staff-page') === false, 'a sales user cannot open qr_login.php');

    $_POST = [];
    bakery_portal_clear_session();
    $rememberToken = bakery_portal_issue_trusted_device($db, $customerId, true);
    $trustCookie = BAKERY_PORTAL_TRUST_COOKIE . '=' . $rememberToken;
    $otherPage = qr_http(
        'http://127.0.0.1:' . $port . '/customer_qr_login.php?token=' . rawurlencode($otherInvite['token']),
        ['cookie' => $trustCookie]
    );
    qr_test($otherPage['status'] === 200 && strpos($otherPage['body'], 'qr-code-form') !== false, 'a remembered phone can still open another store invite');
    $stillThere = $db->prepare('SELECT COUNT(*) FROM customer_trusted_devices WHERE customer_id = ? AND token_hash = ? AND revoked_at IS NULL');
    $stillThere->execute([$customerId, hash('sha256', $rememberToken)]);
    qr_test((int)$stillThere->fetchColumn() === 1, 'opening another store invite keeps the first store remember-me row');
    $samePage = qr_http('http://127.0.0.1:' . $port . '/customer_qr_login.php', ['cookie' => $trustCookie]);
    qr_test($samePage['status'] === 302, 'a remembered phone with no invite still goes to the portal');
} finally {
    bakery_portal_logout();
    if (is_resource($serverProc)) {
        $status = proc_get_status($serverProc);
        if (!empty($status['pid'])) {
            proc_terminate($serverProc);
            $pid = (int)$status['pid'];
            usleep(100000);
            if (function_exists('posix_kill') && posix_kill($pid, 0)) {
                posix_kill($pid, SIGKILL);
            }
        }
        proc_close($serverProc);
    }
    foreach ($serverPipes as $pipe) {
        if (is_resource($pipe)) fclose($pipe);
    }
    if ($createdInviteIds) {
        $placeholders = implode(',', array_fill(0, count($createdInviteIds), '?'));
        $db->prepare("DELETE FROM customer_qr_login_invites WHERE id IN ($placeholders)")->execute($createdInviteIds);
    }
    if ($createdUserIds) {
        $placeholders = implode(',', array_fill(0, count($createdUserIds), '?'));
        $db->prepare("DELETE FROM users WHERE id IN ($placeholders)")->execute($createdUserIds);
    }
    if (table_exists($db, 'customer_trusted_devices')) {
        $db->prepare('DELETE FROM customer_trusted_devices WHERE customer_id = ?')->execute([$customerId]);
        if (!empty($otherId)) {
            $db->prepare('DELETE FROM customer_trusted_devices WHERE customer_id = ?')->execute([$otherId]);
        }
    }
    if (!empty($otherId)) {
        $db->prepare('DELETE FROM customer_qr_login_invites WHERE customer_id = ?')->execute([$otherId]);
        $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$otherId]);
    }
    $db->prepare('UPDATE customers SET portal_code = ?, portal_enabled = ?, portal_code_hash = ? WHERE id = ?')->execute([$originalCode, $originalEnabled, $originalHash, $customerId]);
}

$pass = 0;
$fail = 0;
foreach ($results as [$ok, $message]) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $message . "\n";
    $ok ? $pass++ : $fail++;
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
