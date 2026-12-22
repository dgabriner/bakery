<?php
/**
 * Driver Management board (drivers.php): what the page reads, and its URL state.
 *
 * Read-only. Standing route writes stay on the page's save_route handler
 * (bakery_standing_route_save) and its save_route_order handler.
 *
 * Color on this page means one thing: the driver. Zones are plain labels.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/** Same palette and order as driver_assignment.php, so a driver keeps one color. */
function bakery_drivers_board_palette(): array
{
    return [
        '#007bff', '#28a745', '#dc3545', '#fd7e14', '#6f42c1',
        '#20c997', '#ffc107', '#e83e8c', '#6c757d', '#17a2b8',
    ];
}

const BAKERY_DRIVERS_BOARD_ARCHIVED_COLOR = '#9a8f85';
const BAKERY_DRIVERS_BOARD_LIST_FILTERS = ['off', 'needs', 'all'];

/**
 * Drivers, the customers the list offers, every standing stop by driver and
 * weekday (in route order), and the weekdays each customer has a standing order.
 *
 * @return array{
 *   drivers: array<int, array{name:string,color:string,archived:bool}>,
 *   archived_drivers: array<int, array{name:string,color:string,archived:bool,archived_at:?string}>,
 *   customers: list<array<string,mixed>>,
 *   stops: array<int, array<int, list<array<string,mixed>>>>,
 *   route_driver: array<int, array<int,int>>,
 *   order_units: array<int, array<int,int>>,
 *   driver_stats: array<int,int>
 * }
 */
