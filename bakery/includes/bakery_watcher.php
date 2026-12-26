<?php
/**
 * Bakery Watcher engine (claim #304, schema 140).
 *
 * The Watcher reads what the app already records and writes running
 * observations: risks, questions, ideas, tips and a live activity feed. There
 * is no AI service on the server, so every rule is plain SQL plus a little PHP
 * (includes/bakery_watcher_rules.php). The Watcher only reads business tables.
 * It writes only watcher_notes, watcher_rule_state, watcher_runs and
 * watcher_journal.
 *
 * How it stays current without cron:
 * - Opening the Watcher screen, and its 60-second refresh, run one pass.
 * - bakery_watcher_maybe_tick() is a cheap throttled hook (a file timestamp
 *   check) other busy endpoints may call after their response.
 * - scripts/watcher_run.php runs a pass from the command line or a cron.
 * A pass runs only the rules that are due (live every 5 minutes, hourly,
 * daily after 5 AM, weekly), takes a named lock so two passes never overlap,
 * and stops starting new rules once its time budget is spent.
 *
 * Text is never stored. A note keeps its rule id and its numbers
 * (params_json). The words come from lang keys watcher.r.<rule>.title / why /
 * do at view time, so the same note reads in English or Spanish.
 *
 * Times: TIMESTAMP columns are compared with NOW() inside SQL, so the
 * database's own clock is used for both sides. DATE columns (delivery dates)
 * are compared with :today and friends, computed in PHP in the bakery's time
 * zone, America/Los_Angeles.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

const BAKERY_WATCHER_KINDS = ['risk', 'question', 'idea', 'improvement', 'tip', 'activity'];
const BAKERY_WATCHER_DOMAINS = ['orders', 'production', 'delivery', 'money', 'customers', 'people', 'system', 'cross'];
const BAKERY_WATCHER_CADENCES = ['live' => 300, 'hourly' => 3600, 'daily' => 86400, 'weekly' => 604800];
/** Daily and weekly rules wait for this hour (bakery time) so the day's data exists. */
const BAKERY_WATCHER_DAILY_HOUR = 5;
/** Web passes stop starting new rules after this many milliseconds. */
const BAKERY_WATCHER_WEB_BUDGET_MS = 1500;
/** A rule keeps at most this many open notes; the strongest win. */
const BAKERY_WATCHER_DEFAULT_LIMIT = 12;
/** Owner feedback that quiets a rule: this many "not useful" with none useful. */
const BAKERY_WATCHER_AUTO_MUTE_NOT_USEFUL = 5;
/**
 * open, snoozed: visible work. done: a person said it is handled (the Watcher
 * still checks, and records when the condition is really gone). dismissed:
 * not useful. cleared: the condition went away. held: still true, but past
 * the routine's limit, so it waits out of sight without being called
 * resolved. explained: an owner explanation the Watcher was taught covers it.
 */
const BAKERY_WATCHER_STATUSES = ['open', 'done', 'dismissed', 'snoozed', 'cleared', 'held', 'explained'];
/** A rule that throws an exception starting with this found no source data: it keeps its notes. */
const BAKERY_WATCHER_NODATA_PREFIX = 'no source data';

require_once __DIR__ . '/bakery_watcher_memory.php';

function bakery_watcher_ready(PDO $db): bool
{
    if (!function_exists('table_exists')) {
        return false;
    }
    foreach (['watcher_notes', 'watcher_rule_state', 'watcher_runs', 'watcher_journal'] as $table) {
        if (!table_exists($db, $table)) {
            return false;
        }
    }
    return true;
}

/** Roles that may open the Watcher. Managers see money (owner answer 2026-12-03). */
function bakery_watcher_roles(): array
{
    return ['administrator', 'manager'];
}

function bakery_watcher_timezone(): DateTimeZone
{
    return new DateTimeZone('America/Los_Angeles');
}

/**
 * The clock and the named date parameters every rule may use.
 *
 * @return array<string, mixed>
 */
function bakery_watcher_context(?DateTimeImmutable $now = null): array
{
    $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(bakery_watcher_timezone());
    $today = $now->setTime(0, 0);
    $dates = [
        'today' => $today,
        'yesterday' => $today->modify('-1 day'),
        'tomorrow' => $today->modify('+1 day'),
        'd7ago' => $today->modify('-7 days'),
        'd14ago' => $today->modify('-14 days'),
        'd21ago' => $today->modify('-21 days'),
        'd28ago' => $today->modify('-28 days'),
        'd35ago' => $today->modify('-35 days'),
        'd42ago' => $today->modify('-42 days'),
        'd56ago' => $today->modify('-56 days'),
        'd90ago' => $today->modify('-90 days'),
        'd7ahead' => $today->modify('+7 days'),
    ];
    $params = [];
    foreach ($dates as $name => $date) {
        $params[$name] = $date->format('Y-m-d');
    }
    $params['dow'] = (int)$today->format('N');
    $params['hour'] = (int)$now->format('G');
    return [
        'now' => $now,
        'params' => $params,
    ];
}

/**
 * Every rule, keyed by id, with defaults filled in.
 *
 * @return array<string, array<string, mixed>>
 */
function bakery_watcher_rules(): array
{
    $rules = &bakery_watcher_rules_cache();
    if ($rules !== null) {
        return $rules;
    }
    require_once __DIR__ . '/bakery_watcher_rules.php';
    $rules = [];
    foreach (bakery_watcher_rule_definitions() as $id => $rule) {
        $rules[$id] = bakery_watcher_normalize_rule((string)$id, $rule);
    }
    return $rules;
}

/** @return array<string, array<string, mixed>>|null */
function &bakery_watcher_rules_cache(): ?array
{
    static $rules = null;
    return $rules;
}

/**
 * Replace the rule set (tests only), or pass null to reload the real rules.
 *
 * @param array<string, array<string, mixed>>|null $definitions
 */
function bakery_watcher_use_rules(?array $definitions): void
{
    $rules = &bakery_watcher_rules_cache();
    if ($definitions === null) {
        $rules = null;
        return;
    }
    $rules = [];
    foreach ($definitions as $id => $rule) {
        $rules[(string)$id] = bakery_watcher_normalize_rule((string)$id, $rule);
    }
}

/** @param array<string, mixed> $rule */
function bakery_watcher_normalize_rule(string $id, array $rule): array
{
    $rule['id'] = $id;
    $rule['domain'] = in_array($rule['domain'] ?? '', BAKERY_WATCHER_DOMAINS, true) ? $rule['domain'] : 'system';
    $rule['kind'] = in_array($rule['kind'] ?? '', BAKERY_WATCHER_KINDS, true) ? $rule['kind'] : 'tip';
    $rule['cadence'] = isset(BAKERY_WATCHER_CADENCES[$rule['cadence'] ?? '']) ? $rule['cadence'] : 'daily';
    $rule['severity'] = max(1, min(3, (int)($rule['severity'] ?? 1)));
    $rule['version'] = max(1, (int)($rule['version'] ?? 1));
    $rule['requires'] = array_values((array)($rule['requires'] ?? []));
    $rule['limit'] = max(1, (int)($rule['limit'] ?? BAKERY_WATCHER_DEFAULT_LIMIT));
    $defaultEvidence = ['activity' => 'context', 'question' => 'question', 'idea' => 'opportunity',
        'improvement' => 'opportunity', 'tip' => 'context'][$rule['kind']] ?? '';
    $rule['evidence'] = in_array($rule['evidence'] ?? '', BAKERY_WATCHER_EVIDENCE, true) ? $rule['evidence'] : $defaultEvidence;
    $rule['window'] = in_array($rule['window'] ?? '', BAKERY_WATCHER_WINDOWS, true)
        ? $rule['window'] : ($rule['kind'] === 'activity' ? 'now' : 'anytime');
    $rule['protected'] = !empty($rule['protected']);
    $rule['group'] = in_array($rule['group'] ?? '', BAKERY_WATCHER_GROUPS, true) ? (string)$rule['group'] : '';
    return $rule;
}

/**
 * Bind only the named date parameters the SQL actually uses.
 *
 * @param array<string, scalar> $params
 * @return array<string, scalar>
 */
function bakery_watcher_bind_params(string $sql, array $params): array
{
    $bound = [];
    if (preg_match_all('/(?<![:\w]):([a-z][a-z0-9_]*)/i', $sql, $m)) {
        foreach (array_unique($m[1]) as $name) {
            if (array_key_exists($name, $params)) {
                $bound[$name] = $params[$name];
            }
        }
    }
    return $bound;
}

/**
 * Turn the named date parameters a rule uses into positional ones. Native
 * MySQL prepares (the app turns emulation off) refuse a name used twice, so a
 * rule may repeat :today freely and still run. Names the context does not
 * know are left alone.
 *
 * @param array<string, scalar> $params
 * @return array{0: string, 1: list<scalar>}
 */
function bakery_watcher_positional_sql(string $sql, array $params): array
{
    $values = [];
    // Quoted strings, quoted names and comments pass through untouched; only
    // a bare :name the context knows becomes a placeholder.
    $pattern = '/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`[^`]*`|--[^\n]*|#[^\n]*|\/\*.*?\*\/|(?<![:\w]):([a-z][a-z0-9_]*)/is';
    $out = preg_replace_callback($pattern, static function (array $m) use ($params, &$values): string {
        if (!isset($m[1]) || $m[1] === '' || !array_key_exists($m[1], $params)) {
            return $m[0];
        }
        $values[] = $params[$m[1]];
        return '?';
    }, $sql);
    return [(string)$out, $values];
}

/**
 * Run one rule and return its hits. Each hit is
 * ['subject' => string, 'params' => array, 'severity' => int, 'link' => ?string, 'score' => float].
 *
 * @param array<string, mixed> $rule
 * @param array<string, mixed> $ctx
 * @return list<array<string, mixed>>
 */
