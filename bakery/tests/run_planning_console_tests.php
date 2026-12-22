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

// The gate shows only the first few lines that match FAIL or "rror", and the DB reset
// prints several of those. Buffer everything and put failures and fatals first.
ob_start();
register_shutdown_function(static function (): void {
    $out = '';
    while (ob_get_level() > 0) {
        $out = (string)ob_get_clean() . $out;
    }
    $first = [];
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        $first[] = 'FAIL  Fatal: ' . $err['message'] . ' @' . basename((string)$err['file']) . ':' . $err['line'];
    }
    foreach (preg_split('/\R/', $out) as $line) {
        if (strncmp(ltrim($line), 'FAIL', 4) === 0) {
            $first[] = $line;
        }
    }
    if ($first !== []) {
        echo implode("\n", $first) . "\n----\n";
    }
    echo $out;
});

require_once $root . '/tests/isolate_test_db.php';
bakery_reset_isolated_test_db($root);

/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
$GLOBALS['db'] = $db;
require_once $root . '/includes/planning_console.php';

// A warning or notice from console code is a failure: a missing key would read as 0 or as
// "not recorded" on the page and nobody would see it.
$GLOBALS['PC_PHP_WARNINGS'] = [];
set_error_handler(static function (int $no, string $msg, string $file = '', int $line = 0): bool {
    if ((error_reporting() & $no) && strpos(str_replace('\\', '/', $file), '/includes/planning_console.php') !== false) {
        $GLOBALS['PC_PHP_WARNINGS'][] = $msg . ' @' . basename($file) . ':' . $line;
    }
    return false;
});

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
assert_eq('missing', $c['state'], 'standing pieces with no route and no order on a generated date is missing, never "order with no driver"');
assert_true(!empty($c['marks']['no_route']) && $c['order_id'] === null, 'it carries the neutral no-standing-driver note, and no order');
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
assert_eq(['billing', 'closeout', 'daily_orders', 'driver_assignment', 'hub', 'pack_list', 'production', 'production_center'], $withReturn, 'return=planning only on the 8 targets that honor it');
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
    // Remove this list after loop 12 adds the keys. Only these may be absent.
    $pendingLoop08Keys = [
        'planning_console.gaps_title', 'planning_console.gaps_note', 'planning_console.gaps_order_no_driver',
        'planning_console.gaps_driver_no_order', 'planning_console.gaps_none', 'planning_console.gaps_dated_driver',
        'planning_console.gaps_open_today', 'planning_console.action_route_it', 'planning_console.action_drop',
        'planning_console.confirm_drop_standing', 'planning_console.lapse_last', 'planning_console.lapse_never',
        'planning_console.lapse_standing', 'planning_console.keep_title', 'planning_console.keep_note',
        'planning_console.keep_none', 'planning_console.keep_customer', 'planning_console.keep_day',
        'planning_console.keep_ordered', 'planning_console.keep_kept', 'planning_console.keep_credited',
        'planning_console.keep_rate', 'planning_console.keep_few', 'planning_console.genweek_title',
        'planning_console.genweek_day', 'planning_console.genweek_expected', 'planning_console.genweek_generated',
        'planning_console.genweek_missing', 'planning_console.genweek_missing_flag', 'planning_console.genweek_not_yet',
        'planning_console.quality_open_list', 'planning_console.quality_route_order', 'planning_console.quality_location',
        'planning_console.quality_inactive', 'planning_console.quality_dups', 'planning_console.quality_none',
        'planning_console.carry_real_miss_note',
    ];
    foreach ($usedKeys as $k) {
        $ok = isset($en[$k]) && isset($es[$k]);
        if (!$ok && in_array($k, $pendingLoop08Keys, true)) {
            echo "NOTE  key $k pending until the lang block lands\n";
            continue;
        }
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

echo "\n=== A14b back links keep the lens and date (PR B) ===\n";
assert_eq(['today', 'week', 'plan', 'kitchen', 'results'], bakery_planning_lenses(), 'the lens list is unchanged after moving it next to the return resolver');
$res = bakery_ops_return_resolve('planning.week.2026-11-30', '2026-12-02');
assert_true($res !== null && substr($res['href'], -strlen('planning_console.php?date=2026-11-30&lens=week')) === 'planning_console.php?date=2026-11-30&lens=week', 'back opens the console on its own lens and date, not the target page date');
assert_eq('planning.week.2026-11-30', $res['key'] ?? null, 'the cleaned value is what pages echo into their forms');
assert_eq('2026-11-30', $res['date'] ?? null, 'the back label uses the console date');
assert_eq('week', $res['lens'] ?? null, 'the lens is returned');
$res = bakery_ops_return_resolve('planning.kitchen', '2026-12-02');
assert_true($res !== null && substr($res['href'], -strlen('planning_console.php?date=2026-12-02&lens=kitchen')) === 'planning_console.php?date=2026-12-02&lens=kitchen', 'a lens without a date falls back to the target page date');
$res = bakery_ops_return_resolve('planning.evil.2026-02-31', '2026-12-02');
assert_true($res !== null && $res['key'] === 'planning' && substr($res['href'], -strlen('planning_console.php?date=2026-12-02')) === 'planning_console.php?date=2026-12-02', 'an unknown lens and an impossible date are dropped');
assert_eq(null, bakery_ops_return_resolve('planning_x.week', '2026-12-02'), 'an unknown key still resolves to nothing');
$res = bakery_ops_return_resolve('manager.week.2026-11-30', '2026-12-02');
assert_true($res !== null && $res['key'] === 'manager' && substr($res['href'], -strlen('manager.php?date=2026-12-02')) === 'manager.php?date=2026-12-02', 'only the console takes a lens and date');
$res = bakery_ops_return_resolve('planning.week.2026-11-30"><script>', '2026-12-02');
assert_true($res !== null && $res['key'] === 'planning.week' && strpos($res['href'], '<') === false, 'markup in the value never reaches the key or the link');
assert_eq('/x.php?date=1&return=planning.plan.2026-12-07', bakery_ops_link_append_return('/x.php?date=1', 'planning.plan.2026-12-07'), 'append keeps the lens and date');
assert_eq('/x.php?return=daily_run', bakery_ops_link_append_return('/x.php', 'daily_run'), 'append for other keys is unchanged');
assert_eq('/x.php', bakery_ops_link_append_return('/x.php', 'nope.week'), 'append drops an unknown key');

bakery_planning_link_context(['lens' => 'week', 'date' => '2026-11-30']);
assert_eq($B . 'production.php?date=2026-12-02&return=planning.week.2026-11-30', bakery_planning_link('production', ['date' => $tomorrow]), 'console links carry its lens and date');
assert_eq($B . 'daily_orders.php?date=2026-12-02&return=planning.week.2026-11-30#order-77', bakery_planning_link('daily_orders', ['date' => $tomorrow, 'order_id' => 77]), 'the order anchor stays last');
assert_eq($B . 'route_summary.php?date=2026-11-30&driver_id=1', bakery_planning_link('route_summary', ['date' => '2026-11-30', 'driver_id' => 1]), 'targets without return= are unchanged');
bakery_planning_link_context(['lens' => 'bogus', 'date' => 'not-a-date']);
assert_eq($B . 'production.php?date=2026-12-02&return=planning', bakery_planning_link('production', ['date' => $tomorrow]), 'a bad context falls back to the plain key');
bakery_planning_link_context(['lens' => '', 'date' => '']);
$pageSrc = (string)@file_get_contents($root . '/planning_console.php');
assert_true(strpos($pageSrc, "bakery_planning_link_context(['lens' => \$req['lens'], 'date' => \$req['date']]);") !== false, 'the page sets the link context from its request');
$jsSrc = (string)@file_get_contents($root . '/includes/planning_console.js');
assert_true(preg_match("/part: 'drawer'[^)]*lens: boot\\.lens[^)]*date: boot\\.date/", $jsSrc) === 1, 'the drawer fetch carries lens and date so its links come back to this view');
foreach (['production.php', 'pack_list.php', 'production_center.php', 'driver_load.php'] as $echoPage) {
    $echoSrc = (string)@file_get_contents($root . '/' . $echoPage);
    assert_true(strpos($echoSrc, "\$pageReturnKey = \$returnTarget['key']") !== false, $echoPage . ' echoes the cleaned return value, so the lens survives its date switch and saves');
}

echo "\n=== A14c admin home on a computer (PR B) ===\n";
require_once $root . '/includes/admin_workspace_mode.php';
$desktopUa = ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'];
$macUa = ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15'];
$phoneUa = ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'];
$iphoneUa = ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1'];
assert_true(bakery_admin_request_is_computer($desktopUa), 'Windows Chrome is a computer');
assert_true(bakery_admin_request_is_computer($macUa), 'Mac Safari is a computer');
assert_true(!bakery_admin_request_is_computer($phoneUa), 'Android Chrome is a phone');
assert_true(!bakery_admin_request_is_computer($iphoneUa), 'iPhone Safari is a phone');
assert_true(!bakery_admin_request_is_computer($desktopUa + ['HTTP_SEC_CH_UA_MOBILE' => '?1']), 'Sec-CH-UA-Mobile ?1 wins over a desktop user agent');
assert_true(!bakery_admin_request_is_computer([]), 'no user agent (command line) keeps the old home');
assert_eq('planning_console.php', bakery_admin_workspace_mode_home('full', $desktopUa), 'Full Admin home on a computer is the Planning Console');
assert_eq('index.php', bakery_admin_workspace_mode_home('full', $phoneUa), 'Full Admin home on a phone stays the Operations Dashboard');
assert_eq('index.php', bakery_admin_workspace_mode_home('full', []), 'Full Admin home with no user agent stays the Operations Dashboard');
assert_eq('delivery_manager.php', bakery_admin_workspace_mode_home('driver', $desktopUa), 'Driver Manager home is the Delivery Manager');
assert_eq('standing_orders_manager.php', bakery_admin_workspace_mode_home('production', $desktopUa), 'Production Manager home is unchanged');
foreach (['driver', 'production'] as $focusMode) {
    $focusPages = bakery_admin_workspace_mode_pages($focusMode);
    foreach (['planning_console.php', 'daily_orders_api.php', 'standing_orders_manager_api.php'] as $needPage) {
        assert_true(in_array($needPage, $focusPages, true), $focusMode . ' mode keeps ' . $needPage);
    }
    assert_eq('planning_console.php', bakery_admin_workspace_mode_more_lead($focusMode)[0] ?? null, $focusMode . ' mode lists the console first in More');
}
$loginSrc = (string)@file_get_contents($root . '/login.php');
assert_true(substr_count($loginSrc, 'bakery_admin_workspace_mode_home(bakery_admin_workspace_mode())') === 2, 'login sends an administrator to the workspace home, after sign-in and when already signed in');
assert_true(strpos($loginSrc, '$wantsDefaultHome = $dest === BASE_URL . \'index.php\';') !== false, 'a page asked for with next= still wins');
$authSrc = (string)@file_get_contents($root . '/includes/auth.php');
assert_true(preg_match("/function bakery_role_home\\(string \\\$role\\): string \\{.*?default:\\s*return 'index.php';/s", $authSrc) === 1, 'bakery_role_home is unchanged');
$indexSrc = (string)@file_get_contents($root . '/index.php');
assert_true(strpos($indexSrc, 'planning_console.php?date=<?php echo urlencode($selectedDate); ?>') !== false, 'the Operations Dashboard links the console on its date');
$mgrSrc = (string)@file_get_contents($root . '/includes/manager_phone.php');
assert_true(strpos($mgrSrc, "'planning_console.php?date=' . rawurlencode(\$date)") !== false, 'Bakery Manager links the console on its date');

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

echo "\n=== A16 review fixes (no DB) ===\n";
$h16 = static function ($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};

// F1: a date the generator has not filled yet, or past the horizon, is a neutral forecast.
$c = $cellOf(['not_generated' => true]);
assert_true($c['state'] === 'forecast' && empty($c['attention']) && $c['driver_id'] === 4, 'F1: not generated, standing and a route: forecast with the standing driver, no attention');
$c = $cellOf(['not_generated' => true, 'standing_route_driver' => null]);
assert_true($c['state'] === 'forecast' && empty($c['attention']) && !empty($c['marks']['no_route']), 'F1: not generated, standing and no route: forecast with the no-standing-driver note, not unrouted');
assert_true(strpos(bakery_planning_render_cell($c), bakery_planning_h(bakery_t('planning_console.state_unrouted'))) === false, 'F1: that cell never says "order with no driver"');
$c = $cellOf(['not_generated' => true, 'standing_qty' => []]);
assert_true($c['state'] === 'none' && empty($c['attention']) && $c['driver_id'] === null && $c['ghost_driver_id'] === 4, 'F1: an on-demand route stop on a date not generated yet is neutral, driver as a ghost');
$c = $cellOf(['date' => '2026-12-10', 'standing_route_driver' => null]);
assert_true($c['state'] === 'forecast' && empty($c['attention']), 'F1: past the horizon, standing with no route is forecast, never unrouted');
$c = $cellOf(['date' => '2026-12-10', 'standing_qty' => []]);
assert_true($c['state'] === 'none' && empty($c['attention']), 'F1: past the horizon, an on-demand route stop with no order is neutral, never route_empty');
$c = $cellOf(['not_generated' => true, 'order' => $mkOrder(), 'lines' => [$line(1, 10)]]);
assert_eq('matches', $c['state'], 'F1: a hand-made order on a date not generated yet still shows as itself');
$c = $cellOf([]);
assert_true($c['state'] === 'missing' && !empty($c['attention']), 'F1: a generated date with no order for a standing customer is still missing');
// Series: one hand-made order does not flip a whole date to generated.
$ngDate = '2026-12-05'; // Saturday, inside the horizon
$ngIdx = ['pcs' => [], 'active' => [], 'customers_by_dow' => [6 => 10]];
for ($i = 1; $i <= 10; $i++) {
    $ngIdx['pcs'][100 + $i] = [6 => 10];
}
$s0 = bakery_planning_series([], [$ngDate], $ngIdx, [], $T0, '2026-12-07');
assert_true($s0[$ngDate]['not_generated'] === true && $s0[$ngDate]['missing'] === 10, 'F1: 0 of 10 expected orders is not generated');
$s1 = bakery_planning_series([$mkOrder(['id' => 1, 'customer_id' => 101, 'order_date' => $ngDate])], [$ngDate], $ngIdx, [], $T0, '2026-12-07');
assert_true($s1[$ngDate]['not_generated'] === true, 'F1: 1 manual order of 10 expected keeps the date not generated');
$s1b = bakery_planning_series([$mkOrder(['id' => 1, 'customer_id' => 999, 'order_date' => $ngDate]), $mkOrder(['id' => 2, 'customer_id' => 998, 'order_date' => $ngDate])], [$ngDate], $ngIdx, [], $T0, '2026-12-07');
assert_true($s1b[$ngDate]['not_generated'] === true, 'F1: one-off orders from customers with no standing do not count as generation');
$genOrders = [];
for ($i = 1; $i <= 8; $i++) {
    $genOrders[] = $mkOrder(['id' => $i, 'customer_id' => 100 + $i, 'order_date' => $ngDate]);
}
$s8 = bakery_planning_series($genOrders, [$ngDate], $ngIdx, [], $T0, '2026-12-07');
assert_true($s8[$ngDate]['not_generated'] === false && $s8[$ngDate]['missing'] === 2, 'F1: 8 of 10 expected orders is generated, 2 missing');
assert_true(!bakery_planning_is_not_generated(10, 2, 0.2) && bakery_planning_is_not_generated(10, 1, 0.2) && !bakery_planning_is_not_generated(0, 0, 0.2), 'F1: the not-generated threshold edges');
// Drawer actions on such a date: no create_dated_order; a generated missing date keeps it.
$mkDrawer = static function (array $cell, array $lines, array $over = []) use ($T0): array {
    return array_merge([
        'cell' => $cell,
        'customer' => ['id' => 9, 'name' => 'Fixture', 'is_active' => 1],
        'date' => $cell['date'],
        'dow' => bakery_planning_dow($cell['date']),
        'today' => $T0,
        'lines' => $lines,
        'can_undo_skip' => false,
        'standing_driver' => ['id' => 4, 'name' => 'Marcos'],
        'dated_driver' => null,
        'usual' => [],
        'drivers' => [4 => ['id' => 4, 'name' => 'Marcos'], 1 => ['id' => 1, 'name' => 'Sergio']],
        'order' => null,
        'history' => [],
        'acceptance' => null,
        'removal' => null,
        'unchanged_dates' => [],
        'planned_driver_dates' => [],
        'links' => [],
    ], $over);
};
$lineRow = static function (int $pid, ?int $standing, ?int $dated, string $name = 'Bread'): array {
    return ['product_id' => $pid, 'name' => $name, 'standing_qty' => $standing, 'dated_qty' => $dated, 'delivered_qty' => null, 'estimated' => false];
};
$dNg = $mkDrawer($cellOf(['not_generated' => true]), [1 => $lineRow(1, 10, null)]);
$dNg['actions'] = bakery_planning_drawer_actions($dNg);
assert_true(!in_array('create_dated_order', array_column($dNg['actions'], 'action'), true), 'F1: the drawer offers no create_dated_order on a date not generated yet');
$dMiss = $mkDrawer($cellOf([]), [1 => $lineRow(1, 10, null)]);
assert_true(in_array('create_dated_order', array_column(bakery_planning_drawer_actions($dMiss), 'action'), true), 'F1: a generated date with a missing order still offers create_dated_order');

// F2: kept is drawn against the pieces of the same closed stops.
$wkOrders = [];
$wkStart = bakery_planning_add_days($T0, -7);
for ($i = 0; $i < 7; $i++) {
    $d = bakery_planning_add_days($wkStart, $i);
    $closed = $i < 2;
    $wkOrders[$d] = $mkOrder(['order_date' => $d, 'pcs' => 400, 'delivered_pieces' => $closed ? 300 : null, 'credits_taken_back' => $closed ? 50 : null, 'delivery_confirmed_at' => $closed ? $d . ' 10:00:00' : null]);
}
$sumWk = bakery_planning_row_summary($wkOrders, [], [], [1 => 400, 2 => 400, 3 => 400, 4 => 400, 5 => 400, 6 => 400, 7 => 400], [], $T0, $th, false, $T0);
$b0 = $sumWk['buckets'][0];
assert_true($b0['ordered'] === 2800 && $b0['kept'] === 500 && $b0['ordered_confirmed'] === 800 && $b0['kept_n'] === 2 && $b0['stops_n'] === 7, 'F2: a week with 2 of 7 stops closed keeps kept and the closed pieces apart (' . json_encode($b0) . ')');
$svgWk = bakery_planning_sparkline_svg([0 => $b0]);
// Week bar is 22 high; kept 500 of 800 closed pieces is 14, not 500 / 2800 x 22 = 4.
assert_true(preg_match('/class="pc-spark__kept pc-spark__kept--partial"[^>]*height="14"/', $svgWk) === 1, 'F2: the inner bar is kept over the closed pieces and marked partial');
assert_true(strpos($svgWk, $h16(bakery_t('planning_console.sparkline_bar_partial', ['date' => bakery_planning_date_short($b0['from']), 'pieces' => '2,800', 'kept' => '500', 'confirmed' => '800', 'stops' => bakery_planning_n('closed_stops', 2)]))) !== false, 'F2: the tooltip says kept of the closed pieces on 2 closed stops');
$svgFull = bakery_planning_sparkline_svg($sum['buckets']);
assert_true(strpos($svgFull, 'pc-spark__kept') !== false && strpos($svgFull, 'pc-spark__kept--partial') === false, 'F2: a fully closed week is not marked partial');

// F3: a past "matches" cell with no outcome is never green and never says "same as standing".
$c = $cellOf(['date' => '2026-11-30', 'standing_qty' => [], 'order' => $mkOrder(['order_date' => '2026-11-30', 'assignment_id' => null, 'driver_id' => null, 'delivery_status' => null, 'pcs' => 0]), 'lines' => [$line(1, 0)]]);
assert_true($c['state'] === 'matches' && $c['outcome'] === null && $c['today'] === $T0, 'F3: fixture is a past matches cell with no outcome, and the cell knows today');
assert_true(strpos(bakery_planning_cell_class($c), 'pc-cell--matches') === false && strpos(bakery_planning_cell_class($c), 'pc-cell--past') !== false, 'F3: it gets the past class, never the green matches class');
assert_eq(bakery_t('planning_console.state_none'), bakery_planning_state_text($c), 'F3: its label is "no delivery", not "same as standing"');

// F4: no order is never "order with no driver".
$c = $cellOf(['date' => '2026-11-30', 'customer' => ['id' => 9, 'name' => 'Fixture', 'is_active' => 0], 'standing_route_driver' => null]);
assert_true($c['state'] === 'none' && empty($c['attention']) && $c['eff_qty'] === 0, 'F4: an inactive customer with standing and no order on a past date is none with 0 pieces, no attention');
$c = $cellOf(['date' => '2026-11-30', 'standing_route_driver' => null]);
assert_true($c['state'] === 'none' && empty($c['attention']), 'F4: an active customer with no standing driver and no order on a past date is none, never unrouted');
$c = $cellOf(['date' => '2026-12-03', 'standing_route_driver' => null]);
assert_true($c['state'] !== 'unrouted' && $c['order_id'] === null, 'F4: an active customer ahead with no route and no order is not unrouted');

// F5: unpriced lines are not $0.
$m5 = bakery_planning_money($mkOrder(['ordered_value' => 0.0, 'n_lines' => 1, 'unpriced_lines' => 1]), true);
assert_true($m5['ordered'] === null && $m5['ordered_partial'] === false, 'F5: an order whose only line is unpriced has no ordered value, not $0');
$m5b = bakery_planning_money($mkOrder(['ordered_value' => 12.0, 'n_lines' => 2, 'unpriced_lines' => 1]), true);
assert_true($m5b['ordered'] === 12.0 && $m5b['ordered_partial'] === true, 'F5: a partly priced order keeps its figure, marked partial');
assert_eq(bakery_t('route_health.not_recorded'), bakery_planning_money_label($m5['ordered']), 'F5: the label for it is not recorded');
$mkInsightModel = static function (array $orders) use ($T0): array {
    return [
        'D' => $T0, 'today' => $T0,
        'customers' => [25 => ['id' => 25, 'name' => 'Special', 'is_active' => 1]],
        'drivers' => [4 => ['id' => 4, 'name' => 'Marcos']],
        'standing' => ['pcs' => [], 'route' => [], 'route_rows' => [], 'dups' => [], 'route_order_null' => 0, 'qty' => []],
        'orders' => $orders, 'series' => [], 'usual' => [], 'photo_days' => [], 'summaries' => [], 'max_stops' => 15, 'zone_of' => [], 'absence' => [],
    ];
};
$tinyOrders = static function (array $over) use ($mkOrder, $T0): array {
    $out = [];
    for ($k = 1; $k <= 5; $k++) {
        $d = bakery_planning_add_days($T0, -7 * $k);
        $out[] = $mkOrder(['id' => 900 + $k, 'customer_id' => 25, 'order_date' => $d, 'pcs' => 1] + $over);
    }
    return $out;
};
$ids5 = array_column(bakery_planning_insights($mkInsightModel($tinyOrders(['ordered_value' => 0.0, 'unpriced_lines' => 1])), $th), 'id');
assert_true(!in_array('I9-25', $ids5, true), 'F5: stops whose lines have no price never make an I9 "$0 per stop" item');
$ids5b = array_column(bakery_planning_insights($mkInsightModel($tinyOrders(['ordered_value' => 3.0, 'unpriced_lines' => 0])), $th), 'id');
assert_true(in_array('I9-25', $ids5b, true), 'F5: priced small stops still make I9');

// F6 and the strip cards: a recording gap never prints a bare 0; at most 2 chips plus "+N".
$stripDay = static function (array $over): array {
    return array_merge([
        'dow' => 1, 'orders_nc' => 0, 'orders_nc_pcs' => 0, 'stops_nc' => 0, 'pcs' => 0, 'standing_pcs_forecast' => 0,
        'typical' => ['pcs' => 6304.0, 'thin' => false, 'n_used' => 8], 'delta_pct' => null, 'ordered_value' => null,
        'closed_nc' => 0, 'confirmed_value' => 0.0, 'unpriced_lines' => 0, 'not_generated' => false, 'missing' => 0,
        'unrouted' => 0, 'routed_empty' => 0, 'orders_carry' => 0, 'removed_open' => 0, 'holiday' => false,
        'under_recorded' => false, 'is_past' => true, 'is_today' => false, 'after_horizon' => false,
    ], $over);
};
$mStrip = [
    'today' => $T0, 'dates' => [], 'th' => $th,
    'req' => ['date' => $T0, 'span' => 'next', 'view' => 'matrix', 'zone' => '', 'driver_id' => 0],
    'strip' => [
        '2026-11-16' => $stripDay(['under_recorded' => true, 'orders_carry' => 8]),
        '2026-11-14' => $stripDay(['dow' => 6, 'under_recorded' => true, 'orders_nc' => 1, 'orders_nc_pcs' => 1, 'stops_nc' => 1, 'pcs' => 18, 'ordered_value' => 13.0, 'closed_nc' => 0]),
        '2026-11-25' => $stripDay(['dow' => 3, 'orders_nc' => 26, 'orders_nc_pcs' => 26, 'stops_nc' => 26, 'pcs' => 10350, 'ordered_value' => 4040.0, 'closed_nc' => 12,
            'confirmed_value' => 1280.0, 'unrouted' => 2, 'routed_empty' => 2, 'orders_carry' => 18, 'removed_open' => 4, 'unpriced_lines' => 1, 'delta_pct' => -7]),
        '2026-12-03' => $stripDay(['dow' => 4, 'is_past' => false, 'orders_nc' => 20, 'orders_nc_pcs' => 20, 'stops_nc' => 20, 'pcs' => 5000, 'ordered_value' => 3000.0,
            'closed_nc' => null, 'confirmed_value' => null, 'unrouted' => 1, 'routed_empty' => 3, 'missing' => 2, 'orders_carry' => 1, 'removed_open' => 1]),
    ],
];
$stripHtml = bakery_planning_render_strip($mStrip, []);
$liOfA = static function (string $html, string $d): string {
    return preg_match('/<li class="[^"]*" data-pc-day="' . preg_quote($d, '/') . '">(.*?)<\/li>/s', $html, $lm) === 1 ? $lm[1] : '';
};
$li16 = $liOfA($stripHtml, '2026-11-16');
assert_true(strpos($li16, $h16(bakery_planning_n('stops', 0))) === false && strpos($li16, $h16(bakery_planning_n('pieces', 0))) === false, 'F6: a gap day with no orders prints neither 0 stops nor 0 pcs');
assert_eq(1, substr_count($li16, $h16(bakery_t('route_health.not_recorded'))), 'F6: it says not recorded once');
$li14 = $liOfA($stripHtml, '2026-11-14');
assert_true(strpos($li14, $h16(bakery_t('planning_console.strip_recorded_partial', ['stops' => bakery_planning_n('stops', 1), 'pieces' => bakery_planning_n('pieces', 18)]))) !== false, 'F6: a gap day with some orders shows them as a partial record');
$li25 = $liOfA($stripHtml, '2026-11-25');
$li03 = $liOfA($stripHtml, '2026-12-03');
assert_true(strpos($li25, '10,350') !== false && strpos($li25, '6,304') !== false, 'strip: pieces carry a thousands separator');
assert_true(substr_count($li25, 'class="pc-flag ') === 2 && strpos($li25, 'pc-flag--more') === false, 'strip: a past day keeps only its 2 past chips (off route, carry)');
assert_true(substr_count($li03, 'class="pc-flag ') === 3 && strpos($li03, 'pc-flag--more') !== false, 'strip: a day ahead shows at most 2 chips and a +N chip');
assert_true(strpos($li25, 'pc-flag--bad') !== false && strpos($li25, $h16(bakery_planning_t('planning_console.flag_unrouted', ['count' => 2]))) === false, 'strip: a past day keeps the off-route chip first and drops the planning chips');
assert_true(strpos($li25, 'pc-floor') !== false, 'strip: an unpriced line marks the money as a floor');
assert_true(substr_count($li25, 'pc-day__line') <= 4, 'strip: a card has at most 4 lines under the day');
assert_true(strpos($li25, '$1,280') !== false && strpos($li25, '12/26') !== false, 'strip: a past day shows confirmed money and closed stops on one line');
assert_true(strpos($li03, '$3,000') !== false && strpos($li03, 'pc-flag--more') !== false, 'strip: a day ahead shows ordered money and folds extra chips');

// WS-1: "put standing back" restores quantities, the writer is offered only for absent lines.
$cChanged = $cellOf(['order' => $mkOrder(['pcs' => 11]), 'lines' => [$line(1, 11)]]);
$dChanged = $mkDrawer($cChanged, [1 => $lineRow(1, 10, 11)], ['order' => $mkOrder(['pcs' => 11])]);
$dChanged['actions'] = bakery_planning_drawer_actions($dChanged);
assert_true($cChanged['state'] === 'changed' && !in_array('apply_standing_to_dated', array_column($dChanged['actions'], 'action'), true), 'WS-1: a changed quantity on an existing line does not offer the add-only writer');
$drChanged = bakery_planning_render_drawer($dChanged, []);
assert_true(strpos($drChanged, 'data-pc-restore') !== false && preg_match('/data-pc-field="dated"[^>]*data-standing="10"/', $drChanged) === 1, 'WS-1: it offers "put standing back", which sets each dated line to its standing quantity');
$dAbsent = $mkDrawer($cChanged, [1 => $lineRow(1, 10, 11), 2 => $lineRow(2, 5, null, 'Roll')], ['order' => $mkOrder(['pcs' => 11])]);
$absentActions = bakery_planning_drawer_actions($dAbsent);
$applyRow = array_values(array_filter($absentActions, static function ($a) {
    return $a['action'] === 'apply_standing_to_dated';
}));
assert_true(count($applyRow) === 1 && $applyRow[0]['label_key'] === 'planning_console.action_add_missing_standing', 'WS-1: a standing product with no dated line offers "add the missing standing lines"');
$dSame = $mkDrawer($cellOf(['order' => $mkOrder(), 'lines' => [$line(1, 10)]]), [1 => $lineRow(1, 10, 10)], ['order' => $mkOrder()]);
$dSame['actions'] = bakery_planning_drawer_actions($dSame);
assert_true(strpos(bakery_planning_render_drawer($dSame, []), 'data-pc-restore') === false, 'WS-1: nothing to put back when every line matches standing');

// WS-2: an order that is out or delivered stays locked on a skipped or paused day.
assert_eq('lock_advanced', bakery_planning_lock(['date' => $tomorrow, 'skip' => true, 'order_id' => 1, 'order_status' => 'ready'], $cust, $T0), 'WS-2: a ready order on a skipped day is lock_advanced');
assert_eq('lock_advanced', bakery_planning_lock(['date' => $tomorrow, 'paused' => true, 'order_id' => 1, 'order_status' => 'pending', 'assignment_status' => 'in_transit'], $cust, $T0), 'WS-2: an order in transit on a paused day is lock_advanced');
$cAdv = $cellOf(['absence' => ['skip' => true], 'order' => $mkOrder(['status' => 'ready']), 'lines' => [$line(1, 0)]]);
$dAdv = $mkDrawer($cAdv, [1 => $lineRow(1, 10, 0)], ['can_undo_skip' => true]);
assert_true(!in_array('undo_skip_dated_day', array_column(bakery_planning_drawer_actions($dAdv), 'action'), true), 'WS-2: no undo skip for an advanced order');
$cSkip = $cellOf(['absence' => ['skip' => true], 'order' => $mkOrder(), 'lines' => [$line(1, 0)]]);
$dSkip = $mkDrawer($cSkip, [1 => $lineRow(1, 10, 0)], ['can_undo_skip' => true]);
assert_true(in_array('undo_skip_dated_day', array_column(bakery_planning_drawer_actions($dSkip), 'action'), true), 'WS-2: a pending skipped order still offers undo skip');

// WS-3: the drawer's own generated date is named among the days that keep their quantities.
$dOwn = $dSame;
$dOwn['unchanged_dates'] = [$tomorrow];
assert_true(strpos(bakery_planning_render_drawer($dOwn, []), $h16(bakery_t('planning_console.notice_unchanged_days', ['dates' => bakery_planning_date_short($tomorrow)]))) !== false, 'WS-3: the unchanged-days note names the drawer date itself');

// c: drawer order and the single save pair.
$drOrder = bakery_planning_render_drawer($dChanged, []);
$posHist = strpos($drOrder, $h16(bakery_t('planning_console.drawer_history', ['day' => bakery_planning_day_param(bakery_planning_dow($tomorrow), true)])));
$posRoute = strpos($drOrder, '<h3>' . $h16(bakery_t('planning_console.drawer_route')));
$posLines = strpos($drOrder, '<h3>' . $h16(bakery_t('planning_console.drawer_lines')));
assert_true($posHist !== false && $posRoute !== false && $posLines !== false && $posHist < $posRoute && $posRoute < $posLines, 'c: the drawer shows history, then route, then products');
assert_eq(0, preg_match_all('/data-pc-action="(save_order|set_dated_quantity)"/', $drOrder), 'c: no per-row save buttons');
assert_true(substr_count($drOrder, 'data-pc-batch="standing"') === 1 && substr_count($drOrder, 'data-pc-batch="dated"') === 1, 'c: one save pair for the changed lines');
assert_true(preg_match_all('/<input [^>]*data-orig="\d+"[^>]*data-pc-line="1"/', $drOrder) === 2, 'c: each line has a standing and a dated input carrying data-orig');
assert_true(strpos($drOrder, 'data-confirm-many=') !== false && strpos($drOrder, '%COUNT%') !== false && strpos($drOrder, 'data-pc-zero="standing"') !== false, 'c: one batch confirm and the set-to-0 helper');
assert_true(strpos($drOrder, 'pc-drawer__summary') !== false, 'c: the drawer opens with a summary line');

// i: removing the standing route is a labelled, danger-styled action.
$routeRemove = array_values(array_filter(bakery_planning_drawer_actions($dSame), static function ($a) {
    return $a['action'] === 'save_route' && (int)$a['payload']['driver_id'] === 0;
}));
assert_true(count($routeRemove) === 1 && $routeRemove[0]['label_key'] === 'planning_console.action_remove_route' && ($routeRemove[0]['variant'] ?? '') === 'danger', 'i: the remove-route action has its own label and the danger variant');
assert_true(strpos(bakery_planning_render_drawer($dSame, []), 'pc-btn pc-btn--danger') !== false, 'i: it renders as a danger button');

// a: rail drawer buttons say what they open.
$insDrawer = bakery_planning_insight('R3a', 'R3a-9-2', 'high', 'planning_console.ins_gap_no_route', ['customer' => 'Amigos ', 'pieces' => 10, 'day' => 'Tuesday'], ['customer_id' => 9, 'date' => '2026-12-08', 'action' => bakery_planning_action_drawer(9, '2026-12-08') + ['label_key' => 'planning_console.action_review_drop']]);
$insHtml = bakery_planning_render_insight($insDrawer, []);
$wantLabel = $h16(bakery_t('planning_console.action_review_drop', ['customer' => 'Amigos', 'date' => bakery_planning_date_label('2026-12-08')]));
assert_true(strpos($insHtml, '>' . $wantLabel . '</a>') !== false && strpos($insHtml, 'aria-label="' . $wantLabel . '"') !== false, 'a: the rail drawer button names the action and the customer');

// b: rail grouped by rule, 3 shown per rule, the rest folded.
$railItems = [];
for ($i = 1; $i <= 5; $i++) {
    $railItems[] = bakery_planning_insight('R4', 'R4-' . $i, 'high', 'planning_console.ins_removed_open', ['customer' => 'C' . $i, 'date' => 'x', 'pieces' => $i * 10], ['n' => $i * 10]);
}
$railItems[] = bakery_planning_insight('R1', 'R1-1', 'high', 'planning_console.ins_closeout', ['driver' => 'D', 'closed' => 1, 'stops' => 10], ['n' => 10]);
$railHtml = bakery_planning_render_rail(['insights' => $railItems, 'owner_cards' => [], 'req' => $mStrip['req']], []);
assert_eq(6, substr_count($railHtml, 'data-pc-insight='), 'b: every insight is still in the rail');
$beforeMore = preg_replace('/<details class="pc-rail__more">.*?<\/details>/s', '', $railHtml);
assert_eq(4, substr_count($beforeMore, 'data-pc-insight='), 'b: 3 R4 items and the 1 R1 item show outside the fold');
assert_true(strpos($railHtml, $h16(bakery_planning_t('planning_console.show_more', ['count' => 2]))) !== false && strpos($railHtml, $h16(bakery_t('planning_console.rule_r4'))) !== false, 'b: the rule group has a heading and a "show 2 more" fold');
assert_true(strpos($beforeMore, 'data-pc-insight="R4-5"') !== false && strpos($beforeMore, 'data-pc-insight="R4-1"') === false, 'b: the items with the most at stake show first');
assert_true(preg_match('/<details class="pc-rail__more"[^>]*data-pc-rail-group/', $railHtml) !== 1, 'b: the inner fold is not a severity group');

// l: quiet cells print no state word.
$noneHtml = bakery_planning_render_cell($cellOf(['standing_qty' => [], 'standing_route_driver' => null]));
$inactHtml = bakery_planning_render_cell($cellOf(['customer' => ['id' => 9, 'name' => 'Fixture', 'is_active' => 0]]));
assert_true(strpos($noneHtml, 'pc-cell__state') === false && strpos($noneHtml, 'aria-label="Fixture, ' . $h16(bakery_planning_date_label($tomorrow)) . ', ' . $h16(bakery_t('planning_console.state_none'))) !== false, 'l: a none cell has no state word, the state stays in its aria-label');
assert_true(strpos($inactHtml, 'pc-cell__state') === false && strpos($inactHtml, $h16(bakery_t('planning_console.state_inactive'))) !== false, 'l: an inactive cell has no state word, the state stays in its aria-label');
assert_true(strpos(bakery_planning_render_cell($cellOf(['order' => $mkOrder(['pcs' => 8]), 'lines' => [$line(1, 8)]])), 'pc-cell__state') !== false, 'l: an exception still prints its state');

// d: count strings pick the singular, in English and Spanish.
$unpricedMark = bakery_planning_render_cell($cellOf(['order' => $mkOrder(['unpriced_lines' => 3]), 'lines' => [$line(1, 10)]]));
assert_true(strpos($unpricedMark, $h16(bakery_planning_t('planning_console.flag_unpriced', ['count' => 3]))) !== false, 'd: the unpriced mark carries the real line count');
$singularCheck = static function (string $locale) use ($h16): array {
    $_SESSION['locale'] = $locale;
    bakery_reset_locale_cache();
    $texts = [
        bakery_planning_n('stops', 1), bakery_planning_n('pieces', 1), bakery_planning_n('visits', 1), bakery_planning_n('orders', 1),
        bakery_planning_t('planning_console.flag_unpriced', ['count' => 1]),
        bakery_planning_t('planning_console.flag_route_empty', ['count' => 1]),
        bakery_planning_t('planning_console.flag_carry', ['count' => 1]),
        bakery_planning_t('planning_console.ins_unpriced', ['count' => 1, 'date' => 'x']),
        bakery_planning_t('planning_console.zone_customers', ['count' => 1]),
        bakery_planning_t('planning_console.history_photos', ['count' => 1]),
        bakery_t('planning_console.driver_load', ['stops' => bakery_planning_n('stops', 1), 'pieces' => bakery_planning_n('pieces', 40)]),
        bakery_t('planning_console.ins_light_route', ['driver' => 'Juan', 'stops' => bakery_planning_n('stops', 1), 'day' => bakery_planning_day_param(3)]),
        bakery_t('planning_console.ins_fill_rate', ['with' => 1, 'total' => bakery_planning_n('visits', 1)]),
    ];
    return $texts;
};
$enTexts = implode(' | ', $singularCheck('en'));
assert_true(preg_match('/\b1 (stops|lines|pcs|visits|orders|customers|photos|route stops|unverified carries)\b/', $enTexts) !== 1, 'd: English count 1 is singular: ' . $enTexts);
$esTexts = implode(' | ', $singularCheck('es'));
assert_true(preg_match('/\b1 (paradas|líneas|piezas|visitas|pedidos|clientes|fotos|pendientes)\b/u', $esTexts) !== 1, 'd: Spanish count 1 is singular: ' . $esTexts);
assert_true(strpos($esTexts, '1 parada') !== false && strpos($esTexts, '1 línea sin precio') !== false && strpos($esTexts, 'miércoles') !== false, 'd: Spanish reads 1 parada, 1 línea sin precio and a lower-case weekday');

// j: Spanish dates and weekdays read as Spanish.
assert_eq('24 de octubre', bakery_planning_date_short('2026-10-24'), 'j: Spanish short date is "24 de octubre"');
assert_eq('mié 2 de diciembre', bakery_planning_date_label('2026-12-02'), 'j: Spanish date label is "mié 2 de diciembre"');
assert_eq('7 dic', bakery_planning_date_compact('2026-12-07'), 'j: Spanish column date is "7 dic"');
assert_true(bakery_planning_day_param(6, true) === 'sábados' && bakery_planning_day_param(7, true) === 'domingos' && bakery_planning_day_param(4, true) === 'jueves' && bakery_planning_day_param(6) === 'sábado', 'j: Spanish weekday params are lower case, with sábados and domingos in the plural');
$esSpark = bakery_planning_sparkline_svg([0 => ['from' => '2026-10-07', 'to' => '2026-10-13', 'ordered' => 0, 'kept' => null, 'hatched' => false]]);
assert_true(strpos($esSpark, 'Sin registro se quedaron') === false && strpos($esSpark, 'Semana del 7 de octubre') !== false, 'j: the Spanish sparkline title for an unknown kept reads as Spanish');
$_SESSION['locale'] = 'en';
bakery_reset_locale_cache();
assert_eq('Wed December 2', bakery_planning_date_label('2026-12-02'), 'j: English date label is unchanged');
$enSpark = bakery_planning_sparkline_svg([0 => ['from' => '2026-10-07', 'to' => '2026-10-13', 'ordered' => 5, 'kept' => null, 'hatched' => false]]);
assert_true(strpos($enSpark, 'Not recorded kept') === false && strpos($enSpark, $h16(bakery_t('planning_console.sparkline_bar_no_kept', ['date' => 'October 7', 'pieces' => '5']))) !== false, 'j: the English sparkline title for an unknown kept says kept not recorded');

// k: the carry button says what it does; the result line carries the condition.
$mCarry = $mStrip;
$mCarry['carry_today'] = true;
$mCarry['strip'] = [$T0 => $stripDay(['is_past' => false, 'is_today' => true, 'closed_nc' => null, 'confirmed_value' => null])];
$carryHtml = bakery_planning_render_strip($mCarry, []);
assert_true(strpos($carryHtml, '>' . $h16(bakery_t('planning_console.carry_tonight_button')) . '</button>') !== false && strpos($carryHtml, 'data-tpl-unavailable=') !== false && strpos($carryHtml, 'data-tpl-stops-one=') !== false, 'k: the carry button is an action, with singular templates and a not-ready text');

// m: filter labels name the field, the first option says "all".
$mHead = ['req' => $mStrip['req'] + ['q' => ''], 'today' => $T0, 'trust' => null, 'zone_catalog' => [], 'zone_names' => [], 'drivers' => []];
$headHtml = bakery_planning_render_header($mHead, []);
assert_true(strpos($headHtml, '<span>' . $h16(bakery_t('planning_console.filter_zone')) . '</span>') !== false && substr_count($headHtml, $h16(bakery_t('planning_console.filter_zone_all'))) === 1, 'm: the zone filter is labelled Zone, "All zones" is only the first option');
assert_true(strpos($headHtml, '<span>' . $h16(bakery_t('planning_console.filter_driver')) . '</span>') !== false && substr_count($headHtml, $h16(bakery_t('planning_console.filter_driver_all'))) === 1, 'm: the driver filter is labelled Driver');

// e, h: CSS fits 7 columns beside the rail at 1280px and keeps the day heads and loads in view.
$css = str_replace("\r\n", "\n", (string)@file_get_contents($root . '/css/planning_console.css'));
$p1024 = strpos($css, "@media (min-width: 1024px) {\n  .pc-body {");
$p1280 = strpos($css, "@media (min-width: 1280px) {\n  .pc {\n    --pc-rowhead-w: 220px;");
assert_true($p1024 !== false && $p1280 !== false && $p1280 > $p1024 && strpos($css, 'grid-template-columns: minmax(0, 1fr) 260px;') !== false && strpos($css, '.pc-matrix thead th.pc-col {') !== false, 'e: the 1280px 7-column rule comes after the 1024px rail rule and lets the day heads wrap');
assert_true(strpos($css, ".pc-matrix-wrap[data-pc-matrix] {\n    max-height: calc(100vh - 140px);") !== false && strpos($css, '.pc-matrix tfoot .pc-foot__label {') !== false, 'h: the matrix scrolls in its own box so the day heads and the driver loads stick');
assert_true(strpos($css, '.pc-cell--none .pc-cell__state') === false && strpos($css, '.pc-btn--danger') !== false, 'l, i: no dead none-label rule; a danger button style exists');

// Every singular key has its plural base, in both languages, with the same placeholders.
$enAll = require $root . '/lang/en.php';
$esAll = require $root . '/lang/es.php';
$phs = static function (string $s): array {
    preg_match_all('/:([a-z_]+)/', $s, $pm);
    $p = array_values(array_unique($pm[1]));
    sort($p);
    return $p;
};
$oneOk = true;
foreach ($enAll as $k => $v) {
    if (strpos((string)$k, 'planning_console.') !== 0 || substr((string)$k, -4) !== '_one') {
        continue;
    }
    $base = substr((string)$k, 0, -4);
    $many = isset($enAll[$base]) ? $base : $base . '_many';
    $ok = isset($esAll[$k], $enAll[$many], $esAll[$many]) && $phs((string)$v) === $phs((string)$enAll[$many]) && $phs((string)$esAll[$k]) === $phs((string)$esAll[$many]);
    if (!$ok) {
        echo "  singular key mismatch: $k\n";
    }
    $oneOk = $oneOk && $ok;
}
assert_true($oneOk, 'every planning_console *_one key has its plural in en and es with the same placeholders');

echo "\n=== A17 v2 lenses: request, windows, links, rail ===\n";
assert_eq(['today', 'week', 'plan', 'kitchen', 'results'], bakery_planning_lenses(), 'five lenses, in bar order');
assert_eq('today', bakery_planning_parse_request([], $T0)['lens'], 'no lens opens the today lens');
foreach (['evil', '', 'WEEK', ['x']] as $bad) {
    assert_eq('today', bakery_planning_parse_request(['lens' => $bad], $T0)['lens'], 'unknown lens falls back to today: ' . json_encode($bad));
}
foreach (bakery_planning_lenses() as $l) {
    assert_eq($l, bakery_planning_parse_request(['lens' => $l], $T0)['lens'], "lens $l is kept");
}
$wPlan = bakery_planning_window($T0, 'next', $T0, 'plan');
assert_true($wPlan['plan_from'] === '2026-11-30' && $wPlan['plan_to'] === '2026-12-27', 'plan grid is 4 weeks from the Monday of D');
assert_true($wPlan['model_to'] >= $wPlan['plan_to'] && $wPlan['series_to'] >= $wPlan['plan_to'], 'plan reads orders and the series to the end of its grid');
$wKit = bakery_planning_window($T0, 'next', $T0, 'kitchen');
assert_true($wKit['lines_from'] === $T0 && $wKit['lines_to'] === '2026-12-10', 'kitchen reads lines to D+9 (a Friday run on D+6 covers Monday)');
$wRes = bakery_planning_window($T0, 'next', $T0, 'results');
assert_eq('2026-09-07', $wRes['model_from'], 'results start on the Monday 12 weeks before D\'s week');
assert_eq(bakery_planning_date_range($T0, '2026-12-07'), bakery_planning_window($T0, 'last', $T0, 'today')['matrix_dates'], 'only the week lens has a last-7-days span');
$mLink = ['lens' => 'plan', 'req' => ['date' => $T0, 'span' => 'last', 'view' => 'zones', 'zone' => '', 'driver_id' => 0, 'state' => 'carry', 'q' => 'Casa']];
$hPlan = bakery_planning_self_link($mLink);
assert_true(strpos($hPlan, 'lens=plan') !== false && strpos($hPlan, 'q=Casa') !== false, 'self link keeps the lens and the search');
assert_true(strpos($hPlan, 'span=') === false && strpos($hPlan, 'view=') === false && strpos($hPlan, 'state=') === false, 'span, view and state belong to the week lens only');
$hWeek = bakery_planning_self_link(['lens' => 'week'] + $mLink);
assert_true(strpos($hWeek, 'lens=week') !== false && strpos($hWeek, 'span=last') !== false && strpos($hWeek, 'view=zones') !== false && strpos($hWeek, 'state=carry') !== false, 'week self link keeps span, view and state');
$hToday = bakery_planning_self_link(['lens' => 'today'] + $mLink);
assert_true(strpos($hToday, 'lens=') === false, 'the today lens is the default and leaves lens out of its links');
assert_true(strpos(bakery_planning_self_link($mLink, ['lens' => 'week', 'date' => '2026-12-04']), 'date=2026-12-04') !== false, 'a card can open the week lens at its date');
assert_eq([], bakery_planning_lens_rules('kitchen'), 'kitchen has no rail');
assert_eq(null, bakery_planning_lens_rules('week'), 'week shows every rule');
assert_true(in_array('R1', bakery_planning_lens_rules('today'), true) && !in_array('R5', bakery_planning_lens_rules('today'), true), 'today shows close-out, not lapsing');
assert_true(!in_array('R2', bakery_planning_lens_rules('results'), true) && in_array('R9', bakery_planning_lens_rules('results'), true), 'results shows the history rules');
$insFix = [
    bakery_planning_insight('R3a', 'a', 'medium', 'k', [], ['date' => '2026-12-02']),
    bakery_planning_insight('R3a', 'b', 'medium', 'k', [], ['date' => '2026-12-03']),
    bakery_planning_insight('R5', 'c', 'medium', 'k'),
    bakery_planning_insight('R1', 'd', 'high', 'k', [], ['date' => '2026-11-30']),
];
assert_eq(['a', 'd'], array_column(bakery_planning_lens_insights($insFix, 'today', $T0), 'id'), 'today keeps date rules up to D+1 and drops other rules');
assert_eq(['a', 'b', 'c', 'd'], array_column(bakery_planning_lens_insights($insFix, 'week', $T0), 'id'), 'week keeps every insight');
assert_eq([], bakery_planning_lens_insights($insFix, 'kitchen', $T0), 'kitchen keeps none');

echo "\n=== A18 v2 lenses: planned state and confirm text ===\n";
$c = $cellOf(['date' => '2026-12-09', 'order' => $mkOrder(['order_date' => '2026-12-09', 'assignment_id' => null, 'driver_id' => null, 'delivery_status' => null]), 'lines' => [$line(1, 10)]]);
assert_eq('planned', $c['state'], 'an order past the horizon with no driver yet routes to its standing driver: planned');
$c = $cellOf(['order' => $mkOrder(['assignment_id' => null, 'driver_id' => null, 'delivery_status' => null]), 'lines' => [$line(1, 10)]]);
assert_eq('unrouted', $c['state'], 'on a generated date the same order is unrouted');
$c = $cellOf(['date' => '2026-12-09', 'standing_route_driver' => null, 'order' => $mkOrder(['order_date' => '2026-12-09', 'assignment_id' => null, 'driver_id' => null, 'delivery_status' => null]), 'lines' => [$line(1, 10)]]);
assert_eq('unrouted', $c['state'], 'past the horizon with no standing driver it stays unrouted');
assert_eq(bakery_t('planning_console.state_planned'), bakery_planning_state_text(['state' => 'planned'] + $c), 'planned has its own words');
foreach (['en' => $en, 'es' => $es] as $lc => $cat) {
    assert_true(isset($cat['planning_console.confirm_standing_ahead']) && strpos($cat['planning_console.confirm_standing_ahead'], ':day') !== false, "$lc: the standing confirm says which weekday and that generated days keep their quantity");
}

echo "\n=== A19 v2 lenses: demand rule ===\n";
$dW = '2026-12-02'; // Wednesday, generated
$mkO = static function (int $id, int $cid, string $d, int $pcs, array $o = []) use ($mkOrder): array {
    return $mkOrder(array_merge(['id' => $id, 'customer_id' => $cid, 'order_date' => $d, 'pcs' => $pcs, 'n_lines' => $pcs > 0 ? 1 : 0], $o));
};
$dOrders = [
    $mkO(1, 1, $dW, 30),
    $mkO(3, 3, $dW, 12, ['carry_id' => 5, 'carry_source_date' => '2026-12-01']),
    $mkO(4, 4, $dW, 0, ['n_lines' => 0, 'assignment_id' => 802, 'driver_id' => 1]),
    $mkO(5, 5, $dW, 0, ['n_lines' => 2]),
    $mkO(6, 6, $dW, 4, ['assignment_id' => null, 'driver_id' => null, 'delivery_status' => null]),
];
$dCore = [
    'customers' => [1 => ['id' => 1], 2 => ['id' => 2], 3 => ['id' => 3], 4 => ['id' => 4], 5 => ['id' => 5], 6 => ['id' => 6], 7 => ['id' => 7]],
    'orders_idx' => bakery_planning_index_orders($dOrders),
    'lines_by_order' => [1 => [$line(10, 20), $line(11, 10)], 6 => [$line(11, 4)]],
    'lines_from' => $dW,
    'lines_to' => '2026-12-10',
    'standing' => [
        'qty' => [1 => [3 => [10 => 5]], 2 => [3 => [10 => 8]], 4 => [3 => [10 => 6]], 5 => [3 => [10 => 9]], 7 => [3 => [10 => 7]]],
        'pcs' => [1 => [3 => 5], 2 => [3 => 8], 4 => [3 => 6], 5 => [3 => 9], 7 => [3 => 7]],
        'route' => [2 => [3 => 4], 4 => [3 => 4]],
        'active' => [7 => false],
    ],
    'absence' => [],
    'series' => [$dW => ['not_generated' => false], '2026-11-25' => ['not_generated' => false]],
];
$dm = bakery_planning_demand_for_date($dCore, $dW, $T0, '2026-12-07');
assert_eq('committed', $dm['basis'], 'a generated date is on the books');
assert_eq([10 => 26, 11 => 14], (function ($p) { ksort($p); return $p; })($dm['products']), 'dated lines beat standing; the empty shell adds its standing; the emptied order adds nothing');
assert_eq(34, $dm['dated_pcs'], 'dated pieces are the dated orders only');
assert_eq([10 => 6], $dm['forecast_products'], 'the empty shell is the only standing on a generated date');
assert_true($dm['missing'] === 1 && $dm['missing_pcs'] === 8, 'standing with no order on a generated date is missing, not baked');
assert_true($dm['carry_orders'] === 1 && $dm['carry_pcs'] === 12 && !isset($dm['by_customer'][3]), 'carried copies are apart and out of the totals');
assert_true($dm['shell'] === 1 && $dm['shell_pcs'] === 6 && $dm['by_customer'][4]['basis'] === 'shell', 'an empty shell counts standing, labelled apart');
assert_true(!isset($dm['by_customer'][5]), 'an order emptied to 0 wins over standing');
assert_true($dm['unrouted'] === 1 && $dm['unrouted_pcs'] === 4 && $dm['by_customer'][6]['routed'] === false, 'an order with no driver is still baked, flagged unrouted');
assert_true(!isset($dm['by_customer'][7]), 'an inactive customer never forecasts');
$dCore['series'][$dW]['not_generated'] = true;
$dmNg = bakery_planning_demand_for_date($dCore, $dW, $T0, '2026-12-07');
assert_true($dmNg['basis'] === 'forecast' && $dmNg['missing'] === 0 && $dmNg['by_customer'][2]['basis'] === 'forecast', 'a date the generator has not filled forecasts standing instead of missing');
$dmF = bakery_planning_demand_for_date($dCore, '2026-12-09', $T0, '2026-12-07');
assert_true($dmF['basis'] === 'forecast' && $dmF['dated_pcs'] === 0 && $dmF['forecast_pcs'] === 5 + 8 + 6 + 9, 'past the horizon every active standing customer forecasts');
assert_true($dmF['by_customer'][1]['routed'] === false && $dmF['by_customer'][2]['driver_id'] === 4, 'forecast stops take the standing driver');
$dmP = bakery_planning_demand_for_date($dCore, '2026-11-25', $T0, '2026-12-07');
assert_true($dmP['basis'] === 'past' && $dmP['forecast_pcs'] === 0 && $dmP['missing'] === 0, 'a past date never forecasts and never calls anyone missing');

echo "\n=== A20 v2 lenses: bands, own max, reliability, bake runs ===\n";
$wedSeries = [];
$wedOrders = [];
for ($k = 1; $k <= 9; $k++) {
    $d = bakery_planning_add_days($dW, -7 * $k);
    $wedSeries[$d] = ['orders_nc' => 10, 'pcs' => 100, 'standing_pcs_forecast' => 100, 'under_recorded' => $k === 2];
}
$wedSeries['2026-11-24'] = ['orders_nc' => 5, 'pcs' => 50, 'standing_pcs_forecast' => 50, 'under_recorded' => false];
assert_eq(['2026-11-25', '2026-11-11', '2026-11-04'], bakery_planning_clean_dates($wedSeries, $dW, 3, 3), 'clean dates skip the under-recorded week and other weekdays');
$riderPcs = [1 => 10, 3 => 20, 4 => 30, 5 => 40];
foreach ($riderPcs as $k => $pcs) {
    $d = bakery_planning_add_days($dW, -7 * $k);
    $wedOrders[] = $mkO(100 + $k, 9, $d, $pcs);
    $wedOrders[] = $mkO(200 + $k, 1, $d, 500);
    $wedOrders[] = $mkO(300 + $k, 8, $d, 70, ['carry_id' => 9]);
}
$wedOrders[] = $mkO(400, 9, bakery_planning_add_days($dW, -14), 999);
$band = bakery_planning_extras_band($wedOrders, $dCore['standing'], $wedSeries, 3, $dW, $th);
assert_eq(4, $band['n'], 'the band reads the last 4 clean same weekdays');
assert_eq(25, $band['pcs'], 'the band is the median of off-standing pieces (standing customers and carries left out)');
assert_true(isset($band['riders'][9]) && $band['riders'][9]['hits'] === 4 && !isset($band['riders'][8]), 'riders are off-standing customers seen at least twice, never carries');
$ownOrders = [
    $mkO(1, 1, '2026-11-25', 5), $mkO(2, 2, '2026-11-25', 5), $mkO(3, 3, '2026-11-25', 5),
    $mkO(9, 9, '2026-11-25', 5, ['carry_id' => 1]), $mkO(10, 10, '2026-11-25', 5, ['assignment_id' => null, 'driver_id' => null]),
    $mkO(11, 4, '2026-11-11', 5, ['driver_id' => 1]),
];
for ($i = 0; $i < 5; $i++) {
    $ownOrders[] = $mkO(20 + $i, 20 + $i, '2026-11-18', 5);
}
for ($i = 0; $i < 6; $i++) {
    $ownOrders[] = $mkO(40 + $i, 40 + $i, '2026-09-30', 5);
}
$own = bakery_planning_driver_own_max($ownOrders, $wedSeries, $dW, $th);
assert_eq(['max' => 3, 'days' => 1], $own[4], 'own max counts routed non-carry stops on clean days in the last 56 (under-recorded and older days out)');
assert_eq(['max' => 1, 'days' => 1], $own[1], 'each driver has their own max');
$relSeries = static function (int $actual) use ($dW, $th): array {
    $s = [];
    for ($k = 1; $k <= (int)$th['typical_dates']; $k++) {
        $s[bakery_planning_add_days($dW, -7 * $k)] = ['orders_nc' => 10, 'pcs' => $actual, 'standing_pcs_forecast' => 100, 'under_recorded' => false];
    }
    return $s;
};
assert_eq('firm', bakery_planning_reliability($relSeries(101), 3, $dW, $th)['word'], 'within 3% is firm');
assert_eq('usually', bakery_planning_reliability($relSeries(105), 3, $dW, $th)['word'], 'within 8% usually holds');
assert_eq('extras', bakery_planning_reliability($relSeries(120), 3, $dW, $th)['word'], 'beyond 8% extras are likely');
$thin = array_slice($relSeries(100), 0, (int)$th['typical_min'] - 1, true);
assert_eq(null, bakery_planning_reliability($thin, 3, $dW, $th)['word'], 'too few clean weeks gives no word');
assert_eq([5 => '2026-11-30'], bakery_planning_new_customers([$mkO(1, 5, '2026-11-30', 3), $mkO(2, 6, '2026-11-01', 3), $mkO(3, 6, '2026-11-30', 3), $mkO(4, 7, '2026-11-30', 0)], '2026-09-08', '2026-11-03'), 'new means a first order on or after the cut-off');
$runOrders = [$mkO(1, 1, '2026-12-05', 13), $mkO(2, 1, '2026-12-07', 4), $mkO(3, 2, '2026-12-05', 9, ['carry_id' => 3])];
$runM = [
    'today' => $T0,
    'horizon_end' => '2026-12-07',
    'lens_data' => ['products' => [
        10 => ['id' => 10, 'name' => 'Concha', 'dough' => 'Sweet', 'line' => 'Pan Dulce', 'line_sort' => 1, 'family' => 'daily'],
        20 => ['id' => 20, 'name' => 'Country', 'dough' => 'Levain', 'line' => 'Sour Flour', 'line_sort' => 2, 'family' => 'sour_flour'],
    ]],
    'core' => [
        'customers' => [1 => ['id' => 1], 2 => ['id' => 2]],
        'orders_idx' => bakery_planning_index_orders($runOrders),
        'lines_by_order' => [1 => [$line(10, 10), $line(20, 3)], 2 => [$line(10, 4)], 3 => [$line(10, 9)]],
        'lines_from' => '2026-12-04',
        'lines_to' => '2026-12-10',
        'standing' => ['qty' => [], 'pcs' => [], 'route' => [], 'active' => []],
        'absence' => [],
        'series' => ['2026-12-05' => ['not_generated' => false], '2026-12-06' => ['not_generated' => false], '2026-12-07' => ['not_generated' => false]],
    ],
];
$runs = bakery_planning_kitchen_runs($runM, '2026-12-04', '2026-12-04');
assert_eq(2, count($runs), 'Friday bakes one daily run and one Sour Flour run');
assert_true($runs[0]['family'] === 'daily' && $runs[0]['covers'] === ['2026-12-05', '2026-12-06', '2026-12-07'] && $runs[0]['pcs'] === 14, 'the Friday daily run covers Saturday to Monday, carries out');
$routeLoad = bakery_planning_manager_route_load([
    4 => [
        ['daily_order_id' => 1, 'delivery_status' => 'delivered'],
        ['daily_order_id' => 2, 'delivery_status' => 'cancelled', 'delivery_confirmed_at' => '2026-12-04 10:00:00'],
        ['daily_order_id' => 3, 'delivery_status' => 'pending'],
    ],
], [1 => 5, 2 => 7, 3 => 4]);
assert_eq([4 => ['stops' => 3, 'pcs' => 16, 'closed' => 1]], $routeLoad, 'Manager\'s rows give stops, pieces and closed from one set; a skipped row is a stop, never closed');
assert_true($runs[1]['family'] === 'sour_flour' && $runs[1]['covers'] === ['2026-12-05', '2026-12-06'] && $runs[1]['pcs'] === 3, 'the Friday Sour Flour run covers Saturday and Sunday, its own products only');
assert_true($runs[0]['basis'] === 'committed' && $runs[0]['groups'][0]['line'] === 'Pan Dulce', 'runs carry their basis and pieces by line');
assert_true(bakery_planning_kitchen_runs($runM, '2026-12-05', '2026-12-05') === [], 'no run bakes on a Saturday');

echo "\n=== A-today cockpit: yesterday closed, on the road, tomorrow ready, tonight's bake, next 7 days (no DB) ===\n";
// A hand-built model: today and D are Wed 2 Dec 2026, generation has filled through Fri 4 Dec.
// Driver 5 and customer 2 are named like an injection. Customer 4 has a carried copy on Tue 1 Dec.
$tdToday = '2026-12-02';
$tdHorizon = '2026-12-04';
$tdOrder = static function (array $row): array {
    return bakery_planning_normalize_order($row + [
        'status' => 'pending', 'standing_fill_blocked' => 0, 'ordered_value' => 0, 'unpriced_lines' => 0,
        'assignment_id' => null, 'driver_id' => null, 'carry_id' => null, 'removal_id' => null, 'n_lines' => 1,
    ]);
};
$tdOrders = [
    // Tue 1 Dec (D-1): driver 5 closed one of two, driver 6 closed none, one carried copy.
    $tdOrder(['id' => 201, 'customer_id' => 1, 'order_date' => '2026-12-01', 'pcs' => 10, 'ordered_value' => 20, 'assignment_id' => 1, 'driver_id' => 5,
        'delivery_status' => 'delivered', 'delivery_confirmed_at' => '2026-12-01 10:00:00', 'delivery_order_total' => 50.5]),
    $tdOrder(['id' => 202, 'customer_id' => 2, 'order_date' => '2026-12-01', 'pcs' => 5, 'ordered_value' => 10, 'assignment_id' => 2, 'driver_id' => 5]),
    $tdOrder(['id' => 203, 'customer_id' => 3, 'order_date' => '2026-12-01', 'pcs' => 7, 'ordered_value' => 14, 'assignment_id' => 3, 'driver_id' => 6]),
    $tdOrder(['id' => 204, 'customer_id' => 4, 'order_date' => '2026-12-01', 'pcs' => 9, 'ordered_value' => 18, 'assignment_id' => 4, 'driver_id' => 6,
        'carry_id' => 77, 'carry_source_date' => '2026-11-30']),
    // Wed 2 Dec (D): driver 6 has two stops against an own max of one; customer 2 has no driver.
    $tdOrder(['id' => 205, 'customer_id' => 1, 'order_date' => '2026-12-02', 'pcs' => 10, 'ordered_value' => 24, 'assignment_id' => 5, 'driver_id' => 5]),
    $tdOrder(['id' => 206, 'customer_id' => 2, 'order_date' => '2026-12-02', 'pcs' => 4, 'ordered_value' => 8]),
    $tdOrder(['id' => 210, 'customer_id' => 3, 'order_date' => '2026-12-02', 'pcs' => 2, 'ordered_value' => 4, 'assignment_id' => 10, 'driver_id' => 6]),
    $tdOrder(['id' => 211, 'customer_id' => 4, 'order_date' => '2026-12-02', 'pcs' => 3, 'ordered_value' => 6, 'assignment_id' => 11, 'driver_id' => 6]),
    // Thu 3 Dec (D+1): one unpriced line, one empty routed order, one order with no driver.
    $tdOrder(['id' => 207, 'customer_id' => 1, 'order_date' => '2026-12-03', 'pcs' => 8, 'ordered_value' => 0, 'unpriced_lines' => 1, 'assignment_id' => 7, 'driver_id' => 5]),
    $tdOrder(['id' => 208, 'customer_id' => 3, 'order_date' => '2026-12-03', 'pcs' => 0, 'n_lines' => 0, 'assignment_id' => 8, 'driver_id' => 6]),
    $tdOrder(['id' => 209, 'customer_id' => 2, 'order_date' => '2026-12-03', 'pcs' => 3, 'ordered_value' => 6]),
];
$tdLines = [];
foreach ([205 => 10, 206 => 4, 210 => 2, 211 => 3, 207 => 8, 209 => 3] as $tdOid => $tdQ) {
    $tdLines[$tdOid] = [['daily_order_id' => $tdOid, 'product_id' => 10, 'quantity' => $tdQ, 'unit_price' => null, 'line_total' => null]];
}
$tdStanding = bakery_planning_index_standing([
    ['customer_id' => 1, 'dow' => 3, 'product_id' => 10, 'quantity' => 10],
    ['customer_id' => 1, 'dow' => 4, 'product_id' => 10, 'quantity' => 8],
    ['customer_id' => 2, 'dow' => 3, 'product_id' => 10, 'quantity' => 4],
    ['customer_id' => 3, 'dow' => 4, 'product_id' => 10, 'quantity' => 6],
    ['customer_id' => 4, 'dow' => 6, 'product_id' => 10, 'quantity' => 20],
], [
    ['id' => 1, 'customer_id' => 1, 'dow' => 3, 'driver_id' => 5, 'route_order' => 1],
    ['id' => 2, 'customer_id' => 1, 'dow' => 4, 'driver_id' => 5, 'route_order' => 1],
    ['id' => 3, 'customer_id' => 3, 'dow' => 4, 'driver_id' => 6, 'route_order' => 1],
    ['id' => 4, 'customer_id' => 4, 'dow' => 6, 'driver_id' => 6, 'route_order' => 1],
]);
$tdCustomers = [];
foreach ([1, 2, 3, 4] as $tdCid) {
    $tdCustomers[$tdCid] = ['id' => $tdCid, 'name' => $tdCid === 2 ? '<b>"x\'' : 'Store ' . $tdCid, 'is_active' => 1, 'zone_label' => ''];
    $tdStanding['active'][$tdCid] = true;
}
$tdDrivers = [5 => ['id' => 5, 'name' => '<b>"x\''], 6 => ['id' => 6, 'name' => 'Ana']];
$tdIdx = bakery_planning_index_orders($tdOrders);
$tdSeries = bakery_planning_series($tdOrders, bakery_planning_date_range('2026-11-01', '2026-12-15'), $tdStanding, [], $tdToday, $tdHorizon);
$tdSeries['2026-11-19']['under_recorded'] = true;
$tdMatrix = bakery_planning_date_range('2026-12-02', '2026-12-08');
$tdRows = [];
foreach ($tdCustomers as $tdCid => $tdC) {
    $tdCells = [];
    foreach ($tdMatrix as $tdD) {
        $tdDow = bakery_planning_dow($tdD);
        $tdO = $tdIdx[$tdCid][$tdD] ?? null;
        $tdCells[$tdD] = bakery_planning_cell([
            'customer' => $tdC, 'date' => $tdD, 'dow' => $tdDow, 'today' => $tdToday, 'horizon_end' => $tdHorizon,
            'not_generated' => !empty($tdSeries[$tdD]['not_generated']),
            'standing_qty' => $tdStanding['qty'][$tdCid][$tdDow] ?? [],
            'standing_route_driver' => $tdStanding['route'][$tdCid][$tdDow] ?? null,
            'order' => $tdO, 'lines' => $tdO !== null ? ($tdLines[(int)$tdO['id']] ?? []) : [],
            'absence' => [], 'photo_day' => null, 'drivers' => $tdDrivers,
        ]);
    }
    $tdRows[$tdCid] = ['customer' => $tdC, 'cells' => $tdCells, 'summary' => null];
}
// Footers the way the build makes them: every cell with a driver, not skipped, inactive, carried or empty.
$tdFooters = array_fill_keys($tdMatrix, []);
foreach ($tdRows as $tdRow) {
    foreach ($tdRow['cells'] as $tdD => $tdCell) {
        if ($tdCell['driver_id'] === null || in_array($tdCell['state'], ['skipped', 'inactive', 'carry', 'none'], true)) {
            continue;
        }
        $tdF = &$tdFooters[$tdD][(int)$tdCell['driver_id']];
        $tdF = $tdF ?? ['stops' => 0, 'pcs' => 0, 'over_max' => false, 'finish' => null, 'over_time' => false];
        $tdF['stops']++;
        $tdF['pcs'] += (int)$tdCell['eff_qty'];
        unset($tdF);
    }
}
$tdFooters['2026-12-02'][5]['finish'] = '1:30 PM';
$tdM = [
    'req' => bakery_planning_parse_request(['lens' => 'today', 'date' => $tdToday], $tdToday),
    'lens' => 'today',
    'today' => $tdToday,
    'horizon_end' => $tdHorizon,
    'window' => ['model_to' => '2026-12-08'],
    'th' => bakery_planning_thresholds(),
    'drivers' => $tdDrivers,
    'core' => [
        'customers' => $tdCustomers,
        'orders' => $tdOrders,
        'orders_idx' => $tdIdx,
        'lines_by_order' => $tdLines,
        'lines_from' => '2026-12-02',
        'lines_to' => '2026-12-08',
        'standing' => $tdStanding,
        'absence' => [],
        'series' => $tdSeries,
        'photo_days' => [1 => ['2026-12-01' => ['n' => 2, 'n_after' => 1, 'n_before' => 1, 'n_pod' => 1]]],
        'rows_all' => $tdRows,
    ],
    'strip' => $tdSeries,
    'footers' => $tdFooters,
    'carry_today' => true,
    'lens_data' => ['products' => [
        10 => ['id' => 10, 'name' => 'Concha', 'dough' => 'Concha', 'line' => 'Pan Dulce', 'line_sort' => 1, 'family' => 'daily'],
    ]],
];

assert_eq(['value' => null, 'partial' => false, 'unpriced' => 2], bakery_planning_today_ordered_value(['ordered_value' => 0.0, 'unpriced_lines' => 2]), 'today: an order with every line unpriced has no value, never $0');
assert_eq(['value' => null, 'partial' => false, 'unpriced' => 0], bakery_planning_today_ordered_value(['ordered_value' => null]), 'today: a date with no priced order has no value');
assert_eq(['value' => 12.5, 'partial' => true, 'unpriced' => 1], bakery_planning_today_ordered_value(['ordered_value' => 12.5, 'unpriced_lines' => 1]), 'today: some unpriced lines make the stored value a floor');

$tdModel = bakery_planning_today_model($tdM);
assert_eq('2026-12-03', $tdModel['built_through'], 'today: orders built through the last generated date with orders');
assert_eq(null, bakery_planning_today_built_through($tdSeries, $tdHorizon, '2026-11-24'), 'today: no built-through line when the loaded orders stop before the horizon');

// 1. Yesterday closed?
$tdC = $tdModel['closed'];
$tdByDriver = [];
foreach ($tdC['drivers'] as $tdR) {
    $tdByDriver[(int)$tdR['driver_id']] = $tdR;
}
assert_eq([3, 1], [$tdC['stops'], $tdC['closed']], 'today: yesterday counts routed stops with the carried copy left out (3, not 4)');
assert_eq([1, 9], [$tdC['carry_orders'], $tdC['carry_pcs']], 'today: the carried copy is counted apart');
assert_eq([2, 1, 1, 1], [$tdByDriver[5]['stops'], $tdByDriver[5]['closed'], $tdByDriver[5]['open'], $tdByDriver[5]['confirmed']], 'today: driver 5 closed one of two');
assert_eq(50.5, $tdByDriver[5]['confirmed_value'], 'today: confirmed money is the stored confirmed total, not the ordered value');
assert_true($tdByDriver[5]['photo_day'] && $tdByDriver[5]['photo_stops'] === 1, 'today: a stop with photos makes a photo day');
assert_eq(['not_recorded', 'warn', 0], [$tdByDriver[6]['state'], $tdByDriver[6]['tone'], $tdByDriver[6]['closed']], 'today: a driver with stops and nothing closed is not recorded, in warn');
assert_true($tdByDriver[6]['confirmed_value'] === null && $tdByDriver[6]['photo_day'] === false, 'today: no confirmed money stays null, never $0');
assert_eq('not_yet', bakery_planning_today_closed($tdM, '2026-12-02')['state'], 'today: a day not over yet has nothing to close');
assert_eq('not_recorded', bakery_planning_today_closed($tdM, '2026-11-19')['state'], 'today: an under-recorded day with no stops is not recorded, never 0');

// 2. Today on the road.
$tdRoad = $tdModel['road'];
$tdRd = [];
foreach ($tdRoad['drivers'] as $tdR) {
    $tdRd[(int)$tdR['driver_id']] = $tdR;
}
assert_eq('committed', $tdRoad['basis'], 'today: D with orders on the books is committed');
assert_eq([3, 15], [$tdRoad['stops'], $tdRoad['pcs']], 'today: stops and pieces are routed dated orders only');
assert_eq([1, 4], [$tdRoad['unrouted'], $tdRoad['unrouted_pcs']], 'today: the order with no driver is counted apart');
assert_eq([2, 5, 1, true, 'warn'], [$tdRd[6]['stops'], $tdRd[6]['pcs'], $tdRd[6]['own_max'], $tdRd[6]['above_own_max'], $tdRd[6]['state']], 'today: two stops above an own max of one is flagged');
assert_eq([1, 2, false, 'ok', 0, '1:30 PM'], [$tdRd[5]['stops'], $tdRd[5]['own_max'], $tdRd[5]['above_own_max'], $tdRd[5]['state'], $tdRd[5]['closed'], $tdRd[5]['finish']], 'today: a driver under their own max, nothing closed yet today, finish from the footer');
assert_true($tdRoad['carry_button'], 'today: the carry estimate is offered on today');
$tdSum = 0;
foreach ($tdRoad['drivers'] as $tdR) {
    $tdSum += $tdR['stops'] + $tdR['standing_stops'];
}
$tdFootSum = 0;
foreach ($tdFooters['2026-12-02'] as $tdF) {
    $tdFootSum += $tdF['stops'];
}
assert_eq($tdFootSum, $tdSum, 'today: driver cards add up to the footer, dated and standing kept apart');

// 3. Tomorrow ready?
$tdReady = $tdModel['ready'];
assert_eq(['committed', 3, 11], [$tdReady['basis'], $tdReady['orders'], $tdReady['pcs']], 'today: tomorrow counts its dated orders');
assert_eq([6.0, true, 1], [$tdReady['ordered_value'], $tdReady['ordered_partial'], $tdReady['unpriced_lines']], 'today: ordered money is the stored value, a floor with an unpriced line');
assert_eq([1, 3, 0, 0], [$tdReady['unrouted'], $tdReady['unrouted_pcs'], $tdReady['routed_empty'], $tdReady['missing']], 'today: tomorrow names unrouted orders; an empty order is not a stop with no pieces');
assert_eq([1, 6, []], [$tdReady['shell'], $tdReady['shell_pcs'], $tdReady['who']['route_empty']], 'today: the empty order is listed apart with its standing pieces, as in the bake section');
assert_eq(['check', 1], [$tdReady['answer'], $tdReady['checks']], 'today: one thing to check tomorrow (route stops with no pieces are listed, not counted)');
assert_eq(2, count($tdReady['drivers']), 'today: two drivers have stops tomorrow');

// 4. Tonight's bake.
$tdBake = $tdModel['bake'];
assert_eq(1, count($tdBake['runs']), 'today: Wednesday bakes one daily run');
$tdRun = $tdBake['runs'][0];
assert_eq(['daily', ['2026-12-03']], [$tdRun['family'], $tdRun['covers']], 'today: the Wednesday run covers Thursday');
assert_eq(['2026-12-03' => ['dated' => 11, 'forecast' => 0, 'shell' => 6]], $tdRun['days'], 'today: a one-night bake keeps that night\'s pieces');
assert_eq([11, 0, 6, 3], [$tdRun['dated_pcs'], $tdRun['forecast_pcs'], $tdRun['shell_pcs'], $tdRun['unrouted_pcs']], 'today: dated, forecast and empty-order pieces stay apart; unrouted named');
assert_eq([['line' => 'Pan Dulce', 'dated' => 11, 'forecast' => 0, 'shell' => 6]], $tdRun['lines'], 'today: pieces by line keep their basis');
assert_eq(['2026-12-03'], bakery_production_cadence_cover_dates(BAKERY_PRODUCTION_CADENCE_DAILY, $tdToday), 'today: the carry note reads the daily run\'s cover dates');

// Week totals: each part names its own dates; the strip is split at today, not at a fixed 7.
$wtHtml = bakery_planning_render_week_totals($tdM);
assert_true(strpos($wtHtml, bakery_planning_h(bakery_planning_date_short('2026-11-25'))) !== false && strpos($wtHtml, bakery_planning_h(bakery_planning_date_short('2026-12-08'))) !== false, 'week totals: D = today reads D-7..D-1 and D..D+6 by name');
$wtFuture = $tdM;
$wtFuture['req'] = bakery_planning_parse_request(['lens' => 'week', 'date' => '2026-12-09'], $tdToday);
$wtDated = 0;
foreach (bakery_planning_date_range('2026-12-02', '2026-12-15') as $wtD) {
    $wtDated += bakery_planning_demand_for_date($tdM['core'], $wtD, $tdToday, $tdHorizon)['dated_pcs'];
}
$wtFutureHtml = bakery_planning_render_week_totals($wtFuture);
assert_true(strpos($wtFutureHtml, bakery_planning_h(bakery_planning_date_short('2026-11-25'))) === false && substr_count($wtFutureHtml, 'pc-totals__part') >= 1, 'week totals: a future D has no recorded part');
assert_true(strpos($wtFutureHtml, bakery_planning_h(bakery_planning_n('pieces', $wtDated))) !== false && strpos($wtFutureHtml, bakery_planning_h(bakery_planning_date_short('2026-12-15'))) !== false, 'week totals: a future D counts dated pieces by the demand rule through D+6');

// History figures: before today, unless the loaded orders end sooner.
assert_eq('2026-12-02', bakery_planning_history_before(['today' => '2026-12-02', 'window' => ['model_to' => '2026-12-08']]), 'history: read before today');
assert_eq('2026-11-10', bakery_planning_history_before(['today' => '2026-12-02', 'window' => ['model_to' => '2026-11-09']]), 'history: a D far back stops where its loaded orders stop');
assert_eq('2026-12-02', bakery_planning_history_before(['today' => '2026-12-02']), 'history: no window reads before today');

// 5. Next 7 days.
$tdWeek = $tdModel['week'];
assert_eq(7, count($tdWeek), 'today: seven day cards');
assert_eq(['committed', 19, 3], [$tdWeek[0]['basis'], $tdWeek[0]['pcs'], $tdWeek[0]['stops']], 'today: a committed day shows dated pieces and stops');
assert_eq('unrouted', $tdWeek[0]['flags'][0]['kind'], 'today: a day with an order with no driver is flagged');
assert_eq(['forecast', 20, 1], [$tdWeek[3]['basis'], $tdWeek[3]['pcs'], $tdWeek[3]['stops']], 'today: a day after the horizon is the standing forecast');
$tdFlagsOk = true;
foreach ($tdWeek as $tdDay) {
    $tdFlagsOk = $tdFlagsOk && count($tdDay['flags']) <= 2;
}
assert_true($tdFlagsOk, 'today: at most two flags a day');
$tdHandM = $tdM;
$tdHandOrders = array_merge($tdOrders, [$tdOrder(['id' => 212, 'customer_id' => 4, 'order_date' => '2026-12-05', 'pcs' => 7, 'ordered_value' => 14, 'assignment_id' => 12, 'driver_id' => 6])]);
$tdHandM['core']['orders'] = $tdHandOrders;
$tdHandM['core']['orders_idx'] = bakery_planning_index_orders($tdHandOrders);
$tdHandWeek = bakery_planning_today_week($tdHandM, $tdToday);
assert_eq(['forecast', 0, 7, 1], [$tdHandWeek[3]['basis'], $tdHandWeek[3]['pcs'], $tdHandWeek[3]['book_pcs'], $tdHandWeek[3]['stops']], 'today: a forecast day with a hand order counts it on the books, not its customer\'s standing');
$tdPastWeek = bakery_planning_today_week($tdM, '2026-11-20');
assert_true($tdPastWeek[0]['not_recorded'] && $tdPastWeek[0]['pcs'] === null && $tdPastWeek[0]['stops'] === null, 'today: a past day with nothing recorded is not recorded, never 0');

// Render.
$tdHtml = bakery_planning_render_lens_today($tdM);
$tdEsc = bakery_planning_h('<b>"x\'');
assert_true(strpos($tdHtml, '<b>"x\'') === false, 'today: a customer or driver name with markup is never output raw');
assert_true(substr_count($tdHtml, $tdEsc) >= 3, 'today: the driver and the customer names are escaped');
assert_true(strpos($tdHtml, ' style="') === false && stripos($tdHtml, '<style') === false && stripos($tdHtml, '<script') === false, 'today: no style attribute, style or script tag');
assert_true(preg_match('/\son[a-z]+=/i', $tdHtml) !== 1, 'today: no inline event handler');
assert_true(strpos($tdHtml, bakery_planning_h(bakery_t('planning_console.not_recorded'))) !== false, 'today: a driver with nothing closed says not recorded');
assert_true(strpos($tdHtml, 'pc-meter--nr') !== false && strpos($tdHtml, '0%') === false, 'today: not recorded is a hatched bar, never 0%');
assert_true(strpos($tdHtml, '$0') === false, 'today: no $0 anywhere');
assert_true(strpos($tdHtml, '$51') !== false && strpos($tdHtml, '$6+') !== false, 'today: stored confirmed and ordered money are shown');
assert_true(strpos($tdHtml, bakery_planning_h(bakery_planning_n('pieces', 17))) === false, 'today: committed and empty-order pieces are never blended (11 + 6)');
assert_true(strpos($tdHtml, bakery_planning_h(bakery_planning_cycle_label())) === false, 'today: a one-night bake is not labeled a cycle total');
$friBake = bakery_planning_today_bake($runM, '2026-12-04');
$friDaily = null;
foreach ($friBake['runs'] as $friRun) {
    if ($friRun['family'] === 'daily') {
        $friDaily = $friRun;
    }
}
assert_eq(
    ['2026-12-05' => 10, '2026-12-06' => 0, '2026-12-07' => 4],
    [
        '2026-12-05' => (int)$friDaily['days']['2026-12-05']['dated'],
        '2026-12-06' => (int)$friDaily['days']['2026-12-06']['dated'],
        '2026-12-07' => (int)$friDaily['days']['2026-12-07']['dated'],
    ],
    'today: a Friday cycle lists Saturday, Sunday and Monday apart'
);
$friHtml = bakery_planning_today_render_bake($runM, $friBake);
assert_true(strpos($friHtml, bakery_planning_h(bakery_planning_cycle_label())) !== false, 'today: a multi-day bake names the sum as the cycle total');
assert_true(strpos($friHtml, bakery_planning_h(bakery_planning_date_label('2026-12-05'))) !== false
    && strpos($friHtml, bakery_planning_h(bakery_planning_n('pieces', 10))) !== false
    && strpos($friHtml, bakery_planning_h(bakery_planning_n('pieces', 4))) !== false, 'today: each covered night shows its own pieces');
assert_true(strpos($friHtml, bakery_planning_h(bakery_planning_n('pieces', 14))) !== false, 'today: the cycle total is the sum of those nights');
assert_true(strpos($friHtml, bakery_planning_h(bakery_planning_n('pieces', 17))) === false, 'today: a cycle does not blend a night with another basis');
assert_true(strpos($tdHtml, 'pc-basis--forecast') !== false && strpos($tdHtml, 'pc-basis--committed') !== false && strpos($tdHtml, 'pc-basis--past') !== false, 'today: numbers carry their basis chip');
assert_true(strpos($tdHtml, '<span class="pc-approx">≈</span>' . bakery_planning_h(bakery_planning_n('pieces', 20))) !== false, 'today: forecast pieces carry the approx mark');
assert_true(strpos($tdHtml, bakery_planning_h(bakery_t('planning_console.over_own_max', ['max' => '1']))) !== false, 'today: above own max is shown');
assert_true(strpos($tdHtml, bakery_planning_h(bakery_t('planning_console.built_through', ['date' => bakery_planning_date_label('2026-12-03')]))) !== false, 'today: the built-through line is shown');
assert_true(strpos($tdHtml, 'data-pc-carry="2026-12-02"') !== false, 'today: the carry button is on today');
foreach ([
    'closeout for the driver' => bakery_planning_link('closeout', ['date' => '2026-12-01', 'driver_id' => 6]),
    'route summary for the driver' => bakery_planning_link('route_summary', ['date' => '2026-12-01', 'driver_id' => 6]),
    'driver assignment on D' => bakery_planning_link('driver_assignment', ['date' => '2026-12-02']),
    'daily orders on D+1' => bakery_planning_link('daily_orders', ['date' => '2026-12-03']),
    'kitchen lens on D' => bakery_planning_self_link($tdM, ['lens' => 'kitchen', 'date' => '2026-12-02']),
    'production on the first covered date' => bakery_planning_link('production', ['date' => '2026-12-03']),
    'pack list on the first covered date' => bakery_planning_link('pack_list', ['date' => '2026-12-03']),
    'mix today on D' => bakery_planning_link('baker_mix', ['date' => '2026-12-02']),
    'week lens at a day card' => bakery_planning_self_link($tdM, ['lens' => 'week', 'date' => '2026-12-05']),
    'manager routes' => bakery_planning_link('manager', ['view' => 'routes', 'date' => '2026-12-02']),
    'manager missed' => bakery_planning_link('manager', ['view' => 'missed', 'date' => '2026-12-02']),
    'daily run' => bakery_planning_link('daily_run', ['date' => '2026-12-02']),
] as $tdWhat => $tdHref) {
    assert_true($tdHref !== '' && strpos($tdHtml, bakery_planning_h($tdHref)) !== false, 'today: links to ' . $tdWhat);
}
assert_true(preg_match_all('/data-w="(\d+)"/', $tdHtml, $tdW) > 0 && array_filter($tdW[1], static function ($w) {
    return (int)$w % 5 !== 0 || (int)$w > 100;
}) === [], 'today: meter widths are 5-point steps');
$tdRoadF = $tdModel['road'];
$tdRoadF['basis'] = 'forecast';
$tdRoadF['no_route'] = 2;
$tdRoadF['no_route_pcs'] = 9;
assert_true(strpos(bakery_planning_today_render_road($tdM, $tdRoadF), '<span class="pc-approx">≈</span>' . bakery_planning_h(bakery_planning_n('pieces', 9))) !== false, 'today: standing pieces on no route on a forecast day carry the forecast mark');
$tdFuture = $tdM;
$tdFuture['req']['date'] = '2026-12-03';
assert_true(strpos(bakery_planning_render_lens_today($tdFuture), 'data-pc-carry') === false, 'today: no carry button on a day that is not today');

echo "\n=== A-plan four weeks: basis apart, carries out, stored prices, band beside (no DB) ===\n";
// A hand-built model. Today and D are Thu 24 Dec 2026 (a holiday); generation has filled
// through Tue 29 Dec, and Wed 30 Dec is still empty (not generated). The grid runs Mon 21 Dec
// to Sun 17 Jan. Customer 1 and driver 5 carry an injection-shaped name.
$plToday = '2026-12-24';
$plEvil = '<b>"x\'';
$plOrderId = 500;
$plOrder = static function (array $row) use (&$plOrderId): array {
    $plOrderId++;
    return bakery_planning_normalize_order($row + [
        'id' => $plOrderId, 'status' => 'pending', 'standing_fill_blocked' => 0, 'ordered_value' => 0, 'unpriced_lines' => 0,
        'n_lines' => 1, 'assignment_id' => null, 'driver_id' => null, 'carry_id' => null, 'removal_id' => null,
    ]);
};
$plOrders = [];
// Clean Wednesdays: customer 1 on standing, customer 9 rides along with no standing order.
foreach (['2026-11-25', '2026-12-02', '2026-12-09', '2026-12-16'] as $plI => $plD) {
    $plOrders[] = $plOrder(['customer_id' => 1, 'order_date' => $plD, 'pcs' => 10, 'ordered_value' => 15, 'assignment_id' => 10 + $plI, 'driver_id' => 5]);
    $plOrders[] = $plOrder(['customer_id' => 9, 'order_date' => $plD, 'pcs' => 20, 'ordered_value' => 30, 'assignment_id' => 20 + $plI, 'driver_id' => 5]);
}
$plOrders[] = $plOrder(['customer_id' => 1, 'order_date' => '2026-12-21', 'pcs' => 10, 'ordered_value' => 15, 'assignment_id' => 30, 'driver_id' => 5, 'delivery_confirmed_at' => '2026-12-21 09:00:00']);
// Tue 22 Dec: nothing recorded. Wed 23 Dec: one of two standing customers recorded (under-recorded).
$plOrders[] = $plOrder(['customer_id' => 1, 'order_date' => '2026-12-23', 'pcs' => 10, 'ordered_value' => 15, 'assignment_id' => 31, 'driver_id' => 5]);
// Thu 24 Dec: one line with no stored price, so no money rather than $0.
$plOrders[] = $plOrder(['customer_id' => 1, 'order_date' => '2026-12-24', 'pcs' => 10, 'ordered_value' => 0, 'unpriced_lines' => 1, 'assignment_id' => 32, 'driver_id' => 5]);
// Fri 25 Dec: a carried copy for customer 4 (50 pcs) sits beside customer 1's order.
$plOrders[] = $plOrder(['customer_id' => 1, 'order_date' => '2026-12-25', 'pcs' => 10, 'ordered_value' => 15, 'assignment_id' => 33, 'driver_id' => 5]);
$plOrders[] = $plOrder(['customer_id' => 4, 'order_date' => '2026-12-25', 'pcs' => 50, 'ordered_value' => 75, 'assignment_id' => 34, 'driver_id' => 5, 'carry_id' => 77, 'carry_source_date' => '2026-12-24']);
// Sat 26 Dec: an order with no lines yet (standing is used). Sun 27 Dec: an order emptied to 0.
$plOrders[] = $plOrder(['customer_id' => 1, 'order_date' => '2026-12-26', 'pcs' => 0, 'n_lines' => 0, 'assignment_id' => 35, 'driver_id' => 5]);
$plOrders[] = $plOrder(['customer_id' => 1, 'order_date' => '2026-12-27', 'pcs' => 0, 'n_lines' => 2, 'assignment_id' => 36, 'driver_id' => 5]);
// Mon 28 Dec: a new customer (10) with no driver. Tue 29 Dec: standing as usual.
$plOrders[] = $plOrder(['customer_id' => 1, 'order_date' => '2026-12-28', 'pcs' => 10, 'ordered_value' => 15, 'assignment_id' => 37, 'driver_id' => 5]);
$plOrders[] = $plOrder(['customer_id' => 10, 'order_date' => '2026-12-28', 'pcs' => 5, 'ordered_value' => 10]);
$plOrders[] = $plOrder(['customer_id' => 1, 'order_date' => '2026-12-29', 'pcs' => 10, 'ordered_value' => 15, 'assignment_id' => 38, 'driver_id' => 5]);
$plLinesByOrder = [];
foreach ($plOrders as $plO) {
    if ($plO['order_date'] < '2026-12-24' || $plO['order_date'] > '2026-12-30') {
        continue;
    }
    $plPid = (int)$plO['customer_id'] === 10 ? 11 : 10;
    $plLinesByOrder[$plO['id']] = $plO['n_lines'] === 0 ? [] : [['daily_order_id' => $plO['id'], 'product_id' => $plPid, 'quantity' => $plO['pcs']]];
}
$plStandingLines = [
    ['customer_id' => 2, 'dow' => 3, 'product_id' => 20, 'quantity' => 4],
    ['customer_id' => 2, 'dow' => 3, 'product_id' => 11, 'quantity' => 6],
    ['customer_id' => 7, 'dow' => 5, 'product_id' => 10, 'quantity' => 5],
    ['customer_id' => 8, 'dow' => 5, 'product_id' => 11, 'quantity' => 5],
];
$plRoutes = [
    ['id' => 101, 'customer_id' => 3, 'dow' => 4, 'driver_id' => 6, 'route_order' => 1],
    ['id' => 102, 'customer_id' => 7, 'dow' => 5, 'driver_id' => 5, 'route_order' => 2],
    ['id' => 103, 'customer_id' => 8, 'dow' => 5, 'driver_id' => 5, 'route_order' => 3],
];
for ($plDw = 1; $plDw <= 7; $plDw++) {
    $plStandingLines[] = ['customer_id' => 1, 'dow' => $plDw, 'product_id' => 10, 'quantity' => 10];
    $plRoutes[] = ['id' => $plDw, 'customer_id' => 1, 'dow' => $plDw, 'driver_id' => 5, 'route_order' => 1];
}
$plStanding = bakery_planning_index_standing($plStandingLines, $plRoutes);
$plCustomers = [];
foreach ([1, 2, 3, 4, 7, 8, 9, 10] as $plCid) {
    $plCustomers[$plCid] = ['id' => $plCid, 'name' => $plCid === 1 ? $plEvil : 'Store ' . $plCid, 'is_active' => 1];
    $plStanding['active'][$plCid] = true;
}
$plWin = bakery_planning_window($plToday, 'next', $plToday, 'plan');
$plHorizon = '2026-12-30';
$plSeries = bakery_planning_series($plOrders, bakery_planning_date_range($plWin['model_from'], $plWin['plan_to']), $plStanding, [], $plToday, $plHorizon);
$plM = [
    'req' => bakery_planning_parse_request(['lens' => 'plan', 'date' => $plToday], $plToday),
    'lens' => 'plan',
    'today' => $plToday,
    'horizon_end' => $plHorizon,
    'window' => $plWin,
    'th' => bakery_planning_thresholds(),
    'max_stops' => 15,
    'drivers' => [5 => ['id' => 5, 'name' => $plEvil], 6 => ['id' => 6, 'name' => 'Driver 6']],
    'insights' => [
        ['rule' => 'R5', 'customer_id' => 2, 'key' => 'planning_console.ins_lapsed_never', 'params' => ['customer' => 'Store 2', 'pieces' => 10], 'gate' => true, 'date' => null],
        ['rule' => 'R5', 'customer_id' => 7, 'key' => 'planning_console.ins_lapsed_never', 'params' => ['customer' => 'Store 7', 'pieces' => 5], 'gate' => true, 'date' => null],
    ],
    'core' => [
        'customers' => $plCustomers,
        'orders' => $plOrders,
        'orders_idx' => bakery_planning_index_orders($plOrders),
        'lines_by_order' => $plLinesByOrder,
        'lines_from' => '2026-12-24',
        'lines_to' => '2026-12-30',
        'standing' => $plStanding,
        'absence' => [],
        'series' => $plSeries,
    ],
    'lens_data' => [
        // 'price' stands in for a catalog price: the lens must never read it.
        'products' => [
            10 => ['id' => 10, 'name' => 'Concha', 'dough' => 'Concha', 'line' => 'Pan Dulce', 'line_sort' => 1, 'family' => BAKERY_PRODUCTION_CADENCE_DAILY, 'price' => 99.0],
            11 => ['id' => 11, 'name' => 'Bolillo', 'dough' => 'Bolillo', 'line' => 'Traditional', 'line_sort' => 3, 'family' => BAKERY_PRODUCTION_CADENCE_DAILY, 'price' => 99.0],
            20 => ['id' => 20, 'name' => 'Bagel', 'dough' => 'Bagel', 'line' => 'Sour Flour', 'line_sort' => 2, 'family' => BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR, 'price' => 99.0],
        ],
        // Stored line prices: customer 2 has none for product 20, customer 8 none at all.
        'last_prices' => [1 => [10 => 1.5], 2 => [11 => 2.0], 7 => [10 => 1.0]],
    ],
];
assert_eq('2026-12-21', $plWin['plan_from'], 'plan: the grid starts on the Monday of D\'s week');
assert_eq('2027-01-17', $plWin['plan_to'], 'plan: the grid is 28 dates');

$plPm = bakery_planning_plan_model($plM);
$plDay = [];
foreach ($plPm['days'] as $plDayRow) {
    $plDay[$plDayRow['date']] = $plDayRow;
}
assert_eq(28, count($plPm['days']), 'plan: 28 day cards');
assert_eq(['past', 'past', 'past', 'committed', 'committed', 'committed', 'committed', 'committed', 'committed', 'forecast', 'forecast'],
    array_column(array_slice($plPm['days'], 0, 11), 'basis'), 'plan: past, then on the books through the last generated date, then forecast (a horizon date not generated is forecast)');
assert_true($plDay['2026-12-30']['not_generated'], 'plan: Wed 30 Dec is flagged not generated');

// "Not recorded" is never 0; under-recorded days are hatched.
assert_true($plDay['2026-12-22']['not_recorded'] && $plDay['2026-12-22']['under_recorded'], 'plan: a past day with nothing recorded is not recorded');
assert_true(!$plDay['2026-12-23']['not_recorded'] && $plDay['2026-12-23']['under_recorded'], 'plan: a past day with too few orders is under-recorded, not empty');
$plCard = bakery_planning_plan_render_day($plM, $plDay['2026-12-22']);
assert_true(strpos($plCard, bakery_planning_h(bakery_t('planning_console.not_recorded'))) !== false, 'plan: the not-recorded card says Not recorded');
assert_true(strpos($plCard, bakery_planning_h(bakery_planning_n('pieces', 0))) === false && strpos($plCard, 'pc-card--hatched') !== false, 'plan: the not-recorded card shows no 0 and is hatched');
// Routed stops with nothing closed in the app read "not recorded", never "0 of N closed".
$plCard = bakery_planning_plan_render_day($plM, $plDay['2026-12-23']);
assert_true(strpos($plCard, bakery_planning_h(bakery_t('planning_console.plan_closed_nr'))) !== false
    && strpos($plCard, bakery_planning_h(bakery_t('planning_console.strip_closed', ['closed' => 0, 'stops' => 1]))) === false,
    'plan: a past day whose stops were never closed says closing is not recorded, not 0 closed');
$plCard = bakery_planning_plan_render_day($plM, $plDay['2026-12-21']);
assert_true(strpos($plCard, bakery_planning_h(bakery_t('planning_console.strip_closed', ['closed' => 1, 'stops' => 1]))) !== false, 'plan: a past day with a closed stop shows closed of stops');

// Carries are out of every total and shown apart.
assert_eq(10, $plDay['2026-12-25']['books_pcs'], 'plan: Fri 25 Dec on the books leaves the carried copy out');
assert_eq([1, 50], [$plDay['2026-12-25']['carry_orders'], $plDay['2026-12-25']['carry_pcs']], 'plan: the carried copy is counted apart');
assert_eq(1, $plDay['2026-12-25']['stops'], 'plan: a carried stop is not a stop');
assert_eq(2, $plDay['2026-12-25']['missing'], 'plan: standing customers with no dated order on a generated date are missing');

// Stored prices only: unpriced lines are not $0, forecast money is the last stored price.
assert_eq(null, $plDay['2026-12-24']['books_money'], 'plan: an order whose lines have no stored price shows no money, not $0');
assert_eq(1, $plDay['2026-12-24']['books_unpriced_lines'], 'plan: the unpriced line is counted');
assert_eq(15.0, $plDay['2026-12-25']['books_money'], 'plan: on the books money is the stored ordered value');
assert_eq([20, 20.0, 5], [$plDay['2027-01-08']['forecast_pcs'], $plDay['2027-01-08']['forecast_money'], $plDay['2027-01-08']['forecast_unpriced_pcs']],
    'plan: forecast ≈$ uses the last stored price per customer and product; pieces with none are counted, never priced from the catalog');
assert_eq(['money' => 0.0, 'priced_pcs' => 0, 'unpriced_pcs' => 7], bakery_planning_plan_price([10 => 7], []), 'plan: no stored price means unpriced pieces and no money');

// Dated beats standing per customer; dated and forecast pieces stay apart.
assert_eq([0, 10, 10], [$plDay['2026-12-26']['books_pcs'], $plDay['2026-12-26']['forecast_pcs'], $plDay['2026-12-26']['shell_pcs']], 'plan: an order with no lines yet counts its standing, apart from the dated pieces');
assert_eq([0, 0], [$plDay['2026-12-27']['books_pcs'], $plDay['2026-12-27']['forecast_pcs']], 'plan: an order emptied to 0 beats standing');
assert_eq([15, 0, 1], [$plDay['2026-12-28']['books_pcs'], $plDay['2026-12-28']['forecast_pcs'], $plDay['2026-12-28']['no_driver']], 'plan: Mon 28 Dec counts the new customer and flags its missing driver');

// The extras band sits beside a forecast and is never added to it.
assert_eq([20, 20, 1], [$plDay['2026-12-30']['forecast_pcs'], $plDay['2026-12-30']['band'], $plDay['2026-12-30']['no_driver']], 'plan: Wed 30 Dec forecast 20, band 20 beside it, one customer with no driver');
assert_eq(27.0, $plDay['2026-12-30']['forecast_money'], 'plan: Wed 30 Dec ≈$ = 10 x 1.50 + 6 x 2.00');
assert_eq(4, $plDay['2026-12-30']['forecast_unpriced_pcs'], 'plan: Wed 30 Dec counts the 4 pieces with no stored price');
assert_eq(null, $plDay['2026-12-25']['band'], 'plan: no band on a day that is on the books');

// Holidays and holiday bakes.
assert_true($plDay['2026-12-24']['holiday'] && $plDay['2026-12-31']['holiday'] && $plDay['2027-01-01']['holiday'], 'plan: Dec 24, Dec 31 and Jan 1 are holiday deliveries');
assert_eq(['2026-12-24'], array_column($plDay['2026-12-25']['holiday_bakes'], 'bake_date'), 'plan: Fri 25 Dec is baked on Thu 24 Dec, a holiday');
assert_eq(['2026-12-25'], array_column($plDay['2026-12-26']['holiday_bakes'], 'bake_date'), 'plan: Sat 26 Dec is baked on Fri 25 Dec');
assert_eq([], $plDay['2026-12-27']['holiday_bakes'], 'plan: a day with nothing to bake has no holiday bake flag');

// A driver above their own max (2 stops on a clean day) is flagged; max_stops is only a reference.
assert_eq([5, 3, 2, true], [$plDay['2027-01-08']['drivers'][0]['driver_id'], $plDay['2027-01-08']['drivers'][0]['stops'], $plDay['2027-01-08']['drivers'][0]['own_max'], $plDay['2027-01-08']['drivers'][0]['over']],
    'plan: Fri 8 Jan driver 5 has 3 standing stops against an own max of 2');
assert_eq(0, $plDay['2026-12-21']['over'], 'plan: a past day never flags a driver');

// Week rows: recorded, on the books and forecast stay apart, with their own money.
$plW = $plPm['weeks'];
assert_eq(4, count($plW), 'plan: four week rows');
assert_eq([20, 30.0, 2, true], [$plW[0]['recorded_pcs'], $plW[0]['recorded_money'], $plW[0]['under_days'], $plW[0]['hatched']], 'plan: week 1 recorded side, hatched for two under-recorded days');
assert_eq([20, 15.0, 1, 10, 15.0, 0], [$plW[0]['books_pcs'], $plW[0]['books_money'], $plW[0]['books_unpriced_lines'], $plW[0]['forecast_pcs'], $plW[0]['forecast_money'], $plW[0]['band_pcs']], 'plan: week 1 on the books and forecast apart, carry left out');
assert_eq([25, 40.0, 70, 92.0, 9, 20], [$plW[1]['books_pcs'], $plW[1]['books_money'], $plW[1]['forecast_pcs'], $plW[1]['forecast_money'], $plW[1]['forecast_unpriced_pcs'], $plW[1]['band_pcs']], 'plan: week 2 keeps two numbers and the band apart');
assert_eq([0, null, 90, 122.0, 9, 20], [$plW[2]['books_pcs'], $plW[2]['books_money'], $plW[2]['forecast_pcs'], $plW[2]['forecast_money'], $plW[2]['forecast_unpriced_pcs'], $plW[2]['band_pcs']], 'plan: a forecast-only week has no money on the books');
assert_true(!array_key_exists('pcs', $plW[1]) && !array_key_exists('total_pcs', $plW[1]), 'plan: a week row has no blended total');
$plHead = $plPm['head'];
assert_eq([6, 45, 55.0, 19, 260, 351.0, 27, 60, 50], [$plHead['books_days'], $plHead['books_pcs'], $plHead['books_money'], $plHead['forecast_days'], $plHead['forecast_pcs'],
    $plHead['forecast_money'], $plHead['forecast_unpriced_pcs'], $plHead['band_pcs'], $plHead['carry_pcs']], 'plan: the headline keeps on the books, forecast, band and carries apart');
assert_eq('2026-12-29', $plPm['built_through'], 'plan: orders built through the last generated date');

// Coming up: one list in date order, each item with a basis.
$plUp = array_map(static function ($it) {
    return $it['date'] . ' ' . $it['kind'] . ' ' . $it['basis'];
}, $plPm['upcoming']);
assert_eq([
    '2026-12-24 holiday committed', '2026-12-24 holiday_bake committed', '2026-12-24 route_empty committed',
    '2026-12-25 holiday committed', '2026-12-25 holiday_bake committed', '2026-12-25 differs committed', '2026-12-25 lapsing committed',
    '2026-12-27 differs committed',
    '2026-12-28 new committed',
    '2026-12-30 no_driver forecast', '2026-12-30 riders forecast', '2026-12-30 lapsing forecast',
    '2026-12-31 holiday forecast', '2026-12-31 holiday_bake forecast',
    '2027-01-01 holiday forecast', '2027-01-01 holiday_bake forecast',
], $plUp, 'plan: coming up lists holidays, holiday bakes, differences, lapsing, new customers, no driver, route-only stops and riders in date order');
$plUpBy = [];
foreach ($plPm['upcoming'] as $plIt) {
    $plUpBy[$plIt['date'] . ' ' . $plIt['kind']] = $plIt;
}
assert_eq([['2026-12-26', '2026-12-27', '2026-12-28'], 15, 10], [$plUpBy['2026-12-25 holiday_bake']['covers'], $plUpBy['2026-12-25 holiday_bake']['books_pcs'], $plUpBy['2026-12-25 holiday_bake']['forecast_pcs']],
    'plan: the Fri 25 Dec bake covers Sat to Mon, on the books and forecast apart');
assert_eq(['missing' => 2, 'empty' => 0, 'changed' => 0], $plUpBy['2026-12-25 differs']['counts'], 'plan: Fri 25 Dec two standing customers have no dated order');
assert_eq(['missing' => 0, 'empty' => 1, 'changed' => 0], $plUpBy['2026-12-27 differs']['counts'], 'plan: an emptied order differs; an order with no lines yet does not');
assert_eq('missing', $plUpBy['2026-12-25 lapsing']['rows'][0]['next']['state'], 'plan: a lapsing customer whose next standing day has no dated order says so');
assert_eq(['forecast', 10], [$plUpBy['2026-12-30 lapsing']['rows'][0]['next']['state'], $plUpBy['2026-12-30 lapsing']['rows'][0]['next']['pcs']], 'plan: a lapsing customer on a forecast day shows standing pieces');
assert_eq('2026-12-25', $plUpBy['2026-12-31 holiday']['builds_on'], 'plan: a forecast holiday says when generation reaches it');
assert_eq([9 => ['hits' => 4, 'pcs' => 20]], array_map(static function ($r) {
    return ['hits' => $r['hits'], 'pcs' => $r['pcs']];
}, array_column($plUpBy['2026-12-30 riders']['rows'], null, 'customer_id')), 'plan: customer 9 rides along on Wednesdays');
assert_eq(10, $plUpBy['2026-12-28 new']['customer_id'], 'plan: customer 10 is new');

// Standing book and driver load.
$plBook = $plPm['book'];
assert_eq([2, 1, 20, ['Pan Dulce' => 10, 'Sour Flour' => 4, 'Traditional' => 6], 27.0, 4, 10, null, 'extras'],
    [$plBook['rows'][3]['customers'], $plBook['rows'][3]['stops'], $plBook['rows'][3]['pcs'], (static function (array $a): array {
        ksort($a);
        return $a;
    })($plBook['rows'][3]['by_line']), $plBook['rows'][3]['money'],
        $plBook['rows'][3]['unpriced_pcs'], $plBook['rows'][3]['no_route_pcs'], $plBook['rows'][3]['next_date'], $plBook['rows'][3]['reliability']],
    'plan: standing book Wednesday by line, ≈$ at stored price, no-route pieces, no generated copy yet, extras likely');
assert_eq([2, 1, '2026-12-24', 0], [$plBook['rows'][4]['stops'], $plBook['rows'][4]['route_empty'], $plBook['rows'][4]['next_date'], $plBook['rows'][4]['gap']], 'plan: standing book Thursday has a route stop with no pieces and matches its dated copy');
assert_eq(['2026-12-25', 10, -10], [$plBook['rows'][5]['next_date'], $plBook['rows'][5]['next_pcs'], $plBook['rows'][5]['gap']], 'plan: the next dated Friday leaves the carry out of its pieces');
assert_eq(null, $plBook['rows'][1]['reliability'], 'plan: one clean Monday is too few to call');
assert_eq([4, 10, 90, 122.0], [$plBook['total']['customers'], $plBook['total']['stops'], $plBook['total']['pcs'], $plBook['total']['money']], 'plan: standing week totals');
$plLoad = $plPm['load'];
assert_eq([5, [1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 3, 6 => 1, 7 => 1], 2, [5]],
    [$plLoad['drivers'][0]['driver_id'], $plLoad['drivers'][0]['stops'], $plLoad['drivers'][0]['own_max'], $plLoad['drivers'][0]['over']], 'plan: driver load flags Friday above driver 5\'s own max');
assert_eq([6, null, 1], [$plLoad['drivers'][1]['driver_id'], $plLoad['drivers'][1]['own_max'], $plLoad['drivers'][1]['route_only'][4]], 'plan: a driver with no clean history has no own max; route-only stops are counted apart');
assert_eq(1, $plLoad['no_driver'][3], 'plan: one Wednesday standing customer has no driver');

// Renderer: escaped names, no inline style or script, forecast marked, band never added.
$plHtml = bakery_planning_render_lens_plan($plM);
assert_true(strpos($plHtml, $plEvil) === false && strpos($plHtml, '<b>"x') === false, 'plan: a customer or driver name is never output raw');
assert_true(strpos($plHtml, bakery_planning_h($plEvil)) !== false, 'plan: the escaped name is shown');
assert_true(strpos($plHtml, ' style="') === false && stripos($plHtml, '<style') === false && stripos($plHtml, '<script') === false && preg_match('/\son[a-z]+=/i', $plHtml) !== 1,
    'plan: no inline style, script or event handler');
assert_true(strpos($plHtml, bakery_planning_h(bakery_planning_plan_approx(bakery_planning_n('pieces', 260)))) !== false, 'plan: the forecast headline carries ≈');
assert_true(strpos($plHtml, bakery_planning_n('pieces', 320)) === false && strpos($plHtml, bakery_planning_n('pieces', 305)) === false,
    'plan: the forecast is never shown with the band (320) or the books (305) added in');
assert_true(strpos($plHtml, bakery_planning_h(bakery_planning_t('planning_console.band_extras', ['count' => bakery_planning_num(20)]))) !== false, 'plan: the band is shown beside the forecast');
assert_true(strpos($plHtml, 'pc-basis--forecast') !== false && strpos($plHtml, 'pc-basis--committed') !== false && strpos($plHtml, 'pc-basis--past') !== false, 'plan: every basis has its chip');
assert_true(strpos($plHtml, bakery_planning_h(bakery_planning_self_link($plM, ['lens' => 'week', 'date' => '2027-01-08']))) !== false, 'plan: a day card opens the week lens at its date');
assert_true(strpos($plHtml, '$99') === false && strpos($plHtml, '99.00') === false, 'plan: no catalog price reaches the page');

echo "\n=== A-kitchen bake runs, recorded side, product x day (no DB) ===\n";
// A hand-built model: today and D are Tue 1 Dec 2026, generation has filled through Fri 4 Dec.
// Product 10 is named like an injection; customer 2 has a carried copy on Wed 2 Dec.
$kToday = '2026-12-01';
$kOrder = static function (array $row): array {
    return bakery_planning_normalize_order($row + [
        'status' => 'pending', 'standing_fill_blocked' => 0, 'ordered_value' => 0, 'unpriced_lines' => 0,
        'assignment_id' => null, 'driver_id' => null, 'carry_id' => null, 'removal_id' => null,
    ]);
};
$kOrders = [
    $kOrder(['id' => 101, 'customer_id' => 1, 'order_date' => '2026-12-02', 'pcs' => 9, 'n_lines' => 2, 'assignment_id' => 1, 'driver_id' => 5]),
    $kOrder(['id' => 102, 'customer_id' => 2, 'order_date' => '2026-12-02', 'pcs' => 4, 'n_lines' => 1, 'assignment_id' => 2, 'driver_id' => 5, 'carry_id' => 77, 'carry_source_date' => '2026-12-01']),
    $kOrder(['id' => 103, 'customer_id' => 3, 'order_date' => '2026-12-03', 'pcs' => 4, 'n_lines' => 1]),
    $kOrder(['id' => 104, 'customer_id' => 4, 'order_date' => '2026-12-05', 'pcs' => 6, 'n_lines' => 1]),
    // Saturday extras history: customer 9 has no standing order.
    $kOrder(['id' => 105, 'customer_id' => 9, 'order_date' => '2026-11-28', 'pcs' => 10, 'n_lines' => 1, 'assignment_id' => 3, 'driver_id' => 5]),
    $kOrder(['id' => 106, 'customer_id' => 9, 'order_date' => '2026-11-21', 'pcs' => 30, 'n_lines' => 1, 'assignment_id' => 4, 'driver_id' => 5]),
];
$kLines = [
    101 => [['daily_order_id' => 101, 'product_id' => 10, 'quantity' => 7], ['daily_order_id' => 101, 'product_id' => 20, 'quantity' => 2]],
    102 => [['daily_order_id' => 102, 'product_id' => 10, 'quantity' => 4]],
    103 => [['daily_order_id' => 103, 'product_id' => 11, 'quantity' => 4]],
    104 => [['daily_order_id' => 104, 'product_id' => 10, 'quantity' => 6]],
];
$kStandingLines = [['customer_id' => 1, 'dow' => 3, 'product_id' => 10, 'quantity' => 5]];
$kRoutes = [['id' => 1, 'customer_id' => 1, 'dow' => 3, 'driver_id' => 5, 'route_order' => 1]];
for ($kDw = 1; $kDw <= 7; $kDw++) {
    $kStandingLines[] = ['customer_id' => 2, 'dow' => $kDw, 'product_id' => 10, 'quantity' => 3];
    $kRoutes[] = ['id' => 10 + $kDw, 'customer_id' => 2, 'dow' => $kDw, 'driver_id' => 5, 'route_order' => 1];
}
$kStanding = bakery_planning_index_standing($kStandingLines, $kRoutes);
$kCustomers = [];
foreach ([1, 2, 3, 4, 9] as $kCid) {
    $kCustomers[$kCid] = ['id' => $kCid, 'name' => $kCid === 1 ? '<b>"x\'' : 'Store ' . $kCid, 'is_active' => 1];
    $kStanding['active'][$kCid] = true;
}
$kSeries = [];
foreach (array_merge(['2026-11-21', '2026-11-28'], bakery_planning_date_range('2026-12-01', '2026-12-15')) as $kD) {
    $kSeries[$kD] = ['orders_nc' => 0, 'under_recorded' => false, 'not_generated' => false, 'standing_pcs_forecast' => 0, 'pcs' => 0];
}
$kSeries['2026-11-21']['orders_nc'] = 1;
$kSeries['2026-11-28']['orders_nc'] = 1;
$kSeries['2026-12-02']['orders_nc'] = 1;
$kSeries['2026-12-03']['orders_nc'] = 1;
$kM = [
    'req' => bakery_planning_parse_request(['lens' => 'kitchen', 'date' => $kToday], $kToday),
    'lens' => 'kitchen',
    'today' => $kToday,
    'horizon_end' => '2026-12-04',
    'th' => bakery_planning_thresholds(),
    'drivers' => [5 => ['id' => 5, 'name' => '<b>"x\'']],
    'core' => [
        'customers' => $kCustomers,
        'orders' => $kOrders,
        'orders_idx' => bakery_planning_index_orders($kOrders),
        'lines_by_order' => $kLines,
        'lines_from' => '2026-12-01',
        'lines_to' => '2026-12-10',
        'standing' => $kStanding,
        'absence' => [],
        'series' => $kSeries,
    ],
    'lens_data' => [
        'products' => [
            10 => ['id' => 10, 'name' => '<b>"x\'', 'dough_id' => 1, 'dough' => 'Concha', 'line_id' => 1, 'line' => 'Pan Dulce', 'line_sort' => 1, 'family' => 'daily'],
            11 => ['id' => 11, 'name' => 'Bolillo', 'dough_id' => 2, 'dough' => 'Bolillo', 'line_id' => 3, 'line' => 'Traditional', 'line_sort' => 3, 'family' => 'daily'],
            20 => ['id' => 20, 'name' => 'Bagel', 'dough_id' => 3, 'dough' => 'Bagel', 'line_id' => 2, 'line' => 'Sour Flour', 'line_sort' => 2, 'family' => 'sour_flour'],
        ],
        'kitchen_records' => [
            '2026-12-02' => ['committed_at' => '2026-11-30 14:05:00', 'committed_units' => 50, 'made' => 8, 'counted' => null, 'loaded' => null],
            '2026-12-03' => ['committed_at' => null, 'committed_units' => null, 'made' => null, 'counted' => null, 'loaded' => null],
            // Only negative adjustments: a sum below 0 is not a count.
            '2026-12-04' => ['committed_at' => null, 'committed_units' => null, 'made' => 0, 'counted' => null, 'loaded' => -466],
        ],
    ],
];

assert_eq(['book' => 5, 'forecast' => 2], bakery_planning_kitchen_split(['basis' => 'committed', 'dated_pcs' => 5, 'forecast_pcs' => 2]), 'kitchen: an empty order on a generated date is the forecast side, never on the books');
assert_eq(['book' => 5, 'forecast' => 2], bakery_planning_kitchen_split(['basis' => 'forecast', 'dated_pcs' => 5, 'forecast_pcs' => 2]), 'kitchen: a forecast date keeps dated and standing pieces apart');

$kModel = bakery_planning_kitchen_model($kM);
$kRuns = [];
foreach ($kModel['runs'] as $kR) {
    $kRuns[$kR['bake_date'] . '/' . $kR['family']] = $kR;
}
assert_eq(['2026-12-01/daily', '2026-12-01/sour_flour', '2026-12-02/daily', '2026-12-03/daily', '2026-12-04/daily', '2026-12-04/sour_flour', '2026-12-06/sour_flour', '2026-12-07/daily'],
    array_keys($kRuns), 'kitchen: runs for bake days D..D+6 in bake-date order, both families');
assert_eq(['2026-12-05', '2026-12-06', '2026-12-07'], $kRuns['2026-12-04/daily']['covers'], 'kitchen: the Friday daily run covers Saturday, Sunday and Monday');
assert_eq(7, $kRuns['2026-12-01/daily']['book_pcs'], 'kitchen: carried copies stay out of the run total (7, not 11)');
assert_eq(2, $kRuns['2026-12-01/sour_flour']['book_pcs'], 'kitchen: Sour Flour pieces go to the Sour Flour run');
assert_eq(4, $kRuns['2026-12-02/daily']['book_pcs'], 'kitchen: a generated date leaves standing with no order out');
assert_eq(4, $kRuns['2026-12-02/daily']['unrouted_pcs'], 'kitchen: pieces with no driver are named, inside the total');
assert_eq('mixed', $kRuns['2026-12-04/daily']['basis'], 'kitchen: a run over a hand order and standing is mixed');
assert_eq(6, $kRuns['2026-12-04/daily']['book_pcs'], 'kitchen: mixed run keeps the dated pieces on the books');
assert_eq(9, $kRuns['2026-12-04/daily']['forecast_pcs'], 'kitchen: mixed run keeps standing as forecast, band not added');
assert_eq(['pcs' => 20, 'n' => 2], $kRuns['2026-12-04/daily']['days']['2026-12-05']['band'], 'kitchen: the Saturday band is the median of clean Saturdays');
assert_eq(null, $kRuns['2026-12-04/sour_flour']['days']['2026-12-05']['band'], 'kitchen: the band sits on the daily run only');
assert_eq('forecast', $kRuns['2026-12-07/daily']['basis'], 'kitchen: a run after the horizon is a forecast');
assert_eq(['book' => 0, 'forecast' => 3], [
    'book' => $kRuns['2026-12-07/daily']['book_pcs'],
    'forecast' => $kRuns['2026-12-07/daily']['forecast_pcs'],
], 'kitchen: a forecast run has no pieces on the books');
assert_eq(['2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06', '2026-12-07', '2026-12-08'], array_keys($kModel['days']), 'kitchen: delivery days are the dates the runs cover');
assert_eq(4, $kModel['days']['2026-12-02']['carry_pcs'], 'kitchen: carried pieces are shown apart on their date');
assert_eq(9, $kModel['days']['2026-12-02']['book'], 'kitchen: the date total leaves the carry out');
assert_eq([1, 3], [$kModel['days']['2026-12-03']['missing'], $kModel['days']['2026-12-03']['missing_pcs']], 'kitchen: standing with no order on a generated date is counted as missing');
assert_eq(8, $kModel['days']['2026-12-02']['record']['made'], 'kitchen: a recorded figure is kept');
assert_true($kModel['days']['2026-12-02']['record']['counted'] === null, 'kitchen: an unrecorded count stays null, never 0');
assert_true($kModel['days']['2026-12-03']['record']['made'] === null, 'kitchen: a date with nothing recorded stays null, never 0');
assert_true($kModel['days']['2026-12-04']['record']['made'] === null && $kModel['days']['2026-12-04']['record']['loaded'] === null, 'kitchen: a recorded sum of 0 or below reads as not recorded, never 0');
assert_true($kModel['days']['2026-12-06']['record']['made'] === null, 'kitchen: a date with no record row stays null, never 0');
assert_eq(['mixed', 'forecast', 'committed', 'past'], [
    bakery_planning_kitchen_side_basis('forecast', 6, 9),
    bakery_planning_kitchen_side_basis('forecast', 0, 9),
    bakery_planning_kitchen_side_basis('forecast', 6, 0),
    bakery_planning_kitchen_side_basis('past', 6, 0),
], 'kitchen: a chip names the sides it sits beside');
assert_eq('mixed', $kModel['days']['2026-12-05']['chip'], 'kitchen: a forecast day with a hand order on the books reads part forecast');
assert_eq('committed', $kRuns['2026-12-01/daily']['book_basis'], 'kitchen: pieces on the books carry the on-the-books chip');
assert_eq(['book' => 9, 'forecast' => 0], $kModel['table']['cols']['2026-12-02']['cell'], 'kitchen: the table column leaves the carry out');
assert_eq(4, $kModel['table']['carry_total'], 'kitchen: carries get their own row in the table');
assert_eq(['book' => 19, 'forecast' => 9], $kModel['table']['total'], 'kitchen: the table keeps committed and forecast totals apart');
assert_eq('2026-12-03', $kModel['built_through'], 'kitchen: orders built through the last generated date');

$kHtml = bakery_planning_render_lens_kitchen($kM);
assert_true(strpos($kHtml, '<b>"x\'') === false, 'kitchen: a product name with markup is never output raw');
assert_true(strpos($kHtml, bakery_planning_h('<b>"x\'')) !== false, 'kitchen: a product name with markup is escaped');
assert_true(strpos($kHtml, ' style="') === false && stripos($kHtml, '<style') === false && stripos($kHtml, '<script') === false, 'kitchen: no style attribute, style or script tag');
assert_true(preg_match('/\son[a-z]+=/i', $kHtml) !== 1, 'kitchen: no inline event handler');
assert_true(strpos($kHtml, '$') === false, 'kitchen: no money in the kitchen lens, so never a catalog price');
assert_true(strpos($kHtml, bakery_planning_h(bakery_t('planning_console.not_recorded'))) !== false, 'kitchen: an unrecorded figure says not recorded');
assert_true(strpos($kHtml, bakery_planning_h(bakery_t('planning_console.recorded_of', ['done' => '8', 'total' => '9']))) !== false, 'kitchen: a recorded figure reads as X recorded of Y');
assert_true(strpos($kHtml, bakery_planning_h(bakery_planning_n('pieces', 15))) === false, 'kitchen: committed and forecast pieces are never blended (6 + 9)');
assert_true(strpos($kHtml, bakery_planning_h(bakery_planning_kitchen_approx(9, true))) !== false, 'kitchen: forecast pieces carry the approx mark');
assert_true(strpos($kHtml, bakery_planning_h(bakery_planning_t('planning_console.band_extras', ['count' => '20']))) !== false, 'kitchen: the extras band shows beside the forecast');
assert_true(strpos($kHtml, 'pc-basis--forecast') !== false && strpos($kHtml, 'pc-basis--committed') !== false, 'kitchen: numbers carry their basis chip');
assert_true(strpos($kHtml, bakery_planning_h(bakery_t('planning_console.kitchen_carry_row'))) !== false, 'kitchen: the carry row is shown apart');
assert_true(strpos($kHtml, bakery_planning_h(bakery_planning_link('production', ['date' => '2026-12-05']))) !== false, 'kitchen: Daily Production links by delivery date');
assert_true(strpos($kHtml, bakery_planning_h(bakery_planning_link('baker_mix', ['date' => '2026-12-05']))) !== false, 'kitchen: Mix Today links by delivery date');
assert_true(strpos($kHtml, bakery_planning_h(bakery_planning_link('production_center', ['date' => '2026-12-05']))) !== false, 'kitchen: Production Center links by the first covered date');
assert_true(preg_match_all('/data-w="(\d+)"/', $kHtml, $kW) > 0 && array_filter($kW[1], static function ($w) {
    return (int)$w % 5 !== 0 || (int)$w > 100;
}) === [], 'kitchen: meter widths are 5-point steps');
assert_true(strpos($kHtml, '"pc-section"aria') === false, 'kitchen: attributes are separated');

// Today is Sun 6 Dec: the Friday run covers a past Saturday and two days on the books. kitchen_runs
// calls that "mixed", but nothing in it is a forecast, so the card is not drawn as one.
$kM2 = $kM;
$kM2['today'] = '2026-12-06';
$kM2['horizon_end'] = '2026-12-12';
$kM2['req'] = bakery_planning_parse_request(['lens' => 'kitchen', 'date' => '2026-12-04'], '2026-12-06');
$kOrders2 = array_merge($kOrders, [$kOrder(['id' => 107, 'customer_id' => 3, 'order_date' => '2026-12-06', 'pcs' => 5, 'n_lines' => 1, 'assignment_id' => 7, 'driver_id' => 5])]);
$kM2['core']['orders'] = $kOrders2;
$kM2['core']['orders_idx'] = bakery_planning_index_orders($kOrders2);
$kM2['core']['lines_by_order'][107] = [['daily_order_id' => 107, 'product_id' => 11, 'quantity' => 5]];
$kRun2 = null;
foreach (bakery_planning_kitchen_model($kM2)['runs'] as $kR) {
    if ($kR['bake_date'] === '2026-12-04' && $kR['family'] === 'daily') {
        $kRun2 = $kR;
    }
}
assert_eq(['mixed', 11, 0, 'committed'], [$kRun2['basis'], $kRun2['book_pcs'], $kRun2['forecast_pcs'], $kRun2['book_basis']], 'kitchen: a run over a past day and days on the books has no forecast pieces');
$kCard2 = bakery_planning_kitchen_render_run($kM2, $kRun2);
assert_true(strpos($kCard2, 'pc-card--forecast') === false && strpos($kCard2, 'pc-basis--forecast') === false, 'kitchen: a run with no forecast pieces is never drawn as a forecast');

echo "\n=== Kitchen list, batch units, stop limit, cut-off, holidays (no DB) ===\n";
$ylPuerco = ['unit' => 'gallon', 'per_input' => 48.0, 'trays_per_gallon' => null, 'per_tray' => null];
$ylConcha = ['unit' => 'gallon', 'per_input' => null, 'trays_per_gallon' => 14.666667, 'per_tray' => 20];
$ylBudin = ['unit' => 'tray', 'per_input' => 40.0, 'trays_per_gallon' => null, 'per_tray' => null];
$ylCort = ['unit' => 'tray', 'per_input' => null, 'trays_per_gallon' => null, 'per_tray' => 33];
$ylBarra = ['unit' => 'barra', 'per_input' => 1.0, 'trays_per_gallon' => null, 'per_tray' => null];
$ylPiece = ['unit' => 'piece', 'per_input' => null, 'trays_per_gallon' => null, 'per_tray' => null];
assert_eq(['qty' => 2.0, 'unit' => 'gallon'], bakery_planning_batch_units(96, $ylPuerco), 'batch units: 96 puercos at 48 a gallon are 2.0 gallons');
$ylU = bakery_planning_batch_units(880, $ylConcha);
assert_true($ylU !== null && $ylU['unit'] === 'gallon' && abs($ylU['qty'] - 3.0) < 0.001, 'batch units: 880 conchas at 14.67 trays of 20 a gallon are 3.0 gallons');
assert_eq(['qty' => 10.0, 'unit' => 'tray'], bakery_planning_batch_units(400, $ylBudin), 'batch units: 400 budin at 40 a tray are 10 trays');
assert_eq(['qty' => 2.0, 'unit' => 'tray'], bakery_planning_batch_units(66, $ylCort), 'batch units: a tray yield with no per-input count uses pieces per tray');
assert_eq(null, bakery_planning_batch_units(24, $ylBarra), 'batch units: one piece a barra adds nothing to the piece count');
assert_eq(null, bakery_planning_batch_units(24, $ylPiece), 'batch units: a product counted in pieces has none');
assert_eq(null, bakery_planning_batch_units(24, null), 'batch units: a product with no yield has none');
assert_eq(bakery_t('planning_console.kitchen_unit_gal', ['qty' => '5.6']), bakery_planning_kitchen_units_text(['qty' => 5.56, 'unit' => 'gallon']), 'batch units: gallons read with one decimal');
assert_eq(bakery_planning_t('planning_console.kitchen_unit_trays', ['count' => 1]), bakery_planning_kitchen_units_text(['qty' => 1.0, 'unit' => 'tray']), 'batch units: one tray is singular');
assert_eq(bakery_t('planning_console.kitchen_unit_trays', ['count' => '12.5']), bakery_planning_kitchen_units_text(['qty' => 12.5, 'unit' => 'tray']), 'batch units: part trays keep one decimal');
$ylMeta = [1 => ['yield' => $ylPuerco], 2 => ['yield' => $ylConcha], 3 => ['yield' => $ylBudin]];
$ylSum = bakery_planning_batch_units_sum([1 => 96, 2 => 880, 3 => 0], $ylMeta);
assert_true($ylSum !== null && $ylSum['unit'] === 'gallon' && abs($ylSum['qty'] - 5.0) < 0.001, 'batch units: a dough sums its gallons, skipping products with no pieces');
assert_eq(null, bakery_planning_batch_units_sum([1 => 96, 3 => 400], $ylMeta), 'batch units: gallons and trays never add up');

$ylD = ['2026-12-02' => 60, '2026-12-03' => 40, '2026-12-04' => 50];
assert_eq(['through' => '2026-12-03', 'short' => null, 'past' => false, 'none' => false], bakery_planning_kitchen_lasts(100, $ylD), 'lasts: a list used up exactly lasts through that day');
assert_eq(['through' => null, 'short' => '2026-12-02', 'past' => false, 'none' => false], bakery_planning_kitchen_lasts(50, $ylD), 'lasts: a list below the first day is short on it');
assert_eq(['through' => '2026-12-04', 'short' => null, 'past' => true, 'none' => false], bakery_planning_kitchen_lasts(200, $ylD), 'lasts: a list past every day says so');
assert_eq(['through' => '2026-12-03', 'short' => '2026-12-04', 'past' => false, 'none' => false], bakery_planning_kitchen_lasts(120, $ylD), 'lasts: a made-ahead list covers two days and runs short on the third');
assert_eq(['through' => null, 'short' => null, 'past' => false, 'none' => true], bakery_planning_kitchen_lasts(10, ['2026-12-02' => 0, '2026-12-03' => 0]), 'lasts: no orders at all is said, never read as covered');
assert_eq(['through' => '2026-12-02', 'short' => '2026-12-03', 'past' => false, 'none' => false], bakery_planning_kitchen_lasts(0, ['2026-12-02' => 0, '2026-12-03' => 5]), 'lasts: a list of 0 covers a day with no orders and is short on the next');

// The kitchen fixture with a list: Wed 2 Dec has product 10 (concha yield) at 20 and Sour Flour
// product 20 at 0; product 11 sits on the Mon 30 Nov list only (made ahead).
$klM = $kM;
$klM['lens_data']['products'][10]['yield'] = $ylConcha;
$klM['lens_data']['products'][11]['yield'] = null;
$klM['lens_data']['products'][20]['yield'] = null;
$klM['lens_data']['kitchen_list'] = [
    '2026-11-30' => [11 => ['qty' => 40, 'at' => '2026-11-29 15:00:00']],
    '2026-12-02' => [10 => ['qty' => 20, 'at' => '2026-12-01 09:00:00'], 20 => ['qty' => 0, 'at' => '2026-12-01 09:05:00']],
];
$klL = bakery_planning_kitchen_model($klM)['list'];
$klRuns = [];
foreach ($klL['runs'] as $klR) {
    $klRuns[$klR['family']] = $klR;
}
assert_eq('2026-12-01', $klL['bake_date'], 'kitchen list: it compares the bake on D');
assert_eq(['daily', 'sour_flour'], array_keys($klRuns), 'kitchen list: the daily run always shows; Sour Flour shows when something of it is on the list');
$klDaily = $klRuns['daily'];
assert_eq([['2026-12-02'], true, ['2026-12-02' => '2026-12-01 09:00:00'], []], [$klDaily['covers'], $klDaily['entered'], $klDaily['list_dates'], $klDaily['missing_dates']], 'kitchen list: the daily run reads the list for its delivery day');
assert_eq(['2026-12-02', '2026-12-03', '2026-12-04'], $klDaily['ahead_dates'], 'kitchen list: the next days column covers three delivery days from the first');
$klRows = [];
foreach ($klDaily['lines'] as $klLine) {
    foreach ($klLine['doughs'] as $klDg) {
        foreach ($klDg['products'] as $klP) {
            $klRows[(int)$klP['id']] = $klP;
        }
    }
}
$klNeed = null;
foreach ($kRuns['2026-12-01/daily']['products'] as $kP) {
    if ((int)$kP['id'] === 10) {
        $klNeed = (int)$kP['book'] + (int)$kP['forecast'];
    }
}
assert_true($klNeed !== null && $klNeed > 0, 'kitchen list: product 10 has orders on the run');
assert_eq([20, 20 - $klNeed], [$klRows[10]['list'], $klRows[10]['diff']], 'kitchen list: list minus what the orders say, in pieces');
assert_true($klRows[10]['need_units'] !== null && $klRows[10]['need_units']['unit'] === 'gallon'
    && abs($klRows[10]['need_units']['qty'] - $klNeed / (14.666667 * 20)) < 0.001, 'kitchen list: the orders in gallons use the product yield');
assert_true(is_array($klRows[10]['lasts']) && $klRows[10]['earlier'] === null, 'kitchen list: a listed product says how far the list goes');
assert_true(isset($klRows[11]) && $klRows[11]['book'] + $klRows[11]['forecast'] === 0 && $klRows[11]['ahead_book'] + $klRows[11]['ahead_forecast'] > 0,
    'kitchen list: a product with orders only in the next days still gets a row');
assert_eq([null, '2026-11-30', null, null], [$klRows[11]['list'], $klRows[11]['earlier'], $klRows[11]['diff'], $klRows[11]['lasts']], 'kitchen list: a product on an earlier list names that day, never a shortfall');
assert_eq([1, 1], [$klDaily['listed'], $klDaily['listed_with_orders']], 'kitchen list: products on the list count this family only');
$klSourRow = $klRuns['sour_flour']['lines'][0]['doughs'][0]['products'][0];
$klSourNeed = (int)$kRuns['2026-12-01/sour_flour']['book_pcs'] + (int)$kRuns['2026-12-01/sour_flour']['forecast_pcs'];
assert_eq([20, 0, -$klSourNeed], [$klSourRow['id'], $klSourRow['list'], $klSourRow['diff']], 'kitchen list: a 0 on the list is a 0, never "not on the list"');
assert_eq('2026-12-02', $klSourRow['lasts']['short'], 'kitchen list: a list of 0 is short on the first day with orders');

$klHtml = bakery_planning_render_lens_kitchen($klM);
assert_true(strpos($klHtml, 'id="pc-kitchen-list-h"') !== false && strpos($klHtml, '<b>"x\'') === false, 'kitchen list: the section renders and escapes product names');
assert_true(strpos($klHtml, bakery_planning_h(bakery_t('planning_console.kitchen_list_earlier', ['day' => bakery_planning_kitchen_day('2026-11-30')]))) !== false, 'kitchen list: the earlier list is named');
assert_true(strpos($klHtml, bakery_planning_h(bakery_planning_plan_signed_pcs(20 - $klNeed))) !== false, 'kitchen list: the difference is signed pieces');
assert_true(strpos($klHtml, bakery_planning_h(bakery_t('planning_console.kitchen_list_entered', [
    'when' => bakery_planning_kitchen_when('2026-12-01 09:00:00'),
    'listed' => '1',
    'ordered' => bakery_planning_n('products', (int)$klDaily['with_orders']),
]))) !== false, 'kitchen list: it says when the list was saved and how many products are on it');
assert_true(strpos($klHtml, 'pc-kitchen-short') !== false && strpos($klHtml, 'pc-flag--bad') === false, 'kitchen list: a list short on a day ahead is marked, never in the bad tone');
assert_true(strpos($klHtml, ' style="') === false && preg_match('/\son[a-z]+=/i', $klHtml) !== 1 && strpos($klHtml, '$') === false, 'kitchen list: no style, no handler, no money');
assert_true(strpos($klHtml, bakery_planning_h(bakery_planning_link('production_center', ['date' => '2026-12-02']))) !== false, 'kitchen list: Production Center opens the delivery day');

$klNone = bakery_planning_kitchen_model($kM)['list'];
assert_eq(['daily'], array_column($klNone['runs'], 'family'), 'kitchen list: with no list, only the daily run shows, as what the kitchen would need');
assert_true($klNone['runs'][0]['entered'] === false && $klNone['runs'][0]['missing_dates'] === ['2026-12-02'], 'kitchen list: no list is not entered, never a list of zeros');
$klNoneHtml = bakery_planning_render_lens_kitchen($kM);
assert_true(strpos($klNoneHtml, bakery_planning_h(bakery_t('planning_console.kitchen_list_none', ['dates' => bakery_planning_kitchen_day('2026-12-02')]))) !== false, 'kitchen list: no list yet says so for the day ahead');
assert_true(strpos($klNoneHtml, bakery_planning_h(bakery_t('planning_console.kitchen_list_col_list'))) === false, 'kitchen list: no list column when there is no list');

// The stop limit: max_stops (15) is an upper limit per driver; above it is flagged, a past day never.
$capBy = array_column(bakery_planning_plan_driver_list([5 => 16, 6 => 15], [5 => ['max' => 20, 'days' => 10]], true, 15), null, 'driver_id');
assert_eq([true, false], [$capBy[5]['over_cap'], $capBy[5]['over']], 'stop limit: 16 stops is over the 15 limit even under the driver\'s own max');
assert_eq(false, $capBy[6]['over_cap'], 'stop limit: 15 stops is at the limit, not over');
assert_eq(false, bakery_planning_plan_driver_list([5 => 16], [], false, 15)[0]['over_cap'], 'stop limit: a past day is never flagged');
assert_eq(false, bakery_planning_plan_driver_list([5 => 16], [], true, 0)[0]['over_cap'], 'stop limit: no setting, no flag');
$capStanding = bakery_planning_index_standing(
    [['customer_id' => 1, 'dow' => 2, 'product_id' => 1, 'quantity' => 1], ['customer_id' => 2, 'dow' => 2, 'product_id' => 1, 'quantity' => 1]],
    [['id' => 1, 'customer_id' => 1, 'dow' => 2, 'driver_id' => 5, 'route_order' => 1], ['id' => 2, 'customer_id' => 2, 'dow' => 2, 'driver_id' => 5, 'route_order' => 2]]
);
assert_eq([2], bakery_planning_plan_load($capStanding, [], 1)['drivers'][0]['over_cap'], 'stop limit: the driver load marks the weekday over the limit');
assert_eq([], bakery_planning_plan_load($capStanding, [], 0)['drivers'][0]['over_cap'], 'stop limit: no limit set marks nothing');
$capFlag = bakery_planning_today_own_max_flag(['over_cap' => true, 'max_stops' => 15, 'above_own_max' => true, 'own_max' => 10]);
assert_true(strpos($capFlag, 'pc-flag--bad') !== false && strpos($capFlag, bakery_planning_h(bakery_t('planning_console.over_max_stops', ['max' => '15']))) !== false, 'stop limit: today flags a driver over the limit');
assert_true(strpos(bakery_planning_today_own_max_flag(['over_cap' => false, 'max_stops' => 15, 'above_own_max' => true, 'own_max' => 10]), 'pc-flag--warn') !== false, 'stop limit: under the limit, above own max stays a warn');
$tdCapM = $tdM;
$tdCapM['max_stops'] = 1;
assert_true(strpos(bakery_planning_render_lens_today($tdCapM), bakery_planning_h(bakery_t('planning_console.over_max_stops', ['max' => '1']))) !== false, 'stop limit: the today lens flags a driver over the limit');

// Review fixes. A Friday run covers Sat, Sun and Mon; Production Center saves one day at a time.
$klF = $kM;
$klF['req'] = bakery_planning_parse_request(['lens' => 'kitchen', 'date' => '2026-12-04'], $kToday);
$klF['lens_data']['kitchen_list'] = ['2026-12-05' => [10 => ['qty' => 50, 'at' => '2026-12-04 10:00:00']]];
$klFL = bakery_planning_kitchen_model($klF)['list'];
$klFRun = null;
foreach ($klFL['runs'] as $klR) {
    if ($klR['family'] === 'daily') {
        $klFRun = $klR;
    }
}
assert_eq(['2026-12-05', '2026-12-06', '2026-12-07'], $klFRun['covers'], 'kitchen list: the Friday run covers Saturday to Monday');
assert_eq(['2026-12-06', '2026-12-07'], $klFRun['missing_dates'], 'kitchen list: days of the run with orders and no list are named');
$klFRow = null;
foreach ($klFRun['lines'] as $klLine) {
    foreach ($klLine['doughs'] as $klDg) {
        foreach ($klDg['products'] as $klP) {
            if ((int)$klP['id'] === 10) {
                $klFRow = $klP;
            }
        }
    }
}
assert_eq([50, true, null], [$klFRow['list'], $klFRow['list_part'], $klFRow['diff']], 'kitchen list: a list for some days only is never compared with every day as if the rest were 0');
assert_true(strpos(bakery_planning_render_lens_kitchen($klF), bakery_planning_h(bakery_t('planning_console.kitchen_list_some_days'))) !== false, 'kitchen list: the row says the list covers some days only');

// Made ahead: a saved 0 on the day, with the product on the list the day before.
$klA = $klM;
$klA['lens_data']['kitchen_list'] = [
    '2026-12-01' => [10 => ['qty' => 30, 'at' => '2026-11-30 15:00:00']],
    '2026-12-02' => [10 => ['qty' => 0, 'at' => '2026-12-01 09:00:00']],
];
$klARow = null;
foreach (bakery_planning_kitchen_model($klA)['list']['runs'][0]['lines'] as $klLine) {
    foreach ($klLine['doughs'] as $klDg) {
        foreach ($klDg['products'] as $klP) {
            if ((int)$klP['id'] === 10) {
                $klARow = $klP;
            }
        }
    }
}
assert_eq([0, '2026-12-01', -$klNeed], [$klARow['list'], $klARow['earlier'], $klARow['diff']], 'kitchen list: a saved 0 stays 0 and names the earlier list it was made on');
$klAHtml = bakery_planning_render_lens_kitchen($klA);
assert_true(strpos($klAHtml, bakery_planning_h(bakery_t('planning_console.kitchen_list_earlier', ['day' => bakery_planning_kitchen_day('2026-12-01')]))) !== false
    && strpos($klAHtml, 'pc-kitchen-short') === false, 'kitchen list: a product made ahead is not marked short');

// Sunday: only Sour Flour bakes, and it bakes to its orders.
$klS = $kM;
$klS['req'] = bakery_planning_parse_request(['lens' => 'kitchen', 'date' => '2026-12-06'], $kToday);
$klSL = bakery_planning_kitchen_model($klS)['list'];
assert_eq([[], 1], [$klSL['runs'], $klSL['runs_on_d']], 'kitchen list: a Sunday has a Sour Flour run and nothing to compare');
assert_true(strpos(bakery_planning_render_lens_kitchen($klS), bakery_planning_h(bakery_t('planning_console.kitchen_list_nothing'))) !== false, 'kitchen list: it says nothing of the bake is on the list, not "no bake runs"');
assert_true(strpos($klNoneHtml, bakery_planning_h(bakery_t('planning_console.kitchen_list_note', ['count' => 3]))) === false, 'kitchen list: the note about Lasts shows only when a list is saved');

// Small amounts never read as 0 batch units.
assert_eq(bakery_t('planning_console.kitchen_unit_gal', ['qty' => '0.03']), bakery_planning_kitchen_units_text(['qty' => 0.034, 'unit' => 'gallon']), 'batch units: a few pieces read 0.03 gal, never 0.0');
assert_eq(bakery_t('planning_console.kitchen_unit_trays', ['count' => '0.03']), bakery_planning_kitchen_units_text(['qty' => 0.025, 'unit' => 'tray']), 'batch units: one piece of a tray reads 0.03 trays, never 0');
assert_eq('', bakery_planning_kitchen_units_text(['qty' => 0.001, 'unit' => 'gallon']), 'batch units: too small to say is left out, never 0');
assert_eq(bakery_t('planning_console.kitchen_unit_gal', ['qty' => '3.0']), bakery_planning_kitchen_units_text(['qty' => 3.0, 'unit' => 'gallon']), 'batch units: whole gallons keep one decimal, as the kitchen writes them');

// Today never flags the limit on a past day.
$tdCapPast = array_filter(bakery_planning_today_drivers($tdCapM, '2026-12-01', []), static function ($r) {
    return !empty($r['over_cap']);
});
$tdCapNow = array_filter(bakery_planning_today_drivers($tdCapM, '2026-12-02', []), static function ($r) {
    return !empty($r['over_cap']);
});
assert_true($tdCapPast === [] && $tdCapNow !== [], 'stop limit: today flags the limit today, never on a past day');

// The cut-off: order changes close the day before delivery, a note and never a lock.
assert_true(strpos($tdHtml, bakery_planning_h(bakery_t('planning_console.today_ready_cutoff_today'))) !== false, 'cut-off: tomorrow\'s card says changes close today');
$cutText = bakery_planning_h(bakery_t('planning_console.today_ready_cutoff_today'));
assert_true(!empty($dChanged['cell']['editable']) && strpos(bakery_planning_render_drawer($dChanged, []), $cutText) !== false, 'cut-off: the drawer for tomorrow says changes close today');
$dCutLater = $mkDrawer($cellOf(['date' => '2026-12-04']), [1 => $lineRow(1, 10, null)]);
assert_true(strpos(bakery_planning_render_drawer($dCutLater, []), $cutText) === false, 'cut-off: a later day says nothing');
$dCutToday = $mkDrawer($cellOf(['date' => $T0]), [1 => $lineRow(1, 10, null)]);
assert_true($dCutToday['cell']['lock'] === 'lock_today' && strpos(bakery_planning_render_drawer($dCutToday, []), $cutText) === false, 'cut-off: today stays locked, with no cut-off note');

// Holidays: the bakery stays open, so a holiday is information.
$mR10 = $mBase;
$mR10['D'] = '2026-12-20';
$mR10['today'] = '2026-12-20';
$mR10['series'] = ['2026-12-25' => array_fill_keys(['blocked_with_pcs', 'closed_nc', 'expected_customers', 'expected_with_order', 'missing', 'orders_carry', 'orders_nc',
    'orders_nc_pcs', 'pcs', 'pcs_carry', 'planned', 'planned_pcs', 'removed_open', 'routed_empty', 'stops_nc', 'unpriced_lines', 'unrouted', 'unrouted_pcs'], 0)
    + ['standing_pcs_forecast' => 120, 'not_generated' => false, 'under_recorded' => false, 'holiday' => true, 'ordered_value' => null, 'confirmed_value' => null]];
$r10 = array_values(array_filter(bakery_planning_insights($mR10, $th), static function ($i) {
    return $i['rule'] === 'R10';
}));
assert_true($r10 !== [] && $r10[0]['severity'] === 'info' && $r10[0]['key'] === 'planning_console.ins_holiday_open', 'holidays: a holiday is information, not a warning');

echo "\n=== A-results weeks, closing, cash, drivers, customers (no DB) ===\n";
// A hand-built model: today and D are Wed 2 Dec 2026, results_weeks is 3, so the lens reads the
// weeks of 9, 16 and 23 Nov plus 30 Nov so far. Customers 1 and 2 stand every day.
// 9 Nov: routed, nothing closed. 16 Nov: two days with one order only (under-recorded).
// 23 Nov: customer 1 closed by driver 5 with cash on 4 days, an unpriced line, a carried copy.
$rsToday = '2026-12-02';
$rsName = '<b>"x\'';
$rsOrder = static function (array $row): array {
    return bakery_planning_normalize_order($row + [
        'status' => 'pending', 'standing_fill_blocked' => 0, 'n_lines' => 1, 'ordered_value' => 15, 'unpriced_lines' => 0,
        'assignment_id' => null, 'driver_id' => null, 'delivery_status' => null, 'carry_id' => null, 'removal_id' => null,
    ]);
};
$rsOrders = [];
$rsId = 1000;
foreach (bakery_planning_date_range('2026-11-09', '2026-12-02') as $rsD) {
    foreach ([1, 2] as $rsCid) {
        if ($rsCid === 2 && in_array($rsD, ['2026-11-16', '2026-11-17'], true)) {
            continue;
        }
        $rsId++;
        $rsRow = ['id' => $rsId, 'customer_id' => $rsCid, 'order_date' => $rsD, 'pcs' => 10, 'assignment_id' => $rsId, 'driver_id' => $rsCid === 1 ? 5 : 6];
        if ($rsD < '2026-11-16') {
            $rsRow['driver_id'] = 6;
        } elseif ($rsCid === 1) {
            $rsRow += ['delivery_status' => 'delivered', 'delivery_confirmed_at' => $rsD . ' 09:00:00', 'delivery_order_total' => 15,
                'delivered_pieces' => 10, 'credits_taken_back' => 2];
            if ($rsD >= '2026-11-23' && $rsD <= '2026-11-26') {
                $rsRow['amount_collected'] = 15;
            }
        }
        if ($rsCid === 2 && $rsD === '2026-11-24') {
            $rsRow['ordered_value'] = 0;
            $rsRow['unpriced_lines'] = 1;
        }
        if ($rsD === $rsToday) {
            $rsRow['pcs'] = 999;
        }
        $rsOrders[] = $rsOrder($rsRow);
    }
}
// A carried copy for customer 3: out of every total, out of the driver's stops.
$rsOrders[] = $rsOrder(['id' => 1999, 'customer_id' => 3, 'order_date' => '2026-11-27', 'pcs' => 5, 'assignment_id' => 1999, 'driver_id' => 5,
    'delivery_status' => 'delivered', 'delivery_confirmed_at' => '2026-11-27 10:00:00', 'delivery_order_total' => 50, 'amount_collected' => 50,
    'credits_taken_back' => 9, 'carry_id' => 77, 'carry_source_date' => '2026-11-26']);
$rsStandingLines = [];
$rsRoutes = [];
for ($rsDw = 1; $rsDw <= 7; $rsDw++) {
    foreach ([1, 2] as $rsCid) {
        $rsStandingLines[] = ['customer_id' => $rsCid, 'dow' => $rsDw, 'product_id' => 10, 'quantity' => 10];
        $rsRoutes[] = ['id' => $rsCid * 10 + $rsDw, 'customer_id' => $rsCid, 'dow' => $rsDw, 'driver_id' => $rsCid === 1 ? 5 : 6, 'route_order' => 1];
    }
}
$rsStanding = bakery_planning_index_standing($rsStandingLines, $rsRoutes);
$rsCustomers = [
    1 => ['id' => 1, 'name' => $rsName, 'is_active' => 1],
    2 => ['id' => 2, 'name' => 'Store 2', 'is_active' => 1],
    3 => ['id' => 3, 'name' => 'Store 3', 'is_active' => 1],
    4 => ['id' => 4, 'name' => 'Closed shop', 'is_active' => 0],
];
$rsTh = ['results_weeks' => 3] + bakery_planning_thresholds();
$rsSeries = bakery_planning_series($rsOrders, bakery_planning_date_range('2026-11-09', '2026-12-15'), $rsStanding, [], $rsToday, '2026-12-08');
$rsBucket = static function (int $ordered): array {
    return ['ordered' => $ordered, 'hatched' => false];
};
$rsTrend = [];
foreach (bakery_planning_date_range('2026-11-09', '2026-12-01') as $rsD) {
    $rsTrend[$rsD] = ['Pan Dulce' => 15, $rsName => 5];
}
$rsM = [
    'req' => bakery_planning_parse_request(['lens' => 'results', 'date' => $rsToday], $rsToday),
    'lens' => 'results',
    'today' => $rsToday,
    'horizon_end' => '2026-12-08',
    'window' => ['model_from' => '2026-11-09'],
    'th' => $rsTh,
    'drivers' => [5 => ['id' => 5, 'name' => $rsName], 6 => ['id' => 6, 'name' => 'Ana']],
    'core' => [
        'customers' => $rsCustomers,
        'orders' => $rsOrders,
        'orders_idx' => bakery_planning_index_orders($rsOrders),
        'standing' => $rsStanding,
        'series' => $rsSeries,
        'typical' => bakery_planning_typical($rsSeries, $rsStanding['customers_by_dow'], $rsToday, $rsTh, $rsToday),
        'photo_days' => [],
        'rows_all' => [
            1 => ['customer' => $rsCustomers[1], 'summary' => ['trend_pct' => -40, 'typical_week' => 100.0,
                'buckets' => [0 => $rsBucket(60), 1 => $rsBucket(60), 2 => $rsBucket(100), 3 => $rsBucket(100)],
                'next' => ['date' => '2026-12-03', 'pcs' => 10, 'driver_id' => 5, 'basis' => 'matches']]],
            2 => ['customer' => $rsCustomers[2], 'summary' => ['trend_pct' => 10, 'typical_week' => 70.0, 'buckets' => [],
                'next' => ['date' => '2026-12-03', 'pcs' => 10, 'driver_id' => null, 'basis' => 'missing']]],
            3 => ['customer' => $rsCustomers[3], 'summary' => ['trend_pct' => null, 'typical_week' => null, 'buckets' => [],
                'next' => ['date' => '2026-12-10', 'pcs' => 12, 'driver_id' => 5, 'basis' => 'forecast']]],
            4 => ['customer' => $rsCustomers[4], 'summary' => ['trend_pct' => -50, 'typical_week' => 70.0, 'buckets' => [], 'next' => null]],
        ],
    ],
    'lens_data' => [
        // A catalog figure in the meta must never reach a money cell.
        'products' => [10 => ['id' => 10, 'name' => 'Concha', 'line' => 'Pan Dulce', 'line_sort' => 1, 'price' => 99.0]],
        'line_trend' => $rsTrend,
    ],
    'insights' => [
        bakery_planning_insight('R5', 'R5-1', 'medium', 'planning_console.ins_lapsed', ['customer' => $rsName, 'pieces' => 70, 'date' => 'October 1'], ['customer_id' => 1, 'gate' => true]),
        bakery_planning_insight('R5', 'R5-3', 'medium', 'planning_console.ins_lapsed', ['customer' => 'Store 3', 'pieces' => 50, 'date' => 'October 9'], ['customer_id' => 3, 'gate' => true]),
        bakery_planning_insight('R5', 'R5-2', 'medium', 'planning_console.ins_lapsed_unknown', ['customer' => 'Store 2', 'pieces' => 70], ['customer_id' => 2, 'gate' => false]),
        bakery_planning_insight('R6', 'R6-2-5', 'medium', 'planning_console.ins_sell_through', ['customer' => 'Store 2', 'day' => 'Friday', 'pct' => 40,
            'ordered' => 90, 'count' => 9, 'suggest' => 5], ['customer_id' => 2, 'date' => '2026-12-04']),
        bakery_planning_insight('R1', 'R1-6', 'high', 'planning_console.ins_closeout', ['driver' => 'Ana', 'closed' => 0, 'stops' => 14], ['driver_id' => 6]),
    ],
];

$rsModel = bakery_planning_results_model($rsM);
$rsW = $rsModel['weeks'];
assert_eq(['2026-11-09', '2026-11-16', '2026-11-23', '2026-11-30'], array_keys($rsW), 'results: the weeks before D\'s week, then D\'s week');
assert_eq(['partial', 2, 4, 40], [$rsW['2026-11-30']['state'], $rsW['2026-11-30']['days_recorded'], $rsW['2026-11-30']['orders'], $rsW['2026-11-30']['pcs']],
    'results: D\'s week counts only the days before today (the 999 pieces today stay out)');
assert_eq([true, 2, false], [$rsW['2026-11-16']['hatched'], $rsW['2026-11-16']['under_days'], $rsW['2026-11-16']['clean']],
    'results: a week with 2 under-recorded days is hatched and not clean');
assert_eq(['not_recorded', null, null], [$rsW['2026-11-09']['closed_state'], $rsW['2026-11-09']['closed_pct'], $rsW['2026-11-09']['confirmed_value']],
    'results: stops with nothing closed are not recorded, never 0% and never $0 confirmed');
assert_true($rsW['2026-11-09']['credits_pcs'] === null && $rsW['2026-11-09']['cash_value'] === null, 'results: no closed stop means no door credits or cash figure, never 0');
assert_eq([140, 1, 5], [$rsW['2026-11-23']['pcs'], $rsW['2026-11-23']['orders_carry'], $rsW['2026-11-23']['pcs_carry']], 'results: the carried copy is counted apart, out of the pieces');
assert_eq([14, 7, 50], [$rsW['2026-11-23']['stops'], $rsW['2026-11-23']['closed'], $rsW['2026-11-23']['closed_pct']], 'results: closed share over routed non-carry stops');
assert_eq([195.0, 1], [$rsW['2026-11-23']['ordered_value'], $rsW['2026-11-23']['unpriced_lines']], 'results: ordered $ is the stored line value, the unpriced line counted');
assert_eq(105.0, $rsW['2026-11-23']['confirmed_value'], 'results: confirmed $ leaves the carried copy out');
assert_eq([60.0, 4, 57, 'ok'], [$rsW['2026-11-23']['cash_value'], $rsW['2026-11-23']['cash_n'], $rsW['2026-11-23']['cash_pct'], $rsW['2026-11-23']['cash_state']],
    'results: cash recorded on 4 of 7 closed stops, the carried copy\'s cash left out');
assert_eq(14, $rsW['2026-11-23']['credits_pcs'], 'results: door credits in pieces on closed stops, carried copy left out');
assert_eq([2, 140.0, 50], [$rsModel['avg']['n'], $rsModel['avg']['pcs'], $rsModel['avg']['closed_pct']],
    'results: averages use clean full weeks only; a not-recorded close share does not pull the average to 0');
assert_eq('2026-11-23', $rsModel['lead'], 'results: the lead week is the last week with every day recorded');

$rsBars = [];
foreach ($rsModel['chart']['bars'] as $rsBar) {
    $rsBars[$rsBar['monday']] = $rsBar;
}
assert_eq(['clean', 'hatched', 'clean', 'partial'], array_values(array_column($rsBars, 'kind')), 'results: chart bars carry clean, hatched and partial kinds');
assert_eq($rsModel['chart']['base_y'] - $rsBars['2026-11-16']['y'], $rsBars['2026-11-16']['h'], 'results: a hatched bar stands on the base line');
assert_true($rsBars['2026-11-16']['h'] >= $rsBars['2026-11-23']['h'], 'results: a hatched week is drawn full height, never low');

$rsDrivers = [];
foreach ($rsModel['drivers'] as $rsDr) {
    $rsDrivers[$rsDr['id']] = $rsDr;
}
assert_eq(['not_recorded', null, 14], [$rsDrivers[6]['weeks']['2026-11-09']['state'], $rsDrivers[6]['weeks']['2026-11-09']['pct'], $rsDrivers[6]['weeks']['2026-11-09']['stops']],
    'results: a driver with stops and nothing closed is not recorded, never 0%');
assert_eq([7, 7, 100], [$rsDrivers[5]['weeks']['2026-11-23']['stops'], $rsDrivers[5]['weeks']['2026-11-23']['closed'], $rsDrivers[5]['weeks']['2026-11-23']['pct']],
    'results: the carried copy is not one of the driver\'s stops');

assert_eq(['2026-11-30', '2026-11-23'], array_column($rsModel['weekday'][1]['recent'], 'date'), 'results: the last 2 clean Mondays, the under-recorded 16 Nov left out');
assert_eq([20, 20], array_column($rsModel['weekday'][1]['recent'], 'pcs'), 'results: weekday recent pieces leave carried copies out');
assert_eq(['Pan Dulce', $rsName], array_column($rsModel['lines']['rows'], 'line'), 'results: product lines in line order');
assert_eq(140, $rsModel['lines']['totals']['2026-11-23'], 'results: line pieces per week from the line trend');

assert_eq([1, 1, -40, 100, 60], [$rsModel['movers']['total'], $rsModel['movers']['items'][0]['customer_id'], $rsModel['movers']['items'][0]['trend_pct'],
    $rsModel['movers']['items'][0]['typical_week'], $rsModel['movers']['items'][0]['recent']], 'results: movers at 20% or more, inactive customers left out');
assert_eq([3, 1], [$rsModel['lapsing']['total'], $rsModel['keeps']['total']], 'results: lapsing from R5 and keeps less from R6 only');
assert_eq([1, 3, 2], array_column($rsModel['lapsing']['items'], 'customer_id'), 'results: lapsing with a working driver first, most standing pieces first');
assert_eq(['forecast', null], [$rsModel['lapsing']['items'][1]['next']['basis'], $rsModel['lapsing']['items'][2]['next']],
    'results: a next date after the horizon is a forecast; standing with no order on a generated date is neither');
assert_eq(['date' => '2026-12-03', 'pcs' => 10, 'driver_id' => 5, 'basis' => 'committed'], $rsModel['lapsing']['items'][0]['next'], 'results: a lapsing customer shows what is still on the books');
assert_eq(['since', '2026-11-30'], [$rsModel['trust']['cash_state'], $rsModel['trust']['cash_since']], 'results: the cash note names the week cash stopped being recorded');

$rsHtml = bakery_planning_render_lens_results($rsM);
assert_true(strpos($rsHtml, $rsName) === false, 'results: a customer, driver or line name with markup is never output raw');
assert_true(substr_count($rsHtml, bakery_planning_h($rsName)) >= 3, 'results: customer, driver and line names are escaped');
assert_true(strpos($rsHtml, ' style="') === false && stripos($rsHtml, '<style') === false && stripos($rsHtml, '<script') === false, 'results: no style attribute, style or script tag');
assert_true(preg_match('/\son[a-z]+=/i', $rsHtml) !== 1, 'results: no inline event handler');
assert_true(stripos($rsHtml, 'revenue') === false, 'results: confirmed money is never called revenue');
assert_true(strpos($rsHtml, '<tr class="is-hatched"><th scope="row">' . bakery_planning_h(bakery_planning_date_compact('2026-11-16'))) !== false, 'results: the hatched week row is tr.is-hatched');
$rsNov9 = '';
if (preg_match('#<tr><th scope="row">' . preg_quote(bakery_planning_h(bakery_planning_date_compact('2026-11-09')), '#') . '</th>.*?</tr>#s', $rsHtml, $rsMatch)) {
    $rsNov9 = $rsMatch[0];
}
assert_true($rsNov9 !== '' && strpos($rsNov9, bakery_planning_h(bakery_t('planning_console.not_recorded'))) !== false, 'results: the week with nothing closed reads not recorded');
assert_true($rsNov9 !== '' && strpos($rsNov9, bakery_planning_h(bakery_t('planning_console.results_pct', ['pct' => '0']))) === false && strpos($rsNov9, '$0') === false,
    'results: the week with nothing closed never reads 0% or $0');
assert_true(strpos($rsHtml, bakery_planning_h(bakery_planning_t('planning_console.flag_unpriced', ['count' => 1]))) !== false, 'results: unpriced lines are counted beside the stored money');
assert_true(strpos($rsHtml, bakery_planning_h(bakery_t('planning_console.results_carry_cell', ['orders' => bakery_planning_n('orders', 1), 'pieces' => bakery_planning_n('pieces', 5)]))) !== false,
    'results: carried copies are shown apart in their own column');
assert_true(strpos($rsHtml, 'pc-basis--past') !== false && strpos($rsHtml, 'pc-basis--committed') !== false, 'results: numbers carry their basis chip');
assert_true(preg_match('#<svg class="pc-results-chart"[^>]*role="img"[^>]*aria-labelledby=#', $rsHtml) === 1 && substr_count($rsHtml, '<title>') >= 4, 'results: the chart is labelled, one title per bar');
assert_true(strpos($rsHtml, 'pc-results-bar--hatched') !== false && preg_match('#<(rect|path|line|text)[^>]*\s(fill|stroke)=#', $rsHtml) !== 1, 'results: the hatched bar has its class, colors only from classes');
assert_true(strpos($rsHtml, bakery_planning_h(bakery_planning_self_link($rsM, ['customer_id' => 1, 'on' => '2026-12-03']))) !== false, 'results: a customer opens the drawer over this lens');
assert_true(strpos($rsHtml, bakery_planning_h(bakery_planning_link('hub', ['customer_id' => 1, 'date' => $rsToday]))) !== false, 'results: a customer links to the Customer Hub');
assert_true(strpos($rsHtml, bakery_planning_h(bakery_planning_self_link($rsM, ['lens' => 'week', 'date' => '2026-11-30']))) !== false, 'results: a recent weekday opens the week lens at that date');
assert_true(preg_match_all('/data-w="(\d+)"/', $rsHtml, $rsDw) > 0 && array_filter($rsDw[1], static function ($w) {
    return (int)$w % 5 !== 0 || (int)$w > 100;
}) === [], 'results: meter widths are 5-point steps');
assert_true(strpos($rsHtml, bakery_planning_h(bakery_t('planning_console.money_note'))) === false, 'results: the money note stays in the header, not repeated');

// A date ahead: D's week has nothing recorded yet, movers cannot be measured from this window.
$rsAhead = $rsM;
$rsAhead['req'] = bakery_planning_parse_request(['lens' => 'results', 'date' => '2026-12-21'], $rsToday);
$rsAheadModel = bakery_planning_results_model($rsAhead);
assert_eq(['2026-11-30', '2026-12-07', '2026-12-14', '2026-12-21'], array_keys($rsAheadModel['weeks']), 'results: a date ahead still reads results_weeks weeks back');
assert_eq(['partial', 'ahead', 'ahead'], [$rsAheadModel['weeks']['2026-11-30']['state'], $rsAheadModel['weeks']['2026-12-07']['state'], $rsAheadModel['weeks']['2026-12-21']['state']],
    'results: weeks after today have nothing recorded');
assert_eq('unavailable', $rsAheadModel['movers']['state'], 'results: movers need recorded weeks the window does not hold');
$rsAheadHtml = bakery_planning_render_lens_results($rsAhead);
assert_true(strpos($rsAheadHtml, bakery_planning_h(bakery_planning_t('planning_console.results_intro_ahead', ['count' => 3, 'date' => bakery_planning_date_short('2026-12-21')]))) !== false,
    'results: a date ahead says its week has nothing recorded yet');
assert_true(strpos($rsAheadHtml, bakery_planning_h(bakery_t('planning_console.results_movers_unavailable'))) !== false
    && strpos($rsAheadHtml, bakery_planning_h(bakery_planning_self_link($rsAhead, ['date' => $rsToday]))) !== false, 'results: a date too far ahead offers the lens at today for movers');
assert_true(strpos($rsHtml, bakery_planning_h(bakery_t('planning_console.results_movers_through', ['date' => bakery_planning_date_short('2026-12-01')]))) !== false,
    'results: movers say which weeks they are measured on');
assert_true(strpos($rsHtml, bakery_planning_h(bakery_t('planning_console.results_next_forecast', ['date' => bakery_planning_date_label('2026-12-10'), 'pieces' => bakery_planning_n('pieces', 12)]))) !== false
    && strpos($rsHtml, 'pc-basis--forecast') !== false, 'results: a forecast next date carries the approx mark and the forecast chip');
assert_true(strpos($rsHtml, '$99') === false && strpos($rsHtml, bakery_planning_h(bakery_planning_money_short(195.0))) !== false, 'results: money is the stored line value, never a catalog figure');

// Unpriced lines with no stored value: not recorded, never $0.
$rsUnpriced = bakery_planning_results_money(0.0, 2);
assert_true(strpos($rsUnpriced, bakery_planning_h(bakery_t('planning_console.not_recorded'))) !== false && strpos($rsUnpriced, '$0') === false
    && strpos($rsUnpriced, bakery_planning_h(bakery_planning_t('planning_console.flag_unpriced', ['count' => 2]))) !== false, 'results: every line unpriced reads not recorded with the count, never $0');
// Counted nouns: cash on closed stops, hatched weeks of all weeks.
assert_true(strpos($rsHtml, bakery_planning_h(bakery_t('planning_console.results_cash_on', ['done' => '4', 'stops' => bakery_planning_n('closed_stops', 7)]))) !== false,
    'results: cash coverage counts closed stops through the counted noun');
assert_true(strpos($rsHtml, bakery_planning_h(bakery_t('planning_console.results_hatched_count', ['count' => 1, 'weeks' => bakery_planning_t('planning_console.results_n_weeks', ['count' => 4])]))) !== false,
    'results: hatched weeks out of all recorded weeks, the weeks noun counted');

// A recorded week with no order at all, and weeks ahead: every weekly row still has one cell per column.
$rsGapTh = ['results_weeks' => 5] + bakery_planning_thresholds();
$rsGap = $rsAhead;
$rsGap['th'] = $rsGapTh;
$rsGap['req'] = bakery_planning_parse_request(['lens' => 'results', 'date' => '2026-12-07'], $rsToday);
$rsGap['window'] = ['model_from' => '2026-11-02'];
$rsGap['core']['series'] = bakery_planning_series($rsOrders, bakery_planning_date_range('2026-11-02', '2026-12-15'), $rsStanding, [], $rsToday, '2026-12-08');
$rsGapModel = bakery_planning_results_model($rsGap);
assert_eq([true, true, 0, null], [$rsGapModel['weeks']['2026-11-02']['nothing'], $rsGapModel['weeks']['2026-11-02']['hatched'], $rsGapModel['weeks']['2026-11-02']['orders'],
    $rsGapModel['weeks']['2026-11-02']['ordered_value']], 'results: a recorded week with no order is hatched, its money not recorded');
$rsGapHtml = bakery_planning_render_lens_results($rsGap);
$rsCellsOk = preg_match('#<table class="pc-table pc-results-weekly">.*?</table>#s', $rsGapHtml, $rsTable) === 1;
$rsCols = $rsCellsOk ? substr_count(preg_replace('#^.*?<thead>(.*?)</thead>.*$#s', '$1', $rsTable[0]), '<th ') : 0;
if ($rsCellsOk && preg_match_all('#<tr[^>]*>(.*?)</tr>#s', preg_replace('#^.*?</thead>#s', '', $rsTable[0]), $rsRows)) {
    foreach ($rsRows[1] as $rsRow) {
        $rsN = preg_match_all('#<t[hd](?:\s[^>]*)?>#', $rsRow) - preg_match_all('#<t[hd][^>]*colspan="\d+"#', $rsRow);
        if (preg_match_all('#colspan="(\d+)"#', $rsRow, $rsSpan)) {
            $rsN += array_sum(array_map('intval', $rsSpan[1]));
        }
        $rsCellsOk = $rsCellsOk && $rsN === $rsCols;
    }
}
assert_true($rsCellsOk && $rsCols === 13, 'results: every weekly row, a week with no order and a week ahead included, fills the 13 columns');
$rsPast = $rsM;
$rsPast['req'] = bakery_planning_parse_request(['lens' => 'results', 'date' => '2026-11-25'], $rsToday);
$rsPastHtml = bakery_planning_render_lens_results($rsPast);
assert_true(strpos($rsGapHtml, bakery_planning_h(bakery_t('planning_console.results_legend_partial'))) !== false
    && strpos($rsPastHtml, bakery_planning_h(bakery_t('planning_console.results_legend_partial'))) === false
    && strpos($rsPastHtml, bakery_planning_h(bakery_t('planning_console.results_chart_desc_partial'))) === false, 'results: the week-so-far legend shows only when a week is partial');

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
// The nightly snapshot has these drivers; the CI demo fixtures may not. Find them by name, else add them.
$driverIdFor = static function (string $name) use ($db, $mkDriver): int {
    $st = $db->prepare('SELECT id FROM drivers WHERE name = ? ORDER BY id LIMIT 1');
    $st->execute([$name]);
    $id = (int)($st->fetchColumn() ?: 0);
    return $id > 0 ? $id : $mkDriver($name);
};
$MARCOS = $driverIdFor('Marcos');
$SERGIO = $driverIdFor('Sergio');
$JUAN = $driverIdFor('Juan');
$driverNames = $db->query('SELECT id, name FROM drivers')->fetchAll(PDO::FETCH_KEY_PAIR);
assert_true(($driverNames[$MARCOS] ?? '') === 'Marcos' && ($driverNames[$SERGIO] ?? '') === 'Sergio' && ($driverNames[$JUAN] ?? '') === 'Juan', 'drivers Marcos, Sergio and Juan exist');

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
// Gaps list: dated order with no driver, and a driver whose dated order is empty while standing remains.
$GapU = $mkCustomer('PC Test GapU');
$mkDatedOrder($GapU, '2099-03-16', [[$P1, 18, 2.0]]);
$GapD = $mkCustomer('PC Test GapD');
$mkStanding($GapD, $P1, 1, 8);
$mkRoute($GapD, 1, $MARCOS, 980);
$GapD16 = $mkDatedOrder($GapD, '2099-03-16', [[$P1, 0, 2.0]]);
$mkAssign($GapD16, $MARCOS, '2099-03-16');
$KeepLo = $mkCustomer('PC Test KeepLo');
$KeepFew = $mkCustomer('PC Test KeepFew');
for ($k = 1; $k <= 8; $k++) {
    $dKeep = bakery_planning_add_days('2099-03-03', -7 * ($k - 1));
    $mkDatedOrder($KeepLo, $dKeep, [[$P1, 20, 2.0]], ['confirmed_at' => $dKeep . ' 12:00:00', 'delivered_pieces' => 6, 'credits' => 2, 'delivery_order_total' => 12.0]);
}
for ($k = 1; $k <= 3; $k++) {
    $dKeep = bakery_planning_add_days('2099-03-03', -7 * ($k - 1));
    $mkDatedOrder($KeepFew, $dKeep, [[$P1, 10, 2.0]], ['confirmed_at' => $dKeep . ' 12:00:00', 'delivered_pieces' => 9, 'credits' => 0, 'delivery_order_total' => 18.0]);
}
$NoGeo = $mkCustomer('PC Test NoGeo', ['lat' => null, 'lng' => null, 'zone_id' => null]);
$mkStanding($NoGeo, $P1, 2, 5);
$mkRoute($NoGeo, 2, $SERGIO, 981);
$NoHist = $mkCustomer('PC Test NoHist');
$mkStanding($NoHist, $P1, 2, 10);
$mkRoute($NoHist, 2, $MARCOS, 982);
$NullOrd = $mkCustomer('PC Test NullOrd');
$mkStanding($NullOrd, $P1, 2, 6);
$mkRoute($NullOrd, 2, $JUAN, null);
$DupR = $mkCustomer('PC Test DupR');
$mkStanding($DupR, $P1, 2, 6);
$mkRoute($DupR, 2, $MARCOS, 983);
$mkRoute($DupR, 2, $SERGIO, 984);

// Carry fragment stops on today.
$carryFx = null;
if ($PAN > 0 && $hasCarry) {
    $S1 = $mkCustomer('PC Test S1');
    $S2 = $mkCustomer('PC Test S2');
    $S3 = $mkCustomer('PC Test S3');
    $S4 = $mkCustomer('PC Test S4');
    $S5 = $mkCustomer('PC Test S5');
    $S6 = $mkCustomer('PC Test S6');
    $S7 = $mkCustomer('PC Test S7');
    $mkAssign($mkDatedOrder($S1, $T, [[$PAN, 10, 1.5]]), $SERGIO, $T, 'failed', "Skipped: closed\n");
    $mkAssign($mkDatedOrder($S2, $T, [[$PAN, 11, 1.5]]), $SERGIO, $T, 'failed');
    if ($hasRemovals) {
        $db->prepare('INSERT INTO dated_route_removals (delivery_date, customer_id, driver_id, removed_by_user_id) VALUES (?, ?, ?, ?)')->execute([$T, $S2, $SERGIO, 1]);
    }
    $mkAssign($mkDatedOrder($S3, $T, [[$P1, 9, 2.0]]), $SERGIO, $T, 'failed');
    $mkAssign($mkDatedOrder($S4, $T, [[$PAN, 12, 1.5]]), $SERGIO, $T, 'failed');
    $mkAssign($mkDatedOrder($S5, $T, [[$PAN, 15, 1.5]]), $SERGIO, $T, 'pending');
    $S6a = $mkAssign($mkDatedOrder($S6, $T, [[$PAN, 15, 1.5]]), $SERGIO, $T, 'failed');
    $S7o = $mkDatedOrder($S7, $T, [[$PAN, 15, 1.5]]);
    $S7a = $mkAssign($S7o, $SERGIO, $T, 'pending');
    require_once $root . '/includes/pan_carry.php';
    $carryTarget = bakery_pan_carry_next_service_date($db, $T);
    $mkDatedOrder($S4, $carryTarget, [[$PAN, 6, 1.5]]);
    $db->prepare("INSERT INTO route_carry_forwards (source_date, source_assignment_id, customer_id, driver_id, route_order, target_date, outcome, status)
                  VALUES (?, ?, ?, ?, 0, ?, 'requested', 'active')")->execute([$T, $S7a, $S7, $SERGIO, $carryTarget]);
    $carryFx = ['S1' => $S1, 'S2' => $S2, 'S3' => $S3, 'S4' => $S4, 'S5' => $S5, 'S6' => $S6, 'S7' => $S7, 'target' => $carryTarget];
} else {
    $skip('no pan dulce product or carry table: carry fragment cases');
}
echo "NOTE  fixtures: " . count($fx['customers']) . " customers, " . count($fx['orders']) . " orders\n";

$reqT = bakery_planning_parse_request(['date' => $T, 'lens' => 'week'], $T);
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
        $models[$sp . '/' . $vw] = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'lens' => 'week', 'span' => $sp, 'view' => $vw], $T), $T);
    }
    foreach (['today', 'plan', 'kitchen', 'results'] as $lensB6) {
        $models['lens/' . $lensB6] = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'lens' => $lensB6], $T), $T);
        bakery_planning_render_page($models['lens/' . $lensB6], null, []);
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
assert_true($threw === null, 'every lens build and render, drawer and carry exposure ran inside a READ ONLY transaction' . ($threw ? ': ' . $threw->getMessage() : ''));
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
// The March 2099 fixture dates hold almost no dated orders, so they read as not generated yet.
assert_true(!empty($model['strip']['2099-03-12']['not_generated']), 'a horizon date with no generated orders is not generated');
assert_true($cA['2099-03-12']['state'] === 'forecast' && empty($cA['2099-03-12']['attention']), 'no dated order on a date not generated yet is a neutral forecast, never missing');
$dNgA = bakery_planning_drawer($db, $A, '2099-03-12', $T);
assert_true(($dNgA['cell']['state'] ?? '') === 'forecast' && !in_array('create_dated_order', array_column($dNgA['actions'] ?? [], 'action'), true), 'the drawer agrees: forecast and no create_dated_order on a date not generated yet');
$ngIds = array_column($model['insights'], 'id');
assert_true(in_array('NG-2099-03-12', $ngIds, true), 'the rail keeps the not-generated item for that date');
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
foreach (bakery_planning_lenses() as $lensB7) {
    $reqB7 = bakery_planning_parse_request(['date' => $T, 'lens' => $lensB7], $T);
    bakery_planning_build($db, $reqB7, $T);
    $q0 = $questions();
    bakery_planning_build($db, $reqB7, $T);
    $q1 = $questions();
    $buildQueries = $q1 - $q0 - 1;
    assert_true($buildQueries <= 20, "a warm build with D = today runs <= 20 queries on the $lensB7 lens ($buildQueries)");
}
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
    assert_true((int)($exp['deduped'] ?? 0) >= 1, 'the carry estimate counts at least one deduped stop');
    assert_true(bakery_pan_carry_only_real_misses($db) === true, 'the real-miss carry rule is on');
    assert_true(!in_array($carryFx['S5'], $ids, true), 'an open pending stop is not counted under the real-miss rule');
    assert_true(in_array($carryFx['S6'], $ids, true), 'a not-delivered stop is counted');
    assert_true(in_array($carryFx['S7'], $ids, true), 'a manager-requested stop is counted even when a carry row already exists');
    // Direct loop over the canonical helpers, same rule as tonight's carry.
    $stops = 0;
    $pieces = 0;
    $onlyReal = bakery_pan_carry_only_real_misses($db);
    $recordedDrivers = $onlyReal ? [] : bakery_pan_carry_recorded_drivers($db, $T);
    $tgt = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ? LIMIT 1');
    foreach (bakery_pan_carry_source_stops($db, $T) as $stop) {
        if (!in_array((int)$stop['customer_id'], $fx['customers'], true)) {
            continue;
        }
        $existing = bakery_pan_carry_find($db, $T, (int)$stop['customer_id']);
        $requested = bakery_pan_carry_manager_requested_row($existing);
        if ($existing && !$requested) {
            continue;
        }
        if (bakery_pan_carry_was_carried_in($db, (int)$stop['customer_id'], $T) && !$requested) {
            continue;
        }
        if ($onlyReal) {
            $copy = bakery_pan_carry_real_miss_will_copy($db, $stop, $requested);
        } elseif (!$requested && !isset($recordedDrivers[(int)$stop['driver_id']])) {
            continue;
        } else {
            $copy = $requested
                ? bakery_pan_carry_real_miss_will_copy($db, $stop, true)
                : bakery_pan_carry_stop_is_eligible($db, $stop);
        }
        if (!$copy) {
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
    assert_true(count($fxRows) === $stops && array_sum(array_column($fxRows, 'pieces')) === $pieces && $pieces === 30, "fixture totals match a direct loop ($stops stops, $pieces pcs)");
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
    $mLast = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'lens' => 'week', 'span' => 'last'], $T), $T);
    $mZones = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'lens' => 'week', 'view' => 'zones'], $T), $T);
    $htmlLens = [];
    foreach (['today', 'plan', 'kitchen', 'results'] as $lensR) {
        $htmlLens[$lensR] = bakery_planning_render_page(bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'lens' => $lensR], $T), $T), null, []);
    }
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
    foreach (['next' => $htmlNext, 'last' => $htmlLast, 'zones' => $htmlZones] + $htmlLens as $label => $html) {
        assert_eq(1, preg_match_all('/<main class="pc pc--[a-z]+" data-pc-root/', $html), "$label: one <main data-pc-root>");
        assert_eq(1, preg_match_all('/<a class="pc-lens is-current" data-pc-lens="[a-z]+" href="[^"]*" aria-current="page">/', $html), "$label: the lens bar marks exactly one current lens");
        assert_eq(5, substr_count($html, 'data-pc-lens="'), "$label: the lens bar links all five lenses");
        if (isset($htmlLens[$label])) {
            assert_true(strpos($html, ' style="') === false, "$label: the lens adds no inline style attribute");
        }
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
    assert_eq(['date', 'today', 'lens', 'span', 'view', 'state', 'q', 'dates', 'urls', 'i18n'], array_keys($boot), 'bootstrap keys');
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
            $closedArgs = ['closed' => (int)$sAgg['closed_nc'], 'stops' => (int)$sAgg['stops_nc']];
            $pastOk = $pastOk && (strpos($li, htmlspecialchars(bakery_t('planning_console.strip_closed', $closedArgs), ENT_QUOTES, 'UTF-8')) !== false
                || strpos($li, (int)$sAgg['closed_nc'] . '/' . (int)$sAgg['stops_nc']) !== false);
        }
        if (!empty($sAgg['under_recorded']) && (int)$sAgg['orders_nc'] === 0) {
            $pastOk = $pastOk && strpos($li, '>' . htmlspecialchars(bakery_planning_n('stops', 0), ENT_QUOTES, 'UTF-8')) === false
                && strpos($li, htmlspecialchars(bakery_planning_n('pieces', 0), ENT_QUOTES, 'UTF-8')) === false;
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

echo "\n=== B12 a future D reads the same history ===\n";
$fNear = bakery_planning_plan_model(bakery_planning_build($db, bakery_planning_parse_request(['date' => bakery_planning_add_days($T, 1), 'lens' => 'plan'], $T), $T));
$fFar = bakery_planning_plan_model(bakery_planning_build($db, bakery_planning_parse_request(['date' => bakery_planning_add_days($T, 30), 'lens' => 'plan'], $T), $T));
assert_eq([$T, $T], [$fNear['before'], $fFar['before']], 'plan: history figures are read before today for D = today+1 and today+30');
assert_eq($fNear['load'], $fFar['load'], 'plan: driver own max does not change with a future D');
$fRel = static function (array $pm): array {
    $out = [];
    foreach ($pm['book']['rows'] as $dow => $r) {
        $out[$dow] = [$r['reliability'], $r['wape'], $r['band']];
    }
    return $out;
};
assert_eq($fRel($fNear), $fRel($fFar), 'plan: reliability and likely extras do not change with a future D');

echo "\n=== B13 route count matches Manager ===\n";
$routeDriver = $mkDriver('PC Route Agree');
$otherDriver = $mkDriver('PC Route Other');
$routeDate = $T;
for ($ri = 1; $ri <= 3; $ri++) {
    $mkAssign($mkDatedOrder($mkCustomer('PC Test Route ' . $ri), $routeDate, [[$P1, 5, 1.0]]), $routeDriver, $routeDate, $ri === 1 ? 'delivered' : 'pending');
}
$skipCids = [];
for ($ri = 1; $ri <= 2; $ri++) {
    $skipCids[] = $skipCid = $mkCustomer('PC Test Route Skip ' . $ri);
    $mkAssign($mkDatedOrder($skipCid, $routeDate, [[$P1, 5, 1.0]]), $routeDriver, $routeDate, 'cancelled');
}
$movedCid = $mkCustomer('PC Test Route Moved');
$movedOid = $mkDatedOrder($movedCid, $routeDate, [[$P1, 5, 1.0]]);
$mkAssign($movedOid, $routeDriver, $routeDate, 'cancelled');
$mkAssign($movedOid, $otherDriver, $routeDate, 'pending');
// A carried stop: Manager lists its assignment row, so the Console counts it too.
$carriedCid = $mkCustomer('PC Test Route Carried');
$carriedOid = $mkDatedOrder($carriedCid, $routeDate, [[$P1, 5, 1.0]]);
$carriedAid = $mkAssign($carriedOid, $routeDriver, $routeDate, 'pending');
if ($hasCarry) {
    $db->prepare("INSERT INTO route_carry_forwards (source_date, customer_id, driver_id, target_date, target_daily_order_id, target_assignment_id, outcome, status)
                  VALUES (?, ?, ?, ?, ?, ?, 'carried', 'active')")
        ->execute([bakery_planning_add_days($routeDate, -1), $carriedCid, $routeDriver, $routeDate, $carriedOid, $carriedAid]);
}
$routeReq = bakery_planning_parse_request(['date' => $routeDate, 'lens' => 'today'], $routeDate);
$routeModel = bakery_planning_build($db, $routeReq, $routeDate);
$mgrStops = bakery_planning_load_manager_stops($db, $routeDate);
$mgrN = count($mgrStops[$routeDriver] ?? []);
$consoleRow = null;
foreach (bakery_planning_today_road($routeModel, $routeDate)['drivers'] as $routeDriverRow) {
    if ((int)$routeDriverRow['driver_id'] === $routeDriver) {
        $consoleRow = $routeDriverRow;
    }
}
assert_eq(7, $mgrN, 'fixture route is 3 active stops, 2 skipped stops, 1 skipped row kept after a move and 1 carried stop');
assert_eq($mgrN, (int)($consoleRow['stops'] ?? -1), 'today: that route counts the same stops as Manager, the carried stop included');
assert_eq([35, 1], [(int)($consoleRow['pcs'] ?? -1), (int)($consoleRow['closed'] ?? -1)], 'today: pieces and closed come from the same 7 stops (7 x 5 pieces, 1 delivered)');
$routeLoadRow = bakery_planning_today_driver_load($routeModel, $routeDate)[$routeDriver] ?? [];
assert_eq($hasCarry ? 3 : 4, (int)($routeLoadRow['cap_stops'] ?? -1), 'the stop cap still counts live stops only: skipped and carried stops stay out');
foreach ($skipCids as $skipCid) {
    $skipCell = $routeModel['core']['rows_all'][$skipCid]['cells'][$routeDate] ?? [];
    assert_true(($skipCell['driver_id'] ?? null) === null, 'the grid gives an order whose only assignment is skipped no driver');
}
$movedCell = $routeModel['core']['rows_all'][$movedCid]['cells'][$routeDate] ?? [];
assert_eq($otherDriver, (int)($movedCell['driver_id'] ?? 0), 'the grid shows the live driver when a skipped row is still on the old route');
$routeHtml = bakery_planning_today_render_road($routeModel, bakery_planning_today_road($routeModel, $routeDate));
assert_true(strpos($routeHtml, bakery_planning_h(bakery_planning_n('stops', $mgrN))) !== false, 'the route card shows Manager\'s stop count');

echo "\n=== B14 planning gaps ===\n";
$planM = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'lens' => 'plan'], $T), $T);
$gaps = bakery_planning_gaps_model($planM);
$gapU = null;
$gapI = null;
$gapH = null;
$gapDrow = null;
foreach ($gaps['order_no_driver'] as $g) {
    if ((int)$g['customer_id'] === $GapU && $g['date'] === '2099-03-16') {
        $gapU = $g;
    }
    if ((int)$g['customer_id'] === $I && (int)$g['dow'] === 4) {
        $gapI = $g;
    }
    if ((int)$g['customer_id'] === $H && (int)$g['dow'] === 3) {
        $gapH = $g;
    }
}
foreach ($gaps['driver_no_order'] as $g) {
    if ((int)$g['customer_id'] === $GapD && $g['date'] === '2099-03-16') {
        $gapDrow = $g;
    }
}
assert_true($gapU !== null, 'gaps list includes a dated order with no driver');
assert_true($gapI !== null && is_array($gapI['action']) && ($gapI['action']['kind'] ?? '') === 'save_route' && (int)$gapI['action']['payload']['driver_id'] === $SERGIO, 'Route it posts save_route with the usual driver');
assert_true($gapH !== null && ($gapH['kind'] ?? '') === 'drop' && $gapH['drops'] !== [], 'an R3a drop row gets Drop payloads');
$dropProducts = [];
foreach ($gapH['drops'] as $drop) {
    assert_true(($drop['payload']['action'] ?? '') === 'save_order' && (int)($drop['payload']['quantity'] ?? -1) === 0, 'Drop posts save_order with quantity 0');
    $dropProducts[] = (int)$drop['payload']['product_id'];
}
assert_true(in_array($P1, $dropProducts, true), 'Drop zeros each standing product of that weekday');
assert_true($gapDrow !== null && $gapDrow['drops'] === [] && !empty($gapDrow['dated_zero']), 'a hand-zeroed dated order gets no Drop');
$planHtml = bakery_planning_render_page($planM, null, []);
assert_true(strpos($planHtml, 'data-pc-drop=') !== false, 'Plan lens renders a Drop button');
assert_true(strpos($planHtml, 'driver_assignment.php') !== false, 'Plan lens links a dated gap to Driver Assignment');
assert_true(strpos($planHtml, 'data-pc-action="save_route"') !== false, 'Plan lens offers Route it');
assert_true(strpos($planHtml, 'return=planning') !== false, 'the Driver Assignment link returns to planning');
preg_match('/data-confirm="([^"]*)"/', $planHtml, $dropConfirm);
$confirmText = html_entity_decode($dropConfirm[1] ?? '', ENT_QUOTES, 'UTF-8');
assert_true($confirmText !== '', 'Drop has a confirm');
if (isset($en['planning_console.confirm_drop_standing'])) {
    assert_true(strpos($confirmText, 'PC Test H') !== false, 'Drop confirm names the store');
    assert_true(stripos($confirmText, 'Wednesday') !== false || stripos($confirmText, bakery_planning_day_param(3)) !== false, 'Drop confirm names the weekday');
    assert_true(strpos($confirmText, '12') !== false, 'Drop confirm names the pieces');
} else {
    assert_eq('PC Test H', $gapH['name'], 'Drop row names the store while the confirm key is pending');
    assert_eq(3, (int)$gapH['dow'], 'Drop row names the weekday while the confirm key is pending');
    assert_eq(12, (int)$gapH['pieces'], 'Drop row names the pieces while the confirm key is pending');
}
$pastPlan = bakery_planning_build($db, bakery_planning_parse_request(['date' => bakery_planning_add_days($T, -1), 'lens' => 'plan'], $T), $T);
$pastGaps = bakery_planning_gaps_model($pastPlan);
$pastHtml = bakery_planning_render_gaps($pastPlan);
assert_true(!empty($pastGaps['before_today']), 'a D before today does not pretend the gaps window was read');
assert_true(strpos($pastHtml, 'planning_console.gaps_none') === false && strpos($pastHtml, bakery_t('planning_console.gaps_none')) === false, 'a D before today does not say None');
assert_true(strpos($pastHtml, 'lens=plan') !== false && strpos($pastHtml, 'date=' . $T) !== false, 'a D before today links to Plan at today');
preg_match_all('/data-pc-drop="([^"]*)"/', $planHtml, $dropM);
$dropOk = $dropM[1] !== [];
foreach ($dropM[1] as $raw) {
    $payloads = json_decode(html_entity_decode($raw, ENT_QUOTES, 'UTF-8'), true);
    $dropOk = $dropOk && is_array($payloads);
    foreach ((array)$payloads as $p) {
        $dropOk = $dropOk && ($p['action'] ?? '') === 'save_order' && (int)($p['quantity'] ?? -1) === 0;
    }
}
assert_true($dropOk, 'every Drop payload is save_order quantity 0');
assert_true(strpos($planHtml, 'driver_assignment_actions') === false, 'Plan lens never posts to Driver Assignment actions');
$jsSrcGaps = (string)file_get_contents($root . '/includes/planning_console.js');
assert_true(strpos($jsSrcGaps, "postOne('save_order'") !== false && strpos($jsSrcGaps, 'urls.som') !== false, 'Drop posts save_order to the standing-orders endpoint');
assert_true(strpos($jsSrcGaps, 'driver_assignment') === false, 'JS still never posts to driver_assignment.php');

