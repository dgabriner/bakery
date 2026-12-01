<?php
/**
 * Create Jasmine's three Staging practice logins.
 * Refuses Live. Does not print a code that already existed.
 *
 * Local stage database:
 *   php scripts/seed_jasmine_sandbox.php --mode=local
 * On the Staging host only:
 *   BAKERY_HOSTED_STAGE_ROOT=/home/bakeryOS/staging.sourflour.org \
 *   php scripts/seed_jasmine_sandbox.php --mode=hosted-stage
 *
 * Four-digit codes may be supplied as JASMINE_CODE, SANDBOX_SALES_CODE,
 * and SANDBOX_DRIVER_CODE. Local runs remember them in .env.sandbox-logins,
 * which Git ignores.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);

$mode = 'local';
foreach ($argv as $arg) {
    if (strpos($arg, '--mode=') === 0) {
        $mode = strtolower(trim(substr($arg, 7)));
    }
}
if ($mode !== 'local' && $mode !== 'hosted-stage') {
    fwrite(STDERR, "Unknown --mode={$mode}. Use local or hosted-stage.\n");
    exit(1);
}

$root = dirname(__DIR__);
if ($mode === 'hosted-stage') {
    $root = rtrim((string)getenv('BAKERY_HOSTED_STAGE_ROOT'), '/');
    if ($root !== '/home/bakeryOS/staging.sourflour.org') {
        fwrite(STDERR, "Refusing: this seed runs only on hosted Staging.\n");
        exit(1);
    }
}

require_once $root . '/includes/env_loader.php';
bakery_clear_env_keys(['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'APP_ENV', 'USE_PROD_DB']);
if (!bakery_load_env_file($root . '/.env', true)) {
    fwrite(STDERR, "Missing database environment\n");
    exit(1);
}

if ($mode === 'hosted-stage') {
    putenv('APP_ENV=staging');
    $_ENV['APP_ENV'] = 'staging';
    $_SERVER['APP_ENV'] = 'staging';
} else {
    putenv('APP_ENV=local');
    $_ENV['APP_ENV'] = 'local';
    $_SERVER['APP_ENV'] = 'local';
    putenv('DB_NAME=bakerysf_stage_local');
    $_ENV['DB_NAME'] = 'bakerysf_stage_local';
    $_SERVER['DB_NAME'] = 'bakerysf_stage_local';
}
putenv('USE_PROD_DB=false');
$_ENV['USE_PROD_DB'] = 'false';
$_SERVER['USE_PROD_DB'] = 'false';

require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/sandbox.php';

if (defined('USE_PROD_DB') && USE_PROD_DB) {
    fwrite(STDERR, "Refusing: practice logins are not created with the live database flag.\n");
    exit(1);
}
if ($mode === 'local' && (!defined('DB_NAME') || DB_NAME !== 'bakerysf_stage_local')) {
    fwrite(STDERR, "Refusing: local seed only targets bakerysf_stage_local.\n");
    exit(1);
}
if ($mode === 'hosted-stage') {
    $stagingOk = defined('IS_STAGING') && IS_STAGING && defined('DB_NAME') && DB_NAME === 'bakerysoftware';
    if (!$stagingOk) {
        fwrite(STDERR, "Refusing: hosted seed only targets bakerysoftware on Staging.\n");
        exit(1);
    }
}

$db = check_mysql_connection();
$emails = bakery_sandbox_practice_emails();
$hasBot = (bool)$db->query("SHOW COLUMNS FROM users LIKE 'is_bot'")->fetch(PDO::FETCH_ASSOC);
$driver = $db->query('SELECT id, name FROM drivers ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$driverId = $driver ? (int)$driver['id'] : 0;

$accounts = [
    [
        'key' => 'jasmine',
        'env' => 'JASMINE_CODE',
        'email' => $emails['jasmine'],
        'name' => 'Jasmine',
        'role' => 'manager',
        'driver_id' => null,
    ],
    [
        'key' => 'sales',
        'env' => 'SANDBOX_SALES_CODE',
        'email' => $emails['sales'],
        'name' => 'Sandbox Sales',
        'role' => 'sales',
        'driver_id' => null,
    ],
    [
        'key' => 'driver',
        'env' => 'SANDBOX_DRIVER_CODE',
        'email' => $emails['driver'],
        'name' => 'Sandbox Driver',
        'role' => 'driver',
        'driver_id' => $driverId > 0 ? $driverId : null,
    ],
];

$codeFile = $mode === 'local' ? (dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env.sandbox-logins') : '';
$savedCodes = sandbox_seed_read_codes($codeFile);
$knownCodes = [];
$failed = false;

foreach ($accounts as $account) {
    try {
        $preferred = sandbox_seed_preferred_code($account['env'], $savedCodes);
        $result = sandbox_seed_ensure_user($db, $account, $preferred, $hasBot);
        echo $result['status'] . ' ' . $account['email'] . ' ' . ($result['role'] ?? $account['role']) . "\n";
        if ($result['code'] !== '') {
            $knownCodes[$account['env']] = $result['code'];
        if (in_array($result['status'], ['CREATED', 'ADOPTED'], true)) {
            echo 'CODE ' . $account['env'] . ' ' . $result['code'] . "\n";
        }
        }
    } catch (Throwable $e) {
        $failed = true;
        fwrite(STDERR, 'REFUSING ' . $account['email'] . ': ' . $e->getMessage() . "\n");
    }
}

if ($driverId <= 0) {
    fwrite(STDERR, "Warning: no driver record, so Sandbox Driver has no route yet.\n");
} else {
    echo 'LINKED driver_id=' . $driverId . ' name=' . (string)$driver['name'] . "\n";
}

if ($mode === 'local' && $knownCodes !== []) {
    sandbox_seed_write_codes($codeFile, array_merge($savedCodes, $knownCodes));
    echo "Wrote local code file (.env.sandbox-logins). Git ignores it.\n";
}

exit($failed ? 1 : 0);

function sandbox_seed_read_codes(string $path): array
{
    if ($path === '' || !is_readable($path)) {
        return [];
    }
    $codes = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $eq = strpos($line, '=');
        if ($eq === false) {
            continue;
        }
        $codes[trim(substr($line, 0, $eq))] = trim(substr($line, $eq + 1));
    }
    return $codes;
}

function sandbox_seed_preferred_code(string $envName, array $saved): string
{
    $fromEnv = getenv($envName);
    $raw = $fromEnv !== false && $fromEnv !== '' ? $fromEnv : (string)($saved[$envName] ?? '');
    $digits = preg_replace('/\D/', '', $raw);
    if ($digits === null || $digits === '') {
        return '';
    }
    if (!preg_match('/^\d{4}$/', $digits)) {
        throw new RuntimeException($envName . ' must be four digits.');
    }
    return $digits;
}

function sandbox_seed_fresh_code(PDO $db): string
{
    for ($try = 0; $try < 40; $try++) {
        $code = (string)random_int(1000, 9999);
        $stmt = $db->prepare('SELECT id FROM users WHERE login_code = ? LIMIT 1');
        $stmt->execute([$code]);
        if (!$stmt->fetchColumn()) {
            return $code;
        }
    }
    throw new RuntimeException('Could not find a free 4-digit code.');
}

function sandbox_seed_ensure_user(PDO $db, array $account, string $preferred, bool $hasBot): array
{
    $roleStmt = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
    $roleStmt->execute([$account['role']]);
    $roleId = (int)$roleStmt->fetchColumn();
    if ($roleId <= 0) {
        throw new RuntimeException('Missing role ' . $account['role'] . '.');
    }

    $existingStmt = $db->prepare(
        'SELECT u.id, u.login_code, u.is_active, r.slug AS role_slug
         FROM users u
         JOIN roles r ON r.id = u.role_id
         WHERE LOWER(u.email) = LOWER(?)
         LIMIT 1'
    );
    $existingStmt->execute([$account['email']]);
    $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        $roleSlug = (string)$existing['role_slug'];
        $allowedRoles = [$account['role']];
        if ($account['key'] === 'jasmine') {
            $allowedRoles[] = 'administrator';
        }
        if (!in_array($roleSlug, $allowedRoles, true)) {
            throw new RuntimeException('Email already belongs to role ' . $roleSlug . '.');
        }
        $status = (int)$existing['is_active'] === 1 ? 'UNCHANGED' : 'ACTIVATED';
        if ($status === 'ACTIVATED') {
            $db->prepare('UPDATE users SET is_active = 1 WHERE id = ?')->execute([(int)$existing['id']]);
        }
        if ($preferred !== '' && (string)$existing['login_code'] !== $preferred) {
            $clash = $db->prepare('SELECT id FROM users WHERE login_code = ? AND id <> ? LIMIT 1');
            $clash->execute([$preferred, (int)$existing['id']]);
            if ($clash->fetchColumn()) {
                throw new RuntimeException('Login code is already used by another person.');
            }
            $hash = password_hash($preferred, PASSWORD_DEFAULT);
            $db->prepare('UPDATE users SET password_hash = ?, login_code = ? WHERE id = ?')
                ->execute([$hash, $preferred, (int)$existing['id']]);
            $status = 'ADOPTED';
        }
        return ['status' => $status, 'code' => $preferred, 'role' => $roleSlug];
    }

    $code = $preferred !== '' ? $preferred : sandbox_seed_fresh_code($db);
    $clash = $db->prepare('SELECT id FROM users WHERE login_code = ? LIMIT 1');
    $clash->execute([$code]);
    if ($clash->fetchColumn()) {
        throw new RuntimeException('Login code is already used by another person.');
    }

    $hash = password_hash($code, PASSWORD_DEFAULT);
    if ($hasBot) {
        $insert = $db->prepare(
            'INSERT INTO users (email, password_hash, login_code, display_name, role_id, driver_id, is_active, is_bot)
             VALUES (?, ?, ?, ?, ?, ?, 1, 0)'
        );
        $insert->execute([
            $account['email'],
            $hash,
            $code,
            $account['name'],
            $roleId,
            $account['driver_id'],
        ]);
    } else {
        $insert = $db->prepare(
            'INSERT INTO users (email, password_hash, login_code, display_name, role_id, driver_id, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        );
        $insert->execute([
            $account['email'],
            $hash,
            $code,
            $account['name'],
            $roleId,
            $account['driver_id'],
        ]);
    }

    return ['status' => 'CREATED', 'code' => $code, 'role' => $account['role']];
}

function sandbox_seed_write_codes(string $path, array $codes): void
{
    $lines = [
        '# Practice sign-in codes for the local stage database and Staging.',
        '# Git ignores this file. Do not copy it into a document or a commit.',
    ];
    foreach (['JASMINE_CODE', 'SANDBOX_SALES_CODE', 'SANDBOX_DRIVER_CODE'] as $name) {
        if (!isset($codes[$name]) || !preg_match('/^\d{4}$/', (string)$codes[$name])) {
            continue;
        }
        $lines[] = $name . '=' . $codes[$name];
    }
    file_put_contents($path, implode(PHP_EOL, $lines) . PHP_EOL);
}
