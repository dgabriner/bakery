<?php
// A known failure covers one exact observation. A new value, a different
// store/day or an exception always fails, even if the same ID is supplied.
function gw_check(string $where, mixed $expected, mixed $actual, ?string $id = null): void
{
    global $known, $seen, $skips, $passed, $failed;
    if ($id !== null) {
        if (isset($seen[$id])) {
            throw new LogicException("Duplicate check $id");
        }
        $seen[$id] = true;
    }
    if ($expected === $actual) {
        $passed++;
        if (isset($known[$id])) {
            echo "PASS  $id $where now passes. Remove its known failure.\n";
        }
        return;
    }
    $evidence = $where . ' expected=' . json_encode($expected, JSON_THROW_ON_ERROR)
        . ' actual=' . json_encode($actual, JSON_THROW_ON_ERROR);
    $entry = $known[$id] ?? null;
    if ($entry && $entry['where'] === $where && $entry['expected'] === $expected && $entry['actual'] === $actual) {
        echo "SKIP  known failure: $id {$entry['description']} ($evidence)\n";
        $skips++;
        return;
    }
    echo "FAIL  " . ($id ? "$id " : '') . $evidence . "\n";
    $failed++;
}

function gw_rows(PDO $db, string $sql, array $params): array
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function gw_cents(mixed $amount): int
{
    if (!is_numeric($amount)) {
        throw new UnexpectedValueException('Expected a recorded dollar amount');
    }
    return (int)round((float)$amount * 100);
}

function gw_price(array $expected, string $date, int $store, string $product): int
{
    if ($product === 'concha') {
        if (isset($expected['store_concha'][$store])) {
            return $expected['store_concha'][$store];
        }
        if ($date >= '2025-12-25') {
            return $expected['concha_from_christmas'];
        }
    }
    return $expected['cents'][$product];
}

function gw_named(array $labels, int $id): string|int
{
    $label = array_search($id, $labels, true);
    if ($label === false) {
        throw new UnexpectedValueException("GW unexpected record ID $id");
    }
    return $label;
}

// Use sparse maps at app boundaries. Check for extra products as well as omissions.
function gw_products(string $where, array $fixture, array $expected, array $byId): void
{
    foreach ($byId as $id => $qty) {
        if ((int)$qty !== 0) {
            gw_named($fixture['products'], (int)$id);
        }
    }
    foreach ($fixture['products'] as $product => $id) {
        gw_check("$where $product", $expected[$product] ?? 0, (int)($byId[$id] ?? 0));
    }
}

function gw_order_rows(PDO $db, string $date): array
{
    return gw_rows($db, 'SELECT o.id, o.customer_id, o.total_amount, o.status, o.delivery_confirmed_at,
        o.delivery_order_total, o.amount_collected, o.delivered_pieces, o.credits_taken_back,
        a.driver_id, a.route_order, a.delivery_status, d.name AS driver_name
        FROM daily_orders o LEFT JOIN daily_order_assignments a
          ON a.daily_order_id = o.id AND a.delivery_date = o.order_date
        LEFT JOIN drivers d ON d.id = a.driver_id WHERE o.order_date = ? ORDER BY o.customer_id, a.id', [$date]);
}

function gw_items(PDO $db, int $orderId): array
{
    return gw_rows($db, 'SELECT id, product_id, quantity, unit_price, line_total, delivered_quantity, is_store_credit
        FROM daily_order_items WHERE daily_order_id = ? ORDER BY id', [$orderId]);
}

function gw_goods(array $items): array
{
    $goods = [];
    foreach ($items as $item) {
        if (bakery_order_line_is_goods($item)) {
            $pid = (int)$item['product_id'];
            $goods[$pid] = ($goods[$pid] ?? 0) + (int)$item['quantity'];
        }
    }
    return $goods;
}

function gw_bills(PDO $db, string $from, string $to): array
{
    $rows = bakery_billing_query_orders($db, [
        'start_date' => $from, 'end_date' => $to, 'confirmed_only' => true, 'status' => 'all',
    ]);
    return bakery_billing_enrich_orders($rows, bakery_billing_load_items($db, array_column($rows, 'id')));
}
