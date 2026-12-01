<?php
/**
 * Route GPS breadcrumbs from the driver phone (includes/global_tracking.js).
 * Request security (login, role allowlist, CSRF) runs in includes/database.php.
 * A driver may only log points for their own route identity; managers and
 * administrators may log for any driver.
 */
define('ACCESS_ALLOWED', true);
require_once 'includes/config.php';
require_once 'includes/database.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'log_gps') {
    echo json_encode(['success' => false, 'error' => 'Invalid request', 'source' => 'global_handler']);
    exit;
}

$driver_id = (int)($_POST['driver_id'] ?? 0);
$latitude = (float)($_POST['latitude'] ?? 0);
$longitude = (float)($_POST['longitude'] ?? 0);

if ($driver_id <= 0 || $latitude === 0.0 || $longitude === 0.0
    || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
    echo json_encode(['success' => false, 'error' => 'Invalid GPS data', 'source' => 'global_handler']);
    exit;
}

$user = bakery_current_user();
$role = (string)($user['role_slug'] ?? '');
if (!in_array($role, ['administrator', 'manager'], true)) {
    $ownDriverId = bakery_is_driver_route_role($role)
        ? bakery_route_worker_driver_id($db, $user, date('Y-m-d'))
        : 0;
    if ($ownDriverId <= 0 || $ownDriverId !== $driver_id) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'You may only log your own route', 'source' => 'global_handler']);
        exit;
    }
}

// The phone stamps each point so a queued point keeps its real time. Accept
// that stamp only inside a plausible window; otherwise use the server clock.
$timestamp = date('Y-m-d H:i:s');
$timestampRaw = trim((string)($_POST['timestamp'] ?? ''));
if ($timestampRaw !== '') {
    try {
        $client = (new DateTimeImmutable($timestampRaw))->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $delta = $client->getTimestamp() - time();
        if ($delta <= 300 && $delta >= -12 * 3600) {
            $timestamp = $client->format('Y-m-d H:i:s');
        }
    } catch (Exception $e) {
        // Keep the server time.
    }
}

try {
    $stmt = $db->prepare('INSERT INTO driver_history (driver_id, timestamp, latitude, longitude) VALUES (?, ?, ?, ?)');
    $success = $stmt->execute([$driver_id, $timestamp, $latitude, $longitude]);
    echo json_encode([
        'success' => $success,
        'message' => 'GPS coordinate logged successfully',
        'timestamp' => $timestamp,
        'source' => 'global_handler',
    ]);
} catch (Exception $e) {
    error_log('GPS log failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'GPS logging failed', 'source' => 'global_handler']);
}
