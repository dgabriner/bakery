<?php
/**
 * Bakery Watcher (claim #304, schema 140): the engine, owner feedback, and
 * every real rule.
 *
 * - Engine: new, changed, cleared and reopened notes; done / not useful /
 *   snooze; auto-quiet from votes; per-rule limit; missing tables; a rule
 *   that throws; the pass lock; due times by cadence.
 * - Rules: each has text in English and Spanish, only reads (SELECT/WITH),
 *   uses SQL both MySQL 8 and MariaDB accept, and runs on bakerysf_test.
 * - Page: role gate, CSRF on POST, no write path outside the watcher tables.
 *
 * CLI / bakerysf_test only.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

putenv('USE_PROD_DB=false');
$_ENV['USE_PROD_DB'] = 'false';
$_SERVER['USE_PROD_DB'] = 'false';

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';

/** @var PDO $db */
$db = require __DIR__ . '/harness.php';
bakery_assert_local_test_target($db);

require_once $root . '/includes/bakery_watcher.php';

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $msg . "\n";
    $ok ? $pass++ : $fail++;
};
$assert_eq = static function ($expected, $actual, string $msg) use ($assert): void {
    $ok = $expected === $actual;
    if (!$ok) {
        $msg .= ' (expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true) . ')';
    }
    $assert($ok, $msg);
};

$_SESSION['locale'] = 'en';

/* ---------- schema ---------- */
if (!bakery_watcher_ready($db)) {
    // The disposable database was built before schema 140 existed.
    $sql = (string)file_get_contents($root . '/database/schema/140_bakery_watcher.sql');
    foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', preg_replace('/^--.*$/m', '', $sql)))) as $statement) {
        $db->exec($statement);
    }
    foreach (['watcher_notes', 'watcher_rule_state', 'watcher_runs', 'watcher_journal'] as $t) {
        bakery_forget_table_exists($t);
    }
}
$assert(bakery_watcher_ready($db), 'watcher tables exist (schema 140)');
if (!bakery_watcher_has_memory($db)) {
    // Schema 141 (watcher memory) on a disposable database built before it.
    $sql141 = (string)file_get_contents($root . '/database/schema/141_watcher_memory.sql');
    foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', preg_replace('/^--.*$/m', '', $sql141)))) as $statement) {
        try {
            $db->exec($statement);
        } catch (PDOException $e) {
            // A column left by an earlier partial run.
            if (stripos($e->getMessage(), 'Duplicate') === false) {
                throw $e;
            }
        }
    }
    bakery_watcher_memory_forget();
}
$assert(bakery_watcher_has_memory($db), 'watcher memory exists (schema 141)');
$schema141 = (string)file_get_contents($root . '/database/schema/141_watcher_memory.sql');
$assert(!preg_match('/ADD\s+(COLUMN|INDEX|KEY)\s+IF\s+NOT\s+EXISTS/i', $schema141)
    && !preg_match('/IF\s+NOT\s+EXISTS\s+`?\w+`?\s+(INT|BIGINT|VARCHAR|TEXT|TINYINT|SMALLINT|TIMESTAMP|DATE)/i', $schema141),
    'schema 141 uses no MariaDB-only DDL');
$schemaSql = (string)file_get_contents($root . '/database/schema/140_bakery_watcher.sql');
$assert(!preg_match('/IF\s+NOT\s+EXISTS\s+`?\w+`?\s+(INT|BIGINT|VARCHAR|TEXT|TINYINT|SMALLINT|TIMESTAMP|DATE)/i', $schemaSql)
    && !preg_match('/ADD\s+(COLUMN|INDEX|KEY)\s+IF\s+NOT\s+EXISTS/i', $schemaSql),
    'schema 140 uses no MariaDB-only DDL');

$reset = static function () use ($db): void {
    foreach (['watcher_journal', 'watcher_runs', 'watcher_notes', 'watcher_rule_state', 'watcher_feedback', 'watcher_knowledge', 'watcher_user_state'] as $t) {
        $db->exec("DELETE FROM $t");
    }
};
$reset();

