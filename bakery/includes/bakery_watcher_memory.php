<?php
/**
 * Bakery Watcher memory and judgment (claim #306, schema 141).
 *
 * The engine (bakery_watcher.php) finds things. This file decides how much
 * each finding matters now, which findings belong to one store or driver,
 * what the owner has taught the Watcher, how healthy the monitoring is, and
 * what changed since a person last looked.
 *
 * Everything here is deterministic PHP over the watcher_* tables. Owner free
 * text is stored for people to read and is never executed or interpreted:
 * only the fixed list of knowledge kinds below changes what the Watcher does,
 * and only after an administrator confirms it.
 *
 * Every function degrades to the schema 140 behaviour until migration 141 has
 * run (bakery_watcher_has_memory() is false).
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

// bakery_watcher_money(), _num() and _day() live with the rule helpers.
require_once __DIR__ . '/bakery_watcher_rules.php';

/** What kind of claim a finding makes. */
const BAKERY_WATCHER_EVIDENCE = ['verified', 'estimate', 'missing', 'opportunity', 'question', 'context'];
/** When acting on a finding matters. */
const BAKERY_WATCHER_WINDOWS = ['now', 'before_bake', 'before_routes', 'before_close', 'before_billing', 'this_week', 'anytime'];
/** A person is on it. */
const BAKERY_WATCHER_WORK_STATES = ['acknowledged', 'investigating', 'waiting'];
/** Why a finding was not useful. */
const BAKERY_WATCHER_FEEDBACK_REASONS = ['wrong', 'known', 'low', 'expected', 'timing', 'threshold', 'duplicate', 'stale'];
/** Structured answers to a question. */
const BAKERY_WATCHER_ANSWER_CHOICES = ['expected', 'investigate', 'exception', 'outside', 'need_info', 'later'];
/** Snooze lengths a person may pick, in days. */
const BAKERY_WATCHER_SNOOZE_DAYS = [1, 7, 30];
/** Entity types a finding can be about (ids only). */
const BAKERY_WATCHER_ENTITY_TYPES = ['customer', 'driver', 'order', 'product', 'user', 'zone', 'lead', 'signup', 'ingredient'];
/** The cluster ids rules may use (see the rule header). */
const BAKERY_WATCHER_GROUPS = ['unclosed_stops', 'orders_vs_kept', 'standing_vs_routes', 'payment_trail', 'late_changes', 'today_feed'];

/** Whether schema 141 (watcher memory) is in place. */
function bakery_watcher_has_memory(PDO $db): bool
{
    $cache = &bakery_watcher_memory_cache();
    $key = spl_object_id($db);
    if (!array_key_exists($key, $cache)) {
        $cache[$key] = function_exists('column_exists')
            && column_exists($db, 'watcher_notes', 'evidence')
            && column_exists($db, 'watcher_journal', 'params_json')
            && column_exists($db, 'watcher_runs', 'status')
            && column_exists($db, 'watcher_rule_state', 'last_ok_at')
            && table_exists($db, 'watcher_knowledge')
            && table_exists($db, 'watcher_feedback')
            && table_exists($db, 'watcher_user_state');
    }
    return $cache[$key];
}

/** @return array<int, bool> */
function &bakery_watcher_memory_cache(): array
{
    static $cache = [];
    return $cache;
}

/** Forget whether schema 141 exists (tests that create or drop it). */
function bakery_watcher_memory_forget(): void
{
    $cache = &bakery_watcher_memory_cache();
    $cache = [];
    if (function_exists('bakery_forget_column_exists')) {
        foreach ([['watcher_notes', 'evidence'], ['watcher_journal', 'params_json'], ['watcher_runs', 'status'],
            ['watcher_rule_state', 'last_ok_at']] as [$t, $c]) {
            bakery_forget_column_exists($t, $c);
        }
    }
    if (function_exists('bakery_forget_table_exists')) {
        foreach (['watcher_knowledge', 'watcher_feedback', 'watcher_user_state'] as $t) {
            bakery_forget_table_exists($t);
        }
    }
}

/* ---------------------------------------------------------------------
 * Entities: which business records a finding is about
 * ------------------------------------------------------------------- */

/**
 * Parse "customer:12 driver:3 day:2026-12-26" style tokens (the subject and
 * the stored entities column use the same vocabulary).
 *
 * @return array<string, list<string>> type => ids (days as Y-m-d)
 */
function bakery_watcher_parse_entities(string ...$texts): array
{
    $out = [];
    foreach ($texts as $text) {
        if ($text === '') {
            continue;
        }
        if (preg_match_all('/\b(' . implode('|', BAKERY_WATCHER_ENTITY_TYPES) . '):(\d+)\b/', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $out[$hit[1]][$hit[2]] = true;
            }
        }
        if (preg_match_all('/\b(\d{4}-\d{2}-\d{2})\b/', $text, $m)) {
            foreach ($m[1] as $day) {
                $out['day'][$day] = true;
            }
        }
    }
    return array_map(static fn(array $ids): array => array_map('strval', array_keys($ids)), $out);
}

/**
 * The stored form of a hit's entities: "customer:12 driver:3 day:2026-12-26".
 *
 * @param array<string, mixed> $entities
 */
function bakery_watcher_entities_string(array $entities): ?string
{
    $parts = [];
    foreach ($entities as $type => $ids) {
        $type = (string)$type;
        if ($type !== 'day' && !in_array($type, BAKERY_WATCHER_ENTITY_TYPES, true)) {
            continue;
        }
        foreach ((array)$ids as $id) {
            $id = (string)$id;
            if ($type === 'day' ? preg_match('/^\d{4}-\d{2}-\d{2}$/', $id) : ctype_digit($id)) {
                $parts[$type . ':' . $id] = true;
            }
        }
    }
    if ($parts === []) {
        return null;
    }
    return bakery_watcher_cut(implode(' ', array_keys($parts)), 255);
}

