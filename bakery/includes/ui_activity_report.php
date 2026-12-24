<?php
/**
 * Read-only reports over ui_page_views and ui_events (schema 139):
 * per person, per screen, per control, friction, phone fit and moves.
 *
 * Used by the "Screen use" view of login_history.php and by
 * scripts/usage_report.php --screens. SELECT queries only.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/ui_activity_log.php';

/**
 * @param array<string,mixed> $f from, until (Y-m-d or ''), user_id, role, page, people_only
 * @return array{0:string,1:list<mixed>}
 */
function bakery_ui_report_where(array $f, string $alias, string $timeColumn): array
{
    $where = ['1=1'];
    $params = [];
    $from = (string)($f['from'] ?? '');
    $until = (string)($f['until'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $where[] = "{$alias}.{$timeColumn} >= ?";
        $params[] = $from . ' 00:00:00';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
        $where[] = "{$alias}.{$timeColumn} < DATE_ADD(?, INTERVAL 1 DAY)";
        $params[] = $until . ' 00:00:00';
    }
    if ((int)($f['user_id'] ?? 0) > 0) {
        $where[] = "{$alias}.user_id = ?";
        $params[] = (int)$f['user_id'];
    }
    $page = (string)($f['page'] ?? '');
    if ($page !== '' && preg_match('/^[a-z0-9_\/.-]{1,80}$/', $page)) {
        $where[] = "{$alias}.page = ?";
        $params[] = $page;
    }
    $role = (string)($f['role'] ?? '');
    if ($role !== '' && preg_match('/^[a-z_]{1,24}$/', $role) && $alias === 'v') {
        $where[] = 'v.role = ?';
        $params[] = $role;
    }
    if (!empty($f['people_only'])) {
        // Bots and synthetic accounts are flagged on users.is_bot.
        $where[] = "({$alias}.user_id IS NULL OR NOT EXISTS (SELECT 1 FROM users ub WHERE ub.id = {$alias}.user_id AND ub.is_bot = 1))";
    }
    return [implode(' AND ', $where), $params];
}

/** @return list<array<string,mixed>> */
function bakery_ui_report_query(PDO $db, string $sql, array $params = []): array
{
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('UI activity report error: ' . $e->getMessage());
        return [];
    }
}

/** @param list<int> $values */
function bakery_ui_report_percentile(array $values, float $p): ?int
{
    if (!$values) {
        return null;
    }
    sort($values);
    $index = (int)floor(($p / 100) * (count($values) - 1));
    return (int)$values[max(0, min(count($values) - 1, $index))];
}

/**
 * hash => lang key, built from every value in lang/en.php and lang/es.php.
 *
 * @return array<int,string>
 */
function bakery_ui_report_label_map(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $map = [];
    foreach (['es', 'en'] as $locale) {
        if (function_exists('bakery_load_lang_catalog')) {
            $strings = bakery_load_lang_catalog($locale);
        } else {
            $path = dirname(__DIR__) . '/lang/' . $locale . '.php';
            $strings = is_readable($path) ? include $path : [];
        }
        if (!is_array($strings)) {
            continue;
        }
        foreach ($strings as $key => $text) {
            if (!is_string($text) || strlen($text) > 200) {
                continue;
            }
            $hash = bakery_ui_log_label_hash(bakery_ui_log_label_normalize($text));
            if ($hash !== null) {
                // English is read last, so an identical label maps to its English key.
                $map[$hash] = (string)$key;
            }
        }
    }
    return $map;
}

/** The control's UI text in the reader's language, or its developer key. */
function bakery_ui_report_control_label(array $row): string
{
    $hash = isset($row['label_hash']) && $row['label_hash'] !== null ? (int)$row['label_hash'] : 0;
    if ($hash > 0) {
        $map = bakery_ui_report_label_map();
        if (isset($map[$hash])) {
            $key = $map[$hash];
            $text = function_exists('bakery_t') ? (string)bakery_t($key) : $key;
            $text = trim((string)preg_replace('/\s+/', ' ', strip_tags($text)));
            $text = trim((string)preg_replace('/:[a-z_]+/i', '…', $text));
            if ($text !== '' && $text !== $key) {
                return function_exists('mb_substr') ? mb_substr($text, 0, 60, 'UTF-8') : substr($text, 0, 60);
            }
        }
    }
    $target = (string)($row['target'] ?? '');
    return $target !== '' ? $target : '?';
}

function bakery_ui_report_page_label(?string $page): string
{
    $page = (string)$page;
    if ($page === '') {
        return '—';
    }
    if (strpos($page, 'ext:') === 0) {
        return bakery_ui_report_t('ui_log.ext_' . substr($page, 4), substr($page, 4));
    }
    if (function_exists('bakery_login_history_page_label')) {
        $label = bakery_login_history_page_label($page . '.php');
        if ($label !== '' && $label !== bakery_ui_report_t('login_history.unknown_page', 'Unknown page')) {
            return $label;
        }
    }
    return $page;
}

