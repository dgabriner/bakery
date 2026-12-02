<?php
/**
 * Planning Console: contract checks with no DB (A) and DB checks on bakerysf_test (B).
 * Usage: php tests/run_planning_console_tests.php
 *
 * Checks that depend on files owned by the UI loop (the page, the JS, the
 * lang block, nav and the return key) print SKIP until those files carry the
 * Planning Console, then assert in full.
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
bakery_reset_isolated_test_db($root);

/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
$GLOBALS['db'] = $db;
require_once $root . '/includes/planning_console.php';

$_SESSION['user_id'] = 1;
$_SESSION['user_email'] = 'planning-console@example.test';
$_SESSION['user_display_name'] = 'Planning Console';
$_SESSION['user_role_slug'] = 'administrator';

$skips = [];
$skip = static function (string $msg) use (&$skips): void {
    $skips[] = $msg;
    echo "SKIP  $msg\n";
};

$th = bakery_planning_thresholds();
$T0 = '2026-12-01'; // Tuesday

/* =====================================================================
 * A. Contract checks (no DB access)
 * ===================================================================== */

echo "\n=== A1 parse_request ===\n";
$r = bakery_planning_parse_request([], $T0);
assert_eq($T0, $r['date'], 'default date is today');
assert_eq('next', $r['span'], 'default span next');
assert_eq('matrix', $r['view'], 'default view matrix');
assert_eq('', $r['part'], 'default part empty');
foreach (['2026-02-30', 'junk', '2026-1-05', '2027-12-01', '2026-05-01', ['x']] as $bad) {
    $r = bakery_planning_parse_request(['date' => $bad, 'on' => $bad], $T0);
    assert_eq($T0, $r['date'], 'bad or out-of-clamp date falls back to today: ' . json_encode($bad));
    assert_eq('', $r['on'], 'bad on is empty: ' . json_encode($bad));
}
$r = bakery_planning_parse_request(['date' => '2026-11-20', 'on' => '2026-11-21'], $T0);
assert_eq('2026-11-20', $r['date'], 'valid date in clamp kept');
assert_eq('2026-11-21', $r['on'], 'valid on kept');
assert_eq('2026-06-04', bakery_planning_parse_request(['date' => '2026-06-04'], $T0)['date'], 'today-180 is inside the clamp');
assert_eq($T0, bakery_planning_parse_request(['date' => '2026-06-03'], $T0)['date'], 'today-181 is outside the clamp');
assert_eq('2027-01-30', bakery_planning_parse_request(['date' => '2027-01-30'], $T0)['date'], 'today+60 is inside the clamp');
$r = bakery_planning_parse_request(['span' => 'last', 'view' => 'zones', 'part' => 'carry', 'state' => 'carry', 'driver' => '3', 'customer_id' => '12'], $T0);
assert_true($r['span'] === 'last' && $r['view'] === 'zones' && $r['part'] === 'carry' && $r['state'] === 'carry', 'span, view, part and state allowlists accept known values');
assert_true($r['driver_id'] === 3 && $r['customer_id'] === 12, 'driver and customer ids parse as ints');
$r = bakery_planning_parse_request(['span' => 'all', 'view' => 'grid', 'part' => 'evil', 'state' => 'nope', 'driver' => '-1', 'customer_id' => 'x'], $T0);
assert_true($r['span'] === 'next' && $r['view'] === 'matrix' && $r['part'] === '' && $r['state'] === '' && $r['driver_id'] === 0 && $r['customer_id'] === 0, 'unknown span, view, part, state and ids fall back');
assert_eq('drawer', bakery_planning_parse_request(['part' => 'drawer'], $T0)['part'], 'part drawer allowed');
assert_eq('Mission', bakery_planning_parse_request(['zone' => 'mission'], $T0, ['Mission', 'Centro'])['zone'], 'zone matched against the catalog');
assert_eq('', bakery_planning_parse_request(['zone' => 'Nowhere'], $T0, ['Mission'])['zone'], 'unknown zone dropped');
assert_eq('__none', bakery_planning_parse_request(['zone' => '__none'], $T0, ['Mission'])['zone'], '__none zone allowed');

echo "\n=== A2 window ===\n";
$w = bakery_planning_window($T0, 'next', $T0);
assert_eq(bakery_planning_date_range('2026-12-01', '2026-12-07'), $w['matrix_dates'], 'span next is D..D+6');
$wl = bakery_planning_window($T0, 'last', $T0);
assert_eq(bakery_planning_date_range('2026-11-24', '2026-11-30'), $wl['matrix_dates'], 'span last is D-7..D-1');
assert_true($w['strip_from'] === '2026-11-24' && $w['strip_to'] === '2026-12-07' && count($w['strip_dates']) === 14, 'strip is D-7..D+6');
assert_true($w['model_from'] === '2026-09-08' && $w['model_to'] === '2026-12-07', 'model is D-84..D+6');
assert_true($w['photo_from'] === '2026-10-06' && $w['photo_to'] === $T0, 'photos are D-56..D');
assert_eq('2026-12-07', $w['horizon_end'], 'horizon_end is today+6');

echo "\n=== A3 under-recorded and typical ===\n";
assert_true(bakery_planning_is_under_recorded(79, 100, 0.8), '79 of 100 is under-recorded');
assert_true(!bakery_planning_is_under_recorded(80, 100, 0.8), '80 of 100 is not under-recorded');
assert_true(!bakery_planning_is_under_recorded(0, 0, 0.8), 'no standing customers is never under-recorded');
$flips = 0;
$prev = null;
for ($n = 0; $n <= 120; $n++) {
    $cur = bakery_planning_is_under_recorded($n, 100, 0.8);
    if ($prev !== null && $cur !== $prev) {
        $flips++;
    }
    $prev = $cur;
}
assert_eq(1, $flips, 'the 0.8 rule flips exactly once');
$mkAgg = static function (int $ordersNc, int $pcs, bool $under = false): array {
    return ['orders_nc' => $ordersNc, 'orders_nc_pcs' => $ordersNc, 'pcs' => $pcs, 'stops_nc' => $ordersNc, 'ordered_value' => $pcs * 2.0, 'under_recorded' => $under];
};
$series = [];
$tuesdays = [];
for ($k = 1; $k <= 11; $k++) {
    $tuesdays[] = bakery_planning_add_days($T0, -7 * $k);
}
// Most recent first: k=1 no orders, k=2 under-recorded, k=3..11 clean with pcs 100*k.
foreach ($tuesdays as $i => $d) {
    $k = $i + 1;
    if ($k === 1) {
        $series[$d] = $mkAgg(0, 0);
    } elseif ($k === 2) {
        $series[$d] = $mkAgg(2, 5000, true);
    } else {
        $series[$d] = $mkAgg(10, 100 * $k);
    }
}
// Two clean Wednesdays only.
$series['2026-11-25'] = $mkAgg(10, 400);
$series['2026-11-18'] = $mkAgg(10, 600);
$typ = bakery_planning_typical($series, [2 => 10, 3 => 10], $T0, $th, $T0);
assert_eq(8, $typ[2]['n_used'], 'typical uses at most 8 clean dates');
assert_true(!in_array($tuesdays[0], $typ[2]['dates'], true), 'a date with no orders is excluded');
assert_true(!in_array($tuesdays[1], $typ[2]['dates'], true), 'an under-recorded date is excluded');
assert_eq(array_slice($tuesdays, 2, 8), $typ[2]['dates'], 'typical takes the 8 most recent clean dates');
assert_eq(650.0, $typ[2]['pcs'], 'typical pcs is the median of the 8 clean dates (300..1000)');
assert_true($typ[3]['thin'] && $typ[3]['pcs'] === null && $typ[3]['n_used'] === 2, 'thin when fewer than 3 clean dates; no number');

echo "\n=== A4 cell precedence ===\n";
$today = $T0;
$tomorrow = '2026-12-02';
$baseIn = [
    'customer' => ['id' => 9, 'name' => 'Fixture', 'is_active' => 1],
    'date' => $tomorrow,
    'today' => $today,
    'horizon_end' => '2026-12-07',
    'standing_qty' => [1 => 10],
    'standing_route_driver' => 4,
    'order' => null,
    'lines' => [],
    'absence' => [],
    'photo_day' => null,
    'drivers' => [4 => ['name' => 'Marcos'], 1 => ['name' => 'Sergio']],
];
$mkOrder = static function (array $o = []): array {
    return array_merge([
        'id' => 501, 'customer_id' => 9, 'order_date' => '2026-12-02', 'status' => 'pending', 'standing_fill_blocked' => 0,
        'total_amount' => 20.0, 'delivery_order_total' => null, 'delivery_confirmed_at' => null, 'delivered_pieces' => null,
        'credits_taken_back' => null, 'amount_collected' => null, 'assignment_id' => 801, 'driver_id' => 4,
        'delivery_status' => 'pending', 'route_order' => null, 'pcs' => 10, 'ordered_value' => 20.0, 'n_lines' => 1,
        'unpriced_lines' => 0, 'est_lines' => 0, 'dlv_lines' => 0, 'carry_id' => null, 'carry_source_date' => null,
        'carry_backdated' => false, 'carry_chained' => false, 'removal_id' => null, 'removed_by_user_id' => null,
        'removed_by_name' => null, 'removed_by_bot' => false,
    ], $o);
};
$line = static function (int $pid, int $qty, float $price = 2.0): array {
    return ['product_id' => $pid, 'quantity' => $qty, 'unit_price' => $price, 'line_total' => $qty * $price];
};
$cellOf = static function (array $over) use ($baseIn): array {
    return bakery_planning_cell(array_merge($baseIn, $over));
};

