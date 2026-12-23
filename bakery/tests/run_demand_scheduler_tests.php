<?php
/**
 * Rolling demand horizon: standing → dated, Monday bake/route cadence.
 * CLI / local only. Cleans up the synthetic dates it uses.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/daily_order_generation.php';
require_once $root . '/includes/demand_confirmation.php';
require_once $root . '/includes/i18n.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: demand scheduler tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);
$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        echo "PASS  $msg\n";
        $pass++;
    } else {
        echo "FAIL  $msg\n";
        $fail++;
    }
};

$from = '2026-08-17'; // Monday
$cadence = bakery_demand_cadence_dates($from);
$assert($cadence['bake_day'] === '2026-08-18', 'Monday cadence bake day is Tuesday');
$assert($cadence['route_date'] === '2026-08-19', 'Monday cadence route date is Wednesday');
$assert($cadence['production_date'] === '2026-08-19', 'production sheet is keyed on Wednesday delivery');
$assert($cadence['horizon_end'] === '2026-08-23', 'default horizon is 7 days through Sunday');

$dates = bakery_demand_horizon_date_list($from, 3);
$assert($dates === ['2026-08-17', '2026-08-18', '2026-08-19'], '3-day horizon is Mon–Wed');
$assert(bakery_demand_horizon_date_list('nope') === [], 'invalid from-date yields no horizon');

$tickSrc = (string)file_get_contents($root . '/scripts/demand_scheduler.php');
$assert(is_file($root . '/scripts/demand_scheduler.php'), 'cron tick script exists');
$assert(strpos($tickSrc, 'bakery_demand_scheduler_assert_cli') !== false, 'cron script uses the CLI guard');
$assert(strpos($tickSrc, 'bakery.sourflour.org/bake/scripts/demand_scheduler.php') !== false, 'DreamHost path is documented');

$en = bakery_load_lang_catalog('en');
$es = bakery_load_lang_catalog('es');
$assert(!empty($en['cadence.title']) && !empty($es['cadence.title']), 'cadence copy exists in en and es');
$assert(!empty($en['cadence.cover_note']) && !empty($es['cadence.cover_note']), 'cover-window cadence copy exists');
$assert($en['cadence.cover_note'] !== $es['cadence.cover_note'], 'cover-window cadence copy is translated');
$assert(!empty($en['daily_run.demand_horizon_filled']) && !empty($es['daily_run.demand_horizon_filled']), 'horizon flash copy exists');

$genSrc = (string)file_get_contents($root . '/includes/daily_order_generation.php');
$assert(strpos($genSrc, "'overwrite_changed' => false") !== false, 'horizon path keeps overwrite_changed off');

$future = date('Y-m-d', strtotime('+24 days'));
$horizonDates = bakery_demand_horizon_date_list($future, 3);
$cleanup = static function (PDO $db, array $dates): void {
    foreach ($dates as $date) {
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE order_date=?)')
            ->execute([$date]);
        $db->prepare('DELETE FROM daily_order_assignments WHERE delivery_date=?')->execute([$date]);
        $db->prepare('DELETE FROM daily_orders WHERE order_date=?')->execute([$date]);
        if (table_exists($db, 'demand_confirmations')) {
            $db->prepare('DELETE FROM demand_confirmations WHERE operating_date=?')->execute([$date]);
        }
        if (function_exists('bakery_operational_events_ready') && bakery_operational_events_ready($db)) {
            $db->prepare('DELETE FROM operational_events WHERE operational_date=?')->execute([$date]);
        }
    }
};

$cleanup($db, $horizonDates);

$first = bakery_ensure_daily_orders_horizon($db, $future, [
    'record_event' => false,
    'days' => 3,
]);
$assert($first['days'] === 3, 'horizon reports 3 days');
$assert($first['from_date'] === $future, 'horizon starts on requested date');
$assert($first['ran_count'] >= 0, 'horizon ran or skipped standing-empty weekdays');

if ($first['ran_count'] > 0) {
    $second = bakery_ensure_daily_orders_horizon($db, $future, [
        'record_event' => false,
        'days' => 3,
    ]);
    $assert($second['ran_count'] === 0, 'second horizon pass is a no-op');
    $assert(count($second['skipped']) === 3, 'all three dates skipped as already_generated or empty');

    $item = $db->prepare('
        SELECT doi.id, doi.quantity
        FROM daily_order_items doi
        JOIN daily_orders do ON do.id = doi.daily_order_id
        WHERE do.order_date = ?
        LIMIT 1
    ');
    $item->execute([$future]);
    $row = $item->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $newQty = (int)$row['quantity'] + 11;
        $db->prepare('UPDATE daily_order_items SET quantity = ?, line_total = quantity * unit_price WHERE id = ?')
            ->execute([$newQty, (int)$row['id']]);
        bakery_ensure_daily_orders_horizon($db, $future, [
            'record_event' => false,
            'days' => 3,
        ]);
        $check = $db->prepare('SELECT quantity FROM daily_order_items WHERE id = ?');
        $check->execute([(int)$row['id']]);
        $kept = (int)$check->fetchColumn();
        $assert($kept === $newQty, 'dated quantity edit preserved across horizon re-run (got ' . $kept . ')');
    } else {
        echo "NOTE  no daily_order_items on first horizon date — skip edit-preservation assert\n";
    }
} else {
    echo "NOTE  no standing demand on synthetic weekdays — skip generate/preserve asserts\n";
}

$cleanup($db, $horizonDates);

$dashSrc = (string)file_get_contents($root . '/index.php');
$runSrc = (string)file_get_contents($root . '/daily_run.php');
$ordersSrc = (string)file_get_contents($root . '/daily_orders.php');
$prodSrc = (string)file_get_contents($root . '/production.php');
$assert(strpos($dashSrc, 'bakery_fill_demand_horizon(') === false, 'dashboard view does not fill the horizon');
$assert(strpos($dashSrc, 'build_from_standing') !== false, 'dashboard offers Build from standing');
$assert(strpos($dashSrc, 'bakery_render_demand_cadence_strip') !== false, 'dashboard shows cadence strip');
$assert(
    preg_match('/if \(\$selectedDate >= \$today\):\s*\?>\s*<\?php bakery_render_demand_cadence_strip\(/', $dashSrc) === 1,
    'dashboard hides the cadence strip on past dates'
);
$assert(
    preg_match('/if \(\$selectedDate >= \$today\):\s*\?>\s*<\?php bakery_render_demand_cadence_strip\(/', $runSrc) === 1,
    'Daily Run hides the cadence strip on past dates'
);
$assert(strpos($runSrc, 'bakery_fill_demand_horizon(') === false, 'Daily Run view does not fill the horizon');
$assert(strpos($runSrc, 'build_from_standing') !== false, 'Daily Run offers Build from standing');
$assert(strpos($ordersSrc, 'bakery_fill_demand_horizon(') === false, 'Daily Orders view does not fill the horizon');
$assert(strpos($prodSrc, 'bakery_fill_demand_horizon(') === false, 'Daily Production view does not fill the horizon');
$assert(strpos($prodSrc, 'build_from_standing') !== false, 'Daily Production offers Build from standing');

$schedSrc = (string)file_get_contents($root . '/scripts/demand_scheduler.php');
$assert(strpos($schedSrc, 'bakery_cron_record_run') !== false, 'demand_scheduler records cron_run stamps');
$healthSrc = (string)file_get_contents($root . '/health_deploy.php');
$assert(strpos($healthSrc, 'cron.demand_scheduler.age_hours') !== false, 'health_deploy reports demand_scheduler age_hours');
$dashCc = (string)file_get_contents($root . '/includes/dashboard_command_center.php');
$assert(strpos($dashCc, 'cron_overnight_stale') !== false, 'dashboard warns when overnight cron is stale');
require_once $root . '/includes/cron_run.php';
$stamp = bakery_cron_record_run(null, 'demand_scheduler_test', 'ok', ['probe' => 1]);
$assert(($stamp['outcome'] ?? '') === 'ok', 'cron stamp writes outcome');
$assert(bakery_cron_age_hours('demand_scheduler_test') !== null, 'cron age_hours readable after stamp');
@unlink($root . '/storage/cron/demand_scheduler_test.json');

echo "\n=== Overnight heartbeat is not a false stale warning ===\n";
require_once $root . '/includes/operational_timeline.php';
require_once $root . '/includes/dashboard_command_center.php';

$pt = new DateTimeZone('America/Los_Angeles');
$morning = new DateTimeImmutable('2026-10-14 08:00:00', $pt);
$duringGrace = new DateTimeImmutable('2026-10-14 02:45:00', $pt);
$ranToday = new DateTimeImmutable('2026-10-14 02:31:00', $pt);
$ranYesterday = new DateTimeImmutable('2026-10-13 02:31:00', $pt);
$tomorrowProbe = '2026-10-15';
$probeCustomerId = (int)$db->query('SELECT id FROM customers ORDER BY id LIMIT 1')->fetchColumn();
if ($probeCustomerId <= 0) {
    $db->prepare('INSERT INTO customers (name, address, is_active) VALUES (?, ?, 1)')
        ->execute(['Overnight Probe', '1 Probe Way']);
    $probeCustomerId = (int)$db->lastInsertId();
}
$probeOrderId = 0;
$clearProbeOrder = static function () use ($db, &$probeOrderId, $tomorrowProbe, $probeCustomerId): void {
    if ($probeOrderId > 0) {
        $probeOrderId = 0;
    }
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE order_date=?)')
        ->execute([$tomorrowProbe]);
    $db->prepare('DELETE FROM daily_order_assignments WHERE delivery_date=?')->execute([$tomorrowProbe]);
    $db->prepare('DELETE FROM daily_orders WHERE order_date=?')->execute([$tomorrowProbe]);
};
$clearProbeHeartbeat = static function () use ($db, $root): void {
    @unlink($root . '/storage/cron/demand_scheduler.json');
    if (function_exists('bakery_operational_events_ready') && bakery_operational_events_ready($db)) {
        $db->exec("DELETE FROM operational_events WHERE event_type = 'cron_run' AND summary LIKE 'Cron demand_scheduler %'");
    }
};
$schedulerWarn = static function (array $center): bool {
    foreach ($center['exceptions'] ?? [] as $ex) {
        if (($ex['type'] ?? '') === 'cron_overnight_stale') {
            return true;
        }
    }
    return false;
};

try {
    $clearProbeHeartbeat();
    $clearProbeOrder();
    $assert(bakery_cron_format_pt('2026-10-14T09:31:00+00:00') === 'Oct 14, 2026 2:31 AM PDT', 'UTC heartbeat displays as Pacific');

    bakery_cron_record_run($db, 'demand_scheduler', 'ok', ['source' => 'scheduler-test'], $ranToday);
    @unlink($root . '/storage/cron/demand_scheduler.json');
    $fromDb = bakery_cron_last_run('demand_scheduler', $db);
    $assert(is_array($fromDb) && ($fromDb['outcome'] ?? '') === 'ok', 'last run survives when the json file is missing');
    $assert(strpos((string)($fromDb['last_run_at'] ?? ''), '2026-10-14T02:31:00') === 0, 'database heartbeat keeps the Pacific timestamp');

    $fresh = bakery_demand_scheduler_board_status($db, $morning);
    $assert(empty($fresh['warn']), 'a 2:31 AM PT run is not stale at 8:00 AM');
    $assert(($fresh['last_run_pt'] ?? '') === 'Oct 14, 2026 2:31 AM PDT', 'board shows the last run in Pacific time');

    $clearProbeHeartbeat();
    $insertProbe = $db->prepare('INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, ?, 0)');
    $insertProbe->execute([$probeCustomerId, $tomorrowProbe, 'pending']);
    $probeOrderId = (int)$db->lastInsertId();
    $covered = bakery_demand_scheduler_board_status($db, $morning);
    $assert(!empty($covered['missed']), 'missing heartbeat is a missed overnight run');
    $assert(empty($covered['warn']), 'tomorrow dated orders suppress the false stale warning');
    $assert(($covered['tomorrow_order_count'] ?? 0) >= 1, 'fallback counts tomorrow dated orders');

    $clearProbeOrder();
    $missed = bakery_demand_scheduler_board_status($db, $morning);
    $assert(!empty($missed['warn']), 'missing heartbeat warns when tomorrow has no dated orders');

    bakery_cron_record_run($db, 'demand_scheduler', 'ok', ['source' => 'scheduler-test'], $ranYesterday);
    $old = bakery_demand_scheduler_board_status($db, $morning);
    $assert(!empty($old['warn']), 'a run before the 2:30 AM slot is missed when tomorrow has no orders');
    $assert(($old['last_run_pt'] ?? '') === 'Oct 13, 2026 2:31 AM PDT', 'an older run still shows its Pacific time');

    $insertProbe->execute([$probeCustomerId, $tomorrowProbe, 'pending']);
    $probeOrderId = (int)$db->lastInsertId();
    $oldCovered = bakery_demand_scheduler_board_status($db, $morning);
    $assert(empty($oldCovered['warn']), 'dated orders for tomorrow cover an old heartbeat');
    $clearProbeOrder();

    $grace = bakery_demand_scheduler_board_status($db, $duringGrace);
    $assert(empty($grace['warn']), '2:45 AM PT is still inside the overnight window');

    $center = bakery_dashboard_command_center($db, '2026-10-12');
    $assert(isset($center['demand_scheduler']['last_run_pt']), 'command center carries the overnight status');
    $realTomorrow = (new DateTimeImmutable('now', $pt))->modify('+1 day')->format('Y-m-d');
    $realCountStmt = $db->prepare('SELECT COUNT(*) FROM daily_orders WHERE order_date = ?');
    $realCountStmt->execute([$realTomorrow]);
    $realTomorrowCount = (int)$realCountStmt->fetchColumn();
    $clearProbeHeartbeat();
    $live = bakery_dashboard_command_center($db, '2026-10-12');
    if ($realTomorrowCount > 0) {
        $assert(!$schedulerWarn($live), '10/12 board does not warn when tomorrow already has dated orders');
    } else {
        $assert($schedulerWarn($live), 'board warns only when the run was missed and tomorrow has no dated orders');
    }
    bakery_cron_record_run($db, 'demand_scheduler', 'ok', ['source' => 'scheduler-test']);
    $stamped = bakery_dashboard_command_center($db, '2026-10-13');
    $assert(!$schedulerWarn($stamped), 'a fresh heartbeat clears the warning on every morning board');
    $assert(($stamped['demand_scheduler']['last_run_pt'] ?? '') !== '', 'fresh heartbeat shows a Pacific last-run time');
} catch (Throwable $e) {
    $assert(false, 'overnight heartbeat scenario threw: ' . $e->getMessage());
} finally {
    $clearProbeOrder();
    $clearProbeHeartbeat();
}

$indexSrc = (string)file_get_contents($root . '/index.php');
$runPage = (string)file_get_contents($root . '/daily_run.php');
$assert(strpos($indexSrc, 'bakery_render_demand_scheduler_status') !== false, 'dashboard shows the overnight last-run line');
$assert(strpos($runPage, 'bakery_render_demand_scheduler_status') !== false, 'Daily Run shows the overnight last-run line');
$enCron = require $root . '/lang/en.php';
$esCron = require $root . '/lang/es.php';
foreach ([
    'dashboard.cron_overnight_last_run',
    'dashboard.cron_overnight_never',
    'dashboard.cron_overnight_covered',
    'dashboard.cron_overnight_stale',
    'dashboard.cron_overnight_stale_detail',
    'dashboard.cron_overnight_action',
] as $cronKey) {
    $enText = (string)($enCron[$cronKey] ?? '');
    $esText = (string)($esCron[$cronKey] ?? '');
    $assert($enText !== '' && $esText !== '', "lang key $cronKey exists in English and Spanish");
    $assert($enText !== $esText, "lang key $cronKey is translated");
    $assert(
        strpos($enText, "\u{2014}") === false
        && strpos($enText, "\u{2013}") === false
        && strpos($esText, "\u{2014}") === false
        && strpos($esText, "\u{2013}") === false,
        "lang key $cronKey has no en or em dash"
    );
}

echo "\n=== Standing-route fill copies every stop ===\n";
require_once $root . '/includes/driver_assignments.php';
require_once $root . '/includes/daily_run.php';

$fillDate = '2099-08-19'; // Wednesday
$mondayDate = '2099-08-17';
$fillWeekday = 3;
$mondayWeekday = 1;
$productId = (int)$db->query(
    "SELECT p.id
     FROM products p
     JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id
     ORDER BY p.id
     LIMIT 1"
)->fetchColumn();
$sweetId = (int)$db->query(
    "SELECT p.id
     FROM products p
     JOIN dough_types dt ON dt.id = p.dough_type_id
     WHERE p.id <> " . (int)$productId . "
     ORDER BY p.id
     LIMIT 1"
)->fetchColumn();
$insertDriver = $db->prepare('INSERT INTO drivers (name) VALUES (?)');
$insertDriver->execute(['Route Fill Sergio']);
$sergioId = (int)$db->lastInsertId();
$insertDriver->execute(['Route Fill Laura']);
$lauraId = (int)$db->lastInsertId();
$insertDriver->execute(['Route Fill Other']);
$otherId = (int)$db->lastInsertId();

$originSql = '';
if (function_exists('column_exists') && column_exists($db, 'customers', 'sfb_origin')) {
    $originSql = ", sfb_origin";
}
$insertCustomer = $db->prepare(
    'INSERT INTO customers (name, address, is_active' . $originSql . ') VALUES (?, ?, ?' . ($originSql !== '' ? ", 'human'" : '') . ')'
);
$fillCustomerIds = [];
$bySlot = [];
for ($slot = 1; $slot <= 14; $slot++) {
    $name = sprintf('Route Fill Sergio %02d', $slot);
    $insertCustomer->execute([$name, $slot . ' Fill Way', 1]);
    $id = (int)$db->lastInsertId();
    $fillCustomerIds[] = $id;
    $bySlot[$slot] = $id;
}
$insertCustomer->execute(['Route Fill Laura Ordered', '15 Fill Way', 1]);
$lauraOrderedId = (int)$db->lastInsertId();
$fillCustomerIds[] = $lauraOrderedId;
$insertCustomer->execute(['Route Fill Laura Visit', '16 Fill Way', 1]);
$lauraVisitId = (int)$db->lastInsertId();
$fillCustomerIds[] = $lauraVisitId;
$insertCustomer->execute(['Route Fill Inactive', '17 Fill Way', 0]);
$inactiveId = (int)$db->lastInsertId();
$fillCustomerIds[] = $inactiveId;
$insertCustomer->execute(['Route Fill Paused', '18 Fill Way', 1]);
$pausedId = (int)$db->lastInsertId();
$fillCustomerIds[] = $pausedId;

$orphanNames = ['Route Fill Amigos', 'Route Fill Plaza', 'Route Fill Fishtail', 'Route Fill Evergreen'];
$orphanIds = [];
foreach ($orphanNames as $index => $orphanName) {
    $insertCustomer->execute([$orphanName, (20 + $index) . ' Monday Way', 1]);
    $orphanIds[] = (int)$db->lastInsertId();
}
$insertCustomer->execute(['Route Fill Routed Monday', '30 Monday Way', 1]);
$routedMondayId = (int)$db->lastInsertId();
$fillCustomerIds = array_merge($fillCustomerIds, $orphanIds, [$routedMondayId]);

$fillCleanup = static function () use ($db, $fillDate, $mondayDate, $fillCustomerIds, $sergioId, $lauraId, $otherId): void {
    if ($fillCustomerIds !== []) {
        $ph = implode(',', array_fill(0, count($fillCustomerIds), '?'));
        $orderIds = $db->prepare("SELECT id FROM daily_orders WHERE customer_id IN ($ph) AND order_date IN (?, ?)");
        $orderIds->execute(array_merge($fillCustomerIds, [$fillDate, $mondayDate]));
        $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
        if ($ids !== []) {
            $oph = implode(',', array_fill(0, count($ids), '?'));
            $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($oph)")->execute($ids);
            $db->prepare("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($oph)")->execute($ids);
            $db->prepare("DELETE FROM daily_orders WHERE id IN ($oph)")->execute($ids);
        }
        $db->prepare("DELETE FROM standing_orders WHERE customer_id IN ($ph)")->execute($fillCustomerIds);
        if (table_exists($db, 'standing_routes')) {
            $db->prepare("DELETE FROM standing_routes WHERE customer_id IN ($ph)")->execute($fillCustomerIds);
        }
        if (table_exists($db, 'standing_order_pauses')) {
            $db->prepare("DELETE FROM standing_order_pauses WHERE customer_id IN ($ph)")->execute($fillCustomerIds);
        }
        if (table_exists($db, 'customer_delivery_skips')) {
            $db->prepare("DELETE FROM customer_delivery_skips WHERE customer_id IN ($ph)")->execute($fillCustomerIds);
        }
        if (table_exists($db, 'dated_route_removals')) {
            $db->prepare("DELETE FROM dated_route_removals WHERE customer_id IN ($ph)")->execute($fillCustomerIds);
        }
        $db->prepare("DELETE FROM customers WHERE id IN ($ph)")->execute($fillCustomerIds);
    }
    $db->prepare('DELETE FROM drivers WHERE id IN (?, ?, ?)')->execute([$sergioId, $lauraId, $otherId]);
};

$assignmentCount = static function (PDO $db, int $customerId, string $date): int {
    $stmt = $db->prepare(
        'SELECT COUNT(*)
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         WHERE do.customer_id = ? AND do.order_date = ? AND doa.delivery_date = ?'
    );
    $stmt->execute([$customerId, $date, $date]);
    return (int)$stmt->fetchColumn();
};
$assignmentRow = static function (PDO $db, int $customerId, string $date): ?array {
    $stmt = $db->prepare(
        'SELECT doa.driver_id, doa.route_order, doa.delivery_status
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         WHERE do.customer_id = ? AND do.order_date = ? AND doa.delivery_date = ?
         ORDER BY doa.id
         LIMIT 1'
    );
    $stmt->execute([$customerId, $date, $date]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
};

try {
    $assert($productId > 0 && $sergioId > 0 && $lauraId > 0, 'route-fill fixtures have a product and drivers');
    $standingOrder = $db->prepare(
        'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)'
    );
    $standingRoute = $db->prepare(
        'INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (?, ?, ?, ?)'
    );
    $gapSlots = [9, 11, 13];
    foreach ($bySlot as $slot => $customerId) {
        $standingRoute->execute([$fillWeekday, $sergioId, $customerId, $slot]);
        if (!in_array($slot, $gapSlots, true)) {
            $standingOrder->execute([$customerId, $productId, $fillWeekday, 2]);
        }
    }
    $standingRoute->execute([$fillWeekday, $lauraId, $lauraOrderedId, 1]);
    $standingOrder->execute([$lauraOrderedId, $productId, $fillWeekday, 3]);
    $standingRoute->execute([$fillWeekday, $lauraId, $lauraVisitId, 2]);
    $standingRoute->execute([$fillWeekday, $sergioId, $inactiveId, 15]);
    $standingOrder->execute([$inactiveId, $productId, $fillWeekday, 4]);
    $standingRoute->execute([$fillWeekday, $sergioId, $pausedId, 16]);
    $standingOrder->execute([$pausedId, $productId, $fillWeekday, 4]);
    if (table_exists($db, 'standing_order_pauses')) {
        $db->prepare('INSERT INTO standing_order_pauses (customer_id, week_start) VALUES (?, ?)')
            ->execute([$pausedId, bakery_week_start_monday($fillDate)]);
        // A raw insert bypasses the writer, which refreshes the request cache.
        bakery_customer_paused_week_starts_forget();
    }

    foreach ($orphanIds as $orphanId) {
        $standingOrder->execute([$orphanId, $productId, $mondayWeekday, 4]);
        if ($sweetId > 0) {
            $standingOrder->execute([$orphanId, $sweetId, $mondayWeekday, 2]);
        }
    }
    $standingOrder->execute([$routedMondayId, $productId, $mondayWeekday, 6]);
    $standingRoute->execute([$mondayWeekday, $sergioId, $routedMondayId, 1]);

    $first = bakery_generate_daily_orders_from_standing($db, $fillDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => true,
    ]);
    $assert((int)($first['drivers_assigned'] ?? 0) >= 14, 'first fill assigns Sergio and Laura standing stops');
    foreach ($bySlot as $slot => $customerId) {
        $assert($assignmentCount($db, $customerId, $fillDate) === 1, "Sergio slot #$slot is on the dated route");
        $row = $assignmentRow($db, $customerId, $fillDate);
        $assert($row !== null && (int)$row['driver_id'] === $sergioId, "Sergio slot #$slot stays on Sergio");
        $assert($row !== null && (int)$row['route_order'] === $slot, "Sergio slot #$slot keeps standing position $slot");
    }
    $assert($assignmentCount($db, $lauraOrderedId, $fillDate) === 1, 'Laura ordered stop is copied');
    $assert($assignmentCount($db, $lauraVisitId, $fillDate) === 1, 'Laura visit-only stop is copied');
    $assert($assignmentCount($db, $inactiveId, $fillDate) === 0, 'inactive standing stop is not copied');
    $assert($assignmentCount($db, $pausedId, $fillDate) === 0, 'paused standing stop is not copied');
    if (function_exists('bakery_demand_review_build')) {
        $visitReview = bakery_demand_review_build($db, $fillDate, []);
        $visitState = null;
        foreach ($visitReview['customers'] as $visitCustomer) {
            if ((int)$visitCustomer['customer_id'] === $lauraVisitId) {
                $visitState = $visitCustomer['state'];
            }
        }
        $assert($visitState === 'matches', 'visit-only standing stop is not an empty-demand blocker (got ' . var_export($visitState, true) . ')');
    }

    $positions = [];
    foreach ($bySlot as $slot => $customerId) {
        $positions[$slot] = $assignmentRow($db, $customerId, $fillDate);
    }
    $second = bakery_generate_daily_orders_from_standing($db, $fillDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => true,
    ]);
    $assert((int)($second['drivers_assigned'] ?? 0) === 0, 're-running the fill does not insert duplicate stops');
    foreach ($bySlot as $slot => $customerId) {
        $assert($assignmentCount($db, $customerId, $fillDate) === 1, "re-run leaves Sergio slot #$slot once");
        $again = $assignmentRow($db, $customerId, $fillDate);
        $assert(
            $again !== null
            && (int)$again['driver_id'] === (int)$positions[$slot]['driver_id']
            && (int)$again['route_order'] === (int)$positions[$slot]['route_order'],
            "re-run preserves Sergio slot #$slot driver and position"
        );
    }
    $dupStmt = $db->prepare(
        'SELECT COUNT(*) FROM (
            SELECT driver_id, route_order
            FROM daily_order_assignments
            WHERE delivery_date = ? AND driver_id IN (?, ?)
            GROUP BY driver_id, route_order
            HAVING COUNT(*) > 1
         ) duplicates'
    );
    $dupStmt->execute([$fillDate, $sergioId, $lauraId]);
    $assert((int)$dupStmt->fetchColumn() === 0, 're-run creates no duplicate route positions');

    $db->prepare(
        'UPDATE daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         SET doa.driver_id = ?, doa.route_order = 7, do.driver_id = ?
         WHERE do.customer_id = ? AND do.order_date = ? AND doa.delivery_date = ?'
    )->execute([$otherId, $otherId, $bySlot[1], $fillDate, $fillDate]);
    bakery_generate_daily_orders_from_standing($db, $fillDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => true,
    ]);
    $movedAfter = $assignmentRow($db, $bySlot[1], $fillDate);
    $assert(
        $movedAfter !== null && (int)$movedAfter['driver_id'] === $otherId && (int)$movedAfter['route_order'] === 7,
        're-run keeps a dated driver move'
    );
    $assert($assignmentCount($db, $bySlot[1], $fillDate) === 1, 'dated driver move is not duplicated back onto the standing driver');
    unset($moved);

    $db->prepare(
        'UPDATE daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         SET doa.delivery_status = \'cancelled\'
         WHERE do.customer_id = ? AND do.order_date = ? AND doa.delivery_date = ?'
    )->execute([$bySlot[2], $fillDate, $fillDate]);
    bakery_generate_daily_orders_from_standing($db, $fillDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => true,
    ]);
    $cancelled = $assignmentRow($db, $bySlot[2], $fillDate);
    $assert($assignmentCount($db, $bySlot[2], $fillDate) === 1, 'cancelled stop is not duplicated');
    $assert($cancelled !== null && (string)$cancelled['delivery_status'] === 'cancelled', 'cancelled stop stays cancelled');

    $db->prepare(
        'DELETE doa FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         WHERE do.customer_id = ? AND do.order_date = ? AND doa.delivery_date = ?'
    )->execute([$bySlot[3], $fillDate, $fillDate]);
    $assert($assignmentCount($db, $bySlot[3], $fillDate) === 0, 'hard-removed stop is gone before the next fill');
    bakery_generate_daily_orders_from_standing($db, $fillDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => true,
    ]);
    $restored = $assignmentRow($db, $bySlot[3], $fillDate);
    $assert(
        $restored !== null && (int)$restored['driver_id'] === $sergioId,
        'hard-removed stop is copied again because removal is not tracked'
    );

    $db->prepare(
        'DELETE doa FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         WHERE do.customer_id = ? AND do.order_date = ? AND doa.delivery_date = ?'
    )->execute([$bySlot[9], $fillDate, $fillDate]);
    $ensured = bakery_ensure_daily_orders_for_date($db, $fillDate, [
        'record_event' => false,
        'assign_routes' => true,
        'skip_if_closed' => true,
    ]);
    $assert(!empty($ensured['ran']), 'scheduler ensure backfills a dated route that is missing standing stops');
    $assert($assignmentCount($db, $bySlot[9], $fillDate) === 1, 'ensure puts the missing Wednesday stop back');
    $ensuredAgain = bakery_ensure_daily_orders_for_date($db, $fillDate, [
        'record_event' => false,
        'assign_routes' => true,
        'skip_if_closed' => true,
    ]);
    $assert(empty($ensuredAgain['ran']), 'ensure is a no-op once every standing stop is on the dated route');
    $assert($assignmentCount($db, $bySlot[9], $fillDate) === 1, 'second ensure does not duplicate the backfilled stop');

    $assert(function_exists('bakery_daily_run_unrouted_standing_orders'), 'Daily Run can list standing orders with no driver');
    if (function_exists('bakery_daily_run_unrouted_standing_orders')) {
        $orphans = bakery_daily_run_unrouted_standing_orders($db, $mondayDate);
        $orphanByName = [];
        foreach ($orphans as $orphan) {
            $orphanByName[(string)$orphan['customer_name']] = $orphan;
        }
        foreach ($orphanNames as $orphanName) {
            $assert(isset($orphanByName[$orphanName]), "Monday orphan $orphanName is flagged");
            $summary = (string)($orphanByName[$orphanName]['summary'] ?? '');
            $assert(strpos($summary, '4') !== false, "Monday orphan $orphanName summary includes the standing quantity");
            if ($sweetId > 0) {
                $assert(strpos($summary, '2') !== false, "Monday orphan $orphanName summary includes the second product");
            }
        }
        $assert(!isset($orphanByName['Route Fill Routed Monday']), 'a Monday store that already has a driver is not flagged');
    }

    $_SESSION['user_id'] = 1;
    $_SESSION['user_email'] = 'route-fill@example.test';
    $_SESSION['user_display_name'] = 'Route Fill Manager';
    $_SESSION['user_role_slug'] = 'administrator';
    $_SESSION['auth_login_at'] = time();
    $_SESSION['auth_last_activity'] = time();
    $removedName = 'Route Fill Sergio 04';
    $removedOrderStmt = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ? LIMIT 1');
    $removedOrderStmt->execute([$bySlot[4], $fillDate]);
    $removedOrderId = (int)$removedOrderStmt->fetchColumn();
    $assert($removedOrderId > 0, 'slot 4 has a dated order before the manager unassigns it');
    $assert(
        bakery_driver_remove_assignment($db, $removedOrderId, $sergioId, $fillDate),
        'manager can unassign slot 4'
    );
    $assert($assignmentCount($db, $bySlot[4], $fillDate) === 0, 'unassigned stop is off the dated route');
    bakery_generate_daily_orders_from_standing($db, $fillDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => true,
    ]);
    $assert(
        $assignmentCount($db, $bySlot[4], $fillDate) === 0,
        'manager removal stays off the next standing fill'
    );
    $ensuredAfterRemoval = bakery_ensure_daily_orders_for_date($db, $fillDate, [
        'record_event' => false,
        'assign_routes' => true,
        'skip_if_closed' => true,
    ]);
    $assert(
        $assignmentCount($db, $bySlot[4], $fillDate) === 0,
        'ensure does not put a manager removal back (ran=' . (!empty($ensuredAfterRemoval['ran']) ? 'yes' : 'no') . ')'
    );
    $assert(function_exists('bakery_route_missing_standing_by_driver'), 'missing standing stops are listed with store names');
    if (function_exists('bakery_route_missing_standing_by_driver')) {
        $missingGroups = bakery_route_missing_standing_by_driver($db, $fillDate);
        $sergioGroup = null;
        foreach ($missingGroups as $group) {
            if ((int)$group['driver_id'] === $sergioId) {
                $sergioGroup = $group;
            }
        }
        $assert($sergioGroup !== null, 'Sergio still has a Restore group after the removal');
        $sergioLabel = (string)($sergioGroup['label'] ?? '');
        $sergioConfirm = (string)($sergioGroup['confirm'] ?? '');
        $assert(strpos($sergioLabel, $removedName) !== false, 'Restore label names Route Fill Sergio 04 (got ' . $sergioLabel . ')');
        $assert(strpos($sergioLabel, '#4') !== false, 'Restore label keeps standing slot 4');
        $assert(strpos($sergioConfirm, $removedName) !== false, 'Restore confirm names the stop it will add back');
    }
    require_once $root . '/includes/driver_assignment_actions.php';
    $restoreResult = bakery_driver_assignment_action_sync_driver_route($db, [
        'driver_id' => $sergioId,
        'delivery_date' => $fillDate,
    ]);
    $assert(
        strpos((string)($restoreResult['message'] ?? ''), $removedName) !== false,
        'restore result names the store it added back (got ' . (string)($restoreResult['message'] ?? '') . ')'
    );
    $assert($assignmentCount($db, $bySlot[4], $fillDate) === 1, 'explicit restore puts the removed stop back');
    bakery_generate_daily_orders_from_standing($db, $fillDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => true,
    ]);
    $assert($assignmentCount($db, $bySlot[4], $fillDate) === 1, 'fill after restore does not duplicate the stop');

    $assert(function_exists('bakery_driver_assignment_restore_label'), 'Restore label names the missing stores');
    if (function_exists('bakery_driver_assignment_restore_label')) {
        $label = bakery_driver_assignment_restore_label(3, ['Amigos (#9)', 'Plaza (#11)', 'Fishtail (#13)']);
        $assert(
            $label === 'Restore 3 missing stops: Amigos (#9), Plaza (#11), Fishtail (#13)',
            'Restore label lists the missing store names'
        );
        $oneLabel = bakery_driver_assignment_restore_label(1, ['Evergreen (#2)']);
        $assert($oneLabel === 'Restore 1 missing stop: Evergreen (#2)', 'Restore label stays singular for one store');
    }
    $assignPage = (string)file_get_contents($root . '/driver_assignment.php');
    $runPage = (string)file_get_contents($root . '/daily_run.php');
    $managerPage = (string)file_get_contents($root . '/manager.php');
    $phonePage = (string)file_get_contents($root . '/includes/manager_phone.php');
    $assert(strpos($assignPage, 'bakery_route_missing_standing_by_driver') !== false, 'Driver Assignment prints store names on Restore');
    $assert(strpos($assignPage, 'data-confirm') !== false, 'Driver Assignment confirm names the stops');
    $assert(strpos($runPage, 'bakery_route_restore_render_forms') !== false, 'Daily Run shows Restore with store names');
    $assert(strpos($managerPage, 'bakery_route_restore_render_forms') !== false, 'manager board shows Restore with store names');
    $assert(strpos($phonePage, 'bakery_route_restore_render_forms') !== false, 'phone shows Restore with store names');
    $assert(strpos($runPage, 'unrouted_standing_orders') !== false, 'Daily Run renders the unrouted standing-order warning');
    $en = require $root . '/lang/en.php';
    $es = require $root . '/lang/es.php';
    foreach ([
        'driver_assignment.restore_missing_one',
        'driver_assignment.restore_missing_many',
        'driver_assignment.restore_missing_hint',
        'driver_assignment.restore_confirm_one',
        'driver_assignment.restore_confirm_many',
        'driver_assignment.restore_done_one',
        'driver_assignment.restore_done_many',
        'driver_assignment.restore_done_none',
        'daily_run.restore_standing_title',
        'daily_run.restore_standing_help',
        'daily_run.unrouted_standing_title',
        'daily_run.unrouted_standing_help',
        'daily_run.unrouted_standing_open',
    ] as $key) {
        $assert(!empty($en[$key]) && !empty($es[$key]), "lang key $key exists in English and Spanish");
    }
} catch (Throwable $e) {
    $assert(false, 'route-fill scenario threw: ' . $e->getMessage());
} finally {
    $fillCleanup();
}

echo "\n=== Cron entry is one line and safe to run twice ===\n";
$schedBody = (string)file_get_contents($root . '/scripts/demand_scheduler.php');
$assert(strpos($schedBody, "bakery_time_clock_autoclose_stale(\$db, null, \$backfill)") !== false, 'the cron script still closes stale punches');
$buildAt = strpos($schedBody, 'bakery_demand_overnight_run(');
$clockAt = strpos($schedBody, 'bakery_time_clock_autoclose_stale(');
$assert($buildAt !== false && $clockAt !== false && $buildAt < $clockAt, 'the cron script builds orders before it closes stale punches');
$clockGuard = strpos($schedBody, "if (\$db instanceof PDO && !empty(\$result['ran'])) {");
$assert($clockGuard !== false && $clockGuard < $clockAt, 'stale punches close only on a run that built, not on a locked or repeat run');
$clockBlock = substr($schedBody, (int)$clockGuard, 600);
$assert(strpos($clockBlock, 'try {') !== false && strpos($clockBlock, 'catch (Throwable') !== false && strpos($clockBlock, 'error_log(') !== false, 'a time clock error is caught and logged');
$refusedLine = bakery_demand_overnight_log_line(['sell_day' => '2026-12-11', 'ran' => false, 'reason' => 'refused'], 'bakerysf');
$assert(strpos($refusedLine, 'sell_day=2026-12-11 ran=0 reason=refused ') === 0, 'a refused run still writes the sell_day line');
$failedLine = bakery_demand_overnight_log_line(['sell_day' => '2026-12-11', 'ran' => false, 'reason' => 'failed'], '');
$assert(strpos($failedLine, 'sell_day=2026-12-11 ran=0 reason=failed ') === 0, 'a failed run still writes the sell_day line');
$assert(substr_count($schedBody, 'echo ') === 2, 'the cron script has one result echo and one json echo');
$clearProbeHeartbeat();
$carryBefore = (int)$db->query('SELECT COUNT(*) FROM route_carry_forwards')->fetchColumn();
$php = escapeshellarg(PHP_BINARY);
$script = escapeshellarg($root . '/scripts/demand_scheduler.php');
$cronErr = $root . '/storage/cron/demand_scheduler_test_err.txt';
if (!is_dir($root . '/storage/cron')) {
    mkdir($root . '/storage/cron', 0775, true);
}
$runCron = static function () use ($php, $script, $cronErr): array {
    $lines = [];
    $code = 0;
    exec($php . ' ' . $script . ' --force 2>' . escapeshellarg($cronErr), $lines, $code);
    return ['code' => $code, 'lines' => $lines];
};
$other = null;
try {
    $other = check_mysql_connection();
    $lockStmt = $other->prepare('SELECT GET_LOCK(?, 2)');
    $lockStmt->execute([bakery_demand_self_heal_lock_name($other)]);
    $gotLock = (string)$lockStmt->fetchColumn();
    $assert($gotLock === '1', 'the test holds the overnight lock');
    $lockedRun = $runCron();
    $assert($lockedRun['code'] === 0, 'a locked cron exits 0');
    $assert(count($lockedRun['lines']) === 1, 'a locked cron logs one line');
    $lockedLine = (string)($lockedRun['lines'][0] ?? '');
    $assert(strpos($lockedLine, 'reason=locked') !== false && strpos($lockedLine, 'ran=0') !== false, 'a locked cron reports locked and does not build');
    $assert((int)$db->query('SELECT COUNT(*) FROM route_carry_forwards')->fetchColumn() === $carryBefore, 'a locked cron adds no carry copy');
} catch (Throwable $e) {
    $assert(false, 'locked cron scenario threw: ' . $e->getMessage());
} finally {
    if ($other instanceof PDO) {
        $other->prepare('SELECT RELEASE_LOCK(?)')->execute([bakery_demand_self_heal_lock_name($other)]);
    }
}
$clearProbeHeartbeat();
$nowPt = new DateTimeImmutable('now', new DateTimeZone('America/Los_Angeles'));
bakery_cron_record_run($db, 'demand_scheduler', 'ok', ['source' => 'scheduler-test'], $nowPt);
$okBefore = (int)$db->query("SELECT COUNT(*) FROM operational_events WHERE event_type = 'cron_run' AND summary = 'Cron demand_scheduler ok'")->fetchColumn();
$firstCron = $runCron();
$secondCron = $runCron();
$assert($firstCron['code'] === 0 && count($firstCron['lines']) === 1, 'a second run the same day logs one line');
$assert(strpos((string)($firstCron['lines'][0] ?? ''), 'reason=already_built') !== false, 'a second run the same day does not build');
$assert($secondCron['code'] === 0 && count($secondCron['lines']) === 1, 'a third run the same day still logs one line');
$assert(strpos((string)($secondCron['lines'][0] ?? ''), 'ran=0') !== false, 'a third run the same day stays a no-op');
$okAfter = (int)$db->query("SELECT COUNT(*) FROM operational_events WHERE event_type = 'cron_run' AND summary = 'Cron demand_scheduler ok'")->fetchColumn();
$assert($okAfter === $okBefore, 'repeat cron runs do not stamp another success');
$assert((int)$db->query('SELECT COUNT(*) FROM route_carry_forwards')->fetchColumn() === $carryBefore, 'repeat cron runs do not add a carry copy');
$refusedLines = [];
$refusedCode = 0;
exec($php . ' ' . $script . ' 2>' . escapeshellarg($cronErr), $refusedLines, $refusedCode);
$assert($refusedCode === 1, 'a run the database guard refuses exits 1');
$assert(count($refusedLines) === 1, 'a refused run logs one line');
$assert(preg_match('/^sell_day=\d{4}-\d{2}-\d{2} ran=0 reason=refused /', (string)($refusedLines[0] ?? '')) === 1, 'a refused run is visible to grep "^sell_day=" with reason=refused');
$assert((int)$db->query('SELECT COUNT(*) FROM route_carry_forwards')->fetchColumn() === $carryBefore, 'a refused run adds no carry copy');
$clearProbeHeartbeat();
@unlink($root . '/storage/cron/demand_scheduler_test_err.txt');

echo "\n=== Archived standing driver leaves the order unassigned ===\n";
require_once $root . '/includes/driver_assignments.php';
$_SESSION['user_id'] = 1;
$_SESSION['user_email'] = 'route-hygiene@example.test';
$_SESSION['user_display_name'] = 'Route Hygiene';
$_SESSION['user_role_slug'] = 'administrator';
$hygieneDate = '2099-12-11'; // Friday
$hygieneWeekday = bakery_standing_day_from_date($hygieneDate);
$hygieneProduct = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
$hygieneDriverStmt = $db->prepare('INSERT INTO drivers (name, archived) VALUES (?, 1)');
$hygieneDriverStmt->execute(['Hygiene Archived Juan']);
$hygieneDriverId = (int)$db->lastInsertId();
$hygieneOrigin = (function_exists('column_exists') && column_exists($db, 'customers', 'sfb_origin')) ? ", sfb_origin" : '';
$hygieneOriginVal = $hygieneOrigin !== '' ? ", 'human'" : '';
$db->prepare(
    'INSERT INTO customers (name, address, is_active' . $hygieneOrigin . ') VALUES (?, ?, 1' . $hygieneOriginVal . ')'
)->execute(['Hygiene Archived Store', '1 Hygiene Way']);
$hygieneCustomerId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, 4)'
)->execute([$hygieneCustomerId, $hygieneProduct, $hygieneWeekday]);
$db->prepare(
    'INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (?, ?, ?, 1)'
)->execute([$hygieneWeekday, $hygieneDriverId, $hygieneCustomerId]);
$hygieneCleanup = static function () use ($db, $hygieneCustomerId, $hygieneDriverId, $hygieneDate): void {
    $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ?');
    $orderIds->execute([$hygieneCustomerId, $hygieneDate]);
    $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
    if ($ids !== []) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($ph)")->execute($ids);
        $db->prepare("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($ph)")->execute($ids);
        $db->prepare("DELETE FROM daily_orders WHERE id IN ($ph)")->execute($ids);
    }
    $db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$hygieneCustomerId]);
    $db->prepare('DELETE FROM standing_routes WHERE customer_id = ?')->execute([$hygieneCustomerId]);
    $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$hygieneCustomerId]);
    $db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$hygieneDriverId]);
    if (function_exists('bakery_operational_events_ready') && bakery_operational_events_ready($db)) {
        $db->prepare('DELETE FROM operational_events WHERE operational_date = ?')->execute([$hygieneDate]);
    }
};
try {
    $hygiene = bakery_generate_daily_orders_from_standing($db, $hygieneDate, [
        'overwrite_changed' => false,
        'record_event' => true,
        'assign_routes' => true,
        'only_customer_id' => $hygieneCustomerId,
    ]);
    $orderCountStmt = $db->prepare('SELECT COUNT(*) FROM daily_orders WHERE customer_id = ? AND order_date = ?');
    $orderCountStmt->execute([$hygieneCustomerId, $hygieneDate]);
    $assert((int)$orderCountStmt->fetchColumn() === 1, 'archived standing driver still creates the dated order');
    $assignCountStmt = $db->prepare(
        'SELECT COUNT(*)
         FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         WHERE do.customer_id = ? AND do.order_date = ?'
    );
    $assignCountStmt->execute([$hygieneCustomerId, $hygieneDate]);
    $assert((int)$assignCountStmt->fetchColumn() === 0, 'archived standing driver gets no stop');
    $assert((int)($hygiene['orders_without_route'] ?? 0) === 1, 'summary counts the archived-driver order as without a route');
    $gapStores = $hygiene['orders_without_route_stores'] ?? [];
    $gapIds = array_map(static fn(array $row): int => (int)($row['customer_id'] ?? 0), is_array($gapStores) ? $gapStores : []);
    $assert(in_array($hygieneCustomerId, $gapIds, true), 'summary names the store that has no driver');
    $eventStmt = $db->prepare(
        "SELECT metadata FROM operational_events
         WHERE event_type = 'daily_order_generated' AND operational_date = ?
         ORDER BY id DESC LIMIT 1"
    );
    $eventStmt->execute([$hygieneDate]);
    $eventMeta = json_decode((string)$eventStmt->fetchColumn(), true);
    $assert(is_array($eventMeta) && (int)($eventMeta['orders_without_route'] ?? 0) === 1, 'generation event records orders_without_route');
    $eventStoreIds = [];
    foreach (($eventMeta['orders_without_route_stores'] ?? []) as $store) {
        $eventStoreIds[] = (int)($store['customer_id'] ?? 0);
    }
    $assert(in_array($hygieneCustomerId, $eventStoreIds, true), 'generation event names the store with no driver');
    $missingStmt = $db->prepare(
        'SELECT COUNT(*)
         FROM standing_routes sr
         JOIN drivers d ON d.id = sr.driver_id
         WHERE sr.customer_id = ? AND COALESCE(d.archived, 0) = 0'
    );
    $missingStmt->execute([$hygieneCustomerId]);
    $assert((int)$missingStmt->fetchColumn() === 0, 'the archived-driver store is not on an active standing route');
    $ensured = bakery_ensure_daily_orders_for_date($db, $hygieneDate, [
        'record_event' => false,
        'assign_routes' => true,
        'skip_if_closed' => false,
    ]);
    $assignCountStmt->execute([$hygieneCustomerId, $hygieneDate]);
    $assert((int)$assignCountStmt->fetchColumn() === 0, 'self-heal does not place the archived-driver store on a route');
    unset($ensured);
    $gapIdsAfterGenerate = array_map(
        static fn(array $row): int => (int)($row['id'] ?? 0),
        bakery_unassigned_for_date($db, $hygieneDate)
    );
    $assert(in_array($hygieneCustomerId, $gapIdsAfterGenerate, true), 'unassigned list names the archived-driver store with no stop');

    $hygieneOrderIdStmt = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ? LIMIT 1');
    $hygieneOrderIdStmt->execute([$hygieneCustomerId, $hygieneDate]);
    $hygieneOrderId = (int)$hygieneOrderIdStmt->fetchColumn();
    $assert($hygieneOrderId > 0, 'archived-driver store has a dated order before the existing-stop check');
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, 1, \'pending\')'
    )->execute([$hygieneOrderId, $hygieneDriverId, $hygieneDate]);
    $db->prepare('UPDATE daily_orders SET driver_id = ? WHERE id = ?')->execute([$hygieneDriverId, $hygieneOrderId]);
    $gapIdsExisting = array_map(
        static fn(array $row): int => (int)($row['id'] ?? 0),
        bakery_unassigned_for_date($db, $hygieneDate)
    );
    $assert(in_array($hygieneCustomerId, $gapIdsExisting, true), 'an existing stop on an archived driver still needs a real driver');
    $keptDriverStmt = $db->prepare(
        'SELECT doa.driver_id FROM daily_order_assignments doa WHERE doa.daily_order_id = ? AND doa.delivery_date = ?'
    );
    $keptDriverStmt->execute([$hygieneOrderId, $hygieneDate]);
    $assert((int)$keptDriverStmt->fetchColumn() === $hygieneDriverId, 'the archived-driver stop stays on that driver');
    $hygieneAgain = bakery_generate_daily_orders_from_standing($db, $hygieneDate, [
        'overwrite_changed' => false,
        'record_event' => true,
        'assign_routes' => true,
        'only_customer_id' => $hygieneCustomerId,
    ]);
    $keptDriverStmt->execute([$hygieneOrderId, $hygieneDate]);
    $assert((int)$keptDriverStmt->fetchColumn() === $hygieneDriverId, 'generation does not move the archived-driver stop');
    $assert((int)($hygieneAgain['orders_without_route'] ?? 0) === 1, 'generation counts the existing archived-driver stop as without a route');
    $againGapIds = array_map(
        static fn(array $row): int => (int)($row['customer_id'] ?? 0),
        is_array($hygieneAgain['orders_without_route_stores'] ?? null) ? $hygieneAgain['orders_without_route_stores'] : []
    );
    $assert(in_array($hygieneCustomerId, $againGapIds, true), 'generation names the store whose dated driver is archived');
    $ensuredExisting = bakery_ensure_daily_orders_for_date($db, $hygieneDate, [
        'record_event' => false,
        'assign_routes' => true,
        'skip_if_closed' => false,
    ]);
    unset($ensuredExisting);
    $keptDriverStmt->execute([$hygieneOrderId, $hygieneDate]);
    $assert((int)$keptDriverStmt->fetchColumn() === $hygieneDriverId, 'self-heal does not move the archived-driver stop');
    $gapIdsAfterHeal = array_map(
        static fn(array $row): int => (int)($row['id'] ?? 0),
        bakery_unassigned_for_date($db, $hygieneDate)
    );
    $assert(in_array($hygieneCustomerId, $gapIdsAfterHeal, true), 'after self-heal the archived-driver stop still needs a real driver');
} catch (Throwable $e) {
    $assert(false, 'archived-driver generation threw: ' . $e->getMessage());
} finally {
    $hygieneCleanup();
}

echo "\n=== Make regular writes standing routes through the one writer ===\n";
$assignSrc = (string)file_get_contents($root . '/includes/driver_assignments.php');
$assert(strpos($assignSrc, 'bakery_standing_route_save(') !== false, 'Make regular calls bakery_standing_route_save');
$assert(stripos($assignSrc, 'INSERT INTO standing_routes') === false, 'driver_assignments.php has no direct standing_routes insert');
$regularDate = '2099-12-12'; // Saturday
$regularWeekday = bakery_standing_day_from_date($regularDate);
$regularDriverStmt = $db->prepare('INSERT INTO drivers (name) VALUES (?)');
$regularDriverStmt->execute(['Hygiene Regular Driver']);
$regularDriverId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO customers (name, address, is_active' . $hygieneOrigin . ') VALUES (?, ?, 1' . $hygieneOriginVal . ')'
)->execute(['Hygiene Regular Store', '2 Hygiene Way']);
$regularCustomerId = (int)$db->lastInsertId();
try {
    $beforeRows = (int)$db->query('SELECT COUNT(*) FROM standing_routes WHERE customer_id = ' . (int)$regularCustomerId)->fetchColumn();
    $assert($beforeRows === 0, 'Make regular starts with no standing row');
    bakery_driver_add_customer_to_route($db, $regularCustomerId, $regularDriverId, $regularDate, true, [], false, []);
    $afterStmt = $db->prepare(
        'SELECT COUNT(*) FROM standing_routes WHERE customer_id = ? AND driver_id = ? AND day_of_week = ?'
    );
    $afterStmt->execute([$regularCustomerId, $regularDriverId, $regularWeekday]);
    $assert((int)$afterStmt->fetchColumn() === 1, 'Make regular writes exactly one standing row');
    $totalStmt = $db->prepare('SELECT COUNT(*) FROM standing_routes WHERE customer_id = ?');
    $totalStmt->execute([$regularCustomerId]);
    $assert((int)$totalStmt->fetchColumn() === 1, 'Make regular does not leave a second standing row');
} catch (Throwable $e) {
    $assert(false, 'Make regular scenario threw: ' . $e->getMessage());
} finally {
    $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ?');
    $orderIds->execute([$regularCustomerId]);
    $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
    if ($ids !== []) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($ph)")->execute($ids);
        $db->prepare("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($ph)")->execute($ids);
        $db->prepare("DELETE FROM daily_orders WHERE id IN ($ph)")->execute($ids);
    }
    $db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$regularCustomerId]);
    $db->prepare('DELETE FROM standing_routes WHERE customer_id = ?')->execute([$regularCustomerId]);
    $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$regularCustomerId]);
    $db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$regularDriverId]);
}

echo "\n=== Make regular with a chosen line does not also copy the regular day ===\n";
$chosenDate = '2099-12-18'; // Friday
$chosenWeekday = bakery_standing_day_from_date($chosenDate);
$otherWeekday = $chosenWeekday === 1 ? 2 : 1;
$chosenProducts = $db->query('SELECT id FROM products ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
$productA = (int)($chosenProducts[0] ?? 0);
$productB = (int)($chosenProducts[1] ?? 0);
$assert($productA > 0 && $productB > 0 && $productA !== $productB, 'Make regular chosen-line test has two products');
$chosenDriverStmt = $db->prepare('INSERT INTO drivers (name) VALUES (?)');
$chosenDriverStmt->execute(['Hygiene Chosen Driver']);
$chosenDriverId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO customers (name, address, is_active' . $hygieneOrigin . ') VALUES (?, ?, 1' . $hygieneOriginVal . ')'
)->execute(['Hygiene Chosen Store', '3 Hygiene Way']);
$chosenCustomerId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, 6)'
)->execute([$chosenCustomerId, $productA, $otherWeekday]);
try {
    bakery_driver_add_customer_to_route(
        $db,
        $chosenCustomerId,
        $chosenDriverId,
        $chosenDate,
        true,
        [['product_id' => $productB, 'quantity' => 10]],
        false,
        []
    );
    $chosenLines = $db->prepare(
        'SELECT product_id, quantity FROM standing_orders WHERE customer_id = ? AND day_of_week = ? AND quantity > 0 ORDER BY product_id'
    );
    $chosenLines->execute([$chosenCustomerId, $chosenWeekday]);
    $chosenMap = [];
    foreach ($chosenLines->fetchAll(PDO::FETCH_ASSOC) as $line) {
        $chosenMap[(int)$line['product_id']] = (int)$line['quantity'];
    }
    $assert($chosenMap === [$productB => 10], 'Friday standing is exactly the chosen line');
    $assert(!isset($chosenMap[$productA]), 'Friday standing does not also copy product A from the regular day');
} catch (Throwable $e) {
    $assert(false, 'Make regular chosen-line scenario threw: ' . $e->getMessage());
} finally {
    $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ?');
    $orderIds->execute([$chosenCustomerId]);
    $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
    if ($ids !== []) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($ph)")->execute($ids);
        $db->prepare("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($ph)")->execute($ids);
        $db->prepare("DELETE FROM daily_orders WHERE id IN ($ph)")->execute($ids);
    }
    $db->prepare('DELETE FROM standing_orders WHERE customer_id = ?')->execute([$chosenCustomerId]);
    $db->prepare('DELETE FROM standing_routes WHERE customer_id = ?')->execute([$chosenCustomerId]);
    $db->prepare('DELETE FROM customers WHERE id = ?')->execute([$chosenCustomerId]);
    $db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$chosenDriverId]);
}

echo "\n=== Zeroed or route-only archived-driver stores are not counted ===\n";
$gapDate = '2099-12-19'; // Saturday
$gapWeekday = bakery_standing_day_from_date($gapDate);
$gapDriverStmt = $db->prepare('INSERT INTO drivers (name, archived) VALUES (?, 1)');
$gapDriverStmt->execute(['Hygiene Gap Archived']);
$gapDriverId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO customers (name, address, is_active' . $hygieneOrigin . ') VALUES (?, ?, 1' . $hygieneOriginVal . ')'
)->execute(['Hygiene Zero Archived Store', '4 Hygiene Way']);
$zeroGapId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO customers (name, address, is_active' . $hygieneOrigin . ') VALUES (?, ?, 1' . $hygieneOriginVal . ')'
)->execute(['Hygiene Route Only Archived Store', '5 Hygiene Way']);
$routeOnlyGapId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, 4)'
)->execute([$zeroGapId, $hygieneProduct, $gapWeekday]);
$db->prepare(
    'INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (?, ?, ?, 1)'
)->execute([$gapWeekday, $gapDriverId, $zeroGapId]);
$db->prepare(
    'INSERT INTO standing_routes (day_of_week, driver_id, customer_id, route_order) VALUES (?, ?, ?, 2)'
)->execute([$gapWeekday, $gapDriverId, $routeOnlyGapId]);
$gapCleanupIds = [$zeroGapId, $routeOnlyGapId];
try {
    bakery_generate_daily_orders_from_standing($db, $gapDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => true,
        'only_customer_id' => $zeroGapId,
    ]);
    $zeroOrderStmt = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ?');
    $zeroOrderStmt->execute([$zeroGapId, $gapDate]);
    $zeroOrderId = (int)$zeroOrderStmt->fetchColumn();
    $assert($zeroOrderId > 0, 'archived-driver store with standing goods gets a dated order');
    $db->prepare('UPDATE daily_order_items SET quantity = 0 WHERE daily_order_id = ?')->execute([$zeroOrderId]);
    if (function_exists('column_exists') && column_exists($db, 'daily_orders', 'standing_fill_blocked')) {
        $db->prepare('UPDATE daily_orders SET standing_fill_blocked = 1, total_amount = 0 WHERE id = ?')->execute([$zeroOrderId]);
    }
    $zeroAgain = bakery_generate_daily_orders_from_standing($db, $gapDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => true,
        'only_customer_id' => $zeroGapId,
    ]);
    $zeroGapIds = array_map(
        static fn(array $row): int => (int)($row['customer_id'] ?? 0),
        is_array($zeroAgain['orders_without_route_stores'] ?? null) ? $zeroAgain['orders_without_route_stores'] : []
    );
    $assert(!in_array($zeroGapId, $zeroGapIds, true), 'a zeroed archived-driver store is not counted as without a route');
    $routeOnly = bakery_generate_daily_orders_from_standing($db, $gapDate, [
        'overwrite_changed' => false,
        'record_event' => false,
        'assign_routes' => true,
        'only_customer_id' => $routeOnlyGapId,
    ]);
    $routeOnlyOrder = $db->prepare('SELECT COUNT(*) FROM daily_orders WHERE customer_id = ? AND order_date = ?');
    $routeOnlyOrder->execute([$routeOnlyGapId, $gapDate]);
    $assert((int)$routeOnlyOrder->fetchColumn() === 0, 'a route-only archived-driver store does not get an empty shell order');
    $routeOnlyGapIds = array_map(
        static fn(array $row): int => (int)($row['customer_id'] ?? 0),
        is_array($routeOnly['orders_without_route_stores'] ?? null) ? $routeOnly['orders_without_route_stores'] : []
    );
    $assert(!in_array($routeOnlyGapId, $routeOnlyGapIds, true), 'a route-only archived-driver store is not counted as without a route');
} catch (Throwable $e) {
    $assert(false, 'archived-driver gap scenario threw: ' . $e->getMessage());
} finally {
    $ph = implode(',', array_fill(0, count($gapCleanupIds), '?'));
    $orderIds = $db->prepare("SELECT id FROM daily_orders WHERE customer_id IN ($ph)");
    $orderIds->execute($gapCleanupIds);
    $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
    if ($ids !== []) {
        $orderPh = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($orderPh)")->execute($ids);
        $db->prepare("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($orderPh)")->execute($ids);
        $db->prepare("DELETE FROM daily_orders WHERE id IN ($orderPh)")->execute($ids);
    }
    $db->prepare("DELETE FROM standing_orders WHERE customer_id IN ($ph)")->execute($gapCleanupIds);
    $db->prepare("DELETE FROM standing_routes WHERE customer_id IN ($ph)")->execute($gapCleanupIds);
    $db->prepare("DELETE FROM customers WHERE id IN ($ph)")->execute($gapCleanupIds);
    $db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$gapDriverId]);
}

echo "\nPassed: $pass\nFailed: $fail\n";
exit($fail > 0 ? 1 : 0);
