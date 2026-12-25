<?php
/**
 * Phone-first Manager workspace — dated boards on manager.php for the manager role.
 * Mutations reuse Driver Assignment, dated order helpers, skip, and delivery recovery.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/driver_assignments.php';
require_once __DIR__ . '/customer_order_mutations.php';
require_once __DIR__ . '/delivery_skip.php';
require_once __DIR__ . '/demand_confirmation.php';
require_once __DIR__ . '/sfb_origin.php';
require_once __DIR__ . '/product_inventory.php';
require_once __DIR__ . '/route_manager_cash.php';
require_once __DIR__ . '/cod_turnins.php';
require_once __DIR__ . '/payment_terms.php';
require_once __DIR__ . '/production_cadence.php';
require_once __DIR__ . '/operating_today.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/morning_brief.php';
// The brief reads yesterday's recorded and turned-in cash from the money day
// when it is loaded; the manager pages load it so the brief can name who
// still has cash to reconcile.
require_once __DIR__ . '/money_day.php';

function bakery_manager_is_phone_workspace(): bool
{
    return function_exists('bakery_user_has_role') && bakery_user_has_role(['manager']);
}

/** @return list<string> */
function bakery_manager_phone_views(): array
{
    return ['today', 'routes', 'kitchen', 'missed'];
}

function bakery_manager_phone_view(?string $raw): string
{
    $view = strtolower(trim((string)$raw));
    return in_array($view, bakery_manager_phone_views(), true) ? $view : 'today';
}

function bakery_manager_phone_sheet(?string $raw): string
{
    $sheet = strtolower(trim((string)$raw));
    return in_array($sheet, ['move', 'qty', 'skip', 'close'], true) ? $sheet : '';
}

function bakery_manager_phone_h($value): string
{
    return bakery_ui_h($value);
}

function bakery_manager_phone_href(string $date, string $view = 'today', array $extra = []): string
{
    $query = array_merge(['date' => $date, 'view' => $view], $extra);
    return (defined('BASE_URL') ? BASE_URL : '') . 'manager.php?' . http_build_query($query);
}

/**
 * False when an administrator's focused mode (Production, Delivery) would refuse
 * this link, so the phone home does not draw a button that bounces (F04).
 * Every other role, and Full mode, gets true.
 */
function bakery_manager_phone_link_ok(string $href): bool
{
    return !function_exists('bakery_admin_workspace_mode_allows_href')
        || bakery_admin_workspace_mode_allows_href($href);
}

function bakery_manager_phone_date_label(string $date, bool $short = false): string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$dt) {
        return $date;
    }
    $locale = (function_exists('bakery_locale') && bakery_locale() === 'es') ? 'es_MX' : 'en_US';
    if (class_exists('IntlDateFormatter')) {
        $fmt = new IntlDateFormatter(
            $locale,
            $short ? IntlDateFormatter::MEDIUM : IntlDateFormatter::FULL,
            IntlDateFormatter::NONE
        );
        $label = $fmt ? $fmt->format($dt) : false;
        if (is_string($label) && $label !== '') {
            return $label;
        }
    }
    // No intl extension: keep the date readable in the active language.
    if (function_exists('bakery_localized_date_label')) {
        return bakery_localized_date_label($dt, !$short, true);
    }
    return $dt->format('Y-m-d');
}

function bakery_manager_phone_tomorrow_needs_work(?array $tomorrow): bool
{
    $state = (string)($tomorrow['state'] ?? 'unavailable');
    return in_array($state, ['not_generated', 'incomplete', 'ready_unconfirmed', 'confirmed_with_changes'], true);
}

function bakery_manager_phone_run_finished(array $ctx): bool
{
    $date = (string)($ctx['date'] ?? '');
    $today = (string)($ctx['today'] ?? date('Y-m-d'));
    if ($date !== '' && $date < $today) {
        return true;
    }
    $pending = (int)($ctx['pending'] ?? 0);
    $inTransit = (int)($ctx['inTransit'] ?? 0);
    $delivered = (int)($ctx['delivered'] ?? 0);
    $failed = (int)($ctx['failed'] ?? 0);
    return $pending === 0 && $inTransit === 0 && ($delivered + $failed) > 0;
}

/**
 * @param list<array<string,mixed>> $rows
 * @return list<array<string,mixed>>
 */
function bakery_manager_phone_short_products(array $rows, int $limit = 8): array
{
    $short = [];
    foreach ($rows as $row) {
        if ((int)($row['remaining_quantity'] ?? 0) > 0) {
            $short[] = $row;
        }
    }
    return array_slice($short, 0, $limit);
}

/**
 * Read one command-center metric and keep its state. A missing stage, a
 * missing metric or an unavailable cell comes back as state "unavailable"
 * with a null value, never as 0.
 *
 * @param array<string,array<string,mixed>> $stageByKey Command-center stages keyed by stage key
 * @return array{value:?int,state:string}
 */
function bakery_manager_phone_metric_cell(array $stageByKey, string $stageKey, string $metricKey): array
{
    $cell = $stageByKey[$stageKey]['metrics'][$metricKey] ?? null;
    if (!is_array($cell)) {
        return ['value' => null, 'state' => 'unavailable'];
    }
    $state = (string)($cell['state'] ?? 'ready');
    if ($state === 'unavailable') {
        return ['value' => null, 'state' => 'unavailable'];
    }
    $value = $cell['value'] ?? null;
    if ($value === null) {
        // "empty" means no applicable records, which is an honest zero.
        return $state === 'empty' ? ['value' => 0, 'state' => 'empty'] : ['value' => null, 'state' => 'unavailable'];
    }
    return ['value' => (int)$value, 'state' => $state];
}

/** @param array{value:?int,state:string}|null $cell */
function bakery_manager_phone_cell_known(?array $cell): bool
{
    return is_array($cell) && ($cell['state'] ?? '') !== 'unavailable' && ($cell['value'] ?? null) !== null;
}

/**
 * Whether anyone recorded production, packing and loads for a date. Decided by
 * whether a ledger row exists, never by its value:
 * - production: an inventory_movements row with movement_type 'production' for the delivery date;
 * - pack: a pack_progress row for pack_date;
 * - loads: a driver_loads row for the delivery date.
 * Each is "recorded", "not_recorded" or "unavailable" (table missing or query failed).
 *
 * @return array{production:string,pack:string,loads:string}
 */
function bakery_manager_phone_recording(PDO $db, string $date): array
{
    return bakery_operating_recording($db, $date);
}

/**
 * Stage state for a recorded step. Only rows that cover their requirement count
 * as done, and a step nobody recorded is never "done" and never "open" with 0.
 *
 * @param list<array{required:int,done:int}> $rows
 * @return array{state:string,covered:int,rows:int}
 *   state is one of not_recorded, unavailable, empty, done, open
 */
function bakery_manager_phone_stage_state(string $recording, array $rows): array
{
    $needed = 0;
    $covered = 0;
    foreach ($rows as $row) {
        $required = (int)($row['required'] ?? 0);
        if ($required <= 0) {
            continue;
        }
        $needed++;
        if ((int)($row['done'] ?? 0) >= $required) {
            $covered++;
        }
    }
    if ($recording === 'unavailable') {
        $state = 'unavailable';
    } elseif ($recording !== 'recorded') {
        $state = 'not_recorded';
    } elseif ($needed === 0) {
        $state = 'empty';
    } elseif ($covered === $needed) {
        $state = 'done';
    } else {
        $state = 'open';
    }
    return ['state' => $state, 'covered' => $covered, 'rows' => $needed];
}

/**
 * Exception types on the Missed desk that only fire because nobody records that
 * step for the date. They stay listed, grouped in one collapsed row.
 *
 * @param array<string,string> $recording Result of bakery_manager_phone_recording()
 * @return list<string>
 */
function bakery_manager_phone_untracked_exception_types(array $recording): array
{
    $types = [];
    if (($recording['production'] ?? '') === 'not_recorded') {
        $types[] = 'production_fg_shortfall';
    }
    foreach (bakery_operating_floor_untracked_types() as $type) {
        $types[] = $type;
    }
    return $types;
}

/**
 * Counts from the phone's own origin-filtered assignment rows, so the scores
 * match the Routes and Missed tabs.
 *
 * @param array<int,list<array<string,mixed>>> $driverStops
 * @return array{assigned:int,pending:int,in_transit:int,delivered:int,failed:int}
 */
function bakery_manager_phone_stop_counts(array $driverStops): array
{
    $counts = ['assigned' => 0, 'pending' => 0, 'in_transit' => 0, 'delivered' => 0, 'failed' => 0];
    foreach ($driverStops as $stops) {
        foreach ((array)$stops as $stop) {
            $counts['assigned']++;
            $status = strtolower(trim((string)($stop['delivery_status'] ?? 'pending')));
            if (isset($counts[$status]) && $status !== 'assigned') {
                $counts[$status]++;
            }
        }
    }
    return $counts;
}

/**
 * Missed score: failed stops, plus pending stops once the route is finished
 * or the day is over. Stops with no driver are a separate count.
 * A pending row counts early when it is flagged missed (its own route finished).
 *
 * @param array{failed?:list<mixed>,pending?:list<mixed>,unassigned?:list<mixed>} $missed
 * @return array{count:int,loud:bool}
 */
function bakery_manager_phone_missed_score(array $missed, bool $runFinished, bool $assignmentsExist): array
{
    $failed = count($missed['failed'] ?? []);
    $pending = 0;
    foreach ($missed['pending'] ?? [] as $row) {
        if ($runFinished || (is_array($row) && !empty($row['missed']))) {
            $pending++;
        }
    }
    $count = $failed + $pending;
    return [
        'count' => $count,
        'loud' => $count > 0,
    ];
}

/**
 * @param array<string,mixed> $base
 * @return array<string,mixed>
 */
function bakery_manager_phone_build(PDO $db, array $base): array
{
    $date = (string)($base['date'] ?? date('Y-m-d'));
    // Personalizar (a browser cookie) may pick the tab when the URL names none; ?view always wins.
    $cardPrefs = is_array($base['card_prefs'] ?? null) ? $base['card_prefs'] : bakery_manager_card_prefs_from_request();
    $defaultView = $cardPrefs['default_tab'] !== '' ? $cardPrefs['default_tab'] : 'today';
    $view = bakery_manager_phone_view((string)($base['view'] ?? ($_GET['view'] ?? $defaultView)));
    $sheet = bakery_manager_phone_sheet((string)($base['sheet'] ?? ($_GET['sheet'] ?? '')));
    $ctx = $base;
    $ctx['card_prefs'] = $cardPrefs;
    $ctx['viewer_role'] = (string)($base['viewer_role'] ?? bakery_manager_card_viewer_role());
    // ?annotate=1 is read-only and only for administrators.
    $ctx['annotate'] = $ctx['viewer_role'] === 'administrator' && (string)($_GET['annotate'] ?? '') === '1';
    // Viewers without the manager nav (administrators) get the four tabs in the page.
    $ctx['show_tabs'] = !bakery_manager_is_phone_workspace();
    $ctx['show_prefs'] = true;
    $ctx['view'] = $view;
    $ctx['sheet'] = $sheet;
    $ctx['driver_stops'] = bakery_manager_phone_driver_stops($db, $date);
    $ctx['missed'] = bakery_manager_phone_missed($db, $date, $ctx['routePlan'] ?? []);
    $ctx = bakery_manager_phone_apply_stop_counts($db, $ctx);
    if (!is_array($ctx['recording'] ?? null)) {
        $ctx['recording'] = bakery_manager_phone_recording($db, $date);
    }
    // The move and skip lists only show inside their sheets, so load them only then.
    // Closeout board, turn-ins and proof photos only show on the Routes tab.
    $ctx['route_facts'] = $view === 'routes' ? bakery_manager_phone_route_facts($db, $date) : null;
    $ctx['close_load_state'] = $sheet === 'close'
        ? bakery_manager_phone_driver_load_state($db, $date, (int)($_GET['driver_id'] ?? 0))
        : null;
    $ctx['movable_stops'] = $sheet === 'move' ? bakery_manager_phone_movable_stops($db, $date) : [];
    $ctx['skip_stops'] = $sheet === 'skip' ? bakery_manager_phone_skip_stops($db, $date) : [];
    $ctx['qty_matches'] = [];
    $ctx['qty_customer'] = null;
    $ctx['qty_items'] = [];
    $ctx['qty_query'] = trim((string)($_GET['q'] ?? ''));
    $qtyCustomerId = (int)($_GET['customer_id'] ?? 0);
    if ($sheet === 'qty') {
        if ($ctx['qty_query'] !== '') {
            $ctx['qty_matches'] = bakery_manager_phone_search_customers($db, $ctx['qty_query']);
        }
        if ($qtyCustomerId > 0) {
            $ctx['qty_customer'] = bakery_manager_phone_customer($db, $qtyCustomerId);
            if ($ctx['qty_customer']) {
                $ctx['qty_items'] = bakery_manager_phone_customer_items($db, $ctx['qty_customer'], $date);
            }
        }
    }
    $tomorrowDate = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    $ctx['tomorrow_date'] = $tomorrowDate;
    $ctx['tomorrow'] = null;
    try {
        $ctx['tomorrow'] = bakery_demand_readiness($db, $tomorrowDate);
    } catch (Throwable $e) {
        error_log('manager phone tomorrow: ' . $e->getMessage());
    }
    $ctx['dateDisplay'] = bakery_manager_phone_date_label($date);
    if (!is_array($ctx['operating'] ?? null)) {
        try {
            $ctx['operating'] = bakery_operating_today($db, $date);
        } catch (Throwable $e) {
            error_log('manager phone operating today: ' . $e->getMessage());
            $ctx['operating'] = null;
        }
    }
    $ctx = bakery_manager_phone_apply_operating($ctx);
    $ctx['run_finished'] = bakery_manager_phone_run_finished($ctx);
    $operatingStops = is_array($ctx['operating']['stops'] ?? null) ? $ctx['operating']['stops'] : null;
    if (is_array($operatingStops) && !empty($ctx['operating']['available'])) {
        $missedCount = (int)($operatingStops['missed'] ?? 0);
        $ctx['missed_score'] = ['count' => $missedCount, 'loud' => $missedCount > 0];
    } else {
        $ctx['missed_score'] = bakery_manager_phone_missed_score(
            $ctx['missed'],
            $ctx['run_finished'],
            !empty($ctx['assignments_exist'])
        );
    }
    $ctx['plan_committed'] = $ctx['plan_committed'] ?? null;
    $ctx['plan_drift'] = (int)($ctx['plan_drift'] ?? 0);
    $ctx['plan_commits_ready'] = $ctx['plan_commits_ready'] ?? null;
    $ctx['plan_commit'] = $ctx['plan_commit'] ?? null;
    if (function_exists('bakery_production_plan_state')) {
        try {
            $planState = bakery_production_plan_state($db, $date);
            $ctx['plan_commits_ready'] = !empty($planState['available']);
            $ctx['plan_committed'] = !empty($planState['commit']);
            $ctx['plan_drift'] = (int)($planState['changed_since']['count'] ?? 0);
            $ctx['plan_commit'] = is_array($planState['commit'] ?? null)
                ? [
                    'committed_at' => (string)($planState['commit']['committed_at'] ?? ''),
                    'committed_by' => bakery_manager_phone_user_name($db, (int)($planState['commit']['committed_by_user_id'] ?? 0)),
                ]
                : null;
        } catch (Throwable $e) {
            error_log('manager phone plan state: ' . $e->getMessage());
        }
    }
    // Kitchen only: the bake that feeds this date and each covered day's changes from standing.
    $ctx['kitchen_cadence'] = bakery_manager_phone_kitchen_cadence($date);
    $ctx['cover_changes'] = $view === 'kitchen'
        ? bakery_manager_phone_cover_changes($db, $ctx['kitchen_cadence']['cover_dates'])
        : [];
    $ctx['counter_pending'] = bakery_manager_phone_counter_pending($db, $date);
    $ctx['next_action'] = bakery_manager_phone_next_action($ctx);
    if (!array_key_exists('own_driver_id', $ctx)) {
        $ctx['own_driver_id'] = bakery_manager_phone_own_driver_id($db);
    }
    $ctx['my_route'] = bakery_manager_phone_own_route_card($ctx, (int)$ctx['own_driver_id']);
    return $ctx;
}

/**
 * Replace the command-center delivery counts with the phone's own
 * origin-filtered rows, so the scores, the ladder and the Missed tab agree.
 *
 * @param array<string,mixed> $ctx
 * @return array<string,mixed>
 */
/**
 * The shared operating-day counts replace the phone's own stop totals so
 * Manager, the Dashboard, and Daily Brief show one number per fact.
 *
 * @param array<string,mixed> $ctx
 * @return array<string,mixed>
 */
function bakery_manager_phone_apply_operating(array $ctx): array
{
    $summary = $ctx['operating'] ?? null;
    if (!is_array($summary) || empty($summary['available'])) {
        return $ctx;
    }
    $stops = is_array($summary['stops'] ?? null) ? $summary['stops'] : [];
    $ctx['unassigned'] = (int)($summary['unassigned_stops'] ?? 0);
    $ctx['assignedStops'] = (int)($stops['total'] ?? 0);
    $ctx['delivered'] = (int)($stops['delivered'] ?? 0);
    $ctx['failed'] = (int)($stops['failed'] ?? 0);
    $ctx['pending'] = (int)($stops['open'] ?? 0);
    $ctx['inTransit'] = 0;
    $ctx['assignments_exist'] = (int)($stops['total'] ?? 0) > 0;
    $finished = is_array($summary['route_finished'] ?? null) ? $summary['route_finished'] : [];
    $dayOver = !empty($summary['day_over']);
    $pendingRows = [];
    foreach ($ctx['missed']['pending'] ?? [] as $row) {
        if (!is_array($row)) {
            $pendingRows[] = $row;
            continue;
        }
        $driverId = (int)($row['driver_id'] ?? 0);
        $row['missed'] = $dayOver || !empty($finished[$driverId]);
        $pendingRows[] = $row;
    }
    if (is_array($ctx['missed'] ?? null)) {
        $ctx['missed']['pending'] = $pendingRows;
    }
    return $ctx;
}

function bakery_manager_phone_apply_stop_counts(PDO $db, array $ctx): array
{
    $stopsAvailable = function_exists('table_exists')
        && table_exists($db, 'daily_order_assignments')
        && table_exists($db, 'daily_orders');
    $ctx['stops_available'] = $stopsAvailable;
    if (!$stopsAvailable) {
        $ctx['assignments_exist'] = false;
        return $ctx;
    }
    $counts = bakery_manager_phone_stop_counts($ctx['driver_stops'] ?? []);
    $ctx['assignments_exist'] = $counts['assigned'] > 0;
    $ctx['assignedStops'] = $counts['assigned'];
    $ctx['pending'] = $counts['pending'];
    $ctx['inTransit'] = $counts['in_transit'];
    $ctx['delivered'] = $counts['delivered'];
    $ctx['failed'] = count($ctx['missed']['failed'] ?? []);
    if (is_array($ctx['routePlan'] ?? null) && array_key_exists('unassigned_count', $ctx['routePlan'])) {
        $ctx['unassigned'] = count($ctx['missed']['unassigned'] ?? []);
    }
    return $ctx;
}

