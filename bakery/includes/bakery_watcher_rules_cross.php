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
 * Shared definitions come from bakery_watcher_facts.php: real store, goods
 * line, delivered (any of three signals), carry copy, removed for the day,
 * skipped stop, store absent, open stop, and the two route questions
 * (a working driver now, or a driver who was on the books that day). Look-backs
 * that judge past days use the historical form, so archiving a driver today
 * does not erase the weeks they drove.
 *
 * "Pendiente de ayer" copies of a missed stop (route_carry_forwards, outcome
 * carried/restored) are not stops or orders of their own: every rule that
 * counts stops or booked pieces leaves them out. In late November they put
 * whole routes on every day of the week.
 *
 * delivered_pieces on the order header counts barras and bolillos only before
 * 2026-12-21; after that they are billed on their own lines. A share of
 * "bread left" compares it with ordered pieces counted the same way.
 *
 * A rule whose source table has no rows for the period throws
 * "no source data: ..." from its hit mapper, so the engine keeps the notes
 * already open instead of clearing them. Its SQL returns one row with
 * src_rows = 0 in that case (the result is LEFT JOINed onto the check).
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/bakery_watcher_facts.php';

/** First and last day of the autumn recording gap (8-33 orders a day instead of about 50). */
const BAKERY_WATCHER_CROSS_GAP_FROM = '2026-10-29';
const BAKERY_WATCHER_CROSS_GAP_TO = '2026-11-16';
/** From this delivery day on, delivered_pieces leaves out barras and bolillos. */
const BAKERY_WATCHER_CROSS_PIECES_SPLIT = '2026-12-21';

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

/**
 * Stop the rule when its source had no rows for the period: the engine then
 * keeps the open notes (an empty source is not "the problem went away").
 */
function bakery_watcher_cross_need_source(array $r, string $what): void
{
    if ((int)($r['src_rows'] ?? 0) === 0) {
        throw new RuntimeException('no source data: ' . $what);
    }
}

/**
 * A goods line's ordered pieces counted the way delivered_pieces counts them
 * on that day: barras and bolillos (products.counted_separately) only before
 * 2026-12-21. Needs daily_order_items $i, products $p (LEFT JOIN) and the
 * order $o. Credit lines and zero quantities give 0.
 */
function bakery_watcher_cross_left_comparable_qty(string $i = 'i', string $p = 'pr', string $o = 'o'): string
{
    $i = bakery_watcher_facts_alias($i);
    $p = bakery_watcher_facts_alias($p);
    $o = bakery_watcher_facts_alias($o);
    return "CASE WHEN COALESCE({$i}.is_store_credit, 0) = 0 AND {$i}.quantity > 0
              AND ({$o}.order_date < '" . BAKERY_WATCHER_CROSS_PIECES_SPLIT . "' OR COALESCE({$p}.counted_separately, 0) = 0)
            THEN {$i}.quantity ELSE 0 END";
}

/**
 * bakery_watcher_sql_not_carry() with the carry row's own date and store
 * added, so the check can use idx_route_carry_target. The meaning is the
 * same: a carry copy's target order is always that store's order on the
 * target date (0 of 532 rows differ on the laptop copy). Without them every
 * order scans the whole carry table, which made two rules here 10 to 25
 * times slower (about 2 s on the laptop).
 */
function bakery_watcher_cross_not_carry(string $orderAlias = 'o'): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    return "NOT EXISTS (SELECT 1 FROM route_carry_forwards wf_cf
                        WHERE wf_cf.target_date = {$o}.order_date AND wf_cf.customer_id = {$o}.customer_id
                          AND wf_cf.target_daily_order_id = {$o}.id AND wf_cf.status = 'active'
                          AND wf_cf.outcome IN ('carried', 'restored'))";
}

/**
 * The date is one of the app's holidays (production_cadence.php:
 * bakery_production_holiday_for_date): Jan 1, Jul 4, Thanksgiving (4th
 * Thursday of November), Dec 24, Dec 25 and Dec 31. The bakery stays open on
 * them, but their orders are not a normal day's.
 */
function bakery_watcher_cross_holiday_sql(string $dateExpr): string
{
    return "(DATE_FORMAT({$dateExpr}, '%m-%d') IN ('01-01', '07-04', '12-24', '12-25', '12-31')
             OR (MONTH({$dateExpr}) = 11 AND WEEKDAY({$dateExpr}) = 3 AND DAY({$dateExpr}) BETWEEN 22 AND 28))";
}

