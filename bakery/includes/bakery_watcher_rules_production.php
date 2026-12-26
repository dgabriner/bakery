<?php
/**
 * Bakery Watcher rules: production (claim #304).
 *
 * What the kitchen bakes against what stores keep, tomorrow's size, changes
 * after the bake started, and the kitchen setup gaps (formulas, prices,
 * counts, make-ahead). The rule format is documented at the top of
 * includes/bakery_watcher_rules.php; words live in lang/en.php and
 * lang/es.php under watcher.r.<id>.*.
 *
 * Data notes every rule here follows:
 * - Only stops confirmed in the app have pieces left and stale credits, so
 *   store figures are a sample and the text says so.
 * - Pan dulce pieces left = the pan dulce lines' delivered_quantity plus the
 *   header's unallocated_delivered_pieces (pieces left on top of the order).
 *   That equals delivered_pieces minus the other lines in both eras: before
 *   2026-12-21 delivered_pieces included barras/bolillos, after it does not.
 * - "Pendiente de ayer" copies of a missed stop (route_carry_forwards,
 *   outcome carried/restored) are left out of every ordered-vs-kept figure,
 *   as Planning Console does.
 * - Money is the stored credit line_total snapshot, never a catalog price.
 * - The kitchen lead's list is not re-raised: the owner chose not to record
 *   the production plan (bakery_operating_floor_untracked_types).
 * - Shared definitions (real store, goods, carry copy, delivered, routed,
 *   store absent) come from includes/bakery_watcher_facts.php.
 * - Baselines leave out holidays (the same list as
 *   bakery_production_holiday_for_date) and the 2026-10-29 to 2026-11-16
 *   recording gap.
 * - A rule whose source is empty for its period throws 'no source data: ...'
 *   so the engine keeps the old notes instead of clearing them.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/bakery_watcher_facts.php';

/** First and last day of the late October to mid November recording gap. */
const BAKERY_WATCHER_PRODUCTION_GAP = ['2026-10-29', '2026-11-16'];

if (!function_exists('bakery_watcher_production_holiday_sql')) {
    /**
     * A date is a bakery holiday, the same list as
     * includes/production_cadence.php:bakery_production_holiday_for_date
     * (New Year, July 4, Thanksgiving, Christmas Eve, Christmas, New Year's Eve).
     * Holidays are not closures, but their orders are not a usual day.
     */
    function bakery_watcher_production_holiday_sql(string $dateExpr): string
    {
        $d = bakery_watcher_facts_expr($dateExpr);
        return "(DATE_FORMAT({$d}, '%m-%d') IN ('01-01', '07-04', '12-24', '12-25', '12-31')
                 OR (MONTH({$d}) = 11 AND DAYOFWEEK({$d}) = 5 AND DAY({$d}) BETWEEN 22 AND 28))";
    }
}

if (!function_exists('bakery_watcher_production_carry_ids_sql')) {
    /**
     * The ids of "Pendiente de ayer" carry copies, as one small derived set
     * to LEFT JOIN. Same definition as bakery_watcher_sql_not_carry (status
     * 'active', outcome carried or restored), but read once per statement:
     * route_carry_forwards has no index on target_daily_order_id, so the
     * correlated NOT EXISTS scans the table for every order in a 4-week window.
     */
    function bakery_watcher_production_carry_ids_sql(): string
    {
        return "SELECT DISTINCT target_daily_order_id FROM route_carry_forwards
  WHERE status = 'active' AND outcome IN ('carried', 'restored') AND target_daily_order_id IS NOT NULL";
    }
}

if (!function_exists('bakery_watcher_production_store_sql')) {
    /**
     * Per store, confirmed stops of active real stores: every confirmed stop
     * of the last 28 days, and at least the store's last 4 confirmed stops
     * looking back up to 56 days (never the recording gap). Closeout depends
     * on the driver, so a store whose driver stopped confirming keeps being
     * judged on its last real records instead of dropping under the visit
     * floor and looking fixed. Under 4 confirmed stops in 56 days the store
     * is not judged. since_day is the oldest stop in the sample.
     * All stops count for stale share; ordered/left/kept use only stops that
     * are not carry copies (nc_*). Shared by three rules so they agree.
     *
     * Always returns at least one row: n_conf is the number of confirmed
     * stops of the last 28 days (0 = no source data), and the store columns
     * are NULL when no store matches $where.
     */
    function bakery_watcher_production_store_sql(string $where): string
    {
        return "
WITH cf AS (" . bakery_watcher_production_carry_ids_sql() . "),
conf0 AS (
  SELECT do.id, do.customer_id, do.order_date,
    COALESCE(do.unallocated_delivered_pieces, 0) un, COALESCE(do.credits_taken_back, 0) ctb,
    CASE WHEN cf.target_daily_order_id IS NULL THEN 0 ELSE 1 END is_carry,
    ROW_NUMBER() OVER (PARTITION BY do.customer_id ORDER BY do.order_date DESC, do.id DESC) rn
  FROM daily_orders do
  JOIN customers c ON c.id = do.customer_id
  LEFT JOIN cf ON cf.target_daily_order_id = do.id
  WHERE do.order_date BETWEEN :d56ago AND :yesterday
    AND do.order_date NOT BETWEEN '" . BAKERY_WATCHER_PRODUCTION_GAP[0] . "' AND '" . BAKERY_WATCHER_PRODUCTION_GAP[1] . "'
    AND do.delivery_confirmed_at IS NOT NULL
    AND " . bakery_watcher_sql_real_customer('c') . " AND c.archived_at IS NULL AND c.is_active = 1),
conf AS (
  SELECT id, customer_id, order_date, un, ctb, is_carry
  FROM conf0
  WHERE order_date >= :d28ago OR rn <= 4),
li AS (
  SELECT i.daily_order_id,
    SUM(CASE WHEN i.is_store_credit = 0 AND d.product_line_id = 2 AND p.counted_separately = 0 THEN i.quantity ELSE 0 END) ordered_pd,
    SUM(CASE WHEN i.is_store_credit = 0 AND d.product_line_id = 2 AND p.counted_separately = 0
             THEN COALESCE(i.delivered_quantity, 0) ELSE 0 END) pd_lines_left,
    -SUM(CASE WHEN i.is_store_credit = 1 THEN i.line_total ELSE 0 END) credit_usd
  FROM daily_order_items i
  JOIN products p ON p.id = i.product_id
  LEFT JOIN dough_types d ON d.id = p.dough_type_id
  WHERE i.daily_order_id IN (SELECT id FROM conf)
  GROUP BY i.daily_order_id),
per AS (
  SELECT conf.customer_id,
    COUNT(*) visits, MIN(conf.order_date) since_day,
    SUM(COALESCE(li.pd_lines_left, 0) + conf.un) left_pd,
    SUM(conf.ctb) stale_back,
    SUM(conf.ctb > 0) visits_with_credits,
    SUM(COALESCE(li.credit_usd, 0)) credit_usd,
    SUM(CASE WHEN conf.is_carry = 0 AND li.ordered_pd > 0 THEN 1 ELSE 0 END) nc_visits,
    SUM(CASE WHEN conf.is_carry = 0 AND li.ordered_pd > 0 THEN li.ordered_pd ELSE 0 END) nc_ordered,
    SUM(CASE WHEN conf.is_carry = 0 AND li.ordered_pd > 0 THEN li.pd_lines_left + conf.un ELSE 0 END) nc_left,
    SUM(CASE WHEN conf.is_carry = 0 AND li.ordered_pd > 0 THEN conf.ctb ELSE 0 END) nc_stale
  FROM conf LEFT JOIN li ON li.daily_order_id = conf.id
  GROUP BY conf.customer_id),
flag AS (
  SELECT per.*,
    CASE WHEN visits >= 4 AND left_pd >= 200 AND stale_back >= 0.15 * left_pd
              AND visits_with_credits >= 0.75 * visits AND nc_ordered > 0 THEN 1 ELSE 0 END stale_flag
  FROM per)
SELECT src.n_conf, f.*
FROM (SELECT COUNT(*) n_conf FROM conf0 WHERE order_date >= :d28ago) src
LEFT JOIN (SELECT flag.*, c.name store
           FROM flag JOIN customers c ON c.id = flag.customer_id
           WHERE {$where}) f ON 1 = 1
ORDER BY f.customer_id";
    }
}

