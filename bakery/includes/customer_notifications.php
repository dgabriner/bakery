<?php
/**
 * Customer notification center — in-app updates tied to real operational events.
 *
 * Operational timeline (operational_events) = internal audit.
 * customer_notifications = customer-appropriate subset with deduplication.
 *
 * Email is never sent on the request that creates a notice. Notices wait as
 * queued (or off) until scripts/customer_notice_send.php runs.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/brand.php';
require_once __DIR__ . '/order_goods.php';

define('BAKERY_CN_ORDER_STANDING_CHANGED', 'order_standing_changed');
define('BAKERY_CN_ORDER_DAILY_CHANGED', 'order_daily_changed');
define('BAKERY_CN_ORDER_DELIVERY_SKIPPED', 'order_delivery_skipped');
define('BAKERY_CN_ORDER_PAUSE_SCHEDULED', 'order_pause_scheduled');
define('BAKERY_CN_SERVICE_CHANGE_REQUESTED', 'service_change_requested');
define('BAKERY_CN_DELIVERY_OUT_FOR_DELIVERY', 'delivery_out_for_delivery');
define('BAKERY_CN_DELIVERY_COMPLETED', 'delivery_completed');
define('BAKERY_CN_DELIVERY_QUANTITY_VARIANCE', 'delivery_quantity_variance');
define('BAKERY_CN_BILLING_INVOICE_AVAILABLE', 'billing_invoice_available');
define('BAKERY_CN_BILLING_STATEMENT_AVAILABLE', 'billing_statement_available');
define('BAKERY_CN_SERVICE_ISSUE_SUBMITTED', 'service_issue_submitted');
define('BAKERY_CN_SERVICE_ISSUE_RESOLVED', 'service_issue_resolved');

/** Event types eligible for optional email delivery. */
function bakery_customer_notification_email_event_types() {
    return [
        BAKERY_CN_ORDER_DAILY_CHANGED,
        BAKERY_CN_ORDER_STANDING_CHANGED,
        BAKERY_CN_DELIVERY_COMPLETED,
        BAKERY_CN_DELIVERY_QUANTITY_VARIANCE,
        BAKERY_CN_BILLING_INVOICE_AVAILABLE,
        BAKERY_CN_BILLING_STATEMENT_AVAILABLE,
    ];
}

function bakery_customer_notification_category_for_event($eventType) {
    $map = [
        BAKERY_CN_ORDER_STANDING_CHANGED => 'order',
        BAKERY_CN_ORDER_DAILY_CHANGED => 'order',
        BAKERY_CN_ORDER_DELIVERY_SKIPPED => 'order',
        BAKERY_CN_ORDER_PAUSE_SCHEDULED => 'order',
        BAKERY_CN_SERVICE_CHANGE_REQUESTED => 'order',
        BAKERY_CN_DELIVERY_OUT_FOR_DELIVERY => 'delivery',
        BAKERY_CN_DELIVERY_COMPLETED => 'delivery',
        BAKERY_CN_DELIVERY_QUANTITY_VARIANCE => 'delivery',
        BAKERY_CN_BILLING_INVOICE_AVAILABLE => 'billing',
        BAKERY_CN_BILLING_STATEMENT_AVAILABLE => 'billing',
        BAKERY_CN_SERVICE_ISSUE_SUBMITTED => 'delivery',
        BAKERY_CN_SERVICE_ISSUE_RESOLVED => 'delivery',
    ];
    return $map[$eventType] ?? 'order';
}

/** Ensure notification tables exist (idempotent). */
function bakery_customer_notifications_ensure_schema(PDO $db) {
    static $done = false;
    if ($done) {
        return;
    }
    if (!function_exists('bakery_runtime_schema_ddl_allowed') || !bakery_runtime_schema_ddl_allowed()) {
        $done = true;
        return;
    }
    if (!table_exists($db, 'customer_notifications')) {
        $path = dirname(__DIR__) . '/database/schema/025_customer_notifications.sql';
        if (is_readable($path)) {
            $sql = file_get_contents($path);
            if ($sql !== false) {
                foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', $sql))) as $statement) {
                    if ($statement !== '') {
                        try {
                            $db->exec($statement);
                        } catch (Throwable $e) {
                            // Idempotent migration.
                        }
                    }
                }
            }
        }
    }
    $done = true;
}

/** True after 134_customer_notice_delivery has added the queue columns. */
function bakery_customer_notice_delivery_schema_ready(PDO $db) {
    if (array_key_exists('bakery_customer_notice_schema_ready_override', $GLOBALS)) {
        return (bool)$GLOBALS['bakery_customer_notice_schema_ready_override'];
    }
    // Cache only a ready schema. A miss must be rechecked so migration 134
    // applied later in the same process is visible.
    static $ready = false;
    if ($ready) {
        return true;
    }
    if (!table_exists($db, 'customer_notifications') || !function_exists('column_exists')) {
        return false;
    }
    if (function_exists('bakery_forget_column_exists')) {
        bakery_forget_column_exists('customer_notifications', 'email_attempts');
    }
    if (!column_exists($db, 'customer_notifications', 'email_attempts')) {
        return false;
    }
    try {
        $col = $db->query("SHOW COLUMNS FROM customer_notifications LIKE 'email_status'")->fetch(PDO::FETCH_ASSOC);
        $type = (string)($col['Type'] ?? '');
    } catch (Throwable $e) {
        return false;
    }
    $ready = stripos($type, 'queued') !== false;
    return $ready;
}

function bakery_customer_notice_locale_column_ready(PDO $db) {
    if (array_key_exists('bakery_customer_notice_locale_ready_override', $GLOBALS)) {
        return (bool)$GLOBALS['bakery_customer_notice_locale_ready_override'];
    }
    static $ready = false;
    if ($ready) {
        return true;
    }
    if (!table_exists($db, 'customer_notification_preferences') || !function_exists('column_exists')) {
        return false;
    }
    if (function_exists('bakery_forget_column_exists')) {
        bakery_forget_column_exists('customer_notification_preferences', 'locale');
    }
    $ready = column_exists($db, 'customer_notification_preferences', 'locale');
    return $ready;
}

/**
 * Load mail config, then say whether real email can leave this host.
 *
 * Ready only with a non-default SMTP host and credentials, or Gmail OAuth
 * authorized. The default 127.0.0.1 host is never treated as ready.
 *
 * @return array{ready:bool, mode:string, reason:string}
 */
function bakery_email_ready(): array {
    $config = __DIR__ . '/email_config.php';
    if (is_readable($config)) {
        require_once $config;
    }

    $driver = defined('MAIL_DRIVER') ? strtolower((string)MAIL_DRIVER) : 'log';
    if ($driver === 'log') {
        return [
            'ready' => false,
            'mode' => 'log',
            'reason' => 'Email is set to log-only, so nothing is sent.',
        ];
    }

    if ($driver === 'oauth') {
        $oauthBootstrap = __DIR__ . '/gmail_oauth.php';
        $oauthInterface = __DIR__ . '/../vendor/phpmailer/src/OAuthTokenProvider.php';
        if (is_readable($oauthBootstrap) && is_readable($oauthInterface)) {
            require_once $oauthBootstrap;
            if (class_exists('GmailOAuth', false) && GmailOAuth::isAuthorized()) {
                return ['ready' => true, 'mode' => 'oauth', 'reason' => ''];
            }
        }
        return [
            'ready' => false,
            'mode' => 'oauth',
            'reason' => 'Gmail sign-in for email is not authorized yet.',
        ];
    }

    $host = defined('SMTP_HOST') ? strtolower(trim((string)SMTP_HOST)) : '';
    $user = defined('SMTP_USERNAME') ? trim((string)SMTP_USERNAME) : '';
    $pass = defined('SMTP_PASSWORD') ? (string)SMTP_PASSWORD : '';
    $defaultHosts = ['', '127.0.0.1', 'localhost', '::1'];
    if (in_array($host, $defaultHosts, true)) {
        return [
            'ready' => false,
            'mode' => 'smtp',
            'reason' => 'Email is not set up yet. The mail host is still the default local address (127.0.0.1).',
        ];
    }
    if ($user === '' || $pass === '') {
        return [
            'ready' => false,
            'mode' => 'smtp',
            'reason' => 'Email is not set up yet. The mail username or password is missing.',
        ];
    }

    return ['ready' => true, 'mode' => 'smtp', 'reason' => ''];
}

