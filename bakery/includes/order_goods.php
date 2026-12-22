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
 * Bare goods condition (no leading AND) for a daily_order_items alias.
 * Empty when the column is not installed (older databases have no credit lines).
 */
function bakery_order_goods_condition_sql(PDO $db, string $alias = ''): string
{
    if ($alias !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
        throw new InvalidArgumentException('Invalid order line alias');
    }
    if (!function_exists('column_exists') || !column_exists($db, 'daily_order_items', 'is_store_credit')) {
        return '';
    }
    $column = ($alias !== '' ? $alias . '.' : '') . 'is_store_credit';

    return 'COALESCE(' . $column . ', 0) = 0';
}

/**
 * AND fragment that keeps store-credit lines out of a goods query.
 * Empty when the column is not installed (older databases have no credit lines).
 */
function bakery_order_goods_only_sql(PDO $db, string $alias = ''): string
{
    $condition = bakery_order_goods_condition_sql($db, $alias);

    return $condition === '' ? '' : ' AND ' . $condition;
}

/**
 * True when this dated order has at least one goods line with quantity > 0.
 * A credit-only order is empty of goods. Special-order positives are checked
 * by the caller when that table is in play.
 */
function bakery_dated_order_has_positive_goods(PDO $db, int $dailyOrderId): bool
{
    if ($dailyOrderId <= 0) {
        return false;
    }
    $stmt = $db->prepare(
        'SELECT COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END), 0)
         FROM daily_order_items
         WHERE daily_order_id = ?' . bakery_order_goods_only_sql($db)
    );
    $stmt->execute([$dailyOrderId]);

    return (int)$stmt->fetchColumn() > 0;
}

/**
 * SELECT fragment for a has-credit-line flag on daily_orders alias $orderAlias.
 * One subquery in the parent read; never a query per order.
 */
function bakery_order_has_credit_line_select_sql(PDO $db, string $orderAlias = 'do'): string
{
    if ($orderAlias !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $orderAlias) !== 1) {
        throw new InvalidArgumentException('Invalid order alias');
    }
    if (!function_exists('column_exists') || !column_exists($db, 'daily_order_items', 'is_store_credit')) {
        return '0 AS has_credit_line';
    }
    $orderId = ($orderAlias !== '' ? $orderAlias . '.' : '') . 'id';

    return '(SELECT 1 FROM daily_order_items doi_credit
            WHERE doi_credit.daily_order_id = ' . $orderId . '
              AND COALESCE(doi_credit.is_store_credit, 0) = 1
            LIMIT 1) AS has_credit_line';
}

/**
 * True when this dated order carries a store-credit line.
 */
function bakery_dated_order_has_credit_line(PDO $db, int $dailyOrderId): bool
{
    if ($dailyOrderId <= 0) {
        return false;
    }
    if (!function_exists('column_exists') || !column_exists($db, 'daily_order_items', 'is_store_credit')) {
        return false;
    }
    $stmt = $db->prepare(
        'SELECT 1 FROM daily_order_items
         WHERE daily_order_id = ? AND COALESCE(is_store_credit, 0) = 1
         LIMIT 1'
    );
    $stmt->execute([$dailyOrderId]);

    return (bool)$stmt->fetchColumn();
}
