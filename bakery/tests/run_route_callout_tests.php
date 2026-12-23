<?php
/**
 * Driver out today: spread a route across other drivers, with a preview that
 * is exactly what gets applied, one transaction, and a server Undo.
 *
 * Scenarios from the route command center brief (#289): 1 driver calls out,
 * 2 twelve stops to two drivers, 6 rebalance an overloaded route,
 * 11 two managers, 12 double submit, 18 demand unchanged, 19 interrupted
 * bulk change.
 *
 * CLI / bakerysf_test only.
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

require_once $root . '/includes/driver_assignment_actions.php';
require_once $root . '/includes/route_stop_changes.php';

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
$throws = static function (callable $fn): string {
    try {
        $fn();
    } catch (Throwable $e) {
        return $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
    }
    return '';
};

if (!bakery_route_stop_changes_ready($db)) {
    // The disposable database was built before schema 138 existed.
    $db->exec((string)file_get_contents($root . '/database/schema/138_route_stop_changes.sql'));
    bakery_forget_table_exists('route_stop_changes');
}
$assert(bakery_route_stop_changes_ready($db), 'route_stop_changes exists (schema 138)');

$date = '2099-10-06';
$_SESSION['user_id'] = 1;
$_SESSION['user_role_slug'] = 'administrator';
$_SESSION['locale'] = 'en';

$productId = (int)$db->query(
    'SELECT p.id FROM products p JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id WHERE p.price > 0 ORDER BY p.id LIMIT 1'
)->fetchColumn();
if ($productId <= 0) {
    throw new RuntimeException('bakerysf_test lacks a priced product');
}

$customerIds = [];
$driverIds = [];
register_shutdown_function(static function () use ($db, &$customerIds, &$driverIds): void {
    if ($customerIds !== []) {
        $in = implode(',', array_map('intval', $customerIds));
        $orders = $db->query("SELECT id FROM daily_orders WHERE customer_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
        if ($orders) {
            $oin = implode(',', array_map('intval', $orders));
            $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ($oin)");
            $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($oin)");
            $db->exec("DELETE FROM route_stop_changes WHERE daily_order_id IN ($oin)");
            if (table_exists($db, 'operational_events')) {
                $db->exec("DELETE FROM operational_events WHERE daily_order_id IN ($oin)");
            }
            $db->exec("DELETE FROM daily_orders WHERE id IN ($oin)");
        }
        foreach (['dated_route_removal_log', 'dated_route_removals'] as $table) {
            if (table_exists($db, $table)) {
                $db->exec("DELETE FROM $table WHERE customer_id IN ($in)");
            }
        }
        $db->exec("DELETE FROM customers WHERE id IN ($in)");
    }
    if ($driverIds !== []) {
        $din = implode(',', array_map('intval', $driverIds));
        if (table_exists($db, 'operational_events')) {
            $db->exec("DELETE FROM operational_events WHERE driver_id IN ($din)");
        }
        $db->exec("DELETE FROM daily_order_assignments WHERE driver_id IN ($din)");
        $db->exec("DELETE FROM drivers WHERE id IN ($din)");
    }
    try {
        $db->exec('DROP TRIGGER IF EXISTS route_callout_test_fail');
    } catch (Throwable $e) {
    }
});

$newDriver = static function (string $name) use ($db, &$driverIds): int {
    $db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute(['Callout ' . $name]);
    $id = (int)$db->lastInsertId();
    $driverIds[] = $id;
    return $id;
};
// Stores sit on a line of longitude so the planner's choices are predictable.
$stop = static function (string $name, int $driverId, int $qty, float $lat, float $lng, string $status = 'pending')
    use ($db, $date, $productId, &$customerIds): int {
    $db->prepare(
        'INSERT INTO customers (name, zone, email, address, phone, payment_collection, is_active, latitude, longitude)
         VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)'
    )->execute(['Callout ' . $name, 'North Zone', strtolower(str_replace(' ', '-', $name)) . '@callout.test', '1 Callout St', '555-0102', 'signature', $lat, $lng]);
    $customerId = (int)$db->lastInsertId();
    $customerIds[] = $customerId;
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', ?)")
        ->execute([$customerId, $date, $qty * 2]);
    $orderId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 2, ?)')
        ->execute([$orderId, $productId, $qty, $qty * 2]);
    $max = $db->prepare('SELECT COALESCE(MAX(route_order), 0) FROM daily_order_assignments WHERE driver_id = ? AND delivery_date = ?');
    $max->execute([$driverId, $date]);
    $db->prepare('INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status) VALUES (?, ?, ?, ?, ?)')
        ->execute([$orderId, $driverId, $date, (int)$max->fetchColumn() + 1, $status]);
    return $orderId;
};
$routeOf = static function (int $driverId) use ($db, $date): array {
    $stmt = $db->prepare('SELECT daily_order_id FROM daily_order_assignments WHERE driver_id = ? AND delivery_date = ? ORDER BY route_order');
    $stmt->execute([$driverId, $date]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
};
$demand = static function () use ($db, $date): int {
    return (int)$db->query("SELECT COALESCE(SUM(doi.quantity),0) FROM daily_order_items doi JOIN daily_orders do ON do.id = doi.daily_order_id WHERE do.order_date = " . $db->quote($date))->fetchColumn();
};
$positionsOk = static function (int $driverId) use ($db, $date): bool {
    $stmt = $db->prepare('SELECT route_order FROM daily_order_assignments WHERE driver_id = ? AND delivery_date = ? ORDER BY route_order');
    $stmt->execute([$driverId, $date]);
    $orders = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    return $orders === ($orders === [] ? [] : range(1, count($orders)));
};

$out = $newDriver('Out');
$west = $newDriver('West');
$east = $newDriver('East');

// West works around longitude -122.50, East around -122.40. The out driver's
// twelve open stops run from west to east; one more is already delivered.
for ($i = 0; $i < 4; $i++) {
    $stop('West base ' . $i, $west, 10, 37.70, -122.50 + $i * 0.002);
    $stop('East base ' . $i, $east, 10, 37.70, -122.40 + $i * 0.002);
}
$outStops = [];
$outStops[] = $stop('Out delivered', $out, 7, 37.70, -122.45, 'delivered');
for ($i = 0; $i < 12; $i++) {
    $outStops[] = $stop('Out ' . $i, $out, 5, 37.70, -122.51 + $i * 0.011);
}
$demandBefore = $demand();
$assert_eq(4 * 10 * 2 + 7 + 12 * 5, $demandBefore, 'setup: 147 pieces on the day');

echo "\n=== Preview (scenarios 1 and 2) ===\n";
$plan = bakery_route_split_plan($db, $out, $date);
$assert_eq([$west, $east], $plan['receivers'], 'by default the drivers already working that day take the stops');
$assert_eq(12, $plan['moved_stops'], 'all twelve open stops are planned to move');
$assert_eq(60, $plan['moved_pieces'], '60 pieces change vans');
$assert_eq(1, count($plan['kept']), 'the delivered stop stays with the out driver');
$byDriver = [];
foreach ($plan['drivers'] as $row) {
    $byDriver[$row['driver_id']] = $row;
}
$assert_eq(13, $byDriver[$out]['before']['stops'], 'out driver shows 13 stops before');
$assert_eq(1, $byDriver[$out]['after']['stops'], 'and 1 (the delivered stop) after');
$westAdded = array_column($byDriver[$west]['added'], 'name');
$eastAdded = array_column($byDriver[$east]['added'], 'name');
$assert_eq(12, count($westAdded) + count($eastAdded), 'every moved stop lands on one receiver');
$assert(in_array('Callout Out 0', $westAdded, true), 'the westmost stop goes to West');
$assert(in_array('Callout Out 11', $eastAdded, true), 'the eastmost stop goes to East');
$assert_eq(4 + count($westAdded), $byDriver[$west]['after']['stops'], 'West after = 4 + its new stops');
$assert($byDriver[$west]['after']['pieces'] === 40 + 5 * count($westAdded), 'West pieces before → after add up');
$assert_eq($outStops, $routeOf($out), 'a preview writes nothing');
$assert(abs($byDriver[$west]['after']['stops'] - $byDriver[$east]['after']['stops']) <= 1, 'the split keeps loads even (West and East within one stop)');
$assert($byDriver[$west]['after']['stops'] <= 15 && $byDriver[$east]['after']['stops'] <= 15, 'nobody is planned over the 15-stop limit');

echo "\n=== Apply is exactly the preview, in one transaction ===\n";
$changeSet = bakery_route_change_set_id(null);
$applied = bakery_route_split_apply($db, $out, $date, [], $plan['signature'], $changeSet);
$assert_eq(12, $applied['moved_stops'], 'twelve stops moved');
$assert_eq([$outStops[0]], $routeOf($out), 'the out driver keeps only the delivered stop');
$westNow = $routeOf($west);
$eastNow = $routeOf($east);
$assert_eq(4 + count($westAdded), count($westNow), 'West has the previewed number of stops');
$assert_eq(4 + count($eastAdded), count($eastNow), 'East has the previewed number of stops');
foreach ($byDriver[$west]['added'] as $added) {
    $assert_eq($added['daily_order_id'], $westNow[$added['position'] - 1] ?? null, 'West stop ' . $added['position'] . ' is where the preview said');
}
$assert($positionsOk($out) && $positionsOk($west) && $positionsOk($east), 'every route is numbered 1..n with no gaps');
$assert_eq($demandBefore, $demand(), 'demand is unchanged after the split (scenario 18)');
$logged = $db->prepare('SELECT COUNT(*) FROM route_stop_changes WHERE change_set = ? AND undone_at IS NULL');
$logged->execute([$changeSet]);
$assert_eq(12, (int)$logged->fetchColumn(), 'twelve change rows are recorded');

echo "\n=== The same click twice moves nothing more (scenario 12) ===\n";
$again = bakery_route_split_apply($db, $out, $date, [], $plan['signature'], $changeSet);
$assert_eq(true, $again['already_applied'] ?? false, 'the repeat is recognised');
$assert_eq($westNow, $routeOf($west), 'West is unchanged by the repeat');

echo "\n=== Undo puts the stops back, only where nothing changed since ===\n";
// Someone moves one of the spread stops on to East-only work afterwards.
$movedAgain = $westNow[count($westNow) - 1];
$movedAgainIsSpread = in_array($movedAgain, array_column($byDriver[$west]['added'], 'daily_order_id'), true);
if (!$movedAgainIsSpread) {
    $movedAgain = (int)$byDriver[$west]['added'][0]['daily_order_id'];
}
bakery_driver_transfer_assignments($db, [$movedAgain], $east, $date, $west);
$undo = bakery_route_change_set_undo($db, $changeSet);
$assert_eq(11, $undo['restored'], 'eleven stops go back');
$assert_eq([['daily_order_id' => $movedAgain, 'reason' => 'moved_since']], $undo['kept'], 'the stop moved again since stays where it is');
$expectedOut = array_values(array_filter($outStops, static fn(int $id): bool => $id !== $movedAgain));
$assert_eq($expectedOut, $routeOf($out), 'the out driver has his stops back in their old order');
$assert($positionsOk($out) && $positionsOk($west) && $positionsOk($east), 'routes are numbered 1..n after undo');
$assert_eq($demandBefore, $demand(), 'demand is unchanged after undo');
$outAfterUndo = $routeOf($out);
$second = bakery_route_change_set_undo($db, $changeSet);
$assert_eq(0, $second['restored'], 'a second undo moves nothing');
$assert_eq($outAfterUndo, $routeOf($out), 'the routes are unchanged by the second undo');
$history = $db->prepare('SELECT COUNT(*) FROM route_stop_changes WHERE change_set = ?');
$history->execute([$changeSet]);
$assert_eq(12, (int)$history->fetchColumn(), 'undo keeps the history rows');

echo "\n=== A stale preview is refused (scenario 11) ===\n";
$plan = bakery_route_split_plan($db, $out, $date, ['receivers' => [$west]]);
// Another manager adds a stop to West after the preview was shown.
$late = $stop('Late add', $west, 3, 37.70, -122.49);
$refused = $throws(static fn() => bakery_route_split_apply($db, $out, $date, ['receivers' => [$west]], $plan['signature'], bakery_route_change_set_id(null)));
$assert($refused !== '', 'apply refuses when a route changed after the preview');
$assert_eq($expectedOut, $routeOf($out), 'nothing moved');

echo "\n=== Spread only some stops of an overloaded route (scenario 6) ===\n";
$heavy = $routeOf($out);
$some = array_slice($heavy, -4);
$plan = bakery_route_split_plan($db, $out, $date, ['receivers' => [$west, $east], 'only' => $some]);
$assert_eq(4, $plan['moved_stops'], 'only the four chosen stops are planned');
$applied = bakery_route_split_apply($db, $out, $date, ['receivers' => [$west, $east], 'only' => $some], $plan['signature'], bakery_route_change_set_id(null));
$assert_eq(array_slice($heavy, 0, -4), $routeOf($out), 'the rest of the route stays in order');
$assert_eq($demandBefore + 3, $demand(), 'demand only differs by the late add (3 pieces)');

echo "\n=== Pin a stop to a driver ===\n";
$heavy = $routeOf($out);
$pinned = $heavy[1];
$plan = bakery_route_split_plan($db, $out, $date, ['receivers' => [$west, $east], 'only' => [$pinned], 'overrides' => [$pinned => $east]]);
$eastRow = array_values(array_filter($plan['drivers'], static fn(array $r): bool => $r['driver_id'] === $east))[0];
$assert_eq([$pinned], array_column($eastRow['added'], 'daily_order_id'), 'an override sends the stop to the chosen driver');

echo "\n=== An interrupted apply leaves nothing half done (scenario 19) ===\n";
$heavy = $routeOf($out);
$westBefore = $routeOf($west);
$eastBefore = $routeOf($east);
$trigger = false;
try {
    $victim = (int)$db->query('SELECT id FROM daily_order_assignments WHERE daily_order_id = ' . (int)end($heavy) . ' AND delivery_date = ' . $db->quote($date))->fetchColumn();
    $db->exec('DROP TRIGGER IF EXISTS route_callout_test_fail');
    $db->exec("CREATE TRIGGER route_callout_test_fail BEFORE UPDATE ON daily_order_assignments FOR EACH ROW
               BEGIN IF NEW.id = $victim AND NEW.route_order > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test interruption'; END IF; END");
    $trigger = true;
} catch (Throwable $e) {
    echo "SKIP  cannot create a trigger here: " . $e->getMessage() . "\n";
}
if ($trigger) {
    $plan = bakery_route_split_plan($db, $out, $date, ['receivers' => [$west, $east]]);
    $broke = $throws(static fn() => bakery_route_split_apply($db, $out, $date, ['receivers' => [$west, $east]], $plan['signature'], bakery_route_change_set_id(null)));
    $db->exec('DROP TRIGGER IF EXISTS route_callout_test_fail');
    $assert(strpos($broke, 'test interruption') !== false, 'the apply failed part way through');
    $assert_eq($heavy, $routeOf($out), 'the out driver route is exactly as before');
    $assert_eq($westBefore, $routeOf($west), 'West is exactly as before');
    $assert_eq($eastBefore, $routeOf($east), 'East is exactly as before');
    $assert($positionsOk($out) && $positionsOk($west) && $positionsOk($east), 'no route is left with parked (negative) positions');
}

echo "\n=== Board moves get server Undo too ===\n";
$one = $routeOf($west)[0];
$moveSet = bakery_route_change_set_id(null);
$moved = bakery_driver_transfer_assignments($db, [$one], $east, $date, $west, false, [], $moveSet);
$assert_eq($moveSet, $moved['change_set'], 'a board move returns its change set');
$repeat = bakery_driver_transfer_assignments($db, [$one], $east, $date, $west, false, [], $moveSet);
$assert_eq(true, $repeat['already_applied'] ?? false, 'the same move sent twice is recognised');
$undo = bakery_route_change_set_undo($db, $moveSet);
$assert_eq(1, $undo['restored'], 'undo puts the stop back');
$assert_eq($one, $routeOf($west)[0], 'back at its old place, first on West');

echo "\n=== A split changes status only for stops it moves ===\n";
$statusOf = static function (int $orderId) use ($db, $date): array {
    $stmt = $db->prepare('SELECT id, delivery_status, driver_id FROM daily_order_assignments WHERE daily_order_id = ? AND delivery_date = ?');
    $stmt->execute([$orderId, $date]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
};
$fd = $newDriver('Failed From');
$fr = $newDriver('Failed To');
$staysFailed = $stop('Receiver failed', $fr, 4, 37.70, -122.30, 'failed');
$movesFailed = $stop('Mover failed', $fd, 4, 37.70, -122.30, 'failed');
$oldFailedId = (int)$statusOf($movesFailed)['id'];
$plan = bakery_route_split_plan($db, $fd, $date, ['receivers' => [$fr]]);
bakery_route_split_apply($db, $fd, $date, ['receivers' => [$fr]], $plan['signature'], bakery_route_change_set_id(null));
$assert_eq('failed', (string)$statusOf($staysFailed)['delivery_status'], 'a failed stop already on the receiving route stays failed');
$moved = $statusOf($movesFailed);
$assert_eq('pending', (string)$moved['delivery_status'], 'the moved failed stop is pending for its second try');
$assert($oldFailedId !== (int)$moved['id'], 'and it got a fresh row, like a single Move');
$assert_eq($fr, (int)$moved['driver_id'], 'the moved failed stop is on the receiving driver');

echo "\n=== Undo never reverses a later action ===\n";
$a = $newDriver('Later A');
$b = $newDriver('Later B');
$c = $newDriver('Later C');
$s = $stop('Later stop', $a, 3, 37.70, -122.30);
$cs1 = bakery_route_change_set_id(null);
bakery_driver_transfer_assignments($db, [$s], $b, $date, $a, false, [], $cs1);
bakery_driver_transfer_assignments($db, [$s], $c, $date, $b, false, [], bakery_route_change_set_id(null));
bakery_driver_transfer_assignments($db, [$s], $b, $date, $c, false, [], bakery_route_change_set_id(null));
$undo = bakery_route_change_set_undo($db, $cs1);
$assert_eq(0, $undo['restored'], 'undoing the first move does nothing once later moves placed the stop');
$assert_eq($b, (int)$statusOf($s)['driver_id'], 'the stop stays where the latest move put it');

echo "\nRoute callout: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
