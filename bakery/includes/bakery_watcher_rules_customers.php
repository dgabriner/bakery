<?php
/**
 * Bakery Watcher rules: customers, leads and messages to stores (claim #304).
 *
 * Every rule reads only. Shared hygiene:
 * - Synthetic SF Baker accounts are dropped (COALESCE(sfb_origin, 'human') <> 'synthetic',
 *   the same test as bakery_sfb_ops_origin_clause()).
 * - Bread means a dated line with quantity > 0 that is not store credit (the
 *   bakery_order_goods_only_sql rule). Dated orders beat standing orders.
 * - Bread Education learners (sf_baker_enabled = 1 with no bread) are not stores.
 * - TIMESTAMP columns compare with NOW(); DATE columns with the bound :today family.
 * - A named parameter appears once per statement (native prepares); a date
 *   needed twice comes from a one-row CTE p.
 * - Store names only; a name that is really a phone number is shown as #id.
 * - Route, delivery, carry, pause and goods tests come from the shared
 *   definitions in bakery_watcher_facts.php. Upcoming days ask the operational
 *   question (a working driver); look-backs ask the historical one (was it on
 *   a driver's list that day).
 * - "Stores with bread" in a look-back means a goods order on a driver's list
 *   or delivered, not a carry copy: an order alone does not prove a visit.
 * - A rule whose source went empty for its period (it had data in the period
 *   before) throws 'no source data', so the engine keeps the old notes
 *   instead of clearing them. A database with no data in either period (a
 *   new install, the near-empty test database) has nothing to report and
 *   no notes to keep, so the rule simply finds nothing.
 *
 * Text: watcher.r.<id>.name / title / why / do in lang/en.php and lang/es.php.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/bakery_watcher_facts.php';

/**
 * The goods orders of stores that really had bread on a route in the window:
 * on a driver's list that day (historical, skipped stops left out) or
 * delivered, never a carry copy. One row per order. The GROUP BY keeps one
 * row per order and makes MariaDB materialize the set before it is joined;
 * merged into an outer join, its EXISTS tests ran about 10x slower.
 *
 * The bounds are columns of the caller's one-row CTE p (for example p.f28),
 * so each date param is bound once per statement.
 */
