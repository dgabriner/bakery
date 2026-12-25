<?php
/**
 * Standing Orders Manager action handlers — pure functions for page and API dispatch —
 * and the one renderer for a customer's week grid.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/customer_order_mutations.php';
require_once __DIR__ . '/sfb_origin.php';

function bakery_standing_orders_manager_action_save_order(PDO $db, array $input, ?array $user = null): array
{
    $customerId = (int)($input['customer_id'] ?? 0);
    $productId = (int)($input['product_id'] ?? 0);
    $dayOfWeek = (int)($input['day_of_week'] ?? 0);
    $quantity = (int)($input['quantity'] ?? 0);

    if (!bakery_sfb_ops_customer_allowed($db, $customerId)) {
        throw new RuntimeException('Synthetic SF Bakers cannot have standing orders');
    }

    bakery_standing_order_upsert($db, $customerId, $productId, $dayOfWeek, $quantity);

    return ['success' => true];
}

function bakery_standing_orders_manager_action_bulk_save(PDO $db, array $input, ?array $user = null): array
{
    $updates = json_decode((string)($input['updates'] ?? ''), true);
    if (!is_array($updates)) {
        throw new InvalidArgumentException('Invalid standing order updates');
    }

    $db->beginTransaction();
    try {
        foreach ($updates as $update) {
            $customerId = (int)$update['customer_id'];
            $productId = (int)$update['product_id'];
            $dayOfWeek = (int)$update['day_of_week'];
            $quantity = (int)$update['quantity'];
            bakery_standing_order_upsert($db, $customerId, $productId, $dayOfWeek, $quantity);
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return ['success' => true, 'updated' => count($updates)];
}

function bakery_standing_orders_manager_action_load_customer_orders(PDO $db, array $input, ?array $user = null): array
{
    $customerId = (int)($input['customer_id'] ?? 0);

    $orders = $db->prepare('
        SELECT
            so.product_id,
            CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END AS day_of_week,
            so.quantity,
            p.name as product_name,
            p.price
        FROM standing_orders so
        JOIN products p ON so.product_id = p.id
        WHERE so.customer_id = ?
        ORDER BY so.day_of_week, p.name
    ');
    $orders->execute([$customerId]);
    $orderData = $orders->fetchAll();

    $formattedOrders = [];
    foreach ($orderData as $order) {
        if (!isset($formattedOrders[$order['product_id']])) {
            $formattedOrders[$order['product_id']] = [];
        }
        $formattedOrders[$order['product_id']][$order['day_of_week']] = [
            'quantity' => $order['quantity'],
            'product_name' => $order['product_name'],
            'price' => $order['price'],
        ];
    }

    return ['success' => true, 'orders' => $formattedOrders];
}

/**
 * Every product, grouped by product line and then dough type, in page order.
 * Pan Dulce standard quantities are optional, so this still works on a
 * database that has not run migration 012.
 *
 * @return array<string, array<string, mixed>>
 */
