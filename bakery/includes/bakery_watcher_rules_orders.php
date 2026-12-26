<?php
/**
 * Bakery Watcher rules: orders (claim #304).
 *
 * What stores order, how it changes, and whether the order book can be
 * trusted: stores ordering less or going quiet, routed days that never get
 * bread, late and bulk changes, unusual upcoming orders, holidays, weekday
 * moves, missing builds, standing orders that no longer match, and the live
 * order book. The rule format is documented in bakery_watcher_rules.php.
 *
 * Data rules kept here: synthetic SF Baker customers are left out, pieces
 * never count store-credit lines, money comes from stored line totals (never
 * the live catalog), a dated order beats the standing order, holidays are not
 * closed days, and D-1 is a soft cut-off (a label, not an error).
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/**
 * Holiday dates between two Y-m-d dates (inclusive), from the Planning
 * Console list, as a quoted SQL list. Never empty, so "NOT IN (...)" stays valid.
 */
function bakery_watcher_orders_holiday_sql(string $from, string $to): string
{
    require_once __DIR__ . '/planning_console_config.php';
    $dates = [];
    for ($y = (int)substr($from, 0, 4); $y <= (int)substr($to, 0, 4); $y++) {
        foreach (array_keys(bakery_planning_holidays($y)) as $d) {
            if ($d >= $from && $d <= $to && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $dates[] = "'" . $d . "'";
            }
        }
    }
    return $dates === [] ? "'1900-01-01'" : implode(', ', $dates);
}

/**
 * Run one SELECT with the pass's date parameters (plus $extra) and turn each
 * row into a hit with $hit. Used by rules that need a PHP-built holiday list.
 *
 * @param array<string, scalar> $extra
 * @return list<array<string, mixed>>
 */
function bakery_watcher_orders_run(PDO $db, array $ctx, string $sql, callable $hit, array $extra = []): array
{
    [$positional, $values] = bakery_watcher_positional_sql($sql, $extra + $ctx['params']);
    $stmt = $db->prepare($positional);
    $stmt->execute($values);
    $hits = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $h = $hit($row, $ctx);
        if ($h !== null) {
            $hits[] = $h;
        }
    }
    return $hits;
}

