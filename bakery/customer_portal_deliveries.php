<?php
/**
 * Retired screen (2026-12-22): Upcoming deliveries list. Customer home and the
 * delivery calendar show the same coming deliveries.
 *
 * Kept as a redirect so old bookmarks and any copy still on a host land on
 * the portal home. The target page does its own login checks.
 */
define('ACCESS_ALLOWED', true);
require_once __DIR__ . '/includes/config.php';

header('Location: ' . BASE_URL . 'customer_portal.php');
exit;