if (!function_exists('bakery_watcher_production_store_row')) {
    /**
     * The store row of bakery_watcher_production_store_sql, or null when no
     * store matched. Throws when no stop was confirmed in the window, so the
     * engine keeps the notes it has.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>|null
     */
    function bakery_watcher_production_store_row(array $r): ?array
    {
        if ((int)($r['n_conf'] ?? 0) <= 0) {
            throw new RuntimeException('no source data: no stop of an active store was confirmed in the app in the last 4 weeks');
        }
        return ($r['customer_id'] ?? null) === null ? null : $r;
    }
}

if (!function_exists('bakery_watcher_production_next_demand_sql')) {
    /**
     * Pieces to deliver on :next by product line, one statement, the same
     * lines includes/demand_review.php:bakery_operating_demand_lines gives the
     * kitchen screens (Production Center, Mix Today):
     * - a dated order of a real store wins (dated beats standing). A store
     *   made inactive keeps a dated order only once it is under way (the
     *   helper's rule for today and later; one assignment per order and date);
     * - a dated order with no goods above 0 and no credit line is a shell:
     *   it falls back to the standing lines unless a manager emptied it
     *   (standing_fill_blocked), it holds an open special order, or the
     *   store skipped the day;
     * - with no dated order, standing lines count unless the store is
     *   skipped or paused that day or week;
     * - a store on a standing route with no standing order and no dated
     *   order gets the standard pan dulce lines unless it is absent.
     * Goods lines only (is_store_credit = 0). Columns: line_id, pieces, stores.
     */
    function bakery_watcher_production_next_demand_sql(): string
    {
        $openSpecial = "EXISTS (SELECT 1 FROM special_orders sp JOIN special_order_lines spl ON spl.special_order_id = sp.id
                        WHERE sp.customer_id = cu.customer_id AND sp.delivery_date = :next
                          AND sp.status = 'open' AND spl.quantity > 0)";
        return "
WITH dd AS (
  SELECT o.id, o.customer_id, COALESCE(o.standing_fill_blocked, 0) fb,
    CASE WHEN " . bakery_watcher_sql_has_goods('o') . " THEN 1 ELSE 0 END has_pos,
    CASE WHEN EXISTS (SELECT 1 FROM daily_order_items ic
                      WHERE ic.daily_order_id = o.id AND COALESCE(ic.is_store_credit, 0) = 1) THEN 1 ELSE 0 END has_credit
  FROM daily_orders o
  JOIN customers c ON c.id = o.customer_id AND " . bakery_watcher_sql_real_customer('c') . "
  WHERE o.order_date = :next
    AND (c.is_active IS NULL OR c.is_active = 1
         OR o.status IN ('in_production', 'ready', 'out_for_delivery', 'delivered', 'invoiced')
         OR EXISTS (SELECT 1 FROM daily_order_assignments a1
                    WHERE a1.daily_order_id = o.id AND a1.delivery_date = o.order_date
                      AND a1.delivery_status IN ('in_transit', 'delivered', 'failed')))),
st AS (
  SELECT so.customer_id, so.product_id, so.quantity qty
  FROM standing_orders so
  JOIN customers c ON c.id = so.customer_id AND c.is_active = 1 AND " . bakery_watcher_sql_real_customer('c') . "
  WHERE " . bakery_watcher_sql_standing_day('so.day_of_week', ':next') . " AND so.quantity > 0),
cu AS (
  SELECT customer_id FROM st
  UNION
  SELECT customer_id FROM dd),
pick AS (
  SELECT cu.customer_id, dd.id daily_id,
    CASE
      WHEN dd.id IS NULL THEN
        CASE WHEN " . bakery_watcher_sql_customer_absent('cu.customer_id', ':next') . " THEN 'none' ELSE 'standing' END
      WHEN dd.has_pos = 1 OR dd.has_credit = 1 THEN 'daily'
      WHEN dd.fb = 0
           AND EXISTS (SELECT 1 FROM st s2 WHERE s2.customer_id = cu.customer_id)
           AND NOT {$openSpecial}
           AND NOT EXISTS (SELECT 1 FROM customer_delivery_skips k
                           WHERE k.customer_id = cu.customer_id AND k.skip_date = :next)
        THEN 'standing'
      ELSE 'none' END how
  FROM cu LEFT JOIN dd ON dd.customer_id = cu.customer_id),
dem AS (
  SELECT pk.customer_id, i.product_id, i.quantity qty
  FROM pick pk JOIN daily_order_items i ON i.daily_order_id = pk.daily_id
  WHERE pk.how = 'daily' AND COALESCE(i.is_store_credit, 0) = 0 AND i.quantity > 0
  UNION ALL
  SELECT pk.customer_id, st.product_id, st.qty
  FROM pick pk JOIN st ON st.customer_id = pk.customer_id
  WHERE pk.how = 'standing'
  UNION ALL
  SELECT sr.customer_id, sp.id, COALESCE(q.standard_quantity, 12)
  FROM standing_routes sr
  JOIN customers c ON c.id = sr.customer_id AND c.is_active = 1 AND " . bakery_watcher_sql_real_customer('c') . "
  CROSS JOIN products sp
  JOIN dough_types sdt ON sdt.id = sp.dough_type_id
  JOIN product_lines spl ON spl.id = sdt.product_line_id AND spl.name = 'Pan Dulce'
  LEFT JOIN pan_dulce_product_quantity_standards q ON q.product_id = sp.id
  WHERE " . bakery_watcher_sql_standing_day('sr.day_of_week', ':next') . "
    AND COALESCE(q.standard_quantity, 12) > 0
    AND NOT EXISTS (SELECT 1 FROM standing_orders so3
                    WHERE so3.customer_id = sr.customer_id AND so3.quantity > 0
                      AND " . bakery_watcher_sql_standing_day('so3.day_of_week', ':next') . ")
    AND NOT EXISTS (SELECT 1 FROM daily_orders o3 WHERE o3.customer_id = sr.customer_id AND o3.order_date = :next)
    AND NOT " . bakery_watcher_sql_customer_absent('sr.customer_id', ':next') . ")
SELECT COALESCE(dt.product_line_id, 0) line_id, SUM(l.qty) pieces, COUNT(DISTINCT l.customer_id) stores
FROM dem l
LEFT JOIN products p ON p.id = l.product_id
LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
GROUP BY COALESCE(dt.product_line_id, 0)
ORDER BY line_id";
    }
}

