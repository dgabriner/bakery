<?php
/**
 * Bakery Watcher (claim #304): what the Watcher has noticed, why, and what it
 * suggests, plus its own reasoning log and the rules it runs.
 *
 * Administrators and managers. Opening this page, and its refresh every
 * minute, runs one Watcher pass (only the rules that are due). The Watcher
 * itself lives in includes/bakery_watcher.php; its rules in
 * includes/bakery_watcher_rules.php.
 */
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/ui.php';
require_once __DIR__ . '/includes/bakery_watcher.php';

bakery_require_role(bakery_watcher_roles());
$watcherUser = bakery_current_user();
$watcherUserId = (int)($watcherUser['id'] ?? 0);
$watcherIsAdmin = ($watcherUser['role_slug'] ?? '') === 'administrator';
$watcherReady = bakery_watcher_ready($db);

$watcherViews = ['now', 'ideas', 'questions', 'reasoning', 'routines', 'done'];
$view = in_array((string)($_GET['view'] ?? ''), $watcherViews, true) ? (string)$_GET['view'] : 'now';
$filters = [
    'domain' => in_array((string)($_GET['domain'] ?? ''), BAKERY_WATCHER_DOMAINS, true) ? (string)$_GET['domain'] : '',
    'kind' => in_array((string)($_GET['kind'] ?? ''), BAKERY_WATCHER_KINDS, true) ? (string)$_GET['kind'] : '',
];
$showQuiet = (string)($_GET['quiet'] ?? '') === '1';

function watcher_url(array $changes = []): string
{
    $query = array_merge(array_intersect_key($_GET, array_flip(['view', 'domain', 'kind', 'quiet'])), $changes);
    $query = array_filter($query, static fn($v) => $v !== '' && $v !== null);
    return 'watcher.php' . ($query ? '?' . http_build_query($query) : '');
}

function watcher_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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

/* ---------- POST: owner feedback and rule controls ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    bakery_require_csrf();
    if (!$watcherReady) {
        watcher_json(['success' => false, 'error' => bakery_t('watcher.not_installed')], 409);
    }
    $action = (string)($_POST['action'] ?? '');
    $ok = false;
    if ($action === 'note') {
        $ok = bakery_watcher_note_action($db, (int)($_POST['note_id'] ?? 0), (string)($_POST['note_action'] ?? ''),
            $watcherUserId, (string)($_POST['answer'] ?? ''));
    } elseif (($action === 'mute' || $action === 'unmute' || $action === 'run_now') && !$watcherIsAdmin) {
        // Quieting a routine hides it from the owner too, and a full pass is
        // heavy: administrators only.
        watcher_json(['success' => false, 'error' => 'Insufficient permissions'], 403);
    } elseif ($action === 'mute' || $action === 'unmute') {
        $ok = bakery_watcher_rule_mute($db, (string)($_POST['rule_id'] ?? ''), $action === 'mute', $watcherUserId);
    } elseif ($action === 'run_now') {
        $recent = $db->query("SELECT TIMESTAMPDIFF(SECOND, MAX(started_at), NOW()) FROM watcher_runs WHERE trigger_kind = 'button'")->fetchColumn();
        if ($recent !== null && $recent !== false && (int)$recent < 60) {
            $ok = true; // a full pass ran less than a minute ago
        } else {
            $summary = watcher_safe_tick($db, 'button', ['force' => true, 'budget_ms' => 8000]);
            $ok = $summary !== null && empty($summary['busy']);
        }
    }
    if (is_ajax_request() || bakery_wants_json()) {
        watcher_json(['success' => $ok], $ok ? 200 : 400);
    }
    header('Location: ' . watcher_url());
    exit;
}

/* ---------- One pass per visit and per refresh ---------- */
$isPoll = (string)($_GET['view'] ?? '') === 'poll';
if ($isPoll && session_status() === PHP_SESSION_ACTIVE) {
    // The poll only reads; free the session so this person's other tabs never wait on a pass.
    session_write_close();
}
// A visit gives the pass less time than the background poll, so the page opens fast.
$pass = $watcherReady ? watcher_safe_tick($db, $isPoll ? 'poll' : 'page', ['budget_ms' => $isPoll ? 1500 : 800]) : null;

