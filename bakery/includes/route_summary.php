<?php
/**
 * Route Summary — photo-first day review for the Route Manager.
 *
 * Read-only assembly of dated assignments, delivery snapshots, and photos.
 * Amounts come from Route Manager snapshot/cash helpers, never live catalog prices.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/route_manager.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/stop_proof.php';

/**
 * @return array<string, string>
 */
function bakery_route_summary_filters(): array
{
    return [
        'all' => 'route_summary.filter_all',
        'photos' => 'route_summary.filter_photos',
        'missing' => 'route_summary.filter_missing',
        'delivered' => 'route_summary.filter_delivered',
        'pending' => 'route_summary.filter_pending',
    ];
}

function bakery_route_summary_parse_filter($raw): string
{
    $filter = strtolower(trim((string)$raw));
    return array_key_exists($filter, bakery_route_summary_filters()) ? $filter : 'all';
}

/**
 * Prefer the departure (After) photo as the hero proof-of-delivery image.
 *
 * @param array<int, array<string, mixed>> $photos
 * @return array<string, mixed>|null
 */
function bakery_route_summary_choose_hero_photo(array $photos): ?array
{
    if ($photos === []) {
        return null;
    }

    $preferred = ['after', 'before', 'receipt'];
    foreach ($preferred as $type) {
        foreach ($photos as $photo) {
            if (strtolower((string)($photo['photo_type'] ?? '')) === $type) {
                return $photo;
            }
        }
    }

    return $photos[0];
}

function bakery_route_summary_sold_amount(array $delivery): float
{
    return route_manager_estimate_amount($delivery);
}

function bakery_route_summary_pieces(array $delivery): int
{
    $status = (string)($delivery['delivery_status'] ?? 'pending');
    if ($status === 'delivered' && isset($delivery['delivered_pieces']) && $delivery['delivered_pieces'] !== null && $delivery['delivered_pieces'] !== '') {
        return (int)$delivery['delivered_pieces'];
    }
    return (int)($delivery['item_count'] ?? 0);
}

function bakery_route_summary_counts_toward_sold(array $delivery): bool
{
    $status = (string)($delivery['delivery_status'] ?? 'pending');
    return $status !== 'cancelled' && $status !== 'failed';
}

function bakery_route_summary_format_money(float $amount): string
{
    return '$' . number_format($amount, 2);
}

function bakery_route_summary_format_time(?string $value): string
{
    $value = trim((string)$value);
    if ($value === '' || $value === '0000-00-00 00:00:00') {
        return '';
    }
    $timestamp = strtotime($value);
    if ($timestamp === false) {
        return '';
    }
    return bakery_locale_time($timestamp);
}

function bakery_route_summary_stop_time(array $stop): string
{
    foreach (['actual_delivery_time', 'delivery_confirmed_at', 'scheduled_delivery_time'] as $field) {
        $formatted = bakery_route_summary_format_time($stop[$field] ?? null);
        if ($formatted !== '') {
            return $formatted;
        }
    }
    return '';
}

/**
 * When the driver closed the stop: the confirmation stamp, else the assignment's delivery time.
 */
function bakery_route_summary_closeout_at(array $delivery, string $date = ''): ?string
{
    $confirmed = trim((string)($delivery['delivery_confirmed_at'] ?? ''));
    if ($confirmed !== '' && $confirmed !== '0000-00-00 00:00:00') {
        return $confirmed;
    }
    $actual = trim((string)($delivery['actual_delivery_time'] ?? ''));
    if ($actual === '') {
        return null;
    }
    if (preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $actual)) {
        return $date !== '' ? $date . ' ' . $actual : null;
    }
    return $actual;
}

/**
 * Whole minutes from one clock to a later one. Null when either is missing or the order is backwards.
 */
function bakery_route_summary_minutes_between(?string $from, ?string $to): ?int
{
    $from = trim((string)$from);
    $to = trim((string)$to);
    if ($from === '' || $to === '') {
        return null;
    }
    $start = strtotime($from);
    $end = strtotime($to);
    if ($start === false || $end === false || $end < $start) {
        return null;
    }
    return (int)floor(($end - $start) / 60);
}

/**
 * Arrival, departure and minutes in the store for one stop.
 *
 * Arrival is the first Arrival (Before) photo. Delivered is the departure photo (the last
 * After, else the last Receipt) or the closeout, whichever came first. Most stops have the
 * two within a minute. When they differ, the earlier one is the visit: a late closeout or a
 * photo sent hours later must not move a stop down the day.
 *
 * @param array<int, array<string, mixed>> $photos
 * @return array{arrived_at:?string,left_at:?string,left_source:?string,store_minutes:?int,order_at:?string}
 */
