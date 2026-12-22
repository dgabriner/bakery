<?php
function gw_deliver(PDO $db, array $f, string $date, array $day, array $expected, array $routes, array $loads): void
{
    $cash = $left = [];
    $net = 0;
    $openDriver = null;
    foreach (gw_order_rows($db, $date) as $row) {
        $n = gw_named($f['stores'], (int)$row['customer_id']);
        if (!isset($day['orders'][$n])) {
            continue;
        }
        $label = "$date store $n";
        $id = (int)$row['id'];
        $driver = (int)$row['driver_id'];
        gw_check("$label loaded status", 'out_for_delivery', $row['status']);
        if ($n === ($day['open'] ?? null)) {
            $openDriver = $driver;
            continue;
        }
        $cod = in_array($n, $expected['cod'], true);
        [$pieces, $credits, $options] = gw_driver_input($date, $n, gw_items($db, $id), $f);
        if ($cod) {
            $options['amount_collected'] = $day['bills'][$n] / 100;
            $cash[$driver] = ($cash[$driver] ?? 0) + $day['bills'][$n];
        }

        $result = bakery_confirm_delivery($db, $id, $pieces, $credits, $options);
        gw_check("$label confirmation cents", $day['bills'][$n], gw_cents($result['total']));
        gw_check("$label collection", $cod ? 'cod' : 'signature', $result['payment_collection']);
        $replay = bakery_confirm_delivery($db, $id, $pieces, $credits, $options);
        gw_check("$label phone retry", true, $replay['duplicate'] ?? false);
        gw_check("$label retry cents", $day['bills'][$n], gw_cents($replay['total']));

        $short = $day['short'][$n] ?? [];
        $returns = $day['returns'][$n] ?? [];
        $back = bakery_inventory_posted_credit_returns_by_product($db, $id, $date);
        gw_products("$label credit returned to inventory", $f, $returns, $back);
        $goods = $gross = $value = $creditUnits = $creditCents = $creditLines = 0;
        $items = gw_items($db, $id);
        gw_products("$label after confirmation", $f, $day['orders'][$n], gw_goods($items));
        foreach ($items as $item) {
            if (!bakery_order_line_is_goods($item)) {
                $creditLines++;
                $creditUnits += (int)$item['quantity'];
                $creditCents -= gw_cents($item['line_total']);
                continue;
            }
            $pid = (int)$item['product_id'];
            $product = gw_named($f['products'], $pid);
            $ordered = (int)$item['quantity'];
            $price = gw_cents($item['unit_price']);
            $delivered = $item['delivered_quantity'] === null ? null : (int)$item['delivered_quantity'];
            $missing = $short[$product] ?? 0;
            gw_check("$label $product delivered", $day['orders'][$n][$product] - $missing, $delivered);
            gw_check("$label $product frozen cents", gw_price($expected, $date, $n, $product), $price);
            gw_check("$label $product delivered line cents", $delivered * $price, gw_cents($item['line_total']));
            $goods += $ordered;
            $gross += $delivered;
            $value += $delivered * $price;
            $left[$driver][$pid] = ($left[$driver][$pid] ?? 0) + $missing;
        }
        gw_check("$label credit lines", (int)($returns !== []), $creditLines);
        gw_check("$label credit pieces", array_sum($returns), $creditUnits);
        gw_check("$label credit cents", $day['credits'][$n] ?? 0, $creditCents);
        gw_check("$label frozen lines less credits in cents", $day['bills'][$n], $value - $creditCents);
        $kept = $gross - $creditUnits;
        $net += $kept;
        gw_check("$label kept + short + returned", $goods, $kept + array_sum($short) + array_sum($back));
    }

    gw_check("$date all stores pieces kept", $day['kept'], $net);
    gw_pack($db, $f, $date, $day, $routes, 'after credits');
    foreach ($loads as $driver => $quantities) {
        $number = gw_named($f['drivers'], $driver);
        $close = [];
        foreach ($quantities as $pid => $qty) {
            $close[$pid] = ['returned' => $left[$driver][$pid] ?? 0, 'wasted' => 0];
        }
        if ($driver === $openDriver) {
            $blocked = false;
            try {
                bakery_inventory_reconcile_driver_load($db, $date, $driver, $close);
            } catch (RuntimeException $e) {
                if (!str_contains($e->getMessage(), 'open stops')) {
                    throw $e;
                }
                $blocked = true;
            }
            gw_check("$date driver $number open route closeout refused", true, $blocked);
        } else {
            bakery_inventory_reconcile_driver_load($db, $date, $driver, $close);
            foreach (bakery_inventory_closeout_lines($db, $date, $driver) as $line) {
                $pid = (int)$line['product_id'];
                $product = gw_named($f['products'], $pid);
                gw_check("$date driver $number $product van returns", $close[$pid]['returned'], $line['returned_quantity']);
                gw_check("$date driver $number $product van balance", 0, $line['balance']);
            }
        }
        if (isset($cash[$driver])) {
            bakery_cod_turnin_record($db, $driver, $date, $cash[$driver] / 100, $f['manager']);
        }
    }
    $stats = bakery_inventory_closeout_stats($db, $date);
    gw_check("$date all drivers open routes", (int)isset($day['open']), $stats['unreconciled']);
    $stock = gw_rows($db, 'SELECT product_id, available_quantity, loaded_quantity
        FROM product_inventory_days WHERE delivery_date = ?', [$date]);
    $remaining = [];
    foreach (array_merge($day['short'] ?? [], $day['returns'] ?? []) as $basket) {
        foreach ($basket as $name => $qty) {
            $remaining[$name] = ($remaining[$name] ?? 0) + $qty;
        }
    }
    gw_products("$date returned once", $f, $remaining, array_column($stock, 'available_quantity', 'product_id'));
    gw_products("$date still in van", $f, $day['orders'][$day['open'] ?? 0] ?? [], array_column($stock, 'loaded_quantity', 'product_id'));
}
