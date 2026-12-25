<?php
/**
 * Delivery Manager: what the routes did against what they should do, the
 * suggestions to change them, setting routes, history, and what the manager
 * knows. Administrators and managers. See docs/DELIVERY_MANAGER.md.
 */
define('ACCESS_ALLOWED', true);
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/delivery_manager.php';

$user = bakery_current_user();
$access = bakery_dm_access_status($user);
if ($access === 302) {
    header('Location: ' . BASE_URL . 'login.php');
    exit;
}
if ($access !== 200) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden\n";
    exit;
}

$nowAt = new DateTimeImmutable('now', new DateTimeZone('America/Los_Angeles'));
$today = $nowAt->format('Y-m-d');
$tomorrow = $nowAt->modify('+1 day')->format('Y-m-d');
$yesterday = $nowAt->modify('-1 day')->format('Y-m-d');
$view = bakery_dm_parse_view((string)($_GET['view'] ?? $_GET['tab'] ?? 'today'));
$date = bakery_dm_parse_date((string)($_GET['date'] ?? ''), $today);
$routeDay = bakery_dm_parse_day($_GET['day'] ?? '', bakery_dm_day_of_date($tomorrow));
$weeks = bakery_dm_parse_weeks($_GET['weeks'] ?? '');
$optimizeDriver = max(0, (int)($_GET['optimize'] ?? 0));
$kindFilter = (string)($_GET['kind'] ?? '');
if (!isset(bakery_dm_kind_groups()[$kindFilter])) {
    $kindFilter = '';
}
$userId = isset($user['id']) && (int)$user['id'] > 0 ? (int)$user['id'] : null;
$ready = bakery_dm_ready($db);

$safeError = static function (Throwable $e): string {
    if ($e instanceof PDOException) {
        error_log('delivery manager: ' . $e->getMessage());
        return bakery_t('delivery_manager.error.generic');
    }
    $message = trim($e->getMessage());
    return $message === '' ? bakery_t('delivery_manager.error.generic') : $message;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bakery_require_csrf();
    $action = (string)($_POST['action'] ?? '');
    $postView = bakery_dm_parse_view((string)($_POST['view'] ?? $view));
    $postDate = bakery_dm_parse_date((string)($_POST['date'] ?? ''), $date);
    $postDay = bakery_dm_parse_day($_POST['day'] ?? '', $routeDay);
    $back = ['view' => $postView];
    if ($postView === 'today') {
        $back['date'] = $postDate === $today ? null : $postDate;
    } elseif ($postView === 'routes') {
        $back['day'] = $postDay;
    } elseif ($postView === 'suggestions' && $kindFilter !== '') {
        $back['kind'] = $kindFilter;
    }
    $alsoBuilt = !empty($_POST['also_built']);
    $flash = ['type' => 'success', 'text' => ''];
    try {
        switch ($action) {
            case 'refresh':
                $result = bakery_dm_suggestions_refresh($db, $today, 'manual');
                $flash['text'] = bakery_t('delivery_manager.flash.refreshed', ['open' => $result['open'], 'new' => $result['new']]);
                break;
            case 'apply_suggestion':
                $result = bakery_dm_suggestion_apply($db, (int)($_POST['suggestion_id'] ?? 0), $alsoBuilt, $userId, $today);
                $flash['text'] = $result['message'];
                break;
            case 'snooze_suggestion':
                bakery_dm_suggestion_decide($db, (int)($_POST['suggestion_id'] ?? 0), 'snooze', (string)($_POST['note'] ?? ''), $userId, $today);
                $flash['text'] = bakery_t('delivery_manager.flash.snoozed');
                break;
            case 'dismiss_suggestion':
                bakery_dm_suggestion_decide($db, (int)($_POST['suggestion_id'] ?? 0), 'dismiss', (string)($_POST['note'] ?? ''), $userId, $today);
                $flash['text'] = bakery_t('delivery_manager.flash.dismissed');
                break;
            case 'reopen_suggestion':
                bakery_dm_suggestion_decide($db, (int)($_POST['suggestion_id'] ?? 0), 'reopen', '', $userId, $today);
                $flash['text'] = bakery_t('delivery_manager.flash.reopened');
                break;
            case 'save_order':
                $ids = array_map('intval', (array)($_POST['customer_ids'] ?? []));
                if (isset($_POST['move_up'])) {
                    $ids = bakery_dm_nudge($ids, (int)$_POST['move_up'], -1);
                } elseif (isset($_POST['move_down'])) {
                    $ids = bakery_dm_nudge($ids, (int)$_POST['move_down'], 1);
                }
                $result = bakery_dm_save_route_order($db, (int)($_POST['driver_id'] ?? 0), $postDay, $ids, $alsoBuilt, $userId, $today);
                $flash['text'] = bakery_t('delivery_manager.flash.order_saved', [
                    'before' => bakery_dm_format_duration($result['minutes_before']),
                    'after' => bakery_dm_format_duration($result['minutes_after']),
                ]);
                if ($result['built'] > 0) {
                    $flash['text'] .= ' ' . bakery_t_count('delivery_manager.flash.built_changed_one', 'delivery_manager.flash.built_changed', (int)$result['built']);
                }
                break;
            case 'move_stop':
                $result = bakery_dm_move_store($db, (int)($_POST['customer_id'] ?? 0), $postDay, (int)($_POST['to_driver_id'] ?? 0), $alsoBuilt, $userId, $today);
                $flash['text'] = bakery_t('delivery_manager.flash.moved', ['position' => $result['position']]);
                if ($result['built'] > 0) {
                    $flash['text'] .= ' ' . bakery_t_count('delivery_manager.flash.built_changed_one', 'delivery_manager.flash.built_changed', (int)$result['built']);
                }
                break;
            case 'add_stop':
                $result = bakery_dm_move_store($db, (int)($_POST['customer_id'] ?? 0), $postDay, (int)($_POST['driver_id'] ?? 0), false, $userId, $today, null, null, 'add');
                $flash['text'] = bakery_t('delivery_manager.flash.added', ['position' => $result['position']]);
                break;
            case 'remove_stop':
                bakery_dm_remove_store($db, (int)($_POST['customer_id'] ?? 0), $postDay, $userId);
                $flash['text'] = bakery_t('delivery_manager.flash.removed');
                break;
            case 'apply_day_reorder':
                bakery_dm_apply_day_reorder(
                    $db,
                    (int)($_POST['driver_id'] ?? 0),
                    $postDate,
                    array_map('intval', (array)($_POST['daily_order_ids'] ?? [])),
                    $userId
                );
                $flash['text'] = bakery_t('delivery_manager.flash.day_reordered');
                break;
            case 'assign_unassigned':
                $assigned = bakery_dm_assign_unassigned(
                    $db,
                    (int)($_POST['daily_order_id'] ?? 0),
                    (int)($_POST['driver_id'] ?? 0),
                    $postDate,
                    $userId
                );
                $flash['text'] = bakery_dm_t('delivery_manager.flash.assigned', [
                    'count' => (int)$assigned['stop_count'],
                    'limit' => (int)$assigned['max_stops'],
                ]);
                break;
            case 'refresh_background':
                $result = bakery_dm_suggestions_refresh($db, $today, 'page');
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => empty($result['locked']),
                    'locked' => !empty($result['locked']),
                    'open' => (int)$result['open'],
                    'new' => (int)$result['new'],
                ]);
                exit;
            case 'save_rule':
                bakery_dm_rule_save($db, $_POST, $userId);
                $flash['text'] = bakery_t('delivery_manager.flash.rule_saved');
                break;
            case 'remove_rule':
                bakery_dm_rule_remove($db, (int)($_POST['rule_id'] ?? 0), $userId);
                $flash['text'] = bakery_t('delivery_manager.flash.rule_removed');
                break;
            default:
                throw new RuntimeException(bakery_t('delivery_manager.error.unknown_action'));
        }
    } catch (Throwable $e) {
        $flash = ['type' => 'error', 'text' => $safeError($e)];
    }
    $_SESSION['delivery_manager_flash'] = $flash;
    header('Location: ' . bakery_dm_href($back));
    exit;
}

$flash = $_SESSION['delivery_manager_flash'] ?? null;
unset($_SESSION['delivery_manager_flash']);

$loadError = null;
if ($view === 'today' && (string)($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $driverNames = bakery_dm_all_driver_names($db);
        $model = bakery_dm_model($db);
        $standing = bakery_dm_standing_routes($db);
        $report = bakery_dm_day_report($db, $date, $today, $model, $standing, $driverNames, $nowAt->format('H:i:s'));
        $dispatch = bakery_dm_dispatch_board($db, $date, $today, $model, $standing, $driverNames, $report, $nowAt->format('H:i:s'));
        echo json_encode(bakery_dm_dispatch_json($dispatch));
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $safeError($e)]);
    }
    exit;
}

$driverNames = bakery_dm_all_driver_names($db);
$activeDrivers = bakery_dm_active_drivers($db);
$model = bakery_dm_model($db);
$standing = bakery_dm_standing_routes($db);
$customers = $model['customers'];

$liveOnly = false;
$needsRefresh = false;
if (in_array($view, ['today', 'suggestions'], true)) {
    try {
        if ($ready['suggestions']) {
            $needsRefresh = bakery_dm_needs_refresh($db, $today);
        } else {
            $liveOnly = true;
        }
    } catch (Throwable $e) {
        $loadError = $safeError($e);
    }
}
$openSuggestions = [];
if ($liveOnly) {
    try {
        $openSuggestions = bakery_dm_suggest(bakery_dm_load_data($db, $today));
    } catch (Throwable $e) {
        $loadError = $safeError($e);
    }
} elseif (in_array($view, ['today', 'suggestions'], true)) {
    $openSuggestions = bakery_dm_suggestions_list($db, ['open']);
}
$openCount = $liveOnly || in_array($view, ['today', 'suggestions'], true) ? count($openSuggestions) : bakery_dm_open_count($db);
$lastRefresh = bakery_dm_last_refresh($db);

$report = null;
$dispatch = null;
$dailyRun = null;
$history = null;
$changes = [];
$historyRuns = [];
$rules = [];
$closedSuggestions = [];
$routePlans = [];
$preview = null;
$unrouted = [];
$suggestedDriver = [];

