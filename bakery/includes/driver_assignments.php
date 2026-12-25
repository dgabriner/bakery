<?php
/**
 * Canonical driver assignment mutations — shared by Driver Assignment and Daily Run.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/operational_timeline.php';
require_once __DIR__ . '/sfb_origin.php';
require_once __DIR__ . '/daily_order_generation.php';
require_once __DIR__ . '/order_goods.php';
require_once __DIR__ . '/standing_route_analysis.php';
require_once __DIR__ . '/customer_order_mutations.php';

/**
 * Reject malformed delivery dates before they reach a query or strtotime().
 */
function bakery_driver_validate_delivery_date(string $deliveryDate): string
{
    $date = DateTime::createFromFormat('!Y-m-d', $deliveryDate);
    if (!$date || $date->format('Y-m-d') !== $deliveryDate) {
        throw new RuntimeException('Invalid delivery date');
    }
    return $deliveryDate;
}

/**
 * Assign one or more orders to a driver (append or replace mode).
 *
 * @param list<array{daily_order_id:int, route_order?:int, scheduled_delivery_time?:?string}> $assignments
 * @return array{stop_count:int, mode:string, driver_name:string}
 */
/**
 * The one dated-route writer for a driver's stops.
 *
 * Options:
 * - expect_unassigned (append): refuse when an active driver already holds
 *   one of the orders. The unrouted list uses this so a stale screen never
 *   takes a store off someone else's route.
 * - seen_order_ids (replace): the stops the editor loaded. Refuse when the
 *   route now holds a stop the editor never saw, instead of deleting it.
 *
 * Reorder only orders stops already on this driver's route. Submitted ids on
 * another driver's route, or on no route, are left where they are and
 * returned in stale_order_ids.
 *
 * Only an order that lands on a route here for the first time gets a
 * removed-for-the-day zero refilled. A reorder or a move between drivers
 * never changes quantities.
 *
 * @param array{expect_unassigned?:bool, seen_order_ids?:list<int>} $options
 */