$c = $cellOf(['customer' => ['id' => 9, 'name' => 'Fixture', 'is_active' => 0]]);
assert_eq('inactive', $c['state'], 'inactive customer on a date >= today is inactive');
$c = $cellOf(['absence' => ['skip' => true]]);
assert_eq('skipped', $c['state'], 'a skip row gives skipped');
$c = $cellOf(['absence' => ['range' => true]]);
assert_eq('skipped', $c['state'], 'a range pause with no order gives skipped');
assert_true($c['paused'] && strpos(bakery_planning_state_text($c), bakery_t('planning_console.state_paused')) !== false, 'a paused skip says paused');
$c = $cellOf(['order' => $mkOrder(['standing_fill_blocked' => 1, 'pcs' => 0]), 'lines' => [$line(1, 0)]]);
assert_eq('skipped', $c['state'], 'dated 0 with fill_blocked gives skipped');
assert_true($c['dated_pcs'] === 0 && $c['eff_qty'] === 0, 'fill_blocked 0 does not fall back to standing pieces');
$c = $cellOf(['order' => $mkOrder(['assignment_id' => null, 'driver_id' => null, 'delivery_status' => null, 'removal_id' => 3, 'removed_by_name' => 'Ana']), 'lines' => [$line(1, 10)]]);
assert_eq('removed_open', $c['state'], 'removed_open beats unrouted');
assert_eq('Ana', $c['removal']['by_name'], 'removal by name kept');
$c = $cellOf(['order' => $mkOrder(['carry_id' => 7, 'carry_source_date' => '2026-12-01', 'pcs' => 8]), 'lines' => [$line(1, 8)]]);
assert_eq('carry', $c['state'], 'carry beats changed');
assert_eq('lock_carry', $c['lock'], 'a carry target is locked');
assert_true(!$c['editable'], 'a carry target is never editable');
$c = $cellOf(['order' => $mkOrder(['assignment_id' => null, 'driver_id' => null, 'delivery_status' => null]), 'lines' => [$line(1, 10)]]);
assert_eq('unrouted', $c['state'], 'dated order with pieces and no assignment is unrouted');
assert_true($c['driver_id'] === null && $c['ghost_driver_id'] === 4, 'standing driver shows as a ghost, dated beats standing');
$c = $cellOf(['standing_route_driver' => null]);
assert_eq('unrouted', $c['state'], 'standing pieces with no route and no order is unrouted');
$c = $cellOf([]);
assert_eq('missing', $c['state'], 'no dated order inside the horizon is missing');
assert_true($c['driver_id'] === 4, 'no order uses the standing driver');
$c = $cellOf(['date' => '2026-12-10']);
assert_eq('forecast', $c['state'], 'beyond the horizon is forecast');
assert_true(strpos(bakery_planning_render_cell($c), '$') === false, 'a forecast cell shows no money');
$c = $cellOf(['date' => '2026-11-30']);
assert_eq('not_recorded', $c['state'], 'a past date with no order is not_recorded');
assert_true($c['dated_pcs'] === null, 'not_recorded has no dated pieces, not 0');
$html = bakery_planning_render_cell($c);
assert_true(strpos($html, bakery_planning_h(bakery_t('route_health.not_recorded'))) !== false && strpos($html, '>0<') === false, 'not_recorded renders the not recorded text, never 0');
assert_true(strpos($html, 'pc-cell--not_recorded') !== false && strpos($html, 'pc-cell--matches') === false, 'not_recorded is never the matches (green) class');
$changedIn = array_merge($baseIn, ['order' => $mkOrder(['pcs' => 8]), 'lines' => [$line(1, 8)]]);
$c = bakery_planning_cell($changedIn);
assert_eq('changed', $c['state'], 'dated 8 vs standing 10 is changed');
$expectC = bakery_demand_review_empty_customer(['customer_id' => 9, 'customer_name' => 'Fixture', 'zone' => '', 'zone_label' => '']);
$expectC['has_standing'] = true;
$expectC['has_daily'] = true;
$expectC['standing_fill_blocked'] = 0;
$expectC['paused'] = false;
$expectC['customer_skipped'] = false;
$expectC['on_standing_route'] = true;
$expectC['special_units'] = 0;
$expectC['line_map'] = [1 => ['standing_qty' => 10, 'daily_qty' => 8, 'unit_price' => 2.0, 'line_total' => 16.0]];
assert_eq(bakery_demand_review_classify_customer($expectC), $c['base'], 'base equals bakery_demand_review_classify_customer on the same input');
$c = $cellOf(['standing_qty' => [], 'order' => $mkOrder(['pcs' => 5]), 'lines' => [$line(2, 5)]]);
assert_eq('one_off', $c['state'], 'dated order with no standing is one_off');
$c = $cellOf(['standing_qty' => []]);
assert_eq('route_empty', $c['state'], 'standing route with no pieces and no order is route_empty');
$c = $cellOf(['standing_qty' => [], 'standing_route_driver' => null]);
assert_eq('none', $c['state'], 'nothing standing, no route and no order is none, never matches');
$c = $cellOf(['standing_qty' => [], 'standing_route_driver' => null, 'order' => $mkOrder(['assignment_id' => null, 'driver_id' => null, 'pcs' => 0]), 'lines' => [$line(2, 0)]]);
assert_eq('empty', $c['state'], 'an empty order with no driver is empty');
$c = $cellOf(['order' => $mkOrder(), 'lines' => [$line(1, 10)]]);
assert_eq('matches', $c['state'], 'same as standing with a driver is matches');
assert_true($c['outcome'] === null, 'a future cell has no outcome');
$c = $cellOf(['absence' => ['week' => true], 'order' => $mkOrder(), 'lines' => [$line(1, 10)]]);
assert_eq('matches', $c['state'], 'paused with a dated order still shows the dated order');
$pastIn = ['date' => '2026-11-30', 'order' => $mkOrder(['order_date' => '2026-11-30']), 'lines' => [$line(1, 10)]];
$c = $cellOf($pastIn);
assert_eq('not_recorded', $c['state'], 'a past pending assignment is not_recorded, never matches');
assert_eq('not_recorded', $c['outcome'], 'its outcome is not_recorded, never delivered');
$c = $cellOf($pastIn + ['photo_day' => ['n' => 1, 'n_after' => 0, 'n_before' => 1, 'n_pod' => 0]]);
assert_eq('arrived_not_closed', $c['outcome'], 'an arrival photo without close-out is arrived_not_closed');
assert_eq('route_summary.status_arrived_not_closed', $c['visit_key'], 'visit key from route_summary');
$c = $cellOf(array_merge($pastIn, ['order' => $mkOrder(['order_date' => '2026-11-30', 'delivery_status' => 'delivered'])]));
assert_true($c['outcome'] === 'delivered' && $c['state'] === 'matches', 'a delivered past stop keeps its state with the delivered outcome');
$html = bakery_planning_render_cell($c);
assert_true(strpos($html, 'pc-cell--matches') === false && strpos($html, 'pc-cell--delivered') !== false && strpos($html, 'data-state="matches"') !== false, 'a past matches cell is never drawn with the green matches class');
assert_true(strpos(bakery_planning_render_cell($cellOf(['order' => $mkOrder(), 'lines' => [$line(1, 10)]])), 'pc-cell--matches') !== false, 'a future matches cell keeps the matches class');
$c = $cellOf(array_merge($pastIn, ['order' => $mkOrder(['order_date' => '2026-11-30', 'delivery_confirmed_at' => '2026-11-30 10:00:00'])]));
assert_eq('delivered', $c['outcome'], 'a confirmed past stop is delivered');
$c = $cellOf(array_merge($pastIn, ['order' => $mkOrder(['order_date' => '2026-11-30', 'delivery_status' => 'failed'])]));
assert_true($c['outcome'] === 'failed' && $c['attention'], 'a failed stop is failed and needs attention');
foreach (['in_transit', 'rescheduled'] as $st) {
    $c = $cellOf(array_merge($pastIn, ['order' => $mkOrder(['order_date' => '2026-11-30', 'delivery_status' => $st])]));
    assert_eq('not_recorded', $c['state'], "past $st is not_recorded");
}

echo "\n=== A5 lock ===\n";
$cust = ['is_active' => 1];
assert_eq('lock_past', bakery_planning_lock(['date' => '2026-11-30'], $cust, $T0), 'past locks');
assert_eq('lock_today', bakery_planning_lock(['date' => $T0], $cust, $T0), 'today locks');
assert_eq('lock_inactive', bakery_planning_lock(['date' => $tomorrow], ['is_active' => 0], $T0), 'inactive locks');
assert_eq('lock_carry', bakery_planning_lock(['date' => $tomorrow, 'carry_id' => 3], $cust, $T0), 'carry locks');
assert_eq('lock_skipped', bakery_planning_lock(['date' => $tomorrow, 'skip' => true], $cust, $T0), 'skipped locks');
assert_eq('lock_paused', bakery_planning_lock(['date' => $tomorrow, 'paused' => true], $cust, $T0), 'paused locks');
foreach (['in_production', 'ready', 'out_for_delivery', 'delivered', 'invoiced'] as $st) {
    assert_eq('lock_advanced', bakery_planning_lock(['date' => $tomorrow, 'order_id' => 1, 'order_status' => $st, 'assignment_status' => 'pending'], $cust, $T0), "order status $st locks as advanced");
}
foreach (['in_transit', 'delivered', 'failed'] as $st) {
    assert_eq('lock_advanced', bakery_planning_lock(['date' => $tomorrow, 'order_id' => 1, 'order_status' => 'pending', 'assignment_status' => $st], $cust, $T0), "assignment status $st locks as advanced");
}
assert_eq(null, bakery_planning_lock(['date' => $tomorrow, 'order_id' => 1, 'order_status' => 'pending', 'assignment_status' => 'pending'], $cust, $T0), 'tomorrow with a pending order is editable');
$c = $cellOf([]);
assert_true($c['editable'] && $c['lock'] === null, 'tomorrow missing cell is editable');

echo "\n=== A6 money ===\n";
$o = $mkOrder(['ordered_value' => 12.5, 'n_lines' => 2, 'total_amount' => 99.0]);
$money = bakery_planning_money($o, true);
assert_true($money['ordered'] === 12.5 && $money['confirmed'] === null && $money['cash'] === null, 'ordered is the stored line value; unconfirmed has no confirmed value');
$money = bakery_planning_money($mkOrder(['delivery_confirmed_at' => '2026-11-30 09:00:00', 'delivery_order_total' => 11.0, 'amount_collected' => 11.0]), true);
assert_true($money['confirmed'] === 11.0 && $money['cash'] === 11.0, 'confirmed uses delivery_order_total');
$money = bakery_planning_money($mkOrder(['delivery_confirmed_at' => '2026-11-30 09:00:00', 'delivery_order_total' => null, 'total_amount' => 7.5]), true);
assert_eq(7.5, $money['confirmed'], 'confirmed falls back to total_amount');
assert_eq(null, bakery_planning_money($mkOrder(['n_lines' => 0]), true)['ordered'], 'an order with no lines has no ordered value');
$s = bakery_planning_series([$mkOrder(['order_date' => '2026-11-30', 'ordered_value' => 20.0, 'pcs' => 10])], ['2026-11-30', $T0], ['pcs' => [], 'active' => [], 'customers_by_dow' => []], [], $T0, '2026-12-07');
assert_true($s['2026-11-30']['ordered_value'] === 20.0 && $s['2026-11-30']['confirmed_value'] === 0.0, 'series sums stored values');
assert_true($s[$T0]['confirmed_value'] === null && $s[$T0]['ordered_value'] === null && $s[$T0]['closed_nc'] === null, 'today and later have no confirmed value or closed count');

echo "\n=== A7 row summary and sparkline ===\n";
$D7 = $T0;
$orders = [];
for ($k = 0; $k < 8; $k++) {
    $d = bakery_planning_add_days($D7, -7 * $k - 1); // Mondays
    $orders[$d] = $mkOrder(['order_date' => $d, 'pcs' => 50, 'delivered_pieces' => $k < 3 ? 45 : null, 'credits_taken_back' => $k < 3 ? 5 : null, 'delivery_confirmed_at' => $k < 3 ? $d . ' 10:00:00' : null]);
}
$under = [bakery_planning_add_days($D7, -7 * 4 - 1) => true, bakery_planning_add_days($D7, -7 * 5 - 1) => true];
$sum = bakery_planning_row_summary($orders, [], $under, [1 => 50], [], $D7, $th, false, $T0);
assert_true($sum['buckets'][4]['hatched'] && $sum['buckets'][4]['ordered'] === null && $sum['buckets'][4]['kept'] === null, 'a hatched bucket is null, never 0');
assert_true(!$sum['buckets'][0]['hatched'] && $sum['buckets'][0]['ordered'] === 50 && $sum['buckets'][0]['kept'] === 40, 'clean bucket ordered and kept');
assert_true($sum['buckets'][3]['kept'] === null, 'a bucket with no confirmed stop has no kept value, not 0');
assert_eq(50.0, $sum['typical_week'], 'typical_week is the median of clean buckets');
assert_true($sum['kept_n'] === 3 && $sum['kept_pct'] === null, 'kept_pct is null when n < 4');
$svg = bakery_planning_sparkline_svg($sum['buckets']);
assert_true(substr_count($svg, 'pc-spark__na') === 2, 'sparkline marks the 2 hatched weeks');
assert_true(preg_match('/<rect class="pc-spark__na"[^>]*height="22"/', $svg) === 1 && strpos($svg, 'height="0"') === false, 'hatched weeks are full height and no bar is height 0');
$sumThin = bakery_planning_row_summary($orders, [], array_fill_keys(array_map(static function ($k) use ($D7) {
    return bakery_planning_add_days($D7, -7 * $k - 1);
}, range(0, 5)), true), [1 => 50], [], $D7, $th, false, $T0);
assert_eq(null, $sumThin['typical_week'], 'typical_week is null with fewer than 3 clean buckets');
$orders4 = $orders;
$d4 = bakery_planning_add_days($D7, -7 * 3 - 1);
$orders4[$d4] = $mkOrder(['order_date' => $d4, 'pcs' => 50, 'delivered_pieces' => 50, 'credits_taken_back' => 10, 'delivery_confirmed_at' => $d4 . ' 10:00:00']);
$sum4 = bakery_planning_row_summary($orders4, [], [], [1 => 50], [], $D7, $th, true, $T0);
// kept = 3 x (45 - 5) + (50 - 10) = 160 of 200 ordered; returns = 25 of 185 delivered.
assert_true($sum4['kept_n'] === 4 && $sum4['kept_pct'] === 80 && $sum4['returns_pct'] === 14, 'kept and returns over 4 closed stops (' . json_encode([$sum4['kept_n'], $sum4['kept_pct'], $sum4['returns_pct']]) . ')');
assert_true($sum4['partial'] === true, 'partial passes through');
$sumOnDemand = bakery_planning_row_summary($orders, [], [bakery_planning_add_days($D7, -3) => true], [], [], $D7, $th, false, $T0);
assert_true($sumOnDemand['buckets'][0]['hatched'], 'an on-demand customer is hatched on any under-recorded date');
$sumStanding = bakery_planning_row_summary($orders, [], [bakery_planning_add_days($D7, -3) => true], [1 => 50], [], $D7, $th, false, $T0);
assert_true(!$sumStanding['buckets'][0]['hatched'], 'a standing customer is hatched only on its own standing weekdays');
$carryOrders = $orders;
$carryOrders[bakery_planning_add_days($D7, -2)] = $mkOrder(['order_date' => bakery_planning_add_days($D7, -2), 'pcs' => 999, 'carry_id' => 5]);
$sumCarry = bakery_planning_row_summary($carryOrders, [], [], [1 => 50], [], $D7, $th, false, $T0);
assert_eq(50, $sumCarry['buckets'][0]['ordered'], 'carry pieces never enter the week total');

