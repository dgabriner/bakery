<?php
/**
 * Pan Dulce standard quantity helpers — shared standing-order defaults.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/customer_order_mutations.php';

/**
 * Pan Dulce products with configured standard quantities.
 *
 * @return array<int, array{id:int, name:string, standard_quantity:int}>
 */
function bakery_pan_dulce_standard_products(PDO $db) {
    $standardsAvailable = table_exists($db, 'pan_dulce_product_quantity_standards');
    $join = $standardsAvailable
        ? 'LEFT JOIN pan_dulce_product_quantity_standards pdqs ON pdqs.product_id = p.id'
        : '';
    $select = $standardsAvailable
        ? 'COALESCE(pdqs.standard_quantity, 12) AS standard_quantity'
        : '12 AS standard_quantity';

    $stmt = $db->query("
        SELECT p.id, p.name, {$select}
        FROM products p
        JOIN dough_types dt ON p.dough_type_id = dt.id
        JOIN product_lines pl ON dt.product_line_id = pl.id
        {$join}
        WHERE pl.name = 'Pan Dulce'
        ORDER BY p.name
    ");

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Route weekdays for a customer (1=Mon .. 7=Sun).
 *
 * @return int[]
 */
function bakery_customer_standing_route_days(PDO $db, $customerId) {
    $stmt = $db->prepare('
        SELECT DISTINCT CASE WHEN day_of_week = 0 THEN 7 ELSE day_of_week END AS day_of_week
        FROM standing_routes
        WHERE customer_id = ?
        ORDER BY day_of_week
    ');
    $stmt->execute([(int)$customerId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Apply standard Pan Dulce standing order for a customer on route days.
 *
 * Typical Pan Dulce customers with a route but no standing order get the
 * configured 1× standard quantity for every Pan Dulce product.
 *
 * @param int[]|null $routeDays Limit to these weekdays; null = all route days.
 * @return array{updated:int, products:int, days:int[]}
 */
function bakery_apply_pan_dulce_standing_standard(PDO $db, $customerId, $multiplier = 1.0, $routeDays = null) {
    $customerId = (int)$customerId;
    if ($routeDays === null) {
        $routeDays = bakery_customer_standing_route_days($db, $customerId);
    } else {
        $routeDays = array_values(array_filter(
            array_map('intval', (array)$routeDays),
            static function ($day) {
                return $day >= 1 && $day <= 7;
            }
        ));
    }

    if ($routeDays === []) {
        throw new InvalidArgumentException('Customer has no standing route days');
    }

    $products = bakery_pan_dulce_standard_products($db);
    if ($products === []) {
        throw new InvalidArgumentException('No Pan Dulce products with standard quantities configured');
    }

    $updated = 0;
    $multiplier = max(0.1, (float)$multiplier);
    foreach ($routeDays as $day) {
        foreach ($products as $product) {
            $standard = (int)$product['standard_quantity'];
            if ($standard <= 0) {
                continue;
            }
            $qty = max(1, (int)round($standard * $multiplier));
            bakery_standing_order_upsert($db, (int)$customerId, (int)$product['id'], (int)$day, $qty);
            $updated++;
        }
    }

    return [
        'updated' => $updated,
        'products' => count($products),
        'days' => $routeDays,
    ];
}

/**
 * Synthetic Pan Dulce demand lines when no standing or daily order exists yet.
 *
 * Used for operating demand when a routed customer has no forecast configured.
 *
 * @return array<int, array{product_id:int, product_name:string, quantity:int}>
 */
function bakery_pan_dulce_standard_demand_lines(PDO $db, $multiplier = 1.0) {
    $lines = [];
    $multiplier = max(0.1, (float)$multiplier);
    foreach (bakery_pan_dulce_standard_products($db) as $product) {
        $standard = (int)$product['standard_quantity'];
        if ($standard <= 0) {
            continue;
        }
        $qty = max(1, (int)round($standard * $multiplier));
        $lines[] = [
            'product_id' => (int)$product['id'],
            'product_name' => (string)$product['name'],
            'quantity' => $qty,
        ];
    }
    return $lines;
}

/**
 * A customer's Pan Dulce store price counts as set only when it is above zero.
 * "0.00" is not a price and it is not a no-charge mark.
 *
 * @param mixed $raw
 */
function bakery_pan_dulce_store_price_amount($raw): ?float
{
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return null;
    }
    $amount = round((float)$raw, 2);
    if ($amount <= 0) {
        return null;
    }
    return $amount;
}

/**
 * Apply standard Pan Dulce quantities to a single dated daily order.
 *
 * @return array{updated:int, products:int, customer_id:int, order_date:string, customer_name:string}
 */
function bakery_apply_pan_dulce_daily_standard(PDO $db, $orderId, $multiplier = 1.0) {
    $orderId = (int)$orderId;

    $stmt = $db->prepare('
        SELECT do.customer_id, do.order_date, c.default_pan_dulce_price, c.name AS customer_name
        FROM daily_orders do
        JOIN customers c ON c.id = do.customer_id
        WHERE do.id = ?
    ');
    $stmt->execute([$orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        throw new InvalidArgumentException('Daily order not found');
    }
    if (!function_exists('bakery_order_lock_refuse_closed_demand')) {
        require_once __DIR__ . '/order_reprice.php';
    }
    bakery_order_lock_refuse_closed_demand($db, ['id' => $orderId]);

    $products = bakery_pan_dulce_standard_products($db);
    if ($products === []) {
        throw new InvalidArgumentException('No Pan Dulce products with standard quantities configured');
    }

    $priceStmt = $db->prepare('SELECT price FROM products WHERE id = ?');
    $upsert = $db->prepare('
        INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
        quantity = VALUES(quantity),
        unit_price = VALUES(unit_price),
        line_total = VALUES(quantity) * VALUES(unit_price)
    ');

    $noChargeByProduct = [];
    if (function_exists('column_exists') && column_exists($db, 'daily_order_items', 'is_no_charge')) {
        $flagStmt = $db->prepare(
            'SELECT product_id, is_no_charge FROM daily_order_items WHERE daily_order_id = ?'
        );
        $flagStmt->execute([$orderId]);
        foreach ($flagStmt->fetchAll(PDO::FETCH_ASSOC) as $flagRow) {
            $noChargeByProduct[(int)$flagRow['product_id']] = (int)$flagRow['is_no_charge'] === 1;
        }
    }

    // "0.00" is an empty store price, not a decision to charge nothing.
    // Only an explicit no-charge mark writes a $0 line.
    $panDulcePrice = bakery_pan_dulce_store_price_amount($order['default_pan_dulce_price'] ?? null);
    $multiplier = max(0.1, (float)$multiplier);
    $updated = 0;

    foreach ($products as $product) {
        $standard = (int)$product['standard_quantity'];
        if ($standard <= 0) {
            continue;
        }

        $qty = max(1, (int)round($standard * $multiplier));
        $productId = (int)$product['id'];
        if (!empty($noChargeByProduct[$productId])) {
            $unitPrice = 0.0;
        } else {
            $priceStmt->execute([$productId]);
            $unitPrice = (float)($priceStmt->fetchColumn() ?: 0);
            if ($panDulcePrice !== null) {
                $unitPrice = $panDulcePrice;
            }
        }

        $lineTotal = $qty * $unitPrice;
        $auditBefore = bakery_audit_daily_line_lookup($db, $orderId, $productId);
        $upsert->execute([$orderId, $productId, $qty, $unitPrice, $lineTotal]);
        bakery_audit_daily_line_diff($db, $auditBefore, bakery_audit_daily_line_lookup($db, $orderId, $productId));
        $updated++;
    }

    return [
        'updated' => $updated,
        'products' => count($products),
        'customer_id' => (int)$order['customer_id'],
        'order_date' => (string)$order['order_date'],
        'customer_name' => (string)$order['customer_name'],
    ];
}
