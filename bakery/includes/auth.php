<?php
/**
 * Authentication, authorization, and CSRF (Checkpoint 0D).
 *
 * Roles: administrator, manager, driver, driver_assistant, baker, cashier, sales (extensible via permissions tables).
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/login_audit.php';
require_once __DIR__ . '/navigation_catalog.php';
require_once __DIR__ . '/admin_workspace_mode.php';

// Bakery work often spans invoicing, dispatch, and a later photo at the next stop.
// Keep a signed-in session through that operational window instead of making a
// driver or manager re-enter a code mid-route. The lower-level PHP session store
// is kept for the same duration in config.php.
define('BAKERY_SESSION_IDLE_SECONDS', 30 * 24 * 60 * 60); // 30 days idle
define('BAKERY_SESSION_ABSOLUTE_SECONDS', 90 * 24 * 60 * 60); // 90 days maximum
define('BAKERY_DRIVER_SESSION_IDLE_SECONDS', 60 * 24 * 60 * 60); // 60 days idle
define('BAKERY_DRIVER_SESSION_ABSOLUTE_SECONDS', 180 * 24 * 60 * 60); // 180 days maximum
// A delivery shift is about 12 hours. Idle time slides forward on each request
// so a driver is not signed out between stops. Logout still ends the session.
define('BAKERY_DRIVER_SHIFT_SECONDS', 12 * 60 * 60);
define('BAKERY_DRIVER_TRUST_COOKIE', 'bakery_driver_trusted_device');
define('BAKERY_DRIVER_TRUST_SECONDS', 400 * 24 * 60 * 60); // Browser-supported rolling maximum

/** Fixed baker auto-login credentials (used by baker.php). */
define('BAKERY_BAKER_EMAIL', trim((string)($_ENV['BAKERY_BAKER_EMAIL'] ?? getenv('BAKERY_BAKER_EMAIL') ?: '')));
define('BAKERY_BAKER_CODE', bakery_normalize_login_code($_ENV['BAKERY_BAKER_CODE'] ?? getenv('BAKERY_BAKER_CODE') ?: ''));
define('BAKERY_BAKER_DISPLAY_NAME', trim((string)($_ENV['BAKERY_BAKER_DISPLAY_NAME'] ?? getenv('BAKERY_BAKER_DISPLAY_NAME') ?: 'Baker')));
define('BAKERY_NIKO_EMAIL', trim((string)($_ENV['BAKERY_NIKO_EMAIL'] ?? getenv('BAKERY_NIKO_EMAIL') ?: '')));
define('BAKERY_NIKO_CODE', bakery_normalize_login_code($_ENV['BAKERY_NIKO_CODE'] ?? getenv('BAKERY_NIKO_CODE') ?: ''));
define('BAKERY_NIKO_DISPLAY_NAME', trim((string)($_ENV['BAKERY_NIKO_DISPLAY_NAME'] ?? getenv('BAKERY_NIKO_DISPLAY_NAME') ?: 'Baker')));
define('BAKERY_ADMIN_EMAIL', trim((string)($_ENV['BAKERY_ADMIN_EMAIL'] ?? getenv('BAKERY_ADMIN_EMAIL') ?: '')));
define('BAKERY_ADMIN_CODE', bakery_normalize_login_code($_ENV['BAKERY_ADMIN_CODE'] ?? getenv('BAKERY_ADMIN_CODE') ?: ''));
define('BAKERY_ADMIN_DISPLAY_NAME', trim((string)($_ENV['BAKERY_ADMIN_DISPLAY_NAME'] ?? getenv('BAKERY_ADMIN_DISPLAY_NAME') ?: 'Administrator')));

/**
 * Scripts reachable without login.
 */
function bakery_public_scripts() {
    return [
        'login.php',
        'logout.php',
        'guias.php',
        'health_local.php',
        'customer_login.php',
        'sfb_join.php',
        'starter.php',
        'customer_qr_login.php',
        'customer_portal_login.php',
        'customer_portal_logout.php',
        'login_audit_api.php',
        'client_error_api.php',
        // Token-gated store-verify / route-review: survey.php checks the token
        // before calling bakery_require_role. No token still requires login.
        'survey.php',
        // Sender-signed webhooks: no staff session exists; each endpoint
        // validates its own provider signature before touching anything.
        'square_webhook.php',
        'twilio_webhook.php',
    ];
}

/**
 * Diagnostics / dangerous tools — administrator only after login.
 */
function bakery_diagnostic_scripts() {
    return [
        'test.php',
        'test_php.php',
        'test_simple.php',
        'test_table.php',
        'test_display.php',
        'test_ajax.php',
        'test_ajax_json.php',
        'test_ajax_photos.php',
        'test_photo_display.php',
        'test_db.php',
        'test_driver_assignment.php',
        'test_bread_distribution_performance.php',
        'test_order_details.php',
        'test_oauth_email.php',
        'db_test.php',
        'debug.php',
        'simple-debug.php',
        'debug_order_details.php',
        'debug_driver_assignment.php',
        'debug_driver_interface.php',
        'debug_invoice.php',
        'debug_photo_upload.php',
        'table_debug.php',
        'check_photo_db.php',
        'find_photo_ids.php',
        'run_sql_setup.php',
        'setup_directories.php',
        'oauth_setup.php',
        'oauth_callback.php',
        'simple_performance_test.php',
        'test_email.php',
    ];
}

/**
 * Driver-only pages (managers/admins also allowed).
 * Source of truth: navigation catalog ∪ script registry.
 */
function bakery_driver_scripts() {
    return bakery_navigation_scripts_for_role('driver');
}

/**
 * Cashier-only pages (managers/admins also allowed).
 * Source of truth: navigation catalog ∪ script registry.
 */
function bakery_cashier_scripts() {
    return bakery_navigation_scripts_for_role('cashier');
}

/** Roles that work a driver route (the assistant works their paired driver's route). */
function bakery_driver_route_roles(): array {
    return ['driver', 'driver_assistant'];
}

function bakery_is_driver_route_role($role): bool {
    return in_array((string)$role, bakery_driver_route_roles(), true);
}

/**
 * Staff types that User Management may assign. The cashier role exists in
 * `roles` after migration 074; omitting it here makes the profile form show
 * Cashier from the database then reject Save with "Invalid user type."
 */
function bakery_assignable_role_labels(): array {
    return [
        'administrator' => 'Administrator',
        'manager' => 'Manager',
        'baker' => 'Baker',
        'cashier' => 'Cashier',
        'driver' => 'Driver',
        'driver_assistant' => 'Driver Assistant',
        'sales' => 'Sales',
    ];
}

/**
 * Staff who may use the sales workspace (leads, zone CSV, customer reads).
 * The navigation catalog still decides which scripts each role may open.
 * The sales leads API token path does not use this list.
 *
 * @return list<string>
 */
function bakery_sales_workspace_roles(): array {
    return ['administrator', 'manager', 'sales'];
}

function bakery_user_is_sales(): bool {
    $user = bakery_current_user();
    return is_array($user) && (string)($user['role_slug'] ?? '') === 'sales';
}

/**
 * Scripts a sales user may open. Source of truth is the navigation catalog.
 *
 * @return list<string>
 */
function bakery_sales_page_scripts(): array {
    require_once __DIR__ . '/navigation_catalog.php';
    return bakery_navigation_scripts_for_role('sales');
}

/**
 * Roles that may POST demand_self_heal.php. Sales stays off the page list.
 * The endpoint has no other action.
 *
 * @return list<string>
 */
function bakery_demand_self_heal_roles(): array {
    return ['administrator', 'manager', 'driver', 'driver_assistant', 'sales'];
}

/**
 * The overnight beacon may POST once per PHP session per operating day.
 * The header still prints it; this only stops a repeat on the next page.
 */