if (!function_exists('bakery_watcher_production_standing_take_sql')) {
    /**
     * Per store and weekday: confirmed stops of the last 8 clean weeks
     * against that weekday's standing pan dulce.
     * - Window: the last 56 days, pushed back by the length of the recording
     *   gap while the gap falls inside it, so it always holds 8 weeks of
     *   recorded days. Gap days and holidays are left out.
     * - A stop: a dated order of an active real store, confirmed in the app
     *   (closeout time set), not a carry copy, with a pan dulce line above 0.
     * - Delivered = the pan dulce lines' delivered_quantity plus the header's
     *   unallocated_delivered_pieces, which equals delivered_pieces minus the
     *   other lines in both eras (barras/bolillos sat in the header count
     *   before 2026-12-21 and on their own lines after), so nothing is
     *   subtracted twice. Stale credits are not subtracted: this is what the
     *   driver left, not what sold.
     * - Standing: the store's current standing pan dulce pieces for that
     *   weekday (barras and bolillos counted apart, as the kitchen does).
     *   template = 1 when every row equals the standard mix and the total is
     *   the standard total.
     * - A store-weekday qualifies with at least 3 stops, at least 75% of them
     *   delivered more than 20% below standing. last4 = delivered on the last
     *   4 stops (the hit takes their median); booked_usd / booked_pieces =
     *   the pan dulce line totals and pieces booked on all its stops.
     * Always returns at least one row: n_conf counts confirmed stops with
     * goods in the window (0 = no source data); the store columns are NULL
     * when nothing qualifies.
     */
    function bakery_watcher_production_standing_take_sql(): string
    {
        [$gapFrom, $gapTo] = BAKERY_WATCHER_PRODUCTION_GAP;
        $gapDays = (new DateTimeImmutable($gapFrom))->diff(new DateTimeImmutable($gapTo))->days + 1;
        $pd = 'd.product_line_id = 2 AND p.counted_separately = 0';
        // Each part is read once (MariaDB re-runs a merged CTE per reference).
        // standing_orders holds goods only (no credit lines); its stores are
        // matched to cs, which already keeps active real stores. cs is one row per
        // confirmed stop; goods_q > 0 makes it a stop with goods.
        return "
WITH std AS (
  SELECT product_id, standard_quantity FROM pan_dulce_product_quantity_standards WHERE standard_quantity > 0),
sto AS (
  SELECT so.customer_id, CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END dow,
    SUM(so.quantity) standing,
    CASE WHEN SUM(CASE WHEN std.standard_quantity = so.quantity THEN 0 ELSE 1 END) = 0
              AND SUM(so.quantity) = MAX(tot.total) THEN 1 ELSE 0 END template
  FROM standing_orders so
  JOIN products p ON p.id = so.product_id
  JOIN dough_types d ON d.id = p.dough_type_id
  LEFT JOIN std ON std.product_id = so.product_id
  CROSS JOIN (SELECT COALESCE(SUM(standard_quantity), 0) total FROM std) tot
  WHERE so.quantity > 0 AND {$pd}
  GROUP BY so.customer_id, CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END),
cs AS (
  SELECT do.id, do.customer_id, do.order_date, WEEKDAY(do.order_date) + 1 dow,
    MAX(COALESCE(do.unallocated_delivered_pieces, 0)) un,
    SUM(" . bakery_watcher_sql_goods_qty('i') . ") goods_q,
    SUM(CASE WHEN {$pd} THEN " . bakery_watcher_sql_goods_qty('i') . " ELSE 0 END) pd_q,
    -- Booked value of the ORDERED pieces: on confirmed stops line_total is repriced
    -- to the delivered quantity, so it cannot be divided by ordered pieces.
    SUM(CASE WHEN {$pd} AND " . bakery_watcher_sql_goods_line('i') . " AND i.quantity > 0
             AND COALESCE(i.is_no_charge, 0) = 0 THEN i.quantity * i.unit_price ELSE 0 END) pd_usd,
    SUM(CASE WHEN {$pd} AND " . bakery_watcher_sql_goods_line('i') . " THEN COALESCE(i.delivered_quantity, 0) ELSE 0 END) pd_left
  FROM daily_orders do
  JOIN customers c ON c.id = do.customer_id
  JOIN daily_order_items i ON i.daily_order_id = do.id
  JOIN products p ON p.id = i.product_id
  LEFT JOIN dough_types d ON d.id = p.dough_type_id
  WHERE do.order_date BETWEEN :d90ago AND :yesterday
    AND do.order_date >= CASE WHEN :d56ago <= '{$gapTo}' THEN DATE_SUB(:d56ago, INTERVAL {$gapDays} DAY) ELSE :d56ago END
    AND do.order_date NOT BETWEEN '{$gapFrom}' AND '{$gapTo}'
    AND NOT " . bakery_watcher_production_holiday_sql('do.order_date') . "
    AND do.delivery_confirmed_at IS NOT NULL
    AND " . bakery_watcher_sql_real_customer('c') . " AND c.archived_at IS NULL AND c.is_active = 1
    AND " . bakery_watcher_sql_not_carry('do') . "
  GROUP BY do.id, do.customer_id, do.order_date),
v AS (
  SELECT cs.customer_id, cs.dow, cs.order_date, cs.pd_q, cs.pd_usd, cs.pd_left + cs.un dlv,
    sto.standing, sto.template,
    CASE WHEN sto.standing IS NOT NULL AND cs.pd_q > 0 THEN 1 ELSE 0 END ok,
    COUNT(*) OVER () n_conf,
    ROW_NUMBER() OVER (PARTITION BY cs.customer_id, cs.dow,
                                    CASE WHEN sto.standing IS NOT NULL AND cs.pd_q > 0 THEN 1 ELSE 0 END
                       ORDER BY cs.order_date DESC, cs.id DESC) rn
  FROM cs
  LEFT JOIN sto ON sto.customer_id = cs.customer_id AND sto.dow = cs.dow
  WHERE cs.goods_q > 0),
agg AS (
  SELECT customer_id, dow, MAX(n_conf) n_conf, SUM(ok) confirmed_n,
    SUM(CASE WHEN ok = 1 AND dlv < 0.8 * standing THEN 1 ELSE 0 END) under_n,
    MAX(standing) standing, MAX(template) template,
    GROUP_CONCAT(CASE WHEN ok = 1 AND rn <= 4 THEN dlv END ORDER BY rn SEPARATOR ',') last4,
    SUM(CASE WHEN ok = 1 THEN pd_usd ELSE 0 END) booked_usd,
    SUM(CASE WHEN ok = 1 THEN pd_q ELSE 0 END) booked_pieces,
    MIN(CASE WHEN ok = 1 THEN order_date END) since_day, MAX(CASE WHEN ok = 1 THEN order_date END) until_day
  FROM v
  GROUP BY customer_id, dow),
fin AS (
  SELECT agg.*, c.name store,
    CASE WHEN agg.confirmed_n >= 3 AND agg.under_n >= 0.75 * agg.confirmed_n THEN 1 ELSE 0 END qualifies,
    ROW_NUMBER() OVER (ORDER BY agg.customer_id, agg.dow) rk
  FROM agg JOIN customers c ON c.id = agg.customer_id)
SELECT f.*
FROM (SELECT 1 one) k
LEFT JOIN (SELECT * FROM fin WHERE qualifies = 1 OR rk = 1) f ON 1 = 1
ORDER BY f.customer_id, f.dow";
    }
}