function bakery_standing_orders_manager_products_by_line(PDO $db): array
{
    $standardsAvailable = table_exists($db, 'pan_dulce_product_quantity_standards');
    $standardJoin = $standardsAvailable
        ? 'LEFT JOIN pan_dulce_product_quantity_standards pdqs ON pdqs.product_id = p.id'
        : '';
    $standardSelect = $standardsAvailable
        ? "COALESCE(pdqs.standard_quantity, CASE WHEN pl.name = 'Pan Dulce' THEN 12 ELSE 0 END) AS standard_quantity"
        : "CASE WHEN pl.name = 'Pan Dulce' THEN 12 ELSE 0 END AS standard_quantity";

    $products = $db->query("
        SELECT
            p.id,
            p.name,
            p.price,
            p.weight_grams,
            p.description,
            p.dough_type_id,
            dt.name as dough_type_name,
            dt.description as dough_type_description,
            pl.id as product_line_id,
            pl.name as product_line_name,
            pl.description as product_line_description,
            pl.color_code as product_line_color,
            pl.sort_order as product_line_sort,
            {$standardSelect}
        FROM products p
        LEFT JOIN dough_types dt ON p.dough_type_id = dt.id
        LEFT JOIN product_lines pl ON dt.product_line_id = pl.id
        {$standardJoin}
        ORDER BY
            CASE WHEN pl.sort_order IS NULL THEN 999 ELSE pl.sort_order END,
            CASE WHEN pl.name IS NULL THEN 'ZZZ_Unclassified' ELSE pl.name END,
            dt.name,
            p.name
    ")->fetchAll();

    $productsByProductLine = [];
    foreach ($products as $product) {
        $productLine = $product['product_line_name'] ?: 'Unclassified';
        if (!isset($productsByProductLine[$productLine])) {
            $productsByProductLine[$productLine] = [
                'id' => $product['product_line_id'],
                'description' => $product['product_line_description'] ?: '',
                'color_code' => $product['product_line_color'] ?: '#6c757d',
                'sort_order' => $product['product_line_sort'] ?: 999,
                'dough_types' => [],
                'products' => [],
            ];
        }
        $doughType = $product['dough_type_name'] ?: 'Unassigned Dough Type';
        if (!isset($productsByProductLine[$productLine]['dough_types'][$doughType])) {
            $productsByProductLine[$productLine]['dough_types'][$doughType] = [
                'description' => $product['dough_type_description'] ?: '',
                'products' => [],
            ];
        }
        $productsByProductLine[$productLine]['dough_types'][$doughType]['products'][] = $product;
        $productsByProductLine[$productLine]['products'][] = $product;
    }

    return $productsByProductLine;
}

/**
 * Standing quantities for these customers: customer → product → weekday
 * (Sunday is 7).
 *
 * @param array<int|string> $customerIds
 * @return array<int, array<int, array<int, array<string, mixed>>>>
 */
function bakery_standing_orders_manager_existing_orders(PDO $db, array $customerIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $customerIds), static function (int $id): bool {
        return $id > 0;
    })));
    if ($ids === []) {
        return [];
    }

    $stmt = $db->prepare('
        SELECT
            so.customer_id,
            so.product_id,
            CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END AS day_of_week,
            so.quantity,
            p.name as product_name,
            p.price
        FROM standing_orders so
        JOIN products p ON so.product_id = p.id
        WHERE so.customer_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
        ORDER BY so.customer_id, so.day_of_week, p.name
    ');
    $stmt->execute($ids);

    $existingOrders = [];
    foreach ($stmt->fetchAll() as $order) {
        $existingOrders[(int)$order['customer_id']][(int)$order['product_id']][(int)$order['day_of_week']] = [
            'quantity' => $order['quantity'],
            'product_name' => $order['product_name'],
            'price' => $order['price'],
        ];
    }

    return $existingOrders;
}

/**
 * The page's zone sections: zone → customers, most standing orders first.
 * Zones keep the order the customers arrive in; a blank zone is "No Zone".
 * Every customer lands in exactly one zone. The page used to sort through a
 * foreach reference and then loop the same array again by value, which
 * copied the second-to-last zone over the last one and hid its customers.
 *
 * @param array<int|string, array<string, mixed>> $customers rows with zone and order_count
 * @return array<int|string, array<int, array<string, mixed>>>
 */
function bakery_standing_orders_manager_customers_by_zone(array $customers): array
{
    $byZone = [];
    foreach ($customers as $customer) {
        $zone = ($customer['zone'] ?? '') ?: 'No Zone';
        $byZone[$zone][] = $customer;
    }
    foreach (array_keys($byZone) as $zone) {
        usort($byZone[$zone], static function (array $a, array $b): int {
            return (int)($b['order_count'] ?? 0) <=> (int)($a['order_count'] ?? 0);
        });
    }
    return $byZone;
}

/**
 * Weekdays a customer's grid edits. A customer with no standing route, or
 * full-week mode, gets Monday to Sunday (the classic Standing Orders page).
 * Otherwise: route days plus any day that already has a standing order.
 *
 * @param int[] $routeDays
 * @param int[] $orderDays
 * @return int[]
 */
function bakery_standing_orders_manager_edit_days(array $routeDays, array $orderDays, bool $fullWeek): array
{
    $allWeekDays = [1, 2, 3, 4, 5, 6, 7];
    if ($fullWeek || $routeDays === []) {
        return $allWeekDays;
    }
    $days = array_values(array_unique(array_merge($routeDays, $orderDays)));
    sort($days);
    return $days !== [] ? $days : $allWeekDays;
}