function bakery_customer_notification_default_preferences() {
    return [
        'order_in_app' => true,
        'order_email' => true,
        'delivery_in_app' => true,
        'delivery_email' => false,
        'billing_in_app' => true,
        'billing_email' => true,
        'locale' => '',
    ];
}

function bakery_customer_notification_preferences(PDO $db, $customerId) {
    bakery_customer_notifications_ensure_schema($db);
    $defaults = bakery_customer_notification_default_preferences();
    if (!table_exists($db, 'customer_notification_preferences')) {
        return $defaults;
    }
    $localeSql = bakery_customer_notice_locale_column_ready($db) ? ', locale' : '';
    $stmt = $db->prepare(
        'SELECT order_in_app, order_email, delivery_in_app, delivery_email, billing_in_app, billing_email'
        . $localeSql
        . ' FROM customer_notification_preferences WHERE customer_id = ? LIMIT 1'
    );
    $stmt->execute([(int)$customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return $defaults;
    }
    $locale = '';
    if ($localeSql !== '') {
        $raw = strtolower(trim((string)($row['locale'] ?? '')));
        $locale = in_array($raw, ['en', 'es'], true) ? $raw : '';
    }
    return [
        'order_in_app' => (bool)(int)$row['order_in_app'],
        'order_email' => (bool)(int)$row['order_email'],
        'delivery_in_app' => (bool)(int)$row['delivery_in_app'],
        'delivery_email' => (bool)(int)$row['delivery_email'],
        'billing_in_app' => (bool)(int)$row['billing_in_app'],
        'billing_email' => (bool)(int)$row['billing_email'],
        'locale' => $locale,
    ];
}

function bakery_customer_notification_save_preferences(PDO $db, $customerId, array $prefs) {
    bakery_customer_notifications_ensure_schema($db);
    if (!table_exists($db, 'customer_notification_preferences')) {
        throw new RuntimeException('Notification preferences table not available');
    }
    $current = bakery_customer_notification_preferences($db, $customerId);
    $merged = array_merge($current, array_intersect_key($prefs, $current));
    if (array_key_exists('locale', $prefs)) {
        $raw = strtolower(trim((string)$prefs['locale']));
        $merged['locale'] = in_array($raw, ['en', 'es'], true) ? $raw : '';
    }
    $hasLocale = bakery_customer_notice_locale_column_ready($db);
    if ($hasLocale) {
        $stmt = $db->prepare(
            'INSERT INTO customer_notification_preferences
                (customer_id, order_in_app, order_email, delivery_in_app, delivery_email, billing_in_app, billing_email, locale)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                order_in_app = VALUES(order_in_app),
                order_email = VALUES(order_email),
                delivery_in_app = VALUES(delivery_in_app),
                delivery_email = VALUES(delivery_email),
                billing_in_app = VALUES(billing_in_app),
                billing_email = VALUES(billing_email),
                locale = VALUES(locale)'
        );
        $stmt->execute([
            (int)$customerId,
            $merged['order_in_app'] ? 1 : 0,
            $merged['order_email'] ? 1 : 0,
            $merged['delivery_in_app'] ? 1 : 0,
            $merged['delivery_email'] ? 1 : 0,
            $merged['billing_in_app'] ? 1 : 0,
            $merged['billing_email'] ? 1 : 0,
            $merged['locale'] !== '' ? $merged['locale'] : null,
        ]);
    } else {
        $stmt = $db->prepare(
            'INSERT INTO customer_notification_preferences
                (customer_id, order_in_app, order_email, delivery_in_app, delivery_email, billing_in_app, billing_email)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                order_in_app = VALUES(order_in_app),
                order_email = VALUES(order_email),
                delivery_in_app = VALUES(delivery_in_app),
                delivery_email = VALUES(delivery_email),
                billing_in_app = VALUES(billing_in_app),
                billing_email = VALUES(billing_email)'
        );
        $stmt->execute([
            (int)$customerId,
            $merged['order_in_app'] ? 1 : 0,
            $merged['order_email'] ? 1 : 0,
            $merged['delivery_in_app'] ? 1 : 0,
            $merged['delivery_email'] ? 1 : 0,
            $merged['billing_in_app'] ? 1 : 0,
            $merged['billing_email'] ? 1 : 0,
        ]);
    }
    return $merged;
}

function bakery_customer_notification_channel_enabled(array $prefs, $category, $channel) {
    $key = $category . '_' . $channel;
    return !empty($prefs[$key]);
}

/** Customer's own portal tap: they just did it, so no notice. */
function bakery_customer_notification_is_own_portal_action($customerId) {
    $customerId = (int)$customerId;
    if ($customerId <= 0) {
        return false;
    }
    $portalId = 0;
    if (function_exists('bakery_portal_customer_id')) {
        $portalId = (int)bakery_portal_customer_id();
    } elseif (!empty($_SESSION['portal_customer_id'])) {
        $portalId = (int)$_SESSION['portal_customer_id'];
    }
    return $portalId > 0 && $portalId === $customerId;
}

function bakery_customer_notification_own_portal_event_types() {
    return [
        BAKERY_CN_ORDER_STANDING_CHANGED,
        BAKERY_CN_ORDER_DAILY_CHANGED,
        BAKERY_CN_ORDER_DELIVERY_SKIPPED,
        BAKERY_CN_ORDER_PAUSE_SCHEDULED,
        BAKERY_CN_SERVICE_CHANGE_REQUESTED,
        BAKERY_CN_SERVICE_ISSUE_SUBMITTED,
    ];
}

/**
 * Language for a stored notice: preference locale, then the customer's
 * portal session language, then English.
 */
function bakery_customer_notification_locale_for(PDO $db, $customerId) {
    $prefs = bakery_customer_notification_preferences($db, $customerId);
    $prefLocale = strtolower(trim((string)($prefs['locale'] ?? '')));
    if (in_array($prefLocale, ['en', 'es'], true)) {
        return $prefLocale;
    }
    if (bakery_customer_notification_is_own_portal_action($customerId) && function_exists('bakery_locale')) {
        $portalLocale = bakery_locale();
        if (in_array($portalLocale, ['en', 'es'], true)) {
            if (bakery_customer_notice_locale_column_ready($db)) {
                bakery_customer_notification_save_preferences($db, $customerId, ['locale' => $portalLocale]);
            }
            return $portalLocale;
        }
    }
    return 'en';
}

/**
 * Run a notice builder in the customer's language, then restore the caller.
 *
 * @template T
 * @param callable():T $fn
 * @return T
 */
function bakery_customer_notification_with_locale(PDO $db, $customerId, callable $fn) {
    $wanted = bakery_customer_notification_locale_for($db, $customerId);
    $hadSession = isset($_SESSION) && is_array($_SESSION);
    if (!$hadSession) {
        $_SESSION = [];
    }
    $previous = $_SESSION['locale'] ?? null;
    $_SESSION['locale'] = $wanted;
    if (function_exists('bakery_reset_locale_cache')) {
        bakery_reset_locale_cache();
    }
    try {
        return $fn();
    } finally {
        if ($previous === null) {
            unset($_SESSION['locale']);
        } else {
            $_SESSION['locale'] = $previous;
        }
        if (function_exists('bakery_reset_locale_cache')) {
            bakery_reset_locale_cache();
        }
    }
}

function bakery_customer_notification_date_label($date, $withYear = false, $withWeekday = false) {
    $raw = trim((string)$date);
    if ($raw === '') {
        return '';
    }
    try {
        $moment = new DateTimeImmutable($raw);
    } catch (Throwable $e) {
        return $raw;
    }
    if (function_exists('bakery_localized_date_label')) {
        return bakery_localized_date_label($moment, $withYear, $withWeekday);
    }
    return format_date($raw, $withWeekday ? 'l M j' : ($withYear ? 'M j, Y' : 'M j'));
}

function bakery_customer_notification_queued_status(PDO $db) {
    return bakery_customer_notice_delivery_schema_ready($db) ? 'queued' : 'pending';
}

function bakery_customer_notification_off_status(PDO $db) {
    return bakery_customer_notice_delivery_schema_ready($db) ? 'off' : 'none';
}

/**
 * Create a customer notification with deduplication.
 *
 * Email is queued, never sent here.
 *
 * @return int|null Notification id when newly created, null when skipped/duplicate.
 */
function bakery_customer_notify(PDO $db, $customerId, $eventType, $title, $message, array $options = []) {
    bakery_customer_notifications_ensure_schema($db);
    if (!table_exists($db, 'customer_notifications')) {
        return null;
    }

    $customerId = (int)$customerId;
    if ($customerId <= 0 || trim((string)$title) === '' || trim((string)$message) === '') {
        return null;
    }

    if (
        empty($options['force'])
        && in_array($eventType, bakery_customer_notification_own_portal_event_types(), true)
        && bakery_customer_notification_is_own_portal_action($customerId)
    ) {
        return null;
    }

    $category = $options['category'] ?? bakery_customer_notification_category_for_event($eventType);
    $prefs = bakery_customer_notification_preferences($db, $customerId);
    $alwaysInApp = !empty($options['always_in_app']);
    $wantsInApp = $alwaysInApp || bakery_customer_notification_channel_enabled($prefs, $category, 'in_app');
    $wantsEmail = !$alwaysInApp
        && bakery_customer_notification_channel_enabled($prefs, $category, 'email')
        && in_array($eventType, bakery_customer_notification_email_event_types(), true);

    if (!$wantsInApp && !$wantsEmail) {
        return null;
    }

    $dedupeKey = trim((string)($options['dedupe_key'] ?? ''));
    if ($dedupeKey === '') {
        $dedupeKey = $eventType . ':' . (int)($options['related_entity_id'] ?? 0);
    }

    $linkUrl = isset($options['link_url']) ? trim((string)$options['link_url']) : null;
    if ($linkUrl === '') {
        $linkUrl = null;
    }
    $relatedEntityType = isset($options['related_entity_type']) ? (string)$options['related_entity_type'] : null;
    $relatedEntityId = isset($options['related_entity_id']) ? (int)$options['related_entity_id'] : null;

    if ($wantsEmail) {
        $emailStatus = bakery_customer_notification_queued_status($db);
    } elseif ($wantsInApp) {
        $emailStatus = bakery_customer_notice_delivery_schema_ready($db) ? 'off' : 'none';
    } else {
        $emailStatus = 'skipped';
    }

    $stmt = $db->prepare(
        'INSERT IGNORE INTO customer_notifications
            (customer_id, event_type, title, message, link_url, related_entity_type, related_entity_id,
             dedupe_key, email_status, read_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $readAt = $wantsInApp ? null : date('Y-m-d H:i:s');
    $stmt->execute([
        $customerId,
        $eventType,
        $title,
        $message,
        $linkUrl,
        $relatedEntityType,
        $relatedEntityId > 0 ? $relatedEntityId : null,
        $dedupeKey,
        $emailStatus,
        $readAt,
    ]);

    if ($stmt->rowCount() === 0) {
        return null;
    }

    return (int)$db->lastInsertId();
}

function bakery_customer_notifications_unread_count(PDO $db, $customerId) {
    bakery_customer_notifications_ensure_schema($db);
    if (!table_exists($db, 'customer_notifications')) {
        return 0;
    }
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM customer_notifications
         WHERE customer_id = ? AND read_at IS NULL
           AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)'
    );
    $stmt->execute([(int)$customerId]);
    return (int)$stmt->fetchColumn();
}

function bakery_customer_notifications_list(PDO $db, $customerId, $limit = 50, $offset = 0) {
    bakery_customer_notifications_ensure_schema($db);
    if (!table_exists($db, 'customer_notifications')) {
        return [];
    }
    $limit = max(1, min(100, (int)$limit));
    $offset = max(0, (int)$offset);
    $stmt = $db->prepare(
        'SELECT id, event_type, title, message, link_url, related_entity_type, related_entity_id,
                read_at, created_at
         FROM customer_notifications
         WHERE customer_id = ?
           AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
         ORDER BY created_at DESC, id DESC
         LIMIT ' . $limit . ' OFFSET ' . $offset
    );
    $stmt->execute([(int)$customerId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['is_read'] = $row['read_at'] !== null && $row['read_at'] !== '';
        $row['created_at_formatted'] = format_date($row['created_at'], 'M j, Y g:i A');
    }
    unset($row);
    return $rows;
}

function bakery_customer_notification_mark_read(PDO $db, $customerId, $notificationId) {
    bakery_customer_notifications_ensure_schema($db);
    $stmt = $db->prepare(
        'UPDATE customer_notifications SET read_at = NOW()
         WHERE id = ? AND customer_id = ? AND read_at IS NULL'
    );
    $stmt->execute([(int)$notificationId, (int)$customerId]);
    return $stmt->rowCount() > 0;
}

function bakery_customer_notifications_mark_all_read(PDO $db, $customerId) {
    bakery_customer_notifications_ensure_schema($db);
    $stmt = $db->prepare(
        'UPDATE customer_notifications SET read_at = NOW()
         WHERE customer_id = ? AND read_at IS NULL
           AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)'
    );
    $stmt->execute([(int)$customerId]);
    return $stmt->rowCount();
}

function bakery_customer_notification_get(PDO $db, $customerId, $notificationId) {
    bakery_customer_notifications_ensure_schema($db);
    $stmt = $db->prepare(
        'SELECT * FROM customer_notifications WHERE id = ? AND customer_id = ? LIMIT 1'
    );
    $stmt->execute([(int)$notificationId, (int)$customerId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** True when SMTP/OAuth mail is configured (not log-only). */
function bakery_customer_notification_email_ready() {
    $info = bakery_email_ready();
    return !empty($info['ready']);
}

/**
 * Kept for older callers. Notices no longer send on the request that wrote them.
 */
function bakery_customer_notification_try_send_email(PDO $db, $customerId, $notificationId) {
    return false;
}

/** Send a simple HTML notification email via existing PHPMailer config. */
function bakery_customer_notification_send_email_message($toEmail, $customerName, $subject, $body, $linkUrl = null) {
    if (isset($GLOBALS['bakery_customer_notice_mail_handler']) && is_callable($GLOBALS['bakery_customer_notice_mail_handler'])) {
        $GLOBALS['bakery_customer_notice_smtp_calls'] = (int)($GLOBALS['bakery_customer_notice_smtp_calls'] ?? 0) + 1;
        return (bool)call_user_func(
            $GLOBALS['bakery_customer_notice_mail_handler'],
            $toEmail,
            $customerName,
            $subject,
            $body,
            $linkUrl
        );
    }

    if (!bakery_customer_notification_email_ready()) {
        $info = bakery_email_ready();
        throw new RuntimeException($info['reason'] !== '' ? $info['reason'] : 'Email is not configured');
    }

    require_once __DIR__ . '/../vendor/phpmailer/src/PHPMailer.php';
    require_once __DIR__ . '/../vendor/phpmailer/src/SMTP.php';
    require_once __DIR__ . '/../vendor/phpmailer/src/Exception.php';
    require_once __DIR__ . '/email_config.php';

    $mailDriver = defined('MAIL_DRIVER') ? strtolower((string)MAIL_DRIVER) : 'smtp';
    if ($mailDriver === 'oauth') {
        $oauthBootstrap = __DIR__ . '/gmail_oauth.php';
        $oauthInterface = __DIR__ . '/../vendor/phpmailer/src/OAuthTokenProvider.php';
        if (is_readable($oauthBootstrap) && is_readable($oauthInterface)) {
            require_once $oauthBootstrap;
            if (class_exists('GmailOAuth', false) && GmailOAuth::isAuthorized()) {
                $html = bakery_customer_notification_email_html($customerName, $body, $linkUrl);
                return GmailOAuth::sendEmail($toEmail, $subject, $html, 'Sour Flour Bakery', []);
            }
        }
    }

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = SMTP_HOST;
    $mail->SMTPAuth = true;
    $mail->Username = SMTP_USERNAME;
    $mail->Password = SMTP_PASSWORD;
    if (strtolower((string)SMTP_ENCRYPTION) === 'ssl') {
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
    } elseif (strtolower((string)SMTP_ENCRYPTION) === 'tls') {
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    }
    $mail->Port = SMTP_PORT;
    $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
    $mail->addAddress($toEmail, $customerName);
    $mail->addReplyTo(REPLY_TO_EMAIL, REPLY_TO_NAME);
    $mail->isHTML(true);
    $mail->Subject = $subject;
    $mail->Body = bakery_customer_notification_email_html($customerName, $body, $linkUrl);
    $mail->AltBody = $body . ($linkUrl ? "\n\n" . $linkUrl : '');
    $mail->send();
    return true;
}

function bakery_customer_notification_email_html($customerName, $body, $linkUrl = null) {
    $safeName = htmlspecialchars($customerName, ENT_QUOTES, 'UTF-8');
    $safeBody = nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'));
    $logoUrl = htmlspecialchars(bakery_sour_flour_logo_url(), ENT_QUOTES, 'UTF-8');
    $linkHtml = '';
    if ($linkUrl) {
        $href = htmlspecialchars($linkUrl, ENT_QUOTES, 'UTF-8');
        if (strpos($linkUrl, 'http') !== 0 && defined('BASE_URL')) {
            $href = htmlspecialchars(rtrim(BASE_URL, '/') . '/' . ltrim($linkUrl, '/'), ENT_QUOTES, 'UTF-8');
        }
        $linkHtml = '<p style="margin-top:20px;"><a href="' . $href . '" style="color:#c84d42;">View in customer portal / Ver en el portal</a></p>';
    }
    return '<div style="font-family:sans-serif;color:#37241b;max-width:560px;">'
        . '<p style="margin:0 0 20px;"><img src="' . $logoUrl . '" alt="Sour Flour" style="display:block;height:auto;max-width:180px;width:100%;"></p>'
        . '<p>Hello ' . $safeName . ', / Hola ' . $safeName . ',</p>'
        . '<p>' . $safeBody . '</p>'
        . $linkHtml
        . '</div>';
}

/**
 * Ordering contact, then billing contact, then customers.email.
 *
 * @return array{email:string, name:string}
 */
function bakery_customer_notice_recipient(PDO $db, $customerId) {
    $fields = ['name', 'email'];
    if (function_exists('column_exists') && column_exists($db, 'customers', 'ordering_contact_email')) {
        $fields[] = 'ordering_contact_email';
    }
    if (function_exists('column_exists') && column_exists($db, 'customers', 'billing_contact_email')) {
        $fields[] = 'billing_contact_email';
    }
    $stmt = $db->prepare('SELECT ' . implode(', ', $fields) . ' FROM customers WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $candidates = [
        trim((string)($row['ordering_contact_email'] ?? '')),
        trim((string)($row['billing_contact_email'] ?? '')),
        trim((string)($row['email'] ?? '')),
    ];
    foreach ($candidates as $email) {
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['email' => $email, 'name' => (string)($row['name'] ?? '')];
        }
    }
    return ['email' => '', 'name' => (string)($row['name'] ?? '')];
}

function bakery_customer_notice_queue_statuses(PDO $db) {
    if (bakery_customer_notice_delivery_schema_ready($db)) {
        return ['queued', 'pending'];
    }
    return ['pending'];
}

/**
 * Expire queued notices older than 48 hours. Dry-run reports the count only.
 *
 * @return int
 */
function bakery_customer_notice_expire_stale(PDO $db, $dryRun = true) {
    if (!table_exists($db, 'customer_notifications')) {
        return 0;
    }
    $statuses = bakery_customer_notice_queue_statuses($db);
    $in = implode(',', array_fill(0, count($statuses), '?'));
    $countStmt = $db->prepare(
        "SELECT COUNT(*) FROM customer_notifications
         WHERE email_status IN ($in)
           AND created_at < DATE_SUB(NOW(), INTERVAL 48 HOUR)"
    );
    $countStmt->execute($statuses);
    $count = (int)$countStmt->fetchColumn();
    if ($dryRun || $count === 0) {
        return $count;
    }
    $expired = bakery_customer_notice_delivery_schema_ready($db) ? 'expired' : 'skipped';
    $upd = $db->prepare(
        "UPDATE customer_notifications
         SET email_status = ?
         WHERE email_status IN ($in)
           AND created_at < DATE_SUB(NOW(), INTERVAL 48 HOUR)"
    );
    $upd->execute(array_merge([$expired], $statuses));
    return $count;
}

/**
 * Delete notices older than 180 days. Never called from a page view.
 *
 * @return int
 */
function bakery_customer_notice_prune_old(PDO $db, $dryRun = true) {
    if (!table_exists($db, 'customer_notifications')) {
        return 0;
    }
    $count = (int)$db->query(
        "SELECT COUNT(*) FROM customer_notifications
         WHERE created_at < DATE_SUB(NOW(), INTERVAL 180 DAY)"
    )->fetchColumn();
    if ($dryRun || $count === 0) {
        return $count;
    }
    $db->exec(
        "DELETE FROM customer_notifications
         WHERE created_at < DATE_SUB(NOW(), INTERVAL 180 DAY)"
    );
    return $count;
}

function bakery_customer_notice_record_attempt(PDO $db, array $ids, $ok, $error = '') {
    if ($ids === []) {
        return;
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $hasAttempts = bakery_customer_notice_delivery_schema_ready($db);
    if ($ok) {
        $sql = "UPDATE customer_notifications
                SET email_status = 'sent', email_sent_at = NOW()"
            . ($hasAttempts ? ', email_error = NULL' : '')
            . " WHERE id IN ($placeholders)";
        $db->prepare($sql)->execute($ids);
        return;
    }
    $error = substr(trim((string)$error), 0, 255);
    if ($hasAttempts) {
        $sql = "UPDATE customer_notifications
                SET email_attempts = email_attempts + 1,
                    email_error = ?,
                    email_status = IF(email_attempts + 1 >= 3, 'failed', email_status)
                WHERE id IN ($placeholders)";
        $db->prepare($sql)->execute(array_merge([$error], $ids));
        return;
    }
    $sql = "UPDATE customer_notifications SET email_status = 'failed' WHERE id IN ($placeholders)";
    $db->prepare($sql)->execute($ids);
}

/**
 * Send one digest per customer for queued notices. Never used from a page view.
 *
 * @param array{dry_run?:bool, send?:bool, prune?:bool} $options
 * @return array<string, mixed>
 */
function bakery_customer_notice_send_run(PDO $db, array $options = []) {
    $dryRun = empty($options['send']);
    $doPrune = !empty($options['prune']);
    $result = [
        'dry_run' => $dryRun,
        'expired' => 0,
        'pruned' => 0,
        'customers' => 0,
        'notices' => 0,
        'digests' => 0,
        'failed' => 0,
        'skipped' => 0,
        'smtp_calls' => 0,
        'ready' => bakery_email_ready(),
    ];

    $result['expired'] = bakery_customer_notice_expire_stale($db, $dryRun);
    if ($doPrune) {
        $result['pruned'] = bakery_customer_notice_prune_old($db, $dryRun);
    }

    if (!table_exists($db, 'customer_notifications')) {
        return $result;
    }

    $statuses = bakery_customer_notice_queue_statuses($db);
    $in = implode(',', array_fill(0, count($statuses), '?'));
    $stmt = $db->prepare(
        "SELECT id, customer_id, title, message, link_url, created_at, email_status
         FROM customer_notifications
         WHERE email_status IN ($in)
           AND created_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR)
         ORDER BY customer_id ASC, id ASC"
    );
    $stmt->execute($statuses);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $byCustomer = [];
    foreach ($rows as $row) {
        $byCustomer[(int)$row['customer_id']][] = $row;
    }
    $result['customers'] = count($byCustomer);
    $result['notices'] = count($rows);

    $smtpBefore = (int)($GLOBALS['bakery_customer_notice_smtp_calls'] ?? 0);

    foreach ($byCustomer as $customerId => $notices) {
        $ids = array_map(static function ($row) {
            return (int)$row['id'];
        }, $notices);
        $recipient = bakery_customer_notice_recipient($db, $customerId);
        if ($recipient['email'] === '') {
            $result['skipped']++;
            if (!$dryRun) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $db->prepare(
                    "UPDATE customer_notifications SET email_status = 'skipped' WHERE id IN ($placeholders)"
                )->execute($ids);
            }
            continue;
        }

        $lines = [];
        $link = null;
        foreach ($notices as $notice) {
            $lines[] = trim((string)$notice['title']) . "\n" . trim((string)$notice['message']);
            if ($link === null && !empty($notice['link_url'])) {
                $link = (string)$notice['link_url'];
            }
        }
        $locale = bakery_customer_notification_locale_for($db, $customerId);
        $subject = $locale === 'es'
            ? 'Resumen de Sour Flour'
            : 'Sour Flour update';
        $body = implode("\n\n", $lines);

        if ($dryRun) {
            $result['digests']++;
            continue;
        }

        $hasMock = isset($GLOBALS['bakery_customer_notice_mail_handler'])
            && is_callable($GLOBALS['bakery_customer_notice_mail_handler']);
        if (!$hasMock && empty($result['ready']['ready'])) {
            $result['skipped']++;
            continue;
        }

        $sent = false;
        $lastError = '';
        $attempts = 0;
        $maxAttempts = 3;
        if (bakery_customer_notice_delivery_schema_ready($db)) {
            $attemptStmt = $db->prepare(
                'SELECT MAX(email_attempts) FROM customer_notifications WHERE id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')'
            );
            $attemptStmt->execute($ids);
            $already = (int)$attemptStmt->fetchColumn();
            $maxAttempts = max(0, 3 - $already);
        }
        if ($maxAttempts === 0) {
            bakery_customer_notice_record_attempt($db, $ids, false, 'Too many failed tries');
            $result['failed']++;
            continue;
        }
        while ($attempts < $maxAttempts && !$sent) {
            $attempts++;
            try {
                $ok = bakery_customer_notification_send_email_message(
                    $recipient['email'],
                    $recipient['name'],
                    $subject,
                    $body,
                    $link
                );
                if ($ok) {
                    $sent = true;
                } else {
                    $lastError = 'Mailer did not send';
                }
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
            }
        }
        if ($sent) {
            bakery_customer_notice_record_attempt($db, $ids, true);
            $result['digests']++;
        } else {
            for ($i = 0; $i < $attempts; $i++) {
                bakery_customer_notice_record_attempt($db, $ids, false, $lastError);
            }
            $result['failed']++;
        }
    }

    $result['smtp_calls'] = (int)($GLOBALS['bakery_customer_notice_smtp_calls'] ?? 0) - $smtpBefore;
    return $result;
}

/**
 * Health facts for the Texting Command Center card. A handful of queries, no loops.
 *
 * @return array<string, mixed>
 */
function bakery_customer_notice_health(PDO $db) {
    $email = bakery_email_ready();
    $health = [
        'email' => $email,
        'queued_7d' => 0,
        'sent_7d' => 0,
        'failed_7d' => 0,
        'expired_7d' => 0,
        'oldest_queued' => null,
        'sms_queued' => 0,
        'sms_queued_since' => null,
        'twilio_callback_seen' => false,
        'cron' => [],
    ];

    if (table_exists($db, 'customer_notifications')) {
        $stmt = $db->query(
            "SELECT email_status, COUNT(*) AS n
             FROM customer_notifications
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
             GROUP BY email_status"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $status = (string)$row['email_status'];
            $n = (int)$row['n'];
            if ($status === 'queued' || $status === 'pending') {
                $health['queued_7d'] += $n;
            } elseif ($status === 'sent') {
                $health['sent_7d'] = $n;
            } elseif ($status === 'failed') {
                $health['failed_7d'] = $n;
            } elseif ($status === 'expired') {
                $health['expired_7d'] = $n;
            }
        }
        $oldest = $db->query(
            "SELECT MIN(created_at) FROM customer_notifications
             WHERE email_status IN ('queued', 'pending')"
        )->fetchColumn();
        $health['oldest_queued'] = $oldest ? (string)$oldest : null;
    }

    if (table_exists($db, 'text_messages')) {
        $sms = $db->query(
            "SELECT COUNT(*) AS n, MIN(created_at) AS oldest
             FROM text_messages
             WHERE direction = 'outbound' AND status = 'queued'"
        )->fetch(PDO::FETCH_ASSOC);
        $health['sms_queued'] = (int)($sms['n'] ?? 0);
        $health['sms_queued_since'] = !empty($sms['oldest']) ? (string)$sms['oldest'] : null;
        $callback = (int)$db->query(
            "SELECT COUNT(*) FROM text_messages
             WHERE direction = 'outbound'
               AND status IN ('delivered', 'undelivered')"
        )->fetchColumn();
        $health['twilio_callback_seen'] = $callback > 0;
    }

    $cronNames = [
        'demand_scheduler',
        'staff_alert_digest',
        'survey_dual_open',
        'delivery_manager_suggestions',
        'log_retention',
        'customer_notice_send',
    ];
    if (!function_exists('bakery_cron_last_run')) {
        $cronFile = __DIR__ . '/cron_run.php';
        if (is_readable($cronFile)) {
            require_once $cronFile;
        }
    }
    $health['cron'] = bakery_customer_notice_cron_last_runs($db, $cronNames);

    return $health;
}

/**
 * Last run of each named cron, from one database read plus the stamp files.
 *
 * @param list<string> $names
 * @return array<string, array<string,mixed>|null>
 */
function bakery_customer_notice_cron_last_runs(PDO $db, array $names) {
    if (!function_exists('bakery_cron_read_file')) {
        $cronFile = __DIR__ . '/cron_run.php';
        if (is_readable($cronFile)) {
            require_once $cronFile;
        }
    }
    $wanted = [];
    foreach ($names as $name) {
        $wanted[function_exists('bakery_cron_normalize_name') ? bakery_cron_normalize_name((string)$name) : (string)$name] = true;
    }
    $fromDb = [];
    if (function_exists('bakery_operational_events_ready') && bakery_operational_events_ready($db)) {
        $stmt = $db->query(
            "SELECT summary, metadata, occurred_at
             FROM operational_events
             WHERE event_type = 'cron_run' AND summary LIKE 'Cron %'
             ORDER BY id DESC"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!preg_match('/^Cron\s+(\S+)\s+(\S+)/', (string)($row['summary'] ?? ''), $match)) {
                continue;
            }
            $name = function_exists('bakery_cron_normalize_name')
                ? bakery_cron_normalize_name($match[1])
                : strtolower($match[1]);
            if (!isset($wanted[$name]) || isset($fromDb[$name])) {
                continue;
            }
            $metaRaw = $row['metadata'] ?? null;
            if (is_string($metaRaw)) {
                $meta = json_decode($metaRaw, true);
            } elseif (is_array($metaRaw)) {
                $meta = $metaRaw;
            } else {
                $meta = [];
            }
            if (!is_array($meta)) {
                $meta = [];
            }
            $last = trim((string)($meta['last_run_at'] ?? ''));
            if ($last === '' && !empty($row['occurred_at'])) {
                $last = (string)$row['occurred_at'];
            }
            $fromDb[$name] = [
                'name' => $name,
                'outcome' => strtolower((string)($meta['outcome'] ?? $match[2])),
                'last_run_at' => $last,
                'meta' => $meta,
                'source' => 'database',
            ];
        }
    }
    $out = [];
    foreach ($names as $name) {
        $key = function_exists('bakery_cron_normalize_name') ? bakery_cron_normalize_name((string)$name) : (string)$name;
        $file = function_exists('bakery_cron_read_file') ? bakery_cron_read_file($key) : null;
        $dbRow = $fromDb[$key] ?? null;
        if (function_exists('bakery_cron_pick_newer')) {
            $picked = bakery_cron_pick_newer(is_array($file) ? $file : null, $dbRow);
        } else {
            $picked = $dbRow ?: (is_array($file) ? $file : null);
        }
        $out[$key] = is_array($picked) ? $picked : null;
    }
    return $out;
}