/** @return array<string, list<string>> */
function bakery_watcher_note_entities(array $note): array
{
    return bakery_watcher_parse_entities((string)($note['subject_key'] ?? ''), (string)($note['entities'] ?? ''));
}

/* ---------------------------------------------------------------------
 * Priority: how much a finding matters now, with the reasons
 * ------------------------------------------------------------------- */

/**
 * A deterministic, explainable priority for one note.
 *
 * The parts, in points:
 * - what it is: urgent risk 50, risk 30, minor risk 12; questions 20/14/8;
 *   ideas, improvements and tips 10/7/4. Activity feeds are context, not work.
 * - time left: an operating day today +35 (or +20 once that day's work window
 *   has passed), tomorrow +25 (+15 once the bake has started, about noon),
 *   in 2 to 3 days +12, this week +5. Without a day, the routine's window:
 *   now +20, before routes or close +12, before bake +10, billing +6, week +4.
 *   For billing, weekly and anytime routines a day counts 40%, 30% or 25%:
 *   a small price fix due today must not outrank tomorrow's unrouted bread.
 * - how sure: verified +10, missing information +4, estimate +2, context -10.
 * - money: up to +15 by order of magnitude for a verified amount, half that
 *   for an estimate, nothing for a question or idea. A big historical
 *   estimate therefore cannot outrank a verified problem due tomorrow.
 * - pieces: up to +6 by order of magnitude.
 * - came back after clearing or Done: +2 per return, up to +6.
 * - someone is on it: -15. Answered question: -20. Explained by the owner
 *   (protected checks stay visible): -10.
 *
 * @param array<string, mixed> $note  a watcher_notes row
 * @param array<string, mixed>|null $rule  the normalized rule
 * @return array{score: int, reasons: list<array{0: string, 1: array<string, scalar>}>}
 */
function bakery_watcher_priority(array $note, ?array $rule, DateTimeImmutable $now): array
{
    $kind = (string)($note['kind'] ?? 'tip');
    $sev = max(1, min(3, (int)($note['severity'] ?? 1)));
    $reasons = [];
    if ($kind === 'activity') {
        return ['score' => 0, 'reasons' => []];
    }
    $base = [
        'risk' => [1 => 12, 2 => 30, 3 => 50],
        'question' => [1 => 8, 2 => 14, 3 => 20],
    ][$kind] ?? [1 => 4, 2 => 7, 3 => 10];
    $score = $base[$sev];
    if ($sev === 3) {
        $reasons[] = ['watcher.why_now.urgent', []];
    }

    $tz = bakery_watcher_timezone();
    $local = $now->setTimezone($tz);
    $today = $local->setTime(0, 0);
    $hour = (int)$local->format('G');
    $window = (string)($note['window'] ?? ($rule['window'] ?? 'anytime'));
    $actBy = (string)($note['act_by'] ?? '');
    if ($actBy !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($actBy, 0, 10))) {
        $day = new DateTimeImmutable(substr($actBy, 0, 10), $tz);
        $days = (int)$today->diff($day)->format('%r%a');
        // A day matters fully for work before the bake, the routes or the close;
        // for billing or a pattern the date only nudges the order.
        $dayWeight = ['before_billing' => 0.4, 'this_week' => 0.3, 'anytime' => 0.25][$window] ?? 1.0;
        $before = $score;
        if ($days === 0) {
            $passed = ($window === 'before_routes' && $hour >= 10) || ($window === 'before_bake');
            $score += $passed ? 20 : 35;
            $reasons[] = ['watcher.why_now.today', []];
        } elseif ($days === 1) {
            $bakeStarted = $hour >= 12;
            $score += ($window === 'before_bake' && $bakeStarted) ? 15 : 25;
            $reasons[] = [$window === 'before_bake' && $bakeStarted ? 'watcher.why_now.tomorrow_bake_started' : 'watcher.why_now.tomorrow', []];
        } elseif ($days >= 2 && $days <= 3) {
            $score += 12;
            $reasons[] = ['watcher.why_now.soon', ['days' => $days]];
        } elseif ($days >= 4 && $days <= 7) {
            $score += 5;
        } elseif ($days < 0) {
            // Overdue: never below the same finding with no date.
            $score += ['now' => 20, 'before_routes' => 12, 'before_close' => 12, 'before_bake' => 10,
                'before_billing' => 6, 'this_week' => 4][$window] ?? 0;
        }
        if ($days >= 0) {
            $score = $before + (int)round(($score - $before) * $dayWeight);
        }
    } else {
        $score += ['now' => 20, 'before_routes' => 12, 'before_close' => 12, 'before_bake' => 10,
            'before_billing' => 6, 'this_week' => 4][$window] ?? 0;
        if ($window === 'now') {
            $reasons[] = ['watcher.why_now.happening', []];
        }
    }

    $evidence = (string)($note['evidence'] ?? ($rule['evidence'] ?? ''));
    $score += ['verified' => 10, 'missing' => 4, 'estimate' => 2, 'context' => -10][$evidence] ?? 0;
    if ($evidence === 'verified') {
        $reasons[] = ['watcher.why_now.verified', []];
    }

    $amount = isset($note['amount']) && $note['amount'] !== null ? (float)$note['amount'] : 0.0;
    if ($amount >= 1 && in_array($evidence, ['verified', 'estimate', 'missing'], true)) {
        $points = min(15, (int)round(4 * log10($amount)));
        if ($evidence !== 'verified') {
            $points = intdiv($points, 2);
        }
        $score += $points;
        if ($points >= 6) {
            $reasons[] = [$evidence === 'verified' ? 'watcher.why_now.money' : 'watcher.why_now.money_estimate',
                ['amount' => bakery_watcher_money($amount)]];
        }
    }
    $pieces = isset($note['pieces']) && $note['pieces'] !== null ? (int)$note['pieces'] : 0;
    if ($pieces >= 1) {
        $score += min(6, (int)round(2 * log10($pieces)));
        if ($pieces >= 100) {
            $reasons[] = ['watcher.why_now.pieces', ['pieces' => bakery_watcher_num($pieces)]];
        }
    }
    $returns = (int)($note['reopen_count'] ?? 0);
    if ($returns > 0) {
        $score += min(6, 2 * $returns);
        $reasons[] = ['watcher.why_now.returned', ['n' => $returns]];
    }
    if (!empty($note['work_state'])) {
        $score -= 15;
        $reasons[] = ['watcher.why_now.someone_on_it', []];
    }
    if ($kind === 'question' && !empty($note['answer_choice'] ?? $note['answer_text'] ?? null)) {
        $score -= 20;
    }
    if (!empty($note['knowledge_id']) && !empty($note['protected'] ?? ($rule['protected'] ?? false))
        && (string)($note['status'] ?? '') === 'open') {
        // A safety check the owner explained stays visible, a little lower.
        $score -= 10;
    }
    return ['score' => max(0, $score), 'reasons' => $reasons];
}