/* ---------- engine with fake rules ---------- */
$hitsA = [];
$fakeRules = [
    'test_a' => [
        'domain' => 'orders', 'kind' => 'risk', 'cadence' => 'live', 'severity' => 2,
        'run' => static function (PDO $db, array $ctx) use (&$hitsA): array {
            return $hitsA;
        },
    ],
    'test_sql' => [
        'domain' => 'system', 'kind' => 'tip', 'cadence' => 'hourly',
        'sql' => 'SELECT 7 AS n, :today AS d FROM DUAL WHERE :today = :today',
        'hit' => static fn(array $r): array => ['subject' => 'all', 'params' => ['n' => (int)$r['n'], 'd' => $r['d']]],
    ],
    'test_throws' => [
        'domain' => 'system', 'kind' => 'tip', 'cadence' => 'live',
        'run' => static function (): array {
            throw new RuntimeException('boom');
        },
    ],
    'test_missing' => [
        'domain' => 'system', 'kind' => 'tip', 'cadence' => 'live', 'requires' => ['no_such_table_watcher'],
        'run' => static fn(): array => [['subject' => 'x']],
    ],
    'test_limit' => [
        'domain' => 'delivery', 'kind' => 'idea', 'cadence' => 'daily', 'limit' => 3,
        'run' => static function (): array {
            $out = [];
            for ($i = 1; $i <= 20; $i++) {
                $out[] = ['subject' => 'stop:' . $i, 'params' => ['i' => $i], 'score' => $i];
            }
            return $out;
        },
    ],
];
bakery_watcher_use_rules($fakeRules);

$hitsA = [
    ['subject' => 'customer:1', 'params' => ['drop' => 40]],
    ['subject' => 'customer:2', 'params' => ['drop' => 25]],
];
$s1 = bakery_watcher_tick($db, 'cli', ['force' => true, 'budget_ms' => 0]);
$assert($s1['ran'], 'a forced pass runs');
$assert_eq(3, $s1['rules_run'], 'three rules ran (one threw, one skipped for a missing table)');
$assert_eq(1, $s1['errors'], 'the throwing rule is counted as an error');
$assert_eq(2 + 1 + 3, $s1['new'], 'new notes: 2 from A, 1 from SQL, 3 from the capped rule');
$noteCount = static fn(string $rule, ?string $status = null): int => (int)$db->query(
    'SELECT COUNT(*) FROM watcher_notes WHERE rule_id = ' . $db->quote($rule) . ($status ? ' AND status = ' . $db->quote($status) : '')
)->fetchColumn();
$assert_eq(3, $noteCount('test_limit'), 'a rule keeps at most its limit of notes');
$top = $db->query("SELECT subject_key FROM watcher_notes WHERE rule_id = 'test_limit' ORDER BY subject_key")->fetchAll(PDO::FETCH_COLUMN);
$assert_eq(['stop:18', 'stop:19', 'stop:20'], $top, 'the strongest hits win the limit');
$sqlParams = json_decode((string)$db->query("SELECT params_json FROM watcher_notes WHERE rule_id = 'test_sql'")->fetchColumn(), true);
$assert_eq(bakery_watcher_context()['params']['today'], $sqlParams['d'] ?? null, 'SQL rules get :today in bakery time');
$journal = static fn(string $rule, string $outcome): int => (int)$db->query(
    'SELECT COUNT(*) FROM watcher_journal WHERE rule_id = ' . $db->quote($rule) . ' AND outcome = ' . $db->quote($outcome)
)->fetchColumn();
$assert_eq(1, $journal('test_throws', 'error'), 'the error is in the reasoning log');
$assert_eq(1, $journal('test_missing', 'skipped'), 'a missing table is logged as skipped, not an error');
$state = $db->query("SELECT * FROM watcher_rule_state WHERE rule_id = 'test_throws'")->fetch(PDO::FETCH_ASSOC);
$assert(($state['last_error'] ?? '') === 'boom' && (int)$state['errors'] === 1, 'rule state keeps the last error');