/** Show the email-readiness reason in the language of the current screen. */
function bakery_email_ready_reason_text(array $info) {
    $reason = trim((string)($info['reason'] ?? ''));
    $mode = (string)($info['mode'] ?? '');
    if (!empty($info['ready'])) {
        return '';
    }
    if ($mode === 'log' || stripos($reason, 'log-only') !== false) {
        return bakery_customer_notice_t(
            'texts.health_email_reason_log',
            'Email is set to log-only, so nothing is sent.',
            'El correo está en modo solo registro, así que no se envía nada.'
        );
    }
    if (stripos($reason, '127.0.0.1') !== false) {
        return bakery_customer_notice_t(
            'texts.health_email_reason_default_host',
            'Email is not set up yet. The mail host is still the default local address.',
            'El correo aún no está configurado. El servidor de correo sigue siendo la dirección local predeterminada.'
        );
    }
    if (stripos($reason, 'username or password') !== false) {
        return bakery_customer_notice_t(
            'texts.health_email_reason_credentials',
            'Email is not set up yet. The mail username or password is missing.',
            'El correo aún no está configurado. Falta el usuario o la contraseña del correo.'
        );
    }
    if ($mode === 'oauth' || stripos($reason, 'Gmail') !== false) {
        return bakery_customer_notice_t(
            'texts.health_email_reason_oauth',
            'Gmail sign-in for email is not authorized yet.',
            'El inicio de sesión de Gmail para el correo aún no está autorizado.'
        );
    }
    return $reason;
}

