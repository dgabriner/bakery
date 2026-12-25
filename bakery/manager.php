<?php
/**
 * Manager Mode — one dated workspace for overseeing orders, routes, drivers,
 * and the operational handoff that follows delivery.
 */
define('ACCESS_ALLOWED', true);

require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/dashboard_command_center.php';
require_once 'includes/daily_run.php';
require_once 'includes/operational_exceptions.php';
require_once 'includes/manager_mode.php';
require_once 'includes/manager_phone.php';
require_once 'includes/exception_workshop.php';
require_once 'includes/exception_desk.php';
require_once 'includes/stop_closeout.php';
require_once 'includes/demand_review.php';
require_once 'includes/operational_timeline.php';
require_once 'includes/staging_live_approval.php';
require_once 'includes/hosted_migration_approval.php';

if (!function_exists('bakery_staging_live_relax_067_kind_stop')) {
    /**
     * Staging may still have an older compare that treats 067's ENUM widen as Stop.
     */
    function bakery_staging_live_relax_067_kind_stop(array $board): array
    {
        $compare = is_array($board['compare'] ?? null) ? $board['compare'] : [];
        $keep = static function (array $board): array {
            if (function_exists('bakery_staging_live_board_with_next')) {
                return bakery_staging_live_board_with_next($board);
            }
            $compare = is_array($board['compare'] ?? null) ? $board['compare'] : [];
            $state = (string)($compare['state'] ?? 'unknown');
            $canMigrate = $state === 'live_behind' && is_array($board['recommended'] ?? null) && empty($board['stale_after_apply']);
            $board['next'] = bakery_staging_live_next_step(
                $state,
                $canMigrate,
                bakery_hosted_migration_succeeded($board['migration_status'] ?? null),
                (string)($compare['reason'] ?? ''),
                !empty($board['stale_after_apply'])
            );
            return $board;
        };
        if ((string)($compare['state'] ?? '') !== 'discrepancy' || !empty($compare['unexpected_database'])) {
            return $keep($board);
        }
        $mismatches = array_values(array_map('strval', (array)($compare['mismatches'] ?? [])));
        foreach ((array)($compare['extra_on_live'] ?? []) as $name) {
            if (strpos((string)$name, 'index:') !== 0) {
                return $keep($board);
            }
        }
        $allowed071 = ['sfb_offerings.kind', 'sfb_offering_purchases.paid_with'];
        $ids = array_map('strval', (array)($compare['staging_only_migrations'] ?? []));
        $enumOk = $mismatches !== [];
        foreach ($mismatches as $name) {
            if (!in_array((string)$name, $allowed071, true)) {
                $enumOk = false;
                break;
            }
        }
        $relax071 = $enumOk && in_array('071_bread_education_purchase_home', $ids, true);
        $relax067 = $mismatches === ['sfb_offerings.kind']
            && in_array('067_bread_education_offerings_v2', $ids, true);
        if (!$relax071 && !$relax067) {
            return $keep($board);
        }
        $compare['mismatches'] = [];
        $compare['state'] = 'live_behind';
        $board['compare'] = $compare;
        $candidates = is_array($board['candidates'] ?? null) ? $board['candidates'] : [];
        $recommendedAll = bakery_staging_live_recommended_migrations($compare, $candidates);
        $board['recommended_all'] = $recommendedAll;
        $board['recommended'] = $recommendedAll[0] ?? null;
        return $keep($board);
    }
}

if (bakery_staging_live_approval_available()) {
    define('BAKERY_SKIP_CLIENT_REFRESH', true);
}

if (defined('IS_STAGING') && IS_STAGING && (string)($_GET['live_status'] ?? '') === '1') {
    if (function_exists('bakery_user_has_role') && !bakery_user_has_role(['administrator', 'manager'])) {
        http_response_code(403);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    echo json_encode(bakery_staging_live_status(false, true) ?: ['status' => 'unavailable', 'message' => 'Live status is temporarily unavailable.']);
    exit;
}
if (defined('IS_STAGING') && IS_STAGING && (string)($_GET['migration_status'] ?? '') === '1') {
    if (function_exists('bakery_user_has_role') && !bakery_user_has_role(['administrator'])) { http_response_code(403); exit; }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store, max-age=0');
    echo json_encode(bakery_hosted_migration_status(false, true) ?: ['status' => 'unavailable', 'message' => 'Live migration status is temporarily unavailable.']); exit;
}
if (defined('IS_STAGING') && IS_STAGING && (string)($_GET['live_history_files'] ?? '') === '1') {
    if (!bakery_staging_live_approval_available()) { http_response_code(403); exit; }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store, max-age=0');
    $historyFiles = bakery_staging_live_history_event_files((string)($_GET['id'] ?? ''));
    if ($historyFiles === null) { http_response_code(404); }
    echo json_encode($historyFiles ?? ['kind' => '', 'rows' => []], JSON_UNESCAPED_SLASHES); exit;
}
if (defined('IS_STAGING') && IS_STAGING && (string)($_GET['schema_compare'] ?? '') === '1') {
    bakery_hosted_live_schema_cache_clear();
}

$today = date('Y-m-d');
$selectedDate = trim((string)($_GET['date'] ?? $today));
$dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate);
if (!$dateObject || $dateObject->format('Y-m-d') !== $selectedDate) {
    $selectedDate = $today;
    $dateObject = new DateTimeImmutable('today');
}

$previousDate = $dateObject->modify('-1 day')->format('Y-m-d');
$nextDate = $dateObject->modify('+1 day')->format('Y-m-d');
$dateDisplay = $dateObject->format('l, F j, Y');
$page_title = bakery_t('page.manager');

// Personalizar saves a browser cookie and returns to the same date and view.
// It writes no database row; the cookie only hides, folds or picks a tab.
if (bakery_manager_card_prefs_handle_request($selectedDate)) {
    exit;
}

$commandCenter = null;
$dailyRun = null;
$managerError = null;
$stageByKey = [];
$exceptions = [];
$driverRows = [];
$managerNotice = null;
$assignableManagers = [];
$routePlan = [];
$recoveryCases = [];
$untriagedFailedStops = [];
$productionRows = [];
$productionSummary = [
    'demand' => 0,
    'target' => 0,
    'produced' => 0,
    'remaining' => 0,
    'planned_products' => 0,
    'has_daily' => false,
    'plan_available' => false,
    'inventory_available' => false,
];
$packingSummary = [
    'required_lines' => 0,
    'checked_lines' => 0,
    'required_units' => 0,
    'checked_units' => 0,
    'percent' => 0,
    'tracking_available' => false,
    'last_checked_at' => null,
    'last_checked_by' => '',
];
$packingProducts = [];
$bakerRows = [];
$bakerAuditAvailable = false;
$bakerActivityAvailable = false;
$workflowEvents = [];

