<?php
define('ACCESS_ALLOWED', true);
define('BAKERY_PAGE_BUILD', 'driver-assignment-append-20260801');

require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/google_maps_config.php';
require_once 'includes/operational_timeline.php';
require_once 'includes/driver_assignments.php';
require_once 'includes/driver_assignment_actions.php';
require_once 'includes/demand_review.php';
require_once 'includes/operational_exceptions.php';
require_once 'includes/customer_record.php';
require_once 'includes/route_load.php';
require_once 'includes/pan_carry.php';

$page_title = bakery_t('page.driver_assignment');
bakery_ensure_standing_routes_order_column($db);

bakery_try_build_from_standing_post($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $pageAction = (string)$_POST['action'];
    if (in_array($pageAction, ['save_route_load_settings', 'save_route_service_override', 'remove_pan_carry'], true)) {
        $redirectDate = (string)($_POST['date'] ?? date('Y-m-d', strtotime('+1 day')));
        try {
            $redirectDate = bakery_driver_validate_delivery_date($redirectDate);
        } catch (Throwable $e) {
            $redirectDate = date('Y-m-d', strtotime('+1 day'));
        }
        try {
            bakery_require_csrf();
            bakery_require_role(['administrator', 'manager']);
            if ($pageAction === 'save_route_load_settings') {
                bakery_route_load_save_settings($db, $_POST);
            } elseif ($pageAction === 'save_route_service_override') {
                $minutes = (int)($_POST['minutes'] ?? 0);
                bakery_route_load_save_override($db, (int)($_POST['customer_id'] ?? 0), $minutes > 0 ? $minutes : null);
            } else {
                bakery_pan_carry_remove($db, (int)($_POST['carry_id'] ?? 0), (int)(bakery_current_user()['id'] ?? 0) ?: null);
            }
            header('Location: driver_assignment.php?date=' . rawurlencode($redirectDate) . '&route_load=saved');
            exit;
        } catch (Throwable $e) {
            header('Location: driver_assignment.php?date=' . rawurlencode($redirectDate) . '&route_load=error&msg=' . rawurlencode($e->getMessage()));
            exit;
        }
    }
}

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');

    try {
        echo json_encode(bakery_driver_assignment_dispatch($db, $_POST));
    } catch (Exception $e) {
        if (isset($db) && $db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(500);
        echo json_encode(['error' => bakery_error_message_for_user($e)]);
    }
    exit;
}

// Get selected date (default to tomorrow)
$selectedDate = (string)($_GET['date'] ?? date('Y-m-d', strtotime('+1 day')));
try {
    $selectedDate = bakery_driver_validate_delivery_date($selectedDate);
} catch (RuntimeException $e) {
    $selectedDate = date('Y-m-d', strtotime('+1 day'));
}
$returnTarget = bakery_ops_return_resolve($_GET['return'] ?? null, $selectedDate);
$filterUnassigned = (string)($_GET['filter'] ?? '') === 'unassigned';
$attentionFailed = (string)($_GET['attention'] ?? '') === 'failed' || (string)($_GET['filter'] ?? '') === 'failed';
$attentionLabel = '';
if ($filterUnassigned) {
    $attentionLabel = function_exists('bakery_t') ? bakery_t('ops.attention.unassigned') : 'Showing unassigned orders only';
} elseif ($attentionFailed) {
    $attentionLabel = function_exists('bakery_t') ? bakery_t('ops.attention.failed') : 'Showing failed stops';
}
$pageReturnKey = $returnTarget['key'] ?? null;
$dayName = date('l', strtotime($selectedDate));
$dayOfWeek = date('N', strtotime($selectedDate)); // 1=Monday, 7=Sunday
$pageLoadError = null;
$drivers = [];
$dailyOrders = [];
$standingRoutes = [];
$ordersByDriver = [];
$unassignedOrders = [];
$otherUnassignedOrders = [];
$standingCustomerIds = [];
$routeRestoreByDriver = [];
$standingRoutesByDriver = [];
$weeklyStandingRoutesByCustomer = [];
$driversById = [];
$weekDayLabels = bakery_day_names(true);
$activeCustomers = [];
$productsForStanding = [];
$assignedCustomerIdsToday = [];
$pageExceptions = [];
$driverAppUse = [];
$routeMaxStops = 15;
$standingLimitLines = [];
$stopLimitPattern = bakery_route_load_text(
    'route_load.stop_limit',
    ['name' => '__NAME__', 'stops' => '__STOPS__', 'limit' => '__LIMIT__'],
    '__NAME__: __STOPS__ stops, limit __LIMIT__'
);
$suggestHeading = bakery_route_load_text('driver_assignment.suggest_heading', [], 'Suggested stop order');
$suggestHelp = bakery_route_load_text(
    'driver_assignment.suggest_help',
    [],
    'Stops that must be delivered by a time come first, earliest first. The other stops stay in today\'s order. Drag a stop if you want a different order, then save.'
);
$suggestNoTime = bakery_route_load_text('driver_assignment.suggest_no_time', [], 'No deliver-by time');
$suggestBy = bakery_route_load_text('driver_assignment.suggest_by', ['time' => '__TIME__'], 'Deliver by __TIME__');
$routedZeroCount = 0;
$routedZeroHref = '';
$driverColors = [
    '#007bff', '#28a745', '#dc3545', '#fd7e14', '#6f42c1',
    '#20c997', '#ffc107', '#e83e8c', '#6c757d', '#17a2b8',
];

