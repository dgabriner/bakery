<?php
/**
 * Read-side summaries of request_log for scripts/usage_report.php.
 * SELECT only. Percentiles are worked out in PHP so the report runs on any
 * MySQL or MariaDB version.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/** @param list<int|float> $values */
function bakery_request_log_percentile(array $values, float $p): ?int
{
    $values = array_values(array_filter($values, static function ($v) {
        return $v !== null;
    }));
    if (!$values) {
        return null;
    }
    sort($values, SORT_NUMERIC);
    $index = (int)ceil(($p / 100) * count($values)) - 1;
    $index = max(0, min(count($values) - 1, $index));
    return (int)round((float)$values[$index]);
}

/**
 * @param array<string,int> $counts
 * @return array<string,int>
 */
function bakery_request_log_top(array $counts, int $limit = 12): array
{
    arsort($counts);
    return array_slice($counts, 0, $limit, true);
}

function bakery_request_log_viewport_bucket(?int $width): string
{
    if ($width === null) {
        return 'unknown';
    }
    if ($width < 360) {
        return '<360';
    }
    if ($width < 400) {
        return '360-399';
    }
    if ($width < 480) {
        return '400-479';
    }
    if ($width < 768) {
        return '480-767';
    }
    if ($width < 1024) {
        return '768-1023';
    }
    return '1024+';
}

/**
 * @return array<string,mixed>
 */
