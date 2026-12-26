<?php
/**
 * Bakery Watcher rules: people (claim #304).
 *
 * Who is working, time-clock punches payroll cannot use, sign-in lockouts,
 * accounts nobody uses, screens people are turned away from, and archived
 * drivers who still have stores on their route. Read-only SQL over
 * request_log, login_audit, time_clock_punches, users, drivers and route
 * stops. Bot
 * accounts (users.is_bot) never count as people.
 *
 * Names in params are first names only (or a system account's full label,
 * such as "Local Admin"). No codes, phones, emails or network addresses are
 * stored; a sign-in burst is grouped by network inside SQL and kept only as
 * a short hash in the subject.
 *
 * Time-clock columns are Pacific DATETIME written by PHP. The pass pins the
 * connection to Pacific time, so NOW() compares with them directly.
 *
 * A missing punch or sign-in is never proof that someone did something wrong:
 * phones are shared, punches fail to save without signal, some people are
 * paid by the route and some have no login of their own. Notes say so.
 *
 * Route words follow includes/bakery_watcher_facts.php: today's stops count
 * only working (non-archived) drivers; stops on an archived driver are read
 * from the archive day on, the same day GW-2 treats as archived.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/bakery_watcher_facts.php';

/** @return array<string, array<string, mixed>> */
function bakery_watcher_rules_people(): array
{
    // Requests that are not a person working: heartbeats, the bell poll, the
    // overnight self-heal beacon, the sign-in page and the Watcher itself.
    $noise = "'login','login_audit_api','staff_alerts_api','client_error_api','driver_session_ping','demand_self_heal'";
    // POST calls that only read (lists, summaries, searches, map refreshes),
    // the same list system_refused_saves leaves out. They are not saves.
    $reads = "'route_snapshot','list','plan_search','get_delivery_summary','get_tracking_data','get_deliveries','driver_last_used'";
    $human = bakery_watcher_sql_human_user('u');

    return [
        'people_working_now' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'evidence' => 'context',
            'window' => 'now',
            'group' => 'today_feed',
            'requires' => ['request_log', 'users', 'time_clock_punches'],
            'limit' => 10,
            'sql' => "WITH act AS (
                    SELECT r.user_id, COUNT(*) AS actions,
                        SUM(r.method = 'POST' AND COALESCE(r.view_key, '') NOT IN ($reads)) AS saves
                    FROM request_log r
                    WHERE r.occurred_at >= NOW() - INTERVAL 30 MINUTE
                      AND r.actor = 'human' AND r.user_id IS NOT NULL
                      AND r.kind IN ('page', 'save', 'api')
                      AND r.page NOT IN ($noise) AND r.page NOT LIKE 'watcher%'
                    GROUP BY r.user_id
                ), day_last AS (
                    SELECT r.user_id, MAX(r.occurred_at) AS last_at,
                        SUBSTRING_INDEX(GROUP_CONCAT(r.page ORDER BY r.occurred_at DESC SEPARATOR ','), ',', 1) AS last_page
                    FROM request_log r
                    WHERE r.occurred_at >= TIMESTAMP(:today)
                      AND r.actor = 'human' AND r.user_id IS NOT NULL
                      AND r.kind IN ('page', 'save', 'api')
                      AND r.page NOT IN ($noise, 'upload_driver_photo') AND r.page NOT LIKE 'watcher%'
                    GROUP BY r.user_id
                ), clk AS (
                    SELECT t.user_id, MAX(t.clock_in_at) AS in_at
                    FROM time_clock_punches t
                    WHERE t.clock_out_at IS NULL AND t.clock_in_at >= NOW() - INTERVAL 14 HOUR
                    GROUP BY t.user_id
                )
                SELECT u.id AS user_id, u.display_name, COALESCE(act.actions, 0) AS actions,
                    COALESCE(act.saves, 0) AS saves, dl.last_at, dl.last_page, clk.in_at
                FROM users u
                LEFT JOIN act ON act.user_id = u.id
                LEFT JOIN day_last dl ON dl.user_id = u.id
                LEFT JOIN clk ON clk.user_id = u.id
                WHERE COALESCE(u.is_bot, 0) = 0 AND (act.user_id IS NOT NULL OR clk.user_id IS NOT NULL)",
            'hit' => static function (array $r, array $ctx): ?array {
                $actions = (int)$r['actions'];
                return [
                    'subject' => 'user:' . (int)$r['user_id'] . ':' . $ctx['params']['today'],
                    'params' => [
                        'name' => bakery_watcher_people_name((string)$r['display_name']),
                        'actions' => bakery_watcher_num($actions),
                        'saves' => bakery_watcher_num($r['saves']),
                        'page' => $r['last_page'] !== null ? bakery_watcher_people_page_label((string)$r['last_page']) : '—',
                        'last_time' => bakery_watcher_people_hm($r['last_at']),
                        'clock_in' => bakery_watcher_people_hm($r['in_at']),
                    ],
                    'link' => 'login_history.php?user_id=' . (int)$r['user_id'] . '&range=today',
                    'score' => $actions,
                ];
            },
        ],

        'people_day_so_far' => [
            'kind' => 'activity',
            'cadence' => 'hourly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Stops count only stores with bread on a working driver; delivered uses all three signals; portal counts real stores.',
            'evidence' => 'context',
            'window' => 'now',
            'group' => 'today_feed',
            'requires' => array_values(array_unique(array_merge(
                ['request_log', 'users', 'daily_order_assignments', 'daily_orders', 'customers', 'time_clock_punches',
                    'login_audit'],
                bakery_watcher_facts_requires('driver_working', 'has_positive_qty', 'not_carry', 'removed_for_day',
                    'delivered', 'real_customer', 'human_user')
            ))),
            'limit' => 1,
            // Today's stops, as the Planning Console counts live stops: a
            // non-cancelled stop on a working (non-archived) driver, for an
            // open store with bread or a special order that day, not a carry
            // copy and not taken off the route. A stop still parked on an
            // archived driver is nobody's stop (people_driver_account_mismatch).
            // Delivered is any of the three signals. Portal use counts real
            // stores, not sign-in sessions.
            'sql' => "WITH p AS (SELECT :today AS d),
                ppl AS (
                    SELECT COUNT(DISTINCT r.user_id) AS people,
                        COUNT(DISTINCT CASE WHEN r.role IN ('driver', 'driver_assistant') THEN r.user_id END) AS drivers,
                        COUNT(DISTINCT CASE WHEN r.role IN ('administrator', 'manager', 'sales') THEN r.user_id END) AS office,
                        COUNT(DISTINCT CASE WHEN r.role IN ('cashier', 'baker') THEN r.user_id END) AS shop,
                        MIN(r.occurred_at) AS first_at, MAX(r.occurred_at) AS last_at
                    FROM p
                    JOIN request_log r ON r.occurred_at >= TIMESTAMP(p.d) AND r.occurred_at < TIMESTAMP(p.d) + INTERVAL 1 DAY
                    JOIN users u ON u.id = r.user_id AND $human
                    WHERE r.actor = 'human' AND r.kind IN ('page', 'save', 'api')
                      AND r.page NOT IN ($noise) AND r.page NOT LIKE 'watcher%'
                ),
                sx AS (
                    SELECT CASE WHEN " . bakery_watcher_sql_delivered('o', 'a') . " THEN 1 ELSE 0 END AS done
                    FROM p
                    JOIN daily_order_assignments a ON a.delivery_date = p.d AND a.driver_id <> 0
                        AND COALESCE(a.delivery_status, 'pending') <> 'cancelled'
                    JOIN drivers sd ON sd.id = a.driver_id AND " . bakery_watcher_sql_driver_working('sd') . "
                    JOIN daily_orders o ON o.id = a.daily_order_id AND o.order_date = a.delivery_date
                    JOIN customers c ON c.id = o.customer_id AND c.is_active = 1
                        AND " . bakery_watcher_sql_real_customer('c') . "
                    WHERE " . bakery_watcher_sql_has_positive_qty('o') . "
                      AND " . bakery_watcher_sql_not_carry('o') . "
                      AND NOT " . bakery_watcher_sql_removed_for_day('o') . "
                ),
                st AS (
                    SELECT COUNT(*) AS stops, COALESCE(SUM(sx.done), 0) AS done FROM sx
                ),
                ck AS (
                    SELECT COUNT(DISTINCT t.user_id) AS clocked
                    FROM p
                    JOIN time_clock_punches t ON t.clock_in_at >= TIMESTAMP(p.d) AND t.clock_in_at < TIMESTAMP(p.d) + INTERVAL 1 DAY
                    JOIN users u ON u.id = t.user_id AND $human
                ),
                po AS (
                    SELECT COUNT(DISTINCT la.customer_id) AS portal
                    FROM p
                    JOIN request_log r ON r.occurred_at >= TIMESTAMP(p.d) AND r.occurred_at < TIMESTAMP(p.d) + INTERVAL 1 DAY
                    JOIN login_audit la ON la.id = r.login_audit_id AND la.auth_type = 'customer'
                    JOIN customers c ON c.id = la.customer_id AND " . bakery_watcher_sql_real_customer('c') . "
                    WHERE r.actor = 'customer'
                )
                SELECT ppl.people, ppl.drivers, ppl.office, ppl.shop, ppl.first_at, ppl.last_at,
                    st.stops, st.done, ck.clocked, po.portal
                FROM ppl, st, ck, po",
            'hit' => static function (array $r, array $ctx): ?array {
                $people = (int)$r['people'];
                // Nothing has happened yet (the small hours, or a quiet holiday):
                // stops on the board alone are not a day worth narrating.
                if ($people === 0 && (int)$r['done'] === 0 && (int)$r['clocked'] === 0 && (int)$r['portal'] === 0) {
                    return null;
                }
                return [
                    'subject' => 'day:' . $ctx['params']['today'],
                    'params' => [
                        'people' => bakery_watcher_num($people),
                        'drivers' => bakery_watcher_num($r['drivers']),
                        'office' => bakery_watcher_num($r['office']),
                        'shop' => bakery_watcher_num($r['shop']),
                        'first_time' => bakery_watcher_people_hm($r['first_at']),
                        'last_time' => bakery_watcher_people_hm($r['last_at']),
                        'done' => bakery_watcher_num($r['done']),
                        'stops' => bakery_watcher_num($r['stops']),
                        'clocked' => bakery_watcher_num($r['clocked']),
                        'portal' => bakery_watcher_num($r['portal']),
                    ],
                    'link' => 'login_history.php?range=today',
                    'score' => $people,
                ];
            },
        ],

        'people_punches_need_decision' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Wording: names leave time, and gives the everyday reasons a clock-out is missed before blaming anyone.',
            // The punches exist; what is missing is a clock-out or a manager's
            // decision. It proves nothing about the hours actually worked.
            'evidence' => 'missing',
            'window' => 'this_week',
            'requires' => ['time_clock_punches', 'users', 'request_log'],
            'limit' => 8,
            // The time clock's own rules decide what payroll may count
            // (bakery_time_clock_counts_for_payroll), so the Watcher and the
            // Time Clock screen always agree.
            // A person whose account nobody has used in 45 days and who only has
            // an old open punch left is people_dormant_accounts instead.
            'run' => static function (PDO $db, array $ctx): array {
                require_once __DIR__ . '/time_clock.php';
                $stmt = $db->prepare(
                    'SELECT t.id, t.user_id, t.clock_in_at, t.clock_out_at, t.override_note, t.overridden_by_user_id,
                        t.overridden_at, u.display_name,
                        (u.last_login_at >= NOW() - INTERVAL 45 DAY OR q.user_id IS NOT NULL) AS in_use
                     FROM time_clock_punches t
                     JOIN users u ON u.id = t.user_id AND u.is_active = 1 AND ' . bakery_watcher_sql_human_user('u') . '
                     LEFT JOIN (
                        SELECT DISTINCT user_id FROM request_log
                        WHERE occurred_at >= NOW() - INTERVAL 45 DAY AND user_id IS NOT NULL
                     ) q ON q.user_id = u.id
                     WHERE t.clock_in_at >= :d90ago OR t.clock_out_at IS NULL
                     ORDER BY t.user_id, t.clock_in_at DESC'
                );
                $stmt->execute(['d90ago' => $ctx['params']['d90ago']]);
                $since = $ctx['params']['d21ago'];
                $people = [];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                    $uid = (int)$p['user_id'];
                    $person = $people[$uid] ?? ['name' => (string)$p['display_name'], 'waiting' => 0, 'open' => 0,
                        'minutes' => 0, 'oldest' => null, 'oldest_closed' => null, 'bad' => 0, 'last10' => 0,
                        'in_use' => (int)$p['in_use'] === 1];
                    $flags = bakery_time_clock_flags($p);
                    $open = $p['clock_out_at'] === null || $p['clock_out_at'] === '';
                    $in = substr((string)$p['clock_in_at'], 0, 10);
                    // A punch closed within two minutes is a double tap on the
                    // button, not a shift, so it is left out of "the last 10".
                    $tap = !$open && strtotime((string)$p['clock_out_at']) - strtotime((string)$p['clock_in_at']) < 120;
                    if (!$tap && $person['last10'] < 10) {
                        $person['last10']++;
                        if (array_intersect($flags, ['no_out', 'auto_closed', 'long', 'next_day'])) {
                            $person['bad']++;
                        }
                    }
                    $staleOpen = $open && in_array('no_out', $flags, true);
                    if (!bakery_time_clock_counts_for_payroll($p) && ($in >= $since || $staleOpen)) {
                        $person['waiting']++;
                        $person['oldest'] = $person['oldest'] === null ? $in : min($person['oldest'], $in);
                        if ($staleOpen) {
                            $person['open']++;
                        } else {
                            $mins = (int)round((strtotime((string)$p['clock_out_at']) - strtotime((string)$p['clock_in_at'])) / 60);
                            // A shift counts for at most 12 hours: many run 24 h or more
                            // only because the clock-out was missed.
                            $person['minutes'] += max(0, min($mins, 720));
                            $person['oldest_closed'] = $person['oldest_closed'] === null ? $in : min($person['oldest_closed'], $in);
                        }
                    }
                    $people[$uid] = $person;
                }
                $hits = [];
                foreach ($people as $uid => $person) {
                    if ($person['waiting'] === 0 || (!$person['in_use'] && $person['waiting'] === $person['open'])) {
                        continue;
                    }
                    $week = bakery_time_clock_week_monday($person['oldest_closed'] ?? $ctx['params']['today']);
                    $hits[] = [
                        'subject' => 'user:' . $uid,
                        'params' => [
                            'name' => bakery_watcher_people_name($person['name']),
                            'waiting' => bakery_watcher_num($person['waiting']),
                            'oldest_day' => $person['oldest'],
                            'hours' => bakery_watcher_num(round($person['minutes'] / 60)),
                            'open' => bakery_watcher_num($person['open']),
                            'bad' => bakery_watcher_num($person['bad']),
                            'last10' => bakery_watcher_num($person['last10']),
                            'week_day' => $week,
                        ],
                        'link' => 'time_clock.php?week=' . $week,
                        'score' => $person['waiting'] * 10 + $person['minutes'] / 60,
                    ];
                }
                return $hits;
            },
        ],

        'people_worked_without_punch' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Wording no longer reads as misconduct and lists the innocent reasons; keeps its notes when the request log is empty.',
            // A missing punch is missing information, not proof that hours
            // were worked unpaid or that anyone skipped a punch on purpose.
            'evidence' => 'missing',
            'window' => 'this_week',
            'requires' => ['request_log', 'time_clock_punches', 'users', 'roles'],
            'limit' => 8,
            // Drivers and shop staff punch themselves (includes/time_clock.php).
            // A "worked" day is 10 or more screens or saves; an open punch
            // covers at most 14 hours. Today is left out (the day is not over).
            // src: with no staff activity logged at all for the 14 days the
            // log itself is missing, so the rule throws "no source data" and
            // the engine keeps the notes rather than clearing them.
            'sql' => "WITH src AS (
                    SELECT EXISTS (SELECT 1 FROM request_log s
                                   WHERE s.occurred_at >= TIMESTAMP(:d14ago) AND s.occurred_at < TIMESTAMP(:today)
                                     AND s.actor = 'human') AS has_log
                ), worked AS (
                    SELECT r.user_id, DATE(r.occurred_at) AS d
                    FROM request_log r
                    WHERE r.occurred_at >= TIMESTAMP(:d14ago) AND r.occurred_at < TIMESTAMP(:today)
                      AND r.actor = 'human' AND r.user_id IS NOT NULL
                      AND r.role IN ('driver', 'driver_assistant', 'baker', 'cashier')
                      AND r.kind IN ('page', 'save', 'api')
                      AND r.page NOT IN ($noise)
                    GROUP BY r.user_id, DATE(r.occurred_at)
                    HAVING COUNT(*) >= 10
                ), missed AS (
                    SELECT w.user_id, w.d FROM worked w
                    WHERE NOT EXISTS (
                        SELECT 1 FROM time_clock_punches p
                        WHERE p.user_id = w.user_id AND p.clock_in_at < w.d + INTERVAL 1 DAY
                          AND COALESCE(p.clock_out_at, LEAST(NOW(), p.clock_in_at + INTERVAL 14 HOUR)) >= w.d)
                )
                SELECT src.has_log, g.user_id, g.display_name, g.driver_id, g.days_missed, g.last_worked,
                    DATE(COALESCE((SELECT MAX(p2.clock_in_at) FROM time_clock_punches p2 WHERE p2.user_id = g.user_id),
                        g.created_at)) AS last_punch
                FROM src
                LEFT JOIN (
                    SELECT m.user_id, u.display_name, u.driver_id, u.created_at, COUNT(*) AS days_missed, MAX(m.d) AS last_worked
                    FROM missed m
                    JOIN users u ON u.id = m.user_id AND u.is_active = 1 AND $human
                    GROUP BY m.user_id, u.display_name, u.driver_id, u.created_at
                    HAVING COUNT(*) >= 3
                ) g ON 1 = 1
                ORDER BY g.user_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if ((int)$r['has_log'] !== 1) {
                    throw new RuntimeException('no source data: request_log has no staff activity in the last 14 days');
                }
                if ($r['user_id'] === null) {
                    return null;
                }
                $entities = ['user' => [(int)$r['user_id']]];
                if ((int)($r['driver_id'] ?? 0) > 0) {
                    $entities['driver'] = [(int)$r['driver_id']];
                }
                return [
                    'subject' => 'user:' . (int)$r['user_id'],
                    'params' => [
                        'name' => bakery_watcher_people_name((string)$r['display_name']),
                        'days' => bakery_watcher_num($r['days_missed']),
                        'last_day' => (string)$r['last_worked'],
                        'punch_day' => (string)$r['last_punch'],
                    ],
                    'link' => 'time_clock.php',
                    'score' => (int)$r['days_missed'],
                    'entities' => $entities,
                ];
            },
        ],

        'people_signin_lockout' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 2,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Reads whole days (yesterday and today), so a sliding 24-hour cut no longer shrinks a burst and clears it early.',
            'evidence' => 'verified',
            'window' => 'now',
            'requires' => ['login_audit', 'users'],
            'limit' => 5,
            // One burst = one network on one day. The address is used only to
            // group inside SQL; the hit keeps a short hash for its subject.
            // Whole bakery days: yesterday and today. A 24-hour sliding cut
            // split yesterday's burst and could drop it below 5 tries halfway
            // through, clearing the note before anyone read it.
            'sql' => "WITH b AS (
                    SELECT DATE(f.login_at) AS d, f.ip_address AS net,
                        MIN(f.login_at) AS first_at, MAX(f.login_at) AS last_at, COUNT(*) AS fails,
                        SUM(f.failure_reason = 'rate_limited') AS limited, SUM(f.user_id IS NULL) AS unknown_tries,
                        GROUP_CONCAT(DISTINCT u.display_name ORDER BY u.display_name SEPARATOR '|') AS names,
                        GROUP_CONCAT(DISTINCT f.user_id ORDER BY f.user_id SEPARATOR ',') AS user_ids
                    FROM login_audit f
                    LEFT JOIN users u ON u.id = f.user_id
                    WHERE f.auth_type = 'staff' AND f.outcome = 'failure' AND f.login_at >= TIMESTAMP(:yesterday)
                    GROUP BY DATE(f.login_at), f.ip_address
                    HAVING COUNT(*) >= 5 OR SUM(f.failure_reason = 'rate_limited') > 0
                )
                SELECT b.d, LEFT(SHA2(COALESCE(b.net, ''), 256), 10) AS src, b.first_at, b.last_at, b.fails,
                    b.limited, b.unknown_tries, b.names, b.user_ids,
                    (SELECT COUNT(*) FROM login_audit s
                      WHERE s.auth_type = 'staff' AND s.outcome = 'success' AND s.ip_address = b.net
                        AND s.login_at >= b.first_at AND s.login_at < b.last_at + INTERVAL 2 HOUR) AS got_in
                FROM b
                ORDER BY b.d, src",
            'hit' => static function (array $r, array $ctx): ?array {
                // Someone who typed a code wrong and then got in is not locked out.
                if ((int)$r['got_in'] > 0) {
                    return null;
                }
                $limited = (int)$r['limited'];
                $who = [];
                foreach (explode('|', (string)($r['names'] ?? '')) as $n) {
                    if (trim($n) !== '') {
                        $who[] = bakery_watcher_people_name($n);
                    }
                }
                return [
                    'subject' => 'signin:' . $r['d'] . ':' . $r['src'],
                    'params' => [
                        'fail_day' => (string)$r['d'],
                        'first_time' => bakery_watcher_people_hm($r['first_at']),
                        'last_time' => bakery_watcher_people_hm($r['last_at']),
                        'fails' => bakery_watcher_num($r['fails']),
                        'limited' => bakery_watcher_num($limited),
                        'unknown' => bakery_watcher_num($r['unknown_tries']),
                        'who' => $who === [] ? '—' : implode(', ', $who),
                    ],
                    'severity' => $limited > 0 ? 2 : 1,
                    'link' => 'login_history.php?from=' . $r['d'] . '&until=' . $r['d'],
                    'score' => (int)$r['fails'] + 5 * $limited,
                    'entities' => ['user' => array_values(array_filter(array_map('intval',
                        explode(',', (string)($r['user_ids'] ?? ''))))), 'day' => [(string)$r['d']]],
                ];
            },
        ],

        'people_dormant_accounts' => [
            'kind' => 'risk',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            // The account is on, its code works and nobody signed in with it
            // since that day: all read from the users and sign-in records.
            'evidence' => 'verified',
            'window' => 'anytime',
            'requires' => ['users', 'roles', 'login_audit', 'request_log', 'drivers', 'daily_order_assignments'],
            'limit' => 12,
            // users.last_login_at also moves on a trusted-device restore, which
            // writes no login_audit row, so the later of the two is used. A
            // login linked to a driver who still has stops is left to
            // delivery_driver_not_signed_in: that driver needs signing in, not
            // switching off.
            'sql' => "SELECT u.id AS user_id, u.display_name, u.driver_id, ro.slug AS role,
                    DATE(GREATEST(COALESCE(u.last_login_at, u.created_at), COALESCE(la.last_ok, u.created_at))) AS last_used
                FROM users u
                LEFT JOIN roles ro ON ro.id = u.role_id
                LEFT JOIN (
                    SELECT user_id, MAX(login_at) AS last_ok FROM login_audit
                    WHERE auth_type = 'staff' AND outcome = 'success' GROUP BY user_id
                ) la ON la.user_id = u.id
                LEFT JOIN (
                    SELECT DISTINCT user_id FROM request_log
                    WHERE occurred_at >= NOW() - INTERVAL 45 DAY AND user_id IS NOT NULL
                ) q ON q.user_id = u.id
                WHERE u.is_active = 1 AND COALESCE(u.is_bot, 0) = 0 AND q.user_id IS NULL
                  AND COALESCE(u.login_code, '') <> ''
                  AND NOT EXISTS (SELECT 1 FROM drivers d JOIN daily_order_assignments a ON a.driver_id = d.id
                                  WHERE d.id = u.driver_id AND d.archived = 0 AND a.delivery_date >= :d14ago)
                  AND GREATEST(COALESCE(u.last_login_at, u.created_at), COALESCE(la.last_ok, u.created_at)) < NOW() - INTERVAL 45 DAY",
            'hit' => static function (array $r, array $ctx): ?array {
                $role = (string)$r['role'];
                $powerful = in_array($role, ['administrator', 'manager'], true);
                $idleDays = (int)((strtotime($ctx['params']['today']) - strtotime((string)$r['last_used'])) / 86400);
                return [
                    'subject' => 'user:' . (int)$r['user_id'],
                    'params' => [
                        'name' => bakery_watcher_people_name((string)$r['display_name']),
                        'last_day' => (string)$r['last_used'],
                    ],
                    'severity' => $powerful ? 2 : 1,
                    'link' => 'users.php?edit=' . (int)$r['user_id'],
                    'score' => ($role === 'administrator' ? 2000 : ($powerful ? 1000 : 0)) + $idleDays,
                    'entities' => (int)($r['driver_id'] ?? 0) > 0
                        ? ['user' => [(int)$r['user_id']], 'driver' => [(int)$r['driver_id']]]
                        : ['user' => [(int)$r['user_id']]],
                ];
            },
        ],

        'people_blocked_screen' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 2,
            'since' => '2026-12-25',
            'changed' => 'Keeps its notes when the request log has no staff activity for the 4 weeks.',
            'evidence' => 'question',
            'window' => 'anytime',
            'requires' => ['request_log', 'users'],
            'limit' => 6,
            // Screen opens only. A refused background call (for example the
            // route refresh on Complete Delivery) is a developer matter, not a
            // question about who may see a screen. One refusal is a stray tap
            // on an old link; it takes two in four weeks to ask.
            // src: an empty log for the 4 weeks is missing data, not "nobody
            // was turned away", so the rule throws and the notes are kept.
            'sql' => "SELECT src.has_log, g.role, g.page, g.times, g.people, g.user_id, g.user_ids, g.last_at, g.display_name
                FROM (
                    SELECT EXISTS (SELECT 1 FROM request_log s
                                   WHERE s.occurred_at >= NOW() - INTERVAL 28 DAY AND s.actor = 'human') AS has_log
                ) src
                LEFT JOIN (
                    SELECT r.role, r.page, COUNT(*) AS times, COUNT(DISTINCT r.user_id) AS people,
                        SUBSTRING_INDEX(GROUP_CONCAT(r.user_id ORDER BY r.occurred_at DESC SEPARATOR '|'), '|', 1) AS user_id,
                        GROUP_CONCAT(DISTINCT r.user_id ORDER BY r.user_id SEPARATOR ',') AS user_ids,
                        MAX(r.occurred_at) AS last_at,
                        SUBSTRING_INDEX(GROUP_CONCAT(u.display_name ORDER BY r.occurred_at DESC SEPARATOR '|'), '|', 1) AS display_name
                    FROM request_log r
                    JOIN users u ON u.id = r.user_id AND $human AND u.is_active = 1
                    WHERE r.occurred_at >= NOW() - INTERVAL 28 DAY AND r.status = 403
                      AND r.method = 'GET' AND r.kind = 'page' AND r.actor = 'human'
                      AND r.role <> 'administrator' AND r.page NOT IN ($noise)
                    GROUP BY r.role, r.page
                    HAVING COUNT(*) >= 2
                ) g ON 1 = 1
                ORDER BY g.role, g.page",
            'hit' => static function (array $r, array $ctx): ?array {
                if ((int)$r['has_log'] !== 1) {
                    throw new RuntimeException('no source data: request_log has no staff activity in the last 28 days');
                }
                if ($r['page'] === null) {
                    return null;
                }
                $name = bakery_watcher_people_name((string)$r['display_name']);
                $others = (int)$r['people'] - 1;
                return [
                    'subject' => 'role:' . $r['role'] . ':page:' . $r['page'],
                    'params' => [
                        'name' => $others > 0 ? $name . ' +' . $others : $name,
                        'page' => bakery_watcher_people_page_label((string)$r['page']),
                        'times' => bakery_watcher_num($r['times']),
                        'last_day' => substr((string)$r['last_at'], 0, 10),
                    ],
                    'link' => 'users.php?edit=' . (int)$r['user_id'],
                    'score' => (int)$r['times'],
                    'entities' => ['user' => array_values(array_filter(array_map('intval',
                        explode(',', (string)($r['user_ids'] ?? '')))))],
                ];
            },
        ],

        'people_driver_account_mismatch' => [
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 3,
            'since' => '2026-12-25',
            'changed' => 'A stop marked delivered before its own date stays upcoming and is counted apart; a stop the driver delivered before the archive is left out.',
            // The stops and standing rows on an archived driver are read
            // straight from the route tables. Not protected: the per-order
            // safety check is delivery_unrouted_orders_upcoming, which counts
            // these same upcoming orders as needing a driver (except one
            // already marked delivered ahead of its date, which only this
            // note keeps as upcoming).
            'evidence' => 'verified',
            'window' => 'before_routes',
            'group' => 'standing_vs_routes',
            'requires' => array_values(array_unique(array_merge(
                ['drivers', 'standing_routes', 'daily_order_assignments', 'daily_orders', 'customers', 'daily_order_items'],
                bakery_watcher_facts_requires('driver_working', 'wants_delivery', 'delivered', 'goods_qty', 'real_customer')
            ))),
            'limit' => 6,
            // An archived driver who still owns standing-route stores or dated
            // stops in the 7-day horizon. An active driver who never signs in
            // is delivery_driver_not_signed_in, and a single unrouted order in
            // the next days is delivery_unrouted_orders_upcoming; this note is
            // about the driver record that keeps producing them.
            // Archived-driver definitions (bakery_watcher_facts.php): a driver
            // counts as archived from the archive day itself (GW-2), so stops
            // from DATE(archived_at) on are on nobody's van. With no archive
            // time only today onward is read. A stop counts when it is not
            // cancelled and the store wants bread that day (goods or an open
            // special order, no skip or pause).
            // When a delivered signal was recorded matters (done_at: the
            // confirmation, else the stop's own update, else the order's):
            // - recorded before the stop's own date, it is not a delivery: the
            //   stop stays upcoming while its date is ahead, and once its date
            //   has passed it counts as "marked delivered early" (early);
            // - recorded on or after the stop's date but before the archive
            //   time, the driver delivered it while still working: history,
            //   left out;
            // - recorded on or after both, it went out under the archived name
            //   (since_done).
            // A stop is upcoming while its date is today or later and it has
            // no on-time delivery; every other stop counts in since.
            'sql' => "WITH p AS (SELECT :today AS t),
                pcs AS (
                    SELECT i.daily_order_id, SUM(" . bakery_watcher_sql_goods_qty('i') . ") AS pcs
                    FROM daily_order_items i
                    JOIN daily_orders io ON io.id = i.daily_order_id
                    WHERE io.order_date >= :today AND io.order_date < :d7ahead
                      AND " . bakery_watcher_sql_goods_line('i') . "
                    GROUP BY i.daily_order_id
                ),
                sig AS (
                    SELECT a.driver_id, c.id AS customer_id, c.name AS store, d.archived_at, p.t,
                        CASE WHEN " . bakery_watcher_sql_delivered('o', 'a') . "
                            THEN COALESCE(o.delivery_confirmed_at,
                                CASE WHEN a.delivery_status = 'delivered' THEN a.updated_at END, o.updated_at)
                        END AS done_at,
                        a.delivery_date, COALESCE(pcs.pcs, 0) AS pieces
                    FROM p
                    JOIN drivers d ON NOT (" . bakery_watcher_sql_driver_working('d') . ")
                    JOIN daily_order_assignments a ON a.driver_id = d.id
                        AND a.delivery_date >= COALESCE(DATE(d.archived_at), p.t)
                        AND a.delivery_date < p.t + INTERVAL 7 DAY
                        AND COALESCE(a.delivery_status, 'pending') <> 'cancelled'
                    JOIN daily_orders o ON o.id = a.daily_order_id AND o.order_date = a.delivery_date
                    JOIN customers c ON c.id = o.customer_id AND c.is_active = 1
                        AND " . bakery_watcher_sql_real_customer('c') . "
                    LEFT JOIN pcs ON pcs.daily_order_id = o.id
                    WHERE " . bakery_watcher_sql_wants_delivery('o') . "
                ), timed AS (
                    SELECT sig.*,
                        CASE WHEN done_at IS NOT NULL AND DATE(done_at) >= delivery_date THEN 1 ELSE 0 END AS on_time,
                        CASE WHEN done_at IS NOT NULL AND DATE(done_at) < delivery_date THEN 1 ELSE 0 END AS early
                    FROM sig
                ), dated AS (
                    SELECT driver_id, customer_id, store, delivery_date, pieces, on_time, early,
                        CASE WHEN delivery_date >= t AND on_time = 0 THEN 0 ELSE 1 END AS past
                    FROM timed
                    WHERE NOT (on_time = 1 AND archived_at IS NOT NULL AND done_at < archived_at)
                ), standing AS (
                    SELECT sr.driver_id, c.id AS customer_id, c.name AS store
                    FROM standing_routes sr
                    JOIN drivers d ON d.id = sr.driver_id AND NOT (" . bakery_watcher_sql_driver_working('d') . ")
                    JOIN customers c ON c.id = sr.customer_id AND c.is_active = 1 AND c.archived_at IS NULL
                        AND " . bakery_watcher_sql_real_customer('c') . "
                ), allx AS (
                    SELECT driver_id, customer_id, store, past, past * on_time AS past_done, past * early AS past_early,
                        1 - past AS ahead,
                        CASE WHEN past = 0 THEN pieces ELSE 0 END AS ahead_pieces,
                        CASE WHEN past = 0 THEN delivery_date END AS ahead_day, 0 AS weekly
                    FROM dated
                    UNION ALL
                    SELECT driver_id, customer_id, store, 0, 0, 0, 0, 0, NULL, 1 FROM standing
                )
                SELECT d.id AS driver_id, d.name, DATE(d.archived_at) AS archived_day,
                    SUM(x.past) AS since_archive, SUM(x.past_done) AS since_done, SUM(x.past_early) AS since_early,
                    SUM(x.ahead) AS upcoming, SUM(x.ahead_pieces) AS upcoming_pieces, MIN(x.ahead_day) AS first_ahead,
                    SUM(x.weekly) AS standing, COUNT(DISTINCT x.store) AS store_count,
                    GROUP_CONCAT(DISTINCT x.store ORDER BY x.store SEPARATOR '|') AS stores,
                    GROUP_CONCAT(DISTINCT x.customer_id ORDER BY x.customer_id SEPARATOR ',') AS customer_ids
                FROM allx x
                JOIN drivers d ON d.id = x.driver_id
                GROUP BY d.id, d.name, d.archived_at
                ORDER BY d.id",
            'hit' => static function (array $r, array $ctx): ?array {
                $names = array_values(array_filter(array_map('trim', explode('|', (string)$r['stores'])), 'strlen'));
                $more = count($names) - 3;
                $stores = implode(', ', array_slice($names, 0, 3)) . ($more > 0 ? ' +' . $more : '');
                $upcoming = (int)$r['upcoming'];
                $hit = [
                    'subject' => 'driver:' . (int)$r['driver_id'],
                    'params' => [
                        'driver' => bakery_watcher_people_name((string)$r['name']),
                        'archived_day' => $r['archived_day'] !== null ? (string)$r['archived_day'] : '—',
                        'standing' => bakery_watcher_num($r['standing']),
                        'upcoming' => bakery_watcher_num($upcoming),
                        'since' => bakery_watcher_num($r['since_archive']),
                        'since_done' => bakery_watcher_num($r['since_done']),
                        'since_early' => bakery_watcher_num($r['since_early']),
                        'stores' => $stores === '' ? '—' : $stores,
                    ],
                    'link' => 'standing_routes.php?driver_id=' . (int)$r['driver_id'],
                    'score' => $upcoming * 3 + (int)$r['standing'] * 2 + (int)$r['since_archive'],
                    'entities' => [
                        'driver' => [(int)$r['driver_id']],
                        'customer' => array_values(array_filter(array_map('intval',
                            explode(',', (string)($r['customer_ids'] ?? ''))))),
                    ],
                ];
                if ($upcoming > 0) {
                    $hit['act_by'] = (string)$r['first_ahead'];
                    $hit['pieces'] = (int)$r['upcoming_pieces'];
                }
                return $hit;
            },
        ],
    ];
}

