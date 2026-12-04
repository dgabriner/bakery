<?php
/**
 * In-page usage steps for the current signed-in session.
 * Named choices only. Free-typed text, quantities, credentials, and page
 * contents are dropped before anything is stored.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

function bakery_login_usage_choice_keys(): array
{
    return ['date', 'tab', 'view', 'filter', 'step', 'status'];
}

function bakery_login_usage_ready(PDO $db): bool
{
    return function_exists('table_exists') && table_exists($db, 'login_audit_actions');
}

function bakery_login_usage_ensure(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    if (function_exists('bakery_runtime_schema_ddl_allowed') && !bakery_runtime_schema_ddl_allowed()) {
        $done = true;
        return;
    }
    if (bakery_login_usage_ready($db)) {
        $done = true;
        return;
    }
    $path = dirname(__DIR__) . '/database/schema/117_login_audit_actions.sql';
    if (!is_readable($path)) {
        $done = true;
        return;
    }
    try {
        $sql = file_get_contents($path);
        if ($sql !== false && trim($sql) !== '') {
            $db->exec($sql);
        }
        if (function_exists('bakery_forget_table_exists')) {
            bakery_forget_table_exists('login_audit_actions');
        }
    } catch (Throwable $e) {
        error_log('Login usage schema error: ' . $e->getMessage());
    }
    $done = true;
}

function bakery_login_usage_page_key(string $path): string
{
    if (function_exists('bakery_login_history_page_key')) {
        $key = bakery_login_history_page_key($path);
    } else {
        $path = trim($path);
        $path = explode('#', $path, 2)[0];
        $path = explode('?', $path, 2)[0];
        $key = strtolower((string)preg_replace('/\.php$/i', '', basename($path)));
    }
    $key = strtolower(trim($key));
    return preg_match('/^[a-z][a-z0-9_]{0,79}$/', $key) ? $key : '';
}

function bakery_login_usage_sanitize_action(string $action): string
{
    $action = strtolower(trim($action));
    return preg_match('/^[a-z][a-z0-9_]{0,79}$/', $action) ? $action : '';
}

function bakery_login_usage_sanitize_outcome(string $outcome): string
{
    $outcome = strtolower(trim($outcome));
    return in_array($outcome, ['started', 'finished', 'backed_out', 'errored'], true) ? $outcome : '';
}

/**
 * @param mixed $raw
 * @return array<string,string>
 */
function bakery_login_usage_sanitize_choices($raw): array
{
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw)) {
        return [];
    }
    $clean = [];
    foreach (bakery_login_usage_choice_keys() as $key) {
        if (!array_key_exists($key, $raw) || !is_scalar($raw[$key])) {
            continue;
        }
        $value = trim((string)$raw[$key]);
        if ($key === 'date') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                $clean[$key] = $value;
            }
            continue;
        }
        $value = strtolower($value);
        if ($value === '' || preg_match('/^[0-9]+$/', $value)) {
            continue;
        }
        if (preg_match('/^[a-z0-9_-]{1,40}$/', $value)) {
            $clean[$key] = $value;
        }
    }
    return $clean;
}

/**
 * @return array{allowed:bool,remaining:int}
 */
function bakery_login_usage_rate_limit(int $maxPerMinute = 120): array
{
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        return ['allowed' => false, 'remaining' => 0];
    }
    $window = (int)floor(time() / 60);
    $bucket = $_SESSION['login_usage_rl'] ?? null;
    if (!is_array($bucket) || (int)($bucket['window'] ?? -1) !== $window) {
        $bucket = ['window' => $window, 'n' => 0];
    }
    $n = (int)($bucket['n'] ?? 0);
    if ($n >= $maxPerMinute) {
        $_SESSION['login_usage_rl'] = $bucket;
        return ['allowed' => false, 'remaining' => 0];
    }
    $bucket['n'] = $n + 1;
    $_SESSION['login_usage_rl'] = $bucket;
    return ['allowed' => true, 'remaining' => max(0, $maxPerMinute - $bucket['n'])];
}

function bakery_login_usage_prune(PDO $db): void
{
    static $done = false;
    if ($done || !bakery_login_usage_ready($db)) {
        return;
    }
    $done = true;
    try {
        $db->exec('DELETE FROM login_audit_actions WHERE occurred_at < DATE_SUB(NOW(), INTERVAL 90 DAY) LIMIT 500');
    } catch (Throwable $e) {
        error_log('Login usage prune error: ' . $e->getMessage());
    }
}