function bakery_request_log_summary(PDO $db, int $days = 30, bool $peopleOnly = true): array
{
    $days = max(1, min(400, $days));
    $stmt = $db->prepare(
        'SELECT page, view_key, kind, method, role, actor, status, server_ms, error, error_id, device, os, os_major,
                browser, browser_major, ect, save_data, client_load_ms, client_kb, client_net, client_mem_gb,
                client_viewport_w, user_id, occurred_at
         FROM request_log
         WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
         ORDER BY id'
    );
    $stmt->execute([$days]);
    $all = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $byActor = [];
    $byKind = [];
    foreach ($all as $row) {
        $byActor[$row['actor']] = ($byActor[$row['actor']] ?? 0) + 1;
        $byKind[$row['kind']] = ($byKind[$row['kind']] ?? 0) + 1;
    }
    $rows = $peopleOnly
        ? array_values(array_filter($all, static function ($r) {
            return in_array($r['actor'], ['human', 'customer'], true);
        }))
        : $all;

    $pages = [];
    $writes = [];
    $errors = [];
    $roles = [];
    $devices = ['device' => [], 'os' => [], 'browser' => [], 'net' => [], 'memory_gb' => [], 'viewport' => []];
    $saveData = 0;
    $pageLoads = 0;
    foreach ($rows as $row) {
        $page = (string)$row['page'];
        $label = $page . ($row['view_key'] !== null ? ':' . $row['view_key'] : '');
        $server = (int)$row['server_ms'];
        $load = $row['client_load_ms'] !== null ? (int)$row['client_load_ms'] : null;
        $role = $row['role'] !== '' ? (string)$row['role'] : 'signed_out';
        $isError = $row['error'] !== null || (int)$row['status'] >= 500;

        if (!isset($roles[$role])) {
            $roles[$role] = ['requests' => 0, 'page_loads' => 0, 'users' => [], 'pages' => [], 'load_ms' => []];
        }
        $roles[$role]['requests']++;
        if ($row['user_id'] !== null) {
            $roles[$role]['users'][(int)$row['user_id']] = true;
        }

        if ($row['kind'] === 'page') {
            $pageLoads++;
            $roles[$role]['page_loads']++;
            $roles[$role]['pages'][$page] = true;
            if ($load !== null) {
                $roles[$role]['load_ms'][] = $load;
            }
            if (!isset($pages[$page])) {
                $pages[$page] = ['views' => 0, 'users' => [], 'roles' => [], 'server_ms' => [], 'load_ms' => [], 'kb' => [], 'errors' => 0, 'views_by_key' => []];
            }
            $p = &$pages[$page];
            $p['views']++;
            if ($row['user_id'] !== null) {
                $p['users'][(int)$row['user_id']] = true;
            }
            $p['roles'][$role] = ($p['roles'][$role] ?? 0) + 1;
            $p['server_ms'][] = $server;
            if ($load !== null) {
                $p['load_ms'][] = $load;
            }
            if ($row['client_kb'] !== null) {
                $p['kb'][] = (int)$row['client_kb'];
            }
            if ($isError) {
                $p['errors']++;
            }
            if ($row['view_key'] !== null) {
                $p['views_by_key'][$row['view_key']] = ($p['views_by_key'][$row['view_key']] ?? 0) + 1;
            }
            unset($p);

            $devices['device'][$row['device']] = ($devices['device'][$row['device']] ?? 0) + 1;
            $osLabel = $row['os'] . ($row['os_major'] !== null ? ' ' . $row['os_major'] : '');
            $devices['os'][$osLabel] = ($devices['os'][$osLabel] ?? 0) + 1;
            $browserLabel = $row['browser'] . ($row['browser_major'] !== null ? ' ' . $row['browser_major'] : '');
            $devices['browser'][$browserLabel] = ($devices['browser'][$browserLabel] ?? 0) + 1;
            $net = $row['client_net'] ?? $row['ect'] ?? 'unknown';
            $devices['net'][$net] = ($devices['net'][$net] ?? 0) + 1;
            $memory = $row['client_mem_gb'] !== null ? rtrim(rtrim((string)$row['client_mem_gb'], '0'), '.') : 'unknown';
            $devices['memory_gb'][$memory] = ($devices['memory_gb'][$memory] ?? 0) + 1;
            $bucket = bakery_request_log_viewport_bucket($row['client_viewport_w'] !== null ? (int)$row['client_viewport_w'] : null);
            $devices['viewport'][$bucket] = ($devices['viewport'][$bucket] ?? 0) + 1;
            if ((int)$row['save_data'] === 1) {
                $saveData++;
            }
        } elseif ($row['method'] === 'POST') {
            if (!isset($writes[$label])) {
                $writes[$label] = ['count' => 0, 'server_ms' => [], 'errors' => 0];
            }
            $writes[$label]['count']++;
            $writes[$label]['server_ms'][] = $server;
            if ($isError) {
                $writes[$label]['errors']++;
            }
        }

        if ($isError) {
            if (!isset($errors[$label])) {
                $errors[$label] = ['count' => 0, 'last_error_id' => null, 'last_at' => null, 'statuses' => []];
            }
            $errors[$label]['count']++;
            $errors[$label]['statuses'][(string)$row['status']] = true;
            $errors[$label]['last_at'] = (string)$row['occurred_at'];
            if ($row['error_id'] !== null) {
                $errors[$label]['last_error_id'] = (string)$row['error_id'];
            }
        }
    }

    $pageOut = [];
    foreach ($pages as $page => $p) {
        $pageOut[$page] = [
            'views' => $p['views'],
            'users' => count($p['users']),
            'roles' => bakery_request_log_top($p['roles'], 4),
            'server_p50' => bakery_request_log_percentile($p['server_ms'], 50),
            'server_p90' => bakery_request_log_percentile($p['server_ms'], 90),
            'load_p50' => bakery_request_log_percentile($p['load_ms'], 50),
            'load_p90' => bakery_request_log_percentile($p['load_ms'], 90),
            'kb_p50' => bakery_request_log_percentile($p['kb'], 50),
            'timed' => count($p['load_ms']),
            'errors' => $p['errors'],
            'top_views' => bakery_request_log_top($p['views_by_key'], 5),
        ];
    }
    uasort($pageOut, static function ($a, $b) {
        return $b['views'] <=> $a['views'];
    });

    $writeOut = [];
    foreach ($writes as $label => $w) {
        $writeOut[$label] = [
            'count' => $w['count'],
            'server_p50' => bakery_request_log_percentile($w['server_ms'], 50),
            'server_p90' => bakery_request_log_percentile($w['server_ms'], 90),
            'errors' => $w['errors'],
        ];
    }
    uasort($writeOut, static function ($a, $b) {
        return $b['count'] <=> $a['count'];
    });

    $slow = [];
    foreach ($pageOut as $page => $p) {
        if ($p['views'] >= 5) {
            $slow[$page] = ['n' => $p['views'], 'server_p90' => $p['server_p90'], 'load_p90' => $p['load_p90']];
        }
    }
    foreach ($writeOut as $label => $w) {
        if ($w['count'] >= 5) {
            $slow[$label] = ['n' => $w['count'], 'server_p90' => $w['server_p90'], 'load_p90' => null];
        }
    }
    uasort($slow, static function ($a, $b) {
        return max((int)$b['server_p90'], (int)$b['load_p90']) <=> max((int)$a['server_p90'], (int)$a['load_p90']);
    });

    uasort($errors, static function ($a, $b) {
        return $b['count'] <=> $a['count'];
    });
    foreach ($errors as &$e) {
        $e['statuses'] = array_keys($e['statuses']);
    }
    unset($e);

    $roleOut = [];
    foreach ($roles as $role => $r) {
        $roleOut[$role] = [
            'requests' => $r['requests'],
            'page_loads' => $r['page_loads'],
            'users' => count($r['users']),
            'pages' => count($r['pages']),
            'load_p50' => bakery_request_log_percentile($r['load_ms'], 50),
            'load_p90' => bakery_request_log_percentile($r['load_ms'], 90),
        ];
    }
    uasort($roleOut, static function ($a, $b) {
        return $b['requests'] <=> $a['requests'];
    });

    foreach ($devices as $key => $counts) {
        $devices[$key] = bakery_request_log_top($counts, 12);
    }

    return [
        'days' => $days,
        'people_only' => $peopleOnly,
        'total_requests' => count($all),
        'by_actor' => bakery_request_log_top($byActor, 10),
        'by_kind' => bakery_request_log_top($byKind, 10),
        'page_loads' => $pageLoads,
        'save_data_share' => $pageLoads > 0 ? round($saveData / $pageLoads, 3) : null,
        'roles' => $roleOut,
        'pages' => array_slice($pageOut, 0, 30, true),
        'writes' => array_slice($writeOut, 0, 30, true),
        'slow' => array_slice($slow, 0, 12, true),
        'errors' => array_slice($errors, 0, 20, true),
        'devices' => $devices,
    ];
}

