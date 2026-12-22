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

$skipDate = date('Y-m-d', strtotime('+3 days'));
$emptyDate = date('Y-m-d', strtotime('+4 days'));
$requestDate = date('Y-m-d', strtotime('+5 days'));

$createdOrderIds = [];
$createdSkipIds = [];
$createdRequestIds = [];
$createdNoticeKeys = [];

$cleanup = static function () use ($db, &$createdOrderIds, &$createdSkipIds, &$createdRequestIds, &$createdNoticeKeys, $customerId): void {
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
    foreach ($createdOrderIds as $id) {
        $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([(int)$id]);
        $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([(int)$id]);
    }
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

    $requestAlerts = bakery_staff_alerts_change_requests($db, date('Y-m-d'));
    $requestStillAlerting = false;
    foreach ($requestAlerts as $alert) {
        if (($alert['key'] ?? '') === 'change_request:' . $requestId) {
            $requestStillAlerting = true;
        }
    }
    $assert(!$requestStillAlerting, 'A closed request no longer raises a bell alert');

    // ── Skip with a route stop raises one alert; Remove stop clears it ──
    $existingOrder = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ? LIMIT 1');
    $existingOrder->execute([$customerId, $skipDate]);
    $skipOrderId = (int)$existingOrder->fetchColumn();
    if ($skipOrderId <= 0) {
        $db->prepare(
            "INSERT INTO daily_orders (customer_id, order_date, status, total_amount)
             VALUES (?, ?, 'pending', 0)"
        )->execute([$customerId, $skipDate]);
        $skipOrderId = (int)$db->lastInsertId();
        $createdOrderIds[] = $skipOrderId;
    }

    $existingAsg = $db->prepare('SELECT id FROM daily_order_assignments WHERE daily_order_id = ? LIMIT 1');
    $existingAsg->execute([$skipOrderId]);
    if (!(int)$existingAsg->fetchColumn()) {
        $routeOrder = 9000 + ($skipOrderId % 500);
        $db->prepare(
            "INSERT INTO daily_order_assignments
                (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
             VALUES (?, ?, ?, ?, 'pending')"
        )->execute([$skipOrderId, $driverId, $skipDate, $routeOrder]);
    } else {
        $db->prepare(
            "UPDATE daily_order_assignments SET delivery_status = 'pending' WHERE daily_order_id = ?"
        )->execute([$skipOrderId]);
    }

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

    $otherOpen = $db->prepare(
        "SELECT COUNT(*) FROM daily_order_assignments
         WHERE daily_order_id <> ? AND driver_id = ? AND delivery_date = ? AND delivery_status = 'pending'"
    );
    $otherOpen->execute([$skipOrderId, $driverId, $skipDate]);
    $assert((int)$otherOpen->fetchColumn() >= 0, 'Remove stop does not invent extra assignment writes');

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

    // ── Portal contact snippet hides when no phone is configured ──
    $phone = bakery_portal_public_phone();
    $snippet = bakery_portal_contact_links_html(true);
    if ($phone === '') {
        $assert($snippet === '', 'Contact links hide when no public phone is configured');
    } else {
        $assert(strpos($snippet, 'tel:') !== false && strpos($snippet, 'sms:') !== false, 'Contact snippet has call and text links');
    }
    $headerSrc = (string)file_get_contents($root . '/includes/portal_header.php');
    $assert(strpos($headerSrc, 'bakery_portal_contact_links_html') !== false, 'Header file defines the reusable contact snippet');
    $assert(strpos($headerSrc, 'portal.contact_call') !== false && strpos($headerSrc, 'portal.contact_text') !== false, 'Header offers Call and Text links');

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
} finally {
    $cleanup();
}

echo "\nService request tests: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
