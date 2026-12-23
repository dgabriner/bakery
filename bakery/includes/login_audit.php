<?php
/**
 * Login/session telemetry. Location is deliberately opt-in in the browser;
 * device and network fields are captured from the request for administrators.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/actor_identity.php';
require_once __DIR__ . '/admin_signin_alerts.php';
require_once __DIR__ . '/login_usage.php';

function bakery_login_audit_ready(PDO $db): bool
{
    return function_exists('table_exists') && table_exists($db, 'login_audit');
}

function bakery_login_audit_activity_ready(PDO $db): bool
{
    return function_exists('table_exists') && table_exists($db, 'login_audit_activity');
}

/**
 * Record a safe, human-readable navigation marker for the current session.
 * $secondsAgo back-dates the row from the database clock (a page view is
 * stamped when the page was opened, not when its beacon arrived).
 */
function bakery_login_audit_record_activity(PDO $db, int $auditId, string $eventType, array $details = [], int $secondsAgo = 0): void
{
    $secondsAgo = max(0, min(3600, $secondsAgo));
    if ($auditId <= 0 || !bakery_login_audit_activity_ready($db)) {
        return;
    }
    $allowedTypes = ['session_started', 'session_ended', 'page_view'];
    if (!in_array($eventType, $allowedTypes, true)) {
        return;
    }
    try {
        $pagePath = isset($details['page_path']) && is_scalar($details['page_path'])
            ? substr((string)$details['page_path'], 0, 1024) : null;
        $pageTitle = isset($details['page_title']) && is_scalar($details['page_title'])
            ? substr(trim((string)$details['page_title']), 0, 255) : null;
        $metadata = [];
        foreach (['viewport', 'timezone', 'platform'] as $key) {
            if (isset($details[$key]) && is_scalar($details[$key])) {
                $metadata[$key] = substr((string)$details[$key], 0, 100);
            }
        }
        $choices = bakery_login_usage_sanitize_choices($details['choices'] ?? []);
        if ($choices) {
            $metadata['choices'] = $choices;
        }
        bakery_ensure_actor_identity_schema($db);
        $actorType = bakery_login_audit_actor_type_for_session($db);
        $hasActorType = function_exists('column_exists') && column_exists($db, 'login_audit_activity', 'actor_type');
        if ($hasActorType) {
            $stmt = $db->prepare(
                'INSERT INTO login_audit_activity
                 (login_audit_id, event_type, page_path, page_title, client_metadata, actor_type, occurred_at)
                 VALUES (?, ?, ?, ?, ?, ?, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? SECOND))'
            );
            $stmt->execute([
                $auditId,
                $eventType,
                $pagePath ?: null,
                $pageTitle ?: null,
                $metadata ? json_encode($metadata, JSON_UNESCAPED_UNICODE) : null,
                $actorType,
                $secondsAgo,
            ]);
        } else {
            $stmt = $db->prepare(
                'INSERT INTO login_audit_activity (login_audit_id, event_type, page_path, page_title, client_metadata, occurred_at)
                 VALUES (?, ?, ?, ?, ?, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? SECOND))'
            );
            $stmt->execute([
                $auditId,
                $eventType,
                $pagePath ?: null,
                $pageTitle ?: null,
                $metadata ? json_encode($metadata, JSON_UNESCAPED_UNICODE) : null,
                $secondsAgo,
            ]);
        }
    } catch (Throwable $e) {
        error_log('Login audit activity record error: ' . $e->getMessage());
    }
}

