<?php
/**
 * One operating-day summary for Manager, the Dashboard, and Daily Brief.
 *
 * A stop is one delivery assignment, never an order line. A stop with no
 * driver is a dated order that still has pieces and no assignment. A stop is
 * missed only after its route is finished or the operating day is over;
 * until then it is open. The clock is America/Los_Angeles, in this file.
 *
 * Four reads, none of them inside a loop: assignments for the date and the
 * day before, orders with no driver, standing customers with no order, and
 * reconciled routes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/common_functions.php';
require_once __DIR__ . '/sfb_origin.php';
require_once __DIR__ . '/order_goods.php';
require_once __DIR__ . '/ui.php';

function bakery_operating_timezone(): DateTimeZone
{
    return new DateTimeZone('America/Los_Angeles');
}

function bakery_operating_now(?DateTimeImmutable $now = null): DateTimeImmutable
{
    $tz = bakery_operating_timezone();
    $now = $now ?? new DateTimeImmutable('now', $tz);
    return $now->setTimezone($tz);
}

function bakery_operating_today_date(?DateTimeImmutable $now = null): string
{
    return bakery_operating_now($now)->format('Y-m-d');
}

function bakery_operating_valid_date(string $raw): ?string
{
    $raw = trim($raw);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, bakery_operating_timezone());
    if (!$dt || $dt->format('Y-m-d') !== $raw) {
        return null;
    }
    return $raw;
}

/**
 * Outcome of one stop.
 * missed: failed, or still open after the route is finished or the day is over.
 * open: still on the road.
 */
function bakery_operating_classify_stop(string $status, bool $routeFinished, bool $dayOver): string
{
    $status = strtolower(trim($status));
    if ($status === 'cancelled') {
        return 'cancelled';
    }
    if ($status === 'delivered') {
        return 'delivered';
    }
    if ($status === 'failed') {
        return 'missed';
    }
    if (in_array($status, ['pending', 'in_transit', 'rescheduled'], true)) {
        return ($routeFinished || $dayOver) ? 'missed' : 'open';
    }
    return 'open';
}

/**
 * A route is finished when the van was reconciled, or every stop already has
 * an outcome. Pending stops mean the route is still out.
 *
 * @param list<string> $statuses
 */
function bakery_operating_route_is_finished(array $statuses, bool $reconciled): bool
{
    if ($reconciled) {
        return true;
    }
    if ($statuses === []) {
        return false;
    }
    foreach ($statuses as $status) {
        $bucket = bakery_operating_classify_stop((string)$status, false, false);
        if ($bucket === 'open') {
            return false;
        }
    }
    return true;
}

/**
 * Steps the floor does not record (PAGE_USAGE, November 2026, and the request
 * log behind it). These leave the red list. Production shortfall is separate:
 * it is red only when a production movement was recorded for the date.
 *
 * @return list<string>
 */
function bakery_operating_floor_untracked_types(): array
{
    return [
        'production_plan_uncommitted',
        'production_plan_drift',
        'production_plan_short',
        'load_incomplete',
        'route_unreconciled',
        'invoice_uninvoiced',
        'invoice_unconfirmed',
        'standing_order_no_driver',
    ];
}

/**
 * @return array{production:string,pack:string,loads:string}
 */
