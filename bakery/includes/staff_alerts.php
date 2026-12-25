<?php
/**
 * Staff alerts — the "what needs my attention" loop for the people who own it.
 *
 * Exceptions are already recomputed live everywhere (dashboard, Daily Run,
 * Manager Mode) and ownership lives in manager_exception_work, but nobody is
 * pinged. This helper merges both sources into one alert list for the signed-in
 * staff member:
 *
 *   live operational facts (today + tomorrow) that are critical/warning
 *   + open exception work assigned to this user (any recent date)
 *   + new customers from a sales sign-up link who wait for a manager OK
 *
 * Invariants preserved:
 *   - Alerts derive from LIVE exceptions. Completing exception work never
 *     suppresses an alert whose underlying fact is still true.
 *   - An assignment whose fact is gone no longer pings anyone.
 *   - Runtime-tolerant: missing tables degrade to available=false / empty list.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/operational_exceptions.php';

if (!function_exists('bakery_manager_exception_key')) {
    require_once __DIR__ . '/manager_mode.php';
}

/** Roles whose work the alert bell represents (exception owners). */
function bakery_staff_alerts_role_eligible(?array $user): bool
{
    if (!$user) {
        return false;
    }
    return in_array((string)($user['role_slug'] ?? ''), ['administrator', 'manager'], true);
}

/**
 * Pure ranking so the bell reads top-down: mine first, then loudest.
 * Assigned items sort by due date; situational by severity, then date.
 *
 * @param list<array<string, mixed>> $alerts
 * @return list<array<string, mixed>>
 */
function bakery_staff_alerts_rank(array $alerts): array
{
    $severityRank = ['critical' => 0, 'warning' => 1, 'info' => 2];
    usort($alerts, static function (array $a, array $b) use ($severityRank): int {
        if (!empty($a['assigned']) !== !empty($b['assigned'])) {
            return !empty($a['assigned']) ? -1 : 1;
        }
        $ra = $severityRank[(string)($a['severity'] ?? '')] ?? 9;
        $rb = $severityRank[(string)($b['severity'] ?? '')] ?? 9;
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }
        $dueA = (string)($a['due_at'] ?? '');
        $dueB = (string)($b['due_at'] ?? '');
        if (($dueA !== '') !== ($dueB !== '')) {
            return $dueA !== '' ? -1 : 1;
        }
        if ($dueA !== '' && $dueA !== $dueB) {
            return strcmp($dueA, $dueB);
        }
        $dateCmp = strcmp((string)($a['date'] ?? ''), (string)($b['date'] ?? ''));
        if ($dateCmp !== 0) {
            return $dateCmp;
        }
        return strcmp((string)($a['title'] ?? ''), (string)($b['title'] ?? ''));
    });
    return $alerts;
}

/**
 * The viewer's role home (manager.php for a manager), never a page their role
 * cannot open. Falls back to index.php when the role helper is not loaded.
 *
 * @param array<string, mixed>|null $user bakery_current_user() shape
 */
function bakery_staff_alerts_home_path(?array $user): string
{
    $role = (string)($user['role_slug'] ?? '');
    $home = function_exists('bakery_role_home') ? (string)bakery_role_home($role) : 'index.php';
    return $home !== '' ? $home : 'index.php';
}

/**
 * Server-rendered shell for the nav bell. The badge and panel fill in from
 * staff_alerts_api.php via includes/staff_alerts.js; without JS or when the
 * endpoint is unavailable the button stays hidden.
 *
 * @param array<string, mixed>|null $user Defaults to the signed-in user
 */