function bakery_customer_notice_t($key, $fallbackEn, $fallbackEs = '') {
    $text = function_exists('bakery_t') ? bakery_t($key) : $key;
    if ($text !== $key && $text !== '') {
        return $text;
    }
    if ($fallbackEs !== '' && function_exists('bakery_locale') && bakery_locale() === 'es') {
        return $fallbackEs;
    }
    return $fallbackEn;
}

// ── Event-specific notification builders ─────────────────────────────────────

function bakery_customer_notify_standing_changed(PDO $db, array $customer, $dayLabel, $productName, $oldQty, $newQty, $dayOfWeek, $productId) {
    if ($oldQty === $newQty) {
        return null;
    }
    return bakery_customer_notification_with_locale($db, (int)$customer['id'], static function () use ($db, $customer, $dayLabel, $productName, $oldQty, $newQty, $dayOfWeek, $productId) {
        $title = bakery_t('portal.notify_standing_title', ['day' => $dayLabel]);
        $message = bakery_t('portal.notify_standing_message', [
            'day' => $dayLabel,
            'product' => $productName,
            'old' => (int)$oldQty,
            'new' => (int)$newQty,
        ]);
        return bakery_customer_notify($db, (int)$customer['id'], BAKERY_CN_ORDER_STANDING_CHANGED, $title, $message, [
            'dedupe_key' => 'standing:' . (int)$customer['id'] . ':' . (int)$dayOfWeek . ':' . (int)$productId . ':' . (int)$newQty,
            'link_url' => 'customer_portal_regular.php',
            'related_entity_type' => 'standing_order',
            'related_entity_id' => (int)$productId,
        ]);
    });
}