if ($isPoll) {
    if (!$watcherReady) {
        watcher_json(['ready' => false]);
    }
    $latest = bakery_watcher_latest_event_id($db);
    watcher_json([
        'ready' => true,
        'counts' => bakery_watcher_counts($db),
        'latest_journal_id' => $latest,
        'pass' => $pass,
    ]);
}

$counts = $watcherReady ? bakery_watcher_counts($db) : [];
$notes = [];
$journal = [];
$runs = [];
$board = [];
if ($watcherReady) {
    if (in_array($view, ['now', 'ideas', 'questions', 'done'], true)) {
        $notes = bakery_watcher_load_notes($db, $view, $filters);
    }
    if ($view === 'now') {
        $journal = bakery_watcher_load_journal($db, 25);
        $runs = bakery_watcher_load_runs($db, 1);
    } elseif ($view === 'reasoning') {
        $journal = bakery_watcher_load_journal($db, $showQuiet ? 400 : 200, $showQuiet);
        $runs = bakery_watcher_load_runs($db, 40);
    } elseif ($view === 'routines') {
        $board = bakery_watcher_rule_board($db);
        $runs = bakery_watcher_load_runs($db, 1);
    } else {
        $runs = bakery_watcher_load_runs($db, 1);
    }
}
$latestJournalId = 0;
if ($watcherReady) {
    $latestJournalId = bakery_watcher_latest_event_id($db);
}

function watcher_ago(?int $minutes): string
{
    if ($minutes === null) {
        return '';
    }
    if ($minutes < 1) {
        return bakery_t('watcher.ago.now');
    }
    if ($minutes < 60) {
        return bakery_t('watcher.ago.minutes', ['n' => $minutes]);
    }
    if ($minutes < 2880) {
        return bakery_t('watcher.ago.hours', ['n' => (int)floor($minutes / 60)]);
    }
    return bakery_t('watcher.ago.days', ['n' => (int)floor($minutes / 1440)]);
}

function watcher_kind_label(string $kind): string
{
    return bakery_t('watcher.kind.' . $kind);
}

function watcher_domain_label(string $domain): string
{
    return bakery_t('watcher.domain.' . $domain);
}

function watcher_cadence_label(string $cadence): string
{
    return bakery_t('watcher.cadence.' . $cadence);
}