function bakery_staff_alerts_nav_html(?array $user = null): string
{
    if (!defined('BASE_URL')) {
        return '';
    }
    if ($user === null && function_exists('bakery_current_user')) {
        $user = bakery_current_user();
    }
    $t = static function (string $key, string $fallback): string {
        return function_exists('bakery_t') ? (string)bakery_t($key) : $fallback;
    };
    $endpoint = htmlspecialchars(BASE_URL . 'staff_alerts_api.php?action=summary', ENT_QUOTES, 'UTF-8');
    $aria = htmlspecialchars($t('nav.alerts_aria', 'Needs attention'), ENT_QUOTES, 'UTF-8');
    $panelTitle = htmlspecialchars($t('alerts.panel_title', 'Needs attention'), ENT_QUOTES, 'UTF-8');
    // The footer opens the viewer's own home. The dashboard label stays only where home is the dashboard.
    $homePath = bakery_staff_alerts_home_path($user);
    $viewAll = htmlspecialchars(
        $homePath === 'index.php' ? $t('alerts.view_all', 'Open Operations Dashboard') : $t('ux.manager.open_home', 'Open Manager Mode'),
        ENT_QUOTES,
        'UTF-8'
    );

    return '<div class="bakery-nav__alerts js-staff-alerts" data-endpoint="' . $endpoint . '">'
        . '<button type="button" class="bakery-nav__alerts-toggle" aria-expanded="false"'
        . ' aria-controls="staffAlertsPanel" hidden>'
        . '<svg class="bakery-nav__alerts-icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false">'
        . '<path fill="currentColor" d="M12 22a2.4 2.4 0 0 0 2.4-2.4H9.6A2.4 2.4 0 0 0 12 22Zm7-5.2v-1l-1.6-1.6v-4A5.6 5.6 0 0 0 13.6 4.7V3.9a1.6 1.6 0 1 0-3.2 0v.8A5.6 5.6 0 0 0 6.6 10.2v4L5 15.8v1Z"/>'
        . '</svg>'
        . '<span class="bakery-nav__alerts-badge" hidden></span>'
        . '<span class="sf-sr-only">' . $aria . '</span>'
        . '</button>'
        . '<div class="bakery-nav__alerts-panel" id="staffAlertsPanel" hidden>'
        . '<p class="bakery-nav__alerts-title">' . $panelTitle . '</p>'
        . '<ul class="bakery-nav__alerts-list"></ul>'
        . '<a class="bakery-nav__alerts-footer" href="' . htmlspecialchars(BASE_URL . $homePath, ENT_QUOTES, 'UTF-8') . '">' . $viewAll . '</a>'
        . '</div>'
        . '</div>';
}

/**
 * Collect alerts for a staff user across today + tomorrow plus any open
 * assignment dates. See file header for the contract.
 *
 * @param array<string, mixed>|null $user bakery_current_user() shape
 * @return array{
 *   available:bool,
 *   today:string,
 *   counts:array{total:int,critical:int,warning:int,assigned:int},
 *   alerts:list<array<string,mixed>>
 * }
 */