/** @return list<string> Steps the Kitchen tab owns, in ladder order. */
function bakery_manager_phone_kitchen_steps(): array
{
    return ['release', 'drift', 'bake', 'pack'];
}

/**
 * The one next-step ladder. Today shows the first step; Kitchen asks for the
 * same ladder filtered to its own steps ($only), so the two never disagree.
 *
 * Release, bake and pack are skipped (listed in "skipped") when nobody records
 * that step for the date: release needs commits enabled, no commit and saved
 * plan items; bake needs a production movement; pack needs a pack check.
 * Before any assignment exists, unassigned stops are still the next step once
 * the kitchen steps are done, but with the quiet "neutral" tone. A day whose
 * only remaining steps were skipped is never green: in progress and clear use
 * the neutral tone when anything was skipped. Failed stops always win.
 *
 * @param list<string>|null $only Ladder steps to consider; null means all
 * @return array{key:string,href:string,tone:string,count:int,why:string,why_params:array<string,mixed>,skipped:list<string>}
 */
function bakery_manager_phone_next_action(array $ctx, ?array $only = null): array
{
    $date = (string)($ctx['date'] ?? date('Y-m-d'));
    $allow = static function (string $key) use ($only): bool {
        return $only === null || in_array($key, $only, true);
    };
    $failed = (int)($ctx['failed'] ?? 0);
    $unassigned = (int)($ctx['unassigned'] ?? 0);
    $assignmentsExist = array_key_exists('assignments_exist', $ctx)
        ? !empty($ctx['assignments_exist'])
        : ((int)($ctx['assignedStops'] ?? 1) > 0);
    $remaining = (int)($ctx['productionSummary']['remaining'] ?? 0);
    $packRequired = (int)($ctx['packingSummary']['required_lines'] ?? 0);
    $packChecked = (int)($ctx['packingSummary']['checked_lines'] ?? 0);
    $packOpen = max(0, $packRequired - $packChecked);
    $open = (int)($ctx['pending'] ?? 0) + (int)($ctx['inTransit'] ?? 0);
    $recording = is_array($ctx['recording'] ?? null) ? $ctx['recording'] : [];
    $skipped = [];
    $step = static function (string $key, string $href, string $tone, int $count, string $why = '', array $whyParams = []) use (&$skipped): array {
        return [
            'key' => $key,
            'href' => $href,
            'tone' => $tone,
            'count' => $count,
            'why' => $why,
            'why_params' => $whyParams,
            'skipped' => $skipped,
        ];
    };
    if ($allow('missed') && $failed > 0) {
        return $step('missed', bakery_manager_phone_href($date, 'missed'), 'attention', $failed, 'ux.manager.why_missed');
    }
    if ($allow('unassigned') && $unassigned > 0 && $assignmentsExist) {
        return $step('unassigned', bakery_manager_phone_href($date, 'routes'), 'attention', $unassigned, 'ux.manager.why_unassigned');
    }
    $planUncommitted = array_key_exists('plan_committed', $ctx) && $ctx['plan_committed'] === false;
    $dailyOrders = array_key_exists('dailyOrders', $ctx) && $ctx['dailyOrders'] !== null ? (int)$ctx['dailyOrders'] : null;
    // No dated orders yet: releasing a plan would commit nothing to bake. Orders come first.
    if ($allow('no_orders') && $planUncommitted && $dailyOrders === 0) {
        $ordersHref = function_exists('bakery_ops_link_daily_orders')
            ? bakery_ops_link_daily_orders($date, [], 'manager')
            : (defined('BASE_URL') ? BASE_URL : '') . 'daily_orders.php?date=' . rawurlencode($date);
        return $step('no_orders', $ordersHref, 'attention', 0);
    }
    if ($allow('release') && $planUncommitted) {
        // Committing a plan is not a step the floor records.
        $skipped[] = 'release';
    }
    $drift = (int)($ctx['plan_drift'] ?? 0);
    if ($allow('drift') && $drift > 0) {
        $skipped[] = 'drift';
    }
    if ($allow('bake') && $remaining > 0) {
        if (($recording['production'] ?? 'not_recorded') === 'recorded') {
            return $step('bake', bakery_manager_phone_href($date, 'kitchen'), 'attention', $remaining);
        }
        $skipped[] = 'bake';
    }
    if ($allow('pack') && $packOpen > 0) {
        if (($recording['pack'] ?? 'not_recorded') === 'recorded') {
            return $step('pack', bakery_manager_phone_href($date, 'kitchen'), 'attention', $packOpen);
        }
        $skipped[] = 'pack';
    }
    if ($allow('unassigned') && $unassigned > 0) {
        // No route built yet: assigning is still the next thing to do, but it is not loud.
        return $step('unassigned', bakery_manager_phone_href($date, 'routes'), 'neutral', $unassigned, 'ux.manager.why_unassigned');
    }
    // A step nobody recorded is unknown, not done, so the day is never green when one was skipped.
    $doneTone = $skipped === [] ? 'ready' : 'neutral';
    if ($allow('in_progress') && $open > 0) {
        return $step('in_progress', bakery_manager_phone_href($date, 'routes'), $doneTone, $open, 'ux.manager.why_in_progress', ['n' => number_format($open)]);
    }
    return $step('clear', bakery_manager_phone_href($date, 'missed'), $doneTone, 0, 'ux.manager.why_clear');
}

function bakery_manager_phone_counter_pending(PDO $db, string $date): int
{
    if (!function_exists('table_exists') || !table_exists($db, 'counter_orders')) {
        return 0;
    }
    if (!function_exists('bakery_counter_order_list')) {
        require_once __DIR__ . '/counter_orders.php';
    }
    try {
        return count(bakery_counter_order_list($db, 'pending', $date));
    } catch (Throwable $e) {
        error_log('manager phone pickups: ' . $e->getMessage());
        return 0;
    }
}

/** @return array<int,list<array<string,mixed>>> */
function bakery_manager_phone_driver_stops(PDO $db, string $date): array
{
    if (!table_exists($db, 'daily_order_assignments') || !table_exists($db, 'daily_orders')) {
        return [];
    }
    $origin = function_exists('bakery_sfb_ops_origin_clause') ? bakery_sfb_ops_origin_clause('c', $db) : '';
    $has = static function (string $table, string $column) use ($db): bool {
        return function_exists('column_exists') && column_exists($db, $table, $column);
    };
    // Cash columns match route_manager_fetch_deliveries, so the phone and Route
    // Manager compute cash from the same row shape (bakery_manager_phone_shape_stop).
    $hasConfirmed = $has('daily_orders', 'delivery_confirmed_at');
    $hasSquare = $has('daily_orders', 'square_invoice_id');
    $paymentSql = function_exists('bakery_payment_terms_pan_dulce_collection_sql')
        ? bakery_payment_terms_pan_dulce_collection_sql($db)
        : "COALESCE(c.payment_collection, 'cod')";
    $cashStatusSql = route_manager_cash_delivered_status_sql($hasConfirmed);
    $squareSql = $hasSquare
        ? 'do.square_invoice_id, do.square_status, do.square_paid_at'
        : 'NULL AS square_invoice_id, NULL AS square_status, NULL AS square_paid_at';
    $overrideSql = $has('daily_orders', 'cod_square_override_reason') ? 'do.cod_square_override_reason' : 'NULL AS cod_square_override_reason';
    $confirmedSql = $hasConfirmed ? 'do.delivery_confirmed_at' : 'NULL AS delivery_confirmed_at';
    $creditsSql = $has('daily_orders', 'credits_taken_back') ? 'do.credits_taken_back' : 'NULL AS credits_taken_back';
    $stmt = $db->prepare(
        "SELECT doa.driver_id, do.id AS daily_order_id, c.id AS customer_id, c.name AS customer_name,
                COALESCE(doa.delivery_status, 'pending') AS delivery_status, doa.route_order,
                doa.scheduled_delivery_time, doa.actual_delivery_time,
                {$cashStatusSql} AS cash_delivery_status,
                do.amount_collected, {$paymentSql} AS payment_collection,
                do.delivery_order_total, do.total_amount,
                (SELECT COALESCE(SUM(doi.line_total), 0) FROM daily_order_items doi WHERE doi.daily_order_id = do.id) AS order_total_estimate,
                {$squareSql}, {$overrideSql}, {$confirmedSql}, {$creditsSql}
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         JOIN customers c ON c.id = do.customer_id
         {$origin}
         WHERE doa.delivery_date = ?
         ORDER BY doa.driver_id, doa.route_order, c.name"
    );
    $stmt->execute([$date]);
    $byDriver = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byDriver[(int)$row['driver_id']][] = bakery_manager_phone_shape_stop($row);
    }
    return $byDriver;
}

/**
 * One phone stop row with Route Manager's cash keys (square_prepaid,
 * cod_override_reason, normalized payment and amount) from the shared shaper.
 * delivery_status stays the raw assignment status the scores and Missed tab
 * count; cash_delivery_status carries Route Manager's delivered rule for cash
 * and proof.
 *
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function bakery_manager_phone_shape_stop(array $row): array
{
    $shaped = route_manager_cash_shape_row($row) + $row;
    if (!isset($shaped['cash_delivery_status']) || (string)$shaped['cash_delivery_status'] === '') {
        $shaped['cash_delivery_status'] = (string)($row['delivery_status'] ?? 'pending');
    }
    return $shaped;
}

/**
 * Cash for one driver, computed by route_manager_compute_cash_summary on the
 * same rows Route Manager uses (its delivered rule replaces the raw status).
 * The panel shows only when the driver has COD stops or a recorded turn-in.
 *
 * @param list<array<string,mixed>> $stops Rows from bakery_manager_phone_driver_stops
 * @param array{amount:float,recorded_at:string,recorded_by:string}|null $turnin
 * @return array{show:bool,summary:array<string,mixed>,turnin:?array}
 */
function bakery_manager_phone_driver_cash(array $stops, ?array $turnin): array
{
    $rows = [];
    foreach ($stops as $stop) {
        if (!is_array($stop)) {
            continue;
        }
        $stop = bakery_manager_phone_shape_stop($stop);
        $rawStatus = (string)($stop['delivery_status'] ?? 'pending');
        if (!isset($stop['assignment_status']) || (string)$stop['assignment_status'] === '') {
            $stop['assignment_status'] = $rawStatus;
        }
        $stop['delivery_status'] = (string)($stop['cash_delivery_status'] ?? $rawStatus);
        $rows[] = $stop;
    }
    $summary = route_manager_compute_cash_summary($rows, $turnin !== null ? (float)$turnin['amount'] : null);
    return [
        'show' => (int)$summary['cod_stop_count'] > 0 || $turnin !== null,
        'summary' => $summary,
        'turnin' => $turnin,
    ];
}

/**
 * Credits taken back, from confirmed stops only. daily_orders.credits_taken_back
 * defaults to 0, so an unconfirmed stop's 0 is not a recorded fact.
 *
 * @param list<array<string,mixed>> $stops
 * @return array{confirmed:int,credits:int}
 */
function bakery_manager_phone_driver_credits(array $stops): array
{
    $confirmed = 0;
    $credits = 0;
    foreach ($stops as $stop) {
        if (!is_array($stop) || trim((string)($stop['delivery_confirmed_at'] ?? '')) === '') {
            continue;
        }
        $confirmed++;
        $credits += max(0, (int)($stop['credits_taken_back'] ?? 0));
    }
    return ['confirmed' => $confirmed, 'credits' => $credits];
}

/**
 * Proof photos for one driver's delivered stops, by the confirm-gate rule
 * (bakery_delivery_is_proof_photo_type: Before, After or Receipt for that store
 * and date). Delivery Review and Route Summary count proof differently; the
 * label names the rule. Null when the driver has no delivered stop.
 *
 * @param list<array<string,mixed>> $stops
 * @param array<int,bool>|null $proofCustomers Customer ids with a proof photo, or null when photos are unavailable
 * @return array{available:bool,delivered:int,with_proof:int}|null
 */
function bakery_manager_phone_driver_proof(array $stops, ?array $proofCustomers): ?array
{
    $delivered = 0;
    $withProof = 0;
    foreach ($stops as $stop) {
        if (!is_array($stop)) {
            continue;
        }
        $status = (string)($stop['cash_delivery_status'] ?? ($stop['delivery_status'] ?? ''));
        if ($status !== 'delivered') {
            continue;
        }
        $delivered++;
        if ($proofCustomers !== null && !empty($proofCustomers[(int)($stop['customer_id'] ?? 0)])) {
            $withProof++;
        }
    }
    if ($delivered === 0) {
        return null;
    }
    return ['available' => $proofCustomers !== null, 'delivered' => $delivered, 'with_proof' => $withProof];
}

/**
 * Facts the Routes tab reads for every driver card, loaded once per request
 * and only for the Routes tab: the closeout board, COD turn-ins with who and
 * when, and which stores have a proof photo. A missing table gives null.
 *
 * @return array{closeout:?array<int,array<string,mixed>>,turnins:?array<int,array<string,mixed>>,proof_customers:?array<int,bool>}
 */
