<?php
/**
 * Shared kitchen workflow strip for Production Center, Daily Production, Pack List.
 * Stage labels, states, and summaries match Daily Run. The strip does not build
 * invoice or close-the-day, and the kitchen strip does not build the command center.
 */

require_once __DIR__ . '/daily_run.php';

/**
 * @param array<string,mixed> $stage
 * @return array{key:string,label:string,ui_state:string,summary:string,href:string,action_label:string}
 */
function bakery_production_workflow_strip_stage(array $stage): array
{
    $key = (string)($stage['key'] ?? '');
    return [
        'key' => $key,
        'label' => (string)($stage['label'] ?? $key),
        'ui_state' => (string)($stage['ui_state'] ?? 'not_started'),
        'summary' => (string)($stage['summary'] ?? ''),
        'href' => (string)($stage['href'] ?? ''),
        'action_label' => (string)($stage['action_label'] ?? ''),
    ];
}

/**
 * Kitchen and hub strip stages for one delivery date.
 *
 * @return list<array{key:string,label:string,ui_state:string,summary:string,href:string,action_label:string}>
 */
function bakery_production_workflow_stages(PDO $db, string $date, bool $full): array
{
    $weekday = bakery_standing_day_from_date($date);
    $weekStart = bakery_dashboard_week_start_monday($date);
    $base = defined('BASE_URL') ? BASE_URL : '';
    $links = [
        'daily_run' => $base . 'daily_run.php?date=' . rawurlencode($date),
        'daily_orders' => bakery_ops_link_daily_orders($date, [], 'daily_run'),
        'production_center' => bakery_ops_link_production_center($weekStart, ['date' => $date], 'daily_run'),
        'production' => bakery_ops_link_production($date, [], 'daily_run'),
        'pack' => bakery_ops_link_pack_list($date, [], 'daily_run'),
        'driver_assignment' => bakery_ops_link_driver_assignment($date, [], 'daily_run'),
        'driver_load' => bakery_ops_link_driver_load($date, [], 'daily_run'),
        'driver_route' => $base . 'driver.php?date=' . rawurlencode($date),
        'invoice' => bakery_ops_link_billing($date, [], 'daily_run'),
        'route_closeout' => bakery_ops_link_route_closeout($date, [], 'daily_run'),
    ];

    $inventoryReady = false;
    if (function_exists('bakery_inventory_ready')) {
        try {
            $inventoryReady = bakery_inventory_ready($db);
        } catch (Throwable $e) {
            $inventoryReady = false;
        }
    }

    $demandReview = null;
    $demandError = null;
    try {
        if (table_exists($db, 'daily_orders')) {
            $demandReview = bakery_demand_review_build($db, $date, []);
        }
    } catch (Throwable $e) {
        error_log('production strip demand: ' . $e->getMessage());
        $demandError = function_exists('bakery_dashboard_safe_error_message')
            ? bakery_dashboard_safe_error_message($e)
            : $e->getMessage();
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

    $demandStage = [
        'key' => 'confirm_demand',
        'label' => bakery_t('ux.stage.confirm_demand'),
        'ui_state' => 'not_started',
        'summary' => '',
        'action_label' => bakery_t('ux.action.review_demand'),
        'href' => $links['daily_orders'],
    ];
    if ($demandError) {
        $demandStage['ui_state'] = 'unavailable';
        $demandStage['summary'] = 'Demand data unavailable';
    } elseif ($demandReview === null) {
        $demandStage['ui_state'] = 'unavailable';
        $demandStage['summary'] = 'Daily orders not installed';
    } else {
        $ds = $demandReview['summary'];
        $emptyStopFlags = bakery_demand_review_empty_stop_flags($demandReview['customers'] ?? []);
        $attentionCount = (int)$ds['missing_daily'] + (int)$emptyStopFlags['count'];
        if ((int)$ds['expected_customers'] === 0 && (int)$ds['customers_with_daily'] === 0) {
            $demandStage['ui_state'] = 'empty';
            $demandStage['summary'] = 'No demand on file for this date';
        } elseif ($attentionCount > 0) {
            $demandStage['ui_state'] = 'needs_attention';
            $parts = [];
            if ((int)$ds['missing_daily'] > 0) {
                $parts[] = (int)$ds['missing_daily'] . ' missing dated order'
                    . ((int)$ds['missing_daily'] === 1 ? '' : 's');
            }
            if ((int)$emptyStopFlags['count'] > 0) {
                $parts[] = (int)$emptyStopFlags['count'] . ' empty dated order'
                    . ((int)$emptyStopFlags['count'] === 1 ? '' : 's');
            }
            $demandStage['summary'] = implode(' · ', $parts);
        } elseif ((int)$ds['expected_customers'] > 0 && (int)$ds['customers_with_daily'] === 0) {
            $demandStage['ui_state'] = 'needs_attention';
            $demandStage['summary'] = 'Standing demand exists but no dated orders yet';
        } else {
            $demandStage['ui_state'] = 'complete';
            $demandStage['summary'] = (int)$ds['customers_with_daily'] . ' customer'
                . ((int)$ds['customers_with_daily'] === 1 ? '' : 's')
                . ' · ' . number_format((int)$ds['daily_units']) . ' units committed';
            if ((int)$ds['changed'] > 0) {
                $demandStage['summary'] .= ' · ' . (int)$ds['changed'] . ' intentional change'
                    . ((int)$ds['changed'] === 1 ? '' : 's');
            }
        }

        try {
            $confirmState = bakery_demand_confirmation_state($db, $date);
            $confirmable = bakery_demand_is_confirmable($ds);
            if ($confirmState['confirmation'] !== null
                && $confirmState['changed_since']['count'] > 0) {
                $demandStage['summary'] .= ' · ' . $confirmState['changed_since']['count']
                    . ' change' . ($confirmState['changed_since']['count'] === 1 ? '' : 's')
                    . ' since confirmation';
            }
            if ($confirmState['available'] && $demandStage['ui_state'] === 'complete' && $confirmable) {
                if ($confirmState['confirmation'] === null) {
                    $demandStage['ui_state'] = 'needs_attention';
                    $demandStage['summary'] .= ' · awaiting manager confirmation';
                    $demandStage['action_label'] = bakery_t('ux.stage.confirm_demand');
                    $demandStage['href'] = $links['daily_run'] . '#confirm_demand';
                } elseif ((int)$confirmState['changed_since']['count'] > 0) {
                    $demandStage['ui_state'] = 'needs_attention';
                    $demandStage['action_label'] = bakery_t('ux.action.confirm_again');
                    $demandStage['href'] = $links['daily_run'] . '#confirm_demand';
                }
            }
        } catch (Throwable $e) {
            error_log('production strip demand confirmation: ' . $e->getMessage());
        }
    }

    $planStage = [
        'key' => 'production_plan',
        'label' => bakery_t('daily_run.commit_plan'),
        'ui_state' => 'not_started',
        'summary' => '',
        'action_label' => 'Finish Production Plan',
        'href' => $links['production_center'],
    ];
    $productsWithPlan = 0;
    $planShortProducts = 0;
    $missingPlanProducts = 0;
    if ($productCount === 0) {
        $planStage['ui_state'] = 'empty';
        $planStage['summary'] = 'No production demand yet';
    } elseif (!table_exists($db, 'production_plan_items')) {
        $planStage['ui_state'] = 'unavailable';
        $planStage['summary'] = 'Production Center plans not installed';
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
            $coverageBits = [];
            if ($missingPlanProducts > 0) {
                $coverageBits[] = $missingPlanProducts . ' without saved target';
            }
            if ($planShortProducts > 0) {
                $coverageBits[] = $planShortProducts . ' under-planned';
            }
            $commitState = function_exists('bakery_production_plan_state')
                ? bakery_production_plan_state($db, $date)
                : ['available' => false, 'commit' => null, 'changed_since' => ['count' => 0, 'latest' => null, 'examples' => []]];
            if (!empty($commitState['available'])) {
                $commitRow = $commitState['commit'];
                $driftCount = (int)($commitState['changed_since']['count'] ?? 0);
                if ($commitRow === null) {
                    $planStage['ui_state'] = 'needs_attention';
                    $planStage['action_label'] = bakery_t('daily_run.commit_plan');
                    $planStage['href'] = $links['daily_run'] . '#production_plan';
                    $summaryBits = ['awaiting manager commit'];
                    if ($coverageBits !== []) {
                        $summaryBits = array_merge($coverageBits, $summaryBits);
                    }
                    $planStage['summary'] = implode(' · ', $summaryBits);
                } elseif ($driftCount > 0) {
                    $planStage['ui_state'] = 'needs_attention';
                    $planStage['action_label'] = bakery_t('daily_run.commit_plan_again');
                    $planStage['href'] = $links['daily_run'] . '#production_plan';
                    $planStage['summary'] = 'Committed · ' . $driftCount . ' demand change'
                        . ($driftCount === 1 ? '' : 's')
                        . ' since commit. Baker numbers are unchanged';
                } else {
                    $planStage['ui_state'] = 'complete';
                    $planStage['summary'] = (int)$commitRow['products_count'] . ' product'
                        . ((int)$commitRow['products_count'] === 1 ? '' : 's')
                        . ' · ' . number_format((int)$commitRow['units_count'])
                        . ' units committed to the baker';
                    $planStage['action_label'] = 'Open Production Center';
                    $planStage['href'] = $links['production_center'];
                }
            } elseif ($missingPlanProducts > 0 || $planShortProducts > 0) {
                $planStage['ui_state'] = 'needs_attention';
                $planStage['summary'] = implode(' · ', $coverageBits);
            } elseif ($productsWithPlan === $productCount) {
                $planStage['ui_state'] = 'complete';
                $planStage['summary'] = $productCount . ' product'
                    . ($productCount === 1 ? '' : 's')
                    . ' · saved targets cover demand';
            } else {
                $planStage['ui_state'] = 'in_progress';
                $planStage['summary'] = $productsWithPlan . ' of ' . $productCount . ' products covered';
            }
        } catch (Throwable $e) {
            error_log('production strip plan: ' . $e->getMessage());
            $planStage['ui_state'] = 'unavailable';
            $planStage['summary'] = 'Production plan lookup failed';
        }
    }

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
        'label' => bakery_t('ux.stage.produce'),
        'ui_state' => 'not_started',
        'summary' => '',
        'action_label' => 'Open Daily Production',
        'href' => $links['production'],
    ];
    $completeProducts = 0;
    $partialProducts = 0;
    $pendingProducts = 0;
    $unitsMade = 0;
    if ($produceProductCount === 0) {
        $produceStage['ui_state'] = 'empty';
        $produceStage['summary'] = 'Nothing to produce';
    } elseif (!$inventoryReady) {
        $produceStage['ui_state'] = 'unavailable';
        $produceStage['summary'] = 'Finished-goods inventory not installed';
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
                $unitsMade += min($madeQty, $plannedQty);
                if ($madeQty >= $plannedQty) {
                    $completeProducts++;
                } elseif ($madeQty > 0) {
                    $partialProducts++;
                } else {
                    $pendingProducts++;
                }
            }
            if ($pendingProducts > 0 || $partialProducts > 0) {
                if ($partialProducts > 0 || ($completeProducts > 0 && $pendingProducts > 0)) {
                    $produceStage['ui_state'] = 'in_progress';
                } else {
                    $produceStage['ui_state'] = 'not_started';
                }
                $produceStage['summary'] = $completeProducts . '/' . $produceProductCount . ' products complete';
                if ($produceAgainstCommit) {
                    $produceStage['summary'] .= ' · vs committed bake';
                }
                if ($pendingProducts > 0) {
                    $produceStage['summary'] .= ' · ' . $pendingProducts . ' not started';
                }
                if ($partialProducts > 0) {
                    $produceStage['summary'] .= ' · ' . $partialProducts . ' in progress';
                }
            } else {
                $produceStage['ui_state'] = 'complete';
                $produceStage['summary'] = 'All ' . $produceProductCount . ' products recorded · '
                    . number_format($unitsMade) . ' units'
                    . ($produceAgainstCommit ? ' · vs committed bake' : '');
            }
        } catch (Throwable $e) {
            error_log('production strip produce: ' . $e->getMessage());
            $produceStage['ui_state'] = 'unavailable';
            $produceStage['summary'] = 'Production data unavailable';
        }
    }

    $packStage = [
        'key' => 'pack',
        'label' => bakery_t('ux.stage.pack'),
        'ui_state' => 'not_started',
        'summary' => '',
        'action_label' => 'Open Pack List',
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
        if ($packLines === 0 && $packUnits === 0) {
            $packStage['ui_state'] = 'empty';
            $packStage['summary'] = 'Nothing to pack';
        } elseif ($stockShortProducts > 0) {
            $packStage['ui_state'] = 'needs_attention';
            $packStage['summary'] = $packLines . ' lines · ' . $stockShortProducts . ' product'
                . ($stockShortProducts === 1 ? '' : 's') . ' short on finished goods';
        } elseif ($completeProducts < $productCount && $productCount > 0) {
            $packStage['ui_state'] = 'in_progress';
            $packStage['summary'] = number_format($packUnits) . ' units to pack · production incomplete';
        } else {
            $packStage['ui_state'] = 'complete';
            $packStage['summary'] = $packLines . ' line'
                . ($packLines === 1 ? '' : 's')
                . ' · ' . number_format($packUnits) . ' units ready to pack';
        }
    } catch (Throwable $e) {
        error_log('production strip pack: ' . $e->getMessage());
        $packStage['ui_state'] = 'unavailable';
        $packStage['summary'] = 'Pack data unavailable';
    }

    $stages = [
        bakery_production_workflow_strip_stage($demandStage),
        bakery_production_workflow_strip_stage($planStage),
        bakery_production_workflow_strip_stage($produceStage),
        bakery_production_workflow_strip_stage($packStage),
    ];
    if (!$full) {
        return $stages;
    }

    $commandCenter = bakery_dashboard_command_center($db, $date);
    $ccStages = [];
    foreach ($commandCenter['stages'] as $s) {
        $ccStages[$s['key']] = $s;
    }

    $dispatchStage = [
        'key' => 'dispatch',
        'label' => bakery_t('ux.stage.assign_load'),
        'ui_state' => 'not_started',
        'summary' => '',
        'action_label' => 'Open Driver Assignment',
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
    if (($ccStages['delivery']['state'] ?? '') === 'unknown' || ($ccStages['load']['state'] ?? '') === 'unknown') {
        $dispatchStage['ui_state'] = 'unavailable';
        $dispatchStage['summary'] = 'Dispatch data unavailable';
    } elseif ($dailyOrderCount === 0) {
        $dispatchStage['ui_state'] = 'empty';
        $dispatchStage['summary'] = 'No orders to assign';
    } elseif ($unassigned > 0 || $incompleteLoads > 0) {
        $dispatchStage['ui_state'] = 'needs_attention';
        $parts = [];
        if ($unassigned > 0) {
            $parts[] = $unassigned . ' unassigned';
        }
        if ($incompleteLoads > 0) {
            $parts[] = $incompleteLoads . ' load'
                . ($incompleteLoads === 1 ? '' : 's') . ' incomplete';
        }
        $dispatchStage['summary'] = implode(' · ', $parts);
        if ($unassigned > 0) {
            $dispatchStage['action_label'] = 'Open Driver Assignment';
            $dispatchStage['href'] = $links['driver_assignment'];
        } else {
            $loadParams = ['attention' => 'incomplete'];
            $focusDriverId = (int)($ccStages['load']['focus_driver_id'] ?? 0);
            if ($focusDriverId > 0) {
                $loadParams['driver_id'] = $focusDriverId;
            }
            $dispatchStage['action_label'] = 'Open Driver Pickup Loads';
            $dispatchStage['href'] = bakery_ops_link_driver_load($date, $loadParams, 'daily_run');
        }
    } elseif ($inTransit > 0) {
        $dispatchStage['ui_state'] = 'in_progress';
        $dispatchStage['summary'] = $driversWithWork . ' driver'
            . ($driversWithWork === 1 ? '' : 's') . ' · ' . $inTransit . ' in transit';
        $dispatchStage['action_label'] = 'Open Driver Pickup Loads';
        $dispatchStage['href'] = $links['driver_load'];
    } elseif ($driversWithWork > 0 && $incompleteLoads === 0 && $unassigned === 0) {
        $dispatchStage['ui_state'] = 'complete';
        $dispatchStage['summary'] = $driversWithWork . ' driver'
            . ($driversWithWork === 1 ? '' : 's') . ' assigned and loaded';
    } else {
        $dispatchStage['ui_state'] = 'not_started';
        $dispatchStage['summary'] = 'Assignments not started';
    }
    $routeLosses = [];
    try {
        $routeLosses = bakery_dated_route_morning_losses($db, $date);
    } catch (Throwable $e) {
        error_log('production strip route losses: ' . $e->getMessage());
        $routeLosses = [];
    }
    if ($routeLosses !== [] && $dispatchStage['ui_state'] !== 'unavailable') {
        $dispatchStage['ui_state'] = 'needs_attention';
    }

    $deliverStage = [
        'key' => 'deliver',
        'label' => bakery_t('ux.stage.deliver'),
        'ui_state' => 'not_started',
        'summary' => '',
        'action_label' => 'Open My Route',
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
            error_log('production strip route closeout: ' . $e->getMessage());
        }
    }
    if (($ccStages['delivery']['state'] ?? '') === 'unknown') {
        $deliverStage['ui_state'] = 'unavailable';
        $deliverStage['summary'] = 'Delivery data unavailable';
    } elseif ($dailyOrderCount === 0 && $deliveredStops === 0) {
        $deliverStage['ui_state'] = 'empty';
        $deliverStage['summary'] = 'No deliveries';
    } elseif ($failed > 0 || $unassigned > 0) {
        $deliverStage['ui_state'] = 'needs_attention';
        $deliverStage['summary'] = $ccStages['delivery']['summary'] ?? 'Delivery exceptions';
    } elseif ($pending > 0 || $inTransit > 0) {
        $deliverStage['ui_state'] = 'in_progress';
        $deliverStage['summary'] = ($pending + $inTransit) . ' open · ' . $deliveredStops . ' delivered';
    } elseif ($closeoutReady && $routesOpen > 0) {
        $deliverStage['ui_state'] = 'needs_attention';
        $deliverStage['summary'] = $routesOpen . ' route'
            . ($routesOpen === 1 ? '' : 's') . ' still need closeout';
        $deliverStage['action_label'] = 'Open Route Closeout';
        $deliverStage['href'] = bakery_ops_link_route_closeout($date, ['attention' => 'open'], 'daily_run');
    } elseif ($qtyVariance > 0 || $unconfirmed > 0) {
        $deliverStage['ui_state'] = 'needs_attention';
        $parts = [];
        if ($qtyVariance > 0) {
            $parts[] = $qtyVariance . ' qty variance';
        }
        if ($unconfirmed > 0) {
            $parts[] = $unconfirmed . ' unconfirmed';
        }
        $deliverStage['summary'] = implode(' · ', $parts);
        $deliverStage['action_label'] = 'Review in Billing Center';
        $deliverStage['href'] = $links['invoice'];
    } elseif ($deliveredStops > 0 && $pending === 0 && $inTransit === 0
        && (!$closeoutReady || $routesOpen === 0)) {
        $deliverStage['ui_state'] = 'complete';
        $deliverStage['summary'] = $deliveredStops . ' stop'
            . ($deliveredStops === 1 ? '' : 's') . ' delivered'
            . ($closeoutReady && $routesClosed > 0
                ? ' · ' . $routesClosed . ' route' . ($routesClosed === 1 ? '' : 's') . ' closed'
                : ' and reconciled');
    } else {
        $deliverStage['ui_state'] = 'not_started';
        $deliverStage['summary'] = 'Delivery not started';
    }

    $stages[] = bakery_production_workflow_strip_stage($dispatchStage);
    $stages[] = bakery_production_workflow_strip_stage($deliverStage);
    return $stages;
}