echo "\n=== A8 rule edges ===\n";
assert_eq('medium', bakery_planning_closeout_severity(100, 39, $th), 'R1: 39% of 100 flags');
assert_eq(null, bakery_planning_closeout_severity(100, 40, $th), 'R1: 40% of 100 does not flag');
assert_eq('medium', bakery_planning_closeout_severity(10, 3, $th), 'R1: 30% of 10 flags');
assert_eq(null, bakery_planning_closeout_severity(10, 4, $th), 'R1: 40% of 10 does not flag');
assert_eq('high', bakery_planning_closeout_severity(10, 0, $th), 'R1: 0 closed is high');
assert_eq(null, bakery_planning_closeout_severity(9, 0, $th), 'R1: 9 stops gives nothing');
assert_true(bakery_planning_trust_applies(79, 100, $th), 'T1: 0.79 shows the banner');
assert_true(!bakery_planning_trust_applies(80, 100, $th), 'T1: 0.80 does not');
assert_true(!bakery_planning_trust_applies(0, 0, $th), 'T1: no stops, no banner');
assert_true(!bakery_planning_lapse_gate([1 => ['stops' => 100, 'closed' => 24]], $th), 'R5 gate: 24% fails');
assert_true(bakery_planning_lapse_gate([1 => ['stops' => 100, 'closed' => 25]], $th), 'R5 gate: 25% passes');
assert_true(!bakery_planning_lapse_gate([1 => ['stops' => 100, 'closed' => 90], 2 => ['stops' => 10, 'closed' => 0]], $th), 'R5 gate: every driver must pass');
assert_true(!bakery_planning_sell_flag(7, 0.10, $th), 'R6: 7 stops gives nothing');
assert_true(bakery_planning_sell_flag(8, 0.59, $th), 'R6: 8 stops at 59% flags');
assert_true(!bakery_planning_sell_flag(8, 0.60, $th), 'R6: 60% does not flag');
assert_eq(15, bakery_planning_sell_suggest([10, 12, 13], $th), 'R6 suggest: ceil(1.1 x 12 / 5) x 5 = 15');
assert_eq(10, bakery_planning_sell_suggest([9, 9], $th), 'R6 suggest rounds up to 5');
assert_true(!bakery_planning_late_flag(5, 5, $th), 'R9: 5 days gives nothing');
assert_true(bakery_planning_late_flag(6, 4, $th), 'R9: 4 of 6 (67%) flags');
assert_true(!bakery_planning_late_flag(100, 59, $th), 'R9: 59% does not flag');
assert_true(bakery_planning_late_flag(100, 60, $th), 'R9: 60% flags');
assert_eq('drop', bakery_planning_gap_kind(4, 0, 0, $th), 'R3a: 4 orders, never routed or confirmed is drop');
assert_eq('route', bakery_planning_gap_kind(3, 0, 0, $th), 'R3a: 3 orders is route');
assert_eq('route', bakery_planning_gap_kind(5, 1, 0, $th), 'R3a: routed once is route');
assert_eq('route', bakery_planning_gap_kind(5, 0, 1, $th), 'R3a: confirmed once is route');
$usualChange = ['status' => 'change', 'reason_key' => 'standing_routes.reason_usual', 'suggest_driver_id' => 1];
assert_true(bakery_planning_usual_flag($usualChange, 10, 4, 1), 'R12: change with reason_usual flags');
assert_true(!bakery_planning_usual_flag($usualChange, 10, 4, 4), 'R12: suppressed when the newest assignment uses the standing driver');
assert_true(!bakery_planning_usual_flag($usualChange, 0, 4, 1), 'R12: needs standing pieces');
assert_true(!bakery_planning_usual_flag(['status' => 'change', 'reason_key' => 'standing_routes.reason_zone'], 10, 4, 1), 'R12: ignores reason_zone');
assert_true(!bakery_planning_usual_flag(['status' => 'fill', 'reason_key' => 'standing_routes.reason_fill'], 10, 4, 1), 'R12: ignores reason_fill');
assert_true(!bakery_planning_usual_flag(['status' => 'add', 'reason_key' => 'standing_routes.reason_usual'], 10, null, 1), 'R12: ignores add');
// R12 through the rule engine with a hand-built model.
$drivers = [1 => ['id' => 1, 'name' => 'Sergio', 'archived' => false], 4 => ['id' => 4, 'name' => 'Marcos', 'archived' => false]];
$mBase = [
    'D' => $T0, 'today' => $T0, 'horizon_end' => '2026-12-07',
    'customers' => [9 => ['id' => 9, 'name' => 'Fixture', 'is_active' => 1, 'has_geo' => true, 'zone_id' => 1, 'deliver_by' => null]],
    'zone_of' => [9 => 'Centro'],
    'drivers' => $drivers,
    'standing' => bakery_planning_index_standing([['customer_id' => 9, 'dow' => 5, 'product_id' => 1, 'quantity' => 10, 'is_active' => 1]], [['id' => 1, 'customer_id' => 9, 'dow' => 5, 'driver_id' => 4, 'route_order' => 1, 'is_active' => 1]]),
    'orders' => [],
    'series' => [],
    'usual' => [9 => [5 => $usualChange + ['usual_visits' => 4]]],
    'photo_days' => [],
    'absence' => [],
    'max_stops' => 15,
    'summaries' => [],
];
$mBase['orders'] = [$mkOrder(['customer_id' => 9, 'order_date' => '2026-11-27', 'driver_id' => 1])];
$ids = array_column(bakery_planning_insights($mBase, $th), 'rule');
assert_true(in_array('R12', $ids, true), 'R12 fires when the newest assignment is the usual driver');
$mBase['orders'][] = $mkOrder(['id' => 502, 'customer_id' => 9, 'order_date' => '2026-12-04', 'driver_id' => 4]);
$ids = array_column(bakery_planning_insights($mBase, $th), 'rule');
assert_true(!in_array('R12', $ids, true), 'R12 is suppressed when the newest (future) assignment already uses the standing driver');
$sev = array_column(bakery_planning_insights($mBase, $th), 'severity');
$sorted = $sev;
usort($sorted, static function ($a, $b) {
    $r = ['high' => 0, 'medium' => 1, 'info' => 2];
    return $r[$a] <=> $r[$b];
});
assert_eq($sorted, $sev, 'insights are ordered high, medium, info');

echo "\n=== A9 holidays ===\n";
$h26 = bakery_planning_holidays(2026);
$h27 = bakery_planning_holidays(2027);
assert_true(isset($h26['2026-11-26']) && $h26['2026-11-26'] === 'thanksgiving', '2026-11-26 is Thanksgiving');
assert_true(isset($h27['2027-11-25']) && $h27['2027-11-25'] === 'thanksgiving', '2027-11-25 is Thanksgiving');
foreach (['2026-12-24', '2026-12-25', '2026-12-31', '2026-01-01', '2026-07-04'] as $d) {
    assert_true(isset($h26[$d]), "$d is in the holiday list");
}

echo "\n=== A10 weekday ===\n";
assert_eq(7, bakery_planning_norm_dow(0), 'standing day 0 maps to 7');
assert_eq(3, bakery_planning_norm_dow(3), 'other days stay');
$idx = bakery_planning_index_standing([
    ['customer_id' => 5, 'dow' => 0, 'product_id' => 1, 'quantity' => 4, 'is_active' => 1],
    ['customer_id' => 5, 'dow' => 7, 'product_id' => 1, 'quantity' => 3, 'is_active' => 1],
], []);
assert_eq(7, $idx['pcs'][5][7] ?? null, 'legacy day 0 and day 7 rows are summed on Sunday');
assert_eq(2, bakery_planning_dow($T0), '2026-12-01 is a Tuesday (2)');

echo "\n=== A11 link builders ===\n";
$B = BASE_URL;
assert_eq($B . 'customer_record.php?customer_id=5&date=2026-12-01&return=planning', bakery_planning_link('hub', ['customer_id' => 5, 'date' => $T0]), 'hub link');
assert_eq($B . 'daily_orders.php?date=2026-12-02&view=edit&review=all&customer=Casa%20Latina&return=planning#order-77', bakery_planning_link('daily_orders', ['date' => $tomorrow, 'view' => 'edit', 'review' => 'all', 'customer' => 'Casa Latina', 'order_id' => 77]), 'daily orders edit link with anchor');
assert_eq($B . 'daily_orders.php?date=2026-12-02&driver_id=4&zone=Mission&return=planning', bakery_planning_link('daily_orders', ['date' => $tomorrow, 'driver_id' => 4, 'zone' => 'Mission']), 'daily orders day form link');
assert_eq($B . 'standing_orders_manager.php?customer_id=5&day=2&full_week=1', bakery_planning_link('som', ['customer_id' => 5, 'day' => 2]), 'SOM always has full_week=1');
assert_eq($B . 'route_summary.php?date=2026-11-30&driver_id=1&filter=pending', bakery_planning_link('route_summary', ['date' => '2026-11-30', 'driver_id' => 1, 'filter' => 'pending']), 'route summary link');
assert_eq($B . 'route_photo_journey.php?date=2026-11-30&driver_id=1', bakery_planning_link('journey', ['date' => '2026-11-30', 'driver_id' => 1]), 'journey link');
assert_eq($B . 'driver_assignment.php?date=2026-12-02&return=planning', bakery_planning_link('driver_assignment', ['date' => $tomorrow]), 'driver assignment link');
assert_eq($B . 'driver_assignment.php?date=2026-12-02&filter=unassigned&return=planning', bakery_planning_link('driver_assignment', ['date' => $tomorrow, 'filter' => 'unassigned']), 'driver assignment unassigned link');
assert_eq($B . 'route_closeout.php?date=2026-11-30&driver_id=1&attention=open&return=planning', bakery_planning_link('closeout', ['date' => '2026-11-30', 'driver_id' => 1, 'attention' => 'open']), 'close-out link');
assert_eq($B . 'standing_routes.php?view=stores', bakery_planning_link('standing_routes', []), 'standing routes link');
assert_eq($B . 'delivery_manager_review.php?view=customers&customer=5', bakery_planning_link('review', ['view' => 'customers', 'customer' => 5]), 'review link');
assert_eq($B . 'customer_invoice.php?daily_order_id=77', bakery_planning_link('invoice', ['daily_order_id' => 77]), 'invoice link');
assert_eq($B . 'billing_center.php?panel=invoices&customer_id=5&return=planning', bakery_planning_link('billing', ['panel' => 'invoices', 'customer_id' => 5]), 'billing link');
assert_eq($B . 'daily_run.php?date=2026-12-01', bakery_planning_link('daily_run', ['date' => $T0]), 'daily run link');
assert_eq($B . 'customers.php?q=Casa&highlight=5', bakery_planning_link('customers', ['q' => 'Casa', 'highlight' => 5]), 'customers link');
assert_eq($B . 'zones.php', bakery_planning_link('zones', []), 'zones link');
assert_eq($B . 'driver_photo.php?id=9&size=thumb', bakery_planning_link('photo', ['id' => 9, 'size' => 'thumb']), 'photo link');
assert_eq('', bakery_planning_link('reprice', ['x' => 1]), 'unknown target gives nothing');
assert_eq($B . 'zones.php', bakery_planning_link('zones', ['evil' => 'x']), 'unknown params are dropped');
$withReturn = [];
foreach (array_keys(bakery_planning_link_targets()) as $target) {
    $href = bakery_planning_link($target, ['date' => $T0, 'customer_id' => 5, 'driver_id' => 1, 'id' => 2, 'daily_order_id' => 3]);
    if (strpos($href, 'return=planning') !== false) {
        $withReturn[] = $target;
    }
}
sort($withReturn);
assert_eq(['billing', 'closeout', 'daily_orders', 'driver_assignment', 'hub'], $withReturn, 'return=planning only on the 5 targets that honor it');
$retiredSrc = (string)file_get_contents($root . '/tests/run_retired_pages_tests.php');
preg_match_all("/'([a-z_]+\\.php)' => '[a-z_]+\\.php'/", $retiredSrc, $rm);
$retiredPages = array_values(array_unique($rm[1]));
assert_true(count($retiredPages) >= 5, 'retired page list read from run_retired_pages_tests');
$targetPaths = array_column(bakery_planning_link_targets(), 'path');
foreach ($retiredPages as $page) {
    assert_true(!in_array($page, $targetPaths, true), "no link target is retired $page");
}