function bakery_manager_phone_route_facts(PDO $db, string $date): array
{
    $facts = ['closeout' => null, 'turnins' => null, 'proof_customers' => null];
    try {
        if (function_exists('bakery_inventory_closeout_ready') && bakery_inventory_closeout_ready($db)) {
            $facts['closeout'] = [];
            foreach (bakery_inventory_closeout_board($db, $date) as $row) {
                $facts['closeout'][(int)$row['driver_id']] = $row;
            }
        }
    } catch (Throwable $e) {
        error_log('manager phone closeout board: ' . $e->getMessage());
        $facts['closeout'] = null;
    }
    try {
        if (function_exists('bakery_cod_turnins_ready') && bakery_cod_turnins_ready($db)) {
            $stmt = $db->prepare(
                "SELECT ct.driver_id, ct.amount, ct.recorded_at, COALESCE(u.display_name, '') AS recorded_by
                 FROM cod_turnins ct
                 LEFT JOIN users u ON u.id = ct.recorded_by_user_id
                 WHERE ct.turnin_date = ?"
            );
            $stmt->execute([$date]);
            $facts['turnins'] = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $facts['turnins'][(int)$row['driver_id']] = [
                    'amount' => round((float)$row['amount'], 2),
                    'recorded_at' => (string)($row['recorded_at'] ?? ''),
                    'recorded_by' => (string)($row['recorded_by'] ?? ''),
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('manager phone turn-ins: ' . $e->getMessage());
        $facts['turnins'] = null;
    }
    try {
        if (function_exists('table_exists') && table_exists($db, 'driver_photos')) {
            if (!function_exists('bakery_delivery_is_proof_photo_type')) {
                require_once __DIR__ . '/delivery_proof.php';
            }
            $stmt = $db->prepare('SELECT DISTINCT customer_id, photo_type FROM driver_photos WHERE delivery_date = ?');
            $stmt->execute([$date]);
            $facts['proof_customers'] = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (bakery_delivery_is_proof_photo_type((string)($row['photo_type'] ?? ''))) {
                    $facts['proof_customers'][(int)$row['customer_id']] = true;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('manager phone proof photos: ' . $e->getMessage());
        $facts['proof_customers'] = null;
    }
    return $facts;
}

/**
 * Whether one driver has a load row for the date: recorded, not_recorded or
 * unavailable. The close sheet does van math only when it is recorded.
 */
function bakery_manager_phone_driver_load_state(PDO $db, string $date, int $driverId): string
{
    if ($driverId <= 0) {
        return 'not_recorded';
    }
    try {
        if (!function_exists('table_exists') || !table_exists($db, 'driver_loads')) {
            return 'unavailable';
        }
        $stmt = $db->prepare('SELECT 1 FROM driver_loads WHERE driver_id = ? AND delivery_date = ? LIMIT 1');
        $stmt->execute([$driverId, $date]);
        return $stmt->fetchColumn() !== false ? 'recorded' : 'not_recorded';
    } catch (Throwable $e) {
        error_log('manager phone driver load: ' . $e->getMessage());
        return 'unavailable';
    }
}

/**
 * Clock time for the phone mission board.
 * English keeps g:i A. Spanish follows Intl es_MX when the extension is
 * present (24-hour or h:mm a. m.) and otherwise the same a. m. / p. m. style.
 */
function bakery_manager_phone_format_clock_timestamp(int $ts): string
{
    if (function_exists('bakery_locale') && bakery_locale() === 'es') {
        if (class_exists('IntlDateFormatter')) {
            $fmt = new IntlDateFormatter('es_MX', IntlDateFormatter::NONE, IntlDateFormatter::SHORT);
            $label = $fmt ? $fmt->format($ts) : false;
            if (is_string($label) && $label !== '' && !preg_match('/\b(AM|PM)\b/', $label)) {
                return str_replace(["\u{202F}", "\u{00A0}"], ' ', $label);
            }
        }
        $hour = (int)date('G', $ts);
        $hour12 = $hour % 12;
        if ($hour12 === 0) {
            $hour12 = 12;
        }
        $suffix = $hour < 12 ? 'a. m.' : 'p. m.';
        return $hour12 . ':' . date('i', $ts) . ' ' . $suffix;
    }
    return date('g:i A', $ts);
}

/**
 * Format a TIME/datetime-ish value for the phone mission board.
 */
function bakery_manager_phone_format_stop_time(?string $time): string
{
    $time = trim((string)$time);
    if ($time === '' || $time === '00:00:00') {
        return '';
    }
    $ts = strtotime($time);
    if ($ts === false && preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $time, $m)) {
        $ts = strtotime(sprintf('%02d:%02d:%02d', (int)$m[1], (int)$m[2], (int)($m[3] ?? 0)));
    }
    if ($ts === false) {
        return $time;
    }
    return bakery_manager_phone_format_clock_timestamp($ts);
}

/**
 * Shape a driver's stop rows into a simple mission view: done so far + remaining order.
 *
 * @param list<array<string,mixed>> $stops
 * @return array{
 *   phase:string,
 *   done:list<array<string,mixed>>,
 *   left:list<array<string,mixed>>,
 *   current:?array<string,mixed>,
 *   done_count:int,
 *   left_count:int,
 *   total:int,
 *   last_done_time:string,
 *   progress_label:string
 * }
 */
function bakery_manager_phone_mission_from_stops(array $stops): array
{
    $done = [];
    $left = [];
    $current = null;
    $lastDoneTime = '';
    $lastDoneTs = null;
    foreach ($stops as $stop) {
        if (!is_array($stop)) {
            continue;
        }
        $status = strtolower(trim((string)($stop['delivery_status'] ?? 'pending')));
        $stop['delivery_status'] = $status;
        $actualRaw = isset($stop['actual_delivery_time']) ? trim((string)$stop['actual_delivery_time']) : '';
        $stop['actual_time_label'] = bakery_manager_phone_format_stop_time($actualRaw !== '' ? $actualRaw : null);
        $stop['scheduled_time_label'] = bakery_manager_phone_format_stop_time(
            isset($stop['scheduled_delivery_time']) ? (string)$stop['scheduled_delivery_time'] : null
        );
        if (in_array($status, ['delivered', 'failed', 'cancelled', 'rescheduled'], true)) {
            $done[] = $stop;
            if ($status === 'delivered' && $stop['actual_time_label'] !== '') {
                $ts = strtotime($actualRaw);
                if ($ts !== false && ($lastDoneTs === null || $ts >= $lastDoneTs)) {
                    $lastDoneTs = $ts;
                    $lastDoneTime = $stop['actual_time_label'];
                }
            }
            continue;
        }
        $left[] = $stop;
        if ($current === null && $status === 'in_transit') {
            $current = $stop;
        }
    }
    if ($current === null && $left !== []) {
        $current = $left[0];
    }
    $doneCount = count($done);
    $leftCount = count($left);
    $total = $doneCount + $leftCount;
    if ($total === 0) {
        $phase = 'empty';
    } elseif ($leftCount === 0) {
        $phase = 'done';
    } elseif ($doneCount === 0 && ($current === null || ($current['delivery_status'] ?? '') === 'pending')) {
        $phase = 'not_started';
    } else {
        $phase = 'in_progress';
    }
    return [
        'phase' => $phase,
        'done' => $done,
        'left' => $left,
        'current' => $current,
        'done_count' => $doneCount,
        'left_count' => $leftCount,
        'total' => $total,
        'last_done_time' => $lastDoneTime,
        'progress_label' => $total > 0 ? ($doneCount . ' / ' . $total) : '0 / 0',
    ];
}

/**
 * @param list<array<string,mixed>> $driverRows
 * @param array<int,list<array<string,mixed>>> $driverStops
 * @return list<array<string,mixed>>
 */
function bakery_manager_phone_sort_drivers_by_mission(array $driverRows, array $driverStops): array
{
    $rank = ['in_progress' => 0, 'not_started' => 1, 'done' => 2, 'empty' => 3];
    usort($driverRows, static function (array $a, array $b) use ($driverStops, $rank): int {
        $missionA = bakery_manager_phone_mission_from_stops($driverStops[(int)($a['id'] ?? 0)] ?? []);
        $missionB = bakery_manager_phone_mission_from_stops($driverStops[(int)($b['id'] ?? 0)] ?? []);
        $ra = $rank[$missionA['phase']] ?? 9;
        $rb = $rank[$missionB['phase']] ?? 9;
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }
        return strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
    });
    return $driverRows;
}

/**
 * @param array<string,mixed> $routePlan
 * @return array{failed:list<array<string,mixed>>,pending:list<array<string,mixed>>,unassigned:list<array<string,mixed>>}
 */
function bakery_manager_phone_missed(PDO $db, string $date, array $routePlan): array
{
    $out = ['failed' => [], 'pending' => [], 'unassigned' => []];
    // Same rule as the pulse and the manager home: goods on the order and no
    // live (non-cancelled) assignment. The route plan list is only a fallback.
    $unassignedByZone = $routePlan['unassigned_by_zone'] ?? [];
    if (function_exists('bakery_operating_load_unassigned')) {
        try {
            $origin = function_exists('bakery_sfb_ops_origin_clause') ? bakery_sfb_ops_origin_clause('c', $db) : '';
            $loaded = bakery_operating_load_unassigned($db, $date, $origin);
            $unassignedByZone = is_array($loaded['by_zone'] ?? null) ? $loaded['by_zone'] : [];
        } catch (Throwable $e) {
            $unassignedByZone = $routePlan['unassigned_by_zone'] ?? [];
        }
    }
    foreach ($unassignedByZone as $zone => $stops) {
        foreach ($stops as $stop) {
            if (!is_array($stop)) {
                continue;
            }
            $stop['zone'] = (string)$zone;
            $out['unassigned'][] = $stop;
        }
    }
    if (!table_exists($db, 'daily_order_assignments')) {
        return $out;
    }
    $origin = function_exists('bakery_sfb_ops_origin_clause') ? bakery_sfb_ops_origin_clause('c', $db) : '';
    $stmt = $db->prepare(
        "SELECT doa.id AS assignment_id, doa.daily_order_id, doa.driver_id,
                COALESCE(doa.delivery_status, 'pending') AS delivery_status,
                c.name AS customer_name, COALESCE(d.name, '') AS driver_name,
                COALESCE(NULLIF(c.zone, ''), '') AS zone
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         JOIN customers c ON c.id = do.customer_id
         {$origin}
         LEFT JOIN drivers d ON d.id = doa.driver_id
         WHERE doa.delivery_date = ?
           AND COALESCE(doa.delivery_status, 'pending') IN ('failed', 'pending')
         ORDER BY COALESCE(doa.delivery_status, 'pending') = 'failed' DESC, c.name"
    );
    $stmt->execute([$date]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $status = (string)$row['delivery_status'];
        if ($status === 'failed') {
            $out['failed'][] = $row;
        } else {
            $out['pending'][] = $row;
        }
    }
    return $out;
}

/**
 * The signed-in manager's own driver profile id, or 0. Only the manager role
 * gets the "Your route" card; an administrator who drives does not (spec 9.8).
 */
function bakery_manager_phone_own_driver_id(PDO $db): int
{
    $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
    if ((string)($user['role_slug'] ?? '') !== 'manager') {
        return 0;
    }
    require_once __DIR__ . '/staff_driver_profile.php';
    return bakery_staff_own_driver_id($db, $user);
}

/**
 * Pure: the "Your route" card for a manager who also drives. Null hides the
 * card (no driver profile). Counts come from the phone's own stop rows.
 *
 * @param array<string,mixed> $ctx
 * @return array{driver_id:int,phase:string,total:int,done:int,left:int,current_name:string,href:string}|null
 */
function bakery_manager_phone_own_route_card(array $ctx, int $ownDriverId): ?array
{
    if ($ownDriverId <= 0) {
        return null;
    }
    require_once __DIR__ . '/staff_driver_profile.php';
    $date = (string)($ctx['date'] ?? date('Y-m-d'));
    $stops = is_array($ctx['driver_stops'][$ownDriverId] ?? null) ? $ctx['driver_stops'][$ownDriverId] : [];
    $mission = bakery_manager_phone_mission_from_stops($stops);
    return [
        'driver_id' => $ownDriverId,
        'phase' => (string)$mission['phase'],
        'total' => (int)$mission['total'],
        'done' => (int)$mission['done_count'],
        'left' => (int)$mission['left_count'],
        'current_name' => (string)($mission['current']['customer_name'] ?? ''),
        'href' => bakery_staff_my_route_href(defined('BASE_URL') ? BASE_URL : '', $date),
    ];
}

/**
 * Pure: turn the pulse counts into the strip's view, tone and link. The view
 * follows the ladder's first two steps (failed stops, then unassigned stops
 * once any assignment exists); otherwise Today, where the full ladder runs.
 *
 * @return array{date:string,failed:int,unassigned:int,assignments_exist:bool,view:string,tone:string,href:string}
 */
function bakery_manager_phone_pulse_from_counts(string $date, int $failed, int $unassigned, bool $assignmentsExist): array
{
    $failed = max(0, $failed);
    $unassigned = max(0, $unassigned);
    if ($failed > 0) {
        $view = 'missed';
    } elseif ($unassigned > 0 && $assignmentsExist) {
        $view = 'routes';
    } else {
        $view = 'today';
    }
    return [
        'date' => $date,
        'failed' => $failed,
        'unassigned' => $unassigned,
        'assignments_exist' => $assignmentsExist,
        'view' => $view,
        'tone' => $view === 'today' ? 'neutral' : 'attention',
        'href' => bakery_manager_phone_href($date, $view),
    ];
}

/**
 * Cheap read for the manager strip on her own route (driver.php). Two
 * SELECTs with the same filters as the Missed tab: failed stops and
 * unassigned stops for the date. It never builds the command center or
 * Daily Run. Any error returns null, and the strip prints nothing.
 *
 * @return array{date:string,failed:int,unassigned:int,assignments_exist:bool,view:string,tone:string,href:string}|null
 */
function bakery_manager_phone_pulse(PDO $db, string $date): ?array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return null;
    }
    try {
        $origin = function_exists('bakery_sfb_ops_origin_clause') ? bakery_sfb_ops_origin_clause('c', $db) : '';
        $assigned = $db->prepare(
            "SELECT COUNT(*) AS assigned,
                    COALESCE(SUM(COALESCE(doa.delivery_status, 'pending') = 'failed'), 0) AS failed
             FROM daily_order_assignments doa
             JOIN daily_orders do ON do.id = doa.daily_order_id
             JOIN customers c ON c.id = do.customer_id
             {$origin}
             WHERE doa.delivery_date = ?"
        );
        $assigned->execute([$date]);
        $row = $assigned->fetch(PDO::FETCH_ASSOC) ?: [];
        // Same rule as the manager home: an order with goods and no live
        // (non-cancelled) assignment. Empty orders are not stops.
        $unassigned = bakery_operating_load_unassigned($db, $date, $origin);
        return bakery_manager_phone_pulse_from_counts(
            $date,
            (int)($row['failed'] ?? 0),
            (int)$unassigned['count'],
            (int)($row['assigned'] ?? 0) > 0
        );
    } catch (Throwable $e) {
        error_log('manager pulse: ' . $e->getMessage());
        return null;
    }
}

/** Pure: the one-line strip markup, dismissable with <details>. Null prints nothing. */
function bakery_manager_phone_pulse_html(?array $pulse): string
{
    if ($pulse === null) {
        return '';
    }
    $h = 'bakery_manager_phone_h';
    $parts = [];
    if ((int)$pulse['failed'] > 0) {
        $parts[] = bakery_t('ux.manager.pulse_failed', ['n' => number_format((int)$pulse['failed'])]);
    }
    if ((int)$pulse['unassigned'] > 0) {
        // Same words as the manager home ("1 parada sin chofer"), singular included.
        $parts[] = bakery_operating_stops_no_driver_text((int)$pulse['unassigned']);
    }
    // Only failed and unassigned stops are counted here, so "nothing" is neutral, never green.
    $text = $parts === [] ? bakery_t('ux.manager.pulse_quiet') : implode(' · ', $parts);
    $tone = (string)$pulse['tone'] === 'attention' ? 'attention' : 'neutral';
    return '<style>'
        . '.manager-pulse{margin:8px 0;padding:0 12px;border:1px solid #e1dcd9;border-radius:12px;background:#f9f6f0;color:#3d281e;line-height:1.3}'
        . '.manager-pulse--attention{border-color:#e3ad8a;background:#fff6ef}'
        . '.manager-pulse summary{float:left;margin-right:8px;padding:12px 0;min-height:44px;box-sizing:border-box;font-weight:700;cursor:pointer;list-style:none}'
        . '.manager-pulse summary::-webkit-details-marker{display:none}'
        . '.manager-pulse:not([open]){display:inline-block}'
        . '.manager-pulse__link{display:block;padding:12px 0;min-height:44px;box-sizing:border-box;color:inherit;font-weight:600;text-decoration:underline;overflow-wrap:anywhere}'
        . '</style>'
        . '<details class="manager-pulse manager-pulse--' . $tone . '" open data-manager-pulse>'
        . '<summary>' . $h(bakery_t('ux.manager.pulse_label')) . '</summary>'
        . '<a class="manager-pulse__link" href="' . $h((string)$pulse['href']) . '">' . $h($text) . '</a>'
        . '</details>';
}

/** The strip for driver.php. Callers gate on the manager role and driving as self first. */
function bakery_manager_phone_pulse_strip(PDO $db, string $date): string
{
    return bakery_manager_phone_pulse_html(bakery_manager_phone_pulse($db, $date));
}

