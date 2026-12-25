<?php
define('ACCESS_ALLOWED', true);
define('BAKERY_PAGE_BUILD', 'driver-assignment-board-20261220');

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

/** Short page text with an English fallback, so a missing key never shows its name. */
function da_t(string $key, array $params = [], string $fallback = ''): string
{
    static $spanish = [
        'reason_removed_prep' => 'Quitada en preparación por :name',
        'reason_driver_archived' => 'repartidor archivado',
        'reason_skip_restored' => 'Se restauró el día saltado',
        'reason_new_store' => 'Tienda nueva',
        'reason_no_standing' => 'Sin repartidor habitual',
        'reason_not_on_route' => 'No está en la ruta de hoy',
        'add_to_limit' => 'Agregar a :name → :stops',
        'hidden_zero' => 'Se ocultan :count pedidos sin piezas',
        'giveaway' => 'Más fáciles de pasar a otro: :stores',
        'giveaway_detail' => 'Solo es un consejo. Más fáciles de pasar a otro: :stores. Usa Mover para cambiar la ruta.',
        'save_weekday_confirm' => '¿Hacer de las rutas de hoy las rutas habituales del :day? Las tiendas que no están en la ruta de hoy conservan su repartidor habitual del :day.',
        'save_weekday_done' => 'Se guardaron :count paradas como la ruta habitual del :day. Se conservaron :kept tiendas.',
        'someone' => 'alguien',
    ];
    if ($fallback !== '' && function_exists('bakery_locale') && bakery_locale() === 'es' && isset($spanish[$key])) {
        $fallback = $spanish[$key];
    }
    return bakery_route_load_text('driver_assignment.ui.' . $key, $params, $fallback);
}

function da_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/** Minutes from midnight as a clock in the active language: 6:40 AM, 6:40 a. m. */
function da_clock(int $minutes): string
{
    $mins = (($minutes % 1440) + 1440) % 1440;
    $hour = intdiv($mins, 60);
    $hour12 = $hour % 12 === 0 ? 12 : $hour % 12;
    return $hour12 . ':' . str_pad((string)($mins % 60), 2, '0', STR_PAD_LEFT) . ' ' . bakery_locale_meridiem($hour);
}

function da_stops_label(int $count): string
{
    return $count === 1
        ? da_t('stops_one', [], '1 stop')
        : da_t('stops_many', ['count' => $count], ':count stops');
}

// Selected date (default tomorrow)
$selectedDate = (string)($_GET['date'] ?? date('Y-m-d', strtotime('+1 day')));
try {
    $selectedDate = bakery_driver_validate_delivery_date($selectedDate);
} catch (RuntimeException $e) {
    $selectedDate = date('Y-m-d', strtotime('+1 day'));
}
$todayDate = date('Y-m-d');
$tomorrowDate = date('Y-m-d', strtotime('+1 day'));
$returnTarget = bakery_ops_return_resolve($_GET['return'] ?? null, $selectedDate);
$filterUnassigned = (string)($_GET['filter'] ?? '') === 'unassigned';
$attentionFailed = (string)($_GET['attention'] ?? '') === 'failed' || (string)($_GET['filter'] ?? '') === 'failed';
$attentionLabel = '';
if ($filterUnassigned) {
    $attentionLabel = bakery_t('ops.attention.unassigned');
} elseif ($attentionFailed) {
    $attentionLabel = bakery_t('ops.attention.failed');
}
$pageReturnKey = $returnTarget['key'] ?? null;
$selectedDateObject = new DateTimeImmutable($selectedDate);
$dayOfWeek = (int)$selectedDateObject->format('N'); // 1=Monday, 7=Sunday
$dayNamesLong = bakery_day_names(false);
$dayName = (string)($dayNamesLong[$dayOfWeek] ?? date('l', strtotime($selectedDate)));
if (bakery_locale() === 'es') {
    // Spanish weekdays are lowercase inside a sentence: "la ruta habitual del martes".
    $dayName = function_exists('mb_strtolower') ? mb_strtolower($dayName, 'UTF-8') : strtolower($dayName);
}
$selectedDateLabel = bakery_localized_date_label($selectedDateObject, true, true);
if (bakery_locale() !== 'es') {
    $selectedDateLabel = $dayName . ', ' . bakery_localized_date_label($selectedDateObject, true);
}
$pageLoadError = null;
$drivers = [];
$dailyOrders = [];
$standingRoutes = [];
$ordersByDriver = [];
$unassignedOrders = [];
$standingCustomerIds = [];
$standingDriverByCustomer = [];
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
$routeLoadSettings = [];
$routeLoadByDriver = [];
$routeLoadStops = [];
$etaByOrder = [];
$panCarryLabels = [];
$routeLoadStores = [];
$weekStrip = [];
$boardJson = (string)($_GET['board'] ?? '') === 'json';
$canSeeLoad = bakery_route_load_viewer_may_see_warning(bakery_current_user());
$stopLimitPattern = bakery_route_load_text(
    'route_load.stop_limit',
    ['name' => '__NAME__', 'stops' => '__STOPS__', 'limit' => '__LIMIT__'],
    '__NAME__: __STOPS__ stops, limit __LIMIT__'
);
$routedZeroCount = 0;
$routedZeroHref = '';
$driverColors = [
    '#1f6fb2', '#0b7a43', '#b42318', '#c2620a', '#6b3fa0',
    '#0f7c7a', '#8a6d00', '#b3266e', '#55606b', '#2b7a99',
];