function bakery_route_summary_stop_clock(array $photos, ?string $closeoutAt): array
{
    $arrived = null;
    $after = null;
    $receipt = null;
    foreach ($photos as $photo) {
        if (!is_array($photo)) {
            continue;
        }
        $at = trim((string)($photo['created_at'] ?? ''));
        $stamp = $at !== '' ? strtotime($at) : false;
        if ($stamp === false) {
            continue;
        }
        $type = strtolower(bakery_stop_proof_photo_type($photo));
        if ($type === 'before') {
            if ($arrived === null || $stamp < strtotime($arrived)) {
                $arrived = $at;
            }
        } elseif ($type === 'after') {
            if ($after === null || $stamp > strtotime($after)) {
                $after = $at;
            }
        } elseif ($type === 'receipt') {
            if ($receipt === null || $stamp > strtotime($receipt)) {
                $receipt = $at;
            }
        }
    }

    $closeoutAt = trim((string)$closeoutAt);
    if ($closeoutAt !== '' && strtotime($closeoutAt) === false) {
        $closeoutAt = '';
    }
    $photoLeft = $after ?? $receipt;
    $left = null;
    $source = null;
    if ($photoLeft !== null && ($closeoutAt === '' || strtotime($photoLeft) <= strtotime($closeoutAt))) {
        $left = $photoLeft;
        $source = 'photo';
    } elseif ($closeoutAt !== '') {
        $left = $closeoutAt;
        $source = 'closeout';
    }

    return [
        'arrived_at' => $arrived,
        'left_at' => $left,
        'left_source' => $source,
        'store_minutes' => bakery_route_summary_minutes_between($arrived, $left),
        'order_at' => $left ?? $arrived,
    ];
}

/**
 * Put one driver's stops in the order they were delivered and note the time between them.
 *
 * Stops with a time come first, by departure (or arrival when that is all there is).
 * Stops with no time follow in planned route order, and cancelled stops go last.
 * The gap is a drive when the last stop has a departure and this one has an arrival.
 * Otherwise it is the time since the last stop, which also holds time spent in a store.
 *
 * @param array<int, array<string, mixed>> $stops
 * @return array<int, array<string, mixed>>
 */
function bakery_route_summary_order_by_delivery(array $stops): array
{
    $timed = [];
    $waiting = [];
    $cancelled = [];
    foreach ($stops as $stop) {
        if ((string)($stop['delivery_status'] ?? '') === 'cancelled') {
            $cancelled[] = $stop;
        } elseif (($stop['order_at'] ?? null) !== null) {
            $timed[] = $stop;
        } else {
            $waiting[] = $stop;
        }
    }
    $byRoute = static function (array $a, array $b): int {
        $order = ((int)($a['route_order'] ?? 0)) <=> ((int)($b['route_order'] ?? 0));
        if ($order !== 0) {
            return $order;
        }
        return strcasecmp((string)($a['customer_name'] ?? ''), (string)($b['customer_name'] ?? ''));
    };
    usort($timed, static function (array $a, array $b) use ($byRoute): int {
        $ta = strtotime((string)$a['order_at']) ?: 0;
        $tb = strtotime((string)$b['order_at']) ?: 0;
        if ($ta !== $tb) {
            return $ta <=> $tb;
        }
        return $byRoute($a, $b);
    });
    usort($waiting, $byRoute);
    usort($cancelled, $byRoute);

    $previous = null;
    foreach ($timed as $index => &$stop) {
        $stop['visit_number'] = $index + 1;
        $stop['gap_kind'] = null;
        $stop['gap_minutes'] = null;
        $stop['gap_from'] = '';
        if ($previous !== null) {
            $drive = $previous['left_at'] !== null && $stop['arrived_at'] !== null;
            $from = $previous['left_at'] ?? $previous['arrived_at'];
            $to = $stop['arrived_at'] ?? $stop['left_at'];
            $minutes = bakery_route_summary_minutes_between($from, $to);
            if ($minutes !== null) {
                $stop['gap_kind'] = $drive ? 'drive' : 'since';
                $stop['gap_minutes'] = $minutes;
                $stop['gap_from'] = (string)($previous['customer_name'] ?? '');
            }
        }
        $previous = $stop;
    }
    unset($stop);

    $untimed = static function (array $stop): array {
        $stop['visit_number'] = null;
        $stop['gap_kind'] = null;
        $stop['gap_minutes'] = null;
        $stop['gap_from'] = '';
        return $stop;
    };

    return array_merge($timed, array_map($untimed, $waiting), array_map($untimed, $cancelled));
}