/* ---------------------------------------------------------------------
 * Owner knowledge: a fixed list of explanations the routines respect
 * ------------------------------------------------------------------- */

/**
 * The kinds of explanation the Watcher understands. Each names which
 * routines it covers (by id or by cluster) and what it may be scoped to.
 * Nothing outside this list changes what a routine does.
 *
 * @return array<string, array{scopes: list<string>, rules: list<string>, groups: list<string>, self: bool}>
 */
function bakery_watcher_knowledge_kinds(): array
{
    return [
        // "This finding is expected": the one routine, for this subject.
        'expected' => ['scopes' => ['subject', 'customer', 'driver', 'product', 'all'], 'rules' => [], 'groups' => [], 'self' => true],
        // A store closed or paused for a while: its order and delivery findings wait.
        'closed' => ['scopes' => ['subject', 'customer'], 'rules' => [], 'groups' => ['orders_vs_kept', 'standing_vs_routes', 'unclosed_stops'],
            'self' => true, 'domains' => ['orders', 'delivery', 'customers']],
        // Billed or paid outside Bakery OS (paper, QuickBooks, another system).
        'billed_outside' => ['scopes' => ['subject', 'customer', 'all'], 'rules' => [], 'groups' => ['payment_trail'], 'self' => true,
            'evidence' => ['missing']],
        // Drivers paid by route, not by the clock.
        'paid_by_route' => ['scopes' => ['subject', 'driver', 'user', 'all'], 'rules' => ['people_worked_without_punch'], 'groups' => [], 'self' => true],
        // A product is baked ahead for several days on purpose.
        'made_ahead' => ['scopes' => ['subject', 'product', 'all'], 'rules' => [], 'groups' => [], 'self' => true, 'domains' => ['production']],
        // A driver moves bread between stores at the door on purpose.
        'redistributes' => ['scopes' => ['subject', 'driver', 'customer', 'all'], 'rules' => [], 'groups' => ['orders_vs_kept'], 'self' => true],
        // A standing order is a planning placeholder, not real demand.
        'placeholder_order' => ['scopes' => ['subject', 'customer'], 'rules' => [], 'groups' => ['orders_vs_kept', 'standing_vs_routes'], 'self' => true],
        // A store takes variable quantities by design.
        'variable_quantity' => ['scopes' => ['subject', 'customer'], 'rules' => [], 'groups' => ['orders_vs_kept'], 'self' => true],
        // A driver or route normally starts later.
        'late_start' => ['scopes' => ['subject', 'driver'], 'rules' => [], 'groups' => ['unclosed_stops'], 'self' => true],
    ];
}

/**
 * Does knowledge row $k apply to $note (a watcher_notes row) under $rule?
 * Pure: no database.
 *
 * @param array<string, mixed> $k
 * @param array<string, mixed> $note
 * @param array<string, mixed> $rule
 */
function bakery_watcher_knowledge_applies(array $k, array $note, array $rule, string $today): bool
{
    if ((string)($k['status'] ?? '') !== 'confirmed') {
        return false;
    }
    if (!empty($k['valid_from']) && (string)$k['valid_from'] > $today) {
        return false;
    }
    if (!empty($k['valid_until']) && (string)$k['valid_until'] < $today) {
        return false;
    }
    $kinds = bakery_watcher_knowledge_kinds();
    $kind = $kinds[(string)($k['kind'] ?? '')] ?? null;
    if ($kind === null) {
        return false;
    }
    $ruleId = (string)$rule['id'];
    $covers = false;
    if (!empty($k['rule_id'])) {
        // Tied to one routine: it covers only that one.
        $covers = (string)$k['rule_id'] === $ruleId;
    } else {
        $covers = in_array($ruleId, $kind['rules'], true)
            || (!empty($rule['group']) && in_array((string)$rule['group'], $kind['groups'], true))
            || (!empty($kind['domains']) && in_array((string)$rule['domain'], $kind['domains'], true));
        if ($covers && !empty($kind['evidence'])) {
            $covers = in_array((string)($note['evidence'] ?? $rule['evidence'] ?? ''), $kind['evidence'], true);
        }
    }
    if (!$covers) {
        return false;
    }
    $scopeType = (string)($k['scope_type'] ?? '');
    $scopeId = (string)($k['scope_id'] ?? '');
    if ($scopeType === 'all') {
        return true;
    }
    if ($scopeType === 'subject') {
        return bakery_watcher_subject_key($scopeId) === bakery_watcher_subject_key((string)($note['subject_key'] ?? ''));
    }
    $entities = bakery_watcher_note_entities($note);
    return in_array($scopeId, $entities[$scopeType] ?? [], true);
}

