<?php
/**
 * Bakery Watcher rules: system (claim #304).
 *
 * How the app itself is doing: the overnight order build, errors, slow or
 * refused saves, schema updates waiting, menu screens nobody opens, agent
 * (bot) accounts, and the Watcher's own routines. Read-only SQL over
 * request_log, client_errors, login_audit*, operational_events, field_audit,
 * schema_migrations and the watcher_* tables. Bot accounts (users.is_bot) are
 * kept out of people's usage. Text: watcher.r.<id>.* in lang/en.php and
 * lang/es.php.
 *
 * Time: the pass pins the connection to Pacific time, so NOW(), DATE(ts) and
 * TIME(ts) read in bakery time. Build times come from the cron_run metadata
 * (written in Pacific time by PHP) where it matters.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/** First name of a person, or the whole name of an agent (bot) account. */
function bakery_watcher_system_who($displayName, $isBot = 0): string
{
    $name = trim((string)$displayName);
    if ($name === '') {
        return '?';
    }
    if ((int)$isBot === 1) {
        return $name;
    }
    $parts = preg_split('/\s+/', $name);
    return (string)($parts[0] ?? $name);
}

/**
 * The menu label for a page key (route_manager -> Route Manager), from the
 * navigation catalog, else the key in words. Screen names stay as the menu
 * shows them.
 */
function bakery_watcher_system_screen(string $page): string
{
    static $labels = null;
    $page = strtolower(preg_replace('/\.php$/', '', basename(trim($page))));
    if ($labels === null) {
        $labels = [];
        if (!function_exists('bakery_navigation_catalog') && is_file(__DIR__ . '/navigation_catalog.php')) {
            require_once __DIR__ . '/navigation_catalog.php';
        }
        if (function_exists('bakery_navigation_catalog')) {
            foreach (bakery_navigation_catalog() as $group) {
                foreach ((array)($group['items'] ?? []) as $item) {
                    $path = (string)parse_url((string)($item['href'] ?? ''), PHP_URL_PATH);
                    $key = basename($path, '.php');
                    if ($key !== '' && !isset($labels[$key]) && strpos((string)($item['href'] ?? ''), '?') === false) {
                        $labels[$key] = (string)$item['label'];
                    }
                }
            }
        }
        $labels += ['index' => 'Operations Dashboard', 'driver' => 'My Route', 'complete_delivery' => 'Delivery save',
            'customer_portal' => 'Customer portal', 'survey' => 'Customer survey', 'staff_alerts_api' => 'Alert bell',
            'login_audit_api' => 'Usage beacon', 'call_headquarters' => 'Call Headquarters'];
    }
    if ($page === '') {
        return '?';
    }
    return $labels[$page] ?? ucwords(str_replace('_', ' ', $page));
}

/** The menu's usage tag for a page key (everyday / moderate / occasional), or '' when not in the menu. */
function bakery_watcher_system_menu_usage(string $page): string
{
    static $usage = null;
    if ($usage === null) {
        $usage = [];
        if (!function_exists('bakery_navigation_catalog') && is_file(__DIR__ . '/navigation_catalog.php')) {
            require_once __DIR__ . '/navigation_catalog.php';
        }
        if (function_exists('bakery_navigation_catalog')) {
            foreach (bakery_navigation_catalog() as $group) {
                foreach ((array)($group['items'] ?? []) as $item) {
                    $key = basename((string)parse_url((string)($item['href'] ?? ''), PHP_URL_PATH), '.php');
                    if ($key !== '' && !isset($usage[$key])) {
                        $usage[$key] = (string)($item['usage'] ?? 'moderate');
                    }
                }
            }
        }
    }
    return $usage[$page] ?? '';
}

/** True when the page is a real screen file in this app (for links). */
function bakery_watcher_system_page_exists(string $page): bool
{
    $page = preg_replace('/\.php$/', '', basename(trim($page)));
    return $page !== '' && preg_match('/^[a-z0-9_]+$/', $page) && is_file(dirname(__DIR__) . '/' . $page . '.php');
}

/** Seconds with one decimal, from milliseconds: 5.4 */
function bakery_watcher_system_secs($ms): string
{
    return number_format(((float)$ms) / 1000, 1);
}

/**
 * A browser error message made safe to show: the Ref code, quoted strings,
 * long numbers and links are masked, and it is cut short.
 */
function bakery_watcher_system_mask_error(string $message): string
{
    $m = preg_replace('/Ref [A-Z0-9]{6}\b/i', 'Ref *', $message);
    $m = preg_replace('/"[^"]*"|\'[^\']*\'|`[^`]*`/', '…', (string)$m);
    $m = preg_replace('#https?://\S+#i', '…', (string)$m);
    $m = preg_replace('/[0-9]{3,}/', '#', (string)$m);
    $m = trim(preg_replace('/\s+/', ' ', (string)$m));
    return function_exists('mb_substr') ? mb_substr($m, 0, 80) : substr($m, 0, 80);
}

