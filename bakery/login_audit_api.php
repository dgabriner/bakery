<?php
/**
 * Authenticated browser telemetry endpoint for the current login session.
 *
 * event_type:
 *   page_view    one per page load, sent after load with timing for request_log
 *   heartbeat    keeps the session "online" while the page is visible
 *   location     the once-per-session location answer
 *   usage_batch  queued in-page steps (see bakery_login_usage_record_batch)
 *   usage_action one in-page step (older cached script)
 */
define('ACCESS_ALLOWED', true);
define('BAKERY_SKIP_REQUEST_SECURITY', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/customer_portal.php';

header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !bakery_login_audit_current_id()) {
    http_response_code(401);
    echo json_encode(['success' => false]);
    exit;
}
if (!bakery_verify_csrf()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

// Bakery Watcher (#304): every staff page sends this heartbeat, so it is the
// Watcher's clock on a host with no cron. After the response is released, at
// most one pass every 5 minutes runs the rules that are due. Read-only apart
// from the watcher_* tables, and it never assumes a staff user.
require_once __DIR__ . '/includes/bakery_watcher.php';
register_shutdown_function(static function () use ($db): void {
    // Registered during shutdown, so it runs after the request log row.
    register_shutdown_function(static function () use ($db): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            // Save and unlock the session first, so this person's next request never waits on the pass.
            session_write_close();
        }
        if (function_exists('bakery_request_log_release_client')) {
            bakery_request_log_release_client();
        }
        bakery_watcher_maybe_tick($db instanceof PDO ? $db : null, 'hook');
    });
});

$payload = $_POST;
if (!empty($_POST['payload'])) {
    $decoded = json_decode((string)$_POST['payload'], true);
    if (is_array($decoded)) {
        $payload = array_merge($payload, $decoded);
    }
}
$eventType = (string)($payload['event_type'] ?? '');
if ($eventType === 'usage_batch') {
    bakery_login_usage_record_batch($db, $payload);
    echo json_encode(['success' => true]);
    exit;
}
if ($eventType === 'usage_action') {
    bakery_login_usage_record_client($db, $payload);
    echo json_encode(['success' => true]);
    exit;
}
bakery_login_audit_touch($db, $payload);
if ($eventType === 'page_view' && function_exists('bakery_request_log_client_timing')) {
    bakery_request_log_client_timing($db, bakery_login_audit_current_id(), $payload);
}
echo json_encode(['success' => true]);