function bakery_watcher_rules_cross(): array
{
    $realC = bakery_watcher_sql_real_customer('c');
    $notCarryO = bakery_watcher_cross_not_carry('o');
    $hasQtyO = bakery_watcher_sql_has_positive_qty('o');
    $holidayO = bakery_watcher_cross_holiday_sql('o.order_date');
    $holidayA = bakery_watcher_cross_holiday_sql('a.delivery_date');
    $gapFrom = BAKERY_WATCHER_CROSS_GAP_FROM;
    $gapTo = BAKERY_WATCHER_CROSS_GAP_TO;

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
            'entities' => ['day' => [(string)$r['holiday']]],
        ];
    };

    return [
        'cross_habit_gone_dark' => [
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Keeps its notes when no orders were recorded in the last week (a stale copy is not a habit stopping).',
            'evidence' => 'missing',
            'window' => 'this_week',
            'requires' => ['daily_orders', 'customers', 'inventory_movements', 'pack_progress', 'time_clock_punches'],
            'limit' => 4,
            // A bakery-wide habit: recorded on 8+ days in the 8 weeks before it
            // stopped. It is asked about once, while it has been quiet for 2 to 6
            // weeks, and then the note clears itself. A driver who stops closing
            // stops or taking photos is delivery_silent_route and
            // delivery_driver_proof_scorecard, so drivers are not repeated here.
            // A habit going quiet says a record is missing, not that bread,
            // cash or hours were lost. With no orders at all in the last 7 days
            // the data is stale, so every habit would look quiet: no source.
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t),
w AS (SELECT p.t, DATE_SUB(p.t, INTERVAL 120 DAY) AS lo FROM p),
sig AS (
  SELECT 'door_cash' AS s, o.order_date AS d
  FROM daily_orders o JOIN w ON o.order_date >= w.lo AND o.order_date < w.t
  JOIN customers c ON c.id = o.customer_id AND {$realC}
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
ls AS (SELECT s, MAX(d) AS last_seen FROM sig GROUP BY s),
res AS (
  SELECT ls.s, ls.last_seen, DATEDIFF(w.t, ls.last_seen) AS dark,
    SUM(sig.d > DATE_SUB(ls.last_seen, INTERVAL 56 DAY)) AS days_before
  FROM ls JOIN sig ON sig.s = ls.s CROSS JOIN w
  GROUP BY ls.s, ls.last_seen, w.t
  HAVING dark BETWEEN 14 AND 42 AND days_before >= 8),
src AS (SELECT EXISTS (SELECT 1 FROM daily_orders xo WHERE xo.order_date >= :d7ago AND xo.order_date < :today) AS src_rows)
SELECT res.*, src.src_rows FROM src LEFT JOIN res ON 1 = 1
ORDER BY res.s",
            'hit' => static function (array $r, array $ctx): ?array {
                bakery_watcher_cross_need_source($r, 'no orders in the last 7 days');
                $labels = [
                    'door_cash' => ['cash recorded at the door', 'efectivo registrado en la entrega', 'billing_center.php?panel=cod'],
                    'bake_recorded' => ['bake counts recorded', 'conteos de horneado registrados', 'production.php'],
                    'pack_ticked' => ['pack list check-offs', 'marcas en la lista de empaque', 'pack_list.php'],
                    'time_clock' => ['time clock punches', 'registros en el reloj checador', 'time_clock.php'],
                ];
                $s = (string)($r['s'] ?? '');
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
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Judges only days when the driver recorded the route day before and after (stretches with no app use no longer read as overload), leaves out credit-only orders, matches the Stop closeout list for open stops, and asks instead of suggesting stores are not visited.',
            'evidence' => 'missing',
            'window' => 'this_week',
            'group' => 'unclosed_stops',
            'requires' => array_values(array_unique(array_merge(
                ['daily_order_assignments', 'daily_orders', 'daily_order_items', 'customers', 'drivers', 'route_load_settings'],
                bakery_watcher_facts_requires('real_customer', 'driver_working', 'has_positive_qty', 'not_carry',
                    'delivered', 'open_stop', 'goods_qty')
            ))),
            'limit' => 4,
            // Last 6 weeks, per driver who is working now (each note is about a
            // live driver): days over the stop limit against the driver's other
            // days. Closing in the app comes in runs of whole days (a driver
            // records everything for days, then nothing for days, light days
            // included), so a day only counts when the driver closed at least
            // one stop on both their route day before and their route day after
            // it (each within 3 days). Then the app was in use around that day,
            // and a long day with few closes stands out against light days
            // judged the same way. Holidays are not judged. Needs 3+ such long
            // days and 4+ such light days. A stop is
            // an order on the driver's list for its own date that holds goods or
            // an open special order; carry copies and skipped stops are not
            // stops. "Closed" is any delivered signal; "open" is the Stop
            // closeout list's test. An open stop is a missing record, not proof
            // the bread was not delivered.
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t),
w AS (SELECT DATE_SUB(p.t, INTERVAL 42 DAY) AS lo, p.t AS hi,
        COALESCE((SELECT MAX(s.max_stops) FROM route_load_settings s), 15) AS lim FROM p),
st AS (
  SELECT a.delivery_date AS d, a.driver_id, o.id AS order_id, o.customer_id,
    COALESCE(" . bakery_watcher_sql_delivered('o', 'a') . ", 0) AS closed,
    COALESCE(" . bakery_watcher_sql_open_stop('a', 'o') . ", 0) AS still_open
  FROM daily_order_assignments a
  JOIN w ON a.delivery_date >= w.lo AND a.delivery_date < w.hi
  JOIN daily_orders o ON o.id = a.daily_order_id AND o.order_date = a.delivery_date
  JOIN customers c ON c.id = o.customer_id AND {$realC}
  JOIN drivers dr ON dr.id = a.driver_id AND " . bakery_watcher_sql_driver_working('dr') . "
  WHERE a.delivery_status <> 'cancelled' AND {$notCarryO} AND {$hasQtyO} AND NOT {$holidayA}),
gq AS (
  SELECT i.daily_order_id, SUM(" . bakery_watcher_sql_goods_qty('i') . ") AS pcs
  FROM daily_order_items i
  JOIN (SELECT DISTINCT order_id FROM st WHERE still_open = 1) so ON so.order_id = i.daily_order_id
  GROUP BY i.daily_order_id),
dd AS (
  SELECT st.d, st.driver_id, COUNT(DISTINCT st.customer_id) AS stops,
    COUNT(DISTINCT CASE WHEN st.closed = 1 THEN st.customer_id END) AS closed,
    COUNT(DISTINCT CASE WHEN st.still_open = 1 THEN st.customer_id END) AS open_stops,
    SUM(CASE WHEN st.still_open = 1 THEN COALESCE(gq.pcs, 0) ELSE 0 END) AS open_pcs
  FROM st LEFT JOIN gq ON gq.daily_order_id = st.order_id
  GROUP BY st.d, st.driver_id),
nb AS (
  SELECT dd.*,
    LAG(dd.d) OVER (PARTITION BY dd.driver_id ORDER BY dd.d) AS prev_d,
    LAG(dd.closed) OVER (PARTITION BY dd.driver_id ORDER BY dd.d) AS prev_closed,
    LEAD(dd.d) OVER (PARTITION BY dd.driver_id ORDER BY dd.d) AS next_d,
    LEAD(dd.closed) OVER (PARTITION BY dd.driver_id ORDER BY dd.d) AS next_closed
  FROM dd),
dh AS (
  SELECT nb.driver_id, nb.stops > w.lim AS heavy, nb.stops, nb.closed, nb.open_stops, nb.open_pcs, w.lim
  FROM nb CROSS JOIN w
  WHERE nb.prev_closed > 0 AND nb.next_closed > 0
    AND DATEDIFF(nb.d, nb.prev_d) <= 3 AND DATEDIFF(nb.next_d, nb.d) <= 3),
g AS (
  SELECT dh.driver_id, dh.heavy, COUNT(*) AS days, SUM(dh.stops) AS stops, SUM(dh.closed) AS closed,
    SUM(dh.open_stops) AS open_stops, SUM(dh.open_pcs) AS open_pcs, MAX(dh.lim) AS lim
  FROM dh
  GROUP BY dh.driver_id, dh.heavy),
res AS (
  SELECT h.driver_id, dr.name AS driver_name, h.lim, h.days AS heavy_days, h.stops / h.days AS heavy_avg,
    h.closed / h.stops AS heavy_rate, l.days AS normal_days, l.stops / l.days AS normal_avg,
    l.closed / l.stops AS normal_rate, h.open_stops AS heavy_open, h.open_pcs AS heavy_open_pcs
  FROM g h
  JOIN g l ON l.driver_id = h.driver_id AND l.heavy = 0
  JOIN drivers dr ON dr.id = h.driver_id
  WHERE h.heavy = 1 AND h.days >= 3 AND l.days >= 4 AND l.closed / l.stops >= 0.30
    AND h.closed / h.stops < 0.5 * (l.closed / l.stops)),
src AS (SELECT EXISTS (SELECT 1 FROM daily_order_assignments xa
                       WHERE xa.delivery_date >= :d14ago AND xa.delivery_date < :today) AS src_rows)
SELECT res.*, src.src_rows FROM src LEFT JOIN res ON 1 = 1
ORDER BY res.heavy_open DESC, res.driver_id",
            'hit' => static function (array $r, array $ctx): ?array {
                bakery_watcher_cross_need_source($r, 'no route stops in the last 14 days');
                if ($r['driver_id'] === null) {
                    return null;
                }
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
                    'pieces' => (int)round((float)$r['heavy_open_pcs']),
                ];
            },
        ],

        'cross_area_wide_drop' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Leaves out the 10-29 to 11-16 recording gap and holidays, and compares each weekday with the same weekday (scaled to 3 of each), so missing days do not look like a drop.',
            'evidence' => 'question',
            'window' => 'this_week',
            'requires' => array_values(array_unique(array_merge(
                ['daily_orders', 'daily_order_items', 'customers', 'zones', 'standing_routes', 'drivers'],
                bakery_watcher_facts_requires('real_customer', 'not_carry', 'driver_working')
            ))),
            'limit' => 3,
            // Last 3 weeks against the 3 before, per zone. Fires when most of the
            // zone's bigger stores (200+ pieces in the earlier 3 weeks) cut by a
            // quarter, and the zone fell at least 15 points more than the rest of
            // the bakery (so a bakery-wide dip, a holiday or a data gap does not
            // fire). Pieces are paid goods (no credits, no free lines). Days of
            // the autumn recording gap and the app's holidays (production
            // cadence: New Year, July 4, Thanksgiving, Christmas Eve and Day,
            // New Year's Eve) are left out of both halves. Each weekday is then
            // scaled on its own to 3 of that weekday per half (pieces x 3 / that
            // weekday's bakery delivery days), and a weekday with fewer than 2
            // delivery days in either half is left out of both, so a missing
            // Friday is never filled in with Tuesdays. With fewer than 5
            // weekdays to compare, or fewer than 14 delivery days in a half,
            // the comparison means nothing: no source, so the open notes stay.
            // "Pendiente de ayer" copies are left out: in late November they put
            // a store's bread on every day of the week and made one area look
            // like it fell 38% when nothing changed.
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t),
w AS (SELECT DATE_SUB(p.t, INTERVAL 42 DAY) AS lo, DATE_SUB(p.t, INTERVAL 21 DAY) AS mid, p.t AS hi FROM p),
ok AS (
  SELECT o.id, o.customer_id, o.order_date, WEEKDAY(o.order_date) AS dow, c.zone_id, o.order_date >= w.mid AS recent
  FROM daily_orders o
  JOIN w ON o.order_date >= w.lo AND o.order_date < w.hi
  JOIN customers c ON c.id = o.customer_id AND {$realC}
    AND c.is_active = 1 AND c.archived_at IS NULL AND c.zone_id IS NOT NULL
  WHERE o.order_date NOT BETWEEN '{$gapFrom}' AND '{$gapTo}' AND NOT {$holidayO} AND {$notCarryO}),
