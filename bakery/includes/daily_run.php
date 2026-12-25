<?php
/**
 * Daily Run — step-by-step operating checklist for one bakery day.
 *
 * Builds on dashboard_command_center.php and demand_review.php.
 * Does not invent lifecycle fields; derives stage state from existing tables.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/dashboard_command_center.php';
require_once __DIR__ . '/daily_order_generation.php';
require_once __DIR__ . '/demand_review.php';
require_once __DIR__ . '/demand_confirmation.php';
require_once __DIR__ . '/production_plan.php';
require_once __DIR__ . '/operational_exceptions.php';
require_once __DIR__ . '/product_inventory.php';
require_once __DIR__ . '/pan_carry.php';
if (file_exists(__DIR__ . '/operational_timeline.php')) {
    require_once __DIR__ . '/operational_timeline.php';
}

/**
 * Whether the operating_day_closeouts table is available.
 */
function bakery_daily_run_closeout_ready(PDO $db): bool
{
    return table_exists($db, 'operating_day_closeouts');
}

/**
 * Fetch closeout row for a date, or null.
 */
function bakery_daily_run_get_closeout(PDO $db, string $date): ?array
{
    if (!bakery_daily_run_closeout_ready($db)) {
        return null;
    }
    $stmt = $db->prepare('
        SELECT operating_date, closed_at, closed_by_user_id, manager_note,
               reopened_at, reopened_by_user_id
        FROM operating_day_closeouts
        WHERE operating_date = ?
        LIMIT 1
    ');
    $stmt->execute([$date]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * True when the manager has closed the day and not reopened it since.
 */
function bakery_daily_run_is_closed(array $closeout): bool
{
    if ($closeout === []) {
        return false;
    }
    if (empty($closeout['closed_at'])) {
        return false;
    }
    // Reopen sets reopened_at; re-close clears it.
    return empty($closeout['reopened_at']);
}

/**
 * One day-state per request: an opt-in memo for bakery_daily_run_build.
 *
 * Off by default, so tests and scripts always see fresh data. A read page
 * (Bakery Manager, Daily Brief) switches it on for a GET so a second build of
 * the same date reuses the first. Anything that gates a write passes
 * $fresh = true and never reads or fills the memo. command_center_builds
 * counts how many times this request ran the command center through Daily Run
 * or its accessor.
 *
 * @return array{enabled:bool,runs:array<string,array>,command_center_builds:int}
 */
function &bakery_daily_run_memo_state(): array
{
    static $state = ['enabled' => false, 'runs' => [], 'command_center_builds' => 0];
    return $state;
}

function bakery_daily_run_memo_enable(): void
{
    $state =& bakery_daily_run_memo_state();
    $state['enabled'] = true;
}

/** Switch the memo off and forget what it held. */
function bakery_daily_run_memo_disable(): void
{
    $state =& bakery_daily_run_memo_state();
    $state['enabled'] = false;
    $state['runs'] = [];
}

function bakery_daily_run_memo_clear(): void
{
    $state =& bakery_daily_run_memo_state();
    $state['runs'] = [];
}

function bakery_daily_run_memo_enabled(): bool
{
    $state =& bakery_daily_run_memo_state();
    return $state['enabled'];
}

/** @return array{enabled:bool,dates:int,command_center_builds:int} */
function bakery_daily_run_memo_stats(): array
{
    $state =& bakery_daily_run_memo_state();
    return [
        'enabled' => $state['enabled'],
        'dates' => count($state['runs']),
        'command_center_builds' => $state['command_center_builds'],
    ];
}

/** Run the command center once and count it. Callers use bakery_daily_run_command_center. */
function bakery_daily_run_fresh_command_center(PDO $db, string $date): array
{
    $state =& bakery_daily_run_memo_state();
    $state['command_center_builds']++;
    return bakery_dashboard_command_center($db, $date);
}

/**
 * Read a command-center metric without turning "unavailable" into 0. Returns
 * null when the stage, the metric or its value is unavailable. An "empty"
 * cell (no applicable records) is an honest 0.
 */
function bakery_daily_run_cc_value(array $ccStages, string $stageKey, string $metricKey): ?int
{
    $cell = $ccStages[$stageKey]['metrics'][$metricKey] ?? null;
    if (!is_array($cell) || (string)($cell['state'] ?? 'ready') === 'unavailable') {
        return null;
    }
    if (($cell['value'] ?? null) === null) {
        return (string)($cell['state'] ?? '') === 'empty' ? 0 : null;
    }
    return (int)$cell['value'];
}

/**
 * The command center for a date. It comes from the Daily Run build when one is
 * given for that date, so the page and Daily Run cannot disagree. When Daily
 * Run failed (null), it builds the command center on its own.
 */
function bakery_daily_run_command_center(PDO $db, string $date, ?array $dailyRun = null): array
{
    if (is_array($dailyRun)
        && (string)($dailyRun['date'] ?? '') === $date
        && is_array($dailyRun['command_center'] ?? null)) {
        return $dailyRun['command_center'];
    }
    return bakery_daily_run_fresh_command_center($db, $date);
}

/**
 * Record manager closeout for an operating date.
 */
function bakery_daily_run_close_day(PDO $db, string $date, ?int $userId, ?string $note): void
{
    if (!bakery_daily_run_closeout_ready($db)) {
        throw new RuntimeException(bakery_t('daily_run.err_closeout_missing'));
    }
    // This build gates a write, so it never reads the per-request memo.
    $runState = bakery_daily_run_build($db, $date, true);
    if (empty($runState['operational_complete'])) {
        throw new RuntimeException(bakery_t('daily_run.err_cannot_close'));
    }
    $stmt = $db->prepare('
        INSERT INTO operating_day_closeouts
            (operating_date, closed_at, closed_by_user_id, manager_note, reopened_at, reopened_by_user_id)
        VALUES (?, NOW(), ?, ?, NULL, NULL)
        ON DUPLICATE KEY UPDATE
            closed_at = NOW(),
            closed_by_user_id = VALUES(closed_by_user_id),
            manager_note = VALUES(manager_note),
            reopened_at = NULL,
            reopened_by_user_id = NULL
    ');
    $stmt->execute([$date, $userId, $note !== '' ? $note : null]);
    bakery_daily_run_memo_clear();
    if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_DAY_CLOSED')) {
        bakery_record_operational_event($db, BAKERY_OP_DAY_CLOSED, 'Manager closed operating day ' . $date, [
            'operational_date' => $date,
            'metadata' => $note !== '' ? ['manager_note' => $note] : [],
        ]);
    } elseif (function_exists('app_log')) {
        app_log("Daily run closed for {$date} by user " . ($userId ?? 'unknown'), 'info');
    }
    try {
        if (function_exists('bakery_pan_carry_forward_day')) {
            bakery_pan_carry_forward_day($db, $date);
        }
    } catch (Throwable $e) {
        error_log('pan carry after close ' . $date . ': ' . $e->getMessage());
    }
}

/**
 * Reopen a previously closed operating date.
 */
function bakery_daily_run_reopen_day(PDO $db, string $date, ?int $userId): void
{
    if (!bakery_daily_run_closeout_ready($db)) {
        throw new RuntimeException(bakery_t('daily_run.err_closeout_missing'));
    }
    $stmt = $db->prepare('
        UPDATE operating_day_closeouts
        SET reopened_at = NOW(), reopened_by_user_id = ?
        WHERE operating_date = ? AND closed_at IS NOT NULL
    ');
    $stmt->execute([$userId, $date]);
    if ($stmt->rowCount() === 0) {
        throw new RuntimeException(bakery_t('daily_run.err_not_closed'));
    }
    bakery_daily_run_memo_clear();
    if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_DAY_REOPENED')) {
        bakery_record_operational_event($db, BAKERY_OP_DAY_REOPENED, 'Manager reopened operating day ' . $date, [
            'operational_date' => $date,
        ]);
    } elseif (function_exists('app_log')) {
        app_log("Daily run reopened for {$date} by user " . ($userId ?? 'unknown'), 'info');
    }
}

/**
 * Plural-aware catalog text: "<base>_one" for 1, "<base>_many" otherwise.
 * :count gets the number with thousands separators.
 */
function bakery_daily_run_count_text(string $base, int $n): string
{
    return bakery_t($base . ($n === 1 ? '_one' : '_many'), ['count' => number_format($n)]);
}

/**
 * Map internal stage state to Daily Run UI vocabulary.
 */
function bakery_daily_run_ui_state(string $state, bool $hasBlockers = false, bool $inProgress = false): string
{
    if ($state === 'unknown') {
        return 'unavailable';
    }
    if ($state === 'empty') {
        return 'empty';
    }
    if ($hasBlockers) {
        return 'needs_attention';
    }
    if ($inProgress) {
        return 'in_progress';
    }
    if ($state === 'attention') {
        return 'needs_attention';
    }
    if ($state === 'ok') {
        return 'complete';
    }
    return 'not_started';
}

/**
 * Count stages that count toward progress (complete or nothing-to-do).
 */
function bakery_daily_run_counts_toward_progress(string $uiState): bool
{
    return in_array($uiState, ['complete', 'empty'], true);
}

/**
 * Build required product quantities for a date (daily orders preferred, else standing).
 *
 * @return array{by_product: array<int,int>, has_daily: bool, required_units: int, product_count: int}
 */
function bakery_daily_run_required_products(PDO $db, string $date, int $weekday, ?array $review = null): array
{
    if (!function_exists('bakery_operating_demand_by_product')) {
        require_once __DIR__ . '/demand_review.php';
    }
    if (function_exists('bakery_operating_demand_by_product')) {
        $demand = bakery_operating_demand_by_product($db, $date, [], $review);
        return [
            'by_product' => $demand['by_product'],
            'has_daily' => $demand['has_daily'],
            'required_units' => $demand['required_units'],
            'product_count' => $demand['product_count'],
        ];
    }

    $byProduct = [];
    $hasDaily = false;

    if (table_exists($db, 'daily_order_items') && table_exists($db, 'daily_orders')) {
        $stmt = $db->prepare("
            SELECT doi.product_id, SUM(doi.quantity) AS qty
            FROM daily_order_items doi
            JOIN daily_orders do ON do.id = doi.daily_order_id
            WHERE do.order_date = ? AND doi.quantity > 0" . bakery_order_goods_only_sql($db, 'doi') . "
            GROUP BY doi.product_id
        ");
        $stmt->execute([$date]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byProduct[(int)$row['product_id']] = (int)$row['qty'];
        }
        $hasDaily = count($byProduct) > 0;
    }

    if (!$hasDaily && table_exists($db, 'standing_orders')) {
        $dayClause = bakery_standing_day_in_clause($weekday);
        $stmt = $db->prepare("
            SELECT product_id, SUM(quantity) AS qty
            FROM standing_orders
            WHERE quantity > 0 AND day_of_week {$dayClause['sql']}
            GROUP BY product_id
        ");
        $stmt->execute($dayClause['values']);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byProduct[(int)$row['product_id']] = (int)$row['qty'];
        }
    }

    return [
        'by_product' => $byProduct,
        'has_daily' => $hasDaily,
        'required_units' => array_sum($byProduct),
        'product_count' => count($byProduct),
    ];
}

/**
 * Standing orders for this weekday that have no standing route or driver.
 *
 * @return list<array{customer_id:int, customer_name:string, products:list<array{name:string, quantity:int}>, summary:string}>
 */
function bakery_daily_run_unrouted_standing_orders(PDO $db, string $date): array
{
    if (!table_exists($db, 'standing_orders') || !table_exists($db, 'customers') || !table_exists($db, 'products')) {
        return [];
    }
    $day = bakery_standing_day_from_date($date);
    $dayClause = bakery_standing_day_in_clause($day);
    $routeSql = '1 = 0';
    $routeParams = [];
    if (table_exists($db, 'standing_routes')) {
        $routeSql = 'CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END = ?';
        $routeParams[] = $day;
    }
    $stmt = $db->prepare(
        'SELECT c.id AS customer_id, c.name AS customer_name, p.name AS product_name, so.quantity
         FROM standing_orders so
         JOIN customers c ON c.id = so.customer_id AND c.is_active = 1
         ' . bakery_sfb_ops_origin_clause('c', $db) . '
         JOIN products p ON p.id = so.product_id
         WHERE so.quantity > 0
           AND so.day_of_week ' . $dayClause['sql'] . '
           AND NOT EXISTS (
               SELECT 1 FROM standing_routes sr
               WHERE sr.customer_id = c.id AND ' . $routeSql . '
           )
         ORDER BY c.name, p.name'
    );
    $stmt->execute([...$dayClause['values'], ...$routeParams]);
    $grouped = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $customerId = (int)$row['customer_id'];
        if (!isset($grouped[$customerId])) {
            $grouped[$customerId] = [
                'customer_id' => $customerId,
                'customer_name' => (string)$row['customer_name'],
                'products' => [],
            ];
        }
        $grouped[$customerId]['products'][] = [
            'name' => (string)$row['product_name'],
            'quantity' => (int)$row['quantity'],
        ];
    }
    $rows = [];
    foreach ($grouped as $row) {
        $parts = [];
        foreach ($row['products'] as $product) {
            $parts[] = $product['name'] . ' × ' . $product['quantity'];
        }
        $row['summary'] = implode(', ', $parts);
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Build the full Daily Run payload for one operating date.
 *
 * With the memo on (bakery_daily_run_memo_enable), a second call for the same
 * date in the same request returns the first result. $fresh = true always
 * rebuilds and leaves the memo alone; use it for any build that gates a write.
 *
 * @return array
 */
function bakery_daily_run_build(PDO $db, string $date, bool $fresh = false): array
{
    $memo =& bakery_daily_run_memo_state();
    $memoKey = spl_object_id($db) . '|' . $date;
    if (!$fresh && $memo['enabled'] && isset($memo['runs'][$memoKey])) {
        return $memo['runs'][$memoKey];
    }
    unset($memo);

    $weekday = bakery_standing_day_from_date($date);
    $weekStart = bakery_dashboard_week_start_monday($date);
    $base = defined('BASE_URL') ? BASE_URL : '';

    $links = [
        'daily_run' => $base . 'daily_run.php?date=' . rawurlencode($date),
        'daily_orders' => bakery_ops_link_daily_orders($date, [], 'daily_run'),
        'production_center' => bakery_ops_link_production_center($weekStart, ['date' => $date], 'daily_run'),
        'production' => bakery_ops_link_production($date, [], 'daily_run'),
        'pack' => bakery_ops_link_pack_list($date, [], 'daily_run'),
        'inventory' => bakery_ops_link_inventory($date, [], 'daily_run'),
        'driver_assignment' => bakery_ops_link_driver_assignment($date, [], 'daily_run'),
        'driver_load' => bakery_ops_link_driver_load($date, [], 'daily_run'),
        'route_closeout' => bakery_ops_link_route_closeout($date, [], 'daily_run'),
        'driver_list' => bakery_ops_link_driver_list($date, [], 'daily_run'),
        'driver_route' => $base . 'driver.php?date=' . rawurlencode($date),
        'invoice' => bakery_ops_link_billing($date, [], 'daily_run'),
        'invoice_delivered' => bakery_ops_link_billing($date, ['status' => 'delivered'], 'daily_run'),
        'index' => bakery_ops_link_append_return($base . 'index.php?date=' . rawurlencode($date), 'daily_run'),
    ];

    $blockers = [];
    $sectionErrors = [];
    $routeLosses = [];

    $inventoryReady = false;
    if (function_exists('bakery_inventory_ready')) {
        try {
            $inventoryReady = bakery_inventory_ready($db);
        } catch (Throwable $e) {
            $inventoryReady = false;
        }
    }

    // Demand review (canonical standing vs daily comparison).
    $demandReview = null;
    $demandError = null;
    try {
        if (table_exists($db, 'daily_orders')) {
            $demandReview = bakery_demand_review_build($db, $date, []);
        }
    } catch (Throwable $e) {
        error_log('daily_run demand: ' . $e->getMessage());
        $demandError = bakery_dashboard_safe_error_message($e);
        $sectionErrors['demand'] = $demandError;
    }

    $required = bakery_daily_run_required_products(
        $db,
        $date,
        $weekday,
        is_array($demandReview) ? $demandReview : null
    );
    $requiredByProduct = $required['by_product'];
    $requiredUnits = $required['required_units'];
    $productCount = $required['product_count'];

    // --- Stage 1: Confirm Demand ---
    $demandStage = [
        'key' => 'confirm_demand',
        'step' => 1,
        'label' => bakery_t('ux.stage.confirm_demand'),
        'ui_state' => 'not_started',
        'summary' => '',
        'metrics' => [],
        'blockers' => [],
        'action_label' => bakery_t('ux.action.review_demand'),
        'href' => $links['daily_orders'],
    ];

    if ($demandError) {
        $demandStage['ui_state'] = 'unavailable';
        $demandStage['summary'] = bakery_ops_label('ops.ex.demand_unavailable.title', 'Demand data unavailable');
        $blockers[] = [
            'severity' => 'critical',
            'stage' => 'confirm_demand',
            'title' => $demandStage['summary'],
            'title_en' => 'Demand data unavailable',
            'detail' => $demandError,
            'href' => $links['daily_orders'],
            'action' => bakery_ops_label('ops.act.open_daily_orders', 'Open Daily Orders'),
            'action_en' => 'Open Daily Orders',
        ];
    } elseif ($demandReview === null) {
        $demandStage['ui_state'] = 'unavailable';
        $demandStage['summary'] = bakery_t('daily_run.sum.orders_not_installed');
    } else {
        $ds = $demandReview['summary'];
        $emptyStopFlags = bakery_demand_review_empty_stop_flags($demandReview['customers'] ?? []);
        $demandStage['metrics'] = [
            ['label' => bakery_t('daily_run.metric.expected_customers'), 'value' => (int)$ds['expected_customers']],
            ['label' => bakery_t('daily_run.metric.with_dated'), 'value' => (int)$ds['customers_with_daily']],
            ['label' => bakery_t('daily_run.metric.missing_daily'), 'value' => (int)$ds['missing_daily']],
            ['label' => bakery_t('daily_run.metric.changed_standing'), 'value' => (int)$ds['changed']],
            ['label' => bakery_t('daily_run.metric.empty_dated'), 'value' => (int)$emptyStopFlags['count']],
        ];

        $attentionCount = (int)$ds['missing_daily'] + (int)$emptyStopFlags['count'];
        if ((int)$ds['expected_customers'] === 0 && (int)$ds['customers_with_daily'] === 0) {
            $demandStage['ui_state'] = 'empty';
            $demandStage['summary'] = bakery_t('daily_run.sum.no_demand');
        } elseif ($attentionCount > 0) {
            $demandStage['ui_state'] = 'needs_attention';
            $parts = [];
            if ((int)$ds['missing_daily'] > 0) {
                $parts[] = bakery_daily_run_count_text('daily_run.sum.missing_dated', (int)$ds['missing_daily']);
                $blockers[] = bakery_ops_exception([
                    'type' => 'demand_missing_daily',
                    'severity' => 'critical',
                    'stage' => 'confirm_demand',
                    'category' => 'demand',
                    'title' => 'Standing customers without dated orders',
                    'title_key' => 'ops.ex.demand_missing_daily_run.title',
                    'detail' => (int)$ds['missing_daily'] . ' expected customer'
                        . ((int)$ds['missing_daily'] === 1 ? '' : 's')
                        . ' have standing demand but no daily_orders row for this date.',
                    'detail_key' => ['ops.ex.demand_missing_daily_run.detail_one', 'ops.ex.demand_missing_daily_run.detail_many'],
                    'count' => (int)$ds['missing_daily'],
                    'href' => bakery_ops_link_daily_orders($date, ['review' => 'missing'], 'daily_run'),
                    'action' => 'Review Demand',
                    'action_key' => 'ops.act.review_demand',
                ]);
            }
            if ((int)$emptyStopFlags['count'] > 0) {
                $emptyNames = $emptyStopFlags['names'];
                $parts[] = bakery_daily_run_count_text('daily_run.sum.empty_dated', (int)$emptyStopFlags['count']);
                $blockers[] = bakery_ops_exception([
                    'type' => 'demand_empty_daily',
                    'severity' => 'warning',
                    'stage' => 'confirm_demand',
                    'category' => 'demand',
                    'title' => bakery_t('demand.empty_daily_label'),
                    'detail' => bakery_t('daily_run.empty_orders_detail', [
                        'count' => (int)$emptyStopFlags['count'],
                        'stores' => implode(', ', $emptyNames),
                    ]),
                    'count' => (int)$emptyStopFlags['count'],
                    'href' => bakery_ops_link_daily_orders($date, ['review' => 'empty'], 'daily_run'),
                    'action' => 'Review Demand',
                    'action_key' => 'ops.act.review_demand',
                ]);
            }
            $demandStage['summary'] = implode(' · ', $parts);
        } elseif ((int)$ds['expected_customers'] > 0 && (int)$ds['customers_with_daily'] === 0) {
            $demandStage['ui_state'] = 'needs_attention';
            $demandStage['summary'] = bakery_t('daily_run.sum.standing_no_dated');
            $blockers[] = bakery_ops_exception([
                'type' => 'demand_no_orders',
                'severity' => 'critical',
                'stage' => 'confirm_demand',
                'category' => 'demand',
                'title' => 'No daily orders for this date',
                'title_key' => 'ops.ex.demand_no_orders.title',
                'detail' => 'Standing forecast exists for this weekday, but no dated commercial orders have been created.',
                'detail_key' => 'ops.ex.demand_no_orders_run.detail',
                'href' => bakery_ops_link_daily_orders($date, ['review' => 'differences'], 'daily_run'),
                'action' => 'Generate or Review Daily Orders',
                'action_key' => 'ops.act.generate_or_review_orders',
            ]);
        } else {
            // Generation shape looks healthy. Confirmation (when installed)
            // decides whether stage 1 is truly complete and can gate closeout.
            $demandStage['ui_state'] = 'complete';
            $demandStage['summary'] = bakery_daily_run_count_text('daily_run.sum.customers', (int)$ds['customers_with_daily'])
                . ' · ' . bakery_daily_run_count_text('daily_run.sum.units_committed', (int)$ds['daily_units']);
            if ((int)$ds['changed'] > 0) {
                $demandStage['summary'] .= ' · ' . bakery_daily_run_count_text('daily_run.sum.intentional', (int)$ds['changed']);
            }
        }

        // Explicit manager confirmation ("Tomorrow, confirmed"). When the
        // demand_confirmations table is available, stage 1 stays incomplete
        // until confirmed (and reopens on post-confirm demand drift), which
        // hard-gates Daily Run closeout via operational_complete.
        try {
            $confirmState = bakery_demand_confirmation_state($db, $date);
            $confirmable = bakery_demand_is_confirmable($ds);
            $demandStage['confirmation'] = [
                'available' => $confirmState['available'],
                'confirmable' => $confirmable,
                'confirmation' => $confirmState['confirmation'],
                'changed_since' => $confirmState['changed_since'],
            ];
            if ($confirmState['confirmation'] !== null
                && $confirmState['changed_since']['count'] > 0) {
                $demandStage['summary'] .= ' · '
                    . bakery_daily_run_count_text('daily_run.sum.since_confirm', (int)$confirmState['changed_since']['count']);
            }

            if ($confirmState['available'] && $demandStage['ui_state'] === 'complete' && $confirmable) {
                if ($confirmState['confirmation'] === null) {
                    $demandStage['ui_state'] = 'needs_attention';
                    $demandStage['summary'] .= ' · ' . bakery_t('daily_run.sum.awaiting_confirm');
                    $demandStage['action_label'] = bakery_t('ux.stage.confirm_demand');
                    $demandStage['href'] = $links['daily_run'] . '#confirm_demand';
                    $blockers[] = bakery_ops_exception([
                        'type' => 'demand_unconfirmed',
                        'severity' => 'critical',
                        'stage' => 'confirm_demand',
                        'category' => 'demand',
                        'title' => 'Demand not confirmed',
                        'title_key' => 'ops.ex.demand_unconfirmed.title',
                        'detail' => 'Dated orders are ready. Confirm demand before later stages can finish the day.',
                        'detail_key' => 'ops.ex.demand_unconfirmed.detail',
                        'href' => $links['daily_run'] . '#confirm_demand',
                        'action' => bakery_t('ux.stage.confirm_demand'),
                        'action_en' => 'Confirm Demand',
                    ]);
                } elseif ((int)$confirmState['changed_since']['count'] > 0) {
                    $demandStage['ui_state'] = 'needs_attention';
                    $demandStage['action_label'] = bakery_t('ux.action.confirm_again');
                    $demandStage['href'] = $links['daily_run'] . '#confirm_demand';
                    $blockers[] = bakery_ops_exception([
                        'type' => 'demand_changed_since',
                        'severity' => 'warning',
                        'stage' => 'confirm_demand',
                        'category' => 'demand',
                        'title' => 'Demand changed since confirmation',
                        'title_key' => 'ops.ex.demand_changed_since.title',
                        'detail' => (int)$confirmState['changed_since']['count']
                            . ' demand-affecting change'
                            . ((int)$confirmState['changed_since']['count'] === 1 ? '' : 's')
                            . ' recorded after confirmation. Review and confirm again.',
                        'detail_key' => ['ops.ex.demand_changed_since.detail_one', 'ops.ex.demand_changed_since.detail_many'],
                        'count' => (int)$confirmState['changed_since']['count'],
                        'href' => bakery_ops_link_daily_orders($date, ['review' => 'differences'], 'daily_run'),
                        'action' => 'Review and confirm again',
                        'action_key' => 'ops.act.review_confirm_again',
                    ]);
                }
            }
        } catch (Throwable $e) {
            error_log('daily_run demand confirmation: ' . $e->getMessage());
            $demandStage['confirmation'] = ['available' => false];
        }
    }

    // --- Stage 2: Commit Production Plan ---
    $planStage = [
        'key' => 'production_plan',
        'step' => 2,
        'label' => bakery_t('daily_run.commit_plan'),
        'ui_state' => 'not_started',
        'summary' => '',
        'metrics' => [],
        'blockers' => [],
        'action_label' => bakery_t('daily_run.act_finish_plan'),
        'href' => $links['production_center'],
    ];

    $productsWithPlan = 0;
    $planShortProducts = 0;
    $missingPlanProducts = 0;

    if ($productCount === 0) {
        $planStage['ui_state'] = 'empty';
        $planStage['summary'] = bakery_t('daily_run.sum.no_production_demand');
    } elseif (!table_exists($db, 'production_plan_items')) {
        $planStage['ui_state'] = 'unavailable';
        $planStage['summary'] = bakery_t('daily_run.sum.plans_not_installed');
    } else {
        try {
            $productIds = array_keys($requiredByProduct);
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $stmt = $db->prepare("
                SELECT product_id, planned_quantity
                FROM production_plan_items
                WHERE delivery_date = ? AND product_id IN ({$placeholders})
            ");
            $stmt->execute(array_merge([$date], $productIds));
            $plans = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $plans[(int)$row['product_id']] = (int)$row['planned_quantity'];
            }

            foreach ($requiredByProduct as $productId => $requiredQty) {
                if (!isset($plans[$productId])) {
                    $missingPlanProducts++;
                } elseif ($plans[$productId] < $requiredQty) {
                    $planShortProducts++;
                } elseif ($plans[$productId] >= $requiredQty) {
                    $productsWithPlan++;
                }
            }

            $planStage['metrics'] = [
                ['label' => bakery_t('daily_run.metric.products_required'), 'value' => $productCount],
                ['label' => bakery_t('daily_run.metric.targets_meet'), 'value' => $productsWithPlan],
                ['label' => bakery_t('daily_run.metric.missing_target'), 'value' => $missingPlanProducts],
                ['label' => bakery_t('daily_run.metric.target_below'), 'value' => $planShortProducts],
            ];

            $coverageBits = [];
            if ($missingPlanProducts > 0) {
                $coverageBits[] = bakery_t('daily_run.sum.without_target', ['count' => $missingPlanProducts]);
            }
            if ($planShortProducts > 0) {
                $coverageBits[] = bakery_t('daily_run.sum.under_planned', ['count' => $planShortProducts]);
            }

            $commitState = function_exists('bakery_production_plan_state')
                ? bakery_production_plan_state($db, $date)
                : ['available' => false, 'commit' => null, 'changed_since' => ['count' => 0, 'latest' => null, 'examples' => []]];
            $planStage['commit'] = $commitState;

            $warnMissingShort = static function () use (
                &$blockers,
                $missingPlanProducts,
                $planShortProducts,
                $weekStart,
                $date
            ): void {
                if ($missingPlanProducts > 0) {
                    $blockers[] = bakery_ops_exception([
                        'type' => 'production_plan_missing',
                        'severity' => 'warning',
                        'stage' => 'production_plan',
                        'category' => 'production',
                        'title' => 'Products without saved production target',
                        'title_key' => 'ops.ex.plan_missing.title',
                        'detail' => $missingPlanProducts . ' demanded product'
                            . ($missingPlanProducts === 1 ? '' : 's')
                            . ' have no production_plan_items row for this date.',
                        'detail_key' => ['ops.ex.plan_missing.detail_one', 'ops.ex.plan_missing.detail_many'],
                        'count' => $missingPlanProducts,
                        'href' => bakery_ops_link_production_center($weekStart, ['attention' => '1', 'date' => $date], 'daily_run'),
                        'action' => 'Finish Production Plan',
                        'action_key' => 'ops.act.finish_production_plan',
                    ]);
                }
                if ($planShortProducts > 0) {
                    $blockers[] = bakery_ops_exception([
                        'type' => 'production_plan_short',
                        'severity' => 'warning',
                        'stage' => 'production_plan',
                        'category' => 'production',
                        'title' => 'Production plan below committed demand',
                        'title_key' => 'ops.ex.plan_short_run.title',
                        'detail' => $planShortProducts . ' saved target'
                            . ($planShortProducts === 1 ? '' : 's')
                            . ' are below dated order quantities.',
                        'detail_key' => ['ops.ex.plan_short_run.detail_one', 'ops.ex.plan_short_run.detail_many'],
                        'count' => $planShortProducts,
                        'href' => bakery_ops_link_production_center($weekStart, ['attention' => '1', 'date' => $date], 'daily_run'),
                        'action' => 'Finish Production Plan',
                        'action_key' => 'ops.act.finish_production_plan',
                    ]);
                }
            };

            if (!empty($commitState['available'])) {
                $commitRow = $commitState['commit'];
                $driftCount = (int)($commitState['changed_since']['count'] ?? 0);
                if ($commitRow === null) {
                    $planStage['ui_state'] = 'needs_attention';
                    $planStage['action_label'] = bakery_t('daily_run.commit_plan');
                    $planStage['href'] = $links['daily_run'] . '#production_plan';
                    $summaryBits = [bakery_t('daily_run.sum.awaiting_commit')];
                    if ($coverageBits !== []) {
                        $summaryBits = array_merge($coverageBits, $summaryBits);
                    }
                    $planStage['summary'] = implode(' · ', $summaryBits);
                    $warnMissingShort();
                    $blockers[] = bakery_ops_exception([
                        'type' => 'production_plan_uncommitted',
                        'severity' => 'critical',
                        'stage' => 'production_plan',
                        'category' => 'production',
                        'title' => 'Production plan not committed',
                        'title_key' => 'ops.ex.plan_uncommitted.title',
                        'detail' => 'Saved targets are a draft. Commit the plan so Daily Production bakes those numbers.',
                        'detail_key' => 'ops.ex.plan_uncommitted.detail',
                        'href' => $links['daily_run'] . '#production_plan',
                        'action' => bakery_t('daily_run.commit_plan'),
                        'action_en' => 'Commit production plan',
                        'inline_action' => [
                            'action' => 'commit_production_plan',
                            'label' => bakery_t('daily_run.commit_plan'),
                            'confirm' => bakery_t('daily_run.commit_plan_prompt'),
                        ],
                    ]);
                } elseif ($driftCount > 0) {
                    $planStage['ui_state'] = 'needs_attention';
                    $planStage['action_label'] = bakery_t('daily_run.commit_plan_again');
                    $planStage['href'] = $links['daily_run'] . '#production_plan';
                    $planStage['summary'] = bakery_daily_run_count_text('daily_run.sum.drift', $driftCount);
                    $blockers[] = bakery_ops_exception([
                        'type' => 'production_plan_drift',
                        'severity' => 'warning',
                        'stage' => 'production_plan',
                        'category' => 'production',
                        'title' => 'Demand changed after production plan commit',
                        'title_key' => 'ops.ex.plan_drift.title',
                        'detail' => $driftCount . ' demand-affecting change'
                            . ($driftCount === 1 ? '' : 's')
                            . ' recorded after commit. The bake sheet still uses the committed plan until you commit again.',
                        'detail_key' => ['ops.ex.plan_drift_run.detail_one', 'ops.ex.plan_drift_run.detail_many'],
                        'count' => $driftCount,
                        'href' => bakery_ops_link_production_center($weekStart, ['attention' => '1', 'date' => $date], 'daily_run'),
                        'action' => 'Review and commit again',
                        'action_key' => 'ops.act.review_commit_again',
                        'inline_action' => [
                            'action' => 'commit_production_plan',
                            'label' => bakery_t('daily_run.commit_plan_again'),
                            'confirm' => bakery_ops_label(
                                'ops.ia.recommit_confirm',
                                'Re-commit the last saved production targets? This updates the baker\'s numbers. Demand stays visible beside them.'
                            ),
                        ],
                    ]);
                } else {
                    $planStage['ui_state'] = 'complete';
                    $planStage['summary'] = bakery_daily_run_count_text('daily_run.sum.products', (int)$commitRow['products_count'])
                        . ' · ' . bakery_daily_run_count_text('daily_run.sum.units_to_baker', (int)$commitRow['units_count']);
                    $planStage['action_label'] = bakery_t('daily_run.act_open_production_center');
                    $planStage['href'] = $links['production_center'];
                }
            } elseif ($missingPlanProducts > 0 || $planShortProducts > 0) {
                $planStage['ui_state'] = 'needs_attention';
                $planStage['summary'] = implode(' · ', $coverageBits);
                $warnMissingShort();
            } elseif ($productsWithPlan === $productCount) {
                $planStage['ui_state'] = 'complete';
                $planStage['summary'] = bakery_daily_run_count_text('daily_run.sum.products', $productCount)
                    . ' · ' . bakery_t('daily_run.sum.targets_cover');
            } else {
                $planStage['ui_state'] = 'in_progress';
                $planStage['summary'] = bakery_t('daily_run.sum.products_covered', ['done' => $productsWithPlan, 'total' => $productCount]);
            }
        } catch (Throwable $e) {
            error_log('daily_run plan: ' . $e->getMessage());
            $planStage['ui_state'] = 'unavailable';
            $planStage['summary'] = bakery_t('daily_run.sum.plan_lookup_failed');
            $sectionErrors['production_plan'] = bakery_dashboard_safe_error_message($e);
        }
    }

    // --- Stage 3: Produce ---
    // Measure against the bake sheet: committed plan when committed, else demand.
    $produceTargets = function_exists('bakery_production_produce_targets_by_product')
        ? bakery_production_produce_targets_by_product($db, $date)
        : [
            'by_product' => $requiredByProduct,
            'product_count' => $productCount,
            'required_units' => $requiredUnits,
            'source' => 'demand',
            'committed' => false,
        ];
    $produceByProduct = $produceTargets['by_product'];
    $produceProductCount = (int)$produceTargets['product_count'];
    $produceAgainstCommit = !empty($produceTargets['committed']);

    $produceStage = [
        'key' => 'produce',
        'step' => 3,
        'label' => bakery_t('ux.stage.produce'),
        'ui_state' => 'not_started',
        'summary' => '',
        'metrics' => [],
        'blockers' => [],
        'action_label' => bakery_t('daily_run.act_open_production'),
        'href' => $links['production'],
        'target_source' => $produceTargets['source'] ?? 'demand',
    ];

    $completeProducts = 0;
    $partialProducts = 0;
    $pendingProducts = 0;
    $unitsMade = 0;
    $unitsPlanned = 0;

    if ($produceProductCount === 0) {
        $produceStage['ui_state'] = 'empty';
        $produceStage['summary'] = bakery_t('daily_run.sum.nothing_to_produce');
    } elseif (!$inventoryReady) {
        $produceStage['ui_state'] = 'unavailable';
        $produceStage['summary'] = bakery_t('daily_run.sum.fg_not_installed');
    } else {
        try {
            $productIds = array_keys($produceByProduct);
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $stmt = $db->prepare("
                SELECT product_id, COALESCE(produced_quantity, 0) AS produced_quantity
                FROM product_inventory_days
                WHERE delivery_date = ? AND product_id IN ({$placeholders})
            ");
            $stmt->execute(array_merge([$date], $productIds));
            $produced = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $produced[(int)$row['product_id']] = (int)$row['produced_quantity'];
            }

            foreach ($produceByProduct as $productId => $plannedQty) {
                $madeQty = $produced[$productId] ?? 0;
                $unitsPlanned += $plannedQty;
                $unitsMade += min($madeQty, $plannedQty);
                if ($madeQty >= $plannedQty) {
                    $completeProducts++;
                } elseif ($madeQty > 0) {
                    $partialProducts++;
                } else {
                    $pendingProducts++;
                }
            }

            $produceStage['metrics'] = [
                ['label' => bakery_t('daily_run.metric.products_complete'), 'value' => $completeProducts . '/' . $produceProductCount],
                ['label' => bakery_t('daily_run.state.in_progress'), 'value' => $partialProducts],
                ['label' => bakery_t('daily_run.state.not_started'), 'value' => $pendingProducts],
                ['label' => bakery_t('daily_run.metric.units_recorded'), 'value' => number_format($unitsMade) . '/' . number_format($unitsPlanned)],
                [
                    'label' => bakery_t('daily_run.metric.measured_against'),
                    'value' => $produceAgainstCommit ? bakery_t('daily_run.metric.committed_bake') : bakery_t('daily_run.metric.demand'),
                ],
            ];

            if ($pendingProducts > 0 || $partialProducts > 0) {
                $inProgress = $partialProducts > 0 || ($completeProducts > 0 && $pendingProducts > 0);
                $produceStage['ui_state'] = $pendingProducts === $produceProductCount ? 'not_started' : ($inProgress ? 'in_progress' : 'needs_attention');
                if ($partialProducts > 0 || ($completeProducts > 0 && $pendingProducts > 0)) {
                    $produceStage['ui_state'] = 'in_progress';
                } else {
                    $produceStage['ui_state'] = 'not_started';
                }
                $produceStage['summary'] = bakery_t('daily_run.sum.products_complete', [
                    'done' => $completeProducts,
                    'total' => $produceProductCount,
                ]);
                if ($produceAgainstCommit) {
                    $produceStage['summary'] .= ' · ' . bakery_t('daily_run.sum.vs_committed');
                }
                if ($pendingProducts > 0) {
                    $produceStage['summary'] .= ' · ' . bakery_t('daily_run.sum.not_started', ['count' => $pendingProducts]);
                }
                if ($partialProducts > 0) {
                    $produceStage['summary'] .= ' · ' . bakery_t('daily_run.sum.in_progress', ['count' => $partialProducts]);
                    $blockers[] = [
                        'severity' => 'warning',
                        'stage' => 'produce',
                        'title' => bakery_t('daily_run.blk.produce_partial_title'),
                        'title_en' => 'Production still in progress',
                        'detail' => bakery_daily_run_count_text('daily_run.blk.produce_partial', $partialProducts),
                        'detail_en' => ($partialProducts === 1 ? '1 product has' : $partialProducts . ' products have')
                            . ' partial produced_quantity for this date.',
                        'count' => $partialProducts,
                        'href' => $links['production'],
                        'action' => bakery_ops_label('ops.act.open_daily_production', 'Open Daily Production'),
                        'action_en' => 'Open Daily Production',
                    ];
                }
                if ($pendingProducts > 0 && $completeProducts > 0) {
                    $blockers[] = [
                        'severity' => 'info',
                        'stage' => 'produce',
                        'title' => bakery_t('daily_run.blk.produce_started_title'),
                        'title_en' => 'Production started while items remain',
                        'detail' => bakery_daily_run_count_text('daily_run.blk.produce_started', $pendingProducts),
                        'detail_en' => 'Later stages may be underway while '
                            . ($pendingProducts === 1 ? '1 product still has' : $pendingProducts . ' products still have')
                            . ' no recorded production.',
                        'count' => $pendingProducts,
                        'href' => $links['production'],
                        'action' => bakery_ops_label('ops.act.open_daily_production', 'Open Daily Production'),
                        'action_en' => 'Open Daily Production',
                    ];
                }
            } else {
                $produceStage['ui_state'] = 'complete';
                $produceStage['summary'] = bakery_daily_run_count_text('daily_run.sum.all_recorded', $produceProductCount)
                    . ' · ' . bakery_daily_run_count_text('daily_run.sum.units', $unitsMade)
                    . ($produceAgainstCommit ? ' · ' . bakery_t('daily_run.sum.vs_committed') : '');
            }
        } catch (Throwable $e) {
            error_log('daily_run produce: ' . $e->getMessage());
            $produceStage['ui_state'] = 'unavailable';
            $produceStage['summary'] = bakery_t('daily_run.sum.produce_unavailable');
            $sectionErrors['produce'] = bakery_dashboard_safe_error_message($e);
        }
    }

    // --- Stage 4: Pack ---
    $packStage = [
        'key' => 'pack',
        'step' => 4,
        'label' => bakery_t('ux.stage.pack'),
        'ui_state' => 'not_started',
        'summary' => '',
        'metrics' => [],
        'blockers' => [],
        'action_label' => bakery_t('daily_run.act_open_pack'),
        'href' => $links['pack'],
    ];

    $packLines = 0;
    $packUnits = 0;
    $stockShortProducts = 0;

    try {
        if (table_exists($db, 'daily_order_items') && table_exists($db, 'daily_orders')) {
            $goodsSql = bakery_order_goods_only_sql($db, 'doi');
            $stmt = $db->prepare("
                SELECT COUNT(*) AS lines_cnt, COALESCE(SUM(doi.quantity), 0) AS units_cnt
                FROM daily_order_items doi
                JOIN daily_orders do ON do.id = doi.daily_order_id
                WHERE do.order_date = ? AND doi.quantity > 0{$goodsSql}
            ");
            $stmt->execute([$date]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $packLines = (int)($row['lines_cnt'] ?? 0);
            $packUnits = (int)($row['units_cnt'] ?? 0);
        }

        if ($packLines === 0 && $productCount > 0 && !$required['has_daily']) {
            // Standing-only forecast — approximate line count from product totals.
            $packLines = $productCount;
            $packUnits = $requiredUnits;
        }

        if ($inventoryReady && $productCount > 0) {
            $productIds = array_keys($requiredByProduct);
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $stmt = $db->prepare("
                SELECT product_id,
                       COALESCE(available_quantity, 0) AS available_quantity,
                       COALESCE(loaded_quantity, 0) AS loaded_quantity
                FROM product_inventory_days
                WHERE delivery_date = ? AND product_id IN ({$placeholders})
            ");
            $stmt->execute(array_merge([$date], $productIds));
            $invRows = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $invRows[(int)$row['product_id']] = $row;
            }
            $coverage = bakery_inventory_finished_goods_coverage($db, $date, $productIds, $invRows);
            foreach ($requiredByProduct as $productId => $requiredQty) {
                $covered = $coverage[(int)$productId] ?? 0;
                if ((int)$requiredQty > $covered) {
                    $stockShortProducts++;
                }
            }
        }

        $packStage['metrics'] = [
            ['label' => bakery_t('daily_run.metric.pack_lines'), 'value' => $packLines],
            ['label' => bakery_t('daily_run.metric.units_to_pack'), 'value' => number_format($packUnits)],
            ['label' => bakery_t('daily_run.metric.stock_shortfall'), 'value' => $stockShortProducts],
        ];

        if ($packLines === 0 && $packUnits === 0) {
            $packStage['ui_state'] = 'empty';
            $packStage['summary'] = bakery_t('daily_run.sum.nothing_to_pack');
        } elseif ($stockShortProducts > 0) {
            $packStage['ui_state'] = 'needs_attention';
            $packStage['summary'] = bakery_daily_run_count_text('daily_run.sum.lines', $packLines)
                . ' · ' . bakery_daily_run_count_text('daily_run.sum.fg_short', $stockShortProducts);
            $blockers[] = bakery_ops_exception([
                'type' => 'production_fg_shortfall',
                'severity' => 'critical',
                'stage' => 'pack',
                'category' => 'production',
                'title' => 'Insufficient finished goods to pack',
                'title_key' => 'ops.ex.fg_short_pack.title',
                'detail' => $stockShortProducts . ' product'
                    . ($stockShortProducts === 1 ? '' : 's')
                    . ' have less on-hand or already-delivered stock than committed demand.',
                'detail_key' => ['ops.ex.fg_shortfall.detail_one', 'ops.ex.fg_shortfall.detail_many'],
                'count' => $stockShortProducts,
                'href' => bakery_ops_link_inventory($date, ['attention' => 'shortfall'], 'daily_run'),
                'action' => 'Open Finished Goods',
                'action_key' => 'ops.act.open_finished_goods',
            ]);
        } elseif ($completeProducts < $productCount && $productCount > 0) {
            $packStage['ui_state'] = 'in_progress';
            $packStage['summary'] = bakery_daily_run_count_text('daily_run.sum.units_to_pack', $packUnits)
                . ' · ' . bakery_t('daily_run.sum.production_incomplete');
        } else {
            $packStage['ui_state'] = 'complete';
            $packStage['summary'] = bakery_daily_run_count_text('daily_run.sum.lines', $packLines)
                . ' · ' . bakery_daily_run_count_text('daily_run.sum.units_ready', $packUnits);
        }
    } catch (Throwable $e) {
        error_log('daily_run pack: ' . $e->getMessage());
        $packStage['ui_state'] = 'unavailable';
        $packStage['summary'] = bakery_t('daily_run.sum.pack_unavailable');
        $sectionErrors['pack'] = bakery_dashboard_safe_error_message($e);
    }

    // Reuse dashboard command center for delivery/load/invoice metrics and shared blockers.
    // The result carries it as 'command_center', so pages never build it a second time.
    $commandCenter = bakery_daily_run_fresh_command_center($db, $date);
    $ccStages = [];
    foreach ($commandCenter['stages'] as $s) {
        $ccStages[$s['key']] = $s;
    }
    $ccBlockers = bakery_ops_exceptions_to_blockers(
        bakery_ops_enrich_exceptions($commandCenter['exceptions'], $date, 'daily_run')
    );
    // CC covers dispatch/deliver/invoice/load/delivery/service — merge after stage-specific blockers.
    // --- Stage 5: Assign / Load / Dispatch ---
    $dispatchStage = [
        'key' => 'dispatch',
        'step' => 5,
        'label' => bakery_t('ux.stage.assign_load'),
        'ui_state' => 'not_started',
        'summary' => '',
        'metrics' => [],
        'blockers' => [],
        'action_label' => bakery_t('daily_run.act_open_assignment'),
        'href' => $links['driver_assignment'],
    ];

    $unassignedValue = bakery_daily_run_cc_value($ccStages, 'delivery', 'unassigned');
    $unassigned = $unassignedValue ?? 0;
    $driversWithWorkValue = bakery_daily_run_cc_value($ccStages, 'load', 'drivers_with_work');
    $driversWithWork = $driversWithWorkValue ?? 0;
    $incompleteLoadsValue = bakery_daily_run_cc_value($ccStages, 'load', 'incomplete_loads');
    $incompleteLoads = $incompleteLoadsValue ?? 0;
    $inTransitValue = bakery_daily_run_cc_value($ccStages, 'delivery', 'in_transit');
    $inTransit = $inTransitValue ?? 0;
    $dailyOrderCountValue = bakery_daily_run_cc_value($ccStages, 'demand', 'daily_orders');
    $dailyOrderCount = $dailyOrderCountValue ?? 0;

    $dispatchStage['metrics'] = [
        ['label' => bakery_t('daily_run.metric.unassigned_orders'), 'value' => $unassignedValue ?? '-'],
        ['label' => bakery_t('daily_run.metric.drivers_with_work'), 'value' => $driversWithWorkValue ?? '-'],
        ['label' => bakery_t('daily_run.metric.incomplete_loads'), 'value' => $incompleteLoadsValue ?? '-'],
        ['label' => bakery_t('daily_run.metric.in_transit'), 'value' => $inTransitValue ?? '-'],
    ];

    if (($ccStages['delivery']['state'] ?? '') === 'unknown' || ($ccStages['load']['state'] ?? '') === 'unknown') {
        $dispatchStage['ui_state'] = 'unavailable';
        $dispatchStage['summary'] = bakery_t('daily_run.sum.dispatch_unavailable');
    } elseif ($dailyOrderCount === 0) {
        $dispatchStage['ui_state'] = 'empty';
        $dispatchStage['summary'] = bakery_t('daily_run.sum.no_orders_to_assign');
    } elseif ($unassigned > 0 || $incompleteLoads > 0) {
        $dispatchStage['ui_state'] = 'needs_attention';
        $parts = [];
        if ($unassigned > 0) {
            $parts[] = bakery_t('daily_run.sum.unassigned', ['count' => $unassigned]);
        }
        if ($incompleteLoads > 0) {
            $parts[] = bakery_daily_run_count_text('daily_run.sum.loads_incomplete', (int)$incompleteLoads);
        }
        $dispatchStage['summary'] = implode(' · ', $parts);
        if ($unassigned > 0) {
            $dispatchStage['action_label'] = bakery_t('daily_run.act_open_assignment');
            $dispatchStage['href'] = $links['driver_assignment'];
        } else {
            $loadParams = ['attention' => 'incomplete'];
            $focusDriverId = (int)($ccStages['load']['focus_driver_id'] ?? 0);
            if ($focusDriverId > 0) {
                $loadParams['driver_id'] = $focusDriverId;
            }
            $dispatchStage['action_label'] = bakery_t('daily_run.act_open_pickup');
            $dispatchStage['href'] = bakery_ops_link_driver_load($date, $loadParams, 'daily_run');
        }
    } elseif ($inTransit > 0) {
        $dispatchStage['ui_state'] = 'in_progress';
        $dispatchStage['summary'] = bakery_daily_run_count_text('daily_run.sum.drivers', (int)$driversWithWork)
            . ' · ' . bakery_t('daily_run.sum.in_transit', ['count' => $inTransit]);
        $dispatchStage['action_label'] = bakery_t('daily_run.act_open_pickup');
        $dispatchStage['href'] = $links['driver_load'];
    } elseif ($driversWithWork > 0 && $incompleteLoads === 0 && $unassigned === 0) {
        $dispatchStage['ui_state'] = 'complete';
        $dispatchStage['summary'] = bakery_daily_run_count_text('daily_run.sum.drivers_loaded', (int)$driversWithWork);
    } else {
        $dispatchStage['ui_state'] = 'not_started';
        $dispatchStage['summary'] = bakery_t('daily_run.sum.assign_not_started');
    }

    $routeLosses = [];
    try {
        $routeLosses = bakery_dated_route_morning_losses($db, $date);
    } catch (Throwable $e) {
        error_log('daily_run route losses: ' . $e->getMessage());
        $routeLosses = [];
    }
    if ($routeLosses !== [] && $dispatchStage['ui_state'] !== 'unavailable') {
        $dispatchStage['ui_state'] = 'needs_attention';
        $lossesByDriver = [];
        foreach ($routeLosses as $loss) {
            $lossDriverId = (int)$loss['driver_id'];
            if (!isset($lossesByDriver[$lossDriverId])) {
                $driverName = trim((string)$loss['driver_name']);
                $lossesByDriver[$lossDriverId] = [
                    'name' => $driverName !== '' ? $driverName : ('#' . $lossDriverId),
                    'stores' => [],
                ];
            }
            $lossesByDriver[$lossDriverId]['stores'][] = (string)$loss['customer_name'];
        }
        $lossParts = [];
        foreach ($lossesByDriver as $lossGroup) {
            $lossParts[] = bakery_t('daily_run.route_lost_driver', [
                'driver' => $lossGroup['name'],
                'count' => count($lossGroup['stores']),
                'stores' => implode(', ', $lossGroup['stores']),
            ]);
        }
        $blockers[] = bakery_ops_exception([
            'type' => 'route_lost_after_morning',
            'severity' => 'critical',
            'stage' => 'dispatch',
            'category' => 'delivery',
            'title' => bakery_t('daily_run.route_lost_title', ['count' => count($routeLosses)]),
            'detail' => implode(' ', $lossParts),
            'count' => count($routeLosses),
            'href' => $links['driver_assignment'],
            'action' => bakery_t('daily_run.route_lost_action'),
        ]);
    }

    // --- Stage 6: Deliver & Reconcile ---
    $deliverStage = [
        'key' => 'deliver',
        'step' => 6,
        'label' => bakery_t('ux.stage.deliver'),
        'ui_state' => 'not_started',
        'summary' => '',
        'metrics' => [],
        'blockers' => [],
        'action_label' => bakery_t('daily_run.act_open_route'),
        'href' => $links['driver_route'],
    ];

    $pendingValue = bakery_daily_run_cc_value($ccStages, 'delivery', 'pending');
    $pending = $pendingValue ?? 0;
    $deliveredStopsValue = bakery_daily_run_cc_value($ccStages, 'delivery', 'delivered');
    $deliveredStops = $deliveredStopsValue ?? 0;
    $failedValue = bakery_daily_run_cc_value($ccStages, 'delivery', 'failed');
    $failed = $failedValue ?? 0;
    $qtyVarianceValue = bakery_daily_run_cc_value($ccStages, 'delivery', 'qty_variance');
    $qtyVariance = $qtyVarianceValue ?? 0;
    $unconfirmedValue = bakery_daily_run_cc_value($ccStages, 'invoice', 'unconfirmed');
    $unconfirmed = $unconfirmedValue ?? 0;

    $routesOpen = 0;
    $routesClosed = 0;
    $closeoutReady = function_exists('bakery_inventory_closeout_ready')
        && bakery_inventory_closeout_ready($db);
    if ($closeoutReady && function_exists('bakery_inventory_closeout_stats')) {
        try {
            $closeoutStats = bakery_inventory_closeout_stats($db, $date);
            $routesOpen = (int)($closeoutStats['unreconciled'] ?? 0);
            $routesClosed = (int)($closeoutStats['reconciled'] ?? 0);
        } catch (Throwable $e) {
            error_log('daily_run route closeout: ' . $e->getMessage());
            $sectionErrors['route_closeout'] = bakery_dashboard_safe_error_message($e);
        }
    }

    $deliverStage['metrics'] = [
        ['label' => bakery_t('daily_run.metric.pending_stops'), 'value' => $pendingValue ?? '-'],
        ['label' => bakery_t('daily_run.metric.in_transit'), 'value' => $inTransitValue ?? '-'],
        ['label' => bakery_t('daily_run.metric.delivered'), 'value' => $deliveredStopsValue ?? '-'],
        ['label' => bakery_t('daily_run.metric.failed'), 'value' => $failedValue ?? '-'],
        ['label' => bakery_t('daily_run.metric.routes_open'), 'value' => $closeoutReady ? $routesOpen : '-'],
        ['label' => bakery_t('daily_run.metric.routes_closed'), 'value' => $closeoutReady ? $routesClosed : '-'],
    ];

    if (($ccStages['delivery']['state'] ?? '') === 'unknown') {
        $deliverStage['ui_state'] = 'unavailable';
        $deliverStage['summary'] = bakery_t('daily_run.sum.delivery_unavailable');
    } elseif ($dailyOrderCount === 0 && $deliveredStops === 0) {
        $deliverStage['ui_state'] = 'empty';
        $deliverStage['summary'] = bakery_t('daily_run.sum.no_deliveries');
    } elseif ($failed > 0 || $unassigned > 0) {
        $deliverStage['ui_state'] = 'needs_attention';
        $deliverStage['summary'] = $ccStages['delivery']['summary'] ?? bakery_t('daily_run.sum.delivery_exceptions');
    } elseif ($pending > 0 || $inTransit > 0) {
        $deliverStage['ui_state'] = 'in_progress';
        $deliverStage['summary'] = bakery_t('daily_run.sum.open_delivered', [
            'open' => $pending + $inTransit,
            'delivered' => $deliveredStops,
        ]);
    } elseif ($closeoutReady && $routesOpen > 0) {
        $deliverStage['ui_state'] = 'needs_attention';
        $deliverStage['summary'] = bakery_daily_run_count_text('daily_run.sum.routes_need_closeout', $routesOpen);
        $deliverStage['action_label'] = bakery_t('daily_run.act_open_closeout');
        $deliverStage['href'] = bakery_ops_link_route_closeout($date, ['attention' => 'open'], 'daily_run');
        $blockers[] = bakery_ops_exception([
            'type' => 'route_unreconciled',
            'severity' => 'critical',
            'category' => 'delivery',
            'stage' => 'deliver',
            'title' => 'Routes not closed out',
            'title_key' => 'ops.ex.route_unreconciled.title',
            'detail' => $routesOpen . ' driver route'
                . ($routesOpen === 1 ? '' : 's')
                . ' still need loaded vs delivered vs returned vs waste reconciliation.',
            'detail_key' => ['ops.ex.route_unreconciled.detail_one', 'ops.ex.route_unreconciled.detail_many'],
            'count' => $routesOpen,
            'href' => bakery_ops_link_route_closeout($date, ['attention' => 'open'], 'daily_run'),
            'action' => 'Open Route Closeout',
            'action_key' => 'ops.act.open_route_closeout',
        ]);
    } elseif ($qtyVariance > 0 || $unconfirmed > 0) {
        $deliverStage['ui_state'] = 'needs_attention';
        $parts = [];
        if ($qtyVariance > 0) {
            $parts[] = bakery_t('daily_run.sum.qty_variance', ['count' => $qtyVariance]);
        }
        if ($unconfirmed > 0) {
            $parts[] = bakery_t('daily_run.sum.unconfirmed', ['count' => $unconfirmed]);
        }
        $deliverStage['summary'] = implode(' · ', $parts);
        $deliverStage['action_label'] = bakery_t('daily_run.act_review_billing');
        $deliverStage['href'] = $links['invoice'];
    } elseif ($deliveredStops > 0 && $pending === 0 && $inTransit === 0
        && (!$closeoutReady || $routesOpen === 0)) {
        $deliverStage['ui_state'] = 'complete';
        $deliverStage['summary'] = $closeoutReady && $routesClosed > 0
            ? bakery_daily_run_count_text('daily_run.sum.stops_delivered', (int)$deliveredStops)
                . ' · ' . bakery_daily_run_count_text('daily_run.sum.routes_closed', $routesClosed)
            : bakery_daily_run_count_text('daily_run.sum.stops_reconciled', (int)$deliveredStops);
    } else {
        $deliverStage['ui_state'] = 'not_started';
        $deliverStage['summary'] = bakery_t('daily_run.sum.delivery_not_started');
    }

    // --- Stage 7: Invoice ---
    $invoiceStage = [
        'key' => 'invoice',
        'step' => 7,
        'label' => bakery_t('ux.stage.invoice'),
        'ui_state' => 'not_started',
        'summary' => '',
        'metrics' => [],
        'blockers' => [],
        'action_label' => function_exists('bakery_t') ? bakery_t('orders.open_billing_center') : 'Open Billing Center',
        'href' => $links['invoice'],
    ];

    $uninvoicedValue = bakery_daily_run_cc_value($ccStages, 'invoice', 'uninvoiced');
    $uninvoiced = $uninvoicedValue ?? 0;
    $invoicedValue = bakery_daily_run_cc_value($ccStages, 'invoice', 'invoiced');
    $invoiced = $invoicedValue ?? 0;
    $deliveredOrdersValue = bakery_daily_run_cc_value($ccStages, 'invoice', 'delivered_orders');
    $deliveredOrders = $deliveredOrdersValue ?? 0;
    $sentInvoices = 0;
    if (function_exists('column_exists') && column_exists($db, 'daily_orders', 'invoice_sent_at')) {
        try {
            $sentStmt = $db->prepare('SELECT COUNT(*) FROM daily_orders WHERE order_date = ? AND invoice_sent_at IS NOT NULL');
            $sentStmt->execute([$date]);
            $sentInvoices = (int)$sentStmt->fetchColumn();
        } catch (Throwable $e) {
            $sentInvoices = 0;
        }
    }

    $invoiceStage['metrics'] = [
        ['label' => bakery_t('daily_run.metric.delivered_orders'), 'value' => $deliveredOrdersValue ?? '-'],
        ['label' => bakery_t('daily_run.metric.uninvoiced'), 'value' => $uninvoicedValue ?? '-'],
        ['label' => bakery_t('daily_run.metric.invoiced'), 'value' => $invoicedValue ?? '-'],
        ['label' => bakery_t('daily_run.metric.unconfirmed'), 'value' => $unconfirmedValue ?? '-'],
        ['label' => function_exists('bakery_t') ? bakery_t('daily_run.invoice_sent') : 'Sent', 'value' => $sentInvoices],
    ];

    if (($ccStages['invoice']['state'] ?? '') === 'unknown') {
        $invoiceStage['ui_state'] = 'unavailable';
        $invoiceStage['summary'] = bakery_t('daily_run.sum.invoice_unavailable');
    } elseif ($deliveredOrders === 0 && $invoiced === 0) {
        $invoiceStage['ui_state'] = 'empty';
        $invoiceStage['summary'] = bakery_t('ux.cc.nothing_to_invoice');
    } elseif ($uninvoiced > 0 || $unconfirmed > 0) {
        $invoiceStage['ui_state'] = 'needs_attention';
        $invoiceStage['summary'] = $ccStages['invoice']['summary'] ?? bakery_t('daily_run.sum.uninvoiced', ['count' => $uninvoiced]);
    } elseif ($invoiced > 0) {
        $invoiceStage['ui_state'] = 'complete';
        $invoiceStage['summary'] = bakery_daily_run_count_text('daily_run.sum.invoiced', (int)$invoiced);
    } else {
        $invoiceStage['ui_state'] = 'not_started';
        $invoiceStage['summary'] = bakery_t('daily_run.sum.invoice_not_started');
    }

    // --- Stage 8: Close the Day ---
    $stages = [$demandStage, $planStage, $produceStage, $packStage, $dispatchStage, $deliverStage, $invoiceStage];

    $progressComplete = 0;
    $progressTotal = count($stages);
    foreach ($stages as $stage) {
        if (bakery_daily_run_counts_toward_progress($stage['ui_state'])) {
            $progressComplete++;
        }
    }

    // Merge stage-specific blockers with shared command-center blockers.
    $blockers = bakery_ops_merge_blockers($blockers, $ccBlockers);

    // Deduplicate blockers (legacy key fallback).
    $uniqueBlockers = $blockers;

    $criticalBlockers = array_filter($uniqueBlockers, static function ($b) {
        return ($b['severity'] ?? '') === 'critical';
    });
    $warningBlockers = array_filter($uniqueBlockers, static function ($b) {
        return ($b['severity'] ?? '') === 'warning';
    });

    $operationalComplete = $progressComplete === $progressTotal
        && count($criticalBlockers) === 0
        && count($warningBlockers) === 0;

    $closeoutRow = bakery_daily_run_get_closeout($db, $date) ?? [];
    $isClosed = bakery_daily_run_is_closed($closeoutRow);
    $staleCloseout = $isClosed && !$operationalComplete;

    $closeBlockers = [];
    if (!$operationalComplete) {
        foreach ($uniqueBlockers as $b) {
            if (($b['severity'] ?? '') === 'critical' || ($b['severity'] ?? '') === 'warning') {
                $closeBlockers[] = $b;
            }
        }
        foreach ($stages as $stage) {
            if (!in_array($stage['ui_state'], ['complete', 'empty'], true)) {
                $closeBlockers[] = [
                    'severity' => 'info',
                    'stage' => 'closeout',
                    'title' => bakery_t('daily_run.blk.stage_incomplete', ['stage' => $stage['label']]),
                    'detail' => $stage['summary'] !== '' ? $stage['summary'] : bakery_t('daily_run.blk.stage_needs_work'),
                    'href' => $stage['href'],
                    'action' => $stage['action_label'],
                ];
            }
        }
    }

    $closeStage = [
        'key' => 'closeout',
        'step' => 8,
        'label' => bakery_t('ux.stage.close_day'),
        'ui_state' => $isClosed ? ($staleCloseout ? 'needs_attention' : 'complete') : ($operationalComplete ? 'ready' : 'needs_attention'),
        'summary' => $isClosed
            ? ($staleCloseout ? bakery_t('daily_run.sum.closed_stale') : bakery_t('daily_run.sum.closeout_recorded'))
            : ($operationalComplete ? bakery_t('daily_run.sum.ready_to_close') : bakery_t('daily_run.sum.not_ready_to_close')),
        'metrics' => [
            [
                'label' => bakery_t('daily_run.metric.stages_complete'),
                'value' => bakery_t('daily_run.metric.stages_value', ['done' => $progressComplete, 'total' => $progressTotal]),
            ],
            ['label' => bakery_t('daily_run.metric.critical_blockers'), 'value' => count($criticalBlockers)],
            ['label' => bakery_t('daily_run.metric.warnings'), 'value' => count($warningBlockers)],
        ],
        'blockers' => $closeBlockers,
        'action_label' => $isClosed ? bakery_t('daily_run.act_review_closeout') : bakery_t('daily_run.act_close_day'),
        'href' => $links['daily_run'] . '#closeout',
        'operational_complete' => $operationalComplete,
        'is_closed' => $isClosed,
        'stale_closeout' => $staleCloseout,
        'closeout' => $closeoutRow,
    ];

    $stages[] = $closeStage;

    // Next action: first non-complete stage in sequence, unless a later in_progress stage exists.
    $nextAction = null;
    $laterInProgress = null;
    foreach ($stages as $idx => $stage) {
        if ($stage['key'] === 'closeout') {
            continue;
        }
        if ($stage['ui_state'] === 'in_progress' && $laterInProgress === null && $idx > 0) {
            $laterInProgress = $stage;
        }
        if ($nextAction === null && !in_array($stage['ui_state'], ['complete', 'empty'], true)) {
            $nextAction = $stage;
        }
    }
    if ($nextAction === null && !$isClosed && $operationalComplete) {
        $nextAction = $closeStage;
    }

    $unroutedStandingOrders = [];
    try {
        $unroutedStandingOrders = bakery_daily_run_unrouted_standing_orders($db, $date);
    } catch (Throwable $e) {
        error_log('daily_run unrouted standing: ' . $e->getMessage());
    }

    $run = [
        'date' => $date,
        'weekday' => $weekday,
        'week_start' => $weekStart,
        'stages' => $stages,
        'blockers' => $uniqueBlockers,
        'close_blockers' => $closeBlockers,
        'section_errors' => array_merge($sectionErrors, $commandCenter['section_errors'] ?? []),
        'progress' => [
            'complete' => $progressComplete,
            'total' => $progressTotal,
            'label' => bakery_t('daily_run.progress_label', ['done' => $progressComplete, 'total' => $progressTotal]),
        ],
        'next_action' => $nextAction,
        'later_in_progress' => $laterInProgress,
        'operational_complete' => $operationalComplete,
        'closeout_ready' => bakery_daily_run_closeout_ready($db),
        'closeout' => $closeoutRow,
        'is_closed' => $isClosed,
        'stale_closeout' => $staleCloseout,
        'links' => $links,
        'demand_review' => $demandReview,
        'routed_zero' => is_array($demandReview)
            ? bakery_demand_review_routed_zero_stops($demandReview['customers'] ?? [])
            : ['count' => 0, 'names' => []],
        'inventory_ready' => $inventoryReady,
        'unrouted_standing_orders' => $unroutedStandingOrders,
        'route_losses' => $routeLosses,
        'demand_scheduler' => $commandCenter['demand_scheduler'] ?? null,
        'command_center' => $commandCenter,
    ];
    if (!$fresh) {
        $memo =& bakery_daily_run_memo_state();
        if ($memo['enabled']) {
            $memo['runs'][$memoKey] = $run;
        }
    }
    return $run;
}
