<?php
/**
 * Retired screen (2026-11-30): Older standing-order editor. Standing Orders Manager is the one editor for
 * the recurring weekly template.
 *
 * Kept as a redirect so old bookmarks and any copy still on a host land on
 * the screen that does this job. The target page does its own login and
 * role checks.
 */
define('ACCESS_ALLOWED', true);
require_once __DIR__ . '/includes/config.php';

$params = [];
foreach (['customer_id'] as $key) {
    if (isset($_GET[$key]) && is_scalar($_GET[$key]) && (string)$_GET[$key] !== '') {
        $params[$key] = (string)$_GET[$key];
    }
}
header('Location: ' . BASE_URL . 'standing_orders_manager.php' . ($params ? '?' . http_build_query($params) : ''));
exit;
