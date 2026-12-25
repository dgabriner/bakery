<?php
/**
 * Per-person screen use: ui_page_views and ui_events (schema 139).
 *
 * includes/login_audit.js sends one "ui_batch" post to login_audit_api.php when
 * a page is hidden or left, and while it is used, about every 30 seconds with
 * queued taps. Each post carries the page view's running totals (upserted by
 * login_audit_id + view_id) and the taps queued since the last post.
 *
 * Everything from the browser is untrusted. Keys must match short slug
 * patterns, numbers are clamped, and paths become page keys. Typed text, field
 * values and button text never arrive: a button label comes as a 32-bit hash.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/request_log.php';

/** Days of ui_page_views and ui_events to keep. */
function bakery_ui_log_retention_days(): int
{
    return defined('BAKERY_UI_LOG_DAYS') ? max(14, (int)BAKERY_UI_LOG_DAYS) : 180;
}

/** @return list<string> */
function bakery_ui_log_event_kinds(): array
{
    return ['tap', 'rage', 'dead', 'slow', 'form_start', 'submit', 'invalid', 'change', 'offline', 'error', 'zoom'];
}

/** @return list<string> */
function bakery_ui_log_nav_types(): array
{
    return ['navigate', 'reload', 'back_forward', 'prerender', 'restore'];
}

/** @return list<string> */
function bakery_ui_log_exit_kinds(): array
{
    return ['link', 'form', 'hidden', 'leave', 'reload'];
}

function bakery_ui_log_missing_flag(): string
{
    return dirname(__DIR__) . '/tmp/ui_activity_log_missing.flag';
}

function bakery_ui_log_known_missing(): bool
{
    $flag = bakery_ui_log_missing_flag();
    return is_file($flag) && (int)@filemtime($flag) > time() - 600;
}

function bakery_ui_log_ready(PDO $db): bool
{
    if (!function_exists('table_exists')) {
        return false;
    }
    return table_exists($db, 'ui_page_views') && table_exists($db, 'ui_events');
}

/** Create the tables at runtime where DDL is allowed (local, Staging). */
function bakery_ui_log_ensure(PDO $db): bool
{
    static $done = null;
    if ($done !== null) {
        return $done;
    }
    if (bakery_ui_log_ready($db)) {
        return $done = true;
    }
    if (bakery_ui_log_known_missing()
        || (function_exists('bakery_runtime_schema_ddl_allowed') && !bakery_runtime_schema_ddl_allowed())) {
        return $done = false;
    }
    $path = dirname(__DIR__) . '/database/schema/139_ui_activity_log.sql';
    $sql = is_readable($path) ? file_get_contents($path) : false;
    if ($sql === false || trim($sql) === '') {
        return $done = false;
    }
    try {
        foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [] as $statement) {
            $statement = trim((string)preg_replace('/^\s*--.*$/m', '', $statement));
            if ($statement !== '') {
                $db->exec($statement);
            }
        }
        if (function_exists('bakery_forget_table_exists')) {
            bakery_forget_table_exists('ui_page_views');
            bakery_forget_table_exists('ui_events');
        }
        return $done = bakery_ui_log_ready($db);
    } catch (Throwable $e) {
        error_log('UI activity log schema error: ' . $e->getMessage());
        @touch(bakery_ui_log_missing_flag());
        return $done = false;
    }
}

/**
 * The label the person saw, reduced to letters and single spaces: lower case,
 * digits and symbols removed, ":placeholder" tokens removed. The browser does
 * the same before hashing, so "Delivery Manager (3 suggestions)" on screen and
 * "Delivery Manager (:count suggestions)" in lang/en.php meet in the middle.
 */
function bakery_ui_log_label_normalize(string $text): string
{
    $text = (string)preg_replace('/:[a-z_]+/i', ' ', $text);
    $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    $text = (string)preg_replace('/[^a-z\x{00e0}-\x{00ff} ]+/u', ' ', $text);
    $text = trim((string)preg_replace('/ +/', ' ', $text));
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, 60, 'UTF-8');
    }
    return substr($text, 0, 60);
}