function bakery_ensure_login_audit_schema(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    if (function_exists('bakery_runtime_schema_ddl_allowed') && !bakery_runtime_schema_ddl_allowed()) {
        $done = true;
        return;
    }
    $schemaDir = dirname(__DIR__) . '/database/schema';
    if (!bakery_login_audit_ready($db)) {
        $path = $schemaDir . '/027_login_audit.sql';
        if (is_readable($path)) {
            try {
                $sql = file_get_contents($path);
                if ($sql !== false && trim($sql) !== '') {
                    $db->exec($sql);
                }
                if (function_exists('bakery_forget_table_exists')) {
                    bakery_forget_table_exists('login_audit');
                }
            } catch (Throwable $e) {
                error_log('Login audit schema error: ' . $e->getMessage());
            }
        }
    }
    if (bakery_login_audit_ready($db) && !bakery_login_audit_activity_ready($db)) {
        $path = $schemaDir . '/036_login_audit_activity.sql';
        if (is_readable($path)) {
            try {
                $sql = file_get_contents($path);
                if ($sql !== false && trim($sql) !== '') {
                    $db->exec($sql);
                }
                if (function_exists('bakery_forget_table_exists')) {
                    bakery_forget_table_exists('login_audit_activity');
                }
            } catch (Throwable $e) {
                error_log('Login audit activity schema error: ' . $e->getMessage());
            }
        }
    }
    $done = true;
}

function bakery_login_audit_parse_user_agent(string $ua): array
{
    $browser = 'Unknown browser';
    if (preg_match('/Edg(?:e|A|iOS)?\/([\d.]+)/i', $ua, $m)) {
        $browser = 'Edge ' . $m[1];
    } elseif (preg_match('/Chrome\/([\d.]+)/i', $ua, $m)) {
        $browser = 'Chrome ' . $m[1];
    } elseif (preg_match('/Firefox\/([\d.]+)/i', $ua, $m)) {
        $browser = 'Firefox ' . $m[1];
    } elseif (preg_match('/Version\/([\d.]+).*Safari/i', $ua, $m)) {
        $browser = 'Safari ' . $m[1];
    } elseif (preg_match('/(?:OPR|Opera)\/([\d.]+)/i', $ua, $m)) {
        $browser = 'Opera ' . $m[1];
    }

    $os = 'Unknown OS';
    if (preg_match('/Windows NT ([\d.]+)/i', $ua, $m)) {
        $os = 'Windows ' . $m[1];
    } elseif (preg_match('/Android ([\d.]+)/i', $ua, $m)) {
        $os = 'Android ' . $m[1];
    } elseif (preg_match('/iPhone OS ([\d_]+)/i', $ua, $m)) {
        $os = 'iOS ' . str_replace('_', '.', $m[1]);
    } elseif (preg_match('/Mac OS X ([\d_]+)/i', $ua, $m)) {
        $os = 'macOS ' . str_replace('_', '.', $m[1]);
    } elseif (stripos($ua, 'Linux') !== false) {
        $os = 'Linux';
    }

    $device = (preg_match('/Mobile|Android|iPhone|iPad/i', $ua) ? 'Mobile' : 'Desktop');
    if (stripos($ua, 'iPad') !== false) {
        $device = 'Tablet';
    }
    return ['browser' => $browser, 'operating_system' => $os, 'device_type' => $device];
}

function bakery_login_audit_request_context(): array
{
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000);
    $parsed = bakery_login_audit_parse_user_agent($ua);
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        $ip = null;
    }
    return array_merge($parsed, [
        'ip_address' => $ip,
        'user_agent' => $ua !== '' ? $ua : null,
        'request_method' => substr((string)($_SERVER['REQUEST_METHOD'] ?? ''), 0, 10) ?: null,
        'request_uri' => substr(bakery_login_audit_safe_url((string)($_SERVER['REQUEST_URI'] ?? '')), 0, 1024) ?: null,
        'referer' => substr(bakery_login_audit_safe_url((string)($_SERVER['HTTP_REFERER'] ?? '')), 0, 1024) ?: null,
        'accept_language' => substr((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 255) ?: null,
        'forwarded_for' => substr((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''), 0, 1000) ?: null,
        'server_protocol' => substr((string)($_SERVER['SERVER_PROTOCOL'] ?? ''), 0, 20) ?: null,
        'server_port' => !empty($_SERVER['SERVER_PORT']) ? (int)$_SERVER['SERVER_PORT'] : null,
        'session_id_hash' => session_id() !== '' ? hash_hmac('sha256', session_id(), bakery_login_audit_key()) : null,
    ]);
}