function bakery_self_heal_beacon_should_fire(string $sellDay): bool
{
    if ($sellDay === '') {
        return false;
    }
    return (string)($_SESSION['bakery_self_heal_beacon_day'] ?? '') !== $sellDay;
}

function bakery_self_heal_beacon_mark_fired(string $sellDay): void
{
    if ($sellDay !== '') {
        $_SESSION['bakery_self_heal_beacon_day'] = $sellDay;
    }
}

/**
 * Landing page after login for each staff role.
 * Administrators keep the requested URL (usually the ops dashboard).
 */
function bakery_baker_classic_nav_file(): string
{
    return dirname(__DIR__) . '/storage/baker_nav_classic';
}

/** True when bakers should use the stored Mix / Bake / Pack screens. */
function bakery_baker_classic_nav(): bool
{
    return is_file(bakery_baker_classic_nav_file());
}

function bakery_baker_classic_nav_set(bool $enabled): void
{
    $path = bakery_baker_classic_nav_file();
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not store the baker view choice.');
    }
    if ($enabled) {
        file_put_contents($path, "classic\n");
        return;
    }
    if (is_file($path)) {
        unlink($path);
    }
}

function bakery_baker_redirect_to_day(string $stage): void
{
    $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        return;
    }
    if ($user === null || (string)($user['role_slug'] ?? '') !== 'baker' || bakery_baker_classic_nav()) {
        return;
    }
    if (!in_array($stage, ['mix', 'shape', 'pack'], true)) {
        $stage = 'mix';
    }
    if (!function_exists('bakery_baker_home_delivery_date')) {
        require_once __DIR__ . '/kitchen_segments.php';
    }
    $date = bakery_staff_selected_date($_GET['date'] ?? null, bakery_baker_home_delivery_date());
    $base = defined('BASE_URL') ? BASE_URL : '/';
    header('Location: ' . $base . 'baker_day.php?' . http_build_query([
        'date' => $date,
        'stage' => $stage,
    ]));
    exit;
}

function bakery_role_home(string $role): string {
    if (bakery_is_driver_route_role($role)) {
        return 'driver.php';
    }
    switch ($role) {
        case 'baker':
            $date = urlencode(date('Y-m-d', strtotime('+1 day')));
            if (bakery_baker_classic_nav()) {
                return 'production.php?date=' . $date;
            }
            return 'baker_day.php?date=' . $date;
        case 'manager':
            return 'manager.php';
        case 'cashier':
            return 'time_clock.php';
        case 'sales':
            return 'sales_home.php';
        default:
            return 'index.php';
    }
}

function bakery_role_uses_dedicated_home(string $role): bool {
    return bakery_role_home($role) !== 'index.php';
}

/**
 * Roles that are 403 on index.php unless redirected first.
 * Drivers are allowed on index and redirected by the page itself.
 * Any other focused role that index.php refuses (bakers) goes to its own
 * home, so the site root or an old bookmark never shows a dead end.
 */
function bakery_ops_index_bypass_home(string $role): ?string {
    if ($role === 'cashier' || $role === 'sales') {
        return bakery_role_home($role);
    }
    if ($role !== '' && bakery_role_uses_dedicated_home($role)
        && !in_array($role, bakery_navigation_roles_for_script('index.php'), true)) {
        return bakery_role_home($role);
    }
    return null;
}

/**
 * Baker pages (managers/admins also allowed). Bakers receive only the
 * day-of production schedule, Mix Today, and the packing checklist; weekly
 * planning and inventory remain management workflows.
 * Source of truth: navigation catalog ∪ script registry.
 */
function bakery_baker_scripts() {
    return bakery_navigation_scripts_for_role('baker');
}

/**
 * Normalize a 4-digit login code. Returns '' when invalid.
 */
function bakery_normalize_login_code($code) {
    $digits = preg_replace('/\D/', '', (string)$code);
    if ($digits === null || !preg_match('/^\d{4}$/', $digits)) {
        return '';
    }
    return $digits;
}

/** Durable IP-based throttle backed by the login audit table. */
function bakery_login_attempt_allowed(PDO $db, string $authType): bool
{
    if (!function_exists('bakery_login_failure_pressure')) {
        return false;
    }
    return !bakery_login_failure_pressure($db, $authType)['locked'];
}

/**
 * Ensure users.login_code exists (idempotent).
 */
function bakery_ensure_login_code_column(PDO $db) {
    static $done = false;
    if ($done || !table_exists($db, 'users')) {
        return;
    }
    $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'login_code'");
    if (!$stmt || !$stmt->fetch()) {
        $db->exec('ALTER TABLE users ADD COLUMN login_code CHAR(4) NULL AFTER password_hash');
        try {
            $db->exec('ALTER TABLE users ADD UNIQUE KEY uq_users_login_code (login_code)');
        } catch (Throwable $e) {
            // Unique key may already exist under another name.
        }
    }
    $done = true;
}

/**
 * Find or create a drivers row by exact name.
 */
function bakery_ensure_driver_named(PDO $db, $name) {
    $name = trim((string)$name);
    if ($name === '') {
        return null;
    }
    $stmt = $db->prepare('SELECT id FROM drivers WHERE name = ? LIMIT 1');
    $stmt->execute([$name]);
    $id = $stmt->fetchColumn();
    if ($id) {
        return (int)$id;
    }
    $ins = $db->prepare('INSERT INTO drivers (name) VALUES (?)');
    $ins->execute([$name]);
    return (int)$db->lastInsertId();
}

/**
 * Create or update a login user identified by email (idempotent).
 */
function bakery_upsert_code_user(PDO $db, array $user) {
    bakery_ensure_login_code_column($db);

    $email = strtolower(trim((string)($user['email'] ?? '')));
    $name = trim((string)($user['display_name'] ?? ''));
    $roleSlug = trim((string)($user['role'] ?? ''));
    $code = bakery_normalize_login_code($user['code'] ?? '');
    $driverId = array_key_exists('driver_id', $user) ? $user['driver_id'] : null;
    if ($driverId !== null) {
        $driverId = (int)$driverId;
        if ($driverId <= 0) {
            $driverId = null;
        }
    }

    if ($email === '' || $name === '' || $roleSlug === '' || $code === '') {
        return false;
    }

    $roleStmt = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
    $roleStmt->execute([$roleSlug]);
    $roleId = $roleStmt->fetchColumn();
    if (!$roleId) {
        return false;
    }

    // Codes must be unique across active users (other than this email).
    $clash = $db->prepare(
        'SELECT id FROM users WHERE login_code = ? AND LOWER(email) <> LOWER(?) LIMIT 1'
    );
    $clash->execute([$code, $email]);
    if ($clash->fetchColumn()) {
        return false;
    }

    $hash = password_hash($code, PASSWORD_DEFAULT);
    if (function_exists('bakery_ensure_actor_identity_schema')) {
        bakery_ensure_actor_identity_schema($db);
    }
    $beforeStmt = $db->prepare(
        'SELECT id, is_active, role_id, login_code FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1'
    );
    $beforeStmt->execute([$email]);
    $beforeRow = $beforeStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $markBot = function_exists('column_exists') && column_exists($db, 'users', 'is_bot')
        && (array_key_exists('is_bot', $user) || in_array($name, bakery_known_bot_display_names(), true));
    if ($markBot) {
        $isBot = (!empty($user['is_bot']) || in_array($name, bakery_known_bot_display_names(), true)) ? 1 : 0;
        $stmt = $db->prepare(
            "INSERT INTO users (email, password_hash, login_code, display_name, role_id, driver_id, is_active, is_bot)
             VALUES (?, ?, ?, ?, ?, ?, 1, ?)
             ON DUPLICATE KEY UPDATE
               password_hash = VALUES(password_hash),
               login_code = VALUES(login_code),
               display_name = VALUES(display_name),
               role_id = VALUES(role_id),
               driver_id = VALUES(driver_id),
               is_active = 1,
               is_bot = VALUES(is_bot)"
        );
        $stmt->execute([$email, $hash, $code, $name, (int)$roleId, $driverId, $isBot]);
    } else {
        $stmt = $db->prepare(
            "INSERT INTO users (email, password_hash, login_code, display_name, role_id, driver_id, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE
               password_hash = VALUES(password_hash),
               login_code = VALUES(login_code),
               display_name = VALUES(display_name),
               role_id = VALUES(role_id),
               driver_id = VALUES(driver_id),
               is_active = 1"
        );
        $stmt->execute([$email, $hash, $code, $name, (int)$roleId, $driverId]);
    }
    if (is_array($beforeRow)) {
        $accessChanged = (int)$beforeRow['is_active'] !== 1
            || (int)$beforeRow['role_id'] !== (int)$roleId
            || (string)$beforeRow['login_code'] !== $code;
        if ($accessChanged) {
            $userId = (int)$beforeRow['id'];
            if (function_exists('bakery_bump_user_session_version')) {
                bakery_bump_user_session_version($db, $userId);
            }
            if (function_exists('bakery_end_staff_access')) {
                bakery_end_staff_access($db, $userId);
            }
        }
    }
    return true;
}