hd AS (SELECT recent, dow, COUNT(DISTINCT order_date) AS n FROM ok GROUP BY recent, dow),
dw AS (
  SELECT dow, MAX(CASE WHEN recent = 0 THEN n END) AS nb, MAX(CASE WHEN recent = 1 THEN n END) AS nr
  FROM hd GROUP BY dow
  HAVING MAX(CASE WHEN recent = 0 THEN n END) >= 2 AND MAX(CASE WHEN recent = 1 THEN n END) >= 2),
days AS (
  SELECT hs.db, hs.dr, wc.wd
  FROM (SELECT COALESCE(SUM(CASE WHEN recent = 0 THEN n END), 0) AS db,
          COALESCE(SUM(CASE WHEN recent = 1 THEN n END), 0) AS dr FROM hd) hs
  CROSS JOIN (SELECT COUNT(*) AS wd FROM dw) wc),
it AS (
  SELECT ok.zone_id, ok.customer_id, ok.recent, ok.dow, SUM(i.quantity) AS q
  FROM ok
  JOIN daily_order_items i ON i.daily_order_id = ok.id AND i.quantity > 0
    AND COALESCE(i.is_no_charge, 0) = 0 AND COALESCE(i.is_store_credit, 0) = 0
  GROUP BY ok.zone_id, ok.customer_id, ok.recent, ok.dow),