function bakery_watcher_customers_routed_bread_sql(string $fromCol, string $toCol): string
{
    return "SELECT d.id, d.customer_id
  FROM p
  JOIN daily_orders d ON d.order_date >= {$fromCol} AND d.order_date < {$toCol}
  WHERE " . bakery_watcher_sql_has_goods('d') . "
    AND " . bakery_watcher_sql_not_carry('d') . "
    AND (" . bakery_watcher_sql_assigned_ever('d') . ' OR ' . bakery_watcher_sql_delivered('d') . ')
  GROUP BY d.id, d.customer_id';
}

/** A store or lead name fit for a sentence: one line, short, never a phone number. */
function bakery_watcher_customers_name($name, $id): string
{
    $clean = trim((string)preg_replace('/\s+/u', ' ', (string)$name));
    if ($clean === '' || preg_match('/\d[\d\s().-]{5,}\d/', $clean)) {
        return '#' . (int)$id;
    }
    return function_exists('mb_substr') ? mb_substr($clean, 0, 60) : substr($clean, 0, 60);
}

/** @return array<string, array<string, mixed>> */
function bakery_watcher_rules_customers(): array
{
    return [
        // A new store (first bread in the last six weeks) whose bread days are
        // not covered by a driver: past bread days with no stop, or upcoming
        // dated bread on a weekday with no working driver and no standing route
        // on a working driver. A day a manager took off the route, a day the
        // store skipped or paused, and a stop a driver skipped are decisions,
        // not gaps, and are left out. Carry copies are not bread days.
        'customers_onboarding_stalled' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Says working driver (GW-2/GW-3); urgent only when a day due by tomorrow lost its driver or is off the regular order, not for weekdays that never had a route.',
            'evidence' => 'verified',
            'window' => 'before_bake',
            'group' => 'standing_vs_routes',
            'requires' => array_values(array_unique(array_merge(
                ['customers', 'field_audit', 'daily_orders', 'daily_order_items', 'standing_orders', 'standing_routes', 'drivers'],
                bakery_watcher_facts_requires('needs_driver', 'assigned_ever', 'delivered', 'not_carry', 'customer_absent', 'removed_for_day')
            ))),
            'limit' => 8,
            'sql' => "WITH p AS (SELECT :d42ago AS since42, :today AS t, :tomorrow AS t1, :d7ahead AS ahead),
created AS (
  SELECT fa.entity_id AS customer_id, MIN(fa.created_at) AS created_at
  FROM field_audit fa
  WHERE fa.entity_type = 'customer' AND fa.action = 'create'
  GROUP BY fa.entity_id),
cand AS (
  SELECT c.id, c.name, cr.created_at
  FROM customers c
  CROSS JOIN p
  LEFT JOIN created cr ON cr.customer_id = c.id
  WHERE c.is_active = 1 AND c.archived_at IS NULL AND " . bakery_watcher_sql_real_customer('c') . "
    AND EXISTS (SELECT 1 FROM daily_orders d
                WHERE d.customer_id = c.id AND d.order_date >= p.since42 AND d.order_date < p.ahead
                  AND " . bakery_watcher_sql_has_goods('d') . ")
    AND NOT EXISTS (SELECT 1 FROM daily_orders d
                WHERE d.customer_id = c.id AND d.order_date < p.since42
                  AND " . bakery_watcher_sql_has_goods('d') . ")),
ord AS (
  SELECT d.id, d.customer_id, d.order_date,
         (" . bakery_watcher_sql_removed_for_day('d') . "
          OR " . bakery_watcher_sql_customer_absent('d.customer_id', 'd.order_date') . ") AS dropped,
         (" . bakery_watcher_sql_assigned_ever('d', true) . "
          OR " . bakery_watcher_sql_delivered('d') . ") AS had_stop,
         (" . bakery_watcher_sql_needs_driver('d') . "
          AND NOT " . bakery_watcher_sql_delivered('d') . "
          AND NOT EXISTS (SELECT 1 FROM standing_routes sr JOIN drivers sd ON sd.id = sr.driver_id
                          WHERE sr.customer_id = d.customer_id
                            AND " . bakery_watcher_sql_standing_day('sr.day_of_week', 'd.order_date') . "
                            AND " . bakery_watcher_sql_driver_working('sd') . ")) AS gap,
         (EXISTS (SELECT 1 FROM standing_routes sr JOIN drivers sd ON sd.id = sr.driver_id
                  WHERE sr.customer_id = d.customer_id
                    AND " . bakery_watcher_sql_standing_day('sr.day_of_week', 'd.order_date') . "
                    AND NOT " . bakery_watcher_sql_driver_working('sd') . ")
          OR EXISTS (SELECT 1 FROM daily_order_assignments a JOIN drivers ad ON ad.id = a.driver_id
                     WHERE a.daily_order_id = d.id AND a.delivery_date = d.order_date
                       AND COALESCE(a.delivery_status, '') <> 'cancelled'
                       AND NOT " . bakery_watcher_sql_driver_working('ad') . ")
          OR NOT EXISTS (SELECT 1 FROM standing_orders so
                         WHERE so.customer_id = d.customer_id AND so.quantity > 0
                           AND " . bakery_watcher_sql_standing_day('so.day_of_week', 'd.order_date') . ")) AS lost_cover
  FROM cand
  JOIN daily_orders d ON d.customer_id = cand.id
  WHERE " . bakery_watcher_sql_has_positive_qty('d') . "
    AND " . bakery_watcher_sql_not_carry('d') . "),
gs AS (
  SELECT d.id, SUM(" . bakery_watcher_sql_goods_qty('i') . ") AS pcs
  FROM cand
  JOIN daily_orders d ON d.customer_id = cand.id
  JOIN daily_order_items i ON i.daily_order_id = d.id
  GROUP BY d.id),
g AS (
  SELECT cand.id AS customer_id, cand.name,
         DATE(cand.created_at) AS created_on,
         MIN(o.order_date) AS first_bread,
         COUNT(CASE WHEN o.order_date < p.t AND o.dropped = 0 THEN 1 END) AS bread_days,
         COUNT(CASE WHEN o.order_date < p.t AND o.dropped = 0 AND o.had_stop = 0 THEN 1 END) AS no_stop_days,
         COUNT(CASE WHEN o.order_date >= p.t AND o.order_date < p.ahead AND o.gap = 1 THEN 1 END) AS next_gap_days,
         COALESCE(SUM(CASE WHEN o.order_date >= p.t AND o.order_date < p.ahead AND o.gap = 1 THEN COALESCE(gs.pcs, 0) END), 0) AS next_gap_pcs,
         MIN(CASE WHEN o.order_date >= p.t AND o.order_date < p.ahead AND o.gap = 1 THEN o.order_date END) AS first_gap_day,
         COUNT(CASE WHEN o.order_date >= p.t AND o.order_date <= p.t1 AND o.gap = 1 AND o.lost_cover = 1 THEN 1 END) AS lost_soon
  FROM cand
  CROSS JOIN p
  JOIN ord o ON o.customer_id = cand.id
  LEFT JOIN gs ON gs.id = o.id
  GROUP BY cand.id, cand.name, cand.created_at, p.t, p.t1, p.ahead),
sod AS (
  SELECT so.customer_id, COUNT(DISTINCT CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END) AS order_days
  FROM standing_orders so
  JOIN cand ON cand.id = so.customer_id
  WHERE so.quantity > 0
  GROUP BY so.customer_id),
srd AS (
  SELECT sr.customer_id, COUNT(DISTINCT CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END) AS route_days
  FROM standing_routes sr
  JOIN cand ON cand.id = sr.customer_id
  JOIN drivers sd ON sd.id = sr.driver_id
  WHERE " . bakery_watcher_sql_driver_working('sd') . "
  GROUP BY sr.customer_id)
SELECT g.*, COALESCE(sod.order_days, 0) AS order_days, COALESCE(srd.route_days, 0) AS route_days
FROM g
LEFT JOIN sod ON sod.customer_id = g.customer_id
LEFT JOIN srd ON srd.customer_id = g.customer_id
ORDER BY g.customer_id",
            'hit' => static function (array $r, array $ctx): ?array {
                $breadDays = (int)$r['bread_days'];
                $noStop = (int)$r['no_stop_days'];
                $gapDays = (int)$r['next_gap_days'];
                $gapPcs = (int)$r['next_gap_pcs'];
                // A real setup gap, not one missed day: upcoming bread with no
                // working driver, or at least 2 and a quarter of past bread days with no stop.
                $badPast = $noStop >= 2 && $noStop * 4 >= $breadDays;
                if ($gapDays === 0 && !$badPast) {
                    return null;
                }
                $firstBread = (string)$r['first_bread'];
                $start = $r['created_on'] !== null && (string)$r['created_on'] < $firstBread ? (string)$r['created_on'] : $firstBread;
                $id = (int)$r['customer_id'];
                $firstGap = $gapDays > 0 && $r['first_gap_day'] !== null ? (string)$r['first_gap_day'] : null;
                $hit = [
                    'subject' => 'customer:' . $id,
                    'params' => [
                        'name' => bakery_watcher_customers_name($r['name'], $id),
                        'start_day' => $start,
                        'order_days' => bakery_watcher_num($r['order_days']),
                        'route_days' => bakery_watcher_num($r['route_days']),
                        'bread_days' => bakery_watcher_num($breadDays),
                        'no_stop_days' => bakery_watcher_num($noStop),
                        'next_gap_days' => bakery_watcher_num($gapDays),
                        'next_gap_pcs' => bakery_watcher_num($gapPcs),
                    ],
                    // Urgent only when a day due today or tomorrow lost its
                    // cover: its standing route or dated stop sits on an archived
                    // driver (GW-2/GW-3), or it is dated bread on a weekday the
                    // regular order does not cover. A regular-order weekday that
                    // never had a standing route stays at 2: that pattern recurs
                    // every week and waits on an owner answer (handoff 12, Q4).
                    'severity' => (int)$r['lost_soon'] > 0 ? 3 : 2,
                    'link' => 'customer_record.php?customer_id=' . $id,
                    'score' => $gapPcs + 50 * $noStop,
                    'entities' => ['customer' => $id],
                ];
                if ($firstGap !== null) {
                    $hit['act_by'] = $firstGap;
                    $hit['pieces'] = $gapPcs;
                    $hit['entities']['day'] = $firstGap;
                }
                return $hit;
            },
        ],

        // An account added more than a week ago that has never had an order
        // with bread or an open special order, at any date (dated zeros and
        // empty headers do not count). Bread Education learners are not stores,
        // and a sign-up still waiting for a manager OK belongs to
        // customers_signup_waiting, so both are left out.
        'customers_never_started' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Special orders count as a start; sign-ups waiting for OK are left to customers_signup_waiting.',
            'evidence' => 'question',
            'window' => 'anytime',
            'requires' => array_values(array_unique(array_merge(
                ['customers', 'field_audit', 'daily_orders', 'standing_orders', 'lead_signups'],
                bakery_watcher_facts_requires('has_positive_qty')
            ))),
            'limit' => 6,
            'sql' => "WITH created AS (
  SELECT fa.entity_id AS customer_id, MIN(fa.created_at) AS created_at
  FROM field_audit fa
  WHERE fa.entity_type = 'customer' AND fa.action = 'create'
  GROUP BY fa.entity_id),
sod AS (
  SELECT so.customer_id, COUNT(DISTINCT CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END) AS order_days
  FROM standing_orders so
  WHERE so.quantity > 0
  GROUP BY so.customer_id)
SELECT c.id AS customer_id, c.name, DATE(cr.created_at) AS created_on,
       TIMESTAMPDIFF(DAY, cr.created_at, NOW()) AS age_days,
       COALESCE(sod.order_days, 0) AS order_days
FROM customers c
LEFT JOIN created cr ON cr.customer_id = c.id
LEFT JOIN sod ON sod.customer_id = c.id
WHERE c.is_active = 1 AND c.archived_at IS NULL AND " . bakery_watcher_sql_real_customer('c') . "
  AND COALESCE(c.sf_baker_enabled, 0) = 0
  AND (cr.created_at IS NULL OR cr.created_at < NOW() - INTERVAL 7 DAY)
  AND NOT EXISTS (SELECT 1 FROM daily_orders d
                  WHERE d.customer_id = c.id AND " . bakery_watcher_sql_has_positive_qty('d') . ")
  AND NOT EXISTS (SELECT 1 FROM lead_signups s
                  WHERE s.customer_id = c.id AND s.completed_at IS NOT NULL AND s.confirmed_at IS NULL)
ORDER BY c.id",
            'hit' => static function (array $r, array $ctx): ?array {
                if ($r['created_on'] === null) {
                    // Added before the app kept a record of new accounts; nothing to date the question by.
                    return null;
                }
                $id = (int)$r['customer_id'];
                return [
                    'subject' => 'customer:' . $id,
                    'params' => [
                        'name' => bakery_watcher_customers_name($r['name'], $id),
                        'added_day' => (string)$r['created_on'],
                        'order_days' => bakery_watcher_num($r['order_days']),
                    ],
                    'severity' => 1,
                    'link' => 'customer_record.php?customer_id=' . $id,
                    'score' => (int)$r['age_days'],
                    'entities' => ['customer' => $id],
                ];
            },
        ],

        // A prospect signed up through the sales link and is still waiting for
        // a manager OK. Sign-ups whose store was closed are left to
        // customers_lead_links. A synthetic SF Baker account is not a store.
        'customers_signup_waiting' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Sign-ups linked to a synthetic SF Baker account are left out.',
            'evidence' => 'verified',
            'window' => 'this_week',
            'requires' => ['lead_signups', 'leads', 'customers'],
            'sql' => "SELECT s.id AS signup_id, s.lead_id, l.external_id, s.customer_id,
       COALESCE(c.name, l.customer_name) AS name,
       DATE(s.completed_at) AS completed_on,
       TIMESTAMPDIFF(DAY, s.completed_at, NOW()) AS days_waiting
