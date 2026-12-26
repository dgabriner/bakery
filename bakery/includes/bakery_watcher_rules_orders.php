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
 * never count store-credit lines, money comes from the lines' stored prices
 * (never the live catalog), a dated order beats the standing order, holidays are not
 * closed days, and D-1 is a soft cut-off (a label, not an error).
 *
 * Shared definitions come from bakery_watcher_facts.php:
 *   - "routed" today and ahead means a working driver holds the stop
 *     (routed_working / needs_driver); a stop left on an archived driver
 *     still needs a driver (GW-2, GW-3);
 *   - look-backs ask whether the order was on a driver's list at the time
 *     (assigned_ever), whatever happened to that driver since;
 *   - delivered is any of the three signals (status, confirmation time,
 *     assignment);
 *   - "Pendiente de ayer" carry copies (Nov to mid-Dec) are left out of every
 *     look-back, because they repeat an earlier order;
 *   - a skipped or paused store (skip, date-range pause, paused week) did not
 *     want bread that day, so those days are not counted as empty or changed.
 *
 * Order value is quantity x the line's stored unit price (never the live
 * catalog). It is not line_total: closeout rewrites line_total to delivered x
 * price, so a sum of line_total mixes ordered and billed value. Order value
 * is an upper bound: stores keep about 70-80% of what they order and the bill
 * is usually lower. No rule here treats ordered but undelivered pieces as
 * baked or wasted.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/bakery_watcher_facts.php';

/** The 2026-10-29 to 11-16 recording gap: orders were not fully entered, so baselines skip it. */
const BAKERY_WATCHER_ORDERS_GAP_FROM = '2026-10-29';
const BAKERY_WATCHER_ORDERS_GAP_TO = '2026-11-16';

/** True for a Y-m-d inside the recording gap. */
function bakery_watcher_orders_in_gap(string $ymd): bool
{
    return $ymd >= BAKERY_WATCHER_ORDERS_GAP_FROM && $ymd <= BAKERY_WATCHER_ORDERS_GAP_TO;
}

/**
 * Holiday dates between two Y-m-d dates (inclusive), from the Planning
 * Console list, as a quoted SQL list. With $withGap the recording-gap days
 * are added too, for baselines. Never empty, so "NOT IN (...)" stays valid.
 */
function bakery_watcher_orders_holiday_sql(string $from, string $to, bool $withGap = false): string
{
    require_once __DIR__ . '/planning_console_config.php';
    $dates = [];
    for ($y = (int)substr($from, 0, 4); $y <= (int)substr($to, 0, 4); $y++) {
        foreach (array_keys(bakery_planning_holidays($y)) as $d) {
            if ($d >= $from && $d <= $to && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $dates[$d] = "'" . $d . "'";
            }
        }
    }
    if ($withGap && $from <= BAKERY_WATCHER_ORDERS_GAP_TO && $to >= BAKERY_WATCHER_ORDERS_GAP_FROM) {
        $tz = bakery_watcher_timezone();
        $day = new DateTimeImmutable(max($from, BAKERY_WATCHER_ORDERS_GAP_FROM), $tz);
        $last = min($to, BAKERY_WATCHER_ORDERS_GAP_TO);
        while ($day->format('Y-m-d') <= $last) {
            $dates[$day->format('Y-m-d')] = "'" . $day->format('Y-m-d') . "'";
            $day = $day->modify('+1 day');
        }
    }
    ksort($dates);
    return $dates === [] ? "'1900-01-01'" : implode(', ', $dates);
}

/**
 * Run one SELECT with the pass's date parameters (plus $extra) and turn each
 * row into a hit with $hit. Used by rules that need a PHP-built date list or a
 * source check first. Errors are never caught here: the engine must see them.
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
 * Stop a rule when the data it reads went silent: $sql returns one row with
 * `recent` (rows in the rule's own period) and `older` (rows in the period
 * just before). Rows before and none now means the source stopped being
 * written (a broken build, logging or closeout), not that the condition is
 * gone, so the rule throws "no source data" and the engine keeps its notes.
 * A source with no rows in either period (a new or empty database) passes.
 */
function bakery_watcher_orders_require_source(PDO $db, array $ctx, string $label, string $sql): void
{
    [$positional, $values] = bakery_watcher_positional_sql($sql, $ctx['params']);
    $stmt = $db->prepare($positional);
    $stmt->execute($values);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    if ((int)($row['recent'] ?? 0) === 0 && (int)($row['older'] ?? 0) > 0) {
        throw new RuntimeException('no source data: ' . $label);
    }
}

/**
 * Give an SQL rule a source check. The rule keeps its 'sql' (so the read-only
 * and MySQL checks still see it) and gets a 'run' that checks the source,
 * then runs that same SQL through its 'hit'.
 *
 * @param array<string, mixed> $rule
 * @return array<string, mixed>
 */
function bakery_watcher_orders_guarded(array $rule, string $label, string $sourceSql): array
{
    $sql = (string)$rule['sql'];
    $hit = $rule['hit'];
    $rule['run'] = static function (PDO $db, array $ctx) use ($sql, $hit, $label, $sourceSql): array {
        bakery_watcher_orders_require_source($db, $ctx, $label, $sourceSql);
        return bakery_watcher_orders_run($db, $ctx, $sql, $hit);
    };
    return $rule;
}

/**
 * The last $count clean days before $today, newest first: not a Planning
 * Console holiday and not in the recording gap. Gap and holiday days are
 * skipped, not counted, so 42 clean days are always six full weeks of data.
 *
 * @return list<string> Y-m-d
 */
