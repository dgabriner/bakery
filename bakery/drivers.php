<?php
define('ACCESS_ALLOWED', true);
require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/google_maps_config.php';
require_once 'includes/drivers_board.php';
require_once 'includes/route_load.php';
require_once 'includes/ui.php';

$page_title = bakery_t('nav.item.drivers_routes');
bakery_ensure_standing_routes_order_column($db);

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');

    try {
        switch ($_POST['action']) {
            case 'create':
                $name = trim($_POST['name'] ?? '');
                if ($name === '') {
                    throw new Exception('Driver name is required');
                }
                $stmt = $db->prepare('INSERT INTO drivers (name) VALUES (?)');
                $stmt->execute([$name]);
                echo json_encode(['success' => true, 'message' => 'Driver created successfully', 'id' => $db->lastInsertId()]);
                exit;

            case 'update':
                $id = (int)($_POST['id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                if ($id <= 0) {
                    throw new Exception('Invalid driver ID');
                }
                if ($name === '') {
                    throw new Exception('Driver name is required');
                }
                bakery_ensure_drivers_archived_column($db);
                $stmt = $db->prepare('UPDATE drivers SET name = ? WHERE id = ?');
                $stmt->execute([$name, $id]);
                echo json_encode(['success' => true, 'message' => 'Driver updated successfully']);
                exit;

            case 'archive':
                $id = (int)($_POST['id'] ?? 0);
                if ($id <= 0) {
                    throw new Exception('Invalid driver ID');
                }
                bakery_ensure_drivers_archived_column($db);
                $stmt = $db->prepare('UPDATE drivers SET archived = 1, archived_at = NOW() WHERE id = ?');
                $stmt->execute([$id]);
                echo json_encode(['success' => true, 'message' => 'Driver archived successfully']);
                exit;

            case 'unarchive':
                $id = (int)($_POST['id'] ?? 0);
                if ($id <= 0) {
                    throw new Exception('Invalid driver ID');
                }
                bakery_ensure_drivers_archived_column($db);
                $stmt = $db->prepare('UPDATE drivers SET archived = 0, archived_at = NULL WHERE id = ?');
                $stmt->execute([$id]);
                echo json_encode(['success' => true, 'message' => 'Driver restored successfully']);
                exit;

            case 'delete':
                $id = (int)($_POST['id'] ?? 0);
                if ($id <= 0) {
                    throw new Exception('Invalid driver ID');
                }

                $stmt = $db->prepare('SELECT COUNT(*) FROM standing_routes WHERE driver_id = ?');
                $stmt->execute([$id]);
                $routeCount = (int)$stmt->fetchColumn();

                $stmt = $db->prepare('SELECT COUNT(*) FROM daily_order_assignments WHERE driver_id = ?');
                $stmt->execute([$id]);
                $assignmentCount = (int)$stmt->fetchColumn();

                $stmt = $db->prepare('SELECT COUNT(*) FROM users WHERE driver_id = ?');
                $stmt->execute([$id]);
                $userCount = (int)$stmt->fetchColumn();

                if ($routeCount > 0 || $assignmentCount > 0 || $userCount > 0) {
                    $parts = [];
                    if ($routeCount > 0) {
                        $parts[] = "$routeCount standing route(s)";
                    }
                    if ($assignmentCount > 0) {
                        $parts[] = "$assignmentCount daily assignment(s)";
                    }
                    if ($userCount > 0) {
                        $parts[] = "$userCount linked user account(s)";
                    }
                    throw new Exception('Cannot delete driver: has ' . implode(', ', $parts) . '. Remove assignments first.');
                }

                $stmt = $db->prepare('DELETE FROM drivers WHERE id = ?');
                $stmt->execute([$id]);
                echo json_encode(['success' => true, 'message' => 'Driver deleted successfully']);
                exit;

            case 'save_route':
                $driverId = (int)$_POST['driver_id'];
                $customerId = (int)$_POST['customer_id'];
                $dayOfWeek = (int)$_POST['day_of_week'];
                // Canonical weekday numbering is 1=Mon ... 7=Sun.
                if ($dayOfWeek === 0) {
                    $dayOfWeek = 7;
                }
                if ($dayOfWeek < 1 || $dayOfWeek > 7) {
                    throw new Exception('Invalid day of week');
                }

                bakery_ensure_drivers_archived_column($db);
                // One shared writer for a customer's standing driver per weekday
                // (transactional, keeps or appends the stop position).
                require_once __DIR__ . '/includes/standing_route_analysis.php';
                if (($_POST['restore'] ?? '') === '1') {
                    // Undo of a remove: put the route row back without seeding
                    // standing demand the day did not have before.
                    bakery_standing_route_save($db, $customerId, $driverId, $dayOfWeek, false);
                } else {
                    bakery_standing_route_save($db, $customerId, $driverId, $dayOfWeek);
                }

                echo json_encode(['success' => true]);
                exit;

            case 'save_route_order':
                $driverId = (int)($_POST['driver_id'] ?? 0);
                $dayOfWeek = (int)($_POST['day_of_week'] ?? 0);
                $customerIds = json_decode((string)($_POST['customer_ids'] ?? '[]'), true);
                if (!is_array($customerIds)) {
                    throw new Exception('Invalid route order request');
                }
                // One writer for standing stop order (also used by the Delivery Manager).
                require_once __DIR__ . '/includes/standing_route_analysis.php';
                bakery_standing_route_save_order($db, $driverId, $dayOfWeek, $customerIds);

                echo json_encode(['success' => true, 'message' => 'Standing route order saved']);
                exit;

            case 'fill_route_order':
                // Give every stop with no place a place, from the driver's recent routes.
                require_once __DIR__ . '/includes/standing_route_analysis.php';
                $filled = bakery_standing_route_fill_all_missing_order($db);
                echo json_encode(['success' => true, 'routes' => $filled['routes'], 'stops' => $filled['stops']]);
                exit;
        }
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

// Load data
$error = null;
$showArchived = isset($_GET['show_archived']) && $_GET['show_archived'] === '1';
$dayNames = bakery_day_names();
$dayShortNames = bakery_day_names(true);
$dayLetters = [];
foreach ($dayShortNames as $dayNum => $shortName) {
    $dayLetters[$dayNum] = function_exists('mb_substr') ? mb_substr($shortName, 0, 1) : substr($shortName, 0, 1);
}
$zoneNoneLabel = bakery_t('drivers.zone_none');

$board = ['drivers' => [], 'archived_drivers' => [], 'customers' => [], 'stops' => [], 'route_driver' => [], 'order_units' => [], 'driver_stats' => []];
try {
    $board = bakery_drivers_board_load($db);
} catch (Exception $e) {
    $error = 'Error loading data: ' . htmlspecialchars($e->getMessage());
}
$drivers = $board['drivers'];
$archivedDrivers = $board['archived_drivers'];
$allDriversById = $drivers + $archivedDrivers;
$stopsByDriverDay = $board['stops'];
$routeDriverByCustomerDay = $board['route_driver'];
$orderUnitsByCustomerDay = $board['order_units'];
$driverStats = $board['driver_stats'];
$standingHold = bakery_drivers_board_standing_hold($stopsByDriverDay);
$maxStops = max(1, (int)(bakery_route_load_settings($db)['max_stops'] ?? 15));
$customersByZone = [];
foreach ($board['customers'] as $customer) {
    $zone = trim((string)$customer['zone']) !== '' ? (string)$customer['zone'] : $zoneNoneLabel;
    $customersByZone[$zone][] = $customer;
}

$boardState = bakery_drivers_board_state($_GET, $drivers, $archivedDrivers, $stopsByDriverDay);
$selectedDriverId = $boardState['selected_driver_id'];
$viewingArchived = $boardState['viewing_archived'];
$shownDriverIds = $boardState['shown_driver_ids'];
$laneDriverIds = $boardState['lane_driver_ids'];
$viewDay = $boardState['view_day'];
$focusCustomerId = $boardState['focus_customer_id'];
$listFilter = $boardState['list_filter'];
$allDriversForPanel = $viewingArchived ? $archivedDrivers : $drivers;

$customerData = bakery_drivers_board_customer_data($board, $zoneNoneLabel);
$driverData = [];
foreach ($allDriversById as $driverId => $driverInfo) {
    $driverData[$driverId] = [
        'name' => $driverInfo['name'],
        'color' => $driverInfo['color'],
        'archived' => !empty($driverInfo['archived']),
    ];
}

// Stops with no place in their route: the overnight build puts them last.
$missingOrder = [];
if (!$viewingArchived) {
    require_once __DIR__ . '/includes/standing_route_analysis.php';
    try {
        $missingOrder = bakery_standing_route_missing_order($db);
    } catch (Throwable $e) {
        $missingOrder = [];
    }
}
$missingOrderStops = array_sum(array_column($missingOrder, 'missing'));

$weekStopsLabel = function (int $count): string {
    return bakery_t_count('drivers.week_stops_one', 'drivers.week_stops_many', $count);
};

$renderStop = function (array $stop, int $dayNum) use ($dayNames, $zoneNoneLabel, $viewingArchived): void {
    $zone = trim($stop['customer_zone']) !== '' ? $stop['customer_zone'] : $zoneNoneLabel;
    $name = $stop['customer_name'];
    // A week board prints hundreds of these cards. The card is all flex
    // boxes, so the indentation between tags is dropped to keep the page
    // lighter on old phones.
    ob_start();
    ?>
    <div class="assigned-customer<?php echo $stop['is_active'] ? '' : ' is-inactive'; ?>"
         draggable="<?php echo $viewingArchived ? 'false' : 'true'; ?>"
         data-customer-id="<?php echo (int)$stop['customer_id']; ?>"
         data-customer-name="<?php echo htmlspecialchars($name); ?>"
         data-customer-zone="<?php echo htmlspecialchars($zone); ?>"
         data-address="<?php echo htmlspecialchars($stop['address']); ?>"
         data-latitude="<?php echo htmlspecialchars($stop['latitude']); ?>"
         data-longitude="<?php echo htmlspecialchars($stop['longitude']); ?>"
         data-deliver-by="<?php echo htmlspecialchars($stop['deliver_by']); ?>"
         data-deliver-after="<?php echo htmlspecialchars($stop['deliver_after']); ?>"
         data-delivery-time="<?php echo (int)$stop['delivery_time']; ?>">
        <button type="button" class="route-drag-handle" aria-label="<?php bakery_te('drivers.drag_label', ['name' => $name]); ?>" title="<?php bakery_te('drivers.drag_reorder'); ?>">⋮⋮</button>
        <span class="route-position" aria-hidden="true"></span>
        <span class="stop-main">
            <button type="button" class="customer-name"><?php echo htmlspecialchars($name); ?></button>
            <span class="stop-meta">
                <span class="route-arrival-time">--:--</span>
                <span class="stop-duration"><?php bakery_te('drivers.minutes_short', ['minutes' => (int)$stop['delivery_time']]); ?></span>
                <span class="stop-zone"><?php echo htmlspecialchars($zone); ?></span>
                <?php if (!$stop['is_active']): ?><span class="stop-flag"><?php bakery_te('drivers.inactive_tag'); ?></span><?php endif; ?>
                <span class="stop-flag stop-late-flag" hidden><?php bakery_te('drivers.late_tag'); ?></span>
            </span>
        </span>
        <span class="route-move-buttons">
            <button type="button" class="route-move-btn" data-move="up" aria-label="<?php bakery_te('drivers.move_up'); ?>">↑</button>
            <button type="button" class="route-move-btn" data-move="down" aria-label="<?php bakery_te('drivers.move_down'); ?>">↓</button>
        </span>
        <button type="button" class="delete-customer" aria-label="<?php bakery_te('drivers.remove_from_day', ['name' => $name, 'day' => $dayNames[$dayNum]]); ?>" title="<?php bakery_te('drivers.remove_from_day', ['name' => $name, 'day' => $dayNames[$dayNum]]); ?>">×</button>
    </div>
    <?php
    echo preg_replace(['/>\s+</', '/\n\s+/'], ['><', ' '], (string)ob_get_clean()) . "\n";
};

$boardUrl = function (array $changes) use ($selectedDriverId, $shownDriverIds, $viewDay, $focusCustomerId, $listFilter): string {
    $state = [
        'driver_id' => $selectedDriverId,
        'with' => implode(',', array_values(array_diff($shownDriverIds, [$selectedDriverId]))),
        'day' => $viewDay ?: '',
        'customer' => $focusCustomerId ?: '',
        'list' => $listFilter === 'off' ? '' : $listFilter,
    ];
    $state = array_merge($state, $changes);
    return 'drivers.php?' . http_build_query(array_filter($state, function ($value) {
        return $value !== '' && $value !== 0 && $value !== null;
    }));
};

require_once 'includes/header.php';
require_once 'includes/nav.php';
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/drivers.css'); ?>">

<div class="drivers-page<?php echo $viewingArchived ? ' viewing-archived' : ''; ?>">
    <?php if ($error): ?>
        <div class="alert alert-danger"><?php echo $error; ?></div>
    <?php endif; ?>

    <div class="page-header">
        <h1><?php bakery_te('nav.item.drivers_routes'); ?></h1>
        <p><?php bakery_te('drivers.subtitle'); ?></p>
    </div>

    <?php if ($missingOrderStops > 0): ?>
    <section class="order-fill" data-order-fill aria-labelledby="orderFillTitle">
        <div class="order-fill-text">
            <h2 id="orderFillTitle"><?php echo htmlspecialchars(bakery_t_count('drivers.order_fill_title_one', 'drivers.order_fill_title_many', $missingOrderStops)); ?></h2>
            <p><?php bakery_te('drivers.order_fill_body'); ?></p>
            <ul class="order-fill-list">
                <?php foreach ($missingOrder as $route): ?>
                    <li><?php echo htmlspecialchars(bakery_t('drivers.order_fill_route', [
                        'driver' => $route['driver_name'] !== '' ? $route['driver_name'] : ('#' . $route['driver_id']),
                        'day' => $dayShortNames[$route['day_of_week']] ?? (string)$route['day_of_week'],
                        'missing' => $route['missing'],
                        'stops' => $route['stops'],
                    ])); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <div class="order-fill-actions">
            <button type="button" class="btn btn-primary" data-order-fill-run><?php bakery_te('drivers.order_fill_button'); ?></button>
            <p class="order-fill-status" data-order-fill-status role="status" aria-live="polite"></p>
        </div>
    </section>
    <?php endif; ?>

    <div class="drivers-layout">
        <!-- Driver List Sidebar -->
        <aside class="driver-sidebar">
            <div class="sidebar-header">
                <h2><?php bakery_te('drivers.active_heading', ['count' => count($drivers)]); ?></h2>
                <button type="button" class="btn btn-primary btn-sm" onclick="openDriverModal()"><?php bakery_te('drivers.add'); ?></button>
            </div>

            <?php if (empty($drivers)): ?>
                <div class="empty-drivers">
                    <p><?php bakery_te('drivers.no_active'); ?></p>
                    <button type="button" class="btn btn-primary" onclick="openDriverModal()"><?php bakery_te('drivers.create_first'); ?></button>
                </div>
            <?php else: ?>
                <div class="driver-list" id="driver-list-active" data-swap>
                    <?php foreach ($drivers as $driverId => $driverInfo): ?>
                        <a href="<?php echo htmlspecialchars($boardUrl(['driver_id' => $driverId, 'with' => implode(',', array_values(array_diff($shownDriverIds, [$driverId, $selectedDriverId])))])); ?>"
                           class="driver-list-item <?php echo $driverId == $selectedDriverId && !$viewingArchived ? 'active' : ''; ?>"
                           data-main-link="sidebar"
                           data-driver-id="<?php echo $driverId; ?>">
                            <div class="driver-avatar" style="background: <?php echo $driverInfo['color']; ?>">
                                <?php echo htmlspecialchars(strtoupper(substr($driverInfo['name'], 0, 1))); ?>
                            </div>
                            <div class="driver-list-info">
                                <span class="driver-list-name"><?php echo htmlspecialchars($driverInfo['name']); ?></span>
                                <span class="driver-list-stats"><?php echo htmlspecialchars($weekStopsLabel($driverStats[$driverId] ?? 0)); ?></span>
                            </div>
                            <div class="driver-list-actions" onclick="event.preventDefault(); event.stopPropagation();">
                                <button type="button" class="btn-icon" title="<?php bakery_te('drivers.edit_name_title'); ?>"
                                        onclick="openDriverModal(<?php echo (int)$driverId; ?>, <?php echo bakery_json_for_attr($driverInfo['name']); ?>)">✏️</button>
                                <button type="button" class="btn-icon btn-icon-archive" title="<?php bakery_te('drivers.archive_title'); ?>"
                                        onclick="archiveDriver(<?php echo (int)$driverId; ?>, <?php echo bakery_json_for_attr($driverInfo['name']); ?>)">📦</button>
                                <button type="button" class="btn-icon btn-icon-danger" title="<?php bakery_te('drivers.delete_title'); ?>"
                                        onclick="deleteDriver(<?php echo (int)$driverId; ?>, <?php echo bakery_json_for_attr($driverInfo['name']); ?>)">🗑️</button>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($archivedDrivers)): ?>
                <div class="archived-section">
                    <button type="button" class="archived-toggle" onclick="toggleArchivedSection(this)" aria-expanded="<?php echo $showArchived ? 'true' : 'false'; ?>">
                        <span><?php bakery_te('drivers.archived_heading', ['count' => count($archivedDrivers)]); ?></span>
                        <span class="archived-arrow"><?php echo $showArchived ? '▲' : '▼'; ?></span>
                    </button>
                    <div class="driver-list archived-list" id="archivedDriverList" style="<?php echo $showArchived ? '' : 'display:none;'; ?>">
                        <?php foreach ($archivedDrivers as $driverId => $driverInfo): ?>
                            <a href="drivers.php?driver_id=<?php echo $driverId; ?>&show_archived=1"
                               class="driver-list-item archived <?php echo $driverId == $selectedDriverId && $viewingArchived ? 'active' : ''; ?>">
                                <div class="driver-avatar archived-avatar" style="background: <?php echo $driverInfo['color']; ?>">
                                    <?php echo htmlspecialchars(strtoupper(substr($driverInfo['name'], 0, 1))); ?>
                                </div>
                                <div class="driver-list-info">
                                    <span class="driver-list-name"><?php echo htmlspecialchars($driverInfo['name']); ?></span>
                                    <span class="driver-list-stats">
                                        <?php
                                        $archivedStops = $driverStats[$driverId] ?? 0;
                                        echo htmlspecialchars($archivedStops > 0 ? $weekStopsLabel($archivedStops) : bakery_t('drivers.archived_label'));
                                        ?>
                                    </span>
                                </div>
                                <div class="driver-list-actions" onclick="event.preventDefault(); event.stopPropagation();">
                                    <button type="button" class="btn-icon btn-icon-restore" title="<?php bakery_te('drivers.restore_title'); ?>"
                                            onclick="unarchiveDriver(<?php echo (int)$driverId; ?>, <?php echo bakery_json_for_attr($driverInfo['name']); ?>)">↩️</button>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </aside>

        <!-- Route Management Panel -->
        <main class="driver-routes-panel">
            <?php if ($selectedDriverId > 0 && isset($allDriversForPanel[$selectedDriverId])): ?>
                <?php $selectedDriver = $allDriversForPanel[$selectedDriverId]; ?>
                <div class="panel-header">
                    <div class="panel-title">
                        <div class="driver-avatar large" style="background: <?php echo $selectedDriver['color']; ?>">
                            <?php echo htmlspecialchars(strtoupper(substr($selectedDriver['name'], 0, 1))); ?>
                        </div>
                        <div>
                            <h2><?php echo htmlspecialchars($selectedDriver['name']); ?></h2>
                            <span class="panel-subtitle">
                                <?php bakery_te($viewingArchived ? 'drivers.archived_readonly' : 'drivers.standing_routes'); ?>
                            </span>
                        </div>
                    </div>
                    <div class="panel-header-actions">
                        <?php if ($viewingArchived): ?>
                            <button type="button" class="btn btn-primary btn-sm"
                                    onclick="unarchiveDriver(<?php echo (int)$selectedDriverId; ?>, <?php echo bakery_json_for_attr($selectedDriver['name']); ?>)">
                                <?php bakery_te('drivers.restore_driver'); ?>
                            </button>
                        <?php else: ?>
                            <button type="button" class="btn btn-secondary btn-sm"
                                    onclick="openDriverModal(<?php echo (int)$selectedDriverId; ?>, <?php echo bakery_json_for_attr($selectedDriver['name']); ?>)">
                                <?php bakery_te('drivers.edit_name'); ?>
                            </button>
                            <button type="button" class="btn btn-secondary btn-sm"
                                    onclick="archiveDriver(<?php echo (int)$selectedDriverId; ?>, <?php echo bakery_json_for_attr($selectedDriver['name']); ?>)">
                                <?php bakery_te('drivers.archive'); ?>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($viewingArchived): ?>
                    <div class="archived-banner"><?php bakery_te('drivers.archived_banner'); ?></div>
                <?php endif; ?>

                <div class="board-toolbar">
                    <div class="toolbar-row" role="group" aria-label="<?php bakery_te('drivers.view_label'); ?>">
                        <span class="toolbar-label"><?php bakery_te('drivers.view_label'); ?></span>
                        <div class="segmented" id="view-day-buttons">
                            <button type="button" class="view-day-btn" data-day="0" aria-pressed="<?php echo $viewDay === 0 ? 'true' : 'false'; ?>"><?php bakery_te('drivers.whole_week'); ?></button>
                            <?php foreach ($dayShortNames as $dayNum => $shortName): ?>
                                <button type="button" class="view-day-btn" data-day="<?php echo $dayNum; ?>" aria-pressed="<?php echo $viewDay === $dayNum ? 'true' : 'false'; ?>" title="<?php echo htmlspecialchars($dayNames[$dayNum]); ?>"><?php echo htmlspecialchars($shortName); ?></button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php if (!$viewingArchived && count($drivers) > 1): ?>
                        <div class="toolbar-row" role="group" aria-label="<?php bakery_te('drivers.board_label'); ?>">
                            <span class="toolbar-label"><?php bakery_te('drivers.board_label'); ?></span>
                            <div class="lane-toggles" id="lane-toggles">
                                <?php foreach ($laneDriverIds as $driverId): ?>
                                    <?php if (!isset($drivers[$driverId])) { continue; } ?>
                                    <?php $isMain = $driverId === $selectedDriverId; ?>
                                    <button type="button" class="lane-toggle<?php echo $isMain ? ' is-main' : ''; ?>"
                                            data-driver-id="<?php echo $driverId; ?>"
                                            style="--driver-color: <?php echo $drivers[$driverId]['color']; ?>"
                                            aria-pressed="<?php echo in_array($driverId, $shownDriverIds, true) ? 'true' : 'false'; ?>"
                                            <?php echo $isMain ? 'disabled title="' . htmlspecialchars(bakery_t('drivers.main_driver_title')) . '"' : ''; ?>>
                                        <span class="lane-toggle-dot" aria-hidden="true"></span><?php echo htmlspecialchars($drivers[$driverId]['name']); ?>
                                    </button>
                                <?php endforeach; ?>
                                <button type="button" class="btn-link" id="lane-toggle-all" data-all="<?php bakery_te('drivers.show_all_drivers'); ?>" data-only="<?php bakery_te('drivers.only_main', ['name' => $selectedDriver['name']]); ?>"><?php bakery_te('drivers.show_all_drivers'); ?></button>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="route-board<?php echo $viewDay ? ' day-view' : ''; ?>" id="route-board" data-view-day="<?php echo $viewDay; ?>">
                    <div class="route-lanes" id="route-lanes" data-swap>
                        <?php foreach ($laneDriverIds as $driverId):
                            $laneDriver = $allDriversById[$driverId];
                            $laneArchived = !empty($laneDriver['archived']);
                            $laneShown = in_array($driverId, $shownDriverIds, true);
                            $laneStops = $stopsByDriverDay[$driverId] ?? [];
                        ?>
                            <section class="route-lane<?php echo $driverId === $selectedDriverId ? ' is-main' : ''; ?><?php echo $laneArchived ? ' is-archived' : ''; ?>"
                                     data-driver-id="<?php echo $driverId; ?>"
                                     data-driver-name="<?php echo htmlspecialchars($laneDriver['name']); ?>"
                                     data-archived="<?php echo $laneArchived ? '1' : '0'; ?>"
                                     style="--driver-color: <?php echo $laneDriver['color']; ?>"
                                     <?php echo $laneShown ? '' : 'hidden'; ?>>
                                <header class="lane-head">
                                    <span class="lane-dot" aria-hidden="true"></span>
                                    <strong class="lane-name"><?php echo htmlspecialchars($laneDriver['name']); ?></strong>
                                    <span class="lane-total"><?php echo htmlspecialchars($weekStopsLabel($driverStats[$driverId] ?? 0)); ?></span>
                                    <?php if ($driverId !== $selectedDriverId && !$laneArchived): ?>
                                        <span class="lane-actions">
                                            <a class="btn-link lane-make-main" data-main-link="lane" data-driver-id="<?php echo $driverId; ?>" href="<?php echo htmlspecialchars($boardUrl(['driver_id' => $driverId, 'with' => implode(',', array_values(array_diff($shownDriverIds, [$driverId])))])); ?>"><?php bakery_te('drivers.lane_make_main'); ?></a>
                                            <button type="button" class="btn-link lane-hide" data-driver-id="<?php echo $driverId; ?>"><?php bakery_te('drivers.lane_hide'); ?></button>
                                        </span>
                                    <?php endif; ?>
                                </header>
                                <div class="lane-days">
                                    <?php foreach ($dayNames as $dayNum => $dayName):
                                        $dayStops = $laneStops[$dayNum] ?? [];
                                    ?>
                                        <div class="day-cell" data-driver-id="<?php echo $driverId; ?>" data-day="<?php echo $dayNum; ?>">
                                            <div class="day-cell-head">
                                                <span class="day-name"><?php echo htmlspecialchars($dayName); ?></span>
                                                <?php
                                                $dayStopCount = count($dayStops);
                                                $overLimit = $dayStopCount > $maxStops;
                                                ?>
                                                <span class="day-count<?php echo $overLimit ? ' is-over' : ''; ?>"<?php echo $overLimit ? ' title="' . htmlspecialchars(bakery_t('standing_routes.load_over', ['limit' => $maxStops])) . '"' : ''; ?>><?php echo htmlspecialchars(bakery_drivers_board_stop_limit_text($dayStopCount, $maxStops)); ?></span>
                                                <span class="route-estimate" aria-live="polite"></span>
                                                <?php if (!$laneArchived && !$viewingArchived): ?>
                                                    <button type="button" class="btn btn-primary btn-sm optimize-route-btn" data-day="<?php echo $dayNum; ?>"><?php bakery_te('drivers.optimize'); ?></button>
                                                <?php endif; ?>
                                            </div>
                                            <div class="customer-list" data-day="<?php echo $dayNum; ?>" data-empty="<?php bakery_te('drivers.drop_here'); ?>">
                                                <?php foreach ($dayStops as $stop) { $renderStop($stop, $dayNum); } ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </section>
                        <?php endforeach; ?>
                    </div>
                </div>

                <section class="customers-container" aria-labelledby="customers-heading">
                    <div class="customers-head">
                        <h3 id="customers-heading"><?php bakery_te('drivers.customers_heading'); ?></h3>
                        <input type="search" id="customer-search" class="form-control customer-search" placeholder="<?php bakery_te('drivers.search_placeholder'); ?>" aria-label="<?php bakery_te('drivers.search_placeholder'); ?>" autocomplete="off">
                        <div class="segmented" id="customer-filter" role="group">
                            <button type="button" data-filter="off" aria-pressed="<?php echo $listFilter === 'off' ? 'true' : 'false'; ?>"><?php bakery_te('drivers.filter_off_board'); ?> <span class="filter-count"></span></button>
                            <button type="button" data-filter="needs" aria-pressed="<?php echo $listFilter === 'needs' ? 'true' : 'false'; ?>"><?php bakery_te('drivers.filter_needs_driver'); ?> <span class="filter-count"></span></button>
                            <button type="button" data-filter="all" aria-pressed="<?php echo $listFilter === 'all' ? 'true' : 'false'; ?>"><?php bakery_te('drivers.filter_all'); ?> <span class="filter-count"></span></button>
                        </div>
                    </div>
                    <p class="instruction-text"><?php bakery_te($viewingArchived ? 'drivers.customers_help_readonly' : 'drivers.customers_help'); ?></p>
                    <div class="week-legend">
                        <span><?php bakery_te('drivers.legend_days'); ?></span>
                        <?php foreach ($drivers as $driverId => $driverInfo): ?>
                            <span class="legend-item"><span class="wd" style="--driver-color: <?php echo $driverInfo['color']; ?>"></span><?php echo htmlspecialchars($driverInfo['name']); ?></span>
                        <?php endforeach; ?>
                        <span class="legend-item"><span class="wd wd-missing"></span><?php bakery_te('drivers.legend_missing'); ?></span>
                        <span class="legend-item"><span class="wd wd-none"></span><?php bakery_te('drivers.legend_none'); ?></span>
                    </div>

                    <div id="customer-zones" data-swap>
                        <?php foreach ($customersByZone as $zoneName => $zoneCustomers): ?>
                            <div class="zone-group">
                                <button type="button" class="zone-group-header" aria-expanded="true">
                                    <span class="zone-group-title"><?php echo htmlspecialchars($zoneName); ?></span>
                                    <span class="zone-customer-count" data-total="<?php echo count($zoneCustomers); ?>"><?php echo htmlspecialchars(bakery_t_count('drivers.zone_count_one', 'drivers.zone_count_many', count($zoneCustomers))); ?></span>
                                    <span class="zone-toggle-icon" aria-hidden="true">▼</span>
                                </button>
                                <div class="customers-list">
                                    <?php foreach ($zoneCustomers as $customer):
                                        $customerId = (int)$customer['id'];
                                        $weekLabel = [];
                                    ?>
                                        <div role="button" tabindex="0" class="customer-item"
                                             draggable="<?php echo $viewingArchived ? 'false' : 'true'; ?>"
                                             data-customer-id="<?php echo $customerId; ?>"
                                             data-customer-name="<?php echo htmlspecialchars((string)$customer['name']); ?>">
                                            <span class="customer-name" title="<?php echo htmlspecialchars((string)$customer['name']); ?>"><?php echo htmlspecialchars((string)$customer['name']); ?></span>
                                            <span class="week-dots" aria-hidden="true">
                                                <?php foreach ($dayLetters as $dayNum => $letter):
                                                    $dotDriverId = $routeDriverByCustomerDay[$customerId][$dayNum] ?? 0;
                                                    $hasOrder = !empty($orderUnitsByCustomerDay[$customerId][$dayNum]);
                                                    if ($dotDriverId > 0) {
                                                        $dotDriver = $allDriversById[$dotDriverId] ?? ['name' => '#' . $dotDriverId, 'color' => BAKERY_DRIVERS_BOARD_ARCHIVED_COLOR];
                                                        $dotTitle = $dayNames[$dayNum] . ': ' . $dotDriver['name'];
                                                        echo '<span class="wd" data-day="' . $dayNum . '" style="--driver-color: ' . htmlspecialchars($dotDriver['color']) . '" title="' . htmlspecialchars($dotTitle) . '">' . htmlspecialchars($letter) . '</span>';
                                                    } elseif ($hasOrder) {
                                                        $dotTitle = $dayNames[$dayNum] . ': ' . bakery_t('drivers.legend_missing');
                                                        echo '<span class="wd wd-missing" data-day="' . $dayNum . '" title="' . htmlspecialchars($dotTitle) . '">' . htmlspecialchars($letter) . '</span>';
                                                    } else {
                                                        $dotTitle = $dayNames[$dayNum] . ': ' . bakery_t('drivers.legend_none');
                                                        echo '<span class="wd wd-none" data-day="' . $dayNum . '" title="' . htmlspecialchars($dotTitle) . '">' . htmlspecialchars($letter) . '</span>';
                                                    }
                                                    $weekLabel[] = $dotTitle;
                                                endforeach; ?>
                                            </span>
                                            <span class="visually-hidden"><?php echo htmlspecialchars(implode('; ', $weekLabel)); ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <p class="list-empty" id="customer-list-empty" hidden><?php bakery_te('drivers.list_empty'); ?></p>
                </section>
            <?php else: ?>
                <div class="empty-state">
                    <h3><?php bakery_te('drivers.empty_title'); ?></h3>
                    <p><?php bakery_te('drivers.empty_body'); ?></p>
                    <button type="button" class="btn btn-primary" onclick="openDriverModal()"><?php bakery_te('drivers.add_driver'); ?></button>
                </div>
            <?php endif; ?>
        </main>
    </div>
</div>

<!-- One customer's week: opened by clicking a customer anywhere on the page. -->
<aside id="customer-focus" class="customer-focus" hidden aria-labelledby="focus-name">
    <div class="focus-head">
        <div class="focus-title">
            <h3 id="focus-name"></h3>
            <p class="focus-meta" id="focus-meta"></p>
        </div>
        <div class="focus-actions">
            <button type="button" class="btn btn-secondary btn-sm" id="focus-show-drivers" hidden></button>
            <button type="button" class="focus-close" id="focus-close" aria-label="<?php bakery_te('drivers.focus_close'); ?>" title="<?php bakery_te('drivers.focus_close'); ?>">×</button>
        </div>
    </div>
    <div class="focus-week" id="focus-week"></div>
</aside>

<!-- Create/Edit Driver Modal -->
<div id="driverModal" class="modal">
    <div class="modal-content modal-sm">
        <span class="close" onclick="closeDriverModal()">&times;</span>
        <h2 id="driverModalTitle"><?php bakery_te('drivers.modal_add'); ?></h2>
        <form id="driverForm">
            <input type="hidden" id="driverId" name="id">
            <div class="form-group">
                <label for="driverName"><?php bakery_te('drivers.name_label'); ?></label>
                <input type="text" id="driverName" name="name" class="form-control" required placeholder="<?php bakery_te('drivers.name_placeholder'); ?>">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeDriverModal()"><?php bakery_te('drivers.cancel'); ?></button>
                <button type="submit" class="btn btn-primary" id="driverSubmitBtn"><?php bakery_te('drivers.create'); ?></button>
            </div>
        </form>
    </div>
</div>

<div id="archive-warning" class="archive-warning" data-sf-overlay hidden>
    <div class="archive-warning-card" role="dialog" aria-modal="true" aria-labelledby="archive-warning-title">
        <h2 id="archive-warning-title"><?php bakery_te('drivers.archive_title'); ?></h2>
        <p id="archive-warning-body"></p>
        <p id="archive-warning-hold" hidden></p>
        <p><a id="archive-warning-link" href="standing_routes.php?view=board" hidden><?php echo htmlspecialchars(bakery_drivers_board_plain('drivers.archive_review', 'See these stores on Standing Routes', [], 'Ver estas tiendas en Rutas recurrentes')); ?></a></p>
        <div class="archive-warning-actions">
            <button type="button" class="btn btn-secondary" id="archive-warning-cancel" data-sf-overlay-close><?php bakery_te('drivers.cancel'); ?></button>
            <button type="button" class="btn btn-primary" id="archive-warning-go"><?php echo htmlspecialchars(bakery_drivers_board_plain('drivers.archive_anyway', 'Archive anyway', [], 'Archivar de todos modos')); ?></button>
        </div>
    </div>
</div>

<div id="messageBar" class="message-bar" style="display: none;" role="status"><span id="messageText"></span></div>

<?php
$driversBoot = [
    'selectedDriverId' => (int)$selectedDriverId,
    'maxStops' => (int)$maxStops,
    'holds' => (object)$standingHold,
    'viewingArchived' => (bool)$viewingArchived,
    'viewDay' => (int)$viewDay,
    'shownDriverIds' => array_values($shownDriverIds),
    'focusCustomerId' => (int)$focusCustomerId,
    'listFilter' => $listFilter,
    'dayNames' => $dayNames,
    'dayShortNames' => $dayShortNames,
    'drivers' => (object)$driverData,
    'customers' => (object)$customerData,
    'strings' => [
        'stopsOne' => bakery_t('drivers.stops_one'),
        'stopsMany' => bakery_t('drivers.stops_many'),
        'stopLimit' => bakery_drivers_board_plain('drivers.stop_limit', ':stops / :limit', [], ':stops / :limit'),
        'stopLimitOver' => bakery_t('standing_routes.load_over'),
        'estimateRoutine' => bakery_t('drivers.estimate_routine'),
        'estimateDirections' => bakery_t('drivers.estimate_directions'),
        'optimize' => bakery_t('drivers.optimize'),
        'optimizing' => bakery_t('drivers.optimizing'),
        'calculating' => bakery_t('drivers.calculating'),
        'optimizeTooMany' => bakery_t('drivers.optimize_too_many'),
        'optimizeNeedsAddress' => bakery_t('drivers.optimize_needs_address'),
        'optimizeLoading' => bakery_t('drivers.optimize_loading'),
        'optimizeFailed' => bakery_t('drivers.optimize_failed'),
        'optimizeDone' => bakery_t('drivers.optimize_done'),
        'optimizeWindowsLeft' => bakery_t('drivers.optimize_windows_left'),
        'optimizeWindowsMet' => bakery_t('drivers.optimize_windows_met'),
        'lateTitle' => bakery_t('drivers.late_title'),
        'lateTag' => bakery_t('drivers.late_tag'),
        'offWeekTitle' => bakery_t('drivers.filter_off_week_title'),
        'offDayTitle' => bakery_t('drivers.filter_off_day_title'),
        'noDelivery' => bakery_t('drivers.focus_no_delivery'),
        'stopOf' => bakery_t('drivers.focus_stop'),
        'arrive' => bakery_t('drivers.focus_arrive'),
        'after' => bakery_t('drivers.focus_after'),
        'before' => bakery_t('drivers.focus_before'),
        'firstStop' => bakery_t('drivers.focus_first'),
        'lastStop' => bakery_t('drivers.focus_last'),
        'noOrder' => bakery_t('drivers.focus_no_order'),
        'missingDriver' => bakery_t('drivers.legend_missing'),
        'showLane' => bakery_t('drivers.focus_show_lane'),
        'showDrivers' => bakery_t('drivers.focus_show_all'),
        'windowAfter' => bakery_t('drivers.focus_window_after'),
        'windowBy' => bakery_t('drivers.focus_window_by'),
        'service' => bakery_t('drivers.focus_service'),
        'inactive' => bakery_t('drivers.focus_inactive'),
        'archivedDriver' => bakery_t('drivers.focus_archived_driver'),
        'driverFor' => bakery_t('drivers.focus_driver_for'),
        'saved' => bakery_t('drivers.saved'),
        'removeArm' => bakery_t('drivers.remove_arm'),
        'removedUndo' => bakery_t('drivers.removed_undo'),
        'undo' => bakery_t('driver_assignment.ui.undo'),
        'moveConfirm' => bakery_t('drivers.move_confirm'),
        'errorGeneric' => bakery_t('drivers.error_generic'),
        'arriveLeave' => bakery_t('drivers.arrive_leave'),
        'modalAdd' => bakery_t('drivers.modal_add'),
        'modalEdit' => bakery_t('drivers.modal_edit'),
        'create' => bakery_t('drivers.create'),
        'update' => bakery_t('drivers.update'),
        'deleteConfirm' => bakery_t('drivers.delete_confirm'),
        'archiveConfirm' => bakery_t('drivers.archive_confirm'),
        'archiveHolds' => bakery_drivers_board_plain('drivers.archive_holds', ':name still holds :stores stores across :days weekdays. Archiving does not move them.', [], ':name todavía tiene :stores tiendas en :days días de la semana. Archivarlo no las mueve.'),
        'archiveHoldsNone' => bakery_drivers_board_plain('drivers.archive_holds_none', ':name has no standing stores.', [], ':name no tiene tiendas en la ruta fija.'),
        'archiveReview' => bakery_drivers_board_plain('drivers.archive_review', 'See these stores on Standing Routes', [], 'Ver estas tiendas en Rutas recurrentes'),
        'zoneCountOne' => bakery_t('drivers.zone_count_one'),
        'zoneCountMany' => bakery_t('drivers.zone_count_many'),
        'orderFillConfirm' => bakery_t('drivers.order_fill_confirm'),
        'orderFillWorking' => bakery_t('drivers.order_fill_working'),
        'orderFillDone' => bakery_t('drivers.order_fill_done'),
    ],
];
?>
<script>
window.__DRIVERS__ = <?php echo bakery_json_for_html($driversBoot, '{}'); ?>;
</script>
<?php echo bakery_ui_script_tag(); ?>
<script src="<?php echo bakery_asset_href('includes/drivers.js'); ?>" defer></script>

<?php if (defined('GOOGLE_MAPS_API_KEY') && GOOGLE_MAPS_API_KEY !== ''): ?>
<script async defer src="https://maps.googleapis.com/maps/api/js?key=<?php echo urlencode(GOOGLE_MAPS_API_KEY); ?>&loading=async"></script>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>