$weekM = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'lens' => 'week'], $T), $T);
assert_true(!empty($weekM['rows'][$K]['lapse']), 'lapsed customer K carries the lapsed flag on the row');
assert_true(empty($weekM['rows'][$NoHist]['lapse']), 'standing with no routed history is not a lapse on the row');
$weekHtml = bakery_planning_render_page($weekM, null, []);
assert_true(strpos($weekHtml, 'pc-lapse') !== false, 'the customer row shows the last confirmed delivery line');
$dK = bakery_planning_drawer($db, $K, $T, $T);
$dKhtml = bakery_planning_render_drawer($dK, []);
assert_true(strpos($dKhtml, 'pc-lapse') !== false, 'the drawer shows the last confirmed delivery line');
assert_true(($dK['standing_week'] ?? 0) === 50, 'the drawer standing pieces a week match the books');
$dNoHist = bakery_planning_drawer($db, $NoHist, $T, $T);
assert_true(empty($dNoHist['lapse']), 'standing with no routed history is not a lapse in the drawer');
assert_true(strpos(bakery_planning_render_drawer($dNoHist, []), 'pc-lapse') === false, 'the drawer hides the lapse line when the R5 test fails');
$t10Html = bakery_planning_lapse_html(['rule' => 'T10'], null, 0);
assert_true(strpos($t10Html, '0') === false, 'a T10 lapse line does not print 0 standing pieces');