$managerIsGet = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST';
if ($managerIsGet) {
    if (function_exists('bakery_csrf_token')) {
        bakery_csrf_token();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}
if (function_exists('bakery_demand_review_memo_enable')) {
    bakery_demand_review_memo_enable();
}

try {
    // One day-state per request: Daily Run is built once and carries the command
    // center, so the page and Daily Run read the same numbers. The POST block
    // below switches the memo off before any mutation.
    bakery_daily_run_memo_enable();
    try {
        $dailyRun = bakery_daily_run_build($db, $selectedDate);
    } catch (Throwable $e) {
        error_log('manager daily run: ' . $e->getMessage());
        $dailyRun = null;
        $managerError = bakery_dashboard_safe_error_message($e);
    }
    $commandCenter = bakery_daily_run_command_center($db, $selectedDate, $dailyRun);
    foreach ($commandCenter['stages'] as $stage) {
        $stageByKey[(string)($stage['key'] ?? '')] = $stage;
    }
    $exceptions = bakery_ops_enrich_exceptions($commandCenter['exceptions'] ?? [], $selectedDate, 'manager');
    $exceptions = bakery_manager_enrich_exception_work($db, $exceptions, $selectedDate);
    $assignableManagers = bakery_manager_assignable_users($db);
    $routePlan = bakery_manager_route_plan($db, $selectedDate);
    $recoveryCases = bakery_delivery_recovery_cases_for_date($db, $selectedDate);
    $untriagedFailedStops = bakery_delivery_recovery_untriaged_failed_stops($db, $selectedDate);
} catch (Throwable $e) {
    error_log('manager workspace: ' . $e->getMessage());
    $managerError = bakery_dashboard_safe_error_message($e);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('bakery_demand_review_memo_disable')) {
        bakery_demand_review_memo_disable();
    }
    try {
        // Mutations below must never read a day-state built before they ran.
        bakery_daily_run_memo_disable();
        bakery_require_csrf();
        $mutation = (string)($_POST['manager_mutation'] ?? '');
        $liveQueuedKind = '';
        if ($mutation === 'approve_live') {
            $liveFiles = bakery_staging_live_approval_submit();
            if ((string)($liveFiles['status'] ?? '') === 'already_current') {
                $managerNotice = 'Live already matches Staging. No files were sent.';
            } elseif ((string)($liveFiles['export_mode'] ?? '') === 'diff') {
                $managerNotice = 'Queued ' . (int)($liveFiles['changed_file_count'] ?? 0) . ' changed file(s) for Live. The worker usually picks this up within a minute.';
            } else {
                $managerNotice = 'Live promotion queued. Live copies only files that differ. The worker usually picks this up within a minute.';
            }
            $liveQueuedKind = 'files';
        } elseif ($mutation === 'approve_migration_live') {
            $postedMigration = basename(trim((string)($_POST['migration_file'] ?? '')));
            try {
                $migration = bakery_hosted_migration_approve_recommended($db, $postedMigration);
            } catch (RuntimeException $e) {
                $fallbackFile = '';
                if ($postedMigration !== '' && function_exists('bakery_hosted_migration_candidates')) {
                    foreach (bakery_hosted_migration_candidates() as $candidate) {
                        if (!empty($candidate['safe']) && hash_equals((string)($candidate['file'] ?? ''), $postedMigration)) {
                            $fallbackFile = $postedMigration;
                            break;
                        }
                    }
                }
                if ($fallbackFile === '' || !function_exists('bakery_hosted_migration_approve')) {
                    throw $e;
                }
                $migration = bakery_hosted_migration_approve($fallbackFile);
            }
            $managerNotice = 'Live database migration ' . $migration['migration_id'] . ' queued. It will run separately after a fresh backup.';
            $liveQueuedKind = 'database';
        } elseif (in_array($mutation, ['phone_move', 'phone_qty', 'phone_skip', 'phone_unskip', 'phone_cod_turnin'], true)) {
            $managerNotice = bakery_manager_phone_handle_post($db, $selectedDate, $_POST);
        } elseif ($mutation === 'exception_work') {
            $workKey = (string)($_POST['work_key'] ?? '');
            $matched = null;
            foreach ($exceptions as $exception) {
                if (hash_equals((string)($exception['work_key'] ?? ''), $workKey)) {
                    $matched = $exception;
                    break;
                }
            }
            if ($matched === null) {
                throw new RuntimeException('That exception is no longer in the current operating-day queue.');
            }
            bakery_manager_exception_save($db, $matched, $selectedDate, $_POST);
            $managerNotice = !empty($_POST['complete']) ? 'Exception work marked complete.' : 'Exception work saved.';
        } elseif (function_exists('bakery_exception_workshop_handle_post')
            && bakery_exception_workshop_handle_post($db, $selectedDate, $exceptions, $_POST)) {
            // Workshop mutations redirect on success.
        } elseif ($mutation === 'recovery_report') {
            bakery_delivery_recovery_report_failure($db, (int)($_POST['assignment_id'] ?? 0), $_POST);
            $managerNotice = 'Failed stop added to the recovery board.';
        } elseif ($mutation === 'restore_standing_stops') {
            require_once __DIR__ . '/includes/driver_assignment_actions.php';
            $restored = bakery_driver_assignment_action_sync_driver_route($db, [
                'driver_id' => (int)($_POST['driver_id'] ?? 0),
                'delivery_date' => $selectedDate,
            ]);
            $managerNotice = (string)($restored['message'] ?? '');
        } elseif (in_array($mutation, ['stop_closeout_deliver', 'stop_closeout_fail', 'stop_closeout_carry', 'stop_closeout_undo_carry'], true)) {
            $managerNotice = bakery_stop_closeout_handle_post($db, $_POST);
        } elseif ($mutation === 'recovery_action') {
            $recoveryAction = (string)($_POST['recovery_action'] ?? '');
            bakery_delivery_recovery_apply($db, (int)($_POST['case_id'] ?? 0), $recoveryAction, $_POST);
            if ($recoveryAction === 'text_customer') {
                $managerNotice = (string)bakery_t('exception_desk.text_customer_done', [], 'Customer text recorded through Command Center send.');
            } elseif ($recoveryAction === 'create_credit') {
                $managerNotice = (string)bakery_t('exception_desk.create_credit_done', [], 'Credit review queued in Service Issues.');
            } else {
                $managerNotice = 'Delivery recovery updated.';
            }
        }
        if ($managerNotice !== null) {
            $redirectView = bakery_manager_phone_view((string)($_POST['view'] ?? $_GET['view'] ?? 'today'));
            $queuedQs = $liveQueuedKind !== '' ? '&live_queued=' . rawurlencode($liveQueuedKind) : '';
            // Stop close-out on an older day: come back to that day, not yesterday.
            $closeoutBack = (int)($_POST['closeout_back'] ?? 0);
            if ($closeoutBack > 1 && $closeoutBack <= 31) {
                $queuedQs .= '&closeout_back=' . $closeoutBack . '#closeout-back-' . $closeoutBack;
            }
            header('Location: ' . BASE_URL . 'manager.php?date=' . rawurlencode($selectedDate) . '&view=' . rawurlencode($redirectView) . '&notice=' . rawurlencode($managerNotice) . $queuedQs);
            exit;
        }
    } catch (Throwable $e) {
        error_log('manager mutation: ' . $e->getMessage());
        $managerError = $e->getMessage();
    }
}

if (!empty($_GET['notice'])) {
    $managerNotice = substr(trim((string)$_GET['notice']), 0, 500);
} elseif (!empty($_GET['msg'])) {
    $managerNotice = substr(trim((string)$_GET['msg']), 0, 500);
}

// Command-center cells keep their state (ready, empty or unavailable), so the
// phone can show a dash for "not available" instead of 0.
$metricCells = [];
foreach ([
    'daily_orders' => ['demand', 'daily_orders'],
    'missing_daily' => ['demand', 'missing_daily'],
    'unassigned' => ['delivery', 'unassigned'],
    'pending' => ['delivery', 'pending'],
    'in_transit' => ['delivery', 'in_transit'],
    'delivered' => ['delivery', 'delivered'],
    'failed' => ['delivery', 'failed'],
    'routes_open' => ['load', 'routes_open'],
] as $cellKey => [$cellStage, $cellMetric]) {
    $metricCells[$cellKey] = bakery_manager_phone_metric_cell($stageByKey, $cellStage, $cellMetric);
}

// The administrator desktop keeps its current whole numbers until P8 retires
// those tiles. The phone reads $metricCells and its own stop rows instead.
$dailyOrders = (int)($metricCells['daily_orders']['value'] ?? 0);
$missingDaily = (int)($metricCells['missing_daily']['value'] ?? 0);
$unassigned = (int)($metricCells['unassigned']['value'] ?? 0);
$pending = (int)($metricCells['pending']['value'] ?? 0);
$inTransit = (int)($metricCells['in_transit']['value'] ?? 0);
$delivered = (int)($metricCells['delivered']['value'] ?? 0);
$failed = (int)($metricCells['failed']['value'] ?? 0);
$routesOpen = $metricCells['routes_open']['value'];
$assignedStops = max(0, $dailyOrders - $unassigned);

try {
    $drivers = function_exists('bakery_get_drivers') ? bakery_get_drivers($db, false) : [];
    $assignmentCounts = [];
    if (table_exists($db, 'daily_order_assignments')) {
        $assignmentStmt = $db->prepare("\n            SELECT driver_id,\n                   COUNT(*) AS stop_count,\n                   COALESCE(SUM(CASE WHEN COALESCE(delivery_status, 'pending') = 'pending' THEN 1 ELSE 0 END), 0) AS pending_count,\n                   COALESCE(SUM(CASE WHEN delivery_status = 'in_transit' THEN 1 ELSE 0 END), 0) AS in_transit_count,\n                   COALESCE(SUM(CASE WHEN delivery_status = 'delivered' THEN 1 ELSE 0 END), 0) AS delivered_count,\n                   COALESCE(SUM(CASE WHEN delivery_status = 'failed' THEN 1 ELSE 0 END), 0) AS failed_count\n            FROM daily_order_assignments\n            WHERE delivery_date = ?\n            GROUP BY driver_id\n        ");
        $assignmentStmt->execute([$selectedDate]);
        foreach ($assignmentStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $assignmentCounts[(int)$row['driver_id']] = $row;
        }
    }

    // An archived driver who still holds stops that day stays on the board,
    // flagged, so those stops are never out of sight (they need a person).
    $activeIds = [];
    foreach ($drivers as $driver) {
        $activeIds[(int)($driver['id'] ?? 0)] = true;
    }
    if (array_diff_key($assignmentCounts, $activeIds) !== [] && function_exists('bakery_get_drivers')) {
        foreach (bakery_get_drivers($db, true) as $driver) {
            $driverId = (int)($driver['id'] ?? 0);
            if (!isset($activeIds[$driverId]) && isset($assignmentCounts[$driverId])) {
                $driver['archived'] = 1;
                $drivers[] = $driver;
            }
        }
    }
    foreach ($drivers as $driver) {
        $driverId = (int)($driver['id'] ?? 0);
        if ($driverId <= 0) {
            continue;
        }
        $counts = $assignmentCounts[$driverId] ?? [];
        $driverRows[] = [
            'id' => $driverId,
            'name' => (string)($driver['name'] ?? ('Driver #' . $driverId)),
            'stops' => (int)($counts['stop_count'] ?? 0),
            'pending' => (int)($counts['pending_count'] ?? 0),
            'in_transit' => (int)($counts['in_transit_count'] ?? 0),
            'delivered' => (int)($counts['delivered_count'] ?? 0),
            'failed' => (int)($counts['failed_count'] ?? 0),
            'archived' => (int)($driver['archived'] ?? 0) === 1,
        ];
    }
} catch (Throwable $e) {
    error_log('manager driver board: ' . $e->getMessage());
    if ($managerError === null) {
        $managerError = 'Driver board unavailable. Other operating-day controls remain available.';
    }
}

// What changed since 6 PM yesterday: order and route events only (the
// stream of delivery confirmations is left out), newest first.
$recentSince = date('Y-m-d 18:00:00', strtotime('-1 day'));
$recentChanges = [];
$recentChangeCount = 0;
if (function_exists('bakery_operational_events_ready') && bakery_operational_events_ready($db)
    && function_exists('bakery_operational_timeline_from_events')) {
    try {
        $quiet = defined('BAKERY_OP_DELIVERY_COMPLETED') ? [BAKERY_OP_DELIVERY_COMPLETED] : [];
        foreach (bakery_operational_timeline_from_events($db, ['since' => $recentSince, 'sql_limit' => 200]) as $entry) {
            if (!in_array((string)($entry['category'] ?? ''), ['demand', 'delivery'], true)
                || in_array((string)($entry['event_type'] ?? ''), $quiet, true)) {
                continue;
            }
            $recentChangeCount++;
            if (count($recentChanges) < 6) {
                $recentChanges[] = $entry;
            }
        }
    } catch (Throwable $e) {
        error_log('manager recent changes: ' . $e->getMessage());
    }
}

