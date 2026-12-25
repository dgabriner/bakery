<?php
/**
 * Auth + CSRF tests (Checkpoint 0D).
 * Usage: C:\php\php.exe bakery/tests/run_auth_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

ob_start();

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';

bakery_reset_isolated_test_db($root);
$setupCode = 0;
$setupOut = [];
if ($setupCode !== 0) {
    fwrite(STDERR, "setup_local_db failed\n" . implode("\n", $setupOut) . "\n");
    exit(1);
}
exec('"' . PHP_BINARY . '" ' . escapeshellarg($root . '/scripts/seed_local_users.php'), $seedOut, $seedCode);
if ($seedCode !== 0) {
    fwrite(STDERR, "seed_local_users failed\n" . implode("\n", $seedOut) . "\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/auth.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);
$pass = 0;
$fail = 0;

function t_assert($ok, $msg) {
    global $pass, $fail;
    if ($ok) {
        echo "PASS  $msg\n";
        $pass++;
    } else {
        echo "FAIL  $msg\n";
        $fail++;
    }
}

function auth_test_reset_session() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_id('auth-test-' . bin2hex(random_bytes(4)));
    session_start();
    $_SESSION = [];
}

auth_test_reset_session();
echo "=== Login success / failure ===\n";
t_assert(bakery_login($db, '9001') === true, 'admin login succeeds');
$user = bakery_current_user();
t_assert($user && $user['role_slug'] === 'administrator', 'session has administrator role');
t_assert(!empty($_SESSION['csrf_token']), 'csrf token set after login');
t_assert(BAKERY_SESSION_IDLE_SECONDS >= 30 * 24 * 60 * 60, 'staff session allows a 30-day operational idle window');
t_assert(BAKERY_SESSION_ABSOLUTE_SECONDS >= 90 * 24 * 60 * 60, 'staff session has a 90-day maximum lifetime');
t_assert(BAKERY_DRIVER_SESSION_IDLE_SECONDS >= 60 * 24 * 60 * 60, 'driver session allows a 60-day operational idle window');
t_assert(BAKERY_DRIVER_SESSION_ABSOLUTE_SECONDS >= 180 * 24 * 60 * 60, 'driver session has a 180-day maximum lifetime');
t_assert(BAKERY_DRIVER_TRUST_SECONDS >= 400 * 24 * 60 * 60, 'driver trusted phone uses the browser-supported rolling maximum');
t_assert(table_exists($db, 'driver_trusted_devices'), 'driver trusted-device migration is installed');

bakery_logout();
auth_test_reset_session();
t_assert(bakery_current_user() === null, 'logout clears user');

t_assert(bakery_login($db, '0000') === false, 'bad code fails');
t_assert(bakery_current_user() === null, 'no session user after failed login');

echo "=== Role permissions ===\n";
bakery_login($db, '9003');
t_assert(bakery_user_has_role(['driver']), 'driver has driver role');
t_assert(!bakery_user_has_role(['administrator', 'manager']), 'driver is not manager/admin');
t_assert(bakery_user_has_permission($db, 'delivery.execute'), 'driver has delivery.execute');
t_assert(!bakery_user_has_permission($db, 'admin.access'), 'driver lacks admin.access');
$driverUser = bakery_current_user();
$trustedToken = bakery_issue_driver_trusted_device($db, $driverUser);
t_assert((bool)preg_match('/^[A-Za-z0-9_-]{43}$/', $trustedToken), 'driver code login issues an opaque trusted-phone token');
$trustedHash = hash('sha256', $trustedToken);
$trustedStmt = $db->prepare('SELECT user_id, revoked_at FROM driver_trusted_devices WHERE token_hash = ?');
$trustedStmt->execute([$trustedHash]);
$trustedRow = $trustedStmt->fetch(PDO::FETCH_ASSOC);
t_assert((int)($trustedRow['user_id'] ?? 0) === (int)$driverUser['id'], 'trusted-phone database record links to the driver user');
t_assert(empty($trustedRow['revoked_at']), 'new trusted-phone record is active');

auth_test_reset_session();
$_COOKIE[BAKERY_DRIVER_TRUST_COOKIE] = $trustedToken;
t_assert(bakery_restore_driver_trusted_device($db) === true, 'trusted phone rebuilds a missing PHP session');
t_assert((bakery_current_user()['role_slug'] ?? '') === 'driver', 'restored trusted-phone session keeps driver role');
t_assert(!empty($_SESSION['csrf_token']), 'restored trusted-phone session receives a new CSRF token');
$_SESSION['auth_login_at'] = time() - BAKERY_DRIVER_SESSION_ABSOLUTE_SECONDS - 10;
$_SESSION['auth_last_activity'] = time() - BAKERY_DRIVER_SESSION_IDLE_SECONDS - 10;
bakery_touch_session();
t_assert(bakery_current_user() === null, 'expired PHP driver session is cleared without revoking phone trust');
t_assert(bakery_restore_driver_trusted_device($db) === true, 'trusted phone silently replaces an expired PHP session');
$_SESSION['auth_login_at'] = time() - BAKERY_SESSION_ABSOLUTE_SECONDS - 10;
$_SESSION['auth_last_activity'] = time() - BAKERY_SESSION_IDLE_SECONDS - 10;
bakery_touch_session();
t_assert(bakery_current_user() !== null, 'driver route session remains valid through a full workday');

bakery_logout();
$trustedStmt->execute([$trustedHash]);
$trustedRow = $trustedStmt->fetch(PDO::FETCH_ASSOC);
t_assert(!empty($trustedRow['revoked_at']), 'explicit logout revokes the trusted phone');
unset($_COOKIE[BAKERY_DRIVER_TRUST_COOKIE]);

echo "=== Driver Assistant pairing ===\n";
$assistantCode = '2937';
$codeProbe = $db->prepare('SELECT 1 FROM users WHERE login_code = ? LIMIT 1');
for ($attempt = 0; $attempt < 20; $attempt++) {
    $codeProbe->execute([$assistantCode]);
    if (!$codeProbe->fetchColumn()) {
        break;
    }
    $assistantCode = (string)random_int(2000, 8999);
}
$assistantCreated = bakery_upsert_code_user($db, [
    'email' => 'juan.assistant@local.test',
    'display_name' => 'Juan',
    'role' => 'driver_assistant',
    'code' => $assistantCode,
    'driver_id' => 1,
]);
t_assert($assistantCreated, 'Driver Assistant user can be created with a route driver');
$assistantStmt = $db->prepare(
    "SELECT u.id, u.driver_id, r.slug AS role_slug
     FROM users u JOIN roles r ON r.id = u.role_id WHERE u.email = ?"
);
$assistantStmt->execute(['juan.assistant@local.test']);
$assistant = $assistantStmt->fetch(PDO::FETCH_ASSOC);
t_assert(($assistant['role_slug'] ?? '') === 'driver_assistant', 'Juan has the Driver Assistant role');
t_assert(
    bakery_route_worker_driver_id($db, $assistant ?: null, '2099-08-17') === 1,
    'assistant defaults to the linked driver route'
);
$db->prepare(
    'INSERT INTO driver_assistant_assignments (assistant_user_id, driver_id, delivery_date)
     VALUES (?, 2, ?)'
)->execute([(int)$assistant['id'], '2099-08-17']);
t_assert(
    bakery_route_worker_driver_id($db, $assistant ?: null, '2099-08-17') === 2,
    'dated pairing overrides the default driver only for that day'
);
bakery_logout();
auth_test_reset_session();
t_assert(bakery_login($db, $assistantCode) === true, 'Driver Assistant code login succeeds');
t_assert(bakery_user_has_role(['driver_assistant']), 'assistant session has Driver Assistant role');
t_assert(bakery_user_has_permission($db, 'delivery.execute'), 'assistant has delivery.execute');
$_SESSION['auth_login_at'] = time() - BAKERY_SESSION_ABSOLUTE_SECONDS - 10;
$_SESSION['auth_last_activity'] = time() - BAKERY_SESSION_IDLE_SECONDS - 10;
bakery_touch_session();
t_assert(bakery_current_user() !== null, 'assistant route session remains valid through a full workday');

bakery_logout();
auth_test_reset_session();
bakery_login($db, '9002');
t_assert(bakery_user_has_permission($db, 'ops.manage'), 'manager has ops.manage');
t_assert(!bakery_user_has_permission($db, 'admin.access'), 'manager lacks admin.access');
t_assert(bakery_issue_driver_trusted_device($db, bakery_current_user()) === '', 'manager login never receives driver device trust');

echo "=== CSRF ===\n";
$token = bakery_csrf_token();
$_POST['csrf_token'] = $token;
t_assert(bakery_verify_csrf() === true, 'valid csrf passes');
$_POST['csrf_token'] = 'invalid';
t_assert(bakery_verify_csrf() === false, 'invalid csrf fails');
unset($_POST['csrf_token']);
$_SERVER['HTTP_X_CSRF_TOKEN'] = $token;
t_assert(bakery_verify_csrf() === true, 'csrf via header passes');
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
t_assert(bakery_verify_csrf() === false, 'missing csrf fails');

echo "=== Session expiry (idle) ===\n";
bakery_logout();
auth_test_reset_session();
bakery_login($db, '9001');
$_SESSION['auth_last_activity'] = time() - BAKERY_SESSION_IDLE_SECONDS - 10;
bakery_touch_session();
t_assert(empty($_SESSION['user_id']), 'idle timeout clears auth session');

echo "=== Public / protected script lists ===\n";
t_assert(in_array('guias.php', bakery_public_scripts(), true), 'driver guides page is public');
t_assert(in_array('login.php', bakery_public_scripts(), true), 'login is public');
t_assert(in_array('customer_qr_login.php', bakery_public_scripts(), true), 'customer QR entry is public');
t_assert(!in_array('baker.php', bakery_public_scripts(), true), 'baker.php is not public');

// The gate decides from the script that runs, never from a path written after it.
t_assert(bakery_request_script_name(['SCRIPT_NAME' => '/customers.php', 'PHP_SELF' => '/customers.php/login.php', 'PATH_INFO' => '/login.php']) === 'customers.php',
    'a path after the script does not rename the script');
t_assert(bakery_request_script_name(['SCRIPT_NAME' => '/bake/login.php', 'PHP_SELF' => '/bake/login.php']) === 'login.php',
    'the login page is still login.php under an app folder');
t_assert(bakery_request_script_name(['SCRIPT_NAME' => '/cgi-bin/php-cgi', 'SCRIPT_FILENAME' => '/home/site/bake/customers.php', 'PHP_SELF' => '/customers.php/survey.php']) === 'customers.php',
    'a CGI wrapper name falls back to the script file');
t_assert(bakery_request_script_name(['PHP_SELF' => '/customers.php/customer_login.php', 'PATH_INFO' => '/customer_login.php']) === 'customers.php',
    'with no server script name, the path after PHP_SELF is removed');
t_assert(!in_array(bakery_request_script_name(['SCRIPT_NAME' => '/billing_center.php', 'PHP_SELF' => '/billing_center.php/survey.php', 'PATH_INFO' => '/survey.php']), bakery_public_scripts(), true),
    'a staff page with a public page name after it is not public');
t_assert(in_array('test.php', bakery_diagnostic_scripts(), true), 'test.php is diagnostic');
t_assert(in_array('complete_delivery.php', bakery_driver_scripts(), true), 'complete_delivery is driver-accessible');
t_assert(in_array('driver_session_ping.php', bakery_driver_scripts(), true), 'driver session ping is driver-accessible');
t_assert(in_array('upload_driver_photo.php', bakery_driver_scripts(), true), 'upload_driver_photo is driver-accessible');
t_assert(in_array('get_driver_orders.php', bakery_driver_scripts(), true), 'get_driver_orders is driver-accessible');
t_assert(in_array('qr_login.php', bakery_driver_scripts(), true), 'customer QR generator is driver-accessible');
t_assert(in_array('cashier_shop_photos.php', bakery_cashier_scripts(), true), 'cashier shop photos is cashier-accessible');
t_assert(in_array('upload_shop_photo.php', bakery_cashier_scripts(), true), 'upload shop photo API is cashier-accessible');
t_assert(in_array('product_photos.php', bakery_cashier_scripts(), true), 'product photos is cashier-accessible');
t_assert(in_array('upload_product_photo.php', bakery_cashier_scripts(), true), 'upload product photo API is cashier-accessible');
t_assert(in_array('cashier_add_product.php', bakery_cashier_scripts(), true), 'cashier add product is cashier-accessible');
t_assert(bakery_role_home('cashier') === 'time_clock.php', 'cashier home is the time clock');
t_assert(bakery_role_uses_dedicated_home('cashier') === true, 'cashier login must not keep a default next of index.php');
t_assert(bakery_role_uses_dedicated_home('administrator') === false, 'administrators keep the requested next URL');
t_assert(bakery_ops_index_bypass_home('cashier') === 'time_clock.php', 'cashiers hitting the ops dashboard are sent to the time clock');
t_assert(isset(bakery_assignable_role_labels()['cashier']), 'User Management can assign the cashier type');
t_assert(in_array('production.php', bakery_baker_scripts(), true), 'production is baker-accessible');
t_assert(in_array('baker_mix.php', bakery_baker_scripts(), true), 'baker_mix is baker-accessible');
t_assert(in_array('pack_list.php', bakery_baker_scripts(), true), 'pack_list is baker-accessible');
t_assert(!in_array('index.php', bakery_baker_scripts(), true), 'index is not baker-accessible');
t_assert(!in_array('production_center.php', bakery_baker_scripts(), true), 'production center is not baker-accessible');
t_assert(!in_array('production_manager.php', bakery_baker_scripts(), true), 'production manager dashboard is not baker-accessible');
t_assert(bakery_navigation_roles_for_script('zz_unlisted_nav_probe.php') === [], 'unlisted scripts have no catalog roles');
t_assert(!in_array('driver', bakery_navigation_roles_for_script('zz_unlisted_nav_probe.php') ?: ['administrator'], true), 'unlisted scripts are refused for drivers (admin-only default-deny)');
t_assert(!in_array('baker', bakery_navigation_roles_for_script('zz_unlisted_nav_probe.php') ?: ['administrator'], true), 'unlisted scripts are refused for bakers (admin-only default-deny)');
t_assert(!in_array('cashier', bakery_navigation_roles_for_script('zz_unlisted_nav_probe.php') ?: ['administrator'], true), 'unlisted scripts are refused for cashiers (admin-only default-deny)');
t_assert(!in_array('users.php', bakery_driver_scripts(), true), 'drivers cannot reach User Management via catalog allowlist');
t_assert(!in_array('daily_orders.php', bakery_cashier_scripts(), true), 'cashiers cannot reach Daily Orders via catalog allowlist');

echo "=== Staff session revocation ===\n";
require_once $root . '/includes/users_admin.php';
$stampCode = '4816';
$stampEmail = 'stamp.driver@local.test';
$codeProbe = $db->prepare('SELECT 1 FROM users WHERE login_code = ? LIMIT 1');
for ($attempt = 0; $attempt < 20; $attempt++) {
    $codeProbe->execute([$stampCode]);
    if (!$codeProbe->fetchColumn()) {
        break;
    }
    $stampCode = (string)random_int(2000, 8999);
}
t_assert(bakery_upsert_code_user($db, [
    'email' => $stampEmail,
    'display_name' => 'Stamp Driver',
    'role' => 'driver',
    'code' => $stampCode,
    'driver_id' => 1,
]), 'revocation fixture user can be created');
bakery_logout();
auth_test_reset_session();
t_assert(bakery_login($db, $stampCode) === true, 'revocation fixture signs in');
$stampUser = bakery_current_user();
$stampUserId = (int)($stampUser['id'] ?? 0);
$oldStamp = (string)($_SESSION['auth_access_stamp'] ?? '');
t_assert($stampUserId > 0 && strpos($oldStamp, '1:') === 0, 'sign-in stores an active access stamp');
$stampToken = bakery_issue_driver_trusted_device($db, $stampUser);
$openSession = $_SESSION;
bakery_logout(false);
auth_test_reset_session();
t_assert(bakery_login($db, '9001') === true, 'administrator signs in to change staff');
unset($_SESSION['auth_access_stamp']);
t_assert(bakery_session_access_still_valid($db) === true, 'an open session adopts the current stamp when the role has not moved');
t_assert(isset($_SESSION['auth_access_stamp']), 'the adopted stamp is stored for the next request');
t_assert(bakery_users_set_active($db, $stampUserId, 0) === 'User deactivated.', 'Staff page deactivation helper runs');
bakery_end_staff_access($db, $stampUserId);
t_assert(bakery_session_access_still_valid($db) === true, 'deactivating someone else leaves the administrator signed in');
$_SESSION = $openSession;
t_assert(bakery_session_access_still_valid($db) === false, 'the deactivated staff session is refused');
$_SESSION = [];
$_COOKIE[BAKERY_DRIVER_TRUST_COOKIE] = $stampToken;
t_assert(bakery_restore_driver_trusted_device($db) === false, 'the deactivated trusted phone cannot sign in');
unset($_COOKIE[BAKERY_DRIVER_TRUST_COOKIE]);

t_assert(bakery_users_set_active($db, $stampUserId, 1) === 'User activated.', 'fixture is active again for the role-change case');
auth_test_reset_session();
t_assert(bakery_login($db, $stampCode) === true, 'reactivated staff can sign in with the code');
$roleSession = $_SESSION;
$roleStamp = (string)($_SESSION['auth_access_stamp'] ?? '');
$roleToken = bakery_issue_driver_trusted_device($db, bakery_current_user());
bakery_logout(false);
auth_test_reset_session();
bakery_login($db, '9001');
$roleSaved = bakery_users_change_role($db, $stampUserId, 'manager');
bakery_end_staff_access($db, $stampUserId);
t_assert(($roleSaved['new_role'] ?? '') !== '', 'role change saves');
t_assert(bakery_session_access_still_valid($db) === true, 'changing someone else does not end the administrator session');
$_SESSION = $roleSession;
t_assert(bakery_session_access_still_valid($db) === false, 'the old session must sign in again after a role change');
$_SESSION = [];
$_COOKIE[BAKERY_DRIVER_TRUST_COOKIE] = $roleToken;
t_assert(bakery_restore_driver_trusted_device($db) === false, 'the trusted phone from the old role cannot sign in');
unset($_COOKIE[BAKERY_DRIVER_TRUST_COOKIE]);
auth_test_reset_session();
t_assert(bakery_login($db, $stampCode) === true, 'the same code signs in again after the role change');
t_assert((bakery_current_user()['role_slug'] ?? '') === 'manager', 'the new sign-in has the new role');
t_assert((string)($_SESSION['auth_access_stamp'] ?? '') !== $roleStamp, 'the new sign-in carries a new access stamp');
$usersPage = (string)file_get_contents($root . '/users.php');
t_assert(strpos($usersPage, 'bakery_end_staff_access') !== false, 'the Staff page ends trusted-phone sign-ins when access changes');
t_assert(strpos($usersPage, 'bakery_staff_access_revoked') !== false, 'the Staff page checks deactivation and role change before ending access');
t_assert(strpos($usersPage, 'sign_out_everywhere') !== false, 'the Staff page offers Sign out everywhere');

echo "=== Session version ===\n";
$versionReady = function_exists('column_exists') && column_exists($db, 'users', 'session_version');
t_assert($versionReady, 'users.session_version is installed on bakerysf_test');
t_assert(in_array('137_user_session_version', include $root . '/includes/schema_git_ids.php', true), 'migration 137 is in the shipped id list');

auth_test_reset_session();
t_assert(bakery_login($db, $stampCode) === true, 'staff signs in before the deactivate and reactivate check');
$beforeCycleSession = $_SESSION;
$versionBefore = (int)$db->query('SELECT session_version FROM users WHERE id = ' . (int)$stampUserId)->fetchColumn();
bakery_logout(false);
auth_test_reset_session();
t_assert(bakery_login($db, '9001') === true, 'administrator signs in to deactivate and reactivate the staff member');
t_assert(bakery_users_set_active($db, $stampUserId, 0) === 'User deactivated.', 'deactivate runs before the reactivate check');
$versionDeactivated = (int)$db->query('SELECT session_version FROM users WHERE id = ' . (int)$stampUserId)->fetchColumn();
t_assert($versionDeactivated === $versionBefore + 1, 'deactivate raises the session version by 1');
auth_test_reset_session();
t_assert(bakery_login($db, $stampCode) === false, 'a deactivated code cannot sign in');
t_assert(bakery_users_set_active($db, $stampUserId, 1) === 'User activated.', 'reactivate restores the staff row');
$versionReactivated = (int)$db->query('SELECT session_version FROM users WHERE id = ' . (int)$stampUserId)->fetchColumn();
t_assert($versionReactivated === $versionDeactivated + 1, 'reactivate raises the session version by 1');
$_SESSION = $beforeCycleSession;
t_assert(bakery_session_access_still_valid($db) === false, 'an unused session from before deactivate and reactivate is refused');
auth_test_reset_session();
t_assert(bakery_login($db, $stampCode) === true, 'a new sign-in works after reactivate');
t_assert((int)($_SESSION['auth_session_version'] ?? 0) === $versionReactivated, 'the new sign-in stores the current session version');
$activeAgainSession = $_SESSION;
$versionWhileActive = (int)$db->query('SELECT session_version FROM users WHERE id = ' . (int)$stampUserId)->fetchColumn();
bakery_logout(false);
auth_test_reset_session();
t_assert(bakery_login($db, '9001') === true, 'administrator signs in to activate an already-active person');
t_assert(bakery_users_set_active($db, $stampUserId, 1) === 'User activated.', 'activating an already-active person still reports activated');
t_assert((int)$db->query('SELECT session_version FROM users WHERE id = ' . (int)$stampUserId)->fetchColumn() === $versionWhileActive, 'activating an already-active person does not raise the session version');
$_SESSION = $activeAgainSession;
t_assert(bakery_session_access_still_valid($db) === true, 'activating an already-active person keeps their session valid');

$otherAdminSession = null;
bakery_logout(false);
auth_test_reset_session();
t_assert(bakery_login($db, '9001') === true, 'administrator signs in for the sign-out-everywhere check');
$otherAdminSession = $_SESSION;
$adminVersionBefore = (int)$db->query("SELECT session_version FROM users WHERE login_code = '9001'")->fetchColumn();
$targetVersionBefore = (int)$db->query('SELECT session_version FROM users WHERE id = ' . (int)$stampUserId)->fetchColumn();
auth_test_reset_session();
t_assert(bakery_login($db, $stampCode) === true, 'the staff member signs in before Sign out everywhere');
$everywhereSession = $_SESSION;
bakery_logout(false);
auth_test_reset_session();
$_SESSION = $otherAdminSession;
$signOutMessage = bakery_users_sign_out_everywhere($db, $stampUserId);
t_assert($signOutMessage !== '', 'Sign out everywhere returns a message');
t_assert(bakery_session_access_still_valid($db) === true, 'Sign out everywhere leaves the administrator signed in');
t_assert((int)$db->query("SELECT session_version FROM users WHERE login_code = '9001'")->fetchColumn() === $adminVersionBefore, 'Sign out everywhere does not change another user version');
t_assert((int)$db->query('SELECT session_version FROM users WHERE id = ' . (int)$stampUserId)->fetchColumn() === $targetVersionBefore + 1, 'Sign out everywhere raises only that user version');
$_SESSION = $everywhereSession;
t_assert(bakery_session_access_still_valid($db) === false, 'Sign out everywhere ends the staff member session');
auth_test_reset_session();
t_assert(bakery_login($db, $stampCode) === true, 'the staff member can sign in again after Sign out everywhere');

$codeChangeSession = $_SESSION;
$oldCode = $stampCode;
$newCode = $stampCode;
$codeProbe = $db->prepare('SELECT 1 FROM users WHERE login_code = ? LIMIT 1');
for ($attempt = 0; $attempt < 20; $attempt++) {
    $candidate = (string)random_int(2000, 8999);
    $codeProbe->execute([$candidate]);
    if (!$codeProbe->fetchColumn() && $candidate !== $oldCode) {
        $newCode = $candidate;
        break;
    }
}
bakery_logout(false);
auth_test_reset_session();
t_assert(bakery_login($db, '9001') === true, 'administrator signs in to change the staff sign-in code');
$loaded = bakery_users_load($db, $stampUserId);
$savedCode = bakery_users_save($db, [
    'action' => 'update',
    'id' => $stampUserId,
    'display_name' => (string)$loaded['display_name'],
    'role_slug' => (string)$loaded['role_slug'],
    'login_code' => $newCode,
    'email' => (string)$loaded['email'],
    'driver_id' => (int)($loaded['driver_id'] ?? 0),
    'is_active' => '1',
]);
t_assert(($savedCode['id'] ?? 0) === $stampUserId, 'sign-in code change saves');
$_SESSION = $codeChangeSession;
t_assert(bakery_session_access_still_valid($db) === false, 'changing the sign-in code ends the old session');
auth_test_reset_session();
t_assert(bakery_login($db, $newCode) === true, 'the new sign-in code works');
$stampCode = $newCode;

auth_test_reset_session();
t_assert(bakery_login($db, $stampCode) === true, 'staff signs in before an upsert code change');
$upsertSession = $_SESSION;
$upsertVersionBefore = (int)$db->query('SELECT session_version FROM users WHERE id = ' . (int)$stampUserId)->fetchColumn();
$upsertCode = $stampCode;
$codeProbe = $db->prepare('SELECT 1 FROM users WHERE login_code = ? LIMIT 1');
for ($attempt = 0; $attempt < 20; $attempt++) {
    $candidate = (string)random_int(2000, 8999);
    $codeProbe->execute([$candidate]);
    if (!$codeProbe->fetchColumn() && $candidate !== $upsertCode) {
        $upsertCode = $candidate;
        break;
    }
}
$upsertRow = bakery_users_load($db, $stampUserId);
t_assert(bakery_upsert_code_user($db, [
    'email' => (string)$upsertRow['email'],
    'display_name' => (string)$upsertRow['display_name'],
    'role' => (string)$upsertRow['role_slug'],
    'code' => $upsertCode,
    'driver_id' => $upsertRow['driver_id'],
]), 'upsert can change an existing sign-in code');
t_assert((int)$db->query('SELECT session_version FROM users WHERE id = ' . (int)$stampUserId)->fetchColumn() === $upsertVersionBefore + 1, 'an upsert code change raises the session version by 1');
$_SESSION = $upsertSession;
t_assert(bakery_session_access_still_valid($db) === false, 'an upsert code change ends the old session');
auth_test_reset_session();
t_assert(bakery_login($db, $upsertCode) === true, 'the upserted sign-in code works');
$stampCode = $upsertCode;

auth_test_reset_session();
t_assert(bakery_login($db, $stampCode) === true, 'staff signs in for the adopt-version check');
unset($_SESSION['auth_session_version']);
t_assert(bakery_session_access_still_valid($db) === true, 'a session created before the version was stored keeps working');
t_assert(isset($_SESSION['auth_session_version']), 'the missing version is adopted once');
$adoptedVersion = (int)$_SESSION['auth_session_version'];
t_assert(bakery_session_access_still_valid($db) === true, 'the adopted session stays valid on the next request');
t_assert((int)$_SESSION['auth_session_version'] === $adoptedVersion, 'adoption does not keep rewriting the stored version');

$questions = static function (PDO $db): int {
    $row = $db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM);
    return (int)($row[1] ?? 0);
};
bakery_session_access_still_valid($db);
$beforeQuestions = $questions($db);
t_assert(bakery_session_access_still_valid($db) === true, 'the gate access check still accepts the current session');
$afterQuestions = $questions($db);
t_assert(($afterQuestions - $beforeQuestions) === 2, 'the gate access check still uses one SELECT, plus the status read');

$hadVersionColumn = true;
try {
    $db->exec('ALTER TABLE users DROP COLUMN session_version');
    bakery_forget_users_session_version_ready();
    $legacySession = $_SESSION;
    unset($legacySession['auth_session_version']);
    $_SESSION = $legacySession;
    t_assert(bakery_session_access_still_valid($db) === true, 'without the column the previous session check still accepts a matching stamp');
} finally {
    if ($hadVersionColumn && !column_exists($db, 'users', 'session_version')) {
        $db->exec('ALTER TABLE users ADD COLUMN session_version INT NOT NULL DEFAULT 1');
    }
    bakery_forget_users_session_version_ready();
}

require_once $root . '/includes/daily_status.php';
require_once $root . '/includes/sales_leads.php';
$managerRow = $db->query(
    "SELECT u.id, u.email, u.display_name, u.role_id, u.session_version, r.slug AS role_slug
     FROM users u JOIN roles r ON r.id = u.role_id
     WHERE r.slug = 'manager' AND u.is_active = 1
     ORDER BY u.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
t_assert(is_array($managerRow), 'a manager fixture exists for the JSON session checks');
$managerSession = [
    'user_id' => (int)$managerRow['id'],
    'user_email' => (string)$managerRow['email'],
    'user_display_name' => (string)$managerRow['display_name'],
    'user_role_slug' => 'manager',
    'user_driver_id' => null,
    'auth_login_at' => time(),
    'auth_last_activity' => time(),
    'auth_access_stamp' => bakery_session_access_stamp(1, (int)$managerRow['role_id']),
    'auth_session_version' => (int)$managerRow['session_version'],
];
$_SESSION = $managerSession;
t_assert(bakery_daily_status_auth_status([]) === 200, 'daily status accepts a current manager session');
t_assert(bakery_sales_leads_api_auth_status([]) === 200, 'sales leads JSON accepts a current manager session');
$_SESSION = $managerSession;
$_SESSION['auth_last_activity'] = time() - BAKERY_SESSION_IDLE_SECONDS - 10;
t_assert(bakery_daily_status_auth_status([]) === 401, 'daily status refuses a timed-out manager session');
$_SESSION = $managerSession;
$_SESSION['auth_last_activity'] = time() - BAKERY_SESSION_IDLE_SECONDS - 10;
t_assert(bakery_sales_leads_api_auth_status([]) === 401, 'sales leads JSON refuses a timed-out manager session');
$_SESSION = $managerSession;
$db->prepare('UPDATE users SET is_active = 0 WHERE id = ?')->execute([(int)$managerRow['id']]);
t_assert(bakery_daily_status_auth_status([]) === 401, 'daily status refuses a deactivated manager session');
$_SESSION = $managerSession;
t_assert(bakery_sales_leads_api_auth_status([]) === 401, 'sales leads JSON refuses a deactivated manager session');
$db->prepare('UPDATE users SET is_active = 1 WHERE id = ?')->execute([(int)$managerRow['id']]);

$goneEmail = 'gone.session.' . bin2hex(random_bytes(3)) . '@example.test';
$goneCode = '4829';
$codeProbe = $db->prepare('SELECT 1 FROM users WHERE login_code = ? LIMIT 1');
for ($attempt = 0; $attempt < 20; $attempt++) {
    $candidate = (string)random_int(2000, 8999);
    $codeProbe->execute([$candidate]);
    if (!$codeProbe->fetchColumn()) {
        $goneCode = $candidate;
        break;
    }
}
$goneRoleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'manager' LIMIT 1")->fetchColumn();
$db->prepare(
    'INSERT INTO users (email, password_hash, login_code, display_name, role_id, is_active)
     VALUES (?, ?, ?, ?, ?, 1)'
)->execute([$goneEmail, password_hash($goneCode, PASSWORD_DEFAULT), $goneCode, 'Gone Manager', $goneRoleId]);
$goneId = (int)$db->lastInsertId();
$goneVersion = 1;
if (function_exists('column_exists') && column_exists($db, 'users', 'session_version')) {
    $goneVersion = (int)$db->query('SELECT session_version FROM users WHERE id = ' . $goneId)->fetchColumn();
}
$goneSession = [
    'user_id' => $goneId,
    'user_email' => $goneEmail,
    'user_display_name' => 'Gone Manager',
    'user_role_slug' => 'manager',
    'auth_login_at' => time(),
    'auth_last_activity' => time(),
    'auth_access_stamp' => bakery_session_access_stamp(1, $goneRoleId),
    'auth_session_version' => $goneVersion,
];
$db->prepare('DELETE FROM users WHERE id = ?')->execute([$goneId]);
$_SESSION = $goneSession;
t_assert(bakery_daily_status_auth_status([]) === 401, 'daily status refuses a session whose staff row is gone');
$_SESSION = $goneSession;
t_assert(bakery_sales_leads_api_auth_status([]) === 401, 'sales leads JSON refuses a session whose staff row is gone');

foreach ([
    'scripts/probe_square_locations.php',
    'scripts/verify_local_env.php',
    'scripts/catalog_sweep.php',
    'scripts/diag_db_connect.php',
] as $cliScript) {
    $cliSrc = (string)file_get_contents($root . '/' . $cliScript);
    t_assert(strpos($cliSrc, "PHP_SAPI !== 'cli'") !== false, $cliScript . ' exits unless it is run from the command line');
}

echo "=== Overnight beacon throttle ===\n";
unset($_SESSION['bakery_self_heal_beacon_day']);
t_assert(bakery_self_heal_beacon_should_fire('2099-04-02') === true, 'the beacon is due the first time that operating day');
bakery_self_heal_beacon_mark_fired('2099-04-02');
t_assert(bakery_self_heal_beacon_should_fire('2099-04-02') === false, 'the beacon does not fire again the same operating day');
t_assert(bakery_self_heal_beacon_should_fire('2099-04-03') === true, 'the beacon can fire on the next operating day');
t_assert(bakery_self_heal_beacon_should_fire('') === false, 'an unknown operating day does not fire');
$headerSrc = (string)file_get_contents($root . '/includes/header.php');
t_assert(strpos($headerSrc, 'bakery_demand_self_heal_render_beacon') !== false, 'the staff header still prints the beacon');
t_assert(strpos($headerSrc, 'bakery_self_heal_beacon_should_fire') !== false, 'the staff header asks before printing the beacon');

echo "=== Request gate script lists ===\n";
require_once $root . '/includes/customer_portal.php';
require_once $root . '/includes/sf_baker.php';
$livePortalScripts = array_values(array_unique(array_merge(
    bakery_customer_portal_scripts(),
    bakery_sfb_portal_scripts()
)));
t_assert($livePortalScripts === bakery_request_gate_portal_scripts(), 'the cheap portal list matches the portal and SF Baker lists');
t_assert(bakery_request_gate_community_scripts() === bakery_sfb_community_scripts(), 'the cheap community list matches SF Baker');
t_assert(bakery_request_gate_needs_portal_libraries('starter.php') === true, 'starter is still recognized as a portal script');
t_assert(bakery_request_gate_needs_portal_libraries('login.php') === false, 'the public login page does not need the portal libraries');
t_assert(bakery_request_gate_needs_portal_libraries('index.php') === false, 'a staff page does not load the portal libraries');
t_assert(bakery_request_gate_needs_portal_libraries('customer_portal_new.php') === true, 'a new customer_portal page still loads the portal libraries');
t_assert(bakery_request_gate_needs_portal_libraries('customer_invoice.php') === true, 'the invoice page still loads the portal libraries');

echo "=== Driver preview exit ===\n";
$_SESSION = [
    'user_id' => 1,
    'user_role_slug' => 'administrator',
    'user_display_name' => 'Danny',
    'admin_craft_preview' => 'driver',
    'selected_driver_id' => 4,
    'selected_driver_name' => 'Juan',
];
$_GET = [];
t_assert(bakery_admin_craft_preview_enforce('driver.php') === true, 'the driver page keeps the driver view');
t_assert(bakery_admin_craft_preview() === 'driver', 'the driver view is still on');
t_assert(bakery_get_selected_driver_id() === 4, 'the selected driver stays on the driver page');
t_assert(bakery_admin_craft_preview_enforce('complete_delivery.php') === true, 'a driver save stays in the driver view');
t_assert(bakery_admin_craft_preview_enforce('auto_push_api.php') === true, 'the local sync control polling in the header does not end the driver view');
t_assert(bakery_admin_craft_preview() === 'driver', 'the driver view is still on after the header poll');
t_assert(bakery_admin_craft_preview_enforce('index.php') === false, 'opening another page does not keep the preview lock');
t_assert(bakery_admin_craft_preview() === '', 'the preview is cleared off the driver pages');
t_assert(bakery_get_selected_driver_id() === 0, 'Driving as is cleared off the driver pages');
$_SESSION['user_display_name'] = 'Danny';
$_SESSION['user_role_slug'] = 'administrator';
$_SESSION['admin_craft_preview'] = 'baker';
t_assert(bakery_admin_craft_preview_enforce('baker_day.php') === true, 'the baker day stays in the baker view');
t_assert(bakery_admin_craft_preview_enforce('users.php') === false, 'another page leaves the baker view without a redirect');
t_assert(bakery_admin_craft_preview() === '', 'the baker view is cleared off the baker pages');
t_assert(strpos($headerSrc, 'in_array($current_page, [\'driver\', \'driver_stops\'], true)') !== false, 'the header says Driving as only on driver pages');
t_assert(strpos($headerSrc, 'bakery_admin_leave_driver_view_label') !== false, 'the header offers Leave driver view');
$navSrc = (string)file_get_contents($root . '/includes/nav.php');
t_assert(strpos($navSrc, 'bakery_admin_leave_driver_view_label') !== false, 'the driver bar offers Leave driver view');
t_assert(strpos($navSrc, 'role.driving_as_nav') === false, 'the admin menu no longer keeps Driving as after the route');
$loginSrc = (string)file_get_contents($root . '/login.php');
t_assert(strpos($loginSrc, 'bakery_login_next_allowed_for_role') !== false && strpos($loginSrc, '$wantsDefaultHome ||') !== false, 'a focused role keeps a next= page it may open after login (F107)');

echo "=== Baker role ===\n";
bakery_logout();
auth_test_reset_session();
 t_assert(bakery_ensure_baker_user($db) === false, 'baker account is not auto-provisioned without local env credentials');
$_SESSION['user_id'] = 1;
$_SESSION['user_email'] = 'baker-regression@example.test';
$_SESSION['user_display_name'] = 'Baker Regression';
$_SESSION['user_role_slug'] = 'baker';
$bakerUser = bakery_current_user();
t_assert($bakerUser && $bakerUser['role_slug'] === 'baker', 'baker role remains representable after secure seeding change');
t_assert(bakery_user_has_permission($db, 'ops.manage'), 'baker has ops.manage');
t_assert(($bakerUser['role_slug'] ?? '') !== 'administrator', 'baker session is not administrator');

function auth_test_http_request($method, $url, $options = []) {
    $headers = $options['headers'] ?? [];
    if (!empty($options['cookie'])) {
        $headers[] = 'Cookie: ' . $options['cookie'];
    }
    if ($method === 'POST' && !empty($options['body'])) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $options['body'] ?? '',
            'follow_location' => 0,
            'timeout' => 5,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    return [
        'body' => $body === false ? '' : $body,
        'headers' => $http_response_header ?? [],
    ];
}

function auth_test_status_line($headers) {
    return is_array($headers) ? ($headers[0] ?? '') : '';
}

function auth_test_collect_cookies($headers, $existing = '') {
    $jar = [];
    if ($existing !== '') {
        foreach (explode(';', $existing) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $jar[] = $part;
            }
        }
    }
    foreach ($headers as $header) {
        if (stripos($header, 'Set-Cookie:') === 0) {
            $value = trim(substr($header, strlen('Set-Cookie:')));
            $pair = explode(';', $value)[0];
            $name = explode('=', $pair)[0];
            $jar = array_values(array_filter($jar, function ($item) use ($name) {
                return stripos($item, $name . '=') !== 0;
            }));
            $jar[] = $pair;
        }
    }
    return implode('; ', $jar);
}

function auth_test_extract_csrf($html) {
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $matches)) {
        return $matches[1];
    }
    if (preg_match('/name="csrf-token"\s+content="([^"]+)"/i', $html, $matches)) {
        return $matches[1];
    }
    return '';
}

echo "=== HTTP unauthenticated access ===\n";
$fixtureCustomerId = (int)$db->query('SELECT id FROM customers ORDER BY id LIMIT 1')->fetchColumn();
$fixtureOrderId = (int)$db->query("SELECT id FROM daily_orders WHERE order_date='2026-08-03' ORDER BY id LIMIT 1")->fetchColumn();
if ($fixtureOrderId <= 0 && $fixtureCustomerId > 0) {
    $db->prepare("
        INSERT INTO daily_orders (customer_id, order_date, status, total_amount)
        VALUES (?, '2026-08-03', 'pending', 42.50)
    ")->execute([$fixtureCustomerId]);
    $fixtureOrderId = (int)$db->lastInsertId();
}
$db->prepare("DELETE FROM daily_order_assignments WHERE delivery_date='2026-08-03'")->execute();
if ($fixtureOrderId > 0) {
    $db->prepare("
        INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, scheduled_delivery_time, delivery_status)
        VALUES (?, 1, '2026-08-03', 1, '08:00:00', 'pending')
    ")->execute([$fixtureOrderId]);
}
t_assert($fixtureOrderId > 0, 'HTTP fixture daily order exists for driver contract checks');

$serverProc = null;
$serverStarted = false;
try {
    $serverProc = proc_open(
        '"' . PHP_BINARY . '" -S 127.0.0.1:8091 -t ' . escapeshellarg($root),
        [
            0 => ['pipe', 'r'],
            1 => ['file', sys_get_temp_dir() . '/bakery-auth-server-out.log', 'w'],
            2 => ['file', sys_get_temp_dir() . '/bakery-auth-server-err.log', 'w'],
        ],
        $pipes,
        $root
    );
    if (is_resource($serverProc)) {
        $serverStarted = true;
        usleep(400000);
        $ctx = stream_context_create(['http' => ['follow_location' => 0, 'timeout' => 3]]);
        $headers = @get_headers('http://127.0.0.1:8091/index.php', true, $ctx);
        $statusLine = is_array($headers) ? ($headers[0] ?? '') : '';
        t_assert(
            strpos($statusLine, '302') !== false || strpos($statusLine, '301') !== false,
            'unauthenticated index.php redirects'
        );
        $loc = '';
        if (is_array($headers)) {
            $loc = is_array($headers['Location'] ?? null)
                ? ($headers['Location'][0] ?? '')
                : ($headers['Location'] ?? '');
        }
        t_assert(strpos($loc, 'login.php') !== false, 'redirect target is login.php');

        $loginHeaders = @get_headers('http://127.0.0.1:8091/login.php', true, $ctx);
        $loginStatus = is_array($loginHeaders) ? ($loginHeaders[0] ?? '') : '';
        t_assert(strpos($loginStatus, '200') !== false, 'login.php is reachable without auth');

        echo "=== get_driver_orders.php HTTP auth + CSRF ===\n";
        $unauthPost = auth_test_http_request(
            'POST',
            'http://127.0.0.1:8091/get_driver_orders.php',
            ['body' => 'driver_id=1&date=2026-08-03']
        );
        t_assert(strpos(auth_test_status_line($unauthPost['headers']), '401') !== false, 'unauthenticated POST get_driver_orders returns 401');
        $unauthJson = json_decode($unauthPost['body'], true);
        t_assert(is_array($unauthJson) && ($unauthJson['success'] ?? null) === false, 'unauthenticated POST returns JSON success=false');

        $loginPage = auth_test_http_request('GET', 'http://127.0.0.1:8091/login.php');
        $cookieJar = auth_test_collect_cookies($loginPage['headers']);
        $loginCsrf = auth_test_extract_csrf($loginPage['body']);
        t_assert($loginCsrf !== '', 'login page exposes csrf token');

        $loginPost = auth_test_http_request(
            'POST',
            'http://127.0.0.1:8091/login.php',
            [
                'cookie' => $cookieJar,
                'body' => http_build_query([
                    'csrf_token' => $loginCsrf,
                    'code' => '9003',
                    'next' => '/bakery/driver_list.php',
                ]),
            ]
        );
        $cookieJar = auth_test_collect_cookies($loginPost['headers'], $cookieJar);
        t_assert(strpos(auth_test_status_line($loginPost['headers']), '302') !== false, 'driver login succeeds');
        t_assert(strpos($cookieJar, BAKERY_DRIVER_TRUST_COOKIE . '=') !== false, 'driver login sets a durable trusted-phone cookie');

        $sessionOnlyJar = implode('; ', array_values(array_filter(explode('; ', $cookieJar), function ($pair) {
            return stripos($pair, session_name() . '=') === 0;
        })));
        $existingSessionPage = auth_test_http_request(
            'GET',
            'http://127.0.0.1:8091/driver.php?driver_id=1&date=2026-08-03',
            ['cookie' => $sessionOnlyJar]
        );
        $existingSessionJar = auth_test_collect_cookies($existingSessionPage['headers'], $sessionOnlyJar);
        t_assert(
            strpos($existingSessionJar, BAKERY_DRIVER_TRUST_COOKIE . '=') !== false,
            'already-signed-in driver phone auto-enrolls without another code login'
        );

        $trustedOnlyJar = implode('; ', array_values(array_filter(explode('; ', $cookieJar), function ($pair) {
            return stripos($pair, BAKERY_DRIVER_TRUST_COOKIE . '=') === 0;
        })));
        $trustedRestorePage = auth_test_http_request(
            'GET',
            'http://127.0.0.1:8091/driver.php?driver_id=1&date=2026-08-03',
            ['cookie' => $trustedOnlyJar]
        );
        t_assert(strpos(auth_test_status_line($trustedRestorePage['headers']), '200') !== false, 'trusted phone opens My Route after PHP session loss');
        t_assert(auth_test_extract_csrf($trustedRestorePage['body']) !== '', 'trusted-phone restore creates an authenticated CSRF session');

        $noCsrfPost = auth_test_http_request(
            'POST',
            'http://127.0.0.1:8091/get_driver_orders.php',
            [
                'cookie' => $cookieJar,
                'body' => 'driver_id=1&date=2026-08-03',
            ]
        );
        t_assert(strpos(auth_test_status_line($noCsrfPost['headers']), '403') !== false, 'authenticated POST without CSRF returns 403');

        $driverWorkspacePage = auth_test_http_request(
            'GET',
            'http://127.0.0.1:8091/driver.php?driver_id=1&date=2026-08-03',
            ['cookie' => $cookieJar]
        );
        $csrf = auth_test_extract_csrf($driverWorkspacePage['body']);
        t_assert($csrf !== '', 'driver workspace exposes csrf token when logged in');

        $driverPing = auth_test_http_request(
            'GET',
            'http://127.0.0.1:8091/driver_session_ping.php',
            ['cookie' => $cookieJar]
        );
        $driverPingPayload = json_decode($driverPing['body'], true);
        t_assert(strpos(auth_test_status_line($driverPing['headers']), '200') !== false, 'driver session ping returns 200');
        t_assert(is_array($driverPingPayload) && ($driverPingPayload['success'] ?? null) === true, 'driver session ping confirms authenticated route');
        t_assert(
            is_array($driverPingPayload) && !empty($driverPingPayload['csrf_token']),
            'driver session ping returns a fresh CSRF token'
        );
        t_assert(
            is_array($driverPingPayload) && hash_equals($csrf, (string)($driverPingPayload['csrf_token'] ?? '')),
            'driver session ping CSRF matches the authenticated route session'
        );

        $authedPost = auth_test_http_request(
            'POST',
            'http://127.0.0.1:8091/get_driver_orders.php',
            [
                'cookie' => $cookieJar,
                'body' => http_build_query([
                    'driver_id' => 1,
                    'date' => '2099-01-01',
                    'csrf_token' => $csrf,
                ]),
            ]
        );
        t_assert(strpos(auth_test_status_line($authedPost['headers']), '200') !== false, 'authenticated POST with CSRF returns 200');
        $payload = json_decode($authedPost['body'], true);
        t_assert(is_array($payload) && ($payload['success'] ?? null) === true, 'authenticated POST returns success=true');
        t_assert(isset($payload['orders']) && is_array($payload['orders']), 'response includes orders array');
        t_assert(count($payload['orders']) === 0, 'empty assignments return orders=[] with success=true');

        $contractFields = [
            'daily_order_id',
            'customer_name',
            'customer_address',
            'zone',
            'route_order',
            'scheduled_delivery_time',
            'total_amount',
        ];
        $assignedPost = auth_test_http_request(
            'POST',
            'http://127.0.0.1:8091/get_driver_orders.php',
            [
                'cookie' => $cookieJar,
                'body' => http_build_query([
                    'driver_id' => 1,
                    'date' => '2026-08-03',
                    'csrf_token' => $csrf,
                ]),
            ]
        );
        $assignedPayload = json_decode($assignedPost['body'], true);
        t_assert(is_array($assignedPayload) && ($assignedPayload['success'] ?? null) === true, 'assigned date returns success=true');
        t_assert(!empty($assignedPayload['orders']), 'assigned date returns at least one order');
        if (!empty($assignedPayload['orders'])) {
            $first = $assignedPayload['orders'][0];
            foreach ($contractFields as $field) {
                t_assert(array_key_exists($field, $first), "order object includes contract field $field");
            }
            $extraFields = array_diff(array_keys($first), $contractFields);
            t_assert(count($extraFields) === 0, 'order object does not invent extra JSON fields');
        }
    } else {
        t_assert(false, 'could not start PHP built-in server for HTTP checks');
    }
} finally {
    // Windows: proc_terminate alone can leave php -S listening and block later suites.
    if ($serverStarted && is_resource($serverProc)) {
        $status = @proc_get_status($serverProc);
        if (is_array($status) && !empty($status['pid'])) {
            if (stripos(PHP_OS, 'WIN') === 0) {
                @exec('taskkill /F /T /PID ' . (int)$status['pid'] . ' 2>NUL');
            } else {
                @posix_kill((int)$status['pid'], 15);
            }
        }
        @proc_terminate($serverProc);
        @proc_close($serverProc);
    }
}

ob_end_flush();
echo "\nPassed: $pass  Failed: $fail\n";
exit($fail > 0 ? 1 : 0);