/**
 * First four Daily Run stages for one delivery date (Demand → Plan → Produce → Pack).
 *
 * @return list<array{key:string,label:string,ui_state:string,summary:string,href:string,action_label:string}>
 */
function bakery_production_workflow_kitchen_stages(PDO $db, string $date): array
{
    return bakery_production_workflow_stages($db, $date, false);
}

/**
 * Full six-stage flow from Demand through Customer Delivery for Production Management hubs.
 *
 * @return list<array{key:string,label:string,ui_state:string,summary:string,href:string,action_label:string}>
 */
function bakery_production_workflow_full_stages(PDO $db, string $date): array
{
    return bakery_production_workflow_stages($db, $date, true);
}

/**
 * @param list<array{key:string,label:string,ui_state:string,summary:string,href:string,action_label?:string}> $stages
 * @param array{current?:string, compact?:bool, title?:string, lead?:string} $options
 */
function bakery_production_workflow_strip_html(array $stages, array $options = []): string
{
    if ($stages === []) {
        return '';
    }
    $current = (string)($options['current'] ?? '');
    $compact = !empty($options['compact']);
    $title = (string)($options['title'] ?? (function_exists('bakery_t') ? bakery_t('production_workflow.title') : 'Kitchen day'));
    $lead = (string)($options['lead'] ?? (function_exists('bakery_t') ? bakery_t('production_workflow.lead') : ''));
    $aria = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $colsClass = count($stages) > 4 ? ' pw-strip--wide' : '';

    $html = '<section class="pw-strip' . ($compact ? ' pw-strip--compact' : '') . $colsClass . '" aria-label="' . $aria . '">';
    if ($title !== '') {
        $html .= '<div class="pw-strip__head"><strong>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</strong>';
        if ($lead !== '') {
            $html .= '<span>' . htmlspecialchars($lead, ENT_QUOTES, 'UTF-8') . '</span>';
        }
        $html .= '</div>';
    }
    $html .= '<ol class="pw-strip__list">';
    foreach ($stages as $stage) {
        $key = (string)$stage['key'];
        $state = (string)$stage['ui_state'];
        $isCurrent = $current !== '' && $current === $key;
        $href = trim((string)$stage['href']);
        $label = (string)$stage['label'];
        $summary = (string)$stage['summary'];
        $classes = 'pw-strip__step pw-strip__step--' . preg_replace('/[^a-z0-9_-]+/i', '', $state);
        if ($isCurrent) {
            $classes .= ' is-current';
        }
        $inner = '<span class="pw-strip__label">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
        if (!$compact && $summary !== '') {
            $inner .= '<span class="pw-strip__summary">' . htmlspecialchars($summary, ENT_QUOTES, 'UTF-8') . '</span>';
        }
        $html .= '<li class="' . htmlspecialchars($classes, ENT_QUOTES, 'UTF-8') . '">';
        if ($href !== '' && !$isCurrent) {
            $html .= '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $inner . '</a>';
        } else {
            $html .= '<div>' . $inner . '</div>';
        }
        $html .= '</li>';
    }
    $html .= '</ol></section>';
    return $html;
}

