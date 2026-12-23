<?php
/**
 * Planning Console, part 3 of 16: 4.2 Loaders (read-only SQL).
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.2 Loaders (read-only SQL)
 * --------------------------------------------------------------------- */

function bakery_planning_origin(PDO $db): string
{
    return bakery_sfb_ops_origin_clause('c', $db);
}

/** L1 */
function bakery_planning_load_customers(PDO $db, string $stripFrom, string $stripTo, int $customerId = 0): array
{
    $origin = bakery_planning_origin($db);
    $zoneJoin = bakery_customer_zone_join_sql();
    $params = [];
    $sql = "SELECT c.id, c.name, c.is_active, c.deliver_after, c.deliver_by, c.zone_id,
                   (c.latitude IS NOT NULL AND c.longitude IS NOT NULL) AS has_geo,
                   COALESCE(z.name, NULLIF(c.zone, '')) AS zone_label, z.color AS zone_color
            FROM customers c
            {$zoneJoin}
            WHERE 1=1 {$origin}";
    if ($customerId > 0) {
        $sql .= ' AND c.id = ?';
        $params[] = $customerId;
    } else {
        $sql .= " AND ( (c.is_active = 1 AND (EXISTS (SELECT 1 FROM standing_orders so WHERE so.customer_id = c.id AND so.quantity > 0)
                                          OR EXISTS (SELECT 1 FROM standing_routes sr WHERE sr.customer_id = c.id)))
                     OR EXISTS (SELECT 1 FROM daily_orders o WHERE o.customer_id = c.id AND o.order_date BETWEEN ? AND ?)
                     OR (c.is_active = 0 AND EXISTS (SELECT 1 FROM standing_orders so2 WHERE so2.customer_id = c.id AND so2.quantity > 0)) )";
        $params[] = $stripFrom;
        $params[] = $stripTo;
    }
    $sql .= ' ORDER BY c.name, c.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        if (isset($out[$id])) {
            continue;
        }
        $label = trim((string)($row['zone_label'] ?? ''));
        $out[$id] = [
            'id' => $id,
            'name' => trim((string)$row['name']),
            'is_active' => (int)$row['is_active'] === 1 ? 1 : 0,
            'deliver_after' => $row['deliver_after'] !== null && $row['deliver_after'] !== '' ? (string)$row['deliver_after'] : null,
            'deliver_by' => $row['deliver_by'] !== null && $row['deliver_by'] !== '' ? (string)$row['deliver_by'] : null,
            'zone_id' => $row['zone_id'] !== null ? (int)$row['zone_id'] : null,
            'has_geo' => (int)$row['has_geo'] === 1,
            'zone_label' => $label === '' ? null : $label,
            'zone_color' => $row['zone_color'] !== null ? (string)$row['zone_color'] : null,
        ];
    }
    return array_values($out);
}

/** L3: own SELECT; bakery_get_drivers can run an ALTER. Archived drivers are kept for history names. */
function bakery_planning_load_drivers(PDO $db): array
{
    $schema = bakery_planning_schema($db);
    $archived = $schema['has_archived'] ? 'archived' : '0';
    $out = [];
    foreach ($db->query("SELECT id, name, {$archived} AS archived FROM drivers ORDER BY name, id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        $out[$id] = [
            'id' => $id,
            'name' => (string)$row['name'],
            'archived' => (int)$row['archived'] === 1,
            'palette' => bakery_planning_driver_palette($id),
        ];
    }
    return $out;
}

/** L4 */
function bakery_planning_load_standing_routes(PDO $db, int $customerId = 0): array
{
    $origin = bakery_planning_origin($db);
    $sql = "SELECT sr.id, sr.customer_id, CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END AS dow,
                   sr.driver_id, sr.route_order, c.is_active
            FROM standing_routes sr
            JOIN customers c ON c.id = sr.customer_id {$origin}";
    $params = [];
    if ($customerId > 0) {
        $sql .= ' WHERE sr.customer_id = ?';
        $params[] = $customerId;
    }
    $sql .= ' ORDER BY sr.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = [
            'id' => (int)$row['id'],
            'customer_id' => (int)$row['customer_id'],
            'dow' => bakery_planning_norm_dow($row['dow']),
            'driver_id' => (int)$row['driver_id'],
            'route_order' => $row['route_order'] !== null ? (int)$row['route_order'] : null,
            'is_active' => (int)$row['is_active'] === 1 ? 1 : 0,
        ];
    }
    return $out;
}