cs AS (
  SELECT it.zone_id, it.customer_id,
    SUM(CASE WHEN it.recent = 0 THEN it.q * 3 / dw.nb ELSE 0 END) AS b,
    SUM(CASE WHEN it.recent = 1 THEN it.q * 3 / dw.nr ELSE 0 END) AS r
  FROM it JOIN dw ON dw.dow = it.dow
  GROUP BY it.zone_id, it.customer_id),
z AS (
  SELECT zone_id, SUM(b >= 200) AS big_stores, SUM(b >= 200 AND r < 0.75 * b) AS stores_down,
    SUM(b) AS before_pcs, SUM(r) AS recent_pcs
  FROM cs GROUP BY zone_id),
tot AS (SELECT SUM(before_pcs) AS b, SUM(recent_pcs) AS r FROM z),
rt AS (
  SELECT c.zone_id, sr.driver_id, COUNT(*) AS n
  FROM standing_routes sr
  JOIN customers c ON c.id = sr.customer_id AND c.is_active = 1 AND c.archived_at IS NULL AND {$realC}
  JOIN drivers d ON d.id = sr.driver_id AND " . bakery_watcher_sql_driver_working('d') . "
  GROUP BY c.zone_id, sr.driver_id),
top AS (
  SELECT zone_id, driver_id, n, SUM(n) OVER (PARTITION BY zone_id) AS zone_n,
    ROW_NUMBER() OVER (PARTITION BY zone_id ORDER BY n DESC, driver_id) AS rk
  FROM rt),
res AS (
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
    AND z.recent_pcs / z.before_pcs < (tot.r - z.recent_pcs) / NULLIF(tot.b - z.before_pcs, 0) - 0.15),
