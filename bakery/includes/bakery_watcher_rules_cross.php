<?php
/**
 * Bakery Watcher rules: cross (claim #304).
 *
 * Patterns no single area sees: a daily habit that went quiet, long route
 * days that leave no records, an area cutting orders together, weekdays that
 * overload drivers, a store alone on its truck, how a holiday really went,
 * where the order book's bread goes, stores whose payment trail went cold,
 * and office work that happens late at night.
 *
 * Where a sentence needs a word that changes with the language (a weekday, a
 * holiday or a habit's name), the hit stores both, as *_en and *_es params,
 * and each language's text uses its own. Every hit fills both.
 *
 * Steps the owner chose not to record (bakery_operating_floor_untracked_types():
 * production plan, driver load, reconcile, invoice and COD turn-in) are never
 * watched here.
 *
 * "Pendiente de ayer" copies of a missed stop (route_carry_forwards, outcome
 * carried/restored, as Planning Console and the production rules treat them)
 * are not stops or orders of their own: every rule that counts stops or
 * booked pieces leaves them out. In late November they put whole routes on
 * every day of the week.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/** Weekday (1 = Mon .. 7 = Sun) as a plural phrase: ['Thursdays', 'jueves']. */
function bakery_watcher_cross_weekday(int $dow): array
{
    $en = [1 => 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays', 'Sundays'];
    $es = [1 => 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábados', 'domingos'];
    $dow = $dow === 0 ? 7 : max(1, min(7, $dow));
    return [$en[$dow], $es[$dow]];
}

/** One decimal, without a trailing .0: 18.3, 2. */
function bakery_watcher_cross_dec($n): string
{
    $out = number_format((float)$n, 1);
    return substr($out, -2) === '.0' ? substr($out, 0, -2) : $out;
}

/** A signed whole-number change in percent: -38%, +4%. */
function bakery_watcher_cross_change(float $ratio): string
{
    return sprintf('%+d%%', (int)round(($ratio - 1) * 100));
}

function bakery_watcher_rules_cross(): array
{
    $holidayHit = static function (array $r, array $ctx): ?array {
        $hBack = (float)$r['h_left'] > 0 ? (float)$r['h_back_pcs'] / (float)$r['h_left'] : 0.0;
        $bBack = (float)$r['b_left'] > 0 ? (float)$r['b_back_pcs'] / (float)$r['b_left'] : 0.0;
        $hLeft = (float)$r['h_closed_ordered'] > 0 ? (float)$r['h_closed_left'] / (float)$r['h_closed_ordered'] : 0.0;
        $bLeft = (float)$r['b_closed_ordered'] > 0 ? (float)$r['b_closed_left'] / (float)$r['b_closed_ordered'] : 0.0;
        $worse = $bBack > 0 && $hBack >= 1.5 * $bBack && $hBack - $bBack >= 0.03;
        return [
            'subject' => 'holiday:' . $r['holiday'],
            'params' => [
                'holiday_en' => (string)$r['name_en'],
                'holiday_es' => (string)$r['name_es'],
                'holiday_day' => (string)$r['holiday'],
                'h_back' => bakery_watcher_pct($hBack),
                'b_back' => bakery_watcher_pct($bBack),
                'h_left' => bakery_watcher_pct($hLeft),
                'b_left' => bakery_watcher_pct($bLeft),
                'h_closed' => bakery_watcher_num($r['h_closed']),
                'h_stops' => bakery_watcher_num($r['h_stops']),
                'b_stops' => bakery_watcher_num($r['b_stops']),
                'pair_count' => bakery_watcher_num($r['h_pairs']),
                'base_count' => bakery_watcher_num($r['base_count']),
            ],
            'severity' => $worse ? 2 : 1,
            'link' => 'route_summary.php?date=' . $r['holiday'],
            'score' => round(abs($hBack - $bBack) * 100, 1),
        ];
    };

    return [
        'cross_habit_gone_dark' => [
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'customers', 'inventory_movements', 'pack_progress', 'time_clock_punches'],
            'limit' => 4,
            // A bakery-wide habit: recorded on 8+ days in the 8 weeks before it
            // stopped. It is asked about once, while it has been quiet for 2 to 6
            // weeks, and then the note clears itself. A driver who stops closing
            // stops or taking photos is delivery_silent_route and
            // delivery_driver_proof_scorecard, so drivers are not repeated here.
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t),
w AS (SELECT p.t, DATE_SUB(p.t, INTERVAL 120 DAY) AS lo FROM p),
sig AS (
  SELECT 'door_cash' AS s, o.order_date AS d
  FROM daily_orders o JOIN w ON o.order_date >= w.lo AND o.order_date < w.t
  JOIN customers c ON c.id = o.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
  WHERE o.amount_collected > 0 GROUP BY o.order_date
  UNION ALL
  SELECT 'bake_recorded', m.delivery_date
  FROM inventory_movements m JOIN w ON m.delivery_date >= w.lo AND m.delivery_date < w.t
  WHERE m.movement_type = 'production' GROUP BY m.delivery_date
  UNION ALL
  SELECT 'pack_ticked', pp.pack_date
  FROM pack_progress pp JOIN w ON pp.pack_date >= w.lo AND pp.pack_date < w.t GROUP BY pp.pack_date
  UNION ALL
  SELECT 'time_clock', DATE(tc.clock_in_at)
  FROM time_clock_punches tc JOIN w ON tc.clock_in_at >= TIMESTAMP(w.lo) AND tc.clock_in_at < TIMESTAMP(w.t)
  GROUP BY DATE(tc.clock_in_at)
),
ls AS (SELECT s, MAX(d) AS last_seen FROM sig GROUP BY s)
SELECT ls.s, ls.last_seen, DATEDIFF(w.t, ls.last_seen) AS dark,
  SUM(sig.d > DATE_SUB(ls.last_seen, INTERVAL 56 DAY)) AS days_before
FROM ls JOIN sig ON sig.s = ls.s CROSS JOIN w
GROUP BY ls.s, ls.last_seen, w.t
HAVING dark BETWEEN 14 AND 42 AND days_before >= 8",
            'hit' => static function (array $r, array $ctx): ?array {
                $labels = [
                    'door_cash' => ['cash recorded at the door', 'efectivo registrado en la entrega', 'billing_center.php?panel=cod'],
                    'bake_recorded' => ['bake counts recorded', 'conteos de horneado registrados', 'production.php'],
                    'pack_ticked' => ['pack list check-offs', 'marcas en la lista de empaque', 'pack_list.php'],
                    'time_clock' => ['time clock punches', 'registros en el reloj checador', 'time_clock.php'],
                ];
                $s = (string)$r['s'];
                if (!isset($labels[$s])) {
                    return null;
                }
                [$en, $es, $link] = $labels[$s];
                return [
                    'subject' => 'habit:' . $s,
                    'params' => [
                        'habit_en' => $en,
                        'habit_es' => $es,
                        'last_day' => (string)$r['last_seen'],
                        'dark_days' => bakery_watcher_num($r['dark']),
                        'habit_days' => bakery_watcher_num($r['days_before']),
                    ],
                    'link' => $link,
                    'score' => (float)$r['days_before'],
                ];
            },
        ],

        'cross_driver_overload_records_vanish' => [
            'kind' => 'risk',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_order_assignments', 'daily_orders', 'daily_order_items', 'customers', 'drivers',
                'route_load_settings', 'route_carry_forwards'],
            'limit' => 4,
            // Last 6 weeks, per live driver: days over the stop limit against the
            // driver's other days. Weeks in which the driver closed nothing at all
            // (working off the app) are left out, so only the long days stand out.
            // "Pendiente de ayer" copies of a missed stop are not stops of their
            // own (they made November days look 17 stops long).
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t),
w AS (SELECT DATE_SUB(p.t, INTERVAL 42 DAY) AS lo, p.t AS hi,
        COALESCE((SELECT MAX(s.max_stops) FROM route_load_settings s), 15) AS lim FROM p),
dd AS (
  SELECT a.delivery_date AS d, a.driver_id, COUNT(DISTINCT o.customer_id) AS stops,
    COUNT(DISTINCT CASE WHEN o.status IN ('delivered', 'invoiced') OR o.delivery_confirmed_at IS NOT NULL
         OR a.delivery_status = 'delivered' THEN o.customer_id END) AS closed
  FROM daily_order_assignments a
  JOIN w ON a.delivery_date >= w.lo AND a.delivery_date < w.hi
  JOIN daily_orders o ON o.id = a.daily_order_id
  JOIN customers c ON c.id = o.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
  JOIN drivers dr ON dr.id = a.driver_id AND dr.archived = 0
  WHERE a.delivery_status <> 'cancelled'
    AND NOT EXISTS (SELECT 1 FROM route_carry_forwards f WHERE f.target_date = a.delivery_date
      AND f.customer_id = o.customer_id AND f.target_daily_order_id = o.id
      AND f.status = 'active' AND f.outcome IN ('carried', 'restored'))
    AND EXISTS (SELECT 1 FROM daily_order_items i WHERE i.daily_order_id = o.id AND i.quantity > 0)
  GROUP BY a.delivery_date, a.driver_id),
wk AS (SELECT driver_id, YEARWEEK(d, 3) AS yw FROM dd GROUP BY driver_id, YEARWEEK(d, 3) HAVING SUM(closed) > 0),
dh AS (
  SELECT dd.driver_id, dd.stops > w.lim AS heavy, dd.stops, dd.closed, w.lim
  FROM dd JOIN wk ON wk.driver_id = dd.driver_id AND wk.yw = YEARWEEK(dd.d, 3) CROSS JOIN w),
g AS (
  SELECT dh.driver_id, dh.heavy, COUNT(*) AS days, SUM(dh.stops) AS stops, SUM(dh.closed) AS closed,
    MAX(dh.lim) AS lim
  FROM dh
  GROUP BY dh.driver_id, dh.heavy)
SELECT h.driver_id, dr.name AS driver_name, h.lim, h.days AS heavy_days, h.stops / h.days AS heavy_avg,
  h.closed / h.stops AS heavy_rate, l.days AS normal_days, l.stops / l.days AS normal_avg,
  l.closed / l.stops AS normal_rate, h.stops - h.closed AS heavy_open
FROM g h
JOIN g l ON l.driver_id = h.driver_id AND l.heavy = 0
JOIN drivers dr ON dr.id = h.driver_id
WHERE h.heavy = 1 AND h.days >= 4 AND l.days >= 4 AND l.closed / l.stops >= 0.30
  AND h.closed / h.stops < 0.5 * (l.closed / l.stops)",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'driver:' . (int)$r['driver_id'],
                    'params' => [
                        'driver' => (string)$r['driver_name'],
                        'heavy_days' => bakery_watcher_num($r['heavy_days']),
                        'heavy_avg' => bakery_watcher_cross_dec($r['heavy_avg']),
                        'heavy_rate' => bakery_watcher_pct($r['heavy_rate']),
                        'normal_rate' => bakery_watcher_pct($r['normal_rate']),
                        'normal_avg' => bakery_watcher_cross_dec($r['normal_avg']),
                        'stop_limit' => bakery_watcher_num($r['lim']),
                        'open_count' => bakery_watcher_num($r['heavy_open']),
                    ],
                    'link' => 'standing_routes.php?driver_id=' . (int)$r['driver_id'],
                    'score' => (float)$r['heavy_open'],
                ];
            },
        ],

        'cross_area_wide_drop' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'zones', 'standing_routes', 'drivers',
                'route_carry_forwards'],
            'limit' => 3,
            // Last 3 weeks against the 3 before, per zone. Fires when most of the
            // zone's bigger stores (200+ pieces in the earlier 3 weeks) cut by a
            // quarter, and the zone fell at least 15 points more than the rest of
            // the bakery (so a bakery-wide dip or a data gap does not fire).
            // "Pendiente de ayer" copies are left out: in late November they
            // put a store's bread on every day of the week and made Daly City
            // look like it fell 38% when nothing changed.
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t),
w AS (SELECT DATE_SUB(p.t, INTERVAL 42 DAY) AS lo, DATE_SUB(p.t, INTERVAL 21 DAY) AS mid, p.t AS hi FROM p),
it0 AS (
  SELECT c.zone_id, o.customer_id, o.order_date >= w.mid AS recent, i.quantity
  FROM daily_orders o
  JOIN w ON o.order_date >= w.lo AND o.order_date < w.hi
  JOIN customers c ON c.id = o.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
    AND c.is_active = 1 AND c.archived_at IS NULL AND c.zone_id IS NOT NULL
  JOIN daily_order_items i ON i.daily_order_id = o.id AND i.quantity > 0
    AND COALESCE(i.is_no_charge, 0) = 0 AND COALESCE(i.is_store_credit, 0) = 0
  WHERE NOT EXISTS (SELECT 1 FROM route_carry_forwards f WHERE f.target_date = o.order_date
      AND f.customer_id = o.customer_id AND f.target_daily_order_id = o.id
      AND f.status = 'active' AND f.outcome IN ('carried', 'restored'))),