/** L5 */
function bakery_planning_load_standing_lines(PDO $db, int $customerId = 0, bool $withNames = false): array
{
    $origin = bakery_planning_origin($db);
    $names = $withNames ? ', p.name AS product_name' : '';
    $join = $withNames ? ' JOIN products p ON p.id = so.product_id' : '';
    $sql = "SELECT so.customer_id, CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END AS dow,
                   so.product_id, so.quantity, c.is_active{$names}
            FROM standing_orders so
            JOIN customers c ON c.id = so.customer_id {$origin}{$join}
            WHERE so.quantity > 0";
    $params = [];
    if ($customerId > 0) {
        $sql .= ' AND so.customer_id = ?';
        $params[] = $customerId;
    }
    $sql .= ' ORDER BY so.customer_id, dow, so.product_id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $line = [
            'customer_id' => (int)$row['customer_id'],
            'dow' => bakery_planning_norm_dow($row['dow']),
            'product_id' => (int)$row['product_id'],
            'quantity' => (int)$row['quantity'],
            'is_active' => (int)$row['is_active'] === 1 ? 1 : 0,
        ];
        if ($withNames) {
            $line['product_name'] = (string)($row['product_name'] ?? '');
        }
        $out[] = $line;
    }
    return $out;
}

/** Cast one L6 row to typed values. NULL stays NULL. */
function bakery_planning_normalize_order(array $row): array
{
    $intOrNull = static function ($v): ?int {
        return ($v === null || $v === '') ? null : (int)$v;
    };
    $floatOrNull = static function ($v): ?float {
        return ($v === null || $v === '') ? null : (float)$v;
    };
    $strOrNull = static function ($v): ?string {
        return ($v === null || $v === '') ? null : (string)$v;
    };
    return [
        'id' => (int)$row['id'],
        'customer_id' => (int)$row['customer_id'],
        'order_date' => (string)$row['order_date'],
        'status' => $strOrNull($row['status'] ?? null),
        'created_at' => $strOrNull($row['created_at'] ?? null),
        'standing_fill_blocked' => (int)($row['standing_fill_blocked'] ?? 0),
        'total_amount' => $floatOrNull($row['total_amount'] ?? null),
        'delivery_order_total' => $floatOrNull($row['delivery_order_total'] ?? null),
        'delivery_confirmed_at' => $strOrNull($row['delivery_confirmed_at'] ?? null),
        'delivered_pieces' => $intOrNull($row['delivered_pieces'] ?? null),
        'credits_taken_back' => $intOrNull($row['credits_taken_back'] ?? null),
        'amount_collected' => $floatOrNull($row['amount_collected'] ?? null),
        'assignment_id' => $intOrNull($row['assignment_id'] ?? null),
        'driver_id' => $intOrNull($row['driver_id'] ?? null),
        'delivery_status' => $strOrNull($row['delivery_status'] ?? null),
        'route_order' => $intOrNull($row['route_order'] ?? null),
        'pcs' => (int)($row['pcs'] ?? 0),
        'ordered_value' => round((float)($row['ordered_value'] ?? 0), 2),
        'n_lines' => (int)($row['n_lines'] ?? 0),
        'credit_lines' => (int)($row['credit_lines'] ?? 0),
        'unpriced_lines' => (int)($row['unpriced_lines'] ?? 0),
        'est_lines' => (int)($row['est_lines'] ?? 0),
        'dlv_lines' => (int)($row['dlv_lines'] ?? 0),
        'carry_id' => $intOrNull($row['carry_id'] ?? null),
        'carry_source_date' => $strOrNull($row['carry_source_date'] ?? null),
        'carry_backdated' => (int)($row['carry_backdated'] ?? 0) === 1,
        'carry_chained' => (int)($row['carry_chained'] ?? 0) === 1,
        'removal_id' => $intOrNull($row['removal_id'] ?? null),
        'removed_by_user_id' => $intOrNull($row['removed_by_user_id'] ?? null),
        'removed_by_name' => $strOrNull($row['removed_by_name'] ?? null),
        'removed_by_bot' => (int)($row['removed_by_bot'] ?? 0) === 1,
    ];
}

