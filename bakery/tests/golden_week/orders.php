<?php
function gw_demand(PDO $db, array $f, string $date, array $day, string $stage): array
{
    $lines = bakery_operating_demand_lines($db, $date);
    $byStore = [];
    foreach ($lines as $line) {
        $n = gw_named($f['stores'], (int)$line['customer_id']);
        $pid = (int)$line['product_id'];
        $byStore[$n][$pid] = ($byStore[$n][$pid] ?? 0) + (int)$line['quantity'];
        if ($stage !== 'forecast') {
            gw_check("$date store $n $stage dated source", 'daily', $line['source']);
        }
    }
    foreach ($f['stores'] as $n => $cid) {
        gw_products("$date store $n $stage demand", $f, $day['orders'][$n] ?? [], $byStore[$n] ?? []);
    }
    $daily = bakery_daily_run_required_products($db, $date, bakery_standing_day_from_date($date));
    gw_products("$date Daily Run $stage", $f, $day['goods'], $daily['by_product']);
    gw_check("$date all stores $stage pieces", array_sum($day['goods']), $daily['required_units']);
    return $lines;
}

function gw_generate(PDO $db, array $f, string $date, array $day, array $expected): array
{
    // On the first read only the exceptions have orders. Check the standing peers too.
    gw_demand($db, $f, $date, $day, 'forecast');
    bakery_generate_daily_orders_from_standing($db, $date);
    if ($date === '2025-12-24') {
        $zero = gw_rows($db, 'SELECT o.id, a.driver_id FROM daily_orders o LEFT JOIN daily_order_assignments a
            ON a.daily_order_id = o.id WHERE o.customer_id = ? AND o.order_date = ?', [$f['stores'][3], $date]);
        gw_check("$date store 3 dated order count", 1, count($zero));
        $oid = (int)$zero[0]['id'];
        $zeroGoods = gw_goods(gw_items($db, $oid));
        gw_check("$date store 3 oreja line preserved", [$f['products']['oreja']], array_keys($zeroGoods));
        $pieces = array_sum($zeroGoods);
        gw_check("$date store 3 orejas and stops after first generation", [0, 0],
            [$pieces, (int)isset($zero[0]['driver_id'])], 'GW-1');
        // Exercise the dispatcher's explicit one-day removal if generation put it back.
        // Keep testing the rest of the week even on a build with this defect.
        if (isset($zero[0]['driver_id'])) {
            bakery_driver_remove_assignment($db, $oid, $f['drivers'][1], $date);
        }
        if ($pieces > 0) {
            bakery_demand_set_dated_quantity($db, $f['stores'][3], $date, $f['products']['oreja'], 0);
        }
    }

    $first = gw_generated_orders($db, $f, $date, $day, $expected);
    if ($date === '2025-12-24') {
        gw_check("$date driver 3 pending stops before archive", 3,
            bakery_driver_dated_stop_count($db, $f['drivers'][3], $date));
        $db->prepare('UPDATE drivers SET archived = 1, archived_at = NOW() WHERE id = ?')
            ->execute([$f['drivers'][3]]);
    }
    if ($date === '2025-12-24' || $date === '2025-12-25') {
        gw_cover_archived_driver($db, $f, $date);
    }
    $routes = gw_routes($db, $f, $date, $day);
    $again = bakery_generate_daily_orders_from_standing($db, $date);
    gw_check("$date all stores new orders on repeat", 0, $again['orders_created']);
    gw_check("$date all stores new lines on repeat", 0, $again['items_created']);
    gw_check("$date all stores order IDs on repeat", $first, gw_generated_orders($db, $f, $date, $day, $expected));
    $confirmed = bakery_demand_confirmation_confirm($db, $date, $f['manager']);
    gw_check("$date all stores confirmed pieces", array_sum($day['goods']), $confirmed['units_count']);
    gw_check("$date all stores routes on repeat", $routes, gw_routes($db, $f, $date, $day));

    if ($date === '2025-12-25') {
        // From Friday onward the manager changes the recurring driver too.
        foreach ([5 => [9, 10, 11], 6 => [11], 7 => [11]] as $weekday => $stores) {
            foreach ($stores as $n) {
                bakery_standing_route_save($db, $f['stores'][$n], $f['drivers'][1], $weekday);
            }
        }
    }
    return $routes;
}

function gw_generated_orders(PDO $db, array $f, string $date, array $day, array $expected): array
{
    $ids = [];
    $value = 0;
    foreach (gw_order_rows($db, $date) as $row) {
        $n = gw_named($f['stores'], (int)$row['customer_id']);
        gw_check("$date store $n duplicate order or assignment", false, isset($ids[$n]));
        $ids[$n] = (int)$row['id'];
        $items = gw_items($db, $ids[$n]);
        $goods = gw_goods($items);
        gw_products("$date store $n generated", $f, $day['orders'][$n] ?? [], $goods);
        if ($date === '2025-12-24' && $n === 3) {
            gw_check("$date store 3 explicit zero line", [$f['products']['oreja'] => 0], $goods);
            gw_check("$date store 3 zero stop", null, $row['driver_id']);
        }
        $subtotal = 0;
        foreach ($items as $item) {
            $product = gw_named($f['products'], (int)$item['product_id']);
            $price = gw_price($expected, $date, $n, $product);
            gw_check("$date store $n $product booked cents", $price, gw_cents($item['unit_price']));
            $line = $price * (int)$item['quantity'];
            gw_check("$date store $n $product line cents", $line, gw_cents($item['line_total']));
            $subtotal += $line;
        }
        gw_check("$date store $n order cents", $subtotal, gw_cents($row['total_amount']));
        $value += gw_cents($row['total_amount']);
    }
    foreach ($f['stores'] as $n => $cid) {
        $exists = isset($day['orders'][$n]) || ($date === '2025-12-24' && $n === 3);
        gw_check("$date store $n dated order count", (int)$exists, (int)isset($ids[$n]));
    }
    gw_check("$date all stores ordered cents", $day['ordered'], $value);
    return $ids;
}

function gw_cover_archived_driver(PDO $db, array $f, string $date): void
{
    $active = array_map('intval', array_column(bakery_get_drivers($db), 'id'));
    gw_check("$date driver 3 active", false, in_array($f['drivers'][3], $active, true));
    $gaps = array_column(bakery_unassigned_for_date($db, $date), null, 'daily_order_id');
    $hidden = $transfer = $append = [];
    foreach (gw_order_rows($db, $date) as $row) {
        $n = gw_named($f['stores'], (int)$row['customer_id']);
        if (!in_array($n, [9, 10, 11], true)) {
            continue;
        }
        $oid = (int)$row['id'];
        $driver = (int)$row['driver_id'];
        if ($driver === $f['drivers'][3]) {
            $transfer[] = $oid;
        } elseif (!$driver) {
            $append[] = ['daily_order_id' => $oid];
        }
        if (isset($gaps[$oid])) {
            gw_check("$date store $n unassigned goods", array_sum(gw_goods(gw_items($db, $oid))), (int)$gaps[$oid]['pieces']);
        }
        if (!$driver) {
            gw_check("$date store $n unassigned order visible", true, isset($gaps[$oid]));
        }
        if (!in_array($driver, $active, true) && !isset($gaps[$oid])) {
            $hidden[] = $n;
        }
    }
    gw_check("$date driver 3 stores missing from both active routes and unassigned", [], $hidden,
        $date === '2025-12-24' ? 'GW-2' : 'GW-3');
    if ($transfer) {
        bakery_driver_transfer_assignments($db, $transfer, $f['drivers'][1], $date, $f['drivers'][3]);
    }
    if ($append) {
        bakery_driver_assign_orders($db, $f['drivers'][1], $date, $append, 'append');
    }
}

function gw_routes(PDO $db, array $f, string $date, array $day): array
{
    $routes = $byDriver = [];
    foreach (gw_order_rows($db, $date) as $row) {
        $n = gw_named($f['stores'], (int)$row['customer_id']);
        $driver = (int)$row['driver_id'];
        if (!isset($day['orders'][$n])) {
            gw_check("$date store $n stops without goods", 0, (int)($driver > 0));
            continue;
        }
        $wanted = match (true) {
            $n <= 4 => 1, $n <= 8 || $n === 12 => 2, $date < '2025-12-24' => 3, default => 1,
        };
        gw_check("$date store $n driver", $wanted, gw_named($f['drivers'], $driver));
        gw_check("$date store $n stop status", 'pending', $row['delivery_status']);
        $position = (int)$row['route_order'];
        gw_check("$date store $n unique route position", true, $position > 0 && !isset($byDriver[$driver][$position]));
        $byDriver[$driver][$position] = (int)$row['id'];
        $routes[(int)$row['customer_id']] = ['driver_id' => $driver, 'driver_name' => $row['driver_name'],
            'route_order' => $position, 'order_id' => (int)$row['id']];
    }
    gw_check("$date all stores dated stops", count($day['orders']), count($routes));
    $assignments = gw_rows($db, 'SELECT daily_order_id FROM daily_order_assignments WHERE delivery_date = ?', [$date]);
    gw_check("$date all stores assignment count", count($day['orders']), count($assignments));
    $report = array_column(bakery_route_load_report($db, $date)['drivers'], 'stops', 'driver_id');
    foreach ($f['drivers'] as $number => $driver) {
        $positions = $byDriver[$driver] ?? [];
        ksort($positions);
        $ids = array_values($positions);
        if ($date === '2025-12-22' && $number === 1) {
            $byOrder = [];
            foreach ($routes as $cid => $route) {
                $byOrder[$route['order_id']] = gw_named($f['stores'], $cid);
            }
            $visitOrder = array_map(static fn($id) => $byOrder[$id], $ids);
            gw_check("$date driver 1 standing stop order", [4, 3, 2, 1], $visitOrder);
        }
        $stops = bakery_driver_route_snapshot($db, $driver, $date)['stops'];
        gw_check("$date driver $number My Route orders", $ids, array_column($stops, 'id'));
        gw_check("$date driver $number route load orders", $ids, array_column($report[$driver] ?? [], 'daily_order_id'));
    }
    return $routes;
}