echo "\n=== A12 source scan ===\n";
$forbidden = ['reprice_order_from_catalog', 'clear_day', 'apply_suggested', 'update_quantity', 'add_item', 'generate_', 'bulk_save',
    'copy_orders', 'bakery_ensure_', 'bakery_fill_demand_horizon', 'bakery_daily_run_build', 'bakery_demand_review_build',
    'bakery_billing_store_credit_product_id', 'new PhotoHandler', 'bakery_get_drivers(', 'bakery_customer_delivery_state(',
    'bakery_standing_route_store_analysis(', 'products.price', 'p.price', 'INSERT ', 'UPDATE ', 'DELETE '];
$sources = ['includes/planning_console.php' => true, 'planning_console.php' => false, 'includes/planning_console.js' => false];
foreach ($sources as $file => $required) {
    $src = @file_get_contents($root . '/' . $file);
    if ($src === false) {
        if ($required) {
            assert_true(false, "$file exists");
        } else {
            $skip("$file not built yet (UI loop); source scan skipped for it");
        }
        continue;
    }
    foreach ($forbidden as $token) {
        assert_true(strpos($src, $token) === false, "$file has no $token");
    }
}
$inc = (string)file_get_contents($root . '/includes/planning_console.php');
assert_true(strpos($inc, 'bakery_sfb_ops_origin_clause') !== false, 'include applies bakery_sfb_ops_origin_clause');
assert_true(strpos($inc, 'bakery_customer_zone_join_sql') !== false, 'include uses bakery_customer_zone_join_sql');
assert_true(strpos($inc, "require_once __DIR__ . '/pan_carry.php'") !== false && strpos($inc, "require_once __DIR__ . '/pan_carry.php'") > strpos($inc, 'function bakery_planning_carry_exposure'), 'pan_carry.php is required only inside the carry exposure');
preg_match_all("/'action' => '([a-z_]+)'/", $inc, $am);
preg_match_all("/\\\$make\\('([a-z_]+)'/", $inc, $mm);
$actionNames = array_values(array_unique(array_merge($am[1], $mm[1])));
sort($actionNames);
$allowedActions = ['apply_standing_to_dated', 'create_dated_order', 'save_order', 'save_route', 'set_dated_quantity', 'skip_dated_day', 'undo_skip_dated_day'];
assert_true(array_diff($actionNames, $allowedActions) === [], 'include builds only the 7 allowlisted actions: ' . implode(',', $actionNames));
$js = @file_get_contents($root . '/includes/planning_console.js');
if ($js !== false) {
    preg_match_all('/\b(set_dated_quantity|apply_standing_to_dated|create_dated_order|skip_dated_day|undo_skip_dated_day|save_order|save_route)\b/', $js, $jm);
    assert_eq($allowedActions, array_values(array_unique((function ($a) { sort($a); return $a; })($jm[1]))), 'JS action map is exactly the 7 actions');
    assert_true(preg_match('/https?:\/\//', $js) !== 1 && strpos($js, '.php') === false, 'JS has no literal URLs; only the bootstrap urls');
    assert_true(strpos($js, 'driver_assignment') === false, 'JS never posts to driver_assignment.php');
} else {
    $skip('includes/planning_console.js not built yet; JS action map check skipped');
}

echo "\n=== A13 i18n ===\n";
$en = require $root . '/lang/en.php';
$es = require $root . '/lang/es.php';
preg_match_all("/'((?:planning_console|page|nav\\.item|nav\\.item_desc)\\.[a-z0-9_.]+)'/", $inc, $km);
$usedKeys = array_values(array_unique(array_filter($km[1], static function ($k) {
    return strpos($k, 'planning_console.') === 0 && !preg_match('/\.(php|js|css)$/', $k);
})));
foreach (['page.planning_console', 'nav.item.planning_console', 'nav.item_desc.planning_console',
    'planning_console.saving', 'planning_console.saved', 'planning_console.save_failed', 'planning_console.session_expired',
    'planning_console.network_error', 'planning_console.loading', 'planning_console.row_stale'] as $k) {
    $usedKeys[] = $k;
}
foreach (['planning_console.php', 'includes/planning_console.js'] as $file) {
    $src = @file_get_contents($root . '/' . $file);
    if ($src !== false) {
        preg_match_all("/'(planning_console\\.[a-z0-9_]+)'/", $src, $pm);
        foreach ($pm[1] as $k) {
            if (!preg_match('/\.(php|js|css)$/', $k)) {
                $usedKeys[] = $k;
            }
        }
    }
}
$usedKeys = array_values(array_unique($usedKeys));
$reused = ['common.today', 'common.close', 'route_health.not_recorded', 'route_summary.status_arrived_not_closed', 'route_summary.status_pending',
    'route_summary.status_delivered', 'route_summary.status_failed', 'standing_routes.reason_usual'];
foreach ($reused as $k) {
    assert_true(isset($en[$k]) && isset($es[$k]), "reused key $k exists in both languages");
}
if (!isset($en['page.planning_console'])) {
    $skip('lang block for planning_console not appended yet (UI loop); ' . count($usedKeys) . ' keys pending');
} else {
    $placeholders = static function (string $s): array {
        preg_match_all('/:([a-z_]+)/', $s, $pm);
        $p = array_values(array_unique($pm[1]));
        sort($p);
        return $p;
    };
    foreach ($usedKeys as $k) {
        $ok = isset($en[$k]) && isset($es[$k]);
        assert_true($ok, "key $k exists in en and es");
        if ($ok) {
            assert_eq($placeholders($en[$k]), $placeholders($es[$k]), "placeholders match for $k");
        }
    }
    foreach ([$en, $es] as $i => $cat) {
        foreach ($cat as $k => $v) {
            if (strpos((string)$k, 'planning_console') === false) {
                continue;
            }
            assert_true(preg_match('/\x{2013}|\x{2014}/u', (string)$v) !== 1, ($i === 0 ? 'en ' : 'es ') . "$k has no en or em dash");
            $ph = $placeholders((string)$v);
            $prefix = false;
            foreach ($ph as $a) {
                foreach ($ph as $b) {
                    if ($a !== $b && strpos($b, $a) === 0) {
                        $prefix = true;
                    }
                }
            }
            assert_true(!$prefix, ($i === 0 ? 'en ' : 'es ') . "$k has no placeholder that prefixes another");
        }
    }
    $enKeys = array_keys($en);
    $lastNonUx = null;
    $firstUx = null;
    foreach ($enKeys as $pos => $k) {
        if (strpos($k, 'ux.') === 0 && $firstUx === null) {
            $firstUx = $pos;
        }
    }
    $pcPositions = array_keys(array_filter($enKeys, static function ($k) {
        return strpos($k, 'planning_console.') === 0;
    }));
    assert_true($firstUx === null || ($pcPositions !== [] && max($pcPositions) < $firstUx), 'planning_console keys sit before the ux.* block');
}

echo "\n=== A14 navigation and return key ===\n";
require_once $root . '/includes/navigation_catalog.php';
$navSrc = (string)file_get_contents($root . '/includes/nav.php');
if (strpos((string)file_get_contents($root . '/includes/navigation_catalog.php'), "'planning_console.php'") === false) {
    $skip('navigation catalog entry not added yet (UI loop)');
} else {
    assert_eq(['administrator', 'manager'], bakery_navigation_roles_for_script('planning_console.php'), 'Planning Console is administrator and manager only');
    assert_true(strpos($navSrc, "'planning_console.php?date='") !== false, 'nav.php links the console with the manager date');
}
if (!isset(bakery_ops_return_targets()['planning'])) {
    $skip('return key planning not added to operational_exceptions yet (UI loop)');
} else {
    assert_eq('planning_console.php', bakery_ops_return_targets()['planning'], 'return target planning');
    $res = bakery_ops_return_resolve('planning', '2099-03-03');
    assert_true($res !== null && substr($res['href'], -strlen('planning_console.php?date=2099-03-03')) === 'planning_console.php?date=2099-03-03', 'return resolve points back at the console');
}

echo "\n=== A15 page shell ===\n";
$page = @file_get_contents($root . '/planning_console.php');
if ($page === false) {
    $skip('planning_console.php not built yet (UI loop)');
} else {
    assert_true(stripos($page, '<style') === false, 'page has no inline style');
    if (preg_match('/<script>(window\.__PLANNING_CONSOLE__.*?)<\/script>/s', $page, $sm)) {
        assert_true(strlen($sm[1]) < 2000, 'bootstrap inline script is under 2,000 characters');
    } else {
        assert_true(false, 'page has the window.__PLANNING_CONSOLE__ bootstrap');
    }
    assert_true(strpos($page, 'includes/planning_console.js') !== false && strpos($page, "bakery_asset_href('css/planning_console.css')") !== false, 'page loads its JS and CSS assets');
}

/* =====================================================================
 * B. DB checks on bakerysf_test (fixtures in March 2099)
 * ===================================================================== */

echo "\n=== B fixtures ===\n";
$T = '2099-03-10'; // Tuesday
assert_eq('bakerysf_test', (string)$db->query('SELECT DATABASE()')->fetchColumn(), 'running on bakerysf_test');
$db->exec("SET SESSION TRANSACTION READ WRITE");

