<?php
/**
 * Manager Daily Command Center — exception-oriented ops snapshot for index.php.
 *
 * Distinguishes true zero / no applicable records / query unavailable.
 * Does not invent schema fields; derives exceptions from existing tables only.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/operational_exceptions.php';
require_once __DIR__ . '/production_plan.php';
require_once __DIR__ . '/sfb_origin.php';
require_once __DIR__ . '/cron_run.php';

/**
 * Strip credentials / SQL internals from exception messages shown to managers.
 */
function bakery_dashboard_safe_error_message(Throwable $e): string
{
    $message = trim($e->getMessage());
    if ($message === '') {
        return 'A data lookup failed. Try refreshing, or contact an administrator if this continues.';
    }

    $lower = strtolower($message);
    $sensitive = ['password', 'passwd', 'credential', 'mysql', 'mariadb', 'pdo', 'sqlstate', 'access denied', 'dsn', 'host=', 'dbname'];
    foreach ($sensitive as $needle) {
        if (strpos($lower, $needle) !== false) {
            return 'A data lookup failed. Try refreshing, or contact an administrator if this continues.';
        }
    }

    // Keep messages short and non-technical.
    $message = preg_replace('/\s+/', ' ', $message);
    if (strlen($message) > 160) {
        $message = substr($message, 0, 157) . '...';
    }
    return $message;
}

/**
 * Cached column existence check (no schema changes).
 */
function bakery_dashboard_column_exists(PDO $db, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    if (!table_exists($db, $table)) {
        return $cache[$key] = false;
    }
    try {
        $safe = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $column);
        $stmt = $db->query('SHOW COLUMNS FROM `' . str_replace('`', '``', $table) . '` LIKE ' . $db->quote($safe));
        $cache[$key] = (bool)$stmt->fetch();
    } catch (Throwable $e) {
        error_log('dashboard column check: ' . $e->getMessage());
        $cache[$key] = false;
    }
    return $cache[$key];
}

/**
 * Metric cell: state is ready|empty|unavailable.
 * - ready: value is known (including true zero)
 * - empty: no applicable records for this stage (value typically 0)
 * - unavailable: query/feature failed or not installed
 */
function bakery_dashboard_metric($value, string $state = 'ready', ?string $note = null): array
{
    return [
        'value' => $value === null ? null : (int)$value,
        'state' => $state,
        'note' => $note,
    ];
}

function bakery_dashboard_week_start_monday(string $date): string
{
    if (function_exists('bakery_week_start_monday')) {
        return bakery_week_start_monday($date);
    }
    $ts = strtotime($date);
    $dow = (int)date('N', $ts);
    return date('Y-m-d', strtotime('-' . ($dow - 1) . ' days', $ts));
}

/**
 * Build the full manager command-center payload for one operating date.
 *
 * @return array{
 *   date: string,
 *   weekday: int,
 *   stages: array,
 *   exceptions: array,
 *   section_errors: array<string, string>,
 *   has_blocking_error: bool
 * }
 */