function bakery_customer_notify_daily_changed(PDO $db, array $customer, $date, $productName, $oldQty, $newQty, $dailyOrderId, $productId) {
    if ($oldQty === $newQty) {
        return null;
    }
    return bakery_customer_notification_with_locale($db, (int)$customer['id'], static function () use ($db, $customer, $date, $productName, $oldQty, $newQty, $dailyOrderId, $productId) {
        $dateLabel = bakery_customer_notification_date_label($date, false, true);
        $title = bakery_t('portal.notify_daily_title', ['date' => $dateLabel]);
        $message = bakery_t('portal.notify_daily_message', [
            'date' => $dateLabel,
            'product' => $productName,
            'old' => (int)$oldQty,
            'new' => (int)$newQty,
        ]);
        $link = function_exists('bakery_portal_delivery_url')
            ? bakery_portal_delivery_url($date, $dailyOrderId)
            : 'customer_portal_delivery.php?date=' . urlencode($date);
        return bakery_customer_notify($db, (int)$customer['id'], BAKERY_CN_ORDER_DAILY_CHANGED, $title, $message, [
            'dedupe_key' => 'daily:' . (int)$dailyOrderId . ':' . (int)$productId . ':' . (int)$newQty,
            'link_url' => $link,
            'related_entity_type' => 'daily_order',
            'related_entity_id' => (int)$dailyOrderId,
        ]);
    });
}