it AS (
  SELECT zone_id, customer_id, recent, SUM(quantity) AS q
  FROM it0 GROUP BY zone_id, customer_id, recent),
cs AS (
  SELECT zone_id, customer_id, COALESCE(SUM(CASE WHEN recent = 0 THEN q END), 0) AS b,
    COALESCE(SUM(CASE WHEN recent = 1 THEN q END), 0) AS r
  FROM it GROUP BY zone_id, customer_id),
z AS (
  SELECT zone_id, SUM(b >= 200) AS big_stores, SUM(b >= 200 AND r < 0.75 * b) AS stores_down,
    SUM(b) AS before_pcs, SUM(r) AS recent_pcs
  FROM cs GROUP BY zone_id),
tot AS (SELECT SUM(before_pcs) AS b, SUM(recent_pcs) AS r FROM z),
rt AS (
  SELECT c.zone_id, sr.driver_id, COUNT(*) AS n
  FROM standing_routes sr
  JOIN customers c ON c.id = sr.customer_id AND c.is_active = 1 AND c.archived_at IS NULL
  JOIN drivers d ON d.id = sr.driver_id AND d.archived = 0
  GROUP BY c.zone_id, sr.driver_id),
top AS (
  SELECT zone_id, driver_id, n, SUM(n) OVER (PARTITION BY zone_id) AS zone_n,
    ROW_NUMBER() OVER (PARTITION BY zone_id ORDER BY n DESC, driver_id) AS rk
  FROM rt)