FROM lead_signups s
JOIN leads l ON l.id = s.lead_id
LEFT JOIN customers c ON c.id = s.customer_id
WHERE s.completed_at IS NOT NULL AND s.confirmed_at IS NULL
  AND s.completed_at < NOW() - INTERVAL 24 HOUR
  AND (c.id IS NULL OR (c.is_active = 1 AND c.archived_at IS NULL AND " . bakery_watcher_sql_real_customer('c') . "))
ORDER BY s.completed_at, s.id",
            'hit' => static function (array $r, array $ctx): ?array {
                $key = trim((string)($r['external_id'] ?? ''));
                if ($key === '') {
                    $key = (string)(int)$r['lead_id'];
                }
                $days = max(1, (int)$r['days_waiting']);
                $entities = ['lead' => (int)$r['lead_id']];
                if ($r['customer_id'] !== null) {
                    $entities['customer'] = (int)$r['customer_id'];
                }
                return [
                    'subject' => 'signup:' . (int)$r['signup_id'],
                    'params' => [
                        'name' => bakery_watcher_customers_name($r['name'], (int)($r['customer_id'] ?? $r['lead_id'])),
                        'completed_day' => (string)$r['completed_on'],
                    ],
                    'severity' => $days >= 3 ? 3 : 2,
                    'link' => 'leads.php?lead=' . rawurlencode($key) . '#signup',
                    'score' => $days,
                    'entities' => $entities,
                ];
            },
        ],

        // One standing note about the sales pipeline, refreshed every day:
        // open leads by stage, follow-up dates that have passed, leads with
        // no next step, staff calls, visits and notes in the last 14 days, and
        // the last day staff logged anything on a lead. A lead with no stage
        // is open, as on the Sales Leads page. Staff means a signed-in person:
        // bot accounts (imports) and store sign-ups are not staff work. It
        // used to show only on Mondays or after a lead change in the last two
        // days, so a pipeline nobody worked went quiet six days a week.
        'customers_leads_pulse' => [
            'kind' => 'activity',
            'cadence' => 'daily',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'One standing note every day, not only Mondays: counts by stage, passed follow-ups, no next step, and the last day staff logged anything on a lead. Sales sign-in date dropped.',
            'evidence' => 'context',
            'window' => 'this_week',
            'requires' => ['leads', 'lead_activity', 'lead_signups', 'users'],
            'limit' => 1,
            'sql' => "SELECT o.all_leads, o.open_leads, o.new_n, o.researched_n, o.working_n,
       o.overdue_followups, o.no_next_action, o.oldest_open_on,
  (SELECT COUNT(*) FROM lead_signups) AS signups_ever,
  (SELECT COUNT(*) FROM lead_activity a JOIN users u ON u.id = a.user_id AND u.is_bot = 0
     WHERE a.created_at >= NOW() - INTERVAL 14 DAY
       AND (a.kind IN ('visit','call','text','email','sample','no_answer','not_interested')
            OR ((a.kind IS NULL OR a.kind = '') AND a.note IS NOT NULL AND a.note <> ''
                AND NOT (a.note LIKE 'Merged lead %' OR a.note LIKE 'Se unió el lead %'
                      OR a.note LIKE 'Converted to customer %' OR a.note LIKE 'Convertido al cliente %'
                      OR a.note LIKE 'Sample drop order %' OR a.note LIKE 'Pedido de muestra %'
                      OR a.note LIKE 'Sign-up link made%' OR a.note LIKE 'Enlace de registro creado%'
                      OR a.note LIKE 'Signed up through %' OR a.note LIKE 'Se registró con el enlace %'
                      OR a.note LIKE 'Deliveries confirmed:%' OR a.note LIKE 'Entregas confirmadas:%'
                      OR a.note LIKE 'Snoozed %' OR a.note LIKE 'Pospuesto %' OR a.note LIKE 'sales_home.snooze_note%'
                      OR a.note LIKE 'Zone set to %' OR a.note LIKE 'Zona puesta %'
                      OR a.note LIKE 'Linked to customer %' OR a.note LIKE 'Ligado al cliente %'
                      OR a.note LIKE 'Marked lost:%' OR a.note LIKE 'Marcado perdido:%'
                      OR a.note LIKE 'Archived%')))) AS touches_14d,
  (SELECT DATE(MAX(a.created_at)) FROM lead_activity a JOIN users u ON u.id = a.user_id AND u.is_bot = 0) AS last_staff_on
FROM (
  SELECT COUNT(*) AS all_leads,
         SUM(CASE WHEN l.stage IS NULL OR l.stage NOT IN ('Won','Lost') THEN 1 ELSE 0 END) AS open_leads,
         SUM(CASE WHEN l.stage IS NULL OR l.stage = 'New' THEN 1 ELSE 0 END) AS new_n,
         SUM(CASE WHEN l.stage = 'Researched' THEN 1 ELSE 0 END) AS researched_n,
         SUM(CASE WHEN l.stage IN ('Contacted','Sampling','Proposal') THEN 1 ELSE 0 END) AS working_n,
         SUM(CASE WHEN (l.stage IS NULL OR l.stage NOT IN ('Won','Lost')) AND l.next_action_date < :today THEN 1 ELSE 0 END) AS overdue_followups,
         SUM(CASE WHEN (l.stage IS NULL OR l.stage NOT IN ('Won','Lost')) AND l.next_action_date IS NULL THEN 1 ELSE 0 END) AS no_next_action,
         MIN(CASE WHEN l.stage IS NULL OR l.stage NOT IN ('Won','Lost') THEN DATE(l.created_at) END) AS oldest_open_on
  FROM leads l
) o",
            'hit' => static function (array $r, array $ctx): ?array {
                if ((int)$r['all_leads'] === 0) {
                    // Sign-ups always belong to a lead: sign-ups with no leads
                    // at all means the lead list did not load, not that it
                    // was emptied. A new install has neither.
                    if ((int)$r['signups_ever'] > 0) {
                        throw new RuntimeException('no source data: no leads, but lead sign-ups exist');
                    }
                    return null;
                }
                $open = (int)$r['open_leads'];
                if ($open === 0) {
                    return null;
                }
                // "Nothing logged after" this day: the last staff entry, or,
                // when staff never logged anything, the day the oldest open
                // lead was added (true either way).
                $quietSince = $r['last_staff_on'] !== null ? (string)$r['last_staff_on'] : (string)$r['oldest_open_on'];
                return [
                    'subject' => 'leads_pipeline',
                    'params' => [
                        'open' => bakery_watcher_num($open),
                        'new_n' => bakery_watcher_num($r['new_n']),
                        'researched_n' => bakery_watcher_num($r['researched_n']),
                        'working_n' => bakery_watcher_num($r['working_n']),
                        'overdue' => bakery_watcher_num($r['overdue_followups']),
                        'no_next' => bakery_watcher_num($r['no_next_action']),
                        'touches' => bakery_watcher_num($r['touches_14d']),
                        'quiet_since_day' => $quietSince,
                    ],
                    'severity' => 1,
                    'link' => 'leads.php',
                    'score' => (int)$r['overdue_followups'] + (int)$r['no_next_action'],
                ];
            },
        ],

        // A lead counted as a win with no open store behind it.
        'customers_lead_links' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'evidence' => 'question',
            'window' => 'anytime',
            'requires' => ['leads', 'customers'],
            'limit' => 6,
            'sql' => "SELECT l.id AS lead_id, l.external_id, l.customer_name AS lead_name, l.customer_id,
       c.name AS store_name, (c.id IS NOT NULL) AS has_store, DATE(l.updated_at) AS updated_on