/** Survey and QR tokens in a URL become "redacted" before they are logged. */
function bakery_login_audit_safe_url(string $url): string
{
    return function_exists('bakery_log_safe_url') ? (string)bakery_log_safe_url($url) : $url;
}

function bakery_login_audit_key(): string
{
    $dbKey = defined('DB_PASS') ? (string)DB_PASS : '';
    $dbName = defined('DB_NAME') ? (string)DB_NAME : 'bakery';
    return hash('sha256', 'sour-flour-login-audit|' . $dbName . '|' . $dbKey);
}

function bakery_login_audit_credential_context(string $credentialCode, string $authType): array
{
    $code = bakery_normalize_login_code($credentialCode);
    return [
        'method' => $authType === 'customer' ? 'customer_4_digit_code' : 'staff_4_digit_code',
        'fingerprint' => $code !== '' ? hash_hmac('sha256', $code, bakery_login_audit_key()) : null,
        'suffix' => $code !== '' ? substr($code, -2) : null,
    ];
}

function bakery_login_failure_limit(): int
{
    return 5;
}

function bakery_login_failure_window_minutes(): int
{
    return 15;
}

/**
 * The sign-in throttle key for an address: IPv4 as it is, IPv6 by its /64
 * network, since one home or phone connection is handed a whole /64 and could
 * otherwise try a fresh address for every guess.
 */