function bakery_login_usage_duration_from_start(PDO $db, int $auditId, string $action): ?int
{
    $stmt = $db->prepare(
        "SELECT occurred_at
         FROM login_audit_actions
         WHERE login_audit_id = ? AND action_key = ? AND outcome = 'started'
           AND occurred_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
         ORDER BY occurred_at DESC, id DESC
         LIMIT 1"
    );
    $stmt->execute([$auditId, $action]);
    $stamp = $stmt->fetchColumn();
    if (!$stamp) {
        return null;
    }
    $started = strtotime((string)$stamp);
    if ($started === false) {
        return null;
    }
    $ms = (int)round((microtime(true) - $started) * 1000);
    if ($ms < 0) {
        return 0;
    }
    return min(1800000, $ms);
}

/**
 * @param array<string,mixed> $choices
 */
function bakery_login_usage_record(
    PDO $db,
    int $auditId,
    string $pageKey,
    string $action,
    array $choices = [],
    string $outcome = 'started',
    ?int $durationMs = null,
    string $source = 'browser',
    int $secondsAgo = 0
): bool {
    try {
        if ($auditId <= 0) {
            return false;
        }
        bakery_login_usage_ensure($db);
        if (!bakery_login_usage_ready($db)) {
            return false;
        }
        $pageKey = bakery_login_usage_page_key($pageKey);
        $action = bakery_login_usage_sanitize_action($action);
        $outcome = bakery_login_usage_sanitize_outcome($outcome);
        $source = $source === 'server' ? 'server' : 'browser';
        if ($pageKey === '' || $action === '' || $outcome === '') {
            return false;
        }
        if ($source === 'browser' && empty(bakery_login_usage_rate_limit()['allowed'])) {
            return false;
        }
        $choices = bakery_login_usage_sanitize_choices($choices);
        if ($durationMs !== null) {
            $durationMs = max(0, min(1800000, $durationMs));
        }
        if ($outcome === 'finished' && $durationMs === null) {
            $durationMs = bakery_login_usage_duration_from_start($db, $auditId, $action);
        }
        // The tap time is counted back from the database clock, not PHP's:
        // the connection never sets a time zone, so a PHP date string would
        // land hours off whenever PHP and MariaDB zones differ.
        $secondsAgo = max(0, min(3600, $secondsAgo));
        bakery_login_usage_prune($db);
        $stmt = $db->prepare(
            'INSERT INTO login_audit_actions
             (login_audit_id, page_key, action_key, choices_json, outcome, duration_ms, source, occurred_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? SECOND))'
        );
        $stmt->execute([
            $auditId,
            $pageKey,
            $action,
            $choices ? json_encode($choices, JSON_UNESCAPED_UNICODE) : null,
            $outcome,
            $durationMs,
            $source,
            $secondsAgo,
        ]);
        return true;
    } catch (Throwable $e) {
        error_log('Login usage record error: ' . $e->getMessage());
        return false;
    }
}

/**
 * @param array<string,mixed> $choices
 */
function bakery_login_usage_record_current(
    PDO $db,
    string $action,
    array $choices = [],
    string $outcome = 'finished',
    ?int $durationMs = null
): bool {
    $auditId = function_exists('bakery_login_audit_current_id') ? bakery_login_audit_current_id() : 0;
    $page = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    return bakery_login_usage_record($db, $auditId, $page, $action, $choices, $outcome, $durationMs, 'server');
}

/**
 * @param array<string,mixed> $payload
 */