/** 32-bit FNV-1a over the UTF-8 bytes of a normalized label; null when empty. */
function bakery_ui_log_label_hash(string $normalized): ?int
{
    if ($normalized === '') {
        return null;
    }
    $hash = 0x811c9dc5;
    $len = strlen($normalized);
    for ($i = 0; $i < $len; $i++) {
        $hash ^= ord($normalized[$i]);
        $hash = ($hash * 0x01000193) & 0xFFFFFFFF;
    }
    return $hash;
}

/**
 * A control or region key written by developers: "act:save_stop",
 * "#stop-done", "btn.next-stop", "name:qty", "form:complete_delivery".
 */
function bakery_ui_log_clean_target($value, int $max = 80): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $value = strtolower(trim((string)$value));
    if ($value === '' || strlen($value) > $max) {
        return '';
    }
    if (!preg_match('/^[a-z0-9_.#:=\/-]+$/', $value)) {
        return '';
    }
    // A long run of digits or hex is an id or token, not a control name.
    if (preg_match('/[0-9a-f]{16,}|[0-9]{5,}/', $value)) {
        return '';
    }
    return $value;
}

/** A same-site path to a page key, or null. Full URLs to other sites are dropped. */
function bakery_ui_log_page_key($path): ?string
{
    if (!is_scalar($path)) {
        return null;
    }
    $path = trim((string)$path);
    if ($path === '' || strlen($path) > 600) {
        return null;
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) || strpos($path, '//') === 0) {
        return null;
    }
    if ($path[0] !== '/') {
        $path = bakery_request_log_base_path() . $path;
    }
    $key = bakery_request_log_page_from_path($path);
    return ($key === '' || $key === 'unknown') ? null : $key;
}

function bakery_ui_log_int($value, int $min, int $max): ?int
{
    if ($value === null || $value === '' || !is_scalar($value) || !is_numeric($value)) {
        return null;
    }
    $n = (int)round((float)$value);
    return max($min, min($max, $n));
}

/**
 * @param mixed $raw JSON string or array from the browser
 * @return array<string,mixed>
 */
function bakery_ui_log_sanitize_summary($raw): array
{
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw)) {
        return [];
    }
    $nav = strtolower(trim((string)($raw['nav'] ?? '')));
    $exit = strtolower(trim((string)($raw['exit'] ?? '')));
    $orientation = strtolower(substr(trim((string)($raw['ori'] ?? '')), 0, 1));
    $zoom = bakery_ui_log_int($raw['zoom'] ?? null, 0, 1000);
    $overflow = bakery_ui_log_int($raw['ovf'] ?? null, 0, 5000);
    $worst = bakery_ui_log_int($raw['worst'] ?? null, 0, 60000);
    return [
        'nav_type' => in_array($nav, bakery_ui_log_nav_types(), true) ? $nav : null,
        'from_page' => bakery_ui_log_page_key($raw['from'] ?? null),
        'exit_kind' => in_array($exit, bakery_ui_log_exit_kinds(), true) ? $exit : null,
        'exit_to' => bakery_ui_log_page_key($raw['exit_to'] ?? null),
        'visible_ms' => bakery_ui_log_int($raw['vis'] ?? 0, 0, 86400000) ?? 0,
        'active_ms' => bakery_ui_log_int($raw['act'] ?? 0, 0, 86400000) ?? 0,
        'hidden_count' => bakery_ui_log_int($raw['hid'] ?? 0, 0, 65535) ?? 0,
        'max_scroll_pct' => bakery_ui_log_int($raw['scr'] ?? 0, 0, 100) ?? 0,
        'taps' => bakery_ui_log_int($raw['taps'] ?? 0, 0, 65535) ?? 0,
        'rage_taps' => bakery_ui_log_int($raw['rage'] ?? 0, 0, 65535) ?? 0,
        'dead_taps' => bakery_ui_log_int($raw['dead'] ?? 0, 0, 65535) ?? 0,
        'slow_taps' => bakery_ui_log_int($raw['slow'] ?? 0, 0, 65535) ?? 0,
        'worst_tap_ms' => $worst !== null && $worst > 0 ? $worst : null,
        'form_starts' => bakery_ui_log_int($raw['fs'] ?? 0, 0, 65535) ?? 0,
        'form_submits' => bakery_ui_log_int($raw['fsub'] ?? 0, 0, 65535) ?? 0,
        'invalid_fields' => bakery_ui_log_int($raw['inv'] ?? 0, 0, 65535) ?? 0,
        'js_errors' => bakery_ui_log_int($raw['err'] ?? 0, 0, 65535) ?? 0,
        'offline_ms' => bakery_ui_log_int($raw['off'] ?? 0, 0, 86400000) ?? 0,
        'zoom_pct' => $zoom !== null && $zoom > 100 ? $zoom : null,
        'overflow_px' => $overflow !== null && $overflow > 0 ? $overflow : null,
        'viewport_w' => bakery_ui_log_int($raw['vw'] ?? null, 1, 65535),
        'viewport_h' => bakery_ui_log_int($raw['vh'] ?? null, 1, 65535),
        'orientation' => in_array($orientation, ['p', 'l'], true) ? $orientation : null,
        'dark' => !empty($raw['dark']) ? 1 : 0,
        'standalone' => !empty($raw['sa']) ? 1 : 0,
        'age_s' => (int)floor((bakery_ui_log_int($raw['age'] ?? 0, 0, 86400000) ?? 0) / 1000),
    ];
}

