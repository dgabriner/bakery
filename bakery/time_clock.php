<?php
/**
 * Personal time clock. Cashiers land here after login. Drivers open it
 * from their route bar and return to the stop they were on.
 * Managers and administrators also see who is in, today's punches, the week,
 * and a punch review for open, long, and next-morning shifts.
 */
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/time_clock.php';
require_once __DIR__ . '/includes/login_usage.php';

bakery_require_role(['cashier', 'manager', 'administrator', 'driver', 'driver_assistant', 'baker']);

$user = bakery_current_user();
$userId = (int)($user['id'] ?? 0);
$role = (string)($user['role_slug'] ?? '');
$canSeeBoard = in_array($role, ['administrator', 'manager'], true);
$ready = bakery_time_clock_ready($db);

if (($_GET['export'] ?? '') === 'csv') {
    $export = bakery_time_clock_payroll_csv($db, $role, (string)($_GET['week'] ?? ''));
    http_response_code((int)$export['status']);
    if ((int)$export['status'] !== 200) {
        header('Content-Type: text/plain; charset=utf-8');
        echo "Forbidden: your role cannot access this resource.\n";
        exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
    header('Cache-Control: no-store');
    echo $export['body'];
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    bakery_require_csrf();
    $action = (string)($_POST['action'] ?? '');
    $notice = 'save_failed';
    if (!$ready) {
        $notice = 'not_ready';
    } elseif ($action === 'clock_in') {
        $result = bakery_time_clock_in($db, $userId);
        $notice = !empty($result['ok']) ? 'in' : (string)($result['error'] ?? 'save_failed');
    } elseif ($action === 'clock_out') {
        $leaveAt = trim((string)($_POST['leave_at'] ?? ''));
        $result = bakery_time_clock_out($db, $userId, $leaveAt !== '' ? $leaveAt : null);
        $notice = !empty($result['ok']) ? 'out' : (string)($result['error'] ?? 'save_failed');
        if (($result['error'] ?? '') === 'leave_time_required') {
            $location = BASE_URL . 'time_clock.php?leave=1';
            $returnTo = bakery_time_clock_safe_return((string)($_POST['return'] ?? ''));
            if ($returnTo !== '') {
                $location .= '&return=' . rawurlencode($returnTo);
            }
            header('Location: ' . $location);
            exit;
        }
    } elseif ($action === 'override') {
        if (!$canSeeBoard) {
            $notice = 'forbidden';
        } else {
            $result = bakery_time_clock_override(
                $db,
                $userId,
                $role,
                (int)($_POST['punch_id'] ?? 0),
                (string)($_POST['clock_in'] ?? ''),
                (string)($_POST['clock_out'] ?? ''),
                (string)($_POST['note'] ?? '')
            );
            $notice = !empty($result['ok']) ? 'override' : (string)($result['error'] ?? 'save_failed');
        }
    } elseif ($action === 'review_close') {
        if (!$canSeeBoard) {
            $notice = 'forbidden';
        } else {
            $result = bakery_time_clock_review_close(
                $db,
                $userId,
                $role,
                (int)($_POST['punch_id'] ?? 0)
            );
            $notice = !empty($result['ok']) ? 'review_closed' : (string)($result['error'] ?? 'save_failed');
        }
    } elseif ($action === 'review_keep') {
        if (!$canSeeBoard) {
            $notice = 'forbidden';
        } else {
            $result = bakery_time_clock_review_keep(
                $db,
                $userId,
                $role,
                (int)($_POST['punch_id'] ?? 0)
            );
            $notice = !empty($result['ok']) ? 'review_kept' : (string)($result['error'] ?? 'save_failed');
        }
    }
    $usageOutcome = in_array($notice, ['in', 'out', 'override', 'review_closed', 'review_kept'], true) ? 'finished' : 'errored';
    $usageAction = in_array($action, ['clock_in', 'clock_out', 'override', 'review_close', 'review_keep'], true) ? $action : '';
    if ($usageAction !== '') {
        bakery_login_usage_record_current($db, $usageAction, ['status' => $notice], $usageOutcome);
    }
    $returnTo = bakery_time_clock_safe_return((string)($_POST['return'] ?? ''));
    if (($notice === 'in' || $notice === 'out') && $returnTo !== '') {
        // ?clock=in|out lets the page under the bar say the punch was saved.
        $returnTo = (string)preg_replace('/([?&])clock=(?:in|out)(?:&|$)/', '$1', $returnTo);
        $returnTo = rtrim($returnTo, '?&');
        $returnTo .= (strpos($returnTo, '?') === false ? '?' : '&') . 'clock=' . $notice;
        header('Location: ' . $returnTo);
        exit;
    }
    if ($notice === 'out' && trim((string)($_POST['leave_at'] ?? '')) !== '') {
        $notice = 'leave_saved';
    }
    $location = BASE_URL . 'time_clock.php?notice=' . rawurlencode($notice);
    if ($action === 'override' || $action === 'review_close' || $action === 'review_keep') {
        $location .= '&week=' . rawurlencode(bakery_time_clock_week_monday((string)($_POST['week'] ?? '')));
        $focus = (string)($_POST['focus'] ?? '');
        $location .= ($action === 'review_close' || $action === 'review_keep' || $focus === 'review') ? '#time-clock-review' : '#time-clock-week';
    }
    header('Location: ' . $location);
    exit;
}

$notice = (string)($_GET['notice'] ?? '');
$noticeKeys = [
    'already_in' => 'time_clock.notice_already_in',
    'not_in' => 'time_clock.notice_not_in',
    'not_ready' => 'time_clock.not_ready',
    'save_failed' => 'time_clock.save_failed',
    'override' => 'time_clock.notice_override',
    'forbidden' => 'time_clock.notice_forbidden',
    'bad_time' => 'time_clock.bad_time',
    'out_before_in' => 'time_clock.out_before_in',
    'future' => 'time_clock.future',
    'note_required' => 'time_clock.note_required',
    'not_found' => 'time_clock.not_found',
    'review_closed' => 'time_clock.review_closed',
    'not_open' => 'time_clock.review_not_open',
    'not_stale' => 'time_clock.review_not_stale',
    'review_kept' => 'time_clock.notice_override',
    'overlap' => 'time_clock.review_overlap',
    'leave_time_required' => 'time_clock.leave_required',
    'leave_saved' => 'time_clock.leave_saved',
];
$noticeKey = $noticeKeys[$notice] ?? '';
// The page's own punch button lands here with notice=in|out: say it worked.
$noticeText = $noticeKey !== '' ? bakery_t($noticeKey) : '';
if (($notice === 'in' || $notice === 'out') && $ready) {
    $noticePunch = $notice === 'in' ? bakery_time_clock_open_punch($db, $userId) : null;
    $noticeStamp = is_array($noticePunch) ? (string)($noticePunch['clock_in_at'] ?? '') : '';
    $noticeText = bakery_t($notice === 'in' ? 'time_clock.notice_in_at' : 'time_clock.notice_out_at', [
        'time' => bakery_time_clock_format_time($noticeStamp !== '' ? $noticeStamp : date('Y-m-d H:i:s')),
    ]);
}

$weekMonday = bakery_time_clock_week_monday((string)($_GET['week'] ?? ''));
$overridesReady = $ready && bakery_time_clock_overrides_ready($db);
$week = $canSeeBoard && $ready ? bakery_time_clock_week($db, $weekMonday) : null;
$open = $ready ? bakery_time_clock_open_punch($db, $userId) : null;
$clockedIn = is_array($open);
$openSplit = bakery_time_clock_split_open($canSeeBoard && $ready ? bakery_time_clock_who_is_in($db) : []);
$whoIsIn = $openSplit['now'];
$whoEarlier = $openSplit['earlier'];
$todayPunches = $canSeeBoard && $ready ? bakery_time_clock_punches_for_operating_day($db, bakery_time_clock_board_day()) : [];
$reviewRows = $canSeeBoard && $ready ? bakery_time_clock_review($db) : [];
$needsLeave = $clockedIn && bakery_time_clock_needs_leave_time($open);
$leaveEstimate = $needsLeave ? bakery_time_clock_leave_estimate($db, $open) : '';
$leaveReturn = bakery_time_clock_safe_return((string)($_GET['return'] ?? ''));

$page_title = bakery_t('page.time_clock');
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/nav.php';

$h = static function (string $value): string {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
};
$dayShort = [
    '1' => 'day.mon_short',
    '2' => 'day.tue_short',
    '3' => 'day.wed_short',
    '4' => 'day.thu_short',
    '5' => 'day.fri_short',
    '6' => 'day.sat_short',
    '7' => 'day.sun_short',
];
$flagKey = static function (string $flag): string {
    switch ($flag) {
        case 'no_out':
            return 'time_clock.flag_no_out';
        case 'long':
            return 'time_clock.flag_long';
        case 'next_day':
            return 'time_clock.flag_next_day';
        case 'auto_closed':
            return 'time_clock.flag_auto_closed';
        case 'estimated':
            return 'time_clock.flag_estimated';
        default:
            return 'time_clock.flag_no_out';
    }
};
$renderFix = static function (array $punch, string $anchor = 'week') use ($h, $weekMonday, $overridesReady, $flagKey): void {
    $compact = $anchor === 'review';
    $foldForm = $anchor === 'week';
    $flags = is_array($punch['flags'] ?? null) ? $punch['flags'] : [];
    $inValue = bakery_time_clock_local_input((string)($punch['clock_in_at'] ?? ''));
    $outValue = bakery_time_clock_local_input(isset($punch['clock_out_at']) && $punch['clock_out_at'] !== null && $punch['clock_out_at'] !== '' ? (string)$punch['clock_out_at'] : null);
    ?>
    <article class="time-clock__fix<?php echo $flags ? ' time-clock__fix--flag' : ''; ?>">
      <?php if (!$compact): ?>
      <p class="time-clock__fix-when">
        <?php echo $h(bakery_time_clock_format_time((string)$punch['clock_in_at'])); ?>
        <?php echo bakery_locale_range_word(); ?>
        <?php echo $h($punch['clock_out_at'] ? bakery_time_clock_format_time((string)$punch['clock_out_at']) : bakery_t('time_clock.still_in')); ?>
        <?php if (!empty($punch['original_clock_in_at'])): ?>
          <span class="time-clock__corrected"><?php echo $h(bakery_t('time_clock.corrected')); ?></span>
        <?php endif; ?>
      </p>
      <?php if ($flags): ?>
        <ul class="time-clock__flags">
          <?php foreach ($flags as $flag): ?>
            <li><?php echo $h(bakery_t($flagKey((string)$flag))); ?></li>
          <?php endforeach; ?>
        </ul>
        <?php if (in_array('auto_closed', $flags, true)): ?>
          <p class="time-clock__was"><?php echo $h(bakery_t('time_clock.system_note')); ?></p>
        <?php endif; ?>
      <?php endif; ?>
      <?php if (!empty($punch['original_clock_in_at'])): ?>
        <p class="time-clock__was"><?php echo $h(bakery_t('time_clock.was', [
            'time' => bakery_time_clock_format_time((string)$punch['original_clock_in_at'])
                . ' ' . bakery_locale_range_word() . ' '
                . ($punch['original_clock_out_at'] ? bakery_time_clock_format_time((string)$punch['original_clock_out_at']) : bakery_t('time_clock.still_in')),
        ])); ?></p>
        <?php if (!empty($punch['override_note'])): ?>
          <p class="time-clock__was"><?php echo $h((string)$punch['override_note']); ?></p>
        <?php endif; ?>
      <?php endif; ?>
      <?php if (!empty($punch['editor_name'])): ?>
        <p class="time-clock__was"><?php echo $h(bakery_time_clock_changed_by_label((string)$punch['editor_name'])); ?></p>
      <?php endif; ?>
      <?php endif; ?>
      <?php if ($foldForm && $overridesReady): ?>
        <details class="time-clock__edit">
          <summary><?php echo $h(bakery_t('time_clock.review_edit')); ?></summary>
      <?php endif; ?>
      <?php if ($overridesReady): ?>
        <form method="post" action="<?php echo $h(BASE_URL . 'time_clock.php'); ?>"<?php echo $anchor === 'review' ? ' aria-labelledby="time-clock-review-' . (int)$punch['id'] . '"' : ''; ?>>
          <?php echo bakery_csrf_field(); ?>
          <input type="hidden" name="action" value="override">
          <input type="hidden" name="punch_id" value="<?php echo (int)$punch['id']; ?>">
          <input type="hidden" name="week" value="<?php echo $h($weekMonday); ?>">
          <input type="hidden" name="focus" value="<?php echo $h($anchor); ?>">
          <label class="time-clock__field"><?php echo $h(bakery_t('time_clock.col_in')); ?>
            <input type="datetime-local" name="clock_in" required value="<?php echo $h($inValue); ?>">
          </label>
          <label class="time-clock__field"><?php echo $h(bakery_t('time_clock.col_out')); ?>
            <input type="datetime-local" name="clock_out" value="<?php echo $h($outValue); ?>"<?php echo $punch['clock_out_at'] ? ' required' : ''; ?>>
          </label>
          <label class="time-clock__field"><?php echo $h(bakery_t('time_clock.override_note')); ?>
            <input name="note" required maxlength="255" value="" enterkeyhint="done">
          </label>
          <button class="time-clock__save" type="submit"><?php echo $h(bakery_t('time_clock.override_save')); ?></button>
        </form>
        <?php if ($foldForm): ?>
        </details>
        <?php endif; ?>
      <?php else: ?>
        <p class="time-clock__was"><?php echo $h(bakery_t('time_clock.not_ready')); ?></p>
      <?php endif; ?>
    </article>
    <?php
};
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/time_clock.css'); ?>">

<main class="time-clock<?php echo $canSeeBoard ? ' time-clock--manager' : ''; ?>">
  <header class="time-clock__hero">
    <p class="time-clock__eyebrow"><?php echo $h(bakery_navigation_role_label($role)); ?></p>
    <h1><?php echo $h(bakery_t('time_clock.title')); ?></h1>
    <p class="time-clock__lead"><?php echo $h((string)($user['display_name'] ?? '')); ?></p>
  </header>

  <?php if ($noticeText !== ''): ?>
    <p class="time-clock__notice" role="status"><?php echo $h($noticeText); ?></p>
  <?php endif; ?>

  <?php if (!$ready): ?>
    <p class="time-clock__notice"><?php echo $h(bakery_t('time_clock.not_ready')); ?></p>
  <?php else: ?>
    <section class="time-clock__card" aria-live="polite">
      <?php if ($clockedIn): ?>
        <p class="time-clock__status time-clock__status--in"><?php echo $h(bakery_time_clock_open_label($open)); ?></p>
      <?php else: ?>
        <p class="time-clock__status"><?php echo $h(bakery_t('time_clock.status_out')); ?></p>
      <?php endif; ?>
      <?php if ($needsLeave): ?>
        <p class="time-clock__leave-help"><?php echo $h(bakery_t('time_clock.leave_help')); ?></p>
        <form method="post" action="<?php echo $h(BASE_URL . 'time_clock.php'); ?>" class="time-clock__leave" data-lock-save>
          <?php echo bakery_csrf_field(); ?>
          <input type="hidden" name="action" value="clock_out">
          <?php if ($leaveReturn !== ''): ?>
            <input type="hidden" name="return" value="<?php echo $h($leaveReturn); ?>">
          <?php endif; ?>
          <label class="time-clock__field"><?php echo $h(bakery_t('time_clock.when_left')); ?>
            <input type="datetime-local" name="leave_at" required value="<?php echo $h(bakery_time_clock_local_input($leaveEstimate)); ?>">
          </label>
          <button class="time-clock__punch time-clock__punch--out" type="submit">
            <?php echo $h(bakery_t('time_clock.leave_save')); ?>
          </button>
        </form>
      <?php else: ?>
      <form method="post" action="<?php echo $h(BASE_URL . 'time_clock.php'); ?>" data-lock-save>
        <?php echo bakery_csrf_field(); ?>
        <input type="hidden" name="action" value="<?php echo $clockedIn ? 'clock_out' : 'clock_in'; ?>">
        <button class="time-clock__punch<?php echo $clockedIn ? ' time-clock__punch--out' : ''; ?>" type="submit">
          <?php echo $h(bakery_t($clockedIn ? 'time_clock.clock_out' : 'time_clock.clock_in')); ?>
        </button>
      </form>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <?php if ($canSeeBoard): ?>
    <?php if ($ready): ?>
    <section class="time-clock__review" id="time-clock-review" aria-labelledby="time-clock-review-title">
      <h2 id="time-clock-review-title"><?php echo $h(bakery_t('time_clock.review_title')); ?></h2>
      <p class="time-clock__earlier"><?php echo $h(bakery_t('time_clock.review_help_held')); ?></p>
      <?php if (!$reviewRows): ?>
        <p class="time-clock__empty"><?php echo $h(bakery_t('time_clock.review_empty')); ?></p>
      <?php else: ?>
        <ul class="time-clock__review-list">
          <?php foreach ($reviewRows as $punch): ?>
            <?php
              $reviewOpen = empty($punch['clock_out_at']);
              $reviewFlags = is_array($punch['flags'] ?? null) ? $punch['flags'] : [];
            ?>
            <li class="time-clock__review-row">
              <div class="time-clock__review-who">
                <h3 id="time-clock-review-<?php echo (int)$punch['id']; ?>"><?php echo $h((string)$punch['display_name']); ?></h3>
                <span class="time-clock__role"><?php echo $h(bakery_navigation_role_label((string)($punch['role_slug'] ?? ''))); ?></span>
                <p class="time-clock__fix-when">
                  <?php echo $h(bakery_time_clock_format_time((string)$punch['clock_in_at'])); ?>
                  <?php echo bakery_locale_range_word(); ?>
                  <?php echo $h($reviewOpen ? bakery_t('time_clock.still_in') : bakery_time_clock_format_time((string)$punch['clock_out_at'])); ?>
                </p>
                <?php if ($reviewFlags): ?>
                  <ul class="time-clock__flags">
                    <?php foreach ($reviewFlags as $flag): ?>
                      <li><?php echo $h(bakery_t($flagKey((string)$flag))); ?></li>
                    <?php endforeach; ?>
                  </ul>
                <?php endif; ?>
                <?php if (!bakery_time_clock_counts_for_payroll($punch)): ?>
                  <p class="time-clock__needs-review"><?php echo $h(bakery_t('time_clock.needs_review')); ?></p>
                <?php endif; ?>
              </div>
              <div class="time-clock__review-actions">
                <?php
                  $reviewIn = strtotime((string)($punch['clock_in_at'] ?? ''));
                  $reviewCanClose = $reviewOpen && $reviewIn !== false && bakery_time_clock_punch_is_stale($reviewIn, time());
                ?>
                <?php if ($reviewCanClose && $overridesReady): ?>
                  <form class="time-clock__close-form" method="post" action="<?php echo $h(BASE_URL . 'time_clock.php'); ?>" aria-labelledby="time-clock-review-<?php echo (int)$punch['id']; ?>">
                    <?php echo bakery_csrf_field(); ?>
                    <input type="hidden" name="action" value="review_close">
                    <input type="hidden" name="punch_id" value="<?php echo (int)$punch['id']; ?>">
                    <input type="hidden" name="week" value="<?php echo $h($weekMonday); ?>">
                    <button class="time-clock__close" type="submit"><?php echo $h(bakery_t('time_clock.review_close')); ?></button>
                  </form>
                <?php endif; ?>
                <?php if (!$reviewOpen && $overridesReady): ?>
                  <form class="time-clock__close-form" method="post" action="<?php echo $h(BASE_URL . 'time_clock.php'); ?>" aria-labelledby="time-clock-review-<?php echo (int)$punch['id']; ?>">
                    <?php echo bakery_csrf_field(); ?>
                    <input type="hidden" name="action" value="review_keep">
                    <input type="hidden" name="punch_id" value="<?php echo (int)$punch['id']; ?>">
                    <input type="hidden" name="week" value="<?php echo $h($weekMonday); ?>">
                    <button class="time-clock__close" type="submit"><?php echo $h(bakery_t('time_clock.review_keep')); ?></button>
                  </form>
                <?php endif; ?>
                <?php if ($overridesReady): ?>
                  <details class="time-clock__edit">
                    <summary><?php echo $h(bakery_t('time_clock.review_edit')); ?></summary>
                    <?php $renderFix($punch, 'review'); ?>
                  </details>
                <?php else: ?>
                  <p class="time-clock__was"><?php echo $h(bakery_t('time_clock.not_ready')); ?></p>
                <?php endif; ?>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="time-clock__board" id="time-clock-board">
      <?php if (is_array($week)): ?>
      <p class="time-clock__week-jump"><a href="#time-clock-week"><?php echo $h(bakery_time_clock_week_label((string)$week['monday'])); ?></a></p>
      <?php endif; ?>
      <?php if ($whoIsIn): ?>
      <h2><?php echo $h(bakery_t('time_clock.who_in')); ?></h2>
        <ul class="time-clock__people">
          <?php foreach ($whoIsIn as $person): ?>
            <li>
              <span class="time-clock__who">
                <strong><?php echo $h((string)$person['display_name']); ?></strong>
                <span class="time-clock__role"><?php echo $h(bakery_navigation_role_label((string)($person['role_slug'] ?? ''))); ?></span>
              </span>
              <span><?php echo $h(bakery_t('time_clock.since', ['time' => bakery_time_clock_format_time((string)$person['clock_in_at'])])); ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php elseif (!$whoEarlier): ?>
      <h2><?php echo $h(bakery_t('time_clock.who_in')); ?></h2>
        <p class="time-clock__empty"><?php echo $h(bakery_t('time_clock.nobody_in')); ?></p>
      <?php endif; ?>

      <?php if ($whoEarlier): ?>
        <h2 id="time-clock-earlier"><?php echo $h(bakery_t('time_clock.earlier_open_title')); ?></h2>
        <p class="time-clock__earlier"><?php echo $h(bakery_t('time_clock.earlier_open_help')); ?></p>
        <ul class="time-clock__people time-clock__people--earlier">
          <?php foreach ($whoEarlier as $person): ?>
            <li>
              <span class="time-clock__who">
                <strong><?php echo $h((string)$person['display_name']); ?></strong>
                <span class="time-clock__role"><?php echo $h(bakery_navigation_role_label((string)($person['role_slug'] ?? ''))); ?></span>
              </span>
              <span>
                <?php echo $h(bakery_time_clock_open_label($person)); ?>
                <a class="time-clock__earlier-fix" href="<?php echo $h(BASE_URL . 'time_clock.php?week=' . rawurlencode((string)$person['week_monday']) . '#time-clock-week'); ?>"><?php echo $h(bakery_t('time_clock.earlier_open_fix')); ?></a>
              </span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>

      <h2><?php echo $h(bakery_t('time_clock.today')); ?></h2>
      <?php if (!$todayPunches): ?>
        <p class="time-clock__empty"><?php echo $h(bakery_t('time_clock.no_punches')); ?></p>
      <?php else: ?>
        <table class="time-clock__table">
          <thead>
            <tr>
              <th><?php echo $h(bakery_t('time_clock.col_name')); ?></th>
              <th><?php echo $h(bakery_t('time_clock.col_role')); ?></th>
              <th><?php echo $h(bakery_t('time_clock.col_in')); ?></th>
              <th><?php echo $h(bakery_t('time_clock.col_out')); ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($todayPunches as $punch): ?>
              <tr>
                <td><?php echo $h((string)$punch['display_name']); ?></td>
                <td><?php echo $h(bakery_navigation_role_label((string)($punch['role_slug'] ?? ''))); ?></td>
                <td><?php echo $h(bakery_time_clock_format_time((string)$punch['clock_in_at'])); ?></td>
                <td><?php echo $h($punch['clock_out_at'] ? bakery_time_clock_format_time((string)$punch['clock_out_at']) : bakery_t('time_clock.still_in')); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </section>

    <?php if (is_array($week)): ?>
      <?php
        $prevMonday = date('Y-m-d', strtotime($week['monday'] . ' -7 days'));
        $nextMonday = date('Y-m-d', strtotime($week['monday'] . ' +7 days'));
        $showNext = $nextMonday <= bakery_time_clock_week_monday(null);
        $weekKind = bakery_time_clock_week_kind((string)$week['monday']);
        $weekRange = bakery_time_clock_week_range_parts((string)$week['monday']);
      ?>
      <section class="time-clock__week" id="time-clock-week">
        <p class="time-clock__export"><a href="<?php echo $h(BASE_URL . 'time_clock.php?export=csv&week=' . rawurlencode((string)$week['monday'])); ?>"><?php echo $h(bakery_t('time_clock.export_csv')); ?></a></p>
        <div class="time-clock__week-nav">
          <a href="<?php echo $h(BASE_URL . 'time_clock.php?week=' . rawurlencode($prevMonday) . '#time-clock-week'); ?>"><?php echo $h(bakery_t('time_clock.prev_week')); ?></a>
          <div class="time-clock__week-heading">
            <h2><?php echo $h(bakery_time_clock_week_label((string)$week['monday'])); ?></h2>
            <?php if ($weekKind !== 'range'): ?>
              <p class="time-clock__week-dates"><?php echo $h(bakery_t('time_clock.week_title', ['start' => $weekRange['start'], 'end' => $weekRange['end']])); ?></p>
            <?php endif; ?>
          </div>
          <?php if ($showNext): ?>
            <a href="<?php echo $h(BASE_URL . 'time_clock.php?week=' . rawurlencode($nextMonday) . '#time-clock-week'); ?>"><?php echo $h(bakery_t('time_clock.next_week')); ?></a>
          <?php else: ?>
            <span></span>
          <?php endif; ?>
        </div>
        <?php if (!$week['people']): ?>
          <p class="time-clock__empty"><?php echo $h(bakery_t('time_clock.week_empty')); ?></p>
        <?php endif; ?>
        <?php foreach ($week['people'] as $person): ?>
          <article class="time-clock__person">
            <header class="time-clock__person-head">
              <strong><?php echo $h((string)$person['display_name']); ?></strong>
              <span class="time-clock__role"><?php echo $h(bakery_navigation_role_label((string)$person['role_slug'])); ?></span>
              <?php if (!empty($person['needs_review']) && (int)$person['minutes'] === 0): ?>
                <span class="time-clock__needs-review"><?php echo $h(bakery_t('time_clock.needs_review')); ?></span>
              <?php else: ?>
                <span><?php echo $h(bakery_t('time_clock.week_total', ['time' => bakery_time_clock_format_duration((int)$person['minutes'])])); ?></span>
                <?php if (!empty($person['needs_review'])): ?>
                  <span class="time-clock__needs-review"><?php echo $h(bakery_t('time_clock.needs_review')); ?></span>
                <?php endif; ?>
              <?php endif; ?>
            </header>
            <div class="time-clock__days">
              <?php foreach ($week['days'] as $day): ?>
                <?php
                  $dayMinutes = (int)($person['days'][$day] ?? 0);
                  $dayReview = !empty($person['days_review'][$day]);
                ?>
                <div class="time-clock__day<?php echo ($dayMinutes > 12 * 60 || $dayReview) ? ' time-clock__day--flag' : ''; ?><?php echo $dayReview ? ' time-clock__day--review' : ''; ?>">
                  <span><?php echo $h(bakery_t($dayShort[(string)date('N', strtotime($day . ' 12:00:00'))])); ?></span>
                  <strong><?php
                    if ($dayReview && $dayMinutes === 0) {
                        echo $h(bakery_t('time_clock.needs_review'));
                    } elseif ($dayMinutes > 0) {
                        echo $h(bakery_time_clock_format_duration($dayMinutes));
                    } else {
                        echo '-';
                    }
                  ?></strong>
                </div>
              <?php endforeach; ?>
            </div>
            <?php foreach ($person['earlier'] as $punch): ?>
              <p class="time-clock__earlier"><?php echo $h(bakery_t('time_clock.still_open_earlier', ['time' => bakery_time_clock_format_time((string)$punch['clock_in_at'])])); ?></p>
              <?php $renderFix($punch); ?>
            <?php endforeach; ?>
            <?php foreach ($person['flagged'] as $punch): ?>
              <?php $renderFix($punch); ?>
            <?php endforeach; ?>
            <?php if ($person['other']): ?>
              <details class="time-clock__other">
                <summary><?php echo $h(bakery_t('time_clock.other_punches')); ?></summary>
                <?php foreach ($person['other'] as $punch): ?>
                  <?php $renderFix($punch, 'card'); ?>
                <?php endforeach; ?>
              </details>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </section>
    <?php endif; ?>
  <?php endif; ?>
</main>

<?php
require_once __DIR__ . '/includes/ui.php';
echo bakery_ui_script_tag();
?>
<script>
(function () {
  document.querySelectorAll('form[data-lock-save]').forEach(function (form) {
    form.addEventListener('submit', function () {
      var btn = form.querySelector('button[type="submit"]');
      if (btn) {
        btn.disabled = true;
      }
    });
  });
})();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