/**
 * Ensure baker role and Juan Carlos baker user exist (idempotent).
 */
function bakery_ensure_baker_user(PDO $db) {
    if (!IS_LOCAL || BAKERY_BAKER_EMAIL === '' || BAKERY_BAKER_CODE === '') {
        return false;
    }
    $db->exec(
        "INSERT INTO roles (slug, name, description) VALUES
         ('baker', 'Baker', 'Production and pack list only')
         ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description)"
    );

    $permStmt = $db->prepare('SELECT id FROM permissions WHERE slug = ? LIMIT 1');
    $permStmt->execute(['ops.manage']);
    $permId = $permStmt->fetchColumn();
    if ($permId) {
        $roleStmt = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
        $roleStmt->execute(['baker']);
        $roleId = $roleStmt->fetchColumn();
        if ($roleId) {
            $link = $db->prepare(
                'INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE role_id = role_id'
            );
            $link->execute([(int)$roleId, (int)$permId]);
        }
    }

    // Migrate legacy baker email key if present.
    bakery_ensure_login_code_column($db);
    $legacy = $db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $legacy->execute(['baker']);
    $legacyId = $legacy->fetchColumn();
    if ($legacyId) {
        $taken = $db->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
        $taken->execute([BAKERY_BAKER_EMAIL, (int)$legacyId]);
        if (!$taken->fetchColumn()) {
            $upd = $db->prepare('UPDATE users SET email = ? WHERE id = ?');
            $upd->execute([BAKERY_BAKER_EMAIL, (int)$legacyId]);
        }
    }

    $ok = bakery_upsert_code_user($db, [
        'email' => BAKERY_BAKER_EMAIL,
        'display_name' => BAKERY_BAKER_DISPLAY_NAME,
        'role' => 'baker',
        'code' => BAKERY_BAKER_CODE,
        'driver_id' => null,
    ]);
    bakery_ensure_niko_user($db);
    bakery_ensure_baker_product_assignments($db);
    return $ok;
}

function bakery_ensure_niko_user(PDO $db) {
    if (!IS_LOCAL || BAKERY_NIKO_EMAIL === '' || BAKERY_NIKO_CODE === '') {
        return false;
    }
    return bakery_upsert_code_user($db, [
        'email' => BAKERY_NIKO_EMAIL,
        'display_name' => BAKERY_NIKO_DISPLAY_NAME,
        'role' => 'baker',
        'code' => BAKERY_NIKO_CODE,
        'driver_id' => null,
    ]);
}

/** Keep baker visibility assignments aligned with the named product lines. */
function bakery_ensure_baker_product_assignments(PDO $db) {
    if (!table_exists($db, 'baker_product_lines') || !table_exists($db, 'product_lines')) {
        return;
    }
    $stmt = $db->prepare(
        "INSERT IGNORE INTO baker_product_lines (baker_user_id, product_line_id)
         SELECT u.id, pl.id
         FROM users u CROSS JOIN product_lines pl
         WHERE LOWER(u.email) = ? AND pl.name IN (?, ?)"
    );
    $stmt->execute([BAKERY_BAKER_EMAIL, 'Sour Flour', 'Traditional']);
    $stmt = $db->prepare(
        "INSERT IGNORE INTO baker_product_lines (baker_user_id, product_line_id)
         SELECT u.id, pl.id
         FROM users u CROSS JOIN product_lines pl
         WHERE LOWER(u.email) = ? AND pl.name = ?"
    );
    $stmt->execute([BAKERY_NIKO_EMAIL, 'Pan Dulce']);
}

/** Return assigned product IDs for the signed-in baker; null means not a baker/not migrated. */
function bakery_baker_product_ids(PDO $db) {
    $user = bakery_current_user();
    if (!$user || ($user['role_slug'] ?? '') !== 'baker' || !table_exists($db, 'baker_product_lines')) {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT DISTINCT p.id
         FROM products p
         JOIN dough_types dt ON dt.id = p.dough_type_id
         JOIN baker_product_lines bpl ON bpl.product_line_id = dt.product_line_id
         WHERE bpl.baker_user_id = ?'
    );
    $stmt->execute([(int)$user['id']]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Ensure cashier role exists and has catalog permissions.
 * Idempotent — safe on every environment after the cashier role migration.
 */
function bakery_ensure_cashier_role(PDO $db) {
    $db->exec(
        "INSERT INTO roles (slug, name, description) VALUES
         ('cashier', 'Cashier', 'Shop photos, catalog photos, and add product')
         ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description)"
    );

    $permStmt = $db->prepare('SELECT id FROM permissions WHERE slug = ? LIMIT 1');
    $permStmt->execute(['ops.manage']);
    $permId = $permStmt->fetchColumn();
    if ($permId) {
        $roleStmt = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
        $roleStmt->execute(['cashier']);
        $roleId = $roleStmt->fetchColumn();
        if ($roleId) {
            $link = $db->prepare(
                'INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE role_id = role_id'
            );
            $link->execute([(int)$roleId, (int)$permId]);
        }
    }
    return true;
}

/**
 * Ensure Sarita cashier login (code 8989) exists.
 */
function bakery_ensure_sarita_cashier(PDO $db) {
    if (!table_exists($db, 'users') || !table_exists($db, 'roles')) {
        return false;
    }
    bakery_ensure_login_code_column($db);
    bakery_ensure_cashier_role($db);
    return bakery_upsert_code_user($db, [
        'email' => 'sarita@sourflour.local',
        'display_name' => 'Sarita',
        'role' => 'cashier',
        'code' => '8989',
        'driver_id' => null,
    ]);
}

/**
 * Ensure primary staff code logins (admin, baker, drivers, cashier).
 */
function bakery_ensure_staff_code_users(PDO $db) {
    if (!IS_LOCAL) {
        return false;
    }
    bakery_ensure_login_code_column($db);
    bakery_ensure_baker_user($db);
    bakery_ensure_sarita_cashier($db);

    if (BAKERY_ADMIN_EMAIL !== '' && BAKERY_ADMIN_CODE !== '') {
        bakery_upsert_code_user($db, [
            'email' => BAKERY_ADMIN_EMAIL,
            'display_name' => BAKERY_ADMIN_DISPLAY_NAME,
            'role' => 'administrator',
            'code' => BAKERY_ADMIN_CODE,
            'driver_id' => null,
        ]);
    }

    return true;
}

function bakery_current_user() {
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    return [
        'id' => (int)$_SESSION['user_id'],
        'email' => $_SESSION['user_email'] ?? '',
        'display_name' => $_SESSION['user_display_name'] ?? '',
        'role_slug' => $_SESSION['user_role_slug'] ?? '',
        'driver_id' => isset($_SESSION['user_driver_id']) ? (int)$_SESSION['user_driver_id'] : null,
    ];
}

/**
 * Resolve the route identity a route worker may use on one operating date.
 * A Driver Assistant follows a dated pairing when present, otherwise their
 * default linked driver. The route itself stays owned by that driver record.
 */
function bakery_route_worker_driver_id(PDO $db, ?array $user, string $date): int {
    if (!$user || !bakery_is_driver_route_role($user['role_slug'] ?? '')) {
        return 0;
    }

    $defaultDriverId = (int)($user['driver_id'] ?? 0);
    if (($user['role_slug'] ?? '') !== 'driver_assistant' || $defaultDriverId <= 0) {
        return $defaultDriverId;
    }

    $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$dateObject || $dateObject->format('Y-m-d') !== $date
        || !function_exists('table_exists') || !table_exists($db, 'driver_assistant_assignments')) {
        return $defaultDriverId;
    }

    $stmt = $db->prepare(
        'SELECT driver_id FROM driver_assistant_assignments
         WHERE assistant_user_id = ? AND delivery_date = ? LIMIT 1'
    );
    $stmt->execute([(int)$user['id'], $date]);
    $datedDriverId = (int)$stmt->fetchColumn();
    return $datedDriverId > 0 ? $datedDriverId : $defaultDriverId;
}