require_once 'includes/header.php';
require_once 'includes/nav.php';
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/driver_assignment.css'); ?>">
<style>
.driver-last-used { display: block; font-size: 16px; font-weight: 400; line-height: 1.3; color: #334155; }
.driver-last-used.is-stale { color: #9a3412; font-weight: 700; }
.driver-select { font-size: 16px; min-height: 44px; }
.route-stop-limit { margin: 0.25rem 0; font-size: 16px; font-weight: 700; color: #9a3412; }
.route-stop-limit-banner { margin: 0.75rem 0; }
.driver-heading h3 { margin: 0; }
</style>
<?php

try {
    $drivers = bakery_get_drivers($db);
    foreach ($drivers as $index => $driver) {
        $driversById[(int)$driver['id']] = [
            'name' => $driver['name'],
            'color' => $driverColors[$index % count($driverColors)],
        ];
    }

    $stmt = $db->prepare("
        SELECT 
            do.*,
            c.name as customer_name,
            c.address,
            c.phone,
            c.deliver_by,
            c.deliver_after,
            COALESCE(c.delivery_time, 20) as delivery_time,
            c.latitude,
            c.longitude,
            doa.driver_id as assigned_driver_id,
            doa.route_order,
            doa.scheduled_delivery_time,
            doa.delivery_status,
            d.name as assigned_driver_name
        FROM daily_orders do
        JOIN customers c ON do.customer_id = c.id
        " . bakery_sfb_ops_origin_clause('c', $db) . "
        LEFT JOIN daily_order_assignments doa ON do.id = doa.daily_order_id AND doa.delivery_date = do.order_date
        LEFT JOIN drivers d ON doa.driver_id = d.id
        WHERE do.order_date = ?
        ORDER BY doa.route_order, c.name
    ");
    $stmt->execute([$selectedDate]);
    $dailyOrders = $stmt->fetchAll();

    $stmt = $db->prepare("
        SELECT 
            sr.customer_id,
            sr.driver_id,
            sr.route_order,
            c.name as customer_name,
            d.name as driver_name
        FROM standing_routes sr
        JOIN customers c ON sr.customer_id = c.id
        " . bakery_sfb_ops_origin_clause('c', $db) . "
        JOIN drivers d ON sr.driver_id = d.id
                        WHERE CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END = ?
        ORDER BY d.name, COALESCE(sr.route_order, 2147483647), c.name
    ");
    $stmt->execute([$dayOfWeek]);
    $standingRoutes = $stmt->fetchAll();

    $unassignedOrderIds = [];
    foreach (bakery_unassigned_for_date($db, $selectedDate) as $gap) {
        $unassignedOrderIds[(int)$gap['daily_order_id']] = true;
    }

    foreach ($dailyOrders as $order) {
        if (isset($unassignedOrderIds[(int)$order['id']])) {
            $unassignedOrders[] = $order;
            continue;
        }
        if ($order['assigned_driver_id']) {
            $driverId = $order['assigned_driver_id'];
            if (!isset($ordersByDriver[$driverId])) {
                $ordersByDriver[$driverId] = [
                    'driver_name' => $order['assigned_driver_name'],
                    'orders' => []
                ];
            }
            $ordersByDriver[$driverId]['orders'][] = $order;
        }
    }

    if ($attentionFailed) {
        foreach ($ordersByDriver as &$bundle) {
            usort($bundle['orders'], static function ($a, $b) {
                $af = (($a['delivery_status'] ?? '') === 'failed') ? 0 : 1;
                $bf = (($b['delivery_status'] ?? '') === 'failed') ? 0 : 1;
                if ($af !== $bf) {
                    return $af <=> $bf;
                }
                return ((int)($a['route_order'] ?? 0)) <=> ((int)($b['route_order'] ?? 0));
            });
        }
        unset($bundle);
    }

    foreach ($standingRoutes as $route) {
        $standingCustomerIds[(int)$route['customer_id']] = true;
        $driverId = $route['driver_id'];
        if (!isset($standingRoutesByDriver[$driverId])) {
            $standingRoutesByDriver[$driverId] = [];
        }
        $standingRoutesByDriver[$driverId][] = $route;
    }

    foreach ($unassignedOrders as $order) {
        if (!isset($standingCustomerIds[(int)$order['customer_id']])) {
            $otherUnassignedOrders[] = $order;
        }
    }

    if (!empty($otherUnassignedOrders)) {
        $otherCustomerIds = array_values(array_unique(array_map(
            static fn($order) => (int)$order['customer_id'],
            $otherUnassignedOrders
        )));
        $placeholders = implode(',', array_fill(0, count($otherCustomerIds), '?'));
        $stmt = $db->prepare("
            SELECT sr.customer_id, sr.day_of_week, sr.driver_id, d.name AS driver_name
            FROM standing_routes sr
            LEFT JOIN drivers d ON d.id = sr.driver_id
            WHERE sr.customer_id IN ($placeholders)
        ");
        $stmt->execute($otherCustomerIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $routeRow) {
            $customerId = (int)$routeRow['customer_id'];
            $routeDay = bakery_normalize_standing_day((int)$routeRow['day_of_week']);
            $routeDriverId = (int)$routeRow['driver_id'];
            $driverInfo = $driversById[$routeDriverId] ?? null;
            $weeklyStandingRoutesByCustomer[$customerId][$routeDay] = [
                'driver_id' => $routeDriverId,
                'driver_name' => $routeRow['driver_name'] ?: '',
                'driver_color' => $driverInfo['color'] ?? '#6c757d',
            ];
        }
    }

    $routeRestoreByDriver = [];
    foreach (bakery_route_missing_standing_by_driver($db, $selectedDate) as $restoreGroup) {
        $routeRestoreByDriver[(int)$restoreGroup['driver_id']] = $restoreGroup;
    }

    foreach ($dailyOrders as $order) {
        if (!empty($order['assigned_driver_id'])) {
            $assignedCustomerIdsToday[(int)$order['customer_id']] = (int)$order['assigned_driver_id'];
        }
    }

    $activeCustomers = $db->query("
        SELECT c.id, c.name, c.address, c.zone
        FROM customers c
        WHERE c.is_active = 1
        ORDER BY
            CASE WHEN c.zone IS NULL OR c.zone = '' THEN 'ZZZ' ELSE c.zone END,
            c.name
    ")->fetchAll(PDO::FETCH_ASSOC);

    $productsForStanding = $db->query("
        SELECT p.id, p.name, COALESCE(pl.name, 'Other') AS product_line_name
        FROM products p
        LEFT JOIN dough_types dt ON p.dough_type_id = dt.id
        LEFT JOIN product_lines pl ON dt.product_line_id = pl.id
        ORDER BY product_line_name, p.name
    ")->fetchAll(PDO::FETCH_ASSOC);

    $pageExceptions = bakery_ops_exceptions_for_date($db, $selectedDate, $pageReturnKey);
    try {
        $routedZeroReview = bakery_demand_review_build($db, $selectedDate, []);
        $routedZero = bakery_demand_review_routed_zero_stops($routedZeroReview['customers'] ?? []);
        $routedZeroCount = (int)($routedZero['count'] ?? 0);
        $routedZeroHref = 'daily_orders.php?' . http_build_query([
            'date' => $selectedDate,
            'review' => 'routed_zero',
        ]);
    } catch (Throwable $routedZeroError) {
        error_log('driver_assignment routed zero count: ' . $routedZeroError->getMessage());
    }
    $driverAppUse = bakery_driver_last_app_use($db);
    $routeMaxStops = (int)bakery_route_load_settings($db)['max_stops'];
    foreach ($standingRoutesByDriver as $limitDriverId => $limitRoutes) {
        $limitName = (string)($driversById[(int)$limitDriverId]['name'] ?? '');
        $limitLine = bakery_route_stop_limit_line($limitName, count($limitRoutes), $routeMaxStops);
        if ($limitLine !== null) {
            $standingLimitLines[] = $limitLine;
        }
    }
} catch (Throwable $e) {
    $pageLoadError = bakery_error_message_for_user($e);
    error_log('driver_assignment.php load failed: ' . $e->getMessage());
}
?>

<!-- BUILD: driver-assignment-append-20260801 -->

<?php if ($pageLoadError): ?>
<div class="container" style="padding:1.5rem;">
    <?php echo bakery_ops_render_flash(bakery_ops_read_flash()); ?>
  <div class="alert alert-danger" style="background:#f8d8d5;color:#6e221b;padding:1rem;border-radius:6px;">
    <strong>Driver assignment failed to load:</strong>
    <?php echo htmlspecialchars($pageLoadError); ?>
  </div>
</div>
<?php require_once 'includes/footer.php'; exit; endif; ?>

<div class="container<?php echo $filterUnassigned ? ' driver-assignment-filter-active' : ''; ?><?php echo $attentionFailed ? ' driver-assignment-failed-active' : ''; ?>">
    <?php echo bakery_ops_render_return_banner($returnTarget, $attentionLabel); ?>
    <div class="page-header">
        <h1>🚚 Driver Assignment</h1>
        <div class="button-group">
            <button type="button" class="btn btn-primary" onclick="autoAssignFromStandingRoutes()">
                Build Route Plan
            </button>
            <?php if (!empty($ordersByDriver)): ?>
                <button type="button" class="btn btn-success" onclick="saveAsStandingRoute()">
                    Save This Route for <?= htmlspecialchars($dayName) ?>
                </button>
            <?php else: ?>
                <button type="button" class="btn btn-success" disabled title="Build the dated route first">
                    Save Route After Building
                </button>
            <?php endif; ?>
            <button type="button" class="btn btn-secondary" onclick="showDatePicker()">
                Change Date
            </button>
        </div>
    </div>

    <?php if ($routedZeroCount > 0 && $routedZeroHref !== ''): ?>
        <div class="ops-alert ops-alert-danger" role="alert" style="background:#f8d8d5;color:#6e221b;padding:0.85rem 1rem;border-radius:6px;margin:0.75rem 0;">
            <?php echo htmlspecialchars(bakery_t('driver_assignment.routed_zero_count', ['count' => $routedZeroCount])); ?>
            <a href="<?php echo htmlspecialchars($routedZeroHref); ?>"><?php bakery_te('driver_assignment.routed_zero_link'); ?></a>
        </div>
    <?php endif; ?>

    <!-- Date Navigation -->
    <div class="date-navigation">
        <div class="date-info">
            <h2>Assignments for <?= date('l, F j, Y', strtotime($selectedDate)) ?></h2>
            <div class="route-summary">
                <span class="route-count">Standing-route stops: <?= count($standingRoutes) ?></span>
                <span class="order-count">Daily order records: <?= count($dailyOrders) ?></span>
            </div>
        </div>
        <?php if ($standingLimitLines !== []): ?>
            <div class="route-stop-limit-banner" role="status">
                <?php foreach ($standingLimitLines as $standingLimitLine): ?>
                    <p class="route-stop-limit"><?= htmlspecialchars($standingLimitLine) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <div class="date-controls">
            <?php echo bakery_build_from_standing_button($selectedDate, 'btn btn-primary'); ?>
            <a href="?<?php echo htmlspecialchars(http_build_query(bakery_ops_workflow_query(['date' => date('Y-m-d', strtotime($selectedDate . ' -1 day'))]))); ?>" class="btn btn-outline">← Previous Day</a>
            <a href="?<?php echo htmlspecialchars(http_build_query(bakery_ops_workflow_query(['date' => date('Y-m-d')]))); ?>" class="btn btn-primary">Today</a>
            <a href="?<?php echo htmlspecialchars(http_build_query(bakery_ops_workflow_query(['date' => date('Y-m-d', strtotime($selectedDate . ' +1 day'))]))); ?>" class="btn btn-outline">Next Day →</a>
        </div>
    </div>

    <div class="route-first-guide">
        <strong><?= htmlspecialchars(bakery_t('driver_assignment.workflow_title')) ?></strong>
        <span><?= htmlspecialchars(bakery_t('driver_assignment.workflow_help')) ?></span>
        <span class="guide-save">When the route is right, save it back to the weekday template for next week.</span>
        <?php if (!empty($standingRoutes)): ?>
            <span class="guide-status">Configured for this day: <?= count($standingRoutes) ?> stops across <?= count($standingRoutesByDriver) ?> drivers</span>
        <?php else: ?>
            <span class="guide-status warning">No standing-route stops are configured for this weekday.</span>
        <?php endif; ?>
    </div>
    
    <?php if (empty($drivers)): ?>
        <div class="empty-state">
            <h3>No drivers configured</h3>
            <p>Add drivers before assigning routes.</p>
        </div>
    <?php else: ?>
        <?php if (empty($dailyOrders) && empty($standingRoutes)): ?>
            <div class="empty-state empty-state-compact">
                <p>No route stops yet for <?= htmlspecialchars($dayName) ?>.
                   Use <strong>+ Add One-Time Stop</strong> on a driver below to add someone directly,
                   or configure standing routes first.</p>
            </div>
        <?php endif; ?>
        <?php
        $routeLoadNotice = (string)($_GET['route_load'] ?? '');
        $routeLoadStops = [];
        $panCarryLabels = function_exists('bakery_pan_carry_labels_for_date')
            ? bakery_pan_carry_labels_for_date($db, $selectedDate)
            : [];
        $routeLoadReport = function_exists('bakery_route_load_report')
            ? bakery_route_load_report($db, $selectedDate)
            : ['drivers' => [], 'warnings' => []];
        foreach ($routeLoadReport['drivers'] as $routeLoadDriver) {
            foreach ($routeLoadDriver['stops'] as $routeLoadStop) {
                $routeLoadStops[(int)$routeLoadStop['daily_order_id']] = $routeLoadStop;
            }
        }
        $routeLoadStores = [];
        foreach ($dailyOrders as $routeLoadOrder) {
            $routeLoadStores[(int)$routeLoadOrder['customer_id']] = [
                'id' => (int)$routeLoadOrder['customer_id'],
                'name' => (string)$routeLoadOrder['customer_name'],
            ];
        }
        ?>
        <?php if ($routeLoadNotice === 'saved'): ?>
            <div class="ops-alert ops-alert-success" role="status"><?= htmlspecialchars(bakery_t('route_load.saved')) ?></div>
        <?php elseif ($routeLoadNotice === 'error'): ?>
            <div class="ops-alert ops-alert-danger" role="alert"><?= htmlspecialchars((string)($_GET['msg'] ?? '')) ?></div>
        <?php endif; ?>
        <?php
        if (function_exists('bakery_route_load_warning_html')) {
            echo bakery_route_load_warning_html($db, $selectedDate, bakery_current_user());
        }
        if (function_exists('bakery_pan_carry_board_html')) {
            echo bakery_pan_carry_board_html($db, $selectedDate, bakery_current_user());
        }
        if (function_exists('bakery_route_load_settings_panel_html')) {
            echo bakery_route_load_settings_panel_html($db, $selectedDate, array_values($routeLoadStores), bakery_current_user());
        }
        ?>
        <div class="route-plan-heading">
            <h2>Route Plan for <?= htmlspecialchars(date('F j', strtotime($selectedDate))) ?></h2>
            <p>Each driver section is a delivery route. Reorder stops here; use Daily Orders separately to manage products and quantities.</p>
        </div>
        <?php if ($filterUnassigned && !empty($unassignedOrders)): ?>
            <div class="unassigned-section ops-attention-row" id="unassigned-orders">
                <div class="unassigned-header">
                    <h3>Unassigned orders (<?= count($unassignedOrders) ?>)</h3>
                    <p class="unassigned-hint">These dated orders have no driver for this date. Build from standing or assign below.</p>
                </div>
                <div class="unassigned-orders">
                    <?php foreach ($unassignedOrders as $order): ?>
                        <div class="order-item unassigned-item ops-attention-row" id="order-<?= (int)$order['id'] ?>" data-order-id="<?= (int)$order['id'] ?>" data-customer-id="<?= (int)$order['customer_id'] ?>">
                            <div class="order-info">
                                <div class="customer-name"><?= bakery_customer_record_link_html((int)$order['customer_id'], $order['customer_name'], $selectedDate) ?>
                                <?php
                                echo bakery_ops_render_row_chips($pageExceptions, [
                                    'customer_id' => (int)$order['customer_id'],
                                    'daily_order_id' => (int)$order['id'],
                                    'flags' => ['unassigned' => true],
                                ], ['date' => $selectedDate, 'return' => (string)$pageReturnKey, 'daily_order_id' => (int)$order['id']]);
                                ?>
                                </div>
                                <div class="customer-address"><?= htmlspecialchars($order['address']) ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="driver-assignments">
            <?php foreach ($drivers as $driver): ?>
                <?php
                $standingDriverRoutes = $standingRoutesByDriver[$driver['id']] ?? [];
                $restoreGroup = $routeRestoreByDriver[(int)$driver['id']] ?? null;
                $missingRouteCount = $restoreGroup ? count($restoreGroup['stops']) : 0;
                $restoreLabel = $restoreGroup['label'] ?? '';
                $restoreConfirm = $restoreGroup['confirm'] ?? '';
                $driverOrders = $ordersByDriver[$driver['id']] ?? ['orders' => []];
                ?>
                <div class="driver-section" data-driver-id="<?= $driver['id'] ?>">
                    <div class="driver-header">
                        <div class="driver-heading">
                            <h3><?= htmlspecialchars($driver['name']) ?></h3>
                            <?= bakery_driver_last_used_html($driverAppUse[(int)$driver['id']] ?? ['label' => '', 'stale' => true]) ?>
                            <?php
                            $datedStopCount = count($driverOrders['orders']);
                            $datedLimitLine = bakery_route_stop_limit_line((string)$driver['name'], $datedStopCount, $routeMaxStops);
                            if ($datedLimitLine !== null):
                            ?>
                                <p class="route-stop-limit" role="status"><?= htmlspecialchars($datedLimitLine) ?></p>
                            <?php endif; ?>
                        </div>
                        <div class="driver-controls">
                            <?php if ($missingRouteCount > 0): ?>
                                <button class="btn btn-sm btn-warning restore-missing-stops" data-confirm="<?= htmlspecialchars($restoreConfirm, ENT_QUOTES) ?>" data-add-count="<?= (int)$missingRouteCount ?>" onclick="assignFromStandingRoutes(<?= (int)$driver['id'] ?>, this)">
                                    <?= htmlspecialchars($restoreLabel) ?>
                                </button>
                            <?php endif; ?>
                            <?php if (!empty($driverOrders['orders'])): ?>
                                <select class="driver-select move-all-select" id="move-all-select-<?= $driver['id'] ?>" title="Move all stops to another driver">
                                    <option value="">Move all to…</option>
                                    <?php foreach ($drivers as $otherDriver): ?>
                                        <?php if ((int)$otherDriver['id'] !== (int)$driver['id']): ?>
                                            <option value="<?= (int)$otherDriver['id'] ?>"><?= htmlspecialchars(bakery_driver_choice_label((string)$otherDriver['name'], $driverAppUse[(int)$otherDriver['id']] ?? ['label' => '', 'stale' => true])) ?></option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="moveAllStops(<?= $driver['id'] ?>)">
                                    Move all
                                </button>
                            <?php endif; ?>
                            <button class="btn btn-sm btn-outline-primary" onclick="openAddCustomerModal(<?= $driver['id'] ?>)">
                                + Add One-Time Stop
                            </button>
                            <button class="btn btn-sm btn-primary" onclick="optimizeRoute(<?= $driver['id'] ?>)">
                                🚀 Optimize Route
                            </button>
                            <button class="btn btn-sm btn-secondary" onclick="editAssignments(<?= $driver['id'] ?>)">
                                ✏️ Edit
                            </button>
                        </div>
                    </div>
                    
                    <div class="driver-orders">
                        <div class="driver-stop-summary">
                            <?= count($driverOrders['orders']) ?> assigned stop<?= count($driverOrders['orders']) === 1 ? '' : 's' ?>
                            <?php if (!empty($standingDriverRoutes)): ?>
                                · <?= count($standingDriverRoutes) ?> standing-route stop<?= count($standingDriverRoutes) === 1 ? '' : 's' ?>
                            <?php endif; ?>
                            <?php if (!empty($driverOrders['orders'])): ?>
                                · <span class="route-time-estimate" title="Calculating route times…"></span>
                            <?php endif; ?>
                        </div>
                        
                        <div class="orders-list">
                            <div class="route-order-list<?= empty($driverOrders['orders']) ? ' route-order-list-empty' : '' ?>" data-driver-id="<?= $driver['id'] ?>">
                            <?php if (empty($driverOrders['orders'])): ?>
                                <div class="no-orders no-orders-inline">
                                    <?php if (!empty($standingDriverRoutes)): ?>
                                        <p class="route-stop-count"><?= count($standingDriverRoutes) ?> standing-route stop<?= count($standingDriverRoutes) === 1 ? '' : 's' ?> configured</p>
                                        <?php if (empty($dailyOrders)): ?>
                                            <p>Click <strong>Build Route Plan</strong> above to create the dated route.</p>
                                        <?php elseif ($missingRouteCount > 0): ?>
                                            <p><?= htmlspecialchars(bakery_t('driver_assignment.restore_missing_hint', ['label' => $restoreLabel])) ?></p>
                                        <?php else: ?>
                                            <p class="drop-hint">Drop stops here to assign to this driver</p>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <p>No standing-route stops for this driver on <?= htmlspecialchars($dayName) ?>.</p>
                                        <p class="drop-hint">Drop stops here to assign to this driver</p>
                                    <?php endif; ?>
                                </div>
                            <?php else: ?>
                                    <?php foreach ($driverOrders['orders'] as $order): ?>
                                        <?php
                                        $isLocked = in_array($order['delivery_status'] ?? '', ['delivered', 'in_transit'], true);
                                        ?>
                                        <div class="order-item<?= $isLocked ? ' order-item-locked' : '' ?><?= (($order['delivery_status'] ?? '') === 'failed') ? ' ops-attention-row' : '' ?>"
                                             id="order-<?= (int)$order['id'] ?>"
                                             data-order-id="<?= $order['id'] ?>"
                                             data-address="<?= htmlspecialchars($order['address']) ?>"
                                             data-delivery-minutes="<?= (int)$order['delivery_time'] ?>"
                                             data-deliver-by="<?= htmlspecialchars($order['deliver_by'] ?? '') ?>"
                                             data-deliver-after="<?= htmlspecialchars($order['deliver_after'] ?? '') ?>"
                                             data-delivery-status="<?= htmlspecialchars($order['delivery_status'] ?? 'pending') ?>"
                                             draggable="<?= $isLocked ? 'false' : 'true' ?>">
                                            <div class="drag-handle"><?= $isLocked ? '🔒' : '⋮⋮' ?></div>
                                            <div class="order-info">
                                                <div class="customer-name"><?= bakery_customer_record_link_html((int)$order['customer_id'], $order['customer_name'], $selectedDate) ?>
                                                <?php
                                                $orderFlags = [];
                                                if (($order['delivery_status'] ?? '') === 'failed') {
                                                    $orderFlags['failed_delivery'] = true;
                                                }
                                                echo bakery_ops_render_row_chips($pageExceptions, [
                                                    'customer_id' => (int)$order['customer_id'],
                                                    'daily_order_id' => (int)$order['id'],
                                                    'driver_id' => (int)($order['assigned_driver_id'] ?? 0),
                                                    'flags' => $orderFlags,
                                                ], ['date' => $selectedDate, 'return' => (string)$pageReturnKey, 'daily_order_id' => (int)$order['id']]);
                                                ?>
                                                </div>
                                                <div class="customer-address"><?= htmlspecialchars($order['address']) ?></div>
                                                <?php
                                                $carryRow = $panCarryLabels[(int)$order['customer_id']] ?? null;
                                                if (is_array($carryRow)) {
                                                    echo bakery_pan_carry_stop_badge_html([
                                                        'carry_label' => (string)($carryRow['label'] ?? ''),
                                                        'carry_id' => (int)($carryRow['id'] ?? 0),
                                                    ], $selectedDate, bakery_current_user());
                                                }
                                                $loadStop = $routeLoadStops[(int)$order['id']] ?? null;
                                                ?>
                                                <div class="order-details">
                                                    <span class="route-order">#<?= $order['route_order'] ?></span>
                                                    <span class="delivery-time"><?= $order['scheduled_delivery_time'] ?: 'TBD' ?></span>
                                                    <span class="order-amount">$<?= number_format($order['total_amount'], 2) ?></span>
                                                    <?php if (is_array($loadStop) && bakery_route_load_viewer_may_see_warning(bakery_current_user())): ?>
                                                        <span class="route-load-estimate"><?= htmlspecialchars(bakery_route_load_estimate_label((int)$loadStop['service'], (string)$loadStop['service_source'], (int)$loadStop['service_samples'])) ?></span>
                                                        <?php if ((string)$loadStop['drive_source'] !== 'first'): ?>
                                                            <span class="route-load-estimate"><?= htmlspecialchars(bakery_route_load_estimate_label((int)$loadStop['drive'], (string)$loadStop['drive_source'], (int)$loadStop['drive_samples'])) ?></span>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                    <?php if ($isLocked): ?>
                                                        <span class="delivery-status-badge"><?= htmlspecialchars($order['delivery_status']) ?></span>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <div class="order-actions">
                                                <?php if (!$isLocked): ?>
                                                    <select class="driver-select move-stop-select"
                                                            title="Move to another driver"
                                                            onchange="moveStopToDriver(<?= $order['id'] ?>, <?= $driver['id'] ?>, this)">
                                                        <option value="">Move to…</option>
                                                        <?php foreach ($drivers as $otherDriver): ?>
                                                            <?php if ((int)$otherDriver['id'] !== (int)$driver['id']): ?>
                                                                <option value="<?= (int)$otherDriver['id'] ?>"><?= htmlspecialchars(bakery_driver_choice_label((string)$otherDriver['name'], $driverAppUse[(int)$otherDriver['id']] ?? ['label' => '', 'stale' => true])) ?></option>
                                                            <?php endif; ?>
                                                        <?php endforeach; ?>
                                                    </select>
                                                <?php endif; ?>
                                                <?php if ($isLocked): ?>
                                                    <span class="route-stop-lock-note" title="Completed and in-transit stops stay on their recorded route">Locked</span>
                                                <?php else: ?>
                                                    <a class="btn btn-sm btn-outline-primary"
                                                       href="daily_orders.php?date=<?= urlencode($selectedDate) ?>&view=edit&review=all#order-<?= (int)$order['id'] ?>">
                                                        <?= htmlspecialchars(bakery_t('driver_assignment.edit_dated_order')) ?>
                                                    </a>
                                                    <button class="btn btn-sm btn-outline-danger" onclick="removeAssignmentFromDatabase(<?= $order['id'] ?>)">
                                                        <?= htmlspecialchars(bakery_t('driver_assignment.unassign_stop')) ?>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                            <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            
            <!-- Unassigned Orders -->
            <?php if (!empty($otherUnassignedOrders)): ?>
                <div class="unassigned-section">
                    <div class="unassigned-header">
                        <h3>Other Daily Orders (<?= count($otherUnassignedOrders) ?>)</h3>
                        <p class="unassigned-hint"><?= htmlspecialchars(bakery_t('driver_assignment.other_orders_help', ['day' => $dayName])) ?></p>
                    </div>
                    <div class="bulk-assign-bar">
                        <label class="bulk-select-all">
                            <input type="checkbox" id="select-all-unassigned" onchange="toggleSelectAllUnassigned(this.checked)">
                            Select all
                        </label>
                        <span class="bulk-selected-count" id="bulk-selected-count">0 selected</span>
                        <select id="bulk-driver-select" class="driver-select">
                            <option value="">Assign selected to…</option>
                            <?php foreach ($drivers as $driver): ?>
                                <option value="<?= $driver['id'] ?>"><?= htmlspecialchars(bakery_driver_choice_label((string)$driver['name'], $driverAppUse[(int)$driver['id']] ?? ['label' => '', 'stale' => true])) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="button" class="btn btn-primary" onclick="assignSelectedToDriver()">
                            Assign selected
                        </button>
                    </div>
                    <div class="unassigned-week-header">
                        <div class="unassigned-week-header-store">Store</div>
                        <div class="unassigned-week-header-days">
                            <?php foreach ($weekDayLabels as $dayNum => $dayLabel): ?>
                                <div class="unassigned-week-header-day<?= (int)$dayNum === (int)$dayOfWeek ? ' is-current-day' : '' ?>">
                                    <?= htmlspecialchars($dayLabel) ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="unassigned-week-header-actions">Actions</div>
                    </div>
                    <div class="unassigned-orders">
                        <?php foreach ($otherUnassignedOrders as $order): ?>
                            <?php
                            $customerId = (int)$order['customer_id'];
                            $customerWeeklyRoutes = $weeklyStandingRoutesByCustomer[$customerId] ?? [];
                            ?>
                            <div class="order-item unassigned-item" id="order-<?= (int)$order['id'] ?>" data-order-id="<?= $order['id'] ?>" data-customer-id="<?= $customerId ?>">
                                <label class="order-check">
                                    <input type="checkbox"
                                           class="unassigned-checkbox"
                                           value="<?= (int)$order['id'] ?>"
                                           onchange="updateBulkSelectedCount()">
                                </label>
                                <div class="order-info">
                                    <div class="customer-name"><?= bakery_customer_record_link_html((int)$order['customer_id'], $order['customer_name'], $selectedDate) ?>
                                    <?php
                                    echo bakery_ops_render_row_chips($pageExceptions, [
                                        'customer_id' => $customerId,
                                        'daily_order_id' => (int)$order['id'],
                                        'flags' => ['unassigned' => true],
                                    ], ['date' => $selectedDate, 'return' => (string)$pageReturnKey, 'daily_order_id' => (int)$order['id']]);
                                    ?>
                                    </div>
                                    <div class="customer-address"><?= htmlspecialchars($order['address']) ?></div>
                                    <div class="order-details">
                                        <span class="order-amount">$<?= number_format($order['total_amount'], 2) ?></span>
                                    </div>
                                </div>
                                <div class="weekly-standing-routes">
                                    <?php foreach ($weekDayLabels as $dayNum => $dayLabel): ?>
                                        <?php
                                        $routeInfo = $customerWeeklyRoutes[(int)$dayNum] ?? null;
                                        $selectedDriverId = $routeInfo['driver_id'] ?? 0;
                                        $dayClass = (int)$dayNum === (int)$dayOfWeek ? ' is-current-day' : '';
                                        $selectStyle = $selectedDriverId > 0
                                            ? 'background-color:' . htmlspecialchars($routeInfo['driver_color']) . ';color:#fff;border-color:transparent;'
                                            : '';
                                        ?>
                                        <div class="weekly-route-day<?= $dayClass ?>">
                                            <select class="standing-route-select driver-select"
                                                    data-customer-id="<?= $customerId ?>"
                                                    data-day="<?= (int)$dayNum ?>"
                                                    title="<?= htmlspecialchars($dayLabel) ?> standing route"
                                                    style="<?= $selectStyle ?>"
                                                    onchange="saveStandingRoute(this)">
 <option value="0">-</option>
                                                <?php foreach ($drivers as $driver): ?>
                                                    <option value="<?= (int)$driver['id'] ?>"<?= $selectedDriverId === (int)$driver['id'] ? ' selected' : '' ?>>
                                                        <?= htmlspecialchars(bakery_driver_choice_label((string)$driver['name'], $driverAppUse[(int)$driver['id']] ?? ['label' => '', 'stale' => true])) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="unassigned-row-actions">
                                    <a class="btn btn-sm btn-outline-primary"
                                       href="daily_orders.php?date=<?= urlencode($selectedDate) ?>&view=edit&review=all#order-<?= (int)$order['id'] ?>">
                                        <?= htmlspecialchars(bakery_t('driver_assignment.edit_dated_order')) ?>
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Route Optimization Modal -->
<div id="route-modal" class="modal-overlay" style="display: none;">
    <div class="modal">
        <div class="modal-header">
            <h3>Route Optimization</h3>
            <button class="close-btn" onclick="closeRouteModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div id="route-map" style="height: 400px; width: 100%; margin-bottom: 20px;"></div>
            <div id="route-info"></div>
            <div id="route-list"></div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-primary" onclick="saveOptimizedRoute()">Save Route</button>
            <button class="btn btn-secondary" onclick="closeRouteModal()">Cancel</button>
        </div>
    </div>
</div>

<!-- Add Customer to Route Modal -->
<div id="add-customer-modal" class="modal-overlay" style="display: none;">
    <div class="modal add-customer-modal">
        <div class="modal-header">
            <h3>Add a One-Time Stop</h3>
            <button type="button" class="close-btn" onclick="closeAddCustomerModal()">&times;</button>
        </div>
        <div class="modal-body">
            <p class="add-customer-intro">
                Choose the customer and they will be added to this driver's route for
                <?= htmlspecialchars(date('l, F j', strtotime($selectedDate))) ?> only.
            </p>
            <input type="hidden" id="add-customer-driver-id" value="">
            <label class="add-customer-field">
                <span>Driver</span>
                <select id="add-customer-driver-select" class="driver-select">
                    <?php foreach ($drivers as $driver): ?>
                        <option value="<?= (int)$driver['id'] ?>"><?= htmlspecialchars(bakery_driver_choice_label((string)$driver['name'], $driverAppUse[(int)$driver['id']] ?? ['label' => '', 'stale' => true])) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="add-customer-field">
                <span>Customer</span>
                <input type="search" id="add-customer-search" class="add-customer-search"
                       placeholder="Search by name, address, or zone…" autocomplete="off">
                <select id="add-customer-select" size="8" required>
                    <?php foreach ($activeCustomers as $customer): ?>
                        <?php
                        $custId = (int)$customer['id'];
                        $assignedDriverId = $assignedCustomerIdsToday[$custId] ?? 0;
                        $statusHint = $assignedDriverId > 0
                            ? ' (on route today)'
                            : '';
                        $searchBlob = strtolower(trim(
                            ($customer['name'] ?? '') . ' '
                            . ($customer['address'] ?? '') . ' '
                            . ($customer['zone'] ?? '')
                        ));
                        ?>
                        <option value="<?= $custId ?>"
                                data-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES) ?>"
                                data-assigned-driver="<?= $assignedDriverId ?>">
                            <?= htmlspecialchars($customer['name']) ?><?= $statusHint ?>
                            <?php if (!empty($customer['address'])): ?>
                                - <?= htmlspecialchars($customer['address']) ?>
                            <?php endif; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="add-customer-checkbox">
                <input type="checkbox" id="add-customer-save-standing-route"
                       onchange="setAddCustomerStandingOptionsVisibility()">
                Also make this a recurring <?= htmlspecialchars($dayName) ?> stop
            </label>
            <div id="add-customer-standing-section" class="add-customer-standing-section" hidden>
                <div class="add-customer-standing-header">
                    <strong>Standing order for <?= htmlspecialchars($dayName) ?></strong>
 <span class="add-customer-standing-hint">Optional. Set products for future weeks too</span>
                </div>
                <div class="add-customer-standing-actions">
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="applyPanDulceInAddModal()">
                        Apply Pan Dulce standard
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="addStandingOrderRow()">
                        + Add product
                    </button>
                </div>
                <div id="add-customer-standing-rows" class="add-customer-standing-rows"></div>
                <input type="hidden" id="add-customer-apply-pan-dulce" value="0">
            </div>
            <div id="add-customer-status" class="add-customer-status" aria-live="polite"></div>
            <div id="add-customer-empty-actions" hidden>
                <p id="add-customer-empty-warning"></p>
                <button type="button" class="btn btn-primary" id="add-customer-restore-btn"><?php bakery_te('driver_assignment.restore_standing'); ?></button>
                <button type="button" class="btn btn-outline" id="add-customer-keep-empty-btn"><?php bakery_te('driver_assignment.add_without_restore'); ?></button>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-primary" onclick="submitAddCustomerToRoute()">Add Stop to Today’s Route</button>
            <button type="button" class="btn btn-secondary" onclick="closeAddCustomerModal()">Cancel</button>
        </div>
    </div>
</div>

<!-- Edit Assignments Modal -->
<div id="edit-modal" class="modal-overlay" style="display: none;">
    <div class="modal">
        <div class="modal-header">
            <h3>Edit Driver Assignments</h3>
            <button class="close-btn" onclick="closeEditModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div id="edit-assignments-content"></div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-primary" onclick="saveAssignments()">Save Changes</button>
            <button class="btn btn-secondary" onclick="closeEditModal()">Cancel</button>
        </div>
    </div>
</div>


<script>
window.__DRIVER_ASSIGNMENT__ = {
    selectedDate: <?php echo bakery_json_for_html($selectedDate, '""'); ?>,
    apiKey: <?php echo bakery_json_for_html(GOOGLE_MAPS_API_KEY, '""'); ?>,
    standingRoutes: <?php echo bakery_json_for_html($standingRoutes, '[]'); ?>,
    dailyOrders: <?php echo bakery_json_for_html($dailyOrders, '[]'); ?>,
    ordersByDriver: <?php echo bakery_json_for_html($ordersByDriver, '{}'); ?>,
    driversById: <?php echo bakery_json_for_html($driversById, '{}'); ?>,
    dayOfWeek: <?php echo (int)$dayOfWeek; ?>,
    dayName: <?php echo bakery_json_for_html($dayName, '""'); ?>,
    activeCustomers: <?php echo bakery_json_for_html($activeCustomers, '[]'); ?>,
    productsForStanding: <?php echo bakery_json_for_html($productsForStanding, '[]'); ?>,
    assignedCustomerIdsToday: <?php echo bakery_json_for_html($assignedCustomerIdsToday, '{}'); ?>,
    buildConfirm: <?php echo bakery_json_for_html(bakery_t('driver_assignment.build_confirm'), '""'); ?>,
    unassignConfirm: <?php echo bakery_json_for_html(bakery_t('driver_assignment.unassign_confirm'), '""'); ?>,
    emptyOrderWarning: <?php echo bakery_json_for_html(bakery_t('driver_assignment.empty_order_warning', ['customer' => '']), '""'); ?>,
    restoreStanding: <?php echo bakery_json_for_html(bakery_t('driver_assignment.restore_standing'), '""'); ?>,
    addWithoutRestore: <?php echo bakery_json_for_html(bakery_t('driver_assignment.add_without_restore'), '""'); ?>,
    maxStops: <?php echo (int)$routeMaxStops; ?>,
    stopLimitPattern: <?php echo bakery_json_for_html($stopLimitPattern, '""'); ?>,
    suggestHeading: <?php echo bakery_json_for_html($suggestHeading, '""'); ?>,
    suggestHelp: <?php echo bakery_json_for_html($suggestHelp, '""'); ?>,
    suggestNoTime: <?php echo bakery_json_for_html($suggestNoTime, '""'); ?>,
    suggestBy: <?php echo bakery_json_for_html($suggestBy, '""'); ?>
};
</script>
<script src="<?php echo bakery_asset_href('includes/driver_assignment.js'); ?>" defer></script>
<script defer>
(function () {
    var config = window.__DRIVER_ASSIGNMENT__ || {};

    function driverName(driverId) {
        var info = (config.driversById || {})[String(driverId)] || (config.driversById || {})[driverId] || {};
        if (info.name) return info.name;
        var heading = document.querySelector('.driver-section[data-driver-id="' + driverId + '"] h3');
        return heading ? heading.textContent.trim() : 'Driver';
    }

    function countStops(driverId) {
        var list = document.querySelector('.route-order-list[data-driver-id="' + driverId + '"]');
        if (!list) return 0;
        return list.querySelectorAll('.order-item').length;
    }

    function stopLimitLine(name, stops) {
        var limit = parseInt(config.maxStops, 10) || 15;
        if (!(stops > limit)) return '';
        return String(config.stopLimitPattern || '__NAME__: __STOPS__ stops, limit __LIMIT__')
            .replace('__NAME__', name)
            .replace('__STOPS__', String(stops))
            .replace('__LIMIT__', String(limit));
    }

    function warnLimit(name, stops) {
        var line = stopLimitLine(name, stops);
        if (line) window.alert(line);
    }

    if (typeof saveAssignments === 'function') {
        var originalSave = saveAssignments;
        window.saveAssignments = function (assignments, mode) {
            var saveMode = mode || 'replace';
            var driverId = window.currentDriverId || (assignments && assignments[0] && assignments[0].driver_id);
            if (!assignments) {
                driverId = window.currentDriverId;
                var items = document.querySelectorAll('#edit-assignments-content .assignment-item');
                warnLimit(driverName(driverId), items.length);
            } else if (saveMode === 'append') {
                var extra = 0;
                assignments.forEach(function (row) {
                    var id = String(row.daily_order_id);
                    var existing = document.querySelector('.route-order-list[data-driver-id="' + driverId + '"] .order-item[data-order-id="' + id + '"]');
                    if (!existing) extra += 1;
                });
                warnLimit(driverName(driverId), countStops(driverId) + extra);
            } else if (saveMode === 'reorder') {
                warnLimit(driverName(driverId), Math.max(countStops(driverId), assignments.length));
            } else {
                warnLimit(driverName(driverId), assignments.length);
            }
            return originalSave.apply(this, arguments);
        };
    }

    if (typeof transferAssignments === 'function') {
        var originalTransfer = transferAssignments;
        window.transferAssignments = function (dailyOrderIds, fromDriverId, toDriverId, options) {
            options = options || {};
            var ids = Array.isArray(dailyOrderIds) ? dailyOrderIds : [dailyOrderIds];
            var projected = countStops(toDriverId) + ids.length;
            var line = stopLimitLine(driverName(toDriverId), projected);
            if (line && options.skipConfirm === true) {
                window.alert(line);
            } else if (line) {
                options.confirmMessage = line + '\n\n' + (options.confirmMessage || ('Move ' + ids.length + ' stop' + (ids.length === 1 ? '' : 's') + ' to the selected driver?'));
            }
            return originalTransfer.call(this, dailyOrderIds, fromDriverId, toDriverId, options);
        };
    }

    if (typeof submitAddCustomerToRoute === 'function') {
        var originalAdd = submitAddCustomerToRoute;
        window.submitAddCustomerToRoute = function (extra) {
            var driverId = parseInt(document.getElementById('add-customer-driver-select') && document.getElementById('add-customer-driver-select').value, 10);
            if (driverId > 0) {
                warnLimit(driverName(driverId), countStops(driverId) + 1);
            }
            return originalAdd.call(this, extra);
        };
    }

    if (typeof assignFromStandingRoutes === 'function') {
        var originalRestore = assignFromStandingRoutes;
        window.assignFromStandingRoutes = function (driverId, button) {
            var add = parseInt(button && button.getAttribute('data-add-count') || '0', 10);
            warnLimit(driverName(driverId), countStops(driverId) + add);
            return originalRestore.call(this, driverId, button);
        };
    }
})();
</script>




<?php require_once 'includes/footer.php'; ?>
