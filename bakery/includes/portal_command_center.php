<?php
/**
 * Customer portal command center — read/write helpers scoped to session customer.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/customer_record.php';
require_once __DIR__ . '/billing.php';
require_once __DIR__ . '/customer_order_mutations.php';
require_once __DIR__ . '/customer_delivery.php';

/** Noon the day before delivery, America/Los_Angeles. */
if (!defined('BAKERY_PORTAL_CUTOFF_HOUR')) {
    define('BAKERY_PORTAL_CUTOFF_HOUR', 12);
}

/**
 * Hour (0–23) when customer changes close on the day before delivery.
 * A settings helper may override the constant when one already exists.
 */
function bakery_portal_cutoff_hour(): int {
    $hour = (int)BAKERY_PORTAL_CUTOFF_HOUR;
    if (function_exists('bakery_setting')) {
        $raw = bakery_setting('portal_cutoff_hour', $hour);
        if (is_numeric($raw)) {
            $hour = (int)$raw;
        }
    }
    if ($hour < 0 || $hour > 23) {
        $hour = 12;
    }
    return $hour;
}

function bakery_portal_timezone(): DateTimeZone {
    return new DateTimeZone('America/Los_Angeles');
}

/**
 * Instant when customer changes close for a delivery date.
 */
function bakery_portal_order_cutoff(string $deliveryDate): DateTimeImmutable {
    $tz = bakery_portal_timezone();
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $deliveryDate, $tz);
    if (!$day || $day->format('Y-m-d') !== $deliveryDate) {
        throw new InvalidArgumentException('Invalid delivery date');
    }
    return $day->modify('-1 day')->setTime(bakery_portal_cutoff_hour(), 0, 0);
}

/**
 * True while a customer may still change this delivery.
 * Open at 11:59 the day before; closed at 12:00 that day and on the delivery day.
 */
function bakery_portal_order_is_open(string $deliveryDate, ?DateTimeImmutable $now = null): bool {
    $tz = bakery_portal_timezone();
    $now = $now ? $now->setTimezone($tz) : new DateTimeImmutable('now', $tz);
    return $now < bakery_portal_order_cutoff($deliveryDate);
}

/**
 * Customer-facing date label in the current portal language.
 */