function bakery_dashboard_command_center(PDO $db, string $date): array
{
    $weekday = bakery_standing_day_from_date($date);
    $weekStart = bakery_dashboard_week_start_monday($date);
    $base = defined('BASE_URL') ? BASE_URL : '';

    $sectionErrors = [];
    $exceptions = [];

    $schedulerStatus = function_exists('bakery_demand_scheduler_board_status')
        ? bakery_demand_scheduler_board_status($db)
        : null;
    if (is_array($schedulerStatus) && !empty($schedulerStatus['warn'])) {
        $exceptions[] = bakery_ops_exception([
            'type' => 'cron_overnight_stale',
            'severity' => 'warning',
            'category' => 'demand',
            'title' => bakery_t('dashboard.cron_overnight_stale'),
            'detail' => bakery_t('dashboard.cron_overnight_stale_detail', [
                'date' => (string)($schedulerStatus['tomorrow'] ?? ''),
            ]),
            'href' => (defined('BASE_URL') ? BASE_URL : '') . 'health_deploy.php',
            'action' => bakery_t('dashboard.cron_overnight_action'),
            'work_key' => 'cron-overnight-stale-' . $date,
        ]);
    }

    $links = [
        'daily_orders' => bakery_ops_link_daily_orders($date),
        'standing' => $base . 'standing_orders_manager.php',
        'production' => bakery_ops_link_production($date),
        'production_center' => bakery_ops_link_production_center($weekStart, ['date' => $date]),
        'pack' => bakery_ops_link_pack_list($date),
        'inventory' => bakery_ops_link_inventory($date),
        'driver_load' => bakery_ops_link_driver_load($date),
        'driver_assignment' => bakery_ops_link_driver_assignment($date),
        'driver_list' => bakery_ops_link_driver_list($date),
        'daily_route' => $base . 'driver_assignment.php?date=' . rawurlencode($date),
        'invoice' => bakery_ops_link_billing($date),
        'invoice_delivered' => bakery_ops_link_billing($date, ['status' => 'delivered']),
        'product_distribution' => $base . 'product_distribution.php?production_date=' . rawurlencode($date),
        'service_issues' => bakery_ops_link_service_issues(['status' => 'open']),
        'ingredient_planner' => bakery_ops_link_ingredient_planner($date),
    ];

    // --- Demand ---
    $demand = [
        'key' => 'demand',
        'label' => bakery_t('ux.stage.demand'),
        'state' => 'unknown',
        'summary' => bakery_t('common.unavailable'),
        'href' => $links['daily_orders'],
        'metrics' => [
            'daily_orders' => bakery_dashboard_metric(null, 'unavailable'),
            'customers' => bakery_dashboard_metric(null, 'unavailable'),
            'standing_customers' => bakery_dashboard_metric(null, 'unavailable'),
            'missing_daily' => bakery_dashboard_metric(null, 'unavailable'),
        ],
    ];

    $dailyOrderCount = null;
    $customersWithOrders = null;
    $standingCustomers = null;
    $missingDailyCustomers = null;
    $standingLines = null;

    try {
        if (!table_exists($db, 'daily_orders')) {
            $sectionErrors['demand'] = 'Daily orders are not available in this database.';
            $demand['summary'] = bakery_t('ux.cc.not_installed');
        } else {
            $stmt = $db->prepare('SELECT COUNT(*) FROM daily_orders WHERE order_date = ?');
            $stmt->execute([$date]);
            $dailyOrderCount = (int)$stmt->fetchColumn();

            $stmt = $db->prepare('SELECT COUNT(DISTINCT customer_id) FROM daily_orders WHERE order_date = ?');
            $stmt->execute([$date]);
            $customersWithOrders = (int)$stmt->fetchColumn();

            $demand['metrics']['daily_orders'] = bakery_dashboard_metric($dailyOrderCount, 'ready');
            $demand['metrics']['customers'] = bakery_dashboard_metric($customersWithOrders, 'ready');

            if (table_exists($db, 'standing_orders')) {
                $dayClause = bakery_standing_day_in_clause($weekday);
                $pauseJoin = '';
                $pauseParams = [];
                if (table_exists($db, 'standing_order_pauses')) {
                    $pauseJoin = 'AND NOT EXISTS (
                        SELECT 1 FROM standing_order_pauses p
                        WHERE p.customer_id = so.customer_id AND p.week_start = ?
                    )';
                    $pauseParams = [$weekStart];
                }

                $stmt = $db->prepare("
                    SELECT COUNT(DISTINCT so.customer_id)
                    FROM standing_orders so
                    JOIN customers c ON c.id = so.customer_id AND c.is_active = 1
                    " . bakery_sfb_ops_origin_clause('c', $db) . "
                    WHERE so.quantity > 0 AND so.day_of_week {$dayClause['sql']}
                    {$pauseJoin}
                ");
                $stmt->execute(array_merge($dayClause['values'], $pauseParams));
                $standingCustomers = (int)$stmt->fetchColumn();

                $stmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM standing_orders so
                    JOIN customers c ON c.id = so.customer_id AND c.is_active = 1
                    " . bakery_sfb_ops_origin_clause('c', $db) . "
                    WHERE so.quantity > 0 AND so.day_of_week {$dayClause['sql']}
                    {$pauseJoin}
                ");
                $stmt->execute(array_merge($dayClause['values'], $pauseParams));
                $standingLines = (int)$stmt->fetchColumn();

                $stmt = $db->prepare("
                    SELECT COUNT(DISTINCT so.customer_id)
                    FROM standing_orders so
                    JOIN customers c ON c.id = so.customer_id AND c.is_active = 1
                    " . bakery_sfb_ops_origin_clause('c', $db) . "
                    WHERE so.quantity > 0
                      AND so.day_of_week {$dayClause['sql']}
                      {$pauseJoin}
                      AND NOT EXISTS (
                          SELECT 1 FROM daily_orders do
                          WHERE do.customer_id = so.customer_id AND do.order_date = ?
                      )
                ");
                $stmt->execute(array_merge($dayClause['values'], $pauseParams, [$date]));
                $missingDailyCustomers = (int)$stmt->fetchColumn();

                // The count above honors week pauses only. Daily Run, the
                // Tomorrow card, and Daily Orders count missing dated orders
                // through the demand review, which also honors date-range
                // pauses and skip dates. Use that number so this screen, the
                // alert bell, and the manager phone agree with Daily Run. The
                // SQL count stays as the fallback if the review cannot load.
                try {
                    if (!function_exists('bakery_demand_review_build')) {
                        require_once __DIR__ . '/demand_review.php';
                    }
                    $missingReview = bakery_demand_review_build($db, $date, []);
                    if (isset($missingReview['summary']['missing_daily'])) {
                        $missingDailyCustomers = (int)$missingReview['summary']['missing_daily'];
                    }
                } catch (Throwable $missingEx) {
                    error_log('dashboard missing daily via demand review: ' . $missingEx->getMessage());
                }

                $demand['metrics']['standing_customers'] = bakery_dashboard_metric($standingCustomers, 'ready');
                $demand['metrics']['missing_daily'] = bakery_dashboard_metric($missingDailyCustomers, 'ready');
            } else {
                $demand['metrics']['standing_customers'] = bakery_dashboard_metric(0, 'empty', 'No standing-order table');
                $demand['metrics']['missing_daily'] = bakery_dashboard_metric(0, 'empty', 'No standing-order table');
            }

            if ($missingDailyCustomers > 0) {
                $demand['state'] = 'attention';
                $demand['summary'] = bakery_t_count(
                    'ux.cc.standing_without_one',
                    'ux.cc.standing_without_many',
                    $missingDailyCustomers
                );
                $exceptions[] = bakery_ops_exception([
                    'type' => 'demand_missing_daily',
                    'severity' => 'critical',
                    'category' => 'demand',
                    'title' => 'Standing customers missing daily orders',
                    'title_key' => 'ops.ex.demand_missing_daily.title',
                    'detail' => $missingDailyCustomers . ' customer'
                        . ($missingDailyCustomers === 1 ? '' : 's')
                        . ' have standing demand for this weekday but no dated daily order.',
                    'detail_key' => ['ops.ex.demand_missing_daily.detail_one', 'ops.ex.demand_missing_daily.detail_many'],
                    'count' => $missingDailyCustomers,
                    'href' => bakery_ops_link_daily_orders($date, ['review' => 'missing']),
                    'action' => 'Review missing orders',
                    'action_key' => 'ops.act.review_missing_orders',
                ]);
            } elseif ($dailyOrderCount === 0 && $standingLines > 0) {
                $demand['state'] = 'attention';
                $demand['summary'] = bakery_t('ux.cc.no_orders_standing');
                $exceptions[] = bakery_ops_exception([
                    'type' => 'demand_no_orders',
                    'severity' => 'warning',
                    'category' => 'demand',
                    'title' => 'No daily orders for this date',
                    'title_key' => 'ops.ex.demand_no_orders.title',
                    'detail' => 'There are ' . $standingLines . ' standing order line'
                        . ($standingLines === 1 ? '' : 's')
                        . ' for this weekday, but no dated daily orders yet.',
                    'detail_key' => ['ops.ex.demand_no_orders.detail_one', 'ops.ex.demand_no_orders.detail_many'],
                    'count' => $standingLines,
                    'href' => bakery_ops_link_daily_orders($date, ['review' => 'differences']),
                    'action' => 'Generate or review Daily Orders',
                    'action_key' => 'ops.act.generate_or_review_orders',
                ]);
            } elseif ($dailyOrderCount === 0 && ($standingLines === 0 || $standingLines === null)) {
                $demand['state'] = 'empty';
                $demand['summary'] = bakery_t('ux.cc.no_demand');
            } else {
                $demand['state'] = 'ok';
                $demand['summary'] = bakery_t_count('ux.cc.daily_order_one', 'ux.cc.daily_order_many', (int)$dailyOrderCount)
                    . ' · ' . bakery_t_count('ux.cc.customer_one', 'ux.cc.customer_many', (int)$customersWithOrders);
            }
        }
    } catch (Throwable $e) {
        error_log('dashboard demand: ' . $e->getMessage());
        $sectionErrors['demand'] = bakery_dashboard_safe_error_message($e);
        $demand['state'] = 'unknown';
        $demand['summary'] = bakery_t('common.unavailable');
        $exceptions[] = bakery_ops_exception([
            'type' => 'demand_unavailable',
            'severity' => 'critical',
            'category' => 'demand',
            'title' => 'Demand data unavailable',
            'title_key' => 'ops.ex.demand_unavailable.title',
            'detail' => $sectionErrors['demand'],
            'count' => null,
            'href' => $links['daily_orders'],
            'action' => 'Open Daily Orders',
            'action_key' => 'ops.act.open_daily_orders',
            'resolution' => 'module',
        ]);
    }

    // --- Production & finished goods ---
    $production = [
        'key' => 'production',
        'label' => bakery_t('ux.stage.production'),
        'state' => 'unknown',
        'summary' => bakery_t('common.unavailable'),
        'href' => $links['production'],
        'metrics' => [
            'required_units' => bakery_dashboard_metric(null, 'unavailable'),
            'short_products' => bakery_dashboard_metric(null, 'unavailable'),
            'plan_short' => bakery_dashboard_metric(null, 'unavailable'),
        ],
    ];
    $pack = [
        'key' => 'pack',
        'label' => bakery_t('ux.stage.pack'),
        'state' => 'unknown',
        'summary' => bakery_t('common.unavailable'),
        'href' => $links['pack'],
        'metrics' => [
            'item_lines' => bakery_dashboard_metric(null, 'unavailable'),
            'units' => bakery_dashboard_metric(null, 'unavailable'),
            'packed_lines' => bakery_dashboard_metric(null, 'unavailable'),
        ],
    ];

    $inventoryReady = false;
    if (function_exists('bakery_inventory_ready')) {
        try {
            $inventoryReady = bakery_inventory_ready($db);
        } catch (Throwable $e) {
            $inventoryReady = false;
        }
    } else {
        require_once __DIR__ . '/product_inventory.php';
        try {
            $inventoryReady = bakery_inventory_ready($db);
        } catch (Throwable $e) {
            $inventoryReady = false;
        }
    }

    try {
        require_once __DIR__ . '/demand_review.php';
        $operatingLines = bakery_operating_demand_lines($db, $date);
        $operatingDemand = bakery_operating_demand_from_lines($operatingLines);
        $itemLines = count($operatingLines);
        $itemUnits = (int)$operatingDemand['required_units'];
        $hasDailyItems = !empty($operatingDemand['has_daily']);
        $requiredByProduct = $operatingDemand['by_product'];

        $pack['metrics']['item_lines'] = bakery_dashboard_metric($itemLines, $itemLines > 0 ? 'ready' : 'empty');
        $pack['metrics']['units'] = bakery_dashboard_metric($itemUnits, $itemUnits > 0 ? 'ready' : 'empty');
        if ($itemLines > 0) {
            // Calm until finished-goods coverage says otherwise (same rule Daily Run uses).
            $pack['state'] = 'ok';
            $pack['summary'] = bakery_t_count('ux.cc.pack_one', 'ux.cc.pack_many', $itemLines, [
                'units' => number_format($itemUnits),
            ]);
            require_once __DIR__ . '/pack_list.php';
            $packProgress = bakery_pack_day_progress($db, $date, $operatingLines);
            if ($packProgress['tracking']) {
                $pack['metrics']['packed_lines'] = bakery_dashboard_metric($packProgress['packed'], 'ready');
                if ($packProgress['packed'] > 0) {
                    $pack['summary'] .= ' · ' . bakery_t('ux.cc.pack_progress', [
                        'packed' => number_format($packProgress['packed']),
                        'total' => number_format($packProgress['total']),
                    ]);
                }
            } else {
                $pack['metrics']['packed_lines'] = bakery_dashboard_metric(null, 'unavailable');
            }
        } else {
            $pack['state'] = 'empty';
            $pack['summary'] = bakery_t('ux.cc.nothing_to_pack');
        }

        $requiredUnits = array_sum($requiredByProduct);
        $production['metrics']['required_units'] = bakery_dashboard_metric(
            $requiredUnits,
            $requiredUnits > 0 ? 'ready' : 'empty',
            $hasDailyItems ? 'From daily orders' : 'From standing forecast'
        );

        $shortProducts = 0;
        $planShortProducts = 0;

        if ($inventoryReady && $requiredUnits > 0) {
            $placeholders = implode(',', array_fill(0, count($requiredByProduct), '?'));
            $productIds = array_keys($requiredByProduct);
            $stmt = $db->prepare("
                SELECT product_id,
                       COALESCE(available_quantity, 0) AS available_quantity,
                       COALESCE(loaded_quantity, 0) AS loaded_quantity,
                       COALESCE(produced_quantity, 0) AS produced_quantity
                FROM product_inventory_days
                WHERE delivery_date = ? AND product_id IN ({$placeholders})
            ");
            $stmt->execute(array_merge([$date], $productIds));
            $invRows = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $invRows[(int)$row['product_id']] = $row;
            }

            $coverage = bakery_inventory_finished_goods_coverage($db, $date, $productIds, $invRows);
            foreach ($requiredByProduct as $productId => $required) {
                $covered = $coverage[(int)$productId] ?? 0;
                if ((int)$required > $covered) {
                    $shortProducts++;
                }
            }

            $production['metrics']['short_products'] = bakery_dashboard_metric($shortProducts, 'ready');

            if ($shortProducts > 0) {
                $exceptions[] = bakery_ops_exception([
                    'type' => 'production_fg_shortfall',
                    'severity' => 'critical',
                    'category' => 'production',
                    'title' => 'Finished-goods shortfall',
                    'title_key' => 'ops.ex.fg_shortfall.title',
                    'detail' => $shortProducts . ' product'
                        . ($shortProducts === 1 ? '' : 's')
                        . ' have less on-hand or already-delivered stock than committed demand.',
                    'detail_key' => ['ops.ex.fg_shortfall.detail_one', 'ops.ex.fg_shortfall.detail_many'],
                    'count' => $shortProducts,
                    'href' => bakery_ops_link_inventory($date, ['attention' => 'shortfall']),
                    'action' => 'Open Finished Goods',
                    'action_key' => 'ops.act.open_finished_goods',
                ]);
            }
        } elseif (!$inventoryReady) {
            $production['metrics']['short_products'] = bakery_dashboard_metric(null, 'unavailable', 'Finished-goods inventory not installed');
        } else {
            $production['metrics']['short_products'] = bakery_dashboard_metric(0, 'empty');
        }

        // Pack follows the same finished-goods shortfall rule as Daily Run's Pack stage.
        if ($pack['state'] === 'ok' && $shortProducts > 0) {
            $pack['state'] = 'attention';
            $pack['summary'] .= ' · ' . bakery_t_count('ux.cc.pack_stock_short_one', 'ux.cc.pack_stock_short_many', $shortProducts);
        }

        if (table_exists($db, 'production_plan_items') && $requiredUnits > 0) {
            $placeholders = implode(',', array_fill(0, count($requiredByProduct), '?'));
            $productIds = array_keys($requiredByProduct);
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

            foreach ($requiredByProduct as $productId => $required) {
                if (!isset($plans[$productId])) {
                    continue; // no saved plan for this product — not an automatic shortfall
                }
                if ($plans[$productId] < $required) {
                    $planShortProducts++;
                }
            }
            $production['metrics']['plan_short'] = bakery_dashboard_metric($planShortProducts, 'ready');

            if ($planShortProducts > 0) {
                $exceptions[] = bakery_ops_exception([
                    'type' => 'production_plan_short',
                    'severity' => 'warning',
                    'category' => 'production',
                    'title' => 'Production plan below demand',
                    'title_key' => 'ops.ex.plan_short.title',
                    'detail' => $planShortProducts . ' saved production target'
                        . ($planShortProducts === 1 ? '' : 's')
                        . ' are below committed demand for this date.',
                    'detail_key' => ['ops.ex.plan_short.detail_one', 'ops.ex.plan_short.detail_many'],
                    'count' => $planShortProducts,
                    'href' => bakery_ops_link_production_center($weekStart, ['attention' => '1', 'date' => $date]),
                    'action' => 'Open Production Center',
                    'action_key' => 'ops.act.open_production_center',
                ]);
            }

            if (function_exists('bakery_production_plan_state')) {
                $commitState = bakery_production_plan_state($db, $date);
                if (!empty($commitState['available'])) {
                    if ($commitState['commit'] === null) {
                        $exceptions[] = bakery_ops_exception([
                            'type' => 'production_plan_uncommitted',
                            'severity' => 'critical',
                            'category' => 'production',
                            'stage' => 'production_plan',
                            'title' => 'Production plan not committed',
                            'title_key' => 'ops.ex.plan_uncommitted.title',
                            'detail' => 'Saved targets are a draft. Commit the plan so Daily Production bakes those numbers.',
                            'detail_key' => 'ops.ex.plan_uncommitted.detail',
                            'href' => bakery_ops_link_production_center($weekStart, ['date' => $date]),
                            'action' => bakery_t('daily_run.commit_plan'),
                            'inline_action' => [
                                'action' => 'commit_production_plan',
                                'label' => bakery_t('daily_run.commit_plan'),
                                'confirm' => bakery_t('daily_run.commit_plan_prompt'),
                            ],
                        ]);
                    } elseif ((int)($commitState['changed_since']['count'] ?? 0) > 0) {
                        $driftCount = (int)$commitState['changed_since']['count'];
                        $exceptions[] = bakery_ops_exception([
                            'type' => 'production_plan_drift',
                            'severity' => 'warning',
                            'category' => 'production',
                            'stage' => 'production_plan',
                            'title' => 'Demand changed after production plan commit',
                            'title_key' => 'ops.ex.plan_drift.title',
                            'detail' => $driftCount . ' demand-affecting change'
                                . ($driftCount === 1 ? '' : 's')
                                . ' recorded after commit. The bake sheet still uses the committed plan.',
                            'detail_key' => ['ops.ex.plan_drift.detail_one', 'ops.ex.plan_drift.detail_many'],
                            'count' => $driftCount,
                            'href' => bakery_ops_link_production_center($weekStart, ['attention' => '1', 'date' => $date]),
                            'action' => bakery_t('daily_run.commit_plan_again'),
                            'inline_action' => [
                                'action' => 'commit_production_plan',
                                'label' => bakery_t('daily_run.commit_plan_again'),
                                'confirm' => bakery_t('daily_run.commit_plan_again_prompt'),
                            ],
                        ]);
                    }
                }
            }
        } else {
            $production['metrics']['plan_short'] = bakery_dashboard_metric(
                0,
                table_exists($db, 'production_plan_items') ? 'empty' : 'unavailable',
                table_exists($db, 'production_plan_items') ? null : 'No saved production plans'
            );
        }

        if ($shortProducts > 0 || $planShortProducts > 0) {
            $production['state'] = 'attention';
            $bits = [];
            if ($shortProducts > 0) {
                $bits[] = bakery_t_count('ux.cc.short_one', 'ux.cc.short_many', $shortProducts);
            }
            if ($planShortProducts > 0) {
                $bits[] = bakery_t_count('ux.cc.under_planned_one', 'ux.cc.under_planned_many', $planShortProducts);
            }
            $production['summary'] = implode(' · ', $bits);
        } elseif ($requiredUnits === 0) {
            $production['state'] = 'empty';
            $production['summary'] = bakery_t('ux.cc.no_production');
        } elseif (!$inventoryReady) {
            $production['state'] = 'ok';
            $production['summary'] = bakery_t(
                $hasDailyItems ? 'ux.cc.units_demanded' : 'ux.cc.units_demanded_standing',
                ['units' => number_format($requiredUnits)]
            );
        } else {
            $production['state'] = 'ok';
            $production['summary'] = bakery_t('ux.cc.stock_covers', ['units' => number_format($requiredUnits)]);
        }
    } catch (Throwable $e) {
        error_log('dashboard production/pack: ' . $e->getMessage());
        $msg = bakery_dashboard_safe_error_message($e);
        $sectionErrors['production'] = $msg;
        $sectionErrors['pack'] = $msg;
        $production['state'] = 'unknown';
        $production['summary'] = bakery_t('common.unavailable');
        $pack['state'] = 'unknown';
        $pack['summary'] = bakery_t('common.unavailable');
        $exceptions[] = bakery_ops_exception([
            'type' => 'production_unavailable',
            'severity' => 'critical',
            'category' => 'production',
            'title' => 'Production / pack data unavailable',
            'title_key' => 'ops.ex.production_unavailable.title',
            'detail' => $msg,
            'count' => null,
            'href' => $links['production'],
            'action' => 'Open Daily Production',
            'action_key' => 'ops.act.open_daily_production',
            'resolution' => 'module',
        ]);
    }

    // --- Load ---
    $load = [
        'key' => 'load',
        'label' => bakery_t('ux.stage.load'),
        'state' => 'unknown',
        'summary' => bakery_t('common.unavailable'),
        'href' => $links['driver_load'],
        'metrics' => [
            'drivers_with_work' => bakery_dashboard_metric(null, 'unavailable'),
            'incomplete_loads' => bakery_dashboard_metric(null, 'unavailable'),
        ],
        'focus_driver_id' => 0,
    ];

    try {
        if (!$inventoryReady || !table_exists($db, 'daily_order_assignments')) {
            $load['state'] = $inventoryReady ? 'empty' : 'unknown';
            $load['summary'] = $inventoryReady ? bakery_t('ux.cc.no_load_data') : bakery_t('ux.cc.loads_unavailable');
            $load['metrics']['drivers_with_work'] = bakery_dashboard_metric(null, $inventoryReady ? 'empty' : 'unavailable');
            $load['metrics']['incomplete_loads'] = bakery_dashboard_metric(null, $inventoryReady ? 'empty' : 'unavailable');
            if (!$inventoryReady) {
                $sectionErrors['load'] = 'Driver pickup loads require finished-goods inventory tables.';
            }
        } else {
            if (!function_exists('bakery_inventory_load_progress')) {
                require_once __DIR__ . '/product_inventory.php';
            }
            $loadProgress = bakery_inventory_load_progress($db, $date);
            $driversWithWork = (int)$loadProgress['drivers_with_work'];
            $incompleteList = $loadProgress['incomplete'];
            $incomplete = count($incompleteList);
            $focusDriverId = $incomplete === 1 ? (int)$incompleteList[0]['driver_id'] : 0;
            $load['focus_driver_id'] = $focusDriverId;

            $load['metrics']['drivers_with_work'] = bakery_dashboard_metric($driversWithWork, $driversWithWork > 0 ? 'ready' : 'empty');
            $load['metrics']['incomplete_loads'] = bakery_dashboard_metric($incomplete, 'ready');

            if ($driversWithWork === 0) {
                $load['state'] = 'empty';
                $load['summary'] = bakery_t('ux.cc.no_loads');
            } elseif ($incomplete > 0) {
                $load['state'] = 'attention';
                $load['summary'] = bakery_t(
                    $driversWithWork === 1 ? 'ux.cc.load_incomplete_one' : 'ux.cc.load_incomplete_many',
                    ['count' => $incomplete, 'total' => $driversWithWork]
                );
                $loadParams = ['attention' => 'incomplete'];
                $focusName = '';
                if ($focusDriverId > 0) {
                    $loadParams['driver_id'] = $focusDriverId;
                    $focusName = trim((string)($incompleteList[0]['name'] ?? ''));
                }
                $detail = $incomplete . ' driver'
                    . ($incomplete === 1 ? '' : 's')
                    . ' have assigned order units that are missing or under-loaded.';
                $detailKey = ['ops.ex.load_incomplete.detail_one', 'ops.ex.load_incomplete.detail_many'];
                $detailParams = [];
                if ($focusName !== '') {
                    $detail = $focusName
                        . ' has assigned order units with no matching pickup saved. '
                        . 'Open Driver Pickup Loads for this operating date, set pickup quantities '
                        . '(Fill to need is fine even when production is empty), and Save pickup.';
                    $detailKey = 'ops.ex.load_incomplete.detail_driver';
                    $detailParams = ['driver' => $focusName];
                }
                $exceptions[] = bakery_ops_exception([
                    'type' => 'load_incomplete',
                    'severity' => 'warning',
                    'category' => 'load',
                    'stage' => 'dispatch',
                    'title' => 'Incomplete driver pickup loads',
                    'title_key' => 'ops.ex.load_incomplete.title',
                    'detail' => $detail,
                    'detail_key' => $detailKey,
                    'detail_params' => $detailParams,
                    'count' => $incomplete,
                    'href' => bakery_ops_link_driver_load($date, $loadParams),
                    'action' => 'Open Driver Pickup Loads',
                    'action_key' => 'ops.act.open_driver_pickup_loads',
                ]);
            } else {
                $load['state'] = 'ok';
                $load['summary'] = bakery_t_count('ux.cc.drivers_loaded_one', 'ux.cc.drivers_loaded_many', $driversWithWork);
            }

            // Route closeout: loaded vans that are not yet reconciled block the day.
            if (function_exists('bakery_inventory_closeout_ready')
                && bakery_inventory_closeout_ready($db)
                && function_exists('bakery_inventory_closeout_stats')) {
                $closeoutStats = bakery_inventory_closeout_stats($db, $date);
                $routesOpen = (int)($closeoutStats['unreconciled'] ?? 0);
                $load['metrics']['routes_open'] = bakery_dashboard_metric($routesOpen, 'ready');
                if ($routesOpen > 0) {
                    $exceptions[] = bakery_ops_exception([
                        'type' => 'route_unreconciled',
                        'severity' => 'warning',
                        'category' => 'delivery',
                        'stage' => 'deliver',
                        'title' => 'Routes not closed out',
                        'title_key' => 'ops.ex.route_unreconciled.title',
                        'detail' => $routesOpen . ' driver route'
                            . ($routesOpen === 1 ? '' : 's')
                            . ' still need loaded vs delivered vs returned vs waste reconciliation.',
                        'detail_key' => ['ops.ex.route_unreconciled.detail_one', 'ops.ex.route_unreconciled.detail_many'],
                        'count' => $routesOpen,
                        'href' => bakery_ops_link_route_closeout($date, ['attention' => 'open']),
                        'action' => 'Open Route Closeout',
                        'action_key' => 'ops.act.open_route_closeout',
                    ]);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('dashboard load: ' . $e->getMessage());
        $sectionErrors['load'] = bakery_dashboard_safe_error_message($e);
        $load['state'] = 'unknown';
        $load['summary'] = bakery_t('common.unavailable');
        $exceptions[] = bakery_ops_exception([
            'type' => 'load_unavailable',
            'severity' => 'critical',
            'category' => 'load',
            'title' => 'Load data unavailable',
            'title_key' => 'ops.ex.load_unavailable.title',
            'detail' => $sectionErrors['load'],
            'count' => null,
            'href' => $links['driver_load'],
            'action' => 'Open Driver Pickup Loads',
            'action_key' => 'ops.act.open_driver_pickup_loads',
            'resolution' => 'module',
        ]);
    }

    // --- Delivery ---
    $delivery = [
        'key' => 'delivery',
        'label' => bakery_t('ux.stage.delivery'),
        'state' => 'unknown',
        'summary' => bakery_t('common.unavailable'),
        'href' => $links['driver_assignment'],
        'metrics' => [
            'unassigned' => bakery_dashboard_metric(null, 'unavailable'),
            'pending' => bakery_dashboard_metric(null, 'unavailable'),
            'in_transit' => bakery_dashboard_metric(null, 'unavailable'),
            'delivered' => bakery_dashboard_metric(null, 'unavailable'),
            'failed' => bakery_dashboard_metric(null, 'unavailable'),
            'qty_variance' => bakery_dashboard_metric(null, 'unavailable'),
        ],
    ];

    $unassigned = null;
    $pending = null;
    $inTransit = null;
    $deliveredStops = null;
    $failed = null;
    $qtyVariance = null;

    try {
        if (!table_exists($db, 'daily_orders')) {
            $sectionErrors['delivery'] = 'Daily orders are not available in this database.';
        } else {
            if (table_exists($db, 'daily_order_assignments')) {
                $stmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM daily_orders do
                    WHERE do.order_date = ?
                      AND NOT EXISTS (
                          SELECT 1 FROM daily_order_assignments doa
                          WHERE doa.daily_order_id = do.id AND doa.delivery_date = ?
                      )
                ");
                $stmt->execute([$date, $date]);
                $unassigned = (int)$stmt->fetchColumn();

                $stmt = $db->prepare("
                    SELECT
                        COALESCE(SUM(CASE WHEN delivery_status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_cnt,
                        COALESCE(SUM(CASE WHEN delivery_status = 'in_transit' THEN 1 ELSE 0 END), 0) AS in_transit_cnt,
                        COALESCE(SUM(CASE WHEN delivery_status = 'delivered' THEN 1 ELSE 0 END), 0) AS delivered_cnt,
                        COALESCE(SUM(CASE WHEN delivery_status = 'failed' THEN 1 ELSE 0 END), 0) AS failed_cnt
                    FROM daily_order_assignments
                    WHERE delivery_date = ?
                ");
                $stmt->execute([$date]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $pending = (int)($row['pending_cnt'] ?? 0);
                $inTransit = (int)($row['in_transit_cnt'] ?? 0);
                $deliveredStops = (int)($row['delivered_cnt'] ?? 0);
                $failed = (int)($row['failed_cnt'] ?? 0);

                $delivery['metrics']['unassigned'] = bakery_dashboard_metric($unassigned, 'ready');
                $delivery['metrics']['pending'] = bakery_dashboard_metric($pending, 'ready');
                $delivery['metrics']['in_transit'] = bakery_dashboard_metric($inTransit, 'ready');
                $delivery['metrics']['delivered'] = bakery_dashboard_metric($deliveredStops, 'ready');
                $delivery['metrics']['failed'] = bakery_dashboard_metric($failed, 'ready');
            } else {
                $sectionErrors['delivery'] = 'Delivery assignments are not available in this database.';
            }

            if (
                table_exists($db, 'daily_order_items')
                && bakery_dashboard_column_exists($db, 'daily_order_items', 'delivered_quantity')
            ) {
                $stmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM daily_order_items doi
                    JOIN daily_orders do ON do.id = doi.daily_order_id
                    WHERE do.order_date = ?
                      AND doi.delivered_quantity IS NOT NULL
                      AND doi.delivered_quantity <> doi.quantity
                ");
                $stmt->execute([$date]);
                $qtyVariance = (int)$stmt->fetchColumn();
                $delivery['metrics']['qty_variance'] = bakery_dashboard_metric($qtyVariance, 'ready');
            } else {
                $delivery['metrics']['qty_variance'] = bakery_dashboard_metric(null, 'unavailable', 'Delivered quantities not tracked');
            }

            if ($unassigned !== null && $unassigned > 0) {
                $exceptions[] = bakery_ops_exception([
                    'type' => 'delivery_unassigned',
                    'severity' => 'critical',
                    'category' => 'delivery',
                    'stage' => 'dispatch',
                    'title' => 'Orders with no driver assignment',
                    'title_key' => 'ops.ex.delivery_unassigned.title',
                    'detail' => $unassigned . ' daily order'
                        . ($unassigned === 1 ? '' : 's')
                        . ' have no driver assignment for this date.',
                    'detail_key' => ['ops.ex.delivery_unassigned.detail_one', 'ops.ex.delivery_unassigned.detail_many'],
                    'count' => $unassigned,
                    'href' => bakery_ops_link_driver_assignment($date, ['filter' => 'unassigned']),
                    'action' => 'Assign drivers',
                    'action_key' => 'ops.act.assign_drivers',
                    'inline_action' => [
                        'action' => 'assign_from_standing',
                        'label' => bakery_ops_label('ops.ia.assign_from_standing', 'Build routes from standing'),
                        'confirm' => bakery_ops_label(
                            'ops.ia.assign_from_standing_confirm',
                            'Build this date from the standing route? Existing dated assignments for this date will be replaced.'
                        ),
                    ],
                ]);
            }
            $standingWithoutDriver = [];
            if (!function_exists('bakery_daily_run_unrouted_standing_orders')) {
                $dailyRunFile = __DIR__ . '/daily_run.php';
                if (is_readable($dailyRunFile)) {
                    require_once $dailyRunFile;
                }
            }
            if (function_exists('bakery_daily_run_unrouted_standing_orders')) {
                try {
                    $standingWithoutDriver = bakery_daily_run_unrouted_standing_orders($db, $date);
                } catch (Throwable $e) {
                    error_log('command center standing driver gap: ' . $e->getMessage());
                    $standingWithoutDriver = [];
                }
            }
            if ($standingWithoutDriver !== []) {
                $standingNames = [];
                foreach ($standingWithoutDriver as $standingRow) {
                    $standingName = trim((string)($standingRow['customer_name'] ?? ''));
                    if ($standingName !== '') {
                        $standingNames[] = $standingName;
                    }
                }
                $standingCount = count($standingWithoutDriver);
                $base = defined('BASE_URL') ? BASE_URL : '';
                $exceptions[] = bakery_ops_exception([
                    'type' => 'standing_order_no_driver',
                    'severity' => 'critical',
                    'category' => 'delivery',
                    'stage' => 'dispatch',
                    'title' => bakery_t('daily_run.no_standing_driver_title', ['count' => $standingCount]),
                    'detail' => bakery_t('daily_run.no_standing_driver_detail', [
                        'count' => $standingCount,
                        'stores' => implode(', ', $standingNames),
                    ]),
                    'count' => $standingCount,
                    'href' => $base . 'standing_routes.php',
                    'action' => bakery_t('daily_run.no_standing_driver_action'),
                ]);
            }
            if ($failed !== null && $failed > 0) {
                $exceptions[] = bakery_ops_exception([
                    'type' => 'delivery_failed',
                    'severity' => 'critical',
                    'category' => 'delivery',
                    'stage' => 'deliver',
                    'title' => 'Failed deliveries',
                    'title_key' => 'ops.ex.delivery_failed.title',
                    'detail' => $failed . ' stop' . ($failed === 1 ? '' : 's') . ' marked failed.',
                    'detail_key' => ['ops.ex.delivery_failed.detail_one', 'ops.ex.delivery_failed.detail_many'],
                    'count' => $failed,
                    'href' => bakery_ops_link_manager($date, ['attention' => 'failed', 'fragment' => 'failed-stop-recovery']),
                    'action' => 'Open failed-stop recovery',
                    'action_key' => 'ops.act.open_failed_recovery',
                ]);
            }
            if ($qtyVariance !== null && $qtyVariance > 0) {
                $exceptions[] = bakery_ops_exception([
                    'type' => 'delivery_qty_variance',
                    'severity' => 'warning',
                    'category' => 'delivery',
                    'stage' => 'deliver',
                    'title' => 'Ordered vs delivered quantity differences',
                    'title_key' => 'ops.ex.delivery_qty_variance.title',
                    'detail' => $qtyVariance . ' line' . ($qtyVariance === 1 ? '' : 's')
                        . ' have a delivered quantity different from the ordered quantity.',
                    'detail_key' => ['ops.ex.delivery_qty_variance.detail_one', 'ops.ex.delivery_qty_variance.detail_many'],
                    'count' => $qtyVariance,
                    'href' => bakery_ops_link_billing($date, ['attention' => 'needs_attention', 'delivered_only' => '1']),
                    'action' => 'Review in Billing Center',
                    'action_key' => 'ops.act.review_in_billing',
                ]);
            }

            $openStops = ($pending ?? 0) + ($inTransit ?? 0);
            $failedCount = (int)($failed ?? 0);
            $unassignedCount = (int)($unassigned ?? 0);
            $deliveredCount = (int)($deliveredStops ?? 0);

            if ($failedCount > 0 || $unassignedCount > 0) {
                $delivery['state'] = 'attention';
                $parts = [];
                if ($unassignedCount > 0) {
                    $parts[] = bakery_t_count('ux.cc.unassigned_one', 'ux.cc.unassigned_many', $unassignedCount);
                }
                if ($failedCount > 0) {
                    $parts[] = bakery_t_count('ux.cc.failed_one', 'ux.cc.failed_many', $failedCount);
                }
                if ($openStops > 0) {
                    $parts[] = bakery_t_count('ux.cc.open_one', 'ux.cc.open_many', $openStops);
                }
                $delivery['summary'] = implode(' · ', $parts);
            } elseif (($dailyOrderCount ?? 0) === 0 && $deliveredCount === 0 && $openStops === 0) {
                $delivery['state'] = 'empty';
                $delivery['summary'] = bakery_t('ux.cc.no_deliveries');
            } elseif ($openStops === 0 && $deliveredCount > 0) {
                $delivery['state'] = 'ok';
                $delivery['summary'] = bakery_t_count('ux.cc.delivered_one', 'ux.cc.delivered_many', $deliveredCount);
            } elseif ($openStops > 0) {
                $delivery['state'] = 'ok'; // in-progress is normal, not an exception by itself
                $delivery['summary'] = bakery_t('ux.cc.delivery_progress', [
                    'open' => $openStops,
                    'delivered' => $deliveredCount,
                ]);
            } else {
                $delivery['state'] = 'empty';
                $delivery['summary'] = bakery_t('ux.cc.no_deliveries');
            }
        }
    } catch (Throwable $e) {
        error_log('dashboard delivery: ' . $e->getMessage());
        $sectionErrors['delivery'] = bakery_dashboard_safe_error_message($e);
        $delivery['state'] = 'unknown';
        $delivery['summary'] = bakery_t('common.unavailable');
        $exceptions[] = bakery_ops_exception([
            'type' => 'delivery_unavailable',
            'severity' => 'critical',
            'category' => 'delivery',
            'title' => 'Delivery data unavailable',
            'title_key' => 'ops.ex.delivery_unavailable.title',
            'detail' => $sectionErrors['delivery'],
            'count' => null,
            'href' => $links['driver_assignment'],
            'action' => 'Open Driver Assignment',
            'action_key' => 'ops.act.open_driver_assignment',
            'resolution' => 'module',
        ]);
    }

    // --- Invoice ---
    $invoice = [
        'key' => 'invoice',
        'label' => bakery_t('ux.stage.invoice'),
        'state' => 'unknown',
        'summary' => bakery_t('common.unavailable'),
        'href' => $links['invoice'],
        'metrics' => [
            'delivered_orders' => bakery_dashboard_metric(null, 'unavailable'),
            'uninvoiced' => bakery_dashboard_metric(null, 'unavailable'),
            'invoiced' => bakery_dashboard_metric(null, 'unavailable'),
            'unconfirmed' => bakery_dashboard_metric(null, 'unavailable'),
        ],
    ];

    try {
        if (!table_exists($db, 'daily_orders')) {
            $sectionErrors['invoice'] = 'Daily orders are not available in this database.';
        } else {
            $stmt = $db->prepare("SELECT COUNT(*) FROM daily_orders WHERE order_date = ? AND status = 'delivered'");
            $stmt->execute([$date]);
            $uninvoiced = (int)$stmt->fetchColumn();

            $stmt = $db->prepare("SELECT COUNT(*) FROM daily_orders WHERE order_date = ? AND status = 'invoiced'");
            $stmt->execute([$date]);
            $invoiced = (int)$stmt->fetchColumn();

            $deliveredOrders = $uninvoiced + $invoiced;
            $invoice['metrics']['delivered_orders'] = bakery_dashboard_metric($deliveredOrders, 'ready');
            $invoice['metrics']['uninvoiced'] = bakery_dashboard_metric($uninvoiced, 'ready');
            $invoice['metrics']['invoiced'] = bakery_dashboard_metric($invoiced, 'ready');

            $unconfirmed = null;
            if (bakery_dashboard_column_exists($db, 'daily_orders', 'delivery_confirmed_at')) {
                // Assignment marked delivered, but commercial confirmation/snapshot missing.
                if (table_exists($db, 'daily_order_assignments')) {
                    $stmt = $db->prepare("
                        SELECT COUNT(*)
                        FROM daily_order_assignments doa
                        JOIN daily_orders do ON do.id = doa.daily_order_id
                        WHERE doa.delivery_date = ?
                          AND do.order_date = ?
                          AND doa.delivery_status = 'delivered'
                          AND do.delivery_confirmed_at IS NULL
                          AND do.status <> 'invoiced'
                    ");
                    $stmt->execute([$date, $date]);
                    $unconfirmed = (int)$stmt->fetchColumn();
                    $invoice['metrics']['unconfirmed'] = bakery_dashboard_metric($unconfirmed, 'ready');
                } else {
                    $invoice['metrics']['unconfirmed'] = bakery_dashboard_metric(null, 'unavailable');
                }
            } else {
                $invoice['metrics']['unconfirmed'] = bakery_dashboard_metric(null, 'unavailable', 'Confirmation not tracked');
            }

            if ($uninvoiced > 0) {
                $exceptions[] = bakery_ops_exception([
                    'type' => 'invoice_uninvoiced',
                    'severity' => 'warning',
                    'category' => 'invoice',
                    'stage' => 'invoice',
                    'title' => 'Delivered work not invoiced',
                    'title_key' => 'ops.ex.invoice_uninvoiced.title',
                    'detail' => $uninvoiced . ' order' . ($uninvoiced === 1 ? '' : 's')
                        . ' are marked delivered but not invoiced.',
                    'detail_key' => ['ops.ex.invoice_uninvoiced.detail_one', 'ops.ex.invoice_uninvoiced.detail_many'],
                    'count' => $uninvoiced,
                    'href' => bakery_ops_link_billing($date, ['status' => 'delivered', 'attention' => 'needs_attention']),
                    'action' => 'Open Billing Center',
                    'action_key' => 'ops.act.open_billing_center',
                ]);
            }
            if ($unconfirmed !== null && $unconfirmed > 0) {
                $exceptions[] = bakery_ops_exception([
                    'type' => 'invoice_unconfirmed',
                    'severity' => 'info',
                    'category' => 'invoice',
                    'stage' => 'deliver',
                    'title' => 'Deliveries missing invoice confirmation',
                    'title_key' => 'ops.ex.invoice_unconfirmed.title',
                    'detail' => $unconfirmed . ' delivered stop'
                        . ($unconfirmed === 1 ? '' : 's')
                        . ' still lack a delivery confirmation / invoice snapshot.',
                    'detail_key' => ['ops.ex.invoice_unconfirmed.detail_one', 'ops.ex.invoice_unconfirmed.detail_many'],
                    'count' => $unconfirmed,
                    'href' => bakery_ops_link_billing($date, ['attention' => 'needs_attention']),
                    'action' => 'Open Billing Center',
                    'action_key' => 'ops.act.open_billing_center',
                ]);
            }

            if ($uninvoiced > 0 || ($unconfirmed ?? 0) > 0) {
                $invoice['state'] = 'attention';
                $invoiceBits = [bakery_t_count('ux.cc.uninvoiced_one', 'ux.cc.uninvoiced_many', $uninvoiced)];
                if (($unconfirmed ?? 0) > 0) {
                    $invoiceBits[] = bakery_t_count('ux.cc.unconfirmed_one', 'ux.cc.unconfirmed_many', (int)$unconfirmed);
                }
                $invoice['summary'] = implode(' · ', $invoiceBits);
            } elseif ($deliveredOrders === 0) {
                $invoice['state'] = 'empty';
                $invoice['summary'] = bakery_t('ux.cc.nothing_to_invoice');
            } else {
                $invoice['state'] = 'ok';
                $invoice['summary'] = bakery_t_count('ux.cc.invoiced_one', 'ux.cc.invoiced_many', $invoiced);
            }
        }
    } catch (Throwable $e) {
        error_log('dashboard invoice: ' . $e->getMessage());
        $sectionErrors['invoice'] = bakery_dashboard_safe_error_message($e);
        $invoice['state'] = 'unknown';
        $invoice['summary'] = bakery_t('common.unavailable');
        $exceptions[] = bakery_ops_exception([
            'type' => 'invoice_unavailable',
            'severity' => 'critical',
            'category' => 'invoice',
            'title' => 'Invoice data unavailable',
            'title_key' => 'ops.ex.invoice_unavailable.title',
            'detail' => $sectionErrors['invoice'],
            'count' => null,
            'href' => $links['invoice'],
            'action' => 'Open Billing Center',
            'action_key' => 'ops.act.open_billing_center',
            'resolution' => 'module',
        ]);
    }

    // Customer service issues (global, not date-scoped)
    try {
        if (!function_exists('bakery_delivery_issues_open_count')) {
            require_once __DIR__ . '/customer_delivery_issues.php';
        }
        if (function_exists('bakery_delivery_issues_open_count')) {
            $openIssues = bakery_delivery_issues_open_count($db);
            if ($openIssues > 0) {
                $exceptions[] = bakery_ops_exception([
                    'type' => 'service_open_issues',
                    'severity' => 'warning',
                    'category' => 'service',
                    'title' => 'Customer delivery issues',
                    'title_key' => 'ops.ex.service_open_issues.title',
                    'detail' => $openIssues . ' open issue(s) awaiting review',
                    'detail_key' => ['ops.ex.service_open_issues.detail_one', 'ops.ex.service_open_issues.detail_many'],
                    'count' => $openIssues,
                    'href' => bakery_ops_link_service_issues(['status' => 'open']),
                    'action' => 'Review issues',
                    'action_key' => 'ops.act.review_issues',
                ]);
            }
        }
    } catch (Throwable $e) {
        // Non-blocking — service issues table may not exist yet.
    }

    // Sort exceptions: critical → warning → info
    $severityRank = ['critical' => 0, 'warning' => 1, 'info' => 2];
    usort($exceptions, static function ($a, $b) use ($severityRank) {
        $ra = $severityRank[$a['severity']] ?? 9;
        $rb = $severityRank[$b['severity']] ?? 9;
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }
        return strcmp($a['title'], $b['title']);
    });

    return [
        'date' => $date,
        'weekday' => $weekday,
        'stages' => [$demand, $production, $pack, $load, $delivery, $invoice],
        'exceptions' => $exceptions,
        'section_errors' => $sectionErrors,
        'has_blocking_error' => $sectionErrors !== [],
        'links' => $links,
        'inventory_ready' => $inventoryReady,
        'demand_scheduler' => $schedulerStatus,
    ];
}