function bakery_customer_notify_delivery_skipped(PDO $db, array $customer, $date, $dailyOrderId = null) {
    return bakery_customer_notification_with_locale($db, (int)$customer['id'], static function () use ($db, $customer, $date, $dailyOrderId) {
        $dateLabel = bakery_customer_notification_date_label($date, false, true);
        $title = bakery_t('portal.notify_skip_title', ['date' => $dateLabel]);
        $message = bakery_t('portal.notify_skip_message', ['date' => $dateLabel]);
        return bakery_customer_notify($db, (int)$customer['id'], BAKERY_CN_ORDER_DELIVERY_SKIPPED, $title, $message, [
            'dedupe_key' => 'skip:' . (int)$customer['id'] . ':' . $date,
            'link_url' => 'customer_portal_calendar.php',
            'related_entity_type' => 'daily_order',
            'related_entity_id' => $dailyOrderId ? (int)$dailyOrderId : null,
        ]);
    });
}

function bakery_customer_notify_delivery_restored(PDO $db, array $customer, $date, $dailyOrderId = null) {
    $dateLabel = format_date($date, 'l M j');
    $title = bakery_t('portal.confirm_unskipped', ['date' => $dateLabel]);
    if ($title === 'portal.confirm_unskipped') {
        $title = $dateLabel . ' restored';
    }
    $message = bakery_t('portal.notify_restore_message', ['date' => $dateLabel]);
    if ($message === 'portal.notify_restore_message') {
        $spanish = function_exists('bakery_locale') && bakery_locale() === 'es';
        $message = $spanish
            ? 'Su entrega del ' . $dateLabel . ' volvió al calendario.'
            : 'Your delivery for ' . $dateLabel . ' is back on the schedule.';
    }
    return bakery_customer_notify($db, (int)$customer['id'], BAKERY_CN_ORDER_DELIVERY_SKIPPED, $title, $message, [
        'dedupe_key' => 'unskip:' . (int)$customer['id'] . ':' . $date,
        'link_url' => 'customer_portal_calendar.php',
        'related_entity_type' => 'daily_order',
        'related_entity_id' => $dailyOrderId ? (int)$dailyOrderId : null,
    ]);
}

