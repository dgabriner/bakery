<?php
// Security check
define('ACCESS_ALLOWED', true);

// Load includes
require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/customer_portal.php';
require_once 'includes/customer_order_mutations.php';
require_once 'includes/demand_review.php';
require_once 'includes/daily_order_generation.php';
require_once 'includes/operational_exceptions.php';
require_once 'includes/operational_timeline.php';
require_once 'includes/pan_dulce_standards.php';
require_once 'includes/daily_orders_actions.php';
bakery_ensure_portal_schema($db);

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    bakery_require_csrf();
    bakery_require_role(['administrator', 'manager']);
    header('Content-Type: application/json');
    $postedAction = (string)$_POST['action'];
    if (in_array($postedAction, ['generate_from_standing', 'generate_week_from_standing', 'create_dated_order'], true)) {
        bakery_require_role(['administrator', 'manager']);
        bakery_require_csrf();
    }

    try {
        echo json_encode(bakery_daily_orders_dispatch($db, $_POST, bakery_current_user()));
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => bakery_error_message_for_user($e)]);
    }
    exit;
}

// Default to the next sell day (the day after today, including Saturday and Sunday).
$nextSellDate = bakery_next_sell_date(date('Y-m-d'));
$selectedDate = $_GET['date'] ?? $nextSellDate;
if (!is_string($selectedDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = $nextSellDate;
}
$isNextSellDay = ($selectedDate === $nextSellDate);
$dayName = bakery_day_names()[bakery_standing_day_from_date($selectedDate)] ?? date('l', strtotime($selectedDate));
$selectedDateObj = DateTime::createFromFormat('!Y-m-d', $selectedDate) ?: new DateTime($selectedDate);
$selectedDateLabel = trim(
    (bakery_day_names()[bakery_standing_day_from_date($selectedDate)] ?? '')
    . ', ' . bakery_localized_date_label($selectedDateObj, true)
);
$page_title = bakery_t('page.daily_orders') . ' - ' . $selectedDateLabel;

require_once 'includes/header.php';
require_once 'includes/nav.php';
$selectedDriverId = isset($_GET['driver_id']) ? (int)$_GET['driver_id'] : 0;
$selectedZone = isset($_GET['zone']) ? trim((string)$_GET['zone']) : '';
$groupBy = ($_GET['group_by'] ?? 'driver') === 'zone' ? 'zone' : 'driver';
$reviewFilter = trim((string)($_GET['review'] ?? 'differences'));
$allowedReviewFilters = ['all', 'differences', 'missing', 'changed', 'one_off', 'matches', 'paused', 'empty', 'routed_zero'];
if (!in_array($reviewFilter, $allowedReviewFilters, true)) {
    $reviewFilter = 'differences';
}
$customerSearch = trim((string)($_GET['customer'] ?? ''));
$selectedProductId = isset($_GET['product_id']) ? (int)$_GET['product_id'] : 0;
$viewMode = trim((string)($_GET['view'] ?? 'review'));
if (!in_array($viewMode, ['review', 'edit', 'visit'], true)) {
    $viewMode = 'review';
}
$defaultVisitFilter = $viewMode === 'visit' ? 'deviations' : 'all';
$visitFilter = trim((string)($_GET['visit'] ?? $defaultVisitFilter));
$allowedVisitFilters = [
    'all', 'deviations', 'today_standing', 'yesterday_went', 'yesterday_delivered',
    'consecutive', 'overdue', 'prior_missed', 'prior_only', 'extra_yesterday',
];
if (!in_array($visitFilter, $allowedVisitFilters, true)) {
    $visitFilter = $defaultVisitFilter;
}
$returnTarget = bakery_ops_return_resolve($_GET['return'] ?? null, $selectedDate);
$pageReturnKey = $returnTarget['key'] ?? null;

$attentionLabels = [
    'missing' => bakery_t('ux.daily_orders.attention_missing'),
    'empty' => bakery_t('ux.daily_orders.attention_empty'),
    'differences' => bakery_t('ux.daily_orders.attention_differences'),
];
$attentionLabel = $attentionLabels[$reviewFilter] ?? (
    in_array($reviewFilter, ['missing', 'empty', 'changed', 'one_off', 'routed_zero'], true) ? bakery_t('ux.daily_orders.attention_items') : ''
);

function daily_orders_filter_url($date, $driverId, $zone, $groupBy = 'driver', $extra = []) {
    $params = array_merge([
        'date' => $date,
        'group_by' => $groupBy,
    ], $extra);
    if ($driverId > 0) {
        $params['driver_id'] = $driverId;
    }
    if ($zone !== '') {
        $params['zone'] = $zone;
    }
    return '?' . http_build_query($params);
}

function daily_orders_render_skip_button(int $orderId, string $customerName, bool $undo, bool $advanced): void
{
    $label = bakery_t($undo ? 'daily_orders.skip_day_undo' : 'daily_orders.skip_day');
    echo '<button type="button" class="btn btn-small btn-outline-danger"';
    echo ' data-skip-order="' . $orderId . '"';
    echo ' data-skip-mode="' . ($undo ? 'undo' : 'skip') . '"';
    echo ' data-skip-advanced="' . ($advanced ? '1' : '0') . '"';
    echo ' data-skip-customer="' . htmlspecialchars($customerName, ENT_QUOTES, 'UTF-8') . '"';
    echo ' title="' . htmlspecialchars(bakery_t('daily_orders.skip_day_help'), ENT_QUOTES, 'UTF-8') . '"';
    echo ' onclick="skipDatedDay(this)">';
    echo htmlspecialchars($label);
    echo '</button>';
}

// Get daily orders for selected date
$visitCompare = null;
try {
    $customerZoneJoin = bakery_customer_zone_join_sql();
    $orderSql = "
        SELECT do.*, c.name as customer_name, c.address, c.phone, c.zone, c.zone_id,
               COALESCE(z.name, NULLIF(c.zone, ''), 'No Zone') AS zone_label,
               COALESCE(
                   (SELECT d.name FROM daily_order_assignments doa JOIN drivers d ON d.id = doa.driver_id
                    WHERE doa.daily_order_id = do.id AND doa.delivery_date = do.order_date
                    ORDER BY doa.route_order, doa.id LIMIT 1),
                   (SELECT d.name FROM drivers d WHERE d.id = do.driver_id LIMIT 1)
               ) AS route_driver_name
        FROM daily_orders do
        JOIN customers c ON do.customer_id = c.id
        " . bakery_sfb_ops_origin_clause('c', $db) . "
        {$customerZoneJoin}
        WHERE do.order_date = ?";
    $orderParams = [$selectedDate];

    // Daily assignments are the canonical source for a driver's route. The
    // daily_orders.driver_id check keeps legacy, directly-assigned orders visible.
    if ($selectedDriverId > 0) {
        $orderSql .= "
            AND (
                do.driver_id = ?
                OR EXISTS (
                    SELECT 1
                    FROM daily_order_assignments doa
                    WHERE doa.daily_order_id = do.id
                      AND doa.delivery_date = do.order_date
                      AND doa.driver_id = ?
                )
            )";
        $orderParams[] = $selectedDriverId;
        $orderParams[] = $selectedDriverId;
    }

    if ($selectedZone !== '') {
        $orderSql .= " AND COALESCE(z.name, c.zone, '') = ?";
        $orderParams[] = $selectedZone;
    }

    $orderSql .= $groupBy === 'zone'
        ? " ORDER BY zone_label, c.name"
        : " ORDER BY COALESCE(route_driver_name, 'Unassigned route'), c.name";
    $stmt = $db->prepare($orderSql);
    $stmt->execute($orderParams);
    $dailyOrders = $stmt->fetchAll();
    
    // Get all order items. Store-credit lines stay off the product list and
    // are shown later as a labelled credit so the money is not dropped.
    $orderItems = [];
    $orderCredits = [];
    if (!empty($dailyOrders)) {
        $orderIds = array_column($dailyOrders, 'id');
        $placeholders = str_repeat('?,', count($orderIds) - 1) . '?';
        
        $stmt = $db->prepare("
            SELECT doi.*, p.name as product_name
            FROM daily_order_items doi
            JOIN products p ON doi.product_id = p.id
            WHERE doi.daily_order_id IN ($placeholders)
            ORDER BY p.name
        ");
        $stmt->execute($orderIds);
        $items = $stmt->fetchAll();
        
        foreach ($items as $item) {
            if (!bakery_order_line_is_goods($item)) {
                $orderCredits[$item['daily_order_id']][] = $item;
                continue;
            }
            $orderItems[$item['daily_order_id']][] = $item;
        }
    }
    $orderLocks = [];
    if (!empty($dailyOrders) && function_exists('bakery_order_lock_states')) {
        $orderLocks = bakery_order_lock_states($db, array_map('intval', array_column($dailyOrders, 'id')));
    }
    $dailyOrdersUser = function_exists('bakery_current_user') ? bakery_current_user() : null;
    $dailyOrdersIsAdmin = (($dailyOrdersUser['role_slug'] ?? '') === 'administrator');
    
    // Product-level Pan Dulce standards are introduced by migration 012.
    // Fall back to the older dough-type table (or 12) during an upgrade.
    $panDulceProductStandardsAvailable = table_exists($db, 'pan_dulce_product_quantity_standards');
    $panDulceTypeStandardsAvailable = table_exists($db, 'pan_dulce_quantity_standards');
    $standardQuantityJoin = $panDulceProductStandardsAvailable
        ? 'LEFT JOIN pan_dulce_product_quantity_standards pdqs ON pdqs.product_id = p.id'
        : ($panDulceTypeStandardsAvailable ? 'LEFT JOIN pan_dulce_quantity_standards pdqs ON pdqs.dough_type_id = dt.id' : '');
    $standardQuantitySelect = ($panDulceProductStandardsAvailable || $panDulceTypeStandardsAvailable)
        ? 'COALESCE(pdqs.standard_quantity, 12) AS pan_dulce_standard_quantity'
        : '12 AS pan_dulce_standard_quantity';
    $products = $db->query("
        SELECT p.id, p.name, p.price, p.wholesale_price, dt.name AS dough_type_name, pl.name AS product_line_name,
               {$standardQuantitySelect}
        FROM products p
        LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
        LEFT JOIN product_lines pl ON pl.id = dt.product_line_id
        {$standardQuantityJoin}
        ORDER BY p.name
    ")->fetchAll();
    
    // Get customers for creating new orders
    $customers = $db->query(
        "SELECT id, name FROM customers c WHERE c.is_active = 1 " . bakery_sfb_ops_origin_clause('c', $db) . " ORDER BY name"
    )->fetchAll();
    $drivers = $db->query("SELECT id, name FROM drivers ORDER BY name")->fetchAll();
    $zones = $db->query("SELECT DISTINCT zone FROM customers WHERE zone IS NOT NULL AND zone <> '' ORDER BY zone")->fetchAll(PDO::FETCH_COLUMN);
    if (table_exists($db, 'zones')) {
        $zoneNames = $db->query("SELECT name FROM zones WHERE name IS NOT NULL AND name <> '' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        $zones = array_values(array_unique(array_merge($zones, $zoneNames)));
        sort($zones, SORT_NATURAL | SORT_FLAG_CASE);
    }

    $demandSummaryAll = bakery_demand_review_build($db, $selectedDate, [
        'driver_id' => $viewMode === 'visit' ? 0 : $selectedDriverId,
        'zone' => $selectedZone,
        'customer' => $customerSearch,
        'product_id' => $selectedProductId,
        'review' => 'all',
    ]);
    $visitCompare = null;
    if ($viewMode === 'visit') {
        $visitCompare = bakery_demand_visit_compare_build($db, $selectedDate, [
            'driver_id' => $selectedDriverId,
            'zone' => $selectedZone,
            'customer' => $customerSearch,
            'product_id' => 0,
            'visit' => $visitFilter,
        ]);
    }
    $demandReviewCustomers = array_values(array_filter(
        $demandSummaryAll['customers'],
        function ($c) use ($reviewFilter) {
            return bakery_demand_review_matches_filter($c, $reviewFilter);
        }
    ));
    $reviewByOrderId = [];
    $reviewByCustomerId = [];
    $repriceOpenIds = [];
    if (!empty($dailyOrders) && function_exists('bakery_order_reprice_open_ids')) {
        foreach (bakery_order_reprice_open_ids($db, array_map('intval', array_column($dailyOrders, 'id'))) as $openOrderId) {
            $repriceOpenIds[(int)$openOrderId] = true;
        }
    }

    foreach ($demandSummaryAll['customers'] as $reviewCustomer) {
        $reviewByCustomerId[(int)$reviewCustomer['customer_id']] = $reviewCustomer;
        if (!empty($reviewCustomer['daily_order_id'])) {
            $reviewByOrderId[(int)$reviewCustomer['daily_order_id']] = $reviewCustomer;
        }
    }

    $skipUndoIds = [];
    $unassignedStops = [];
    try {
        $skipIds = array_map('intval', array_column($dailyOrders, 'id'));
        foreach ($demandSummaryAll['customers'] as $reviewCustomer) {
            if (!empty($reviewCustomer['daily_order_id'])) {
                $skipIds[] = (int)$reviewCustomer['daily_order_id'];
            }
        }
        $skipUndoIds = bakery_daily_order_skip_undo_ids($db, $skipIds);
        $unassignedStops = bakery_daily_order_unassigned_stops($db, $selectedDate);
        $unassignedIds = array_map(static function (array $stop): int {
            return (int)$stop['daily_order_id'];
        }, $unassignedStops);
        if ($unassignedIds !== [] && function_exists('bakery_order_lock_states')) {
            $orderLocks += bakery_order_lock_states($db, $unassignedIds);
        }
        $unassignedStops = array_values(array_filter(
            $unassignedStops,
            static function (array $stop) use ($orderLocks): bool {
                $level = (string)($orderLocks[(int)$stop['daily_order_id']]['level'] ?? 'open');
                return $level !== 'invoiced' && $level !== 'delivered';
            }
        ));
    } catch (Throwable $skipListError) {
        error_log('daily order skip list: ' . $skipListError->getMessage());
    }

} catch (Exception $e) {
    echo '<div class="alert alert-danger">Error loading daily orders: ' . htmlspecialchars(bakery_error_message_for_user($e)) . '</div>';
    exit;
}

$pageExceptions = [];
try {
    $pageExceptions = bakery_ops_exceptions_for_date($db, $selectedDate, $pageReturnKey);
} catch (Throwable $e) {
    error_log('daily_orders exceptions: ' . $e->getMessage());
}

$filterExtra = [
    'view' => $viewMode,
    'review' => $reviewFilter,
    'visit' => $visitFilter,
];
if ($pageReturnKey) {
    $filterExtra['return'] = $pageReturnKey;
}
if ($customerSearch !== '') {
    $filterExtra['customer'] = $customerSearch;
}
if ($selectedProductId > 0) {
    $filterExtra['product_id'] = $selectedProductId;
}
$summary = $demandSummaryAll['summary'];
?>

<div class="container">
    <?php echo bakery_ops_render_return_banner($returnTarget, $attentionLabel); ?>
    <div class="page-header">
        <h1><?= htmlspecialchars(bakery_t('page.daily_orders')) ?></h1>
        <?php if ($isNextSellDay): ?>
            <p class="next-sell-day"><?= htmlspecialchars(bakery_t('ux.daily_orders.next_sell')) ?></p>
        <?php endif; ?>
        <div class="button-group">
            <button type="button" class="btn btn-success" onclick="showCreateDatedOrderModal()"<?= $selectedDate < date('Y-m-d') ? ' disabled' : '' ?>>
                <?= htmlspecialchars(bakery_t('daily_orders.create_dated_order')) ?>
            </button>
            <button type="button" class="btn btn-primary" onclick="showGenerateModal()">
                <?= htmlspecialchars(bakery_t('ux.daily_orders.generate_standing')) ?>
            </button>
            <button type="button" class="btn btn-secondary" onclick="generateWeekFromStanding()">
                <?= htmlspecialchars(bakery_t('ux.daily_orders.generate_week')) ?>
            </button>
            <button type="button" class="btn btn-secondary" onclick="showDatePicker()">
                <?= htmlspecialchars(bakery_t('ux.daily_orders.change_date')) ?>
            </button>
            <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('standing_orders_manager.php')): ?>
            <a class="btn btn-outline" href="standing_orders_manager.php"><?= htmlspecialchars(bakery_t('ux.daily_orders.edit_standing')) ?></a>
            <?php endif; ?>
            <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('special_orders.php')): ?>
            <a class="btn btn-outline" href="special_orders.php?date=<?= htmlspecialchars(rawurlencode($selectedDate)) ?>"><?= htmlspecialchars(bakery_t('special_order.open_page')) ?></a>
            <?php endif; ?>
            <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('pan_dulce_quantities.php')): ?>
            <a class="btn btn-outline" href="pan_dulce_quantities.php"><?= htmlspecialchars(bakery_t('nav.item.pan_dulce_quantities')) ?></a>
            <?php endif; ?>
            <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('production.php')): ?>
            <a class="btn btn-outline" href="production.php?date=<?= urlencode($selectedDate) ?>"><?= htmlspecialchars(bakery_t('page.production_baker')) ?></a>
            <?php endif; ?>
            <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('driver_assignment.php')): ?>
            <a class="btn btn-outline" href="driver_assignment.php?date=<?= urlencode($selectedDate) ?>"><?= htmlspecialchars(bakery_t('page.driver_assignment')) ?></a>
            <?php endif; ?>
            <?php /* Destructive actions last, away from Change Date (thumb reach on phones). */ ?>
            <button type="button" class="btn btn-danger" onclick="clearSelectedDay()">
                <?= htmlspecialchars(bakery_t('ux.daily_orders.clear_day')) ?>
            </button>
            <?php if (!empty($unassignedStops)): ?>
                <button type="button" class="btn btn-danger" id="skipUnassignedButton" onclick="showSkipUnassignedModal()">
                    <?= htmlspecialchars(bakery_t('daily_orders.skip_unassigned')) ?>
                </button>
            <?php endif; ?>
        </div>
        <p id="dailyOrdersSkipNote" class="modal-note" hidden></p>
    </div>

    <div class="source-legend">
        <div>
            <strong><?= htmlspecialchars(bakery_t('daily_orders.legend_standing')) ?></strong>
            <span><?= htmlspecialchars(bakery_t('daily_orders.legend_standing_help', ['day' => $dayName])) ?></span>
        </div>
        <div>
            <strong><?= htmlspecialchars(bakery_t('daily_orders.legend_dated')) ?></strong>
            <span><?= htmlspecialchars(bakery_t('daily_orders.legend_dated_help', ['date' => $selectedDateLabel])) ?></span>
        </div>
        <div>
            <strong><?= htmlspecialchars(bakery_t('daily_orders.legend_prior')) ?></strong>
            <span><?= htmlspecialchars(bakery_t('daily_orders.legend_prior_help', ['date' => bakery_localized_date_label((new DateTime($selectedDate))->modify('-1 day'), false)])) ?></span>
        </div>
    </div>
    
    <!-- Date Navigation -->
    <div class="date-navigation">
        <div class="date-info">
            <h2><?php if ($isNextSellDay): ?><?= htmlspecialchars(bakery_t('ux.daily_orders.next_sell')) ?> · <?php endif; ?><?= htmlspecialchars($selectedDateLabel) ?></h2>
            <span class="order-count">
                <?php if ($viewMode === 'visit' && is_array($visitCompare)): ?>
                    <?= htmlspecialchars(bakery_t('daily_orders.visit_stat_standing_route')) ?>: <?= (int)$visitCompare['summary']['today_standing'] ?>
                    · <?= htmlspecialchars(bakery_t('daily_orders.visit_stat_prior_route')) ?>: <?= (int)$visitCompare['summary']['prior_assigned'] ?>
                    · <?= htmlspecialchars(bakery_t('daily_orders.visit_stat_look')) ?>: <?= (int)($visitCompare['summary']['look'] ?? 0) ?>
                <?php else: ?>
                    <?= htmlspecialchars(bakery_t('ux.daily_orders.stats', [
                        'expected' => (int)$summary['expected_customers'],
                        'dated' => (int)$summary['customers_with_daily'],
                        'exceptions' => (int)$summary['changed'] + (int)$summary['missing_daily'] + (int)$summary['one_off'] + (int)$summary['empty_daily'],
                    ])) ?>
                <?php endif; ?>
            </span>
        </div>
        <div class="date-controls">
            <a href="<?= htmlspecialchars(daily_orders_filter_url(date('Y-m-d', strtotime($selectedDate . ' -1 day')), $selectedDriverId, $selectedZone, $groupBy, $filterExtra)) ?>" class="btn btn-outline">← <?= htmlspecialchars(bakery_t('ux.daily_orders.prev_day')) ?></a>
            <a href="<?= htmlspecialchars(daily_orders_filter_url(date('Y-m-d'), $selectedDriverId, $selectedZone, $groupBy, $filterExtra)) ?>" class="btn btn-primary"><?= htmlspecialchars(bakery_t('common.today')) ?></a>
            <a href="<?= htmlspecialchars(daily_orders_filter_url(date('Y-m-d', strtotime($selectedDate . ' +1 day')), $selectedDriverId, $selectedZone, $groupBy, $filterExtra)) ?>" class="btn btn-outline"><?= htmlspecialchars(bakery_t('ux.daily_orders.next_day')) ?> →</a>
        </div>
    </div>

    <div class="view-toggle">
        <a class="btn <?= $viewMode === 'visit' ? 'btn-primary' : 'btn-outline' ?>"
           href="<?= htmlspecialchars(daily_orders_filter_url($selectedDate, $selectedDriverId, $selectedZone, $groupBy, array_merge($filterExtra, ['view' => 'visit', 'visit' => $viewMode === 'visit' ? $visitFilter : 'deviations']))) ?>">
            <?= htmlspecialchars(bakery_t('daily_orders.view_visit')) ?>
        </a>
        <a class="btn <?= $viewMode === 'review' ? 'btn-primary' : 'btn-outline' ?>"
           href="<?= htmlspecialchars(daily_orders_filter_url($selectedDate, $selectedDriverId, $selectedZone, $groupBy, array_merge($filterExtra, ['view' => 'review']))) ?>">
            <?= htmlspecialchars(bakery_t('daily_orders.view_review')) ?>
        </a>
        <a class="btn <?= $viewMode === 'edit' ? 'btn-primary' : 'btn-outline' ?>"
           href="<?= htmlspecialchars(daily_orders_filter_url($selectedDate, $selectedDriverId, $selectedZone, $groupBy, array_merge($filterExtra, ['view' => 'edit']))) ?>">
            <?= htmlspecialchars(bakery_t('daily_orders.view_edit')) ?>
        </a>
    </div>
    
    <form class="order-filters" method="get">
        <input type="hidden" name="date" value="<?= htmlspecialchars($selectedDate) ?>">
        <input type="hidden" name="view" value="<?= htmlspecialchars($viewMode) ?>">
        <?php if ($viewMode !== 'visit'): ?>
            <input type="hidden" name="visit" value="<?= htmlspecialchars($visitFilter) ?>">
        <?php endif; ?>
        <?php if ($viewMode !== 'visit'): ?>
        <fieldset class="filter-group group-by-options">
            <legend><?= htmlspecialchars(bakery_t('daily_orders.group_by_legend')) ?></legend>
            <label><input type="radio" name="group_by" value="driver" <?= $groupBy === 'driver' ? 'checked' : '' ?>> <?= htmlspecialchars(bakery_t('daily_orders.group_by_driver')) ?></label>
            <label><input type="radio" name="group_by" value="zone" <?= $groupBy === 'zone' ? 'checked' : '' ?>> <?= htmlspecialchars(bakery_t('daily_orders.group_by_zone')) ?></label>
        </fieldset>
        <div class="filter-group">
            <label for="review"><?= htmlspecialchars(bakery_t('daily_orders.demand_focus')) ?></label>
            <select id="review" name="review">
                <option value="differences" <?= $reviewFilter === 'differences' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.review_differences')) ?></option>
                <option value="missing" <?= $reviewFilter === 'missing' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.review_missing')) ?></option>
                <option value="changed" <?= $reviewFilter === 'changed' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.review_changed')) ?></option>
                <option value="one_off" <?= $reviewFilter === 'one_off' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.review_one_off')) ?></option>
                <option value="empty" <?= $reviewFilter === 'empty' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('demand.empty_daily_label')) ?></option>
                <option value="routed_zero" <?= $reviewFilter === 'routed_zero' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('demand.review_routed_zero')) ?></option>
                <option value="paused" <?= $reviewFilter === 'paused' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.review_paused')) ?></option>
                <option value="matches" <?= $reviewFilter === 'matches' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.review_matches')) ?></option>
                <option value="all" <?= $reviewFilter === 'all' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.review_all')) ?></option>
            </select>
        </div>
        <?php else: ?>
            <input type="hidden" name="group_by" value="<?= htmlspecialchars($groupBy) ?>">
            <input type="hidden" name="review" value="<?= htmlspecialchars($reviewFilter) ?>">
        <?php endif; ?>
        <?php if ($viewMode === 'visit'): ?>
        <div class="filter-group">
            <label for="visit"><?= htmlspecialchars(bakery_t('daily_orders.visit_focus')) ?></label>
            <select id="visit" name="visit">
                <option value="deviations" <?= $visitFilter === 'deviations' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.visit_deviations')) ?></option>
                <option value="today_standing" <?= $visitFilter === 'today_standing' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.visit_today_standing')) ?></option>
                <option value="yesterday_went" <?= $visitFilter === 'yesterday_went' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.visit_yesterday_went')) ?></option>
                <option value="consecutive" <?= $visitFilter === 'consecutive' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.visit_consecutive')) ?></option>
                <option value="extra_yesterday" <?= $visitFilter === 'extra_yesterday' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.visit_prior_only')) ?></option>
                <option value="overdue" <?= $visitFilter === 'overdue' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.visit_overdue')) ?></option>
                <option value="all" <?= $visitFilter === 'all' ? 'selected' : '' ?>><?= htmlspecialchars(bakery_t('daily_orders.visit_all')) ?></option>
            </select>
        </div>
        <?php endif; ?>
        <div class="filter-group">
            <label for="customer"><?= htmlspecialchars(bakery_t('daily_orders.customer')) ?></label>
            <input type="search" id="customer" name="customer" value="<?= htmlspecialchars($customerSearch) ?>" placeholder="<?= htmlspecialchars(bakery_t('daily_orders.search_name')) ?>" enterkeyhint="search" autocomplete="off">
        </div>
        <?php if ($viewMode !== 'visit'): ?>
        <div class="filter-group">
            <label for="product_id"><?= htmlspecialchars(bakery_t('daily_orders.filter_product')) ?></label>
            <select id="product_id" name="product_id">
                <option value=""><?= htmlspecialchars(bakery_t('daily_orders.all_products')) ?></option>
                <?php foreach ($products as $product): ?>
                    <option value="<?= (int)$product['id'] ?>" <?= $selectedProductId === (int)$product['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($product['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="filter-group">
            <label for="driver_id"><?= htmlspecialchars(bakery_t('daily_orders.group_by_driver')) ?></label>
            <select id="driver_id" name="driver_id">
                <option value=""><?= htmlspecialchars(bakery_t('daily_orders.all_driver_routes')) ?></option>
                <?php foreach ($drivers as $driver): ?>
                    <option value="<?= (int)$driver['id'] ?>" <?= $selectedDriverId === (int)$driver['id'] ? 'selected' : '' ?>><?= htmlspecialchars($driver['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-group">
            <label for="zone"><?= htmlspecialchars(bakery_t('daily_orders.group_by_zone')) ?></label>
            <select id="zone" name="zone">
                <option value=""><?= htmlspecialchars(bakery_t('daily_orders.all_zones')) ?></option>
                <?php foreach ($zones as $zone): ?>
                    <option value="<?= htmlspecialchars($zone) ?>" <?= $selectedZone === $zone ? 'selected' : '' ?>><?= htmlspecialchars($zone) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-primary"><?= htmlspecialchars(bakery_t('daily_orders.apply_filters')) ?></button>
        <?php
            $visitFiltersDirty = $viewMode === 'visit' && $visitFilter !== 'deviations';
            $reviewFiltersDirty = $viewMode !== 'visit' && $reviewFilter !== 'differences';
            $commonFiltersDirty = $selectedDriverId > 0 || $selectedZone !== '' || $customerSearch !== '' || ($viewMode !== 'visit' && $selectedProductId > 0);
        ?>
        <?php if ($visitFiltersDirty || $reviewFiltersDirty || $commonFiltersDirty): ?>
            <a href="<?= htmlspecialchars(daily_orders_filter_url($selectedDate, 0, '', $groupBy, [
                'view' => $viewMode,
                'review' => 'differences',
                'visit' => $viewMode === 'visit' ? 'deviations' : $visitFilter,
            ])) ?>" class="btn btn-outline"><?= htmlspecialchars(bakery_t('daily_orders.clear_filters')) ?></a>
        <?php endif; ?>
    </form>

    <?php if ($viewMode === 'visit' && is_array($visitCompare)): ?>
    <?php
        $priorShort = date('D, M j', strtotime($visitCompare['prior_date']));
        $visitSummary = $visitCompare['summary'];
        $visitDrivers = $visitCompare['drivers'] ?? [];
        $yesterdayCell = static function (array $vc): string {
            $kind = $vc['prior']['visit_kind'] ?? 'none';
            if ($kind === 'delivered') {
                return bakery_t('daily_orders.visit_cell_delivered');
            }
            if ($kind === 'assigned') {
                return bakery_t('daily_orders.visit_cell_on_route');
            }
            return '-';
        };
        $callClass = static function (string $call): string {
            if (in_array($call, ['overdue', 'missed_yesterday'], true)) {
                return 'missing_daily';
            }
            if (in_array($call, ['back_to_back', 'extra_yesterday', 'not_on_today_route'], true)) {
                return 'changed';
            }
            if ($call === 'one_off_today') {
                return 'one_off';
            }
            return 'matches';
        };
    ?>
    <section class="demand-review visit-compare" id="visit-compare">
        <div class="demand-review-header">
            <h2><?= htmlspecialchars(bakery_t('daily_orders.visit_title')) ?></h2>
            <p>
                <?= htmlspecialchars(bakery_t('daily_orders.visit_lead', [
                    'today' => date('l, M j', strtotime($selectedDate)),
                    'prior' => date('l, M j', strtotime($visitCompare['prior_date'])),
                ])) ?>
            </p>
        </div>

        <div class="demand-summary-grid">
            <div class="demand-stat">
                <span class="demand-stat-label"><?= htmlspecialchars(bakery_t('daily_orders.visit_stat_standing_route')) ?></span>
                <span class="demand-stat-value"><?= (int)$visitSummary['today_standing'] ?></span>
                <span class="demand-stat-sub"><?= htmlspecialchars($dayName) ?></span>
            </div>
            <div class="demand-stat">
                <span class="demand-stat-label"><?= htmlspecialchars(bakery_t('daily_orders.visit_stat_prior_route')) ?></span>
                <span class="demand-stat-value"><?= (int)$visitSummary['prior_assigned'] ?></span>
                <span class="demand-stat-sub"><?= htmlspecialchars($priorShort) ?></span>
            </div>
            <div class="demand-stat <?= (int)($visitSummary['look'] ?? 0) > 0 ? 'is-warn' : '' ?>">
                <span class="demand-stat-label"><?= htmlspecialchars(bakery_t('daily_orders.visit_stat_look')) ?></span>
                <span class="demand-stat-value"><?= (int)($visitSummary['look'] ?? 0) ?></span>
                <span class="demand-stat-sub"><?= htmlspecialchars(bakery_t('daily_orders.visit_stat_look_sub')) ?></span>
            </div>
            <div class="demand-stat <?= (int)($visitSummary['back_to_back'] ?? 0) > 0 ? 'is-warn' : '' ?>">
                <span class="demand-stat-label"><?= htmlspecialchars(bakery_t('daily_orders.visit_stat_consecutive')) ?></span>
                <span class="demand-stat-value"><?= (int)($visitSummary['back_to_back'] ?? $visitSummary['consecutive']) ?></span>
                <span class="demand-stat-sub"><?= htmlspecialchars(bakery_t('daily_orders.visit_stat_consecutive_sub')) ?></span>
            </div>
            <div class="demand-stat <?= (int)($visitSummary['extra_yesterday'] ?? 0) > 0 ? 'is-warn' : '' ?>">
                <span class="demand-stat-label"><?= htmlspecialchars(bakery_t('daily_orders.visit_stat_extra')) ?></span>
                <span class="demand-stat-value"><?= (int)($visitSummary['extra_yesterday'] ?? 0) ?></span>
                <span class="demand-stat-sub"><?= htmlspecialchars($priorShort) ?></span>
            </div>
        </div>

        <p class="visit-board-actions">
            <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('driver_assignment.php')): ?>
            <a class="btn btn-primary" href="driver_assignment.php?date=<?= urlencode($selectedDate) ?>"><?= htmlspecialchars(bakery_t('daily_orders.visit_open_today_route')) ?></a>
            <?php endif; ?>
            <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('driver_assignment.php')): ?>
            <a class="btn btn-outline" href="driver_assignment.php?date=<?= urlencode($visitCompare['prior_date']) ?>"><?= htmlspecialchars(bakery_t('daily_orders.visit_open_prior_route')) ?></a>
            <?php endif; ?>
            <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('standing_routes.php')): ?>
            <a class="btn btn-outline" href="standing_routes.php"><?= htmlspecialchars(bakery_t('daily_orders.visit_open_standing_routes')) ?></a>
            <?php endif; ?>
        </p>

        <?php if (empty($visitDrivers)): ?>
            <div class="empty-state compact-empty">
                <h3><?= htmlspecialchars(bakery_t('daily_orders.visit_empty')) ?></h3>
                <p><?= htmlspecialchars(bakery_t('daily_orders.visit_empty_help')) ?></p>
            </div>
        <?php else: ?>
            <?php foreach ($visitDrivers as $vg): ?>
                <section class="visit-driver-board" id="visit-driver-<?= (int)$vg['driver_id'] ?>">
                    <div class="visit-driver-head">
                        <div>
                            <h3><?= htmlspecialchars($vg['driver_name'] !== '' ? $vg['driver_name'] : bakery_t('daily_orders.visit_unassigned')) ?></h3>
                            <p>
                                <?= (int)$vg['standing_count'] ?> <?= htmlspecialchars(bakery_t('daily_orders.visit_stat_standing_route')) ?>
                                · <?= (int)$vg['prior_count'] ?> <?= htmlspecialchars(bakery_t('daily_orders.visit_stat_prior_route')) ?>
                                · <?= (int)$vg['look_count'] ?> <?= htmlspecialchars(bakery_t('daily_orders.visit_stat_look')) ?>
                            </p>
                        </div>
                        <?php if ((int)$vg['driver_id'] > 0): ?>
                            <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('driver_assignment.php')): ?>
                            <a class="btn btn-small btn-primary" href="driver_assignment.php?date=<?= urlencode($selectedDate) ?>&driver_id=<?= (int)$vg['driver_id'] ?>"><?= htmlspecialchars(bakery_t('daily_orders.visit_open_today_route')) ?></a>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <div class="visit-route-scan">
                        <div class="visit-route-col">
                            <h4><?= htmlspecialchars(bakery_t('daily_orders.visit_standing_list', ['day' => $dayName])) ?> · <?= (int)$vg['standing_count'] ?></h4>
                            <?php if (empty($vg['standing_names'])): ?>
                                <p class="muted"><?= htmlspecialchars(bakery_t('daily_orders.visit_no_standing_stops')) ?></p>
                            <?php else: ?>
                                <p class="visit-stop-pills">
                                    <?php foreach ($vg['standing_names'] as $pill): ?>
                                        <span class="visit-pill"><?= htmlspecialchars($pill['customer_name']) ?></span>
                                    <?php endforeach; ?>
                                </p>
                            <?php endif; ?>
                        </div>
                        <div class="visit-route-col">
                            <h4><?= htmlspecialchars(bakery_t('daily_orders.visit_yesterday_list')) ?> · <?= (int)$vg['prior_count'] ?></h4>
                            <?php if (empty($vg['prior_names'])): ?>
                                <p class="muted"><?= htmlspecialchars(bakery_t('daily_orders.visit_no_yesterday_stops')) ?></p>
                            <?php else: ?>
                                <p class="visit-stop-pills">
                                    <?php foreach ($vg['prior_names'] as $pill): ?>
                                        <span class="visit-pill<?= !empty($pill['is_extra']) ? ' is-extra' : '' ?>"<?php if (!empty($pill['is_extra'])): ?> title="<?= htmlspecialchars(bakery_t('daily_orders.visit_pill_extra')) ?>"<?php endif; ?>>
                                            <?= htmlspecialchars($pill['customer_name']) ?>
                                            <?php if (!empty($pill['is_extra'])): ?>
                                                <em><?= htmlspecialchars(bakery_t('daily_orders.visit_pill_extra')) ?></em>
                                            <?php endif; ?>
                                        </span>
                                    <?php endforeach; ?>
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if (empty($vg['stops'])): ?>
                        <p class="visit-no-look"><?= htmlspecialchars(bakery_t('daily_orders.visit_no_look')) ?></p>
                    <?php else: ?>
                    <div class="review-table-scroll">
                    <table class="items-table compact-table visit-route-table">
                        <thead>
                            <tr>
                                <th><?= htmlspecialchars(bakery_t('daily_orders.visit_col_stop')) ?></th>
                                <th><?= htmlspecialchars(bakery_t('daily_orders.visit_col_standing_route', ['day' => $dayName])) ?></th>
                                <th><?= htmlspecialchars(bakery_t('daily_orders.visit_col_prior', ['date' => $priorShort])) ?></th>
                                <th><?= htmlspecialchars(bakery_t('daily_orders.visit_last_actual')) ?></th>
                                <th><?= htmlspecialchars(bakery_t('daily_orders.visit_col_look')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($vg['stops'] as $vc): ?>
                                <?php $call = (string)($vc['route_call'] ?? 'other'); ?>
                                <tr class="<?= !empty($vc['flags']['is_deviation']) ? 'row-diff' : 'row-match' ?>">
                                    <td>
                                        <a href="customer_record.php?customer_id=<?= (int)$vc['customer_id'] ?>&date=<?= urlencode($selectedDate) ?>"><?= htmlspecialchars($vc['customer_name']) ?></a>
                                        <?php if (!empty($vc['zone_label'])): ?>
                                            <div class="muted"><?= htmlspecialchars($vc['zone_label']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($vc['flags']['on_standing_today'])): ?>
                                            <?= htmlspecialchars(bakery_t('daily_orders.visit_cell_yes')) ?>
                                        <?php else: ?>
 <span class="muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php $priorLabel = $yesterdayCell($vc); ?>
                                        <?php if ($priorLabel === '-'): ?>
 <span class="muted">-</span>
                                        <?php else: ?>
                                            <?= htmlspecialchars($priorLabel) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($vc['last_actual_label'])): ?>
                                            <?= htmlspecialchars($vc['last_actual_label']) ?>
                                        <?php else: ?>
 <span class="muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="state-badge state-<?= htmlspecialchars($callClass($call)) ?>">
                                            <?= htmlspecialchars(bakery_t('daily_orders.visit_call_' . $call)) ?>
                                        </span>
                                        <?php if (!empty($vc['flags']['today_missing_dated'])): ?>
                                            <button type="button" class="btn btn-small btn-outline" onclick="applyStandingToDated(<?= (int)$vc['customer_id'] ?>, false)"><?= htmlspecialchars(bakery_t('daily_orders.visit_add_stop')) ?></button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($viewMode !== 'visit'): ?>
    <?php
        $reviewFocusKeys = [
            'differences' => 'daily_orders.review_differences',
            'missing' => 'daily_orders.review_missing',
            'changed' => 'daily_orders.review_changed',
            'one_off' => 'daily_orders.review_one_off',
            'empty' => 'demand.empty_daily_label',
            'routed_zero' => 'demand.review_routed_zero',
            'paused' => 'daily_orders.review_paused',
            'matches' => 'daily_orders.review_matches',
            'all' => 'daily_orders.review_all',
        ];
        $reviewFocusLabel = isset($reviewFocusKeys[$reviewFilter]) ? bakery_t($reviewFocusKeys[$reviewFilter]) : str_replace('_', ' ', (string)$reviewFilter);
    ?>
    <!-- Demand Review -->
    <section class="demand-review" id="demand-review">
        <div class="demand-review-header">
            <h2><?= htmlspecialchars(bakery_t('daily_orders.review_title')) ?></h2>
            <p><?= htmlspecialchars(bakery_t('daily_orders.review_intro', ['day' => $dayName])) ?></p>
        </div>

        <div class="demand-summary-grid">
            <div class="demand-stat">
                <span class="demand-stat-label"><?= htmlspecialchars(bakery_t('daily_orders.stat_expected')) ?></span>
                <span class="demand-stat-value"><?= (int)$summary['expected_customers'] ?></span>
                <span class="demand-stat-sub"><?= htmlspecialchars(bakery_t_count('daily_orders.stat_units_one', 'daily_orders.stat_units_many', (int)$summary['standing_units'])) ?></span>
            </div>
            <div class="demand-stat">
                <span class="demand-stat-label"><?= htmlspecialchars(bakery_t('daily_orders.stat_with_dated')) ?></span>
                <span class="demand-stat-value"><?= (int)$summary['customers_with_daily'] ?></span>
                <span class="demand-stat-sub"><?= htmlspecialchars(bakery_t_count('daily_orders.stat_units_one', 'daily_orders.stat_units_many', (int)$summary['daily_units'])) ?></span>
            </div>
            <div class="demand-stat <?= (int)$summary['missing_daily'] > 0 ? 'is-alert' : '' ?>">
                <span class="demand-stat-label"><?= htmlspecialchars(bakery_t('daily_orders.review_missing')) ?></span>
                <span class="demand-stat-value"><?= (int)$summary['missing_daily'] ?></span>
                <span class="demand-stat-sub"><?= htmlspecialchars(bakery_t('daily_orders.stat_missing_sub')) ?></span>
            </div>
            <div class="demand-stat <?= (int)$summary['changed'] > 0 ? 'is-warn' : '' ?>">
                <span class="demand-stat-label"><?= htmlspecialchars(bakery_t('daily_orders.stat_changed')) ?></span>
                <span class="demand-stat-value"><?= (int)$summary['changed'] ?></span>
                <span class="demand-stat-sub"><?= htmlspecialchars(bakery_t('daily_orders.stat_changed_sub')) ?></span>
            </div>
            <div class="demand-stat">
                <span class="demand-stat-label"><?= htmlspecialchars(bakery_t('daily_orders.review_one_off')) ?></span>
                <span class="demand-stat-value"><?= (int)$summary['one_off'] ?></span>
                <span class="demand-stat-sub"><?= htmlspecialchars(bakery_t('daily_orders.stat_one_off_sub')) ?></span>
            </div>
            <div class="demand-stat">
                <span class="demand-stat-label"><?= htmlspecialchars(bakery_t('daily_orders.stat_delta')) ?></span>
                <span class="demand-stat-value"><?= ((int)$summary['unit_delta'] > 0 ? '+' : '') . (int)$summary['unit_delta'] ?></span>
                <span class="demand-stat-sub"><?= htmlspecialchars(bakery_t('daily_orders.stat_delta_sub', ['matches' => (int)$summary['matches'], 'paused' => (int)$summary['paused'], 'empty' => (int)$summary['empty_daily']])) ?></span>
            </div>
        </div>

        <?php if ((int)$demandSummaryAll['advanced_status_count'] > 0): ?>
            <div class="demand-ops-warning">
                <?= htmlspecialchars(bakery_t_count('daily_orders.progressed_warning_one', 'daily_orders.progressed_warning_many', (int)$demandSummaryAll['advanced_status_count'])) ?>
            </div>
        <?php endif; ?>

        <?php
        $productDiffs = array_values(array_filter(
            $demandSummaryAll['product_totals'],
            function ($p) {
                return (int)$p['standing_qty'] !== (int)$p['daily_qty'];
            }
        ));
        ?>
        <?php if (!empty($productDiffs)): ?>
            <div class="product-diff-panel">
                <h3><?= htmlspecialchars(bakery_t('daily_orders.product_diff_title')) ?></h3>
                <div class="review-table-scroll">
                <table class="items-table compact-table">
                    <thead>
                        <tr>
                            <th><?= htmlspecialchars(bakery_t('daily_orders.filter_product')) ?></th>
                            <th><?= htmlspecialchars(bakery_t('daily_orders.col_standing')) ?></th>
                            <th><?= htmlspecialchars(bakery_t('daily_orders.col_dated')) ?></th>
                            <th><?= htmlspecialchars(bakery_t('daily_orders.col_delta')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_slice($productDiffs, 0, 20) as $pt): ?>
                            <?php $delta = (int)$pt['daily_qty'] - (int)$pt['standing_qty']; ?>
                            <tr>
                                <td><?= htmlspecialchars($pt['product_name']) ?></td>
                                <td><span class="qty-standing"><?= (int)$pt['standing_qty'] ?></span></td>
                                <td><span class="qty-daily"><?= (int)$pt['daily_qty'] ?></span></td>
                                <td class="<?= $delta === 0 ? '' : ($delta > 0 ? 'delta-up' : 'delta-down') ?>">
                                    <?= ($delta > 0 ? '+' : '') . $delta ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php if (count($productDiffs) > 20): ?>
                    <p class="modal-note"><?= htmlspecialchars(bakery_t('daily_orders.product_diff_top20')) ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="review-customer-list">
            <h3>
                <?= htmlspecialchars(bakery_t('daily_orders.customer_demand')) ?>
                <span><?= htmlspecialchars(bakery_t('daily_orders.customer_demand_summary', ['count' => count($demandReviewCustomers), 'focus' => $reviewFocusLabel])) ?></span>
            </h3>

            <?php if (empty($demandReviewCustomers)): ?>
                <div class="empty-state compact-empty">
                    <h3><?= htmlspecialchars(bakery_t('daily_orders.review_empty_title')) ?></h3>
                    <p>
                        <?php if ($reviewFilter === 'differences' && (int)$summary['expected_customers'] + (int)$summary['customers_with_daily'] > 0): ?>
                            <?= htmlspecialchars(bakery_t('daily_orders.review_empty_all_match')) ?>
                        <?php elseif ((int)$summary['expected_customers'] === 0 && (int)$summary['customers_with_daily'] === 0): ?>
                            <?= htmlspecialchars(bakery_t('daily_orders.review_empty_nothing')) ?>
                        <?php else: ?>
                            <?= htmlspecialchars(bakery_t('daily_orders.review_empty_broader')) ?>
                        <?php endif; ?>
                    </p>
                </div>
            <?php else: ?>
                <?php
                $reviewDatedObj = DateTime::createFromFormat('!Y-m-d', (string)$selectedDate);
                $reviewDatedLabel = $reviewDatedObj ? bakery_localized_date_label($reviewDatedObj) : (string)$selectedDate;
                ?>
                <?php foreach ($demandReviewCustomers as $rc): ?>
                    <article class="review-card state-<?= htmlspecialchars($rc['state']) ?><?= in_array($rc['state'], ['missing_daily', 'empty_daily'], true) ? ' ops-attention-row' : '' ?>" id="customer-<?= (int)$rc['customer_id'] ?>">
                        <div class="review-card-header">
                            <div>
                                <h4><a href="customer_record.php?customer_id=<?= (int)$rc['customer_id'] ?>&date=<?= urlencode($selectedDate) ?>" style="color:inherit;text-decoration:none"><?= htmlspecialchars($rc['customer_name']) ?></a></h4>
                                <?php
                                $chipFlags = [];
                                if (($rc['state'] ?? '') === 'missing_daily') {
                                    $chipFlags['missing_daily'] = true;
                                }
                                if (($rc['state'] ?? '') === 'empty_daily') {
                                    $chipFlags['empty_daily'] = true;
                                }
                                echo bakery_ops_render_row_chips($pageExceptions, [
                                    'customer_id' => (int)$rc['customer_id'],
                                    'daily_order_id' => (int)($rc['daily_order_id'] ?? 0),
                                    'flags' => $chipFlags,
                                ], ['date' => $selectedDate, 'return' => (string)$pageReturnKey, 'daily_order_id' => (int)($rc['daily_order_id'] ?? 0)]);
                                ?>
                                <p>
                                    <?= htmlspecialchars($rc['zone_label']) ?>
                                    <?php if (!empty($rc['route_driver_name'])): ?>
                                        · <?= htmlspecialchars($rc['route_driver_name']) ?>
                                    <?php endif; ?>
                                    <?php if (!empty($rc['status'])): ?>
                                        <?php
                                        $rcStatusKey = 'customer_record.order_status_' . (string)$rc['status'];
                                        $rcStatusLabel = bakery_t($rcStatusKey);
                                        if ($rcStatusLabel === $rcStatusKey) {
                                            $rcStatusLabel = str_replace('_', ' ', (string)$rc['status']);
                                        }
                                        ?>
                                        · <?= htmlspecialchars(bakery_t('daily_orders.review_status', ['status' => $rcStatusLabel])) ?>
                                    <?php endif; ?>
                                </p>
                            </div>
                            <div class="review-badges">
                                <span class="state-badge state-<?= htmlspecialchars($rc['state']) ?>" title="<?= htmlspecialchars(bakery_demand_review_state_help($rc['state'])) ?>">
                                    <?= htmlspecialchars(bakery_demand_review_state_label($rc['state'])) ?>
                                </span>
                                <?php if (!empty($rc['paused'])): ?>
                                    <span class="state-badge state-paused"><?= htmlspecialchars(bakery_t('daily_orders.visit_chip_paused')) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($rc['is_advanced'])): ?>
                                    <span class="state-badge state-advanced"><?= htmlspecialchars(bakery_t('daily_orders.review_in_pipeline')) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="review-table-scroll">
                        <table class="items-table compact-table">
                            <thead>
                                <tr>
                                    <th><?= htmlspecialchars(bakery_t('daily_orders.filter_product')) ?></th>
                                    <th><?= htmlspecialchars(bakery_t('daily_orders.col_standing')) ?> (<?= htmlspecialchars($dayName) ?>)</th>
                                    <th><?= htmlspecialchars(bakery_t('daily_orders.col_dated')) ?> (<?= htmlspecialchars($reviewDatedLabel) ?>)</th>
                                    <th><?= htmlspecialchars(bakery_t('delivery_review.col_note')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $lines = $rc['line_map'];
                                if ($reviewFilter !== 'all' && $reviewFilter !== 'matches' && !empty($rc['diff_lines'])) {
                                    $diffIds = array_column($rc['diff_lines'], 'product_id');
                                    $lines = array_filter($lines, function ($line) use ($diffIds) {
                                        return in_array((int)$line['product_id'], $diffIds, true);
                                    });
                                }
                                if (empty($lines)):
                                ?>
                                    <tr>
                                        <td colspan="4"><?= htmlspecialchars(bakery_t('daily_orders.review_no_lines')) ?></td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($lines as $line): ?>
                                        <?php
                                        $s = $line['standing_qty'];
                                        $d = $line['daily_qty'];
                                        $note = bakery_t('daily_orders.review_note_matches');
                                        if ($s !== null && $d === null) {
                                            $note = bakery_t('daily_orders.review_note_standing_only');
                                        } elseif ($s !== null && $d !== null && (int)$d === 0 && (int)$s > 0) {
                                            $note = bakery_t('ux.daily_orders.removed_one_day');
                                        } elseif ($s === null && $d !== null) {
                                            $note = bakery_t('daily_orders.review_note_dated_only');
                                        } elseif ($s !== null && $d !== null && (int)$s !== (int)$d) {
                                            $note = bakery_t('daily_orders.review_note_changed');
                                        } elseif ($s === null && $d === null) {
                                            $note = '-';
                                        }
                                        ?>
                                        <tr class="<?= ($s !== null && $d !== null && (int)$s === (int)$d) ? 'row-match' : 'row-diff' ?>">
                                            <td><?= htmlspecialchars($line['product_name']) ?></td>
                                            <td>
                                                <?php if ($s === null): ?>
 <span class="muted">-</span>
                                                <?php else: ?>
                                                    <span class="qty-standing"><?= (int)$s ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($d === null): ?>
 <span class="muted">-</span>
                                                <?php else: ?>
                                                    <span class="qty-daily"<?php if (!empty($rc['daily_order_id'])): ?> data-review-order="<?= (int)$rc['daily_order_id'] ?>" data-review-product="<?= (int)$line['product_id'] ?>"<?php endif; ?>><?= (int)$d ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= htmlspecialchars($note) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                        </div>

                        <div class="review-card-actions">
                            <?php if (!empty($rc['daily_order_id'])): ?>
                                <?php
                                    $reviewPositive = 0;
                                    foreach ($rc['line_map'] ?? [] as $reviewLine) {
                                        if ($reviewLine['daily_qty'] !== null && (int)$reviewLine['daily_qty'] > 0) {
                                            $reviewPositive++;
                                        }
                                    }
                                    $reviewUndo = $reviewPositive === 0 && !empty($skipUndoIds[(int)$rc['daily_order_id']]);
                                ?>
                                <?php
                                    $reviewLock = $orderLocks[(int)$rc['daily_order_id']] ?? ['level' => 'open'];
                                    $reviewLockLevel = (string)($reviewLock['level'] ?? 'open');
                                ?>
                                <?php if ($reviewLockLevel === 'open' && ($reviewPositive > 0 || $reviewUndo)): ?>
                                    <?php daily_orders_render_skip_button(
                                        (int)$rc['daily_order_id'],
                                        (string)$rc['customer_name'],
                                        $reviewUndo,
                                        !empty($rc['is_advanced'])
                                    ); ?>
                                <?php endif; ?>
                                <a class="btn btn-small btn-primary"
                                   href="<?= htmlspecialchars(daily_orders_filter_url($selectedDate, $selectedDriverId, $selectedZone, $groupBy, array_merge($filterExtra, ['view' => 'edit', 'review' => 'all']))) ?>#order-<?= (int)$rc['daily_order_id'] ?>">
                                    <?= htmlspecialchars(bakery_t('driver_assignment.edit_dated_order')) ?>
                                </a>
                                <?php if ($rc['state'] === 'empty_daily' && $reviewLockLevel !== 'invoiced'): ?>
                                    <button type="button"
                                            class="btn btn-small btn-outline-danger"
                                            onclick="removeDatedOrder(<?= (int)$rc['daily_order_id'] ?>, <?= bakery_json_for_attr($rc['customer_name']) ?>, false, <?= $reviewLockLevel === 'delivered' ? 'true' : 'false' ?>)">
                                        <?= htmlspecialchars(bakery_t('daily_orders.remove_dated_order')) ?>
                                    </button>
                                <?php endif; ?>
                            <?php elseif ($rc['state'] === 'missing_daily'): ?>
                                <span class="review-hint"><?= htmlspecialchars(bakery_t('ux.daily_orders.missing_hint')) ?></span>
                            <?php endif; ?>
                            <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('standing_orders_manager.php')): ?>
                            <a class="btn btn-small btn-outline" href="standing_orders_manager.php"><?= htmlspecialchars(bakery_t('ux.daily_orders.edit_standing')) ?></a>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($viewMode === 'edit'): ?>
    <section class="dated-orders-section" id="dated-orders">
        <div class="demand-review-header">
            <h2>Edit dated orders for <?= htmlspecialchars(date('l, F j, Y', strtotime($selectedDate))) ?></h2>
            <p class="date-scope-banner">
                Quantity and product changes below apply <strong>only to this date</strong>.
                They do not change standing/recurring forecast. Use Standing Orders to edit the template.
            </p>
        </div>

    <!-- Orders List -->
    <?php if (empty($dailyOrders)): ?>
        <div class="empty-state">
            <h3><?= htmlspecialchars(bakery_t('ux.daily_orders.empty_title')) ?></h3>
            <p>
                <?= htmlspecialchars(bakery_t('ux.daily_orders.empty_body', [
                    'count' => (int)$summary['expected_customers'],
                    'day' => $dayName,
                ])) ?>
            </p>
            <button class="btn btn-primary" onclick="showGenerateModal()">
                <?= htmlspecialchars(bakery_t('ux.daily_orders.generate_standing')) ?>
            </button>
        </div>
    <?php else: ?>
        <?php
        $ordersByGroup = [];
        foreach ($dailyOrders as $order) {
            $groupName = $groupBy === 'zone'
                ? ($order['zone_label'] ?? ($order['zone'] ?: 'No Zone'))
                : ($order['route_driver_name'] ?: 'Unassigned route');
            $ordersByGroup[$groupName][] = $order;
        }
        ?>
        <div class="orders-list">
            <?php foreach ($ordersByGroup as $groupName => $groupOrders): ?>
                <section class="order-group">
                    <h2><?= $groupBy === 'zone' ? 'Zone: ' : 'Driver route: ' ?><?= htmlspecialchars($groupName) ?> <span>(<?= count($groupOrders) ?>)</span></h2>
                    <?php foreach ($groupOrders as $order): ?>
                <?php
                    $orderReview = $reviewByOrderId[(int)$order['id']] ?? null;
                    $orderState = $orderReview['state'] ?? 'one_off';
                    $isAdvanced = !empty($orderReview['is_advanced']) || bakery_demand_review_is_advanced_status($order['status'], null);
                    $orderLock = $orderLocks[(int)$order['id']] ?? ['locked' => false, 'level' => 'open', 'reason' => ''];
                    $orderLockLevel = (string)($orderLock['level'] ?? 'open');
                    $orderInvoiced = $orderLockLevel === 'invoiced';
                    $orderDelivered = $orderLockLevel === 'delivered';
                    $standingByProduct = [];
                    if ($orderReview) {
                        foreach ($orderReview['line_map'] as $line) {
                            if ($line['standing_qty'] !== null) {
                                $standingByProduct[(int)$line['product_id']] = (int)$line['standing_qty'];
                            }
                        }
                    }
                ?>
                <div class="order-card state-<?= htmlspecialchars($orderState) ?>" id="order-<?= (int)$order['id'] ?>" data-advanced="<?= $isAdvanced ? '1' : '0' ?>">
                    <div class="order-header">
                        <div class="customer-info">
                            <h3><a href="customer_record.php?customer_id=<?= (int)$order['customer_id'] ?>&date=<?= urlencode($selectedDate) ?>" style="color:inherit;text-decoration:none"><?= htmlspecialchars($order['customer_name']) ?></a></h3>
                            <p class="address"><?= htmlspecialchars($order['address']) ?></p>
                            <p class="address">
                                Dated order for <?= htmlspecialchars(date('D, M j', strtotime($selectedDate))) ?>
                                · <?= htmlspecialchars(bakery_demand_review_state_label($orderState)) ?>
                            </p>
                        </div>
                        <div class="order-status">
                            <span class="status-badge status-<?= $order['status'] ?>">
                                <?= ucwords(str_replace('_', ' ', $order['status'])) ?>
                            </span>
                            <?php if (!empty($repriceOpenIds[(int)$order['id']])): ?>
                                <button type="button" class="btn btn-small" onclick="repriceOrderFromCatalog(<?= (int)$order['id'] ?>)">
                                    <?= htmlspecialchars(bakery_t('reprice.order_button')) ?>
                                </button>
                            <?php endif; ?>
                            <?php
                                $skipPositive = 0;
                                foreach ($orderItems[$order['id']] ?? [] as $skipLine) {
                                    if ((int)$skipLine['quantity'] > 0) {
                                        $skipPositive++;
                                    }
                                }
                                $skipUndo = $skipPositive === 0 && !empty($skipUndoIds[(int)$order['id']]);
                            ?>
                            <?php if (!$orderInvoiced && !$orderDelivered && ($orderItems[$order['id']] ?? []) !== [] && ($skipPositive > 0 || $skipUndo)): ?>
                                <?php daily_orders_render_skip_button(
                                    (int)$order['id'],
                                    (string)$order['customer_name'],
                                    $skipUndo,
                                    $isAdvanced
                                ); ?>
                            <?php endif; ?>
                            <span class="state-badge state-<?= htmlspecialchars($orderState) ?>">
                                <?= htmlspecialchars(bakery_demand_review_state_label($orderState)) ?>
                            </span>
                        </div>
                        <div class="order-total">
                            <strong data-order-total="<?= (int)$order['id'] ?>">$<?= number_format((float)$order['total_amount'], 2) ?></strong>
                        </div>
                    </div>
                    
                    <div class="order-body">
                        <?php if ($orderDelivered): ?>
                            <div class="demand-ops-warning compact-warning order-lock-warn">
                                <?= htmlspecialchars(bakery_order_lock_text('order_lock.delivered_warn', 'Delivered: the price stays as delivered.')) ?>
                            </div>
                        <?php elseif ($orderInvoiced): ?>
                            <div class="demand-ops-warning compact-warning order-lock-warn">
                                <?= htmlspecialchars(bakery_order_lock_text('order_lock.invoiced_readonly', 'This order is invoiced. Lines stay as billed. Request a credit to change the amount.')) ?>
                            </div>
                        <?php elseif ($isAdvanced): ?>
                            <div class="demand-ops-warning compact-warning">
                                This dated order appears progressed in production/delivery
                                (<?= htmlspecialchars(str_replace('_', ' ', $order['status'])) ?>).
                                Changing quantities here updates operational demand for this date only.
                            </div>
                        <?php endif; ?>

                        <!-- Order Items -->
                        <?php if (isset($orderItems[$order['id']]) || isset($orderCredits[$order['id']])): ?>
                            <div class="order-items">
                                <table class="items-table">
                                    <thead>
                                        <tr>
                                            <th>Product</th>
                                            <th>Standing</th>
                                            <th>Dated qty <small>(this date)</small></th>
                                            <th>Delivered</th>
                                            <th>Unit Price</th>
                                            <th>Total</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($orderItems[$order['id']] ?? [] as $item): ?>
                                            <?php
                                                $standingQty = $standingByProduct[(int)$item['product_id']] ?? null;
                                                $removedForDay = $standingQty !== null && (int)$standingQty > 0 && (int)$item['quantity'] === 0;
                                                $differs = $standingQty !== null && (int)$standingQty !== (int)$item['quantity'];
                                                $dailyOnly = $standingQty === null;
                                            ?>
                                            <tr class="<?= $differs || $dailyOnly ? 'row-diff' : 'row-match' ?>">
                                                <td>
                                                    <?= htmlspecialchars($item['product_name']) ?>
                                                    <?php if ($removedForDay): ?>
                                                        <div class="source-tag"><?= htmlspecialchars(bakery_t('ux.daily_orders.removed_one_day')) ?></div>
                                                    <?php elseif ($dailyOnly): ?>
                                                        <div class="source-tag">Dated only</div>
                                                    <?php elseif ($differs): ?>
                                                        <div class="source-tag">Changed vs standing</div>
                                                    <?php else: ?>
                                                        <div class="source-tag quiet">Matches standing</div>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($standingQty === null): ?>
 <span class="muted">-</span>
                                                    <?php else: ?>
                                                        <span class="qty-standing"><?= (int)$standingQty ?></span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($orderInvoiced): ?>
                                                        <strong><?= (int)$item['quantity'] ?></strong>
                                                    <?php else: ?>
                                                    <input type="number" 
                                                           value="<?= $item['quantity'] ?>" 
                                                           min="0" 
                                                           class="quantity-input"
                                                           data-line-id="<?= (int)$item['id'] ?>"
                                                           title="Edits the dated daily order for <?= htmlspecialchars($selectedDate) ?> only"
                                                           onchange="updateQuantity(<?= $item['id'] ?>, this.value, <?= $isAdvanced ? 'true' : 'false' ?>)">
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($item['delivered_quantity'] === null): ?>
                                                        <span class="delivery-quantity-pending">&mdash;</span>
                                                    <?php else: ?>
                                                        <strong><?= (int)$item['delivered_quantity'] ?></strong>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php
                                                        $lineNoCharge = function_exists('bakery_order_line_is_no_charge') && bakery_order_line_is_no_charge($item);
                                                        $lineReason = (string)($item['no_charge_reason'] ?? '');
                                                        $canMarkNoCharge = function_exists('bakery_order_line_no_charge_ready')
                                                            && bakery_order_line_no_charge_ready($db)
                                                            && empty($order['delivery_confirmed_at'])
                                                            && !$orderInvoiced
                                                            && !$orderDelivered;
                                                    ?>
                                                    <?php if ($lineNoCharge): ?>
                                                        <span class="source-tag"><?= htmlspecialchars(bakery_t('no_charge.label')) ?></span>
                                                        $0.00
                                                    <?php else: ?>
                                                        $<?= number_format((float)$item['unit_price'], 2) ?>
                                                    <?php endif; ?>
                                                    <?php if ($canMarkNoCharge): ?>
                                                        <div class="source-tag">
                                                            <label>
                                                                <input type="checkbox"
                                                                       id="noChargeFlag<?= (int)$item['id'] ?>"
                                                                       <?= $lineNoCharge ? 'checked' : '' ?>
                                                                       onchange="setLineNoCharge(<?= (int)$item['id'] ?>, this.checked, document.getElementById('noChargeReason<?= (int)$item['id'] ?>').value, <?= $isAdvanced ? 'true' : 'false' ?>)">
                                                                <?= htmlspecialchars(bakery_t('no_charge.mark')) ?>
                                                            </label>
                                                            <select id="noChargeReason<?= (int)$item['id'] ?>"
                                                                    aria-label="<?= htmlspecialchars(bakery_t('no_charge.reason')) ?>"
                                                                    onchange="setLineNoCharge(<?= (int)$item['id'] ?>, document.getElementById('noChargeFlag<?= (int)$item['id'] ?>').checked, this.value, <?= $isAdvanced ? 'true' : 'false' ?>)">
                                                                <option value=""><?= htmlspecialchars(bakery_t('no_charge.reason.none')) ?></option>
                                                                <?php foreach (bakery_no_charge_reasons() as $reasonCode): ?>
                                                                    <option value="<?= htmlspecialchars($reasonCode) ?>" <?= $lineReason === $reasonCode ? 'selected' : '' ?>>
                                                                        <?= htmlspecialchars(bakery_t('no_charge.reason.' . $reasonCode)) ?>
                                                                    </option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </div>
                                                    <?php elseif ($lineNoCharge && $lineReason !== ''): ?>
                                                        <div class="source-tag"><?= htmlspecialchars(bakery_t('no_charge.reason.' . $lineReason)) ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td data-line-total="<?= (int)$item['id'] ?>">$<?= number_format((float)$item['line_total'], 2) ?></td>
                                                <td>
                                                    <?php if ($orderInvoiced && (int)($item['is_store_credit'] ?? 0) !== 1): ?>
                                                        <button type="button" class="btn btn-small btn-outline order-lock-credit"
                                                                onclick="requestOrderCredit(<?= (int)$order['id'] ?>, <?= (int)$item['product_id'] ?>, <?= (int)($item['delivered_quantity'] ?? $item['quantity']) ?>)">
                                                            <?= htmlspecialchars(bakery_order_lock_text('order_lock.request_credit', 'Request credit')) ?>
                                                        </button>
                                                    <?php elseif ($removedForDay): ?>
                                                        <button type="button" class="btn btn-small btn-outline"
                                                                onclick="updateQuantity(<?= (int)$item['id'] ?>, <?= (int)$standingQty ?>, <?= $isAdvanced ? 'true' : 'false' ?>)">
                                                            <?= htmlspecialchars(bakery_t('ux.daily_orders.undo_removal')) ?>
                                                        </button>
                                                    <?php else: ?>
                                                    <button class="btn btn-small btn-danger" 
                                                            onclick="updateQuantity(<?= $item['id'] ?>, 0, <?= $isAdvanced ? 'true' : 'false' ?>)">
                                                        Remove
                                                    </button>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <?php
                                            $creditLabel = bakery_t('closeout.door_credits');
                                        ?>
                                        <?php foreach ($orderCredits[$order['id']] ?? [] as $creditLine): ?>
                                            <tr class="row-match">
                                                <td><?= htmlspecialchars($creditLabel) ?></td>
                                                <td><span class="muted">-</span></td>
                                                <td><span class="muted">-</span></td>
                                                <td><span class="delivery-quantity-pending">&mdash;</span></td>
                                                <td>$<?= number_format((float)$creditLine['unit_price'], 2) ?></td>
                                                <td>$<?= number_format((float)$creditLine['line_total'], 2) ?></td>
                                                <td></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <?php if ($orderReview): ?>
                                            <?php foreach ($orderReview['line_map'] as $line): ?>
                                                <?php if ($line['standing_qty'] !== null && $line['daily_qty'] === null): ?>
                                                    <tr class="row-diff">
                                                        <td>
                                                            <?= htmlspecialchars($line['product_name']) ?>
                                                            <div class="source-tag">On standing only</div>
                                                        </td>
                                                        <td><span class="qty-standing"><?= (int)$line['standing_qty'] ?></span></td>
                                                        <td><span class="muted">not on dated order</span></td>
                                                        <td colspan="4"><span class="muted">Add below if needed for this date</span></td>
                                                    </tr>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="empty-order-shell">
                                <p class="muted">This dated order has no line items yet.</p>
                                <?php if ($orderInvoiced): ?>
                                    <p class="muted"><?= htmlspecialchars(bakery_order_lock_text('order_lock.invoiced_kept', 'This invoiced order was kept. Request a credit to change it.')) ?></p>
                                <?php else: ?>
                                <button type="button"
                                        class="btn btn-small btn-outline-danger"
                                        onclick="removeDatedOrder(<?= (int)$order['id'] ?>, <?= bakery_json_for_attr($order['customer_name']) ?>, false, <?= $orderDelivered ? 'true' : 'false' ?>)">
                                    <?= htmlspecialchars(bakery_t('daily_orders.remove_dated_order')) ?>
                                </button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        
                        <!-- Status Control and Add Product -->
                        <div class="order-controls">
                            <div class="control-group">
                                <label>Status:</label>
                                <?php if (in_array((string)$order['status'], bakery_daily_orders_manual_statuses(), true)): ?>
                                <select class="status-select" onchange="updateStatus(<?= $order['id'] ?>, this.value)">
                                    <option value="pending" <?= $order['status'] === 'pending' ? 'selected' : '' ?>>Pending</option>
                                    <option value="confirmed" <?= $order['status'] === 'confirmed' ? 'selected' : '' ?>>Confirmed</option>
                                    <option value="in_production" <?= $order['status'] === 'in_production' ? 'selected' : '' ?>>In Production</option>
                                    <option value="ready" <?= $order['status'] === 'ready' ? 'selected' : '' ?>>Ready</option>
                                </select>
                                <?php else: ?>
                                <span class="status-locked" title="<?= htmlspecialchars(bakery_t('daily_orders.status_locked_hint'), ENT_QUOTES) ?>">
                                    <?= htmlspecialchars(bakery_t('daily_orders.status_' . (string)$order['status'])) ?>
                                </span>
                                <?php endif; ?>
                            </div>
                            <?php if (!$orderInvoiced): ?>
                            <div class="control-group">
                                <label>Add product to this date only:</label>
                                <div class="add-product-controls">
                                    <select class="product-select" id="newProduct_<?= $order['id'] ?>" onchange="setPanDulceQuantity(<?= $order['id'] ?>)">
                                        <option value="">Select Product</option>
                                        <?php foreach ($products as $product): ?>
                                            <option value="<?= $product['id'] ?>"
                                                data-price="<?= htmlspecialchars((string)($product['price'] ?? ''), ENT_QUOTES) ?>"
                                                data-wholesale="<?= htmlspecialchars((string)($product['wholesale_price'] ?? ''), ENT_QUOTES) ?>"
                                                data-pan-dulce="<?= $product['product_line_name'] === 'Pan Dulce' ? '1' : '0' ?>"
                                                data-standard-quantity="<?= (int)$product['pan_dulce_standard_quantity'] ?>">
                                                <?= htmlspecialchars($product['name']) ?> ($<?= $product['price'] ?>)</option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (!$orderDelivered): ?>
                                    <select class="pan-dulce-multiplier" id="panMultiplier_<?= $order['id'] ?>" onchange="setPanDulceQuantity(<?= $order['id'] ?>)" title="Pan Dulce amount">
                                        <option value="1">1×</option>
                                        <option value="1.5">1.5×</option>
                                        <option value="2">2×</option>
                                    </select>
                                    <?php endif; ?>
                                    <input type="number" class="quantity-input" placeholder="Qty" id="newQty_<?= $order['id'] ?>">
                                    <?php if (!$orderDelivered): ?>
                                    <label class="source-tag">
                                        <input type="checkbox" id="newNoCharge_<?= (int)$order['id'] ?>">
                                        <?= htmlspecialchars(bakery_t('no_charge.mark')) ?>
                                    </label>
                                    <?php endif; ?>
                                    <button class="btn btn-primary" onclick="addItem(<?= $order['id'] ?>, <?= $isAdvanced ? 'true' : 'false' ?>)">Add</button>
                                </div>
                                <small class="pan-dulce-note">Adds to the dated order for <?= htmlspecialchars($selectedDate) ?> only. Leave product blank and choose 1× / 1.5× / 2× to add the full Pan Dulce suite, or pick one product to add a single line.</small>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    </section>
    <?php elseif ($viewMode === 'review'): ?>
        <div class="edit-view-nudge">
            <p><?= htmlspecialchars(bakery_t('daily_orders.review_nudge_prefix')) ?>
                <a href="<?= htmlspecialchars(daily_orders_filter_url($selectedDate, $selectedDriverId, $selectedZone, $groupBy, array_merge($filterExtra, ['view' => 'edit']))) ?>"><?= htmlspecialchars(bakery_t('daily_orders.view_edit')) ?></a>
                <?= htmlspecialchars(bakery_t('daily_orders.review_nudge_or')) ?>
                <a href="<?= htmlspecialchars(daily_orders_filter_url($selectedDate, $selectedDriverId, $selectedZone, $groupBy, array_merge($filterExtra, ['view' => 'visit']))) ?>"><?= htmlspecialchars(bakery_t('daily_orders.view_visit')) ?></a>.
            </p>
        </div>
    <?php endif; ?>