if ($view === 'today') {
    try {
        $report = bakery_dm_day_report($db, $date, $today, $model, $standing, $driverNames, $nowAt->format('H:i:s'));
        $dispatch = bakery_dm_dispatch_board($db, $date, $today, $model, $standing, $driverNames, $report, $nowAt->format('H:i:s'));
    } catch (Throwable $e) {
        $loadError = $safeError($e);
    }
} elseif ($view === 'routes') {
    try {
        $historyRuns = bakery_dm_history_runs(
            $db,
            $nowAt->modify('-' . (int)bakery_dm_thresholds()['lookback_days'] . ' days')->format('Y-m-d'),
            $yesterday
        );
        foreach ((array)($standing['routes'][$routeDay] ?? []) as $driverId => $ids) {
            $driverRuns = array_values(array_filter($historyRuns, static function (array $run) use ($driverId, $routeDay): bool {
                return (int)$run['driver_id'] === (int)$driverId && (int)$run['day'] === $routeDay;
            }));
            $routePlans[(int)$driverId] = [
                'ids' => $ids,
                'projection' => bakery_dm_route_projection($model, $routeDay, $ids, $driverRuns),
            ];
        }
        if ($optimizeDriver > 0 && isset($routePlans[$optimizeDriver])) {
            $plan = $routePlans[$optimizeDriver]['projection'];
            $constraints = bakery_dm_constraints($model, $optimizeDriver, $routeDay, $plan['live']);
            $optimized = bakery_dm_optimize($plan['matrix'], $plan['live'], (int)$plan['start'], $plan['windows'], $constraints, microtime(true) + 1.5);
            $preview = [
                'driver_id' => $optimizeDriver,
                'locked' => $constraints['locked'],
                'current' => $plan['live'],
                'proposed' => $optimized['order'],
                'current_sim' => $plan,
                'proposed_sim' => $optimized['sim'],
            ];
        }
        $orderDays = bakery_dm_standing_order_days($db);
        foreach ($orderDays as $customerId => $days) {
            if (!empty($days[$routeDay]) && !isset($standing['by_customer'][$routeDay][$customerId]) && !empty($customers[$customerId]['active'])) {
                $unrouted[] = (int)$customerId;
            }
        }
        usort($unrouted, static function (int $a, int $b) use ($customers): int {
            return strcasecmp((string)$customers[$a]['name'], (string)$customers[$b]['name']);
        });
        // Preselect the driver the suggestions picked for each store without a route.
        foreach (bakery_dm_suggestions_list($db, ['open']) as $suggestion) {
            if ($suggestion['kind'] === 'route_store' && (int)$suggestion['day'] === $routeDay) {
                $suggestedDriver[(int)$suggestion['customer_id']] = (int)($suggestion['payload']['to_driver_id'] ?? 0);
            }
        }
    } catch (Throwable $e) {
        $loadError = $safeError($e);
    }
} elseif ($view === 'history') {
    try {
        $historyRuns = bakery_dm_history_runs($db, $nowAt->modify('-' . ($weeks * 7) . ' days')->format('Y-m-d'), $yesterday);
        $history = bakery_dm_history_report($historyRuns, $model);
        $changes = bakery_dm_changes_recent($db, 40);
    } catch (Throwable $e) {
        $loadError = $safeError($e);
    }
} elseif ($view === 'knowledge') {
    $rules = bakery_dm_rules_load($db);
    $closedSuggestions = bakery_dm_suggestions_list($db, ['dismissed', 'snoozed']);
}

$base = defined('BASE_URL') ? (string)BASE_URL : '';
$page_title = bakery_t('page.delivery_manager');
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/nav.php';

$h = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
};
$t = static function (string $key, array $params = []) use ($h): string {
    $full = 'delivery_manager.' . $key;
    // A string with a count of exactly 1 uses its _one form when there is one.
    if (isset($params['count']) && (int)$params['count'] === 1 && bakery_dm_t($full . '_one') !== $full . '_one') {
        $full .= '_one';
    }
    return $h(bakery_dm_t($full, $params));
};
$csrf = bakery_csrf_field();
$driverName = static function (int $id) use ($driverNames): string {
    return (string)($driverNames[$id] ?? ('#' . $id));
};
$storeName = static function (int $id) use ($customers): string {
    return (string)($customers[$id]['name'] ?? ('#' . $id));
};
$clock = static function (?int $minutes): string {
    return bakery_dm_format_clock($minutes);
};
$dateLabel = static function (string $value): string {
    $ts = strtotime($value);
    if (!$ts) {
        return $value;
    }
    return bakery_dm_day_name((int)date('N', $ts), true) . ' ' . date('n/j', $ts);
};
$timeOf = static function (?string $value) use ($clock): string {
    return $value === null ? '' : $clock(bakery_dm_clock_to_minutes($value));
};
$hidden = static function (array $fields) use ($h): string {
    $out = '';
    foreach ($fields as $name => $value) {
        if ($value === null) {
            continue;
        }
        $out .= '<input type="hidden" name="' . $h($name) . '" value="' . $h($value) . '">';
    }
    return $out;
};
$hubLink = static function (int $customerId) use ($base): string {
    return $base . 'customer_record.php?customer_id=' . $customerId;
};
$routeDayLabel = bakery_dm_day_word($routeDay);
$tabs = [
    'today' => $t('tab.today'),
    'suggestions' => $t('tab.suggestions'),
    'routes' => $t('tab.routes'),
    'history' => $t('tab.history'),
    'knowledge' => $t('tab.knowledge'),
];
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/delivery_manager.css'); ?>">
<main class="dm-page" data-dm-view="<?php echo $h($view); ?>">
  <header class="dm-header">
    <div class="dm-header__title">
      <p class="dm-eyebrow"><?php echo $t('eyebrow'); ?></p>
      <h1><?php echo $h(bakery_t('page.delivery_manager')); ?></h1>
      <p class="dm-lede"><?php echo $t('lede'); ?></p>
    </div>
    <div class="dm-header__meta">
      <?php if ($lastRefresh !== null): ?>
        <p class="dm-muted"><?php echo $t('refreshed_at', [
            'when' => date('n/j g:i A', strtotime((string)$lastRefresh['refreshed_at']) ?: time()),
            'source' => bakery_t('delivery_manager.refresh_source.' . (in_array((string)$lastRefresh['source'], ['page', 'manual', 'cron', 'change'], true) ? (string)$lastRefresh['source'] : 'page')),
        ]); ?></p>
      <?php endif; ?>
      <?php if ($needsRefresh): ?>
        <p class="dm-muted" data-dm-refreshing data-dm-locked-text="<?php echo $t('refresh_locked'); ?>"><?php echo $t('refreshing'); ?></p>
      <?php endif; ?>
      <?php if ($view === 'today'): ?>
        <p class="dm-muted" data-dm-updated data-dm-age="<?php echo $t('updated_ago', ['sec' => ':sec']); ?>" data-dm-updated-at="<?php echo $h(is_array($dispatch) ? (string)$dispatch['updated_at'] : ''); ?>"><?php echo $t('updated_now'); ?></p>
      <?php endif; ?>
      <?php if ($ready['suggestions']): ?>
        <form method="post" action="<?php echo $h(bakery_dm_href(['view' => $view])); ?>" class="dm-inline-form">
          <?php echo $csrf; ?><?php echo $hidden(['action' => 'refresh', 'view' => $view, 'date' => $date, 'day' => $routeDay]); ?>
          <button type="submit" class="sf-btn sf-btn--outline sf-btn--sm"><?php echo $t('refresh'); ?></button>
        </form>
      <?php endif; ?>
    </div>
  </header>

  <nav class="dm-tabs" aria-label="<?php echo $t('tabs_aria'); ?>">
    <?php foreach ($tabs as $key => $label):
      $params = ['view' => $key];
      if ($key === 'today' && $date !== $today) {
          $params['date'] = $date;
      }
      if ($key === 'routes') {
          $params['day'] = $routeDay;
      }
    ?>
      <a class="dm-tab<?php echo $view === $key ? ' is-active' : ''; ?>" href="<?php echo $h(bakery_dm_href($params)); ?>"<?php echo $view === $key ? ' aria-current="page"' : ''; ?>>
        <?php echo $label; ?>
        <?php if ($key === 'suggestions' && $openCount > 0): ?><span class="dm-tab__count"><?php echo (int)$openCount; ?></span><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </nav>

  <?php if (is_array($flash) && (string)($flash['text'] ?? '') !== ''): ?>
    <div class="sf-alert sf-alert--<?php echo ($flash['type'] ?? '') === 'error' ? 'error' : 'success'; ?>" role="status"><?php echo $h($flash['text']); ?></div>
  <?php endif; ?>
  <?php if ($loadError !== null): ?>
    <div class="sf-alert sf-alert--error" role="alert"><?php echo $h($loadError); ?></div>
  <?php endif; ?>
  <?php if (!$ready['suggestions'] || !$ready['rules']): ?>
    <div class="sf-alert sf-alert--info"><?php echo $t('migration_missing'); ?></div>
  <?php endif; ?>

