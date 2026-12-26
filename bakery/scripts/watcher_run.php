<?php
/**
 * Bakery Watcher from the command line (claims #304, #306).
 *
 *   php scripts/watcher_run.php                  run the rules that are due (writes watcher_* tables)
 *   php scripts/watcher_run.php --all            run every unmuted rule now (writes)
 *   php scripts/watcher_run.php --rule=id[,id]   run these rules now (writes)
 *   php scripts/watcher_run.php --list           list rules with their scores and health
 *   php scripts/watcher_run.php --health         monitoring health: totals by state, then each
 *                                                routine that is not ok (state, age, error)
 *   php scripts/watcher_run.php --export[=30]    SANITIZED JSON for the weekly review: ids, counts,
 *                                                timings, numeric and date params, votes with reasons.
 *                                                No names, owner answers or explanation text.
 *   php scripts/watcher_run.php --export-private[=30]
 *                                                the FULL local copy, with names and the owner's own
 *                                                words. Local only: never paste, upload or commit it.
 *   php scripts/watcher_run.php --dry-run --all  print what each rule finds, write nothing
 *   php scripts/watcher_run.php --dry-run --rule=id [--sample=N]
 *
 * --json switches --list, --health, --dry-run and a pass to JSON. --dry-run
 * prints each rule's evidence class, window, protected flag and group, and
 * per hit its amount, pieces and act-by day when set. Text output shows the
 * rendered sentence of the first N hits (--sample, default 3, 0 = all); the
 * JSON lists every hit with ids and numbers only (no sentences, no names), so
 * it is as safe to hand to a reviewer as --export.
 *
 * It uses whatever database includes/config.php points at. On the laptop
 * that is the bakerysf_local mirror; DB_NAME in the process environment
 * overrides it. A pass writes only the watcher_* tables. --dry-run, --list,
 * --health, --export and --export-private run in a read-only transaction and
 * write nothing.
 */
define('ACCESS_ALLOWED', true);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
chdir($root);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/i18n.php';
require_once $root . '/includes/bakery_watcher.php';

$opts = ['all' => false, 'rules' => [], 'list' => false, 'health' => false, 'export' => null, 'private' => false,
    'dry' => false, 'json' => false, 'sample' => 3];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--all') {
        $opts['all'] = true;
    } elseif (strpos($arg, '--rule=') === 0) {
        $opts['rules'] = array_values(array_filter(array_map('trim', explode(',', substr($arg, 7)))));
    } elseif ($arg === '--list') {
        $opts['list'] = true;
    } elseif ($arg === '--health') {
        $opts['health'] = true;
    } elseif ($arg === '--export' || strpos($arg, '--export=') === 0) {
        if ($opts['private']) {
            fwrite(STDERR, "Use --export or --export-private, not both.\n");
            exit(2);
        }
        $opts['export'] = $arg === '--export' ? 30 : (int)substr($arg, 9);
    } elseif ($arg === '--export-private' || strpos($arg, '--export-private=') === 0) {
        if ($opts['export'] !== null && !$opts['private']) {
            fwrite(STDERR, "Use --export or --export-private, not both.\n");
            exit(2);
        }
        $opts['export'] = $arg === '--export-private' ? 30 : (int)substr($arg, 17);
        $opts['private'] = true;
    } elseif ($arg === '--dry-run') {
        $opts['dry'] = true;
    } elseif ($arg === '--json') {
        $opts['json'] = true;
    } elseif (strpos($arg, '--sample=') === 0) {
        $opts['sample'] = max(0, (int)substr($arg, 9));
    } else {
        fwrite(STDERR, "Unknown option: $arg\n");
        exit(2);
    }
}
if ($opts['export'] !== null && $opts['export'] < 1) {
    fwrite(STDERR, "The export window must be at least 1 day.\n");
    exit(2);
}

/** "3d 4h", "2h 05m", "45s"; "never" for no age. */
function watcher_cli_age($seconds): string
{
    if ($seconds === null || $seconds === '') {
        return 'never';
    }
    $s = max(0, (int)$seconds);
    if ($s >= 86400) {
        return sprintf('%dd %dh', intdiv($s, 86400), intdiv($s % 86400, 3600));
    }
    if ($s >= 3600) {
        return sprintf('%dh %02dm', intdiv($s, 3600), intdiv($s % 3600, 60));
    }
    if ($s >= 60) {
        return sprintf('%dm %02ds', intdiv($s, 60), $s % 60);
    }
    return $s . 's';
}