$resM = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'lens' => 'results'], $T), $T);
$keep = bakery_planning_keep_table($resM);
$keepLo = null;
$keepFew = null;
$prevPct = null;
$sorted = true;
foreach ($keep as $kr) {
    if ($prevPct !== null && $prevPct > (int)$kr['keep_pct']) {
        $sorted = false;
    }
    $prevPct = (int)$kr['keep_pct'];
    if ((int)$kr['customer_id'] === $KeepLo && (int)$kr['dow'] === 2) {
        $keepLo = $kr;
    }
    if ((int)$kr['customer_id'] === $KeepFew && (int)$kr['dow'] === 2) {
        $keepFew = $kr;
    }
}
assert_true($sorted, 'the keep table is sorted by the lowest keep rate');
assert_true($keepLo !== null && (int)$keepLo['ordered'] === 160 && (int)$keepLo['kept'] === 32 && (int)$keepLo['credited'] === 16 && (int)$keepLo['n'] === 8 && empty($keepLo['thin']), 'KeepLo ordered 160 kept 32 credited 16 over 8 Tuesdays');
assert_true($keepFew !== null && !empty($keepFew['thin']) && (int)$keepFew['n'] === 3, 'fewer than 8 closed stops is marked few deliveries');
$resHtml = bakery_planning_render_page($resM, null, []);
assert_true(strpos($resHtml, 'pc-keep') !== false && strpos($resHtml, 'pc-keep--thin') !== false, 'Results lens renders the keep table and the few-deliveries mark');