/**
 * Shared CSS for the kitchen workflow strip (inline once per page).
 */
function bakery_production_workflow_strip_css(): string
{
    static $printed = false;
    if ($printed) {
        return '';
    }
    $printed = true;
    return <<<'CSS'
<style>
.pw-strip{margin:0 0 16px;padding:14px 16px;border:1px solid #eadfcb;border-radius:12px;background:linear-gradient(180deg,#f6fbf9 0%,#ebf7f0 100%)}
.pw-strip__head{display:flex;flex-wrap:wrap;gap:8px 16px;align-items:baseline;margin:0 0 10px}
.pw-strip__head strong{color:#4c3326;font-size:.95rem}
.pw-strip__head span{color:#75685c;font-size:.85rem}
.pw-strip__list{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px}
.pw-strip--wide .pw-strip__list{grid-template-columns:repeat(6,minmax(0,1fr))}
.pw-strip__step{border:1px solid #dad4d0;border-radius:10px;background:#fff;min-width:0}
.pw-strip__step>a,.pw-strip__step>div{display:flex;flex-direction:column;gap:4px;padding:10px 12px;text-decoration:none;color:inherit;min-height:100%;box-sizing:border-box}
.pw-strip__step>a:hover{background:#f3faf6}
.pw-strip__label{font-weight:700;font-size:.86rem;color:#54382a}
.pw-strip__summary{font-size:.75rem;line-height:1.35;color:#796c5f}
.pw-strip__step.is-current{border-color:#2f7a52;box-shadow:0 0 0 2px rgba(47, 122, 82, .18)}
.pw-strip__step--complete{border-color:#8eceac;background:#f1faf5}
.pw-strip__step--needs_attention,.pw-strip__step--in_progress{border-color:#e8b08a;background:#fffae8}
.pw-strip__step--not_started{border-color:#dbd5d1}
.pw-strip__step--unavailable,.pw-strip__step--empty{opacity:.78}
.pw-strip--compact .pw-strip__summary{display:none}
.pw-strip--compact .pw-strip__step>a,.pw-strip--compact .pw-strip__step>div{padding:8px 10px}
@media (max-width:1120px){.pw-strip--wide .pw-strip__list{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media (max-width:900px){.pw-strip__list{grid-template-columns:1fr 1fr}}
@media (max-width:560px){.pw-strip__list,.pw-strip--wide .pw-strip__list{grid-template-columns:1fr}}
</style>
CSS;
}