function bakery_operating_recording(PDO $db, string $date): array
{
    $checks = [
        'production' => ['inventory_movements', "SELECT 1 FROM inventory_movements WHERE delivery_date = ? AND movement_type = 'production' LIMIT 1"],
        'pack' => ['pack_progress', 'SELECT 1 FROM pack_progress WHERE pack_date = ? LIMIT 1'],
        'loads' => ['driver_loads', 'SELECT 1 FROM driver_loads WHERE delivery_date = ? LIMIT 1'],
    ];
    $out = [];
    foreach ($checks as $key => [$table, $sql]) {
        $out[$key] = 'unavailable';
        try {
            if (!function_exists('table_exists') || !table_exists($db, $table)) {
                continue;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute([$date]);
            $out[$key] = $stmt->fetchColumn() !== false ? 'recorded' : 'not_recorded';
        } catch (Throwable $e) {
            error_log('operating recording ' . $key . ': ' . $e->getMessage());
        }
    }
    return $out;
}

/**
 * @return array<string,mixed>
 */
function bakery_operating_today(PDO $db, ?string $date = null, ?DateTimeImmutable $now = null): array
{
    $now = bakery_operating_now($now);
    $today = $now->format('Y-m-d');
    $date = $date === null || $date === '' ? $today : (bakery_operating_valid_date($date) ?? $today);
    $yesterdayDt = DateTimeImmutable::createFromFormat('!Y-m-d', $date, bakery_operating_timezone());
    $yesterday = $yesterdayDt ? $yesterdayDt->modify('-1 day')->format('Y-m-d') : $date;
    $empty = bakery_operating_today_shell($date, $today, $yesterday, false);
    if (!function_exists('table_exists')) {
        return $empty;
    }
    try {
        $origin = function_exists('bakery_sfb_ops_origin_clause') ? bakery_sfb_ops_origin_clause('c', $db) : '';
        $stops = bakery_operating_load_stops($db, $date, $yesterday, $origin);
        $reconciled = bakery_operating_reconciled_drivers($db, $date);
        $counted = bakery_operating_count_stops($stops, $date, $yesterday, $date < $today, $reconciled);
        $unassigned = bakery_operating_load_unassigned($db, $date, $origin);
        $standing = bakery_operating_standing_without_order($db, $date, $origin);
        return array_replace($empty, $counted, [
            'available' => true,
            'unassigned_stops' => $unassigned['count'],
            'unassigned_order_ids' => $unassigned['ids'],
            'unassigned_by_zone' => $unassigned['by_zone'],
            'standing_without_order' => $standing,
        ]);
    } catch (Throwable $e) {
        error_log('operating today: ' . $e->getMessage());
        return $empty;
    }
}

/**
 * @return array<string,mixed>
 */
function bakery_operating_today_shell(string $date, string $today, string $yesterday, bool $available): array
{
    return [
        'available' => $available,
        'timezone' => bakery_operating_timezone()->getName(),
        'today' => $today,
        'date' => $date,
        'yesterday' => $yesterday,
        'day_over' => $date < $today,
        'stops' => [
            'total' => 0,
            'closed' => 0,
            'open' => 0,
            'not_delivered' => 0,
            'delivered' => 0,
            'failed' => 0,
            'missed' => 0,
        ],
        'by_driver' => [],
        'route_finished' => [],
        'unassigned_stops' => 0,
        'unassigned_order_ids' => [],
        'unassigned_by_zone' => [],
        'standing_without_order' => 0,
        'yesterday_unclosed' => ['total' => 0, 'by_driver' => []],
    ];
}

/**
 * @return list<array<string,mixed>>
 */
function bakery_operating_load_stops(PDO $db, string $date, string $yesterday, string $origin): array
{
    if (!table_exists($db, 'daily_order_assignments') || !table_exists($db, 'daily_orders') || !table_exists($db, 'customers')) {
        return [];
    }
    $sql = "SELECT doa.id AS assignment_id, doa.driver_id, doa.delivery_date,
                   COALESCE(doa.delivery_status, 'pending') AS delivery_status,
                   COALESCE(d.name, '') AS driver_name
            FROM daily_order_assignments doa
            JOIN daily_orders do ON do.id = doa.daily_order_id AND do.order_date = doa.delivery_date
            JOIN customers c ON c.id = do.customer_id
            LEFT JOIN drivers d ON d.id = doa.driver_id
            WHERE doa.delivery_date IN (?, ?)
              AND COALESCE(doa.delivery_status, 'pending') <> 'cancelled'
              {$origin}";
    $stmt = $db->prepare($sql);
    $stmt->execute([$date, $yesterday]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return is_array($rows) ? $rows : [];
}

/**
 * @return array<int,bool>
 */
function bakery_operating_reconciled_drivers(PDO $db, string $date): array
{
    if (!table_exists($db, 'driver_loads')) {
        return [];
    }
    $stmt = $db->prepare("SELECT driver_id FROM driver_loads WHERE delivery_date = ? AND status = 'reconciled'");
    $stmt->execute([$date]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)($row['driver_id'] ?? 0);
        if ($id > 0) {
            $out[$id] = true;
        }
    }
    return $out;
}

/**
 * @param list<array<string,mixed>> $rows
 * @param array<int,bool> $reconciled
 * @return array<string,mixed>
 */
function bakery_operating_count_stops(array $rows, string $date, string $yesterday, bool $dayOver, array $reconciled): array
{
    $byDriver = [];
    $yesterdayOpen = [];
    foreach ($rows as $row) {
        $driverId = (int)($row['driver_id'] ?? 0);
        $when = (string)($row['delivery_date'] ?? '');
        $status = (string)($row['delivery_status'] ?? 'pending');
        $name = trim((string)($row['driver_name'] ?? ''));
        if ($when === $yesterday) {
            if (bakery_operating_classify_stop($status, false, false) !== 'open') {
                continue;
            }
            if (!isset($yesterdayOpen[$driverId])) {
                $yesterdayOpen[$driverId] = ['driver_id' => $driverId, 'name' => $name, 'count' => 0];
            }
            if ($name !== '') {
                $yesterdayOpen[$driverId]['name'] = $name;
            }
            $yesterdayOpen[$driverId]['count']++;
            continue;
        }
        if ($when !== $date) {
            continue;
        }
        if (!isset($byDriver[$driverId])) {
            $byDriver[$driverId] = ['driver_id' => $driverId, 'name' => $name, 'statuses' => []];
        }
        if ($name !== '') {
            $byDriver[$driverId]['name'] = $name;
        }
        $byDriver[$driverId]['statuses'][] = $status;
    }

    $totals = ['total' => 0, 'closed' => 0, 'open' => 0, 'not_delivered' => 0, 'delivered' => 0, 'failed' => 0, 'missed' => 0];
    $finished = [];
    $drivers = [];
    foreach ($byDriver as $driverId => $info) {
        $routeFinished = bakery_operating_route_is_finished($info['statuses'], !empty($reconciled[$driverId]));
        if ($routeFinished) {
            $finished[$driverId] = true;
        }
        $row = [
            'driver_id' => $driverId,
            'name' => (string)$info['name'],
            'total' => 0,
            'delivered' => 0,
            'failed' => 0,
            'open' => 0,
            'missed' => 0,
            'not_delivered' => 0,
        ];
        foreach ($info['statuses'] as $status) {
            $bucket = bakery_operating_classify_stop((string)$status, $routeFinished, $dayOver);
            if ($bucket === 'cancelled') {
                continue;
            }
            $row['total']++;
            $totals['total']++;
            if ($bucket === 'delivered') {
                $row['delivered']++;
                $totals['delivered']++;
            } elseif ($bucket === 'missed') {
                $row['missed']++;
                $row['not_delivered']++;
                $totals['missed']++;
                $totals['not_delivered']++;
                if (strtolower((string)$status) === 'failed') {
                    $row['failed']++;
                    $totals['failed']++;
                }
            } else {
                $row['open']++;
                $row['not_delivered']++;
                $totals['open']++;
                $totals['not_delivered']++;
            }
        }
        $row['closed'] = $row['delivered'] + $row['failed'];
        $drivers[] = $row;
    }
    $totals['closed'] = $totals['delivered'] + $totals['failed'];
    usort($drivers, static function (array $a, array $b): int {
        return strcasecmp((string)$a['name'], (string)$b['name']);
    });
    $yesterdayRows = array_values($yesterdayOpen);
    usort($yesterdayRows, static function (array $a, array $b): int {
        $byCount = (int)$b['count'] <=> (int)$a['count'];
        return $byCount !== 0 ? $byCount : strcasecmp((string)$a['name'], (string)$b['name']);
    });
    $yesterdayTotal = 0;
    foreach ($yesterdayRows as $row) {
        $yesterdayTotal += (int)$row['count'];
    }
    return [
        'day_over' => $dayOver,
        'stops' => $totals,
        'by_driver' => $drivers,
        'route_finished' => $finished,
        'yesterday_unclosed' => ['total' => $yesterdayTotal, 'by_driver' => $yesterdayRows],
    ];
}

/**
 * @return array{count:int,ids:list<int>,by_zone:array<string,list<array<string,mixed>>>}
 */
function bakery_operating_load_unassigned(PDO $db, string $date, string $origin): array
{
    $empty = ['count' => 0, 'ids' => [], 'by_zone' => []];
    if (!table_exists($db, 'daily_orders') || !table_exists($db, 'daily_order_items') || !table_exists($db, 'customers')) {
        return $empty;
    }
    $goodsSql = bakery_order_goods_only_sql($db, 'doi');
    $sql = "SELECT do.id AS daily_order_id, c.name AS customer_name,
                   COALESCE(NULLIF(c.zone, ''), 'Unzoned') AS zone
            FROM daily_orders do
            JOIN customers c ON c.id = do.customer_id
            WHERE do.order_date = ?
              {$origin}
              AND EXISTS (
                  SELECT 1 FROM daily_order_items doi
                  WHERE doi.daily_order_id = do.id AND doi.quantity > 0{$goodsSql}
              )
              AND NOT EXISTS (
                  SELECT 1 FROM daily_order_assignments doa
                  WHERE doa.daily_order_id = do.id
                    AND doa.delivery_date = do.order_date
                    AND COALESCE(doa.delivery_status, 'pending') <> 'cancelled'
              )
            ORDER BY zone, c.name";
    $stmt = $db->prepare($sql);
    $stmt->execute([$date]);
    $ids = [];
    $byZone = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)($row['daily_order_id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $ids[] = $id;
        $zone = (string)($row['zone'] ?? 'Unzoned');
        $byZone[$zone][] = [
            'daily_order_id' => $id,
            'customer_name' => (string)($row['customer_name'] ?? ''),
            'zone' => $zone,
        ];
    }
    return ['count' => count($ids), 'ids' => $ids, 'by_zone' => $byZone];
}

/**
 * The SQL groups blank zones under the literal 'Unzoned'. Translate it only on screen.
 */
function bakery_operating_zone_label(string $zone): string
{
    $zone = trim($zone);
    if ($zone === '' || strcasecmp($zone, 'Unzoned') === 0) {
        return bakery_t('driver.no_zone');
    }
    return $zone;
}

function bakery_operating_standing_without_order(PDO $db, string $date, string $origin): int
{
    if (!table_exists($db, 'standing_orders') || !table_exists($db, 'customers') || !function_exists('bakery_standing_day_in_clause')) {
        return 0;
    }
    $day = bakery_standing_day_in_clause(bakery_standing_day_from_date($date));
    $sql = "SELECT COUNT(DISTINCT so.customer_id)
            FROM standing_orders so
            JOIN customers c ON c.id = so.customer_id AND c.is_active = 1
            WHERE so.quantity > 0
              {$origin}
              AND so.day_of_week {$day['sql']}
              AND NOT EXISTS (
                  SELECT 1 FROM daily_orders do
                  WHERE do.customer_id = so.customer_id AND do.order_date = ?
              )";
    $stmt = $db->prepare($sql);
    $stmt->execute(array_merge($day['values'], [$date]));
    return (int)$stmt->fetchColumn();
}

function bakery_operating_stops_no_driver_text(int $count): string
{
    $key = $count === 1 ? 'ops.today.stops_no_driver_one' : 'ops.today.stops_no_driver_many';
    return bakery_operating_with_count($key, $count);
}

function bakery_operating_standing_text(int $count): string
{
    $key = $count === 1 ? 'ops.today.standing_no_order_one' : 'ops.today.standing_no_order_many';
    return bakery_operating_with_count($key, $count);
}

/**
 * Until the language files gain the key, bakery_t returns the key and drops
 * :count. Keep the number on screen either way.
 */
function bakery_operating_with_count(string $key, int $count): string
{
    $text = bakery_t($key, ['count' => (string)$count]);
    if (strpos($text, (string)$count) === false) {
        return $count . ' ' . $text;
    }
    return $text;
}

/**
 * @param list<array{name?:string,count?:int}> $byDriver
 */
function bakery_operating_driver_counts_text(array $byDriver, int $limit = 4): string
{
    $parts = [];
    $shown = 0;
    foreach ($byDriver as $row) {
        if ($shown >= $limit) {
            $parts[] = '...';
            break;
        }
        $name = trim((string)($row['name'] ?? ''));
        if ($name === '') {
            $name = '#' . (int)($row['driver_id'] ?? 0);
        }
        $parts[] = $name . ' ' . (int)($row['count'] ?? 0);
        $shown++;
    }
    return implode(', ', $parts);
}

function bakery_operating_yesterday_text(array $summary): string
{
    $block = is_array($summary['yesterday_unclosed'] ?? null) ? $summary['yesterday_unclosed'] : [];
    $drivers = bakery_operating_driver_counts_text(is_array($block['by_driver'] ?? null) ? $block['by_driver'] : []);
    $total = (int)($block['total'] ?? 0);
    $key = $total === 1 ? 'ops.today.yesterday_unclosed_one' : 'ops.today.yesterday_unclosed_many';
    // The catalog strings carry "(:drivers)". Fill it, or drop it when there is no list.
    $text = bakery_t($key);
    if ($drivers === '') {
        $text = trim(str_replace(['(:drivers)', ':drivers'], '', $text));
    }
    $hasToken = strpos($text, ':drivers') !== false;
    $text = str_replace([':count', ':drivers'], [(string)$total, $drivers], $text);
    if (strpos($text, (string)$total) === false) {
        $text = $total . ' ' . $text;
    }
    if ($drivers !== '' && !$hasToken) {
        $text .= ' (' . $drivers . ')';
    }
    return $text;
}

function bakery_operating_h(string $value): string
{
    return bakery_ui_h($value);
}

/**
 * False only when an administrator's focused mode would refuse this link.
 */
function bakery_operating_link_ok(string $href): bool
{
    return !function_exists('bakery_admin_workspace_mode_allows_href')
        || bakery_admin_workspace_mode_allows_href($href);
}

/**
 * Shared lines. The data attributes are the counts the three screens agree on.
 *
 * @param list<array<string,mixed>> $quiet Demoted alarms, titles only.
 */
function bakery_operating_today_summary_html(array $summary, array $quiet = [], bool $showUnassigned = true): string
{
    if (empty($summary['available'])) {
        return '';
    }
    $stops = is_array($summary['stops'] ?? null) ? $summary['stops'] : [];
    $yesterday = is_array($summary['yesterday_unclosed'] ?? null) ? $summary['yesterday_unclosed'] : [];
    $base = defined('BASE_URL') ? BASE_URL : '';
    $date = (string)($summary['date'] ?? '');
    $attrs = sprintf(
        'data-operating-date="%s" data-stops-total="%d" data-stops-closed="%d" data-stops-open="%d" data-stops-not-delivered="%d" data-stops-missed="%d" data-unassigned="%d" data-standing-no-order="%d" data-yesterday-unclosed="%d"',
        bakery_operating_h($date),
        (int)($stops['total'] ?? 0),
        (int)($stops['closed'] ?? 0),
        (int)($stops['open'] ?? 0),
        (int)($stops['not_delivered'] ?? 0),
        (int)($stops['missed'] ?? 0),
        (int)($summary['unassigned_stops'] ?? 0),
        (int)($summary['standing_without_order'] ?? 0),
        (int)($yesterday['total'] ?? 0)
    );
    $html = '<section class="ops-today" ' . $attrs . '>';
    $unassigned = (int)($summary['unassigned_stops'] ?? 0);
    if ($showUnassigned && $unassigned > 0) {
        $href = $base . 'driver_assignment.php?date=' . rawurlencode($date) . '&filter=unassigned';
        $text = bakery_operating_h(bakery_operating_stops_no_driver_text($unassigned));
        // A focused admin mode that refuses Driver Assignment keeps the count, not the link (F04).
        $html .= '<div class="sf-alert sf-alert--error" role="status">'
            . (bakery_operating_link_ok($href)
                ? '<a class="sf-btn" href="' . bakery_operating_h($href) . '">' . $text . '</a>'
                : '<strong>' . $text . '</strong>')
            . '</div>';
    }
    $standing = (int)($summary['standing_without_order'] ?? 0);
    if ($standing > 0) {
        $html .= '<p>' . bakery_operating_h(bakery_operating_standing_text($standing)) . '</p>';
    }
    if ((string)($summary['date'] ?? '') === (string)($summary['today'] ?? '') && (int)($yesterday['total'] ?? 0) > 0) {
        $href = $base . 'manager.php?date=' . rawurlencode((string)($summary['yesterday'] ?? '')) . '&view=missed';
        $html .= '<p><a class="sf-btn sf-btn--outline" href="' . bakery_operating_h($href) . '">'
            . bakery_operating_h(bakery_operating_yesterday_text($summary))
            . '</a></p>';
    }
    $html .= bakery_operating_not_tracked_html($quiet);
    $html .= '</section>';
    return $html;
}

/**
 * @param list<array<string,mixed>> $quiet
 */
function bakery_operating_not_tracked_html(array $quiet): string
{
    $titles = [];
    foreach ($quiet as $ex) {
        if (!is_array($ex)) {
            continue;
        }
        $title = trim((string)($ex['title'] ?? ''));
        if ($title !== '' && !in_array($title, $titles, true)) {
            $titles[] = $title;
        }
    }
    if ($titles === []) {
        return '';
    }
    $line = bakery_t('ux.manager.untracked_group', ['n' => (string)count($titles)]) . ' ' . implode(', ', $titles);
    return '<p class="sf-alert sf-alert--info">' . bakery_operating_h($line) . '</p>';
}

/**
 * Red alarms stay red. Steps nobody records become the quiet list.
 * Unassigned stops keep one sentence and the shared count.
 *
 * @param list<array<string,mixed>> $exceptions
 * @return array{red:list<array<string,mixed>>,quiet:list<array<string,mixed>>}
 */
function bakery_operating_split_alarms(PDO $db, array $exceptions, array $summary): array
{
    $recording = ['production' => 'unavailable'];
    try {
        $recording = bakery_operating_recording($db, (string)($summary['date'] ?? ''));
    } catch (Throwable $e) {
        error_log('operating alarm recording: ' . $e->getMessage());
    }
    $quietTypes = bakery_operating_floor_untracked_types();
    if (($recording['production'] ?? '') !== 'recorded') {
        $quietTypes[] = 'production_fg_shortfall';
    }
    $red = [];
    $quiet = [];
    foreach ($exceptions as $ex) {
        if (!is_array($ex)) {
            continue;
        }
        $type = (string)($ex['type'] ?? '');
        if ($type === 'delivery_unassigned' && !empty($summary['available'])) {
            $count = (int)($summary['unassigned_stops'] ?? 0);
            if ($count <= 0) {
                continue;
            }
            $text = bakery_operating_stops_no_driver_text($count);
            $ex['count'] = $count;
            $ex['title'] = $text;
            $ex['detail'] = '';
            $ex['severity'] = 'critical';
            $red[] = $ex;
            continue;
        }
        if (in_array($type, $quietTypes, true)) {
            $quiet[] = $ex;
            continue;
        }
        $red[] = $ex;
    }
    return ['red' => $red, 'quiet' => $quiet];
}

/**
 * Stage strip on the Dashboard. Delivery uses this summary. Production,
 * loads, and invoicing leave the red state when that step is not recorded.
 *
 * @param list<array<string,mixed>> $stages
 * @return list<array<string,mixed>>
 */
function bakery_operating_quiet_stages(array $stages, array $summary, array $recording): array
{
    foreach ($stages as &$stage) {
        if (!is_array($stage)) {
            continue;
        }
        $key = (string)($stage['key'] ?? '');
        if ($key === 'delivery' && !empty($summary['available'])) {
            $stage = bakery_operating_delivery_stage($stage, $summary);
            continue;
        }
        if ($key === 'production' && ($recording['production'] ?? '') !== 'recorded' && ($stage['state'] ?? '') === 'attention') {
            $stage['state'] = 'ok';
            $stage['summary'] = bakery_t('ux.manager.production_not_recorded');
            continue;
        }
        if ($key === 'pack' && ($recording['production'] ?? '') !== 'recorded' && ($recording['pack'] ?? '') !== 'recorded' && ($stage['state'] ?? '') === 'attention') {
            $stage['state'] = 'ok';
            $stage['summary'] = bakery_t('ux.manager.pack_not_recorded');
            continue;
        }
        if ($key === 'load' && ($stage['state'] ?? '') === 'attention') {
            $stage['state'] = 'ok';
            $stage['summary'] = bakery_t('ux.manager.loads_not_recorded');
            continue;
        }
        if ($key === 'invoice' && ($stage['state'] ?? '') === 'attention') {
            $stage['state'] = 'ok';
            $stage['summary'] = bakery_t('ux.manager.untracked_group', ['n' => 1]);
        }
    }
    unset($stage);
    return $stages;
}

/**
 * @param array<string,mixed> $stage
 * @param array<string,mixed> $summary
 * @return array<string,mixed>
 */
function bakery_operating_delivery_stage(array $stage, array $summary): array
{
    $stops = is_array($summary['stops'] ?? null) ? $summary['stops'] : [];
    $unassigned = (int)($summary['unassigned_stops'] ?? 0);
    $missed = (int)($stops['missed'] ?? 0);
    $open = (int)($stops['open'] ?? 0);
    $delivered = (int)($stops['delivered'] ?? 0);
    $parts = [];
    if ($unassigned > 0) {
        $parts[] = bakery_operating_stops_no_driver_text($unassigned);
    }
    if ($missed > 0) {
        $parts[] = bakery_t('manager_phone.missed') . ' ' . number_format($missed);
    }
    if ($open > 0) {
        $parts[] = bakery_t_count('ux.cc.open_one', 'ux.cc.open_many', $open);
    }
    if ($parts === [] && $delivered > 0) {
        $parts[] = bakery_t_count('ux.cc.delivered_one', 'ux.cc.delivered_many', $delivered);
    }
    if ($parts !== []) {
        $stage['summary'] = implode(' · ', $parts);
    }
    if ($unassigned > 0 || $missed > 0) {
        $stage['state'] = 'attention';
    } elseif ($open > 0 || $delivered > 0) {
        $stage['state'] = 'ok';
    }
    return $stage;
}
