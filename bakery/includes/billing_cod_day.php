<?php
/**
 * COD day helpers. The Billing Center COD panel reads bakery_money_day().
 * A store still Pending, with no delivery confirmation, is not cash.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/billing_header.php';
require_once __DIR__ . '/cod_square_guard.php';

function bakery_billing_cod_stop_is_unconfirmed_pending(array $order): bool
{
    if (trim((string)($order['delivery_confirmed_at'] ?? '')) !== '') {
        return false;
    }
    $orderStatus = strtolower(trim((string)($order['status'] ?? '')));
    $assignmentStatus = strtolower(trim((string)($order['assignment_delivery_status'] ?? '')));
    return $orderStatus === 'pending' || $assignmentStatus === 'pending';
}
