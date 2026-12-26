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
 *
 * Text: watcher.r.<id>.name / title / why / do in lang/en.php and lang/es.php.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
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
        // dated bread on a weekday with no driver. A day a manager took off the
        // route or the store skipped is a decision, not a gap, and is left out.
        'customers_onboarding_stalled' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['customers', 'field_audit', 'daily_orders', 'daily_order_items', 'daily_order_assignments',
                'standing_orders', 'standing_routes', 'dated_route_removals', 'customer_delivery_skips'],
            'limit' => 8,
            'sql' => "WITH p AS (SELECT :d42ago AS since42, :today AS t, :d7ahead AS ahead),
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
  WHERE c.is_active = 1 AND c.archived_at IS NULL AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
    AND EXISTS (SELECT 1 FROM daily_orders d JOIN daily_order_items i ON i.daily_order_id = d.id
                WHERE d.customer_id = c.id AND d.order_date >= p.since42 AND d.order_date < p.ahead
                  AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0)
    AND NOT EXISTS (SELECT 1 FROM daily_orders d JOIN daily_order_items i ON i.daily_order_id = d.id
                WHERE d.customer_id = c.id AND d.order_date < p.since42
                  AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0)),
bread AS (
  SELECT d.id, d.customer_id, d.order_date,
         SUM(i.quantity) AS pcs,
         (d.status IN ('delivered', 'invoiced') OR d.delivery_confirmed_at IS NOT NULL
          OR EXISTS (SELECT 1 FROM daily_order_assignments a WHERE a.daily_order_id = d.id AND a.delivery_status <> 'cancelled')) AS has_stop,
         EXISTS (SELECT 1 FROM standing_routes sr WHERE sr.customer_id = d.customer_id AND sr.day_of_week = WEEKDAY(d.order_date) + 1) AS has_route_day,
         (EXISTS (SELECT 1 FROM dated_route_removals rm WHERE rm.customer_id = d.customer_id AND rm.delivery_date = d.order_date)
          OR EXISTS (SELECT 1 FROM customer_delivery_skips sk WHERE sk.customer_id = d.customer_id AND sk.skip_date = d.order_date)) AS dropped
  FROM cand
  JOIN daily_orders d ON d.customer_id = cand.id
  JOIN daily_order_items i ON i.daily_order_id = d.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
  GROUP BY d.id, d.customer_id, d.order_date, d.status, d.delivery_confirmed_at)
SELECT g.*,
       (SELECT COUNT(DISTINCT so.day_of_week) FROM standing_orders so WHERE so.customer_id = g.customer_id AND so.quantity > 0) AS order_days,
       (SELECT COUNT(DISTINCT sr.day_of_week) FROM standing_routes sr WHERE sr.customer_id = g.customer_id) AS route_days
FROM (
SELECT cand.id AS customer_id, cand.name,
       DATE(cand.created_at) AS created_on,
       MIN(b.order_date) AS first_bread,
       COUNT(CASE WHEN b.order_date < p.t AND b.dropped = 0 THEN 1 END) AS bread_days,
       COUNT(CASE WHEN b.order_date < p.t AND b.dropped = 0 AND b.has_stop = 0 THEN 1 END) AS no_stop_days,
       COUNT(CASE WHEN b.order_date >= p.t AND b.order_date < p.ahead AND b.dropped = 0 AND b.has_stop = 0 AND b.has_route_day = 0 THEN 1 END) AS next_gap_days,
       COALESCE(SUM(CASE WHEN b.order_date >= p.t AND b.order_date < p.ahead AND b.dropped = 0 AND b.has_stop = 0 AND b.has_route_day = 0 THEN b.pcs END), 0) AS next_gap_pcs
FROM cand
CROSS JOIN p
JOIN bread b ON b.customer_id = cand.id
GROUP BY cand.id, cand.name, cand.created_at, p.t, p.ahead
) g",
            'hit' => static function (array $r, array $ctx): ?array {
                $breadDays = (int)$r['bread_days'];
                $noStop = (int)$r['no_stop_days'];
                $gapDays = (int)$r['next_gap_days'];
                $gapPcs = (int)$r['next_gap_pcs'];
                // A real setup gap, not one missed day: upcoming bread with no
                // driver, or at least 2 and a quarter of past bread days with no stop.
                $badPast = $noStop >= 2 && $noStop * 4 >= $breadDays;
                if ($gapDays === 0 && !$badPast) {
                    return null;
                }
                $firstBread = (string)$r['first_bread'];
                $start = $r['created_on'] !== null && (string)$r['created_on'] < $firstBread ? (string)$r['created_on'] : $firstBread;
                $id = (int)$r['customer_id'];
                return [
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
                    'severity' => 2,
                    'link' => 'customer_record.php?customer_id=' . $id,
                    'score' => $gapPcs + 50 * $noStop,
                ];
            },
        ],

        // An account added more than a week ago that has never had bread.
        // Bread Education learners are not stores and are left out.
        'customers_never_started' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['customers', 'field_audit', 'daily_orders', 'daily_order_items', 'standing_orders'],
            'limit' => 6,
            'sql' => "WITH created AS (
  SELECT fa.entity_id AS customer_id, MIN(fa.created_at) AS created_at
  FROM field_audit fa
  WHERE fa.entity_type = 'customer' AND fa.action = 'create'
  GROUP BY fa.entity_id)