function watcher_render_note(array $note, bool $isAdmin): void
{
    $id = (int)$note['id'];
    $kind = (string)$note['kind'];
    $status = (string)$note['status'];
    $sev = (int)$note['severity'];
    $rules = bakery_watcher_rules();
    $rule = $rules[(string)$note['rule_id']] ?? null;
    echo '<article class="wt-note wt-sev-' . $sev . ' wt-kind-' . bakery_ui_h($kind) . '" id="note-' . $id . '">';
    echo '<header class="wt-note-head">';
    echo '<span class="wt-chip wt-chip-kind">' . bakery_ui_h(watcher_kind_label($kind)) . '</span>';
    echo '<span class="wt-chip">' . bakery_ui_h(watcher_domain_label((string)$note['domain'])) . '</span>';
    if ($sev === 3 && $kind !== 'activity') {
        echo '<span class="wt-chip wt-chip-urgent">' . bakery_ui_h(bakery_t('watcher.urgent')) . '</span>';
    }
    if ($status !== 'open') {
        echo '<span class="wt-chip wt-chip-status">' . bakery_ui_h(bakery_t('watcher.status.' . $status)) . '</span>';
    }
    if (!empty($note['feedback'])) {
        echo '<span class="wt-chip wt-chip-status">' . bakery_ui_h(bakery_t('watcher.feedback.' . $note['feedback'])) . '</span>';
    }
    echo '<span class="wt-note-age">' . bakery_ui_h(bakery_t('watcher.first_seen', ['ago' => watcher_ago((int)$note['age_min'])])) . '</span>';
    echo '</header>';
    echo '<h3 class="wt-note-title">' . bakery_ui_h($note['title']) . '</h3>';
    echo '<p class="wt-note-why"><span class="wt-label">' . bakery_ui_h(bakery_t('watcher.why')) . '</span> ' . bakery_ui_h($note['why']) . '</p>';
    if (trim((string)$note['do']) !== '' && $kind !== 'activity') {
        echo '<p class="wt-note-do"><span class="wt-label">' . bakery_ui_h(bakery_t('watcher.try')) . '</span> ' . bakery_ui_h($note['do']) . '</p>';
    }
    echo '<details class="wt-note-how"><summary>' . bakery_ui_h(bakery_t('watcher.how_i_know')) . '</summary><ul>';
    echo '<li>' . bakery_ui_h(bakery_t('watcher.how.rule', ['name' => $note['name'], 'cadence' => $rule ? watcher_cadence_label($rule['cadence']) : ''])) . '</li>';
    echo '<li>' . bakery_ui_h(bakery_t('watcher.how.seen', ['count' => (int)$note['seen_count'], 'ago' => watcher_ago((int)$note['age_min'])])) . '</li>';
    if ($note['changed_min'] !== null) {
        echo '<li>' . bakery_ui_h(bakery_t('watcher.how.changed', ['ago' => watcher_ago((int)$note['changed_min'])])) . '</li>';
    }
    $params = json_decode((string)$note['params_json'], true);
    if (is_array($params) && $params !== []) {
        $bits = [];
        foreach ($params as $k => $v) {
            $bits[] = $k . ' = ' . (is_bool($v) ? ($v ? 'yes' : 'no') : (string)$v);
        }
        echo '<li class="wt-evidence">' . bakery_ui_h(bakery_t('watcher.how.numbers')) . ' <code>' . bakery_ui_h(implode(' · ', $bits)) . '</code></li>';
    }
    echo '</ul></details>';
    if (!empty($note['answer_text'])) {
        echo '<p class="wt-note-answer"><span class="wt-label">' . bakery_ui_h(bakery_t('watcher.your_answer')) . '</span> ' . bakery_ui_h($note['answer_text']) . '</p>';
    }
    echo '<footer class="wt-note-actions">';
    if (!empty($note['link'])) {
        echo '<a class="wt-btn wt-btn-link" href="' . bakery_ui_h($note['link']) . '">' . bakery_ui_h(bakery_t('watcher.open')) . '</a>';
    }
    if ($kind === 'question' && in_array($status, ['open', 'snoozed'], true)) {
        echo '<form class="wt-answer" method="post" data-watcher-form>';
        echo bakery_csrf_field();
        echo '<input type="hidden" name="action" value="note"><input type="hidden" name="note_action" value="answer">';
        echo '<input type="hidden" name="note_id" value="' . $id . '">';
        echo '<label class="wt-sr" for="answer-' . $id . '">' . bakery_ui_h(bakery_t('watcher.answer_label')) . '</label>';
        echo '<textarea id="answer-' . $id . '" name="answer" rows="2" maxlength="1000" placeholder="' . bakery_ui_h(bakery_t('watcher.answer_placeholder')) . '">'
            . bakery_ui_h((string)($note['answer_text'] ?? '')) . '</textarea>';
        echo '<button type="submit" class="wt-btn wt-btn-primary">' . bakery_ui_h(bakery_t('watcher.answer_save')) . '</button>';
        echo '</form>';
    }
    if ($kind !== 'activity') {
        $buttons = in_array($status, ['open', 'snoozed'], true)
            ? ['useful' => 'watcher.act.useful', 'done' => 'watcher.act.done', 'snooze' => 'watcher.act.snooze', 'not_useful' => 'watcher.act.not_useful']
            : ['reopen' => 'watcher.act.reopen'];
        foreach ($buttons as $act => $key) {
            if ($act === 'useful' && ($note['feedback'] ?? '') === 'useful') {
                continue;
            }
            echo '<form method="post" data-watcher-form class="wt-inline">' . bakery_csrf_field()
                . '<input type="hidden" name="action" value="note"><input type="hidden" name="note_id" value="' . $id . '">'
                . '<input type="hidden" name="note_action" value="' . bakery_ui_h($act) . '">'
                . '<button type="submit" class="wt-btn wt-btn-' . bakery_ui_h($act) . '">' . bakery_ui_h(bakery_t($key)) . '</button></form>';
        }
    }
    echo '</footer></article>';
}

/**
 * Notes grouped by routine: the routine with the most urgent note first, its
 * top three shown and the rest folded, so one busy routine cannot bury the
 * others.
 */