/** @return list<array<string,mixed>> */
function bakery_manager_phone_movable_stops(PDO $db, string $date): array
{
    if (!table_exists($db, 'daily_orders')) {
        return [];
    }
    $origin = function_exists('bakery_sfb_ops_origin_clause') ? bakery_sfb_ops_origin_clause('c', $db) : '';
    $stmt = $db->prepare(
        "SELECT do.id AS daily_order_id, c.name AS customer_name,
                doa.driver_id, COALESCE(d.name, '') AS driver_name,
                COALESCE(doa.delivery_status, '') AS delivery_status,
                COALESCE(NULLIF(c.zone, ''), '') AS zone
         FROM daily_orders do
         JOIN customers c ON c.id = do.customer_id
         {$origin}
         LEFT JOIN daily_order_assignments doa ON doa.daily_order_id = do.id AND doa.delivery_date = do.order_date
         LEFT JOIN drivers d ON d.id = doa.driver_id
         WHERE do.order_date = ?
           AND (doa.id IS NULL OR COALESCE(doa.delivery_status, 'pending') IN ('pending', 'failed'))
         ORDER BY c.name"
    );
    $stmt->execute([$date]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** @return list<array<string,mixed>> */
function bakery_manager_phone_skip_stops(PDO $db, string $date): array
{
    if (!table_exists($db, 'daily_order_assignments')) {
        return [];
    }
    $origin = function_exists('bakery_sfb_ops_origin_clause') ? bakery_sfb_ops_origin_clause('c', $db) : '';
    $stmt = $db->prepare(
        "SELECT do.id AS daily_order_id, c.name AS customer_name,
                COALESCE(doa.delivery_status, 'pending') AS delivery_status,
                COALESCE(d.name, '') AS driver_name
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         JOIN customers c ON c.id = do.customer_id
         {$origin}
         LEFT JOIN drivers d ON d.id = doa.driver_id
         WHERE doa.delivery_date = ?
           AND COALESCE(doa.delivery_status, 'pending') IN ('pending', 'in_transit', 'failed', 'cancelled')
         ORDER BY c.name"
    );
    $stmt->execute([$date]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** @return list<array<string,mixed>> */
function bakery_manager_phone_search_customers(PDO $db, string $query): array
{
    $query = trim($query);
    if ($query === '' || !table_exists($db, 'customers')) {
        return [];
    }
    $origin = function_exists('bakery_sfb_ops_origin_clause') ? bakery_sfb_ops_origin_clause('c', $db) : '';
    $stmt = $db->prepare(
        "SELECT c.id, c.name, COALESCE(NULLIF(c.zone, ''), '') AS zone
         FROM customers c
         {$origin}
         WHERE c.is_active = 1 AND c.name LIKE ?
         ORDER BY c.name
         LIMIT 12"
    );
    $stmt->execute(['%' . $query . '%']);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** @return array<string,mixed>|null */
function bakery_manager_phone_customer(PDO $db, int $customerId): ?array
{
    if ($customerId <= 0 || !table_exists($db, 'customers')) {
        return null;
    }
    $stmt = $db->prepare('SELECT * FROM customers WHERE id = ? AND is_active = 1 LIMIT 1');
    $stmt->execute([$customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * @param array<string,mixed> $customer
 * @return list<array<string,mixed>>
 */
function bakery_manager_phone_customer_items(PDO $db, array $customer, string $date): array
{
    $daily = bakery_customer_daily_order_row($db, (int)$customer['id'], $date);
    if (!$daily) {
        return [];
    }
    return bakery_customer_daily_items($db, (int)$daily['id']);
}

function bakery_manager_phone_handle_post(PDO $db, string $date, array $input): ?string
{
    bakery_require_role(['administrator', 'manager']);
    $mutation = (string)($input['manager_mutation'] ?? '');
    if (!in_array($mutation, ['phone_move', 'phone_qty', 'phone_skip', 'phone_unskip', 'phone_cod_turnin'], true)) {
        return null;
    }
    if ($mutation === 'phone_cod_turnin') {
        if (!function_exists('bakery_cod_turnin_record')) {
            require_once __DIR__ . '/cod_turnins.php';
        }
        $driverId = (int)($input['driver_id'] ?? 0);
        $amount = filter_var($input['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($amount === false) {
            throw new InvalidArgumentException('Turn-in amount is required');
        }
        $userId = (int)(bakery_current_user()['id'] ?? 0);
        bakery_cod_turnin_record($db, $driverId, $date, (float)$amount, $userId);
        return (string)bakery_t('manager_phone.cod_turnin_done', [], 'COD turn-in recorded.');
    }
    if ($mutation === 'phone_move') {
        $orderId = (int)($input['daily_order_id'] ?? 0);
        $toDriver = (int)($input['to_driver_id'] ?? 0);
        if ($orderId <= 0 || $toDriver <= 0) {
            throw new InvalidArgumentException(bakery_t('manager_phone.err_pick_stop_driver'));
        }
        $assigned = false;
        if (table_exists($db, 'daily_order_assignments')) {
            $check = $db->prepare(
                'SELECT id FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ? LIMIT 1'
            );
            $check->execute([$orderId, $date]);
            $assigned = (bool)$check->fetchColumn();
        }
        if ($assigned) {
            bakery_driver_transfer_assignments($db, [$orderId], $toDriver, $date);
        } else {
            bakery_driver_assign_orders($db, $toDriver, $date, [['daily_order_id' => $orderId]], 'append');
        }
        return bakery_t('manager_phone.notice_moved');
    }
    if ($mutation === 'phone_qty') {
        $customerId = (int)($input['customer_id'] ?? 0);
        $productId = (int)($input['product_id'] ?? 0);
        $quantity = (int)($input['quantity'] ?? 0);
        $customer = bakery_manager_phone_customer($db, $customerId);
        if (!$customer) {
            throw new InvalidArgumentException(bakery_t('manager_phone.err_customer'));
        }
        bakery_customer_save_daily_line($db, $customer, $date, $productId, $quantity);
        return bakery_t('manager_phone.notice_qty');
    }
    if ($mutation === 'phone_skip') {
        $orderId = (int)($input['daily_order_id'] ?? 0);
        $reason = trim((string)($input['skip_reason'] ?? ''));
        bakery_skip_delivery_stop($db, $orderId, $reason);
        return bakery_t('manager_phone.notice_skip');
    }
    bakery_unskip_delivery_stop($db, (int)($input['daily_order_id'] ?? 0));
    return bakery_t('manager_phone.notice_unskip');
}

function bakery_manager_phone_status_label(string $status): string
{
    $map = [
        'pending' => 'manager_phone.status_pending',
        'in_transit' => 'manager_phone.status_in_transit',
        'delivered' => 'manager_phone.status_delivered',
        'failed' => 'manager_phone.status_failed',
        'cancelled' => 'manager_phone.status_skipped',
    ];
    $key = $map[$status] ?? '';
    return $key !== '' ? bakery_t($key) : $status;
}

/**
 * The card registry: every card on manager.php, in the order of the Card
 * registry table in docs/MANAGER_MODE_DEEP_DIVE.md (section 4). The tabs print
 * their cards in this order, Personalizar and ?annotate=1 key on these ids,
 * and run_manager_phone_tests checks id, order and default against the spec
 * table. To reorder or retire a card, edit the spec row, then this list.
 *
 * Keys: tab (today, routes, kitchen, missed, sheet, my_route, admin), roles,
 * default (yes or collapsed), critical (a preference never hides or collapses
 * it), and render (the function that prints a top-level card on its tab, or ''
 * for a card printed inside another card, a sheet, another page or the
 * administrator section of manager.php).
 *
 * @return list<array{id:string,tab:string,roles:list<string>,default:string,critical:bool,render:string}>
 */
function bakery_manager_card_registry(): array
{
    $both = ['manager', 'administrator'];
    $card = static function (string $id, string $tab, array $roles, string $render = '', string $default = 'yes', bool $critical = false): array {
        return ['id' => $id, 'tab' => $tab, 'roles' => $roles, 'default' => $default, 'critical' => $critical, 'render' => $render];
    };
    return [
        $card('next', 'today', $both, 'bakery_manager_phone_card_next', 'yes', true),
        $card('morning_brief', 'today', $both, 'bakery_morning_brief_card'),
        $card('my_route', 'today', ['manager'], 'bakery_manager_phone_card_my_route'),
        $card('pickups', 'today', $both, 'bakery_manager_phone_card_pickups'),
        $card('scores', 'today', $both, 'bakery_manager_phone_card_scores'),
        $card('tomorrow', 'today', $both, 'bakery_manager_phone_card_tomorrow'),
        $card('unassigned', 'routes', $both, 'bakery_manager_phone_card_unassigned'),
        $card('driver_missions', 'routes', $both, 'bakery_manager_phone_card_driver_missions'),
        $card('driver_cash', 'routes', $both),
        $card('driver_closeout', 'routes', $both),
        $card('driver_proof', 'routes', $both),
        $card('kitchen_head', 'kitchen', $both, 'bakery_manager_phone_card_kitchen_head'),
        $card('kitchen_plan', 'kitchen', $both),
        $card('kitchen_bake', 'kitchen', $both, 'bakery_manager_phone_card_kitchen_bake'),
        $card('kitchen_pack', 'kitchen', $both, 'bakery_manager_phone_card_kitchen_pack'),
        $card('short_products', 'kitchen', $both, 'bakery_manager_phone_card_short_products'),
        $card('bakers', 'kitchen', $both, 'bakery_manager_phone_card_bakers'),
        $card('exception_desk', 'missed', $both, 'bakery_manager_phone_card_exception_desk', 'yes', true),
        $card('missed_buckets', 'missed', $both, 'bakery_manager_phone_card_missed_buckets', 'yes', true),
        $card('adjust_bar', 'sheet', ['manager']),
        $card('sheet_move', 'sheet', ['manager']),
        $card('sheet_qty', 'sheet', ['manager']),
        $card('sheet_skip', 'sheet', ['manager']),
        $card('sheet_close', 'sheet', ['manager']),
        $card('manager_pulse', 'my_route', ['manager']),
        $card('exception_workshop', 'admin', ['administrator']),
        $card('recovery', 'admin', ['administrator']),
        $card('route_planning', 'admin', ['administrator']),
        $card('driver_board', 'admin', ['administrator']),
        $card('baker_activity', 'admin', ['administrator']),
        $card('workflow_audit', 'admin', ['administrator']),
        $card('deploy_board', 'admin', ['administrator'], '', 'collapsed'),
    ];
}

/** @return array<string,array{id:string,tab:string,roles:list<string>,default:string,critical:bool,render:string}> */
function bakery_manager_card_registry_by_id(): array
{
    $byId = [];
    foreach (bakery_manager_card_registry() as $card) {
        $byId[$card['id']] = $card;
    }
    return $byId;
}

const BAKERY_MANAGER_CARD_COOKIE = 'bakery_manager_cards';

/**
 * Cards a person may hide or collapse with Personalizar: the cards their role
 * sees on the four tabs and the administrator section, minus critical cards,
 * sheets, the My Route strip and the deploy board (always collapsed).
 *
 * @return list<string>
 */
function bakery_manager_card_personal_ids(string $role): array
{
    $ids = [];
    foreach (bakery_manager_card_registry() as $card) {
        if ($card['critical'] || $card['default'] === 'collapsed' || !in_array($role, $card['roles'], true)) {
            continue;
        }
        if (!in_array($card['tab'], ['today', 'routes', 'kitchen', 'missed', 'admin'], true)) {
            continue;
        }
        $ids[] = $card['id'];
    }
    return $ids;
}

/**
 * Whether Personalizar can fold a card: a top-level tab card or an
 * administrator card. A card printed inside another card can only be hidden.
 */
function bakery_manager_card_foldable(array $card): bool
{
    return $card['render'] !== '' || $card['tab'] === 'admin';
}

/**
 * Read a Personalizar cookie. Unknown ids are dropped, critical cards are never
 * hidden or collapsed, and an unknown default tab is ignored. The cookie is
 * per browser and presentation only; nothing is written to the database.
 *
 * @return array{hidden:list<string>,collapsed:list<string>,default_tab:string}
 */
function bakery_manager_card_prefs_parse(?string $raw): array
{
    $prefs = ['hidden' => [], 'collapsed' => [], 'default_tab' => ''];
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($decoded)) {
        return $prefs;
    }
    $byId = bakery_manager_card_registry_by_id();
    foreach (['hidden' => 'h', 'collapsed' => 'c'] as $key => $short) {
        foreach ((array)($decoded[$short] ?? []) as $id) {
            $id = (string)$id;
            $card = $byId[$id] ?? null;
            if ($card === null || $card['critical'] || $card['default'] === 'collapsed' || in_array($id, $prefs[$key], true)) {
                continue;
            }
            if ($key === 'collapsed' && !bakery_manager_card_foldable($card)) {
                continue;
            }
            $prefs[$key][] = $id;
        }
    }
    $tab = (string)($decoded['t'] ?? '');
    $prefs['default_tab'] = in_array($tab, bakery_manager_phone_views(), true) ? $tab : '';
    return $prefs;
}

/**
 * The cookie value for a set of choices, after the same validation the parser
 * applies, so a stored cookie never carries an unknown or critical id.
 *
 * @param list<string> $hidden
 * @param list<string> $collapsed
 */
function bakery_manager_card_prefs_encode(array $hidden, array $collapsed, string $defaultTab): string
{
    $clean = bakery_manager_card_prefs_parse((string)json_encode([
        'h' => array_values(array_map('strval', $hidden)),
        'c' => array_values(array_map('strval', $collapsed)),
        't' => $defaultTab,
    ]));
    return (string)json_encode(['h' => $clean['hidden'], 'c' => $clean['collapsed'], 't' => $clean['default_tab']]);
}

/** @return array{hidden:list<string>,collapsed:list<string>,default_tab:string} */
function bakery_manager_card_prefs_from_request(): array
{
    return bakery_manager_card_prefs_parse(isset($_COOKIE[BAKERY_MANAGER_CARD_COOKIE]) ? (string)$_COOKIE[BAKERY_MANAGER_CARD_COOKIE] : null);
}

/**
 * Save or reset Personalizar from its GET form, then send the browser back to
 * the same date and view. Returns true when it redirected. Cookie only.
 */
function bakery_manager_card_prefs_handle_request(string $date): bool
{
    $action = is_string($_GET['cards'] ?? null) ? $_GET['cards'] : '';
    if (!in_array($action, ['save', 'reset'], true) || headers_sent()) {
        return false;
    }
    $options = ['path' => '/', 'samesite' => 'Lax', 'httponly' => true];
    if ($action === 'reset') {
        setcookie(BAKERY_MANAGER_CARD_COOKIE, '', ['expires' => time() - 3600] + $options);
    } else {
        $role = bakery_manager_card_viewer_role();
        $allowed = bakery_manager_card_personal_ids($role);
        $hidden = array_values(array_intersect(array_filter((array)($_GET['hide'] ?? []), 'is_string'), $allowed));
        $collapsed = array_values(array_diff(array_intersect(array_filter((array)($_GET['collapse'] ?? []), 'is_string'), $allowed), $hidden));
        setcookie(
            BAKERY_MANAGER_CARD_COOKIE,
            bakery_manager_card_prefs_encode($hidden, $collapsed, (is_string($_GET['tab'] ?? null) ? $_GET['tab'] : '')),
            ['expires' => time() + 86400 * 365] + $options
        );
    }
    $view = bakery_manager_phone_view(is_string($_GET['view'] ?? null) ? $_GET['view'] : 'today');
    header('Location: ' . bakery_manager_phone_href($date, $view));
    return true;
}

/** The viewer's role for the registry: manager, otherwise administrator. */
function bakery_manager_card_viewer_role(): string
{
    return bakery_manager_is_phone_workspace() ? 'manager' : 'administrator';
}

/**
 * Whether a card prints for this ctx: the viewer's role is on the card and
 * Personalizar does not hide it. Critical cards always print.
 */
function bakery_manager_card_shown(array $ctx, string $id): bool
{
    $card = bakery_manager_card_registry_by_id()[$id] ?? null;
    if ($card === null) {
        return false;
    }
    $role = (string)($ctx['viewer_role'] ?? 'manager');
    if (!in_array($role, $card['roles'], true)) {
        return false;
    }
    if ($card['critical']) {
        return true;
    }
    return !in_array($id, (array)($ctx['card_prefs']['hidden'] ?? []), true);
}

/** Whether Personalizar folds this card into a closed row. Critical cards never fold. */
function bakery_manager_card_collapsed(array $ctx, string $id): bool
{
    $card = bakery_manager_card_registry_by_id()[$id] ?? null;
    if ($card === null || $card['critical']) {
        return false;
    }
    return $card['default'] === 'collapsed' || in_array($id, (array)($ctx['card_prefs']['collapsed'] ?? []), true);
}

/**
 * The ?annotate=1 label for a card: its id and its row in the living spec.
 * Printed only for an administrator; it is read-only and changes nothing else.
 */
function bakery_manager_card_annotation(array $ctx, string $id): string
{
    if (empty($ctx['annotate']) || ($ctx['viewer_role'] ?? '') !== 'administrator') {
        return '';
    }
    return '<p class="manager-card-annotate" data-card-annotate="' . bakery_manager_phone_h($id) . '">'
        . bakery_manager_phone_h(bakery_t('ux.manager.annotate_source', ['id' => $id]))
        . '</p>';
}

/**
 * Wrapper for a card printed outside the tab loop (the administrator cards in
 * manager.php): its ?annotate=1 label and, when folded, an open <details>.
 */
function bakery_manager_card_open(array $ctx, string $id): string
{
    $html = bakery_manager_card_annotation($ctx, $id);
    if (bakery_manager_card_collapsed($ctx, $id)) {
        $html .= '<details class="manager-card-folded" data-card="' . bakery_manager_phone_h($id) . '"><summary>'
            . bakery_manager_phone_h(bakery_manager_card_label($id)) . '</summary>';
    }
    return $html;
}

function bakery_manager_card_close(array $ctx, string $id): string
{
    return bakery_manager_card_collapsed($ctx, $id) ? '</details>' : '';
}

/** Card name for Personalizar and folded rows. */
function bakery_manager_card_label(string $id): string
{
    $key = 'ux.manager.card_' . $id;
    $label = bakery_t($key);
    return $label !== $key ? $label : $id;
}

/**
 * Print one tab's cards in registry order, skipping cards the viewer's role or
 * Personalizar hides, folding collapsed cards, and adding ?annotate=1 labels.
 */
function bakery_manager_phone_render_cards(array $ctx, string $tab): void
{
    $varsFn = 'bakery_manager_phone_' . $tab . '_vars';
    $v = function_exists($varsFn) ? $varsFn($ctx) : [];
    foreach (bakery_manager_card_registry() as $card) {
        if ($card['tab'] !== $tab || $card['render'] === '' || !function_exists($card['render'])) {
            continue;
        }
        if (!bakery_manager_card_shown($ctx, $card['id'])) {
            continue;
        }
        echo bakery_manager_card_annotation($ctx, $card['id']);
        if (bakery_manager_card_collapsed($ctx, $card['id'])) {
            echo '<details class="manager-card-folded" data-card="' . bakery_manager_phone_h($card['id']) . '"><summary>'
                . bakery_manager_phone_h(bakery_manager_card_label($card['id'])) . '</summary>';
            ($card['render'])($ctx, $v);
            echo '</details>';
            continue;
        }
        ($card['render'])($ctx, $v);
    }
}

/** In-page Today, Routes, Kitchen and Missed links for viewers without the manager nav. */
function bakery_manager_phone_tabs_html(array $ctx): string
{
    $date = (string)$ctx['date'];
    $view = (string)$ctx['view'];
    $html = '<nav class="manager-phone__tabs" aria-label="' . bakery_manager_phone_h(bakery_t('nav.manager_workspace_aria')) . '">';
    foreach (bakery_manager_phone_views() as $tab) {
        $active = $tab === $view;
        // data-sf-replace: a tab swaps the page in place, so Back leaves Bakery Manager.
        $html .= '<a class="manager-phone__tab' . ($active ? ' is-active' : '') . '" data-sf-replace href="'
            . bakery_manager_phone_h(bakery_manager_phone_href($date, $tab)) . '"' . ($active ? ' aria-current="page"' : '') . '>'
            . bakery_manager_phone_h(bakery_t('nav.manager_' . $tab)) . '</a>';
    }
    return $html . '</nav>';
}

/** The Personalizar form: a GET form that sets a browser cookie, never a DB row. */
function bakery_manager_phone_prefs_html(array $ctx): string
{
    $role = (string)($ctx['viewer_role'] ?? 'manager');
    $prefs = is_array($ctx['card_prefs'] ?? null) ? $ctx['card_prefs'] : ['hidden' => [], 'collapsed' => [], 'default_tab' => ''];
    $h = 'bakery_manager_phone_h';
    $html = '<details class="manager-phone__prefs" data-card-prefs><summary>' . $h(bakery_t('ux.manager.personalize')) . '</summary>'
        . '<form method="get" action="" class="manager-phone__prefs-form">'
        . '<input type="hidden" name="date" value="' . $h((string)$ctx['date']) . '">'
        . '<input type="hidden" name="view" value="' . $h((string)$ctx['view']) . '">'
        . '<p class="manager-phone__cadence">' . $h(bakery_t('ux.manager.personalize_hint')) . '</p>'
        . '<table class="manager-phone__prefs-table"><thead><tr><th>' . $h(bakery_t('ux.manager.card')) . '</th><th>'
        . $h(bakery_t('ux.manager.hide')) . '</th><th>' . $h(bakery_t('ux.manager.collapse')) . '</th></tr></thead><tbody>';
    $byId = bakery_manager_card_registry_by_id();
    foreach (bakery_manager_card_personal_ids($role) as $id) {
        $foldable = bakery_manager_card_foldable($byId[$id]);
        $html .= '<tr><td>' . $h(bakery_manager_card_label($id)) . '</td>'
            . '<td><label class="manager-phone__prefs-hit"><input type="checkbox" name="hide[]" value="' . $h($id) . '"' . (in_array($id, $prefs['hidden'], true) ? ' checked' : '')
            . ' aria-label="' . $h(bakery_t('ux.manager.hide') . ': ' . bakery_manager_card_label($id)) . '"></label></td>'
            . '<td>' . ($foldable ? '<label class="manager-phone__prefs-hit"><input type="checkbox" name="collapse[]" value="' . $h($id) . '"' . (in_array($id, $prefs['collapsed'], true) ? ' checked' : '')
            . ' aria-label="' . $h(bakery_t('ux.manager.collapse') . ': ' . bakery_manager_card_label($id)) . '"></label>' : '') . '</td></tr>';
    }
    $html .= '</tbody></table><label>' . $h(bakery_t('ux.manager.default_tab')) . ' <select name="tab"><option value="">'
        . $h(bakery_t('nav.manager_today')) . '</option>';
    foreach (['routes', 'kitchen', 'missed'] as $tab) {
        $html .= '<option value="' . $tab . '"' . ($prefs['default_tab'] === $tab ? ' selected' : '') . '>' . $h(bakery_t('nav.manager_' . $tab)) . '</option>';
    }
    $html .= '</select></label><div class="manager-phone__prefs-actions">'
        . '<button class="manager-phone__btn manager-phone__btn--primary" type="submit" name="cards" value="save">' . $h(bakery_t('common.save')) . '</button>'
        . '<button class="manager-phone__btn" type="submit" name="cards" value="reset">' . $h(bakery_t('ux.manager.reset')) . '</button>'
        . '</div></form></details>';
    return $html;
}

function bakery_manager_phone_render(array $ctx): void
{
    $date = (string)$ctx['date'];
    $view = (string)$ctx['view'];
    $sheet = (string)$ctx['sheet'];
    $today = (string)$ctx['today'];
    $h = 'bakery_manager_phone_h';
    $failed = (int)($ctx['failed'] ?? 0);
    $unassigned = (int)($ctx['unassigned'] ?? 0);
    $pendingOpen = (int)($ctx['pending'] ?? 0) + (int)($ctx['inTransit'] ?? 0);
    ?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/exception_desk.css'); ?>">
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/manager_phone.css'); ?>">
<main class="manager-phone" data-view="<?php echo $h($view); ?>">
  <header class="manager-phone__hero">
    <p class="manager-phone__eyebrow"><?php bakery_te('manager_phone.eyebrow'); ?></p>
    <h1><?php bakery_te('manager_phone.title'); ?></h1>
    <nav class="manager-phone__dates" aria-label="<?php bakery_te('manager_phone.date_aria'); ?>">
      <a href="<?php echo $h(bakery_manager_phone_href($ctx['previousDate'], $view)); ?>"><?php bakery_te('common.prev'); ?></a>
      <?php if ($date !== $today): ?>
        <a class="manager-phone__today" href="<?php echo $h(bakery_manager_phone_href($today, $view)); ?>"><?php bakery_te('common.today'); ?></a>
      <?php endif; ?>
      <form method="get" action="">
        <input type="hidden" name="view" value="<?php echo $h($view); ?>">
        <label class="sf-sr-only" for="manager-phone-date"><?php bakery_te('manager_phone.operating_date'); ?></label>
        <input id="manager-phone-date" type="date" name="date" value="<?php echo $h($date); ?>" onchange="this.form.submit()">
        <button type="submit"><?php bakery_te('common.go'); ?></button>
      </form>
      <a href="<?php echo $h(bakery_manager_phone_href($ctx['nextDate'], $view)); ?>"><?php bakery_te('common.next'); ?></a>
    </nav>
    <p class="manager-phone__when"><?php echo $h((string)$ctx['dateDisplay']); ?></p>
    <?php if (in_array(($ctx['viewer_role'] ?? ''), ['administrator', 'manager'], true)): ?>
      <p class="manager-phone__hero-links">
        <?php if (bakery_manager_phone_link_ok((defined('BASE_URL') ? BASE_URL : '') . 'planning_console.php?date=' . rawurlencode($date))): ?>
        <a href="<?php echo $h((defined('BASE_URL') ? BASE_URL : '') . 'planning_console.php?date=' . rawurlencode($date)); ?>"><?php bakery_te('nav.item.planning_console'); ?></a>
        <?php endif; ?>
        <?php if (($ctx['viewer_role'] ?? '') === 'administrator'): ?>
        <?php if (bakery_manager_phone_link_ok((defined('BASE_URL') ? BASE_URL : '') . 'daily_run.php?date=' . rawurlencode($date))): ?>
        <a href="<?php echo $h((defined('BASE_URL') ? BASE_URL : '') . 'daily_run.php?date=' . rawurlencode($date)); ?>"><?php bakery_te('nav.item.daily_run'); ?></a>
        <?php endif; ?>
        <?php if (bakery_manager_phone_link_ok((defined('BASE_URL') ? BASE_URL : '') . 'daily_brief.php?date=' . rawurlencode($date))): ?>
        <a href="<?php echo $h((defined('BASE_URL') ? BASE_URL : '') . 'daily_brief.php?date=' . rawurlencode($date)); ?>"><?php bakery_te('nav.item.daily_brief'); ?></a>
        <?php endif; ?>
        <?php endif; ?>
      </p>
    <?php endif; ?>
  </header>
  <?php if (!empty($ctx['show_tabs'])) { echo bakery_manager_phone_tabs_html($ctx); } ?>
  <?php
    if (is_array($ctx['operating'] ?? null)) {
        echo bakery_operating_today_summary_html($ctx['operating'], is_array($ctx['operating_quiet'] ?? null) ? $ctx['operating_quiet'] : []);
    }
  ?>

  <?php if (!empty($ctx['error'])): ?>
    <div class="sf-alert sf-alert--warning" role="alert"><?php echo $h($ctx['error']); ?></div>
  <?php endif; ?>
  <?php if (!empty($ctx['notice'])): ?>
    <div class="sf-alert sf-alert--success" role="status"><?php echo $h($ctx['notice']); ?></div>
  <?php endif; ?>

  <?php if ($view === 'today') { bakery_manager_phone_render_today($ctx); } ?>
  <?php if ($view === 'routes') { bakery_manager_phone_render_routes($ctx); } ?>
  <?php if ($view === 'kitchen') { bakery_manager_phone_render_kitchen($ctx); } ?>
  <?php if ($view === 'missed') { bakery_manager_phone_render_missed($ctx); } ?>
  <?php if (isset($ctx['admin_html']) && is_string($ctx['admin_html'])) { echo $ctx['admin_html']; } ?>

  <?php if (bakery_manager_card_shown($ctx, 'adjust_bar')): ?>
  <?php echo bakery_manager_card_annotation($ctx, 'adjust_bar'); ?>
  <nav class="manager-phone__adjust" aria-label="<?php bakery_te('manager_phone.adjust_aria'); ?>">
    <button type="button" class="manager-phone__adjust-btn manager-phone__adjust-btn--photo" data-open-store-photo data-date="<?php echo $h($date); ?>">&#128247; <?php bakery_te('store_photo.fab'); ?></button>
    <a class="manager-phone__adjust-btn" data-sheet="move" data-sf-sheet-open href="<?php echo $h(bakery_manager_phone_href($date, $view, ['sheet' => 'move'])); ?>"><?php bakery_te('manager_phone.move_stop'); ?></a>
    <a class="manager-phone__adjust-btn" data-sheet="qty" data-sf-sheet-open href="<?php echo $h(bakery_manager_phone_href($date, $view, ['sheet' => 'qty'])); ?>"><?php bakery_te('manager_phone.change_qty'); ?></a>
    <a class="manager-phone__adjust-btn" data-sheet="skip" data-sf-sheet-open href="<?php echo $h(bakery_manager_phone_href($date, $view, ['sheet' => 'skip'])); ?>"><?php bakery_te('manager_phone.skip_stop'); ?></a>
  </nav>
  <?php endif; ?>
  <?php if (!empty($ctx['show_prefs'])) { echo bakery_manager_phone_prefs_html($ctx); } ?>
</main>
<?php
    if ($sheet !== '') {
        bakery_manager_phone_render_sheet($ctx);
    }
}

function bakery_manager_phone_render_today(array $ctx): void
{
    bakery_manager_phone_render_cards($ctx, 'today');
}

/**
 * Values the Today cards share, computed once per tab render.
 *
 * @return array<string,mixed>
 */
function bakery_manager_phone_today_vars(array $ctx): array
{
    $date = (string)$ctx['date'];
    $h = 'bakery_manager_phone_h';
    $action = $ctx['next_action'];
    $cells = is_array($ctx['cells'] ?? null) ? $ctx['cells'] : [];
    $ordersCell = $cells['daily_orders'] ?? ['value' => isset($ctx['dailyOrders']) ? (int)$ctx['dailyOrders'] : null, 'state' => isset($ctx['dailyOrders']) ? 'ready' : 'unavailable'];
    $missingCell = $cells['missing_daily'] ?? ['value' => isset($ctx['missingDaily']) ? (int)$ctx['missingDaily'] : null, 'state' => isset($ctx['missingDaily']) ? 'ready' : 'unavailable'];
    $stopsKnown = !array_key_exists('stops_available', $ctx) || !empty($ctx['stops_available']);
    $assignmentsExist = !array_key_exists('assignments_exist', $ctx) || !empty($ctx['assignments_exist']);
    $assignedStops = (int)($ctx['assignedStops'] ?? 0);
    $unassigned = (int)($ctx['unassigned'] ?? 0);
    $pendingOpen = (int)($ctx['pending'] ?? 0) + (int)($ctx['inTransit'] ?? 0);
    $missedScore = is_array($ctx['missed_score'] ?? null)
        ? $ctx['missed_score']
        : bakery_manager_phone_missed_score(
            is_array($ctx['missed'] ?? null) ? $ctx['missed'] : [
                'failed' => array_fill(0, max(0, (int)($ctx['failed'] ?? 0)), true),
                'unassigned' => array_fill(0, max(0, $unassigned), true),
            ],
            !empty($ctx['run_finished']),
            $assignmentsExist
        );
    $missingDaily = bakery_manager_phone_cell_known($missingCell) ? (int)$missingCell['value'] : 0;
    $unavailable = static function () use ($h): string {
        return '-<small class="manager-phone__score-note">' . $h(bakery_t('ux.manager.unavailable')) . '</small>';
    };
    $whyKey = (string)($action['why'] ?? '');
    $whyText = $whyKey !== '' ? bakery_t($whyKey, (array)($action['why_params'] ?? [])) : '';
    $headline = bakery_t('manager_phone.next_' . (string)$action['key']);
    if (!empty($action['skipped']) && in_array((string)$action['key'], ['in_progress', 'clear'], true)) {
        if ($action['key'] === 'clear') {
            // "The day looks on track" would claim the skipped steps went fine; say only what is known.
            $headline = $whyText;
            $whyText = bakery_t('ux.manager.why_skipped');
        } else {
            $whyText = trim($whyText . ' ' . bakery_t('ux.manager.why_skipped'));
        }
    }
    return [
        'date' => $date,
        'h' => $h,
        'action' => $action,
        'ordersCell' => $ordersCell,
        'stopsKnown' => $stopsKnown,
        'assignmentsExist' => $assignmentsExist,
        'assignedStops' => $assignedStops,
        'unassigned' => $unassigned,
        'pendingOpen' => $pendingOpen,
        'missedScore' => $missedScore,
        'missingDaily' => $missingDaily,
        'unavailable' => $unavailable,
        'whyKey' => $whyKey,
        'whyText' => $whyText,
        'headline' => $headline,
    ];
}

/** Card `next` (today tab). See the Card registry. */
function bakery_manager_phone_card_next(array $ctx, array $v): void
{
    ['h' => $h, 'action' => $action, 'whyKey' => $whyKey, 'whyText' => $whyText, 'headline' => $headline] = $v;
    ?>
  <section class="manager-phone__next manager-phone__next--<?php echo $h($action['tone']); ?>">
    <span><?php bakery_te('manager_phone.next'); ?></span>
    <strong><?php echo $h($headline); ?></strong>
    <?php
      $nextCount = (int)($action['count'] ?? 0);
      $nextCountKey = 'manager_phone.next_count_' . (string)($action['key'] ?? '');
      // In progress carries its count in the why line, so it is not printed twice.
      // Stops with no driver use the same sentence as the other screens.
      if ($nextCount > 0 && ($action['key'] ?? '') === 'unassigned') {
          $nextCountText = bakery_operating_stops_no_driver_text($nextCount);
      } else {
          $nextCountText = $nextCount > 0 && $action['key'] !== 'in_progress' && function_exists('bakery_t') ? bakery_t($nextCountKey, ['count' => number_format($nextCount)]) : '';
      }
      if ($nextCountText !== '' && $nextCountText !== $nextCountKey):
    ?>
      <p><?php echo $h($nextCountText); ?></p>
    <?php endif; ?>
    <?php if ($whyText !== '' && $whyText !== $whyKey): ?>
      <p class="manager-phone__why"><?php echo $h($whyText); ?></p>
    <?php endif; ?>
    <?php if (bakery_manager_phone_link_ok($action['href'])): ?>
    <a class="manager-phone__btn manager-phone__btn--primary" href="<?php echo $h($action['href']); ?>"><?php bakery_te('manager_phone.open'); ?></a>
    <?php endif; ?>
  </section>
  <?php
}

/** Card `my_route` (today tab). See the Card registry. */
function bakery_manager_phone_card_my_route(array $ctx, array $v): void
{
    ['h' => $h] = $v;
    ?>
  <?php $myRoute = is_array($ctx['my_route'] ?? null) ? $ctx['my_route'] : null; ?>
  <?php if ($myRoute !== null): ?>
    <?php
      if ($myRoute['phase'] === 'empty') {
          $myRouteNow = bakery_t('manager_phone.mission_no_stops');
      } elseif ($myRoute['phase'] === 'done') {
          $myRouteNow = bakery_t('manager_phone.mission_done');
      } elseif ($myRoute['current_name'] !== '') {
          $myRouteNow = bakery_t($myRoute['phase'] === 'in_progress' ? 'manager_phone.mission_now' : 'manager_phone.mission_next', ['stop' => $myRoute['current_name']]);
      } else {
          $myRouteNow = bakery_t('manager_phone.mission_not_started');
      }
    ?>
    <a class="manager-phone__myroute" href="<?php echo $h($myRoute['href']); ?>" data-my-route>
      <span><?php bakery_te('ux.manager.my_route_title'); ?><?php if ($myRoute['total'] > 0): ?> · <?php echo $h($myRoute['done'] . ' / ' . $myRoute['total']); ?><?php endif; ?></span>
      <strong><?php if ($myRoute['left'] > 0): ?><?php echo $h(bakery_t('ux.manager.my_route_left', ['n' => number_format($myRoute['left'])])); ?> · <?php endif; ?><?php echo $h($myRouteNow); ?></strong>
    </a>
  <?php endif; ?>
  <?php
}

/** Card `pickups` (today tab). See the Card registry. */
function bakery_manager_phone_card_pickups(array $ctx, array $v): void
{
    ['date' => $date, 'h' => $h] = $v;
    ?>
  <?php $pickups = (int)($ctx['counter_pending'] ?? 0); ?>
  <?php if ($pickups > 0): ?>
    <a class="manager-phone__pickups" href="<?php echo $h((defined('BASE_URL') ? BASE_URL : '') . 'counter_orders.php?' . http_build_query(['view' => 'pending', 'date' => $date])); ?>">
      <span><?php bakery_te('manager_phone.pickups'); ?></span>
      <strong><?php echo htmlspecialchars(bakery_t('manager_phone.pickups_waiting', ['count' => number_format($pickups)]), ENT_QUOTES, 'UTF-8'); ?></strong>
    </a>
  <?php endif; ?>
  <?php
}

/** Card `scores` (today tab). See the Card registry. */
function bakery_manager_phone_card_scores(array $ctx, array $v): void
{
    ['date' => $date, 'h' => $h, 'ordersCell' => $ordersCell, 'stopsKnown' => $stopsKnown, 'assignmentsExist' => $assignmentsExist, 'assignedStops' => $assignedStops, 'unassigned' => $unassigned, 'pendingOpen' => $pendingOpen, 'missedScore' => $missedScore, 'missingDaily' => $missingDaily, 'unavailable' => $unavailable] = $v;
    ?>
  <section class="manager-phone__scores" aria-label="<?php bakery_te('manager_phone.scorecard'); ?>">
    <a class="manager-phone__score<?php echo $missingDaily > 0 ? ' is-loud' : ''; ?>" href="<?php echo $h(bakery_ops_link_daily_orders($date, $missingDaily > 0 ? ['review' => 'missing'] : [], 'manager')); ?>">
      <span><?php bakery_te('manager_phone.orders'); ?></span>
      <?php if (bakery_manager_phone_cell_known($ordersCell)): ?>
        <strong><?php echo number_format((int)$ordersCell['value']); ?></strong>
      <?php else: ?>
        <strong><?php echo $unavailable(); ?></strong>
      <?php endif; ?>
      <?php if ($missingDaily > 0): ?>
        <small class="manager-phone__score-note"><?php echo $h(bakery_t('ux.manager.missing_daily_count', ['n' => number_format($missingDaily)])); ?></small>
      <?php endif; ?>
    </a>
    <a class="manager-phone__score<?php echo $assignmentsExist && $unassigned > 0 ? ' is-loud' : ''; ?>" href="<?php echo $h(bakery_manager_phone_href($date, 'routes')); ?>">
      <span><?php bakery_te('manager_phone.assigned'); ?></span>
      <?php if ($stopsKnown): ?>
        <strong><?php echo number_format($assignedStops); ?><small>/<?php echo number_format($assignedStops + $unassigned); ?></small></strong>
      <?php else: ?>
        <strong><?php echo $unavailable(); ?></strong>
      <?php endif; ?>
    </a>
    <a class="manager-phone__score" href="<?php echo $h(bakery_manager_phone_href($date, 'routes')); ?>">
      <span><?php bakery_te('manager_phone.in_progress'); ?></span>
      <?php if ($stopsKnown): ?>
        <strong><?php echo number_format($pendingOpen); ?></strong>
      <?php else: ?>
        <strong><?php echo $unavailable(); ?></strong>
      <?php endif; ?>
    </a>
    <a class="manager-phone__score<?php echo $stopsKnown && !empty($missedScore['loud']) ? ' is-loud' : ''; ?>" href="<?php echo $h(bakery_manager_phone_href($date, 'missed')); ?>">
      <span><?php bakery_te('manager_phone.missed'); ?></span>
      <?php if ($stopsKnown): ?>
        <strong><?php echo number_format((int)$missedScore['count']); ?></strong>
      <?php else: ?>
        <strong><?php echo $unavailable(); ?></strong>
      <?php endif; ?>
    </a>
  </section>
  <?php
}

/** Card `tomorrow` (today tab). See the Card registry. */
function bakery_manager_phone_card_tomorrow(array $ctx, array $v): void
{
    ['date' => $date, 'h' => $h] = $v;
    ?>
  <?php if ($date === (string)$ctx['today'] && is_array($ctx['tomorrow'] ?? null)): ?>
    <?php
      $tr = $ctx['tomorrow'];
      $trState = (string)($tr['state'] ?? 'unavailable');
      $trNeeds = bakery_manager_phone_tomorrow_needs_work($tr);
    ?>
    <?php if (!in_array($trState, ['unavailable', 'no_demand'], true)): ?>
      <a class="manager-phone__tomorrow<?php echo $trNeeds ? ' manager-phone__tomorrow--needs' : ''; ?>" href="<?php echo $h($trNeeds
          ? bakery_ops_link_daily_orders((string)$ctx['tomorrow_date'], [], 'manager')
          : bakery_manager_phone_href((string)$ctx['tomorrow_date'], 'today')); ?>">
        <span><?php bakery_te('manager_phone.tomorrow'); ?> · <?php echo $h(bakery_manager_phone_date_label((string)$ctx['tomorrow_date'], true)); ?></span>
        <strong><?php
          if ($trNeeds) {
              bakery_te('manager_phone.tomorrow_needs_work');
          } else {
              bakery_te('manager_phone.tomorrow_ready');
          }
        ?></strong>
      </a>
    <?php endif; ?>
  <?php endif; ?>
  <?php
}

function bakery_manager_phone_render_routes(array $ctx): void
{
    bakery_manager_phone_render_cards($ctx, 'routes');
}

/**
 * Values the Routes cards share, computed once per tab render.
 *
 * @return array<string,mixed>
 */
function bakery_manager_phone_routes_vars(array $ctx): array
{
    $date = (string)$ctx['date'];
    $h = 'bakery_manager_phone_h';
    $plan = $ctx['routePlan'] ?? [];
    $operating = is_array($ctx['operating'] ?? null) ? $ctx['operating'] : null;
    if (is_array($operating) && !empty($operating['available'])) {
        $unassignedCount = (int)($operating['unassigned_stops'] ?? 0);
        $plan['unassigned_by_zone'] = is_array($operating['unassigned_by_zone'] ?? null)
            ? $operating['unassigned_by_zone']
            : [];
    } else {
        $unassignedCount = (int)($plan['unassigned_count'] ?? $ctx['unassigned'] ?? 0);
    }
    $driverStops = $ctx['driver_stops'] ?? [];
    $restoreByDriver = $ctx['routeRestoreByDriver'] ?? [];
    if ($restoreByDriver === [] && ($ctx['db'] ?? null) instanceof PDO && function_exists('bakery_route_missing_standing_by_driver')) {
        foreach (bakery_route_missing_standing_by_driver($ctx['db'], $date) as $restoreGroup) {
            $restoreByDriver[(int)$restoreGroup['driver_id']] = $restoreGroup;
        }
    }
    return [
        'date' => $date,
        'h' => $h,
        'plan' => $plan,
        'unassignedCount' => $unassignedCount,
        'driverStops' => $driverStops,
        'restoreByDriver' => $restoreByDriver,
    ];
}

/** Card `unassigned` (routes tab). See the Card registry. */
function bakery_manager_phone_card_unassigned(array $ctx, array $v): void
{
    ['date' => $date, 'h' => $h, 'plan' => $plan, 'unassignedCount' => $unassignedCount] = $v;
    ?>
  <?php if ($unassignedCount > 0): ?>
    <section class="manager-phone__panel<?php echo !empty($ctx['assignments_exist']) ? ' manager-phone__panel--loud' : ''; ?>">
      <h2><?php echo htmlspecialchars(bakery_operating_stops_no_driver_text($unassignedCount), ENT_QUOTES, 'UTF-8'); ?></h2>
      <?php foreach ($plan['unassigned_by_zone'] ?? [] as $zone => $stops): ?>
        <?php
          $shown = array_slice($stops, 0, 8);
          $extra = count($stops) - count($shown);
        ?>
        <p class="manager-phone__zone"><?php echo $h(bakery_operating_zone_label((string)$zone)); ?> · <?php echo count($stops); ?></p>
        <ul class="manager-phone__list">
          <?php foreach ($shown as $stop): ?>
            <li><?php echo $h((string)($stop['customer_name'] ?? '')); ?></li>
          <?php endforeach; ?>
        </ul>
        <?php if ($extra > 0): ?>
          <p><?php echo htmlspecialchars(bakery_t('manager_phone.and_more', ['count' => $extra]), ENT_QUOTES, 'UTF-8'); ?></p>
        <?php endif; ?>
      <?php endforeach; ?>
      <?php if (bakery_manager_phone_link_ok(bakery_ops_link_driver_assignment($date, ['filter' => 'unassigned'], 'manager'))): ?>
      <a class="manager-phone__btn manager-phone__btn--primary" href="<?php echo $h(bakery_ops_link_driver_assignment($date, ['filter' => 'unassigned'], 'manager')); ?>"><?php bakery_te('manager_phone.assign_these'); ?></a>
      <?php endif; ?>
    </section>
  <?php endif; ?>
  <?php
}

/** Card `driver_missions` (routes tab). See the Card registry. */
function bakery_manager_phone_card_driver_missions(array $ctx, array $v): void
{
    ['date' => $date, 'h' => $h, 'driverStops' => $driverStops, 'restoreByDriver' => $restoreByDriver] = $v;
    ?>
  <?php $dispatchHref = (defined('BASE_URL') ? BASE_URL : '') . 'delivery_manager.php?tab=today&date=' . rawurlencode($date); ?>
  <?php if (bakery_manager_phone_link_ok($dispatchHref)): ?>
  <p class="manager-phone__cadence"><a href="<?php echo $h($dispatchHref); ?>"><?php $openDispatchLabel = bakery_t('manager_phone.open_dispatch'); echo $h($openDispatchLabel === 'manager_phone.open_dispatch' ? ((function_exists('bakery_locale') && bakery_locale() === 'es') ? 'Abrir despacho' : 'Open dispatch') : $openDispatchLabel); ?></a></p>
  <?php endif; ?>
  <?php if (bakery_manager_phone_link_ok((defined('BASE_URL') ? BASE_URL : '') . 'delivery_manager_review.php?from=' . rawurlencode($date) . '&to=' . rawurlencode($date))): ?>
  <p class="manager-phone__cadence"><a href="<?php echo $h((defined('BASE_URL') ? BASE_URL : '') . 'delivery_manager_review.php?from=' . rawurlencode($date) . '&to=' . rawurlencode($date)); ?>"><?php bakery_te('manager_phone.delivery_review'); ?></a></p>
  <?php endif; ?>
  <?php if (bakery_manager_phone_link_ok((defined('BASE_URL') ? BASE_URL : '') . 'route_photo_journey.php?date=' . rawurlencode($date))): ?>
  <p class="manager-phone__cadence"><a href="<?php echo $h((defined('BASE_URL') ? BASE_URL : '') . 'route_photo_journey.php?date=' . rawurlencode($date)); ?>"><?php bakery_te('manager_phone.journey'); ?></a></p>
  <?php endif; ?>
  <section class="manager-phone__drivers" aria-label="<?php bakery_te('manager_phone.driver_board'); ?>">
    <?php if (empty($ctx['driverRows'])): ?>
      <p class="manager-phone__cadence"><?php bakery_te('manager_phone.no_drivers'); ?></p>
    <?php endif; ?>
    <?php
      $db = $ctx['db'] ?? null;
      $facts = is_array($ctx['route_facts'] ?? null)
          ? $ctx['route_facts']
          : ($db instanceof PDO ? bakery_manager_phone_route_facts($db, $date) : ['closeout' => null, 'turnins' => null, 'proof_customers' => null]);
      $closeoutByDriver = is_array($facts['closeout'] ?? null) ? $facts['closeout'] : [];
      $closeoutKnown = is_array($facts['closeout'] ?? null);
      $turninsAvailable = is_array($facts['turnins'] ?? null);
      $turninsByDriver = is_array($facts['turnins'] ?? null) ? $facts['turnins'] : [];
      $proofCustomers = is_array($facts['proof_customers'] ?? null) ? $facts['proof_customers'] : null;
      $sortedDrivers = bakery_manager_phone_sort_drivers_by_mission($ctx['driverRows'] ?? [], $driverStops);
    ?>
    <?php foreach ($sortedDrivers as $driver): ?>
      <?php
        $id = (int)$driver['id'];
        $failed = (int)$driver['failed'];
        $stops = $driverStops[$id] ?? [];
        $mission = bakery_manager_phone_mission_from_stops($stops);
        // An idle driver with no stops is neutral; only failed stops are loud.
        $loud = $failed > 0;
        $closeout = $closeoutByDriver[$id] ?? null;
        $loadedUnits = (int)($closeout['loaded_units'] ?? 0);
        // Close route and its van math need a load row for this driver.
        $hasLoad = !empty($closeout['load_id']);
        $closeoutShown = bakery_manager_card_shown($ctx, 'driver_closeout');
        $needsClose = !empty($closeout['needs_closeout']) && $hasLoad && $closeoutShown;
        $loadsNotRecorded = $closeoutKnown && !$hasLoad && $mission['total'] > 0 && $closeoutShown;
        $isClosed = !empty($closeout['is_reconciled']);
        $openMission = in_array($mission['phase'], ['in_progress', 'not_started'], true);
        $currentName = (string)($mission['current']['customer_name'] ?? '');
        $glanceNow = '';
        if ($mission['phase'] === 'done') {
            $glanceNow = bakery_t('manager_phone.mission_done');
        } elseif ($mission['phase'] === 'empty') {
            $glanceNow = bakery_t('manager_phone.mission_no_stops');
        } elseif ($mission['phase'] === 'not_started') {
            $glanceNow = $currentName !== ''
                ? bakery_t('manager_phone.mission_next', ['stop' => $currentName])
                : bakery_t('manager_phone.mission_not_started');
        } else {
            $glanceNow = $currentName !== ''
                ? bakery_t('manager_phone.mission_now', ['stop' => $currentName])
                : bakery_t('manager_phone.mission_in_progress');
        }
      ?>
      <article class="manager-phone__driver manager-phone__driver--mission<?php echo $loud ? ' is-loud' : ''; ?><?php echo $openMission ? ' is-open' : ''; ?>">
        <header>
          <h3><?php echo $h($driver['name']); ?></h3>
          <span class="manager-phone__mission-progress"><?php echo $h($mission['progress_label']); ?></span>
        </header>
        <p class="manager-phone__mission-glance">
          <?php echo $h($glanceNow); ?>
          <?php if ($mission['last_done_time'] !== ''): ?>
            <span class="manager-phone__mission-last"><?php echo $h(bakery_t('manager_phone.mission_last_at', ['time' => $mission['last_done_time']])); ?></span>
          <?php endif; ?>
        </p>
        <?php if ((int)$driver['in_transit'] > 0): ?>
          <p class="manager-phone__live"><?php bakery_te('manager_phone.do_not_interrupt'); ?></p>
        <?php endif; ?>
        <?php if ($failed > 0): ?>
          <p class="manager-phone__counts"><strong><?php echo number_format($failed); ?> <?php bakery_te('manager_phone.failed'); ?></strong></p>
        <?php endif; ?>
        <?php if ($stops): ?>
          <details class="manager-phone__mission"<?php echo $openMission ? ' open' : ''; ?>>
            <summary><?php bakery_te('manager_phone.mission_timeline'); ?></summary>
            <?php if ($mission['done']): ?>
              <h4 class="manager-phone__mission-label"><?php bakery_te('manager_phone.mission_done_so_far'); ?></h4>
              <ol class="manager-phone__mission-list">
                <?php foreach ($mission['done'] as $stop): ?>
                  <?php $st = (string)$stop['delivery_status']; ?>
                  <li class="is-<?php echo $h($st); ?>">
                    <span class="manager-phone__mission-stop">
                      <strong><?php echo $h((string)$stop['customer_name']); ?></strong>
                      <small><?php echo $h(bakery_manager_phone_status_label($st)); ?></small>
                    </span>
                    <time><?php echo $h($stop['actual_time_label'] !== '' ? $stop['actual_time_label'] : bakery_t('manager_phone.mission_no_time')); ?></time>
                    <?php if (!empty($stop['customer_id'])): ?>
                    <button type="button" class="manager-phone__mission-photo-btn" data-open-store-photo data-customer-id="<?php echo (int)$stop['customer_id']; ?>" data-customer-name="<?php echo $h((string)$stop['customer_name']); ?>" data-daily-order-id="<?php echo (int)($stop['daily_order_id'] ?? 0); ?>" data-date="<?php echo $h($date); ?>" aria-label="<?php echo $h(bakery_t('store_photo.take_for_store', ['store' => (string)$stop['customer_name']])); ?>">&#128247;</button>
                    <?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ol>
            <?php endif; ?>
            <?php if ($mission['left']): ?>
              <h4 class="manager-phone__mission-label"><?php bakery_te('manager_phone.mission_still_to_deliver'); ?></h4>
              <ol class="manager-phone__mission-list" start="<?php echo (int)$mission['done_count'] + 1; ?>">
                <?php foreach ($mission['left'] as $idx => $stop): ?>
                  <?php
                    $st = (string)$stop['delivery_status'];
                    $isCurrent = $mission['current']
                        && (int)($mission['current']['daily_order_id'] ?? 0) === (int)($stop['daily_order_id'] ?? 0);
                  ?>
                  <li class="is-<?php echo $h($st); ?><?php echo $isCurrent ? ' is-current' : ''; ?>">
                    <span class="manager-phone__mission-stop">
                      <strong><?php echo $h((string)$stop['customer_name']); ?></strong>
                      <?php if ($isCurrent): ?>
                        <small><?php bakery_te('manager_phone.mission_current_stop'); ?></small>
                      <?php elseif ($stop['scheduled_time_label'] !== ''): ?>
                        <small><?php echo $h(bakery_t('manager_phone.mission_scheduled', ['time' => $stop['scheduled_time_label']])); ?></small>
                      <?php else: ?>
                        <small><?php echo $h(bakery_manager_phone_status_label($st)); ?></small>
                      <?php endif; ?>
                    </span>
                    <time><?php echo $h($stop['scheduled_time_label'] !== '' ? $stop['scheduled_time_label'] : bakery_t('manager_phone.mission_no_time')); ?></time>
                    <?php if (!empty($stop['customer_id'])): ?>
                    <button type="button" class="manager-phone__mission-photo-btn" data-open-store-photo data-customer-id="<?php echo (int)$stop['customer_id']; ?>" data-customer-name="<?php echo $h((string)$stop['customer_name']); ?>" data-daily-order-id="<?php echo (int)($stop['daily_order_id'] ?? 0); ?>" data-date="<?php echo $h($date); ?>" aria-label="<?php echo $h(bakery_t('store_photo.take_for_store', ['store' => (string)$stop['customer_name']])); ?>">&#128247;</button>
                    <?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ol>
            <?php endif; ?>
          </details>
        <?php endif; ?>
        <?php
          $cash = bakery_manager_phone_driver_cash($stops, isset($turninsByDriver[$id]) ? $turninsByDriver[$id] : null);
          $credits = bakery_manager_phone_driver_credits($stops);
          $proof = bakery_manager_phone_driver_proof($stops, $proofCustomers);
        ?>
        <?php if ($cash['show'] && bakery_manager_card_shown($ctx, 'driver_cash')): ?>
          <?php
            $cashSummary = $cash['summary'];
            $turnin = $cash['turnin'];
            $cashLine = bakery_t('ux.manager.cash_recorded', ['amount' => number_format((float)$cashSummary['collected_recorded'], 2)]);
            if ((int)$cashSummary['cash_unrecorded_count'] > 0) {
                $cashLine .= ' · ' . bakery_t('ux.manager.cash_unrecorded_stops', ['n' => number_format((int)$cashSummary['cash_unrecorded_count'])]);
            }
            if ($turnin !== null) {
                $turninTs = strtotime((string)$turnin['recorded_at']);
                $turninTime = $turninTs ? bakery_manager_phone_format_clock_timestamp($turninTs) : '';
                $turninParams = ['time' => $turninTime, 'amount' => number_format((float)$turnin['amount'], 2)];
                $turninLine = trim((string)$turnin['recorded_by']) !== ''
                    ? bakery_t('ux.manager.turnin_recorded_by', $turninParams + ['name' => (string)$turnin['recorded_by']])
                    : bakery_t('ux.manager.turnin_recorded', $turninParams);
            } elseif (empty($turninsAvailable)) {
                // cod_turnins table missing: unknown, not "not recorded".
                $turninLine = bakery_t('ux.manager.unavailable');
            } else {
                $turninLine = bakery_t('ux.manager.turnin_not_recorded');
            }
          ?>
          <details class="manager-phone__cash-details">
            <summary><?php bakery_te('manager_phone.cod_section'); ?></summary>
            <p class="manager-phone__counts manager-phone__counts--cash" data-cash-recorded="<?php echo $h(number_format((float)$cashSummary['collected_recorded'], 2, '.', '')); ?>"><?php echo $h($cashLine); ?></p>
            <?php if ((int)$cashSummary['cash_unrecorded_count'] > 0): ?>
              <p class="manager-phone__cash-note"><?php echo $h(bakery_t('ux.manager.cash_estimated', ['amount' => number_format((float)$cashSummary['collected_estimated'], 2)])); ?></p>
            <?php endif; ?>
            <?php if ((int)$cashSummary['prepaid_stop_count'] > 0): ?>
              <p class="manager-phone__cash-note"><?php echo $h(bakery_t('ux.manager.cash_prepaid_excluded', ['n' => number_format((int)$cashSummary['prepaid_stop_count'])])); ?></p>
            <?php endif; ?>
            <p class="manager-phone__cash-note" data-turnin="<?php echo $turnin !== null ? 'recorded' : (empty($turninsAvailable) ? 'unavailable' : 'not_recorded'); ?>"><?php echo $h($turninLine); ?></p>
            <?php if (!empty($turninsAvailable)): ?>
            <form method="post" class="manager-phone__cod-turnin">
              <?php echo bakery_csrf_field(); ?>
              <input type="hidden" name="manager_mutation" value="phone_cod_turnin">
              <input type="hidden" name="view" value="routes">
              <input type="hidden" name="driver_id" value="<?php echo $id; ?>">
              <label><?php bakery_te('manager_phone.cod_turnin_amount', [], 'Turned in $'); ?>
                <input type="number" step="0.01" min="0" name="amount" inputmode="decimal" required>
              </label>
              <button class="manager-phone__btn" type="submit"><?php bakery_te('manager_phone.cod_turnin_save', [], 'Record turn-in'); ?></button>
            </form>
            <?php endif; ?>
          </details>
        <?php endif; ?>
        <?php if ($credits['credits'] > 0): ?>
          <p class="manager-phone__counts"><?php echo $h(bakery_t('ux.manager.credits_taken_back', ['n' => number_format($credits['credits'])])); ?></p>
        <?php endif; ?>
        <?php if ($proof !== null && bakery_manager_card_shown($ctx, 'driver_proof')): ?>
          <p class="manager-phone__counts" data-proof="<?php echo $proof['available'] ? 'counted' : 'unavailable'; ?>"><?php
            echo $h($proof['available']
                ? bakery_t('ux.manager.proof_count', ['with' => number_format($proof['with_proof']), 'delivered' => number_format($proof['delivered'])])
                : bakery_t('ux.manager.proof_unavailable'));
          ?></p>
        <?php endif; ?>
        <?php if ($loadedUnits > 0 && $closeoutShown): ?>
          <p class="manager-phone__counts"><?php echo number_format($loadedUnits); ?> <?php bakery_te('manager_phone.loaded_units'); ?></p>
        <?php elseif ($loadsNotRecorded): ?>
          <p class="manager-phone__counts manager-phone__counts--muted" data-loads="not_recorded"><?php bakery_te('ux.manager.loads_not_recorded'); ?></p>
        <?php endif; ?>
        <?php if ($isClosed): ?>
          <p class="manager-phone__cadence"><?php bakery_te('manager_phone.route_closed'); ?></p>
        <?php endif; ?>
        <div class="manager-phone__driver-actions">
          <?php if (!empty($restoreByDriver[$id])): ?>
            <?php bakery_route_restore_render_forms([$restoreByDriver[$id]], [
                'manager_mutation' => 'restore_standing_stops',
                'view' => 'routes',
            ], 'manager-phone__btn route-restore-btn'); ?>
          <?php endif; ?>
          <?php if ($needsClose && !$isClosed): ?>
            <a class="manager-phone__btn manager-phone__btn--primary" data-sf-sheet-open href="<?php echo $h(bakery_manager_phone_href($date, 'routes', ['sheet' => 'close', 'driver_id' => $id])); ?>"><?php bakery_te('manager_phone.close_route'); ?></a>
          <?php endif; ?>
          <?php if (bakery_manager_phone_link_ok((defined('BASE_URL') ? BASE_URL : '') . 'route_photo_journey.php?date=' . rawurlencode($date) . '&driver_id=' . $id)): ?>
          <a class="manager-phone__btn" href="<?php echo $h((defined('BASE_URL') ? BASE_URL : '') . 'route_photo_journey.php?date=' . rawurlencode($date) . '&driver_id=' . $id); ?>"><?php bakery_te('manager_phone.journey'); ?></a>
          <?php endif; ?>
          <?php if (bakery_manager_phone_link_ok(is_array($ctx['my_route'] ?? null) && (int)$ctx['my_route']['driver_id'] === $id ? (string)$ctx['my_route']['href'] : (defined('BASE_URL') ? BASE_URL : '') . 'driver.php?driver_id=' . $id . '&date=' . rawurlencode($date))): ?>
          <a class="manager-phone__btn" href="<?php echo $h(is_array($ctx['my_route'] ?? null) && (int)$ctx['my_route']['driver_id'] === $id ? (string)$ctx['my_route']['href'] : (defined('BASE_URL') ? BASE_URL : '') . 'driver.php?driver_id=' . $id . '&date=' . rawurlencode($date)); ?>"><?php bakery_te('manager_phone.open_route'); ?></a>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
  </section>
  <?php
}


/**
 * Short weekday-and-day label for Kitchen ("mar 2 dic", "Tue Dec 2").
 */
function bakery_manager_phone_day_label(string $date): string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$dt) {
        return $date;
    }
    $es = function_exists('bakery_locale') && bakery_locale() === 'es';
    if (class_exists('IntlDateFormatter')) {
        $fmt = new IntlDateFormatter($es ? 'es_MX' : 'en_US', IntlDateFormatter::NONE, IntlDateFormatter::NONE, null, null, $es ? 'EEE d MMM' : 'EEE MMM d');
        $label = $fmt ? $fmt->format($dt) : false;
        if (is_string($label) && $label !== '') {
            return str_replace('.', '', $label);
        }
    }
    if ($es) {
        $days = ['lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
        $months = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        return $days[(int)$dt->format('N') - 1] . ' ' . $dt->format('j') . ' ' . $months[(int)$dt->format('n') - 1];
    }
    return $dt->format('D M j');
}

/**
 * Which bake feeds this delivery date, per product family, from the cadence
 * helpers (bakery_production_cadence_delivery_legs). The first leg is Pan
 * Dulce when it has one. Pure: no DB.
 *
 * @return array{bake_date:string,cover_dates:list<string>,legs:list<array{family:string,bake_date:string,cover_dates:list<string>}>}
 */
function bakery_manager_phone_kitchen_cadence(string $date): array
{
    $legs = function_exists('bakery_production_cadence_delivery_legs')
        ? bakery_production_cadence_delivery_legs($date)
        : [];
    $coverDates = [];
    foreach ($legs as $leg) {
        foreach ($leg['cover_dates'] as $coverDate) {
            $coverDates[$coverDate] = true;
        }
    }
    $coverDates = array_keys($coverDates);
    sort($coverDates);
    return [
        'bake_date' => (string)($legs[0]['bake_date'] ?? ''),
        'cover_dates' => $coverDates !== [] ? $coverDates : [$date],
        'legs' => $legs,
    ];
}

/**
 * Dated orders against standing for each delivery date the bake covers, from
 * the demand review summary. A cover date with no dated order yet says so; it
 * is never "0 changes".
 *
 * @param list<string> $coverDates
 * @return list<array{date:string,has_daily:bool,changed:int,missing:int}>
 */
function bakery_manager_phone_cover_changes(PDO $db, array $coverDates): array
{
    $out = [];
    if (!function_exists('bakery_demand_review_build')) {
        return $out;
    }
    foreach (array_slice($coverDates, 0, 3) as $coverDate) {
        try {
            $summary = bakery_demand_review_build($db, $coverDate)['summary'] ?? [];
        } catch (Throwable $e) {
            error_log('manager phone cover changes: ' . $e->getMessage());
            continue;
        }
        $out[] = [
            'date' => $coverDate,
            'has_daily' => (int)($summary['customers_with_daily'] ?? 0) > 0,
            'changed' => (int)($summary['changed'] ?? 0) + (int)($summary['one_off'] ?? 0),
            'missing' => (int)($summary['missing_daily'] ?? 0),
        ];
    }
    return $out;
}

/** Display name for a user id, or '' when unknown. */
function bakery_manager_phone_user_name(PDO $db, int $userId): string
{
    if ($userId <= 0) {
        return '';
    }
    try {
        $stmt = $db->prepare('SELECT display_name FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        return trim((string)($stmt->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        error_log('manager phone user name: ' . $e->getMessage());
        return '';
    }
}

/**
 * Kitchen's primary button. It is the shared ladder filtered to the kitchen
 * steps (bakery_manager_phone_next_action), so Today and Kitchen pick the same
 * step for the same day. When no kitchen step applies it falls back to review.
 *
 * @return array{key:string,href:string,label_key:string,skipped:list<string>}
 */
function bakery_manager_phone_kitchen_action(array $ctx): array
{
    $date = (string)($ctx['date'] ?? date('Y-m-d'));
    $base = defined('BASE_URL') ? BASE_URL : '';
    $center = $base . 'production_center.php?date=' . rawurlencode($date);
    $next = bakery_manager_phone_next_action($ctx, bakery_manager_phone_kitchen_steps());
    $key = in_array($next['key'], bakery_manager_phone_kitchen_steps(), true) ? $next['key'] : 'review';
    if ($key === 'bake') {
        $href = function_exists('bakery_ops_link_production')
            ? bakery_ops_link_production($date, [], 'manager')
            : $base . 'production.php?date=' . rawurlencode($date);
        return ['key' => 'bake', 'href' => $href, 'label_key' => 'manager_phone.open_bake', 'skipped' => $next['skipped']];
    }
    if ($key === 'pack') {
        $href = function_exists('bakery_ops_link_pack_list')
            ? bakery_ops_link_pack_list($date, ['view' => 'product'], 'manager')
            : $base . 'pack_list.php?' . http_build_query(['date' => $date, 'view' => 'product']);
        return ['key' => 'pack', 'href' => $href, 'label_key' => 'manager_phone.open_pack', 'skipped' => $next['skipped']];
    }
    return ['key' => $key, 'href' => $center, 'label_key' => 'nav.item.production_center', 'skipped' => $next['skipped']];
}

function bakery_manager_phone_render_kitchen(array $ctx): void
{
    bakery_manager_phone_render_cards($ctx, 'kitchen');
}

/**
 * Values the Kitchen cards share, computed once per tab render.
 *
 * @return array<string,mixed>
 */
function bakery_manager_phone_kitchen_vars(array $ctx): array
{
    $date = (string)$ctx['date'];
    $h = 'bakery_manager_phone_h';
    $summary = $ctx['productionSummary'] ?? [];
    $pack = $ctx['packingSummary'] ?? [];
    $target = (int)($summary['target'] ?? 0);
    $produced = (int)($summary['produced'] ?? 0);
    $remaining = (int)($summary['remaining'] ?? 0);
    $percent = $target > 0 ? min(100, (int)round(($produced / $target) * 100)) : 0;
    $recording = is_array($ctx['recording'] ?? null) ? $ctx['recording'] : [];
    $bakeRows = [];
    foreach ($ctx['productionRows'] ?? [] as $row) {
        $bakeRows[] = ['required' => (int)($row['target_quantity'] ?? 0), 'done' => (int)($row['produced_quantity'] ?? 0)];
    }
    if ($bakeRows === [] && $target > 0) {
        $bakeRows[] = ['required' => $target, 'done' => $produced];
    }
    $bakeState = bakery_manager_phone_stage_state((string)($recording['production'] ?? 'not_recorded'), $bakeRows);
    $packRows = [];
    foreach ($ctx['packingProducts'] ?? [] as $row) {
        $packRows[] = ['required' => (int)($row['required_lines'] ?? 0), 'done' => (int)($row['checked_lines'] ?? 0)];
    }
    if ($packRows === []) {
        $packRows[] = ['required' => (int)($pack['required_lines'] ?? 0), 'done' => (int)($pack['checked_lines'] ?? 0)];
    }
    $packState = bakery_manager_phone_stage_state((string)($recording['pack'] ?? 'not_recorded'), $packRows);
    $bakeKnown = !in_array($bakeState['state'], ['not_recorded', 'unavailable'], true);
    $packKnown = !in_array($packState['state'], ['not_recorded', 'unavailable'], true);
    // Short products are built from recorded production only.
    $shorts = $bakeKnown ? bakery_manager_phone_short_products($ctx['productionRows'] ?? []) : [];
    $cadence = is_array($ctx['kitchen_cadence'] ?? null) ? $ctx['kitchen_cadence'] : bakery_manager_phone_kitchen_cadence($date);
    $planCommitsReady = !empty($ctx['plan_commits_ready']);
    $planCommit = is_array($ctx['plan_commit'] ?? null) ? $ctx['plan_commit'] : null;
    $driftCount = $planCommit !== null ? (int)($ctx['plan_drift'] ?? 0) : 0;
    $committedAtLabel = '';
    if ($planCommit !== null) {
        $committedTs = strtotime((string)($planCommit['committed_at'] ?? ''));
        $committedTime = $committedTs ? bakery_locale_time($committedTs) : (string)($planCommit['committed_at'] ?? '');
        $committedAtLabel = trim((string)($planCommit['committed_by'] ?? '')) !== ''
            ? bakery_t('ux.manager.plan_released_by', ['time' => $committedTime, 'name' => (string)$planCommit['committed_by']])
            : bakery_t('manager_phone.plan_committed_at', ['time' => $committedTime]);
    }
    $coverChanges = is_array($ctx['cover_changes'] ?? null) ? $ctx['cover_changes'] : [];
    return [
        'date' => $date,
        'h' => $h,
        'summary' => $summary,
        'pack' => $pack,
        'target' => $target,
        'produced' => $produced,
        'remaining' => $remaining,
        'percent' => $percent,
        'bakeState' => $bakeState,
        'packState' => $packState,
        'bakeKnown' => $bakeKnown,
        'packKnown' => $packKnown,
        'shorts' => $shorts,
        'cadence' => $cadence,
        'planCommitsReady' => $planCommitsReady,
        'planCommit' => $planCommit,
        'driftCount' => $driftCount,
        'committedAtLabel' => $committedAtLabel,
        'coverChanges' => $coverChanges,
    ];
}

/** Card `kitchen_head` (kitchen tab). See the Card registry. */
function bakery_manager_phone_card_kitchen_head(array $ctx, array $v): void
{
    ['date' => $date, 'h' => $h, 'cadence' => $cadence, 'planCommitsReady' => $planCommitsReady, 'planCommit' => $planCommit, 'driftCount' => $driftCount, 'committedAtLabel' => $committedAtLabel, 'coverChanges' => $coverChanges] = $v;
    ?>
  <section class="manager-phone__kitchen-head" data-kitchen-head data-bake-date="<?php echo $h($cadence['bake_date']); ?>">
    <?php if ($cadence['bake_date'] !== ''): ?>
      <p class="manager-phone__kitchen-title"><strong><?php echo $h(bakery_t('ux.manager.kitchen_header', [
          'delivery' => bakery_manager_phone_day_label($date),
          'bake' => bakery_manager_phone_day_label($cadence['bake_date']),
      ])); ?></strong></p>
    <?php endif; ?>
    <?php
      // Families need their own line when they bake on different days OR cover
      // different days (e.g. Pan Dulce covers only Wednesday while Sour Flour
      // covers Wed to Fri from the same Tuesday bake).
      $distinctBakes = array_unique(array_map(static function (array $leg): string {
          return (string)$leg['bake_date'] . '|' . implode(',', (array)$leg['cover_dates']);
      }, $cadence['legs']));
    ?>
    <?php if (count($distinctBakes) > 1): ?>
      <?php foreach ($cadence['legs'] as $leg): ?>
        <p class="manager-phone__cadence" data-bake-leg="<?php echo $h($leg['family']); ?>"><?php echo $h(bakery_t('production_cadence.day_chip', [
            'family' => bakery_t('production_cadence.family.' . $leg['family']),
            'bake' => bakery_manager_phone_day_label((string)$leg['bake_date']),
            'days' => implode(', ', array_map('bakery_manager_phone_day_label', $leg['cover_dates'])),
        ])); ?></p>
      <?php endforeach; ?>
    <?php elseif (count($cadence['cover_dates']) > 1): ?>
      <p class="manager-phone__cadence" data-covers><?php echo $h(bakery_t('ux.manager.kitchen_covers', [
          'days' => implode(', ', array_map('bakery_manager_phone_day_label', $cadence['cover_dates'])),
      ])); ?></p>
    <?php endif; ?>
    <p class="manager-phone__cadence"><?php bakery_te('ux.manager.kitchen_cadence'); ?></p>
  </section>
  <?php if ($planCommitsReady && bakery_manager_card_shown($ctx, 'kitchen_plan')): ?>
    <div class="manager-phone__chips" data-plan-source="<?php echo $planCommit !== null ? 'committed' : 'orders'; ?>">
      <?php if ($planCommit === null): ?>
        <span class="manager-phone__chip"><?php bakery_te('ux.manager.plan_from_orders'); ?></span>
      <?php else: ?>
        <span class="manager-phone__chip"><?php echo $h($committedAtLabel); ?></span>
        <?php if ($driftCount > 0): ?>
          <span class="manager-phone__chip"><?php echo $h(bakery_t('ux.manager.untracked_group', ['n' => 1])); ?> · <?php echo $h(bakery_t('manager_phone.plan_drift_count', ['count' => $driftCount])); ?></span>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php if ($coverChanges !== []): ?>
    <section class="manager-phone__panel" data-cover-changes>
      <h2><?php bakery_te('ux.manager.changes_vs_standing'); ?></h2>
      <ul class="manager-phone__list">
        <?php foreach ($coverChanges as $cover): ?>
          <li>
            <?php if (!$cover['has_daily']): ?>
              <span class="manager-phone__counts--muted"><?php echo $h(bakery_t('ux.manager.cover_no_daily', ['date' => bakery_manager_phone_day_label($cover['date'])])); ?></span>
            <?php else: ?>
              <strong><?php echo $h(bakery_t('ux.manager.cover_changes', ['date' => bakery_manager_phone_day_label($cover['date']), 'count' => number_format($cover['changed'])])); ?></strong>
              <?php if ($cover['missing'] > 0): ?>
                <small><?php echo $h(bakery_t('ux.manager.missing_daily_count', ['n' => number_format($cover['missing'])])); ?></small>
              <?php endif; ?>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>
  <?php
}

/** Card `kitchen_bake` (kitchen tab). See the Card registry. */
function bakery_manager_phone_card_kitchen_bake(array $ctx, array $v): void
{
    ['date' => $date, 'h' => $h, 'summary' => $summary, 'target' => $target, 'produced' => $produced, 'remaining' => $remaining, 'percent' => $percent, 'bakeState' => $bakeState, 'bakeKnown' => $bakeKnown, 'packKnown' => $packKnown] = $v;
    ?>
  <section class="manager-phone__panel" data-stage-state="<?php echo $h($bakeState['state']); ?>">
    <h2><?php bakery_te('manager_phone.bake'); ?></h2>
    <?php if ($bakeState['state'] === 'not_recorded'): ?>
      <p class="manager-phone__metric manager-phone__metric--muted"><?php bakery_te('ux.manager.production_not_recorded'); ?></p>
      <?php if ($target <= 0): ?>
        <p><?php bakery_te('manager_phone.bake_nothing_ordered'); ?></p>
      <?php endif; ?>
    <?php elseif ($bakeState['state'] === 'unavailable'): ?>
      <p class="manager-phone__metric manager-phone__metric--muted">-</p>
      <p><?php bakery_te('ux.manager.unavailable'); ?></p>
    <?php else: ?>
      <p class="manager-phone__metric"><?php echo number_format($produced); ?> / <?php echo number_format($target); ?></p>
      <div class="manager-phone__bar" aria-hidden="true"><span style="width:<?php echo $percent; ?>%"></span></div>
      <p><?php
        if ($bakeState['state'] === 'open') {
            echo htmlspecialchars(bakery_t('manager_phone.still_to_make', ['count' => $remaining]), ENT_QUOTES, 'UTF-8');
        } elseif ($bakeState['state'] === 'empty') {
            bakery_te('manager_phone.bake_nothing_ordered');
        } else {
            bakery_te('manager_phone.bake_covered');
        }
      ?></p>
      <?php if (!empty($summary['last_made_at'])): ?>
        <?php $madeTs = strtotime((string)$summary['last_made_at']); ?>
        <p class="manager-phone__cadence" data-made-by><?php echo $h(bakery_t('ux.manager.made_by', [
            'time' => $madeTs ? bakery_manager_phone_format_clock_timestamp($madeTs) : (string)$summary['last_made_at'],
            'name' => trim((string)($summary['last_made_by'] ?? '')) !== '' ? (string)$summary['last_made_by'] : '-',
        ])); ?></p>
      <?php endif; ?>
    <?php endif; ?>
    <?php
      // Same ladder as the Next card on Today, filtered to the kitchen steps.
      $kitchenAction = bakery_manager_phone_kitchen_action($ctx);
      $centerHref = (defined('BASE_URL') ? BASE_URL : '') . 'production_center.php?date=' . rawurlencode($date);
      $bakeHref = function_exists('bakery_ops_link_production')
          ? bakery_ops_link_production($date, [], 'manager')
          : (defined('BASE_URL') ? BASE_URL : '') . 'production.php?date=' . rawurlencode($date);
    ?>
    <?php if (!$bakeKnown || !$packKnown): ?>
      <p class="manager-phone__why"><?php bakery_te('ux.manager.why_skipped'); ?></p>
    <?php endif; ?>
    <?php if (bakery_manager_phone_link_ok($kitchenAction['href'])): ?>
    <a class="manager-phone__btn manager-phone__btn--primary" href="<?php echo $h($kitchenAction['href']); ?>"><?php bakery_te($kitchenAction['label_key']); ?></a>
    <?php endif; ?>
    <?php if (in_array($kitchenAction['key'], ['release', 'drift', 'review'], true)): ?>
      <?php if (bakery_manager_phone_link_ok($bakeHref)): ?>
      <a class="manager-phone__btn" href="<?php echo $h($bakeHref); ?>"><?php bakery_te('manager_phone.open_bake'); ?></a>
      <?php endif; ?>
    <?php else: ?>
      <?php if (bakery_manager_phone_link_ok($centerHref)): ?>
      <a class="manager-phone__btn" href="<?php echo $h($centerHref); ?>"><?php bakery_te('nav.item.production_center'); ?></a>
      <?php endif; ?>
    <?php endif; ?>
  </section>
  <?php
}

/** Card `kitchen_pack` (kitchen tab). See the Card registry. */
function bakery_manager_phone_card_kitchen_pack(array $ctx, array $v): void
{
    ['date' => $date, 'h' => $h, 'pack' => $pack, 'packState' => $packState] = $v;
    ?>
  <section class="manager-phone__panel" data-stage-state="<?php echo $h($packState['state']); ?>">
    <h2><?php bakery_te('manager_phone.pack'); ?></h2>
    <?php if ($packState['state'] === 'not_recorded'): ?>
      <p class="manager-phone__metric manager-phone__metric--muted"><?php bakery_te('ux.manager.pack_not_recorded'); ?></p>
    <?php elseif ($packState['state'] === 'unavailable'): ?>
      <p class="manager-phone__metric manager-phone__metric--muted">-</p>
      <p><?php bakery_te('ux.manager.unavailable'); ?></p>
    <?php else: ?>
      <p class="manager-phone__metric"><?php echo (int)($pack['percent'] ?? 0); ?>%</p>
      <div class="manager-phone__bar" aria-hidden="true"><span style="width:<?php echo (int)($pack['percent'] ?? 0); ?>%"></span></div>
      <p><?php echo number_format((int)($pack['checked_lines'] ?? 0)); ?> / <?php echo number_format((int)($pack['required_lines'] ?? 0)); ?> <?php bakery_te('manager_phone.pack_lines'); ?></p>
      <?php if (!empty($pack['last_checked_at'])): ?>
        <?php $packTs = strtotime((string)$pack['last_checked_at']); ?>
        <p class="manager-phone__cadence" data-packed-by><?php echo $h(bakery_t('ux.manager.packed_by', [
            'time' => $packTs ? bakery_manager_phone_format_clock_timestamp($packTs) : (string)$pack['last_checked_at'],
            'name' => trim((string)($pack['last_checked_by'] ?? '')) !== '' ? (string)$pack['last_checked_by'] : '-',
        ])); ?></p>
      <?php endif; ?>
    <?php endif; ?>
    <?php if (bakery_manager_phone_link_ok(bakery_ops_link_pack_list($date, ['view' => 'product'], 'manager'))): ?>
    <a class="manager-phone__btn manager-phone__btn--primary" href="<?php echo $h(bakery_ops_link_pack_list($date, ['view' => 'product'], 'manager')); ?>"><?php bakery_te('manager_phone.open_pack'); ?></a>
    <?php endif; ?>
  </section>
  <?php
}

/** Card `short_products` (kitchen tab). See the Card registry. */
function bakery_manager_phone_card_short_products(array $ctx, array $v): void
{
    ['h' => $h, 'shorts' => $shorts] = $v;
    ?>
  <?php if ($shorts): ?>
    <section class="manager-phone__panel">
      <h2><?php bakery_te('manager_phone.short_products'); ?></h2>
      <ul class="manager-phone__list">
        <?php foreach ($shorts as $row): ?>
          <li>
            <strong><?php echo $h($row['product_name']); ?></strong>
            <small><?php echo number_format((int)$row['remaining_quantity']); ?> <?php bakery_te('manager_phone.to_make'); ?></small>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>
  <?php
}

/** Card `bakers` (kitchen tab). See the Card registry. */
function bakery_manager_phone_card_bakers(array $ctx, array $v): void
{
    ['h' => $h] = $v;
    ?>
  <?php if (!empty($ctx['bakerRows'])): ?>
    <section class="manager-phone__panel">
      <h2><?php bakery_te('manager_phone.bakers'); ?></h2>
      <ul class="manager-phone__list">
        <?php foreach ($ctx['bakerRows'] as $baker): ?>
          <li>
            <strong><?php echo $h($baker['display_name']); ?></strong>
            <small><?php echo !empty($baker['is_active']) ? bakery_t('manager_phone.baker_active') : bakery_t('manager_phone.baker_idle'); ?>
              <?php if ($baker['last_opened_label'] !== ''): ?> · <?php echo $h($baker['last_opened_label']); ?><?php endif; ?></small>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>
  <?php
}

function bakery_manager_phone_missed_route_href(string $date, int $driverId): string
{
    if ($driverId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return '';
    }
    $base = defined('BASE_URL') ? BASE_URL : '';
    return $base . 'driver.php?driver_id=' . $driverId . '&date=' . rawurlencode($date);
}

function bakery_manager_phone_render_missed(array $ctx): void
{
    bakery_manager_phone_render_cards($ctx, 'missed');
}

/**
 * Values the Missed cards share, computed once per tab render.
 *
 * @return array<string,mixed>
 */
function bakery_manager_phone_missed_vars(array $ctx): array
{
    $date = (string)$ctx['date'];
    $h = 'bakery_manager_phone_h';
    $missed = $ctx['missed'] ?? ['failed' => [], 'pending' => [], 'unassigned' => []];
    $db = $ctx['db'] ?? null;
    $runFinished = !empty($ctx['run_finished']);
    $stillOut = [];
    $notRecorded = [];
    foreach ($missed['pending'] ?? [] as $row) {
        $isMissed = $runFinished || (is_array($row) && !empty($row['missed']));
        if ($isMissed) {
            $notRecorded[] = $row;
        } else {
            $stillOut[] = $row;
        }
    }
    $operating = is_array($ctx['operating'] ?? null) ? $ctx['operating'] : null;
    if (is_array($operating) && !empty($operating['available'])) {
        $unassignedCount = (int)($operating['unassigned_stops'] ?? 0);
        $unassignedRows = [];
        foreach ($operating['unassigned_by_zone'] ?? [] as $zone => $stops) {
            foreach ($stops as $stop) {
                if (!is_array($stop)) {
                    continue;
                }
                $stop['zone'] = (string)$zone;
                $unassignedRows[] = $stop;
            }
        }
    } else {
        $unassignedRows = is_array($missed['unassigned'] ?? null) ? $missed['unassigned'] : [];
        $unassignedCount = count($unassignedRows);
    }
    return [
        'date' => $date,
        'h' => $h,
        'missed' => $missed,
        'db' => $db,
        'runFinished' => $runFinished,
        'stillOut' => $stillOut,
        'notRecorded' => $notRecorded,
        'unassignedRows' => $unassignedRows,
        'unassignedCount' => $unassignedCount,
    ];
}

/** Card `exception_desk` (missed tab). See the Card registry. */
function bakery_manager_phone_card_exception_desk(array $ctx, array $v): void
{
    ['date' => $date, 'db' => $db] = $v;
    ?>
  <p class="manager-phone__cadence"><?php bakery_te('manager_phone.missed_intro'); ?></p>

  <?php if ($db instanceof PDO && function_exists('bakery_exception_desk_render')): ?>
    <?php bakery_exception_desk_render($db, $date, $ctx['exceptions'] ?? [], [
        // Alarms that fire only because nobody records that step stay listed, in one collapsed row.
        'untracked_types' => bakery_manager_phone_untracked_exception_types(is_array($ctx['recording'] ?? null) ? $ctx['recording'] : []),
    ]); ?>
  <?php endif; ?>
  <?php
}

/** Card `missed_buckets` (missed tab). See the Card registry. */
function bakery_manager_phone_card_missed_buckets(array $ctx, array $v): void
{
    ['date' => $date, 'h' => $h, 'missed' => $missed, 'stillOut' => $stillOut, 'notRecorded' => $notRecorded, 'unassignedRows' => $unassignedRows, 'unassignedCount' => $unassignedCount] = $v;
    ?>
  <section class="manager-phone__panel<?php echo $missed['failed'] ? ' manager-phone__panel--loud' : ''; ?>">
    <h2><?php echo htmlspecialchars(bakery_t('manager_phone.bucket_failed', ['count' => count($missed['failed'])]), ENT_QUOTES, 'UTF-8'); ?></h2>
    <?php if (!$missed['failed']): ?>
      <p><?php bakery_te('manager_phone.none'); ?></p>
    <?php else: ?>
      <ul class="manager-phone__list">
        <?php foreach ($missed['failed'] as $row): ?>
          <?php $routeHref = bakery_manager_phone_missed_route_href($date, (int)($row['driver_id'] ?? 0)); ?>
          <li>
            <strong><?php echo $h($row['customer_name']); ?></strong>
            <small><?php echo $h((string)$row['driver_name']); ?></small>
            <?php if ($routeHref !== ''): ?>
              <?php if (bakery_manager_phone_link_ok($routeHref)): ?>
              <a href="<?php echo $h($routeHref); ?>"><?php bakery_te('manager_phone.open_route'); ?></a>
              <?php endif; ?>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <?php if ($stillOut !== []): ?>
  <section class="manager-phone__panel">
    <h2><?php echo htmlspecialchars(bakery_t('manager_phone.bucket_still_out', ['count' => count($stillOut)]), ENT_QUOTES, 'UTF-8'); ?></h2>
    <ul class="manager-phone__list">
      <?php foreach ($stillOut as $row): ?>
        <?php $routeHref = bakery_manager_phone_missed_route_href($date, (int)($row['driver_id'] ?? 0)); ?>
        <li>
          <strong><?php echo $h($row['customer_name']); ?></strong>
          <small><?php echo $h((string)$row['driver_name']); ?></small>
          <?php if ($routeHref !== ''): ?>
            <?php if (bakery_manager_phone_link_ok($routeHref)): ?>
            <a href="<?php echo $h($routeHref); ?>"><?php bakery_te('manager_phone.open_route'); ?></a>
            <?php endif; ?>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>

  <?php if ($notRecorded !== []): ?>
  <section class="manager-phone__panel manager-phone__panel--loud">
    <h2><?php echo htmlspecialchars(bakery_t('manager_phone.bucket_pending', ['count' => count($notRecorded)]), ENT_QUOTES, 'UTF-8'); ?></h2>
    <ul class="manager-phone__list">
      <?php foreach ($notRecorded as $row): ?>
        <?php $routeHref = bakery_manager_phone_missed_route_href($date, (int)($row['driver_id'] ?? 0)); ?>
        <li>
          <strong><?php echo $h($row['customer_name']); ?></strong>
          <small><?php echo $h((string)$row['driver_name']); ?></small>
          <?php if ($routeHref !== ''): ?>
            <?php if (bakery_manager_phone_link_ok($routeHref)): ?>
            <a href="<?php echo $h($routeHref); ?>"><?php bakery_te('manager_phone.open_route'); ?></a>
            <?php endif; ?>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php elseif ($stillOut === []): ?>
  <section class="manager-phone__panel">
    <h2><?php echo htmlspecialchars(bakery_t('manager_phone.bucket_still_out', ['count' => 0]), ENT_QUOTES, 'UTF-8'); ?></h2>
    <p><?php bakery_te('manager_phone.none'); ?></p>
  </section>
  <?php endif; ?>

  <section class="manager-phone__panel<?php echo $unassignedCount > 0 && !empty($ctx['assignments_exist']) ? ' manager-phone__panel--loud' : ''; ?>">
    <h2><?php echo htmlspecialchars(bakery_operating_stops_no_driver_text($unassignedCount), ENT_QUOTES, 'UTF-8'); ?></h2>
    <?php if (!$unassignedRows): ?>
      <p><?php bakery_te('manager_phone.none'); ?></p>
    <?php else: ?>
      <ul class="manager-phone__list">
        <?php foreach ($unassignedRows as $row): ?>
          <li>
            <strong><?php echo $h((string)($row['customer_name'] ?? '')); ?></strong>
            <small><?php echo $h(bakery_operating_zone_label((string)($row['zone'] ?? ''))); ?></small>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if (bakery_manager_phone_link_ok(bakery_ops_link_driver_assignment($date, ['filter' => 'unassigned'], 'manager'))): ?>
      <a class="manager-phone__btn" href="<?php echo $h(bakery_ops_link_driver_assignment($date, ['filter' => 'unassigned'], 'manager')); ?>"><?php bakery_te('manager_phone.assign_these'); ?></a>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <?php if (bakery_manager_phone_link_ok((defined('BASE_URL') ? BASE_URL : '') . 'route_summary.php?date=' . rawurlencode($date))): ?>
  <a class="manager-phone__btn" href="<?php echo $h((defined('BASE_URL') ? BASE_URL : '') . 'route_summary.php?date=' . rawurlencode($date)); ?>"><?php bakery_te('manager_phone.photos'); ?></a>
  <?php endif; ?>
  <?php
}

function bakery_manager_phone_render_sheet(array $ctx): void
{
    $date = (string)$ctx['date'];
    $view = (string)$ctx['view'];
    $sheet = (string)$ctx['sheet'];
    $h = 'bakery_manager_phone_h';
    $close = bakery_manager_phone_href($date, $view);
    $drivers = $ctx['routePlan']['drivers'] ?? [];
    ?>
<?php /* The sheet is its own page (shell.js, data-sf-page-sheet): the phone Back button goes
   to Bakery Manager under it, Close, the backdrop and Escape go back the same way, and a
   save lands on the result without leaving the sheet in history. */ ?>
<div class="manager-phone-sheet" role="dialog" aria-modal="true" data-sheet="<?php echo $h($sheet); ?>" data-sf-page-sheet>
  <a class="manager-phone-sheet__backdrop" href="<?php echo $h($close); ?>" data-sf-sheet-close tabindex="-1" aria-label="<?php bakery_te('common.close'); ?>"></a>
  <div class="manager-phone-sheet__card">
    <a class="manager-phone-sheet__close" href="<?php echo $h($close); ?>" data-sf-sheet-close><?php bakery_te('common.close'); ?></a>
    <?php if ($sheet === 'move'): ?>
      <h2><?php bakery_te('manager_phone.move_stop'); ?></h2>
      <form method="post" class="manager-phone-sheet__form">
        <?php echo bakery_csrf_field(); ?>
        <input type="hidden" name="manager_mutation" value="phone_move">
        <input type="hidden" name="view" value="<?php echo $h($view); ?>">
        <p><?php bakery_te('manager_phone.pick_stop'); ?></p>
        <div class="exception-desk__chips manager-phone-sheet__chips">
          <?php foreach ($ctx['movable_stops'] as $stop): ?>
            <label class="exception-desk__chip">
              <input type="radio" name="daily_order_id" value="<?php echo (int)$stop['daily_order_id']; ?>" required>
              <span><?php echo $h($stop['customer_name']); ?><?php if ($stop['driver_name'] !== ''): ?> · <?php echo $h($stop['driver_name']); ?><?php endif; ?></span>
            </label>
          <?php endforeach; ?>
        </div>
        <p><?php bakery_te('manager_phone.pick_driver'); ?></p>
        <div class="exception-desk__chips">
          <?php foreach ($drivers as $driver): ?>
            <label class="exception-desk__chip">
              <input type="radio" name="to_driver_id" value="<?php echo (int)$driver['id']; ?>" required>
              <span><?php echo $h((string)$driver['name']); ?></span>
            </label>
          <?php endforeach; ?>
        </div>
        <button class="manager-phone__btn manager-phone__btn--primary" type="submit"><?php bakery_te('manager_phone.confirm_move'); ?></button>
      </form>
    <?php elseif ($sheet === 'qty'): ?>
      <h2><?php bakery_te('manager_phone.change_qty'); ?></h2>
      <form method="get" class="manager-phone-sheet__form">
        <input type="hidden" name="date" value="<?php echo $h($date); ?>">
        <input type="hidden" name="view" value="<?php echo $h($view); ?>">
        <input type="hidden" name="sheet" value="qty">
        <label><?php bakery_te('common.search'); ?>
          <input type="search" name="q" value="<?php echo $h((string)$ctx['qty_query']); ?>" placeholder="<?php bakery_te('manager_phone.search_customer'); ?>"<?php echo empty($ctx['qty_customer']) ? ' autofocus' : ''; ?>>
        </label>
        <button class="manager-phone__btn" type="submit"><?php bakery_te('common.search'); ?></button>
      </form>
      <?php if ($ctx['qty_matches']): ?>
        <ul class="manager-phone__list">
          <?php foreach ($ctx['qty_matches'] as $match): ?>
            <li>
              <a data-sf-replace href="<?php echo $h(bakery_manager_phone_href($date, $view, ['sheet' => 'qty', 'customer_id' => (int)$match['id'], 'q' => (string)$ctx['qty_query']])); ?>">
                <?php echo $h($match['name']); ?>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if ($ctx['qty_customer']): ?>
        <h3><?php echo $h((string)$ctx['qty_customer']['name']); ?></h3>
        <?php if (!$ctx['qty_items']): ?>
          <p><?php bakery_te('manager_phone.no_dated_items'); ?></p>
        <?php else: ?>
          <?php foreach ($ctx['qty_items'] as $item): ?>
            <form method="post" class="manager-phone-sheet__qty">
              <?php echo bakery_csrf_field(); ?>
              <input type="hidden" name="manager_mutation" value="phone_qty">
              <input type="hidden" name="view" value="<?php echo $h($view); ?>">
              <input type="hidden" name="customer_id" value="<?php echo (int)$ctx['qty_customer']['id']; ?>">
              <input type="hidden" name="product_id" value="<?php echo (int)$item['product_id']; ?>">
              <label><?php echo $h((string)($item['product_name'] ?? ('#' . $item['product_id']))); ?>
                <input type="number" name="quantity" min="0" step="1" value="<?php echo (int)$item['quantity']; ?>">
              </label>
              <button class="manager-phone__btn manager-phone__btn--primary" type="submit"><?php bakery_te('common.save'); ?></button>
            </form>
          <?php endforeach; ?>
        <?php endif; ?>
      <?php endif; ?>
    <?php elseif ($sheet === 'close'): ?>
      <?php
        $closeDriverId = (int)($_GET['driver_id'] ?? 0);
        $db = $ctx['db'] ?? null;
        $driverName = '';
        foreach ($ctx['driverRows'] ?? [] as $row) {
            if ((int)$row['id'] === $closeDriverId) {
                $driverName = (string)$row['name'];
                break;
            }
        }
        // No load row means no Loaded 0, no balance and no default returned count.
        $closeLoadState = is_string($ctx['close_load_state'] ?? null)
            ? (string)$ctx['close_load_state']
            : ($db instanceof PDO ? bakery_manager_phone_driver_load_state($db, $date, $closeDriverId) : 'unavailable');
        $lines = ($closeLoadState === 'recorded' && $db instanceof PDO && $closeDriverId > 0 && function_exists('bakery_inventory_closeout_lines'))
            ? bakery_inventory_closeout_lines($db, $date, $closeDriverId)
            : [];
      ?>
      <h2><?php bakery_te('manager_phone.close_route'); ?></h2>
      <p class="manager-phone__cadence"><?php echo $h($driverName !== '' ? $driverName : ('#' . $closeDriverId)); ?></p>
      <?php if ($closeDriverId > 0 && $closeLoadState === 'not_recorded'): ?>
        <p class="manager-phone__metric manager-phone__metric--muted" data-loads="not_recorded"><?php bakery_te('ux.manager.loads_not_recorded'); ?></p>
      <?php elseif ($closeDriverId > 0 && $closeLoadState === 'unavailable'): ?>
        <p class="manager-phone__metric manager-phone__metric--muted">-</p>
        <p><?php bakery_te('ux.manager.unavailable'); ?></p>
      <?php elseif ($closeDriverId <= 0 || $lines === []): ?>
        <p><?php bakery_te('manager_phone.close_route_empty'); ?></p>
      <?php else: ?>
        <form method="post" action="<?php echo $h((defined('BASE_URL') ? BASE_URL : '') . 'route_closeout.php'); ?>" class="manager-phone-sheet__form manager-phone-sheet__close">
          <?php echo bakery_csrf_field(); ?>
          <input type="hidden" name="delivery_date" value="<?php echo $h($date); ?>">
          <input type="hidden" name="driver_id" value="<?php echo $closeDriverId; ?>">
          <input type="hidden" name="return" value="manager">
          <?php /* Old Safari and Chrome do not send the pressed button: carry the action. */ ?>
          <input type="hidden" name="action" value="close_route">
          <ul class="manager-phone__closeout-lines" data-van-math="loaded - delivered - credits - returned - wasted">
            <?php foreach ($lines as $line):
                $pid = (int)$line['product_id'];
                $loaded = (int)$line['loaded_quantity'];
                $delivered = (int)$line['delivered_quantity'];
                $credits = (int)($line['credits_quantity'] ?? 0);
                $returned = (int)$line['returned_quantity'];
                $wasted = (int)$line['wasted_quantity'];
                $balance = $loaded - $delivered - $credits - $returned - $wasted;
                $defaultReturned = max(0, $loaded - $delivered - $credits);
            ?>
              <li>
                <strong><?php echo $h((string)$line['product_name']); ?></strong>
                <span><?php bakery_te('manager_phone.closeout_loaded'); ?> <?php echo number_format($loaded); ?></span>
                <span><?php bakery_te('manager_phone.closeout_delivered'); ?> <?php echo number_format($delivered); ?></span>
                <span><?php bakery_te('manager_phone.closeout_credits'); ?> <?php echo number_format($credits); ?></span>
                <label><?php bakery_te('manager_phone.closeout_returned'); ?>
                  <input type="number" min="0" step="1" inputmode="numeric" name="line[<?php echo $pid; ?>][returned]" value="<?php echo $defaultReturned; ?>">
                </label>
                <label><?php bakery_te('manager_phone.closeout_waste'); ?>
                  <input type="number" min="0" step="1" inputmode="numeric" name="line[<?php echo $pid; ?>][wasted]" value="<?php echo $wasted; ?>">
                </label>
                <span class="manager-phone__van-math" data-balance="<?php echo $balance; ?>"><?php bakery_te('manager_phone.closeout_balance'); ?>: <?php echo $balance; ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
          <p class="manager-phone__cadence"><?php bakery_te('manager_phone.closeout_van_math'); ?></p>
          <button class="manager-phone__btn manager-phone__btn--primary" type="submit" name="action" value="close_route"><?php bakery_te('manager_phone.confirm_close_route'); ?></button>
        </form>
      <?php endif; ?>
    <?php else: ?>
      <h2><?php bakery_te('manager_phone.skip_stop'); ?></h2>
      <form method="post" class="manager-phone-sheet__form">
        <?php echo bakery_csrf_field(); ?>
        <input type="hidden" name="manager_mutation" value="phone_skip">
        <input type="hidden" name="view" value="<?php echo $h($view); ?>">
        <p><?php bakery_te('manager_phone.pick_stop'); ?></p>
        <div class="exception-desk__chips manager-phone-sheet__chips">
          <?php foreach ($ctx['skip_stops'] as $stop): ?>
            <?php if ((string)$stop['delivery_status'] === 'cancelled') { continue; } ?>
            <label class="exception-desk__chip">
              <input type="radio" name="daily_order_id" value="<?php echo (int)$stop['daily_order_id']; ?>" required>
              <span><?php echo $h($stop['customer_name']); ?> · <?php echo $h(bakery_manager_phone_status_label((string)$stop['delivery_status'])); ?></span>
            </label>
          <?php endforeach; ?>
        </div>
        <label><?php bakery_te('manager_phone.skip_reason'); ?>
          <input name="skip_reason" maxlength="500" required>
        </label>
        <button class="manager-phone__btn manager-phone__btn--primary" type="submit"><?php bakery_te('manager_phone.confirm_skip'); ?></button>
      </form>
      <h3><?php bakery_te('manager_phone.restore_skipped'); ?></h3>
      <?php foreach ($ctx['skip_stops'] as $stop): ?>
        <?php if ((string)$stop['delivery_status'] !== 'cancelled') { continue; } ?>
        <form method="post" class="manager-phone-sheet__qty">
          <?php echo bakery_csrf_field(); ?>
          <input type="hidden" name="manager_mutation" value="phone_unskip">
          <input type="hidden" name="view" value="<?php echo $h($view); ?>">
          <input type="hidden" name="daily_order_id" value="<?php echo (int)$stop['daily_order_id']; ?>">
          <span><?php echo $h($stop['customer_name']); ?></span>
          <button class="manager-phone__btn" type="submit"><?php bakery_te('manager_phone.restore'); ?></button>
        </form>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</div>
    <?php
}