FROM leads l
LEFT JOIN customers c ON c.id = l.customer_id
WHERE l.stage = 'Won'
  AND (l.customer_id IS NULL OR c.id IS NULL OR c.is_active = 0 OR c.archived_at IS NOT NULL)
ORDER BY l.updated_at DESC, l.id",
            'hit' => static function (array $r, array $ctx): ?array {
                $key = trim((string)($r['external_id'] ?? ''));
                if ($key === '') {
                    $key = (string)(int)$r['lead_id'];
                }
                $name = (int)$r['has_store'] === 1 && trim((string)$r['store_name']) !== '' ? $r['store_name'] : $r['lead_name'];
                $hit = [
                    'subject' => 'lead:' . (int)$r['lead_id'],
                    'params' => [
                        'name' => bakery_watcher_customers_name($name, (int)$r['lead_id']),
                    ],
                    'severity' => 1,
                    'link' => 'leads.php?lead=' . rawurlencode($key),
                    'score' => (int)$r['has_store'],
                ];
                if ((int)$r['has_store'] === 1) {
                    $hit['entities'] = ['lead' => (int)$r['lead_id'], 'customer' => (int)$r['customer_id']];
                }
                return $hit;
            },
        ],

        // Emails to stores waiting in the outbox past a day. Driver texts
        // belong to the system area.
        'customers_outbox_stuck' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Why no longer claims the email sender never ran; the rows only prove the emails are still waiting.',
            'evidence' => 'verified',
            'window' => 'before_billing',
            'requires' => ['customer_notifications', 'customers'],
            'sql' => "SELECT COUNT(*) AS stuck, COUNT(DISTINCT n.customer_id) AS stores,
       COUNT(DISTINCT CASE WHEN COALESCE(c.email, '') = '' AND COALESCE(c.billing_contact_email, '') = ''
                            AND COALESCE(c.ordering_contact_email, '') = '' THEN n.customer_id END) AS stores_no_address,
       SUM(n.event_type = 'billing_invoice_available') AS invoice_notices,
       DATE(MIN(n.created_at)) AS oldest_on