SELECT z.zone_id, zn.name AS zone_name, z.big_stores, z.stores_down, z.before_pcs, z.recent_pcs,
  (tot.r - z.recent_pcs) / NULLIF(tot.b - z.before_pcs, 0) AS rest_ratio,
  dn.name AS main_driver, top.n / top.zone_n AS main_share
FROM z
JOIN zones zn ON zn.id = z.zone_id
CROSS JOIN tot
LEFT JOIN top ON top.zone_id = z.zone_id AND top.rk = 1
LEFT JOIN drivers dn ON dn.id = top.driver_id
WHERE z.big_stores >= 3 AND z.stores_down >= 3 AND z.stores_down >= 0.6 * z.big_stores
  AND z.recent_pcs < 0.85 * z.before_pcs
  AND z.recent_pcs / z.before_pcs < (tot.r - z.recent_pcs) / NULLIF(tot.b - z.before_pcs, 0) - 0.15",
            'hit' => static function (array $r, array $ctx): ?array {
                if ($r['main_driver'] === null || (float)$r['before_pcs'] <= 0) {
                    return null;
                }
                $ratio = (float)$r['recent_pcs'] / (float)$r['before_pcs'];
                return [
                    'subject' => 'zone:' . (int)$r['zone_id'],
                    'params' => [
                        'area_name' => (string)$r['zone_name'],
                        'down_stores' => bakery_watcher_num($r['stores_down']),
                        'big_stores' => bakery_watcher_num($r['big_stores']),
                        'area_change' => bakery_watcher_cross_change($ratio),
                        'rest_change' => bakery_watcher_cross_change((float)$r['rest_ratio']),
                        'before_wk' => bakery_watcher_num((float)$r['before_pcs'] / 3),
                        'recent_wk' => bakery_watcher_num((float)$r['recent_pcs'] / 3),
                        'main_driver' => (string)$r['main_driver'],
                        'main_share' => bakery_watcher_pct($r['main_share']),
                    ],
                    'link' => 'account_health.php',
                    'score' => round((1 - $ratio) * 100, 1),
                ];
            },
        ],

        'cross_weekday_load_imbalance' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_order_assignments', 'daily_orders', 'daily_order_items', 'customers', 'drivers',
                'route_load_settings', 'route_carry_forwards'],
            'limit' => 2,
            // Last 4 weeks: stops per driver by weekday. Fires when the busiest
            // weekday runs 13+ stops a driver, 1.6x the lightest Monday-Saturday,
            // and went over the stop limit at least twice. Sunday is never the
            // "light" day: it is small on purpose. A driver-day of 1-2 stops (a
            // market stand, one special drop) is not a route and does not count
            // as a driver out that day; "Pendiente de ayer" copies are left out.
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t),
w AS (SELECT DATE_SUB(p.t, INTERVAL 28 DAY) AS lo, p.t AS hi,
        COALESCE((SELECT MAX(s.max_stops) FROM route_load_settings s), 15) AS lim FROM p),
