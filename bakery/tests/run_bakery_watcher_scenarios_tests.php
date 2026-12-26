<?php
/**
 * Bakery Watcher scenarios (claims #304/#306, schemas 140 and 141): what the
 * Watcher does in the situations a real bakery week produces, each checked
 * both ways (the finding appears when it should, and stays quiet when it
 * should not).
 *
 * - Engine behaviour runs on fake rules (bakery_watcher_use_rules): held
 *   notes, snoozes, failures, missing sources, owner explanations, votes,
 *   conflicts, since-last-visit, badges, priority, briefing, export.
 * - Routine meaning runs the real rules on seeded synthetic rows: archived
 *   drivers (GW-2/GW-3), zeroed and removed orders, credits, no-charge and
 *   special-order-only deliveries, unpriced lines, thin history, shifts that
 *   have not started, and the shared facts helpers.
 * - Every link a real rule writes points at a page that reads its parameters.
 *
 * Seeded rows are fictional ("ZZ Watcher Scenario ..."), live only during the
 * run, and are deleted in a finally block, together with every Watcher row.
 *
 * CLI / bakerysf_test only. Check `php scripts/gate_db_lock.php status` first:
 * the test gate wipes this database.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

putenv('USE_PROD_DB=false');
$_ENV['USE_PROD_DB'] = 'false';
$_SERVER['USE_PROD_DB'] = 'false';

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';

/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
bakery_assert_local_test_target($db);

require_once $root . '/includes/bakery_watcher.php';
// Formatting helpers (bakery_watcher_money, _num, _day) that priority and the
// real rules use live in the rules file.
require_once $root . '/includes/bakery_watcher_rules.php';

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $msg . "\n";
    $ok ? $pass++ : $fail++;
};
$assert_eq = static function ($expected, $actual, string $msg) use ($assert): void {
    $ok = $expected === $actual;
    if (!$ok) {
        $msg .= ' (expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true) . ')';
    }
    $assert($ok, $msg);
};

$_SESSION['locale'] = 'en';

/* ---------- schema (as run_bakery_watcher_tests.php) ---------- */
if (!bakery_watcher_ready($db)) {
    $sql = (string)file_get_contents($root . '/database/schema/140_bakery_watcher.sql');
    foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', preg_replace('/^--.*$/m', '', $sql)))) as $statement) {
        $db->exec($statement);
    }
    foreach (['watcher_notes', 'watcher_rule_state', 'watcher_runs', 'watcher_journal'] as $t) {
        bakery_forget_table_exists($t);
    }
}
$assert(bakery_watcher_ready($db), 'watcher tables exist (schema 140)');
if (!bakery_watcher_has_memory($db)) {
    $sql141 = (string)file_get_contents($root . '/database/schema/141_watcher_memory.sql');
    foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', preg_replace('/^--.*$/m', '', $sql141)))) as $statement) {
        try {
            $db->exec($statement);
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'Duplicate') === false) {
                throw $e;
            }
        }
    }
    bakery_watcher_memory_forget();
}
$assert(bakery_watcher_has_memory($db), 'watcher memory exists (schema 141)');