/** L6: the order-level model, one row per daily_orders row. */
function bakery_planning_load_orders(PDO $db, string $from, string $to, int $customerId = 0): array
{
    $s = bakery_planning_schema($db);
    $f = $s['frag'];
    $origin = bakery_planning_origin($db);
    $cidItems = $customerId > 0 ? ' AND o2.customer_id = ?' : '';
    $params = [];

    $carrySelect = 'NULL AS carry_id, NULL AS carry_source_date, 0 AS carry_backdated, 0 AS carry_chained';
    $carryJoin = '';
    if ($s['has_carry']) {
        $carrySelect = 'cf.carry_id, cf.source_date AS carry_source_date, cf.backdated AS carry_backdated, cf.chained AS carry_chained';
        $carryJoin = "LEFT JOIN (SELECT r.target_daily_order_id, MIN(r.id) AS carry_id, MIN(r.source_date) AS source_date,
                                        MAX(DATE(r.created_at) > r.target_date) AS backdated, MAX(p.id IS NOT NULL) AS chained
                                 FROM route_carry_forwards r
                                 LEFT JOIN route_carry_forwards p ON p.target_assignment_id = r.source_assignment_id
                                      AND p.status = 'active' AND p.outcome IN ('carried', 'restored')
                                 WHERE r.status = 'active' AND r.outcome IN ('carried', 'restored') AND r.target_date BETWEEN ? AND ?
                                 GROUP BY r.target_daily_order_id) cf ON cf.target_daily_order_id = o.id";
    }
    $removalSelect = 'NULL AS removal_id, NULL AS removed_by_user_id, NULL AS removed_by_name, 0 AS removed_by_bot';
    $removalJoin = '';
    if ($s['has_removals']) {
        $isBot = ($s['has_users'] && $s['has_is_bot']) ? 'COALESCE(u.is_bot, 0)' : '0';
        $userName = $s['has_users'] ? 'u.display_name' : 'NULL';
        $removalSelect = "rm.id AS removal_id, rm.removed_by_user_id, {$userName} AS removed_by_name, {$isBot} AS removed_by_bot";
        $removalJoin = "LEFT JOIN (SELECT customer_id, delivery_date, MIN(id) AS id FROM dated_route_removals
                                   WHERE delivery_date BETWEEN ? AND ? GROUP BY customer_id, delivery_date) rm1
                             ON rm1.customer_id = o.customer_id AND rm1.delivery_date = o.order_date
                        LEFT JOIN dated_route_removals rm ON rm.id = rm1.id";
        if ($s['has_users']) {
            $removalJoin .= ' LEFT JOIN users u ON u.id = rm.removed_by_user_id';
        }
    }

    $sql = "SELECT o.id, o.customer_id, o.order_date, o.status, o.created_at, {$f['fill_blocked']} AS standing_fill_blocked,
                   o.total_amount, {$f['delivery_order_total']} AS delivery_order_total, {$f['confirmed_at']} AS delivery_confirmed_at,
                   {$f['delivered_pieces']} AS delivered_pieces, {$f['credits']} AS credits_taken_back, {$f['amount_collected']} AS amount_collected,
                   a.id AS assignment_id, a.driver_id, a.delivery_status, a.route_order,
                   COALESCE(it.pcs, 0) AS pcs, COALESCE(it.ordv, 0) AS ordered_value, COALESCE(it.n_lines, 0) AS n_lines,
                   COALESCE(it.credit_lines, 0) AS credit_lines,
                   COALESCE(it.unpriced, 0) AS unpriced_lines, COALESCE(it.est_lines, 0) AS est_lines, COALESCE(it.dlv_lines, 0) AS dlv_lines,
                   {$carrySelect},
                   {$removalSelect}
            FROM daily_orders o
            JOIN customers c ON c.id = o.customer_id {$origin}
            LEFT JOIN (SELECT i.daily_order_id,
                              SUM(CASE WHEN {$f['not_credit']} THEN i.quantity ELSE 0 END) AS pcs,
                              SUM(CASE WHEN {$f['not_credit']} THEN i.quantity * COALESCE(i.unit_price, 0) ELSE 0 END) AS ordv,
                              SUM({$f['not_credit']}) AS n_lines,
                              SUM(CASE WHEN {$f['not_credit']} THEN 0 ELSE 1 END) AS credit_lines,
                              SUM(({$f['not_credit']}) AND {$f['no_charge']} = 0 AND i.quantity > 0 AND COALESCE(i.unit_price, 0) <= 0) AS unpriced,
                              SUM(({$f['not_credit']}) AND {$f['est']} = 1) AS est_lines,
                              SUM(({$f['not_credit']}) AND {$f['delivered_quantity']} IS NOT NULL) AS dlv_lines
                       FROM daily_order_items i
                       JOIN daily_orders o2 ON o2.id = i.daily_order_id
                       WHERE o2.order_date BETWEEN ? AND ?{$cidItems}
                       GROUP BY i.daily_order_id) it ON it.daily_order_id = o.id
            LEFT JOIN (SELECT daily_order_id, delivery_date, MIN(id) AS id FROM daily_order_assignments
                       WHERE COALESCE(delivery_status, 'pending') <> 'cancelled' AND delivery_date BETWEEN ? AND ?
                       GROUP BY daily_order_id, delivery_date) a1 ON a1.daily_order_id = o.id AND a1.delivery_date = o.order_date
            LEFT JOIN daily_order_assignments a ON a.id = a1.id
            {$carryJoin}
            {$removalJoin}
            WHERE o.order_date BETWEEN ? AND ?";
    $params[] = $from;
    $params[] = $to;
    if ($customerId > 0) {
        $params[] = $customerId;
    }
    $params[] = $from;
    $params[] = $to;
    if ($s['has_carry']) {
        $params[] = $from;
        $params[] = $to;
    }
    if ($s['has_removals']) {
        $params[] = $from;
        $params[] = $to;
    }
    $params[] = $from;
    $params[] = $to;
    if ($customerId > 0) {
        $sql .= ' AND o.customer_id = ?';
        $params[] = $customerId;
    }
    $sql .= ' ORDER BY o.order_date, o.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = bakery_planning_normalize_order($row);
    }
    return $out;
}