d AS (
  SELECT a.delivery_date, a.driver_id, COUNT(DISTINCT o.customer_id) AS stops
  FROM daily_order_assignments a
  JOIN w ON a.delivery_date >= w.lo AND a.delivery_date < w.hi
  JOIN daily_orders o ON o.id = a.daily_order_id
  JOIN customers c ON c.id = o.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
  JOIN drivers dr ON dr.id = a.driver_id AND dr.archived = 0
  WHERE a.delivery_status <> 'cancelled'
    AND NOT EXISTS (SELECT 1 FROM route_carry_forwards f WHERE f.target_date = a.delivery_date
      AND f.customer_id = o.customer_id AND f.target_daily_order_id = o.id
      AND f.status = 'active' AND f.outcome IN ('carried', 'restored'))
    AND EXISTS (SELECT 1 FROM daily_order_items i WHERE i.daily_order_id = o.id AND i.quantity > 0)
  GROUP BY a.delivery_date, a.driver_id
  HAVING COUNT(DISTINCT o.customer_id) >= 3),
wd AS (
  SELECT WEEKDAY(d.delivery_date) + 1 AS dow, COUNT(DISTINCT d.delivery_date) AS days,
    SUM(d.stops) / COUNT(*) AS per_driver, COUNT(*) / COUNT(DISTINCT d.delivery_date) AS drivers_per_day,
    SUM(d.stops > w.lim) AS over_days, MAX(w.lim) AS lim
  FROM d CROSS JOIN w
  GROUP BY WEEKDAY(d.delivery_date) + 1
  HAVING COUNT(DISTINCT d.delivery_date) >= 3),
r AS (SELECT wd.*, ROW_NUMBER() OVER (ORDER BY per_driver DESC) AS rk_hi,
        ROW_NUMBER() OVER (ORDER BY CASE WHEN dow = 7 THEN 1 ELSE 0 END, per_driver ASC) AS rk_lo FROM wd)
SELECT hi.dow AS busy_dow, hi.per_driver AS busy_per_driver, hi.drivers_per_day AS busy_drivers, hi.over_days,
  lo.dow AS light_dow, lo.per_driver AS light_per_driver, lo.drivers_per_day AS light_drivers, hi.lim
FROM r hi
JOIN r lo ON lo.rk_lo = 1 AND lo.dow <> 7
WHERE hi.rk_hi = 1 AND hi.dow <> lo.dow AND hi.per_driver >= 13 AND hi.per_driver >= 1.6 * lo.per_driver
  AND hi.over_days >= 2",
            'hit' => static function (array $r, array $ctx): ?array {
                [$busyEn, $busyEs] = bakery_watcher_cross_weekday((int)$r['busy_dow']);
                [$lightEn, $lightEs] = bakery_watcher_cross_weekday((int)$r['light_dow']);
                return [
                    'subject' => 'weekdays:' . (int)$r['busy_dow'] . ':' . (int)$r['light_dow'],
                    'params' => [
                        'busy_en' => $busyEn,
                        'busy_es' => $busyEs,
                        'light_en' => $lightEn,
                        'light_es' => $lightEs,
                        'busy_load' => bakery_watcher_cross_dec($r['busy_per_driver']),
                        'light_load' => bakery_watcher_cross_dec($r['light_per_driver']),
                        'busy_crew' => bakery_watcher_cross_dec($r['busy_drivers']),
                        'light_crew' => bakery_watcher_cross_dec($r['light_drivers']),
                        'over_count' => bakery_watcher_num($r['over_days']),
                        'stop_limit' => bakery_watcher_num($r['lim']),
                    ],
                    'link' => 'standing_routes.php?view=board',
                    'score' => round((float)$r['busy_per_driver'] / max(0.1, (float)$r['light_per_driver']), 2),
                ];
            },
        ],

        'cross_neighbor_on_other_truck' => [
            'kind' => 'idea',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['standing_routes', 'standing_orders', 'customers', 'drivers', 'route_load_settings'],
            'limit' => 5,
            // Weekly plan only (standing routes with a standing order that day).
            // A store with no neighbour on its own truck within 500 m, while 2+
            // stores within 500 m are all on one other live driver who still has
            // room under the stop limit. The store's own driver must run a real
            // route that day (4+ stops): a 1-2 stop day is a market stand or a
            // special trip, not a detour. Locations are used, never shown; stops
            // without a map pin are counted so the text can say so.
            'sql' => "WITH st AS (
  SELECT sr.day_of_week AS dow, sr.driver_id, sr.customer_id, c.latitude AS lat, c.longitude AS lng,
    (c.latitude IS NULL OR c.latitude = 0 OR c.longitude IS NULL OR c.longitude = 0) AS nopin
  FROM standing_routes sr
  JOIN customers c ON c.id = sr.customer_id AND c.is_active = 1 AND c.archived_at IS NULL
    AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
  JOIN drivers d ON d.id = sr.driver_id AND d.archived = 0
  WHERE EXISTS (SELECT 1 FROM standing_orders so WHERE so.customer_id = sr.customer_id AND so.quantity > 0
      AND (so.day_of_week = sr.day_of_week OR (so.day_of_week = 0 AND sr.day_of_week = 7)))),
