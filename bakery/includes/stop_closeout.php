<?php
/**
 * Manager close-out of stops nobody recorded.
 *
 * Drivers sometimes leave a stop without marking delivered or not delivered.
 * Those stops never invoice, never carry, and throw off planning. This file
 * lists yesterday and the days before it, then lets a manager close one stop
 * at a time: delivered as planned, not delivered, or carry pan dulce forward.
 *
 * The lookback length is BAKERY_STOP_CLOSEOUT_LOOKBACK_DAYS (default 7).
 * Customer delivered and invoice notices fire from this file after a late
 * close. BAKERY_STOP_CLOSEOUT_NOTIFY_CUSTOMER keeps today's behaviour (on).
 * Quieting an older close is an owner decision.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/order_goods.php';
require_once __DIR__ . '/pan_carry.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/delivery_recovery.php';
require_once __DIR__ . '/delivery_proof.php';
require_once __DIR__ . '/payment_terms.php';
require_once __DIR__ . '/customer_portal.php';
require_once __DIR__ . '/customer_notifications.php';
require_once __DIR__ . '/operational_timeline.php';
require_once __DIR__ . '/cod_square_guard.php';

/** Yesterday plus the days before it. Owner may change this; default is 7. */
const BAKERY_STOP_CLOSEOUT_LOOKBACK_DAYS = 7;

/** Today's behaviour: a late close still sends the customer notices. */
const BAKERY_STOP_CLOSEOUT_NOTIFY_CUSTOMER = true;

function bakery_stop_closeout_lookback_days(): int
{
    $days = (int)BAKERY_STOP_CLOSEOUT_LOOKBACK_DAYS;
    return max(1, min(31, $days));
}

/**
 * Inclusive date window: yesterday back through lookback days.
 *
 * @return array{start:string,end:string,days:int}
 */
function bakery_stop_closeout_window(?string $today = null): array
{
    $today = $today !== null && $today !== ''
        ? bakery_survey_validate_ymd($today)
        : date('Y-m-d');
    $days = bakery_stop_closeout_lookback_days();
    $end = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
    $start = (new DateTimeImmutable($end))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
    return ['start' => $start, 'end' => $end, 'days' => $days];
}

function bakery_stop_closeout_h($value): string
{
    return bakery_ui_h($value);
}

function bakery_stop_closeout_text(string $key, array $params = [], string $fallback = ''): string
{
    if (!function_exists('bakery_t')) {
        return $fallback !== '' ? $fallback : $key;
    }
    $text = bakery_t($key, $params);
    if ($text === $key && $fallback !== '') {
        return $fallback;
    }
    return $text;
}

function bakery_stop_closeout_assert_manager(): void
{
    if (!function_exists('bakery_user_has_role')) {
        require_once __DIR__ . '/auth.php';
    }
    if (function_exists('bakery_user_has_role') && bakery_user_has_role(['administrator', 'manager'])) {
        return;
    }
    if (PHP_SAPI === 'cli') {
        throw new RuntimeException('Forbidden', 403);
    }
    bakery_require_role(['administrator', 'manager']);
}

/**
 * Load bakery_confirm_delivery. Loop 12 adds BAKERY_DELIVERY_LIBRARY_ONLY so
 * a browser request can include the delivery page without its JSON dispatcher.
 */
function bakery_stop_closeout_load_confirm_lib(): void
{
    if (function_exists('bakery_confirm_delivery')) {
        return;
    }
    if (!defined('BAKERY_DELIVERY_LIBRARY_ONLY')) {
        define('BAKERY_DELIVERY_LIBRARY_ONLY', true);
    }
    require_once dirname(__DIR__) . '/complete_delivery.php';
}

/**
 * Goods-only planned pieces, matching My Route: store credits out, barras and
 * bolillos counted apart.
 */
function bakery_stop_closeout_pieces_sql(PDO $db, string $alias = 'doi'): string
{
    $sql = bakery_order_goods_only_sql($db, $alias);
    if (function_exists('bakery_counted_separately_products')) {
        $ids = array_keys(bakery_counted_separately_products($db));
        if ($ids !== []) {
            $column = ($alias !== '' ? $alias . '.' : '') . 'product_id';
            $sql .= ' AND ' . $column . ' NOT IN (' . implode(',', array_map('intval', $ids)) . ')';
        }
    }
    return $sql;
}

/**
 * One query for the lookback window. Not one query per day or per stop.
 *
 * @return array{available:bool,count:?int,days:list<array<string,mixed>>,start:string,end:string}
 */