$gen = bakery_planning_generation_week($planM);
assert_eq(7, count($gen), 'the generation check covers 7 days');
$day0 = $gen[0];
$series0 = $planM['core']['series'][$day0['date']] ?? [];
assert_eq((int)($series0['expected_customers'] ?? -1), (int)$day0['expected'], 'generation check expected matches the series');
assert_eq((int)($series0['expected_with_order'] ?? -1), (int)$day0['generated'], 'generation check generated matches the series');
assert_eq(max(0, (int)$day0['expected'] - (int)$day0['generated']), (int)$day0['missing'], 'generation check missing is expected minus generated');
$full = null;
foreach ($gen as $gd) {
    if ((int)$gd['expected'] > 0 && (int)$gd['generated'] === (int)$gd['expected'] && empty($gd['not_generated'])) {
        $full = $gd;
        break;
    }
}
if ($full === null) {
    // Make one horizon day fully generated without touching the not-generated fixture date 2099-03-12.
    foreach ($planM['core']['customers'] as $cid => $cust) {
        if ((int)($cust['is_active'] ?? 0) !== 1) {
            continue;
        }
        if ((int)($planM['core']['standing']['pcs'][$cid][5] ?? 0) > 0 && empty($planM['core']['orders_idx'][$cid]['2099-03-13'])) {
            $mkDatedOrder((int)$cid, '2099-03-13', [[$P1, 1, 2.0]]);
        }
    }
    $planM = bakery_planning_build($db, bakery_planning_parse_request(['date' => $T, 'lens' => 'plan'], $T), $T);
    $gen = bakery_planning_generation_week($planM);
    foreach ($gen as $gd) {
        if ($gd['date'] === '2099-03-13') {
            $full = $gd;
        }
    }
}
assert_true($full !== null && empty($full['called_out']) && (int)$full['missing'] === 0, 'a fully generated day is not called out');
$ahead = bakery_planning_build($db, bakery_planning_parse_request(['date' => bakery_planning_add_days($T, 3), 'lens' => 'plan'], $T), $T);
$aheadGen = bakery_planning_generation_week($ahead);
$after = null;
foreach ($aheadGen as $gd) {
    if ($gd['date'] > (string)$ahead['horizon_end']) {
        $after = $gd;
        break;
    }
}
assert_true($after !== null && !empty($after['not_generated_yet']) && (int)$after['missing'] === 0 && empty($after['called_out']), 'a date after the horizon is not called missing');
$aheadHtml = bakery_planning_render_generation_week($ahead);
assert_true(strpos($aheadHtml, bakery_t('planning_console.genweek_not_yet')) !== false || strpos($aheadHtml, 'planning_console.genweek_not_yet') !== false, 'a date after the horizon reads not generated yet');
assert_true(strpos($planHtml, 'pc-genweek') !== false, 'Plan lens renders the 7-day generation check');
$counts = bakery_planning_date_generation_counts($db, '2099-03-11', $T, bakery_planning_add_days($T, 6));
assert_true(isset($counts['expected'], $counts['with_order'], $counts['not_generated']), 'date generation counts expose expected and with_order');