<?php
/* ---------------------------------------------------------------- */
/* Suggestion card (Today and Suggestions)                           */
/* ---------------------------------------------------------------- */
$renderSuggestion = static function (array $s, bool $compact = false) use ($h, $t, $csrf, $hidden, $driverNames, $storeName, $clock, $view, $date, $routeDay, $hubLink, $liveOnly): void {
    $payload = (array)$s['payload'];
    $names = (array)($payload['names'] ?? []);
    $nameOf = static function (int $id) use ($names, $storeName): string {
        return (string)($names[$id] ?? $storeName($id));
    };
    $kind = (string)$s['kind'];
    $tone = in_array($kind, ['follow_rules', 'follow_rules_order', 'on_time_order', 'balance', 'late_window', 'route_store'], true) ? 'warning' : 'info';
    $id = (int)($s['id'] ?? 0);
    $day = (int)($s['day'] ?? 0);
    $isNew = isset($s['first_seen_at']) && (strtotime((string)$s['first_seen_at']) ?: 0) > time() - 86400;
    ?>
    <article class="dm-suggestion dm-suggestion--<?php echo $h($tone); ?>" data-dm-kind="<?php echo $h($kind); ?>">
      <header class="dm-suggestion__head">
        <span class="sf-badge sf-badge--<?php echo $h($tone); ?>"><?php echo $t('kind.' . $kind); ?></span>
        <?php if ($isNew): ?><span class="sf-badge sf-badge--success"><?php echo $t('new'); ?></span><?php endif; ?>
        <?php if ((int)$s['minutes_saved'] > 0): ?><span class="dm-suggestion__save"><?php echo $t('saves_per_route', ['min' => bakery_dm_format_duration((int)$s['minutes_saved'])]); ?></span><?php endif; ?>
      </header>
      <h3 class="dm-suggestion__title"><?php echo $h(bakery_dm_suggestion_title($s, $driverNames)); ?></h3>
      <?php if (!$compact): ?>
        <?php if (isset($payload['current'], $payload['proposed']) && is_array($payload['current']) && is_array($payload['proposed'])):
          $moved = array_flip(array_map('intval', (array)($payload['moved'] ?? [])));
        ?>
          <div class="dm-compare">
            <div class="dm-compare__col">
              <p class="dm-compare__label"><?php echo $t('now'); ?> · <?php echo $h(bakery_dm_format_duration((int)($payload['current_minutes'] ?? 0))); ?><?php if (isset($payload['current_finish'])): ?> · <?php echo $t('finish_at', ['time' => $clock((int)$payload['current_finish'])]); ?><?php endif; ?></p>
              <ol class="dm-compare__list">
                <?php foreach ($payload['current'] as $cid): ?><li><?php echo $h($nameOf((int)$cid)); ?></li><?php endforeach; ?>
              </ol>
            </div>
            <div class="dm-compare__col dm-compare__col--new">
              <p class="dm-compare__label"><?php echo $t('suggested'); ?> · <?php echo $h(bakery_dm_format_duration((int)($payload['proposed_minutes'] ?? 0))); ?><?php if (isset($payload['proposed_finish'])): ?> · <?php echo $t('finish_at', ['time' => $clock((int)$payload['proposed_finish'])]); ?><?php endif; ?></p>
              <ol class="dm-compare__list">
                <?php foreach ($payload['proposed'] as $cid): ?><li class="<?php echo isset($moved[(int)$cid]) ? 'is-moved' : ''; ?>"><?php echo $h($nameOf((int)$cid)); ?></li><?php endforeach; ?>
              </ol>
            </div>
          </div>
          <p class="dm-evidence">
            <?php if (isset($payload['current_late'], $payload['proposed_late']) && ((int)$payload['current_late'] > 0 || (int)$payload['proposed_late'] > 0)): ?>
              <?php echo $t('evidence.late_projection', ['now' => (int)$payload['current_late'], 'then' => (int)$payload['proposed_late']]); ?>
            <?php endif; ?>
            <?php if (isset($payload['standing_agreement']) && $payload['standing_agreement'] !== null): ?>
              <?php echo $t('evidence.follows_plan', ['pct' => (int)$payload['standing_agreement'], 'runs' => (int)($payload['runs'] ?? 0)]); ?>
            <?php endif; ?>
            <?php if (isset($payload['learned_agreement']) && $payload['learned_agreement'] !== null): ?>
              <?php echo $t('evidence.learned', ['pct' => (int)$payload['learned_agreement']]); ?>
            <?php endif; ?>
            <?php if (isset($payload['confidence'])): ?>
              <span class="dm-chip dm-chip--<?php echo $h((string)$payload['confidence']); ?>"><?php echo $t('confidence.' . (string)$payload['confidence']); ?></span>
            <?php endif; ?>
            <?php if (isset($payload['late_visits'])): ?>
              <?php echo $t('evidence.late_visits', ['late' => (int)$payload['late_visits'], 'visits' => (int)$payload['visits'], 'avg' => (int)($payload['avg_late'] ?? 0)]); ?>
            <?php endif; ?>
          </p>
        <?php elseif (isset($payload['to_order_after'])): ?>
          <p class="dm-evidence">
            <?php if ((int)($payload['from_driver_id'] ?? 0) > 0): ?>
              <?php echo $t('evidence.move_minutes', [
                  'saved' => bakery_dm_format_duration((int)($payload['from_minutes_saved'] ?? 0)),
                  'from' => (string)($driverNames[(int)$payload['from_driver_id']] ?? ''),
                  'added' => bakery_dm_format_duration((int)($payload['to_minutes_added'] ?? 0)),
                  'to' => (string)($driverNames[(int)($payload['to_driver_id'] ?? 0)] ?? ''),
              ]); ?>
            <?php else: ?>
              <?php echo $t('evidence.add_minutes', [
                  'added' => bakery_dm_format_duration((int)($payload['to_minutes_added'] ?? 0)),
                  'to' => (string)($driverNames[(int)($payload['to_driver_id'] ?? 0)] ?? ''),
              ]); ?>
            <?php endif; ?>
            <?php echo $t('evidence.position', ['position' => (int)($payload['position'] ?? 0), 'count' => count((array)$payload['to_order_after'])]); ?>
            <?php if (isset($payload['share'])): ?><?php echo $t('evidence.usual_share', ['pct' => (int)$payload['share']]); ?><?php endif; ?>
            <?php if (!empty($payload['overloaded'])): ?><?php echo $t('evidence.overloaded', ['time' => $clock((int)($payload['from_finish'] ?? 0)), 'stops' => (int)($payload['from_stops'] ?? 0)]); ?><?php endif; ?>
          </p>
        <?php elseif ($kind === 'late_window'): ?>
          <p class="dm-evidence"><?php echo $t('evidence.late_advice', ['avg' => (int)($payload['avg_late'] ?? 0)]); ?></p>
        <?php elseif ($kind === 'repeat_misses'): ?>
          <p class="dm-evidence"><?php echo $t('evidence.misses', ['dates' => implode(', ', array_map(static fn($d): string => date('n/j', strtotime((string)$d) ?: time()), (array)($payload['dates'] ?? [])))]); ?></p>
        <?php endif; ?>
      <?php endif; ?>
      <div class="dm-suggestion__actions">
        <?php if ($id > 0 && $s['apply'] !== 'none'): ?>
          <form method="post" class="dm-inline-form" action="">
            <?php echo $csrf; ?><?php echo $hidden(['action' => 'apply_suggestion', 'suggestion_id' => $id, 'view' => $view, 'date' => $date, 'day' => $routeDay]); ?>
            <?php if ($s['apply'] !== 'remove_route'): ?>
              <label class="dm-check"><input type="checkbox" name="also_built" value="1" checked> <?php echo $t('also_built', ['day' => bakery_dm_day_word($day)]); ?></label>
            <?php endif; ?>
            <button type="submit" class="sf-btn sf-btn--primary sf-btn--sm" data-dm-confirm="<?php echo $t('confirm_apply'); ?>"><?php echo $t('apply'); ?></button>
          </form>
        <?php endif; ?>
        <?php if ($id > 0): ?>
          <form method="post" class="dm-inline-form" action="">
            <?php echo $csrf; ?><?php echo $hidden(['action' => 'snooze_suggestion', 'suggestion_id' => $id, 'view' => $view, 'date' => $date, 'day' => $routeDay]); ?>
            <button type="submit" class="sf-btn sf-btn--quiet sf-btn--sm"><?php echo $s['apply'] === 'none' ? $t('reviewed') : $t('not_now'); ?></button>
          </form>
          <details class="dm-dismiss">
            <summary class="sf-btn sf-btn--quiet sf-btn--sm"><?php echo $t('dont_suggest'); ?></summary>
            <form method="post" class="dm-dismiss__form" action="">
              <?php echo $csrf; ?><?php echo $hidden(['action' => 'dismiss_suggestion', 'suggestion_id' => $id, 'view' => $view, 'date' => $date, 'day' => $routeDay]); ?>
              <label><span><?php echo $t('dismiss_reason'); ?></span><input class="sf-input" type="text" name="note" maxlength="500" placeholder="<?php echo $t('dismiss_reason_hint'); ?>"></label>
              <button type="submit" class="sf-btn sf-btn--outline sf-btn--sm"><?php echo $t('dont_suggest_confirm'); ?></button>
            </form>
          </details>
        <?php endif; ?>
        <?php if ($day > 0): ?>
          <a class="sf-btn sf-btn--quiet sf-btn--sm" href="<?php echo $h(bakery_dm_href(['view' => 'routes', 'day' => $day])); ?>"><?php echo $t('open_route', ['day' => bakery_dm_day_word($day)]); ?></a>
        <?php endif; ?>
        <?php if ((int)($s['customer_id'] ?? 0) > 0): ?>
          <a class="sf-btn sf-btn--quiet sf-btn--sm" href="<?php echo $h($hubLink((int)$s['customer_id'])); ?>"><?php echo $t('open_store'); ?></a>
        <?php endif; ?>
      </div>
    </article>
    <?php
};
?>