function bakery_customer_notify_pause_scheduled(PDO $db, array $customer, $pauseStart, $pauseEnd, $pauseId = null) {
    return bakery_customer_notification_with_locale($db, (int)$customer['id'], static function () use ($db, $customer, $pauseStart, $pauseEnd, $pauseId) {
        $startLabel = bakery_customer_notification_date_label($pauseStart, false, false);
        $endLabel = bakery_customer_notification_date_label($pauseEnd, true, false);
        $title = bakery_t('portal.notify_pause_title');
        $message = bakery_t('portal.notify_pause_message', ['start' => $startLabel, 'end' => $endLabel]);
        return bakery_customer_notify($db, (int)$customer['id'], BAKERY_CN_ORDER_PAUSE_SCHEDULED, $title, $message, [
            'dedupe_key' => 'pause:' . (int)$customer['id'] . ':' . $pauseStart . ':' . $pauseEnd,
            'link_url' => 'customer_portal_calendar.php',
            'related_entity_type' => 'delivery_pause',
            'related_entity_id' => $pauseId ? (int)$pauseId : null,
        ]);
    });
}

function bakery_customer_notify_change_requested(PDO $db, array $customer, $date, $requestId = null) {
    return bakery_customer_notification_with_locale($db, (int)$customer['id'], static function () use ($db, $customer, $date, $requestId) {
        $dateLabel = bakery_customer_notification_date_label($date, false, true);
        $title = bakery_t('portal.notify_change_request_title', ['date' => $dateLabel]);
        $message = bakery_t('portal.notify_change_request_message');
        return bakery_customer_notify($db, (int)$customer['id'], BAKERY_CN_SERVICE_CHANGE_REQUESTED, $title, $message, [
            'dedupe_key' => 'change_request:' . (int)$customer['id'] . ':' . $date . ':' . (int)$requestId,
            'link_url' => 'customer_portal_delivery.php?date=' . urlencode($date),
            'related_entity_type' => 'change_request',
            'related_entity_id' => $requestId ? (int)$requestId : null,
        ]);
    });
}

function bakery_customer_notify_out_for_delivery(PDO $db, $dailyOrderId) {
    $ctx = bakery_customer_notification_order_context($db, (int)$dailyOrderId);
    if (!$ctx) {
        return null;
    }
    if ($ctx['status'] !== 'out_for_delivery') {
        return null;
    }
    return bakery_customer_notification_with_locale($db, (int)$ctx['customer_id'], static function () use ($db, $ctx, $dailyOrderId) {
        $dateLabel = bakery_customer_notification_date_label($ctx['order_date'], false, true);
        $title = bakery_t('portal.notify_out_for_delivery_title');
        $message = bakery_t('portal.notify_out_for_delivery_message', ['date' => $dateLabel]);
        $link = function_exists('bakery_portal_delivery_url')
            ? bakery_portal_delivery_url($ctx['order_date'], (int)$dailyOrderId)
            : 'customer_portal_delivery.php?id=' . (int)$dailyOrderId;
        return bakery_customer_notify($db, (int)$ctx['customer_id'], BAKERY_CN_DELIVERY_OUT_FOR_DELIVERY, $title, $message, [
            'dedupe_key' => 'out_for_delivery:' . (int)$dailyOrderId,
            'link_url' => $link,
            'related_entity_type' => 'daily_order',
            'related_entity_id' => (int)$dailyOrderId,
        ]);
    });
}

function bakery_customer_notify_delivery_completed(PDO $db, $dailyOrderId) {
    $ctx = bakery_customer_notification_order_context($db, (int)$dailyOrderId);
    if (!$ctx || empty($ctx['delivery_confirmed_at'])) {
        return null;
    }

    return bakery_customer_notification_with_locale($db, (int)$ctx['customer_id'], static function () use ($db, $ctx, $dailyOrderId) {
        $dateLabel = bakery_customer_notification_date_label($ctx['order_date'], false, true);
        $timeLabel = bakery_locale_time(strtotime($ctx['delivery_confirmed_at']));
        $link = function_exists('bakery_portal_delivery_url')
            ? bakery_portal_delivery_url($ctx['order_date'], (int)$dailyOrderId)
            : 'customer_portal_delivery.php?id=' . (int)$dailyOrderId;

        $orderedPieces = (int)($ctx['ordered_pieces'] ?? 0);
        $deliveredPieces = (int)($ctx['delivered_pieces'] ?? 0);
        $hasVariance = $orderedPieces > 0 && $deliveredPieces > 0 && $deliveredPieces !== $orderedPieces;

        if ($hasVariance) {
            $title = bakery_t('portal.notify_delivered_variance_title');
            $message = bakery_t('portal.notify_delivered_variance_message', ['date' => $dateLabel]);
            bakery_customer_notify($db, (int)$ctx['customer_id'], BAKERY_CN_DELIVERY_QUANTITY_VARIANCE, $title, $message, [
                'dedupe_key' => 'delivery_variance:' . (int)$dailyOrderId,
                'link_url' => $link,
                'related_entity_type' => 'daily_order',
                'related_entity_id' => (int)$dailyOrderId,
            ]);
        }

        $title = bakery_t('portal.notify_delivered_title');
        $message = bakery_t('portal.notify_delivered_message', [
            'date' => $dateLabel,
            'time' => $timeLabel,
        ]);
        return bakery_customer_notify($db, (int)$ctx['customer_id'], BAKERY_CN_DELIVERY_COMPLETED, $title, $message, [
            'dedupe_key' => 'delivery_completed:' . (int)$dailyOrderId,
            'link_url' => $link,
            'related_entity_type' => 'daily_order',
            'related_entity_id' => (int)$dailyOrderId,
        ]);
    });
}