/**
 * @param mixed $raw JSON string or list from the browser
 * @return list<array<string,mixed>>
 */
function bakery_ui_log_sanitize_events($raw, int $max = 60): array
{
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $item) {
        if (count($out) >= $max) {
            break;
        }
        if (!is_array($item)) {
            continue;
        }
        $kind = strtolower(trim((string)($item['k'] ?? '')));
        if (!in_array($kind, bakery_ui_log_event_kinds(), true)) {
            continue;
        }
        $hash = $item['h'] ?? null;
        $hash = (is_numeric($hash) && (float)$hash >= 1 && (float)$hash <= 4294967295) ? (int)$hash : null;
        $region = bakery_ui_log_clean_target($item['r'] ?? '', 40);
        $toPage = bakery_ui_log_page_key($item['to'] ?? null);
        $external = strtolower(trim((string)(is_scalar($item['xt'] ?? null) ? $item['xt'] : '')));
        if ($toPage === null && in_array($external, ['tel', 'sms', 'mailto', 'maps', 'web'], true)) {
            // A phone call, text, map app or another site: kept as its kind only.
            $toPage = 'ext:' . $external;
        }
        $out[] = [
            'kind' => $kind,
            'target' => bakery_ui_log_clean_target($item['t'] ?? ''),
            'region' => $region !== '' ? $region : null,
            'label_hash' => $hash,
            'to_page' => $toPage,
            'value_ms' => bakery_ui_log_int($item['v'] ?? null, 0, 600000),
            'at_ms' => bakery_ui_log_int($item['at'] ?? 0, 0, 86400000) ?? 0,
            'x_pct' => bakery_ui_log_int($item['x'] ?? null, 0, 100),
            'y_pct' => bakery_ui_log_int($item['y'] ?? null, 0, 100),
            'ago_s' => (int)floor((bakery_ui_log_int($item['ago'] ?? 0, 0, 3600000) ?? 0) / 1000),
        ];
    }
    return $out;
}

/**
 * Per session and minute: at most 40 posts and 600 events, so a stuck page
 * or a script cannot flood the table.
 *
 * @param array<string,mixed> $session
 */