/* ---------- helpers ---------- */
$reset = static function () use ($db): void {
    foreach (['watcher_journal', 'watcher_runs', 'watcher_notes', 'watcher_rule_state', 'watcher_feedback', 'watcher_knowledge', 'watcher_user_state'] as $t) {
        $db->exec("DELETE FROM $t");
    }
};
$tick = static function (array $only, array $options = []) use ($db): array {
    return bakery_watcher_tick($db, 'test', $options + ['only' => $only, 'budget_ms' => 0]);
};
$note = static function (string $rule, string $subject) use ($db): ?array {
    $stmt = $db->prepare('SELECT * FROM watcher_notes WHERE rule_id = ? AND subject_key = ?');
    $stmt->execute([$rule, $subject]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
};
$status = static function (string $rule, string $subject) use ($note): string {
    return (string)($note($rule, $subject)['status'] ?? 'none');
};
$journalFor = static function (int $noteId, ?string $outcome = null) use ($db): array {
    $sql = 'SELECT * FROM watcher_journal WHERE note_id = ' . $noteId . ($outcome !== null ? ' AND outcome = ' . $db->quote($outcome) : '') . ' ORDER BY id';
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
};
$scalar = static fn(string $sql) => $db->query($sql)->fetchColumn();
$tz = bakery_watcher_timezone();
$ctx0 = bakery_watcher_context();
$today = $ctx0['params']['today'];
$day = static fn(int $offset): string => bakery_watcher_day_offset($offset);
$tomorrow = $day(1);

/* Seeded business rows: fictional names, removed in the finally block. */
const WS_PREFIX = 'ZZ Watcher Scenario ';
$seed = ['customers' => [], 'drivers' => [], 'products' => [], 'orders' => []];
$cleanBusiness = static function () use ($db): void {
    $c = "SELECT id FROM customers WHERE name LIKE 'ZZ Watcher Scenario %'";
    $o = "SELECT id FROM daily_orders WHERE customer_id IN ($c)";
    $d = "SELECT id FROM drivers WHERE name LIKE 'ZZ Watcher Scenario %'";
    $p = "SELECT id FROM products WHERE name LIKE 'ZZ Watcher Scenario %'";
    $statements = [
        "DELETE FROM special_order_lines WHERE special_order_id IN (SELECT id FROM special_orders WHERE customer_id IN ($c))",
        "DELETE FROM special_orders WHERE customer_id IN ($c)",
        "DELETE FROM daily_order_items WHERE daily_order_id IN ($o)",
        "DELETE FROM daily_order_items WHERE product_id IN ($p)",
        "DELETE FROM daily_order_assignments WHERE daily_order_id IN ($o)",
        "DELETE FROM daily_order_assignments WHERE driver_id IN ($d)",
        "DELETE FROM dated_route_removals WHERE customer_id IN ($c)",
        "DELETE FROM daily_orders WHERE customer_id IN ($c)",
    ];
    foreach ($statements as $sql) {
        $db->exec($sql);
    }
    // MySQL refuses a DELETE whose subquery reads the same table: collect ids first.
    foreach (['customers' => $c, 'drivers' => $d, 'products' => $p] as $table => $sel) {
        $ids = array_map('intval', $db->query($sel)->fetchAll(PDO::FETCH_COLUMN));
        if ($ids !== []) {
            $db->exec("DELETE FROM $table WHERE id IN (" . implode(',', $ids) . ')');
        }
    }
};
$mkCustomer = static function (string $label) use ($db, &$seed): int {
    $db->prepare("INSERT INTO customers (name, is_active, sfb_origin) VALUES (?, 1, 'human')")->execute([WS_PREFIX . $label]);
    return $seed['customers'][] = (int)$db->lastInsertId();
};
$mkDriver = static function (string $label) use ($db, &$seed): int {
    $db->prepare('INSERT INTO drivers (name, archived) VALUES (?, 0)')->execute([WS_PREFIX . $label]);
    return $seed['drivers'][] = (int)$db->lastInsertId();
};
$mkProduct = static function (string $label, float $price) use ($db, &$seed): int {
    $db->prepare('INSERT INTO products (name, price) VALUES (?, ?)')->execute([WS_PREFIX . $label, $price]);
    return $seed['products'][] = (int)$db->lastInsertId();
};
/** $lines: list of [product_id, quantity, unit_price, flags] with flags no_charge / credit. */
$mkOrder = static function (int $customerId, string $date, array $lines = [], string $status = 'pending') use ($db, &$seed): int {
    $db->prepare('INSERT INTO daily_orders (customer_id, order_date, status) VALUES (?, ?, ?)')->execute([$customerId, $date, $status]);
    $orderId = (int)$db->lastInsertId();
    foreach ($lines as $line) {
        [$pid, $qty, $price] = $line;
        $flags = $line[3] ?? [];
        $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_no_charge, is_store_credit)
                      VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$orderId, $pid, $qty, $price, round($qty * $price, 2), in_array('no_charge', $flags, true) ? 1 : 0,
                in_array('credit', $flags, true) ? 1 : 0]);
    }
    return $seed['orders'][] = $orderId;
};
$routeOrder = 0;
$assign = static function (int $orderId, int $driverId, string $date, string $deliveryStatus = 'pending') use ($db, &$routeOrder): void {
    $routeOrder++;
    $db->prepare('INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
                  VALUES (?, ?, ?, ?, ?)')->execute([$orderId, $driverId, $date, 9000 + $routeOrder, $deliveryStatus]);
};
/** Evaluate a facts SQL condition for one dated order (alias o). */
$fact = static function (string $condition, int $orderId) use ($db): bool {
    return (int)$db->query("SELECT CASE WHEN $condition THEN 1 ELSE 0 END FROM daily_orders o WHERE o.id = " . $orderId)->fetchColumn() === 1;
};
/** Run one real rule; hits keyed by subject, or ['__nodata' => msg] / ['__skipped' => tables]. */
$runReal = static function (string $ruleId, ?DateTimeImmutable $now = null) use ($db): array {
    $rule = bakery_watcher_rules()[$ruleId] ?? null;
    if ($rule === null) {
        return ['__missing' => $ruleId];
    }
    $missing = array_values(array_filter($rule['requires'], static fn($t) => !table_exists($db, $t)));
    if ($missing !== []) {
        return ['__skipped' => implode(', ', $missing)];
    }
    $previous = bakery_watcher_pin_timezone($db);
    try {
        $hits = bakery_watcher_run_rule($db, $rule, bakery_watcher_context($now));
    } catch (Throwable $e) {
        if (stripos($e->getMessage(), BAKERY_WATCHER_NODATA_PREFIX) === 0) {
            return ['__nodata' => $e->getMessage()];
        }
        throw $e;
    } finally {
        bakery_watcher_restore_timezone($db, $previous);
    }
    $out = [];
    foreach ($hits as $hit) {
        $out[$hit['subject']] = $hit;
    }
    return $out;
};
$entityIds = static fn(?array $hit, string $type): array => $hit === null ? [] : (bakery_watcher_parse_entities((string)($hit['entities'] ?? ''))[$type] ?? []);

$cleanBusiness(); // leftovers of an interrupted run
$reset();

try {
    /* =====================================================================
     * Part 1: routine meaning, real rules on seeded rows
     * =================================================================== */
    bakery_watcher_use_rules(null);
    $realRules = bakery_watcher_rules();
    $assert(isset($realRules['delivery_unrouted_orders_upcoming'], $realRules['delivery_silent_route'],
        $realRules['money_unpriced_lines'], $realRules['orders_unusual_upcoming_order']), 'the real rules under test exist');

    $bread = $mkProduct('Bread', 2.00);
    $creditProduct = $mkProduct('Credit', 0.00);
    $freeProduct = $mkProduct('Free Sample', 0.00);
    $unpricedProduct = $mkProduct('Unpriced', 0.00);
    $specialProduct = $mkProduct('Cake', 4.00);
    $cust = [];
    for ($i = 1; $i <= 20; $i++) {
        $cust[$i] = $mkCustomer(sprintf('Store %02d', $i));
    }
    $driverArchived = $mkDriver('Driver A');
    $driverWorking = $mkDriver('Driver B');
    $driverShift = $mkDriver('Driver C');

    // 1. GW-2: stops generated, then the driver is archived.
    $o1 = $mkOrder($cust[1], $tomorrow, [[$bread, 10, 2.00]]);
    $assign($o1, $driverArchived, $tomorrow);
    $o1hist = $mkOrder($cust[1], $day(-2), [[$bread, 12, 2.00]]);
    $assign($o1hist, $driverArchived, $day(-2));
    $histStops = [$o1hist];
    foreach ([11, 12, 13, 14] as $n) {
        $oid = $mkOrder($cust[$n], $day(-2), [[$bread, 5, 2.00]]);
        $assign($oid, $driverArchived, $day(-2));
        $histStops[] = $oid;
    }
    $db->prepare('UPDATE drivers SET archived = 1, archived_at = ? WHERE id = ?')->execute([$today . ' 00:05:00', $driverArchived]);
    // 2. GW-3: an order generated after the archive, still on the archived driver.
    $o2 = $mkOrder($cust[2], $day(2), [[$bread, 8, 2.00]]);
    $assign($o2, $driverArchived, $day(2));
    // Control: a stop on a working driver.
    $o3 = $mkOrder($cust[3], $tomorrow, [[$bread, 9, 2.00]]);
    $assign($o3, $driverWorking, $tomorrow);
    // 3. A dated order zeroed on purpose, and an empty dated header.
    $o4 = $mkOrder($cust[4], $tomorrow, [[$bread, 0, 2.00]]);
    $o16 = $mkOrder($cust[16], $tomorrow);
    // 4. A stop removed for one day; the next day is not removed.
    $o5 = $mkOrder($cust[5], $tomorrow, [[$bread, 6, 2.00]]);
    $o5next = $mkOrder($cust[5], $day(2), [[$bread, 6, 2.00]]);
    $db->prepare('INSERT INTO dated_route_removals (delivery_date, customer_id, driver_id) VALUES (?, ?, ?)')
        ->execute([$tomorrow, $cust[5], $driverWorking]);
    // 7. Goods plus a door-credit line; an order with only a credit line.
    $o6 = $mkOrder($cust[6], $tomorrow, [[$bread, 10, 2.00], [$creditProduct, 3, -2.00, ['credit']]]);
    $o17 = $mkOrder($cust[17], $tomorrow, [[$creditProduct, 3, -2.00, ['credit']]]);
    // 8. A no-charge delivery; and 27, a $0 line that is not marked no-charge.
    $o7 = $mkOrder($cust[7], $tomorrow, [[$freeProduct, 4, 0.00, ['no_charge']]]);
    $o8 = $mkOrder($cust[8], $tomorrow, [[$unpricedProduct, 5, 0.00]]);
    // 9. A special-order-only delivery, and a cancelled special order.
    $o9 = $mkOrder($cust[9], $tomorrow);
    $o10 = $mkOrder($cust[10], $tomorrow);
    foreach ([[$cust[9], $o9, 'open'], [$cust[10], $o10, 'cancelled']] as [$cid, $oid, $st]) {
        $db->prepare('INSERT INTO special_orders (customer_id, delivery_date, daily_order_id, note, status) VALUES (?, ?, ?, ?, ?)')
            ->execute([$cid, $tomorrow, $oid, 'scenario', $st]);
        $db->prepare("INSERT INTO special_order_lines (special_order_id, line_kind, product_id, description, quantity, unit_price, line_total)
                      VALUES (?, 'catalog', ?, 'Cake', 3, 4.00, 12.00)")->execute([(int)$db->lastInsertId(), $specialProduct]);
    }
    // 13. Today's route for a working driver whose shift has not started.
    foreach ([11, 12, 13, 14, 15] as $n) {
        $oid = $mkOrder($cust[$n], $today, [[$bread, 7, 2.00]]);
        $assign($oid, $driverShift, $today);
    }

    /* --- facts helpers --- */
    $routedWorking = bakery_watcher_sql_routed_working('o');
    $assignedEver = bakery_watcher_sql_assigned_ever('o');
    $routedOnDay = bakery_watcher_sql_routed_on_day('o');
    $needsDriver = bakery_watcher_sql_needs_driver('o');
    $hasPositive = bakery_watcher_sql_has_positive_qty('o');
    $hasGoods = bakery_watcher_sql_has_goods('o');
    $removed = bakery_watcher_sql_removed_for_day('o');
    $assert(!$fact($routedWorking, $o1), 'GW-2: a stop left on a driver archived after generation is not covered by a working driver');
    $assert($fact($needsDriver, $o1), 'GW-2: that order needs a driver');
    $assert($fact($assignedEver, $o1), 'GW-2: the old assignment is still on record');
    $assert(!$fact($routedWorking, $o2) && $fact($needsDriver, $o2), 'GW-3: an order generated after the archive needs a working driver');
    $assert($fact($routedWorking, $o3) && !$fact($needsDriver, $o3), 'a stop on a working driver is covered (control)');
    $assert($fact($assignedEver, $o1hist), 'history: an archived driver\'s earlier stop still counts as assigned');
    $assert($fact($routedOnDay, $o1hist), 'history: the archived driver was working on that earlier day');
    $assert(!$fact($routedOnDay, $o1), 'history: the archive day and later are not on the archived driver');
    $assert(!$fact($hasPositive, $o4) && !$fact($needsDriver, $o4), '3: a dated order zeroed on purpose is no delivery');
    $assert(!$fact($hasPositive, $o16), '3: an empty dated header is no delivery');
    $assert($fact($removed, $o5) && !$fact($needsDriver, $o5), '4: a stop removed for the day is a decision, not a gap');
    $assert(!$fact($removed, $o5next) && $fact($needsDriver, $o5next), '4: the removal covers that one day only');
    $goodsQty = (int)$scalar('SELECT SUM(' . bakery_watcher_sql_goods_qty('i') . ") FROM daily_order_items i WHERE i.daily_order_id = $o6");
    $assert_eq(10, $goodsQty, '7: a credit line adds no pieces (goods helper)');
    $assert_eq(1, (int)$scalar('SELECT COUNT(*) FROM daily_order_items i WHERE i.daily_order_id = ' . $o6 . ' AND ' . bakery_watcher_sql_goods_line('i')),
        '7: only the goods line is a goods line');
    $assert($fact($hasGoods, $o6) && !$fact($hasGoods, $o17), '7: an order with only a credit line has no goods');
    $assert($fact($hasPositive, $o7), '8: a no-charge delivery is still a delivery');
    $assert($fact($hasPositive, $o9) && !$fact($hasGoods, $o9), '9: a special-order-only order has a positive quantity without goods lines');
    $assert(!$fact($hasPositive, $o10), '9: a cancelled special order is no delivery');

    /* --- delivery_unrouted_orders_upcoming --- */
    $unrouted = $runReal('delivery_unrouted_orders_upcoming');
    $assert(!isset($unrouted['__nodata']) && !isset($unrouted['__skipped']), 'unrouted orders: the routine runs on bakerysf_test');
    $h1 = $unrouted['customer:' . $cust[1]] ?? null;
    $assert($h1 !== null && $h1['act_by'] === $tomorrow && in_array((string)$o1, $entityIds($h1, 'order'), true),
        '1 (GW-2): the order left on an archived driver is reported as having no working driver');
    $h2 = $unrouted['customer:' . $cust[2]] ?? null;
    $assert($h2 !== null && $h2['act_by'] === $day(2), '2 (GW-3): the order generated after the archive is reported');
    $assert(!isset($unrouted['customer:' . $cust[3]]), 'a store on a working driver is not reported');
    $assert(!isset($unrouted['customer:' . $cust[4]]) && !isset($unrouted['customer:' . $cust[16]]),
        '3: a zeroed or empty dated order is not reported');
    $h5 = $unrouted['customer:' . $cust[5]] ?? null;
    $assert($h5 !== null && $h5['act_by'] === $day(2), '4: a store removed for tomorrow is not unrouted tomorrow, only on its next day');
    $h6 = $unrouted['customer:' . $cust[6]] ?? null;
    $assert($h6 !== null && $h6['pieces'] === 10 && abs((float)$h6['amount'] - 20.0) < 0.001,
        '7: credits do not add pieces or money to the unrouted order (' . json_encode($h6['pieces'] ?? null) . ', ' . json_encode($h6['amount'] ?? null) . ')');
    $assert(!isset($unrouted['customer:' . $cust[17]]), '7: a credit-only order is not a delivery to route');
    $h7 = $unrouted['customer:' . $cust[7]] ?? null;
    $assert($h7 !== null && $h7['pieces'] === 4 && (float)$h7['amount'] === 0.0, '8: a no-charge delivery still needs a driver, worth $0');
    $h9 = $unrouted['customer:' . $cust[9]] ?? null;
    $assert($h9 !== null && $h9['pieces'] === 3 && abs((float)$h9['amount'] - 12.0) < 0.001, '9: a special-order-only delivery is reported');
    $assert(!isset($unrouted['customer:' . $cust[10]]), '9: a cancelled special order is not');
    $assert(!empty($realRules['delivery_unrouted_orders_upcoming']['protected']), 'unrouted orders is a protected routine');
    $assert(!bakery_watcher_rule_mute($db, 'delivery_unrouted_orders_upcoming', true, 1),
        '20: a protected real routine cannot be muted without confirmation');

    /* --- history: look-backs keep the archived driver's days --- */
    $silent = $runReal('delivery_silent_route');
    $assert(!isset($silent['__skipped']), 'silent route: the routine runs on bakerysf_test');
    $assert(isset($silent['driver:' . $driverArchived]),
        '1: a look-back still counts the stops an archived driver held before the archive day');
    $notSigned = $runReal('delivery_driver_not_signed_in');
    $assert(!isset($notSigned['driver:' . $driverArchived]), '1: an archived driver is never asked to sign in');

    /* --- 13: a shift that has not begun --- */
    $early = new DateTimeImmutable($today . ' 06:00:00', $tz);
    $silentEarly = $runReal('delivery_silent_route', $early);
    $assert(!isset($silentEarly['driver:' . $driverShift]), '13: today\'s unclosed stops are quiet while the route is still ahead');
    $assert(!isset($silent['driver:' . $driverShift]), '13: quiet at the current hour too');
    $silentNext = $runReal('delivery_silent_route', new DateTimeImmutable($tomorrow . ' 06:00:00', $tz));
    $assert(isset($silentNext['driver:' . $driverShift]), '13: once the day is over, five silent stops are reported');
    $notSignedEarly = $runReal('delivery_driver_not_signed_in', $early);
    $assert(!isset($notSignedEarly['driver:' . $driverShift]), '13: not-signed-in is quiet for a route that has not started');
    $dueEarly = new DateTimeImmutable($today . ' 04:30:00', $tz);
    $assert(!bakery_watcher_rule_due($realRules['delivery_silent_route'], ['muted' => 0, 'last_run_at' => 'x', '_last_age_s' => 90000], $dueEarly),
        '13: daily routines wait for 5 AM bakery time');

    /* --- 27: a missing price snapshot --- */
    $unpriced = $runReal('money_unpriced_lines');
    $hu = $unpriced['product:' . $unpricedProduct] ?? null;
    $assert($hu !== null && $hu['act_by'] === $tomorrow && $hu['pieces'] === 5, '27: a $0 line with no no-charge flag is asked about before routes');
    $assert(!isset($unpriced['product:' . $freeProduct]), '8/27: a no-charge line is not an unpriced line');
    $assert(!isset($unpriced['product:' . $creditProduct]), '27: a credit line is not an unpriced line');
    $assert(!isset($unpriced['product:' . $bread]), '27: priced lines are not reported');

    /* --- 28: thin history --- */
    $holidays = bakery_watcher_orders_holiday_sql($ctx0['params']['d35ago'], $today, true);
    $k = null;
    for ($try = 1; $try <= 6 && $k === null; $try++) {
        $clash = false;
        foreach ([7, 14, 21] as $back) {
            if (strpos($holidays, "'" . $day($try - $back) . "'") !== false) {
                $clash = true;
            }
        }
        if (!$clash && strpos($holidays, "'" . $day($try) . "'") === false) {
            $k = $try;
        }
    }
    if ($k === null) {
        echo "NOTE  28: every weekday in the next 6 days has a holiday in its history; skipped\n";
    } else {
        $target = $day($k);
        $mkOrder($cust[18], $target, [[$bread, 20000, 2.00]]);
        $mkOrder($cust[18], $day($k - 7), [[$bread, 50, 2.00]]);
        $mkOrder($cust[18], $day($k - 14), [[$bread, 50, 2.00]]);
        $u2 = $runReal('orders_unusual_upcoming_order');
        $assert(!in_array((string)$cust[18], $entityIds($u2['date:' . $target] ?? null, 'customer'), true),
            '28: two comparable weekdays are not enough history to call an order unusual');
        $mkOrder($cust[18], $day($k - 21), [[$bread, 50, 2.00]]);
        $u3 = $runReal('orders_unusual_upcoming_order');
        $assert(in_array((string)$cust[18], $entityIds($u3['date:' . $target] ?? null, 'customer'), true),
            '28: with the rule\'s minimum of three comparable weekdays the same order is reported');
    }

    /* --- 14: incomplete current-day data, through a real pass --- */
    $reset();
    $s = $tick(['delivery_unrouted_orders_upcoming']);
    $openBefore = (int)$scalar("SELECT COUNT(*) FROM watcher_notes WHERE rule_id = 'delivery_unrouted_orders_upcoming' AND status = 'open'");
    $assert($s['ran'] && $openBefore > 0, '14: a real pass writes the unrouted notes (' . $openBefore . ')');
    $farFuture = new DateTimeImmutable('2031-06-03 09:00:00', $tz);
    $future = $runReal('delivery_unrouted_orders_upcoming', $farFuture);
    $assert(isset($future['__nodata']), '14: a day with no orders built yet says "no source data", not "all clear"');
    $s = $tick(['delivery_unrouted_orders_upcoming'], ['now' => $farFuture]);
    $assert_eq(1, (int)($s['nodata'] ?? 0), '14: the pass counts it as no data');
    $assert_eq(0, $s['errors'], '14: no data is not an error');
    $assert_eq($openBefore, (int)$scalar("SELECT COUNT(*) FROM watcher_notes WHERE rule_id = 'delivery_unrouted_orders_upcoming' AND status = 'open'"),
        '14: the notes stay open while the source is empty');
    $assert_eq(0, (int)$scalar("SELECT COUNT(*) FROM watcher_journal WHERE rule_id = 'delivery_unrouted_orders_upcoming' AND outcome = 'cleared'"),
        '14: nothing is journaled as cleared');
    $assert_eq('unavailable', bakery_watcher_health($db)['rows']['delivery_unrouted_orders_upcoming']['state'] ?? null,
        '14: health shows the routine as unavailable');

    /* --- 6: missing evidence is never called a loss --- */
    $en = require $root . '/lang/en.php';
    $es = require $root . '/lang/es.php';
    $lossWords = '/\b(loss(es)?|losing|stolen|theft|unpaid)\b/i';
    foreach ($realRules as $id => $rule) {
        if ($rule['evidence'] !== 'missing') {
            continue;
        }
        $title = (string)($en["watcher.r.$id.title"] ?? '');
        $why = (string)preg_replace('/\bnot (proof of )?a loss\b/i', '', (string)($en["watcher.r.$id.why"] ?? ''));
        $assert(!preg_match($lossWords, $title . ' ' . $why), "6: $id (missing evidence) does not call a gap a loss");
        $assert(!preg_match('/p[ée]rdida/iu', (string)preg_replace('/\bno (es )?(prueba de )?(una )?p[ée]rdida\b/iu', '', ($es["watcher.r.$id.title"] ?? '') . ' ' . ($es["watcher.r.$id.why"] ?? ''))),
            "6: $id (missing evidence) does not call a gap a loss in Spanish");
    }

    /* --- 5: billed outside the app, against the real payment-trail routine --- */
    $trail = $realRules['cross_payment_trail_cold'] ?? null;
    $assert($trail !== null && $trail['group'] === 'payment_trail' && $trail['evidence'] === 'missing',
        '5: the payment-trail routine is in the payment_trail group with missing evidence');
    if ($trail !== null) {
        $k5 = ['status' => 'confirmed', 'kind' => 'billed_outside', 'scope_type' => 'customer', 'scope_id' => '701', 'rule_id' => null,
            'valid_from' => $today, 'valid_until' => null];
        $assert(bakery_watcher_knowledge_applies($k5, ['subject_key' => 'customer:701', 'evidence' => 'missing'], $trail, $today),
            '5: "billed outside" explains that store\'s payment-trail note');
        $assert(!bakery_watcher_knowledge_applies($k5, ['subject_key' => 'customer:702', 'evidence' => 'missing'], $trail, $today),
            '5: other stores\' payment-trail notes stay');
        $assert(!bakery_watcher_knowledge_applies($k5, ['subject_key' => 'customer:701'], $realRules['delivery_unrouted_orders_upcoming'], $today),
            '5: it does not explain that store\'s delivery findings');
    }

    /* --- links: every page a real rule links to reads the parameters it is given --- */
    $linkTargets = [];
    foreach (glob($root . '/includes/bakery_watcher_rules_*.php') as $file) {
        $src = (string)file_get_contents($file);
        $base = basename($file);
        $offset = 0;
        while (($pos = strpos($src, "'link' =>", $offset)) !== false) {
            $offset = $pos + 9;
            $line = substr_count(substr($src, 0, $pos), "\n") + 1;
            $rest = substr($src, $offset);
            $end = preg_match('/,\s*\n/', $rest, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : strlen($rest);
            preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", substr($rest, 0, $end), $lits);
            $page = null;
            foreach ($lits[1] as $lit) {
                if (preg_match('/^([a-z0-9_]+\.php)(.*)$/i', $lit, $pm)) {
                    $page = $pm[1];
                    $linkTargets["$base:$line"][$page] = $linkTargets["$base:$line"][$page] ?? [];
                    $query = $pm[2];
                } elseif ($page !== null) {
                    $query = $lit;
                } else {
                    continue;
                }
                if (preg_match_all('/(?:^|[?&])([a-z_][a-z0-9_]*)=/i', $query, $qm)) {
                    foreach ($qm[1] as $param) {
                        $linkTargets["$base:$line"][$page][$param] = true;
                    }
                }
            }
        }
        // Links kept in tables (a page with its query in one literal).
        preg_match_all("/'([a-z0-9_]+\.php)\?([^'\\s]+)'/i", $src, $all, PREG_OFFSET_CAPTURE);
        foreach ($all[1] as $i => [$page, $at]) {
            $line = substr_count(substr($src, 0, $at), "\n") + 1;
            if (preg_match_all('/(?:^|&)([a-z_][a-z0-9_]*)=/i', $all[2][$i][0], $qm)) {
                foreach ($qm[1] as $param) {
                    $linkTargets["$base:$line"][$page][$param] = true;
                }
            }
        }
    }
    $linkChecks = 0;
    $pageCode = static function (string $page) use ($root): ?string {
        $path = $root . '/' . $page;
        if (!is_file($path)) {
            return null;
        }
        $code = (string)file_get_contents($path);
        // A page often reads its parameters in a panel it includes.
        if (preg_match_all("~__DIR__\\s*\\.\\s*'/(includes/[a-z0-9_/]+\\.php)'~i", $code, $inc)) {
            foreach (array_unique($inc[1]) as $rel) {
                if (is_file($root . '/' . $rel)) {
                    $code .= (string)file_get_contents($root . '/' . $rel);
                }
            }
        }
        return $code;
    };
    foreach ($linkTargets as $where => $pages) {
        foreach ($pages as $page => $params) {
            $code = $pageCode($page);
            if ($code === null) {
                $assert(false, "links: $where points at $page, which does not exist");
                continue;
            }
            foreach (array_keys($params) as $param) {
                $linkChecks++;
                if (strpos($code, "'$param'") === false && strpos($code, "\"$param\"") === false) {
                    $assert(false, "links: $where gives $page ?$param, which the page never reads");
                }
            }
        }
    }
    $assert($linkChecks >= 40, "links: every linked page reads its query parameters ($linkChecks checked)");

    $reset();

    /* =====================================================================
     * Part 2: engine behaviour on fake rules
     * =================================================================== */
    $hits = [];
    $mode = [];
    $fakeRule = static function (string $id, array $meta) use (&$hits, &$mode): array {
        return $meta + [
            'domain' => 'orders', 'kind' => 'risk', 'cadence' => 'live', 'severity' => 2,
            'run' => static function () use ($id, &$hits, &$mode): array {
                if (($mode[$id] ?? '') === 'throw') {
                    throw new RuntimeException('boom from ' . $id);
                }
                if (($mode[$id] ?? '') === 'nodata') {
                    throw new RuntimeException(BAKERY_WATCHER_NODATA_PREFIX . ': nothing recorded');
                }
                return $hits[$id] ?? [];
            },
        ];
    };
    $use = static function (array $defs) use ($fakeRule): void {
        $rules = [];
        foreach ($defs as $id => $meta) {
            $rules[$id] = $fakeRule($id, $meta);
        }
        bakery_watcher_use_rules($rules);
    };
    $h = static fn(string $subject, array $params = [], array $extra = []): array => ['subject' => $subject, 'params' => $params] + $extra;

    /* --- 15: a failing routine keeps its notes --- */
    $use(['test_flaky' => []]);
    $hits['test_flaky'] = [$h('customer:1', ['n' => 1])];
    $tick(['test_flaky']);
    $mode['test_flaky'] = 'throw';
    $s = $tick(['test_flaky']);
    $assert_eq(1, $s['errors'], '15: the failure is counted');
    $assert_eq('open', $status('test_flaky', 'customer:1'), '15: a routine that fails keeps its note open');
    $assert_eq(0, $s['cleared'], '15: nothing is cleared by a failure');
    $assert_eq('failing', bakery_watcher_health($db)['rows']['test_flaky']['state'] ?? null, '15: health shows it failing');
    $mode['test_flaky'] = '';
    $s = $tick(['test_flaky']);
    $assert($s['new'] === 0 && $s['reopened'] === 0 && $status('test_flaky', 'customer:1') === 'open',
        '15: when it recovers the same note continues, not a new or reopened one');
    $assert_eq('ok', bakery_watcher_health($db)['rows']['test_flaky']['state'] ?? null, '15: health is ok again');

    /* --- 30: missing table and no source data --- */
    $reset();
    $use(['test_source' => []]);
    $hits['test_source'] = [$h('customer:2', ['n' => 1])];
    $tick(['test_source']);
    $use(['test_source' => ['requires' => ['no_such_table_watcher_scenario']]]);
    $s = $tick(['test_source']);
    $assert_eq(1, $s['rules_skipped'], '30: a routine whose table is missing is skipped');
    $assert_eq('open', $status('test_source', 'customer:2'), '30: its note is kept');
    $assert_eq(1, (int)$scalar("SELECT COUNT(*) FROM watcher_journal WHERE rule_id = 'test_source' AND outcome = 'skipped'"), '30: logged as skipped');
    $assert_eq('unavailable', bakery_watcher_health($db)['rows']['test_source']['state'] ?? null, '30: health: unavailable (missing table)');
    $use(['test_source' => []]);
    $mode['test_source'] = 'nodata';
    $s = $tick(['test_source']);
    $assert($s['errors'] === 0 && (int)$s['nodata'] === 1, '30: "no source data" is not an error');
    $assert_eq('open', $status('test_source', 'customer:2'), '30: no source data keeps the note');
    $assert_eq(1, (int)$scalar("SELECT COUNT(*) FROM watcher_journal WHERE rule_id = 'test_source' AND outcome = 'nodata'"), '30: logged as nodata');
    $assert_eq(0, (int)$scalar("SELECT COUNT(*) FROM watcher_journal WHERE rule_id = 'test_source' AND outcome = 'cleared'"), '30: never journaled as cleared');
    $assert_eq('unavailable', bakery_watcher_health($db)['rows']['test_source']['state'] ?? null, '30: health: unavailable (no data)');
    $mode['test_source'] = '';
    $hits['test_source'] = [];
    $tick(['test_source']);
    $assert_eq('cleared', $status('test_source', 'customer:2'), '30: a real empty answer does clear it (control)');

    /* --- 16: over the limit: held, not cleared --- */
    $reset();
    $use(['test_cap' => ['limit' => 3]]);
    $hits['test_cap'] = [];
    foreach ([1, 2, 3] as $i) {
        $hits['test_cap'][] = $h('stop:' . $i, ['i' => $i], ['severity' => 1, 'score' => $i]);
    }
    $tick(['test_cap']);
    $hits['test_cap'][] = $h('stop:u1', ['u' => 1], ['severity' => 3, 'score' => 50]);
    $hits['test_cap'][] = $h('stop:u2', ['u' => 2], ['severity' => 3, 'score' => 40]);
    $s = $tick(['test_cap']);
    $held = $db->query("SELECT subject_key FROM watcher_notes WHERE rule_id = 'test_cap' AND status = 'held' ORDER BY subject_key")->fetchAll(PDO::FETCH_COLUMN);
    $assert_eq(['stop:1', 'stop:2'], $held, '16: notes pushed past the limit by more urgent ones are held');
    $assert_eq('overflow', (string)($note('test_cap', 'stop:1')['cleared_reason'] ?? ''), '16: held notes say why (overflow)');
    $assert_eq(0, $s['cleared'], '16: the pass does not count them as cleared');
    $heldIds = array_map(static fn(string $sk): int => (int)$note('test_cap', $sk)['id'], ['stop:1', 'stop:2']);
    $assert_eq(0, (int)$scalar('SELECT COUNT(*) FROM watcher_journal WHERE outcome = \'cleared\' AND note_id IN (' . implode(',', $heldIds) . ')'),
        '16: held notes are never journaled as cleared');
    $assert_eq(3, (int)$scalar("SELECT last_shown FROM watcher_rule_state WHERE rule_id = 'test_cap'"), '16: last_shown records the 3 kept visible');
    $board = array_values(array_filter(bakery_watcher_rule_board($db), static fn(array $r): bool => $r['id'] === 'test_cap'))[0] ?? [];
    $assert_eq(2, $board['held_notes'] ?? null, '16: the Routines tab counts 2 held');
    $ideaSubjects = array_column(bakery_watcher_load_notes($db, 'ideas'), 'subject_key');
    $assert(!in_array('stop:1', $ideaSubjects, true) && in_array('stop:u1', $ideaSubjects, true), '16: held notes are out of sight; the urgent ones show');
    array_splice($hits['test_cap'], 3); // the urgent ones go away
    $s = $tick(['test_cap']);
    $assert($status('test_cap', 'stop:1') === 'open' && $status('test_cap', 'stop:2') === 'open', '16: held notes return when places free up');
    $assert_eq(0, (int)$scalar('SELECT COUNT(*) FROM watcher_journal WHERE outcome = \'reopened\' AND note_id IN (' . implode(',', $heldIds) . ')'),
        '16: they return without "reopened"');
    $assert_eq(2, (int)$scalar('SELECT COUNT(*) FROM watcher_journal WHERE outcome = \'new\' AND note_id IN (' . implode(',', $heldIds) . ')'),
        '16: and are still the same notes (one "new" each)');
    $assert_eq('cleared', $status('test_cap', 'stop:u1'), '16: the urgent ones that went away are cleared (control)');

    /* --- review findings: a resolved note that returns past the limit is never "resolved" --- */
    $doneId = (int)$note('test_cap', 'stop:3')['id'];
    bakery_watcher_note_act($db, $doneId, 'done', 1, [], 'administrator');
    $hits['test_cap'] = [$h('stop:1', ['i' => 1], ['severity' => 1, 'score' => 1]), $h('stop:2', ['i' => 2], ['severity' => 1, 'score' => 2])];
    $tick(['test_cap']);
    $assert('done' === $status('test_cap', 'stop:3') && 'gone' === (string)$note('test_cap', 'stop:3')['cleared_reason'],
        'review: Done and then gone is recorded as verified gone');
    // stop:u1 was cleared; now it and stop:3 come back while the routine is full of more urgent findings.
    $hits['test_cap'] = [
        $h('stop:x1', ['x' => 1], ['severity' => 3, 'score' => 9]), $h('stop:x2', ['x' => 2], ['severity' => 3, 'score' => 8]),
        $h('stop:x3', ['x' => 3], ['severity' => 3, 'score' => 7]),
        $h('stop:u1', ['u' => 1], ['severity' => 1, 'score' => 1]), $h('stop:3', ['i' => 3], ['severity' => 1, 'score' => 3]),
    ];
    $tick(['test_cap']);
    foreach (['stop:u1', 'stop:3'] as $sk) {
        $row = $note('test_cap', $sk);
        $assert($row['status'] === 'held' && $row['cleared_reason'] === 'overflow' && $row['cleared_at'] === null,
            "review: $sk came back while the routine was full: held, no longer reported as resolved");
    }
    $good = bakery_watcher_briefing($db, 0, 7, false)['good'];
    $assert(!in_array('stop:3', array_column($good, 'subject_key'), true) && !in_array('stop:u1', array_column($good, 'subject_key'), true),
        'review: the Briefing\'s "going well" never lists a problem that is true again');

    /* --- review findings: a snooze that outlives its condition clears when it ends --- */
    $reset();
    $use(['test_sn' => []]);
    $hits['test_sn'] = [$h('customer:5', ['n' => 1])];
    $tick(['test_sn']);
    $sid = (int)$note('test_sn', 'customer:5')['id'];
    bakery_watcher_note_act($db, $sid, 'snooze', 1, ['days' => 7], 'administrator');
    $hits['test_sn'] = [];
    $tick(['test_sn']);
    $assert_eq('snoozed', $status('test_sn', 'customer:5'), 'review: a holding snooze stays while the condition is gone');
    $db->exec("UPDATE watcher_notes SET snooze_until = '2000-01-01' WHERE id = $sid");
    $tick(['test_sn']);
    $assert_eq('cleared', $status('test_sn', 'customer:5'), 'review: when the snooze ends and the condition is still gone, it clears');
    $assert_eq(0, bakery_watcher_counts($db)['snoozed_count'], 'review: nothing stays in the Snoozed badge');

    /* --- review findings: an explanation that ends while the routine is full --- */
    $reset();
    $use(['test_ex' => ['limit' => 1]]);
    $hits['test_ex'] = [$h('customer:9', ['n' => 1], ['severity' => 1])];
    $tick(['test_ex']);
    $kx = bakery_watcher_knowledge_propose($db, ['kind' => 'expected', 'rule_id' => 'test_ex', 'scope_type' => 'customer', 'scope_id' => '9'], 1, true);
    $assert_eq('explained', $status('test_ex', 'customer:9'), 'review: confirmed explanation applies at once');
    $assert_eq(1, (int)$scalar("SELECT COUNT(*) FROM watcher_journal WHERE outcome = 'explained' AND note_id = " . (int)$note('test_ex', 'customer:9')['id']),
        'review: the history shows when it became explained');
    $hits['test_ex'][] = $h('customer:8', ['n' => 2], ['severity' => 3]);
    $s = $tick(['test_ex']);
    $assert_eq(0, $s['new'] - 1, 'review: only the visible new finding counts as new');
    $kRow = $db->query('SELECT rev FROM watcher_knowledge WHERE id = ' . (int)$kx)->fetch(PDO::FETCH_ASSOC);
    bakery_watcher_knowledge_action($db, (int)$kx, 'revoke', 1, (int)$kRow['rev']);
    $tick(['test_ex']);
    $row = $note('test_ex', 'customer:9');
    $assert($row['status'] === 'held' && $row['knowledge_id'] === null,
        'review: revoked while the routine is full: held, and no longer credited to the revoked explanation');

    /* --- 17: snooze, disappear, return --- */
    $reset();
    $use(['test_snooze' => []]);
    $hits['test_snooze'] = [$h('customer:3', ['n' => 1])];
    $tick(['test_snooze']);
    $sid = (int)$note('test_snooze', 'customer:3')['id'];
    $assert(bakery_watcher_note_act($db, $sid, 'snooze', 1, ['days' => 7], 'administrator')['ok'], '17: snoozed for 7 days');
    $hits['test_snooze'] = [];
    $tick(['test_snooze']);
    $assert_eq('snoozed', $status('test_snooze', 'customer:3'), '17: a snoozed finding that goes away stays snoozed until its date');
    $hits['test_snooze'] = [$h('customer:3', ['n' => 1])];
    $tick(['test_snooze']);
    $row = $note('test_snooze', 'customer:3');
    $assert($row['status'] === 'snoozed' && $row['cleared_at'] === null, '17: when it returns within the snooze it stays snoozed and is current again');
    $assert_eq(0, count($journalFor($sid, 'reopened')), '17: no reopen while snoozed');
    $hits['test_snooze'] = [];
    $tick(['test_snooze']);
    $db->exec("UPDATE watcher_notes SET snooze_until = '2000-01-01' WHERE id = $sid");
    $tick(['test_snooze']);
    $assert_eq('cleared', $status('test_snooze', 'customer:3'),
        '17: a snooze that ran out while the finding was gone ends as cleared, not snoozed forever');
    $hits['test_snooze'] = [$h('customer:3', ['n' => 2])];
    $tick(['test_snooze']);
    $assert_eq('open', $status('test_snooze', 'customer:3'), '17: it reopens when it returns after the snooze');
    $assert_eq(1, count($journalFor($sid, 'reopened')), '17: the return is journaled once as reopened');

    /* --- 18: an answered question whose evidence changed --- */
    $reset();
    $use(['test_question' => ['kind' => 'question']]);
    $hits['test_question'] = [$h('customer:4', ['n' => 1])];
    $tick(['test_question']);
    $qid = (int)$note('test_question', 'customer:4')['id'];
    $r = bakery_watcher_note_act($db, $qid, 'answer', 1, ['answer' => 'They close early on holidays'], 'administrator');
    $assert($r['ok'], '18: the answer is saved');
    $row = $note('test_question', 'customer:4');
    $assert_eq($row['params_json'], $row['answered_params_json'], '18: the answer records the numbers it answered');
    $assert(in_array($qid, array_map('intval', array_column(bakery_watcher_load_notes($db, 'answered'), 'id')), true), '18: it moves to Answered');
    $tick(['test_question']);
    $row = $note('test_question', 'customer:4');
    $assert_eq($row['params_json'], $row['answered_params_json'], '18: same evidence, nothing to point out');
    $hits['test_question'] = [$h('customer:4', ['n' => 9])];
    $tick(['test_question']);
    $row = $note('test_question', 'customer:4');
    $assert($row['answered_params_json'] === '{"n":1}' && $row['params_json'] === '{"n":9}',
        '18: after the evidence changed, the answered numbers differ from the current ones');

    /* --- 19: an expired explanation; contradicted evidence --- */
    $reset();
    $use(['test_explain' => []]);
    $hits['test_explain'] = [$h('customer:5', ['n' => 1], ['severity' => 2]), $h('customer:6', ['n' => 1], ['severity' => 2])];
    $tick(['test_explain']);
    $eid = (int)$note('test_explain', 'customer:5')['id'];
    $r = bakery_watcher_note_act($db, $eid, 'not_useful', 1, ['reason' => 'expected', 'apply' => 1, 'until' => $today, 'answer' => 'Closed for remodel'], 'administrator');
    $assert($r['ok'] && $r['knowledge_id'] !== null, '19: an administrator records a confirmed explanation');
    $assert_eq('explained', $status('test_explain', 'customer:5'), '19: the note is explained at once');
    $assert_eq('open', $status('test_explain', 'customer:6'), '19: another store is not');
    $tick(['test_explain']);
    $assert_eq('explained', $status('test_explain', 'customer:5'), '19: it stays explained while the explanation lasts');
    $db->prepare('UPDATE watcher_knowledge SET valid_until = ? WHERE id = ?')->execute([$day(-1), (int)$r['knowledge_id']]);
    $tick(['test_explain']);
    $assert_eq('open', $status('test_explain', 'customer:5'), '19: after the explanation ends the note reopens');
    $rj = $journalFor($eid, 'reopened');
    $assert(count($rj) === 1 && $rj[0]['detail'] === 'explanation ended', '19: the reason is "explanation ended"');
    $eid6 = (int)$note('test_explain', 'customer:6')['id'];
    bakery_watcher_note_act($db, $eid6, 'not_useful', 1, ['reason' => 'expected', 'apply' => 1], 'administrator');
    $assert_eq('explained', $status('test_explain', 'customer:6'), '19: a second explanation without an end date');
    $hits['test_explain'] = [$h('customer:6', ['n' => 1], ['severity' => 3])];
    $tick(['test_explain']);
    $rj = $journalFor($eid6, 'reopened');
    $assert($status('test_explain', 'customer:6') === 'open' && count($rj) === 1 && $rj[0]['detail'] === 'evidence changed since the explanation',
        '19: a finding that got more serious than when it was explained comes back');

    /* --- 10 and 12: owner knowledge with scopes and end dates --- */
    $reset();
    $use([
        'test_kept' => ['group' => 'orders_vs_kept'],
        'test_plain' => [],
        'test_deliv' => ['domain' => 'delivery'],
        'test_money' => ['domain' => 'money'],
    ]);
    $hits['test_kept'] = [
        $h('driver:77', ['n' => 1], ['entities' => ['driver' => 77, 'customer' => 501]]),
        $h('driver:78', ['n' => 1], ['entities' => ['driver' => 78]]),
        $h('customer:502', ['n' => 1]),
    ];
    $hits['test_plain'] = [$h('driver:77', ['n' => 1])];
    $hits['test_deliv'] = [$h('customer:601', ['n' => 1]), $h('customer:602', ['n' => 1])];
    $hits['test_money'] = [$h('customer:601', ['n' => 1])];
    $tick(['test_kept', 'test_plain', 'test_deliv', 'test_money']);
    $kid = bakery_watcher_knowledge_propose($db, ['kind' => 'redistributes', 'scope_type' => 'driver', 'scope_id' => '77'], 1, true);
    $assert($kid !== null, '10: "redistributes" is a knowledge kind the Watcher accepts');
    $assert_eq('explained', $status('test_kept', 'driver:77'), '10: a driver who moves bread between stores on purpose explains the kept-vs-ordered finding');
    $assert_eq('open', $status('test_kept', 'driver:78'), '10: another driver\'s finding stays');
    $assert_eq('open', $status('test_plain', 'driver:77'), '10: the same driver\'s findings in other routines stay');
    bakery_watcher_knowledge_propose($db, ['kind' => 'redistributes', 'scope_type' => 'customer', 'scope_id' => '502'], 1, true);
    $assert_eq('explained', $status('test_kept', 'customer:502'), '10: a store scope works too');
    $kc = bakery_watcher_knowledge_propose($db, ['kind' => 'closed', 'scope_type' => 'customer', 'scope_id' => '601', 'valid_until' => $day(3)], 1, true);
    $assert_eq('explained', $status('test_deliv', 'customer:601'), '12: a store closed for the holidays explains its delivery finding');
    $assert_eq('open', $status('test_deliv', 'customer:602'), '12: other stores are not covered');
    $assert_eq('open', $status('test_money', 'customer:601'), '12: its money findings are not covered');
    $tick(['test_kept', 'test_plain', 'test_deliv', 'test_money']);
    $assert($status('test_deliv', 'customer:601') === 'explained' && $status('test_kept', 'driver:77') === 'explained', '10/12: explanations hold across a pass');
    $kRow = $db->query('SELECT * FROM watcher_knowledge WHERE id = ' . (int)$kc)->fetch(PDO::FETCH_ASSOC);
    $assert($kRow['valid_from'] === $today && $kRow['valid_until'] === $day(3), '12: the closure has a start and an end date');
    $assert_eq('ok', bakery_watcher_knowledge_action($db, (int)$kc, 'until', 1, (int)$kRow['rev'], $day(-1)), '12: the closure is ended');
    $assert_eq('open', $status('test_deliv', 'customer:601'), '12: when the closure ends, its findings are open again');
    $tick(['test_kept', 'test_plain', 'test_deliv', 'test_money']);
    $assert_eq('open', $status('test_deliv', 'customer:601'), '12: and stay open on the next pass');
    $assert_eq(null, bakery_watcher_knowledge_propose($db, ['kind' => 'closed', 'scope_type' => 'customer', 'scope_id' => '601', 'valid_until' => 'next week'], 1, true),
        '12: an end date that is not a date is refused');

    /* --- 5: billed outside through the engine --- */
    $reset();
    $use([
        'test_trail' => ['domain' => 'money', 'group' => 'payment_trail', 'evidence' => 'missing'],
        'test_trail_q' => ['domain' => 'money', 'group' => 'payment_trail', 'evidence' => 'question', 'kind' => 'question'],
    ]);
    $hits['test_trail'] = [$h('customer:701', ['n' => 1], ['amount' => 300]), $h('customer:702', ['n' => 1], ['amount' => 200])];
    $hits['test_trail_q'] = [$h('customer:701', ['n' => 1])];
    $tick(['test_trail', 'test_trail_q']);
    $tid = (int)$note('test_trail', 'customer:701')['id'];
    $r = bakery_watcher_note_act($db, $tid, 'answer', 1, ['choice' => 'outside', 'answer' => 'Paid by check monthly', 'apply' => 1], 'administrator');
    $kRow = $db->query('SELECT * FROM watcher_knowledge WHERE id = ' . (int)$r['knowledge_id'])->fetch(PDO::FETCH_ASSOC);
    // By default an answer covers only the finding it answers, in the routine that asked.
    $assert($kRow && $kRow['kind'] === 'billed_outside' && $kRow['scope_type'] === 'subject' && $kRow['scope_id'] === 'customer:701'
        && $kRow['rule_id'] === 'test_trail', '5: "billed outside" is recorded for that finding and that routine');
    $assert_eq('explained', $status('test_trail', 'customer:701'), '5: its payment-trail note is explained');
    $assert_eq('open', $status('test_trail', 'customer:702'), '5: other stores stay');
    $assert_eq('open', $status('test_trail_q', 'customer:701'), '5: another routine about the same store stays');
    $tick(['test_trail', 'test_trail_q']);
    $assert_eq('explained', $status('test_trail', 'customer:701'), '5: still explained after a pass');
    // Widening is the person's explicit choice: the whole store, still only the routine that asked.
    $qid = (int)$note('test_trail_q', 'customer:701')['id'];
    $r = bakery_watcher_note_act($db, $qid, 'answer', 1, ['choice' => 'outside', 'apply' => 1, 'scope' => 'entity'], 'administrator');
    $kRow = $db->query('SELECT * FROM watcher_knowledge WHERE id = ' . (int)$r['knowledge_id'])->fetch(PDO::FETCH_ASSOC);
    $assert($kRow && $kRow['scope_type'] === 'customer' && $kRow['scope_id'] === '701' && $kRow['rule_id'] === 'test_trail_q',
        '5: "for the whole store" widens to the store, for the routine that asked');
    $assert_eq('explained', $status('test_trail_q', 'customer:701'), '5: the answered question is explained');
    // "An exception this time" is narrow and ends by itself.
    $hits['test_trail'][] = $h('customer:703', ['n' => 1], ['amount' => 50]);
    $tick(['test_trail']);
    $eid = (int)$note('test_trail', 'customer:703')['id'];
    $r = bakery_watcher_note_act($db, $eid, 'answer', 1, ['choice' => 'exception', 'apply' => 1, 'scope' => 'entity'], 'administrator');
    $kRow = $db->query('SELECT * FROM watcher_knowledge WHERE id = ' . (int)$r['knowledge_id'])->fetch(PDO::FETCH_ASSOC);
    $assert($kRow && $kRow['scope_type'] === 'subject' && !empty($kRow['valid_until']),
        '5: "an exception this time" covers this finding only and has an end date');

    /* --- knowledge: proposals wait for an administrator; revoke reopens --- */
    $reset();
    $use(['test_kp' => []]);
    $hits['test_kp'] = [$h('customer:801', ['n' => 1]), $h('customer:802', ['n' => 1])];
    $tick(['test_kp']);
    $kpid = (int)$note('test_kp', 'customer:801')['id'];
    $r = bakery_watcher_note_act($db, $kpid, 'answer', 5, ['choice' => 'expected', 'answer' => 'Seasonal', 'apply' => 1], 'manager');
    $assert($r['ok'] && $r['knowledge_id'] !== null, 'knowledge: a manager\'s explanation is recorded');
    $kRow = $db->query('SELECT * FROM watcher_knowledge WHERE id = ' . (int)$r['knowledge_id'])->fetch(PDO::FETCH_ASSOC);
    $assert_eq('proposed', $kRow['status'], 'knowledge: a manager\'s explanation stays proposed, even when it asks to apply');
    $assert_eq('open', $status('test_kp', 'customer:801'), 'knowledge: a proposal changes nothing');
    $tick(['test_kp']);
    $assert_eq('open', $status('test_kp', 'customer:801'), 'knowledge: still nothing after a pass');
    $assert_eq('conflict', bakery_watcher_knowledge_action($db, (int)$kRow['id'], 'confirm', 1, (int)$kRow['rev'] + 1),
        'knowledge: a confirm with a stale rev is refused');
    $assert_eq('ok', bakery_watcher_knowledge_action($db, (int)$kRow['id'], 'confirm', 1, (int)$kRow['rev']), 'knowledge: an administrator confirms');
    $assert_eq('explained', $status('test_kp', 'customer:801'), 'knowledge: once confirmed, the note is explained');
    $assert_eq('open', $status('test_kp', 'customer:802'), 'knowledge: only the explained store');
    $kRow = $db->query('SELECT * FROM watcher_knowledge WHERE id = ' . (int)$kRow['id'])->fetch(PDO::FETCH_ASSOC);
    $assert_eq('ok', bakery_watcher_knowledge_action($db, (int)$kRow['id'], 'revoke', 1, (int)$kRow['rev']), 'knowledge: revoke');
    $assert_eq('open', $status('test_kp', 'customer:801'), 'knowledge: revoking reopens the notes it explained');
    $tick(['test_kp']);
    $assert_eq('open', $status('test_kp', 'customer:801'), 'knowledge: and they stay open');

    /* --- 20 and 21: protected routines and manual unmute --- */
    $reset();
    $use(['test_guard' => ['protected' => true], 'test_noisy' => [], 'test_other' => []]);
    $hits['test_guard'] = [];
    $hits['test_noisy'] = [];
    for ($i = 1; $i <= BAKERY_WATCHER_AUTO_MUTE_NOT_USEFUL; $i++) {
        $hits['test_guard'][] = $h('stop:' . $i, ['i' => $i]);
        $hits['test_noisy'][] = $h('stop:' . $i, ['i' => $i]);
    }
    $tick(['test_guard', 'test_noisy']);
    $voteAll = static function (string $rule) use ($db): void {
        foreach ($db->query('SELECT id FROM watcher_notes WHERE rule_id = ' . $db->quote($rule))->fetchAll(PDO::FETCH_COLUMN) as $vid) {
            bakery_watcher_note_act($db, (int)$vid, 'not_useful', 1, ['reason' => 'wrong'], 'administrator');
        }
    };
    $voteAll('test_guard');
    $voteAll('test_noisy');
    $tick(['test_other']);
    $muted = static fn(string $rule): int => (int)$scalar('SELECT COALESCE(MAX(muted), 0) FROM watcher_rule_state WHERE rule_id = ' . $db->quote($rule));
    $assert_eq(0, $muted('test_guard'), '20: five administrator "wrong" votes never quiet a protected routine');
    $assert_eq(0, (int)$scalar("SELECT COUNT(*) FROM watcher_journal WHERE rule_id = 'test_guard' AND outcome = 'muted'"), '20: no auto-mute is logged for it');
    $assert_eq(2, $muted('test_noisy'), '20: the same votes do quiet an ordinary routine (control)');
    $assert(!bakery_watcher_rule_mute($db, 'test_guard', true, 1), '20: muting a protected routine without confirmation is refused');
    $assert_eq(0, $muted('test_guard'), '20: still on');
    $assert(bakery_watcher_rule_mute($db, 'test_guard', true, 1, true), '20: with confirmation it can be muted');
    $assert_eq(1, $muted('test_guard'), '20: muted by hand');
    bakery_watcher_rule_mute($db, 'test_guard', false, 1);
    $assert(bakery_watcher_rule_mute($db, 'test_noisy', false, 1), '21: the owner turns the quieted routine back on');
    sleep(1); // the unmute stamp must be later than the old votes
    $tick(['test_other']);
    $tick(['test_other']);
    $assert_eq(0, $muted('test_noisy'), '21: a manual unmute sticks: the spent votes do not quiet it again');
    $assert_eq(0, (int)$scalar("SELECT COUNT(*) FROM watcher_journal WHERE rule_id = 'test_noisy' AND outcome = 'muted' AND id > (SELECT MAX(id) FROM watcher_journal WHERE rule_id = 'test_noisy' AND outcome = 'unmuted')"),
        '21: no new auto-mute after the unmute');
    sleep(1);
    $voteAll('test_noisy');
    $tick(['test_other']);
    $assert_eq(2, $muted('test_noisy'), '21: five fresh "wrong" votes after the unmute can quiet it again (learning still works)');

    /* --- 22: two managers on the same note --- */
    $reset();
    $use(['test_race' => []]);
    $hits['test_race'] = [$h('customer:9', ['n' => 1])];
    $tick(['test_race']);
    $row = $note('test_race', 'customer:9');
    $rid = (int)$row['id'];
    $rev = (int)$row['rev'];
    $first = bakery_watcher_note_act($db, $rid, 'done', 11, ['rev' => $rev], 'manager');
    $second = bakery_watcher_note_act($db, $rid, 'snooze', 12, ['rev' => $rev, 'days' => 7], 'manager');
    $assert($first['ok'], '22: the first manager\'s action is accepted');
    $assert(!$second['ok'] && ($second['error'] ?? '') === 'conflict', '22: the second, with the rev it saw, gets "conflict"');
    $assert_eq('done', (string)($second['note']['status'] ?? ''), '22: the conflict answer shows what the first person did');
    $assert_eq('done', $status('test_race', 'customer:9'), '22: the first person\'s status wins');
    $assert_eq(11, (int)$note('test_race', 'customer:9')['feedback_by_user_id'], '22: and their name stays on it');
    $assert_eq(1, (int)$scalar("SELECT COUNT(*) FROM watcher_feedback WHERE note_id = $rid"), '22: the refused action leaves no vote');
    $third = bakery_watcher_note_act($db, $rid, 'reopen', 12, ['rev' => (int)$second['note']['rev']], 'manager');
    $assert($third['ok'], '22: with the fresh rev the second manager can act');

    /* --- 23: failed feedback changes nothing --- */
    $reset();
    $use(['test_bad' => []]);
    $hits['test_bad'] = [$h('customer:10', ['n' => 1])];
    $tick(['test_bad']);
    $bid = (int)$note('test_bad', 'customer:10')['id'];
    $snapshot = static function () use ($db, $bid): string {
        $n = $db->query("SELECT status, rev, feedback, feedback_at, answer_text, answer_choice, work_state, snooze_until FROM watcher_notes WHERE id = $bid")->fetch(PDO::FETCH_ASSOC);
        $f = $db->query('SELECT COUNT(*) FROM watcher_feedback')->fetchColumn();
        $j = $db->query("SELECT COUNT(*) FROM watcher_journal WHERE outcome = 'person'")->fetchColumn();
        $k = $db->query('SELECT COUNT(*) FROM watcher_knowledge')->fetchColumn();
        return json_encode([$n, $f, $j, $k]);
    };
    $bad = [
        'an unknown action' => ['delete_everything', []],
        'an invalid reason' => ['not_useful', ['reason' => 'because_i_said_so']],
        'an invalid answer choice' => ['answer', ['choice' => 'maybe', 'answer' => 'text']],
        'an invalid work state' => ['work', ['state' => 'sleeping']],
        'an empty answer' => ['answer', ['answer' => '   ']],
    ];
    foreach ($bad as $label => [$action, $input]) {
        $before = $snapshot();
        $res = bakery_watcher_note_act($db, $bid, $action, 1, $input, 'administrator');
        $assert(!$res['ok'], "23: $label returns ok=false");
        $assert_eq($before, $snapshot(), "23: $label changes nothing");
    }
    $missing = bakery_watcher_note_act($db, 999999999, 'done', 1, [], 'administrator');
    $assert(!$missing['ok'] && ($missing['error'] ?? '') === 'missing', '23: an unknown note returns "missing"');
    $assert(bakery_watcher_note_act($db, $bid, 'not_useful', 1, [], 'administrator')['ok'], '23: a vote with no reason (the schema 140 call) still works');

    /* --- 25: the journal keeps what it said at the time --- */
    $reset();
    $use(['test_history' => []]);
    $hits['test_history'] = [$h('customer:11', ['n' => 5])];
    $tick(['test_history']);
    $hid = (int)$note('test_history', 'customer:11')['id'];
    $hits['test_history'] = [$h('customer:11', ['n' => 9])];
    $tick(['test_history']);
    $newEvent = $journalFor($hid, 'new')[0] ?? [];
    $changedEvent = $journalFor($hid, 'changed')[0] ?? [];
    $assert_eq('{"n":5}', $newEvent['params_json'] ?? null, '25: the "new" event keeps its original numbers');
    $assert_eq('{"n":9}', (string)$note('test_history', 'customer:11')['params_json'], '25: the note shows the new numbers');
    $assert(($changedEvent['prev_params_json'] ?? '') === '{"n":5}' && ($changedEvent['params_json'] ?? '') === '{"n":9}',
        '25: the "changed" event keeps both');
    $logged = array_values(array_filter(bakery_watcher_load_journal($db, 50, false, 0, $hid), static fn(array $r): bool => $r['outcome'] === 'new'));
    $assert(isset($logged[0]) && $logged[0]['current_numbers'] === false && $logged[0]['params_json'] === '{"n":5}',
        '25: the Reasoning tab shows the old event with its own numbers');

    /* --- 26: two routines, one exposure: the largest amount, never the sum --- */
    $reset();
    $use(['test_inv_a' => ['domain' => 'money'], 'test_inv_b' => ['domain' => 'delivery'], 'test_inv_c' => []]);
    $hits['test_inv_a'] = [$h('customer:990001', ['n' => 1], ['amount' => 120])];
    $hits['test_inv_b'] = [$h('stop:1', ['n' => 1], ['amount' => 300, 'entities' => ['customer' => 990001]])];
    $hits['test_inv_c'] = [$h('customer:990002', ['n' => 1], ['amount' => 500])];
    $tick(['test_inv_a', 'test_inv_b', 'test_inv_c']);
    $cards = bakery_watcher_investigations($db, bakery_watcher_load_notes($db, 'all_open'));
    $byKey = array_column($cards, null, 'key');
    $card = $byKey['customer:990001'] ?? null;
    $assert($card !== null && $card['routines'] === 2, '26: two routines pointing at one store make one investigation');
    $assert_eq(300.0, $card['largest_amount'] ?? null, '26: the investigation shows the largest single amount ($300), not the $420 sum');
    $assert(!isset($byKey['customer:990002']), '26: one routine alone is not an investigation');

    /* --- 29: one big issue among hundreds of minor ones --- */
    $reset();
    $use([
        'test_minor' => ['kind' => 'tip', 'severity' => 1, 'limit' => 400],
        'test_big' => ['kind' => 'risk', 'severity' => 3, 'evidence' => 'verified', 'window' => 'before_routes'],
        'test_urgent' => ['kind' => 'risk', 'severity' => 3, 'evidence' => 'estimate', 'limit' => 20],
    ]);
    $hits['test_minor'] = [];
    for ($i = 1; $i <= 300; $i++) {
        $hits['test_minor'][] = $h('stop:' . $i, ['i' => $i], ['score' => $i]);
    }
    $hits['test_big'] = [$h('customer:12', ['n' => 1], ['amount' => 2000, 'act_by' => $tomorrow])];
    $hits['test_urgent'] = [];
    for ($i = 1; $i <= 9; $i++) {
        $hits['test_urgent'][] = $h('customer:' . (100 + $i), ['i' => $i], ['amount' => 100]);
    }
    $tick(['test_minor', 'test_big', 'test_urgent']);
    $assert_eq(300, (int)$scalar("SELECT COUNT(*) FROM watcher_notes WHERE rule_id = 'test_minor' AND status = 'open'"), '29: 300 minor findings are open');
    $brief = bakery_watcher_briefing($db, 990050, 7, false);
    $assert_eq('test_big', $brief['decide'][0]['rule_id'] ?? null, '29: the high-impact finding ranks first in the briefing');
    $assert_eq(7, count($brief['decide']), '29: the briefing shows its top 7');
    $assert_eq(0, count(array_filter($brief['decide'], static fn(array $n): bool => $n['rule_id'] === 'test_minor')), '29: no minor finding reaches the top');
    $assert_eq(3, $brief['urgent_extra'], '29: the 3 urgent findings beyond the top are counted, not hidden');

    /* --- priority: verified and due tomorrow beats a big historical estimate --- */
    $now = new DateTimeImmutable($today . ' 09:00:00', $tz);
    $dueTomorrow = ['kind' => 'risk', 'severity' => 2, 'evidence' => 'verified', 'window' => 'before_routes', 'act_by' => $tomorrow, 'amount' => '100.00'];
    $oldEstimate = ['kind' => 'risk', 'severity' => 2, 'evidence' => 'estimate', 'window' => 'anytime', 'act_by' => $day(-40), 'amount' => '5000.00'];
    $oldEstimate3 = ['severity' => 3] + $oldEstimate;
    $pt = bakery_watcher_priority($dueTomorrow, null, $now)['score'];
    $assert($pt > bakery_watcher_priority($oldEstimate, null, $now)['score'], 'priority: a verified finding due tomorrow ranks above a $5,000 historical estimate');
    $assert($pt > bakery_watcher_priority($oldEstimate3, null, $now)['score'], 'priority: even when the estimate is marked urgent');
    $missingEv = bakery_watcher_priority(['kind' => 'risk', 'severity' => 2, 'evidence' => 'missing', 'amount' => '5000.00'], null, $now);
    $verifiedEv = bakery_watcher_priority(['kind' => 'risk', 'severity' => 2, 'evidence' => 'verified', 'amount' => '5000.00'], null, $now);
    $reasonKeys = array_column($missingEv['reasons'], 0);
    $assert(!in_array('watcher.why_now.money', $reasonKeys, true), '6: incomplete billing evidence is never given the verified-money reason');
    $assert($missingEv['score'] < $verifiedEv['score'], '6: missing evidence weighs less than the same verified amount');

    /* --- 6: a finding with missing evidence keeps that label --- */
    $reset();
    $use(['test_gap' => ['domain' => 'money', 'evidence' => 'missing']]);
    $hits['test_gap'] = [$h('customer:13', ['n' => 1], ['amount' => 640])];
    $tick(['test_gap']);
    $assert_eq('missing', (string)$note('test_gap', 'customer:13')['evidence'], '6: the note is stored as missing evidence, not a verified loss');
    $loaded = bakery_watcher_load_notes($db, 'ideas', ['evidence' => 'missing']);
    $assert(count($loaded) === 1 && $loaded[0]['evidence'] === 'missing', '6: it can be filtered as missing evidence');
    $loaded = bakery_watcher_load_notes($db, 'ideas', ['evidence' => 'verified']);
    $assert_eq(0, count($loaded), '6: it is not listed among verified findings');

    /* --- 11: Pacific midnight --- */
    $utc = new DateTimeZone('UTC');
    $c = bakery_watcher_context(new DateTimeImmutable('2026-12-27 07:30:00', $utc));
    $assert($c['params']['today'] === '2026-12-26' && $c['params']['hour'] === 23 && $c['params']['tomorrow'] === '2026-12-27',
        '11: 07:30 UTC is still the previous Pacific day (23:30 PST)');
    $assert_eq(6, $c['params']['dow'], '11: and its weekday (Saturday)');
    $c = bakery_watcher_context(new DateTimeImmutable('2026-12-27 08:30:00', $utc));
    $assert($c['params']['today'] === '2026-12-27' && $c['params']['hour'] === 0, '11: 08:30 UTC is the new Pacific day');
    $c = bakery_watcher_context(new DateTimeImmutable('2026-07-01 06:30:00', $utc));
    $assert($c['params']['today'] === '2026-06-30' && $c['params']['hour'] === 23, '11: in summer (PDT) 06:30 UTC is still the previous day');
    $c = bakery_watcher_context(new DateTimeImmutable('2026-07-01 07:30:00', $utc));
    $assert_eq('2026-07-01', $c['params']['today'], '11: and 07:30 UTC is the next one');
    $late = bakery_watcher_priority(['kind' => 'risk', 'severity' => 2, 'act_by' => '2026-12-26', 'window' => 'anytime'], null,
        new DateTimeImmutable('2026-12-27 07:30:00', $utc));
    $assert(in_array('watcher.why_now.today', array_column($late['reasons'], 0), true), '11: a finding for the 26th is "today" at 07:30 UTC on the 27th');

    /* --- since your last visit --- */
    $reset();
    $use(['test_visit' => []]);
    $amounts = ['a' => 100, 'b' => 100, 'c' => 100, 'r' => 100, 'e' => 100];
    $visitHits = static function (array $amounts, array $labels = []) use ($h): array {
        $out = [];
        foreach ($amounts as $k => $amount) {
            $out[] = $h('customer:' . (ord($k) + 1000), ['amount' => $amount, 'label' => $labels[$k] ?? 'x'], ['amount' => $amount]);
        }
        return $out;
    };
    $hits['test_visit'] = $visitHits($amounts);
    $tick(['test_visit']);
    unset($amounts['r']);
    $hits['test_visit'] = $visitHits($amounts); // r goes away before the first visit
    $tick(['test_visit']);
    $user = 990061;
    $v1 = bakery_watcher_since_last_visit($db, $user, true);
    $assert($v1['first_visit'] === true && array_sum($v1['counts']) === 0, 'since: a first visit lists nothing');
    $db->exec("UPDATE watcher_user_state SET seen_at = NOW() - INTERVAL 30 MINUTE WHERE user_id = $user");
    $amounts = ['a' => 200, 'b' => 50, 'r' => 100, 'e' => 100, 'n' => 100];
    $hits['test_visit'] = $visitHits($amounts, ['e' => 'renamed']); // c goes, r returns, n is new
    $tick(['test_visit']);
    $v2 = bakery_watcher_since_last_visit($db, $user, true);
    $assert_eq(['new' => 1, 'worse' => 1, 'better' => 1, 'back' => 1, 'resolved' => 1], $v2['counts'],
        'since: new, worse (up), better (down), back and resolved are each counted once; a change that is neither up nor down is not');
    $assert($v2['first_visit'] === false && count($v2['worse']) === 1 && $v2['worse'][0]['note_id'] === (int)$note('test_visit', 'customer:1097')['id'],
        'since: "worse" is the store whose amount went up');
    $v3 = bakery_watcher_since_last_visit($db, $user, true);
    $assert_eq($v2['counts'], $v3['counts'], 'since: a quick second visit within 20 minutes keeps showing the same changes');
    $other = bakery_watcher_since_last_visit($db, 990062, false);
    $assert($other['first_visit'] && array_sum($other['counts']) === 0, 'since: another person\'s first visit is separate');
    // A person's very first session: first visit, new findings, then two quick reloads.
    $fresh = 990063;
    bakery_watcher_since_last_visit($db, $fresh, true);
    $hits['test_visit'][] = $h('customer:2001', ['amount' => 1], ['amount' => 1]);
    $tick(['test_visit']);
    $f2 = bakery_watcher_since_last_visit($db, $fresh, true);
    $f3 = bakery_watcher_since_last_visit($db, $fresh, true);
    $assert($f2['counts']['new'] === 1 && $f3['counts'] === $f2['counts'],
        'since: in a person\'s first session too, a quick reload keeps showing the same changes (' . json_encode($f3['counts']) . ')');

    /* --- badges equal the lists, for every view --- */
    $reset();
    $use([
        'test_feed' => ['kind' => 'activity'],
        'test_r' => ['kind' => 'risk'],
        'test_i' => ['kind' => 'idea'],
        'test_qq' => ['kind' => 'question'],
        'test_quiet' => ['kind' => 'risk'],
    ]);
    $hits['test_feed'] = [$h('all', ['n' => 1])];
    $hits['test_r'] = [
        $h('customer:21', ['n' => 1], ['severity' => 3]), $h('customer:22', ['n' => 1], ['severity' => 3]),
        $h('customer:23', ['n' => 1]), $h('customer:24', ['n' => 1]), $h('customer:25', ['n' => 1]), $h('customer:26', ['n' => 1]),
    ];
    $hits['test_i'] = [$h('customer:31', ['n' => 1]), $h('customer:32', ['n' => 1])];
    $hits['test_qq'] = [$h('customer:41', ['n' => 1]), $h('customer:42', ['n' => 1]), $h('customer:43', ['n' => 1])];
    $hits['test_quiet'] = [$h('customer:51', ['n' => 1], ['severity' => 3])];
    $tick(['test_feed', 'test_r', 'test_i', 'test_qq', 'test_quiet']);
    bakery_watcher_note_act($db, (int)$note('test_r', 'customer:23')['id'], 'snooze', 1, ['days' => 7], 'administrator');
    bakery_watcher_note_act($db, (int)$note('test_r', 'customer:24')['id'], 'work', 1, ['state' => 'investigating'], 'administrator');
    bakery_watcher_note_act($db, (int)$note('test_r', 'customer:25')['id'], 'not_useful', 1, ['reason' => 'expected', 'apply' => 1], 'administrator');
    bakery_watcher_note_act($db, (int)$note('test_r', 'customer:26')['id'], 'done', 1, [], 'administrator');
    bakery_watcher_note_act($db, (int)$note('test_qq', 'customer:41')['id'], 'answer', 1, ['answer' => 'Yes'], 'administrator');
    bakery_watcher_note_act($db, (int)$note('test_qq', 'customer:42')['id'], 'answer', 1, ['choice' => 'investigate'], 'administrator');
    bakery_watcher_rule_mute($db, 'test_quiet', true, 1);
    $db->exec("INSERT INTO watcher_notes (rule_id, subject_key, domain, kind, severity, status, last_seen_at) VALUES ('test_removed', 'x', 'orders', 'risk', 3, 'open', NOW())");
    $counts = bakery_watcher_counts($db);
    $views = ['now' => 'now_count', 'ideas' => 'open_count', 'urgent' => 'urgent_count', 'questions' => 'question_count',
        'answered' => 'answered_count', 'snoozed' => 'snoozed_count', 'waiting' => 'waiting_count', 'explained' => 'explained_count'];
    foreach ($views as $view => $alias) {
        $listed = count(bakery_watcher_load_notes($db, $view, [], 1000));
        $assert_eq($listed, $counts[$alias] ?? null, "badges: the $view badge equals its list ($listed)");
    }
    $assert($counts['urgent_count'] === 2 && $counts['explained_count'] === 1 && $counts['snoozed_count'] === 1 && $counts['waiting_count'] === 2
        && $counts['answered_count'] === 2 && $counts['question_count'] === 1 && $counts['now_count'] === 1,
        'badges: the mix is what was seeded (muted routine and removed routine left out): ' . json_encode($counts));

    /* --- the sanitized export --- */
    $reset();
    $use(['test_export' => ['kind' => 'question']]);
    $hits['test_export'] = [$h('customer:61', ['store' => 'Example Corner Shop', 'dollars' => '$1,234.00', 'n' => 5, 'ratio' => 1.5,
        'order_day' => '2026-12-27', 'note' => 'call before noon', 'flag' => true])];
    $tick(['test_export']);
    $xid = (int)$note('test_export', 'customer:61')['id'];
    bakery_watcher_note_act($db, $xid, 'answer', 1, ['answer' => 'SECRET-ANSWER-TEXT', 'choice' => 'expected', 'apply' => 1], 'administrator');
    $export = bakery_watcher_export($db, 30);
    $json = (string)json_encode($export);
    $assert($export['sanitized'] === true, 'export: sanitized by default');
    $assert(strpos($json, 'SECRET-ANSWER-TEXT') === false, 'export: no owner answer or explanation text anywhere');
    $assert(strpos($json, 'Example Corner Shop') === false && strpos($json, 'call before noon') === false, 'export: no names or free text from params');
    $keysOk = true;
    $paramsOk = true;
    foreach ($export['notes'] as $n) {
        if (array_key_exists('answer_text', $n) || array_key_exists('answered_params_json', $n) || array_key_exists('params_json', $n)) {
            $keysOk = false;
        }
        foreach ($n['params'] as $k => $v) {
            if (!(is_int($v) || is_float($v) || (is_string($v) && (substr((string)$k, -4) === '_day' || preg_match('/^-?[\d,.$%]+$/', $v))))) {
                $paramsOk = false;
            }
        }
    }
    $assert($keysOk, 'export: notes carry no answer_text, answered_params_json or raw params_json');
    $assert($paramsOk, 'export: params are only numbers, number-like strings or _day dates');
    $assert_eq(['dollars' => '$1,234.00', 'n' => 5, 'ratio' => 1.5, 'order_day' => '2026-12-27'], $export['notes'][0]['params'] ?? null,
        'export: exactly the numeric and date params survive');
    $kNoText = true;
    foreach ($export['knowledge'] ?? [] as $k) {
        if (array_key_exists('note_text', $k) || array_key_exists('basis_json', $k)) {
            $kNoText = false;
        }
    }
    $assert($kNoText && count($export['knowledge'] ?? []) === 1, 'export: knowledge rows carry no note_text');
    $private = bakery_watcher_export($db, 30, true);
    $assert(strpos((string)json_encode($private), 'SECRET-ANSWER-TEXT') !== false, 'export: the private copy keeps the text (control)');

    /* --- 24: the page never reloads under a person typing --- */
    $page = (string)file_get_contents($root . '/watcher.php');
    $assert(strpos($page, 'localStorage') !== false, '24: watcher.php keeps unsent drafts (localStorage)');
    $assert(strpos($page, 'TEXTAREA') !== false || preg_match('/draft/i', $page) === 1,
        '24: the poll does not reload while a text box is focused (TEXTAREA or draft guard)');
} finally {
    bakery_watcher_use_rules(null);
    try {
        $reset();
    } catch (Throwable $e) {
        echo 'FAIL  cleanup of Watcher tables: ' . $e->getMessage() . "\n";
        $fail++;
    }
    try {
        $cleanBusiness();
        $left = (int)$db->query("SELECT (SELECT COUNT(*) FROM customers WHERE name LIKE 'ZZ Watcher Scenario %')
            + (SELECT COUNT(*) FROM drivers WHERE name LIKE 'ZZ Watcher Scenario %')
            + (SELECT COUNT(*) FROM products WHERE name LIKE 'ZZ Watcher Scenario %')")->fetchColumn();
        echo ($left === 0 ? 'PASS' : 'FAIL') . "  cleanup: every seeded business row is gone\n";
        $left === 0 ? $pass++ : $fail++;
    } catch (Throwable $e) {
        echo 'FAIL  cleanup of seeded rows: ' . $e->getMessage() . "\n";
        $fail++;
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