s AS (SELECT dow, driver_id, customer_id, lat, lng FROM st WHERE nopin = 0),
cnt AS (SELECT dow, driver_id, COUNT(DISTINCT customer_id) AS n, SUM(nopin) AS nopin FROM st GROUP BY dow, driver_id),
pr AS (
  SELECT a.dow, a.customer_id, a.driver_id, b.driver_id AS nb_driver,
    6371 * 2 * ASIN(SQRT(POW(SIN(RADIANS(b.lat - a.lat) / 2), 2)
      + COS(RADIANS(a.lat)) * COS(RADIANS(b.lat)) * POW(SIN(RADIANS(b.lng - a.lng) / 2), 2))) AS km
  FROM s a JOIN s b ON a.dow = b.dow AND a.customer_id <> b.customer_id
    AND ABS(a.lat - b.lat) < 0.01 AND ABS(a.lng - b.lng) < 0.012),
agg AS (
  SELECT dow, customer_id, driver_id,
    SUM(km <= 0.5 AND nb_driver = driver_id) AS own_nb,
    SUM(km <= 0.5 AND nb_driver <> driver_id) AS other_nb,
    COUNT(DISTINCT CASE WHEN km <= 0.5 AND nb_driver <> driver_id THEN nb_driver END) AS other_drivers,
    MAX(CASE WHEN km <= 0.5 AND nb_driver <> driver_id THEN nb_driver END) AS other_driver
  FROM pr GROUP BY dow, customer_id, driver_id)
SELECT agg.dow, agg.customer_id, c.name AS store_name, agg.driver_id, d1.name AS driver_name,
  agg.other_driver, d2.name AS other_name, agg.other_nb, c1.n AS own_stops, c2.n AS other_stops,
  c1.nopin + c2.nopin AS nopin