<?php if ($view === 'today'): ?>
  <?php
    $prevDate = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    $nextDate = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    $dateParam = static function (string $value) use ($today): ?string {
        return $value === $today ? null : $value;
    };
  ?>
  <section class="dm-datebar" aria-label="<?php echo $t('date_aria'); ?>">
    <a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo $h(bakery_dm_href(['date' => $dateParam($prevDate)])); ?>" aria-label="<?php echo $t('prev_day'); ?>">&larr;</a>
    <form method="get" action="<?php echo $h($base . 'delivery_manager.php'); ?>" class="dm-inline-form">
      <label class="dm-visually-hidden" for="dm-date"><?php echo $t('date_label'); ?></label>
      <input class="sf-input" type="date" id="dm-date" name="date" value="<?php echo $h($date); ?>" data-dm-autosubmit>
      <noscript><button type="submit" class="sf-btn sf-btn--outline sf-btn--sm"><?php echo $t('go'); ?></button></noscript>
    </form>
    <a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo $h(bakery_dm_href(['date' => $dateParam($nextDate)])); ?>" aria-label="<?php echo $t('next_day'); ?>">&rarr;</a>
    <a class="sf-btn sf-btn--quiet sf-btn--sm<?php echo $date === $today ? ' is-active' : ''; ?>" href="<?php echo $h(bakery_dm_href([])); ?>"><?php echo $t('today'); ?></a>
    <a class="sf-btn sf-btn--quiet sf-btn--sm<?php echo $date === $tomorrow ? ' is-active' : ''; ?>" href="<?php echo $h(bakery_dm_href(['date' => $tomorrow])); ?>"><?php echo $t('tomorrow'); ?></a>
    <strong class="dm-datebar__label"><?php echo $h(bakery_dm_day_name(bakery_dm_day_of_date($date)) . ' ' . date('n/j/Y', strtotime($date))); ?></strong>
  </section>

  <?php if (is_array($dispatch) && !empty($dispatch['strip']['stages'])):
    $strip = $dispatch['strip'];
  ?>
    <section class="dm-spine" aria-label="<?php echo $t('spine_aria'); ?>">
      <ol class="dm-spine__list">
        <?php
          // Number only the steps shown here (1, 2, 3), not the full-day spine
          // numbers (5, 6, 8), so the list does not look like it skips one.
          $spineNumber = 0;
          foreach ($strip['stages'] as $stage):
          $state = (string)($stage['ui_state'] ?? 'not_started');
          $spineNumber++;
        ?>
          <li class="dm-spine__stage is-<?php echo $h($state); ?> is-delivery">
            <a href="<?php echo $h((string)($stage['href'] ?? '#')); ?>">
              <span class="dm-spine__step"><?php echo (int)$spineNumber; ?></span>
              <span class="dm-spine__label"><?php echo $h((string)($stage['label'] ?? '')); ?></span>
              <span class="dm-spine__state"><?php echo $t('stage_state.' . (in_array($state, ['complete', 'empty', 'needs_attention', 'in_progress', 'not_started', 'unavailable'], true) ? $state : 'not_started')); ?></span>
            </a>
          </li>
        <?php endforeach; ?>
      </ol>
      <?php if (is_array($strip['next_action'] ?? null) && (string)($strip['next_action']['href'] ?? '') !== ''): ?>
        <a class="sf-btn sf-btn--primary sf-btn--sm dm-spine__next" href="<?php echo $h((string)$strip['next_action']['href']); ?>"><?php echo $t('next_step', ['step' => (string)($strip['next_action']['label'] ?? '')]); ?></a>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <?php if (is_array($dispatch)):
    $counts = $dispatch['counts'];
  ?>
    <section class="dm-dispatch" aria-label="<?php echo $t('dispatch_aria'); ?>"
      data-dm-dispatch
      data-count-unassigned="<?php echo (int)$counts['unassigned']; ?>"
      data-count-over-limit="<?php echo (int)$counts['over_limit']; ?>"
      data-count-archived="<?php echo (int)$counts['archived']; ?>"
      data-count-not-started="<?php echo (int)$counts['not_started']; ?>"
      data-count-silent="<?php echo (int)$counts['silent']; ?>"
      data-count-late-risk="<?php echo (int)$counts['late_risk']; ?>"
      data-dm-needs-refresh="<?php echo !empty($dispatch['needs_refresh']) || $needsRefresh ? '1' : '0'; ?>"
      data-dm-json="<?php echo $h(bakery_dm_href(['tab' => 'today', 'date' => $date === $today ? null : $date, 'format' => 'json'])); ?>"
      data-dm-csrf="<?php echo $h(bakery_csrf_token()); ?>">
      <p class="dm-dispatch__changed" data-dm-changed hidden>
        <button type="button" class="sf-btn sf-btn--outline dm-tap" data-dm-apply-update><?php echo $t('dispatch_changed'); ?></button>
      </p>
      <div class="dm-section__head">
        <h2><?php echo $t('dispatch_title'); ?></h2>
        <p class="dm-muted"><?php echo $t('dispatch_body'); ?></p>
      </div>
      <?php if ((int)$counts['unassigned'] + (int)$counts['over_limit'] + (int)$counts['archived'] + (int)$counts['not_started'] + (int)$counts['silent'] === 0): ?>
        <p class="dm-dispatch__clear"><?php echo $t('dispatch_clear'); ?></p>
      <?php endif; ?>

      <?php if ($dispatch['unassigned'] !== []): ?>
        <div class="dm-dispatch__block is-warn">
          <h3><?php echo $t('dispatch.unassigned', ['count' => count($dispatch['unassigned'])]); ?></h3>
          <ul class="dm-dispatch__list">
            <?php foreach ($dispatch['unassigned'] as $row): ?>
              <li>
                <div>
                  <a href="<?php echo $h($hubLink((int)$row['customer_id'])); ?>"><?php echo $h($row['name']); ?></a>
                  <p class="dm-muted"><?php echo $t('dispatch.reason.' . (in_array((string)$row['reason'], ['no_stop', 'no_standing', 'archived_standing', 'route_not_built'], true) ? (string)$row['reason'] : 'no_stop')); ?></p>
                  <?php if ((int)$row['driver_id'] > 0): ?>
                    <p class="dm-muted"><?php echo $t('dispatch.assign_preview', [
                        'driver' => (string)$row['driver_name'],
                        'count' => (int)$row['after_count'],
                        'limit' => (int)$row['max_stops'],
                    ]); ?></p>
                  <?php endif; ?>
                </div>
                <?php if ((int)$row['driver_id'] > 0): ?>
                  <form method="post" action="" class="dm-inline-form">
                    <?php echo $csrf; ?><?php echo $hidden(['action' => 'assign_unassigned', 'view' => 'today', 'date' => $date, 'daily_order_id' => (int)$row['daily_order_id'], 'driver_id' => (int)$row['driver_id']]); ?>
                    <button type="submit" class="sf-btn sf-btn--primary dm-tap"><?php echo $t('dispatch.assign'); ?></button>
                  </form>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <?php if ($dispatch['over_limit'] !== []): ?>
        <div class="dm-dispatch__block is-warn">
          <h3><?php echo $t('dispatch.over_limit', ['count' => count($dispatch['over_limit'])]); ?></h3>
          <ul class="dm-dispatch__list">
            <?php foreach ($dispatch['over_limit'] as $row): ?>
              <li>
                <strong><?php echo $h($row['name']); ?></strong>
                <span><?php echo $t('dispatch.over_limit_detail', ['count' => (int)$row['stops'], 'limit' => (int)$row['max_stops']]); ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <?php if ($dispatch['archived_routes'] !== []): ?>
        <div class="dm-dispatch__block is-warn">
          <h3><?php echo $t('dispatch.archived', ['count' => count($dispatch['archived_routes'])]); ?></h3>
          <ul class="dm-dispatch__list">
            <?php foreach ($dispatch['archived_routes'] as $row): ?>
              <li>
                <strong><?php echo $h($row['name']); ?></strong>
                <span><?php echo $t('dispatch.archived_detail', ['count' => (int)$row['stops']]); ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <?php if ($dispatch['not_started'] !== []): ?>
        <div class="dm-dispatch__block is-warn">
          <h3><?php echo $t('dispatch.not_started', ['count' => count($dispatch['not_started'])]); ?></h3>
          <ul class="dm-dispatch__list">
            <?php foreach ($dispatch['not_started'] as $row): ?>
              <li>
                <strong><?php echo $h($row['name']); ?></strong>
                <span><?php echo $t('dispatch.not_started_detail', ['time' => $clock((int)$row['usual_start'])]); ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <?php if ($dispatch['silent'] !== []): ?>
        <div class="dm-dispatch__block is-warn">
          <h3><?php echo $t('dispatch.silent', ['count' => count($dispatch['silent'])]); ?></h3>
          <ul class="dm-dispatch__list">
            <?php foreach ($dispatch['silent'] as $row): ?>
              <li>
                <strong><?php echo $h($row['name']); ?></strong>
                <span><?php echo $t('dispatch.silent_detail', ['min' => (int)$row['silent_minutes'], 'open' => (int)$row['open']]); ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <?php if (is_array($report)):
    $totals = $report['totals'];
    $unbuilt = array_filter($report['drivers'], static fn(array $d): bool => !$d['built'] && $d['standing_ids'] !== []);
  ?>
    <section class="dm-kpis" aria-label="<?php echo $t('kpis_aria'); ?>">
      <div class="dm-kpi"><span><?php echo $t('kpi.stops'); ?></span><strong><?php echo (int)$totals['stops']; ?></strong></div>
      <div class="dm-kpi is-good"><span><?php echo $t('kpi.delivered'); ?></span><strong><?php echo (int)$totals['delivered']; ?></strong></div>
      <div class="dm-kpi"><span><?php echo $t('kpi.open'); ?></span><strong><?php echo (int)$totals['open']; ?></strong></div>
      <div class="dm-kpi<?php echo ((int)$totals['skipped'] + (int)$totals['failed']) > 0 ? ' is-warn' : ''; ?>"><span><?php echo $t('kpi.missed'); ?></span><strong><?php echo (int)$totals['skipped'] + (int)$totals['failed']; ?></strong></div>
      <div class="dm-kpi<?php echo (int)$totals['late'] > 0 ? ' is-warn' : ''; ?>"><span><?php echo $t('kpi.late'); ?></span><strong><?php echo (int)$totals['late']; ?></strong></div>
      <div class="dm-kpi<?php echo (int)$totals['off_plan'] > 0 ? ' is-info' : ''; ?>"><span><?php echo $t('kpi.off_plan'); ?></span><strong><?php echo (int)$totals['off_plan']; ?></strong></div>
      <div class="dm-kpi<?php echo (int)$totals['missing'] > 0 ? ' is-warn' : ''; ?>"><span><?php echo $t('kpi.missing'); ?></span><strong><?php echo (int)$totals['missing']; ?></strong></div>
    </section>

    <?php if ($unbuilt !== []): ?>
      <div class="sf-alert sf-alert--warning">
        <?php foreach ($unbuilt as $driver): ?>
          <p><?php echo $t('not_built', ['driver' => $driver['name'], 'count' => count($driver['standing_ids'])]); ?>
            <a href="<?php echo $h($base . 'driver_assignment.php?date=' . rawurlencode($date)); ?>"><?php echo $h(bakery_t('nav.item.driver_assignment')); ?></a></p>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($report['drivers'] === []): ?>
      <section class="dm-empty"><h2><?php echo $t('no_routes_title'); ?></h2><p><?php echo $t('no_routes_body'); ?></p></section>
    <?php endif; ?>

    <div class="dm-drivers">
      <?php foreach ($report['drivers'] as $driver):
        if (!$driver['built'] && $driver['standing_ids'] === []) {
            continue;
        }
        $points = [];
        foreach ($driver['stops'] as $stop) {
            $c = $customers[$stop['customer_id']] ?? null;
            if (!is_array($c) || $stop['planned_pos'] === null) {
                continue;
            }
            $points[$stop['customer_id']] = [
                'lat' => $c['lat'],
                'lng' => $c['lng'],
                'label' => (string)$stop['planned_pos'],
                'late' => $stop['late_by'] > 0,
                'done' => $stop['status'] === 'delivered',
            ];
        }
        $map = bakery_dm_map_svg($points, $driver['planned'], $driver['actual'], bakery_t('delivery_manager.map_aria', ['driver' => $driver['name']]));
        $projected = $driver['projected'];
      ?>
        <section class="dm-driver" aria-labelledby="dm-driver-<?php echo (int)$driver['driver_id']; ?>">
          <header class="dm-driver__head">
            <h2 id="dm-driver-<?php echo (int)$driver['driver_id']; ?>"><?php echo $h($driver['name']); ?></h2>
            <?php
              $silentHere = false;
              foreach ((array)($dispatch['silent'] ?? []) as $silentRow) {
                  if ((int)$silentRow['driver_id'] === (int)$driver['driver_id']) {
                      $silentHere = true;
                      break;
                  }
              }
              $notStartedHere = false;
              foreach ((array)($dispatch['not_started'] ?? []) as $nsRow) {
                  if ((int)$nsRow['driver_id'] === (int)$driver['driver_id']) {
                      $notStartedHere = true;
                      break;
                  }
              }
            ?>
            <?php if ($silentHere): ?><span class="sf-badge sf-badge--warning"><?php echo $t('flag.silent'); ?></span><?php endif; ?>
            <?php if ($notStartedHere): ?><span class="sf-badge sf-badge--warning"><?php echo $t('flag.not_started'); ?></span><?php endif; ?>
            <p class="dm-driver__counts">
              <?php echo $t('driver_counts', [
                  'delivered' => (int)$driver['counts']['delivered'],
                  'planned' => (int)$driver['counts']['planned'],
                  'open' => (int)$driver['counts']['open'],
              ]); ?>
            </p>
          </header>
          <dl class="dm-driver__times">
            <?php if ($driver['clock_in'] !== null): ?><div><dt><?php echo $t('clock_in'); ?></dt><dd><?php echo $h($timeOf($driver['clock_in'])); ?></dd></div><?php endif; ?>
            <div><dt><?php echo $t('first_stop'); ?></dt><dd><?php echo $driver['first_at'] !== null ? $h($timeOf($driver['first_at'])) : '—'; ?></dd></div>
            <div><dt><?php echo $t('last_stop'); ?></dt><dd><?php echo $driver['last_at'] !== null ? $h($timeOf($driver['last_at'])) : '—'; ?></dd></div>
            <div><dt><?php echo $t('real_time'); ?></dt><dd><?php echo $driver['minutes'] !== null ? $h(bakery_dm_format_duration((int)$driver['minutes'])) : '—'; ?></dd></div>
            <?php if (is_array($projected)): ?>
              <div><dt><?php echo $t('plan_time'); ?></dt><dd><?php echo $h(bakery_dm_format_duration((int)($projected['span'] ?? $projected['total']))); ?> · <?php echo $t('finish_at', ['time' => $clock((int)$projected['finish'])]); ?></dd></div>
            <?php endif; ?>
            <?php if ($driver['agreement'] !== null): ?>
              <div><dt><?php echo $t('follows_plan'); ?></dt><dd><?php echo (int)round((float)$driver['agreement'] * 100); ?>%</dd></div>
            <?php endif; ?>
          </dl>

          <?php if ($map !== ''): ?>
            <figure class="dm-driver__map">
              <?php echo $map; ?>
              <figcaption><span class="dm-legend dm-legend--plan"></span><?php echo $t('legend_plan'); ?> <span class="dm-legend dm-legend--actual"></span><?php echo $t('legend_actual'); ?></figcaption>
            </figure>
          <?php endif; ?>

          <?php if (is_array($driver['better'])): $better = $driver['better']; ?>
            <div class="dm-better">
              <p><strong><?php echo $t('better_title', ['min' => bakery_dm_format_duration((int)$better['saving'])]); ?></strong>
                <?php echo $t('better_body', ['before' => $clock((int)$better['finish_before']), 'after' => $clock((int)$better['finish_after'])]); ?></p>
              <ol class="dm-better__list"><?php foreach ($better['order'] as $cid): ?><li><?php echo $h($storeName((int)$cid)); ?></li><?php endforeach; ?></ol>
              <form method="post" action="" class="dm-inline-form">
                <?php echo $csrf; ?><?php echo $hidden(['action' => 'apply_day_reorder', 'view' => 'today', 'date' => $date, 'driver_id' => $driver['driver_id']]); ?>
                <?php foreach ($better['daily_order_ids'] as $orderId): ?><input type="hidden" name="daily_order_ids[]" value="<?php echo (int)$orderId; ?>"><?php endforeach; ?>
                <button type="submit" class="sf-btn sf-btn--primary sf-btn--sm" data-dm-confirm="<?php echo $t('confirm_day_reorder', ['driver' => $driver['name']]); ?>"><?php echo $t('better_apply'); ?></button>
              </form>
            </div>
          <?php endif; ?>

          <?php if ($driver['stops'] !== []): ?>
            <div class="sf-table-wrap">
              <table class="sf-table dm-stops">
                <thead><tr>
                  <th scope="col"><?php echo $t('col.plan_real'); ?></th>
                  <th scope="col"><?php echo $t('col.store'); ?></th>
                  <th scope="col"><?php echo $t('col.status'); ?></th>
                  <th scope="col"><?php echo $t('col.arrived'); ?></th>
                </tr></thead>
                <tbody>
                  <?php foreach ($driver['stops'] as $stop): ?>
                    <tr class="dm-stop-row is-<?php echo $h($stop['status']); ?>">
                      <td class="dm-stops__order"><?php
                        echo $stop['planned_pos'] !== null ? (int)$stop['planned_pos'] : '—';
                        if ($stop['actual_pos'] !== null) {
                            echo ' <span class="dm-muted" aria-hidden="true">&rarr;</span> ' . (int)$stop['actual_pos'];
                        }
                      ?></td>
                      <td>
                        <a href="<?php echo $h($hubLink((int)$stop['customer_id'])); ?>"><?php echo $h($stop['name']); ?></a>
                        <?php if ($stop['zone'] !== ''): ?><small class="dm-muted"><?php echo $h($stop['zone']); ?></small><?php endif; ?>
                        <?php if ($stop['standing_pos'] !== null && $stop['standing_pos'] !== $stop['planned_pos']): ?><span class="dm-chip"><?php echo $t('standing_pos', ['pos' => (int)$stop['standing_pos']]); ?></span><?php endif; ?>
                        <?php
                          if ($stop['by'] !== null && $stop['after'] !== null) {
                              echo '<span class="dm-chip">' . $t('window.between', ['after' => $clock((int)$stop['after']), 'by' => $clock((int)$stop['by'])]) . '</span>';
                          } elseif ($stop['by'] !== null) {
                              echo '<span class="dm-chip">' . $t('window.by', ['time' => $clock((int)$stop['by'])]) . '</span>';
                          } elseif ($stop['after'] !== null) {
                              echo '<span class="dm-chip">' . $t('window.after', ['time' => $clock((int)$stop['after'])]) . '</span>';
                          }
                        ?>
                        <?php foreach ($stop['flags'] as $flag): ?>
                          <span class="dm-flag dm-flag--<?php echo $h($flag); ?>"><?php
                            if ($flag === 'other_driver') {
                                echo $t('flag.other_driver', ['driver' => $driverName((int)$stop['standing_driver_id'])]);
                            } elseif ($flag === 'delivered_by_other') {
                                echo $t('flag.delivered_by_other', ['driver' => $driverName((int)$stop['photo_driver_id'])]);
                            } elseif ($flag === 'late') {
                                echo $t('flag.late', ['min' => (int)$stop['late_by']]);
                            } else {
                                echo $t('flag.' . $flag);
                            }
                          ?></span>
                        <?php endforeach; ?>
                        <?php
                          $etaRow = null;
                          foreach ((array)($dispatch['etas'][(int)$driver['driver_id']] ?? []) as $etaCandidate) {
                              if ((int)$etaCandidate['daily_order_id'] === (int)$stop['daily_order_id']) {
                                  $etaRow = $etaCandidate;
                                  break;
                              }
                          }
                        ?>
                        <?php if (is_array($etaRow) && $etaRow['eta_minutes'] !== null): ?>
                          <span class="dm-chip"><?php echo $t('eta', ['time' => $clock((int)$etaRow['eta_minutes'])]); ?></span>
                          <?php if (!empty($etaRow['late_risk'])): ?>
                            <span class="dm-flag dm-flag--late"><?php echo $t('flag.late_risk'); ?></span>
                          <?php endif; ?>
                        <?php endif; ?>
                        <?php if (is_array($etaRow) && is_array($etaRow['late_note'] ?? null)): ?>
                          <div class="dm-late-note">
                            <p><?php echo $h((string)$etaRow['late_note']['es']); ?></p>
                            <p><?php echo $h((string)$etaRow['late_note']['en']); ?></p>
                            <button type="button" class="sf-btn sf-btn--outline dm-tap" data-dm-copy="<?php echo $h((string)$etaRow['late_note']['es'] . "\n" . (string)$etaRow['late_note']['en']); ?>"><?php echo $t('copy_note'); ?></button>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td><span class="dm-status dm-status--<?php echo $h($stop['status']); ?>"><?php echo $t('status.' . (in_array($stop['status'], ['delivered', 'failed', 'cancelled', 'pending', 'in_transit', 'rescheduled'], true) ? $stop['status'] : 'pending')); ?></span></td>
                      <td class="dm-stops__time"><?php echo $stop['arrival_minutes'] !== null ? $h($clock((int)$stop['arrival_minutes'])) : '—'; ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>

          <?php if ($driver['missing'] !== []): ?>
            <div class="dm-missing">
              <p><strong><?php echo $t('missing_title', ['count' => count($driver['missing'])]); ?></strong> <?php echo $t('missing_body'); ?></p>
              <ul><?php foreach ($driver['missing'] as $missing): ?><li><a href="<?php echo $h($hubLink((int)$missing['customer_id'])); ?>"><?php echo $h($missing['name']); ?></a></li><?php endforeach; ?></ul>
            </div>
          <?php endif; ?>
        </section>
      <?php endforeach; ?>
    </div>

    <?php
      $daySuggestions = array_values(array_filter($openSuggestions, static fn(array $s): bool => (int)($s['day'] ?? 0) === (int)$report['day']));
    ?>
    <?php if ($daySuggestions !== []): ?>
      <section class="dm-section">
        <div class="dm-section__head">
          <h2><?php echo $t('day_suggestions', ['day' => bakery_dm_day_word((int)$report['day'])]); ?></h2>
          <a href="<?php echo $h(bakery_dm_href(['view' => 'suggestions'])); ?>"><?php echo $t('all_suggestions', ['count' => $openCount]); ?></a>
        </div>
        <div class="dm-suggestions">
          <?php foreach (array_slice($daySuggestions, 0, 3) as $s) { $renderSuggestion($s, true); } ?>
        </div>
      </section>
    <?php endif; ?>
  <?php endif; ?>

  <section class="dm-section">
    <div class="dm-section__head"><h2><?php echo $t('run_the_day'); ?></h2><p class="dm-muted"><?php echo $t('run_the_day_body'); ?></p></div>
    <?php
      $q = rawurlencode($date);
      $links = [
          ['driver_assignment.php?date=' . $q, 'nav.item.driver_assignment'],
          ['driver_load.php?date=' . $q, 'nav.item.driver_load'],
          ['text_comms.php?view=surveys', 'nav.item.survey_center'],
          ['driver.php?change_driver=1&date=' . $q, 'nav.item.driver'],
          ['route_manager.php?date=' . $q, 'nav.item.route_manager'],
          ['route_summary.php?date=' . $q, 'nav.item.route_summary'],
          ['route_closeout.php?date=' . $q, 'nav.item.route_closeout'],
          ['daily_run.php?date=' . $q, 'nav.item.daily_run'],
          ['planning_console.php?date=' . $q, 'nav.item.planning_console'],
          ['delivery_manager_review.php', 'nav.item.delivery_manager_review'],
          ['route_photo_journey.php?date=' . $q, 'nav.item.route_photo_journey'],
          ['map.php', 'nav.item.map'],
      ];
    ?>
    <ul class="dm-links">
      <?php foreach ($links as [$href, $labelKey]): ?>
        <li><a class="dm-link" href="<?php echo $h($base . $href); ?>"><?php echo $h(bakery_t($labelKey)); ?></a></li>
      <?php endforeach; ?>
    </ul>
  </section>

