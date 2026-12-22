<?php
/** Finished-goods inventory helpers. All callers run inside the operations UI. */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/order_goods.php';

function bakery_inventory_ready(PDO $db): bool {
    return table_exists($db, 'product_inventory_days')
        && table_exists($db, 'inventory_movements')
        && table_exists($db, 'driver_loads')
        && table_exists($db, 'driver_load_items');
}

/**
 * Pickup quantities already saved on Driver Pickup Loads for a date.
 *
 * @param array<int, int> $driverIds Empty means every driver with a positive load that day.
 * @return array<int, array<int, array{product_id:int,name:string,loaded_quantity:int}>>
 */
function bakery_inventory_pickup_manifests(PDO $db, string $date, array $driverIds = []): array
{
    if (!bakery_inventory_ready($db)) {
        return [];
    }
    $date = bakery_inventory_validate_date($date);
    $driverIds = array_values(array_filter(array_map('intval', $driverIds), static function ($id) {
        return $id > 0;
    }));

    $sql = 'SELECT dl.driver_id, p.id AS product_id, p.name, li.loaded_quantity
            FROM driver_loads dl
            INNER JOIN driver_load_items li ON li.driver_load_id = dl.id
            INNER JOIN products p ON p.id = li.product_id
            WHERE dl.delivery_date = ?
              AND li.loaded_quantity > 0';
    $params = [$date];
    if ($driverIds) {
        $placeholders = implode(',', array_fill(0, count($driverIds), '?'));
        $sql .= " AND dl.driver_id IN ($placeholders)";
        foreach ($driverIds as $id) {
            $params[] = $id;
        }
    }
    $sql .= ' ORDER BY p.name';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $driverId = (int)$row['driver_id'];
        $out[$driverId][] = [
            'product_id' => (int)$row['product_id'],
            'name' => (string)$row['name'],
            'loaded_quantity' => (int)$row['loaded_quantity'],
        ];
    }
    return $out;
}

/**
 * Assigned order units vs saved pickup, per driver, for one operating date.
 * A driver is incomplete when they have required units and no load row,
 * or the saved pickup total is still below assigned units.
 *
 * @return array{
 *   drivers_with_work:int,
 *   incomplete:list<array{driver_id:int,name:string,required:int,loaded:int,has_load:bool}>
 * }
 */
function bakery_inventory_load_progress(PDO $db, string $date): array
{
    $empty = ['drivers_with_work' => 0, 'incomplete' => []];
    if (!bakery_inventory_ready($db) || !function_exists('table_exists') || !table_exists($db, 'daily_order_assignments')) {
        return $empty;
    }
    $date = bakery_inventory_validate_date($date);
    $goodsSql = bakery_order_goods_only_sql($db, 'doi');

    $reqStmt = $db->prepare(
        "SELECT doa.driver_id, COALESCE(MAX(d.name), '') AS driver_name,
                COALESCE(SUM(doi.quantity), 0) AS required_units
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         JOIN daily_order_items doi ON doi.daily_order_id = do.id{$goodsSql}
         LEFT JOIN drivers d ON d.id = doa.driver_id
         WHERE doa.delivery_date = ?
           AND do.order_date = ?
           AND doa.delivery_status <> 'cancelled'
         GROUP BY doa.driver_id"
    );
    $reqStmt->execute([$date, $date]);
    $requiredByDriver = [];
    $names = [];
    foreach ($reqStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $driverId = (int)$row['driver_id'];
        $requiredByDriver[$driverId] = (int)$row['required_units'];
        $names[$driverId] = trim((string)$row['driver_name']);
    }

    $loadStmt = $db->prepare(
        "SELECT dl.driver_id,
                COALESCE(SUM(li.loaded_quantity), 0) AS loaded_units,
                COUNT(DISTINCT dl.id) AS load_rows
         FROM driver_loads dl
         LEFT JOIN driver_load_items li ON li.driver_load_id = dl.id
         WHERE dl.delivery_date = ?
         GROUP BY dl.driver_id"
    );
    $loadStmt->execute([$date]);
    $loadedByDriver = [];
    $driversWithLoadRow = [];
    foreach ($loadStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $driverId = (int)$row['driver_id'];
        $loadedByDriver[$driverId] = (int)$row['loaded_units'];
        $driversWithLoadRow[$driverId] = (int)$row['load_rows'] > 0;
    }

    $incomplete = [];
    foreach ($requiredByDriver as $driverId => $required) {
        $loaded = $loadedByDriver[$driverId] ?? 0;
        $hasLoad = !empty($driversWithLoadRow[$driverId]);
        if ($required > 0 && (!$hasLoad || $loaded < $required)) {
            $incomplete[] = [
                'driver_id' => $driverId,
                'name' => $names[$driverId] !== '' ? $names[$driverId] : ('Driver #' . $driverId),
                'required' => $required,
                'loaded' => $loaded,
                'has_load' => $hasLoad,
            ];
        }
    }

    return [
        'drivers_with_work' => count($requiredByDriver),
        'incomplete' => $incomplete,
    ];
}

/** True when route closeout columns/types (waste + returned tracking) are installed. */
function bakery_inventory_closeout_ready(PDO $db): bool {
    return bakery_inventory_ready($db)
        && function_exists('column_exists')
        && column_exists($db, 'driver_load_items', 'wasted_quantity');
}

function bakery_inventory_validate_date(string $date): string {
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Use a valid delivery date.');
    }
    return $date;
}

function bakery_inventory_ensure_day(PDO $db, string $date, int $productId): void {
    $stmt = $db->prepare(
        'INSERT IGNORE INTO product_inventory_days (delivery_date, product_id) VALUES (?, ?)'
    );
    $stmt->execute([$date, $productId]);
}

function bakery_inventory_movement(
    PDO $db,
    string $date,
    int $productId,
    string $type,
    int $delta,
    ?int $driverId = null,
    ?string $notes = null,
    ?int $dailyOrderId = null
): void {
    $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
    $hasOrderCol = function_exists('column_exists')
        && column_exists($db, 'inventory_movements', 'daily_order_id');
    if ($hasOrderCol) {
        $stmt = $db->prepare(
            'INSERT INTO inventory_movements
             (delivery_date, product_id, movement_type, quantity_delta, driver_id, daily_order_id, notes, created_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $date,
            $productId,
            $type,
            $delta,
            $driverId,
            $dailyOrderId && $dailyOrderId > 0 ? $dailyOrderId : null,
            $notes,
            $user['id'] ?? null,
        ]);
        return;
    }
    $stmt = $db->prepare(
        'INSERT INTO inventory_movements
         (delivery_date, product_id, movement_type, quantity_delta, driver_id, notes, created_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$date, $productId, $type, $delta, $driverId, $notes, $user['id'] ?? null]);
}

/**
 * Finished goods that cover committed demand for each product.
 *
 * Coverage is warehouse available + van loaded + units route closeout has
 * already delivered out of inventory. Delivery movements are netted, so a
 * reopen that puts those units back on the van is not counted twice. Waste
 * and other exits that were not handed to customers do not cover demand.
 *
 * @param list<int|string> $productIds
 * @param array<int|string, array<string, mixed>> $inventoryByProduct
 * @return array<int, int> product_id => covered units
 */
function bakery_inventory_finished_goods_coverage(PDO $db, string $date, array $productIds, array $inventoryByProduct): array
{
    $ids = [];
    foreach ($productIds as $productId) {
        $productId = (int)$productId;
        if ($productId > 0) {
            $ids[$productId] = true;
        }
    }
    if ($ids === []) {
        return [];
    }

    $deliveredOut = [];
    if (table_exists($db, 'inventory_movements')) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare(
            "SELECT product_id, COALESCE(SUM(-quantity_delta), 0) AS delivered_out
             FROM inventory_movements
             WHERE delivery_date = ?
               AND movement_type = 'delivery'
               AND product_id IN ({$placeholders})
             GROUP BY product_id"
        );
        $stmt->execute(array_merge([$date], array_keys($ids)));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $deliveredOut[(int)$row['product_id']] = (int)$row['delivered_out'];
        }
    }

    $covered = [];
    foreach (array_keys($ids) as $productId) {
        $inv = $inventoryByProduct[$productId] ?? $inventoryByProduct[(string)$productId] ?? null;
        $available = is_array($inv) ? (int)($inv['available_quantity'] ?? 0) : 0;
        $loaded = is_array($inv) ? (int)($inv['loaded_quantity'] ?? 0) : 0;
        $delivered = max(0, (int)($deliveredOut[$productId] ?? 0));
        $covered[$productId] = $available + $loaded + $delivered;
    }
    return $covered;
}