// Nothing is due right after a pass.
$s2 = bakery_watcher_tick($db, 'cli', ['budget_ms' => 0]);
$assert(!$s2['ran'] || $s2['rules_run'] <= 1, 'live and hourly rules are not due again straight away');

// Change one, drop one.
$hitsA = [['subject' => 'customer:1', 'params' => ['drop' => 55]]];
$s3 = bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$assert_eq(1, $s3['changed'], 'a note whose numbers moved is updated');
$assert_eq(1, $s3['cleared'], 'a note whose condition went away clears');
$c2 = $db->query("SELECT status, cleared_at FROM watcher_notes WHERE rule_id = 'test_a' AND subject_key = 'customer:2'")->fetch(PDO::FETCH_ASSOC);
$assert(($c2['status'] ?? '') === 'cleared' && $c2['cleared_at'] !== null, 'the cleared note says it went away');

// It comes back: reopened.
$hitsA = [['subject' => 'customer:1', 'params' => ['drop' => 55]], ['subject' => 'customer:2', 'params' => ['drop' => 30]]];
$s4 = bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$assert_eq('open', (string)$db->query("SELECT status FROM watcher_notes WHERE rule_id = 'test_a' AND subject_key = 'customer:2'")->fetchColumn(),
    'a cleared note that comes back is open again');
$assert_eq(1, $journal('test_a', 'reopened'), 'the return is logged as reopened');

// Owner says done; problem persists: stays done. Goes away then returns: reopens.
$id1 = (int)$db->query("SELECT id FROM watcher_notes WHERE rule_id = 'test_a' AND subject_key = 'customer:1'")->fetchColumn();
$assert(bakery_watcher_note_action($db, $id1, 'done', 1), 'done is accepted');
bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$assert_eq('done', (string)$db->query("SELECT status FROM watcher_notes WHERE id = $id1")->fetchColumn(), 'done stays done while the numbers persist');
$hitsA = [['subject' => 'customer:2', 'params' => ['drop' => 30]]];
bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$row = $db->query("SELECT status, cleared_at FROM watcher_notes WHERE id = $id1")->fetch(PDO::FETCH_ASSOC);
$assert($row['status'] === 'done' && $row['cleared_at'] !== null, 'a done note that goes away stays done and records it');
$hitsA = [['subject' => 'customer:1', 'params' => ['drop' => 60]], ['subject' => 'customer:2', 'params' => ['drop' => 30]]];
bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$assert_eq('open', (string)$db->query("SELECT status FROM watcher_notes WHERE id = $id1")->fetchColumn(), 'a fixed problem that returns reopens');

// Not useful: dismissed, and it stays dismissed when seen again.
$id2 = (int)$db->query("SELECT id FROM watcher_notes WHERE rule_id = 'test_a' AND subject_key = 'customer:2'")->fetchColumn();
bakery_watcher_note_action($db, $id2, 'not_useful', 1);
bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$row = $db->query("SELECT status, feedback FROM watcher_notes WHERE id = $id2")->fetch(PDO::FETCH_ASSOC);
$assert($row['status'] === 'dismissed' && $row['feedback'] === 'not_useful', 'a dismissed note stays dismissed');

// Snooze: hidden for 7 days even while seen.
bakery_watcher_note_action($db, $id1, 'snooze', 1);
bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$row = $db->query("SELECT status, snooze_until FROM watcher_notes WHERE id = $id1")->fetch(PDO::FETCH_ASSOC);
$assert($row['status'] === 'snoozed' && $row['snooze_until'] === bakery_watcher_context()['params']['d7ahead'], 'snooze holds for 7 days');
$db->exec("UPDATE watcher_notes SET snooze_until = '2000-01-01' WHERE id = $id1");
bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$assert_eq('open', (string)$db->query("SELECT status FROM watcher_notes WHERE id = $id1")->fetchColumn(), 'a snooze that ran out reopens');