/**
 * One customer's week grid: the day header, the day totals and a row per
 * product. The page prints it for a customer that is open when it loads, and
 * view=grid sends it when a closed customer is opened, so both stay identical.
 *
 * @param array<string, mixed> $customer at least id and name
 * @param int[] $activeDays weekday columns, 1 = Monday … 7 = Sunday
 * @param int[] $routeDays standing route weekdays; [] for a customer without routes
 * @param array<string, array<string, mixed>> $productsByProductLine from bakery_standing_orders_manager_products_by_line()
 * @param array<int, array<int, array<int, array<string, mixed>>>> $existingOrders from bakery_standing_orders_manager_existing_orders()
 */
function bakery_standing_orders_manager_grid_html(
    array $customer,
    array $activeDays,
    array $routeDays,
    array $productsByProductLine,
    array $existingOrders
): string {
    $days = array_map(static function ($d) { return htmlspecialchars((string)$d, ENT_QUOTES, 'UTF-8'); }, bakery_day_names(true));
    $noRoute = $routeDays === [];
    $customerId = (int)$customer['id'];
    $customerName = htmlspecialchars((string)$customer['name']);
    $customerOrders = $existingOrders[$customerId] ?? [];

    $dayTotals = [];
    foreach ($activeDays as $dayNum) {
        $dayTotals[(int)$dayNum] = 0;
    }
    foreach ($customerOrders as $productDays) {
        foreach ($activeDays as $dayNum) {
            $dayNum = (int)$dayNum;
            $dayTotals[$dayNum] += (int)($productDays[$dayNum]['quantity'] ?? 0);
        }
    }

    ob_start();
    ?>
<div class="days-header">
    <div class="product-column"><?php echo htmlspecialchars(bakery_t('som.product'), ENT_QUOTES, 'UTF-8'); ?></div>
    <?php foreach ($activeDays as $dayNum):
        $isRouteDay = !$noRoute && in_array($dayNum, $routeDays, true);
    ?>
    <?php if ($noRoute): ?>
    <div class="day-column is-non-route-day" data-day="<?php echo $dayNum; ?>" data-is-route-day="0">
        <?php echo $days[$dayNum]; ?>
    <?php else: ?>
    <div class="day-column <?php echo $isRouteDay ? 'is-route-day' : 'is-non-route-day'; ?>" data-day="<?php echo $dayNum; ?>" data-is-route-day="<?php echo $isRouteDay ? '1' : '0'; ?>" title="<?php echo htmlspecialchars($isRouteDay ? bakery_t('som.route_day_title') : bakery_t('som.no_route_day_title'), ENT_QUOTES, 'UTF-8'); ?>">
        <?php echo $days[$dayNum]; ?><?php echo $isRouteDay ? '' : ' *'; ?>
    <?php endif; ?>
        <button class="day-copy-btn" tabindex="-1"
                data-target-customer="<?php echo $customerId; ?>"
                data-target-day="<?php echo $dayNum; ?>"
                data-customer-name="<?php echo $customerName; ?>"
                data-day-name="<?php echo $days[$dayNum]; ?>"
                title="<?php echo htmlspecialchars(bakery_t('som.copy_from_title', ['day' => html_entity_decode($days[$dayNum], ENT_QUOTES, 'UTF-8')]), ENT_QUOTES, 'UTF-8'); ?>">
            📋
        </button>
    </div>
    <?php endforeach; ?>
    <div class="total-column">
        Total
        <button class="btn btn-sm btn-primary copy-all-btn" tabindex="-1"
                data-target-customer="<?php echo $customerId; ?>"
                data-customer-name="<?php echo $customerName; ?>"
                title="Copy all orders from another customer">
            📋 Copy All
        </button>
    </div>
</div>
<div class="som-day-totals" role="row">
    <div class="som-day-totals-label"><?php echo htmlspecialchars(bakery_t('standing_orders.day_total'), ENT_QUOTES, 'UTF-8'); ?></div>
    <?php foreach ($activeDays as $dayNum): ?>
    <div class="som-day-total" data-day="<?php echo (int)$dayNum; ?>"><?php echo (int)$dayTotals[(int)$dayNum]; ?></div>
    <?php endforeach; ?>
    <div class="som-week-total"><?php echo (int)array_sum($dayTotals); ?></div>
</div>
<?php foreach ($productsByProductLine as $productLine => $lineData): ?>
<div class="product-line-section" data-product-line="<?php echo htmlspecialchars($productLine); ?>">
    <div class="product-line-header" onclick="toggleProductLine(this)">
        <div class="product-line-info">
            <div class="product-line-title">
                <div class="product-line-color-indicator" style="background-color: <?php echo $lineData['color_code']; ?>"></div>
                <h4><?php echo htmlspecialchars($productLine); ?></h4>
            </div>
            <?php if ($lineData['description']): ?>
            <span class="product-line-description"><?php echo htmlspecialchars($lineData['description']); ?></span>
            <?php endif; ?>
        </div>
        <div class="product-line-stats">
            <span class="product-count"><?php echo count($lineData['products']); ?> products</span>
            <span class="dough-type-count"><?php echo count($lineData['dough_types']); ?> dough types</span>
            <span class="toggle-arrow">▼</span>
        </div>
    </div>
    <div class="product-line-container">
        <?php foreach ($lineData['dough_types'] as $doughType => $typeData): ?>
        <div class="dough-type-subsection">
            <div class="dough-type-subheader" onclick="toggleDoughTypeSubsection(this)">
                <span class="dough-type-name"><?php echo htmlspecialchars($doughType); ?></span>
                <div class="dough-type-meta">
                    <span class="product-count"><?php echo count($typeData['products']); ?> products</span>
                    <span class="toggle-arrow-small">▼</span>
                </div>
            </div>
            <div class="dough-products-container">
                <?php foreach ($typeData['products'] as $product):
                    $productOrders = $customerOrders[(int)$product['id']] ?? null;
                    $hasOrders = $productOrders !== null;
                ?>
                <div class="product-row <?php echo $hasOrders ? 'has-orders' : 'no-orders'; ?>" data-product-id="<?php echo $product['id']; ?>" data-standard-quantity="<?php echo (int)$product['standard_quantity']; ?>" data-standard-enabled="<?php echo (int)$product['standard_quantity'] > 0 ? '1' : '0'; ?>">
                    <div class="product-info">
                        <div class="product-main">
                            <span class="product-name"><?php echo htmlspecialchars($product['name']); ?></span>
                            <?php if ($noRoute || !$hasOrders): ?>
                            <span class="new-badge">NEW</span>
                            <?php endif; ?>
                        </div>
                        <div class="product-meta">
                            <?php if ($product['price']): ?>
                            <span class="price">$<?php echo number_format($product['price'], 2); ?></span>
                            <?php endif; ?>
                            <?php if ($product['weight_grams']): ?>
                            <span class="weight"><?php echo $product['weight_grams']; ?>g</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php
                    $customerTotal = 0;
                    foreach ($activeDays as $dayNum):
                        $quantity = 0;
                        $isRouteDay = !$noRoute && in_array($dayNum, $routeDays, true);
                        if (isset($productOrders[$dayNum])) {
                            $quantity = $productOrders[$dayNum]['quantity'];
                            $customerTotal += $quantity;
                        }
                    ?>
                    <div class="quantity-cell <?php echo $isRouteDay ? 'is-route-day' : 'is-non-route-day'; ?>" data-day="<?php echo $dayNum; ?>" data-is-route-day="<?php echo $isRouteDay ? '1' : '0'; ?>">
                        <input type="number" class="quantity-input" inputmode="numeric" value="<?php echo $quantity; ?>" min="0" data-customer-id="<?php echo $customerId; ?>" data-product-id="<?php echo $product['id']; ?>" data-day="<?php echo $dayNum; ?>" data-original="<?php echo $quantity; ?>" placeholder="0">
                    </div>
                    <?php endforeach; ?>
                    <div class="total-cell">
                        <div class="total-info">
                            <span class="total-qty"><?php echo $customerTotal; ?></span>
                            <?php if ($product['price'] && $customerTotal > 0): ?>
                            <span class="total-value">$<?php echo number_format($customerTotal * $product['price'], 2); ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($customerTotal > 0): ?>
                        <button class="quick-clear" tabindex="-1" onclick="clearProduct(this)" title="Clear all quantities">
                            <span>×</span>
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endforeach; ?>
<?php
    // Indentation between tags renders as one space anyway; sending one space
    // keeps the grid identical on screen at less than half the size to parse.
    return (string)preg_replace('/>\s+</', '> <', (string)ob_get_clean());
}