function bakery_ui_report_t(string $key, string $fallback, array $params = []): string
{
    if (function_exists('bakery_t')) {
        $text = (string)bakery_t($key, $params);
        if ($text !== '' && $text !== $key) {
            return $text;
        }
    }
    foreach ($params as $name => $value) {
        $fallback = str_replace(':' . $name, (string)$value, $fallback);
    }
    return $fallback;
}

function bakery_ui_report_duration(int $ms): string
{
    $seconds = (int)round($ms / 1000);
    if (function_exists('bakery_login_history_duration')) {
        return bakery_login_history_duration($seconds);
    }
    if ($seconds < 60) {
        return $seconds . ' s';
    }
    $minutes = intdiv($seconds, 60);
    return $minutes < 60 ? $minutes . ' min' : intdiv($minutes, 60) . ' h ' . ($minutes % 60) . ' min';
}

/**
 * Everything the Screen use view and the CLI show, for one filter.
 *
 * @param array<string,mixed> $f
 * @return array<string,mixed>
 */
function bakery_ui_report(PDO $db, array $f, int $limit = 30): array
{
    $report = [
        'ready' => bakery_ui_log_ready($db),
        'filters' => $f,
        'totals' => [],
        'people' => [],
        'pages' => [],
        'controls' => [],
        'dead' => [],
        'rage' => [],
        'slow' => [],
        'forms' => [],
        'invalid' => [],
        'widths' => [],
        'fit' => [],
        'flows' => [],
        'exits' => [],
    ];
    if (!$report['ready']) {
        return $report;
    }
    [$vw, $vp] = bakery_ui_report_where($f, 'v', 'opened_at');
    [$ew, $ep] = bakery_ui_report_where($f, 'e', 'occurred_at');
    if ((string)($f['role'] ?? '') !== '' && preg_match('/^[a-z_]{1,24}$/', (string)$f['role'])) {
        $ew .= ' AND EXISTS (SELECT 1 FROM ui_page_views vr WHERE vr.login_audit_id = e.login_audit_id AND vr.view_id = e.view_id AND vr.role = ?)';
        $ep[] = (string)$f['role'];
    }

    $totals = bakery_ui_report_query($db,
        "SELECT COUNT(*) views, COUNT(DISTINCT v.user_id) people, COUNT(DISTINCT v.page) pages,
                COALESCE(SUM(v.visible_ms), 0) visible_ms, COALESCE(SUM(v.active_ms), 0) active_ms,
                COALESCE(SUM(v.taps), 0) taps, COALESCE(SUM(v.rage_taps), 0) rage, COALESCE(SUM(v.dead_taps), 0) dead,
                COALESCE(SUM(v.slow_taps), 0) slow, COALESCE(SUM(v.form_starts), 0) form_starts,
                COALESCE(SUM(v.form_submits), 0) form_submits, COALESCE(SUM(v.invalid_fields), 0) invalid,
                COALESCE(SUM(v.js_errors), 0) js_errors, COALESCE(SUM(v.overflow_px IS NOT NULL), 0) overflow_views,
                COALESCE(SUM(v.zoom_pct IS NOT NULL), 0) zoom_views, COALESCE(SUM(v.offline_ms), 0) offline_ms,
                COALESCE(SUM(v.hidden_count), 0) app_switches, MIN(v.opened_at) first_at, MAX(v.opened_at) last_at
         FROM ui_page_views v WHERE {$vw}", $vp);
    $report['totals'] = $totals[0] ?? [];

    $people = bakery_ui_report_query($db,
        "SELECT v.user_id, MAX(v.role) role, MAX(COALESCE(u.display_name, '')) name,
                COUNT(DISTINCT DATE(v.opened_at)) days, COUNT(*) views, COUNT(DISTINCT v.page) pages,
                SUM(v.visible_ms) visible_ms, SUM(v.active_ms) active_ms, SUM(v.taps) taps,
                SUM(v.rage_taps) rage, SUM(v.dead_taps) dead, SUM(v.slow_taps) slow,
                SUM(v.form_starts) form_starts, SUM(v.form_submits) form_submits, SUM(v.invalid_fields) invalid,
                SUM(v.zoom_pct IS NOT NULL) zoom_views, SUM(v.overflow_px IS NOT NULL) overflow_views,
                SUM(v.offline_ms) offline_ms, SUM(v.hidden_count) app_switches,
                SUM(v.nav_type = 'reload') reloads, SUM(v.nav_type = 'back_forward') backs,
                MAX(v.viewport_w) max_w, MIN(v.viewport_w) min_w, MAX(v.opened_at) last_at
         FROM ui_page_views v LEFT JOIN users u ON u.id = v.user_id
         WHERE {$vw}
         GROUP BY v.user_id
         ORDER BY SUM(v.active_ms) DESC, COUNT(*) DESC
         LIMIT " . max(1, min(200, $limit * 2)), $vp);
    $topPages = bakery_ui_report_query($db,
        "SELECT v.user_id, v.page, COUNT(*) views, SUM(v.visible_ms) visible_ms
         FROM ui_page_views v WHERE {$vw}
         GROUP BY v.user_id, v.page
         ORDER BY v.user_id, SUM(v.visible_ms) DESC", $vp);
    $byUser = [];
    foreach ($topPages as $row) {
        $uid = (int)($row['user_id'] ?? 0);
        if (!isset($byUser[$uid]) || count($byUser[$uid]) < 4) {
            $byUser[$uid][] = ['page' => (string)$row['page'], 'views' => (int)$row['views'], 'visible_ms' => (int)$row['visible_ms']];
        }
    }
    foreach ($people as &$person) {
        $person['top_pages'] = $byUser[(int)($person['user_id'] ?? 0)] ?? [];
    }
    unset($person);
    $report['people'] = $people;

    $pages = bakery_ui_report_query($db,
        "SELECT v.page, COUNT(*) views, COUNT(DISTINCT v.user_id) people,
                SUM(v.visible_ms) visible_ms, SUM(v.active_ms) active_ms, AVG(v.max_scroll_pct) avg_scroll,
                SUM(v.taps) taps, SUM(v.rage_taps) rage, SUM(v.dead_taps) dead, SUM(v.slow_taps) slow,
                MAX(v.worst_tap_ms) worst_tap_ms, SUM(v.form_starts) form_starts, SUM(v.form_submits) form_submits,
                SUM(v.invalid_fields) invalid, SUM(v.js_errors) js_errors,
                SUM(v.nav_type = 'reload') reloads, SUM(v.nav_type = 'back_forward') backs,
                SUM(v.overflow_px IS NOT NULL) overflow_views, MAX(v.overflow_px) max_overflow,
                SUM(v.zoom_pct IS NOT NULL) zoom_views, SUM(v.hidden_count) app_switches
         FROM ui_page_views v WHERE {$vw}
         GROUP BY v.page
         ORDER BY SUM(v.visible_ms) DESC
         LIMIT " . max(1, min(200, $limit * 2)), $vp);
    $times = bakery_ui_report_query($db,
        "SELECT v.page, v.visible_ms, v.active_ms FROM ui_page_views v WHERE {$vw} ORDER BY v.id DESC LIMIT 50000", $vp);
    $visibleByPage = [];
    $activeByPage = [];
    foreach ($times as $row) {
        $visibleByPage[(string)$row['page']][] = (int)$row['visible_ms'];
        $activeByPage[(string)$row['page']][] = (int)$row['active_ms'];
    }
    foreach ($pages as &$pageRow) {
        $key = (string)$pageRow['page'];
        $pageRow['p50_visible_ms'] = bakery_ui_report_percentile($visibleByPage[$key] ?? [], 50);
        $pageRow['p50_active_ms'] = bakery_ui_report_percentile($activeByPage[$key] ?? [], 50);
    }
    unset($pageRow);
    $report['pages'] = $pages;

    $report['controls'] = bakery_ui_report_query($db,
        "SELECT e.page, e.target, e.region, e.label_hash, MAX(e.to_page) to_page,
                SUM(e.kind = 'tap') taps, SUM(e.kind = 'change') changes, SUM(e.kind = 'dead') dead,
                SUM(e.kind = 'rage') rage, SUM(e.kind = 'slow') slow, COUNT(DISTINCT e.user_id) people
         FROM ui_events e
         WHERE {$ew} AND e.kind IN ('tap', 'change', 'dead', 'rage', 'slow')
         GROUP BY e.page, e.target, e.region, e.label_hash
         ORDER BY SUM(e.kind IN ('tap', 'change')) DESC
         LIMIT " . max(1, min(300, $limit * 2)), $ep);

    foreach (['dead', 'rage', 'slow'] as $kind) {
        $report[$kind] = bakery_ui_report_query($db,
            "SELECT e.page, e.target, e.region, e.label_hash, COUNT(*) n, COUNT(DISTINCT e.user_id) people,
                    ROUND(AVG(e.value_ms)) avg_ms, MAX(e.value_ms) max_ms, ROUND(AVG(e.x_pct)) x_pct, ROUND(AVG(e.y_pct)) y_pct
             FROM ui_events e
             WHERE {$ew} AND e.kind = ?
             GROUP BY e.page, e.target, e.region, e.label_hash
             ORDER BY COUNT(*) DESC
             LIMIT " . max(1, min(100, $limit)), array_merge($ep, [$kind]));
    }

    $report['forms'] = bakery_ui_report_query($db,
        "SELECT e.page, e.target, SUM(e.kind = 'form_start') starts, SUM(e.kind = 'submit') submits,
                COUNT(DISTINCT e.user_id) people
         FROM ui_events e
         WHERE {$ew} AND e.kind IN ('form_start', 'submit')
         GROUP BY e.page, e.target
         HAVING SUM(e.kind = 'form_start') > 0
         ORDER BY SUM(e.kind = 'form_start') - SUM(e.kind = 'submit') DESC, SUM(e.kind = 'form_start') DESC
         LIMIT " . max(1, min(100, $limit)), $ep);

    $report['invalid'] = bakery_ui_report_query($db,
        "SELECT e.page, e.target, COUNT(*) n, COUNT(DISTINCT e.user_id) people
         FROM ui_events e WHERE {$ew} AND e.kind = 'invalid'
         GROUP BY e.page, e.target ORDER BY COUNT(*) DESC LIMIT " . max(1, min(100, $limit)), $ep);

    $report['widths'] = bakery_ui_report_query($db,
        "SELECT v.viewport_w width, COUNT(*) views, COUNT(DISTINCT v.user_id) people,
                SUM(v.overflow_px IS NOT NULL) overflow_views, SUM(v.zoom_pct IS NOT NULL) zoom_views
         FROM ui_page_views v WHERE {$vw} AND v.viewport_w IS NOT NULL
         GROUP BY v.viewport_w ORDER BY COUNT(*) DESC LIMIT 15", $vp);

    $report['fit'] = bakery_ui_report_query($db,
        "SELECT v.page, v.viewport_w width, COUNT(*) views, MAX(v.overflow_px) max_overflow,
                SUM(v.overflow_px IS NOT NULL) overflow_views, SUM(v.zoom_pct IS NOT NULL) zoom_views, MAX(v.zoom_pct) max_zoom
         FROM ui_page_views v WHERE {$vw} AND (v.overflow_px IS NOT NULL OR v.zoom_pct IS NOT NULL)
         GROUP BY v.page, v.viewport_w ORDER BY COUNT(*) DESC LIMIT " . max(1, min(100, $limit)), $vp);

    $report['flows'] = bakery_ui_report_query($db,
        "SELECT v.from_page, v.page, COUNT(*) n, COUNT(DISTINCT v.user_id) people, SUM(v.nav_type = 'back_forward') backs
         FROM ui_page_views v WHERE {$vw} AND v.from_page IS NOT NULL AND v.from_page <> v.page
         GROUP BY v.from_page, v.page ORDER BY COUNT(*) DESC LIMIT " . max(1, min(100, $limit)), $vp);

    $report['exits'] = bakery_ui_report_query($db,
        "SELECT e.page, e.to_page, COUNT(*) n, COUNT(DISTINCT e.user_id) people
         FROM ui_events e WHERE {$ew} AND e.kind = 'tap' AND e.to_page LIKE 'ext:%'
         GROUP BY e.page, e.to_page ORDER BY COUNT(*) DESC LIMIT 20", $ep);

    return $report;
}

/** Plain-text report for the CLI. */
function bakery_ui_report_text(array $r): string
{
    if (empty($r['ready'])) {
        return "ui_page_views / ui_events do not exist in this database yet (schema 139 not applied).\n";
    }
    $out = [];
    $t = $r['totals'];
    $out[] = '== Screen use (schema 139)';
    $out[] = sprintf(
        '%d page views by %d people on %d screens, %s on screen, %s active; %d taps; friction: %d angry, %d dead, %d slow taps; forms %d started, %d sent, %d invalid fields; %d views with sideways scroll, %d with pinch zoom; %s offline; %d trips to another app.',
        (int)($t['views'] ?? 0), (int)($t['people'] ?? 0), (int)($t['pages'] ?? 0),
        bakery_ui_report_duration((int)($t['visible_ms'] ?? 0)), bakery_ui_report_duration((int)($t['active_ms'] ?? 0)),
        (int)($t['taps'] ?? 0), (int)($t['rage'] ?? 0), (int)($t['dead'] ?? 0), (int)($t['slow'] ?? 0),
        (int)($t['form_starts'] ?? 0), (int)($t['form_submits'] ?? 0), (int)($t['invalid'] ?? 0),
        (int)($t['overflow_views'] ?? 0), (int)($t['zoom_views'] ?? 0),
        bakery_ui_report_duration((int)($t['offline_ms'] ?? 0)), (int)($t['app_switches'] ?? 0)
    );
    $out[] = '';
    $out[] = '-- People (by active time)';
    foreach ($r['people'] as $p) {
        $top = array_map(static function ($tp) {
            return $tp['page'] . ' ' . bakery_ui_report_duration((int)$tp['visible_ms']);
        }, $p['top_pages'] ?? []);
        $out[] = sprintf(
            '  #%s %s [%s] %dd %d views %d screens | on %s, active %s | taps %d, angry %d, dead %d, slow %d | forms %d/%d | zoom %d, sideways %d | offline %s | back %d, reload %d | %s',
            (string)($p['user_id'] ?? '-'), (string)($p['name'] ?? ''), (string)($p['role'] ?? ''), (int)$p['days'], (int)$p['views'],
            (int)$p['pages'], bakery_ui_report_duration((int)$p['visible_ms']), bakery_ui_report_duration((int)$p['active_ms']),
            (int)$p['taps'], (int)$p['rage'], (int)$p['dead'], (int)$p['slow'], (int)$p['form_submits'], (int)$p['form_starts'],
            (int)$p['zoom_views'], (int)$p['overflow_views'], bakery_ui_report_duration((int)$p['offline_ms']),
            (int)$p['backs'], (int)$p['reloads'], implode(', ', $top)
        );
    }
    $out[] = '';
    $out[] = '-- Screens (by time on screen)';
    foreach ($r['pages'] as $p) {
        $views = max(1, (int)$p['views']);
        $out[] = sprintf(
            '  %-28s %5d views %3d people | median %s on, %s active | scroll %d%% | %.1f taps/view | friction /100 views: angry %.1f dead %.1f slow %.1f | forms %d/%d | reload %d back %d | sideways %d zoom %d',
            (string)$p['page'], (int)$p['views'], (int)$p['people'],
            bakery_ui_report_duration((int)($p['p50_visible_ms'] ?? 0)), bakery_ui_report_duration((int)($p['p50_active_ms'] ?? 0)),
            (int)round((float)$p['avg_scroll']), (int)$p['taps'] / $views,
            100 * (int)$p['rage'] / $views, 100 * (int)$p['dead'] / $views, 100 * (int)$p['slow'] / $views,
            (int)$p['form_submits'], (int)$p['form_starts'], (int)$p['reloads'], (int)$p['backs'],
            (int)$p['overflow_views'], (int)$p['zoom_views']
        );
    }
    $sections = [
        'controls' => '-- Most used controls',
        'dead' => '-- Dead taps (nothing happened)',
        'rage' => '-- Angry taps (3 fast taps in one spot)',
        'slow' => '-- Slow taps (300 ms+ before the screen answered)',
    ];
    foreach ($sections as $key => $title) {
        $out[] = '';
        $out[] = $title;
        foreach ($r[$key] as $c) {
            $n = $key === 'controls' ? ((int)$c['taps'] + (int)$c['changes']) : (int)$c['n'];
            $extra = $key === 'controls'
                ? sprintf(' dead %d angry %d slow %d%s', (int)$c['dead'], (int)$c['rage'], (int)$c['slow'], !empty($c['to_page']) ? ' -> ' . $c['to_page'] : '')
                : ($key === 'slow' ? sprintf(' avg %d ms max %d ms', (int)$c['avg_ms'], (int)$c['max_ms']) : sprintf(' at %d%%,%d%%', (int)$c['x_pct'], (int)$c['y_pct']));
            $out[] = sprintf('  %5d  %-22s %-34s %-28s %d people%s', $n, (string)$c['page'], bakery_ui_report_control_label($c), (string)($c['region'] ?? ''), (int)$c['people'], $extra);
        }
    }
    $out[] = '';
    $out[] = '-- Forms started vs sent';
    foreach ($r['forms'] as $f) {
        $out[] = sprintf('  %-22s %-34s started %d sent %d (%d people)', (string)$f['page'], (string)$f['target'], (int)$f['starts'], (int)$f['submits'], (int)$f['people']);
    }
    $out[] = '';
    $out[] = '-- Fields the browser refused';
    foreach ($r['invalid'] as $f) {
        $out[] = sprintf('  %-22s %-34s %d (%d people)', (string)$f['page'], (string)$f['target'], (int)$f['n'], (int)$f['people']);
    }
    $out[] = '';
    $out[] = '-- Phone widths';
    foreach ($r['widths'] as $w) {
        $out[] = sprintf('  %4d px  %5d views %3d people  sideways %d  zoom %d', (int)$w['width'], (int)$w['views'], (int)$w['people'], (int)$w['overflow_views'], (int)$w['zoom_views']);
    }
    $out[] = '';
    $out[] = '-- Screens that did not fit (sideways scroll or pinch zoom)';
    foreach ($r['fit'] as $w) {
        $out[] = sprintf('  %-22s %4d px  %d views  sideways %d (max %d px)  zoom %d (max %d%%)', (string)$w['page'], (int)$w['width'], (int)$w['views'], (int)$w['overflow_views'], (int)$w['max_overflow'], (int)$w['zoom_views'], (int)$w['max_zoom']);
    }
    $out[] = '';
    $out[] = '-- Moves between screens';
    foreach ($r['flows'] as $m) {
        $out[] = sprintf('  %-24s -> %-24s %d (%d people, %d by Back)', (string)$m['from_page'], (string)$m['page'], (int)$m['n'], (int)$m['people'], (int)$m['backs']);
    }
    $out[] = '';
    $out[] = '-- Calls, maps and other apps opened';
    foreach ($r['exits'] as $m) {
        $out[] = sprintf('  %-24s -> %-10s %d (%d people)', (string)$m['page'], (string)$m['to_page'], (int)$m['n'], (int)$m['people']);
    }
    return implode("\n", $out) . "\n";
}

/**
 * The Screen use panels for login_history.php.
 *
 * @param array<string,mixed> $r from bakery_ui_report()
 * @param callable(array<string,mixed>):string $url builds a Login History link with changed filters
 */
function bakery_ui_report_render(array $r, callable $url): void
{
    $h = static function ($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    };
    $t = static function (string $key, string $fallback, array $params = []): string {
        return bakery_ui_report_t($key, $fallback, $params);
    };
    if (empty($r['ready'])) {
        echo '<section class="login-history-panel"><h2>' . $h($t('ui_log.title', 'Screen use')) . '</h2><p class="login-history-panel__lead">'
            . $h($t('ui_log.not_ready', 'Screen use starts recording once schema 139 (ui_page_views, ui_events) is applied on this server.')) . '</p></section>';
        return;
    }
    $tot = $r['totals'];
    echo '<section class="login-history-panel" id="screen-use">';
    echo '<h2>' . $h($t('ui_log.title', 'Screen use')) . '</h2>';
    echo '<p class="login-history-panel__lead">' . $h($t('ui_log.lead', 'How each person uses each screen: time on screen, time actually tapping or scrolling, taps, forms, and the moments the screen fought back. No typed text, names or values are recorded.')) . '</p>';
    echo '<div class="login-history-summary ui-log-summary">';
    $stats = [
        [(int)($tot['views'] ?? 0), $t('ui_log.stat_views', 'Page views')],
        [(int)($tot['people'] ?? 0), $t('ui_log.stat_people', 'People')],
        [bakery_ui_report_duration((int)($tot['visible_ms'] ?? 0)), $t('ui_log.stat_on_screen', 'On screen')],
        [bakery_ui_report_duration((int)($tot['active_ms'] ?? 0)), $t('ui_log.stat_active', 'Actively used')],
        [(int)($tot['taps'] ?? 0), $t('ui_log.stat_taps', 'Taps')],
        [(int)($tot['rage'] ?? 0) + (int)($tot['dead'] ?? 0) + (int)($tot['slow'] ?? 0), $t('ui_log.stat_friction', 'Angry, dead or slow taps')],
        [(int)($tot['form_submits'] ?? 0) . ' / ' . (int)($tot['form_starts'] ?? 0), $t('ui_log.stat_forms', 'Forms sent / started')],
        [(int)($tot['overflow_views'] ?? 0) + (int)($tot['zoom_views'] ?? 0), $t('ui_log.stat_fit', 'Views that did not fit')],
    ];
    foreach ($stats as [$value, $label]) {
        echo '<div class="login-history-stat"><strong>' . $h($value) . '</strong><span>' . $h($label) . '</span></div>';
    }
    echo '</div></section>';

    // People
    echo '<section class="login-history-panel" id="screen-use-people"><h2>' . $h($t('ui_log.people_title', 'People')) . '</h2>';
    echo '<p class="login-history-panel__lead">' . $h($t('ui_log.people_lead', 'Tap a name to see only that person below.')) . '</p>';
    if ($r['people']) {
        echo '<div class="ui-log-table-wrap"><table class="ui-log-table"><thead><tr>'
            . '<th>' . $h($t('ui_log.col_person', 'Person')) . '</th><th>' . $h($t('ui_log.col_days', 'Days')) . '</th>'
            . '<th>' . $h($t('ui_log.col_views', 'Views')) . '</th><th>' . $h($t('ui_log.col_on_screen', 'On screen')) . '</th>'
            . '<th>' . $h($t('ui_log.col_active', 'Active')) . '</th><th>' . $h($t('ui_log.col_taps', 'Taps')) . '</th>'
            . '<th>' . $h($t('ui_log.col_friction', 'Angry / dead / slow')) . '</th><th>' . $h($t('ui_log.col_forms', 'Forms sent / started')) . '</th>'
            . '<th>' . $h($t('ui_log.col_top_screens', 'Top screens')) . '</th></tr></thead><tbody>';
        foreach ($r['people'] as $p) {
            $name = trim((string)($p['name'] ?? ''));
            if ($name === '') {
                $name = (int)($p['user_id'] ?? 0) > 0 ? '#' . (int)$p['user_id'] : $t('ui_log.customer_or_signed_out', 'Customer portal');
            }
            $top = array_map(static function ($tp) {
                return bakery_ui_report_page_label((string)$tp['page']) . ' ' . bakery_ui_report_duration((int)$tp['visible_ms']);
            }, $p['top_pages'] ?? []);
            $personLink = (int)($p['user_id'] ?? 0) > 0 ? $url(['user_id' => (int)$p['user_id'], 'subject' => 's-' . (int)$p['user_id']]) : '';
            echo '<tr><td>' . ($personLink !== '' ? '<a href="' . $h($personLink) . '#screen-use">' . $h($name) . '</a>' : $h($name))
                . '<small>' . $h((string)($p['role'] ?? '')) . '</small></td>'
                . '<td>' . (int)$p['days'] . '</td><td>' . (int)$p['views'] . '</td>'
                . '<td>' . $h(bakery_ui_report_duration((int)$p['visible_ms'])) . '</td>'
                . '<td>' . $h(bakery_ui_report_duration((int)$p['active_ms'])) . '</td>'
                . '<td>' . (int)$p['taps'] . '</td>'
                . '<td>' . (int)$p['rage'] . ' / ' . (int)$p['dead'] . ' / ' . (int)$p['slow'] . '</td>'
                . '<td>' . (int)$p['form_submits'] . ' / ' . (int)$p['form_starts'] . '</td>'
                . '<td>' . $h(implode(' · ', $top)) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    } else {
        echo '<div class="login-history-empty">' . $h($t('ui_log.empty', 'Nothing recorded for these filters yet.')) . '</div>';
    }
    echo '</section>';

    // Screens
    echo '<section class="login-history-panel" id="screen-use-pages"><h2>' . $h($t('ui_log.pages_title', 'Screens')) . '</h2>';
    echo '<p class="login-history-panel__lead">' . $h($t('ui_log.pages_lead', 'Median time per visit, how far people scroll, and friction per 100 visits. Tap a screen to see its controls.')) . '</p>';
    if ($r['pages']) {
        echo '<div class="ui-log-table-wrap"><table class="ui-log-table"><thead><tr>'
            . '<th>' . $h($t('ui_log.col_screen', 'Screen')) . '</th><th>' . $h($t('ui_log.col_views', 'Views')) . '</th>'
            . '<th>' . $h($t('ui_log.col_people', 'People')) . '</th><th>' . $h($t('ui_log.col_median', 'Median visit')) . '</th>'
            . '<th>' . $h($t('ui_log.col_scroll', 'Scroll')) . '</th><th>' . $h($t('ui_log.col_taps_per_view', 'Taps per visit')) . '</th>'
            . '<th>' . $h($t('ui_log.col_friction100', 'Friction per 100')) . '</th><th>' . $h($t('ui_log.col_forms', 'Forms sent / started')) . '</th>'
            . '<th>' . $h($t('ui_log.col_back_reload', 'Back / reload')) . '</th><th>' . $h($t('ui_log.col_fit', 'Did not fit')) . '</th></tr></thead><tbody>';
        foreach ($r['pages'] as $p) {
            $views = max(1, (int)$p['views']);
            $friction = (int)$p['rage'] + (int)$p['dead'] + (int)$p['slow'];
            echo '<tr><td><a href="' . $h($url(['module' => (string)$p['page']])) . '#screen-use-controls">' . $h(bakery_ui_report_page_label((string)$p['page'])) . '</a></td>'
                . '<td>' . (int)$p['views'] . '</td><td>' . (int)$p['people'] . '</td>'
                . '<td>' . $h(bakery_ui_report_duration((int)($p['p50_visible_ms'] ?? 0))) . '<small>' . $h($t('ui_log.active_short', 'active :time', ['time' => bakery_ui_report_duration((int)($p['p50_active_ms'] ?? 0))])) . '</small></td>'
                . '<td>' . (int)round((float)$p['avg_scroll']) . '%</td>'
                . '<td>' . $h(number_format((int)$p['taps'] / $views, 1)) . '</td>'
                . '<td>' . $h(number_format(100 * $friction / $views, 1)) . '</td>'
                . '<td>' . (int)$p['form_submits'] . ' / ' . (int)$p['form_starts'] . '</td>'
                . '<td>' . (int)$p['backs'] . ' / ' . (int)$p['reloads'] . '</td>'
                . '<td>' . ((int)$p['overflow_views'] + (int)$p['zoom_views']) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    } else {
        echo '<div class="login-history-empty">' . $h($t('ui_log.empty', 'Nothing recorded for these filters yet.')) . '</div>';
    }
    echo '</section>';

    $controlList = static function (array $rows, string $countKey, bool $withTo) use ($h, $t): void {
        if (!$rows) {
            echo '<div class="login-history-empty">' . $h($t('ui_log.none', 'None in this window.')) . '</div>';
            return;
        }
        echo '<div class="login-history-rank">';
        foreach ($rows as $c) {
            $n = $countKey === 'controls' ? ((int)$c['taps'] + (int)$c['changes']) : (int)$c['n'];
            $meta = [bakery_ui_report_page_label((string)$c['page'])];
            if (!empty($c['region'])) {
                $meta[] = (string)$c['region'];
            }
            $meta[] = $t('ui_log.people_count', ':n people', ['n' => (int)$c['people']]);
            if ($countKey === 'controls') {
                $bad = (int)$c['dead'] + (int)$c['rage'] + (int)$c['slow'];
                if ($bad > 0) {
                    $meta[] = $t('ui_log.friction_count', ':n angry, dead or slow', ['n' => $bad]);
                }
                if ($withTo && !empty($c['to_page'])) {
                    $meta[] = '→ ' . bakery_ui_report_page_label((string)$c['to_page']);
                }
            } elseif ($countKey === 'slow') {
                $meta[] = $t('ui_log.avg_ms', 'average :ms ms', ['ms' => (int)$c['avg_ms']]);
            }
            echo '<article><div><strong>' . $h(bakery_ui_report_control_label($c)) . '</strong><small>' . $h(implode(' · ', $meta)) . '</small></div><b>' . $n . '</b></article>';
        }
        echo '</div>';
    };

    echo '<section class="login-history-panel" id="screen-use-controls"><h2>' . $h($t('ui_log.controls_title', 'Most used controls')) . '</h2>';
    echo '<p class="login-history-panel__lead">' . $h($t('ui_log.controls_lead', 'Buttons, links and choices, by taps. Labels come from the app\'s own wording; a bare code means the label is data (for example a store name) or a control with no text.')) . '</p>';
    $controlList(array_slice($r['controls'], 0, 25), 'controls', true);
    echo '</section>';

    echo '<div class="login-history-grid">';
    foreach ([
        'dead' => [$t('ui_log.dead_title', 'Dead taps'), $t('ui_log.dead_lead', 'Taps that changed nothing within a second. Often a word or picture that looks tappable, or a button that is slow to react.')],
        'rage' => [$t('ui_log.rage_title', 'Angry taps'), $t('ui_log.rage_lead', 'Three or more fast taps in one spot.')],
        'slow' => [$t('ui_log.slow_title', 'Slow taps'), $t('ui_log.slow_lead', 'The screen took 300 ms or more to answer a tap. Older phones show up here first.')],
    ] as $kind => [$title, $lead]) {
        echo '<section class="login-history-panel"><h2>' . $h($title) . '</h2><p class="login-history-panel__lead">' . $h($lead) . '</p>';
        $controlList(array_slice($r[$kind], 0, 12), $kind, false);
        echo '</section>';
    }
    echo '<section class="login-history-panel"><h2>' . $h($t('ui_log.forms_title', 'Forms started but not sent')) . '</h2><p class="login-history-panel__lead">'
        . $h($t('ui_log.forms_lead', 'A person typed or picked something in a form. Sent counts every submit, including ones the page saved in place.')) . '</p>';
    if ($r['forms']) {
        echo '<div class="login-history-rank">';
        foreach (array_slice($r['forms'], 0, 12) as $f) {
            echo '<article><div><strong>' . $h((string)$f['target']) . '</strong><small>' . $h(bakery_ui_report_page_label((string)$f['page']))
                . ' · ' . $h($t('ui_log.people_count', ':n people', ['n' => (int)$f['people']])) . '</small></div><b>'
                . (int)$f['submits'] . ' / ' . (int)$f['starts'] . '</b></article>';
        }
        echo '</div>';
    } else {
        echo '<div class="login-history-empty">' . $h($t('ui_log.none', 'None in this window.')) . '</div>';
    }
    echo '</section></div>';

    echo '<div class="login-history-grid">';
    echo '<section class="login-history-panel"><h2>' . $h($t('ui_log.fit_title', 'Phone fit')) . '</h2><p class="login-history-panel__lead">'
        . $h($t('ui_log.fit_lead', 'Screen widths people use, and screens that scrolled sideways or were pinch-zoomed at that width.')) . '</p>';
    if ($r['widths'] || $r['fit']) {
        echo '<div class="login-history-rank">';
        foreach ($r['widths'] as $w) {
            echo '<article><div><strong>' . (int)$w['width'] . ' px</strong><small>' . $h($t('ui_log.people_count', ':n people', ['n' => (int)$w['people']]))
                . ' · ' . $h($t('ui_log.fit_counts', 'sideways :o · zoom :z', ['o' => (int)$w['overflow_views'], 'z' => (int)$w['zoom_views']])) . '</small></div><b>' . (int)$w['views'] . '</b></article>';
        }
        foreach (array_slice($r['fit'], 0, 10) as $w) {
            echo '<article class="is-warning"><div><strong>' . $h(bakery_ui_report_page_label((string)$w['page'])) . ' · ' . (int)$w['width'] . ' px</strong><small>'
                . $h($t('ui_log.fit_detail', 'sideways :o (up to :px px) · zoom :z (up to :zp%)', ['o' => (int)$w['overflow_views'], 'px' => (int)$w['max_overflow'], 'z' => (int)$w['zoom_views'], 'zp' => (int)$w['max_zoom']]))
                . '</small></div><b>' . (int)$w['views'] . '</b></article>';
        }
        echo '</div>';
    } else {
        echo '<div class="login-history-empty">' . $h($t('ui_log.none', 'None in this window.')) . '</div>';
    }
    echo '</section>';
    echo '<section class="login-history-panel"><h2>' . $h($t('ui_log.flows_title', 'Moves between screens')) . '</h2><p class="login-history-panel__lead">'
        . $h($t('ui_log.flows_lead', 'Where people came from when they opened a screen, and how often they got there with Back.')) . '</p>';
    if ($r['flows'] || $r['exits']) {
        echo '<ul class="login-history-flow">';
        foreach (array_slice($r['flows'], 0, 15) as $m) {
            echo '<li><span class="login-history-chip">' . $h(bakery_ui_report_page_label((string)$m['from_page'])) . '</span><span class="login-history-arrow">→</span>'
                . '<span class="login-history-chip">' . $h(bakery_ui_report_page_label((string)$m['page'])) . '</span><span class="login-history-chip is-count">' . (int)$m['n'] . '</span>'
                . ((int)$m['backs'] > 0 ? '<small>' . $h($t('ui_log.by_back', ':n by Back', ['n' => (int)$m['backs']])) . '</small>' : '') . '</li>';
        }
        foreach ($r['exits'] as $m) {
            echo '<li><span class="login-history-chip">' . $h(bakery_ui_report_page_label((string)$m['page'])) . '</span><span class="login-history-arrow">→</span>'
                . '<span class="login-history-chip is-flow">' . $h(bakery_ui_report_page_label((string)$m['to_page'])) . '</span><span class="login-history-chip is-count">' . (int)$m['n'] . '</span></li>';
        }
        echo '</ul>';
    } else {
        echo '<div class="login-history-empty">' . $h($t('ui_log.none', 'None in this window.')) . '</div>';
    }
    echo '</section></div>';
}