function bakery_watcher_run_rule(PDO $db, array $rule, array $ctx): array
{
    if (isset($rule['run']) && is_callable($rule['run'])) {
        $raw = ($rule['run'])($db, $ctx);
    } else {
        $sql = (string)($rule['sql'] ?? '');
        if ($sql === '') {
            return [];
        }
        [$positional, $values] = bakery_watcher_positional_sql($sql, $ctx['params'] + ($rule['sql_params'] ?? []));
        $stmt = $db->prepare($positional);
        $stmt->execute($values);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $raw = [];
        foreach ($rows as $row) {
            $hit = isset($rule['hit']) && is_callable($rule['hit']) ? ($rule['hit'])($row, $ctx) : $row;
            if ($hit !== null) {
                $raw[] = $hit;
            }
        }
    }
    $hits = [];
    foreach ((array)$raw as $hit) {
        if (!is_array($hit)) {
            continue;
        }
        $subject = bakery_watcher_cut(trim((string)($hit['subject'] ?? 'all')), 120);
        if ($subject === '') {
            $subject = 'all';
        }
        $params = [];
        foreach ((array)($hit['params'] ?? []) as $k => $v) {
            if (is_scalar($v) || $v === null) {
                $params[(string)$k] = is_float($v) ? round($v, 2) : $v;
            }
        }
        $link = isset($hit['link']) ? trim((string)$hit['link']) : '';
        // Only a page of this app: "name.php" with an optional query. Never
        // javascript:, data: or another host.
        if ($link !== '' && !preg_match('~^[a-z0-9_]+\.php(?:[?#][^\s"\'<>]*)?$~i', $link)) {
            error_log('bakery watcher rule ' . ($rule['id'] ?? '?') . ': link refused');
            $link = '';
        }
        $actBy = isset($hit['act_by']) ? substr(trim((string)$hit['act_by']), 0, 10) : '';
        $evidence = (string)($hit['evidence'] ?? '');
        $hits[bakery_watcher_subject_key($subject)] = [
            'subject' => $subject,
            'params' => $params,
            'severity' => max(1, min(3, (int)($hit['severity'] ?? $rule['severity']))),
            'link' => $link === '' ? null : bakery_watcher_cut($link, 255),
            'score' => (float)($hit['score'] ?? 0),
            'amount' => isset($hit['amount']) && is_numeric($hit['amount']) ? round((float)$hit['amount'], 2) : null,
            'pieces' => isset($hit['pieces']) && is_numeric($hit['pieces']) ? (int)$hit['pieces'] : null,
            'act_by' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $actBy) ? $actBy : null,
            'evidence' => in_array($evidence, BAKERY_WATCHER_EVIDENCE, true) ? $evidence : (string)($rule['evidence'] ?? ''),
            'entities' => is_array($hit['entities'] ?? null) ? bakery_watcher_entities_string($hit['entities']) : null,
        ];
    }
    return array_values($hits);
}

/** Cut to at most $bytes bytes without splitting a UTF-8 character. */
function bakery_watcher_cut(string $text, int $bytes): string
{
    if (strlen($text) <= $bytes) {
        return $text;
    }
    return function_exists('mb_strcut') ? mb_strcut($text, 0, $bytes, 'UTF-8') : substr($text, 0, $bytes);
}

/**
 * How subjects are compared, the way the database's case- and accent-blind
 * unique key compares them, so PHP and MySQL never disagree on "the same
 * note".
 */
function bakery_watcher_subject_key(string $subject): string
{
    $key = function_exists('mb_strtolower') ? mb_strtolower($subject, 'UTF-8') : strtolower($subject);
    if (function_exists('iconv')) {
        $folded = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $key);
        if (is_string($folded) && $folded !== '') {
            // Some iconv builds spell an accent as a mark next to the letter.
            $key = str_replace(["'", '"', '^', '~', '`'], '', $folded);
        }
    }
    return $key;
}

/** Whether a rule should run now. */
function bakery_watcher_rule_due(array $rule, ?array $state, DateTimeImmutable $now): bool
{
    if ($state !== null && (int)($state['muted'] ?? 0) > 0) {
        return false;
    }
    $last = $state['last_run_at'] ?? null;
    if ($last === null || $last === '') {
        return in_array($rule['cadence'], ['live', 'hourly'], true) || (int)$now->format('G') >= BAKERY_WATCHER_DAILY_HOUR;
    }
    $age = isset($state['_last_age_s']) ? (int)$state['_last_age_s'] : PHP_INT_MAX;
    $interval = BAKERY_WATCHER_CADENCES[$rule['cadence']];
    if ($rule['cadence'] === 'daily' || $rule['cadence'] === 'weekly') {
        if ((int)$now->format('G') < BAKERY_WATCHER_DAILY_HOUR) {
            return false;
        }
        // Run once per bakery day: due when the last run was before today's 5 AM.
        $sinceDayStart = ((int)$now->format('G') - BAKERY_WATCHER_DAILY_HOUR) * 3600
            + (int)$now->format('i') * 60 + (int)$now->format('s');
        $need = $rule['cadence'] === 'daily' ? $sinceDayStart : $interval - 3600;
        return $age > $need;
    }
    return $age >= $interval - 15;
}

/** @return array<string, array<string, mixed>> rule_id => state row with _last_age_s */
function bakery_watcher_load_states(PDO $db): array
{
    $states = [];
    $stmt = $db->query(
        'SELECT s.*, TIMESTAMPDIFF(SECOND, s.last_run_at, NOW()) AS last_age_s FROM watcher_rule_state s'
    );
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['_last_age_s'] = $row['last_age_s'] === null ? null : max(0, (int)$row['last_age_s']);
        $states[(string)$row['rule_id']] = $row;
    }
    return $states;
}

/**
 * Put this connection on the bakery's clock (America/Los_Angeles) for the
 * pass, so NOW(), DATE(ts) and TIMESTAMP comparisons in rules read in bakery
 * time even when the hosted server runs in UTC. A numeric offset needs no
 * time zone tables. Returns the zone to restore afterwards.
 */
function bakery_watcher_pin_timezone(PDO $db): ?string
{
    try {
        $previous = (string)$db->query('SELECT @@session.time_zone')->fetchColumn();
        $offset = (new DateTimeImmutable('now', bakery_watcher_timezone()))->format('P');
        $db->exec("SET time_zone = '" . $offset . "'");
        return $previous;
    } catch (Throwable $e) {
        return null;
    }
}

function bakery_watcher_restore_timezone(PDO $db, ?string $previous): void
{
    if ($previous === null || !preg_match('/^(SYSTEM|[+-]\d{2}:\d{2}|[A-Za-z_\/]+)$/', $previous)) {
        return;
    }
    try {
        $db->exec('SET time_zone = ' . $db->quote($previous));
    } catch (Throwable $e) {
        // The connection ends with the request.
    }
}

/** Path of the throttle stamp file used by bakery_watcher_maybe_tick(). */
function bakery_watcher_stamp_path(): string
{
    return dirname(__DIR__) . '/storage/watcher/last_tick';
}

/**
 * Cheap hook for busy endpoints: run a pass at most every $everySeconds.
 * Costs one filemtime() when nothing is due. Never throws.
 */
function bakery_watcher_maybe_tick(?PDO $db, string $trigger = 'hook', int $everySeconds = 300): void
{
    if (!$db instanceof PDO) {
        return;
    }
    // A laptop pointed at the Live database must not run passes there.
    if (defined('USE_PROD_DB') && USE_PROD_DB) {
        return;
    }
    $path = bakery_watcher_stamp_path();
    $mtime = @filemtime($path);
    if ($mtime !== false && (time() - $mtime) < $everySeconds) {
        return;
    }
    try {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $stamped = @touch($path);
        if (!bakery_watcher_ready($db)) {
            return;
        }
        if (!$stamped) {
            // No writable stamp on this host: throttle on the database instead.
            $age = $db->query('SELECT TIMESTAMPDIFF(SECOND, MAX(last_run_at), NOW()) FROM watcher_rule_state')->fetchColumn();
            if ($age !== null && $age !== false && (int)$age < $everySeconds) {
                return;
            }
        }
        $result = bakery_watcher_tick($db, $trigger, ['budget_ms' => 1000]);
        if (!empty($result['busy']) && $stamped) {
            // Another pass holds the lock: let the next heartbeat try soon.
            @touch($path, time() - $everySeconds + 30);
        }
    } catch (Throwable $e) {
        error_log('bakery watcher hook: ' . $e->getMessage());
    }
}

/**
 * One pass: run the due rules, update notes, write the journal.
 *
 * Options: budget_ms (0 = no limit), force (run every unmuted rule),
 * only (list of rule ids), now (DateTimeImmutable, for tests).
 *
 * @return array<string, mixed> summary
 */
function bakery_watcher_tick(PDO $db, string $trigger = 'page', array $options = []): array
{
    $summary = ['ran' => false, 'run_id' => 0, 'rules_run' => 0, 'rules_skipped' => 0,
        'new' => 0, 'changed' => 0, 'reopened' => 0, 'cleared' => 0, 'errors' => 0, 'ms' => 0, 'busy' => false];
    if (!bakery_watcher_ready($db)) {
        return $summary;
    }
    $locked = false;
    $lockName = bakery_watcher_lock_name($db);
    try {
        $lock = $db->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockName]);
        $locked = (int)$lock->fetchColumn() === 1;
    } catch (Throwable $e) {
        $locked = false;
    }
    if (!$locked) {
        $summary['busy'] = true;
        return $summary;
    }
    $previousZone = bakery_watcher_pin_timezone($db);
    try {
        return bakery_watcher_tick_locked($db, $trigger, $options, $summary);
    } finally {
        bakery_watcher_restore_timezone($db, $previousZone);
        bakery_watcher_statement_limit($db, 0);
        try {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        } catch (Throwable $e) {
            // The lock also ends with the connection.
        }
    }
}

/**
 * Named locks are server-wide, and Staging and Live may share one MySQL
 * server, so the lock carries the database name.
 */
function bakery_watcher_lock_name(PDO $db): string
{
    $name = 'bakery_watcher_pass';
    try {
        $name .= ':' . (string)$db->query('SELECT DATABASE()')->fetchColumn();
    } catch (Throwable $e) {
        // Keep the plain name.
    }
    return substr($name, 0, 64);
}

/**
 * Cap how long each rule's SELECT may run on this connection (0 = no cap).
 * MySQL 8 reads max_execution_time in ms; MariaDB reads max_statement_time
 * in seconds. A rule that hits the cap fails alone and is logged.
 */
function bakery_watcher_statement_limit(PDO $db, int $ms): void
{
    static $isMaria = null;
    try {
        if ($isMaria === null) {
            $isMaria = stripos((string)$db->query('SELECT VERSION()')->fetchColumn(), 'mariadb') !== false;
        }
        if ($isMaria) {
            $db->exec('SET SESSION max_statement_time = ' . ($ms > 0 ? number_format(max(0.05, $ms / 1000), 3, '.', '') : '0'));
        } else {
            $db->exec('SET SESSION max_execution_time = ' . max(0, $ms));
        }
    } catch (Throwable $e) {
        // Not supported here; the budget still bounds the pass.
    }
}