function watcher_render_grouped(array $notes, bool $isAdmin): void
{
    $groups = [];
    foreach ($notes as $note) {
        $groups[(string)$note['rule_id']][] = $note;
    }
    uasort($groups, static function (array $a, array $b): int {
        return [(int)$b[0]['severity'], count($b)] <=> [(int)$a[0]['severity'], count($a)];
    });
    foreach ($groups as $ruleNotes) {
        $count = count($ruleNotes);
        echo '<section class="wt-group">';
        if ($count > 1) {
            echo '<h3 class="wt-group-head">' . bakery_ui_h($ruleNotes[0]['name'])
                . ' <span class="wt-count">' . $count . '</span></h3>';
        }
        echo '<div class="wt-feed">';
        foreach (array_slice($ruleNotes, 0, 3) as $note) {
            watcher_render_note($note, $isAdmin);
        }
        echo '</div>';
        if ($count > 3) {
            echo '<details class="wt-more"><summary>' . bakery_ui_h(bakery_t('watcher.more', ['n' => $count - 3])) . '</summary><div class="wt-feed">';
            foreach (array_slice($ruleNotes, 3) as $note) {
                watcher_render_note($note, $isAdmin);
            }
            echo '</div></details>';
        }
        echo '</section>';
    }
}

function watcher_render_journal_line(array $line): void
{
    $outcome = (string)$line['outcome'];
    echo '<li class="wt-j wt-j-' . bakery_ui_h($outcome) . '">';
    echo '<span class="wt-j-time">' . bakery_ui_h(watcher_ago((int)$line['age_min'])) . '</span>';
    echo '<span class="wt-j-outcome">' . bakery_ui_h(bakery_t('watcher.outcome.' . $outcome)) . '</span> ';
    if (!empty($line['title'])) {
        $anchor = $line['note_id'] ? '#note-' . (int)$line['note_id'] : '';
        echo '<span class="wt-j-text">' . bakery_ui_h($line['title']) . '</span>';
        unset($anchor);
    } else {
        $detail = (string)($line['detail'] ?? '');
        $text = $outcome === 'checked'
            ? bakery_t('watcher.journal.checked', ['name' => $line['name'] ?? $line['rule_id'], 'hits' => (int)$line['hits'], 'ms' => (int)$line['ms']])
            : bakery_t('watcher.journal.other', ['name' => $line['name'] ?? $line['rule_id'], 'detail' => $detail]);
        echo '<span class="wt-j-text">' . bakery_ui_h($text) . '</span>';
        if ($outcome === 'checked' && $detail !== '' && $detail !== 'nothing found' && $detail !== 'unchanged') {
            echo ' <span class="wt-j-detail">(' . bakery_ui_h($detail) . ')</span>';
        }
    }
    echo '</li>';
}