function bakery_staff_alerts_collect(PDO $db, ?array $user, ?string $today = null): array
{
    $today = $today ?: date('Y-m-d');
    $tomorrow = date('Y-m-d', strtotime($today . ' +1 day'));
    $result = [
        'available' => false,
        'today' => $today,
        'counts' => ['total' => 0, 'critical' => 0, 'warning' => 0, 'assigned' => 0],
        'alerts' => [],
    ];
    if (!bakery_staff_alerts_role_eligible($user)) {
        return $result;
    }

    // 1. Dates to look at: the two operating days that matter most, plus any
    //    dates where this user still owns open work (recent past included).
    $dates = [$today, $tomorrow];
    $assignmentsByDate = [];
    try {
        $assignmentsByDate = bakery_staff_alerts_open_assignments($db, (int)$user['id'], $today);
        foreach (array_keys($assignmentsByDate) as $assignedDate) {
            if (!in_array($assignedDate, $dates, true)) {
                $dates[] = $assignedDate;
            }
        }
    } catch (Throwable $e) {
        error_log('staff alerts assignments: ' . $e->getMessage());
    }

    // 2. Live exceptions per date (computed once, shared).
    $liveByDate = [];
    foreach ($dates as $date) {
        try {
            $exceptions = bakery_ops_exceptions_for_date($db, $date, null);
        } catch (Throwable $e) {
            error_log('staff alerts exceptions ' . $date . ': ' . $e->getMessage());
            continue;
        }
        $byKey = [];
        foreach ($exceptions as $exception) {
            if (!is_array($exception)) {
                continue;
            }
            $byKey[bakery_manager_exception_key($exception, $date)] = $exception;
        }
        $liveByDate[$date] = ['exceptions' => $exceptions, 'by_key' => $byKey];
    }

    // 3. Situational alerts: critical/warning facts on the two focus dates.
    $alerts = [];
    $seen = [];
    foreach ([$today, $tomorrow] as $focusDate) {
        if (!isset($liveByDate[$focusDate])) {
            continue;
        }
        foreach ($liveByDate[$focusDate]['exceptions'] as $exception) {
            $severity = (string)($exception['severity'] ?? '');
            if (!in_array($severity, ['critical', 'warning'], true)) {
                continue;
            }
            $key = bakery_manager_exception_key($exception, $focusDate);
            $seen[$key] = true;
            $alerts[] = bakery_staff_alerts_build_alert($exception, $focusDate, $today);
        }
    }

    // 4. Personal alerts: open work assigned to me whose fact is STILL live.
    //    Includes info-severity facts I own; drops assignments whose fact is gone.
    foreach ($assignmentsByDate as $assignedDate => $rows) {
        if (!isset($liveByDate[$assignedDate])) {
            continue;
        }
        foreach ($rows as $row) {
            $key = (string)$row['exception_key'];
            if (!isset($liveByDate[$assignedDate]['by_key'][$key])) {
                continue; // fact resolved — nobody should keep being pinged
            }
            if (isset($seen[$key])) {
                // Already listed; upgrade it to "mine".
                foreach ($alerts as &$alert) {
                    if ((string)($alert['key'] ?? '') === $key && (string)($alert['date'] ?? '') === (string)$assignedDate) {
                        $alert['assigned'] = true;
                        $alert['acknowledged'] = !empty($row['acknowledged_at']);
                        $alert['due_at'] = $row['due_at'] ? (string)$row['due_at'] : '';
                        $alert['due_label'] = bakery_staff_alerts_due_label($row['due_at']);
                    }
                }
                unset($alert);
                continue;
            }
            $seen[$key] = true;
            $alert = bakery_staff_alerts_build_alert(
                $liveByDate[$assignedDate]['by_key'][$key],
                (string)$assignedDate,
                $today
            );
            $alert['assigned'] = true;
            $alert['acknowledged'] = !empty($row['acknowledged_at']);
            $alert['due_at'] = $row['due_at'] ? (string)$row['due_at'] : '';
            $alert['due_label'] = bakery_staff_alerts_due_label($row['due_at']);
            $alerts[] = $alert;
        }
    }

    // 5. New customers from a sales sign-up link who wait for a manager OK (#229).
    foreach (bakery_staff_alerts_signups_waiting($db, $today) as $signupAlert) {
        $alerts[] = $signupAlert;
    }
    // 6. New customers (confirmed in the last 30 days) with orders on a day no driver covers (#231).
    foreach (bakery_staff_alerts_new_customers_off_route($db, $today) as $routeAlert) {
        $alerts[] = $routeAlert;
    }
    // 7. A store skipped or paused a date that still has a route stop.
    foreach (bakery_staff_alerts_portal_skip_stops($db, $today) as $skipAlert) {
        $alerts[] = $skipAlert;
    }
    // 8. Open portal change requests. Loop 01's cut-off narrows this later.
    foreach (bakery_staff_alerts_change_requests($db, $today) as $requestAlert) {
        $alerts[] = $requestAlert;
    }

    $result['available'] = $liveByDate !== [];
    $alerts = bakery_staff_alerts_rank($alerts);

    $counts = ['total' => count($alerts), 'critical' => 0, 'warning' => 0, 'assigned' => 0];
    foreach ($alerts as $alert) {
        if (($alert['severity'] ?? '') === 'critical') {
            $counts['critical']++;
        }
        if (($alert['severity'] ?? '') === 'warning') {
            $counts['warning']++;
        }
        if (!empty($alert['assigned'])) {
            $counts['assigned']++;
        }
    }
    $result['counts'] = $counts;

    $maxAlerts = 12;
    if (count($alerts) > $maxAlerts) {
        $homePath = bakery_staff_alerts_home_path($user);
        $overflow = [
            'key' => 'overflow',
            'type' => 'overflow',
            'date' => '',
            'day_label' => '',
            'severity' => 'info',
            'title' => '+' . (count($alerts) - $maxAlerts),
            'detail' => function_exists('bakery_t')
                ? (string)bakery_t($homePath === 'index.php' ? 'alerts.overflow_detail' : 'ux.manager.overflow_home')
                : 'more situations on the dashboard',
            'href' => (defined('BASE_URL') ? BASE_URL : '') . $homePath,
            'assigned' => false,
            'acknowledged' => false,
            'due_at' => '',
        ];
        $alerts = array_slice($alerts, 0, $maxAlerts);
        $alerts[] = $overflow;
    }

    $result['alerts'] = $alerts;
    return $result;
}

/**
 * Sign-ups from a sales lead that wait for a manager to confirm their
 * deliveries (#229). A live fact: the alert leaves once the sign-up is
 * confirmed. Runtime-tolerant when the table is not installed yet.
 *
 * @return list<array<string, mixed>>
 */