src AS (SELECT EXISTS (SELECT 1 FROM daily_orders xo WHERE xo.order_date >= :d7ago AND xo.order_date < :today) AS src_rows)
SELECT res.*, src.src_rows, days.db AS base_days, days.dr AS recent_days, days.wd AS weekdays
FROM src CROSS JOIN days LEFT JOIN res ON 1 = 1
ORDER BY res.zone_id",
            'hit' => static function (array $r, array $ctx): ?array {
                bakery_watcher_cross_need_source($r, 'no orders in the last 7 days');
                if ((int)$r['base_days'] < 14 || (int)$r['recent_days'] < 14 || (int)$r['weekdays'] < 5) {
                    // Too few delivery days in a half (the recording gap) to compare.
                    throw new RuntimeException('no source data: fewer than 14 delivery days or 5 weekdays to compare in a 3-week half');
                }
                if ($r['zone_id'] === null || $r['main_driver'] === null || (float)$r['before_pcs'] <= 0) {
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
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Counts drivers archived since on the days they drove, leaves out credit-only orders, fires only when the light day is under the stop limit, and no longer claims the same days are heavy every week.',
            'evidence' => 'opportunity',
            'window' => 'anytime',
            'requires' => array_values(array_unique(array_merge(
                ['daily_order_assignments', 'daily_orders', 'customers', 'drivers', 'route_load_settings'],
                bakery_watcher_facts_requires('real_customer', 'driver_working_on', 'not_carry', 'has_positive_qty')
            ))),
            'limit' => 2,
            // Last 4 weeks: stops per driver by weekday, bakery-wide. A driver
            // archived since still drove those days, so a driver counts if they
            // were on the books that day. A stop is an order for the
            // assignment's own date that holds goods or an open special order;
            // carry copies and skipped stops are not stops. Fires when the
            // busiest weekday runs 13+ stops a driver, 1.6x the lightest
            // Monday-Saturday, went over the stop limit at least twice, and the
            // light day averages under the limit. Sunday is never the "light"
            // day: it is small on purpose. A driver-day of 1-2 stops (a market
            // stand, one special drop) is not a route and does not count.
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t),
w AS (SELECT DATE_SUB(p.t, INTERVAL 28 DAY) AS lo, p.t AS hi,
        COALESCE((SELECT MAX(s.max_stops) FROM route_load_settings s), 15) AS lim FROM p),
d AS (
  SELECT a.delivery_date, a.driver_id, COUNT(DISTINCT o.customer_id) AS stops
  FROM daily_order_assignments a
  JOIN w ON a.delivery_date >= w.lo AND a.delivery_date < w.hi
  JOIN daily_orders o ON o.id = a.daily_order_id AND o.order_date = a.delivery_date
  JOIN customers c ON c.id = o.customer_id AND {$realC}
  JOIN drivers dr ON dr.id = a.driver_id AND " . bakery_watcher_sql_driver_working_on('dr', 'a.delivery_date') . "
  WHERE a.delivery_status <> 'cancelled' AND {$notCarryO} AND {$hasQtyO}
  GROUP BY a.delivery_date, a.driver_id
  HAVING COUNT(DISTINCT o.customer_id) >= 3),
wd AS (
  SELECT WEEKDAY(d.delivery_date) + 1 AS dow, COUNT(DISTINCT d.delivery_date) AS days,
    SUM(d.stops) / COUNT(*) AS per_driver, COUNT(*) / COUNT(DISTINCT d.delivery_date) AS drivers_per_day,
    SUM(d.stops > w.lim) AS over_days, MAX(w.lim) AS lim
  FROM d CROSS JOIN w
  GROUP BY WEEKDAY(d.delivery_date) + 1
  HAVING COUNT(DISTINCT d.delivery_date) >= 3),
r AS (SELECT wd.*, ROW_NUMBER() OVER (ORDER BY per_driver DESC, dow) AS rk_hi,
        ROW_NUMBER() OVER (ORDER BY CASE WHEN dow = 7 THEN 1 ELSE 0 END, per_driver ASC, dow) AS rk_lo FROM wd),
res AS (
  SELECT hi.dow AS busy_dow, hi.per_driver AS busy_per_driver, hi.drivers_per_day AS busy_drivers, hi.over_days,
    lo.dow AS light_dow, lo.per_driver AS light_per_driver, lo.drivers_per_day AS light_drivers, hi.lim
  FROM r hi
  JOIN r lo ON lo.rk_lo = 1 AND lo.dow <> 7
  WHERE hi.rk_hi = 1 AND hi.dow <> lo.dow AND hi.per_driver >= 13 AND hi.per_driver >= 1.6 * lo.per_driver
    AND hi.over_days >= 2 AND lo.per_driver < hi.lim),
src AS (SELECT EXISTS (SELECT 1 FROM daily_order_assignments xa
                       WHERE xa.delivery_date >= :d14ago AND xa.delivery_date < :today) AS src_rows)
SELECT res.*, src.src_rows FROM src LEFT JOIN res ON 1 = 1",
            'hit' => static function (array $r, array $ctx): ?array {
                bakery_watcher_cross_need_source($r, 'no route stops in the last 14 days');
                if ($r['busy_dow'] === null) {
                    return null;
                }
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
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Says "within 500 m" instead of "next door" and that the nearby stores are the ones getting bread that day.',
            'evidence' => 'opportunity',
            'window' => 'anytime',
            'requires' => ['standing_routes', 'standing_orders', 'customers', 'drivers', 'route_load_settings'],
            'limit' => 5,
            // Weekly plan only (standing routes with a standing order that day;
            // a legacy day 0 and 7 both mean Sunday when matching the two). The
            // route's own day number is kept as it is: computing a normalized day
            // in the CTE made the self-join 6 times slower. A store with no neighbour on its
            // own truck within 500 m, while 2+ stores within 500 m that get
            // bread that day are all on one other working driver who still has
            // room under the stop limit. The store's own driver must run a real
            // route that day (4+ stops): a 1-2 stop day is a market stand or a
            // special trip, not a detour. Locations are used, never shown; stops
            // without a map pin are counted so the text can say so.
            'sql' => "WITH st AS (
  SELECT sr.day_of_week AS dow, sr.driver_id, sr.customer_id, c.latitude AS lat, c.longitude AS lng,
    (c.latitude IS NULL OR c.latitude = 0 OR c.longitude IS NULL OR c.longitude = 0) AS nopin
  FROM standing_routes sr
  JOIN customers c ON c.id = sr.customer_id AND c.is_active = 1 AND c.archived_at IS NULL AND {$realC}
  JOIN drivers d ON d.id = sr.driver_id AND " . bakery_watcher_sql_driver_working('d') . "
  WHERE EXISTS (SELECT 1 FROM standing_orders so WHERE so.customer_id = sr.customer_id AND so.quantity > 0
      AND (so.day_of_week = sr.day_of_week OR (so.day_of_week IN (0, 7) AND sr.day_of_week IN (0, 7))))),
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
  FROM pr GROUP BY dow, customer_id, driver_id),
res AS (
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
    AND c2.n < COALESCE((SELECT MAX(rs.max_stops) FROM route_load_settings rs), 15)),