FROM customer_notifications n
JOIN customers c ON c.id = n.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
WHERE n.email_status IN ('queued', 'pending') AND n.created_at < NOW() - INTERVAL 26 HOUR
HAVING COUNT(*) > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'email_outbox',
                    'params' => [
                        'count' => bakery_watcher_num($r['stuck']),
                        'stores' => bakery_watcher_num($r['stores']),
                        'no_address' => bakery_watcher_num($r['stores_no_address']),
                        'invoices' => bakery_watcher_num($r['invoice_notices']),
                        'oldest_day' => (string)$r['oldest_on'],
                    ],
                    'severity' => 2,
                    'link' => 'text_comms.php',
                    'score' => (int)$r['stuck'],
                ];
            },
        ],

        // Stores with bread on a driver's route in the last 4 weeks and no phone
        // or email in the app. Missing contact details are a gap in the
        // records; they do not prove a missed delivery or bill.
        'customers_unreachable' => [
            'kind' => 'risk',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Says the piece count is pieces on routed or delivered orders; no source data only when the 4 weeks before had routed bread.',
            'evidence' => 'missing',
            'window' => 'anytime',
            'requires' => array_values(array_unique(array_merge(
                ['customers', 'daily_orders', 'daily_order_items'],
                bakery_watcher_facts_requires('has_goods', 'not_carry', 'assigned_ever', 'delivered', 'goods_qty')
            ))),
            'sql' => "WITH p AS (SELECT :d56ago AS f56, :d28ago AS f28, :today AS t),
rb AS (
  " . bakery_watcher_customers_routed_bread_sql('p.f28', 'p.t') . "),
prior AS (
  SELECT 1 AS x FROM (" . bakery_watcher_customers_routed_bread_sql('p.f56', 'p.f28') . ") pb LIMIT 1),
ordering AS (
  SELECT rb.customer_id, SUM(" . bakery_watcher_sql_goods_qty('i') . ") AS pcs
  FROM rb
  JOIN daily_order_items i ON i.daily_order_id = rb.id
  GROUP BY rb.customer_id),
s AS (
  SELECT c.id, c.name, o.pcs,
    (COALESCE(c.email, '') <> '' OR COALESCE(c.billing_contact_email, '') <> '' OR COALESCE(c.ordering_contact_email, '') <> '') AS has_email,
    (COALESCE(c.phone, '') <> '' OR COALESCE(c.portal_phone, '') <> '' OR COALESCE(c.ordering_contact_phone, '') <> ''
     OR COALESCE(c.delivery_contact_phone, '') <> '' OR COALESCE(c.billing_contact_phone, '') <> '') AS has_phone
  FROM customers c JOIN ordering o ON o.customer_id = c.id
  WHERE c.is_active = 1 AND c.archived_at IS NULL AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'),
ranked AS (
  SELECT s.*, ROW_NUMBER() OVER (PARTITION BY (s.has_phone = 0 AND s.has_email = 0) ORDER BY s.pcs DESC, s.id) AS rn
  FROM s)
SELECT COUNT(*) AS stores,
       SUM(has_phone = 0) AS no_phone,
       SUM(has_phone = 0 AND has_email = 0) AS no_contact,
       MAX(CASE WHEN has_phone = 0 AND has_email = 0 AND rn = 1 THEN id END) AS top_id,
       MAX(CASE WHEN has_phone = 0 AND has_email = 0 AND rn = 1 THEN name END) AS top_name,
       MAX(CASE WHEN has_phone = 0 AND has_email = 0 AND rn = 1 THEN pcs END) AS top_pcs,
       (SELECT COUNT(*) FROM ordering) AS source_orders,
       (SELECT COUNT(*) FROM prior) AS prior_orders
FROM ranked",
            'hit' => static function (array $r, array $ctx): ?array {
                $stores = (int)$r['stores'];
                $none = (int)$r['no_contact'];
                if ((int)$r['source_orders'] === 0) {
                    if ((int)$r['prior_orders'] === 0) {
                        // No routed bread in 8 weeks: a new or empty database,
                        // nothing to report and no notes to keep.
                        return null;
                    }
                    // Routed bread stopped: the order or route data is missing,
                    // not proof that every store became reachable.
                    throw new RuntimeException('no source data: no routed or delivered bread in the last 4 weeks');
                }
                if ($none === 0) {
                    return null;
                }
                $topName = bakery_watcher_customers_name($r['top_name'], (int)$r['top_id']);
                return [
                    'subject' => 'stores',
                    'params' => [
                        'none' => bakery_watcher_num($none),
                        'stores' => bakery_watcher_num($stores),
                        'no_phone' => bakery_watcher_num($r['no_phone']),
                        'top_name' => $topName,
                        'top_pcs' => bakery_watcher_num($r['top_pcs']),
                    ],
                    'severity' => $none * 2 >= $stores ? 2 : 1,
                    'link' => $topName !== '' && $topName[0] !== '#' ? 'customers.php?q=' . rawurlencode($topName) : 'customers.php',
                    'score' => $none,
                ];
            },
        ],

        // How many stores with bread on a route use the portal, and how many
        // portal notices the app writes that nobody reads; an idea to invite
        // more stores, not a fault.
        'customers_portal_adoption' => [
            'kind' => 'idea',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Says stores with bread on a route: routed or delivered orders, not bare orders; no carry copies; no source data only when the 4 weeks before had routed bread.',
            'evidence' => 'opportunity',
            'window' => 'anytime',
            'requires' => array_values(array_unique(array_merge(
                ['customers', 'daily_orders', 'login_audit', 'operational_events', 'customer_notifications'],
                bakery_watcher_facts_requires('has_goods', 'not_carry', 'assigned_ever', 'delivered')
            ))),
            'sql' => "WITH p AS (SELECT :d56ago AS f56, :d28ago AS f28, :today AS t),
ordering AS (
  SELECT DISTINCT rb.customer_id
  FROM (" . bakery_watcher_customers_routed_bread_sql('p.f28', 'p.t') . ") rb),
prior AS (
  SELECT 1 AS x FROM (" . bakery_watcher_customers_routed_bread_sql('p.f56', 'p.f28') . ") pb LIMIT 1),
notices AS (
  SELECT COUNT(*) AS notices, SUM(n.read_at IS NOT NULL) AS notices_read
  FROM customer_notifications n
  JOIN customers c ON c.id = n.customer_id AND " . bakery_watcher_sql_real_customer('c') . "
  WHERE n.created_at >= NOW() - INTERVAL 60 DAY),
st AS (
  SELECT c.id, c.portal_enabled,
         EXISTS (SELECT 1 FROM login_audit la WHERE la.auth_type = 'customer' AND la.customer_id = c.id
                  AND la.outcome = 'success' AND la.login_at >= NOW() - INTERVAL 60 DAY) AS signed_in,
         EXISTS (SELECT 1 FROM operational_events e WHERE e.customer_id = c.id AND e.actor_type = 'customer'
                  AND e.event_type LIKE 'portal%' AND e.occurred_at >= NOW() - INTERVAL 60 DAY) AS changed_own
  FROM customers c
  JOIN ordering o ON o.customer_id = c.id
  WHERE c.is_active = 1 AND c.archived_at IS NULL AND " . bakery_watcher_sql_real_customer('c') . ")
SELECT COUNT(*) AS stores,
       SUM(st.portal_enabled = 1) AS portal_on,
       SUM(st.signed_in) AS signed_in_60d,
       SUM(st.changed_own) AS changed_own_60d,
       MAX(nt.notices) AS notices, MAX(nt.notices_read) AS notices_read,
       (SELECT COUNT(*) FROM ordering) AS source_stores,
       (SELECT COUNT(*) FROM prior) AS prior_orders
FROM st
CROSS JOIN notices nt",
            'hit' => static function (array $r, array $ctx): ?array {
                $stores = (int)$r['stores'];
                $signedIn = (int)$r['signed_in_60d'];
                if ((int)$r['source_stores'] === 0) {
                    if ((int)$r['prior_orders'] === 0) {
                        // A new or empty database: nothing to report, no notes to keep.
                        return null;
                    }
                    throw new RuntimeException('no source data: no routed or delivered bread in the last 4 weeks');
                }
                if ($stores < 5 || $signedIn * 4 >= $stores) {
                    return null;
                }
                return [
                    'subject' => 'portal',
                    'params' => [
                        'stores' => bakery_watcher_num($stores),
                        'portal_on' => bakery_watcher_num($r['portal_on']),
                        'signed_in' => bakery_watcher_num($signedIn),
                        'changed' => bakery_watcher_num($r['changed_own_60d']),
                        'notice_count' => bakery_watcher_num($r['notices']),
                        'read_count' => bakery_watcher_num($r['notices_read']),
                    ],
                    'severity' => 1,
                    'link' => 'qr_login.php',
                    'score' => $stores - $signedIn,
                ];
            },
        ],

        // A closed store that still has bread (goods or an open special order)
        // or a stop on a working driver dated today or later. Closing retires
        // future orders; whatever survives is either protected or was added
        // after the store closed. A store is inactive before it is archived,
        // so the closing date is inactive_at first. An order that holds pieces
        // counts even on a paused day: the pieces can still reach the bake
        // list. Empty headers and dated zeros are harmless and left out.
        'customers_closed_still_scheduled' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Says working driver: special orders count as bread, stops count only on working drivers, any stop due by tomorrow is urgent.',
            'evidence' => 'verified',
            'window' => 'before_bake',
            'protected' => true,
            'requires' => array_values(array_unique(array_merge(
                ['customers', 'daily_orders', 'daily_order_items'],
                bakery_watcher_facts_requires('has_positive_qty', 'routed_working', 'goods_qty')
            ))),
            'sql' => "WITH p AS (SELECT :tomorrow AS t1),
closed AS (
  SELECT c.id, c.name, COALESCE(c.inactive_at, c.archived_at) AS closed_at
  FROM customers c
  WHERE (c.is_active = 0 OR c.archived_at IS NOT NULL) AND " . bakery_watcher_sql_real_customer('c') . "
    AND COALESCE(c.inactive_at, c.archived_at) IS NOT NULL),
fut AS (
  SELECT d.id, d.customer_id, d.order_date,
         " . bakery_watcher_sql_has_positive_qty('d') . " AS has_bread,
         " . bakery_watcher_sql_routed_working('d') . " AS routed
  FROM closed cl
  JOIN daily_orders d ON d.customer_id = cl.id
  WHERE d.order_date >= :today AND d.order_date > DATE(cl.closed_at)),
pc AS (
  SELECT f.id, SUM(" . bakery_watcher_sql_goods_qty('i') . ") AS pcs
  FROM fut f
  JOIN daily_order_items i ON i.daily_order_id = f.id
  GROUP BY f.id)
SELECT cl.id AS customer_id, cl.name, DATE(cl.closed_at) AS closed_on,
       SUM(f.has_bread) AS with_bread,
       COALESCE(SUM(CASE WHEN f.has_bread = 1 THEN pc.pcs END), 0) AS bread_pcs,
       SUM(f.routed) AS on_a_route,
       SUM(f.order_date <= p.t1) AS due_by_tomorrow,
       MIN(f.order_date) AS first_date,
       MAX(f.order_date) AS last_date
FROM closed cl
CROSS JOIN p
JOIN fut f ON f.customer_id = cl.id AND (f.has_bread = 1 OR f.routed = 1)
LEFT JOIN pc ON pc.id = f.id
GROUP BY cl.id, cl.name, cl.closed_at, p.t1
ORDER BY cl.id",
            'hit' => static function (array $r, array $ctx): ?array {
                $id = (int)$r['customer_id'];
                $first = (string)$r['first_date'];
                return [
                    'subject' => 'customer:' . $id,
                    'params' => [
                        'name' => bakery_watcher_customers_name($r['name'], $id),
                        'closed_day' => (string)$r['closed_on'],
                        'bread_orders' => bakery_watcher_num($r['with_bread']),
                        'pcs' => bakery_watcher_num($r['bread_pcs']),
                        'stops' => bakery_watcher_num($r['on_a_route']),
                        'last_day' => (string)$r['last_date'],
                    ],
                    // Urgent once bread or a stop is inside the day-before cut-off.
                    'severity' => (int)$r['due_by_tomorrow'] > 0 ? 3 : 2,
                    'link' => 'customer_record.php?customer_id=' . $id,
                    'score' => (int)$r['bread_pcs'] + 10 * (int)$r['on_a_route'],
                    'pieces' => (int)$r['bread_pcs'],
                    'act_by' => $first,
                    'entities' => ['customer' => $id, 'day' => $first],
                ];
            },
        ],

        // Today's store and sales activity in one running line. Staff and
        // agent order edits are left to the orders and system areas.
        'customers_live_feed' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Portal changes and store reports from synthetic SF Baker accounts, and stores an agent account added, are left out.',
            'evidence' => 'context',
            'window' => 'now',
            'group' => 'today_feed',
            'requires' => ['login_audit', 'customers', 'standing_orders', 'operational_events', 'users', 'field_audit',
                'customer_change_requests', 'customer_delivery_issues', 'lead_activity', 'lead_signups'],
            'sql' => "WITH p AS (SELECT TIMESTAMP(:today) AS t0)