function bakery_driver_assign_orders(
    PDO $db,
    int $driverId,
    string $deliveryDate,
    array $assignments,
    string $mode = 'replace',
    array $options = []
): array {
    bakery_require_role(['administrator', 'manager']);
    $deliveryDate = bakery_driver_validate_delivery_date($deliveryDate);

    if (!in_array($mode, ['replace', 'append', 'reorder'], true)) {
        $mode = 'replace';
    }
    if ($mode === 'append' && $assignments === []) {
        throw new RuntimeException('No assignments provided');
    }

    $driverRow = bakery_get_driver_by_id($db, $driverId);
    if (!$driverRow) {
        throw new RuntimeException("Driver ID {$driverId} does not exist");
    }
    if ((int)($driverRow['archived'] ?? 0) === 1) {
        throw new RuntimeException('Cannot assign orders to an archived driver');
    }

    $normalized = [];
    $seenOrderIds = [];
    foreach ($assignments as $assignment) {
        $dailyOrderId = (int)($assignment['daily_order_id'] ?? 0);
        if ($dailyOrderId <= 0) {
            continue;
        }
        if (isset($seenOrderIds[$dailyOrderId])) {
            throw new RuntimeException("Order {$dailyOrderId} was submitted more than once");
        }
        $seenOrderIds[$dailyOrderId] = true;
        $routeOrder = (int)($assignment['route_order'] ?? 0);
        $normalized[] = [
            'daily_order_id' => $dailyOrderId,
            'route_order' => $routeOrder > 0 ? $routeOrder : count($normalized) + 1,
            'scheduled_delivery_time' => ($assignment['scheduled_delivery_time'] ?? null) ?: null,
            'input_order' => count($normalized),
        ];
    }

    if ($mode === 'replace' && count($normalized) > 1) {
        usort($normalized, static function (array $a, array $b): int {
            $routeCompare = $a['route_order'] <=> $b['route_order'];
            return $routeCompare !== 0 ? $routeCompare : ($a['input_order'] <=> $b['input_order']);
        });
        foreach ($normalized as $index => &$assignment) {
            $assignment['route_order'] = $index + 1;
        }
        unset($assignment);
    }

    if ($mode === 'append' && $normalized === []) {
        throw new RuntimeException('No valid orders to assign');
    }
    if ($mode === 'reorder' && $normalized === []) {
        throw new RuntimeException('No assignments provided');
    }

    bakery_dated_route_removals_ready($db);
    bakery_dated_route_removal_log_ready($db);

    if ($normalized !== []) {
        $orderIds = array_column($normalized, 'daily_order_id');
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $orderStmt = $db->prepare("SELECT id, order_date FROM daily_orders WHERE id IN ($placeholders)");
        $orderStmt->execute($orderIds);
        $validOrderIds = [];
        foreach ($orderStmt->fetchAll(PDO::FETCH_ASSOC) as $orderRow) {
            if ((string)$orderRow['order_date'] !== $deliveryDate) {
                throw new RuntimeException('Every assigned order must belong to the selected delivery date');
            }
            $validOrderIds[(int)$orderRow['id']] = true;
        }
        if (count($validOrderIds) !== count($normalized)) {
            throw new RuntimeException('One or more daily orders do not exist');
        }
    }

    $staleOrderIds = [];
    // Read before the transaction (see bakery_driver_transfer_assignments):
    // decisions are only made from reads taken after the locks.
    $holderIds = [];
    if ($normalized !== []) {
        $holderPlaceholders = implode(',', array_fill(0, count($normalized), '?'));
        $holderStmt = $db->prepare(
            "SELECT DISTINCT driver_id FROM daily_order_assignments
             WHERE daily_order_id IN ($holderPlaceholders) AND delivery_date = ?"
        );
        $holderStmt->execute(array_merge(array_column($normalized, 'daily_order_id'), [$deliveryDate]));
        $holderIds = array_map('intval', $holderStmt->fetchAll(PDO::FETCH_COLUMN));
    }
    $db->beginTransaction();
    try {
        // Queue behind other writes to these routes (lowest driver first),
        // then lock the orders, before any assignment row is locked.
        bakery_driver_route_mutex($db, array_merge([$driverId], $holderIds));
        bakery_driver_lock_orders($db, array_column($normalized, 'daily_order_id'));
        $insertStmt = $db->prepare('
            INSERT INTO daily_order_assignments (
                daily_order_id, driver_id, delivery_date, route_order,
                scheduled_delivery_time, delivery_status
            ) VALUES (?, ?, ?, ?, ?, \'pending\')
        ');

        $targetExistingStmt = $db->prepare('
            SELECT id, daily_order_id, delivery_status, route_order, scheduled_delivery_time
            FROM daily_order_assignments
            WHERE driver_id = ? AND delivery_date = ?
            FOR UPDATE
        ');
        $targetExistingStmt->execute([$driverId, $deliveryDate]);
        $targetExisting = $targetExistingStmt->fetchAll(PDO::FETCH_ASSOC);
        $targetExistingByOrder = [];
        foreach ($targetExisting as $row) {
            $targetExistingByOrder[(int)$row['daily_order_id']] = $row;
        }

        if ($mode === 'reorder') {
            // A reorder never moves a stop between drivers. An id that is no
            // longer on this route came from a stale screen: leave it alone.
            $kept = [];
            foreach ($normalized as $assignment) {
                if (isset($targetExistingByOrder[(int)$assignment['daily_order_id']])) {
                    $kept[] = $assignment;
                } else {
                    $staleOrderIds[] = (int)$assignment['daily_order_id'];
                }
            }
            $normalized = $kept;
            if ($normalized === []) {
                throw new RuntimeException(bakery_driver_route_changed_message());
            }
        }

        $submittedIds = array_column($normalized, 'daily_order_id');
        $submittedLookup = array_fill_keys($submittedIds, true);
        $lockedStatuses = ['delivered', 'in_transit'];
        $seenLookup = null;
        if ($mode === 'replace') {
            if (array_key_exists('seen_order_ids', $options) && is_array($options['seen_order_ids'])) {
                $seenLookup = array_fill_keys(array_map('intval', $options['seen_order_ids']), true);
                foreach ($targetExistingByOrder as $orderId => $row) {
                    if (!isset($submittedLookup[$orderId]) && !isset($seenLookup[$orderId])) {
                        throw new RuntimeException(bakery_driver_route_changed_message());
                    }
                }
            }
            foreach ($targetExistingByOrder as $orderId => $row) {
                if (!isset($submittedLookup[$orderId]) && in_array((string)$row['delivery_status'], $lockedStatuses, true)) {
                    throw new RuntimeException('Completed or in-transit stops cannot be removed from a route');
                }
            }
        }

        $sourceDriverIds = [];
        $otherAssignments = [];
        if ($submittedIds !== []) {
            $placeholders = implode(',', array_fill(0, count($submittedIds), '?'));
            $otherStmt = $db->prepare("
                SELECT id, daily_order_id, driver_id, delivery_status
                FROM daily_order_assignments
                WHERE daily_order_id IN ($placeholders) AND delivery_date = ? AND driver_id <> ?
                FOR UPDATE
            ");
            $otherStmt->execute([...$submittedIds, $deliveryDate, $driverId]);
            $otherAssignments = $otherStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($otherAssignments as $row) {
                if (in_array((string)$row['delivery_status'], $lockedStatuses, true)) {
                    throw new RuntimeException('Completed or in-transit stops must stay with their current driver');
                }
                // The editor added this store from its unrouted list, or the
                // caller says it expects the store to be unrouted. A store the
                // editor showed on this route that is now on another route was
                // moved there since: leave it.
                $expectUnrouted = !empty($options['expect_unassigned']) || $seenLookup !== null;
                if ($expectUnrouted) {
                    $holder = bakery_get_driver_by_id($db, (int)$row['driver_id']);
                    if (is_array($holder) && (int)($holder['archived'] ?? 0) !== 1) {
                        throw new RuntimeException(bakery_driver_route_changed_message(
                            (string)($holder['name'] ?? '')
                        ));
                    }
                }
                $sourceDriverIds[(int)$row['driver_id']] = true;
            }
            if ($otherAssignments !== []) {
                $otherIds = array_map('intval', array_column($otherAssignments, 'id'));
                $deletePlaceholders = implode(',', array_fill(0, count($otherIds), '?'));
                $db->prepare("DELETE FROM daily_order_assignments WHERE id IN ($deletePlaceholders)")
                    ->execute($otherIds);
            }
        }

        $movedFromOther = $otherAssignments;

        // Refill a removed-for-the-day zero only when the order lands on a
        // route for the first time. Moving or reordering a stop that is
        // already routed must not change what the bakery makes.
        $alreadyRoutedLookup = $targetExistingByOrder;
        foreach ($otherAssignments as $row) {
            $alreadyRoutedLookup[(int)$row['daily_order_id']] = true;
        }
        foreach ($normalized as $assignment) {
            $orderId = (int)$assignment['daily_order_id'];
            if (!isset($alreadyRoutedLookup[$orderId])) {
                bakery_route_stop_restore_removed_day($db, $orderId);
            }
        }

        $updateLegacyDriverStmt = $db->prepare('UPDATE daily_orders SET driver_id = ? WHERE id = ?');
        $removedOrderIds = [];

        if ($mode === 'append') {
            $maxStmt = $db->prepare('
                SELECT COALESCE(MAX(route_order), 0)
                FROM daily_order_assignments
                WHERE driver_id = ? AND delivery_date = ?
                FOR UPDATE
            ');
            $maxStmt->execute([$driverId, $deliveryDate]);
            $nextRouteOrder = (int)$maxStmt->fetchColumn() + 1;

            $added = 0;
            foreach ($normalized as $assignment) {
                $dailyOrderId = (int)$assignment['daily_order_id'];
                if (isset($targetExistingByOrder[$dailyOrderId])) {
                    continue;
                }
                $insertStmt->execute([
                    $dailyOrderId,
                    $driverId,
                    $deliveryDate,
                    $nextRouteOrder,
                    $assignment['scheduled_delivery_time'] ?? null,
                ]);
                $updateLegacyDriverStmt->execute([$driverId, $dailyOrderId]);
                $nextRouteOrder++;
                $added++;
            }
            $stopCount = $added;
        } elseif ($mode === 'reorder') {
            $omitted = [];
            foreach ($targetExistingByOrder as $orderId => $row) {
                if (!isset($submittedLookup[$orderId])) {
                    $omitted[] = $row;
                }
            }
            usort($omitted, static function (array $a, array $b): int {
                $routeCompare = ((int)($a['route_order'] ?? 0)) <=> ((int)($b['route_order'] ?? 0));
                return $routeCompare !== 0 ? $routeCompare : ((int)$a['id'] <=> (int)$b['id']);
            });

            $db->prepare('
                UPDATE daily_order_assignments
                SET route_order = -id
                WHERE driver_id = ? AND delivery_date = ?
            ')->execute([$driverId, $deliveryDate]);

            $updateExistingStmt = $db->prepare('
                UPDATE daily_order_assignments
                SET route_order = ?, scheduled_delivery_time = ?
                WHERE id = ?
            ');
            $updateOrderOnlyStmt = $db->prepare('
                UPDATE daily_order_assignments
                SET route_order = ?
                WHERE id = ?
            ');
            $position = 1;
            foreach ($normalized as $assignment) {
                $dailyOrderId = (int)$assignment['daily_order_id'];
                if (isset($targetExistingByOrder[$dailyOrderId])) {
                    $updateExistingStmt->execute([
                        $position,
                        $assignment['scheduled_delivery_time'],
                        (int)$targetExistingByOrder[$dailyOrderId]['id'],
                    ]);
                } else {
                    $insertStmt->execute([
                        $dailyOrderId,
                        $driverId,
                        $deliveryDate,
                        $position,
                        $assignment['scheduled_delivery_time'],
                    ]);
                }
                $updateLegacyDriverStmt->execute([$driverId, $dailyOrderId]);
                $position++;
            }
            foreach ($omitted as $row) {
                $updateOrderOnlyStmt->execute([$position, (int)$row['id']]);
                $position++;
            }
            $stopCount = $position - 1;
        } else {
            // Free the positive route positions before applying a reorder.
            // Migration 047 enforces one position per driver/date, so swaps
            // must be written in two phases inside this transaction.
            $db->prepare('
                UPDATE daily_order_assignments
                SET route_order = -id
                WHERE driver_id = ? AND delivery_date = ?
            ')->execute([$driverId, $deliveryDate]);

            foreach ($targetExistingByOrder as $orderId => $row) {
                if (!isset($submittedLookup[$orderId])) {
                    $removedOrderIds[] = $orderId;
                    $db->prepare('DELETE FROM daily_order_assignments WHERE id = ?')->execute([(int)$row['id']]);
                }
            }

            $stopCount = 0;
            $updateExistingStmt = $db->prepare('
                UPDATE daily_order_assignments
                SET route_order = ?, scheduled_delivery_time = ?
                WHERE id = ?
            ');
            foreach ($normalized as $assignment) {
                $dailyOrderId = (int)$assignment['daily_order_id'];
                if (isset($targetExistingByOrder[$dailyOrderId])) {
                    $updateExistingStmt->execute([
                        (int)$assignment['route_order'],
                        $assignment['scheduled_delivery_time'],
                        (int)$targetExistingByOrder[$dailyOrderId]['id'],
                    ]);
                } else {
                    $insertStmt->execute([
                        $dailyOrderId,
                        $driverId,
                        $deliveryDate,
                        (int)$assignment['route_order'],
                        $assignment['scheduled_delivery_time'],
                    ]);
                }
                $updateLegacyDriverStmt->execute([$driverId, $dailyOrderId]);
                $stopCount++;
            }

            if ($removedOrderIds !== []) {
                $clearLegacyStmt = $db->prepare('
                    UPDATE daily_orders do
                    SET do.driver_id = NULL
                    WHERE do.id = ?
                      AND NOT EXISTS (
                          SELECT 1 FROM daily_order_assignments doa
                          WHERE doa.daily_order_id = do.id AND doa.delivery_date = ?
                      )
                ');
                foreach ($removedOrderIds as $orderId) {
                    $clearLegacyStmt->execute([$orderId, $deliveryDate]);
                }
            }
        }

        bakery_driver_renumber_route_orders($db, array_keys($sourceDriverIds), $deliveryDate);

        $movedOrderIds = array_map(
            static fn(array $row): int => (int)$row['daily_order_id'],
            $movedFromOther
        );
        $customerByOrder = bakery_dated_route_customers_for_orders($db, array_merge(
            array_map(static fn(array $assignment): int => (int)$assignment['daily_order_id'], $normalized),
            $removedOrderIds,
            $movedOrderIds
        ));
        foreach ($movedFromOther as $row) {
            bakery_dated_route_log_removal(
                $db,
                $deliveryDate,
                $customerByOrder[(int)$row['daily_order_id']] ?? 0,
                (int)$row['driver_id'],
                (int)$row['daily_order_id'],
                'moved_to_other_driver',
                'driver_assign_orders.move',
                false
            );
        }
        foreach ($removedOrderIds as $orderId) {
            bakery_dated_route_log_removal(
                $db,
                $deliveryDate,
                $customerByOrder[(int)$orderId] ?? 0,
                $driverId,
                (int)$orderId,
                'saved_route_omitted',
                'driver_assign_orders.replace',
                true
            );
        }
        foreach ($normalized as $assignment) {
            bakery_dated_route_removal_clear(
                $db,
                $deliveryDate,
                $customerByOrder[(int)$assignment['daily_order_id']] ?? 0
            );
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    $driverName = $driverRow['name'] ?? ('Driver #' . $driverId);
    if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_DRIVER_ROUTE_ASSIGNED')) {
        bakery_record_operational_event(
            $db,
            BAKERY_OP_DRIVER_ROUTE_ASSIGNED,
            ($mode === 'append' ? 'Added stops to ' : ($mode === 'reorder' ? 'Reordered route for ' : 'Assigned route for ')) . $driverName
                . ' on ' . date('M j, Y', strtotime($deliveryDate)),
            [
                'operational_date' => $deliveryDate,
                'driver_id' => $driverId,
                'metadata' => [
                    'mode' => $mode,
                    'stop_count' => $stopCount,
                    'source' => 'canonical_assign',
                ],
            ]
        );
    }

    return [
        'stop_count' => $stopCount,
        'mode' => $mode,
        'driver_name' => $driverName,
        'stale_order_ids' => $staleOrderIds,
    ];
}

/**
 * Shown when a route write finds the route no longer matches what the
 * screen showed. With a driver name, the store is already on that route.
 */
function bakery_driver_route_changed_message(string $holderName = ''): string
{
    if ($holderName !== '') {
        $key = 'driver_assignment.ui.already_on_route';
        $params = ['driver' => $holderName];
        $text = 'That store is already on ' . $holderName . '\'s route. The board was refreshed; move it from there if you still want to.';
    } else {
        $key = 'driver_assignment.ui.route_changed';
        $params = [];
        $text = 'This route changed on another screen. The board was refreshed; check it and try again.';
    }
    if (function_exists('bakery_t')) {
        $translated = bakery_t($key, $params);
        if ($translated !== '' && $translated !== $key) {
            return $translated;
        }
    }
    return $text;
}

/**
 * Remove one movable stop from a dated route and close the numbering gap.
 */
function bakery_driver_remove_assignment(
    PDO $db,
    int $dailyOrderId,
    int $driverId,
    string $deliveryDate
): bool {
    $deliveryDate = bakery_driver_assert_route_plan_edit($db, $driverId, $deliveryDate);
    if ($dailyOrderId <= 0 || $driverId <= 0) {
        throw new RuntimeException('Invalid route stop');
    }
    bakery_dated_route_removals_ready($db);
    bakery_dated_route_removal_log_ready($db);

    $db->beginTransaction();
    try {
        $stmt = $db->prepare('
            SELECT id, delivery_status
            FROM daily_order_assignments
            WHERE daily_order_id = ? AND driver_id = ? AND delivery_date = ?
            FOR UPDATE
        ');
        $stmt->execute([$dailyOrderId, $driverId, $deliveryDate]);
        $assignment = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$assignment) {
            throw new RuntimeException('Route stop not found');
        }
        if (in_array((string)$assignment['delivery_status'], ['delivered', 'in_transit'], true)) {
            throw new RuntimeException('Completed or in-transit stops cannot be removed');
        }

        $db->prepare('DELETE FROM daily_order_assignments WHERE id = ?')->execute([(int)$assignment['id']]);
        $customerStmt = $db->prepare('SELECT customer_id FROM daily_orders WHERE id = ?');
        $customerStmt->execute([$dailyOrderId]);
        bakery_dated_route_log_removal(
            $db,
            $deliveryDate,
            (int)$customerStmt->fetchColumn(),
            $driverId,
            $dailyOrderId,
            'driver_removed',
            'driver_remove_assignment',
            true
        );
        bakery_driver_renumber_route_orders($db, [$driverId], $deliveryDate);
        $db->prepare('
            UPDATE daily_orders do
            SET do.driver_id = NULL
            WHERE do.id = ?
              AND NOT EXISTS (
                  SELECT 1 FROM daily_order_assignments doa
                  WHERE doa.daily_order_id = do.id AND doa.delivery_date = ?
              )
        ')->execute([$dailyOrderId, $deliveryDate]);
        $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Store label for a standing stop that is missing from a dated route.
 *
 * @param array{customer_name?:string, customer_id?:int, route_order?:int|null} $stop
 */
function bakery_driver_assignment_missing_store_label(array $stop): string
{
    $name = trim((string)($stop['customer_name'] ?? ''));
    if ($name === '') {
        $name = '#' . (int)($stop['customer_id'] ?? 0);
    }
    $order = (int)($stop['route_order'] ?? 0);
    if ($order > 0) {
        return $name . ' (#' . $order . ')';
    }
    return $name;
}

/**
 * Button label such as "Restore 3 missing stops: Amigos (#9), Plaza (#11)".
 *
 * @param list<string> $storeLabels
 */
function bakery_driver_assignment_restore_label(int $count, array $storeLabels): string
{
    $stores = implode(', ', array_values(array_filter(
        array_map(static fn($label): string => trim((string)$label), $storeLabels),
        static fn(string $label): bool => $label !== ''
    )));
    if ($count === 1) {
        return bakery_t('driver_assignment.restore_missing_one', ['stores' => $stores]);
    }
    return bakery_t('driver_assignment.restore_missing_many', [
        'count' => $count,
        'stores' => $stores,
    ]);
}

/**
 * Confirm sentence that names every stop a Restore action will add back.
 *
 * @param list<string> $storeLabels
 */
function bakery_route_restore_confirm_message(array $storeLabels): string
{
    $stores = implode(', ', $storeLabels);
    if (count($storeLabels) === 1) {
        return bakery_t('driver_assignment.restore_confirm_one', ['stores' => $stores]);
    }
    return bakery_t('driver_assignment.restore_confirm_many', ['stores' => $stores]);
}

/**
 * Result sentence after Restore adds the named stops back.
 *
 * @param list<string> $storeLabels
 */
function bakery_route_restore_done_message(array $storeLabels, string $driverName): string
{
    $stores = implode(', ', $storeLabels);
    if (count($storeLabels) === 1) {
        return bakery_t('driver_assignment.restore_done_one', [
            'stores' => $stores,
            'driver' => $driverName,
        ]);
    }
    return bakery_t('driver_assignment.restore_done_many', [
        'stores' => $stores,
        'driver' => $driverName,
        'count' => count($storeLabels),
    ]);
}

/**
 * Latest driver prep removal for each store on a date.
 *
 * @return array<int, array{driver_name:string, removed_at:string, time_label:string, note:string}>
 */
function bakery_route_prep_removals_by_customer(PDO $db, string $date): array
{
    if (!table_exists($db, 'dated_route_removal_log')) {
        return [];
    }
    $stmt = $db->prepare(
        'SELECT l.customer_id, l.removed_at, COALESCE(d.name, \'\') AS driver_name
         FROM dated_route_removal_log l
         LEFT JOIN drivers d ON d.id = l.driver_id
         INNER JOIN (
             SELECT customer_id, MAX(id) AS max_id
             FROM dated_route_removal_log
             WHERE delivery_date = ? AND reason = ?
             GROUP BY customer_id
         ) latest ON latest.max_id = l.id
         WHERE l.delivery_date = ?'
    );
    $stmt->execute([$date, 'driver_removed', $date]);
    $notes = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $customerId = (int)$row['customer_id'];
        if ($customerId <= 0) {
            continue;
        }
        $removedAt = (string)($row['removed_at'] ?? '');
        $timeLabel = $removedAt !== '' ? date('g:i', strtotime($removedAt)) : '';
        $driverName = trim((string)($row['driver_name'] ?? ''));
        if ($driverName !== '' && $timeLabel !== '') {
            $note = bakery_driver_plan_text(
                'driver_assignment.restore_removed_at_prep',
                ['driver' => $driverName, 'time' => $timeLabel],
                'Removed at prep by :driver, :time'
            );
        } elseif ($timeLabel !== '') {
            $note = bakery_driver_plan_text(
                'driver_assignment.restore_removed_at_prep_unknown',
                ['time' => $timeLabel],
                'Removed at prep, :time'
            );
        } else {
            $note = '';
        }
        $notes[$customerId] = [
            'driver_name' => $driverName,
            'removed_at' => $removedAt,
            'time_label' => $timeLabel,
            'note' => $note,
        ];
    }
    return $notes;
}

/**
 * Customer ids that must not be restored or rebuilt onto a dated route.
 *
 * @return array<int,true>
 */
function bakery_route_blocked_customer_ids(PDO $db, string $date): array
{
    $blocked = [];
    $weekStart = bakery_week_start_monday($date);
    if (table_exists($db, 'standing_order_pauses')) {
        $stmt = $db->prepare('SELECT customer_id FROM standing_order_pauses WHERE week_start = ?');
        $stmt->execute([$weekStart]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $customerId) {
            $blocked[(int)$customerId] = true;
        }
    }
    if (table_exists($db, 'customer_delivery_skips')) {
        $stmt = $db->prepare('SELECT customer_id FROM customer_delivery_skips WHERE skip_date = ?');
        $stmt->execute([$date]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $customerId) {
            $blocked[(int)$customerId] = true;
        }
    }
    if (table_exists($db, 'customer_delivery_pauses')) {
        $stmt = $db->prepare(
            'SELECT customer_id FROM customer_delivery_pauses
             WHERE pause_start <= ? AND pause_end >= ?'
        );
        $stmt->execute([$date, $date]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $customerId) {
            $blocked[(int)$customerId] = true;
        }
    }
    return $blocked;
}

/**
 * Standing stops with no dated assignment yet.
 * A stop already routed to this driver or any other driver is not listed.
 * Inactive or archived stores, customer skips and pauses, and archived
 * drivers are left out. A driver prep removal stays listed and is labeled.
 *
 * @return list<array{
 *   driver_id:int,
 *   driver_name:string,
 *   stops:list<array{customer_id:int,customer_name:string,route_order:int,label:string}>,
 *   labels:list<string>,
 *   label:string,
 *   confirm:string
 * }>
 */
function bakery_route_missing_standing_by_driver(PDO $db, string $date): array
{
    if (!table_exists($db, 'standing_routes') || !table_exists($db, 'customers') || !table_exists($db, 'drivers')) {
        return [];
    }
    $date = bakery_driver_validate_delivery_date($date);
    $dayOfWeek = (int)date('N', strtotime($date));
    $driverActiveSql = '';
    if (function_exists('bakery_drivers_support_archive_column') && bakery_drivers_support_archive_column($db)) {
        $driverActiveSql = ' AND COALESCE(d.archived, 0) = 0';
    }
    $customerArchiveSql = '';
    if (function_exists('bakery_customer_not_archived_sql')) {
        $notArchived = bakery_customer_not_archived_sql($db, 'c');
        if ($notArchived !== '') {
            $customerArchiveSql = ' AND ' . $notArchived;
        }
    }
    $stmt = $db->prepare(
        'SELECT sr.customer_id, sr.driver_id, sr.route_order, c.name AS customer_name, d.name AS driver_name
         FROM standing_routes sr
         JOIN customers c ON c.id = sr.customer_id AND c.is_active = 1
         ' . bakery_sfb_ops_origin_clause('c', $db) . '
         JOIN drivers d ON d.id = sr.driver_id
         WHERE CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END = ?
         ' . $driverActiveSql . '
         ' . $customerArchiveSql . '
         ORDER BY d.name, COALESCE(sr.route_order, 2147483647), c.name'
    );
    $stmt->execute([$dayOfWeek]);
    $standing = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $blockedCustomerIds = bakery_route_blocked_customer_ids($db, $date);
    $prepRemovals = bakery_route_prep_removals_by_customer($db, $date);

    $assignedDriverByCustomer = [];
    if (table_exists($db, 'daily_orders') && table_exists($db, 'daily_order_assignments')) {
        $assignedStmt = $db->prepare(
            'SELECT do.customer_id, doa.driver_id
             FROM daily_orders do
             JOIN daily_order_assignments doa
               ON doa.daily_order_id = do.id AND doa.delivery_date = do.order_date
             WHERE do.order_date = ?'
        );
        $assignedStmt->execute([$date]);
        foreach ($assignedStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $assignedDriverByCustomer[(int)$row['customer_id']] = (int)$row['driver_id'];
        }
    }

    $groups = [];
    foreach ($standing as $route) {
        $driverId = (int)$route['driver_id'];
        $customerId = (int)$route['customer_id'];
        if ($driverId <= 0 || $customerId <= 0) {
            continue;
        }
        if (isset($blockedCustomerIds[$customerId])) {
            continue;
        }
        if ((int)($assignedDriverByCustomer[$customerId] ?? 0) > 0) {
            continue;
        }
        if (!isset($groups[$driverId])) {
            $groups[$driverId] = [
                'driver_id' => $driverId,
                'driver_name' => (string)($route['driver_name'] ?? ''),
                'stops' => [],
                'labels' => [],
            ];
        }
        $label = bakery_driver_assignment_missing_store_label($route);
        $prep = $prepRemovals[$customerId] ?? null;
        $removalNote = is_array($prep) ? (string)($prep['note'] ?? '') : '';
        if ($removalNote !== '') {
            $label .= ' · ' . $removalNote;
        }
        $groups[$driverId]['stops'][] = [
            'customer_id' => $customerId,
            'customer_name' => (string)($route['customer_name'] ?? ''),
            'route_order' => (int)($route['route_order'] ?? 0),
            'label' => $label,
            'removal_note' => $removalNote,
            'removed_by' => is_array($prep) ? (string)($prep['driver_name'] ?? '') : '',
            'removed_at' => is_array($prep) ? (string)($prep['removed_at'] ?? '') : '',
        ];
        $groups[$driverId]['labels'][] = $label;
    }

    $result = [];
    foreach ($groups as $group) {
        $labels = $group['labels'];
        $group['label'] = bakery_driver_assignment_restore_label(count($labels), $labels);
        $group['confirm'] = bakery_route_restore_confirm_message($labels);
        $result[] = $group;
    }
    return $result;
}

/**
 * Submit buttons whose label and confirm both name the stores.
 *
 * @param list<array{driver_id:int,label:string,confirm:string}> $groups
 * @param array<string,scalar> $hidden
 */
function bakery_route_restore_render_forms(array $groups, array $hidden, string $buttonClass = 'route-restore-btn'): void
{
    foreach ($groups as $group) {
        $confirm = (string)($group['confirm'] ?? '');
        $label = (string)($group['label'] ?? '');
        if ($confirm === '' || $label === '') {
            continue;
        }
        echo '<form method="post" class="route-restore-form" data-confirm="'
            . htmlspecialchars($confirm, ENT_QUOTES, 'UTF-8')
            . '" onsubmit="return confirm(this.getAttribute(\'data-confirm\'));">';
        if (function_exists('bakery_csrf_field')) {
            echo bakery_csrf_field();
        }
        foreach ($hidden as $name => $value) {
            echo '<input type="hidden" name="' . htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8')
                . '" value="' . htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') . '">';
        }
        echo '<input type="hidden" name="driver_id" value="' . (int)$group['driver_id'] . '">';
        echo '<button type="submit" class="' . htmlspecialchars($buttonClass, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</button>';
        echo '</form>';
    }
}

/**
 * Customer ids carried onto this date and still active.
 *
 * @return array<int,true>
 */
function bakery_route_carried_customer_ids(PDO $db, string $date): array
{
    if (!table_exists($db, 'route_carry_forwards')) {
        return [];
    }
    $stmt = $db->prepare(
        "SELECT customer_id FROM route_carry_forwards
         WHERE target_date = ? AND outcome = 'carried' AND status = 'active'"
    );
    $stmt->execute([$date]);
    $ids = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $customerId) {
        $ids[(int)$customerId] = true;
    }
    return $ids;
}

/**
 * Build dated route from standing routes — ensures daily orders exist and assigns drivers.
 *
 * One-off stops, carried stops, and removal tombstones survive the rebuild.
 * Archived drivers never receive a rebuilt stop; those orders stay unassigned.
 * A route that has already started is refused, because rewriting it in one
 * step would drop delivery progress.
 *
 * @return array{stop_count:int, assignments:list<array<string,mixed>>}
 */
function bakery_driver_assign_from_standing_routes(PDO $db, string $deliveryDate): array
{
    bakery_require_role(['administrator', 'manager']);
    $deliveryDate = bakery_driver_validate_delivery_date($deliveryDate);

    if (!table_exists($db, 'standing_routes')) {
        throw new RuntimeException('Standing routes are not configured');
    }

    $progressStmt = $db->prepare(
        "SELECT COUNT(*)
         FROM daily_order_assignments
         WHERE delivery_date = ?
           AND COALESCE(delivery_status, 'pending') <> 'pending'"
    );
    $progressStmt->execute([$deliveryDate]);
    if ((int)$progressStmt->fetchColumn() > 0) {
        throw new RuntimeException(
            bakery_t('driver_assignment.error_progressed_route')
        );
    }

    $dayOfWeek = date('N', strtotime($deliveryDate));
    $dayClause = ((int)$dayOfWeek === 7)
        ? 'sr.day_of_week IN (0, 7)'
        : 'sr.day_of_week = ?';
    $dayParams = ((int)$dayOfWeek === 7) ? [] : [(int)$dayOfWeek];
    $driverArchiveSelect = '0 AS driver_archived';
    $driverJoin = '';
    if (table_exists($db, 'drivers')) {
        $driverJoin = ' LEFT JOIN drivers d ON d.id = sr.driver_id';
        if (function_exists('bakery_drivers_support_archive_column') && bakery_drivers_support_archive_column($db)) {
            $driverArchiveSelect = 'COALESCE(d.archived, 0) AS driver_archived';
        }
    }
    $customerArchiveSql = '';
    if (function_exists('bakery_customer_not_archived_sql')) {
        $notArchived = bakery_customer_not_archived_sql($db, 'c');
        if ($notArchived !== '') {
            $customerArchiveSql = ' AND ' . $notArchived;
        }
    }
    $stmt = $db->prepare(
        'SELECT sr.customer_id, sr.driver_id, c.name AS customer_name, sr.route_order, '
        . $driverArchiveSelect . '
         FROM standing_routes sr
         JOIN customers c ON c.id = sr.customer_id AND c.is_active = 1
         ' . bakery_sfb_ops_origin_clause('c', $db) . '
         ' . $driverJoin . '
         WHERE ' . $dayClause . '
         ' . $customerArchiveSql . '
         ORDER BY sr.driver_id, COALESCE(sr.route_order, 2147483647), c.name'
    );
    $stmt->execute($dayParams);
    $standingRoutes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($standingRoutes === []) {
        throw new RuntimeException(
            'No standing-route stops are configured for ' . date('l', strtotime($deliveryDate)) . '.'
        );
    }

    // Demand is the source of truth for what is being delivered. Prepare it
    // before route construction, without assigning routes from the generator.
    // This also fills orders left empty by older route-first behavior while
    // preserving every dated quantity edit.
    $demandResult = bakery_generate_daily_orders_from_standing($db, $deliveryDate, [
        'overwrite_changed' => false,
        'record_event' => true,
        'assign_routes' => false,
    ]);

    bakery_dated_route_removals_ready($db);
    bakery_dated_route_removal_log_ready($db);
    require_once __DIR__ . '/route_stop_changes.php';
    // Drivers with stops that day, read before the transaction: inside it the
    // driver lock comes first, so every read that decides the rebuild sees
    // the routes as they are once nobody else can change them.
    $dayDrivers = $db->prepare('SELECT DISTINCT driver_id FROM daily_order_assignments WHERE delivery_date = ?');
    $dayDrivers->execute([$deliveryDate]);
    $dayDriverIds = array_map('intval', $dayDrivers->fetchAll(PDO::FETCH_COLUMN));
    $db->beginTransaction();
    try {
        // Queue behind every other route write for this date, then check
        // again under the lock: a driver may have loaded, skipped or
        // delivered a stop while demand was being prepared.
        bakery_driver_route_mutex($db, array_merge(
            $dayDriverIds,
            array_map(static fn(array $r): int => (int)$r['driver_id'], $standingRoutes)
        ));
        $db->prepare('SELECT id FROM daily_order_assignments WHERE delivery_date = ? FOR UPDATE')->execute([$deliveryDate]);
        $progressStmt->execute([$deliveryDate]);
        if ((int)$progressStmt->fetchColumn() > 0) {
            throw new RuntimeException(bakery_t('driver_assignment.error_progressed_route'));
        }

        $tombstones = bakery_dated_route_removed_customer_ids($db, $deliveryDate);
        $blockedCustomerIds = bakery_route_blocked_customer_ids($db, $deliveryDate);
        $carriedCustomerIds = bakery_route_carried_customer_ids($db, $deliveryDate);
        $standingCustomerIds = [];
        $standingDriverArchived = [];
        $assignableStanding = [];
        foreach ($standingRoutes as $route) {
            $customerId = (int)$route['customer_id'];
            if ($customerId <= 0) {
                continue;
            }
            $standingCustomerIds[$customerId] = true;
            if ((int)($route['driver_archived'] ?? 0) === 1) {
                $standingDriverArchived[$customerId] = true;
                continue;
            }
            $assignableStanding[] = $route;
        }

        $protectedCustomerIds = [];
        if (function_exists('bakery_generation_protected_order_sql')) {
            $protectedStmt = $db->prepare(
                'SELECT o.customer_id
                 FROM daily_orders o
                 WHERE o.order_date = ?
                   AND ' . bakery_generation_protected_order_sql($db, false)
            );
            $protectedStmt->execute([$deliveryDate]);
            foreach ($protectedStmt->fetchAll(PDO::FETCH_COLUMN) as $protectedCustomerId) {
                $protectedCustomerIds[(int)$protectedCustomerId] = true;
            }
        }

        $priorStmt = $db->prepare(
            'SELECT doa.id, doa.daily_order_id, doa.driver_id, doa.route_order,
                    doa.scheduled_delivery_time, do.customer_id,
                    COALESCE(d.archived, 0) AS driver_archived
             FROM daily_order_assignments doa
             JOIN daily_orders do ON do.id = doa.daily_order_id
             LEFT JOIN drivers d ON d.id = doa.driver_id
             WHERE doa.delivery_date = ?'
        );
        if (!table_exists($db, 'drivers')
            || !function_exists('bakery_drivers_support_archive_column')
            || !bakery_drivers_support_archive_column($db)
        ) {
            $priorStmt = $db->prepare(
                'SELECT doa.id, doa.daily_order_id, doa.driver_id, doa.route_order,
                        doa.scheduled_delivery_time, do.customer_id,
                        0 AS driver_archived
                 FROM daily_order_assignments doa
                 JOIN daily_orders do ON do.id = doa.daily_order_id
                 WHERE doa.delivery_date = ?'
            );
        }
        $priorStmt->execute([$deliveryDate]);
        $priorStops = $priorStmt->fetchAll(PDO::FETCH_ASSOC);

        // Dated beats standing: a stop a manager moved by hand for this date
        // (Move, Move all, Driver out) stays where they put it, as long as
        // it is on an active driver other than its usual one. Undoing the
        // move hands the stop back to the usual route.
        $standingDriverByCustomer = [];
        foreach ($standingRoutes as $route) {
            $standingDriverByCustomer[(int)$route['customer_id']] = (int)$route['driver_id'];
        }
        $handMovedTo = [];
        if (bakery_route_stop_changes_ready($db)) {
            $moveStmt = $db->prepare(
                'SELECT customer_id, to_driver_id FROM route_stop_changes
                 WHERE delivery_date = ? AND undone_at IS NULL
                 ORDER BY id'
            );
            $moveStmt->execute([$deliveryDate]);
            foreach ($moveStmt->fetchAll(PDO::FETCH_ASSOC) as $move) {
                $handMovedTo[(int)$move['customer_id']] = (int)$move['to_driver_id'];
            }
        }
        $keptByHand = [];

        $preserved = [];
        $preservedCustomerIds = [];
        foreach ($priorStops as $priorStop) {
            $customerId = (int)$priorStop['customer_id'];
            $priorDriver = (int)($priorStop['driver_id'] ?? 0);
            $isHandMoved = isset($handMovedTo[$customerId])
                && $handMovedTo[$customerId] === $priorDriver
                && $priorDriver !== ($standingDriverByCustomer[$customerId] ?? 0)
                && (int)($priorStop['driver_archived'] ?? 0) !== 1;
            if ($isHandMoved) {
                $keptByHand[] = (int)$priorStop['daily_order_id'];
            }
            $isOneOff = !isset($standingCustomerIds[$customerId]);
            $isCarried = isset($carriedCustomerIds[$customerId]);
            $keepActiveStop = isset($standingDriverArchived[$customerId])
                && (int)($priorStop['driver_id'] ?? 0) > 0
                && (int)($priorStop['driver_archived'] ?? 0) !== 1;
            $keepProtected = isset($protectedCustomerIds[$customerId]);
            if (!$isOneOff && !$isCarried && !$keepActiveStop && !$keepProtected && !$isHandMoved) {
                continue;
            }
            if (!$keepProtected && (int)($priorStop['driver_archived'] ?? 0) === 1) {
                // Hidden on an archived driver is worse than unassigned.
                // Do not move the store to someone else.
                continue;
            }
            $preserved[] = $priorStop;
            $preservedCustomerIds[$customerId] = true;
        }

        $needOrderCustomerIds = [];
        foreach ($assignableStanding as $route) {
            $customerId = (int)$route['customer_id'];
            if (isset($tombstones[$customerId]) || isset($blockedCustomerIds[$customerId])) {
                continue;
            }
            if (isset($preservedCustomerIds[$customerId]) || isset($protectedCustomerIds[$customerId])) {
                continue;
            }
            $needOrderCustomerIds[] = $customerId;
        }
        $orderIdByCustomer = bakery_daily_orders_map_for_customers($db, $deliveryDate, $needOrderCustomerIds);

        $assignments = [];
        $routeOrderByDriver = [];
        foreach ($assignableStanding as $route) {
            $customerId = (int)$route['customer_id'];
            if (isset($tombstones[$customerId]) || isset($blockedCustomerIds[$customerId])) {
                continue;
            }
            if (isset($preservedCustomerIds[$customerId]) || isset($protectedCustomerIds[$customerId])) {
                continue;
            }
            $dailyOrderId = (int)($orderIdByCustomer[$customerId] ?? 0);
            if ($dailyOrderId <= 0) {
                throw new RuntimeException('Could not create daily order for customer ' . $customerId);
            }
            $assignedDriverId = (int)$route['driver_id'];
            $routeOrderByDriver[$assignedDriverId] = ($routeOrderByDriver[$assignedDriverId] ?? 0) + 1;
            $assignments[] = [
                'daily_order_id' => $dailyOrderId,
                'driver_id' => $assignedDriverId,
                'route_order' => $routeOrderByDriver[$assignedDriverId],
                'scheduled_delivery_time' => null,
                'customer_id' => $customerId,
            ];
        }

        $newDriverByCustomer = [];
        foreach ($assignments as $assignment) {
            $newDriverByCustomer[(int)$assignment['customer_id']] = (int)$assignment['driver_id'];
        }
        foreach ($preserved as $kept) {
            $newDriverByCustomer[(int)$kept['customer_id']] = (int)$kept['driver_id'];
        }
        foreach ($priorStops as $priorStop) {
            $customerId = (int)$priorStop['customer_id'];
            $priorDriverId = (int)$priorStop['driver_id'];
            if (!isset($newDriverByCustomer[$customerId])) {
                bakery_dated_route_log_removal(
                    $db,
                    $deliveryDate,
                    $customerId,
                    $priorDriverId,
                    (int)$priorStop['daily_order_id'],
                    'standing_rebuild_omitted',
                    'driver_assign_from_standing',
                    false
                );
            } elseif ($newDriverByCustomer[$customerId] !== $priorDriverId) {
                bakery_dated_route_log_removal(
                    $db,
                    $deliveryDate,
                    $customerId,
                    $priorDriverId,
                    (int)$priorStop['daily_order_id'],
                    'moved_to_other_driver',
                    'driver_assign_from_standing',
                    false
                );
            }
        }

        $preservedIds = array_map(static fn(array $row): int => (int)$row['id'], $preserved);
        if ($preservedIds === []) {
            $db->prepare('DELETE FROM daily_order_assignments WHERE delivery_date = ?')->execute([$deliveryDate]);
        } else {
            $keepPlaceholders = implode(',', array_fill(0, count($preservedIds), '?'));
            $db->prepare(
                "DELETE FROM daily_order_assignments
                 WHERE delivery_date = ? AND id NOT IN ($keepPlaceholders)"
            )->execute(array_merge([$deliveryDate], $preservedIds));
        }
        $db->prepare('UPDATE daily_orders SET driver_id = NULL WHERE order_date = ?')->execute([$deliveryDate]);

        if ($preservedIds !== []) {
            $keepPlaceholders = implode(',', array_fill(0, count($preservedIds), '?'));
            $db->prepare(
                "UPDATE daily_order_assignments
                 SET route_order = -id
                 WHERE delivery_date = ? AND id IN ($keepPlaceholders)"
            )->execute(array_merge([$deliveryDate], $preservedIds));
        }

        $insertAssignment = $db->prepare('
            INSERT INTO daily_order_assignments (
                daily_order_id, driver_id, delivery_date, route_order,
                scheduled_delivery_time, delivery_status
            ) VALUES (?, ?, ?, ?, ?, \'pending\')
        ');
        $updateDriver = $db->prepare('UPDATE daily_orders SET driver_id = ? WHERE id = ?');
        foreach ($assignments as $assignment) {
            bakery_route_stop_restore_removed_day($db, (int)$assignment['daily_order_id']);
            $insertAssignment->execute([
                $assignment['daily_order_id'],
                $assignment['driver_id'],
                $deliveryDate,
                $assignment['route_order'],
                $assignment['scheduled_delivery_time'],
            ]);
            $updateDriver->execute([$assignment['driver_id'], $assignment['daily_order_id']]);
        }

        usort($preserved, static function (array $a, array $b): int {
            $driverCmp = ((int)$a['driver_id']) <=> ((int)$b['driver_id']);
            if ($driverCmp !== 0) {
                return $driverCmp;
            }
            $orderCmp = ((int)$a['route_order']) <=> ((int)$b['route_order']);
            return $orderCmp !== 0 ? $orderCmp : ((int)$a['id'] <=> (int)$b['id']);
        });
        $updatePreserved = $db->prepare(
            'UPDATE daily_order_assignments SET route_order = ? WHERE id = ?'
        );
        foreach ($preserved as $kept) {
            $driverId = (int)$kept['driver_id'];
            $routeOrderByDriver[$driverId] = ($routeOrderByDriver[$driverId] ?? 0) + 1;
            $nextOrder = $routeOrderByDriver[$driverId];
            $updatePreserved->execute([$nextOrder, (int)$kept['id']]);
            $updateDriver->execute([$driverId, (int)$kept['daily_order_id']]);
            $assignments[] = [
                'daily_order_id' => (int)$kept['daily_order_id'],
                'driver_id' => $driverId,
                'route_order' => $nextOrder,
                'scheduled_delivery_time' => $kept['scheduled_delivery_time'] ?? null,
                'customer_id' => (int)$kept['customer_id'],
            ];
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_DRIVER_ROUTE_ASSIGNED')) {
        bakery_record_operational_event(
            $db,
            BAKERY_OP_DRIVER_ROUTE_ASSIGNED,
            'Built ' . count($assignments) . ' route stops from standing route for '
                . date('M j, Y', strtotime($deliveryDate)),
            [
                'operational_date' => $deliveryDate,
                'metadata' => [
                    'source' => 'standing_route_sync',
                    'stop_count' => count($assignments),
                ],
            ]
        );
    }

    return [
        'stop_count' => count($assignments),
        'assignments' => $assignments,
        'demand' => $demandResult,
        'kept_by_hand_order_ids' => $keptByHand,
    ];
}

/**
 * Move dated stops from their current driver(s) to another driver.
 *
 * @param list<int> $dailyOrderIds
 * @param int|null $fromDriverId When set, every stop must currently belong to this driver.
 * @return array{transferred_count:int, to_driver_name:string, skipped:list<array{daily_order_id:int, reason:string}>}
 */
/**
 * Serialize route writes per driver. Locks the drivers' rows in ascending id
 * order, so two writers touching the same drivers always queue in the same
 * order instead of deadlocking (opposite moves, or two moves onto an empty
 * route, which only takes gap locks). Call inside a transaction.
 *
 * @param list<int> $driverIds
 */
function bakery_driver_route_mutex(PDO $db, array $driverIds): void
{
    $driverIds = array_values(array_unique(array_filter(array_map('intval', $driverIds), static fn(int $id): bool => $id > 0)));
    if ($driverIds === []) {
        return;
    }
    sort($driverIds);
    $placeholders = implode(',', array_fill(0, count($driverIds), '?'));
    $db->prepare("SELECT id FROM drivers WHERE id IN ($placeholders) ORDER BY id FOR UPDATE")->execute($driverIds);
}

/**
 * Lock dated orders before their assignments, in the same order the driver's
 * delivery confirm uses, so a confirm racing a move waits instead of
 * deadlocking.
 *
 * @param list<int> $orderIds
 */
function bakery_driver_lock_orders(PDO $db, array $orderIds): void
{
    $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn(int $id): bool => $id > 0)));
    if ($orderIds === []) {
        return;
    }
    sort($orderIds);
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $db->prepare("SELECT id FROM daily_orders WHERE id IN ($placeholders) ORDER BY id FOR UPDATE")->execute($orderIds);
}

function bakery_driver_transfer_assignments(
    PDO $db,
    array $dailyOrderIds,
    int $toDriverId,
    string $deliveryDate,
    ?int $fromDriverId = null,
    bool $allowDriverCaller = false,
    array $expectedFromByOrder = [],
    ?string $changeSet = null
): array {
    if (!$allowDriverCaller) {
        bakery_require_role(['administrator', 'manager']);
    }

    $dailyOrderIds = array_values(array_unique(array_filter(
        array_map('intval', $dailyOrderIds),
        static fn(int $id): bool => $id > 0
    )));
    if ($dailyOrderIds === []) {
        throw new RuntimeException('No orders selected to transfer');
    }
    $expectedFrom = [];
    foreach ($expectedFromByOrder as $orderId => $driverId) {
        if ((int)$orderId > 0 && (int)$driverId > 0) {
            $expectedFrom[(int)$orderId] = (int)$driverId;
        }
    }

    $toDriverRow = bakery_get_driver_by_id($db, $toDriverId);
    if (!$toDriverRow) {
        throw new RuntimeException("Driver ID {$toDriverId} does not exist");
    }
    if ((int)($toDriverRow['archived'] ?? 0) === 1) {
        throw new RuntimeException('Cannot transfer stops to an archived driver');
    }

    bakery_dated_route_removal_log_ready($db);
    require_once __DIR__ . '/route_stop_changes.php';
    $logChanges = $changeSet !== null && bakery_route_stop_changes_ready($db);
    if ($logChanges) {
        $changeSet = bakery_route_change_set_id($changeSet);
    }
    $placeholders = implode(',', array_fill(0, count($dailyOrderIds), '?'));
    // Who holds these stops, read before the transaction: under REPEATABLE
    // READ the first plain read inside a transaction fixes its snapshot, so
    // every read that decides the write must come after the locks below.
    $holderStmt = $db->prepare("
        SELECT DISTINCT driver_id FROM daily_order_assignments
        WHERE daily_order_id IN ($placeholders) AND delivery_date = ?
    ");
    $holderStmt->execute([...$dailyOrderIds, $deliveryDate]);
    $holderIds = array_map('intval', $holderStmt->fetchAll(PDO::FETCH_COLUMN));
    $db->beginTransaction();
    try {
        // Queue behind any other write to the routes involved (target and
        // every current holder, lowest driver id first), then lock the
        // orders and their stops. Status is read under the lock: a driver
        // can mark a stop delivered, or another manager can move it, between
        // a plain read and the write.
        bakery_driver_route_mutex($db, array_merge([$toDriverId], $holderIds));
        bakery_driver_lock_orders($db, $dailyOrderIds);
        // The same click sent twice: the first one already moved these.
        // Checked under the lock, so a duplicate sent at the same moment
        // waits and then sees the first one's rows.
        if ($logChanges && bakery_route_change_set_rows($db, (string)$changeSet) !== []) {
            $db->rollBack();
            return [
                'transferred_count' => 0,
                'to_driver_name' => (string)($toDriverRow['name'] ?? ''),
                'skipped' => [],
                'empty_order_ids' => [],
                'already_applied' => true,
                'change_set' => $changeSet,
            ];
        }

        $fetchStmt = $db->prepare("
            SELECT doa.id, doa.daily_order_id, doa.driver_id, doa.delivery_status, doa.scheduled_delivery_time, doa.route_order
            FROM daily_order_assignments doa
            WHERE doa.daily_order_id IN ($placeholders)
              AND doa.delivery_date = ?
            ORDER BY doa.id
            FOR UPDATE
        ");
        $fetchStmt->execute([...$dailyOrderIds, $deliveryDate]);
        $rowsByOrderId = [];
        foreach ($fetchStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rowsByOrderId[(int)$row['daily_order_id']][] = $row;
        }

        // A skipped stop stays skipped with its driver; un-skipping is a
        // separate, explicit action. A failed stop can go to another driver
        // for a second try and becomes pending there.
        $blockedStatuses = ['delivered', 'in_transit', 'cancelled'];
        $toTransfer = [];
        $duplicateIds = [];
        $duplicateDrivers = [];
        $skipped = [];
        foreach ($dailyOrderIds as $orderId) {
            $rows = $rowsByOrderId[$orderId] ?? [];
            if ($rows === []) {
                $skipped[] = ['daily_order_id' => $orderId, 'reason' => 'not_assigned'];
                continue;
            }
            $blockedRow = null;
            foreach ($rows as $row) {
                if (in_array((string)($row['delivery_status'] ?? 'pending'), $blockedStatuses, true)) {
                    $blockedRow = $row;
                    break;
                }
            }
            if ($blockedRow !== null) {
                $skipped[] = [
                    'daily_order_id' => $orderId,
                    'reason' => 'status_' . $blockedRow['delivery_status'],
                ];
                continue;
            }
            // Normally one row. If a bad write left the order on two
            // routes, move the one the screen showed (or the first one off
            // the target) and drop the rest.
            $expected = $expectedFrom[$orderId] ?? $fromDriverId;
            $assignment = null;
            foreach ($rows as $row) {
                if ((int)$row['driver_id'] === $toDriverId) {
                    continue;
                }
                if ($expected !== null && (int)$row['driver_id'] === $expected) {
                    $assignment = $row;
                    break;
                }
                if ($assignment === null) {
                    $assignment = $row;
                }
            }
            if ($assignment === null) {
                $skipped[] = ['daily_order_id' => $orderId, 'reason' => 'already_on_target_driver'];
                continue;
            }
            $currentDriverId = (int)$assignment['driver_id'];
            if ($expected !== null && $currentDriverId !== $expected) {
                $skipped[] = ['daily_order_id' => $orderId, 'reason' => 'wrong_source_driver'];
                continue;
            }
            foreach ($rows as $row) {
                if ((int)$row['id'] !== (int)$assignment['id']) {
                    $duplicateIds[] = (int)$row['id'];
                    $duplicateDrivers[(int)$row['driver_id']] = true;
                }
            }
            $toTransfer[] = $assignment;
        }

        if ($toTransfer === []) {
            throw new RuntimeException(bakery_driver_plan_text(
                'driver_assignment.ui.nothing_to_move',
                [],
                'Nothing moved: those stops are delivered, skipped, already there, or were moved on another screen. The board was refreshed.'
            ));
        }

        if ($duplicateIds !== []) {
            $dupPlaceholders = implode(',', array_fill(0, count($duplicateIds), '?'));
            $db->prepare("DELETE FROM daily_order_assignments WHERE id IN ($dupPlaceholders)")
                ->execute($duplicateIds);
        }

        // Move the existing row: its id, notes and times stay. A failed stop
        // is the exception: its row is the failure on record (the recovery
        // desk keys on it), so the second try gets a new pending row and the
        // failed row's notes and time are copied over.
        $moveStmt = $db->prepare('
            UPDATE daily_order_assignments
            SET driver_id = ?, route_order = ?
            WHERE id = ?
        ');
        $retryInsertStmt = $db->prepare("
            INSERT INTO daily_order_assignments (
                daily_order_id, driver_id, delivery_date, route_order,
                scheduled_delivery_time, delivery_status, notes
            )
            SELECT daily_order_id, ?, delivery_date, ?, scheduled_delivery_time, 'pending', notes
            FROM daily_order_assignments WHERE id = ?
        ");
        $retryDeleteStmt = $db->prepare('DELETE FROM daily_order_assignments WHERE id = ?');
        $updateLegacyDriverStmt = $db->prepare('UPDATE daily_orders SET driver_id = ? WHERE id = ?');

        $maxStmt = $db->prepare('
            SELECT COALESCE(MAX(route_order), 0)
            FROM daily_order_assignments
            WHERE driver_id = ? AND delivery_date = ?
            FOR UPDATE
        ');
        $maxStmt->execute([$toDriverId, $deliveryDate]);
        $nextRouteOrder = (int)$maxStmt->fetchColumn() + 1;

        $sourceDriverIds = [];
        $emptyOrderIds = [];
        $changeRows = [];
        $transferCustomers = bakery_dated_route_customers_for_orders(
            $db,
            array_map(static fn(array $assignment): int => (int)$assignment['daily_order_id'], $toTransfer)
        );
        foreach ($toTransfer as $assignment) {
            $orderId = (int)$assignment['daily_order_id'];
            $sourceDriverIds[(int)$assignment['driver_id']] = true;
            bakery_dated_route_log_removal(
                $db,
                $deliveryDate,
                $transferCustomers[$orderId] ?? 0,
                (int)$assignment['driver_id'],
                $orderId,
                'moved_to_other_driver',
                'driver_transfer_assignments',
                false
            );

            if ((string)($assignment['delivery_status'] ?? '') === 'failed') {
                $retryInsertStmt->execute([$toDriverId, $nextRouteOrder, (int)$assignment['id']]);
                $newAssignmentId = (int)$db->lastInsertId();
                $retryDeleteStmt->execute([(int)$assignment['id']]);
                $assignment['id'] = $newAssignmentId;
            } else {
                $moveStmt->execute([$toDriverId, $nextRouteOrder, (int)$assignment['id']]);
            }
            $updateLegacyDriverStmt->execute([$toDriverId, $orderId]);
            $changeRows[] = [
                'assignment_id' => (int)$assignment['id'],
                'daily_order_id' => $orderId,
                'customer_id' => (int)($transferCustomers[$orderId] ?? 0),
                'from_driver_id' => (int)$assignment['driver_id'],
                'to_driver_id' => $toDriverId,
                'from_route_order' => (int)$assignment['route_order'],
                'to_route_order' => $nextRouteOrder,
            ];
            // A move never changes quantities. Report a stop with nothing
            // on it so the manager sees it instead of a silent refill.
            if (bakery_dated_order_has_no_positive_quantity($db, $orderId)) {
                $emptyOrderIds[] = $orderId;
            }
            $nextRouteOrder++;
        }

        bakery_driver_renumber_route_orders(
            $db,
            array_keys($sourceDriverIds + $duplicateDrivers),
            $deliveryDate
        );
        if ($logChanges) {
            bakery_route_change_set_log($db, (string)$changeSet, $deliveryDate, $changeRows, 'move');
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    $toDriverName = $toDriverRow['name'] ?? ('Driver #' . $toDriverId);
    $transferredCount = count($toTransfer);
    if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_DRIVER_ROUTE_ASSIGNED')) {
        bakery_record_operational_event(
            $db,
            BAKERY_OP_DRIVER_ROUTE_ASSIGNED,
            'Transferred ' . $transferredCount . ' stop' . ($transferredCount === 1 ? '' : 's')
                . ' to ' . $toDriverName . ' on ' . date('M j, Y', strtotime($deliveryDate)),
            [
                'operational_date' => $deliveryDate,
                'driver_id' => $toDriverId,
                'metadata' => [
                    'source' => 'transfer',
                    'from_driver_id' => $fromDriverId,
                    'to_driver_id' => $toDriverId,
                    'stop_count' => $transferredCount,
                    'skipped_count' => count($skipped),
                    'moves' => array_map(static fn(array $row): array => [
                        'daily_order_id' => (int)$row['daily_order_id'],
                        'from_driver_id' => (int)$row['driver_id'],
                    ], $toTransfer),
                ],
            ]
        );
    }

    return [
        'transferred_count' => $transferredCount,
        'to_driver_name' => $toDriverName,
        'skipped' => $skipped,
        'empty_order_ids' => $emptyOrderIds,
        'change_set' => $logChanges ? $changeSet : null,
    ];
}

/**
 * Renumber route_order sequentially for one or more drivers on a date.
 *
 * @param list<int> $driverIds
 */
function bakery_driver_renumber_route_orders(PDO $db, array $driverIds, string $deliveryDate): void
{
    $selectStmt = $db->prepare('
        SELECT id FROM daily_order_assignments
        WHERE driver_id = ? AND delivery_date = ?
        ORDER BY route_order, id
        FOR UPDATE
    ');
    $updateStmt = $db->prepare('
        UPDATE daily_order_assignments SET route_order = ? WHERE id = ?
    ');

    foreach ($driverIds as $driverId) {
        $driverId = (int)$driverId;
        if ($driverId <= 0) {
            continue;
        }
        $selectStmt->execute([$driverId, $deliveryDate]);
        $assignmentIds = $selectStmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($assignmentIds as $index => $assignmentId) {
            $updateStmt->execute([$index + 1, (int)$assignmentId]);
        }
    }
}

/**
 * Reorder remaining stops on one driver's dated route.
 *
 * Drivers and Driver Assistants may only reorder their own route identity.
 * Delivered and skipped stops stay locked at the front of the numbered list.
 * This never adds, removes, or transfers stops.
 *
 * @param list<int> $orderedDailyOrderIds Remaining stops in the desired visit order.
 *        Missing remaining IDs are appended in their current relative order.
 * @return array{
 *     stop_count:int,
 *     next_daily_order_id:int,
 *     stops:list<array{daily_order_id:int, route_order:int, delivery_status:string}>
 * }
 */
function bakery_driver_reorder_remaining_stops(
    PDO $db,
    int $driverId,
    string $deliveryDate,
    array $orderedDailyOrderIds
): array {
    bakery_require_role(['administrator', 'manager', 'driver', 'driver_assistant']);
    $deliveryDate = bakery_driver_validate_delivery_date($deliveryDate);
    if ($driverId <= 0) {
        throw new RuntimeException('Invalid driver_id');
    }
    bakery_assert_driver_identity($db, $driverId, $deliveryDate);

    $orderedDailyOrderIds = array_values(array_unique(array_filter(
        array_map('intval', $orderedDailyOrderIds),
        static fn(int $id): bool => $id > 0
    )));

    // A stop at the door is already operationally in progress and must not
    // jump elsewhere in the route while the driver is serving it.
    $lockedStatuses = ['delivered', 'cancelled', 'in_transit'];
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('
            SELECT id, daily_order_id, route_order, delivery_status
            FROM daily_order_assignments
            WHERE driver_id = ? AND delivery_date = ?
            ORDER BY route_order, id
            FOR UPDATE
        ');
        $stmt->execute([$driverId, $deliveryDate]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            throw new RuntimeException('No stops on this route');
        }
        // Reordering is route-only: it never refills a zeroed stop.

        $locked = [];
        $movable = [];
        $movableByOrderId = [];
        foreach ($rows as $row) {
            $status = (string)($row['delivery_status'] ?? 'pending');
            if (in_array($status, $lockedStatuses, true)) {
                $locked[] = $row;
                continue;
            }
            $movable[] = $row;
            $movableByOrderId[(int)$row['daily_order_id']] = $row;
        }
        if ($movable === []) {
            throw new RuntimeException('No remaining stops to reorder');
        }

        foreach ($orderedDailyOrderIds as $orderId) {
            if (!isset($movableByOrderId[$orderId])) {
                throw new RuntimeException('Completed, skipped, or in-transit stops cannot be moved');
            }
        }

        $used = [];
        $newMovable = [];
        foreach ($orderedDailyOrderIds as $orderId) {
            if (isset($used[$orderId])) {
                continue;
            }
            $newMovable[] = $movableByOrderId[$orderId];
            $used[$orderId] = true;
        }
        foreach ($movable as $row) {
            $orderId = (int)$row['daily_order_id'];
            if (!isset($used[$orderId])) {
                $newMovable[] = $row;
            }
        }

        $db->prepare('
            UPDATE daily_order_assignments
            SET route_order = -id
            WHERE driver_id = ? AND delivery_date = ?
        ')->execute([$driverId, $deliveryDate]);

        $updateStmt = $db->prepare('UPDATE daily_order_assignments SET route_order = ? WHERE id = ?');
        $routeOrder = 1;
        $resultStops = [];
        $nextDailyOrderId = 0;
        foreach (array_merge($locked, $newMovable) as $row) {
            $updateStmt->execute([$routeOrder, (int)$row['id']]);
            $status = (string)($row['delivery_status'] ?? 'pending');
            $resultStops[] = [
                'daily_order_id' => (int)$row['daily_order_id'],
                'route_order' => $routeOrder,
                'delivery_status' => $status,
            ];
            if ($nextDailyOrderId === 0 && !in_array($status, $lockedStatuses, true)) {
                $nextDailyOrderId = (int)$row['daily_order_id'];
            }
            $routeOrder++;
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    $driverRow = bakery_get_driver_by_id($db, $driverId);
    $driverName = $driverRow['name'] ?? ('Driver #' . $driverId);
    if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_DRIVER_ROUTE_ASSIGNED')) {
        bakery_record_operational_event(
            $db,
            BAKERY_OP_DRIVER_ROUTE_ASSIGNED,
            'Reordered remaining stops for ' . $driverName . ' on ' . date('M j, Y', strtotime($deliveryDate)),
            [
                'operational_date' => $deliveryDate,
                'driver_id' => $driverId,
                'metadata' => [
                    'source' => 'driver_reorder',
                    'stop_count' => count($resultStops),
                    'next_daily_order_id' => $nextDailyOrderId,
                ],
            ]
        );
    }

    return [
        'stop_count' => count($resultStops),
        'next_daily_order_id' => $nextDailyOrderId,
        'stops' => $resultStops,
    ];
}

/**
 * Add a customer to a driver's dated route, creating daily orders and optional standing data.
 *
 * @param list<array{product_id:int, quantity:int}> $standingOrderLines
 * @return array{
 *     daily_order_id:int,
 *     customer_name:string,
 *     message:string,
 *     standing_route_saved:bool,
 *     standing_orders_updated:int
 * }
 */
function bakery_dated_order_has_no_positive_quantity(PDO $db, int $dailyOrderId): bool
{
    if ($dailyOrderId <= 0) {
        return false;
    }
    if (bakery_dated_order_has_positive_goods($db, $dailyOrderId)) {
        return false;
    }
    if (!function_exists('bakery_special_order_has_positive_qty')) {
        $specialPath = __DIR__ . '/special_orders.php';
        if (is_file($specialPath)) {
            require_once $specialPath;
        }
    }
    if (function_exists('bakery_special_order_has_positive_qty')
        && bakery_special_order_has_positive_qty($db, $dailyOrderId)) {
        return false;
    }
    return true;
}

/**
 * A dated order zeroed as "removed for this day only": the fill block is on,
 * every pan line is 0, and the standing order for that weekday still has pieces.
 * A special-order line with quantity above 0 is not this skip.
 */
function bakery_route_stop_is_removed_day_skip(PDO $db, int $dailyOrderId): bool
{
    if ($dailyOrderId <= 0) {
        return false;
    }
    if (!function_exists('bakery_special_order_has_positive_qty')) {
        $specialPath = __DIR__ . '/special_orders.php';
        if (is_file($specialPath)) {
            require_once $specialPath;
        }
    }
    if (function_exists('bakery_special_order_has_positive_qty')
        && bakery_special_order_has_positive_qty($db, $dailyOrderId)) {
        return false;
    }
    if (!bakery_dated_order_has_no_positive_quantity($db, $dailyOrderId)) {
        return false;
    }
    if (!function_exists('column_exists') || !column_exists($db, 'daily_orders', 'standing_fill_blocked')) {
        return false;
    }
    $stmt = $db->prepare(
        'SELECT customer_id, order_date, standing_fill_blocked FROM daily_orders WHERE id = ?'
    );
    $stmt->execute([$dailyOrderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order || (int)($order['standing_fill_blocked'] ?? 0) !== 1) {
        return false;
    }
    $date = (string)$order['order_date'];
    $customerId = (int)$order['customer_id'];
    if ($customerId <= 0 || !function_exists('bakery_standing_day_from_date')) {
        return false;
    }
    $dayClause = bakery_standing_day_in_clause(bakery_standing_day_from_date($date));
    $stand = $db->prepare(
        "SELECT COALESCE(SUM(quantity), 0)
         FROM standing_orders
         WHERE customer_id = ? AND day_of_week {$dayClause['sql']} AND quantity > 0"
    );
    $stand->execute(array_merge([$customerId], $dayClause['values']));
    return (int)$stand->fetchColumn() > 0;
}

/**
 * When a removed-for-this-day skip is about to sit on a route, copy that
 * weekday's standing lines back onto the dated order. One rule for every
 * assignment path. Special-order quantity is left alone.
 *
 * @return bool True when standing lines were copied.
 */
function bakery_route_stop_restore_removed_day(PDO $db, int $dailyOrderId): bool
{
    if (!bakery_route_stop_is_removed_day_skip($db, $dailyOrderId)) {
        return false;
    }
    if (!function_exists('bakery_resolve_customer_price')) {
        require_once __DIR__ . '/customer_portal.php';
    }
    if (!function_exists('bakery_daily_order_recompute_total')) {
        require_once __DIR__ . '/customer_order_mutations.php';
    }

    $orderStmt = $db->prepare(
        'SELECT do.customer_id, do.order_date, c.pricing_tier, c.default_pan_dulce_price
         FROM daily_orders do
         JOIN customers c ON c.id = do.customer_id
         WHERE do.id = ?'
    );
    $orderStmt->execute([$dailyOrderId]);
    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        return false;
    }
    $customerId = (int)$order['customer_id'];
    $date = (string)$order['order_date'];
    $dayClause = bakery_standing_day_in_clause(bakery_standing_day_from_date($date));
    $lines = $db->prepare(
        "SELECT so.product_id, so.quantity, COALESCE(p.price, 0) AS price,
                p.wholesale_price, pl.name AS product_line_name
         FROM standing_orders so
         JOIN products p ON p.id = so.product_id
         JOIN dough_types dt ON dt.id = p.dough_type_id
         JOIN product_lines pl ON pl.id = dt.product_line_id
         WHERE so.customer_id = ? AND so.day_of_week {$dayClause['sql']} AND so.quantity > 0"
    );
    $lines->execute(array_merge([$customerId], $dayClause['values']));
    $standingLines = $lines->fetchAll(PDO::FETCH_ASSOC);
    if ($standingLines === []) {
        return false;
    }

    $customer = [
        'id' => $customerId,
        'pricing_tier' => $order['pricing_tier'] ?? 'retail',
        'default_pan_dulce_price' => $order['default_pan_dulce_price'] ?? null,
    ];
    $upsert = $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            quantity = VALUES(quantity),
            unit_price = VALUES(unit_price),
            line_total = VALUES(line_total)'
    );
    $wrote = 0;
    foreach ($standingLines as $line) {
        $qty = (int)$line['quantity'];
        if ($qty <= 0) {
            continue;
        }
        $unit = bakery_resolve_customer_price($db, $customer, [
            'id' => (int)$line['product_id'],
            'price' => (float)$line['price'],
            'wholesale_price' => $line['wholesale_price'] ?? null,
            'product_line_name' => (string)($line['product_line_name'] ?? ''),
        ]);
        $unit = round((float)$unit, 2);
        $upsert->execute([$dailyOrderId, (int)$line['product_id'], $qty, $unit, round($qty * $unit, 2)]);
        $wrote++;
    }
    if ($wrote === 0) {
        return false;
    }
    if (function_exists('bakery_daily_order_set_standing_fill_blocked')) {
        bakery_daily_order_set_standing_fill_blocked($db, $dailyOrderId, false);
    }
    if (function_exists('bakery_daily_order_recompute_total')) {
        bakery_daily_order_recompute_total($db, $dailyOrderId);
    }
    if (function_exists('bakery_record_operational_event')) {
        $eventType = defined('BAKERY_OP_STANDING_ORDER_RESTORED')
            ? BAKERY_OP_STANDING_ORDER_RESTORED
            : 'standing_order_restored';
        bakery_record_operational_event(
            $db,
            $eventType,
            'Restored standing order onto the dated order',
            [
                'operational_date' => $date,
                'customer_id' => $customerId,
                'daily_order_id' => $dailyOrderId,
                'metadata' => ['source' => 'route_stop_restore'],
            ]
        );
    }
    return true;
}

/**
 * Put this customer's standing order back onto one dated order and log it.
 * Other customers on the same date are left alone.
 */
function bakery_driver_restore_standing_for_dated_order(
    PDO $db,
    int $customerId,
    string $deliveryDate,
    int $dailyOrderId
): void {
    require_once __DIR__ . '/daily_order_generation.php';
    bakery_generate_daily_orders_from_standing($db, $deliveryDate, [
        'overwrite_changed' => true,
        'assign_routes' => false,
        'record_event' => false,
        'only_customer_id' => $customerId,
    ]);
    if (!function_exists('bakery_record_operational_event')) {
        return;
    }
    $eventType = defined('BAKERY_OP_STANDING_ORDER_RESTORED')
        ? BAKERY_OP_STANDING_ORDER_RESTORED
        : 'standing_order_restored';
    bakery_record_operational_event(
        $db,
        $eventType,
        'Restored standing order onto the dated order',
        [
            'operational_date' => $deliveryDate,
            'customer_id' => $customerId,
            'daily_order_id' => $dailyOrderId,
            'metadata' => ['source' => 'route_add_restore'],
        ]
    );
}

function bakery_driver_add_customer_to_route(
    PDO $db,
    int $customerId,
    int $driverId,
    string $deliveryDate,
    bool $saveStandingRoute = false,
    array $standingOrderLines = [],
    bool $applyPanDulceStandard = false,
    array $options = []
): array {
    bakery_require_role(['administrator', 'manager']);

    $dateObject = DateTime::createFromFormat('!Y-m-d', $deliveryDate);
    if (!$dateObject || $dateObject->format('Y-m-d') !== $deliveryDate) {
        throw new RuntimeException('Invalid delivery date');
    }
    if ($customerId <= 0) {
        throw new RuntimeException('Invalid customer ID');
    }

    $driverRow = bakery_get_driver_by_id($db, $driverId);
    if (!$driverRow) {
        throw new RuntimeException("Driver ID {$driverId} does not exist");
    }
    if ((int)($driverRow['archived'] ?? 0) === 1) {
        throw new RuntimeException('Cannot assign stops to an archived driver');
    }

    $custStmt = $db->prepare('SELECT * FROM customers WHERE id = ? AND is_active = 1');
    $custStmt->execute([$customerId]);
    $customer = $custStmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer) {
        throw new RuntimeException('Customer not found or inactive');
    }

    $dayOfWeek = (int)date('N', strtotime($deliveryDate));
    $standingOrdersUpdated = 0;
    $dayHadStanding = false;
    if ($saveStandingRoute) {
        foreach (bakery_customer_standing_lines($db, $customerId, $dayOfWeek) as $existingLine) {
            if ((int)($existingLine['quantity'] ?? 0) > 0) {
                $dayHadStanding = true;
                break;
            }
        }
    }

    require_once __DIR__ . '/customer_order_mutations.php';
    $guardOrder = bakery_customer_daily_order_row($db, $customerId, $deliveryDate);
    $guardIsRemovedDay = $guardOrder
        && bakery_route_stop_is_removed_day_skip($db, (int)$guardOrder['id']);
    if ($guardOrder
        && !$guardIsRemovedDay
        && bakery_dated_order_has_no_positive_quantity($db, (int)$guardOrder['id'])
    ) {
        $restoreStanding = !empty($options['restore_standing']);
        $keepEmpty = !empty($options['keep_empty']);
        if (!$restoreStanding && !$keepEmpty) {
            $warning = function_exists('bakery_t')
                ? bakery_t('driver_assignment.empty_order_warning', ['customer' => (string)$customer['name']])
                : (string)$customer['name'] . ' has an empty dated order.';
            return [
                'needs_restore' => true,
                'daily_order_id' => (int)$guardOrder['id'],
                'customer_name' => (string)$customer['name'],
                'message' => $warning,
                'standing_route_saved' => false,
                'standing_orders_updated' => 0,
            ];
        }
        if ($restoreStanding) {
            bakery_driver_restore_standing_for_dated_order(
                $db,
                $customerId,
                $deliveryDate,
                (int)$guardOrder['id']
            );
        }
    }

    bakery_dated_route_removal_log_ready($db);
    $db->beginTransaction();
    try {
        // Chosen lines and the Pan Dulce standard go in before the standing-route
        // writer. That writer seeds a blank day from the regular order, and a
        // seed first would add those lines on top of the ones the manager chose.
        if ($applyPanDulceStandard) {
            require_once __DIR__ . '/pan_dulce_standards.php';
            $routeDays = $saveStandingRoute ? [$dayOfWeek] : bakery_customer_standing_route_days($db, $customerId);
            if ($routeDays === [] && $saveStandingRoute) {
                $routeDays = [$dayOfWeek];
            }
            if ($routeDays === []) {
                throw new RuntimeException(
                    'Save standing route first, or assign a standing route before applying Pan Dulce standard'
                );
            }
            $panResult = bakery_apply_pan_dulce_standing_standard($db, $customerId, 1.0, $routeDays);
            $standingOrdersUpdated += (int)($panResult['updated'] ?? 0);
        }

        if ($standingOrderLines !== []) {
            foreach ($standingOrderLines as $line) {
                $productId = (int)($line['product_id'] ?? 0);
                $quantity = (int)($line['quantity'] ?? 0);
                if ($productId <= 0 || $quantity <= 0) {
                    continue;
                }
                bakery_standing_order_upsert($db, $customerId, $productId, $dayOfWeek, $quantity);
                $standingOrdersUpdated++;
            }
        }

        if ($saveStandingRoute) {
            // The one writer keeps the stop's place for the same driver and
            // puts a new driver at the end of that day's route. It seeds only
            // when this weekday still has no standing quantities.
            bakery_standing_route_save($db, $customerId, $driverId, $dayOfWeek);
        }

        // A new route day with nothing chosen starts from the store's regular
        // order, or the Pan Dulce standard for a Pan Dulce store.
        $startingSource = 'none';
        if ($saveStandingRoute && !$applyPanDulceStandard && $standingOrderLines === []) {
            $seed = bakery_customer_seed_route_day_standing($db, $customerId, $dayOfWeek);
            $startingSource = (string)$seed['source'];
            // The standing-route writer already seeds a new route day. Report
            // the same starting source the old direct write reported.
            if (!$dayHadStanding && $startingSource === 'existing') {
                $start = bakery_customer_route_day_starting_lines($db, $customerId, $dayOfWeek);
                $startingSource = (string)$start['source'];
                if (empty($options['keep_empty'])) {
                    $standingOrdersUpdated += count($start['lines']);
                }
            } elseif (empty($options['keep_empty'])) {
                $standingOrdersUpdated += (int)$seed['lines_written'];
            }
        }

        require_once __DIR__ . '/customer_order_mutations.php';
        $existingOrder = bakery_customer_daily_order_row($db, $customerId, $deliveryDate);
        $hadExistingOrder = (bool)$existingOrder;

        if ($existingOrder) {
            $dailyOrderId = (int)$existingOrder['id'];
        } else {
            $dailyOrderId = bakery_customer_ensure_daily_order($db, $customer, $deliveryDate);
            if (!$saveStandingRoute) {
                // This day only: fill the new dated order without writing standing.
                $filled = bakery_customer_fill_empty_dated_order_from_standard(
                    $db,
                    $dailyOrderId,
                    $deliveryDate,
                    $customer
                );
                if (!empty($filled['filled'])) {
                    $startingSource = (string)$filled['source'];
                }
            }
        }

        if ($hadExistingOrder && $standingOrdersUpdated > 0) {
            $items = bakery_customer_daily_items($db, $dailyOrderId);
            if ($items === [] && !bakery_dated_order_has_credit_line($db, $dailyOrderId)) {
                $standingLines = bakery_customer_standing_lines($db, $customerId, $dayOfWeek);
                foreach ($standingLines as $line) {
                    $qty = (int)$line['quantity'];
                    if ($qty <= 0) {
                        continue;
                    }
                    $product = bakery_customer_product_row($db, (int)$line['product_id']);
                    if (!$product) {
                        continue;
                    }
                    $unitPrice = bakery_resolve_customer_price($db, $customer, $product);
                    $lineTotal = round($qty * $unitPrice, 2);
                    $ins = $db->prepare(
                        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
                         VALUES (?, ?, ?, ?, ?)'
                    );
                    $ins->execute([$dailyOrderId, (int)$line['product_id'], $qty, $unitPrice, $lineTotal]);
                }
                bakery_customer_update_daily_total($db, $dailyOrderId);
            }
        }

        // Lock the target route and this order's current stops before the
        // next position is taken or anything is deleted. A delivered or
        // on-the-van stop is history and stays where it is.
        $holderStmt = $db->prepare(
            'SELECT DISTINCT driver_id FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ?'
        );
        $holderStmt->execute([$dailyOrderId, $deliveryDate]);
        bakery_driver_route_mutex($db, array_merge(
            [$driverId],
            array_map('intval', $holderStmt->fetchAll(PDO::FETCH_COLUMN))
        ));
        $priorAssignStmt = $db->prepare(
            'SELECT driver_id, delivery_status FROM daily_order_assignments
             WHERE daily_order_id = ? AND delivery_date = ?
             FOR UPDATE'
        );
        $priorAssignStmt->execute([$dailyOrderId, $deliveryDate]);
        $priorAssignments = $priorAssignStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($priorAssignments as $prior) {
            if (in_array((string)($prior['delivery_status'] ?? ''), ['delivered', 'in_transit'], true)) {
                throw new RuntimeException('Completed or in-transit stops must stay with their current driver');
            }
        }

        $maxStmt = $db->prepare('
            SELECT COALESCE(MAX(route_order), 0)
            FROM daily_order_assignments
            WHERE driver_id = ? AND delivery_date = ?
            FOR UPDATE
        ');
        $maxStmt->execute([$driverId, $deliveryDate]);
        $nextRouteOrder = (int)$maxStmt->fetchColumn() + 1;

        foreach (array_column($priorAssignments, 'driver_id') as $priorDriverId) {
            if ((int)$priorDriverId !== $driverId) {
                bakery_dated_route_log_removal(
                    $db,
                    $deliveryDate,
                    $customerId,
                    (int)$priorDriverId,
                    $dailyOrderId,
                    'moved_to_other_driver',
                    'driver_add_customer_to_route',
                    false
                );
            }
        }

        $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ?')
            ->execute([$dailyOrderId, $deliveryDate]);

        $insertAssignment = $db->prepare('
            INSERT INTO daily_order_assignments (
                daily_order_id, driver_id, delivery_date, route_order,
                scheduled_delivery_time, delivery_status
            ) VALUES (?, ?, ?, ?, NULL, \'pending\')
        ');
        bakery_route_stop_restore_removed_day($db, $dailyOrderId);
        $insertAssignment->execute([$dailyOrderId, $driverId, $deliveryDate, $nextRouteOrder]);
        $priorDriverIds = array_values(array_filter(
            array_unique(array_map('intval', array_column($priorAssignments, 'driver_id'))),
            static fn(int $id): bool => $id > 0 && $id !== $driverId
        ));
        if ($priorDriverIds !== []) {
            bakery_driver_renumber_route_orders($db, $priorDriverIds, $deliveryDate);
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    $driverName = $driverRow['name'] ?? ('Driver #' . $driverId);
    $message = $customer['name'] . ' added to ' . $driverName . '\'s route';
    if ($saveStandingRoute) {
        $message .= ' and saved to the ' . date('l', strtotime($deliveryDate)) . ' standing route';
    }
    if ($startingSource === 'regular_day') {
        $message .= ', starting from the store\'s regular order';
    } elseif ($startingSource === 'pan_dulce_1x') {
        $message .= ', starting from the Pan Dulce standard';
    } elseif ($standingOrdersUpdated > 0) {
        $message .= ' with standing order updated';
    }

    if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_DRIVER_ROUTE_ASSIGNED')) {
        bakery_record_operational_event(
            $db,
            BAKERY_OP_DRIVER_ROUTE_ASSIGNED,
            'Added ' . $customer['name'] . ' to ' . $driverName . ' on ' . date('M j, Y', strtotime($deliveryDate)),
            [
                'operational_date' => $deliveryDate,
                'driver_id' => $driverId,
                'customer_id' => $customerId,
                'metadata' => [
                    'source' => 'add_customer_to_route',
                    'standing_route_saved' => $saveStandingRoute,
                    'standing_orders_updated' => $standingOrdersUpdated,
                    'starting_order' => $startingSource,
                ],
            ]
        );
    }

    return [
        'daily_order_id' => $dailyOrderId,
        'customer_name' => (string)$customer['name'],
        'message' => $message,
        'standing_route_saved' => $saveStandingRoute,
        'standing_orders_updated' => $standingOrdersUpdated,
        'starting_order' => $startingSource,
    ];
}

/**
 * Take-from-another-driver policy.
 *
 * Takes apply immediately today. When a manager approval queue ships, set
 * required=true and let bakery_driver_plan_take_is_approved() read that queue.
 *
 * @return array{required:bool,mode:string,approver_role:string}
 */
function bakery_driver_plan_take_policy(?PDO $db = null): array
{
    unset($db);
    return [
        'required' => false,
        'mode' => 'immediate',
        'approver_role' => 'manager',
    ];
}

/**
 * Whether this driver may pull another driver's stop now.
 * Immediate while take policy required=false. Later: approved request row.
 */
function bakery_driver_plan_take_is_approved(
    PDO $db,
    int $fromDriverId,
    int $toDriverId,
    int $dailyOrderId
): bool {
    $policy = bakery_driver_plan_take_policy($db);
    if (empty($policy['required'])) {
        return true;
    }
    unset($fromDriverId, $toDriverId, $dailyOrderId);
    return false;
}

/**
 * Drivers (and managers in driver mode) may add one dated stop to their own
 * route. This never rewrites standing routes. If the customer has no standing
 * for that weekday and the dated order is empty, it fills the standard 1×
 * Pan Dulce mix on the dated order only.
 *
 * @return array{
 *     ok:bool,
 *     code:string,
 *     message:string,
 *     customer_id:int,
 *     customer_name:string,
 *     daily_order_id:int,
 *     other_driver_name:string,
 *     taken_from_other:bool,
 *     filled_standard:bool,
 *     filled_standard_source:string,
 *     take_approval:array{required:bool,mode:string,approver_role:string}
 * }
 */
function bakery_driver_plan_add_stop(
    PDO $db,
    int $driverId,
    string $deliveryDate,
    int $customerId,
    bool $takeFromOther = false
): array {
    $deliveryDate = bakery_driver_assert_route_plan_edit($db, $driverId, $deliveryDate);
    if ($customerId <= 0) {
        throw new RuntimeException(
            bakery_driver_plan_text('driver.prep_customer_missing', [], 'Customer not found or inactive')
        );
    }

    $driverRow = bakery_get_driver_by_id($db, $driverId);
    if (!$driverRow) {
        throw new RuntimeException("Driver ID {$driverId} does not exist");
    }
    if ((int)($driverRow['archived'] ?? 0) === 1) {
        throw new RuntimeException('Cannot assign stops to an archived driver');
    }

    $custStmt = $db->prepare(
        'SELECT c.* FROM customers c
         WHERE c.id = ? AND c.is_active = 1 '
        . bakery_sfb_ops_origin_clause('c', $db) . '
         LIMIT 1'
    );
    $custStmt->execute([$customerId]);
    $customer = $custStmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer) {
        throw new RuntimeException(
            bakery_driver_plan_text('driver.prep_customer_missing', [], 'Customer not found or inactive')
        );
    }
    $customerName = (string)$customer['name'];
    $takeApproval = bakery_driver_plan_take_policy($db);

    $empty = [
        'ok' => false,
        'code' => '',
        'message' => '',
        'customer_id' => $customerId,
        'customer_name' => $customerName,
        'daily_order_id' => 0,
        'other_driver_name' => '',
        'taken_from_other' => false,
        'filled_standard' => false,
        'filled_standard_source' => 'none',
        'take_approval' => $takeApproval,
    ];

    require_once __DIR__ . '/customer_order_mutations.php';

    $filled = ['filled' => false, 'source' => 'none', 'item_count' => 0];
    $dailyOrderId = 0;

    bakery_dated_route_removal_log_ready($db);
    $db->beginTransaction();
    try {
        $existingStmt = $db->prepare(
            'SELECT doa.id, doa.daily_order_id, doa.driver_id, doa.delivery_status, doa.scheduled_delivery_time, d.name AS driver_name
             FROM daily_order_assignments doa
             LEFT JOIN drivers d ON d.id = doa.driver_id
             WHERE doa.delivery_date = ?
               AND doa.daily_order_id IN (
                   SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ?
               )
             FOR UPDATE'
        );
        $existingStmt->execute([$deliveryDate, $customerId, $deliveryDate]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            $assignedDriverId = (int)$existing['driver_id'];
            $status = (string)($existing['delivery_status'] ?? 'pending');
            if ($assignedDriverId === $driverId) {
                $db->rollBack();
                $empty['code'] = 'already_on_route';
                $empty['daily_order_id'] = (int)$existing['daily_order_id'];
                $empty['message'] = bakery_driver_plan_text(
                    'driver.prep_already',
                    ['name' => $customerName],
                    ':name is already on your route'
                );
                return $empty;
            }
            if (in_array($status, ['delivered', 'in_transit'], true)) {
                throw new RuntimeException(
                    bakery_driver_plan_text('driver.prep_locked', [], 'Completed or in-transit stops cannot be moved')
                );
            }
            if (!$takeFromOther) {
                $db->rollBack();
                $empty['code'] = 'on_other_route';
                $empty['other_driver_name'] = (string)($existing['driver_name'] ?: ('Driver #' . $assignedDriverId));
                $empty['message'] = bakery_driver_plan_text(
                    'driver.prep_on_other',
                    ['name' => $customerName, 'driver' => $empty['other_driver_name']],
                    ':name is on :driver\'s route'
                );
                return $empty;
            }
            if (!bakery_driver_plan_take_is_approved(
                $db,
                $assignedDriverId,
                $driverId,
                (int)$existing['daily_order_id']
            )) {
                $db->rollBack();
                $empty['code'] = 'take_needs_approval';
                $empty['other_driver_name'] = (string)($existing['driver_name'] ?: ('Driver #' . $assignedDriverId));
                $empty['daily_order_id'] = (int)$existing['daily_order_id'];
                $empty['message'] = bakery_driver_plan_text(
                    'driver.prep_take_needs_approval',
                    [],
                    'A manager has to approve moving this stop.'
                );
                return $empty;
            }

            $sourceDriverId = $assignedDriverId;
            $scheduled = $existing['scheduled_delivery_time'] ?? null;
            $dailyOrderId = bakery_customer_ensure_daily_order($db, $customer, $deliveryDate);
            $filled = bakery_customer_fill_empty_dated_order_from_standard($db, $dailyOrderId, $deliveryDate, $customer);
            bakery_dated_route_log_removal(
                $db,
                $deliveryDate,
                $customerId,
                $sourceDriverId,
                $dailyOrderId,
                'moved_to_other_driver',
                'driver_plan_add_stop',
                false
            );
            $db->prepare('DELETE FROM daily_order_assignments WHERE id = ?')->execute([(int)$existing['id']]);
            bakery_driver_plan_insert_assignment($db, $driverId, $deliveryDate, $dailyOrderId, $scheduled);
            bakery_driver_renumber_route_orders($db, [$sourceDriverId, $driverId], $deliveryDate);
            $db->commit();

            bakery_driver_plan_record_add(
                $db,
                $driverId,
                $deliveryDate,
                $customerId,
                $customerName,
                (string)($driverRow['name'] ?? ''),
                true,
                ['filled_standard_source' => $filled['source']]
            );

            return [
                'ok' => true,
                'code' => 'taken',
                'message' => bakery_driver_plan_text(
                    'driver.prep_taken',
                    ['name' => $customerName],
                    'Moved :name onto your route'
                ),
                'customer_id' => $customerId,
                'customer_name' => $customerName,
                'daily_order_id' => $dailyOrderId,
                'other_driver_name' => (string)($existing['driver_name'] ?? ''),
                'taken_from_other' => true,
                'filled_standard' => !empty($filled['filled']),
                'filled_standard_source' => (string)$filled['source'],
                'take_approval' => $takeApproval,
            ];
        }

        $dailyOrderId = bakery_customer_ensure_daily_order($db, $customer, $deliveryDate);
        $filled = bakery_customer_fill_empty_dated_order_from_standard($db, $dailyOrderId, $deliveryDate, $customer);
        bakery_driver_plan_insert_assignment($db, $driverId, $deliveryDate, $dailyOrderId, null);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    bakery_driver_plan_record_add(
        $db,
        $driverId,
        $deliveryDate,
        $customerId,
        $customerName,
        (string)($driverRow['name'] ?? ''),
        false,
        ['filled_standard_source' => $filled['source']]
    );

    $addedMessage = !empty($filled['filled'])
        ? bakery_driver_plan_text(
            'driver.prep_added_standard',
            ['name' => $customerName],
            'Added :name with the standard 1× order'
        )
        : bakery_driver_plan_text(
            'driver.prep_added',
            ['name' => $customerName],
            'Added :name'
        );

    return [
        'ok' => true,
        'code' => 'added',
        'message' => $addedMessage,
        'customer_id' => $customerId,
        'customer_name' => $customerName,
        'daily_order_id' => $dailyOrderId,
        'other_driver_name' => '',
        'taken_from_other' => false,
        'filled_standard' => !empty($filled['filled']),
        'filled_standard_source' => (string)$filled['source'],
        'take_approval' => $takeApproval,
    ];
}

function bakery_driver_plan_insert_assignment(
    PDO $db,
    int $driverId,
    string $deliveryDate,
    int $dailyOrderId,
    $scheduledDeliveryTime
): void {
    bakery_route_stop_restore_removed_day($db, $dailyOrderId);
    $maxStmt = $db->prepare(
        'SELECT COALESCE(MAX(route_order), 0)
         FROM daily_order_assignments
         WHERE driver_id = ? AND delivery_date = ?
         FOR UPDATE'
    );
    $maxStmt->execute([$driverId, $deliveryDate]);
    $nextRouteOrder = (int)$maxStmt->fetchColumn() + 1;

    $insert = $db->prepare(
        'INSERT INTO daily_order_assignments (
            daily_order_id, driver_id, delivery_date, route_order,
            scheduled_delivery_time, delivery_status
        ) VALUES (?, ?, ?, ?, ?, \'pending\')'
    );
    $insert->execute([
        $dailyOrderId,
        $driverId,
        $deliveryDate,
        $nextRouteOrder,
        $scheduledDeliveryTime ?: null,
    ]);
    $db->prepare('UPDATE daily_orders SET driver_id = ? WHERE id = ?')->execute([$driverId, $dailyOrderId]);
}

function bakery_driver_plan_record_add(
    PDO $db,
    int $driverId,
    string $deliveryDate,
    int $customerId,
    string $customerName,
    string $driverName,
    bool $takenFromOther,
    array $extra = []
): void {
    if (!function_exists('bakery_record_operational_event') || !defined('BAKERY_OP_DRIVER_ROUTE_ASSIGNED')) {
        return;
    }
    $verb = $takenFromOther ? 'Moved' : 'Added';
    $policy = bakery_driver_plan_take_policy($db);
    bakery_record_operational_event(
        $db,
        BAKERY_OP_DRIVER_ROUTE_ASSIGNED,
        $verb . ' ' . $customerName . ' onto ' . ($driverName !== '' ? $driverName : ('Driver #' . $driverId))
            . ' on ' . date('M j, Y', strtotime($deliveryDate)),
        [
            'operational_date' => $deliveryDate,
            'driver_id' => $driverId,
            'customer_id' => $customerId,
            'metadata' => array_merge(
                [
                    'source' => 'driver_route_prep',
                    'taken_from_other' => $takenFromOther,
                    'take_approval' => $policy,
                ],
                $extra
            ),
        ]
    );
}

function bakery_driver_plan_text(string $key, array $params = [], string $fallback = ''): string
{
    if (function_exists('bakery_t')) {
        $text = bakery_t($key, $params);
        if ($text !== $key) {
            return $text;
        }
    }
    foreach ($params as $name => $value) {
        $fallback = str_replace(':' . $name, (string)$value, $fallback);
    }
    return $fallback !== '' ? $fallback : $key;
}

/**
 * Dated orders with no real driver for this delivery date.
 * A stop sitting on an archived driver still needs a real driver.
 * Survey Center and Driver Assignment both use this list.
 *
 * @return list<array{id:int,name:string,zone:string,address:string,daily_order_id:int,pieces:int}>
 */
function bakery_unassigned_for_date(PDO $db, string $date): array
{
    $date = bakery_driver_validate_delivery_date($date);
    if (!function_exists('table_exists') || !table_exists($db, 'daily_orders') || !table_exists($db, 'customers')) {
        return [];
    }
    $origin = function_exists('bakery_sfb_ops_origin_clause')
        ? bakery_sfb_ops_origin_clause('c', $db)
        : '';
    $pieces = '0';
    if (table_exists($db, 'daily_order_items')) {
        $pieces = '(SELECT COALESCE(SUM(doi.quantity), 0) FROM daily_order_items doi WHERE doi.daily_order_id = do.id'
            . bakery_order_goods_only_sql($db, 'doi') . ')';
    }
    $assignmentGuard = '';
    if (table_exists($db, 'daily_order_assignments')) {
        // An archived driver is not a real driver. The dated stop stays put;
        // this list only reports that the store still needs someone.
        $realDriverSql = 'doa.driver_id <> 0';
        $driverJoin = '';
        if (table_exists($db, 'drivers')
            && function_exists('bakery_drivers_support_archive_column')
            && bakery_drivers_support_archive_column($db)
        ) {
            $driverJoin = ' LEFT JOIN drivers d ON d.id = doa.driver_id';
            $realDriverSql .= ' AND COALESCE(d.archived, 0) = 0';
        }
        $assignmentGuard = ' AND NOT EXISTS (
            SELECT 1 FROM daily_order_assignments doa
            ' . $driverJoin . '
            WHERE doa.daily_order_id = do.id
              AND doa.delivery_date = do.order_date
              AND ' . $realDriverSql . '
        )';
    }
    $sql = "SELECT c.id AS id, c.name AS name, COALESCE(c.zone, '') AS zone,
                   COALESCE(c.address, '') AS address, do.id AS daily_order_id,
                   {$pieces} AS pieces
            FROM daily_orders do
            JOIN customers c ON c.id = do.customer_id
            {$origin}
            WHERE do.order_date = ?
            {$assignmentGuard}
            ORDER BY c.name";
    $stmt = $db->prepare($sql);
    $stmt->execute([$date]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        if ($id <= 0) {
            continue;
        }
        $rows[] = [
            'id' => $id,
            'name' => (string)$row['name'],
            'zone' => (string)($row['zone'] ?? ''),
            'address' => (string)($row['address'] ?? ''),
            'daily_order_id' => (int)$row['daily_order_id'],
            'pieces' => (int)($row['pieces'] ?? 0),
        ];
    }
    return $rows;
}

/**
 * Count unassigned daily orders for a date.
 */
function bakery_driver_unassigned_count(PDO $db, string $date): int
{
    return count(bakery_unassigned_for_date($db, $date));
}

/**
 * Drivers and assistants may edit their own today/future route.
 * Managers may still edit any driver's dated assignments.
 */
function bakery_driver_assert_route_plan_edit(PDO $db, int $driverId, string $deliveryDate): string
{
    bakery_require_role(['administrator', 'manager', 'driver', 'driver_assistant']);
    $deliveryDate = bakery_driver_validate_delivery_date($deliveryDate);
    bakery_assert_driver_identity($db, $driverId, $deliveryDate);
    if (!bakery_user_has_role(['administrator', 'manager']) && $deliveryDate < date('Y-m-d')) {
        throw new RuntimeException(
            bakery_driver_plan_text('driver.prep_past_blocked', [], 'Past routes cannot be edited')
        );
    }
    return $deliveryDate;
}

/**
 * Route access refusals reach the driver's phone, so they are read in the
 * driver's language. The English text stays as the fallback when the key is
 * missing on an older server.
 */
function bakery_driver_access_message(string $key, string $fallback): string
{
    if (function_exists('bakery_t')) {
        $translated = bakery_t($key);
        if ($translated !== '' && $translated !== $key) {
            return $translated;
        }
    }
    return $fallback;
}

/**
 * Drivers may only act on data for their linked/selected driver identity.
 * Managers and administrators may access any driver.
 */
function bakery_assert_driver_identity(PDO $db, int $requestedDriverId, string $date): void
{
    if ($requestedDriverId <= 0) {
        throw new RuntimeException(bakery_driver_access_message('driver.invalid_driver_id', 'Invalid driver_id'));
    }
    if (bakery_user_has_role(['administrator', 'manager'])) {
        return;
    }
    if (!bakery_user_has_role(bakery_driver_route_roles())) {
        throw new RuntimeException(bakery_driver_access_message('driver.access_no_permission', 'Insufficient permissions'));
    }
    $allowedDriverId = bakery_route_worker_driver_id($db, bakery_current_user(), $date);
    if ($allowedDriverId <= 0) {
        throw new RuntimeException(bakery_driver_access_message('driver.select_identity_first', 'Select your driver identity before continuing'));
    }
    if ((int)$requestedDriverId !== (int)$allowedDriverId) {
        throw new RuntimeException(bakery_driver_access_message('driver.own_route_only', 'You may only access your own driver route'));
    }
}

/**
 * Drivers may only act on stops assigned to their selected driver identity.
 */
function bakery_delivery_assert_driver_access(PDO $db, int $dailyOrderId): void
{
    if (!function_exists('bakery_current_user')) {
        return;
    }
    $user = bakery_current_user();
    if (!$user) {
        throw new RuntimeException(bakery_driver_access_message('driver.access_sign_in', 'Authentication required'));
    }
    $role = (string)($user['role_slug'] ?? '');
    if (in_array($role, ['administrator', 'manager'], true)) {
        return;
    }
    if (!bakery_is_driver_route_role($role)) {
        throw new RuntimeException(bakery_driver_access_message('driver.access_no_permission', 'Insufficient permissions'));
    }
    $stmt = $db->prepare(
        "SELECT doa.driver_id
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         WHERE doa.daily_order_id = ? AND doa.delivery_date = do.order_date
         ORDER BY doa.id DESC
         LIMIT 1"
    );
    $stmt->execute([$dailyOrderId]);
    $assigned = $stmt->fetchColumn();
    if ($assigned === false) {
        $legacy = $db->prepare('SELECT driver_id FROM daily_orders WHERE id = ?');
        $legacy->execute([$dailyOrderId]);
        $assigned = $legacy->fetchColumn();
    }
    $dateStmt = $db->prepare('SELECT order_date FROM daily_orders WHERE id = ? LIMIT 1');
    $dateStmt->execute([$dailyOrderId]);
    $orderDate = (string)$dateStmt->fetchColumn();
    $driverId = bakery_route_worker_driver_id($db, $user, $orderDate);
    if ($driverId <= 0 || $assigned === false || (int)$assigned !== $driverId) {
        throw new RuntimeException(bakery_driver_access_message('driver.stop_not_assigned_to_you', 'This stop is not assigned to your driver route'));
    }
}

/**
 * Drivers record a stop on its delivery day or later, never ahead of it.
 * Tomorrow's route opens the night before; a tap there must not mark
 * tomorrow's order delivered or failed. Administrators and managers keep
 * their override. A confirm queued offline and sent after midnight still
 * passes, because its date is then today or earlier. Skipping stays open:
 * the prep view drops stops from tomorrow's route on purpose.
 */
function bakery_delivery_assert_not_future_for_driver(PDO $db, int $dailyOrderId): void
{
    if ($dailyOrderId <= 0 || !function_exists('bakery_current_user')) {
        return;
    }
    $user = bakery_current_user();
    if (!is_array($user)) {
        return;
    }
    if (in_array((string)($user['role_slug'] ?? ''), ['administrator', 'manager'], true)) {
        return;
    }
    $stmt = $db->prepare('SELECT order_date FROM daily_orders WHERE id = ? LIMIT 1');
    $stmt->execute([$dailyOrderId]);
    $orderDate = substr((string)$stmt->fetchColumn(), 0, 10);
    if ($orderDate === '' || $orderDate <= date('Y-m-d')) {
        return;
    }
    $message = function_exists('bakery_t') ? bakery_t('driver.future_stop_locked') : '';
    if ($message === '' || $message === 'driver.future_stop_locked') {
        $message = 'This stop is for a later day. You can finish it on its delivery day.';
    }
    throw new RuntimeException($message);
}

/**
 * Same guard when only the assignment is known (driver.php no-JS fail form,
 * complete_delivery.php report_failed_stop). The order comes from the
 * assignment row, never from a posted daily_order_id.
 */
function bakery_delivery_assert_assignment_not_future_for_driver(PDO $db, int $assignmentId): void
{
    if ($assignmentId <= 0) {
        return;
    }
    $stmt = $db->prepare('SELECT daily_order_id FROM daily_order_assignments WHERE id = ? LIMIT 1');
    $stmt->execute([$assignmentId]);
    bakery_delivery_assert_not_future_for_driver($db, (int)$stmt->fetchColumn());
}
