<?php
/**
 * Bake-cover calendar for Production Center (no database).
 *
 * Usage: php tests/run_production_cadence_tests.php
 */
define('ACCESS_ALLOWED', true);

$root = dirname(__DIR__);
require_once $root . '/includes/production_cadence.php';

$failures = 0;
$assert = static function (bool $ok, string $msg) use (&$failures): void {
    if ($ok) {
        echo "PASS  $msg\n";
        return;
    }
    echo "FAIL  $msg\n";
    $failures++;
};

$assert(bakery_production_cadence_family('Pan Dulce') === BAKERY_PRODUCTION_CADENCE_DAILY, 'Pan Dulce is daily family');
$assert(bakery_production_cadence_family('Traditional') === BAKERY_PRODUCTION_CADENCE_DAILY, 'Traditional is daily family');
$assert(bakery_production_cadence_family('Sour Flour') === BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR, 'Sour Flour family');
$assert(bakery_production_cadence_family('Sour Flour Bread') === BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR, 'Sour Flour prefix family');

$assert(bakery_production_cadence_cover_weekdays(BAKERY_PRODUCTION_CADENCE_DAILY, 5) === [6, 7, 1], 'Friday pan dulce covers Sat, Sun, Mon');
$assert(bakery_production_cadence_cover_weekdays(BAKERY_PRODUCTION_CADENCE_DAILY, 1) === [2], 'Monday pan dulce covers Tuesday');
$assert(bakery_production_cadence_cover_weekdays(BAKERY_PRODUCTION_CADENCE_DAILY, 7) === [], 'Sunday is not a typical pan dulce bake');
$assert(bakery_production_cadence_typical_bake_weekdays(BAKERY_PRODUCTION_CADENCE_DAILY) === [1, 2, 3, 4, 5], 'Pan dulce produce Mon-Fri');

$assert(bakery_production_cadence_cover_weekdays(BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR, 2) === [3, 4, 5], 'SF Tuesday covers Wed-Fri');
$assert(bakery_production_cadence_cover_weekdays(BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR, 5) === [6, 7], 'SF Friday covers Sat-Sun');
$assert(bakery_production_cadence_cover_weekdays(BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR, 7) === [1], 'SF Sunday covers Monday');
$assert(bakery_production_cadence_bake_weekday_for_delivery(BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR, 2) === null, 'SF Tuesday delivery has no dedicated run');

// 2026-08-21 is Friday; 2026-08-17 is Monday.
$assert(
    bakery_production_cadence_cover_dates(BAKERY_PRODUCTION_CADENCE_DAILY, '2026-08-21') === ['2026-08-22', '2026-08-23', '2026-08-24'],
    'Friday 8/21 covers Sat-Sun and next Monday'
);
$assert(
    bakery_production_cadence_bake_date_for_delivery(BAKERY_PRODUCTION_CADENCE_DAILY, '2026-08-24') === '2026-08-21',
    'Monday pan dulce was baked previous Friday'
);
$assert(
    bakery_production_cadence_bake_date_for_delivery(BAKERY_PRODUCTION_CADENCE_DAILY, '2026-08-18') === '2026-08-17',
    'Tuesday pan dulce was baked Monday'
);
$assert(
    bakery_production_cadence_bake_date_for_delivery(BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR, '2026-08-24') === '2026-08-23',
    'Monday Sour Flour was baked Sunday'
);
$assert(
    bakery_production_cadence_bake_date_for_delivery(BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR, '2026-08-22') === '2026-08-21',
    'Saturday Sour Flour was baked Friday'
);
$assert(
    bakery_production_cadence_cover_dates(BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR, '2026-08-18') === ['2026-08-19', '2026-08-20', '2026-08-21'],
    'Tuesday SF bake covers Wed-Fri'
);