src AS (SELECT EXISTS (SELECT 1 FROM standing_routes xr) AS src_rows)
SELECT res.*, src.src_rows FROM src LEFT JOIN res ON 1 = 1
ORDER BY res.other_nb DESC, res.customer_id, res.dow",
            'hit' => static function (array $r, array $ctx): ?array {
                bakery_watcher_cross_need_source($r, 'no standing routes');
                if ($r['customer_id'] === null) {
                    return null;
                }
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
                    'entities' => [
                        'customer' => [(int)$r['customer_id']],
                        'driver' => [(int)$r['driver_id'], (int)$r['other_driver']],
                    ],
                ];
            },
        ],

        'cross_holiday_after' => [
            'kind' => 'tip',
            'cadence' => 'daily',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Counts any delivered signal as closed, compares bread left with pieces counted the same way before and after 12-21, skips the autumn recording gap, and no longer calls it the best guide.',
            'evidence' => 'context',
            'window' => 'anytime',
            'group' => 'orders_vs_kept',
            'requires' => array_values(array_unique(array_merge(
                ['daily_orders', 'daily_order_items', 'customers', 'products'],
                bakery_watcher_facts_requires('real_customer', 'not_carry', 'delivered')
            ))),
            'limit' => 3,
            // For each holiday in the last 10 days (the app's own list in
            // production_cadence.php), against the same weekday in up to 4
            // earlier weeks that were not holidays and not in the autumn
            // recording gap. Bread left on a day is only judged at the store's
            // next closed stop (within 7 days), when the driver takes back what
            // did not sell: returns taken ON the holiday belong to the delivery
            // before it. "Closed" is any delivered signal. Bread left
            // (delivered_pieces) is compared with ordered goods counted the same
            // way: with barras and bolillos only before 12-21. Needs 5+ such
            // stores after the holiday and 10+ after the normal days, or the
            // share means nothing. No orders at all in the 10 days: no source.
            'hit' => $holidayHit,
            'run' => static function (PDO $db, array $ctx) use ($holidayHit, $realC, $gapFrom, $gapTo): array {
                require_once __DIR__ . '/production_cadence.php';
                $today = new DateTimeImmutable($ctx['params']['today']);
                $src = $db->prepare('SELECT EXISTS (SELECT 1 FROM daily_orders WHERE order_date >= ? AND order_date < ?)');
                $src->execute([$today->modify('-10 days')->format('Y-m-d'), $today->format('Y-m-d')]);
                bakery_watcher_cross_need_source(['src_rows' => $src->fetchColumn()], 'no orders in the last 10 days');
                $carry = bakery_watcher_cross_not_carry('o');
                $closed = bakery_watcher_sql_delivered('o');
                $ordered = bakery_watcher_cross_left_comparable_qty('i', 'pr', 'o');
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
                        if (bakery_production_holiday_for_date($base) === null && ($base < $gapFrom || $base > $gapTo)) {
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
                           SELECT o.id, o.order_date, o.delivered_pieces, COALESCE({$closed}, 0) AS closed
                           FROM daily_orders o
                           JOIN customers c ON c.id = o.customer_id AND {$realC}
                           WHERE o.order_date IN ($marks) AND {$carry}),
                         it AS (
                           SELECT i.daily_order_id, SUM({$ordered}) AS q
                           FROM daily_order_items i JOIN o ON o.id = i.daily_order_id
                           LEFT JOIN products pr ON pr.id = i.product_id
                           WHERE i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
                           GROUP BY i.daily_order_id)
                         SELECT o.order_date = ? AS is_holiday, COUNT(DISTINCT o.order_date) AS days, COUNT(*) AS stops,
                           SUM(o.closed) AS closed_stops,
                           SUM(CASE WHEN o.closed = 1 THEN it.q ELSE 0 END) AS closed_ordered,
                           SUM(CASE WHEN o.closed = 1 THEN COALESCE(o.delivered_pieces, 0) ELSE 0 END) AS closed_left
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
                           JOIN customers c ON c.id = o.customer_id AND {$realC}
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
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'A driver archived since still counts on the days they drove, any delivered signal closes a stop, orders not on a route are split into removed, skipped or paused, and no driver, and bread left uses the 12-21 piece rule.',
            'evidence' => 'context',
            'window' => 'this_week',
            'requires' => array_values(array_unique(array_merge(
                ['daily_orders', 'daily_order_items', 'customers', 'products'],
                bakery_watcher_facts_requires('real_customer', 'not_carry', 'delivered', 'routed_on_day',
                    'removed_for_day', 'stop_skipped', 'customer_absent')
            ))),
            'limit' => 1,
            // The last 14 days, today left out: booked, on a truck, closed in
            // the app, left at the door, taken back. A picture, not an alarm.
            // "On a truck" is historical: an assignment for the order's date to
            // a driver who was on the books that day (archiving a driver later
            // does not erase it), or any delivered signal. Orders not on a truck
            // are split: taken off the route for that day but still holding
            // pieces, skipped or the store skipped or paused that day, and the
            // rest (no driver). "Pendiente de ayer" copies are not booked twice.
            // Bread left is compared with ordered pieces counted the same way
            // (barras and bolillos only before 12-21).
            'sql' => "WITH w AS (SELECT CAST(:d14ago AS DATE) AS lo, CAST(:today AS DATE) AS hi),
ob AS (
  SELECT o.id, o.order_date, o.delivered_pieces, o.credits_taken_back,
    COALESCE(" . bakery_watcher_sql_delivered('o') . ", 0) AS closed,
    " . bakery_watcher_sql_routed_on_day('o') . " AS routed,
    " . bakery_watcher_sql_removed_for_day('o') . " AS removed,
    (" . bakery_watcher_sql_stop_skipped('o') . "
      OR " . bakery_watcher_sql_customer_absent('o.customer_id', 'o.order_date') . ") AS declined
  FROM daily_orders o
  JOIN w ON o.order_date >= w.lo AND o.order_date < w.hi
  JOIN customers c ON c.id = o.customer_id AND {$realC}
  WHERE {$notCarryO}),
it AS (
  SELECT i.daily_order_id, SUM(i.quantity) AS q, SUM(" . bakery_watcher_cross_left_comparable_qty('i', 'pr', 'ob') . ") AS q_cmp
  FROM ob
  JOIN daily_order_items i ON i.daily_order_id = ob.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
  LEFT JOIN products pr ON pr.id = i.product_id
  GROUP BY i.daily_order_id),
ord AS (
  SELECT ob.order_date, ob.delivered_pieces, ob.credits_taken_back, ob.closed, ob.routed, ob.removed, ob.declined,
    it.q, it.q_cmp, (ob.routed = 1 OR ob.closed = 1) AS on_truck
  FROM ob JOIN it ON it.daily_order_id = ob.id),
dy AS (
  SELECT order_date, COUNT(*) AS stops, SUM(q) AS book, SUM(CASE WHEN on_truck = 1 THEN q ELSE 0 END) AS routed_q,
    SUM(on_truck = 0) AS unrouted, SUM(on_truck = 0 AND removed = 1) AS removed,
    SUM(on_truck = 0 AND removed = 0 AND declined = 1) AS declined,
    SUM(on_truck = 0 AND removed = 0 AND declined = 0) AS no_driver,
    SUM(closed) AS closed_stops,
    SUM(CASE WHEN closed = 1 THEN q_cmp ELSE 0 END) AS closed_ordered,
    SUM(CASE WHEN closed = 1 THEN COALESCE(delivered_pieces, 0) ELSE 0 END) AS left_pcs,
    SUM(CASE WHEN closed = 1 THEN COALESCE(credits_taken_back, 0) ELSE 0 END) AS back_pcs
  FROM ord GROUP BY order_date),
res AS (
  SELECT MIN(w.lo) AS from_d, COUNT(dy.order_date) AS days, SUM(dy.stops) AS stops, SUM(dy.book) AS book_pcs,
    SUM(dy.routed_q) AS routed_pcs, SUM(dy.unrouted) AS unrouted_stops, SUM(dy.removed) AS removed_stops,
    SUM(dy.declined) AS declined_stops, SUM(dy.no_driver) AS no_driver_stops,
    SUM(dy.closed_stops) AS closed_stops, SUM(dy.closed_ordered) AS closed_ordered, SUM(dy.left_pcs) AS left_pcs,
    SUM(dy.back_pcs) AS back_pcs, SUM(dy.routed_q < 0.85 * dy.book) AS low_days
  FROM w LEFT JOIN dy ON 1 = 1),
src AS (SELECT EXISTS (SELECT 1 FROM daily_orders xo WHERE xo.order_date >= :d14ago AND xo.order_date < :today) AS src_rows)
SELECT res.*, src.src_rows FROM src CROSS JOIN res",
            'hit' => static function (array $r, array $ctx): ?array {
                bakery_watcher_cross_need_source($r, 'no orders in the last 14 days');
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
                        'declined_count' => bakery_watcher_num($r['declined_stops']),
                        'nodriver_count' => bakery_watcher_num($r['no_driver_stops']),
                        'closed_count' => bakery_watcher_num($r['closed_stops']),
                        'left_share' => bakery_watcher_pct($closedOrdered > 0 ? $left / $closedOrdered : 0),
                        'back_share' => bakery_watcher_pct($left > 0 ? (float)$r['back_pcs'] / $left : 0),
                        'low_days' => bakery_watcher_num($r['low_days']),
                        'day_count' => bakery_watcher_num($r['days']),
                    ],
                    'link' => 'route_health.php?from=' . $r['from_d'] . '&to=' . $ctx['params']['yesterday'],
                    'score' => $book,
                    'pieces' => (int)round(max(0.0, $book - (float)$r['routed_pcs'])),
                ];
            },
        ],

        'cross_payment_trail_cold' => [
            'kind' => 'risk',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'One note per store (so an owner answer about one store clears only that store), says no payment record instead of unpaid, counts any delivered signal, and leaves credit lines out of the Pan Dulce count.',
            'evidence' => 'missing',
            'window' => 'before_billing',
            'group' => 'payment_trail',
            'requires' => array_values(array_unique(array_merge(
                ['daily_orders', 'daily_order_items', 'customers', 'billing_export_invoices', 'products',
                    'dough_types', 'product_lines'],
                bakery_watcher_facts_requires('real_customer', 'delivered')
            ))),
            'limit' => 10,
            // Active stores that paid cash at the door on at least half of their
            // closed stops (3+), then had 3+ closed stops since their last cash
            // (over 2 weeks ago) with no cash, no invoice sent, no Square
            // invoice and no export. This is the payment on the stop itself, not
            // the COD turn-in step the owner stopped recording. One note per
            // store, largest booked value first, so an owner explanation
            // ("billed outside the app") scoped to one store clears that store
            // only; the page folds the list. "Closed" is any delivered signal. Booked value uses
            // each stop's own billing snapshot (delivery_order_total, else the
            // order's booked total), never catalog prices, and is an upper limit:
            // stores keep less than they order. A missing payment record is not
            // proof of a loss: the stores may be billed or paid outside the app.
            // Why it happens: since 2026-10-14 invoice terms win over the Pan
            // Dulce cash rule (bakery_payment_terms_pan_dulce_collection_sql), so
            // the driver app stopped asking these stores for cash. Money rule
            // money_invoice_accounts_unbilled asks how invoice stores are billed
            // in general; this note names the stores that used to pay cash.
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t),
w AS (SELECT DATE_SUB(p.t, INTERVAL 180 DAY) AS lo, DATE_SUB(p.t, INTERVAL 14 DAY) AS quiet, p.t AS hi FROM p),
ord AS (
  SELECT o.id, o.customer_id, o.order_date, COALESCE(o.amount_collected > 0, 0) AS cash,
    (o.invoice_sent_at IS NOT NULL OR COALESCE(o.square_invoice_id, '') <> '' OR o.status = 'invoiced') AS billed,
    COALESCE(o.delivery_order_total, o.total_amount, 0) AS amt,
    EXISTS (SELECT 1 FROM daily_order_items i
            JOIN products pr ON pr.id = i.product_id
            JOIN dough_types dt ON dt.id = pr.dough_type_id
            JOIN product_lines pl ON pl.id = dt.product_line_id AND pl.name = 'Pan Dulce'
            WHERE i.daily_order_id = o.id AND i.quantity > 0 AND " . bakery_watcher_sql_goods_line('i') . ") AS pan
  FROM daily_orders o
  JOIN w ON o.order_date >= w.lo AND o.order_date < w.hi
  JOIN customers c ON c.id = o.customer_id AND {$realC}
    AND c.is_active = 1 AND c.archived_at IS NULL
  WHERE " . bakery_watcher_sql_delivered('o') . "),