$fx = ['customers' => [], 'orders' => [], 'drivers' => [], 'skips' => [], 'removals' => [], 'carries' => []];
$P1 = (int)$db->query("SELECT p.id FROM products p LEFT JOIN dough_types dt ON dt.id = p.dough_type_id LEFT JOIN product_lines pl ON pl.id = dt.product_line_id WHERE pl.id IS NULL OR LOWER(pl.name) <> 'pan dulce' ORDER BY p.id LIMIT 1")->fetchColumn();
$P2 = (int)$db->query("SELECT p.id FROM products p LEFT JOIN dough_types dt ON dt.id = p.dough_type_id LEFT JOIN product_lines pl ON pl.id = dt.product_line_id WHERE (pl.id IS NULL OR LOWER(pl.name) <> 'pan dulce') AND p.id <> $P1 ORDER BY p.id LIMIT 1")->fetchColumn();
$PAN = (int)($db->query("SELECT p.id FROM products p JOIN dough_types dt ON dt.id = p.dough_type_id JOIN product_lines pl ON pl.id = dt.product_line_id WHERE LOWER(pl.name) = 'pan dulce' LIMIT 1")->fetchColumn() ?: 0);
$P1price = (string)$db->query("SELECT price FROM products WHERE id = $P1")->fetchColumn();
$zoneRow = $db->query("SELECT id, name, color FROM zones ORDER BY name LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
assert_true($P1 > 0 && $P2 > 0, 'two non pan dulce products exist');

$insCustomer = $db->prepare('INSERT INTO customers (name, is_active, zone, zone_id, sfb_origin, latitude, longitude, deliver_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
$mkCustomer = static function (string $name, array $o = []) use ($db, $insCustomer, &$fx): int {
    $insCustomer->execute([
        $name,
        $o['is_active'] ?? 1,
        $o['zone'] ?? null,
        $o['zone_id'] ?? null,
        $o['origin'] ?? 'human',
        $o['lat'] ?? 37.7,
        $o['lng'] ?? -122.4,
        $o['deliver_by'] ?? null,
    ]);
    $id = (int)$db->lastInsertId();
    $fx['customers'][] = $id;
    return $id;
};
$mkStanding = static function (int $cid, int $pid, int $day, int $qty) use ($db): void {
    $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)')->execute([$cid, $pid, $day, $qty]);
};
$mkRoute = static function (int $cid, int $day, int $driverId, ?int $order = 1) use ($db): void {
    $db->prepare('INSERT INTO standing_routes (customer_id, day_of_week, driver_id, route_order) VALUES (?, ?, ?, ?)')->execute([$cid, $day, $driverId, $order]);
};
$mkDatedOrder = static function (int $cid, string $date, array $lines, array $o = []) use ($db, &$fx): int {
    $total = 0.0;
    foreach ($lines as $l) {
        if (empty($l[3])) {
            $total += $l[1] * $l[2];
        }
    }
    $db->prepare('INSERT INTO daily_orders (customer_id, order_date, status, total_amount, standing_fill_blocked, delivery_confirmed_at, delivery_order_total, delivered_pieces, credits_taken_back)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        $cid, $date, $o['status'] ?? 'pending', $o['total_amount'] ?? $total, $o['fill_blocked'] ?? 0,
        $o['confirmed_at'] ?? null, $o['delivery_order_total'] ?? null, $o['delivered_pieces'] ?? null, $o['credits'] ?? 0,
    ]);
    $oid = (int)$db->lastInsertId();
    $fx['orders'][] = $oid;
    $ins = $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total, is_store_credit) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($lines as $l) {
        $ins->execute([$oid, $l[0], $l[1], $l[2], round($l[1] * $l[2], 2), !empty($l[3]) ? 1 : 0]);
    }
    return $oid;
};
// route_order is NOT NULL and unique per (driver, date) in the test schema, so each fixture stop gets its own number.
$routeOrderSeq = 500;
$mkAssign = static function (int $oid, int $driverId, string $date, string $status = 'pending', ?string $notes = null) use ($db, &$routeOrderSeq): int {
    $routeOrderSeq++;
    $db->prepare('INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, delivery_status, notes, route_order) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$oid, $driverId, $date, $status, $notes, $routeOrderSeq]);
    return (int)$db->lastInsertId();
};
$mkDriver = static function (string $name) use ($db, &$fx): int {
    $db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute([$name]);
    $id = (int)$db->lastInsertId();
    $fx['drivers'][] = $id;
    return $id;
};
$hasCarry = table_exists($db, 'route_carry_forwards');
$hasRemovals = table_exists($db, 'dated_route_removals');
$hasSkips = table_exists($db, 'customer_delivery_skips');
$MARCOS = 4;
$SERGIO = 1;
$JUAN = 7;
$driverNames = $db->query('SELECT id, name FROM drivers')->fetchAll(PDO::FETCH_KEY_PAIR);
assert_true(($driverNames[$MARCOS] ?? '') === 'Marcos' && ($driverNames[$SERGIO] ?? '') === 'Sergio' && ($driverNames[$JUAN] ?? '') === 'Juan', 'snapshot drivers Marcos, Sergio and Juan exist');

$A = $mkCustomer('PC Test A', ['zone_id' => $zoneRow ? (int)$zoneRow['id'] : null, 'zone' => $zoneRow['name'] ?? null]);
for ($d = 1; $d <= 7; $d++) {
    $mkStanding($A, $P1, $d, 187);
    $mkRoute($A, $d, $MARCOS, 900 + $d);
}
$A11 = $mkDatedOrder($A, '2099-03-11', [[$P1, 150, 2.0]]);
$mkAssign($A11, $MARCOS, '2099-03-11');
$A13 = $mkDatedOrder($A, '2099-03-13', [[$P1, 0, 2.0]], ['fill_blocked' => 1]);
if ($hasSkips) {
    $db->prepare('INSERT INTO customer_delivery_skips (customer_id, skip_date, note) VALUES (?, ?, ?)')->execute([$A, '2099-03-14', 'pc test']);
}
$Bsyn = $mkCustomer('PC Test B', ['origin' => 'synthetic']);
$mkStanding($Bsyn, $P1, 2, 10);
$C = $mkCustomer('PC Test C', ['is_active' => 0]);
$mkStanding($C, $P1, 2, 20);
$Dz = $mkCustomer('PC Test D', ['zone' => $zoneRow['name'] ?? 'Centro', 'zone_id' => null]);
$mkStanding($Dz, $P1, 0, 5);
$E = $mkCustomer('PC Test E');
$mkStanding($E, $P1, 3, 30);
$mkRoute($E, 3, $JUAN, 950);
$E11 = $mkDatedOrder($E, '2099-03-11', [[$P1, 40, 2.0]]);
$E11a = $mkAssign($E11, $JUAN, '2099-03-11');
$E04 = $mkDatedOrder($E, '2099-03-04', [[$P1, 40, 2.0]]);
$E04a = $mkAssign($E04, $SERGIO, '2099-03-04');
if ($hasCarry) {
    $insCarry = $db->prepare("INSERT INTO route_carry_forwards (source_date, customer_id, driver_id, target_date, target_daily_order_id, target_assignment_id, outcome, status)
                              VALUES (?, ?, ?, ?, ?, ?, 'carried', 'active')");
    $insCarry->execute(['2099-03-10', $E, $JUAN, '2099-03-11', $E11, $E11a]);
    $insCarry->execute(['2099-03-03', $E, $SERGIO, '2099-03-04', $E04, $E04a]);
}
$F = $mkCustomer('PC Test F');
$mkStanding($F, $P1, 1, 10);
$F09 = $mkDatedOrder($F, '2099-03-09', [[$P1, 10, 2.0], [$P2, 3, 1.0, true]]);
$mkAssign($F09, $SERGIO, '2099-03-09');
$F08 = $mkDatedOrder($F, '2099-03-08', [[$P1, 10, 2.0]], ['confirmed_at' => '2099-03-08 11:00:00', 'delivery_order_total' => 18.5, 'delivered_pieces' => 10, 'credits' => 1]);
$mkAssign($F08, $SERGIO, '2099-03-08', 'delivered');
$G = $mkCustomer('PC Test G');
$G12 = $mkDatedOrder($G, '2099-03-12', [[$P1, 30, 2.0]]);
$G09 = $mkDatedOrder($G, '2099-03-09', [[$P1, 30, 2.0]]);
if ($hasRemovals) {
    $insRm = $db->prepare('INSERT INTO dated_route_removals (delivery_date, customer_id, driver_id, removed_by_user_id) VALUES (?, ?, ?, ?)');
    $insRm->execute(['2099-03-12', $G, $MARCOS, 1]);
    $insRm->execute(['2099-03-09', $G, $MARCOS, 1]);
}
// R3a drop: standing Wed, no route, 4 Wed orders never routed or confirmed.
$H = $mkCustomer('PC Test H');
$mkStanding($H, $P1, 3, 12);
foreach (['2099-02-11', '2099-02-18', '2099-02-25', '2099-03-04'] as $d) {
    $mkDatedOrder($H, $d, [[$P1, 12, 2.0]]);
}
// R3a route with a usual driver: standing Thu, no route, 4 Thu orders with Sergio.
$I = $mkCustomer('PC Test I');
$mkStanding($I, $P1, 4, 12);
foreach (['2099-02-12', '2099-02-19', '2099-02-26', '2099-03-05'] as $d) {
    $mkAssign($mkDatedOrder($I, $d, [[$P1, 12, 2.0]]), $SERGIO, $d);
}
// R5 gate: J with a driver who never closes, K with a driver who always closes (delivered, not confirmed).
$X = $mkDriver('PC Test Driver X');
$Y = $mkDriver('PC Test Driver Y');
$J = $mkCustomer('PC Test J');
$K = $mkCustomer('PC Test K');
$mkStanding($J, $P1, 1, 50);
$mkStanding($K, $P1, 1, 50);
for ($k = 0; $k < 8; $k++) {
    $d = bakery_planning_add_days('2099-03-09', -7 * $k);
    $mkAssign($mkDatedOrder($J, $d, [[$P1, 50, 2.0]]), $X, $d, 'pending');
    $mkAssign($mkDatedOrder($K, $d, [[$P1, 50, 2.0]]), $Y, $d, 'delivered');
}
// R12: standing Fri Marcos, usually Sergio.
$L = $mkCustomer('PC Test L');
$mkStanding($L, $P1, 5, 10);
$mkRoute($L, 5, $MARCOS, 960);
foreach (['2099-02-13', '2099-02-20', '2099-02-27', '2099-03-06'] as $d) {
    $mkAssign($mkDatedOrder($L, $d, [[$P1, 10, 2.0]]), $SERGIO, $d);
}
// Carry fragment stops on today.
$carryFx = null;
if ($PAN > 0 && $hasCarry) {
    $S1 = $mkCustomer('PC Test S1');
    $S2 = $mkCustomer('PC Test S2');
    $S3 = $mkCustomer('PC Test S3');
    $S4 = $mkCustomer('PC Test S4');
    $S5 = $mkCustomer('PC Test S5');
    $mkAssign($mkDatedOrder($S1, $T, [[$PAN, 10, 1.5]]), $SERGIO, $T, 'pending', "Skipped: closed\n");
    $mkAssign($mkDatedOrder($S2, $T, [[$PAN, 11, 1.5]]), $SERGIO, $T, 'pending');
    if ($hasRemovals) {
        $db->prepare('INSERT INTO dated_route_removals (delivery_date, customer_id, driver_id, removed_by_user_id) VALUES (?, ?, ?, ?)')->execute([$T, $S2, $SERGIO, 1]);
    }
    $mkAssign($mkDatedOrder($S3, $T, [[$P1, 9, 2.0]]), $SERGIO, $T, 'pending');
    $mkAssign($mkDatedOrder($S4, $T, [[$PAN, 12, 1.5]]), $SERGIO, $T, 'pending');
    $mkAssign($mkDatedOrder($S5, $T, [[$PAN, 15, 1.5]]), $SERGIO, $T, 'pending');
    require_once $root . '/includes/pan_carry.php';
    $carryTarget = bakery_pan_carry_next_service_date($db, $T);
    $mkDatedOrder($S4, $carryTarget, [[$PAN, 6, 1.5]]);
    $carryFx = ['S1' => $S1, 'S2' => $S2, 'S3' => $S3, 'S4' => $S4, 'S5' => $S5, 'target' => $carryTarget];
} else {
    $skip('no pan dulce product or carry table: carry fragment cases');
}
echo "NOTE  fixtures: " . count($fx['customers']) . " customers, " . count($fx['orders']) . " orders\n";

$reqT = bakery_planning_parse_request(['date' => $T], $T);
assert_eq($T, $reqT['date'], 'fixture date parses with injected today');

echo "\n=== B6 GET never writes ===\n";
$keyTables = ['daily_orders', 'daily_order_items', 'daily_order_assignments', 'route_carry_forwards', 'standing_orders', 'standing_routes', 'products', 'drivers', 'dated_route_removals', 'customers', 'operational_events'];
$snapshot = static function () use ($db, $keyTables): array {
    $out = [];
    foreach ($keyTables as $t) {
        if (!table_exists($db, $t)) {
            continue;
        }
        $row = $db->query("SELECT COUNT(*) AS n, MAX(id) AS m FROM `$t`")->fetch(PDO::FETCH_ASSOC);
        $sum = $db->query("CHECKSUM TABLE `$t`")->fetch(PDO::FETCH_ASSOC);
        $out[$t] = [(int)$row['n'], (string)$row['m'], (string)($sum['Checksum'] ?? '')];
    }
    return $out;
};
$coms = static function () use ($db): array {
    $out = [];
    foreach ($db->query("SHOW SESSION STATUS LIKE 'Com\\_%'")->fetchAll(PDO::FETCH_NUM) as $r) {
        if (preg_match('/^Com_(insert|insert_select|update|update_multi|delete|delete_multi|replace|replace_select|create_table|alter_table|drop_table|create_index|truncate)$/', $r[0])) {
            $out[$r[0]] = (int)$r[1];
        }
    }
    return $out;
};
$before = $snapshot();
$comBefore = $coms();
$threw = null;
$db->exec('SET SESSION TRANSACTION READ ONLY');
$db->exec('START TRANSACTION READ ONLY');
try {
    $models = [];
    foreach ([['next', 'matrix'], ['last', 'matrix'], ['next', 'zones'], ['last', 'zones']] as [$sp, $vw]) {
        $models[$sp . '/' . $vw] = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'span' => $sp, 'view' => $vw], $T), $T);
    }
    $drawerA = bakery_planning_drawer($db, $A, '2099-03-11', $T);
    bakery_planning_drawer($db, $A, '2099-03-20', $T);
    bakery_planning_drawer($db, $G, '2099-03-12', $T);
    $exposure = bakery_planning_carry_exposure($db, $T, $T);
    bakery_planning_render_drawer($drawerA, []);
} catch (Throwable $e) {
    $threw = $e;
}
$db->exec('COMMIT');
$db->exec('SET SESSION TRANSACTION READ WRITE');
assert_true($threw === null, 'build, drawer and carry exposure ran inside a READ ONLY transaction' . ($threw ? ': ' . $threw->getMessage() : ''));
$after = $snapshot();
$comAfter = $coms();
assert_eq($before, $after, 'row counts, max ids and checksums of key tables are unchanged');
$deltas = [];
foreach ($comAfter as $k => $v) {
    if ($v - ($comBefore[$k] ?? 0) !== 0) {
        $deltas[$k] = $v - ($comBefore[$k] ?? 0);
    }
}
assert_eq([], $deltas, 'no insert, update, delete, replace or DDL statement ran');
if ($threw !== null) {
    echo "FATAL: cannot continue DB checks\n";
    $models = [];
}