function bakery_inventory_credit_return_note(int $dailyOrderId): string {
    return 'Order #' . $dailyOrderId . ' credit taken back';
}

/**
 * Products whose produced_quantity is still below today's bake target.
 * Target is max(required, on-hand + loaded) so a load override is not under-recorded.
 *
 * @param array<int|string, int> $requiredByProduct
 * @param array<int|string, int> $availableByProduct
 * @param array<int|string, int> $loadedByProduct
 * @param array<int|string, int> $producedByProduct
 * @return array<int, int> product_id => target produced quantity
 */
function bakery_inventory_missing_production_targets(
    array $requiredByProduct,
    array $availableByProduct,
    array $loadedByProduct,
    array $producedByProduct
): array {
    $targets = [];
    foreach ($requiredByProduct as $productId => $required) {
        $productId = (int)$productId;
        $required = (int)$required;
        if ($productId <= 0 || $required <= 0) {
            continue;
        }
        $onBooks = (int)($availableByProduct[$productId] ?? 0) + (int)($loadedByProduct[$productId] ?? 0);
        $produced = (int)($producedByProduct[$productId] ?? 0);
        $target = max($required, $onBooks);
        if ($produced < $target) {
            $targets[$productId] = $target;
        }
    }
    return $targets;
}

/**
 * Raise produced_quantity to a known bake total without double-counting units
 * already in available + loaded (typical after a pickup-load override).
 *
 * @return array{product_id:int,target:int,produced_was:int,produced_now:int,added_produced:int,added_available:int,changed:bool}
 */