/**
 * Params a reviewer may see: numbers, *_day dates and number-like strings
 * (the same test the sanitized export uses). Names and free text are dropped.
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function watcher_cli_safe_params(array $params): array
{
    return array_filter($params, static function ($v, $k): bool {
        return is_int($v) || is_float($v) || (is_string($v) && (substr((string)$k, -4) === '_day'
            || preg_match('/^-?[\d,.$%]+$/', $v)));
    }, ARRAY_FILTER_USE_BOTH);
}

function watcher_cli_json($data): void
{
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}

$db = check_mysql_connection();
$rules = bakery_watcher_rules();
foreach ($opts['rules'] as $id) {
    if (!isset($rules[$id])) {
        fwrite(STDERR, "Unknown rule: $id\n");
        exit(2);
    }
}

$readOnly = $opts['dry'] || $opts['list'] || $opts['health'] || $opts['export'] !== null;
if ($readOnly) {
    // Nothing below writes; make the server refuse it if anything tries.
    $db->exec('SET SESSION TRANSACTION READ ONLY');
}

if ($opts['dry']) {
    bakery_watcher_pin_timezone($db);
    $ctx = bakery_watcher_context();
    $pick = $opts['rules'] !== [] ? array_intersect_key($rules, array_flip($opts['rules'])) : $rules;
    $out = [];
    $texts = [];
    foreach ($pick as $id => $rule) {
        $meta = [
            'kind' => $rule['kind'],
            'cadence' => $rule['cadence'],
            'severity' => $rule['severity'],
            'version' => $rule['version'],
            'limit' => $rule['limit'],
            'evidence' => $rule['evidence'],
            'window' => $rule['window'],
            'protected' => (bool)$rule['protected'],
            'group' => $rule['group'],
        ];
        $missing = array_values(array_filter($rule['requires'], static fn($t) => !table_exists($db, $t)));
        if ($missing !== []) {
            $out[$id] = $meta + ['skipped' => 'missing ' . implode(', ', $missing)];
            continue;
        }
        $t0 = microtime(true);
        try {
            $hits = bakery_watcher_run_rule($db, $rule, $ctx);
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $detail = [];
            $amount = 0.0;
            $pieces = 0;
            foreach ($hits as $i => $hit) {
                $row = ['subject' => $hit['subject'], 'severity' => $hit['severity'], 'score' => $hit['score'],
                    'evidence' => $hit['evidence']];
                foreach (['amount', 'pieces', 'act_by', 'entities'] as $f) {
                    if ($hit[$f] !== null && $hit[$f] !== '') {
                        $row[$f] = $hit[$f];
                    }
                }
                $amount += (float)($hit['amount'] ?? 0);
                $pieces += (int)($hit['pieces'] ?? 0);
                $row['params'] = watcher_cli_safe_params($hit['params']);
                $detail[] = $row;
                if (!$opts['json'] && ($opts['sample'] === 0 || $i < $opts['sample'])) {
                    $texts[$id][] = bakery_watcher_note_text([
                        'rule_id' => $id, 'params_json' => json_encode($hit['params']),
                    ])['title'];
                }
            }
            $out[$id] = $meta + ['hits' => count($hits), 'over_limit' => max(0, count($hits) - $rule['limit']),
                'ms' => $ms, 'amount_total' => round($amount, 2), 'pieces_total' => $pieces, 'sample' => $detail];
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            $out[$id] = $meta + [
                (strpos($msg, BAKERY_WATCHER_NODATA_PREFIX) === 0 ? 'nodata' : 'error') => $msg,
                'ms' => (int)round((microtime(true) - $t0) * 1000),
            ];
        }
    }
    if ($opts['json']) {
        watcher_cli_json($out);
        exit(0);
    }
    foreach ($out as $id => $r) {
        $tags = sprintf('[%s %s %s%s%s]', $r['kind'], $r['evidence'] !== '' ? $r['evidence'] : '-', $r['window'],
            $r['group'] !== '' ? ' group=' . $r['group'] : '', $r['protected'] ? ' protected' : '');
        if (isset($r['error'])) {
            printf("%-44s ERROR %s %s\n", $id, $r['error'], $tags);
        } elseif (isset($r['nodata'])) {
            printf("%-44s NO DATA %s %s\n", $id, $r['nodata'], $tags);
        } elseif (isset($r['skipped'])) {
            printf("%-44s skipped (%s) %s\n", $id, $r['skipped'], $tags);
        } else {
            printf("%-44s %3d hits %5d ms %s%s\n", $id, $r['hits'], $r['ms'], $tags,
                $r['over_limit'] > 0 ? ' ' . $r['over_limit'] . ' over limit ' . $r['limit'] : '');
            foreach ($texts[$id] ?? [] as $i => $title) {
                $hit = $r['sample'][$i];
                $extra = [];
                if (isset($hit['amount'])) {
                    $extra[] = '$' . number_format((float)$hit['amount'], 2);
                }
                if (isset($hit['pieces'])) {
                    $extra[] = $hit['pieces'] . ' pcs';
                }
                if (isset($hit['act_by'])) {
                    $extra[] = 'act by ' . $hit['act_by'];
                }
                echo '    ', $hit['subject'], ' s', $hit['severity'],
                    $extra !== [] ? ' (' . implode(', ', $extra) . ')' : '', ' | ', $title, "\n";
            }
        }
    }
    exit(0);
}

if (!bakery_watcher_ready($db)) {
    fwrite(STDERR, "The watcher_* tables are missing. Apply database/schema/140_bakery_watcher.sql first.\n");
    exit(3);
}

if ($opts['health']) {
    $health = bakery_watcher_health($db);
    if ($opts['json']) {
        watcher_cli_json($health);
        exit(0);
    }
    $states = ['ok', 'overdue', 'failing', 'unavailable', 'muted', 'never'];
    printf("Routines: %d", $health['total']);
    foreach ($states as $s) {
        printf("  %s=%d", $s, $health[$s]);
    }
    echo "\n";
    printf("Coverage complete: %s   oldest ok check: %s   memory schema 141: %s\n",
        $health['complete'] ? 'yes' : 'NO', watcher_cli_age($health['oldest_ok_age_s']),
        bakery_watcher_has_memory($db) ? 'yes' : 'no');
    $last = $health['last_pass'];
    printf("Last pass: %s%s   interrupted (last 40): %d   partial or errors (last 40): %d%s\n",
        $last === null ? 'never' : '#' . $last['id'] . ' ' . ($last['trigger_kind'] ?? '?') . ', '
            . watcher_cli_age($health['last_pass_age_s']) . ' ago',
        $last !== null && isset($last['status']) && $last['status'] !== null ? ' (' . $last['status'] . ')' : '',
        $health['interrupted'], $health['partial_recent'],
        $health['stale'] ? '   STALE: no pass in 30 minutes' : '');
    $order = array_flip(['failing', 'unavailable', 'overdue', 'never', 'muted']);
    $bad = array_filter($health['rows'], static fn(array $r): bool => $r['state'] !== 'ok');
    uksort($bad, static function (string $a, string $b) use ($bad, $order): int {
        return [$order[$bad[$a]['state']] ?? 9, $a] <=> [$order[$bad[$b]['state']] ?? 9, $b];
    });
    if ($bad === []) {
        echo "Every routine is ok.\n";
        exit(0);
    }
    printf("\n%-44s %-11s %-8s %-9s %6s  %s\n", 'routine', 'state', 'cadence', 'age', 'ms', 'error');
    foreach ($bad as $id => $r) {
        printf("%-44s %-11s %-8s %-9s %6d  %s%s\n", $id, $r['state'], $r['cadence'], watcher_cli_age($r['age_s']),
            $r['ms'], $r['protected'] ? '[protected] ' : '', $r['error']);
    }
    exit(0);
}

if ($opts['list']) {
    $board = bakery_watcher_rule_board($db);
    if ($opts['json']) {
        watcher_cli_json($board);
        exit(0);
    }
    foreach ($board as $r) {
        printf("%-44s %-10s %-8s v%d runs=%d fires=%d open=%d held=%d useful=%d not=%d %s%s\n",
            $r['id'], $r['domain'], $r['cadence'], $r['version'], $r['runs'], $r['fires'], $r['open_notes'],
            $r['held_notes'], $r['useful'], $r['not_useful'], $r['health'],
            $r['muted'] ? ' MUTED' . ($r['muted'] === 2 ? '(auto)' : '') : '');
    }
    exit(0);
}

if ($opts['export'] !== null) {
    if ($opts['private']) {
        fwrite(STDERR, str_repeat('!', 72) . "\n"
            . "!! PRIVATE WATCHER EXPORT: store, staff and driver names, the owner's\n"
            . "!! answers and explanation text. Keep it on this laptop. Never paste it\n"
            . "!! into a chat, an issue, a PR, a commit or any upload. For a review,\n"
            . "!! use --export (sanitized) instead.\n"
            . str_repeat('!', 72) . "\n");
    }
    watcher_cli_json(bakery_watcher_export($db, $opts['export'], $opts['private']));
    exit(0);
}

$options = ['budget_ms' => 0];
if ($opts['all']) {
    $options['force'] = true;
}
if ($opts['rules'] !== []) {
    $options['only'] = $opts['rules'];
}
$summary = bakery_watcher_tick($db, 'cli', $options);
if ($opts['json']) {
    echo json_encode($summary), "\n";
} elseif ($summary['busy']) {
    echo "Another Watcher pass is running.\n";
} elseif (!$summary['ran']) {
    echo "Nothing due.\n";
} else {
    printf("Pass %d: %d rules, %d new, %d changed, %d cleared, %d errors, %d ms\n",
        $summary['run_id'], $summary['rules_run'], $summary['new'], $summary['changed'],
        $summary['cleared'], $summary['errors'], $summary['ms']);
}
exit($summary['errors'] > 0 ? 1 : 0);