/**
 * First and last clock of a driver's day, plus the known store and drive minutes.
 *
 * @param array<int, array<string, mixed>> $stops Already ordered by delivery.
 * @return array{first_at:?string,last_at:?string,span_minutes:?int,store_minutes:int,store_stops:int,drive_minutes:int,drives:int}
 */
function bakery_route_summary_driver_clock(array $stops): array
{
    $first = null;
    $last = null;
    $store = 0;
    $storeStops = 0;
    $drive = 0;
    $drives = 0;
    foreach ($stops as $stop) {
        $start = $stop['arrived_at'] ?? $stop['left_at'] ?? null;
        $end = $stop['left_at'] ?? $stop['arrived_at'] ?? null;
        if ($start !== null && ($first === null || strtotime((string)$start) < strtotime($first))) {
            $first = (string)$start;
        }
        if ($end !== null && ($last === null || strtotime((string)$end) > strtotime($last))) {
            $last = (string)$end;
        }
        if (($stop['store_minutes'] ?? null) !== null) {
            $store += (int)$stop['store_minutes'];
            $storeStops++;
        }
        if (($stop['gap_kind'] ?? null) === 'drive') {
            $drive += (int)$stop['gap_minutes'];
            $drives++;
        }
    }
    return [
        'first_at' => $first,
        'last_at' => $last,
        'span_minutes' => bakery_route_summary_minutes_between($first, $last),
        'store_minutes' => $store,
        'store_stops' => $storeStops,
        'drive_minutes' => $drive,
        'drives' => $drives,
    ];
}

function bakery_route_summary_duration_label(?int $minutes): string
{
    if ($minutes === null) {
        return '';
    }
    if ($minutes < 1) {
        return bakery_t('route_summary.under_one_minute');
    }
    if ($minutes >= 60) {
        return bakery_t('route_summary.hours_minutes', ['h' => intdiv($minutes, 60), 'm' => $minutes % 60]);
    }
    return bakery_t('route_summary.minutes', ['n' => $minutes]);
}

/**
 * The line between two stops: ":duration drive from Golden Gate".
 *
 * @param array<string, mixed> $stop
 */
function bakery_route_summary_gap_label(array $stop): string
{
    $kind = (string)($stop['gap_kind'] ?? '');
    if ($kind === '' || ($stop['gap_minutes'] ?? null) === null) {
        return '';
    }
    $params = [
        'duration' => bakery_route_summary_duration_label((int)$stop['gap_minutes']),
        'store' => (string)($stop['gap_from'] ?? ''),
    ];
    return bakery_t($kind === 'drive' ? 'route_summary.gap_drive' : 'route_summary.gap_since', $params);
}

function bakery_route_summary_photo_type_key(string $type): string
{
    $normalized = strtolower(trim($type));
    if ($normalized === 'before') {
        return 'route_summary.photo_before';
    }
    if ($normalized === 'after') {
        return 'route_summary.photo_after';
    }
    if ($normalized === 'receipt') {
        return 'route_summary.photo_receipt';
    }
    return 'route_summary.photo';
}

function bakery_route_summary_is_arrival_photo(string $type): bool
{
    return strtolower(trim($type)) === 'before';
}

function bakery_route_summary_is_pod_photo(string $type): bool
{
    $normalized = strtolower(trim($type));
    return $normalized === 'after' || $normalized === 'receipt';
}

/**
 * Split a stop's photos into arrival (Before) and proof of delivery (After, Receipt).
 *
 * @param array<int, array<string, mixed>> $photos
 * @return array{arrival:array<int, array<string, mixed>>,pod:array<int, array<string, mixed>>}
 */
function bakery_route_summary_classify_photos(array $photos): array
{
    $arrival = [];
    $pod = [];
    foreach ($photos as $photo) {
        if (!is_array($photo)) {
            continue;
        }
        $type = (string)($photo['photo_type'] ?? '');
        if (bakery_route_summary_is_arrival_photo($type)) {
            $arrival[] = $photo;
        } elseif (bakery_route_summary_is_pod_photo($type)) {
            $pod[] = $photo;
        }
    }
    return [
        'arrival' => $arrival,
        'pod' => $pod,
    ];
}

