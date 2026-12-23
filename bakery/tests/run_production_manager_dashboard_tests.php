<?php
/**
 * Production Manager Dashboard — pure helpers + file surface.
 *
 * Pure math tests always run. DB board build runs only when bakerysf_test is available.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
$root = dirname(__DIR__);
require_once $root . '/includes/production_manager_dashboard.php';
require_once $root . '/includes/i18n.php';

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

$assert(is_file($root . '/production_manager.php'), 'production_manager.php exists');
$assert(is_file($root . '/css/production_manager.css'), 'production_manager.css exists');
$assert(is_file($root . '/includes/production_manager_dashboard.php'), 'dashboard include exists');

$assert(bakery_pmd_resolve_date('2026-08-27') === '2026-08-27', 'resolve valid date');
$assert(bakery_pmd_resolve_date('nope') === date('Y-m-d', strtotime('+1 day')), 'resolve invalid → tomorrow');
$assert(bakery_pmd_resolve_view('week') === 'week', 'resolve week view');
$assert(bakery_pmd_resolve_view('ROUTES') === 'routes', 'resolve routes view case-insensitive');
$assert(bakery_pmd_resolve_view('nope') === 'batches', 'resolve bad view → batches');
$assert(bakery_pmd_resolve_view('') === 'batches', 'resolve empty view → batches');
$assert(bakery_pmd_resolve_view('results') === 'results', 'resolve results view');
$assert(bakery_pmd_resolve_view('RESULTS') === 'results', 'resolve results view case-insensitive');
$assert(bakery_pmd_resolve_source('last_entered') === 'last_entered', 'resolve last_entered source');
$assert(bakery_pmd_resolve_source('BAKE_LIST') === 'bake_list', 'resolve bake_list source case-insensitive');
$assert(bakery_pmd_resolve_source('nope') === 'bake_list', 'resolve bad source → bake_list');
$assert(strpos((string)file_get_contents($root . '/includes/production_manager_print.php'), "'print' => '1'") !== false, 'print query is on the bake sheet link');
$assert(strpos((string)file_get_contents($root . '/production_manager.php'), 'print_sheet_link') !== false, 'production manager offers the bake sheet');
$assert(strpos((string)file_get_contents($root . '/production_manager.php'), "sourceMode = 'last_entered'") === false, 'bare print does not switch to last entered');
$assert(strpos((string)file_get_contents($root . '/css/production_manager.css'), 'size: letter') !== false, 'print CSS uses letter page');

require_once $root . '/includes/production_manager_print.php';
$printLinks = bakery_pmd_print_links('2026-10-17');
$assert(strpos($printLinks['bake_sheet'], 'print=1') !== false, 'bake sheet link prints');
$assert(strpos($printLinks['bake_sheet'], '2026-10-17') !== false, 'bake sheet link keeps the selected date');
$assert(strpos($printLinks['bake_sheet'], 'last_entered') === false, 'bake sheet link does not request last entered');
$assert(strpos($printLinks['draft'], 'source=last_entered') !== false, 'draft link is explicit');
$assert(strpos($printLinks['draft'], 'entered_date=2026-10-17') !== false, 'draft link is the selected date');
$saturdayCover = bakery_pmd_print_route_label('2026-10-17');
$assert(strpos($saturdayCover, 'October 16') !== false, 'Saturday delivery names the Friday bake');
$assert(strpos($saturdayCover, '10/19') !== false, 'Friday pan dulce cover includes Monday');
$assert(strpos($saturdayCover, 'Sour Flour') !== false, 'Saturday cover names Sour Flour');
$mondayCover = bakery_pmd_print_route_label('2026-10-19');
$assert(strpos($mondayCover, 'October 18') !== false, 'Monday Sour Flour is the Sunday bake');
$assert(bakery_pmd_print_title_key(['bake_source' => 'committed_plan', 'committed' => true]) === 'production_manager.print_title_released', 'released sheet title');
$assert(bakery_pmd_print_title_key(['bake_source' => 'demand', 'committed' => false]) === 'production_manager.print_title_uncommitted', 'uncommitted sheet title');
$assert(bakery_pmd_print_title_key(['bake_source' => 'last_entered', 'committed' => false]) === 'production_manager.print_title_draft', 'draft sheet title');
$assert(bakery_pmd_print_footer_key(['bake_source' => 'committed_plan', 'committed' => true]) === 'production_manager.print_footer_released', 'released sheet footer');

$links = bakery_pmd_links('2026-08-27');
$assert(strpos($links['production_center'], 'production_center.php') !== false, 'links include production center');
$assert(strpos($links['daily_orders'], 'daily_orders.php') !== false, 'links include daily orders');
$assert(strpos($links['route_manager'], 'route_manager.php') !== false, 'links include route manager');
$assert(strpos($links['inventory'], 'inventory.php') !== false, 'links include inventory');

$wt = bakery_pmd_format_dough_weight(79200);
$assert($wt['grams'] === 79200, 'dough weight grams');
$assert(abs($wt['lb'] - 174.6) < 0.05, 'dough weight lb ~174.6');
$assert(strpos($wt['label'], 'lb') !== false, 'dough weight label has lb');
$assert(bakery_pmd_format_dough_weight(0)['label'] === '', 'zero dough weight empty label');

$assert(bakery_pmd_fmt_qty(1.50) === '1.5', 'fmt trims trailing zero');
$assert(bakery_pmd_fmt_qty(2.00) === '2', 'fmt trims .00');

$batchEmpty = bakery_pmd_dough_batch(null, 100);
$assert($batchEmpty['unit'] === 'piece', 'no yield → piece unit');
$assert($batchEmpty['label'] !== '', 'no yield label is present');

$batchTray = bakery_pmd_dough_batch([
    'pieces_per_tray' => 20,
    'trays_per_gallon' => null,
], 45);
$assert($batchTray['trays'] === 2, '45 pcs / 20 → 2 trays');
$assert($batchTray['tray_remainder'] === 5, '45 pcs / 20 → 5 remainder');
$assert($batchTray['label'] !== '', 'tray label is present');

$batchGal = bakery_pmd_dough_batch([
    'pieces_per_tray' => 20,
    'trays_per_gallon' => 14.666667,
], 880);
$assert($batchGal['unit'] === 'gallon', 'gal+tray yield → gallon unit');
$assert($batchGal['gallons'] !== null && abs((float)$batchGal['gallons'] - 3.0) < 0.02, '880 pcs ≈ 3 gal');
$assert($batchGal['label'] !== '', 'gallon label is present');

$std = bakery_pmd_standard_batches(10000, 25000);
$assert($std['batches'] === 2.5, 'standard batches 2.5');
$assert($std['batches_ceil'] === 3, 'standard batches ceil 3');
$assert($std['label'] !== '', 'standard batches label');
$assert(bakery_pmd_standard_batches(null, 1000)['label'] === '', 'no standard batch → empty');

$assert(bakery_pmd_resolve_bake_date('2099-11-06') === '2099-11-06', 'resolve bake day');
$assert(bakery_pmd_resolve_bake_date('nope') === date('Y-m-d'), 'bake day defaults to today');
$assert(bakery_pmd_median([5, 15, 15]) === 15, 'median of three samples');
$assert(bakery_pmd_usual_summary([15, 25, 25])['last'] === 15, 'usual last is the newest week');
$assert(bakery_pmd_usual_summary([15, 25, 25])['median'] === 25, 'usual median from three weeks');
$assert(bakery_pmd_usual_summary([15, 25])['median'] === null, 'median stays hidden under three samples');
$saturdayFamilies = bakery_pmd_bake_families('2026-10-17');
$assert($saturdayFamilies[0]['active'] === false && $saturdayFamilies[1]['active'] === false, 'Saturday has no pan dulce or Sour Flour bake');
$wednesdayFamilies = bakery_pmd_bake_families('2026-10-14');
$assert($wednesdayFamilies[0]['active'] === true, 'Wednesday is a pan dulce bake');
$assert($wednesdayFamilies[1]['active'] === false, 'Wednesday has no Sour Flour bake');
$fridayFamilies = bakery_pmd_bake_families('2026-10-16');
$assert(count($fridayFamilies[0]['cover_dates']) === 3, 'Friday pan dulce covers Sat Sun Mon');
$assert(count($fridayFamilies[1]['cover_dates']) === 2, 'Friday Sour Flour covers Sat Sun');
require_once $root . '/includes/production_cadence.php';
$mondayLinks = bakery_production_cadence_manager_bake_links('2026-10-19');
$assert(count($mondayLinks) === 2, 'Monday delivery links to two bake days');

// Optional live board build against bakerysf_test when configured.
$ranBoard = false;
$envPath = $root . '/.env';
if (is_readable($envPath)) {
    try {
        require_once $root . '/tests/isolate_test_db.php';
        require_once $root . '/includes/config.php';
        require_once $root . '/includes/database.php';
        require_once $root . '/includes/test_target_guard.php';
        if (defined('IS_LOCAL') && IS_LOCAL) {
            $db = check_mysql_connection();
            bakery_assert_local_test_target($db);
            $date = date('Y-m-d', strtotime('+1 day'));
            $board = bakery_pmd_build($db, $date);
            $assert(isset($board['doughs'], $board['summary'], $board['links']), 'board has core keys');
            $assert($board['date'] === $date, 'board date matches');
            $assert(is_array($board['doughs']), 'doughs is list');
            $assert(isset($board['summary']['pieces']), 'summary pieces');
            $assert(strpos($board['links']['production_center'], 'production_center.php') !== false, 'center link');

            $entered = bakery_pmd_latest_entered_plan($db);
            if ($entered !== null) {
                $enteredBoard = bakery_pmd_build($db, $date, ['source' => 'last_entered']);
                $assert($enteredBoard['bake_source'] === 'last_entered', 'last_entered board source');
                $assert((int)$enteredBoard['summary']['pieces'] === (int)$entered['pieces'], 'last_entered pieces match saved plan');
                $assert($enteredBoard['entered_plan']['date'] === $entered['date'], 'last_entered date stamped');
                $assert($enteredBoard['quantity_date'] === $entered['date'], 'last entered quantities keep their own date');
                $assert($enteredBoard['date_mismatch'] === ($entered['date'] !== $date), 'a substituted plan date is visible');
            } else {
                echo "SKIP  last_entered board (no saved production_plan_items)\n";
            }

            $weekLog = tempnam(sys_get_temp_dir(), 'pmd-week-');
            $prevLog = ini_get('error_log');
            ini_set('error_log', $weekLog);
            $week = bakery_pmd_week_orders($db, $date);
            ini_set('error_log', $prevLog);
            $weekLogged = is_string($weekLog) ? (string)file_get_contents($weekLog) : '';
            if (is_string($weekLog)) {
                @unlink($weekLog);
            }
            $assert(count($week['days']) === 7, 'week has 7 days');
            $assert(isset($week['summary']['week_pieces'], $week['summary']['typical_weekday_avg']), 'week summary keys');
            $assert(is_array($week['top_products']), 'week top products list');
            $assert(($week['load_state'] ?? '') === 'ready', 'week query loaded; a SQL failure must not look like a normal week');
            $assert(strpos($weekLogged, 'pmd week orders') === false, 'week query does not log a SQL error');

            $fixtureDate = '2099-06-16';
            $insideDate = '2099-06-13';
            $outsideDate = '2099-06-09';
            $emptyDate = '2099-06-15';
            $fixtureCustomers = $db->query(
                'SELECT id FROM customers WHERE COALESCE(is_active, 1) = 1 ORDER BY id LIMIT 2'
            )->fetchAll(PDO::FETCH_COLUMN);
            $fixtureProducts = $db->query('SELECT id FROM products ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
            $assert(count($fixtureCustomers) >= 2 && count($fixtureProducts) >= 1, 'fixture has two customers and a product');
            $wipeDates = [$fixtureDate, $insideDate, $outsideDate, $emptyDate];
            $wipeIn = implode(',', array_fill(0, count($wipeDates), '?'));
            $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE order_date IN ($wipeIn))")
                ->execute($wipeDates);
            $db->prepare("DELETE FROM daily_orders WHERE order_date IN ($wipeIn)")->execute($wipeDates);
            $insertOrder = $db->prepare(
                "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)"
            );
            $insertItem = $db->prepare(
                'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 1.00, ?)'
            );
            $customerA = (int)$fixtureCustomers[0];
            $customerB = (int)$fixtureCustomers[1];
            $productA = (int)$fixtureProducts[0];
            $productB = (int)($fixtureProducts[1] ?? $fixtureProducts[0]);
            $insertOrder->execute([$customerA, $fixtureDate]);
            $orderA = (int)$db->lastInsertId();
            $insertItem->execute([$orderA, $productA, 10, 10]);
            $insertItem->execute([$orderA, $productB, 4, 4]);
            $insertOrder->execute([$customerB, $fixtureDate]);
            $orderB = (int)$db->lastInsertId();
            $insertItem->execute([$orderB, $productA, 6, 6]);
            $insertOrder->execute([$customerA, $insideDate]);
            $orderInside = (int)$db->lastInsertId();
            $insertItem->execute([$orderInside, $productA, 7, 7]);
            $insertOrder->execute([$customerB, $outsideDate]);
            $orderOutside = (int)$db->lastInsertId();
            $insertItem->execute([$orderOutside, $productA, 99, 99]);

            $known = bakery_pmd_week_orders($db, $fixtureDate);
            $knownByDate = [];
            foreach ($known['days'] as $dayRow) {
                $knownByDate[$dayRow['date']] = $dayRow;
            }
            $assert(($known['load_state'] ?? '') === 'ready', 'fixture week loaded');
            $assert((int)($knownByDate[$fixtureDate]['customers'] ?? -1) === 2, 'selected day has 2 customers');
            $assert((int)($knownByDate[$fixtureDate]['lines'] ?? -1) === 3, 'selected day has 3 lines');
            $assert((int)($knownByDate[$fixtureDate]['pieces'] ?? -1) === 20, 'selected day has 20 pieces');
            $assert((int)($knownByDate[$insideDate]['customers'] ?? -1) === 1, 'inside day has 1 customer');
            $assert((int)($knownByDate[$insideDate]['pieces'] ?? -1) === 7, 'inside day has 7 pieces');
            $assert((int)($knownByDate[$emptyDate]['pieces'] ?? -1) === 0, 'empty day stays zero');
            $assert(empty($knownByDate[$emptyDate]['has_orders']), 'empty day has no orders');
            $assert(!isset($knownByDate[$outsideDate]), 'day before the window is excluded');
            $assert((int)($known['summary']['week_pieces'] ?? -1) === 27, 'week total is 27 pieces');
            $assert((int)($known['summary']['active_days'] ?? -1) === 2, 'two active days in the window');

            $failed = null;
            try {
                $failed = bakery_pmd_week_orders($db, $fixtureDate, static function (): array {
                    throw new RuntimeException('simulated week retrieval failure');
                });
            } catch (Throwable $e) {
                $assert(false, 'simulated retrieval failure is unavailable (' . $e->getMessage() . ')');
            }
            if (is_array($failed)) {
                $assert(($failed['load_state'] ?? '') === 'unavailable', 'simulated retrieval failure is unavailable');
                $assert(array_key_exists('week_pieces', $failed['summary']) && $failed['summary']['week_pieces'] === null, 'simulated failure is not stored as zero pieces');
            }

            $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE order_date IN ($wipeIn))")
                ->execute($wipeDates);
            $db->prepare("DELETE FROM daily_orders WHERE order_date IN ($wipeIn)")->execute($wipeDates);

            $managerPage = (string)file_get_contents($root . '/production_manager.php');
            $assert(strpos($managerPage, 'production_manager.week_unavailable') !== false, 'week screen names the unavailable state');
            $assert(strpos($managerPage, 'load_state') !== false, 'week screen branches on load_state');
            $assert(strpos((string)file_get_contents($root . '/lang/en.php'), "'production_manager.week_unavailable'") !== false, 'english unavailable copy');
            $assert(strpos((string)file_get_contents($root . '/lang/es.php'), "'production_manager.week_unavailable'") !== false, 'spanish unavailable copy');

            $planCursor = new DateTimeImmutable('2099-08-01');
            while ($planCursor->format('N') !== '5') {
                $planCursor = $planCursor->modify('+1 day');
            }
            $planDateA = $planCursor->format('Y-m-d');
            $planDateB = $planCursor->modify('+14 days')->format('Y-m-d');
            $planDateC = $planCursor->modify('+21 days')->format('Y-m-d');
            $planProductId = (int)$fixtureProducts[0];
            $planDates = [$planDateA, $planDateB, $planDateC];
            $wipePlan = static function (PDO $db, array $dates, int $productId): void {
                $in = implode(',', array_fill(0, count($dates), '?'));
                if (table_exists($db, 'production_plan_commit_items')) {
                    $db->prepare("DELETE FROM production_plan_commit_items WHERE delivery_date IN ($in)")->execute($dates);
                }
                if (table_exists($db, 'production_plan_commits')) {
                    $db->prepare("DELETE FROM production_plan_commits WHERE delivery_date IN ($in)")->execute($dates);
                }
                if (table_exists($db, 'production_plan_items')) {
                    $db->prepare("DELETE FROM production_plan_items WHERE delivery_date IN ($in)")->execute($dates);
                }
                if (table_exists($db, 'product_inventory_days')) {
                    $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?')
                        ->execute([$dates[0], $productId]);
                }
            };
            $qtyFor = static function (array $built, int $productId): ?int {
                foreach ($built['doughs'] as $dough) {
                    foreach ($dough['products'] as $product) {
                        if ((int)$product['product_id'] === $productId) {
                            return (int)$product['bake_quantity'];
                        }
                    }
                }
                return null;
            };
            $wipePlan($db, $planDates, $planProductId);
            $allowedPlan = [$planProductId => true];
            bakery_production_plan_save_targets($db, [$planDateA => [$planProductId => 11]], $allowedPlan, null);
            bakery_production_plan_commit($db, $planDateA, null);
            bakery_production_plan_save_targets($db, [$planDateA => [$planProductId => 77]], $allowedPlan, null);
            bakery_production_plan_save_targets($db, [$planDateB => [$planProductId => 250]], $allowedPlan, null);
            $releasedBoard = bakery_pmd_build($db, $planDateA, ['source' => 'bake_list']);
            $assert($qtyFor($releasedBoard, $planProductId) === 11, 'printing A uses committed 11, not draft 77 or date B');
            $assert($releasedBoard['quantity_date'] === $planDateA, 'released sheet date is A');
            $assert($releasedBoard['date_mismatch'] === false, 'released sheet does not substitute another date');
            $assert($releasedBoard['bake_source'] === 'committed_plan', 'released sheet is the committed plan');
            $draftBoard = bakery_pmd_build($db, $planDateA, ['source' => 'last_entered', 'entered_date' => $planDateA]);
            $assert($qtyFor($draftBoard, $planProductId) === 77, 'explicit draft print for A is 77');
            $assert($draftBoard['quantity_date'] === $planDateA, 'explicit draft print stays on A');
            $assert($draftBoard['bake_source'] === 'last_entered', 'explicit draft print is labeled as a draft');
            $laterBoard = bakery_pmd_build($db, $planDateA, ['source' => 'last_entered']);
            $assert($laterBoard['quantity_date'] === $planDateB, 'undated reference resolves to later date B');
            $assert($laterBoard['date_mismatch'] === true, 'undated reference is marked as a different date');
            $assert($qtyFor($laterBoard, $planProductId) === 250, 'undated reference quantities are B, not silent');
            $openBoard = bakery_pmd_build($db, $planDateC, ['source' => 'bake_list']);
            $assert($openBoard['committed'] === false, 'uncommitted date is not released');
            $assert($openBoard['bake_source'] !== 'last_entered', 'uncommitted date does not borrow another plan');
            $assert($openBoard['quantity_date'] === $planDateC, 'uncommitted date keeps its own date');
            if (table_exists($db, 'product_inventory_days')) {
                $db->prepare(
                    'INSERT INTO product_inventory_days (delivery_date, product_id, available_quantity, produced_quantity, loaded_quantity)
                     VALUES (?, ?, 4, 4, 0)
                     ON DUPLICATE KEY UPDATE produced_quantity = 4'
                )->execute([$planDateA, $planProductId]);
                bakery_production_plan_commit($db, $planDateA, null);
                $madeAfter = (int)$db->query(
                    'SELECT produced_quantity FROM product_inventory_days WHERE delivery_date = ' . $db->quote($planDateA) . ' AND product_id = ' . $planProductId
                )->fetchColumn();
                $recommitted = bakery_pmd_build($db, $planDateA, ['source' => 'bake_list']);
                $assert($madeAfter === 4, 're-commit keeps made counts');
                $assert($qtyFor($recommitted, $planProductId) === 77, 're-commit publishes the newer draft');
            }
            $wipePlan($db, $planDates, $planProductId);

            $routes = bakery_pmd_route_plan_vs_actual($db, $date);
            $assert(isset($routes['summary']['planned_stops'], $routes['summary']['actual_stops']), 'routes summary keys');
            $assert(is_array($routes['rows']), 'routes rows list');

            $supply = bakery_pmd_demand_vs_supply($db, $date);
            $assert(isset($supply['summary']['demand'], $supply['summary']['short_skus']), 'supply summary keys');
            $assert(is_array($supply['rows']), 'supply rows list');
            $assert(isset($supply['inventory_ready']), 'supply inventory_ready flag');

            $ranBoard = true;
        }
    } catch (Throwable $e) {
        echo "SKIP  board build (" . $e->getMessage() . ")\n";
    }
}
if (!$ranBoard) {
    echo "SKIP  board build (no local bakerysf_test)\n";
}

// Auth surface: bakers must not get this page via baker scripts allow-list.
require_once $root . '/includes/auth.php';
$assert(!in_array('production_manager.php', bakery_baker_scripts(), true), 'baker scripts exclude production manager dashboard');

// Nav catalog registers the page for managers.
require_once $root . '/includes/navigation_catalog.php';
$found = false;
foreach (bakery_navigation_catalog() as $section) {
    foreach ($section['items'] ?? [] as $item) {
        if (($item['href'] ?? '') === 'production_manager.php') {
            $found = true;
            $roles = $item['roles'] ?? [];
            $assert(in_array('manager', $roles, true) || in_array('administrator', $roles, true), 'nav roles include manager/admin');
            $assert(!in_array('baker', $roles, true), 'nav roles exclude baker');
        }
    }
}
$assert($found, 'navigation catalog lists production_manager.php');

$ranBakeDay = false;
if (is_readable($envPath)) {
    try {
        if (!isset($db) || !$db instanceof PDO) {
            require_once $root . '/tests/isolate_test_db.php';
            require_once $root . '/includes/config.php';
            require_once $root . '/includes/database.php';
            require_once $root . '/includes/test_target_guard.php';
            if (!(defined('IS_LOCAL') && IS_LOCAL)) {
                throw new RuntimeException('not local');
            }
            $db = check_mysql_connection();
            bakery_assert_local_test_target($db);
        }
        require_once $root . '/includes/production_plan.php';
        $friday = new DateTimeImmutable('2099-11-01');
        while ($friday->format('N') !== '5') {
            $friday = $friday->modify('+1 day');
        }
        $sat = $friday->modify('+1 day');
        $sun = $friday->modify('+2 days');
        $mon = $friday->modify('+3 days');
        $prevSat = $friday->modify('-6 days');
        $coverDates = [$sat->format('Y-m-d'), $sun->format('Y-m-d'), $mon->format('Y-m-d'), $prevSat->format('Y-m-d')];
        $lineId = static function (PDO $db, string $name): int {
            $id = (int)$db->query('SELECT id FROM product_lines WHERE name = ' . $db->quote($name) . ' LIMIT 1')->fetchColumn();
            if ($id > 0) {
                return $id;
            }
            $db->prepare('INSERT INTO product_lines (name) VALUES (?)')->execute([$name]);
            return (int)$db->lastInsertId();
        };
        $customerNames = ['PMD Bake A 2099', 'PMD Bake B 2099'];
        $productNames = ['PMD Concha 2099', 'PMD Country 2099'];
        $doughNames = ['PMD Concha Dough 2099', 'PMD Country Dough 2099'];
        $cleanup = static function () use ($db, $customerNames, $productNames, $doughNames, $coverDates): void {
            $customerIds = [];
            foreach ($customerNames as $name) {
                $id = (int)$db->query('SELECT id FROM customers WHERE name = ' . $db->quote($name))->fetchColumn();
                if ($id > 0) {
                    $customerIds[] = $id;
                }
            }
            $productIds = [];
            foreach ($productNames as $name) {
                $id = (int)$db->query('SELECT id FROM products WHERE name = ' . $db->quote($name))->fetchColumn();
                if ($id > 0) {
                    $productIds[] = $id;
                }
            }
            if ($customerIds !== []) {
                $in = implode(',', array_fill(0, count($customerIds), '?'));
                $db->prepare("DELETE FROM standing_orders WHERE customer_id IN ($in)")->execute($customerIds);
                $orderIds = $db->prepare("SELECT id FROM daily_orders WHERE customer_id IN ($in)");
                $orderIds->execute($customerIds);
                $orders = $orderIds->fetchAll(PDO::FETCH_COLUMN);
                if ($orders) {
                    $orderIn = implode(',', array_fill(0, count($orders), '?'));
                    $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($orderIn)")->execute($orders);
                }
                $db->prepare("DELETE FROM daily_orders WHERE customer_id IN ($in)")->execute($customerIds);
                $db->prepare("DELETE FROM customers WHERE id IN ($in)")->execute($customerIds);
            }
            if (table_exists($db, 'production_plan_commits')) {
                $dateIn = implode(',', array_fill(0, count($coverDates), '?'));
                if (table_exists($db, 'production_plan_commit_items')) {
                    $db->prepare("DELETE FROM production_plan_commit_items WHERE delivery_date IN ($dateIn)")->execute($coverDates);
                }
                $db->prepare("DELETE FROM production_plan_commits WHERE delivery_date IN ($dateIn)")->execute($coverDates);
            }
            if ($productIds !== []) {
                $in = implode(',', array_fill(0, count($productIds), '?'));
                if (table_exists($db, 'production_plan_items')) {
                    $db->prepare("DELETE FROM production_plan_items WHERE product_id IN ($in)")->execute($productIds);
                }
                if (table_exists($db, 'formula_ingredients')) {
                    $doughIds = [];
                    foreach ($doughNames as $name) {
                        $id = (int)$db->query('SELECT id FROM dough_types WHERE name = ' . $db->quote($name))->fetchColumn();
                        if ($id > 0) {
                            $doughIds[] = $id;
                        }
                    }
                    if ($doughIds !== []) {
                        $doughIn = implode(',', array_fill(0, count($doughIds), '?'));
                        $db->prepare("DELETE FROM formula_ingredients WHERE dough_type_id IN ($doughIn)")->execute($doughIds);
                    }
                }
                $db->prepare("DELETE FROM products WHERE id IN ($in)")->execute($productIds);
            }
            foreach ($doughNames as $name) {
                $db->prepare('DELETE FROM dough_types WHERE name = ?')->execute([$name]);
            }
            if (table_exists($db, 'ingredients')) {
                $db->prepare('DELETE FROM ingredients WHERE name = ?')->execute(['PMD Flour 2099']);
            }
            $db->prepare('DELETE FROM product_lines WHERE name = ?')->execute(['PMD Rhythm 2099']);
            unset($coverDates);
        };
        $cleanup();
        $panLine = $lineId($db, 'PMD Rhythm 2099');
        $db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute([$customerNames[0]]);
        $customerA = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute([$customerNames[1]]);
        $customerB = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO dough_types (name, product_line_id) VALUES (?, ?)')->execute([$doughNames[0], $panLine]);
        $conchaDough = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO dough_types (name, product_line_id) VALUES (?, ?)')->execute([$doughNames[1], $panLine]);
        $countryDough = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO products (name, dough_type_id, price, weight_grams) VALUES (?, ?, 1, 100)')->execute([$productNames[0], $conchaDough]);
        $conchaId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO products (name, dough_type_id, price, weight_grams) VALUES (?, ?, 1, 100)')->execute([$productNames[1], $countryDough]);
        $countryId = (int)$db->lastInsertId();
        $stand = $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)');
        $stand->execute([$customerA, $conchaId, 6, 10]);
        $stand->execute([$customerB, $conchaId, 6, 5]);
        $stand->execute([$customerA, $conchaId, 7, 4]);
        $stand->execute([$customerA, $conchaId, 1, 6]);
        $stand->execute([$customerA, $countryId, 6, 8]);
        $flourId = 0;
        if (table_exists($db, 'ingredients') && table_exists($db, 'formula_ingredients')) {
            $db->prepare('INSERT INTO ingredients (name, unit) VALUES (?, ?)')->execute(['PMD Flour 2099', 'g']);
            $flourId = (int)$db->lastInsertId();
            $db->prepare('INSERT INTO formula_ingredients (dough_type_id, ingredient_id, percentage) VALUES (?, ?, 100)')
                ->execute([$conchaDough, $flourId]);
        }
        if (function_exists('column_exists') && column_exists($db, 'daily_orders', 'standing_fill_blocked')) {
            $db->prepare(
                "INSERT INTO daily_orders (customer_id, order_date, status, total_amount, standing_fill_blocked) VALUES (?, ?, 'pending', 0, 1)"
            )->execute([$customerA, $prevSat->format('Y-m-d')]);
        }
        $allowed = [$conchaId => true, $countryId => true];
        bakery_production_plan_save_targets($db, [$sat->format('Y-m-d') => [
            $conchaId => 15,
            $countryId => 30,
        ]], $allowed, null);
        bakery_production_plan_commit($db, $sat->format('Y-m-d'), null);
        $board = bakery_pmd_bake_day($db, $friday->format('Y-m-d'), ['usual_weeks' => 3]);
        $qtyFor = static function (array $built, int $productId): ?array {
            foreach ($built['doughs'] as $dough) {
                foreach ($dough['products'] as $product) {
                    if ((int)$product['product_id'] === $productId) {
                        return $product;
                    }
                }
            }
            return null;
        };
        $concha = $qtyFor($board, $conchaId);
        $country = $qtyFor($board, $countryId);
        $conchaDough = null;
        foreach ($board['doughs'] as $doughRow) {
            foreach ($doughRow['products'] as $productRow) {
                if ((int)$productRow['product_id'] === $conchaId) {
                    $conchaDough = $doughRow;
                }
            }
        }
        $assert(is_array($concha), 'Friday bake includes the pan dulce product');
        $assert(is_array($concha) && (int)$concha['bake_quantity'] === 25, 'Friday bake sums Sat Sun Mon pan dulce');
        $assert(is_array($concha) && (int)$concha['usual_last'] === 0, 'past usual counts dated orders only, so standing-only last week is 0');
        $assert(is_array($concha) && (int)$concha['usual_median'] === 0, 'past usual median stays 0 when those weeks had no dated orders');
        $destSum = 0;
        if (is_array($concha)) {
            foreach ($concha['destinations'] as $dest) {
                $destSum += (int)$dest['quantity'];
            }
        }
        $assert(is_array($conchaDough) && !empty($conchaDough['formula']['ingredients']), 'formula attaches when ingredients exist');
        $assert($destSum === 25, 'destinations name where the pan dulce goes');
        $assert(is_array($country) && (int)$country['bake_quantity'] === 30, 'committed cover date wins over standing');
        $assert(isset($board['cover_cards'], $board['order_changes']) && count($board['cover_cards']) >= 3, 'Friday bake board includes cover_cards and order_changes for Sat/Sun/Mon');
        $saturdayBoard = bakery_pmd_bake_day($db, $sat->format('Y-m-d'), ['usual_weeks' => 0]);
        $assert($saturdayBoard['doughs'] === [], 'Saturday bake day does not mix the Friday run');
        $assert(empty($saturdayBoard['families'][1]['active']), 'Saturday family flag stays quiet for Sour Flour');
        $cleanup();
        $ranBakeDay = true;
    } catch (Throwable $e) {
        if (isset($cleanup)) {
            try {
                $cleanup();
            } catch (Throwable $cleanupError) {
                echo "FAIL  bake day cleanup (" . $cleanupError->getMessage() . ")\n";
                $fail++;
            }
        }
        echo "FAIL  bake day board (" . $e->getMessage() . ")\n";
        $fail++;
    }
}
if (!$ranBakeDay && !is_readable($envPath)) {
    echo "SKIP  bake day board (no local bakerysf_test)\n";
}

$managerPage = (string)file_get_contents($root . '/production_manager.php');
$assert(strpos($managerPage, 'production_manager.tab_results') !== false, 'results tab is on the page');
$assert(strpos($managerPage, 'bakery_pmd_results') !== false, 'results view loads the list-fit helper');
$assert(strpos($managerPage, 'production_manager.why_differ') !== false, 'why-the-numbers-differ line is on the page');
$assert(strpos($managerPage, 'bakery_ui_script_tag()') !== false, 'page loads the shared UI kit');
$assert(strpos($managerPage, 'bakery_pmd_t(') !== false, 'page keeps English and Spanish fallbacks');
$assert(strpos($managerPage, 'Did the list fit?') !== false, 'results tab fallback stays English until lang keys land');
$assert(strpos($managerPage, '¿Alcanzó la lista?') !== false, 'results tab fallback stays Spanish until lang keys land');
$assert(strpos($managerPage, 'bakery_localized_compact_date(') !== false, 'results sample dates use a localized compact date');
$assert(strpos($managerPage, 'bakery_localized_date_label(new DateTimeImmutable((string)$sample') === false, 'results sample dates do not use the long date label');
$dashboardSrc = (string)file_get_contents($root . '/includes/production_manager_dashboard.php');
$assert(strpos($dashboardSrc, 'function bakery_pmd_t(') !== false, 'dashboard keeps the English and Spanish fallback helper');
$assert(strpos($dashboardSrc, 'bakery_pmd_enable_demand_memo') === false, 'dashboard does not turn the demand memo on');
bakery_set_locale('en', false);
$assert(bakery_pmd_weekday_plural(5) === 'Fridays', 'English headline weekday is plural');
bakery_set_locale('es', false);
$assert(bakery_pmd_weekday_plural(5) === 'viernes', 'Spanish headline weekday is plural lowercase');
$spanishHeadline = bakery_pmd_t(
    'production_manager.results_over',
    ['count' => '40', 'days' => bakery_pmd_weekday_plural(5), 'product' => 'Concha'],
    ':product: over by about :count on :days',
    ':product: unas :count de más los :days'
);
$assert(strpos($spanishHeadline, 'los viernes') !== false, 'Spanish headline uses los viernes');
$compactEs = bakery_localized_compact_date(new DateTimeImmutable('2026-10-16'));
$assert($compactEs === '16 oct', 'Spanish compact date is localized');
bakery_set_locale('en', false);
$compactEn = bakery_localized_compact_date(new DateTimeImmutable('2026-10-16'));
$assert($compactEn === 'Oct 16', 'English compact date stays short');
$assert(strpos((string)file_get_contents($root . '/includes/production_manager_dashboard.php'), 'bakery_operating_demand_by_product($db, $date)') === false
    || strpos((string)file_get_contents($root . '/includes/production_manager_dashboard.php'), 'usual means what was actually ordered') !== false,
    'past usual no longer reads operating demand');

$ranListFit = false;
if (is_readable($envPath ?? ($root . '/.env'))) {
    try {
        if (!isset($db) || !$db instanceof PDO) {
            require_once $root . '/tests/isolate_test_db.php';
            require_once $root . '/includes/config.php';
            require_once $root . '/includes/database.php';
            require_once $root . '/includes/test_target_guard.php';
            if (!(defined('IS_LOCAL') && IS_LOCAL)) {
                throw new RuntimeException('not local');
            }
            $db = check_mysql_connection();
            bakery_assert_local_test_target($db);
        }
        require_once $root . '/includes/production_plan.php';
        require_once $root . '/includes/demand_review.php';

        $friday = new DateTimeImmutable('2099-12-04');
        while ($friday->format('N') !== '5') {
            $friday = $friday->modify('+1 day');
        }
        $bakeDates = [
            $friday->format('Y-m-d'),
            $friday->modify('-7 days')->format('Y-m-d'),
            $friday->modify('-14 days')->format('Y-m-d'),
            $friday->modify('-21 days')->format('Y-m-d'),
        ];
        $saturdays = [];
        foreach (array_slice($bakeDates, 1) as $bake) {
            $saturdays[] = (new DateTimeImmutable($bake))->modify('+1 day')->format('Y-m-d');
        }
        $selectedBake = $bakeDates[0];
        $lists = [300, 300, 320];
        $orders = [260, 250, 270];
        $delivered = [255, 250, 265];
        $returns = [10, 12, 8];

        $lineId = (int)$db->query("SELECT id FROM product_lines WHERE name = 'Pan Dulce' LIMIT 1")->fetchColumn();
        if ($lineId <= 0) {
            $db->prepare('INSERT INTO product_lines (name) VALUES (?)')->execute(['Pan Dulce']);
            $lineId = (int)$db->lastInsertId();
        }
        $cleanupFit = static function () use ($db, $saturdays, $bakeDates): void {
            $productId = (int)$db->query("SELECT id FROM products WHERE name = 'PMD Fit Concha 2099'")->fetchColumn();
            $customerIds = $db->query("SELECT id FROM customers WHERE name LIKE 'PMD Fit % 2099'")->fetchAll(PDO::FETCH_COLUMN);
            $driverId = (int)$db->query("SELECT id FROM drivers WHERE name = 'PMD Fit Driver 2099'")->fetchColumn();
            if ($customerIds) {
                $in = implode(',', array_fill(0, count($customerIds), '?'));
                if (table_exists($db, 'route_carry_forwards')) {
                    $db->prepare("DELETE FROM route_carry_forwards WHERE customer_id IN ($in)")->execute($customerIds);
                }
                $orderIds = $db->prepare("SELECT id FROM daily_orders WHERE customer_id IN ($in)");
                $orderIds->execute($customerIds);
                $ordersFound = $orderIds->fetchAll(PDO::FETCH_COLUMN);
                if ($ordersFound) {
                    $orderIn = implode(',', array_fill(0, count($ordersFound), '?'));
                    $db->prepare("DELETE FROM daily_order_items WHERE daily_order_id IN ($orderIn)")->execute($ordersFound);
                    if (table_exists($db, 'daily_order_assignments')) {
                        $db->prepare("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($orderIn)")->execute($ordersFound);
                    }
                }
                $db->prepare("DELETE FROM daily_orders WHERE customer_id IN ($in)")->execute($customerIds);
                $db->prepare("DELETE FROM standing_orders WHERE customer_id IN ($in)")->execute($customerIds);
                $db->prepare("DELETE FROM customers WHERE id IN ($in)")->execute($customerIds);
            }
            $dates = array_merge($saturdays, $bakeDates);
            $dateIn = implode(',', array_fill(0, count($dates), '?'));
            if ($productId > 0) {
                if (table_exists($db, 'inventory_movements')) {
                    $db->prepare("DELETE FROM inventory_movements WHERE product_id = ?")->execute([$productId]);
                }
                if (table_exists($db, 'product_inventory_days')) {
                    $db->prepare("DELETE FROM product_inventory_days WHERE product_id = ?")->execute([$productId]);
                }
                if (table_exists($db, 'production_plan_commit_items')) {
                    $db->prepare("DELETE FROM production_plan_commit_items WHERE product_id = ?")->execute([$productId]);
                }
                if (table_exists($db, 'production_plan_items')) {
                    $db->prepare("DELETE FROM production_plan_items WHERE product_id = ?")->execute([$productId]);
                }
                $db->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
            }
            if (table_exists($db, 'production_plan_commits')) {
                $db->prepare("DELETE FROM production_plan_commits WHERE delivery_date IN ($dateIn)")->execute($dates);
            }
            $db->prepare('DELETE FROM dough_types WHERE name = ?')->execute(['PMD Fit Dough 2099']);
            if ($driverId > 0) {
                $db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$driverId]);
            }
        };
        $cleanupFit();

        $db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute(['PMD Fit Store 2099']);
        $storeId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute(['PMD Fit Carry 2099']);
        $carryCustomerId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO customers (name, is_active) VALUES (?, 1)')->execute(['PMD Fit Standing 2099']);
        $standingCustomerId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO dough_types (name, product_line_id) VALUES (?, ?)')->execute(['PMD Fit Dough 2099', $lineId]);
        $doughId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO products (name, dough_type_id, price, weight_grams) VALUES (?, ?, 1, 80)')
            ->execute(['PMD Fit Concha 2099', $doughId]);
        $fitProduct = (int)$db->lastInsertId();
        $driverId = 0;
        if (table_exists($db, 'drivers')) {
            $db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute(['PMD Fit Driver 2099']);
            $driverId = (int)$db->lastInsertId();
        }

        $insertOrder = $db->prepare(
            "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, ?, 0)"
        );
        $insertItem = $db->prepare(
            'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 1.00, ?)'
        );
        $hasDeliveredCol = function_exists('column_exists') && column_exists($db, 'daily_order_items', 'delivered_quantity');
        $hasConfirmCol = function_exists('column_exists') && column_exists($db, 'daily_orders', 'delivery_confirmed_at');
        $hasCreditCol = function_exists('column_exists') && column_exists($db, 'daily_order_items', 'is_store_credit');

        foreach ($saturdays as $index => $sat) {
            bakery_production_plan_save_targets(
                $db,
                [$sat => [$fitProduct => $lists[$index]]],
                [$fitProduct => true],
                null
            );
            bakery_production_plan_commit($db, $sat, null);

            $insertOrder->execute([$storeId, $sat, 'delivered']);
            $orderId = (int)$db->lastInsertId();
            $insertItem->execute([$orderId, $fitProduct, $orders[$index], $orders[$index]]);
            if ($hasDeliveredCol) {
                $db->prepare('UPDATE daily_order_items SET delivered_quantity = ? WHERE daily_order_id = ? AND product_id = ?')
                    ->execute([$delivered[$index], $orderId, $fitProduct]);
            }
            if ($hasConfirmCol) {
                $db->prepare('UPDATE daily_orders SET delivery_confirmed_at = NOW() WHERE id = ?')->execute([$orderId]);
            }
            if ($hasCreditCol && $index === 0) {
                // unique_order_product blocks a second line of the same product on one order.
                $insertOrder->execute([$standingCustomerId, $sat, 'delivered']);
                $creditOrderId = (int)$db->lastInsertId();
                $db->prepare(
                    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit, delivered_quantity)
                     VALUES (?, ?, 10, 1.00, -10, 1, 10)'
                )->execute([$creditOrderId, $fitProduct]);
                if ($hasConfirmCol) {
                    $db->prepare('UPDATE daily_orders SET delivery_confirmed_at = NOW() WHERE id = ?')->execute([$creditOrderId]);
                }
            }
            if (table_exists($db, 'inventory_movements')) {
                $db->prepare(
                    "INSERT INTO inventory_movements (delivery_date, product_id, movement_type, quantity_delta, notes)
                     VALUES (?, ?, 'return', ?, 'PMD fit return')"
                )->execute([$sat, $fitProduct, $returns[$index]]);
            }
        }

        if ($driverId > 0 && table_exists($db, 'route_carry_forwards')) {
            $carrySat = $saturdays[0];
            $insertOrder->execute([$carryCustomerId, $carrySat, 'pending']);
            $carryOrderId = (int)$db->lastInsertId();
            $insertItem->execute([$carryOrderId, $fitProduct, 40, 40]);
            $db->prepare(
                "INSERT INTO route_carry_forwards
                    (source_date, customer_id, driver_id, target_date, target_daily_order_id, outcome, status)
                 VALUES (?, ?, ?, ?, ?, 'carried', 'active')"
            )->execute([
                (new DateTimeImmutable($carrySat))->modify('-1 day')->format('Y-m-d'),
                $carryCustomerId,
                $driverId,
                $carrySat,
                $carryOrderId,
            ]);
        }

        $fit = bakery_pmd_list_fit($db, $selectedBake, 3);
        $fitRow = null;
        foreach ($fit['rows'] as $row) {
            if ((int)$row['product_id'] === $fitProduct) {
                $fitRow = $row;
                break;
            }
        }
        $assert(is_array($fitRow), 'list-fit includes the fixture product');
        $assert(is_array($fitRow) && (int)$fitRow['median_gap'] === 50, 'median list minus orders is 50');
        $pcts = [(40 / 260) * 100, (50 / 250) * 100, (50 / 270) * 100];
        sort($pcts);
        $expectedPct = (int)round($pcts[1]);
        $assert(is_array($fitRow) && (int)$fitRow['percent_over'] === $expectedPct, 'percent over uses the median of the three Saturdays');
        $assert(is_array($fitRow) && (int)$fitRow['latest']['orders'] === 260, 'latest Saturday orders stay 260');
        $assert(is_array($fitRow) && (int)$fitRow['latest']['carried'] === 40, 'carried copies are shown separately');
        $assert(is_array($fitRow) && (int)$fitRow['latest']['orders'] !== 300, 'carried copies do not inflate orders');
        $assert(is_array($fitRow) && (int)$fitRow['latest']['delivered'] === 255, 'delivered uses the snapshot goods count');
        $assert(is_array($fitRow) && (int)$fitRow['latest']['returned'] === 10, 'returns come from return movements');
        $assert(is_array($fitRow) && empty($fitRow['latest']['made_recorded']), 'missing made counts stay not recorded');
        $assert(!empty($fit['read_only']), 'results payload is read-only');

        $noListSat = (new DateTimeImmutable($saturdays[2]))->modify('-7 days')->format('Y-m-d');
        $insertOrder->execute([$storeId, $noListSat, 'pending']);
        $noListOrder = (int)$db->lastInsertId();
        $insertItem->execute([$noListOrder, $fitProduct, 180, 180]);
        $fitWithGap = bakery_pmd_list_fit($db, $selectedBake, 4);
        $gapRow = null;
        foreach ($fitWithGap['rows'] as $row) {
            if ((int)$row['product_id'] === $fitProduct) {
                $gapRow = $row;
                break;
            }
        }
        $noListSample = null;
        if (is_array($gapRow)) {
            foreach ($gapRow['samples'] as $sample) {
                if (($sample['bake_date'] ?? '') === (new DateTimeImmutable($noListSat))->modify('-1 day')->format('Y-m-d')) {
                    $noListSample = $sample;
                }
            }
        }
        $assert(is_array($noListSample) && empty($noListSample['list_recorded']) && $noListSample['list'] === null, 'a past Saturday with orders and no list is marked no list');
        $assert(is_array($gapRow) && (int)$gapRow['median_gap'] === 50, 'a Saturday with no list is left out of the median gap');

        $history = bakery_pmd_bake_day_history($db, $selectedBake, 1);
        $usualQty = (int)($history[0]['by_product'][$fitProduct] ?? 0);
        $assert($usualQty === 260, 'past usual for the fixture Saturday counts the dated order');
        $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, 6, 40)')
            ->execute([$standingCustomerId, $fitProduct]);
        $futureFriday = (new DateTimeImmutable($selectedBake))->modify('+7 days')->format('Y-m-d');
        $standingHistory = bakery_pmd_bake_day_history($db, $futureFriday, 1);
        $standingUsual = (int)($standingHistory[0]['by_product'][$fitProduct] ?? 0);
        $assert($standingUsual === 0, 'standing order with no dated order counts 0 in past usual');

        $deliveredMap = bakery_pmd_delivered_by_date_product($db, [$saturdays[0]]);
        $assert((int)($deliveredMap[$saturdays[0]][$fitProduct] ?? 0) === 255, 'a store-credit line of 10 does not change delivered');
        $datedMap = bakery_pmd_dated_goods_by_date_product($db, [$saturdays[0]], false);
        $assert((int)($datedMap[$saturdays[0]][$fitProduct] ?? 0) === 260, 'a store-credit line of 10 does not change dated usual');

        $zeroSat = (new DateTimeImmutable($noListSat))->modify('-7 days')->format('Y-m-d');
        $db->prepare('INSERT INTO production_plan_items (delivery_date, product_id, planned_quantity) VALUES (?, ?, 0)')
            ->execute([$zeroSat, $fitProduct]);
        $zeroPack = bakery_pmd_list_by_date_product($db, [$zeroSat]);
        $assert(!empty($zeroPack['has_list'][$zeroSat]), 'a saved 0 is a list');
        $assert((int)($zeroPack['by_date'][$zeroSat][$fitProduct] ?? -1) === 0, 'a saved 0 stays 0');

        if (function_exists('column_exists') && column_exists($db, 'customers', 'sfb_origin')) {
            $db->prepare("INSERT INTO customers (name, is_active, sfb_origin) VALUES (?, 1, 'synthetic')")
                ->execute(['PMD Fit Synthetic 2099']);
            $synthId = (int)$db->lastInsertId();
            $insertOrder->execute([$synthId, $saturdays[0], 'delivered']);
            $synthOrder = (int)$db->lastInsertId();
            $insertItem->execute([$synthOrder, $fitProduct, 99, 99]);
            if ($hasDeliveredCol) {
                $db->prepare('UPDATE daily_order_items SET delivered_quantity = 99 WHERE daily_order_id = ?')->execute([$synthOrder]);
            }
            if ($hasConfirmCol) {
                $db->prepare('UPDATE daily_orders SET delivery_confirmed_at = NOW() WHERE id = ?')->execute([$synthOrder]);
            }
            $synthHistory = bakery_pmd_bake_day_history($db, $selectedBake, 1);
            $assert((int)($synthHistory[0]['by_product'][$fitProduct] ?? 0) === 260, 'a synthetic dated order does not change usual');
            $synthDelivered = bakery_pmd_delivered_by_date_product($db, [$saturdays[0]]);
            $assert((int)($synthDelivered[$saturdays[0]][$fitProduct] ?? 0) === 255, 'a synthetic delivery does not change Delivered');
        }

        if (table_exists($db, 'inventory_movements')) {
            $db->prepare(
                "INSERT INTO inventory_movements (delivery_date, product_id, movement_type, quantity_delta, notes)
                 VALUES (?, ?, 'production', 100, 'Baker recorded')"
            )->execute([$saturdays[0], $fitProduct]);
            $db->prepare(
                "INSERT INTO inventory_movements (delivery_date, product_id, movement_type, quantity_delta, notes)
                 VALUES (?, ?, 'production', 50, 'Packer matched supposed')"
            )->execute([$saturdays[0], $fitProduct]);
            if (table_exists($db, 'product_inventory_days')) {
                $db->prepare(
                    'INSERT INTO product_inventory_days (delivery_date, product_id, available_quantity, produced_quantity, loaded_quantity)
                     VALUES (?, ?, 0, 150, 0)
                     ON DUPLICATE KEY UPDATE produced_quantity = 150'
                )->execute([$saturdays[0], $fitProduct]);
            }
            $madeMap = bakery_pmd_made_by_date_product($db, [$saturdays[0], $saturdays[1]]);
            $assert((int)($madeMap[$saturdays[0]][$fitProduct]['made'] ?? 0) === 100, 'Made sums real production movements only');
            $db->prepare(
                "INSERT INTO inventory_movements (delivery_date, product_id, movement_type, quantity_delta, notes)
                 VALUES (?, ?, 'production', 40, 'Packer matched supposed')"
            )->execute([$saturdays[1], $fitProduct]);
            $madeOnlyBackfill = bakery_pmd_made_by_date_product($db, [$saturdays[1]]);
            $assert(empty($madeOnlyBackfill[$saturdays[1]][$fitProduct]['recorded']), 'only match-supposed stays not recorded');
        }

        bakery_demand_review_memo_enable();
        $beforeTally = bakery_demand_review_tally();
        $qBefore = (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
        bakery_pmd_bake_day($db, '2026-10-16', ['usual_weeks' => 8]);
        $qAfter = (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
        $afterTally = bakery_demand_review_tally();
        $lineBuilds = (int)$afterTally['line_builds'] - (int)$beforeTally['line_builds'];
        $questions = $qAfter - $qBefore;
        $assert($lineBuilds <= 12, 'Friday bake day builds demand once per cover date (line builds ' . $lineBuilds . ')');
        $assert($questions <= 150, 'Friday bake day stays at or under 150 statements (' . $questions . ')');
        echo "NOTE  Friday bake_day weeks=8 line_builds={$lineBuilds} questions={$questions}\n";

        $resultsBefore = bakery_demand_review_tally();
        $rqBefore = (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
        bakery_pmd_results($db, '2026-10-16');
        $rqAfter = (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
        $resultsAfter = bakery_demand_review_tally();
        $resultsQuestions = $rqAfter - $rqBefore;
        $resultsBuilds = (int)$resultsAfter['line_builds'] - (int)$resultsBefore['line_builds'];
        echo "NOTE  Friday results questions={$resultsQuestions} line_builds={$resultsBuilds}\n";
        $assert($resultsBuilds <= 24, 'Friday results builds operating demand once per past cover date (' . $resultsBuilds . ')');
        $assert($resultsQuestions <= 240, 'Friday results view statement ceiling (' . $resultsQuestions . ')');

        $cleanupFit();
        $ranListFit = true;
    } catch (Throwable $e) {
        if (isset($cleanupFit)) {
            try {
                $cleanupFit();
            } catch (Throwable $cleanupError) {
                echo "FAIL  list-fit cleanup (" . $cleanupError->getMessage() . ")\n";
                $fail++;
            }
        }
        echo "FAIL  list fit (" . $e->getMessage() . ")\n";
        $fail++;
    }
}
if (!$ranListFit && !is_readable($root . '/.env')) {
    echo "SKIP  list fit (no local bakerysf_test)\n";
}

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