$model = $models['next/matrix'] ?? bakery_planning_build($db, $reqT, $T);
$rows = $model['rows'];

echo "\n=== B1 row set ===\n";
assert_true(!isset($rows[$Bsyn]), 'synthetic customer is absent');
assert_true(isset($rows[$C]) && $rows[$C]['cells'][$T]['state'] === 'inactive', 'inactive customer with standing shows inactive on dates >= today');
assert_true(in_array('state_inactive', $rows[$C]['icons'] ?? [], true), 'inactive icon on the row');
if ($zoneRow) {
    assert_eq((string)$zoneRow['color'], $rows[$Dz]['zone_color'] ?? null, 'text zone with NULL zone_id resolves to the catalog color');
    assert_eq((string)$zoneRow['name'], $rows[$Dz]['zone'] ?? null, 'text zone label resolves');
}
assert_eq(5, $rows[$Dz]['cells']['2099-03-15']['standing_pcs'] ?? null, 'a standing row with day 0 shows on Sunday');
$zoneNames = array_column($model['zones'], 'name');
assert_true(end($zoneNames) === '__none' || !in_array('__none', $zoneNames, true), '__none zone is last');

echo "\n=== B2 dated beats standing ===\n";
$cA = $rows[$A]['cells'];
assert_true($cA['2099-03-11']['state'] === 'changed' && $cA['2099-03-11']['dated_pcs'] === 150 && $cA['2099-03-11']['standing_pcs'] === 187, 'standing 187 vs dated 150 is changed with dated 150');
assert_true($cA['2099-03-13']['state'] === 'skipped' && $cA['2099-03-13']['eff_qty'] === 0, 'dated 0 with fill_blocked is skipped with 0 effective pieces');
assert_eq('missing', $cA['2099-03-12']['state'], 'no dated order inside the horizon is missing');
if ($hasSkips) {
    assert_true($cA['2099-03-14']['state'] === 'skipped' && $cA['2099-03-14']['lock'] === 'lock_skipped', 'a skip row gives skipped and lock_skipped');
}
assert_eq('lock_today', $cA[$T]['lock'], 'today is locked');
assert_true($cA['2099-03-12']['editable'], 'tomorrow onward is editable');
$dForecast = bakery_planning_drawer($db, $A, '2099-03-20', $T);
assert_eq('forecast', $dForecast['cell']['state'] ?? null, 'beyond the horizon is forecast');
$modelAhead = bakery_planning_build($db, bakery_planning_parse_request(['date' => '2099-03-12'], $T), $T);
assert_eq('forecast', $modelAhead['rows'][$A]['cells']['2099-03-18']['state'] ?? null, 'the matrix shows forecast past the horizon');
assert_true(isset($modelAhead['strip']['2099-03-18']) && array_key_exists('ordered_value', $modelAhead['strip']['2099-03-18'])
    && $modelAhead['strip']['2099-03-18']['ordered_value'] === null && $modelAhead['strip']['2099-03-18']['confirmed_value'] === null
    && $modelAhead['strip']['2099-03-18']['after_horizon'] === true, 'a strip day after the horizon with no orders has no money');

echo "\n=== B3 parity with bakery_baker_day_customer_routes ===\n";
require_once $root . '/includes/baker_day.php';
$bd = bakery_baker_day_customer_routes($db, '2099-03-11');
$mismatch = [];
foreach ([$A, $E, $H, $I, $J, $K, $L, $F, $Dz] as $cid) {
    if (!isset($rows[$cid])) {
        continue;
    }
    $console = $rows[$cid]['cells']['2099-03-11']['driver_id'];
    $baker = isset($bd[$cid]) ? (int)$bd[$cid]['driver_id'] : null;
    if ($console !== $baker) {
        $mismatch[$cid] = [$console, $baker];
    }
}
assert_eq([], $mismatch, 'console driver equals the baker day resolver on 2099-03-11 for every fixture customer');

echo "\n=== B4 carry exclusion ===\n";
if ($hasCarry) {
    $s11 = $model['strip']['2099-03-11'];
    // A holds 150 on 03-11; the carry-fragment fixture S4 holds 6 pan dulce on the next service day when that is 03-11.
    $expect11 = 150 + (($carryFx !== null && $carryFx['target'] === '2099-03-11') ? 6 : 0);
    assert_true($s11['pcs'] === $expect11 && $s11['pcs_carry'] === 40, 'the carried order is out of pcs and in pcs_carry (' . json_encode([$s11['pcs'], $s11['pcs_carry'], $s11['orders_nc'], $s11['orders_carry']]) . ')');
    assert_true($rows[$E]['cells']['2099-03-11']['state'] === 'carry' && $rows[$E]['cells']['2099-03-11']['lock'] === 'lock_carry', 'carry cell state and lock');
    $ordersE = bakery_planning_load_orders($db, '2099-02-01', '2099-03-16', $E);
    $mixE = bakery_planning_usual_mix($ordersE, '2099-01-01', '2099-03-09', []);
    assert_true(empty($mixE[$E][3]), 'a carry target is out of the usual-driver mix');
    $seriesE = bakery_planning_series($ordersE, ['2099-03-04'], ['pcs' => [], 'active' => [], 'customers_by_dow' => []], [], $T, '2099-03-16');
    assert_true($seriesE['2099-03-04']['pcs'] === 0 && $seriesE['2099-03-04']['orders_nc'] === 0, 'a carry target is out of the series that feeds typical');
    $hasR2 = false;
    foreach ($model['insights'] as $item) {
        if ($item['rule'] === 'R2') {
            $hasR2 = true;
            assert_true((int)$item['params']['count'] >= 2, 'R2 counts the strip carries');
        }
    }
    assert_true($hasR2, 'R2 carry item shows');
} else {
    $skip('route_carry_forwards missing: carry exclusion');
}

echo "\n=== B5 money ===\n";
$ordersF = bakery_planning_index_orders(bakery_planning_load_orders($db, '2099-03-01', '2099-03-16', $F))[$F];
assert_true($ordersF['2099-03-09']['pcs'] === 10 && abs($ordersF['2099-03-09']['ordered_value'] - 20.0) < 0.001, 'store-credit line is out of pieces and value');
assert_eq(null, bakery_planning_money($ordersF['2099-03-09'], true)['confirmed'], 'unconfirmed past order has confirmed null');
assert_eq(18.5, bakery_planning_money($ordersF['2099-03-08'], true)['confirmed'], 'confirmed past order uses its delivery total');
$linesF = bakery_planning_load_lines($db, '2099-03-09', '2099-03-09', $F);
assert_eq(1, count($linesF), 'L7 leaves out the store-credit line');
$beforeMoney = [$model['strip']['2099-03-09']['ordered_value'], $model['strip']['2099-03-08']['confirmed_value'], $ordersF['2099-03-09']['ordered_value']];
$db->exec("UPDATE products SET price = price + 1 WHERE id = $P1");
try {
    $model2 = bakery_planning_build($db, $reqT, $T);
    $ordersF2 = bakery_planning_index_orders(bakery_planning_load_orders($db, '2099-03-01', '2099-03-16', $F))[$F];
    $afterMoney = [$model2['strip']['2099-03-09']['ordered_value'], $model2['strip']['2099-03-08']['confirmed_value'], $ordersF2['2099-03-09']['ordered_value']];
} finally {
    $db->prepare('UPDATE products SET price = ? WHERE id = ?')->execute([$P1price, $P1]);
}
assert_eq($beforeMoney, $afterMoney, 'a catalog price change does not move ordered or confirmed values');