// Answers.
$assert(!bakery_watcher_note_action($db, $id1, 'answer', 1, '   '), 'an empty answer is refused');
$assert(bakery_watcher_note_action($db, $id1, 'answer', 1, 'We bake extra on Fridays'), 'an answer is saved');
$assert_eq('We bake extra on Fridays', (string)$db->query("SELECT answer_text FROM watcher_notes WHERE id = $id1")->fetchColumn(), 'the answer text is kept');
$assert(!bakery_watcher_note_action($db, $id1, 'delete_everything', 1), 'an unknown action is refused');
$assert(!bakery_watcher_note_action($db, 999999999, 'done', 1), 'an unknown note is refused');

// Auto-quiet from votes. Schema 141: only administrators' "wrong" votes count.
$voteIds = [];
for ($i = 0; $i < BAKERY_WATCHER_AUTO_MUTE_NOT_USEFUL; $i++) {
    $db->exec("INSERT INTO watcher_notes (rule_id, subject_key, domain, kind, status, feedback, feedback_at, last_seen_at)
               VALUES ('test_limit', 'vote:$i', 'delivery', 'idea', 'open', NULL, NULL, NOW())");
    $voteIds[] = (int)$db->lastInsertId();
}
foreach ($voteIds as $vid) {
    bakery_watcher_note_act($db, $vid, 'not_useful', 7, ['reason' => 'wrong'], 'manager');
}
bakery_watcher_tick($db, 'cli', ['only' => ['test_sql']]);
$assert_eq(0, (int)$db->query("SELECT COALESCE(MAX(muted), 0) FROM watcher_rule_state WHERE rule_id = 'test_limit'")->fetchColumn(),
    'five managers\' "wrong" votes do not quiet a routine for the owner');
$db->exec("DELETE FROM watcher_feedback WHERE rule_id = 'test_limit'");
foreach ($voteIds as $vid) {
    $db->exec("UPDATE watcher_notes SET status = 'open' WHERE id = $vid");
    bakery_watcher_note_act($db, $vid, 'not_useful', 1, ['reason' => 'known'], 'administrator');
}
bakery_watcher_tick($db, 'cli', ['only' => ['test_sql']]);
$assert_eq(0, (int)$db->query("SELECT COALESCE(MAX(muted), 0) FROM watcher_rule_state WHERE rule_id = 'test_limit'")->fetchColumn(),
    '"already known" votes do not quiet a routine: the finding was right');
foreach ($voteIds as $vid) {
    bakery_watcher_note_act($db, $vid, 'not_useful', 1, ['reason' => 'wrong'], 'administrator');
}
bakery_watcher_tick($db, 'cli', ['only' => ['test_sql']]);
$assert_eq(2, (int)$db->query("SELECT muted FROM watcher_rule_state WHERE rule_id = 'test_limit'")->fetchColumn(),
    'five "not useful" votes and no "useful" quiet a rule automatically');
$assert_eq(1, $journal('test_limit', 'muted'), 'the auto-quiet is in the reasoning log');
$s5 = bakery_watcher_tick($db, 'cli', ['force' => true]);
$assert_eq(0, $journal('test_limit', 'checked') - 1, 'a quieted rule does not run, even when forced');
$assert(bakery_watcher_rule_mute($db, 'test_limit', false, 1), 'the owner can turn a rule back on');
$assert_eq(0, (int)$db->query("SELECT muted FROM watcher_rule_state WHERE rule_id = 'test_limit'")->fetchColumn(), 'unmuted');
sleep(1); // the unmute stamp must be later than the old votes
bakery_watcher_tick($db, 'cli', ['only' => ['test_sql']]);
$assert_eq(0, (int)$db->query("SELECT muted FROM watcher_rule_state WHERE rule_id = 'test_limit'")->fetchColumn(),
    'an unmute sticks: the votes that caused the auto-quiet do not count again');
$assert(!bakery_watcher_rule_mute($db, 'no_such_rule', true, 1), 'muting an unknown rule is refused');
unset($s5);

// Pass lock.
$other = check_mysql_connection();
$assert((int)$other->query('SELECT CONNECTION_ID()')->fetchColumn() !== (int)$db->query('SELECT CONNECTION_ID()')->fetchColumn(),
    'the lock test uses a second connection');
$lockName = bakery_watcher_lock_name($db);
$assert(strpos($lockName, 'bakery_watcher_pass:bakerysf_test') === 0, 'the pass lock carries the database name (Staging and Live may share a server)');
$other->prepare('SELECT GET_LOCK(?, 0)')->execute([$lockName]);
$busy = bakery_watcher_tick($db, 'cli', ['force' => true]);
$assert($busy['busy'] && !$busy['ran'], 'a second pass waits its turn instead of overlapping');
$other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);