/** @return array<string, array<string, mixed>> */
function bakery_watcher_rules_system(): array
{
    // Roles whose first page after 3 AM starts the overnight build (header beacon).
    $beaconRoles = function_exists('bakery_demand_self_heal_roles')
        ? bakery_demand_self_heal_roles()
        : ['administrator', 'manager', 'driver', 'driver_assistant', 'sales'];
    $beaconIn = implode(', ', array_map(static function ($r): string {
        return "'" . preg_replace('/[^a-z_]/', '', (string)$r) . "'";
    }, $beaconRoles));

    // Role words for sentences, in both languages.
    $roleWords = [
        'cashier' => ['cashier', 'caja'],
        'baker' => ['baker', 'panadería'],
        'driver' => ['driver', 'reparto'],
        'manager' => ['manager', 'gerencia'],
        'administrator' => ['administrator', 'administración'],
    ];

    /* ---- system_unused_menu_screens (run: reuses bakery_navigation_catalog) ---- */
    $unusedMenuHit = static function (array $r, array $ctx): ?array {
        // Setup and admin screens ('occasional') are expected to sit unopened for weeks.
        if ($r['usage'] === 'occasional') {
            return null;
        }
        $everyday = $r['usage'] === 'everyday';
        $opens28 = (int)$r['opens_28d'];
        $opens60 = (int)$r['opens_60d'];
        if ($everyday ? $opens28 >= 3 : $opens60 > 0) {
            return null;
        }
        $usageWords = ['everyday' => ['every day', 'diario'], 'moderate' => ['every week', 'semanal'],
            'occasional' => ['now and then', 'ocasional']];
        $words = $usageWords[$r['usage']] ?? $usageWords['moderate'];
        return [
            'subject' => 'page:' . $r['page'],
            'params' => [
                'screen' => $r['label'],
                'opens' => bakery_watcher_num($everyday ? $opens28 : $opens60),
                'window' => $everyday ? 28 : 60,
                'usage_en' => $words[0],
                'usage_es' => $words[1],
            ],
            'severity' => $everyday ? 2 : 1,
            'link' => bakery_watcher_system_page_exists($r['page']) ? $r['page'] . '.php' : null,
            'score' => ($everyday ? 100 : 0) - ($everyday ? $opens28 : $opens60),
        ];
    };

    /* ---- system_migration_pending (run: reuses the shipped schema id list) ---- */
    $migrationHit = static function (array $r, array $ctx): ?array {
        $id = (string)$r['id'];
        if (!preg_match('/^(\d{3})_([a-z0-9_]+)$/i', $id, $m)) {
            return null;
        }
        return [
            'subject' => 'migration:' . $id,
            'params' => [
                'number' => $m[1],
                'change' => str_replace('_', ' ', $m[2]),
            ],
            'severity' => 2,
            'score' => (int)$m[1],
        ];
    };

    /* ---- system_watcher_health (run: compares the journal with bakery_watcher_rules) ---- */
    $watcherHealthHit = static function (array $r, array $ctx): ?array {
        static $names = null;
        if ($names === null) {
            $names = ['en' => [], 'es' => []];
            if (function_exists('bakery_load_lang_catalog')) {
                foreach (['en', 'es'] as $lang) {
                    try {
                        $names[$lang] = (array)bakery_load_lang_catalog($lang);
                    } catch (Throwable $e) {
                        $names[$lang] = [];
                    }
                }
            }
        }
        $id = (string)$r['rule_id'];
        $verdicts = [
            'erroring' => ['kept failing with an error', 'siguió fallando con un error', 2],
            'slow' => ['was slow', 'estuvo lenta', 1],
            'not_running' => ['did not run', 'no se ejecutó', 1],
            'blocked' => ['could not run because a table is missing', 'no pudo correr porque falta una tabla', 1],
        ];
        $v = $verdicts[$r['verdict']] ?? null;
        if ($v === null) {
            return null;
        }
        $key = 'watcher.r.' . $id . '.name';
        return [
            'subject' => 'rule:' . $id,
            'params' => [
                'routine_en' => (string)($names['en'][$key] ?? $id),
                'routine_es' => (string)($names['es'][$key] ?? $names['en'][$key] ?? $id),
                'verdict_en' => $v[0],
                'verdict_es' => $v[1],
                'checks' => bakery_watcher_num($r['runs']),
                'failures' => bakery_watcher_num($r['errors']),
                'avg_ms' => bakery_watcher_num($r['avg_ms']),
                'budget_ms' => bakery_watcher_num($r['budget_ms']),
            ],
            'severity' => $v[2],
            'link' => 'watcher.php?view=routines',
            'score' => (int)$r['errors'] * 10 + (int)$r['avg_ms'] / 100,
        ];
    };

    return [

        /* Today's order build: when, who started it, and how far ahead orders exist. */
        'system_overnight_build_today' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['operational_events', 'daily_orders', 'daily_order_items', 'customers', 'users'],
            'sql' => "WITH b AS (
                    SELECT e.operational_date, e.actor_user_id,
                           JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.last_run_at')) AS run_at,
                           JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.source')) AS src,
                           JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.through_date')) AS through_date,
                           CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.orders_created')) AS SIGNED) AS orders_created,
                           ROW_NUMBER() OVER (ORDER BY e.occurred_at DESC) AS rn
                    FROM operational_events e
                    WHERE e.event_type = 'cron_run'
                      AND e.occurred_at >= NOW() - INTERVAL 14 DAY
                      AND JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.name')) = 'demand_scheduler'
                      AND JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.outcome')) = 'ok')
                SELECT b.operational_date AS build_day, b.run_at, b.src, b.through_date, b.orders_created,
                       DATEDIFF(b.through_date, :today) AS days_left,
                       DATEDIFF(:today, b.operational_date) AS days_since,
                       u.display_name, COALESCE(u.is_bot, 0) AS is_bot,
                       (SELECT COUNT(*) FROM daily_orders d
                         JOIN customers c ON c.id = d.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                         WHERE d.order_date = :today
                           AND EXISTS (SELECT 1 FROM daily_order_items i WHERE i.daily_order_id = d.id AND i.quantity > 0)) AS orders_today
                FROM b
                LEFT JOIN users u ON u.id = b.actor_user_id
                WHERE b.rn = 1",
            'hit' => static function (array $r, array $ctx): ?array {
                $today = $ctx['params']['today'];
                $daysLeft = (int)$r['days_left'];
                $daysSince = (int)$r['days_since'];
                $runAt = (string)$r['run_at'];
                $time = strlen($runAt) >= 16 ? substr($runAt, 11, 5) : '?';
                $who = bakery_watcher_system_who($r['display_name'], $r['is_bot']);
                $whoEn = $r['src'] === 'cron' ? 'the nightly job' : $who;
                $whoEs = $r['src'] === 'cron' ? 'la tarea nocturna' : $who;
                $severity = 1;
                if ($daysSince >= 2 || $daysLeft <= 3) {
                    $severity = 2;
                }
                if ($daysLeft <= 1) {
                    $severity = 3;
                }
                return [
                    'subject' => 'day:' . $today,
                    'params' => [
                        'build_day' => (string)$r['build_day'],
                        'build_time' => $time,
                        'started_by_en' => $whoEn,
                        'started_by_es' => $whoEs,
                        'created' => bakery_watcher_num($r['orders_created']),
                        'through_day' => (string)$r['through_date'],
                        'ahead' => bakery_watcher_num(max(0, $daysLeft)),
                        'orders_now' => bakery_watcher_num($r['orders_today']),
                    ],
                    'severity' => $severity,
                    'link' => 'daily_orders.php?date=' . $today,
                    'score' => 10 - $daysLeft,
                ];
            },
        ],

        /* The overnight build never runs from a nightly job: it waits for a staff phone. */
        'system_overnight_job' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['operational_events', 'users'],
            'sql' => "WITH RECURSIVE days AS (
                    SELECT CAST(:d14ago AS DATE) AS d
                    UNION ALL SELECT d + INTERVAL 1 DAY FROM days WHERE d < CAST(:yesterday AS DATE)),
                runs AS (
                    SELECT e.operational_date AS d, e.actor_user_id,
                           JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.source')) AS src,
                           JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.outcome')) AS outcome,
                           SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.last_run_at')), 12, 8) AS run_time_pt,
                           ROW_NUMBER() OVER (PARTITION BY e.operational_date ORDER BY e.occurred_at) AS rn
                    FROM operational_events e
                    WHERE e.event_type = 'cron_run'
                      AND e.occurred_at >= NOW() - INTERVAL 16 DAY
                      AND e.operational_date >= :d14ago
                      AND JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.name')) = 'demand_scheduler'),
                other_jobs AS (
                    SELECT COUNT(*) AS n FROM operational_events x
                    WHERE x.event_type = 'cron_run' AND x.occurred_at >= NOW() - INTERVAL 14 DAY
                      AND JSON_UNQUOTE(JSON_EXTRACT(x.metadata, '$.name')) <> 'demand_scheduler')
                SELECT COUNT(*) AS days,
                       SUM(r.d IS NULL) AS days_without_run,
                       SUM(r.src = 'cron') AS days_by_cron,
                       SUM(r.src IS NOT NULL AND r.src <> 'cron') AS days_by_page_visit,
                       SUM(r.run_time_pt > '10:00:00') AS days_after_10am,
                       SUM(r.outcome <> 'ok') AS days_failed,
                       SUM(COALESCE(u.is_bot, 0) = 1) AS days_by_bot,
                       MAX(CASE WHEN r.d IS NULL THEN days.d END) AS last_missing_day,
                       (SELECT n FROM other_jobs) AS other_job_runs
                FROM days
                LEFT JOIN runs r ON r.d = days.d AND r.rn = 1
                LEFT JOIN users u ON u.id = r.actor_user_id",
            'hit' => static function (array $r, array $ctx): ?array {
                $byCron = (int)$r['days_by_cron'];
                $byVisit = (int)$r['days_by_page_visit'];
                $missing = (int)$r['days_without_run'];
                $late = (int)$r['days_after_10am'];
                // Quiet once a real nightly job carries most days and none were missed or late.
                if ($byVisit <= $byCron && $missing === 0 && $late === 0 && (int)$r['days_failed'] === 0) {
                    return null;
                }
                $severity = ($missing >= 2 || (int)$r['days_failed'] >= 2) ? 3 : 2;
                return [
                    'subject' => 'job:demand_scheduler',
                    'params' => [
                        'cron_days' => bakery_watcher_num($byCron),
                        'visit_days' => bakery_watcher_num($byVisit),
                        'bot_days' => bakery_watcher_num($r['days_by_bot']),
                        'late_days' => bakery_watcher_num($late),
                        'missed_days' => bakery_watcher_num($missing),
                        'failed_days' => bakery_watcher_num($r['days_failed']),
                        'other_runs' => bakery_watcher_num($r['other_job_runs']),
                    ],
                    'severity' => $severity,
                    'link' => 'route_health.php',
                    'score' => $missing * 3 + $late * 2 + $byVisit,
                ];
            },
        ],

        /* Nobody has touched the app for 3 hours in a normally busy window on a route day. */
        'system_quiet_workday' => [
            'kind' => 'risk',
            'cadence' => 'live',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['request_log', 'daily_order_assignments', 'daily_orders', 'customers'],
            'sql' => "SELECT
                    (SELECT COUNT(*) FROM request_log WHERE actor = 'human'
                        AND occurred_at >= NOW() - INTERVAL 3 HOUR AND occurred_at < NOW()) AS last_3h,
                    (SELECT COUNT(*) FROM request_log WHERE actor = 'human'
                        AND occurred_at >= NOW() - INTERVAL 1 DAY - INTERVAL 3 HOUR AND occurred_at < NOW() - INTERVAL 1 DAY) AS same_1d,
                    (SELECT COUNT(*) FROM request_log WHERE actor = 'human'
                        AND occurred_at >= NOW() - INTERVAL 2 DAY - INTERVAL 3 HOUR AND occurred_at < NOW() - INTERVAL 2 DAY) AS same_2d,
                    (SELECT COUNT(*) FROM request_log WHERE actor = 'human'
                        AND occurred_at >= NOW() - INTERVAL 7 DAY - INTERVAL 3 HOUR AND occurred_at < NOW() - INTERVAL 7 DAY) AS same_7d,
                    s.stops_today, s.delivered_today,
                    (SELECT DATE_FORMAT(MAX(occurred_at), '%H:%i') FROM request_log
                        WHERE actor = 'human' AND occurred_at >= TIMESTAMP(:today) AND occurred_at < NOW()) AS last_human_time
                FROM (
                    SELECT COUNT(*) AS stops_today,
                           SUM(a.delivery_status IN ('delivered', 'failed') OR o.delivery_confirmed_at IS NOT NULL
                               OR o.status IN ('delivered', 'invoiced')) AS delivered_today
                    FROM daily_order_assignments a
                    JOIN daily_orders o ON o.id = a.daily_order_id
                    JOIN customers c ON c.id = o.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                    WHERE a.delivery_date = :today AND a.delivery_status NOT IN ('cancelled', 'rescheduled')) s",
            'hit' => static function (array $r, array $ctx): ?array {
                $hour = (int)$ctx['params']['hour'];
                if ($hour < 9 || $hour > 15) {
                    return null;
                }
                $usual = min((int)$r['same_1d'], (int)$r['same_2d'], (int)$r['same_7d']);
                if ((int)$r['last_3h'] > 0 || $usual < 10 || (int)$r['stops_today'] <= 0) {
                    return null;
                }
                // All of today's stops already delivered: an early finish, not a problem.
                if ((int)$r['delivered_today'] >= (int)$r['stops_today']) {
                    return null;
                }
                $today = $ctx['params']['today'];
                return [
                    'subject' => 'day:' . $today,
                    'params' => [
                        'stops' => bakery_watcher_num($r['stops_today']),
                        'delivered' => bakery_watcher_num($r['delivered_today']),
                        'usual' => bakery_watcher_num($usual),
                        'last_seen' => $r['last_human_time'] !== null ? (string)$r['last_human_time'] : '—',
                    ],
                    'severity' => 2,
                    'link' => 'route_manager.php?date=' . $today,
                    'score' => (int)$r['stops_today'] - (int)$r['delivered_today'],
                ];
            },
        ],

        /* A screen crashed on the server, or the same phone error repeats or is new. */
        'system_errors' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['client_errors', 'request_log', 'users'],
            'limit' => 6,
            'sql' => "WITH e AS (
                    SELECT 'browser' AS src,
                           LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(COALESCE(ce.page_path, ''), '?', 1), '/', -1), '.php', 1)) AS pg,
                           LEFT(REGEXP_REPLACE(ce.message, 'Ref [A-Z0-9]{6} ', 'Ref * '), 120) AS sig,
                           ce.user_id, ce.created_at AS at_
                    FROM client_errors ce
                    LEFT JOIN users bu ON bu.id = ce.user_id
                    WHERE ce.created_at >= NOW() - INTERVAL 1 DAY AND COALESCE(bu.is_bot, 0) = 0
                    UNION ALL
                    SELECT 'server', page,
                           CONCAT('server ', COALESCE(error, CONCAT('http ', status)), IF(view_key IS NULL OR view_key = '', '', CONCAT(' (', view_key, ')'))),
                           user_id, occurred_at
                    FROM request_log
                    WHERE occurred_at >= NOW() - INTERVAL 1 DAY AND (status >= 500 OR error IS NOT NULL) AND actor <> 'bot')
                SELECT e.src, e.pg, e.sig, COUNT(*) AS hits, COUNT(DISTINCT e.user_id) AS people,
                       MAX(e.at_) AS last_at,
                       CASE WHEN e.src = 'browser' THEN
                           (SELECT MIN(c.created_at) FROM client_errors c
                             WHERE LEFT(REGEXP_REPLACE(c.message, 'Ref [A-Z0-9]{6} ', 'Ref * '), 120) = e.sig) END AS first_ever,
                       CASE WHEN e.src = 'browser' THEN
                           (SELECT COUNT(DISTINCT DATE(c.created_at)) FROM client_errors c
                             WHERE c.created_at >= NOW() - INTERVAL 30 DAY
                               AND LEFT(REGEXP_REPLACE(c.message, 'Ref [A-Z0-9]{6} ', 'Ref * '), 120) = e.sig)
                       ELSE
                           (SELECT COUNT(DISTINCT DATE(q.occurred_at)) FROM request_log q
                             WHERE q.page = e.pg AND q.occurred_at >= NOW() - INTERVAL 30 DAY
                               AND (q.status >= 500 OR q.error IS NOT NULL) AND q.actor <> 'bot') END AS days_30d
                FROM e
                GROUP BY e.src, e.pg, e.sig
                HAVING COUNT(*) >= 3 OR e.src = 'server' OR first_ever >= NOW() - INTERVAL 1 DAY",
            'hit' => static function (array $r, array $ctx): ?array {
                $page = (string)$r['pg'];
                $server = $r['src'] === 'server';
                // Errors on the driver's route or delivery saves can lose a delivery record.
                $critical = in_array($page, ['driver', 'complete_delivery', 'upload_driver_photo', 'time_clock', 'driver_stops'], true);
                $what = $server
                    ? str_replace('_', ' ', trim(preg_replace('/[^a-z0-9_ ()]/i', '', (string)$r['sig'])))
                    : bakery_watcher_system_mask_error((string)$r['sig']);
                return [
                    'subject' => 'error:' . $r['src'] . ':' . $page . ':' . substr(md5((string)$r['sig']), 0, 10),
                    'params' => [
                        'screen' => bakery_watcher_system_screen($page),
                        'error_text' => $what,
                        'times' => bakery_watcher_num($r['hits']),
                        'people' => bakery_watcher_num($r['people']),
                        'days_month' => bakery_watcher_num(max(1, (int)$r['days_30d'])),
                    ],
                    'severity' => $critical ? 3 : 2,
                    'link' => $server ? 'login_history.php?view=usage' : 'login_history.php?view=client_errors',
                    'score' => (int)$r['hits'] + ($critical ? 100 : 0),
                ];
            },
        ],

        /* A screen or save that people wait 2-5 seconds for. */
        'system_slow_screens' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['request_log', 'users'],
            'limit' => 6,
            'sql' => "WITH base AS (
                    SELECT rl.id, rl.page, rl.kind, COALESCE(rl.view_key, '') AS vk, rl.server_ms, rl.client_load_ms, rl.occurred_at,
                           CASE WHEN rl.server_ms >= 1500 AND NOT EXISTS (
                               SELECT 1 FROM request_log o
                               WHERE o.occurred_at BETWEEN rl.occurred_at - INTERVAL 60 SECOND AND rl.occurred_at + INTERVAL 60 SECOND
                                 AND o.server_ms >= 1500 AND o.page <> rl.page) THEN 1 ELSE 0 END AS slow_alone
                    FROM request_log rl
                    JOIN users u ON u.id = rl.user_id AND u.is_bot = 0
                    WHERE rl.occurred_at >= NOW() - INTERVAL 7 DAY AND rl.kind IN ('page', 'save', 'api')),
                r AS (
                    SELECT b.*,
                           ROW_NUMBER() OVER (PARTITION BY b.page, b.kind, b.vk ORDER BY b.server_ms) AS rs,
                           COUNT(*) OVER (PARTITION BY b.page, b.kind, b.vk) AS n,
                           ROW_NUMBER() OVER (PARTITION BY b.page, b.kind, b.vk ORDER BY COALESCE(b.client_load_ms, 0)) AS rc,
                           SUM(b.client_load_ms IS NOT NULL) OVER (PARTITION BY b.page, b.kind, b.vk) AS nc
                    FROM base b)
                SELECT page, kind, vk AS view_key, MAX(n) AS hits,
                       MAX(CASE WHEN rs = CEIL(n * 0.9) THEN server_ms END) AS server_p90_ms,
                       SUM(slow_alone) AS slow_alone,
                       SUM(slow_alone = 1 OR client_load_ms >= 2500) AS slow_runs,
                       MAX(server_ms) AS server_max_ms,
                       MAX(CASE WHEN nc >= 8 AND rc = n - nc + CEIL(nc * 0.9) THEN client_load_ms END) AS phone_p90_ms
                FROM r
                GROUP BY page, kind, vk
                HAVING (MAX(n) >= 5 AND server_p90_ms >= 1000) OR slow_alone >= 2 OR phone_p90_ms >= 2500",
            'hit' => static function (array $r, array $ctx): ?array {
                $p90 = (int)$r['server_p90_ms'];
                $phone = (int)$r['phone_p90_ms'];
                $slowest = max((int)$r['server_max_ms'], $phone);
                $action = trim((string)$r['view_key']) !== '' ? str_replace('_', ' ', (string)$r['view_key']) : '—';
                return [
                    'subject' => 'screen:' . $r['page'] . ':' . $r['kind'] . ':' . $r['view_key'],
                    'params' => [
                        'screen' => bakery_watcher_system_screen((string)$r['page']),
                        'action' => $action,
                        'slow_count' => bakery_watcher_num($r['slow_runs']),
                        'max_secs' => bakery_watcher_system_secs($slowest),
                        'uses' => bakery_watcher_num($r['hits']),
                    ],
                    // A rare office action that is slow twice is a note; a slow save or an often-used slow screen is worth a look.
                    'severity' => ($r['kind'] === 'save' || ($slowest >= 5000 && (int)$r['hits'] >= 5)) ? 2 : 1,
                    'link' => 'login_history.php?view=usage',
                    'score' => $slowest,
                ];
            },
        ],

        /* A person's real save was refused and not retried successfully. */
        'system_refused_saves' => [
            'kind' => 'risk',
            'cadence' => 'live',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['request_log', 'users'],
            'limit' => 6,
            'sql' => "SELECT g.*, u.display_name,
                       (SELECT COUNT(*) FROM request_log ok
                         WHERE ok.occurred_at > g.last_at AND ok.occurred_at < g.last_at + INTERVAL 30 MINUTE
                           AND ok.user_id = g.user_id AND ok.page = g.page AND COALESCE(ok.view_key, '') = g.vk
                           AND ok.status < 400) AS retried_ok
                FROM (
                    SELECT r.page, COALESCE(r.view_key, '') AS vk, r.user_id, r.status, COUNT(*) AS n, MAX(r.occurred_at) AS last_at
                    FROM request_log r
                    JOIN users u ON u.id = r.user_id AND u.is_bot = 0
                    WHERE r.occurred_at >= NOW() - INTERVAL 1 DAY
                      AND r.method = 'POST' AND r.kind IN ('save', 'api') AND r.status IN (401, 403, 419)
                      AND COALESCE(r.view_key, '') NOT IN ('route_snapshot', 'list', 'plan_search', 'get_delivery_summary',
                          'get_tracking_data', 'get_deliveries', 'driver_last_used')
                    GROUP BY r.page, COALESCE(r.view_key, ''), r.user_id, r.status) g
                JOIN users u ON u.id = g.user_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if ((int)$r['retried_ok'] > 0) {
                    return null;
                }
                $page = (string)$r['page'];
                $day = substr((string)$r['last_at'], 0, 10);
                $delivery = in_array($page, ['complete_delivery', 'driver', 'upload_driver_photo'], true);
                return [
                    'subject' => 'refused:' . (int)$r['user_id'] . ':' . $page . ':' . $r['vk'] . ':' . $day,
                    'params' => [
                        'person' => bakery_watcher_system_who($r['display_name']),
                        'screen' => bakery_watcher_system_screen($page),
                        'action' => $r['vk'] !== '' ? str_replace('_', ' ', (string)$r['vk']) : '—',
                        'times' => bakery_watcher_num($r['n']),
                        'at_time' => substr((string)$r['last_at'], 11, 5),
                        'when_day' => $day,
                    ],
                    'severity' => $delivery ? 3 : 2,
                    'link' => $delivery ? 'route_manager.php?date=' . $day : 'login_history.php?view=records',
                    'score' => (int)$r['n'] + ($delivery ? 100 : 0),
                ];
            },
        ],

        /* Schema updates shipped in code but not applied to this database. */
        'system_migration_pending' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['schema_migrations'],
            'run' => static function (PDO $db, array $ctx) use ($migrationHit): array {
                require_once __DIR__ . '/schema_migration_numbers.php';
                require_once __DIR__ . '/hosted_migration_runtime.php';
                $applied = $db->query('SELECT id FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
                $applied = array_map('strval', $applied ?: []);
                $shipped = function_exists('bakery_hosted_migration_shipped_git_ids') ? bakery_hosted_migration_shipped_git_ids() : [];
                if (function_exists('bakery_schema_migration_ids_from_dir') && is_dir(dirname(__DIR__) . '/database/schema')) {
                    $shipped = array_merge($shipped, bakery_schema_migration_ids_from_dir());
                }
                // Before the ledger existed, and the historical duplicate numbers whose sibling is applied.
                $skip = ['001_baseline' => true, '002_auth' => true, '007_baker_role' => true];
                $appliedSet = array_flip($applied);
                foreach (bakery_schema_historical_duplicate_prefixes() as $siblings) {
                    $anyApplied = false;
                    foreach ($siblings as $sib) {
                        $anyApplied = $anyApplied || isset($appliedSet[$sib]);
                    }
                    if ($anyApplied) {
                        foreach ($siblings as $sib) {
                            $skip[$sib] = true;
                        }
                    }
                }
                $hits = [];
                foreach (array_unique($shipped) as $id) {
                    if (isset($appliedSet[$id]) || isset($skip[$id])) {
                        continue;
                    }
                    // One-user role probes (114, 115 ...) are never applied: a role change is a Staff screen action.
                    if (function_exists('bakery_hosted_migration_id_targets_one_user') && bakery_hosted_migration_id_targets_one_user($id)) {
                        continue;
                    }
                    $hit = $migrationHit(['id' => $id], $ctx);
                    if ($hit !== null) {
                        $hits[] = $hit;
                    }
                }
                return $hits;
            },
            'hit' => $migrationHit,
        ],

        /* Menu screens nobody opens (the owner wants shorter menus). */
        'system_unused_menu_screens' => [
            'kind' => 'idea',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['request_log', 'login_audit_activity', 'login_audit', 'users'],
            'limit' => 12,
            'run' => static function (PDO $db, array $ctx) use ($unusedMenuHit): array {
                require_once __DIR__ . '/navigation_catalog.php';
                $sql = "SELECT pg, MAX(o28) AS o28, MAX(o60) AS o60 FROM (
                        SELECT r.page AS pg,
                               SUM(r.occurred_at >= NOW() - INTERVAL 28 DAY) AS o28, COUNT(*) AS o60
                        FROM request_log r JOIN users u ON u.id = r.user_id AND u.is_bot = 0
                        WHERE r.kind = 'page' AND r.method = 'GET' AND r.occurred_at >= NOW() - INTERVAL 60 DAY
                        GROUP BY r.page
                        UNION ALL
                        SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(a.page_path, '?', 1), '/', -1), '.php', 1) AS pg,
                               SUM(a.occurred_at >= NOW() - INTERVAL 28 DAY), COUNT(*)
                        FROM login_audit_activity a
                        JOIN login_audit l ON l.id = a.login_audit_id
                        JOIN users u ON u.id = l.user_id AND u.is_bot = 0
                        WHERE a.event_type = 'page_view' AND a.actor_type = 'human' AND a.occurred_at >= NOW() - INTERVAL 60 DAY
                        GROUP BY pg) x
                    GROUP BY pg";
                $views = [];
                foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $views[strtolower((string)$row['pg'])] = $row;
                }
                $seen = [];
                $hits = [];
                foreach (bakery_navigation_catalog() as $group) {
                    foreach ((array)($group['items'] ?? []) as $item) {
                        $path = (string)parse_url((string)($item['href'] ?? ''), PHP_URL_PATH);
                        $page = basename($path, '.php');
                        // The Watcher's own screen is new; a page listed twice counts once.
                        if ($page === '' || $page === 'watcher' || isset($seen[$page])) {
                            continue;
                        }
                        $seen[$page] = true;
                        $usage = function_exists('bakery_navigation_normalize_usage')
                            ? bakery_navigation_normalize_usage($item['usage'] ?? '') : (string)($item['usage'] ?? 'moderate');
                        $hit = $unusedMenuHit([
                            'page' => $page,
                            'label' => (string)($item['label'] ?? $page),
                            'usage' => $usage,
                            'opens_28d' => (int)($views[$page]['o28'] ?? 0),
                            'opens_60d' => (int)($views[$page]['o60'] ?? 0),
                        ], $ctx);
                        if ($hit !== null) {
                            $hits[] = $hit;
                        }
                    }
                }
                return $hits;
            },
            'hit' => $unusedMenuHit,
        ],

        /* A screen used on many days went almost silent: where did that work go? */
        'system_screen_dropped' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['login_audit_activity', 'login_audit', 'users', 'request_log'],
            'limit' => 6,
            'sql' => "WITH la AS (
                    SELECT LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(a.page_path, '?', 1), '/', -1), '.php', 1)) AS pg,
                           SUM(a.occurred_at < NOW() - INTERVAL 28 DAY) AS views_before,
                           SUM(a.occurred_at >= NOW() - INTERVAL 28 DAY) AS views_recent,
                           COUNT(DISTINCT CASE WHEN a.occurred_at < NOW() - INTERVAL 28 DAY THEN DATE(a.occurred_at) END) AS days_before,
                           COUNT(DISTINCT CASE WHEN a.occurred_at < NOW() - INTERVAL 28 DAY THEN l.user_id END) AS people_before,
                           MAX(a.occurred_at) AS last_at
                    FROM login_audit_activity a
                    JOIN login_audit l ON l.id = a.login_audit_id
                    LEFT JOIN users u ON u.id = l.user_id
                    WHERE a.event_type = 'page_view' AND a.actor_type = 'human' AND COALESCE(u.is_bot, 0) = 0
                      AND a.occurred_at >= NOW() - INTERVAL 56 DAY
                    GROUP BY pg),
                rl AS (
                    SELECT r.page AS pg, COUNT(*) AS views_recent_rl, MAX(r.occurred_at) AS last_rl
                    FROM request_log r JOIN users u ON u.id = r.user_id AND u.is_bot = 0
                    WHERE r.kind = 'page' AND r.occurred_at >= NOW() - INTERVAL 28 DAY
                    GROUP BY r.page)
                SELECT la.pg, la.views_before, GREATEST(la.views_recent, COALESCE(rl.views_recent_rl, 0)) AS views_recent,
                       la.days_before, la.people_before,
                       DATE(GREATEST(la.last_at, COALESCE(rl.last_rl, la.last_at))) AS last_day
                FROM la LEFT JOIN rl ON rl.pg = la.pg
                WHERE la.views_before >= 15 AND la.days_before >= 5
                  AND GREATEST(la.views_recent, COALESCE(rl.views_recent_rl, 0)) * 4 <= la.views_before",
            'hit' => static function (array $r, array $ctx): ?array {
                $page = (string)$r['pg'];
                if (!bakery_watcher_system_page_exists($page) || in_array($page, ['login', 'logout', 'index'], true)) {
                    return null;
                }
                // An everyday menu screen now opened under 3 times is already raised by system_unused_menu_screens.
                if ((int)$r['views_recent'] < 3 && bakery_watcher_system_menu_usage($page) === 'everyday') {
                    return null;
                }
                return [
                    'subject' => 'page:' . $page,
                    'params' => [
                        'screen' => bakery_watcher_system_screen($page),
                        'before' => bakery_watcher_num($r['views_before']),
                        'busy_days' => bakery_watcher_num($r['days_before']),
                        'recent' => bakery_watcher_num($r['views_recent']),
                        'since_day' => $ctx['params']['d28ago'],
                        'last_day' => (string)$r['last_day'],
                    ],
                    'severity' => 1,
                    'link' => $page . '.php',
                    'score' => (int)$r['views_before'] - 4 * (int)$r['views_recent'],
                ];
            },
        ],

        /* One person's phone opens a screen much slower than others in the same job. */
        'system_slow_phone' => [
            'kind' => 'tip',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['request_log', 'users'],
            'limit' => 4,
            'sql' => "WITH t AS (
                    SELECT r.user_id, r.role, r.page, r.client_load_ms, r.ect,
                           ROW_NUMBER() OVER (PARTITION BY r.user_id, r.page ORDER BY r.client_load_ms) AS rn,
                           COUNT(*) OVER (PARTITION BY r.user_id, r.page) AS cnt
                    FROM request_log r
                    JOIN users u ON u.id = r.user_id AND u.is_bot = 0
                    WHERE r.actor = 'human' AND r.kind = 'page' AND r.device = 'phone' AND r.client_load_ms IS NOT NULL
                      AND r.role IN ('driver', 'driver_assistant', 'cashier', 'baker')
                      AND r.occurred_at >= NOW() - INTERVAL 14 DAY),
                u AS (
                    SELECT user_id, role, page, cnt,
                           MAX(CASE WHEN rn = CEIL(cnt * 0.5) THEN client_load_ms END) AS p50,
                           SUM(client_load_ms >= 3000) AS over_3s,
                           ROUND(100 * SUM(ect IN ('2g', '3g', 'slow-2g')) / cnt) AS pct_slow_network
                    FROM t GROUP BY user_id, role, page, cnt HAVING cnt >= 10)
                SELECT u.user_id, u.role, u.page, u.cnt, u.p50, u.over_3s, MIN(o.p50) AS best_same_role_p50,
                       u.pct_slow_network, us.display_name
                FROM u
                JOIN u o ON o.page = u.page AND o.role = u.role AND o.user_id <> u.user_id
                JOIN users us ON us.id = u.user_id
                GROUP BY u.user_id, u.role, u.page, u.cnt, u.p50, u.over_3s, u.pct_slow_network, us.display_name
                HAVING u.p50 >= 1.8 * MIN(o.p50) AND (u.p50 >= 1500 OR u.over_3s * 10 >= u.cnt)",
            'hit' => static function (array $r, array $ctx): ?array {
                $best = max(1, (int)$r['best_same_role_p50']);
                return [
                    'subject' => 'user:' . (int)$r['user_id'] . ':' . $r['page'],
                    'params' => [
                        'person' => bakery_watcher_system_who($r['display_name']),
                        'screen' => bakery_watcher_system_screen((string)$r['page']),
                        'opens' => bakery_watcher_num($r['cnt']),
                        'slow_opens' => bakery_watcher_num($r['over_3s']),
                        'median_secs' => bakery_watcher_system_secs($r['p50']),
                        'best_secs' => bakery_watcher_system_secs($best),
                        'ratio' => number_format((int)$r['p50'] / $best, 1),
                        'weak_signal' => bakery_watcher_pct(((int)$r['pct_slow_network']) / 100),
                    ],
                    'severity' => 1,
                    'score' => (int)$r['cnt'] * ((int)$r['p50'] - $best) / 1000,
                ];
            },
        ],

        /* Staff outside the beacon roles are in hours before the build starts. */
        'system_build_could_start_earlier' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['request_log', 'users', 'operational_events'],
            'sql' => "WITH firsts AS (
                    SELECT DATE(r.occurred_at) AS d,
                           MIN(CASE WHEN r.role NOT IN ($beaconIn) AND r.role <> '' THEN r.occurred_at END) AS first_other
                    FROM request_log r
                    JOIN users u ON u.id = r.user_id AND u.is_bot = 0
                    WHERE r.occurred_at >= TIMESTAMP(:d14ago) AND r.occurred_at < TIMESTAMP(:today)
                      AND TIME(r.occurred_at) >= '03:00:00'
                    GROUP BY DATE(r.occurred_at)),
                builds AS (
                    SELECT e.operational_date AS d, MIN(e.occurred_at) AS built_at
                    FROM operational_events e
                    WHERE e.event_type = 'cron_run' AND e.occurred_at >= TIMESTAMP(:d14ago)
                      AND JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.name')) = 'demand_scheduler'
                    GROUP BY e.operational_date),
                waits AS (
                    SELECT f.d, f.first_other, b.built_at, TIMESTAMPDIFF(MINUTE, f.first_other, b.built_at) AS wait_min,
                           (SELECT r2.role FROM request_log r2 WHERE r2.occurred_at = f.first_other AND r2.user_id IS NOT NULL LIMIT 1) AS first_role
                    FROM firsts f JOIN builds b ON b.d = f.d
                    WHERE f.first_other IS NOT NULL AND TIMESTAMPDIFF(MINUTE, f.first_other, b.built_at) >= 60)
                SELECT COUNT(*) AS days, ROUND(AVG(wait_min)) AS avg_wait_min, MAX(wait_min) AS max_wait_min,
                       TIME_FORMAT(SEC_TO_TIME(ROUND(AVG(TIME_TO_SEC(TIME(first_other))))), '%H:%i') AS typical_first,
                       TIME_FORMAT(SEC_TO_TIME(ROUND(AVG(TIME_TO_SEC(TIME(built_at))))), '%H:%i') AS typical_build,
                       SUBSTRING_INDEX(GROUP_CONCAT(first_role ORDER BY first_role), ',', 1) AS any_role,
                       SUM(first_role = 'cashier') AS cashier_days
                FROM waits
                HAVING COUNT(*) >= 3",
            'hit' => static function (array $r, array $ctx) use ($roleWords): ?array {
                $role = (int)$r['cashier_days'] * 2 >= (int)$r['days'] ? 'cashier' : (string)$r['any_role'];
                $words = $roleWords[$role] ?? [$role, $role];
                return [
                    'subject' => 'build:early_staff',
                    'params' => [
                        'days' => bakery_watcher_num($r['days']),
                        'role_en' => $words[0],
                        'role_es' => $words[1],
                        'first_time' => (string)$r['typical_first'],
                        'build_time' => (string)$r['typical_build'],
                        'wait_hours' => number_format(((int)$r['avg_wait_min']) / 60, 1),
                    ],
                    'severity' => 1,
                    'link' => 'route_health.php',
                    'score' => (int)$r['days'],
                ];
            },
        ],

        /* The alert bell is opened a lot but its assign/acknowledge tools are never used. */
        'system_exception_work_unused' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['manager_exception_work', 'request_log', 'users'],
            'sql' => "SELECT
                    (SELECT COUNT(*) FROM manager_exception_work w) AS work_touched,
                    COUNT(*) AS bell_loads,
                    COUNT(DISTINCT b.user_id) AS bell_people,
                    (SELECT x.display_name FROM request_log r2 JOIN users x ON x.id = r2.user_id AND x.is_bot = 0
                      WHERE r2.page = 'staff_alerts_api' AND r2.occurred_at >= NOW() - INTERVAL 30 DAY
                      GROUP BY r2.user_id, x.display_name ORDER BY COUNT(*) DESC LIMIT 1) AS top_name,
                    (SELECT COUNT(*) FROM request_log r3 JOIN users y ON y.id = r3.user_id AND y.is_bot = 0
                      WHERE r3.page = 'staff_alerts_api' AND r3.occurred_at >= NOW() - INTERVAL 30 DAY
                      GROUP BY r3.user_id ORDER BY COUNT(*) DESC LIMIT 1) AS top_loads
                FROM request_log b
                JOIN users u ON u.id = b.user_id AND u.is_bot = 0
                WHERE b.page = 'staff_alerts_api' AND b.occurred_at >= NOW() - INTERVAL 30 DAY",
            'hit' => static function (array $r, array $ctx): ?array {
                $loads = (int)$r['bell_loads'];
                if ((int)$r['work_touched'] > 0 || $loads < 50) {
                    return null;
                }
                return [
                    'subject' => 'bell',
                    'params' => [
                        'loads' => bakery_watcher_num($loads),
                        'top_person' => bakery_watcher_system_who($r['top_name']),
                        'top_count' => bakery_watcher_num($r['top_loads']),
                        'people' => bakery_watcher_num($r['bell_people']),
                    ],
                    'severity' => 1,
                    'link' => 'manager.php',
                    'score' => $loads,
                ];
            },
        ],

        /* An agent (bot) account changed real orders, standing orders or customers. */
        'system_bot_changed_real_data' => [
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['users', 'request_log', 'operational_events', 'field_audit', 'customers', 'roles'],
            'limit' => 4,
            'sql' => "SELECT u.id AS user_id, u.display_name, ro.name AS role_name,
                       (SELECT COUNT(*) FROM request_log q
                         WHERE q.user_id = u.id AND q.method = 'POST' AND q.status < 400
                           AND q.page NOT IN ('login', 'logout', 'demand_self_heal', 'login_audit_api', 'client_error_api')
                           AND q.occurred_at >= NOW() - INTERVAL 14 DAY) AS saves,
                       (SELECT COUNT(DISTINCT DATE(q.occurred_at)) FROM request_log q
                         WHERE q.user_id = u.id AND q.method = 'POST' AND q.status < 400
                           AND q.page NOT IN ('login', 'logout', 'demand_self_heal', 'login_audit_api', 'client_error_api')
                           AND q.occurred_at >= NOW() - INTERVAL 14 DAY) AS save_days,
                       (SELECT COUNT(DISTINCT e.customer_id, e.operational_date) FROM operational_events e
                         JOIN customers c ON c.id = e.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                         WHERE e.actor_user_id = u.id AND e.occurred_at >= NOW() - INTERVAL 14 DAY
                           AND e.event_type IN ('daily_order_quantity_changed', 'daily_order_item_added', 'daily_order_cleared',
                               'daily_order_day_skipped', 'standing_order_restored', 'portal_daily_changed', 'portal_standing_changed')) AS store_days,
                       (SELECT COUNT(DISTINCT e.customer_id) FROM operational_events e
                         JOIN customers c ON c.id = e.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                         WHERE e.actor_user_id = u.id AND e.occurred_at >= NOW() - INTERVAL 14 DAY
                           AND e.event_type IN ('daily_order_quantity_changed', 'daily_order_item_added', 'daily_order_cleared',
                               'daily_order_day_skipped', 'standing_order_restored', 'portal_daily_changed', 'portal_standing_changed')) AS stores,
                       (SELECT COUNT(*) FROM field_audit f
                         WHERE f.actor_user_id = u.id AND f.created_at >= NOW() - INTERVAL 14 DAY) AS field_changes,
                       (SELECT DATE(MAX(q.occurred_at)) FROM request_log q
                         WHERE q.user_id = u.id AND q.method = 'POST' AND q.status < 400
                           AND q.page NOT IN ('login', 'logout', 'demand_self_heal', 'login_audit_api', 'client_error_api')
                           AND q.occurred_at >= NOW() - INTERVAL 14 DAY) AS last_day
                FROM users u
                LEFT JOIN roles ro ON ro.id = u.role_id
                WHERE u.is_bot = 1",
            'hit' => static function (array $r, array $ctx): ?array {
                $storeDays = (int)$r['store_days'];
                $fields = (int)$r['field_changes'];
                if ($storeDays === 0 && $fields === 0 && (int)$r['saves'] < 3) {
                    return null;
                }
                return [
                    'subject' => 'bot:' . (int)$r['user_id'],
                    'params' => [
                        'bot' => bakery_watcher_system_who($r['display_name'], 1),
                        'role' => (string)($r['role_name'] ?? '?'),
                        'saves' => bakery_watcher_num($r['saves']),
                        'save_days' => bakery_watcher_num($r['save_days']),
                        'store_days' => bakery_watcher_num($storeDays),
                        'stores' => bakery_watcher_num($r['stores']),
                        'fields' => bakery_watcher_num($fields),
                        'last_day' => (string)($r['last_day'] ?? $ctx['params']['today']),
                    ],
                    'severity' => $storeDays > 0 ? 2 : 1,
                    'link' => 'operational_timeline.php?user_id=' . (int)$r['user_id'] . '&date_from=' . $ctx['params']['d14ago']
                        . '&date_until=' . $ctx['params']['today'],
                    'score' => $storeDays * 10 + $fields,
                ];
            },
        ],

        /* An agent (bot) account keeps getting its saves refused. */
        'system_agent_account_failing' => [
            'kind' => 'improvement',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['request_log', 'users'],
            'limit' => 4,
            'sql' => "SELECT g.*, u.display_name,
                       (SELECT COUNT(*) FROM request_log ok
                         WHERE ok.occurred_at >= NOW() - INTERVAL 7 DAY AND ok.user_id = g.user_id
                           AND ok.page = g.page AND ok.method = g.method AND ok.status < 400) AS ok_same_page
                FROM (
                    SELECT r.user_id, r.page, r.method, r.status, COUNT(*) AS n,
                           COUNT(DISTINCT DATE(r.occurred_at)) AS days, DATE(MAX(r.occurred_at)) AS last_day
                    FROM request_log r
                    JOIN users b ON b.id = r.user_id AND b.is_bot = 1
                    WHERE r.occurred_at >= NOW() - INTERVAL 7 DAY AND r.status >= 400
                    GROUP BY r.user_id, r.page, r.method, r.status
                    HAVING COUNT(*) >= 5) g
                JOIN users u ON u.id = g.user_id",
            'hit' => static function (array $r, array $ctx): ?array {
                if ((int)$r['ok_same_page'] > 0) {
                    return null;
                }
                return [
                    'subject' => 'bot:' . (int)$r['user_id'] . ':' . $r['page'] . ':' . $r['status'],
                    'params' => [
                        'bot' => bakery_watcher_system_who($r['display_name'], 1),
                        'screen' => bakery_watcher_system_screen((string)$r['page']),
                        'times' => bakery_watcher_num($r['n']),
                        'days' => bakery_watcher_num($r['days']),
                        'status' => (string)(int)$r['status'],
                        'last_day' => (string)$r['last_day'],
                    ],
                    'severity' => 1,
                    'link' => 'users.php',
                    'score' => (int)$r['n'],
                ];
            },
        ],

        /* The Watcher checks its own routines: failing, slow, blocked or not running. */
        'system_watcher_health' => [
            'kind' => 'improvement',
            'cadence' => 'daily',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['watcher_rule_state', 'watcher_journal'],
            'limit' => 8,
            'run' => static function (PDO $db, array $ctx) use ($watcherHealthHit): array {
                // 'checked' journal lines are pruned after 14 days, so look back 14.
                $rows = $db->query(
                    "SELECT j.rule_id,
                            SUM(j.outcome IN ('checked', 'error')) AS runs,
                            SUM(j.outcome = 'error') AS errors,
                            SUM(j.outcome = 'skipped') AS skipped,
                            ROUND(AVG(CASE WHEN j.outcome IN ('checked', 'error') THEN j.ms END)) AS avg_ms,
                            MAX(j.occurred_at) AS last_run
                     FROM watcher_journal j
                     WHERE j.occurred_at >= NOW() - INTERVAL 14 DAY
                       AND j.outcome IN ('checked', 'error', 'skipped')
                     GROUP BY j.rule_id"
                )->fetchAll(PDO::FETCH_ASSOC);
                $byRule = [];
                foreach ($rows as $row) {
                    $byRule[(string)$row['rule_id']] = $row;
                }
                $muted = [];
                $firstRun = [];
                foreach ($db->query('SELECT rule_id, muted, runs, last_error FROM watcher_rule_state')->fetchAll(PDO::FETCH_ASSOC) as $s) {
                    $muted[(string)$s['rule_id']] = (int)$s['muted'] > 0;
                    $firstRun[(string)$s['rule_id']] = (int)$s['runs'];
                }
                // Did the Watcher run at all lately? If not, every rule looks idle: say nothing.
                if ($byRule === []) {
                    return [];
                }
                $hits = [];
                foreach (bakery_watcher_rules() as $id => $rule) {
                    if (!empty($muted[$id])) {
                        continue;
                    }
                    $j = $byRule[$id] ?? null;
                    $budget = (int)($rule['budget_ms'] ?? ($rule['cadence'] === 'live' ? 100 : 200));
                    $verdict = null;
                    if ($j === null) {
                        // A brand-new rule has had no chance yet; a weekly one may be between runs.
                        $verdict = isset($firstRun[$id]) ? 'not_running' : null;
                    } elseif ((int)$j['runs'] === 0 && (int)$j['skipped'] > 0) {
                        $verdict = 'blocked';
                    } elseif (((int)$j['errors'] >= 3 && (int)$j['errors'] * 20 >= (int)$j['runs'])
                        || ((int)$j['errors'] > 0 && (int)$j['errors'] === (int)$j['runs'])) {
                        // Three or more errors and at least 1 check in 20, or every check failed.
                        $verdict = 'erroring';
                    } elseif ((int)$j['runs'] >= 3 && (int)$j['avg_ms'] > $budget) {
                        $verdict = 'slow';
                    }
                    if ($verdict === null) {
                        continue;
                    }
                    $hit = $watcherHealthHit([
                        'rule_id' => $id,
                        'verdict' => $verdict,
                        'runs' => (int)($j['runs'] ?? 0),
                        'errors' => (int)($j['errors'] ?? 0),
                        'avg_ms' => (int)($j['avg_ms'] ?? 0),
                        'budget_ms' => $budget,
                    ], $ctx);
                    if ($hit !== null) {
                        $hits[] = $hit;
                    }
                }
                return $hits;
            },
            'hit' => $watcherHealthHit,
        ],
    ];
}