/** @internal */
function bakery_watcher_tick_locked(PDO $db, string $trigger, array $options, array $summary): array
{
    $start = microtime(true);
    $ctx = bakery_watcher_context($options['now'] ?? null);
    $budgetMs = (int)($options['budget_ms'] ?? (PHP_SAPI === 'cli' ? 0 : BAKERY_WATCHER_WEB_BUDGET_MS));
    $only = isset($options['only']) ? array_flip((array)$options['only']) : null;
    $force = !empty($options['force']);
    $rules = bakery_watcher_rules();
    $states = bakery_watcher_load_states($db);

    $due = [];
    foreach ($rules as $id => $rule) {
        if ($only !== null && !isset($only[$id])) {
            continue;
        }
        $state = $states[$id] ?? null;
        if ($state !== null && (int)($state['muted'] ?? 0) > 0) {
            continue;
        }
        $bumped = $state !== null && (int)($state['rule_version'] ?? 1) < (int)$rule['version'];
        if ($force || $only !== null || $bumped || bakery_watcher_rule_due($rule, $state, $ctx['now'])) {
            // Most overdue first, measured against the rule's own cadence, so a
            // live rule 10 minutes late goes before a daily rule 2 hours late.
            $age = $state === null || $state['_last_age_s'] === null ? null : (int)$state['_last_age_s'];
            $due[$id] = ($age === null || $bumped) ? PHP_INT_MAX : intdiv($age * 1000, BAKERY_WATCHER_CADENCES[$rule['cadence']]);
        }
    }
    if ($due === []) {
        return $summary;
    }
    arsort($due);

    $memory = bakery_watcher_has_memory($db);
    if ($memory) {
        // A pass that never finished (a timeout or a fatal error) is marked, so
        // the health panel can say so instead of showing it as still running.
        $db->exec("UPDATE watcher_runs SET status = 'stopped'
                   WHERE finished_at IS NULL AND status IS NULL AND started_at < NOW() - INTERVAL 10 MINUTE");
        $db->prepare('INSERT INTO watcher_runs (trigger_kind, rules_due) VALUES (?, ?)')
            ->execute([substr($trigger, 0, 12), count($due)]);
    } else {
        $db->prepare('INSERT INTO watcher_runs (trigger_kind) VALUES (?)')->execute([substr($trigger, 0, 12)]);
    }
    $runId = (int)$db->lastInsertId();
    $summary['ran'] = true;
    $summary['run_id'] = $runId;
    $summary['nodata'] = 0;
    $summary['cleared'] += bakery_watcher_retire_removed_rules($db, $runId, array_keys($rules));
    $knowledge = $memory ? bakery_watcher_load_knowledge($db, 'confirmed') : [];
    $ctx['knowledge'] = $knowledge;

    foreach (array_keys($due) as $id) {
        if ($budgetMs > 0 && (microtime(true) - $start) * 1000 > $budgetMs) {
            $summary['rules_skipped']++;
            continue;
        }
        $rule = $rules[$id];
        $missing = [];
        foreach ($rule['requires'] as $table) {
            if (!table_exists($db, $table)) {
                $missing[] = $table;
            }
        }
        if ($missing !== []) {
            bakery_watcher_journal($db, $runId, $id, 'skipped', 0, 0, null, 'missing table ' . implode(', ', $missing));
            bakery_watcher_save_state($db, $rule, 0, 0, 'missing table ' . implode(', ', $missing));
            $summary['rules_skipped']++;
            continue;
        }
        $t0 = microtime(true);
        if ($budgetMs > 0) {
            // Whatever is left of the budget, but never less than 2 s, so one
            // slow rule cannot hold a web worker for long.
            bakery_watcher_statement_limit($db, max(2000, (int)($budgetMs - (microtime(true) - $start) * 1000)));
        }
        try {
            $hits = bakery_watcher_run_rule($db, $rule, $ctx);
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $changes = bakery_watcher_apply_hits($db, $runId, $rule, $hits, $knowledge, $ctx['params']['today']);
            bakery_watcher_journal($db, $runId, $id, 'checked', count($hits), $ms, null,
                bakery_watcher_check_detail(count($hits), $changes));
            bakery_watcher_save_state($db, $rule, $ms, count($hits), null, $changes['shown'] ?? null);
            $summary['new'] += $changes['new'];
            $summary['changed'] += $changes['changed'];
            $summary['reopened'] += $changes['reopened'];
            $summary['cleared'] += $changes['cleared'];
            $summary['rules_run']++;
        } catch (Throwable $e) {
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $message = bakery_watcher_cut((string)preg_replace('/\s+/', ' ', $e->getMessage()), 240);
            // A routine whose source had no data keeps its notes: an empty
            // source is not the same as "the problem went away".
            $nodata = stripos($message, BAKERY_WATCHER_NODATA_PREFIX) === 0;
            if (!$nodata) {
                error_log('bakery watcher rule ' . $id . ': ' . $e->getMessage());
            }
            try {
                bakery_watcher_journal($db, $runId, $id, $nodata ? 'nodata' : 'error', 0, $ms, null, $message);
                bakery_watcher_save_state($db, $rule, $ms, 0, $nodata ? null : $message, null, $nodata ? $message : null);
            } catch (Throwable $logError) {
                error_log('bakery watcher journal: ' . $logError->getMessage());
            }
            if ($nodata) {
                $summary['nodata']++;
                $summary['rules_run']++;
            } else {
                $summary['errors']++;
            }
        }
    }

    $summary['ms'] = (int)round((microtime(true) - $start) * 1000);
    $status = $summary['errors'] > 0 ? 'errors' : ($summary['rules_skipped'] > 0 ? 'partial' : 'complete');
    $summary['status'] = $status;
    $db->prepare(
        'UPDATE watcher_runs SET finished_at = NOW(), rules_run = ?, rules_skipped = ?, notes_new = ?,
            notes_changed = ?, notes_reopened = ?, notes_cleared = ?, errors = ?, total_ms = ?'
            . ($memory ? ', status = ' . $db->quote($status) : '') . ' WHERE id = ?'
    )->execute([$summary['rules_run'], $summary['rules_skipped'], $summary['new'], $summary['changed'],
        $summary['reopened'], $summary['cleared'], $summary['errors'], $summary['ms'], $runId]);

    bakery_watcher_learn_from_feedback($db, $runId);
    if ($runId % 50 === 0 && in_array($trigger, ['hook', 'cli'], true)) {
        bakery_watcher_prune($db);
    }
    return $summary;
}

function bakery_watcher_check_detail(int $hits, array $changes): string
{
    $parts = [];
    foreach (['new', 'changed', 'reopened', 'cleared'] as $k) {
        if (!empty($changes[$k])) {
            $parts[] = $k . ' ' . $changes[$k];
        }
    }
    return $parts === [] ? ($hits > 0 ? 'unchanged' : 'nothing found') : implode(', ', $parts);
}

function bakery_watcher_journal(PDO $db, int $runId, string $ruleId, string $outcome, int $hits, int $ms, ?int $noteId,
    ?string $detail, array $snapshot = []): void
{
    $detail = $detail === null ? null : bakery_watcher_cut($detail, 255);
    if ($snapshot !== [] && bakery_watcher_has_memory($db)) {
        // What the note said at this moment, so history never shows today's numbers for an old event.
        $db->prepare(
            'INSERT INTO watcher_journal (run_id, rule_id, outcome, hits, ms, note_id, detail, params_json, prev_params_json,
                severity, rule_version, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$runId, substr($ruleId, 0, 64), substr($outcome, 0, 10), $hits, $ms, $noteId, $detail,
            $snapshot['params_json'] ?? null, $snapshot['prev_params_json'] ?? null,
            isset($snapshot['severity']) ? (int)$snapshot['severity'] : null,
            isset($snapshot['rule_version']) ? (int)$snapshot['rule_version'] : null,
            isset($snapshot['user_id']) && (int)$snapshot['user_id'] > 0 ? (int)$snapshot['user_id'] : null]);
        return;
    }
    $db->prepare(
        'INSERT INTO watcher_journal (run_id, rule_id, outcome, hits, ms, note_id, detail) VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$runId, substr($ruleId, 0, 64), substr($outcome, 0, 10), $hits, $ms, $noteId, $detail]);
}

/**
 * Record one check. $error is a real failure; $nodata means the source had
 * nothing to read (not counted as an error, notes kept). $shown is how many
 * findings stayed visible after the routine's limit.
 */
function bakery_watcher_save_state(PDO $db, array $rule, int $ms, int $hits, ?string $error, ?int $shown = null,
    ?string $nodata = null): void
{
    $fired = $hits > 0 ? 1 : 0;
    $errored = $error !== null && strpos($error, 'missing table') !== 0 ? 1 : 0;
    $memory = bakery_watcher_has_memory($db);
    $extra = $memory ? ', last_shown = ?, last_nodata = ?, last_ok_at = IF(? IS NULL AND ? IS NULL, NOW(), last_ok_at)' : '';
    $args = [$rule['version'], $ms, $hits, $error, $fired, $errored];
    if ($memory) {
        array_push($args, $shown, $nodata, $error, $nodata);
    }
    $args[] = $rule['id'];
    $update = $db->prepare(
        'UPDATE watcher_rule_state SET rule_version = ?, last_run_at = NOW(), last_ms = ?, last_hits = ?,
            last_error = ?, runs = runs + 1, fires = fires + ?, errors = errors + ?' . $extra . ' WHERE rule_id = ?'
    );
    $update->execute($args);
    if ($update->rowCount() === 0) {
        try {
            if ($memory) {
                $db->prepare(
                    'INSERT INTO watcher_rule_state (rule_id, rule_version, last_run_at, last_ms, last_hits, last_error, runs, fires,
                        errors, last_shown, last_nodata, last_ok_at)
                     VALUES (?, ?, NOW(), ?, ?, ?, 1, ?, ?, ?, ?, IF(? IS NULL AND ? IS NULL, NOW(), NULL))'
                )->execute([$rule['id'], $rule['version'], $ms, $hits, $error, $fired, $errored, $shown, $nodata, $error, $nodata]);
            } else {
                $db->prepare(
                    'INSERT INTO watcher_rule_state (rule_id, rule_version, last_run_at, last_ms, last_hits, last_error, runs, fires, errors)
                     VALUES (?, ?, NOW(), ?, ?, ?, 1, ?, ?)'
                )->execute([$rule['id'], $rule['version'], $ms, $hits, $error, $fired, $errored]);
            }
        } catch (PDOException $e) {
            // Another pass wrote the row first.
        }
    }
}

/**
 * Which way a finding moved: up (more serious, more money or more pieces),
 * down, or same (other numbers or names moved).
 *
 * @param array<string, mixed> $note existing row
 * @param array<string, mixed> $hit
 */