</div>

<?php if (!empty($unassignedStops)): ?>
<div class="modal-overlay" id="skipUnassignedModal" style="display: none;">
    <div class="modal modal-wide">
        <div class="modal-header">
            <h3><?= htmlspecialchars(bakery_t('daily_orders.skip_unassigned_title', ['date' => $selectedDateLabel])) ?></h3>
            <button type="button" class="modal-close" onclick="hideSkipUnassignedModal()">×</button>
        </div>
        <div class="modal-body">
            <p><?= htmlspecialchars(bakery_t('daily_orders.skip_unassigned_help')) ?></p>
            <ul id="skipUnassignedList">
                <?php foreach ($unassignedStops as $stop): ?>
                    <li data-unassigned-order="<?= (int)$stop['daily_order_id'] ?>">
                        <?= htmlspecialchars(bakery_t('daily_orders.skip_unassigned_line', [
                            'customer' => (string)$stop['customer_name'],
                            'status' => str_replace('_', ' ', (string)$stop['status']),
                            'lines' => (string)(int)$stop['line_count'],
                            'positive' => (string)(int)$stop['positive_lines'],
                        ])) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="hideSkipUnassignedModal()">
                <?= htmlspecialchars(bakery_t('daily_orders.cancel')) ?>
            </button>
            <button type="button" class="btn btn-danger" id="skipUnassignedConfirm"
                    data-order-ids="<?= htmlspecialchars(implode(',', array_map(static function (array $row): string {
                        return (string)(int)$row['daily_order_id'];
                    }, $unassignedStops)), ENT_QUOTES, 'UTF-8') ?>"
                    onclick="confirmSkipUnassigned(this)">
                <?= htmlspecialchars(bakery_t('daily_orders.skip_unassigned_confirm')) ?>
            </button>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- One-Time Dated Order Modal -->