function bakery_user_has_role($roles) {
    $user = bakery_current_user();
    if (!$user) {
        return false;
    }
    $roles = (array)$roles;
    return in_array($user['role_slug'], $roles, true);
}

function bakery_user_has_permission(PDO $db, $permissionSlug) {
    $user = bakery_current_user();
    if (!$user) {
        return false;
    }
    if ($user['role_slug'] === 'administrator') {
        return true;
    }
    $stmt = $db->prepare(
        "SELECT 1
         FROM users u
         JOIN role_permissions rp ON rp.role_id = u.role_id
         JOIN permissions p ON p.id = rp.permission_id
         WHERE u.id = ? AND p.slug = ?
         LIMIT 1"
    );
    $stmt->execute([$user['id'], $permissionSlug]);
    return (bool)$stmt->fetchColumn();
}

function bakery_csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function bakery_csrf_field() {
    $token = htmlspecialchars(bakery_csrf_token(), ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="csrf_token" value="' . $token . '">';
}

function bakery_request_csrf_token() {
    $token = $_POST['csrf_token'] ?? '';
    if ($token === '' && isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'];
    }
    return (string)$token;
}

function bakery_verify_csrf() {
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    $provided = bakery_request_csrf_token();
    if ($sessionToken === '' || $provided === '' || !hash_equals($sessionToken, $provided)) {
        return false;
    }
    return true;
}

function bakery_require_csrf() {
    if (!bakery_verify_csrf()) {
        if (is_ajax_request() || bakery_wants_json()) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Invalid or missing CSRF token']);
            exit;
        }
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Forbidden: invalid or missing CSRF token.\n";
        exit;
    }
}

function bakery_wants_json() {
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    $uri = $_SERVER['SCRIPT_NAME'] ?? '';
    if (strpos($accept, 'application/json') !== false) {
        return true;
    }
    // Known JSON endpoints
    $jsonScripts = [
        'complete_delivery.php',
        'upload_driver_photo.php',
        'get_customer_order_details.php',
        'global_gps_handler.php',
        'get_driver_orders.php',
        'auto_push_api.php',
        'generate_invoice_simple.php',
        'customer_routes.php',
        'customer_overview.php',
        'customer_schedule.php',
        'drivers.php',
        'standing_routes.php',
        'driver_overview.php',
        'upload_product_photo.php',
        'customer_portal_api.php',
        'route_manager.php',
        'staff_alerts_api.php',
    ];
    $script = basename($uri);
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    // A browser opening one of these URLs should get a page or a redirect
    // (login, role home, workspace home). POST stays JSON, and so does an
    // XHR or an explicit Accept: application/json (checked above).
    $browserPageScripts = [
        'complete_delivery.php',
        'route_manager.php',
        'drivers.php',
        'standing_routes.php',
        'customer_schedule.php',
        'customer_routes.php',
        'customer_overview.php',
        'driver_overview.php',
    ];
    if (($method === 'GET' || $method === 'HEAD')
        && in_array($script, $browserPageScripts, true)
        && !(function_exists('is_ajax_request') && is_ajax_request())
    ) {
        return false;
    }
    if ($script === 'daily_orders.php' && $method === 'POST') {
        return true;
    }
    // Every *_api.php endpoint answers JSON on auth/CSRF failure, listed or not.
    if (substr($script, -8) === '_api.php') {
        return true;
    }
    return in_array($script, $jsonScripts, true);
}

function bakery_slide_driver_session_cookie(): void
{
    if (PHP_SAPI === 'cli' || headers_sent() || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    if (!bakery_is_driver_route_role($_SESSION['user_role_slug'] ?? '')) {
        return;
    }
    $params = session_get_cookie_params();
    $lifetime = max((int)($params['lifetime'] ?? 0), BAKERY_DRIVER_SHIFT_SECONDS);
    setcookie(session_name(), session_id(), [
        'expires' => time() + $lifetime,
        'path' => ($params['path'] ?? '') !== '' ? $params['path'] : '/',
        'domain' => (string)($params['domain'] ?? ''),
        'secure' => (bool)($params['secure'] ?? false),
        'httponly' => (bool)($params['httponly'] ?? true),
        'samesite' => (string)($params['samesite'] ?? 'Lax'),
    ]);
}

function bakery_touch_session() {
    $now = time();
    if (!isset($_SESSION['auth_login_at'])) {
        return;
    }
    $isDriver = bakery_is_driver_route_role($_SESSION['user_role_slug'] ?? '');
    $absoluteSeconds = $isDriver ? BAKERY_DRIVER_SESSION_ABSOLUTE_SECONDS : BAKERY_SESSION_ABSOLUTE_SECONDS;
    $idleSeconds = $isDriver
        ? max(BAKERY_DRIVER_SESSION_IDLE_SECONDS, BAKERY_DRIVER_SHIFT_SECONDS)
        : BAKERY_SESSION_IDLE_SECONDS;
    if (($now - (int)$_SESSION['auth_login_at']) > $absoluteSeconds) {
        // A trusted driver phone can immediately rebuild a fresh PHP session.
        bakery_logout(false);
        return;
    }
    if (isset($_SESSION['auth_last_activity']) &&
        ($now - (int)$_SESSION['auth_last_activity']) > $idleSeconds) {
        bakery_logout(false);
        return;
    }
    $_SESSION['auth_last_activity'] = $now;
    if ($isDriver && !empty($_SESSION['user_id'])) {
        bakery_slide_driver_session_cookie();
    }
}

function bakery_driver_trusted_devices_ready(PDO $db): bool {
    return function_exists('table_exists') && table_exists($db, 'driver_trusted_devices');
}

function bakery_driver_trust_cookie_options(int $expires): array {
    $cookiePath = (defined('BASE_URL') && BASE_URL !== '') ? BASE_URL : '/';
    $secure = function_exists('isHTTPS')
        ? isHTTPS()
        : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    return [
        'expires' => $expires,
        'path' => $cookiePath,
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function bakery_set_driver_trust_cookie(string $token): void {
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    setcookie(BAKERY_DRIVER_TRUST_COOKIE, $token, bakery_driver_trust_cookie_options(
        time() + BAKERY_DRIVER_TRUST_SECONDS
    ));
}

function bakery_clear_driver_trust_cookie(): void {
    unset($_COOKIE[BAKERY_DRIVER_TRUST_COOKIE]);
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    setcookie(BAKERY_DRIVER_TRUST_COOKIE, '', bakery_driver_trust_cookie_options(time() - 3600));
}

function bakery_driver_trust_token_from_cookie(): string {
    $token = trim((string)($_COOKIE[BAKERY_DRIVER_TRUST_COOKIE] ?? ''));
    return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) ? $token : '';
}

/** Create or replace the trusted-phone credential after a route-worker code login. */
function bakery_issue_driver_trusted_device(PDO $db, array $user): string {
    if (!bakery_is_driver_route_role($user['role_slug'] ?? '')
        || (int)($user['id'] ?? 0) <= 0
        || !bakery_driver_trusted_devices_ready($db)) {
        return '';
    }

    $oldToken = bakery_driver_trust_token_from_cookie();
    if ($oldToken !== '') {
        $db->prepare('UPDATE driver_trusted_devices SET revoked_at = NOW() WHERE token_hash = ?')
            ->execute([hash('sha256', $oldToken)]);
    }

    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $userAgent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
    $stmt = $db->prepare(
        'INSERT INTO driver_trusted_devices
         (user_id, token_hash, last_used_at, expires_at, user_agent)
         VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 400 DAY), ?)'
    );
    $stmt->execute([(int)$user['id'], hash('sha256', $token), $userAgent !== '' ? $userAgent : null]);
    bakery_set_driver_trust_cookie($token);
    return $token;
}