echo "\n=== B7 query budget ===\n";
$questions = static function () use ($db): int {
    return (int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
};
bakery_planning_build($db, $reqT, $T);
bakery_planning_drawer($db, $A, '2099-03-12', $T);
$q0 = $questions();
bakery_planning_build($db, $reqT, $T);
$q1 = $questions();
$buildQueries = $q1 - $q0 - 1;
assert_true($buildQueries <= 20, "build with D = today runs <= 20 queries ($buildQueries)");
$q0 = $questions();
bakery_planning_drawer($db, $A, '2099-03-12', $T);
$q1 = $questions();
$drawerQueries = $q1 - $q0 - 1;
assert_true($drawerQueries <= 12, "drawer runs <= 12 queries ($drawerQueries)");

echo "\n=== B8 carry fragment ===\n";
if ($carryFx !== null) {
    $exp = bakery_planning_carry_exposure($db, $T, $T);
    $ids = array_column($exp['rows'], 'customer_id');
    assert_true($exp['ready'] && $exp['target_date'] === $carryFx['target'], 'exposure is ready and targets the next service day');
    assert_true(!in_array($carryFx['S1'], $ids, true), 'a Skipped: stop is excluded');
    if ($hasRemovals) {
        assert_true(!in_array($carryFx['S2'], $ids, true), 'a removed stop is excluded');
    }
    assert_true(!in_array($carryFx['S3'], $ids, true), 'a stop with no pan dulce is excluded');
    assert_true(!in_array($carryFx['S4'], $ids, true), 'a stop already holding pan dulce on the target day is deduped');
    assert_true(in_array($carryFx['S5'], $ids, true), 'an eligible stop is counted');
    // Direct loop over the canonical helpers.
    $stops = 0;
    $pieces = 0;
    $tgt = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ? LIMIT 1');
    foreach (bakery_pan_carry_source_stops($db, $T) as $stop) {
        if (!in_array((int)$stop['customer_id'], $fx['customers'], true)) {
            continue;
        }
        if (bakery_pan_carry_find($db, $T, (int)$stop['customer_id']) || !bakery_pan_carry_stop_is_eligible($db, $stop)) {
            continue;
        }
        $tgt->execute([(int)$stop['customer_id'], $carryFx['target']]);
        $toid = (int)($tgt->fetchColumn() ?: 0);
        if ($toid > 0 && (bakery_pan_carry_pan_counts($db, $toid)['pan_qty'] > 0 || bakery_pan_carry_target_blocked($db, (int)$stop['customer_id'], $carryFx['target'], $toid))) {
            continue;
        }
        $stops++;
        $pieces += bakery_pan_carry_pan_counts($db, (int)$stop['daily_order_id'])['pan_qty'];
    }
    $fxRows = array_values(array_filter($exp['rows'], static function ($r) use ($fx) {
        return in_array((int)$r['customer_id'], $fx['customers'], true);
    }));
    assert_true(count($fxRows) === $stops && array_sum(array_column($fxRows, 'pieces')) === $pieces && $pieces === 15, "fixture totals match a direct loop ($stops stops, $pieces pcs)");
}

echo "\n=== B9 rules on fixtures ===\n";
$byId = [];
foreach ($model['insights'] as $item) {
    $byId[$item['id']] = $item;
}
$h3 = $byId['R3a-' . $H . '-3'] ?? null;
assert_true($h3 !== null && ($h3['kind'] ?? '') === 'drop', 'R3a: never routed customer-day is drop');
assert_true($h3 !== null && ($h3['action']['kind'] ?? '') === 'drawer', 'R3a drop opens the drawer');
$i4 = $byId['R3a-' . $I . '-4'] ?? null;
assert_true($i4 !== null && ($i4['kind'] ?? '') === 'route', 'R3a: routed sometimes is route');
assert_true($i4 !== null && ($i4['action']['kind'] ?? '') === 'save_route' && (int)$i4['action']['payload']['driver_id'] === $SERGIO && (int)$i4['action']['payload']['day_of_week'] === 4, 'R3a route prefills save_route with the usual driver');
if ($hasRemovals) {
    $r4f = $byId['R4-' . $G12] ?? null;
    $r4p = $byId['R4-' . $G09] ?? null;
    assert_true($r4f !== null && ($r4f['action']['kind'] ?? '') === 'skip_dated_day' && (int)$r4f['action']['payload']['order_id'] === $G12, 'R4 offers skip_dated_day for a date after today');
    assert_true($r4p !== null && $r4p['action'] === null && $r4p['links'] !== [], 'R4 on a past date links Daily Orders instead');
    assert_true($r4f !== null && ($r4f['sub'][0][0] ?? '') === 'planning_console.removed_by', 'R4 names who removed the stop');
    assert_eq('removed_open', $rows[$G]['cells']['2099-03-12']['state'] ?? null, 'off-route open order cell is removed_open');
}
$r5j = $byId['R5-' . $J] ?? null;
$r5k = $byId['R5-' . $K] ?? null;
assert_true($r5j !== null && $r5j['key'] === 'planning_console.ins_lapsed_unknown', 'R5 gate gives unknown when the driver closes less than 25%');
assert_true($r5k !== null && $r5k['key'] === 'planning_console.ins_lapsed_never' && !empty($r5k['gate']), 'R5 gate passes when the driver closes stops');
assert_true(in_array('icon_lapsed', $rows[$K]['icons'] ?? [], true) && !in_array('icon_lapsed', $rows[$J]['icons'] ?? [], true), 'lapsed icon only when the gate passes');
assert_true(isset($byId['R12-' . $L . '-5']), 'R12 flags standing Marcos vs usual Sergio');
$L13 = $mkDatedOrder($L, '2099-03-13', [[$P1, 10, 2.0]]);
$mkAssign($L13, $MARCOS, '2099-03-13');
$model3 = bakery_planning_build($db, $reqT, $T);
$ids3 = array_column($model3['insights'], 'id');
assert_true(!in_array('R12-' . $L . '-5', $ids3, true), 'R12 is suppressed once the newest assignment uses the standing driver (T22)');
$dG = bakery_planning_drawer($db, $G, '2099-03-12', $T);
$actions = array_column($dG['actions'], 'action');
assert_true(in_array('skip_dated_day', $actions, true) && in_array('set_dated_quantity', $actions, true), 'drawer offers dated writers for an editable day');
$dPast = bakery_planning_drawer($db, $F, '2099-03-09', $T);
$pastActions = array_diff(array_column($dPast['actions'], 'action'), ['save_order', 'save_route']);
assert_eq([], array_values($pastActions), 'a past day offers no dated writer');
assert_true(strpos(bakery_planning_render_drawer($dPast, []), 'pc-lock') !== false, 'a locked drawer shows the lock text');
assert_true(bakery_planning_drawer($db, $Bsyn, $T, $T) === null, 'the drawer refuses a synthetic customer');
$grouped = [];
foreach ($model['zones'] as $z) {
    foreach ($z['customer_ids'] as $id) {
        $grouped[] = (int)$id;
    }
}
sort($grouped);
$visibleIds = array_map('intval', array_keys($rows));
sort($visibleIds);
assert_eq($visibleIds, $grouped, 'every visible row sits in exactly one zone group');
$modelZone = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'zone' => '__none'], $T), $T);
assert_true($modelZone['rows'] !== [] && array_unique(array_column($modelZone['rows'], 'zone')) === ['__none'], 'zone filter keeps only that zone after compute');
$modelDrv = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'driver' => (string)$JUAN], $T), $T);
assert_true(isset($modelDrv['rows'][$E]) && !isset($modelDrv['rows'][$H]), 'driver filter keeps rows the driver serves on any weekday or cell');

echo "\n=== B10 weekday in SQL ===\n";
$wk = $db->query("SELECT d, WEEKDAY(d) + 1 AS n FROM (SELECT DATE('2099-03-09') + INTERVAL seq DAY AS d FROM (SELECT 0 seq UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6) s) x")->fetchAll(PDO::FETCH_ASSOC);
$okWk = count($wk) === 7;
foreach ($wk as $row) {
    $okWk = $okWk && (int)$row['n'] === bakery_planning_dow((string)$row['d']);
}
assert_true($okWk, 'WEEKDAY()+1 equals date(N) for a full week');

echo "\n=== B11 page render ===\n";
// Escaping fixture: markup and quotes in the customer name and in a text zone label.
$escName = 'PC Test <Esc> & "Q"';
$escZone = 'PC Zone <x> & "y"';
$Esc = $mkCustomer($escName, ['zone' => $escZone, 'zone_id' => null]);
$mkStanding($Esc, $P1, 2, 9);
$mkRoute($Esc, 2, $MARCOS, 970);
$mkStanding($Esc, $P1, 3, 9);
$mkRoute($Esc, 3, $MARCOS, 971);

$enCat = require $root . '/lang/en.php';
$esCat = require $root . '/lang/es.php';
$keyRegex = '/\b((?:planning_console|page|nav\.item|nav\.item_desc|common|route_health|route_summary|standing_routes|day)\.[a-z0-9_]+)\b/';
$rawKeys = static function (string $html) use ($keyRegex, $enCat, $esCat): array {
    $text = html_entity_decode(strip_tags(str_replace('>', '> ', $html)), ENT_QUOTES, 'UTF-8');
    // Attribute values (titles, aria-labels, confirm text) carry translated text too.
    preg_match_all('/\s(?:title|aria-label|data-confirm|data-tpl-some|data-tpl-none|placeholder)="([^"]*)"/', $html, $am);
    $text .= ' ' . html_entity_decode(implode(' ', $am[1]), ENT_QUOTES, 'UTF-8');
    preg_match_all($keyRegex, $text, $km);
    $existing = [];
    $pending = [];
    foreach (array_unique($km[1]) as $k) {
        if (preg_match('/\.(php|js|css)$/', $k)) {
            continue;
        }
        if (isset($enCat[$k]) || isset($esCat[$k])) {
            $existing[] = $k;
        } else {
            $pending[] = $k;
        }
    }
    return ['existing' => $existing, 'pending' => $pending];
};

$db->exec('SET SESSION TRANSACTION READ ONLY');
$db->exec('START TRANSACTION READ ONLY');
$comBeforeR = $coms();
$renderThrew = null;
try {
    $mNext = bakery_planning_build($db, $reqT, $T);
    $mLast = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'span' => 'last'], $T), $T);
    $mZones = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'view' => 'zones'], $T), $T);
    $dEsc = bakery_planning_drawer($db, $Esc, '2099-03-11', $T);
    $htmlNext = bakery_planning_render_page($mNext, $dEsc, []);
    $htmlLast = bakery_planning_render_page($mLast, null, []);
    $htmlZones = bakery_planning_render_page($mZones, null, []);
    $resp = bakery_planning_drawer_response($db, ['customer_id' => $A, 'on' => '2099-03-12'], $T);
    $resp404 = bakery_planning_drawer_response($db, ['customer_id' => $Bsyn, 'on' => $T], $T);
    $respCarryBad = bakery_planning_carry_response($db, ['date' => '2099-03-11'], $T);
    $respCarry = bakery_planning_carry_response($db, ['date' => $T], $T);
} catch (Throwable $e) {
    $renderThrew = $e;
}
$comAfterR = $coms();
$db->exec('COMMIT');
$db->exec('SET SESSION TRANSACTION READ WRITE');
assert_true($renderThrew === null, 'page render, drawer and carry responses ran inside a READ ONLY transaction' . ($renderThrew ? ': ' . $renderThrew->getMessage() . ' @' . $renderThrew->getLine() : ''));
$deltasR = [];
foreach ($comAfterR as $k => $v) {
    if ($v - ($comBeforeR[$k] ?? 0) !== 0) {
        $deltasR[$k] = $v - ($comBeforeR[$k] ?? 0);
    }
}
assert_eq([], $deltasR, 'rendering ran no insert, update, delete or DDL statement');