FROM agg
JOIN customers c ON c.id = agg.customer_id
JOIN drivers d1 ON d1.id = agg.driver_id
JOIN drivers d2 ON d2.id = agg.other_driver
JOIN cnt c1 ON c1.dow = agg.dow AND c1.driver_id = agg.driver_id
JOIN cnt c2 ON c2.dow = agg.dow AND c2.driver_id = agg.other_driver
WHERE agg.own_nb = 0 AND agg.other_nb >= 2 AND agg.other_drivers = 1 AND c1.n >= 4
  AND c2.n < COALESCE((SELECT MAX(rs.max_stops) FROM route_load_settings rs), 15)",
            'hit' => static function (array $r, array $ctx): ?array {
                [$dayEn, $dayEs] = bakery_watcher_cross_weekday((int)$r['dow']);
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'] . ':dow:' . (int)$r['dow'],
                    'params' => [
                        'store' => (string)$r['store_name'],
                        'day_en' => $dayEn,
                        'day_es' => $dayEs,
                        'driver' => (string)$r['driver_name'],
                        'other_driver' => (string)$r['other_name'],
                        'near_count' => bakery_watcher_num($r['other_nb']),
                        'own_stops' => bakery_watcher_num($r['own_stops']),
                        'other_stops' => bakery_watcher_num($r['other_stops']),
                        'nopin_count' => bakery_watcher_num($r['nopin']),
                    ],
                    'link' => 'standing_routes.php?driver_id=' . (int)$r['driver_id'],
                    'score' => (float)$r['other_nb'] * 10 - (float)$r['nopin'],
                ];
            },
        ],

        'cross_holiday_after' => [
            'kind' => 'tip',
            'cadence' => 'daily',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'route_carry_forwards'],
            'limit' => 3,
            // For each holiday in the last 10 days (the app's own list in
            // production_cadence.php), against the same weekday in up to 4
            // earlier weeks that were not holidays. Bread left on a day is only
            // judged at the store's next closed stop (within 7 days), when the
            // driver takes back what did not sell: returns taken ON the holiday
            // belong to the delivery before it. Needs 5+ such stores after the
            // holiday and 10+ after the normal days, or the share means nothing.
            'hit' => $holidayHit,
            'run' => static function (PDO $db, array $ctx) use ($holidayHit): array {
                require_once __DIR__ . '/production_cadence.php';
                $today = new DateTimeImmutable($ctx['params']['today']);
                $carry = "NOT EXISTS (SELECT 1 FROM route_carry_forwards f WHERE f.target_date = o.order_date
                    AND f.customer_id = o.customer_id AND f.target_daily_order_id = o.id
                    AND f.status = 'active' AND f.outcome IN ('carried', 'restored'))";
                $closed = "(o.delivery_confirmed_at IS NOT NULL OR o.status IN ('delivered', 'invoiced'))";
                $hits = [];
                for ($back = 1; $back <= 10; $back++) {
                    $day = $today->modify('-' . $back . ' days')->format('Y-m-d');
                    $holiday = bakery_production_holiday_for_date($day);
                    if ($holiday === null) {
                        continue;
                    }
                    $bases = [];
                    for ($k = 1; $k <= 6 && count($bases) < 4; $k++) {
                        $base = (new DateTimeImmutable($day))->modify('-' . (7 * $k) . ' days')->format('Y-m-d');
                        if (bakery_production_holiday_for_date($base) === null) {
                            $bases[] = $base;
                        }
                    }
                    if ($bases === []) {
                        continue;
                    }
                    $dates = array_merge([$day], $bases);
                    $marks = implode(', ', array_fill(0, count($dates), '?'));
                    // The day itself: stops on the book, and bread left on closed stops.
                    $book = $db->prepare(
                        "WITH o AS (
                           SELECT o.id, o.order_date, o.delivered_pieces, {$closed} AS closed
                           FROM daily_orders o
                           JOIN customers c ON c.id = o.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                           WHERE o.order_date IN ($marks) AND {$carry}),
                         it AS (
                           SELECT i.daily_order_id, SUM(i.quantity) AS q
                           FROM daily_order_items i JOIN o ON o.id = i.daily_order_id
                           WHERE i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
                           GROUP BY i.daily_order_id)
                         SELECT o.order_date = ? AS is_holiday, COUNT(DISTINCT o.order_date) AS days, COUNT(*) AS stops,
                           SUM(o.closed) AS closed_stops,
                           SUM(CASE WHEN o.closed THEN it.q ELSE 0 END) AS closed_ordered,
                           SUM(CASE WHEN o.closed THEN COALESCE(o.delivered_pieces, 0) ELSE 0 END) AS closed_left
                         FROM o JOIN it ON it.daily_order_id = o.id
                         GROUP BY is_holiday"
                    );
                    $book->execute(array_merge($dates, [$day]));
                    $h = null;
                    $b = null;
                    foreach ($book->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        if ((int)$row['is_holiday'] === 1) {
                            $h = $row;
                        } else {
                            $b = $row;
                        }
                    }
                    if ($h === null || $b === null) {
                        continue;
                    }
                    // What came back at each store's next closed stop.
                    $from = end($bases);
                    $to = (new DateTimeImmutable($day))->modify('+7 days')->format('Y-m-d');
                    $next = $db->prepare(
                        "WITH s AS (
                           SELECT o.order_date, COALESCE(o.delivered_pieces, 0) AS dp,
                             LEAD(o.order_date) OVER (PARTITION BY o.customer_id ORDER BY o.order_date, o.id) AS next_d,
                             LEAD(COALESCE(o.credits_taken_back, 0)) OVER (PARTITION BY o.customer_id ORDER BY o.order_date, o.id) AS next_back
                           FROM daily_orders o
                           JOIN customers c ON c.id = o.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                           WHERE o.order_date >= ? AND o.order_date <= ? AND {$closed} AND {$carry})
                         SELECT s.order_date = ? AS is_holiday, COUNT(*) AS pairs, SUM(s.dp) AS left_pcs, SUM(s.next_back) AS back_pcs
                         FROM s
                         WHERE s.order_date IN ($marks) AND s.dp > 0 AND s.next_d IS NOT NULL
                           AND DATEDIFF(s.next_d, s.order_date) BETWEEN 1 AND 7
                         GROUP BY is_holiday"
                    );
                    $next->execute(array_merge([$from, $to, $day], $dates));
                    $hn = null;
                    $bn = null;
                    foreach ($next->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        if ((int)$row['is_holiday'] === 1) {
                            $hn = $row;
                        } else {
                            $bn = $row;
                        }
                    }
                    if ($hn === null || $bn === null || (int)$hn['pairs'] < 5 || (int)$bn['pairs'] < 10
                        || (float)$hn['left_pcs'] <= 0 || (float)$bn['left_pcs'] <= 0) {
                        continue;
                    }
                    $hit = $holidayHit([
                        'holiday' => $day,
                        'name_en' => $holiday['name_en'],
                        'name_es' => $holiday['name_es'],
                        'h_stops' => (int)$h['stops'],
                        'b_stops' => round((int)$b['stops'] / max(1, (int)$b['days'])),
                        'h_closed' => (int)$h['closed_stops'],
                        'h_closed_ordered' => (float)$h['closed_ordered'],
                        'b_closed_ordered' => (float)$b['closed_ordered'],
                        'h_closed_left' => (float)$h['closed_left'],
                        'b_closed_left' => (float)$b['closed_left'],
                        'h_pairs' => (int)$hn['pairs'],
                        'h_left' => (float)$hn['left_pcs'],
                        'b_left' => (float)$bn['left_pcs'],
                        'h_back_pcs' => (float)$hn['back_pcs'],
                        'b_back_pcs' => (float)$bn['back_pcs'],
                        'base_count' => (int)$b['days'],
                    ], $ctx);
                    if ($hit !== null) {
                        $hits[] = $hit;
                    }
                }
                return $hits;
            },
        ],

        'cross_book_to_door_funnel' => [
            'kind' => 'activity',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'daily_order_assignments', 'drivers', 'customers',
                'route_carry_forwards', 'dated_route_removals'],
            'limit' => 1,
            // The last 14 days, today left out: booked, on a live driver, closed in
            // the app, left at the door, taken back. A picture, not an alarm.
            // "Pendiente de ayer" copies are not booked twice. Orders with no
            // driver are split out when the store was taken off the route for
            // that day but its order still holds pieces.
            'sql' => "WITH w AS (SELECT CAST(:d14ago AS DATE) AS lo, CAST(:today AS DATE) AS hi),
it AS (
  SELECT i.daily_order_id, SUM(i.quantity) AS q
  FROM daily_orders o
  JOIN w ON o.order_date >= w.lo AND o.order_date < w.hi
  JOIN daily_order_items i ON i.daily_order_id = o.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
  GROUP BY i.daily_order_id),