/**
 * Plain-text rendering for the terminal.
 *
 * @param array<string,mixed> $s
 */
function bakery_request_log_summary_text(array $s): string
{
    $out = [];
    $out[] = sprintf('Sour Flour OS usage, last %d days (%s)', $s['days'], $s['people_only'] ? 'people only; bots and signed-out excluded below the totals' : 'all actors');
    $out[] = sprintf('Requests logged: %d   by actor: %s   by kind: %s', $s['total_requests'], bakery_request_log_pairs($s['by_actor']), bakery_request_log_pairs($s['by_kind']));
    $out[] = sprintf('Page loads: %d   Save-Data on: %s', $s['page_loads'], $s['save_data_share'] === null ? '-' : ($s['save_data_share'] * 100) . '%');
    $out[] = '';
    $out[] = 'By role                requests  loads  users  pages  load p50  load p90';
    foreach ($s['roles'] as $role => $r) {
        $out[] = sprintf('  %-20s %8d %6d %6d %6d %9s %9s', $role, $r['requests'], $r['page_loads'], $r['users'], $r['pages'], bakery_request_log_ms($r['load_p50']), bakery_request_log_ms($r['load_p90']));
    }
    $out[] = '';
    $out[] = 'Pages                         views users  srv p50  srv p90 load p50 load p90  KB p50 errors  top views';
    foreach ($s['pages'] as $page => $p) {
        $out[] = sprintf('  %-28s %5d %5d %8s %8s %8s %8s %7s %6d  %s', substr($page, 0, 28), $p['views'], $p['users'], bakery_request_log_ms($p['server_p50']), bakery_request_log_ms($p['server_p90']), bakery_request_log_ms($p['load_p50']), bakery_request_log_ms($p['load_p90']), $p['kb_p50'] === null ? '-' : (string)$p['kb_p50'], $p['errors'], bakery_request_log_pairs($p['top_views']));
    }
    $out[] = '';
    $out[] = 'Saves and API writes (page:action)        count  srv p50  srv p90 errors';
    foreach ($s['writes'] as $label => $w) {
        $out[] = sprintf('  %-40s %5d %8s %8s %6d', substr($label, 0, 40), $w['count'], bakery_request_log_ms($w['server_p50']), bakery_request_log_ms($w['server_p90']), $w['errors']);
    }
    $out[] = '';
    $out[] = 'Slowest (p90, at least 5 requests)            n  srv p90 load p90';
    foreach ($s['slow'] as $label => $w) {
        $out[] = sprintf('  %-40s %5d %8s %8s', substr($label, 0, 40), $w['n'], bakery_request_log_ms($w['server_p90']), bakery_request_log_ms($w['load_p90']));
    }
    $out[] = '';
    $out[] = 'Errors (page:action)                      count  status  last error_id   last at';
    if (!$s['errors']) {
        $out[] = '  none';
    }
    foreach ($s['errors'] as $label => $e) {
        $out[] = sprintf('  %-40s %5d  %-6s  %-14s  %s', substr($label, 0, 40), $e['count'], implode(',', $e['statuses']), $e['last_error_id'] ?? '-', $e['last_at'] ?? '-');
    }
    $out[] = '';
    foreach (['device' => 'Devices', 'os' => 'OS', 'browser' => 'Browsers', 'net' => 'Network', 'memory_gb' => 'Device memory (GB)', 'viewport' => 'Viewport width'] as $key => $title) {
        $out[] = sprintf('%-20s %s', $title . ':', bakery_request_log_pairs($s['devices'][$key]));
    }
    return implode("\n", $out) . "\n";
}

/** @param array<string,int> $pairs */
function bakery_request_log_pairs(array $pairs): string
{
    if (!$pairs) {
        return '-';
    }
    $parts = [];
    foreach ($pairs as $k => $v) {
        $parts[] = $k . ' ' . $v;
    }
    return implode(', ', $parts);
}

function bakery_request_log_ms(?int $ms): string
{
    if ($ms === null) {
        return '-';
    }
    return $ms >= 10000 ? round($ms / 1000) . 's' : ($ms >= 1000 ? number_format($ms / 1000, 1) . 's' : $ms . 'ms');
}