function bakery_stop_closeout_list(PDO $db, ?string $today = null, int $assignmentId = 0): array
{
    $window = bakery_stop_closeout_window($today);
    $empty = [
        'available' => false,
        'count' => null,
        'days' => [],
        'start' => $window['start'],
        'end' => $window['end'],
    ];
    if (!function_exists('table_exists') || !table_exists($db, 'daily_order_assignments') || !table_exists($db, 'daily_orders')) {
        return $empty;
    }

    $goodsSql = bakery_order_goods_only_sql($db, 'doi');
    $piecesSql = bakery_stop_closeout_pieces_sql($db, 'doi');
    $hasNotes = function_exists('column_exists') && column_exists($db, 'daily_order_assignments', 'notes');
    $notesSelect = $hasNotes ? 'doa.notes' : 'NULL AS notes';
    $confirmedWhere = function_exists('column_exists') && column_exists($db, 'daily_orders', 'delivery_confirmed_at')
        ? ' AND do.delivery_confirmed_at IS NULL'
        : '';
    $skipSql = table_exists($db, 'customer_delivery_skips')
        ? ' AND NOT EXISTS (SELECT 1 FROM customer_delivery_skips sk WHERE sk.customer_id = do.customer_id AND sk.skip_date = doa.delivery_date)'
        : '';
    $removedSql = table_exists($db, 'dated_route_removals')
        ? ' AND NOT EXISTS (SELECT 1 FROM dated_route_removals rm WHERE rm.customer_id = do.customer_id AND rm.delivery_date = doa.delivery_date)'
        : '';
    $carriedSql = table_exists($db, 'route_carry_forwards')
        ? " AND NOT EXISTS (
                SELECT 1 FROM route_carry_forwards rcf
                WHERE rcf.customer_id = do.customer_id
                  AND rcf.source_date = doa.delivery_date
                  AND rcf.status = 'active'
                  AND rcf.outcome IN ('requested', 'carried', 'restored', 'deduped')
           )"
        : '';
    $photoSql = table_exists($db, 'driver_photos')
        ? "EXISTS (
                SELECT 1 FROM driver_photos dp
                WHERE dp.customer_id = do.customer_id
                  AND dp.delivery_date = doa.delivery_date
                  AND LOWER(dp.photo_type) IN ('before', 'after', 'receipt')
           )"
        : '0';
    $paySql = bakery_payment_terms_pan_dulce_collection_sql($db);
    $squareSelect = '';
    $squareGroup = '';
    if (function_exists('column_exists') && column_exists($db, 'daily_orders', 'square_invoice_id')) {
        $squareSelect .= 'do.square_invoice_id, do.square_status, do.square_paid_at,';
        $squareGroup .= ', do.square_invoice_id, do.square_status, do.square_paid_at';
    }
    if (function_exists('column_exists') && column_exists($db, 'daily_orders', 'cod_square_override_reason')) {
        $squareSelect .= 'do.cod_square_override_reason,';
        $squareGroup .= ', do.cod_square_override_reason';
    }
    $assignmentSql = $assignmentId > 0 ? ' AND doa.id = ?' : '';

    $sql = "SELECT
                doa.id AS assignment_id,
                doa.delivery_date,
                doa.driver_id,
                doa.route_order,
                doa.delivery_status,
                {$notesSelect},
                do.id AS daily_order_id,
                do.customer_id,
                do.status AS order_status,
                {$squareSelect}
                c.name AS customer_name,
                COALESCE(d.name, '') AS driver_name,
                MAX({$paySql}) AS payment_collection,
                MAX({$photoSql}) AS has_proof,
                COALESCE(SUM(CASE WHEN doi.quantity > 0{$piecesSql} THEN doi.quantity ELSE 0 END), 0) AS planned_pieces,
                COALESCE(SUM(CASE WHEN doi.quantity > 0{$goodsSql} THEN doi.line_total ELSE 0 END), 0) AS planned_dollars,
                COALESCE(SUM(CASE
                    WHEN doi.quantity > 0 AND LOWER(pl.name) = 'pan dulce'{$goodsSql}
                    THEN doi.quantity ELSE 0 END), 0) AS pan_qty
            FROM daily_order_assignments doa
            JOIN daily_orders do ON do.id = doa.daily_order_id
            JOIN customers c ON c.id = do.customer_id
            LEFT JOIN drivers d ON d.id = doa.driver_id
            LEFT JOIN daily_order_items doi ON doi.daily_order_id = do.id
            LEFT JOIN products p ON p.id = doi.product_id
            LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
            LEFT JOIN product_lines pl ON pl.id = dt.product_line_id
            WHERE doa.delivery_date BETWEEN ? AND ?
              AND doa.delivery_status IN ('pending', 'in_transit', 'rescheduled', '')
              AND do.status NOT IN ('delivered', 'invoiced')
              {$confirmedWhere}
              {$skipSql}
              {$removedSql}
              {$carriedSql}
              {$assignmentSql}
            GROUP BY doa.id, doa.delivery_date, doa.driver_id, doa.route_order, doa.delivery_status,
                     " . ($hasNotes ? 'doa.notes,' : '') . "
                     do.id, do.customer_id, do.status, c.id, c.name, d.id, d.name{$squareGroup}
            ORDER BY doa.delivery_date DESC, d.name, doa.route_order, doa.id";

    try {
        $stmt = $db->prepare($sql);
        $params = [$window['start'], $window['end']];
        if ($assignmentId > 0) {
            $params[] = $assignmentId;
        }
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('stop closeout list: ' . $e->getMessage());
        return $empty;
    }

    $days = [];
    $count = 0;
    foreach ($rows as $row) {
        $notes = (string)($row['notes'] ?? '');
        if (preg_match('/(^|\n)\s*Skipped:/', $notes) === 1) {
            continue;
        }
        $date = (string)$row['delivery_date'];
        $driverId = (int)$row['driver_id'];
        if (!isset($days[$date])) {
            $days[$date] = ['date' => $date, 'drivers' => []];
        }
        if (!isset($days[$date]['drivers'][$driverId])) {
            $days[$date]['drivers'][$driverId] = [
                'driver_id' => $driverId,
                'driver_name' => (string)($row['driver_name'] ?? ''),
                'stops' => [],
            ];
        }
        $pay = (string)($row['payment_collection'] ?? 'signature');
        if (!in_array($pay, ['cod', 'signature'], true)) {
            $pay = 'signature';
        }
        $status = (string)($row['delivery_status'] ?? '');
        $guard = [
            'square_invoice_id' => (string)($row['square_invoice_id'] ?? ''),
            'square_status' => (string)($row['square_status'] ?? ''),
            'square_paid_at' => (string)($row['square_paid_at'] ?? ''),
            'cod_square_override_reason' => (string)($row['cod_square_override_reason'] ?? ''),
        ];
        $days[$date]['drivers'][$driverId]['stops'][] = [
            'assignment_id' => (int)$row['assignment_id'],
            'daily_order_id' => (int)$row['daily_order_id'],
            'customer_id' => (int)$row['customer_id'],
            'customer_name' => (string)$row['customer_name'],
            'driver_id' => $driverId,
            'driver_name' => (string)($row['driver_name'] ?? ''),
            'delivery_date' => $date,
            'delivery_status' => $status,
            'route_order' => (int)$row['route_order'],
            'planned_pieces' => (int)$row['planned_pieces'],
            'planned_dollars' => round((float)$row['planned_dollars'], 2),
            'pan_qty' => (int)$row['pan_qty'],
            'payment_collection' => $pay,
            'cod_cash_blocked' => $pay === 'cod' && bakery_cod_cash_blocked($guard),
            'has_proof' => !empty($row['has_proof']),
            'is_pan' => (int)$row['pan_qty'] > 0,
            'can_fail' => in_array($status, ['pending', 'in_transit'], true),
        ];
        $count++;
    }

    $outDays = [];
    foreach ($days as $day) {
        $day['drivers'] = array_values($day['drivers']);
        $outDays[] = $day;
    }

    return [
        'available' => true,
        'count' => $count,
        'days' => $outDays,
        'start' => $window['start'],
        'end' => $window['end'],
    ];
}