SELECT
  (SELECT COUNT(DISTINCT la.customer_id) FROM login_audit la CROSS JOIN p
     JOIN customers c ON c.id = la.customer_id AND " . bakery_watcher_sql_real_customer('c') . "
     WHERE la.auth_type = 'customer' AND la.outcome = 'success' AND la.login_at >= p.t0
       AND (c.sf_baker_enabled = 0 OR EXISTS (SELECT 1 FROM standing_orders so WHERE so.customer_id = c.id))) AS signin_stores,
  (SELECT COUNT(*) FROM operational_events e CROSS JOIN p
     JOIN customers c ON c.id = e.customer_id AND " . bakery_watcher_sql_real_customer('c') . "
     WHERE e.occurred_at >= p.t0 AND e.actor_type = 'customer'
       AND e.event_type LIKE 'portal%') AS portal_changes,
  (SELECT COUNT(DISTINCT fa.entity_id) FROM field_audit fa CROSS JOIN p
     JOIN customers c ON c.id = fa.entity_id AND " . bakery_watcher_sql_real_customer('c') . " AND COALESCE(c.sf_baker_enabled, 0) = 0
     LEFT JOIN users u ON u.id = fa.actor_user_id
     WHERE fa.created_at >= p.t0 AND fa.entity_type = 'customer' AND fa.action = 'create'
       AND " . bakery_watcher_sql_human_user('u') . ") AS new_stores,
  (SELECT COUNT(*) FROM customers c CROSS JOIN p
     WHERE COALESCE(c.inactive_at, c.archived_at) >= p.t0 AND (c.is_active = 0 OR c.archived_at IS NOT NULL)
       AND " . bakery_watcher_sql_real_customer('c') . ") AS closed_stores,
  (SELECT COUNT(*) FROM customer_change_requests r CROSS JOIN p
     LEFT JOIN customers c ON c.id = r.customer_id
     WHERE r.created_at >= p.t0 AND (c.id IS NULL OR " . bakery_watcher_sql_real_customer('c') . ")) +
  (SELECT COUNT(*) FROM customer_delivery_issues i CROSS JOIN p
     LEFT JOIN customers c ON c.id = i.customer_id
     WHERE i.created_at >= p.t0 AND (c.id IS NULL OR " . bakery_watcher_sql_real_customer('c') . ")) AS store_reports,
  (SELECT COUNT(*) FROM lead_activity a CROSS JOIN p
     JOIN users u ON u.id = a.user_id AND u.is_bot = 0
     WHERE a.created_at >= p.t0) AS lead_updates,
  (SELECT COUNT(*) FROM lead_signups s CROSS JOIN p WHERE s.completed_at >= p.t0) AS signups",
            'hit' => static function (array $r, array $ctx): ?array {
                $keys = ['signin_stores', 'portal_changes', 'new_stores', 'closed_stores', 'store_reports', 'lead_updates', 'signups'];
                $total = 0;
                $params = [];
                foreach ($keys as $k) {
                    $total += (int)$r[$k];
                    $params[$k] = bakery_watcher_num($r[$k]);
                }
                if ($total === 0) {
                    return null;
                }
                $storeSide = (int)$r['portal_changes'] + (int)$r['store_reports'] + (int)$r['signups'];
                return [
                    'subject' => 'day:' . $ctx['params']['today'],
                    'params' => $params,
                    'severity' => 1,
                    'link' => 'customers.php',
                    'score' => $storeSide * 10 + $total,
                ];
            },
        ],
    ];
}
