<?php
/**
 * Planning Console, part 6 of 16: 4.4 Cell resolver and lock.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.4 Cell resolver and lock
 * --------------------------------------------------------------------- */

/** Pure. Dated beats standing for this customer and date. */
function bakery_planning_cell(array $in): array
{
    $customer = $in['customer'] ?? [];
    $cid = (int)($customer['id'] ?? 0);
    $isActive = (int)($customer['is_active'] ?? 1) === 1;
    $date = (string)$in['date'];
    $dow = (int)($in['dow'] ?? bakery_planning_dow($date));
    $today = (string)$in['today'];
    $horizonEnd = (string)($in['horizon_end'] ?? $today);
    // Past the horizon, or on a horizon date the generator has not filled yet, a missing
    // order is expected: the cell is the standing forecast, never an attention state.
    $forecastOnly = $date >= $today && ($date > $horizonEnd || !empty($in['not_generated']));
    $standingQty = [];
    foreach (($in['standing_qty'] ?? []) as $pid => $q) {
        if ((int)$q > 0) {
            $standingQty[(int)$pid] = (int)$q;
        }
    }
    $standingPcs = array_sum($standingQty);
    $srd = (isset($in['standing_route_driver']) && $in['standing_route_driver'] !== null) ? (int)$in['standing_route_driver'] : null;
    $order = (isset($in['order']) && is_array($in['order'])) ? $in['order'] : null;
    $lines = is_array($in['lines'] ?? null) ? $in['lines'] : [];
    $abs = is_array($in['absence'] ?? null) ? $in['absence'] : [];
    $skip = !empty($abs['skip']);
    $paused = !empty($abs['range']) || !empty($abs['week']);
    $photo = is_array($in['photo_day'] ?? null) ? $in['photo_day'] : null;
    $fillBlocked = $order !== null && (int)($order['standing_fill_blocked'] ?? 0) === 1;

    $c = bakery_demand_review_empty_customer([
        'customer_id' => $cid,
        'customer_name' => (string)($customer['name'] ?? ''),
        'zone' => (string)($customer['zone_label'] ?? ''),
        'zone_label' => (string)($customer['zone_label'] ?? ''),
    ]);
    $c['has_standing'] = $standingPcs > 0;
    $c['has_daily'] = $order !== null;
    $c['standing_fill_blocked'] = $fillBlocked ? 1 : 0;
    $c['paused'] = $paused;
    $c['customer_skipped'] = $skip;
    $c['on_standing_route'] = $srd !== null;
    $c['special_units'] = 0;
    $lineMap = [];
    if ($c['has_standing']) {
        foreach ($standingQty as $pid => $q) {
            $lineMap[$pid] = ['standing_qty' => $q, 'daily_qty' => null, 'unit_price' => null, 'line_total' => null];
        }
    }
    if ($order !== null) {
        foreach ($lines as $line) {
            $pid = (int)$line['product_id'];
            if (!isset($lineMap[$pid])) {
                $lineMap[$pid] = ['standing_qty' => null, 'daily_qty' => null, 'unit_price' => null, 'line_total' => null];
            }
            $lineMap[$pid]['daily_qty'] = (int)($lineMap[$pid]['daily_qty'] ?? 0) + (int)$line['quantity'];
            $lineMap[$pid]['unit_price'] = $line['unit_price'] ?? null;
            if (array_key_exists('line_total', $line) && $line['line_total'] !== null) {
                $lineMap[$pid]['line_total'] = (float)($lineMap[$pid]['line_total'] ?? 0) + (float)$line['line_total'];
            }
        }
    }
    $c['line_map'] = $lineMap;
    $base = bakery_demand_review_classify_customer($c);

    $datedPcs = $order !== null ? (int)($order['pcs'] ?? 0) : null;
    $assignmentId = ($order !== null && ($order['assignment_id'] ?? null) !== null) ? (int)$order['assignment_id'] : null;
    $driverId = null;
    $ghostDriverId = null;
    if ($assignmentId !== null) {
        $driverId = ($order['driver_id'] ?? null) !== null ? (int)$order['driver_id'] : null;
    } elseif ($order === null) {
        $driverId = $srd;
    } else {
        $ghostDriverId = $srd;
    }
    $effQty = $order !== null ? (int)$datedPcs : $standingPcs;
    $carryId = ($order !== null && ($order['carry_id'] ?? null) !== null) ? (int)$order['carry_id'] : null;
    $removalId = ($order !== null && ($order['removal_id'] ?? null) !== null) ? (int)$order['removal_id'] : null;

    if (!$isActive && ($date >= $today || $order === null)) {
        // An inactive customer with no order on a past date had no delivery. Its old
        // standing pieces are not a quantity for that day.
        $state = $date >= $today ? 'inactive' : 'none';
        if ($order === null) {
            $effQty = 0;
            $driverId = null;
        }
    } elseif ($skip || ($paused && $order === null) || ($fillBlocked && (int)$datedPcs === 0)) {
        $state = 'skipped';
    } elseif ($order === null && $forecastOnly) {
        if ($standingPcs > 0) {
            $state = 'forecast';
        } else {
            // An on-demand route stop with nothing expected yet: neutral, the driver as a ghost.
            $state = 'none';
            $ghostDriverId = $driverId;
            $driverId = null;
            $effQty = 0;
        }
    } elseif ($order === null && $date < $today && $standingPcs > 0 && $srd === null) {
        // No order and no standing driver on a past date: nobody was expected to deliver.
        $state = 'none';
        $effQty = 0;
    } elseif ($removalId !== null && (int)$datedPcs > 0 && $assignmentId === null) {
        $state = 'removed_open';
    } elseif ($carryId !== null) {
        $state = 'carry';
    } elseif ($order !== null && $effQty > 0 && $driverId === null) {
        // A real order with pieces and no driver. With no order there is nothing to route.
        // One made ahead of generation (after the horizon, or on a horizon date not built
        // yet) routes to its standing driver when generation reaches the date: planned.
        $state = ($forecastOnly && $srd !== null) ? 'planned' : 'unrouted';
    } elseif ($base === 'missing_daily' && $date >= $today && $date <= $horizonEnd) {
        $state = 'missing';
    } elseif ($base === 'missing_daily' && $date > $horizonEnd) {
        $state = 'forecast';
    } elseif ($base === 'missing_daily' && $date < $today) {
        $state = 'not_recorded';
    } elseif ($base === 'changed' || $base === 'one_off') {
        $state = $base;
    } elseif ($driverId !== null && $effQty === 0) {
        $state = 'route_empty';
    } elseif ($order === null && $standingPcs === 0 && $driverId === null) {
        $state = 'none';
    } elseif ($base === 'empty_daily') {
        // An order with no billable line. With pieces and a driver it is an unpriced order, not a match.
        $state = 'empty';
    } else {
        $state = 'matches';
    }

    $outcome = null;
    $visit = null;
    $visitKey = null;
    if ($date < $today && $assignmentId !== null) {
        $status = (string)($order['delivery_status'] ?? 'pending');
        if ($status === 'delivered' || bakery_planning_order_confirmed($order)) {
            $outcome = 'delivered';
            $visit = 'delivered';
        } elseif ($status === 'failed') {
            $outcome = 'failed';
            $visit = 'failed';
        } else {
            $nAll = (int)($photo['n'] ?? 0);
            $nAfter = (int)($photo['n_after'] ?? 0);
            $hasArrival = array_key_exists('n_before', $photo ?? []) ? (int)$photo['n_before'] > 0 : $nAll > $nAfter;
            $hasPod = array_key_exists('n_pod', $photo ?? []) ? (int)$photo['n_pod'] > 0 : $nAfter > 0;
            $visit = bakery_route_stop_visit_state($status, $hasArrival, $hasPod);
            if ($visit === 'arrived_not_closed') {
                $outcome = 'arrived_not_closed';
            } else {
                $outcome = 'not_recorded';
                if (in_array($state, ['matches', 'changed', 'one_off', 'route_empty', 'empty'], true)) {
                    $state = 'not_recorded';
                }
            }
        }
        $visitKey = bakery_route_summary_visit_status_key($visit);
    }

    $removal = null;
    if ($removalId !== null) {
        $removal = [
            'by_name' => $order['removed_by_name'] ?? null,
            'bot' => !empty($order['removed_by_bot']),
        ];
    }
    $drivers = is_array($in['drivers'] ?? null) ? $in['drivers'] : [];
    $driverName = static function (?int $id) use ($drivers): ?string {
        if ($id === null) {
            return null;
        }
        $d = $drivers[$id] ?? null;
        if (is_array($d)) {
            return (string)($d['name'] ?? ('#' . $id));
        }
        return is_string($d) ? $d : ('#' . $id);
    };

    $cell = [
        'customer_id' => $cid,
        'customer_name' => (string)($customer['name'] ?? ''),
        'date' => $date,
        'today' => $today,
        'dow' => $dow,
        'state' => $state,
        'base' => $base,
        'outcome' => $outcome,
        'visit_key' => $visitKey,
        'driver_id' => $driverId,
        'driver_name' => $driverName($driverId),
        'ghost_driver_id' => $ghostDriverId,
        'ghost_driver_name' => $driverName($ghostDriverId),
        'standing_pcs' => $standingPcs,
        'dated_pcs' => $datedPcs,
        'eff_qty' => $effQty,
        'order_id' => $order !== null ? (int)$order['id'] : null,
        'assignment_id' => $assignmentId,
        'order_status' => $order['status'] ?? null,
        'assignment_status' => $assignmentId !== null ? ($order['delivery_status'] ?? null) : null,
        'n_lines' => $order !== null ? (int)($order['n_lines'] ?? count($lines)) : 0,
        'fill_blocked' => $fillBlocked,
        'carry_id' => $carryId,
        'carry_source' => $carryId !== null ? ($order['carry_source_date'] ?? null) : null,
        'removal' => $removal,
        'skip' => $skip,
        'paused' => $paused,
        'forecast_only' => $forecastOnly,
        'marks' => [
            'photo' => $photo !== null && (int)($photo['n'] ?? 0) > 0,
            'confirmed' => $order !== null && bakery_planning_order_confirmed($order),
            // The real count, so the mark can say how many lines have no price.
            'unpriced' => $order !== null ? (int)($order['unpriced_lines'] ?? 0) : 0,
            'paused' => $paused,
            // Standing pieces ahead with no standing driver: a neutral note, not an order.
            'no_route' => $order === null && $isActive && $date >= $today && $standingPcs > 0 && $srd === null
                && in_array($state, ['forecast', 'missing'], true),
        ],
    ];
    $cell['attention'] = in_array($state, ['removed_open', 'carry', 'unrouted', 'missing', 'not_recorded', 'changed', 'route_empty'], true)
        || $outcome === 'failed';
    $cell['lock'] = bakery_planning_lock($cell, $customer, $today);
    $cell['editable'] = $cell['lock'] === null;
    return $cell;
}

/** First matching lock key, or null. Dated writers are offered only for tomorrow onward. */
function bakery_planning_lock(array $cell, array $customer, string $today): ?string
{
    if ((int)($customer['is_active'] ?? 1) !== 1) {
        return 'lock_inactive';
    }
    $date = (string)($cell['date'] ?? '');
    if ($date < $today) {
        return 'lock_past';
    }
    if ($date === $today) {
        return 'lock_today';
    }
    if (($cell['carry_id'] ?? null) !== null) {
        return 'lock_carry';
    }
    // An order that is out or delivered stays locked even when a skip or pause covers its day.
    if (($cell['order_id'] ?? null) !== null
        && bakery_demand_review_is_advanced_status($cell['order_status'] ?? null, $cell['assignment_status'] ?? null)) {
        return 'lock_advanced';
    }
    if (!empty($cell['skip'])) {
        return 'lock_skipped';
    }
    if (!empty($cell['paused'])) {
        return 'lock_paused';
    }
    return null;
}