// Due times.
$now = new DateTimeImmutable('2026-12-26 09:30:00', bakery_watcher_timezone());
$live = bakery_watcher_normalize_rule('x', ['cadence' => 'live']);
$daily = bakery_watcher_normalize_rule('y', ['cadence' => 'daily']);
$weekly = bakery_watcher_normalize_rule('z', ['cadence' => 'weekly']);
$assert(bakery_watcher_rule_due($live, null, $now), 'a rule that never ran is due');
$assert(!bakery_watcher_rule_due($live, ['muted' => 0, 'last_run_at' => 'x', '_last_age_s' => 60], $now), 'live: not due after 1 minute');
$assert(bakery_watcher_rule_due($live, ['muted' => 0, 'last_run_at' => 'x', '_last_age_s' => 300], $now), 'live: due after 5 minutes');
$assert(!bakery_watcher_rule_due($daily, ['muted' => 0, 'last_run_at' => 'x', '_last_age_s' => 3600], $now), 'daily: ran after 5 AM today, not due');
$assert(bakery_watcher_rule_due($daily, ['muted' => 0, 'last_run_at' => 'x', '_last_age_s' => 6 * 3600], $now), 'daily: last ran before 5 AM, due');
$early = new DateTimeImmutable('2026-12-26 04:10:00', bakery_watcher_timezone());
$assert(!bakery_watcher_rule_due($daily, ['muted' => 0, 'last_run_at' => 'x', '_last_age_s' => 90000], $early), 'daily rules wait for 5 AM');
$assert(!bakery_watcher_rule_due($weekly, ['muted' => 0, 'last_run_at' => 'x', '_last_age_s' => 3 * 86400], $now), 'weekly: not due after 3 days');
$assert(bakery_watcher_rule_due($weekly, ['muted' => 0, 'last_run_at' => 'x', '_last_age_s' => 7 * 86400], $now), 'weekly: due after 7 days');
$assert(!bakery_watcher_rule_due($live, ['muted' => 1, 'last_run_at' => null], $now), 'a muted rule is never due');

// Snooze survives a blink: condition gone for one pass, back the next.
$db->exec("DELETE FROM watcher_notes WHERE rule_id = 'test_a'");
$hitsA = [['subject' => 'customer:7', 'params' => ['drop' => 10]]];
bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$id7 = (int)$db->query("SELECT id FROM watcher_notes WHERE rule_id = 'test_a' AND subject_key = 'customer:7'")->fetchColumn();
bakery_watcher_note_action($db, $id7, 'snooze', 1);
$hitsA = [];
bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$hitsA = [['subject' => 'customer:7', 'params' => ['drop' => 10]]];
bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$assert_eq('snoozed', (string)$db->query("SELECT status FROM watcher_notes WHERE id = $id7")->fetchColumn(),
    'a snooze holds even when the condition blinks off for a pass');

