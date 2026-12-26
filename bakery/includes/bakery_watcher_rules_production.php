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
 * - Laura's kitchen list is not re-raised: the owner chose not to record
 *   the production plan (bakery_operating_floor_untracked_types).
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

function bakery_watcher_rules_production(): array
{
    // Per store, last 28 days, confirmed stops of active real stores. All
    // stops count for stale share; ordered/left/kept use only stops that are
    // not carry copies (nc_*). Shared by three rules so they agree.
    $storeSql = "
WITH cf AS (
  SELECT DISTINCT target_daily_order_id FROM route_carry_forwards
  WHERE status = 'active' AND outcome IN ('carried', 'restored')
    AND target_date BETWEEN :d28ago AND :yesterday),
conf AS (
  SELECT do.id, do.customer_id, COALESCE(do.unallocated_delivered_pieces, 0) un, COALESCE(do.credits_taken_back, 0) ctb,
    CASE WHEN cf.target_daily_order_id IS NULL THEN 0 ELSE 1 END is_carry
  FROM daily_orders do
  JOIN customers c ON c.id = do.customer_id
  LEFT JOIN cf ON cf.target_daily_order_id = do.id
  WHERE do.order_date BETWEEN :d28ago AND :yesterday
    AND do.delivery_confirmed_at IS NOT NULL
    AND c.sfb_origin = 'human' AND c.archived_at IS NULL AND c.is_active = 1),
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
    COUNT(*) visits,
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
SELECT flag.*, c.name store
FROM flag JOIN customers c ON c.id = flag.customer_id";

    $carryStoreTables = ['daily_orders', 'daily_order_items', 'customers', 'products', 'dough_types', 'route_carry_forwards'];

    return [
        'production_store_stale_returns' => [
            'kind' => 'risk',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => $carryStoreTables,
            'sql' => $storeSql . "\nWHERE flag.stale_flag = 1",
            'hit' => static function (array $r, array $ctx): ?array {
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
                    ],
                    'link' => 'standing_orders_manager.php?customer_id=' . (int)$r['customer_id'],
                    'score' => (float)$r['credit_usd'],
                ];
            },
        ],

        'production_standing_above_take' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => $carryStoreTables,
            // Stores already on the stale-returns card are left out: one card per store.
            'sql' => $storeSql . "\nWHERE flag.stale_flag = 0 AND flag.nc_visits >= 4
  AND flag.nc_ordered - (flag.nc_left - flag.nc_stale) >= 150
  AND (flag.nc_left - flag.nc_stale) <= 0.70 * flag.nc_ordered",
            'limit' => 10,
            'hit' => static function (array $r, array $ctx): ?array {
                $ordered = (int)$r['nc_ordered'];
                if ($ordered <= 0) {
                    return null;
                }
                $kept = max(0, (int)$r['nc_left'] - (int)$r['nc_stale']);
                $share = $kept / $ordered;
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => trim((string)$r['store']),
                        'kept_pieces' => bakery_watcher_num($kept),
                        'ordered_pieces' => bakery_watcher_num($ordered),
                        'kept_share' => bakery_watcher_pct($share),
                        'visits' => bakery_watcher_num($r['nc_visits']),
                        'per_visit_gap' => bakery_watcher_num(round(($ordered - $kept) / max(1, (int)$r['nc_visits']))),
                    ],
                    'severity' => $share <= 0.5 ? 2 : 1,
                    'link' => 'standing_orders_manager.php?customer_id=' . (int)$r['customer_id'],
                    'score' => (float)($ordered - $kept),
                ];
            },
        ],

        'production_store_takes_more' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => $carryStoreTables,
            // Stores on the stale-returns card are left out: that card already
            // shows ordered against left and asks the driver to stop topping up.
            'sql' => $storeSql . "\nWHERE flag.stale_flag = 0 AND flag.nc_visits >= 3
  AND flag.nc_left - flag.nc_ordered >= 120
  AND flag.nc_left - flag.nc_ordered >= 0.2 * flag.nc_ordered",
            'hit' => static function (array $r, array $ctx): ?array {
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
                    ],
                    'severity' => $staleShare >= 0.15 ? 2 : 1,
                    'link' => 'customer_record.php?customer_id=' . (int)$r['customer_id'],
                    'score' => (float)($left - $ordered),
                ];
            },
        ],

        'production_bake_to_what_sells' => [
            'kind' => 'idea',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'products', 'dough_types', 'route_carry_forwards'],
            'sql' => "
WITH cf AS (
  SELECT DISTINCT target_daily_order_id FROM route_carry_forwards
  WHERE status = 'active' AND outcome IN ('carried', 'restored')
    AND target_date BETWEEN :d28ago AND :yesterday),
