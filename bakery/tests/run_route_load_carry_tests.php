<?php
/**
 * Route overload math and missed pan dulce carry-forward.
 *
 * Usage: php tests/run_route_load_carry_tests.php
 * Database: bakerysf_test only.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
$db = require $root . '/tests/harness.php';
require_once $root . '/includes/route_load.php';
require_once $root . '/includes/pan_carry.php';
require_once $root . '/includes/i18n.php';
require_once $root . '/includes/schema_sql.php';

$fail = 0;
$assert = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};

echo "=== Time math ===\n";
$trimmed = bakery_route_load_service_samples([10, 12, 11, 13, 14, 15, 90, 1], 2, 10);
$assert($trimmed === [11.0, 12.0, 13.0, 14.0, 15.0], 'bulk closes under 2 minutes drop, then one outlier from each end');
$assert(bakery_route_load_median($trimmed) === 13.0, 'trimmed median is 13');
$assert(bakery_route_load_median([18, 22]) === 20.0, 'even median averages the two middle values');

$override = bakery_route_load_service_choice([20, 22, 24], 12, 20, 1, 10, 2);
$assert($override['minutes'] === 12 && $override['source'] === 'override' && $override['samples'] === 3, 'a manager override wins and still reports the sample count');
$history = bakery_route_load_service_choice([18, 22, 1], null, 20, 1, 0, 2);
$assert($history['minutes'] === 20 && $history['source'] === 'history' && $history['samples'] === 2, 'service history is the median after the bulk filter');
$fallback = bakery_route_load_service_choice([1], null, 20, 1, 0, 2);
$assert($fallback['minutes'] === 20 && $fallback['source'] === 'default' && $fallback['samples'] === 0, 'service falls back to the default when history is empty');

$driveShort = bakery_route_load_drive_choice([10, 14], 3, 0, 2, 6, 15);
$assert($driveShort['source'] === 'distance' && $driveShort['minutes'] === 6 && $driveShort['samples'] === 2, 'two drive samples stay under the minimum and use distance');
$driveDefault = bakery_route_load_drive_choice([10, 14], 3, 0, 2, null, 15);
$assert($driveDefault['source'] === 'default' && $driveDefault['minutes'] === 15, 'drive falls back to 15 minutes without history or coordinates');
$driveReady = bakery_route_load_drive_choice([10, 12, 14], 3, 0, 2, 6, 15);
$assert($driveReady['source'] === 'history' && $driveReady['minutes'] === 12 && $driveReady['samples'] === 3, 'three drive samples use the learned median');

$miles = bakery_route_load_haversine_minutes(37.78, -122.41, 37.76, -122.42, 15);
$assert($miles === 6, 'straight-line minutes use stored coordinates and the speed factor');
$assert(bakery_route_load_haversine_minutes(null, null, 37.76, -122.42, 15) === null, 'missing coordinates do not invent a drive time');

$stops = [];
for ($i = 0; $i < 24; $i++) {
    $stops[] = ['service' => 20, 'drive' => $i === 0 ? 0 : 15];
}
$projected = bakery_route_load_project('08:00:00', $stops, '17:00:00', 15);
$assert($projected['finish_label'] === '9:45 PM' && $projected['stop_count'] === 24, '24 default stops from 8:00 finish at 9:45 PM');
$assert($projected['over_stops'] && $projected['over_time'] && $projected['warn'], '24 stops after 5 PM is an overload');
$example = bakery_route_load_project('08:00:00', [['service' => 870, 'drive' => 0]], '17:00:00', 15);
$assert($example['finish_label'] === '10:30 PM', '8:00 plus 870 minutes is 10:30 PM');
$onTime = bakery_route_load_project('08:00:00', [['service' => 540, 'drive' => 0]], '17:00:00', 15);
$assert($onTime['finish_label'] === '5:00 PM' && $onTime['over_time'] === false, 'a finish at exactly 5 PM is not after the limit');
$exactStops = [];
for ($i = 0; $i < 15; $i++) {
    $exactStops[] = ['service' => 1, 'drive' => 0];
}
$exact = bakery_route_load_project('08:00:00', $exactStops, '17:00:00', 15);
$assert($exact['over_stops'] === false && $exact['warn'] === false, 'exactly 15 stops is not over the stop limit');
$oneMore = $exactStops;
$oneMore[] = ['service' => 1, 'drive' => 0];
$overStops = bakery_route_load_project('08:00:00', $oneMore, '23:59:00', 15);
$assert($overStops['over_stops'] === true && $overStops['warn'] === true, '16 stops is over the stop limit');

foreach (['driver' => false, 'driver_assistant' => false, 'baker' => false, 'cashier' => false, '' => false, 'administrator' => true, 'manager' => true] as $role => $allowed) {
    $assert(bakery_route_load_role_may_see_warning($role === '' ? null : $role) === $allowed, 'role ' . ($role === '' ? 'empty' : $role) . ($allowed ? ' sees' : ' does not see') . ' the warning');
}

$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('es', false);
$assert(
    bakery_route_load_warning_line('Marcos', 24, '10:30 PM') === 'Marcos: 24 paradas, termina ~10:30 PM',
    'Spanish warning line matches the example'
);
$assert(bakery_t('pan_carry.label') === 'Pendiente de ayer', 'Spanish carry label is Pendiente de ayer');
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('en', false);

echo "\n=== Hooks ===\n";
$closeSrc = (string)file_get_contents($root . '/includes/daily_run.php');
$schedSrc = (string)file_get_contents($root . '/scripts/demand_scheduler.php');
$genSrc = (string)file_get_contents($root . '/includes/daily_order_generation.php');
$deliverSrc = (string)file_get_contents($root . '/complete_delivery.php');
$assert(strpos($closeSrc, 'bakery_pan_carry_forward_day') !== false, 'close of day carries missed pan dulce');
$assert(strpos($schedSrc, 'bakery_demand_overnight_run') !== false, 'demand_scheduler runs the shared overnight build');
$assert(strpos($genSrc, 'bakery_pan_carry_forward_recent') !== false, 'the overnight build carries recent misses');
$assert(strpos($genSrc, 'bakery_route_load_rebuild') !== false, 'the overnight build rebuilds route time history');
$assert(strpos($deliverSrc, 'bakery_route_load_refresh_order') !== false, 'a delivery close refreshes that stop');
$assert(strpos($genSrc, 'bakery_ensure_daily_orders_horizon') !== false, 'the overnight job still materializes dated orders');

echo "\n=== History and carry on bakerysf_test ===\n";
$assert(bakery_route_load_ready($db), 'migration 112 route load settings are installed');
$assert(bakery_pan_carry_ready($db), 'migration 112 carry table is installed');
// Apply 125 from its file and record it in the ledger, like the migration
// runner, so a later migration run does not try to add the column again.
$carryMigrationId = '125_carry_only_real_misses';
if (!function_exists('column_exists') || !column_exists($db, 'route_load_settings', 'carry_only_real_misses')) {
    foreach (bakery_parse_sql_file($root . '/database/schema/' . $carryMigrationId . '.sql') as $statement) {
        $db->exec($statement);
    }
}
if (table_exists($db, 'schema_migrations')) {
    $db->prepare('INSERT IGNORE INTO schema_migrations (id) VALUES (?)')->execute([$carryMigrationId]);
    $ledger = $db->prepare('SELECT COUNT(*) FROM schema_migrations WHERE id = ?');
    $ledger->execute([$carryMigrationId]);
    $assert((int)$ledger->fetchColumn() === 1, 'migration 125 is recorded in schema_migrations');
}
$assert(bakery_pan_carry_only_real_misses($db) === true, 'carry_only_real_misses defaults to copying only real misses');
$setCarryRule = static function (bool $onlyReal) use ($db): void {
    $db->prepare('UPDATE route_load_settings SET carry_only_real_misses = ? WHERE id = 1')->execute([$onlyReal ? 1 : 0]);
};

$panId = (int)$db->query(
    "SELECT p.id FROM products p
     JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id
     WHERE LOWER(pl.name) = 'pan dulce' ORDER BY p.id LIMIT 1"
)->fetchColumn();
$loafId = (int)$db->query(
    "SELECT p.id FROM products p
     JOIN dough_types dt ON dt.id = p.dough_type_id
     JOIN product_lines pl ON pl.id = dt.product_line_id
     WHERE LOWER(pl.name) = 'sour flour' ORDER BY p.id LIMIT 1"
)->fetchColumn();
$assert($panId > 0 && $loafId > 0 && $panId !== $loafId, 'fixtures have a pan dulce product and a sour flour product');

$prefix = 'RouteLoad ';
$customerIds = [];
$driverIds = [];
$savedSettings = bakery_route_load_settings($db);
$savedService = $db->query('SELECT customer_id, median_minutes, sample_count FROM route_service_stats')->fetchAll(PDO::FETCH_ASSOC);
$savedDrive = $db->query('SELECT from_customer_id, to_customer_id, median_minutes, sample_count FROM route_drive_stats')->fetchAll(PDO::FETCH_ASSOC);

$cleanup = static function () use ($db, &$customerIds, &$driverIds, $prefix, $savedSettings, $savedService, $savedDrive): void {
    $names = $db->prepare('SELECT id FROM customers WHERE name LIKE ?');
    $names->execute([$prefix . '%']);
    foreach ($names->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $customerIds[] = (int)$id;
    }
    $customerIds = array_values(array_unique(array_filter($customerIds)));
    $driverNames = $db->prepare('SELECT id FROM drivers WHERE name LIKE ?');
    $driverNames->execute([$prefix . '%']);
    foreach ($driverNames->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $driverIds[] = (int)$id;
    }
    $driverIds = array_values(array_unique(array_filter($driverIds)));
    if ($customerIds !== []) {
        $in = implode(',', $customerIds);
        if (table_exists($db, 'special_orders')) {
            $specialIds = $db->query("SELECT id FROM special_orders WHERE customer_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
            if ($specialIds) {
                $specialIn = implode(',', array_map('intval', $specialIds));
                $db->exec("DELETE FROM special_order_lines WHERE special_order_id IN ($specialIn)");
            }
            $db->exec("DELETE FROM special_orders WHERE customer_id IN ($in)");
        }
        $orderIds = $db->query("SELECT id FROM daily_orders WHERE customer_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
        if ($orderIds) {
            $orderIn = implode(',', array_map('intval', $orderIds));
            $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ($orderIn)");
            $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($orderIn)");
            if (table_exists($db, 'operational_events')) {
                $db->exec("DELETE FROM operational_events WHERE daily_order_id IN ($orderIn) OR customer_id IN ($in)");
            }
            $db->exec("DELETE FROM daily_orders WHERE id IN ($orderIn)");
        }
        $db->exec("DELETE FROM standing_orders WHERE customer_id IN ($in)");
        if (table_exists($db, 'standing_routes')) {
            $db->exec("DELETE FROM standing_routes WHERE customer_id IN ($in)");
        }
        if (table_exists($db, 'customer_delivery_skips')) {
            $db->exec("DELETE FROM customer_delivery_skips WHERE customer_id IN ($in)");
        }
        if (table_exists($db, 'dated_route_removals')) {
            $db->exec("DELETE FROM dated_route_removals WHERE customer_id IN ($in)");
        }
        if (table_exists($db, 'driver_photos')) {
            $db->exec("DELETE FROM driver_photos WHERE customer_id IN ($in)");
        }
        if (table_exists($db, 'route_service_overrides')) {
            $db->exec("DELETE FROM route_service_overrides WHERE customer_id IN ($in)");
        }
        if (table_exists($db, 'route_carry_forwards')) {
            if (table_exists($db, 'field_audit')) {
                $carryIds = $db->query("SELECT id FROM route_carry_forwards WHERE customer_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
                if ($carryIds) {
                    $carryIn = implode(',', array_map('intval', $carryIds));
                    $db->exec("DELETE FROM field_audit WHERE entity_type = 'route_carry' AND entity_id IN ($carryIn)");
                }
                $db->exec("DELETE FROM field_audit WHERE entity_type = 'route_service_override' AND entity_id IN ($in)");
            }
            $db->exec("DELETE FROM route_carry_forwards WHERE customer_id IN ($in)");
        }
        $db->exec("DELETE FROM customers WHERE id IN ($in)");
    }
    if ($driverIds !== []) {
        $driverIn = implode(',', $driverIds);
        $db->exec("DELETE FROM daily_order_assignments WHERE driver_id IN ($driverIn)");
        $db->exec("DELETE FROM drivers WHERE id IN ($driverIn)");
    }
    if (table_exists($db, 'field_audit')) {
        $db->exec("DELETE FROM field_audit WHERE entity_type = 'route_load_settings' AND entity_id = 1");
    }
    bakery_route_load_save_settings($db, $savedSettings);
    $db->exec('DELETE FROM route_service_stats');
    $db->exec('DELETE FROM route_drive_stats');
    $serviceStmt = $db->prepare('INSERT INTO route_service_stats (customer_id, median_minutes, sample_count) VALUES (?, ?, ?)');
    foreach ($savedService as $row) {
        $serviceStmt->execute([(int)$row['customer_id'], $row['median_minutes'], (int)$row['sample_count']]);
    }
    $driveStmt = $db->prepare('INSERT INTO route_drive_stats (from_customer_id, to_customer_id, median_minutes, sample_count) VALUES (?, ?, ?, ?)');
    foreach ($savedDrive as $row) {
        $driveStmt->execute([(int)$row['from_customer_id'], (int)$row['to_customer_id'], $row['median_minutes'], (int)$row['sample_count']]);
    }
    if (function_exists('column_exists') && column_exists($db, 'route_load_settings', 'carry_only_real_misses')) {
        $db->exec('UPDATE route_load_settings SET carry_only_real_misses = 1 WHERE id = 1');
    }
};
register_shutdown_function($cleanup);
$cleanup();
$customerIds = [];
$driverIds = [];

$insertCustomer = static function (string $name, ?float $lat = null, ?float $lng = null) use ($db, &$customerIds, $prefix): int {
    $db->prepare('INSERT INTO customers (name, zone, is_active, latitude, longitude) VALUES (?, ?, 1, ?, ?)')
        ->execute([$prefix . $name, 'North Zone', $lat, $lng]);
    $id = (int)$db->lastInsertId();
    $customerIds[] = $id;
    return $id;
};
$insertDriver = static function (string $name) use ($db, &$driverIds, $prefix): int {
    $db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute([$prefix . $name]);
    $id = (int)$db->lastInsertId();
    $driverIds[] = $id;
    return $id;
};
$insertStop = static function (
    int $customerId,
    string $date,
    int $driverId,
    int $routeOrder,
    int $productId,
    int $qty,
    float $price,
    string $status = 'pending',
    ?string $notes = null
) use ($db): array {
    $db->prepare('INSERT INTO daily_orders (customer_id, order_date, driver_id, status, total_amount) VALUES (?, ?, ?, ?, ?)')
        ->execute([$customerId, $date, $driverId, 'pending', round($qty * $price, 2)]);
    $orderId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?)')
        ->execute([$orderId, $productId, $qty, $price, round($qty * $price, 2)]);
    $db->prepare(
        'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status, notes)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$orderId, $driverId, $date, $routeOrder, $status, $notes]);
    return ['order_id' => $orderId, 'assignment_id' => (int)$db->lastInsertId()];
};
$panQty = static function (int $customerId, string $date) use ($db, $panId): int {
    $stmt = $db->prepare(
        'SELECT COALESCE(SUM(doi.quantity), 0)
         FROM daily_order_items doi
         JOIN daily_orders do ON do.id = doi.daily_order_id
         WHERE do.customer_id = ? AND do.order_date = ? AND doi.product_id = ?'
    );
    $stmt->execute([$customerId, $date, $panId]);
    return (int)$stmt->fetchColumn();
};
$assignmentCount = static function (int $customerId, string $date) use ($db): int {
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM daily_order_assignments doa
         JOIN daily_orders do ON do.id = doa.daily_order_id
         WHERE do.customer_id = ? AND doa.delivery_date = ?'
    );
    $stmt->execute([$customerId, $date]);
    return (int)$stmt->fetchColumn();
};
$photo = static function (int $driverId, int $customerId, string $date, string $type, string $at) use ($db): void {
    $db->prepare(
        'INSERT INTO driver_photos
            (driver_id, customer_id, delivery_date, filename, original_filename, file_path, file_size, mime_type, photo_type, created_at)
         VALUES (?, ?, ?, ?, ?, ?, 10, ?, ?, ?)'
    )->execute([
        $driverId,
        $customerId,
        $date,
        'routeload_' . $customerId . '_' . $type . '_' . str_replace([' ', ':', '-'], '', $at) . '.jpg',
        'routeload.jpg',
        'test/routeload.jpg',
        'image/jpeg',
        $type,
        $at,
    ]);
};

// Route-load history only counts the last lookback_days (90 by default), so keep
// the history fixture inside that window instead of on fixed calendar dates.
$histDay = static function (int $daysAgo): string {
    return (new DateTimeImmutable('today'))->modify('-' . $daysAgo . ' days')->format('Y-m-d');
};
$hd1 = $histDay(30);
$hd2 = $histDay(29);
$hd3 = $histDay(28);
$hd4 = $histDay(27);
$driver = $insertDriver('Marcos');
$histA = $insertCustomer('Hist A', 37.78, -122.41);
$histB = $insertCustomer('Hist B', 37.76, -122.42);
$serviceDays = [
    $hd1 => 1,
    $hd2 => 20,
    $hd3 => 30,
];
$dayIndex = 0;
foreach ($serviceDays as $date => $serviceMinutes) {
    $dayIndex++;
    $photo($driver, $histA, $date, 'Before', $date . ' 09:00:00');
    $photo($driver, $histA, $date, 'After', $date . ' 09:' . str_pad((string)$serviceMinutes, 2, '0', STR_PAD_LEFT) . ':00');
    $gap = [8, 10, 12][$dayIndex - 1];
    $arriveMin = $serviceMinutes + $gap;
    $photo($driver, $histB, $date, 'Before', $date . ' 09:' . str_pad((string)$arriveMin, 2, '0', STR_PAD_LEFT) . ':00');
    $photo($driver, $histB, $date, 'After', $date . ' 10:00:00');
}
$built = bakery_route_load_rebuild($db);
$assert($built['service'] >= 2 && $built['drive'] >= 1, 'rebuild writes service and drive stats from photo times');
$serviceStats = bakery_route_load_service_stat_map($db);
$assert((int)($serviceStats[$histA]['samples'] ?? 0) === 2, 'the 1 minute bulk close is not a service sample');
$assert((int)round((float)($serviceStats[$histA]['median'] ?? 0)) === 25, 'service median uses the remaining visits');
$driveStats = bakery_route_load_drive_stat_map($db);
$driveKey = $histA . ':' . $histB;
$assert((int)($driveStats[$driveKey]['samples'] ?? 0) === 3, 'three drive gaps clear the sample minimum');
$assert((int)round((float)($driveStats[$driveKey]['median'] ?? 0)) === 10, 'drive median is the middle gap');
$again = bakery_route_load_rebuild($db);
$assert($again === $built, 'rebuild is idempotent');

$fourth = $insertStop($histA, $hd4, $driver, 1, $panId, 4, 2.25, 'delivered');
$photo($driver, $histA, $hd4, 'Before', $hd4 . ' 09:00:00');
$photo($driver, $histA, $hd4, 'After', $hd4 . ' 09:40:00');
$photo($driver, $histB, $hd4, 'Before', $hd4 . ' 10:20:00');
$photo($driver, $histB, $hd4, 'After', $hd4 . ' 10:40:00');
$fourthB = $insertStop($histB, $hd4, $driver, 2, $panId, 4, 2.25, 'delivered');
bakery_route_load_refresh_order($db, $fourth['order_id']);
bakery_route_load_refresh_order($db, $fourthB['order_id']);
$serviceStats = bakery_route_load_service_stat_map($db);
$driveStats = bakery_route_load_drive_stat_map($db);
$assert((int)($serviceStats[$histA]['samples'] ?? 0) === 3, 'close refresh keeps the older service samples');
$assert((int)round((float)($serviceStats[$histA]['median'] ?? 0)) === 30, 'close refresh median includes the new visit with the old ones');
$assert((int)($driveStats[$driveKey]['samples'] ?? 0) === 4, 'close refresh keeps the older drive samples');
$assert((int)round((float)($driveStats[$driveKey]['median'] ?? 0)) === 11, 'close refresh median is the full pair history, not the latest gap');

bakery_route_load_save_override($db, $histA, 9);
$stored = bakery_route_load_stored_service($serviceStats[$histA], 9, 20, 1);
$assert($stored['minutes'] === 9 && $stored['source'] === 'override' && $stored['samples'] === 3, 'stored projection prefers the override over history');

$marcosStops = [];
for ($n = 1; $n <= 24; $n++) {
    $store = $insertCustomer('Stop ' . $n, 37.70 + ($n * 0.001), -122.40);
    $marcosStops[] = $insertStop($store, '2026-10-23', $driver, $n, $panId, 2, 2.25);
}
$warning = bakery_route_load_warning_html($db, '2026-10-23', ['role_slug' => 'manager', 'id' => 1]);
$assert(strpos($warning, 'Marcos') !== false && strpos($warning, '24') !== false, 'the manager warning names the 24-stop route');
$assert(bakery_route_load_warning_html($db, '2026-10-23', ['role_slug' => 'driver', 'id' => 2]) === '', 'a driver does not see the overload warning');
$assert(bakery_route_load_warning_html($db, '2026-10-23', ['role_slug' => 'administrator', 'id' => 3]) !== '', 'an administrator sees the overload warning');
bakery_route_load_save_settings($db, ['max_stops' => 30, 'finish_after' => '23:59:00']);
$cleared = bakery_route_load_report($db, '2026-10-23', $driver);
$assert(($cleared['warnings'] ?? []) === [], 'raising both limits clears the flag and does not edit the route');
$assert($assignmentCount($marcosStops[0]['order_id'] > 0 ? (int)$db->query('SELECT customer_id FROM daily_orders WHERE id = ' . (int)$marcosStops[0]['order_id'])->fetchColumn() : 0, '2026-10-23') === 1, 'the warning leaves the first stop in place');
bakery_route_load_save_settings($db, $savedSettings);

// The checks below lock the previous rule. The new rule is tested after them.
$setCarryRule(false);
$assert(bakery_pan_carry_only_real_misses($db) === false, 'the previous carry rule can be turned back on');

// Each source day below is a recorded route: the driver closed at least one stop.
foreach (['2026-10-20', '2026-10-22', '2026-10-23', '2026-10-25'] as $anchorDate) {
    $insertStop($insertCustomer('Anchor ' . $anchorDate), $anchorDate, $driver, 90, $panId, 2, 2.25, 'delivered');
}

$openThu = $insertCustomer('Open Thu');
$insertStop($openThu, '2026-10-22', $driver, 3, $panId, 4, 2.25, 'pending');
$counts = bakery_pan_carry_forward_day($db, '2026-10-22');
$assert($counts['carried'] >= 1, 'an open Thursday pan stop carries forward');
$assert(bakery_pan_carry_next_service_date($db, '2026-10-22') === '2026-10-23', 'Thursday rolls to Friday');
$assert($panQty($openThu, '2026-10-23') === 4, 'the missed quantity is on Friday');
$assert($assignmentCount($openThu, '2026-10-23') === 1, 'Friday has one stop');
$pos = $db->prepare(
    'SELECT doa.route_order, doa.driver_id FROM daily_order_assignments doa
     JOIN daily_orders do ON do.id = doa.daily_order_id
     WHERE do.customer_id = ? AND doa.delivery_date = ?'
);
$pos->execute([$openThu, '2026-10-23']);
$placed = $pos->fetch(PDO::FETCH_ASSOC);
$assert((int)($placed['driver_id'] ?? 0) === $driver && (int)($placed['route_order'] ?? 0) === 3, 'the carry keeps the same driver and stop position');
$label = bakery_pan_carry_labels_for_date($db, '2026-10-23')[$openThu] ?? null;
$assert(is_array($label) && (string)$label['label'] !== '', 'the carried stop has a label');
$second = bakery_pan_carry_forward_day($db, '2026-10-22');
$assert($second['carried'] === 0 && $assignmentCount($openThu, '2026-10-23') === 1, 'running the carry again does not add a second stop');

$dedupeStore = $insertCustomer('Already Fri');
$insertStop($dedupeStore, '2026-10-22', $driver, 4, $panId, 4, 2.25, 'in_transit');
$insertStop($dedupeStore, '2026-10-23', $driver, 50, $panId, 6, 2.25, 'pending');
bakery_pan_carry_forward_day($db, '2026-10-22');
$assert($panQty($dedupeStore, '2026-10-23') === 6, 'an existing Friday delivery is not doubled');
$assert($assignmentCount($dedupeStore, '2026-10-23') === 1, 'an existing Friday delivery does not gain a stop');
$dedupeRow = bakery_pan_carry_find($db, '2026-10-22', $dedupeStore);
$assert((string)($dedupeRow['outcome'] ?? '') === 'deduped', 'the existing delivery is logged as a dedupe');

$friOnly = $insertCustomer('Open Fri');
$insertStop($friOnly, '2026-10-23', $driver, 30, $panId, 5, 2.25, 'pending');
bakery_pan_carry_forward_day($db, '2026-10-23');
$assert(bakery_pan_carry_next_service_date($db, '2026-10-23') === '2026-10-24', 'Friday rolls to Saturday');
$assert($assignmentCount($friOnly, '2026-10-24') === 1 && $panQty($friOnly, '2026-10-24') === 5, 'a Friday miss is on Saturday');
$assert(bakery_pan_carry_find($db, '2026-10-23', $openThu) === null, 'a carried stop left open is not carried a second time');
$assert($assignmentCount($openThu, '2026-10-24') === 0, 'a carried stop left open gets no Saturday stop');

// A driver who recorded nothing that day: open stops mean no close-out, not a missed store.
$quietDriver = $insertDriver('Quiet');
$quietStore = $insertCustomer('Quiet Route');
$insertStop($quietStore, '2026-10-22', $quietDriver, 1, $panId, 4, 2.25, 'pending');
$quietStore2 = $insertCustomer('Quiet Route 2');
$insertStop($quietStore2, '2026-10-22', $quietDriver, 2, $panId, 4, 2.25, 'in_transit');
bakery_pan_carry_forward_day($db, '2026-10-22');
foreach ([$quietStore, $quietStore2] as $quietId) {
    $assert(bakery_pan_carry_find($db, '2026-10-22', $quietId) === null, 'a stop on a route with nothing recorded is not carried');
    $assert($assignmentCount($quietId, '2026-10-23') === 0, 'a route with nothing recorded adds no Friday stop');
}
$confirmedStore = $insertCustomer('Quiet Confirmed');
$confirmedStop = $insertStop($confirmedStore, '2026-10-22', $quietDriver, 3, $panId, 2, 2.25, 'pending');
$db->prepare('UPDATE daily_orders SET delivery_confirmed_at = ? WHERE id = ?')->execute(['2026-10-22 10:00:00', $confirmedStop['order_id']]);
bakery_pan_carry_forward_day($db, '2026-10-22');
$assert((string)(bakery_pan_carry_find($db, '2026-10-22', $quietStore)['outcome'] ?? '') === 'carried', 'one confirmed delivery makes the route recorded, so its open stop carries');

// The overnight window never adds a stop to a day that has passed.
$lateStore = $insertCustomer('Late Close');
$insertStop($lateStore, '2026-10-20', $driver, 7, $panId, 4, 2.25, 'pending');
bakery_pan_carry_forward_day($db, '2026-10-20', '2026-10-27');
$assert(bakery_pan_carry_find($db, '2026-10-20', $lateStore) === null && $assignmentCount($lateStore, '2026-10-21') === 0, 'a carry whose target date has passed is not placed');
bakery_pan_carry_forward_day($db, '2026-10-20', '2026-10-21');
$assert($assignmentCount($lateStore, '2026-10-21') === 1, 'the same carry is placed while its target date is today');

$sunday = $insertCustomer('Open Sun');
$insertStop($sunday, '2026-10-25', $driver, 2, $panId, 7, 2.25, 'rescheduled');
$assert(bakery_pan_carry_next_service_date($db, '2026-10-25') === '2026-10-26', 'Sunday rolls to Monday');
bakery_pan_carry_forward_day($db, '2026-10-25');
$assert($assignmentCount($sunday, '2026-10-26') === 1 && $panQty($sunday, '2026-10-26') === 7, 'a Sunday miss is on Monday');

$restoreStore = $insertCustomer('Zero Fri');
$db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, 5, 8)')
    ->execute([$restoreStore, $panId]);
$insertStop($restoreStore, '2026-10-22', $driver, 5, $panId, 3, 2.25, 'pending');
$zero = $insertStop($restoreStore, '2026-10-23', $driver, 60, $panId, 0, 2.25, 'pending');
$db->prepare('UPDATE daily_orders SET standing_fill_blocked = 1 WHERE id = ?')->execute([$zero['order_id']]);
$db->prepare('DELETE FROM daily_order_assignments WHERE id = ?')->execute([$zero['assignment_id']]);
bakery_pan_carry_forward_day($db, '2026-10-22');
$assert($panQty($restoreStore, '2026-10-23') === 8, 'a zeroed Friday order is restored from standing, not copied on top');
$restoreRow = bakery_pan_carry_find($db, '2026-10-22', $restoreStore);
$assert((string)($restoreRow['outcome'] ?? '') === 'restored' && (int)($restoreRow['restored_standing'] ?? 0) === 1, 'the standing restore is logged');
$restoreAudits = $db->prepare("SELECT action FROM field_audit WHERE entity_type = 'route_carry' AND entity_id = ? ORDER BY id");
$restoreAudits->execute([(int)($restoreRow['id'] ?? 0)]);
$restoreActions = $restoreAudits->fetchAll(PDO::FETCH_COLUMN);
$assert(in_array('carry', $restoreActions, true) && in_array('restore', $restoreActions, true), 'carry and restore each write an audit row');

$removeId = (int)($label['id'] ?? 0);
$assert(bakery_pan_carry_remove($db, $removeId, null) === true, 'one tap removes the carried stop');
$assert($assignmentCount($openThu, '2026-10-23') === 0, 'the removed stop is off Friday');
$removed = bakery_pan_carry_find($db, '2026-10-22', $openThu);
$assert((string)($removed['status'] ?? '') === 'removed', 'the removal stays on the carry row');
bakery_pan_carry_forward_day($db, '2026-10-22');
$assert($assignmentCount($openThu, '2026-10-23') === 0, 'a later carry does not put a removed stop back');
$removeAudit = $db->prepare("SELECT COUNT(*) FROM field_audit WHERE entity_type = 'route_carry' AND entity_id = ? AND action = 'remove'");
$removeAudit->execute([$removeId]);
$assert((int)$removeAudit->fetchColumn() === 1, 'removal writes an audit row');
$keptOff = $db->prepare('SELECT COUNT(*) FROM dated_route_removals WHERE customer_id = ? AND delivery_date = ?');
$keptOff->execute([$openThu, '2026-10-23']);
$assert((int)$keptOff->fetchColumn() === 1, 'removal records the existing one-day route removal');

$delivered = $insertCustomer('Delivered');
$insertStop($delivered, '2026-10-22', $driver, 11, $panId, 4, 2.25, 'delivered');
$cancelled = $insertCustomer('Cancelled');
$insertStop($cancelled, '2026-10-22', $driver, 12, $panId, 4, 2.25, 'cancelled');
$failed = $insertCustomer('Failed');
$insertStop($failed, '2026-10-22', $driver, 13, $panId, 4, 2.25, 'failed');
$skipped = $insertCustomer('Skipped');
$insertStop($skipped, '2026-10-22', $driver, 14, $panId, 4, 2.25, 'pending', "Skipped: no entregar\n");
$skipRow = $insertCustomer('Skip Row');
$insertStop($skipRow, '2026-10-22', $driver, 15, $panId, 4, 2.25, 'pending');
$db->prepare('INSERT INTO customer_delivery_skips (customer_id, skip_date) VALUES (?, ?)')->execute([$skipRow, '2026-10-22']);
$removedDay = $insertCustomer('Removed Day');
$insertStop($removedDay, '2026-10-22', $driver, 16, $panId, 4, 2.25, 'pending');
bakery_dated_route_removal_record($db, '2026-10-22', $removedDay, $driver);
$loafOnly = $insertCustomer('Loaf Only');
$insertStop($loafOnly, '2026-10-22', $driver, 17, $loafId, 4, 6.50, 'pending');
$zeroSpecial = $insertCustomer('Zero Special');
$zeroStop = $insertStop($zeroSpecial, '2026-10-22', $driver, 18, $panId, 4, 0.00, 'pending');
$db->prepare('INSERT INTO special_orders (customer_id, delivery_date, daily_order_id, note, status) VALUES (?, ?, ?, ?, ?)')
    ->execute([$zeroSpecial, '2026-10-22', $zeroStop['order_id'], 'side door', 'open']);
$specialId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO special_order_lines (special_order_id, line_kind, description, quantity, unit_price, line_total, sort_order)
     VALUES (?, ?, ?, ?, ?, ?, 1)'
)->execute([$specialId, 'text', 'Tray', 2, 0, 0]);
$pricedSpecial = $insertCustomer('Priced Special');
$pricedStop = $insertStop($pricedSpecial, '2026-10-22', $driver, 19, $panId, 4, 2.25, 'pending');
$db->prepare('INSERT INTO special_orders (customer_id, delivery_date, daily_order_id, note, status) VALUES (?, ?, ?, ?, ?)')
    ->execute([$pricedSpecial, '2026-10-22', $pricedStop['order_id'], 'with pan', 'open']);
$pricedSpecialId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO special_order_lines (special_order_id, line_kind, description, quantity, unit_price, line_total, sort_order)
     VALUES (?, ?, ?, ?, ?, ?, 1)'
)->execute([$pricedSpecialId, 'text', 'Cake', 1, 20, 20]);

bakery_pan_carry_forward_day($db, '2026-10-22');
foreach ([
    $delivered => 'delivered',
    $cancelled => 'cancelled',
    $failed => 'failed',
    $skipped => 'skipped note',
    $skipRow => 'customer skip',
    $removedDay => 'dated removal',
    $loafOnly => 'sour flour only',
    $zeroSpecial => 'zero-price special',
] as $customerId => $reason) {
    $assert(bakery_pan_carry_find($db, '2026-10-22', $customerId) === null, $reason . ' is not carried');
    $assert($assignmentCount($customerId, '2026-10-23') === 0, $reason . ' has no Friday stop');
}
$assert((string)(bakery_pan_carry_find($db, '2026-10-22', $pricedSpecial)['outcome'] ?? '') === 'carried', 'priced pan dulce with a special order still carries');

$todayOpen = $insertCustomer('Still Today');
$insertStop($todayOpen, '2026-10-24', $driver, 40, $panId, 4, 2.25, 'pending');
bakery_pan_carry_forward_recent($db, '2026-10-24');
$assert(bakery_pan_carry_find($db, '2026-10-24', $todayOpen) === null, 'the overnight window does not carry an open route dated today');

$board = bakery_pan_carry_board_html($db, '2026-10-26', ['role_slug' => 'manager', 'id' => 1]);
$assert(strpos($board, 'Pendiente de ayer') !== false || strpos($board, 'Left from yesterday') !== false, 'the board shows the carry label');
$assert(strpos($board, 'remove_pan_carry') !== false, 'a manager gets one remove control');
$assert(bakery_pan_carry_board_html($db, '2026-10-26', ['role_slug' => 'driver', 'id' => 2]) === '', 'a driver does not get the manager carry board');

echo "\n=== Real misses only ===\n";
$setCarryRule(true);
$assert(bakery_pan_carry_only_real_misses($db) === true, 'the new carry rule is on for the second pass');
$realDay = '2026-11-05';
$realNext = '2026-11-06';
$assert(bakery_pan_carry_next_service_date($db, $realDay) === $realNext, 'Thursday 5 Nov rolls to Friday 6 Nov');
$insertStop($insertCustomer('Real Anchor'), $realDay, $driver, 1, $panId, 2, 2.25, 'delivered');
$openReal = $insertCustomer('Real Open');
$insertStop($openReal, $realDay, $driver, 2, $panId, 5, 2.25, 'pending');
$quietReal = $insertCustomer('Real Quiet');
$insertStop($quietReal, $realDay, $quietDriver, 1, $panId, 9, 2.25, 'pending');
$failedReal = $insertCustomer('Real Failed');
$insertStop($failedReal, $realDay, $driver, 3, $panId, 4, 2.25, 'failed');
$askedReal = $insertCustomer('Real Asked');
$askedStop = $insertStop($askedReal, $realDay, $driver, 4, $panId, 6, 2.25, 'pending');
$carryRows = static function (int $customerId, string $date) use ($db): int {
    $stmt = $db->prepare('SELECT COUNT(*) FROM route_carry_forwards WHERE customer_id = ? AND source_date = ?');
    $stmt->execute([$customerId, $date]);
    return (int)$stmt->fetchColumn();
};
$assert(bakery_pan_carry_manager_request($db, (int)$askedStop['assignment_id'], 1) === true, 'a manager can ask to carry one open stop');
$assert(bakery_pan_carry_manager_request($db, (int)$askedStop['assignment_id'], 1) === true, 'asking again does not add a second request');
$realCounts = bakery_pan_carry_forward_day($db, $realDay);
$assert($assignmentCount($openReal, $realNext) === 0, 'an open stop is not copied when nobody marked it not delivered');
$assert($assignmentCount($quietReal, $realNext) === 0, 'an unrecorded stop on a route with nothing closed is not copied');
$assert($panQty($failedReal, $realNext) === 4 && $assignmentCount($failedReal, $realNext) === 1, 'a not-delivered stop is copied once');
$assert($panQty($askedReal, $realNext) === 6 && $assignmentCount($askedReal, $realNext) === 1, 'a stop a manager asked to carry is copied once');
$assert($carryRows($failedReal, $realDay) === 1 && $carryRows($askedReal, $realDay) === 1, 'each real miss has one carry row');
$reportIds = [];
$reportPieces = 0;
foreach (bakery_pan_carry_unrecorded_report($db, $realDay) as $reportRow) {
    $reportIds[] = (int)$reportRow['customer_id'];
    if ((int)$reportRow['customer_id'] === $openReal) {
        $reportPieces = (int)$reportRow['pieces'];
    }
}
$assert(in_array($openReal, $reportIds, true) && in_array($quietReal, $reportIds, true), 'unrecorded stops are reported');
$assert(!in_array($failedReal, $reportIds, true) && !in_array($askedReal, $reportIds, true), 'copied stops are not listed as unrecorded');
$assert($reportPieces === 5, 'the report names the pieces that were not copied');
$assert((int)$realCounts['reported'] >= 2, 'the carry run counts the unrecorded stops');
$againReal = bakery_pan_carry_forward_day($db, $realDay);
$assert($againReal['carried'] === 0 && $assignmentCount($failedReal, $realNext) === 1 && $carryRows($failedReal, $realDay) === 1, 'running the carry again does not add a second copy');
$assert($assignmentCount($askedReal, $realNext) === 1 && $carryRows($askedReal, $realDay) === 1, 'running the carry again does not copy the manager request twice');
$thirdReal = bakery_pan_carry_forward_day($db, $realDay);
$assert($thirdReal['carried'] === 0 && $assignmentCount($failedReal, $realNext) === 1 && $assignmentCount($askedReal, $realNext) === 1, 'a third carry run still does not add a copy');
$assert($assignmentCount($openReal, $realNext) === 0, 'the unrecorded stop stays off the next day');

echo "\n=== Copy keeps the source price ===\n";
// The source line is priced on purpose away from the catalog. The copy must
// keep the source order's price, never today's catalog price.
$catalogPrice = (float)$db->query('SELECT COALESCE(price, 0) FROM products WHERE id = ' . (int)$panId)->fetchColumn();
$sourcePrice = round($catalogPrice + 1.37, 2);
$pricedFailed = $insertCustomer('Real Priced Failed');
$pricedSource = $insertStop($pricedFailed, $realDay, $driver, 9, $panId, 3, $sourcePrice, 'failed');
bakery_pan_carry_forward_day($db, $realDay);
$copyLine = $db->prepare(
    'SELECT doi.unit_price, doi.line_total, do.total_amount
     FROM daily_order_items doi
     JOIN daily_orders do ON do.id = doi.daily_order_id
     WHERE do.customer_id = ? AND do.order_date = ? AND doi.product_id = ?'
);
$copyLine->execute([$pricedFailed, $realNext, $panId]);
$copied = $copyLine->fetch(PDO::FETCH_ASSOC) ?: [];
$sourceLine = $db->prepare('SELECT unit_price, line_total FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?');
$sourceLine->execute([(int)$pricedSource['order_id'], $panId]);
$sourceRow = $sourceLine->fetch(PDO::FETCH_ASSOC) ?: [];
$assert(abs($sourcePrice - $catalogPrice) > 0.009, 'the source price differs from the catalog price');
$assert($copied !== [] && abs((float)$copied['unit_price'] - (float)$sourceRow['unit_price']) < 0.005, 'the copied line keeps the source unit price, $' . number_format($sourcePrice, 2));
$assert(abs((float)($copied['line_total'] ?? 0) - round(3 * $sourcePrice, 2)) < 0.005, 'the copied line total is 3 x the source price, $' . number_format(round(3 * $sourcePrice, 2), 2));
$assert(abs((float)($copied['line_total'] ?? 0) - (float)$sourceRow['line_total']) < 0.005, 'the copied line total equals the source line total');
$assert(abs((float)($copied['total_amount'] ?? 0) - round(3 * $sourcePrice, 2)) < 0.005, 'the next-day order total is the copied dollars, not a catalog reprice');

echo "\n=== Exception Desk cases ===\n";
$recoveryReady = table_exists($db, 'delivery_recovery_cases');
$assert($recoveryReady, 'the Exception Desk case table is installed');
$openCase = static function (array $stop, int $driverId, string $date, string $reason, string $state, string $billing = 'review_needed') use ($db): void {
    $db->prepare(
        'INSERT INTO delivery_recovery_cases
            (failed_assignment_id, active_assignment_id, daily_order_id, delivery_date, original_driver_id,
             failure_reason, manager_note, workflow_state, billing_handoff)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        (int)$stop['assignment_id'],
        (int)$stop['assignment_id'],
        (int)$stop['order_id'],
        $date,
        $driverId,
        $reason,
        'route load carry test',
        $state,
        $billing,
    ]);
};
if ($recoveryReady) {
    $caseDay = '2026-11-12';
    $caseNext = '2026-11-13';
    $assert(bakery_pan_carry_next_service_date($db, $caseDay) === $caseNext, 'Thursday 12 Nov rolls to Friday 13 Nov');
    $askedOff = $insertCustomer('Case Customer Asked');
    $askedOffStop = $insertStop($askedOff, $caseDay, $driver, 1, $panId, 4, 2.25, 'failed');
    $openCase($askedOffStop, $driver, $caseDay, 'customer_request', 'open');
    $resolved = $insertCustomer('Case Resolved');
    $resolvedStop = $insertStop($resolved, $caseDay, $driver, 2, $panId, 5, 2.25, 'failed');
    $openCase($resolvedStop, $driver, $caseDay, 'recipient_unavailable', 'resolved');
    $closedCase = $insertCustomer('Case Closed');
    $closedStop = $insertStop($closedCase, $caseDay, $driver, 3, $panId, 2, 2.25, 'failed');
    $openCase($closedStop, $driver, $caseDay, 'access_issue', 'closed');
    $credited = $insertCustomer('Case Credited');
    $creditedStop = $insertStop($credited, $caseDay, $driver, 4, $panId, 3, 2.25, 'failed');
    $openCase($creditedStop, $driver, $caseDay, 'access_issue', 'acknowledged', 'credit_issued');
    $stillOpen = $insertCustomer('Case Still Open');
    $stillOpenStop = $insertStop($stillOpen, $caseDay, $driver, 5, $panId, 6, 2.25, 'failed');
    $openCase($stillOpenStop, $driver, $caseDay, 'recipient_unavailable', 'open');

    $assert(bakery_pan_carry_recovery_hold($db, (int)$askedOffStop['assignment_id']) === 'customer_request', 'a customer_request case holds the stop back');
    $assert(bakery_pan_carry_recovery_hold($db, (int)$resolvedStop['assignment_id']) === 'case_resolved', 'a resolved case holds the stop back');
    $assert(bakery_pan_carry_recovery_hold($db, (int)$stillOpenStop['assignment_id']) === '', 'an open case does not hold the stop back');

    $caseCounts = bakery_pan_carry_forward_day($db, $caseDay);
    $assert($assignmentCount($askedOff, $caseNext) === 0 && bakery_pan_carry_find($db, $caseDay, $askedOff) === null, 'a not-delivered stop the customer asked us to skip is not copied');
    $assert($assignmentCount($resolved, $caseNext) === 0 && bakery_pan_carry_find($db, $caseDay, $resolved) === null, 'a not-delivered stop whose case was resolved is not copied');
    $assert($assignmentCount($closedCase, $caseNext) === 0, 'a not-delivered stop whose case was closed is not copied');
    $assert($assignmentCount($credited, $caseNext) === 0, 'a not-delivered stop that got a credit is not copied');
    $assert($assignmentCount($stillOpen, $caseNext) === 1 && $panQty($stillOpen, $caseNext) === 6, 'a plain not-delivered stop with an open case is still copied once');
    $caseReport = [];
    foreach (bakery_pan_carry_unrecorded_report($db, $caseDay) as $reportRow) {
        $caseReport[(int)$reportRow['customer_id']] = (string)$reportRow['reason'];
    }
    $assert(($caseReport[$askedOff] ?? '') === 'customer_request', 'the customer_request stop is listed on the report with its reason');
    $assert(($caseReport[$resolved] ?? '') === 'case_resolved' && ($caseReport[$closedCase] ?? '') === 'case_resolved' && ($caseReport[$credited] ?? '') === 'case_resolved', 'resolved, closed and credited stops are listed as case_resolved');
    $assert(!isset($caseReport[$stillOpen]), 'the copied stop is not on the report');
    $assert((int)$caseCounts['reported'] === 4, 'the carry run counts the four held stops as reported');
    $caseAgain = bakery_pan_carry_forward_day($db, $caseDay);
    $assert($caseAgain['carried'] === 0 && $assignmentCount($askedOff, $caseNext) === 0 && $assignmentCount($stillOpen, $caseNext) === 1, 'a second run does not copy a held stop or double the open one');
}

echo "\n=== A past manager request expires ===\n";
$staleDay = '2026-11-19';
$staleNext = '2026-11-20';
$staleAsked = $insertCustomer('Stale Asked');
$staleStop = $insertStop($staleAsked, $staleDay, $driver, 1, $panId, 4, 2.25, 'pending');
$assert(bakery_pan_carry_manager_request($db, (int)$staleStop['assignment_id'], 1) === true, 'a manager asks to carry a stop');
$assert((string)(bakery_pan_carry_find($db, $staleDay, $staleAsked)['outcome'] ?? '') === 'requested', 'the request waits as requested');
bakery_pan_carry_forward_recent($db, '2026-11-25');
$staleRow = bakery_pan_carry_find($db, $staleDay, $staleAsked);
$assert((string)($staleRow['outcome'] ?? '') === 'expired', 'a request whose target day has passed is marked expired');
$assert($assignmentCount($staleAsked, $staleNext) === 0, 'an expired request is not placed on the past day');
$assert(bakery_pan_carry_manager_request($db, (int)$staleStop['assignment_id'], 1) === false, 'an expired request is not reopened');
bakery_pan_carry_forward_day($db, $staleDay);
$assert($assignmentCount($staleAsked, $staleNext) === 0, 'a later carry run ignores the expired request');
$freshDay = '2026-11-26';
$freshAsked = $insertCustomer('Fresh Asked');
// Slot 31, not 1: which days count as sell days depends on what the earlier
// suites left in the database (they write relative to today), so an earlier
// carry can already hold a low slot on this date. Nothing here checks slots.
$freshStop = $insertStop($freshAsked, $freshDay, $driver, 31, $panId, 4, 2.25, 'pending');
bakery_pan_carry_manager_request($db, (int)$freshStop['assignment_id'], 1);
bakery_pan_carry_expire_requests($db, '2026-11-25');
$assert((string)(bakery_pan_carry_find($db, $freshDay, $freshAsked)['outcome'] ?? '') === 'requested', 'a request whose target day is still ahead stays requested');

echo "\n=== Stop limit and last app use ===\n";
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('en', false);
$assert(bakery_route_stop_limit_line('Marcos', 26, 15) === 'Marcos: 26 stops, limit 15', 'Marcos over 15 uses the limit sentence');
$assert(bakery_route_stop_limit_line('Sergio', 22, 15) === 'Sergio: 22 stops, limit 15', 'Sergio over 15 uses the limit sentence');
$assert(bakery_route_stop_limit_line('Marcos', 15, 15) === null, 'exactly 15 stops is not a warning');
$assert(bakery_route_stop_limit_line('Marcos', 14, 15) === null, 'under the limit is not a warning');

$now = strtotime('2026-12-11 15:00:00');
$exact = bakery_driver_app_use_summary(['2026-12-09 15:00:00'], $now);
$assert($exact['stale'] === false, 'exactly 2 days is not more than 2 days');
$older = bakery_driver_app_use_summary(['2026-12-09 14:59:59'], $now);
$assert($older['stale'] === true && $older['label'] === 'December 9, 2026', 'more than 2 days is a warning date');
$never = bakery_driver_app_use_summary([], $now);
$assert($never['stale'] === true && $never['label'] === '', 'no visit is stale');
$assert(bakery_driver_last_used_text(['label' => 'August 30, 2026', 'stale' => true]) === 'Last used the app: August 30, 2026. More than 2 days ago', 'stale last-used sentence');
$assert(bakery_driver_last_used_text(['label' => '', 'stale' => true]) === 'Last used the app: never', 'missing last-used sentence');

$roleId = (int)$db->query("SELECT id FROM roles WHERE slug = 'driver' LIMIT 1")->fetchColumn();
$db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute(['Activity Driver']);
$activityDriverId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO users (email, password_hash, login_code, display_name, role_id, driver_id, is_active, last_login_at)
     VALUES (?, ?, NULL, ?, ?, ?, 1, ?)'
)->execute([
    'activity-driver-' . $activityDriverId . '@example.test',
    'not-a-secret',
    'Activity Driver',
    $roleId,
    $activityDriverId,
    '2026-08-30 08:00:00',
]);
$activityUserId = (int)$db->lastInsertId();
$august = bakery_driver_last_app_use($db, $now);
$assert(($august[$activityDriverId]['label'] ?? '') === 'August 30, 2026', 'last login is the app date');
$assert(($august[$activityDriverId]['stale'] ?? false) === true, 'August 30 is more than 2 days before December 11');
$db->prepare(
    "INSERT INTO login_audit (auth_type, user_id, principal, outcome, login_at, last_seen_at)
     VALUES ('staff', ?, 'Activity Driver', 'success', ?, ?)"
)->execute([$activityUserId, '2026-12-11 14:00:00', '2026-12-11 14:30:00']);
$today = bakery_driver_last_app_use($db, $now);
$assert(($today[$activityDriverId]['stale'] ?? true) === false, 'a visit today is not stale');
$assert(($today[$activityDriverId]['label'] ?? '') === 'December 11, 2026', 'last seen wins over the old login');

$labels = bakery_customer_overview_day_labels();
$assert(($labels[7] ?? '') === 'Sun' && !isset($labels[0]), 'Customer Overview keys Sunday as 7');
$sunday = bakery_customer_overview_store_day([], 0, ['driver_id' => 1, 'driver_name' => 'Legacy']);
$assert($sunday['added'] === true && isset($sunday['days'][7]) && !isset($sunday['days'][0]), 'stored Sunday 0 shows on Sunday');
$sunday = bakery_customer_overview_store_day($sunday['days'], 7, ['driver_id' => 4, 'driver_name' => 'Canonical']);
$assert($sunday['added'] === false && (int)$sunday['days'][7]['driver_id'] === 4, 'stored Sunday 7 replaces the legacy row without a second visit');

echo "\n=== Credit lines stay out of a carry ===\n";
require_once $root . '/includes/order_goods.php';
$panDough = (int)$db->query('SELECT dough_type_id FROM products WHERE id = ' . (int)$panId)->fetchColumn();
$db->prepare('INSERT INTO products (name, dough_type_id, price) VALUES (?, ?, ?)')
    ->execute([$prefix . 'Credit Pan', $panDough, 2.25]);
$creditPanId = (int)$db->lastInsertId();
$creditDay = '2026-11-26';
$creditNext = bakery_pan_carry_next_service_date($db, $creditDay);
$creditStore = $insertCustomer('Credit Carry');
// Slot 38 for the same reason as the fresh request above.
$creditStop = $insertStop($creditStore, $creditDay, $driver, 38, $panId, 4, 2.25, 'failed');
$creditInsert = 'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total';
$creditValues = 'VALUES (?, ?, ?, ?, ?';
$creditParams = [(int)$creditStop['order_id'], $creditPanId, 2, 2.25, 4.50];
if (function_exists('column_exists') && column_exists($db, 'daily_order_items', 'is_store_credit')) {
    $creditInsert .= ', is_store_credit';
    $creditValues .= ', ?';
    $creditParams[] = 1;
}
$db->prepare($creditInsert . ') ' . $creditValues . ')')->execute($creditParams);
$creditCounts = bakery_pan_carry_pan_counts($db, (int)$creditStop['order_id']);
$assert((int)$creditCounts['pan_qty'] === 4, 'pan_qty counts the 4 goods pieces and leaves the credit line out');
$setCarryRule(true);
bakery_pan_carry_forward_day($db, $creditDay);
$assert($assignmentCount($creditStore, $creditNext) === 1, 'the failed pan stop with a credit line still carries');
$copiedGoods = $db->prepare(
    'SELECT doi.product_id, doi.quantity, doi.unit_price, COALESCE(doi.is_store_credit, 0) AS is_store_credit
     FROM daily_order_items doi
     JOIN daily_orders dor ON dor.id = doi.daily_order_id
     WHERE dor.customer_id = ? AND dor.order_date = ?'
);
$copiedGoods->execute([$creditStore, $creditNext]);
$copiedRows = $copiedGoods->fetchAll(PDO::FETCH_ASSOC);
$copiedProductIds = array_map(static fn(array $row): int => (int)$row['product_id'], $copiedRows);
$assert(in_array($panId, $copiedProductIds, true), 'the carry copies the goods pan line');
$assert(!in_array($creditPanId, $copiedProductIds, true), 'the carry does not copy the credit line as goods');
$copiedQty = 0;
foreach ($copiedRows as $copiedRow) {
    if ((int)$copiedRow['product_id'] === $panId) {
        $copiedQty = (int)$copiedRow['quantity'];
    }
    $assert((int)$copiedRow['is_store_credit'] === 0, 'every copied carry line is goods');
}
$assert($copiedQty === 4, 'the carried goods quantity is 4, not 4 plus the credit');
$assert($panQty($creditStore, $creditNext) === 4, 'Friday pan quantity is the goods count');

echo "\n=== Manager carry places at once ===\n";
require_once $root . '/includes/stop_closeout.php';
$_SESSION['user_role_slug'] = 'manager';
$_SESSION['user_id'] = 1;
$placeDay = (new DateTimeImmutable('today'))->modify('-2 days')->format('Y-m-d');
$placeStore = $insertCustomer('Place Now');
$placeStop = $insertStop($placeStore, $placeDay, $driver, 21, $panId, 5, 2.25, 'pending');
$placed = bakery_stop_closeout_carry($db, (int)$placeStop['assignment_id'], 1);
$placeTarget = (string)($placed['target_date'] ?? '');
$assert(in_array((string)($placed['outcome'] ?? ''), ['carried', 'restored', 'deduped'], true), 'a manager carry places at once');
$assert($placeTarget !== '' && $placeTarget > date('Y-m-d') && $assignmentCount($placeStore, $placeTarget) === 1, 'the carried stop is already on the next service day after today');
$placeRow = bakery_pan_carry_find($db, $placeDay, $placeStore);
$assert(is_array($placeRow) && (string)($placeRow['outcome'] ?? '') !== 'requested', 'the manager request is placed, not left waiting to expire');
$assert($panQty($placeStore, $placeTarget) === 5, 'the immediate carry copies the 5 planned pan pieces');

$db->prepare('DELETE FROM daily_order_items WHERE product_id = ?')->execute([$creditPanId]);
$db->prepare('DELETE FROM products WHERE id = ?')->execute([$creditPanId]);

require __DIR__ . '/stop_closeout_cases.php';
if (!empty($closeoutFail)) {
    $fail += (int)$closeoutFail;
}

echo "\n=== Give-away advice picks the two cheapest stops ===\n";
require_once $root . '/includes/driver_assignment_actions.php';
$_SESSION['user_role_slug'] = 'administrator';
$_SESSION['user_id'] = 1;
if (bakery_route_load_ready($db)) {
    $db->prepare('UPDATE route_load_settings SET max_stops = 15 WHERE id = 1')->execute();
}
$giveDate = '2099-12-08';
$giveProduct = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
$driverA = 1;
$driverB = 2;
$driverArchiveSnapshot = [];
foreach ($db->query('SELECT id, COALESCE(archived, 0) AS archived FROM drivers') as $archiveRow) {
    $driverArchiveSnapshot[(int)$archiveRow['id']] = (int)$archiveRow['archived'];
}
try {
$db->prepare('UPDATE drivers SET archived = 0 WHERE id IN (1, 2)')->execute();
$db->prepare('UPDATE drivers SET archived = 1 WHERE id NOT IN (1, 2)')->execute();
// Driver B sits at the bakery corner. Two of A's 17 stops share that corner,
// so those two add the fewest minutes when given to B.
$db->prepare('INSERT INTO customers (name, is_active, latitude, longitude) VALUES (?, 1, 37.7500, -122.4000)')->execute(['Give B Home']);
$bHome = (int)$db->lastInsertId();
$db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 6)")->execute([$bHome, $giveDate]);
$bOrder = (int)$db->lastInsertId();
$db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 4, 1.50, 6)')->execute([$bOrder, $giveProduct]);
$db->prepare("INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status) VALUES (?, ?, ?, 1, 'pending')")->execute([$bOrder, $driverB, $giveDate]);

$giveStops = [];
$cheapIds = [];
for ($i = 0; $i < 17; $i++) {
    $lat = ($i === 3 || $i === 11) ? 37.7501 : (37.8000 + ($i * 0.01));
    $lng = ($i === 3 || $i === 11) ? -122.4001 : -122.5000;
    $db->prepare('INSERT INTO customers (name, is_active, latitude, longitude) VALUES (?, 1, ?, ?)')->execute(['Give A ' . $i, $lat, $lng]);
    $cid = (int)$db->lastInsertId();
    if ($i === 3 || $i === 11) {
        $cheapIds[] = $cid;
    }
    $db->prepare("INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 6)")->execute([$cid, $giveDate]);
    $oid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 4, 1.50, 6)')->execute([$oid, $giveProduct]);
    $db->prepare("INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, delivery_status) VALUES (?, ?, ?, ?, 'pending')")->execute([$oid, $driverA, $giveDate, $i + 1]);
    $giveStops[] = [
        'id' => $oid,
        'customer_id' => $cid,
        'customer_name' => 'Give A ' . $i,
        'latitude' => $lat,
        'longitude' => $lng,
        'delivery_status' => 'pending',
    ];
}
$bStops = [[
    'id' => $bOrder,
    'customer_id' => $bHome,
    'customer_name' => 'Give B Home',
    'latitude' => 37.7500,
    'longitude' => -122.4000,
    'delivery_status' => 'pending',
]];
$advice = bakery_driver_assignment_giveaway_advice($db, $giveDate, [
    $driverA => $giveStops,
    $driverB => $bStops,
]);
$picked = $advice[$driverA] ?? [];
$assert(count($picked) === 2, 'a 17-stop route names two give-away stops');
$pickedIds = [(int)($picked[0]['customer_id'] ?? 0), (int)($picked[1]['customer_id'] ?? 0)];
sort($pickedIds);
sort($cheapIds);
$assert($pickedIds === $cheapIds, 'the two give-away stops are the two nearest driver B');
$assert((int)($picked[0]['added'] ?? 0) <= (int)($picked[1]['added'] ?? 0), 'the first suggestion adds no more minutes than the second');
$warnings = bakery_route_date_stop_limit_warnings($db, $giveDate);
$assert($warnings !== [], 'the 17-stop date reports a stop-limit warning');
} finally {
    $restoreArchive = $db->prepare('UPDATE drivers SET archived = ? WHERE id = ?');
    foreach ($driverArchiveSnapshot as $driverId => $archived) {
        $restoreArchive->execute([$archived, $driverId]);
    }
}

echo "\n=== " . ($fail === 0 ? 'OK' : 'FAILED') . " failures=$fail ===\n";
exit($fail === 0 ? 0 : 1);