// Case and accents: the same subject spelled differently is one note, not a duplicate-key error.
$hitsA = [['subject' => 'holiday:Día', 'params' => ['n' => 1]]];
$r1 = bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$hitsA = [['subject' => 'HOLIDAY:dia', 'params' => ['n' => 2]]];
$r2 = bakery_watcher_tick($db, 'cli', ['only' => ['test_a']]);
$assert($r2['errors'] === 0 && (int)$db->query("SELECT COUNT(*) FROM watcher_notes WHERE rule_id = 'test_a' AND subject_key LIKE 'holiday:%'")->fetchColumn() === 1,
    'subjects differing only in case or accents stay one note');

// The limit caps open notes even when the ranking moves.
$db->exec("DELETE FROM watcher_notes WHERE rule_id = 'test_cap'");
$capHits = [];
bakery_watcher_use_rules($fakeRules + ['test_cap' => [
    'domain' => 'delivery', 'kind' => 'risk', 'cadence' => 'live', 'limit' => 3,
    'run' => static function () use (&$capHits): array { return $capHits; },
]]);
$capHits = [];
for ($i = 1; $i <= 10; $i++) {
    $capHits[] = ['subject' => 'stop:' . $i, 'params' => ['i' => $i], 'score' => $i];
}
bakery_watcher_tick($db, 'cli', ['only' => ['test_cap']]);
foreach ($capHits as &$h) {
    $h['score'] = 100 - $h['score']; // the order flips
}
unset($h);
bakery_watcher_tick($db, 'cli', ['only' => ['test_cap']]);
$openCap = (int)$db->query("SELECT COUNT(*) FROM watcher_notes WHERE rule_id = 'test_cap' AND status IN ('open', 'snoozed')")->fetchColumn();
$assert_eq(3, $openCap, 'a rule never shows more than its limit, even when scores reshuffle');
$keptCap = $db->query("SELECT subject_key FROM watcher_notes WHERE rule_id = 'test_cap' AND status = 'open' ORDER BY subject_key")->fetchAll(PDO::FETCH_COLUMN);
$assert_eq(['stop:10', 'stop:8', 'stop:9'], $keptCap, 'notes already on screen keep their place while their condition lasts');
// Dismissed notes free their place.
$capIds = $db->query("SELECT id FROM watcher_notes WHERE rule_id = 'test_cap' AND status = 'open'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($capIds as $cid) {
    bakery_watcher_note_action($db, (int)$cid, 'not_useful', 1);
}
bakery_watcher_tick($db, 'cli', ['only' => ['test_cap']]);
$assert_eq(3, (int)$db->query("SELECT COUNT(*) FROM watcher_notes WHERE rule_id = 'test_cap' AND status = 'open'")->fetchColumn(),
    'dismissed notes do not use up the limit: three other subjects surface');
bakery_watcher_use_rules($fakeRules);

// A removed rule's open notes clear by themselves.
$db->exec("INSERT INTO watcher_notes (rule_id, subject_key, domain, kind, status, last_seen_at) VALUES ('test_gone', 'x', 'system', 'tip', 'open', NOW())");
bakery_watcher_tick($db, 'cli', ['only' => ['test_sql']]);
$assert_eq('cleared', (string)$db->query("SELECT status FROM watcher_notes WHERE rule_id = 'test_gone'")->fetchColumn(),
    'notes of a removed routine clear on the next pass');
$assert_eq(0, bakery_watcher_counts($db)['open_count'] - (int)$db->query(
    "SELECT COUNT(*) FROM watcher_notes WHERE status = 'open' AND kind NOT IN ('activity', 'question') AND rule_id LIKE 'test\\_%' AND rule_id <> 'test_gone'"
)->fetchColumn(), 'badges count only routines that exist');

// Links: only pages of this app.
$linkRule = bakery_watcher_normalize_rule('test_links', ['run' => static fn(): array => [
    ['subject' => 'a', 'link' => 'customer_record.php?id=4'],
    ['subject' => 'b', 'link' => 'javascript:alert(1)'],
    ['subject' => 'c', 'link' => '//evil.example/x.php'],
    ['subject' => 'd', 'link' => 'https://evil.example/'],
]]);
$links = [];
foreach (bakery_watcher_run_rule($db, $linkRule, bakery_watcher_context()) as $h) {
    $links[$h['subject']] = $h['link'];
}
$assert_eq(['a' => 'customer_record.php?id=4', 'b' => null, 'c' => null, 'd' => null], $links, 'a note link can only open a page of this app');

