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
const BAKERY_WATCHER_STATUSES = ['open', 'done', 'dismissed', 'snoozed', 'cleared'];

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
        $hits[bakery_watcher_subject_key($subject)] = [
            'subject' => $subject,
            'params' => $params,
            'severity' => max(1, min(3, (int)($hit['severity'] ?? $rule['severity']))),
            'link' => $link === '' ? null : bakery_watcher_cut($link, 255),
            'score' => (float)($hit['score'] ?? 0),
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

    $db->prepare('INSERT INTO watcher_runs (trigger_kind) VALUES (?)')->execute([substr($trigger, 0, 12)]);
    $runId = (int)$db->lastInsertId();
    $summary['ran'] = true;
    $summary['run_id'] = $runId;
    $summary['cleared'] += bakery_watcher_retire_removed_rules($db, $runId, array_keys($rules));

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
            $changes = bakery_watcher_apply_hits($db, $runId, $rule, $hits);
            bakery_watcher_journal($db, $runId, $id, 'checked', count($hits), $ms, null,
                bakery_watcher_check_detail(count($hits), $changes));
            bakery_watcher_save_state($db, $rule, $ms, count($hits), null);
            $summary['new'] += $changes['new'];
            $summary['changed'] += $changes['changed'];
            $summary['reopened'] += $changes['reopened'];
            $summary['cleared'] += $changes['cleared'];
            $summary['rules_run']++;
        } catch (Throwable $e) {
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $message = bakery_watcher_cut((string)preg_replace('/\s+/', ' ', $e->getMessage()), 240);
            error_log('bakery watcher rule ' . $id . ': ' . $e->getMessage());
            try {
                bakery_watcher_journal($db, $runId, $id, 'error', 0, $ms, null, $message);
                bakery_watcher_save_state($db, $rule, $ms, 0, $message);
            } catch (Throwable $logError) {
                error_log('bakery watcher journal: ' . $logError->getMessage());
            }
            $summary['errors']++;
        }
    }

    $summary['ms'] = (int)round((microtime(true) - $start) * 1000);
    $db->prepare(
        'UPDATE watcher_runs SET finished_at = NOW(), rules_run = ?, rules_skipped = ?, notes_new = ?,
            notes_changed = ?, notes_reopened = ?, notes_cleared = ?, errors = ?, total_ms = ? WHERE id = ?'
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

function bakery_watcher_journal(PDO $db, int $runId, string $ruleId, string $outcome, int $hits, int $ms, ?int $noteId, ?string $detail): void
{
    $db->prepare(
        'INSERT INTO watcher_journal (run_id, rule_id, outcome, hits, ms, note_id, detail) VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$runId, substr($ruleId, 0, 64), substr($outcome, 0, 10), $hits, $ms, $noteId,
        $detail === null ? null : bakery_watcher_cut($detail, 255)]);
}

function bakery_watcher_save_state(PDO $db, array $rule, int $ms, int $hits, ?string $error): void
{
    $fired = $hits > 0 ? 1 : 0;
    $errored = $error !== null && strpos($error, 'missing table') !== 0 ? 1 : 0;
    $update = $db->prepare(
        'UPDATE watcher_rule_state SET rule_version = ?, last_run_at = NOW(), last_ms = ?, last_hits = ?,
            last_error = ?, runs = runs + 1, fires = fires + ?, errors = errors + ? WHERE rule_id = ?'
    );
    $update->execute([$rule['version'], $ms, $hits, $error, $fired, $errored, $rule['id']]);
    if ($update->rowCount() === 0) {
        try {
            $db->prepare(
                'INSERT INTO watcher_rule_state (rule_id, rule_version, last_run_at, last_ms, last_hits, last_error, runs, fires, errors)
                 VALUES (?, ?, NOW(), ?, ?, ?, 1, ?, ?)'
            )->execute([$rule['id'], $rule['version'], $ms, $hits, $error, $fired, $errored]);
        } catch (PDOException $e) {
            // A row with the same values already exists (rowCount 0 on no change).
        }
    }
}