/**
 * First name for a note. A system account's label ("Local Admin") is kept
 * whole, since its first word alone means nothing.
 */
function bakery_watcher_people_name(string $displayName): string
{
    $displayName = trim(preg_replace('/\s+/', ' ', $displayName));
    if ($displayName === '') {
        return '?';
    }
    if (preg_match('/\b(admin|administrator|manager|local|test|bot|agent|staff|shop)\b/i', $displayName)) {
        return $displayName;
    }
    return explode(' ', $displayName)[0];
}

/** Wall-clock time (bakery time) from a DB timestamp string, or a dash. */
function bakery_watcher_people_hm($value): string
{
    $value = (string)$value;
    return preg_match('/\d{2}:\d{2}/', $value, $m) ? $m[0] : '—';
}

/**
 * The menu's own (English) name for a page key, stable whatever language
 * the pass runs in, so a note does not flip each time a different reader
 * triggers the pass.
 */
function bakery_watcher_people_page_label(string $page): string
{
    static $labels = null;
    if ($labels === null) {
        $labels = [];
        if (is_file(__DIR__ . '/navigation_catalog.php') && is_file(__DIR__ . '/login_history_insights.php')) {
            require_once __DIR__ . '/navigation_catalog.php';
            require_once __DIR__ . '/login_history_insights.php';
            foreach (bakery_login_history_page_catalog() as $key => $meta) {
                $labels[(string)$key] = (string)($meta['label'] ?? $key);
            }
        }
    }
    return $labels[$page] ?? ucwords(str_replace('_', ' ', $page));
}