function bakery_ui_log_rate_ok(array &$session, int $events): bool
{
    $window = (int)floor(time() / 60);
    $bucket = $session['ui_log_rl'] ?? null;
    if (!is_array($bucket) || (int)($bucket['w'] ?? -1) !== $window) {
        $bucket = ['w' => $window, 'posts' => 0, 'events' => 0];
    }
    if ((int)$bucket['posts'] >= 40 || (int)$bucket['events'] + $events > 600) {
        $session['ui_log_rl'] = $bucket;
        return false;
    }
    $bucket['posts'] = (int)$bucket['posts'] + 1;
    $bucket['events'] = (int)$bucket['events'] + $events;
    $session['ui_log_rl'] = $bucket;
    return true;
}

/**
 * Write one ui_batch post.
 *
 * @param array<string,mixed> $session the signed-in session (user id, role)
 * @param array<string,mixed> $payload POST fields: vid, page_path, rl, vk, sum, ev
 * @return array{ok:bool,view:bool,events:int,reason:string}
 */
function bakery_ui_log_record_batch(PDO $db, int $auditId, array &$session, array $payload): array
{
    $result = ['ok' => false, 'view' => false, 'events' => 0, 'reason' => ''];
    if ($auditId <= 0) {
        $result['reason'] = 'no_session';
        return $result;
    }
    $viewId = strtolower(trim((string)($payload['vid'] ?? '')));
    if (!preg_match('/^[0-9a-f]{12}$/', $viewId)) {
        $result['reason'] = 'bad_view';
        return $result;
    }
    $page = bakery_ui_log_page_key($payload['page_path'] ?? null);
    if ($page === null) {
        $result['reason'] = 'bad_page';
        return $result;
    }
    $summary = bakery_ui_log_sanitize_summary($payload['sum'] ?? null);
    $events = bakery_ui_log_sanitize_events($payload['ev'] ?? null);
    if (!bakery_ui_log_rate_ok($session, count($events))) {
        $result['reason'] = 'rate';
        return $result;
    }
    if (!bakery_ui_log_ensure($db)) {
        $result['reason'] = 'no_table';
        return $result;
    }
    $userId = (int)($session['user_id'] ?? 0);
    $role = (string)($session['user_role_slug'] ?? '');
    if ($role === '' && !empty($session['portal_customer_id'])) {
        $role = 'customer';
    }
    $role = substr((string)preg_replace('/[^a-z_]/', '', strtolower($role)), 0, 24);
    $token = strtolower(trim((string)($payload['rl'] ?? '')));
    $token = preg_match('/^[0-9a-f]{12}$/', $token) ? $token : null;
    $viewKey = bakery_request_log_clean_key($payload['vk'] ?? null);

    try {
        if ($summary) {
            $db->prepare(
                'INSERT INTO ui_page_views
                 (view_id, login_audit_id, user_id, role, page, view_key, req_token, opened_at, updated_at,
                  nav_type, from_page, exit_kind, exit_to, visible_ms, active_ms, hidden_count, max_scroll_pct,
                  taps, rage_taps, dead_taps, slow_taps, worst_tap_ms, form_starts, form_submits, invalid_fields,
                  js_errors, offline_ms, zoom_pct, overflow_px, viewport_w, viewport_h, orientation, dark, standalone)
                 VALUES (?, ?, ?, ?, ?, ?, ?, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? SECOND), CURRENT_TIMESTAMP,
                  ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                  updated_at = CURRENT_TIMESTAMP,
                  exit_kind = COALESCE(VALUES(exit_kind), exit_kind),
                  exit_to = IF(VALUES(exit_kind) IS NULL, exit_to, VALUES(exit_to)),
                  visible_ms = GREATEST(visible_ms, VALUES(visible_ms)),
                  active_ms = GREATEST(active_ms, VALUES(active_ms)),
                  hidden_count = GREATEST(hidden_count, VALUES(hidden_count)),
                  max_scroll_pct = GREATEST(max_scroll_pct, VALUES(max_scroll_pct)),
                  taps = GREATEST(taps, VALUES(taps)),
                  rage_taps = GREATEST(rage_taps, VALUES(rage_taps)),
                  dead_taps = GREATEST(dead_taps, VALUES(dead_taps)),
                  slow_taps = GREATEST(slow_taps, VALUES(slow_taps)),
                  worst_tap_ms = NULLIF(GREATEST(COALESCE(worst_tap_ms, 0), COALESCE(VALUES(worst_tap_ms), 0)), 0),
                  form_starts = GREATEST(form_starts, VALUES(form_starts)),
                  form_submits = GREATEST(form_submits, VALUES(form_submits)),
                  invalid_fields = GREATEST(invalid_fields, VALUES(invalid_fields)),
                  js_errors = GREATEST(js_errors, VALUES(js_errors)),
                  offline_ms = GREATEST(offline_ms, VALUES(offline_ms)),
                  zoom_pct = NULLIF(GREATEST(COALESCE(zoom_pct, 0), COALESCE(VALUES(zoom_pct), 0)), 0),
                  overflow_px = NULLIF(GREATEST(COALESCE(overflow_px, 0), COALESCE(VALUES(overflow_px), 0)), 0),
                  viewport_w = COALESCE(VALUES(viewport_w), viewport_w),
                  viewport_h = COALESCE(VALUES(viewport_h), viewport_h),
                  orientation = COALESCE(VALUES(orientation), orientation)'
            )->execute([
                $viewId, $auditId, $userId > 0 ? $userId : null, $role, $page, $viewKey, $token, $summary['age_s'],
                $summary['nav_type'], $summary['from_page'], $summary['exit_kind'], $summary['exit_to'],
                $summary['visible_ms'], $summary['active_ms'], $summary['hidden_count'], $summary['max_scroll_pct'],
                $summary['taps'], $summary['rage_taps'], $summary['dead_taps'], $summary['slow_taps'],
                $summary['worst_tap_ms'], $summary['form_starts'], $summary['form_submits'], $summary['invalid_fields'],
                $summary['js_errors'], $summary['offline_ms'], $summary['zoom_pct'], $summary['overflow_px'],
                $summary['viewport_w'], $summary['viewport_h'], $summary['orientation'], $summary['dark'],
                $summary['standalone'],
            ]);
            $result['view'] = true;
        }
        if ($events) {
            $rows = [];
            $values = [];
            foreach ($events as $event) {
                $rows[] = '(DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? SECOND), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push(
                    $values,
                    $event['ago_s'],
                    $auditId,
                    $viewId,
                    $userId > 0 ? $userId : null,
                    $page,
                    $event['kind'],
                    $event['target'],
                    $event['region'],
                    $event['label_hash'],
                    $event['to_page'],
                    $event['value_ms'],
                    $event['at_ms'],
                    $event['x_pct'],
                    $event['y_pct']
                );
            }
            $db->prepare(
                'INSERT INTO ui_events
                 (occurred_at, login_audit_id, view_id, user_id, page, kind, target, region, label_hash, to_page,
                  value_ms, at_ms, x_pct, y_pct)
                 VALUES ' . implode(', ', $rows)
            )->execute($values);
            $result['events'] = count($events);
        }
        if (mt_rand(1, 400) === 1) {
            bakery_ui_log_prune($db);
        }
        $result['ok'] = true;
    } catch (Throwable $e) {
        error_log('UI activity log write error: ' . $e->getMessage());
        $result['reason'] = 'write_failed';
    }
    return $result;
}

/** @return array{views:int,events:int} rows deleted */
function bakery_ui_log_prune(PDO $db, ?int $days = null, int $limit = 2000): array
{
    $days = max(1, $days ?? bakery_ui_log_retention_days());
    $limit = max(1, min(10000, $limit));
    $deleted = ['views' => 0, 'events' => 0];
    try {
        $stmt = $db->prepare('DELETE FROM ui_events WHERE occurred_at < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT ' . $limit);
        $stmt->execute([$days]);
        $deleted['events'] = $stmt->rowCount();
        $stmt = $db->prepare('DELETE FROM ui_page_views WHERE opened_at < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT ' . $limit);
        $stmt->execute([$days]);
        $deleted['views'] = $stmt->rowCount();
    } catch (Throwable $e) {
        // Tables not created yet.
    }
    return $deleted;
}