stops AS (
  SELECT do.id, do.order_date, do.delivery_confirmed_at,
    COALESCE(do.unallocated_delivered_pieces, 0) un, COALESCE(do.credits_taken_back, 0) ctb
  FROM daily_orders do
  JOIN customers c ON c.id = do.customer_id AND c.sfb_origin = 'human'
  LEFT JOIN cf ON cf.target_daily_order_id = do.id
  WHERE do.order_date BETWEEN :d28ago AND :yesterday AND cf.target_daily_order_id IS NULL),
ord AS (
  SELECT i.daily_order_id, SUM(i.quantity) ordered_pd, SUM(COALESCE(i.delivered_quantity, 0)) pd_lines_left
  FROM daily_order_items i
  JOIN products p ON p.id = i.product_id AND p.counted_separately = 0
  JOIN dough_types d ON d.id = p.dough_type_id AND d.product_line_id = 2
  WHERE i.daily_order_id IN (SELECT id FROM stops WHERE delivery_confirmed_at IS NOT NULL) AND i.is_store_credit = 0
  GROUP BY i.daily_order_id
  HAVING SUM(i.quantity) > 0),
wd AS (
  SELECT DAYOFWEEK(s.order_date) dow, COUNT(*) n_all, SUM(s.delivery_confirmed_at IS NOT NULL) n_conf,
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
  FROM wd) t