/**
 * The stop must still be on the close-out list: in the window, still open,
 * not skipped or removed, and not already carried.
 *
 * @return array<string, mixed>
 */
function bakery_stop_closeout_assert_open(PDO $db, int $assignmentId, ?string $today = null): array
{
    $list = bakery_stop_closeout_list($db, $today, $assignmentId);
    if (empty($list['available'])) {
        throw new RuntimeException(bakery_stop_closeout_text(
            'stop_closeout.missing',
            [],
            'That stop is no longer on the list.'
        ));
    }
    foreach ($list['days'] as $day) {
        foreach ($day['drivers'] as $driver) {
            foreach ($driver['stops'] as $stop) {
                if ((int)$stop['assignment_id'] === $assignmentId) {
                    return $stop;
                }
            }
        }
    }
    throw new RuntimeException(bakery_stop_closeout_text(
        'stop_closeout.missing',
        [],
        'That stop is no longer on the list.'
    ));
}

/**
 * @return array<string, mixed>
 */
function bakery_stop_closeout_load_stop(PDO $db, int $assignmentId): array
{
    $notes = function_exists('column_exists') && column_exists($db, 'daily_order_assignments', 'notes')
        ? 'doa.notes'
        : 'NULL AS notes';
    $stmt = $db->prepare(
        "SELECT doa.id AS assignment_id, doa.daily_order_id, doa.driver_id, doa.delivery_date,
                doa.route_order, doa.delivery_status, {$notes},
                do.customer_id, do.status AS order_status, c.name AS customer_name
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         JOIN customers c ON c.id = do.customer_id
         WHERE doa.id = ?
         LIMIT 1"
    );
    $stmt->execute([$assignmentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException(bakery_stop_closeout_text('stop_closeout.missing', [], 'That stop is no longer on the list.'));
    }
    return $row;
}

function bakery_stop_closeout_planned_pieces(PDO $db, int $dailyOrderId): int
{
    // Goods only, minus products counted apart at the door.
    $goodsSql = bakery_stop_closeout_pieces_sql($db, 'doi');
    $stmt = $db->prepare(
        "SELECT COALESCE(SUM(doi.quantity), 0)
         FROM daily_order_items doi
         WHERE doi.daily_order_id = ? AND doi.quantity > 0{$goodsSql}"
    );
    $stmt->execute([$dailyOrderId]);
    return (int)$stmt->fetchColumn();
}

/**
 * @return array<int, int>
 */
function bakery_stop_closeout_planned_separate(PDO $db, int $dailyOrderId): array
{
    if (!function_exists('bakery_counted_separately_products')) {
        return [];
    }
    $ids = array_keys(bakery_counted_separately_products($db));
    if ($ids === []) {
        return [];
    }
    $goodsSql = bakery_order_goods_only_sql($db, 'doi');
    $marks = implode(',', array_map('intval', $ids));
    $stmt = $db->prepare(
        "SELECT doi.product_id, COALESCE(SUM(doi.quantity), 0) AS qty
         FROM daily_order_items doi
         WHERE doi.daily_order_id = ? AND doi.product_id IN ({$marks}) AND doi.quantity > 0{$goodsSql}
         GROUP BY doi.product_id"
    );
    $stmt->execute([$dailyOrderId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['product_id']] = (int)$row['qty'];
    }
    return $out;
}

function bakery_stop_closeout_payment_collection(PDO $db, int $dailyOrderId): string
{
    $stmt = $db->prepare(
        'SELECT ' . bakery_payment_terms_pan_dulce_collection_sql($db) . '
         FROM daily_orders do
         JOIN customers c ON c.id = do.customer_id
         WHERE do.id = ?'
    );
    $stmt->execute([$dailyOrderId]);
    $pay = (string)($stmt->fetchColumn() ?: 'signature');
    return in_array($pay, ['cod', 'signature'], true) ? $pay : 'signature';
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function bakery_stop_closeout_deliver(PDO $db, int $assignmentId, array $input): array
{
    bakery_stop_closeout_assert_manager();
    bakery_stop_closeout_load_confirm_lib();
    $open = bakery_stop_closeout_assert_open($db, $assignmentId);
    $stop = bakery_stop_closeout_load_stop($db, $assignmentId);
    $orderId = (int)$stop['daily_order_id'];
    $pieces = bakery_stop_closeout_planned_pieces($db, $orderId);
    $separate = bakery_stop_closeout_planned_separate($db, $orderId);
    $options = [
        'refuse_if_delivered' => true,
        'separate_quantities' => $separate,
    ];
    if (function_exists('bakery_current_user')) {
        $actor = bakery_current_user();
        if (is_array($actor)) {
            $options['actor'] = $actor;
        }
    }
    $pay = bakery_stop_closeout_payment_collection($db, $orderId);
    $cashBlocked = !empty($open['cod_cash_blocked']);
    if ($pay === 'cod' && !$cashBlocked) {
        if (!array_key_exists('amount_collected', $input) || trim((string)$input['amount_collected']) === '') {
            throw new RuntimeException(bakery_stop_closeout_text(
                'stop_closeout.cod_required',
                [],
                'Enter the cash collected for this COD stop.'
            ));
        }
        $options['amount_collected'] = $input['amount_collected'];
    }
    $hasProof = bakery_delivery_has_proof_photo($db, $orderId);
    $skipReason = bakery_delivery_normalize_proof_skip_reason($input['proof_skip_reason'] ?? '');
    if (!$hasProof) {
        if ($skipReason === '' || !in_array($skipReason, bakery_delivery_proof_skip_reasons(), true)) {
            throw new RuntimeException(bakery_stop_closeout_text(
                'stop_closeout.proof_required',
                [],
                'This stop has no photo. Choose why the photo is missing.'
            ));
        }
        bakery_delivery_assert_proof_for_confirm($db, $orderId, true, $skipReason);
    } else {
        bakery_delivery_assert_proof_for_confirm($db, $orderId, false, '');
    }

    $confirmed = bakery_confirm_delivery($db, $orderId, $pieces, 0, $options);
    if (empty($confirmed['duplicate'])) {
        $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
        $actorName = is_array($user) ? (string)($user['display_name'] ?? 'Manager') : 'Manager';
        $customerLabel = (string)($stop['customer_name'] ?? 'customer');
        bakery_operational_log_delivery(
            $db,
            BAKERY_OP_DELIVERY_COMPLETED,
            $orderId,
            $actorName . ' closed delivery to ' . $customerLabel . ' as planned',
            [
                'delivered_pieces' => $confirmed['delivered_pieces'] ?? $pieces,
                'credits_taken_back' => 0,
                'amount_collected' => $confirmed['amount_collected'] ?? null,
                'manager_closeout' => true,
            ]
        );
        if (BAKERY_STOP_CLOSEOUT_NOTIFY_CUSTOMER) {
            bakery_customer_notify_delivery_completed($db, $orderId);
            bakery_customer_notify_invoice_available($db, $orderId);
        }
    }
    return $confirmed + [
        'assignment_id' => $assignmentId,
        'customer_name' => (string)$stop['customer_name'],
        'planned_pieces' => $pieces,
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function bakery_stop_closeout_fail(PDO $db, int $assignmentId, array $input): array
{
    bakery_stop_closeout_assert_manager();
    $open = bakery_stop_closeout_assert_open($db, $assignmentId);
    if (empty($open['can_fail'])) {
        throw new RuntimeException(bakery_stop_closeout_text(
            'stop_closeout.missing',
            [],
            'That stop is no longer on the list.'
        ));
    }
    $reason = strtolower(trim((string)($input['reason_code'] ?? '')));
    if ($reason === '' || !isset(bakery_delivery_recovery_reason_codes()[$reason])) {
        throw new RuntimeException(bakery_stop_closeout_text(
            'stop_closeout.reason_required',
            [],
            'Choose why this stop was not delivered.'
        ));
    }
    $note = trim((string)($input['manager_note'] ?? ''));
    if ($reason === 'other' && $note === '') {
        throw new RuntimeException(bakery_stop_closeout_text(
            'stop_closeout.other_note',
            [],
            'Other needs a short note.'
        ));
    }
    if ($note === '') {
        $note = 'Manager marked this stop not delivered.';
    }
    $case = bakery_delivery_recovery_report_failure($db, $assignmentId, [
        'reason_code' => $reason,
        'manager_note' => $note,
    ]);
    $stop = bakery_stop_closeout_load_stop($db, $assignmentId);
    return $case + [
        'assignment_id' => $assignmentId,
        'customer_name' => (string)$stop['customer_name'],
    ];
}

/** A carry target date as the manager reads it (weekday and date), or the raw value if it does not parse. */
function bakery_stop_closeout_date_label(string $date): string
{
    if ($date === '' || !function_exists('bakery_localized_date_label')) {
        return $date;
    }
    try {
        return bakery_localized_date_label(new DateTimeImmutable($date), false, true);
    } catch (Throwable $e) {
        return $date;
    }
}

/**
 * Place a pan dulce carry at once so an old request cannot expire overnight.
 *
 * @return array{outcome:string,carry_id:int,target_date:string,customer_name:string}
 */
function bakery_stop_closeout_carry(PDO $db, int $assignmentId, ?int $userId = null): array
{
    bakery_stop_closeout_assert_manager();
    bakery_stop_closeout_assert_open($db, $assignmentId);
    $stop = bakery_stop_closeout_load_stop($db, $assignmentId);
    $sourceDate = (string)$stop['delivery_date'];
    $carryStop = $stop + ['source_date' => $sourceDate];
    if (!bakery_pan_carry_real_miss_will_copy($db, $carryStop, true)) {
        throw new RuntimeException(bakery_stop_closeout_text(
            'stop_closeout.carry_pan_only',
            [],
            'Only a pan dulce stop can be carried to the next day.'
        ));
    }
    $today = date('Y-m-d');
    $targetDate = bakery_pan_carry_next_service_date($db, $today);
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        if (!bakery_pan_carry_manager_request($db, $assignmentId, $userId)) {
            throw new RuntimeException(bakery_stop_closeout_text(
                'stop_closeout.carry_failed',
                [],
                'That stop could not be carried.'
            ));
        }
        $customerId = (int)$stop['customer_id'];
        $request = bakery_pan_carry_find($db, $sourceDate, $customerId);
        $placeStop = [
            'source_date' => $sourceDate,
            'assignment_id' => $assignmentId,
            'daily_order_id' => (int)$stop['daily_order_id'],
            'customer_id' => $customerId,
            'driver_id' => (int)$stop['driver_id'],
            'route_order' => (int)$stop['route_order'],
            'carry_request_id' => (int)($request['id'] ?? 0),
        ];
        $placed = bakery_pan_carry_place($db, $placeStop, $targetDate);
        // Check the outcome before committing, so a carry the target day refused leaves no
        // request row behind (a saved non-request row would block every later carry).
        $outcome = (string)($placed['outcome'] ?? 'skipped');
        if (!in_array($outcome, ['carried', 'restored', 'deduped'], true)) {
            throw new RuntimeException(bakery_stop_closeout_text(
                'stop_closeout.carry_failed',
                [],
                'That stop could not be carried.'
            ));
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
    return [
        'outcome' => $outcome,
        'carry_id' => (int)($placed['carry_id'] ?? 0),
        'target_date' => $targetDate,
        'customer_name' => (string)$stop['customer_name'],
        'assignment_id' => $assignmentId,
    ];
}

function bakery_stop_closeout_undo_carry(PDO $db, int $carryId, ?int $userId = null): bool
{
    bakery_stop_closeout_assert_manager();
    return bakery_pan_carry_remove($db, $carryId, $userId);
}

/**
 * @param array<string, mixed> $post
 */
function bakery_stop_closeout_handle_post(PDO $db, array $post): string
{
    bakery_stop_closeout_assert_manager();
    $mutation = (string)($post['manager_mutation'] ?? '');
    $assignmentId = (int)($post['assignment_id'] ?? 0);
    $userId = (int)($_SESSION['user_id'] ?? 0) ?: null;
    $flash = [
        'assignment_id' => $assignmentId,
        'mutation' => $mutation,
        'carry_id' => 0,
        'can_undo' => false,
        'message' => '',
        'customer_name' => '',
    ];

    if ($mutation === 'stop_closeout_deliver') {
        $result = bakery_stop_closeout_deliver($db, $assignmentId, $post);
        $flash['customer_name'] = (string)($result['customer_name'] ?? '');
        $flash['message'] = bakery_stop_closeout_text(
            'stop_closeout.delivered_done',
            ['store' => $flash['customer_name'], 'pieces' => (int)($result['delivered_pieces'] ?? $result['planned_pieces'] ?? 0)],
            $flash['customer_name'] . ' marked delivered as planned.'
        );
    } elseif ($mutation === 'stop_closeout_fail') {
        $result = bakery_stop_closeout_fail($db, $assignmentId, $post);
        $flash['customer_name'] = (string)($result['customer_name'] ?? '');
        $flash['message'] = bakery_stop_closeout_text(
            'stop_closeout.failed_done',
            ['store' => $flash['customer_name']],
            $flash['customer_name'] . ' marked not delivered.'
        );
    } elseif ($mutation === 'stop_closeout_carry') {
        $result = bakery_stop_closeout_carry($db, $assignmentId, $userId);
        $flash['customer_name'] = (string)($result['customer_name'] ?? '');
        $flash['carry_id'] = (int)($result['carry_id'] ?? 0);
        $outcome = (string)($result['outcome'] ?? '');
        $flash['can_undo'] = $flash['carry_id'] > 0 && in_array($outcome, ['carried', 'restored'], true);
        if ($outcome === 'deduped') {
            $flash['message'] = bakery_stop_closeout_text(
                'stop_closeout.carry_already',
                ['store' => $flash['customer_name']],
                $flash['customer_name'] . ' already has a stop on the next service day.'
            );
        } else {
            $flash['message'] = bakery_stop_closeout_text(
                'stop_closeout.carried_done',
                ['store' => $flash['customer_name'], 'date' => bakery_stop_closeout_date_label((string)($result['target_date'] ?? ''))],
                $flash['customer_name'] . ' carried to ' . (string)($result['target_date'] ?? '') . '.'
            );
        }
    } elseif ($mutation === 'stop_closeout_undo_carry') {
        $carryId = (int)($post['carry_id'] ?? 0);
        if (!bakery_stop_closeout_undo_carry($db, $carryId, $userId)) {
            throw new RuntimeException(bakery_stop_closeout_text(
                'stop_closeout.undo_failed',
                [],
                'That carried stop could not be undone.'
            ));
        }
        $flash['message'] = bakery_stop_closeout_text(
            'stop_closeout.undo_done',
            [],
            'The carried stop was removed.'
        );
        $flash['can_undo'] = false;
        $flash['carry_id'] = 0;
    } else {
        throw new RuntimeException('Unknown close-out action');
    }

    $_SESSION['stop_closeout_flash'] = $flash;
    return '';
}

/**
 * @return array<string, mixed>|null
 */
function bakery_stop_closeout_take_flash(): ?array
{
    $flash = $_SESSION['stop_closeout_flash'] ?? null;
    unset($_SESSION['stop_closeout_flash']);
    return is_array($flash) ? $flash : null;
}

function bakery_stop_closeout_reason_chips(string $fieldName, int $assignmentId): string
{
    $html = '<div class="exception-desk__chips stop-closeout__chips" role="radiogroup">';
    foreach (bakery_delivery_recovery_reason_codes() as $code => $_label) {
        $id = 'sc-reason-' . $assignmentId . '-' . preg_replace('/[^a-z0-9_]+/', '-', $code);
        $html .= '<label class="exception-desk__chip" for="' . bakery_stop_closeout_h($id) . '">';
        $html .= '<input type="radio" id="' . bakery_stop_closeout_h($id) . '" name="' . bakery_stop_closeout_h($fieldName)
            . '" value="' . bakery_stop_closeout_h($code) . '" required>';
        $label = function_exists('bakery_exception_desk_reason_label')
            ? bakery_exception_desk_reason_label($code)
            : bakery_stop_closeout_text('exception_desk.reason_' . $code, [], (string)$_label);
        $html .= '<span>' . bakery_stop_closeout_h($label) . '</span></label>';
    }
    $html .= '</div>';
    return $html;
}

function bakery_stop_closeout_proof_chips(int $assignmentId): string
{
    $html = '<p class="stop-closeout__label">' . bakery_stop_closeout_h(bakery_stop_closeout_text(
        'stop_closeout.proof_why',
        [],
        'Why is there no photo?'
    )) . '</p>';
    $html .= '<div class="exception-desk__chips stop-closeout__chips" role="radiogroup">';
    foreach (bakery_delivery_proof_skip_reasons() as $code) {
        $id = 'sc-proof-' . $assignmentId . '-' . preg_replace('/[^a-z0-9_]+/', '-', $code);
        $label = bakery_stop_closeout_text('driver.no_photo_reason_' . $code, [], $code);
        $html .= '<label class="exception-desk__chip" for="' . bakery_stop_closeout_h($id) . '">';
        $html .= '<input type="radio" id="' . bakery_stop_closeout_h($id) . '" name="proof_skip_reason" value="'
            . bakery_stop_closeout_h($code) . '" required>';
        $html .= '<span>' . bakery_stop_closeout_h($label) . '</span></label>';
    }
    $html .= '</div>';
    return $html;
}

/** Full close-out forms printed per page load. The rest wait behind "Show more". */
const BAKERY_STOP_CLOSEOUT_FORM_PAGE = 15;

/**
 * Which day prints full forms: ?closeout_back=N (days before today), else
 * yesterday, else the newest day on the list. Other days print store names only.
 *
 * @param list<array<string, mixed>> $days
 */
function bakery_stop_closeout_open_day(array $days, string $today): string
{
    $dates = [];
    foreach ($days as $day) {
        $dates[] = (string)($day['date'] ?? '');
    }
    if ($dates === []) {
        return '';
    }
    $back = isset($_GET['closeout_back']) && is_scalar($_GET['closeout_back']) ? (int)$_GET['closeout_back'] : 0;
    if ($back < 1 || $back > bakery_stop_closeout_lookback_days()) {
        $back = 1;
    }
    $want = (new DateTimeImmutable($today))->modify('-' . $back . ' day')->format('Y-m-d');
    return in_array($want, $dates, true) ? $want : $dates[0];
}

function bakery_stop_closeout_form_limit(): int
{
    $page = (int)BAKERY_STOP_CLOSEOUT_FORM_PAGE;
    $limit = isset($_GET['closeout_limit']) && is_scalar($_GET['closeout_limit']) ? (int)$_GET['closeout_limit'] : 0;
    return max($page, min(500, $limit));
}

/** Days between $date and $today, for links that must not print a raw ISO date. */
function bakery_stop_closeout_days_back(string $date, string $today): int
{
    $a = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $b = DateTimeImmutable::createFromFormat('!Y-m-d', $today);
    if (!$a || !$b) {
        return 1;
    }
    return max(1, (int)$a->diff($b)->days);
}

function bakery_stop_closeout_day_href(string $viewDate, int $back, int $limit = 0): string
{
    $query = ['date' => $viewDate, 'view' => 'missed', 'closeout_back' => $back];
    if ($limit > 0) {
        $query['closeout_limit'] = $limit;
    }
    return (defined('BASE_URL') ? BASE_URL : '') . 'manager.php?' . http_build_query($query) . '#closeout-back-' . $back;
}

/**
 * @param array<string, mixed> $stop
 * @param int $back Days before today of the open day; 0 = default (yesterday).
 */
function bakery_stop_closeout_stop_html(array $stop, string $viewDate, int $back = 0): string
{
    $assignmentId = (int)$stop['assignment_id'];
    $store = (string)$stop['customer_name'];
    $pieces = (int)$stop['planned_pieces'];
    $dollars = number_format((float)$stop['planned_dollars'], 2);
    $csrf = function_exists('bakery_csrf_field') ? bakery_csrf_field() : '';
    $hidden = $csrf
        . '<input type="hidden" name="assignment_id" value="' . $assignmentId . '">'
        . '<input type="hidden" name="view" value="missed">'
        . '<input type="hidden" name="date" value="' . bakery_stop_closeout_h($viewDate) . '">'
        . ($back > 1 ? '<input type="hidden" name="closeout_back" value="' . $back . '">' : '');

    ob_start();
    ?>
    <article class="stop-closeout__stop" data-assignment="<?php echo $assignmentId; ?>">
        <h4 class="stop-closeout__store"><?php echo bakery_stop_closeout_h($store); ?></h4>
        <p class="stop-closeout__plan">
            <?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                'stop_closeout.planned_pieces',
                ['count' => $pieces],
                $pieces . ' pieces planned'
            )); ?>
            ·
            <?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                'stop_closeout.planned_dollars',
                ['amount' => $dollars],
                '$' . $dollars . ' planned'
            )); ?>
        </p>
        <form method="post" class="stop-closeout__form" data-sf-loading data-stop-closeout="1">
            <?php echo $hidden; ?>
            <input type="hidden" name="manager_mutation" value="stop_closeout_deliver">
            <?php if (!empty($stop['cod_cash_blocked'])): ?>
                <p class="stop-closeout__plan"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                    'driver.prepaid_square',
                    [],
                    'This stop is already prepaid in Square. Do not collect COD cash.'
                )); ?></p>
            <?php elseif (($stop['payment_collection'] ?? '') === 'cod'): ?>
                <label class="stop-closeout__label"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                    'stop_closeout.cash_collected',
                    [],
                    'Cash collected'
                )); ?>
                    <input type="number" name="amount_collected" inputmode="decimal" min="0" step="0.01" required
                        value="<?php echo bakery_stop_closeout_h(number_format((float)$stop['planned_dollars'], 2, '.', '')); ?>">
                </label>
            <?php endif; ?>
            <?php if (empty($stop['has_proof'])): ?>
                <?php echo bakery_stop_closeout_proof_chips($assignmentId); ?>
            <?php endif; ?>
            <button class="exception-desk__btn exception-desk__btn--primary" type="submit"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                'stop_closeout.delivered_as_planned',
                [],
                'Delivered as planned'
            )); ?></button>
        </form>
        <?php if (!empty($stop['can_fail'])): ?>
            <details class="stop-closeout__fail">
                <summary><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                    'stop_closeout.not_delivered',
                    [],
                    'Not delivered'
                )); ?></summary>
                <form method="post" class="stop-closeout__form" data-sf-loading data-stop-closeout="1">
                    <?php echo $hidden; ?>
                    <input type="hidden" name="manager_mutation" value="stop_closeout_fail">
                    <?php echo bakery_stop_closeout_reason_chips('reason_code', $assignmentId); ?>
                    <label class="stop-closeout__label"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                        'stop_closeout.note',
                        [],
                        'Note'
                    )); ?>
                        <textarea name="manager_note" rows="2" maxlength="2000" placeholder="<?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                            'stop_closeout.note_other',
                            [],
                            'Needed when the reason is Other'
                        )); ?>"></textarea>
                    </label>
                    <button class="exception-desk__btn" type="submit"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                        'stop_closeout.not_delivered',
                        [],
                        'Not delivered'
                    )); ?></button>
                </form>
            </details>
        <?php endif; ?>
        <?php if (!empty($stop['is_pan'])): ?>
            <form method="post" class="stop-closeout__form" data-sf-loading data-stop-closeout="1">
                <?php echo $hidden; ?>
                <input type="hidden" name="manager_mutation" value="stop_closeout_carry">
                <button class="exception-desk__btn" type="submit"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                    'pan_carry.carry_this',
                    [],
                    'Carry to the next day'
                )); ?></button>
            </form>
        <?php endif; ?>
    </article>
    <?php
    return (string)ob_get_clean();
}