/**
 * Merge one rule's hits into its notes. Returns counts of new, changed,
 * reopened and cleared notes.
 *
 * - At most $rule['limit'] notes are visible (open or snoozed) per rule.
 *   Notes already visible keep their place while their condition lasts, so
 *   the list does not churn when scores wobble; new subjects fill free
 *   places, most severe and highest score first. A visible note pushed below
 *   the limit by more severe ones is cleared ("below limit").
 * - Done and dismissed notes never take a place.
 * - A snooze holds until its date even if the condition blinks off.
 * - Every write is conditional on the status that was read, so an owner's
 *   click that lands during the pass is never overwritten.
 *
 * @param list<array<string, mixed>> $hits
 * @return array<string, int>
 */
function bakery_watcher_apply_hits(PDO $db, int $runId, array $rule, array $hits): array
{
    $counts = ['new' => 0, 'changed' => 0, 'reopened' => 0, 'cleared' => 0];
    $stmt = $db->prepare(
        'SELECT id, subject_key, status, params_json, severity, cleared_at, snooze_until
         FROM watcher_notes WHERE rule_id = ?'
    );
    $stmt->execute([$rule['id']]);
    $existing = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $existing[bakery_watcher_subject_key((string)$row['subject_key'])] = $row;
    }
    $today = bakery_watcher_context()['params']['today'];
    $snoozeHolds = static function (array $note) use ($today): bool {
        return $note['snooze_until'] !== null && (string)$note['snooze_until'] > $today;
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
        $json = json_encode($hit['params'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $note = $existing[$key] ?? null;
        if ($note === null) {
            if ($shown >= $rule['limit']) {
                continue;
            }
            $present[$key] = true;
            $shown++;
            $db->prepare(
                'INSERT INTO watcher_notes (rule_id, subject_key, domain, kind, severity, params_json, link, status,
                    first_seen_at, last_seen_at, changed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, \'open\', NOW(), NOW(), NOW())'
            )->execute([$rule['id'], $subject, $rule['domain'], $rule['kind'], $hit['severity'], $json, $hit['link']]);
            $noteId = (int)$db->lastInsertId();
            $counts['new']++;
            bakery_watcher_journal($db, $runId, $rule['id'], 'new', 1, 0, $noteId, $subject);
            continue;
        }
        $noteId = (int)$note['id'];
        $status = (string)$note['status'];
        $newStatus = $status;
        $outcome = null;
        if ($status === 'cleared') {
            $newStatus = $snoozeHolds($note) ? 'snoozed' : 'open';
            $outcome = $newStatus === 'open' ? 'reopened' : null;
        } elseif ($status === 'done' && $note['cleared_at'] !== null) {
            // The owner fixed it, it went away, and now it is back.
            $newStatus = 'open';
            $outcome = 'reopened';
        } elseif ($status === 'snoozed' && !$snoozeHolds($note)) {
            $newStatus = 'open';
            $outcome = 'reopened';
        }
        $visible = in_array($newStatus, ['open', 'snoozed'], true);
        if ($visible && $shown >= $rule['limit']) {
            // Below the limit this pass: leave it out, so it clears below if open.
            continue;
        }
        $present[$key] = true;
        if ($visible) {
            $shown++;
        }
        $changed = $json !== (string)$note['params_json'] || (int)$note['severity'] !== $hit['severity'];
        if ($outcome === null && $changed && in_array($status, ['open', 'snoozed'], true)) {
            $outcome = 'changed';
        }
        $update = $db->prepare(
            'UPDATE watcher_notes SET params_json = ?, severity = ?, link = ?, status = ?, last_seen_at = NOW(),
                seen_count = seen_count + 1, cleared_at = IF(? IN (\'open\', \'snoozed\'), NULL, cleared_at),
                changed_at = IF(?, NOW(), changed_at), domain = ?, kind = ?
             WHERE id = ? AND status = ?'
        );
        $update->execute([$json, $hit['severity'], $hit['link'], $newStatus, $newStatus,
            $outcome !== null ? 1 : 0, $rule['domain'], $rule['kind'], $noteId, $status]);
        if ($update->rowCount() === 0) {
            // The owner changed this note during the pass: keep their status,
            // refresh only the numbers.
            $db->prepare(
                'UPDATE watcher_notes SET params_json = ?, severity = ?, link = ?, last_seen_at = NOW(),
                    seen_count = seen_count + 1 WHERE id = ?'
            )->execute([$json, $hit['severity'], $hit['link'], $noteId]);
            continue;
        }
        if ($outcome !== null) {
            $counts[$outcome]++;
            bakery_watcher_journal($db, $runId, $rule['id'], $outcome, 1, 0, $noteId, $subject);
        }
    }

    $hitKeys = [];
    foreach ($hits as $hit) {
        $hitKeys[bakery_watcher_subject_key($hit['subject'])] = true;
    }
    foreach ($existing as $key => $note) {
        if (isset($present[$key]) || $note['cleared_at'] !== null) {
            continue;
        }
        $status = (string)$note['status'];
        if ($status === 'cleared') {
            continue;
        }
        // A snooze that still holds stays snoozed; it only records that the
        // condition went away.
        $newStatus = ($status === 'open' || ($status === 'snoozed' && !$snoozeHolds($note))) ? 'cleared' : $status;
        $update = $db->prepare(
            'UPDATE watcher_notes SET status = ?, cleared_at = NOW(), changed_at = NOW() WHERE id = ? AND status = ?'
        );
        $update->execute([$newStatus, (int)$note['id'], $status]);
        if ($update->rowCount() === 0) {
            continue;
        }
        if ($newStatus === 'cleared') {
            $counts['cleared']++;
            bakery_watcher_journal($db, $runId, $rule['id'], 'cleared', 0, 0, (int)$note['id'],
                (string)$note['subject_key'] . (isset($hitKeys[$key]) ? ' (below limit)' : ''));
        }
    }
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
 * The Watcher's own tuning: a rule the owner keeps calling "not useful" (and
 * never "useful") in the last 60 days goes quiet. muted = 2 marks an
 * automatic mute, which the Routines tab shows and the owner can undo.
 */
function bakery_watcher_learn_from_feedback(PDO $db, int $runId): void
{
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
    $stmt->execute([BAKERY_WATCHER_AUTO_MUTE_NOT_USEFUL]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ruleId = (string)$row['rule_id'];
        $db->prepare('UPDATE watcher_rule_state SET muted = 2, muted_at = NOW(), muted_by_user_id = NULL WHERE rule_id = ?')
            ->execute([$ruleId]);
        bakery_watcher_journal($db, $runId, $ruleId, 'muted', 0, 0, null,
            'auto: ' . (int)$row['no_votes'] . ' not useful, 0 useful in 60 days');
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
 * Apply one owner action to a note. Returns false for an unknown note or
 * action.
 */
function bakery_watcher_note_action(PDO $db, int $noteId, string $action, int $userId, string $answer = ''): bool
{
    $note = $db->prepare('SELECT id, status FROM watcher_notes WHERE id = ?');
    $note->execute([$noteId]);
    if (!$note->fetch(PDO::FETCH_ASSOC)) {
        return false;
    }
    $set = [];
    $args = [];
    switch ($action) {
        case 'useful':
            $set[] = "feedback = 'useful'";
            break;
        case 'not_useful':
            $set[] = "feedback = 'not_useful'";
            $set[] = "status = 'dismissed'";
            break;
        case 'done':
            $set[] = "status = 'done'";
            $set[] = 'cleared_at = NULL';
            break;
        case 'snooze':
            $set[] = "status = 'snoozed'";
            $set[] = 'snooze_until = ?';
            $args[] = bakery_watcher_context()['params']['d7ahead'];
            break;
        case 'reopen':
            $set[] = "status = 'open'";
            $set[] = 'snooze_until = NULL';
            $set[] = 'cleared_at = NULL';
            break;
        case 'answer':
            $answer = trim($answer);
            if ($answer === '') {
                return false;
            }
            $set[] = 'answer_text = ?';
            $args[] = function_exists('mb_substr') ? mb_substr($answer, 0, 1000) : substr($answer, 0, 1000);
            $set[] = "feedback = COALESCE(feedback, 'useful')";
            break;
        default:
            return false;
    }
    $set[] = 'feedback_by_user_id = ?';
    $args[] = $userId > 0 ? $userId : null;
    $set[] = 'feedback_at = NOW()';
    $args[] = $noteId;
    $db->prepare('UPDATE watcher_notes SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($args);
    return true;
}

/** Mute (1) or unmute (0) a rule by hand. */
function bakery_watcher_rule_mute(PDO $db, string $ruleId, bool $mute, int $userId): bool
{
    if (!isset(bakery_watcher_rules()[$ruleId])) {
        return false;
    }
    $db->prepare(
        'INSERT INTO watcher_rule_state (rule_id, muted, muted_by_user_id, muted_at) VALUES (?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE muted = VALUES(muted), muted_by_user_id = VALUES(muted_by_user_id), muted_at = NOW()'
    )->execute([$ruleId, $mute ? 1 : 0, $userId > 0 ? $userId : null]);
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
 * Notes for one tab.
 *
 * @return list<array<string, mixed>>
 */
function bakery_watcher_load_notes(PDO $db, string $view, array $filters = [], int $limit = 200): array
{
    $where = [];
    $args = [];
    switch ($view) {
        case 'now':
            $where[] = "(n.kind = 'activity' AND n.status = 'open')";
            break;
        case 'questions':
            $where[] = "n.kind = 'question' AND n.status IN ('open', 'snoozed')";
            break;
        case 'done':
            $where[] = "n.status IN ('done', 'dismissed', 'cleared') AND n.kind <> 'activity'";
            break;
        default:
            $where[] = "n.kind NOT IN ('activity', 'question') AND n.status = 'open'";
    }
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
    $order = $view === 'done' ? 'COALESCE(n.feedback_at, n.cleared_at, n.changed_at) DESC'
        : 'n.severity DESC, n.changed_at DESC';
    $sql = 'SELECT n.*, TIMESTAMPDIFF(MINUTE, n.first_seen_at, NOW()) AS age_min,
                TIMESTAMPDIFF(MINUTE, n.changed_at, NOW()) AS changed_min
            FROM watcher_notes n
            LEFT JOIN watcher_rule_state s ON s.rule_id = n.rule_id
            WHERE ' . implode(' AND ', $where) . ($view === 'done' ? '' : ' AND COALESCE(s.muted, 0) = 0') . '
            ORDER BY ' . $order . ' LIMIT ' . max(1, min(500, $limit));
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[] = $row + bakery_watcher_note_text($row);
    }
    return $rows;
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

/** Counts for the tab badges. @return array<string, int> */
function bakery_watcher_counts(PDO $db): array
{
    [$ruleIn, $ruleArgs] = bakery_watcher_rule_in_clause();
    $stmt = $db->prepare(
        "SELECT
            SUM(n.kind = 'activity' AND n.status = 'open') AS now_count,
            SUM(n.kind NOT IN ('activity', 'question') AND n.status = 'open') AS open_count,
            SUM(n.kind NOT IN ('activity', 'question') AND n.status = 'open' AND n.severity = 3) AS urgent_count,
            SUM(n.kind = 'question' AND n.status IN ('open', 'snoozed') AND n.answer_text IS NULL) AS question_count
         FROM watcher_notes n
         LEFT JOIN watcher_rule_state s ON s.rule_id = n.rule_id
         WHERE COALESCE(s.muted, 0) = 0 AND n.rule_id IN (" . $ruleIn . ')'
    );
    $stmt->execute($ruleArgs);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return array_map('intval', $row + ['now_count' => 0, 'open_count' => 0, 'urgent_count' => 0, 'question_count' => 0]);
}

/** @return list<array<string, mixed>> newest journal lines, joined to their notes */
function bakery_watcher_load_journal(PDO $db, int $limit = 150, bool $includeQuiet = false, int $sinceId = 0): array
{
    // By default only what changed: a routine re-finding the same thing every
    // 5 minutes is not news. The toggle shows every check.
    $where = $includeQuiet ? '1 = 1' : "j.outcome <> 'checked'";
    if ($sinceId > 0) {
        $where .= ' AND j.id > ' . (int)$sinceId;
    }
    $stmt = $db->query(
        'SELECT j.*, TIMESTAMPDIFF(MINUTE, j.occurred_at, NOW()) AS age_min, n.params_json, n.status AS note_status
         FROM watcher_journal j
         LEFT JOIN watcher_notes n ON n.id = j.note_id
         WHERE ' . $where . '
         ORDER BY j.id DESC LIMIT ' . max(1, min(500, $limit))
    );
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['note_id'] !== null && $row['params_json'] !== null) {
            $row += bakery_watcher_note_text(['rule_id' => $row['rule_id'], 'params_json' => $row['params_json']]);
        } else {
            $row['name'] = bakery_t('watcher.r.' . $row['rule_id'] . '.name');
        }
        $rows[] = $row;
    }
    return $rows;
}

/** Id of the newest journal line that changed something (not a routine check). */
function bakery_watcher_latest_event_id(PDO $db): int
{
    return (int)$db->query(
        "SELECT COALESCE(MAX(id), 0) FROM watcher_journal WHERE outcome IN ('new', 'changed', 'reopened', 'cleared', 'muted')"
    )->fetchColumn();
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
    $states = bakery_watcher_load_states($db);
    $votes = [];
    foreach ($db->query(
        "SELECT rule_id, COUNT(*) AS notes, SUM(status = 'open') AS open_notes,
                SUM(feedback = 'useful') AS useful, SUM(feedback = 'not_useful') AS not_useful,
                SUM(status = 'done') AS done, SUM(answer_text IS NOT NULL) AS answers
         FROM watcher_notes GROUP BY rule_id"
    )->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $votes[(string)$row['rule_id']] = $row;
    }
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
            'since' => (string)($rule['since'] ?? ''),
            'changed' => (string)($rule['changed'] ?? ''),
            'muted' => (int)($state['muted'] ?? 0),
            'runs' => (int)($state['runs'] ?? 0),
            'fires' => (int)($state['fires'] ?? 0),
            'errors' => (int)($state['errors'] ?? 0),
            'last_ms' => (int)($state['last_ms'] ?? 0),
            'last_hits' => (int)($state['last_hits'] ?? 0),
            'last_error' => (string)($state['last_error'] ?? ''),
            'last_age_s' => $state['_last_age_s'] ?? null,
            'notes' => (int)($v['notes'] ?? 0),
            'open_notes' => (int)($v['open_notes'] ?? 0),
            'useful' => (int)($v['useful'] ?? 0),
            'not_useful' => (int)($v['not_useful'] ?? 0),
            'done' => (int)($v['done'] ?? 0),
            'answers' => (int)($v['answers'] ?? 0),
        ];
    }
    return $board;
}

/**
 * Everything the laptop self-review routine reads, as one array: rules with
 * their scores, notes with their numbers, the owner's answers, and the
 * recent passes. LOCAL USE ONLY: params can hold store names and staff first
 * names, and answers are the owner's own words. Never paste an export into
 * the public repository, an issue or a PR; summarize with rule ids and counts.
 *
 * @return array<string, mixed>
 */
function bakery_watcher_export(PDO $db, int $days = 30): array
{
    $days = max(1, min(180, $days));
    $notes = $db->query(
        'SELECT id, rule_id, subject_key, domain, kind, severity, params_json, status, first_seen_at, last_seen_at,
                cleared_at, seen_count, feedback, answer_text, feedback_at
         FROM watcher_notes
         WHERE last_seen_at >= NOW() - INTERVAL ' . $days . ' DAY OR feedback_at >= NOW() - INTERVAL ' . $days . ' DAY
         ORDER BY rule_id, severity DESC'
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($notes as &$note) {
        $note['params'] = json_decode((string)$note['params_json'], true);
        unset($note['params_json']);
    }
    unset($note);
    $errors = $db->query(
        "SELECT rule_id, COUNT(*) AS n, MAX(detail) AS sample FROM watcher_journal
         WHERE outcome = 'error' AND occurred_at >= NOW() - INTERVAL " . $days . ' DAY GROUP BY rule_id'
    )->fetchAll(PDO::FETCH_ASSOC);
    $slow = $db->query(
        "SELECT rule_id, ROUND(AVG(ms)) AS avg_ms, MAX(ms) AS max_ms, COUNT(*) AS checks FROM watcher_journal
         WHERE outcome = 'checked' AND occurred_at >= NOW() - INTERVAL 14 DAY GROUP BY rule_id ORDER BY avg_ms DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
    return [
        'exported_at' => bakery_watcher_context()['now']->format(DATE_ATOM),
        'days' => $days,
        'rules' => bakery_watcher_rule_board($db),
        'notes' => $notes,
        'errors' => $errors,
        'rule_timing' => $slow,
        'runs' => bakery_watcher_load_runs($db, 50),
    ];
}