function bakery_watcher_direction(array $note, array $hit): string
{
    $pairs = [[(int)$note['severity'], (int)$hit['severity']]];
    if (array_key_exists('amount', $note) && $note['amount'] !== null && $hit['amount'] !== null) {
        $pairs[] = [(float)$note['amount'], (float)$hit['amount']];
    }
    if (array_key_exists('pieces', $note) && $note['pieces'] !== null && $hit['pieces'] !== null) {
        $pairs[] = [(int)$note['pieces'], (int)$hit['pieces']];
    }
    foreach ($pairs as [$old, $new]) {
        if ($new > $old) {
            return 'up';
        }
        if ($new < $old) {
            return 'down';
        }
    }
    return 'same';
}

/**
 * Merge one rule's hits into its notes. Returns counts of new, changed,
 * reopened and cleared notes, and how many stayed visible.
 *
 * - At most $rule['limit'] notes are visible (open or snoozed) per rule.
 *   Notes already visible keep their place while their condition lasts, so
 *   the list does not churn when scores wobble; new subjects fill free
 *   places, most severe and highest score first. A visible note pushed past
 *   the limit by more severe ones is "held": still true, out of sight, never
 *   called resolved. It returns quietly when a place frees up.
 * - Done and dismissed notes never take a place. When the condition of a
 *   Done note goes away the Watcher records it (verified resolved); if it
 *   comes back the note reopens.
 * - A snooze holds until its date even if the condition blinks off.
 * - Owner knowledge ($knowledge, confirmed rows): a covered finding becomes
 *   "explained" (protected routines are only annotated). It comes back when
 *   the explanation ends, or when the finding gets more serious than it was
 *   when the owner explained it.
 * - Every write is conditional on the status that was read, so an owner's
 *   click that lands during the pass is never overwritten.
 * - The journal keeps each event's own numbers (schema 141).
 *
 * @param list<array<string, mixed>> $hits
 * @param list<array<string, mixed>> $knowledge
 * @return array<string, int>
 */
