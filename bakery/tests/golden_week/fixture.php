<?php
/** Only called after the CLI runner resets and checks the disposable database. */
function gw_seed(PDO $db): array
{
    bakery_assert_local_test_target($db);
    // Keep the demo accounts intact but out of this week's totals.
    $db->exec("INSERT INTO standing_order_pauses (customer_id, week_start, note)
               SELECT id, '2025-12-22', 'GW demo break' FROM customers");

    $manager = gw_insert($db, "INSERT INTO users (email, password_hash, display_name, role_id)
        SELECT 'gw@example.test', '!', 'GW Manager', id FROM roles WHERE slug = 'manager'");
    $_SESSION['user_id'] = $manager;
    $_SESSION['user_email'] = 'gw@example.test';
    $_SESSION['user_display_name'] = 'GW Manager';
    $_SESSION['user_role_slug'] = 'manager';

    foreach (['flour', 'water', 'sugar'] as $name) {
        $ingredients[$name] = gw_insert($db, "INSERT INTO ingredients (name, unit) VALUES (?, 'g')", ["GW $name"]);
    }
    // Pan Dulce is the app's named pricing category. Reuse the category by name only.
    $db->exec("INSERT IGNORE INTO product_lines (name) VALUES ('Pan Dulce')");
    $sweet = (int)$db->query("SELECT id FROM product_lines WHERE name = 'Pan Dulce'")->fetchColumn();
    $bread = gw_insert($db, "INSERT INTO product_lines (name) VALUES ('GW Bread')");
    $lean = gw_dough($db, 'GW Lean', $bread, $ingredients, ['flour' => 100, 'water' => 60]);
    $rich = gw_dough($db, 'GW Sweet', $sweet, $ingredients, ['flour' => 100, 'water' => 50, 'sugar' => 20]);
    foreach ([
        'barra'   => [$lean, 3.00, 320, 1, 0],
        'bolillo' => [$lean, 1.00, 80, 1, 0],
        'concha'  => [$rich, 2.00, 85, 0, 0],
        'oreja'   => [$rich, 1.50, 85, 0, 0],
        'cookie'  => [$rich, 1.25, 34, 0, 1],
    ] as $name => $spec) {
        $products[$name] = gw_insert($db, 'INSERT INTO products
            (name, dough_type_id, price, weight_grams, counted_separately, make_ahead_days)
            VALUES (?, ?, ?, ?, ?, ?)', ['GW ' . ucfirst($name), ...$spec]);
    }

    foreach ([1, 2, 3] as $n) {
        $drivers[$n] = gw_insert($db, 'INSERT INTO drivers (name) VALUES (?)', ["GW Driver $n"]);
    }
    for ($n = 1; $n <= 12; $n++) {
        $stores[$n] = gw_insert($db, "INSERT INTO customers
            (name, is_active, pricing_tier, payment_terms, payment_collection) VALUES (?, 1, 'retail', ?, ?)",
            [sprintf('GW Store %02d', $n), $n % 2 ? 'cod' : 'invoice', $n % 2 ? 'cod' : 'signature']);
    }
    $db->prepare('INSERT INTO customer_product_prices (customer_id, product_id, unit_price) VALUES (?, ?, 1.75)')
        ->execute([$stores[2], $products['concha']]);
    $db->prepare("INSERT INTO customer_delivery_pauses (customer_id, pause_start, pause_end, note)
                  VALUES (?, '2025-12-25', '2025-12-25', 'GW Christmas closure')")->execute([$stores[4]]);

    // The standing writer can seed a default mix. Give each store its real lines first.
    $usual = [
        1 => ['concha' => 4, 'barra' => 1], 2 => ['concha' => 5], 3 => ['oreja' => 6],
        4 => ['bolillo' => 3, 'barra' => 2], 5 => ['concha' => 3, 'oreja' => 2],
        6 => ['cookie' => 4], 7 => ['bolillo' => 5], 8 => ['oreja' => 4],
        9 => ['concha' => 6], 10 => ['cookie' => 2, 'barra' => 1], 11 => ['oreja' => 3],
    ];
    for ($day = 1; $day <= 7; $day++) {
        $visits = match ($day) {
            6 => [1, 2, 8, 11],
            7 => [6, 7, 11],
            default => array_keys($usual),
        };
        $routes = [];
        foreach ($visits as $n) {
            foreach ($usual[$n] as $name => $qty) {
                bakery_standing_order_upsert($db, $stores[$n], $products[$name], $day, $qty);
            }
            $driver = $drivers[1 + intdiv($n - 1, 4)];
            bakery_standing_route_save($db, $stores[$n], $driver, $day);
            $routes[$driver][] = $stores[$n];
        }
        foreach ($routes as $driver => $visitsForDriver) {
            bakery_standing_route_save_order($db, $driver, $day, array_reverse($visitsForDriver));
        }
    }

    bakery_demand_set_dated_quantity($db, $stores[1], '2025-12-22', $products['concha'], 7);
    bakery_demand_set_dated_quantity($db, $stores[2], '2025-12-23', $products['concha'], 2);
    bakery_customer_ensure_daily_order($db, ['id' => $stores[3]], '2025-12-24');
    bakery_demand_set_dated_quantity($db, $stores[3], '2025-12-24', $products['oreja'], 0);
    bakery_demand_set_dated_quantity($db, $stores[6], '2025-12-24', $products['cookie'], 7);
    bakery_demand_set_dated_quantity($db, $stores[12], '2025-12-26', $products['barra'], 2);
    $oneOff = bakery_demand_set_dated_quantity($db, $stores[12], '2025-12-26', $products['concha'], 1);
    bakery_driver_assign_orders($db, $drivers[2], '2025-12-26', [
        ['daily_order_id' => $oneOff['daily_order_id']],
    ], 'append');

    return compact('manager', 'stores', 'drivers', 'products', 'ingredients');
}

function gw_insert(PDO $db, string $sql, array $params = []): int
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    if ($stmt->rowCount() !== 1 || (int)$db->lastInsertId() < 1) {
        throw new RuntimeException('GW seed expected one inserted row');
    }
    return (int)$db->lastInsertId();
}

function gw_dough(PDO $db, string $name, int $line, array $ingredients, array $formula): int
{
    $id = gw_insert($db, 'INSERT INTO dough_types (name, product_line_id) VALUES (?, ?)', [$name, $line]);
    $insert = $db->prepare('INSERT INTO formula_ingredients (dough_type_id, ingredient_id, percentage) VALUES (?, ?, ?)');
    foreach ($formula as $ingredient => $percent) {
        $insert->execute([$id, $ingredients[$ingredient], $percent]);
    }
    return $id;
}

// Actual driver inputs. Line counts use order item IDs, separate counts use product IDs.
function gw_driver_input(string $date, int $store, array $items, array $fixture): array
{
    $counts = $separate = [];
    foreach ($items as $item) {
        $pid = (int)$item['product_id'];
        $name = array_search($pid, $fixture['products'], true);
        $qty = (int)$item['quantity'];
        if ($date === '2025-12-23' && $store === 5 && $name === 'concha') {
            $qty = 1;
        }
        if ($date === '2025-12-26' && $store === 7 && $name === 'bolillo') {
            $qty = 3;
        }
        if (in_array($name, ['barra', 'bolillo'], true)) {
            $separate[$pid] = $qty;
        } else {
            $counts[(int)$item['id']] = $qty;
        }
    }
    $credits = match ("$date/$store") {
        '2025-12-24/9' => 2,
        '2025-12-25/8' => 1,
        default => 0,
    };
    $options = [
        'refuse_if_delivered' => true,
        'client_request_id' => "gw-$date-$store",
        'line_quantities' => $counts,
        'separate_quantities' => $separate,
    ];
    return [array_sum($counts), $credits, $options];
}