<?php elseif ($view === 'suggestions'): ?>
  <?php
    $groups = bakery_dm_kind_groups();
    $visible = array_values(array_filter($openSuggestions, static function (array $s) use ($kindFilter, $groups): bool {
        return $kindFilter === '' || in_array((string)$s['kind'], $groups[$kindFilter], true);
    }));
    $totalSaved = 0;
    foreach ($openSuggestions as $s) {
        $totalSaved += (int)$s['minutes_saved'];
    }
  ?>
  <section class="dm-section">
    <div class="dm-section__head">
      <h2><?php echo $t('suggestions_title', ['count' => count($openSuggestions)]); ?></h2>
      <?php if ($totalSaved > 0): ?><p class="dm-muted"><?php echo $t('suggestions_total', ['min' => bakery_dm_format_duration($totalSaved)]); ?></p><?php endif; ?>
    </div>
    <p class="dm-muted"><?php echo $t('suggestions_intro'); ?></p>
    <?php if ($liveOnly): ?><div class="sf-alert sf-alert--info"><?php echo $t('live_only'); ?></div><?php endif; ?>
    <nav class="dm-filters" aria-label="<?php echo $t('filters_aria'); ?>">
      <a class="dm-pill<?php echo $kindFilter === '' ? ' is-active' : ''; ?>" href="<?php echo $h(bakery_dm_href(['view' => 'suggestions'])); ?>"><?php echo $t('filter.all'); ?></a>
      <?php foreach (array_keys($groups) as $group): ?>
        <a class="dm-pill<?php echo $kindFilter === $group ? ' is-active' : ''; ?>" href="<?php echo $h(bakery_dm_href(['view' => 'suggestions', 'kind' => $group])); ?>"><?php echo $t('filter.' . $group); ?></a>
      <?php endforeach; ?>
    </nav>
    <?php if ($visible === []): ?>
      <section class="dm-empty"><h3><?php echo $t('no_suggestions_title'); ?></h3><p><?php echo $t('no_suggestions_body'); ?></p></section>
    <?php else: ?>
      <div class="dm-suggestions">
        <?php foreach ($visible as $s) { $renderSuggestion($s); } ?>
      </div>
    <?php endif; ?>
  </section>