$weekRuns = bakery_production_cadence_runs_for_week('2026-08-17', '2026-08-23');
$dailyFriPrev = null;
$dailyFriThis = null;
$sfSun = null;
foreach ($weekRuns as $run) {
    if ($run['family'] === BAKERY_PRODUCTION_CADENCE_DAILY && $run['bake_date'] === '2026-08-14') {
        $dailyFriPrev = $run;
    }
    if ($run['family'] === BAKERY_PRODUCTION_CADENCE_DAILY && $run['bake_date'] === '2026-08-21') {
        $dailyFriThis = $run;
    }
    if ($run['family'] === BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR && $run['bake_date'] === '2026-08-16') {
        $sfSun = $run;
    }
}
$assert(is_array($dailyFriPrev), 'Week includes previous Friday pan dulce bake that covers this Monday');
$assert(($dailyFriPrev['cover_dates'] ?? []) === ['2026-08-15', '2026-08-16', '2026-08-17'], 'Previous Friday covers last weekend plus this Monday');
$assert(is_array($dailyFriThis), 'Week includes this Friday pan dulce bake');
$assert(($dailyFriThis['cover_dates'] ?? []) === ['2026-08-22', '2026-08-23', '2026-08-24'], 'This Friday covers weekend plus next Monday');
$assert(is_array($sfSun), 'Week includes Sunday Sour Flour bake for this Monday');

$monLegs = bakery_production_cadence_delivery_legs('2026-08-24');
$assert(count($monLegs) === 2, 'Monday delivery shows both families');
$assert($monLegs[0]['family'] === BAKERY_PRODUCTION_CADENCE_DAILY && $monLegs[0]['bake_date'] === '2026-08-21', 'Monday daily leg is Friday');
$assert($monLegs[1]['family'] === BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR && $monLegs[1]['bake_date'] === '2026-08-23', 'Monday SF leg is Sunday');

$assert(bakery_production_make_ahead_cover_length(0) === 1, 'N = 0 covers one delivery day');
$assert(bakery_production_make_ahead_cover_length(2) === 3, 'N = 2 covers three delivery days');
$assert(BAKERY_PRODUCTION_MAKE_AHEAD_WEEK_START === 2, 'make-ahead weeks start on Tuesday');

$tue = bakery_production_make_ahead_window(2, '2026-12-22');
$assert(($tue['cover_dates'] ?? []) === ['2026-12-22', '2026-12-23', '2026-12-24'], 'N=2 Tuesday window is Tue-Thu');
$assert(($tue['bake_date'] ?? '') === '2026-12-21', 'N=2 Tuesday window is baked Monday');
$nextTue = bakery_production_make_ahead_window(2, '2026-12-29');
$assert(($nextTue['bake_date'] ?? '') === '2026-12-28', 'the next Tuesday window is baked the Monday before');
$fri = bakery_production_make_ahead_window(2, '2026-12-26');
$assert(($fri['cover_dates'] ?? []) === ['2026-12-25', '2026-12-26', '2026-12-27'], 'N=2 Friday window is Fri-Sun');
$assert(($fri['bake_date'] ?? '') === '2026-12-24', 'N=2 Friday window is baked Thursday');
$mon = bakery_production_make_ahead_window(2, '2026-12-28');
$assert(($mon['cover_dates'] ?? []) === ['2026-12-28'], 'N=2 Monday leftover is one day');
$assert(($mon['bake_date'] ?? '') === '2026-12-27', 'N=2 Monday leftover is baked Sunday');
$windowProbe = $tue;

$yearOk = true;
foreach ([1, 2, 3, 4, 5, 6] as $n) {
    foreach (['2026-11-01', '2027-03-14'] as $anchor) {
        $cursor = new DateTimeImmutable($anchor);
        $seen = [];
        for ($i = 0; $i < 370; $i++) {
            $date = $cursor->format('Y-m-d');
            $window = bakery_production_make_ahead_window($n, $date);
            if (!is_array($window) || !in_array($date, $window['cover_dates'], true)) {
                $yearOk = false;
                break 3;
            }
            $first = new DateTimeImmutable($window['first_delivery']);
            $back = ((int)$first->format('N') - 2 + 7) % 7;
            $tueStart = $first->modify('-' . $back . ' days')->format('Y-m-d');
            $monEnd = (new DateTimeImmutable($tueStart))->modify('+6 days')->format('Y-m-d');
            foreach ($window['cover_dates'] as $coverDate) {
                if ($coverDate < $tueStart || $coverDate > $monEnd) {
                    $yearOk = false;
                    break 4;
                }
                if (isset($seen[$coverDate]) && $seen[$coverDate] !== $window['first_delivery']) {
                    $yearOk = false;
                    break 4;
                }
                $seen[$coverDate] = $window['first_delivery'];
            }
            $cursor = $cursor->modify('+1 day');
        }
    }
}
$assert($yearOk, 'for N=1-6 across a year, each date is in one window inside one Tuesday-Monday week');