function bakery_staff_alerts_new_customers_off_route(PDO $db, string $today): array
{
    if (!function_exists('table_exists') || !table_exists($db, 'lead_signups') || !table_exists($db, 'standing_routes')) {
        return [];
    }
    try {
        $rows = $db->query(
            "SELECT c.id, c.name, so.day_of_week
             FROM lead_signups s
             JOIN customers c ON c.id = s.customer_id AND c.is_active = 1
             JOIN standing_orders so ON so.customer_id = c.id AND so.quantity > 0
             WHERE s.confirmed_at >= NOW() - INTERVAL 30 DAY
               AND NOT EXISTS (
                 SELECT 1 FROM standing_routes sr
                 WHERE sr.customer_id = c.id
                   AND (sr.day_of_week = so.day_of_week OR (so.day_of_week IN (0, 7) AND sr.day_of_week IN (0, 7)))
               )
             GROUP BY c.id, c.name, so.day_of_week
             ORDER BY c.name, so.day_of_week"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('staff alerts off route: ' . $e->getMessage());
        return [];
    }
    $byCustomer = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        $byCustomer[$id]['name'] = (string)$row['name'];
        $byCustomer[$id]['days'][] = (int)$row['day_of_week'] === 0 ? 7 : (int)$row['day_of_week'];
    }
    $labels = function_exists('bakery_day_names') ? bakery_day_names(true) : [];
    $alerts = [];
    foreach ($byCustomer as $id => $info) {
        $days = implode(', ', array_map(static function ($d) use ($labels) { return $labels[$d] ?? (string)$d; }, array_unique($info['days'])));
        $alerts[] = [
            'key' => 'new_customer_off_route:' . $id,
            'type' => 'new_customer_off_route',
            'date' => $today,
            'day_label' => bakery_staff_alerts_day_label($today, $today),
            'severity' => 'warning',
            'title' => function_exists('bakery_t') ? (string)bakery_t('signup.alert_route_title', ['name' => $info['name']]) : 'New customer not on a route: ' . $info['name'],
            'detail' => function_exists('bakery_t') ? (string)bakery_t('signup.alert_route_detail', ['days' => $days]) : 'No driver on ' . $days,
            'count' => null,
            'href' => (defined('BASE_URL') ? BASE_URL : '') . 'customer_record.php?customer_id=' . $id,
            'stage' => '',
            'assigned' => false,
            'acknowledged' => false,
            'due_at' => '',
            'due_label' => '',
        ];
    }
    return $alerts;
}

/**
 * Portal skip or pause on a date that still has an open route stop.
 * One query via bakery_portal_skip_stops_still_on_route. Removing the stop
 * is always a manager tap on Service Issues.
 *
 * @return list<array<string, mixed>>
 */
function bakery_staff_alerts_portal_skip_stops(PDO $db, string $today): array
{
    if (!function_exists('bakery_portal_skip_stops_still_on_route')
        || !function_exists('bakery_service_issues_text')) {
        require_once __DIR__ . '/customer_delivery_issues.php';
    }
    if (!function_exists('bakery_portal_skip_stops_still_on_route')) {
        return [];
    }
    $alerts = [];
    foreach (bakery_portal_skip_stops_still_on_route($db, $today) as $row) {
        $day = function_exists('bakery_service_issues_date_label')
            ? bakery_service_issues_date_label((string)$row['delivery_date'], true, false)
            : (string)$row['delivery_date'];
        $isPause = (string)$row['kind'] === 'pause';
        $titleParams = [
            'store' => (string)$row['customer_name'],
            'day' => $day,
            'driver' => (string)$row['driver_name'],
        ];
        $title = function_exists('bakery_service_issues_text')
            ? bakery_service_issues_text(
                $isPause ? 'alerts.portal_pause_title' : 'alerts.portal_skip_title',
                $titleParams,
                $isPause
                    ? ':store paused :day; the stop is still on :driver\'s route'
                    : ':store skipped :day; the stop is still on :driver\'s route',
                $isPause
                    ? ':store pausó el :day; la parada sigue en la ruta de :driver'
                    : ':store saltó el :day; la parada sigue en la ruta de :driver'
            )
            : ((string)$row['customer_name'] . ($isPause ? ' paused ' : ' skipped ') . $day . '; the stop is still on ' . (string)$row['driver_name'] . '\'s route');
        $alerts[] = [
            'key' => 'portal_skip_stop:' . (int)$row['daily_order_id'],
            'type' => 'portal_skip_stop',
            'date' => (string)$row['delivery_date'],
            'day_label' => bakery_staff_alerts_day_label((string)$row['delivery_date'], $today),
            'severity' => 'warning',
            'title' => $title,
            'detail' => function_exists('bakery_service_issues_text')
                ? bakery_service_issues_text(
                    'alerts.portal_skip_detail',
                    [],
                    'Remove the stop so the driver does not go.',
                    'Quita la parada para que el repartidor no vaya.'
                )
                : 'Remove the stop so the driver does not go.',
            'count' => null,
            'href' => (defined('BASE_URL') ? BASE_URL : '') . 'service_issues.php?view=stops&order_id=' . (int)$row['daily_order_id'],
            'stage' => '',
            'assigned' => false,
            'acknowledged' => false,
            'due_at' => '',
            'due_label' => '',
            'action' => 'remove_stop',
            'action_label' => function_exists('bakery_service_issues_text')
                ? bakery_service_issues_text('issue.remove_stop', [], 'Remove stop', 'Quitar parada')
                : 'Remove stop',
            'daily_order_id' => (int)$row['daily_order_id'],
        ];
    }
    return $alerts;
}

