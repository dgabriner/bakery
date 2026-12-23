<?php
/**
 * Customer order mutation helpers — canonical owner of portal order-change semantics.
 *
 * standing_orders = recurring future pattern (My Regular Order)
 * daily_orders    = one dated commitment (This Delivery)
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/billing_header.php';
require_once __DIR__ . '/order_goods.php';

/**
 * Single write path for standing_orders rows. Quantity ≤ 0 deletes the row.
 * Normalizes Sunday (0 → 7) and clears a legacy day-0 duplicate when writing day 7.
 */
function bakery_standing_order_upsert(PDO $db, int $customerId, int $productId, int $dayOfWeek, int $qty): void
{
    $customerId = (int)$customerId;
    $productId = (int)$productId;
    $dayOfWeek = function_exists('bakery_normalize_standing_day')
        ? bakery_normalize_standing_day($dayOfWeek)
        : (((int)$dayOfWeek === 0) ? 7 : (int)$dayOfWeek);
    $qty = (int)$qty;
    $auditBefore = bakery_audit_standing_snapshot($db, $customerId, $productId, $dayOfWeek);

    // Reuse prepared statements across a request (copy-week / bulk save hot paths).
    static $boundDb = null;
    static $upsertStmt = null;
    static $deleteLegacySundayStmt = null;
    static $deleteExactStmt = null;
    if ($boundDb !== $db) {
        $boundDb = $db;
        $upsertStmt = null;
        $deleteLegacySundayStmt = null;
        $deleteExactStmt = null;
    }

    if ($qty > 0) {
        if ($upsertStmt === null) {
            $upsertStmt = $db->prepare(
                'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE quantity = ?'
            );
        }
        $upsertStmt->execute([$customerId, $productId, $dayOfWeek, $qty, $qty]);
        if ($dayOfWeek === 7) {
            if ($deleteLegacySundayStmt === null) {
                $deleteLegacySundayStmt = $db->prepare(
                    'DELETE FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week = 0'
                );
            }
            $deleteLegacySundayStmt->execute([$customerId, $productId]);
        }
        bakery_audit_standing_finish($db, $customerId, $productId, $dayOfWeek, $qty, $auditBefore);
        return;
    }

    if (function_exists('bakery_standing_day_in_clause')) {
        $clause = bakery_standing_day_in_clause($dayOfWeek);
        $stmt = $db->prepare(
            'DELETE FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week ' . $clause['sql']
        );
        $stmt->execute(array_merge([$customerId, $productId], $clause['values']));
        bakery_audit_standing_finish($db, $customerId, $productId, $dayOfWeek, $qty, $auditBefore);
        return;
    }

    if ($deleteExactStmt === null) {
        $deleteExactStmt = $db->prepare(
            'DELETE FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week = ?'
        );
    }
    $deleteExactStmt->execute([$customerId, $productId, $dayOfWeek]);
    bakery_audit_standing_finish($db, $customerId, $productId, $dayOfWeek, $qty, $auditBefore);
}

/**
 * Batch find-or-create dated order shells for many customers on one date.
 *
 * @param list<int> $customerIds
 * @return array<int, int> customer_id → daily_order_id
 */
function bakery_daily_orders_map_for_customers(PDO $db, string $date, array $customerIds): array
{
    $customerIds = array_values(array_unique(array_filter(array_map('intval', $customerIds), static fn($id) => $id > 0)));
    if ($customerIds === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($customerIds), '?'));
    $find = $db->prepare(
        "SELECT id, customer_id FROM daily_orders WHERE order_date = ? AND customer_id IN ($placeholders)"
    );
    $find->execute(array_merge([$date], $customerIds));
    $map = [];
    foreach ($find->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $map[(int)$row['customer_id']] = (int)$row['id'];
    }

    $missing = [];
    foreach ($customerIds as $customerId) {
        if (!isset($map[$customerId])) {
            $missing[] = $customerId;
        }
    }
    if ($missing !== []) {
        $valueSql = [];
        $params = [];
        foreach ($missing as $customerId) {
            $valueSql[] = "(?, ?, 'pending', 0)";
            $params[] = $customerId;
            $params[] = $date;
        }
        $insert = $db->prepare(
            'INSERT IGNORE INTO daily_orders (customer_id, order_date, status, total_amount) VALUES '
            . implode(', ', $valueSql)
        );
        $insert->execute($params);

        $findMissing = $db->prepare(
            'SELECT id, customer_id FROM daily_orders WHERE order_date = ? AND customer_id IN ('
            . implode(',', array_fill(0, count($missing), '?')) . ')'
        );
        $findMissing->execute(array_merge([$date], $missing));
        foreach ($findMissing->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int)$row['customer_id']] = (int)$row['id'];
        }
    }

    return $map;
}

/**
 * Find a dated daily_orders row or create an empty pending shell.
 *
 * @param array{status?:string,created?:bool} $opts Pass created by reference via $opts['created'] after call is not supported;
 *        set $opts['track_created']=true and read $opts['was_created'] afterward.
 */
function bakery_daily_order_find_or_create(PDO $db, int $customerId, string $date, array $opts = []): int
{
    $customerId = (int)$customerId;
    $status = (string)($opts['status'] ?? 'pending');
    if ($status === '') {
        $status = 'pending';
    }

    $find = $db->prepare(
        'SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ? LIMIT 1'
    );
    $find->execute([$customerId, $date]);
    $existingId = (int)$find->fetchColumn();
    if ($existingId > 0) {
        if (!empty($opts['track_created'])) {
            // Caller may inspect via a second select; keep signature stable.
        }
        return $existingId;
    }

    $insert = $db->prepare(
        'INSERT IGNORE INTO daily_orders (customer_id, order_date, status, total_amount)
         VALUES (?, ?, ?, 0)'
    );
    $insert->execute([$customerId, $date, $status]);

    $find->execute([$customerId, $date]);
    $orderId = (int)$find->fetchColumn();
    if ($orderId <= 0) {
        throw new RuntimeException('Could not create daily order');
    }

    return $orderId;
}

/**
 * Recompute daily_orders.total_amount from line items; returns the new total.
 * Pass $allowDelivered true only from a Daily Orders staff edit of a delivered
 * order. Other callers keep the confirmed snapshot frozen.
 */
function bakery_daily_order_recompute_total(PDO $db, int $orderId, bool $allowDelivered = false): float
{
    $orderId = (int)$orderId;
    $get = $db->prepare('SELECT COALESCE(total_amount, 0) FROM daily_orders WHERE id = ? LIMIT 1');
    $deliveredStaffEdit = false;
    if ($allowDelivered) {
        // Decide from the lock first: an order can be delivered (status, a
        // delivered stop, or a stored delivery total) before its header looks
        // historical, and its delivery total must still be rebuilt.
        if (!function_exists('bakery_order_lock_state')) {
            require_once __DIR__ . '/order_reprice.php';
        }
        $lock = bakery_order_lock_state($db, $orderId);
        $deliveredStaffEdit = (($lock['level'] ?? '') === 'delivered');
    }
    if (!$deliveredStaffEdit && bakery_billing_header_is_historical($db, $orderId)) {
        $get->execute([$orderId]);
        return (float)$get->fetchColumn();
    }

    if ($deliveredStaffEdit) {
        $orderStmt = $db->prepare(
            'SELECT id, status, delivery_confirmed_at, delivery_order_total, total_amount
             FROM daily_orders WHERE id = ? LIMIT 1'
        );
        $orderStmt->execute([$orderId]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $noCharge = function_exists('column_exists') && column_exists($db, 'daily_order_items', 'is_no_charge')
            ? 'is_no_charge'
            : '0 AS is_no_charge';
        $storeCredit = function_exists('column_exists') && column_exists($db, 'daily_order_items', 'is_store_credit')
            ? 'is_store_credit'
            : '0 AS is_store_credit';
        $lineStmt = $db->prepare(
            "SELECT quantity, delivered_quantity, unit_price, line_total, {$noCharge}, {$storeCredit}
             FROM daily_order_items WHERE daily_order_id = ?"
        );
        $lineStmt->execute([$orderId]);
        $panTotal = bakery_billing_header_from_lines($lineStmt->fetchAll(PDO::FETCH_ASSOC), $order);
        if (!function_exists('bakery_special_order_chargeable_total')) {
            $specialPath = __DIR__ . '/special_orders.php';
            if (is_file($specialPath)) {
                require_once $specialPath;
            }
        }
        if (function_exists('bakery_special_order_chargeable_total')) {
            $special = bakery_special_order_chargeable_total($db, $orderId, false);
            if ($special > 0) {
                $panTotal = round($panTotal + $special, 2);
            }
        }
        if (function_exists('column_exists') && column_exists($db, 'daily_orders', 'delivery_order_total')) {
            $db->prepare('UPDATE daily_orders SET total_amount = ?, delivery_order_total = ? WHERE id = ?')
                ->execute([$panTotal, $panTotal, $orderId]);
        } else {
            $db->prepare('UPDATE daily_orders SET total_amount = ? WHERE id = ?')
                ->execute([$panTotal, $orderId]);
        }
        return $panTotal;
    }

    $sumExpr = bakery_billing_chargeable_line_sum_sql($db);
    $stmt = $db->prepare(
        "UPDATE daily_orders
         SET total_amount = (
             SELECT COALESCE(SUM({$sumExpr}), 0) FROM daily_order_items WHERE daily_order_id = ?
         )
         WHERE id = ?"
    );
    $stmt->execute([$orderId, $orderId]);
    $get->execute([$orderId]);
    $panTotal = (float)$get->fetchColumn();

    // special_orders.php includes this file. require_once is safe once both exist.
    if (!function_exists('bakery_special_order_chargeable_total')) {
        $specialPath = __DIR__ . '/special_orders.php';
        if (is_file($specialPath)) {
            require_once $specialPath;
        }
    }
    if (function_exists('bakery_special_order_chargeable_total')) {
        $special = bakery_special_order_chargeable_total($db, $orderId, false);
        if ($special > 0) {
            $panTotal = round($panTotal + $special, 2);
            $db->prepare('UPDATE daily_orders SET total_amount = ? WHERE id = ?')
                ->execute([$panTotal, $orderId]);
        }
    }

    return $panTotal;
}

require_once __DIR__ . '/customer_portal.php';
require_once __DIR__ . '/demand_review.php';
require_once __DIR__ . '/operational_timeline.php';
require_once __DIR__ . '/customer_notifications.php';

/** Editable daily order statuses (before production commitment). */
function bakery_customer_editable_order_statuses() {
    return ['pending', 'confirmed'];
}

/** Ensure power-tools schema exists (idempotent). */
function bakery_customer_order_ensure_schema(PDO $db) {
    static $done = false;
    if ($done) {
        return;
    }
    if (!function_exists('bakery_runtime_schema_ddl_allowed') || !bakery_runtime_schema_ddl_allowed()) {
        $done = true;
        return;
    }
    bakery_ensure_portal_schema($db);

    if (!table_exists($db, 'customer_delivery_skips')) {
        $path = dirname(__DIR__) . '/database/schema/024_customer_order_power_tools.sql';
        if (is_readable($path)) {
            $sql = file_get_contents($path);
            if ($sql !== false) {
                foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', $sql))) as $statement) {
                    if ($statement !== '') {
                        try {
                            $db->exec($statement);
                        } catch (Throwable $e) {
                            // Idempotent — ignore duplicate table errors.
                        }
                    }
                }
            }
        }
    }
    $done = true;
}

