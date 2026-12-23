<?php
/**
 * Legacy dated-delivery edit URL. The one delivery screen is customer_portal_delivery.php.
 */
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';

$date = trim((string)($_GET['date'] ?? ''));
$dateObj = DateTime::createFromFormat('!Y-m-d', $date);
if ($dateObj && $dateObj->format('Y-m-d') === $date) {
    $target = 'customer_portal_delivery.php?date=' . rawurlencode($date);
} else {
    $target = 'customer_portal_calendar.php';
}

$return = trim((string)($_GET['return'] ?? ''));
if ($return !== '' && preg_match('/^[a-z0-9_-]+\.php(?:[?#][^\r\n]*)?$/i', $return)) {
    $target .= (strpos($target, '?') === false ? '?' : '&') . 'return=' . rawurlencode($return);
}

header('Location: ' . BASE_URL . $target);
exit;