SELECT c.id AS customer_id, c.name, DATE(cr.created_at) AS created_on,
       TIMESTAMPDIFF(DAY, cr.created_at, NOW()) AS age_days,
       (SELECT COUNT(DISTINCT so.day_of_week) FROM standing_orders so WHERE so.customer_id = c.id AND so.quantity > 0) AS order_days
FROM customers c
LEFT JOIN created cr ON cr.customer_id = c.id
WHERE c.is_active = 1 AND c.archived_at IS NULL AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
  AND COALESCE(c.sf_baker_enabled, 0) = 0
  AND (cr.created_at IS NULL OR cr.created_at < NOW() - INTERVAL 7 DAY)
  AND (SELECT 1 FROM daily_orders d JOIN daily_order_items i ON i.daily_order_id = d.id
       WHERE d.customer_id = c.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0 LIMIT 1) IS NULL",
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
                ];
            },
        ],

        // A prospect signed up through the sales link and is still waiting for
        // a manager OK. Sign-ups whose store was closed are left to
        // customers_lead_links.
        'customers_signup_waiting' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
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
  AND (c.id IS NULL OR (c.is_active = 1 AND c.archived_at IS NULL))
ORDER BY s.completed_at",
            'hit' => static function (array $r, array $ctx): ?array {
                $key = trim((string)($r['external_id'] ?? ''));
                if ($key === '') {
                    $key = (string)(int)$r['lead_id'];
                }
                $days = max(1, (int)$r['days_waiting']);
                return [
                    'subject' => 'signup:' . (int)$r['signup_id'],
                    'params' => [
                        'name' => bakery_watcher_customers_name($r['name'], (int)($r['customer_id'] ?? $r['lead_id'])),
                        'completed_day' => (string)$r['completed_on'],
                    ],
                    'severity' => $days >= 3 ? 3 : 2,
                    'link' => 'leads.php?lead=' . rawurlencode($key) . '#signup',
                    'score' => $days,
                ];
            },
        ],

        // One line about the sales pipeline: shown on Mondays, and on any day
        // something actually happened with leads.
        'customers_leads_pulse' => [
            'kind' => 'activity',
            'cadence' => 'daily',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['leads', 'lead_activity', 'lead_signups', 'users', 'roles', 'login_audit'],
            'sql' => "SELECT
  (SELECT COUNT(*) FROM leads WHERE stage NOT IN ('Won','Lost')) AS open_leads,
  (SELECT COUNT(*) FROM leads WHERE stage NOT IN ('Won','Lost') AND next_action_date < :today) AS overdue_followups,
  (SELECT COUNT(*) FROM leads WHERE stage NOT IN ('Won','Lost') AND next_action_date IS NULL) AS no_next_action,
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
  (SELECT COUNT(*) FROM lead_activity a JOIN users u ON u.id = a.user_id AND u.is_bot = 0
     WHERE a.created_at >= TIMESTAMP(:yesterday)) AS staff_lead_rows_2d,
  (SELECT COUNT(*) FROM lead_signups s WHERE s.created_at >= NOW() - INTERVAL 2 DAY OR s.completed_at >= NOW() - INTERVAL 2 DAY) AS signups_2d,
  (SELECT DATE(MAX(l.login_at)) FROM login_audit l JOIN users u ON u.id = l.user_id AND u.is_bot = 0 JOIN roles r ON r.id = u.role_id
     WHERE l.auth_type = 'staff' AND l.outcome = 'success' AND r.slug = 'sales') AS last_sales_login",
            'hit' => static function (array $r, array $ctx): ?array {
                $open = (int)$r['open_leads'];
                $somethingHappened = (int)$r['staff_lead_rows_2d'] > 0 || (int)$r['signups_2d'] > 0;
                if ($open === 0 || ((int)$ctx['params']['dow'] !== 1 && !$somethingHappened)) {
                    return null;
                }
                $today = (string)$ctx['params']['today'];
                return [
                    'subject' => 'day:' . $today,
                    'params' => [
                        'open' => bakery_watcher_num($open),
                        'overdue' => bakery_watcher_num($r['overdue_followups']),
                        'no_next' => bakery_watcher_num($r['no_next_action']),
                        'touches' => bakery_watcher_num($r['touches_14d']),
                        'sales_login_day' => $r['last_sales_login'] !== null ? (string)$r['last_sales_login'] : '—',
                    ],
                    'severity' => 1,
                    'link' => 'leads.php',
                    'score' => (int)$r['overdue_followups'],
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
            'requires' => ['leads', 'customers'],
            'limit' => 6,
            'sql' => "SELECT l.id AS lead_id, l.external_id, l.customer_name AS lead_name, l.customer_id,
       c.name AS store_name, (c.id IS NOT NULL) AS has_store, DATE(l.updated_at) AS updated_on
FROM leads l
LEFT JOIN customers c ON c.id = l.customer_id
WHERE l.stage = 'Won'
  AND (l.customer_id IS NULL OR c.id IS NULL OR c.is_active = 0 OR c.archived_at IS NOT NULL)
ORDER BY l.updated_at DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                $key = trim((string)($r['external_id'] ?? ''));
                if ($key === '') {
                    $key = (string)(int)$r['lead_id'];
                }
                $name = (int)$r['has_store'] === 1 && trim((string)$r['store_name']) !== '' ? $r['store_name'] : $r['lead_name'];
                return [
                    'subject' => 'lead:' . (int)$r['lead_id'],
                    'params' => [
                        'name' => bakery_watcher_customers_name($name, (int)$r['lead_id']),
                    ],
                    'severity' => 1,
                    'link' => 'leads.php?lead=' . rawurlencode($key),
                    'score' => (int)$r['has_store'],
                ];
            },
        ],

        // Emails to stores waiting in the outbox past a day. Driver texts
        // belong to the system area.
        'customers_outbox_stuck' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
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

        // Stores that got bread this month with no phone or email in the app.
        'customers_unreachable' => [
            'kind' => 'risk',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['customers', 'daily_orders', 'daily_order_items'],
            'sql' => "WITH ordering AS (
  SELECT d.customer_id, SUM(i.quantity) AS pcs
  FROM daily_orders d
  JOIN daily_order_items i ON i.daily_order_id = d.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
  WHERE d.order_date >= :d28ago AND d.order_date < :today
  GROUP BY d.customer_id),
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
       MAX(CASE WHEN has_phone = 0 AND has_email = 0 AND rn = 1 THEN pcs END) AS top_pcs
FROM ranked",
            'hit' => static function (array $r, array $ctx): ?array {
                $stores = (int)$r['stores'];
                $none = (int)$r['no_contact'];
                if ($stores === 0 || $none === 0) {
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

        // How many ordering stores use the portal, and how many portal notices
        // the app writes that nobody reads; an idea to invite more stores.
        'customers_portal_adoption' => [
            'kind' => 'idea',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['customers', 'daily_orders', 'daily_order_items', 'login_audit', 'operational_events', 'customer_notifications'],
            'sql' => "WITH ordering AS (
  SELECT DISTINCT d.customer_id
  FROM daily_orders d
  JOIN daily_order_items i ON i.daily_order_id = d.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0
  WHERE d.order_date >= :d28ago AND d.order_date < :today),
notices AS (
  SELECT COUNT(*) AS notices, SUM(n.read_at IS NOT NULL) AS notices_read
  FROM customer_notifications n
  JOIN customers c ON c.id = n.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
  WHERE n.created_at >= NOW() - INTERVAL 60 DAY)
SELECT COUNT(*) AS stores,
       SUM(c.portal_enabled = 1) AS portal_on,
       SUM(EXISTS (SELECT 1 FROM login_audit la WHERE la.auth_type = 'customer' AND la.customer_id = c.id
                    AND la.outcome = 'success' AND la.login_at >= NOW() - INTERVAL 60 DAY)) AS signed_in_60d,
       SUM(EXISTS (SELECT 1 FROM operational_events e WHERE e.customer_id = c.id AND e.actor_type = 'customer'
                    AND e.event_type LIKE 'portal%' AND e.occurred_at >= NOW() - INTERVAL 60 DAY)) AS changed_own_60d,
       MAX(nt.notices) AS notices, MAX(nt.notices_read) AS notices_read
FROM customers c
JOIN ordering o ON o.customer_id = c.id
CROSS JOIN notices nt
WHERE c.is_active = 1 AND c.archived_at IS NULL AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'",
            'hit' => static function (array $r, array $ctx): ?array {
                $stores = (int)$r['stores'];
                $signedIn = (int)$r['signed_in_60d'];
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

        // A closed store that still has bread or a driver stop dated today or
        // later. Closing retires future orders; whatever survives is either
        // protected or was added after the store closed. A store is inactive
        // before it is archived, so the closing date is inactive_at first.
        'customers_closed_still_scheduled' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['customers', 'daily_orders', 'daily_order_items', 'daily_order_assignments'],
            'sql' => "WITH p AS (SELECT :today AS t, :tomorrow AS t1)
SELECT c.id AS customer_id, c.name, DATE(COALESCE(c.inactive_at, c.archived_at)) AS closed_on,
       SUM(d.has_bread) AS with_bread,
       COALESCE(SUM(d.pcs), 0) AS bread_pcs,
       SUM(d.routed) AS on_a_route,
       SUM(d.order_date <= p.t1) AS due_by_tomorrow,
       MAX(d.order_date) AS last_date
FROM customers c
CROSS JOIN p
JOIN (
  SELECT d0.customer_id, d0.order_date,
         EXISTS (SELECT 1 FROM daily_order_items i WHERE i.daily_order_id = d0.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0) AS has_bread,
         (SELECT SUM(i.quantity) FROM daily_order_items i WHERE i.daily_order_id = d0.id AND i.quantity > 0 AND COALESCE(i.is_store_credit, 0) = 0) AS pcs,
         EXISTS (SELECT 1 FROM daily_order_assignments a WHERE a.daily_order_id = d0.id AND a.delivery_status <> 'cancelled') AS routed
  FROM daily_orders d0
  WHERE d0.order_date >= :today
) d ON d.customer_id = c.id
  AND d.order_date > DATE(COALESCE(c.inactive_at, c.archived_at))
  AND d.order_date >= p.t
WHERE (c.is_active = 0 OR c.archived_at IS NOT NULL) AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
  AND COALESCE(c.inactive_at, c.archived_at) IS NOT NULL
GROUP BY c.id, c.name, c.archived_at, c.inactive_at
HAVING with_bread > 0 OR on_a_route > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                $id = (int)$r['customer_id'];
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
                    // Urgent once the bread is inside the day-before cut-off.
                    'severity' => ((int)$r['due_by_tomorrow'] > 0 && (int)$r['with_bread'] > 0) ? 3 : 2,
                    'link' => 'customer_record.php?customer_id=' . $id,
                    'score' => (int)$r['bread_pcs'] + 10 * (int)$r['on_a_route'],
                ];
            },
        ],

        // Today's store and sales activity in one running line. Staff and
        // agent order edits are left to the orders and system areas.
        'customers_live_feed' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['login_audit', 'customers', 'standing_orders', 'operational_events', 'users', 'field_audit',
                'customer_change_requests', 'customer_delivery_issues', 'lead_activity', 'lead_signups'],
            'sql' => "WITH p AS (SELECT TIMESTAMP(:today) AS t0)
SELECT
  (SELECT COUNT(DISTINCT la.customer_id) FROM login_audit la CROSS JOIN p
     JOIN customers c ON c.id = la.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
     WHERE la.auth_type = 'customer' AND la.outcome = 'success' AND la.login_at >= p.t0
       AND (c.sf_baker_enabled = 0 OR EXISTS (SELECT 1 FROM standing_orders so WHERE so.customer_id = c.id))) AS signin_stores,
  (SELECT COUNT(*) FROM operational_events e CROSS JOIN p
     WHERE e.occurred_at >= p.t0 AND e.customer_id IS NOT NULL AND e.actor_type = 'customer'
       AND e.event_type LIKE 'portal%') AS portal_changes,
  (SELECT COUNT(DISTINCT fa.entity_id) FROM field_audit fa CROSS JOIN p
     JOIN customers c ON c.id = fa.entity_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic' AND COALESCE(c.sf_baker_enabled, 0) = 0
     WHERE fa.created_at >= p.t0 AND fa.entity_type = 'customer' AND fa.action = 'create') AS new_stores,
  (SELECT COUNT(*) FROM customers c CROSS JOIN p
     WHERE COALESCE(c.inactive_at, c.archived_at) >= p.t0 AND (c.is_active = 0 OR c.archived_at IS NOT NULL)
       AND COALESCE(c.sfb_origin, 'human') <> 'synthetic') AS closed_stores,
  (SELECT COUNT(*) FROM customer_change_requests r CROSS JOIN p WHERE r.created_at >= p.t0) +
  (SELECT COUNT(*) FROM customer_delivery_issues i CROSS JOIN p WHERE i.created_at >= p.t0) AS store_reports,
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