function bakery_inventory_backfill_production(
    PDO $db,
    string $date,
    int $productId,
    int $targetQuantity,
    ?string $notes = null
): array {
    if ($productId <= 0 || $targetQuantity <= 0) {
        throw new InvalidArgumentException('Production quantity must be at least one unit.');
    }
    $date = bakery_inventory_validate_date($date);
    $notes = ($notes !== null && trim($notes) !== '') ? trim($notes) : 'Retroactive production';

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        bakery_inventory_ensure_day($db, $date, $productId);
        $current = $db->prepare(
            'SELECT available_quantity, produced_quantity, loaded_quantity
             FROM product_inventory_days
             WHERE delivery_date = ? AND product_id = ?
             FOR UPDATE'
        );
        $current->execute([$date, $productId]);
        $row = $current->fetch(PDO::FETCH_ASSOC) ?: [];
        $available = (int)($row['available_quantity'] ?? 0);
        $produced = (int)($row['produced_quantity'] ?? 0);
        $loaded = (int)($row['loaded_quantity'] ?? 0);
        $onBooks = $available + $loaded;

        $result = [
            'product_id' => $productId,
            'target' => $targetQuantity,
            'produced_was' => $produced,
            'produced_now' => $produced,
            'added_produced' => 0,
            'added_available' => 0,
            'changed' => false,
        ];
        if ($produced >= $targetQuantity) {
            if ($ownTransaction) {
                $db->commit();
            }
            return $result;
        }

        $addedProduced = $targetQuantity - $produced;
        $addedAvailable = max(0, $targetQuantity - $onBooks);
        $stmt = $db->prepare(
            'UPDATE product_inventory_days
             SET available_quantity = available_quantity + ?,
                 produced_quantity = produced_quantity + ?
             WHERE delivery_date = ? AND product_id = ?'
        );
        $stmt->execute([$addedAvailable, $addedProduced, $date, $productId]);
        bakery_inventory_movement($db, $date, $productId, 'production', $addedProduced, null, $notes);

        $result['produced_now'] = $produced + $addedProduced;
        $result['added_produced'] = $addedProduced;
        $result['added_available'] = $addedAvailable;
        $result['changed'] = true;
        if ($ownTransaction) {
            $db->commit();
        }
        return $result;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Backfill every product in $targets. Safe to call again; already-covered SKUs are skipped.
 *
 * @param array<int|string, int> $targets product_id => target produced quantity
 * @return array{updated:int,added_produced:int,added_available:int,products:list<array<string,mixed>>}
 */
function bakery_inventory_backfill_day_production(
    PDO $db,
    string $date,
    array $targets,
    ?string $notes = null
): array {
    $date = bakery_inventory_validate_date($date);
    $summary = [
        'updated' => 0,
        'added_produced' => 0,
        'added_available' => 0,
        'products' => [],
    ];
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        foreach ($targets as $productId => $target) {
            $productId = (int)$productId;
            $target = (int)$target;
            if ($productId <= 0 || $target <= 0) {
                continue;
            }
            $row = bakery_inventory_backfill_production($db, $date, $productId, $target, $notes);
            $summary['products'][] = $row;
            if (!empty($row['changed'])) {
                $summary['updated']++;
                $summary['added_produced'] += (int)$row['added_produced'];
                $summary['added_available'] += (int)$row['added_available'];
            }
        }
        if ($ownTransaction) {
            $db->commit();
        }
        return $summary;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function bakery_inventory_record_production(PDO $db, string $date, int $productId, int $quantity, ?string $notes = null, ?int $expectedProduced = null, int $wasteQuantity = 0): void {
    if ($productId <= 0 || $quantity < 0 || $wasteQuantity < 0 || ($quantity + $wasteQuantity) <= 0) {
        throw new InvalidArgumentException('Production or waste quantity must be at least one unit.');
    }
    bakery_inventory_validate_date($date);
    bakery_inventory_ensure_day($db, $date, $productId);
    $current = $db->prepare(
        'SELECT produced_quantity FROM product_inventory_days WHERE delivery_date = ? AND product_id = ? FOR UPDATE'
    );
    $current->execute([$date, $productId]);
    $produced = (int)$current->fetchColumn();
    if ($expectedProduced !== null && $produced !== $expectedProduced) {
        throw new RuntimeException('stale_production_count');
    }
    $stmt = $db->prepare(
        'UPDATE product_inventory_days
         SET available_quantity = available_quantity + ?, produced_quantity = produced_quantity + ?
         WHERE delivery_date = ? AND product_id = ?'
    );
    $stmt->execute([$quantity, $quantity, $date, $productId]);
    bakery_inventory_movement($db, $date, $productId, 'production', $quantity + $wasteQuantity, null, $notes);
    if ($wasteQuantity > 0) {
        bakery_inventory_movement($db, $date, $productId, 'waste', -$wasteQuantity, null, $notes ?: 'Production waste');
    }
}

/**
 * Correct or set exact total produced_quantity for a product/day (mistake recovery or exact bench count).
 * Adjusts available_quantity by the delta without driving available_quantity negative when units are loaded.
 *
 * @return array{changed:bool,product_id:int,produced_was:int,produced_now:int,available_now:int,delta:int}
 */
function bakery_inventory_set_produced_quantity(
    PDO $db,
    string $date,
    int $productId,
    int $actualProduced,
    ?string $notes = null,
    ?int $expectedProduced = null
): array {
    if ($productId <= 0 || $actualProduced < 0) {
        throw new InvalidArgumentException('Produced quantity must be zero or more.');
    }
    $date = bakery_inventory_validate_date($date);
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        bakery_inventory_ensure_day($db, $date, $productId);
        $current = $db->prepare(
            'SELECT available_quantity, produced_quantity, loaded_quantity
             FROM product_inventory_days
             WHERE delivery_date = ? AND product_id = ?
             FOR UPDATE'
        );
        $current->execute([$date, $productId]);
        $row = $current->fetch(PDO::FETCH_ASSOC) ?: [];
        $producedWas = (int)($row['produced_quantity'] ?? 0);
        $availableWas = (int)($row['available_quantity'] ?? 0);
        if ($expectedProduced !== null && $producedWas !== $expectedProduced) {
            throw new RuntimeException('stale_production_count');
        }
        $delta = $actualProduced - $producedWas;
        if ($delta === 0) {
            if ($ownTransaction) {
                $db->commit();
            }
            return [
                'changed' => false,
                'product_id' => $productId,
                'produced_was' => $producedWas,
                'produced_now' => $producedWas,
                'available_now' => $availableWas,
                'delta' => 0,
            ];
        }
        $availableDelta = $delta > 0 ? $delta : -min($availableWas, -$delta);
        $availableNow = max(0, $availableWas + $availableDelta);
        $stmt = $db->prepare(
            'UPDATE product_inventory_days
             SET available_quantity = ?, produced_quantity = ?
             WHERE delivery_date = ? AND product_id = ?'
        );
        $stmt->execute([$availableNow, $actualProduced, $date, $productId]);
        $moveNote = ($notes !== null && trim($notes) !== '')
            ? trim($notes)
            : ('Adjusted produced total: ' . $producedWas . ' -> ' . $actualProduced);
        bakery_inventory_movement($db, $date, $productId, 'production', $delta, null, $moveNote);
        if ($ownTransaction) {
            $db->commit();
        }
        return [
            'changed' => true,
            'product_id' => $productId,
            'produced_was' => $producedWas,
            'produced_now' => $actualProduced,
            'available_now' => $availableNow,
            'delta' => $delta,
        ];
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function bakery_inventory_set_count(PDO $db, string $date, int $productId, int $quantity, ?string $notes = null): void {
    if ($productId <= 0 || $quantity < 0) {
        throw new InvalidArgumentException('Count quantity cannot be negative.');
    }
    bakery_inventory_validate_date($date);
    bakery_inventory_ensure_day($db, $date, $productId);
    $current = $db->prepare(
        'SELECT available_quantity FROM product_inventory_days WHERE delivery_date = ? AND product_id = ? FOR UPDATE'
    );
    $current->execute([$date, $productId]);
    $oldQuantity = (int)$current->fetchColumn();
    $stmt = $db->prepare(
        'UPDATE product_inventory_days SET available_quantity = ?, counted_quantity = ? WHERE delivery_date = ? AND product_id = ?'
    );
    $stmt->execute([$quantity, $quantity, $date, $productId]);
    bakery_inventory_movement($db, $date, $productId, 'count', $quantity - $oldQuantity, null, $notes);
}

/**
 * Van left: open stops on this driver/date become out_for_delivery.
 * Cancelled, failed, and already-delivered assignments stay off the van.
 * Assignments remain pending until the driver is at the stop (in_transit locks reorder).
 */
function bakery_inventory_mark_open_stops_out_for_delivery(PDO $db, int $driverId, string $date): void
{
    bakery_inventory_validate_date($date);
    if ($driverId <= 0) {
        return;
    }
    $db->prepare(
        "UPDATE daily_orders do
         INNER JOIN daily_order_assignments doa ON doa.daily_order_id = do.id
         SET do.status = 'out_for_delivery'
         WHERE doa.driver_id = ?
           AND doa.delivery_date = ?
           AND do.status NOT IN ('delivered', 'invoiced')
           AND COALESCE(doa.delivery_status, 'pending') NOT IN ('cancelled', 'delivered', 'failed')"
    )->execute([$driverId, $date]);
}

/**
 * Save the final pickup quantities for one driver, returning stock for any reduced load.
 *
 * Pickup quantities are always saved as entered. When warehouse stock is short,
 * the confirmed excess is first counted into finished-goods custody, then loaded.
 * This keeps available + loaded inventory and the movement ledger balanced when
 * product was physically supplied from a store or another source.
 */
function bakery_inventory_save_driver_load(PDO $db, string $date, int $driverId, array $quantities, ?string $notes = null): void {
    if ($driverId <= 0) {
        throw new InvalidArgumentException('Choose a driver.');
    }
    bakery_inventory_validate_date($date);
    foreach ($quantities as $productId => $quantity) {
        if ((int)$productId <= 0 || filter_var($quantity, FILTER_VALIDATE_INT) === false || (int)$quantity < 0) {
            throw new InvalidArgumentException('Load quantities must be whole numbers of zero or more.');
        }
    }

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) $db->beginTransaction();
    try {
        $loadStmt = $db->prepare(
            'SELECT id, status FROM driver_loads WHERE driver_id = ? AND delivery_date = ? FOR UPDATE'
        );
        $loadStmt->execute([$driverId, $date]);
        $loadRow = $loadStmt->fetch(PDO::FETCH_ASSOC);
        $loadId = $loadRow ? (int)$loadRow['id'] : 0;
        if ($loadRow && (string)$loadRow['status'] === 'reconciled') {
            throw new RuntimeException(
                'This driver route is already closed out. Reopen the closeout before changing pickup quantities.'
            );
        }
        $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
        if (!$loadId) {
            $insert = $db->prepare('INSERT INTO driver_loads (driver_id, delivery_date, notes, created_by_user_id) VALUES (?, ?, ?, ?)');
            $insert->execute([$driverId, $date, $notes, $user['id'] ?? null]);
            $loadId = (int)$db->lastInsertId();
        } else {
            $db->prepare('UPDATE driver_loads SET notes = ? WHERE id = ?')->execute([$notes, $loadId]);
        }

        $oldStmt = $db->prepare('SELECT loaded_quantity FROM driver_load_items WHERE driver_load_id = ? AND product_id = ? FOR UPDATE');
        $stockStmt = $db->prepare('SELECT available_quantity FROM product_inventory_days WHERE delivery_date = ? AND product_id = ? FOR UPDATE');
        $sourceStockUpdate = $db->prepare('UPDATE product_inventory_days SET available_quantity = available_quantity + ? WHERE delivery_date = ? AND product_id = ?');
        $stockUpdate = $db->prepare('UPDATE product_inventory_days SET available_quantity = available_quantity - ?, loaded_quantity = loaded_quantity + ? WHERE delivery_date = ? AND product_id = ?');
        $itemUpdate = $db->prepare('INSERT INTO driver_load_items (driver_load_id, product_id, loaded_quantity) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE loaded_quantity = VALUES(loaded_quantity)');
        foreach ($quantities as $productId => $rawQuantity) {
            $productId = (int)$productId;
            $quantity = (int)$rawQuantity;
            bakery_inventory_ensure_day($db, $date, $productId);
            $oldStmt->execute([$loadId, $productId]);
            $oldQuantity = (int)$oldStmt->fetchColumn();
            $delta = $quantity - $oldQuantity;
            if ($delta > 0) {
                $stockStmt->execute([$date, $productId]);
                $available = max(0, (int)$stockStmt->fetchColumn());
                $reserved = min($delta, $available);
                $override = $delta - $reserved;
                if ($reserved > 0) {
                    $stockUpdate->execute([$reserved, $reserved, $date, $productId]);
                    bakery_inventory_movement($db, $date, $productId, 'load', -$reserved, $driverId, $notes);
                }
                if ($override > 0) {
                    $sourceNote = trim(($notes ?? '') !== '' ? ($notes . ' - ') : '')
                        . "External load source: counted {$override} unit(s) into finished-goods custody.";
                    $loadNote = trim(($notes ?? '') !== '' ? ($notes . ' - ') : '')
                        . "Loaded {$override} externally supplied unit(s).";
                    $sourceStockUpdate->execute([$override, $date, $productId]);
                    bakery_inventory_movement($db, $date, $productId, 'count', $override, $driverId, $sourceNote);
                    $stockUpdate->execute([$override, $override, $date, $productId]);
                    bakery_inventory_movement($db, $date, $productId, 'load', -$override, $driverId, $loadNote);
                }
            } elseif ($delta < 0) {
                $stockUpdate->execute([$delta, $delta, $date, $productId]);
                bakery_inventory_movement($db, $date, $productId, 'load_correction', -$delta, $driverId, $notes);
            }
            $itemUpdate->execute([$loadId, $productId, $quantity]);
        }
        bakery_inventory_mark_open_stops_out_for_delivery($db, $driverId, $date);
        if (!function_exists('bakery_customer_notify_out_for_delivery_batch')) {
            require_once __DIR__ . '/customer_notifications.php';
        }
        if (function_exists('bakery_customer_notify_out_for_delivery_batch')) {
            bakery_customer_notify_out_for_delivery_batch($db, $driverId, $date);
        }

        if ($ownTransaction) $db->commit();
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * Delivered units still with the customer for one driver/product on an operating date.
 * Line delivered_quantity is pieces handed over; door credits are subtracted so
 * closeout does not treat credited loaves as sold or leftover on the van.
 *
 * @return array<int, int> product_id => net delivered units
 */
function bakery_inventory_driver_delivered_by_product(PDO $db, string $date, int $driverId): array {
    bakery_inventory_validate_date($date);
    $hasDeliveredQty = function_exists('column_exists')
        && column_exists($db, 'daily_order_items', 'delivered_quantity');
    $deliveredExpr = $hasDeliveredQty
        ? 'COALESCE(doi.delivered_quantity, doi.quantity)'
        : 'doi.quantity';

    $stmt = $db->prepare(
        "SELECT doi.product_id, COALESCE(SUM({$deliveredExpr}), 0) AS delivered_quantity
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         JOIN daily_order_items doi ON doi.daily_order_id = do.id
         WHERE doa.driver_id = ?
           AND doa.delivery_date = ?
           AND do.order_date = doa.delivery_date
           AND doa.delivery_status = 'delivered'
           AND do.status IN ('delivered', 'invoiced')"
        . bakery_order_goods_only_sql($db, 'doi') . "
         GROUP BY doi.product_id"
    );
    $stmt->execute([$driverId, $date]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['product_id']] = (int)$row['delivered_quantity'];
    }

    foreach (bakery_inventory_driver_credits_by_product($db, $date, $driverId) as $productId => $qty) {
        $productId = (int)$productId;
        $qty = (int)$qty;
        if ($qty <= 0) {
            continue;
        }
        $out[$productId] = max(0, (int)($out[$productId] ?? 0) - $qty);
    }
    return $out;
}

/**
 * Door credits already returned at confirm for one driver/date, by product.
 *
 * @return array<int, int> product_id => credited units
 */
function bakery_inventory_driver_credits_by_product(PDO $db, string $date, int $driverId): array {
    bakery_inventory_validate_date($date);
    if (!function_exists('column_exists') || !column_exists($db, 'daily_orders', 'credits_taken_back')) {
        return [];
    }

    $creditStmt = $db->prepare(
        "SELECT do.id, do.credits_taken_back
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         WHERE doa.driver_id = ?
           AND doa.delivery_date = ?
           AND do.order_date = doa.delivery_date
           AND doa.delivery_status = 'delivered'
           AND do.status IN ('delivered', 'invoiced')
           AND do.credits_taken_back > 0"
    );
    $creditStmt->execute([$driverId, $date]);
    $out = [];
    foreach ($creditStmt->fetchAll(PDO::FETCH_ASSOC) as $order) {
        $alloc = bakery_inventory_allocate_delivery_credits(
            $db,
            (int)$order['id'],
            (int)$order['credits_taken_back']
        );
        foreach ($alloc['by_product'] as $productId => $qty) {
            $productId = (int)$productId;
            $qty = (int)$qty;
            if ($qty <= 0) {
                continue;
            }
            $out[$productId] = (int)($out[$productId] ?? 0) + $qty;
        }
    }
    return $out;
}

/**
 * Allocate header credits_taken_back against delivered line units.
 *
 * Rule: walk daily_order_items in ascending id. Each line contributes
 * min(remaining credits, delivered_quantity), using ordered quantity when
 * delivered_quantity is still null. Credits never exceed a line's delivered
 * units. Single-product orders allocate entirely to that product.
 *
 * @return array{credits:int, remaining:int, lines:list<array<string,mixed>>, by_product:array<int,int>}
 */
function bakery_inventory_allocate_delivery_credits(
    PDO $db,
    int $dailyOrderId,
    ?int $creditsTakenBack = null
): array {
    if ($creditsTakenBack === null) {
        $header = $db->prepare('SELECT credits_taken_back FROM daily_orders WHERE id = ?');
        $header->execute([$dailyOrderId]);
        $creditsTakenBack = (int)$header->fetchColumn();
    }
    $creditsTakenBack = max(0, (int)$creditsTakenBack);

    $itemStmt = $db->prepare(
        'SELECT doi.id, doi.product_id, doi.quantity, doi.delivered_quantity, p.name AS product_name
         FROM daily_order_items doi
         JOIN products p ON p.id = doi.product_id
         WHERE doi.daily_order_id = ?'
        . bakery_order_goods_only_sql($db, 'doi')
        // Door credits are pan dulce pieces taken back, never barras or bolillos (128).
        . (function_exists('column_exists') && column_exists($db, 'products', 'counted_separately')
            ? ' AND COALESCE(p.counted_separately, 0) = 0'
            : '') . '
         ORDER BY doi.id ASC'
    );
    $itemStmt->execute([$dailyOrderId]);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    $remaining = $creditsTakenBack;
    $lines = [];
    $byProduct = [];
    foreach ($items as $item) {
        $delivered = ($item['delivered_quantity'] !== null && $item['delivered_quantity'] !== '')
            ? (int)$item['delivered_quantity']
            : (int)$item['quantity'];
        $delivered = max(0, $delivered);
        $take = min($remaining, $delivered);
        $remaining -= $take;
        $productId = (int)$item['product_id'];
        $lines[] = [
            'item_id' => (int)$item['id'],
            'product_id' => $productId,
            'product_name' => (string)$item['product_name'],
            'delivered_quantity' => $delivered,
            'credit_quantity' => $take,
        ];
        if ($take > 0) {
            $byProduct[$productId] = (int)($byProduct[$productId] ?? 0) + $take;
        }
    }

    return [
        'credits' => $creditsTakenBack,
        'remaining' => $remaining,
        'lines' => $lines,
        'by_product' => $byProduct,
    ];
}

/**
 * Posted door-credit return quantities for one order (sum of ledger deltas).
 *
 * @return array<int, int> product_id => quantity_delta sum
 */
function bakery_inventory_posted_credit_returns_by_product(PDO $db, int $dailyOrderId, string $date): array {
    if (!bakery_inventory_ready($db) || $dailyOrderId <= 0) {
        return [];
    }
    $note = bakery_inventory_credit_return_note($dailyOrderId);
    $hasOrderCol = function_exists('column_exists')
        && column_exists($db, 'inventory_movements', 'daily_order_id');
    if ($hasOrderCol) {
        $stmt = $db->prepare(
            "SELECT product_id, COALESCE(SUM(quantity_delta), 0) AS qty
             FROM inventory_movements
             WHERE delivery_date = ?
               AND movement_type = 'return'
               AND daily_order_id = ?
               AND notes = ?
             GROUP BY product_id"
        );
        $stmt->execute([$date, $dailyOrderId, $note]);
    } else {
        $stmt = $db->prepare(
            "SELECT product_id, COALESCE(SUM(quantity_delta), 0) AS qty
             FROM inventory_movements
             WHERE delivery_date = ?
               AND movement_type = 'return'
               AND notes = ?
             GROUP BY product_id"
        );
        $stmt->execute([$date, $note]);
    }
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['product_id']] = (int)$row['qty'];
    }
    return $out;
}

/**
 * Post (or delta-adjust) FG return movements for door credits on one order.
 * Increases available_quantity and releases loaded custody for credited units.
 * Safe to call again: additional returns match the current allocation.
 *
 * @return array{credits:int, by_product:array<int,int>, posted_delta:array<int,int>}
 */
function bakery_inventory_record_delivery_credit_returns(
    PDO $db,
    int $dailyOrderId,
    int $creditsTakenBack,
    ?int $driverId = null
): array {
    $creditsTakenBack = max(0, $creditsTakenBack);
    $empty = [
        'credits' => $creditsTakenBack,
        'by_product' => [],
        'posted_delta' => [],
    ];
    if (!bakery_inventory_ready($db) || $dailyOrderId <= 0) {
        return $empty;
    }

    $orderStmt = $db->prepare('SELECT order_date FROM daily_orders WHERE id = ?');
    $orderStmt->execute([$dailyOrderId]);
    $orderDate = (string)$orderStmt->fetchColumn();
    if ($orderDate === '') {
        throw new RuntimeException('Order not found');
    }
    $date = bakery_inventory_validate_date($orderDate);

    if ($driverId === null || $driverId <= 0) {
        $drv = $db->prepare(
            'SELECT driver_id FROM daily_order_assignments
             WHERE daily_order_id = ? ORDER BY id DESC LIMIT 1'
        );
        $drv->execute([$dailyOrderId]);
        $driverId = (int)$drv->fetchColumn();
        if ($driverId <= 0) {
            $driverId = null;
        }
    }

    $alloc = bakery_inventory_allocate_delivery_credits($db, $dailyOrderId, $creditsTakenBack);
    if ($alloc['remaining'] > 0) {
        throw new RuntimeException(
            'Credits taken back exceed delivered line quantities for this order.'
        );
    }

    $desired = $alloc['by_product'];
    $posted = bakery_inventory_posted_credit_returns_by_product($db, $dailyOrderId, $date);
    $productIds = array_unique(array_merge(array_keys($desired), array_keys($posted)));

    // Closeout already balanced this van: loaded = delivered + returned +
    // waste + door credits. Changing door credits afterwards would move stock
    // the closeout no longer sees, so it is refused like a pickup change.
    $creditsChange = false;
    foreach ($productIds as $creditProductId) {
        if ((int)($desired[$creditProductId] ?? 0) !== (int)($posted[$creditProductId] ?? 0)) {
            $creditsChange = true;
            break;
        }
    }
    if ($creditsChange && $driverId !== null && $driverId > 0 && table_exists($db, 'driver_loads')) {
        $closed = $db->prepare(
            "SELECT 1 FROM driver_loads
             WHERE driver_id = ? AND delivery_date = ? AND status = 'reconciled'
             LIMIT 1"
        );
        $closed->execute([$driverId, $date]);
        if ($closed->fetchColumn()) {
            throw new RuntimeException(
                'This driver route is already closed out. Reopen the closeout before changing credits taken back.'
            );
        }
    }
    $deltas = [];
    $note = bakery_inventory_credit_return_note($dailyOrderId);

    $stockUpdate = $db->prepare(
        'UPDATE product_inventory_days
         SET available_quantity = available_quantity + ?,
             loaded_quantity = loaded_quantity - ?
         WHERE delivery_date = ? AND product_id = ?'
    );
    $lockStmt = $db->prepare(
        'SELECT available_quantity, loaded_quantity
         FROM product_inventory_days
         WHERE delivery_date = ? AND product_id = ?
         FOR UPDATE'
    );

    foreach ($productIds as $productId) {
        $productId = (int)$productId;
        if ($productId <= 0) {
            continue;
        }
        $delta = (int)($desired[$productId] ?? 0) - (int)($posted[$productId] ?? 0);
        if ($delta === 0) {
            continue;
        }
        bakery_inventory_ensure_day($db, $date, $productId);
        $lockStmt->execute([$date, $productId]);
        $lockStmt->fetch(PDO::FETCH_ASSOC);
        $stockUpdate->execute([$delta, $delta, $date, $productId]);
        bakery_inventory_movement(
            $db,
            $date,
            $productId,
            'return',
            $delta,
            $driverId,
            $note,
            $dailyOrderId
        );
        $deltas[$productId] = $delta;
    }

    return [
        'credits' => $creditsTakenBack,
        'by_product' => $desired,
        'posted_delta' => $deltas,
    ];
}

/**
 * Open stop counts for a driver on the operating date (blocks closeout).
 *
 * @return array{pending:int,in_transit:int,failed:int,open:int}
 */
function bakery_inventory_driver_open_stops(PDO $db, string $date, int $driverId): array {
    $stmt = $db->prepare(
        "SELECT
            SUM(CASE WHEN doa.delivery_status = 'pending' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN doa.delivery_status = 'in_transit' THEN 1 ELSE 0 END) AS in_transit,
            SUM(CASE WHEN doa.delivery_status = 'failed' THEN 1 ELSE 0 END) AS failed
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         WHERE doa.driver_id = ?
           AND doa.delivery_date = ?
           AND do.order_date = doa.delivery_date
           AND doa.delivery_status <> 'cancelled'"
    );
    $stmt->execute([$driverId, $date]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $pending = (int)($row['pending'] ?? 0);
    $inTransit = (int)($row['in_transit'] ?? 0);
    $failed = (int)($row['failed'] ?? 0);
    return [
        'pending' => $pending,
        'in_transit' => $inTransit,
        'failed' => $failed,
        'open' => $pending + $inTransit,
    ];
}

/**
 * Build per-product closeout lines for one driver on the operating date.
 *
 * @return list<array<string,mixed>>
 */
function bakery_inventory_closeout_lines(PDO $db, string $date, int $driverId): array {
    bakery_inventory_validate_date($date);
    $deliveredByProduct = bakery_inventory_driver_delivered_by_product($db, $date, $driverId);
    $creditsByProduct = bakery_inventory_driver_credits_by_product($db, $date, $driverId);
    $hasWasteCol = bakery_inventory_closeout_ready($db);

    $stmt = $db->prepare(
        'SELECT li.product_id, p.name AS product_name,
                li.loaded_quantity, li.returned_quantity'
        . ($hasWasteCol ? ', li.wasted_quantity' : ', 0 AS wasted_quantity')
        . ', dl.status AS load_status
         FROM driver_loads dl
         JOIN driver_load_items li ON li.driver_load_id = dl.id
         JOIN products p ON p.id = li.product_id
         WHERE dl.driver_id = ? AND dl.delivery_date = ?
         ORDER BY p.name'
    );
    $stmt->execute([$driverId, $date]);
    $lines = [];
    $seen = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $productId = (int)$row['product_id'];
        $seen[$productId] = true;
        $loaded = (int)$row['loaded_quantity'];
        $delivered = (int)($deliveredByProduct[$productId] ?? 0);
        $credits = (int)($creditsByProduct[$productId] ?? 0);
        $returned = (int)$row['returned_quantity'];
        $wasted = (int)$row['wasted_quantity'];
        $isReconciled = (string)$row['load_status'] === 'reconciled';
        $remaining = max(0, $loaded - $delivered - $credits);
        $lines[] = [
            'product_id' => $productId,
            'product_name' => (string)$row['product_name'],
            'loaded_quantity' => $loaded,
            'delivered_quantity' => $delivered,
            'credits_quantity' => $credits,
            'returned_quantity' => $isReconciled ? $returned : $remaining,
            'wasted_quantity' => $isReconciled ? $wasted : 0,
            'suggested_returned' => $remaining,
            'balance' => $loaded - $delivered - $credits - ($isReconciled ? $returned : $remaining) - ($isReconciled ? $wasted : 0),
        ];
    }

    // Include delivered-only products (under-loaded vans) so the math is visible.
    foreach ($deliveredByProduct as $productId => $delivered) {
        if (isset($seen[$productId]) || $delivered <= 0) {
            continue;
        }
        $nameStmt = $db->prepare('SELECT name FROM products WHERE id = ?');
        $nameStmt->execute([$productId]);
        $credits = (int)($creditsByProduct[$productId] ?? 0);
        $lines[] = [
            'product_id' => $productId,
            'product_name' => (string)($nameStmt->fetchColumn() ?: ('Product #' . $productId)),
            'loaded_quantity' => 0,
            'delivered_quantity' => $delivered,
            'credits_quantity' => $credits,
            'returned_quantity' => 0,
            'wasted_quantity' => 0,
            'suggested_returned' => 0,
            'balance' => 0 - $delivered - $credits,
        ];
    }

    usort($lines, static function ($a, $b) {
        return strcasecmp((string)$a['product_name'], (string)$b['product_name']);
    });
    return $lines;
}

/**
 * Board summary: every driver with a load or assignments for the operating date.
 *
 * @return list<array<string,mixed>>
 */
function bakery_inventory_closeout_board(PDO $db, string $date): array {
    bakery_inventory_validate_date($date);
    if (!bakery_inventory_ready($db)) {
        return [];
    }

    $drivers = [];
    $assignStmt = $db->prepare(
        "SELECT doa.driver_id, d.name AS driver_name,
                COUNT(DISTINCT doa.daily_order_id) AS stop_count,
                SUM(CASE WHEN doa.delivery_status IN ('pending','in_transit') THEN 1 ELSE 0 END) AS open_stops,
                SUM(CASE WHEN doa.delivery_status = 'delivered' THEN 1 ELSE 0 END) AS delivered_stops,
                SUM(CASE WHEN doa.delivery_status = 'failed' THEN 1 ELSE 0 END) AS failed_stops
         FROM daily_order_assignments doa
         JOIN drivers d ON d.id = doa.driver_id
         JOIN daily_orders do ON do.id = doa.daily_order_id
         WHERE doa.delivery_date = ?
           AND do.order_date = doa.delivery_date
           AND doa.delivery_status <> 'cancelled'
         GROUP BY doa.driver_id, d.name"
    );
    $assignStmt->execute([$date]);
    foreach ($assignStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $drivers[(int)$row['driver_id']] = [
            'driver_id' => (int)$row['driver_id'],
            'driver_name' => (string)$row['driver_name'],
            'stop_count' => (int)$row['stop_count'],
            'open_stops' => (int)$row['open_stops'],
            'delivered_stops' => (int)$row['delivered_stops'],
            'failed_stops' => (int)$row['failed_stops'],
            'loaded_units' => 0,
            'load_status' => null,
            'load_id' => null,
            'needs_closeout' => false,
            'is_reconciled' => false,
        ];
    }

    $loadStmt = $db->prepare(
        'SELECT dl.id, dl.driver_id, dl.status, d.name AS driver_name,
                COALESCE(SUM(li.loaded_quantity), 0) AS loaded_units
         FROM driver_loads dl
         JOIN drivers d ON d.id = dl.driver_id
         LEFT JOIN driver_load_items li ON li.driver_load_id = dl.id
         WHERE dl.delivery_date = ?
         GROUP BY dl.id, dl.driver_id, dl.status, d.name'
    );
    $loadStmt->execute([$date]);
    foreach ($loadStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $driverId = (int)$row['driver_id'];
        if (!isset($drivers[$driverId])) {
            $drivers[$driverId] = [
                'driver_id' => $driverId,
                'driver_name' => (string)$row['driver_name'],
                'stop_count' => 0,
                'open_stops' => 0,
                'delivered_stops' => 0,
                'failed_stops' => 0,
                'loaded_units' => 0,
                'load_status' => null,
                'load_id' => null,
                'needs_closeout' => false,
                'is_reconciled' => false,
            ];
        }
        $drivers[$driverId]['load_id'] = (int)$row['id'];
        $drivers[$driverId]['load_status'] = (string)$row['status'];
        $drivers[$driverId]['loaded_units'] = (int)$row['loaded_units'];
        $drivers[$driverId]['is_reconciled'] = (string)$row['status'] === 'reconciled';
    }

    $board = [];
    foreach ($drivers as $driver) {
        $hasLoad = (int)$driver['loaded_units'] > 0 || !empty($driver['load_id']);
        $hasWork = (int)$driver['stop_count'] > 0;
        $driver['needs_closeout'] = $hasWork && $hasLoad && empty($driver['is_reconciled']);
        // Drivers with stops but no load row still need attention if they delivered product.
        if ($hasWork && !$hasLoad && (int)$driver['delivered_stops'] > 0) {
            $driver['needs_closeout'] = true;
        }
        $board[] = $driver;
    }

    usort($board, static function ($a, $b) {
        return strcasecmp((string)$a['driver_name'], (string)$b['driver_name']);
    });
    return $board;
}

/**
 * Count drivers still needing route closeout for Daily Run gating.
 *
 * @return array{unreconciled:int,open_routes:int,reconciled:int,drivers_with_loads:int}
 */
function bakery_inventory_closeout_stats(PDO $db, string $date): array {
    $board = bakery_inventory_closeout_board($db, $date);
    $unreconciled = 0;
    $reconciled = 0;
    $withLoads = 0;
    foreach ($board as $row) {
        if ((int)$row['loaded_units'] > 0 || !empty($row['load_id'])) {
            $withLoads++;
        }
        if (!empty($row['is_reconciled'])) {
            $reconciled++;
        } elseif (!empty($row['needs_closeout'])) {
            $unreconciled++;
        }
    }
    return [
        'unreconciled' => $unreconciled,
        'open_routes' => $unreconciled,
        'reconciled' => $reconciled,
        'drivers_with_loads' => $withLoads,
    ];
}

/**
 * Reconcile one driver's load: loaded = delivered + returned + wasted + door credits.
 * Posts van return / waste / delivery movements on the FG ledger and marks the load reconciled.
 * Door credits were already posted at confirm and must not be returned again.
 *
 * @param array<int, array{returned?:int|string, wasted?:int|string}> $lines product_id => quantities
 * @param bool $allowOpenStops Driver closeout only, after the driver confirms stops are still open.
 *                             Managers leave this false. The van math below is unchanged.
 */
function bakery_inventory_reconcile_driver_load(
    PDO $db,
    string $date,
    int $driverId,
    array $lines,
    ?string $notes = null,
    bool $allowOpenStops = false
): void {
    if ($driverId <= 0) {
        throw new InvalidArgumentException('Choose a driver.');
    }
    if (!bakery_inventory_closeout_ready($db)) {
        throw new RuntimeException('Route closeout is not installed. Run the database migrations first.');
    }
    bakery_inventory_validate_date($date);

    $open = bakery_inventory_driver_open_stops($db, $date, $driverId);
    if ($open['open'] > 0 && !$allowOpenStops) {
        throw new RuntimeException(
            'Finish or resolve open stops before closing this route ('
            . $open['open'] . ' still pending or in transit).'
        );
    }

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        $loadStmt = $db->prepare(
            'SELECT id, status FROM driver_loads WHERE driver_id = ? AND delivery_date = ? FOR UPDATE'
        );
        $loadStmt->execute([$driverId, $date]);
        $load = $loadStmt->fetch(PDO::FETCH_ASSOC);
        if (!$load) {
            throw new RuntimeException('No pickup load exists for this driver on this date.');
        }
        $loadId = (int)$load['id'];
        if ((string)$load['status'] === 'reconciled') {
            throw new RuntimeException('This route is already closed out.');
        }

        $itemStmt = $db->prepare(
            'SELECT product_id, loaded_quantity, returned_quantity, wasted_quantity
             FROM driver_load_items WHERE driver_load_id = ? FOR UPDATE'
        );
        $itemStmt->execute([$loadId]);
        $items = [];
        foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[(int)$row['product_id']] = $row;
        }

        $deliveredByProduct = bakery_inventory_driver_delivered_by_product($db, $date, $driverId);
        $creditsByProduct = bakery_inventory_driver_credits_by_product($db, $date, $driverId);
        // Only reconcile products on the load (plus any explicit line overrides).
        $productIds = array_unique(array_merge(
            array_keys($items),
            array_map('intval', array_keys($lines)),
            array_keys($creditsByProduct)
        ));

        $stockUpdate = $db->prepare(
            'UPDATE product_inventory_days
             SET available_quantity = available_quantity + ?,
                 loaded_quantity = loaded_quantity - ?
             WHERE delivery_date = ? AND product_id = ?'
        );
        $itemUpdate = $db->prepare(
            'UPDATE driver_load_items
             SET returned_quantity = ?, wasted_quantity = ?
             WHERE driver_load_id = ? AND product_id = ?'
        );
        $itemInsert = $db->prepare(
            'INSERT INTO driver_load_items (driver_load_id, product_id, loaded_quantity, returned_quantity, wasted_quantity)
             VALUES (?, ?, 0, ?, ?)'
        );

        $totalReturned = 0;
        $totalWasted = 0;
        $totalDelivered = 0;

        foreach ($productIds as $productId) {
            $productId = (int)$productId;
            if ($productId <= 0) {
                continue;
            }
            $loaded = (int)($items[$productId]['loaded_quantity'] ?? 0);
            $delivered = (int)($deliveredByProduct[$productId] ?? 0);
            $credits = (int)($creditsByProduct[$productId] ?? 0);
            $raw = $lines[$productId] ?? $lines[(string)$productId] ?? [];
            if (!is_array($raw)) {
                $raw = [];
            }
            $returned = filter_var($raw['returned'] ?? 0, FILTER_VALIDATE_INT);
            $wasted = filter_var($raw['wasted'] ?? 0, FILTER_VALIDATE_INT);
            if ($returned === false || $returned < 0 || $wasted === false || $wasted < 0) {
                throw new InvalidArgumentException('Returned and waste quantities must be whole numbers of zero or more.');
            }

            if ($loaded === 0 && $delivered === 0 && $returned === 0 && $wasted === 0 && $credits === 0) {
                continue;
            }

            if ($delivered + $returned + $wasted + $credits !== $loaded) {
                $nameStmt = $db->prepare('SELECT name FROM products WHERE id = ?');
                $nameStmt->execute([$productId]);
                $productName = (string)($nameStmt->fetchColumn() ?: ('Product #' . $productId));
                throw new RuntimeException(
                    "Closeout must balance for {$productName}: loaded {$loaded} ≠ delivered {$delivered} + returned {$returned} + waste {$wasted} + door credits {$credits}."
                );
            }

            bakery_inventory_ensure_day($db, $date, $productId);
            $lock = $db->prepare(
                'SELECT available_quantity, loaded_quantity FROM product_inventory_days
                 WHERE delivery_date = ? AND product_id = ? FOR UPDATE'
            );
            $lock->execute([$date, $productId]);
            $lock->fetch(PDO::FETCH_ASSOC);

            $noteBase = trim((string)($notes ?? ''));

            if ($returned > 0) {
                // Return van stock to warehouse availability.
                $stockUpdate->execute([$returned, $returned, $date, $productId]);
                bakery_inventory_movement(
                    $db,
                    $date,
                    $productId,
                    'return',
                    $returned,
                    $driverId,
                    $noteBase !== '' ? $noteBase : 'Route closeout return'
                );
            }
            if ($wasted > 0) {
                // Waste leaves loaded custody without returning to available.
                $stockUpdate->execute([0, $wasted, $date, $productId]);
                bakery_inventory_movement(
                    $db,
                    $date,
                    $productId,
                    'waste',
                    -$wasted,
                    $driverId,
                    $noteBase !== '' ? $noteBase : 'Route closeout waste'
                );
            }
            if ($delivered > 0) {
                // Delivered units exit loaded custody (sold / left with customers).
                $stockUpdate->execute([0, $delivered, $date, $productId]);
                bakery_inventory_movement(
                    $db,
                    $date,
                    $productId,
                    'delivery',
                    -$delivered,
                    $driverId,
                    $noteBase !== '' ? $noteBase : 'Route closeout delivered'
                );
            }

            if (isset($items[$productId])) {
                $itemUpdate->execute([$returned, $wasted, $loadId, $productId]);
            } else {
                $itemInsert->execute([$loadId, $productId, $returned, $wasted]);
            }

            $totalReturned += $returned;
            $totalWasted += $wasted;
            $totalDelivered += $delivered;
        }

        $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
        $hasReconciledAt = function_exists('column_exists')
            && column_exists($db, 'driver_loads', 'reconciled_at');
        if ($hasReconciledAt) {
            $db->prepare(
                'UPDATE driver_loads
                 SET status = ?, notes = COALESCE(?, notes),
                     reconciled_at = CURRENT_TIMESTAMP,
                     reconciled_by_user_id = ?
                 WHERE id = ?'
            )->execute(['reconciled', $notes, $user['id'] ?? null, $loadId]);
        } else {
            $db->prepare(
                'UPDATE driver_loads SET status = ?, notes = COALESCE(?, notes) WHERE id = ?'
            )->execute(['reconciled', $notes, $loadId]);
        }

        if (function_exists('bakery_record_operational_event')) {
            $eventType = defined('BAKERY_OP_DRIVER_ROUTE_CLOSED')
                ? BAKERY_OP_DRIVER_ROUTE_CLOSED
                : 'driver_route_closed';
            bakery_record_operational_event($db, $eventType,
                'Closed route for driver #' . $driverId, [
                'operational_date' => $date,
                'driver_id' => $driverId,
                'metadata' => [
                    'returned_units' => $totalReturned,
                    'wasted_units' => $totalWasted,
                    'delivered_units' => $totalDelivered,
                ],
            ]);
        }

        if ($ownTransaction) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Reopen a reconciled driver load and reverse the closeout ledger effects
 * so pickup/closeout can be corrected.
 */
function bakery_inventory_reopen_driver_closeout(PDO $db, string $date, int $driverId): void {
    if ($driverId <= 0) {
        throw new InvalidArgumentException('Choose a driver.');
    }
    if (!bakery_inventory_closeout_ready($db)) {
        throw new RuntimeException('Route closeout is not installed. Run the database migrations first.');
    }
    bakery_inventory_validate_date($date);

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        $stmt = $db->prepare(
            'SELECT id, status FROM driver_loads WHERE driver_id = ? AND delivery_date = ? FOR UPDATE'
        );
        $stmt->execute([$driverId, $date]);
        $load = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$load) {
            throw new RuntimeException('No pickup load exists for this driver on this date.');
        }
        if ((string)$load['status'] !== 'reconciled') {
            throw new RuntimeException('This route is not closed out.');
        }
        $loadId = (int)$load['id'];

        $itemStmt = $db->prepare(
            'SELECT product_id, loaded_quantity, returned_quantity, wasted_quantity
             FROM driver_load_items WHERE driver_load_id = ? FOR UPDATE'
        );
        $itemStmt->execute([$loadId]);
        $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
        $deliveredByProduct = bakery_inventory_driver_delivered_by_product($db, $date, $driverId);

        $stockUpdate = $db->prepare(
            'UPDATE product_inventory_days
             SET available_quantity = available_quantity + ?,
                 loaded_quantity = loaded_quantity + ?
             WHERE delivery_date = ? AND product_id = ?'
        );
        $clearItem = $db->prepare(
            'UPDATE driver_load_items
             SET returned_quantity = 0, wasted_quantity = 0
             WHERE driver_load_id = ? AND product_id = ?'
        );

        foreach ($items as $row) {
            $productId = (int)$row['product_id'];
            $loaded = (int)$row['loaded_quantity'];
            $returned = (int)$row['returned_quantity'];
            $wasted = (int)$row['wasted_quantity'];
            $delivered = (int)($deliveredByProduct[$productId] ?? max(0, $loaded - $returned - $wasted));

            bakery_inventory_ensure_day($db, $date, $productId);
            $lock = $db->prepare(
                'SELECT id FROM product_inventory_days WHERE delivery_date = ? AND product_id = ? FOR UPDATE'
            );
            $lock->execute([$date, $productId]);

            if ($returned > 0) {
                // Undo return: take back from available into loaded.
                $stockUpdate->execute([-$returned, $returned, $date, $productId]);
                bakery_inventory_movement(
                    $db, $date, $productId, 'return', -$returned, $driverId, 'Reopen route closeout'
                );
            }
            if ($wasted > 0) {
                $stockUpdate->execute([0, $wasted, $date, $productId]);
                bakery_inventory_movement(
                    $db, $date, $productId, 'waste', $wasted, $driverId, 'Reopen route closeout'
                );
            }
            if ($delivered > 0) {
                $stockUpdate->execute([0, $delivered, $date, $productId]);
                bakery_inventory_movement(
                    $db, $date, $productId, 'delivery', $delivered, $driverId, 'Reopen route closeout'
                );
            }
            $clearItem->execute([$loadId, $productId]);
        }

        $hasReconciledAt = function_exists('column_exists')
            && column_exists($db, 'driver_loads', 'reconciled_at');
        if ($hasReconciledAt) {
            $db->prepare(
                'UPDATE driver_loads
                 SET status = ?, reconciled_at = NULL, reconciled_by_user_id = NULL
                 WHERE id = ?'
            )->execute(['loaded', $loadId]);
        } else {
            $db->prepare('UPDATE driver_loads SET status = ? WHERE id = ?')
                ->execute(['loaded', $loadId]);
        }

        if ($ownTransaction) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Packer count: set warehouse on-hand and keep produced at least on-hand + loaded.
 *
 * @return array{product_id:int,on_hand:int,available:int,produced:int,loaded:int,changed:bool}
 */
function bakery_inventory_set_finished_on_hand(
    PDO $db,
    string $date,
    int $productId,
    int $onHand,
    ?string $notes = null
): array {
    if ($productId <= 0 || $onHand < 0) {
        throw new InvalidArgumentException('On-hand quantity cannot be negative.');
    }
    $date = bakery_inventory_validate_date($date);
    $notes = ($notes !== null && trim($notes) !== '') ? trim($notes) : 'Packer finished-goods count';

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        bakery_inventory_set_count($db, $date, $productId, $onHand, $notes);
        $rowStmt = $db->prepare(
            'SELECT available_quantity, produced_quantity, loaded_quantity
             FROM product_inventory_days
             WHERE delivery_date = ? AND product_id = ?
             FOR UPDATE'
        );
        $rowStmt->execute([$date, $productId]);
        $row = $rowStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $available = (int)($row['available_quantity'] ?? 0);
        $produced = (int)($row['produced_quantity'] ?? 0);
        $loaded = (int)($row['loaded_quantity'] ?? 0);
        $targetProduced = $available + $loaded;
        $changed = true;
        if ($produced < $targetProduced) {
            $backfill = bakery_inventory_backfill_production(
                $db,
                $date,
                $productId,
                $targetProduced,
                $notes
            );
            $produced = (int)$backfill['produced_now'];
            $changed = $changed || !empty($backfill['changed']);
        }
        if ($ownTransaction) {
            $db->commit();
        }
        return [
            'product_id' => $productId,
            'on_hand' => $onHand,
            'available' => $available,
            'produced' => $produced,
            'loaded' => $loaded,
            'changed' => $changed,
        ];
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Match supposed bake/demand: raise produced (and free FG) to the target total.
 *
 * @return array{product_id:int,target:int,produced_now:int,changed:bool}
 */
function bakery_inventory_match_supposed_production(
    PDO $db,
    string $date,
    int $productId,
    int $supposedQuantity,
    ?string $notes = null
): array {
    $notes = ($notes !== null && trim($notes) !== '') ? trim($notes) : 'Packer matched supposed';
    $backfill = bakery_inventory_backfill_production(
        $db,
        $date,
        $productId,
        $supposedQuantity,
        $notes
    );
    return [
        'product_id' => (int)$backfill['product_id'],
        'target' => (int)$backfill['target'],
        'produced_now' => (int)$backfill['produced_now'],
        'changed' => !empty($backfill['changed']),
    ];
}

/**
 * Seed or refresh driver pickup loads from route supposed need, capped by warehouse FG.
 * Walks drivers in name order so a short bake is shared down the list.
 *
 * @return array{drivers:int,products:int,units:int,short_units:int}
 */
function bakery_inventory_seed_driver_loads_from_supposed(
    PDO $db,
    string $date,
    ?string $notes = null
): array {
    if (!bakery_inventory_ready($db)) {
        throw new RuntimeException('Finished-goods inventory is not installed. Run the database migrations first.');
    }
    $date = bakery_inventory_validate_date($date);
    $notes = ($notes !== null && trim($notes) !== '') ? trim($notes) : 'Packer seeded pickup from supposed';

    $productStmt = $db->prepare(
        "SELECT doa.driver_id, p.id AS product_id,
                COALESCE(SUM(doi.quantity), 0) AS required_quantity,
                COALESCE(MAX(li.loaded_quantity), 0) AS loaded_quantity
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         JOIN daily_order_items doi ON doi.daily_order_id = do.id
         JOIN products p ON p.id = doi.product_id
         LEFT JOIN driver_loads dl ON dl.driver_id = doa.driver_id AND dl.delivery_date = doa.delivery_date
         LEFT JOIN driver_load_items li ON li.driver_load_id = dl.id AND li.product_id = p.id
         WHERE doa.delivery_date = ? AND do.order_date = doa.delivery_date
           AND doa.delivery_status <> 'cancelled'"
        . bakery_order_goods_only_sql($db, 'doi') . "
         GROUP BY doa.driver_id, p.id
         HAVING COALESCE(SUM(doi.quantity), 0) > 0
         ORDER BY doa.driver_id, p.id"
    );
    $productStmt->execute([$date]);
    $needByDriver = [];
    $loadedByDriver = [];
    foreach ($productStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $driverId = (int)$row['driver_id'];
        $productId = (int)$row['product_id'];
        $needByDriver[$driverId][$productId] = (int)$row['required_quantity'];
        $loadedByDriver[$driverId][$productId] = (int)$row['loaded_quantity'];
    }
    if ($needByDriver === []) {
        return ['drivers' => 0, 'products' => 0, 'units' => 0, 'short_units' => 0];
    }

    $driverNames = [];
    foreach (array_keys($needByDriver) as $driverId) {
        $nameStmt = $db->prepare('SELECT name FROM drivers WHERE id = ?');
        $nameStmt->execute([$driverId]);
        $driverNames[$driverId] = (string)($nameStmt->fetchColumn() ?: ('Driver #' . $driverId));
    }
    uksort($needByDriver, static function ($a, $b) use ($driverNames) {
        return strcasecmp((string)($driverNames[$a] ?? ''), (string)($driverNames[$b] ?? ''));
    });

    $statusStmt = $db->prepare(
        'SELECT status FROM driver_loads WHERE driver_id = ? AND delivery_date = ?'
    );
    $poolStmt = $db->prepare(
        'SELECT product_id, available_quantity FROM product_inventory_days WHERE delivery_date = ?'
    );

    $summary = ['drivers' => 0, 'products' => 0, 'units' => 0, 'short_units' => 0];
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        foreach ($needByDriver as $driverId => $needs) {
            $statusStmt->execute([$driverId, $date]);
            $status = (string)($statusStmt->fetchColumn() ?: '');
            if ($status === 'reconciled') {
                continue;
            }
            $poolStmt->execute([$date]);
            $pool = [];
            foreach ($poolStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $pool[(int)$row['product_id']] = (int)$row['available_quantity'];
            }
            $quantities = [];
            foreach ($needs as $productId => $need) {
                $need = (int)$need;
                if ($need <= 0) {
                    continue;
                }
                $already = (int)($loadedByDriver[$driverId][$productId] ?? 0);
                $free = (int)($pool[$productId] ?? 0);
                $newLoad = min($need, $already + $free);
                $quantities[$productId] = $newLoad;
                $summary['products']++;
                $summary['units'] += $newLoad;
                $summary['short_units'] += max(0, $need - $newLoad);
            }
            if ($quantities === []) {
                continue;
            }
            bakery_inventory_save_driver_load($db, $date, $driverId, $quantities, $notes);
            $summary['drivers']++;
            foreach ($quantities as $productId => $qty) {
                $loadedByDriver[$driverId][$productId] = (int)$qty;
            }
        }
        if ($ownTransaction) {
            $db->commit();
        }
        return $summary;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