/**
 * view=grid: the week grids of the customers just opened on the page, each in
 * a .som-grid-fragment that names its customer and edit days. SELECT only:
 * the page answers view=grid before its portal-schema self-heal, so this GET
 * never runs DDL or writes. Unknown and synthetic customers are left out.
 *
 * @param array<int|string> $customerIds at most 25 are answered
 */
function bakery_standing_orders_manager_grid_fragments(PDO $db, array $customerIds, bool $fullWeek): string
{
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $customerIds), static function (int $id): bool {
        return $id > 0;
    }))), 0, 25);
    if ($ids === []) {
        return '';
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT c.id, c.name FROM customers c WHERE c.id IN ($placeholders)" . bakery_sfb_ops_origin_clause('c', $db));
    $stmt->execute($ids);
    $customers = [];
    foreach ($stmt->fetchAll() as $row) {
        $customers[(int)$row['id']] = $row;
    }
    if ($customers === []) {
        return '';
    }

    $known = array_keys($customers);
    $knownPlaceholders = implode(',', array_fill(0, count($known), '?'));
    $weekdays = static function (string $table) use ($db, $known, $knownPlaceholders): array {
        $stmt = $db->prepare("SELECT DISTINCT customer_id, day_of_week FROM {$table} WHERE customer_id IN ($knownPlaceholders)");
        $stmt->execute($known);
        $byCustomer = [];
        foreach ($stmt->fetchAll() as $row) {
            $day = (int)$row['day_of_week'];
            $byCustomer[(int)$row['customer_id']][] = $day === 0 ? 7 : $day;
        }
        foreach ($byCustomer as &$customerDays) {
            $customerDays = array_values(array_unique($customerDays));
            sort($customerDays);
        }
        unset($customerDays);
        return $byCustomer;
    };
    $routeDays = $weekdays('standing_routes');
    $orderDays = $weekdays('standing_orders');
    $productsByProductLine = bakery_standing_orders_manager_products_by_line($db);
    $existingOrders = bakery_standing_orders_manager_existing_orders($db, $known);

    $html = '';
    foreach ($ids as $id) {
        if (!isset($customers[$id])) {
            continue;
        }
        $customerRouteDays = $routeDays[$id] ?? [];
        $activeDays = bakery_standing_orders_manager_edit_days($customerRouteDays, $orderDays[$id] ?? [], $fullWeek);
        $html .= '<div class="som-grid-fragment" data-customer-id="' . $id . '" data-edit-days="' . implode(',', $activeDays) . '">'
            . bakery_standing_orders_manager_grid_html($customers[$id], $activeDays, $customerRouteDays, $productsByProductLine, $existingOrders)
            . "</div>\n";
    }

    return $html;
}