function bakery_standing_day_full_labels() {
    if (function_exists('bakery_standing_day_full_labels_localized')) {
        return bakery_standing_day_full_labels_localized();
    }
    return [
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        7 => 'Sunday',
    ];
}

function bakery_portal_actor_options() {
    if (function_exists('bakery_current_user') && function_exists('bakery_user_has_role')) {
        $user = bakery_current_user();
        if ($user && bakery_user_has_role(['administrator', 'manager'])) {
            return [
                'actor_user_id' => (int)$user['id'],
                'actor_role' => (string)$user['role_slug'],
            ];
        }
    }
    return [
        'actor_user_id' => null,
        'actor_role' => 'customer_portal',
    ];
}

/** Load cut-off helpers when a portal write runs outside the command center. */
function bakery_portal_ensure_cutoff_helpers(): void {
    if (!function_exists('bakery_portal_assert_customer_write_open')) {
        require_once __DIR__ . '/portal_command_center.php';
    }
}

/** Portal write error with English/Spanish fallbacks until the language files catch up. */
function bakery_portal_mutation_text(string $key, string $english, string $spanish): string {
    bakery_portal_ensure_cutoff_helpers();
    return bakery_portal_text($key, [], $english, $spanish);
}

function bakery_portal_record_event(PDO $db, $eventType, $summary, $customerId, array $options = []) {
    bakery_customer_order_ensure_schema($db);
    return bakery_record_operational_event($db, $eventType, $summary, array_merge(
        bakery_portal_actor_options(),
        ['customer_id' => (int)$customerId],
        $options
    ));
}

/**
 * Request cache for bakery_customer_delivery_blocks_for_date(), keyed by
 * connection and date.
 *
 * @return array<string, array{skips: array<int, true>, pauses: array<int, true>}>
 */
function &bakery_customer_delivery_blocks_cache(): array {
    static $cache = [];
    return $cache;
}

/** Drop cached skips and pause ranges. Every writer of those tables calls this. */
function bakery_customer_delivery_blocks_forget(): void {
    $cache = &bakery_customer_delivery_blocks_cache();
    $cache = [];
    if (function_exists('bakery_portal_cmd_cache_forget')) {
        bakery_portal_cmd_cache_forget();
    }
}

/**
 * Customers with an explicit skip, and customers inside a date-range pause, on one date.
 *
 * Demand builders ask once per customer, and one page can build demand several
 * times, so asking per customer cost hundreds of queries per view (797 on Baker
 * Day). Two queries per date answer every customer with the same predicates.
 *
 * @return array{skips: array<int, true>, pauses: array<int, true>}
 */
function bakery_customer_delivery_blocks_for_date(PDO $db, $date): array {
    $cache = &bakery_customer_delivery_blocks_cache();
    $key = spl_object_id($db) . '|' . (string)$date;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $blocks = ['skips' => [], 'pauses' => []];
    if (table_exists($db, 'customer_delivery_skips')) {
        $stmt = $db->prepare('SELECT DISTINCT customer_id FROM customer_delivery_skips WHERE skip_date = ?');
        $stmt->execute([$date]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $customerId) {
            $blocks['skips'][(int)$customerId] = true;
        }
    }
    if (table_exists($db, 'customer_delivery_pauses')) {
        $stmt = $db->prepare(
            'SELECT DISTINCT customer_id FROM customer_delivery_pauses
             WHERE pause_start <= ? AND pause_end >= ?'
        );
        $stmt->execute([$date, $date]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $customerId) {
            $blocks['pauses'][(int)$customerId] = true;
        }
    }
    $cache[$key] = $blocks;
    return $blocks;
}

function bakery_customer_delivery_is_skipped(PDO $db, $customerId, $date) {
    bakery_customer_order_ensure_schema($db);
    $blocks = bakery_customer_delivery_blocks_for_date($db, $date);
    return isset($blocks['skips'][(int)$customerId]);
}

function bakery_customer_delivery_in_pause_range(PDO $db, $customerId, $date) {
    bakery_customer_order_ensure_schema($db);
    $blocks = bakery_customer_delivery_blocks_for_date($db, $date);
    return isset($blocks['pauses'][(int)$customerId]);
}

/** True when deliveries should not occur (week pause, date-range pause, or explicit skip). */
function bakery_customer_delivery_is_paused(PDO $db, $customerId, $date) {
    $weekStart = bakery_week_start_monday($date);
    if (bakery_customer_week_is_paused($db, $customerId, $weekStart)) {
        return true;
    }
    if (bakery_customer_delivery_in_pause_range($db, $customerId, $date)) {
        return true;
    }
    if (bakery_customer_delivery_is_skipped($db, $customerId, $date)) {
        return true;
    }
    return false;
}