<div class="modal-overlay" id="createDatedOrderModal" style="display: none;">
    <div class="modal">
        <div class="modal-header">
            <h3><?= htmlspecialchars(bakery_t('daily_orders.create_dated_order_title')) ?></h3>
            <button type="button" class="modal-close" onclick="hideCreateDatedOrderModal()">×</button>
        </div>
        <div class="modal-body">
            <p><?= htmlspecialchars(bakery_t('daily_orders.create_dated_order_help', [
                'date' => date('l, F j, Y', strtotime($selectedDate)),
            ])) ?></p>
            <label for="createDatedOrderCustomer"><strong><?= htmlspecialchars(bakery_t('daily_orders.customer')) ?></strong></label>
            <select id="createDatedOrderCustomer" class="product-select" style="width:100%;margin-top:.5rem;">
                <option value=""><?= htmlspecialchars(bakery_t('daily_orders.choose_customer')) ?></option>
                <?php foreach ($customers as $customer): ?>
                    <option value="<?= (int)$customer['id'] ?>"><?= htmlspecialchars($customer['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="modal-note"><?= htmlspecialchars(bakery_t('daily_orders.create_dated_order_note')) ?></p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="hideCreateDatedOrderModal()">
                <?= htmlspecialchars(bakery_t('daily_orders.cancel')) ?>
            </button>
            <button type="button" class="btn btn-success" id="createDatedOrderBtn" onclick="createDatedOrder()">
                <?= htmlspecialchars(bakery_t('daily_orders.create_and_edit')) ?>
            </button>
        </div>
    </div>
</div>

<!-- Generate Orders Modal -->
<div class="modal-overlay" id="generateModal" style="display: none;">
    <div class="modal modal-wide">
        <div class="modal-header">
            <h3>Generate dated orders from standing forecast</h3>
            <button type="button" class="modal-close" onclick="hideGenerateModal()">×</button>
        </div>
        <div class="modal-body">
            <p>
                Create or refresh <strong>dated daily orders</strong> for
                <strong><?= date('l, F j, Y', strtotime($selectedDate)) ?></strong>
                from the <strong>standing forecast</strong> for <?= htmlspecialchars($dayName) ?>s.
            </p>
            <p class="modal-note">
                This does not edit standing orders. Paused customers for this week are skipped.
                Inactive customers are excluded. One-off dated lines that are not on standing are left alone.
            </p>
            <div id="generatePreview" class="generate-preview">
                <p class="muted">Loading preview…</p>
            </div>
            <label class="overwrite-option" id="overwriteOption" style="display:none;">
                <input type="checkbox" id="overwriteChanged">
                Overwrite dated quantities that already differ from standing
            </label>
            <p class="modal-note" id="overwriteHelp">
                By default, generation fills missing dated demand and refreshes lines that already match standing.
                Lines you already changed for this date are preserved unless you opt in above.
            </p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="hideGenerateModal()">Cancel</button>
            <button type="button" class="btn btn-primary" id="generateConfirmBtn" onclick="generateFromStanding()" disabled><?= htmlspecialchars(bakery_t('ux.daily_orders.generate_standing')) ?></button>
        </div>
    </div>
</div>

<style>
/* Shared layout/buttons: css/base.css */

.order-filters {
    display: flex;
    align-items: end;
    gap: 15px;
    flex-wrap: wrap;
    margin: 0 0 30px;
    padding: 15px 20px;
    background-color: #fbf8f4;
    border-radius: 10px;
}

.filter-group {
    display: flex;
    flex-direction: column;
    gap: 5px;
}

.filter-group label {
    font-weight: bold;
    color: #513628;
}

.filter-group select {
    min-width: 190px;
    padding: 8px;
    border: 1px solid #e8dcc5;
    border-radius: 5px;
    font-size: 14px;
}

.empty-state {
    text-align: center;
    padding: 60px 20px;
    background-color: #fbf8f4;
    border-radius: 10px;
}

.empty-state h3 {
    color: #807165;
    margin-bottom: 10px;
}

.empty-state p {
    color: #807165;
    margin-bottom: 20px;
}

.orders-list {
    display: flex;
    flex-direction: column;
    gap: 20px;
}

.order-group h2 {
    margin: 10px 0;
    color: #513628;
    font-size: 20px;
}

.order-group h2 span {
    color: #807165;
    font-size: 14px;
    font-weight: normal;
}

.order-card {
    background-color: white;
    border: 1px solid #f2ebde;
    border-radius: 10px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
}

.order-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 20px;
    background-color: #fbf8f4;
    border-bottom: 1px solid #f2ebde;
    border-radius: 10px 10px 0 0;
}

.customer-info h3 {
    margin: 0 0 5px 0;
    color: #513628;
}

.customer-info .address {
    margin: 0;
    color: #807165;
    font-size: 14px;
}

.status-badge {
    padding: 6px 12px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
    text-transform: uppercase;
}

.status-pending { background-color: #807165; color: white; }
.status-confirmed { background-color: #15a95a; color: white; }
.status-in_production { background-color: #ffc043; color: #312018; }
.status-ready { background-color: #0081ea; color: white; }
.status-out_for_delivery { background-color: #15a95a; color: white; }
.status-delivered { background-color: #28a562; color: white; }
.status-invoiced { background-color: #4d3326; color: white; }

.order-total {
    font-size: 18px;
    color: #513628;
}

.order-body {
    padding: 20px;
}

.order-items {
    margin-bottom: 20px;
}

.items-table {
    width: 100%;
    border-collapse: collapse;
    margin-bottom: 20px;
}

.items-table th, .items-table td {
    padding: 10px;
    text-align: left;
    border-bottom: 1px solid #f2ebde;
}

.items-table th {
    background-color: #fbf8f4;
    font-weight: bold;
    color: #513628;
}

.quantity-input {
    width: 80px;
    min-height: 44px;
    padding: 8px;
    font-size: 16px;
    border: 1px solid #e8dcc5;
    border-radius: 3px;
}

.order-lock-warn {
    font-size: 16px;
}

.order-lock-credit {
    min-height: 44px;
    min-width: 44px;
    font-size: 16px;
}

.order-controls {
    display: flex;
    gap: 30px;
    flex-wrap: wrap;
}

.control-group {
    flex: 1;
    min-width: 300px;
}

.control-group label {
    display: block;
    margin-bottom: 5px;
    font-weight: bold;
    color: #513628;
}

.status-select, .product-select {
    width: 100%;
    padding: 8px;
    border: 1px solid #e8dcc5;
    border-radius: 5px;
    font-size: 14px;
}

.add-product-controls {
    display: flex;
    gap: 10px;
    align-items: center;
}

.add-product-controls .product-select {
    flex: 1;
}

.add-product-controls .quantity-input {
    width: 80px;
}

.pan-dulce-multiplier {
    padding: 8px;
    border: 1px solid #e8dcc5;
    border-radius: 5px;
}

.pan-dulce-note {
    display: block;
    color: #807165;
    margin-top: 5px;
}

/* Modal Styles */
.modal-overlay {
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background-color: rgba(0, 0, 0, 0.5);
    z-index: 1000;
    display: flex;
    justify-content: center;
    align-items: center;
}

.modal {
    background-color: white;
    border-radius: 10px;
    box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
    max-width: 500px;
    width: 90%;
}

.modal-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 20px;
    border-bottom: 1px solid #f2ebde;
}

.modal-header h3 {
    margin: 0;
    color: #513628;
}

.modal-close {
    background: none;
    border: none;
    font-size: 24px;
    cursor: pointer;
    color: #807165;
    padding: 0;
    width: 30px;
    height: 30px;
    display: flex;
    justify-content: center;
    align-items: center;
}

.modal-close:hover {
    color: #e74a3b;
}

.modal-body {
    padding: 20px;
}

.modal-note {
    color: #807165;
    font-style: italic;
    margin-top: 10px;
}

.modal-footer {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    padding: 20px;
    border-top: 1px solid #f2ebde;
}

.source-legend {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 12px;
    margin: -10px 0 24px;
}
.source-legend > div {
    background: #f3f7fb;
    border-left: 4px solid #247dc7;
    padding: 12px 14px;
}
.source-legend > div:last-child {
    border-left-color: #1cca6d;
}
.source-legend strong {
    display: block;
    margin-bottom: 4px;
    color: #513628;
}
.source-legend span {
    color: #73665b;
    font-size: 13px;
}

.view-toggle {
    display: flex;
    gap: 8px;
    margin: 0 0 18px;
    flex-wrap: wrap;
}

.visit-meta {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 10px 16px;
    margin: 12px 0 14px;
}
.visit-meta dt {
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #807165;
    margin: 0 0 4px;
}
.visit-meta dd {
    margin: 0;
    font-size: 13px;
    color: #513628;
}
.standing-week {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    margin-top: 8px;
}
.standing-day {
    display: inline-block;
    min-width: 2.1em;
    text-align: center;
    padding: 2px 6px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
    background: #f5f1e7;
    color: #a09286;
}
.standing-day.is-on {
    background: #d3ecdf;
    color: #155634;
}
.standing-day.is-today {
    box-shadow: 0 0 0 2px #513628;
}
.standing-day.is-prior.is-on {
    background: #fff4c6;
    color: #8e6004;
}
.qty-prior {
    font-weight: 700;
    color: #713f26;
}
.visit-line-actions {
    white-space: nowrap;
}
.visit-line-actions .btn {
    margin: 0 4px 4px 0;
}
.visit-compare .date-scope-banner {
    margin-bottom: 16px;
}
.visit-board-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin: 0 0 20px;
}
.visit-driver-board {
    margin: 0 0 20px;
    padding: 16px;
    background: #fff;
    border: 1px solid #efe7d7;
    border-radius: 10px;
}
.visit-driver-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 12px;
}
.visit-driver-head h3 {
    margin: 0 0 4px;
}
.visit-driver-head p {
    margin: 0;
    color: #807165;
    font-size: 13px;
}
.visit-route-scan {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    margin-bottom: 14px;
}
.visit-route-col {
    background: #fbfcfe;
    border: 1px solid #f6f1e8;
    border-radius: 8px;
    padding: 10px 12px;
}
.visit-route-col h4 {
    margin: 0 0 8px;
    font-size: 13px;
    color: #73665b;
    font-weight: 700;
}
.visit-stop-pills {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin: 0;
}
.visit-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: #f6f1e8;
    border-radius: 999px;
    padding: 4px 10px;
    font-size: 13px;
    color: #513628;
}
.visit-pill em {
    font-style: normal;
    font-size: 11px;
    color: #8e6004;
}
.visit-pill.is-extra {
    background: #fff4c6;
    border: 1px solid #f7c053;
}
.visit-no-look {
    margin: 0;
    color: #215c3c;
    font-size: 14px;
}
.visit-route-table {
    width: 100%;
}
@media (max-width: 800px) {
    .visit-route-scan {
        grid-template-columns: 1fr;
    }
    .visit-driver-head {
        flex-direction: column;
    }
}

.demand-review {
    margin-bottom: 28px;
    padding: 20px;
    background: #fbfcfe;
    border: 1px solid #efe7d7;
    border-radius: 10px;
}
.demand-review-header h2,
.dated-orders-section .demand-review-header h2 {
    margin: 0 0 8px;
    color: #513628;
}
.demand-review-header p {
    margin: 0 0 16px;
    color: #73665b;
}
.date-scope-banner {
    background: #e9f7f0;
    border: 1px solid #b6e0c9;
    padding: 12px 14px;
    border-radius: 8px;
    color: #215c3c !important;
}

.demand-summary-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: 12px;
    margin-bottom: 16px;
}
.demand-stat {
    background: white;
    border: 1px solid #efe7d7;
    border-radius: 8px;
    padding: 12px;
}
.demand-stat.is-alert {
    border-color: #e74a3b;
    background: #fff5f4;
}
.demand-stat.is-warn {
    border-color: #f7c053;
    background: #fffbea;
}
.demand-stat-label {
    display: block;
    font-size: 12px;
    color: #807165;
    margin-bottom: 6px;
}
.demand-stat-value {
    display: block;
    font-size: 28px;
    font-weight: 700;
    color: #513628;
    line-height: 1.1;
}
.demand-stat-sub {
    display: block;
    margin-top: 4px;
    font-size: 12px;
    color: #807165;
}

.demand-ops-warning {
    background: #fff4ec;
    border: 1px solid #f4a977;
    color: #885b00;
    padding: 12px 14px;
    border-radius: 8px;
    margin-bottom: 16px;
}
.compact-warning {
    margin-bottom: 14px;
    font-size: 13px;
}
.empty-order-shell {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    margin-bottom: 14px;
}
.empty-order-shell p {
    margin: 0;
}
.btn-outline-danger {
    background: transparent;
    color: #e74a3b;
    border: 1px solid #e74a3b;
}
.btn-outline-danger:hover {
    background: #e74a3b;
    color: #fff;
}

.product-diff-panel,
.review-customer-list {
    margin-top: 18px;
}
.product-diff-panel h3,
.review-customer-list h3 {
    margin: 0 0 10px;
    color: #513628;
}
.review-customer-list h3 span {
    color: #807165;
    font-size: 14px;
    font-weight: normal;
}

.review-card {
    background: white;
    border: 1px solid #efe7d7;
    border-radius: 8px;
    padding: 14px;
    margin-bottom: 12px;
}
.review-card.state-missing_daily,
.order-card.state-missing_daily { border-left: 4px solid #e74a3b; }
.review-card.state-changed,
.order-card.state-changed { border-left: 4px solid #f7c053; }
.review-card.state-one_off,
.order-card.state-one_off { border-left: 4px solid #31c174; }
.review-card.state-empty_daily,
.order-card.state-empty_daily { border-left: 4px solid #958578; }
.review-card.state-paused { border-left: 4px solid #8a4f28; }
.review-card.state-matches,
.order-card.state-matches { border-left: 4px solid #1cca6d; }

.review-card-header {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    align-items: flex-start;
    margin-bottom: 10px;
}
.review-card-header h4 {
    margin: 0 0 4px;
    color: #513628;
}
.review-card-header p {
    margin: 0;
    color: #807165;
    font-size: 13px;
}
.review-badges {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    justify-content: flex-end;
}
.state-badge {
    display: inline-block;
    padding: 4px 8px;
    border-radius: 4px;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.02em;
    background: #f2ebde;
    color: #513628;
}
.state-badge.state-missing_daily { background: #fdebea; color: #c0382b; }
.state-badge.state-changed { background: #fff4c6; color: #8e6004; }
.state-badge.state-one_off { background: #ccefdd; color: #713f26; }
.state-badge.state-empty_daily { background: #ece2d0; color: #513628; }
.state-badge.state-paused { background: #f6e9e0; color: #73442c; }
.state-badge.state-matches { background: #d3ecdf; color: #155634; }
.state-badge.state-advanced { background: #ffe7d8; color: #b44800; }

.review-card-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    margin-top: 10px;
}
.review-hint {
    color: #807165;
    font-size: 13px;
}
.compact-table th, .compact-table td {
    padding: 7px 8px;
    font-size: 13px;
}
.row-diff { background: #fffae8; }
.row-match { background: transparent; }
.qty-standing {
    display: inline-block;
    min-width: 2ch;
    color: #247dc7;
    font-weight: 700;
}
.qty-daily {
    display: inline-block;
    min-width: 2ch;
    color: #1cca6d;
    font-weight: 700;
}
.delta-up { color: #1cca6d; font-weight: 700; }
.delta-down { color: #e74a3b; font-weight: 700; }
.muted { color: #ac9f95; }
.source-tag {
    font-size: 11px;
    color: #8e6004;
    margin-top: 2px;
}
.source-tag.quiet { color: #807165; }
.order-status {
    display: flex;
    flex-direction: column;
    gap: 6px;
    align-items: flex-end;
}
.compact-empty {
    padding: 30px 16px;
}
.edit-view-nudge {
    margin: 10px 0 30px;
    padding: 14px 16px;
    background: #fbf8f4;
    border-radius: 8px;
    color: #73665b;
}
.order-filters input[type="search"] {
    min-width: 190px;
    padding: 8px;
    border: 1px solid #e8dcc5;
    border-radius: 5px;
    font-size: 14px;
}
.modal-wide {
    max-width: 720px;
}
.generate-preview {
    background: #fbf8f4;
    border: 1px solid #efe7d7;
    border-radius: 8px;
    padding: 12px 14px;
    margin: 12px 0;
    font-size: 14px;
}
.generate-preview ul {
    margin: 8px 0 0 18px;
    padding: 0;
}
.overwrite-option {
    display: flex;
    gap: 8px;
    align-items: flex-start;
    margin: 12px 0 0;
    font-weight: 600;
    color: #513628;
}
.dated-orders-section {
    margin-top: 10px;
}

@media (max-width: 768px) {
    .page-header {
        flex-direction: column;
        gap: 20px;
        text-align: center;
    }
    
    .date-navigation {
        flex-direction: column;
        gap: 20px;
        text-align: center;
    }

    .order-filters {
        align-items: stretch;
    }

    .filter-group select,
    .order-filters input[type="search"] {
        min-width: 0;
        width: 100%;
    }
    
    .order-header,
    .review-card-header {
        flex-direction: column;
        gap: 15px;
        text-align: center;
    }
    .order-status,
    .review-badges {
        align-items: center;
        justify-content: center;
    }
    
    .order-controls {
        flex-direction: column;
        gap: 20px;
    }
    
    .control-group {
        min-width: auto;
    }
    
    .add-product-controls {
        flex-direction: column;
        gap: 10px;
    }
    
    .add-product-controls .product-select {
        width: 100%;
    }
}

/* Long translated labels (Spanish "Saltar todas las paradas…") wrap instead of
   widening the page and the bottom nav past the phone screen. */
@media (max-width: 720px) {
    .page-header .button-group .btn {
        white-space: normal;
        max-width: 100%;
        min-width: 0;
        min-height: 44px;
        text-align: center;
        overflow-wrap: break-word;
    }
}

/* Demand-review tables scroll inside their card, so long Spanish headers
   ("Fechado (26 de diciembre)") never make the page pan sideways. */
.review-table-scroll {
    max-width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    margin-bottom: 20px;
}
.review-table-scroll > .items-table {
    margin-bottom: 0;
}
@media (max-width: 720px) {
    .review-card {
        padding: 12px 10px;
    }
    .review-table-scroll .compact-table th,
    .review-table-scroll .compact-table td {
        padding: 6px 5px;
        white-space: normal;
        overflow-wrap: break-word;
    }
}

/* Group-by radios: full-height rows that are easy to tap. */
.group-by-options label {
    display: inline-flex;
    align-items: center;
    min-height: 44px;
    margin-right: 14px;
    cursor: pointer;
}
.group-by-options input[type="radio"] {
    width: 20px;
    height: 20px;
    margin: 0 8px 0 0;
}
</style>

<?php require_once 'includes/ui.php'; echo bakery_ui_script_tag(); ?>
<script>
const selectedOrderDate = '<?= htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8') ?>';
const repriceZeroWarn = <?= json_encode(bakery_t('reprice.zero_warn'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const repriceOrderConfirm = <?= json_encode(bakery_t('reprice.order_confirm'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const dailyOrdersCsrf = <?= json_encode(bakery_csrf_token()) ?>;
const skipDayDone = <?= json_encode(bakery_t('daily_orders.skip_day_done'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const skipDayUndoDone = <?= json_encode(bakery_t('daily_orders.skip_day_undo_done'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const skipDayLabel = <?= json_encode(bakery_t('daily_orders.skip_day'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const skipDayUndoLabel = <?= json_encode(bakery_t('daily_orders.skip_day_undo'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const skipDayAdvanced = <?= json_encode(bakery_t('daily_orders.skip_advanced_confirm'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const skipDayError = <?= json_encode(bakery_t('daily_orders.skip_day_error'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const skipUnassignedDone = <?= json_encode(bakery_t('daily_orders.skip_unassigned_done'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const skipUnassignedLeft = <?= json_encode(bakery_t('daily_orders.skip_unassigned_left'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const orderLockAdminReason = <?= json_encode(bakery_order_lock_text('order_lock.delete_reason_prompt', 'Type a reason to remove this delivered order.'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const orderLockCreditPieces = <?= json_encode(bakery_order_lock_text('order_lock.credit_pieces', 'How many pieces should be credited?'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const orderLockCreditReason = <?= json_encode(bakery_order_lock_text('order_lock.credit_reason', 'Why is this credit needed?'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const dailyOrdersIsAdmin = <?= $dailyOrdersIsAdmin ? 'true' : 'false' ?>;

function skipDatedDay(button) {
    if (!button || button.disabled) {
        return;
    }
    const orderId = button.getAttribute('data-skip-order');
    const mode = button.getAttribute('data-skip-mode') || 'skip';
    if (mode === 'skip' && button.getAttribute('data-skip-advanced') === '1' && !confirm(skipDayAdvanced)) {
        return;
    }
    button.disabled = true;
    const action = mode === 'undo' ? 'undo_skip_dated_day' : 'skip_dated_day';
    postDailyOrderSkip({
        action: action,
        order_id: orderId,
        date: selectedOrderDate
    }).then(function (data) {
        applyDatedSkipResult(data);
        const template = mode === 'undo' ? skipDayUndoDone : skipDayDone;
        showSkipNote(fillSkipTemplate(template, {
            customer: button.getAttribute('data-skip-customer') || '',
            date: selectedOrderDate,
            count: String(data.lines_changed || 0)
        }));
    }).catch(function (error) {
        alert(error.message);
    }).then(function () {
        button.disabled = false;
    });
}

function postDailyOrderSkip(fields) {
    const params = new URLSearchParams(fields);
    params.set('csrf_token', dailyOrdersCsrf);
    return fetch('daily_orders.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: params.toString()
    }).then(async function (response) {
        const data = await response.json().catch(function () { return {}; });
        if (!response.ok || data.success === false || data.error) {
            throw new Error(data.error || skipDayError);
        }
        return data;
    });
}

function confirmSkipUnassigned(button) {
    if (!button || button.disabled) {
        return;
    }
    button.disabled = true;
    postDailyOrderSkip({
        action: 'skip_unassigned_stops',
        date: selectedOrderDate,
        order_ids: button.getAttribute('data-order-ids') || ''
    }).then(function (data) {
        (data.skipped || []).forEach(applyDatedSkipResult);
        (data.skipped || []).forEach(function (row) {
            const item = document.querySelector('[data-unassigned-order="' + row.daily_order_id + '"]');
            if (item) {
                item.remove();
            }
        });
        const list = document.getElementById('skipUnassignedList');
        if (list && list.children.length === 0) {
            const opener = document.getElementById('skipUnassignedButton');
            if (opener) {
                opener.hidden = true;
            }
            hideSkipUnassignedModal();
        }
        let note = fillSkipTemplate(skipUnassignedDone, {count: String(data.skipped_count || 0)});
        const left = (data.left_assigned || []).length;
        if (left > 0) {
            note += ' ' + fillSkipTemplate(skipUnassignedLeft, {count: String(left)});
        }
        showSkipNote(note);
    }).catch(function (error) {
        alert(error.message);
    }).then(function () {
        button.disabled = false;
    });
}

function applyDatedSkipResult(data) {
    if (!data || !data.daily_order_id) {
        return;
    }
    const orderId = String(data.daily_order_id);
    const byId = {};
    const byProduct = {};
    (data.lines || []).forEach(function (line) {
        byId[String(line.id)] = line;
        byProduct[String(line.product_id)] = line;
    });
    const card = document.getElementById('order-' + orderId);
    if (card) {
        card.querySelectorAll('input.quantity-input[data-line-id]').forEach(function (input) {
            const line = byId[input.getAttribute('data-line-id')];
            if (line) {
                input.value = String(line.quantity);
            }
        });
        card.querySelectorAll('[data-line-total]').forEach(function (cell) {
            const line = byId[cell.getAttribute('data-line-total')];
            if (line) {
                cell.textContent = '$' + Number(line.line_total || 0).toFixed(2);
            }
        });
        const total = card.querySelector('[data-order-total]');
        if (total) {
            total.textContent = '$' + Number(data.total_amount || 0).toFixed(2);
        }
    }
    document.querySelectorAll('[data-review-order="' + orderId + '"]').forEach(function (cell) {
        const line = byProduct[cell.getAttribute('data-review-product')];
        if (line) {
            cell.textContent = String(line.quantity);
        }
    });
    document.querySelectorAll('[data-skip-order="' + orderId + '"]').forEach(function (skipButton) {
        const undo = !!data.can_undo;
        skipButton.setAttribute('data-skip-mode', undo ? 'undo' : 'skip');
        skipButton.textContent = undo ? skipDayUndoLabel : skipDayLabel;
    });
}

function fillSkipTemplate(template, values) {
    let text = String(template);
    Object.keys(values).forEach(function (key) {
        text = text.split(':' + key).join(String(values[key]));
    });
    return text;
}

function showSkipNote(text) {
    const note = document.getElementById('dailyOrdersSkipNote');
    if (!note) {
        return;
    }
    note.hidden = false;
    note.textContent = text;
}

function showSkipUnassignedModal() {
    const modal = document.getElementById('skipUnassignedModal');
    if (modal) {
        modal.style.display = 'flex';
    }
}

function hideSkipUnassignedModal() {
    const modal = document.getElementById('skipUnassignedModal');
    if (modal) {
        modal.style.display = 'none';
    }
}

function showCreateDatedOrderModal() {
    document.getElementById('createDatedOrderModal').style.display = 'flex';
    document.getElementById('createDatedOrderCustomer').focus();
}

function hideCreateDatedOrderModal() {
    document.getElementById('createDatedOrderModal').style.display = 'none';
}

function createDatedOrder() {
    const customerId = parseInt(document.getElementById('createDatedOrderCustomer').value, 10);
    if (!customerId) {
        alert(<?= json_encode(bakery_t('daily_orders.choose_customer_error')) ?>);
        return;
    }

    const button = document.getElementById('createDatedOrderBtn');
    button.disabled = true;
    fetch('daily_orders.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'action=create_dated_order&customer_id=' + customerId + '&date=' + encodeURIComponent(selectedOrderDate)
            + '&csrf_token=' + encodeURIComponent(dailyOrdersCsrf)
    })
    .then(async response => {
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.success) {
            throw new Error(data.error || <?= json_encode(bakery_t('daily_orders.create_error')) ?>);
        }
        return data;
    })
    .then(data => {
        window.location.href = 'daily_orders.php?date=' + encodeURIComponent(selectedOrderDate)
            + '&view=edit&review=all#order-' + data.daily_order_id;
    })
    .catch(error => {
        alert('Error: ' + error.message);
        button.disabled = false;
    });
}

function showGenerateModal() {
    document.getElementById('generateModal').style.display = 'flex';
    document.getElementById('generateConfirmBtn').disabled = true;
    document.getElementById('overwriteChanged').checked = false;
    document.getElementById('generatePreview').innerHTML = '<p class="muted">Loading preview…</p>';
    loadGeneratePreview();
}

function hideGenerateModal() {
    document.getElementById('generateModal').style.display = 'none';
}

function loadGeneratePreview() {
    fetch('daily_orders.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'action=preview_generate&date=' + encodeURIComponent(selectedOrderDate)
    })
    .then(response => response.json())
    .then(data => {
        const box = document.getElementById('generatePreview');
        const overwriteWrap = document.getElementById('overwriteOption');
        const btn = document.getElementById('generateConfirmBtn');
        if (!data.success) {
            box.innerHTML = '<p class="delta-down">Preview failed: ' + escapeHtml(data.error || 'unknown error') + '</p>';
            return;
        }
        const p = data.preview;
        let html = '<p><strong>Preview for ' + escapeHtml(p.day_name) + ', ' + escapeHtml(p.date) + '</strong></p>';
        html += '<ul>';
        html += '<li>Standing expects <strong>' + p.expected_customers + '</strong> customer(s); <strong>' + p.customers_with_daily + '</strong> already have dated orders.</li>';
        html += '<li>Would create dated orders for about <strong>' + p.would_create_customers + '</strong> customer(s) still missing them.</li>';
        html += '<li>Would write about <strong>' + p.would_create_items + '</strong> new dated item line(s) from standing.</li>';
        html += '<li>Paused customers skipped: <strong>' + p.paused_customers_skipped + '</strong>.</li>';
        if (p.would_overwrite_changed_items > 0) {
            html += '<li class="delta-down"><strong>' + p.would_overwrite_changed_items + '</strong> dated item(s) currently differ from standing and would be reset if overwrite is enabled.</li>';
        } else {
            html += '<li>No differing dated quantities would be overwritten.</li>';
        }
        if (p.advanced_status_count > 0) {
            html += '<li class="delta-down"><strong>' + p.advanced_status_count + '</strong> dated order(s) already look progressed in production/delivery.</li>';
        }
        html += '</ul>';
        if (p.overwrite_examples && p.overwrite_examples.length) {
            html += '<p><strong>Examples that differ today:</strong></p><ul>';
            p.overwrite_examples.forEach(function (ex) {
 html += '<li>' + escapeHtml(ex.customer_name) + '. ' + escapeHtml(ex.product_name) +
                    ': standing ' + ex.standing_qty + ' → dated ' + ex.daily_qty +
                    (ex.status ? ' (' + escapeHtml(ex.status) + ')' : '') + '</li>';
            });
            html += '</ul>';
        }
        box.innerHTML = html;
        overwriteWrap.style.display = p.would_overwrite_changed_items > 0 ? 'flex' : 'none';
        btn.disabled = false;
    })
    .catch(function (error) {
        document.getElementById('generatePreview').innerHTML =
            '<p class="delta-down">Preview failed: ' + escapeHtml(error.message) + '</p>';
    });
}

function escapeHtml(value) {
    return window.BakeryUI.escapeHtml(value);
}

function setPanDulceQuantity(orderId) {
    const product = document.getElementById(`newProduct_${orderId}`);
    const quantity = document.getElementById(`newQty_${orderId}`);
    const multiplier = document.getElementById(`panMultiplier_${orderId}`);
    const selected = product.options[product.selectedIndex];
    if (selected && selected.dataset.panDulce === '1') {
        quantity.value = Math.round(Number(selected.dataset.standardQuantity) * Number(multiplier.value));
    }
}

function showDatePicker() {
    const date = prompt('Enter date (YYYY-MM-DD):', selectedOrderDate);
    if (date) {
        const params = new URLSearchParams(window.location.search);
        params.set('date', date);
        window.location.href = `?${params.toString()}`;
    }
}

function generateFromStanding() {
    const overwrite = document.getElementById('overwriteChanged').checked ? '1' : '0';
    if (overwrite === '1') {
        const ok = confirm(
            'Overwrite mode will reset dated quantities that already differ from standing for ' +
            selectedOrderDate + '.\n\nContinue?'
        );
        if (!ok) return;
    }

    const btn = document.getElementById('generateConfirmBtn');
    btn.disabled = true;

    fetch('daily_orders.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        body: 'action=generate_from_standing&date=' + encodeURIComponent(selectedOrderDate) +
              '&overwrite_changed=' + overwrite +
              '&csrf_token=' + encodeURIComponent(dailyOrdersCsrf)
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            alert(data.message);
            location.reload();
        } else {
            alert('Error: ' + (data.error || 'Generation failed'));
            btn.disabled = false;
        }
    })
    .catch(error => {
        alert('Error: ' + error.message);
        btn.disabled = false;
    });
}

function generateWeekFromStanding() {
    const ok = confirm(
 'Generate dated orders from standing for the full Monday to Sunday week that contains ' +
        selectedOrderDate + '?\n\nPaused customers are skipped, inactive customers are excluded, ' +
        'and dated quantity changes are preserved.'
    );
    if (!ok) return;

    fetch('daily_orders.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        body: 'action=generate_week_from_standing&date=' + encodeURIComponent(selectedOrderDate) +
              '&overwrite_changed=0&csrf_token=' + encodeURIComponent(dailyOrdersCsrf)
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            alert(data.message);
            location.reload();
        } else {
            alert('Error: ' + (data.error || 'Week generation failed'));
        }
    })
    .catch(error => {
        alert('Error: ' + error.message);
    });
}

function removeDatedOrder(orderId, customerName, confirmDelivered, isDelivered) {
    const label = customerName ? (' for ' + customerName) : '';
    if (confirmDelivered !== true && !confirm('Remove the empty dated order' + label + ' on ' + selectedOrderDate + '? Standing forecast is not affected. This cannot be undone.')) {
        return;
    }

    let reason = '';
    if (isDelivered === true || confirmDelivered === true) {
        if (!dailyOrdersIsAdmin) {
            alert(<?= json_encode(bakery_order_lock_text('order_lock.admin_only_delete', 'Only an administrator can remove a delivered order.'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>);
            return;
        }
        reason = prompt(orderLockAdminReason) || '';
        if (!reason.trim()) {
            return;
        }
    }

    let body = 'action=remove_order'
        + '&order_id=' + orderId
        + '&date=' + encodeURIComponent(selectedOrderDate);
    if (confirmDelivered === true || isDelivered === true) {
        body += '&confirm_delivered=1&reason=' + encodeURIComponent(reason.trim());
    }

    fetch('daily_orders.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: body
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else if (data.requires_delivered_confirmation) {
            removeDatedOrder(orderId, customerName, true, true);
        } else {
            alert('Error: ' + (data.error || 'Unable to remove dated order'));
        }
    })
    .catch(error => alert('Error: ' + error.message));
}

function clearSelectedDay() {
    const date = selectedOrderDate;
    if (!confirm('Clear all dated daily orders for ' + date + '? Standing forecast is not affected. Invoiced orders stay. This cannot be undone.')) return;

    clearSelectedDayRequest(date, false, '');
}

function clearSelectedDayRequest(date, confirmDelivered, reason) {
    fetch('daily_orders.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'action=clear_day&date=' + encodeURIComponent(date)
            + '&confirm_delivered=' + (confirmDelivered ? '1' : '0')
            + '&reason=' + encodeURIComponent(reason || '')
    })
    .then(response => response.json())
    .then(data => {
        if (data.requires_delivered_confirmation) {
            if (!dailyOrdersIsAdmin) {
                alert(<?= json_encode(bakery_order_lock_text('order_lock.admin_only_delete', 'Only an administrator can remove a delivered order.'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>);
                return;
            }
            const typed = prompt(orderLockAdminReason) || '';
            if (!typed.trim()) {
                return;
            }
            clearSelectedDayRequest(date, true, typed.trim());
            return;
        }
        if (data.success) {
            let message = data.message || ('Cleared ' + data.deleted_count + ' daily order(s).');
            if (window.BakeryUI && typeof BakeryUI.toast === 'function') {
                BakeryUI.toast(message);
            } else {
                alert(message);
            }
            location.reload();
        } else {
            alert('Error: ' + (data.error || 'Unable to clear orders'));
        }
    })
    .catch(error => alert('Error: ' + error.message));
}

function requestOrderCredit(orderId, productId, deliveredQty) {
    const raw = prompt(orderLockCreditPieces, '1');
    if (raw === null) {
        return;
    }
    const pieces = parseInt(raw, 10);
    if (!pieces || pieces <= 0) {
        return;
    }
    const description = prompt(orderLockCreditReason) || '';
    fetch('daily_orders.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'action=request_credit&order_id=' + encodeURIComponent(orderId)
            + '&product_id=' + encodeURIComponent(productId)
            + '&credit_pieces=' + encodeURIComponent(pieces)
            + '&description=' + encodeURIComponent(description)
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            const message = data.message || '';
            if (window.BakeryUI && typeof BakeryUI.toast === 'function') {
                BakeryUI.toast(message);
            } else {
                alert(message);
            }
        } else {
            alert('Error: ' + (data.error || 'Unable to request credit'));
        }
    })
    .catch(error => alert('Error: ' + error.message));
}

function confirmAdvancedEdit(isAdvanced) {
    if (!isAdvanced) return true;
    return confirm(
        'This dated order already appears progressed in production or delivery.\n\n' +
        'Changing it updates demand for ' + selectedOrderDate + ' only (not standing).\n\nContinue?'
    );
}

function setLineNoCharge(itemId, checked, reason, isAdvanced) {
    if (!confirmAdvancedEdit(!!isAdvanced)) {
        location.reload();
        return;
    }
    const body = new URLSearchParams({
        action: 'set_no_charge',
        item_id: String(itemId),
        is_no_charge: checked ? '1' : '0',
        no_charge_reason: reason || ''
    });
    fetch('daily_orders.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: body.toString()
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            alert('Error: ' + (data.error || 'Unable to update no-charge'));
            location.reload();
        }
    })
    .catch(error => {
        alert('Error: ' + error.message);
        location.reload();
    });
}

function updateQuantity(itemId, quantity, isAdvanced) {
    if (!confirmAdvancedEdit(!!isAdvanced)) {
        location.reload();
        return;
    }
    fetch('daily_orders.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        body: `action=update_quantity&item_id=${itemId}&quantity=${quantity}`
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            alert('Error: ' + data.error);
        }
    });
}

function setVisitDatedQty(customerId, productId, quantity, isAdvanced) {
    if (!confirmAdvancedEdit(!!isAdvanced)) {
        location.reload();
        return;
    }
    const qty = quantity === '' || quantity === null ? 0 : parseInt(quantity, 10);
    fetch('daily_orders.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'action=set_dated_quantity&customer_id=' + customerId
            + '&date=' + encodeURIComponent(selectedOrderDate)
            + '&product_id=' + productId
            + '&quantity=' + (isNaN(qty) ? 0 : qty)
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            alert('Error: ' + (data.error || <?= json_encode(bakery_t('daily_orders.visit_save_error')) ?>));
        }
    })
    .catch(error => alert('Error: ' + error.message));
}

function copyPriorToDated(customerId, isAdvanced) {
    if (!confirm(<?= json_encode(bakery_t('daily_orders.visit_copy_confirm')) ?>)) {
        return;
    }
    if (!confirmAdvancedEdit(!!isAdvanced)) {
        return;
    }
    fetch('daily_orders.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'action=copy_prior_to_dated&customer_id=' + customerId
            + '&date=' + encodeURIComponent(selectedOrderDate)
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            alert('Error: ' + (data.error || <?= json_encode(bakery_t('daily_orders.visit_copy_error')) ?>));
        }
    })
    .catch(error => alert('Error: ' + error.message));
}

function applyStandingToDated(customerId, isAdvanced) {
    if (!confirmAdvancedEdit(!!isAdvanced)) {
        return;
    }
    fetch('daily_orders.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'action=apply_standing_to_dated&customer_id=' + customerId
            + '&date=' + encodeURIComponent(selectedOrderDate)
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            alert('Error: ' + (data.error || <?= json_encode(bakery_t('daily_orders.visit_standing_error')) ?>));
        }
    })
    .catch(error => alert('Error: ' + error.message));
}

function repriceOrderFromCatalog(orderId) {
    if (!confirm(repriceOrderConfirm)) {
        return;
    }
    fetch('daily_orders.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'action=reprice_order_from_catalog&order_id=' + encodeURIComponent(orderId)
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            alert(data.error || 'Error');
        }
    })
    .catch(error => alert('Error: ' + error.message));
}

function updateStatus(orderId, status) {
    fetch('daily_orders.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        body: `action=update_status&order_id=${orderId}&status=${status}`
    })
    .then(response => response.json())
    .then(data => {
        if (!data.success) {
            alert('Error: ' + data.error);
            location.reload();
        }
    });
}

function addItem(orderId, isAdvanced) {
    const productSelect = document.getElementById(`newProduct_${orderId}`);
    const qtyInput = document.getElementById(`newQty_${orderId}`);
    const multiplierSelect = document.getElementById(`panMultiplier_${orderId}`);

    const productId = productSelect.value;
    const quantity = parseInt(qtyInput.value) || 0;
    const multiplier = multiplierSelect ? multiplierSelect.value : '1';

    if (!productId) {
        if (!multiplierSelect) {
            alert('Please enter a quantity');
            return;
        }
        applyPanDulceStandardToOrder(orderId, multiplier, isAdvanced);
        return;
    }

    if (quantity <= 0) {
        alert('Please enter a quantity');
        return;
    }
    const noChargeEl = document.getElementById('newNoCharge_' + orderId);
    const noCharge = !!(noChargeEl && noChargeEl.checked);
    const selectedOption = productSelect.options[productSelect.selectedIndex];
    const retailPrice = parseFloat((selectedOption && selectedOption.getAttribute('data-price')) || '');
    const wholesalePrice = parseFloat((selectedOption && selectedOption.getAttribute('data-wholesale')) || '');
    const retailZero = !Number.isFinite(retailPrice) || retailPrice <= 0;
    const wholesaleZero = !Number.isFinite(wholesalePrice) || wholesalePrice <= 0;
    if (retailZero && wholesaleZero && !noCharge) {
        if (!confirm(repriceZeroWarn)) {
            return;
        }
    }
    if (!confirmAdvancedEdit(!!isAdvanced)) {
        return;
    }

    fetch('daily_orders.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        body: `action=add_item&order_id=${orderId}&product_id=${productId}&quantity=${quantity}&is_no_charge=${noCharge ? '1' : '0'}`
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            alert('Error: ' + (data.error || 'Unable to add item'));
        }
    });
}

function applyPanDulceStandardToOrder(orderId, multiplier, isAdvanced) {
    if (!confirmAdvancedEdit(!!isAdvanced)) {
        return;
    }

    fetch('daily_orders.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        body: `action=apply_pan_dulce_standard_to_order&order_id=${orderId}&multiplier=${encodeURIComponent(multiplier)}`
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            alert('Error: ' + (data.error || 'Unable to apply Pan Dulce standard'));
        }
    })
    .catch(error => alert('Error: ' + error.message));
}

// Close modal when clicking outside
document.addEventListener('click', function(event) {
    const modal = document.getElementById('generateModal');
    if (event.target === modal) {
        hideGenerateModal();
    }
});

// Jump to an order card when linked from Demand Review.
if (window.location.hash.startsWith('#order-')) {
    const target = document.querySelector(window.location.hash);
    if (target) {
        target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        target.style.boxShadow = '0 0 0 3px rgba(78,115,223,0.35)';
    }
}
</script>

<?php
function getStatusColor($status) {
    switch ($status) {
        case 'pending': return 'secondary';
        case 'confirmed': return 'info';
        case 'in_production': return 'warning';
        case 'ready': return 'primary';
        case 'out_for_delivery': return 'info';
        case 'delivered': return 'success';
        case 'invoiced': return 'dark';
        default: return 'secondary';
    }
}

require_once 'includes/footer.php';
?>
