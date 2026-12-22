<?php
/** Short-lived QR invitations and 72-hour texted invites for portal sign-in. */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/customer_portal.php';

define('BAKERY_CUSTOMER_QR_TTL_MINUTES', 30);
define('BAKERY_CUSTOMER_INVITE_TTL_MINUTES', 72 * 60);

function bakery_customer_qr_schema_ready(PDO $db): bool {
    return function_exists('table_exists') && table_exists($db, 'customer_qr_login_invites');
}

function bakery_customer_qr_ttl_column_ready(PDO $db): bool {
    return bakery_customer_qr_schema_ready($db)
        && function_exists('column_exists')
        && column_exists($db, 'customer_qr_login_invites', 'ttl_minutes');
}

/** Return the first unfinished stop assigned to the driver today. */
function bakery_customer_qr_current_stop(PDO $db, int $driverId): ?array {
    if ($driverId <= 0 || !table_exists($db, 'daily_order_assignments')) {
        return null;
    }
    $today = date('Y-m-d');
    $stmt = $db->prepare(
        "SELECT c.id, c.name, c.address, doa.route_order, doa.delivery_status
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         JOIN customers c ON c.id = do.customer_id
         WHERE doa.driver_id = ? AND doa.delivery_date = ? AND do.order_date = ?
           AND COALESCE(doa.delivery_status, 'pending') NOT IN ('delivered', 'cancelled') AND c.is_active = 1
         ORDER BY COALESCE(doa.route_order, 2147483647), c.name LIMIT 1"
    );
    $stmt->execute([$driverId, $today, $today]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Turn portal access on the same way Customers does: portal_enabled on the
 * existing customer row, and portal_phone copied from phone when it is empty.
 * Does not invent a second customer writer.
 */
function bakery_customer_qr_enable_portal(PDO $db, int $customerId): void {
    bakery_ensure_portal_schema($db);
    $stmt = $db->prepare(
        'SELECT id, phone, portal_phone, portal_enabled FROM customers WHERE id = ? AND is_active = 1 LIMIT 1'
    );
    $stmt->execute([$customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Customer not found.');
    }
    $portalPhone = trim((string)($row['portal_phone'] ?? ''));
    if ($portalPhone === '') {
        $portalPhone = trim((string)($row['phone'] ?? ''));
    }
    $save = $db->prepare('UPDATE customers SET portal_enabled = 1, portal_phone = ? WHERE id = ?');
    $save->execute([$portalPhone !== '' ? $portalPhone : null, $customerId]);
}

/** Create a random invitation. Only its SHA-256 digest is stored. */
function bakery_customer_qr_create_invite(PDO $db, int $customerId, array $actor, int $ttlMinutes = BAKERY_CUSTOMER_QR_TTL_MINUTES): array {
    if (!bakery_customer_qr_schema_ready($db)) {
        throw new RuntimeException('Customer QR Login is not installed yet.');
    }
    $ttlMinutes = $ttlMinutes > 0 ? $ttlMinutes : BAKERY_CUSTOMER_QR_TTL_MINUTES;
    bakery_customer_qr_enable_portal($db, $customerId);
    $customerStmt = $db->prepare('SELECT id, name, phone, portal_phone FROM customers WHERE id = ? AND is_active = 1 LIMIT 1');
    $customerStmt->execute([$customerId]);
    $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer) {
        throw new RuntimeException('Customer not found.');
    }

    $token = bin2hex(random_bytes(24));
    $db->beginTransaction();
    try {
        $expire = $db->prepare('UPDATE customer_qr_login_invites SET expires_at = NOW() WHERE customer_id = ? AND used_at IS NULL AND expires_at > NOW()');
        $expire->execute([$customerId]);
        if (bakery_customer_qr_ttl_column_ready($db)) {
            $insert = $db->prepare(
                'INSERT INTO customer_qr_login_invites
                 (customer_id, token_hash, created_by_user_id, created_by_driver_id, expires_at, ttl_minutes)
                 VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE), ?)'
            );
            $insert->execute([
                $customerId,
                hash('sha256', $token),
                !empty($actor['id']) ? (int)$actor['id'] : null,
                !empty($actor['driver_id']) ? (int)$actor['driver_id'] : null,
                $ttlMinutes,
                $ttlMinutes,
            ]);
        } else {
            $insert = $db->prepare(
                'INSERT INTO customer_qr_login_invites
                 (customer_id, token_hash, created_by_user_id, created_by_driver_id, expires_at)
                 VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))'
            );
            $insert->execute([
                $customerId,
                hash('sha256', $token),
                !empty($actor['id']) ? (int)$actor['id'] : null,
                !empty($actor['driver_id']) ? (int)$actor['driver_id'] : null,
                $ttlMinutes,
            ]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $phone = trim((string)($customer['portal_phone'] ?: $customer['phone'] ?: ''));
    return [
        'token' => $token,
        'customer_id' => (int)$customer['id'],
        'customer_name' => (string)$customer['name'],
        'customer_phone' => $phone,
        'expires_minutes' => $ttlMinutes,
        'kind' => $ttlMinutes >= BAKERY_CUSTOMER_INVITE_TTL_MINUTES ? 'invite' : 'qr',
    ];
}

function bakery_customer_qr_find_invite(PDO $db, string $token): ?array {
    $status = bakery_customer_qr_invite_status($db, $token);
    return ($status['state'] ?? '') === 'valid' ? $status['invite'] : null;
}

/**
 * valid | used | expired | missing
 *
 * @return array{state: string, invite: ?array}
 */
function bakery_customer_qr_invite_status(PDO $db, string $token): array {
    if (!bakery_customer_qr_schema_ready($db) || !preg_match('/^[a-f0-9]{48}$/', $token)) {
        return ['state' => 'missing', 'invite' => null];
    }
    $ttlSelect = bakery_customer_qr_ttl_column_ready($db) ? ', i.ttl_minutes' : ', 30 AS ttl_minutes';
    $stmt = $db->prepare(
        'SELECT i.id AS invite_id, i.customer_id, i.expires_at, i.used_at, c.name, c.portal_code, c.portal_enabled,
                (i.expires_at <= NOW()) AS is_expired'
        . $ttlSelect .
        ' FROM customer_qr_login_invites i JOIN customers c ON c.id = i.customer_id
         WHERE i.token_hash = ? AND c.is_active = 1 LIMIT 1'
    );
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['state' => 'missing', 'invite' => null];
    }
    if (!empty($row['used_at'])) {
        return ['state' => 'used', 'invite' => $row];
    }
    if (!empty($row['is_expired'])) {
        return ['state' => 'expired', 'invite' => $row];
    }
    return ['state' => 'valid', 'invite' => $row];
}