$quality = bakery_planning_quality_lists($planM);
$locIds = array_column($quality['location'], 'customer_id');
$inactIds = array_column($quality['inactive'], 'customer_id');
$nullIds = array_column($quality['route_order'], 'customer_id');
$dupIds = array_column($quality['dups'], 'customer_id');
assert_true(in_array($NoGeo, $locIds, true), 'quality list names a routed store with no map point');
assert_true(in_array($C, $inactIds, true), 'quality list names an inactive store that still has standing');
assert_true(in_array($NullOrd, $nullIds, true), 'quality list names a standing route with no stop order');
assert_true(in_array($DupR, $dupIds, true), 'quality list names a duplicate standing route');
$planHtml = bakery_planning_render_page($planM, null, []);
assert_true(strpos($planHtml, 'id="pc-dq-location"') !== false && strpos($planHtml, 'id="pc-dq-inactive"') !== false, 'Plan lens renders clickable data-quality lists');
assert_true(strpos($planHtml, 'id="pc-dq-route-order"') !== false && strpos($planHtml, 'id="pc-dq-dups"') !== false, 'Plan lens renders route-order and duplicate-route lists');
assert_true(strpos($planHtml, '<details class="pc-quality__block" id="pc-dq-location" open') === false, 'data-quality lists start closed');
assert_true(strpos($planHtml, 'customers.php') !== false, 'a no-map-point row links to Customers');
assert_true(strpos($planHtml, 'standing_routes.php') !== false, 'a route-order row links to Standing Routes');

