<?php
/**
 * Service Issues requests, leftover skip stops, portal contact, and error beacon.
 * CLI / local bakerysf_test only.
 * Usage: php tests/run_service_requests_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/customer_delivery_issues.php';
require_once $root . '/includes/staff_alerts.php';
require_once $root . '/includes/client_errors.php';
ob_start();
require_once $root . '/includes/portal_header.php';
ob_end_clean();

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        echo "PASS  $msg\n";
        $pass++;
        return;
    }
    echo "FAIL  $msg\n";
    $fail++;
};

$customerId = (int)$db->query('SELECT id FROM customers WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
$driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
$assert($customerId > 0, 'A fixture customer exists');
$assert($driverId > 0, 'A fixture driver exists');

$adminStmt = $db->query(
    "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id
     WHERE u.is_active = 1 AND r.slug IN ('administrator','manager')
     ORDER BY u.id LIMIT 1"
);
$adminId = (int)($adminStmt ? $adminStmt->fetchColumn() : 0);
$assert($adminId > 0, 'A manager or administrator exists');
$adminUser = ['id' => $adminId, 'role_slug' => 'manager', 'display_name' => 'Manager'];

$skipDate = date('Y-m-d', strtotime('+7 days'));
$emptyDate = date('Y-m-d', strtotime('+8 days'));
$requestDate = date('Y-m-d', strtotime('+5 days'));

$createdOrderIds = [];
$createdSkipIds = [];
$createdPauseIds = [];
$createdRequestIds = [];
$createdNoticeKeys = [];

$cleanup = static function () use ($db, &$createdOrderIds, &$createdSkipIds, &$createdPauseIds, &$createdRequestIds, &$createdNoticeKeys, $customerId): void {
    foreach ($createdNoticeKeys as $key) {
        $db->prepare('DELETE FROM customer_notifications WHERE customer_id = ? AND dedupe_key = ?')
            ->execute([$customerId, $key]);
    }
    foreach ($createdRequestIds as $id) {
        $db->prepare('DELETE FROM customer_change_requests WHERE id = ?')->execute([(int)$id]);
    }
    foreach ($createdSkipIds as $id) {
        $db->prepare('DELETE FROM customer_delivery_skips WHERE id = ?')->execute([(int)$id]);
    }
    foreach ($createdPauseIds as $id) {
        $db->prepare('DELETE FROM customer_delivery_pauses WHERE id = ?')->execute([(int)$id]);
    }
    foreach ($createdOrderIds as $id) {
        $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([(int)$id]);
        $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([(int)$id]);
    }
};

$insertOwnedStop = static function (string $date) use ($db, $customerId, $driverId, &$createdOrderIds): int {
    $taken = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ? LIMIT 1');
    $taken->execute([$customerId, $date]);
    if ((int)$taken->fetchColumn() > 0) {
        throw new RuntimeException('Test date already has a daily order: ' . $date);
    }
    $db->prepare(
        "INSERT INTO daily_orders (customer_id, order_date, status, total_amount)
         VALUES (?, ?, 'pending', 0)"
    )->execute([$customerId, $date]);
    $orderId = (int)$db->lastInsertId();
    $createdOrderIds[] = $orderId;
    $routeOrder = 9000 + ($orderId % 500);
    $db->prepare(
        "INSERT INTO daily_order_assignments
            (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, ?, 'pending')"
    )->execute([$orderId, $driverId, $date, $routeOrder]);
    return $orderId;
};

try {
    // ── Change request appears, Done writes one notice, then it is closed ──
    $insertRequest = $db->prepare(
        'INSERT INTO customer_change_requests
            (customer_id, order_date, daily_order_id, request_type, message, status, metadata)
         VALUES (?, ?, NULL, \'delivery_change\', ?, \'pending\', ?)'
    );
    $insertRequest->execute([
        $customerId,
        $requestDate,
        'Please add two more conchas',
        json_encode(['requested_at' => date('c')], JSON_UNESCAPED_UNICODE),
    ]);
    $requestId = (int)$db->lastInsertId();
    $createdRequestIds[] = $requestId;
    $createdNoticeKeys[] = 'change_request_done:' . $requestId;

    $listed = bakery_change_requests_manager_list($db, ['status' => 'open', 'limit' => 100]);
    $found = null;
    foreach ($listed as $row) {
        if ((int)$row['id'] === $requestId) {
            $found = $row;
            break;
        }
    }
    $assert(is_array($found), 'A pending change request appears in the open list');
    $assert(($found['message'] ?? '') === 'Please add two more conchas', 'The list shows what the store asked');
    $openBefore = bakery_change_requests_open_count($db);
    $assert($openBefore >= 1, 'Open request count includes the new request');

    $closed = bakery_change_request_close($db, $requestId, 'done', 'Added the extra pieces', $adminId);
    $assert(($closed['status'] ?? '') === 'resolved', 'Done marks the request resolved');
    $assert(($closed['is_open'] ?? true) === false, 'A resolved request is no longer open');

    $noticeStmt = $db->prepare(
        'SELECT COUNT(*) FROM customer_notifications WHERE customer_id = ? AND dedupe_key = ?'
    );
    $noticeStmt->execute([$customerId, 'change_request_done:' . $requestId]);
    $assert((int)$noticeStmt->fetchColumn() === 1, 'Done writes exactly one customer notice');
    $noticeTextStmt = $db->prepare(
        'SELECT title, message FROM customer_notifications WHERE customer_id = ? AND dedupe_key = ? LIMIT 1'
    );
    $noticeTextStmt->execute([$customerId, 'change_request_done:' . $requestId]);
    $noticeRow = $noticeTextStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $noticeTitle = (string)($noticeRow['title'] ?? '');
    $noticeMessage = (string)($noticeRow['message'] ?? '');
    $expectedDate = bakery_service_issues_date_label($requestDate, true, false);
    $assert($noticeTitle !== '' && strpos($noticeTitle, 'portal.notify_change_done_title') === false, 'Done notice title is not a raw language key');
    $assert(strpos($noticeTitle, $expectedDate) !== false, 'Done notice date uses the localized date label');
    $assert($noticeMessage !== '' && strpos($noticeMessage, 'portal.notify_change_done_message') === false, 'Done notice message is not a raw language key');

    $openAfter = bakery_change_requests_open_count($db);
    $assert($openAfter === $openBefore - 1, 'Done drops the open request count by one');

    $listedAfter = bakery_change_requests_manager_list($db, ['status' => 'open', 'limit' => 100]);
    $stillOpen = false;
    foreach ($listedAfter as $row) {
        if ((int)$row['id'] === $requestId) {
            $stillOpen = true;
        }
    }
    $assert(!$stillOpen, 'A done request no longer appears in the open list');

    $secondCloseFailed = false;
    try {
        bakery_change_request_close($db, $requestId, 'done', '', $adminId);
    } catch (Throwable $e) {
        $secondCloseFailed = true;
    }
    $noticeStmt->execute([$customerId, 'change_request_done:' . $requestId]);
    $assert($secondCloseFailed, 'Closing the same request twice is refused');
    $assert((int)$noticeStmt->fetchColumn() === 1, 'A second Done does not write another notice');

    $beforeSummary = bakery_staff_alerts_change_requests($db, date('Y-m-d'));
    $beforeWaiting = isset($beforeSummary[0]['count']) ? (int)$beforeSummary[0]['count'] : 0;

    $summaryIds = [];
    for ($i = 0; $i < 3; $i++) {
        $insertRequest->execute([
            $customerId,
            $requestDate,
            'Summary request ' . $i,
            json_encode(['requested_at' => date('c')], JSON_UNESCAPED_UNICODE),
        ]);
        $newId = (int)$db->lastInsertId();
        $summaryIds[] = $newId;
        $createdRequestIds[] = $newId;
    }
    $summaryAlerts = bakery_staff_alerts_change_requests($db, date('Y-m-d'));
    $assert(count($summaryAlerts) === 1, 'Three open requests produce exactly one bell alert');
    $assert($beforeWaiting === 0, 'No other recent open requests are waiting before the three test requests');
    $assert((int)($summaryAlerts[0]['count'] ?? 0) === 3, 'The summary alert count is 3');
    $assert(($summaryAlerts[0]['href'] ?? '') !== '' && strpos((string)$summaryAlerts[0]['href'], 'view=requests') !== false, 'The summary alert opens the Requests tab');
    $assert(strpos((string)($summaryAlerts[0]['title'] ?? ''), 'alerts.change_requests_title') === false, 'The summary alert title is not a raw language key');

    $oldDate = date('Y-m-d', strtotime('-40 days'));
    $insertRequest->execute([
        $customerId,
        $oldDate,
        'Old request from last month',
        json_encode(['requested_at' => date('c')], JSON_UNESCAPED_UNICODE),
    ]);
    $createdRequestIds[] = (int)$db->lastInsertId();
    $afterOld = bakery_staff_alerts_change_requests($db, date('Y-m-d'));
    $assert(count($afterOld) === 1 && (int)($afterOld[0]['count'] ?? 0) === 3, 'A request for last month adds nothing to the bell');

    foreach ($summaryIds as $summaryId) {
        bakery_change_request_close($db, $summaryId, 'done', '', $adminId);
        $createdNoticeKeys[] = 'change_request_done:' . $summaryId;
    }

    // Can't do it: empty reason refused, then one notice and declined.
    $insertRequest->execute([
        $customerId,
        $requestDate,
        'Please skip the bolillos',
        json_encode(['requested_at' => date('c')], JSON_UNESCAPED_UNICODE),
    ]);
    $declineId = (int)$db->lastInsertId();
    $createdRequestIds[] = $declineId;
    $createdNoticeKeys[] = 'change_request_declined:' . $declineId;
    $emptyReasonRefused = false;
    try {
        bakery_change_request_close($db, $declineId, 'declined', '', $adminId);
    } catch (Throwable $e) {
        $emptyReasonRefused = true;
    }
    $assert($emptyReasonRefused, 'Can\'t do it refuses an empty reason');
    $declined = bakery_change_request_close($db, $declineId, 'declined', 'Too late for that change', $adminId);
    $assert(($declined['status'] ?? '') === 'declined', 'Can\'t do it marks the request declined');
    $noticeStmt->execute([$customerId, 'change_request_declined:' . $declineId]);
    $assert((int)$noticeStmt->fetchColumn() === 1, 'Can\'t do it writes exactly one customer notice');
    $noticeTextStmt->execute([$customerId, 'change_request_declined:' . $declineId]);
    $declinedNotice = $noticeTextStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $assert(strpos((string)($declinedNotice['title'] ?? ''), 'portal.notify_change_declined_title') === false, 'Can\'t do it notice title is not a raw language key');

    // ── Skip with a route stop raises one alert; Remove stop clears it ──
    $otherBeforeStmt = $db->prepare(
        "SELECT COUNT(*) FROM daily_order_assignments
         WHERE driver_id = ? AND delivery_date = ? AND delivery_status = 'pending'"
    );
    $otherBeforeStmt->execute([$driverId, $skipDate]);
    $otherPendingBefore = (int)$otherBeforeStmt->fetchColumn();

    $skipOrderId = $insertOwnedStop($skipDate);

    $db->prepare('DELETE FROM customer_delivery_skips WHERE customer_id = ? AND skip_date = ?')
        ->execute([$customerId, $skipDate]);
    $db->prepare(
        'INSERT INTO customer_delivery_skips (customer_id, skip_date, note) VALUES (?, ?, ?)'
    )->execute([$customerId, $skipDate, 'service request test skip']);
    $createdSkipIds[] = (int)$db->lastInsertId();

    $skipAlerts = bakery_staff_alerts_portal_skip_stops($db, date('Y-m-d'));
    $matching = [];
    foreach ($skipAlerts as $alert) {
        if ((int)($alert['daily_order_id'] ?? 0) === $skipOrderId) {
            $matching[] = $alert;
        }
    }
    $assert(count($matching) === 1, 'A skip on a date with a route stop raises exactly one alert');
    $assert(($matching[0]['action'] ?? '') === 'remove_stop', 'The skip alert carries a Remove stop action');
    $skipDay = bakery_service_issues_date_label($skipDate, true, false);
    $assert(strpos((string)($matching[0]['title'] ?? ''), $skipDay) !== false, 'The skip alert date uses the localized date label');
    $assert(strpos((string)($matching[0]['title'] ?? ''), 'alerts.portal_skip_title') === false, 'The skip alert title is not a raw language key');

    bakery_portal_skip_remove_stop($db, $skipOrderId);
    $statusStmt = $db->prepare(
        'SELECT delivery_status FROM daily_order_assignments WHERE daily_order_id = ? ORDER BY id DESC LIMIT 1'
    );
    $statusStmt->execute([$skipOrderId]);
    $assert((string)$statusStmt->fetchColumn() === 'cancelled', 'Remove stop cancels that one assignment');

    $afterRemove = bakery_staff_alerts_portal_skip_stops($db, date('Y-m-d'));
    $stillAlerting = false;
    foreach ($afterRemove as $alert) {
        if ((int)($alert['daily_order_id'] ?? 0) === $skipOrderId) {
            $stillAlerting = true;
        }
    }
    $assert(!$stillAlerting, 'After Remove stop the skip alert clears');

    $otherAfterStmt = $db->prepare(
        "SELECT COUNT(*) FROM daily_order_assignments
         WHERE daily_order_id <> ? AND driver_id = ? AND delivery_date = ? AND delivery_status = 'pending'"
    );
    $otherAfterStmt->execute([$skipOrderId, $driverId, $skipDate]);
    $assert((int)$otherAfterStmt->fetchColumn() === $otherPendingBefore, 'Remove stop leaves other pending stops for that driver and date unchanged');

    // Skip on a date with no stop raises none.
    $db->prepare('DELETE FROM customer_delivery_skips WHERE customer_id = ? AND skip_date = ?')
        ->execute([$customerId, $emptyDate]);
    $db->prepare(
        'INSERT INTO customer_delivery_skips (customer_id, skip_date, note) VALUES (?, ?, ?)'
    )->execute([$customerId, $emptyDate, 'skip with no stop']);
    $createdSkipIds[] = (int)$db->lastInsertId();
    $noStopAlerts = bakery_staff_alerts_portal_skip_stops($db, date('Y-m-d'));
    $emptyDateAlert = false;
    foreach ($noStopAlerts as $alert) {
        if (($alert['date'] ?? '') === $emptyDate) {
            $emptyDateAlert = true;
        }
    }
    $assert(!$emptyDateAlert, 'A skip on a date with no route stop raises no alert');

    // Pause on a date with a route stop raises exactly one alert.
    $pauseDate = date('Y-m-d', strtotime('+9 days'));
    $pauseOrderId = $insertOwnedStop($pauseDate);
    $db->prepare(
        'INSERT INTO customer_delivery_pauses (customer_id, pause_start, pause_end, note) VALUES (?, ?, ?, ?)'
    )->execute([$customerId, $pauseDate, $pauseDate, 'service request test pause']);
    $createdPauseIds[] = (int)$db->lastInsertId();
    $pauseAlerts = bakery_staff_alerts_portal_skip_stops($db, date('Y-m-d'));
    $pauseMatching = [];
    foreach ($pauseAlerts as $alert) {
        if ((int)($alert['daily_order_id'] ?? 0) === $pauseOrderId) {
            $pauseMatching[] = $alert;
        }
    }
    $assert(count($pauseMatching) === 1, 'A pause on a date with a route stop raises exactly one alert');
    $pauseDay = bakery_service_issues_date_label($pauseDate, true, false);
    $assert(strpos((string)($pauseMatching[0]['title'] ?? ''), $pauseDay) !== false, 'The pause alert date uses the localized date label');

    // ── Portal contact snippet: hidden, text-only, and shown ──
    $GLOBALS['bakery_portal_staff_phone_override'] = '';
    $GLOBALS['bakery_portal_text_phone_override'] = '';
    $assert(bakery_portal_contact_links_html(true) === '', 'Contact links hide when no staffed line or text number is configured');
    $GLOBALS['bakery_portal_staff_phone_override'] = '';
    $GLOBALS['bakery_portal_text_phone_override'] = '+15555550199';
    $textOnly = bakery_portal_contact_links_html(true);
    $assert(strpos($textOnly, 'sms:+15555550199') !== false, 'Text stays shown when no staffed line is configured');
    $assert(strpos($textOnly, 'tel:') === false, 'Call stays hidden when no staffed line is configured');
    $GLOBALS['bakery_portal_staff_phone_override'] = '+15555550100';
    $GLOBALS['bakery_portal_text_phone_override'] = '+15555550199';
    $snippet = bakery_portal_contact_links_html(true);
    $assert(strpos($snippet, 'tel:+15555550100') !== false, 'Call uses the staffed line');
    $assert(strpos($snippet, 'sms:+15555550199') !== false, 'Text uses the Twilio number');
    $assert(strpos($snippet, 'tel:+15555550199') === false, 'Call does not dial the texting number');
    $assert(strpos($snippet, 'portal.contact_call') === false && strpos($snippet, 'portal.contact_text') === false, 'Call and Text labels are not raw language keys');
    unset($GLOBALS['bakery_portal_staff_phone_override'], $GLOBALS['bakery_portal_text_phone_override']);
    $headerSrc = (string)file_get_contents($root . '/includes/portal_header.php');
    $assert(strpos($headerSrc, 'bakery_portal_contact_links_html') !== false, 'Header file defines the reusable contact snippet');
    $assert(strpos($headerSrc, 'portal.contact_call') !== false && strpos($headerSrc, 'portal.contact_text') !== false, 'Header offers Call and Text links');
    $assert(strpos($headerSrc, 'BAKERY_STAFF_PHONE') !== false, 'Call reads the staffed phone config value');

    // ── Beacon script, portal load, endpoint accepts area=portal ──
    $beaconPath = $root . '/includes/portal_error_beacon.js';
    $assert(is_readable($beaconPath), 'Portal error beacon script exists');
    $beaconSrc = (string)file_get_contents($beaconPath);
    $assert(strpos($beaconSrc, "area', 'portal'") !== false || strpos($beaconSrc, 'area=portal') !== false || strpos($beaconSrc, "set('area', 'portal')") !== false, 'Beacon posts area=portal');
    $assert(strpos($beaconSrc, 'unhandledrejection') !== false, 'Beacon listens for unhandled promise rejections');
    $assert(strpos($beaconSrc, 'MAX_PER_PAGE = 5') !== false, 'Beacon rate-limits to 5 reports per page view');
    $assert(strpos($beaconSrc, 'client_error_api.php') !== false, 'Beacon posts to the existing client-error endpoint');

    $stylesSrc = (string)file_get_contents($root . '/includes/portal_styles.php');
    $assert(strpos($stylesSrc, 'portal_error_beacon.js') !== false, 'Portal styles load the error beacon');
    $portalPage = (string)file_get_contents($root . '/customer_portal.php');
    $assert(strpos($portalPage, 'portal_styles.php') !== false, 'A portal page loads portal styles');

    $apiSrc = (string)file_get_contents($root . '/client_error_api.php');
    $assert(strpos($apiSrc, 'bakery_client_error_record') !== false, 'Client-error endpoint records beacons');
    bakery_client_errors_ensure($db);
    $beaconId = bakery_client_error_record($db, [
        'user_id' => null,
        'kind' => 'error',
        'message' => 'portal area beacon',
        'page_path' => '/customer_portal.php',
        'build_id' => 'portal',
    ]);
    $assert($beaconId > 0, 'Endpoint helper accepts a portal page beacon');
    $db->prepare('DELETE FROM client_errors WHERE id = ?')->execute([$beaconId]);

    $pageSrc = (string)file_get_contents($root . '/service_issues.php');
    $assert(strpos($pageSrc, 'view=requests') !== false, 'Service Issues has a Requests view');
    $assert(strpos($pageSrc, 'request_done') !== false && strpos($pageSrc, 'request_decline') !== false, 'Requests can be marked Done or Can\'t do it');
    $apiPage = (string)file_get_contents($root . '/service_issues_api.php');
    $assert(strpos($apiPage, 'bakery_require_csrf') !== false, 'Service Issues API still requires CSRF');
    $assert(strpos($apiPage, 'remove_stop') !== false, 'Service Issues API can remove a leftover stop');

    $recentOpen = [
        'status' => 'pending',
        'order_date' => $requestDate,
        'created_at' => date('Y-m-d H:i:s'),
    ];
    $assert(bakery_change_request_needs_staff_alert($recentOpen, date('Y-m-d')) === true, 'Without the cut-off helper, a recent open request still alerts');
    $oldOpen = $recentOpen;
    $oldOpen['order_date'] = date('Y-m-d', strtotime('-40 days'));
    $assert(bakery_change_request_needs_staff_alert($oldOpen, date('Y-m-d')) === false, 'A last-month request does not alert');

    if (!function_exists('bakery_portal_order_cutoff')) {
        function bakery_portal_order_cutoff(string $deliveryDate): DateTimeImmutable
        {
            unset($deliveryDate);
            return $GLOBALS['bakery_test_order_cutoff'] ?? new DateTimeImmutable('-1 hour');
        }
    }
    $GLOBALS['bakery_test_order_cutoff'] = new DateTimeImmutable('-1 hour');
    $afterCutoff = $recentOpen;
    $afterCutoff['created_at'] = date('Y-m-d H:i:s');
    $assert(bakery_change_request_needs_staff_alert($afterCutoff, date('Y-m-d')) === true, 'A request created after the cut-off alerts');
    $beforeCutoff = $recentOpen;
    $beforeCutoff['created_at'] = date('Y-m-d H:i:s', strtotime('-2 hours'));
    $assert(bakery_change_request_needs_staff_alert($beforeCutoff, date('Y-m-d')) === false, 'A request created before the cut-off does not alert');

    $insertRequest->execute([
        $customerId,
        $requestDate,
        'Spanish notice request',
        json_encode(['requested_at' => date('c')], JSON_UNESCAPED_UNICODE),
    ]);
    $spanishId = (int)$db->lastInsertId();
    $createdRequestIds[] = $spanishId;
    $createdNoticeKeys[] = 'change_request_done:' . $spanishId;
    $previousLocale = $_SESSION['locale'] ?? null;
    $_SESSION['locale'] = 'es';
    if (function_exists('bakery_locale')) {
        bakery_locale(true);
    }
    // Store notices follow the store's saved language when loop 04 is merged.
    $savedNoticeLocale = false;
    if (function_exists('bakery_customer_notification_save_preferences')
        && function_exists('bakery_customer_notice_locale_column_ready')
        && bakery_customer_notice_locale_column_ready($db)
    ) {
        $prevLocaleStmt = $db->prepare('SELECT locale FROM customer_notification_preferences WHERE customer_id = ?');
        $prevLocaleStmt->execute([$customerId]);
        $savedNoticeLocale = $prevLocaleStmt->fetchColumn();
        bakery_customer_notification_save_preferences($db, $customerId, ['locale' => 'es']);
    }
    try {
        bakery_change_request_close($db, $spanishId, 'done', '', $adminId);
    } finally {
        if ($savedNoticeLocale !== false) {
            $db->prepare('UPDATE customer_notification_preferences SET locale = ? WHERE customer_id = ?')
                ->execute([$savedNoticeLocale ?: null, $customerId]);
        }
    }
    $noticeTextStmt->execute([$customerId, 'change_request_done:' . $spanishId]);
    $spanishNotice = $noticeTextStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $spanishTitle = (string)($spanishNotice['title'] ?? '');
    $assert(strpos($spanishTitle, 'solicitud') !== false || strpos($spanishTitle, 'Ya atendimos') !== false, 'A Spanish notice uses the store language');
    $assert(strpos($spanishTitle, 'Thursday') === false && strpos($spanishTitle, 'Monday') === false, 'A Spanish notice date is not an English weekday');
    if ($previousLocale === null) {
        unset($_SESSION['locale']);
    } else {
        $_SESSION['locale'] = $previousLocale;
    }
    if (function_exists('bakery_locale')) {
        bakery_locale(true);
    }
} finally {
    $cleanup();
}

echo "\nService request tests: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