function bakery_route_summary_photo_status(string $deliveryStatus, bool $hasArrival, bool $hasPod): string
{
    if ($hasPod) {
        return 'pod';
    }
    if ($deliveryStatus === 'delivered' && $hasArrival) {
        return 'arrival_only';
    }
    if ($hasArrival) {
        return 'arrival';
    }
    return 'none';
}

/**
 * Shared visit label for Route summary and Route photo journey.
 * A closed status stays closed. Photos without a closeout are arrived, not closed.
 */
function bakery_route_stop_visit_state(string $deliveryStatus, bool $hasArrival, bool $hasPod): string
{
    if (in_array($deliveryStatus, ['cancelled', 'failed', 'delivered'], true)) {
        return $deliveryStatus;
    }
    if ($hasArrival || $hasPod) {
        return 'arrived_not_closed';
    }
    if ($deliveryStatus === 'in_transit' || $deliveryStatus === 'rescheduled') {
        return $deliveryStatus;
    }
    return 'pending';
}

function bakery_route_summary_visit_status_key(string $visitState): string
{
    if ($visitState === 'arrived_not_closed') {
        return 'route_summary.status_arrived_not_closed';
    }
    return bakery_route_summary_status_key($visitState);
}

function bakery_route_summary_status_key(string $status): string
{
    $known = ['pending', 'in_transit', 'delivered', 'failed', 'cancelled', 'rescheduled'];
    if (in_array($status, $known, true)) {
        return 'route_summary.status_' . $status;
    }
    return 'route_summary.status_pending';
}

function bakery_route_summary_matches_filter(array $stop, string $filter): bool
{
    $status = (string)($stop['delivery_status'] ?? 'pending');
    $hasProof = ((int)($stop['photo_count'] ?? 0) > 0)
        || !empty($stop['has_pod_photo'])
        || !empty($stop['has_arrival_photo']);
    switch ($filter) {
        case 'photos':
            return $hasProof;
        case 'missing':
            return !$hasProof && $status !== 'cancelled';
        case 'delivered':
            return $status === 'delivered';
        case 'pending':
            return !in_array($status, ['delivered', 'cancelled'], true);
        default:
            return true;
    }
}

/**
 * Attach photos and display fields to Route Manager driver/stop rows.
 *
 * @param array<int, array<string, mixed>> $driversData
 * @param array<string, array<int, array<string, mixed>>> $photosByStop
 * @param string $date Delivery date, so a closeout saved as a bare time gets its day.
 * @return array<string, mixed>
 */