function bakery_stop_closeout_section_html(?PDO $db, string $viewDate, ?string $today = null): string
{
    if (!$db instanceof PDO) {
        return '';
    }
    $flash = bakery_stop_closeout_take_flash();
    $list = bakery_stop_closeout_list($db, $today);
    $today = $today !== null && $today !== '' ? $today : date('Y-m-d');
    // Only one day prints full forms, and only the first page of them. A week
    // of missed stops was close to 1 MB of HTML on a phone.
    $openDay = bakery_stop_closeout_open_day(is_array($list['days'] ?? null) ? $list['days'] : [], $today);
    $formLimit = bakery_stop_closeout_form_limit();
    $csrf = function_exists('bakery_csrf_field') ? bakery_csrf_field() : '';

    ob_start();
    ?>
    <section class="stop-closeout" aria-label="<?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
        'pan_carry.unrecorded_title',
        [],
        'Stops nobody closed'
    )); ?>">
        <h2 class="stop-closeout__title"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
            'pan_carry.unrecorded_title',
            [],
            'Stops nobody closed'
        )); ?></h2>
        <?php if (is_array($flash) && (string)($flash['message'] ?? '') !== ''): ?>
            <article class="stop-closeout__result">
                <p><?php echo bakery_stop_closeout_h((string)$flash['message']); ?></p>
                <?php if (!empty($flash['can_undo']) && (int)($flash['carry_id'] ?? 0) > 0): ?>
                    <form method="post" class="stop-closeout__form" data-sf-loading data-stop-closeout="1">
                        <?php echo $csrf; ?>
                        <input type="hidden" name="manager_mutation" value="stop_closeout_undo_carry">
                        <input type="hidden" name="carry_id" value="<?php echo (int)$flash['carry_id']; ?>">
                        <input type="hidden" name="view" value="missed">
                        <input type="hidden" name="date" value="<?php echo bakery_stop_closeout_h($viewDate); ?>">
                        <button class="exception-desk__btn" type="submit"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                            'stop_closeout.undo',
                            [],
                            'Undo'
                        )); ?></button>
                    </form>
                <?php endif; ?>
            </article>
        <?php endif; ?>
        <?php if (empty($list['available'])): ?>
            <p class="stop-closeout__unavailable"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                'stop_closeout.unavailable',
                [],
                'The list of stops nobody closed is not available right now.'
            )); ?></p>
        <?php elseif ((int)$list['count'] > 0): ?>
            <p class="stop-closeout__count"><?php echo bakery_stop_closeout_h(
                (int)$list['count'] === 1
                    ? bakery_stop_closeout_text('stop_closeout.count_one', ['count' => 1, 'days' => bakery_stop_closeout_lookback_days()], '1 stop from the last ' . bakery_stop_closeout_lookback_days() . ' days was not closed')
                    : bakery_stop_closeout_text('stop_closeout.count_many', ['count' => (int)$list['count'], 'days' => bakery_stop_closeout_lookback_days()], (int)$list['count'] . ' stops from the last ' . bakery_stop_closeout_lookback_days() . ' days were not closed')
            ); ?></p>
            <?php foreach ($list['days'] as $day): ?>
                <?php
                $dayCount = 0;
                foreach ($day['drivers'] as $driverCount) {
                    $dayCount += count($driverCount['stops']);
                }
                $dayDate = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$day['date']) ?: new DateTimeImmutable((string)$day['date']);
                $dayLabel = function_exists('bakery_localized_date_label')
                    ? bakery_localized_date_label($dayDate, false, true)
                    : (string)$day['date'];
                $dayOpen = (string)$day['date'] === $openDay;
                $dayBack = bakery_stop_closeout_days_back((string)$day['date'], $today);
                $formsLeft = $dayOpen ? $formLimit : 0;
                ?>
                <details class="stop-closeout__day" id="closeout-back-<?php echo $dayBack; ?>"<?php echo $dayOpen ? ' open' : ''; ?>>
                    <summary><?php echo bakery_stop_closeout_h($dayLabel . ' · ' . $dayCount); ?></summary>
                    <?php foreach ($day['drivers'] as $driver): ?>
                        <?php if ($dayOpen && $formsLeft <= 0) { break; } ?>
                        <div class="stop-closeout__driver">
                            <p class="stop-closeout__driver-name"><?php echo bakery_stop_closeout_h(
                                (string)($driver['driver_name'] !== '' ? $driver['driver_name'] : bakery_stop_closeout_text(
                                    'exception_desk.unassigned_driver',
                                    [],
                                    'Unassigned driver'
                                ))
                            ); ?></p>
                            <?php if ($dayOpen): ?>
                                <?php foreach ($driver['stops'] as $stop): ?>
                                    <?php if ($formsLeft <= 0) { break; } ?>
                                    <?php echo bakery_stop_closeout_stop_html($stop, $viewDate, $dayBack); ?>
                                    <?php $formsLeft--; ?>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <ul class="manager-phone__list stop-closeout__brief">
                                    <?php foreach ($driver['stops'] as $stop): ?>
                                        <li><?php echo bakery_stop_closeout_h((string)$stop['customer_name']); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php if ($dayOpen && $dayCount > $formLimit): ?>
                        <a class="exception-desk__btn" href="<?php echo bakery_stop_closeout_h(bakery_stop_closeout_day_href($viewDate, $dayBack, $formLimit + (int)BAKERY_STOP_CLOSEOUT_FORM_PAGE)); ?>"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                            'planning_console.show_more',
                            ['count' => min((int)BAKERY_STOP_CLOSEOUT_FORM_PAGE, $dayCount - $formLimit)],
                            'Show ' . min((int)BAKERY_STOP_CLOSEOUT_FORM_PAGE, $dayCount - $formLimit) . ' more'
                        )); ?></a>
                    <?php elseif (!$dayOpen): ?>
                        <a class="exception-desk__btn" href="<?php echo bakery_stop_closeout_h(bakery_stop_closeout_day_href($viewDate, $dayBack)); ?>"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                            'stop_closeout.open_day',
                            [],
                            "Close this day's stops"
                        )); ?></a>
                    <?php endif; ?>
                </details>
            <?php endforeach; ?>
        <?php else: ?>
            <p class="stop-closeout__count"><?php echo bakery_stop_closeout_h(bakery_stop_closeout_text(
                'stop_closeout.none',
                [],
                'Every stop from the last few days is closed.'
            )); ?></p>
        <?php endif; ?>
    </section>
    <script>
    (function () {
      document.querySelectorAll('form[data-stop-closeout]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
          if (typeof navigator !== 'undefined' && navigator.onLine === false) {
            event.preventDefault();
            event.stopImmediatePropagation();
            alert(<?php echo json_encode(bakery_stop_closeout_text(
                'stop_closeout.online_only',
                [],
                'Connect to the internet to close this stop.'
            )); ?>);
          }
        });
      });
    }());
    </script>
    <?php
    return (string)ob_get_clean();
}