function bakery_watcher_rules_production(): array
{
    $carryStoreTables = array_values(array_unique(array_merge(
        ['daily_orders', 'daily_order_items', 'customers', 'products', 'dough_types'],
        bakery_watcher_facts_requires('real_customer', 'not_carry')
    )));

    return [
        'production_store_stale_returns' => [
            'kind' => 'risk',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 3,
            'since' => '2026-12-25',
            'changed' => 'Judges each store on at least its last 4 confirmed stops (up to 8 weeks back), so a driver who stops confirming does not clear the note; shows the oldest day used.',
            'evidence' => 'verified',
            'window' => 'this_week',
            'group' => 'orders_vs_kept',
            'requires' => $carryStoreTables,
            'sql' => bakery_watcher_production_store_sql('flag.stale_flag = 1'),
            'hit' => static function (array $r, array $ctx): ?array {
                $r = bakery_watcher_production_store_row($r);
                if ($r === null) {
                    return null;
                }
                $left = (int)$r['left_pd'];
                $ordered = (int)$r['nc_ordered'];
                if ($left <= 0 || $ordered <= 0) {
                    return null;
                }
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'stale_pieces' => bakery_watcher_num($r['stale_back']),
                        'left_pieces' => bakery_watcher_num($left),
                        'stale_share' => bakery_watcher_pct((int)$r['stale_back'] / $left),
                        'visits' => bakery_watcher_num($r['visits']),
                        'credit' => bakery_watcher_money($r['credit_usd']),
                        'ordered_pieces' => bakery_watcher_num($ordered),
                        'driver_left' => bakery_watcher_num($r['nc_left']),
                        'since_day' => (string)$r['since_day'],
                    ],
                    'link' => 'standing_orders_manager.php?customer_id=' . (int)$r['customer_id'],
                    'score' => (float)$r['credit_usd'],
                    // The stored credit line totals on these stops (never a catalog price).
                    'amount' => round((float)$r['credit_usd'], 2),
                    'pieces' => (int)$r['stale_back'],
                ];
            },
        ],

        'production_standing_above_take' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 4,
            'since' => '2026-12-25',
            'changed' => 'Judges each store and weekday on its own, from confirmed stops of the last 8 clean weeks, against that weekday\'s standing pan dulce; "usually takes" is the middle of the last 4 deliveries, and the card shows how many stops it used.',
            'evidence' => 'estimate',
            'window' => 'this_week',
            'protected' => false,
            'group' => 'orders_vs_kept',
            'requires' => array_values(array_unique(array_merge(
                ['daily_orders', 'daily_order_items', 'customers', 'products', 'dough_types',
                    'standing_orders', 'pan_dulce_product_quantity_standards'],
                bakery_watcher_facts_requires('real_customer', 'not_carry', 'goods_line', 'goods_qty')
            ))),
            'sql' => bakery_watcher_production_standing_take_sql(),
            'limit' => 12,
            'hit' => static function (array $r, array $ctx): ?array {
                if ((int)($r['n_conf'] ?? 0) <= 0) {
                    throw new RuntimeException('no source data: no stop of an active store was confirmed in the app in the last 8 clean weeks');
                }
                // The first store-weekday always comes back so n_conf is seen;
                // only qualifying ones become notes.
                if (($r['customer_id'] ?? null) === null || (int)$r['qualifies'] !== 1) {
                    return null;
                }
                $standing = (int)$r['standing'];
                $last = array_map('floatval', array_filter(explode(',', (string)$r['last4']), 'strlen'));
                if ($standing <= 0 || $last === []) {
                    return null;
                }
                sort($last);
                $mid = intdiv(count($last), 2);
                $usual = count($last) % 2 === 1 ? $last[$mid] : ($last[$mid - 1] + $last[$mid]) / 2;
                // Recent visits back near the standing order: nothing to change now.
                if ($usual >= 0.9 * $standing) {
                    return null;
                }
                // Gap from the rounded "usually takes" the card shows, so its numbers add up.
                $gap = (int)($standing - (int)round($usual));
                $dow = max(1, min(7, (int)$r['dow']));
                $en = [1 => 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays', 'Sundays'];
                $es = [1 => 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábados', 'domingos'];
                $template = (int)$r['template'] === 1 ? 1 : 0;
                $hit = [
                    'subject' => 'customer:' . (int)$r['customer_id'] . ':dow:' . $dow,
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'weekday_en' => $en[$dow],
                        'weekday_es' => $es[$dow],
                        'usual_pieces' => bakery_watcher_num(round($usual)),
                        'standing_pieces' => bakery_watcher_num($standing),
                        'gap_pieces' => bakery_watcher_num($gap),
                        'under_visits' => bakery_watcher_num($r['under_n']),
                        'confirmed_n' => bakery_watcher_num($r['confirmed_n']),
                        'last_n' => bakery_watcher_num(count($last)),
                        'since_day' => (string)$r['since_day'],
                        'until_day' => (string)$r['until_day'],
                        'template' => $template,
                        'mix_note_en' => $template === 1 ? 'This store still has the standard 187-piece mix.' : '',
                        'mix_note_es' => $template === 1 ? 'Esta tienda todavía tiene la mezcla estándar de 187 piezas.' : '',
                    ],
                    'severity' => $usual <= 0.5 * $standing ? 2 : 1,
                    'link' => 'standing_orders_manager.php?customer_id=' . (int)$r['customer_id'],
                    'score' => (float)$gap,
                    'pieces' => $gap,
                    'entities' => ['customer' => (int)$r['customer_id']],
                ];
                // Booked value of one week's gap at this store's own booked pan
                // dulce line prices on these stops (never a catalog price). An
                // estimate: the store is not billed for bread it does not take.
                if ((float)$r['booked_pieces'] > 0) {
                    $hit['amount'] = round($gap * (float)$r['booked_usd'] / (float)$r['booked_pieces'], 2);
                    $hit['params']['gap_value'] = bakery_watcher_money($hit['amount']);
                    $hit['evidence'] = 'estimate';
                }
                return $hit;
            },
        ],

        'production_store_takes_more' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 3,
            'since' => '2026-12-25',
            'changed' => 'Judges each store on at least its last 4 confirmed stops (up to 8 weeks back), so a driver who stops confirming does not clear the note; the extra is no longer called a sure loss.',
            'evidence' => 'question',
            'window' => 'this_week',
            'group' => 'orders_vs_kept',
            'requires' => $carryStoreTables,
            // Stores on the stale-returns card are left out: that card already
            // shows ordered against left and asks the driver to stop topping up.
            'sql' => bakery_watcher_production_store_sql("flag.stale_flag = 0 AND flag.nc_visits >= 3
  AND flag.nc_left - flag.nc_ordered >= 120
  AND flag.nc_left - flag.nc_ordered >= 0.2 * flag.nc_ordered"),
            'hit' => static function (array $r, array $ctx): ?array {
                $r = bakery_watcher_production_store_row($r);
                if ($r === null) {
                    return null;
                }
                $ordered = (int)$r['nc_ordered'];
                $left = (int)$r['nc_left'];
                if ($ordered <= 0 || $left <= 0) {
                    return null;
                }
                $staleShare = (int)$r['nc_stale'] / $left;
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'left_pieces' => bakery_watcher_num($left),
                        'ordered_pieces' => bakery_watcher_num($ordered),
                        'extra_share' => bakery_watcher_pct(($left - $ordered) / $ordered),
                        'visits' => bakery_watcher_num($r['nc_visits']),
                        'stale_share' => bakery_watcher_pct($staleShare),
                        'since_day' => (string)$r['since_day'],
                    ],
                    'severity' => $staleShare >= 0.15 ? 2 : 1,
                    'link' => 'customer_record.php?customer_id=' . (int)$r['customer_id'],
                    'score' => (float)($left - $ordered),
                    'pieces' => $left - $ordered,
                ];
            },
        ],

        'production_bake_to_what_sells' => [
            'kind' => 'idea',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Coverage counts only stops with bread on a route; holidays left out; keeps its note when nothing was confirmed.',
            'evidence' => 'opportunity',
            'window' => 'this_week',
            'group' => 'orders_vs_kept',
            'requires' => array_values(array_unique(array_merge(
                ['daily_orders', 'daily_order_items', 'customers', 'products', 'dough_types'],
                bakery_watcher_facts_requires('real_customer', 'not_carry', 'has_goods', 'assigned_ever', 'delivered')
            ))),
            // real_stop: an order with goods that was on a driver's list that
            // day or delivered. Empty orders and standing pieces on days with
            // no route are not stops, so they stay out of the coverage share.
            'sql' => "
WITH cf AS (" . bakery_watcher_production_carry_ids_sql() . "),
stops AS (
  SELECT do.id, do.order_date, do.delivery_confirmed_at,
    COALESCE(do.unallocated_delivered_pieces, 0) un, COALESCE(do.credits_taken_back, 0) ctb,
    CASE WHEN " . bakery_watcher_sql_has_goods('do') . "
              AND (" . bakery_watcher_sql_assigned_ever('do') . " OR " . bakery_watcher_sql_delivered('do') . ")
         THEN 1 ELSE 0 END real_stop
  FROM daily_orders do
  JOIN customers c ON c.id = do.customer_id AND " . bakery_watcher_sql_real_customer('c') . "
  LEFT JOIN cf ON cf.target_daily_order_id = do.id
  WHERE do.order_date BETWEEN :d28ago AND :yesterday
    AND cf.target_daily_order_id IS NULL
    AND NOT " . bakery_watcher_production_holiday_sql('do.order_date') . "),
ord AS (
  SELECT i.daily_order_id, SUM(i.quantity) ordered_pd, SUM(COALESCE(i.delivered_quantity, 0)) pd_lines_left
  FROM daily_order_items i
  JOIN products p ON p.id = i.product_id AND p.counted_separately = 0
  JOIN dough_types d ON d.id = p.dough_type_id AND d.product_line_id = 2
  WHERE i.daily_order_id IN (SELECT id FROM stops WHERE delivery_confirmed_at IS NOT NULL) AND i.is_store_credit = 0
  GROUP BY i.daily_order_id
  HAVING SUM(i.quantity) > 0),
wd AS (
  SELECT DAYOFWEEK(s.order_date) dow, SUM(s.real_stop) n_all,
    SUM(s.real_stop = 1 AND s.delivery_confirmed_at IS NOT NULL) n_conf,
    SUM(ord.daily_order_id IS NOT NULL) n,
    SUM(COALESCE(ord.ordered_pd, 0)) ordered_pd,
    SUM(CASE WHEN ord.daily_order_id IS NOT NULL THEN ord.pd_lines_left + s.un - s.ctb ELSE 0 END) kept,
    SUM(CASE WHEN ord.daily_order_id IS NOT NULL THEN s.ctb ELSE 0 END) stale_back
  FROM stops s LEFT JOIN ord ON ord.daily_order_id = s.id
  GROUP BY DAYOFWEEK(s.order_date))
SELECT t.* FROM (
  SELECT SUM(n) stops, SUM(ordered_pd) ordered_pd, SUM(kept) kept, SUM(stale_back) stale_back,
    SUM(n_all) all_stops, SUM(n_conf) confirmed_stops,
    GROUP_CONCAT(CASE WHEN n >= 10 AND ordered_pd > 0 THEN CONCAT(dow, ':', ROUND(100 * (1 - kept / ordered_pd))) END
                 ORDER BY CASE WHEN n >= 10 AND ordered_pd > 0 THEN 1 - kept / ordered_pd ELSE -9 END DESC SEPARATOR ',') worst
  FROM wd) t",
            'hit' => static function (array $r, array $ctx): ?array {
                if ((int)($r['stops'] ?? 0) <= 0) {
                    throw new RuntimeException('no source data: no pan dulce stop was confirmed in the app in the last 4 weeks');
                }
                $ordered = (int)$r['ordered_pd'];
                if ((int)$r['stops'] < 40 || $ordered <= 0 || (float)$r['kept'] > 0.85 * $ordered
                    || (string)($r['worst'] ?? '') === '') {
                    return null;
                }
                $en = [1 => 'Sundays', 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays'];
                $es = [1 => 'domingos', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábados'];
                $partsEn = [];
                $partsEs = [];
                foreach (array_slice(explode(',', (string)$r['worst']), 0, 2) as $pair) {
                    [$dow, $gap] = array_map('intval', explode(':', $pair) + [1 => 0]);
                    if (!isset($en[$dow])) {
                        continue;
                    }
                    $partsEn[] = $en[$dow] . ' ' . $gap . '%';
                    $partsEs[] = $es[$dow] . ' ' . $gap . '%';
                }
                if ($partsEn === []) {
                    return null;
                }
                $kept = (int)$r['kept'];
                return [
                    'subject' => 'bakery',
                    'params' => [
                        'stops' => bakery_watcher_num($r['stops']),
                        'coverage' => bakery_watcher_pct((int)$r['confirmed_stops'] / max(1, (int)$r['all_stops'])),
                        'ordered_pieces' => bakery_watcher_num($ordered),
                        'kept_pieces' => bakery_watcher_num($kept),
                        'stale_pieces' => bakery_watcher_num($r['stale_back']),
                        'gap_share' => bakery_watcher_pct(1 - $kept / $ordered),
                        'worst_days_en' => implode(', ', $partsEn),
                        'worst_days_es' => implode(', ', $partsEs),
                    ],
                    'link' => 'planning_console.php?lens=results',
                    'score' => (float)($ordered - $kept),
                    'pieces' => $ordered - $kept,
                ];
            },
        ],

        'production_next_bake_glance' => [
            'kind' => 'activity',
            'cadence' => 'daily',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'One query instead of the demand screen helper; usual leaves out holidays and the recording gap; note is keyed by the delivery day.',
            'evidence' => 'context',
            'window' => 'before_bake',
            'group' => 'today_feed',
            'requires' => array_values(array_unique(array_merge(
                ['daily_orders', 'daily_order_items', 'customers', 'products', 'dough_types', 'product_lines',
                 'standing_orders', 'standing_routes', 'pan_dulce_product_quantity_standards'],
                bakery_watcher_facts_requires('real_customer', 'not_carry', 'has_goods', 'customer_absent', 'has_special',
                    'stop_skipped')
            ))),
            // Tomorrow's pieces by line, as the demand helper the kitchen
            // screens use counts them (bakery_watcher_production_next_demand_sql
            // mirrors bakery_operating_demand_lines in one statement). The
            // usual is the median of the last 4 normal same weekdays from
            // dated orders, without carry copies, holidays or the recording gap.
            'run' => static function (PDO $db, array $ctx): array {
                require_once __DIR__ . '/production_cadence.php';
                $p = $ctx['params'];
                $next = (string)$p['tomorrow'];
                $nextPieces = [1 => 0, 2 => 0, 4 => 0];
                $pdStores = 0;
                [$sql, $values] = bakery_watcher_positional_sql(bakery_watcher_production_next_demand_sql(), ['next' => $next]);
                $stmt = $db->prepare($sql);
                $stmt->execute($values);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $lid = (int)$row['line_id'];
                    if (isset($nextPieces[$lid])) {
                        $nextPieces[$lid] = (int)$row['pieces'];
                    }
                    if ($lid === 2) {
                        $pdStores = (int)$row['stores'];
                    }
                }
                // The last 4 same weekdays that are neither a holiday nor in
                // the recording gap, looking back at most 8 weeks.
                $base = new DateTimeImmutable($next);
                $past = [];
                for ($back = 1; $back <= 8 && count($past) < 4; $back++) {
                    $d = $base->modify('-' . (7 * $back) . ' days')->format('Y-m-d');
                    if (($d >= BAKERY_WATCHER_PRODUCTION_GAP[0] && $d <= BAKERY_WATCHER_PRODUCTION_GAP[1])
                        || bakery_production_holiday_for_date($d) !== null) {
                        continue;
                    }
                    $past[] = $d;
                }
                $byDay = [];
                if ($past !== []) {
                    $in = implode(', ', array_fill(0, count($past), '?'));
                    $stmt = $db->prepare("
SELECT o.order_date, COALESCE(dt.product_line_id, 0) line_id, SUM(i.quantity) pieces
FROM daily_orders o
JOIN customers c ON c.id = o.customer_id
JOIN daily_order_items i ON i.daily_order_id = o.id
JOIN products p ON p.id = i.product_id
LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
LEFT JOIN (" . bakery_watcher_production_carry_ids_sql() . ") cf ON cf.target_daily_order_id = o.id
WHERE o.order_date IN ({$in}) AND i.is_store_credit = 0 AND i.quantity > 0
  AND " . bakery_watcher_sql_real_customer('c') . "
  AND cf.target_daily_order_id IS NULL
GROUP BY o.order_date, COALESCE(dt.product_line_id, 0)");
                    $stmt->execute($past);
                    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $byDay[(int)$row['line_id']][(string)$row['order_date']] = (int)$row['pieces'];
                    }
                }
                $usual = [];
                foreach (array_keys($nextPieces) as $lid) {
                    $vals = [];
                    foreach ($past as $d) {
                        $vals[] = $byDay[$lid][$d] ?? 0;
                    }
                    if ($vals === []) {
                        $usual[$lid] = 0;
                        continue;
                    }
                    // A day under half the biggest is a recording gap (or all
                    // carry copies), not a usual day: leave it out, then take
                    // the middle of what is left.
                    $max = max($vals);
                    $vals = array_values(array_filter($vals, static fn(int $v): bool => $v >= 0.5 * $max));
                    sort($vals);
                    $n = count($vals);
                    $usual[$lid] = $max <= 0 ? 0 : (int)round($n % 2 === 1
                        ? $vals[intdiv($n, 2)]
                        : ($vals[$n / 2 - 1] + $vals[$n / 2]) / 2);
                }
                $vs = static function (int $now, int $was): string {
                    if ($was <= 0) {
                        return $now > 0 ? '+' . bakery_watcher_num($now) : '0%';
                    }
                    $pct = (int)round(100 * ($now / $was - 1));
                    return ($pct > 0 ? '+' : '') . $pct . '%';
                };
                $holiday = bakery_production_holiday_for_date($next) !== null;
                $unusual = false;
                $biggest = 0.0;
                foreach ($nextPieces as $lid => $n) {
                    if ($usual[$lid] >= 100) {
                        $move = abs($n / $usual[$lid] - 1);
                        $biggest = max($biggest, $move);
                        if ($move >= 0.25) {
                            $unusual = true;
                        }
                    }
                }
                if (array_sum($nextPieces) === 0 && array_sum($usual) === 0) {
                    return [];
                }
                return [[
                    'subject' => 'day:' . $next,
                    'params' => [
                        'next_day' => $next,
                        'pd_pieces' => bakery_watcher_num($nextPieces[2]),
                        'pd_stores' => bakery_watcher_num($pdStores),
                        'pd_usual' => bakery_watcher_num($usual[2]),
                        'pd_vs' => $vs($nextPieces[2], $usual[2]),
                        'sf_pieces' => bakery_watcher_num($nextPieces[1]),
                        'sf_vs' => $vs($nextPieces[1], $usual[1]),
                        'trad_pieces' => bakery_watcher_num($nextPieces[4]),
                        'trad_vs' => $vs($nextPieces[4], $usual[4]),
                    ],
                    'severity' => ($unusual && !$holiday) ? 2 : 1,
                    'link' => 'production_center.php?date=' . $next,
                    'score' => $biggest,
                    'pieces' => array_sum($nextPieces),
                    'act_by' => $next,
                    'entities' => ['day' => $next],
                ]];
            },
        ],

        'production_kitchen_today' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'evidence' => 'context',
            'window' => 'now',
            'group' => 'today_feed',
            // request_log.actor is 'bot' for agent logins, so 'human' is people only.
            'requires' => ['request_log', 'inventory_movements', 'pack_progress', 'ingredients'],
            'sql' => "
SELECT x.* FROM (
  SELECT
    (SELECT COUNT(*) FROM request_log r WHERE r.occurred_at >= TIMESTAMP(:today) AND r.occurred_at < TIMESTAMP(:tomorrow)
       AND r.page = 'baker_day' AND r.view_key = 'mix' AND r.actor = 'human') mix_opens,
    (SELECT COUNT(*) FROM request_log r WHERE r.occurred_at >= TIMESTAMP(:today) AND r.occurred_at < TIMESTAMP(:tomorrow)
       AND r.page = 'baker_day' AND r.view_key = 'shape' AND r.actor = 'human') shape_opens,
    (SELECT COUNT(*) FROM request_log r WHERE r.occurred_at >= TIMESTAMP(:today) AND r.occurred_at < TIMESTAMP(:tomorrow)
       AND r.page = 'baker_day' AND r.view_key = 'pack' AND r.actor = 'human') pack_opens,
    (SELECT COUNT(*) FROM request_log r WHERE r.occurred_at >= TIMESTAMP(:today) AND r.occurred_at < TIMESTAMP(:tomorrow)
       AND r.actor = 'human' AND r.kind IN ('page', 'save')
       AND r.page IN ('production', 'production_center', 'production_manager', 'planning_console', 'pack_list',
                      'ingredient_requirements', 'ingredients', 'inventory', 'formulas', 'baker_mix', 'driver_load')) plan_opens,
    (SELECT COUNT(DISTINCT r.user_id) FROM request_log r WHERE r.occurred_at >= TIMESTAMP(:today) AND r.occurred_at < TIMESTAMP(:tomorrow)
       AND r.actor = 'human' AND r.kind IN ('page', 'save')
       AND r.page IN ('baker_day', 'production', 'production_center', 'production_manager', 'planning_console', 'pack_list',
                      'ingredient_requirements', 'ingredients', 'inventory', 'formulas', 'baker_mix', 'driver_load')) people,
    (SELECT MIN(r.occurred_at) FROM request_log r WHERE r.occurred_at >= TIMESTAMP(:today) AND r.occurred_at < TIMESTAMP(:tomorrow)
       AND r.actor = 'human' AND r.kind IN ('page', 'save')
       AND r.page IN ('baker_day', 'production', 'production_center', 'production_manager', 'planning_console', 'pack_list',
                      'ingredient_requirements', 'ingredients', 'inventory', 'formulas', 'baker_mix', 'driver_load')) first_at,
    (SELECT MAX(r.occurred_at) FROM request_log r WHERE r.occurred_at >= TIMESTAMP(:today) AND r.occurred_at < TIMESTAMP(:tomorrow)
       AND r.actor = 'human' AND r.kind IN ('page', 'save')
       AND r.page IN ('baker_day', 'production', 'production_center', 'production_manager', 'planning_console', 'pack_list',
                      'ingredient_requirements', 'ingredients', 'inventory', 'formulas', 'baker_mix', 'driver_load')) last_at,
    (SELECT COALESCE(SUM(m.quantity_delta), 0) FROM inventory_movements m
       WHERE m.delivery_date BETWEEN :d7ago AND :d7ahead AND m.movement_type = 'production'
         AND m.created_at >= TIMESTAMP(:today) AND m.created_at < TIMESTAMP(:tomorrow)) made_pieces,
    (SELECT COUNT(*) FROM pack_progress pp WHERE pp.checked_at >= TIMESTAMP(:today) AND pp.checked_at < TIMESTAMP(:tomorrow)) packed_lines,
    (SELECT COUNT(*) FROM ingredients g WHERE g.counted_at >= TIMESTAMP(:today) AND g.counted_at < TIMESTAMP(:tomorrow)) counted_items
) x
WHERE x.mix_opens + x.shape_opens + x.pack_opens + x.plan_opens + x.made_pieces + x.packed_lines + x.counted_items > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                $time = static function ($ts): string {
                    return ($ts === null || $ts === '') ? '-' : substr((string)$ts, 11, 5);
                };
                return [
                    'subject' => 'day:' . $ctx['params']['today'],
                    'params' => [
                        'mix_opens' => bakery_watcher_num($r['mix_opens']),
                        'shape_opens' => bakery_watcher_num($r['shape_opens']),
                        'pack_opens' => bakery_watcher_num($r['pack_opens']),
                        'plan_opens' => bakery_watcher_num($r['plan_opens']),
                        'people' => bakery_watcher_num($r['people']),
                        'first_time' => $time($r['first_at']),
                        'last_time' => $time($r['last_at']),
                        'made_pieces' => bakery_watcher_num($r['made_pieces']),
                        'packed_lines' => bakery_watcher_num($r['packed_lines']),
                        'counted_items' => bakery_watcher_num($r['counted_items']),
                    ],
                    'link' => 'baker_day.php?date=' . $ctx['params']['tomorrow'],
                    'score' => (float)$r['mix_opens'] + (float)$r['shape_opens'] + (float)$r['pack_opens'],
                ];
            },
        ],

        'production_late_changes_after_bake' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 2,
            'version' => 3,
            'since' => '2026-12-25',
            'changed' => 'Leaves out the kitchen assigning what was made and the pickup rebalance (after-bake by design); counts store and staff changes apart; only today and tomorrow.',
            'evidence' => 'verified',
            'window' => 'now',
            'group' => 'late_changes',
            'requires' => array_values(array_unique(array_merge(
                ['operational_events'],
                bakery_watcher_facts_requires('real_customer', 'human_user')
            ))),
            // The bake for day D starts around midday on D-1 (Mix opens about
            // 11:00-12:00), so only changes from noon of D-1 on count here.
            // Only deliveries today and tomorrow: for an earlier day the bake
            // and the routes are over (orders_late_change keeps the history).
            // Two writers change orders after the bake on purpose and are left
            // out: Production Center assigning the units made to stores
            // (source production_assign) and the Route Manager pickup
            // rebalance (source route_manager_pickup). Both are the kitchen
            // or the route lead fitting orders to the bake, not a late order.
            // Stores are the portal (actor_type customer, or role
            // customer_portal); staff are people with a staff login, never an
            // agent login or a cron job. The rest is automatic.
            'sql' => "
