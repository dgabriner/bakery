<?php
// Security check
define('ACCESS_ALLOWED', true);

// Load includes
require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/customer_portal.php';
require_once 'includes/pan_dulce_standards.php';
require_once 'includes/sfb_origin.php';
require_once 'includes/standing_orders_manager_actions.php';

// A closed customer's week grid, fetched when it is opened. SELECT only, and
// answered before the portal-schema self-heal below (which can run DDL), so
// this GET never changes the database.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (string)($_GET['view'] ?? '') === 'grid') {
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    try {
        $somGridHtml = bakery_standing_orders_manager_grid_fragments(
            $db,
            explode(',', (string)($_GET['customer_ids'] ?? '')),
            (string)($_GET['full_week'] ?? '') === '1'
        );
        if ($somGridHtml === '') {
            http_response_code(404);
            echo 'No such customer';
        } else {
            echo $somGridHtml;
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo htmlspecialchars(bakery_error_message_for_user($e), ENT_QUOTES, 'UTF-8');
    }
    exit;
}

bakery_ensure_portal_schema($db);

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');

    try {
        echo json_encode(bakery_standing_orders_manager_dispatch($db, $_POST));
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => bakery_error_message_for_user($e)]);
    }
    exit;
}

$page_title = bakery_t('page.standing_orders_manager');
require_once 'includes/header.php';
require_once 'includes/nav.php';
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/standing_orders_manager.css'); ?>">
<?php
// Strings the editor and manager scripts print, built here so the inline
// script stays a small bootstrap (tests/run_extract_assets_tests.php).
$somEditorCopy = [
    'dayTotal' => bakery_t('standing_orders.day_total'),
    'unsaved' => bakery_t('standing_orders.unsaved'),
    'saved' => bakery_t('standing_orders.saved'),
    'saveFailed' => bakery_t('standing_orders.save_failed'),
    'leave' => bakery_t('standing_orders.leave_warning'),
    // F36: strings the manager script writes at run time (includes/standing_orders_manager.js).
    'manager' => (static function (): array {
        $keys = ['autosave_on', 'autosave_pending', 'autosaving', 'autosaved', 'autosaved_one', 'autosaved_many',
            'autosave_failed', 'save_changes', 'save_n_one', 'save_n_many', 'save_failed_http', 'updated_one', 'updated_many',
            'error', 'network_error', 'week_confirm', 'compact_view', 'normal_view', 'changes_one', 'changes_many', 'no_changes',
            'customer', 'all_days', 'quick_failed', 'quick_saved', 'st_route_orders', 'st_route_add', 'st_orders_no_route',
            'st_none', 'route_yes', 'no_route', 'no_orders', 'cov_day_detail', 'cov_week_detail', 'expand_all', 'collapse_all',
            'expanding', 'collapsing', 'expand_failed', 'expanded_one', 'expanded_many', 'collapsed_one', 'collapsed_many',
            'signed_out', 'forbidden', 'customer_missing', 'grid_failed', 'try_again', 'pd_apply', 'pd_apply_title',
            'pd_not_applied', 'pd_none', 'pd_failed', 'pd_applied', 'applying', 'select_customer', 'select_days', 'copy_day',
            'copy_orders', 'copying', 'pick_source', 'pick_days', 'copied_one', 'copied_many', 'copy_source', 'copy_target',
            'copy_days', 'copy_all_note', 'source_none', 'source_count_one', 'source_count_many', 'no_zone'];
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = bakery_t('som.' . $key);
        }
        $out['saving'] = bakery_t('common.saving');
        return $out;
    })(),
];
// Weekday names for the grid inputs' labels (1 = Monday ... 7 = Sunday).
$somDayNames = [
    'short' => bakery_day_names(true),
    'long' => bakery_day_names(false),
];
?>
<script>
window.standingOrdersEditorCopy = <?php echo json_encode($somEditorCopy, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.somDayNames = <?php echo json_encode($somDayNames, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
<script src="<?php echo bakery_asset_href('includes/standing_orders_editor.js'); ?>"></script>
<?php

// Fetch data
try {
    // PERFORMANCE OPTIMIZATION: Single optimized query to get all data efficiently
    $startTime = microtime(true);
    $drivers = bakery_get_drivers($db, true);
    
    // Get all customers with route and order counts in one optimized query
    $customers = $db->query("
        SELECT 
            c.id, 
            c.name, 
            c.address,
            c.zone,
            COUNT(DISTINCT so.id) as order_count,
            COUNT(DISTINCT sr.id) as route_count,
            GROUP_CONCAT(DISTINCT sr.day_of_week ORDER BY sr.day_of_week) as route_days,
            GROUP_CONCAT(DISTINCT sr.driver_id ORDER BY sr.driver_id) as route_driver_ids
        FROM customers c
        LEFT JOIN standing_orders so ON c.id = so.customer_id
        LEFT JOIN standing_routes sr ON c.id = sr.customer_id
        WHERE 1=1 " . bakery_sfb_ops_origin_clause('c', $db) . "
        GROUP BY c.id, c.name, c.address, c.zone
        ORDER BY 
            CASE WHEN c.zone IS NULL OR c.zone = '' THEN 'ZZZ' ELSE c.zone END,
            c.name
    ")->fetchAll();
    
    $productsByProductLine = bakery_standing_orders_manager_products_by_line($db);
    
    // PERFORMANCE OPTIMIZATION: Process customer routes from the main query
    $customerRoutes = [];
    $customerDrivers = [];
    foreach ($customers as $customer) {
        if ($customer['route_days']) {
            $customerRoutes[$customer['id']] = array_map(function($day) {
                $day = (int)$day;
                return $day === 0 ? 7 : $day;
            }, explode(',', $customer['route_days']));
            sort($customerRoutes[$customer['id']]);
        } else {
            $customerRoutes[$customer['id']] = [];
        }
        $customerDrivers[$customer['id']] = $customer['route_driver_ids']
            ? array_map('intval', explode(',', $customer['route_driver_ids']))
            : [];
    }
    
    // Separate customers based on routes (fix: use global $customerRoutes)
    $customersWithRoutes = array_filter($customers, function($customer) use ($customerRoutes) {
        return !empty($customerRoutes[$customer['id']]);
    });
    
    $customersWithoutRoutes = array_filter($customers, function($customer) use ($customerRoutes) {
        return empty($customerRoutes[$customer['id']]);
    });
    
    // For backward compatibility
    $customersWithOrders = $customersWithRoutes;
    $customersWithoutOrders = $customersWithoutRoutes;

    // Over 50 customers every section starts closed, and a customer's week grid
    // is fetched (view=grid) only when that customer is opened. A customer named
    // in ?customer_id= opens at once, so its grid is printed here.
    $somLazyGrids = count($customers) > 50;
    $somOpenCustomerId = (int)($_GET['customer_id'] ?? 0);
    $existingOrders = bakery_standing_orders_manager_existing_orders(
        $db,
        $somLazyGrids ? [$somOpenCustomerId] : array_column($customers, 'id')
    );

    // Customers with at least one standing order, for the Copy Orders source list.
    $customersWithStandingOrders = array_fill_keys(array_map('intval', $db->query("
        SELECT DISTINCT so.customer_id
        FROM standing_orders so
        JOIN products p ON so.product_id = p.id
    ")->fetchAll(PDO::FETCH_COLUMN)), true);
    
    // Load a compact day-level order summary for the route/order coverage view.
    // This stays lightweight and works even when the detailed order grid is lazy-loaded.
    $orderDaySummary = [];
    $orderDayRows = $db->query("
        SELECT customer_id, day_of_week,
               COUNT(DISTINCT product_id) AS product_count,
               SUM(quantity) AS quantity_total
        FROM standing_orders
        GROUP BY customer_id, day_of_week
    ")->fetchAll();
    foreach ($orderDayRows as $orderDayRow) {
        $day = (int)$orderDayRow['day_of_week'];
        $day = $day === 0 ? 7 : $day;
        $orderDaySummary[(int)$orderDayRow['customer_id']][$day] = [
            'product_count' => (int)$orderDayRow['product_count'],
            'quantity_total' => (int)$orderDayRow['quantity_total']
        ];
    }

    $customerDaySummary = [];
    foreach ($customers as $customer) {
        $customerId = (int)$customer['id'];
        $customerDaySummary[$customerId] = [
            'route_days' => $customerRoutes[$customerId] ?? [],
            'order_days' => $orderDaySummary[$customerId] ?? []
        ];
    }

    $loadTime = number_format((microtime(true) - $startTime) * 1000, 2);
    
    // PERFORMANCE LOG: Add performance monitoring
    error_log("Standing Orders Manager Load Time: {$loadTime}ms for " . count($customers) . " customers and " . array_sum(array_map('count', array_column($productsByProductLine, 'products'))) . " products");
    
} catch (Exception $e) {
    echo '<div class="error">Error loading data: ' . htmlspecialchars($e->getMessage()) . '</div>';
    exit;
}

// Short weekday names in the screen's language (1 = Monday ... 7 = Sunday).
$days = bakery_day_names(true);
$somT = static function (string $key, array $params = []): string {
    return htmlspecialchars(bakery_t('som.' . $key, $params), ENT_QUOTES, 'UTF-8');
};
$somCount = static function (string $base, int $count): string {
    return htmlspecialchars(bakery_t_count('som.' . $base . '_one', 'som.' . $base . '_many', $count), ENT_QUOTES, 'UTF-8');
};
$somZone = static function (string $zone) use ($somT): string {
    return $somT('zone', ['zone' => $zone === 'No Zone' ? bakery_t('som.no_zone') : $zone]);
};
// Full-week mode restores legacy standing_orders.php behavior: edit any weekday,
// not only standing_routes days. Default remains route-focused for routed customers.
$showFullWeek = isset($_GET['full_week']) && (string)$_GET['full_week'] === '1';
// The load-time badge and the Check Performance / Check Routes buttons are
// troubleshooting tools: they only show with ?debug=1.
$somShowDebugTools = (string)($_GET['debug'] ?? '') === '1';
?>

<div class="som-container" data-full-week="<?php echo $showFullWeek ? '1' : '0'; ?>">
    <div class="som-header">
        <h1>🗓️ <?php echo htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8'); ?></h1>
        <div class="som-actions">
            <?php if ($somShowDebugTools): ?>
            <div id="performance-info" class="performance-info" style="display: none;">
                <span class="performance-icon">⚡</span>
                <span class="performance-text">Loading...</span>
            </div>
            <?php endif; ?>
            <div id="auto-save-status" class="auto-save-status">
                <span class="status-icon">💾</span>
                <span class="status-text"><?php echo $somT('autosave_on'); ?></span>
            </div>
            <?php if ($somShowDebugTools): ?>
            <button id="performance-check" class="btn btn-info">⚡ Check Performance</button>
            <button id="diagnostic-routes" class="btn btn-warning">🔍 Check Routes</button>
            <?php endif; ?>
            <button id="bulk-save" class="btn btn-success" disabled>💾 <?php echo $somT('save_changes'); ?></button>
            <button id="week-view-toggle" class="btn btn-secondary" title="<?php echo $somT('full_week_title'); ?>">
                📅 <?php echo $showFullWeek ? $somT('route_days') : $somT('full_week'); ?>
            </button>
            <button id="view-toggle" class="btn btn-secondary">👁️ <?php echo $somT('compact_view'); ?></button>
            <button id="filter-toggle" class="btn btn-primary">🔍 <?php echo $somT('filters'); ?></button>
            <button id="changes-toggle" class="btn btn-info">📊 <?php echo $somT('changes'); ?></button>
        </div>
    </div>
    <div id="som-dirty-banner" class="som-dirty-banner" role="status" hidden></div>
    <div id="som-save-confirm" class="som-save-confirm" role="status" aria-live="assertive" hidden></div>
    <?php if ($showFullWeek): ?>
        <div class="som-week-mode-banner" role="status">
 <?php echo $somT('full_week_banner'); ?>
        </div>
    <?php endif; ?>
    
    <!-- Changes Summary Panel -->
    <div id="changes-panel" class="som-changes" style="display: none;">
        <div class="changes-header">
            <h3>📊 <?php echo $somT('pending_title'); ?></h3>
            <span id="changes-count"><?php echo $somCount('changes', 0); ?></span>
        </div>
        <div id="changes-list" class="changes-list">
            <p class="no-changes"><?php echo $somT('no_changes'); ?></p>
        </div>
    </div>
    
    <!-- Filters Panel -->
    <div id="filters-panel" class="som-filters" style="display: none;">
        <div class="filter-section">
            <label for="customer-filter"><?php echo $somT('customer'); ?></label>
            <select id="customer-filter">
                <option value=""><?php echo $somT('all_customers'); ?></option>
                <optgroup label="<?php echo $somT('with_routes'); ?>">
                    <?php foreach ($customersWithOrders as $customer): ?>
                        <option value="<?php echo $customer['id']; ?>">
                            <?php echo htmlspecialchars($customer['name']); ?>
                            (<?php echo $somT('opt_route_counts', ['days' => (string)count($customerRoutes[$customer['id']] ?? []), 'orders' => (string)(int)$customer['order_count']]); ?>)
                        </option>
                    <?php endforeach; ?>
                </optgroup>
                <optgroup label="<?php echo $somT('without_routes_editable'); ?>">
                    <?php foreach ($customersWithoutOrders as $customer): ?>
                        <option value="<?php echo $customer['id']; ?>">
                            <?php echo htmlspecialchars($customer['name']); ?>
                            (<?php echo $somT('opt_no_routes', ['orders' => (string)(int)$customer['order_count']]); ?>)
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            </select>
        </div>

        <div class="filter-section">
            <label for="driver-filter"><?php echo $somT('driver'); ?></label>
            <select id="driver-filter" multiple size="4" title="<?php echo $somT('driver_title'); ?>">
                <?php foreach ($drivers as $driver): ?>
                    <option value="<?php echo (int)$driver['id']; ?>"><?php echo htmlspecialchars($driver['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <small class="filter-help"><?php echo $somT('driver_help'); ?></small>
        </div>
        
        <div class="filter-section">
            <label for="product-line-filter"><?php echo $somT('product_line'); ?></label>
            <select id="product-line-filter">
                <option value=""><?php echo $somT('all_product_lines'); ?></option>
                <?php foreach ($productsByProductLine as $productLine => $data): ?>
                    <option value="<?php echo htmlspecialchars($productLine); ?>">
                        <?php echo htmlspecialchars($productLine); ?>
                        (<?php echo $somT('opt_products', ['count' => (string)count($data['products'])]); ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        
        <div class="filter-section">
            <label for="day-filter"><?php echo $somT('day'); ?></label>
            <select id="day-filter">
                <option value=""><?php echo $somT('all_days'); ?></option>
                <?php foreach ($days as $num => $name): ?>
                    <option value="<?php echo $num; ?>"><?php echo $name; ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        
        <button id="clear-filters" class="btn btn-sm btn-outline"><?php echo $somT('clear_filters'); ?></button>
    </div>

    <section class="quick-standing-order" aria-labelledby="quick-standing-order-title">
        <div>
            <h2 id="quick-standing-order-title"><?php echo $somT('quick_title'); ?></h2>
            <p><?php echo $somT('quick_help'); ?></p>
        </div>
        <form id="quick-standing-order-form" class="quick-standing-order-form">
            <label><?php echo $somT('customer'); ?>
                <select name="customer_id" required>
                    <option value=""><?php echo $somT('choose_customer'); ?></option>
                    <?php foreach ($customers as $customer): ?><option value="<?php echo (int)$customer['id']; ?>"><?php echo htmlspecialchars($customer['name']); ?></option><?php endforeach; ?>
                </select>
            </label>
            <label><?php echo $somT('day'); ?>
                <select name="day_of_week" required>
                    <?php foreach ($days as $num => $name): ?><option value="<?php echo $num; ?>"><?php echo htmlspecialchars($name); ?></option><?php endforeach; ?>
                </select>
            </label>
            <label><?php echo $somT('product'); ?>
                <select name="product_id" required>
                    <option value=""><?php echo $somT('choose_product'); ?></option>
                    <?php foreach ($productsByProductLine as $productLine => $lineData): ?>
                        <optgroup label="<?php echo htmlspecialchars($productLine); ?>">
                            <?php foreach ($lineData['products'] as $product): ?><option value="<?php echo (int)$product['id']; ?>"><?php echo htmlspecialchars($product['name']); ?></option><?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><?php echo htmlspecialchars(bakery_t('common.quantity'), ENT_QUOTES, 'UTF-8'); ?>
                <input type="number" name="quantity" min="1" step="1" value="1" required>
            </label>
            <button class="btn btn-primary" type="submit"><?php echo $somT('quick_submit'); ?></button>
        </form>
        <div id="quick-standing-order-status" class="quick-standing-order-status" aria-live="polite"></div>
    </section>

    <!-- Day-specific route/order coverage -->
    <div id="day-coverage-panel" class="day-coverage-panel">
        <div class="coverage-header">
            <div>
                <h2><?php echo $somT('cov_title'); ?></h2>
                <p><?php echo $somT('cov_help'); ?></p>
            </div>
            <span id="coverage-day-label" class="coverage-day-label"><?php echo $somT('all_days'); ?></span>
            <label class="coverage-sort-control"><?php echo $somT('sort_by'); ?>
                <select id="coverage-status-sort">
                    <option value="default"><?php echo $somT('sort_default'); ?></option>
                    <option value="attention"><?php echo $somT('sort_attention'); ?></option>
                    <option value="route"><?php echo $somT('sort_route'); ?></option>
                    <option value="route-orders"><?php echo $somT('st_route_orders'); ?></option>
                    <option value="route-empty"><?php echo $somT('st_route_empty'); ?></option>
                    <option value="no-route-orders"><?php echo $somT('st_orders_no_route'); ?></option>
                    <option value="no-route-empty"><?php echo $somT('st_none'); ?></option>
                </select>
            </label>
        </div>

        <div class="coverage-summary" aria-live="polite">
            <div class="coverage-stat coverage-stat-route-orders"><strong id="coverage-route-orders">0</strong><span><?php echo $somT('st_route_orders'); ?></span></div>
            <div class="coverage-stat coverage-stat-route-empty"><strong id="coverage-route-empty">0</strong><span><?php echo $somT('st_route_empty'); ?></span></div>
            <div class="coverage-stat coverage-stat-no-route-orders"><strong id="coverage-no-route-orders">0</strong><span><?php echo $somT('st_orders_no_route'); ?></span></div>
            <div class="coverage-stat coverage-stat-no-route-empty"><strong id="coverage-no-route-empty">0</strong><span><?php echo $somT('st_none'); ?></span></div>
        </div>

        <div class="coverage-table-wrap">
            <table id="day-coverage-table" class="day-coverage-table">
                <thead>
                    <tr>
                        <th><?php echo $somT('customer'); ?></th>
                        <th><?php echo htmlspecialchars(bakery_t('common.status'), ENT_QUOTES, 'UTF-8'); ?></th>
                        <th><?php echo $somT('th_route'); ?></th>
                        <th><?php echo $somT('th_orders'); ?></th>
                        <th><?php echo $somT('th_resolve'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($customers as $customer):
                        $customerId = (int)$customer['id'];
                        $summary = $customerDaySummary[$customerId] ?? ['route_days' => [], 'order_days' => []];
                        $routeDayNumbers = $summary['route_days'];
                        $orderDayNumbers = array_map('intval', array_keys($summary['order_days']));
                        sort($orderDayNumbers);
                        $orderDetails = [];
                        foreach ($summary['order_days'] as $dayNumber => $orderDetail) {
                            $orderDetails[(int)$dayNumber] = $orderDetail;
                        }
                    ?>
                        <tr class="coverage-row"
                            data-customer-id="<?php echo $customerId; ?>"
                            data-customer-name="<?php echo htmlspecialchars($customer['name'], ENT_QUOTES, 'UTF-8'); ?>"
                            data-route-days="<?php echo htmlspecialchars(implode(',', $routeDayNumbers), ENT_QUOTES, 'UTF-8'); ?>"
                            data-driver-ids="<?php echo htmlspecialchars(implode(',', $customerDrivers[$customerId] ?? []), ENT_QUOTES, 'UTF-8'); ?>"
                            data-order-days="<?php echo htmlspecialchars(implode(',', $orderDayNumbers), ENT_QUOTES, 'UTF-8'); ?>"
                            data-order-details="<?php echo htmlspecialchars(json_encode($orderDetails), ENT_QUOTES, 'UTF-8'); ?>">
                            <td class="coverage-customer">
                                <strong><?php echo htmlspecialchars($customer['name']); ?></strong>
                                <?php if (!empty($customer['zone'])): ?><small><?php echo htmlspecialchars($customer['zone']); ?></small><?php endif; ?>
                            </td>
 <td class="coverage-status-cell"><span class="coverage-status">-</span></td>
 <td class="coverage-route-cell">-</td>
 <td class="coverage-orders-cell">-</td>
 <td class="coverage-actions-cell">-</td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    
    <!-- Summary Stats -->
    <div class="som-stats">
        <div class="stat-card">
            <h3><?php echo count($customersWithOrders); ?></h3>
            <span><?php echo $somT('with_routes'); ?></span>
        </div>
        <div class="stat-card">
            <h3><?php echo count($customersWithoutOrders); ?></h3>
            <span><?php echo $somT('without_routes'); ?></span>
        </div>
        <div class="stat-card">
            <h3><?php echo array_sum(array_column($customers, 'order_count')); ?></h3>
            <span><?php echo $somT('stat_total_orders'); ?></span>
        </div>
        <div class="stat-card">
            <h3><?php echo count($productsByProductLine); ?></h3>
            <span><?php echo $somT('stat_lines'); ?></span>
        </div>
        <div class="stat-card">
            <h3><?php echo array_sum(array_map(function($pl) { return count($pl['products']); }, $productsByProductLine)); ?></h3>
            <span><?php echo $somT('stat_products'); ?></span>
        </div>
    </div>
    
    <?php if ($somLazyGrids): ?>
        <div class="som-list-notice" role="note">
            <p><?php echo $somT('lazy_note'); ?></p>
            <div class="som-list-notice-actions">
                <button type="button" id="expand-all-customers" class="btn btn-sm btn-primary">🔄 <?php echo $somT('expand_all'); ?></button>
                <button type="button" id="collapse-all-customers" class="btn btn-sm btn-secondary">📁 <?php echo $somT('collapse_all'); ?></button>
            </div>
        </div>
    <?php endif; ?>
    
    <!-- Main Content -->
    <div class="som-content">
        <!-- Customers Without Orders Section -->
        <?php if (!empty($customersWithoutOrders)): ?>
            <div class="no-orders-section">
                <div class="no-orders-header">
                    <h2>🆕 <?php echo $somT('no_routes_title'); ?></h2>
                    <span class="customer-count"><?php echo $somCount('customers', count($customersWithoutOrders)); ?></span>
                </div>
 <p class="no-orders-help"><?php echo $somT('no_routes_help'); ?></p>
                
                <?php 
                // Group by zone, most standing orders first within a zone
                $customersWithoutOrdersByZone = bakery_standing_orders_manager_customers_by_zone($customersWithoutOrders);

                foreach ($customersWithoutOrdersByZone as $zone => $zoneCustomers): 
                ?>
                    <div class="zone-section no-orders-zone">
                        <div class="zone-header zone-toggle" data-zone="no-orders-<?php echo htmlspecialchars($zone); ?>">
                            <div class="zone-title">
                                <h3>🏷️ <?php echo $somZone((string)$zone); ?></h3>
                                <span class="zone-count"><?php echo $somCount('customers', count($zoneCustomers)); ?></span>
                            </div>
                            <button class="zone-toggle-btn">
                                <span class="zone-toggle-icon">▼</span>
                            </button>
                        </div>
                        
                        <div class="zone-customers" data-zone="no-orders-<?php echo htmlspecialchars($zone); ?>"><?php 
                            // Show customer summary cards that can be expanded
                            foreach ($zoneCustomers as $customer):
                                $customerRouteDays = $customerRoutes[$customer['id']] ?? [];
                                $customerOrderDays = array_map('intval', array_keys($customerDaySummary[$customer['id']]['order_days'] ?? []));
                                // No-route customers always get the full week (legacy Standing Orders parity).
                                $customerActiveDays = bakery_standing_orders_manager_edit_days($customerRouteDays, $customerOrderDays, true);
                        ?>
                            <div class="customer-summary-card no-route-customer<?php echo $somLazyGrids ? ' collapsed' : ''; ?>" data-customer-id="<?php echo $customer['id']; ?>"
                                 data-customer-name="<?php echo htmlspecialchars($customer['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                 data-route-days="<?php echo htmlspecialchars(implode(',', $customerRouteDays), ENT_QUOTES, 'UTF-8'); ?>"
                                 data-driver-ids="<?php echo htmlspecialchars(implode(',', $customerDrivers[$customer['id']] ?? []), ENT_QUOTES, 'UTF-8'); ?>"
                                 data-order-days="<?php echo htmlspecialchars(implode(',', $customerOrderDays), ENT_QUOTES, 'UTF-8'); ?>"
                                 data-edit-days="<?php echo htmlspecialchars(implode(',', $customerActiveDays), ENT_QUOTES, 'UTF-8'); ?>">
                                <div class="customer-summary-header" onclick="toggleCustomerDetails(this)">
                                    <div class="customer-summary-info">
                                        <h4><a class="customer-hub-link" href="customer_record.php?customer_id=<?php echo (int)$customer['id']; ?>" onclick="event.stopPropagation()"><?php echo htmlspecialchars($customer['name']); ?></a></h4>
                                        <span class="customer-summary-details">
                                            <?php if ($customer['address']): ?>
                                                📍 <?php echo htmlspecialchars($customer['address']); ?>
                                            <?php endif; ?>
                                            | 📦 <?php echo $somCount('orders', (int)$customer['order_count']); ?>
 | 📅 <?php echo $somT('no_routes_full_week'); ?>
                                            <span class="no-orders-badge">📋 <?php echo $somT('ready'); ?></span>
                                        </span>
                                    </div>
                                    <div class="customer-summary-actions">
                                        <div class="standard-quantity-actions" onclick="event.stopPropagation()" title="<?php echo $somT('pd_title'); ?>">
                                            <span>Pan Dulce:</span>
                                            <button type="button" class="btn btn-sm btn-outline apply-standard-btn" data-multiplier="1">1×</button>
                                            <button type="button" class="btn btn-sm btn-outline apply-standard-btn" data-multiplier="1.5">1.5×</button>
                                            <button type="button" class="btn btn-sm btn-outline apply-standard-btn" data-multiplier="2">2×</button>
                                        </div>
                                        <button class="btn btn-sm btn-primary copy-all-btn" 
                                                data-target-customer="<?php echo $customer['id']; ?>"
                                                data-customer-name="<?php echo htmlspecialchars($customer['name']); ?>"
                                                title="<?php echo $somT('quick_copy_title'); ?>"
                                                onclick="event.stopPropagation()">
                                            📋 <?php echo $somT('quick_copy'); ?>
                                        </button>
                                        <span class="expand-toggle">▼</span>
                                    </div>
                                </div>
                                
                                <?php $somInlineGrid = !$somLazyGrids || (int)$customer['id'] === $somOpenCustomerId; ?>
                                <div class="customer-full-details" style="display: none; --som-days: <?php echo count($customerActiveDays); ?>;"<?php echo $somInlineGrid ? '' : ' data-grid="pending"'; ?>>
                                    <?php if ($somInlineGrid) { echo bakery_standing_orders_manager_grid_html($customer, $customerActiveDays, $customerRouteDays, $productsByProductLine, $existingOrders); } ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            
            <div class="section-divider"></div>
        <?php endif; ?>
        
        <!-- Customers With Orders Section -->
        <div class="with-orders-section">
            <div class="with-orders-header">
                <h2>📋 <?php echo $somT('with_routes_title'); ?></h2>
                <span class="customer-count"><?php echo $somCount('customers', count($customersWithOrders)); ?></span>
            </div>
            
            <?php 
            // Group by zone, most standing orders first within a zone
            $customersWithOrdersByZone = bakery_standing_orders_manager_customers_by_zone($customersWithOrders);

            foreach ($customersWithOrdersByZone as $zone => $zoneCustomers): 
        ?>
            <div class="zone-section">
                <div class="zone-header zone-toggle" data-zone="with-orders-<?php echo htmlspecialchars($zone); ?>">
                    <div class="zone-title">
                        <h2>🏷️ <?php echo $somZone((string)$zone); ?></h2>
                        <span class="zone-count"><?php echo $somCount('customers', count($zoneCustomers)); ?></span>
                    </div>
                    <button class="zone-toggle-btn">
                        <span class="zone-toggle-icon">▼</span>
                    </button>
                </div>
                
                <div class="zone-customers" data-zone="with-orders-<?php echo htmlspecialchars($zone); ?>">
                
                <?php foreach ($zoneCustomers as $customer): 
                    $customerRouteDays = $customerRoutes[$customer['id']] ?? [];
                    if (empty($customerRouteDays)) continue; // Skip customers with no route days
                    $customerOrderDays = array_map('intval', array_keys($customerDaySummary[$customer['id']]['order_days'] ?? []));
                    $customerActiveDays = bakery_standing_orders_manager_edit_days($customerRouteDays, $customerOrderDays, $showFullWeek);
                ?>
                    <div class="customer-section has-route-customer<?php echo $somLazyGrids ? ' collapsed' : ''; ?>" 
                         data-customer-id="<?php echo $customer['id']; ?>"
                         data-customer-name="<?php echo htmlspecialchars($customer['name']); ?>"
                         data-zone="<?php echo htmlspecialchars($zone); ?>"
                         data-route-days="<?php echo htmlspecialchars(implode(',', $customerRouteDays), ENT_QUOTES, 'UTF-8'); ?>"
                         data-driver-ids="<?php echo htmlspecialchars(implode(',', $customerDrivers[$customer['id']] ?? []), ENT_QUOTES, 'UTF-8'); ?>"
                         data-order-days="<?php echo htmlspecialchars(implode(',', $customerOrderDays), ENT_QUOTES, 'UTF-8'); ?>"
                         data-edit-days="<?php echo htmlspecialchars(implode(',', $customerActiveDays), ENT_QUOTES, 'UTF-8'); ?>">
                        
                        <div class="customer-header">
                            <div class="customer-info">
                                <h3><a class="customer-hub-link" href="customer_record.php?customer_id=<?php echo (int)$customer['id']; ?>" onclick="event.stopPropagation()"><?php echo htmlspecialchars($customer['name']); ?></a></h3>
                                <span class="customer-details">
                                    <?php if ($customer['address']): ?>
                                        📍 <?php echo htmlspecialchars($customer['address']); ?>
                                    <?php endif; ?>
                                    | 📦 <?php echo $somCount('orders', (int)$customer['order_count']); ?>
                                    | 📅 <?php echo $somT('route_label', ['days' => implode(', ', array_map(function($d) use ($days) { return $days[$d]; }, $customerRouteDays))]); ?>
                                    <?php if ($showFullWeek): ?>
                                        | <?php echo $somT('editing_full_week'); ?>
                                    <?php elseif (array_diff($customerActiveDays, $customerRouteDays)): ?>
                                        | <?php echo $somT('extra_order_days'); ?>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div class="standard-quantity-actions" onclick="event.stopPropagation()" title="<?php echo $somT('pd_title'); ?>">
                                <span>Pan Dulce:</span>
                                <button type="button" class="btn btn-sm btn-outline apply-standard-btn" data-multiplier="1">1×</button>
                                <button type="button" class="btn btn-sm btn-outline apply-standard-btn" data-multiplier="1.5">1.5×</button>
                                <button type="button" class="btn btn-sm btn-outline apply-standard-btn" data-multiplier="2">2×</button>
                            </div>
                            <button class="customer-toggle" data-customer-id="<?php echo $customer['id']; ?>">
                                <span class="toggle-icon">▼</span>
                            </button>
                        </div>
                        
                        <?php $somInlineGrid = !$somLazyGrids || (int)$customer['id'] === $somOpenCustomerId; ?>
                        <div class="customer-orders" data-customer-id="<?php echo $customer['id']; ?>" style="--som-days: <?php echo count($customerActiveDays); ?>;"<?php echo $somInlineGrid ? '' : ' data-grid="pending"'; ?>>
                            <?php if ($somInlineGrid) { echo bakery_standing_orders_manager_grid_html($customer, $customerActiveDays, $customerRouteDays, $productsByProductLine, $existingOrders); } ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                </div> <!-- Close zone-customers -->
            </div>
        <?php endforeach; ?>
        </div> <!-- Close with-orders-section -->
    </div>
</div>

<!-- Copy Orders Modal -->
<div id="copy-orders-modal" class="modal" style="display: none;">
    <div class="modal-content">
        <div class="modal-header">
            <h3>📋 <?php echo $somT('copy_to'); ?> <span id="target-customer-name"></span> - <span id="target-day-info"></span></h3>
            <button class="modal-close">&times;</button>
        </div>
        
        <div class="modal-body">
            <div class="source-selection">
                <label for="source-customer-select"><?php echo $somT('copy_from'); ?></label>
                <select id="source-customer-select">
                    <option value=""><?php echo $somT('select_customer'); ?></option>
                </select>
                <div class="source-info" id="source-info" style="display: none;">
                    <small class="text-muted"><?php echo $somT('source_help'); ?></small>
                </div>
            </div>
            
            <div class="day-selection" id="day-selection" style="display: none;">
                <label id="day-selection-label"><?php echo $somT('select_days'); ?></label>
                <div class="day-checkboxes">
                    <?php foreach ($days as $num => $name): ?>
                        <label class="day-checkbox">
                            <input type="checkbox" value="<?php echo $num; ?>" data-day-name="<?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8'); ?>">
                            <?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8'); ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
            
            <div class="preview-section" id="preview-section" style="display: none;">
                <h4><?php echo $somT('preview_title'); ?></h4>
                <div id="copy-preview"></div>
            </div>
        </div>
        
        <div class="modal-footer">
            <button id="copy-confirm" class="btn btn-success" disabled>📋 <?php echo $somT('copy_orders'); ?></button>
            <button class="btn btn-secondary modal-cancel"><?php echo htmlspecialchars(bakery_t('common.cancel'), ENT_QUOTES, 'UTF-8'); ?></button>
        </div>
    </div>
</div>

<div class="modal-overlay" id="modal-overlay" style="display: none;"></div>




<script>
window.__STANDING_ORDERS_MANAGER__ = {
    customerCount: <?php echo (int)count($customers); ?>,
    lazyGrids: <?php echo $somLazyGrids ? 'true' : 'false'; ?>,
    customersData: <?php
        $allCustomersData = array_merge($customersWithOrders, $customersWithoutOrders);
        echo bakery_json_for_html(array_map(static function ($customer) use ($customerRoutes, $customersWithStandingOrders) {
            return [
                'id' => $customer['id'],
                'name' => $customer['name'],
                'zone' => $customer['zone'] ?: 'No Zone',
                'route_days' => $customerRoutes[$customer['id']] ?? [],
                'has_orders' => isset($customersWithStandingOrders[(int)$customer['id']]),
                'order_count' => $customer['order_count']
            ];
        }, $allCustomersData), '[]');
    ?>
};
</script>
<?php require_once 'includes/ui.php'; echo bakery_ui_script_tag(); ?>
<script src="<?php echo bakery_asset_href('includes/standing_orders_manager.js'); ?>" defer></script>


<?php require_once 'includes/footer.php'; ?>