function bakery_login_usage_record_client(PDO $db, array $payload): bool
{
    $auditId = function_exists('bakery_login_audit_current_id') ? bakery_login_audit_current_id() : 0;
    if ($auditId <= 0) {
        return false;
    }
    try {
        $db->prepare(
            'UPDATE login_audit
             SET last_seen_at = NOW(), duration_seconds = TIMESTAMPDIFF(SECOND, login_at, NOW())
             WHERE id = ? AND outcome = \'success\' AND logout_at IS NULL'
        )->execute([$auditId]);
    } catch (Throwable $e) {
        error_log('Login usage touch error: ' . $e->getMessage());
    }
    $duration = null;
    if (isset($payload['duration_ms']) && $payload['duration_ms'] !== '' && is_scalar($payload['duration_ms'])) {
        $duration = (int)$payload['duration_ms'];
    }
    try {
        return bakery_login_usage_record(
            $db,
            $auditId,
            (string)($payload['page_path'] ?? ''),
            (string)($payload['action'] ?? ''),
            bakery_login_usage_sanitize_choices($payload['usage_choices'] ?? ($payload['choices'] ?? [])),
            (string)($payload['outcome'] ?? 'started'),
            $duration,
            'browser'
        );
    } catch (Throwable $e) {
        error_log('Login usage client error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Several usage steps in one beacon. The browser queues taps and sends them
 * together (every 10 seconds, at 10 steps, or when the page is hidden), so a
 * phone makes one request instead of one per tap. Each item carries "ago",
 * the milliseconds since the tap, so the stored time is the tap time.
 *
 * @param array<string,mixed> $payload
 * @return int steps stored
 */
function bakery_login_usage_record_batch(PDO $db, array $payload): int
{
    $auditId = function_exists('bakery_login_audit_current_id') ? bakery_login_audit_current_id() : 0;
    if ($auditId <= 0) {
        return 0;
    }
    $items = $payload['usage_batch'] ?? [];
    if (is_string($items)) {
        $decoded = json_decode($items, true);
        $items = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($items) || !$items) {
        return 0;
    }
    $items = array_slice(array_values($items), 0, 40);
    try {
        $db->prepare(
            'UPDATE login_audit
             SET last_seen_at = NOW(), duration_seconds = TIMESTAMPDIFF(SECOND, login_at, NOW())
             WHERE id = ? AND outcome = \'success\' AND logout_at IS NULL'
        )->execute([$auditId]);
    } catch (Throwable $e) {
        error_log('Login usage touch error: ' . $e->getMessage());
    }
    $defaultPage = (string)($payload['page_path'] ?? '');
    $stored = 0;
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $ago = isset($item['ago']) && is_numeric($item['ago']) ? (int)$item['ago'] : 0;
        $ago = max(0, min(3600000, $ago));
        $duration = isset($item['d']) && is_numeric($item['d']) ? (int)$item['d'] : null;
        $page = isset($item['p']) && is_scalar($item['p']) && (string)$item['p'] !== '' ? (string)$item['p'] : $defaultPage;
        $ok = bakery_login_usage_record(
            $db,
            $auditId,
            $page,
            is_scalar($item['a'] ?? null) ? (string)$item['a'] : '',
            bakery_login_usage_sanitize_choices($item['c'] ?? []),
            is_scalar($item['o'] ?? null) ? (string)$item['o'] : 'started',
            $duration,
            'browser',
            intdiv($ago, 1000)
        );
        if ($ok) {
            $stored++;
        }
    }
    return $stored;
}

/**
 * A finished operational write becomes a usage step. The summary, customer,
 * order, and metadata stay on the operational timeline.
 *
 * @param array<string,mixed> $options
 */
function bakery_login_usage_mirror_operational(PDO $db, string $eventType, array $options = []): void
{
    $choices = [];
    if (!empty($options['operational_date']) && is_scalar($options['operational_date'])) {
        $choices['date'] = (string)$options['operational_date'];
    }
    bakery_login_usage_record_current($db, $eventType, $choices, 'finished');
}

/**
 * @param array<string,string> $choices
 */
function bakery_login_usage_choice_summary(array $choices): string
{
    $parts = [];
    foreach (bakery_login_usage_choice_keys() as $key) {
        if (!empty($choices[$key])) {
            $parts[] = (string)$choices[$key];
        }
    }
    return implode(', ', $parts);
}

/**
 * @param array<string,string> $choices
 */
function bakery_login_usage_page_step_label(string $pageKey, array $choices): string
{
    $label = function_exists('bakery_login_history_page_label')
        ? bakery_login_history_page_label($pageKey)
        : $pageKey;
    $extra = bakery_login_usage_choice_summary($choices);
    return $extra === '' ? $label : $label . ' (' . $extra . ')';
}

function bakery_login_usage_action_step_label(string $action, string $outcome, array $choices): string
{
    $name = function_exists('bakery_login_history_event_type_label')
        ? bakery_login_history_event_type_label($action)
        : $action;
    $outcomeKey = 'login_history.usage_outcome.' . $outcome;
    $outcomeLabel = function_exists('bakery_login_history_translate')
        ? bakery_login_history_translate($outcomeKey, $outcome)
        : $outcome;
    $text = $name . ', ' . $outcomeLabel;
    $extra = bakery_login_usage_choice_summary($choices);
    if ($extra !== '') {
        $text .= ' (' . $extra . ')';
    }
    return $text;
}

/**
 * @param list<string> $labels
 * @return list<string>
 */
function bakery_login_usage_collapse_labels(array $labels): array
{
    $out = [];
    foreach ($labels as $label) {
        $label = trim((string)$label);
        if ($label === '') {
            continue;
        }
        $last = count($out) - 1;
        if ($last >= 0 && strpos($out[$last], $label . ' ×') === 0) {
            $count = 1;
            if (preg_match('/ ×(\d+)$/', $out[$last], $match)) {
                $count = (int)$match[1];
            }
            $out[$last] = $label . ' ×' . ($count + 1);
            continue;
        }
        if ($last >= 0 && $out[$last] === $label) {
            $out[$last] = $label . ' ×2';
            continue;
        }
        $out[] = $label;
    }
    return $out;
}
