<?php
/**
 * Bakery Watcher screen (claims #304, #306). Administrators and managers.
 *
 * Tabs: Briefing (the 15 to 30 second read), Findings, Questions (an inbox),
 * Learned (owner explanations), Reasoning, Routines and Done. The engine is
 * includes/bakery_watcher.php and includes/bakery_watcher_memory.php; this
 * page only reads their API and posts people's actions back through it.
 *
 * - Every number links to a list built from the same definition, so a number
 *   never disagrees with the list it opens.
 * - A plain GET closes the PHP session before its pass, so the pass never
 *   holds this person's other tabs.
 * - The 60 s poll (view=poll, request-log view watcher:poll) updates the
 *   badges and offers a refresh link. It never reloads a page with a draft.
 * - Actions post in place with the card's rev. A conflict shows who changed
 *   the finding and its current state; typed text is kept in localStorage
 *   until it is saved.
 */
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/ui.php';
require_once __DIR__ . '/includes/bakery_watcher.php';

bakery_require_role(bakery_watcher_roles());
$watcherUser = bakery_current_user() ?? [];
$watcherUserId = (int)($watcherUser['id'] ?? 0);
$watcherRole = (string)($watcherUser['role_slug'] ?? '');
$watcherIsAdmin = $watcherRole === 'administrator';
$watcherReady = bakery_watcher_ready($db);
$watcherMemory = $watcherReady && bakery_watcher_has_memory($db);
if ($watcherReady) {
    bakery_watcher_rules(); // loads the rule files and their sentence helpers
}

const WATCHER_TABS = ['brief', 'findings', 'questions', 'learned', 'reasoning', 'routines', 'done'];
const WATCHER_QUESTION_LISTS = ['unanswered' => 'questions', 'answered' => 'answered', 'snoozed' => 'snoozed', 'waiting' => 'waiting'];
const WATCHER_HEALTH_STATES = ['ok', 'overdue', 'failing', 'unavailable', 'muted', 'never'];
const WATCHER_NOTE_ACTIONS = ['useful', 'not_useful', 'done', 'snooze', 'reopen', 'work', 'answer'];

/* ---------------------------------------------------------------------
 * Small helpers
 * ------------------------------------------------------------------- */

/** Page-wide settings the render functions read (db, role, query). */
function watcher_page(?array $set = null): array
{
    static $page = [];
    if ($set !== null) {
        $page = $set + $page;
    }
    return $page;
}

function watcher_h($value): string
{
    return bakery_ui_h($value);
}

function watcher_t(string $key, array $params = []): string
{
    return bakery_t($key, $params);
}

function watcher_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

/** One pass that can never break this page; null when it failed or may not run here. */
function watcher_safe_tick(PDO $db, string $trigger, array $options): ?array
{
    if (defined('USE_PROD_DB') && USE_PROD_DB) {
        return null; // a laptop pointed at Live reads, never runs passes there
    }
    try {
        return bakery_watcher_tick($db, $trigger, $options);
    } catch (Throwable $e) {
        error_log('bakery watcher page: ' . $e->getMessage());
        return null;
    }
}

function watcher_capture(callable $render): string
{
    ob_start();
    try {
        $render();
    } finally {
        $html = (string)ob_get_clean();
    }
    return $html;
}

function watcher_ago(?int $minutes): string
{
    if ($minutes === null) {
        return '';
    }
    if ($minutes < 1) {
        return watcher_t('watcher.ago.now');
    }
    if ($minutes < 60) {
        return watcher_t('watcher.ago.minutes', ['n' => $minutes]);
    }
    if ($minutes < 2880) {
        return watcher_t('watcher.ago.hours', ['n' => (int)floor($minutes / 60)]);
    }
    return watcher_t('watcher.ago.days', ['n' => (int)floor($minutes / 1440)]);
}

function watcher_ago_s($seconds): string
{
    return $seconds === null ? '' : watcher_ago((int)floor(max(0, (int)$seconds) / 60));
}

/** A DATE or TIMESTAMP's day, written in the reader's language. */
function watcher_day($value): string
{
    $value = (string)$value;
    return $value === '' ? '' : bakery_watcher_day(substr($value, 0, 10));
}

function watcher_money($amount): string
{
    $amount = (float)$amount;
    return ($amount < 0 ? '-' : '') . bakery_watcher_money(abs($amount));
}

/**
 * The current, cleaned query. Only these keys ever reach a link.
 *
 * @return array<string, string>
 */
function watcher_read_query(array $src): array
{
    $pick = static fn(string $k, array $allowed): string => in_array((string)($src[$k] ?? ''), $allowed, true) ? (string)$src[$k] : '';
    $kinds = array_values(array_diff(BAKERY_WATCHER_KINDS, ['activity']));
    $entity = (string)($src['entity'] ?? '');
    if (!preg_match('/^(' . implode('|', BAKERY_WATCHER_ENTITY_TYPES) . '):\d{1,10}$/', $entity)) {
        $entity = '';
    }
    $q = trim((string)($src['q'] ?? ''));
    $q = function_exists('mb_substr') ? mb_substr($q, 0, 80) : substr($q, 0, 80);
    return [
        'list' => $pick('list', ['all', 'snoozed', 'waiting']),
        'domain' => $pick('domain', BAKERY_WATCHER_DOMAINS),
        'kind' => $pick('kind', $kinds),
        'evidence' => $pick('evidence', BAKERY_WATCHER_EVIDENCE),
        'group' => $pick('group', array_values(array_diff(BAKERY_WATCHER_GROUPS, ['today_feed']))),
        'urgent' => $pick('urgent', ['1']),
        'due' => $pick('due', ['today', 'tomorrow', 'coming', 'week']),
        'set' => $pick('set', ['opportunities']),
        'entity' => $entity,
        'q' => $q,
        'qs' => $pick('qs', array_keys(WATCHER_QUESTION_LISTS)),
        'health' => $pick('health', WATCHER_HEALTH_STATES),
        'quiet' => $pick('quiet', ['1']),
        'recent' => $pick('recent', ['7']),
        'k' => ctype_digit((string)($src['k'] ?? '')) ? (string)$src['k'] : '',
    ];
}

/** A link built only from the given query. */
function watcher_href(array $query = [], string $anchor = ''): string
{
    $query = array_filter($query, static fn($v) => $v !== '' && $v !== null);
    if (($query['view'] ?? '') === 'brief') {
        unset($query['view']);
    }
    return 'watcher.php' . ($query ? '?' . http_build_query($query) : '') . ($anchor !== '' ? '#' . $anchor : '');
}

/** The current page with some query keys changed. */
function watcher_url(array $changes = []): string
{
    $page = watcher_page();
    return watcher_href(array_merge(['view' => $page['view'] ?? 'brief'], $page['query'] ?? [], $changes));
}

/** Where a note can be read in full. */
function watcher_note_href(array $note): string
{
    $id = (int)($note['id'] ?? $note['note_id'] ?? 0);
    $status = (string)($note['status'] ?? 'open');
    if (in_array($status, ['done', 'dismissed', 'cleared'], true)) {
        return watcher_href(['view' => 'done'], 'note-' . $id);
    }
    if ($status === 'explained') {
        return watcher_href(['view' => 'learned', 'k' => (string)(int)($note['knowledge_id'] ?? 0)], 'note-' . $id);
    }
    if (($note['kind'] ?? '') === 'question') {
        $answered = !empty($note['answer_text']) || !empty($note['answer_choice']);
        $qs = $status === 'snoozed' ? 'snoozed' : ($answered ? 'answered' : '');
        return watcher_href(['view' => 'questions', 'qs' => $qs], 'note-' . $id);
    }
    if ($status === 'snoozed') {
        return watcher_href(['view' => 'findings', 'list' => 'snoozed'], 'note-' . $id);
    }
    return watcher_href(['view' => 'findings', 'list' => isset($note['kind']) ? '' : 'all'], 'note-' . $id);
}

/** Display names of people, one query per page for everyone it needs. */
function watcher_user_names(array $ids): array
{
    static $cache = [];
    $want = [];
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id > 0 && !array_key_exists($id, $cache)) {
            $want[] = $id;
        }
    }
    if ($want !== []) {
        $db = watcher_page()['db'] ?? null;
        foreach ($want as $id) {
            $cache[$id] = watcher_t('watcher.person_unknown', ['id' => $id]);
        }
        if ($db instanceof PDO) {
            try {
                $stmt = $db->prepare('SELECT id, display_name, email FROM users WHERE id IN ('
                    . implode(',', array_fill(0, count($want), '?')) . ')');
                $stmt->execute($want);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $name = trim((string)$row['display_name']);
                    $cache[(int)$row['id']] = $name !== '' ? $name : (string)strtok((string)$row['email'], '@');
                }
            } catch (Throwable $e) {
                error_log('bakery watcher names: ' . $e->getMessage());
            }
        }
    }
    $out = [];
    foreach ($ids as $id) {
        $out[(int)$id] = $cache[(int)$id] ?? '';
    }
    return $out;
}

function watcher_user_name($id): string
{
    $id = (int)$id;
    return $id > 0 ? (watcher_user_names([$id])[$id] ?? '') : '';
}

/** Fetch every person a list of notes mentions in one query. */
function watcher_prefetch_people(array $rows): void
{
    $ids = [];
    foreach ($rows as $row) {
        foreach (['work_by_user_id', 'feedback_by_user_id', 'user_id', 'proposed_by_user_id', 'confirmed_by_user_id',
            'revoked_by_user_id'] as $col) {
            if (!empty($row[$col])) {
                $ids[] = (int)$row[$col];
            }
        }
    }
    if ($ids !== []) {
        watcher_user_names(array_unique($ids));
    }
}

/**
 * A knowledge row's state as people see it: proposed, confirmed, revoked or
 * expired (confirmed but past its end date). One read per page.
 */
function watcher_knowledge_state(int $id): string
{
    static $states = null;
    if ($states === null) {
        $states = [];
        $db = watcher_page()['db'] ?? null;
        if ($db instanceof PDO && !empty(watcher_page()['memory'])) {
            $today = bakery_watcher_context()['params']['today'];
            try {
                foreach ($db->query('SELECT id, status, valid_until FROM watcher_knowledge')->fetchAll(PDO::FETCH_ASSOC) as $k) {
                    $expired = $k['status'] === 'confirmed' && !empty($k['valid_until']) && (string)$k['valid_until'] < $today;
                    $states[(int)$k['id']] = $expired ? 'expired' : (string)$k['status'];
                }
            } catch (Throwable $e) {
                error_log('bakery watcher knowledge states: ' . $e->getMessage());
            }
        }
    }
    return $states[$id] ?? 'missing';
}

/** Names of stores and drivers by id (never stored in notes). */
function watcher_entity_name(string $type, string $id): string
{
    static $cache = [];
    $key = $type . ':' . $id;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $table = ['customer' => 'customers', 'driver' => 'drivers'][$type] ?? null;
    $name = '';
    $db = watcher_page()['db'] ?? null;
    if ($table !== null && $db instanceof PDO && ctype_digit($id)) {
        try {
            $stmt = $db->prepare("SELECT name FROM $table WHERE id = ?");
            $stmt->execute([(int)$id]);
            $name = (string)($stmt->fetchColumn() ?: '');
        } catch (Throwable $e) {
            $name = '';
        }
    }
    if ($name === '') {
        $name = watcher_t('watcher.entity.' . (in_array($type, ['customer', 'driver', 'product', 'user', 'order'], true) ? $type : 'other'),
            ['id' => $id]);
    }
    return $cache[$key] = $name;
}

/* ---------------------------------------------------------------------
 * List definitions the Briefing numbers link to
 * ------------------------------------------------------------------- */

/**
 * Which Briefing deadline group a note falls in, with the definitions of
 * bakery_watcher_briefing(), so each Briefing number opens a list of the same
 * length. ('today' also holds live findings about a day that has passed.)
 */
function watcher_due_bucket(array $note): string
{
    return bakery_watcher_due_bucket($note);
}

function watcher_is_opportunity(array $note): bool
{
    return in_array($note['kind'] ?? '', ['idea', 'improvement'], true) || ($note['evidence'] ?? '') === 'opportunity';
}

/** A finding the Briefing counts as "going well" (resolved in the last 7 days). */
function watcher_is_recent_good(array $note): bool
{
    return in_array($note['status'] ?? '', ['cleared', 'done'], true) && ($note['cleared_reason'] ?? '') === 'gone'
        && $note['cleared_min'] !== null && (int)$note['cleared_min'] <= 7 * 1440 && ($note['kind'] ?? '') !== 'activity';
}

/**
 * The Findings list for a filter set.
 *
 * @return list<array<string, mixed>>
 */
function watcher_load_findings(PDO $db, array $f, int $limit = 600): array
{
    $engine = [];
    foreach (['domain', 'kind', 'evidence', 'group', 'entity', 'q'] as $key) {
        if (($f[$key] ?? '') !== '') {
            $engine[$key] = $f[$key];
        }
    }
    if (($f['urgent'] ?? '') === '1') {
        $engine['severity'] = 3;
    }
    if (($f['due'] ?? '') === 'week') {
        $engine['due'] = 'week';
    }
    $engineView = ['all' => 'all_open', 'snoozed' => 'snoozed', 'waiting' => 'waiting'][$f['list'] ?? ''] ?? 'ideas';
    $rows = bakery_watcher_load_notes($db, $engineView, $engine, $limit);
    if (in_array($f['due'] ?? '', ['today', 'tomorrow', 'coming'], true)) {
        $rows = array_values(array_filter($rows, static fn(array $n): bool => watcher_due_bucket($n) === $f['due']));
    }
    if (($f['set'] ?? '') === 'opportunities') {
        $rows = array_values(array_filter($rows, 'watcher_is_opportunity'));
    }
    return $rows;
}

/** The badge numbers, plus explanations waiting for an administrator. */
function watcher_badge_counts(PDO $db): array
{
    $counts = bakery_watcher_counts($db);
    $counts['proposed_count'] = 0;
    if (bakery_watcher_has_memory($db)) {
        $counts['proposed_count'] = count(bakery_watcher_load_knowledge($db, 'proposed'));
    }
    return $counts;
}

/**
 * One note shaped like a bakery_watcher_load_notes() row, for re-rendering a
 * card after an action.
 */