SELECT x.* FROM (
  SELECT e.operational_date delivery_date,
    COUNT(DISTINCT e.customer_id) stores, COUNT(*) changes,
    SUM(CASE WHEN e.actor_type = 'customer' OR e.actor_role = 'customer_portal' THEN 1 ELSE 0 END) store_changes,
    SUM(CASE WHEN e.actor_type = 'human' AND COALESCE(e.actor_role, '') NOT IN ('customer_portal', 'cron')
              AND " . bakery_watcher_sql_human_user('u') . " THEN 1 ELSE 0 END) staff_changes,
    SUM(COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.new_quantity')) AS SIGNED),
                 CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.quantity')) AS SIGNED), 0)
        - COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.old_quantity')) AS SIGNED), 0)) net_pieces,
    SUM(ABS(COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.new_quantity')) AS SIGNED),
                     CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.quantity')) AS SIGNED), 0)
        - COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.old_quantity')) AS SIGNED), 0))) moved_pieces,
    MIN(e.occurred_at) first_change_at, MAX(e.occurred_at) last_change_at
  FROM operational_events e
  JOIN customers c ON c.id = e.customer_id
  LEFT JOIN users u ON u.id = e.actor_user_id
  WHERE e.event_type IN ('daily_order_quantity_changed', 'daily_order_item_added')
    AND e.operational_date BETWEEN :today AND :tomorrow
    AND e.occurred_at >= TIMESTAMP(DATE_SUB(e.operational_date, INTERVAL 1 DAY), '12:00:00')
    AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.source')), '') NOT IN ('production_assign', 'route_manager_pickup')
    AND " . bakery_watcher_sql_real_customer('c') . "
  GROUP BY e.operational_date) x
WHERE x.moved_pieces >= 24
ORDER BY x.delivery_date DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                $moved = (int)$r['moved_pieces'];
                $net = (int)$r['net_pieces'];
                return [
                    'subject' => 'date:' . $r['delivery_date'],
                    'params' => [
                        'delivery_day' => (string)$r['delivery_date'],
                        'moved_pieces' => bakery_watcher_num($moved),
                        'net_pieces' => ($net > 0 ? '+' : '') . bakery_watcher_num($net),
                        'stores' => bakery_watcher_num($r['stores']),
                        'changes' => bakery_watcher_num($r['changes']),
                        'store_changes' => bakery_watcher_num($r['store_changes']),
                        'staff_changes' => bakery_watcher_num($r['staff_changes']),
                        'other_changes' => bakery_watcher_num(max(0, (int)$r['changes'] - (int)$r['store_changes'] - (int)$r['staff_changes'])),
                        'change_day' => substr((string)$r['first_change_at'], 0, 10),
                        'first_time' => substr((string)$r['first_change_at'], 11, 5),
                        'last_day' => substr((string)$r['last_change_at'], 0, 10),
                        'last_time' => substr((string)$r['last_change_at'], 11, 5),
                    ],
                    'severity' => $moved >= 500 ? 3 : 2,
                    'link' => 'daily_orders.php?date=' . $r['delivery_date'],
                    'score' => (float)$moved,
                    'pieces' => $moved,
                    'act_by' => (string)$r['delivery_date'],
                    'entities' => ['day' => (string)$r['delivery_date']],
                ];
            },
        ],

        'production_dough_missing_formula' => [
            'kind' => 'improvement',
            'cadence' => 'daily',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Leaves out copies of missed stops; keeps its note when no order is built for the next 7 days.',
            'evidence' => 'missing',
            'window' => 'this_week',
            'requires' => array_values(array_unique(array_merge(
                ['daily_orders', 'daily_order_items', 'products', 'dough_types', 'formula_ingredients'],
                bakery_watcher_facts_requires('real_customer', 'not_carry', 'has_goods')
            ))),
            // One note for the set of doughs: a new subject (and a fresh
            // note) only when the set changes. n_orders counts the orders
            // with goods built for the next 7 days; 0 means the order build
            // has not run, not that every dough has a formula.
            'sql' => "
SELECT src.n_orders, m.*
FROM (SELECT COUNT(*) n_orders
      FROM daily_orders do
      JOIN customers c ON c.id = do.customer_id
      WHERE do.order_date BETWEEN :today AND DATE_ADD(:today, INTERVAL 6 DAY)
        AND " . bakery_watcher_sql_real_customer('c') . "
        AND " . bakery_watcher_sql_has_goods('do') . ") src
LEFT JOIN (
  SELECT COUNT(*) doughs, SUM(x.pieces) pieces,
    GROUP_CONCAT(x.dough_type_id ORDER BY x.dough_type_id SEPARATOR ',') dough_ids,
    SUBSTRING_INDEX(GROUP_CONCAT(x.dough_type_id ORDER BY x.pieces DESC SEPARATOR ','), ',', 1) top_dough_id,
    GROUP_CONCAT(CONCAT(x.name, ' (', FORMAT(x.pieces, 0), ')') ORDER BY x.pieces DESC SEPARATOR ', ') dough_list
  FROM (
    SELECT d.id dough_type_id, d.name, SUM(i.quantity) pieces
    FROM daily_orders do
    JOIN customers c ON c.id = do.customer_id
    JOIN daily_order_items i ON i.daily_order_id = do.id
    JOIN products p ON p.id = i.product_id
    JOIN dough_types d ON d.id = p.dough_type_id
    LEFT JOIN (SELECT DISTINCT dough_type_id FROM formula_ingredients) f ON f.dough_type_id = d.id
    LEFT JOIN (" . bakery_watcher_production_carry_ids_sql() . ") cf ON cf.target_daily_order_id = do.id
    WHERE do.order_date BETWEEN :today AND DATE_ADD(:today, INTERVAL 6 DAY)
      AND i.is_store_credit = 0 AND i.quantity > 0 AND " . bakery_watcher_sql_real_customer('c') . "
      AND cf.target_daily_order_id IS NULL
      AND f.dough_type_id IS NULL AND d.product_line_id <> 5
    GROUP BY d.id, d.name) x
  HAVING COUNT(*) > 0) m ON 1 = 1",
            'hit' => static function (array $r, array $ctx): ?array {
                if ((int)($r['n_orders'] ?? 0) <= 0) {
                    throw new RuntimeException('no source data: no order with goods is built for the next 7 days');
                }
                if ((int)($r['doughs'] ?? 0) <= 0) {
                    return null;
                }
                return [
                    'subject' => 'doughs:' . substr((string)$r['dough_ids'], 0, 100),
                    'params' => [
                        'doughs' => bakery_watcher_num($r['doughs']),
                        'pieces' => bakery_watcher_num($r['pieces']),
                        'dough_list' => (string)$r['dough_list'],
                    ],
                    'link' => 'formulas.php?dough_type=' . (int)$r['top_dough_id'],
                    'score' => (float)$r['pieces'],
                    'pieces' => (int)$r['pieces'],
                ];
            },
        ],

        'production_ingredient_costs_missing' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'evidence' => 'missing',
            'window' => 'anytime',
            'requires' => ['formula_ingredients', 'ingredients', 'ingredient_price_history'],
            // The kitchen setup card: prices and stock counts for the
            // ingredients the recipes use. Updates as the gaps close.
            'sql' => "
SELECT x.* FROM (
  SELECT COUNT(DISTINCT fi.ingredient_id) used,
    COUNT(DISTINCT CASE WHEN COALESCE(ing.unit_cost, 0) = 0 AND ph.ingredient_id IS NULL THEN fi.ingredient_id END) unpriced,
    COUNT(DISTINCT CASE WHEN ing.counted_at IS NULL OR ing.counted_at < NOW() - INTERVAL 14 DAY THEN fi.ingredient_id END) uncounted,
    COUNT(DISTINCT fi.dough_type_id) doughs,
    COUNT(DISTINCT CASE WHEN COALESCE(ing.unit_cost, 0) = 0 AND ph.ingredient_id IS NULL THEN fi.dough_type_id END) doughs_blocked
  FROM formula_ingredients fi
  JOIN ingredients ing ON ing.id = fi.ingredient_id AND ing.is_active = 1
  LEFT JOIN (SELECT DISTINCT ingredient_id FROM ingredient_price_history) ph ON ph.ingredient_id = fi.ingredient_id) x
WHERE x.unpriced > 0 OR x.uncounted >= 0.5 * x.used",
            'hit' => static function (array $r, array $ctx): ?array {
                if ((int)$r['used'] <= 0) {
                    return null;
                }
                return [
                    'subject' => 'kitchen_setup',
                    'params' => [
                        'used' => bakery_watcher_num($r['used']),
                        'unpriced' => bakery_watcher_num($r['unpriced']),
                        'uncounted' => bakery_watcher_num($r['uncounted']),
                        'doughs_blocked' => bakery_watcher_num($r['doughs_blocked']),
                        'doughs_total' => bakery_watcher_num($r['doughs']),
                    ],
                    'link' => (int)$r['unpriced'] > 0 ? 'ingredients.php?view=prices' : 'ingredients.php?view=count',
                    'score' => (float)$r['unpriced'] + (float)$r['uncounted'],
                ];
            },
        ],

        'production_ingredient_stock_low' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'evidence' => 'verified',
            'window' => 'before_bake',
            'requires' => ['ingredients'],
            // Only ingredients counted in the last 14 days: an old or missing
            // count says nothing about the shelf (the setup card covers that).
            'sql' => "