function bakery_populate_staff_session(array $row): void {
    if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
        session_start();
    }
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
    $_SESSION['user_id'] = (int)$row['id'];
    $_SESSION['user_email'] = (string)$row['email'];
    $_SESSION['user_display_name'] = (string)$row['display_name'];
    $_SESSION['user_role_slug'] = (string)$row['role_slug'];
    $_SESSION['user_driver_id'] = $row['driver_id'] !== null ? (int)$row['driver_id'] : null;
    $_SESSION['auth_login_at'] = time();
    $_SESSION['auth_last_activity'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    if (isset($row['role_id'])) {
        $_SESSION['auth_access_stamp'] = bakery_session_access_stamp(
            (int)($row['is_active'] ?? 1),
            (int)$row['role_id']
        );
    }
    if (array_key_exists('session_version', $row) && $row['session_version'] !== null && $row['session_version'] !== '') {
        $_SESSION['auth_session_version'] = (int)$row['session_version'];
    } else {
        unset($_SESSION['auth_session_version']);
    }
}

/** Rebuild a missing PHP session from a valid driver-only trusted-phone cookie. */
function bakery_restore_driver_trusted_device(PDO $db): bool {
    if (bakery_current_user() || !bakery_driver_trusted_devices_ready($db)) {
        return bakery_current_user() !== null;
    }
    $token = bakery_driver_trust_token_from_cookie();
    if ($token === '') {
        return false;
    }

    $stmt = $db->prepare(
        "SELECT u.*, r.slug AS role_slug
         FROM driver_trusted_devices d
         JOIN users u ON u.id = d.user_id
         JOIN roles r ON r.id = u.role_id
         WHERE d.token_hash = ?
           AND d.revoked_at IS NULL
           AND d.expires_at > NOW()
           AND u.is_active = 1
           AND r.slug IN ('driver', 'driver_assistant')
         LIMIT 1"
    );
    $tokenHash = hash('sha256', $token);
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch();
    if (!$row) {
        bakery_clear_driver_trust_cookie();
        return false;
    }

    bakery_populate_staff_session($row);
    $db->prepare(
        'UPDATE driver_trusted_devices
         SET last_used_at = NOW(), expires_at = DATE_ADD(NOW(), INTERVAL 400 DAY)
         WHERE token_hash = ? AND revoked_at IS NULL'
    )->execute([$tokenHash]);
    bakery_set_driver_trust_cookie($token);
    $db->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([(int)$row['id']]);

    bakery_login_audit_start($db, 'staff', [
        'user_id' => (int)$row['id'],
        'principal' => (string)$row['email'],
    ]);
    if (function_exists('bakery_apply_locale_default_for_user')) {
        bakery_apply_locale_default_for_user($row['role_slug'] ?? null, false);
    }
    $routeDriverId = bakery_route_worker_driver_id($db, bakery_current_user(), date('Y-m-d'));
    if ($routeDriverId > 0) {
        $nameStmt = $db->prepare('SELECT name FROM drivers WHERE id = ? LIMIT 1');
        $nameStmt->execute([$routeDriverId]);
        bakery_set_selected_driver($routeDriverId, (string)($nameStmt->fetchColumn() ?: $row['display_name']));
    }
    return true;
}

function bakery_revoke_current_driver_trusted_device(PDO $db): void {
    $token = bakery_driver_trust_token_from_cookie();
    if ($token !== '' && bakery_driver_trusted_devices_ready($db)) {
        $db->prepare('UPDATE driver_trusted_devices SET revoked_at = NOW() WHERE token_hash = ?')
            ->execute([hash('sha256', $token)]);
    }
    bakery_clear_driver_trust_cookie();
}

/** Quietly enroll an already-authenticated route worker after this feature ships. */
function bakery_ensure_current_driver_trusted_device(PDO $db): void {
    $user = bakery_current_user();
    if (!$user || !bakery_is_driver_route_role($user['role_slug'] ?? '')
        || bakery_driver_trust_token_from_cookie() !== '') {
        return;
    }
    try {
        bakery_issue_driver_trusted_device($db, $user);
    } catch (Throwable $e) {
        // Route access must keep working even if durable trust cannot be saved.
        error_log('Trusted driver auto-enrollment error: ' . $e->getMessage());
    }
}

function bakery_login(PDO $db, $code) {
    bakery_ensure_login_code_column($db);

    if (!bakery_login_attempt_allowed($db, 'staff')) {
        return false;
    }

    $code = bakery_normalize_login_code($code);
    if ($code === '') {
        return false;
    }

    $stmt = $db->prepare(
        "SELECT u.*, r.slug AS role_slug
         FROM users u
         JOIN roles r ON r.id = u.role_id
         WHERE u.login_code = ? AND u.is_active = 1
         LIMIT 1"
    );
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    if (!$row) {
        return false;
    }

    bakery_populate_staff_session($row);

    $upd = $db->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
    $upd->execute([(int)$row['id']]);

    bakery_login_audit_start($db, 'staff', [
        'user_id' => (int)$row['id'],
        'principal' => (string)$row['email'],
        'credential_code' => $code,
    ]);

    if (function_exists('bakery_apply_locale_default_for_user')) {
        bakery_apply_locale_default_for_user($row['role_slug'] ?? null, false);
    }

    try {
        bakery_issue_driver_trusted_device($db, $row);
    } catch (Throwable $e) {
        // A trust-record failure must never turn a valid driver code into a
        // failed login. The normal PHP session remains available as fallback.
        error_log('Trusted driver device issue error: ' . $e->getMessage());
    }

    // Route workers land on their own or paired route identity.
    if (bakery_is_driver_route_role($row['role_slug'] ?? '') && $row['driver_id'] !== null) {
        $routeDriverId = bakery_route_worker_driver_id($db, bakery_current_user(), date('Y-m-d'));
        $driverName = '';
        $nameStmt = $db->prepare('SELECT name FROM drivers WHERE id = ? LIMIT 1');
        $nameStmt->execute([$routeDriverId]);
        $driverName = (string)($nameStmt->fetchColumn() ?: $row['display_name']);
        bakery_set_selected_driver($routeDriverId, $driverName);
    }

    return true;
}

/** Cookie name for remembered on-route driver selection (not auth identity). */
define('BAKERY_SELECTED_DRIVER_COOKIE', 'bakery_selected_driver_id');

/**
 * Remembered driver for the route UI (session + cookie), falling back to linked user.driver_id.
 */
