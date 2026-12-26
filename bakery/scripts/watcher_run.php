<?php
/**
 * Bakery Watcher from the command line (claim #304).
 *
 *   php scripts/watcher_run.php                 run the rules that are due
 *   php scripts/watcher_run.php --all           run every unmuted rule now
 *   php scripts/watcher_run.php --rule=id[,id]  run these rules now
 *   php scripts/watcher_run.php --list          list rules with their scores
 *   php scripts/watcher_run.php --export[=30]   JSON for the self-review routine
 *   php scripts/watcher_run.php --dry-run --all print what each rule finds, write nothing
 *
 * It uses whatever database includes/config.php points at. On the laptop
 * that is the bakerysf_local mirror; DB_NAME in the process environment
 * overrides it. A pass writes only the watcher_* tables. --dry-run and
 * --list/--export write nothing.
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

$opts = ['all' => false, 'rules' => [], 'list' => false, 'export' => null, 'dry' => false, 'json' => false];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--all') {
        $opts['all'] = true;
    } elseif (strpos($arg, '--rule=') === 0) {
        $opts['rules'] = array_values(array_filter(array_map('trim', explode(',', substr($arg, 7)))));
    } elseif ($arg === '--list') {
        $opts['list'] = true;
    } elseif ($arg === '--export' || strpos($arg, '--export=') === 0) {
        $opts['export'] = $arg === '--export' ? 30 : (int)substr($arg, 9);
    } elseif ($arg === '--dry-run') {
        $opts['dry'] = true;
    } elseif ($arg === '--json') {
        $opts['json'] = true;
    } else {
        fwrite(STDERR, "Unknown option: $arg\n");
        exit(2);
    }
}

$db = check_mysql_connection();
$rules = bakery_watcher_rules();
foreach ($opts['rules'] as $id) {
    if (!isset($rules[$id])) {
        fwrite(STDERR, "Unknown rule: $id\n");
        exit(2);
    }
}

if ($opts['dry']) {
    $db->exec('SET SESSION TRANSACTION READ ONLY');
    bakery_watcher_pin_timezone($db);
    $ctx = bakery_watcher_context();
    $pick = $opts['rules'] !== [] ? array_intersect_key($rules, array_flip($opts['rules'])) : $rules;
    $out = [];
    foreach ($pick as $id => $rule) {
        $missing = array_values(array_filter($rule['requires'], static fn($t) => !table_exists($db, $t)));
        if ($missing !== []) {
            $out[$id] = ['skipped' => 'missing ' . implode(', ', $missing)];
            continue;
        }
        $t0 = microtime(true);
        try {
            $hits = bakery_watcher_run_rule($db, $rule, $ctx);
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $sample = [];
            foreach (array_slice($hits, 0, 3) as $hit) {
                $sample[] = $hit['subject'] . ' | ' . bakery_watcher_note_text([
                    'rule_id' => $id, 'params_json' => json_encode($hit['params']),
                ])['title'];
            }
            $out[$id] = ['hits' => count($hits), 'ms' => $ms, 'sample' => $sample];
        } catch (Throwable $e) {
            $out[$id] = ['error' => $e->getMessage(), 'ms' => (int)round((microtime(true) - $t0) * 1000)];
        }
    }
    if ($opts['json']) {
        echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    } else {
        foreach ($out as $id => $r) {
            if (isset($r['error'])) {
                printf("%-44s ERROR %s\n", $id, $r['error']);
            } elseif (isset($r['skipped'])) {
                printf("%-44s skipped (%s)\n", $id, $r['skipped']);
            } else {
                printf("%-44s %3d hits %5d ms\n", $id, $r['hits'], $r['ms']);
                foreach ($r['sample'] as $line) {
                    echo '    ', $line, "\n";
                }
            }
        }
    }
    exit(0);
}

if (!bakery_watcher_ready($db)) {
    fwrite(STDERR, "The watcher_* tables are missing. Apply database/schema/140_bakery_watcher.sql first.\n");
    exit(3);
}

if ($opts['list']) {
    $board = bakery_watcher_rule_board($db);
    if ($opts['json']) {
        echo json_encode($board, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    foreach ($board as $r) {
        printf("%-44s %-10s %-8s v%d runs=%d fires=%d open=%d useful=%d not=%d%s\n",
            $r['id'], $r['domain'], $r['cadence'], $r['version'], $r['runs'], $r['fires'], $r['open_notes'],
            $r['useful'], $r['not_useful'], $r['muted'] ? ' MUTED' . ($r['muted'] === 2 ? '(auto)' : '') : '');
    }
    exit(0);
}

if ($opts['export'] !== null) {
    echo json_encode(bakery_watcher_export($db, $opts['export']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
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