function watcher_note_row(PDO $db, int $noteId): ?array
{
    $stmt = $db->prepare('SELECT n.*, TIMESTAMPDIFF(MINUTE, n.first_seen_at, NOW()) AS age_min,
                                 TIMESTAMPDIFF(MINUTE, n.changed_at, NOW()) AS changed_min,
                                 TIMESTAMPDIFF(MINUTE, n.cleared_at, NOW()) AS cleared_min
                          FROM watcher_notes n WHERE n.id = ?');
    $stmt->execute([$noteId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $rule = bakery_watcher_rules()[(string)$row['rule_id']] ?? null;
    $row += bakery_watcher_note_text($row);
    $row['group'] = $rule['group'] ?? '';
    $row['window'] = $rule['window'] ?? 'anytime';
    $row['protected'] = !empty($rule['protected']);
    if (empty($row['evidence'])) {
        $row['evidence'] = $rule['evidence'] ?? '';
    }
    $p = bakery_watcher_priority($row, $rule, bakery_watcher_context()['now']);
    $row['priority'] = $p['score'];
    $row['priority_reasons'] = $p['reasons'];
    return $row;
}

/* ---------------------------------------------------------------------
 * Words
 * ------------------------------------------------------------------- */

function watcher_kind_label(string $kind): string
{
    return watcher_t('watcher.kind.' . $kind);
}

function watcher_domain_label(string $domain): string
{
    return watcher_t('watcher.domain.' . $domain);
}

function watcher_cadence_label(string $cadence): string
{
    return watcher_t('watcher.cadence.' . $cadence);
}

function watcher_evidence_chip(string $evidence): string
{
    if (!in_array($evidence, BAKERY_WATCHER_EVIDENCE, true)) {
        return '';
    }
    return '<span class="wt-chip wt-ev wt-ev-' . watcher_h($evidence) . '" title="' . watcher_h(watcher_t('watcher.evidence_hint.' . $evidence))
        . '">' . watcher_h(watcher_t('watcher.evidence.' . $evidence)) . '</span>';
}

/** The money a finding is about, with how sure the Watcher is of it. */
function watcher_amount_text(array $note): string
{
    if (!isset($note['amount']) || $note['amount'] === null || abs((float)$note['amount']) < 0.005) {
        return '';
    }
    $ev = (string)($note['evidence'] ?? '');
    $key = in_array($ev, ['verified', 'estimate', 'missing'], true) ? $ev : 'other';
    return watcher_t('watcher.amount.' . $key, ['amount' => watcher_money($note['amount'])]);
}

/** @param list<array{0: string, 1: array}> $reasons */
function watcher_reasons_text(array $reasons): string
{
    $parts = [];
    foreach ($reasons as $reason) {
        if (is_array($reason) && isset($reason[0])) {
            $parts[] = watcher_t((string)$reason[0], is_array($reason[1] ?? null) ? $reason[1] : []);
        }
    }
    return implode(' · ', $parts);
}

function watcher_work_text(array $note): string
{
    $state = (string)($note['work_state'] ?? '');
    if ($state === '' || !in_array($state, BAKERY_WATCHER_WORK_STATES, true)) {
        return '';
    }
    $who = watcher_user_name($note['work_by_user_id'] ?? 0);
    return $who !== ''
        ? watcher_t('watcher.work_by', ['state' => watcher_t('watcher.work.' . $state), 'person' => $who])
        : watcher_t('watcher.work.' . $state);
}

/** "done", "snooze", "not_useful:wrong", "answer:expected", "work:investigating". */
function watcher_person_action_text(string $detail): string
{
    [$action, $reason] = array_pad(explode(':', $detail, 2), 2, '');
    $label = in_array($action, array_merge(WATCHER_NOTE_ACTIONS, ['useful_obs']), true)
        ? watcher_t('watcher.act_name.' . ($action === 'useful_obs' ? 'useful' : $action)) : $action;
    $extra = '';
    if ($reason !== '') {
        if ($action === 'not_useful' && in_array($reason, BAKERY_WATCHER_FEEDBACK_REASONS, true)) {
            $extra = watcher_t('watcher.reason.' . $reason);
        } elseif ($action === 'answer' && in_array($reason, BAKERY_WATCHER_ANSWER_CHOICES, true)) {
            $extra = watcher_t('watcher.choice.' . $reason);
        } elseif ($action === 'work' && in_array($reason, BAKERY_WATCHER_WORK_STATES, true)) {
            $extra = watcher_t('watcher.work.' . $reason);
        } elseif ($action === 'work' && $reason === 'clear') {
            $extra = watcher_t('watcher.work.clear');
        }
    }
    return $extra !== '' ? $label . ': ' . $extra : $label;
}

/** Plain words for where a knowledge row applies. */
function watcher_scope_text(array $k): string
{
    $type = (string)($k['scope_type'] ?? '');
    $id = (string)($k['scope_id'] ?? '');
    switch ($type) {
        case 'all':
            return watcher_t('watcher.scope.all');
        case 'subject':
            return watcher_t('watcher.scope.subject');
        case 'customer':
        case 'driver':
            return watcher_entity_name($type, $id);
        case 'user':
            return watcher_user_name((int)$id) ?: watcher_t('watcher.entity.user', ['id' => $id]);
        default:
            return watcher_t('watcher.entity.' . (in_array($type, ['product'], true) ? $type : 'other'), ['id' => $id]);
    }
}

/** Which routines a knowledge row covers. */
function watcher_coverage_text(array $k): string
{
    if (!empty($k['rule_id'])) {
        return watcher_t('watcher.r.' . $k['rule_id'] . '.name');
    }
    $kind = bakery_watcher_knowledge_kinds()[(string)($k['kind'] ?? '')] ?? null;
    if ($kind === null) {
        return '';
    }
    $parts = [];
    foreach ($kind['rules'] ?? [] as $id) {
        $parts[] = watcher_t('watcher.r.' . $id . '.name');
    }
    foreach ($kind['groups'] ?? [] as $g) {
        $parts[] = watcher_t('watcher.group.' . $g);
    }
    foreach ($kind['domains'] ?? [] as $d) {
        $parts[] = watcher_domain_label($d);
    }
    return implode(', ', array_unique($parts));
}

/** What a saved action did, in one sentence. */
function watcher_result_message(string $action, string $param, ?array $row, ?array $knowledge): string
{
    if ($knowledge !== null) {
        return watcher_t($knowledge['status'] === 'confirmed' ? 'watcher.result.knowledge_confirmed' : 'watcher.result.knowledge_proposed');
    }
    switch ($action) {
        case 'useful':
            return watcher_t('watcher.result.useful');
        case 'done':
            return watcher_t('watcher.result.done');
        case 'snooze':
            return watcher_t('watcher.result.snoozed', ['day' => watcher_day($row['snooze_until'] ?? '')]);
        case 'reopen':
            return watcher_t('watcher.result.reopened');
        case 'work':
            return $param === '' ? watcher_t('watcher.result.work_clear') : watcher_t('watcher.result.work', ['state' => watcher_t('watcher.work.' . $param)]);
        case 'not_useful':
            if (in_array($param, ['known', 'low', 'timing', 'wrong'], true)) {
                return watcher_t('watcher.result.not_useful_' . $param, ['day' => watcher_day($row['snooze_until'] ?? '')]);
            }
            return watcher_t('watcher.result.not_useful');
        case 'answer':
            if (in_array($param, ['investigate', 'need_info', 'later'], true)) {
                return watcher_t('watcher.result.answer_' . $param, ['day' => watcher_day($row['snooze_until'] ?? '')]);
            }
            return watcher_t('watcher.result.answer');
    }
    return watcher_t('watcher.result.saved');
}

/* ---------------------------------------------------------------------
 * POST: people's actions
 * ------------------------------------------------------------------- */

/**
 * Apply one note action from the posted fields. Never throws on bad input.
 *
 * @return array<string, mixed> JSON-ready result
 */
function watcher_post_note(PDO $db, int $noteId, string $submitted, array $post, bool $compact): array
{
    $page = watcher_page();
    [$action, $param] = array_pad(explode(':', $submitted, 2), 2, '');
    if (!in_array($action, WATCHER_NOTE_ACTIONS, true) || $noteId <= 0) {
        return ['success' => false, 'error' => 'invalid', 'note_id' => $noteId];
    }
    $input = [];
    if (isset($post['rev']) && is_scalar($post['rev']) && ctype_digit((string)$post['rev'])) {
        $input['rev'] = (int)$post['rev'];
    }
    switch ($action) {
        case 'snooze':
            $input['days'] = in_array((int)$param, BAKERY_WATCHER_SNOOZE_DAYS, true) ? (int)$param : 7;
            $param = (string)$input['days'];
            break;
        case 'work':
            if ($param !== '' && !in_array($param, BAKERY_WATCHER_WORK_STATES, true)) {
                return ['success' => false, 'error' => 'invalid', 'note_id' => $noteId];
            }
            $input['state'] = $param;
            break;
        case 'not_useful':
            $param = is_string($post['reason'] ?? null) ? (string)$post['reason'] : '';
            if ($page['memory'] && !in_array($param, BAKERY_WATCHER_FEEDBACK_REASONS, true)) {
                return ['success' => false, 'error' => 'reason_required', 'note_id' => $noteId];
            }
            $input['reason'] = $param;
            $input['answer'] = is_string($post['nu_note'] ?? null) ? (string)$post['nu_note'] : '';
            if ($page['is_admin'] && !empty($post['nu_apply'])) {
                $input['apply'] = 1;
                $input['until'] = is_string($post['nu_until'] ?? null) ? trim((string)$post['nu_until']) : '';
                $input['scope'] = ($post['nu_scope'] ?? '') === 'entity' ? 'entity' : 'subject';
            }
            break;
        case 'answer':
            $param = is_string($post['choice'] ?? null) ? (string)$post['choice'] : '';
            if ($param !== '' && !in_array($param, BAKERY_WATCHER_ANSWER_CHOICES, true)) {
                return ['success' => false, 'error' => 'invalid', 'note_id' => $noteId];
            }
            $input['choice'] = $param;
            $input['answer'] = is_string($post['answer'] ?? null) ? (string)$post['answer'] : '';
            if ($page['is_admin'] && !empty($post['apply'])) {
                $input['apply'] = 1;
                $input['until'] = is_string($post['until'] ?? null) ? trim((string)$post['until']) : '';
                $input['scope'] = ($post['scope'] ?? '') === 'entity' ? 'entity' : 'subject';
            }
            break;
    }
    $until = (string)($input['until'] ?? '');
    if ($until !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) || $until < bakery_watcher_context()['params']['today'])) {
        return ['success' => false, 'error' => 'invalid_date', 'note_id' => $noteId];
    }
    $result = bakery_watcher_note_act($db, $noteId, $action, (int)$page['user_id'], $input, (string)$page['role']);
    $out = ['success' => !empty($result['ok']), 'error' => $result['error'] ?? null, 'note_id' => $noteId, 'action' => $action];
    $row = isset($result['note']) ? watcher_note_row($db, $noteId) : null;
    if ($row !== null) {
        watcher_prefetch_people([$row]);
        $out['status'] = (string)$row['status'];
        $out['rev'] = (int)($row['rev'] ?? 0);
        $out['card_html'] = watcher_capture(static function () use ($row, $compact): void {
            $compact ? watcher_render_compact($row) : watcher_render_note($row);
        });
    }
    $knowledge = null;
    if (!empty($result['knowledge_id'])) {
        $stmt = $db->prepare('SELECT id, status FROM watcher_knowledge WHERE id = ?');
        $stmt->execute([(int)$result['knowledge_id']]);
        $knowledge = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $out['knowledge'] = $knowledge;
    }
    if ($out['success']) {
        $out['message'] = watcher_result_message($action, $param, $row, $knowledge);
    } elseif (($out['error'] ?? '') === 'conflict' && $row !== null) {
        // Who changed it: the newest journal line for this note says whether a
        // person acted or the Watcher's own check moved it.
        $last = null;
        if (!empty($page['memory'])) {
            $stmt = $db->prepare('SELECT outcome, user_id, TIMESTAMPDIFF(MINUTE, occurred_at, NOW()) AS age_min
                                  FROM watcher_journal WHERE note_id = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([$noteId]);
            $last = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $who = $last !== null && $last['outcome'] === 'person' ? watcher_user_name($last['user_id'] ?? 0) : '';
        $ago = $last !== null ? watcher_ago((int)$last['age_min']) : '';
        if ($who !== '') {
            $out['message'] = watcher_t('watcher.error.conflict_by', ['person' => $who, 'ago' => $ago]);
        } elseif ($last !== null && $last['outcome'] !== 'person') {
            $out['message'] = watcher_t('watcher.error.conflict_pass', ['ago' => $ago]);
        } else {
            $out['message'] = watcher_t('watcher.error.conflict');
        }
    }
    return $out;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    bakery_require_csrf();
    $wantsJson = is_ajax_request() || bakery_wants_json();
    watcher_page(['db' => $db, 'user_id' => $watcherUserId, 'role' => $watcherRole, 'is_admin' => $watcherIsAdmin,
        'memory' => $watcherMemory, 'view' => 'brief', 'query' => []]);
    $action = (string)($_POST['action'] ?? '');
    $status = 200;
    $result = ['success' => false, 'error' => 'invalid'];
    if (!$watcherReady) {
        $result = ['success' => false, 'error' => 'not_installed'];
        $status = 409;
    } elseif (in_array($action, ['mute', 'unmute', 'run_now', 'knowledge'], true) && !$watcherIsAdmin) {
        // Quieting a routine hides it from the owner too, a full pass is
        // heavy, and owner explanations change what the Watcher reports:
        // administrators only.
        $result = ['success' => false, 'error' => 'forbidden'];
        $status = 403;
    } else {
        try {
            $compact = (string)($_POST['compact'] ?? '') === '1';
            switch ($action) {
                case 'note':
                    $result = watcher_post_note($db, (int)($_POST['note_id'] ?? 0), (string)($_POST['note_action'] ?? ''), $_POST, $compact);
                    break;
                case 'note_bulk':
                    $ids = array_slice(array_values(array_filter(array_map('intval', (array)($_POST['note_ids'] ?? [])))), 0, 60);
                    $revs = array_values((array)($_POST['revs'] ?? []));
                    $results = [];
                    $okCount = 0;
                    foreach ($ids as $i => $noteId) {
                        $one = $_POST;
                        $one['rev'] = isset($revs[$i]) && is_scalar($revs[$i]) ? (string)$revs[$i] : '';
                        $r = watcher_post_note($db, $noteId, (string)($_POST['note_action'] ?? ''), $one, false);
                        $okCount += !empty($r['success']) ? 1 : 0;
                        $results[] = $r;
                    }
                    $result = ['success' => $ids !== [] && $okCount === count($ids), 'results' => $results,
                        'error' => $ids === [] ? 'invalid' : ($okCount === count($ids) ? null : 'partial'),
                        'message' => watcher_t('watcher.result.bulk', ['saved' => $okCount, 'total' => count($ids)])];
                    break;
                case 'knowledge':
                    $kid = (int)($_POST['k_id'] ?? 0);
                    $kAction = (string)($_POST['k_action'] ?? '');
                    $until = trim((string)($_POST['until'] ?? ''));
                    if ($kAction === 'until' && $until !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
                        $result = ['success' => false, 'error' => 'invalid_date'];
                        break;
                    }
                    $outcome = in_array($kAction, ['confirm', 'reconfirm', 'revoke', 'until'], true)
                        ? bakery_watcher_knowledge_action($db, $kid, $kAction, $watcherUserId, (int)($_POST['rev'] ?? -1), $until)
                        : 'invalid';
                    $result = ['success' => $outcome === 'ok', 'error' => $outcome === 'ok' ? null : $outcome, 'k_id' => $kid];
                    $stmt = $db->prepare('SELECT * FROM watcher_knowledge WHERE id = ?');
                    $stmt->execute([$kid]);
                    $k = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($k) {
                        $explains = watcher_explained_by(bakery_watcher_load_notes($db, 'explained', [], 1000));
                        $annotated = watcher_annotated_counts($db);
                        watcher_prefetch_people([$k]);
                        $result['row_html'] = watcher_capture(static function () use ($k, $explains, $annotated): void {
                            watcher_render_knowledge($k, $explains, $annotated);
                        });
                    }
                    $result['message'] = $outcome === 'ok' ? watcher_t('watcher.result.k_' . $kAction)
                        : watcher_t($outcome === 'conflict' ? 'watcher.error.k_conflict' : 'watcher.error.generic');
                    break;
                case 'mute':
                case 'unmute':
                    $ruleId = (string)($_POST['rule_id'] ?? '');
                    $rule = bakery_watcher_rules()[$ruleId] ?? null;
                    $confirm = (string)($_POST['confirm_protected'] ?? '') === '1';
                    if ($rule === null) {
                        $result = ['success' => false, 'error' => 'missing'];
                    } elseif ($action === 'mute' && !empty($rule['protected']) && !$confirm) {
                        $result = ['success' => false, 'error' => 'protected_confirm', 'message' => watcher_t('watcher.error.protected_confirm')];
                    } else {
                        $ok = bakery_watcher_rule_mute($db, $ruleId, $action === 'mute', $watcherUserId, $confirm);
                        $result = ['success' => $ok, 'error' => $ok ? null : 'invalid'];
                    }
                    break;
                case 'run_now':
                    $recent = $db->query("SELECT TIMESTAMPDIFF(SECOND, MAX(started_at), NOW()) FROM watcher_runs WHERE trigger_kind = 'button'")->fetchColumn();
                    if ($recent !== null && $recent !== false && (int)$recent < 60) {
                        $result = ['success' => true, 'message' => watcher_t('watcher.result.run_recent')];
                    } else {
                        $summary = watcher_safe_tick($db, 'button', ['force' => true, 'budget_ms' => 8000]);
                        $ok = $summary !== null && empty($summary['busy']);
                        $result = ['success' => $ok, 'error' => $ok ? null : (!empty($summary['busy']) ? 'busy' : 'server')];
                    }
                    break;
            }
        } catch (Throwable $e) {
            error_log('bakery watcher post: ' . $e->getMessage());
            $result = ['success' => false, 'error' => 'server'];
        }
        if (empty($result['success'])) {
            $status = ['conflict' => 409, 'forbidden' => 403, 'missing' => 404, 'server' => 500, 'busy' => 409, 'partial' => 207][$result['error'] ?? ''] ?? 422;
        }
    }
    if (empty($result['success']) && empty($result['message'])) {
        $known = ['not_installed', 'forbidden', 'missing', 'reason_required', 'invalid_date', 'empty', 'busy', 'conflict'];
        $result['message'] = watcher_t('watcher.error.' . (in_array($result['error'] ?? '', $known, true) ? $result['error'] : 'generic'));
    }
    if ($watcherReady) {
        try {
            $result['counts'] = watcher_badge_counts($db);
        } catch (Throwable $e) {
            error_log('bakery watcher counts: ' . $e->getMessage());
        }
    }
    if ($wantsJson) {
        watcher_json($result, $status);
    }
    $back = (string)($_POST['back'] ?? '');
    if (!preg_match('~^watcher\.php(\?[^\s#<>"\']*)?$~', $back)) {
        $back = 'watcher.php';
    }
    $anchor = !empty($_POST['note_id']) ? '#note-' . (int)$_POST['note_id'] : '';
    header('Location: ' . $back . $anchor);
    exit;
}

/* ---------------------------------------------------------------------
 * GET: free the session, then one pass per visit and per refresh
 * ------------------------------------------------------------------- */

$rawView = (string)($_GET['view'] ?? '');
$rawView = ['ideas' => 'findings'][$rawView] ?? $rawView;
$isPoll = $rawView === 'poll';
$isHistory = $rawView === 'history';
$view = in_array($rawView, array_merge(WATCHER_TABS, ['now']), true) ? $rawView : 'brief';
$query = watcher_read_query($_GET);
watcher_page(['db' => $db, 'user_id' => $watcherUserId, 'role' => $watcherRole, 'is_admin' => $watcherIsAdmin,
    'memory' => $watcherMemory, 'view' => $view, 'query' => $query]);

if (session_status() === PHP_SESSION_ACTIVE) {
    // Make sure the CSRF token exists before the session closes: the page's
    // forms and the header read it. Then free the session lock, so this
    // person's other tabs never wait on the pass below.
    bakery_csrf_token();
    session_write_close();
}

if ($isHistory) {
    $noteId = (int)($_GET['note'] ?? 0);
    if (!$watcherReady || $noteId <= 0) {
        watcher_json(['html' => ''], 404);
    }
    try {
        watcher_json(['html' => watcher_capture(static function () use ($db, $noteId): void {
            watcher_render_history($db, $noteId);
        })]);
    } catch (Throwable $e) {
        error_log('bakery watcher history: ' . $e->getMessage());
        watcher_json(['html' => '<p class="wt-error">' . watcher_h(watcher_t('watcher.error.load')) . '</p>'], 500);
    }
}

// A visit gives the pass less time than the background poll, so the page opens fast.
$pass = $watcherReady ? watcher_safe_tick($db, $isPoll ? 'poll' : 'page', ['budget_ms' => $isPoll ? 1500 : 800]) : null;

if ($isPoll) {
    if (!$watcherReady) {
        watcher_json(['ready' => false]);
    }
    try {
        watcher_json([
            'ready' => true,
            'counts' => watcher_badge_counts($db),
            'latest_journal_id' => bakery_watcher_latest_event_id($db),
            'pass' => $pass === null ? null : array_intersect_key($pass, array_flip(['ran', 'new', 'changed', 'reopened', 'cleared', 'errors', 'busy'])),
        ]);
    } catch (Throwable $e) {
        error_log('bakery watcher poll: ' . $e->getMessage());
        watcher_json(['ready' => false], 500);
    }
}

/* ---------- Read what this view needs. A broken read never breaks the page. ---------- */
$counts = [];
$health = null;
$brief = null;
$notes = [];
$journal = [];
$runs = [];
$board = [];
$knowledgeRows = [];
$explainedList = [];
$explainsBy = [];
$annotated = [];
$questionLists = [];
$historyFor = (int)($_GET['history'] ?? 0);
$latestJournalId = 0;
$loadError = false;
if ($watcherReady) {
    try {
        if ($view === 'brief') {
            $brief = bakery_watcher_briefing($db, $watcherUserId, 7, true);
            $health = $brief['health'];
            $counts = $brief['counts'];
            $counts['proposed_count'] = $watcherMemory ? count(bakery_watcher_load_knowledge($db, 'proposed')) : 0;
            watcher_prefetch_people($brief['decide']);
        } else {
            $counts = watcher_badge_counts($db);
            $health = bakery_watcher_health($db);
        }
        switch ($view) {
            case 'findings':
                $notes = watcher_load_findings($db, $query);
                break;
            case 'now':
                $notes = bakery_watcher_load_notes($db, 'now');
                break;
            case 'questions':
                foreach (WATCHER_QUESTION_LISTS as $key => $engineView) {
                    // Every sub-list is loaded so each count is the length of the list it opens.
                    $questionLists[$key] = bakery_watcher_load_notes($db, $engineView, ['kind' => 'question'], 600);
                }
                $notes = $questionLists[$query['qs'] !== '' ? $query['qs'] : 'unanswered'];
                break;
            case 'done':
                $notes = bakery_watcher_load_notes($db, 'done', [], 600);
                if ($query['recent'] === '7') {
                    $notes = array_values(array_filter($notes, 'watcher_is_recent_good'));
                }
                break;
            case 'learned':
                $knowledgeRows = bakery_watcher_load_knowledge($db);
                $explainedList = bakery_watcher_load_notes($db, 'explained', [], 1000);
                $explainsBy = watcher_explained_by($explainedList);
                $annotated = watcher_annotated_counts($db);
                watcher_prefetch_people($knowledgeRows);
                break;
            case 'reasoning':
                $journal = bakery_watcher_load_journal($db, $query['quiet'] === '1' ? 400 : 200, $query['quiet'] === '1');
                $runs = bakery_watcher_load_runs($db, 40);
                watcher_prefetch_people($journal);
                break;
            case 'routines':
                $board = bakery_watcher_rule_board($db);
                break;
        }
        watcher_prefetch_people($notes);
        $latestJournalId = bakery_watcher_latest_event_id($db);
    } catch (Throwable $e) {
        error_log('bakery watcher page read: ' . $e->getMessage());
        $loadError = true;
    }
}

/** @return array<int, int> knowledge id => findings it explains (same rows as the explained list) */
function watcher_explained_by(array $explained): array
{
    $out = [];
    foreach ($explained as $note) {
        $kid = (int)($note['knowledge_id'] ?? 0);
        if ($kid > 0) {
            $out[$kid] = ($out[$kid] ?? 0) + 1;
        }
    }
    return $out;
}

/** @return array<int, int> knowledge id => safety-check findings it only annotates (they stay open) */
function watcher_annotated_counts(PDO $db): array
{
    if (!bakery_watcher_has_memory($db)) {
        return [];
    }
    $out = [];
    foreach ($db->query("SELECT knowledge_id, COUNT(*) AS n FROM watcher_notes
                         WHERE status = 'open' AND knowledge_id IS NOT NULL GROUP BY knowledge_id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['knowledge_id']] = (int)$row['n'];
    }
    return $out;
}

/* ---------------------------------------------------------------------
 * Rendering
 * ------------------------------------------------------------------- */

/** Hidden fields every note form carries. */
function watcher_note_hidden(array $note, bool $compact = false): string
{
    return bakery_csrf_field()
        . '<input type="hidden" name="action" value="note">'
        . '<input type="hidden" name="note_id" value="' . (int)$note['id'] . '">'
        . '<input type="hidden" name="rev" value="' . (int)($note['rev'] ?? 0) . '">'
        . ($compact ? '<input type="hidden" name="compact" value="1">' : '')
        . '<input type="hidden" name="back" value="' . watcher_h(watcher_url()) . '">';
}

/** The structured answer choices, with what each one changes. */
function watcher_render_choices(string $idPrefix, ?string $checked = null): void
{
    echo '<div class="wt-choices">';
    foreach (BAKERY_WATCHER_ANSWER_CHOICES as $choice) {
        $id = $idPrefix . '-' . $choice;
        echo '<label class="wt-choice" for="' . watcher_h($id) . '"><input type="radio" id="' . watcher_h($id) . '" name="choice" value="'
            . watcher_h($choice) . '"' . ($checked === $choice ? ' checked' : '') . '>'
            . '<span><strong>' . watcher_h(watcher_t('watcher.choice.' . $choice)) . '</strong>'
            . '<small>' . watcher_h(watcher_t('watcher.choice_hint.' . $choice)) . '</small></span></label>';
    }
    echo '</div>';
}

/** Administrators may make an explanation apply to future checks right away. */
function watcher_render_apply(string $idPrefix, string $applyName = 'apply', string $untilName = 'until', string $scopeName = 'scope'): void
{
    if (empty(watcher_page()['is_admin']) || empty(watcher_page()['memory'])) {
        return;
    }
    $today = bakery_watcher_context()['params']['today'];
    echo '<div class="wt-apply">';
    echo '<label class="wt-check" for="' . watcher_h($idPrefix) . '-apply"><input type="checkbox" id="' . watcher_h($idPrefix)
        . '-apply" name="' . watcher_h($applyName) . '" value="1"> ' . watcher_h(watcher_t('watcher.apply_future')) . '</label>';
    echo '<label class="wt-until" for="' . watcher_h($idPrefix) . '-until">' . watcher_h(watcher_t('watcher.apply_until'))
        . ' <input type="date" id="' . watcher_h($idPrefix) . '-until" name="' . watcher_h($untilName) . '" min="' . watcher_h($today) . '"></label>';
    echo '<label class="wt-until" for="' . watcher_h($idPrefix) . '-scope">' . watcher_h(watcher_t('watcher.apply_scope'))
        . ' <select id="' . watcher_h($idPrefix) . '-scope" name="' . watcher_h($scopeName) . '">'
        . '<option value="subject">' . watcher_h(watcher_t('watcher.apply_scope.subject')) . '</option>'
        . '<option value="entity">' . watcher_h(watcher_t('watcher.apply_scope.entity')) . '</option></select></label>';
    echo '<p class="wt-hint">' . watcher_h(watcher_t('watcher.apply_hint')) . '</p>';
    echo '</div>';
}

/** The "How we know" details, with history loaded on open. */
function watcher_render_how(array $note, ?array $rule, bool $withHistory): void
{
    $id = (int)$note['id'];
    $evidence = (string)($note['evidence'] ?? '');
    echo '<details class="wt-note-how" data-history="' . $id . '"' . ($withHistory ? ' open data-loaded="1"' : '') . '>';
    echo '<summary>' . watcher_h(watcher_t('watcher.how_i_know')) . '</summary><ul>';
    echo '<li>' . watcher_h(watcher_t('watcher.how.rule', ['name' => $note['name'], 'cadence' => $rule ? watcher_cadence_label($rule['cadence']) : ''])) . '</li>';
    if (in_array($evidence, BAKERY_WATCHER_EVIDENCE, true)) {
        echo '<li>' . watcher_h(watcher_t('watcher.how.evidence', ['evidence' => watcher_t('watcher.evidence.' . $evidence),
            'hint' => watcher_t('watcher.evidence_hint.' . $evidence)])) . '</li>';
    }
    $window = (string)($note['window'] ?? 'anytime');
    if ($window !== 'anytime' && in_array($window, BAKERY_WATCHER_WINDOWS, true)) {
        echo '<li>' . watcher_h(watcher_t('watcher.how.window', ['window' => watcher_t('watcher.window.' . $window)])) . '</li>';
    }
    if (!empty($note['act_by'])) {
        echo '<li>' . watcher_h(watcher_t('watcher.how.act_by', ['day' => watcher_day($note['act_by'])])) . '</li>';
    }
    echo '<li>' . watcher_h(watcher_t('watcher.how.seen', ['count' => (int)$note['seen_count'], 'ago' => watcher_ago((int)$note['age_min'])])) . '</li>';
    if ($note['changed_min'] !== null) {
        echo '<li>' . watcher_h(watcher_t('watcher.how.changed', ['ago' => watcher_ago((int)$note['changed_min'])])) . '</li>';
    }
    if ((int)($note['reopen_count'] ?? 0) > 0) {
        echo '<li>' . watcher_h(watcher_t('watcher.how.returned', ['n' => (int)$note['reopen_count']])) . '</li>';
    }
    if (isset($note['priority'])) {
        echo '<li>' . watcher_h(watcher_t('watcher.how.priority', ['score' => (int)$note['priority']])) . '</li>';
    }
    $params = json_decode((string)$note['params_json'], true);
    if (is_array($params) && $params !== []) {
        $bits = [];
        foreach ($params as $k => $v) {
            $bits[] = $k . ' = ' . (is_bool($v) ? ($v ? 'yes' : 'no') : (string)$v);
        }
        echo '<li class="wt-evidence">' . watcher_h(watcher_t('watcher.how.numbers')) . ' <code>' . watcher_h(implode(' · ', $bits)) . '</code></li>';
    }
    echo '</ul>';
    echo '<div class="wt-history" data-history-slot>';
    if ($withHistory) {
        watcher_render_history(watcher_page()['db'], $id);
    } else {
        echo '<a class="wt-history-link" href="' . watcher_h(watcher_url(['history' => (string)$id]) . '#note-' . $id) . '">'
            . watcher_h(watcher_t('watcher.history.show')) . '</a>';
    }
    echo '</div></details>';
}

/** What happened to one finding, each event with the numbers it had then. */
function watcher_render_history(PDO $db, int $noteId): void
{
    $events = bakery_watcher_load_journal($db, 20, false, 0, $noteId);
    echo '<h4 class="wt-history-head">' . watcher_h(watcher_t('watcher.history.heading')) . '</h4>';
    if ($events === []) {
        echo '<p class="wt-muted">' . watcher_h(watcher_t('watcher.history.empty')) . '</p>';
        return;
    }
    watcher_prefetch_people($events);
    echo '<ol class="wt-history-list">';
    foreach ($events as $ev) {
        $outcome = (string)$ev['outcome'];
        echo '<li class="wt-j wt-j-' . watcher_h($outcome) . '"><span class="wt-j-time">' . watcher_h(watcher_ago((int)$ev['age_min'])) . '</span> ';
        echo '<span class="wt-j-outcome">' . watcher_h(watcher_outcome_label($ev)) . '</span> ';
        if ($outcome === 'person') {
            $who = watcher_user_name($ev['user_id'] ?? 0);
            echo '<span class="wt-j-text">' . watcher_h(($who !== '' ? $who . ': ' : '') . watcher_person_action_text((string)$ev['detail'])) . '</span>';
        } elseif (!empty($ev['title'])) {
            echo '<span class="wt-j-text">' . watcher_h($ev['title']);
            if (!empty($ev['before']) && $ev['before'] !== $ev['title']) {
                echo '<span class="wt-before">' . watcher_h(watcher_t('watcher.history.before', ['text' => $ev['before']])) . '</span>';
            }
            if (!empty($ev['current_numbers'])) {
                echo ' <span class="wt-muted">' . watcher_h(watcher_t('watcher.history.current_numbers')) . '</span>';
            }
            echo '</span>';
        } else {
            echo '<span class="wt-j-text">' . watcher_h((string)($ev['detail'] ?? '')) . '</span>';
        }
        echo '</li>';
    }
    echo '</ol>';
}

function watcher_outcome_label(array $line): string
{
    $outcome = (string)$line['outcome'];
    $label = watcher_t('watcher.outcome.' . $outcome);
    if ($outcome === 'changed' && in_array((string)($line['detail'] ?? ''), ['up', 'down'], true)) {
        $label .= ' (' . watcher_t('watcher.direction.' . $line['detail']) . ')';
    }
    return $label;
}

/** Status words for a finding that is no longer simply open. */
function watcher_state_line(array $note): string
{
    $status = (string)$note['status'];
    $cleared = $note['cleared_min'] ?? null;
    switch ($status) {
        case 'done':
            return ($note['cleared_reason'] ?? '') === 'gone' && $cleared !== null
                ? watcher_t('watcher.state.done_verified', ['ago' => watcher_ago((int)$cleared)])
                : watcher_t('watcher.state.done_checking');
        case 'cleared':
            return watcher_t('watcher.state.cleared', ['ago' => watcher_ago($cleared === null ? null : (int)$cleared)]);
        case 'dismissed':
            return watcher_t('watcher.state.dismissed');
        case 'snoozed':
            return watcher_t('watcher.state.snoozed', ['day' => watcher_day($note['snooze_until'] ?? '')]);
        case 'explained':
            return watcher_t('watcher.state.explained');
        case 'held':
            return watcher_t('watcher.state.held');
    }
    return '';
}

/** The answer block on an answered question. */
function watcher_render_answer(array $note): void
{
    $choice = (string)($note['answer_choice'] ?? '');
    $text = (string)($note['answer_text'] ?? '');
    if ($choice === '' && $text === '') {
        return;
    }
    $who = watcher_user_name($note['feedback_by_user_id'] ?? 0);
    echo '<div class="wt-note-answer"><p><span class="wt-label">' . watcher_h(watcher_t('watcher.your_answer')) . '</span> ';
    if ($choice !== '' && in_array($choice, BAKERY_WATCHER_ANSWER_CHOICES, true)) {
        echo '<strong>' . watcher_h(watcher_t('watcher.choice.' . $choice)) . '</strong> ';
    }
    if ($who !== '') {
        echo '<span class="wt-muted">' . watcher_h(watcher_t('watcher.answered_by', ['person' => $who])) . '</span>';
    }
    echo '</p>';
    if ($text !== '') {
        echo '<p class="wt-text">' . watcher_h($text) . '</p>';
    }
    $then = json_decode((string)($note['answered_params_json'] ?? ''), true);
    $now = json_decode((string)($note['params_json'] ?? ''), true);
    if (is_array($then) && is_array($now) && $then != $now) {
        $thenTitle = bakery_watcher_note_text(['rule_id' => $note['rule_id'], 'params_json' => $note['answered_params_json']])['title'];
        echo '<p class="wt-changed-since"><strong>' . watcher_h(watcher_t('watcher.numbers_changed')) . '</strong> '
            . watcher_h(watcher_t('watcher.numbers_then', ['text' => $thenTitle])) . '</p>';
    }
    echo '</div>';
}

/**
 * One finding, in full: evidence, why now, how the Watcher knows, history,
 * who is on it, and every action.
 */
function watcher_render_note(array $note, array $opt = []): void
{
    $page = watcher_page();
    $memory = !empty($page['memory']);
    $id = (int)$note['id'];
    $kind = (string)$note['kind'];
    $status = (string)$note['status'];
    $sev = (int)$note['severity'];
    $rule = bakery_watcher_rules()[(string)$note['rule_id']] ?? null;
    $evidence = (string)($note['evidence'] ?? '');
    $visible = in_array($status, ['open', 'snoozed'], true);
    $answered = !empty($note['answer_text']) || !empty($note['answer_choice']);
    echo '<article class="wt-note wt-sev-' . $sev . ' wt-kind-' . watcher_h($kind) . (!empty($note['protected']) ? ' is-protected' : '')
        . '" id="note-' . $id . '" data-note="' . $id . '" data-rev="' . (int)($note['rev'] ?? 0) . '" data-status="' . watcher_h($status) . '">';
    echo '<header class="wt-note-head">';
    echo '<span class="wt-chip wt-chip-kind">' . watcher_h(watcher_kind_label($kind)) . '</span>';
    echo '<span class="wt-chip">' . watcher_h(watcher_domain_label((string)$note['domain'])) . '</span>';
    if (!($kind === 'question' && $evidence === 'question')) {
        echo watcher_evidence_chip($evidence);
    }
    if ($sev === 3 && $kind !== 'activity') {
        echo '<span class="wt-chip wt-chip-urgent">' . watcher_h(watcher_t('watcher.urgent')) . '</span>';
    }
    if (!empty($note['protected'])) {
        echo '<span class="wt-chip wt-chip-protected" title="' . watcher_h(watcher_t('watcher.protected_hint')) . '">'
            . watcher_h(watcher_t('watcher.protected')) . '</span>';
    }
    if ($status !== 'open') {
        echo '<span class="wt-chip wt-chip-status">' . watcher_h(watcher_t('watcher.status.' . $status)) . '</span>';
    }
    if (($note['feedback'] ?? '') === 'useful') {
        echo '<span class="wt-chip wt-chip-status">' . watcher_h(watcher_t('watcher.feedback.useful')) . '</span>';
    }
    echo '<span class="wt-note-age">' . watcher_h(watcher_t('watcher.first_seen', ['ago' => watcher_ago((int)$note['age_min'])])) . '</span>';
    echo '</header>';
    echo '<h3 class="wt-note-title">' . watcher_h($note['title']) . '</h3>';
    $reasons = watcher_reasons_text($note['priority_reasons'] ?? []);
    if ($reasons !== '' && $visible) {
        echo '<p class="wt-why-now"><span class="wt-label">' . watcher_h(watcher_t('watcher.why_now_label')) . '</span> ' . watcher_h($reasons) . '</p>';
    }
    $amount = watcher_amount_text($note);
    if ($amount !== '') {
        echo '<p class="wt-amount">' . watcher_h($amount) . '</p>';
    }
    if (trim((string)$note['why']) !== '') {
        echo '<p class="wt-note-why"><span class="wt-label">' . watcher_h(watcher_t($kind === 'question' ? 'watcher.q.why_asked' : 'watcher.why')) . '</span> '
            . watcher_h($note['why']) . '</p>';
    }
    if (trim((string)$note['do']) !== '' && $kind !== 'activity') {
        echo '<p class="wt-note-do"><span class="wt-label">' . watcher_h(watcher_t('watcher.try')) . '</span> ' . watcher_h($note['do']) . '</p>';
    }
    $work = watcher_work_text($note);
    if ($work !== '') {
        echo '<p class="wt-work">' . watcher_h($work) . '</p>';
    }
    $stateLine = watcher_state_line($note);
    if ($stateLine !== '') {
        echo '<p class="wt-state wt-state-' . watcher_h($status) . '">' . watcher_h($stateLine) . '</p>';
    }
    if (!empty($note['knowledge_id'])) {
        $kStatus = watcher_knowledge_state((int)$note['knowledge_id']);
        if ($status === 'explained') {
            $kKey = 'watcher.explained_note';
        } elseif ($kStatus !== 'confirmed') {
            $kKey = 'watcher.explained_ended'; // revoked or expired: the next check decides again
        } elseif (!empty($note['protected'])) {
            $kKey = 'watcher.explained_protected';
        } else {
            $kKey = 'watcher.explained_contradicted';
        }
        $kHref = watcher_href(['view' => 'learned'], 'k-' . (int)$note['knowledge_id']);
        echo '<p class="wt-explained">' . watcher_h(watcher_t($kKey))
            . ' <a href="' . watcher_h($kHref) . '">' . watcher_h(watcher_t('watcher.explained_link')) . '</a></p>';
    }
    if ($kind === 'question') {
        watcher_render_answer($note);
    }
    watcher_render_how($note, $rule, !empty($opt['history']));

    if ($kind !== 'activity') {
        echo '<form class="wt-note-form" method="post" action="watcher.php" data-watcher-form>' . watcher_note_hidden($note);
        if ($kind === 'question' && $visible) {
            echo '<fieldset class="wt-answer"><legend>' . watcher_h(watcher_t($answered ? 'watcher.q.change_answer' : 'watcher.answer_label')) . '</legend>';
            echo '<p class="wt-hint">' . watcher_h(watcher_t('watcher.q.what_changes')) . '</p>';
            if ($memory) {
                watcher_render_choices('c' . $id);
            }
            echo '<label class="wt-field" for="answer-' . $id . '">' . watcher_h(watcher_t('watcher.q.text_label')) . '</label>';
            echo '<textarea id="answer-' . $id . '" name="answer" rows="2" maxlength="1000" data-draft="note:' . $id . '" placeholder="'
                . watcher_h(watcher_t('watcher.answer_placeholder')) . '"></textarea>';
            watcher_render_apply('a' . $id);
            echo '<button type="submit" name="note_action" value="answer" class="wt-btn wt-btn-primary">'
                . watcher_h(watcher_t('watcher.answer_save')) . '</button>';
            echo '</fieldset>';
        }
        echo '<div class="wt-note-actions">';
        if (!empty($note['link'])) {
            echo '<a class="wt-btn wt-btn-link" href="' . watcher_h($note['link']) . '">' . watcher_h(watcher_t('watcher.open')) . '</a>';
        }
        if ($visible || $status === 'explained') {
            if (($note['feedback'] ?? '') !== 'useful') {
                echo '<button type="submit" name="note_action" value="useful" class="wt-btn wt-btn-useful">' . watcher_h(watcher_t('watcher.act.useful')) . '</button>';
            }
        }
        if ($visible) {
            echo '<button type="submit" name="note_action" value="done" class="wt-btn wt-btn-done">' . watcher_h(watcher_t('watcher.act.done')) . '</button>';
            echo '<details class="wt-menu"><summary class="wt-btn">' . watcher_h(watcher_t('watcher.act.snooze')) . '</summary><div class="wt-menu-body">';
            foreach (BAKERY_WATCHER_SNOOZE_DAYS as $days) {
                echo '<button type="submit" name="note_action" value="snooze:' . (int)$days . '" class="wt-btn">'
                    . watcher_h(watcher_t('watcher.snooze.d' . (int)$days)) . '</button>';
            }
            echo '</div></details>';
            if ($memory) {
                echo '<details class="wt-menu"><summary class="wt-btn">' . watcher_h(watcher_t('watcher.act.work')) . '</summary><div class="wt-menu-body">';
                foreach (BAKERY_WATCHER_WORK_STATES as $state) {
                    echo '<button type="submit" name="note_action" value="work:' . watcher_h($state) . '" class="wt-btn'
                        . (($note['work_state'] ?? '') === $state ? ' is-current' : '') . '">' . watcher_h(watcher_t('watcher.work.' . $state)) . '</button>';
                }
                if (!empty($note['work_state'])) {
                    echo '<button type="submit" name="note_action" value="work:" class="wt-btn">' . watcher_h(watcher_t('watcher.work.clear')) . '</button>';
                }
                echo '</div></details>';
            }
            echo '<details class="wt-menu wt-menu-wide"><summary class="wt-btn wt-btn-not_useful">' . watcher_h(watcher_t('watcher.act.not_useful'))
                . '</summary><div class="wt-menu-body">';
            if ($memory) {
                echo '<label class="wt-field" for="nu-' . $id . '">' . watcher_h(watcher_t('watcher.nu.reason_label')) . '</label>';
                echo '<select id="nu-' . $id . '" name="reason"><option value="">' . watcher_h(watcher_t('watcher.nu.pick')) . '</option>';
                foreach (BAKERY_WATCHER_FEEDBACK_REASONS as $reason) {
                    echo '<option value="' . watcher_h($reason) . '">' . watcher_h(watcher_t('watcher.reason.' . $reason)) . '</option>';
                }
                echo '</select>';
                echo '<p class="wt-hint">' . watcher_h(watcher_t('watcher.nu.scope')) . '</p>';
                echo '<label class="wt-field" for="nun-' . $id . '">' . watcher_h(watcher_t('watcher.nu.note_label')) . '</label>';
                echo '<textarea id="nun-' . $id . '" name="nu_note" rows="2" maxlength="1000" data-draft="nu:' . $id . '"></textarea>';
                watcher_render_apply('n' . $id, 'nu_apply', 'nu_until', 'nu_scope');
            }
            echo '<button type="submit" name="note_action" value="not_useful" class="wt-btn">' . watcher_h(watcher_t('watcher.nu.send')) . '</button>';
            echo '</div></details>';
        } elseif (in_array($status, ['done', 'dismissed', 'cleared'], true)) {
            echo '<button type="submit" name="note_action" value="reopen" class="wt-btn">' . watcher_h(watcher_t('watcher.act.reopen')) . '</button>';
        }
        echo '</div></form>';
    }
    echo '<p class="wt-note-status" role="status" aria-live="polite"></p>';
    echo '</article>';
}

/** A compact card for the Briefing: title, why now, evidence, money, one link, quick actions. */
function watcher_render_compact(array $note): void
{
    $id = (int)$note['id'];
    $kind = (string)$note['kind'];
    $status = (string)$note['status'];
    $isQuestion = $kind === 'question';
    echo '<article class="wt-note wt-note-compact wt-sev-' . (int)$note['severity'] . ' wt-kind-' . watcher_h($kind)
        . '" id="brief-note-' . $id . '" data-note="' . $id . '" data-rev="' . (int)($note['rev'] ?? 0) . '" data-status="' . watcher_h($status) . '">';
    echo '<header class="wt-note-head">';
    if ($isQuestion) {
        echo '<span class="wt-chip wt-chip-kind">' . watcher_h(watcher_kind_label($kind)) . '</span>';
    }
    if (!($isQuestion && ($note['evidence'] ?? '') === 'question')) {
        echo watcher_evidence_chip((string)($note['evidence'] ?? ''));
    }
    if ((int)$note['severity'] === 3 && !$isQuestion) {
        echo '<span class="wt-chip wt-chip-urgent">' . watcher_h(watcher_t('watcher.urgent')) . '</span>';
    }
    if (!empty($note['protected'])) {
        echo '<span class="wt-chip wt-chip-protected">' . watcher_h(watcher_t('watcher.protected')) . '</span>';
    }
    if ($status !== 'open') {
        echo '<span class="wt-chip wt-chip-status">' . watcher_h(watcher_t('watcher.status.' . $status)) . '</span>';
    }
    echo '</header>';
    echo '<h3 class="wt-note-title"><a href="' . watcher_h(watcher_note_href($note)) . '">' . watcher_h($note['title']) . '</a></h3>';
    $reasons = watcher_reasons_text($note['priority_reasons'] ?? []);
    $amount = watcher_amount_text($note);
    if ($reasons !== '' || $amount !== '') {
        echo '<p class="wt-why-now">';
        if ($reasons !== '') {
            echo '<span class="wt-label">' . watcher_h(watcher_t('watcher.why_now_label')) . '</span> ' . watcher_h($reasons);
        }
        if ($amount !== '') {
            echo ($reasons !== '' ? '<br>' : '') . '<span class="wt-amount">' . watcher_h($amount) . '</span>';
        }
        echo '</p>';
    }
    $work = watcher_work_text($note);
    if ($work !== '') {
        echo '<p class="wt-work">' . watcher_h($work) . '</p>';
    }
    echo '<form class="wt-note-form" method="post" action="watcher.php" data-watcher-form>' . watcher_note_hidden($note, true);
    echo '<div class="wt-note-actions">';
    if ($isQuestion) {
        echo '<a class="wt-btn wt-btn-primary" href="' . watcher_h(watcher_note_href($note)) . '">' . watcher_h(watcher_t('watcher.q.answer_now')) . '</a>';
    } elseif (!empty($note['link'])) {
        echo '<a class="wt-btn wt-btn-primary" href="' . watcher_h($note['link']) . '">' . watcher_h(watcher_t('watcher.open')) . '</a>';
    } else {
        echo '<a class="wt-btn" href="' . watcher_h(watcher_note_href($note)) . '">' . watcher_h(watcher_t('watcher.details')) . '</a>';
    }
    if (in_array($status, ['open', 'snoozed'], true)) {
        if (!$isQuestion) {
            echo '<button type="submit" name="note_action" value="done" class="wt-btn wt-btn-done">' . watcher_h(watcher_t('watcher.act.done')) . '</button>';
            if (!empty(watcher_page()['memory']) && empty($note['work_state'])) {
                echo '<button type="submit" name="note_action" value="work:acknowledged" class="wt-btn">' . watcher_h(watcher_t('watcher.act.on_it')) . '</button>';
            }
        }
        echo '<button type="submit" name="note_action" value="snooze:1" class="wt-btn">' . watcher_h(watcher_t('watcher.act.tomorrow')) . '</button>';
    }
    echo '</div></form>';
    echo '<p class="wt-note-status" role="status" aria-live="polite"></p>';
    echo '</article>';
}

/** A one-line row for the shorter Briefing lists. */
function watcher_render_row(array $note, bool $withDay = false): void
{
    echo '<li class="wt-row">';
    echo '<a class="wt-row-title" href="' . watcher_h(watcher_note_href($note)) . '">' . watcher_h($note['title'] ?? '') . '</a>';
    $meta = [];
    if ($withDay && !empty($note['act_by'])) {
        $meta[] = watcher_h(watcher_day($note['act_by']));
    }
    $window = (string)($note['window'] ?? '');
    if ($window !== '' && $window !== 'anytime' && in_array($window, BAKERY_WATCHER_WINDOWS, true)) {
        $meta[] = watcher_h(watcher_t('watcher.window.' . $window));
    }
    $amount = watcher_amount_text($note);
    if ($amount !== '') {
        $meta[] = watcher_h($amount);
    }
    echo '<span class="wt-row-meta">' . watcher_evidence_chip((string)($note['evidence'] ?? ''))
        . ((int)($note['severity'] ?? 1) === 3 && ($note['kind'] ?? '') !== 'question' ? '<span class="wt-chip wt-chip-urgent">' . watcher_h(watcher_t('watcher.urgent')) . '</span>' : '')
        . ($meta ? ' ' . implode(' · ', $meta) : '') . '</span>';
    echo '</li>';
}

/** A count that opens the list it counts. */
function watcher_count_link(int $n, string $href, string $label = ''): string
{
    return '<a class="wt-num" href="' . watcher_h($href) . '"' . ($label !== '' ? ' aria-label="' . watcher_h($label) . '"' : '') . '>' . $n . '</a>';
}

/** Findings grouped by routine: the most important routine first, its top 3 shown, the rest folded. */
function watcher_render_grouped(array $notes): void
{
    $groups = [];
    foreach ($notes as $note) {
        $groups[(string)$note['rule_id']][] = $note; // rows arrive best first, so groups do too
    }
    foreach ($groups as $ruleNotes) {
        $count = count($ruleNotes);
        echo '<section class="wt-group">';
        if ($count > 1) {
            echo '<h3 class="wt-group-head">' . watcher_h($ruleNotes[0]['name']) . ' <span class="wt-count">' . $count . '</span></h3>';
        }
        echo '<div class="wt-feed">';
        foreach (array_slice($ruleNotes, 0, 3) as $note) {
            watcher_render_note($note, ['history' => (int)$note['id'] === (int)($_GET['history'] ?? 0)]);
        }
        echo '</div>';
        if ($count > 3) {
            echo '<details class="wt-more"><summary>' . watcher_h(watcher_t('watcher.more', ['n' => $count - 3])) . '</summary><div class="wt-feed">';
            foreach (array_slice($ruleNotes, 3) as $note) {
                watcher_render_note($note, ['history' => (int)$note['id'] === (int)($_GET['history'] ?? 0)]);
            }
            echo '</div></details>';
        }
        echo '</section>';
    }
}

/** Questions of one routine with an "answer all of these" form. */
function watcher_render_question_group(string $ruleId, array $group): void
{
    $count = count($group);
    $slug = preg_replace('/[^a-z0-9_]/', '', $ruleId);
    echo '<section class="wt-group" data-bulk-group="' . watcher_h($slug) . '">';
    echo '<h3 class="wt-group-head">' . watcher_h($group[0]['name']) . ' <span class="wt-count">' . $count . '</span></h3>';
    if ($count > 1) {
        echo '<details class="wt-bulk"><summary class="wt-btn">' . watcher_h(watcher_t('watcher.q.bulk_open', ['n' => $count])) . '</summary>';
        echo '<form class="wt-bulk-form" method="post" action="watcher.php" data-watcher-form data-bulk>';
        echo bakery_csrf_field() . '<input type="hidden" name="action" value="note_bulk">'
            . '<input type="hidden" name="back" value="' . watcher_h(watcher_url()) . '">';
        foreach ($group as $note) {
            echo '<input type="hidden" name="note_ids[]" value="' . (int)$note['id'] . '">'
                . '<input type="hidden" name="revs[]" value="' . (int)($note['rev'] ?? 0) . '" data-rev-for="' . (int)$note['id'] . '">';
        }
        echo '<fieldset class="wt-answer"><legend>' . watcher_h(watcher_t('watcher.q.bulk_legend', ['n' => $count])) . '</legend>';
        if (!empty(watcher_page()['memory'])) {
            watcher_render_choices('g-' . $slug);
        }
        echo '<label class="wt-field" for="ga-' . watcher_h($slug) . '">' . watcher_h(watcher_t('watcher.q.text_label')) . '</label>';
        echo '<textarea id="ga-' . watcher_h($slug) . '" name="answer" rows="2" maxlength="1000" data-draft="group:' . watcher_h($slug) . '"></textarea>';
        watcher_render_apply('g-' . $slug);
        echo '<button type="submit" name="note_action" value="answer" class="wt-btn wt-btn-primary">'
            . watcher_h(watcher_t('watcher.q.bulk_save', ['n' => $count])) . '</button>';
        echo '</fieldset><p class="wt-note-status" role="status" aria-live="polite"></p></form></details>';
    }
    echo '<div class="wt-feed">';
    foreach ($group as $note) {
        watcher_render_note($note, ['history' => (int)$note['id'] === (int)($_GET['history'] ?? 0)]);
    }
    echo '</div></section>';
}

/** One owner explanation, with administrator actions. */
function watcher_render_knowledge(array $k, array $explains, array $annotated): void
{
    $page = watcher_page();
    $id = (int)$k['id'];
    $status = (string)$k['status'];
    $today = bakery_watcher_context()['params']['today'];
    $expired = $status === 'confirmed' && !empty($k['valid_until']) && (string)$k['valid_until'] < $today;
    $shown = $expired ? 'expired' : $status;
    echo '<article class="wt-k wt-k-' . watcher_h($shown) . '" id="k-' . $id . '" data-k="' . $id . '" data-rev="' . (int)$k['rev'] . '">';
    echo '<header class="wt-note-head"><span class="wt-chip wt-k-status">' . watcher_h(watcher_t('watcher.k_status.' . $shown)) . '</span>';
    echo '<span class="wt-chip wt-chip-kind">' . watcher_h(watcher_t('watcher.k_kind.' . $k['kind'])) . '</span></header>';
    echo '<dl class="wt-k-facts">';
    echo '<div><dt>' . watcher_h(watcher_t('watcher.k.applies_to')) . '</dt><dd>' . watcher_h(watcher_scope_text($k)) . '</dd></div>';
    echo '<div><dt>' . watcher_h(watcher_t('watcher.k.covers')) . '</dt><dd>' . watcher_h(watcher_coverage_text($k)) . '</dd></div>';
    echo '<div><dt>' . watcher_h(watcher_t('watcher.k.dates')) . '</dt><dd>' . watcher_h(watcher_t(empty($k['valid_until']) ? 'watcher.k.from_open' : 'watcher.k.from_until',
        ['from' => watcher_day($k['valid_from'] ?? $k['proposed_at']), 'until' => watcher_day($k['valid_until'] ?? '')])) . '</dd></div>';
    $who = [];
    if (!empty($k['proposed_by_user_id'])) {
        $who[] = watcher_t('watcher.k.proposed_by', ['person' => watcher_user_name($k['proposed_by_user_id']), 'day' => watcher_day($k['proposed_at'])]);
    }
    if (!empty($k['confirmed_at'])) {
        $who[] = watcher_t('watcher.k.confirmed_by', ['person' => watcher_user_name($k['confirmed_by_user_id'] ?? 0) ?: '?', 'day' => watcher_day($k['confirmed_at'])]);
    }
    if (!empty($k['revoked_at'])) {
        $who[] = watcher_t('watcher.k.revoked_by', ['person' => watcher_user_name($k['revoked_by_user_id'] ?? 0) ?: '?', 'day' => watcher_day($k['revoked_at'])]);
    }
    if ($who !== []) {
        echo '<div><dt>' . watcher_h(watcher_t('watcher.k.who')) . '</dt><dd>' . watcher_h(implode(' · ', $who)) . '</dd></div>';
    }
    echo '</dl>';
    if (trim((string)($k['note_text'] ?? '')) !== '') {
        // The owner's own words: shown as text, never interpreted.
        echo '<blockquote class="wt-text wt-k-text">' . watcher_h((string)$k['note_text']) . '</blockquote>';
    }
    $n = (int)($explains[$id] ?? 0);
    echo '<p class="wt-k-explains">';
    echo $n > 0
        ? watcher_count_link($n, watcher_href(['view' => 'learned', 'k' => (string)$id], 'explained')) . ' '
            . watcher_h(watcher_t($n === 1 ? 'watcher.k.explains_one' : 'watcher.k.explains'))
        : watcher_h(watcher_t('watcher.k.explains_none'));
    if (!empty($annotated[$id])) {
        echo ' · ' . watcher_h(watcher_t('watcher.k.annotates', ['n' => (int)$annotated[$id]]));
    }
    if (!empty($k['source_note_id'])) {
        echo ' · <a href="' . watcher_h(watcher_href(['view' => 'findings', 'list' => 'all'], 'note-' . (int)$k['source_note_id'])) . '">'
            . watcher_h(watcher_t('watcher.k.source')) . '</a>';
    }
    echo '</p>';
    if (!empty($page['is_admin']) && in_array($status, ['proposed', 'confirmed'], true)) {
        echo '<form class="wt-k-form" method="post" action="watcher.php" data-watcher-form>' . bakery_csrf_field()
            . '<input type="hidden" name="action" value="knowledge"><input type="hidden" name="k_id" value="' . $id . '">'
            . '<input type="hidden" name="rev" value="' . (int)$k['rev'] . '">'
            . '<input type="hidden" name="back" value="' . watcher_h(watcher_url()) . '">';
        echo '<div class="wt-note-actions">';
        if ($status === 'proposed') {
            echo '<button type="submit" name="k_action" value="confirm" class="wt-btn wt-btn-primary">' . watcher_h(watcher_t('watcher.k.confirm')) . '</button>';
        } else {
            echo '<button type="submit" name="k_action" value="reconfirm" class="wt-btn">' . watcher_h(watcher_t('watcher.k.reconfirm')) . '</button>';
        }
        echo '<label class="wt-until" for="ku-' . $id . '">' . watcher_h(watcher_t('watcher.k.until_label'))
            . ' <input type="date" id="ku-' . $id . '" name="until" value="' . watcher_h((string)($k['valid_until'] ?? '')) . '"></label>';
        echo '<button type="submit" name="k_action" value="until" class="wt-btn">' . watcher_h(watcher_t('watcher.k.set_until')) . '</button>';
        echo '<button type="submit" name="k_action" value="revoke" class="wt-btn wt-btn-not_useful">' . watcher_h(watcher_t('watcher.k.revoke')) . '</button>';
        echo '</div></form>';
    }
    echo '<p class="wt-note-status" role="status" aria-live="polite"></p>';
    echo '</article>';
}

function watcher_render_journal_line(array $line): void
{
    $outcome = (string)$line['outcome'];
    echo '<li class="wt-j wt-j-' . watcher_h($outcome) . '">';
    echo '<span class="wt-j-time">' . watcher_h(watcher_ago((int)$line['age_min'])) . '</span>';
    echo '<span class="wt-j-outcome">' . watcher_h(watcher_outcome_label($line)) . '</span> ';
    if ($outcome === 'person') {
        $who = watcher_user_name($line['user_id'] ?? 0);
        echo '<span class="wt-j-text">' . watcher_h(($who !== '' ? $who . ': ' : '') . watcher_person_action_text((string)$line['detail']));
        if (!empty($line['note_title'])) {
            echo ' · ' . watcher_h($line['note_title']);
        }
        echo '</span>';
    } elseif (!empty($line['title'])) {
        echo '<span class="wt-j-text">' . watcher_h($line['title']);
        if (!empty($line['before']) && $line['before'] !== $line['title']) {
            echo '<span class="wt-before">' . watcher_h(watcher_t('watcher.history.before', ['text' => $line['before']])) . '</span>';
        }
        if (!empty($line['current_numbers'])) {
            echo ' <span class="wt-muted">' . watcher_h(watcher_t('watcher.history.current_numbers')) . '</span>';
        }
        echo '</span>';
    } else {
        $detail = (string)($line['detail'] ?? '');
        $text = $outcome === 'checked'
            ? watcher_t('watcher.journal.checked', ['name' => $line['name'] ?? $line['rule_id'], 'hits' => (int)$line['hits'], 'ms' => (int)$line['ms']])
            : watcher_t('watcher.journal.other', ['name' => $line['name'] ?? $line['rule_id'], 'detail' => $detail]);
        echo '<span class="wt-j-text">' . watcher_h($text) . '</span>';
        if ($outcome === 'checked' && $detail !== '' && $detail !== 'nothing found' && $detail !== 'unchanged') {
            echo ' <span class="wt-j-detail">(' . watcher_h($detail) . ')</span>';
        }
    }
    echo '</li>';
}

/** The one-line monitoring strip: honest about stale or partial coverage. */
function watcher_render_health_strip(?array $health): void
{
    if ($health === null) {
        return;
    }
    $parts = [];
    $warn = false;
    $last = $health['last_pass'] ?? null;
    if ($last === null) {
        $parts[] = watcher_h(watcher_t('watcher.health.no_pass'));
        $warn = true;
    } else {
        $parts[] = watcher_h(watcher_t('watcher.health.last_pass', ['ago' => watcher_ago_s($health['last_pass_age_s'] ?? $last['age_s'])]));
        if (!empty($health['stale'])) {
            $parts[] = '<strong>' . watcher_h(watcher_t('watcher.health.stale')) . '</strong>';
            $warn = true;
        }
    }
    $problems = [];
    foreach (['failing', 'overdue', 'never', 'unavailable', 'muted'] as $state) {
        $n = (int)($health[$state] ?? 0);
        if ($n > 0) {
            $problems[] = watcher_count_link($n, watcher_href(['view' => 'routines', 'health' => $state])) . ' '
                . watcher_h(watcher_t('watcher.health.n_' . $state));
            if (in_array($state, ['failing', 'overdue', 'never'], true)) {
                $warn = true;
            }
        }
    }
    if (!empty($health['interrupted'])) {
        $problems[] = watcher_h(watcher_t('watcher.health.interrupted', ['n' => (int)$health['interrupted']]));
        $warn = true;
    }
    if ($problems === [] && !$warn) {
        $parts[] = watcher_h(watcher_t('watcher.health.all_ok', ['total' => (int)$health['total']]));
    } else {
        $parts = array_merge($parts, $problems);
    }
    if (!empty($health['partial_recent'])) {
        $parts[] = '<span class="wt-muted">' . watcher_h(watcher_t('watcher.health.partial', ['n' => (int)$health['partial_recent']])) . '</span>';
    }
    echo '<p class="wt-health ' . ($warn ? 'is-warn' : 'is-ok') . '" role="status"><span class="wt-health-dot" aria-hidden="true"></span> '
        . implode(' · ', $parts) . ' · <a href="' . watcher_h(watcher_href(['view' => 'routines'])) . '">' . watcher_h(watcher_t('watcher.tab.routines')) . '</a></p>';
}

/** Filter chips for the Findings tab: one removable chip per active filter. */
function watcher_active_filters(array $q): array
{
    $chips = [];
    $labels = [
        'list' => fn() => $q['list'] === 'all' ? watcher_t('watcher.filter.with_questions') : '',
        'domain' => fn() => watcher_domain_label($q['domain']),
        'kind' => fn() => watcher_kind_label($q['kind']),
        'evidence' => fn() => watcher_t('watcher.evidence.' . $q['evidence']),
        'group' => fn() => watcher_t('watcher.group.' . $q['group']),
        'urgent' => fn() => watcher_t('watcher.filter.urgent_only'),
        'due' => fn() => watcher_t('watcher.due.' . $q['due']),
        'set' => fn() => watcher_t('watcher.brief.opportunities'),
        'entity' => function () use ($q) {
            [$type, $id] = explode(':', $q['entity'], 2);
            return watcher_entity_name($type, $id);
        },
        'q' => fn() => '"' . $q['q'] . '"',
    ];
    foreach ($labels as $key => $label) {
        $text = ($q[$key] ?? '') !== '' ? $label() : '';
        if ($text !== '') {
            $chips[] = ['label' => $text, 'href' => watcher_url([$key => ''])];
        }
    }
    return $chips;
}

/* ---------------------------------------------------------------------
 * The page
 * ------------------------------------------------------------------- */

$page_title = bakery_t('page.watcher');
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/nav.php';
$lastPass = $health['last_pass'] ?? null;
$tabCounts = [
    'findings' => ['open_count', $counts['open_count'] ?? 0],
    'questions' => ['question_count', $counts['question_count'] ?? 0],
    'learned' => ['proposed_count', $counts['proposed_count'] ?? 0],
];
$jsMessages = [
    'saving' => bakery_t('watcher.js.saving'),
    'error' => bakery_t('watcher.error.generic'),
    'network' => bakery_t('watcher.error.network'),
    'undo' => bakery_t('watcher.js.undo'),
    'undone' => bakery_t('watcher.result.reopened'),
    'loading' => bakery_t('watcher.js.loading'),
    'load_error' => bakery_t('watcher.error.load'),
    'draft_kept' => bakery_t('watcher.js.draft_kept'),
];
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/watcher.css'); ?>">
<main class="wt-page" id="watcher" data-latest="<?php echo (int)$latestJournalId; ?>" data-view="<?php echo watcher_h($view); ?>"
      data-msgs="<?php echo watcher_h(json_encode($jsMessages, JSON_UNESCAPED_UNICODE)); ?>">
  <header class="wt-top">
    <div>
      <h1><?php bakery_te('watcher.heading'); ?></h1>
      <p class="wt-sub"><?php bakery_te('watcher.subheading'); ?></p>
    </div>
    <div class="wt-pulse">
      <?php if ($watcherReady): ?>
        <span class="wt-dot<?php echo (!empty($health['stale']) || $lastPass === null) ? ' is-stale' : ''; ?>" aria-hidden="true"></span>
        <span id="wt-pulse-text"><?php
          echo $lastPass
              ? watcher_h(watcher_t('watcher.last_pass', [
                  'ago' => watcher_ago_s($lastPass['age_s']),
                  'rules' => (int)$lastPass['rules_run'],
                  'ms' => (int)$lastPass['total_ms'],
              ]))
              : watcher_h(watcher_t('watcher.no_pass_yet'));
        ?></span>
        <?php if ($watcherIsAdmin): ?>
        <form method="post" action="watcher.php" class="wt-inline" data-watcher-form data-reload>
          <?php echo bakery_csrf_field(); ?>
          <input type="hidden" name="action" value="run_now">
          <input type="hidden" name="back" value="<?php echo watcher_h(watcher_url()); ?>">
          <button type="submit" class="wt-btn"><?php bakery_te('watcher.run_now'); ?></button>
          <span class="wt-note-status" role="status" aria-live="polite"></span>
        </form>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </header>

  <?php if (!$watcherReady): ?>
    <div class="wt-empty"><?php bakery_te('watcher.not_installed'); ?></div>
  <?php else: ?>
  <nav class="wt-tabs" aria-label="<?php bakery_te('watcher.tabs_label'); ?>">
    <?php foreach (WATCHER_TABS as $tab):
        $active = $tab === $view || ($tab === 'brief' && $view === 'now');
        [$countKey, $countValue] = $tabCounts[$tab] ?? ['', 0];
    ?>
      <a href="<?php echo watcher_h(watcher_href(['view' => $tab])); ?>"
         class="<?php echo $active ? 'is-active' : ''; ?>" <?php echo $active ? 'aria-current="page"' : ''; ?>>
        <?php bakery_te('watcher.tab.' . $tab); ?>
        <?php if ($countKey !== ''): ?><span class="wt-count" data-hide-zero data-count-key="<?php echo watcher_h($countKey); ?>"<?php echo (int)$countValue > 0 ? '' : ' hidden'; ?>><?php echo (int)$countValue; ?></span><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </nav>

  <div id="wt-fresh" class="wt-fresh" role="status" aria-live="polite" hidden>
    <a href="<?php echo watcher_h(watcher_url()); ?>"><?php bakery_te('watcher.fresh'); ?></a>
  </div>

  <section class="wt-main" id="wt-main">
  <?php if ($loadError): ?>
    <p class="wt-empty wt-error-box" role="alert"><?php bakery_te('watcher.error.load'); ?></p>

  <?php elseif ($view === 'brief' && $brief !== null):
      $urgentCount = (int)($counts['urgent_count'] ?? 0);
      watcher_render_health_strip($health);
  ?>
    <div class="wt-brief">
      <section class="wt-sec wt-decide" aria-labelledby="wt-h-decide">
        <h2 id="wt-h-decide"><?php bakery_te('watcher.brief.decide'); ?></h2>
        <?php if ($brief['decide'] === []): ?>
          <p class="wt-empty"><?php bakery_te(!empty($health['stale']) ? 'watcher.brief.decide_none_stale' : 'watcher.brief.decide_none'); ?></p>
        <?php else: ?>
          <div class="wt-cards"><?php foreach ($brief['decide'] as $note) { watcher_render_compact($note); } ?></div>
        <?php endif; ?>
        <?php if ((int)$brief['urgent_extra'] > 0): ?>
          <p class="wt-more-line"><?php echo watcher_h(watcher_t((int)$brief['urgent_extra'] === 1 ? 'watcher.brief.urgent_extra_one' : 'watcher.brief.urgent_extra', ['n' => (int)$brief['urgent_extra']])); ?>
            <?php echo watcher_count_link($urgentCount, watcher_href(['view' => 'findings', 'urgent' => '1'])); ?> <?php bakery_te('watcher.brief.urgent_all'); ?></p>
        <?php elseif ($urgentCount > 0): ?>
          <p class="wt-more-line"><?php echo watcher_count_link($urgentCount, watcher_href(['view' => 'findings', 'urgent' => '1'])); ?> <?php bakery_te('watcher.brief.urgent_all'); ?></p>
        <?php endif; ?>
      </section>

      <section class="wt-sec" aria-labelledby="wt-h-deadline">
        <h2 id="wt-h-deadline"><?php bakery_te('watcher.brief.deadline'); ?></h2>
        <?php if ($brief['deadlines']['today'] === [] && $brief['deadlines']['tomorrow'] === []): ?>
          <p class="wt-muted"><?php bakery_te('watcher.brief.deadline_none'); ?></p>
        <?php endif; ?>
        <?php foreach (['today', 'tomorrow'] as $bucket): $list = $brief['deadlines'][$bucket]; if ($list === []) { continue; } ?>
          <h3 class="wt-sub-head"><?php bakery_te('watcher.due.' . $bucket); ?>
            <?php echo watcher_count_link(count($list), watcher_href(['view' => 'findings', 'list' => 'all', 'due' => $bucket])); ?></h3>
          <ul class="wt-rows"><?php foreach (array_slice($list, 0, 6) as $note) { watcher_render_row($note); } ?></ul>
          <?php if (count($list) > 6): ?>
            <p class="wt-more-line"><a href="<?php echo watcher_h(watcher_href(['view' => 'findings', 'list' => 'all', 'due' => $bucket])); ?>"><?php echo watcher_h(watcher_t('watcher.brief.see_all', ['n' => count($list)])); ?></a></p>
          <?php endif; ?>
        <?php endforeach; ?>
      </section>

      <section class="wt-sec" aria-labelledby="wt-h-since">
        <h2 id="wt-h-since"><?php bakery_te('watcher.brief.since'); ?></h2>
        <?php $since = $brief['since']; ?>
        <?php if (!empty($since['first_visit'])): ?>
          <p class="wt-muted"><?php bakery_te('watcher.since.first'); ?></p>
        <?php elseif (array_sum($since['counts']) === 0): ?>
          <p class="wt-muted"><?php bakery_te('watcher.since.nothing'); ?></p>
        <?php else: ?>
          <ul class="wt-since-counts">
            <?php foreach (['new', 'worse', 'better', 'back', 'resolved'] as $bucket): ?>
              <li class="wt-since-<?php echo $bucket; ?>"><strong><?php echo (int)$since['counts'][$bucket]; ?></strong> <?php bakery_te('watcher.since.' . $bucket); ?></li>
            <?php endforeach; ?>
          </ul>
          <?php foreach (['new', 'worse', 'back', 'better', 'resolved'] as $bucket): if ($since[$bucket] === []) { continue; } ?>
            <h3 class="wt-sub-head"><?php bakery_te('watcher.since.' . $bucket); ?></h3>
            <ul class="wt-rows">
              <?php foreach ($since[$bucket] as $item): ?>
                <li class="wt-row"><a class="wt-row-title" href="<?php echo watcher_h(watcher_note_href(['id' => $item['note_id'], 'status' => $item['status']])); ?>"><?php echo watcher_h($item['title']); ?></a></li>
              <?php endforeach; ?>
            </ul>
            <?php if ((int)$since['counts'][$bucket] > count($since[$bucket])): ?>
              <p class="wt-more-line"><a href="<?php echo watcher_h(watcher_href(['view' => 'reasoning'])); ?>"><?php echo watcher_h(watcher_t('watcher.since.more', ['n' => (int)$since['counts'][$bucket] - count($since[$bucket])])); ?></a></p>
            <?php endif; ?>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>

      <section class="wt-sec" aria-labelledby="wt-h-today">
        <h2 id="wt-h-today"><?php bakery_te('watcher.brief.today'); ?>
          <?php echo watcher_count_link((int)($counts['now_count'] ?? 0), watcher_href(['view' => 'now'])); ?></h2>
        <?php if ($brief['today'] === []): ?>
          <p class="wt-muted"><?php bakery_te('watcher.now.quiet'); ?></p>
        <?php else: ?>
          <ul class="wt-rows wt-rows-plain">
            <?php foreach (array_slice($brief['today'], 0, 6) as $note): ?>
              <li class="wt-row"><span class="wt-row-title"><?php echo watcher_h($note['title']); ?></span></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>

      <section class="wt-sec" aria-labelledby="wt-h-coming">
        <h2 id="wt-h-coming"><?php bakery_te('watcher.brief.coming'); ?>
          <?php echo watcher_count_link((int)$brief['upcoming_count'], watcher_href(['view' => 'findings', 'list' => 'all', 'due' => 'coming'])); ?></h2>
        <?php if ($brief['upcoming'] === []): ?>
          <p class="wt-muted"><?php bakery_te('watcher.brief.coming_none'); ?></p>
        <?php else: ?>
          <ul class="wt-rows"><?php foreach ($brief['upcoming'] as $note) { watcher_render_row($note, true); } ?></ul>
        <?php endif; ?>
      </section>

      <section class="wt-sec wt-sec-wide" aria-labelledby="wt-h-inv">
        <h2 id="wt-h-inv"><?php bakery_te('watcher.brief.investigations'); ?></h2>
        <?php if ($brief['investigations'] === []): ?>
          <p class="wt-muted"><?php bakery_te('watcher.inv.none'); ?></p>
        <?php else: ?>
          <p class="wt-hint"><?php bakery_te('watcher.inv.intro'); ?></p>
          <div class="wt-inv-grid">
          <?php foreach ($brief['investigations'] as $inv):
              $theme = in_array($inv['theme'], BAKERY_WATCHER_GROUPS, true) ? $inv['theme'] : 'mixed';
          ?>
            <article class="wt-inv">
              <header class="wt-inv-head">
                <h3><?php echo watcher_h($inv['name']); ?></h3>
                <span class="wt-chip"><?php bakery_te('watcher.inv.type.' . ($inv['type'] === 'driver' ? 'driver' : 'customer')); ?></span>
              </header>
              <p class="wt-muted"><?php echo watcher_h(watcher_t('watcher.inv.routines_' . ($inv['type'] === 'driver' ? 'driver' : 'customer'), ['n' => (int)$inv['routines']])); ?></p>
              <p class="wt-label"><?php bakery_te('watcher.inv.observed'); ?></p>
              <ul class="wt-rows wt-rows-plain">
                <?php foreach (array_slice($inv['notes'], 0, 4) as $member): ?>
                  <li class="wt-row"><a class="wt-row-title" href="<?php echo watcher_h(watcher_note_href($member)); ?>"><?php echo watcher_h($member['title']); ?></a> <?php echo watcher_evidence_chip((string)($member['evidence'] ?? '')); ?></li>
                <?php endforeach; ?>
              </ul>
              <?php if (count($inv['notes']) > 4): ?><p class="wt-muted"><?php echo watcher_h(watcher_t('watcher.inv.more', ['n' => count($inv['notes']) - 4])); ?></p><?php endif; ?>
              <p><span class="wt-label"><?php bakery_te('watcher.inv.may'); ?></span> <?php bakery_te('watcher.inv.may.' . $theme); ?></p>
              <p><span class="wt-label"><?php bakery_te('watcher.inv.check'); ?></span> <?php bakery_te('watcher.inv.check.' . $theme); ?></p>
              <?php if ($inv['largest_amount'] !== null): ?>
                <p class="wt-amount"><?php echo watcher_h(watcher_t('watcher.inv.largest', ['amount' => watcher_money($inv['largest_amount'])])); ?></p>
              <?php endif; ?>
              <p class="wt-inv-links">
                <a class="wt-btn" href="<?php echo watcher_h($inv['link']); ?>"><?php bakery_te('watcher.inv.open_' . ($inv['type'] === 'driver' ? 'driver' : 'customer')); ?></a>
                <a class="wt-btn" href="<?php echo watcher_h(watcher_href(['view' => 'findings', 'list' => 'all', 'entity' => $inv['type'] . ':' . (int)$inv['id']])); ?>"><?php bakery_te('watcher.inv.findings'); ?></a>
              </p>
            </article>
          <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>

      <section class="wt-sec" aria-labelledby="wt-h-opp">
        <h2 id="wt-h-opp"><?php bakery_te('watcher.brief.opportunities'); ?>
          <?php echo watcher_count_link((int)$brief['opportunity_count'], watcher_href(['view' => 'findings', 'list' => 'all', 'set' => 'opportunities'])); ?></h2>
        <?php if ($brief['opportunities'] === []): ?>
          <p class="wt-muted"><?php bakery_te('watcher.brief.opportunities_none'); ?></p>
        <?php else: ?>
          <ul class="wt-rows"><?php foreach ($brief['opportunities'] as $note) { watcher_render_row($note); } ?></ul>
        <?php endif; ?>
      </section>

      <section class="wt-sec" aria-labelledby="wt-h-good">
        <h2 id="wt-h-good"><?php bakery_te('watcher.brief.good'); ?>
          <?php echo watcher_count_link((int)$brief['good_count'], watcher_href(['view' => 'done', 'recent' => '7'])); ?></h2>
        <?php if ($brief['good'] === []): ?>
          <p class="wt-muted"><?php bakery_te('watcher.brief.good_none'); ?></p>
        <?php else: ?>
          <ul class="wt-rows">
            <?php foreach ($brief['good'] as $note): ?>
              <li class="wt-row"><a class="wt-row-title" href="<?php echo watcher_h(watcher_note_href($note)); ?>"><?php echo watcher_h($note['title']); ?></a>
                <span class="wt-row-meta"><span class="wt-chip wt-chip-good"><?php bakery_te($note['status'] === 'done' ? 'watcher.good.done_gone' : 'watcher.good.gone'); ?></span>
                <?php echo watcher_h(watcher_ago($note['cleared_min'] === null ? null : (int)$note['cleared_min'])); ?></span></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>
    </div>

  <?php elseif ($view === 'findings'):
      $chips = watcher_active_filters($query);
      $findingLists = ['' => ['watcher.flist.open', 'open_count'], 'waiting' => ['watcher.flist.waiting', 'waiting_count'],
          'snoozed' => ['watcher.flist.snoozed', 'snoozed_count']];
  ?>
    <nav class="wt-subtabs" aria-label="<?php bakery_te('watcher.flist.label'); ?>">
      <?php foreach ($findingLists as $listKey => [$labelKey, $countKey]): $on = $query['list'] === $listKey; ?>
        <a href="<?php echo watcher_h(watcher_href(['view' => 'findings', 'list' => $listKey])); ?>" class="<?php echo $on ? 'is-active' : ''; ?>" <?php echo $on ? 'aria-current="page"' : ''; ?>>
          <?php bakery_te($labelKey); ?> <span class="wt-count" data-count-key="<?php echo $countKey; ?>"><?php echo (int)($counts[$countKey] ?? 0); ?></span></a>
      <?php endforeach; ?>
    </nav>
    <form class="wt-filters" method="get" action="watcher.php" role="search">
      <input type="hidden" name="view" value="findings">
      <?php foreach (['list', 'set', 'entity'] as $keep): if ($query[$keep] !== ''): ?>
        <input type="hidden" name="<?php echo $keep; ?>" value="<?php echo watcher_h($query[$keep]); ?>">
      <?php endif; endforeach; ?>
      <label class="wt-search" for="wt-q"><span class="wt-sr"><?php bakery_te('watcher.filter.search'); ?></span>
        <input type="search" id="wt-q" name="q" value="<?php echo watcher_h($query['q']); ?>" placeholder="<?php bakery_te('watcher.filter.search'); ?>" maxlength="80"></label>
      <label for="wt-f-domain"><?php bakery_te('watcher.filter.area'); ?>
        <select id="wt-f-domain" name="domain" data-autosubmit>
          <option value=""><?php bakery_te('watcher.filter.all'); ?></option>
          <?php foreach (BAKERY_WATCHER_DOMAINS as $d): ?>
            <option value="<?php echo watcher_h($d); ?>" <?php echo $query['domain'] === $d ? 'selected' : ''; ?>><?php echo watcher_h(watcher_domain_label($d)); ?></option>
          <?php endforeach; ?>
        </select></label>
      <label for="wt-f-kind"><?php bakery_te('watcher.filter.kind'); ?>
        <select id="wt-f-kind" name="kind" data-autosubmit>
          <option value=""><?php bakery_te('watcher.filter.all'); ?></option>
          <?php foreach (array_merge(['risk', 'idea', 'improvement', 'tip'], $query['list'] !== '' ? ['question'] : []) as $k): ?>
            <option value="<?php echo watcher_h($k); ?>" <?php echo $query['kind'] === $k ? 'selected' : ''; ?>><?php echo watcher_h(watcher_kind_label($k)); ?></option>
          <?php endforeach; ?>
        </select></label>
      <?php if ($watcherMemory): ?>
      <label for="wt-f-ev"><?php bakery_te('watcher.filter.evidence'); ?>
        <select id="wt-f-ev" name="evidence" data-autosubmit>
          <option value=""><?php bakery_te('watcher.filter.all'); ?></option>
          <?php foreach (BAKERY_WATCHER_EVIDENCE as $e): ?>
            <option value="<?php echo watcher_h($e); ?>" <?php echo $query['evidence'] === $e ? 'selected' : ''; ?>><?php echo watcher_h(watcher_t('watcher.evidence.' . $e)); ?></option>
          <?php endforeach; ?>
        </select></label>
      <label for="wt-f-due"><?php bakery_te('watcher.filter.due'); ?>
        <select id="wt-f-due" name="due" data-autosubmit>
          <option value=""><?php bakery_te('watcher.filter.any_day'); ?></option>
          <?php foreach (['today', 'tomorrow', 'coming', 'week'] as $d): ?>
            <option value="<?php echo $d; ?>" <?php echo $query['due'] === $d ? 'selected' : ''; ?>><?php echo watcher_h(watcher_t('watcher.due.' . $d)); ?></option>
          <?php endforeach; ?>
        </select></label>
      <label for="wt-f-group"><?php bakery_te('watcher.filter.group'); ?>
        <select id="wt-f-group" name="group" data-autosubmit>
          <option value=""><?php bakery_te('watcher.filter.all'); ?></option>
          <?php foreach (array_diff(BAKERY_WATCHER_GROUPS, ['today_feed']) as $g): ?>
            <option value="<?php echo watcher_h($g); ?>" <?php echo $query['group'] === $g ? 'selected' : ''; ?>><?php echo watcher_h(watcher_t('watcher.group.' . $g)); ?></option>
          <?php endforeach; ?>
        </select></label>
      <?php endif; ?>
      <label class="wt-check" for="wt-f-urgent"><input type="checkbox" id="wt-f-urgent" name="urgent" value="1" data-autosubmit <?php echo $query['urgent'] === '1' ? 'checked' : ''; ?>> <?php bakery_te('watcher.filter.urgent_only'); ?></label>
      <button type="submit" class="wt-btn"><?php bakery_te('watcher.filter.apply'); ?></button>
    </form>
    <p class="wt-result-line" role="status">
      <?php echo watcher_h(watcher_t(count($notes) === 1 ? 'watcher.filter.count_one' : 'watcher.filter.count', ['n' => count($notes)])); ?>
      <?php foreach ($chips as $chip): ?>
        <a class="wt-chip wt-chip-filter" href="<?php echo watcher_h($chip['href']); ?>" aria-label="<?php echo watcher_h(watcher_t('watcher.filter.remove', ['filter' => $chip['label']])); ?>"><?php echo watcher_h($chip['label']); ?> <span aria-hidden="true">×</span></a>
      <?php endforeach; ?>
      <?php if ($chips !== []): ?><a href="<?php echo watcher_h(watcher_href(['view' => 'findings'])); ?>"><?php bakery_te('watcher.filter.clear'); ?></a><?php endif; ?>
    </p>
    <?php if ($notes === []): ?>
      <p class="wt-empty"><?php bakery_te($chips === [] ? 'watcher.empty.ideas' : 'watcher.empty.filtered'); ?></p>
    <?php else: ?>
      <?php watcher_render_grouped($notes); ?>
    <?php endif; ?>

  <?php elseif ($view === 'questions'):
      $qs = $query['qs'] !== '' ? $query['qs'] : 'unanswered';
  ?>
    <nav class="wt-subtabs" aria-label="<?php bakery_te('watcher.q.lists'); ?>">
      <?php foreach (WATCHER_QUESTION_LISTS as $key => $engineView): $on = $key === $qs; ?>
        <a href="<?php echo watcher_h(watcher_href(['view' => 'questions', 'qs' => $key === 'unanswered' ? '' : $key])); ?>" class="<?php echo $on ? 'is-active' : ''; ?>" <?php echo $on ? 'aria-current="page"' : ''; ?>>
          <?php bakery_te('watcher.qs.' . $key); ?> <span class="wt-count"<?php echo ['unanswered' => ' data-count-key="question_count"', 'answered' => ' data-count-key="answered_count"'][$key] ?? ''; ?>><?php echo count($questionLists[$key] ?? []); ?></span></a>
      <?php endforeach; ?>
    </nav>
    <p class="wt-intro"><?php bakery_te('watcher.intro.questions_' . $qs); ?></p>
    <?php if ($notes === []): ?>
      <p class="wt-empty"><?php bakery_te('watcher.empty.questions_' . $qs); ?></p>
    <?php elseif ($qs === 'unanswered'):
        $top = array_slice($notes, 0, 5);
        $rest = array_slice($notes, 5);
    ?>
      <h2><?php bakery_te('watcher.q.top'); ?></h2>
      <div class="wt-feed"><?php foreach ($top as $note) { watcher_render_note($note, ['history' => (int)$note['id'] === $historyFor]); } ?></div>
      <?php if ($rest !== []):
          $byRule = [];
          foreach ($rest as $note) {
              $byRule[(string)$note['rule_id']][] = $note;
          }
          $restOpen = $historyFor > 0 && in_array($historyFor, array_map(static fn($n) => (int)$n['id'], $rest), true);
      ?>
        <details class="wt-more wt-q-rest"<?php echo $restOpen ? ' open' : ''; ?>>
          <summary><?php echo watcher_h(watcher_t('watcher.q.rest', ['n' => count($rest)])); ?></summary>
          <?php foreach ($byRule as $ruleId => $group) { watcher_render_question_group((string)$ruleId, $group); } ?>
        </details>
      <?php endif; ?>
    <?php else: ?>
      <div class="wt-feed"><?php foreach ($notes as $note) { watcher_render_note($note, ['history' => (int)$note['id'] === $historyFor]); } ?></div>
    <?php endif; ?>

  <?php elseif ($view === 'learned'):
      $today = bakery_watcher_context()['params']['today'];
      $sections = ['proposed' => [], 'active' => [], 'ended' => []];
      foreach ($knowledgeRows as $k) {
          $expired = $k['status'] === 'confirmed' && !empty($k['valid_until']) && (string)$k['valid_until'] < $today;
          $bucket = $k['status'] === 'proposed' ? 'proposed' : (($k['status'] === 'confirmed' && !$expired) ? 'active' : 'ended');
          $sections[$bucket][] = $k;
      }
      $kFilter = (int)$query['k'];
      $explainedShown = $kFilter > 0
          ? array_values(array_filter($explainedList, static fn($n) => (int)($n['knowledge_id'] ?? 0) === $kFilter))
          : $explainedList;
  ?>
    <p class="wt-intro"><?php bakery_te($watcherIsAdmin ? 'watcher.intro.learned_admin' : 'watcher.intro.learned'); ?></p>
    <?php if (!$watcherMemory): ?>
      <p class="wt-empty"><?php bakery_te('watcher.learned.not_installed'); ?></p>
    <?php else: ?>
      <?php foreach ($sections as $key => $rows): ?>
        <section class="wt-sec" aria-labelledby="wt-h-k-<?php echo $key; ?>">
          <h2 id="wt-h-k-<?php echo $key; ?>"><?php bakery_te('watcher.learned.' . $key); ?> <span class="wt-count"><?php echo count($rows); ?></span></h2>
          <?php if ($rows === []): ?>
            <p class="wt-muted"><?php bakery_te('watcher.learned.' . $key . '_none'); ?></p>
          <?php else: ?>
            <div class="wt-feed"><?php foreach ($rows as $k) { watcher_render_knowledge($k, $explainsBy, $annotated); } ?></div>
          <?php endif; ?>
        </section>
      <?php endforeach; ?>
      <section class="wt-sec" id="explained" aria-labelledby="wt-h-explained">
        <h2 id="wt-h-explained"><?php bakery_te($kFilter > 0 ? 'watcher.learned.explained_one' : 'watcher.learned.explained'); ?>
          <span class="wt-count"><?php echo count($explainedShown); ?></span></h2>
        <?php if ($kFilter > 0): ?><p><a href="<?php echo watcher_h(watcher_href(['view' => 'learned'], 'explained')); ?>"><?php bakery_te('watcher.learned.explained_all'); ?></a></p><?php endif; ?>
        <?php if ($explainedShown === []): ?>
          <p class="wt-muted"><?php bakery_te('watcher.learned.explained_none'); ?></p>
        <?php else: ?>
          <details class="wt-more"<?php echo $kFilter > 0 ? ' open' : ''; ?>><summary><?php echo watcher_h(watcher_t('watcher.learned.explained_show', ['n' => count($explainedShown)])); ?></summary>
            <div class="wt-feed"><?php foreach ($explainedShown as $note) { watcher_render_note($note); } ?></div>
          </details>
        <?php endif; ?>
      </section>
    <?php endif; ?>

  <?php elseif ($view === 'now'): ?>
    <p><a href="<?php echo watcher_h(watcher_href()); ?>"><?php bakery_te('watcher.back_to_brief'); ?></a></p>
    <h2><?php bakery_te('watcher.now.happening'); ?> <span class="wt-count"><?php echo count($notes); ?></span></h2>
    <?php if ($notes === []): ?>
      <p class="wt-empty"><?php bakery_te('watcher.now.quiet'); ?></p>
    <?php else: ?>
      <div class="wt-feed"><?php foreach ($notes as $note) { watcher_render_note($note); } ?></div>
    <?php endif; ?>

  <?php elseif ($view === 'done'): ?>
    <p class="wt-intro"><?php bakery_te($query['recent'] === '7' ? 'watcher.intro.done_recent' : 'watcher.intro.done'); ?></p>
    <p class="wt-result-line" role="status"><?php echo watcher_h(watcher_t(count($notes) === 1 ? 'watcher.filter.count_one' : 'watcher.filter.count', ['n' => count($notes)])); ?>
      <?php if ($query['recent'] === '7'): ?>
        <a class="wt-chip wt-chip-filter" href="<?php echo watcher_h(watcher_href(['view' => 'done'])); ?>"><?php bakery_te('watcher.filter.recent_good'); ?> <span aria-hidden="true">×</span></a>
      <?php else: ?>
        <a href="<?php echo watcher_h(watcher_href(['view' => 'done', 'recent' => '7'])); ?>"><?php bakery_te('watcher.filter.recent_good'); ?></a>
      <?php endif; ?></p>
    <?php if ($notes === []): ?>
      <p class="wt-empty"><?php bakery_te('watcher.empty.done'); ?></p>
    <?php else: ?>
      <div class="wt-feed"><?php foreach ($notes as $note) { watcher_render_note($note, ['history' => (int)$note['id'] === $historyFor]); } ?></div>
    <?php endif; ?>

  <?php elseif ($view === 'reasoning'): ?>
    <p class="wt-intro"><?php bakery_te('watcher.intro.reasoning'); ?></p>
    <p><a href="<?php echo watcher_h(watcher_url(['quiet' => $query['quiet'] === '1' ? '' : '1'])); ?>"><?php bakery_te($query['quiet'] === '1' ? 'watcher.reasoning.hide_quiet' : 'watcher.reasoning.show_quiet'); ?></a></p>
    <div class="wt-two">
      <div>
        <h2><?php bakery_te('watcher.reasoning.log'); ?></h2>
        <?php if ($journal === []): ?>
          <p class="wt-empty"><?php bakery_te('watcher.reasoning.empty'); ?></p>
        <?php else: ?>
          <ul class="wt-journal"><?php foreach ($journal as $line) { watcher_render_journal_line($line); } ?></ul>
        <?php endif; ?>
      </div>
      <div>
        <h2><?php bakery_te('watcher.reasoning.passes'); ?></h2>
        <div class="wt-table-wrap">
        <table class="wt-table">
          <thead><tr>
            <th scope="col"><?php bakery_te('watcher.col.when'); ?></th><th scope="col"><?php bakery_te('watcher.col.trigger'); ?></th>
            <th scope="col"><?php bakery_te('watcher.col.rules'); ?></th><th scope="col"><?php bakery_te('watcher.col.found'); ?></th><th scope="col"><?php bakery_te('watcher.col.ms'); ?></th>
          </tr></thead>
          <tbody>
          <?php foreach ($runs as $run):
              $runStatus = (string)($run['status'] ?? '');
          ?>
            <tr>
              <td><?php echo watcher_h(watcher_ago_s($run['age_s'])); ?></td>
              <td><?php echo watcher_h(watcher_t('watcher.trigger.' . $run['trigger_kind'])); ?></td>
              <td><?php echo (int)$run['rules_run']; ?><?php if ((int)$run['rules_skipped'] > 0): ?> <span class="wt-muted"><?php echo watcher_h(watcher_t('watcher.run_skipped', ['n' => (int)$run['rules_skipped']])); ?></span><?php endif; ?></td>
              <td><?php echo watcher_h(watcher_t('watcher.run_found', ['new' => (int)$run['notes_new'], 'changed' => (int)$run['notes_changed'], 'cleared' => (int)$run['notes_cleared']])); ?>
                <?php if ((int)$run['errors'] > 0): ?> <span class="wt-error"><?php echo watcher_h(watcher_t('watcher.run_errors', ['n' => (int)$run['errors']])); ?></span><?php endif; ?>
                <?php if (in_array($runStatus, ['partial', 'stopped'], true) || ($run['finished_at'] === null && (int)$run['age_s'] > 120)): ?> <span class="wt-chip wt-chip-warn"><?php bakery_te('watcher.run_status.' . ($runStatus === 'partial' ? 'partial' : 'stopped')); ?></span><?php endif; ?></td>
              <td><?php echo (int)$run['total_ms']; ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      </div>
    </div>

  <?php elseif ($view === 'routines'):
      $byHealth = array_fill_keys(WATCHER_HEALTH_STATES, 0);
      foreach ($board as $r) {
          $byHealth[$r['health']] = ($byHealth[$r['health']] ?? 0) + 1;
      }
      $shownBoard = $query['health'] !== '' ? array_values(array_filter($board, static fn($r) => $r['health'] === $query['health'])) : $board;
  ?>
    <div class="wt-learn">
      <h2><?php bakery_te('watcher.learn.heading'); ?></h2>
      <ol>
        <li><?php bakery_te('watcher.learn.one'); ?></li>
        <li><?php bakery_te('watcher.learn.two'); ?></li>
        <li><?php bakery_te('watcher.learn.three'); ?></li>
      </ol>
    </div>
    <?php watcher_render_health_strip($health); ?>
    <nav class="wt-subtabs" aria-label="<?php bakery_te('watcher.col.health'); ?>">
      <a href="<?php echo watcher_h(watcher_href(['view' => 'routines'])); ?>" class="<?php echo $query['health'] === '' ? 'is-active' : ''; ?>"><?php bakery_te('watcher.filter.all'); ?> <span class="wt-count"><?php echo count($board); ?></span></a>
      <?php foreach (WATCHER_HEALTH_STATES as $state): if (($byHealth[$state] ?? 0) === 0) { continue; } ?>
        <a href="<?php echo watcher_h(watcher_href(['view' => 'routines', 'health' => $state])); ?>" class="<?php echo $query['health'] === $state ? 'is-active' : ''; ?>"><?php bakery_te('watcher.health.state.' . $state); ?> <span class="wt-count"><?php echo (int)$byHealth[$state]; ?></span></a>
      <?php endforeach; ?>
    </nav>
    <div class="wt-table-wrap">
    <table class="wt-table wt-rules">
      <thead><tr>
        <th scope="col"><?php bakery_te('watcher.col.rule'); ?></th><th scope="col"><?php bakery_te('watcher.col.health'); ?></th>
        <th scope="col"><?php bakery_te('watcher.col.area'); ?></th><th scope="col"><?php bakery_te('watcher.col.evidence'); ?></th>
        <th scope="col"><?php bakery_te('watcher.col.fired'); ?></th><th scope="col"><?php bakery_te('watcher.col.open'); ?></th>
        <th scope="col"><?php bakery_te('watcher.col.votes'); ?></th><th scope="col"><span class="wt-sr"><?php bakery_te('watcher.col.actions'); ?></span></th>
      </tr></thead>
      <tbody>
      <?php foreach ($shownBoard as $r):
          $reasonBits = [];
          foreach ($r['reasons'] as $reason => $n) {
              $reasonBits[] = (in_array($reason, BAKERY_WATCHER_FEEDBACK_REASONS, true) ? watcher_t('watcher.reason.' . $reason) : $reason) . ' ' . (int)$n;
          }
      ?>
        <tr class="<?php echo $r['muted'] ? 'is-muted' : ''; ?>" id="rule-<?php echo watcher_h($r['id']); ?>">
          <td>
            <strong><?php echo watcher_h($r['name']); ?></strong>
            <span class="wt-muted">v<?php echo (int)$r['version']; ?> · <?php echo watcher_h(watcher_cadence_label($r['cadence'])); ?></span>
            <?php if ($r['protected']): ?><span class="wt-chip wt-chip-protected" title="<?php bakery_te('watcher.protected_hint'); ?>"><?php bakery_te('watcher.protected'); ?></span><?php endif; ?>
            <?php if ($r['changed'] !== ''): ?><div class="wt-muted"><?php echo watcher_h($r['changed']); ?></div><?php endif; ?>
            <?php if ($r['last_error'] !== ''): ?><div class="wt-error"><?php echo watcher_h($r['last_error']); ?></div>
            <?php elseif ($r['last_nodata'] !== ''): ?><div class="wt-muted"><?php echo watcher_h($r['last_nodata']); ?></div><?php endif; ?>
          </td>
          <td><span class="wt-chip wt-health-<?php echo watcher_h($r['health']); ?>"><?php bakery_te('watcher.health.state.' . $r['health']); ?></span>
            <div class="wt-muted"><?php echo $r['last_age_s'] === null ? watcher_h(watcher_t('watcher.health.state.never')) : watcher_h(watcher_ago_s($r['last_age_s'])) . ' · ' . (int)$r['last_ms'] . ' ms'; ?></div></td>
          <td><?php echo watcher_h(watcher_domain_label($r['domain'])); ?> · <?php echo watcher_h(watcher_kind_label($r['kind'])); ?></td>
          <td><?php echo watcher_evidence_chip((string)$r['evidence']); ?>
            <?php if ($r['window'] !== 'anytime' && in_array($r['window'], BAKERY_WATCHER_WINDOWS, true)): ?><div class="wt-muted"><?php bakery_te('watcher.window.' . $r['window']); ?></div><?php endif; ?></td>
          <td data-label="<?php bakery_te('watcher.col.fired'); ?>"><?php echo (int)$r['fires']; ?>/<?php echo (int)$r['runs']; ?></td>
          <td data-label="<?php bakery_te('watcher.col.open'); ?>"><?php echo (int)$r['open_notes']; ?>
            <?php if ($r['held_notes'] > 0 && $r['last_shown'] !== null): ?><div class="wt-muted"><?php echo watcher_h(watcher_t('watcher.rule.showing', ['shown' => (int)$r['last_shown'], 'found' => (int)$r['last_hits']])); ?></div><?php endif; ?></td>
          <td><?php echo watcher_h(watcher_t('watcher.rule.votes', ['useful' => (int)$r['useful'], 'not' => (int)$r['not_useful'], 'done' => (int)$r['done']])); ?>
            <?php if ($reasonBits !== []): ?><div class="wt-muted"><?php echo watcher_h(implode(' · ', $reasonBits)); ?></div><?php endif; ?></td>
          <td>
            <?php if (!$watcherIsAdmin): ?>
              <?php if ($r['muted']): ?><span class="wt-muted"><?php bakery_te($r['muted'] === 2 ? 'watcher.rule.auto_muted_label' : 'watcher.rule.muted_label'); ?></span><?php endif; ?>
            <?php else: ?>
            <form method="post" action="watcher.php" data-watcher-form data-reload class="wt-mute-form">
              <?php echo bakery_csrf_field(); ?>
              <input type="hidden" name="rule_id" value="<?php echo watcher_h($r['id']); ?>">
              <input type="hidden" name="action" value="<?php echo $r['muted'] ? 'unmute' : 'mute'; ?>">
              <input type="hidden" name="back" value="<?php echo watcher_h(watcher_url()); ?>">
              <?php if (!$r['muted'] && $r['protected']): ?>
                <label class="wt-check" for="cp-<?php echo watcher_h($r['id']); ?>"><input type="checkbox" id="cp-<?php echo watcher_h($r['id']); ?>" name="confirm_protected" value="1" required> <?php bakery_te('watcher.rule.confirm_protected'); ?></label>
              <?php endif; ?>
              <button type="submit" class="wt-btn"><?php bakery_te($r['muted'] === 2 ? 'watcher.rule.auto_muted' : ($r['muted'] ? 'watcher.rule.unmute' : 'watcher.rule.mute')); ?></button>
              <span class="wt-note-status" role="status" aria-live="polite"></span>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endif; ?>
  </section>
  <?php endif; ?>
</main>
<script>
(function () {
  var root = document.getElementById('watcher');
  if (!root) { return; }
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  var msgs = {};
  try { msgs = JSON.parse(root.getAttribute('data-msgs') || '{}'); } catch (e) { msgs = {}; }
  var pending = 0;

  /* ---- Drafts: typed text survives a reload, a conflict or a lost connection ---- */
  function draftKey(t) { return 'wt-draft:' + t.getAttribute('data-draft'); }
  function store() { try { return window.localStorage; } catch (e) { return null; } }
  function restoreDrafts(scope) {
    var s = store();
    if (!s) { return; }
    Array.prototype.forEach.call(scope.querySelectorAll('textarea[data-draft]'), function (t) {
      var v = s.getItem(draftKey(t));
      if (v && !t.value) {
        t.value = v;
        var d = t.closest('details');
        while (d) { d.open = true; d = d.parentElement ? d.parentElement.closest('details') : null; }
        var card = t.closest('[data-note], form');
        var st = card && card.querySelector('.wt-note-status');
        if (st && msgs.draft_kept) { st.textContent = msgs.draft_kept; }
      }
    });
  }
  function clearDrafts(form) {
    var s = store();
    if (!s) { return; }
    Array.prototype.forEach.call(form.querySelectorAll('textarea[data-draft]'), function (t) { s.removeItem(draftKey(t)); });
  }
  function hasDraft() {
    if (pending > 0) { return true; }
    return Array.prototype.some.call(root.querySelectorAll('textarea, input[type="search"]'), function (t) {
      return t.value.trim() !== '' && t.defaultValue.trim() !== t.value.trim();
    });
  }
  root.addEventListener('input', function (e) {
    var t = e.target;
    if (!t.matches || !t.matches('textarea[data-draft]')) { return; }
    var s = store();
    if (!s) { return; }
    if (t.value.trim() === '') { s.removeItem(draftKey(t)); } else { s.setItem(draftKey(t), t.value); }
  });
  restoreDrafts(root);

  /* ---- Counts: the badges change in place ---- */
  function updateCounts(counts) {
    if (!counts) { return; }
    Array.prototype.forEach.call(root.querySelectorAll('[data-count-key]'), function (el) {
      var k = el.getAttribute('data-count-key');
      if (Object.prototype.hasOwnProperty.call(counts, k)) {
        var n = parseInt(counts[k], 10) || 0;
        el.textContent = String(n);
        if (el.hasAttribute('data-hide-zero')) { el.hidden = n === 0; }
      }
    });
  }

  function setStatus(el, text, isError) {
    var st = el && (el.classList && el.classList.contains('wt-note-status') ? el : el.querySelector('.wt-note-status'));
    if (!st) { return; }
    st.textContent = text || '';
    st.classList.toggle('is-error', !!isError);
  }
  function fromHtml(html) {
    var box = document.createElement('div');
    box.innerHTML = html;
    return box.firstElementChild;
  }
  function setBusy(form, busy) {
    Array.prototype.forEach.call(form.querySelectorAll('button'), function (b) { b.disabled = busy; });
    form.setAttribute('aria-busy', busy ? 'true' : 'false');
  }
  function syncBulkRev(noteId, rev) {
    Array.prototype.forEach.call(root.querySelectorAll('input[data-rev-for="' + noteId + '"]'), function (i) { i.value = String(rev); });
  }
  function replaceCard(card, html, message, isError) {
    var fresh = fromHtml(html);
    if (!fresh) { return card; }
    var how = card.querySelector('details.wt-note-how[open]');
    card.parentNode.replaceChild(fresh, card);
    if (how) {
      var d = fresh.querySelector('details.wt-note-how');
      if (d) { d.open = true; }
    }
    restoreDrafts(fresh);
    setStatus(fresh, message, isError);
    return fresh;
  }
  function settle(card, data) {
    // The finding left this list: say what happened and offer Undo.
    var strip = document.createElement('div');
    strip.className = 'wt-settled';
    strip.setAttribute('role', 'status');
    strip.setAttribute('data-note', card.getAttribute('data-note'));
    var text = document.createElement('span');
    text.textContent = data.message || '';
    strip.appendChild(text);
    var undo = document.createElement('button');
    undo.type = 'button';
    undo.className = 'wt-btn';
    undo.textContent = msgs.undo || 'Undo';
    undo.addEventListener('click', function () {
      var body = new FormData();
      body.set('csrf_token', csrf);
      body.set('action', 'note');
      body.set('note_id', card.getAttribute('data-note'));
      body.set('note_action', 'reopen');
      body.set('rev', String(data.rev));
      if (card.classList.contains('wt-note-compact')) { body.set('compact', '1'); }
      undo.disabled = true;
      send(body).then(function (res) {
        var d = res.data;
        if (d && d.success && d.card_html) {
          updateCounts(d.counts);
          var fresh = fromHtml(d.card_html);
          if (fresh) { strip.parentNode.replaceChild(fresh, strip); setStatus(fresh, msgs.undone); }
        } else {
          undo.disabled = false;
          text.textContent = (d && d.message) || msgs.error;
        }
      });
    });
    strip.appendChild(undo);
    card.parentNode.replaceChild(strip, card);
  }
  function send(body) {
    pending++;
    return fetch('watcher.php', { method: 'POST', body: body, credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json', 'X-CSRF-Token': csrf } })
      .then(function (r) {
        return r.json().then(function (d) { return { status: r.status, data: d }; }, function () { return { status: r.status, data: null }; });
      }, function () { return { status: 0, data: null }; })
      .then(function (res) { pending--; return res; });
  }

  /* ---- Actions post in place ---- */
  root.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('button[type="submit"]');
    if (b && b.form) { b.form._wtSubmitter = b; }
  });
  root.addEventListener('submit', function (event) {
    var form = event.target.closest('form[data-watcher-form]');
    if (!form || !window.fetch || !window.FormData) { return; }
    event.preventDefault();
    var submitter = event.submitter || form._wtSubmitter || null;
    var body = new FormData(form);
    if (submitter && submitter.name) { body.set(submitter.name, submitter.value); }
    var card = form.closest('[data-note]') || form.closest('[data-k]');
    var statusEl = form.closest('[data-note], [data-k]') || form;
    var oldStatus = card ? card.getAttribute('data-status') : null;
    setBusy(form, true);
    setStatus(statusEl, msgs.saving || '', false);
    send(body).then(function (res) {
      var data = res.data;
      if (data) { updateCounts(data.counts); }
      if (!data) {
        setBusy(form, false);
        setStatus(statusEl, res.status === 0 ? msgs.network : msgs.error, true);
        return;
      }
      if (form.hasAttribute('data-bulk')) {
        setBusy(form, false);
        (data.results || []).forEach(function (r) {
          var c = document.getElementById('note-' + r.note_id);
          if (c && r.card_html) { replaceCard(c, r.card_html, r.message || '', !r.success); }
          if (r.rev !== undefined) { syncBulkRev(r.note_id, r.rev); }
        });
        if (data.success) { clearDrafts(form); }
        setStatus(form, data.message || '', !data.success);
        return;
      }
      if (form.hasAttribute('data-reload')) {
        setBusy(form, false);
        if (data.success && !hasDraft()) { window.location.reload(); return; }
        setStatus(form, data.message || (data.success ? '' : msgs.error), !data.success);
        return;
      }
      if (card && card.hasAttribute('data-k')) {
        if (data.row_html) {
          var freshK = fromHtml(data.row_html);
          if (freshK) { card.parentNode.replaceChild(freshK, card); setStatus(freshK, data.message, !data.success); return; }
        }
        setBusy(form, false);
        setStatus(statusEl, data.message || msgs.error, !data.success);
        return;
      }
      if (data.success) {
        clearDrafts(form);
        if (data.rev !== undefined && card) { syncBulkRev(card.getAttribute('data-note'), data.rev); }
        if (card && data.card_html) {
          if (oldStatus !== data.status && data.status !== 'open') { settle(card, data); }
          else { replaceCard(card, data.card_html, data.message, false); }
        } else {
          setBusy(form, false);
          setStatus(statusEl, data.message || '', false);
        }
        return;
      }
      if (data.error === 'conflict' && card && data.card_html) {
        // Someone else acted first: show the finding as it is now; the typed
        // text stays in its draft and comes back into the new card.
        replaceCard(card, data.card_html, data.message, true);
        if (data.rev !== undefined) { syncBulkRev(card.getAttribute('data-note'), data.rev); }
        return;
      }
      setBusy(form, false);
      setStatus(statusEl, data.message || msgs.error, true);
    });
  });

  /* ---- "How we know": history loads when opened ---- */
  root.addEventListener('toggle', function (e) {
    var d = e.target;
    if (!d.matches || !d.matches('details[data-history]') || !d.open || d.getAttribute('data-loaded')) { return; }
    d.setAttribute('data-loaded', '1');
    var slot = d.querySelector('[data-history-slot]');
    if (!slot) { return; }
    slot.textContent = msgs.loading || '';
    fetch('watcher.php?view=history&note=' + encodeURIComponent(d.getAttribute('data-history')), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (data) { slot.innerHTML = (data && data.html) || ''; })
      .catch(function () { slot.textContent = msgs.load_error || ''; d.removeAttribute('data-loaded'); });
  }, true);

  /* ---- Filters apply on change ---- */
  root.addEventListener('change', function (e) {
    var el = e.target;
    if (el.matches && el.matches('[data-autosubmit]') && el.form) { el.form.submit(); }
  });

  /* ---- A link to #note-N opens the fold it sits in ---- */
  function showTarget() {
    var id = (window.location.hash || '').slice(1);
    if (!/^(note|k)-\d+$|^explained$/.test(id)) { return; }
    var el = document.getElementById(id);
    if (!el) { return; }
    var d = el.parentElement ? el.parentElement.closest('details') : null;
    while (d) { d.open = true; d = d.parentElement ? d.parentElement.closest('details') : null; }
    el.classList.add('is-target');
    el.scrollIntoView({ block: 'start' });
  }
  showTarget();
  window.addEventListener('hashchange', showTarget);

  /* ---- Every minute: badges update in place; new findings offer a link ---- */
  var latest = parseInt(root.getAttribute('data-latest') || '0', 10);
  function busy() {
    var a = document.activeElement;
    var typing = a && root.contains(a) && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName);
    var open = root.querySelector('details[open]');
    return typing || !!open || window.scrollY > 80 || hasDraft();
  }
  function poll() {
    if (document.hidden) { return; }
    fetch('watcher.php?view=poll', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (!data || !data.ready) { return; }
        updateCounts(data.counts);
        if (data.latest_journal_id > latest) {
          var fresh = document.getElementById('wt-fresh');
          if (root.getAttribute('data-view') === 'brief' && !busy()) { window.location.reload(); }
          else if (fresh) { fresh.hidden = false; }
        }
      })
      .catch(function () {});
  }
  setInterval(poll, 60000);
})();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