/**
 * Knowledge that may apply to a pass: confirmed and current, plus rows that
 * ended recently (so their notes can come back with a reason).
 *
 * @return list<array<string, mixed>>
 */
function bakery_watcher_load_knowledge(PDO $db, ?string $status = null): array
{
    if (!bakery_watcher_has_memory($db)) {
        return [];
    }
    if ($status !== null) {
        $stmt = $db->prepare('SELECT * FROM watcher_knowledge WHERE status = ? ORDER BY id DESC LIMIT 500');
        $stmt->execute([$status]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    return $db->query('SELECT * FROM watcher_knowledge ORDER BY id DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * The first confirmed, current knowledge row covering a note, or null.
 *
 * @param list<array<string, mixed>> $knowledge
 */
function bakery_watcher_match_knowledge(array $knowledge, array $note, array $rule, string $today): ?array
{
    foreach ($knowledge as $k) {
        if (bakery_watcher_knowledge_applies($k, $note, $rule, $today)) {
            return $k;
        }
    }
    return null;
}

/**
 * Whether new evidence contradicts the owner's explanation: the finding got
 * more serious, or its money or pieces more than doubled, since the owner
 * explained it.
 *
 * @param array<string, mixed> $k knowledge row
 * @param array<string, mixed> $hit
 */
function bakery_watcher_knowledge_contradicted(array $k, array $hit): bool
{
    $basis = json_decode((string)($k['basis_json'] ?? ''), true);
    if (!is_array($basis)) {
        return false;
    }
    // The numbers the owner saw belong to one finding. Other findings the
    // explanation covers are not compared with them.
    if (empty($basis['subject'])
        || bakery_watcher_subject_key((string)$basis['subject']) !== bakery_watcher_subject_key((string)($hit['subject'] ?? $hit['subject_key'] ?? ''))) {
        return false;
    }
    if (isset($basis['severity']) && (int)$hit['severity'] > (int)$basis['severity']) {
        return true;
    }
    foreach (['amount', 'pieces'] as $f) {
        if (isset($basis[$f], $hit[$f]) && (float)$basis[$f] > 0 && (float)$hit[$f] > 2 * (float)$basis[$f]) {
            return true;
        }
    }
    return false;
}

/**
 * Record an owner explanation. Administrators may confirm in the same step;
 * a manager's explanation waits for an administrator.
 *
 * @param array<string, mixed> $fields kind, scope_type, scope_id, rule_id, valid_until, note_text, source_note_id, basis
 * @return int|null new id, or null when the fields are not allowed
 */
function bakery_watcher_knowledge_propose(PDO $db, array $fields, int $userId, bool $confirm): ?int
{
    if (!bakery_watcher_has_memory($db)) {
        return null;
    }
    $kinds = bakery_watcher_knowledge_kinds();
    $kind = (string)($fields['kind'] ?? '');
    if (!isset($kinds[$kind])) {
        return null;
    }
    $scopeType = (string)($fields['scope_type'] ?? '');
    if (!in_array($scopeType, $kinds[$kind]['scopes'], true)) {
        return null;
    }
    $scopeId = $scopeType === 'all' ? '' : trim((string)($fields['scope_id'] ?? ''));
    if ($scopeType !== 'all' && $scopeType !== 'subject' && !ctype_digit($scopeId)) {
        return null;
    }
    if ($scopeType === 'subject' && $scopeId === '') {
        return null;
    }
    $ruleId = trim((string)($fields['rule_id'] ?? ''));
    if ($ruleId !== '' && !isset(bakery_watcher_rules()[$ruleId])) {
        return null;
    }
    if ($kind === 'expected' && $ruleId === '') {
        return null; // "expected" is always about one routine
    }
    $until = trim((string)($fields['valid_until'] ?? ''));
    if ($until !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
        return null;
    }
    $text = trim((string)($fields['note_text'] ?? ''));
    $basis = isset($fields['basis']) && is_array($fields['basis'])
        ? json_encode($fields['basis'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    $db->prepare(
        'INSERT INTO watcher_knowledge (kind, scope_type, scope_id, rule_id, status, valid_from, valid_until, note_text,
            source_note_id, basis_json, proposed_by_user_id, confirmed_by_user_id, confirmed_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ' . ($confirm ? 'NOW()' : 'NULL') . ')'
    )->execute([
        $kind, $scopeType, bakery_watcher_cut($scopeId, 120), $ruleId === '' ? null : $ruleId,
        $confirm ? 'confirmed' : 'proposed', bakery_watcher_context()['params']['today'], $until === '' ? null : $until,
        $text === '' ? null : (function_exists('mb_substr') ? mb_substr($text, 0, 1000) : substr($text, 0, 1000)),
        isset($fields['source_note_id']) ? (int)$fields['source_note_id'] : null, $basis,
        $userId > 0 ? $userId : null, $confirm && $userId > 0 ? $userId : null,
    ]);
    $id = (int)$db->lastInsertId();
    if ($confirm) {
        bakery_watcher_apply_knowledge_now($db, $id);
    }
    return $id;
}

/**
 * Confirm, revoke or edit the end date of a knowledge row. Administrators only
 * (the page checks the role). Conditional on rev, so two people cannot
 * silently overwrite each other.
 */
function bakery_watcher_knowledge_action(PDO $db, int $id, string $action, int $userId, int $rev, string $until = ''): string
{
    if (!bakery_watcher_has_memory($db)) {
        return 'missing';
    }
    switch ($action) {
        case 'confirm':
            $sql = "UPDATE watcher_knowledge SET status = 'confirmed', confirmed_by_user_id = ?, confirmed_at = NOW(), rev = rev + 1
                    WHERE id = ? AND rev = ? AND status = 'proposed'";
            $args = [$userId ?: null, $id, $rev];
            break;
        case 'reconfirm':
            $sql = "UPDATE watcher_knowledge SET confirmed_by_user_id = ?, confirmed_at = NOW(), rev = rev + 1
                    WHERE id = ? AND rev = ? AND status = 'confirmed'";
            $args = [$userId ?: null, $id, $rev];
            break;
        case 'revoke':
            $sql = "UPDATE watcher_knowledge SET status = 'revoked', revoked_by_user_id = ?, revoked_at = NOW(), rev = rev + 1
                    WHERE id = ? AND rev = ? AND status IN ('proposed', 'confirmed')";
            $args = [$userId ?: null, $id, $rev];
            break;
        case 'until':
            if ($until !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
                return 'invalid';
            }
            $sql = "UPDATE watcher_knowledge SET valid_until = ?, rev = rev + 1 WHERE id = ? AND rev = ? AND status IN ('proposed', 'confirmed')";
            $args = [$until === '' ? null : $until, $id, $rev];
            break;
        default:
            return 'invalid';
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    if ($stmt->rowCount() === 0) {
        return 'conflict';
    }
    $ended = $action === 'revoke'
        || ($action === 'until' && $until !== '' && $until < bakery_watcher_context()['params']['today']);
    if ($ended) {
        // The notes it explained are open again; their next check clears any
        // that are no longer true.
        $db->prepare("UPDATE watcher_notes SET status = 'open', cleared_reason = NULL, cleared_at = NULL, knowledge_id = NULL,
                          changed_at = NOW(), rev = rev + 1
                      WHERE knowledge_id = ? AND status = 'explained'")->execute([$id]);
        // Safety checks were only annotated: drop the annotation.
        $db->prepare("UPDATE watcher_notes SET knowledge_id = NULL, rev = rev + 1 WHERE knowledge_id = ? AND status <> 'explained'")
            ->execute([$id]);
    } else {
        bakery_watcher_apply_knowledge_now($db, $id);
    }
    return 'ok';
}

/**
 * Apply one confirmed knowledge row to the open notes it covers right away,
 * so the owner sees the effect without waiting for the next pass. Protected
 * routines are only annotated.
 */
function bakery_watcher_apply_knowledge_now(PDO $db, int $knowledgeId): int
{
    $stmt = $db->prepare("SELECT * FROM watcher_knowledge WHERE id = ? AND status = 'confirmed'");
    $stmt->execute([$knowledgeId]);
    $k = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$k) {
        return 0;
    }
    $rules = bakery_watcher_rules();
    $today = bakery_watcher_context()['params']['today'];
    $n = 0;
    $notes = $db->query("SELECT * FROM watcher_notes WHERE status IN ('open', 'snoozed') AND kind <> 'activity'")
        ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($notes as $note) {
        $rule = $rules[(string)$note['rule_id']] ?? null;
        if ($rule === null || !bakery_watcher_knowledge_applies($k, $note, $rule, $today)) {
            continue;
        }
        $hit = ['subject' => $note['subject_key'], 'severity' => (int)$note['severity'], 'amount' => $note['amount'], 'pieces' => $note['pieces']];
        if (bakery_watcher_knowledge_contradicted($k, $hit)) {
            continue;
        }
        $explain = empty($rule['protected']);
        $u = $db->prepare('UPDATE watcher_notes SET knowledge_id = ?, status = ?, cleared_reason = ?, cleared_at = NULL,
                               changed_at = NOW(), rev = rev + 1
                           WHERE id = ? AND status = ?');
        $u->execute([$knowledgeId, $explain ? 'explained' : $note['status'], $explain ? 'explained' : null,
            (int)$note['id'], $note['status']]);
        if ($u->rowCount() > 0 && $explain) {
            $db->prepare('INSERT INTO watcher_journal (run_id, rule_id, outcome, hits, ms, note_id, detail, params_json, severity, user_id)
                           VALUES (0, ?, ?, 0, 0, ?, ?, ?, ?, ?)')
                ->execute([(string)$note['rule_id'], 'explained', (int)$note['id'], 'explanation ' . $knowledgeId,
                    $note['params_json'], (int)$note['severity'], $k['confirmed_by_user_id'] ?? null]);
        }
        $n += $u->rowCount();
    }
    return $n;
}

/* ---------------------------------------------------------------------
 * Monitoring health: honest coverage, not just "the last pass ran"
 * ------------------------------------------------------------------- */

/**
 * Per-routine monitoring state and the overall picture.
 *
 * A routine is: ok (checked within its schedule), overdue (due and not
 * checked within 1.5x its interval, or a daily routine not checked since
 * 5 AM plus two hours), failing (its last check errored), unavailable (its
 * source tables are missing or had no data), muted, or never run.
 *
 * @return array<string, mixed>
 */
function bakery_watcher_health(PDO $db, ?DateTimeImmutable $now = null): array
{
    $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(bakery_watcher_timezone());
    $rules = bakery_watcher_rules();
    $states = bakery_watcher_load_states($db);
    $memory = bakery_watcher_has_memory($db);
    $hour = (int)$now->format('G');
    $sinceDayStart = max(0, ($hour - BAKERY_WATCHER_DAILY_HOUR) * 3600 + (int)$now->format('i') * 60);
    $out = ['total' => count($rules), 'ok' => 0, 'overdue' => 0, 'failing' => 0, 'unavailable' => 0, 'muted' => 0,
        'never' => 0, 'rows' => [], 'oldest_ok_age_s' => null, 'last_pass' => null, 'last_complete' => null,
        'interrupted' => 0, 'partial_recent' => 0, 'stale' => false];
    foreach ($rules as $id => $rule) {
        $s = $states[$id] ?? null;
        $age = $s['_last_age_s'] ?? null;
        $error = (string)($s['last_error'] ?? '');
        $nodata = $memory ? (string)($s['last_nodata'] ?? '') : '';
        $interval = BAKERY_WATCHER_CADENCES[$rule['cadence']];
        if ($s !== null && (int)($s['muted'] ?? 0) > 0) {
            $state = 'muted';
        } elseif ($s === null || $age === null) {
            $state = 'never';
        } elseif ($error !== '' && strpos($error, 'missing table') !== 0) {
            $state = 'failing';
        } elseif (($error !== '' && strpos($error, 'missing table') === 0) || $nodata !== '') {
            $state = 'unavailable';
        } else {
            $allowed = in_array($rule['cadence'], ['daily', 'weekly'], true)
                ? ($rule['cadence'] === 'daily'
                    ? ($hour >= BAKERY_WATCHER_DAILY_HOUR + 2 ? max($sinceDayStart, 3 * 3600) : 30 * 3600)
                    : (int)($interval * 1.2))
                : (int)($interval * 1.5) + 600;
            $state = $age > $allowed ? 'overdue' : 'ok';
        }
        $out[$state]++;
        $out['rows'][$id] = ['state' => $state, 'age_s' => $age, 'error' => $error !== '' ? $error : $nodata,
            'ms' => (int)($s['last_ms'] ?? 0), 'cadence' => $rule['cadence'], 'protected' => !empty($rule['protected'])];
        if ($state === 'ok' && $age !== null && ($out['oldest_ok_age_s'] === null || $age > $out['oldest_ok_age_s'])) {
            $out['oldest_ok_age_s'] = $age;
        }
    }
    $runs = bakery_watcher_load_runs($db, 40);
    $out['last_pass'] = $runs[0] ?? null;
    foreach ($runs as $run) {
        $finished = $run['finished_at'] !== null;
        if (!$finished && (int)$run['age_s'] > 120) {
            $out['interrupted']++;
        }
        if ($finished && ((int)$run['rules_skipped'] > 0 || (int)$run['errors'] > 0)) {
            $out['partial_recent']++;
        }
    }
    // "Complete coverage": every routine that can run has a check within its
    // schedule. Its age is the oldest of those checks.
    $out['complete'] = $out['overdue'] === 0 && $out['failing'] === 0 && $out['never'] === 0;
    $lastAge = $out['last_pass'] === null ? null : (int)$out['last_pass']['age_s'];
    // Nobody signed in means no heartbeat and no passes: say so, never imply all is quiet.
    $out['stale'] = $lastAge === null || $lastAge > 1800;
    $out['last_pass_age_s'] = $lastAge;
    return $out;
}

/* ---------------------------------------------------------------------
 * Since your last visit
 * ------------------------------------------------------------------- */

/**
 * What changed for this person since their previous visit. With $mark, the
 * current newest event becomes their "seen" point (the previous one is kept,
 * so reloading the page keeps showing the same changes for a while).
 *
 * @return array<string, mixed>
 */
function bakery_watcher_since_last_visit(PDO $db, int $userId, bool $mark): array
{
    $out = ['since_at' => null, 'since_min' => null, 'first_visit' => true, 'new' => [], 'worse' => [], 'better' => [], 'back' => [],
        'resolved' => [], 'counts' => ['new' => 0, 'worse' => 0, 'better' => 0, 'back' => 0, 'resolved' => 0]];
    if (!bakery_watcher_has_memory($db) || $userId <= 0) {
        return $out;
    }
    $latest = bakery_watcher_latest_event_id($db);
    $stmt = $db->prepare('SELECT seen_event_id, prev_event_id, seen_at, prev_seen_at,
                                 TIMESTAMPDIFF(MINUTE, seen_at, NOW()) AS seen_min,
                                 TIMESTAMPDIFF(MINUTE, prev_seen_at, NOW()) AS prev_min FROM watcher_user_state WHERE user_id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    // A visit within 20 minutes of the last one keeps comparing against the
    // visit before it, so a quick reload does not wipe the list.
    if ($row === null) {
        $since = 0;
    } elseif ((int)$row['seen_min'] < 20 && (int)$row['prev_event_id'] > 0) {
        $since = (int)$row['prev_event_id'];
        $out['since_at'] = $row['prev_seen_at'];
        $out['since_min'] = $row['prev_min'] === null ? null : (int)$row['prev_min'];
    } else {
        $since = (int)$row['seen_event_id'];
        $out['since_at'] = $row['seen_at'];
        $out['since_min'] = $row['seen_min'] === null ? null : (int)$row['seen_min'];
    }
    $out['first_visit'] = $row === null;
    if ($mark) {
        if ($row === null) {
            // Two tabs on a first visit must not collide.
            $db->prepare('INSERT INTO watcher_user_state (user_id, seen_event_id, seen_at, prev_event_id, prev_seen_at)
                          VALUES (?, ?, NOW(), 0, NULL)
                          ON DUPLICATE KEY UPDATE seen_event_id = GREATEST(seen_event_id, VALUES(seen_event_id))')
                ->execute([$userId, $latest]);
        } elseif ((int)$row['seen_min'] >= 20 || (int)$row['prev_event_id'] === 0) {
            $db->prepare('UPDATE watcher_user_state SET prev_event_id = seen_event_id, prev_seen_at = seen_at,
                              seen_event_id = ?, seen_at = NOW() WHERE user_id = ?')->execute([$latest, $userId]);
        } else {
            $db->prepare('UPDATE watcher_user_state SET seen_event_id = ? WHERE user_id = ?')->execute([$latest, $userId]);
        }
    }
    if ($row === null || $since >= $latest) {
        return $out;
    }
    [$ruleIn, $ruleArgs] = bakery_watcher_rule_in_clause();
    $stmt = $db->prepare(
        "SELECT j.id, j.rule_id, j.outcome, j.note_id, j.detail, j.params_json AS event_params, j.severity AS event_severity,
                n.params_json, n.kind, n.status, n.severity, n.subject_key, n.cleared_reason
         FROM watcher_journal j
         JOIN watcher_notes n ON n.id = j.note_id
         WHERE j.id > ? AND j.id <= ? AND j.outcome IN ('new', 'changed', 'reopened', 'cleared') AND n.kind <> 'activity'
           AND j.rule_id IN ($ruleIn)
         ORDER BY j.id DESC LIMIT 400"
    );
    $stmt->execute(array_merge([$since, $latest], $ruleArgs));
    $seen = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ev) {
        $noteId = (int)$ev['note_id'];
        if (isset($seen[$noteId])) {
            continue; // newest event per note wins
        }
        $seen[$noteId] = true;
        $bucket = null;
        switch ($ev['outcome']) {
            case 'new':
                $bucket = 'new';
                break;
            case 'reopened':
                $bucket = 'back';
                break;
            case 'cleared':
                // The pass journals 'cleared' only when the condition went away.
                $bucket = 'resolved';
                break;
            case 'changed':
                $bucket = $ev['detail'] === 'up' ? 'worse' : ($ev['detail'] === 'down' ? 'better' : null);
                break;
        }
        if ($bucket === null) {
            continue;
        }
        $out['counts'][$bucket]++;
        if (count($out[$bucket]) < 8) {
            $params = $ev['event_params'] ?? $ev['params_json'];
            $out[$bucket][] = ['note_id' => $noteId, 'rule_id' => $ev['rule_id'], 'status' => $ev['status']]
                + bakery_watcher_note_text(['rule_id' => $ev['rule_id'], 'params_json' => $params]);
        }
    }
    return $out;
}

/* ---------------------------------------------------------------------
 * Investigations: findings about one store or driver, read together
 * ------------------------------------------------------------------- */

/**
 * Group open findings by the store or driver they concern. A group is kept
 * when at least two different routines point at the same record. Money is
 * never added up across findings: the group shows its largest single amount.
 *
 * @param list<array<string, mixed>> $notes rendered notes (open)
 * @return list<array<string, mixed>>
 */
function bakery_watcher_investigations(PDO $db, array $notes, int $limit = 12): array
{
    $orderCustomer = bakery_watcher_order_customers($db, $notes);
    $groups = [];
    foreach ($notes as $note) {
        if (($note['kind'] ?? '') === 'activity') {
            continue;
        }
        $ent = bakery_watcher_note_entities($note);
        foreach ($ent['order'] ?? [] as $oid) {
            if (isset($orderCustomer[(int)$oid])) {
                $ent['customer'][] = $orderCustomer[(int)$oid];
            }
        }
        foreach (['customer', 'driver'] as $type) {
            foreach (array_unique($ent[$type] ?? []) as $id) {
                $groups[$type . ':' . $id][] = $note;
            }
        }
    }
    $cards = [];
    foreach ($groups as $key => $members) {
        $rulesSeen = array_unique(array_map(static fn(array $n): string => (string)$n['rule_id'], $members));
        if (count($rulesSeen) < 2) {
            continue;
        }
        [$type, $id] = explode(':', $key, 2);
        $clusterCount = [];
        $largest = 0.0;
        $priority = 0;
        foreach ($members as $m) {
            $g = (string)($m['group'] ?? '');
            if ($g !== '' && $g !== 'today_feed') {
                $clusterCount[$g] = ($clusterCount[$g] ?? 0) + 1;
            }
            if (isset($m['amount']) && $m['amount'] !== null) {
                $largest = max($largest, (float)$m['amount']);
            }
            $priority = max($priority, (int)($m['priority'] ?? 0));
        }
        arsort($clusterCount);
        $theme = $clusterCount === [] ? 'mixed' : (string)array_key_first($clusterCount);
        usort($members, static fn(array $a, array $b): int => (int)($b['priority'] ?? 0) <=> (int)($a['priority'] ?? 0));
        $cards[] = [
            'key' => $key,
            'type' => $type,
            'id' => (int)$id,
            'theme' => $theme,
            'notes' => $members,
            'routines' => count($rulesSeen),
            'largest_amount' => $largest > 0 ? $largest : null,
            // A few related findings outrank any one of them.
            'priority' => $priority + min(10, 3 * (count($rulesSeen) - 1)),
        ];
    }
    usort($cards, static fn(array $a, array $b): int => [$b['priority'], $b['routines']] <=> [$a['priority'], $a['routines']]);
    $cards = array_slice($cards, 0, $limit);
    bakery_watcher_name_entities($db, $cards);
    return $cards;
}

/**
 * Look up display names at render time (names are never stored in notes).
 *
 * @param list<array<string, mixed>> $cards
 */
function bakery_watcher_name_entities(PDO $db, array &$cards): void
{
    $want = ['customer' => [], 'driver' => []];
    foreach ($cards as $c) {
        if (isset($want[$c['type']])) {
            $want[$c['type']][(int)$c['id']] = true;
        }
    }
    $names = ['customer' => [], 'driver' => []];
    foreach (['customer' => 'customers', 'driver' => 'drivers'] as $type => $table) {
        $ids = array_keys($want[$type]);
        if ($ids === [] || !table_exists($db, $table)) {
            continue;
        }
        $stmt = $db->prepare("SELECT id, name FROM $table WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $names[$type][(int)$r['id']] = (string)$r['name'];
        }
    }
    foreach ($cards as &$c) {
        $c['name'] = $names[$c['type']][(int)$c['id']] ?? ('#' . (int)$c['id']);
        $c['link'] = $c['type'] === 'customer'
            ? 'customer_record.php?customer_id=' . (int)$c['id']
            : 'route_summary.php?driver_id=' . (int)$c['id'];
    }
    unset($c);
}

/* ---------------------------------------------------------------------
 * The daily briefing: what the opening screen shows
 * ------------------------------------------------------------------- */

/**
 * Everything the Briefing tab needs, from one read of the open notes.
 *
 * - decide: the highest-priority findings and questions (at most $top), plus
 *   every urgent one beyond that, counted, so nothing urgent is hidden.
 * - deadlines: findings about today or tomorrow, by the window they matter in.
 * - upcoming: findings about the next 2 to 7 days.
 * - since: what changed since this person's last visit (marks the visit).
 * - today: the live activity feeds.
 * - opportunities: ideas and improvements, best first.
 * - good: findings the Watcher saw resolve in the last 7 days, and Done
 *   findings it confirmed gone.
 * - investigations: stores and drivers several routines point at.
 * - health: monitoring coverage.
 * - counts: the badge numbers (same definitions as the lists).
 *
 * @return array<string, mixed>
 */
function bakery_watcher_briefing(PDO $db, int $userId, int $top = 7, bool $markVisit = true): array
{
    $now = bakery_watcher_context()['now'];
    $open = bakery_watcher_load_notes($db, 'all_open', [], 600);
    $today = bakery_watcher_context()['params']['today'];
    $tomorrow = bakery_watcher_day_offset(1);
    $weekEnd = bakery_watcher_day_offset(7);
    $decide = [];
    $urgentExtra = 0;
    $deadlines = ['today' => [], 'tomorrow' => []];
    $upcoming = [];
    $opportunities = [];
    foreach ($open as $note) {
        if (count($decide) < $top && $note['priority'] >= 20) {
            $decide[] = $note;
        } elseif ((int)$note['severity'] === 3 && $note['kind'] !== 'question') {
            $urgentExtra++;
        }
        $bucket = bakery_watcher_due_bucket($note);
        if ($bucket === 'today' || $bucket === 'tomorrow') {
            $deadlines[$bucket][] = $note;
        } elseif ($bucket === 'coming') {
            $upcoming[] = $note;
        }
        if (in_array($note['kind'], ['idea', 'improvement'], true) || ($note['evidence'] ?? '') === 'opportunity') {
            $opportunities[] = $note;
        }
    }
    $good = [];
    $goodCount = 0;
    if (bakery_watcher_has_memory($db)) {
        [$ruleIn, $ruleArgs] = bakery_watcher_rule_in_clause();
        $stmt = $db->prepare(
            "SELECT n.*, TIMESTAMPDIFF(MINUTE, n.cleared_at, NOW()) AS cleared_min
             FROM watcher_notes n
             WHERE n.cleared_at >= NOW() - INTERVAL 7 DAY AND n.cleared_reason = 'gone' AND n.kind <> 'activity'
               AND n.status IN ('cleared', 'done') AND n.rule_id IN ($ruleIn)
             ORDER BY (n.status = 'done') DESC, n.severity DESC, n.cleared_at DESC LIMIT 200"
        );
        $stmt->execute($ruleArgs);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $goodCount++;
            if (count($good) < 5) {
                $good[] = $row + bakery_watcher_note_text($row);
            }
        }
    }
    return [
        'now' => $now,
        'decide' => $decide,
        'urgent_extra' => $urgentExtra,
        'deadlines' => $deadlines,
        'upcoming' => array_slice($upcoming, 0, 8),
        'upcoming_count' => count($upcoming),
        'since' => bakery_watcher_since_last_visit($db, $userId, $markVisit),
        'today' => bakery_watcher_load_notes($db, 'now', [], 40),
        'opportunities' => array_slice($opportunities, 0, 5),
        'opportunity_count' => count($opportunities),
        'good' => $good,
        'good_count' => $goodCount,
        'investigations' => bakery_watcher_investigations($db, $open, 6),
        'health' => bakery_watcher_health($db),
        'counts' => bakery_watcher_counts($db),
    ];
}

/**
 * When a finding is due, the one definition the Briefing and the lists share:
 * today (an operating day of today, or an overdue "now" finding), tomorrow,
 * coming (2 to 7 days), or '' (no day, or further out, or in the past).
 */
function bakery_watcher_due_bucket(array $note): string
{
    $actBy = substr((string)($note['act_by'] ?? ''), 0, 10);
    if ($actBy === '') {
        return '';
    }
    $today = bakery_watcher_context()['params']['today'];
    $tomorrow = bakery_watcher_day_offset(1);
    if ($actBy === $today || ($actBy < $today && ($note['window'] ?? '') === 'now')) {
        return 'today';
    }
    if ($actBy === $tomorrow) {
        return 'tomorrow';
    }
    if ($actBy > $tomorrow && $actBy <= bakery_watcher_day_offset(7)) {
        return 'coming';
    }
    return '';
}

/**
 * order id => customer id for the order entities in these notes (one query).
 *
 * @param list<array<string, mixed>> $notes
 * @return array<int, string>
 */
function bakery_watcher_order_customers(PDO $db, array $notes): array
{
    $ids = [];
    foreach ($notes as $note) {
        foreach (bakery_watcher_note_entities($note)['order'] ?? [] as $oid) {
            $ids[(int)$oid] = true;
        }
    }
    if ($ids === [] || !function_exists('table_exists') || !table_exists($db, 'daily_orders')) {
        return [];
    }
    $out = [];
    foreach (array_chunk(array_keys($ids), 500) as $chunk) {
        $stmt = $db->prepare('SELECT id, customer_id FROM daily_orders WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $stmt->execute($chunk);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['id']] = (string)$r['customer_id'];
        }
    }
    return $out;
}