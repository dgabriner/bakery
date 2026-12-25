<?php
// Security check
define('ACCESS_ALLOWED', true);

require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/driver_assignments.php';
require_once 'includes/order_goods.php';

header('Content-Type: application/json');

error_reporting(0);
ini_set('display_errors', 0);

/**
 * Drivers read this panel in Spanish or English. The English text is kept
 * for an older server whose language files lack the key.
 */
function bakery_order_details_t(string $key, string $fallback, array $params = []): string
{
    if (function_exists('bakery_t')) {
        $text = bakery_t($key, $params);
        if ($text !== '' && $text !== $key) {
            return $text;
        }
    }
    return strtr($fallback, $params === [] ? [] : [':price' => (string)($params['price'] ?? '')]);
}

function bakery_order_details_each(float $unitPrice): string
{
    return bakery_order_details_t('driver.separate_each', ':price each', ['price' => '$' . number_format($unitPrice, 2)]);
}

try {
    if (!isset($_POST['daily_order_id'])) {
        throw new Exception(bakery_order_details_t('driver.daily_order_id_required', 'Daily order ID is required'));
    }
    
    $dailyOrderId = (int)$_POST['daily_order_id'];
    bakery_delivery_assert_driver_access($db, $dailyOrderId);
    
    // Get order details
    $stmt = $db->prepare("
        SELECT 
            do.id as daily_order_id,
            do.total_amount,
            c.name as customer_name,
            c.address as customer_address
        FROM daily_orders do
        INNER JOIN customers c ON do.customer_id = c.id
        WHERE do.id = ?
    ");
    $stmt->execute([$dailyOrderId]);
    $order = $stmt->fetch();
    
    if (!$order) {
        throw new Exception(bakery_order_details_t('driver.order_not_found', 'Order not found'));
    }
    
    // Get order items grouped by product line and dough type
    $stmt = $db->prepare("
        SELECT 
            doi.id as order_item_id,
            doi.quantity,
            doi.unit_price,
            doi.line_total as total_price,
            p.name as product_name,
            p.description as product_description,
            pl.name as product_line_name,
            dt.name as dough_type_name
        FROM daily_order_items doi
        INNER JOIN products p ON doi.product_id = p.id
        INNER JOIN dough_types dt ON p.dough_type_id = dt.id
        INNER JOIN product_lines pl ON dt.product_line_id = pl.id
        WHERE doi.daily_order_id = ?" . bakery_order_goods_only_sql($db, 'doi') . "
        ORDER BY pl.name, dt.name, p.name
    ");
    $stmt->execute([$dailyOrderId]);
    $items = $stmt->fetchAll();

    $creditLines = [];
    if (function_exists('column_exists') && column_exists($db, 'daily_order_items', 'is_store_credit')) {
        $creditStmt = $db->prepare("
            SELECT doi.quantity, doi.unit_price, doi.line_total AS total_price, p.name AS product_name
            FROM daily_order_items doi
            INNER JOIN products p ON doi.product_id = p.id
            WHERE doi.daily_order_id = ? AND COALESCE(doi.is_store_credit, 0) = 1
            ORDER BY doi.id
        ");
        $creditStmt->execute([$dailyOrderId]);
        $creditLines = $creditStmt->fetchAll();
    }

    $specialLines = [];
    $specialInclude = __DIR__ . '/includes/special_orders.php';
    if (is_file($specialInclude)) {
        require_once $specialInclude;
    }
    if (function_exists('bakery_special_order_invoice_lines')) {
        $specialLines = bakery_special_order_invoice_lines($db, $dailyOrderId);
    }
    
    // Group items by product line and dough type
    $groupedItems = [];
    foreach ($items as $item) {
        $productLine = $item['product_line_name'];
        $doughType = $item['dough_type_name'];
        
        if (!isset($groupedItems[$productLine])) {
            $groupedItems[$productLine] = [];
        }
        
        if (!isset($groupedItems[$productLine][$doughType])) {
            $groupedItems[$productLine][$doughType] = [];
        }
        
        $groupedItems[$productLine][$doughType][] = $item;
    }
    
    // Generate HTML
    $html = '<div class="order-details-content">';
    
    if (empty($groupedItems) && $specialLines === [] && $creditLines === []) {
        $html .= '<div style="text-align: center; color: #807165; font-style: italic; padding: 20px;">' . htmlspecialchars(bakery_order_details_t('driver.no_products_found', 'No products found for this order.'), ENT_QUOTES, 'UTF-8') . '</div>';
    } else {
        foreach ($groupedItems as $productLine => $doughTypes) {
            $html .= '<div class="product-line-group">';
            $html .= '<div class="product-line-header">' . htmlspecialchars($productLine) . '</div>';
            
            foreach ($doughTypes as $doughType => $products) {
                foreach ($products as $product) {
                    $html .= '<div class="product-item">';
                    $html .= '<div class="product-info">';
                    $html .= '<div class="product-name">' . htmlspecialchars($product['product_name']) . '</div>';
                    $html .= '<div class="product-meta">' . htmlspecialchars($doughType) . ' • ' . htmlspecialchars(bakery_order_details_each((float)$product['unit_price']), ENT_QUOTES, 'UTF-8') . '</div>';
                    $html .= '</div>';
                    $html .= '<div class="product-quantity">' . $product['quantity'] . '</div>';
                    $html .= '<div class="product-total">$' . number_format($product['total_price'], 2) . '</div>';
                    $html .= '</div>';
                }
            }
            
            $html .= '</div>';
        }
    }

    if ($creditLines !== []) {
        $creditLabel = function_exists('bakery_t') ? bakery_t('closeout.door_credits') : 'Door credits';
        if ($creditLabel === 'closeout.door_credits') {
            $creditLabel = 'Door credits';
        }
        $html .= '<div class="product-line-group store-credit-stop">';
        $html .= '<div class="product-line-header">' . htmlspecialchars($creditLabel, ENT_QUOTES, 'UTF-8') . '</div>';
        foreach ($creditLines as $creditLine) {
            $html .= '<div class="product-item">';
            $html .= '<div class="product-info">';
            $html .= '<div class="product-name">' . htmlspecialchars($creditLabel, ENT_QUOTES, 'UTF-8') . '</div>';
            $html .= '<div class="product-meta">' . htmlspecialchars(bakery_order_details_each((float)($creditLine['unit_price'] ?? 0)), ENT_QUOTES, 'UTF-8') . '</div>';
            $html .= '</div>';
            $html .= '<div class="product-quantity">' . (int)$creditLine['quantity'] . '</div>';
            $html .= '<div class="product-total">$' . number_format((float)($creditLine['total_price'] ?? 0), 2) . '</div>';
            $html .= '</div>';
        }
        $html .= '</div>';
    }

    if ($specialLines !== []) {
        $specialLabel = function_exists('bakery_t') ? bakery_t('special_order.badge') : 'Special order';
        if ($specialLabel === 'special_order.badge') {
            $specialLabel = 'Special order';
        }
        $html .= '<div class="product-line-group special-order-stop">';
        $html .= '<div class="product-line-header">' . htmlspecialchars($specialLabel, ENT_QUOTES, 'UTF-8') . '</div>';
        foreach ($specialLines as $specialLine) {
            $html .= '<div class="product-item">';
            $html .= '<div class="product-info">';
            $html .= '<div class="product-name">' . htmlspecialchars((string)($specialLine['description'] ?? ''), ENT_QUOTES, 'UTF-8') . '</div>';
            $html .= '<div class="product-meta">' . htmlspecialchars(bakery_order_details_each((float)($specialLine['unit_price'] ?? 0)), ENT_QUOTES, 'UTF-8') . '</div>';
            $html .= '</div>';
            $html .= '<div class="product-quantity">' . (int)$specialLine['quantity'] . '</div>';
            $html .= '<div class="product-total">$' . number_format((float)($specialLine['line_total'] ?? 0), 2) . '</div>';
            $html .= '</div>';
        }
        $html .= '</div>';
    }
    
    $html .= '</div>';
    
    echo json_encode([
        'success' => true,
        'html' => $html,
        'order' => $order
    ]);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => function_exists('bakery_error_message_for_display')
            ? bakery_error_message_for_display($e, 'get_customer_order_details')
            : $e->getMessage()
    ]);
}
?> 