function bakery_portal_date_label(string $date, string $pattern = 'long'): string {
    $spanish = function_exists('bakery_locale') && bakery_locale() === 'es';
    if (class_exists('IntlDateFormatter')) {
        $fmt = new IntlDateFormatter(
            $spanish ? 'es_MX' : 'en_US',
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            'America/Los_Angeles',
            null,
            $pattern === 'short'
                ? ($spanish ? 'EEE d MMM' : 'EEE MMM d')
                : ($spanish ? "EEEE, d 'de' MMMM" : 'EEEE, MMMM d')
        );
        $formatted = $fmt ? $fmt->format(new DateTimeImmutable($date . ' 12:00:00', new DateTimeZone('America/Los_Angeles'))) : false;
        if (is_string($formatted) && $formatted !== '') {
            return $formatted;
        }
    }
    $ts = strtotime($date);
    if ($spanish) {
        $days = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];
        $daysShort = [1 => 'lun', 2 => 'mar', 3 => 'mié', 4 => 'jue', 5 => 'vie', 6 => 'sáb', 7 => 'dom'];
        $months = [1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril', 5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto', 9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'];
        $monthsShort = [1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic'];
        $n = (int)date('N', $ts);
        $m = (int)date('n', $ts);
        $j = (int)date('j', $ts);
        if ($pattern === 'short') {
            return ($daysShort[$n] ?? '') . ' ' . $j . ' ' . ($monthsShort[$m] ?? '');
        }
        return ($days[$n] ?? '') . ', ' . $j . ' de ' . ($months[$m] ?? '');
    }
    return $pattern === 'short' ? date('D M j', $ts) : date('l, F j', $ts);
}

/**
 * Translate a portal string, with a plain fallback until the language files catch up.
 */
function bakery_portal_text(string $key, array $params, string $english, string $spanish): string {
    $text = bakery_t($key, $params);
    if ($text !== $key) {
        return $text;
    }
    $fallback = (function_exists('bakery_locale') && bakery_locale() === 'es') ? $spanish : $english;
    foreach ($params as $name => $value) {
        $token = ltrim((string)$name, ':');
        if ($token === '') {
            continue;
        }
        $fallback = str_replace(':' . $token, (string)$value, $fallback);
    }
    return $fallback;
}

/** Managers and administrators may still edit after the customer cut-off. */
function bakery_portal_staff_can_override_cutoff(): bool {
    if (!function_exists('bakery_current_user') || !function_exists('bakery_user_has_role')) {
        return false;
    }
    $user = bakery_current_user();
    if (!$user) {
        return false;
    }
    return bakery_user_has_role(['administrator', 'manager']);
}

/**
 * Customer-facing cut-off label, for example "Changes close Tue 12:00".
 */
function bakery_portal_cutoff_label(string $deliveryDate): string {
    $cutoff = bakery_portal_order_cutoff($deliveryDate);
    $when = $cutoff->format('D H:i');
    $spanish = function_exists('bakery_locale') && bakery_locale() === 'es';
    if ($spanish) {
        $days = [1 => 'lun', 2 => 'mar', 3 => 'mié', 4 => 'jue', 5 => 'vie', 6 => 'sáb', 7 => 'dom'];
        $when = ($days[(int)$cutoff->format('N')] ?? $cutoff->format('D')) . ' ' . $cutoff->format('H:i');
    }
    $label = bakery_t('portal.cutoff_label', ['when' => $when]);
    if ($label === 'portal.cutoff_label') {
        return ($spanish ? 'Los cambios cierran el ' : 'Changes close ') . $when;
    }
    return $label;
}

/**
 * Refuse a customer write after the cut-off. Staff sessions skip this check.
 */
function bakery_portal_assert_customer_write_open(string $deliveryDate): void {
    if (bakery_portal_staff_can_override_cutoff()) {
        return;
    }
    if (!bakery_portal_order_is_open($deliveryDate)) {
        throw new RuntimeException(bakery_t('portal.error_cutoff', [
            'when' => bakery_portal_cutoff_label($deliveryDate),
        ]));
    }
}

/**
 * Catalog add: existing quantity plus the amount the store asked to add.
 */
function bakery_portal_catalog_next_quantity(int $existing, int $add): int {
    return max(0, $existing) + max(0, $add);
}

/**
 * Load a daily order only if it belongs to the authenticated customer.
 *
 * @return array|null
 */
function bakery_portal_cmd_load_owned_daily_order(PDO $db, $customerId, $dailyOrderId) {
    $stmt = $db->prepare(
        'SELECT do.id, do.customer_id, do.order_date, do.status, do.total_amount,
                do.delivery_confirmed_at, do.delivery_order_total
         FROM daily_orders do
         WHERE do.id = ? AND do.customer_id = ?
         LIMIT 1'
    );
    $stmt->execute([(int)$dailyOrderId, (int)$customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Verify a delivery date belongs to this customer (by order id or date lookup).
 */
function bakery_portal_cmd_assert_delivery_date(PDO $db, $customerId, $date) {
    $dateObject = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObject || $dateObject->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid delivery date');
    }

    $dayOfWeek = bakery_standing_day_from_date($date);
    $standingRoutes = bakery_customer_record_standing_routes($db, $customerId);
    $standingByDay = bakery_customer_record_standing_schedule($db, $customerId);
    $weekStart = bakery_week_start_monday($date);
    $paused = bakery_customer_week_is_paused($db, $customerId, $weekStart)
        || bakery_customer_delivery_in_pause_range($db, $customerId, $date);
    $customerSkipped = bakery_customer_delivery_is_skipped($db, $customerId, $date);

    $context = bakery_customer_record_date_context(
        $db,
        $customerId,
        $date,
        $dayOfWeek,
        $standingRoutes
    );
    $context['paused'] = $paused || $customerSkipped;
    $context['week_paused'] = bakery_customer_week_is_paused($db, $customerId, $weekStart);
    $context['range_paused'] = bakery_customer_delivery_in_pause_range($db, $customerId, $date);
    $context['customer_skipped'] = $customerSkipped;
    $context['week_start'] = $weekStart;
    $context['day_of_week'] = $dayOfWeek;

    $hasStanding = ($standingByDay[$dayOfWeek]['total_units'] ?? 0) > 0;
    $hasDaily = !empty($context['daily_order_id']);

    if (!$hasStanding && !$hasDaily) {
        throw new RuntimeException('No delivery scheduled for this date');
    }

    return $context;
}

/**
 * Customer-facing status explanation (honest, non-operational).
 */
function bakery_portal_cmd_delivery_status_message($statusKey) {
    $map = [
        'confirmed' => 'delivery.msg_confirmed',
        'preparing' => 'delivery.msg_preparing',
        'out_for_delivery' => 'delivery.msg_out',
        'delivered' => 'delivery.msg_delivered',
        'skipped' => 'delivery.msg_skipped',
        'paused' => 'delivery.msg_paused',
        'failed' => 'delivery.msg_failed',
        'modified' => 'delivery.msg_modified',
        'upcoming' => 'delivery.msg_upcoming',
    ];
    $key = $map[$statusKey] ?? 'delivery.msg_upcoming';
    return bakery_t($key);
}

/**
 * Whether the customer may change quantities for this dated delivery.
 */
function bakery_portal_cmd_delivery_can_edit($date, array $context) {
    if ($date < date('Y-m-d')) {
        return false;
    }
    if (!bakery_portal_staff_can_override_cutoff() && !bakery_portal_order_is_open((string)$date)) {
        return false;
    }
    if (!empty($context['paused']) || !empty($context['customer_skipped'])
        || !empty($context['range_paused']) || !empty($context['week_paused'])) {
        return false;
    }

    $assignment = $context['dated_route']['assignment_status'] ?? null;
    $orderStatus = (string)($context['status'] ?? '');

    if (in_array($assignment, ['delivered', 'cancelled', 'failed'], true)) {
        return false;
    }
    if (in_array($orderStatus, ['in_production', 'ready', 'out_for_delivery', 'delivered', 'invoiced'], true)) {
        return false;
    }
    if (!empty($context['delivery_confirmed_at'])) {
        return false;
    }

    return true;
}

/**
 * Translated status for one portal delivery card.
 *
 * @return array{key:string,label:string,message:string,tone:string}
 */
function bakery_portal_cmd_card_status(PDO $db, $customerId, $date, array $context) {
    $order = [
        'customer_id' => (int)$customerId,
        'order_date' => (string)$date,
        'status' => $context['status'] ?? '',
        'delivery_confirmed_at' => $context['delivery_confirmed_at'] ?? null,
        'customer_skipped' => !empty($context['customer_skipped']),
        'paused' => !empty($context['paused']),
        'range_paused' => !empty($context['range_paused']),
        'week_paused' => !empty($context['week_paused']),
        'state' => $context['state'] ?? '',
    ];
    $assignment = [
        'delivery_status' => $context['dated_route']['assignment_status'] ?? null,
    ];
    return bakery_customer_delivery_public_status($db, $order, $assignment);
}

/**
 * Human label for standing vs daily comparison state.
 */
function bakery_portal_cmd_schedule_note(array $context) {
    if (!empty($context['customer_skipped'])) {
        return bakery_portal_text('portal.delivery_skipped_notice', [], 'You skipped this delivery. Your regular order is unchanged.', 'Omitió esta entrega. Su pedido regular no cambia.');
    }
    if (!empty($context['paused']) || !empty($context['range_paused']) || !empty($context['week_paused'])) {
        return bakery_portal_text('portal.delivery_paused_notice', [], 'Deliveries are paused for this date.', 'Las entregas están pausadas para esta fecha.');
    }
    $state = (string)($context['state'] ?? '');
    $map = [
        'matches' => ['portal.schedule_matches', 'Matches your regular order', 'Coincide con su pedido regular'],
        'changed' => ['portal.schedule_changed', 'Modified from your regular order', 'Modificado respecto a su pedido regular'],
        'missing_daily' => ['portal.schedule_missing_daily', 'Based on your regular order', 'Basado en su pedido regular'],
        'one_off' => ['portal.schedule_one_off', 'Custom delivery (not from regular schedule)', 'Entrega especial (no viene del pedido regular)'],
        'empty_daily' => ['portal.schedule_empty_daily', 'Delivery scheduled with no items yet', 'Entrega programada sin productos todavía'],
        'paused' => ['portal.schedule_paused', 'Delivery paused this week', 'Entrega pausada esta semana'],
    ];
    if (isset($map[$state])) {
        return bakery_portal_text($map[$state][0], [], $map[$state][1], $map[$state][2]);
    }
    return bakery_customer_record_state_label($state);
}

/**
 * Lines to display for a delivery card (daily when committed, else standing forecast).
 *
 * @return array<int, array{product_id:int,product_name:string,quantity:int,delivered_quantity:int|null}>
 */
function bakery_portal_cmd_delivery_display_lines(array $context) {
    $lines = [];
    if (!empty($context['daily_lines'])) {
        foreach ($context['daily_lines'] as $line) {
            if ((int)($line['daily_qty'] ?? 0) <= 0) {
                continue;
            }
            $lines[] = [
                'product_id' => (int)$line['product_id'],
                'product_name' => $line['product_name'],
                'quantity' => (int)$line['daily_qty'],
                'delivered_quantity' => $line['delivered_quantity'] !== null
                    ? (int)$line['delivered_quantity']
                    : null,
            ];
        }
        return $lines;
    }

    foreach ($context['standing_lines'] ?? [] as $line) {
        if ((int)($line['standing_qty'] ?? 0) <= 0) {
            continue;
        }
        $lines[] = [
            'product_id' => (int)$line['product_id'],
            'product_name' => $line['product_name'],
            'quantity' => (int)$line['standing_qty'],
            'delivered_quantity' => null,
        ];
    }
    return $lines;
}

/**
 * Total units for display on cards.
 */
function bakery_portal_cmd_delivery_total_units(array $context) {
    $lines = bakery_portal_cmd_delivery_display_lines($context);
    $total = 0;
    foreach ($lines as $line) {
        $total += (int)$line['quantity'];
    }
    return $total;
}

/**
 * Build one delivery card payload for home/calendar views.
 *
 * @return array
 */
function bakery_portal_cmd_build_delivery_card(PDO $db, $customerId, $date, array $context) {
    $dateObject = DateTime::createFromFormat('!Y-m-d', $date);
    $status = bakery_portal_cmd_card_status($db, $customerId, $date, $context);
    $blocked = in_array($status['key'], ['skipped', 'paused'], true);
    $lines = $blocked ? [] : bakery_portal_cmd_delivery_display_lines($context);
    $totalUnits = 0;
    foreach ($lines as $line) {
        $totalUnits += (int)$line['quantity'];
    }
    $canEdit = bakery_portal_cmd_delivery_can_edit($date, $context);
    $isOpen = bakery_portal_order_is_open((string)$date);
    $cutoff = bakery_portal_order_cutoff((string)$date);
    $delivered = in_array($status['key'], ['delivered'], true)
        || in_array((string)($context['status'] ?? ''), ['delivered', 'invoiced'], true)
        || !empty($context['delivery_confirmed_at']);
    $canSkip = $canEdit && !$blocked;
    $canRestore = !empty($context['customer_skipped']) && !$delivered
        && (bakery_portal_staff_can_override_cutoff() || $isOpen);
    $canRequest = !$canEdit && !$delivered && $date >= date('Y-m-d');

    $progress = null;
    if ($status['key'] === 'out_for_delivery' && !empty($context['daily_order_id'])) {
        try {
            $orderRow = bakery_customer_delivery_assert_ownership(
                $db,
                (int)$customerId,
                (int)$context['daily_order_id']
            );
            $driverId = (int)($orderRow['assignment_driver_id'] ?? 0);
            $routeOrder = (int)($orderRow['route_order'] ?? 0);
            $deliveryDate = (string)($orderRow['assignment_delivery_date'] ?? $date);
            if ($driverId > 0 && $routeOrder > 0) {
                $ahead = bakery_customer_delivery_stops_ahead($db, $driverId, $deliveryDate, $routeOrder);
                if ($ahead !== null && $ahead > 0) {
                    $progress = bakery_t('delivery.stops_ahead', ['count' => $ahead]);
                } elseif ($ahead === 0) {
                    $progress = bakery_t('delivery.next_stop');
                }
            }
        } catch (Throwable $e) {
            // Progress is optional — omit when route data is incomplete.
        }
    }

    return [
        'date' => $date,
        'date_label' => bakery_portal_date_label((string)$date, 'long'),
        'date_short' => bakery_portal_date_label((string)$date, 'short'),
        'day_of_week' => (int)($context['day_of_week'] ?? bakery_standing_day_from_date($date)),
        'daily_order_id' => $context['daily_order_id'] ?? null,
        'status' => $status,
        'status_message' => bakery_portal_cmd_delivery_status_message($status['key']),
        'progress' => $progress,
        'schedule_state' => $context['state'] ?? null,
        'schedule_note' => bakery_portal_cmd_schedule_note($context),
        'lines' => $lines,
        'total_units' => $totalUnits,
        'can_edit' => $canEdit,
        'cutoff_at' => $cutoff->format(DateTimeInterface::ATOM),
        'cutoff_label' => bakery_portal_cutoff_label((string)$date),
        'is_open' => $isOpen,
        'can_skip' => $canSkip,
        'can_restore' => $canRestore,
        'can_request_change' => $canRequest,
        'paused' => !empty($context['paused']) || !empty($context['customer_skipped'])
            || !empty($context['range_paused']) || !empty($context['week_paused']),
        'customer_skipped' => !empty($context['customer_skipped']),
        'delivery_confirmed_at' => $context['delivery_confirmed_at'] ?? null,
        'invoice_number' => !empty($context['daily_order_id'])
            ? bakery_billing_invoice_number((int)$context['daily_order_id'], $date)
            : null,
        'has_proof' => array_key_exists('has_proof', $context)
            ? !empty($context['has_proof'])
            : (!empty($context['daily_order_id'])
                ? bakery_portal_cmd_delivery_has_proof(
                    $db,
                    (int)$context['daily_order_id'],
                    (int)$customerId,
                    $date
                )
                : false),
    ];
}

/**
 * Upcoming delivery dates for one customer.
 *
 * @return array<int, array>
 */
function bakery_portal_cmd_prefetch_dated_routes(PDO $db, array $orderIds, $startDate, $endDate) {
    $orderIds = array_values(array_filter(array_map('intval', $orderIds)));
    if ($orderIds === []) {
        return [];
    }

    $assignmentHasNotes = column_exists($db, 'daily_order_assignments', 'notes');
    $assignmentNotesSelect = $assignmentHasNotes ? 'doa.notes,' : 'NULL AS notes,';
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));

    $stmt = $db->prepare("
        SELECT doa.daily_order_id, doa.delivery_date, doa.driver_id, doa.route_order,
               doa.delivery_status, doa.scheduled_delivery_time, doa.actual_delivery_time,
               {$assignmentNotesSelect}
               d.name AS driver_name
        FROM daily_order_assignments doa
        LEFT JOIN drivers d ON d.id = doa.driver_id
        WHERE doa.daily_order_id IN ({$placeholders})
          AND doa.delivery_date BETWEEN ? AND ?
        ORDER BY doa.daily_order_id, doa.route_order, doa.id
    ");
    $stmt->execute(array_merge($orderIds, [(string)$startDate, (string)$endDate]));

    $routes = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (int)$row['daily_order_id'] . '|' . (string)$row['delivery_date'];
        if (isset($routes[$key])) {
            continue;
        }
        $routes[$key] = [
            'driver_id' => $row['driver_id'] !== null ? (int)$row['driver_id'] : null,
            'driver_name' => $row['driver_name'] ?: null,
            'route_order' => $row['route_order'] !== null ? (int)$row['route_order'] : null,
            'assignment_status' => $row['delivery_status'] ?? null,
            'scheduled_delivery_time' => $row['scheduled_delivery_time'] ?? null,
            'actual_delivery_time' => $row['actual_delivery_time'] ?? null,
            'notes' => $row['notes'] ?? null,
        ];
    }
    return $routes;
}

/**
 * Skip dates for one customer in a range, keyed by Y-m-d.
 *
 * @return array<string, true>
 */
function bakery_portal_cmd_customer_skip_dates(PDO $db, $customerId, $startDate, $endDate) {
    $dates = [];
    if (!table_exists($db, 'customer_delivery_skips')) {
        return $dates;
    }
    $stmt = $db->prepare(
        'SELECT skip_date FROM customer_delivery_skips
         WHERE customer_id = ? AND skip_date BETWEEN ? AND ?'
    );
    $stmt->execute([(int)$customerId, (string)$startDate, (string)$endDate]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $date) {
        $dates[(string)$date] = true;
    }
    return $dates;
}

/**
 * Dates inside a vacation pause for one customer, keyed by Y-m-d.
 *
 * @return array<string, true>
 */
function bakery_portal_cmd_customer_range_pause_dates(PDO $db, $customerId, $startDate, $endDate) {
    $dates = [];
    if (!table_exists($db, 'customer_delivery_pauses')) {
        return $dates;
    }
    $stmt = $db->prepare(
        'SELECT pause_start, pause_end FROM customer_delivery_pauses
         WHERE customer_id = ? AND pause_end >= ? AND pause_start <= ?'
    );
    $stmt->execute([(int)$customerId, (string)$startDate, (string)$endDate]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cursor = max((string)$startDate, (string)$row['pause_start']);
        $last = min((string)$endDate, (string)$row['pause_end']);
        while ($cursor <= $last) {
            $dates[$cursor] = true;
            $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
        }
    }
    return $dates;
}

function &bakery_portal_cmd_delivery_cache() {
    static $cache = ['schedule' => [], 'home' => []];
    return $cache;
}

function bakery_portal_cmd_cache_forget() {
    $cache = &bakery_portal_cmd_delivery_cache();
    $cache = ['schedule' => [], 'home' => []];
}

function bakery_portal_cmd_schedule_deliveries(PDO $db, $customerId, $daysAhead = 28, $limit = 12) {
    $cacheStore = &bakery_portal_cmd_delivery_cache();
    $cache = &$cacheStore['schedule'];
    $cacheKey = (int)$customerId . ':' . (int)$daysAhead . ':' . (int)$limit;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $customerId = (int)$customerId;
    $standingByDay = bakery_customer_record_standing_schedule($db, $customerId);
    $standingRoutes = bakery_customer_record_standing_routes($db, $customerId);
    $pausedWeeks = bakery_customer_paused_week_starts($db, $customerId);
    $today = date('Y-m-d');
    $endDate = date('Y-m-d', strtotime($today . ' +' . (int)$daysAhead . ' days'));
    $cards = [];

    $dailyByDate = [];
    $orderIds = [];
    $creditFlagSelect = bakery_order_has_credit_line_select_sql($db, 'daily_orders');
    $dailyStmt = $db->prepare(
        'SELECT id, order_date, status, total_amount, notes, delivery_confirmed_at,
                delivery_order_total, delivered_pieces, credits_taken_back,
                ' . $creditFlagSelect . '
         FROM daily_orders
         WHERE customer_id = ? AND order_date BETWEEN ? AND ?'
    );
    $dailyStmt->execute([$customerId, $today, $endDate]);
    foreach ($dailyStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dailyByDate[(string)$row['order_date']] = $row;
        $orderIds[] = (int)$row['id'];
    }

    $itemsByOrderId = bakery_portal_cmd_history_items_by_order($db, $orderIds);
    $routesByOrderDate = bakery_portal_cmd_prefetch_dated_routes($db, $orderIds, $today, $endDate);
    $skipDates = bakery_portal_cmd_customer_skip_dates($db, $customerId, $today, $endDate);
    $rangePauseDates = bakery_portal_cmd_customer_range_pause_dates($db, $customerId, $today, $endDate);
    $proofDates = bakery_portal_cmd_proof_dates($db, $customerId, array_keys($dailyByDate));

    for ($offset = 0; $offset <= $daysAhead; $offset++) {
        $date = date('Y-m-d', strtotime($today . ' +' . $offset . ' days'));
        $dow = bakery_standing_day_from_date($date);
        $hasStanding = ($standingByDay[$dow]['total_units'] ?? 0) > 0;
        $dailyOrder = $dailyByDate[$date] ?? null;
        $hasDaily = $dailyOrder !== null;
        $hasRoute = isset($standingRoutes[$dow]);

        if (!$hasDaily && (!$hasStanding || !$hasRoute)) {
            continue;
        }

        $weekStart = bakery_week_start_monday($date);
        $weekPaused = !empty($pausedWeeks[(string)$weekStart]);
        $rangePaused = !empty($rangePauseDates[$date]);
        $customerSkipped = !empty($skipDates[$date]);
        $paused = $weekPaused || $rangePaused || $customerSkipped;

        try {
            $routeKey = $dailyOrder ? ((int)$dailyOrder['id'] . '|' . $date) : '';
            $context = bakery_customer_record_date_context(
                $db,
                $customerId,
                $date,
                $dow,
                $standingRoutes,
                [
                    'standing_by_day' => $standingByDay,
                    'daily_order' => $dailyOrder,
                    'daily_items' => $dailyOrder ? ($itemsByOrderId[(int)$dailyOrder['id']] ?? []) : [],
                    'dated_route' => $routeKey !== '' ? ($routesByOrderDate[$routeKey] ?? null) : null,
                ]
            );
        } catch (Throwable $e) {
            error_log('portal_cmd_schedule_deliveries: ' . $e->getMessage());
            continue;
        }

        $context['paused'] = $paused;
        $context['week_paused'] = $weekPaused;
        $context['range_paused'] = $rangePaused;
        $context['customer_skipped'] = $customerSkipped;
        $context['week_start'] = $weekStart;
        $context['day_of_week'] = $dow;
        $context['has_proof'] = !empty($proofDates[$date]);

        $cards[] = bakery_portal_cmd_build_delivery_card($db, $customerId, $date, $context);

        if (count($cards) >= $limit) {
            break;
        }
    }

    $cache[$cacheKey] = $cards;
    return $cards;
}

/**
 * First meaningful upcoming delivery (skips paused-without-order when possible).
 *
 * @return array|null
 */
function bakery_portal_cmd_next_delivery(PDO $db, $customerId) {
    $home = bakery_portal_cmd_home_deliveries($db, $customerId);
    return $home['next'];
}

/**
 * Home page schedule — one batched pass for next + upcoming cards.
 *
 * @return array{next: ?array, upcoming: array<int, array>}
 */
function bakery_portal_cmd_home_deliveries(PDO $db, $customerId) {
    $cacheStore = &bakery_portal_cmd_delivery_cache();
    $cache = &$cacheStore['home'];
    $customerId = (int)$customerId;
    if (isset($cache[$customerId])) {
        return $cache[$customerId];
    }

    $cards = bakery_portal_cmd_schedule_deliveries($db, $customerId, 42, 20);
    $next = null;
    foreach ($cards as $card) {
        $statusKey = (string)($card['status']['key'] ?? '');
        if (in_array($statusKey, ['skipped', 'paused'], true)) {
            continue;
        }
        if (!empty($card['paused']) && empty($card['daily_order_id'])) {
            continue;
        }
        $next = $card;
        break;
    }
    if ($next === null && $cards !== []) {
        $next = $cards[0];
    }

    $upcoming = [];
    foreach ($cards as $card) {
        if ($next && $card['date'] === $next['date']) {
            continue;
        }
        $statusKey = (string)($card['status']['key'] ?? '');
        if (in_array($statusKey, ['skipped', 'paused'], true)) {
            continue;
        }
        if (!empty($card['paused']) && empty($card['daily_order_id'])) {
            continue;
        }
        $upcoming[] = $card;
        if (count($upcoming) >= 6) {
            break;
        }
    }

    $cache[$customerId] = ['next' => $next, 'upcoming' => $upcoming];
    return $cache[$customerId];
}

/**
 * Most recent past delivery summary.
 *
 * @return array|null
 */
function bakery_portal_cmd_recent_delivery(PDO $db, $customerId) {
    $stmt = $db->prepare(
        'SELECT do.id, do.order_date, do.status, do.delivery_confirmed_at
         FROM daily_orders do
         WHERE do.customer_id = ? AND do.order_date < ?
         ORDER BY do.order_date DESC, do.id DESC
         LIMIT 1'
    );
    $stmt->execute([(int)$customerId, date('Y-m-d')]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    $standingRoutes = bakery_customer_record_standing_routes($db, $customerId);
    $dow = bakery_standing_day_from_date($row['order_date']);
    try {
        $context = bakery_customer_record_date_context(
            $db,
            $customerId,
            $row['order_date'],
            $dow,
            $standingRoutes
        );
        return bakery_portal_cmd_build_delivery_card($db, $customerId, $row['order_date'], $context);
    } catch (Throwable $e) {
        error_log('portal_cmd_recent_delivery: ' . $e->getMessage());
        return null;
    }
}

/**
 * Items that may need customer attention on the home page.
 *
 * @return array<int, array{level:string,message:string,link?:string}>
 */
function bakery_portal_cmd_attention_items(PDO $db, array $customer, array $nextDelivery = null) {
    $items = [];
    $customerId = (int)$customer['id'];

    if (trim((string)($customer['address'] ?? '')) === '') {
        $items[] = [
            'level' => 'warn',
            'message' => bakery_t('portal.attention_missing_address'),
        ];
    }

    $weekStart = bakery_week_start_monday();
    if (bakery_customer_week_is_paused($db, $customerId, $weekStart)) {
        $items[] = [
            'level' => 'info',
            'message' => bakery_t('portal.attention_paused_week'),
            'link' => 'customer_portal_regular.php',
        ];
    }

    if ($nextDelivery && !empty($nextDelivery['can_edit']) && ($nextDelivery['schedule_state'] ?? '') === 'missing_daily') {
        $items[] = [
            'level' => 'info',
            'message' => bakery_t('portal.attention_review_next'),
            'link' => 'customer_portal_delivery.php?date=' . urlencode($nextDelivery['date']),
        ];
    }

    return $items;
}

/**
 * Map customer delivery status keys to portal badge tones.
 */
function bakery_portal_cmd_history_status_tone($statusKey) {
    $map = [
        'delivered' => 'ok',
        'confirmed' => 'ok',
        'preparing' => 'warn',
        'out_for_delivery' => 'info',
        'skipped' => 'muted',
        'failed' => 'danger',
        'modified' => 'warn',
        'upcoming' => 'info',
    ];
    return $map[$statusKey] ?? 'muted';
}

/**
 * Build one history card from a daily_orders row and optional line items.
 *
 * @param array<int, array<string, mixed>> $itemsByOrderId
 */
function bakery_portal_cmd_history_row_card(
    PDO $db,
    $customerId,
    array $row,
    array $itemsByOrderId = []
) {
    $orderId = (int)$row['id'];
    $orderDate = (string)$row['order_date'];
    $assignment = ['delivery_status' => $row['assignment_delivery_status'] ?? null];
    $orderRow = [
        'id' => $orderId,
        'customer_id' => (int)$customerId,
        'order_date' => $orderDate,
        'status' => $row['status'] ?? null,
        'delivery_confirmed_at' => $row['delivery_confirmed_at'] ?? null,
    ];
    $publicStatus = bakery_customer_delivery_public_status($db, $orderRow, $assignment);

    $lines = [];
    foreach ($itemsByOrderId[$orderId] ?? [] as $item) {
        if ((int)($item['quantity'] ?? 0) <= 0) {
            continue;
        }
        $lines[] = [
            'product_id' => (int)$item['product_id'],
            'product_name' => (string)$item['product_name'],
            'quantity' => (int)$item['quantity'],
            'delivered_quantity' => array_key_exists('delivered_quantity', $item)
                && $item['delivered_quantity'] !== null
                ? (int)$item['delivered_quantity']
                : null,
        ];
    }

    $orderedUnits = (int)($row['ordered_units'] ?? 0);
    $deliveredUnits = (int)($row['delivered_units'] ?? 0);
    $dateObject = DateTime::createFromFormat('!Y-m-d', $orderDate);

    return [
        'date' => $orderDate,
        'date_label' => bakery_portal_date_label($orderDate, 'long'),
        'daily_order_id' => $orderId,
        'status' => [
            'key' => $publicStatus['key'],
            'label' => $publicStatus['label'],
            'tone' => bakery_portal_cmd_history_status_tone($publicStatus['key']),
        ],
        'lines' => $lines,
        'ordered_units' => $orderedUnits,
        'delivered_units' => $deliveredUnits,
        'variance' => $deliveredUnits - $orderedUnits,
        'delivery_confirmed_at' => $row['delivery_confirmed_at'] ?? null,
        'invoice_number' => bakery_billing_invoice_number($orderId, $orderDate),
        'has_proof' => !empty($row['has_proof']),
        'display_amount' => isset($row['delivery_order_total']) && $row['delivery_order_total'] !== null
            ? (float)$row['delivery_order_total']
            : (float)($row['total_amount'] ?? 0),
    ];
}

/**
 * Load line items for a set of daily order ids.
 *
 * @param array<int, int> $orderIds
 * @return array<int, array<int, array<string, mixed>>>
 */
function bakery_portal_cmd_history_items_by_order(PDO $db, array $orderIds) {
    $orderIds = array_values(array_filter(array_map('intval', $orderIds)));
    if (!$orderIds) {
        return [];
    }

    $hasDeliveredQty = column_exists($db, 'daily_order_items', 'delivered_quantity');
    $deliveredSelect = $hasDeliveredQty ? 'doi.delivered_quantity' : 'NULL AS delivered_quantity';
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $goodsSql = bakery_order_goods_only_sql($db, 'doi');

    $stmt = $db->prepare(
        "SELECT doi.daily_order_id, doi.product_id, doi.quantity, {$deliveredSelect},
                p.name AS product_name
         FROM daily_order_items doi
         JOIN products p ON p.id = doi.product_id
         WHERE doi.daily_order_id IN ({$placeholders}){$goodsSql}
         ORDER BY doi.daily_order_id, p.name"
    );
    $stmt->execute($orderIds);

    $grouped = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $orderId = (int)$item['daily_order_id'];
        $grouped[$orderId][] = $item;
    }
    return $grouped;
}

/**
 * Search delivery history for the authenticated customer.
 *
 * @param array{start_date?:string,end_date?:string,product_id?:int,q?:string,limit?:int,offset?:int} $filters
 * @return array{rows:array,total:int,start_date:string,end_date:string,error?:string}
 */
function bakery_portal_cmd_history_search(PDO $db, $customerId, array $filters = []) {
    $startDate = trim((string)($filters['start_date'] ?? ''));
    $endDate = trim((string)($filters['end_date'] ?? ''));
    $productId = (int)($filters['product_id'] ?? 0);
    $query = trim((string)($filters['q'] ?? ''));
    $limit = max(1, min(100, (int)($filters['limit'] ?? 30)));
    $offset = max(0, (int)($filters['offset'] ?? 0));

    if ($startDate === '') {
        if ($productId > 0) {
            try {
                $minDateStmt = $db->prepare(
                    'SELECT MIN(do.order_date)
                     FROM daily_orders do
                     JOIN daily_order_items doi ON doi.daily_order_id = do.id
                     WHERE do.customer_id = ? AND doi.product_id = ? AND doi.quantity > 0'
                );
                $minDateStmt->execute([(int)$customerId, $productId]);
                $startDate = (string)($minDateStmt->fetchColumn() ?: date('Y-m-d', strtotime('-90 days')));
            } catch (Throwable $e) {
                $startDate = date('Y-m-d', strtotime('-90 days'));
            }
        } else {
            $startDate = date('Y-m-d', strtotime('-90 days'));
        }
    }
    if ($endDate === '') {
        $endDate = date('Y-m-d', strtotime('-1 day'));
    }

    $where = ['do.customer_id = ?', 'do.order_date BETWEEN ? AND ?'];
    $params = [(int)$customerId, $startDate, $endDate];

    if ($productId > 0) {
        $where[] = 'EXISTS (
            SELECT 1 FROM daily_order_items doi
            WHERE doi.daily_order_id = do.id AND doi.product_id = ?
        )';
        $params[] = $productId;
    }

    if ($query !== '') {
        $where[] = 'EXISTS (
            SELECT 1 FROM daily_order_items doi
            JOIN products p ON p.id = doi.product_id
            WHERE doi.daily_order_id = do.id AND p.name LIKE ?
        )';
        $params[] = '%' . $query . '%';
    }

    $whereSql = implode(' AND ', $where);
    $extraCols = '';
    if (column_exists($db, 'daily_orders', 'delivery_confirmed_at')) {
        $extraCols .= ', do.delivery_confirmed_at';
    }
    if (column_exists($db, 'daily_orders', 'delivery_order_total')) {
        $extraCols .= ', do.delivery_order_total';
    }

    $goodsSql = bakery_order_goods_only_sql($db, 'doi');
    $deliveredUnitsSql = column_exists($db, 'daily_order_items', 'delivered_quantity')
        ? 'COALESCE(SUM(COALESCE(doi.delivered_quantity, doi.quantity)), 0)'
        : 'COALESCE(SUM(doi.quantity), 0)';

    try {
        $countStmt = $db->prepare("SELECT COUNT(DISTINCT do.order_date) FROM daily_orders do WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $sql = "
            SELECT do.id, do.customer_id, do.order_date, do.status, do.total_amount{$extraCols},
                   (
                       SELECT doa.delivery_status
                       FROM daily_order_assignments doa
                       WHERE doa.daily_order_id = do.id
                       ORDER BY (doa.delivery_date = do.order_date) DESC, doa.id DESC
                       LIMIT 1
                   ) AS assignment_delivery_status,
                   (
                       SELECT COALESCE(SUM(doi.quantity), 0)
                       FROM daily_order_items doi WHERE doi.daily_order_id = do.id{$goodsSql}
                   ) AS ordered_units,
                   (
                       SELECT {$deliveredUnitsSql}
                       FROM daily_order_items doi WHERE doi.daily_order_id = do.id{$goodsSql}
                   ) AS delivered_units
            FROM daily_orders do
            WHERE {$whereSql}
            ORDER BY do.order_date DESC, do.id DESC
            LIMIT {$limit} OFFSET {$offset}
        ";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $orderRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $seenDates = [];
        $deduped = [];
        foreach ($orderRows as $orderRow) {
            $orderDate = (string)$orderRow['order_date'];
            if (isset($seenDates[$orderDate])) {
                continue;
            }
            $seenDates[$orderDate] = true;
            $deduped[] = $orderRow;
        }
        $orderRows = $deduped;
    } catch (Throwable $e) {
        error_log('portal_cmd_history_search: ' . $e->getMessage());
        return [
            'rows' => [],
            'total' => 0,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'error' => bakery_t('portal.history_load_error'),
        ];
    }

    $itemsByOrder = bakery_portal_cmd_history_items_by_order(
        $db,
        array_column($orderRows, 'id')
    );
    $proofDates = bakery_portal_cmd_proof_dates(
        $db,
        (int)$customerId,
        array_column($orderRows, 'order_date')
    );

    $rows = [];
    foreach ($orderRows as $row) {
        try {
            $row['has_proof'] = !empty($proofDates[(string)$row['order_date']]);
            $rows[] = bakery_portal_cmd_history_row_card($db, $customerId, $row, $itemsByOrder);
        } catch (Throwable $e) {
            error_log('portal_cmd_history_search row: ' . $e->getMessage());
        }
    }

    return [
        'rows' => $rows,
        'total' => $total,
        'start_date' => $startDate,
        'end_date' => $endDate,
    ];
}

