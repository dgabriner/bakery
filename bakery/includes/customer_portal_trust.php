<?php
/**
 * Customer portal remember-me devices and sign-in language.
 * Missing table: no remember-me, no error. Session sign-in still works.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

define('BAKERY_PORTAL_TRUST_COOKIE', 'bakery_portal_trusted_device');
define('BAKERY_PORTAL_TRUST_DAYS', 90);
define('BAKERY_PUBLIC_PHONE', '(415) 509-1210');
define('BAKERY_PUBLIC_PHONE_TEL', '4155091210');

function bakery_portal_trusted_devices_ready(PDO $db): bool {
    return function_exists('table_exists') && table_exists($db, 'customer_trusted_devices');
}

function bakery_portal_trust_cookie_options(int $expires): array {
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

function bakery_portal_trust_token_from_cookie(): string {
    $token = trim((string)($_COOKIE[BAKERY_PORTAL_TRUST_COOKIE] ?? ''));
    return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) ? $token : '';
}

function bakery_portal_set_trust_cookie(string $token): void {
    $_COOKIE[BAKERY_PORTAL_TRUST_COOKIE] = $token;
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    setcookie(
        BAKERY_PORTAL_TRUST_COOKIE,
        $token,
        bakery_portal_trust_cookie_options(time() + (BAKERY_PORTAL_TRUST_DAYS * 86400))
    );
}

function bakery_portal_clear_trust_cookie(): void {
    unset($_COOKIE[BAKERY_PORTAL_TRUST_COOKIE]);
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    setcookie(BAKERY_PORTAL_TRUST_COOKIE, '', bakery_portal_trust_cookie_options(time() - 3600));
}

function bakery_portal_wants_remember_device(): bool {
    if (!isset($_POST['remember_present'])) {
        return false;
    }
    return !empty($_POST['remember']);
}

/** Saved language, else the phone language, else English. */
function bakery_portal_signin_locale(): string {
    if (!empty($_SESSION['locale']) && in_array($_SESSION['locale'], ['en', 'es'], true)) {
        return (string)$_SESSION['locale'];
    }
    if (defined('BAKERY_LOCALE_COOKIE')
        && !empty($_COOKIE[BAKERY_LOCALE_COOKIE])
        && in_array($_COOKIE[BAKERY_LOCALE_COOKIE], ['en', 'es'], true)
    ) {
        return (string)$_COOKIE[BAKERY_LOCALE_COOKIE];
    }
    $accept = strtolower(trim((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')));
    if ($accept === '') {
        return 'en';
    }
    $first = trim(explode(',', $accept)[0]);
    $first = trim(explode(';', $first)[0]);
    if ($first === 'es' || strpos($first, 'es-') === 0 || strpos($first, 'es_') === 0) {
        return 'es';
    }
    return 'en';
}

function bakery_portal_apply_signin_locale(): void {
    if (!function_exists('bakery_set_locale')) {
        return;
    }
    // A signed-in staff member keeps their own language: the phone's
    // Accept-Language must never flip a staff session.
    if (!empty($_SESSION['user_id'])) {
        return;
    }
    bakery_set_locale(bakery_portal_signin_locale(), false);
}

function bakery_portal_issue_trusted_device(PDO $db, int $customerId, ?bool $remember = null): string {
    if ($remember === null) {
        $remember = bakery_portal_wants_remember_device();
    }
    if ($customerId <= 0 || !bakery_portal_trusted_devices_ready($db) || !$remember) {
        return '';
    }
    $oldToken = bakery_portal_trust_token_from_cookie();
    if ($oldToken !== '') {
        $db->prepare('UPDATE customer_trusted_devices SET revoked_at = NOW() WHERE token_hash = ? AND revoked_at IS NULL')
            ->execute([hash('sha256', $oldToken)]);
    }
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $hint = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120);
    $stmt = $db->prepare(
        'INSERT INTO customer_trusted_devices
         (customer_id, token_hash, last_seen_at, expires_at, user_agent_hint)
         VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? DAY), ?)'
    );
    $stmt->execute([
        $customerId,
        hash('sha256', $token),
        BAKERY_PORTAL_TRUST_DAYS,
        $hint !== '' ? $hint : null,
    ]);
    bakery_portal_set_trust_cookie($token);
    return $token;
}

function bakery_portal_revoke_customer_trusted_devices(PDO $db, int $customerId): void {
    if ($customerId <= 0 || !bakery_portal_trusted_devices_ready($db)) {
        return;
    }
    $db->prepare(
        'UPDATE customer_trusted_devices SET revoked_at = NOW()
         WHERE customer_id = ? AND revoked_at IS NULL'
    )->execute([$customerId]);
}

function bakery_portal_revoke_current_trusted_device(PDO $db): void {
    $token = bakery_portal_trust_token_from_cookie();
    if ($token !== '' && bakery_portal_trusted_devices_ready($db)) {
        $db->prepare(
            'UPDATE customer_trusted_devices SET revoked_at = NOW()
             WHERE token_hash = ? AND revoked_at IS NULL'
        )->execute([hash('sha256', $token)]);
    }
    bakery_portal_clear_trust_cookie();
}

/**
 * Rebuild a missing or timed-out portal session from a valid remember-me cookie.
 * Sliding 90-day expiry. Revoked, expired, or disabled-portal tokens fail closed.
 */
function bakery_portal_restore_trusted_device(?PDO $db): bool {
    if (!$db instanceof PDO || bakery_portal_customer_id() > 0) {
        return bakery_portal_customer_id() > 0;
    }
    if (!bakery_portal_trusted_devices_ready($db)) {
        return false;
    }
    $token = bakery_portal_trust_token_from_cookie();
    if ($token === '') {
        return false;
    }
    $tokenHash = hash('sha256', $token);
    $stmt = $db->prepare(
        'SELECT c.id, c.name
         FROM customer_trusted_devices d
         JOIN customers c ON c.id = d.customer_id
         WHERE d.token_hash = ?
           AND d.revoked_at IS NULL
           AND d.expires_at > NOW()
           AND c.portal_enabled = 1
           AND c.is_active = 1
         LIMIT 1'
    );
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        bakery_portal_clear_trust_cookie();
        return false;
    }
    bakery_portal_start_session($row, '', ['started_by' => 'trusted_device']);
    $db->prepare(
        'UPDATE customer_trusted_devices
         SET last_seen_at = NOW(), expires_at = DATE_ADD(NOW(), INTERVAL ? DAY)
         WHERE token_hash = ? AND revoked_at IS NULL'
    )->execute([BAKERY_PORTAL_TRUST_DAYS, $tokenHash]);
    bakery_portal_set_trust_cookie($token);
    return true;
}

