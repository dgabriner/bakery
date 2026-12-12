<?php
define('ACCESS_ALLOWED', true);
require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/product_inventory.php';
require_once 'includes/customer_record.php';
require_once 'includes/sfb_origin.php';
require_once 'includes/exception_desk.php';
require_once 'includes/operational_exceptions.php';
require_once 'includes/product_pack_yields.php';
require_once 'includes/pack_list.php';
require_once 'includes/login_usage.php';
require_once 'includes/production_plan.php';
require_once 'includes/kitchen_segments.php';
require_once 'includes/staff_driver_profile.php';
bakery_baker_redirect_to_day('pack');

$page_title = bakery_t('page.pack_list');

// AJAX: toggle a pack check for the selected date.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_pack_check') {
    header('Content-Type: application/json');
    bakery_require_login();
    bakery_require_csrf();
    try {
        $checkDate = trim((string)($_POST['date'] ?? ''));
        $dateObj = DateTime::createFromFormat('!Y-m-d', $checkDate);
        if (!$dateObj || $dateObj->format('Y-m-d') !== $checkDate) {
            throw new Exception('Invalid date');
        }
        $lineKey = trim((string)($_POST['line_key'] ?? ''));
        if (!bakery_pack_line_key_valid($lineKey)) {
            throw new Exception('Invalid line');
        }
        $checked = ($_POST['checked'] ?? '0') === '1';
        $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
        bakery_pack_set_checked($db, $checkDate, $lineKey, $checked, isset($user['id']) ? (int)$user['id'] : null);
        bakery_login_usage_record_current($db, 'toggle_pack_check', [
            'date' => $checkDate,
            'status' => $checked ? 'checked' : 'unchecked',
        ], 'finished');
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        bakery_login_usage_record_current($db, 'toggle_pack_check', [
            'date' => $checkDate ?? '',
            'status' => 'failed',
        ], 'errored');
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['exception_desk_mutation'] ?? '') === 'flag_shortage') {
    bakery_require_role(['baker']);
    try {
        $notice = bakery_exception_desk_handle_baker_post($db);
        $date = trim((string)($_POST['date'] ?? ''));
        $view = in_array((string)($_GET['view'] ?? $_POST['view'] ?? 'product'), ['customer', 'route'], true)
            ? (string)($_GET['view'] ?? $_POST['view'] ?? 'product')
            : 'product';
        header('Location: pack_list.php?date=' . rawurlencode($date) . '&view=' . rawurlencode($view) . '&notice=' . rawurlencode((string)$notice));
        exit;
    } catch (Throwable $e) {
        $packDeskError = $e->getMessage();
    }
}

$days = bakery_day_names();

$packListUser = function_exists('bakery_current_user') ? bakery_current_user() : null;
$packForDriver = bakery_staff_in_driver_workspace($packListUser, 'pack_list');
$packDriverOnly = function_exists('bakery_is_driver_route_role')
    && bakery_is_driver_route_role((string)($packListUser['role_slug'] ?? ''));
// Bakers and managers pack tomorrow's sell day. A driver is on today's route.
$defaultDate = bakery_pack_list_default_date($packForDriver);

if (!function_exists('bakery_pack_list_date_for_day')) {
    /** Calendar date for a standing weekday, anchored from a reference date (default tomorrow). */
    function bakery_pack_list_date_for_day(int $standingDay, ?string $referenceDate = null): string {
        $ref = $referenceDate ?? date('Y-m-d', strtotime('+1 day'));
        $refDay = bakery_standing_day_from_date($ref);
        $standingDay = bakery_normalize_standing_day($standingDay);
        $delta = ($standingDay - $refDay + 7) % 7;
        return date('Y-m-d', strtotime($ref . " +{$delta} days"));
    }
}

// Date selection: calendar date is primary; ?day= shortcuts still work for backward compatibility.
if (isset($_GET['date'])) {
    $rawDate = trim((string)$_GET['date']);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) && strtotime($rawDate) !== false) {
        $selectedDate = $rawDate;
    } else {
        $selectedDate = $defaultDate;
    }
} elseif (isset($_GET['day'])) {
    $selectedDate = bakery_pack_list_date_for_day(bakery_normalize_standing_day($_GET['day']));
} else {
    $selectedDate = $defaultDate;
}

$selectedDay = bakery_standing_day_from_date($selectedDate);
$viewRaw = (string)($_GET['view'] ?? $_POST['view'] ?? 'route');
$viewMode = bakery_pack_normalize_view($viewRaw);
$returnTarget = bakery_ops_return_resolve($_GET['return'] ?? null, $selectedDate);
$pageReturnKey = $returnTarget['key'] ?? null;
$attentionShortfall = (string)($_GET['attention'] ?? '') === 'shortfall';
$attentionLabel = $attentionShortfall
    ? (function_exists('bakery_t') ? bakery_t('ops.attention.shortfall') : 'Showing products with a finished-goods shortfall')
    : '';

$bakerProductIds = function_exists('bakery_baker_product_ids') ? bakery_baker_product_ids($db) : null;
$bakerProductClause = '';
$bakerBindValues = [];
if (is_array($bakerProductIds)) {
    if (empty($bakerProductIds)) {
        $bakerProductClause = ' AND 1 = 0';
    } else {
        $bakerProductClause = ' AND p.id IN (' . implode(',', array_fill(0, count($bakerProductIds), '?')) . ')';
        $bakerBindValues = $bakerProductIds;
    }
}

$isBaker = function_exists('bakery_user_has_role') && bakery_user_has_role(['baker']);
$isDriver = (function_exists('bakery_user_has_role') && bakery_user_has_role(bakery_driver_route_roles()))
    || $packForDriver;
$packDriverId = 0;
if ($packForDriver) {
    if (function_exists('bakery_is_driver_route_role') && bakery_is_driver_route_role((string)($packListUser['role_slug'] ?? ''))) {
        $packDriverId = bakery_route_worker_driver_id($db, $packListUser, $selectedDate);
    }
    if ($packDriverId <= 0) {
        $packDriverId = bakery_staff_driver_mode_driver_id();
    }
    if ($packDriverId <= 0) {
        $packDriverId = bakery_staff_own_driver_id($db, $packListUser);
    }
}
$inventoryReady = bakery_inventory_ready($db);
$hasDailyOrders = false;
$lineItems = [];
$exceptions = [];
$availableByProduct = [];
$loadedByProduct = [];
$producedByProduct = [];
$doughByProduct = [];
$customerRouteById = []; // customer_id => [driver_id, driver_name, route_order]
$error = null;
$packDeskError = $packDeskError ?? null;
$packDeskNotice = !empty($_GET['notice']) ? substr(trim((string)$_GET['notice']), 0, 160) : null;

try {
    require_once __DIR__ . '/includes/demand_review.php';
    if (in_array(strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true)) {
        bakery_demand_review_memo_enable();
    }
    $demandFilters = ($packForDriver && $packDriverId > 0) ? ['driver_id' => $packDriverId] : [];
    $lineItems = bakery_operating_demand_lines($db, $selectedDate, $demandFilters);
    if ($isBaker && is_array($bakerProductIds)) {
        if (empty($bakerProductIds)) {
            $lineItems = [];
        } else {
            $allowed = array_flip($bakerProductIds);
            $lineItems = array_values(array_filter($lineItems, static function ($row) use ($allowed) {
                return isset($allowed[(int)$row['product_id']]);
            }));
        }
    }
    foreach ($lineItems as $row) {
        if (($row['source'] ?? '') === 'daily') {
            $hasDailyOrders = true;
        }
    }

    // Dough labels for packing sections (operating-demand lines leave this blank).
    $doughStmt = $db->query(
        'SELECT p.id, COALESCE(dt.name, \'\') AS dough_type_name
         FROM products p
         LEFT JOIN dough_types dt ON dt.id = p.dough_type_id'
    );
    foreach ($doughStmt->fetchAll(PDO::FETCH_ASSOC) as $doughRow) {
        $doughByProduct[(int)$doughRow['id']] = (string)$doughRow['dough_type_name'];
    }

    // Dated assignments win; standing routes fill gaps for customers not yet assigned today.
    if (table_exists($db, 'daily_order_assignments') && table_exists($db, 'daily_orders')) {
        $assignSql = 'SELECT do.customer_id, doa.driver_id, d.name AS driver_name,
                    COALESCE(doa.route_order, 2147483647) AS route_order
             FROM daily_orders do
             JOIN daily_order_assignments doa
               ON doa.daily_order_id = do.id AND doa.delivery_date = do.order_date
             JOIN drivers d ON d.id = doa.driver_id
             WHERE do.order_date = ?';
        $assignParams = [$selectedDate];
        if ($packDriverId > 0) {
            $assignSql .= ' AND doa.driver_id = ?';
            $assignParams[] = $packDriverId;
        }
        $assignSql .= ' ORDER BY doa.driver_id, COALESCE(doa.route_order, 2147483647), doa.id';
        $assignStmt = $db->prepare($assignSql);
        $assignStmt->execute($assignParams);
        foreach ($assignStmt->fetchAll(PDO::FETCH_ASSOC) as $assign) {
            $cid = (int)$assign['customer_id'];
            if (isset($customerRouteById[$cid])) {
                continue;
            }
            $customerRouteById[$cid] = [
                'driver_id' => (int)$assign['driver_id'],
                'driver_name' => (string)$assign['driver_name'],
                'route_order' => (int)$assign['route_order'],
            ];
        }
    }
    if (table_exists($db, 'standing_routes')) {
        $dayClause = bakery_standing_day_in_clause($selectedDay);
        $standingRouteSql = "SELECT sr.customer_id, sr.driver_id, d.name AS driver_name,
                    COALESCE(sr.route_order, 2147483647) AS route_order
             FROM standing_routes sr
             JOIN drivers d ON d.id = sr.driver_id
             JOIN customers c ON c.id = sr.customer_id AND COALESCE(c.is_active, 1) = 1
                 " . bakery_sfb_ops_origin_clause('c', $db) . "
             WHERE sr.day_of_week {$dayClause['sql']}";
        $standingRouteParams = $dayClause['values'];
        if ($packDriverId > 0) {
            $standingRouteSql .= ' AND sr.driver_id = ?';
            $standingRouteParams[] = $packDriverId;
        }
        $standingRouteSql .= ' ORDER BY sr.driver_id, COALESCE(sr.route_order, 2147483647), sr.id';
        $standingRouteStmt = $db->prepare($standingRouteSql);
        $standingRouteStmt->execute($standingRouteParams);
        foreach ($standingRouteStmt->fetchAll(PDO::FETCH_ASSOC) as $route) {
            $cid = (int)$route['customer_id'];
            if (isset($customerRouteById[$cid])) {
                continue;
            }
            $customerRouteById[$cid] = [
                'driver_id' => (int)$route['driver_id'],
                'driver_name' => (string)$route['driver_name'],
                'route_order' => (int)$route['route_order'],
            ];
        }
    }

    if ($inventoryReady) {
        $invStmt = $db->prepare(
            'SELECT product_id, available_quantity, produced_quantity, loaded_quantity
             FROM product_inventory_days
             WHERE delivery_date = ?'
        );
        $invStmt->execute([$selectedDate]);
        foreach ($invStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pid = (int)$row['product_id'];
            $availableByProduct[$pid] = (int)$row['available_quantity'];
            $loadedByProduct[$pid] = (int)($row['loaded_quantity'] ?? 0);
            $producedByProduct[$pid] = (int)$row['produced_quantity'];
        }
    }
} catch (Exception $e) {
    $error = bakery_t('pack_list.error_load', ['message' => $e->getMessage()]);
}

