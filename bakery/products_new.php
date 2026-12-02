<?php
/**
 * Retired screen (2026-11-30): Second product editor that changed prices without the reprice safeguards.
 * Products is the one catalog editor. The original is kept outside the web
 * root in storage/quarantine/retired_pages/.
 *
 * Kept as a redirect so old bookmarks and any copy still on a host land on
 * the screen that does this job. The target page does its own login and
 * role checks.
 */
define('ACCESS_ALLOWED', true);
require_once __DIR__ . '/includes/config.php';

$params = [];
foreach ([] as $key) {
    if (isset($_GET[$key]) && is_scalar($_GET[$key]) && (string)$_GET[$key] !== '') {
        $params[$key] = (string)$_GET[$key];
    }
}
header('Location: ' . BASE_URL . 'products.php' . ($params ? '?' . http_build_query($params) : ''));
exit;