ord AS (
  SELECT o.id, o.order_date, it.q, o.delivered_pieces, o.credits_taken_back,
    (o.delivery_confirmed_at IS NOT NULL OR o.status IN ('delivered', 'invoiced')) AS closed,
    EXISTS (SELECT 1 FROM daily_order_assignments a JOIN drivers d ON d.id = a.driver_id AND d.archived = 0
            WHERE a.daily_order_id = o.id AND a.delivery_status <> 'cancelled') AS routed,
    EXISTS (SELECT 1 FROM dated_route_removals rm WHERE rm.customer_id = o.customer_id
            AND rm.delivery_date = o.order_date) AS removed
  FROM daily_orders o
  JOIN it ON it.daily_order_id = o.id
  JOIN customers c ON c.id = o.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
  WHERE NOT EXISTS (SELECT 1 FROM route_carry_forwards f WHERE f.target_date = o.order_date
      AND f.customer_id = o.customer_id AND f.target_daily_order_id = o.id
      AND f.status = 'active' AND f.outcome IN ('carried', 'restored'))),
dy AS (
  SELECT order_date, COUNT(*) AS stops, SUM(q) AS book, SUM(CASE WHEN routed THEN q ELSE 0 END) AS routed_q,
    SUM(routed = 0) AS unrouted, SUM(routed = 0 AND removed = 1) AS removed, SUM(closed) AS closed_stops,
    SUM(CASE WHEN closed THEN q ELSE 0 END) AS closed_ordered,
    SUM(CASE WHEN closed THEN COALESCE(delivered_pieces, 0) ELSE 0 END) AS left_pcs,
    SUM(CASE WHEN closed THEN COALESCE(credits_taken_back, 0) ELSE 0 END) AS back_pcs
  FROM ord GROUP BY order_date)
SELECT MIN(w.lo) AS from_d, COUNT(*) AS days, SUM(dy.stops) AS stops, SUM(dy.book) AS book_pcs,
  SUM(dy.routed_q) AS routed_pcs, SUM(dy.unrouted) AS unrouted_stops, SUM(dy.removed) AS removed_stops,
  SUM(dy.closed_stops) AS closed_stops, SUM(dy.closed_ordered) AS closed_ordered, SUM(dy.left_pcs) AS left_pcs,
  SUM(dy.back_pcs) AS back_pcs, SUM(dy.routed_q < 0.85 * dy.book) AS low_days
FROM dy CROSS JOIN w
HAVING COUNT(*) > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                $book = (float)$r['book_pcs'];
                if ($book <= 0) {
                    return null;
                }
                $closedOrdered = (float)$r['closed_ordered'];
                $left = (float)$r['left_pcs'];
                return [
                    'subject' => 'week:' . $ctx['params']['today'],
                    'params' => [
                        'from_day' => (string)$r['from_d'],
                        'book_pcs' => bakery_watcher_num($book),
                        'order_count' => bakery_watcher_num($r['stops']),
                        'routed_share' => bakery_watcher_pct((float)$r['routed_pcs'] / $book),
                        'unrouted_count' => bakery_watcher_num($r['unrouted_stops']),
                        'removed_count' => bakery_watcher_num($r['removed_stops']),
                        'closed_count' => bakery_watcher_num($r['closed_stops']),
                        'left_share' => bakery_watcher_pct($closedOrdered > 0 ? $left / $closedOrdered : 0),
                        'back_share' => bakery_watcher_pct($left > 0 ? (float)$r['back_pcs'] / $left : 0),
                        'low_days' => bakery_watcher_num($r['low_days']),
                        'day_count' => bakery_watcher_num($r['days']),
                    ],
                    'link' => 'route_health.php?from=' . $r['from_d'] . '&to=' . $ctx['params']['yesterday'],
                    'score' => $book,
                ];
            },
        ],

        'cross_payment_trail_cold' => [
            'kind' => 'risk',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'billing_export_invoices', 'products',
                'dough_types', 'product_lines'],
            'limit' => 1,
            // Active stores that paid cash at the door on most closed stops (3+),
            // then had 3+ closed stops since their last cash (over 2 weeks ago)
            // with no cash, no invoice sent, no Square invoice and no export. This
            // is the payment on the stop itself, not the COD turn-in step the
            // owner stopped recording. One note for the whole list. Booked value
            // uses each stop's own snapshot, never catalog prices.
            // Why it happens: since 2026-10-14 invoice terms win over the Pan
            // Dulce cash rule (bakery_payment_terms_pan_dulce_collection_sql), so
            // the driver app stopped asking these stores for cash. Money rule
            // money_invoice_accounts_unbilled asks how invoice stores are billed
            // in general; this note names the stores that used to pay cash.
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t),
w AS (SELECT DATE_SUB(p.t, INTERVAL 180 DAY) AS lo, DATE_SUB(p.t, INTERVAL 14 DAY) AS quiet, p.t AS hi FROM p),
ord AS (
  SELECT o.id, o.customer_id, o.order_date, (o.amount_collected > 0) AS cash,
    (o.invoice_sent_at IS NOT NULL OR COALESCE(o.square_invoice_id, '') <> '' OR o.status = 'invoiced') AS billed,
    COALESCE(o.delivery_order_total, o.total_amount, 0) AS amt,
    EXISTS (SELECT 1 FROM daily_order_items i
            JOIN products pr ON pr.id = i.product_id
            JOIN dough_types dt ON dt.id = pr.dough_type_id
            JOIN product_lines pl ON pl.id = dt.product_line_id AND pl.name = 'Pan Dulce'
            WHERE i.daily_order_id = o.id AND i.quantity > 0) AS pan
  FROM daily_orders o
  JOIN w ON o.order_date >= w.lo AND o.order_date < w.hi
  JOIN customers c ON c.id = o.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
    AND c.is_active = 1 AND c.archived_at IS NULL
  WHERE o.delivery_confirmed_at IS NOT NULL OR o.status IN ('delivered', 'invoiced')),
lc AS (
  SELECT customer_id, MAX(CASE WHEN cash THEN order_date END) AS last_cash, SUM(cash) AS cash_stops
  FROM ord GROUP BY customer_id),