// Build grouped views and detect exceptions. Grouping is read-only.
$groupedPack = bakery_pack_group_lines(
    $lineItems,
    $customerRouteById,
    $doughByProduct,
    bakery_t('pack_list.unassigned_route')
);
$byProduct = $groupedPack['by_product'];
$byCustomer = $groupedPack['by_customer'];
$byRoute = $groupedPack['by_route'];
$productTotals = $groupedPack['product_totals'];
$customerTotals = $groupedPack['customer_totals'];
$allLineKeys = $groupedPack['all_line_keys'];
$lineKeysByDriver = $groupedPack['line_keys_by_driver'];
$totalUnits = $groupedPack['total_units'];
$shortageProducts = [];
$shortageUnits = 0;

foreach ($lineItems as $row) {
    $qty = (int)$row['quantity'];
    if ($qty <= 0) {
        continue;
    }
    $customerName = (string)$row['customer_name'];
    $customerZone = trim((string)($row['customer_zone'] ?? ''));
    if (preg_match('/^Customer #\d+$/', $customerName)) {
        $exceptions[] = [
            'type' => 'missing_customer',
            'message' => bakery_t('pack_list.exception_missing_customer', ['name' => $customerName]),
        ];
    }
    if ($customerZone === '') {
        $exceptions[] = [
            'type' => 'missing_zone',
            'message' => bakery_t('pack_list.exception_missing_zone', ['name' => $customerName]),
        ];
    }
}

// Deduplicate exception messages.
$seenException = [];
$uniqueExceptions = [];
foreach ($exceptions as $ex) {
    $key = $ex['type'] . '|' . $ex['message'];
    if (isset($seenException[$key])) {
        continue;
    }
    $seenException[$key] = true;
    $uniqueExceptions[] = $ex;
}
$exceptions = $uniqueExceptions;

if (!$hasDailyOrders && !empty($lineItems)) {
    $exceptions[] = [
        'type' => 'standing_fallback',
        'message' => bakery_t('pack_list.exception_standing_fallback'),
    ];
}

if ($inventoryReady) {
    foreach ($productTotals as $productId => $required) {
        $available = ($availableByProduct[$productId] ?? 0) + ($loadedByProduct[$productId] ?? 0);
        if ($available < $required) {
            $short = $required - $available;
            $shortageUnits += $short;
            $productName = $byProduct[$productId]['product_name'] ?? bakery_t('ui.product_num', ['id' => $productId]);
            $shortageProducts[] = [
                'product_id' => $productId,
                'product_name' => $productName,
                'required' => $required,
                'available' => $available,
                'short' => $short,
            ];
            if (isset($byProduct[$productId])) {
                $byProduct[$productId]['short'] = $short;
            }
            $exceptions[] = [
                'type' => 'shortage',
                'message' => bakery_t('pack_list.exception_shortage', [
                    'product' => $productName,
                    'required' => $required,
                    'available' => $available,
                    'short' => $short,
                ]),
            ];
        }
    }
}

usort($shortageProducts, static function ($a, $b) {
    return $b['short'] <=> $a['short'];
});

$sortedPack = bakery_pack_sort_grouped($byProduct, $byCustomer, $byRoute, $attentionShortfall);
$byProduct = $sortedPack['by_product'];
$byCustomer = $sortedPack['by_customer'];
$byRouteList = $sortedPack['by_route'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pack_all') {
    bakery_require_login();
    bakery_require_csrf();
    $packDate = $selectedDate;
    $driverFilter = array_key_exists('driver_id', $_POST) && $_POST['driver_id'] !== ''
        ? (int)$_POST['driver_id']
        : null;
    $keys = [];
    if ($driverFilter === null) {
        $keys = array_keys($allLineKeys);
    } elseif (isset($lineKeysByDriver[$driverFilter])) {
        $keys = array_keys($lineKeysByDriver[$driverFilter]);
    }
    try {
        $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
        bakery_pack_mark_keys($db, $packDate, $keys, isset($user['id']) ? (int)$user['id'] : null);
        bakery_login_usage_record_current($db, 'pack_all', [
            'date' => $packDate,
            'view' => (string)$viewMode,
        ], 'finished');
        $qs = bakery_ops_workflow_query([
            'date' => $packDate,
            'view' => $viewMode,
            'packed' => '1',
        ]);
        header('Location: pack_list.php?' . http_build_query($qs));
        exit;
    } catch (Throwable $e) {
        bakery_login_usage_record_current($db, 'pack_all', [
            'date' => $packDate,
            'view' => (string)$viewMode,
        ], 'errored');
        $packDeskError = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && bakery_pack_list_production_post_blocked($packListUser, (string)($_POST['action'] ?? ''))
) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo bakery_t('pack_list.driver_production_refused');
    exit;
}

$canBackfillProduction = !$packForDriver
    && $inventoryReady
    && function_exists('bakery_user_has_role')
    && bakery_user_has_role(['baker', 'manager', 'administrator']);