SELECT ing.id, ing.name, ing.unit, ing.quantity_on_hand, ing.reorder_level, ing.counted_at
FROM ingredients ing
WHERE ing.is_active = 1
  AND ing.quantity_on_hand IS NOT NULL
  AND ing.counted_at >= NOW() - INTERVAL 14 DAY
  AND (ing.quantity_on_hand <= 0 OR (ing.reorder_level IS NOT NULL AND ing.reorder_level > 0 AND ing.quantity_on_hand <= ing.reorder_level))",
            'hit' => static function (array $r, array $ctx): ?array {
                $qty = (float)$r['quantity_on_hand'];
                $fmt = static function ($v): string {
                    $v = (float)$v;
                    return abs($v - round($v)) < 0.005 ? bakery_watcher_num($v) : number_format($v, 1);
                };
                $unit = trim((string)($r['unit'] ?? ''));
                return [
                    'subject' => 'ingredient:' . (int)$r['id'],
                    'params' => [
                        'ingredient' => trim((string)$r['name']),
                        'on_hand' => $fmt(max(0.0, $qty)) . ($unit !== '' ? ' ' . $unit : ''),
                        'reorder_at' => $r['reorder_level'] === null ? '-' : $fmt($r['reorder_level']) . ($unit !== '' ? ' ' . $unit : ''),
                        'counted_day' => substr((string)$r['counted_at'], 0, 10),
                    ],
                    'severity' => $qty <= 0 ? 3 : 2,
                    'link' => 'ingredients.php?view=po',
                    'score' => $qty <= 0 ? 100.0 : 50.0,
                ];
            },
        ],

        'production_make_ahead_unset' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Keeps its question when no order is found in the window instead of clearing it.',
            'evidence' => 'question',
            'window' => 'anytime',
            'requires' => array_values(array_unique(array_merge(
                ['products', 'dough_types', 'daily_orders', 'daily_order_items'],
                bakery_watcher_facts_requires('real_customer')
            ))),
            // Ask once: clears for good as soon as any product has make-ahead
            // days. No product ordered in the window is missing data, not an
            // answer, so the question stays.
            'sql' => "
