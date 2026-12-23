<?php
/**
 * Customer notification center — characterization tests.
 *
 * Run: php tests/run_customer_notifications_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/customer_notifications.php';
require_once $root . '/includes/billing.php';
require_once $root . '/includes/payment_terms.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);
bakery_customer_notifications_ensure_schema($db);

$pass = 0;
$fail = 0;

function notify_test_assert($cond, $msg) {
    global $pass, $fail;
    if ($cond) {
        echo "PASS  $msg\n";
        $pass++;
    } else {
        echo "FAIL  $msg\n";
        $fail++;
    }
}

function notify_apply_delivery_schema(PDO $db) {
    if (bakery_customer_notice_delivery_schema_ready($db) && bakery_customer_notice_locale_column_ready($db)) {
        return;
    }
    $path = dirname(__DIR__) . '/database/schema/134_customer_notice_delivery.sql';
    $sql = is_readable($path) ? (string)file_get_contents($path) : '';
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', (string)$sql))) as $statement) {
        if ($statement === '') {
            continue;
        }
        try {
            $db->exec($statement);
        } catch (Throwable $e) {
            // Column or index already present.
        }
    }
    if (function_exists('bakery_forget_table_exists')) {
        bakery_forget_table_exists('customer_notifications');
        bakery_forget_table_exists('customer_notification_preferences');
    }
    if (function_exists('bakery_forget_column_exists')) {
        bakery_forget_column_exists('customer_notifications', 'email_attempts');
        bakery_forget_column_exists('customer_notifications', 'email_error');
        bakery_forget_column_exists('customer_notifications', 'email_status');
        bakery_forget_column_exists('customer_notification_preferences', 'locale');
    }
}

notify_apply_delivery_schema($db);

$ready = bakery_email_ready();
notify_test_assert(isset($ready['ready'], $ready['mode'], $ready['reason']), 'bakery_email_ready returns ready, mode, and reason');
notify_test_assert($ready['ready'] === false, 'default config is not ready to send email');
notify_test_assert($ready['reason'] !== '', 'unreadiness says why');
notify_test_assert(
    stripos($ready['reason'], '127.0.0.1') !== false
        || stripos($ready['reason'], 'log') !== false
        || stripos($ready['reason'], 'not set up') !== false
        || stripos($ready['reason'], 'missing') !== false,
    'reason names the default host, log mode, or missing setup'
);
notify_test_assert(!bakery_billing_email_ready(), 'billing readiness follows bakery_email_ready');

$smtpProbe = [];
$smtpCmd = 'MAIL_DRIVER=smtp SMTP_HOST=127.0.0.1 SMTP_USERNAME= SMTP_PASSWORD= php -r '
    . escapeshellarg(
        'define("ACCESS_ALLOWED", true);'
        . 'require ' . var_export($root . '/includes/config.php', true) . ';'
        . 'require ' . var_export($root . '/includes/customer_notifications.php', true) . ';'
        . '$r = bakery_email_ready();'
        . 'echo json_encode($r);'
    );
exec($smtpCmd, $smtpProbe, $smtpCode);
$smtpReady = json_decode(implode('', $smtpProbe), true);
notify_test_assert($smtpCode === 0 && is_array($smtpReady), 'smtp default-host probe ran');
notify_test_assert(empty($smtpReady['ready']), 'SMTP on 127.0.0.1 is not ready');
notify_test_assert(
    is_array($smtpReady) && stripos((string)($smtpReady['reason'] ?? ''), '127.0.0.1') !== false,
    'SMTP default-host reason names 127.0.0.1'
);

$schemaSql = (string)file_get_contents($root . '/database/schema/134_customer_notice_delivery.sql');
notify_test_assert(strpos($schemaSql, 'ADD COLUMN IF NOT EXISTS') === false, 'migration 134 does not use ADD COLUMN IF NOT EXISTS');
notify_test_assert(strpos($schemaSql, 'ADD INDEX IF NOT EXISTS') === false, 'migration 134 does not use ADD INDEX IF NOT EXISTS');
notify_test_assert(strpos($schemaSql, 'ON DUPLICATE KEY UPDATE') === false, 'migration 134 does not use ON DUPLICATE KEY UPDATE');
notify_test_assert(
    in_array('134_customer_notice_delivery', include $root . '/includes/schema_git_ids.php', true),
    'migration 134 is in the shipped id list'
);
notify_test_assert(
    bakery_customer_notice_delivery_schema_ready($db) && bakery_customer_notice_locale_column_ready($db),
    'delivery columns exist after migration 134'
);

$customerStmt = $db->query(
    "SELECT id, name FROM customers WHERE portal_enabled = 1 AND is_active = 1 LIMIT 1"
);
$customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
notify_test_assert((bool)$customer, 'portal-enabled customer exists');
if (!$customer) {
    echo "\n$pass passed, $fail failed\n";
    exit($fail > 0 ? 1 : 0);
}

$customerId = (int)$customer['id'];

// Clean test notifications for this customer.
if (table_exists($db, 'customer_notifications')) {
    $db->prepare('DELETE FROM customer_notifications WHERE customer_id = ? AND dedupe_key LIKE ?')
        ->execute([$customerId, 'test:%']);
}

$GLOBALS['bakery_customer_notice_smtp_calls'] = 0;
$GLOBALS['bakery_customer_notice_mail_handler'] = static function () {
    return true;
};

$id1 = bakery_customer_notify($db, $customerId, BAKERY_CN_ORDER_DAILY_CHANGED, 'Test title', 'Test message', [
    'dedupe_key' => 'test:notify:1',
    'link_url' => 'customer_portal.php',
]);
notify_test_assert($id1 !== null && $id1 > 0, 'creates notification');
notify_test_assert((int)$GLOBALS['bakery_customer_notice_smtp_calls'] === 0, 'creating a notice makes zero SMTP calls');
$status1 = (string)$db->query('SELECT email_status FROM customer_notifications WHERE id = ' . (int)$id1)->fetchColumn();
notify_test_assert(in_array($status1, ['queued', 'pending'], true), 'new email notice is queued, not sent');

$idDup = bakery_customer_notify($db, $customerId, BAKERY_CN_ORDER_DAILY_CHANGED, 'Dup', 'Dup', [
    'dedupe_key' => 'test:notify:1',
]);
notify_test_assert($idDup === null, 'deduplicates identical dedupe_key');

$unread = bakery_customer_notifications_unread_count($db, $customerId);
notify_test_assert($unread >= 1, 'unread count includes new notification');

notify_test_assert(
    bakery_customer_notification_mark_read($db, $customerId, (int)$id1),
    'mark single notification read'
);

$unreadAfter = bakery_customer_notifications_unread_count($db, $customerId);
notify_test_assert($unreadAfter === $unread - 1, 'unread count decreases after mark read');

$prefs = bakery_customer_notification_save_preferences($db, $customerId, [
    'delivery_email' => true,
]);
notify_test_assert(!empty($prefs['delivery_email']), 'saves notification preferences');

$list = bakery_customer_notifications_list($db, $customerId, 5, 0);
notify_test_assert(is_array($list) && count($list) >= 1, 'lists notifications for customer');

// Security: another customer cannot read/mark.
$otherStmt = $db->query(
    "SELECT id FROM customers WHERE id != {$customerId} AND is_active = 1 LIMIT 1"
);
$otherId = (int)$otherStmt->fetchColumn();
if ($otherId > 0) {
    notify_test_assert(
        !bakery_customer_notification_mark_read($db, $otherId, (int)$id1),
        'other customer cannot mark foreign notification'
    );
}

$customerRow = $db->prepare('SELECT id, name, payment_terms, email, ordering_contact_email, billing_contact_email FROM customers WHERE id = ?');
$customerRow->execute([$customerId]);
$customerFull = $customerRow->fetch(PDO::FETCH_ASSOC);

$oldTerms = (string)($customerFull['payment_terms'] ?? 'cod');
$oldEmail = $customerFull['email'];
$oldOrderEmail = $customerFull['ordering_contact_email'] ?? null;
$oldBillEmail = $customerFull['billing_contact_email'] ?? null;
$db->prepare('UPDATE customers SET email = ?, ordering_contact_email = ?, billing_contact_email = ? WHERE id = ?')
    ->execute(['notice-main-' . $customerId . '@example.invalid', 'notice-order-' . $customerId . '@example.invalid', 'notice-bill-' . $customerId . '@example.invalid', $customerId]);

$productId = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
$orderDate = '2099-11-04';
$db->prepare('DELETE FROM daily_orders WHERE customer_id = ? AND order_date = ?')->execute([$customerId, $orderDate]);
$db->prepare(
    'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, delivery_order_total, delivery_confirmed_at, delivered_pieces)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
)->execute([$customerId, $orderDate, 'delivered', 10.00, 10.00, $orderDate . ' 09:15:00', 4]);
$dailyOrderId = (int)$db->lastInsertId();
if ($productId > 0) {
    $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, delivered_quantity, unit_price, line_total)
         VALUES (?, ?, 4, 4, 2.50, 10.00)'
    )->execute([$dailyOrderId, $productId]);
}

$db->prepare('DELETE FROM customer_notifications WHERE customer_id = ? AND dedupe_key LIKE ?')
    ->execute([$customerId, 'delivery_completed:' . $dailyOrderId]);
$db->prepare('DELETE FROM customer_notifications WHERE customer_id = ? AND dedupe_key LIKE ?')
    ->execute([$customerId, 'invoice:' . $dailyOrderId]);
$db->prepare('DELETE FROM customer_notifications WHERE customer_id = ? AND dedupe_key LIKE ?')
    ->execute([$customerId, 'delivery_variance:' . $dailyOrderId]);

bakery_customer_notification_save_preferences($db, $customerId, ['delivery_email' => false]);
$GLOBALS['bakery_customer_notice_smtp_calls'] = 0;
$deliveredId = bakery_customer_notify_delivery_completed($db, $dailyOrderId);
notify_test_assert($deliveredId !== null && $deliveredId > 0, 'driver confirm writes a delivery notice');
$deliveredStatus = (string)$db->query('SELECT email_status FROM customer_notifications WHERE id = ' . (int)$deliveredId)->fetchColumn();
notify_test_assert($deliveredStatus === 'off' || $deliveredStatus === 'none', 'delivery email stays off by default preference');

$db->prepare('UPDATE customers SET payment_terms = ? WHERE id = ?')->execute(['cod', $customerId]);
$codInvoice = bakery_customer_notify_invoice_available($db, $dailyOrderId);
notify_test_assert($codInvoice === null, 'COD delivery does not create an invoice-available notice');
$db->prepare('UPDATE customers SET payment_terms = ? WHERE id = ?')->execute(['invoice', $customerId]);
$invoiceId = bakery_customer_notify_invoice_available($db, $dailyOrderId);
notify_test_assert($invoiceId !== null && $invoiceId > 0, 'invoice account gets an invoice-available notice');
$invoiceStatus = (string)$db->query('SELECT email_status FROM customer_notifications WHERE id = ' . (int)$invoiceId)->fetchColumn();
notify_test_assert($invoiceStatus === 'queued', 'invoice notice is queued');
notify_test_assert((int)$GLOBALS['bakery_customer_notice_smtp_calls'] === 0, 'driver confirm path makes zero SMTP calls');

if (bakery_customer_notice_locale_column_ready($db)) {
    $db->prepare('UPDATE customer_notification_preferences SET locale = NULL WHERE customer_id = ?')->execute([$customerId]);
}
$_SESSION['portal_customer_id'] = $customerId;
$_SESSION['locale'] = 'es';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}
$beforeOwn = (int)$db->query('SELECT COUNT(*) FROM customer_notifications WHERE customer_id = ' . (int)$customerId)->fetchColumn();
$ownEdit = bakery_customer_notify_daily_changed($db, $customerFull, $orderDate, 'Pan Dulce', 4, 6, $dailyOrderId, $productId ?: 1);
$afterOwn = (int)$db->query('SELECT COUNT(*) FROM customer_notifications WHERE customer_id = ' . (int)$customerId)->fetchColumn();
notify_test_assert($ownEdit === null && $afterOwn === $beforeOwn, 'customer own portal edit creates no notice');
$savedLocale = (string)(bakery_customer_notification_preferences($db, $customerId)['locale'] ?? '');
notify_test_assert($savedLocale === 'es', 'a portal action in Spanish saves locale es when none was saved');
unset($_SESSION['portal_customer_id']);
$_SESSION['locale'] = 'en';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}
$db->prepare('DELETE FROM customer_notifications WHERE customer_id = ? AND dedupe_key LIKE ?')
    ->execute([$customerId, 'daily:' . $dailyOrderId . ':' . ($productId ?: 1) . ':9']);
$laterStaff = bakery_customer_notify_daily_changed($db, $customerFull, $orderDate, 'Pan Dulce', 6, 9, $dailyOrderId, $productId ?: 1);
$laterTitle = (string)$db->query('SELECT title FROM customer_notifications WHERE id = ' . (int)$laterStaff)->fetchColumn();
notify_test_assert($laterStaff !== null && strpos($laterTitle, 'Pedido') !== false, 'a later staff notice is in Spanish after the portal saved es');

$staffEdit = bakery_customer_notify_daily_changed($db, $customerFull, $orderDate, 'Pan Dulce', 4, 7, $dailyOrderId, $productId ?: 1);
notify_test_assert($staffEdit !== null && $staffEdit > 0, 'staff edit to the order creates a notice');

bakery_customer_notification_save_preferences($db, $customerId, ['locale' => 'es', 'order_email' => true]);
$_SESSION['locale'] = 'en';
if (function_exists('bakery_reset_locale_cache')) {
    bakery_reset_locale_cache();
}
$db->prepare('DELETE FROM customer_notifications WHERE customer_id = ? AND dedupe_key LIKE ?')
    ->execute([$customerId, 'daily:' . $dailyOrderId . ':' . ($productId ?: 1) . ':8']);
$esId = bakery_customer_notify_daily_changed($db, $customerFull, $orderDate, 'Pan Dulce', 7, 8, $dailyOrderId, $productId ?: 1);
$esTitle = (string)$db->query('SELECT title FROM customer_notifications WHERE id = ' . (int)$esId)->fetchColumn();
notify_test_assert($esId !== null && strpos($esTitle, 'Pedido') !== false, 'locale es writes the notice in Spanish even when the admin locale is English');

$recipient = bakery_customer_notice_recipient($db, $customerId);
notify_test_assert(
    $recipient['email'] === 'notice-order-' . $customerId . '@example.invalid',
    'digest recipient prefers the ordering contact email'
);

$db->prepare('DELETE FROM customer_notifications WHERE customer_id = ? AND dedupe_key LIKE ?')
    ->execute([$customerId, 'test:digest:%']);
$digestIds = [];
for ($i = 1; $i <= 3; $i++) {
    $digestIds[] = bakery_customer_notify($db, $customerId, BAKERY_CN_ORDER_DAILY_CHANGED, 'Digest ' . $i, 'Body ' . $i, [
        'dedupe_key' => 'test:digest:' . $i,
    ]);
}
notify_test_assert(count(array_filter($digestIds)) === 3, 'three digest notices were queued');

$dry = bakery_customer_notice_send_run($db, ['send' => false]);
notify_test_assert(!empty($dry['dry_run']), 'send run defaults to dry-run');
$stillQueued = (int)$db->query(
    "SELECT COUNT(*) FROM customer_notifications WHERE customer_id = {$customerId} AND dedupe_key LIKE 'test:digest:%' AND email_status = 'queued'"
)->fetchColumn();
notify_test_assert($stillQueued === 3, 'dry-run leaves the three notices queued');

$cliOut = [];
exec(
    'DB_NAME=bakerysf_test USE_PROD_DB=false php ' . escapeshellarg($root . '/scripts/customer_notice_send.php') . ' --force --json',
    $cliOut,
    $cliCode
);
$cliJson = json_decode(implode("\n", $cliOut), true);
notify_test_assert($cliCode === 0 && is_array($cliJson) && !empty($cliJson['dry_run']), 'CLI send script defaults to dry-run');
$stillQueuedCli = (int)$db->query(
    "SELECT COUNT(*) FROM customer_notifications WHERE customer_id = {$customerId} AND dedupe_key LIKE 'test:digest:%' AND email_status = 'queued'"
)->fetchColumn();
notify_test_assert($stillQueuedCli === 3, 'CLI dry-run sends nothing');

$mailCalls = 0;
$GLOBALS['bakery_customer_notice_smtp_calls'] = 0;
$GLOBALS['bakery_customer_notice_mail_handler'] = static function () use (&$mailCalls) {
    $mailCalls++;
    return true;
};
$sentRun = bakery_customer_notice_send_run($db, ['send' => true]);
notify_test_assert($mailCalls === 1, 'three queued notices for one customer become 1 digest');
notify_test_assert((int)$sentRun['digests'] >= 1, 'send run reports at least one digest');
$sentCount = (int)$db->query(
    "SELECT COUNT(*) FROM customer_notifications WHERE customer_id = {$customerId} AND dedupe_key LIKE 'test:digest:%' AND email_status = 'sent'"
)->fetchColumn();
notify_test_assert($sentCount === 3, 'all three notices are marked sent after the digest');

$staleId = bakery_customer_notify($db, $customerId, BAKERY_CN_ORDER_DAILY_CHANGED, 'Stale', 'Old', [
    'dedupe_key' => 'test:stale:49h',
]);
$db->prepare('UPDATE customer_notifications SET created_at = DATE_SUB(NOW(), INTERVAL 49 HOUR), email_status = ? WHERE id = ?')
    ->execute(['queued', (int)$staleId]);
$mailCalls = 0;
$expireRun = bakery_customer_notice_send_run($db, ['send' => true]);
$staleStatus = (string)$db->query('SELECT email_status FROM customer_notifications WHERE id = ' . (int)$staleId)->fetchColumn();
notify_test_assert($staleStatus === 'expired', 'a notice queued 49 h ago is expired, not sent');
notify_test_assert($mailCalls === 0, 'expired notice is not mailed');
notify_test_assert((int)$expireRun['expired'] >= 1, 'send run reports the expired notice');

$failId = bakery_customer_notify($db, $customerId, BAKERY_CN_ORDER_DAILY_CHANGED, 'Fail me', 'Fail body', [
    'dedupe_key' => 'test:fail:1',
]);
$failCalls = 0;
$GLOBALS['bakery_customer_notice_mail_handler'] = static function () use (&$failCalls) {
    $failCalls++;
    throw new RuntimeException('mock mailer down');
};
$failRun = bakery_customer_notice_send_run($db, ['send' => true]);
$failRow = $db->query('SELECT email_status, email_attempts, email_error FROM customer_notifications WHERE id = ' . (int)$failId)->fetch(PDO::FETCH_ASSOC);
notify_test_assert($failCalls === 3, 'failing mailer retries 3 times');
notify_test_assert((int)($failRow['email_attempts'] ?? 0) === 3, 'three failed attempts are recorded');
notify_test_assert(strpos((string)($failRow['email_error'] ?? ''), 'mock mailer down') !== false, 'failure records the mailer error');
notify_test_assert(($failRow['email_status'] ?? '') === 'failed', 'notice is failed after 3 tries');
notify_test_assert((int)$failRun['failed'] >= 1, 'send run counts the failed digest');

$oldId = bakery_customer_notify($db, $customerId, BAKERY_CN_ORDER_DAILY_CHANGED, 'Ancient', 'Old list', [
    'dedupe_key' => 'test:old:40d',
]);
$db->prepare('UPDATE customer_notifications SET created_at = DATE_SUB(NOW(), INTERVAL 40 DAY) WHERE id = ?')->execute([(int)$oldId]);
$listRecent = bakery_customer_notifications_list($db, $customerId, 100, 0);
$listedIds = array_map(static function ($row) {
    return (int)$row['id'];
}, $listRecent);
notify_test_assert(!in_array((int)$oldId, $listedIds, true), 'portal list hides notices older than 30 days');

$pruneId = bakery_customer_notify($db, $customerId, BAKERY_CN_ORDER_DAILY_CHANGED, 'Prune me', 'Very old', [
    'dedupe_key' => 'test:prune:181d',
]);
$db->prepare('UPDATE customer_notifications SET created_at = DATE_SUB(NOW(), INTERVAL 181 DAY) WHERE id = ?')->execute([(int)$pruneId]);
$pruned = bakery_customer_notice_prune_old($db, false);
$pruneGone = $db->query('SELECT id FROM customer_notifications WHERE id = ' . (int)$pruneId)->fetchColumn();
notify_test_assert($pruned >= 1 && !$pruneGone, 'prune deletes notices older than 180 days');

$health = bakery_customer_notice_health($db);
notify_test_assert(isset($health['email']['ready'], $health['queued_7d'], $health['sms_queued']), 'health helper returns email and queue counts');

$beforeMig = bakery_customer_notification_queued_status($db);
notify_test_assert($beforeMig === 'queued', 'after migration, queued is the waiting status');

$GLOBALS['bakery_customer_notice_schema_ready_override'] = false;
$GLOBALS['bakery_customer_notice_locale_ready_override'] = false;
notify_test_assert(bakery_customer_notification_queued_status($db) === 'pending', 'before migration, waiting notices use pending');
$db->prepare('DELETE FROM customer_notifications WHERE customer_id = ? AND dedupe_key LIKE ?')->execute([$customerId, 'test:premig:%']);
$preId = bakery_customer_notify($db, $customerId, BAKERY_CN_ORDER_DAILY_CHANGED, 'Before migration', 'Still writes', [
    'dedupe_key' => 'test:premig:1',
]);
$preStatus = (string)$db->query('SELECT email_status FROM customer_notifications WHERE id = ' . (int)$preId)->fetchColumn();
notify_test_assert($preId !== null && $preStatus === 'pending', 'before migration, a notice is written as pending');
$preMail = 0;
$GLOBALS['bakery_customer_notice_mail_handler'] = static function () use (&$preMail) {
    $preMail++;
    return true;
};
bakery_customer_notice_send_run($db, ['send' => true]);
$preSent = (string)$db->query('SELECT email_status FROM customer_notifications WHERE id = ' . (int)$preId)->fetchColumn();
notify_test_assert($preMail >= 1 && $preSent === 'sent', 'before migration, the send run mails a pending notice and marks it sent');
$preStale = bakery_customer_notify($db, $customerId, BAKERY_CN_ORDER_DAILY_CHANGED, 'Old pending', 'Expire me', [
    'dedupe_key' => 'test:premig:49h',
]);
$db->prepare('UPDATE customer_notifications SET created_at = DATE_SUB(NOW(), INTERVAL 49 HOUR), email_status = ? WHERE id = ?')
    ->execute(['pending', (int)$preStale]);
bakery_customer_notice_send_run($db, ['send' => true]);
$preStaleStatus = (string)$db->query('SELECT email_status FROM customer_notifications WHERE id = ' . (int)$preStale)->fetchColumn();
notify_test_assert($preStaleStatus === 'skipped', 'before migration, a notice waiting 49 h becomes skipped');
$prePrefs = bakery_customer_notification_save_preferences($db, $customerId, ['delivery_email' => true, 'locale' => 'es']);
notify_test_assert(!empty($prePrefs['delivery_email']), 'before migration, saving preferences works without a locale column');
unset($GLOBALS['bakery_customer_notice_schema_ready_override'], $GLOBALS['bakery_customer_notice_locale_ready_override']);

$db->prepare('UPDATE customers SET payment_terms = ?, email = ?, ordering_contact_email = ?, billing_contact_email = ? WHERE id = ?')
    ->execute([$oldTerms !== '' ? $oldTerms : 'cod', $oldEmail, $oldOrderEmail, $oldBillEmail, $customerId]);
$db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$dailyOrderId]);
$db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$dailyOrderId]);
$db->prepare('DELETE FROM customer_notifications WHERE customer_id = ? AND (dedupe_key LIKE ? OR dedupe_key LIKE ? OR dedupe_key LIKE ? OR id IN (?, ?, ?, ?))')
    ->execute([
        $customerId,
        'test:%',
        'delivery_%',
        'invoice:' . $dailyOrderId,
        (int)$deliveredId,
        (int)$invoiceId,
        (int)$staffEdit,
        (int)$esId,
    ]);
unset($GLOBALS['bakery_customer_notice_mail_handler']);

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