function bakery_route_summary_build_day(array $driversData, array $photosByStop, string $filter = 'all', string $date = ''): array
{
    $filter = bakery_route_summary_parse_filter($filter);
    $drivers = [];
    $stats = [
        'stops' => 0,
        'delivered' => 0,
        'pending' => 0,
        'failed' => 0,
        'with_photos' => 0,
        'missing_photos' => 0,
        'arrival_only' => 0,
        'photo_count' => 0,
        'arrival_photo_count' => 0,
        'pod_photo_count' => 0,
        'sold' => 0.0,
        'pieces' => 0,
        'drivers' => 0,
    ];

    foreach ($driversData as $driver) {
        $visibleStops = [];
        $driverAllStops = [];
        $driverPhotos = 0;
        $driverMissing = 0;
        $driverArrivalOnly = 0;
        $driverArrivalPhotos = 0;
        $driverPodPhotos = 0;
        $driverSold = 0.0;
        foreach ($driver['deliveries'] ?? [] as $delivery) {
            $driverId = (int)($driver['id'] ?? $delivery['driver_id'] ?? 0);
            $customerId = (int)($delivery['customer_id'] ?? 0);
            $photos = $photosByStop[$driverId . ':' . $customerId] ?? [];
            $classified = bakery_route_summary_classify_photos($photos);
            $hasArrival = $classified['arrival'] !== [];
            $hasPod = $classified['pod'] !== [];
            $status = (string)($delivery['delivery_status'] ?? 'pending');
            $proofClass = bakery_stop_proof_class($photos, $status);
            $proofDoubtful = bakery_stop_proof_after_is_doubtful($photos);
            $conFoto = bakery_stop_proof_is_delivery_photo($proofClass) && !$proofDoubtful;
            $arrivalOnly = $status === 'delivered' && $proofClass === 'arrival_only';
            $sold = bakery_route_summary_sold_amount($delivery);
            $pieces = bakery_route_summary_pieces($delivery);
            $stop = $delivery;
            $stop['driver_id'] = $driverId;
            $stop['driver_name'] = (string)($driver['name'] ?? '');
            $stop['photos'] = $photos;
            $stop['photo_count'] = count($photos);
            $stop['arrival_photos'] = $classified['arrival'];
            $stop['pod_photos'] = $classified['pod'];
            $stop['arrival_count'] = count($classified['arrival']);
            $stop['pod_count'] = count($classified['pod']);
            $stop['has_arrival_photo'] = $hasArrival;
            $stop['has_pod_photo'] = $conFoto;
            $stop['arrival_only'] = $arrivalOnly;
            $stop['proof_class'] = $proofClass;
            $stop['proof_doubtful'] = $proofDoubtful;
            $stop['photo_status'] = bakery_route_summary_photo_status($status, $hasArrival, $conFoto);
            $stop['visit_state'] = bakery_route_stop_visit_state($status, $hasArrival, $hasPod);
            $stop['hero_photo'] = bakery_route_summary_choose_hero_photo($photos);
            $stop['sold_amount'] = $sold;
            $stop['pieces'] = $pieces;
            $stop['show_time'] = bakery_route_summary_stop_time($stop);
            $stop += bakery_route_summary_stop_clock($photos, bakery_route_summary_closeout_at($delivery, $date));
            $stop['counts_toward_sold'] = bakery_route_summary_counts_toward_sold($stop);

            $stats['stops']++;
            if ($status === 'delivered') {
                $stats['delivered']++;
            } elseif ($status === 'failed') {
                $stats['failed']++;
            } elseif ($status !== 'cancelled') {
                $stats['pending']++;
            }
            $stats['arrival_photo_count'] += count($classified['arrival']);
            $stats['pod_photo_count'] += count($classified['pod']);
            $driverArrivalPhotos += count($classified['arrival']);
            $driverPodPhotos += count($classified['pod']);
            if ($photos !== []) {
                $stats['photo_count'] += count($photos);
                $driverPhotos += count($photos);
            }
            if ($status === 'delivered' && $conFoto) {
                $stats['with_photos']++;
            }
            if ($arrivalOnly) {
                $stats['arrival_only']++;
                $driverArrivalOnly++;
            }
            if ($status !== 'cancelled' && !$hasPod && !$hasArrival) {
                $stats['missing_photos']++;
                $driverMissing++;
            }
            if ($stop['counts_toward_sold']) {
                $stats['sold'] += $sold;
                $stats['pieces'] += $pieces;
                $driverSold += $sold;
            }

            $driverAllStops[] = $stop;
        }

        // Gaps come from the whole day, so a filter does not invent a drive between two far-apart stops.
        $driverAllStops = bakery_route_summary_order_by_delivery($driverAllStops);
        foreach ($driverAllStops as $stop) {
            if (bakery_route_summary_matches_filter($stop, $filter)) {
                $visibleStops[] = $stop;
            }
        }

        if ($visibleStops === []) {
            continue;
        }

        $cashSummary = $driver['cash_summary'] ?? route_manager_compute_cash_summary($driver['deliveries'] ?? []);
        $drivers[] = [
            'id' => (int)$driver['id'],
            'name' => (string)($driver['name'] ?? ''),
            'stops' => $visibleStops,
            'stop_count' => count($visibleStops),
            'sold' => round($driverSold, 2),
            'photo_count' => $driverPhotos,
            'arrival_photo_count' => $driverArrivalPhotos,
            'pod_photo_count' => $driverPodPhotos,
            'arrival_only' => $driverArrivalOnly,
            'missing_photos' => $driverMissing,
            'proof_counts' => bakery_stop_proof_report_counts($driverAllStops),
            'cash_summary' => $cashSummary,
            'clock' => bakery_route_summary_driver_clock($driverAllStops),
        ];
    }

    $stats['sold'] = round($stats['sold'], 2);
    $stats['drivers'] = count($drivers);
    $countedStops = [];
    foreach ($driversData as $driverRow) {
        if (!is_array($driverRow)) {
            continue;
        }
        $driverId = (int)($driverRow['id'] ?? 0);
        foreach ($driverRow['deliveries'] ?? [] as $delivery) {
            if (!is_array($delivery)) {
                continue;
            }
            $customerId = (int)($delivery['customer_id'] ?? 0);
            $photos = $photosByStop[$driverId . ':' . $customerId] ?? [];
            $delivery['photos'] = $photos;
            $countedStops[] = $delivery;
        }
    }
    $stats['proof_counts'] = bakery_stop_proof_report_counts($countedStops);

    return [
        'drivers' => $drivers,
        'stats' => $stats,
        'filter' => $filter,
        'has_stops' => $stats['stops'] > 0,
        'visible_stops' => array_sum(array_map(static function ($driver) {
            return count($driver['stops']);
        }, $drivers)),
    ];
}