function bakery_drivers_board_load(PDO $db): array
{
    bakery_ensure_drivers_archived_column($db);
    $palette = bakery_drivers_board_palette();

    $drivers = [];
    foreach (bakery_get_drivers($db, false) as $index => $driver) {
        $drivers[(int)$driver['id']] = [
            'name' => (string)$driver['name'],
            'color' => $palette[$index % count($palette)],
            'archived' => false,
        ];
    }
    $archivedDrivers = [];
    foreach ($db->query('SELECT id, name, archived_at FROM drivers WHERE archived = 1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $driver) {
        $archivedDrivers[(int)$driver['id']] = [
            'name' => (string)$driver['name'],
            'color' => BAKERY_DRIVERS_BOARD_ARCHIVED_COLOR,
            'archived' => true,
            'archived_at' => $driver['archived_at'],
        ];
    }

    $origin = bakery_sfb_ops_origin_clause('c', $db);
    // Same condition as bakery_customer_not_archived_sql(); empty before migration 127.
    $notArchived = column_exists($db, 'customers', 'archived_at') ? ' AND c.archived_at IS NULL' : '';
    $hasActiveColumn = column_exists($db, 'customers', 'is_active');

    // The list offers active customers only. Stops below keep whoever is on a
    // route, so an inactive customer still shows where they sit.
    $customers = $db->query("
        SELECT c.id, c.name, c.zone, c.address, c.deliver_by, c.deliver_after,
               COALESCE(c.delivery_time, 20) AS delivery_time
        FROM customers c
        WHERE 1=1 $origin $notArchived" . ($hasActiveColumn ? ' AND c.is_active = 1' : '') . "
        ORDER BY
            CASE WHEN c.zone IS NULL OR c.zone = '' THEN 'ZZZ_No Zone' ELSE c.zone END,
            c.name
    ")->fetchAll(PDO::FETCH_ASSOC);

    $rows = $db->query(
        'SELECT r.driver_id, r.customer_id, r.day_of_week, r.route_order,
                c.name AS customer_name, c.zone AS customer_zone, c.address,
                c.latitude, c.longitude, c.deliver_by, c.deliver_after,
                COALESCE(c.delivery_time, 20) AS delivery_time'
        . ($hasActiveColumn ? ', c.is_active' : ', 1 AS is_active') . '
         FROM standing_routes r
         JOIN customers c ON r.customer_id = c.id
         WHERE 1=1' . $origin . '
         ORDER BY r.day_of_week, r.driver_id, COALESCE(r.route_order, 2147483647), c.name'
    )->fetchAll(PDO::FETCH_ASSOC);

    $stops = [];
    $routeDriver = [];
    $driverStats = [];
    foreach ($rows as $row) {
        // Legacy Sunday=0 shows in the canonical Sunday=7 column.
        $day = bakery_normalize_standing_day((int)$row['day_of_week']);
        $driverId = (int)$row['driver_id'];
        $customerId = (int)$row['customer_id'];
        $stops[$driverId][$day][] = [
            'customer_id' => $customerId,
            'customer_name' => (string)$row['customer_name'],
            'customer_zone' => (string)$row['customer_zone'],
            'route_order' => $row['route_order'] === null ? null : (int)$row['route_order'],
            'address' => (string)$row['address'],
            'latitude' => (string)$row['latitude'],
            'longitude' => (string)$row['longitude'],
            'deliver_by' => (string)$row['deliver_by'],
            'deliver_after' => (string)$row['deliver_after'],
            'delivery_time' => (int)$row['delivery_time'],
            'is_active' => (int)$row['is_active'] === 1,
        ];
        $routeDriver[$customerId][$day] = $driverId;
        $driverStats[$driverId] = ($driverStats[$driverId] ?? 0) + 1;
    }
    foreach ($stops as $driverId => $days) {
        foreach ($days as $day => $dayStops) {
            usort($dayStops, function ($a, $b) {
                $orderA = $a['route_order'] ?? PHP_INT_MAX;
                $orderB = $b['route_order'] ?? PHP_INT_MAX;
                return $orderA !== $orderB
                    ? $orderA <=> $orderB
                    : strcmp($a['customer_name'], $b['customer_name']);
            });
            $stops[$driverId][$day] = $dayStops;
        }
    }

    $orderUnits = [];
    if (table_exists($db, 'standing_orders')) {
        $orderRows = $db->query("
            SELECT so.customer_id, so.day_of_week, SUM(so.quantity) AS units
            FROM standing_orders so
            JOIN customers c ON c.id = so.customer_id
            WHERE so.quantity > 0 $origin
            GROUP BY so.customer_id, so.day_of_week
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($orderRows as $row) {
            $day = bakery_normalize_standing_day((int)$row['day_of_week']);
            $customerId = (int)$row['customer_id'];
            $orderUnits[$customerId][$day] = ($orderUnits[$customerId][$day] ?? 0) + (int)$row['units'];
        }
    }

    return [
        'drivers' => $drivers,
        'archived_drivers' => $archivedDrivers,
        'customers' => $customers,
        'stops' => $stops,
        'route_driver' => $routeDriver,
        'order_units' => $orderUnits,
        'driver_stats' => $driverStats,
    ];
}

/**
 * Board state from the query string, so a reload, a shared link, or the
 * refresh after a save shows the same board:
 * ?driver_id=4&with=2,3&day=2&customer=55&list=needs
 *
 * Lanes: the main driver first, then every other active driver (shown only
 * when asked for), then archived drivers who still hold standing stops (never
 * shown, never editable). Every stop is in the page, so one customer's whole
 * week can be read from it.
 */
function bakery_drivers_board_state(array $query, array $drivers, array $archivedDrivers, array $stops): array
{
    $selected = isset($query['driver_id']) ? (int)$query['driver_id'] : 0;
    $viewingArchived = $selected > 0 && isset($archivedDrivers[$selected]);
    if (!$viewingArchived && !isset($drivers[$selected])) {
        $selected = $drivers ? (int)array_key_first($drivers) : 0;
    }

    $shown = $selected > 0 ? [$selected] : [];
    if (!$viewingArchived) {
        foreach (explode(',', (string)($query['with'] ?? '')) as $withId) {
            $withId = (int)trim($withId);
            if ($withId > 0 && isset($drivers[$withId]) && !in_array($withId, $shown, true)) {
                $shown[] = $withId;
            }
        }
    }

    $lanes = $selected > 0 ? [$selected] : [];
    if (!$viewingArchived) {
        foreach (array_keys($drivers) as $driverId) {
            if ($driverId !== $selected) {
                $lanes[] = (int)$driverId;
            }
        }
    }
    foreach (array_keys($archivedDrivers) as $driverId) {
        if ($driverId !== $selected && !empty($stops[$driverId])) {
            $lanes[] = (int)$driverId;
        }
    }

    $viewDay = (int)($query['day'] ?? 0);
    $list = (string)($query['list'] ?? '');

    return [
        'selected_driver_id' => $selected,
        'viewing_archived' => $viewingArchived,
        'shown_driver_ids' => $shown,
        'lane_driver_ids' => $lanes,
        'view_day' => $viewDay >= 1 && $viewDay <= 7 ? $viewDay : 0,
        'focus_customer_id' => max(0, (int)($query['customer'] ?? 0)),
        'list_filter' => in_array($list, BAKERY_DRIVERS_BOARD_LIST_FILTERS, true) ? $list : 'off',
    ];
}

/**
 * What the customer panel needs about everyone on the page, routed or not:
 * name, zone, address, delivery window, stop minutes, active, and the
 * weekdays (1-7) with a standing order mapped to its units.
 */
function bakery_drivers_board_customer_data(array $board, string $zoneNoneLabel): array
{
    $data = [];
    $remember = function (int $customerId, array $row, bool $active) use (&$data, $board, $zoneNoneLabel): void {
        if (isset($data[$customerId])) {
            return;
        }
        $zone = trim((string)($row['zone'] ?? ''));
        $data[$customerId] = [
            'name' => (string)$row['name'],
            'zone' => $zone !== '' ? $zone : $zoneNoneLabel,
            'address' => trim((string)($row['address'] ?? '')),
            'deliverAfter' => (string)($row['deliver_after'] ?? ''),
            'deliverBy' => (string)($row['deliver_by'] ?? ''),
            'minutes' => (int)($row['delivery_time'] ?? 20),
            'active' => $active,
            'orders' => (object)($board['order_units'][$customerId] ?? []),
        ];
    };
    foreach ($board['customers'] as $customer) {
        $remember((int)$customer['id'], $customer, true);
    }
    foreach ($board['stops'] as $days) {
        foreach ($days as $dayStops) {
            foreach ($dayStops as $stop) {
                $remember((int)$stop['customer_id'], [
                    'name' => $stop['customer_name'],
                    'zone' => $stop['customer_zone'],
                    'address' => $stop['address'],
                    'deliver_after' => $stop['deliver_after'],
                    'deliver_by' => $stop['deliver_by'],
                    'delivery_time' => $stop['delivery_time'],
                ], (bool)$stop['is_active']);
            }
        }
    }
    return $data;
}

/**
 * How many stores and weekdays each driver still holds on standing routes.
 *
 * @param array<int, array<int, list<array<string,mixed>>>> $stops
 * @return array<int, array{stores:int,days:int}>
 */
function bakery_drivers_board_standing_hold(array $stops): array
{
    $hold = [];
    foreach ($stops as $driverId => $days) {
        $stores = [];
        $weekdays = 0;
        foreach ($days as $dayStops) {
            if (!$dayStops) {
                continue;
            }
            $weekdays++;
            foreach ($dayStops as $stop) {
                $cid = (int)($stop['customer_id'] ?? 0);
                if ($cid > 0) {
                    $stores[$cid] = true;
                }
            }
        }
        $hold[(int)$driverId] = [
            'stores' => count($stores),
            'days' => $weekdays,
        ];
    }
    return $hold;
}

/** "17 / 15" — same numbers in English and Spanish. */
function bakery_drivers_board_stop_limit_text(int $stops, int $limit): string
{
    $limit = max(1, $limit);
    if (function_exists('bakery_t')) {
        $text = bakery_t('drivers.stop_limit', ['stops' => $stops, 'limit' => $limit]);
        if ($text !== 'drivers.stop_limit') {
            return $text;
        }
    }
    return $stops . ' / ' . $limit;
}

/** Translate when the key exists; otherwise use the locale fallback with :tokens. */
function bakery_drivers_board_plain(string $key, string $fallback, array $params = [], string $fallbackEs = ''): string
{
    if (function_exists('bakery_t')) {
        $text = bakery_t($key, $params);
        if ($text !== $key) {
            return $text;
        }
    }
    if ($fallbackEs !== '' && function_exists('bakery_locale') && bakery_locale() === 'es') {
        $fallback = $fallbackEs;
    }
    foreach ($params as $name => $value) {
        $fallback = str_replace(':' . ltrim((string)$name, ':'), (string)$value, $fallback);
    }
    return $fallback;
}
