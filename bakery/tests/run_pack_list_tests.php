<?php
/**
 * Pack List check-offs: pack-all and line keys.
 * CLI / local bakerysf_test only.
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
require_once $root . '/includes/schema_sql.php';
require_once $root . '/includes/pack_list.php';
require_once $root . '/includes/product_inventory.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run with APP_ENV=local\n");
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

$assert(bakery_pack_line_key(12, 34) === 'c12_p34', 'line key format');
$assert(bakery_pack_line_key_valid('c12_p34'), 'valid line key accepted');
$assert(!bakery_pack_line_key_valid('nope'), 'junk line key rejected');

if (!bakery_pack_progress_ready($db)) {
    echo "SKIP pack_progress table missing\n";
    echo "\n$pass passed, $fail failed\n";
    exit($fail > 0 ? 1 : 0);
}

$date = date('Y-m-d', strtotime('+53 days'));
$db->prepare('DELETE FROM pack_progress WHERE pack_date = ?')->execute([$date]);

bakery_pack_set_checked($db, $date, 'c1_p1', true, null);
$one = $db->prepare('SELECT COUNT(*) FROM pack_progress WHERE pack_date = ? AND line_key = ?');
$one->execute([$date, 'c1_p1']);
$assert((int)$one->fetchColumn() === 1, 'toggle on inserts a pack line');

$count = bakery_pack_mark_keys($db, $date, ['c1_p1', 'c2_p9', 'c2_p9', 'bad'], null);
$assert($count >= 2, 'pack-all inserts remaining valid keys');
$keys = $db->prepare('SELECT line_key FROM pack_progress WHERE pack_date = ? ORDER BY line_key');
$keys->execute([$date]);
$found = $keys->fetchAll(PDO::FETCH_COLUMN);
$assert(in_array('c1_p1', $found, true) && in_array('c2_p9', $found, true), 'pack-all keeps both lines');
$assert(!in_array('bad', $found, true), 'pack-all ignores invalid keys');

bakery_pack_set_checked($db, $date, 'c1_p1', false, null);
$one->execute([$date, 'c1_p1']);
$assert((int)$one->fetchColumn() === 0, 'toggle off deletes the pack line');

$db->prepare('DELETE FROM pack_progress WHERE pack_date = ?')->execute([$date]);

$schema065 = $root . '/database/schema/065_product_pack_boxes.sql';
$assert(is_readable($schema065), '065 box conversion migration is present');

$packSrc = (string)file_get_contents($root . '/pack_list.php');
$loadSrc = (string)file_get_contents($root . '/driver_load.php');
$assert(strpos($packSrc, 'backfill_day') !== false && strpos($packSrc, 'mark_day_produced') !== false, 'Pack List has day-batch mark produced');
$assert(strpos($packSrc, 'backfill_production') !== false, 'Pack List has per-product mark produced');
$assert(strpos($packSrc, 'match_supposed') !== false && strpos($packSrc, 'set_on_hand') !== false, 'Pack List has packer count actions');
$assert(strpos($packSrc, 'seed_driver_loads') !== false && strpos($packSrc, 'pack-count-board') !== false, 'Pack List has driver-load seed board');
$assert(strpos($packSrc, 'bakery_kitchen_segments_render') !== false, 'Pack List renders kitchen segments for bakers');
$assert(strpos($packSrc, 'pack-page--baker') !== false, 'Pack List marks baker phone mode');
$assert(strpos($packSrc, 'bakery_pack_phone_focus_nav_html') !== false, 'Pack List renders phone focus chrome');
$assert(strpos($packSrc, "bakery_asset_href('css/pack_list.css')") !== false, 'Pack List loads the screen stylesheet');
$assert(strpos($packSrc, '<style>') === false, 'Pack List no longer keeps screen CSS inline');
$assert(is_readable($root . '/css/pack_list.css'), 'css/pack_list.css is present');
$packCss = (string)file_get_contents($root . '/css/pack_list.css');
$assert(strpos($packCss, 'min-block-size: 44px') !== false, 'Pack List stylesheet keeps 44px tap targets');
$assert(strpos($packSrc, 'bakery_pack_should_render_route_sheets') !== false, 'Pack List renders route sheets only when they are visible');
$assert(strpos($packSrc, 'print=1') !== false || strpos($packSrc, 'bakery_pack_print_href') !== false, 'Pack List print uses print=1');
$assert(strpos($packSrc, 'bakery_pack_store_name_html') !== false, 'Pack List uses the role-aware store name helper');
$assert(strpos($packSrc, 'bakery_customer_record_link_html') === false, 'Pack List does not call the customer hub link directly');
$assert(strpos($packSrc, 'bakery_pack_can_open_driver_loads') !== false, 'Pack List gates driver-load links');
$assert(strpos($packSrc, "bakery_te('pack_list.totals_aria')") !== false, 'Pack totals aria-label uses a language key');
$assert(strpos($packSrc, "bakery_te('pack_list.exceptions_aria')") !== false, 'Packing exceptions aria-label uses a language key');
$assert(strpos($packSrc, "bakery_te('pack_list.reconciliation_aria')") !== false, 'Finished goods reconciliation aria-label uses a language key');
$assert(bakery_pack_line_key(12, 34) === 'c12_p34', 'line key format stays c{customer}_p{product}');
$assert(bakery_pack_should_render_route_sheets('route', false) === true, 'route view renders route sheets');
$assert(bakery_pack_should_render_route_sheets('product', false) === false, 'product view skips hidden route sheets');
$assert(bakery_pack_should_render_route_sheets('customer', false) === false, 'customer view skips hidden route sheets');
$assert(bakery_pack_should_render_route_sheets('product', true) === true, 'print=1 still renders route sheets');
$assert(bakery_pack_wants_print('1') === true && bakery_pack_wants_print('') === false, 'print flag is print=1');
$filtered = bakery_pack_routes_for_driver([
    ['driver_id' => 1, 'driver_name' => 'A'],
    ['driver_id' => 0, 'driver_name' => 'Unassigned'],
    ['driver_id' => 2, 'driver_name' => 'B'],
], 1);
$filteredIds = array_map(static function ($route) {
    return (int)$route['driver_id'];
}, $filtered);
$assert($filteredIds === [1, 0], 'driver route filter keeps that driver and the unassigned sheet');
$assert(!in_array(2, $filteredIds, true), 'driver route filter drops the other driver');
$assert(bakery_pack_routes_for_driver([['driver_id' => 2]], 0) === [], 'driver route filter drops every sheet when the driver id is missing');
$assert(strpos($packSrc, 'var printing = false') !== false, 'Pack List tracks a printing flag');
$assert(strpos($packSrc, 'packPrintLocksStoreLists') !== false, 'Pack List skips phone collapse while printing');
$assert(strpos($packSrc, 'history.replaceState') !== false, 'Pack List drops print=1 after printing');
$assert(strpos(bakery_pack_print_href(['date' => '2099-01-02', 'view' => 'product']), 'print=1') !== false, 'print href carries print=1');
$assert(function_exists('bakery_pack_phone_focus_keys'), 'phone focus keys helper exists');
$assert(bakery_pack_phone_focus_keys('product', [['product_id' => 9], ['product_id' => 3]], [], []) === [9, 3], 'product focus keys');
$assert(bakery_pack_phone_focus_keys('route', [], [], [['driver_id' => 0], ['driver_id' => 4]]) === [0, 4], 'route focus keys include unassigned');
$focus = bakery_pack_phone_focus_state([9, 3, 7], 3);
$assert($focus['current'] === 3 && $focus['prev'] === 9 && $focus['next'] === 7, 'phone focus prev/next around middle');
$assert(strpos($loadSrc, 'backfill_day') !== false && strpos($loadSrc, 'mark_produced_qty') !== false, 'Load board can mark missing production');

// Live review wave 1: one tap must not write a false pack record or invent the bake.
$assert(bakery_pack_unpacked_count(['c1_p1', 'c2_p2', 'c3_p3'], ['c2_p2' => true]) === 2, 'unpacked count skips checked lines');
$assert(bakery_pack_unpacked_count([], ['c2_p2' => true]) === 0, 'unpacked count of no lines is zero');
$assert(bakery_pack_confirm_attr('') === '', 'empty confirm message adds no onsubmit');
$confirmAttr = bakery_pack_confirm_attr('Pack "12" lines <now>?');
$assert(strpos($confirmAttr, 'onsubmit="return confirm(') !== false && strpos($confirmAttr, '<now>') === false, 'confirm attribute escapes markup');
$assert(strpos($packSrc, 'pack_list.pack_all_confirm') !== false, 'Pack List asks before pack all');
$assert(strpos($packSrc, 'pack_list.pack_driver_confirm') !== false, 'Pack List asks before pack this driver');
$assert(
    strpos($packSrc, 'class="pack-btn pack-btn--primary"><?php bakery_te(\'pack_list.pack_all\')') === false,
    'Pack all is not the primary button'
);
$assert(strpos($packSrc, 'pack_list.plan_not_committed') !== false, 'Pack List shows a plan-not-committed first line');
$assert(strpos($packSrc, 'pack_list.no_production_body_uncommitted') !== false, 'Backfill banner has uncommitted wording');
if (function_exists('bakery_production_plan_commits_ready') && bakery_production_plan_commits_ready($db)) {
    $noCommitDate = date('Y-m-d', strtotime('+2000 days'));
    $assert(bakery_pack_plan_uncommitted($db, $noCommitDate) === true, 'a date with no commit reports uncommitted');
}

if (bakery_inventory_ready($db)) {
    $productIds = $db->query('SELECT id FROM products ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
    $productA = (int)($productIds[0] ?? 0);
    $productB = (int)($productIds[1] ?? $productA);
    if ($productA > 0) {
        $invDate = date('Y-m-d', strtotime('+54 days'));
        $wipeInv = static function () use ($db, $invDate, $productA, $productB): void {
            if (table_exists($db, 'inventory_movements')) {
                $db->prepare('DELETE FROM inventory_movements WHERE delivery_date=? AND product_id IN (?,?)')->execute([$invDate, $productA, $productB]);
            }
            $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date=? AND product_id IN (?,?)')->execute([$invDate, $productA, $productB]);
        };
        $wipeInv();

        $targets = bakery_inventory_missing_production_targets(
            [$productA => 24],
            [$productA => 0],
            [$productA => 24],
            [$productA => 0]
        );
        $assert(($targets[$productA] ?? 0) === 24, 'missing target uses loaded units when produced is 0');
        $assert(bakery_inventory_missing_production_targets(
            [$productA => 24],
            [$productA => 0],
            [$productA => 24],
            [$productA => 24]
        ) === [], 'covered produced quantity is not missing');

        bakery_inventory_ensure_day($db, $invDate, $productA);
        $db->prepare(
            'UPDATE product_inventory_days
             SET available_quantity=0, produced_quantity=0, loaded_quantity=24
             WHERE delivery_date=? AND product_id=?'
        )->execute([$invDate, $productA]);
        $backfill = bakery_inventory_backfill_production($db, $invDate, $productA, 24, 'pack list test after load');
        $row = $db->prepare('SELECT available_quantity, produced_quantity, loaded_quantity FROM product_inventory_days WHERE delivery_date=? AND product_id=?');
        $row->execute([$invDate, $productA]);
        $afterLoad = $row->fetch(PDO::FETCH_ASSOC) ?: [];
        $assert(!empty($backfill['changed']) && (int)$backfill['added_produced'] === 24, 'backfill records 24 produced after a load');
        $assert((int)$afterLoad['produced_quantity'] === 24, 'produced is 24 after retroactive mark');
        $assert((int)$afterLoad['available_quantity'] === 0, 'already-loaded units do not re-enter warehouse');
        $assert((int)$afterLoad['loaded_quantity'] === 24, 'loaded quantity stays 24');

        $again = bakery_inventory_backfill_production($db, $invDate, $productA, 24, 'pack list test idempotent');
        $assert(empty($again['changed']), 'second mark is a no-op');

        $wipeInv();
        $fresh = bakery_inventory_backfill_production($db, $invDate, $productA, 24, 'pack list test unused stock');
        $row->execute([$invDate, $productA]);
        $afterFresh = $row->fetch(PDO::FETCH_ASSOC) ?: [];
        $assert((int)$fresh['added_available'] === 24, 'unused bake adds warehouse stock');
        $assert((int)$afterFresh['available_quantity'] === 24 && (int)$afterFresh['produced_quantity'] === 24, 'fresh backfill makes 24 available');

        if ($productB !== $productA) {
            $wipeInv();
            $day = bakery_inventory_backfill_day_production($db, $invDate, [$productA => 10, $productB => 6], 'pack list day batch');
            $assert((int)$day['updated'] === 2 && (int)$day['added_produced'] === 16, 'day batch marks both products');
        }

        $wipeInv();
        $counted = bakery_inventory_set_finished_on_hand($db, $invDate, $productA, 18, 'pack list count test');
        $row->execute([$invDate, $productA]);
        $afterCount = $row->fetch(PDO::FETCH_ASSOC) ?: [];
        $assert((int)$counted['on_hand'] === 18, 'count helper returns on-hand 18');
        $assert((int)$afterCount['available_quantity'] === 18, 'packer count sets warehouse available');
        $assert((int)$afterCount['produced_quantity'] >= 18, 'packer count keeps produced at least on hand');

        $matched = bakery_inventory_match_supposed_production($db, $invDate, $productA, 30, 'pack list match test');
        $row->execute([$invDate, $productA]);
        $afterMatch = $row->fetch(PDO::FETCH_ASSOC) ?: [];
        $assert(!empty($matched['changed']) && (int)$matched['produced_now'] === 30, 'match supposed raises produced to 30');
        $assert((int)$afterMatch['available_quantity'] === 30, 'match supposed raises free FG to supposed');

        $driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
        $customerId = (int)$db->query('SELECT id FROM customers WHERE COALESCE(is_active,1)=1 ORDER BY id LIMIT 1')->fetchColumn();
        if ($driverId > 0 && $customerId > 0) {
            $seedDate = date('Y-m-d', strtotime('+55 days'));
            $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE order_date = ?');
            $orderIds->execute([$seedDate]);
            $ids = array_map('intval', $orderIds->fetchAll(PDO::FETCH_COLUMN));
            if ($ids) {
                $in = implode(',', $ids);
                $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ({$in})");
                $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ({$in})");
                $db->exec("DELETE FROM daily_orders WHERE id IN ({$in})");
            }
            $loadIds = $db->prepare('SELECT id FROM driver_loads WHERE delivery_date = ?');
            $loadIds->execute([$seedDate]);
            foreach ($loadIds->fetchAll(PDO::FETCH_COLUMN) as $loadId) {
                $db->prepare('DELETE FROM driver_load_items WHERE driver_load_id = ?')->execute([(int)$loadId]);
            }
            $db->prepare('DELETE FROM driver_loads WHERE delivery_date = ?')->execute([$seedDate]);
            $db->prepare('DELETE FROM inventory_movements WHERE delivery_date = ?')->execute([$seedDate]);
            $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?')->execute([$seedDate, $productA]);

            $db->prepare(
                "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)"
            )->execute([$customerId, $seedDate]);
            $orderId = (int)$db->lastInsertId();
            $db->prepare(
                'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 20, 0, 0)'
            )->execute([$orderId, $productA]);
            $db->prepare(
                "INSERT INTO daily_order_assignments
                 (daily_order_id, driver_id, delivery_date, route_order, scheduled_delivery_time, delivery_status)
                 VALUES (?, ?, ?, 1, '08:00:00', 'pending')"
            )->execute([$orderId, $driverId, $seedDate]);

            bakery_inventory_set_finished_on_hand($db, $seedDate, $productA, 12, 'seed prep short bake');
            $seed = bakery_inventory_seed_driver_loads_from_supposed($db, $seedDate, 'pack list seed test');
            $loadQty = $db->prepare(
                'SELECT li.loaded_quantity
                 FROM driver_loads dl
                 JOIN driver_load_items li ON li.driver_load_id = dl.id
                 WHERE dl.delivery_date = ? AND dl.driver_id = ? AND li.product_id = ?'
            );
            $loadQty->execute([$seedDate, $driverId, $productA]);
            $seeded = (int)$loadQty->fetchColumn();
            $assert((int)$seed['drivers'] === 1, 'seed touches one driver');
            $assert($seeded === 12, 'seed caps driver load at on-hand 12 when supposed is 20');
            $assert((int)$seed['short_units'] === 8, 'seed reports 8 units still short');

            $db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([$orderId]);
            $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([$orderId]);
            $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$orderId]);
            $loadIds->execute([$seedDate]);
            foreach ($loadIds->fetchAll(PDO::FETCH_COLUMN) as $loadId) {
                $db->prepare('DELETE FROM driver_load_items WHERE driver_load_id = ?')->execute([(int)$loadId]);
            }
            $db->prepare('DELETE FROM driver_loads WHERE delivery_date = ?')->execute([$seedDate]);
            $db->prepare('DELETE FROM inventory_movements WHERE delivery_date = ?')->execute([$seedDate]);
            $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?')->execute([$seedDate, $productA]);
        } else {
            echo "SKIP seed loads — no driver/customer on bakerysf_test\n";
        }

        $wipeInv();
    } else {
        echo "SKIP inventory backfill — no products on bakerysf_test\n";
    }
} else {
    echo "SKIP inventory backfill — finished-goods tables missing\n";
}

// Pack-time truth: unrouted chip, unchanged totals, statement count stable.
require_once $root . '/includes/demand_review.php';
require_once $root . '/includes/production_plan.php';
require_once $root . '/includes/demand_confirmation.php';

$truthDate = '2097-09-18';
$truthCustomerIds = [];
$truthOrderIds = [];
$wipeTruth = static function () use ($db, $truthDate, &$truthCustomerIds, &$truthOrderIds): void {
    if ($truthOrderIds !== []) {
        $in = implode(',', array_map('intval', $truthOrderIds));
        if (table_exists($db, 'daily_order_assignments')) {
            $db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ({$in})");
        }
        $db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ({$in})");
        $db->exec("DELETE FROM daily_orders WHERE id IN ({$in})");
    }
    if (table_exists($db, 'production_plan_commits')) {
        $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date = ?')->execute([$truthDate]);
    }
    if (table_exists($db, 'operational_events')) {
        $db->prepare('DELETE FROM operational_events WHERE operational_date = ?')->execute([$truthDate]);
    }
    if ($truthCustomerIds !== []) {
        $cin = implode(',', array_map('intval', $truthCustomerIds));
        $db->exec("DELETE FROM customers WHERE id IN ({$cin})");
    }
    $truthCustomerIds = [];
    $truthOrderIds = [];
};

$renderPack = static function (string $date) use ($db): array {
    $dannyId = (int)$db->query("SELECT id FROM users WHERE display_name = 'Danny' ORDER BY id LIMIT 1")->fetchColumn();
    $_SESSION = [
        'user_id' => $dannyId,
        'user_role_slug' => 'administrator',
        'user_display_name' => 'Danny',
        'user_email' => 'danny@example.test',
    ];
    $_GET = ['date' => $date, 'view' => 'product'];
    $_REQUEST = $_GET;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['PHP_SELF'] = '/pack_list.php';
    if (function_exists('bakery_demand_review_memo_clear')) {
        bakery_demand_review_memo_clear();
    }
    $before = (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
    $previous = getcwd();
    chdir(dirname(__DIR__));
    ob_start();
    try {
        @include 'pack_list.php';
    } finally {
        $html = (string)ob_get_clean();
        if ($previous !== false) {
            chdir($previous);
        }
    }
    $after = (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
    return [
        'html' => $html,
        'statements' => $after - $before - 1,
        'bytes' => strlen($html),
        'total_units' => $totalUnits ?? null,
    ];
};

try {
    $wipeTruth();
    $driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
    $productId = (int)$db->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
    $assert($driverId > 0 && $productId > 0, 'fixture driver and product exist for off-route chip');

    $insertCustomer = $db->prepare(
        'INSERT INTO customers (name, zone, email, payment_collection, is_active) VALUES (?, ?, ?, ?, 1)'
    );
    $insertOrder = $db->prepare(
        "INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, 'pending', 0)"
    );
    $insertItem = $db->prepare(
        'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 1.00, ?)'
    );
    $insertAssign = $db->prepare(
        "INSERT INTO daily_order_assignments
         (daily_order_id, driver_id, delivery_date, route_order, delivery_status)
         VALUES (?, ?, ?, ?, ?)"
    );

    $insertCustomer->execute(['__pack_truth_onroute', 'Truth', 'pack-truth-on@example.test', 'signature']);
    $onRoute = (int)$db->lastInsertId();
    $truthCustomerIds[] = $onRoute;
    $insertOrder->execute([$onRoute, $truthDate]);
    $orderOn = (int)$db->lastInsertId();
    $truthOrderIds[] = $orderOn;
    $insertItem->execute([$orderOn, $productId, 6, 6]);
    $insertAssign->execute([$orderOn, $driverId, $truthDate, 1, 'pending']);

    $insertCustomer->execute(['__pack_truth_offroute', 'Truth', 'pack-truth-off@example.test', 'signature']);
    $offRoute = (int)$db->lastInsertId();
    $truthCustomerIds[] = $offRoute;
    $insertOrder->execute([$offRoute, $truthDate]);
    $orderOff = (int)$db->lastInsertId();
    $truthOrderIds[] = $orderOff;
    $insertItem->execute([$orderOff, $productId, 9, 9]);
    $insertAssign->execute([$orderOff, $driverId, $truthDate, 2, 'cancelled']);

    $pageOff = $renderPack($truthDate);
    $assert(substr_count($pageOff['html'], 'pack-chip--offroute') === 1, 'exactly one off-route chip on the product view');
    $assert(strpos($pageOff['html'], '__pack_truth_offroute') !== false, 'off-route store still appears on the pack list');
    $onRoutePos = strpos($pageOff['html'], '__pack_truth_onroute');
    $onRouteChunk = $onRoutePos === false ? '' : substr($pageOff['html'], $onRoutePos, 500);
    $assert($onRouteChunk !== '' && strpos($onRouteChunk, 'pack-chip--offroute') === false, 'on-route store line has no off-route chip');
    $shownUnits = 0;
    if (preg_match_all('/<span class="pack-line__qty">([0-9,]+)<\\/span>/', $pageOff['html'], $qtyMatches)) {
        foreach ($qtyMatches[1] as $qtyText) {
            $shownUnits += (int)str_replace(',', '', $qtyText);
        }
    }
    $assert((int)$pageOff['total_units'] === $shownUnits, 'page total equals the quantities shown on the pack lines');
    $assert((int)$pageOff['total_units'] >= 15, 'page total still includes the off-route 9 with the on-route 6');
    $offRouteLabel = htmlspecialchars(bakery_pack_t('pack_list.not_on_route'), ENT_QUOTES, 'UTF-8');
    $assert(strpos($pageOff['html'], $offRouteLabel) !== false, 'off-route chip uses the localized label');
    $assert(strpos($pageOff['html'], 'pack_list.not_on_route') === false, 'off-route chip does not show the raw language key');
    $assert(strpos($pageOff['html'], htmlspecialchars('Not on today\'s route', ENT_QUOTES, 'UTF-8')) !== false, 'off-route chip falls back to English when the lang key is missing');
    $assert($pageOff['total_units'] !== null, 'pack list render returns the page total_units');

    $sheetForFilter = [
        'count' => 3,
        'late_count' => 0,
        'changes' => [
            ['customer_id' => $onRoute, 'product_id' => $productId, 'pieces_delta' => 2, 'late' => false],
            ['customer_id' => $offRoute, 'product_id' => $productId, 'pieces_delta' => -9, 'late' => false],
            ['customer_id' => $onRoute, 'product_id' => 0, 'pieces_delta' => 0, 'late' => false, 'event_type' => 'portal_delivery_skipped'],
        ],
        'net_by_line' => [],
    ];
    $driverFiltered = bakery_pack_sheet_changes_for_page($sheetForFilter, [$onRoute => true], null);
    $assert((int)$driverFiltered['count'] === 2, 'driver filter keeps the on-page store and its count-only portal skip');
    $assert((int)$driverFiltered['count'] === count($driverFiltered['changes']), 'driver filter count equals the listed changes');
    $bakerFiltered = bakery_pack_sheet_changes_for_page($sheetForFilter, null, [$productId => true]);
    $assert((int)$bakerFiltered['count'] === 3, 'baker product filter keeps count-only portal skip rows');
    $otherProduct = bakery_pack_sheet_changes_for_page($sheetForFilter, null, [($productId + 999) => true]);
    $assert((int)$otherProduct['count'] === 1, 'baker product filter drops other products and keeps the count-only skip');
    $assert((int)$otherProduct['count'] === count($otherProduct['changes']), 'baker filter count equals the listed changes');

    $previousLocale = function_exists('bakery_locale') ? bakery_locale() : 'en';
    if (function_exists('bakery_set_locale')) {
        bakery_set_locale('en', false);
    }
    $assert(
        bakery_pack_t('pack_list.sheet_changes', ['count' => '1', 'late' => '1']) === 'Changes since the sheet: 1 · Late: 1',
        'missing sheet-change key falls back to English'
    );
    $assert(bakery_pack_t('pack_list.sheet_late') === 'Late', 'missing late key falls back to English');
    $assert(bakery_pack_t('pack_list.since_sheet', ['delta' => '+12']) === '+12 since sheet', 'missing since-sheet key falls back to English');
    $assert(bakery_pack_t('pack_list.sheet_change_order') === 'Order change', 'missing order-change key falls back to English');
    $assert(bakery_pack_t('pack_list.sheet_change_day') === 'This delivery day', 'missing delivery-day key falls back to English');
    $bannerEn = bakery_pack_sheet_changes_banner_html([
        'count' => 1,
        'late_count' => 1,
        'changes' => [[
            'pieces_delta' => 0,
            'product_name' => '',
            'customer_name' => '',
            'summary' => 'Portal skip',
            'occurred_at' => '2097-09-17 09:00:00',
            'late' => true,
        ]],
    ]);
    $assert(strpos($bannerEn, 'Changes since the sheet: 1 · Late: 1') !== false, 'banner summary falls back to English');
    $assert(strpos($bannerEn, 'pack_list.sheet_changes') === false, 'banner summary does not show the raw language key');
    $assert(strpos($bannerEn, '>Late<') !== false, 'late chip falls back to English');
    if (function_exists('bakery_set_locale')) {
        bakery_set_locale('es', false);
        $assert(
            bakery_pack_t('pack_list.sheet_changes', ['count' => '2', 'late' => '1']) === 'Cambios desde la hoja: 2 · De último momento: 1',
            'missing sheet-change key falls back to Spanish'
        );
        $assert(bakery_pack_t('pack_list.not_on_route') === 'No está en la ruta de hoy', 'missing off-route key falls back to Spanish');
        $assert(bakery_pack_t('pack_list.sheet_late') === 'De último momento', 'missing late key falls back to Spanish');
        bakery_set_locale($previousLocale, false);
    }

    $wipeTruth();
    $insertCustomer->execute(['__pack_truth_standing_on', 'Truth', 'pack-truth-stand-on@example.test', 'signature']);
    $standOn = (int)$db->lastInsertId();
    $truthCustomerIds[] = $standOn;
    $insertOrder->execute([$standOn, $truthDate]);
    $standOnOrder = (int)$db->lastInsertId();
    $truthOrderIds[] = $standOnOrder;
    $insertItem->execute([$standOnOrder, $productId, 4, 4]);
    $insertAssign->execute([$standOnOrder, $driverId, $truthDate, 1, 'pending']);

    $insertCustomer->execute(['__pack_truth_standing_off', 'Truth', 'pack-truth-stand-off@example.test', 'signature']);
    $standOff = (int)$db->lastInsertId();
    $truthCustomerIds[] = $standOff;
    $insertOrder->execute([$standOff, $truthDate]);
    $standOffOrder = (int)$db->lastInsertId();
    $truthOrderIds[] = $standOffOrder;
    $insertItem->execute([$standOffOrder, $productId, 7, 7]);
    $_SESSION = [
        'user_id' => (int)$db->query("SELECT id FROM users WHERE display_name = 'Danny' ORDER BY id LIMIT 1")->fetchColumn(),
        'user_role_slug' => 'administrator',
        'user_display_name' => 'Danny',
        'user_email' => 'danny@example.test',
    ];
    require_once $root . '/includes/standing_route_analysis.php';
    $standDay = bakery_standing_day_from_date($truthDate);
    bakery_standing_route_save($db, $standOff, $driverId, $standDay);
    $pageStand = $renderPack($truthDate);
    $assert(substr_count($pageStand['html'], 'pack-chip--offroute') === 1, 'standing-route store with no dated stop gets exactly one off-route chip');
    $assert(strpos($pageStand['html'], '__pack_truth_standing_off') !== false, 'standing-route store still appears on the pack list');
    $standShown = 0;
    if (preg_match_all('/<span class="pack-line__qty">([0-9,]+)<\\/span>/', $pageStand['html'], $standQty)) {
        foreach ($standQty[1] as $qtyText) {
            $standShown += (int)str_replace(',', '', $qtyText);
        }
    }
    $assert((int)$pageStand['total_units'] === $standShown, 'standing off-route page total equals the quantities shown');
    $assert((int)$pageStand['total_units'] >= 11, 'standing off-route pieces still count: 4 + 7');
    bakery_standing_route_save($db, $standOff, 0, $standDay);

    $makeLines = static function (int $count) use (
        $db,
        $truthDate,
        $productId,
        $driverId,
        $insertCustomer,
        $insertOrder,
        $insertItem,
        $insertAssign,
        &$truthCustomerIds,
        &$truthOrderIds
    ): void {
        for ($i = 0; $i < $count; $i++) {
            $insertCustomer->execute(['__pack_truth_n' . $count . '_' . $i, 'Truth', 'pack-truth-' . $count . '-' . $i . '@example.test', 'signature']);
            $cid = (int)$db->lastInsertId();
            $truthCustomerIds[] = $cid;
            $insertOrder->execute([$cid, $truthDate]);
            $oid = (int)$db->lastInsertId();
            $truthOrderIds[] = $oid;
            $insertItem->execute([$oid, $productId, 2, 2]);
            $insertAssign->execute([$oid, $driverId, $truthDate, 10 + $i, 'pending']);
        }
    };

    $wipeTruth();
    $makeLines(10);
    $renderPack($truthDate);
    $ten = $renderPack($truthDate);
    $wipeTruth();
    $makeLines(40);
    $renderPack($truthDate);
    $forty = $renderPack($truthDate);
    $assert($ten['statements'] > 0 && $forty['statements'] > 0, 'pack list statement counts were measured');
    $assert(
        $ten['statements'] === $forty['statements'],
        'pack list statement count stays ' . $ten['statements'] . ' with 10 lines and ' . $forty['statements'] . ' with 40 lines'
    );
    $assert($forty['bytes'] > $ten['bytes'], '40-line pack list HTML is larger than the 10-line page');
    $assert(substr_count($ten['html'], 'data-check-key=') >= 10, '10-line fixture renders at least 10 pack lines');
    $assert(substr_count($forty['html'], 'data-check-key=') >= 40, '40-line fixture renders at least 40 pack lines');
    echo 'PACK_LIST_STATEMENTS_10=' . $ten['statements'] . ' BYTES_10=' . $ten['bytes'] . "\n";
    echo 'PACK_LIST_STATEMENTS_40=' . $forty['statements'] . ' BYTES_40=' . $forty['bytes'] . "\n";
} finally {
    $wipeTruth();
}

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