/**
 * Dates that have a proof photo, from one query.
 *
 * @param array<int, string> $dates
 * @return array<string, true>
 */
function bakery_portal_cmd_proof_dates(PDO $db, $customerId, array $dates) {
    $found = [];
    $dates = array_values(array_unique(array_filter(array_map('strval', $dates))));
    if ($dates === [] || !function_exists('table_exists') || !table_exists($db, 'driver_photos')) {
        return $found;
    }
    $placeholders = implode(',', array_fill(0, count($dates), '?'));
    $stmt = $db->prepare(
        "SELECT DISTINCT delivery_date FROM driver_photos
         WHERE customer_id = ? AND delivery_date IN ({$placeholders})"
    );
    $stmt->execute(array_merge([(int)$customerId], $dates));
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $date) {
        $found[(string)$date] = true;
    }
    return $found;
}

/**
 * Whether proof-of-delivery photos exist for an order.
 */
function bakery_portal_cmd_delivery_has_proof(PDO $db, $dailyOrderId, $customerId = null, $orderDate = null) {
    if (!function_exists('table_exists') || !table_exists($db, 'driver_photos')) {
        return false;
    }
    if (function_exists('bakery_delivery_has_photo')) {
        try {
            return bakery_delivery_has_photo($db, (int)$dailyOrderId);
        } catch (Throwable $e) {
            error_log('portal_cmd_delivery_has_proof: ' . $e->getMessage());
        }
    }

    if ($customerId === null || $orderDate === null) {
        $stmt = $db->prepare(
            'SELECT customer_id, order_date FROM daily_orders WHERE id = ? LIMIT 1'
        );
        $stmt->execute([(int)$dailyOrderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $customerId = (int)$row['customer_id'];
        $orderDate = (string)$row['order_date'];
    }

    $stmt = $db->prepare(
        'SELECT 1 FROM driver_photos
         WHERE customer_id = ? AND delivery_date = ?
         LIMIT 1'
    );
    $stmt->execute([(int)$customerId, $orderDate]);
    return (bool)$stmt->fetchColumn();
}

/**
 * List delivery proof photos scoped to customer ownership.
 *
 * @return array<int, array>
 */
function bakery_portal_cmd_delivery_photos(PDO $db, $customerId, $dailyOrderId) {
    $order = bakery_portal_cmd_load_owned_daily_order($db, $customerId, $dailyOrderId);
    if (!$order || !table_exists($db, 'driver_photos')) {
        return [];
    }

    return bakery_customer_delivery_photos(
        $db,
        (int)$customerId,
        (int)$dailyOrderId,
        (string)$order['order_date']
    );
}

/**
 * Use a previous delivery as the starting point for a future dated order.
 *
 * @return array Updated target delivery context
 */
function bakery_portal_cmd_apply_reorder(PDO $db, array $customer, $sourceOrderId, $targetDate) {
    $customerId = (int)$customer['id'];
    $source = bakery_portal_cmd_load_owned_daily_order($db, $customerId, $sourceOrderId);
    if (!$source) {
        throw new RuntimeException('Source delivery not found');
    }

    bakery_portal_assert_customer_write_open((string)$targetDate);
    $targetContext = bakery_portal_cmd_assert_delivery_date($db, $customerId, $targetDate);
    if (!bakery_portal_cmd_delivery_can_edit($targetDate, $targetContext)) {
        throw new RuntimeException(bakery_t('portal.changes_locked'));
    }

    $itemsStmt = $db->prepare(
        'SELECT product_id, quantity FROM daily_order_items
         WHERE daily_order_id = ? AND quantity > 0' . bakery_order_goods_only_sql($db)
    );
    $itemsStmt->execute([(int)$sourceOrderId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) {
        throw new RuntimeException('The selected delivery has no items to reuse');
    }

    $orderId = bakery_customer_ensure_daily_order($db, $customer, $targetDate);

    $productIds = array_map('intval', array_column($items, 'product_id'));
    $placeholders = implode(',', array_fill(0, count($productIds), '?'));
    $validStmt = $db->prepare("SELECT id FROM products WHERE id IN ($placeholders)");
    $validStmt->execute($productIds);
    $validIds = array_map('intval', $validStmt->fetchAll(PDO::FETCH_COLUMN));

    foreach ($items as $item) {
        $productId = (int)$item['product_id'];
        if (!in_array($productId, $validIds, true)) {
            continue;
        }
        bakery_customer_save_daily_line(
            $db,
            $customer,
            $targetDate,
            $productId,
            (int)$item['quantity']
        );
    }

    return bakery_portal_cmd_assert_delivery_date($db, $customerId, $targetDate);
}

/**
 * Products the customer has ordered before (for history filter).
 *
 * @return array<int, array{id:int,name:string}>
 */
function bakery_portal_cmd_history_product_options(PDO $db, $customerId) {
    $goodsSql = bakery_order_goods_only_sql($db, 'doi');
    $stmt = $db->prepare(
        'SELECT DISTINCT p.id, p.name
         FROM daily_order_items doi
         JOIN daily_orders do ON do.id = doi.daily_order_id
         JOIN products p ON p.id = doi.product_id
         WHERE do.customer_id = ?' . $goodsSql . '
         ORDER BY p.name'
    );
    $stmt->execute([(int)$customerId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