/**
 * The assignment rows Manager counts for one date: every row on that date, skipped
 * stops and carry-forward targets included. This read is Manager's list, unchanged.
 *
 * @return array<int,list<array<string,mixed>>>
 */
function bakery_planning_load_manager_stops(PDO $db, string $date): array
{
    if (!function_exists('bakery_manager_phone_driver_stops')) {
        require_once __DIR__ . '/manager_phone.php';
    }
    return bakery_manager_phone_driver_stops($db, $date);
}

/**
 * One driver's route from Manager's rows, counted the way Manager counts it: every row is a
 * stop, skipped and carried ones included. Pieces and closed come from those same rows, so
 * the three numbers on a driver card describe one set of stops. Pieces are the order's
 * non-credit pieces from L6 ($pcsByOrder); closed is delivered or confirmed, never a skipped row.
 *
 * @param array<int,list<array<string,mixed>>> $stopsByDriver
 * @param array<int,int> $pcsByOrder
 * @return array<int,array{stops:int,pcs:int,closed:int}>
 */
function bakery_planning_manager_route_load(array $stopsByDriver, array $pcsByOrder): array
{
    $out = [];
    foreach ($stopsByDriver as $driverId => $stops) {
        $load = ['stops' => 0, 'pcs' => 0, 'closed' => 0];
        foreach ($stops as $stop) {
            if (!is_array($stop)) {
                continue;
            }
            $load['stops']++;
            $load['pcs'] += (int)($pcsByOrder[(int)($stop['daily_order_id'] ?? 0)] ?? 0);
            // A skipped row was not delivered on this route, even when another driver confirmed the order.
            if ((string)($stop['delivery_status'] ?? '') !== 'cancelled' && bakery_planning_order_closed($stop)) {
                $load['closed']++;
            }
        }
        if ($load['stops'] > 0) {
            $out[(int)$driverId] = $load;
        }
    }
    return $out;
}

