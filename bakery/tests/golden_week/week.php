<?php
// Reread the whole week from storage after all changes. No totals from the run loop.
function gw_week(PDO $db, array $f, array $expected): void
{
    $want = $expected['week'];
    $totals = array_fill_keys(array_keys($want), 0);
    $totals['goods'] = array_fill_keys($expected['products'], 0);
    $from = array_key_first($expected['days']);
    $to = array_key_last($expected['days']);
    $allBills = gw_bills($db, $from, $to);
    $totals['invoices'] = count($allBills);
    gw_check('Week distinct invoice numbers', $want['invoices'], count(array_unique(array_column($allBills, 'invoice_number'))));
    $byId = array_column($allBills, null, 'id');
    foreach ($expected['days'] as $date => $day) {
        $kept = 0;
        foreach (gw_order_rows($db, $date) as $row) {
            $id = (int)$row['id'];
            $n = gw_named($f['stores'], (int)$row['customer_id']);
            $where = "$date store $n week review";
            $confirmed = isset($day['bills'][$n]);
            gw_check("$where confirmed", $confirmed, $row['delivery_confirmed_at'] !== null);
            gw_check("$where billed", $confirmed, isset($byId[$id]));
            if ($row['driver_id'] !== null) {
                $totals['stops']++;
            }
            $items = gw_items($db, $id);
            gw_products("$where goods", $f, $day['orders'][$n] ?? [], gw_goods($items));
            if (!$confirmed) {
                gw_check("$where cash", null, $row['amount_collected']);
                gw_check("$where pricing snapshot", null, $row['delivery_order_total']);
                gw_check("$where route state", $n === ($day['open'] ?? null) ? 'pending' : null, $row['delivery_status']);
                gw_check("$where portal invoice", null, bakery_portal_billing_load_invoice($db, $f['stores'][$n], $id));
            } else {
                $portal = bakery_billing_load_canonical_invoice($db, $id);
                gw_check("$where portal invoice cents", $day['bills'][$n], gw_cents($portal['invoice_total']));
                gw_check("$where invoice number", sprintf('INV-%s-%05d', str_replace('-', '', $date), $id), $portal['invoice_number']);
                gw_check("$where line sum cents", $day['bills'][$n], gw_cents($byId[$id]['line_header_amount']));
                $totals['billed'] += gw_cents($byId[$id]['billable_amount']);
                if ($row['amount_collected'] !== null) {
                    $totals['cash'] += gw_cents($row['amount_collected']);
                }
            }

            foreach ($items as $item) {
                $ordered = (int)$item['quantity'];
                if (!bakery_order_line_is_goods($item)) {
                    $totals['returns'] += $ordered;
                    $kept -= $ordered;
                    $totals['credit_value'] -= gw_cents($item['line_total']);
                    continue;
                }
                $name = gw_named($f['products'], (int)$item['product_id']);
                $price = gw_cents($item['unit_price']);
                gw_check("$where $name original price cents", gw_price($expected, $date, $n, $name), $price);
                $totals['goods'][$name] += $ordered;
                $totals['orders'] += $ordered;
                $totals['ordered'] += $ordered * $price;
                if (!$confirmed) {
                    gw_check("$where $name delivered", null, $item['delivered_quantity']);
                    $totals['open'] += $ordered;
                    $totals['open_value'] += $ordered * $price;
                    continue;
                }
                $delivered = (int)$item['delivered_quantity'];
                $kept += $delivered;
                $totals['short'] += $ordered - $delivered;
                $totals['short_value'] += ($ordered - $delivered) * $price;
            }
        }
        gw_check("$date all stores kept", $day['kept'], $kept);
        $totals['kept'] += $kept;
    }

    foreach ($f['stores'] as $n => $customer) {
        $amounts = array_column(array_column($expected['days'], 'bills'), $n);
        $statement = bakery_billing_statement_data($db, $customer, $from, $to);
        $balance = bakery_billing_customer_balance($db, $customer);
        gw_check("Week store $n statement count", count($amounts), $statement['invoice_count']);
        gw_check("Week store $n statement cents", array_sum($amounts), gw_cents($statement['total_amount']));
        gw_check("Week store $n outstanding cents", in_array($n, $expected['cod'], true) ? 0 : array_sum($amounts),
            gw_cents($balance['outstanding_total']));
        $totals['on_account'] += gw_cents($balance['outstanding_total']);
    }
    $made = gw_rows($db, 'SELECT product_id, SUM(produced_quantity) AS made FROM product_inventory_days
        WHERE delivery_date BETWEEN ? AND ? GROUP BY product_id', [$from, $to]);
    gw_products('Week production', $f, $totals['goods'], array_column($made, 'made', 'product_id'));
    $totals['goods'] = array_values($totals['goods']);
    foreach ($want as $key => $qty) {
        gw_check("Week all stores $key", $qty, $totals[$key]);
    }
    gw_check('Week all stores goods accounted for', $totals['orders'],
        $totals['kept'] + $totals['short'] + $totals['returns'] + $totals['open']);
    gw_check('Week all stores order value cents', $totals['ordered'],
        $totals['billed'] + $totals['short_value'] + $totals['credit_value'] + $totals['open_value']);
    gw_check('Week all stores settlement cents', $totals['billed'], $totals['cash'] + $totals['on_account']);
    printf("GW week  %d ordered  %d kept  %d short  %d returned  %d open  $%.2f billed  $%.2f COD  $%.2f outstanding\n",
        $totals['orders'], $totals['kept'], $totals['short'], $totals['returns'], $totals['open'],
        $totals['billed'] / 100, $totals['cash'] / 100, $totals['on_account'] / 100);
}

// Last, deliberately replay generation on an invoice after the catalog changed.
// Catch a damaged line even when the invoice header still looks right.
function gw_replay_history(PDO $db, array $f): void
{
    $date = '2025-12-24';
    $customer = $f['stores'][9];
    $id = (int)bakery_customer_daily_order_row($db, $customer, $date)['id'];
    $refusal = bakery_order_reprice_apply_order($db, $id, bakery_current_user(), $date);
    gw_check("$date store 9 invoiced order reprice refused", false, $refusal['ok']);
    bakery_generate_daily_orders_from_standing($db, $date, ['only_customer_id' => $customer]);
    $invoice = bakery_billing_load_canonical_invoice($db, $id);
    gw_check("$date store 9 invoice cents after regeneration", 800, gw_cents($invoice['invoice_total']));
    $lines = array_column($invoice['items'], null, 'product_id');
    $concha = $lines[$f['products']['concha']];
    gw_check("$date store 9 concha quantity after regeneration", 6, $concha['delivered_quantity']);
    gw_check("$date store 9 concha unit and net invoice lines in cents after regeneration", [200, 800],
        [gw_cents($concha['unit_price']), gw_cents($invoice['line_header_amount'])], 'GW-7');
}
