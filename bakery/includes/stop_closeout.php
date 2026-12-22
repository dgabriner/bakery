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
 * A late close still uses bakery_confirm_delivery, so the customer notice
 * that follows a normal confirm still fires. Quieting an older close is an
 * owner decision and would need a flag in complete_delivery.php.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/order_goods.php';
require_once __DIR__ . '/pan_carry.php';
require_once __DIR__ . '/delivery_recovery.php';
require_once __DIR__ . '/delivery_proof.php';
require_once __DIR__ . '/payment_terms.php';
require_once __DIR__ . '/customer_portal.php';
require_once __DIR__ . '/customer_notifications.php';
require_once __DIR__ . '/operational_timeline.php';

/** Yesterday plus the days before it. Owner may change this; default is 7. */
const BAKERY_STOP_CLOSEOUT_LOOKBACK_DAYS = 7;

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
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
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
    if (PHP_SAPI === 'cli') {
        $role = strtolower((string)($_SESSION['user_role_slug'] ?? ''));
        if ($role !== '' && !in_array($role, ['administrator', 'manager'], true)) {
            throw new RuntimeException('Forbidden', 403);
        }
        return;
    }
    bakery_require_role(['administrator', 'manager']);
}

/**
 * Load bakery_confirm_delivery. CLI can require the delivery page; a browser
 * request cannot, because that page runs its JSON dispatcher on include.
 */