<?php elseif ($view === 'routes'): ?>
  <?php
    $settings = $model['settings'];
    $finishLimit = bakery_route_load_clock_minutes((string)$settings['finish_after']);
    $dayCounts = [];
    for ($d = 1; $d <= 7; $d++) {
        $count = 0;
        foreach ((array)($standing['routes'][$d] ?? []) as $ids) {
            $count += count($ids);
        }
        $dayCounts[$d] = $count;
    }
  ?>
  <nav class="dm-filters dm-days" aria-label="<?php echo $t('days_aria'); ?>">
    <?php for ($d = 1; $d <= 7; $d++): ?>
      <a class="dm-pill<?php echo $d === $routeDay ? ' is-active' : ''; ?>" href="<?php echo $h(bakery_dm_href(['view' => 'routes', 'day' => $d])); ?>"<?php echo $d === $routeDay ? ' aria-current="page"' : ''; ?>>
        <?php echo $h(bakery_dm_day_name($d, true)); ?> <span class="dm-pill__count"><?php echo (int)$dayCounts[$d]; ?></span>
      </a>
    <?php endfor; ?>
  </nav>
  <p class="dm-muted dm-settings-line">
    <?php echo $t('settings_line', [
        'limit' => $clock($finishLimit),
        'max' => (int)$settings['max_stops'],
        'mph' => rtrim(rtrim(number_format((float)$settings['drive_speed_mph'], 1), '0'), '.'),
    ]); ?>
    <a href="<?php echo $h($base . 'driver_assignment.php'); ?>"><?php echo $t('settings_change'); ?></a>
  </p>

  <?php if ($unrouted !== []): ?>
    <section class="dm-section dm-unrouted">
      <div class="dm-section__head"><h2><?php echo $t('unrouted_title', ['count' => count($unrouted), 'day' => $routeDayLabel]); ?></h2></div>
      <p class="dm-muted"><?php echo $t('unrouted_body'); ?></p>
      <ul class="dm-unrouted__list">
        <?php foreach ($unrouted as $cid): ?>
          <li>
            <a href="<?php echo $h($hubLink($cid)); ?>"><?php echo $h($storeName($cid)); ?></a>
            <?php if ($activeDrivers !== []): ?>
              <form method="post" action="" class="dm-inline-form">
                <?php echo $csrf; ?><?php echo $hidden(['action' => 'add_stop', 'view' => 'routes', 'day' => $routeDay, 'customer_id' => $cid]); ?>
                <label class="dm-visually-hidden" for="dm-unrouted-<?php echo (int)$cid; ?>"><?php echo $t('add_to_driver'); ?></label>
                <select class="sf-input sf-input--sm" id="dm-unrouted-<?php echo (int)$cid; ?>" name="driver_id">
                  <?php foreach ($activeDrivers as $did => $dname): ?><option value="<?php echo (int)$did; ?>"<?php echo ($suggestedDriver[$cid] ?? 0) === (int)$did ? ' selected' : ''; ?>><?php echo $h($dname); ?></option><?php endforeach; ?>
                </select>
                <button type="submit" class="sf-btn sf-btn--outline sf-btn--sm"><?php echo $t('add'); ?></button>
                <?php if (isset($suggestedDriver[$cid], $activeDrivers[$suggestedDriver[$cid]])): ?><span class="dm-chip dm-chip--learned"><?php echo $t('suggested_driver', ['driver' => $activeDrivers[$suggestedDriver[$cid]]]); ?></span><?php endif; ?>
              </form>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>

  <?php if (is_array($preview)): ?>
    <section class="dm-section dm-preview" aria-labelledby="dm-preview-title">
      <div class="dm-section__head">
        <h2 id="dm-preview-title"><?php echo $t('preview_title', ['driver' => $driverName((int)$preview['driver_id']), 'day' => $routeDayLabel]); ?></h2>
        <a href="<?php echo $h(bakery_dm_href(['view' => 'routes', 'day' => $routeDay])); ?>"><?php echo $t('preview_close'); ?></a>
      </div>
      <?php if ($preview['locked']): ?>
        <p class="sf-alert sf-alert--info"><?php echo $t('preview_locked'); ?></p>
      <?php elseif ($preview['proposed'] === $preview['current']): ?>
        <p class="sf-alert sf-alert--success"><?php echo $t('preview_already_best'); ?></p>
      <?php else:
        $moved = array_flip(bakery_dm_moved_stops($preview['current'], $preview['proposed']));
        $saved = (int)$preview['current_sim']['total'] - (int)$preview['proposed_sim']['total'];
      ?>
        <p><?php echo $t('preview_saving', [
            'min' => bakery_dm_format_duration(max(0, $saved)),
            'before' => $clock((int)$preview['current_sim']['finish']),
            'after' => $clock((int)$preview['proposed_sim']['finish']),
            'late_before' => (int)$preview['current_sim']['late_count'],
            'late_after' => (int)$preview['proposed_sim']['late_count'],
        ]); ?></p>
        <div class="dm-compare">
          <div class="dm-compare__col">
            <p class="dm-compare__label"><?php echo $t('now'); ?></p>
            <ol class="dm-compare__list"><?php foreach ($preview['current'] as $cid): ?><li><?php echo $h($storeName((int)$cid)); ?></li><?php endforeach; ?></ol>
          </div>
          <div class="dm-compare__col dm-compare__col--new">
            <p class="dm-compare__label"><?php echo $t('suggested'); ?></p>
            <ol class="dm-compare__list"><?php foreach ($preview['proposed'] as $cid): ?><li class="<?php echo isset($moved[(int)$cid]) ? 'is-moved' : ''; ?>"><?php echo $h($storeName((int)$cid)); ?></li><?php endforeach; ?></ol>
          </div>
        </div>
        <form method="post" action="" class="dm-inline-form">
          <?php echo $csrf; ?><?php echo $hidden(['action' => 'save_order', 'view' => 'routes', 'day' => $routeDay, 'driver_id' => $preview['driver_id']]); ?>
          <?php foreach ($preview['proposed'] as $cid): ?><input type="hidden" name="customer_ids[]" value="<?php echo (int)$cid; ?>"><?php endforeach; ?>
          <label class="dm-check"><input type="checkbox" name="also_built" value="1" checked> <?php echo $t('also_built', ['day' => $routeDayLabel]); ?></label>
          <button type="submit" class="sf-btn sf-btn--primary sf-btn--sm"><?php echo $t('use_this_order'); ?></button>
        </form>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <div class="dm-routes">
    <?php foreach ($routePlans as $driverId => $plan):
      $projection = $plan['projection'];
      $simStops = [];
      foreach ($projection['stops'] as $stop) {
          $simStops[(int)$stop['customer_id']] = $stop;
      }
      $over = (int)$projection['finish'] > $finishLimit || count($plan['ids']) > (int)$settings['max_stops'];
      $otherDrivers = array_filter($activeDrivers, static fn(string $n, int $id): bool => $id !== (int)$driverId, ARRAY_FILTER_USE_BOTH);
      $isLocked = bakery_dm_constraints($model, (int)$driverId, $routeDay, $plan['ids'])['locked'];
    ?>
      <section class="dm-route<?php echo $over ? ' is-over' : ''; ?>" aria-labelledby="dm-route-<?php echo (int)$driverId; ?>">
        <header class="dm-route__head">
          <h2 id="dm-route-<?php echo (int)$driverId; ?>"><?php echo $h($driverName((int)$driverId)); ?><?php if (!isset($activeDrivers[(int)$driverId])): ?> <span class="sf-badge sf-badge--neutral"><?php echo $t('archived'); ?></span><?php endif; ?></h2>
          <p><?php echo $t('route_summary', [
              'count' => count($plan['ids']),
              'time' => bakery_dm_format_duration((int)$projection['total']),
              'start' => $clock((int)$projection['start']),
              'finish' => $clock((int)$projection['finish']),
          ]); ?>
            <?php if ($over): ?><span class="sf-badge sf-badge--warning"><?php echo $t('over_limit'); ?></span><?php endif; ?>
            <?php if ((int)$projection['late_count'] > 0): ?><span class="sf-badge sf-badge--warning"><?php echo $t('late_projected', ['count' => (int)$projection['late_count']]); ?></span><?php endif; ?>
            <?php if ($isLocked): ?><span class="sf-badge sf-badge--info"><?php echo $t('locked'); ?></span><?php endif; ?>
          </p>
          <?php if (!$isLocked && count($projection['live']) >= 2): ?>
            <a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo $h(bakery_dm_href(['view' => 'routes', 'day' => $routeDay, 'optimize' => (int)$driverId])); ?>#dm-preview-title"><?php echo $t('best_order'); ?></a>
          <?php endif; ?>
        </header>
        <form method="post" action="" class="dm-route__form" data-dm-sortable>
          <?php echo $csrf; ?><?php echo $hidden(['action' => 'save_order', 'view' => 'routes', 'day' => $routeDay, 'driver_id' => (int)$driverId]); ?>
          <ol class="dm-route__stops">
            <?php foreach ($plan['ids'] as $index => $cid):
              $cid = (int)$cid;
              $c = $customers[$cid] ?? null;
              $sim = $simStops[$cid] ?? null;
            ?>
              <li class="dm-stop<?php echo is_array($c) && empty($c['active']) ? ' is-inactive' : ''; ?><?php echo is_array($sim) && (int)$sim['late'] > 0 ? ' is-late' : ''; ?>" draggable="true" data-dm-stop>
                <input type="hidden" name="customer_ids[]" value="<?php echo $cid; ?>">
                <span class="dm-stop__num" data-dm-num><?php echo $index + 1; ?></span>
                <span class="dm-stop__body">
                  <a class="dm-stop__name" href="<?php echo $h($hubLink($cid)); ?>"><?php echo $h($storeName($cid)); ?></a>
                  <span class="dm-stop__meta">
                    <?php if (is_array($c) && $c['zone'] !== ''): ?><span><?php echo $h($c['zone']); ?></span><?php endif; ?>
                    <?php if (is_array($c) && empty($c['active'])): ?><span class="dm-flag dm-flag--late"><?php echo $t('inactive'); ?></span><?php endif; ?>
                    <?php if (is_array($sim)): ?>
                      <span><?php echo $t('eta', ['time' => $clock((int)$sim['arrive'])]); ?></span>
                      <?php if ((int)$sim['drive'] > 0): ?><span><?php echo $t('drive_min', ['min' => (int)$sim['drive']]); ?></span><?php endif; ?>
                      <span><?php echo $t('stop_min', ['min' => (int)$sim['service']]); ?></span>
                      <?php if ((int)$sim['late'] > 0): ?><span class="dm-flag dm-flag--late"><?php echo $t('flag.late', ['min' => (int)$sim['late']]); ?></span><?php endif; ?>
                    <?php endif; ?>
                    <?php if (isset($projection['windows']['by'][$cid])): ?><span class="dm-chip"><?php echo $t('window.by', ['time' => $clock((int)$projection['windows']['by'][$cid])]); ?></span><?php endif; ?>
                    <?php if (isset($projection['windows']['after'][$cid])): ?><span class="dm-chip"><?php echo $t('window.after', ['time' => $clock((int)$projection['windows']['after'][$cid])]); ?></span><?php endif; ?>
                  </span>
                </span>
                <span class="dm-stop__ctrl">
                  <button type="submit" name="move_up" value="<?php echo $cid; ?>" class="dm-icon-btn" aria-label="<?php echo $t('move_up', ['store' => $storeName($cid)]); ?>" data-dm-move="-1"<?php echo $index === 0 ? ' disabled' : ''; ?>>&uarr;</button>
                  <button type="submit" name="move_down" value="<?php echo $cid; ?>" class="dm-icon-btn" aria-label="<?php echo $t('move_down', ['store' => $storeName($cid)]); ?>" data-dm-move="1"<?php echo $index === count($plan['ids']) - 1 ? ' disabled' : ''; ?>>&darr;</button>
                </span>
              </li>
            <?php endforeach; ?>
          </ol>
          <div class="dm-route__save" data-dm-savebar>
            <label class="dm-check"><input type="checkbox" name="also_built" value="1" checked> <?php echo $t('also_built', ['day' => $routeDayLabel]); ?></label>
            <button type="submit" class="sf-btn sf-btn--primary sf-btn--sm"><?php echo $t('save_order'); ?></button>
            <span class="dm-muted dm-route__hint"><?php echo $t('drag_hint'); ?></span>
          </div>
        </form>
        <details class="dm-route__tools">
          <summary><?php echo $t('route_tools'); ?></summary>
          <form method="post" action="" class="dm-tool-form">
            <?php echo $csrf; ?><?php echo $hidden(['view' => 'routes', 'day' => $routeDay]); ?>
            <label><span><?php echo $t('store'); ?></span>
              <select class="sf-input" name="customer_id">
                <?php foreach ($plan['ids'] as $cid): ?><option value="<?php echo (int)$cid; ?>"><?php echo $h($storeName((int)$cid)); ?></option><?php endforeach; ?>
              </select>
            </label>
            <?php if ($otherDrivers !== []): ?>
              <label><span><?php echo $t('move_to'); ?></span>
                <select class="sf-input" name="to_driver_id">
                  <?php foreach ($otherDrivers as $did => $dname): ?><option value="<?php echo (int)$did; ?>"><?php echo $h($dname); ?></option><?php endforeach; ?>
                </select>
              </label>
              <label class="dm-check"><input type="checkbox" name="also_built" value="1" checked> <?php echo $t('also_built', ['day' => $routeDayLabel]); ?></label>
              <button type="submit" name="action" value="move_stop" class="sf-btn sf-btn--outline sf-btn--sm"><?php echo $t('move'); ?></button>
            <?php endif; ?>
            <button type="submit" name="action" value="remove_stop" class="sf-btn sf-btn--danger sf-btn--sm" data-dm-confirm="<?php echo $t('confirm_remove', ['day' => $routeDayLabel]); ?>"><?php echo $t('remove_from_day', ['day' => $routeDayLabel]); ?></button>
          </form>
          <form method="post" action="" class="dm-tool-form">
            <?php echo $csrf; ?><?php echo $hidden(['action' => 'add_stop', 'view' => 'routes', 'day' => $routeDay, 'driver_id' => (int)$driverId]); ?>
            <label><span><?php echo $t('add_store'); ?></span>
              <select class="sf-input" name="customer_id">
                <?php if ($unrouted !== []): ?>
                  <optgroup label="<?php echo $t('add_unrouted_group'); ?>">
                    <?php foreach ($unrouted as $cid): ?><option value="<?php echo (int)$cid; ?>"><?php echo $h($storeName($cid)); ?></option><?php endforeach; ?>
                  </optgroup>
                <?php endif; ?>
                <optgroup label="<?php echo $t('add_all_group'); ?>">
                  <?php foreach ($customers as $cid => $c):
                    if (empty($c['active']) || in_array((int)$cid, $plan['ids'], true) || in_array((int)$cid, $unrouted, true)) {
                        continue;
                    }
                  ?><option value="<?php echo (int)$cid; ?>"><?php echo $h($c['name']); ?><?php echo isset($standing['by_customer'][$routeDay][$cid]) ? ' · ' . $h($driverName((int)$standing['by_customer'][$routeDay][$cid])) : ''; ?></option><?php endforeach; ?>
                </optgroup>
              </select>
            </label>
            <button type="submit" class="sf-btn sf-btn--outline sf-btn--sm"><?php echo $t('add_best_place'); ?></button>
          </form>
        </details>
      </section>
    <?php endforeach; ?>
    <?php
      $idle = array_diff_key($activeDrivers, $routePlans);
    ?>
    <?php if ($idle !== []): ?>
      <section class="dm-route dm-route--idle">
        <header class="dm-route__head"><h2><?php echo $t('idle_title', ['day' => $routeDayLabel]); ?></h2></header>
        <?php foreach ($idle as $did => $dname): ?>
          <form method="post" action="" class="dm-tool-form">
            <?php echo $csrf; ?><?php echo $hidden(['action' => 'add_stop', 'view' => 'routes', 'day' => $routeDay, 'driver_id' => (int)$did]); ?>
            <label><span><?php echo $t('start_route_for', ['driver' => $dname]); ?></span>
              <select class="sf-input" name="customer_id">
                <?php foreach ($customers as $cid => $c):
                  if (empty($c['active'])) {
                      continue;
                  }
                ?><option value="<?php echo (int)$cid; ?>"><?php echo $h($c['name']); ?></option><?php endforeach; ?>
              </select>
            </label>
            <button type="submit" class="sf-btn sf-btn--outline sf-btn--sm"><?php echo $t('add'); ?></button>
          </form>
        <?php endforeach; ?>
      </section>
    <?php endif; ?>
    <?php if ($routePlans === [] && $idle === []): ?>
      <section class="dm-empty"><h3><?php echo $t('no_drivers_title'); ?></h3><p><?php echo $t('no_drivers_body'); ?></p></section>
    <?php endif; ?>
  </div>