function bakery_customer_portal_code_available(PDO $db, int $customerId, string $code): bool {
    $stmt = $db->prepare('SELECT id FROM customers WHERE portal_code = ? AND id <> ? AND is_active = 1 LIMIT 1 FOR UPDATE');
    $stmt->execute([$code, $customerId]);
    return !$stmt->fetchColumn();
}

/**
 * Active stores for the invite list: portal on/off and last successful sign-in.
 * One query. Last sign-in comes from login_audit when that table exists.
 *
 * @return list<array<string, mixed>>
 */
function bakery_customer_qr_access_list(PDO $db): array {
    $auditJoin = '';
    $auditSelect = 'NULL AS last_sign_in';
    if (function_exists('table_exists') && table_exists($db, 'login_audit')) {
        $auditSelect = 'la.last_sign_in';
        $auditJoin = "LEFT JOIN (
                SELECT customer_id, MAX(login_at) AS last_sign_in
                FROM login_audit
                WHERE auth_type = 'customer' AND outcome = 'success' AND customer_id IS NOT NULL
                GROUP BY customer_id
            ) la ON la.customer_id = c.id";
    }
    $sql = "SELECT c.id, c.name, c.address, c.phone, c.portal_phone, c.portal_enabled, {$auditSelect}
            FROM customers c
            {$auditJoin}
            WHERE c.is_active = 1
            ORDER BY c.name";
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function bakery_customer_qr_sms_href(string $phone, string $url): string {
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($digits) === 11 && $digits[0] === '1') {
        $digits = substr($digits, 1);
    }
    $body = bakery_t('qr.sms_body', ['url' => $url]);
    $target = strlen($digits) === 10 ? $digits : '';
    return 'sms:' . $target . '?body=' . rawurlencode($body);
}

/** Set a new 4-digit code from a valid invite, consume it, and sign in. */
function bakery_customer_qr_complete(PDO $db, string $token, string $code, string $confirmation = ''): array {
    $code = bakery_normalize_login_code($code);
    if ($code === '') return ['success' => false, 'error' => bakery_t('qr.error_four_digits')];

    $db->beginTransaction();
    try {
        $stmt = $db->prepare(
            'SELECT i.id AS invite_id, i.customer_id, i.used_at, i.expires_at, c.name, c.portal_code,
                    (i.expires_at <= NOW()) AS is_expired
             FROM customer_qr_login_invites i JOIN customers c ON c.id = i.customer_id
             WHERE i.token_hash = ? AND c.is_active = 1
             LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $db->rollBack();
            return ['success' => false, 'error' => bakery_t('qr.invite_missing')];
        }
        if (!empty($row['used_at'])) {
            $db->rollBack();
            return ['success' => false, 'error' => bakery_t('qr.invite_used')];
        }
        if (!empty($row['is_expired'])) {
            $db->rollBack();
            return ['success' => false, 'error' => bakery_t('qr.invite_expired')];
        }

        $customerId = (int)$row['customer_id'];
        $confirmation = bakery_normalize_login_code($confirmation);
        if ($confirmation === '' || !hash_equals($code, $confirmation)) {
            $db->rollBack();
            return ['success' => false, 'error' => bakery_t('qr.error_codes_match')];
        }
        if (!bakery_customer_portal_code_available($db, $customerId, $code)) {
            $db->rollBack();
            return ['success' => false, 'error' => bakery_t('qr.error_code_taken')];
        }
        $hashSql = '';
        $params = [$code];
        if (function_exists('column_exists') && column_exists($db, 'customers', 'portal_code_hash')) {
            $hashSql = ', portal_code_hash = ?';
            $params[] = password_hash($code, PASSWORD_DEFAULT);
        }
        $params[] = $customerId;
        $save = $db->prepare("UPDATE customers SET portal_code = ?, portal_enabled = 1{$hashSql} WHERE id = ?");
        $save->execute($params);
        $db->prepare('UPDATE customer_qr_login_invites SET used_at = NOW() WHERE id = ?')->execute([(int)$row['invite_id']]);
        $db->commit();
        bakery_portal_revoke_customer_trusted_devices($db, $customerId);
        bakery_portal_start_session(['id' => $customerId, 'name' => (string)$row['name']], $code);
        return ['success' => true, 'customer_id' => $customerId, 'customer_name' => (string)$row['name']];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