if ($renderThrew === null) {
    // Shell
    foreach (['next' => $htmlNext, 'last' => $htmlLast, 'zones' => $htmlZones] as $label => $html) {
        assert_eq(1, substr_count($html, '<main class="pc" data-pc-root'), "$label: one <main data-pc-root>");
        assert_true(stripos($html, '<script') === false && stripos($html, '<style') === false, "$label: renderers emit no <script> and no <style>");
        $raw = $rawKeys($html);
        assert_eq([], $raw['existing'], "$label: no raw i18n key for a key that exists");
        if ($raw['pending'] !== []) {
            echo 'NOTE  ' . $label . ': ' . count($raw['pending']) . " keys render raw until the lang block lands\n";
        }
        foreach (['data-pc-action', 'data-pc-endpoint'] as $attr) {
            preg_match_all('/' . $attr . '="([^"]*)"/', $html, $vm);
            $allowedVals = $attr === 'data-pc-action' ? $allowedActions : ['daily', 'som', 'routes'];
            assert_eq([], array_values(array_diff(array_unique($vm[1]), $allowedVals)), "$label: every $attr is allowlisted");
        }
        preg_match_all('/data-pc-payload="([^"]*)"/', $html, $pm);
        $payloadOk = true;
        foreach ($pm[1] as $raw) {
            $p = json_decode(html_entity_decode($raw, ENT_QUOTES, 'UTF-8'), true);
            $payloadOk = $payloadOk && is_array($p) && in_array($p['action'] ?? '', $allowedActions, true);
        }
        assert_true($payloadOk, "$label: every action payload is JSON naming an allowlisted action");
        assert_true(strpos($html, 'reprice_order_from_catalog') === false, "$label: no reprice action anywhere in the page");
    }

    // Matrix structure
    $dates = $mNext['dates'];
    foreach ($dates as $d) {
        assert_true(strpos($htmlNext, '<th scope="col" class="pc-col') !== false && strpos($htmlNext, 'data-pc-col="' . $d . '"') !== false, "matrix has a column for $d");
    }
    assert_eq(1, preg_match_all('/<th scope="col" class="pc-col[^"]*is-active[^"]*"/', $htmlNext), 'exactly one active date column header (phone view)');
    assert_true(preg_match('/<th scope="col" class="pc-col[^"]*is-active[^"]*" data-pc-col="' . preg_quote($T, '/') . '"/', $htmlNext) === 1, 'the active column is D');
    assert_eq(14, substr_count($htmlNext, 'data-pc-strip="'), 'strip renders 14 day cards');
    assert_eq(count($mNext['rows']), substr_count($htmlNext, 'data-pc-row '), 'one matrix row per visible customer');
    assert_true(strpos($htmlNext, 'data-pc-carry="' . $T . '"') !== false || empty($mNext['carry_today']), "today's card carries the carry-tonight button when carry exists");
    $boot = bakery_planning_bootstrap($mNext, $T);
    assert_eq(['date', 'today', 'span', 'view', 'state', 'q', 'dates', 'urls', 'i18n'], array_keys($boot), 'bootstrap keys');
    assert_eq(['self', 'daily', 'som', 'routes'], array_keys($boot['urls']), 'bootstrap carries exactly the 4 URLs');
    assert_eq(['saving', 'saved', 'save_failed', 'session_expired', 'network_error', 'loading', 'row_stale'], array_keys($boot['i18n']), 'bootstrap carries the 7 i18n strings');
    $inline = 'window.__PLANNING_CONSOLE__ = ' . json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';';
    assert_true(strlen($inline) < 2000, 'rendered inline bootstrap is under 2,000 characters (' . strlen($inline) . ')');
    assert_true(strpos($inline, '<') === false, 'bootstrap JSON has no raw <');

    // Escaping
    $escHtml = htmlspecialchars($escName, ENT_QUOTES, 'UTF-8');
    assert_true(strpos($htmlNext, '<Esc>') === false && strpos($htmlNext, $escName) === false, 'customer name never appears unescaped');
    assert_true(strpos($htmlNext, $escHtml) !== false, 'customer name appears escaped in the matrix and drawer');
    assert_true(strpos($htmlNext, '<x>') === false && strpos($htmlNext, htmlspecialchars($escZone, ENT_QUOTES, 'UTF-8')) !== false, 'text zone label is escaped');
    assert_true(strpos($htmlZones, '<x>') === false, 'zones view escapes the zone label');
    $drawerHtmlEsc = bakery_planning_render_drawer($dEsc, []);
    assert_true(strpos($drawerHtmlEsc, '<Esc>') === false && strpos($drawerHtmlEsc, $escHtml) !== false, 'drawer escapes the customer name');
    preg_match_all('/data-confirm="([^"]*)"/', $drawerHtmlEsc, $cm);
    $confirmOk = true;
    foreach ($cm[1] as $c) {
        $confirmOk = $confirmOk && strpos($c, '<') === false && strpos($c, '"') === false;
    }
    assert_true($confirmOk, 'confirm texts carrying the name stay escaped inside the attribute');

    // Not recorded is never 0 and never green
    $nrSeen = 0;
    $pastGreen = 0;
    $nrZero = 0;
    foreach ([$htmlNext, $htmlLast] as $html) {
        preg_match_all('/<button type="button" class="pc-cell ([^"]*)"[^>]*data-date="(\d{4}-\d{2}-\d{2})" data-state="([a-z_]+)"[^>]*>(.*?)<\/button>/s', $html, $cells, PREG_SET_ORDER);
        foreach ($cells as $cm2) {
            [$all, $cls, $cdate, $cstate, $inner] = $cm2;
            $isNr = $cstate === 'not_recorded' || strpos($cls, 'pc-cell--not_recorded') !== false;
            if ($isNr) {
                $nrSeen++;
                if (preg_match('/pc-cell__qty">0</', $inner) === 1) {
                    $nrZero++;
                }
                if (strpos($cls, 'pc-cell--matches') !== false) {
                    $pastGreen++;
                }
            }
            if ($cdate < $T && strpos($cls, 'pc-cell--matches') !== false) {
                $pastGreen++;
            }
        }
    }
    assert_true($nrSeen > 0, 'the last span renders at least one not recorded cell (' . $nrSeen . ')');
    assert_eq(0, $nrZero, 'no not recorded cell prints a 0');
    assert_eq(0, $pastGreen, 'no past or not recorded cell carries the green matches class');
    $nrCell = bakery_planning_cell([
        'customer' => ['id' => 1, 'name' => 'X', 'is_active' => 1], 'date' => '2099-03-02', 'dow' => 1, 'today' => $T, 'horizon_end' => '2099-03-16',
        'standing_qty' => [$P1 => 12], 'standing_route_driver' => $MARCOS, 'order' => null, 'lines' => [], 'absence' => [], 'photo_day' => null,
    ]);
    $nrHtml = bakery_planning_render_cell($nrCell, []);
    assert_true($nrCell['state'] === 'not_recorded' && strpos($nrHtml, '>0<') === false && strpos($nrHtml, htmlspecialchars(bakery_t('route_health.not_recorded'), ENT_QUOTES, 'UTF-8')) !== false, 'a past standing day with no order renders the not recorded text, not 0');
    assert_true(strpos($nrHtml, 'pc-cell--matches') === false, 'that cell is not green');
    $zeroClosed = htmlspecialchars(bakery_t('planning_console.strip_closed', ['closed' => 0, 'stops' => 0]), ENT_QUOTES, 'UTF-8');
    if (isset($enCat['planning_console.strip_closed'])) {
        assert_true(strpos($htmlLast, $zeroClosed) === false && strpos($htmlNext, $zeroClosed) === false, 'the strip never prints 0 of 0 closed');
    }
    $pastOk = true;
    $pastN = 0;
    foreach ($mNext['strip'] as $sd => $sAgg) {
        if (empty($sAgg['is_past'])) {
            continue;
        }
        $pastN++;
        $li = preg_match('/<li class="[^"]*" data-pc-day="' . preg_quote((string)$sd, '/') . '">(.*?)<\/li>/s', $htmlNext, $lm) === 1 ? $lm[1] : '';
        if ((int)$sAgg['stops_nc'] === 0) {
            $pastOk = $pastOk && strpos($li, 'pc-nr') !== false;
        } else {
            $pastOk = $pastOk && strpos($li, htmlspecialchars(bakery_t('planning_console.strip_closed', ['closed' => (int)$sAgg['closed_nc'], 'stops' => (int)$sAgg['stops_nc']]), ENT_QUOTES, 'UTF-8')) !== false;
        }
    }
    $pastOk = $pastOk && $pastN === 7;
    assert_true($pastOk, 'each past strip day shows close-out counts or the not recorded text');

    // The holiday chip says the full standing order will be generated, so a past day never shows it.
    $mHol = $mNext;
    $holPast = null;
    $holFuture = null;
    foreach ($mHol['strip'] as $sd => $sAgg) {
        if (!empty($sAgg['is_past']) && $holPast === null) {
            $holPast = (string)$sd;
        } elseif (empty($sAgg['is_past']) && $holFuture === null) {
            $holFuture = (string)$sd;
        }
    }
    $mHol['strip'][$holPast]['holiday'] = true;
    $mHol['strip'][$holFuture]['holiday'] = true;
    $holHtml = bakery_planning_render_strip($mHol, []);
    $holText = htmlspecialchars(bakery_t('planning_console.flag_holiday'), ENT_QUOTES, 'UTF-8');
    $liOf = static function (string $html, string $d): string {
        return preg_match('/<li class="[^"]*" data-pc-day="' . preg_quote($d, '/') . '">(.*?)<\/li>/s', $html, $lm) === 1 ? $lm[1] : '';
    };
    assert_true(strpos($liOf($holHtml, $holFuture), $holText) !== false, 'a holiday today or later shows the holiday chip');
    assert_true(strpos($liOf($holHtml, $holPast), $holText) === false, 'a past holiday does not show the will-generate holiday chip');

    // Drawer JSON shape
    assert_eq(200, $resp['status'], 'drawer response is 200 for a visible customer');
    assert_eq(['ok', 'customer_id', 'on', 'html', 'cell_html'], array_keys($resp['body']), 'drawer JSON keys');
    assert_true($resp['body']['ok'] === true && $resp['body']['customer_id'] === $A && $resp['body']['on'] === '2099-03-12', 'drawer JSON echoes customer and date');
    assert_true(strpos($resp['body']['html'], '<section class="pc-drawer__body" data-pc-drawer-body data-customer="' . $A . '" data-date="2099-03-12"') === 0, 'drawer html is the drawer body for that customer and date');
    assert_true(preg_match('/^<button type="button" class="pc-cell [^"]*" data-pc-cell data-customer="' . $A . '" data-date="2099-03-12" data-state="[a-z_]+" data-attention="[01]"/', $resp['body']['cell_html']) === 1, 'cell_html is the matrix cell button for the same customer and date');
    assert_true(json_encode($resp['body']) !== false, 'drawer response encodes as JSON');
    assert_true($resp404['status'] === 404 && $resp404['body']['ok'] === false && is_string($resp404['body']['error']), 'drawer for a hidden customer is 404 with ok=false');
    assert_true($respCarryBad['status'] === 400 && $respCarryBad['body'] === ['ok' => false, 'error' => 'today_only'], 'carry fragment refuses any date but today');
    assert_true($respCarry['status'] === 200 && $respCarry['body']['ok'] === true && array_key_exists('ready', $respCarry['body']), 'carry fragment answers ok with a ready flag');
    if (!empty($respCarry['body']['ready'])) {
        foreach (['date', 'target_date', 'stops', 'pieces', 'rows'] as $k) {
            assert_true(array_key_exists($k, $respCarry['body']), "carry fragment has $k");
        }
    }
}

echo "\n=== cleanup ===\n";
$db->exec('SET SESSION TRANSACTION READ WRITE');
$custList = implode(',', array_map('intval', $fx['customers'])) ?: '0';
$orderIds = $db->query("SELECT id FROM daily_orders WHERE customer_id IN ($custList)")->fetchAll(PDO::FETCH_COLUMN);
$orderList = implode(',', array_map('intval', $orderIds)) ?: '0';
if ($hasCarry) {
    $db->exec("DELETE FROM route_carry_forwards WHERE customer_id IN ($custList)");
}
if ($hasRemovals) {
    $db->exec("DELETE FROM dated_route_removals WHERE customer_id IN ($custList)");
}
if ($hasSkips) {
    $db->exec("DELETE FROM customer_delivery_skips WHERE customer_id IN ($custList)");
}
$db->exec("DELETE FROM daily_order_assignments WHERE daily_order_id IN ($orderList)");
$db->exec("DELETE FROM daily_order_items WHERE daily_order_id IN ($orderList)");
$db->exec("DELETE FROM daily_orders WHERE id IN ($orderList)");
$db->exec("DELETE FROM standing_orders WHERE customer_id IN ($custList)");
$db->exec("DELETE FROM standing_routes WHERE customer_id IN ($custList)");
$db->exec("DELETE FROM customers WHERE id IN ($custList)");
if ($fx['drivers'] !== []) {
    $db->exec('DELETE FROM drivers WHERE id IN (' . implode(',', array_map('intval', $fx['drivers'])) . ')');
}
assert_eq(0, (int)$db->query("SELECT COUNT(*) FROM customers WHERE name LIKE 'PC Test %'")->fetchColumn(), 'fixtures removed');

echo "\n";
echo 'Planning console: ' . $GLOBALS['TEST_PASS'] . ' passed, ' . $GLOBALS['TEST_FAIL'] . ' failed, ' . count($skips) . " skipped\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