/** L7: non-credit lines for a date range. */
function bakery_planning_load_lines(PDO $db, string $from, string $to, int $customerId = 0, bool $withNames = false): array
{
    $s = bakery_planning_schema($db);
    $f = $s['frag'];
    $origin = bakery_planning_origin($db);
    $extra = $withNames
        ? ", p.name AS product_name, {$f['delivered_quantity']} AS delivered_quantity, {$f['est']} AS delivered_quantity_estimated"
        : '';
    $join = $withNames ? ' JOIN products p ON p.id = i.product_id' : '';
    $sql = "SELECT i.daily_order_id, i.product_id, i.quantity, i.unit_price, i.line_total, {$f['no_charge']} AS is_no_charge{$extra}
            FROM daily_order_items i
            JOIN daily_orders o ON o.id = i.daily_order_id
            JOIN customers c ON c.id = o.customer_id {$origin}{$join}
            WHERE o.order_date BETWEEN ? AND ? AND {$f['not_credit']}";
    $params = [$from, $to];
    if ($customerId > 0) {
        $sql .= ' AND o.customer_id = ?';
        $params[] = $customerId;
    }
    $sql .= ' ORDER BY i.daily_order_id, i.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $line = [
            'daily_order_id' => (int)$row['daily_order_id'],
            'product_id' => (int)$row['product_id'],
            'quantity' => (int)$row['quantity'],
            'unit_price' => $row['unit_price'] !== null ? (float)$row['unit_price'] : null,
            'line_total' => $row['line_total'] !== null ? (float)$row['line_total'] : null,
            'is_no_charge' => (int)$row['is_no_charge'] === 1,
        ];
        if ($withNames) {
            $line['product_name'] = (string)($row['product_name'] ?? '');
            $line['delivered_quantity'] = $row['delivered_quantity'] !== null ? (int)$row['delivered_quantity'] : null;
            $line['delivered_quantity_estimated'] = (int)($row['delivered_quantity_estimated'] ?? 0) === 1;
        }
        $out[] = $line;
    }
    return $out;
}

/** L8: skips, date-range pauses and week pauses that exist. */
function bakery_planning_load_absences(PDO $db, string $from, string $to, int $customerId = 0): array
{
    $s = bakery_planning_schema($db);
    $parts = [];
    $params = [];
    $cid = $customerId > 0 ? ' AND customer_id = ?' : '';
    if ($s['has_skips']) {
        $parts[] = "SELECT 'skip' AS kind, customer_id, skip_date AS d_from, skip_date AS d_to FROM customer_delivery_skips WHERE skip_date BETWEEN ? AND ?{$cid}";
        array_push($params, $from, $to);
        if ($customerId > 0) {
            $params[] = $customerId;
        }
    }
    if ($s['has_range_pauses']) {
        $parts[] = "SELECT 'range' AS kind, customer_id, pause_start AS d_from, pause_end AS d_to FROM customer_delivery_pauses WHERE pause_start <= ? AND pause_end >= ?{$cid}";
        array_push($params, $to, $from);
        if ($customerId > 0) {
            $params[] = $customerId;
        }
    }
    if ($s['has_week_pauses']) {
        $monday = bakery_planning_add_days($from, -(bakery_planning_dow($from) - 1));
        $parts[] = "SELECT 'week' AS kind, customer_id, week_start AS d_from, DATE_ADD(week_start, INTERVAL 6 DAY) AS d_to FROM standing_order_pauses WHERE week_start BETWEEN ? AND ?{$cid}";
        array_push($params, $monday, $to);
        if ($customerId > 0) {
            $params[] = $customerId;
        }
    }
    if ($parts === []) {
        return [];
    }
    $stmt = $db->prepare(implode(' UNION ALL ', $parts));
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = [
            'kind' => (string)$row['kind'],
            'customer_id' => (int)$row['customer_id'],
            'd_from' => substr((string)$row['d_from'], 0, 10),
            'd_to' => substr((string)$row['d_to'], 0, 10),
        ];
    }
    return $out;
}