// Parameter binding.
$assert_eq(['today' => '2026-12-26'], bakery_watcher_bind_params('SELECT :today, \':x\' FROM t WHERE a::b', ['today' => '2026-12-26', 'd7ago' => 'x']),
    'only the parameters the SQL names are bound');
[$posSql, $posValues] = bakery_watcher_positional_sql("SELECT :today, :d7ago, :today, '10:30', a::b, :unknown", ['today' => 'T', 'd7ago' => 'S']);
$assert_eq("SELECT ?, ?, ?, '10:30', a::b, :unknown", $posSql, 'named parameters become positional; times, casts and unknown names stay');
$assert_eq(['T', 'S', 'T'], $posValues, 'a parameter used twice is bound twice');
[$posSql2, $posValues2] = bakery_watcher_positional_sql("SELECT ':today', `c:today`, :today -- :today\n/* :today */ FROM t", ['today' => 'T']);
$assert_eq("SELECT ':today', `c:today`, ? -- :today\n/* :today */ FROM t", $posSql2, 'names inside quotes and comments are left alone');
$assert_eq(['T'], $posValues2, 'only the real parameter is bound');

// Export: ids and numbers only.
$export = bakery_watcher_export($db, 30);
$assert(isset($export['rules'], $export['notes'], $export['runs']), 'the export has rules, notes and runs');
$assert(!array_key_exists('params_json', $export['notes'][0] ?? []), 'the export decodes params');

bakery_watcher_use_rules(null);
$reset();