WHERE t.stops >= 40 AND t.kept <= 0.85 * t.ordered_pd",
            'hit' => static function (array $r, array $ctx): ?array {
                $ordered = (int)$r['ordered_pd'];
                if ($ordered <= 0 || (string)($r['worst'] ?? '') === '') {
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
                ];
            },
        ],

        'production_next_bake_glance' => [
            'kind' => 'activity',
            'cadence' => 'daily',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'products', 'dough_types', 'route_carry_forwards', 'standing_orders'],
            // Reuses the app's demand helper for tomorrow (dated beats standing,
            // pauses, empty dated orders); the usual is the median of the last
            // 4 same weekdays from dated orders, without carry copies.
            'run' => static function (PDO $db, array $ctx): array {
                require_once __DIR__ . '/demand_review.php';
                require_once __DIR__ . '/production_cadence.php';
                $p = $ctx['params'];
                $next = (string)$p['tomorrow'];
                $lineOf = [];
                foreach ($db->query('SELECT p.id, COALESCE(dt.product_line_id, 0) line_id FROM products p
                        LEFT JOIN dough_types dt ON dt.id = p.dough_type_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $lineOf[(int)$row['id']] = (int)$row['line_id'];
                }
                $nextPieces = [1 => 0, 2 => 0, 4 => 0];
                $pdStores = [];
                foreach (bakery_operating_demand_lines($db, $next) as $line) {
                    $lid = $lineOf[(int)$line['product_id']] ?? 0;
                    $qty = (int)$line['quantity'];
                    if ($qty <= 0 || !isset($nextPieces[$lid])) {
                        continue;
                    }
                    $nextPieces[$lid] += $qty;
                    if ($lid === 2) {
                        $pdStores[(int)$line['customer_id']] = true;
                    }
                }
                $base = new DateTimeImmutable($next);
                $past = [];
                foreach ([7, 14, 21, 28] as $back) {
                    $past[] = $base->modify('-' . $back . ' days')->format('Y-m-d');
                }
                $stmt = $db->prepare("
SELECT do.order_date, COALESCE(dt.product_line_id, 0) line_id, SUM(i.quantity) pieces
FROM daily_orders do
JOIN customers c ON c.id = do.customer_id
JOIN daily_order_items i ON i.daily_order_id = do.id
JOIN products p ON p.id = i.product_id
LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
LEFT JOIN (SELECT DISTINCT target_daily_order_id FROM route_carry_forwards
           WHERE status = 'active' AND outcome IN ('carried', 'restored') AND target_date IN (?, ?, ?, ?)) cf
  ON cf.target_daily_order_id = do.id
WHERE do.order_date IN (?, ?, ?, ?) AND i.is_store_credit = 0 AND i.quantity > 0
  AND c.sfb_origin = 'human' AND cf.target_daily_order_id IS NULL
GROUP BY do.order_date, COALESCE(dt.product_line_id, 0)");
                $stmt->execute(array_merge($past, $past));
                $byDay = [];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $byDay[(int)$row['line_id']][(string)$row['order_date']] = (int)$row['pieces'];
                }
                $usual = [];
                foreach (array_keys($nextPieces) as $lid) {
                    $vals = [];
                    foreach ($past as $d) {
                        $vals[] = $byDay[$lid][$d] ?? 0;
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
                    'subject' => 'day:' . $p['today'],
                    'params' => [
                        'next_day' => $next,
                        'pd_pieces' => bakery_watcher_num($nextPieces[2]),
                        'pd_stores' => bakery_watcher_num(count($pdStores)),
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
                ]];
            },
        ],

        'production_kitchen_today' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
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
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['operational_events', 'customers'],
            // The bake for day D starts around midday on D-1 (Mix opens about
            // 11:00-12:00), so only changes from noon of D-1 on count here.
            'sql' => "
SELECT x.* FROM (
  SELECT e.operational_date delivery_date,
    COUNT(DISTINCT e.customer_id) stores, COUNT(*) changes, SUM(e.actor_type = 'human') human_changes,
    SUM(COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.new_quantity')) AS SIGNED),
                 CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.quantity')) AS SIGNED), 0)
        - COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.old_quantity')) AS SIGNED), 0)) net_pieces,
    SUM(ABS(COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.new_quantity')) AS SIGNED),
                     CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.quantity')) AS SIGNED), 0)
        - COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.old_quantity')) AS SIGNED), 0))) moved_pieces,
    MIN(e.occurred_at) first_change_at, MAX(e.occurred_at) last_change_at
  FROM operational_events e
  JOIN customers c ON c.id = e.customer_id
  WHERE e.event_type IN ('daily_order_quantity_changed', 'daily_order_item_added')
    AND e.operational_date BETWEEN DATE_SUB(:today, INTERVAL 2 DAY) AND :tomorrow
    AND e.occurred_at >= TIMESTAMP(DATE_SUB(e.operational_date, INTERVAL 1 DAY), '12:00:00')
    AND c.sfb_origin = 'human'
  GROUP BY e.operational_date) x
WHERE x.moved_pieces >= 24
ORDER BY x.delivery_date DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                $moved = (int)$r['moved_pieces'];
                $net = (int)$r['net_pieces'];
                $upcoming = (string)$r['delivery_date'] >= (string)$ctx['params']['today'];
                return [
                    'subject' => 'date:' . $r['delivery_date'],
                    'params' => [
                        'delivery_day' => (string)$r['delivery_date'],
                        'moved_pieces' => bakery_watcher_num($moved),
                        'net_pieces' => ($net > 0 ? '+' : '') . bakery_watcher_num($net),
                        'stores' => bakery_watcher_num($r['stores']),
                        'changes' => bakery_watcher_num($r['changes']),
                        'human_changes' => bakery_watcher_num($r['human_changes']),
                        'change_day' => substr((string)$r['first_change_at'], 0, 10),
                        'first_time' => substr((string)$r['first_change_at'], 11, 5),
                        'last_time' => substr((string)$r['last_change_at'], 11, 5),
                    ],
                    'severity' => ($upcoming && $moved >= 500) ? 3 : 2,
                    'link' => 'daily_orders.php?date=' . $r['delivery_date'],
                    'score' => (float)$moved,
                ];
            },
        ],

        'production_dough_missing_formula' => [
            'kind' => 'improvement',
            'cadence' => 'daily',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'products', 'dough_types', 'formula_ingredients'],
            // One note for the set of doughs: a new subject (and a fresh
            // note) only when the set changes.
            'sql' => "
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
  WHERE do.order_date BETWEEN :today AND DATE_ADD(:today, INTERVAL 6 DAY)
    AND i.is_store_credit = 0 AND i.quantity > 0 AND c.sfb_origin = 'human'
    AND f.dough_type_id IS NULL AND d.product_line_id <> 5
  GROUP BY d.id, d.name) x
HAVING COUNT(*) > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'doughs:' . substr((string)$r['dough_ids'], 0, 100),
                    'params' => [
                        'doughs' => bakery_watcher_num($r['doughs']),
                        'pieces' => bakery_watcher_num($r['pieces']),
                        'dough_list' => (string)$r['dough_list'],
                    ],
                    'link' => 'formulas.php?dough_type=' . (int)$r['top_dough_id'],
                    'score' => (float)$r['pieces'],
                ];
            },
        ],

        'production_ingredient_costs_missing' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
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
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['products', 'dough_types', 'daily_orders', 'daily_order_items', 'customers'],
            // Ask once: clears for good as soon as any product has make-ahead days.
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
          AND i.quantity > 0 AND i.is_store_credit = 0 AND c.sfb_origin = 'human') o ON o.product_id = p.id) x
WHERE x.any_set = 0 AND x.products_ordered > 0",
            'hit' => static function (array $r, array $ctx): ?array {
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