function bakery_login_throttle_bucket(string $ip): string
{
    $packed = @inet_pton($ip);
    if ($packed !== false && strlen($packed) === 16) {
        return (string)inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
    return $ip;
}

/** @return array{failures:int,limit:int,window_minutes:int,locked:bool} */
function bakery_login_failure_pressure(PDO $db, string $authType): array
{
    $limit = bakery_login_failure_limit();
    $window = bakery_login_failure_window_minutes();
    $empty = ['failures' => 0, 'limit' => $limit, 'window_minutes' => $window, 'locked' => true];
    bakery_ensure_login_audit_schema($db);
    if (!bakery_login_audit_ready($db)) {
        return $empty;
    }
    $ip = substr(trim((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown')), 0, 64);
    $bucket = bakery_login_throttle_bucket($ip);
    try {
        if ($bucket === $ip) {
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM login_audit
                 WHERE auth_type = ? AND outcome = 'failure' AND ip_address = ?
                   AND login_at >= DATE_SUB(NOW(), INTERVAL {$window} MINUTE)"
            );
            $stmt->execute([$authType === 'customer' ? 'customer' : 'staff', $ip]);
            $failures = (int)$stmt->fetchColumn();
        } else {
            // One IPv6 customer holds a whole /64, so count the network, not the address.
            $stmt = $db->prepare(
                "SELECT ip_address FROM login_audit
                 WHERE auth_type = ? AND outcome = 'failure' AND ip_address LIKE '%:%'
                   AND login_at >= DATE_SUB(NOW(), INTERVAL {$window} MINUTE)"
            );
            $stmt->execute([$authType === 'customer' ? 'customer' : 'staff']);
            $failures = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $seen) {
                if (bakery_login_throttle_bucket((string)$seen) === $bucket) {
                    $failures++;
                }
            }
        }
        return [
            'failures' => $failures,
            'limit' => $limit,
            'window_minutes' => $window,
            'locked' => $failures >= $limit,
        ];
    } catch (Throwable $e) {
        error_log('Login throttle lookup failed: ' . $e->getMessage());
        return $empty;
    }
}

/**
 * Attempted account for a failed code. A code that matches nobody is "unknown".
 * An explicit non-generic principal (such as a signup label) is kept.
 *
 * @return array{principal:string,user_id:?int,customer_id:?int,actor_type:string}
 */
function bakery_login_failure_subject(PDO $db, string $authType, string $credentialCode, string $fallbackPrincipal = ''): array
{
    $code = function_exists('bakery_normalize_login_code') ? bakery_normalize_login_code($credentialCode) : '';
    $authType = $authType === 'customer' ? 'customer' : 'staff';
    if ($code !== '' && $authType === 'customer'
        && function_exists('table_exists') && table_exists($db, 'customers')
        && function_exists('column_exists') && column_exists($db, 'customers', 'portal_code')) {
        $stmt = $db->prepare('SELECT id, name FROM customers WHERE portal_code = ? LIMIT 1');
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return [
                'principal' => substr((string)$row['name'], 0, 255),
                'user_id' => null,
                'customer_id' => (int)$row['id'],
                'actor_type' => 'customer',
            ];
        }
    }
    if ($code !== '' && $authType === 'staff'
        && function_exists('table_exists') && table_exists($db, 'users')
        && function_exists('column_exists') && column_exists($db, 'users', 'login_code')) {
        $stmt = $db->prepare('SELECT id, display_name, is_bot FROM users WHERE login_code = ? LIMIT 1');
        try {
            $stmt->execute([$code]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $stmt = $db->prepare('SELECT id, display_name FROM users WHERE login_code = ? LIMIT 1');
            $stmt->execute([$code]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $row['is_bot'] = 0;
            }
        }
        if ($row) {
            $actor = bakery_actor_type_for_action([
                'id' => (int)$row['id'],
                'display_name' => (string)$row['display_name'],
                'is_bot' => (int)($row['is_bot'] ?? 0),
            ], null, null);
            return [
                'principal' => substr((string)$row['display_name'], 0, 255),
                'user_id' => (int)$row['id'],
                'customer_id' => null,
                'actor_type' => $actor,
            ];
        }
    }
    $fallback = trim($fallbackPrincipal);
    $generic = ['', 'unknown', 'Unknown', 'Staff login', 'Customer portal login'];
    if (!in_array($fallback, $generic, true)) {
        return [
            'principal' => substr($fallback, 0, 255),
            'user_id' => null,
            'customer_id' => null,
            'actor_type' => $authType === 'customer' ? 'customer' : 'human',
        ];
    }
    return [
        'principal' => 'unknown',
        'user_id' => null,
        'customer_id' => null,
        'actor_type' => $authType === 'customer' ? 'customer' : 'human',
    ];
}

function bakery_login_audit_actor_type_for_session(PDO $db): string
{
    $authType = (string)($_SESSION['login_audit_auth_type'] ?? '');
    if ($authType === 'customer' || !empty($_SESSION['portal_customer_id'])) {
        return 'customer';
    }
    $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
    $user = bakery_actor_user_with_bot_flag($db, $user);
    return bakery_actor_type_for_action($user, (string)($user['role_slug'] ?? ''), null);
}

/**
 * @param ?int $customerId The portal account a phone + code attempt was aimed at.
 *                         When set, the row belongs to that account (its lockout)
 *                         rather than to whoever owns the mistyped code.
 */
function bakery_login_audit_record_failure(PDO $db, string $authType, string $principal = 'unknown', string $credentialCode = '', ?int $customerId = null): void
{
    try {
        bakery_ensure_login_audit_schema($db);
        bakery_ensure_actor_identity_schema($db);
        if (!bakery_login_audit_ready($db)) {
            return;
        }
        $subject = bakery_login_failure_subject($db, $authType, $credentialCode, $principal);
        if ($customerId !== null && $customerId > 0 && $authType === 'customer') {
            $named = $db->prepare('SELECT name FROM customers WHERE id = ? LIMIT 1');
            $named->execute([$customerId]);
            $subject = [
                'principal' => substr((string)($named->fetchColumn() ?: $principal), 0, 255),
                'user_id' => null,
                'customer_id' => $customerId,
                'actor_type' => 'customer',
            ];
        }
        $pressure = bakery_login_failure_pressure($db, $authType);
        $context = bakery_login_audit_request_context();
        $credential = bakery_login_audit_credential_context($credentialCode, $authType);
        $hasActorType = function_exists('column_exists') && column_exists($db, 'login_audit', 'actor_type');
        $actorColumn = $hasActorType ? ', actor_type' : '';
        $actorPlaceholder = $hasActorType ? ', ?' : '';
        $stmt = $db->prepare(
            'INSERT INTO login_audit
             (auth_type, user_id, customer_id, principal, outcome, failure_reason, credential_method, credential_fingerprint, credential_suffix,
              ip_address, request_method, request_uri, referer, accept_language, forwarded_for, server_protocol,
              server_port, session_id_hash, user_agent, browser, operating_system, device_type' . $actorColumn . ')
             VALUES (?, ?, ?, ?, \'failure\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?' . $actorPlaceholder . ')'
        );
        $values = [
            $authType === 'customer' ? 'customer' : 'staff',
            $subject['user_id'],
            $subject['customer_id'],
            $subject['principal'],
            $pressure['locked'] ? 'rate_limited' : 'Invalid credentials',
            $credential['method'], $credential['fingerprint'], $credential['suffix'],
            $context['ip_address'], $context['request_method'], $context['request_uri'], $context['referer'],
            $context['accept_language'], $context['forwarded_for'], $context['server_protocol'], $context['server_port'],
            $context['session_id_hash'], $context['user_agent'], $context['browser'], $context['operating_system'],
            $context['device_type'],
        ];
        if ($hasActorType) {
            $values[] = $subject['actor_type'];
        }
        $stmt->execute($values);
    } catch (Throwable $e) {
        error_log('Login audit failure record error: ' . $e->getMessage());
    }
}

function bakery_login_audit_start(PDO $db, string $authType, array $identity): void
{
    try {
        bakery_ensure_login_audit_schema($db);
        bakery_ensure_actor_identity_schema($db);
        if (!bakery_login_audit_ready($db)) {
            return;
        }
        $context = bakery_login_audit_request_context();
        $metadata = [
            'timezone' => (string)($_SERVER['HTTP_TIMEZONE'] ?? ''),
            'started_by' => (string)($identity['started_by'] ?? 'server_login'),
        ];
        if (!empty($identity['impersonated_by_user_id'])) {
            $metadata['impersonated_by_user_id'] = (int)$identity['impersonated_by_user_id'];
            $metadata['impersonated_by'] = (string)($identity['impersonated_by'] ?? 'SFAdmin');
        }
        $actorUser = !empty($identity['user_id'])
            ? bakery_actor_user_with_bot_flag($db, [
                'id' => (int)$identity['user_id'],
                'display_name' => (string)($identity['display_name'] ?? ''),
                'role_slug' => $authType === 'customer' ? 'customer' : '',
            ])
            : null;
        $actorType = $authType === 'customer'
            ? 'customer'
            : bakery_actor_type_for_action($actorUser, (string)($actorUser['role_slug'] ?? ''), null);
        $hasActorType = function_exists('column_exists') && column_exists($db, 'login_audit', 'actor_type');
        $actorColumn = $hasActorType ? ', actor_type' : '';
        $actorPlaceholder = $hasActorType ? ', ?' : '';
        $stmt = $db->prepare(
            'INSERT INTO login_audit
             (auth_type, user_id, customer_id, principal, outcome, failure_reason, credential_method,
              credential_fingerprint, credential_suffix, login_at, last_seen_at, ip_address, request_method,
              request_uri, referer, accept_language, forwarded_for, server_protocol, server_port, session_id_hash,
              user_agent, browser, operating_system, device_type, client_metadata' . $actorColumn . ')
             VALUES (?, ?, ?, ?, \'success\', NULL, ?, ?, ?, COALESCE(?, NOW()), COALESCE(?, NOW()), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?' . $actorPlaceholder . ')'
        );
        $credential = bakery_login_audit_credential_context((string)($identity['credential_code'] ?? ''), $authType);
        $loginAt = !empty($identity['login_at'])
            ? date('Y-m-d H:i:s', (int)$identity['login_at'])
            : null;
        $values = [
            $authType === 'customer' ? 'customer' : 'staff',
            !empty($identity['user_id']) ? (int)$identity['user_id'] : null,
            !empty($identity['customer_id']) ? (int)$identity['customer_id'] : null,
            substr(trim((string)($identity['principal'] ?? 'Unknown')), 0, 255),
            $credential['method'], $credential['fingerprint'], $credential['suffix'],
            $loginAt, $loginAt,
            $context['ip_address'], $context['request_method'], $context['request_uri'], $context['referer'],
            $context['accept_language'], $context['forwarded_for'], $context['server_protocol'], $context['server_port'],
            $context['session_id_hash'], $context['user_agent'], $context['browser'], $context['operating_system'],
            $context['device_type'],
            json_encode($metadata, JSON_UNESCAPED_UNICODE),
        ];
        if ($hasActorType) {
            $values[] = $actorType;
        }
        $stmt->execute($values);
        $_SESSION['login_audit_id'] = (int)$db->lastInsertId();
        $_SESSION['login_audit_auth_type'] = $authType === 'customer' ? 'customer' : 'staff';
        $_SESSION['login_audit_meta_base'] = $metadata;
        unset($_SESSION['login_audit_last_pv']);
        bakery_login_audit_record_activity($db, (int)$_SESSION['login_audit_id'], 'session_started', [
            'page_path' => $context['request_uri'] ?? null,
        ]);
        if ($authType !== 'customer' && !empty($identity['user_id'])) {
            bakery_admin_signin_consider($db, (int)$_SESSION['login_audit_id'], (int)$identity['user_id']);
        }
        if (empty($identity['impersonated_by_user_id'])) {
            try {
                bakery_login_audit_close_older_open(
                    $db,
                    $authType === 'customer' ? 'customer' : 'staff',
                    !empty($identity['user_id']) ? (int)$identity['user_id'] : null,
                    !empty($identity['customer_id']) ? (int)$identity['customer_id'] : null,
                    (int)$_SESSION['login_audit_id']
                );
            } catch (Throwable $closeError) {
                error_log('Login audit close older sessions error: ' . $closeError->getMessage());
            }
        }
    } catch (Throwable $e) {
        error_log('Login audit start error: ' . $e->getMessage());
    }
}

function bakery_login_audit_current_id(): int
{
    return !empty($_SESSION['login_audit_id']) ? (int)$_SESSION['login_audit_id'] : 0;
}

/** Device fields the browser sends once per tab, kept in client_metadata. */
function bakery_login_audit_device_keys(): array
{
    return ['screen', 'viewport', 'platform', 'language', 'languages', 'timezone', 'device_memory', 'hardware_concurrency', 'touch_points', 'cookie_enabled', 'online', 'do_not_track', 'color_depth', 'orientation', 'vendor', 'app_version', 'connection', 'storage', 'user_agent_data'];
}

/**
 * Update the open session from a browser beacon.
 *
 * event_type decides what moves: page_view counts a page and records the
 * path; heartbeat, location and usage posts only refresh last_seen_at.
 * client_metadata changes only when device fields arrive, and keeps the
 * session-start markers (started_by, impersonation). "not_requested" never
 * overwrites a granted or denied location answer.
 */
function bakery_login_audit_touch(PDO $db, array $client = [], bool $close = false): void
{
    $id = bakery_login_audit_current_id();
    if ($id <= 0) {
        return;
    }
    try {
        bakery_ensure_login_audit_schema($db);
        if (!bakery_login_audit_ready($db)) {
            return;
        }
        $client = is_array($client) ? $client : [];
        $eventType = strtolower(trim((string)($client['event_type'] ?? '')));
        $status = strtolower(trim((string)($client['location_status'] ?? '')));
        $allowed = ['granted', 'denied', 'unavailable', 'error'];
        if (!in_array($status, $allowed, true)) {
            $status = null;
        }
        $lat = filter_var($client['gps_latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $lng = filter_var($client['gps_longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $accuracy = filter_var($client['gps_accuracy_m'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($accuracy === false) {
            $accuracy = null;
        }
        if ($status !== 'granted' || $lat === false || $lng === false) {
            $lat = $lng = null;
            if ($status === 'granted') {
                $status = 'error';
            }
        }
        $metadata = [];
        foreach (bakery_login_audit_device_keys() as $key) {
            if (isset($client[$key]) && is_scalar($client[$key]) && (string)$client[$key] !== '') {
                $metadata[$key] = substr((string)$client[$key], 0, $key === 'user_agent_data' ? 600 : 100);
            }
        }
        $metadataJson = null;
        if ($metadata) {
            $base = isset($_SESSION['login_audit_meta_base']) && is_array($_SESSION['login_audit_meta_base'])
                ? $_SESSION['login_audit_meta_base'] : [];
            $metadata = array_merge($base, $metadata);
            $metadata['last_client_update'] = date('c');
            $metadataJson = json_encode($metadata, JSON_UNESCAPED_UNICODE);
        }
        $pagePath = null;
        if (($eventType === 'page_view' || $close) && !empty($client['page_path']) && is_scalar($client['page_path'])) {
            $pagePath = substr((string)$client['page_path'], 0, 1024);
        }
        // One page load, one count. The beacon carries the page load's
        // Server-Timing token, so a second beacon with the same token is the
        // same load (a script that ran twice). A browser without the token
        // falls back to the path: a repeat within 2 seconds of the counted
        // view is dropped, and a dropped repeat does not move that window.
        $countPage = 0;
        $pageSecondsAgo = 0;
        if ($eventType === 'page_view' && $pagePath !== null) {
            $loadToken = strtolower(trim((string)(is_scalar($client['rl'] ?? null) ? $client['rl'] : '')));
            $key = preg_match('/^[0-9a-f]{12}$/', $loadToken) ? 'rl:' . $loadToken : 'path:' . $pagePath;
            $last = $_SESSION['login_audit_last_pv'] ?? null;
            $now = microtime(true);
            $duplicate = false;
            if (is_array($last) && ($last['key'] ?? '') === $key) {
                $duplicate = strpos($key, 'rl:') === 0 || ($now - (float)($last['at'] ?? 0)) < 2.0;
            }
            if ($duplicate) {
                $eventType = 'page_view_repeat';
            } else {
                $_SESSION['login_audit_last_pv'] = ['key' => $key, 'at' => $now];
                $countPage = 1;
            }
            // The beacon goes after the page has loaded; "ago" is how long
            // since the tap that opened it, so the activity row gets that time.
            if (isset($client['ago']) && is_scalar($client['ago']) && is_numeric($client['ago'])) {
                $pageSecondsAgo = intdiv(max(0, min(3600000, (int)$client['ago'])), 1000);
            }
        }
        $context = bakery_login_audit_request_context();
        if ($close) {
            $stmt = $db->prepare(
                'UPDATE login_audit
                 SET last_seen_at = NOW(), logout_at = NOW(), duration_seconds = TIMESTAMPDIFF(SECOND, login_at, NOW()),
                     client_metadata = COALESCE(?, client_metadata),
                     last_page_path = COALESCE(?, last_page_path), last_page_at = CASE WHEN ? IS NOT NULL THEN NOW() ELSE last_page_at END,
                     location_status = COALESCE(?, location_status), gps_latitude = COALESCE(?, gps_latitude),
                     gps_longitude = COALESCE(?, gps_longitude), gps_accuracy_m = COALESCE(?, gps_accuracy_m),
                     location_captured_at = CASE WHEN ? = \'granted\' THEN NOW() ELSE location_captured_at END
                 WHERE id = ? AND outcome = \'success\''
            );
            $stmt->execute([$metadataJson, $pagePath, $pagePath, $status, $lat, $lng, $accuracy, $status, $id]);
            bakery_login_audit_record_activity($db, $id, 'session_ended', [
                'page_path' => $pagePath,
                'page_title' => $client['page_title'] ?? null,
            ]);
            unset($_SESSION['login_audit_id'], $_SESSION['login_audit_auth_type'], $_SESSION['login_audit_meta_base'], $_SESSION['login_audit_last_pv']);
            return;
        }
        $stmt = $db->prepare(
            'UPDATE login_audit
             SET last_seen_at = NOW(), logout_at = NULL, duration_seconds = TIMESTAMPDIFF(SECOND, login_at, NOW()),
                 browser = COALESCE(NULLIF(?, \'Unknown browser\'), browser),
                 operating_system = COALESCE(NULLIF(?, \'Unknown OS\'), operating_system),
                 device_type = COALESCE(NULLIF(?, \'\'), device_type), client_metadata = COALESCE(?, client_metadata),
                 last_page_path = COALESCE(?, last_page_path), last_page_at = CASE WHEN ? IS NOT NULL THEN NOW() ELSE last_page_at END,
                 page_views_count = page_views_count + ?,
                 location_status = COALESCE(?, location_status), gps_latitude = COALESCE(?, gps_latitude),
                 gps_longitude = COALESCE(?, gps_longitude), gps_accuracy_m = COALESCE(?, gps_accuracy_m),
                 location_captured_at = CASE WHEN ? = \'granted\' THEN NOW() ELSE location_captured_at END
             WHERE id = ? AND outcome = \'success\''
        );
        $stmt->execute([
            $context['browser'], $context['operating_system'], $context['device_type'], $metadataJson,
            $pagePath, $pagePath, $countPage,
            $status, $lat, $lng, $accuracy, $status, $id,
        ]);
        if ($eventType === 'page_view' && $pagePath) {
            $client['choices'] = bakery_login_usage_sanitize_choices($client['usage_choices'] ?? []);
            bakery_login_audit_record_activity($db, $id, 'page_view', $client, $pageSecondsAgo);
        }
    } catch (Throwable $e) {
        error_log('Login audit touch error: ' . $e->getMessage());
    }
}


function bakery_login_audit_close(PDO $db): void
{
    bakery_login_audit_touch($db, [], true);
}

/**
 * Close open sign-in rows by setting logout_at to last_seen_at.
 * Used when a new session starts (that person's older open rows) and by
 * scripts/log_retention.php (any open row whose last_seen_at is more than
 * $staleDays old). Does not print or return row values.
 */
function bakery_login_audit_close_stale(PDO $db, int $staleDays = 1): int
{
    if (!bakery_login_audit_ready($db)) {
        return 0;
    }
    $staleDays = max(1, $staleDays);
    $stmt = $db->prepare(
        'UPDATE login_audit
         SET logout_at = COALESCE(last_seen_at, login_at),
             duration_seconds = TIMESTAMPDIFF(SECOND, login_at, COALESCE(last_seen_at, login_at))
         WHERE outcome = \'success\'
           AND logout_at IS NULL
           AND COALESCE(last_seen_at, login_at) < DATE_SUB(NOW(), INTERVAL ? DAY)'
    );
    $stmt->execute([$staleDays]);
    return $stmt->rowCount();
}

function bakery_login_audit_close_older_open(PDO $db, string $authType, ?int $userId, ?int $customerId, int $keepId): int
{
    if ($keepId <= 0 || !bakery_login_audit_ready($db)) {
        return 0;
    }
    $authType = $authType === 'customer' ? 'customer' : 'staff';
    $closed = 0;
    if ($userId !== null && $userId > 0) {
        $stmt = $db->prepare(
            'UPDATE login_audit
             SET logout_at = COALESCE(last_seen_at, login_at),
                 duration_seconds = TIMESTAMPDIFF(SECOND, login_at, COALESCE(last_seen_at, login_at))
             WHERE auth_type = ?
               AND outcome = \'success\'
               AND logout_at IS NULL
               AND user_id = ?
               AND id <> ?'
        );
        $stmt->execute([$authType, $userId, $keepId]);
        $closed += $stmt->rowCount();
    }
    if ($customerId !== null && $customerId > 0) {
        $stmt = $db->prepare(
            'UPDATE login_audit
             SET logout_at = COALESCE(last_seen_at, login_at),
                 duration_seconds = TIMESTAMPDIFF(SECOND, login_at, COALESCE(last_seen_at, login_at))
             WHERE auth_type = ?
               AND outcome = \'success\'
               AND logout_at IS NULL
               AND customer_id = ?
               AND id <> ?'
        );
        $stmt->execute([$authType, $customerId, $keepId]);
        $closed += $stmt->rowCount();
    }
    return $closed;
}