function bakery_get_selected_driver_id() {
    if (!empty($_SESSION['selected_driver_id'])) {
        return (int)$_SESSION['selected_driver_id'];
    }
    if (!empty($_COOKIE[BAKERY_SELECTED_DRIVER_COOKIE])) {
        $fromCookie = (int)$_COOKIE[BAKERY_SELECTED_DRIVER_COOKIE];
        if ($fromCookie > 0) {
            $_SESSION['selected_driver_id'] = $fromCookie;
            return $fromCookie;
        }
    }
    $user = bakery_current_user();
    if ($user && !empty($user['driver_id'])) {
        return (int)$user['driver_id'];
    }
    return 0;
}

function bakery_get_selected_driver_name() {
    if (!empty($_SESSION['selected_driver_name'])) {
        return (string)$_SESSION['selected_driver_name'];
    }
    if (!empty($_COOKIE['bakery_selected_driver_name'])) {
        $name = (string)$_COOKIE['bakery_selected_driver_name'];
        $_SESSION['selected_driver_name'] = $name;
        return $name;
    }
    return '';
}

/**
 * Persist who is driving for the route UI (survives reloads; cleared on logout).
 */
function bakery_set_selected_driver($driverId, $driverName = '') {
    $driverId = (int)$driverId;
    $cookiePath = (defined('BASE_URL') && BASE_URL !== '') ? BASE_URL : '/';
    $secure = function_exists('isHTTPS') ? isHTTPS() : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

    if ($driverId > 0) {
        $_SESSION['selected_driver_id'] = $driverId;
        if ($driverName !== '') {
            $_SESSION['selected_driver_name'] = $driverName;
        }
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            $expires = time() + (365 * 24 * 60 * 60);
            setcookie(BAKERY_SELECTED_DRIVER_COOKIE, (string)$driverId, [
                'expires' => $expires,
                'path' => $cookiePath,
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            if ($driverName !== '') {
                setcookie('bakery_selected_driver_name', $driverName, [
                    'expires' => $expires,
                    'path' => $cookiePath,
                    'secure' => $secure,
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
        }
        return;
    }

    unset($_SESSION['selected_driver_id'], $_SESSION['selected_driver_name']);
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        setcookie(BAKERY_SELECTED_DRIVER_COOKIE, '', [
            'expires' => time() - 3600,
            'path' => $cookiePath,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        setcookie('bakery_selected_driver_name', '', [
            'expires' => time() - 3600,
            'path' => $cookiePath,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

function bakery_logout($forgetTrustedDevice = true) {
    global $db;
    if ($forgetTrustedDevice && $db instanceof PDO) {
        try {
            bakery_revoke_current_driver_trusted_device($db);
        } catch (Throwable $e) {
            error_log('Trusted driver logout error: ' . $e->getMessage());
            bakery_clear_driver_trust_cookie();
        }
    } elseif ($forgetTrustedDevice) {
        bakery_clear_driver_trust_cookie();
    }
    if (bakery_login_audit_current_id()) {
        try {
            $auditDb = ($db instanceof PDO) ? $db : (function_exists('check_mysql_connection') ? check_mysql_connection() : null);
            if ($auditDb instanceof PDO) {
                bakery_login_audit_close($auditDb);
            }
        } catch (Throwable $e) {
            error_log('Login audit logout error: ' . $e->getMessage());
        }
    }
    $cookiePath = (defined('BASE_URL') && BASE_URL !== '') ? BASE_URL : '/';
    $secure = function_exists('isHTTPS') ? isHTTPS() : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        setcookie(BAKERY_SELECTED_DRIVER_COOKIE, '', [
            'expires' => time() - 3600,
            'path' => $cookiePath,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        setcookie('bakery_selected_driver_name', '', [
            'expires' => time() - 3600,
            'path' => $cookiePath,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    $_SESSION = [];
    if (PHP_SAPI !== 'cli' && ini_get('session.use_cookies') && session_status() === PHP_SESSION_ACTIVE) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params['path'], $params['domain'],
            (bool)$params['secure'], (bool)$params['httponly']
        );
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * Stamp captured at sign-in. It changes when the Staff page deactivates
 * the person or gives them a different role.
 */
function bakery_session_access_stamp(int $isActive, int $roleId): string
{
    return ($isActive === 1 ? '1' : '0') . ':' . $roleId;
}

/**
 * Whether users.session_version is installed.
 * Cached for the request. A missing column keeps the previous session check.
 */
function bakery_users_session_version_ready(?PDO $db): bool
{
    if (!empty($GLOBALS['bakery_forget_session_version_ready'])) {
        unset($GLOBALS['bakery_forget_session_version_ready']);
        $GLOBALS['bakery_users_session_version_ready'] = null;
        $GLOBALS['bakery_session_access_select_version'] = null;
    }
    if (array_key_exists('bakery_users_session_version_ready', $GLOBALS)
        && $GLOBALS['bakery_users_session_version_ready'] !== null) {
        return (bool)$GLOBALS['bakery_users_session_version_ready'];
    }
    if (!$db instanceof PDO || !function_exists('column_exists')) {
        $GLOBALS['bakery_users_session_version_ready'] = false;
        return false;
    }
    $GLOBALS['bakery_users_session_version_ready'] = column_exists($db, 'users', 'session_version');
    return (bool)$GLOBALS['bakery_users_session_version_ready'];
}

/** Clear the cached session-version column check after a schema change in tests. */
function bakery_forget_users_session_version_ready(): void
{
    $GLOBALS['bakery_forget_session_version_ready'] = true;
    if (function_exists('bakery_forget_column_exists')) {
        bakery_forget_column_exists('users', 'session_version');
    }
}

/**
 * Raise one staff member's session version so older sessions stop matching.
 * No-op when the column is not installed yet.
 */
function bakery_bump_user_session_version(PDO $db, int $userId): void
{
    if ($userId <= 0 || !bakery_users_session_version_ready($db)) {
        return;
    }
    $db->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?')
        ->execute([$userId]);
}

/**
 * Read the staff row the gate already needs, plus session_version when present.
 * One SELECT. A missing column falls back to the previous columns.
 *
 * @return array<string,mixed>|null
 */
function bakery_session_access_user_row(PDO $db, int $userId): ?array
{
    if (!empty($GLOBALS['bakery_forget_session_version_ready'])) {
        bakery_users_session_version_ready($db);
    }
    $selectVersion = $GLOBALS['bakery_session_access_select_version'] ?? null;
    $sqlWithVersion =
        'SELECT u.is_active, u.role_id, u.session_version, r.slug AS role_slug
         FROM users u
         JOIN roles r ON r.id = u.role_id
         WHERE u.id = ?
         LIMIT 1';
    $sqlWithoutVersion =
        'SELECT u.is_active, u.role_id, r.slug AS role_slug
         FROM users u
         JOIN roles r ON r.id = u.role_id
         WHERE u.id = ?
         LIMIT 1';
    if ($selectVersion === false) {
        $stmt = $db->prepare($sqlWithoutVersion);
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
    try {
        $stmt = $db->prepare($sqlWithVersion);
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $GLOBALS['bakery_session_access_select_version'] = true;
        return $row ?: null;
    } catch (Throwable $e) {
        $message = $e->getMessage();
        $missingColumn = (strpos($message, 'session_version') !== false)
            || (isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1054);
        if (!$missingColumn) {
            throw $e;
        }
        $GLOBALS['bakery_session_access_select_version'] = false;
        $stmt = $db->prepare($sqlWithoutVersion);
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}

/**
 * Compare this PHP session with the staff row.
 * Returns ok, missing (no staff row), ended, or skip (no user id or no database).
 * A missing stamp or session version is adopted once when the row still matches.
 * A database miss does not sign the floor out.
 */
function bakery_session_access_inspect(?PDO $db): string
{
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return 'skip';
    }
    if (!$db instanceof PDO) {
        return 'skip';
    }
    try {
        $row = bakery_session_access_user_row($db, $userId);
    } catch (Throwable $e) {
        error_log('session access check: ' . $e->getMessage());
        return 'skip';
    }
    if (!$row) {
        return 'missing';
    }
    if ((int)$row['is_active'] !== 1) {
        return 'ended';
    }
    $stamp = bakery_session_access_stamp(1, (int)$row['role_id']);
    $role = (string)$row['role_slug'];
    $stampOk = false;
    if (!isset($_SESSION['auth_access_stamp'])) {
        if ((string)($_SESSION['user_role_slug'] ?? '') !== $role) {
            return 'ended';
        }
        $_SESSION['auth_access_stamp'] = $stamp;
        $stampOk = true;
    } else {
        $stampOk = (string)$_SESSION['auth_access_stamp'] === $stamp
            && (string)($_SESSION['user_role_slug'] ?? '') === $role;
    }
    if (!$stampOk) {
        return 'ended';
    }
    if (!array_key_exists('session_version', $row)) {
        return 'ok';
    }
    $currentVersion = (int)$row['session_version'];
    if (!isset($_SESSION['auth_session_version'])) {
        $_SESSION['auth_session_version'] = $currentVersion;
        return 'ok';
    }
    return (int)$_SESSION['auth_session_version'] === $currentVersion ? 'ok' : 'ended';
}

/**
 * True when this PHP session still matches the staff row.
 * A missing stamp is adopted once, unless the row is inactive or the role
 * already moved. A missing session version is adopted once after the column
 * ships. A database miss does not sign the floor out.
 */
function bakery_session_access_still_valid(?PDO $db): bool
{
    $status = bakery_session_access_inspect($db);
    return $status === 'ok' || $status === 'skip';
}

/**
 * Same idle timeout and staff-row checks as the request gate.
 * Returns true when a staff session is still signed in afterwards.
 */
function bakery_staff_session_passes_gate(?PDO $db): bool
{
    bakery_touch_session();
    if (!bakery_current_user()) {
        return false;
    }
    if (!bakery_session_access_still_valid($db)) {
        bakery_logout(true);
        return false;
    }
    return bakery_current_user() !== null;
}

/**
 * JSON endpoints that skip the HTML gate.
 * Returns 200 or 403 when a staff session is present. Returns null when
 * nobody is signed in, so the caller can still accept a bearer token.
 *
 * A timed-out, deactivated, deleted, or stale-version session is ended.
 *
 * @param list<string> $roles
 */
function bakery_staff_json_session_role_status(?PDO $db, array $roles): ?int
{
    bakery_touch_session();
    $user = bakery_current_user();
    if (!is_array($user) || (int)($user['id'] ?? 0) <= 0) {
        return null;
    }
    if ($db instanceof PDO) {
        $status = bakery_session_access_inspect($db);
        switch ($status) {
            case 'ok':
            case 'skip':
                break;
            case 'missing':
            case 'ended':
                bakery_logout(true);
                return null;
            default:
                bakery_logout(true);
                return null;
        }
    }
    if (!bakery_current_user()) {
        return null;
    }
    return bakery_user_has_role($roles) ? 200 : 403;
}

/**
 * True when a Staff-page save took away the access this session was issued for.
 *
 * @param array<string,mixed> $before
 * @param array<string,mixed> $after
 */
function bakery_staff_access_revoked(array $before, array $after): bool
{
    if ((int)($before['is_active'] ?? 0) !== (int)($after['is_active'] ?? 0)) {
        return true;
    }
    if ((int)($before['role_id'] ?? 0) !== (int)($after['role_id'] ?? 0)) {
        return true;
    }
    return (string)($before['login_code'] ?? '') !== (string)($after['login_code'] ?? '');
}

/** End trusted-phone sign-ins for one staff member. Open PHP sessions fail the stamp or version check. */
function bakery_end_staff_access(PDO $db, int $userId): void
{
    if ($userId <= 0 || !bakery_driver_trusted_devices_ready($db)) {
        return;
    }
    $db->prepare(
        'UPDATE driver_trusted_devices
         SET revoked_at = NOW()
         WHERE user_id = ? AND revoked_at IS NULL'
    )->execute([$userId]);
}

/**
 * End every open session for one staff member, including trusted phones.
 * Other staff stay signed in.
 */
function bakery_sign_out_staff_everywhere(PDO $db, int $userId): void
{
    bakery_bump_user_session_version($db, $userId);
    bakery_end_staff_access($db, $userId);
}

function bakery_require_login() {
    global $db;
    $gateDb = ($db instanceof PDO) ? $db : null;
    bakery_staff_session_passes_gate($gateDb);
    $user = bakery_current_user();
    if (!$user && isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO
        && bakery_restore_driver_trusted_device($GLOBALS['db'])) {
        $user = bakery_current_user();
    }
    if ($user) {
        if (PHP_SAPI !== 'cli' && isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
            bakery_ensure_current_driver_trusted_device($GLOBALS['db']);
        }
        // Adopt sessions that were already open when login telemetry was deployed.
        if (!bakery_login_audit_current_id() && isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
            bakery_login_audit_start($GLOBALS['db'], 'staff', [
                'user_id' => (int)$user['id'],
                'principal' => (string)$user['email'],
                'login_at' => $_SESSION['auth_login_at'] ?? null,
            ]);
        }
        return;
    }
    if (is_ajax_request() || bakery_wants_json()) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Authentication required']);
        exit;
    }
    $next = $_SERVER['REQUEST_URI'] ?? (defined('BASE_URL') ? BASE_URL . 'index.php' : '/bakery/index.php');
    header('Location: ' . BASE_URL . 'login.php?next=' . urlencode($next));
    exit;
}

function bakery_require_role($roles) {
    bakery_require_login();
    if (!bakery_user_has_role($roles)) {
        if (bakery_user_is_sales() && !is_ajax_request() && !bakery_wants_json()) {
            header('Location: ' . BASE_URL . 'sales_home.php');
            exit;
        }
        http_response_code(403);
        if (is_ajax_request() || bakery_wants_json()) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Insufficient permissions']);
            exit;
        }
        bakery_render_forbidden_page();
        exit;
    }
}

/**
 * Browser answer for a 403: a short page in the user's language with one
 * button back to their own home. API and fetch callers never get here.
 */
function bakery_render_forbidden_page(): void {
    $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
    $role = (string)($user['role_slug'] ?? '');
    $home = $role !== '' ? bakery_role_home($role) : 'index.php';
    if ($role === 'administrator' && function_exists('bakery_admin_workspace_mode_home') && function_exists('bakery_admin_workspace_mode')) {
        $home = bakery_admin_workspace_mode_home(bakery_admin_workspace_mode());
    }
    $base = defined('BASE_URL') ? BASE_URL : '/';
    $t = static function (string $key, string $fallback): string {
        if (!function_exists('bakery_t')) {
            return $fallback;
        }
        $text = bakery_t($key);
        return $text === $key ? $fallback : $text;
    };
    $h = static function (string $s): string {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    };
    $locale = function_exists('bakery_locale') ? bakery_locale() : 'en';
    $title = $t('auth.forbidden_title', 'This page is not for your account');
    $body = $t('auth.forbidden_body', 'Your account cannot open this page.');
    $button = $t('auth.forbidden_home', 'Go to my home screen');
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo '<!DOCTYPE html><html lang="' . $h($locale) . '"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . $h($title) . '</title>'
        . '<style>'
        . 'body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f7f3ec;color:#2b2118;}'
        . 'main{max-width:28rem;margin:0 auto;padding:3rem 1.25rem;}'
        . 'h1{font-size:1.4rem;line-height:1.3;margin:0 0 .75rem;}'
        . 'p{font-size:1.05rem;line-height:1.5;margin:0 0 1.5rem;}'
        . 'a.home{display:block;box-sizing:border-box;min-height:48px;padding:.85rem 1rem;border-radius:10px;'
        . 'background:#7a4a1e;color:#fff;font-size:1.1rem;font-weight:600;text-align:center;text-decoration:none;}'
        . 'a.home:focus{outline:3px solid #2b2118;outline-offset:2px;}'
        . '</style></head><body><main>'
        . '<h1>' . $h($title) . '</h1>'
        . '<p>' . $h($body) . '</p>'
        . '<a class="home" href="' . $h($base . $home) . '">' . $h($button) . '</a>'
        . '</main></body></html>';
}

/**
 * File name of the script this request runs, such as "customers.php".
 *
 * PHP_SELF also carries any path written after the script
 * ("/customers.php/x.php" gives "x.php"), so the gate must not decide from it.
 * SCRIPT_NAME and SCRIPT_FILENAME come from the server, not the client.
 */
function bakery_request_script_name(array $server): string {
    foreach (['SCRIPT_NAME', 'SCRIPT_FILENAME'] as $key) {
        $name = basename((string)($server[$key] ?? ''));
        if (substr($name, -4) === '.php') {
            return $name;
        }
    }
    $self = (string)($server['PHP_SELF'] ?? '');
    $pathInfo = (string)($server['PATH_INFO'] ?? '');
    if ($pathInfo !== '' && substr($self, -strlen($pathInfo)) === $pathInfo) {
        $self = substr($self, 0, -strlen($pathInfo));
    }
    return basename($self);
}

/**
 * Community script names the request gate used to read from SF Baker.
 * Kept here so a staff page does not load that file. The auth suite
 * compares this list with bakery_sfb_community_scripts().
 *
 * @return list<string>
 */
function bakery_request_gate_community_scripts(): array
{
    return [
        'sfb_community.php',
        'sfb_community_topic.php',
        'sfb_shared_batch.php',
    ];
}

/**
 * Portal script names the request gate used to read from the portal and SF Baker.
 * Order matches array_unique(array_merge(customer portal scripts, SF Baker portal scripts)).
 *
 * @return list<string>
 */
function bakery_request_gate_portal_scripts(): array
{
    return [
        'customer_portal.php',
        'customer_portal_regular.php',
        'customer_portal_calendar.php',
        'customer_portal_history.php',
        'customer_portal_delivery.php',
        'customer_portal_deliveries.php',
        'customer_portal_delivery_photo.php',
        'customer_billing.php',
        'customer_portal_billing.php',
        'customer_portal_statement.php',
        'customer_invoice.php',
        'customer_billing_export.php',
        'customer_upcoming_edit.php',
        'customer_upcoming.php',
        'customer_catalog.php',
        'customer_portal_account.php',
        'customer_portal_notifications.php',
        'customer_portal_issue.php',
        'customer_portal_api.php',
        'customer_portal_tip.php',
        'sfb_dashboard.php',
        'sfb_starters.php',
        'sfb_ingredients.php',
        'sfb_formulas.php',
        'sfb_batches.php',
        'sfb_batch.php',
        'sfb_resources.php',
        'sfb_intensive.php',
        'sfb_community.php',
        'sfb_community_topic.php',
        'sfb_shared_batch.php',
        'sfb_offerings.php',
        'sfb_lesson.php',
        'sfb_media.php',
        'starter.php',
    ];
}

/** True when this request needs the portal libraries, not just their script names. */
function bakery_request_gate_needs_portal_libraries(string $script): bool
{
    $script = strtolower(basename($script));
    if ($script === 'customer_invoice.php' || strpos($script, 'customer_portal_') === 0) {
        return true;
    }
    return in_array($script, bakery_request_gate_portal_scripts(), true)
        || in_array($script, bakery_request_gate_community_scripts(), true);
}

/**
 * Enforce auth + CSRF for web requests after DB is ready.
 */
function bakery_enforce_request_security(PDO $db = null) {
    if (PHP_SAPI === 'cli') {
        return;
    }

    $script = bakery_request_script_name($_SERVER);

    // A driver who opens the login bookmark after PHP session cleanup should
    // still land directly on My Route from the trusted phone credential.
    if ($script === 'login.php' && $db instanceof PDO && !bakery_current_user()) {
        bakery_restore_driver_trusted_device($db);
    }

    if (in_array($script, bakery_public_scripts(), true)) {
        return;
    }

    // Sales may not open this URL. A POST is the only self-heal action.
    // GET falls through and redirects sales home, which writes nothing.
    if ($script === 'demand_self_heal.php'
        && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST'
    ) {
        bakery_require_login();
        bakery_require_role(bakery_demand_self_heal_roles());
        bakery_require_csrf();
        return;
    }

    if (bakery_user_is_sales() && !in_array($script, bakery_sales_page_scripts(), true)) {
        if (is_ajax_request() || bakery_wants_json()) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Insufficient permissions']);
            exit;
        }
        header('Location: ' . BASE_URL . 'sales_home.php');
        exit;
    }

    if (bakery_request_gate_needs_portal_libraries($script)) {
        require_once __DIR__ . '/customer_portal.php';
        require_once __DIR__ . '/sf_baker.php';
    }

    $communityScripts = function_exists('bakery_sfb_community_scripts')
        ? bakery_sfb_community_scripts()
        : bakery_request_gate_community_scripts();
    if (in_array($script, $communityScripts, true)) {
        $staffOk = bakery_current_user() && bakery_user_has_role(['administrator']);
        if (!$staffOk) {
            bakery_require_portal_login($db);
        }
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            bakery_require_csrf();
        }
        return;
    }

    if (function_exists('bakery_customer_portal_scripts')) {
        $portalScripts = array_values(array_unique(array_merge(
            bakery_customer_portal_scripts(),
            function_exists('bakery_sfb_portal_scripts') ? bakery_sfb_portal_scripts() : []
        )));
    } else {
        $portalScripts = bakery_request_gate_portal_scripts();
    }

    // Canonical invoice: portal customers or Billing Center staff (not drivers).
    if ($script === 'customer_invoice.php') {
        $staffOk = bakery_current_user() && bakery_user_has_role(['administrator', 'manager']);
        if (!$staffOk) {
            bakery_require_portal_login($db);
        }
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            bakery_require_csrf();
        }
        return;
    }

    // Customer portal uses phone + passcode session (not staff login).
    // Any customer_portal_*.php page is portal territory by naming convention,
    // so new portal pages cannot silently fall through to the staff login gate.
    $isPortalScript = in_array($script, $portalScripts, true)
        || strpos($script, 'customer_portal_') === 0;
    if ($isPortalScript) {
        bakery_require_portal_login($db);
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            bakery_require_csrf();
        }
        return;
    }

    bakery_require_login();
    bakery_admin_workspace_mode_consume_post();
    bakery_admin_workspace_mode_restore();
    bakery_admin_workspace_mode_enforce($script);

    $currentRole = (string)(bakery_current_user()['role_slug'] ?? '');
    $indexHome = bakery_ops_index_bypass_home($currentRole);
    if ($script === 'index.php' && $indexHome !== null) {
        header('Location: ' . BASE_URL . $indexHome);
        exit;
    }

    $isDiagnostic = in_array($script, bakery_diagnostic_scripts(), true);
    if ($isDiagnostic) {
        bakery_require_role(['administrator']);
    } else {
        // Catalog ∪ registry is the allowlist. Unlisted scripts are administrator-only.
        $allowedRoles = bakery_navigation_roles_for_script($script);
        if ($allowedRoles === []) {
            $allowedRoles = ['administrator'];
        }
        bakery_require_role($allowedRoles);
    }

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        bakery_require_csrf();
    }
}