/**
 * Drivers that have at least one assigned stop on the date.
 *
 * @return array<int, array{id:int,name:string}>
 */
function bakery_route_summary_drivers_for_date(PDO $db, string $date): array
{
    $stmt = $db->prepare(
        'SELECT DISTINCT d.id, d.name
         FROM daily_order_assignments doa
         INNER JOIN drivers d ON d.id = doa.driver_id
         WHERE doa.delivery_date = ?
         ORDER BY d.name'
    );
    $stmt->execute([$date]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[] = [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
        ];
    }
    return $rows;
}

function bakery_route_summary_query(string $date, int $driverId, string $filter): string
{
    $params = ['date' => $date];
    if ($driverId > 0) {
        $params['driver_id'] = (string)$driverId;
    }
    if ($filter !== 'all') {
        $params['filter'] = $filter;
    }
    $base = defined('BASE_URL') ? BASE_URL : '';
    return $base . 'route_summary.php?' . http_build_query($params);
}

/**
 * Load the photo-first day for the Route Manager.
 *
 * @param array<int, int> $driverIds
 * @return array<string, mixed>
 */
function bakery_route_summary_load(PDO $db, string $date, array $driverIds = [], string $filter = 'all'): array
{
    $driversData = route_manager_fetch_deliveries($db, $date, $driverIds);
    $photosByStop = route_manager_fetch_photos_for_date($db, $date, $driverIds);
    $day = bakery_route_summary_build_day($driversData, $photosByStop, $filter, $date);
    $day['date'] = $date;
    $day['photos_available'] = table_exists($db, 'driver_photos');
    return $day;
}

/**
 * Stops on one driver's closeout, with arrival and proof photo status.
 *
 * @return list<array<string, mixed>>
 */
function bakery_route_closeout_stops(PDO $db, string $date, int $driverId): array
{
    if ($driverId <= 0) {
        return [];
    }
    $driversData = route_manager_fetch_deliveries($db, $date, [$driverId]);
    $photosByStop = route_manager_fetch_photos_for_date($db, $date, [$driverId]);
    $stops = [];
    foreach ($driversData as $driver) {
        if ((int)($driver['id'] ?? 0) !== $driverId) {
            continue;
        }
        foreach ($driver['deliveries'] ?? [] as $delivery) {
            if (!is_array($delivery)) {
                continue;
            }
            $status = (string)($delivery['delivery_status'] ?? 'pending');
            if ($status === 'cancelled') {
                continue;
            }
            $customerId = (int)($delivery['customer_id'] ?? 0);
            $photos = $photosByStop[$driverId . ':' . $customerId] ?? [];
            $classified = bakery_route_summary_classify_photos($photos);
            $hasArrival = $classified['arrival'] !== [];
            $proofClass = bakery_stop_proof_class($photos, $status);
            $proofDoubtful = bakery_stop_proof_after_is_doubtful($photos);
            $conFoto = bakery_stop_proof_is_delivery_photo($proofClass) && !$proofDoubtful;
            $stops[] = [
                'customer_id' => $customerId,
                'customer_name' => (string)($delivery['customer_name'] ?? ''),
                'route_order' => (int)($delivery['route_order'] ?? 0),
                'delivery_status' => $status,
                'photos' => $photos,
                'photo_status' => bakery_route_summary_photo_status($status, $hasArrival, $conFoto),
                'proof_class' => $proofClass,
                'arrival_only' => $status === 'delivered' && $proofClass === 'arrival_only',
                'has_arrival_photo' => $hasArrival,
                'has_pod_photo' => $conFoto,
            ];
        }
    }
    usort($stops, static function ($a, $b) {
        $order = ((int)$a['route_order']) <=> ((int)$b['route_order']);
        if ($order !== 0) {
            return $order;
        }
        return strcasecmp((string)$a['customer_name'], (string)$b['customer_name']);
    });
    return $stops;
}
