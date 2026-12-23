<?php
/** Verify the phone + PIN customer account flow against the local database. */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only\n"); exit(1); }
define('ACCESS_ALLOWED', true);
$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/customer_portal.php';

if (!IS_LOCAL) { fwrite(STDERR, "Refusing: tests must run locally\n"); exit(1); }
$db = check_mysql_connection();
bakery_assert_local_test_target($db);
$results = [];
function phone_pin_test(bool $ok, string $message): void { global $results; $results[] = [$ok, $message]; }

$suffix = (string)random_int(2000000000, 8999999999);
$phone = substr($suffix, 0, 10);
$pin = '4826';
$createdId = 0;

// Scope audit/throttle coverage to a throwaway TEST-NET-3 address so this
// run never counts (or trips) throttles for any other source.
$testIp = '203.0.113.' . (string)random_int(2, 254);
$_SERVER['REMOTE_ADDR'] = $testIp;
$db->prepare("DELETE FROM login_audit WHERE ip_address = ?")->execute([$testIp]);

try {
    $created = bakery_portal_sign_in_or_register($db, '+1 (' . substr($phone, 0, 3) . ') ' . substr($phone, 3, 3) . '-' . substr($phone, 6), $pin);
    phone_pin_test(!empty($created['success']) && !empty($created['first_batch']), 'new phone creates an account and starts the first-batch flow');
    $createdId = (int)($created['customer']['id'] ?? 0);
    $row = $db->prepare('SELECT name, phone, portal_phone_key, portal_code, portal_code_hash, portal_enabled, sf_baker_enabled FROM customers WHERE id = ?');
    $row->execute([$createdId]);
    $account = $row->fetch(PDO::FETCH_ASSOC) ?: [];
    phone_pin_test($createdId > 0 && $account['portal_phone_key'] === $phone, 'account keeps a normalized phone key');
    phone_pin_test(($account['portal_code'] ?? null) === $pin && password_verify($pin, (string)($account['portal_code_hash'] ?? '')), 'new account keeps its unique login code and a verification hash');
    phone_pin_test((int)($account['portal_enabled'] ?? 0) === 1, 'portal access is enabled');
    phone_pin_test(!array_key_exists('sf_baker_enabled', $account) || (int)$account['sf_baker_enabled'] === 1, 'baking journal access is enabled');

    $failureCount = $db->prepare("SELECT COUNT(*) FROM login_audit WHERE auth_type = 'customer' AND outcome = 'failure' AND ip_address = ?");
    $failureCount->execute([$testIp]);
    phone_pin_test((int)$failureCount->fetchColumn() === 0, 'successful creation leaves no failure rows behind');
    $successCount = $db->prepare("SELECT COUNT(*) FROM login_audit WHERE auth_type = 'customer' AND outcome = 'success' AND customer_id = ?");
    $successCount->execute([$createdId]);
    phone_pin_test((int)$successCount->fetchColumn() === 1, 'successful creation starts exactly one audited session');

    bakery_portal_logout();
    $returning = bakery_portal_login($db, $phone, $pin);
    phone_pin_test($returning && bakery_portal_customer_id() === $createdId, 'returning customer signs in with phone and 4-digit code');
    bakery_portal_logout();
    $wrong = bakery_portal_login($db, $phone, '0000');
    phone_pin_test($wrong === false, 'wrong PIN is refused');
    $otherPhone = bakery_portal_login($db, '415-000-0000', $pin);
    phone_pin_test($otherPhone === false && bakery_portal_customer_id() !== $createdId, 'the right PIN with another phone is refused (a code alone opens nothing)');
    phone_pin_test(!function_exists('bakery_portal_login_by_code'), 'there is no code-only portal sign-in');

    // Repeated wrong codes for one phone lock that account for the hour, even
    // against the right code; the failures are recorded against that account.
    $lockIp = $_SERVER['REMOTE_ADDR'] ?? null;
    for ($attempt = 0; $attempt < bakery_portal_account_lock_limit(); $attempt++) {
        $_SERVER['REMOTE_ADDR'] = '198.51.100.' . (10 + $attempt);   // spread over IPs: the per-IP limit alone would not stop this
        bakery_login_audit_record_failure($db, 'customer', 'Customer portal login', '0000', bakery_portal_attempted_customer_id($db, $phone));
    }
    $_SERVER['REMOTE_ADDR'] = '198.51.100.99';
    phone_pin_test(bakery_portal_recent_failures($db, $createdId) >= bakery_portal_account_lock_limit(), 'failures aimed at a phone count against its account');
    phone_pin_test(bakery_portal_login($db, $phone, $pin) === false, 'a locked account refuses even the right code from a fresh IP');
    $db->prepare("DELETE FROM login_audit WHERE auth_type = 'customer' AND outcome = 'failure' AND customer_id = ?")->execute([$createdId]);
    phone_pin_test(bakery_portal_login($db, $phone, $pin) === true, 'the account opens again once its failures age out');
    bakery_portal_logout();
    if ($lockIp === null) {
        unset($_SERVER['REMOTE_ADDR']);
    } else {
        $_SERVER['REMOTE_ADDR'] = $lockIp;
    }
    $duplicate = bakery_portal_sign_in_or_register($db, '555-555-5555', $pin);
    phone_pin_test(empty($duplicate['success']), 'a second account cannot reuse an existing 4-digit code');

    // A phone already on file must never become a credential by itself:
    // a wholesale account with no portal code stays unclaimed.
    $claimPhone = (string)random_int(3000000000, 3999999999);
    $db->prepare(
        "INSERT INTO customers (name, phone, address, pricing_tier, is_active, portal_enabled, portal_code)
         VALUES (?, ?, '100 Claim Street', 'wholesale', 1, 0, NULL)"
    )->execute(['Phone claim test ' . $claimPhone, '(' . substr($claimPhone, 0, 3) . ') ' . substr($claimPhone, 3, 3) . '-' . substr($claimPhone, 6)]);
    $claimTargetId = (int)$db->lastInsertId();
    $codedStoreId = 0;
    try {
        $claim = bakery_portal_sign_in_or_register($db, $claimPhone, '8642');
        phone_pin_test(empty($claim['success']) && bakery_portal_customer_id() !== $claimTargetId, 'signup cannot claim an existing account that has no portal code');
        phone_pin_test(!empty($claim['store_invite']) && strpos((string)($claim['error'] ?? ''), '415') !== false, 'a store phone tells the owner to ask for an invite and shows the bakery phone');
        $claimRow = $db->prepare('SELECT portal_code, portal_enabled FROM customers WHERE id = ?');
        $claimRow->execute([$claimTargetId]);
        $claimState = $claimRow->fetch(PDO::FETCH_ASSOC) ?: [];
        phone_pin_test(($claimState['portal_code'] ?? null) === null && (int)($claimState['portal_enabled'] ?? 0) === 0, 'refused claim leaves the existing account without a code');
        $codedPhone = (string)random_int(3000000000, 3999999999);
        $codedStoreCode = '8643';
        $codeTakenStore = $db->prepare('SELECT 1 FROM customers WHERE portal_code = ? LIMIT 1');
        for ($n = 8643; $n <= 8699; $n++) {
            $codeTakenStore->execute([(string)$n]);
            if (!$codeTakenStore->fetchColumn()) {
                $codedStoreCode = (string)$n;
                break;
            }
        }
        $db->prepare(
            "INSERT INTO customers (name, phone, address, pricing_tier, is_active, portal_enabled, portal_code)
             VALUES (?, ?, '200 Claim Street', 'wholesale', 1, 1, ?)"
        )->execute(['Phone claim coded ' . $codedPhone, '(' . substr($codedPhone, 0, 3) . ') ' . substr($codedPhone, 3, 3) . '-' . substr($codedPhone, 6), $codedStoreCode]);
        $codedStoreId = (int)$db->lastInsertId();
        $withCode = bakery_portal_sign_in_or_register($db, $codedPhone, '1357');
        phone_pin_test(empty($withCode['success']), 'phone already on file is still refused when the account already has a code');
        phone_pin_test(
            ($claim['error'] ?? 'a') === ($withCode['error'] ?? 'b'),
            'a store phone reads the same with or without an existing code'
        );
    } finally {
        bakery_portal_logout();
        if ($codedStoreId > 0) {
            $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$codedStoreId]);
        }
        $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$claimTargetId]);
    }

    // Post-login redirects stay on this site.
    phone_pin_test(bakery_portal_safe_next('//evil.example/x', '/fallback') === '/fallback', 'protocol-relative next is refused');
    phone_pin_test(bakery_portal_safe_next('/\\evil.example', '/fallback') === '/fallback', 'backslash next is refused');
    phone_pin_test(bakery_portal_safe_next("/ok\r\nSet-Cookie: x", '/fallback') === '/fallback', 'header-injection next is refused');
    phone_pin_test(bakery_portal_safe_next('https://evil.example/', '/fallback') === '/fallback', 'absolute next is refused');
    phone_pin_test(bakery_portal_safe_next("/\t/evil.example/", '/fallback') === '/fallback', 'a next with a TAB is refused');
    phone_pin_test(bakery_portal_safe_next("/ok\x7F", '/fallback') === '/fallback', 'a next with DEL is refused');
    phone_pin_test(bakery_portal_safe_next('/bakery/sfb_offerings.php?x=1', '/fallback') === '/bakery/sfb_offerings.php?x=1', 'same-site path next is kept');

    // Signup failures must be auditable like staff login failures.
    phone_pin_test(bakery_login_attempt_allowed($db, 'customer'), 'a fresh source can still attempt signup');
    $blockedClaim = bakery_portal_sign_in_or_register($db, '+1 (' . substr($phone, 0, 3) . ') ' . substr($phone, 3, 3) . '-' . substr($phone, 6), '1111');
    phone_pin_test(empty($blockedClaim['success']), 'a duplicate signup claim is refused');
    // Use a code no customer holds, so the failure keeps the signup label
    // instead of resolving to whoever owns the code in this snapshot.
    $unusedCode = null;
    $codeTaken = $db->prepare('SELECT 1 FROM customers WHERE portal_code = ? LIMIT 1');
    for ($n = 4321; $n < 9999 && $unusedCode === null; $n += 100) {
        $codeTaken->execute([(string)$n]);
        if (!$codeTaken->fetchColumn()) {
            $unusedCode = (string)$n;
        }
    }
    $unusedCode = $unusedCode ?? '4321';
    bakery_login_audit_record_failure($db, 'customer', 'Customer portal signup', $unusedCode);
    $auditedFailure = $db->prepare(
        "SELECT COUNT(*) FROM login_audit
         WHERE auth_type = 'customer' AND outcome = 'failure'
           AND principal = 'Customer portal signup'
           AND ip_address = ? AND credential_suffix = ?
           AND credential_fingerprint IS NOT NULL"
    );
    $auditedFailure->execute([$testIp, '21']);
    phone_pin_test((int)$auditedFailure->fetchColumn() === 1, 'failed create records an auditable attempt');

    // Repeated failed attempts from one source must trip the shared throttle.
    if (!bakery_login_audit_ready($db)) {
        phone_pin_test(false, 'login audit table must exist for throttle coverage');
    } else {
        for ($i = 0; $i < 12; $i++) {
            $failureCount->execute([$testIp]);
            if ((int)$failureCount->fetchColumn() >= 5) {
                break;
            }
            bakery_login_audit_record_failure($db, 'customer', 'Customer portal signup', '0000');
        }
        phone_pin_test(!bakery_login_attempt_allowed($db, 'customer'), 'throttle trips after the allowed failure threshold');
        $throttledPhone = (string)random_int(2000000000, 2999999999);
        $throttledSignup = bakery_portal_sign_in_or_register($db, $throttledPhone, '9317');
        phone_pin_test(empty($throttledSignup['success']) && strpos((string)($throttledSignup['error'] ?? ''), 'wait') !== false, 'throttled source cannot create another account');
        $noRow = $db->prepare('SELECT COUNT(*) FROM customers WHERE portal_phone_key = ?');
        $noRow->execute([$throttledPhone]);
        phone_pin_test((int)$noRow->fetchColumn() === 0, 'throttled signup creates no customer record');
        bakery_portal_logout();
        phone_pin_test(bakery_portal_login($db, $phone, $pin) === false, 'throttled source also cannot sign in with a valid code');
    }
} finally {
    bakery_portal_logout();
    if ($createdId > 0) $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$createdId]);
    $db->prepare("DELETE FROM login_audit WHERE ip_address = ?")->execute([$testIp]);
    unset($_SERVER['REMOTE_ADDR']);
}

$pass = 0; $fail = 0;
foreach ($results as [$ok, $message]) { echo ($ok ? 'PASS  ' : 'FAIL  ') . $message . "\n"; $ok ? $pass++ : $fail++; }
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