if (!$boardJson) {
    require_once 'includes/header.php';
    require_once 'includes/nav.php';
    ?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/driver_assignment.css'); ?>">
    <?php
}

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
    $archivedDriverIds = [];
    foreach (bakery_get_drivers($db, true) as $driverRow) {
        if ((int)($driverRow['archived'] ?? 0) === 1) {
            $archivedDriverIds[(int)$driverRow['id']] = (string)$driverRow['name'];
        }
    }

    foreach ($dailyOrders as $order) {
        $assignedDriverId = (int)($order['assigned_driver_id'] ?? 0);
        if (isset($unassignedOrderIds[(int)$order['id']]) || ($assignedDriverId > 0 && isset($archivedDriverIds[$assignedDriverId]))) {
            $order['dated_driver_archived'] = $assignedDriverId > 0 && isset($archivedDriverIds[$assignedDriverId]) ? 1 : 0;
            $order['dated_driver_name'] = $archivedDriverIds[$assignedDriverId] ?? (string)($order['assigned_driver_name'] ?? '');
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
        $standingDriverByCustomer[(int)$route['customer_id']] = (int)$route['driver_id'];
        $driverId = $route['driver_id'];
        if (!isset($standingRoutesByDriver[$driverId])) {
            $standingRoutesByDriver[$driverId] = [];
        }
        $standingRoutesByDriver[$driverId][] = $route;
    }

    // Usual driver for every weekday, for each order that is not on a route.
    if (!empty($unassignedOrders)) {
        $unroutedCustomerIds = array_values(array_unique(array_map(
            static fn($order) => (int)$order['customer_id'],
            $unassignedOrders
        )));
        $placeholders = implode(',', array_fill(0, count($unroutedCustomerIds), '?'));
        $stmt = $db->prepare("
            SELECT sr.customer_id, sr.day_of_week, sr.driver_id, d.name AS driver_name
            FROM standing_routes sr
            LEFT JOIN drivers d ON d.id = sr.driver_id
            WHERE sr.customer_id IN ($placeholders)
        ");
        $stmt->execute($unroutedCustomerIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $routeRow) {
            $customerId = (int)$routeRow['customer_id'];
            $routeDay = bakery_normalize_standing_day((int)$routeRow['day_of_week']);
            $routeDriverId = (int)$routeRow['driver_id'];
            $driverInfo = $driversById[$routeDriverId] ?? null;
            $weeklyStandingRoutesByCustomer[$customerId][$routeDay] = [
                'driver_id' => $routeDriverId,
                'driver_name' => $routeRow['driver_name'] ?: '',
                'driver_color' => $driverInfo['color'] ?? '#55606b',
            ];
        }
    }

    foreach (bakery_route_missing_standing_by_driver($db, $selectedDate) as $restoreGroup) {
        $routeRestoreByDriver[(int)$restoreGroup['driver_id']] = $restoreGroup;
    }

    foreach ($dailyOrders as $order) {
        if (!empty($order['assigned_driver_id'])) {
            $assignedCustomerIdsToday[(int)$order['customer_id']] = (int)$order['assigned_driver_id'];
        }
        $routeLoadStores[(int)$order['customer_id']] = [
            'id' => (int)$order['customer_id'],
            'name' => (string)$order['customer_name'],
        ];
    }

    if (!$boardJson) {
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
    }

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
    $routeLoadSettings = bakery_route_load_settings($db);
    $routeMaxStops = (int)$routeLoadSettings['max_stops'];

    // One time estimate for the whole page: the route-load projection.
    // Arrival at a stop = start + every drive up to it + every earlier stop's service.
    $routeLoadReport = bakery_route_load_report($db, $selectedDate);
    foreach ($routeLoadReport['drivers'] as $routeLoadDriver) {
        $routeLoadByDriver[(int)$routeLoadDriver['driver_id']] = $routeLoadDriver;
        $clock = bakery_route_load_clock_minutes((string)($routeLoadDriver['start'] ?? $routeLoadSettings['route_start']));
        $previousCustomer = 0;
        foreach ($routeLoadDriver['stops'] as $routeLoadStop) {
            $routeLoadStop['prev_customer'] = $previousCustomer;
            $previousCustomer = (int)$routeLoadStop['customer_id'];
            $clock += max(0, (int)$routeLoadStop['drive']);
            $etaByOrder[(int)$routeLoadStop['daily_order_id']] = $clock;
            $clock += max(0, (int)$routeLoadStop['service']);
            $routeLoadStops[(int)$routeLoadStop['daily_order_id']] = $routeLoadStop;
        }
    }
    $panCarryLabels = bakery_pan_carry_labels_for_date($db, $selectedDate);

    // Week strip: stops on a route for each day of the selected week.
    $weekStart = $selectedDateObject->modify('-' . ($dayOfWeek - 1) . ' days');
    $weekEnd = $weekStart->modify('+6 days');
    $weekCounts = [];
    $stmt = $db->prepare(
        "SELECT delivery_date, COUNT(*) AS stops
         FROM daily_order_assignments
         WHERE delivery_date BETWEEN ? AND ? AND COALESCE(delivery_status, 'pending') <> 'cancelled'
         GROUP BY delivery_date"
    );
    $stmt->execute([$weekStart->format('Y-m-d'), $weekEnd->format('Y-m-d')]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $weekCounts[substr((string)$row['delivery_date'], 0, 10)] = (int)$row['stops'];
    }
    for ($i = 0; $i < 7; $i++) {
        $day = $weekStart->modify('+' . $i . ' days');
        $iso = $day->format('Y-m-d');
        $weekStrip[] = [
            'date' => $iso,
            'label' => (string)($weekDayLabels[(int)$day->format('N')] ?? $day->format('D')),
            'day' => $day->format('j'),
            'stops' => $weekCounts[$iso] ?? 0,
            'today' => $iso === $todayDate,
            'selected' => $iso === $selectedDate,
        ];
    }
} catch (Throwable $e) {
    $pageLoadError = bakery_error_message_for_user($e);
    error_log('driver_assignment.php load failed: ' . $e->getMessage());
}

$stopsByDriver = [];
foreach ($ordersByDriver as $driverId => $bundle) {
    $stopsByDriver[(int)$driverId] = $bundle['orders'] ?? [];
}
$unroutedBoard = ['rows' => [], 'hidden_zero' => 0];
$giveawayByDriver = [];
$stopLimitWarnings = [];
if (!$pageLoadError) {
    try {
        $unroutedBoard = bakery_driver_assignment_unrouted_board($db, $selectedDate, $unassignedOrders, $stopsByDriver);
        $giveawayByDriver = bakery_driver_assignment_giveaway_advice($db, $selectedDate, $stopsByDriver);
        $stopLimitWarnings = bakery_route_date_stop_limit_warnings($db, $selectedDate);
    } catch (Throwable $boardError) {
        error_log('driver_assignment morning board: ' . $boardError->getMessage());
    }
}
$visibleUnassignedCount = count($unroutedBoard['rows']);
$hiddenZeroCount = (int)$unroutedBoard['hidden_zero'];

$dateHref = static function (string $date): string {
    return '?' . http_build_query(bakery_ops_workflow_query(['date' => $date]));
};
$appUseNote = static function (int $driverId) use ($driverAppUse): array {
    $activity = $driverAppUse[$driverId] ?? ['label' => '', 'stale' => true];
    $label = trim((string)($activity['label'] ?? ''));
    if ($label === '') {
        return ['text' => da_t('app_never', [], 'Has never opened the driver app'), 'stale' => true];
    }
    $stamp = strtotime((string)($activity['last_used_at'] ?? ''));
    $short = $stamp ? bakery_localized_date_label((new DateTimeImmutable())->setTimestamp($stamp), false) : $label;
    return [
        'text' => !empty($activity['stale'])
            ? da_t('app_stale', ['date' => $short], 'Last opened the driver app :date')
            : da_t('app_recent', ['date' => $short], 'Opened the driver app :date'),
        'stale' => !empty($activity['stale']),
    ];
};
$statusLabels = [
    'delivered' => da_t('status_delivered', [], 'Delivered'),
    'in_transit' => da_t('status_in_transit', [], 'On the way'),
    'failed' => da_t('status_failed', [], 'Not delivered'),
];
$editOrderHref = static function (int $orderId) use ($selectedDate): string {
    return 'daily_orders.php?date=' . urlencode($selectedDate) . '&view=edit&review=all#order-' . $orderId;
};
$finishAfterMinutes = bakery_route_load_clock_minutes((string)($routeLoadSettings['finish_after'] ?? '17:00:00'));

// Drivers with stops (or usual stops today) get a full route card. The rest are drop targets.
$activeDrivers = [];
$idleDrivers = [];
foreach ($drivers as $driver) {
    $id = (int)$driver['id'];
    if (!empty($ordersByDriver[$id]['orders']) || !empty($standingRoutesByDriver[$id]) || isset($routeRestoreByDriver[$id])) {
        $activeDrivers[] = $driver;
    } else {
        $idleDrivers[] = $driver;
    }
}
$routedCount = 0;
foreach ($ordersByDriver as $bundle) {
    $routedCount += count($bundle['orders']);
}

// Everything the script needs, in one JSON block (also re-read after a quiet refresh).
$driverPicker = [];
foreach ($drivers as $driver) {
    $id = (int)$driver['id'];
    $note = $appUseNote($id);
    $driverPicker[] = [
        'id' => $id,
        'name' => (string)$driver['name'],
        'color' => $driversById[$id]['color'] ?? '#55606b',
        'app' => $note['stale'] ? $note['text'] : '',
        'finish' => isset($routeLoadByDriver[$id]) ? da_clock((int)$routeLoadByDriver[$id]['finish_minutes']) : '',
    ];
}
$daText = [];
foreach ([
    'move_heading' => 'Move :store to',
    'move_many_heading' => 'Move :count stops to',
    'assign_heading' => 'Put :store on',
    'assign_many_heading' => 'Put :count stops on',
    'this_route' => 'this route',
    'stops_one' => '1 stop',
    'stops_many' => ':count stops',
    'no_stops' => 'No stops yet',
    'finish' => 'done ~:time',
    'moved_one' => 'Moved :store to :driver',
    'moved_many' => 'Moved :count stops to :driver',
    'split_title' => ':driver is out: who takes the stops?',
    'split_title_some' => 'Spread :count of :driver\'s stops',
    'split_loading' => 'Working out the best split…',
    'split_who' => 'Drivers who take the stops',
    'split_col_driver' => 'Driver',
    'split_col_stops' => 'Stops',
    'split_col_pieces' => 'Pieces',
    'split_col_done' => 'Done about',
    'split_added_stop' => ':store (:pieces) as stop :position',
    'split_over' => ':driver would be over the :limit-stop limit.',
    'split_summary' => ':count stops and :pieces pieces change vans.',
    'split_no_standing' => 'Only this day changes. Usual routes stay as they are.',
    'split_no_demand' => 'What the bakery makes does not change.',
    'split_kept' => 'Staying put: :stores (delivered or skipped).',
    'split_estimate' => 'Times are estimates from past visits and straight-line distance.',
    'split_how' => 'Each stop goes where it adds the least driving, keeping loads even and under :limit stops.',
    'split_apply' => 'Move :count stops',
    'split_apply_one' => 'Move 1 stop',
    'split_done' => ':count stops moved.',
    'split_one_driver' => 'Pick stops from one driver to spread them.',
    'assigned_one' => 'Put :store on :driver\'s route',
    'assigned_many' => 'Put :count stops on :driver\'s route',
    'order_saved' => 'New stop order saved for :driver',
    'unassigned' => 'Took :store off the route',
    'undo' => 'Undo',
    'undone' => 'Undone',
    'working' => 'Saving…',
    'failed' => 'Could not save: :error',
    'refresh_failed' => 'Saved. Reload the page to see the latest times.',
    'none_movable' => 'There are no stops here that can move.',
    'selected' => ':count selected',
    'search_count' => ':count found',
    'search_none' => 'No store matches',
    'locked_skip' => 'Delivered and on-the-way stops stay where they are.',
    'save_weekday_confirm' => 'Make today\'s routes the usual :day routes? Stores that are not on today\'s route keep their usual :day driver.',
    'close' => 'Close',
    'remove' => 'Remove',
    'edit_stop_number' => 'Stop number',
    'edit_time' => 'Planned time',
    'edit_add' => 'Add an order that is not on a route…',
    'signed_out' => 'You were signed out. Reload the page and sign in again.',
] as $key => $fallback) {
    $daText[$key] = da_t($key, [], $fallback);
}
$daConfig = [
    'selectedDate' => $selectedDate,
    'prevDate' => $selectedDateObject->modify('-1 day')->format('Y-m-d'),
    'nextDate' => $selectedDateObject->modify('+1 day')->format('Y-m-d'),
    'todayDate' => $todayDate,
    'apiKey' => GOOGLE_MAPS_API_KEY,
    'dailyOrders' => $dailyOrders,
    'ordersByDriver' => $ordersByDriver,
    'driversById' => $driversById,
    'drivers' => $driverPicker,
    'dayOfWeek' => $dayOfWeek,
    'dayName' => $dayName,
    'activeCustomers' => $activeCustomers,
    'productsForStanding' => $productsForStanding,
    'assignedCustomerIdsToday' => $assignedCustomerIdsToday,
    'routeStart' => bakery_route_load_clock_minutes((string)($routeLoadSettings['route_start'] ?? '06:40:00')),
    'speedMph' => (float)($routeLoadSettings['drive_speed_mph'] ?? 0),
    'defaultDrive' => (int)($routeLoadSettings['default_drive_minutes'] ?? 10),
    'meridiem' => [bakery_locale_meridiem(9), bakery_locale_meridiem(15)],
    'buildConfirm' => bakery_t('driver_assignment.build_confirm'),
    'unassignConfirm' => bakery_t('driver_assignment.unassign_confirm'),
    'emptyOrderWarning' => bakery_t('driver_assignment.empty_order_warning', ['customer' => '']),
    'maxStops' => $routeMaxStops,
    'stopLimitPattern' => $stopLimitPattern,
    'suggestHeading' => bakery_route_load_text('driver_assignment.suggest_heading', [], 'Suggested stop order'),
    'suggestHelp' => bakery_route_load_text('driver_assignment.suggest_help', [], 'Stops that must be delivered by a time come first, earliest first. The other stops stay in today\'s order. Drag a stop if you want a different order, then save.'),
    'suggestNoTime' => bakery_route_load_text('driver_assignment.suggest_no_time', [], 'No deliver-by time'),
    'suggestBy' => bakery_route_load_text('driver_assignment.suggest_by', ['time' => '__TIME__'], 'Deliver by __TIME__'),
    'text' => $daText,
];

/**
 * One stop row on a driver's route.
 */
$renderStop = static function (array $order, int $driverId, int $position) use (
    $selectedDate, $pageExceptions, $pageReturnKey, $panCarryLabels, $routeLoadStops, $etaByOrder,
    $canSeeLoad, $statusLabels, $editOrderHref
): string {
    $orderId = (int)$order['id'];
    $status = (string)($order['delivery_status'] ?? 'pending');
    // Skipped stops stay with their driver too: un-skipping is its own action.
    $isLocked = in_array($status, ['delivered', 'in_transit', 'cancelled'], true);
    $isFailed = $status === 'failed';
    $loadStop = $routeLoadStops[$orderId] ?? null;
    $search = strtolower(trim((string)$order['customer_name'] . ' ' . (string)$order['address']));
    $classes = 'da-stop' . ($isLocked ? ' is-locked' : '') . ($isFailed ? ' is-failed ops-attention-row' : '');
    ob_start();
    ?>
    <li class="<?= $classes ?>"
        id="order-<?= $orderId ?>"
        data-order-id="<?= $orderId ?>"
        data-customer-id="<?= (int)$order['customer_id'] ?>"
        data-name="<?= da_h((string)$order['customer_name']) ?>"
        data-search="<?= da_h($search) ?>"
        data-lat="<?= da_h((string)($order['latitude'] ?? '')) ?>"
        data-lng="<?= da_h((string)($order['longitude'] ?? '')) ?>"
        data-service="<?= is_array($loadStop) ? (int)$loadStop['service'] : (int)$order['delivery_time'] ?>"
        data-drive="<?= is_array($loadStop) ? (int)$loadStop['drive'] : 0 ?>"
        data-prev="<?= is_array($loadStop) ? (int)$loadStop['prev_customer'] : 0 ?>"
        data-scheduled="<?= da_h((string)($order['scheduled_delivery_time'] ?? '')) ?>"
        data-status="<?= da_h($status) ?>"
        draggable="<?= $isLocked ? 'false' : 'true' ?>">
        <?php if (!$isLocked): ?>
            <label class="da-check" title="<?= da_h(da_t('select_stop', [], 'Select this stop')) ?>">
                <input type="checkbox" class="da-stop-check" value="<?= $orderId ?>" aria-label="<?= da_h(da_t('select_named', ['store' => (string)$order['customer_name']], 'Select :store')) ?>">
            </label>
            <span class="da-grip" aria-hidden="true" title="<?= da_h(da_t('drag_hint', [], 'Drag to reorder or onto another driver')) ?>"></span>
        <?php else: ?>
            <span class="da-check da-lock" title="<?= da_h(da_t('locked_help', [], 'Delivered and on-the-way stops stay on their route')) ?>" aria-hidden="true">&#128274;</span>
            <span></span>
        <?php endif; ?>
        <span class="da-stop-num"><?= $position ?></span>
        <div class="da-stop-main">
            <div class="da-stop-name customer-name">
                <?= bakery_customer_record_link_html((int)$order['customer_id'], $order['customer_name'], $selectedDate) ?>
                <?php if ($isLocked || $isFailed): ?>
                    <span class="da-badge da-badge-<?= da_h($status) ?>"><?= da_h($statusLabels[$status] ?? $status) ?></span>
                <?php endif; ?>
                <?php
                $orderFlags = [];
                if ($isFailed) {
                    $orderFlags['failed_delivery'] = true;
                }
                echo bakery_ops_render_row_chips($pageExceptions, [
                    'customer_id' => (int)$order['customer_id'],
                    'daily_order_id' => $orderId,
                    'driver_id' => $driverId,
                    'flags' => $orderFlags,
                ], ['date' => $selectedDate, 'return' => (string)$pageReturnKey, 'daily_order_id' => $orderId]);
                $carryRow = $panCarryLabels[(int)$order['customer_id']] ?? null;
                if (is_array($carryRow)) {
                    echo bakery_pan_carry_stop_badge_html([
                        'carry_label' => (string)($carryRow['label'] ?? ''),
                        'carry_id' => (int)($carryRow['id'] ?? 0),
                    ], $selectedDate, bakery_current_user());
                }
                ?>
            </div>
            <div class="da-stop-meta">
                <span class="da-stop-address"><?= da_h((string)$order['address']) ?></span>
                <?php if (!empty($order['deliver_by'])): ?>
                    <span class="da-chip da-chip-deadline"><?= da_h(da_t('deliver_by', ['time' => da_clock(bakery_route_load_clock_minutes((string)$order['deliver_by']))], 'by :time')) ?></span>
                <?php endif; ?>
                <?php if (is_array($loadStop) && $canSeeLoad): ?>
                    <span class="da-stop-load" title="<?= da_h(bakery_route_load_estimate_label((int)$loadStop['service'], (string)$loadStop['service_source'], (int)$loadStop['service_samples'])) ?>">
                        <?= da_h(da_t('service', ['min' => (int)$loadStop['service']], ':min min there')) ?>
                    </span>
                    <?php if ((string)$loadStop['drive_source'] !== 'first'): ?>
                        <span class="da-stop-load" title="<?= da_h(bakery_route_load_estimate_label((int)$loadStop['drive'], (string)$loadStop['drive_source'], (int)$loadStop['drive_samples'])) ?>">
                            <?= da_h(da_t('drive', ['min' => (int)$loadStop['drive']], ':min min drive')) ?>
                        </span>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <div class="da-stop-time" title="<?= da_h(da_t('eta_title', [], 'Estimated arrival')) ?>">
            <?php if (isset($etaByOrder[$orderId])): ?>
                <span class="delivery-time">~<?= da_h(da_clock($etaByOrder[$orderId])) ?></span>
            <?php endif; ?>
            <span class="da-stop-amount">$<?= number_format((float)$order['total_amount'], 2) ?></span>
        </div>
        <div class="da-stop-actions">
            <?php if ($isLocked): ?>
                <span class="da-locked-note route-stop-lock-note"><?= da_h(da_t('locked', [], 'Locked')) ?></span>
            <?php else: ?>
                <button type="button" class="da-btn da-btn-move" data-da-move="<?= $orderId ?>" aria-haspopup="menu"
                        aria-label="<?= da_h(da_t('move_aria', ['store' => (string)$order['customer_name']], 'Move :store to another driver')) ?>">
                    <?= da_h(da_t('move', [], 'Move')) ?> <span aria-hidden="true">&#9662;</span>
                </button>
                <details class="da-menu">
                    <summary class="da-btn da-btn-icon" aria-label="<?= da_h(da_t('more_for', ['name' => (string)$order['customer_name']], 'More for :name')) ?>">&#8943;</summary>
                    <div class="da-menu-panel" role="menu">
                        <a role="menuitem" href="<?= da_h($editOrderHref($orderId)) ?>"><?= da_h(bakery_t('driver_assignment.edit_dated_order')) ?></a>
                        <button type="button" role="menuitem" class="da-danger" data-da-unassign="<?= $orderId ?>"><?= da_h(bakery_t('driver_assignment.unassign_stop')) ?></button>
                    </div>
                </details>
            <?php endif; ?>
        </div>
    </li>
    <?php
    return (string)ob_get_clean();
};
?>

<?php if ($boardJson) { ob_start(); } ?>
<!-- BUILD: driver-assignment-board-20261220 -->

<?php if ($pageLoadError): ?>
<?php if ($boardJson): ?>
<?php
if (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/json');
echo json_encode(['success' => false, 'error' => $pageLoadError]);
exit;
?>
<?php endif; ?>
<div class="container" style="padding:1.5rem;">
    <?php echo bakery_ops_render_flash(bakery_ops_read_flash()); ?>
  <div class="alert alert-danger" style="background:#f8d8d5;color:#6e221b;padding:1rem;border-radius:6px;">
    <strong>Driver assignment failed to load:</strong>
    <?php echo htmlspecialchars($pageLoadError); ?>
  </div>
</div>
<?php require_once 'includes/footer.php'; exit; endif; ?>

<div class="container da-page<?php echo $filterUnassigned ? ' da-filter-unassigned' : ''; ?><?php echo $attentionFailed ? ' da-filter-failed' : ''; ?>" id="da-page">
    <?php echo bakery_ops_render_return_banner($returnTarget, $attentionLabel); ?>
    <?php echo bakery_ops_render_flash(bakery_ops_read_flash()); ?>

    <header class="da-top">
        <div class="da-title-row">
            <div class="da-title">
                <h1><?= da_h(bakery_t('page.driver_assignment')) ?></h1>
                <p class="da-date-label" id="da-date-label"><?= da_h($selectedDateLabel) ?></p>
            </div>
            <div class="da-top-actions">
                <button type="button" class="da-btn da-btn-primary" data-da-build title="<?= da_h(bakery_t('driver_assignment.build_confirm')) ?>">
                    <?= da_h(da_t('build', [], 'Build route plan')) ?>
                </button>
                <?php if (!empty($ordersByDriver)): ?>
                    <button type="button" class="da-btn" data-da-save-weekday>
                        <?= da_h(da_t('save_weekday', ['day' => $dayName], 'Save as the usual :day route')) ?>
                    </button>
                <?php endif; ?>
                <details class="da-menu da-menu-right">
                    <summary class="da-btn"><?= da_h(da_t('more', [], 'More')) ?> <span aria-hidden="true">&#9662;</span></summary>
                    <div class="da-menu-panel da-menu-wide" role="menu">
                        <div class="da-menu-item-form">
                            <?php echo bakery_build_from_standing_button($selectedDate, 'da-menu-button'); ?>
                            <small><?= da_h(da_t('build_from_standing_hint', [], 'Adds missing orders and stops. Keeps what is already there.')) ?></small>
                        </div>
                        <a role="menuitem" href="daily_orders.php?date=<?= urlencode($selectedDate) ?>"><?= da_h(da_t('open_daily_orders', [], 'Open Daily Orders for this day')) ?></a>
                        <a role="menuitem" href="#da-tools"><?= da_h(da_t('route_settings', [], 'Route time settings')) ?></a>
                    </div>
                </details>
            </div>
        </div>

        <nav class="da-datebar" aria-label="<?= da_h(da_t('date_nav', [], 'Choose a day')) ?>">
            <a class="da-btn da-btn-icon da-day-step" href="<?= da_h($dateHref($daConfig['prevDate'])) ?>" data-da-day="prev"
               aria-label="<?= da_h(da_t('prev_day', [], 'Previous day')) ?>" title="<?= da_h(da_t('prev_day', [], 'Previous day')) ?> (&larr;)">&lsaquo;</a>
            <ol class="da-week">
                <?php foreach ($weekStrip as $weekDay): ?>
                    <li>
                        <a class="da-week-day<?= $weekDay['selected'] ? ' is-selected' : '' ?><?= $weekDay['today'] ? ' is-today' : '' ?>"
                           href="<?= da_h($dateHref($weekDay['date'])) ?>"
                           <?= $weekDay['selected'] ? 'aria-current="date"' : '' ?>>
                            <span class="da-week-name"><?= da_h($weekDay['label']) ?></span>
                            <span class="da-week-num"><?= da_h($weekDay['day']) ?></span>
                            <?php if ($weekDay['stops'] > 0):
                                // F99: count and word apart, so a narrow phone can show only the count.
                                $weekStopsCount = (int)$weekDay['stops'];
                                $weekStopsLabel = da_stops_label($weekStopsCount);
                                $weekStopsWord = trim((string)preg_replace('/^\s*' . $weekStopsCount . '\s*/u', '', $weekStopsLabel));
                                if ($weekStopsWord === $weekStopsLabel) {
                                    $weekStopsWord = '';
                                }
                            ?>
                            <span class="da-week-stops" aria-label="<?= da_h($weekStopsLabel) ?>" title="<?= da_h($weekStopsLabel) ?>"><span class="da-week-stops-num"><?= $weekStopsWord !== '' ? $weekStopsCount : da_h($weekStopsLabel) ?></span><?php if ($weekStopsWord !== ''): ?><span class="da-week-stops-word"> <?= da_h($weekStopsWord) ?></span><?php endif; ?></span>
                            <?php else: ?>
                            <span class="da-week-stops">&mdash;</span>
                            <?php endif; ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ol>
            <a class="da-btn da-btn-icon da-day-step" href="<?= da_h($dateHref($daConfig['nextDate'])) ?>" data-da-day="next"
               aria-label="<?= da_h(da_t('next_day', [], 'Next day')) ?>" title="<?= da_h(da_t('next_day', [], 'Next day')) ?> (&rarr;)">&rsaquo;</a>
            <div class="da-date-jump">
                <a class="da-btn da-btn-small<?= $selectedDate === $todayDate ? ' is-active' : '' ?>" href="<?= da_h($dateHref($todayDate)) ?>"><?= da_h(bakery_t('common.today')) ?></a>
                <a class="da-btn da-btn-small<?= $selectedDate === $tomorrowDate ? ' is-active' : '' ?>" href="<?= da_h($dateHref($tomorrowDate)) ?>"><?= da_h(bakery_t('common.tomorrow')) ?></a>
                <label class="da-date-picker">
                    <span class="da-sr"><?= da_h(da_t('pick_date', [], 'Pick a date')) ?></span>
                    <input type="date" id="da-date-input" value="<?= da_h($selectedDate) ?>" aria-label="<?= da_h(da_t('pick_date', [], 'Pick a date')) ?>">
                </label>
            </div>
        </nav>
    </header>

    <div id="da-board-root">
    <?php if ($routedZeroCount > 0 && $routedZeroHref !== ''): ?>
        <div class="ops-alert ops-alert-danger da-alert" role="alert">
            <?php echo htmlspecialchars(bakery_t('driver_assignment.routed_zero_count', ['count' => $routedZeroCount])); ?>
            <a href="<?php echo htmlspecialchars($routedZeroHref); ?>"><?php bakery_te('driver_assignment.routed_zero_link'); ?></a>
        </div>
    <?php endif; ?>
    <?php $routeLoadNotice = (string)($_GET['route_load'] ?? ''); ?>
    <?php if ($routeLoadNotice === 'saved'): ?>
        <div class="ops-alert ops-alert-success da-alert" role="status"><?= htmlspecialchars(bakery_t('route_load.saved')) ?></div>
    <?php elseif ($routeLoadNotice === 'error'): ?>
        <div class="ops-alert ops-alert-danger da-alert" role="alert"><?= htmlspecialchars((string)($_GET['msg'] ?? '')) ?></div>
    <?php endif; ?>

    <?php if (empty($drivers)): ?>
        <div class="da-empty">
            <h3><?= da_h(da_t('no_drivers', [], 'No drivers yet')) ?></h3>
            <p><?= da_h(da_t('no_drivers_help', [], 'Add drivers before assigning routes.')) ?></p>
        </div>
    <?php else: ?>

        <section class="da-summary" aria-label="<?= da_h(da_t('summary', [], 'Day at a glance')) ?>">
            <div class="da-summary-totals">
                <span class="da-total"><strong><?= count($dailyOrders) ?></strong> <?= da_h(da_t('sum_orders', [], 'orders')) ?></span>
                <span class="da-total"><strong><?= $routedCount ?></strong> <?= da_h(da_t('sum_routed', [], 'on a route')) ?></span>
                <?php if ($visibleUnassignedCount > 0): ?>
                    <a class="da-total da-total-warn" href="#unassigned-orders"><span><strong><?= $visibleUnassignedCount ?></strong> <?= da_h(da_t('sum_unrouted', [], 'not on a route')) ?></span></a>
                <?php endif; ?>
                <span class="da-total da-total-muted" title="<?= da_h(da_t('sum_standing_help', ['day' => $dayName], 'Stops on the usual :day routes')) ?>">
                    <strong><?= count($standingRoutes) ?></strong> <?= da_h(da_t('sum_standing', ['day' => $dayName], 'usual :day stops')) ?>
                </span>
            </div>
            <?php if ($stopLimitWarnings !== []): ?>
                <ul class="da-limit-warnings">
                    <?php foreach ($stopLimitWarnings as $warningLine): ?>
                        <li><?= da_h($warningLine) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (!empty($activeDrivers)): ?>
                <ul class="da-cards">
                    <?php foreach ($activeDrivers as $driver): ?>
                        <?php
                        $id = (int)$driver['id'];
                        $stopCount = count($ordersByDriver[$id]['orders'] ?? []);
                        $load = $routeLoadByDriver[$id] ?? null;
                        $overStops = $routeMaxStops > 0 && $stopCount > $routeMaxStops;
                        $limitWarning = $overStops ? bakery_route_stop_limit_line((string)$driver['name'], $stopCount, $routeMaxStops) : null;
                        $overTime = is_array($load) && !empty($load['over_time']);
                        $missing = isset($routeRestoreByDriver[$id]) ? count($routeRestoreByDriver[$id]['stops']) : 0;
                        $fill = $routeMaxStops > 0 ? min(100, (int)round($stopCount / $routeMaxStops * 100)) : 0;
                        ?>
                        <li>
                            <a class="da-card<?= ($overStops || $overTime) ? ' is-warn' : '' ?>" href="#driver-<?= $id ?>" data-da-card="<?= $id ?>"
                               style="--da-driver: <?= da_h($driversById[$id]['color'] ?? '#55606b') ?>">
                                <span class="da-card-name"><?= da_h((string)$driver['name']) ?></span>
                                <span class="da-card-stops"><span data-da-count="<?= $id ?>"><?= $stopCount ?></span><?php if ($routeMaxStops > 0): ?><span class="da-card-limit">/<?= $routeMaxStops ?></span><?php endif; ?></span>
                                <span class="da-meter" aria-hidden="true"><span style="width: <?= $fill ?>%"></span></span>
                                <?php if (is_array($load) && $canSeeLoad): ?>
                                    <span class="da-card-finish<?= $overTime ? ' is-late' : '' ?>"><?= da_h(da_t('finish', ['time' => da_clock((int)$load['finish_minutes'])], 'done ~:time')) ?></span>
                                <?php elseif ($stopCount === 0): ?>
                                    <span class="da-card-finish"><?= da_h(da_t('no_stops', [], 'No stops yet')) ?></span>
                                <?php endif; ?>
                                <?php if ($missing > 0): ?>
                                    <span class="da-card-flag"><?= da_h($missing === 1 ? da_t('missing_one', [], '1 usual stop missing') : da_t('missing_short', ['count' => $missing], ':count usual stops missing')) ?></span>
                                <?php elseif ($overStops): ?>
                                    <span class="da-card-flag"><?= da_h($limitWarning ?: da_t('over_limit', ['limit' => $routeMaxStops], 'Over the :limit-stop limit')) ?></span>
                                    <?php
                                    $giveaways = $giveawayByDriver[$id] ?? [];
                                    if ($giveaways !== []) {
                                        $names = [];
                                        foreach ($giveaways as $giveaway) {
                                            $names[] = (string)$giveaway['customer_name'];
                                        }
                                        echo '<span class="da-card-giveaway">' . da_h(da_t('giveaway', ['stores' => implode(', ', $names)], 'Cheapest to give away: :stores')) . '</span>';
                                    }
                                    ?>
                                <?php elseif ($overTime): ?>
                                    <span class="da-card-flag"><?= da_h(da_t('over_time', ['time' => da_clock($finishAfterMinutes)], 'Finishes after :time')) ?></span>
                                <?php elseif ($routeMaxStops > 0 && count($standingRoutesByDriver[$id] ?? []) > $routeMaxStops): ?>
                                    <span class="da-card-flag"><?= da_h(da_t('usual_over_limit', ['limit' => $routeMaxStops, 'day' => $dayName], 'Usual :day route is over the :limit-stop limit')) ?></span>
                                <?php endif; ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php
            if ($canSeeLoad) {
                echo bakery_pan_carry_board_html($db, $selectedDate, bakery_current_user());
            }
            ?>
        </section>

        <?php if (empty($dailyOrders) && empty($standingRoutes)): ?>
            <div class="da-empty da-empty-compact">
                <p><?= da_h(da_t('empty_day', ['day' => $dayName], 'Nothing is planned for this :day yet. Use Add stop on a driver, or set up the usual routes first.')) ?></p>
            </div>
        <?php elseif (empty($dailyOrders)): ?>
            <div class="da-empty da-empty-compact">
                <p><?= da_h(da_t('not_built', ['count' => count($standingRoutes), 'day' => $dayName], 'The usual :day routes have :count stops. Build the route plan to put them on this date.')) ?></p>
                <button type="button" class="da-btn da-btn-primary" data-da-build><?= da_h(da_t('build', [], 'Build route plan')) ?></button>
            </div>
        <?php endif; ?>

        <div class="da-toolbar">
            <label class="da-search">
                <span class="da-sr"><?= da_h(da_t('search_label', [], 'Find a store')) ?></span>
                <input type="search" id="da-search" placeholder="<?= da_h(da_t('search', [], 'Find a store')) ?>  ( / )" autocomplete="off">
                <span class="da-search-count" id="da-search-count" aria-live="polite"></span>
            </label>
            <button type="button" class="da-btn da-btn-small" data-da-collapse="all"><?= da_h(da_t('collapse_all', [], 'Collapse all')) ?></button>
            <button type="button" class="da-btn da-btn-small" data-da-collapse="none"><?= da_h(da_t('expand_all', [], 'Expand all')) ?></button>
            <details class="da-help">
                <summary><?= da_h(da_t('how_title', [], 'How this page works')) ?></summary>
                <p><?= da_h(bakery_t('driver_assignment.workflow_help')) ?></p>
                <p><?= da_h(da_t('how_move', [], 'To move a stop, press Move and pick a driver, or drag it onto another driver. Tick several stops to move them together. Every move can be undone from the message at the bottom.')) ?></p>
                <p><?= da_h(da_t('how_weekday', ['day' => $dayName], 'When the routes are right, Save as the usual :day route makes them the starting point for every :day.')) ?></p>
                <p class="da-keys"><?= da_h(da_t('keys_hint', [], 'Keys: ← → change day, T today, / find a store, Esc close')) ?></p>
            </details>
        </div>

        <div class="da-board">
            <?php foreach ($activeDrivers as $driver): ?>
                <?php
                $id = (int)$driver['id'];
                $driverName = (string)$driver['name'];
                $standingDriverRoutes = $standingRoutesByDriver[$id] ?? [];
                $restoreGroup = $routeRestoreByDriver[$id] ?? null;
                $missingRouteCount = $restoreGroup ? count($restoreGroup['stops']) : 0;
                $restoreLabel = $restoreGroup['label'] ?? '';
                $restoreConfirm = $restoreGroup['confirm'] ?? '';
                $driverOrders = $ordersByDriver[$id]['orders'] ?? [];
                $stopCount = count($driverOrders);
                $load = $routeLoadByDriver[$id] ?? null;
                $note = $appUseNote($id);
                $limitLine = bakery_route_stop_limit_line($driverName, $stopCount, $routeMaxStops);
                $start = is_array($load)
                    ? bakery_route_load_clock_minutes((string)$load['start'])
                    : (int)$daConfig['routeStart'];
                ?>
                <section class="da-driver driver-section" id="driver-<?= $id ?>" data-driver-id="<?= $id ?>"
                         data-driver-name="<?= da_h($driverName) ?>" data-start="<?= $start ?>"
                         style="--da-driver: <?= da_h($driversById[$id]['color'] ?? '#55606b') ?>">
                    <header class="da-driver-head">
                        <button type="button" class="da-collapse" data-da-toggle="<?= $id ?>" aria-expanded="true"
                                aria-controls="da-list-<?= $id ?>" aria-label="<?= da_h(da_t('toggle', ['name' => $driverName], 'Show or hide :name\'s stops')) ?>"></button>
                        <div class="da-driver-title">
                            <h2><?= da_h($driverName) ?></h2>
                            <p class="da-driver-facts">
                                <span class="da-fact"><span data-da-count="<?= $id ?>"><?= $stopCount ?></span> <?= da_h($stopCount === 1 ? da_t('stop_word', [], 'stop') : da_t('stops_word', [], 'stops')) ?></span>
                                <?php if (is_array($load) && $canSeeLoad): ?>
                                    <span class="da-fact<?= !empty($load['over_time']) ? ' is-late' : '' ?>" title="<?= da_h(da_t('finish_help', ['start' => da_clock($start)], 'Starts :start. Uses past visit times when there are enough.')) ?>">
                                        <?= da_h(da_t('finish', ['time' => da_clock((int)$load['finish_minutes'])], 'done ~:time')) ?>
                                    </span>
                                <?php endif; ?>
                                <?php if (!empty($standingDriverRoutes)): ?>
                                    <?php $usualLimitLine = bakery_route_stop_limit_line($driverName, count($standingDriverRoutes), $routeMaxStops); ?>
                                    <span class="da-fact <?= $usualLimitLine !== null ? 'is-late' : 'da-fact-muted' ?>"<?= $usualLimitLine !== null ? ' title="' . da_h(da_t('usual_over_limit', ['limit' => $routeMaxStops, 'day' => $dayName], 'Usual :day route is over the :limit-stop limit')) . '"' : '' ?>><?= da_h(da_t('usual_count', ['count' => count($standingDriverRoutes), 'day' => $dayName], ':count on the usual :day route')) ?></span>
                                <?php endif; ?>
                                <?php if ($note['stale']): ?>
                                    <span class="da-fact da-app-note"><?= da_h($note['text']) ?></span>
                                <?php endif; ?>
                            </p>
                            <?php if ($limitLine !== null): ?>
                                <p class="da-limit route-stop-limit" role="status"><?= da_h($limitLine) ?></p>
                                <?php
                                $giveaways = $giveawayByDriver[$id] ?? [];
                                if ($giveaways !== []) {
                                    $bits = [];
                                    foreach ($giveaways as $giveaway) {
                                        $bits[] = (string)$giveaway['customer_name'] . ' → ' . (string)$giveaway['to_driver_name'];
                                    }
                                    echo '<p class="da-giveaway" role="status">' . da_h(da_t('giveaway_detail', ['stores' => implode('; ', $bits)], 'Advice only. Cheapest to give away: :stores. Use Move to change the route.')) . '</p>';
                                }
                                ?>
                            <?php endif; ?>
                        </div>
                        <div class="da-driver-actions">
                            <?php if ($missingRouteCount > 0): ?>
                                <button type="button" class="da-btn da-btn-warn restore-missing-stops" data-confirm="<?= htmlspecialchars($restoreConfirm, ENT_QUOTES) ?>" data-add-count="<?= (int)$missingRouteCount ?>" data-da-restore="<?= $id ?>">
                                    <?= htmlspecialchars($restoreLabel) ?>
                                </button>
                            <?php endif; ?>
                            <button type="button" class="da-btn" data-da-add="<?= $id ?>">+ <?= da_h(da_t('add_stop', [], 'Add stop')) ?></button>
                            <?php if ($stopCount > 1): ?>
                                <button type="button" class="da-btn" data-da-optimize="<?= $id ?>" title="<?= da_h(da_t('optimize_help', [], 'Suggest a faster order that keeps deliver-by times')) ?>"><?= da_h(da_t('optimize', [], 'Suggest order')) ?></button>
                            <?php endif; ?>
                            <details class="da-menu da-menu-right">
                                <summary class="da-btn da-btn-icon" aria-label="<?= da_h(da_t('more_for', ['name' => $driverName], 'More for :name')) ?>">&#8943;</summary>
                                <div class="da-menu-panel" role="menu">
                                    <?php if ($stopCount > 0): ?>
                                        <button type="button" role="menuitem" data-da-split="<?= $id ?>"><?= da_h(da_t('split_menu', [], 'Driver out: spread these stops…')) ?></button>
                                        <button type="button" role="menuitem" data-da-move-all="<?= $id ?>"><?= da_h(da_t('move_all', [], 'Move all stops to another driver')) ?></button>
                                        <button type="button" role="menuitem" data-da-select-all="<?= $id ?>"><?= da_h(da_t('select_all_route', [], 'Select all stops on this route')) ?></button>
                                    <?php endif; ?>
                                    <button type="button" role="menuitem" data-da-edit="<?= $id ?>"><?= da_h(da_t('edit_times', [], 'Edit stop numbers and times')) ?></button>
                                </div>
                            </details>
                        </div>
                    </header>
                    <ol class="da-stops route-order-list<?= $stopCount === 0 ? ' is-empty' : '' ?>" id="da-list-<?= $id ?>" data-driver-id="<?= $id ?>">
                        <?php foreach ($driverOrders as $index => $order): ?>
                            <?= $renderStop($order, $id, $index + 1) ?>
                        <?php endforeach; ?>
                        <li class="da-drop-hint" aria-hidden="true">
                            <?php if ($stopCount === 0 && $missingRouteCount > 0): ?>
                                <?= da_h(bakery_t('driver_assignment.restore_missing_hint', ['label' => $restoreLabel])) ?>
                            <?php elseif ($stopCount === 0 && empty($dailyOrders) && !empty($standingDriverRoutes)): ?>
                                <?= da_h(da_t('build_hint', [], 'Build the route plan to fill this route.')) ?>
                            <?php else: ?>
                                <?= da_h(da_t('drop_here', ['name' => $driverName], 'Drop a stop here to give it to :name')) ?>
                            <?php endif; ?>
                        </li>
                    </ol>
                </section>
            <?php endforeach; ?>

            <?php if (!empty($idleDrivers)): ?>
                <section class="da-idle" aria-label="<?= da_h(da_t('idle_heading', ['day' => $dayName], 'Not driving this :day')) ?>">
                    <h2 class="da-idle-title"><?= da_h(da_t('idle_heading', ['day' => $dayName], 'Not driving this :day')) ?></h2>
                    <ul class="da-idle-list">
                        <?php foreach ($idleDrivers as $driver): ?>
                            <?php $id = (int)$driver['id']; $note = $appUseNote($id); ?>
                            <li class="da-idle-driver driver-section" id="driver-<?= $id ?>" data-driver-id="<?= $id ?>"
                                data-driver-name="<?= da_h((string)$driver['name']) ?>" data-start="<?= (int)$daConfig['routeStart'] ?>"
                                style="--da-driver: <?= da_h($driversById[$id]['color'] ?? '#55606b') ?>">
                                <div class="da-idle-head">
                                    <strong><?= da_h((string)$driver['name']) ?></strong>
                                    <?php if ($note['stale']): ?><span class="da-app-note"><?= da_h($note['text']) ?></span><?php endif; ?>
                                </div>
                                <button type="button" class="da-btn da-btn-small" data-da-add="<?= $id ?>">+ <?= da_h(da_t('add_stop', [], 'Add stop')) ?></button>
                                <ol class="da-stops route-order-list is-empty" data-driver-id="<?= $id ?>">
                                    <li class="da-drop-hint" aria-hidden="true"><?= da_h(da_t('drop_here_short', [], 'Drop a stop here')) ?></li>
                                </ol>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>

            <?php if ($visibleUnassignedCount > 0 || $hiddenZeroCount > 0): ?>
                <section class="da-unrouted<?= $filterUnassigned ? ' ops-attention-row' : '' ?>" id="unassigned-orders">
                    <header class="da-unrouted-head">
                        <div>
                            <h2><?= da_h(da_t('unrouted_title', ['count' => $visibleUnassignedCount], 'Not on a route (:count)')) ?></h2>
                            <p><?= da_h(bakery_t('driver_assignment.other_orders_help', ['day' => $dayName])) ?></p>
                            <?php if ($hiddenZeroCount > 0): ?>
                                <p class="da-hidden-zero"><?= da_h(da_t('hidden_zero', ['count' => $hiddenZeroCount], ':count with no pieces hidden')) ?></p>
                            <?php endif; ?>
                        </div>
                        <div class="da-unrouted-bulk">
                            <label class="da-select-all">
                                <input type="checkbox" id="select-all-unassigned" data-da-select-unrouted>
                                <?= da_h(da_t('select_all', [], 'Select all')) ?>
                            </label>
                        </div>
                    </header>
                    <ul class="da-unrouted-list unassigned-orders">
                        <?php foreach ($unroutedBoard['rows'] as $boardRow): ?>
                            <?php
                            $order = $boardRow['order'];
                            $orderId = (int)$order['id'];
                            $customerId = (int)$order['customer_id'];
                            $customerWeeklyRoutes = $weeklyStandingRoutesByCustomer[$customerId] ?? [];
                            $usualDriverId = (int)$boardRow['suggest_driver_id'];
                            $usualDriverName = (string)$boardRow['suggest_driver_name'];
                            $reasonKey = (string)$boardRow['reason_key'];
                            $reasonFallbacks = [
                                'removed_prep' => 'Removed at prep by :name',
                                'driver_archived' => 'driver archived',
                                'skip_restored' => 'Skipped day restored',
                                'new_store' => 'New store',
                                'no_standing' => 'No standing driver',
                                'not_on_route' => 'Not on today\'s route',
                            ];
                            $reasonText = da_t('reason_' . $reasonKey, $boardRow['reason_params'], $reasonFallbacks[$reasonKey] ?? 'Not on today\'s route');
                            $search = strtolower(trim((string)$order['customer_name'] . ' ' . (string)$order['address']));
                            ?>
                            <li class="da-unrouted-item unassigned-item" id="order-<?= $orderId ?>" data-order-id="<?= $orderId ?>"
                                data-customer-id="<?= $customerId ?>" data-name="<?= da_h((string)$order['customer_name']) ?>" data-search="<?= da_h($search) ?>">
                                <label class="da-check">
                                    <input type="checkbox" class="da-unrouted-check unassigned-checkbox" value="<?= $orderId ?>"
                                           aria-label="<?= da_h(da_t('select_named', ['store' => (string)$order['customer_name']], 'Select :store')) ?>">
                                </label>
                                <div class="da-stop-main">
                                    <div class="da-stop-name customer-name">
                                        <?= bakery_customer_record_link_html($customerId, $order['customer_name'], $selectedDate) ?>
                                        <?php
                                        echo bakery_ops_render_row_chips($pageExceptions, [
                                            'customer_id' => $customerId,
                                            'daily_order_id' => $orderId,
                                            'flags' => [],
                                        ], ['date' => $selectedDate, 'return' => (string)$pageReturnKey, 'daily_order_id' => $orderId]);
                                        ?>
                                    </div>
                                    <div class="da-stop-meta">
                                        <span class="da-stop-address"><?= da_h((string)$order['address']) ?></span>
                                        <span class="da-stop-amount">$<?= number_format((float)$order['total_amount'], 2) ?></span>
                                        <span class="da-reason"><?= da_h($reasonText) ?></span>
                                    </div>
                                    <details class="da-weekly">
                                        <summary><?= da_h(da_t('weekly_label', [], 'Usual driver each week')) ?>
                                            <span class="da-weekly-preview">
                                                <?php foreach ($weekDayLabels as $dayNum => $dayLabel): ?>
                                                    <?php $routeInfo = $customerWeeklyRoutes[(int)$dayNum] ?? null; ?>
                                                    <span class="da-weekly-dot<?= $routeInfo ? ' is-set' : '' ?>" style="<?= $routeInfo ? '--da-driver:' . da_h((string)$routeInfo['driver_color']) : '' ?>"
                                                          title="<?= da_h($dayLabel . ': ' . ($routeInfo['driver_name'] ?? '—')) ?>"><?= da_h(function_exists('mb_substr') ? mb_substr($dayLabel, 0, 1) : substr($dayLabel, 0, 1)) ?></span>
                                                <?php endforeach; ?>
                                            </span>
                                        </summary>
                                        <div class="da-weekly-grid">
                                            <?php foreach ($weekDayLabels as $dayNum => $dayLabel): ?>
                                                <?php
                                                $routeInfo = $customerWeeklyRoutes[(int)$dayNum] ?? null;
                                                $selectedDriverId = (int)($routeInfo['driver_id'] ?? 0);
                                                ?>
                                                <label class="da-weekly-day<?= (int)$dayNum === $dayOfWeek ? ' is-current-day' : '' ?>">
                                                    <span><?= da_h($dayLabel) ?></span>
                                                    <select class="standing-route-select" data-customer-id="<?= $customerId ?>" data-day="<?= (int)$dayNum ?>"
                                                            style="<?= $selectedDriverId > 0 ? '--da-driver:' . da_h((string)$routeInfo['driver_color']) : '' ?>"
                                                            data-da-standing>
                                                        <option value="0">&mdash;</option>
                                                        <?php foreach ($drivers as $optionDriver): ?>
                                                            <option value="<?= (int)$optionDriver['id'] ?>"<?= $selectedDriverId === (int)$optionDriver['id'] ? ' selected' : '' ?>><?= da_h((string)$optionDriver['name']) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </details>
                                </div>
                                <div class="da-stop-actions">
                                    <?php if ($usualDriverId > 0 && $usualDriverName !== ''): ?>
                                        <button type="button" class="da-btn da-btn-primary da-btn-small" data-da-assign-to="<?= $usualDriverId ?>" data-order="<?= $orderId ?>"
                                                title="<?= da_h(da_t('usual_driver', ['name' => $usualDriverName, 'day' => $dayName], 'Usually on :name\'s :day route')) ?>">
                                            <?= da_h(da_t('add_to_limit', ['name' => $usualDriverName, 'stops' => (string)$boardRow['limit_label']], 'Add to :name → :stops')) ?>
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" class="da-btn da-btn-small" data-da-assign="<?= $orderId ?>" aria-haspopup="menu">
                                        <?= da_h(da_t('assign', [], 'Assign')) ?> <span aria-hidden="true">&#9662;</span>
                                    </button>
                                    <a class="da-btn da-btn-small da-btn-quiet" href="<?= da_h($editOrderHref($orderId)) ?>"><?= da_h(bakery_t('driver_assignment.edit_dated_order')) ?></a>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>
        </div>

        <?php if ($canSeeLoad): ?>
            <section class="da-tools" id="da-tools">
                <?php echo bakery_route_load_settings_panel_html($db, $selectedDate, array_values($routeLoadStores), bakery_current_user()); ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>
    </div>
</div>

<div class="da-selection" id="da-selection" hidden>
    <span class="da-selection-count" id="da-selection-count"></span>
    <button type="button" class="da-btn da-btn-primary" data-da-move-selected><?= da_h(da_t('move_selected', [], 'Move to…')) ?></button>
    <button type="button" class="da-btn" data-da-split-selected><?= da_h(da_t('split_selected', [], 'Spread across drivers…')) ?></button>
    <button type="button" class="da-btn" data-da-unassign-selected><?= da_h(da_t('unassign_selected', [], 'Take off route')) ?></button>
    <button type="button" class="da-btn da-btn-quiet" data-da-clear-selection><?= da_h(da_t('clear_selection', [], 'Clear')) ?></button>
</div>
<div class="da-picker" id="da-picker" role="menu" hidden></div>
<div id="da-split" class="modal-overlay da-split" style="display: none;">
    <div class="modal da-split-modal" role="dialog" aria-modal="true" aria-labelledby="da-split-title">
        <div class="modal-header">
            <h3 id="da-split-title"><?= da_h(da_t('split_menu', [], 'Driver out: spread these stops…')) ?></h3>
            <button type="button" class="close-btn" data-da-split-close aria-label="<?= da_h($daText['close']) ?>">&times;</button>
        </div>
        <div class="modal-body" id="da-split-body"></div>
        <div class="modal-footer">
            <button type="button" class="btn btn-primary" id="da-split-apply" data-da-split-apply disabled><?= da_h(da_t('split_apply', ['count' => '0'], 'Move :count stops')) ?></button>
            <button type="button" class="btn btn-secondary" data-da-split-close><?= da_h(da_t('cancel', [], 'Cancel')) ?></button>
        </div>
    </div>
</div>
<div class="da-toasts" id="da-toasts" aria-live="polite"></div>

<!-- Route Optimization Modal -->
<div id="route-modal" class="modal-overlay" style="display: none;">
    <div class="modal">
        <div class="modal-header">
            <h3><?= da_h(da_t('optimize_title', [], 'Suggested order')) ?></h3>
            <button type="button" class="close-btn" onclick="closeRouteModal()" aria-label="<?= da_h($daText['close']) ?>">&times;</button>
        </div>
        <div class="modal-body">
            <div id="route-map" style="height: 400px; width: 100%; margin-bottom: 20px;"></div>
            <div id="route-info"></div>
            <div id="route-list"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-primary" onclick="saveOptimizedRoute()"><?= da_h(da_t('use_order', [], 'Use this order')) ?></button>
            <button type="button" class="btn btn-secondary" onclick="closeRouteModal()"><?= da_h(da_t('cancel', [], 'Cancel')) ?></button>
        </div>
    </div>
</div>

<!-- Add Customer to Route Modal -->
<div id="add-customer-modal" class="modal-overlay" style="display: none;">
    <div class="modal add-customer-modal">
        <div class="modal-header">
            <h3><?= da_h(da_t('add_title', [], 'Add a stop for this day')) ?></h3>
            <button type="button" class="close-btn" onclick="closeAddCustomerModal()" aria-label="<?= da_h($daText['close']) ?>">&times;</button>
        </div>
        <div class="modal-body">
            <p class="add-customer-intro">
                <?= da_h(da_t('add_intro', ['date' => $selectedDateLabel], 'The store is added to this driver\'s route for :date only.')) ?>
            </p>
            <input type="hidden" id="add-customer-driver-id" value="">
            <label class="add-customer-field">
                <span><?= da_h(da_t('driver', [], 'Driver')) ?></span>
                <select id="add-customer-driver-select" class="driver-select">
                    <?php foreach ($drivers as $driver): ?>
                        <option value="<?= (int)$driver['id'] ?>"><?= da_h((string)$driver['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="add-customer-field">
                <span><?= da_h(da_t('store', [], 'Store')) ?></span>
                <input type="search" id="add-customer-search" class="add-customer-search"
                       placeholder="<?= da_h(da_t('store_search', [], 'Search by name, address, or zone…')) ?>" autocomplete="off">
                <select id="add-customer-select" size="8" required>
                    <?php foreach ($activeCustomers as $customer): ?>
                        <?php
                        $custId = (int)$customer['id'];
                        $assignedDriverId = $assignedCustomerIdsToday[$custId] ?? 0;
                        $statusHint = $assignedDriverId > 0
                            ? ' (' . da_t('on_route_of', ['name' => (string)($driversById[$assignedDriverId]['name'] ?? '')], 'on :name\'s route') . ')'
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
                            <?= htmlspecialchars($customer['name']) ?><?= htmlspecialchars($statusHint) ?><?php if (!empty($customer['address'])): ?> - <?= htmlspecialchars($customer['address']) ?><?php endif; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="add-customer-checkbox">
                <input type="checkbox" id="add-customer-save-standing-route"
                       onchange="setAddCustomerStandingOptionsVisibility()">
                <?= da_h(da_t('add_recurring', ['day' => $dayName], 'Also add this store to the usual :day route')) ?>
            </label>
            <div id="add-customer-standing-section" class="add-customer-standing-section" hidden>
                <div class="add-customer-standing-header">
                    <strong><?= da_h(da_t('add_standing_title', ['day' => $dayName], 'Standing order for :day')) ?></strong>
                    <span class="add-customer-standing-hint"><?= da_h(da_t('add_standing_hint', [], 'Optional. Set the products for future weeks too.')) ?></span>
                </div>
                <div class="add-customer-standing-actions">
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="applyPanDulceInAddModal()">
                        <?= da_h(da_t('pan_dulce', [], 'Apply Pan Dulce standard')) ?>
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="addStandingOrderRow()">
                        + <?= da_h(da_t('add_product', [], 'Add product')) ?>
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
            <button type="button" class="btn btn-primary" onclick="submitAddCustomerToRoute()"><?= da_h(da_t('add_submit', [], 'Add stop')) ?></button>
            <button type="button" class="btn btn-secondary" onclick="closeAddCustomerModal()"><?= da_h(da_t('cancel', [], 'Cancel')) ?></button>
        </div>
    </div>
</div>

<!-- Edit Assignments Modal -->
<div id="edit-modal" class="modal-overlay" style="display: none;">
    <div class="modal">
        <div class="modal-header">
            <h3><?= da_h(da_t('edit_times', [], 'Edit stop numbers and times')) ?></h3>
            <button type="button" class="close-btn" onclick="closeEditModal()" aria-label="<?= da_h($daText['close']) ?>">&times;</button>
        </div>
        <div class="modal-body">
            <div id="edit-assignments-content"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-primary" onclick="saveAssignments()"><?= da_h(da_t('save', [], 'Save')) ?></button>
            <button type="button" class="btn btn-secondary" onclick="closeEditModal()"><?= da_h(da_t('cancel', [], 'Cancel')) ?></button>
        </div>
    </div>
</div>

<?php if ($boardJson): ?>
<?php
$boardHtml = (string)ob_get_clean();
$boardRoot = '';
$dom = new DOMDocument();
$previous = libxml_use_internal_errors(true);
$dom->loadHTML('<?xml encoding="UTF-8"><div id="da-json-wrap">' . $boardHtml . '</div>');
libxml_clear_errors();
libxml_use_internal_errors($previous);
$rootNode = $dom->getElementById('da-board-root');
if ($rootNode) {
    $boardRoot = (string)$dom->saveHTML($rootNode);
}
$selectedWeekStops = 0;
foreach ($weekStrip as $weekDay) {
    if (!empty($weekDay['selected'])) {
        $selectedWeekStops = (int)$weekDay['stops'];
        break;
    }
}
header('Content-Type: application/json');
echo json_encode([
    'success' => $boardRoot !== '',
    'html' => $boardRoot,
    'config' => $daConfig,
    'week_stops' => $selectedWeekStops,
    'week_stops_label' => $selectedWeekStops > 0 ? da_stops_label($selectedWeekStops) : '—',
]);
exit;
?>
<?php endif; ?>

<script type="application/json" id="da-config"><?php echo bakery_json_for_html($daConfig, '{}'); ?></script>
<script>
window.__DRIVER_ASSIGNMENT__ = JSON.parse(document.getElementById('da-config').textContent || '{}');
</script>
<?php require_once 'includes/ui.php'; echo bakery_ui_script_tag(); ?>
<script src="<?php echo bakery_asset_href('includes/driver_assignment.js'); ?>" defer></script>

<?php require_once 'includes/footer.php'; ?>