function bakery_customer_notify_invoice_available(PDO $db, $dailyOrderId) {
    $ctx = bakery_customer_notification_order_context($db, (int)$dailyOrderId);
    if (!$ctx || empty($ctx['delivery_confirmed_at'])) {
        return null;
    }
    if (!bakery_customer_notification_customer_wants_invoice_notice($db, (int)$ctx['customer_id'])) {
        return null;
    }
    return bakery_customer_notification_with_locale($db, (int)$ctx['customer_id'], static function () use ($db, $ctx, $dailyOrderId) {
        $dateLabel = bakery_customer_notification_date_label($ctx['order_date'], true, false);
        $invoiceRef = function_exists('bakery_billing_invoice_number')
            ? bakery_billing_invoice_number((int)$dailyOrderId, $ctx['order_date'])
            : ('#' . (int)$dailyOrderId);
        $title = bakery_t('portal.notify_invoice_title');
        $message = bakery_t('portal.notify_invoice_message', ['date' => $dateLabel, 'invoice' => $invoiceRef]);
        return bakery_customer_notify($db, (int)$ctx['customer_id'], BAKERY_CN_BILLING_INVOICE_AVAILABLE, $title, $message, [
            'dedupe_key' => 'invoice:' . (int)$dailyOrderId,
            'link_url' => 'customer_invoice.php?daily_order_id=' . (int)$dailyOrderId,
            'related_entity_type' => 'daily_order',
            'related_entity_id' => (int)$dailyOrderId,
        ]);
    });
}

/** Invoice notices go to invoice and check accounts, never COD. */
function bakery_customer_notification_customer_wants_invoice_notice(PDO $db, $customerId) {
    $terms = 'cod';
    if (function_exists('column_exists') && column_exists($db, 'customers', 'payment_terms')) {
        $stmt = $db->prepare('SELECT payment_terms, payment_collection FROM customers WHERE id = ? LIMIT 1');
        $stmt->execute([(int)$customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $terms = (string)($row['payment_terms'] ?? '');
        if ($terms === '') {
            $terms = (string)($row['payment_collection'] ?? 'cod');
        }
    } elseif (function_exists('column_exists') && column_exists($db, 'customers', 'payment_collection')) {
        $stmt = $db->prepare('SELECT payment_collection FROM customers WHERE id = ? LIMIT 1');
        $stmt->execute([(int)$customerId]);
        $terms = (string)$stmt->fetchColumn();
    }
    if (!function_exists('bakery_payment_terms_is_invoice_path')) {
        $path = __DIR__ . '/payment_terms.php';
        if (is_readable($path)) {
            require_once $path;
        }
    }
    if (function_exists('bakery_payment_terms_is_invoice_path')) {
        return bakery_payment_terms_is_invoice_path($terms);
    }
    $normalized = strtolower(trim($terms));
    return in_array($normalized, ['invoice', 'check', 'signature'], true);
}

function bakery_customer_notify_statement_available(PDO $db, $customerId, $statementId, $periodStart, $periodEnd) {
    return bakery_customer_notification_with_locale($db, (int)$customerId, static function () use ($db, $customerId, $statementId, $periodStart, $periodEnd) {
        $startLabel = bakery_customer_notification_date_label($periodStart, false, false);
        $endLabel = bakery_customer_notification_date_label($periodEnd, true, false);
        $title = bakery_t('portal.notify_statement_title');
        $message = bakery_t('portal.notify_statement_message', ['start' => $startLabel, 'end' => $endLabel]);
        $link = 'customer_portal_statement.php?start_date=' . urlencode($periodStart)
            . '&end_date=' . urlencode($periodEnd);
        return bakery_customer_notify($db, (int)$customerId, BAKERY_CN_BILLING_STATEMENT_AVAILABLE, $title, $message, [
            'dedupe_key' => 'statement:' . (int)$statementId,
            'link_url' => $link,
            'related_entity_type' => 'billing_statement',
            'related_entity_id' => (int)$statementId,
        ]);
    });
}

/** Notify all customers whose orders moved to out_for_delivery on a driver load. */
function bakery_customer_notify_out_for_delivery_batch(PDO $db, $driverId, $deliveryDate) {

    $stmt = $db->prepare(
        'SELECT do.id
         FROM daily_orders do
         INNER JOIN daily_order_assignments doa ON doa.daily_order_id = do.id
         WHERE doa.driver_id = ? AND doa.delivery_date = ? AND do.status = ?'
    );
    $stmt->execute([(int)$driverId, $deliveryDate, 'out_for_delivery']);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $orderId) {
        bakery_customer_notify_out_for_delivery($db, (int)$orderId);
    }
}

function bakery_customer_notify_issue_submitted(PDO $db, array $customer, $issueId, $orderDate) {
    return bakery_customer_notification_with_locale($db, (int)$customer['id'], static function () use ($db, $customer, $issueId, $orderDate) {
        $dateLabel = bakery_customer_notification_date_label($orderDate, false, true);
        $title = bakery_t('portal.notify_issue_received_title', ['date' => $dateLabel]);
        $message = bakery_t('portal.notify_issue_received_message');
        $link = 'customer_portal_issue.php?id=' . (int)$issueId;
        return bakery_customer_notify($db, (int)$customer['id'], BAKERY_CN_SERVICE_ISSUE_SUBMITTED, $title, $message, [
            'dedupe_key' => 'issue_submitted:' . (int)$issueId,
            'link_url' => $link,
            'related_entity_type' => 'delivery_issue',
            'related_entity_id' => (int)$issueId,
        ]);
    });
}

function bakery_customer_notify_issue_resolved(PDO $db, array $customer, $issueId, $resolutionNote, $orderDate) {
    return bakery_customer_notification_with_locale($db, (int)$customer['id'], static function () use ($db, $customer, $issueId, $resolutionNote, $orderDate) {
        $dateLabel = bakery_customer_notification_date_label($orderDate, false, true);
        $title = bakery_t('portal.notify_issue_resolved_title', ['date' => $dateLabel]);
        $message = $resolutionNote !== '' ? $resolutionNote : bakery_t('portal.notify_issue_resolved_message');
        $link = 'customer_portal_issue.php?id=' . (int)$issueId;
        return bakery_customer_notify($db, (int)$customer['id'], BAKERY_CN_SERVICE_ISSUE_RESOLVED, $title, $message, [
            'dedupe_key' => 'issue_resolved:' . (int)$issueId,
            'link_url' => $link,
            'related_entity_type' => 'delivery_issue',
            'related_entity_id' => (int)$issueId,
        ]);
    });
}

function bakery_customer_notification_order_context(PDO $db, $dailyOrderId) {
    $goodsSql = bakery_order_goods_only_sql($db);
    $stmt = $db->prepare(
        'SELECT do.id, do.customer_id, do.order_date, do.status,
                do.delivery_confirmed_at, do.delivered_pieces,
                (SELECT COALESCE(SUM(quantity), 0) FROM daily_order_items WHERE daily_order_id = do.id' . $goodsSql . ') AS ordered_pieces
         FROM daily_orders do
         WHERE do.id = ?
         LIMIT 1'
    );
    $stmt->execute([(int)$dailyOrderId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