$missingProductionTargets = [];
if ($inventoryReady && !empty($productTotals)) {
    $missingProductionTargets = bakery_inventory_missing_production_targets(
        $productTotals,
        $availableByProduct,
        $loadedByProduct,
        $producedByProduct
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array((string)($_POST['action'] ?? ''), ['backfill_production', 'backfill_day'], true)
) {
    bakery_require_login();
    bakery_require_csrf();
    bakery_require_role(['baker', 'manager', 'administrator']);
    $packDate = $selectedDate;
    $postedAction = (string)$_POST['action'];
    try {
        if (!$inventoryReady) {
            throw new RuntimeException(bakery_t('production.error_inventory_ops'));
        }
        $targets = $missingProductionTargets;
        if ($postedAction === 'backfill_production') {
            $productId = (int)($_POST['product_id'] ?? 0);
            if ($productId <= 0 || !isset($targets[$productId])) {
                $qs = bakery_ops_workflow_query([
                    'date' => $packDate,
                    'view' => $viewMode,
                    'produced' => 'none',
                ]);
                header('Location: pack_list.php?' . http_build_query($qs));
                exit;
            }
            $targets = [$productId => (int)$targets[$productId]];
        }
        $summary = bakery_inventory_backfill_day_production(
            $db,
            $packDate,
            $targets,
            'Pack List retroactive production'
        );
        $qs = bakery_ops_workflow_query([
            'date' => $packDate,
            'view' => $viewMode,
            'produced' => $summary['updated'] > 0 ? '1' : 'none',
            'units' => (string)$summary['added_produced'],
            'products' => (string)$summary['updated'],
        ]);
        header('Location: pack_list.php?' . http_build_query($qs));
        exit;
    } catch (Throwable $e) {
        $packDeskError = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array((string)($_POST['action'] ?? ''), [
        'match_supposed',
        'match_all_supposed',
        'set_on_hand',
        'seed_driver_loads',
    ], true)
) {
    bakery_require_login();
    bakery_require_csrf();
    bakery_require_role(['baker', 'manager', 'administrator']);
    $packDate = $selectedDate;
    $postedAction = (string)$_POST['action'];
    try {
        if (!$inventoryReady) {
            throw new RuntimeException(bakery_t('production.error_inventory_ops'));
        }
        $countRows = bakery_pack_day_count_rows(
            $db,
            $packDate,
            is_array($bakerProductIds) ? $bakerProductIds : null
        );
        $supposedById = [];
        foreach ($countRows as $row) {
            $supposedById[(int)$row['product_id']] = (int)$row['supposed'];
        }

        if ($postedAction === 'seed_driver_loads') {
            $summary = bakery_inventory_seed_driver_loads_from_supposed(
                $db,
                $packDate,
                'Pack List seeded driver loads'
            );
            $qs = bakery_ops_workflow_query([
                'date' => $packDate,
                'view' => $viewMode,
                'loads' => '1',
                'drivers' => (string)$summary['drivers'],
                'units' => (string)$summary['units'],
                'short' => (string)$summary['short_units'],
            ]);
            header('Location: pack_list.php?' . http_build_query($qs));
            exit;
        }

        if ($postedAction === 'match_all_supposed') {
            $targets = [];
            foreach ($countRows as $row) {
                $pid = (int)$row['product_id'];
                $supposed = (int)$row['supposed'];
                if ($pid > 0 && $supposed > 0 && !(bool)$row['matches']) {
                    $targets[$pid] = $supposed;
                }
            }
            $summary = bakery_inventory_backfill_day_production(
                $db,
                $packDate,
                $targets,
                'Pack List matched supposed'
            );
            $qs = bakery_ops_workflow_query([
                'date' => $packDate,
                'view' => $viewMode,
                'produced' => $summary['updated'] > 0 ? '1' : 'none',
                'units' => (string)$summary['added_produced'],
                'products' => (string)$summary['updated'],
            ]);
            header('Location: pack_list.php?' . http_build_query($qs));
            exit;
        }

        $productId = (int)($_POST['product_id'] ?? 0);
        if ($productId <= 0 || !isset($supposedById[$productId])) {
            throw new InvalidArgumentException(bakery_t('pack_list.count_unknown_product'));
        }

        if ($postedAction === 'match_supposed') {
            $supposed = (int)$supposedById[$productId];
            if ($supposed <= 0) {
                throw new InvalidArgumentException(bakery_t('pack_list.count_no_supposed'));
            }
            $result = bakery_inventory_match_supposed_production(
                $db,
                $packDate,
                $productId,
                $supposed,
                'Pack List matched supposed'
            );
            $qs = bakery_ops_workflow_query([
                'date' => $packDate,
                'view' => $viewMode,
                'produced' => !empty($result['changed']) ? '1' : 'none',
                'units' => (string)max(0, (int)$result['produced_now'] - (int)($producedByProduct[$productId] ?? 0)),
                'products' => !empty($result['changed']) ? '1' : '0',
            ]);
            header('Location: pack_list.php?' . http_build_query($qs));
            exit;
        }

        // set_on_hand
        $onHand = (int)($_POST['on_hand'] ?? -1);
        if ($onHand < 0) {
            throw new InvalidArgumentException(bakery_t('pack_list.count_bad_on_hand'));
        }
        bakery_inventory_set_finished_on_hand(
            $db,
            $packDate,
            $productId,
            $onHand,
            'Pack List finished-goods count'
        );
        $qs = bakery_ops_workflow_query([
            'date' => $packDate,
            'view' => $viewMode,
            'counted' => '1',
            'product' => (string)$productId,
            'units' => (string)$onHand,
        ]);
        header('Location: pack_list.php?' . http_build_query($qs));
        exit;
    } catch (Throwable $e) {
        $packDeskError = $e->getMessage();
    }
}

// Persisted check-offs for this date (survive refresh and are shared by all staff).
$checkedMap = [];
$packProgressReady = bakery_pack_progress_ready($db);
try {
    if ($packProgressReady) {
        $checkStmt = $db->prepare('SELECT line_key FROM pack_progress WHERE pack_date = ?');
        $checkStmt->execute([$selectedDate]);
        foreach ($checkStmt->fetchAll(PDO::FETCH_COLUMN) as $key) {
            $checkedMap[$key] = true;
        }
    }
} catch (Exception $e) {
    error_log('pack_list progress: ' . $e->getMessage());
}

$totalPackLines = count($allLineKeys);
$packedLineCount = 0;
foreach (array_keys($allLineKeys) as $packKey) {
    if (isset($checkedMap[$packKey])) {
        $packedLineCount++;
    }
}
$packComplete = $packProgressReady && $totalPackLines > 0 && $packedLineCount >= $totalPackLines;
if ((string)($_GET['packed'] ?? '') === '1') {
    $packDeskNotice = bakery_t('pack_list.packed_notice');
}
if ((string)($_GET['produced'] ?? '') === '1') {
    $packDeskNotice = bakery_t('pack_list.produced_saved', [
        'count' => number_format((int)($_GET['units'] ?? 0)),
        'products' => number_format((int)($_GET['products'] ?? 0)),
    ]);
} elseif ((string)($_GET['produced'] ?? '') === 'none') {
    $packDeskNotice = bakery_t('pack_list.produced_none');
}
if ((string)($_GET['counted'] ?? '') === '1') {
    $packDeskNotice = bakery_t('pack_list.count_saved', [
        'count' => number_format((int)($_GET['units'] ?? 0)),
    ]);
}
if ((string)($_GET['loads'] ?? '') === '1') {
    $packDeskNotice = bakery_t('pack_list.loads_seeded', [
        'drivers' => number_format((int)($_GET['drivers'] ?? 0)),
        'units' => number_format((int)($_GET['units'] ?? 0)),
        'short' => number_format((int)($_GET['short'] ?? 0)),
    ]);
}

$packerCountRows = [];
if ($inventoryReady && !$packForDriver) {
    try {
        $packerCountRows = bakery_pack_day_count_rows(
            $db,
            $selectedDate,
            is_array($bakerProductIds) ? $bakerProductIds : null
        );
    } catch (Throwable $e) {
        error_log('pack_list count board: ' . $e->getMessage());
    }
}
$packerCountSource = $packerCountRows[0]['source'] ?? 'demand';
$packerCountMatched = 0;
$packerCountShort = 0;
foreach ($packerCountRows as $countRow) {
    if (!empty($countRow['matches'])) {
        $packerCountMatched++;
    }
    $packerCountShort += (int)$countRow['short'];
}
$canPackerCount = !$packForDriver
    && $inventoryReady
    && function_exists('bakery_user_has_role')
    && bakery_user_has_role(['baker', 'manager', 'administrator']);

$totalCustomers = count($byCustomer);
$totalProducts = count($byProduct);
$totalMadeUnits = array_sum($producedByProduct);
$orderSourceLabel = $hasDailyOrders ? bakery_t('pack_list.daily_orders') : bakery_t('pack_list.standing_schedule');
$dateLabel = $days[$selectedDay] . ', ' . bakery_localized_date_label(new DateTimeImmutable($selectedDate), true);
$productionHref = 'production.php?' . http_build_query(bakery_ops_workflow_query(['date' => $selectedDate]));
$packPhoneFocusKeys = $isBaker
    ? bakery_pack_phone_focus_keys($viewMode, $byProduct, $byCustomer, $byRouteList)
    : [];
$packPhoneFocus = $isBaker
    ? bakery_pack_phone_focus_state($packPhoneFocusKeys, $_GET['focus'] ?? null)
    : ['current' => null, 'index' => -1, 'prev' => null, 'next' => null, 'total' => 0];
$packPhoneExtraQuery = [];
if ($pageReturnKey) {
    $packPhoneExtraQuery['return'] = $pageReturnKey;
}
if ($attentionShortfall) {
    $packPhoneExtraQuery['attention'] = 'shortfall';
}
$canOpenProductionCenter = !$isBaker && !$isDriver
    && function_exists('bakery_user_has_role')
    && bakery_user_has_role(['administrator', 'manager']);
$productionCenterHref = function_exists('bakery_ops_link_production_center')
    ? bakery_ops_link_production_center(
        date('Y-m-d', strtotime('monday this week', strtotime($selectedDate))),
        ['date' => $selectedDate],
        $pageReturnKey ?: 'pack_list'
    )
    : ('production_center.php?date=' . rawurlencode($selectedDate));
// Visible on every non-driver role: quantities are demand until a manager commits the bake.
$planUncommitted = !$isDriver && !$packForDriver && bakery_pack_plan_uncommitted($db, $selectedDate);
$unpackedLineCount = bakery_pack_unpacked_count(array_keys($allLineKeys), $checkedMap);
$workflowStages = [];
$pageExceptions = [];
// The kitchen strip and the command center are the slow manager actions
// (including Commit production plan). A driver pack list does not need them.
if (!$packForDriver) {
    try {
        require_once __DIR__ . '/includes/production_workflow_strip.php';
        $workflowStages = bakery_production_workflow_kitchen_stages($db, $selectedDate);
    } catch (Throwable $e) {
        error_log('pack_list workflow strip: ' . $e->getMessage());
    }
    try {
        $pageExceptions = bakery_ops_exceptions_for_date($db, $selectedDate, $pageReturnKey);
    } catch (Throwable $e) {
        error_log('pack_list exceptions: ' . $e->getMessage());
    }
}

require_once 'includes/header.php';
require_once 'includes/nav.php';
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/exception_desk.css'); ?>">

<style>
.pack-page {
    --pack-accent: var(--sf-primary, #1b6d41);
    --pack-accent-light: var(--sf-success-bg, #e7f5ed);
    --pack-warn: var(--sf-danger, #c0382b);
    --pack-warn-bg: var(--sf-danger-bg, #fdebea);
    --pack-ok: var(--sf-success, #1d653e);
    --pack-ok-bg: var(--sf-success-bg, #e6f5ed);
    --pack-qty-bg: var(--sf-brand, #56301d);
    --pack-border: var(--sf-border, #e1dcd9);
    max-width: 1100px;
    margin: 0 auto;
    padding: 12px 14px 24px;
    font-family: var(--sf-font-sans);
}

.pack-toolbar {
    background: #f5fbf7;
    border: 1px solid var(--pack-border);
    border-radius: 12px;
    padding: 14px 16px;
    margin-bottom: 14px;
}

.pack-toolbar__row {
    align-items: center;
    display: flex;
    flex-wrap: wrap;
    gap: 10px 14px;
    justify-content: space-between;
}

.pack-title {
    color: #56301d;
    font-size: 1.35rem;
    font-weight: 760;
    margin: 0;
}

.pack-toolbar__actions {
    align-items: center;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.pack-btn {
    appearance: none;
    background: #fff;
    border: 1px solid #cbc4bd;
    border-radius: 8px;
    color: #543829;
    cursor: pointer;
    font: inherit;
    font-size: .88rem;
    font-weight: 650;
    padding: 9px 14px;
    text-decoration: none;
}

.pack-btn:hover, .pack-btn:focus-visible {
    background: var(--pack-accent-light);
    border-color: var(--pack-accent);
    outline: none;
}

.pack-btn--primary {
    background: var(--pack-accent);
    border-color: var(--pack-accent);
    color: #fff;
}

.pack-btn--primary:hover, .pack-btn--primary:focus-visible {
    background: #6d3d24;
    color: #fff;
}

.pack-btn--active {
    background: var(--pack-accent);
    border-color: var(--pack-accent);
    color: #fff;
}

.pack-date-form {
    display: grid;
    gap: 6px;
    isolation: isolate;
    justify-items: start;
    margin-top: 12px;
    max-inline-size: 100%;
    min-inline-size: 0;
    position: relative;
    z-index: 2;
}

.pack-date-form label {
    color: #655a4f;
    font-size: .88rem;
    font-weight: 650;
}

.pack-date-form input[type="date"] {
    border: 1px solid #cbc4bd;
    border-radius: 8px;
    box-sizing: border-box;
    font: inherit;
    inline-size: min(100%, 16rem);
    max-inline-size: 100%;
    min-block-size: 44px;
    min-inline-size: 0;
    padding: 9px 12px;
}

.pack-day-shortcuts {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 10px;
}

.pack-day-btn {
    align-items: center;
    background: #f6f2e9;
    border: 1px solid #d9d4cf;
    border-radius: 999px;
    color: #684433;
    display: inline-flex;
    font-size: .78rem;
    font-weight: 650;
    justify-content: center;
    min-block-size: 44px;
    min-inline-size: 44px;
    padding: 8px 10px;
    text-decoration: none;
}

.pack-day-btn.active, .pack-day-btn:hover {
    background: var(--pack-accent);
    border-color: var(--pack-accent);
    color: #fff;
}

.pack-meta {
    color: #786a5e;
    font-size: .86rem;
    margin: 8px 0 0;
}

.pack-meta strong { color: #543829; }

.pack-source {
    background: #f6f2e9;
    border-radius: 999px;
    color: #655a4f;
    display: inline-block;
    font-size: .78rem;
    font-weight: 650;
    margin-left: 6px;
    padding: 2px 9px;
}

.pack-source--fallback {
    background: #fff4c6;
    color: #8e6004;
}

.pack-totals {
    display: grid;
    gap: 10px;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    margin-bottom: 14px;
}

.pack-total-card {
    background: #fff;
    border: 1px solid var(--pack-border);
    border-radius: 10px;
    padding: 12px 14px;
    text-align: center;
}

.pack-total-card--alert {
    background: var(--pack-warn-bg);
    border-color: #f1b8b3;
}

.pack-total-card--ok {
    background: var(--pack-ok-bg);
    border-color: #b6e0c9;
}

.pack-total-card__label {
    color: #786b5e;
    display: block;
    font-size: .76rem;
    font-weight: 650;
    letter-spacing: .03em;
    text-transform: uppercase;
}

.pack-total-card__value {
    color: #56301d;
    display: block;
    font-size: 1.65rem;
    font-weight: 800;
    line-height: 1.15;
    margin-top: 4px;
}

.pack-total-card--alert .pack-total-card__value { color: var(--pack-warn); }
.pack-total-card--ok .pack-total-card__value { color: var(--pack-ok); }

.pack-exceptions {
    background: var(--pack-warn-bg);
    border: 1px solid #f1b8b3;
    border-left: 4px solid var(--pack-warn);
    border-radius: 10px;
    margin-bottom: 14px;
    padding: 12px 14px;
}

.pack-exceptions h2 {
    color: var(--pack-warn);
    font-size: .95rem;
    margin: 0 0 8px;
}

.pack-exceptions ul {
    margin: 0;
    padding-left: 18px;
}

.pack-exceptions li {
    color: #7d2c24;
    font-size: .88rem;
    margin: 4px 0;
}

.pack-exceptions li.standing-fallback {
    color: #8e6004;
}

.pack-baker-help {
    margin-bottom: 14px;
    border: 1px solid var(--pack-border);
    border-radius: 10px;
    background: #fbf9f6;
}

.pack-baker-help > summary {
    cursor: pointer;
    padding: 12px 14px;
    color: #5a4f47;
    font-weight: 700;
}

.pack-baker-help .exception-desk { margin: 0 12px 12px; }

.pack-inventory-bar {
    background: #fff;
    border: 1px solid var(--pack-border);
    border-radius: 10px;
    margin-bottom: 14px;
    overflow: hidden;
}

.pack-inventory-bar h2 {
    background: #eef8f2;
    border-bottom: 1px solid var(--pack-border);
    color: #543829;
    font-size: .92rem;
    margin: 0;
    padding: 10px 14px;
}

.pack-inventory-table {
    border-collapse: collapse;
    font-size: .88rem;
    width: 100%;
}

.pack-inventory-table th,
.pack-inventory-table td {
    border-bottom: 1px solid #f3ede0;
    padding: 10px 12px;
    text-align: left;
}

.pack-inventory-table th {
    background: #f9fdfb;
    color: #786b5e;
    font-size: .76rem;
    text-transform: uppercase;
}

.pack-inventory-table .qty-req { font-weight: 750; }
.pack-inventory-table .qty-avail { color: #655a4f; }
.pack-inventory-table tr.shortage td { background: #fff4f4; }
.pack-inventory-table .short-badge {
    background: var(--pack-warn);
    border-radius: 999px;
    color: #fff;
    display: inline-block;
    font-size: .76rem;
    font-weight: 700;
    padding: 2px 8px;
    position: static;
}

.pack-view-toggle {
    margin-bottom: 14px;
}

.pack-view-toggle__group {
    display: flex;
    flex-wrap: wrap;
    gap: 0;
}

.pack-view-toggle__btn {
    appearance: none;
    background: #f6f2e9;
    border: 1px solid #d9d4cf;
    color: #684433;
    cursor: pointer;
    flex: 1 1 7.5rem;
    font: inherit;
    font-size: .9rem;
    font-weight: 700;
    line-height: 1.2;
    margin: 0;
    min-block-size: 44px;
    min-inline-size: 44px;
    padding: 10px 8px;
    text-align: center;
    touch-action: manipulation;
}

.pack-view-toggle__btn:first-child { border-radius: 10px 0 0 10px; }
.pack-view-toggle__btn:last-child { border-radius: 0 10px 10px 0; }
.pack-view-toggle__btn:not(:first-child) { margin-left: -1px; }
.pack-view-toggle__btn.is-active {
    background: var(--pack-accent);
    border-color: var(--pack-accent);
    color: #fff;
    position: relative;
    z-index: 1;
}

.pack-view-toggle__btn:focus-visible {
    outline: 2px solid #35231a;
    outline-offset: 2px;
    position: relative;
    z-index: 1;
}

.pack-customer-route {
    display: block;
    margin: 4px 0 0;
}

.pack-section__header--route {
    background: #395b78;
}

.pack-section__header--unassigned {
    background: #807165;
}

.pack-stop {
    border-bottom: 1px solid #eee5d4;
}

.pack-stop:last-child { border-bottom: 0; }

.pack-stop__header {
    align-items: center;
    background: #f1f9f5;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    justify-content: space-between;
    padding: 10px 14px;
}

.pack-stop__name {
    color: #543829;
    font-size: .95rem;
    font-weight: 720;
}

.pack-stop__units {
    color: #655a4f;
    font-size: .82rem;
    font-weight: 650;
}

.pack-unassigned-hint {
    color: #fff;
    font-size: .8rem;
    font-weight: 500;
    margin: 4px 0 0;
    opacity: .92;
}

.pack-section {
    background: #fff;
    border: 1px solid var(--pack-border);
    border-radius: 12px;
    margin-bottom: 14px;
    overflow: hidden;
}

.pack-section__header {
    align-items: center;
    background: var(--pack-accent);
    color: #fff;
    display: flex;
    flex-wrap: wrap;
    gap: 8px 12px;
    justify-content: space-between;
    padding: 14px 16px;
}

.pack-section__header--customer {
    background: #336895;
}

.pack-section__title {
    font-size: 1.1rem;
    font-weight: 760;
    margin: 0;
}

.pack-section__subtitle {
    font-size: .82rem;
    opacity: .9;
}

.pack-section__totals {
    align-items: center;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.pack-qty-pill {
    background: rgba(255, 255, 255, .18);
    border: 1px solid rgba(255, 255, 255, .35);
    border-radius: 999px;
    font-size: .88rem;
    font-weight: 750;
    padding: 4px 12px;
}

.pack-qty-pill--big {
    background: #fff;
    color: var(--pack-qty-bg);
    font-size: 1.15rem;
    padding: 6px 14px;
}

.pack-qty-pill--short {
    background: #ffdfdd;
    border-color: #ffb3ad;
    color: var(--pack-warn);
}

.pack-section__body { padding: 0; }

.pack-line {
    align-items: center;
    border-bottom: 1px solid #f5f1e7;
    display: flex;
    gap: 12px;
    min-height: 52px;
    padding: 10px 14px;
}

.pack-line:last-child { border-bottom: 0; }

.pack-line--checked {
    background: #f3faf6;
    opacity: .72;
}

.pack-line--checked .pack-line__label { text-decoration: line-through; }

.pack-check {
    align-items: center;
    background: #fff;
    border: 2px solid #bab1a8;
    border-radius: 8px;
    cursor: pointer;
    display: inline-flex;
    flex: 0 0 34px;
    height: 34px;
    justify-content: center;
    width: 34px;
}

.pack-check:focus-visible {
    outline: 2px solid var(--pack-accent);
    outline-offset: 2px;
}

.pack-check.is-checked {
    background: var(--pack-ok-bg);
    border-color: var(--pack-ok);
    color: var(--pack-ok);
    font-weight: 800;
}

.pack-line__main {
    flex: 1 1 auto;
    min-width: 0;
}

.pack-line__label {
    color: #543829;
    display: block;
    font-size: 1rem;
    font-weight: 650;
}

.pack-customer-link,
.pack-section__title .customer-hub-link {
    color: inherit;
    text-decoration: none;
}

.pack-customer-link:hover,
.pack-section__title .customer-hub-link:hover {
    color: #693b23;
    text-decoration: underline;
}

.pack-line__meta {
    color: #87786a;
    display: block;
    font-size: .8rem;
    margin-top: 2px;
}

.pack-line__qtywrap {
    align-items: flex-end;
    display: flex;
    flex: 0 0 auto;
    flex-direction: column;
    gap: 4px;
}

.pack-line__qty {
    background: var(--pack-qty-bg);
    border-radius: 10px;
    color: #fff;
    flex: 0 0 auto;
    font-size: 1.25rem;
    font-weight: 800;
    line-height: 1;
    min-width: 48px;
    padding: 10px 14px;
    text-align: center;
}

.pack-convert {
    color: #655a4f;
    font-size: .75rem;
    font-weight: 650;
    max-width: 16rem;
    text-align: right;
}

.pack-complete-banner {
    background: var(--pack-ok-bg);
    border: 1px solid #b6e0c9;
    border-radius: 10px;
    margin-bottom: 14px;
    padding: 12px 14px;
}

.pack-complete-banner p { margin: 0 0 8px; color: #1d653e; font-weight: 700; }

.pack-count-board {
    background: #fff;
    border: 1px solid var(--pack-border);
    border-radius: 12px;
    margin-bottom: 14px;
    padding: 14px 16px;
}
.pack-count-board h2 {
    color: #56301d;
    font-size: 1.1rem;
    margin: 0 0 6px;
}
.pack-count-board__lead {
    color: #675c51;
    font-size: .92rem;
    margin: 0 0 12px;
}
.pack-count-board__actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
}
.pack-count-table {
    border-collapse: collapse;
    width: 100%;
}
.pack-count-table th,
.pack-count-table td {
    border-bottom: 1px solid #f5f1e7;
    padding: 10px 8px;
    text-align: left;
    vertical-align: middle;
}
.pack-count-table th {
    color: #675c51;
    font-size: .78rem;
    font-weight: 700;
    letter-spacing: .02em;
    text-transform: uppercase;
}
.pack-count-table .num { text-align: right; font-variant-numeric: tabular-nums; }
.pack-count-table tr.is-match { background: #f3faf6; }
.pack-count-table tr.is-short { background: #fff7f2; }
.pack-count-status {
    border-radius: 999px;
    display: inline-block;
    font-size: .78rem;
    font-weight: 700;
    padding: 3px 10px;
}
.pack-count-status--ok { background: var(--pack-ok-bg); color: var(--pack-ok); }
.pack-count-status--short { background: #ffe7d8; color: #a04c15; }
.pack-count-status--empty { background: #f5f1e7; color: #675c51; }
.pack-count-row-actions {
    align-items: center;
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.pack-count-row-actions input[type="number"] {
    border: 1px solid var(--pack-border);
    border-radius: 8px;
    font-size: 1rem;
    max-width: 5.5rem;
    padding: 6px 8px;
}
@media (max-width: 720px) {
    .pack-count-table thead { display: none; }
    .pack-count-table tr {
        border: 1px solid var(--pack-border);
        border-radius: 10px;
        display: block;
        margin-bottom: 10px;
        padding: 8px;
    }
    .pack-count-table td {
        border: 0;
        display: flex;
        justify-content: space-between;
        gap: 10px;
        padding: 6px 4px;
    }
    .pack-count-table td::before {
        color: #675c51;
        content: attr(data-label);
        font-size: .78rem;
        font-weight: 700;
        text-transform: uppercase;
    }
    .pack-count-table .num { text-align: right; }
}

.pack-produced-banner {
    background: #fff8da;
    border: 1px solid #efd7a8;
    border-radius: 10px;
    margin-bottom: 14px;
    padding: 12px 14px;
}
.pack-produced-banner p { margin: 0 0 10px; color: #a04c15; font-weight: 700; }
.pack-plan-note {
    background: #fff8da;
    border: 1px solid #efd7a8;
    border-radius: 8px;
    color: #a04c15;
    font-size: .9rem;
    font-weight: 650;
    margin: 0 0 10px;
    padding: 8px 12px;
}
.pack-produced-banner__actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.pack-prod-warn {
    background: #fff8da;
    border: 1px solid #efd7a8;
    border-radius: 8px;
    color: #a04c15;
    font-size: .86rem;
    font-weight: 650;
    margin: 0 12px 12px;
    padding: 8px 10px;
}
.pack-prod-warn--inline { margin: 8px 0 0; }
.pack-section__header .pack-all-form { margin: 0; }

.pack-driver-product {
    border-bottom: 1px solid #f5f1e7;
}

.pack-driver-product > summary {
    align-items: center;
    cursor: pointer;
    display: flex;
    flex-wrap: wrap;
    gap: 8px 12px;
    justify-content: space-between;
    list-style: none;
    padding: 12px 14px;
}

.pack-driver-product > summary::-webkit-details-marker { display: none; }

.pack-driver-product__name {
    color: #543829;
    font-size: 1.02rem;
    font-weight: 720;
}

.pack-driver-product__hint {
    color: #87786a;
    font-size: .8rem;
}

.pack-zone-badge {
    background: #807165;
    border-radius: 4px;
    color: #fff;
    display: inline-block;
    font-size: .72rem;
    font-weight: 650;
    margin-left: 6px;
    padding: 2px 6px;
    vertical-align: middle;
}

.pack-zone-badge--ruta { background: #e87c35; }

.pack-session-note {
    color: #87786a;
    font-size: .78rem;
    margin: 0 0 14px;
    text-align: center;
}

.pack-empty {
    color: #87786a;
    font-style: italic;
    padding: 40px 20px;
    text-align: center;
}

.pack-error {
    background: var(--pack-warn-bg);
    border: 1px solid #f1b8b3;
    border-radius: 8px;
    color: var(--pack-warn);
    margin-bottom: 14px;
    padding: 12px 14px;
}

.pack-page--driver {
    max-inline-size: 100%;
}
.pack-page--driver .pack-toolbar,
.pack-page--driver .pack-day-shortcuts,
.pack-page--driver .pack-van-list {
    max-inline-size: 100%;
    min-inline-size: 0;
}
.pack-page--driver .pack-date-form {
    grid-template-columns: minmax(0, 1fr);
    justify-items: stretch;
}
.pack-page--driver .pack-date-form input[type="date"] {
    inline-size: 100%;
}
.pack-page--driver .pack-day-shortcuts {
    display: grid;
    gap: 6px;
    grid-template-columns: repeat(7, minmax(0, 1fr));
}
.pack-page--driver .pack-day-btn {
    min-inline-size: 0;
    padding-inline: 2px;
}
.pack-van-lead {
    color: #45615a;
    margin: 8px 0 0;
}
.pack-van-list {
    display: grid;
    gap: 8px;
    list-style: none;
    margin: 12px 0 0;
    padding: 0;
}
.pack-van-item {
    align-items: center;
    background: #fff;
    border: 1px solid var(--pack-border);
    border-radius: 12px;
    display: grid;
    gap: 12px;
    grid-template-columns: auto minmax(0, 1fr) auto;
    min-block-size: 44px;
    padding: 8px 12px;
}
.pack-van-item__name {
    color: #173f3c;
    font-weight: 750;
    overflow-wrap: anywhere;
}
.pack-van-item__qty {
    color: #173f3c;
    font-variant-numeric: tabular-nums;
    font-weight: 800;
}
.pack-van-check {
    accent-color: var(--pack-accent, #1a6b63);
    block-size: 1.25rem;
    inline-size: 1.25rem;
    margin: 0;
}
@media (pointer: coarse) {
    .pack-page--driver .pack-day-btn,
    .pack-page--driver .pack-van-item,
    .pack-page--driver .pack-date-form input[type="date"] {
        min-block-size: 44px;
    }
}

@media (max-width: 720px) {
    .pack-page { padding: 8px 8px 20px; }
    .pack-toolbar__row { align-items: flex-start; flex-direction: column; }
    .pack-section__header { padding: 12px; }
    .pack-total-card__value { font-size: 1.35rem; }
}
</style>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/pack_list_print.css'); ?>">

<main class="pack-page<?php echo $isBaker ? ' pack-page--baker' : ''; ?><?php echo $packDriverOnly ? ' pack-page--driver' : ''; ?>" id="packPage" data-date="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>" data-csrf="<?php echo htmlspecialchars(bakery_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
    <?php echo bakery_ops_render_return_banner($returnTarget, $attentionLabel); ?>
    <?php if ($isBaker) { bakery_kitchen_segments_render('pack', $selectedDate); } ?>
    <?php
    if ($isBaker && (int)($packPhoneFocus['total'] ?? 0) > 0) {
        echo bakery_pack_phone_focus_nav_html($packPhoneFocus, $selectedDate, $viewMode, $packPhoneExtraQuery);
    }
    ?>
    <?php if ($error): ?>
        <div class="pack-error" role="alert"><?php echo $error; ?></div>
    <?php endif; ?>
    <?php if (!empty($packDeskError)): ?>
        <div class="pack-error" role="alert"><?php echo htmlspecialchars($packDeskError, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>
    <?php if (!empty($packDeskNotice)): ?>
        <p class="exception-desk__reported" role="status"><?php echo htmlspecialchars($packDeskNotice, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>

    <div class="pack-toolbar">
        <div class="pack-toolbar__row">
            <h1 class="pack-title"><?php bakery_te('pack_list.title'); ?></h1>
            <div class="pack-toolbar__actions">
                <?php if ($canOpenProductionCenter): ?>
                    <a class="pack-btn" href="<?php echo htmlspecialchars($productionCenterHref, ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('pack_list.production_center'); ?></a>
                <?php endif; ?>
                <?php if ($isBaker): ?>
                    <?php /* Mix / Bake / Pack segments replace peer Daily Production link for bakers */ ?>
                <?php elseif (!$isDriver): ?>
                    <a class="pack-btn" href="<?php echo htmlspecialchars($productionHref, ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('pack_list.daily_production'); ?></a>
                    <a class="pack-btn" href="driver_load.php?date=<?php echo urlencode($selectedDate); ?>"><?php bakery_te('pack_list.driver_loads'); ?></a>
                <?php endif; ?>
                <?php if ($packDriverOnly): ?>
                    <?php $langSwitchVariant = 'inline'; require __DIR__ . '/includes/language_switch.php'; ?>
                <?php endif; ?>
                <?php if ($packProgressReady && !empty($allLineKeys) && !$packComplete && !$packDriverOnly): ?>
                    <form method="post" class="pack-all-form"<?php echo bakery_pack_confirm_attr(bakery_t('pack_list.pack_all_confirm', [
                        'count' => number_format($unpackedLineCount),
                    ])); ?>>
                        <?php echo bakery_csrf_field(); ?>
                        <input type="hidden" name="action" value="pack_all">
                        <input type="hidden" name="view" value="<?php echo htmlspecialchars($viewMode, ENT_QUOTES, 'UTF-8'); ?>">
                        <button type="submit" class="pack-btn" data-usage-action="pack_all"><?php bakery_te('pack_list.pack_all'); ?></button>
                    </form>
                <?php endif; ?>
                <button type="button" class="pack-btn" data-usage-action="print" onclick="window.print()"><?php bakery_te('pack_list.print'); ?></button>
            </div>
        </div>
        <?php if ($planUncommitted): ?>
            <p class="pack-plan-note" role="status"><?php bakery_te('pack_list.plan_not_committed'); ?></p>
        <?php endif; ?>
        <?php
        if (!$isBaker && function_exists('bakery_production_workflow_strip_css')) {
            echo bakery_production_workflow_strip_css();
            echo bakery_production_workflow_strip_html($workflowStages, [
                'current' => 'pack',
                'compact' => true,
                'title' => bakery_t('production_workflow.title'),
                'lead' => bakery_t('production_workflow.lead_packer'),
            ]);
        }
        ?>
        <form method="get" action="pack_list.php" class="pack-date-form">
            <input type="hidden" name="view" value="<?php echo htmlspecialchars($viewMode, ENT_QUOTES, 'UTF-8'); ?>">
            <label for="packDate"><?php bakery_te('pack_list.delivery_date'); ?></label>
            <input type="date" id="packDate" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>" onchange="this.form.submit()">
            <?php if ($pageReturnKey): ?><input type="hidden" name="return" value="<?php echo htmlspecialchars($pageReturnKey, ENT_QUOTES, 'UTF-8'); ?>"><?php endif; ?>
            <?php if ($attentionShortfall): ?><input type="hidden" name="attention" value="shortfall"><?php endif; ?>
        </form>
        <div class="pack-day-shortcuts" aria-label="<?php bakery_te('pack_list.jump_weekday'); ?>">
            <?php
            $packWeekStart = date('Y-m-d', strtotime('-' . (bakery_standing_day_from_date($selectedDate) - 1) . ' days', strtotime($selectedDate)));
            foreach (bakery_pack_list_day_chip_labels() as $dayNum => $dayChip):
                $dayDate = date('Y-m-d', strtotime($packWeekStart . ' +' . ((int)$dayNum - 1) . ' days'));
                $isActiveDay = bakery_standing_day_from_date($selectedDate) === $dayNum;
            ?>
                <a class="pack-day-btn<?php echo $isActiveDay ? ' active' : ''; ?>"
                   href="pack_list.php?date=<?php echo urlencode($dayDate); ?>&amp;view=<?php echo urlencode($viewMode); ?>">
                    <?php echo htmlspecialchars($dayChip, ENT_QUOTES, 'UTF-8'); ?>
                </a>
            <?php endforeach; ?>
        </div>
        <p class="pack-meta">
            <strong><?php echo htmlspecialchars($dateLabel, ENT_QUOTES, 'UTF-8'); ?></strong>
            <span class="pack-source<?php echo $hasDailyOrders ? '' : ' pack-source--fallback'; ?>">
                <?php echo htmlspecialchars($orderSourceLabel, ENT_QUOTES, 'UTF-8'); ?>
            </span>
        </p>
    </div>

    <?php if ($packDriverOnly): ?>
        <section class="pack-van" aria-labelledby="packVanTitle">
            <h2 id="packVanTitle"><?php bakery_te('pack_list.driver_van_title'); ?></h2>
            <p class="pack-van-lead"><?php bakery_te('pack_list.driver_van_lead'); ?></p>
            <?php
            $vanProducts = array_values($byProduct);
            usort($vanProducts, static function (array $a, array $b): int {
                return strcasecmp((string)($a['product_name'] ?? ''), (string)($b['product_name'] ?? ''));
            });
            ?>
            <?php if ($vanProducts === []): ?>
                <p class="pack-empty"><?php bakery_te('pack_list.driver_van_empty'); ?></p>
            <?php else: ?>
                <ul class="pack-van-list" id="packVanList" data-date="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php foreach ($vanProducts as $vanProduct):
                        $vanProductId = (int)($vanProduct['product_id'] ?? 0);
                        $vanName = (string)($vanProduct['product_name'] ?? '');
                        ?>
                        <li>
                            <label class="pack-van-item">
                                <input class="pack-van-check" type="checkbox" data-product="<?php echo $vanProductId; ?>">
                                <span class="pack-van-item__name"><?php echo htmlspecialchars($vanName, ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="pack-van-item__qty"><?php echo number_format((int)($vanProduct['total'] ?? 0)); ?> <span class="pack-van-item__loaded"><?php bakery_te('pack_list.driver_loaded'); ?></span></span>
                            </label>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php else: ?>
    <?php if (!empty($lineItems)): ?>
        <div class="pack-totals" aria-label="Pack totals">
            <div class="pack-total-card">
                <span class="pack-total-card__label"><?php bakery_te('pack_list.units_to_pack'); ?></span>
                <span class="pack-total-card__value"><?php echo number_format($totalUnits); ?></span>
            </div>
            <div class="pack-total-card">
                <span class="pack-total-card__label"><?php bakery_te('pack_list.customers'); ?></span>
                <span class="pack-total-card__value"><?php echo number_format($totalCustomers); ?></span>
            </div>
            <div class="pack-total-card">
                <span class="pack-total-card__label"><?php bakery_te('pack_list.products'); ?></span>
                <span class="pack-total-card__value"><?php echo number_format($totalProducts); ?></span>
            </div>
            <?php if ($inventoryReady && !$isBaker): ?>
                <div class="pack-total-card<?php echo $totalMadeUnits > 0 ? ' pack-total-card--ok' : ''; ?>">
                    <span class="pack-total-card__label"><?php bakery_te('pack_list.made_units'); ?></span>
                    <span class="pack-total-card__value"><?php echo number_format($totalMadeUnits); ?></span>
                </div>
                <div class="pack-total-card<?php echo $shortageUnits > 0 ? ' pack-total-card--alert' : ' pack-total-card--ok'; ?>">
                    <span class="pack-total-card__label"><?php bakery_te('pack_list.shortage_units'); ?></span>
                    <span class="pack-total-card__value"><?php echo number_format($shortageUnits); ?></span>
                </div>
            <?php endif; ?>
            <?php if ($packProgressReady && $totalPackLines > 0): ?>
                <div class="pack-total-card<?php echo $packComplete ? ' pack-total-card--ok' : ''; ?>">
                    <span class="pack-total-card__label"><?php bakery_te('pack_list.packed_lines'); ?></span>
                    <span class="pack-total-card__value"><?php echo number_format($packedLineCount); ?>/<?php echo number_format($totalPackLines); ?></span>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($canBackfillProduction && $missingProductionTargets !== []): ?>
            <?php
            // Before a commit these quantities are demand, not an approved bake: open Daily
            // Production first and keep "mark produced" as the quieter, confirmed action.
            $showProductionLink = $isBaker || !$isDriver;
            $productionLinkHtml = $showProductionLink
                ? '<a class="pack-btn' . ($planUncommitted ? ' pack-btn--primary' : '') . '" href="'
                    . htmlspecialchars($productionHref, ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars(bakery_t('pack_list.daily_production'), ENT_QUOTES, 'UTF-8') . '</a>'
                : '';
            $backfillDayHtml = bakery_pack_backfill_form_html(
                'backfill_day',
                $selectedDate,
                $viewMode,
                bakery_t('pack_list.mark_day_produced'),
                [
                    'button_class' => $planUncommitted ? 'pack-btn' : 'pack-btn pack-btn--primary',
                    'confirm' => bakery_t('pack_list.mark_day_produced_confirm', [
                        'count' => number_format(count($missingProductionTargets)),
                    ]),
                ]
            );
            ?>
            <div class="pack-produced-banner" role="status">
                <p><?php echo htmlspecialchars(bakery_t(
                    $planUncommitted ? 'pack_list.no_production_body_uncommitted' : 'pack_list.no_production_body',
                    ['count' => number_format(count($missingProductionTargets))]
                ), ENT_QUOTES, 'UTF-8'); ?></p>
                <div class="pack-produced-banner__actions">
                    <?php echo $planUncommitted ? $productionLinkHtml . $backfillDayHtml : $backfillDayHtml . $productionLinkHtml; ?>
                </div>
            </div>
        <?php endif; ?>
        <?php if ($packComplete): ?>
            <div class="pack-complete-banner" role="status">
                <p><?php bakery_te('pack_list.ready_to_load'); ?></p>
                <?php if (!$isBaker): ?>
                    <a class="pack-btn pack-btn--primary" href="driver_load.php?date=<?php echo urlencode($selectedDate); ?>"><?php bakery_te('pack_list.open_driver_loads'); ?></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($canPackerCount && $packerCountRows !== []): ?>
        <section class="pack-count-board" aria-label="<?php bakery_te('pack_list.count_title'); ?>">
            <h2><?php bakery_te('pack_list.count_title'); ?></h2>
            <p class="pack-count-board__lead">
                <?php
                echo htmlspecialchars(bakery_t('pack_list.count_lead', [
                    'source' => $packerCountSource === 'committed_plan'
                        ? bakery_t('pack_list.count_source_plan')
                        : bakery_t('pack_list.count_source_demand'),
                    'matched' => number_format($packerCountMatched),
                    'products' => number_format(count($packerCountRows)),
                    'short' => number_format($packerCountShort),
                ]), ENT_QUOTES, 'UTF-8');
                ?>
            </p>
            <div class="pack-count-board__actions">
                <?php
                $unmatched = max(0, count($packerCountRows) - $packerCountMatched);
                if ($unmatched > 0):
                ?>
                    <form method="post" class="pack-all-form" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode(bakery_t('pack_list.count_match_all_confirm', ['count' => number_format($unmatched)]), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>)">
                        <?php echo bakery_csrf_field(); ?>
                        <input type="hidden" name="action" value="match_all_supposed">
                        <input type="hidden" name="view" value="<?php echo htmlspecialchars($viewMode, ENT_QUOTES, 'UTF-8'); ?>">
                        <button type="submit" class="pack-btn pack-btn--primary"><?php bakery_te('pack_list.count_match_all'); ?></button>
                    </form>
                <?php endif; ?>
                <form method="post" class="pack-all-form" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode(bakery_t('pack_list.count_seed_loads_confirm'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>)">
                    <?php echo bakery_csrf_field(); ?>
                    <input type="hidden" name="action" value="seed_driver_loads">
                    <input type="hidden" name="view" value="<?php echo htmlspecialchars($viewMode, ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="submit" class="pack-btn pack-btn--primary"><?php bakery_te('pack_list.count_seed_loads'); ?></button>
                </form>
                <?php if (!$isBaker): ?>
                    <a class="pack-btn" href="driver_load.php?date=<?php echo urlencode($selectedDate); ?>"><?php bakery_te('pack_list.open_driver_loads'); ?></a>
                <?php endif; ?>
            </div>
            <div style="overflow-x:auto">
                <table class="pack-count-table">
                    <thead>
                        <tr>
                            <th><?php bakery_te('pack_list.product'); ?></th>
                            <th class="num"><?php bakery_te('pack_list.count_supposed'); ?></th>
                            <th class="num"><?php bakery_te('pack_list.available'); ?></th>
                            <th class="num"><?php bakery_te('pack_list.loaded'); ?></th>
                            <th class="num"><?php bakery_te('pack_list.covered_stock'); ?></th>
                            <th><?php bakery_te('pack_list.status'); ?></th>
                            <th><?php bakery_te('pack_list.count_actions'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($packerCountRows as $countRow):
                            $pid = (int)$countRow['product_id'];
                            $rowClass = !empty($countRow['matches']) ? 'is-match' : ((int)$countRow['short'] > 0 ? 'is-short' : '');
                            $statusClass = !empty($countRow['matches'])
                                ? 'pack-count-status--ok'
                                : ((int)$countRow['supposed'] > 0 ? 'pack-count-status--short' : 'pack-count-status--empty');
                            $statusLabel = !empty($countRow['matches'])
                                ? bakery_t('pack_list.covered')
                                : ((int)$countRow['short'] > 0
                                    ? bakery_t('pack_list.short', ['count' => number_format((int)$countRow['short'])])
                                    : bakery_t('pack_list.count_no_supposed_short'));
                            ?>
                            <tr class="<?php echo $rowClass; ?>">
                                <td data-label="<?php bakery_te('pack_list.product'); ?>">
                                    <strong><?php echo htmlspecialchars($countRow['product_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                    <?php if ($countRow['dough_type'] !== ''): ?>
                                        <div class="pack-line__meta"><?php echo htmlspecialchars($countRow['dough_type'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="num" data-label="<?php bakery_te('pack_list.count_supposed'); ?>"><?php echo number_format((int)$countRow['supposed']); ?></td>
                                <td class="num" data-label="<?php bakery_te('pack_list.available'); ?>"><?php echo number_format((int)$countRow['available']); ?></td>
                                <td class="num" data-label="<?php bakery_te('pack_list.loaded'); ?>"><?php echo number_format((int)$countRow['loaded']); ?></td>
                                <td class="num" data-label="<?php bakery_te('pack_list.covered_stock'); ?>"><?php echo number_format((int)$countRow['covered']); ?></td>
                                <td data-label="<?php bakery_te('pack_list.status'); ?>">
                                    <span class="pack-count-status <?php echo $statusClass; ?>"><?php echo htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                                </td>
                                <td data-label="<?php bakery_te('pack_list.count_actions'); ?>">
                                    <div class="pack-count-row-actions">
                                        <?php if ((int)$countRow['supposed'] > 0 && empty($countRow['matches'])): ?>
                                            <form method="post" class="pack-all-form">
                                                <?php echo bakery_csrf_field(); ?>
                                                <input type="hidden" name="action" value="match_supposed">
                                                <input type="hidden" name="view" value="<?php echo htmlspecialchars($viewMode, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="product_id" value="<?php echo $pid; ?>">
                                                <button type="submit" class="pack-btn"><?php echo htmlspecialchars(bakery_t('pack_list.count_match_one', ['count' => number_format((int)$countRow['supposed'])]), ENT_QUOTES, 'UTF-8'); ?></button>
                                            </form>
                                        <?php endif; ?>
                                        <form method="post" class="pack-all-form pack-count-row-actions">
                                            <?php echo bakery_csrf_field(); ?>
                                            <input type="hidden" name="action" value="set_on_hand">
                                            <input type="hidden" name="view" value="<?php echo htmlspecialchars($viewMode, ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="product_id" value="<?php echo $pid; ?>">
                                            <label class="sf-sr-only" for="packOnHand<?php echo $pid; ?>"><?php bakery_te('pack_list.count_on_hand_label'); ?></label>
                                            <input id="packOnHand<?php echo $pid; ?>" type="number" name="on_hand" min="0" step="1" value="<?php echo (int)$countRow['available']; ?>" inputmode="numeric">
                                            <button type="submit" class="pack-btn"><?php bakery_te('pack_list.count_save_on_hand'); ?></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <?php if (!$isBaker && !empty($exceptions)): ?>
        <section class="pack-exceptions" aria-label="Packing exceptions">
            <h2><?php echo count($shortageProducts) > 0 ? bakery_t('pack_list.attention_before_loading') : bakery_t('pack_list.notes'); ?></h2>
            <ul>
                <?php foreach ($exceptions as $ex): ?>
                    <li class="<?php echo $ex['type'] === 'standing_fallback' ? 'standing-fallback' : ''; ?>">
                        <?php echo $ex['message']; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php
    if ($isBaker && !empty($shortageProducts) && function_exists('bakery_exception_desk_render_baker')) {
        echo '<details class="pack-baker-help"><summary>' . htmlspecialchars(bakery_t('production.baker_help'), ENT_QUOTES, 'UTF-8') . '</summary>';
        bakery_exception_desk_render_baker(
            $db,
            $selectedDate,
            $shortageProducts,
            'pack_list.php?date=' . rawurlencode($selectedDate) . '&view=' . rawurlencode($viewMode)
        );
        echo '</details>';
    }
    ?>

    <?php if (!$isBaker && $inventoryReady && !empty($productTotals)): ?>
        <section class="pack-inventory-bar" aria-label="Finished goods reconciliation">
            <h2><?php bakery_te('pack_list.finished_goods'); ?></h2>
            <div style="overflow-x:auto">
                <table class="pack-inventory-table">
                    <thead>
                        <tr>
                            <th><?php bakery_te('pack_list.product'); ?></th>
                            <th><?php bakery_te('pack_list.required'); ?></th>
                            <th><?php bakery_te('pack_list.available'); ?></th>
                            <th><?php bakery_te('pack_list.loaded'); ?></th>
                            <th><?php bakery_te('pack_list.covered_stock'); ?></th>
                            <th><?php bakery_te('pack_list.produced'); ?></th>
                            <th><?php bakery_te('pack_list.status'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($byProduct as $product):
                            $pid = (int)$product['product_id'];
                            $required = (int)$product['total'];
                            $onHand = (int)($availableByProduct[$pid] ?? 0);
                            $loaded = (int)($loadedByProduct[$pid] ?? 0);
                            // Same coverage math as dashboard / Daily Run: on-hand + already loaded.
                            $covered = $onHand + $loaded;
                            $produced = $producedByProduct[$pid] ?? 0;
                            $short = max(0, $required - $covered);
                            $missingQty = (int)($missingProductionTargets[$pid] ?? 0);
                        ?>
                            <tr class="<?php echo $short > 0 ? 'shortage' : ''; ?>">
                                <td><strong><?php echo htmlspecialchars($product['product_name'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                <td class="qty-req"><?php echo number_format($required); ?></td>
                                <td class="qty-avail"><?php echo number_format($onHand); ?></td>
                                <td><?php echo number_format($loaded); ?></td>
                                <td class="qty-avail"><strong><?php echo number_format($covered); ?></strong></td>
                                <td><?php echo number_format($produced); ?></td>
                                <td>
                                    <?php if ($short > 0): ?>
                                        <span class="short-badge"><?php echo htmlspecialchars(bakery_t('pack_list.short', ['count' => number_format($short)]), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php else: ?>
                                        <?php bakery_te('pack_list.covered'); ?>
                                    <?php endif; ?>
                                    <?php if ($canBackfillProduction && $missingQty > 0): ?>
                                        <?php
                                        echo bakery_pack_backfill_form_html(
                                            'backfill_production',
                                            $selectedDate,
                                            $viewMode,
                                            bakery_t('pack_list.mark_produced_qty', ['count' => number_format($missingQty)]),
                                            [
                                                'product_id' => $pid,
                                                'button_class' => 'pack-btn',
                                                'confirm' => bakery_t('pack_list.mark_produced_confirm', [
                                                    'count' => number_format($missingQty),
                                                    'product' => (string)$product['product_name'],
                                                ]),
                                            ]
                                        );
                                        ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <?php if (empty($lineItems)): ?>
        <div class="pack-empty">
            <p><?php echo htmlspecialchars(bakery_t('pack_list.no_quantities', ['date' => $dateLabel]), ENT_QUOTES, 'UTF-8'); ?></p>
            <?php if (!$hasDailyOrders): ?>
                <p><?php bakery_te('pack_list.no_daily_orders_hint'); ?></p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <p class="pack-session-note"><?php bakery_te($packProgressReady ? 'pack_list.session_note' : 'pack_list.progress_unavailable'); ?></p>

        <form method="get" action="pack_list.php" class="pack-view-toggle">
            <?php foreach (bakery_ops_workflow_query(['date' => $selectedDate]) as $viewKey => $viewValue): ?>
                <input type="hidden" name="<?php echo htmlspecialchars((string)$viewKey, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars((string)$viewValue, ENT_QUOTES, 'UTF-8'); ?>">
            <?php endforeach; ?>
            <div class="pack-view-toggle__group" role="group" aria-label="<?php echo htmlspecialchars(bakery_t('pack_list.view_group'), ENT_QUOTES, 'UTF-8'); ?>">
                <?php foreach (['product' => 'pack_list.by_product', 'route' => 'pack_list.by_route', 'customer' => 'pack_list.by_customer'] as $mode => $modeKey): ?>
                    <button type="submit"
                            name="view"
                            value="<?php echo htmlspecialchars($mode, ENT_QUOTES, 'UTF-8'); ?>"
                            class="pack-view-toggle__btn<?php echo $viewMode === $mode ? ' is-active' : ''; ?>"
                            aria-pressed="<?php echo $viewMode === $mode ? 'true' : 'false'; ?>"><?php bakery_te($modeKey); ?></button>
                <?php endforeach; ?>
            </div>
        </form>

        <?php if ($viewMode === 'product'): ?>
            <div class="pack-screen-view">
            <?php foreach ($byProduct as $product):
                $pid = (int)$product['product_id'];
                $required = (int)$product['total'];
                $available = $inventoryReady ? (($availableByProduct[$pid] ?? 0) + ($loadedByProduct[$pid] ?? 0)) : null;
                $short = ($available !== null && $available < $required) ? ($required - $available) : 0;
                $missingQty = (int)($missingProductionTargets[$pid] ?? 0);
                $phoneFocusClass = ($isBaker && $packPhoneFocus['current'] !== null && (int)$packPhoneFocus['current'] === $pid) ? ' is-phone-focus' : '';
            ?>
                <section class="pack-section<?php echo !$isBaker && $short > 0 ? ' ops-attention-row' : ''; ?><?php echo $phoneFocusClass; ?>" id="pack-product-<?php echo $pid; ?>">
                    <header class="pack-section__header">
                        <div>
                            <h2 class="pack-section__title"><?php echo htmlspecialchars($product['product_name'], ENT_QUOTES, 'UTF-8'); ?></h2>
                            <?php if (!$isBaker): ?>
                                <?php
                                echo bakery_ops_render_row_chips($pageExceptions, [
                                    'product_id' => $pid,
                                    'flags' => $short > 0 ? ['fg_shortfall' => true] : [],
                                ], ['date' => $selectedDate, 'return' => (string)$pageReturnKey]);
                                ?>
                            <?php endif; ?>
                            <span class="pack-section__subtitle"><?php echo htmlspecialchars($product['dough_type'], ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                        <div class="pack-section__totals">
                            <span class="pack-qty-pill pack-qty-pill--big"><?php echo htmlspecialchars(bakery_t('pack_list.total', ['count' => number_format($required)]), ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php
                            $prodBreak = bakery_pack_count_breakdown($db, $pid, $required);
                            if (($prodBreak['trays'] ?? 0) > 0 || ($prodBreak['boxes'] ?? 0) > 0):
                            ?>
                                <span class="pack-qty-pill"><?php echo htmlspecialchars($prodBreak['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                            <?php if ($inventoryReady && !$isBaker): ?>
                                <span class="pack-qty-pill"><?php echo htmlspecialchars(bakery_t('pack_list.available_count', ['count' => number_format($available)]), ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php if ($short > 0): ?>
                                    <span class="pack-qty-pill pack-qty-pill--short"><?php echo htmlspecialchars(bakery_t('pack_list.short', ['count' => number_format($short)]), ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($inventoryReady): ?>
                                <span class="pack-qty-pill"><?php echo htmlspecialchars(bakery_t('pack_list.produced') . ': ' . number_format((int)($producedByProduct[$pid] ?? 0)), ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                            <?php if ($canBackfillProduction && $missingQty > 0): ?>
                                <?php
                                echo bakery_pack_backfill_form_html(
                                    'backfill_production',
                                    $selectedDate,
                                    $viewMode,
                                    bakery_t('pack_list.mark_produced_qty', ['count' => number_format($missingQty)]),
                                    [
                                        'product_id' => $pid,
                                        'confirm' => bakery_t('pack_list.mark_produced_confirm', [
                                            'count' => number_format($missingQty),
                                            'product' => (string)$product['product_name'],
                                        ]),
                                    ]
                                );
                                ?>
                            <?php endif; ?>
                        </div>
                    </header>
                    <?php if ($canBackfillProduction && $missingQty > 0): ?>
                        <p class="pack-prod-warn pack-prod-warn--inline"><?php bakery_te('pack_list.not_produced_hint'); ?></p>
                    <?php endif; ?>
                    <div class="pack-section__body">
                        <?php foreach ($product['customers'] as $line): ?>
                            <?php $lineChecked = isset($checkedMap[$line['line_key']]); ?>
                            <div class="pack-line<?php echo $lineChecked ? ' pack-line--checked' : ''; ?>" data-check-key="<?php echo htmlspecialchars($line['line_key'], ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="button" class="pack-check<?php echo $lineChecked ? ' is-checked' : ''; ?>" aria-label="<?php bakery_te('pack_list.mark_packed'); ?>" aria-pressed="<?php echo $lineChecked ? 'true' : 'false'; ?>"<?php echo $packProgressReady ? '' : ' disabled'; ?>><?php echo $lineChecked ? '✓' : ' '; ?></button>
                                <div class="pack-line__main">
                                    <span class="pack-line__label">
                                        <?php echo bakery_customer_record_link_html((int)$line['customer_id'], $line['customer_name'], $selectedDate, 'pack-customer-link'); ?>
                                        <?php if ($line['zone'] !== ''): ?>
                                            <span class="pack-zone-badge<?php echo $line['zone'] === 'Ruta Sour Flour' ? ' pack-zone-badge--ruta' : ''; ?>">
                                                <?php echo htmlspecialchars($line['zone'], ENT_QUOTES, 'UTF-8'); ?>
                                            </span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <?php echo bakery_pack_qty_html($db, $pid, (int)$line['quantity']); ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
            </div>
        <?php elseif ($viewMode === 'customer'): ?>
            <div class="pack-screen-view">
            <?php foreach ($byCustomer as $customer):
                $customerFocusId = (int)$customer['customer_id'];
                $phoneFocusClass = ($isBaker && $packPhoneFocus['current'] !== null && (int)$packPhoneFocus['current'] === $customerFocusId) ? ' is-phone-focus' : '';
            ?>
                <section class="pack-section<?php echo $phoneFocusClass; ?>" id="pack-customer-<?php echo $customerFocusId; ?>">
                    <header class="pack-section__header pack-section__header--customer">
                        <div>
                            <h2 class="pack-section__title">
                                <?php echo bakery_customer_record_link_html((int)$customer['customer_id'], $customer['customer_name'], $selectedDate, 'pack-customer-link'); ?>
                                <?php if ($customer['zone'] !== ''): ?>
                                    <span class="pack-zone-badge<?php echo $customer['zone'] === 'Ruta Sour Flour' ? ' pack-zone-badge--ruta' : ''; ?>">
                                        <?php echo htmlspecialchars($customer['zone'], ENT_QUOTES, 'UTF-8'); ?>
                                    </span>
                                <?php endif; ?>
                            </h2>
                            <p class="pack-section__subtitle pack-customer-route"><?php echo htmlspecialchars(bakery_pack_customer_route_label((string)($customer['route_name'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></p>
                            <?php if (!$isBaker): ?>
                                <?php
                                echo bakery_ops_render_row_chips($pageExceptions, [
                                    'customer_id' => (int)$customer['customer_id'],
                                    'flags' => [],
                                ], ['date' => $selectedDate, 'return' => (string)$pageReturnKey]);
                                ?>
                            <?php endif; ?>
                        </div>
                        <div class="pack-section__totals">
                            <span class="pack-qty-pill pack-qty-pill--big"><?php echo htmlspecialchars(bakery_t('pack_list.units', ['count' => number_format($customer['total'])]), ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                    </header>
                    <div class="pack-section__body">
                        <?php foreach ($customer['products'] as $line): ?>
                            <?php $lineChecked = isset($checkedMap[$line['line_key']]); ?>
                            <div class="pack-line<?php echo $lineChecked ? ' pack-line--checked' : ''; ?>" data-check-key="<?php echo htmlspecialchars($line['line_key'], ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="button" class="pack-check<?php echo $lineChecked ? ' is-checked' : ''; ?>" aria-label="<?php bakery_te('pack_list.mark_packed'); ?>" aria-pressed="<?php echo $lineChecked ? 'true' : 'false'; ?>"<?php echo $packProgressReady ? '' : ' disabled'; ?>><?php echo $lineChecked ? '✓' : ' '; ?></button>
                                <div class="pack-line__main">
                                    <span class="pack-line__label"><?php echo htmlspecialchars($line['product_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <span class="pack-line__meta"><?php echo htmlspecialchars($line['dough_type'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                                <?php echo bakery_pack_qty_html($db, (int)$line['product_id'], (int)$line['quantity']); ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
            <div class="pack-routes<?php echo $viewMode === 'route' ? '' : ' pack-routes--print-only'; ?>">
            <?php foreach ($byRouteList as $route):
                $isUnassigned = ((int)$route['driver_id'] === 0);
                $stopCount = count($route['customers']);
                $routeFocusId = (int)$route['driver_id'];
                $phoneFocusClass = ($isBaker && $packPhoneFocus['current'] !== null && (int)$packPhoneFocus['current'] === $routeFocusId) ? ' is-phone-focus' : '';
            ?>
                <section class="pack-section pack-route-sheet<?php echo $phoneFocusClass; ?>" id="pack-route-<?php echo (int)$route['driver_id']; ?>">
                    <header class="pack-section__header <?php echo $isUnassigned ? 'pack-section__header--unassigned' : 'pack-section__header--route'; ?>">
                        <div>
                            <p class="pack-print-kicker"><?php echo htmlspecialchars($dateLabel, ENT_QUOTES, 'UTF-8'); ?></p>
                            <h2 class="pack-section__title"><?php echo htmlspecialchars($route['driver_name'], ENT_QUOTES, 'UTF-8'); ?></h2>
                            <span class="pack-section__subtitle">
                                <?php echo htmlspecialchars(bakery_t('pack_list.stops', ['count' => number_format($stopCount)]), ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <?php if ($isUnassigned): ?>
                                <p class="pack-unassigned-hint"><?php bakery_te('pack_list.unassigned_hint'); ?></p>
                            <?php endif; ?>
                        </div>
                        <div class="pack-section__totals">
                            <span class="pack-qty-pill pack-qty-pill--big"><?php echo htmlspecialchars(bakery_t('pack_list.units', ['count' => number_format($route['total'])]), ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php if ($packProgressReady && !$packComplete): ?>
                                <form method="post" class="pack-all-form"<?php echo bakery_pack_confirm_attr(bakery_t('pack_list.pack_driver_confirm', [
                                    'count' => number_format(bakery_pack_unpacked_count(
                                        array_keys($lineKeysByDriver[(int)$route['driver_id']] ?? []),
                                        $checkedMap
                                    )),
                                    'driver' => (string)$route['driver_name'],
                                ])); ?>>
                                    <?php echo bakery_csrf_field(); ?>
                                    <input type="hidden" name="action" value="pack_all">
                                    <input type="hidden" name="view" value="route">
                                    <input type="hidden" name="driver_id" value="<?php echo (int)$route['driver_id']; ?>">
                                    <button type="submit" class="pack-btn" data-usage-action="pack_all"><?php bakery_te('pack_list.pack_driver'); ?></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </header>
                    <div class="pack-section__body">
                        <div class="pack-print-cols" aria-hidden="true">
                            <span class="pack-print-cols__check"></span>
                            <span class="pack-print-cols__item"><?php bakery_te('pack_list.product'); ?></span>
                            <span class="pack-print-cols__qty"><?php bakery_te('common.quantity'); ?></span>
                        </div>
                        <?php foreach (($route['product_totals'] ?? []) as $roll):
                            $rollPid = (int)$roll['product_id'];
                            $rollBreak = bakery_pack_count_breakdown($db, $rollPid, (int)$roll['quantity']);
                            $rollMissing = (int)($missingProductionTargets[$rollPid] ?? 0);
                        ?>
                            <details class="pack-driver-product">
                                <summary>
                                    <span class="pack-print-box" aria-hidden="true"></span>
                                    <div class="pack-driver-product__copy">
                                        <div class="pack-driver-product__name"><?php echo htmlspecialchars($roll['product_name'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <div class="pack-driver-product__hint"><?php echo htmlspecialchars(bakery_t('pack_list.expand_stores', ['count' => number_format(count($roll['stores']))]), ENT_QUOTES, 'UTF-8'); ?></div>
                                    </div>
                                    <div class="pack-line__qtywrap">
                                        <span class="pack-line__qty"><?php echo number_format((int)$roll['quantity']); ?></span>
                                        <?php if (($rollBreak['trays'] ?? 0) > 0 || ($rollBreak['boxes'] ?? 0) > 0): ?>
                                            <span class="pack-convert"><?php echo htmlspecialchars($rollBreak['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </summary>
                                <?php foreach ($roll['stores'] as $line): ?>
                                    <?php $lineChecked = isset($checkedMap[$line['line_key']]); ?>
                                    <div class="pack-line<?php echo $lineChecked ? ' pack-line--checked' : ''; ?>" data-check-key="<?php echo htmlspecialchars($line['line_key'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <button type="button" class="pack-check<?php echo $lineChecked ? ' is-checked' : ''; ?>" aria-label="<?php bakery_te('pack_list.mark_packed'); ?>" aria-pressed="<?php echo $lineChecked ? 'true' : 'false'; ?>"<?php echo $packProgressReady ? '' : ' disabled'; ?>><?php echo $lineChecked ? '✓' : ' '; ?></button>
                                        <div class="pack-line__main">
                                            <span class="pack-line__label">
                                                <?php echo bakery_customer_record_link_html((int)$line['customer_id'], $line['customer_name'], $selectedDate, 'pack-customer-link'); ?>
                                                <?php if ($line['zone'] !== ''): ?>
                                                    <span class="pack-zone-badge<?php echo $line['zone'] === 'Ruta Sour Flour' ? ' pack-zone-badge--ruta' : ''; ?>">
                                                        <?php echo htmlspecialchars($line['zone'], ENT_QUOTES, 'UTF-8'); ?>
                                                    </span>
                                                <?php endif; ?>
                                            </span>
                                        </div>
                                        <?php echo bakery_pack_qty_html($db, $rollPid, (int)$line['quantity']); ?>
                                    </div>
                                <?php endforeach; ?>
                                <?php if ($canBackfillProduction && $rollMissing > 0): ?>
                                    <div class="pack-prod-warn pack-prod-warn--inline">
                                        <?php bakery_te('pack_list.not_produced_hint'); ?>
                                        <?php
                                        echo bakery_pack_backfill_form_html(
                                            'backfill_production',
                                            $selectedDate,
                                            $viewMode,
                                            bakery_t('pack_list.mark_produced_qty', ['count' => number_format($rollMissing)]),
                                            [
                                                'product_id' => $rollPid,
                                                'confirm' => bakery_t('pack_list.mark_produced_confirm', [
                                                    'count' => number_format($rollMissing),
                                                    'product' => (string)$roll['product_name'],
                                                ]),
                                            ]
                                        );
                                        ?>
                                    </div>
                                <?php endif; ?>
                            </details>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
            </div>
    <?php endif; ?>
    <?php endif; ?>
</main>

<script>
(function () {
    var root = document.getElementById('packPage');
    if (!root) return;

    var dateKey = root.getAttribute('data-date') || 'unknown';
    var csrf = root.getAttribute('data-csrf') || '';
    var van = document.getElementById('packVanList');
    if (van && window.localStorage) {
        var storeKey = 'bakeryPackVanLoaded:' + (van.getAttribute('data-date') || dateKey);
        var saved = {};
        try {
            saved = JSON.parse(window.localStorage.getItem(storeKey) || '{}') || {};
        } catch (vanReadError) {
            saved = {};
        }
        van.querySelectorAll('.pack-van-check').forEach(function (box) {
            var id = box.getAttribute('data-product') || '';
            box.checked = saved[id] === true;
            box.addEventListener('change', function () {
                saved[id] = box.checked;
                try {
                    window.localStorage.setItem(storeKey, JSON.stringify(saved));
                } catch (vanWriteError) {}
            });
        });
    }
    // Check-offs persist server-side per date; initial state is rendered by PHP.
    var pending = {};

    function openPackSheetsForPrint() {
        root.querySelectorAll('.pack-driver-product').forEach(function (el) {
            if (!el.open) {
                el.setAttribute('data-print-closed', '1');
                el.open = true;
            }
        });
    }

    function closePackSheetsAfterPrint() {
        root.querySelectorAll('.pack-driver-product[data-print-closed]').forEach(function (el) {
            el.open = false;
            el.removeAttribute('data-print-closed');
        });
    }

    window.addEventListener('beforeprint', openPackSheetsForPrint);
    window.addEventListener('afterprint', closePackSheetsAfterPrint);

    root.querySelectorAll('.pack-line[data-check-key]').forEach(function (line) {
        var key = line.getAttribute('data-check-key');
        var btn = line.querySelector('.pack-check');
        if (!btn || !key) return;

        function apply(checked) {
            btn.classList.toggle('is-checked', checked);
            btn.setAttribute('aria-pressed', checked ? 'true' : 'false');
            btn.textContent = checked ? '\u2713' : ' ';
            line.classList.toggle('pack-line--checked', checked);
        }

        btn.addEventListener('click', function () {
            if (pending[key]) return;
            var checked = btn.getAttribute('aria-pressed') !== 'true';
            apply(checked);
            pending[key] = true;

            var body = 'action=toggle_pack_check&date=' + encodeURIComponent(dateKey)
                + '&line_key=' + encodeURIComponent(key)
                + '&checked=' + (checked ? '1' : '0')
                + '&csrf_token=' + encodeURIComponent(csrf);

            fetch('pack_list.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'Accept': 'application/json'
                },
                body: body
            })
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (!data || !data.success) {
                        apply(!checked);
                    }
                })
                .catch(function () {
                    apply(!checked);
                })
                .finally(function () {
                    delete pending[key];
                });
        });
    });
})();
</script>

<?php require_once 'includes/footer.php'; ?>
