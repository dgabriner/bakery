<?php
/**
 * Whether a daily-order line is goods to bake, pack, or pull ingredients for.
 *
 * A door credit is written at confirm as its own line: is_store_credit = 1,
 * quantity = how many credits came back, line_total negative. That quantity
 * is not pieces. See bakery_billing_apply_confirm_credit_and_header.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

function bakery_order_line_is_goods(array $line): bool
{
    return (int)($line['is_store_credit'] ?? 0) !== 1;
}

/**
 * AND fragment that keeps store-credit lines out of a goods query.
 * Empty when the column is not installed (older databases have no credit lines).
 */
function bakery_order_goods_only_sql(PDO $db, string $alias = ''): string
{
    if ($alias !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
        throw new InvalidArgumentException('Invalid order line alias');
    }
    if (!function_exists('column_exists') || !column_exists($db, 'daily_order_items', 'is_store_credit')) {
        return '';
    }
    $column = ($alias !== '' ? $alias . '.' : '') . 'is_store_credit';

    return ' AND COALESCE(' . $column . ', 0) = 0';
}