$page_title = bakery_t('page.watcher');
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/nav.php';
$lastRun = $runs[0] ?? null;
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/watcher.css'); ?>">
<main class="wt-page" id="watcher" data-latest="<?php echo (int)$latestJournalId; ?>" data-view="<?php echo bakery_ui_h($view); ?>">
  <header class="wt-top">
    <div>
      <h1><?php bakery_te('watcher.heading'); ?></h1>
      <p class="wt-sub"><?php bakery_te('watcher.subheading'); ?></p>
    </div>
    <div class="wt-pulse" aria-live="polite">
      <?php if ($watcherReady): ?>
        <span class="wt-dot" aria-hidden="true"></span>
        <span id="wt-pulse-text"><?php
          echo $lastRun
              ? bakery_ui_h(bakery_t('watcher.last_pass', [
                  'ago' => watcher_ago((int)floor(((int)$lastRun['age_s']) / 60)),
                  'rules' => (int)$lastRun['rules_run'],
                  'ms' => (int)$lastRun['total_ms'],
              ]))
              : bakery_ui_h(bakery_t('watcher.no_pass_yet'));
        ?></span>
        <?php if ($watcherIsAdmin): ?>
        <form method="post" class="wt-inline" data-watcher-form>
          <?php echo bakery_csrf_field(); ?>
          <input type="hidden" name="action" value="run_now">
          <button type="submit" class="wt-btn"><?php bakery_te('watcher.run_now'); ?></button>
        </form>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </header>

  <?php if (!$watcherReady): ?>
    <div class="wt-empty"><?php bakery_te('watcher.not_installed'); ?></div>
  <?php else: ?>
  <nav class="wt-tabs" aria-label="<?php bakery_te('watcher.heading'); ?>">
    <?php
    $tabCounts = [
        'now' => $counts['now_count'] ?? 0,
        'ideas' => $counts['open_count'] ?? 0,
        'questions' => $counts['question_count'] ?? 0,
    ];
    foreach ($watcherViews as $tab):
        $active = $tab === $view;
    ?>
      <a href="<?php echo bakery_ui_h(watcher_url(['view' => $tab, 'domain' => '', 'kind' => '', 'quiet' => ''])); ?>"
         class="<?php echo $active ? 'is-active' : ''; ?>" <?php echo $active ? 'aria-current="page"' : ''; ?>>
        <?php bakery_te('watcher.tab.' . $tab); ?>
        <?php if (!empty($tabCounts[$tab])): ?><span class="wt-count"><?php echo (int)$tabCounts[$tab]; ?></span><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </nav>

  <div id="wt-fresh" class="wt-fresh" hidden>
    <a href="<?php echo bakery_ui_h(watcher_url()); ?>"><?php bakery_te('watcher.fresh'); ?></a>
  </div>

  <section class="wt-main" id="wt-main">
  <?php if ($view === 'now'): ?>
    <div class="wt-stats">
      <a class="wt-stat" href="<?php echo bakery_ui_h(watcher_url(['view' => 'ideas'])); ?>"><strong><?php echo (int)($counts['open_count'] ?? 0); ?></strong><span><?php bakery_te('watcher.stat.open'); ?></span></a>
      <a class="wt-stat wt-stat-urgent" href="<?php echo bakery_ui_h(watcher_url(['view' => 'ideas'])); ?>"><strong><?php echo (int)($counts['urgent_count'] ?? 0); ?></strong><span><?php bakery_te('watcher.stat.urgent'); ?></span></a>
      <a class="wt-stat" href="<?php echo bakery_ui_h(watcher_url(['view' => 'questions'])); ?>"><strong><?php echo (int)($counts['question_count'] ?? 0); ?></strong><span><?php bakery_te('watcher.stat.questions'); ?></span></a>
    </div>
    <h2><?php bakery_te('watcher.now.happening'); ?></h2>
    <?php if ($notes === []): ?>
      <p class="wt-empty"><?php bakery_te('watcher.now.quiet'); ?></p>
    <?php else: ?>
      <div class="wt-feed"><?php foreach ($notes as $note) { watcher_render_note($note, $watcherIsAdmin); } ?></div>
    <?php endif; ?>
    <h2><?php bakery_te('watcher.now.latest'); ?></h2>
    <?php if ($journal === []): ?>
      <p class="wt-empty"><?php bakery_te('watcher.reasoning.empty'); ?></p>
    <?php else: ?>
      <ul class="wt-journal"><?php foreach ($journal as $line) { watcher_render_journal_line($line); } ?></ul>
      <p><a href="<?php echo bakery_ui_h(watcher_url(['view' => 'reasoning'])); ?>"><?php bakery_te('watcher.now.all_reasoning'); ?></a></p>
    <?php endif; ?>

  <?php elseif ($view === 'ideas' || $view === 'questions' || $view === 'done'): ?>
    <?php if ($view !== 'questions'): ?>
    <form class="wt-filters" method="get">
      <input type="hidden" name="view" value="<?php echo bakery_ui_h($view); ?>">
      <label><?php bakery_te('watcher.filter.area'); ?>
        <select name="domain" onchange="this.form.submit()">
          <option value=""><?php bakery_te('watcher.filter.all'); ?></option>
          <?php foreach (BAKERY_WATCHER_DOMAINS as $d): ?>
            <option value="<?php echo bakery_ui_h($d); ?>" <?php echo $filters['domain'] === $d ? 'selected' : ''; ?>><?php echo bakery_ui_h(watcher_domain_label($d)); ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label><?php bakery_te('watcher.filter.kind'); ?>
        <select name="kind" onchange="this.form.submit()">
          <option value=""><?php bakery_te('watcher.filter.all'); ?></option>
          <?php foreach (['risk', 'idea', 'improvement', 'tip'] as $k): ?>
            <option value="<?php echo bakery_ui_h($k); ?>" <?php echo $filters['kind'] === $k ? 'selected' : ''; ?>><?php echo bakery_ui_h(watcher_kind_label($k)); ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <noscript><button type="submit" class="wt-btn"><?php bakery_te('watcher.filter.apply'); ?></button></noscript>
    </form>
    <?php endif; ?>
    <p class="wt-intro"><?php bakery_te('watcher.intro.' . $view); ?></p>
    <?php if ($notes === []): ?>
      <p class="wt-empty"><?php bakery_te('watcher.empty.' . $view); ?></p>
    <?php elseif ($view === 'done'): ?>
      <div class="wt-feed"><?php foreach ($notes as $note) { watcher_render_note($note, $watcherIsAdmin); } ?></div>
    <?php else: ?>
      <?php watcher_render_grouped($notes, $watcherIsAdmin); ?>
    <?php endif; ?>

  <?php elseif ($view === 'reasoning'): ?>
    <p class="wt-intro"><?php bakery_te('watcher.intro.reasoning'); ?></p>
    <p><a href="<?php echo bakery_ui_h(watcher_url(['quiet' => $showQuiet ? '' : '1'])); ?>"><?php bakery_te($showQuiet ? 'watcher.reasoning.hide_quiet' : 'watcher.reasoning.show_quiet'); ?></a></p>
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
        <table class="wt-table">
          <thead><tr>
            <th><?php bakery_te('watcher.col.when'); ?></th><th><?php bakery_te('watcher.col.trigger'); ?></th>
            <th><?php bakery_te('watcher.col.rules'); ?></th><th><?php bakery_te('watcher.col.found'); ?></th><th><?php bakery_te('watcher.col.ms'); ?></th>
          </tr></thead>
          <tbody>
          <?php foreach ($runs as $run): ?>
            <tr>
              <td><?php echo bakery_ui_h(watcher_ago((int)floor(((int)$run['age_s']) / 60))); ?></td>
              <td><?php echo bakery_ui_h(bakery_t('watcher.trigger.' . $run['trigger_kind'])); ?></td>
              <td><?php echo (int)$run['rules_run']; ?><?php if ((int)$run['rules_skipped'] > 0): ?> <span class="wt-muted">(+<?php echo (int)$run['rules_skipped']; ?>)</span><?php endif; ?></td>
              <td><?php echo bakery_ui_h(bakery_t('watcher.run_found', ['new' => (int)$run['notes_new'], 'changed' => (int)$run['notes_changed'], 'cleared' => (int)$run['notes_cleared']])); ?><?php if ((int)$run['errors'] > 0): ?> <span class="wt-error"><?php echo bakery_ui_h(bakery_t('watcher.run_errors', ['n' => (int)$run['errors']])); ?></span><?php endif; ?></td>
              <td><?php echo (int)$run['total_ms']; ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

  <?php elseif ($view === 'routines'): ?>
    <div class="wt-learn">
      <h2><?php bakery_te('watcher.learn.heading'); ?></h2>
      <ol>
        <li><?php bakery_te('watcher.learn.one'); ?></li>
        <li><?php bakery_te('watcher.learn.two'); ?></li>
        <li><?php bakery_te('watcher.learn.three'); ?></li>
      </ol>
    </div>
    <table class="wt-table wt-rules">
      <thead><tr>
        <th><?php bakery_te('watcher.col.rule'); ?></th><th><?php bakery_te('watcher.col.area'); ?></th>
        <th><?php bakery_te('watcher.col.every'); ?></th><th><?php bakery_te('watcher.col.fired'); ?></th>
        <th><?php bakery_te('watcher.col.open'); ?></th><th><?php bakery_te('watcher.col.votes'); ?></th>
        <th><?php bakery_te('watcher.col.last'); ?></th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($board as $r): ?>
        <tr class="<?php echo $r['muted'] ? 'is-muted' : ''; ?>">
          <td>
            <strong><?php echo bakery_ui_h($r['name']); ?></strong>
            <span class="wt-muted">v<?php echo (int)$r['version']; ?></span>
            <?php if ($r['changed'] !== ''): ?><div class="wt-muted"><?php echo bakery_ui_h($r['changed']); ?></div><?php endif; ?>
            <?php if ($r['last_error'] !== ''): ?><div class="wt-error"><?php echo bakery_ui_h($r['last_error']); ?></div><?php endif; ?>
          </td>
          <td><?php echo bakery_ui_h(watcher_domain_label($r['domain'])); ?> · <?php echo bakery_ui_h(watcher_kind_label($r['kind'])); ?></td>
          <td><?php echo bakery_ui_h(watcher_cadence_label($r['cadence'])); ?></td>
          <td><?php echo (int)$r['fires']; ?>/<?php echo (int)$r['runs']; ?></td>
          <td><?php echo (int)$r['open_notes']; ?></td>
          <td>👍 <?php echo (int)$r['useful']; ?> · 👎 <?php echo (int)$r['not_useful']; ?> · ✓ <?php echo (int)$r['done']; ?></td>
          <td><?php echo $r['last_age_s'] === null ? '—' : bakery_ui_h(watcher_ago((int)floor($r['last_age_s'] / 60))) . ' · ' . (int)$r['last_ms'] . ' ms'; ?></td>
          <td>
            <?php if (!$watcherIsAdmin): ?>
              <?php if ($r['muted']): ?><span class="wt-muted"><?php bakery_te($r['muted'] === 2 ? 'watcher.rule.auto_muted_label' : 'watcher.rule.muted_label'); ?></span><?php endif; ?>
            <?php else: ?>
            <form method="post" data-watcher-form class="wt-inline">
              <?php echo bakery_csrf_field(); ?>
              <input type="hidden" name="rule_id" value="<?php echo bakery_ui_h($r['id']); ?>">
              <input type="hidden" name="action" value="<?php echo $r['muted'] ? 'unmute' : 'mute'; ?>">
              <button type="submit" class="wt-btn"><?php bakery_te($r['muted'] === 2 ? 'watcher.rule.auto_muted' : ($r['muted'] ? 'watcher.rule.unmute' : 'watcher.rule.mute')); ?></button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  </section>
  <?php endif; ?>