/** L9: photo days keyed by customer, so a substitute driver's photos count. */
function bakery_planning_load_photo_days(PDO $db, string $from, string $to): array
{
    if (!bakery_planning_schema($db)['has_photos']) {
        return [];
    }
    $stmt = $db->prepare(
        "SELECT p.customer_id, p.delivery_date, COUNT(*) AS n, SUM(p.photo_type = 'After') AS n_after,
                SUM(p.photo_type = 'Before') AS n_before, SUM(p.photo_type IN ('After', 'Receipt')) AS n_pod,
                MAX(CASE WHEN p.photo_type = 'After' THEN p.id END) AS after_id, MAX(p.id) AS any_id,
                MIN(CASE WHEN DATE(p.created_at) = p.delivery_date THEN TIME(p.created_at) END) AS first_at
         FROM driver_photos p
         WHERE p.customer_id IS NOT NULL AND p.delivery_date BETWEEN ? AND ?
         GROUP BY p.customer_id, p.delivery_date"
    );
    $stmt->execute([$from, $to]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['customer_id']][(string)$row['delivery_date']] = [
            'n' => (int)$row['n'],
            'n_after' => (int)$row['n_after'],
            'n_before' => (int)$row['n_before'],
            'n_pod' => (int)$row['n_pod'],
            'after_id' => $row['after_id'] !== null ? (int)$row['after_id'] : null,
            'any_id' => $row['any_id'] !== null ? (int)$row['any_id'] : null,
            'first_at' => $row['first_at'] !== null ? (string)$row['first_at'] : null,
        ];
    }
    return $out;
}

/** L10: drawer photos. Never constructs PhotoHandler (it mkdirs). */
function bakery_planning_load_drawer_photos(PDO $db, int $customerId, array $dates): array
{
    $dates = array_values(array_unique(array_filter(array_map('strval', $dates), static function ($d) {
        return bakery_planning_valid_ymd($d) !== null;
    })));
    if ($customerId <= 0 || $dates === [] || !bakery_planning_schema($db)['has_photos']) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($dates), '?'));
    $stmt = $db->prepare(
        "SELECT p.id, p.driver_id, p.customer_id, p.delivery_date, p.photo_type, p.filename, p.original_filename,
                p.file_path, p.created_at
         FROM driver_photos p WHERE p.customer_id = ? AND p.delivery_date IN ({$marks}) ORDER BY p.created_at, p.id"
    );
    $stmt->execute(array_merge([$customerId], $dates));
    $base = defined('BASE_URL') ? (string)BASE_URL : '';
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        $row['id'] = $id;
        $row['credited_driver_id'] = bakery_driver_photo_credited_driver_id($row);
        $row['thumb'] = $base . 'driver_photo.php?id=' . $id . '&size=thumb';
        $row['full'] = $base . 'driver_photo.php?id=' . $id;
        $out[(string)$row['delivery_date']][] = $row;
    }
    return $out;
}

/**
 * L11: product names with their dough type and product line (names only, never a price).
 * Line sort order puts Pan Dulce, Sour Flour and the rest in the bakery's own order.
 *
 * With $withYields (the kitchen lens) the batch yield rides on the same read (a LEFT JOIN on
 * product_pack_yields), so a piece count can be said in the kitchen's own unit without
 * another query. Other lenses and the drawer leave yield null.
 *
 * @return array<int,array{id:int,name:string,dough_id:?int,dough:string,line_id:?int,line:string,line_sort:int,family:string,
 *   yield:?array{unit:string,per_input:?float,trays_per_gallon:?float,per_tray:?int}}>
 */