<?php elseif ($view === 'history'): ?>
  <nav class="dm-filters" aria-label="<?php echo $t('weeks_aria'); ?>">
    <?php foreach ([4, 8, 12] as $w): ?>
      <a class="dm-pill<?php echo $w === $weeks ? ' is-active' : ''; ?>" href="<?php echo $h(bakery_dm_href(['view' => 'history', 'weeks' => $w])); ?>"><?php echo $t('weeks', ['count' => $w]); ?></a>
    <?php endforeach; ?>
  </nav>
  <?php if (is_array($history)): ?>
    <section class="dm-section">
      <div class="dm-section__head"><h2><?php echo $t('history_groups_title'); ?></h2><p class="dm-muted"><?php echo $t('history_groups_body'); ?></p></div>
      <?php if ($history['groups'] === []): ?>
        <p class="dm-muted"><?php echo $t('history_empty'); ?></p>
      <?php else: ?>
        <div class="sf-table-wrap">
          <table class="sf-table dm-history">
            <thead><tr>
              <th scope="col"><?php echo $t('col.day'); ?></th>
              <th scope="col"><?php echo $t('col.driver'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.routes'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.avg_stops'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.delivered_pct'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.real_time'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.plan_time'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.on_time'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.follows_plan'); ?></th>
            </tr></thead>
            <tbody>
              <?php foreach ($history['groups'] as $group): ?>
                <tr>
                  <td><a href="<?php echo $h(bakery_dm_href(['view' => 'routes', 'day' => (int)$group['day']])); ?>"><?php echo $h(bakery_dm_day_name((int)$group['day'])); ?></a></td>
                  <td><?php echo $h($driverName((int)$group['driver_id'])); ?></td>
                  <td class="num"><?php echo (int)$group['runs']; ?></td>
                  <td class="num"><?php echo $h((string)$group['avg_stops']); ?></td>
                  <td class="num"><?php echo $group['delivered_pct'] !== null ? (int)$group['delivered_pct'] . '%' : '—'; ?></td>
                  <td class="num"><?php echo $group['avg_minutes'] !== null ? $h(bakery_dm_format_duration((int)$group['avg_minutes'])) : '—'; ?></td>
                  <td class="num"><?php echo $group['avg_projected'] !== null ? $h(bakery_dm_format_duration((int)$group['avg_projected'])) : '—'; ?></td>
                  <td class="num"><?php echo $group['on_time_pct'] !== null ? (int)$group['on_time_pct'] . '%' : '—'; ?></td>
                  <td class="num"><?php echo $group['follows_plan_pct'] !== null ? (int)$group['follows_plan_pct'] . '%' : '—'; ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <section class="dm-section">
      <div class="dm-section__head"><h2><?php echo $t('history_rows_title'); ?></h2></div>
      <?php if ($history['rows'] === []): ?>
        <p class="dm-muted"><?php echo $t('history_empty'); ?></p>
      <?php else: ?>
        <div class="sf-table-wrap">
          <table class="sf-table dm-history">
            <thead><tr>
              <th scope="col"><?php echo $t('col.date'); ?></th>
              <th scope="col"><?php echo $t('col.driver'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.stops'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.delivered'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.missed'); ?></th>
              <th scope="col"><?php echo $t('col.first'); ?></th>
              <th scope="col"><?php echo $t('col.last'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.real_time'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.plan_time'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.late'); ?></th>
              <th scope="col" class="num"><?php echo $t('col.follows_plan'); ?></th>
            </tr></thead>
            <tbody>
              <?php foreach (array_slice($history['rows'], 0, 200) as $row): ?>
                <tr>
                  <td><a href="<?php echo $h(bakery_dm_href(['date' => $row['date']])); ?>"><?php echo $h($dateLabel($row['date'])); ?></a></td>
                  <td><?php echo $h($driverName((int)$row['driver_id'])); ?></td>
                  <td class="num"><?php echo (int)$row['counts']['planned'] + (int)$row['counts']['skipped']; ?></td>
                  <td class="num"><?php echo (int)$row['counts']['delivered']; ?></td>
                  <td class="num"><?php echo (int)$row['counts']['skipped'] + (int)$row['counts']['failed']; ?></td>
                  <td><?php echo $row['first_at'] !== null ? $h($timeOf($row['first_at'])) : '—'; ?></td>
                  <td><?php echo $row['last_at'] !== null ? $h($timeOf($row['last_at'])) : '—'; ?></td>
                  <td class="num"><?php echo $row['minutes'] !== null ? $h(bakery_dm_format_duration((int)$row['minutes'])) : '—'; ?></td>
                  <td class="num"><?php echo $row['projected_minutes'] !== null ? $h(bakery_dm_format_duration((int)$row['projected_minutes'])) : '—'; ?></td>
                  <td class="num"><?php echo (int)$row['late']; ?></td>
                  <td class="num"><?php echo $row['agreement'] !== null ? (int)round((float)$row['agreement'] * 100) . '%' : '—'; ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <section class="dm-section">
    <div class="dm-section__head"><h2><?php echo $t('changes_title'); ?></h2><p class="dm-muted"><?php echo $t('changes_body'); ?></p></div>
    <?php if ($changes === []): ?>
      <p class="dm-muted"><?php echo $ready['changes'] ? $t('changes_empty') : $t('migration_missing'); ?></p>
    <?php else: ?>
      <ul class="dm-changes">
        <?php foreach ($changes as $change):
          $effect = in_array((string)$change['change_kind'], ['reorder', 'suggestion_reorder'], true)
              ? bakery_dm_change_effect($historyRuns, $change)
              : null;
        ?>
          <li>
            <time datetime="<?php echo $h((string)$change['created_at']); ?>"><?php echo $h(date('n/j g:i A', strtotime((string)$change['created_at']) ?: time())); ?></time>
            <span><?php echo $h((string)$change['summary']); ?></span>
            <?php if ($change['minutes_before'] !== null && $change['minutes_after'] !== null): ?>
              <span class="dm-chip"><?php echo $t('change_projection', ['before' => bakery_dm_format_duration((int)$change['minutes_before']), 'after' => bakery_dm_format_duration((int)$change['minutes_after'])]); ?></span>
            <?php endif; ?>
            <?php if (is_array($effect) && $effect['before'] !== null && $effect['after'] !== null): ?>
              <span class="dm-chip dm-chip--learned"><?php echo $t('change_effect', ['before' => bakery_dm_format_duration((int)$effect['before']), 'after' => bakery_dm_format_duration((int)$effect['after']), 'runs' => (int)$effect['after_runs']]); ?></span>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

<?php elseif ($view === 'knowledge'): ?>
  <?php
    $ruleTypes = bakery_dm_rule_types();
    $activeCustomers = array_filter($customers, static fn(array $c): bool => !empty($c['active']));
  ?>
  <section class="dm-section">
    <div class="dm-section__head"><h2><?php echo $t('knowledge_title'); ?></h2></div>
    <p class="dm-muted"><?php echo $t('knowledge_intro'); ?></p>
    <?php if ($ready['rules']): ?>
      <form method="post" action="" class="dm-rule-form" data-dm-rule-form data-dm-needs="<?php echo $h((string)json_encode($ruleTypes)); ?>">
        <?php echo $csrf; ?><?php echo $hidden(['action' => 'save_rule', 'view' => 'knowledge']); ?>
        <label class="dm-field"><span><?php echo $t('rule_type'); ?></span>
          <select class="sf-input" name="rule_type" data-dm-rule-type>
            <?php foreach (array_keys($ruleTypes) as $type): ?><option value="<?php echo $h($type); ?>"><?php echo $t('rule_type.' . $type); ?></option><?php endforeach; ?>
          </select>
        </label>
        <label class="dm-field" data-dm-field="customer"><span><?php echo $t('store'); ?></span>
          <select class="sf-input" name="customer_id">
            <option value=""><?php echo $t('choose'); ?></option>
            <?php foreach ($activeCustomers as $cid => $c): ?><option value="<?php echo (int)$cid; ?>"><?php echo $h($c['name']); ?></option><?php endforeach; ?>
          </select>
        </label>
        <label class="dm-field" data-dm-field="other"><span><?php echo $t('other_store'); ?></span>
          <select class="sf-input" name="other_customer_id">
            <option value=""><?php echo $t('choose'); ?></option>
            <?php foreach ($activeCustomers as $cid => $c): ?><option value="<?php echo (int)$cid; ?>"><?php echo $h($c['name']); ?></option><?php endforeach; ?>
          </select>
        </label>
        <label class="dm-field" data-dm-field="driver"><span><?php echo $t('driver'); ?></span>
          <select class="sf-input" name="driver_id">
            <option value=""><?php echo $t('choose'); ?></option>
            <?php foreach ($activeDrivers as $did => $dname): ?><option value="<?php echo (int)$did; ?>"><?php echo $h($dname); ?></option><?php endforeach; ?>
          </select>
        </label>
        <label class="dm-field" data-dm-field="time"><span><?php echo $t('time'); ?></span>
          <input class="sf-input" type="time" name="time_value">
        </label>
        <label class="dm-field" data-dm-field="day"><span><?php echo $t('weekday'); ?></span>
          <select class="sf-input" name="day_of_week">
            <option value=""><?php echo $t('every_day'); ?></option>
            <?php for ($d = 1; $d <= 7; $d++): ?><option value="<?php echo $d; ?>"><?php echo $h(bakery_dm_day_name($d)); ?></option><?php endfor; ?>
          </select>
        </label>
        <label class="dm-field" data-dm-field="place"><span><?php echo $t('latitude'); ?></span>
          <input class="sf-input" type="text" inputmode="decimal" name="latitude" placeholder="37.7599">
        </label>
        <label class="dm-field" data-dm-field="place"><span><?php echo $t('longitude'); ?></span>
          <input class="sf-input" type="text" inputmode="decimal" name="longitude" placeholder="-122.4148">
        </label>
        <label class="dm-field dm-field--wide" data-dm-field="note"><span><?php echo $t('note'); ?></span>
          <input class="sf-input" type="text" name="note" maxlength="500" placeholder="<?php echo $t('note_hint'); ?>">
        </label>
        <div class="dm-field dm-field--wide">
          <button type="submit" class="sf-btn sf-btn--primary sf-btn--sm"><?php echo $t('save_rule'); ?></button>
          <span class="dm-muted"><?php echo $t('rule_help'); ?></span>
        </div>
      </form>
    <?php endif; ?>
  </section>

  <section class="dm-section">
    <div class="dm-section__head"><h2><?php echo $t('rules_title', ['count' => count($rules)]); ?></h2></div>
    <?php if ($rules === []): ?>
      <p class="dm-muted"><?php echo $t('rules_empty'); ?></p>
    <?php else: ?>
      <ul class="dm-rules">
        <?php foreach ($rules as $rule):
          $names = [];
          foreach ([(int)$rule['customer_id'], (int)$rule['other_customer_id']] as $cid) {
              if ($cid > 0) {
                  $names[$cid] = $storeName($cid);
              }
          }
        ?>
          <li>
            <span class="sf-badge sf-badge--neutral"><?php echo $t('rule_type.' . (string)$rule['type']); ?></span>
            <span><?php echo $h(bakery_dm_rule_label($rule, $names, $driverNames)); ?></span>
            <?php if ((string)$rule['note'] !== '' && $rule['type'] !== 'note'): ?><small class="dm-muted"><?php echo $h($rule['note']); ?></small><?php endif; ?>
            <form method="post" action="" class="dm-inline-form">
              <?php echo $csrf; ?><?php echo $hidden(['action' => 'remove_rule', 'view' => 'knowledge', 'rule_id' => (int)$rule['id']]); ?>
              <button type="submit" class="sf-btn sf-btn--quiet sf-btn--sm" data-dm-confirm="<?php echo $t('confirm_remove_rule'); ?>"><?php echo $t('remove'); ?></button>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="dm-section">
    <div class="dm-section__head"><h2><?php echo $t('closed_title', ['count' => count($closedSuggestions)]); ?></h2></div>
    <p class="dm-muted"><?php echo $t('closed_body'); ?></p>
    <?php if ($closedSuggestions !== []): ?>
      <ul class="dm-rules">
        <?php foreach ($closedSuggestions as $s): ?>
          <li>
            <span class="sf-badge sf-badge--<?php echo $s['status'] === 'dismissed' ? 'neutral' : 'info'; ?>"><?php echo $s['status'] === 'dismissed' ? $t('status_dismissed') : $t('status_snoozed', ['date' => $s['snooze_until'] !== '' ? date('n/j', strtotime($s['snooze_until']) ?: time()) : '']); ?></span>
            <span><?php echo $h(bakery_dm_suggestion_title($s, $driverNames)); ?></span>
            <?php if ($s['status_note'] !== ''): ?><small class="dm-muted"><?php echo $h($s['status_note']); ?></small><?php endif; ?>
            <form method="post" action="" class="dm-inline-form">
              <?php echo $csrf; ?><?php echo $hidden(['action' => 'reopen_suggestion', 'view' => 'knowledge', 'suggestion_id' => (int)$s['id']]); ?>
              <button type="submit" class="sf-btn sf-btn--quiet sf-btn--sm"><?php echo $t('reopen'); ?></button>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="dm-section">
    <div class="dm-section__head"><h2><?php echo $t('model_title'); ?></h2></div>
    <?php $settings = $model['settings']; ?>
    <dl class="dm-model">
      <div><dt><?php echo $t('model.route_start'); ?></dt><dd><?php echo $h($clock(bakery_route_load_clock_minutes((string)$settings['route_start']))); ?></dd></div>
      <div><dt><?php echo $t('model.finish_after'); ?></dt><dd><?php echo $h($clock(bakery_route_load_clock_minutes((string)$settings['finish_after']))); ?></dd></div>
      <div><dt><?php echo $t('model.max_stops'); ?></dt><dd><?php echo (int)$settings['max_stops']; ?></dd></div>
      <div><dt><?php echo $t('model.service'); ?></dt><dd><?php echo $t('minutes', ['min' => (int)$settings['default_service_minutes']]); ?></dd></div>
      <div><dt><?php echo $t('model.drive'); ?></dt><dd><?php echo $t('minutes', ['min' => (int)$settings['default_drive_minutes']]); ?></dd></div>
      <div><dt><?php echo $t('model.speed'); ?></dt><dd><?php echo $h(rtrim(rtrim(number_format((float)$settings['drive_speed_mph'], 1), '0'), '.')); ?> mph</dd></div>
      <div><dt><?php echo $t('model.start_point'); ?></dt><dd><?php echo $model['depot'] !== null ? $h(sprintf('%.5f, %.5f', $model['depot']['lat'], $model['depot']['lng'])) : $t('model.start_point_none'); ?></dd></div>
    </dl>
    <p class="dm-muted"><?php echo $t('model_body'); ?> <a href="<?php echo $h($base . 'driver_assignment.php'); ?>"><?php echo $t('settings_change'); ?></a></p>
  </section>
<?php endif; ?>
</main>
<?php require_once __DIR__ . '/includes/ui.php'; echo bakery_ui_script_tag(); ?>
<script defer src="<?php echo bakery_asset_href('includes/delivery_manager.js'); ?>"></script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