/**
 * Weekday steps from per-date rows (order_date, stores, units; holidays already
 * removed). Recording-gap days (under 60% of that weekday's median in a week
 * running under 75% of the busiest week) are dropped. For each weekday, newest
 * first, the latest run of dates within max(3, 20%) of the run's average is
 * the new level; it must be 2-4 weeks long, and the 2-4 weeks before it (built
 * the same way) the old level, 25%+ and 5+ stores away.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function bakery_watcher_orders_weekday_steps(array $rows, callable $signedPct): array
{
    $tz = bakery_watcher_timezone();
    $days = [];
    $weeks = [];
    foreach ($rows as $r) {
        $d = new DateTimeImmutable((string)$r['order_date'], $tz);
        $dow = (int)$d->format('N');
        $week = $d->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
        $days[] = ['date' => $d->format('Y-m-d'), 'dow' => $dow, 'week' => $week,
            'stores' => (float)$r['stores'], 'units' => (float)$r['units']];
        $weeks[$week][] = (float)$r['stores'];
    }
    if ($days === []) {
        return [];
    }
    $weekAvg = array_map(static fn(array $v): float => array_sum($v) / count($v), $weeks);
    $maxWeek = max($weekAvg);
    $byDow = [];
    foreach ($days as $d) {
        $byDow[$d['dow']][] = $d['stores'];
    }
    $median = [];
    foreach ($byDow as $dow => $v) {
        sort($v);
        $n = count($v);
        $median[$dow] = $n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }
    $kept = array_values(array_filter($days, static function (array $d) use ($median, $weekAvg, $maxWeek): bool {
        return !($d['stores'] < 0.6 * $median[$d['dow']] && $weekAvg[$d['week']] < 0.75 * $maxWeek);
    }));
    usort($kept, static fn(array $a, array $b): int => strcmp($b['date'], $a['date']));
    $series = [];
    foreach ($kept as $d) {
        $series[$d['dow']][] = $d;
    }
    $run = static function (array $list, int $from): array {
        $out = [];
        for ($k = $from; $k < count($list) && count($out) < 4; $k++) {
            if ($out !== []) {
                $avg = array_sum(array_column($out, 'stores')) / count($out);
                if (abs($list[$k]['stores'] - $avg) > max(3.0, 0.2 * $avg)) {
                    break;
                }
            }
            $out[] = $list[$k];
        }
        return $out;
    };
    $mean = static fn(array $list, string $key): float => array_sum(array_column($list, $key)) / max(1, count($list));
    $hits = [];
    foreach ($series as $dow => $list) {
        $recent = $run($list, 0);
        if (count($recent) < 2 || (count($recent) >= 4 && isset($list[4])
            && abs($list[4]['stores'] - $mean($recent, 'stores')) <= max(3.0, 0.2 * $mean($recent, 'stores')))) {
            continue;
        }
        $before = $run($list, count($recent));
        if (count($before) < 2) {
            continue;
        }
        $now = $mean($recent, 'stores');
        $was = $mean($before, 'stores');
        if (abs($now - $was) < 5 || ($now > 0.75 * $was && $now < 1.33 * $was)) {
            continue;
        }
        $since = end($recent)['date'];
        $oldest = end($before)['date'];
        $restNow = [];
        $restWas = [];
        foreach ($kept as $d) {
            if ($d['dow'] === $dow || $d['date'] < $oldest) {
                continue;
            }
            if ($d['date'] >= $since) {
                $restNow[] = $d['stores'];
            } else {
                $restWas[] = $d['stores'];
            }
        }
        if ($restNow === [] || $restWas === []) {
            continue;
        }
        $restRatio = (array_sum($restNow) / count($restNow)) / max(1, array_sum($restWas) / count($restWas));
        if (abs($restRatio - 1) >= 0.25) {
            continue;
        }
        $hits[] = [
            'subject' => 'weekday:' . $dow,
            'params' => [
                'since_day' => $since,
                'stores_now' => bakery_watcher_num(round($now)),
                'stores_before' => bakery_watcher_num(round($was)),
                'pieces_now' => bakery_watcher_num(round($mean($recent, 'units'))),
                'pieces_before' => bakery_watcher_num(round($mean($before, 'units'))),
                'week_change' => $signedPct($restRatio - 1),
            ],
            'link' => 'standing_routes.php',
            'score' => abs($now - $was),
        ];
    }
    return $hits;
}

function bakery_watcher_rules_orders(): array
{
    $signedPct = static function ($ratio): string {
        return ((float)$ratio > 0 ? '+' : '') . bakery_watcher_pct($ratio);
    };
    $signedNum = static function ($n): string {
        return ((float)$n > 0 ? '+' : '') . bakery_watcher_num($n);
    };

    /* Weekday shift: stores with bread per delivery date, last 8 weeks (PHP finds the step). */
    $shiftSql = "
        SELECT x.order_date, COUNT(*) AS stores, SUM(x.units) AS units
        FROM (
          SELECT o.id, o.order_date, SUM(i.quantity) AS units
          FROM daily_orders o
          JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
          JOIN customers cu ON cu.id = o.customer_id AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
          WHERE o.order_date >= :d56ago AND o.order_date < :today
          GROUP BY o.id, o.order_date
          HAVING SUM(i.quantity) > 0
        ) x
        GROUP BY x.order_date";

    /* Standing order out of date: the last 3 dated orders that weekday all differ the same way. */
    $staleSql = "
        WITH st AS (
          SELECT s.customer_id, CASE WHEN s.day_of_week = 0 THEN 7 ELSE s.day_of_week END AS dow, SUM(s.quantity) AS standing_units
          FROM standing_orders s
          GROUP BY s.customer_id, CASE WHEN s.day_of_week = 0 THEN 7 ELSE s.day_of_week END
          HAVING SUM(s.quantity) > 0
        ),
        dated AS (
          SELECT o.customer_id, o.order_date, WEEKDAY(o.order_date) + 1 AS dow, COALESCE(SUM(i.quantity), 0) AS units,
                 MAX(o.updated_at > o.created_at + INTERVAL 1 MINUTE) AS touched,
                 ROW_NUMBER() OVER (PARTITION BY o.customer_id, WEEKDAY(o.order_date) ORDER BY o.order_date DESC) AS rk
          FROM daily_orders o
          JOIN customers cu ON cu.id = o.customer_id AND cu.is_active = 1 AND cu.archived_at IS NULL
               AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
          LEFT JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
          WHERE o.order_date >= :d28ago AND o.order_date < :today
            AND o.order_date NOT IN ({HOLIDAYS})
          GROUP BY o.id, o.customer_id, o.order_date
        )
        SELECT d.customer_id, cu.name AS store, d.dow, st.standing_units,
               GROUP_CONCAT(d.units ORDER BY d.order_date DESC SEPARATOR ', ') AS last3,
               ROUND(AVG(d.units)) AS dated_avg, MAX(d.order_date) AS last_date
        FROM dated d
        JOIN st ON st.customer_id = d.customer_id AND st.dow = d.dow
        JOIN customers cu ON cu.id = d.customer_id
        WHERE d.rk <= 3
        GROUP BY d.customer_id, cu.name, d.dow, st.standing_units
        HAVING COUNT(*) = 3 AND SUM(d.touched) = 3
           AND ((MAX(d.units) <= 0.75 * st.standing_units AND st.standing_units - MAX(d.units) >= 20)
             OR (MIN(d.units) >= 1.25 * st.standing_units AND MIN(d.units) - st.standing_units >= 20))";
    $staleHit = static function (array $r, array $ctx): ?array {
        $cid = (int)$r['customer_id'];
        return [
            'subject' => 'customer:' . $cid . ':dow:' . (int)$r['dow'],
            'params' => [
                'store' => trim((string)$r['store']),
                'last_day' => (string)$r['last_date'],
                'last3' => (string)$r['last3'],
                'standing' => bakery_watcher_num($r['standing_units']),
            ],
            'link' => 'standing_orders_manager.php?customer_id=' . $cid,
            'score' => abs((float)$r['dated_avg'] - (float)$r['standing_units']),
        ];
    };

    /* Holiday ahead: a holiday's orders look like any other day of that weekday. */
    $holidaySql = "
        WITH x AS (
          SELECT o.order_date, o.id, SUM(i.quantity) AS units, SUM(i.line_total) AS dollars
          FROM daily_orders o
          JOIN customers cu ON cu.id = o.customer_id AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
          JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
          WHERE o.order_date IN ({DATES})
          GROUP BY o.order_date, o.id
          HAVING SUM(i.quantity) > 0
        ),
        w AS (
          SELECT order_date, order_date = CAST(:holiday AS DATE) AS is_holiday,
                 COUNT(*) AS stores, SUM(units) AS units, SUM(dollars) AS dollars
          FROM x GROUP BY order_date
        )
        SELECT MAX(CASE WHEN is_holiday = 1 THEN stores END) AS stores,
               MAX(CASE WHEN is_holiday = 1 THEN units END) AS units,
               MAX(CASE WHEN is_holiday = 1 THEN dollars END) AS dollars,
               AVG(CASE WHEN is_holiday = 0 THEN stores END) AS usual_stores,
               AVG(CASE WHEN is_holiday = 0 THEN units END) AS usual_units,
               COUNT(CASE WHEN is_holiday = 0 THEN 1 END) AS weeks_seen
        FROM w";

    return [

        'orders_customer_shrinking' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers'],
            // A store's share of the bakery's ordered pieces, last 2 weeks against
            // weeks 3-6, down 30%+ (and its raw pieces down 25%+). Shares, not raw
            // pieces, so a slow or busy week for the whole bakery does not make every
            // store look like it is leaving. Weeks with under 60% of the busiest
            // week's orders (recording gaps) are left out of both sides. When 6+
            // stores lose delivery days at once with the same pieces per visit, that
            // is a schedule move (orders_weekday_shift asks about it), so those
            // stores are left out unless their share fell 60% or more.
            'sql' => "
                WITH ord AS (
                  SELECT o.id, o.customer_id, FLOOR((DATEDIFF(:today, o.order_date) - 1) / 7) + 1 AS wk_ago,
                         SUM(i.quantity) AS units, SUM(i.line_total) AS dollars
                  FROM daily_orders o
                  JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
                  WHERE o.order_date >= :d42ago AND o.order_date <= :yesterday
                  GROUP BY o.id, o.customer_id, wk_ago
                ),
                cw AS (
                  SELECT customer_id, wk_ago, COUNT(*) AS orders, SUM(units > 0) AS visits, SUM(units) AS units,
                         SUM(dollars) AS dollars
                  FROM ord GROUP BY customer_id, wk_ago
                ),
                wk AS (
                  SELECT cw.*, SUM(orders) OVER (PARTITION BY wk_ago) AS week_orders,
                         ROW_NUMBER() OVER (PARTITION BY wk_ago ORDER BY customer_id) AS rn_in_week
                  FROM cw
                ),
                ok AS (SELECT wk.*, MAX(week_orders) OVER () AS max_orders FROM wk),
                cust AS (
                  SELECT customer_id,
                         SUM(CASE WHEN wk_ago <= 2 THEN units ELSE 0 END) AS recent_units,
                         SUM(CASE WHEN wk_ago >= 3 THEN units ELSE 0 END) AS base_units,
                         SUM(CASE WHEN wk_ago <= 2 THEN visits ELSE 0 END) AS recent_visits,
                         SUM(CASE WHEN wk_ago >= 3 THEN visits ELSE 0 END) AS base_visits,
                         SUM(CASE WHEN wk_ago <= 2 THEN dollars ELSE 0 END) AS recent_dollars,
                         SUM(CASE WHEN wk_ago >= 3 THEN dollars ELSE 0 END) AS base_dollars,
                         SUM(SUM(CASE WHEN wk_ago <= 2 THEN units ELSE 0 END)) OVER () AS recent_all,
                         SUM(SUM(CASE WHEN wk_ago >= 3 THEN units ELSE 0 END)) OVER () AS base_all,
                         SUM(SUM(CASE WHEN rn_in_week = 1 AND wk_ago <= 2 THEN 1 ELSE 0 END)) OVER () AS n_recent,
                         SUM(SUM(CASE WHEN rn_in_week = 1 AND wk_ago >= 3 THEN 1 ELSE 0 END)) OVER () AS n_base
                  FROM ok
                  WHERE week_orders >= 0.6 * max_orders
                  GROUP BY customer_id
                ),
                hits AS (
                  SELECT s.*, cu.name AS store,
                         (s.recent_units / s.recent_all) / (s.base_units / s.base_all) - 1 AS share_change,
                         (s.recent_units / s.recent_visits) >= 0.85 * (s.base_units / s.base_visits) AS fewer_days_only
                  FROM cust s
                  JOIN customers cu ON cu.id = s.customer_id AND cu.archived_at IS NULL AND cu.is_active = 1
                       AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                  WHERE s.n_recent > 0 AND s.n_base > 0
                    AND s.base_units / s.n_base >= 75
                    AND s.recent_units > 0
                    AND s.recent_units / s.n_recent <= 0.75 * s.base_units / s.n_base
                    AND (s.recent_units / s.recent_all) <= 0.7 * (s.base_units / s.base_all)
                ),
                counted AS (SELECT hits.*, SUM(fewer_days_only) OVER () AS days_only_stores FROM hits)
                SELECT c.customer_id, c.store,
                       c.base_units / c.n_base AS base_week, c.recent_units / c.n_recent AS recent_week,
                       c.base_dollars / c.n_base - c.recent_dollars / c.n_recent AS dollars_lost_week,
                       c.share_change,
                       (c.recent_all / c.n_recent) / (c.base_all / c.n_base) - 1 AS bakery_change
                FROM counted c
                WHERE NOT (c.fewer_days_only = 1 AND c.days_only_stores >= 6 AND c.share_change > -0.6)",
            'hit' => static function (array $r, array $ctx) use ($signedPct): ?array {
                $cid = (int)$r['customer_id'];
                $lostPieces = (float)$r['base_week'] - (float)$r['recent_week'];
                return [
                    'subject' => 'customer:' . $cid,
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'before_week' => bakery_watcher_num($r['base_week']),
                        'now_week' => bakery_watcher_num($r['recent_week']),
                        'share_drop' => bakery_watcher_pct(-(float)$r['share_change']),
                        'bakery_change' => $signedPct($r['bakery_change']),
                        'dollars_week' => bakery_watcher_money(max(0, round((float)$r['dollars_lost_week']))),
                    ],
                    'severity' => (float)$r['share_change'] <= -0.6 && $lostPieces >= 300 ? 3 : 2,
                    'link' => 'customer_record.php?customer_id=' . $cid,
                    'score' => $lostPieces,
                ];
            },
            'limit' => 8,
        ],

        'orders_customer_stopped' => [
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'standing_routes', 'daily_order_assignments',
                'customer_delivery_pauses'],
            // Bread on 2+ days in the 90 days before the last 2 weeks, none since and
            // none booked for the next week. 90 days so a store nobody dealt with
            // does not drop off the list just because its last order got old. Also
            // counts the empty stops it still puts on drivers' routes (the ghost
            // stop). Stores with bread lately are dropped first, so only the few
            // quiet ones have their item lines read.
            'sql' => "
                WITH active_now AS (
                  SELECT DISTINCT o.customer_id
                  FROM daily_orders o
                  WHERE o.order_date >= :d14ago AND o.order_date < :d7ahead
                    AND EXISTS (SELECT 1 FROM daily_order_items i WHERE i.daily_order_id = o.id AND i.quantity > 0
                                  AND COALESCE(i.is_store_credit, 0) = 0)
                ),
                cand AS (
                  SELECT cu.id AS customer_id, cu.name AS store
                  FROM customers cu
                  WHERE cu.archived_at IS NULL AND cu.is_active = 1 AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                    AND cu.id NOT IN (SELECT customer_id FROM active_now)
                ),
                pos AS (
                  SELECT o.customer_id, o.order_date, SUM(i.quantity) AS units, SUM(i.line_total) AS dollars
                  FROM cand c
                  JOIN daily_orders o ON o.customer_id = c.customer_id AND o.order_date >= :d90ago AND o.order_date < :d14ago
                  JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
                  GROUP BY o.customer_id, o.order_date
                  HAVING SUM(i.quantity) > 0
                ),
                agg AS (
                  SELECT customer_id, COUNT(*) AS earlier_days, SUM(units) AS earlier_units, SUM(dollars) AS earlier_dollars,
                         MAX(order_date) AS last_order_date
                  FROM pos GROUP BY customer_id
                )
                SELECT a.customer_id, c.store, a.earlier_days, a.earlier_units, a.earlier_dollars, a.last_order_date,
                       DATEDIFF(:today, a.last_order_date) AS days_silent,
                       (SELECT COUNT(DISTINCT CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END)
                          FROM standing_routes sr WHERE sr.customer_id = a.customer_id) AS route_days,
                       (SELECT COUNT(*) FROM daily_orders e
                          JOIN daily_order_assignments a2 ON a2.daily_order_id = e.id AND a2.delivery_status <> 'cancelled'
                         WHERE e.customer_id = a.customer_id AND e.order_date > a.last_order_date
                           AND e.order_date >= :d28ago AND e.order_date < :today) AS empty_stops
                FROM agg a JOIN cand c ON c.customer_id = a.customer_id
                WHERE a.earlier_days >= 2
                  AND NOT EXISTS (SELECT 1 FROM customer_delivery_pauses p WHERE p.customer_id = a.customer_id
                                    AND p.pause_start <= :today AND (p.pause_end IS NULL OR p.pause_end >= :today))",
            'hit' => static function (array $r, array $ctx): ?array {
                $cid = (int)$r['customer_id'];
                return [
                    'subject' => 'customer:' . $cid,
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'last_day' => (string)$r['last_order_date'],
                        'days_silent' => bakery_watcher_num($r['days_silent']),
                        'earlier_pieces' => bakery_watcher_num($r['earlier_units']),
                        'earlier_dollars' => bakery_watcher_money(round((float)$r['earlier_dollars'])),
                        'earlier_days' => bakery_watcher_num($r['earlier_days']),
                        'route_days' => bakery_watcher_num($r['route_days']),
                        'empty_stops' => bakery_watcher_num($r['empty_stops']),
                    ],
                    'link' => 'customer_record.php?customer_id=' . $cid,
                    'score' => (float)$r['earlier_dollars'] + 50 * (int)$r['empty_stops'],
                ];
            },
            'limit' => 10,
        ],

        'orders_empty_routed_stop' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'daily_order_assignments', 'customers', 'standing_routes',
                'standing_orders', 'drivers'],
            // A standing route day that never produces bread: routed 3+ times in 6
            // weeks, 0 pieces every time, and no standing order that weekday. Stores
            // that stopped ordering altogether (no bread in 2 weeks) belong to
            // orders_customer_stopped, so they are left out here. The date-level
            // routed-zero count is already on Daily Run and Driver Assignment.
            'sql' => "
                WITH ord AS (
                  SELECT o.customer_id, o.order_date, WEEKDAY(o.order_date) + 1 AS dow,
                         EXISTS (SELECT 1 FROM daily_order_assignments a WHERE a.daily_order_id = o.id
                                   AND a.delivery_status <> 'cancelled') AS routed,
                         EXISTS (SELECT 1 FROM daily_order_items i WHERE i.daily_order_id = o.id AND i.quantity > 0
                                   AND COALESCE(i.is_store_credit, 0) = 0) AS has_bread
                  FROM daily_orders o
                  WHERE o.order_date >= :d42ago AND o.order_date < :today
                ),
                marked AS (
                  SELECT ord.*, MAX(CASE WHEN has_bread = 1 THEN order_date END) OVER (PARTITION BY customer_id) AS last_bread
                  FROM ord
                ),
                visits AS (
                  SELECT customer_id, dow, COUNT(*) AS routed_days, MAX(order_date) AS last_routed
                  FROM marked
                  WHERE routed = 1 AND last_bread >= :d14ago
                  GROUP BY customer_id, dow
                  HAVING COUNT(*) >= 3 AND SUM(has_bread) = 0
                )
                SELECT v.customer_id, cu.name AS store, v.dow, v.routed_days, v.last_routed,
                       MIN(sr.driver_id) AS driver_id, MIN(SUBSTRING_INDEX(TRIM(d.name), ' ', 1)) AS driver
                FROM visits v
                JOIN customers cu ON cu.id = v.customer_id AND cu.archived_at IS NULL AND cu.is_active = 1
                     AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                JOIN standing_routes sr ON sr.customer_id = v.customer_id
                     AND (sr.day_of_week = v.dow OR (v.dow = 7 AND sr.day_of_week = 0))
                JOIN drivers d ON d.id = sr.driver_id AND d.archived = 0
                WHERE NOT EXISTS (SELECT 1 FROM standing_orders s WHERE s.customer_id = v.customer_id AND s.quantity > 0
                                    AND (s.day_of_week = v.dow OR (v.dow = 7 AND s.day_of_week = 0)))
                GROUP BY v.customer_id, cu.name, v.dow, v.routed_days, v.last_routed",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'] . ':dow:' . (int)$r['dow'],
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'driver' => trim((string)$r['driver']),
                        'last_day' => (string)$r['last_routed'],
                        'routed' => bakery_watcher_num($r['routed_days']),
                    ],
                    'link' => 'standing_routes.php?driver_id=' . (int)$r['driver_id'],
                    'score' => (float)$r['routed_days'],
                ];
            },
            'limit' => 8,
        ],

        'orders_late_change' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['operational_events', 'customers', 'users'],
            // Same late rule as bakery_demand_change_is_late(): a change on D-1 or
            // later. Event types are the order-changing ones from
            // bakery_demand_change_event_types(). Shows any same-day change, a D-1
            // change that moves 10+ pieces, or a cleared/skipped order. Archive
            // retirements (reason customer_inactive) are cleanup made days ahead,
            // and bot-account edits belong to the system area.
            'sql' => "
                WITH bulk AS (
                  SELECT b.actor_user_id, b.operational_date
                  FROM operational_events b
                  WHERE b.event_type = 'daily_order_quantity_changed' AND b.operational_date BETWEEN :d7ago AND :tomorrow
                    AND b.actor_user_id IS NOT NULL
                  GROUP BY b.actor_user_id, b.operational_date
                  HAVING COUNT(DISTINCT b.customer_id) >= 10
                ),
                ev AS (
                  SELECT e.operational_date AS delivery_date, e.customer_id, e.event_type, e.occurred_at,
                         DATEDIFF(e.operational_date, DATE(e.occurred_at)) AS days_before,
                         CASE WHEN e.event_type = 'daily_order_item_added'
                              THEN COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.quantity')) AS SIGNED), 0)
                              ELSE COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.new_quantity')) AS SIGNED)
                                          - CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.old_quantity')) AS SIGNED), 0) END AS delta
                  FROM operational_events e
                  LEFT JOIN users u ON u.id = e.actor_user_id
                  WHERE e.operational_date BETWEEN :d7ago AND :tomorrow
                    AND e.event_type IN ('daily_order_quantity_changed', 'daily_order_item_added', 'daily_order_cleared',
                                         'daily_order_day_skipped', 'portal_daily_changed', 'portal_delivery_skipped',
                                         'portal_pause_created')
                    AND e.customer_id IS NOT NULL
                    AND COALESCE(u.is_bot, 0) = 0 AND COALESCE(e.actor_type, '') <> 'bot'
                    AND NOT (e.event_type = 'daily_order_cleared'
                             AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.reason')), '') = 'customer_inactive')
                    AND DATE(e.occurred_at) >= e.operational_date - INTERVAL 1 DAY
                    AND NOT EXISTS (SELECT 1 FROM bulk WHERE bulk.actor_user_id = e.actor_user_id
                                      AND bulk.operational_date = e.operational_date)
                )
                SELECT g.*,
                       (SELECT COUNT(DISTINCT e2.operational_date) FROM operational_events e2
                         WHERE e2.customer_id = g.customer_id AND e2.operational_date BETWEEN :d35ago AND :tomorrow
                           AND e2.event_type IN ('daily_order_quantity_changed', 'daily_order_item_added', 'portal_daily_changed')
                           AND COALESCE(e2.actor_type, '') <> 'bot'
                           AND DATE(e2.occurred_at) >= e2.operational_date - INTERVAL 1 DAY) AS late_days
                FROM (
                  SELECT ev.delivery_date, ev.customer_id, cu.name AS store,
                         MIN(ev.days_before) AS days_before, COUNT(*) AS changes,
                         SUM(ev.delta) AS net_units, SUM(ABS(ev.delta)) AS gross_units,
                         SUM(ev.event_type IN ('daily_order_cleared', 'daily_order_day_skipped', 'portal_delivery_skipped',
                                               'portal_pause_created')) AS clears,
                         DATE(MAX(ev.occurred_at)) AS changed_date
                  FROM ev
                  JOIN customers cu ON cu.id = ev.customer_id AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                  GROUP BY ev.delivery_date, ev.customer_id, cu.name
                  HAVING MIN(ev.days_before) <= 0 OR SUM(ABS(ev.delta)) >= 10
                    OR SUM(ev.event_type IN ('daily_order_cleared', 'daily_order_day_skipped', 'portal_delivery_skipped',
                                             'portal_pause_created')) > 0
                ) g",
            'hit' => static function (array $r, array $ctx) use ($signedNum): ?array {
                $cid = (int)$r['customer_id'];
                $sameDay = (int)$r['days_before'] <= 0;
                return [
                    'subject' => 'customer:' . $cid . ':' . $r['delivery_date'],
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'delivery_day' => (string)$r['delivery_date'],
                        'changed_day' => (string)$r['changed_date'],
                        'changes' => bakery_watcher_num($r['changes']),
                        'clears' => bakery_watcher_num($r['clears']),
                        'gross' => bakery_watcher_num($r['gross_units']),
                        'net' => $signedNum($r['net_units']),
                        'late_days' => bakery_watcher_num(max(1, (int)$r['late_days'])),
                    ],
                    'severity' => $sameDay || (int)$r['late_days'] >= 3 ? 2 : 1,
                    'link' => 'operational_timeline.php?context=customer&customer_id=' . $cid,
                    'score' => (float)$r['gross_units'] + ($sameDay ? 100 : 0) + 20 * (int)$r['clears'],
                ];
            },
            'limit' => 8,
        ],

        'orders_unusual_upcoming_order' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers'],
            // Upcoming orders (today to D+6) at least 1.5x or at most half the store's
            // average for that weekday over 5 weeks (3+ weeks seen, 40+ pieces off).
            // An order set to 0 is a deliberate skip, not a typo, and stores that
            // stopped belong to the quiet-store and standing-order notes, so only
            // orders with bread count. A low day counts only when the store gets no
            // bread the day before or after either (a moved delivery day). One note
            // per delivery date, so a holiday bump is one question, not eight.
            'sql' => "
                WITH per AS (
                  SELECT o.customer_id, o.order_date, WEEKDAY(o.order_date) AS wd, COALESCE(SUM(i.quantity), 0) AS units
                  FROM daily_orders o
                  JOIN customers cu ON cu.id = o.customer_id AND cu.archived_at IS NULL AND cu.is_active = 1
                       AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                  LEFT JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
                  WHERE o.order_date >= :d35ago AND o.order_date < :d7ahead
                  GROUP BY o.customer_id, o.order_date
                ),
                nb AS (
                  SELECT per.*, p.t,
                         LAG(order_date) OVER (PARTITION BY customer_id ORDER BY order_date) AS prev_date,
                         LAG(units) OVER (PARTITION BY customer_id ORDER BY order_date) AS prev_units,
                         LEAD(order_date) OVER (PARTITION BY customer_id ORDER BY order_date) AS next_date,
                         LEAD(units) OVER (PARTITION BY customer_id ORDER BY order_date) AS next_units
                  FROM per CROSS JOIN (SELECT CAST(:today AS DATE) AS t) p
                ),
                hist AS (
                  SELECT customer_id, wd, AVG(units) AS avg_units
                  FROM nb WHERE order_date < t AND units > 0
                  GROUP BY customer_id, wd
                  HAVING COUNT(*) >= 3
                ),
                flag AS (
                  SELECT n.customer_id, n.order_date, n.units, h.avg_units, n.units - h.avg_units AS diff
                  FROM nb n
                  JOIN hist h ON h.customer_id = n.customer_id AND h.wd = n.wd
                  WHERE n.order_date >= n.t AND n.units > 0
                    AND ABS(n.units - h.avg_units) >= 40
                    AND (n.units >= 1.5 * h.avg_units
                         OR (n.units <= 0.5 * h.avg_units
                             AND NOT (n.prev_date = n.order_date - INTERVAL 1 DAY AND n.prev_units > 0)
                             AND NOT (n.next_date = n.order_date + INTERVAL 1 DAY AND n.next_units > 0)))
                ),
                ranked AS (
                  SELECT f.*, COUNT(*) OVER (PARTITION BY f.order_date) AS flagged,
                         SUM(f.diff) OVER (PARTITION BY f.order_date) AS net_diff,
                         SUM(ABS(f.diff)) OVER (PARTITION BY f.order_date) AS abs_diff,
                         ROW_NUMBER() OVER (PARTITION BY f.order_date ORDER BY ABS(f.diff) DESC, f.customer_id) AS rk
                  FROM flag f
                )
                SELECT r.order_date, r.flagged, r.net_diff, r.abs_diff, r.customer_id, cu.name AS store, r.units, r.avg_units
                FROM ranked r JOIN customers cu ON cu.id = r.customer_id
                WHERE r.rk = 1",
            'hit' => static function (array $r, array $ctx) use ($signedNum): ?array {
                $date = (string)$r['order_date'];
                return [
                    'subject' => 'date:' . $date,
                    'params' => [
                        'order_day' => $date,
                        'flagged' => bakery_watcher_num($r['flagged']),
                        'net_diff' => $signedNum(round((float)$r['net_diff'])),
                        'store' => trim((string)$r['store']),
                        'units' => bakery_watcher_num($r['units']),
                        'usual' => bakery_watcher_num($r['avg_units']),
                    ],
                    'severity' => $date <= $ctx['params']['tomorrow'] && (float)$r['abs_diff'] >= 300 ? 3 : 2,
                    'link' => 'daily_orders.php?date=' . $date . '&view=visit',
                    'score' => (float)$r['abs_diff'],
                ];
            },
            'limit' => 7,
        ],

        'orders_product_few_customers' => [
            'kind' => 'idea',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'products'],
            // Products worth $250+ in 28 days (stored line totals, paid lines only)
            // that only one or two stores buy, on 3+ store-days.
            'sql' => "
                WITH pl AS (
                  SELECT i.product_id, o.customer_id, SUM(i.quantity) AS units, SUM(i.line_total) AS dollars,
                         COUNT(DISTINCT o.order_date) AS days
                  FROM daily_orders o
                  JOIN daily_order_items i ON i.daily_order_id = o.id AND i.quantity > 0
                       AND COALESCE(i.is_store_credit, 0) = 0 AND COALESCE(i.is_no_charge, 0) = 0
                  JOIN customers cu ON cu.id = o.customer_id AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                  WHERE o.order_date >= :d28ago AND o.order_date < :today
                  GROUP BY i.product_id, o.customer_id
                ),
                pp AS (
                  SELECT pl.*, COUNT(*) OVER (PARTITION BY product_id) AS buyers,
                         SUM(units) OVER (PARTITION BY product_id) AS p_units,
                         SUM(dollars) OVER (PARTITION BY product_id) AS p_dollars,
                         SUM(days) OVER (PARTITION BY product_id) AS p_days,
                         ROW_NUMBER() OVER (PARTITION BY product_id ORDER BY dollars DESC, units DESC, customer_id) AS rk
                  FROM pl
                )
                SELECT pp.product_id, p.name AS product, pp.buyers, pp.p_units, pp.p_dollars,
                       pp.customer_id AS top_customer_id, cu.name AS top_store, pp.dollars / pp.p_dollars AS top_share
                FROM pp
                JOIN products p ON p.id = pp.product_id
                JOIN customers cu ON cu.id = pp.customer_id
                WHERE pp.rk = 1 AND pp.buyers <= 2 AND pp.p_dollars >= 250 AND pp.p_days >= 3",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'product:' . (int)$r['product_id'],
                    'params' => [
                        'product' => trim((string)$r['product']),
                        'buyers' => bakery_watcher_num($r['buyers']),
                        'pieces' => bakery_watcher_num($r['p_units']),
                        'dollars' => bakery_watcher_money(round((float)$r['p_dollars'])),
                        'top_store' => trim((string)$r['top_store']),
                        'top_share' => bakery_watcher_pct($r['top_share']),
                    ],
                    'link' => 'customer_record.php?customer_id=' . (int)$r['top_customer_id'],
                    'score' => (float)$r['p_dollars'],
                ];
            },
            'limit' => 6,
        ],

        'orders_door_filled_offday' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'standing_orders'],
            // Delivered orders whose every line was created on the delivery day
            // (added on the day, at the door or in a morning bulk entry), 3+ times in
            // 6 weeks on a weekday with no standing order, latest within 2 weeks.
            'sql' => "
                WITH door AS (
                  SELECT o.id, o.customer_id, o.order_date, WEEKDAY(o.order_date) + 1 AS dow,
                         SUM(COALESCE(i.delivered_quantity, i.quantity)) AS pieces, SUM(i.line_total) AS dollars
                  FROM daily_orders o
                  JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
                  WHERE o.order_date >= :d42ago AND o.order_date < :today
                    AND o.status IN ('delivered', 'invoiced')
                  GROUP BY o.id, o.customer_id, o.order_date
                  HAVING MIN(DATE(i.created_at)) >= o.order_date AND SUM(COALESCE(i.delivered_quantity, i.quantity)) > 0
                )
                SELECT d.customer_id, cu.name AS store, d.dow, COUNT(*) AS visits,
                       AVG(d.pieces) AS avg_pieces, AVG(d.dollars) AS avg_dollars, MAX(d.order_date) AS last_visit
                FROM door d
                JOIN customers cu ON cu.id = d.customer_id AND cu.archived_at IS NULL AND cu.is_active = 1
                     AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                WHERE NOT EXISTS (SELECT 1 FROM standing_orders s WHERE s.customer_id = d.customer_id AND s.quantity > 0
                                    AND (s.day_of_week = d.dow OR (d.dow = 7 AND s.day_of_week = 0)))
                GROUP BY d.customer_id, cu.name, d.dow
                HAVING COUNT(*) >= 3 AND MAX(d.order_date) >= :d14ago",
            'hit' => static function (array $r, array $ctx): ?array {
                $cid = (int)$r['customer_id'];
                return [
                    'subject' => 'customer:' . $cid . ':dow:' . (int)$r['dow'],
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'visits' => bakery_watcher_num($r['visits']),
                        'last_day' => (string)$r['last_visit'],
                        'avg_pieces' => bakery_watcher_num($r['avg_pieces']),
                        'avg_dollars' => bakery_watcher_money(round((float)$r['avg_dollars'])),
                    ],
                    'link' => 'standing_orders_manager.php?customer_id=' . $cid,
                    'score' => (float)$r['visits'] * (float)$r['avg_pieces'],
                ];
            },
            'limit' => 8,
        ],

        'orders_request_unanswered' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['customer_change_requests', 'customer_delivery_issues', 'delivery_recovery_cases', 'special_orders',
                'daily_orders', 'daily_order_items', 'customers'],
            // One note per store that is waiting on the bakery for more than a day:
            // change requests and delivery problems still open after 1-45 days,
            // failed deliveries from the last week the store was never called about,
            // and special orders for the last week through tomorrow still not booked.
            // Older leftovers are records nobody closed, not a store still waiting
            // (the October failed-delivery cases belong to stores ordering every week).
            'sql' => "
                WITH items AS (
                  SELECT 'request' AS kind, r.id AS ref_id, r.customer_id, r.created_at, NULL AS for_date
                  FROM customer_change_requests r
                  WHERE r.status = 'pending' AND r.created_at < NOW() - INTERVAL 1 DAY
                    AND r.created_at >= NOW() - INTERVAL 45 DAY
                  UNION ALL
                  SELECT 'issue', i.id, i.customer_id, i.created_at, NULL
                  FROM customer_delivery_issues i
                  WHERE i.status IN ('submitted', 'under_review') AND i.created_at < NOW() - INTERVAL 1 DAY
                    AND i.created_at >= NOW() - INTERVAL 45 DAY
                  UNION ALL
                  SELECT 'recovery', rc.id, o.customer_id, rc.created_at, rc.delivery_date
                  FROM delivery_recovery_cases rc
                  JOIN daily_orders o ON o.id = rc.daily_order_id
                  WHERE rc.workflow_state IN ('open', 'acknowledged', 'retry_scheduled', 'reassigned')
                    AND rc.customer_communication_status = 'pending'
                    AND rc.created_at < NOW() - INTERVAL 1 DAY
                    AND rc.created_at >= NOW() - INTERVAL 7 DAY
                  UNION ALL
                  SELECT 'special', s.id, s.customer_id, s.created_at, s.delivery_date
                  FROM special_orders s
                  WHERE s.status = 'open' AND s.daily_order_id IS NULL AND s.delivery_date BETWEEN :d7ago AND :tomorrow
                )
                SELECT it.customer_id, cu.name AS store,
                       SUM(it.kind = 'request') AS requests, SUM(it.kind = 'issue') AS issues,
                       SUM(it.kind = 'recovery') AS failed, SUM(it.kind = 'special') AS specials,
                       SUM(it.kind = 'special' AND it.for_date >= :today) AS specials_soon, COUNT(*) AS open_items,
                       DATE(MIN(it.created_at)) AS oldest_date, DATEDIFF(:today, DATE(MIN(it.created_at))) AS days_waiting,
                       MIN(CASE WHEN it.kind = 'request' THEN it.ref_id END) AS request_id,
                       MIN(CASE WHEN it.kind = 'issue' THEN it.ref_id END) AS issue_id,
                       MIN(CASE WHEN it.kind = 'recovery' THEN it.for_date END) AS recovery_date,
                       MIN(CASE WHEN it.kind = 'special' THEN it.for_date END) AS special_date,
                       (SELECT SUM(i.line_total) FROM daily_orders d
                          JOIN daily_order_items i ON i.daily_order_id = d.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
                         WHERE d.customer_id = it.customer_id AND d.order_date >= :d28ago AND d.order_date < :today) AS dollars_28d
                FROM items it
                JOIN customers cu ON cu.id = it.customer_id AND cu.archived_at IS NULL
                     AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                GROUP BY it.customer_id, cu.name",
            'hit' => static function (array $r, array $ctx): ?array {
                $cid = (int)$r['customer_id'];
                if ((int)$r['issue_id'] > 0) {
                    $link = 'service_issues.php?id=' . (int)$r['issue_id'];
                } elseif ((int)$r['request_id'] > 0) {
                    $link = 'service_issues.php?view=requests&request_id=' . (int)$r['request_id'];
                } elseif (!empty($r['recovery_date'])) {
                    $link = 'manager.php?date=' . $r['recovery_date'];
                } else {
                    $link = 'special_orders.php?customer_id=' . $cid . '&date=' . $r['special_date'];
                }
                return [
                    'subject' => 'customer:' . $cid,
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'open_items' => bakery_watcher_num($r['open_items']),
                        'days' => bakery_watcher_num($r['days_waiting']),
                        'since_day' => (string)$r['oldest_date'],
                        'requests' => bakery_watcher_num($r['requests']),
                        'issues' => bakery_watcher_num($r['issues']),
                        'failed' => bakery_watcher_num($r['failed']),
                        'specials' => bakery_watcher_num($r['specials']),
                        'dollars' => bakery_watcher_money(round((float)$r['dollars_28d'])),
                    ],
                    'severity' => (int)$r['specials_soon'] > 0 ? 3 : 2,
                    'link' => $link,
                    'score' => (float)$r['dollars_28d'] + (float)$r['days_waiting'],
                ];
            },
            'limit' => 10,
        ],

        'orders_holiday_ahead' => [
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers'],
            // For each holiday from tomorrow to D+7 (Planning Console list) whose
            // orders are built: compare with the same weekday in up to 4 earlier
            // non-holiday weeks. Ask only when the holiday looks within 10% of a
            // usual day, i.e. nobody has adjusted it yet. The bakery stays open.
            'run' => static function (PDO $db, array $ctx) use ($holidaySql): array {
                require_once __DIR__ . '/planning_console_config.php';
                $tz = bakery_watcher_timezone();
                $from = new DateTimeImmutable($ctx['params']['tomorrow'], $tz);
                $hits = [];
                for ($i = 0; $i < 7; $i++) {
                    $day = $from->modify('+' . $i . ' days');
                    $ymd = $day->format('Y-m-d');
                    if (!bakery_planning_is_holiday($ymd)) {
                        continue;
                    }
                    $dates = ["'" . $ymd . "'"];
                    for ($k = 1; $k <= 6 && count($dates) < 5; $k++) {
                        $prior = $day->modify('-' . (7 * $k) . ' days')->format('Y-m-d');
                        if (!bakery_planning_is_holiday($prior)) {
                            $dates[] = "'" . $prior . "'";
                        }
                    }
                    $sql = str_replace('{DATES}', implode(', ', $dates), $holidaySql);
                    $rows = bakery_watcher_orders_run($db, $ctx, $sql, static function (array $r) use ($ymd): ?array {
                        $units = (float)$r['units'];
                        $usual = (float)$r['usual_units'];
                        if ((int)$r['stores'] <= 0 || (int)$r['weeks_seen'] < 2 || $usual <= 0
                            || abs($units / $usual - 1) > 0.10) {
                            return null;
                        }
                        return [
                            'subject' => 'holiday:' . $ymd,
                            'params' => [
                                'holiday_day' => $ymd,
                                'booked_stores' => bakery_watcher_num($r['stores']),
                                'pieces' => bakery_watcher_num($units),
                                'dollars' => bakery_watcher_money(round((float)$r['dollars'])),
                                'usual_pieces' => bakery_watcher_num($usual),
                                'usual_stores' => bakery_watcher_num($r['usual_stores']),
                            ],
                            'link' => 'daily_orders.php?date=' . $ymd,
                            'score' => $units,
                        ];
                    }, ['holiday' => $ymd]);
                    $hits = array_merge($hits, $rows);
                }
                return $hits;
            },
            'limit' => 3,
        ],

        'orders_weekday_shift' => [
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers'],
            // Stores with bread per weekday over 8 weeks (holidays and recording-gap
            // days left out). Finds the step: the latest 2-4 weeks of that weekday
            // sit at one level, the weeks before at another, 25%+ and 5+ stores
            // apart. The note names the first date at the new level. Quiet when the
            // other weekdays moved 25%+ over the same weeks (a gap or a recovery).
            'run' => static function (PDO $db, array $ctx) use ($shiftSql, $signedPct): array {
                require_once __DIR__ . '/planning_console_config.php';
                $stmtRows = bakery_watcher_orders_run($db, $ctx, $shiftSql, static function (array $r): ?array {
                    return bakery_planning_is_holiday((string)$r['order_date']) ? null : $r;
                });
                return bakery_watcher_orders_weekday_steps($stmtRows, $signedPct);
            },
            'limit' => 7,
        ],

        'orders_horizon_gap' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['standing_orders', 'customers', 'daily_orders', 'customer_delivery_skips',
                'customer_delivery_pauses', 'standing_order_pauses'],
            // Today to D+3: stores with a standing order that weekday but no dated
            // order, no skip and no pause (the generator's own exclusions). The
            // builder runs through D+6 each morning, so this fires only after missed
            // builds or a standing order added since the last build.
            'sql' => "
                WITH RECURSIVE days AS (
                  SELECT CAST(:today AS DATE) AS d, 0 AS n
                  UNION ALL SELECT d + INTERVAL 1 DAY, n + 1 FROM days WHERE n < 3
                ),
                expected AS (
                  SELECT dy.d, s.customer_id, SUM(s.quantity) AS standing_units
                  FROM days dy
                  JOIN standing_orders s ON (s.day_of_week = WEEKDAY(dy.d) + 1 OR (WEEKDAY(dy.d) = 6 AND s.day_of_week = 0))
                  JOIN customers cu ON cu.id = s.customer_id AND cu.is_active = 1 AND cu.archived_at IS NULL
                       AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                  WHERE s.quantity > 0
                  GROUP BY dy.d, s.customer_id
                ),
                missing AS (
                  SELECT e.* FROM expected e
                  WHERE NOT EXISTS (SELECT 1 FROM daily_orders o WHERE o.customer_id = e.customer_id AND o.order_date = e.d)
                    AND NOT EXISTS (SELECT 1 FROM customer_delivery_skips k WHERE k.customer_id = e.customer_id AND k.skip_date = e.d)
                    AND NOT EXISTS (SELECT 1 FROM customer_delivery_pauses p WHERE p.customer_id = e.customer_id
                                      AND e.d >= p.pause_start AND (p.pause_end IS NULL OR e.d <= p.pause_end))
                    AND NOT EXISTS (SELECT 1 FROM standing_order_pauses sp WHERE sp.customer_id = e.customer_id
                                      AND e.d BETWEEN sp.week_start AND sp.week_start + INTERVAL 6 DAY)
                )
                SELECT g.*,
                       (SELECT COUNT(*) FROM daily_orders o2 WHERE o2.order_date = g.delivery_date) AS built
                FROM (
                  SELECT m.d AS delivery_date, COUNT(*) AS missing, SUM(m.standing_units) AS pieces,
                         MIN(TRIM(cu.name)) AS sample_store
                  FROM missing m JOIN customers cu ON cu.id = m.customer_id
                  GROUP BY m.d
                ) g",
            'hit' => static function (array $r, array $ctx): ?array {
                $date = (string)$r['delivery_date'];
                $soon = $date <= $ctx['params']['tomorrow'];
                return [
                    'subject' => 'date:' . $date,
                    'params' => [
                        'delivery_day' => $date,
                        'missing' => bakery_watcher_num($r['missing']),
                        'pieces' => bakery_watcher_num($r['pieces']),
                        'sample_store' => (string)$r['sample_store'],
                        'built' => bakery_watcher_num($r['built']),
                    ],
                    'severity' => $soon || (int)$r['missing'] > 10 ? 3 : 2,
                    'link' => 'daily_orders.php?date=' . $date,
                    'score' => (float)$r['pieces'] + ($soon ? 100000 : 0),
                ];
            },
            'limit' => 4,
        ],

        'orders_standing_day_without_route' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['standing_orders', 'standing_routes', 'customers', 'daily_orders', 'daily_order_items',
                'daily_order_assignments'],
            // Weekdays with 10+ standing pieces but no standing route, where the
            // last 4 weeks hold 2+ dated orders that weekday (a new store gets two
            // weeks first) and none went on a route or was delivered. The builder makes these orders every week, so their pieces
            // sit in the bake plan. One question per store, asked weekly.
            'sql' => "
                WITH st AS (
                  SELECT s.customer_id, CASE WHEN s.day_of_week = 0 THEN 7 ELSE s.day_of_week END AS dow, SUM(s.quantity) AS standing_units
                  FROM standing_orders s
                  JOIN customers cu ON cu.id = s.customer_id AND cu.is_active = 1 AND cu.archived_at IS NULL
                       AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                  WHERE s.quantity > 0
                  GROUP BY s.customer_id, CASE WHEN s.day_of_week = 0 THEN 7 ELSE s.day_of_week END
                  HAVING SUM(s.quantity) >= 10
                ),
                ord AS (
                  SELECT o.id, o.customer_id, WEEKDAY(o.order_date) + 1 AS dow, o.status,
                         EXISTS (SELECT 1 FROM daily_order_assignments a WHERE a.daily_order_id = o.id
                                   AND a.delivery_status <> 'cancelled') AS routed,
                         (SELECT SUM(i.line_total) FROM daily_order_items i WHERE i.daily_order_id = o.id
                            AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0) AS dollars
                  FROM daily_orders o
                  WHERE o.order_date >= :d28ago AND o.order_date < :today
                ),
                hist AS (
                  SELECT customer_id, dow, COUNT(*) AS dated_days, SUM(routed) AS routed_days,
                         SUM(status IN ('delivered', 'invoiced')) AS delivered_days, SUM(COALESCE(dollars, 0)) AS dollars
                  FROM ord GROUP BY customer_id, dow
                ),
                gap AS (
                  SELECT st.customer_id, st.dow, st.standing_units, COALESCE(h.dated_days, 0) AS dated_days,
                         COALESCE(h.dollars, 0) AS dollars
                  FROM st
                  JOIN hist h ON h.customer_id = st.customer_id AND h.dow = st.dow
                  WHERE NOT EXISTS (SELECT 1 FROM standing_routes sr WHERE sr.customer_id = st.customer_id
                                      AND (sr.day_of_week = st.dow OR (st.dow = 7 AND sr.day_of_week = 0)))
                    AND h.dated_days >= 2 AND h.routed_days = 0 AND h.delivered_days = 0
                )
                SELECT g.customer_id, cu.name AS store, COUNT(*) AS days, SUM(g.standing_units) AS pieces_week,
                       SUM(g.dated_days) AS orders_made, SUM(g.dollars) AS dollars
                FROM gap g JOIN customers cu ON cu.id = g.customer_id
                GROUP BY g.customer_id, cu.name",
            'hit' => static function (array $r, array $ctx): ?array {
                $cid = (int)$r['customer_id'];
                return [
                    'subject' => 'customer:' . $cid,
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'days' => bakery_watcher_num($r['days']),
                        'pieces_week' => bakery_watcher_num($r['pieces_week']),
                        'orders_made' => bakery_watcher_num($r['orders_made']),
                        'dollars' => bakery_watcher_money(round((float)$r['dollars'])),
                    ],
                    'link' => 'standing_orders_manager.php?customer_id=' . $cid,
                    'score' => (float)$r['pieces_week'],
                ];
            },
            'limit' => 6,
        ],

        'orders_standing_out_of_date' => [
            'kind' => 'improvement',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['standing_orders', 'daily_orders', 'daily_order_items', 'customers'],
            // The last 3 dated orders on a weekday (holidays left out) are all 25%+
            // and 20+ pieces off the standing order, in the same direction, and all
            // 3 were edited after they were built (an order left as the builder made
            // it means the standing order itself changed since, not a hand fix: the
            // case of one store's empty December orders). Dated beats standing,
            // so every new week starts from the wrong number until the standing
            // order is fixed. Clears itself once it is.
            'run' => static function (PDO $db, array $ctx) use ($staleSql, $staleHit): array {
                $sql = str_replace('{HOLIDAYS}',
                    bakery_watcher_orders_holiday_sql($ctx['params']['d28ago'], $ctx['params']['today']), $staleSql);
                return bakery_watcher_orders_run($db, $ctx, $sql, $staleHit);
            },
            'limit' => 8,
        ],

        'orders_bulk_change' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['operational_events', 'users'],
            // One staff login changed 10+ stores' quantities for the same upcoming
            // delivery date on one day, within the last 3 days. Bot-account edits are left to
            // the system area.
            'sql' => "
                SELECT e.actor_user_id, e.operational_date AS delivery_date,
                       MIN(SUBSTRING_INDEX(TRIM(COALESCE(NULLIF(TRIM(u.display_name), ''), '?')), ' ', 1)) AS who,
                       COUNT(*) AS line_changes, COUNT(DISTINCT e.customer_id) AS stores,
                       SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.new_quantity')) AS SIGNED)
                         - CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.old_quantity')) AS SIGNED)) AS net_pieces,
                       SUM(ABS(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.new_quantity')) AS SIGNED)
                         - CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.old_quantity')) AS SIGNED))) AS moved_pieces,
                       SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.new_quantity')) AS SIGNED) = 0) AS lines_to_zero,
                       MIN(e.occurred_at) AS first_at, MAX(e.occurred_at) AS last_at
                FROM operational_events e
                JOIN users u ON u.id = e.actor_user_id AND COALESCE(u.is_bot, 0) = 0
                WHERE e.event_type = 'daily_order_quantity_changed'
                  AND e.occurred_at >= NOW() - INTERVAL 3 DAY
                  AND e.operational_date >= :today
                  AND COALESCE(e.actor_type, '') <> 'bot'
                GROUP BY e.actor_user_id, e.operational_date, DATE(e.occurred_at)
                HAVING COUNT(DISTINCT e.customer_id) >= 10",
            'hit' => static function (array $r, array $ctx) use ($signedNum): ?array {
                $date = (string)$r['delivery_date'];
                $first = (string)$r['first_at'];
                $last = (string)$r['last_at'];
                return [
                    'subject' => 'user:' . (int)$r['actor_user_id'] . ':' . $date . ':' . substr($last, 0, 10),
                    'params' => [
                        'who' => (string)$r['who'],
                        'delivery_day' => $date,
                        'changed_day' => substr($last, 0, 10),
                        'from_time' => substr($first, 11, 5),
                        'to_time' => substr($last, 11, 5),
                        'lines' => bakery_watcher_num($r['line_changes']),
                        'stores' => bakery_watcher_num($r['stores']),
                        'moved' => bakery_watcher_num($r['moved_pieces']),
                        'net' => $signedNum($r['net_pieces']),
                        'zeroed' => bakery_watcher_num($r['lines_to_zero']),
                    ],
                    'link' => 'pack_list.php?date=' . $date,
                    'score' => (float)$r['moved_pieces'],
                ];
            },
            'limit' => 5,
        ],

        'orders_activity_changes' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['operational_events', 'users'],
            // Order changes recorded today, split by who made them. After the cut-off
            // means on D-1 or the delivery day (archive retirements left out).
            'sql' => "
                SELECT COUNT(*) AS changes, COUNT(DISTINCT e.customer_id) AS stores,
                       SUM(CASE WHEN COALESCE(u.is_bot, 0) = 1 OR e.actor_type = 'bot' THEN 1 ELSE 0 END) AS by_bot,
                       SUM(CASE WHEN COALESCE(u.is_bot, 0) = 0 AND COALESCE(e.actor_type, '') <> 'bot'
                                 AND (e.actor_type = 'customer' OR e.event_type LIKE 'portal%') THEN 1 ELSE 0 END) AS by_store,
                       SUM(CASE WHEN COALESCE(u.is_bot, 0) = 0 AND COALESCE(e.actor_type, '') NOT IN ('bot', 'customer', 'system')
                                 AND e.event_type NOT LIKE 'portal%' AND COALESCE(e.actor_role, '') <> 'cron' THEN 1 ELSE 0 END) AS by_staff,
                       SUM(CASE WHEN e.operational_date IS NOT NULL AND e.operational_date <= DATE(e.occurred_at) + INTERVAL 1 DAY
                                 AND NOT (e.event_type = 'daily_order_cleared'
                                          AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.reason')), '') = 'customer_inactive')
                                THEN 1 ELSE 0 END) AS after_cutoff
                FROM operational_events e
                LEFT JOIN users u ON u.id = e.actor_user_id
                WHERE e.occurred_at >= TIMESTAMP(:today)
                  AND e.event_type IN ('daily_order_quantity_changed', 'daily_order_item_added', 'daily_order_cleared',
                                       'daily_order_day_skipped', 'daily_order_day_unskipped', 'portal_daily_changed',
                                       'portal_standing_changed', 'portal_delivery_skipped', 'portal_delivery_unskipped',
                                       'portal_pause_created', 'portal_pause_removed', 'portal_change_requested',
                                       'standing_order_restored')
                HAVING COUNT(*) > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                $today = $ctx['params']['today'];
                return [
                    'subject' => 'day:' . $today,
                    'params' => [
                        'changes' => bakery_watcher_num($r['changes']),
                        'stores' => bakery_watcher_num($r['stores']),
                        'by_staff' => bakery_watcher_num($r['by_staff']),
                        'by_store' => bakery_watcher_num($r['by_store']),
                        'by_bot' => bakery_watcher_num($r['by_bot']),
                        'after_cutoff' => bakery_watcher_num($r['after_cutoff']),
                    ],
                    'link' => 'operational_timeline.php?date_from=' . $today . '&date_until=' . $today,
                    'score' => (float)$r['changes'],
                ];
            },
            'limit' => 1,
        ],

        'orders_activity_book' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'products', 'dough_types',
                'daily_order_assignments'],
            // Today's and tomorrow's book from stored line totals, split into Pan
            // Dulce (line 2), Sour Flour (line 1) and the rest, with how much sits
            // on orders no driver has (they inflate the bake plan).
            'sql' => "
                WITH ord AS (
                  SELECT o.id, o.order_date, o.status,
                         SUM(i.quantity) AS units,
                         SUM(CASE WHEN dt.product_line_id = 2 THEN i.quantity ELSE 0 END) AS pan_dulce,
                         SUM(CASE WHEN dt.product_line_id = 1 THEN i.quantity ELSE 0 END) AS sour_flour,
                         SUM(i.line_total) AS dollars,
                         EXISTS (SELECT 1 FROM daily_order_assignments a WHERE a.daily_order_id = o.id
                                   AND a.delivery_status <> 'cancelled') AS routed
                  FROM daily_orders o
                  JOIN customers cu ON cu.id = o.customer_id AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                  JOIN daily_order_items i ON i.daily_order_id = o.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
                  JOIN products p ON p.id = i.product_id
                  LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
                  WHERE o.order_date BETWEEN :today AND :tomorrow
                  GROUP BY o.id, o.order_date, o.status
                )
                SELECT order_date, COUNT(*) AS stores, SUM(units) AS units, SUM(pan_dulce) AS pan_dulce,
                       SUM(sour_flour) AS sour_flour, SUM(units) - SUM(pan_dulce) - SUM(sour_flour) AS other_units,
                       SUM(dollars) AS dollars, SUM(status IN ('delivered', 'invoiced')) AS delivered,
                       SUM(CASE WHEN routed = 0 THEN units ELSE 0 END) AS unrouted_units, SUM(routed = 0) AS unrouted_orders
                FROM ord
                GROUP BY order_date",
            'hit' => static function (array $r, array $ctx): ?array {
                $date = (string)$r['order_date'];
                return [
                    'subject' => 'day:' . $ctx['params']['today'] . ':' . $date,
                    'params' => [
                        'order_day' => $date,
                        'stores' => bakery_watcher_num($r['stores']),
                        'pieces' => bakery_watcher_num($r['units']),
                        'dollars' => bakery_watcher_money(round((float)$r['dollars'])),
                        'pan_dulce' => bakery_watcher_num($r['pan_dulce']),
                        'sour_flour' => bakery_watcher_num($r['sour_flour']),
                        'other' => bakery_watcher_num($r['other_units']),
                        'delivered' => bakery_watcher_num($r['delivered']),
                        'unrouted_pieces' => bakery_watcher_num($r['unrouted_units']),
                        'unrouted_orders' => bakery_watcher_num($r['unrouted_orders']),
                    ],
                    'link' => 'daily_orders.php?date=' . $date,
                    'score' => $date === $ctx['params']['today'] ? 2 : 1,
                ];
            },
            'limit' => 2,
        ],
    ];
}