SELECT x.* FROM (
  SELECT COUNT(*) products_ordered,
    SUM(COALESCE(p.make_ahead_days, 0) > 0) make_ahead_set,
    SUM(dt.product_line_id IN (2, 4)) pd_or_trad,
    (SELECT COUNT(*) FROM products p2 WHERE COALESCE(p2.make_ahead_days, 0) > 0) any_set
  FROM products p
  JOIN dough_types dt ON dt.id = p.dough_type_id
  JOIN (SELECT DISTINCT i.product_id
        FROM daily_orders do
        JOIN customers c ON c.id = do.customer_id
        JOIN daily_order_items i ON i.daily_order_id = do.id
        WHERE do.order_date BETWEEN :d28ago AND :d7ahead
          AND i.quantity > 0 AND i.is_store_credit = 0 AND " . bakery_watcher_sql_real_customer('c') . ") o ON o.product_id = p.id) x",
            'hit' => static function (array $r, array $ctx): ?array {
                if ((int)$r['any_set'] > 0) {
                    return null;
                }
                if ((int)$r['products_ordered'] <= 0) {
                    throw new RuntimeException('no source data: no product was ordered in the last 4 weeks or the next week');
                }
                return [
                    'subject' => 'products',
                    'params' => [
                        'products' => bakery_watcher_num($r['products_ordered']),
                        'pd_or_trad' => bakery_watcher_num($r['pd_or_trad']),
                    ],
                    'link' => 'products.php',
                    'score' => (float)$r['products_ordered'],
                ];
            },
        ],
    ];
}