require_once $root . '/tests/isolate_test_db.php';
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/production_plan.php';
$db = check_mysql_connection();
bakery_assert_local_test_target($db);

if (!column_exists($db, 'products', 'make_ahead_days')) {
    $missing = bakery_production_make_ahead($db, $windowProbe['bake_date']);
    $assert($missing === [], 'make-ahead is empty before the column exists');
    $db->exec((string)file_get_contents($root . '/database/schema/131_product_make_ahead.sql'));
    bakery_forget_column_exists('products', 'make_ahead_days');
}
$assert(column_exists($db, 'products', 'make_ahead_days'), 'make_ahead_days column exists after the migration');
$assert(bakery_production_make_ahead_days_map($db) === [], 'every product ships at make-ahead 0');

$aheadIds = $db->query('SELECT id FROM products ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
if (count($aheadIds) === 2) {
    $savedAheadDays = [];
    foreach ($aheadIds as $aheadId) {
        $aheadId = (int)$aheadId;
        $savedAheadDays[$aheadId] = (int)$db->query('SELECT make_ahead_days FROM products WHERE id = ' . $aheadId)->fetchColumn();
    }
    try {
        $db->prepare('UPDATE products SET make_ahead_days = 3 WHERE id IN (?, ?)')->execute([(int)$aheadIds[0], (int)$aheadIds[1]]);
        bakery_production_make_ahead_forget();
        bakery_demand_review_memo_enable();
        $fridayAhead = bakery_production_make_ahead($db, '2026-08-21');
        foreach ($aheadIds as $aheadId) {
            $aheadId = (int)$aheadId;
            $sum = 0;
            foreach (['2026-08-22', '2026-08-23', '2026-08-24'] as $coverDay) {
                $sum += (int)(bakery_operating_demand_by_product($db, $coverDay)['by_product'][$aheadId] ?? 0);
            }
            $assert(
                isset($fridayAhead[$aheadId]) && (int)$fridayAhead[$aheadId]['ahead_quantity'] === $sum,
                'make-ahead product ' . $aheadId . ' pools Friday Sat-Sun-Mon demand'
            );
            $assert(
                ($fridayAhead[$aheadId]['cover_dates'] ?? []) === ['2026-08-22', '2026-08-23', '2026-08-24'],
                'make-ahead product ' . $aheadId . ' Friday window is Sat-Sun-Mon'
            );
        }
        bakery_production_make_ahead_forget();
        $fridayAgain = bakery_production_make_ahead($db, '2026-08-21');
        foreach ($aheadIds as $aheadId) {
            $aheadId = (int)$aheadId;
            $assert(
                (int)($fridayAgain[$aheadId]['ahead_quantity'] ?? -1) === (int)($fridayAhead[$aheadId]['ahead_quantity'] ?? -2),
                'make-ahead product ' . $aheadId . ' total is the same after pooling again'
            );
        }
    } finally {
        $restoreAhead = $db->prepare('UPDATE products SET make_ahead_days = ? WHERE id = ?');
        foreach ($savedAheadDays as $aheadId => $days) {
            $restoreAhead->execute([$days, $aheadId]);
        }
        bakery_production_make_ahead_forget();
        bakery_demand_review_memo_disable();
    }
}

$christmas = bakery_production_holiday_for_date('2026-12-25');
$assert(is_array($christmas), 'Christmas is a named holiday');
$assert(($christmas['date'] ?? '') === '2026-12-25', 'Christmas keeps its date');
$assert(($christmas['name_en'] ?? '') === 'Christmas', 'Christmas has an English name');
$assert(($christmas['name_es'] ?? '') === 'Navidad', 'Christmas has a Spanish name');
$assert(bakery_production_holiday_for_date('2026-12-22') === null, 'an ordinary day is not a holiday');
$assert(bakery_production_holiday_for_date('not-a-date') === null, 'a bad date is not a holiday');

if ($failures > 0) {
    fwrite(STDERR, "$failures production cadence assertion(s) failed\n");
    exit(1);
}
echo "All production cadence tests passed\n";
exit(0);