/* ---------- every real rule ---------- */
require_once $root . '/includes/bakery_watcher_rules.php';
$definitions = bakery_watcher_rule_definitions();
$assert(count($definitions) >= 20, 'the Watcher ships with at least 20 rules (' . count($definitions) . ')');
$en = require $root . '/lang/en.php';
$es = require $root . '/lang/es.php';
$ctx = bakery_watcher_context();
// Run every rule the way Live's MySQL 8 would: its default sql_mode includes
// ONLY_FULL_GROUP_BY, which MariaDB's default leaves out. On CI's MySQL 8 job
// this is the real thing; here it is the closest local proxy.
$db->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
bakery_watcher_pin_timezone($db);
echo 'NOTE  rules run on ' . $db->query('SELECT VERSION()')->fetchColumn() . ' with sql_mode ' . $db->query('SELECT @@session.sql_mode')->fetchColumn() . "\n";
// Write statements, matched after string literals are blanked (a LIKE 'Sample drop%' is not a DROP).
$writeWords = '/\b(INSERT\s+INTO|UPDATE\s+[`\w]+\s+(\w+\s+)?SET|DELETE\s+FROM|REPLACE\s+INTO|DROP\s+(TABLE|DATABASE|INDEX|VIEW)|ALTER\s+TABLE|CREATE\s+(TEMPORARY\s+)?(TABLE|DATABASE|INDEX|VIEW|PROCEDURE|FUNCTION|TRIGGER)|TRUNCATE|GRANT|LOCK\s+TABLES|INTO\s+OUTFILE|INTO\s+DUMPFILE|FOR\s+UPDATE|SET\s+@)\b/i';
$stripLiterals = static fn(string $sql): string => (string)preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/s", "''", $sql);
$mariaOnly = '/\b(RETURNING|NEXTVAL|LASTVAL|IF\s+NOT\s+EXISTS|IF\s+EXISTS|MEDIAN\s*\(|PERCENTILE_CONT)\b/i';
foreach ($definitions as $id => $rule) {
    $rule = bakery_watcher_normalize_rule((string)$id, $rule);
    $assert(preg_match('/^(orders|production|delivery|money|customers|people|system|cross)_[a-z0-9_]+$/', (string)$id) === 1,
        "$id: id starts with its area");
    $assert(strpos((string)$id, $rule['domain'] . '_') === 0, "$id: id matches domain {$rule['domain']}");
    foreach (['name', 'title', 'why', 'do'] as $part) {
        $key = "watcher.r.$id.$part";
        if ($part === 'do' && $rule['kind'] === 'activity') {
            continue;
        }
        $assert(isset($en[$key]) && trim($en[$key]) !== '', "$id: English $part");
        $assert(isset($es[$key]) && trim($es[$key]) !== '', "$id: Spanish $part");
    }
    $sql = (string)($rule['sql'] ?? '');
    if ($sql !== '') {
        $assert(preg_match('/^\s*(SELECT|WITH)\b/i', $sql) === 1 && !preg_match($writeWords, $stripLiterals($sql)), "$id: SQL only reads");
        $assert(!preg_match($mariaOnly, $sql), "$id: SQL avoids MariaDB-only syntax");
        $assert(!preg_match('/\bCURDATE\(\)|CURRENT_DATE\b/i', $sql), "$id: dates come from :today, not the server clock");
    } else {
        $assert(isset($rule['run']) && is_callable($rule['run']), "$id: has SQL or a run function");
    }
    $missing = array_values(array_filter($rule['requires'], static fn($t) => !table_exists($db, $t)));
    if ($missing !== []) {
        echo "NOTE  $id: skipped on bakerysf_test (missing " . implode(', ', $missing) . ")\n";
        continue;
    }
    try {
        $t0 = microtime(true);
        $hits = bakery_watcher_run_rule($db, $rule, $ctx);
        $ms = (int)round((microtime(true) - $t0) * 1000);
        $assert(true, "$id: runs on bakerysf_test (" . count($hits) . " hits, {$ms} ms)");
        foreach (array_slice($hits, 0, 3) as $hit) {
            $text = bakery_watcher_note_text(['rule_id' => $id, 'params_json' => json_encode($hit['params'])]);
            $assert(!preg_match('/(?<![\w:]):[a-z_]{2,}\b/', $text['title'] . ' ' . $text['why']),
                "$id: every placeholder in its text is filled ({$hit['subject']})");
        }
    } catch (Throwable $e) {
        if (stripos($e->getMessage(), BAKERY_WATCHER_NODATA_PREFIX) === 0) {
            // An empty disposable database: the routine says so instead of clearing its notes.
            $assert(true, "$id: reports no source data on an empty database");
            continue;
        }
        $assert(false, "$id: runs on bakerysf_test — " . $e->getMessage());
    }
}

/* ---------- page ---------- */
$page = (string)file_get_contents($root . '/watcher.php');
$assert(strpos($page, 'bakery_require_role(bakery_watcher_roles())') !== false, 'the page is limited to the Watcher roles');
$assert(strpos($page, 'bakery_require_csrf()') !== false, 'every POST checks CSRF');
$assert_eq(['administrator', 'manager'], bakery_watcher_roles(), 'administrators and managers see the Watcher');
$engine = (string)file_get_contents($root . '/includes/bakery_watcher.php')
    . (string)file_get_contents($root . '/includes/bakery_watcher_memory.php');
// SQL keywords are upper case in this code; prose says "update" in lower case.
preg_match_all('/\b(?:INSERT\s+INTO|(?<!KEY )UPDATE|DELETE\s+FROM)\s+([a-z_]+)/', $engine . $page, $m);
$targets = array_values(array_unique(array_map('strtolower', $m[1])));
$assert(array_diff($targets, ['watcher_notes', 'watcher_rule_state', 'watcher_runs', 'watcher_journal',
    'watcher_feedback', 'watcher_knowledge', 'watcher_user_state']) === [],
    'the Watcher writes only its own tables (' . implode(', ', $targets) . ')');

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