function bakery_stop_closeout_load_confirm_lib(): void
{
    if (function_exists('bakery_confirm_delivery')) {
        return;
    }
    $path = dirname(__DIR__) . '/complete_delivery.php';
    if (PHP_SAPI === 'cli') {
        require_once $path;
        return;
    }
    $src = (string)file_get_contents($path);
    $marker = "\nif (PHP_SAPI !== 'cli') {\ntry {\n    \$db = check_mysql_connection();";
    $cut = strpos($src, $marker);
    if ($cut === false) {
        throw new RuntimeException('Delivery confirm is unavailable');
    }
    // eval() would make complete_delivery.php's __DIR__ point at this folder.
    // Write the library half to a temp file beside a real path so requires resolve.
    $lib = substr($src, 0, $cut);
    $browserBlock = "\nif (PHP_SAPI !== 'cli') {\n    \$browserMethod = strtoupper((string)(\$_SERVER['REQUEST_METHOD'] ?? 'GET'));";
    $browserAt = strpos($lib, $browserBlock);
    if ($browserAt !== false) {
        $browserEnd = strpos($lib, "\n}\n", $browserAt);
        if ($browserEnd !== false) {
            $lib = substr($lib, 0, $browserAt) . substr($lib, $browserEnd + 2);
        }
    }
    $dir = var_export(dirname($path), true);
    $lib = str_replace(['__DIR__', '__FILE__'], [$dir, var_export($path, true)], $lib);
    $tmp = sys_get_temp_dir() . '/bakery_complete_delivery_lib.php';
    if (!is_file($tmp) || md5_file($tmp) !== md5($lib)) {
        if (file_put_contents($tmp, $lib) === false) {
            throw new RuntimeException('Delivery confirm is unavailable');
        }
    }
    require_once $tmp;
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
function bakery_stop_closeout_list(PDO $db, ?string $today = null): array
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
            GROUP BY doa.id, doa.delivery_date, doa.driver_id, doa.route_order, doa.delivery_status,
                     " . ($hasNotes ? 'doa.notes,' : '') . "
                     do.id, do.customer_id, do.status, c.id, c.name, d.id, d.name
            ORDER BY doa.delivery_date DESC, d.name, doa.route_order, doa.id";

    try {
        $stmt = $db->prepare($sql);
        $stmt->execute([$window['start'], $window['end']]);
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
        $days[$date]['drivers'][$driverId]['stops'][] = [
            'assignment_id' => (int)$row['assignment_id'],
            'daily_order_id' => (int)$row['daily_order_id'],
            'customer_id' => (int)$row['customer_id'],
            'customer_name' => (string)$row['customer_name'],
            'driver_id' => $driverId,
            'driver_name' => (string)($row['driver_name'] ?? ''),
            'delivery_date' => $date,
            'route_order' => (int)$row['route_order'],
            'planned_pieces' => (int)$row['planned_pieces'],
            'planned_dollars' => round((float)$row['planned_dollars'], 2),
            'pan_qty' => (int)$row['pan_qty'],
            'payment_collection' => $pay,
            'has_proof' => !empty($row['has_proof']),
            'is_pan' => (int)$row['pan_qty'] > 0,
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
    $piecesSql = bakery_stop_closeout_pieces_sql($db, 'doi');
    $stmt = $db->prepare(
        "SELECT COALESCE(SUM(doi.quantity), 0)
         FROM daily_order_items doi
         WHERE doi.daily_order_id = ? AND doi.quantity > 0{$piecesSql}"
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
    if ($pay === 'cod') {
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
        bakery_customer_notify_delivery_completed($db, $orderId);
        bakery_customer_notify_invoice_available($db, $orderId);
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
        $note = bakery_stop_closeout_text('stop_closeout.not_delivered', [], 'Not delivered');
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

/**
 * Place a pan dulce carry at once so an old request cannot expire overnight.
 *
 * @return array{outcome:string,carry_id:int,target_date:string,customer_name:string}
 */
function bakery_stop_closeout_carry(PDO $db, int $assignmentId, ?int $userId = null): array
{
    bakery_stop_closeout_assert_manager();
    $stop = bakery_stop_closeout_load_stop($db, $assignmentId);
    $pan = bakery_pan_carry_pan_counts($db, (int)$stop['daily_order_id']);
    if ((int)$pan['pan_qty'] <= 0) {
        throw new RuntimeException(bakery_stop_closeout_text(
            'stop_closeout.carry_pan_only',
            [],
            'Only a pan dulce stop can be carried to the next day.'
        ));
    }
    if (!bakery_pan_carry_manager_request($db, $assignmentId, $userId)) {
        throw new RuntimeException(bakery_stop_closeout_text(
            'stop_closeout.carry_failed',
            [],
            'That stop could not be carried.'
        ));
    }
    $sourceDate = (string)$stop['delivery_date'];
    $customerId = (int)$stop['customer_id'];
    $request = bakery_pan_carry_find($db, $sourceDate, $customerId);
    $targetDate = bakery_pan_carry_next_service_date($db, $sourceDate);
    $today = date('Y-m-d');
    if ($targetDate < $today) {
        $targetDate = bakery_survey_current_sell_date_from_db($db, $today);
        if ($targetDate < $today) {
            $targetDate = bakery_pan_carry_next_service_date($db, $today);
        }
    }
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
    return [
        'outcome' => (string)($placed['outcome'] ?? 'skipped'),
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
        $flash['can_undo'] = $flash['carry_id'] > 0 && in_array((string)($result['outcome'] ?? ''), ['carried', 'restored'], true);
        $flash['message'] = bakery_stop_closeout_text(
            'stop_closeout.carried_done',
            ['store' => $flash['customer_name'], 'date' => (string)($result['target_date'] ?? '')],
            $flash['customer_name'] . ' carried to ' . (string)($result['target_date'] ?? '') . '.'
        );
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
    return (string)$flash['message'];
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

/**
 * @param array<string, mixed> $stop
 */
function bakery_stop_closeout_stop_html(array $stop, string $viewDate): string
{
    $assignmentId = (int)$stop['assignment_id'];
    $store = (string)$stop['customer_name'];
    $pieces = (int)$stop['planned_pieces'];
    $dollars = number_format((float)$stop['planned_dollars'], 2);
    $csrf = function_exists('bakery_csrf_field') ? bakery_csrf_field() : '';
    $hidden = $csrf
        . '<input type="hidden" name="assignment_id" value="' . $assignmentId . '">'
        . '<input type="hidden" name="view" value="missed">'
        . '<input type="hidden" name="date" value="' . bakery_stop_closeout_h($viewDate) . '">';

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
            <?php if (($stop['payment_collection'] ?? '') === 'cod'): ?>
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

function bakery_stop_closeout_section_html(?PDO $db, string $viewDate): string
{
    if (!$db instanceof PDO) {
        return '';
    }
    $flash = bakery_stop_closeout_take_flash();
    $list = bakery_stop_closeout_list($db);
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
                    ? bakery_stop_closeout_text('pan_carry.unrecorded_one', ['count' => 1], '1 stop was not closed. It was not copied onto today.')
                    : bakery_stop_closeout_text('pan_carry.unrecorded_many', ['count' => (int)$list['count']], (int)$list['count'] . ' stops were not closed. They were not copied onto today.')
            ); ?></p>
            <?php foreach ($list['days'] as $day): ?>
                <div class="stop-closeout__day">
                    <h3><?php echo bakery_stop_closeout_h((string)$day['date']); ?></h3>
                    <?php foreach ($day['drivers'] as $driver): ?>
                        <div class="stop-closeout__driver">
                            <p class="stop-closeout__driver-name"><?php echo bakery_stop_closeout_h(
                                (string)($driver['driver_name'] !== '' ? $driver['driver_name'] : bakery_stop_closeout_text(
                                    'exception_desk.unassigned_driver',
                                    [],
                                    'Unassigned driver'
                                ))
                            ); ?></p>
                            <?php foreach ($driver['stops'] as $stop): ?>
                                <?php echo bakery_stop_closeout_stop_html($stop, $viewDate); ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
    <script>
    (function () {
      document.querySelectorAll('form[data-stop-closeout]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
          if (typeof navigator !== 'undefined' && navigator.onLine === false) {
            event.preventDefault();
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