function bakery_planning_load_product_meta(PDO $db, bool $withYields = false): array
{
    $s = bakery_planning_schema_lens($db);
    $withY = $withYields && bakery_planning_schema_kitchen($db)['has_pack_yields'];
    $withLines = $s['has_dough'] && $s['has_product_lines'];
    $doughSel = $s['has_dough'] ? 'p.dough_type_id AS dough_id, dt.name AS dough' : 'NULL AS dough_id, NULL AS dough';
    $doughJoin = $s['has_dough'] ? ' LEFT JOIN dough_types dt ON dt.id = p.dough_type_id' : '';
    $lineSel = $withLines ? 'pl.id AS line_id, pl.name AS line, pl.sort_order AS line_sort' : 'NULL AS line_id, NULL AS line, NULL AS line_sort';
    $lineJoin = $withLines ? ' LEFT JOIN product_lines pl ON pl.id = dt.product_line_id' : '';
    $yieldSel = $withY
        ? ', y.input_unit AS y_unit, y.pieces_per_input AS y_per_input, y.trays_per_gallon AS y_tpg, y.pieces_per_tray AS y_per_tray'
        : '';
    $yieldJoin = $withY ? ' LEFT JOIN product_pack_yields y ON y.product_id = p.id' : '';
    $rows = $db->query("SELECT p.id, p.name, {$doughSel}, {$lineSel}{$yieldSel} FROM products p{$doughJoin}{$lineJoin}{$yieldJoin} ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) {
        $line = trim((string)($row['line'] ?? ''));
        $yield = null;
        if (isset($row['y_unit']) && trim((string)$row['y_unit']) !== '') {
            $yield = [
                'unit' => strtolower(trim((string)$row['y_unit'])),
                'per_input' => $row['y_per_input'] !== null ? (float)$row['y_per_input'] : null,
                'trays_per_gallon' => $row['y_tpg'] !== null ? (float)$row['y_tpg'] : null,
                'per_tray' => $row['y_per_tray'] !== null ? (int)$row['y_per_tray'] : null,
            ];
        }
        $out[(int)$row['id']] = [
            'id' => (int)$row['id'],
            'name' => trim((string)$row['name']),
            'dough_id' => $row['dough_id'] !== null ? (int)$row['dough_id'] : null,
            'dough' => trim((string)($row['dough'] ?? '')),
            'line_id' => $row['line_id'] !== null ? (int)$row['line_id'] : null,
            'line' => $line,
            'line_sort' => $row['line_sort'] !== null ? (int)$row['line_sort'] : 999,
            'family' => bakery_production_cadence_family($line),
            'yield' => $yield,
        ];
    }
    return $out;
}

/**
 * L12: the last stored unit price per customer and product, from lines dated before $before.
 * Forecast money ("≈$") multiplies standing pieces by this. Never the catalog price.
 *
 * @return array<int,array<int,float>> [customer_id][product_id] => unit price
 */
function bakery_planning_load_last_prices(PDO $db, string $from, string $before): array
{
    $s = bakery_planning_schema($db);
    $f = $s['frag'];
    $origin = bakery_planning_origin($db);
    $stmt = $db->prepare(
        "SELECT o.customer_id, i.product_id,
                SUBSTRING_INDEX(GROUP_CONCAT(i.unit_price ORDER BY o.order_date DESC, i.id DESC), ',', 1) AS last_price
         FROM daily_order_items i
         JOIN daily_orders o ON o.id = i.daily_order_id
         JOIN customers c ON c.id = o.customer_id {$origin}
         WHERE o.order_date BETWEEN ? AND ? AND {$f['not_credit']} AND {$f['no_charge']} = 0
           AND i.quantity > 0 AND COALESCE(i.unit_price, 0) > 0
         GROUP BY o.customer_id, i.product_id"
    );
    $stmt->execute([$from, bakery_planning_add_days($before, -1)]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['customer_id']][(int)$row['product_id']] = round((float)$row['last_price'], 4);
    }
    return $out;
}

/**
 * L13: pieces per delivery date and product line for the results lens. Carry targets and
 * store credit are left out. One grouped read, never one per day.
 *
 * @return array<string,array<string,int>> [Y-m-d][line name] => pieces
 */
function bakery_planning_load_line_trend(PDO $db, string $from, string $to): array
{
    $s = bakery_planning_schema_lens($db);
    $core = bakery_planning_schema($db);
    $f = $core['frag'];
    $origin = bakery_planning_origin($db);
    $withLines = $s['has_dough'] && $s['has_product_lines'];
    $lineName = $withLines ? "COALESCE(pl.name, '')" : "''";
    $joins = $s['has_dough'] ? ' LEFT JOIN dough_types dt ON dt.id = p.dough_type_id' : '';
    if ($withLines) {
        $joins .= ' LEFT JOIN product_lines pl ON pl.id = dt.product_line_id';
    }
    $carry = $core['has_carry']
        ? " AND NOT EXISTS (SELECT 1 FROM route_carry_forwards r WHERE r.target_date = o.order_date AND r.customer_id = o.customer_id
                AND r.target_daily_order_id = o.id AND r.status = 'active' AND r.outcome IN ('carried', 'restored'))"
        : '';
    $stmt = $db->prepare(
        "SELECT o.order_date AS d, {$lineName} AS line, SUM(i.quantity) AS pcs
         FROM daily_order_items i
         JOIN daily_orders o ON o.id = i.daily_order_id
         JOIN customers c ON c.id = o.customer_id {$origin}
         JOIN products p ON p.id = i.product_id{$joins}
         WHERE o.order_date BETWEEN ? AND ? AND {$f['not_credit']} AND i.quantity > 0{$carry}
         GROUP BY o.order_date, line"
    );
    $stmt->execute([$from, $to]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(string)$row['d']][trim((string)$row['line'])] = (int)$row['pcs'];
    }
    return $out;
}