function bakery_customer_standing_weekdays(PDO $db, $customerId) {
    $stmt = $db->prepare(
        'SELECT DISTINCT CASE WHEN day_of_week = 0 THEN 7 ELSE day_of_week END AS day_of_week
         FROM standing_orders
         WHERE customer_id = ? AND quantity > 0
         ORDER BY day_of_week'
    );
    $stmt->execute([(int)$customerId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function bakery_customer_standing_lines(PDO $db, $customerId, $dayOfWeek = null) {
    $sql = 'SELECT so.product_id,
                   CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END AS day_of_week,
                   so.quantity, p.name AS product_name
            FROM standing_orders so
            JOIN products p ON p.id = so.product_id
            WHERE so.customer_id = ?';
    $params = [(int)$customerId];
    if ($dayOfWeek !== null) {
        $clause = bakery_standing_day_in_clause((int)$dayOfWeek);
        $sql .= ' AND so.day_of_week ' . $clause['sql'];
        $params = array_merge($params, $clause['values']);
    }
    $sql .= ' ORDER BY day_of_week, p.name';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function bakery_customer_standing_qty(PDO $db, $customerId, $productId, $dayOfWeek) {
    $clause = bakery_standing_day_in_clause((int)$dayOfWeek);
    $stmt = $db->prepare(
        'SELECT quantity FROM standing_orders
         WHERE customer_id = ? AND product_id = ? AND day_of_week ' . $clause['sql'] . ' LIMIT 1'
    );
    $stmt->execute(array_merge([(int)$customerId, (int)$productId], $clause['values']));
    $val = $stmt->fetchColumn();
    return $val === false ? 0 : (int)$val;
}

function bakery_customer_daily_order_row(PDO $db, $customerId, $date) {
    $stmt = $db->prepare(
        'SELECT do.id, do.customer_id, do.order_date, do.status, do.total_amount, do.notes,
                (
                    SELECT doa.delivery_status
                    FROM daily_order_assignments doa
                    WHERE doa.daily_order_id = do.id AND doa.delivery_date = do.order_date
                    ORDER BY doa.id LIMIT 1
                ) AS assignment_status
         FROM daily_orders do
         WHERE do.customer_id = ? AND do.order_date = ?
         LIMIT 1'
    );
    $stmt->execute([(int)$customerId, $date]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function bakery_customer_daily_items(PDO $db, $dailyOrderId) {
    $goodsSql = bakery_order_goods_only_sql($db, 'doi');
    $stmt = $db->prepare(
        'SELECT doi.id AS item_id, doi.product_id, doi.quantity, doi.unit_price, doi.line_total,
                p.name AS product_name
         FROM daily_order_items doi
         JOIN products p ON p.id = doi.product_id
         WHERE doi.daily_order_id = ?' . $goodsSql . '
         ORDER BY p.name'
    );
    $stmt->execute([(int)$dailyOrderId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function bakery_customer_order_is_locked($orderStatus, $assignmentStatus = null) {
    return bakery_demand_review_is_advanced_status($orderStatus, $assignmentStatus);
}

/**
 * @return array{state:string,editable:bool,locked:bool,skipped:bool,paused:bool,daily_order_id:?int,status:?string}
 */
function bakery_customer_delivery_state(PDO $db, $customerId, $date) {
    bakery_customer_order_ensure_schema($db);

    $skipped = bakery_customer_delivery_is_skipped($db, $customerId, $date);
    $weekPaused = bakery_customer_week_is_paused($db, $customerId, bakery_week_start_monday($date));
    $rangePaused = bakery_customer_delivery_in_pause_range($db, $customerId, $date);
    $paused = $weekPaused || $rangePaused;

    $daily = bakery_customer_daily_order_row($db, $customerId, $date);
    $locked = false;
    if ($daily) {
        $locked = bakery_customer_order_is_locked($daily['status'], $daily['assignment_status'] ?? null);
    }

    bakery_portal_ensure_cutoff_helpers();
    $cutoffClosed = !bakery_portal_staff_can_override_cutoff()
        && !bakery_portal_order_is_open((string)$date);

    if ($skipped) {
        $state = 'skipped';
    } elseif ($paused) {
        $state = 'paused';
    } elseif ($daily && $locked) {
        $state = 'locked';
    } elseif ($cutoffClosed) {
        $state = 'locked';
    } elseif ($daily) {
        $state = 'editable';
    } else {
        $state = 'forecast';
    }

    return [
        'state' => $state,
        'editable' => !$locked && !$skipped && !$paused && !$cutoffClosed,
        'locked' => $locked,
        'skipped' => $skipped,
        'paused' => $paused,
        'week_paused' => $weekPaused,
        'range_paused' => $rangePaused,
        'daily_order_id' => $daily ? (int)$daily['id'] : null,
        'status' => $daily['status'] ?? null,
        'assignment_status' => $daily['assignment_status'] ?? null,
    ];
}

function bakery_customer_update_daily_total(PDO $db, $dailyOrderId) {
    bakery_daily_order_recompute_total($db, (int)$dailyOrderId);
}

function bakery_daily_order_standing_fill_column_ready(PDO $db): bool
{
    return function_exists('column_exists') && column_exists($db, 'daily_orders', 'standing_fill_blocked');
}

function bakery_daily_order_standing_fill_is_blocked(PDO $db, int $orderId, ?bool $ready = null): bool
{
    if ($orderId <= 0) {
        return false;
    }
    if ($ready === null) {
        $ready = bakery_daily_order_standing_fill_column_ready($db);
    }
    if (!$ready) {
        return false;
    }
    $stmt = $db->prepare('SELECT standing_fill_blocked FROM daily_orders WHERE id = ? LIMIT 1');
    $stmt->execute([$orderId]);
    return (int)$stmt->fetchColumn() === 1;
}

function bakery_daily_order_set_standing_fill_blocked(PDO $db, int $orderId, bool $blocked, ?bool $ready = null): void
{
    if ($orderId <= 0) {
        return;
    }
    if ($ready === null) {
        $ready = bakery_daily_order_standing_fill_column_ready($db);
    }
    if (!$ready) {
        return;
    }
    $db->prepare('UPDATE daily_orders SET standing_fill_blocked = ? WHERE id = ?')
        ->execute([$blocked ? 1 : 0, $orderId]);
}

/**
 * Mark a dated order so standing generation will not refill it.
 * Called when a person removes the last positive line on purpose.
 */
function bakery_daily_order_block_standing_fill_if_empty(PDO $db, int $orderId): void
{
    if ($orderId <= 0 || !bakery_daily_order_standing_fill_column_ready($db)) {
        return;
    }
    if (!bakery_dated_order_has_positive_goods($db, $orderId)) {
        bakery_daily_order_set_standing_fill_blocked($db, $orderId, true, true);
    }
}

/**
 * Remove one product from one dated order for that date only.
 *
 * The line stays as quantity 0 instead of being deleted. A missing line looks
 * like "not decided yet", and the next standing sync copies standing back in;
 * a 0 line is a decision that generation preserves (see
 * bakery_generate_daily_orders_from_standing). When the order has no line for
 * a product the standing template orders that weekday, a 0 line is written so
 * the removal still sticks.
 *
 * @param array<string,mixed>|null $existing current daily_order_items row
 */
function bakery_daily_order_zero_line(PDO $db, int $dailyOrderId, int $productId, ?array $existing, int $standingQty): void
{
    if ($existing) {
        $db->prepare('UPDATE daily_order_items SET quantity = 0, line_total = 0 WHERE id = ?')
            ->execute([(int)$existing['id']]);
        return;
    }
    if ($standingQty > 0) {
        $db->prepare(
            'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
             VALUES (?, ?, 0, 0, 0)
             ON DUPLICATE KEY UPDATE quantity = 0, line_total = 0'
        )->execute([$dailyOrderId, $productId]);
    }
}

function bakery_customer_product_row(PDO $db, $productId) {
    $stmt = $db->prepare(
        'SELECT p.id, p.name, p.price, p.wholesale_price, pl.name AS product_line_name
         FROM products p
         LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
         LEFT JOIN product_lines pl ON pl.id = dt.product_line_id
         WHERE p.id = ?
         LIMIT 1'
    );
    $stmt->execute([(int)$productId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function bakery_customer_ensure_daily_order(PDO $db, array $customer, $date) {
    $customerId = (int)$customer['id'];
    $existing = bakery_customer_daily_order_row($db, $customerId, $date);
    if ($existing) {
        return (int)$existing['id'];
    }

    $dailyOrderId = bakery_daily_order_find_or_create($db, $customerId, (string)$date);

    $dayOfWeek = bakery_standing_day_from_date($date);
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
    return $dailyOrderId;
}

/**
 * True when the customer has a positive standing quantity for that weekday.
 */
function bakery_customer_weekday_has_standing(PDO $db, int $customerId, string $date): bool
{
    $dayOfWeek = bakery_standing_day_from_date($date);
    foreach (bakery_customer_standing_lines($db, $customerId, $dayOfWeek) as $line) {
        if ((int)($line['quantity'] ?? 0) > 0) {
            return true;
        }
    }
    return false;
}

/**
 * The customer's regular order, read from their other standing days.
 *
 * Picks the order most of their days share. A tie goes to the day with more
 * products, then the smaller total (never over-order a new day), then the
 * earlier weekday. Returns [] when the customer has no standing anywhere
 * except $excludeDay.
 *
 * @return array{day:int, lines:array<int,array{product_id:int,quantity:int}>}|array{}
 */
function bakery_customer_regular_standing_day(PDO $db, int $customerId, int $excludeDay = 0): array
{
    $excludeDay = $excludeDay > 0 ? bakery_normalize_standing_day($excludeDay) : 0;
    $byDay = [];
    foreach (bakery_customer_standing_lines($db, $customerId) as $line) {
        $day = (int)$line['day_of_week'];
        $qty = (int)$line['quantity'];
        if ($day === $excludeDay || $qty <= 0) {
            continue;
        }
        $byDay[$day][(int)$line['product_id']] = $qty;
    }
    if ($byDay === []) {
        return [];
    }

    $groups = [];
    foreach ($byDay as $day => $qtyByProduct) {
        ksort($qtyByProduct);
        $key = json_encode($qtyByProduct);
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'days' => 0,
                'first_day' => $day,
                'products' => count($qtyByProduct),
                'total' => array_sum($qtyByProduct),
                'lines' => $qtyByProduct,
            ];
        }
        $groups[$key]['days']++;
        $groups[$key]['first_day'] = min($groups[$key]['first_day'], $day);
    }
    usort($groups, static function (array $a, array $b): int {
        return [$b['days'], $b['products'], $a['total'], $a['first_day']]
            <=> [$a['days'], $a['products'], $b['total'], $b['first_day']];
    });
    $best = $groups[0];
    $lines = [];
    foreach ($best['lines'] as $productId => $qty) {
        $lines[] = ['product_id' => (int)$productId, 'quantity' => (int)$qty];
    }
    return ['day' => (int)$best['first_day'], 'lines' => $lines];
}

/**
 * A Pan Dulce store: a store Pan Dulce price above zero, Pan Dulce in its
 * standing order, or Pan Dulce on a dated order in the last 90 days.
 */
function bakery_customer_is_pan_dulce_store(PDO $db, int $customerId): bool
{
    if ($customerId <= 0) {
        return false;
    }
    if (function_exists('column_exists') && column_exists($db, 'customers', 'default_pan_dulce_price')) {
        $priceStmt = $db->prepare('SELECT default_pan_dulce_price FROM customers WHERE id = ?');
        $priceStmt->execute([$customerId]);
        $raw = $priceStmt->fetchColumn();
        if ($raw !== false && $raw !== null && is_numeric($raw) && (float)$raw > 0) {
            return true;
        }
    }
    $panDulceProduct = "
        JOIN products p ON p.id = x.product_id
        JOIN dough_types dt ON dt.id = p.dough_type_id
        JOIN product_lines pl ON pl.id = dt.product_line_id AND pl.name = 'Pan Dulce'";
    $standing = $db->prepare(
        "SELECT 1 FROM standing_orders x {$panDulceProduct}
         WHERE x.customer_id = ? AND x.quantity > 0 LIMIT 1"
    );
    $standing->execute([$customerId]);
    if ($standing->fetchColumn()) {
        return true;
    }
    $dated = $db->prepare(
        "SELECT 1 FROM daily_order_items x {$panDulceProduct}
         JOIN daily_orders do ON do.id = x.daily_order_id
         WHERE do.customer_id = ? AND x.quantity > 0 AND do.order_date >= ?
         LIMIT 1"
    );
    $dated->execute([$customerId, date('Y-m-d', strtotime('-90 days'))]);
    return (bool)$dated->fetchColumn();
}

/**
 * Starting order for a store put on a route day that has no standing order:
 * its regular order from other days, else the 1× Pan Dulce standard for a
 * Pan Dulce store, else nothing (the manager enters it).
 *
 * @return array{source:string, from_day:int, lines:array<int,array{product_id:int,quantity:int}>}
 *   source: regular_day | pan_dulce_1x | none
 */
function bakery_customer_route_day_starting_lines(PDO $db, int $customerId, int $dayOfWeek): array
{
    $regular = bakery_customer_regular_standing_day($db, $customerId, $dayOfWeek);
    if ($regular !== []) {
        return ['source' => 'regular_day', 'from_day' => $regular['day'], 'lines' => $regular['lines']];
    }
    if (bakery_customer_is_pan_dulce_store($db, $customerId)) {
        require_once __DIR__ . '/pan_dulce_standards.php';
        $lines = [];
        foreach (bakery_pan_dulce_standard_demand_lines($db, 1.0) as $line) {
            $lines[] = ['product_id' => (int)$line['product_id'], 'quantity' => (int)$line['quantity']];
        }
        if ($lines !== []) {
            return ['source' => 'pan_dulce_1x', 'from_day' => 0, 'lines' => $lines];
        }
    }
    return ['source' => 'none', 'from_day' => 0, 'lines' => []];
}

/**
 * A store was just put on a route for this weekday. If that weekday has no
 * standing order, write its starting order (see
 * bakery_customer_route_day_starting_lines) as the weekday's standing order.
 * Never changes a weekday that already has standing quantities.
 *
 * @return array{source:string, from_day:int, lines_written:int}
 *   source: existing | regular_day | pan_dulce_1x | none
 */
function bakery_customer_seed_route_day_standing(PDO $db, int $customerId, int $dayOfWeek): array
{
    $dayOfWeek = bakery_normalize_standing_day($dayOfWeek);
    $result = ['source' => 'none', 'from_day' => 0, 'lines_written' => 0];
    if ($customerId <= 0 || $dayOfWeek < 1 || $dayOfWeek > 7) {
        return $result;
    }
    foreach (bakery_customer_standing_lines($db, $customerId, $dayOfWeek) as $line) {
        if ((int)($line['quantity'] ?? 0) > 0) {
            $result['source'] = 'existing';
            return $result;
        }
    }
    $start = bakery_customer_route_day_starting_lines($db, $customerId, $dayOfWeek);
    $result['source'] = $start['source'];
    $result['from_day'] = $start['from_day'];
    foreach ($start['lines'] as $line) {
        bakery_standing_order_upsert($db, $customerId, (int)$line['product_id'], $dayOfWeek, (int)$line['quantity']);
        $result['lines_written']++;
    }
    return $result;
}

/**
 * If this weekday has no standing demand and the dated order is empty, fill
 * the dated order with the store's regular order from its other standing days,
 * or the standard 1× Pan Dulce mix for a Pan Dulce store. A store with neither
 * stays empty for the manager to enter. Never writes standing.
 *
 * @param array<string,mixed>|null $customer
 * @return array{filled:bool,source:string,item_count:int}
 */
function bakery_customer_fill_empty_dated_order_from_standard(
    PDO $db,
    int $dailyOrderId,
    string $date,
    ?array $customer = null
): array {
    $result = [
        'filled' => false,
        'source' => 'none',
        'item_count' => 0,
    ];
    if ($dailyOrderId <= 0) {
        return $result;
    }

    $customerId = (int)($customer['id'] ?? 0);
    if ($customerId <= 0) {
        $idStmt = $db->prepare('SELECT customer_id FROM daily_orders WHERE id = ? LIMIT 1');
        $idStmt->execute([$dailyOrderId]);
        $customerId = (int)$idStmt->fetchColumn();
    }
    if ($customerId <= 0) {
        return $result;
    }

    $itemCount = 0;
    foreach (bakery_customer_daily_items($db, $dailyOrderId) as $item) {
        if ((int)($item['quantity'] ?? 0) > 0) {
            $itemCount++;
        }
    }
    if ($itemCount > 0 || bakery_dated_order_has_credit_line($db, $dailyOrderId)) {
        $result['source'] = 'existing';
        $result['item_count'] = $itemCount;
        return $result;
    }
    if (bakery_customer_weekday_has_standing($db, $customerId, $date)) {
        $result['source'] = 'standing';
        return $result;
    }

    $regular = bakery_customer_regular_standing_day($db, $customerId, bakery_standing_day_from_date($date));
    if ($regular !== []) {
        if (!$customer || !isset($customer['pricing_tier'])) {
            $custStmt = $db->prepare('SELECT * FROM customers WHERE id = ?');
            $custStmt->execute([$customerId]);
            $customer = $custStmt->fetch(PDO::FETCH_ASSOC) ?: ['id' => $customerId];
        }
        $ins = $db->prepare(
            'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE quantity = VALUES(quantity), unit_price = VALUES(unit_price),
                 line_total = VALUES(line_total)'
        );
        $written = 0;
        foreach ($regular['lines'] as $line) {
            $product = bakery_customer_product_row($db, (int)$line['product_id']);
            if (!$product) {
                continue;
            }
            $qty = (int)$line['quantity'];
            $unitPrice = bakery_resolve_customer_price($db, $customer, $product);
            $ins->execute([$dailyOrderId, (int)$line['product_id'], $qty, $unitPrice, round($qty * $unitPrice, 2)]);
            $written++;
        }
        bakery_customer_update_daily_total($db, $dailyOrderId);
        if ($written > 0) {
            $result['filled'] = true;
            $result['source'] = 'regular_day';
            $result['item_count'] = $written;
            return $result;
        }
    }

    if (!bakery_customer_is_pan_dulce_store($db, $customerId)) {
        return $result;
    }

    require_once __DIR__ . '/pan_dulce_standards.php';
    try {
        $applied = bakery_apply_pan_dulce_daily_standard($db, $dailyOrderId, 1.0);
        bakery_customer_update_daily_total($db, $dailyOrderId);
        $updated = (int)($applied['updated'] ?? 0);
        $result['filled'] = $updated > 0;
        $result['source'] = $result['filled'] ? 'pan_dulce_1x' : 'none';
        $result['item_count'] = $updated;
    } catch (Throwable $e) {
        $result['source'] = 'none';
    }

    return $result;
}

/**
 * Create the dated order shell a manager will edit for one specific date.
 * Existing dated demand wins; this never replaces or clears an order.
 *
 * @return array{daily_order_id:int,customer_id:int,customer_name:string,created:bool,item_count:int}
 */
function bakery_staff_create_dated_order(PDO $db, int $customerId, string $date): array {
    bakery_require_role(['administrator', 'manager']);

    $dateObj = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid delivery date');
    }
    if ($date < date('Y-m-d')) {
        throw new InvalidArgumentException('Cannot create a dated order in the past');
    }
    if ($customerId <= 0) {
        throw new InvalidArgumentException('Invalid customer');
    }

    $stmt = $db->prepare(
        'SELECT c.* FROM customers c
         WHERE c.id = ? AND c.is_active = 1 '
        . bakery_sfb_ops_origin_clause('c', $db) . '
         LIMIT 1'
    );
    $stmt->execute([$customerId]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer) {
        throw new RuntimeException('Customer not found or inactive');
    }

    $existing = bakery_customer_daily_order_row($db, $customerId, $date);
    $created = !$existing;
    if ($existing) {
        $dailyOrderId = (int)$existing['id'];
    } else {
        $db->beginTransaction();
        try {
            $dailyOrderId = bakery_customer_ensure_daily_order($db, $customer, $date);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    $countStmt = $db->prepare('SELECT COUNT(*) FROM daily_order_items WHERE daily_order_id = ?');
    $countStmt->execute([$dailyOrderId]);
    $itemCount = (int)$countStmt->fetchColumn();

    if ($created) {
        bakery_record_operational_event(
            $db,
            BAKERY_OP_DAILY_ORDER_GENERATED,
            'Created one-time dated order for ' . $customer['name'] . ' on ' . date('M j, Y', strtotime($date)),
            [
                'operational_date' => $date,
                'customer_id' => $customerId,
                'daily_order_id' => $dailyOrderId,
                'metadata' => [
                    'source' => 'staff_one_time_dated_order',
                    'standing_items_copied' => $itemCount,
                ],
            ]
        );
    }

    return [
        'daily_order_id' => $dailyOrderId,
        'customer_id' => $customerId,
        'customer_name' => (string)$customer['name'],
        'created' => $created,
        'item_count' => $itemCount,
    ];
}

/**
 * Delete only an empty dated order shell. Product demand must be removed in
 * Daily Orders first, so a route action can never erase saleable demand.
 *
 * @return array{removed:bool,requires_confirmation:bool,status:string,customer_name:string,message:string}
 */
function bakery_remove_empty_dated_order(
    PDO $db,
    int $dailyOrderId,
    string $date,
    bool $confirmedDelivered = false,
    string $reason = '',
    ?array $actor = null
): array {
    bakery_require_role(['administrator', 'manager']);

    $dateObj = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid order date');
    }
    if ($dailyOrderId <= 0) {
        throw new InvalidArgumentException('Invalid daily order ID');
    }

    $stmt = $db->prepare(
        'SELECT do.id, do.customer_id, do.status, c.name AS customer_name
         FROM daily_orders do
         JOIN customers c ON c.id = do.customer_id
         WHERE do.id = ? AND do.order_date = ?'
    );
    $stmt->execute([$dailyOrderId, $date]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        throw new RuntimeException('Daily order not found for this date');
    }

    $countStmt = $db->prepare('SELECT COUNT(*) FROM daily_order_items WHERE daily_order_id = ?');
    $countStmt->execute([$dailyOrderId]);
    if ((int)$countStmt->fetchColumn() > 0) {
        throw new RuntimeException(
            bakery_t('daily_orders.error_nonempty_delete')
        );
    }

    $status = (string)$order['status'];
    if (!function_exists('bakery_order_lock_state')) {
        require_once __DIR__ . '/order_reprice.php';
    }
    $lock = bakery_order_lock_state($db, $dailyOrderId);
    if ($lock['level'] === 'invoiced') {
        throw new RuntimeException(bakery_order_lock_text(
            'order_lock.invoiced_kept',
            'This invoiced order was kept. Request a credit to change it.'
        ));
    }
    if ($lock['level'] === 'delivered' || in_array($status, ['delivered', 'invoiced'], true)) {
        $user = $actor ?? (function_exists('bakery_current_user') ? bakery_current_user() : null);
        $role = (string)($user['role_slug'] ?? '');
        $reason = trim($reason);
        if ($role !== 'administrator') {
            throw new RuntimeException(bakery_order_lock_text(
                'order_lock.admin_only_delete',
                'Only an administrator can remove a delivered order.'
            ));
        }
        if (!$confirmedDelivered || $reason === '') {
            return [
                'removed' => false,
                'requires_confirmation' => true,
                'needs_reason' => true,
                'status' => 'delivered',
                'customer_name' => (string)$order['customer_name'],
                'message' => bakery_order_lock_text(
                    'order_lock.admin_reason_required',
                    'Type a reason to remove this delivered order.'
                ),
            ];
        }
    }

    bakery_ensure_operational_events_schema($db);
    $db->beginTransaction();
    try {
        if (table_exists($db, 'driver_photos')) {
            $photoStmt = $db->prepare('DELETE FROM driver_photos WHERE delivery_date = ? AND customer_id = ?');
            $photoStmt->execute([$date, (int)$order['customer_id']]);
        }
        // Record while the FK target still exists. ON DELETE SET NULL keeps
        // the audit event after the empty order shell is removed.
        $removeReason = trim($reason);
        bakery_record_operational_event(
            $db,
            BAKERY_OP_DAILY_ORDER_CLEARED,
            'Removed empty dated order for ' . $order['customer_name'] . ' on ' . date('l, F j, Y', strtotime($date)),
            [
                'operational_date' => $date,
                'customer_id' => (int)$order['customer_id'],
                'daily_order_id' => $dailyOrderId,
                'metadata' => $removeReason !== '' ? ['reason' => $removeReason, 'delivered_override' => true] : [],
            ]
        );
        $deleteStmt = $db->prepare('DELETE FROM daily_orders WHERE id = ?');
        $deleteStmt->execute([$dailyOrderId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return [
        'removed' => true,
        'requires_confirmation' => false,
        'status' => $status,
        'customer_name' => (string)$order['customer_name'],
        'message' => 'Removed empty dated order for ' . $order['customer_name'],
    ];
}

/**
 * Build delivery comparison lines: regular vs this delivery.
 *
 * @return array<int,array{product_id:int,product_name:string,regular_qty:int,delivery_qty:int,diff:int,item_id:?int}>
 */
function bakery_customer_delivery_comparison(PDO $db, $customerId, $date, array $customer) {
    $dayOfWeek = bakery_standing_day_from_date($date);
    $standing = bakery_customer_standing_lines($db, $customerId, $dayOfWeek);
    $standingByProduct = [];
    foreach ($standing as $line) {
        $standingByProduct[(int)$line['product_id']] = $line;
    }

    $daily = bakery_customer_daily_order_row($db, $customerId, $date);
    $dailyByProduct = [];
    if ($daily) {
        foreach (bakery_customer_daily_items($db, (int)$daily['id']) as $item) {
            $dailyByProduct[(int)$item['product_id']] = $item;
        }
    }

    $productIds = array_unique(array_merge(array_keys($standingByProduct), array_keys($dailyByProduct)));
    sort($productIds);

    $lines = [];
    foreach ($productIds as $pid) {
        $regularQty = isset($standingByProduct[$pid]) ? (int)$standingByProduct[$pid]['quantity'] : 0;
        $deliveryQty = isset($dailyByProduct[$pid]) ? (int)$dailyByProduct[$pid]['quantity'] : $regularQty;
        if (!$daily && $regularQty > 0) {
            $deliveryQty = $regularQty;
        }
        $name = $standingByProduct[$pid]['product_name']
            ?? ($dailyByProduct[$pid]['product_name'] ?? 'Product #' . $pid);
        $lines[] = [
            'product_id' => $pid,
            'product_name' => $name,
            'regular_qty' => $regularQty,
            'delivery_qty' => $deliveryQty,
            'diff' => $deliveryQty - $regularQty,
            'item_id' => isset($dailyByProduct[$pid]) ? (int)$dailyByProduct[$pid]['item_id'] : null,
        ];
    }
    return $lines;
}

function bakery_customer_save_standing_line(PDO $db, array $customer, $productId, $dayOfWeek, $quantity) {
    bakery_customer_order_ensure_schema($db);
    $customerId = (int)$customer['id'];
    $productId = (int)$productId;
    $dayOfWeek = bakery_normalize_standing_day((int)$dayOfWeek);
    $quantity = max(0, (int)$quantity);

    if ($productId <= 0 || $dayOfWeek < 1 || $dayOfWeek > 7) {
        throw new InvalidArgumentException('Invalid standing order data');
    }
    if (!bakery_customer_product_row($db, $productId)) {
        throw new InvalidArgumentException('Unknown product');
    }

    $oldQty = bakery_customer_standing_qty($db, $customerId, $productId, $dayOfWeek);
    $product = bakery_customer_product_row($db, $productId);
    $fullLabels = bakery_standing_day_full_labels();

    bakery_standing_order_upsert($db, $customerId, $productId, $dayOfWeek, $quantity);

    if ($oldQty !== $quantity) {
        $dayLabel = $fullLabels[$dayOfWeek] ?? 'Day ' . $dayOfWeek;
        bakery_portal_record_event($db, BAKERY_OP_PORTAL_STANDING_CHANGED,
            $customer['name'] . ' changed regular ' . $dayLabel . ' ' . $product['name'] . ': ' . $oldQty . ' → ' . $quantity,
            $customerId,
            [
                'product_id' => $productId,
                'metadata' => [
                    'day_of_week' => $dayOfWeek,
                    'product_name' => $product['name'],
                    'old_quantity' => $oldQty,
                    'new_quantity' => $quantity,
                    'scope' => 'regular',
                ],
            ]
        );
        bakery_customer_notify_standing_changed(
            $db, $customer, $dayLabel, $product['name'], $oldQty, $quantity, $dayOfWeek, $productId
        );
    }

    return [
        'old_quantity' => $oldQty,
        'new_quantity' => $quantity,
        'product_name' => $product['name'],
        'day_of_week' => $dayOfWeek,
        'day_label' => $fullLabels[$dayOfWeek] ?? '',
    ];
}

function bakery_customer_save_daily_line(PDO $db, array $customer, $date, $productId, $quantity, $quiet = false) {
    bakery_customer_order_ensure_schema($db);
    $customerId = (int)$customer['id'];
    $productId = (int)$productId;
    $quantity = max(0, (int)$quantity);

    $dateObj = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid delivery date');
    }
    if ($date < date('Y-m-d')) {
        throw new InvalidArgumentException(bakery_portal_mutation_text(
            'portal.error_past_delivery',
            'Past deliveries cannot be changed.',
            'No se pueden cambiar entregas pasadas.'
        ));
    }
    if ($productId <= 0 || !bakery_customer_product_row($db, $productId)) {
        throw new InvalidArgumentException('Unknown product');
    }

    bakery_portal_ensure_cutoff_helpers();
    bakery_portal_assert_customer_write_open((string)$date);

    $state = bakery_customer_delivery_state($db, $customerId, $date);
    if ($state['skipped']) {
        throw new RuntimeException(bakery_t('portal.delivery_skipped_notice'));
    }
    if ($state['paused']) {
        throw new RuntimeException(bakery_t('portal.delivery_paused_notice'));
    }
    if ($state['locked'] || in_array((string)($state['status'] ?? ''), ['delivered', 'invoiced'], true)) {
        throw new RuntimeException(bakery_t('portal.delivery_locked_notice'));
    }
    if (!empty($state['daily_order_id']) && function_exists('bakery_billing_header_is_historical')
        && bakery_billing_header_is_historical($db, (int)$state['daily_order_id'])) {
        throw new RuntimeException(bakery_t('portal.delivery_locked_notice'));
    }

    $dayOfWeek = bakery_standing_day_from_date($date);
    $regularQty = bakery_customer_standing_qty($db, $customerId, $productId, $dayOfWeek);
    $product = bakery_customer_product_row($db, $productId);

    $dailyOrderId = bakery_customer_ensure_daily_order($db, $customer, $date);
    $auditBefore = bakery_audit_daily_line_lookup($db, $dailyOrderId, $productId);
    $existing = $auditBefore;
    $oldQty = $existing ? (int)$existing['quantity'] : $regularQty;

    if ($quantity > 0) {
        $unitPrice = bakery_resolve_customer_price($db, $customer, $product);
        $lineTotal = round($quantity * $unitPrice, 2);
        if ($existing) {
            $upd = $db->prepare(
                'UPDATE daily_order_items SET quantity = ?, unit_price = ?, line_total = ? WHERE id = ?'
            );
            $upd->execute([$quantity, $unitPrice, $lineTotal, (int)$existing['id']]);
        } else {
            $ins = $db->prepare(
                'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $ins->execute([$dailyOrderId, $productId, $quantity, $unitPrice, $lineTotal]);
        }
    } else {
        bakery_daily_order_zero_line($db, (int)$dailyOrderId, $productId, $existing ?: null, (int)$regularQty);
    }
    bakery_customer_update_daily_total($db, $dailyOrderId);
    if ($quantity <= 0) {
        bakery_daily_order_block_standing_fill_if_empty($db, (int)$dailyOrderId);
    }
    bakery_audit_daily_line_diff($db, $auditBefore, bakery_audit_daily_line_lookup($db, $dailyOrderId, $productId));

    if ($oldQty !== $quantity && !$quiet) {
        bakery_portal_record_event($db, BAKERY_OP_PORTAL_DAILY_CHANGED,
            $customer['name'] . ' changed delivery ' . $date . ' ' . $product['name'] . ': ' . $oldQty . ' → ' . $quantity,
            $customerId,
            [
                'operational_date' => $date,
                'daily_order_id' => $dailyOrderId,
                'product_id' => $productId,
                'metadata' => [
                    'product_name' => $product['name'],
                    'regular_quantity' => $regularQty,
                    'old_quantity' => $oldQty,
                    'new_quantity' => $quantity,
                    'scope' => 'delivery',
                ],
            ]
        );
        bakery_customer_notify_daily_changed(
            $db, $customer, $date, $product['name'], $oldQty, $quantity, $dailyOrderId, $productId
        );
    }

    return [
        'daily_order_id' => $dailyOrderId,
        'old_quantity' => $oldQty,
        'new_quantity' => $quantity,
        'regular_quantity' => $regularQty,
        'product_name' => $product['name'],
        'diff_from_regular' => $quantity - $regularQty,
        'date' => $date,
        'day_label' => bakery_standing_day_full_labels()[$dayOfWeek] ?? '',
    ];
}

function bakery_customer_skip_delivery(PDO $db, array $customer, $date, $note = '') {
    bakery_customer_order_ensure_schema($db);
    $customerId = (int)$customer['id'];

    $dateObj = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid delivery date');
    }
    if ($date < date('Y-m-d')) {
        throw new InvalidArgumentException(bakery_portal_mutation_text(
            'portal.error_past_delivery',
            'Past deliveries cannot be changed.',
            'No se pueden cambiar entregas pasadas.'
        ));
    }

    bakery_portal_ensure_cutoff_helpers();
    bakery_portal_assert_customer_write_open((string)$date);

    $state = bakery_customer_delivery_state($db, $customerId, $date);
    if ($state['locked'] || in_array((string)($state['status'] ?? ''), ['delivered', 'invoiced'], true)) {
        throw new RuntimeException(bakery_t('portal.delivery_locked_notice'));
    }
    if (in_array((string)($state['assignment_status'] ?? ''), ['delivered', 'failed'], true)) {
        throw new RuntimeException(bakery_t('portal.delivery_locked_notice'));
    }
    if (!empty($state['daily_order_id']) && function_exists('bakery_billing_header_is_historical')
        && bakery_billing_header_is_historical($db, (int)$state['daily_order_id'])) {
        throw new RuntimeException(bakery_t('portal.delivery_locked_notice'));
    }

    $note = trim((string)$note);
    $stmt = $db->prepare(
        'INSERT INTO customer_delivery_skips (customer_id, skip_date, note)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE note = VALUES(note)'
    );
    $stmt->execute([$customerId, $date, $note !== '' ? $note : null]);
    bakery_customer_delivery_blocks_forget();

    $daily = bakery_customer_daily_order_row($db, $customerId, $date);
    if ($daily && !$state['locked']) {
        $goodsOnly = bakery_order_goods_only_sql($db);
        $skippedLines = $db->prepare(
            'SELECT id, quantity, unit_price FROM daily_order_items WHERE daily_order_id = ?' . $goodsOnly
        );
        $skippedLines->execute([(int)$daily['id']]);
        $skippedRows = $skippedLines->fetchAll(PDO::FETCH_ASSOC);
        $db->prepare(
            'DELETE FROM daily_order_items WHERE daily_order_id = ?' . $goodsOnly
        )->execute([(int)$daily['id']]);
        foreach ($skippedRows as $skippedRow) {
            bakery_audit_daily_line_diff($db, $skippedRow, null);
        }
        bakery_customer_update_daily_total($db, (int)$daily['id']);
        $db->prepare(
            'UPDATE daily_orders SET notes = ? WHERE id = ?'
        )->execute(['Customer skipped delivery', (int)$daily['id']]);
        bakery_daily_order_block_standing_fill_if_empty($db, (int)$daily['id']);
    }

    bakery_portal_record_event($db, BAKERY_OP_PORTAL_DELIVERY_SKIPPED,
        $customer['name'] . ' skipped delivery ' . $date,
        $customerId,
        [
            'operational_date' => $date,
            'daily_order_id' => $daily ? (int)$daily['id'] : null,
            'metadata' => [
                'note' => $note !== '' ? $note : null,
                'skip' => true,
                'stop_left_on_route' => true,
                'assignment_removed' => false,
                'needs_manager_stop_removal' => true,
            ],
        ]
    );
    bakery_customer_notify_delivery_skipped(
        $db, $customer, $date, $daily ? (int)$daily['id'] : null
    );

    return ['date' => $date, 'skipped' => true];
}

function bakery_customer_unskip_delivery(PDO $db, array $customer, $date) {
    bakery_customer_order_ensure_schema($db);
    $customerId = (int)$customer['id'];

    $dateObj = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid delivery date');
    }
    if ($date < date('Y-m-d')) {
        throw new InvalidArgumentException(bakery_portal_mutation_text(
            'portal.error_past_delivery',
            'Past deliveries cannot be changed.',
            'No se pueden cambiar entregas pasadas.'
        ));
    }

    bakery_portal_ensure_cutoff_helpers();
    bakery_portal_assert_customer_write_open((string)$date);

    if (!bakery_customer_delivery_is_skipped($db, $customerId, $date)) {
        throw new RuntimeException(bakery_portal_mutation_text(
            'portal.error_not_skipped',
            'This delivery is not skipped.',
            'Esta entrega no está omitida.'
        ));
    }

    $state = bakery_customer_delivery_state($db, $customerId, $date);
    if (!empty($state['paused'])) {
        throw new RuntimeException(bakery_t('portal.delivery_paused_notice'));
    }
    if ($state['locked'] || in_array((string)($state['status'] ?? ''), ['delivered', 'invoiced'], true)
        || in_array((string)($state['assignment_status'] ?? ''), ['delivered'], true)) {
        throw new RuntimeException(bakery_t('portal.delivery_locked_notice'));
    }
    if (!empty($state['daily_order_id']) && function_exists('bakery_billing_header_is_historical')
        && bakery_billing_header_is_historical($db, (int)$state['daily_order_id'])) {
        throw new RuntimeException(bakery_t('portal.delivery_locked_notice'));
    }

    $started = false;
    if (!$db->inTransaction()) {
        $db->beginTransaction();
        $started = true;
    }
    try {
        $stmt = $db->prepare(
            'DELETE FROM customer_delivery_skips WHERE customer_id = ? AND skip_date = ?'
        );
        $stmt->execute([$customerId, $date]);
        bakery_customer_delivery_blocks_forget();

        $dailyOrderId = bakery_customer_ensure_daily_order($db, $customer, $date);
        $dayOfWeek = bakery_standing_day_from_date($date);
        foreach (bakery_customer_standing_lines($db, $customerId, $dayOfWeek) as $line) {
            $qty = (int)$line['quantity'];
            if ($qty <= 0) {
                continue;
            }
            bakery_customer_save_daily_line($db, $customer, $date, (int)$line['product_id'], $qty, true);
        }
        if (function_exists('bakery_daily_order_set_standing_fill_blocked')) {
            bakery_daily_order_set_standing_fill_blocked($db, (int)$dailyOrderId, false);
        }
        $db->prepare('UPDATE daily_orders SET notes = NULL WHERE id = ? AND notes = ?')
            ->execute([(int)$dailyOrderId, 'Customer skipped delivery']);
        if ($started) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) {
            $db->rollBack();
        }
        bakery_customer_delivery_blocks_forget();
        throw $e;
    }

    bakery_portal_record_event($db, BAKERY_OP_PORTAL_DELIVERY_UNSKIPPED,
        $customer['name'] . ' restored delivery ' . $date,
        $customerId,
        [
            'operational_date' => $date,
            'daily_order_id' => (int)$dailyOrderId,
            'metadata' => ['restored_from_standing' => true],
        ]
    );
    bakery_customer_notify_delivery_restored($db, $customer, $date, (int)$dailyOrderId);

    return ['date' => $date, 'skipped' => false, 'daily_order_id' => (int)$dailyOrderId];
}

function bakery_customer_create_pause_range(PDO $db, array $customer, $pauseStart, $pauseEnd, $note = '') {
    bakery_customer_order_ensure_schema($db);
    $customerId = (int)$customer['id'];

    $startObj = DateTime::createFromFormat('!Y-m-d', $pauseStart);
    $endObj = DateTime::createFromFormat('!Y-m-d', $pauseEnd);
    if (!$startObj || $startObj->format('Y-m-d') !== $pauseStart
        || !$endObj || $endObj->format('Y-m-d') !== $pauseEnd) {
        throw new InvalidArgumentException('Invalid pause dates');
    }
    if ($pauseEnd < $pauseStart) {
        throw new InvalidArgumentException('Pause end must be on or after start');
    }
    if ($pauseEnd < date('Y-m-d')) {
        throw new InvalidArgumentException('Cannot pause dates in the past');
    }
    bakery_portal_ensure_cutoff_helpers();
    $cursor = $pauseStart < date('Y-m-d') ? date('Y-m-d') : $pauseStart;
    while ($cursor <= $pauseEnd) {
        bakery_portal_assert_customer_write_open($cursor);
        $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
    }

    $note = trim((string)$note);
    $stmt = $db->prepare(
        'INSERT INTO customer_delivery_pauses (customer_id, pause_start, pause_end, note)
         VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$customerId, $pauseStart, $pauseEnd, $note !== '' ? $note : null]);
    $pauseId = (int)$db->lastInsertId();
    bakery_customer_delivery_blocks_forget();

    bakery_portal_record_event($db, BAKERY_OP_PORTAL_PAUSE_CREATED,
        $customer['name'] . ' paused deliveries ' . $pauseStart . ' through ' . $pauseEnd,
        $customerId,
        [
            'metadata' => [
                'pause_id' => $pauseId,
                'pause_start' => $pauseStart,
                'pause_end' => $pauseEnd,
                'note' => $note !== '' ? $note : null,
            ],
        ]
    );
    bakery_customer_notify_pause_scheduled($db, $customer, $pauseStart, $pauseEnd, $pauseId);

    return ['pause_id' => $pauseId, 'pause_start' => $pauseStart, 'pause_end' => $pauseEnd];
}

function bakery_customer_remove_pause_range(PDO $db, array $customer, $pauseId) {
    bakery_customer_order_ensure_schema($db);
    $customerId = (int)$customer['id'];
    $pauseId = (int)$pauseId;

    $stmt = $db->prepare(
        'SELECT pause_start, pause_end FROM customer_delivery_pauses WHERE id = ? AND customer_id = ? LIMIT 1'
    );
    $stmt->execute([$pauseId, $customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new InvalidArgumentException('Pause not found');
    }

    bakery_portal_ensure_cutoff_helpers();
    $pauseStart = (string)$row['pause_start'];
    $pauseEnd = (string)$row['pause_end'];
    $lastClosed = bakery_portal_last_closed_delivery_date();

    if ($pauseEnd <= $lastClosed) {
        throw new RuntimeException(bakery_portal_cutoff_error($pauseEnd < date('Y-m-d') ? date('Y-m-d') : $pauseEnd));
    }

    if ($pauseStart > $lastClosed) {
        $cursor = $pauseStart < date('Y-m-d') ? date('Y-m-d') : $pauseStart;
        while ($cursor <= $pauseEnd) {
            bakery_portal_assert_customer_write_open($cursor);
            $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
        }
        $db->prepare('DELETE FROM customer_delivery_pauses WHERE id = ? AND customer_id = ?')
            ->execute([$pauseId, $customerId]);
        bakery_customer_delivery_blocks_forget();
        bakery_portal_record_event($db, BAKERY_OP_PORTAL_PAUSE_REMOVED,
            $customer['name'] . ' resumed deliveries (removed pause ' . $pauseStart . ' ' . bakery_locale_range_word() . ' ' . $pauseEnd . ')',
            $customerId,
            [
                'metadata' => [
                    'pause_id' => $pauseId,
                    'pause_start' => $pauseStart,
                    'pause_end' => $pauseEnd,
                ],
            ]
        );
        return ['pause_id' => $pauseId, 'removed' => true];
    }

    $db->prepare('UPDATE customer_delivery_pauses SET pause_end = ? WHERE id = ? AND customer_id = ?')
        ->execute([$lastClosed, $pauseId, $customerId]);
    bakery_customer_delivery_blocks_forget();
    bakery_portal_record_event($db, BAKERY_OP_PORTAL_PAUSE_REMOVED,
        $customer['name'] . ' resumed deliveries after ' . $lastClosed,
        $customerId,
        [
            'metadata' => [
                'pause_id' => $pauseId,
                'pause_start' => $pauseStart,
                'pause_end' => $lastClosed,
                'shortened' => true,
            ],
        ]
    );

    return ['pause_id' => $pauseId, 'removed' => false, 'shortened' => true, 'pause_end' => $lastClosed];
}

/**
 * Pause one standing week after the same cut-off and ownership checks as other portal writes.
 *
 * @return array{week_start:string}
 */
function bakery_customer_pause_week(PDO $db, array $customer, $weekStart, $note = '') {
    bakery_customer_order_ensure_schema($db);
    $customerId = (int)$customer['id'];
    $weekStart = bakery_week_start_monday($weekStart);
    $weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 days'));
    if ($weekEnd < date('Y-m-d')) {
        throw new InvalidArgumentException(bakery_portal_mutation_text(
            'portal.error_past_delivery',
            'Past deliveries cannot be changed.',
            'No se pueden cambiar entregas pasadas.'
        ));
    }
    bakery_portal_ensure_cutoff_helpers();
    $cursor = $weekStart < date('Y-m-d') ? date('Y-m-d') : $weekStart;
    while ($cursor <= $weekEnd) {
        bakery_portal_assert_customer_write_open($cursor);
        $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
    }

    $note = trim((string)$note);
    $stmt = $db->prepare(
        'INSERT INTO standing_order_pauses (customer_id, week_start, note)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE note = VALUES(note)'
    );
    $stmt->execute([$customerId, $weekStart, $note !== '' ? $note : null]);
    bakery_customer_paused_week_starts_forget();
    bakery_portal_record_event($db, BAKERY_OP_PORTAL_PAUSE_CREATED,
        $customer['name'] . ' paused week starting ' . $weekStart,
        $customerId,
        ['metadata' => ['week_start' => $weekStart, 'type' => 'week']]
    );
    bakery_customer_notify_pause_scheduled($db, $customer, $weekStart, $weekEnd);

    return ['week_start' => $weekStart];
}

/**
 * Resume a paused standing week.
 *
 * @return array{week_start:string}
 */
function bakery_customer_unpause_week(PDO $db, array $customer, $weekStart) {
    bakery_customer_order_ensure_schema($db);
    $customerId = (int)$customer['id'];
    $weekStart = bakery_week_start_monday($weekStart);
    $weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 days'));
    bakery_portal_ensure_cutoff_helpers();
    $cursor = $weekStart < date('Y-m-d') ? date('Y-m-d') : $weekStart;
    while ($cursor <= $weekEnd) {
        if ($cursor >= date('Y-m-d') && !bakery_portal_staff_can_override_cutoff()
            && !bakery_portal_order_is_open($cursor)) {
            throw new RuntimeException(bakery_portal_text(
                'portal.error_week_pause_closed',
                [],
                'This week can no longer be resumed online. Ask for a change.',
                'Esta semana ya no se puede reanudar en línea. Pida un cambio.'
            ));
        }
        $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
    }

    $stmt = $db->prepare(
        'DELETE FROM standing_order_pauses WHERE customer_id = ? AND week_start = ?'
    );
    $stmt->execute([$customerId, $weekStart]);
    bakery_customer_paused_week_starts_forget();
    bakery_portal_record_event($db, BAKERY_OP_PORTAL_PAUSE_REMOVED,
        $customer['name'] . ' resumed week starting ' . $weekStart,
        $customerId,
        ['metadata' => ['week_start' => $weekStart, 'type' => 'week']]
    );

    return ['week_start' => $weekStart];
}

function bakery_customer_active_pause_ranges(PDO $db, $customerId) {
    bakery_customer_order_ensure_schema($db);
    if (!table_exists($db, 'customer_delivery_pauses')) {
        return [];
    }
    $stmt = $db->prepare(
        'SELECT id, pause_start, pause_end, note, created_at
         FROM customer_delivery_pauses
         WHERE customer_id = ? AND pause_end >= CURDATE()
         ORDER BY pause_start'
    );
    $stmt->execute([(int)$customerId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function bakery_customer_request_change(PDO $db, array $customer, $date, $message, array $details = []) {
    bakery_customer_order_ensure_schema($db);
    $customerId = (int)$customer['id'];
    $message = trim((string)$message);
    if ($message === '') {
        throw new InvalidArgumentException('Please describe the change you need');
    }

    $dateObj = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid delivery date');
    }

    $daily = bakery_customer_daily_order_row($db, $customerId, $date);
    $details['requested_at'] = date('c');
    if ($daily) {
        $details['order_status'] = $daily['status'];
    }

    $stmt = $db->prepare(
        'INSERT INTO customer_change_requests
         (customer_id, order_date, daily_order_id, request_type, message, status, metadata)
         VALUES (?, ?, ?, \'delivery_change\', ?, \'pending\', ?)'
    );
    $stmt->execute([
        $customerId,
        $date,
        $daily ? (int)$daily['id'] : null,
        $message,
        json_encode($details, JSON_UNESCAPED_UNICODE),
    ]);
    $requestId = (int)$db->lastInsertId();

    bakery_portal_record_event($db, BAKERY_OP_PORTAL_CHANGE_REQUESTED,
        $customer['name'] . ' requested a change for delivery ' . $date,
        $customerId,
        [
            'operational_date' => $date,
            'daily_order_id' => $daily ? (int)$daily['id'] : null,
            'metadata' => [
                'request_id' => $requestId,
                'message' => $message,
            ],
        ]
    );
    bakery_customer_notify_change_requested($db, $customer, $date, $requestId);

    return ['request_id' => $requestId, 'date' => $date];
}

function bakery_customer_format_confirmation(array $result, $scope = 'standing') {
    if ($scope === 'standing') {
        return [
            'title' => bakery_t('portal.confirm_regular_changed', [
                'day' => $result['day_label'] ?? '',
            ]),
            'lines' => [
                bakery_t('portal.confirm_qty_change', [
                    'product' => $result['product_name'] ?? '',
                    'old' => $result['old_quantity'] ?? 0,
                    'new' => $result['new_quantity'] ?? 0,
                ]),
            ],
            'unchanged' => bakery_t('portal.confirm_regular_unchanged'),
        ];
    }

    $dateFormatted = format_date($result['date'] ?? '');
    $dayLabel = (string)($result['day_label'] ?? '');
    if ($dayLabel === '' && !empty($result['date'])) {
        $labels = bakery_standing_day_full_labels();
        $dayLabel = $labels[bakery_standing_day_from_date((string)$result['date'])] ?? '';
    }
    return [
        'title' => bakery_t('portal.confirm_delivery_changed', ['date' => $dateFormatted]),
        'lines' => [
            bakery_t('portal.confirm_qty_change', [
                'product' => $result['product_name'] ?? '',
                'old' => $result['old_quantity'] ?? 0,
                'new' => $result['new_quantity'] ?? 0,
            ]),
            bakery_t('portal.confirm_regular_remains', [
                'day' => $dayLabel,
                'product' => $result['product_name'] ?? '',
                'qty' => $result['regular_quantity'] ?? 0,
            ]),
        ],
        'unchanged' => bakery_t('portal.confirm_regular_schedule_unchanged'),
    ];
}

/**
 * Soft-close / reopen a wholesale client. Sole write path for customers.is_active.
 *
 * Deactivation retires eligible future dated demand. Reactivation does not
 * revive retired rows; standing generation recreates future demand.
 *
 * @return array{customer_id:int,is_active:bool,retired:array}
 */
function bakery_customer_apply_active_status(PDO $db, int $customerId, bool $isActive, string $reason = ''): array
{
    if ($customerId <= 0) {
        throw new InvalidArgumentException('A valid customer is required.');
    }

    $stmt = $db->prepare(
        'SELECT id, name, is_active FROM customers WHERE id = ? LIMIT 1'
    );
    $stmt->execute([$customerId]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer) {
        throw new RuntimeException('Customer not found.');
    }

    $reason = trim($reason);
    $update = $db->prepare(
        'UPDATE customers
         SET is_active = ?, inactive_at = ?, inactive_reason = ?
         WHERE id = ?'
    );
    $update->execute([
        $isActive ? 1 : 0,
        $isActive ? null : date('Y-m-d H:i:s'),
        $isActive ? null : ($reason !== '' ? $reason : null),
        $customerId,
    ]);
    // An archived customer is always inactive, so reactivating also unarchives.
    if ($isActive && bakery_customer_archive_ready($db)) {
        $db->prepare('UPDATE customers SET archived_at = NULL WHERE id = ?')->execute([$customerId]);
    }

    $retired = [
        'orders_retired' => 0,
        'orders_protected' => 0,
        'assignments_removed' => 0,
        'daily_order_ids' => [],
    ];
    if (!$isActive) {
        $retired = bakery_customer_retire_inactive_future_demand(
            $db,
            $customerId,
            (string)$customer['name']
        );
    }

    return [
        'customer_id' => $customerId,
        'is_active' => $isActive,
        'retired' => $retired,
    ];
}

/** True once migration 127 added customers.archived_at. */
function bakery_customer_archive_ready(PDO $db): bool
{
    static $ready = [];
    $key = spl_object_id($db);
    if (!array_key_exists($key, $ready)) {
        $ready[$key] = function_exists('column_exists') && column_exists($db, 'customers', 'archived_at');
    }
    return $ready[$key];
}

/**
 * SQL condition that leaves archived customers out of a list.
 * Empty string before migration 127, so callers can append it as-is.
 */
function bakery_customer_not_archived_sql(PDO $db, string $alias = ''): string
{
    if (!bakery_customer_archive_ready($db)) {
        return '';
    }
    $column = ($alias !== '' ? $alias . '.' : '') . 'archived_at';
    return $column . ' IS NULL';
}

/**
 * Archive or unarchive a customer. Sole write path for customers.archived_at.
 *
 * Archiving makes the customer inactive first (through
 * bakery_customer_apply_active_status, so future demand is retired), then
 * stamps archived_at. History, invoices and billing are not touched.
 * Unarchiving clears archived_at and leaves the customer inactive;
 * reactivating is a separate, deliberate step.
 *
 * @return array{customer_id:int,archived:bool,retired:array|null}
 */
function bakery_customer_set_archived(PDO $db, int $customerId, bool $archive, string $reason = ''): array
{
    if ($customerId <= 0) {
        throw new InvalidArgumentException('A valid customer is required.');
    }
    if (!bakery_customer_archive_ready($db)) {
        throw new RuntimeException('Customer archive needs database migration 127_customer_archive.');
    }

    $stmt = $db->prepare('SELECT id, is_active, archived_at FROM customers WHERE id = ? LIMIT 1');
    $stmt->execute([$customerId]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer) {
        throw new RuntimeException('Customer not found.');
    }
    $wasArchived = $customer['archived_at'] !== null;

    $retired = null;
    if ($archive) {
        if ((int)$customer['is_active'] === 1) {
            $result = bakery_customer_apply_active_status($db, $customerId, false, $reason);
            $retired = $result['retired'];
        }
        if (!$wasArchived) {
            $db->prepare('UPDATE customers SET archived_at = ? WHERE id = ?')
                ->execute([date('Y-m-d H:i:s'), $customerId]);
        }
    } elseif ($wasArchived) {
        $db->prepare('UPDATE customers SET archived_at = NULL WHERE id = ?')
            ->execute([$customerId]);
    }

    if ($wasArchived !== $archive && function_exists('bakery_audit_write')) {
        bakery_audit_write(
            $db,
            'customer',
            $customerId,
            $archive ? 'archive' : 'unarchive',
            'archived',
            $wasArchived ? '1' : '0',
            $archive ? '1' : '0'
        );
    }

    return [
        'customer_id' => $customerId,
        'archived' => $archive,
        'retired' => $retired,
    ];
}

/**
 * Stop unstarted future operational demand for a client that is no longer active.
 * Keeps the dated order shell. Does not rewrite past or in-progress work.
 *
 * @return array{orders_retired:int,orders_protected:int,assignments_removed:int,daily_order_ids:list<int>}
 */
function bakery_customer_retire_inactive_future_demand(PDO $db, int $customerId, string $customerName = ''): array
{
    // daily_order_generation.php requires this file before the removal log
    // exists, so load it only when a caller has not already done so.
    if (!function_exists('bakery_dated_route_log_removal')) {
        require_once __DIR__ . '/daily_order_generation.php';
    }
    if (function_exists('bakery_dated_route_removal_log_ready')) {
        bakery_dated_route_removal_log_ready($db);
    }
    $today = date('Y-m-d');
    $result = [
        'orders_retired' => 0,
        'orders_protected' => 0,
        'assignments_removed' => 0,
        'daily_order_ids' => [],
    ];
    if ($customerId <= 0) {
        return $result;
    }

    $stmt = $db->prepare(
        'SELECT do.id, do.order_date, do.status, do.notes,
                (
                    SELECT doa.delivery_status
                    FROM daily_order_assignments doa
                    WHERE doa.daily_order_id = do.id AND doa.delivery_date = do.order_date
                    ORDER BY doa.id LIMIT 1
                ) AS assignment_status
         FROM daily_orders do
         WHERE do.customer_id = ?
           AND do.order_date >= ?
         ORDER BY do.order_date, do.id'
    );
    $stmt->execute([$customerId, $today]);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($orders === []) {
        return $result;
    }

    $deleteItems = $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?');
    $updateOrder = $db->prepare(
        'UPDATE daily_orders SET total_amount = 0, notes = ? WHERE id = ?'
    );
    $deletePendingAssignments = $db->prepare(
        "DELETE FROM daily_order_assignments
         WHERE daily_order_id = ?
           AND delivery_date = ?
           AND COALESCE(delivery_status, 'pending') IN ('pending', 'cancelled')"
    );

    foreach ($orders as $order) {
        $dailyOrderId = (int)$order['id'];
        $orderDate = (string)$order['order_date'];
        if (bakery_demand_review_is_advanced_status(
            $order['status'] ?? null,
            $order['assignment_status'] ?? null
        )) {
            $result['orders_protected']++;
            continue;
        }

        $deleteItems->execute([$dailyOrderId]);
        $itemsRemoved = $deleteItems->rowCount();
        if (function_exists('bakery_dated_route_log_removal')) {
            $pendingStops = $db->prepare(
                "SELECT driver_id, daily_order_id
                 FROM daily_order_assignments
                 WHERE daily_order_id = ?
                   AND delivery_date = ?
                   AND COALESCE(delivery_status, 'pending') IN ('pending', 'cancelled')"
            );
            $pendingStops->execute([$dailyOrderId, $orderDate]);
            foreach ($pendingStops->fetchAll(PDO::FETCH_ASSOC) as $pendingStop) {
                bakery_dated_route_log_removal(
                    $db,
                    $orderDate,
                    $customerId,
                    (int)$pendingStop['driver_id'],
                    $dailyOrderId,
                    'customer_inactive',
                    'customer_retire_inactive_future_demand',
                    false
                );
            }
        }
        $deletePendingAssignments->execute([$dailyOrderId, $orderDate]);
        $assignmentsRemoved = $deletePendingAssignments->rowCount();
        $result['assignments_removed'] += $assignmentsRemoved;

        $existingNotes = trim((string)($order['notes'] ?? ''));
        $inactiveNote = 'Customer inactive';
        $notes = $existingNotes === '' || strpos($existingNotes, $inactiveNote) === false
            ? trim($existingNotes . ($existingNotes !== '' ? "\n" : '') . $inactiveNote)
            : $existingNotes;
        $updateOrder->execute([$notes, $dailyOrderId]);

        if ($itemsRemoved > 0 || $assignmentsRemoved > 0 || strpos($existingNotes, $inactiveNote) === false) {
            $result['orders_retired']++;
            $result['daily_order_ids'][] = $dailyOrderId;
        }
    }

    if ($result['orders_retired'] > 0 || $result['orders_protected'] > 0) {
        $label = $customerName !== '' ? $customerName : ('customer #' . $customerId);
        bakery_record_operational_event(
            $db,
            BAKERY_OP_DAILY_ORDER_CLEARED,
            $label . ' made inactive; retired ' . $result['orders_retired']
                . ' future dated order(s)'
                . ($result['orders_protected'] > 0
                    ? (', protected ' . $result['orders_protected'])
                    : ''),
            [
                'customer_id' => $customerId,
                'operational_date' => $today,
                'metadata' => [
                    'reason' => 'customer_inactive',
                    'daily_order_ids' => $result['daily_order_ids'],
                    'orders_retired' => $result['orders_retired'],
                    'orders_protected' => $result['orders_protected'],
                    'assignments_removed' => $result['assignments_removed'],
                ],
            ]
        );
    }

    return $result;
}