s AS (
  SELECT ord.customer_id, lc.last_cash, lc.cash_stops,
    SUM(ord.order_date <= lc.last_cash) AS stops_before,
    SUM(ord.order_date > lc.last_cash) AS stops_after,
    SUM(ord.order_date > lc.last_cash AND (ord.billed OR e.daily_order_id IS NOT NULL)) AS trail_after,
    SUM(CASE WHEN ord.order_date > lc.last_cash THEN ord.amt ELSE 0 END) AS value_after,
    SUM(ord.order_date > lc.last_cash AND ord.pan = 1) AS pan_after
  FROM ord
  JOIN lc ON lc.customer_id = ord.customer_id
  LEFT JOIN billing_export_invoices e ON e.daily_order_id = ord.id
  WHERE lc.last_cash IS NOT NULL
  GROUP BY ord.customer_id, lc.last_cash, lc.cash_stops)
SELECT COUNT(*) AS stores, SUM(s.stops_after) AS stops_after, SUM(s.value_after) AS value_after,
  SUM(s.pan_after) AS pan_after,
  MAX(s.last_cash) AS last_quiet, SUM(c.payment_terms = 'invoice') AS on_invoice,
  SUBSTRING_INDEX(GROUP_CONCAT(c.name ORDER BY s.value_after DESC SEPARATOR ', '), ', ', 3) AS top_names
FROM s
CROSS JOIN w
JOIN customers c ON c.id = s.customer_id
WHERE s.last_cash < w.quiet AND s.cash_stops >= 3 AND s.cash_stops >= 0.5 * s.stops_before
  AND s.stops_after >= 3 AND s.trail_after = 0
HAVING COUNT(*) > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                $value = (float)$r['value_after'];
                return [
                    'subject' => 'stores:payment_trail',
                    'params' => [
                        'store_count' => bakery_watcher_num($r['stores']),
                        'stop_count' => bakery_watcher_num($r['stops_after']),
                        'pan_count' => bakery_watcher_num($r['pan_after']),
                        'booked_value' => bakery_watcher_money(round($value)),
                        'quiet_day' => (string)$r['last_quiet'],
                        'invoice_count' => bakery_watcher_num($r['on_invoice']),
                        'top_stores' => (string)$r['top_names'],
                    ],
                    'severity' => $value >= 20000 ? 3 : 2,
                    'link' => 'customers.php',
                    'score' => $value,
                ];
            },
        ],

        'cross_owner_night_work' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['request_log', 'users', 'field_audit'],
            'limit' => 3,
            // Last 14 days of office saves by administrators and managers (bots
            // and sign-ins left out). Late = 9 PM to 4 AM bakery time. A late
            // night is one with 3+ late saves, so one long evening or a stray
            // click does not make a pattern. Asks when someone worked late on 3+
            // nights and a quarter or more of their saves were late.
            'sql' => "WITH r AS (
  SELECT r.user_id, DATE(r.occurred_at - INTERVAL 4 HOUR) AS night,
    (r.method = 'POST' AND r.kind IN ('save', 'api')) AS is_save,
    (HOUR(r.occurred_at) >= 21 OR HOUR(r.occurred_at) < 4) AS late
  FROM request_log r
  JOIN users u ON u.id = r.user_id AND COALESCE(u.is_bot, 0) = 0
  WHERE r.occurred_at >= NOW() - INTERVAL 14 DAY AND r.actor = 'human'
    AND r.role IN ('administrator', 'manager')
    AND r.page NOT IN ('login', 'logout', 'index', 'login_audit_api', 'client_error_api', 'driver_session_ping', 'ping')),
n AS (SELECT user_id, night, SUM(late AND is_save) AS late_saves, SUM(is_save) AS saves FROM r GROUP BY user_id, night),
g AS (
  SELECT user_id, SUM(late_saves >= 3) AS late_nights, SUM(late_saves) AS late_saves, SUM(saves) AS saves
  FROM n GROUP BY user_id),
so AS (
  SELECT fa.actor_user_id, COUNT(*) AS n
  FROM field_audit fa
  JOIN users su ON su.id = fa.actor_user_id AND COALESCE(su.is_bot, 0) = 0
  WHERE fa.entity_type = 'standing_order' AND fa.created_at >= NOW() - INTERVAL 60 DAY
  GROUP BY fa.actor_user_id)
SELECT g.user_id, u.display_name, g.late_nights, g.late_saves, g.saves,
  COALESCE((SELECT SUM(so.n) FROM so WHERE so.actor_user_id <> g.user_id), 0) AS others_standing
FROM g JOIN users u ON u.id = g.user_id
WHERE g.late_nights >= 3 AND g.late_saves >= 20 AND g.late_saves >= 0.25 * g.saves",
            'hit' => static function (array $r, array $ctx): ?array {
                $name = trim((string)$r['display_name']);
                $first = $name === '' ? '' : (string)preg_split('/\s+/', $name)[0];
                if ($first === '' || (int)$r['saves'] <= 0) {
                    return null;
                }
                return [
                    'subject' => 'user:' . (int)$r['user_id'],
                    'params' => [
                        'person' => $first,
                        'late_share' => bakery_watcher_pct((float)$r['late_saves'] / (float)$r['saves']),
                        'late_saves' => bakery_watcher_num($r['late_saves']),
                        'all_saves' => bakery_watcher_num($r['saves']),
                        'night_count' => bakery_watcher_num($r['late_nights']),
                        'others_standing' => bakery_watcher_num($r['others_standing']),
                    ],
                    'score' => (float)$r['late_saves'],
                ];
            },
        ],
    ];
}
