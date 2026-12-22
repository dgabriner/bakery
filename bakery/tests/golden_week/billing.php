<?php
function gw_bill(PDO $db, array $f, string $date, array $day, array $expected): void
{
    $delivered = gw_bills($db, $date, $date);
    gw_check("$date all stores confirmed count", count($day['bills']), count($delivered));
    foreach ($delivered as $bill) {
        $n = gw_named($f['stores'], (int)$bill['customer_id']);
        $order = $day['orders'][$n];
        $pan = array_diff_key($order, ['barra' => 1, 'bolillo' => 1]);
        $short = $day['short'][$n] ?? [];
        gw_check("$date store $n delivered status", 'delivered', $bill['status']);
        gw_check("$date store $n assignment status", 'delivered', $bill['assignment_delivery_status']);
        gw_check("$date store $n pan dulce delivered", array_sum($pan) - array_sum(array_intersect_key($short, $pan)),
            (int)$bill['delivered_pieces']);
        gw_check("$date store $n credits", array_sum($day['returns'][$n] ?? []), (int)$bill['credits_taken_back']);
        gw_check("$date store $n delivery snapshot cents", $day['bills'][$n], gw_cents($bill['delivery_order_total']));
        gw_check("$date store $n Billing ordered goods", array_sum($order), $bill['ordered_pieces'],
            match ("$date/$n") {
                '2025-12-24/9' => 'GW-4', '2025-12-25/8' => 'GW-5', default => null,
            });
    }
    if ($date === '2025-12-24') {
        // One open Friday order really must change. Wednesday is already delivered.
        $db->prepare('UPDATE products SET price = 2.50 WHERE id = ?')->execute([$f['products']['concha']]);
        $update = bakery_order_reprice_apply_product($db, $f['products']['concha'], 2.00, null, bakery_current_user(), $date);
        gw_check("$date concha open lines repriced", 1, $update['updated']);
        $again = bakery_order_reprice_apply_product($db, $f['products']['concha'], 2.00, null, bakery_current_user(), $date);
        gw_check("$date concha repeat updates", 0, $again['updated']);
        $order = bakery_customer_daily_order_row($db, $f['stores'][9], $date);
        $locked = bakery_order_reprice_apply_order($db, (int)$order['id'], bakery_current_user(), $date);
        gw_check("$date store 9 delivered reprice refused", false, $locked['ok']);
    }

    foreach ($delivered as $bill) {
        $id = (int)$bill['id'];
        bakery_billing_mark_invoiced($db, $id, $f['manager']);
        if ($date === '2025-12-22' && (int)$bill['customer_id'] === $f['stores'][1]) {
            try {
                $repeat = bakery_billing_mark_invoiced($db, $id, $f['manager']);
            } catch (RuntimeException $e) {
                if ($e->getMessage() !== 'Order not found or delivery not confirmed') {
                    throw $e;
                }
                $repeat = $e->getMessage();
            }
            gw_check("$date store 1 repeat mark accepted", true, $repeat, 'GW-6');
        }
    }

    foreach ([1, 2] as $pass) {
        $bills = gw_bills($db, $date, $date);
        $amounts = [];
        foreach ($bills as $bill) {
            $n = gw_named($f['stores'], (int)$bill['customer_id']);
            $where = "$date store $n billing $pass";
            $amounts[$n] = gw_cents($bill['billable_amount']);
            gw_check("$where status", 'invoiced', $bill['status']);
            gw_check("$where invoice cents", $day['bills'][$n], $amounts[$n]);
            gw_check("$where lines in cents", $day['bills'][$n], gw_cents($bill['line_header_amount']));
            gw_check("$where frozen header cents", $day['bills'][$n], gw_cents($bill['delivery_order_total']));
            $cod = in_array($n, $expected['cod'], true);
            gw_check("$where payment", $cod ? 'cod_collected' : 'billing_complete', $bill['payment_status']['key']);
            gw_check("$where cash cents", $cod ? $day['bills'][$n] : null,
                $bill['amount_collected'] === null ? null : gw_cents($bill['amount_collected']));
        }
        ksort($amounts);
        gw_check("$date all stores billing $pass invoice count", count($day['bills']), count($bills));
        gw_check("$date all stores billing $pass cents", $day['bills'], $amounts);
    }

    if (isset($day['open'])) {
        $n = $day['open'];
        $order = bakery_customer_daily_order_row($db, $f['stores'][$n], $date);
        $refused = false;
        try {
            bakery_billing_mark_invoiced($db, (int)$order['id'], $f['manager']);
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'Order not found or delivery not confirmed') {
                throw $e;
            }
            $refused = true;
        }
        gw_check("$date store $n open stop invoice refused", true, $refused);
    }

    $money = bakery_money_day($db, $date);
    gw_check("$date all stores ordered cents", $day['ordered'], gw_cents($money['ordered']));
    gw_check("$date all stores billed cents", $day['billed'], gw_cents($money['billed']));
    gw_check("$date COD expected cents", $day['cash'], gw_cents($money['cod_expected']));
    gw_check("$date COD collected cents", $day['cash'], gw_cents($money['collected_recorded']));
    gw_check("$date all stores unconfirmed", (int)isset($day['open']), $money['unconfirmed']);
    $turnins = 0;
    foreach ($money['drivers'] as $driver) {
        $number = gw_named($f['drivers'], (int)$driver['driver_id']);
        foreach ($driver['stores'] as $store) {
            $n = gw_named($f['stores'], (int)$store['customer_id']);
            $cod = in_array($n, $expected['cod'], true);
            gw_check("$date store $n money pieces", array_sum($day['orders'][$n]), $store['pieces']);
            gw_check("$date store $n expected cash cents", $cod ? ($day['bills'][$n] ?? null) : null,
                $store['cod_expected'] === null ? null : gw_cents($store['cod_expected']));
        }
        if ($driver['collected_recorded'] !== null) {
            $turnins += gw_cents($driver['turnin']['amount']);
            gw_check("$date driver $number cash variance cents", 0, gw_cents($driver['variance']));
        }
    }
    gw_check("$date all drivers cash turned in cents", $day['cash'], $turnins);
    printf("GW %s  %d invoices  $%.2f billed  $%.2f COD\n",
        $date, count($bills), $money['billed'], $money['cod_expected']);
}