</main>
<script>
(function () {
  var root = document.getElementById('watcher');
  if (!root) { return; }
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  // Feedback buttons post in place and fade the card, so a long list keeps its scroll.
  root.addEventListener('submit', function (event) {
    var form = event.target.closest('form[data-watcher-form]');
    if (!form || !window.fetch) { return; }
    event.preventDefault();
    var body = new FormData(form);
    var button = form.querySelector('button');
    if (button) { button.disabled = true; }
    fetch('watcher.php', { method: 'POST', body: body, credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json', 'X-CSRF-Token': csrf } })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data || !data.success) { if (button) { button.disabled = false; } return; }
        var action = body.get('note_action') || body.get('action');
        var card = form.closest('.wt-note');
        if (card && ['done', 'not_useful', 'snooze', 'reopen'].indexOf(action) !== -1) {
          card.classList.add('is-gone');
          setTimeout(function () { card.remove(); }, 350);
        } else {
          window.location.reload();
        }
      })
      .catch(function () { if (button) { button.disabled = false; } });
  });
  // Every minute: one Watcher pass on the server, then show "new findings" if the log moved.
  var latest = parseInt(root.getAttribute('data-latest') || '0', 10);
  function poll() {
    if (document.hidden) { return; }
    fetch('watcher.php?view=poll', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (!data || !data.ready) { return; }
        if (data.latest_journal_id > latest) {
          // Reload by itself only on "Right now", scrolled to the top, with
          // nothing open or being typed; anywhere else offer a refresh link.
          var busy = (document.activeElement && document.activeElement.tagName === 'TEXTAREA')
            || document.querySelector('details[open]') || window.scrollY > 80;
          var fresh = document.getElementById('wt-fresh');
          if (root.getAttribute('data-view') === 'now' && !busy) { window.location.reload(); }
          else if (fresh) { fresh.hidden = false; }
        }
      })
      .catch(function () {});
  }
  setInterval(poll, 60000);
})();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