function bakery_standing_orders_manager_action_check_performance(PDO $db, array $input, ?array $user = null): array
{
    $startTime = microtime(true);

    $indexChecks = [
        'standing_orders' => "SHOW INDEX FROM standing_orders WHERE Key_name = 'unique_order'",
        'standing_routes' => "SHOW INDEX FROM standing_routes WHERE Key_name = 'customer_id'",
        'products' => "SHOW INDEX FROM products WHERE Key_name = 'products_ibfk_1'",
        'dough_types' => "SHOW INDEX FROM dough_types WHERE Key_name = 'idx_dough_types_product_line'",
    ];

    $missingIndexes = [];
    foreach ($indexChecks as $table => $checkSql) {
        $result = $db->query($checkSql);
        if ($result->rowCount() === 0) {
            $missingIndexes[] = $table;
        }
    }

    $loadTime = number_format((microtime(true) - $startTime) * 1000, 2);

    return [
        'success' => true,
        'load_time' => $loadTime,
        'missing_indexes' => $missingIndexes,
        'recommendation' => count($missingIndexes) > 0
            ? 'Database indexes missing - contact administrator'
            : 'Database optimized',
    ];
}

function bakery_standing_orders_manager_action_diagnostic_routes(PDO $db, array $input, ?array $user = null): array
{
    $diagnostics = [];

    $routesQuery = $db->query('
        SELECT
            COUNT(*) as total_routes,
            COUNT(DISTINCT customer_id) as customers_with_routes,
            COUNT(DISTINCT day_of_week) as unique_days,
            GROUP_CONCAT(DISTINCT day_of_week ORDER BY day_of_week) as all_days
        FROM standing_routes
    ');
    $diagnostics['standing_routes'] = $routesQuery->fetch();

    $customerQuery = $db->query('
        SELECT
            c.id,
            c.name,
            GROUP_CONCAT(DISTINCT sr.day_of_week ORDER BY sr.day_of_week) as route_days,
            COUNT(DISTINCT sr.day_of_week) as route_count
        FROM customers c
        LEFT JOIN standing_routes sr ON c.id = sr.customer_id
        GROUP BY c.id, c.name
        HAVING route_count > 0
        LIMIT 10
    ');
    $diagnostics['sample_customers_with_routes'] = $customerQuery->fetchAll();

    $tableCheck = $db->query('SELECT COUNT(*) as count FROM standing_routes')->fetch();
    $diagnostics['routes_table_count'] = $tableCheck['count'];

    return [
        'success' => true,
        'diagnostics' => $diagnostics,
    ];
}

function bakery_standing_orders_manager_action_apply_pan_dulce_standard(PDO $db, array $input, ?array $user = null): array
{
    $customerId = (int)($input['customer_id'] ?? 0);
    $multiplier = isset($input['multiplier']) ? (float)$input['multiplier'] : 1.0;
    $dayOfWeek = isset($input['day_of_week']) && $input['day_of_week'] !== ''
        ? (int)$input['day_of_week']
        : null;
    $routeDays = $dayOfWeek !== null ? [$dayOfWeek] : null;

    $db->beginTransaction();
    try {
        $result = bakery_apply_pan_dulce_standing_standard($db, $customerId, $multiplier, $routeDays);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return ['success' => true] + $result;
}

function bakery_standing_orders_manager_action_copy_orders(PDO $db, array $input, ?array $user = null): array
{
    $sourceCustomerId = (int)($input['source_customer_id'] ?? 0);
    $targetCustomerId = (int)($input['target_customer_id'] ?? 0);
    $selectedDays = json_decode((string)($input['selected_days'] ?? ''), true);
    if (!is_array($selectedDays)) {
        throw new InvalidArgumentException('Invalid selected days');
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare('
            SELECT product_id, day_of_week, quantity
            FROM standing_orders
            WHERE customer_id = ? AND day_of_week IN (' . implode(',', array_fill(0, count($selectedDays), '?')) . ')
        ');
        $stmt->execute(array_merge([$sourceCustomerId], $selectedDays));
        $sourceOrders = $stmt->fetchAll();

        $copiedCount = 0;
        foreach ($sourceOrders as $order) {
            bakery_standing_order_upsert(
                $db,
                $targetCustomerId,
                (int)$order['product_id'],
                (int)$order['day_of_week'],
                (int)$order['quantity']
            );
            $copiedCount++;
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return ['success' => true, 'copied' => $copiedCount];
}

function bakery_standing_orders_manager_dispatch(PDO $db, array $input, ?array $user = null): array
{
    $action = (string)($input['action'] ?? '');
    switch ($action) {
        case 'save_order':
            return bakery_standing_orders_manager_action_save_order($db, $input, $user);
        case 'bulk_save':
            return bakery_standing_orders_manager_action_bulk_save($db, $input, $user);
        case 'load_customer_orders':
            return bakery_standing_orders_manager_action_load_customer_orders($db, $input, $user);
        case 'check_performance':
            return bakery_standing_orders_manager_action_check_performance($db, $input, $user);
        case 'diagnostic_routes':
            return bakery_standing_orders_manager_action_diagnostic_routes($db, $input, $user);
        case 'apply_pan_dulce_standard':
            return bakery_standing_orders_manager_action_apply_pan_dulce_standard($db, $input, $user);
        case 'copy_orders':
            return bakery_standing_orders_manager_action_copy_orders($db, $input, $user);
        default:
            throw new Exception('Invalid action');
    }
}
