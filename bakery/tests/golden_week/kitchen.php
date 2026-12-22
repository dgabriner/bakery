<?php
function gw_plan(PDO $db, array $f, string $date, array $day, int &$shelf): void
{
    $cookie = $f['products']['cookie'];
    foreach ([0, 1, 2] as $pass) {
        if ($pass > 0) {
            $sync = bakery_production_plan_sync_to_demand($db, $date, $f['manager'], true);
            gw_check("$date bake $pass committed units", array_sum($day['bake']), $sync['units_count']);
            gw_products("$date bake $pass draft", $f, $day['bake'], bakery_production_plan_draft_quantities($db, $date));
        }
        $sheet = bakery_production_bake_list($db, $date);
        gw_check("$date bake $pass published", $pass > 0, $sheet['committed']);
        $items = array_column($sheet['items'], null, 'product_id');
        gw_check("$date bake $pass distinct products", count($sheet['items']), count($items));
        $bake = array_column($items, 'bake_quantity', 'product_id');
        gw_products("$date bake $pass baker sheet", $f, $day['bake'], $bake);
        gw_products("$date bake $pass delivery demand", $f, $day['goods'], array_column($items, 'demand_quantity', 'product_id'));
        gw_check("$date cookie bake $pass date", $day['cookie_bake'], $items[$cookie]['ahead_bake_date']);
        gw_check("$date cookie bake $pass split", $day['pool'], $items[$cookie]['ahead_by_date']);
        gw_check("$date cookie bake $pass pool", array_sum($day['pool']), $items[$cookie]['ahead_quantity']);
    }

    $plan = bakery_ingredient_requirements_build($db, $date, 'plan');
    gw_check("$date kitchen formula errors", null, $plan['error']);
    gw_check("$date kitchen planned units", array_sum($day['bake']), $plan['totals']['units']);
    gw_check("$date kitchen ingredient count", count($day['grams']), count($plan['ingredients']));
    $grams = array_column($plan['ingredients'], 'required_grams', 'ingredient_id');
    foreach ($day['grams'] as $name => $qty) {
        gw_check("$date $name milligrams", 1000 * $qty, (int)round(1000 * $grams[$f['ingredients'][$name]]));
    }

    foreach ($bake as $pid => $qty) {
        if ($qty > 0) {
            bakery_inventory_record_production($db, $date, $pid, $qty, 'GW bake', 0);
        }
    }
    // Inventory is delivery-date scoped. Move cookies by paired shelf counts,
    // never a second production post or an above-stock pickup.
    $needed = (int)$items[$cookie]['demand_quantity'];
    $made = $bake[$cookie];
    gw_check("$date cookie shelf after pickup", array_key_first($day['pool']) === $date
        ? array_sum($day['pool']) - $day['goods']['cookie'] : 0, $shelf + $made - $needed);
    if ($made !== $needed) {
        bakery_inventory_set_count($db, $date, $cookie, $needed, 'GW cookie shelf');
    }
    $shelf += $made - $needed;
    $stock = gw_rows($db, 'SELECT product_id, produced_quantity, available_quantity
        FROM product_inventory_days WHERE delivery_date = ?', [$date]);
    gw_products("$date produced", $f, $day['bake'], array_column($stock, 'produced_quantity', 'product_id'));
    gw_products("$date ready for pickup", $f, $day['goods'], array_column($stock, 'available_quantity', 'product_id'));
}

function gw_pack(PDO $db, array $f, string $date, array $day, array $routes, string $stage): array
{
    $lines = gw_demand($db, $f, $date, $day, $stage);
    $pack = bakery_pack_group_lines($lines, $routes, [], 'Unassigned');
    gw_check("$date $stage pack total", array_sum($day['goods']), $pack['total_units']);
    gw_products("$date $stage pack", $f, $day['goods'], $pack['product_totals']);
    $keys = 0;
    foreach ($f['stores'] as $n => $cid) {
        $order = $day['orders'][$n] ?? [];
        $keys += count($order);
        gw_check("$date store $n $stage pack total", array_sum($order), $pack['customer_totals'][$cid] ?? 0);
        $products = $pack['by_customer'][$cid]['products'] ?? [];
        gw_products("$date store $n $stage pack", $f, $order, array_column($products, 'quantity', 'product_id'));
    }
    if ($stage === 'pickup') {
        bakery_pack_mark_keys($db, $date, array_keys($pack['all_line_keys']), $f['manager']);
    }
    $progress = bakery_pack_day_progress($db, $date, $lines);
    gw_check("$date $stage all stores packed lines", $keys, $progress['packed']);
    return $pack['by_route'];
}

function gw_load(PDO $db, array $f, string $date, array $day, array $routes): array
{
    $loads = [];
    foreach (gw_pack($db, $f, $date, $day, $routes, 'pickup') as $driver => $route) {
        foreach ($route['customers'] as $customer) {
            foreach ($customer['products'] as $product) {
                $pid = $product['product_id'];
                $loads[$driver][$pid] = ($loads[$driver][$pid] ?? 0) + $product['quantity'];
            }
        }
        bakery_inventory_save_driver_load($db, $date, $driver, $loads[$driver], 'GW pickup');
    }
    $manifests = bakery_inventory_pickup_manifests($db, $date);
    foreach ($f['drivers'] as $number => $driver) {
        $wanted = [];
        foreach ($routes as $cid => $route) {
            if ($route['driver_id'] === $driver) {
                foreach ($day['orders'][gw_named($f['stores'], $cid)] as $product => $qty) {
                    $wanted[$product] = ($wanted[$product] ?? 0) + $qty;
                }
            }
        }
        gw_products("$date driver $number manifest", $f, $wanted,
            array_column($manifests[$driver] ?? [], 'loaded_quantity', 'product_id'));
    }
    return $loads;
}