$routeStopLimit = 0;
if (is_file(__DIR__ . '/includes/route_load.php')) {
    require_once __DIR__ . '/includes/route_load.php';
    if (function_exists('bakery_route_load_settings')) {
        try {
            $routeStopLimit = (int)(bakery_route_load_settings($db)['max_stops'] ?? 0);
        } catch (Throwable $e) {
            $routeStopLimit = 0;
        }
    }
}
$driversWithWork = count(array_filter($driverRows, static function (array $row): bool {
    return $row['stops'] > 0;
}));
$routeRestoreByDriver = [];
if (function_exists('bakery_route_missing_standing_by_driver')) {
    foreach (bakery_route_missing_standing_by_driver($db, $selectedDate) as $restoreGroup) {
        $routeRestoreByDriver[(int)$restoreGroup['driver_id']] = $restoreGroup;
    }
}

// Recording state per step, decided by whether a ledger row exists for the
// date (production movement, pack check, driver load), never by its value.
$recording = bakery_manager_phone_recording($db, $selectedDate);

/*
 * Production and packing stay read-only here. One helper builds made, packed
 * and the bake target for the date: the committed plan, otherwise live demand
 * (never saved drafts). Both the phone Kitchen and the administrator desktop
 * read it, without a second operational state or a second way to post inventory.
 */
$kitchenState = bakery_production_kitchen_state($db, $selectedDate);
$productionRows = $kitchenState['production_rows'];
$productionSummary = $kitchenState['production_summary'] + ['recording' => $recording['production']];
$packingProducts = $kitchenState['packing_products'];
$packingSummary = $kitchenState['packing_summary'] + ['recording' => $recording['pack']];
if ($kitchenState['errors']['production'] !== null && $managerError === null) {
    $managerError = 'Production handoff data is unavailable. Open Daily Production for the current bake sheet.';
}

/* Managers can see baker workflow use without exposing the broader administrator-only login history. */
try {
    $bakerAuditAvailable = bakery_login_audit_ready($db);
    $bakerActivityAvailable = $bakerAuditAvailable && bakery_login_audit_activity_ready($db);
    if ($bakerAuditAvailable) {
        $bakerStmt = $db->prepare(
            "SELECT u.id, u.display_name,
                    MAX(CASE WHEN la.outcome = 'success' THEN la.login_at END) AS last_login_at,
                    MAX(CASE WHEN la.outcome = 'success' THEN la.last_seen_at END) AS last_seen_at,
                    MAX(CASE WHEN la.outcome = 'success' AND DATE(la.login_at) = ? THEN la.login_at END) AS date_login_at,
                    MAX(CASE WHEN la.outcome = 'success' AND la.logout_at IS NULL
                              AND la.last_seen_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
                        THEN 1 ELSE 0 END) AS is_active
             FROM users u
             JOIN roles r ON r.id = u.role_id
             LEFT JOIN login_audit la ON la.user_id = u.id
             WHERE r.slug = 'baker' AND u.is_active = 1
             GROUP BY u.id, u.display_name
             ORDER BY u.display_name"
        );
        $bakerStmt->execute([$selectedDate]);
        foreach ($bakerStmt->fetchAll(PDO::FETCH_ASSOC) as $baker) {
            $bakerRows[(int)$baker['id']] = [
                'id' => (int)$baker['id'],
                'display_name' => (string)$baker['display_name'],
                'last_login_at' => $baker['last_login_at'],
                'last_seen_at' => $baker['last_seen_at'],
                'date_login_at' => $baker['date_login_at'],
                'is_active' => !empty($baker['is_active']),
                'last_opened_at' => null,
                'last_opened_label' => '',
            ];
        }

        if ($bakerActivityAvailable && $bakerRows) {
            $bakerIds = array_keys($bakerRows);
            $placeholders = implode(',', array_fill(0, count($bakerIds), '?'));
            $activityStmt = $db->prepare(
                "SELECT la.user_id, laa.occurred_at, laa.page_path, laa.page_title
                 FROM login_audit_activity laa
                 JOIN login_audit la ON la.id = laa.login_audit_id
                 JOIN (
                     SELECT la2.user_id, MAX(laa2.occurred_at) AS latest_at
                     FROM login_audit_activity laa2
                     JOIN login_audit la2 ON la2.id = laa2.login_audit_id
                     WHERE la2.user_id IN ({$placeholders})
                       AND (laa2.page_path LIKE '%production.php%' OR laa2.page_path LIKE '%pack_list.php%' OR laa2.page_path LIKE '%baker_day.php%')
                     GROUP BY la2.user_id
                 ) latest ON latest.user_id = la.user_id AND latest.latest_at = laa.occurred_at
                 WHERE la.user_id IN ({$placeholders})
                   AND (laa.page_path LIKE '%production.php%' OR laa.page_path LIKE '%pack_list.php%' OR laa.page_path LIKE '%baker_day.php%')
                 ORDER BY laa.occurred_at DESC"
            );
            $activityStmt->execute(array_merge($bakerIds, $bakerIds));
            foreach ($activityStmt->fetchAll(PDO::FETCH_ASSOC) as $activity) {
                $bakerId = (int)$activity['user_id'];
                if (!isset($bakerRows[$bakerId]) || $bakerRows[$bakerId]['last_opened_at'] !== null) {
                    continue;
                }
                $path = (string)($activity['page_path'] ?? '');
                $bakerRows[$bakerId]['last_opened_at'] = (string)$activity['occurred_at'];
                if (strpos($path, 'baker_day.php') !== false) {
                    $bakerRows[$bakerId]['last_opened_label'] = bakery_t('nav.baker_day');
                } elseif (strpos($path, 'pack_list.php') !== false) {
                    $bakerRows[$bakerId]['last_opened_label'] = bakery_t('nav.item.pack_list');
                } else {
                    $bakerRows[$bakerId]['last_opened_label'] = bakery_t('nav.item.production');
                }
            }
        }
        $bakerRows = array_values($bakerRows);
    }
} catch (Throwable $e) {
    error_log('manager baker activity: ' . $e->getMessage());
    $bakerRows = [];
}

$exceptionState = static function (string $severity): string {
    return in_array($severity, ['critical', 'warning', 'info'], true) ? $severity : 'warning';
};

$operatingToday = bakery_operating_today($db, $selectedDate);
$alarmSplit = bakery_operating_split_alarms($db, $exceptions, $operatingToday);
$exceptions = $alarmSplit['red'];
$operatingQuiet = $alarmSplit['quiet'];

// F04: an administrator's focused mode (Production, Delivery) does not draw a
// link to a screen it would refuse. Every other role, and Full mode, is unchanged.
$managerLinkOk = static function (string $href): bool {
    return !function_exists('bakery_manager_phone_link_ok') || bakery_manager_phone_link_ok($href);
};
foreach ($exceptions as $exceptionIndex => $exceptionRow) {
    if (is_array($exceptionRow) && (string)($exceptionRow['href'] ?? '') !== '' && !$managerLinkOk((string)$exceptionRow['href'])) {
        $exceptions[$exceptionIndex]['href'] = '';
    }
}

// Both roles render the same registry-driven cards (bakery_manager_card_registry).
// bakery_manager_is_phone_workspace() decides only the nav shell; viewers without
// the manager nav get the four tabs in the page.
$phoneCtx = bakery_manager_phone_build($db, [
    'date' => $selectedDate,
    'previousDate' => $previousDate,
    'nextDate' => $nextDate,
    'today' => $today,
    'dateDisplay' => $dateDisplay,
    // Nullable: an unavailable count must not become the no-orders step.
    'dailyOrders' => $metricCells['daily_orders']['value'],
    'missingDaily' => $missingDaily,
    'cells' => $metricCells,
    'recording' => $recording,
    'unassigned' => $unassigned,
    'pending' => $pending,
    'inTransit' => $inTransit,
    'delivered' => $delivered,
    'failed' => $failed,
    'assignedStops' => $assignedStops,
    'driversWithWork' => $driversWithWork,
    'routesOpen' => $routesOpen,
    'dailyRun' => $dailyRun,
    'driverRows' => $driverRows,
    'routePlan' => $routePlan,
    'productionSummary' => $productionSummary,
    'productionRows' => $productionRows,
    'packingSummary' => $packingSummary,
    'packingProducts' => $packingProducts,
    'bakerRows' => $bakerRows,
    'bakerActivityAvailable' => $bakerActivityAvailable,
    'exceptions' => $exceptions,
    'operating' => $operatingToday,
    'operating_quiet' => $operatingQuiet,
    'recoveryCases' => $recoveryCases,
    'untriagedFailedStops' => $untriagedFailedStops,
    'error' => $managerError,
    'notice' => $managerNotice,
    'db' => $db,
    'routeRestoreByDriver' => $routeRestoreByDriver,
]);