$db->exec('SET SESSION TRANSACTION READ ONLY');
$db->exec('START TRANSACTION READ ONLY');
$roThrew = null;
try {
    bakery_planning_gaps_model($planM);
    bakery_planning_keep_table($resM);
    bakery_planning_generation_week($planM);
    bakery_planning_quality_lists($planM);
    bakery_planning_render_gaps($planM);
    bakery_planning_render_keep_table($resM);
    bakery_planning_carry_exposure($db, $T, $T);
    bakery_planning_date_generation_counts($db, '2099-03-11', $T, bakery_planning_add_days($T, 6));
} catch (Throwable $e) {
    $roThrew = $e;
}
$db->exec('COMMIT');
$db->exec('SET SESSION TRANSACTION READ WRITE');
assert_true($roThrew === null, 'gaps, keep table, generation check, quality lists and carry exposure ran inside a READ ONLY transaction' . ($roThrew ? ': ' . $roThrew->getMessage() : ''));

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

assert_eq([], array_slice(array_values(array_unique($GLOBALS['PC_PHP_WARNINGS'])), 0, 5), 'no PHP warning or notice from the console code');

echo "\n";
echo 'Planning console: ' . $GLOBALS['TEST_PASS'] . ' passed, ' . $GLOBALS['TEST_FAIL'] . ' failed, ' . count($skips) . " skipped\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