function bakery_watcher_orders_clean_days(string $today, int $count): array
{
    require_once __DIR__ . '/planning_console_config.php';
    $day = new DateTimeImmutable($today, bakery_watcher_timezone());
    $out = [];
    for ($guard = 0; count($out) < $count && $guard < 400; $guard++) {
        $day = $day->modify('-1 day');
        $ymd = $day->format('Y-m-d');
        if (!bakery_watcher_orders_in_gap($ymd) && !bakery_planning_is_holiday($ymd)) {
            $out[] = $ymd;
        }
    }
    return $out;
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

    // Shared fragments (pure SQL strings, see bakery_watcher_facts.php).
    $realCu = bakery_watcher_sql_real_customer('cu');
    $notCarryO = bakery_watcher_sql_not_carry('o');
    $absentO = bakery_watcher_sql_customer_absent('o.customer_id', 'o.order_date');
    $positiveO = bakery_watcher_sql_has_positive_qty('o');
    $deliveredO = bakery_watcher_sql_delivered('o');
    // The same test as $notCarryO (bakery_watcher_sql_not_carry), read as one
    // id list instead of once per order: route_carry_forwards has no index on
    // target_daily_order_id, so the correlated NOT EXISTS scans the whole table
    // for every order (5-10x slower over weeks of orders). o.id is never NULL
    // and NULL targets are left out of the list, so NOT IN gives the same rows.
    $notCarryListO = "o.id NOT IN (SELECT wf_cf.target_daily_order_id FROM route_carry_forwards wf_cf
                        WHERE wf_cf.target_daily_order_id IS NOT NULL AND wf_cf.status = 'active'
                          AND wf_cf.outcome IN ('carried', 'restored'))";
    // Order value of one line at its stored price: quantity x unit_price on goods
    // lines that are charged. Not line_total, which closeout rewrites to
    // delivered x price, so a sum of line_total mixes ordered and billed value.
    $bookedI = "CASE WHEN COALESCE(i.is_store_credit, 0) = 0 AND COALESCE(i.is_no_charge, 0) = 0 AND i.quantity > 0
                     THEN i.quantity * COALESCE(i.unit_price, 0) ELSE 0 END";

    /* Weekday shift: stores with bread per delivery date, last 8 weeks (PHP finds the step). */
    $shiftSql = "
        SELECT x.order_date, COUNT(*) AS stores, SUM(x.units) AS units
        FROM (
          SELECT o.id, o.order_date, SUM(i.quantity) AS units
          FROM daily_orders o
          JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
          JOIN customers cu ON cu.id = o.customer_id AND {$realCu}
          WHERE o.order_date >= :d56ago AND o.order_date < :today
            AND {$notCarryO}
          GROUP BY o.id, o.order_date
          HAVING SUM(i.quantity) > 0
        ) x
        GROUP BY x.order_date";

    /*
     * Standing order out of date: the last 3 dated orders that weekday all
     * differ the same way, and a person changed each of them. A person means
     * an order-changing event by a non-bot login or the store on the portal;
     * updated_at is not used, because closing a stop also bumps it.
     */
    $staleSql = "
        WITH st AS (
          SELECT s.customer_id, CASE WHEN s.day_of_week = 0 THEN 7 ELSE s.day_of_week END AS dow, SUM(s.quantity) AS standing_units
          FROM standing_orders s
          GROUP BY s.customer_id, CASE WHEN s.day_of_week = 0 THEN 7 ELSE s.day_of_week END
          HAVING SUM(s.quantity) > 0
        ),
        dated AS (
          SELECT o.id, o.customer_id, o.order_date, WEEKDAY(o.order_date) + 1 AS dow, COALESCE(SUM(i.quantity), 0) AS units,
                 ROW_NUMBER() OVER (PARTITION BY o.customer_id, WEEKDAY(o.order_date) ORDER BY o.order_date DESC) AS rk
          FROM daily_orders o
          JOIN customers cu ON cu.id = o.customer_id AND cu.is_active = 1 AND cu.archived_at IS NULL AND {$realCu}
          LEFT JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
          WHERE o.order_date >= :d28ago AND o.order_date < :today
            AND o.order_date NOT IN ({HOLIDAYS})
            AND {$notCarryO}
            AND NOT {$absentO}
          GROUP BY o.id, o.customer_id, o.order_date
        ),
        last3 AS (
          SELECT dd.*,
                 EXISTS (SELECT 1 FROM operational_events e
                         LEFT JOIN users u ON u.id = e.actor_user_id
                         WHERE e.customer_id = dd.customer_id AND e.operational_date = dd.order_date
                           AND e.event_type IN ('daily_order_quantity_changed', 'daily_order_item_added', 'portal_daily_changed')
                           AND " . bakery_watcher_sql_human_user('u') . " AND COALESCE(e.actor_type, '') <> 'bot') AS touched
          FROM dated dd
          WHERE dd.rk <= 3
        )
        SELECT d.customer_id, cu.name AS store, d.dow, st.standing_units,
               GROUP_CONCAT(d.units ORDER BY d.order_date DESC SEPARATOR ', ') AS last3,
               ROUND(AVG(d.units)) AS dated_avg, MAX(d.order_date) AS last_date
        FROM last3 d
        JOIN st ON st.customer_id = d.customer_id AND st.dow = d.dow
        JOIN customers cu ON cu.id = d.customer_id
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
            'pieces' => (int)round(abs((float)$r['dated_avg'] - (float)$r['standing_units'])),
            'entities' => ['customer' => $cid],
        ];
    };

    /*
     * Standard mix as a standing order. The template is the Pan Dulce
     * product list with its standard quantity (pan_dulce_product_quantity_standards,
     * 12 when a product has no row, read as includes/pan_dulce_standards.php
     * does), products at 0 left out. A store-weekday matches when its Pan
     * Dulce standing lines above 0 are exactly the template: the same products
     * and the same quantity on each, not just the same total.
     *
     * Then, on the last 42 clean days ({DAYS}: no holidays, no recording gap)
     * and only on matching weekdays, the stores' dated orders (carry copies and
     * skipped or paused days left out; the inner join on goods lines above 0 is
     * the has_goods test): how many still carry the template unchanged, and on
     * confirmed stops (delivery_confirmed_at, the only stops with pieces left
     * recorded) how much Pan Dulce the store kept. Kept is the production
     * rules' definition: the Pan Dulce lines' delivered_quantity plus the
     * header's unallocated_delivered_pieces, less the stale credits taken back,
     * over the Pan Dulce ordered; counted_separately products are out of both
     * sides. Route removals are dated_route_removals rows (its created_at is
     * the removal time; route_stop_changes only records moves).
     *
     * Order lines join products directly (LEFT JOIN on the line): joining the
     * template CTE there made MariaDB drive from every Pan Dulce line ever.
     */
    $mixSql = "
        WITH pdp AS (
          SELECT p.id AS product_id, COALESCE(s.standard_quantity, 12) AS q
          FROM products p
          JOIN dough_types dt ON dt.id = p.dough_type_id
          JOIN product_lines pl ON pl.id = dt.product_line_id AND pl.name = 'Pan Dulce'
          LEFT JOIN pan_dulce_product_quantity_standards s ON s.product_id = p.id),
        tn AS (SELECT COUNT(*) AS n, SUM(q) AS pieces FROM pdp WHERE q > 0),
        sd AS (
          SELECT so.customer_id, CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END AS dow,
                 COUNT(*) AS pd_lines, SUM(CASE WHEN pdp.q > 0 AND pdp.q = so.quantity THEN 1 ELSE 0 END) AS same_lines
          FROM standing_orders so
          JOIN pdp ON pdp.product_id = so.product_id
          JOIN customers cu ON cu.id = so.customer_id AND cu.is_active = 1 AND cu.archived_at IS NULL AND {$realCu}
          WHERE so.quantity > 0
          GROUP BY so.customer_id, CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END),
        md AS (
          SELECT sd.customer_id, sd.dow
          FROM sd CROSS JOIN tn
          WHERE tn.n > 0 AND sd.pd_lines = tn.n AND sd.same_lines = tn.n),
        per AS (
          SELECT o.id, o.delivery_confirmed_at, o.unallocated_delivered_pieces, o.credits_taken_back,
                 SUM(CASE WHEN pl.id IS NOT NULL THEN 1 ELSE 0 END) AS pd_lines,
                 SUM(CASE WHEN pl.id IS NOT NULL AND COALESCE(s.standard_quantity, 12) > 0
                           AND COALESCE(s.standard_quantity, 12) = i.quantity THEN 1 ELSE 0 END) AS same_lines,
                 SUM(CASE WHEN pl.id IS NOT NULL AND COALESCE(p.counted_separately, 0) = 0 THEN i.quantity ELSE 0 END) AS ordered_pd,
                 SUM(CASE WHEN pl.id IS NOT NULL AND COALESCE(p.counted_separately, 0) = 0
                          THEN COALESCE(i.delivered_quantity, 0) ELSE 0 END) AS left_pd
          FROM daily_orders o
          JOIN daily_order_items i ON i.daily_order_id = o.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
          JOIN products p ON p.id = i.product_id
          LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
          LEFT JOIN product_lines pl ON pl.id = dt.product_line_id AND pl.name = 'Pan Dulce'
          LEFT JOIN pan_dulce_product_quantity_standards s ON s.product_id = p.id
          WHERE (o.customer_id, WEEKDAY(o.order_date) + 1) IN (SELECT md.customer_id, md.dow FROM md)
            AND o.order_date IN ({DAYS})
            AND {$notCarryListO}
            AND NOT {$absentO}
          GROUP BY o.id, o.delivery_confirmed_at, o.unallocated_delivered_pieces, o.credits_taken_back),
        agg AS (
          SELECT COUNT(*) AS orders_n,
                 SUM(CASE WHEN per.pd_lines = tn.n AND per.same_lines = tn.n THEN 1 ELSE 0 END) AS unchanged_n,
                 SUM(CASE WHEN per.delivery_confirmed_at IS NOT NULL AND per.ordered_pd > 0 THEN 1 ELSE 0 END) AS confirmed_n,
                 SUM(CASE WHEN per.delivery_confirmed_at IS NOT NULL AND per.ordered_pd > 0
                          THEN per.ordered_pd ELSE 0 END) AS conf_ordered,
                 SUM(CASE WHEN per.delivery_confirmed_at IS NOT NULL AND per.ordered_pd > 0
                          THEN per.left_pd + COALESCE(per.unallocated_delivered_pieces, 0)
                               - COALESCE(per.credits_taken_back, 0) ELSE 0 END) AS conf_kept
          FROM per CROSS JOIN tn),
        rm AS (
          SELECT COUNT(*) AS removed_n,
                 -- The pass reads TIMESTAMPs at today's UTC offset. Days on the other
                 -- side of a daylight saving change are shifted back to their own
                 -- local clock ({SHIFT_DAYS}, {SHIFT_HOURS}).
                 SUM(CASE WHEN DATE(r.created_at + INTERVAL (CASE WHEN r.delivery_date IN ({SHIFT_DAYS}) THEN {SHIFT_HOURS} ELSE 0 END) HOUR) = r.delivery_date
                           AND TIME(r.created_at + INTERVAL (CASE WHEN r.delivery_date IN ({SHIFT_DAYS}) THEN {SHIFT_HOURS} ELSE 0 END) HOUR) >= '14:00:00'
                           AND TIME(r.created_at + INTERVAL (CASE WHEN r.delivery_date IN ({SHIFT_DAYS}) THEN {SHIFT_HOURS} ELSE 0 END) HOUR) < '16:00:00'
                          THEN 1 ELSE 0 END) AS afternoon_n
          FROM dated_route_removals r
          WHERE (r.customer_id, WEEKDAY(r.delivery_date) + 1) IN (SELECT md.customer_id, md.dow FROM md)
            AND r.delivery_date IN ({DAYS})),
        mc AS (SELECT COUNT(DISTINCT customer_id) AS stores, COUNT(*) AS store_days FROM md),
        ex AS (
          SELECT customer_id
          FROM md
          GROUP BY customer_id
          ORDER BY COUNT(*) DESC, customer_id
          LIMIT 1)
        SELECT mc.stores, mc.store_days, tn.n AS template_lines, tn.pieces, ex.customer_id AS example_id,
               agg.orders_n, agg.unchanged_n, agg.confirmed_n, agg.conf_ordered, agg.conf_kept,
               rm.removed_n, rm.afternoon_n
        FROM mc CROSS JOIN tn CROSS JOIN agg CROSS JOIN rm
        LEFT JOIN ex ON 1 = 1
        WHERE mc.stores >= 5";

    /* Holiday ahead: a holiday's orders look like any other day of that weekday. */
    $holidaySql = "
        WITH x AS (
          SELECT o.order_date, o.id, SUM(i.quantity) AS units, SUM({$bookedI}) AS dollars
          FROM daily_orders o
          JOIN customers cu ON cu.id = o.customer_id AND {$realCu}
          JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
          WHERE o.order_date IN ({DATES})
            AND {$notCarryO}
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

    /* Unusual upcoming order: today to D+6 against the store's weekday average (holidays and the gap left out). */
    $unusualSql = "
        WITH per AS (
          SELECT o.customer_id, o.order_date, WEEKDAY(o.order_date) AS wd, COALESCE(SUM(i.quantity), 0) AS units
          FROM daily_orders o
          JOIN customers cu ON cu.id = o.customer_id AND cu.archived_at IS NULL AND cu.is_active = 1 AND {$realCu}
          LEFT JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
          WHERE o.order_date >= :d35ago AND o.order_date < :d7ahead
            AND {$notCarryO}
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
          FROM nb WHERE order_date < t AND units > 0 AND order_date NOT IN ({SKIPDATES})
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
        WHERE r.rk = 1";
    $unusualHit = static function (array $r, array $ctx) use ($signedNum): ?array {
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
            'pieces' => (int)round((float)$r['abs_diff']),
            'act_by' => $date,
            'entities' => ['day' => $date, 'customer' => (int)$r['customer_id']],
        ];
    };

    /* Source checks: the data a rule reads went silent (see bakery_watcher_orders_require_source). */
    $breadOrdersSource = "
        SELECT COUNT(CASE WHEN o.order_date >= :d14ago THEN 1 END) AS recent,
               COUNT(CASE WHEN o.order_date < :d14ago THEN 1 END) AS older
        FROM daily_orders o
        WHERE o.order_date >= :d28ago AND o.order_date < :d7ahead
          AND " . bakery_watcher_sql_has_goods('o');
    $deliveredSource = "
        SELECT COUNT(CASE WHEN o.order_date >= :d14ago THEN 1 END) AS recent,
               COUNT(CASE WHEN o.order_date < :d14ago THEN 1 END) AS older
        FROM daily_orders o
        WHERE o.order_date >= :d28ago AND o.order_date < :today
          AND {$deliveredO}";

    return [

        'orders_customer_shrinking' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Carry copies and synthetic stores left out of both periods; the money is order value (quantity x stored price), not closed line totals.',
            'evidence' => 'estimate',
            'window' => 'this_week',
            'requires' => array_values(array_unique(array_merge(['daily_orders', 'daily_order_items', 'customers'],
                bakery_watcher_facts_requires('real_customer', 'not_carry')))),
            // A store's share of the bakery's ordered pieces, last 2 weeks against
            // weeks 3-6, down 30%+ (and its raw pieces down 25%+). Shares, not raw
            // pieces, so a slow or busy week for the whole bakery does not make every
            // store look like it is leaving. Weeks with under 60% of the busiest
            // week's orders (recording gaps) are left out of both sides. When 6+
            // stores lose delivery days at once with the same pieces per visit, that
            // is a schedule move (orders_weekday_shift asks about it), so those
            // stores are left out unless their share fell 60% or more. Carry copies
            // (they repeat an earlier order) and synthetic stores are left out of
            // the store and the bakery totals. The money is order value (quantity x
            // the line's stored price, not line_total, which closeout rewrites to
            // the billed amount), an upper bound on what the store would have paid.
            'sql' => "
                WITH ord AS (
                  SELECT o.id, o.customer_id, FLOOR((DATEDIFF(:today, o.order_date) - 1) / 7) + 1 AS wk_ago,
                         SUM(i.quantity) AS units, SUM({$bookedI}) AS dollars
                  FROM daily_orders o
                  JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
                  JOIN customers cu ON cu.id = o.customer_id AND {$realCu}
                  WHERE o.order_date >= :d42ago AND o.order_date <= :yesterday
                    AND {$notCarryO}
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
                       AND {$realCu}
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
                $lostDollars = max(0, round((float)$r['dollars_lost_week']));
                return [
                    'subject' => 'customer:' . $cid,
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'before_week' => bakery_watcher_num($r['base_week']),
                        'now_week' => bakery_watcher_num($r['recent_week']),
                        'share_drop' => bakery_watcher_pct(-(float)$r['share_change']),
                        'bakery_change' => $signedPct($r['bakery_change']),
                        'dollars_week' => bakery_watcher_money($lostDollars),
                    ],
                    'severity' => (float)$r['share_change'] <= -0.6 && $lostPieces >= 300 ? 3 : 2,
                    'link' => 'customer_record.php?customer_id=' . $cid,
                    'score' => $lostPieces,
                    'amount' => $lostDollars,
                    'pieces' => (int)round(max(0, $lostPieces)),
                ];
            },
            'limit' => 8,
        ],

        'orders_customer_stopped' => bakery_watcher_orders_guarded([
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Skips and paused weeks left out; the last bread day and empty stops count carry copies, and a day counts as delivered when its carried copy was; route days only on working drivers; money is order value.',
            'evidence' => 'question',
            'window' => 'this_week',
            'requires' => array_values(array_unique(array_merge(['daily_orders', 'daily_order_items', 'customers', 'standing_routes',
                'route_carry_forwards'], bakery_watcher_facts_requires('has_goods', 'has_positive_qty', 'not_carry', 'customer_absent',
                'delivered', 'assigned_ever', 'driver_working')))),
            // Bread on 2+ days between 90 and 14 days ago, none since and none
            // booked for the next week. 90 days so a store nobody dealt with does
            // not drop off the list just because its last order got old. An open
            // special order counts as an order, and a store skipped or paused today
            // is left out.
            // Carry copies ("Pendiente de ayer") are not counted as order days of
            // their own (they repeat a missed order), but they are bread on the
            // store's orders: the last bread day and "active now" include them, an
            // order day counts as delivered when it or any carry copy made from it
            // (following the chain day by day) was delivered, and a carry copy
            // with bread is never an empty stop.
            // Also counts the empty stops it still put on drivers' lists (the ghost
            // stop) after its last bread day, and its standing route days on
            // working drivers only. Money is order value (quantity x stored price).
            // If no store at all has bread lately while older weeks had some, the
            // build stopped: no source data.
            // Speed (same results): "has bread now" is a per-store NOT EXISTS
            // through the (customer_id, order_date) index instead of a list of
            // every store with bread, which MariaDB rebuilt for each of the four
            // places cand is read; carry copies are left out with the id-list
            // form ($notCarryListO); and the last bread day joins the goods lines
            // (bakery_watcher_sql_has_goods as a join; MAX ignores the repeated
            // rows) because as an EXISTS the optimizer tested every order in the
            // table before the store filter.
            'sql' => "
                WITH RECURSIVE cand AS (
                  SELECT cu.id AS customer_id, cu.name AS store
                  FROM customers cu
                  WHERE cu.archived_at IS NULL AND cu.is_active = 1 AND {$realCu}
                    AND NOT EXISTS (SELECT 1 FROM daily_orders an
                                    WHERE an.customer_id = cu.id
                                      AND an.order_date >= :d14ago AND an.order_date < :d7ahead
                                      AND " . bakery_watcher_sql_has_positive_qty('an') . ")
                ),
                pos AS (
                  SELECT o.id, o.customer_id, o.order_date, SUM(i.quantity) AS units, SUM({$bookedI}) AS dollars
                  FROM cand c
                  JOIN daily_orders o ON o.customer_id = c.customer_id AND o.order_date >= :d90ago AND o.order_date < :d14ago
                  JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
                  WHERE {$notCarryListO}
                  GROUP BY o.id, o.customer_id, o.order_date
                  HAVING SUM(i.quantity) > 0
                ),
                chain AS (
                  SELECT p.id AS root_id, p.id AS order_id, p.customer_id, p.order_date, 0 AS hop
                  FROM pos p
                  UNION ALL
                  SELECT ch.root_id, t.id, ch.customer_id, t.order_date, ch.hop + 1
                  FROM chain ch
                  JOIN route_carry_forwards rcf ON rcf.customer_id = ch.customer_id AND rcf.source_date = ch.order_date
                       AND rcf.status = 'active' AND rcf.outcome IN ('carried', 'restored')
                  JOIN daily_orders t ON t.id = rcf.target_daily_order_id AND t.order_date > ch.order_date
                  WHERE ch.hop < 30
                ),
                chaind AS (
                  SELECT ch.root_id, " . bakery_watcher_sql_delivered('cd') . " AS delivered
                  FROM chain ch JOIN daily_orders cd ON cd.id = ch.order_id
                ),
                served AS (
                  SELECT root_id, MAX(delivered) AS delivered FROM chaind GROUP BY root_id
                ),
                agg AS (
                  SELECT p.customer_id, COUNT(*) AS earlier_days, SUM(COALESCE(s.delivered, 0)) AS delivered_days,
                         SUM(p.units) AS earlier_units, SUM(p.dollars) AS earlier_dollars
                  FROM pos p LEFT JOIN served s ON s.root_id = p.id
                  GROUP BY p.customer_id
                ),
                lastb AS (
                  SELECT o.customer_id, MAX(o.order_date) AS last_bread
                  FROM cand c
                  JOIN daily_orders o ON o.customer_id = c.customer_id AND o.order_date >= :d90ago AND o.order_date < :d14ago
                  JOIN daily_order_items wf_i ON wf_i.daily_order_id = o.id AND wf_i.quantity > 0
                       AND COALESCE(wf_i.is_store_credit, 0) = 0
                  GROUP BY o.customer_id
                )
                SELECT a.customer_id, c.store, a.earlier_days, a.delivered_days, a.earlier_units, a.earlier_dollars,
                       lb.last_bread AS last_order_date, DATEDIFF(:today, lb.last_bread) AS days_silent,
                       (SELECT COUNT(DISTINCT CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END)
                          FROM standing_routes sr
                          JOIN drivers sd ON sd.id = sr.driver_id AND " . bakery_watcher_sql_driver_working('sd') . "
                         WHERE sr.customer_id = a.customer_id) AS route_days,
                       (SELECT COUNT(*) FROM daily_orders e
                         WHERE e.customer_id = a.customer_id AND e.order_date > lb.last_bread
                           AND e.order_date >= :d28ago AND e.order_date < :today
                           AND " . bakery_watcher_sql_assigned_ever('e') . "
                           AND NOT " . bakery_watcher_sql_has_positive_qty('e') . ") AS empty_stops
                FROM agg a
                JOIN cand c ON c.customer_id = a.customer_id
                JOIN lastb lb ON lb.customer_id = a.customer_id
                WHERE a.earlier_days >= 2
                  AND NOT " . bakery_watcher_sql_customer_absent('a.customer_id', ':today'),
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
                        'delivered_days' => bakery_watcher_num($r['delivered_days']),
                        'route_days' => bakery_watcher_num($r['route_days']),
                        'empty_stops' => bakery_watcher_num($r['empty_stops']),
                    ],
                    'link' => 'customer_record.php?customer_id=' . $cid,
                    'score' => (float)$r['earlier_dollars'] + 50 * (int)$r['empty_stops'],
                ];
            },
            'limit' => 10,
        ], 'no store has bread on its orders for the last 2 weeks or the next week', $breadOrdersSource),

        'orders_empty_routed_stop' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Special orders count as bread; skipped, paused and carry-copy days left out; stops matched on their date.',
            'evidence' => 'verified',
            'window' => 'this_week',
            'group' => 'standing_vs_routes',
            'requires' => array_values(array_unique(array_merge(['daily_orders', 'customers', 'standing_routes', 'standing_orders'],
                bakery_watcher_facts_requires('assigned_ever', 'has_positive_qty', 'not_carry', 'customer_absent',
                    'driver_working')))),
            // A standing route day that never produces bread: on a driver's list 3+
            // times in 6 weeks (on that date, whatever happened to the driver
            // since), with no goods and no open special order every time, and no
            // standing order that weekday. Days the store skipped or paused are not
            // empty visits, and carry copies are not the store's own order. Stores
            // that stopped ordering altogether (no bread in 2 weeks) belong to
            // orders_customer_stopped, so they are left out here. The standing route
            // must be on a working driver (an archived driver's standing stops are
            // people_driver_account_mismatch). The date-level routed-zero count is
            // already on Daily Run and Driver Assignment. Carry copies are left out
            // with the id-list form ($notCarryListO) for speed; same rows.
            'sql' => "
                WITH ord AS (
                  SELECT o.customer_id, o.order_date, WEEKDAY(o.order_date) + 1 AS dow,
                         " . bakery_watcher_sql_assigned_ever('o') . " AS routed,
                         {$positiveO} AS has_bread
                  FROM daily_orders o
                  WHERE o.order_date >= :d42ago AND o.order_date < :today
                    AND {$notCarryListO}
                    AND NOT {$absentO}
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
                     AND {$realCu}
                JOIN standing_routes sr ON sr.customer_id = v.customer_id
                     AND (sr.day_of_week = v.dow OR (v.dow = 7 AND sr.day_of_week = 0))
                JOIN drivers d ON d.id = sr.driver_id AND " . bakery_watcher_sql_driver_working('d') . "
                WHERE NOT EXISTS (SELECT 1 FROM standing_orders s WHERE s.customer_id = v.customer_id AND s.quantity > 0
                                    AND (s.day_of_week = v.dow OR (v.dow = 7 AND s.day_of_week = 0)))
                GROUP BY v.customer_id, cu.name, v.dow, v.routed_days, v.last_routed",
            'hit' => static function (array $r, array $ctx): ?array {
                $cid = (int)$r['customer_id'];
                return [
                    'subject' => 'customer:' . $cid . ':dow:' . (int)$r['dow'],
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'driver' => trim((string)$r['driver']),
                        'last_day' => (string)$r['last_routed'],
                        'routed' => bakery_watcher_num($r['routed_days']),
                    ],
                    'link' => 'standing_routes.php?driver_id=' . (int)$r['driver_id'],
                    'score' => (float)$r['routed_days'],
                    'entities' => ['customer' => $cid, 'driver' => (int)$r['driver_id']],
                ];
            },
            'limit' => 8,
        ],

        'orders_late_change' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Says late (the day before delivery or later) instead of after the cut-off; the store\'s habit no longer counts agent-account edits.',
            'evidence' => 'verified',
            'window' => 'before_routes',
            'group' => 'late_changes',
            'requires' => ['operational_events', 'customers', 'users'],
            // Same late rule as bakery_demand_change_is_late(): a change on D-1 or
            // later. Event types are the order-changing ones from
            // bakery_demand_change_event_types(). Shows any same-day change, a D-1
            // change that moves 10+ pieces, or a cleared/skipped order. Archive
            // retirements (reason customer_inactive) are cleanup made days ahead,
            // and bot-account edits belong to the system area (actor_type says
            // human for bot work, so the users join decides). No source check:
            // order edits come in bursts with quiet weeks between them, so a week
            // with no edits is normal here, not a sign the log stopped.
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
                    AND " . bakery_watcher_sql_human_user('u') . " AND COALESCE(e.actor_type, '') <> 'bot'
                    AND NOT (e.event_type = 'daily_order_cleared'
                             AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.reason')), '') = 'customer_inactive')
                    AND DATE(e.occurred_at) >= e.operational_date - INTERVAL 1 DAY
                    AND NOT EXISTS (SELECT 1 FROM bulk WHERE bulk.actor_user_id = e.actor_user_id
                                      AND bulk.operational_date = e.operational_date)
                )
                SELECT g.*,
                       (SELECT COUNT(DISTINCT e2.operational_date) FROM operational_events e2
                          LEFT JOIN users u2 ON u2.id = e2.actor_user_id
                         WHERE e2.customer_id = g.customer_id AND e2.operational_date BETWEEN :d35ago AND :tomorrow
                           AND e2.event_type IN ('daily_order_quantity_changed', 'daily_order_item_added', 'portal_daily_changed')
                           AND " . bakery_watcher_sql_human_user('u2') . " AND COALESCE(e2.actor_type, '') <> 'bot'
                           AND DATE(e2.occurred_at) >= e2.operational_date - INTERVAL 1 DAY) AS late_days
                FROM (
                  SELECT ev.delivery_date, ev.customer_id, cu.name AS store,
                         MIN(ev.days_before) AS days_before, COUNT(*) AS changes,
                         SUM(ev.delta) AS net_units, SUM(ABS(ev.delta)) AS gross_units,
                         SUM(ev.event_type IN ('daily_order_cleared', 'daily_order_day_skipped', 'portal_delivery_skipped',
                                               'portal_pause_created')) AS clears,
                         DATE(MAX(ev.occurred_at)) AS changed_date
                  FROM ev
                  JOIN customers cu ON cu.id = ev.customer_id AND {$realCu}
                  GROUP BY ev.delivery_date, ev.customer_id, cu.name
                  HAVING MIN(ev.days_before) <= 0 OR SUM(ABS(ev.delta)) >= 10
                    OR SUM(ev.event_type IN ('daily_order_cleared', 'daily_order_day_skipped', 'portal_delivery_skipped',
                                             'portal_pause_created')) > 0
                ) g",
            'hit' => static function (array $r, array $ctx) use ($signedNum): ?array {
                $cid = (int)$r['customer_id'];
                $date = (string)$r['delivery_date'];
                $sameDay = (int)$r['days_before'] <= 0;
                $hit = [
                    'subject' => 'customer:' . $cid . ':' . $date,
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'delivery_day' => $date,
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
                    'pieces' => (int)$r['gross_units'],
                    'entities' => ['customer' => $cid, 'day' => $date],
                ];
                if ($date >= $ctx['params']['today']) {
                    $hit['act_by'] = $date;
                }
                return $hit;
            },
            'limit' => 8,
        ],

        'orders_unusual_upcoming_order' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'The weekday average leaves out carry copies, holidays and the October-November recording gap.',
            'evidence' => 'verified',
            'window' => 'before_bake',
            'requires' => array_values(array_unique(array_merge(['daily_orders', 'daily_order_items', 'customers'],
                bakery_watcher_facts_requires('not_carry')))),
            // Upcoming orders (today to D+6) at least 1.5x or at most half the store's
            // average for that weekday over 5 weeks (3+ weeks seen, 40+ pieces off).
            // The average leaves out carry copies, holidays and the recording gap.
            // An order set to 0 is a deliberate skip, not a typo, and stores that
            // stopped belong to the quiet-store and standing-order notes, so only
            // orders with bread count. A low day counts only when the store gets no
            // bread the day before or after either (a moved delivery day). One note
            // per delivery date, so a holiday bump is one question, not eight.
            'run' => static function (PDO $db, array $ctx) use ($unusualSql, $unusualHit): array {
                $sql = str_replace('{SKIPDATES}',
                    bakery_watcher_orders_holiday_sql($ctx['params']['d35ago'], $ctx['params']['today'], true), $unusualSql);
                return bakery_watcher_orders_run($db, $ctx, $sql, $unusualHit);
            },
            'limit' => 7,
        ],

        'orders_product_few_customers' => [
            'kind' => 'idea',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Carry copies no longer double the product totals; money is order value (quantity x stored price); says ordered, not delivered.',
            'evidence' => 'opportunity',
            'window' => 'anytime',
            'requires' => array_values(array_unique(array_merge(['daily_orders', 'daily_order_items', 'customers', 'products'],
                bakery_watcher_facts_requires('not_carry')))),
            // Products worth $250+ in 28 days (order value: quantity x the line's
            // stored price, charged lines only; the top store's share is of value)
            // that only one or two stores order, on 3+ store-days. Carry copies are
            // left out (they repeat an earlier order's lines).
            'sql' => "
                WITH pl AS (
                  SELECT i.product_id, o.customer_id, SUM(i.quantity) AS units, SUM({$bookedI}) AS dollars,
                         COUNT(DISTINCT o.order_date) AS days
                  FROM daily_orders o
                  JOIN daily_order_items i ON i.daily_order_id = o.id AND i.quantity > 0
                       AND COALESCE(i.is_store_credit, 0) = 0 AND COALESCE(i.is_no_charge, 0) = 0
                  JOIN customers cu ON cu.id = o.customer_id AND {$realCu}
                  WHERE o.order_date >= :d28ago AND o.order_date < :today
                    AND {$notCarryO}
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
                    'amount' => round((float)$r['p_dollars'], 2),
                    'pieces' => (int)$r['p_units'],
                    'entities' => ['product' => (int)$r['product_id'], 'customer' => (int)$r['top_customer_id']],
                ];
            },
            'limit' => 6,
        ],

        'orders_door_filled_offday' => bakery_watcher_orders_guarded([
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Delivered now means any of the three delivery signals; carry copies left out.',
            'evidence' => 'opportunity',
            'window' => 'this_week',
            'group' => 'orders_vs_kept',
            'requires' => array_values(array_unique(array_merge(['daily_orders', 'daily_order_items', 'customers', 'standing_orders'],
                bakery_watcher_facts_requires('delivered', 'not_carry')))),
            // Delivered orders (any of the three delivery signals) whose every line
            // was created on the delivery day (added on the day, at the door or in a
            // morning bulk entry), 3+ times in 6 weeks on a weekday with no standing
            // order, latest within 2 weeks. Carry copies are left out: their lines
            // are made by the carry on the day. If no stop at all was marked
            // delivered in the last 2 weeks while the 2 before had some, closeout
            // stopped: no source data.
            'sql' => "
                WITH door AS (
                  SELECT o.id, o.customer_id, o.order_date, WEEKDAY(o.order_date) + 1 AS dow,
                         SUM(COALESCE(i.delivered_quantity, i.quantity)) AS pieces, SUM(i.line_total) AS dollars
                  FROM daily_orders o
                  JOIN daily_order_items i ON i.daily_order_id = o.id AND COALESCE(i.is_store_credit, 0) = 0
                  WHERE o.order_date >= :d42ago AND o.order_date < :today
                    AND {$deliveredO}
                    AND {$notCarryO}
                  GROUP BY o.id, o.customer_id, o.order_date
                  HAVING MIN(DATE(i.created_at)) >= o.order_date AND SUM(COALESCE(i.delivered_quantity, i.quantity)) > 0
                )
                SELECT d.customer_id, cu.name AS store, d.dow, COUNT(*) AS visits,
                       AVG(d.pieces) AS avg_pieces, AVG(d.dollars) AS avg_dollars, MAX(d.order_date) AS last_visit
                FROM door d
                JOIN customers cu ON cu.id = d.customer_id AND cu.archived_at IS NULL AND cu.is_active = 1
                     AND {$realCu}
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
                    'amount' => round((float)$r['avg_dollars'], 2),
                    'pieces' => (int)round((float)$r['avg_pieces']),
                ];
            },
            'limit' => 8,
        ], 'no stop was marked delivered in the last 2 weeks', $deliveredSource),

        'orders_request_unanswered' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'The 4-week order value is summed apart and joined (MySQL 8 grouping rule), as quantity x stored price.',
            'evidence' => 'verified',
            'window' => 'this_week',
            'requires' => ['customer_change_requests', 'customer_delivery_issues', 'delivery_recovery_cases', 'special_orders',
                'daily_orders', 'daily_order_items', 'customers'],
            // One note per store that is waiting on the bakery for more than a day:
            // change requests and delivery problems still open after 1-45 days,
            // failed deliveries from the last week the store was never called about,
            // and special orders for the last week through tomorrow still not booked.
            // Older leftovers are records nobody closed, not a store still waiting
            // (the October failed-delivery cases belong to stores ordering every week).
            // The store's 4-week order value (quantity x stored price) is context,
            // not the finding's money.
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
                ),
                d28 AS (
                  SELECT d.customer_id, SUM({$bookedI}) AS dollars
                  FROM daily_orders d
                  JOIN daily_order_items i ON i.daily_order_id = d.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
                  WHERE d.order_date >= :d28ago AND d.order_date < :today
                    AND d.customer_id IN (SELECT customer_id FROM items)
                  GROUP BY d.customer_id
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
                       MIN(CASE WHEN it.kind = 'special' AND it.for_date >= :today THEN it.for_date END) AS special_soon_date,
                       COALESCE(d28.dollars, 0) AS dollars_28d
                FROM items it
                JOIN customers cu ON cu.id = it.customer_id AND cu.archived_at IS NULL
                     AND {$realCu}
                LEFT JOIN d28 ON d28.customer_id = it.customer_id
                GROUP BY it.customer_id, cu.name, d28.dollars",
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
                $hit = [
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
                if (!empty($r['special_soon_date'])) {
                    $hit['act_by'] = substr((string)$r['special_soon_date'], 0, 10);
                }
                return $hit;
            },
            'limit' => 10,
        ],

        'orders_holiday_ahead' => [
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Usual weeks leave out carry copies and the October-November recording gap; money is order value (quantity x stored price).',
            'evidence' => 'question',
            'window' => 'before_bake',
            'requires' => array_values(array_unique(array_merge(['daily_orders', 'daily_order_items', 'customers'],
                bakery_watcher_facts_requires('not_carry')))),
            // For each holiday from tomorrow to D+7 (Planning Console list) whose
            // orders are built: compare with the same weekday in up to 4 earlier
            // weeks that are not holidays, not in the recording gap, and counted
            // without carry copies. Ask only when the holiday looks within 10% of a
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
                    for ($k = 1; $k <= 8 && count($dates) < 5; $k++) {
                        $prior = $day->modify('-' . (7 * $k) . ' days')->format('Y-m-d');
                        if (!bakery_planning_is_holiday($prior) && !bakery_watcher_orders_in_gap($prior)) {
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
                            'pieces' => (int)round($units),
                            'act_by' => $ymd,
                            'entities' => ['day' => $ymd],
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
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Carry copies left out: they had filled Sundays and Mondays in late November.',
            'evidence' => 'question',
            'window' => 'anytime',
            'requires' => array_values(array_unique(array_merge(['daily_orders', 'daily_order_items', 'customers'],
                bakery_watcher_facts_requires('not_carry')))),
            // Stores with bread per weekday over 8 weeks (holidays, recording-gap
            // days and carry copies left out). Finds the step: the latest 2-4 weeks
            // of that weekday sit at one level, the weeks before at another, 25%+
            // and 5+ stores apart. The note names the first date at the new level.
            // Quiet when the other weekdays moved 25%+ over the same weeks (a gap or
            // a recovery).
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
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Uses the shared skip and pause test.',
            'evidence' => 'verified',
            'window' => 'before_bake',
            'protected' => true,
            'requires' => array_values(array_unique(array_merge(['standing_orders', 'customers', 'daily_orders'],
                bakery_watcher_facts_requires('customer_absent', 'standing_day')))),
            // Today to D+3: stores with a standing order that weekday but no dated
            // order, and not skipped or paused that day (the generator's own
            // exclusions). The builder runs through D+6 each morning, so this fires
            // only after missed builds or a standing order added since the last
            // build. Protected: a store with no order gets no bread.
            'sql' => "
                WITH RECURSIVE days AS (
                  SELECT CAST(:today AS DATE) AS d, 0 AS n
                  UNION ALL SELECT d + INTERVAL 1 DAY, n + 1 FROM days WHERE n < 3
                ),
                expected AS (
                  SELECT dy.d, s.customer_id, SUM(s.quantity) AS standing_units
                  FROM days dy
                  JOIN standing_orders s ON " . bakery_watcher_sql_standing_day('s.day_of_week', 'dy.d') . "
                  JOIN customers cu ON cu.id = s.customer_id AND cu.is_active = 1 AND cu.archived_at IS NULL
                       AND {$realCu}
                  WHERE s.quantity > 0
                  GROUP BY dy.d, s.customer_id
                ),
                missing AS (
                  SELECT e.* FROM expected e
                  WHERE NOT EXISTS (SELECT 1 FROM daily_orders o WHERE o.customer_id = e.customer_id AND o.order_date = e.d)
                    AND NOT " . bakery_watcher_sql_customer_absent('e.customer_id', 'e.d') . "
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
                    'pieces' => (int)$r['pieces'],
                    'act_by' => $date,
                    'entities' => ['day' => $date],
                ];
            },
            'limit' => 4,
        ],

        'orders_standing_day_without_route' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Counts only real orders (not empty, skipped, paused or carry copies); a route means a working driver; orders taken off the route that day are counted apart and the note no longer says none was on a list; money is order value; says booked, not lost.',
            'evidence' => 'question',
            'window' => 'this_week',
            'group' => 'standing_vs_routes',
            'requires' => array_values(array_unique(array_merge(['standing_orders', 'standing_routes', 'customers', 'daily_orders',
                'daily_order_items'], bakery_watcher_facts_requires('assigned_ever', 'removed_for_day', 'delivered', 'has_positive_qty',
                'not_carry', 'customer_absent', 'driver_working')))),
            // Weekdays with 10+ standing pieces but no standing route on a working
            // driver (a route on an archived driver gets no stop: GW-3), where the
            // last 4 weeks hold 2+ dated orders that weekday that still had bread
            // and were not skipped or paused (a new store gets two weeks first), and
            // none was delivered or kept on a driver's list (a skipped stop counts
            // as kept). An order a manager or driver took off the route that day
            // (dated_route_removals: the stop was on a list and its assignment row
            // was deleted) was not kept, so it still counts toward the question,
            // but it is counted apart and the note says so: the wording never
            // claims such an order was never on a list. Carry copies are left out.
            // The builder makes these orders every week, so their pieces count in
            // the order book and the bake plan.
            // That is a booked figure: it does not show bread was baked or lost
            // (the 187-piece mix question, handoff section 12, is still open).
            // One question per store, asked weekly.
            // Speed (same results): the standing weekdays with no working route
            // (nr) are found first and ord keeps only their orders, so the
            // routed, removed, delivered and value lookups run on those orders
            // instead of every order of the last 4 weeks; carry copies are left
            // out with the id-list form ($notCarryListO). The date range stays in
            // WHERE, ahead of the per-order tests, so it filters first.
            'sql' => "
                WITH st AS (
                  SELECT s.customer_id, CASE WHEN s.day_of_week = 0 THEN 7 ELSE s.day_of_week END AS dow, SUM(s.quantity) AS standing_units
                  FROM standing_orders s
                  JOIN customers cu ON cu.id = s.customer_id AND cu.is_active = 1 AND cu.archived_at IS NULL
                       AND {$realCu}
                  WHERE s.quantity > 0
                  GROUP BY s.customer_id, CASE WHEN s.day_of_week = 0 THEN 7 ELSE s.day_of_week END
                  HAVING SUM(s.quantity) >= 10
                ),
                nr AS (
                  SELECT st.customer_id, st.dow, st.standing_units
                  FROM st
                  WHERE NOT EXISTS (SELECT 1 FROM standing_routes sr
                                    JOIN drivers sd ON sd.id = sr.driver_id AND " . bakery_watcher_sql_driver_working('sd') . "
                                    WHERE sr.customer_id = st.customer_id
                                      AND (sr.day_of_week = st.dow OR (st.dow = 7 AND sr.day_of_week = 0)))
                ),
                ord AS (
                  SELECT o.id, o.customer_id, nr.dow,
                         " . bakery_watcher_sql_assigned_ever('o', true) . " AS routed,
                         " . bakery_watcher_sql_removed_for_day('o') . " AS removed,
                         {$deliveredO} AS delivered,
                         (SELECT SUM({$bookedI}) FROM daily_order_items i WHERE i.daily_order_id = o.id
                            AND COALESCE(i.is_store_credit, 0) = 0) AS dollars
                  FROM daily_orders o
                  JOIN nr ON nr.customer_id = o.customer_id AND nr.dow = WEEKDAY(o.order_date) + 1
                  WHERE o.order_date >= :d28ago AND o.order_date < :today
                    AND {$positiveO}
                    AND {$notCarryListO}
                    AND NOT {$absentO}
                ),
                hist AS (
                  SELECT customer_id, dow, COUNT(*) AS dated_days, SUM(routed) AS routed_days, SUM(removed) AS removed_days,
                         SUM(delivered) AS delivered_days, SUM(COALESCE(dollars, 0)) AS dollars
                  FROM ord GROUP BY customer_id, dow
                ),
                gap AS (
                  SELECT nr.customer_id, nr.dow, nr.standing_units, COALESCE(h.dated_days, 0) AS dated_days,
                         COALESCE(h.removed_days, 0) AS removed_days, COALESCE(h.dollars, 0) AS dollars
                  FROM nr
                  JOIN hist h ON h.customer_id = nr.customer_id AND h.dow = nr.dow
                  WHERE h.dated_days >= 2 AND h.routed_days = 0 AND h.delivered_days = 0
                )
                SELECT g.customer_id, cu.name AS store, COUNT(*) AS days, SUM(g.standing_units) AS pieces_week,
                       SUM(g.dated_days) AS orders_made, SUM(g.removed_days) AS removed, SUM(g.dollars) AS dollars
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
                        'removed' => bakery_watcher_num($r['removed']),
                        'dollars' => bakery_watcher_money(round((float)$r['dollars'])),
                    ],
                    'link' => 'standing_orders_manager.php?customer_id=' . $cid,
                    'score' => (float)$r['pieces_week'],
                    'pieces' => (int)$r['pieces_week'],
                ];
            },
            'limit' => 6,
        ],

        'orders_standing_out_of_date' => [
            'kind' => 'improvement',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Hand changes come from the order-change log, not updated_at; skipped, paused and carry-copy days left out.',
            'evidence' => 'verified',
            'window' => 'this_week',
            'requires' => array_values(array_unique(array_merge(['standing_orders', 'daily_orders', 'daily_order_items', 'customers',
                'operational_events', 'users'], bakery_watcher_facts_requires('not_carry', 'customer_absent', 'human_user')))),
            // The last 3 dated orders on a weekday (holidays, skipped or paused days
            // and carry copies left out) are all 25%+ and 20+ pieces off the
            // standing order, in the same direction, and a person changed each of
            // them (an order-change event by staff or the store, not an agent
            // account). updated_at is not a hand change: closing a stop bumps it.
            // An order left as the builder made it means the standing order itself
            // changed since, not a hand fix. Dated beats standing, so every new
            // week starts from the wrong number until the standing order is fixed.
            // Clears itself once it is.
            'run' => static function (PDO $db, array $ctx) use ($staleSql, $staleHit): array {
                $sql = str_replace('{HOLIDAYS}',
                    bakery_watcher_orders_holiday_sql($ctx['params']['d28ago'], $ctx['params']['today']), $staleSql);
                return bakery_watcher_orders_run($db, $ctx, $sql, $staleHit);
            },
            'limit' => 8,
        ],

        'orders_standard_mix_template' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-26',
            'evidence' => 'question',
            'window' => 'anytime',
            'protected' => false,
            'group' => 'orders_vs_kept',
            'requires' => array_values(array_unique(array_merge(['standing_orders', 'pan_dulce_product_quantity_standards',
                'products', 'dough_types', 'product_lines', 'customers', 'daily_orders', 'daily_order_items',
                'dated_route_removals'], bakery_watcher_facts_requires('not_carry', 'customer_absent', 'has_goods')))),
            // One grouped question instead of a card per store: 5+ active real
            // stores whose Pan Dulce standing order on a weekday is exactly the
            // system's standard mix (same products, same quantity on each; see
            // $mixSql). The numbers say whether it behaves like a real order: the
            // share of their dated orders on those weekdays over the last 42
            // clean days that nobody edited, the share of the ordered Pan Dulce
            // the stores kept on confirmed stops (a sample: only confirmed stops
            // record pieces left), and the share of these stores' route removals
            // made between 2 and 4 pm on the delivery day. No money: nothing here
            // is a loss. If no dated order with bread was written in the last 2
            // weeks while the 2 before had some, order entry stopped: no source data.
            'run' => static function (PDO $db, array $ctx) use ($mixSql, $breadOrdersSource): array {
                bakery_watcher_orders_require_source($db, $ctx, 'dated orders with bread', $breadOrdersSource);
                $days = bakery_watcher_orders_clean_days($ctx['params']['today'], 42);
                if ($days === []) {
                    return [];
                }
                $sql = str_replace('{DAYS}', "'" . implode("', '", $days) . "'", $mixSql);
                // Days whose Pacific UTC offset differs from today's (daylight saving).
                $tz = bakery_watcher_timezone();
                $todayOffset = (new DateTimeImmutable($ctx['params']['today'] . ' 12:00', $tz))->getOffset();
                $shiftDays = [];
                $shiftHours = 0;
                foreach ($days as $d) {
                    $off = (new DateTimeImmutable($d . ' 12:00', $tz))->getOffset();
                    if ($off !== $todayOffset) {
                        $shiftDays[] = $d;
                        $shiftHours = intdiv($off - $todayOffset, 3600);
                    }
                }
                $sql = str_replace(['{SHIFT_DAYS}', '{SHIFT_HOURS}'],
                    [$shiftDays === [] ? "'1970-01-01'" : "'" . implode("', '", $shiftDays) . "'", (string)$shiftHours], $sql);
                $since = (string)end($days);
                return bakery_watcher_orders_run($db, $ctx, $sql, static function (array $r) use ($since): ?array {
                    $orders = (int)$r['orders_n'];
                    if ($orders === 0) {
                        return null;
                    }
                    $confirmed = (int)$r['confirmed_n'];
                    $removed = (int)$r['removed_n'];
                    $example = (int)($r['example_id'] ?? 0);
                    return [
                        'subject' => 'template:pan_dulce_standards',
                        'params' => [
                            'stores' => bakery_watcher_num($r['stores']),
                            'store_days' => bakery_watcher_num($r['store_days']),
                            'template_lines' => bakery_watcher_num($r['template_lines']),
                            'pieces' => bakery_watcher_num($r['pieces']),
                            'since_day' => $since,
                            'orders_n' => bakery_watcher_num($orders),
                            'unchanged_share' => bakery_watcher_pct((int)$r['unchanged_n'] / $orders),
                            'confirmed_n' => bakery_watcher_num($confirmed),
                            'kept_share' => $confirmed > 0 && (float)$r['conf_ordered'] > 0
                                ? bakery_watcher_pct(max(0.0, (float)$r['conf_kept']) / (float)$r['conf_ordered']) : '0%',
                            'removed_n' => bakery_watcher_num($removed),
                            'removed_afternoon' => bakery_watcher_num($r['afternoon_n'] ?? 0),
                            'removed_afternoon_share' => $removed > 0
                                ? bakery_watcher_pct((int)$r['afternoon_n'] / $removed) : '0%',
                        ],
                        'link' => $example > 0 ? 'standing_orders_manager.php?customer_id=' . $example : 'standing_orders_manager.php',
                        'score' => (float)$r['store_days'],
                    ];
                });
            },
            'limit' => 1,
        ],

        'orders_bulk_change' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Synthetic stores no longer count toward the 10 stores.',
            'evidence' => 'verified',
            'window' => 'before_bake',
            'group' => 'late_changes',
            'requires' => ['operational_events', 'users', 'customers'],
            // One staff login changed 10+ real stores' quantities for the same
            // upcoming delivery date on one day, within the last 3 days. Bot-account
            // edits are left to the system area, and synthetic SF Baker stores are
            // not counted.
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
                JOIN users u ON u.id = e.actor_user_id AND " . bakery_watcher_sql_human_user('u') . "
                LEFT JOIN customers cu ON cu.id = e.customer_id
                WHERE e.event_type = 'daily_order_quantity_changed'
                  AND e.occurred_at >= NOW() - INTERVAL 3 DAY
                  AND e.operational_date >= :today
                  AND COALESCE(e.actor_type, '') <> 'bot'
                  AND (e.customer_id IS NULL OR {$realCu})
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
                    'pieces' => (int)$r['moved_pieces'],
                    'act_by' => $date,
                    'entities' => ['user' => (int)$r['actor_user_id'], 'day' => $date],
                ];
            },
            'limit' => 5,
        ],

        'orders_activity_changes' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Changes on synthetic stores are no longer counted; the late count is changes for today or tomorrow only (edits to past days are corrections).',
            'evidence' => 'context',
            'window' => 'now',
            'group' => 'today_feed',
            'requires' => ['operational_events', 'users', 'customers'],
            // Order changes recorded today on real stores, split by who made them.
            // The late count (param after_cutoff) is changes for today's or
            // tomorrow's delivery, i.e. on D-1 or the day itself. Edits to past
            // days are corrections after delivery, not late changes, and archive
            // retirements are left out.
            'sql' => "
                SELECT COUNT(*) AS changes, COUNT(DISTINCT e.customer_id) AS stores,
                       SUM(CASE WHEN COALESCE(u.is_bot, 0) = 1 OR e.actor_type = 'bot' THEN 1 ELSE 0 END) AS by_bot,
                       SUM(CASE WHEN COALESCE(u.is_bot, 0) = 0 AND COALESCE(e.actor_type, '') <> 'bot'
                                 AND (e.actor_type = 'customer' OR e.event_type LIKE 'portal%') THEN 1 ELSE 0 END) AS by_store,
                       SUM(CASE WHEN COALESCE(u.is_bot, 0) = 0 AND COALESCE(e.actor_type, '') NOT IN ('bot', 'customer', 'system')
                                 AND e.event_type NOT LIKE 'portal%' AND COALESCE(e.actor_role, '') <> 'cron' THEN 1 ELSE 0 END) AS by_staff,
                       SUM(CASE WHEN e.operational_date >= DATE(e.occurred_at)
                                 AND e.operational_date <= DATE(e.occurred_at) + INTERVAL 1 DAY
                                 AND NOT (e.event_type = 'daily_order_cleared'
                                          AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.reason')), '') = 'customer_inactive')
                                THEN 1 ELSE 0 END) AS after_cutoff
                FROM operational_events e
                LEFT JOIN users u ON u.id = e.actor_user_id
                LEFT JOIN customers cu ON cu.id = e.customer_id
                WHERE e.occurred_at >= TIMESTAMP(:today)
                  AND e.event_type IN ('daily_order_quantity_changed', 'daily_order_item_added', 'daily_order_cleared',
                                       'daily_order_day_skipped', 'daily_order_day_unskipped', 'portal_daily_changed',
                                       'portal_standing_changed', 'portal_delivery_skipped', 'portal_delivery_unskipped',
                                       'portal_pause_created', 'portal_pause_removed', 'portal_change_requested',
                                       'standing_order_restored')
                  AND (e.customer_id IS NULL OR {$realCu})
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
                    'entities' => ['day' => $today],
                ];
            },
            'limit' => 1,
        ],

        'orders_activity_book' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'No driver now means no working driver (a stop on an archived driver needs one); stops removed for the day are counted apart; money is order value, so it no longer drops as stops close.',
            'evidence' => 'context',
            'window' => 'now',
            'group' => 'today_feed',
            'requires' => array_values(array_unique(array_merge(['daily_orders', 'daily_order_items', 'customers', 'products',
                'dough_types'], bakery_watcher_facts_requires('has_positive_qty', 'needs_driver', 'removed_for_day', 'delivered')))),
            // Today's and tomorrow's book in ordered pieces and order value (quantity
            // x stored price, so the money does not drop as closeout rewrites
            // line_total to the delivered amount), split into Pan
            // Dulce (line 2), Sour Flour (line 1) and the rest. An order is in the
            // book when it has bread or an open special order. "No driver" is the
            // operational test (bakery_watcher_sql_needs_driver): the store wants
            // the delivery and no working driver holds the stop, so a stop left on
            // an archived driver still needs one (GW-2, GW-3). Stops a manager or
            // driver took off the route for that day are a decision, not a gap, but
            // their pieces still count in the book, so they are shown apart.
            // Delivered is any of the three delivery signals. Flags are worked out
            // per order first and summed outside (MySQL 8 grouping rule).
            'sql' => "
                WITH od AS (
                  SELECT o.id, o.order_date,
                         {$deliveredO} AS delivered,
                         " . bakery_watcher_sql_needs_driver('o') . " AS needs,
                         " . bakery_watcher_sql_removed_for_day('o') . " AS removed
                  FROM daily_orders o
                  JOIN customers cu ON cu.id = o.customer_id AND {$realCu}
                  WHERE o.order_date BETWEEN :today AND :tomorrow
                    AND {$positiveO}
                ),
                g AS (
                  SELECT i.daily_order_id,
                         SUM(i.quantity) AS units,
                         SUM(CASE WHEN dt.product_line_id = 2 THEN i.quantity ELSE 0 END) AS pan_dulce,
                         SUM(CASE WHEN dt.product_line_id = 1 THEN i.quantity ELSE 0 END) AS sour_flour,
                         SUM({$bookedI}) AS dollars
                  FROM od
                  JOIN daily_order_items i ON i.daily_order_id = od.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
                  JOIN products p ON p.id = i.product_id
                  LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
                  GROUP BY i.daily_order_id
                )
                SELECT od.order_date, COUNT(*) AS stores, SUM(COALESCE(g.units, 0)) AS units,
                       SUM(COALESCE(g.pan_dulce, 0)) AS pan_dulce, SUM(COALESCE(g.sour_flour, 0)) AS sour_flour,
                       SUM(COALESCE(g.units, 0)) - SUM(COALESCE(g.pan_dulce, 0)) - SUM(COALESCE(g.sour_flour, 0)) AS other_units,
                       SUM(COALESCE(g.dollars, 0)) AS dollars, SUM(od.delivered) AS delivered,
                       SUM(CASE WHEN od.needs = 1 THEN COALESCE(g.units, 0) ELSE 0 END) AS unrouted_units,
                       SUM(od.needs) AS unrouted_orders,
                       SUM(CASE WHEN od.removed = 1 THEN COALESCE(g.units, 0) ELSE 0 END) AS removed_units,
                       SUM(od.removed) AS removed_orders
                FROM od
                LEFT JOIN g ON g.daily_order_id = od.id
                GROUP BY od.order_date",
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
                        'removed_pieces' => bakery_watcher_num($r['removed_units']),
                        'removed_orders' => bakery_watcher_num($r['removed_orders']),
                    ],
                    'link' => 'daily_orders.php?date=' . $date,
                    'score' => $date === $ctx['params']['today'] ? 2 : 1,
                    'entities' => ['day' => $date],
                ];
            },
            'limit' => 2,
        ],
    ];
}