if (!bakery_manager_is_phone_workspace()) {
    // Administrator cards only. The manager never pays for the workflow timeline.
    try {
        $workflowEvents = bakery_operational_timeline_fetch($db, [
            'operational_date' => $selectedDate,
            'limit' => 5,
        ]);
    } catch (Throwable $e) {
        error_log('manager workflow audit: ' . $e->getMessage());
    }
    ob_start();
    ?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/manager.css'); ?>">
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/manager_recovery.css'); ?>">
<section class="manager-admin" aria-label="<?php bakery_te('ux.manager.admin_section'); ?>">
<?php if (bakery_manager_card_shown($phoneCtx, 'exception_workshop')): ?>
<?php echo bakery_manager_card_open($phoneCtx, 'exception_workshop'); ?>
  <section class="manager-section manager-attention manager-desktop-only" aria-labelledby="manager-attention-title">
    <div class="manager-section__header">
      <div>
        <p class="manager-eyebrow">Act next</p>
        <h2 id="manager-attention-title">Manager attention queue</h2>
      </div>
      <?php if ($managerLinkOk(BASE_URL . 'daily_run.php?date=' . rawurlencode($selectedDate))): ?>
      <a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars(BASE_URL); ?>daily_run.php?date=<?php echo urlencode($selectedDate); ?>#blockers">All run blockers</a>
      <?php endif; ?>
    </div>
    <div class="manager-workshop-host">
      <?php
      // Prompt 12 — desktop exception workshop (min-width: 900px).
      if (function_exists('bakery_exception_workshop_render')) {
          // F04: the workshop draws its own links (service issues, the day
          // timeline). In a focused mode, drop the ones the mode refuses; a
          // service-issue list item keeps its label as plain text.
          ob_start();
          bakery_exception_workshop_render($db, $selectedDate, $exceptions);
          $workshopHtml = (string)ob_get_clean();
          $workshopHtml = (string)preg_replace_callback(
              '#(<li>)?<a\b([^>]*)\bhref="([^"]*)"([^>]*)>(.*?)</a>#is',
              static function (array $m) use ($managerLinkOk): string {
                  $href = html_entity_decode($m[3], ENT_QUOTES, 'UTF-8');
                  if ($href === '' || $href[0] === '#' || $managerLinkOk($href)) {
                      return $m[0];
                  }
                  return $m[1] !== '' ? $m[1] . '<span>' . $m[5] . '</span>' : '';
              },
              $workshopHtml
          );
          echo $workshopHtml;
      }
      ?>
    </div>
    <?php if ($exceptions): ?>
      <div class="manager-attention-list">
        <?php foreach (array_slice($exceptions, 0, 8) as $exception): ?>
          <?php $severity = $exceptionState((string)($exception['severity'] ?? 'warning')); ?>
          <article class="manager-attention-item manager-attention-item--<?php echo htmlspecialchars($severity); ?>">
            <div class="manager-attention-item__badge"><?php echo htmlspecialchars(ucfirst($severity)); ?></div>
            <div class="manager-attention-item__copy">
              <h3><?php echo htmlspecialchars((string)($exception['title'] ?? 'Operational item')); ?></h3>
              <p><?php echo htmlspecialchars((string)($exception['detail'] ?? 'Review this operating-day item.')); ?></p>
            </div>
            <?php if (!empty($exception['href'])): ?>
              <a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars((string)$exception['href']); ?>"><?php echo htmlspecialchars((string)($exception['action'] ?? 'Open')); ?></a>
            <?php endif; ?>
            <?php if (($exception['type'] ?? '') === 'delivery_failed'): ?>
              <a class="sf-btn sf-btn--outline sf-btn--sm" href="#failed-stop-recovery">Recovery</a>
            <?php endif; ?>
            <?php $work = is_array($exception['work'] ?? null) ? $exception['work'] : null; ?>
            <details class="manager-exception-work">
              <summary><?php echo $work && !empty($work['completed_at']) ? 'Completed' : ($work && !empty($work['acknowledged_at']) ? 'Owned' : 'Assign work'); ?></summary>
              <form method="post" class="manager-work-form">
                <?php echo bakery_csrf_field(); ?>
                <input type="hidden" name="manager_mutation" value="exception_work">
                <input type="hidden" name="work_key" value="<?php echo htmlspecialchars((string)$exception['work_key']); ?>">
                <label><input type="checkbox" name="acknowledge" value="1" <?php echo $work && !empty($work['acknowledged_at']) ? 'checked' : ''; ?>> Acknowledged</label>
                <label>Manager
                  <select name="assigned_to_user_id">
                    <option value="">Unassigned</option>
                    <?php foreach ($assignableManagers as $manager): ?>
                      <option value="<?php echo (int)$manager['id']; ?>" <?php echo $work && (int)($work['assigned_to_user_id'] ?? 0) === (int)$manager['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars((string)$manager['display_name']); ?></option>
                    <?php endforeach; ?>
                  </select>
                </label>
                <label>Due time <input type="datetime-local" name="due_at" value="<?php echo $work && !empty($work['due_at']) ? htmlspecialchars(date('Y-m-d\TH:i', strtotime((string)$work['due_at']))) : ''; ?>"></label>
                <label>Resolution note <textarea name="resolution_note" rows="2" maxlength="2000"><?php echo htmlspecialchars((string)($work['resolution_note'] ?? '')); ?></textarea></label>
                <div><button class="sf-btn sf-btn--outline sf-btn--sm" type="submit">Save work</button><button class="sf-btn sf-btn--primary sf-btn--sm" type="submit" name="complete" value="1">Complete</button></div>
              </form>
            </details>
          </article>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="manager-clear-state">
        <strong>No exceptions are asking for attention.</strong>
        <span>Keep an eye on driver progress and complete route reconciliation when deliveries finish.</span>
      </div>
    <?php endif; ?>
  </section>
<?php echo bakery_manager_card_close($phoneCtx, 'exception_workshop'); ?>
<?php endif; ?>
<?php if (bakery_manager_card_shown($phoneCtx, 'recovery')): ?>
<?php echo bakery_manager_card_open($phoneCtx, 'recovery'); ?>
  <section class="manager-section manager-recovery manager-desktop-only" id="failed-stop-recovery" aria-labelledby="recovery-title">
    <div class="manager-section__header"><div><p class="manager-eyebrow">Recover deliberately</p><h2 id="recovery-title">Failed-stop recovery</h2></div><?php $billingHandoffHref = bakery_ops_link_billing($selectedDate, ['attention' => 'needs_attention'], 'manager'); if ($managerLinkOk($billingHandoffHref)): ?><a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars($billingHandoffHref); ?>">Billing & credit handoff</a><?php endif; ?></div>
    <p class="manager-section__intro">Each decision is logged. Customer communication and billing are handoffs only; invoice and credit changes stay in their canonical modules.</p>
    <?php foreach ($untriagedFailedStops as $stop): ?>
      <form method="post" class="manager-recovery-report"><strong><?php echo htmlspecialchars((string)$stop['customer_name']); ?></strong><span><?php echo htmlspecialchars((string)($stop['driver_name'] ?? 'Unassigned driver')); ?></span><?php echo bakery_csrf_field(); ?><input type="hidden" name="manager_mutation" value="recovery_report"><input type="hidden" name="assignment_id" value="<?php echo (int)$stop['assignment_id']; ?>"><select name="reason_code" required><?php foreach (bakery_delivery_recovery_reason_codes() as $code => $label): ?><option value="<?php echo htmlspecialchars($code); ?>"><?php echo htmlspecialchars($label); ?></option><?php endforeach; ?></select><input name="manager_note" maxlength="2000" placeholder="Manager assessment" required><button class="sf-btn sf-btn--primary sf-btn--sm" type="submit">Open recovery</button></form>
    <?php endforeach; ?>
    <?php if ($recoveryCases): ?>
      <div class="manager-recovery-list">
      <?php foreach ($recoveryCases as $case): ?>
        <?php $reasonLabels = bakery_delivery_recovery_reason_codes(); $reasonLabel = $reasonLabels[(string)$case['failure_reason']] ?? (string)$case['failure_reason']; ?>
        <details class="manager-recovery-case"><summary><strong><?php echo htmlspecialchars((string)$case['customer_name']); ?></strong><span><?php echo htmlspecialchars(str_replace('_', ' ', (string)$case['workflow_state'])); ?></span><small><?php echo htmlspecialchars($reasonLabel); ?></small></summary>
          <div class="manager-recovery-case__body"><p>Original driver: <?php echo (int)$case['original_driver_id']; ?> · Active driver: <?php echo htmlspecialchars((string)($case['active_driver_name'] ?? '-')); ?></p>
            <form method="post" class="manager-work-form"><?php echo bakery_csrf_field(); ?><input type="hidden" name="manager_mutation" value="recovery_action"><input type="hidden" name="case_id" value="<?php echo (int)$case['id']; ?>"><input type="hidden" name="recovery_action" value="update_handoffs"><label>Customer communication <select name="communication_status"><?php foreach (['not_needed','pending','contacted','unable_to_reach'] as $status): ?><option value="<?php echo $status; ?>" <?php echo $case['customer_communication_status'] === $status ? 'selected' : ''; ?>><?php echo htmlspecialchars(str_replace('_', ' ', $status)); ?></option><?php endforeach; ?></select></label><label>Billing / credit <select name="billing_handoff"><?php foreach (['not_needed','review_needed','credit_requested','credit_issued','not_billable'] as $status): ?><option value="<?php echo $status; ?>" <?php echo $case['billing_handoff'] === $status ? 'selected' : ''; ?>><?php echo htmlspecialchars(str_replace('_', ' ', $status)); ?></option><?php endforeach; ?></select></label><label>Manager note <textarea name="manager_note" rows="2" required><?php echo htmlspecialchars((string)$case['manager_note']); ?></textarea></label><label>Communication note <input name="communication_note" maxlength="2000" value="<?php echo htmlspecialchars((string)$case['customer_communication_note']); ?>"></label><button class="sf-btn sf-btn--outline sf-btn--sm" type="submit">Save handoffs</button></form>
            <form method="post" class="manager-recovery-actions"><?php echo bakery_csrf_field(); ?><input type="hidden" name="manager_mutation" value="recovery_action"><input type="hidden" name="case_id" value="<?php echo (int)$case['id']; ?>"><input name="manager_note" maxlength="2000" placeholder="Decision note" required><button class="sf-btn sf-btn--outline sf-btn--sm" name="recovery_action" value="acknowledge">Acknowledge</button><label>Retry at <input type="datetime-local" name="retry_at"></label><button class="sf-btn sf-btn--outline sf-btn--sm" name="recovery_action" value="retry">Schedule retry</button><select name="to_driver_id"><option value="">Reassign to…</option><?php foreach (($routePlan['drivers'] ?? []) as $driver): ?><option value="<?php echo (int)$driver['id']; ?>"><?php echo htmlspecialchars((string)$driver['name']); ?> · <?php echo (int)$driver['stop_count']; ?> stops</option><?php endforeach; ?></select><button class="sf-btn sf-btn--outline sf-btn--sm" name="recovery_action" value="reassign">Reassign in Driver Assignment</button><button class="sf-btn sf-btn--primary sf-btn--sm" name="recovery_action" value="text_customer"><?php echo htmlspecialchars((string)bakery_t('exception_desk.text_customer', [], 'Text customer')); ?></button><button class="sf-btn sf-btn--outline sf-btn--sm" name="recovery_action" value="create_credit"><?php echo htmlspecialchars((string)bakery_t('exception_desk.create_credit', [], 'Create credit')); ?></button><button class="sf-btn sf-btn--primary sf-btn--sm" name="recovery_action" value="resolve">Resolve</button><button class="sf-btn sf-btn--outline sf-btn--sm" name="recovery_action" value="close">Close</button></form>
          </div>
        </details>
      <?php endforeach; ?></div>
    <?php elseif (!$untriagedFailedStops): ?>
      <div class="manager-clear-state"><strong>No failed stops need recovery.</strong><span>Failed stops will appear here with their auditable handoffs.</span></div>
    <?php endif; ?>
  </section>
<?php echo bakery_manager_card_close($phoneCtx, 'recovery'); ?>
<?php endif; ?>
<?php if (bakery_manager_card_shown($phoneCtx, 'route_planning')): ?>
<?php echo bakery_manager_card_open($phoneCtx, 'route_planning'); ?>
  <section class="manager-section manager-route-plan" aria-labelledby="route-plan-title">
    <div class="manager-section__header">
      <div><p class="manager-eyebrow">Plan safely</p><h2 id="route-plan-title">Route planning</h2></div>
      <?php $routePlanAssignHref = bakery_ops_link_driver_assignment($selectedDate, [], 'manager'); ?>
      <?php if ($managerLinkOk($routePlanAssignHref)): ?>
      <a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars($routePlanAssignHref); ?>">Open Driver Assignment</a>
      <?php endif; ?>
    </div>
    <p class="manager-section__intro">This panel is read-only: route changes stay in Driver Assignment, which preserves its assignment safety checks.</p>
    <div class="manager-route-plan-grid">
      <div>
        <?php
          $filterUnassigned = !empty($phoneCtx['operating']['available']);
          $deskUnassignedIds = [];
          if ($filterUnassigned) {
              foreach ($phoneCtx['operating']['unassigned_order_ids'] ?? [] as $orderId) {
                  $deskUnassignedIds[(int)$orderId] = true;
              }
          }
          $deskUnassignedCount = $filterUnassigned
              ? (int)$phoneCtx['operating']['unassigned_stops']
              : (int)($routePlan['unassigned_count'] ?? 0);
        ?>
        <?php if ($deskUnassignedCount > 0 && !empty($routePlan['unassigned_by_zone'])): ?>
        <h3><?php echo htmlspecialchars(bakery_operating_stops_no_driver_text($deskUnassignedCount)); ?></h3>
          <?php foreach ($routePlan['unassigned_by_zone'] as $zone => $stops): ?>
            <?php
              if ($filterUnassigned) {
                  $stops = array_values(array_filter($stops, static function ($stop) use ($deskUnassignedIds): bool {
                      return isset($deskUnassignedIds[(int)($stop['daily_order_id'] ?? 0)]);
                  }));
              }
              if ($stops === []) {
                  continue;
              }
            ?>
            <article class="manager-zone-group"><h4><?php echo htmlspecialchars(bakery_operating_zone_label((string)$zone)); ?> <span><?php echo htmlspecialchars(bakery_t_count('drivers.stops_one', 'drivers.stops_many', count($stops))); ?></span></h4><ul>
              <?php foreach ($stops as $stop): ?>
                <li><strong><?php echo htmlspecialchars((string)$stop['customer_name']); ?></strong><span class="sf-badge sf-badge--<?php echo $stop['window_pressure'] === 'tight' ? 'danger' : ($stop['window_pressure'] === 'deadline' ? 'warning' : 'neutral'); ?>"><?php echo htmlspecialchars((string)$stop['window_label']); ?></span><?php $assignSafelyHref = bakery_ops_link_driver_assignment($selectedDate, ['focus_order' => (int)$stop['daily_order_id']], 'manager'); if ($managerLinkOk($assignSafelyHref)): ?><a href="<?php echo htmlspecialchars($assignSafelyHref); ?>">Assign safely</a><?php endif; ?></li>
              <?php endforeach; ?>
            </ul></article>
          <?php endforeach; ?>
        <?php else: ?>
          <div class="manager-clear-state"><strong>Every dated stop has a route.</strong><span>Review capacity and windows before dispatch.</span></div>
        <?php endif; ?>
      </div>
      <div>
        <h3>Driver capacity & availability</h3>
        <div class="sf-table-wrap"><table class="sf-table sf-table--stack-sm"><thead><tr><th>Driver</th><th class="num">Stops</th><th>Availability</th></tr></thead><tbody>
          <?php foreach (($routePlan['drivers'] ?? []) as $driver): ?><tr><td><strong><?php echo htmlspecialchars((string)$driver['name']); ?></strong></td><td class="num"><?php echo number_format((int)$driver['stop_count']); ?></td><td><?php echo htmlspecialchars((string)$driver['availability']); ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
      </div>
    </div>
  </section>
<?php echo bakery_manager_card_close($phoneCtx, 'route_planning'); ?>
<?php endif; ?>
<?php if (bakery_manager_card_shown($phoneCtx, 'driver_board')): ?>
<?php echo bakery_manager_card_open($phoneCtx, 'driver_board'); ?>
  <section class="manager-section manager-driver-board" id="driver-board" aria-labelledby="driver-board-title">
    <div class="manager-section__header">
      <div>
        <p class="manager-eyebrow">Routes & drivers</p>
        <h2 id="driver-board-title">Driver board</h2>
      </div>
      <div class="manager-section__actions">
        <?php
          require_once __DIR__ . '/includes/delivery_manager.php';
          $deliveryManagerOpen = 0;
          try {
              $deliveryManagerOpen = bakery_dm_open_count($db);
          } catch (Throwable $e) {
              $deliveryManagerOpen = 0;
          }
        ?>
        <?php if ($managerLinkOk(BASE_URL . 'delivery_manager.php')): ?>
        <a class="sf-btn sf-btn--primary sf-btn--sm" href="<?php echo htmlspecialchars(BASE_URL); ?>delivery_manager.php?date=<?php echo urlencode($selectedDate); ?>"><?php echo htmlspecialchars($deliveryManagerOpen > 0 ? bakery_t_count('delivery_manager.manager_link_count_one', 'delivery_manager.manager_link_count', $deliveryManagerOpen) : bakery_t('nav.item.delivery_manager')); ?></a>
        <?php endif; ?>
        <?php if ($managerLinkOk(BASE_URL . 'route_manager.php')): ?><a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars(BASE_URL); ?>route_manager.php?date=<?php echo urlencode($selectedDate); ?>">Route manager</a><?php endif; ?>
        <?php if ($managerLinkOk(BASE_URL . 'route_summary.php')): ?><a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars(BASE_URL); ?>route_summary.php?date=<?php echo urlencode($selectedDate); ?>">Route summary</a><?php endif; ?>
        <?php if ($managerLinkOk(BASE_URL . 'route_health.php')): ?><a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars(BASE_URL); ?>route_health.php?date=<?php echo urlencode($selectedDate); ?>"><?php echo htmlspecialchars(bakery_t('page.route_health')); ?></a><?php endif; ?>
        <?php if ($managerLinkOk(BASE_URL . 'delivery_manager_review.php')): ?><a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars(BASE_URL); ?>delivery_manager_review.php"><?php echo htmlspecialchars(bakery_t('page.delivery_manager_review')); ?></a><?php endif; ?>
        <?php if ($managerLinkOk(BASE_URL . 'route_photo_journey.php')): ?><a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars(BASE_URL); ?>route_photo_journey.php?date=<?php echo urlencode($selectedDate); ?>"><?php echo htmlspecialchars(bakery_t('page.route_photo_journey')); ?></a><?php endif; ?>
        <?php if ($managerLinkOk(BASE_URL . 'driver_reports.php')): ?><a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars(BASE_URL); ?>driver_reports.php?date=<?php echo urlencode($selectedDate); ?>"><?php echo htmlspecialchars(bakery_t('page.driver_reports')); ?></a><?php endif; ?>
        <?php if ($managerLinkOk(BASE_URL . 'driver_assignment.php')): ?><a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars(BASE_URL); ?>driver_assignment.php?date=<?php echo urlencode($selectedDate); ?>"><?php echo htmlspecialchars(bakery_t('nav.item.driver_assignment')); ?></a><?php endif; ?>
      </div>
    </div>
    <div class="manager-recent-changes">
      <p class="manager-recent-changes__head">
        <strong><?php echo htmlspecialchars(bakery_t('manager.recent_changes', ['count' => $recentChangeCount])); ?></strong>
        <?php if ($managerLinkOk(BASE_URL . 'operational_timeline.php')): ?><a href="<?php echo htmlspecialchars(BASE_URL); ?>operational_timeline.php?context=day&amp;date=<?php echo urlencode($selectedDate); ?>"><?php echo htmlspecialchars(bakery_t('manager.recent_changes_all')); ?></a><?php endif; ?>
      </p>
      <?php if ($recentChanges): ?>
        <ul class="manager-recent-changes__list">
          <?php foreach ($recentChanges as $change): ?>
            <li>
              <time datetime="<?php echo htmlspecialchars((string)$change['occurred_at']); ?>"><?php
                $changeTs = strtotime((string)$change['occurred_at']);
                $changeDays = bakery_day_names(true);
                echo htmlspecialchars($changeTs ? ((string)($changeDays[(int)date('N', $changeTs)] ?? '') . ' ' . date('g:i A', $changeTs)) : '');
              ?></time>
              <span><?php echo htmlspecialchars((string)($change['summary'] ?? '')); ?></span>
              <?php if (!empty($change['actor_name'])): ?><small><?php echo htmlspecialchars((string)$change['actor_name']); ?></small><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
    <?php if ($driverRows): ?>
      <div class="sf-table-wrap">
        <table class="sf-table sf-table--stack-sm">
          <thead><tr><th>Driver</th><th class="num">Stops</th><th class="num">Open</th><th class="num">Delivered</th><th class="num">Issue</th><th>Route</th></tr></thead>
          <tbody>
            <?php foreach ($driverRows as $driver): ?>
              <?php $open = $driver['pending'] + $driver['in_transit']; ?>
              <tr class="<?php echo $driver['failed'] > 0 ? 'manager-driver-row--issue' : ''; ?>">
                <td data-label="Driver"><strong><?php echo htmlspecialchars($driver['name']); ?></strong><?php if ($driver['in_transit'] > 0): ?><small class="manager-live">In transit</small><?php endif; ?></td>
                <?php $overLimit = $routeStopLimit > 0 && $driver['stops'] > $routeStopLimit; ?>
                <td class="num" data-label="Stops"><?php echo number_format($driver['stops']); ?><?php if ($routeStopLimit > 0): ?><small class="manager-stop-limit<?php echo $overLimit ? ' is-over' : ''; ?>"> / <?php echo (int)$routeStopLimit; ?></small><?php endif; ?><?php if ($overLimit): ?> <span class="sf-badge sf-badge--warning"><?php echo htmlspecialchars(bakery_t('manager.routes_over_limit', ['limit' => $routeStopLimit])); ?></span><?php endif; ?></td>
                <td class="num" data-label="Open"><?php echo number_format($open); ?></td>
                <td class="num" data-label="Delivered"><?php echo number_format($driver['delivered']); ?></td>
                <td data-label="Issue"><?php if (!empty($driver['archived']) && $open > 0): ?><?php if ($managerLinkOk(BASE_URL . 'driver_assignment.php')): ?><a class="sf-badge sf-badge--danger" href="<?php echo htmlspecialchars(BASE_URL); ?>driver_assignment.php?date=<?php echo urlencode($selectedDate); ?>#unassigned-orders"><?php echo htmlspecialchars(bakery_t('manager.routes_archived_driver', ['count' => $open])); ?></a><?php else: ?><span class="sf-badge sf-badge--danger"><?php echo htmlspecialchars(bakery_t('manager.routes_archived_driver', ['count' => $open])); ?></span><?php endif; ?><?php elseif ($driver['failed'] > 0): ?><span class="sf-badge sf-badge--danger"><?php echo number_format($driver['failed']); ?> failed</span><?php elseif ($driver['stops'] === 0): ?><span class="sf-badge sf-badge--neutral">No route</span><?php else: ?><span class="sf-badge sf-badge--success">On route</span><?php endif; ?></td>
                <td data-label="Route">
                  <?php if ($managerLinkOk(BASE_URL . 'driver.php')): ?>
                  <a href="<?php echo htmlspecialchars(BASE_URL); ?>driver.php?driver_id=<?php echo (int)$driver['id']; ?>&amp;date=<?php echo urlencode($selectedDate); ?>">Open route</a>
                  <?php endif; ?>
                  <?php
                  $restoreGroup = $routeRestoreByDriver[(int)$driver['id']] ?? null;
                  if ($restoreGroup) {
                      bakery_route_restore_render_forms([$restoreGroup], [
                          'manager_mutation' => 'restore_standing_stops',
                      ], 'sf-btn sf-btn--outline sf-btn--sm route-restore-btn');
                  }
                  ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <div class="sf-empty"><p class="sf-empty__title">No active drivers are available.</p><p class="sf-empty__detail">Add or restore a driver before building routes for this day.</p><?php if ($managerLinkOk(BASE_URL . 'drivers.php')): ?><a class="sf-btn sf-btn--outline" href="<?php echo htmlspecialchars(BASE_URL); ?>drivers.php">Driver management</a><?php endif; ?></div>
    <?php endif; ?>
  </section>
<?php echo bakery_manager_card_close($phoneCtx, 'driver_board'); ?>
<?php endif; ?>
<?php if (bakery_manager_card_shown($phoneCtx, 'baker_activity')): ?>
<?php echo bakery_manager_card_open($phoneCtx, 'baker_activity'); ?>
  <section class="manager-section manager-baker-activity" id="baker-activity" aria-labelledby="baker-activity-title">
    <div class="manager-section__header">
      <div>
        <p class="manager-eyebrow">Baker audit</p>
        <h2 id="baker-activity-title">Baker app activity</h2>
      </div>
      <span class="manager-audit-scope">Workflow pages only</span>
    </div>
    <?php if (!$bakerAuditAvailable): ?>
      <div class="manager-inline-note">Baker sign-in history is not available until the login audit migration has been installed.</div>
    <?php elseif (!$bakerRows): ?>
      <div class="manager-inline-note">No active baker profiles are available to track yet.</div>
    <?php else: ?>
      <div class="manager-baker-list">
        <?php foreach ($bakerRows as $baker): ?>
          <article class="manager-baker-row">
            <div class="manager-baker-avatar" aria-hidden="true"><?php echo htmlspecialchars(strtoupper(substr($baker['display_name'], 0, 1))); ?></div>
            <div class="manager-baker-row__identity"><strong><?php echo htmlspecialchars($baker['display_name']); ?></strong><small><?php echo $baker['is_active'] ? 'Active session · last seen ' . htmlspecialchars(bakery_locale_time(strtotime((string)$baker['last_seen_at']))) : 'Last seen ' . ($baker['last_seen_at'] ? htmlspecialchars(bakery_format_user_stamp(strtotime((string)$baker['last_seen_at']), 'M j, g:i A')) : 'not yet recorded'); ?></small></div>
            <div class="manager-baker-row__open"><span>Last app page opened</span><strong><?php echo $baker['last_opened_label'] !== '' ? htmlspecialchars($baker['last_opened_label']) : 'Not recorded'; ?></strong><small><?php echo $baker['last_opened_at'] ? htmlspecialchars(bakery_format_user_stamp(strtotime((string)$baker['last_opened_at']), 'M j, g:i A')) : 'Open the baker app to begin tracking'; ?></small></div>
            <div class="manager-baker-row__sign-in"><span>Selected-day sign-in</span><strong><?php echo $baker['date_login_at'] ? htmlspecialchars(bakery_locale_time(strtotime((string)$baker['date_login_at']))) : 'No sign-in'; ?></strong></div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
<?php echo bakery_manager_card_close($phoneCtx, 'baker_activity'); ?>
<?php endif; ?>
<?php if (bakery_manager_card_shown($phoneCtx, 'workflow_audit')): ?>
<?php echo bakery_manager_card_open($phoneCtx, 'workflow_audit'); ?>
  <section class="manager-section manager-workflow-audit" aria-labelledby="workflow-audit-title">
    <div class="manager-section__header">
      <div>
        <p class="manager-eyebrow">Operating record</p>
        <h2 id="workflow-audit-title">Recent workflow audit</h2>
      </div>
      <?php if ($managerLinkOk(BASE_URL . 'operational_timeline.php')): ?>
      <a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars(BASE_URL); ?>operational_timeline.php?context=day&amp;date=<?php echo urlencode($selectedDate); ?>">Open full audit trail</a>
      <?php endif; ?>
    </div>
    <?php if ($workflowEvents): ?>
      <ol class="manager-workflow-events">
        <?php foreach ($workflowEvents as $event): ?>
          <li>
            <time datetime="<?php echo htmlspecialchars((string)$event['occurred_at']); ?>"><?php echo htmlspecialchars(bakery_locale_time(strtotime((string)$event['occurred_at']))); ?></time>
            <div><strong><?php echo htmlspecialchars((string)($event['summary'] ?? 'Operational activity')); ?></strong><small><?php echo htmlspecialchars(ucfirst((string)($event['category'] ?? 'workflow')) . ' · ' . bakery_operational_actor_label($event)); ?></small></div>
          </li>
        <?php endforeach; ?>
      </ol>
    <?php else: ?>
      <div class="manager-inline-note">No recorded workflow activity is available for this operating date yet.</div>
    <?php endif; ?>
  </section>
<?php echo bakery_manager_card_close($phoneCtx, 'workflow_audit'); ?>
<?php endif; ?>
<?php if (bakery_staging_live_approval_available()): ?>
<?php echo bakery_manager_card_annotation($phoneCtx, 'deploy_board'); ?>
<details class="manager-deploy-board" data-card="deploy_board"<?php echo (string)($_GET['live_queued'] ?? '') !== '' ? ' open' : ''; ?>>
  <summary><?php bakery_te('ux.manager.deploy_board_summary'); ?></summary>
  <?php if (bakery_staging_live_approval_available()):
    $liveQueued = (string)($_GET['live_queued'] ?? '');
    $refreshLiveSchema = (string)($_GET['schema_compare'] ?? '') === '1';
    $liveBoard = bakery_staging_live_board(
        isset($db) && $db instanceof PDO ? $db : null,
        $refreshLiveSchema,
        $liveQueued !== '',
        $refreshLiveSchema || $liveQueued !== ''
    );
    if (function_exists('bakery_staging_live_relax_067_kind_stop')) {
        $liveBoard = bakery_staging_live_relax_067_kind_stop($liveBoard);
    }
    $compare = $liveBoard['compare'];
    $schemaState = (string)($compare['state'] ?? 'unknown');
    $next = (string)$liveBoard['next'];
    $approval = $liveBoard['approval'];
    $livePromotion = $liveBoard['files_status'];
    $migrationStatus = $liveBoard['migration_status'];
    $migrationApproval = $liveBoard['migration_approval'];
    $recommended = $liveBoard['recommended'];
    $recommendedAll = $liveBoard['recommended_all'] ?? (is_array($recommended) ? [$recommended] : []);
    $candidates = $liveBoard['candidates'];
    $dbBadge = [
        'equal' => ['class' => 'is-match', 'key' => 'manager.live_db_match'],
        'live_behind' => ['class' => 'is-behind', 'key' => 'manager.live_db_behind'],
        'discrepancy' => ['class' => 'is-stop', 'key' => 'manager.live_db_stop'],
    ][$schemaState] ?? ['class' => 'is-unknown', 'key' => 'manager.live_db_unknown'];
    $dbDetail = [
        'equal' => 'manager.live_db_match_detail',
        'live_behind' => 'manager.live_db_behind_detail',
        'discrepancy' => 'manager.live_db_stop_detail',
    ][$schemaState] ?? bakery_staging_live_unknown_detail_key(
        (string)($compare['reason'] ?? ''),
        bakery_hosted_migration_succeeded($migrationStatus)
    );
    if (!empty($liveBoard['stale_after_apply'])) {
        $dbDetail = 'manager.live_db_stale_after_apply';
        $nextKey = 'manager.live_next_stale';
    } else {
        $nextKey = 'manager.live_next_' . $next;
    }
    $echoNames = static function (array $names) {
        $names = array_values($names);
        if ($names === []) {
            return;
        }
        echo '<ul class="manager-live-card__names">';
        foreach ($names as $name) {
            echo '<li>' . htmlspecialchars((string)$name) . '</li>';
        }
        echo '</ul>';
    };
    $formatWhen = static function ($iso, $fallback = '') {
        $iso = trim((string)$iso);
        if ($iso === '') {
            return (string)$fallback;
        }
        return bakery_pacific_display_time($iso);
    };
  ?>
  <section class="manager-live-board" data-schema-state="<?php echo htmlspecialchars($schemaState); ?>" data-poll-workers="<?php echo $liveQueued !== '' ? '1' : '0'; ?>">
    <header class="manager-live-board__head">
      <h2><?php echo htmlspecialchars(bakery_t('manager.live_title')); ?></h2>
      <p class="manager-live-board__next manager-live-board__next--<?php echo htmlspecialchars($next); ?>">
        <strong><?php echo htmlspecialchars(bakery_t('manager.live_next')); ?></strong>
        <?php echo htmlspecialchars(bakery_t($nextKey)); ?>
      </p>
    </header>
    <div class="manager-live-board__grid">
      <article class="manager-live-card<?php echo in_array($next, ['promote_files', 'promote_files_applied'], true) ? ' is-next' : ''; ?>">
        <h3><?php echo htmlspecialchars(bakery_t('manager.live_files')); ?></h3>
        <p><?php echo htmlspecialchars(bakery_t('manager.live_files_help')); ?></p>
        <?php if (is_array($livePromotion)): ?>
          <p class="manager-live-card__status" data-live-promotion-status data-status-url="?live_status=1" data-worker-status="<?php echo htmlspecialchars((string)($livePromotion['status'] ?? '')); ?>">
            <?php echo htmlspecialchars(bakery_t('manager.live_files_status')); ?>:
            <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', (string)($livePromotion['status'] ?? 'unknown')))); ?>
            <?php
              $filesWhen = (string)($livePromotion['completed_at_display'] ?? '');
              if ($filesWhen === '' && !empty($livePromotion['completed_at'])) {
                  $filesWhen = $formatWhen($livePromotion['completed_at']);
              }
            ?>
            <?php if ($filesWhen !== ''): ?> - <?php echo htmlspecialchars($filesWhen); ?><?php endif; ?>
            <?php if (!empty($livePromotion['message'])): ?> · <?php echo htmlspecialchars((string)$livePromotion['message']); ?><?php endif; ?>
          </p>
        <?php endif; ?>
        <form method="post" class="manager-live-card__form" data-live-submit>
          <?php echo bakery_csrf_field(); ?>
          <input type="hidden" name="manager_mutation" value="approve_live">
          <button type="submit" class="sf-btn sf-btn--primary"><?php echo htmlspecialchars(bakery_t('manager.live_send_files')); ?></button>
          <?php if (is_array($approval)): ?>
            <small><?php echo htmlspecialchars(bakery_t('manager.live_queued')); ?>:
              <?php echo htmlspecialchars((string)($approval['release_id'] ?? '')); ?>
              - <?php echo htmlspecialchars($formatWhen($approval['approved_at'] ?? '', (string)($approval['approved_at_local'] ?? ''))); ?>
              · <?php echo number_format((int)($approval['file_count'] ?? 0)); ?>
            </small>
          <?php endif; ?>
        </form>
      </article>
      <article class="manager-live-card<?php echo in_array($next, ['migrate', 'stop', 'migrate_missing', 'retry'], true) ? ' is-next' : ''; ?>">
        <h3><?php echo htmlspecialchars(bakery_t('manager.live_database')); ?></h3>
        <div class="manager-live-state <?php echo htmlspecialchars($dbBadge['class']); ?>" role="status">
          <strong><?php echo htmlspecialchars(bakery_t($dbBadge['key'])); ?></strong>
          <span><?php echo htmlspecialchars(bakery_t($dbDetail, ['id' => (string)($migrationStatus['migration_id'] ?? '')])); ?></span>
          <?php if (!empty($compare['live_captured_at'])): ?>
            <small><?php echo htmlspecialchars(bakery_t('manager.live_db_report_at', [
                'time' => $formatWhen($compare['live_captured_at']),
            ])); ?></small>
          <?php endif; ?>
        </div>
        <p>
          <a class="sf-btn <?php echo ($schemaState === 'unknown' || $next === 'retry') ? 'sf-btn--primary' : 'sf-btn--outline'; ?>"
             href="?date=<?php echo urlencode($selectedDate); ?>&amp;schema_compare=1"><?php echo htmlspecialchars(bakery_t('manager.live_retry')); ?></a>
        </p>
        <?php
          $schemaLists = [
              !empty($compare['missing_on_live']),
              !empty($compare['staging_only_migrations']),
              !empty($compare['extra_on_live']),
              !empty($compare['live_only_migrations']),
              !empty($compare['mismatches']),
          ];
        if (in_array(true, $schemaLists, true)): ?>
        <details class="manager-live-card__more">
          <summary><?php echo htmlspecialchars(bakery_t('manager.live_db_details')); ?></summary>
          <?php if (!empty($compare['missing_on_live'])): ?>
            <small><?php echo htmlspecialchars(bakery_t('manager.live_db_missing')); ?></small>
            <?php $echoNames($compare['missing_on_live']); ?>
          <?php endif; ?>
          <?php if (!empty($compare['staging_only_migrations'])): ?>
            <small><?php echo htmlspecialchars(bakery_t('manager.live_db_ids_behind')); ?></small>
            <?php $echoNames($compare['staging_only_migrations']); ?>
          <?php endif; ?>
          <?php if (!empty($compare['extra_on_live'])): ?>
            <small><?php echo htmlspecialchars($schemaState === 'discrepancy'
                ? bakery_t('manager.live_db_extra')
                : bakery_t('manager.live_db_extra_ok')); ?></small>
            <?php $echoNames($compare['extra_on_live']); ?>
          <?php endif; ?>
          <?php if (!empty($compare['live_only_migrations'])): ?>
            <small><?php echo htmlspecialchars(bakery_t('manager.live_db_ids_extra')); ?></small>
            <?php $echoNames($compare['live_only_migrations']); ?>
          <?php endif; ?>
          <?php if (!empty($compare['mismatches'])): ?>
            <small><?php echo htmlspecialchars(bakery_t('manager.live_db_mismatch')); ?></small>
            <?php $echoNames($compare['mismatches']); ?>
          <?php endif; ?>
        </details>
        <?php endif; ?>
        <?php if ($schemaState === 'live_behind' && empty($liveBoard['stale_after_apply'])): ?>
        <form method="post" class="manager-live-card__form" data-live-submit>
          <?php echo bakery_csrf_field(); ?>
          <input type="hidden" name="manager_mutation" value="approve_migration_live">
          <?php if ($recommendedAll !== []): ?>
            <input type="hidden" name="migration_file" value="<?php echo htmlspecialchars((string)$recommendedAll[0]['file']); ?>">
            <small><?php echo htmlspecialchars(bakery_t('manager.live_db_remaining')); ?></small>
            <ul class="manager-live-card__names">
              <?php foreach ($recommendedAll as $job): ?>
                <li><?php echo htmlspecialchars((string)$job['id']); ?></li>
              <?php endforeach; ?>
            </ul>
          <?php else: ?>
            <small><?php echo htmlspecialchars(bakery_t('manager.live_no_exact_update')); ?></small>
          <?php endif; ?>
          <button type="submit" class="sf-btn sf-btn--primary" <?php echo $next === 'migrate' ? '' : 'disabled'; ?>><?php echo htmlspecialchars(bakery_t(count($recommendedAll) > 1 ? 'manager.live_send_db_all' : 'manager.live_send_db')); ?></button>
        </form>
        <?php endif; ?>
        <?php if (is_array($migrationStatus)): ?>
          <small data-live-migration-status data-status-url="?migration_status=1"
            data-expected-release="<?php echo htmlspecialchars((string)($migrationApproval['release_id'] ?? '')); ?>"
            data-worker-status="<?php echo htmlspecialchars((string)($migrationStatus['status'] ?? '')); ?>"><?php echo htmlspecialchars(bakery_t('manager.live_db_worker')); ?>:
            <?php echo htmlspecialchars((string)($migrationStatus['status'] ?? 'unknown')); ?>
            <?php
              $dbWhen = (string)($migrationStatus['completed_at_display'] ?? '');
              if ($dbWhen === '' && !empty($migrationStatus['completed_at'])) {
                  $dbWhen = $formatWhen($migrationStatus['completed_at']);
              }
            ?>
            <?php if ($dbWhen !== ''): ?> - <?php echo htmlspecialchars($dbWhen); ?><?php endif; ?>
            <?php if (!empty($migrationStatus['message'])): ?> · <?php echo htmlspecialchars((string)$migrationStatus['message']); ?><?php endif; ?>
          </small>
        <?php endif; ?>
      </article>
    </div>
    <?php
      $liveHistory = bakery_staging_live_history_board();
      $historyEvents = $liveHistory['events'];
      $statusLabel = static function (string $status): string {
          $key = 'manager.live_history_status_' . $status;
          $translated = bakery_t($key);
          return $translated === $key ? ucwords(str_replace('_', ' ', $status)) : $translated;
      };
    ?>
    <details class="manager-live-history">
      <summary>
        <strong><?php echo htmlspecialchars(bakery_t('manager.live_history')); ?></strong>
        <span><?php echo htmlspecialchars(bakery_t('manager.live_history_summary', [
            'total' => (string)count($historyEvents),
            'failed' => (string)$liveHistory['failed'],
        ])); ?></span>
      </summary>
      <p><?php echo htmlspecialchars(bakery_t('manager.live_history_help')); ?></p>
      <?php if ($historyEvents === []): ?>
        <p><?php echo htmlspecialchars(bakery_t('manager.live_history_empty')); ?></p>
      <?php else: ?>
        <div class="manager-live-history__filters" role="tablist">
          <button type="button" class="is-active" data-history-filter="all"><?php echo htmlspecialchars(bakery_t('manager.live_history_filter_all')); ?></button>
          <button type="button" data-history-filter="files"><?php echo htmlspecialchars(bakery_t('manager.live_history_filter_files')); ?></button>
          <button type="button" data-history-filter="database"><?php echo htmlspecialchars(bakery_t('manager.live_history_filter_database')); ?></button>
          <button type="button" data-history-filter="failed"><?php echo htmlspecialchars(bakery_t('manager.live_history_filter_failed')); ?></button>
        </div>
        <ol class="manager-live-history__list">
          <?php foreach ($historyEvents as $event):
              $kind = (string)($event['kind'] ?? 'files');
              $eventStatus = (string)($event['status'] ?? 'unknown');
              $failedEvent = in_array($eventStatus, ['failed', 'rolled_back'], true);
              $when = bakery_pacific_display_time((string)($event['at'] ?? $event['completed_at'] ?? $event['started_at'] ?? ''));
              $files = is_array($event['files'] ?? null) ? $event['files'] : [];
              $changed = is_array($event['changed_files'] ?? null) ? $event['changed_files'] : [];
          ?>
          <li data-history-kind="<?php echo htmlspecialchars($kind); ?>" data-history-failed="<?php echo $failedEvent ? '1' : '0'; ?>">
            <details>
              <summary>
                <span class="manager-live-history__badge is-<?php echo htmlspecialchars($eventStatus); ?>"><?php echo htmlspecialchars($statusLabel($eventStatus)); ?></span>
                <span class="manager-live-history__kind"><?php echo htmlspecialchars(bakery_t('manager.live_history_kind_' . $kind)); ?></span>
                <time><?php echo htmlspecialchars($when); ?></time>
                <?php if (!empty($event['migration_id'])): ?>
                  <code><?php echo htmlspecialchars((string)$event['migration_id']); ?></code>
                <?php elseif ((int)($event['file_count'] ?? 0) > 0): ?>
                  <span><?php echo number_format((int)$event['file_count']); ?></span>
                <?php endif; ?>
                <?php if (!empty($event['message'])): ?>
                  <em><?php echo htmlspecialchars((string)$event['message']); ?></em>
                <?php endif; ?>
              </summary>
              <dl>
                <?php if (!empty($event['release_id'])): ?>
                  <div><dt><?php echo htmlspecialchars(bakery_t('manager.live_history_release')); ?></dt><dd><code><?php echo htmlspecialchars((string)$event['release_id']); ?></code></dd></div>
                <?php endif; ?>
                <?php if (!empty($event['approved_by'])): ?>
                  <div><dt><?php echo htmlspecialchars(bakery_t('manager.live_history_approved_by')); ?></dt><dd><?php echo htmlspecialchars((string)$event['approved_by']); ?></dd></div>
                <?php endif; ?>
                <?php if ((int)($event['changed_file_count'] ?? 0) > 0): ?>
                  <div><dt><?php echo htmlspecialchars(bakery_t('manager.live_history_changed_files')); ?></dt><dd><?php echo number_format((int)$event['changed_file_count']); ?></dd></div>
                <?php endif; ?>
                <?php if ((int)($event['statement_count'] ?? 0) > 0): ?>
                  <div><dt><?php echo htmlspecialchars(bakery_t('manager.live_history_statements')); ?></dt>
                    <dd><?php echo (int)($event['completed_statements'] ?? 0); ?> / <?php echo (int)$event['statement_count']; ?></dd></div>
                <?php endif; ?>
                <?php if (!empty($event['sha256'])): ?>
                  <div><dt><?php echo htmlspecialchars(bakery_t('manager.live_history_hash')); ?></dt><dd><code><?php echo htmlspecialchars((string)$event['sha256']); ?></code></dd></div>
                <?php endif; ?>
                <?php if (!empty($event['file'])): ?>
                  <div><dt><?php echo htmlspecialchars(bakery_t('manager.live_database')); ?></dt><dd><code><?php echo htmlspecialchars((string)$event['file']); ?></code></dd></div>
                <?php endif; ?>
              </dl>
              <?php if ($files !== [] || $changed !== []):
                  // The list loads when the row opens: printing every list made Manager slow.
                  $listLabel = $files !== [] ? 'manager.live_history_files_sent' : 'manager.live_history_changed_files';
              ?>
                <details data-history-files="<?php echo htmlspecialchars((string)($event['id'] ?? '')); ?>">
                  <summary><?php echo htmlspecialchars(bakery_t($listLabel)); ?> (<?php echo number_format(count($files !== [] ? $files : $changed)); ?>)</summary>
                  <ul class="manager-live-card__names"></ul>
                </details>
              <?php endif; ?>
            </details>
          </li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
    </details>
  </section>
  <script>
  (function () {
    var statuses = Array.prototype.slice.call(document.querySelectorAll('[data-live-promotion-status], [data-live-migration-status]'));
    if (!statuses.length || !window.fetch) return;
    var board = document.querySelector('.manager-live-board');
    var IN_FLIGHT = { queued: 1, approved_for_live: 1, promoting: 1, applying: 1, running: 1, waiting: 1 };
    var timer = null;
    function inFlight(status) {
      return !!IN_FLIGHT[String(status || '').toLowerCase().replace(/\s+/g, '_')];
    }
    function refreshStatus(status) {
      var url = status.getAttribute('data-status-url');
      return fetch(url, { cache: 'no-store', credentials: 'same-origin' })
        .then(function (response) { return response.ok ? response.json() : null; })
        .then(function (data) {
          if (!data || !data.status) return false;
          var expected = status.getAttribute('data-expected-release') || '';
          var prefix = status.hasAttribute('data-live-migration-status')
            ? <?php echo json_encode(bakery_t('manager.live_db_worker')); ?>
            : <?php echo json_encode(bakery_t('manager.live_files_status')); ?>;
          var text;
          if (expected && data.release_id && data.release_id !== expected) {
            text = prefix + ': ' + <?php echo json_encode(bakery_t('manager.live_worker_waiting')); ?>;
          } else {
            var label = data.status.replace(/_/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); });
            text = prefix + ': ' + label;
 if (data.completed_at_display || data.completed_at) text += '. ' + (data.completed_at_display || data.completed_at);
            if (data.message) text += ' · ' + data.message;
          }
          if (status.textContent !== text) status.textContent = text;
          status.setAttribute('data-worker-status', data.status);
          var watching = !expected || !data.release_id || data.release_id === expected;
          return watching && inFlight(data.status);
        })
        .catch(function () { return true; });
    }
    function refreshAll() {
      Promise.all(statuses.map(refreshStatus)).then(function (flags) {
        if (!flags.some(Boolean) && timer) {
          window.clearInterval(timer);
          timer = null;
        }
      });
    }
    var shouldPoll = (board && board.getAttribute('data-poll-workers') === '1')
      || statuses.some(function (el) { return inFlight(el.getAttribute('data-worker-status')); });
    if (!shouldPoll) return;
    refreshAll();
    timer = window.setInterval(refreshAll, 2500);
  }());
  document.querySelectorAll('[data-live-submit]').forEach(function (form) {
    form.addEventListener('submit', function () {
      var button = form.querySelector('button[type="submit"]');
      if (button) button.disabled = true;
    });
  });
  (function () {
    var root = document.querySelector('.manager-live-history');
    if (!root) return;
    var buttons = Array.prototype.slice.call(root.querySelectorAll('[data-history-filter]'));
    var rows = Array.prototype.slice.call(root.querySelectorAll('[data-history-kind]'));
    function applyFilter(filter) {
      buttons.forEach(function (button) {
        button.classList.toggle('is-active', button.getAttribute('data-history-filter') === filter);
      });
      rows.forEach(function (row) {
        var kind = row.getAttribute('data-history-kind') || '';
        var failed = row.getAttribute('data-history-failed') === '1';
        var show = filter === 'all'
          || (filter === 'failed' && failed)
          || kind === filter;
        row.hidden = !show;
      });
    }
    buttons.forEach(function (button) {
      button.addEventListener('click', function () {
        applyFilter(button.getAttribute('data-history-filter') || 'all');
      });
    });
    function fillList(list, rows) {
      list.textContent = '';
      rows.forEach(function (row) {
        var item = document.createElement('li');
        var code = document.createElement('code');
        code.textContent = row.path || '';
        item.appendChild(code);
        if (row.hash) {
          var small = document.createElement('small');
          small.textContent = row.hash;
          item.appendChild(document.createTextNode(' '));
          item.appendChild(small);
        }
        list.appendChild(item);
      });
    }
    root.querySelectorAll('details[data-history-files]').forEach(function (box) {
      box.addEventListener('toggle', function () {
        if (!box.open || box.getAttribute('data-history-loaded') === '1' || !window.fetch) return;
        box.setAttribute('data-history-loaded', '1');
        var list = box.querySelector('ul');
        list.textContent = <?php echo json_encode(bakery_t('common.loading')); ?>;
        fetch('?live_history_files=1&id=' + encodeURIComponent(box.getAttribute('data-history-files') || ''), { cache: 'no-store', credentials: 'same-origin' })
          .then(function (response) { return response.ok ? response.json() : null; })
          .then(function (data) {
            if (!data || !Array.isArray(data.rows)) throw new Error('unavailable');
            fillList(list, data.rows);
          })
          .catch(function () {
            list.textContent = <?php echo json_encode(bakery_t('common.unavailable')); ?>;
            box.removeAttribute('data-history-loaded');
          });
      });
    });
  }());
  </script>
  <?php endif; ?>
</details>
<?php endif; ?>
</section>
<?php
    $phoneCtx['admin_html'] = (string)ob_get_clean();
}

require_once 'includes/header.php';
require_once 'includes/nav.php';
bakery_manager_phone_render($phoneCtx);
require_once 'includes/footer.php';