/**
 * L14: what the kitchen recorded per delivery date: the committed plan, and made, counted
 * and loaded sums. A date with nothing recorded stays null, never 0. Also the kitchen list
 * (the Production Center targets in production_plan_items, in pieces) per delivery date and
 * product from $listFrom: a product with no row is not on the list, never 0. The commits and
 * the list are one read (UNION ALL), the inventory sums a second.
 *
 * @return array{records:array<string,array{committed_at:?string,committed_units:?int,made:?int,counted:?int,loaded:?int}>,
 *   list:array<string,array<int,array{qty:int,at:?string}>>}
 */
function bakery_planning_load_kitchen_records(PDO $db, string $from, string $to, ?string $listFrom = null): array
{
    $s = bakery_planning_schema_lens($db);
    $k = bakery_planning_schema_kitchen($db);
    $out = [];
    $list = [];
    $blank = ['committed_at' => null, 'committed_units' => null, 'made' => null, 'counted' => null, 'loaded' => null];
    $listFrom = ($listFrom !== null && $listFrom < $from) ? $listFrom : $from;
    $parts = [];
    $params = [];
    if ($s['has_plan_commits']) {
        $parts[] = "SELECT 'c' AS k, delivery_date, NULL AS product_id, committed_at AS at, units_count AS qty
             FROM production_plan_commits WHERE delivery_date BETWEEN ? AND ?";
        array_push($params, $from, $to);
    }
    if ($k['has_plan_items']) {
        $at = $k['has_plan_items_at'] ? 'updated_at' : 'NULL';
        $parts[] = "SELECT 'p' AS k, delivery_date, product_id, {$at} AS at, planned_quantity AS qty
             FROM production_plan_items WHERE delivery_date BETWEEN ? AND ? AND planned_quantity >= 0";
        array_push($params, $listFrom, $to);
    }
    if ($parts !== []) {
        $stmt = $db->prepare(implode(' UNION ALL ', $parts));
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $d = (string)$row['delivery_date'];
            if ((string)$row['k'] === 'p') {
                $list[$d][(int)$row['product_id']] = [
                    'qty' => max(0, (int)$row['qty']),
                    'at' => $row['at'] !== null ? (string)$row['at'] : null,
                ];
                continue;
            }
            $out[$d] = $out[$d] ?? $blank;
            $out[$d]['committed_at'] = $row['at'] !== null ? (string)$row['at'] : null;
            $out[$d]['committed_units'] = $row['qty'] !== null ? (int)$row['qty'] : null;
        }
    }
    if ($s['has_inventory_days']) {
        $stmt = $db->prepare(
            'SELECT delivery_date, SUM(GREATEST(COALESCE(produced_quantity, 0), 0)) AS made,
                    SUM(GREATEST(COALESCE(counted_quantity, 0), 0)) AS counted, SUM(GREATEST(COALESCE(loaded_quantity, 0), 0)) AS loaded,
                    SUM(produced_quantity IS NOT NULL AND produced_quantity > 0) AS made_n,
                    SUM(counted_quantity IS NOT NULL AND counted_quantity > 0) AS counted_n,
                    SUM(loaded_quantity IS NOT NULL AND loaded_quantity > 0) AS loaded_n
             FROM product_inventory_days WHERE delivery_date BETWEEN ? AND ? GROUP BY delivery_date'
        );
        $stmt->execute([$from, $to]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $d = (string)$row['delivery_date'];
            $out[$d] = $out[$d] ?? $blank;
            $out[$d]['made'] = (int)$row['made_n'] > 0 ? (int)$row['made'] : null;
            $out[$d]['counted'] = (int)$row['counted_n'] > 0 ? (int)$row['counted'] : null;
            $out[$d]['loaded'] = (int)$row['loaded_n'] > 0 ? (int)$row['loaded'] : null;
        }
    }
    ksort($list);
    return ['records' => $out, 'list' => $list];
}