lc AS (
  SELECT customer_id, MAX(CASE WHEN cash = 1 THEN order_date END) AS last_cash, SUM(cash) AS cash_stops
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
  GROUP BY ord.customer_id, lc.last_cash, lc.cash_stops),
res AS (
  SELECT s.customer_id, c.name AS store_name, c.payment_terms, s.last_cash, s.cash_stops, s.stops_after,
    s.value_after, s.pan_after
  FROM s
  CROSS JOIN w
  JOIN customers c ON c.id = s.customer_id
  WHERE s.last_cash < w.quiet AND s.cash_stops >= 3 AND s.cash_stops >= 0.5 * s.stops_before
    AND s.stops_after >= 3 AND s.trail_after = 0),
src AS (SELECT EXISTS (SELECT 1 FROM daily_orders xo WHERE xo.order_date >= :d14ago AND xo.order_date < :today) AS src_rows)
SELECT res.*, src.src_rows FROM src LEFT JOIN res ON 1 = 1
ORDER BY res.value_after DESC, res.customer_id",
            'hit' => static function (array $r, array $ctx): ?array {
                bakery_watcher_cross_need_source($r, 'no orders in the last 14 days');
                if ($r['customer_id'] === null) {
                    return null;
                }
                $terms = [
                    'cod' => ['COD (cash on delivery)', 'contra entrega (COD)'],
                    'invoice' => ['invoice', 'factura'],
                    'check' => ['check', 'cheque'],
                ];
                [$termsEn, $termsEs] = $terms[(string)$r['payment_terms']] ?? [(string)$r['payment_terms'], (string)$r['payment_terms']];
                $value = (float)$r['value_after'];
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => (string)$r['store_name'],
                        'cash_count' => bakery_watcher_num($r['cash_stops']),
                        'last_cash' => (string)$r['last_cash'],
                        'stop_count' => bakery_watcher_num($r['stops_after']),
                        'pan_count' => bakery_watcher_num($r['pan_after']),
                        'booked_value' => bakery_watcher_money(round($value)),
                        'terms_en' => $termsEn,
                        'terms_es' => $termsEs,
                    ],
                    'link' => 'customer_record.php?customer_id=' . (int)$r['customer_id'],
                    'score' => $value,
                    'amount' => round($value, 2),
                ];
            },
        ],

        'cross_owner_night_work' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Keeps its notes when the request log has no rows for the last 2 weeks.',
            'evidence' => 'question',
            'window' => 'anytime',
            'requires' => ['request_log', 'users', 'field_audit'],
            'limit' => 3,
            // Last 14 days of office saves by administrators and managers (bots
            // and sign-ins left out). Late = 9 PM to 4 AM bakery time (the pass
            // pins the session to Pacific time). A late night is one with 3+
            // late saves, so one long evening or a stray click does not make a
            // pattern. Asks when someone worked late on 3+ nights and a quarter
            // or more of their saves were late. An empty request log for the
            // period is no source, not "nobody works late".
            'sql' => "WITH r AS (
  SELECT r.user_id, DATE(r.occurred_at - INTERVAL 4 HOUR) AS night,
    (r.method = 'POST' AND r.kind IN ('save', 'api')) AS is_save,
    (HOUR(r.occurred_at) >= 21 OR HOUR(r.occurred_at) < 4) AS late
  FROM request_log r
  JOIN users u ON u.id = r.user_id AND " . bakery_watcher_sql_human_user('u') . "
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
  JOIN users su ON su.id = fa.actor_user_id AND " . bakery_watcher_sql_human_user('su') . "
  WHERE fa.entity_type = 'standing_order' AND fa.created_at >= NOW() - INTERVAL 60 DAY
  GROUP BY fa.actor_user_id),
sot AS (SELECT COALESCE(SUM(so.n), 0) AS n FROM so),
res AS (
  SELECT g.user_id, u.display_name, g.late_nights, g.late_saves, g.saves,
    sot.n - COALESCE(own.n, 0) AS others_standing
  FROM g
  JOIN users u ON u.id = g.user_id
  CROSS JOIN sot
  LEFT JOIN so own ON own.actor_user_id = g.user_id
  WHERE g.late_nights >= 3 AND g.late_saves >= 20 AND g.late_saves >= 0.25 * g.saves),
src AS (SELECT EXISTS (SELECT 1 FROM request_log xr WHERE xr.occurred_at >= NOW() - INTERVAL 14 DAY) AS src_rows)
SELECT res.*, src.src_rows FROM src LEFT JOIN res ON 1 = 1
ORDER BY res.late_saves DESC, res.user_id",
            'hit' => static function (array $r, array $ctx): ?array {
                bakery_watcher_cross_need_source($r, 'request log empty for the last 14 days');
                if ($r['user_id'] === null) {
                    return null;
                }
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