function bakery_watcher_apply_hits(PDO $db, int $runId, array $rule, array $hits, array $knowledge = [], ?string $today = null): array
{
    $counts = ['new' => 0, 'changed' => 0, 'reopened' => 0, 'cleared' => 0, 'explained' => 0, 'shown' => 0];
    $memory = bakery_watcher_has_memory($db);
    $stmt = $db->prepare('SELECT * FROM watcher_notes WHERE rule_id = ?');
    $stmt->execute([$rule['id']]);
    $existing = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $existing[bakery_watcher_subject_key((string)$row['subject_key'])] = $row;
    }
    $today = $today ?? bakery_watcher_context()['params']['today'];
    $snoozeHolds = static function (array $note) use ($today): bool {
        return $note['snooze_until'] !== null && (string)$note['snooze_until'] > $today;
    };
    $isFeed = $rule['kind'] === 'activity';
    $version = (int)$rule['version'];
    $snap = static function (array $hit, string $json, ?string $prev = null) use ($version): array {
        return ['params_json' => $json, 'prev_params_json' => $prev, 'severity' => $hit['severity'], 'rule_version' => $version];
    };
    $explainer = static function (array $note) use ($knowledge, $rule, $today): ?array {
        if ($knowledge === [] || $rule['kind'] === 'activity') {
            return null;
        }
        return bakery_watcher_match_knowledge($knowledge, $note, $rule, $today);
    };

    // Rank: severity, then notes that are already visible, then score.
    foreach ($hits as $i => $hit) {
        $note = $existing[bakery_watcher_subject_key($hit['subject'])] ?? null;
        $hits[$i]['_visible'] = $note !== null && in_array((string)$note['status'], ['open', 'snoozed'], true) ? 1 : 0;
    }
    usort($hits, static function (array $a, array $b): int {
        return [$b['severity'], $b['_visible'], $b['score']] <=> [$a['severity'], $a['_visible'], $a['score']];
    });

    $present = [];
    $shown = 0;
    foreach ($hits as $hit) {
        $subject = $hit['subject'];
        $key = bakery_watcher_subject_key($subject);
        $json = (string)json_encode($hit['params'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $note = $existing[$key] ?? null;
        $probe = ['subject_key' => $subject, 'entities' => $hit['entities'] ?? null, 'evidence' => $hit['evidence'] ?? null];
        $k = $explainer($probe);
        $explain = $k !== null && empty($rule['protected']) && !bakery_watcher_knowledge_contradicted($k, $hit);
        if ($note === null) {
            if (!$explain && $shown >= $rule['limit']) {
                continue;
            }
            $present[$key] = true;
            $status = $explain ? 'explained' : 'open';
            if (!$explain) {
                $shown++;
            }
            if ($memory) {
                $db->prepare(
                    'INSERT INTO watcher_notes (rule_id, subject_key, domain, kind, severity, params_json, link, status,
                        first_seen_at, last_seen_at, changed_at, evidence, amount, pieces, act_by, entities, knowledge_id,
                        cleared_reason, rule_version)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW(), ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$rule['id'], $subject, $rule['domain'], $rule['kind'], $hit['severity'], $json, $hit['link'], $status,
                    $hit['evidence'] !== '' ? $hit['evidence'] : null, $hit['amount'], $hit['pieces'], $hit['act_by'],
                    $hit['entities'], $k !== null ? (int)$k['id'] : null, $explain ? 'explained' : null, $version]);
            } else {
                $db->prepare(
                    'INSERT INTO watcher_notes (rule_id, subject_key, domain, kind, severity, params_json, link, status,
                        first_seen_at, last_seen_at, changed_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, \'open\', NOW(), NOW(), NOW())'
                )->execute([$rule['id'], $subject, $rule['domain'], $rule['kind'], $hit['severity'], $json, $hit['link']]);
            }
            $noteId = (int)$db->lastInsertId();
            $counts[$explain ? 'explained' : 'new']++;
            bakery_watcher_journal($db, $runId, $rule['id'], $explain ? 'explained' : 'new', 1, 0, $noteId, $subject,
                $snap($hit, $json));
            continue;
        }
        $noteId = (int)$note['id'];
        $status = (string)$note['status'];
        $newStatus = $status;
        $outcome = null;
        $detail = $subject;
        if ($status === 'cleared' || $status === 'held') {
            $newStatus = $snoozeHolds($note) ? 'snoozed' : 'open';
            // A held note was true all along: it comes back without "reopened".
            $outcome = $status === 'cleared' && $newStatus === 'open' ? 'reopened' : null;
        } elseif ($status === 'done' && $note['cleared_at'] !== null) {
            // The owner fixed it, it went away, and now it is back.
            $newStatus = 'open';
            $outcome = 'reopened';
        } elseif ($status === 'snoozed' && !$snoozeHolds($note)) {
            // The snooze ran out while the finding is still true: back on the list,
            // but it did not "come back".
            $newStatus = 'open';
            $outcome = 'unsnoozed';
        } elseif ($status === 'explained' && !$explain) {
            $newStatus = 'open';
            $outcome = 'reopened';
            $detail = $k !== null ? 'evidence changed since the explanation' : 'explanation ended';
        }
        if ($explain && in_array($newStatus, ['open', 'snoozed'], true)) {
            $newStatus = 'explained';
            $outcome = $status === 'explained' ? null : 'explained';
        }
        $visible = in_array($newStatus, ['open', 'snoozed'], true);
        if ($visible && $shown >= $rule['limit']) {
            // Past the limit this pass: leave it out, so it is held below.
            continue;
        }
        $present[$key] = true;
        if ($visible) {
            $shown++;
        }
        $changed = $json !== (string)$note['params_json'] || (int)$note['severity'] !== $hit['severity'];
        $direction = $changed ? bakery_watcher_direction($note, $hit) : 'same';
        if ($outcome === null && $changed && in_array($status, ['open', 'snoozed'], true) && !$isFeed) {
            $outcome = 'changed';
            $detail = $direction;
        }
        $reopened = $outcome === 'reopened' ? 1 : 0;
        $memSet = $memory ? ', evidence = ?, amount = ?, pieces = ?, act_by = ?, entities = ?, rule_version = ?,
            knowledge_id = ?, cleared_reason = ?, reopen_count = reopen_count + ?, rev = rev + ?' : '';
        $memArgs = $memory ? [$hit['evidence'] !== '' ? $hit['evidence'] : null, $hit['amount'], $hit['pieces'], $hit['act_by'],
            $hit['entities'], $version, $k !== null ? (int)$k['id'] : ($newStatus === 'explained' ? $note['knowledge_id'] : null),
            $newStatus === 'explained' ? 'explained' : null, $reopened, $newStatus !== $status ? 1 : 0] : [];
        $update = $db->prepare(
            'UPDATE watcher_notes SET params_json = ?, severity = ?, link = ?, status = ?, last_seen_at = NOW(),
                seen_count = seen_count + 1, cleared_at = IF(? IN (\'open\', \'snoozed\', \'explained\'), NULL, cleared_at),
                changed_at = IF(?, NOW(), changed_at), domain = ?, kind = ?' . $memSet . '
             WHERE id = ? AND status = ?'
        );
        $update->execute(array_merge([$json, $hit['severity'], $hit['link'], $newStatus, $newStatus,
            ($outcome !== null || $newStatus !== $status) ? 1 : 0, $rule['domain'], $rule['kind']], $memArgs, [$noteId, $status]));
        if ($update->rowCount() === 0) {
            // A person changed this note during the pass: keep their status,
            // refresh only the numbers.
            $db->prepare(
                'UPDATE watcher_notes SET params_json = ?, severity = ?, link = ?, last_seen_at = NOW(),
                    seen_count = seen_count + 1 WHERE id = ?'
            )->execute([$json, $hit['severity'], $hit['link'], $noteId]);
            continue;
        }
        if ($outcome !== null) {
            if (isset($counts[$outcome])) {
                $counts[$outcome]++;
            }
            bakery_watcher_journal($db, $runId, $rule['id'], $outcome, 1, 0, $noteId, $detail,
                $snap($hit, $json, $outcome === 'changed' ? (string)$note['params_json'] : null));
        }
    }

    $hitKeys = [];
    foreach ($hits as $hit) {
        $hitKeys[bakery_watcher_subject_key($hit['subject'])] = true;
    }
    foreach ($existing as $key => $note) {
        if (isset($present[$key])) {
            continue;
        }
        $status = (string)$note['status'];
        $stillTrue = isset($hitKeys[$key]);
        if ($status === 'dismissed' || ($status === 'held' && $stillTrue)) {
            continue;
        }
        // Already recorded as gone: a cleared note, or a Done note the Watcher saw go.
        $recordedGone = $status === 'cleared' || ($status === 'done' && $note['cleared_at'] !== null);
        if ($stillTrue && $memory) {
            // Still true but past the limit: held, never called resolved. That
            // includes a resolved note that came back while the routine is full,
            // and an explained note whose explanation ended.
            if (!($recordedGone || $status === 'open' || $status === 'explained'
                || ($status === 'snoozed' && !$snoozeHolds($note)))) {
                continue;
            }
            $update = $db->prepare(
                "UPDATE watcher_notes SET status = 'held', cleared_reason = 'overflow', cleared_at = NULL, knowledge_id = NULL,
                    last_seen_at = NOW(), rev = rev + 1 WHERE id = ? AND status = ?"
            );
            $update->execute([(int)$note['id'], $status]);
            continue;
        }
        if ($recordedGone) {
            continue;
        }
        if ($stillTrue) {
            // Schema 140 fallback: past the limit is cleared, as before.
            $newStatus = 'cleared';
        } elseif ($status === 'snoozed' && $snoozeHolds($note)) {
            // A snooze that still holds stays snoozed and records, once, that the
            // condition went away.
            if ($note['cleared_at'] !== null) {
                continue;
            }
            $newStatus = 'snoozed';
        } else {
            // The condition went away. A Done note records that the Watcher saw it go.
            $newStatus = $status === 'done' ? 'done' : 'cleared';
        }
        $update = $db->prepare(
            'UPDATE watcher_notes SET status = ?, cleared_at = NOW(), changed_at = NOW()'
            . ($memory ? ', cleared_reason = \'gone\', rev = rev + 1' : '') . ' WHERE id = ? AND status = ?'
        );
        $update->execute([$newStatus, (int)$note['id'], $status]);
        if ($update->rowCount() === 0) {
            continue;
        }
        if ($newStatus === 'cleared' && $status !== 'held') {
            $counts['cleared']++;
            bakery_watcher_journal($db, $runId, $rule['id'], 'cleared', 0, 0, (int)$note['id'], (string)$note['subject_key'],
                ['params_json' => $note['params_json'], 'severity' => $note['severity'], 'rule_version' => $version]);
        } elseif ($status === 'done') {
            bakery_watcher_journal($db, $runId, $rule['id'], 'resolved', 0, 0, (int)$note['id'], (string)$note['subject_key'],
                ['params_json' => $note['params_json'], 'severity' => $note['severity'], 'rule_version' => $version]);
        }
    }
    $counts['shown'] = $shown;
    return $counts;
}

/**
 * Clear the open notes of rules that no longer exist (removed or renamed),
 * so the badges and lists never count findings nobody can update.
 *
 * @param list<string> $ruleIds
 */
function bakery_watcher_retire_removed_rules(PDO $db, int $runId, array $ruleIds): int
{
    if ($ruleIds === []) {
        return 0;
    }
    $in = implode(',', array_fill(0, count($ruleIds), '?'));
    $stmt = $db->prepare(
        "UPDATE watcher_notes SET status = 'cleared', cleared_at = NOW(), changed_at = NOW()
         WHERE status IN ('open', 'snoozed') AND rule_id NOT IN ($in)"
    );
    $stmt->execute(array_values($ruleIds));
    $n = $stmt->rowCount();
    if ($n > 0) {
        bakery_watcher_journal($db, $runId, 'system_retired_rules', 'cleared', $n, 0, null, $n . ' notes of removed routines');
    }
    return $n;
}

/**
 * The Watcher's own tuning: a routine an administrator keeps calling wrong
 * (and never useful) in the last 60 days goes quiet. muted = 2 marks an
 * automatic mute, which the Routines tab shows with its reason and the owner
 * can undo.
 *
 * - Only "wrong" counts (schema 141): "already known", "low priority",
 *   "expected", "duplicate" and "no longer relevant" are not evidence that
 *   the routine is broken.
 * - Only administrators' votes count: a manager quieting a routine would
 *   hide it from the owner too.
 * - Protected routines (safety checks) are never quieted automatically.
 * - Votes cast before the latest mute or unmute are spent.
 */
function bakery_watcher_learn_from_feedback(PDO $db, int $runId): void
{
    $protected = [];
    foreach (bakery_watcher_rules() as $id => $rule) {
        if (!empty($rule['protected'])) {
            $protected[$id] = true;
        }
    }
    if (bakery_watcher_has_memory($db)) {
        $stmt = $db->prepare(
            "SELECT f.rule_id, COUNT(DISTINCT CASE WHEN f.action = 'not_useful' AND f.reason = 'wrong' THEN f.note_id END) AS no_votes,
                    SUM(f.action = 'useful') AS yes_votes
             FROM watcher_feedback f
             LEFT JOIN watcher_rule_state s ON s.rule_id = f.rule_id
             WHERE f.created_at >= NOW() - INTERVAL 60 DAY AND f.user_role = 'administrator' AND COALESCE(s.muted, 0) = 0
               AND (s.muted_at IS NULL OR f.created_at > s.muted_at)
             GROUP BY f.rule_id
             HAVING no_votes >= ? AND yes_votes = 0"
        );
    } else {
        $stmt = $db->prepare(
            "SELECT n.rule_id, SUM(n.feedback = 'not_useful') AS no_votes, SUM(n.feedback = 'useful') AS yes_votes
             FROM watcher_notes n
             LEFT JOIN watcher_rule_state s ON s.rule_id = n.rule_id
             WHERE n.feedback_at >= NOW() - INTERVAL 60 DAY AND COALESCE(s.muted, 0) = 0
               -- Votes cast before the owner last muted or unmuted the rule are spent.
               AND (s.muted_at IS NULL OR n.feedback_at > s.muted_at)
             GROUP BY n.rule_id
             HAVING no_votes >= ? AND yes_votes = 0"
        );
    }
    $stmt->execute([BAKERY_WATCHER_AUTO_MUTE_NOT_USEFUL]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ruleId = (string)$row['rule_id'];
        if (isset($protected[$ruleId])) {
            continue;
        }
        $db->prepare('INSERT INTO watcher_rule_state (rule_id, muted, muted_at, muted_by_user_id) VALUES (?, 2, NOW(), NULL)
                      ON DUPLICATE KEY UPDATE muted = 2, muted_at = NOW(), muted_by_user_id = NULL')
            ->execute([$ruleId]);
        bakery_watcher_journal($db, $runId, $ruleId, 'muted', 0, 0, null,
            'auto: ' . (int)$row['no_votes'] . ' wrong, 0 useful in 60 days');
    }
}

function bakery_watcher_prune(PDO $db): void
{
    try {
        $db->exec("DELETE FROM watcher_journal WHERE outcome = 'checked' AND occurred_at < NOW() - INTERVAL 14 DAY LIMIT 5000");
        $db->exec('DELETE FROM watcher_journal WHERE occurred_at < NOW() - INTERVAL 90 DAY LIMIT 5000');
        $db->exec('DELETE FROM watcher_runs WHERE started_at < NOW() - INTERVAL 90 DAY LIMIT 5000');
        $db->exec("DELETE FROM watcher_notes WHERE status = 'cleared' AND kind = 'activity' AND cleared_at < NOW() - INTERVAL 14 DAY LIMIT 2000");
        $db->exec("DELETE FROM watcher_notes WHERE status = 'cleared' AND feedback IS NULL AND cleared_at < NOW() - INTERVAL 180 DAY LIMIT 2000");
    } catch (Throwable $e) {
        error_log('bakery watcher prune: ' . $e->getMessage());
    }
}

/* ---------------------------------------------------------------------
 * Owner feedback
 * ------------------------------------------------------------------- */

/**
 * Apply one person's action to a note (the schema 140 call). Returns false
 * for an unknown note or action.
 */
function bakery_watcher_note_action(PDO $db, int $noteId, string $action, int $userId, string $answer = ''): bool
{
    $input = $action === 'answer' ? ['answer' => $answer] : [];
    return bakery_watcher_note_act($db, $noteId, $action, $userId, $input)['ok'];
}

/**
 * Apply one person's action to a note.
 *
 * Actions: useful, useful_obs (right observation, weak suggestion), not_useful
 * (input reason: wrong | known | low | expected | timing | threshold |
 * duplicate | stale), done, snooze (input days: 1, 7 or 30), reopen, work
 * (input state: acknowledged | investigating | waiting | '' to clear), answer
 * (input choice, answer text, apply, until).
 *
 * With input rev (the rev the person saw), the action is refused with
 * error "conflict" when someone else acted on the note since; the current
 * note comes back so the screen can show what happened.
 *
 * "expected" reasons and answers record an owner explanation; it changes
 * what the Watcher does only when an administrator confirms it (input apply).
 *
 * @param array<string, mixed> $input
 * @return array{ok: bool, error?: string, note?: array<string, mixed>, knowledge_id?: int|null, status?: string}
 */
function bakery_watcher_note_act(PDO $db, int $noteId, string $action, int $userId, array $input = [], string $role = ''): array
{
    $memory = bakery_watcher_has_memory($db);
    $stmt = $db->prepare('SELECT * FROM watcher_notes WHERE id = ?');
    $stmt->execute([$noteId]);
    $note = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$note) {
        return ['ok' => false, 'error' => 'missing'];
    }
    $rule = bakery_watcher_rules()[(string)$note['rule_id']] ?? null;
    $isAdmin = $role === 'administrator';
    $set = [];
    $args = [];
    $reason = null;
    $feedbackAction = $action;
    $knowledge = null;
    switch ($action) {
        case 'useful':
        case 'useful_obs':
            $set[] = "feedback = 'useful'";
            break;
        case 'not_useful':
            $reason = (string)($input['reason'] ?? '');
            if ($memory && $reason !== '' && !in_array($reason, BAKERY_WATCHER_FEEDBACK_REASONS, true)) {
                // A typo or a forged reason changes nothing and never counts as a vote.
                return ['ok' => false, 'error' => 'invalid'];
            }
            if ($memory && $reason === '') {
                $reason = 'wrong'; // the schema 140 call, with no reason
            }
            if (!$memory) {
                $reason = null;
            }
            switch ($reason) {
                case 'known':
                    // Correct and already known: keep it, mark someone on it.
                    $set[] = "work_state = 'acknowledged'";
                    $set[] = 'work_by_user_id = ?';
                    $args[] = $userId ?: null;
                    $set[] = 'work_at = NOW()';
                    break;
                case 'low':
                    $set[] = "status = 'snoozed'";
                    $set[] = 'cleared_at = NULL';
                    $set[] = 'snooze_until = ?';
                    $args[] = bakery_watcher_day_offset(30);
                    break;
                case 'timing':
                    $set[] = "status = 'snoozed'";
                    $set[] = 'cleared_at = NULL';
                    $set[] = 'snooze_until = ?';
                    $args[] = bakery_watcher_day_offset(1);
                    break;
                case 'expected':
                    $knowledge = ['kind' => 'expected', 'note_text' => (string)($input['answer'] ?? '')];
                    $set[] = "feedback = 'not_useful'";
                    break;
                default:
                    // wrong, threshold, duplicate, stale, or no reason (schema 140)
                    $set[] = "feedback = 'not_useful'";
                    $set[] = "status = 'dismissed'";
            }
            break;
        case 'done':
            $set[] = "status = 'done'";
            $set[] = 'cleared_at = NULL';
            break;
        case 'snooze':
            $days = (int)($input['days'] ?? 7);
            $days = in_array($days, BAKERY_WATCHER_SNOOZE_DAYS, true) ? $days : 7;
            $set[] = "status = 'snoozed'";
            $set[] = 'cleared_at = NULL';
            $set[] = 'snooze_until = ?';
            $args[] = bakery_watcher_day_offset($days);
            break;
        case 'reopen':
            $set[] = "status = 'open'";
            $set[] = 'snooze_until = NULL';
            $set[] = 'cleared_at = NULL';
            if ($memory) {
                $set[] = 'cleared_reason = NULL';
            }
            break;
        case 'work':
            if (!$memory) {
                return ['ok' => false, 'error' => 'invalid'];
            }
            $state = (string)($input['state'] ?? '');
            if ($state !== '' && !in_array($state, BAKERY_WATCHER_WORK_STATES, true)) {
                return ['ok' => false, 'error' => 'invalid'];
            }
            $set[] = 'work_state = ?';
            $args[] = $state === '' ? null : $state;
            $set[] = 'work_by_user_id = ?';
            $args[] = $userId ?: null;
            $set[] = 'work_at = NOW()';
            $reason = $state === '' ? 'clear' : $state;
            break;
        case 'answer':
            $answer = trim((string)($input['answer'] ?? ''));
            $choice = (string)($input['choice'] ?? '');
            if ($choice !== '' && (!$memory || !in_array($choice, BAKERY_WATCHER_ANSWER_CHOICES, true))) {
                return ['ok' => false, 'error' => 'invalid'];
            }
            if ($answer === '' && $choice === '') {
                return ['ok' => false, 'error' => 'empty'];
            }
            if ($answer !== '') {
                $set[] = 'answer_text = ?';
                $args[] = function_exists('mb_substr') ? mb_substr($answer, 0, 1000) : substr($answer, 0, 1000);
            }
            $set[] = "feedback = COALESCE(feedback, 'useful')";
            if ($memory) {
                if ($choice !== '') {
                    $set[] = 'answer_choice = ?';
                    $args[] = $choice;
                }
                $set[] = 'answered_params_json = params_json';
                $reason = $choice !== '' ? $choice : 'text';
                switch ($choice) {
                    case 'expected':
                    case 'exception':
                        $knowledge = ['kind' => 'expected', 'note_text' => $answer];
                        break;
                    case 'outside':
                        $knowledge = ['kind' => $rule !== null && ($rule['group'] === 'payment_trail' || $rule['domain'] === 'money')
                            ? 'billed_outside' : 'expected', 'note_text' => $answer];
                        break;
                    case 'investigate':
                        $set[] = "work_state = 'investigating'";
                        $set[] = 'work_by_user_id = ?';
                        $args[] = $userId ?: null;
                        $set[] = 'work_at = NOW()';
                        break;
                    case 'need_info':
                        $set[] = "work_state = 'waiting'";
                        $set[] = 'work_by_user_id = ?';
                        $args[] = $userId ?: null;
                        $set[] = 'work_at = NOW()';
                        break;
                    case 'later':
                        $set[] = "status = 'snoozed'";
                        $set[] = 'cleared_at = NULL';
                        $set[] = 'snooze_until = ?';
                        $args[] = bakery_watcher_day_offset(7);
                        break;
                }
            }
            break;
        default:
            return ['ok' => false, 'error' => 'invalid'];
    }
    $set[] = 'feedback_by_user_id = ?';
    $args[] = $userId > 0 ? $userId : null;
    $set[] = 'feedback_at = NOW()';
    $where = 'id = ?';
    $whereArgs = [$noteId];
    if ($memory) {
        $set[] = 'rev = rev + 1';
        if (isset($input['rev']) && $input['rev'] !== '' && $input['rev'] !== null) {
            $where .= ' AND rev = ?';
            $whereArgs[] = (int)$input['rev'];
        }
    }
    $update = $db->prepare('UPDATE watcher_notes SET ' . implode(', ', $set) . ' WHERE ' . $where);
    $update->execute(array_merge($args, $whereArgs));
    if ($update->rowCount() === 0 && count($whereArgs) > 1) {
        $stmt->execute([$noteId]);
        return ['ok' => false, 'error' => 'conflict', 'note' => $stmt->fetch(PDO::FETCH_ASSOC) ?: $note];
    }
    $knowledgeId = null;
    if ($memory) {
        $db->prepare('INSERT INTO watcher_feedback (note_id, rule_id, subject_key, user_id, user_role, action, reason, scope)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$noteId, (string)$note['rule_id'], (string)$note['subject_key'], $userId ?: null,
                $role !== '' ? substr($role, 0, 24) : null, substr($feedbackAction, 0, 16), $reason, 'note']);
        if ($knowledge !== null && $rule !== null) {
            $apply = $isAdmin && !empty($input['apply']);
            $until = trim((string)($input['until'] ?? ''));
            $wanted = (string)($input['scope'] ?? '');
            if (($input['choice'] ?? '') === 'exception') {
                // "An exception this time": this finding only, for a short while.
                $wanted = 'subject';
                if ($until === '') {
                    $actBy = substr((string)($note['act_by'] ?? ''), 0, 10);
                    $until = $actBy !== '' && $actBy >= bakery_watcher_context()['params']['today'] ? $actBy : bakery_watcher_day_offset(7);
                }
            }
            $scope = bakery_watcher_default_scope($note, $knowledge['kind'], $wanted);
            // An answer covers the routine that asked, never a wider set the
            // person did not see.
            $knowledgeId = bakery_watcher_knowledge_propose($db, $knowledge + $scope + [
                'rule_id' => (string)$note['rule_id'],
                'valid_until' => $until,
                'source_note_id' => $noteId,
                'basis' => ['subject' => (string)$note['subject_key'], 'severity' => (int)$note['severity'],
                    'amount' => $note['amount'], 'pieces' => $note['pieces']],
            ], $userId, $apply);
        }
        $db->prepare('INSERT INTO watcher_journal (run_id, rule_id, outcome, hits, ms, note_id, detail, user_id)
                      VALUES (0, ?, ?, 0, 0, ?, ?, ?)')
            ->execute([(string)$note['rule_id'], 'person', $noteId,
                bakery_watcher_cut($action . ($reason !== null ? ':' . $reason : ''), 255), $userId ?: null]);
    }
    $stmt->execute([$noteId]);
    $after = $stmt->fetch(PDO::FETCH_ASSOC) ?: $note;
    return ['ok' => true, 'note' => $after, 'status' => (string)$after['status'], 'knowledge_id' => $knowledgeId];
}

/**
 * Which record an explanation should cover by default: the store or driver
 * the finding is about, or the finding itself.
 *
 * @return array{scope_type: string, scope_id: string}
 */
function bakery_watcher_default_scope(array $note, string $kind, string $wanted = ''): array
{
    $subject = ['scope_type' => 'subject', 'scope_id' => (string)$note['subject_key']];
    if ($wanted !== 'entity') {
        // Narrow by default: this finding only. Wider needs the person to ask.
        return $subject;
    }
    $allowed = bakery_watcher_knowledge_kinds()[$kind]['scopes'] ?? ['subject'];
    $entities = bakery_watcher_note_entities($note);
    foreach (['customer', 'driver', 'product', 'user'] as $type) {
        if (in_array($type, $allowed, true) && !empty($entities[$type]) && count($entities[$type]) === 1) {
            return ['scope_type' => $type, 'scope_id' => (string)$entities[$type][0]];
        }
    }
    return $subject;
}

/** Y-m-d, $days after today in bakery time. */
function bakery_watcher_day_offset(int $days): string
{
    $today = new DateTimeImmutable(bakery_watcher_context()['params']['today'], bakery_watcher_timezone());
    return $today->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

/**
 * Mute (1) or unmute (0) a rule by hand. A protected routine is a safety
 * check: muting it needs $confirmProtected.
 */
function bakery_watcher_rule_mute(PDO $db, string $ruleId, bool $mute, int $userId, bool $confirmProtected = false): bool
{
    $rule = bakery_watcher_rules()[$ruleId] ?? null;
    if ($rule === null) {
        return false;
    }
    if ($mute && !empty($rule['protected']) && !$confirmProtected) {
        return false;
    }
    $db->prepare(
        'INSERT INTO watcher_rule_state (rule_id, muted, muted_by_user_id, muted_at) VALUES (?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE muted = VALUES(muted), muted_by_user_id = VALUES(muted_by_user_id), muted_at = NOW()'
    )->execute([$ruleId, $mute ? 1 : 0, $userId > 0 ? $userId : null]);
    if (bakery_watcher_has_memory($db)) {
        $db->prepare('INSERT INTO watcher_journal (run_id, rule_id, outcome, hits, ms, note_id, detail, user_id)
                      VALUES (0, ?, ?, 0, 0, NULL, ?, ?)')
            ->execute([$ruleId, $mute ? 'muted' : 'unmuted', $mute ? 'by hand' : 'by hand', $userId ?: null]);
    }
    return true;
}

/* ---------------------------------------------------------------------
 * Reading for the screen and the export
 * ------------------------------------------------------------------- */

/**
 * The words for a note, from lang keys watcher.r.<rule>.title / why / do.
 *
 * @param array<string, mixed> $note
 * @return array{title: string, why: string, do: string, name: string}
 */
function bakery_watcher_note_text(array $note): array
{
    $params = json_decode((string)($note['params_json'] ?? ''), true);
    $params = is_array($params) ? $params : [];
    // Dates are stored as Y-m-d under keys ending in _day and written out in
    // the reader's language here.
    foreach ($params as $k => $v) {
        if (substr((string)$k, -4) === '_day' && is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)
            && function_exists('bakery_watcher_day')) {
            $params[$k] = bakery_watcher_day($v);
        }
    }
    // Fill longer names first, so :store never eats the start of :store_name.
    uksort($params, static fn($a, $b): int => strlen((string)$b) <=> strlen((string)$a));
    $prefix = 'watcher.r.' . (string)$note['rule_id'] . '.';
    // A note saved before its routine's wording gained a new :placeholder
    // shows a blank there, never the raw token, until the next pass refreshes it.
    $fill = static fn(string $text): string => (string)preg_replace('/(?<![\w:]):[a-z][a-z0-9_]*\b/', '', $text);
    return [
        'name' => bakery_t($prefix . 'name'),
        'title' => $fill(bakery_t($prefix . 'title', $params)),
        'why' => $fill(bakery_t($prefix . 'why', $params)),
        'do' => $fill(bakery_t($prefix . 'do', $params)),
    ];
}

/**
 * The one definition of what each list holds. The tab badges, the summary
 * numbers and the lists all use it, so a number never disagrees with the
 * list it opens.
 *
 * Views: now (live activity), ideas (open findings that are not questions),
 * urgent (the open findings marked urgent), questions (open questions with
 * no answer yet), answered, snoozed, waiting (someone is on it), explained
 * (covered by an owner explanation), done (handled, dismissed or gone).
 *
 * @return string SQL condition on alias n
 */
function bakery_watcher_view_sql(string $view, bool $memory): string
{
    $answered = $memory ? '(n.answer_text IS NOT NULL OR n.answer_choice IS NOT NULL)' : 'n.answer_text IS NOT NULL';
    switch ($view) {
        case 'now':
            return "n.kind = 'activity' AND n.status = 'open'";
        case 'urgent':
            return "n.kind NOT IN ('activity', 'question') AND n.status = 'open' AND n.severity = 3";
        case 'questions':
            return "n.kind = 'question' AND n.status = 'open' AND NOT $answered";
        case 'answered':
            return "n.kind = 'question' AND n.status = 'open' AND $answered";
        case 'snoozed':
            return "n.kind <> 'activity' AND n.status = 'snoozed'";
        case 'waiting':
            return $memory ? "n.kind <> 'activity' AND n.status = 'open' AND n.work_state IS NOT NULL" : '1 = 0';
        case 'explained':
            return "n.kind <> 'activity' AND n.status = 'explained'";
        case 'done':
            return "n.status IN ('done', 'dismissed', 'cleared') AND n.kind <> 'activity'";
        case 'all_open':
            return "n.kind <> 'activity' AND n.status = 'open'";
        default:
            return "n.kind NOT IN ('activity', 'question') AND n.status = 'open'";
    }
}

/**
 * Notes for one tab.
 *
 * Filters: domain, kind, evidence, group, severity (3 = urgent), entity
 * ("customer:12"), due (today | tomorrow | week), q (text search over the
 * rendered words, in the reader's language).
 *
 * @return list<array<string, mixed>>
 */
function bakery_watcher_load_notes(PDO $db, string $view, array $filters = [], int $limit = 200): array
{
    $memory = bakery_watcher_has_memory($db);
    $where = ['(' . bakery_watcher_view_sql($view, $memory) . ')'];
    $args = [];
    [$ruleIn, $ruleArgs] = bakery_watcher_rule_in_clause();
    $where[] = 'n.rule_id IN (' . $ruleIn . ')';
    $args = array_merge($args, $ruleArgs);
    if (!empty($filters['domain']) && in_array($filters['domain'], BAKERY_WATCHER_DOMAINS, true)) {
        $where[] = 'n.domain = ?';
        $args[] = $filters['domain'];
    }
    if (!empty($filters['kind']) && in_array($filters['kind'], BAKERY_WATCHER_KINDS, true)) {
        $where[] = 'n.kind = ?';
        $args[] = $filters['kind'];
    }
    if (!empty($filters['severity']) && in_array((int)$filters['severity'], [1, 2, 3], true)) {
        $where[] = 'n.severity = ?';
        $args[] = (int)$filters['severity'];
    }
    if ($memory && !empty($filters['evidence']) && in_array($filters['evidence'], BAKERY_WATCHER_EVIDENCE, true)) {
        $where[] = 'n.evidence = ?';
        $args[] = $filters['evidence'];
    }
    $due = $memory ? (string)($filters['due'] ?? '') : '';
    if ($due === 'week') {
        $where[] = 'n.act_by BETWEEN ? AND ?';
        $args[] = bakery_watcher_context()['params']['today'];
        $args[] = bakery_watcher_day_offset(7);
    } elseif (in_array($due, ['today', 'tomorrow', 'coming'], true)) {
        $where[] = 'n.act_by IS NOT NULL'; // the bucket itself is decided below, as the Briefing decides it
    }
    $order = $view === 'done' ? 'COALESCE(n.feedback_at, n.cleared_at, n.changed_at) DESC'
        : 'n.severity DESC, n.changed_at DESC';
    $sql = 'SELECT n.*, TIMESTAMPDIFF(MINUTE, n.first_seen_at, NOW()) AS age_min,
                TIMESTAMPDIFF(MINUTE, n.changed_at, NOW()) AS changed_min,
                TIMESTAMPDIFF(MINUTE, n.cleared_at, NOW()) AS cleared_min
            FROM watcher_notes n
            LEFT JOIN watcher_rule_state s ON s.rule_id = n.rule_id
            WHERE ' . implode(' AND ', $where) . ($view === 'done' ? '' : ' AND COALESCE(s.muted, 0) = 0') . '
            ORDER BY ' . $order . ' LIMIT ' . ($view === 'done' ? max(1, min(1000, $limit)) : 3000);
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    $rules = bakery_watcher_rules();
    $now = bakery_watcher_context()['now'];
    $entity = trim((string)($filters['entity'] ?? ''));
    $group = (string)($filters['group'] ?? '');
    $q = trim((string)($filters['q'] ?? ''));
    $q = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);
    $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // A store's findings include those about its orders, as the investigations count them.
    $orderCustomer = $entity !== '' && strpos($entity, 'customer:') === 0 ? bakery_watcher_order_customers($db, $fetched) : [];
    $rows = [];
    foreach ($fetched as $row) {
        $rule = $rules[(string)$row['rule_id']] ?? null;
        $row += bakery_watcher_note_text($row);
        $row['group'] = $rule['group'] ?? '';
        $row['window'] = $rule['window'] ?? 'anytime';
        $row['protected'] = !empty($rule['protected']);
        if (empty($row['evidence'])) {
            $row['evidence'] = $rule['evidence'] ?? '';
        }
        if ($group !== '' && $row['group'] !== $group) {
            continue;
        }
        if ($entity !== '' && preg_match('/^([a-z]+):(\S+)$/', $entity, $em)) {
            $ents = bakery_watcher_note_entities($row);
            foreach ($ents['order'] ?? [] as $oid) {
                if (isset($orderCustomer[(int)$oid])) {
                    $ents['customer'][] = $orderCustomer[(int)$oid];
                }
            }
            if (!in_array($em[2], $ents[$em[1]] ?? [], true)) {
                continue;
            }
        }
        if (in_array($due, ['today', 'tomorrow', 'coming'], true) && bakery_watcher_due_bucket($row) !== $due) {
            continue;
        }
        if ($q !== '') {
            $hay = $row['title'] . ' ' . $row['why'] . ' ' . $row['do'] . ' ' . $row['name'] . ' ' . (string)($row['answer_text'] ?? '');
            $hay = function_exists('mb_strtolower') ? mb_strtolower($hay, 'UTF-8') : strtolower($hay);
            if (strpos($hay, $q) === false) {
                continue;
            }
        }
        $p = bakery_watcher_priority($row, $rule, $now);
        $row['priority'] = $p['score'];
        $row['priority_reasons'] = $p['reasons'];
        $rows[] = $row;
    }
    if ($view !== 'done') {
        usort($rows, static fn(array $a, array $b): int => [$b['priority'], (int)$b['severity']] <=> [$a['priority'], (int)$a['severity']]);
    }
    return array_slice($rows, 0, $limit);
}

/**
 * "?, ?, ..." and the ids of the rules that exist now, so notes of a removed
 * rule never reach a list or a badge.
 *
 * @return array{0: string, 1: list<string>}
 */
function bakery_watcher_rule_in_clause(): array
{
    $ids = array_keys(bakery_watcher_rules());
    if ($ids === []) {
        return ["''", []];
    }
    return [implode(',', array_fill(0, count($ids), '?')), $ids];
}

/**
 * Counts for the tab badges and the summary numbers, from the same
 * definitions as the lists (bakery_watcher_view_sql).
 *
 * @return array<string, int>
 */
function bakery_watcher_counts(PDO $db): array
{
    $memory = bakery_watcher_has_memory($db);
    [$ruleIn, $ruleArgs] = bakery_watcher_rule_in_clause();
    $views = ['now' => 'now_count', 'ideas' => 'open_count', 'urgent' => 'urgent_count', 'questions' => 'question_count',
        'answered' => 'answered_count', 'snoozed' => 'snoozed_count', 'waiting' => 'waiting_count',
        'explained' => 'explained_count'];
    $select = [];
    foreach ($views as $view => $alias) {
        $select[] = 'SUM(CASE WHEN ' . bakery_watcher_view_sql($view, $memory) . ' THEN 1 ELSE 0 END) AS ' . $alias;
    }
    $stmt = $db->prepare(
        'SELECT ' . implode(', ', $select) . '
         FROM watcher_notes n
         LEFT JOIN watcher_rule_state s ON s.rule_id = n.rule_id
         WHERE COALESCE(s.muted, 0) = 0 AND n.rule_id IN (' . $ruleIn . ')'
    );
    $stmt->execute($ruleArgs);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $out = [];
    foreach ($views as $alias) {
        $out[$alias] = (int)($row[$alias] ?? 0);
    }
    return $out;
}

/**
 * Newest journal lines, joined to their notes. Each event shows the numbers
 * it had at the time (schema 141); older lines without a snapshot fall back
 * to the note's current numbers and say so (current_numbers = true).
 *
 * @return list<array<string, mixed>>
 */
function bakery_watcher_load_journal(PDO $db, int $limit = 150, bool $includeQuiet = false, int $sinceId = 0, ?int $noteId = null): array
{
    $memory = bakery_watcher_has_memory($db);
    // By default only what changed: a routine re-finding the same thing every
    // 5 minutes is not news. The toggle shows every check.
    $where = $includeQuiet ? '1 = 1' : "j.outcome <> 'checked'";
    if ($sinceId > 0) {
        $where .= ' AND j.id > ' . (int)$sinceId;
    }
    if ($noteId !== null) {
        $where .= ' AND j.note_id = ' . (int)$noteId;
    }
    $stmt = $db->query(
        'SELECT j.*, TIMESTAMPDIFF(MINUTE, j.occurred_at, NOW()) AS age_min, n.params_json AS note_params_json,
                n.status AS note_status, n.kind AS note_kind
         FROM watcher_journal j
         LEFT JOIN watcher_notes n ON n.id = j.note_id
         WHERE ' . $where . '
         ORDER BY j.id DESC LIMIT ' . max(1, min(500, $limit))
    );
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $own = $memory ? ($row['params_json'] ?? null) : null;
        $row['current_numbers'] = false;
        if ($row['note_id'] !== null && ($own !== null || $row['note_params_json'] !== null) && $row['outcome'] !== 'person') {
            if ($own === null) {
                $row['current_numbers'] = true;
            }
            $row += bakery_watcher_note_text(['rule_id' => $row['rule_id'], 'params_json' => $own ?? $row['note_params_json']]);
            if ($memory && $row['outcome'] === 'changed' && !empty($row['prev_params_json'])) {
                $row['before'] = bakery_watcher_note_text(['rule_id' => $row['rule_id'], 'params_json' => $row['prev_params_json']])['title'];
            }
        } else {
            $row['name'] = bakery_t('watcher.r.' . $row['rule_id'] . '.name');
            if ($row['note_id'] !== null && $row['note_params_json'] !== null) {
                $row['note_title'] = bakery_watcher_note_text(['rule_id' => $row['rule_id'], 'params_json' => $row['note_params_json']])['title'];
            }
        }
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Id of the newest journal line that changed a finding (not a routine check,
 * and not the live activity feeds, whose numbers move all day).
 */
function bakery_watcher_latest_event_id(PDO $db): int
{
    $feeds = [];
    foreach (bakery_watcher_rules() as $id => $rule) {
        if ($rule['kind'] === 'activity') {
            $feeds[] = $id;
        }
    }
    $sql = "SELECT COALESCE(MAX(id), 0) FROM watcher_journal
            WHERE outcome IN ('new', 'changed', 'reopened', 'cleared', 'muted', 'explained', 'resolved')";
    if ($feeds !== []) {
        $sql .= ' AND rule_id NOT IN (' . implode(',', array_fill(0, count($feeds), '?')) . ')';
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($feeds);
    return (int)$stmt->fetchColumn();
}

/** @return list<array<string, mixed>> recent passes */
function bakery_watcher_load_runs(PDO $db, int $limit = 30): array
{
    return $db->query(
        'SELECT r.*, TIMESTAMPDIFF(SECOND, r.started_at, NOW()) AS age_s FROM watcher_runs r ORDER BY r.id DESC LIMIT '
        . max(1, min(200, $limit))
    )->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * The scoreboard behind the Routines tab: every rule with its state and the
 * owner's verdicts.
 *
 * @return list<array<string, mixed>>
 */
function bakery_watcher_rule_board(PDO $db): array
{
    $memory = bakery_watcher_has_memory($db);
    $states = bakery_watcher_load_states($db);
    $votes = [];
    foreach ($db->query(
        "SELECT rule_id, COUNT(*) AS notes, SUM(status = 'open') AS open_notes, SUM(status = 'held') AS held_notes,
                SUM(feedback = 'useful') AS useful, SUM(feedback = 'not_useful') AS not_useful,
                SUM(status = 'done') AS done, SUM(answer_text IS NOT NULL" . ($memory ? ' OR answer_choice IS NOT NULL' : '') . ") AS answers
         FROM watcher_notes GROUP BY rule_id"
    )->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $votes[(string)$row['rule_id']] = $row;
    }
    $reasons = [];
    if ($memory) {
        foreach ($db->query(
            "SELECT rule_id, reason, COUNT(*) AS n FROM watcher_feedback
             WHERE action = 'not_useful' AND created_at >= NOW() - INTERVAL 60 DAY GROUP BY rule_id, reason"
        )->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $reasons[(string)$row['rule_id']][(string)($row['reason'] ?? 'wrong')] = (int)$row['n'];
        }
    }
    $health = bakery_watcher_health($db);
    $board = [];
    foreach (bakery_watcher_rules() as $id => $rule) {
        $state = $states[$id] ?? [];
        $v = $votes[$id] ?? [];
        $board[] = [
            'id' => $id,
            'name' => bakery_t('watcher.r.' . $id . '.name'),
            'domain' => $rule['domain'],
            'kind' => $rule['kind'],
            'cadence' => $rule['cadence'],
            'version' => $rule['version'],
            'evidence' => $rule['evidence'],
            'window' => $rule['window'],
            'group' => $rule['group'],
            'protected' => !empty($rule['protected']),
            'since' => (string)($rule['since'] ?? ''),
            'changed' => (string)($rule['changed'] ?? ''),
            'muted' => (int)($state['muted'] ?? 0),
            'runs' => (int)($state['runs'] ?? 0),
            'fires' => (int)($state['fires'] ?? 0),
            'errors' => (int)($state['errors'] ?? 0),
            'last_ms' => (int)($state['last_ms'] ?? 0),
            'last_hits' => (int)($state['last_hits'] ?? 0),
            'last_shown' => isset($state['last_shown']) ? (int)$state['last_shown'] : null,
            'last_error' => (string)($state['last_error'] ?? ''),
            'last_nodata' => (string)($state['last_nodata'] ?? ''),
            'last_age_s' => $state['_last_age_s'] ?? null,
            'health' => $health['rows'][$id]['state'] ?? 'never',
            'notes' => (int)($v['notes'] ?? 0),
            'open_notes' => (int)($v['open_notes'] ?? 0),
            'held_notes' => (int)($v['held_notes'] ?? 0),
            'useful' => (int)($v['useful'] ?? 0),
            'not_useful' => (int)($v['not_useful'] ?? 0),
            'reasons' => $reasons[$id] ?? [],
            'done' => (int)($v['done'] ?? 0),
            'answers' => (int)($v['answers'] ?? 0),
        ];
    }
    return $board;
}

/**
 * Everything the laptop self-review routine reads, as one array.
 *
 * By default the export is sanitized for review by an outside assistant:
 * subjects (ids only), counts, timings, votes with reasons, and only the
 * numeric and date params. Store and staff names, owner answers and owner
 * explanation text are left out. Pass $private = true (CLI --export-private)
 * for the full local copy; never paste that anywhere public.
 *
 * @return array<string, mixed>
 */
function bakery_watcher_export(PDO $db, int $days = 30, bool $private = false): array
{
    $days = max(1, min(180, $days));
    $memory = bakery_watcher_has_memory($db);
    $notes = $db->query(
        'SELECT * FROM watcher_notes
         WHERE last_seen_at >= NOW() - INTERVAL ' . $days . ' DAY OR feedback_at >= NOW() - INTERVAL ' . $days . ' DAY
         ORDER BY rule_id, severity DESC'
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($notes as &$note) {
        $params = json_decode((string)$note['params_json'], true);
        $params = is_array($params) ? $params : [];
        if (!$private) {
            $params = array_filter($params, static function ($v, $k): bool {
                return is_int($v) || is_float($v) || (is_string($v) && (substr((string)$k, -4) === '_day'
                    || preg_match('/^-?[\d,.$%]+$/', $v)));
            }, ARRAY_FILTER_USE_BOTH);
            $note['answered'] = !empty($note['answer_text']) || !empty($note['answer_choice'] ?? null);
            unset($note['answer_text'], $note['answered_params_json']);
        }
        $note['params'] = $params;
        unset($note['params_json']);
    }
    unset($note);
    $errors = $db->query(
        "SELECT rule_id, COUNT(*) AS n, MAX(detail) AS sample FROM watcher_journal
         WHERE outcome = 'error' AND occurred_at >= NOW() - INTERVAL " . $days . ' DAY GROUP BY rule_id'
    )->fetchAll(PDO::FETCH_ASSOC);
    $timingDays = min($days, 14); // routine checks are kept 14 days
    $slow = $db->query(
        "SELECT rule_id, ROUND(AVG(ms)) AS avg_ms, MAX(ms) AS max_ms, COUNT(*) AS checks FROM watcher_journal
         WHERE outcome = 'checked' AND occurred_at >= NOW() - INTERVAL " . $timingDays . " DAY GROUP BY rule_id ORDER BY avg_ms DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
    $board = bakery_watcher_rule_board($db);
    $health = array_diff_key(bakery_watcher_health($db), ['last_pass' => true]);
    if (!$private) {
        // Exception text can carry names or values: only its class leaves the laptop.
        $classify = static function (?string $text): ?string {
            if ($text === null || $text === '') {
                return $text;
            }
            foreach (['missing table', BAKERY_WATCHER_NODATA_PREFIX, 'SQLSTATE', 'max_execution_time', 'max_statement_time'] as $class) {
                if (stripos($text, $class) !== false) {
                    return $class;
                }
            }
            return 'error';
        };
        foreach ($errors as &$err) {
            $err['sample'] = $classify($err['sample']);
        }
        unset($err);
        foreach ($board as &$b) {
            $b['last_error'] = (string)$classify($b['last_error']);
            $b['last_nodata'] = (string)$classify($b['last_nodata']);
        }
        unset($b);
        foreach ($health['rows'] as &$hr) {
            $hr['error'] = $classify($hr['error']);
        }
        unset($hr);
    }
    $out = [
        'exported_at' => bakery_watcher_context()['now']->format(DATE_ATOM),
        'days' => $days,
        'sanitized' => !$private,
        'rules' => $board,
        'notes' => $notes,
        'errors' => $errors,
        'rule_timing' => $slow,
        'rule_timing_days' => $timingDays,
        'runs' => bakery_watcher_load_runs($db, 50),
        'health' => $health,
    ];
    if ($memory) {
        $out['feedback'] = $db->query(
            'SELECT rule_id, action, reason, user_role, COUNT(*) AS n FROM watcher_feedback
             WHERE created_at >= NOW() - INTERVAL ' . $days . ' DAY GROUP BY rule_id, action, reason, user_role'
        )->fetchAll(PDO::FETCH_ASSOC);
        $knowledge = bakery_watcher_load_knowledge($db);
        if (!$private) {
            foreach ($knowledge as &$k) {
                $k['has_text'] = !empty($k['note_text']);
                unset($k['note_text'], $k['basis_json']);
                if ($k['scope_type'] === 'subject') {
                    $k['scope_id'] = (string)preg_replace('/[^a-z0-9:_-]/i', '', (string)$k['scope_id']);
                }
            }
            unset($k);
        }
        $out['knowledge'] = $knowledge;
    }
    return $out;
}