/**
 * One summary alert for recent open change requests. One query.
 * Older pending rows stay on the Requests tab and do not fill the bell.
 *
 * @return list<array<string, mixed>>
 */
function bakery_staff_alerts_change_requests(PDO $db, string $today): array
{
    if (!function_exists('table_exists') || !table_exists($db, 'customer_change_requests')) {
        return [];
    }
    if (!function_exists('bakery_change_request_needs_staff_alert')
        || !function_exists('bakery_service_issues_text')) {
        require_once __DIR__ . '/customer_delivery_issues.php';
    }
    $from = date('Y-m-d', strtotime($today . ' -1 day'));
    try {
        $stmt = $db->prepare(
            'SELECT r.id, r.order_date, r.status, r.created_at
             FROM customer_change_requests r
             WHERE r.status = \'pending\' AND r.order_date >= ?
             ORDER BY r.created_at DESC, r.id DESC'
        );
        $stmt->execute([$from]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('staff alerts change requests: ' . $e->getMessage());
        return [];
    }
    $waiting = 0;
    foreach ($rows as $row) {
        if (!function_exists('bakery_change_request_needs_staff_alert')
            || bakery_change_request_needs_staff_alert($row, $today)) {
            $waiting++;
        }
    }
    if ($waiting <= 0) {
        return [];
    }
    return [[
        'key' => 'change_requests_waiting',
        'type' => 'change_request',
        'date' => $today,
        'day_label' => bakery_staff_alerts_day_label($today, $today),
        'severity' => 'warning',
        'title' => function_exists('bakery_service_issues_text')
            ? bakery_service_issues_text(
                'alerts.change_requests_title',
                ['count' => $waiting],
                ':count store requests waiting',
                ':count solicitudes de tiendas esperando'
            )
            : ($waiting . ' store requests waiting'),
        'detail' => function_exists('bakery_service_issues_text')
            ? bakery_service_issues_text(
                'alerts.change_requests_detail',
                [],
                'Open the requests list.',
                'Abre la lista de solicitudes.'
            )
            : 'Open the requests list.',
        'count' => $waiting,
        'href' => (defined('BASE_URL') ? BASE_URL : '') . 'service_issues.php?view=requests',
        'stage' => '',
        'assigned' => false,
        'acknowledged' => false,
        'due_at' => '',
        'due_label' => '',
    ]];
}

function bakery_staff_alerts_signups_waiting(PDO $db, string $today): array
{
    if (!function_exists('table_exists') || !table_exists($db, 'lead_signups')) {
        return [];
    }
    try {
        // An archived store's sign-up cannot be confirmed, so it stops ringing (F81).
        $archivedFilter = (function_exists('column_exists') && column_exists($db, 'customers', 'archived_at'))
            ? ' AND (c.id IS NULL OR c.archived_at IS NULL)'
            : '';
        $rows = $db->query(
            'SELECT s.id, s.lead_id, s.completed_at, l.external_id,
                    COALESCE(c.name, l.customer_name) AS name
             FROM lead_signups s
             JOIN leads l ON l.id = s.lead_id
             LEFT JOIN customers c ON c.id = s.customer_id
             WHERE s.completed_at IS NOT NULL AND s.confirmed_at IS NULL' . $archivedFilter . '
             ORDER BY s.completed_at, s.id
             LIMIT 20'
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('staff alerts sign-ups: ' . $e->getMessage());
        return [];
    }
    $alerts = [];
    foreach ($rows as $row) {
        $date = substr((string)$row['completed_at'], 0, 10);
        $leadKey = trim((string)($row['external_id'] ?? ''));
        if ($leadKey === '') {
            $leadKey = (string)(int)$row['lead_id'];
        }
        $t = static function (string $key, array $params, string $fallback): string {
            return function_exists('bakery_t') ? (string)bakery_t($key, $params) : $fallback;
        };
        $alerts[] = [
            'key' => 'lead_signup:' . (int)$row['id'],
            'type' => 'lead_signup',
            'date' => $date,
            'day_label' => bakery_staff_alerts_day_label($date, $today),
            'severity' => 'warning',
            'title' => $t('signup.alert_title', ['name' => (string)$row['name']], 'New customer sign-up: ' . (string)$row['name']),
            'detail' => $t('signup.alert_detail', [], 'Confirm their zone, price, and first deliveries.'),
            'count' => null,
            'href' => (defined('BASE_URL') ? BASE_URL : '') . 'leads.php?lead=' . rawurlencode($leadKey) . '#signup',
            'stage' => '',
            'assigned' => false,
            'acknowledged' => false,
            'due_at' => '',
            'due_label' => '',
        ];
    }
    return $alerts;
}

/**
 * Open exception work assigned to one user, grouped by operating_date.
 * Recent past stays included so yesterday's handoff can still ping.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function bakery_staff_alerts_open_assignments(PDO $db, int $userId, string $today): array
{
    if ($userId <= 0 || !table_exists($db, 'manager_exception_work')) {
        return [];
    }
    $from = date('Y-m-d', strtotime($today . ' -2 days'));
    $to = date('Y-m-d', strtotime($today . ' +7 days'));
    $stmt = $db->prepare(
        "SELECT exception_key, operating_date, acknowledged_at, due_at
         FROM manager_exception_work
         WHERE assigned_to_user_id = ? AND completed_at IS NULL
           AND operating_date BETWEEN ? AND ?
         ORDER BY operating_date, due_at"
    );
    $stmt->execute([$userId, $from, $to]);
    $grouped = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $grouped[(string)$row['operating_date']][] = $row;
    }
    return $grouped;
}

/**
 * Normalize one exception into the wire shape the bell panel renders.
 *
 * @param array<string, mixed> $exception
 * @return array<string, mixed>
 */
function bakery_staff_alerts_build_alert(array $exception, string $date, string $today): array
{
    return [
        'key' => bakery_manager_exception_key($exception, $date),
        'type' => (string)($exception['type'] ?? ''),
        'date' => $date,
        'day_label' => bakery_staff_alerts_day_label($date, $today),
        'severity' => in_array((string)($exception['severity'] ?? ''), ['critical', 'warning', 'info'], true)
            ? (string)$exception['severity']
            : 'warning',
        'title' => (string)($exception['title'] ?? ''),
        'detail' => (string)($exception['detail'] ?? ''),
        'count' => $exception['count'] ?? null,
        'href' => (string)($exception['href'] ?? ''),
        'stage' => (string)($exception['stage'] ?? ''),
        'assigned' => false,
        'acknowledged' => false,
        'due_at' => '',
        'due_label' => '',
    ];
}

/** Server-side localized "due" phrase so the client never formats strings. */
function bakery_staff_alerts_due_label($dueAt): string
{
    $dueAt = trim((string)$dueAt);
    if ($dueAt === '' || !function_exists('bakery_t')) {
        return '';
    }
    $when = function_exists('format_date') ? format_date($dueAt, 'M j g:i A') : $dueAt;
    return (string)bakery_t('alerts.due', ['date' => $when]);
}

function bakery_staff_alerts_day_label(string $date, string $today): string
{
    if ($date === $today) {
        return function_exists('bakery_t') ? (string)bakery_t('common.today') : 'Today';
    }
    if ($date === date('Y-m-d', strtotime($today . ' +1 day'))) {
        return function_exists('bakery_t') ? (string)bakery_t('alerts.tomorrow') : 'Tomorrow';
    }
    return function_exists('format_date') ? format_date($date, 'D, M j') : $date;
}
