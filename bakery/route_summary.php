<?php
/** Route Summary: each driver's day in delivery order, with photos, drive time and time in store. */
define('ACCESS_ALLOWED', true);
require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/route_summary.php';

$user = bakery_current_user();
if ($user && bakery_is_driver_route_role($user['role_slug'] ?? '')) {
    header('Location: ' . BASE_URL . 'driver.php');
    exit;
}

$today = date('Y-m-d');
$selectedDate = route_manager_parse_date($_GET['date'] ?? $today, $today);
$filter = bakery_route_summary_parse_filter($_GET['filter'] ?? 'all');
$requestedDriverId = max(0, (int)($_GET['driver_id'] ?? 0));

$driversOnDate = bakery_route_summary_drivers_for_date($db, $selectedDate);
$driverIdsOnDate = array_map(static function ($driver) {
    return (int)$driver['id'];
}, $driversOnDate);
$selectedDriverId = in_array($requestedDriverId, $driverIdsOnDate, true) ? $requestedDriverId : 0;
$loadDriverIds = $selectedDriverId > 0 ? [$selectedDriverId] : [];
$day = bakery_route_summary_load($db, $selectedDate, $loadDriverIds, $filter);
$stats = $day['stats'];

$prevDate = (new DateTimeImmutable($selectedDate))->modify('-1 day')->format('Y-m-d');
$nextDate = (new DateTimeImmutable($selectedDate))->modify('+1 day')->format('Y-m-d');
$dateObject = new DateTimeImmutable($selectedDate);
$dateLabel = function_exists('bakery_localized_date_label')
    ? bakery_localized_date_label($dateObject, true)
    : $dateObject->format('l, F j, Y');

$page_title = bakery_t('page.route_summary');
require_once 'includes/header.php';
require_once 'includes/nav.php';
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/route_summary.css'); ?>">
<main class="route-summary" data-date="<?php echo htmlspecialchars($selectedDate); ?>">
  <header class="rs-header">
    <div class="rs-header__copy">
      <p class="rs-eyebrow"><?php bakery_te('route_summary.eyebrow'); ?></p>
      <h1><?php bakery_te('page.route_summary'); ?></h1>
      <p class="rs-subtitle"><?php bakery_te('route_summary.subtitle_timeline'); ?></p>
    </div>
    <div class="rs-header__actions">
      <a class="sf-btn sf-btn--outline" href="<?php echo htmlspecialchars(BASE_URL . 'route_photo_journey.php?date=' . urlencode($selectedDate)); ?>"><?php bakery_te('page.route_photo_journey'); ?></a>
      <a class="sf-btn sf-btn--outline" href="<?php echo htmlspecialchars(BASE_URL . 'route_manager.php?date=' . urlencode($selectedDate)); ?>"><?php bakery_te('route_summary.board_link'); ?></a>
      <a class="sf-btn sf-btn--outline" href="<?php echo htmlspecialchars(BASE_URL . 'route_closeout.php?date=' . urlencode($selectedDate)); ?>"><?php bakery_te('route_summary.closeout_link'); ?></a>
    </div>
  </header>

  <form class="rs-toolbar" method="get" action="route_summary.php">
    <div class="rs-date-nav" role="group" aria-label="<?php echo htmlspecialchars(bakery_t('route_summary.date')); ?>">
      <a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars(bakery_route_summary_query($prevDate, $selectedDriverId, $filter)); ?>"><?php bakery_te('route_summary.prev_day'); ?></a>
      <label class="rs-field">
        <span><?php bakery_te('route_summary.date'); ?></span>
        <input type="date" name="date" value="<?php echo htmlspecialchars($selectedDate); ?>" onchange="this.form.submit()">
      </label>
      <a class="sf-btn sf-btn--outline sf-btn--sm" href="<?php echo htmlspecialchars(bakery_route_summary_query($nextDate, $selectedDriverId, $filter)); ?>"><?php bakery_te('route_summary.next_day'); ?></a>
      <a class="sf-btn sf-btn--quiet sf-btn--sm" href="<?php echo htmlspecialchars(bakery_route_summary_query($today, $selectedDriverId, $filter)); ?>"><?php bakery_te('route_summary.today'); ?></a>
    </div>
    <label class="rs-field">
      <span><?php bakery_te('route_summary.driver'); ?></span>
      <select name="driver_id" onchange="this.form.submit()">
        <option value="0"><?php bakery_te('route_summary.all_drivers'); ?></option>
        <?php foreach ($driversOnDate as $driver): ?>
          <option value="<?php echo (int)$driver['id']; ?>"<?php echo (int)$driver['id'] === $selectedDriverId ? ' selected' : ''; ?>>
            <?php echo htmlspecialchars((string)$driver['name']); ?>
          </option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php if ($filter !== 'all'): ?>
      <input type="hidden" name="filter" value="<?php echo htmlspecialchars($filter); ?>">
    <?php endif; ?>
    <noscript><button class="sf-btn sf-btn--primary sf-btn--sm" type="submit"><?php bakery_te('route_summary.view'); ?></button></noscript>
  </form>

  <p class="rs-context"><strong><?php echo htmlspecialchars($dateLabel); ?></strong></p>

  <section class="rs-stats" aria-label="<?php echo htmlspecialchars(bakery_t('route_summary.day_totals')); ?>">
    <div><span><?php bakery_te('route_summary.stat_stops'); ?></span><strong><?php echo (int)$stats['stops']; ?></strong><small><?php echo (int)$stats['delivered']; ?> / <?php echo (int)$stats['stops']; ?> <?php bakery_te('route_summary.stat_delivered'); ?></small></div>
    <div><span><?php bakery_te('route_summary.stat_sold'); ?></span><strong><?php echo htmlspecialchars(bakery_route_summary_format_money((float)$stats['sold'])); ?></strong><small><?php echo (int)$stats['pieces']; ?> <?php bakery_te('route_summary.stat_pieces'); ?></small></div>
    <div><span><?php bakery_te('route_summary.stat_pod'); ?></span><strong><?php echo (int)$stats['pod_photo_count']; ?></strong><small><?php echo (int)$stats['with_photos']; ?> <?php bakery_te('route_summary.stops_with_proof'); ?></small></div>
    <div<?php echo (int)$stats['missing_photos'] > 0 ? ' class="is-warn"' : ''; ?>><span><?php bakery_te('route_summary.stat_missing_photos'); ?></span><strong><?php echo (int)$stats['missing_photos']; ?></strong><small><?php if ((int)$stats['arrival_only'] > 0): ?><?php echo (int)$stats['arrival_only']; ?> <?php bakery_te('route_summary.arrival_only_short'); ?><?php else: ?><?php bakery_te('route_summary.missing_help'); ?><?php endif; ?></small></div>
  </section>

  <nav class="rs-filters" aria-label="<?php echo htmlspecialchars(bakery_t('route_summary.filter_label')); ?>">
    <?php foreach (bakery_route_summary_filters() as $filterKey => $filterLabelKey): ?>
      <a class="rs-filter<?php echo $filter === $filterKey ? ' is-active' : ''; ?>" href="<?php echo htmlspecialchars(bakery_route_summary_query($selectedDate, $selectedDriverId, $filterKey)); ?>"<?php echo $filter === $filterKey ? ' aria-current="page"' : ''; ?>><?php bakery_te($filterLabelKey); ?></a>
    <?php endforeach; ?>
  </nav>

  <?php if ((int)$stats['arrival_only'] > 0): ?>
    <p class="rs-note" role="status"><?php echo htmlspecialchars(bakery_t('route_summary.arrival_only_help', ['count' => (int)$stats['arrival_only']]), ENT_QUOTES, 'UTF-8'); ?></p>
  <?php endif; ?>

  <?php if (!$day['photos_available']): ?>
    <div class="rs-note" role="status"><?php bakery_te('route_summary.photos_unavailable'); ?></div>
  <?php endif; ?>

  <?php if (!$day['has_stops']): ?>
    <section class="rs-empty">
      <h2><?php bakery_te('route_summary.empty_title'); ?></h2>
      <p><?php bakery_te('route_summary.empty_body'); ?></p>
    </section>
  <?php elseif ((int)$day['visible_stops'] === 0): ?>
    <section class="rs-empty">
      <h2><?php bakery_te('route_summary.no_matches'); ?></h2>
      <p><?php bakery_te('route_summary.no_matches_body'); ?></p>
    </section>
  <?php else: ?>
    <p class="rs-help"><?php bakery_te('route_summary.time_help'); ?></p>
    <div class="rs-drivers">
    <?php foreach ($day['drivers'] as $driver): ?>
      <?php
        $clock = $driver['clock'];
        $clockParts = [];
        if ($clock['first_at'] !== null && (int)$clock['span_minutes'] > 0) {
            $clockParts[] = bakery_t('route_summary.day_span', [
                'start' => bakery_route_summary_format_time($clock['first_at']),
                'end' => bakery_route_summary_format_time($clock['last_at']),
                'duration' => bakery_route_summary_duration_label((int)$clock['span_minutes']),
            ]);
        }
        if ((int)$clock['store_stops'] > 0) {
            $clockParts[] = bakery_t('route_summary.day_store', ['duration' => bakery_route_summary_duration_label((int)$clock['store_minutes'])]);
        }
        if ((int)$clock['drives'] > 0) {
            $clockParts[] = bakery_t('route_summary.day_drive', ['duration' => bakery_route_summary_duration_label((int)$clock['drive_minutes'])]);
        }
        $groups = ['visited' => [], 'waiting' => []];
        foreach ($driver['stops'] as $stop) {
            $groups[$stop['visit_number'] !== null ? 'visited' : 'waiting'][] = $stop;
        }
      ?>
      <section class="rs-driver" aria-labelledby="rs-driver-<?php echo (int)$driver['id']; ?>">
        <header class="rs-driver__head">
          <h2 id="rs-driver-<?php echo (int)$driver['id']; ?>"><?php echo htmlspecialchars((string)$driver['name']); ?></h2>
          <p><?php echo (int)$driver['stop_count']; ?> <?php bakery_te('route_summary.stops'); ?> · <?php echo htmlspecialchars(bakery_route_summary_format_money((float)$driver['sold'])); ?> · <?php echo (int)$driver['pod_photo_count']; ?> <?php bakery_te('route_summary.proof_photos'); ?><?php if ((int)$driver['arrival_only'] > 0): ?> · <?php echo (int)$driver['arrival_only']; ?> <?php bakery_te('route_summary.arrival_only_short'); ?><?php elseif ((int)$driver['missing_photos'] > 0): ?> · <?php echo (int)$driver['missing_photos']; ?> <?php bakery_te('route_summary.missing_short'); ?><?php endif; ?></p>
        </header>
        <?php if ($clockParts !== []): ?>
          <p class="rs-driver__clock"><?php echo htmlspecialchars(implode(' · ', $clockParts)); ?></p>
        <?php endif; ?>
        <?php foreach ($groups as $groupKey => $groupStops): ?>
          <?php if ($groupStops === []) { continue; } ?>
          <?php if ($groupKey === 'waiting'): ?>
            <h3 class="rs-subhead"><?php bakery_te('route_summary.not_visited'); ?> <span><?php echo count($groupStops); ?></span></h3>
          <?php endif; ?>
          <ol class="rs-timeline<?php echo $groupKey === 'waiting' ? ' rs-timeline--waiting' : ''; ?>"<?php echo $groupKey === 'visited' ? ' aria-label="' . htmlspecialchars(bakery_t('route_summary.timeline_label')) . '"' : ''; ?>>
            <?php foreach ($groupStops as $stop): ?>
              <?php
                $hero = $stop['hero_photo'];
                $status = (string)$stop['delivery_status'];
                $payment = (string)$stop['payment_collection'];
                $photoPayload = [];
                foreach ($stop['photos'] as $photo) {
                    $photoPayload[] = [
                        'url' => (string)$photo['url'],
                        'fallback_url' => (string)($photo['fallback_url'] ?? ''),
                        'photo_type' => bakery_t(bakery_route_summary_photo_type_key((string)$photo['photo_type'])),
                        'created_at' => bakery_route_summary_format_time($photo['created_at'] ?? null),
                    ];
                }
                $cardLabel = $stop['customer_name'] . ' - ' . bakery_route_summary_format_money((float)$stop['sold_amount']);
                $visitState = (string)($stop['visit_state'] ?? $status);
                $visitClass = preg_replace('/[^a-z_]/', '', $visitState) ?: 'pending';
                $visitKey = bakery_route_summary_visit_status_key($visitState);
                $visitNumber = $stop['visit_number'];
                $routeOrder = (int)$stop['route_order'];
                $gapLabel = bakery_route_summary_gap_label($stop);
                $times = [];
                if ($stop['arrived_at'] !== null) {
                    $times[] = bakery_t('route_summary.time_arrived', ['time' => bakery_route_summary_format_time($stop['arrived_at'])]);
                }
                if ($stop['left_at'] !== null) {
                    $times[] = bakery_t($status === 'delivered' ? 'route_summary.time_delivered' : 'route_summary.time_left', ['time' => bakery_route_summary_format_time($stop['left_at'])]);
                }
              ?>
              <li class="rs-stop<?php echo $gapLabel !== '' ? ' has-gap' : ''; ?>">
                <?php if ($gapLabel !== ''): ?>
                  <p class="rs-gap rs-gap--<?php echo htmlspecialchars((string)$stop['gap_kind']); ?>"><?php echo htmlspecialchars($gapLabel); ?></p>
                <?php endif; ?>
                <article class="rs-card status-<?php echo htmlspecialchars($visitClass); ?><?php echo !empty($stop['arrival_only']) ? ' is-arrival-only' : ''; ?><?php echo $hero ? ' has-photo' : ' no-photo'; ?>" data-stop-id="<?php echo (int)$stop['daily_order_id']; ?>">
                  <button type="button" class="rs-card__photo" data-photos="<?php echo htmlspecialchars(json_encode($photoPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>" data-customer="<?php echo htmlspecialchars((string)$stop['customer_name'], ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars($hero ? bakery_t('route_summary.view_photos') . ': ' . $cardLabel : $cardLabel); ?>"<?php echo $hero ? '' : ' tabindex="-1"'; ?>>
                    <?php if ($hero): ?>
                      <img src="<?php echo htmlspecialchars((string)$hero['url']); ?>" alt="" loading="lazy" data-fallback="<?php echo htmlspecialchars((string)($hero['fallback_url'] ?? '')); ?>" onerror="if(this.dataset.fallback && !this.dataset.tried){this.dataset.tried='1';this.src=this.dataset.fallback;}">
                      <?php if ((int)$stop['photo_count'] > 1): ?>
                        <span class="rs-card__photo-count"><?php echo (int)$stop['photo_count']; ?> <?php bakery_te('route_summary.photos'); ?></span>
                      <?php endif; ?>
                    <?php else: ?>
                      <span class="rs-card__placeholder"><?php bakery_te('route_summary.no_photo'); ?></span>
                    <?php endif; ?>
                  </button>
                  <div class="rs-card__body">
                    <div class="rs-card__title">
                      <span class="rs-card__name">
                        <span class="rs-card__num"><?php echo $visitNumber !== null ? (int)$visitNumber : '#' . $routeOrder; ?></span>
                        <a class="rs-card__customer" href="<?php echo htmlspecialchars(BASE_URL . 'customer_record.php?customer_id=' . (int)$stop['customer_id'] . '&date=' . urlencode($selectedDate)); ?>"><?php echo htmlspecialchars((string)$stop['customer_name']); ?></a>
                      </span>
                      <span class="rs-status rs-status--<?php echo htmlspecialchars($visitClass); ?>"><?php bakery_te($visitKey); ?></span>
                    </div>
                    <?php if ($times !== []): ?>
                      <p class="rs-card__times">
                        <?php foreach ($times as $timeLabel): ?><span><?php echo htmlspecialchars($timeLabel); ?></span><?php endforeach; ?>
                        <?php if ($stop['store_minutes'] !== null): ?><strong class="rs-card__stay"><?php echo htmlspecialchars(bakery_t('route_summary.in_store', ['duration' => bakery_route_summary_duration_label((int)$stop['store_minutes'])])); ?></strong><?php endif; ?>
                      </p>
                    <?php endif; ?>
                    <?php if (!empty($stop['arrival_only'])): ?>
                      <p class="rs-flag"><?php bakery_te('route_summary.arrival_only'); ?></p>
                    <?php endif; ?>
                    <p class="rs-card__sold"><?php echo htmlspecialchars(bakery_route_summary_format_money((float)$stop['sold_amount'])); ?><?php if ((int)$stop['pieces'] > 0): ?> <span>· <?php echo (int)$stop['pieces']; ?> <?php bakery_te('route_summary.stat_pieces'); ?></span><?php endif; ?></p>
                    <p class="rs-card__meta">
                      <span><?php bakery_te($payment === 'signature' ? 'route_summary.signature' : 'route_summary.cod'); ?></span>
                      <?php if ((string)$stop['zone'] !== '' && (string)$stop['zone'] !== 'No Zone'): ?><span><?php echo htmlspecialchars((string)$stop['zone']); ?></span><?php endif; ?>
                      <?php if ($visitNumber !== null && $routeOrder > 0 && $routeOrder !== (int)$visitNumber): ?><span><?php echo htmlspecialchars(bakery_t('route_summary.route_number', ['n' => $routeOrder])); ?></span><?php endif; ?>
                    </p>
                  </div>
                </article>
              </li>
            <?php endforeach; ?>
          </ol>
        <?php endforeach; ?>
      </section>
    <?php endforeach; ?>
    </div>
  <?php endif; ?>
</main>

<div id="rsLightbox" class="rs-lightbox" hidden>
  <div class="rs-lightbox__backdrop" data-rs-close></div>
  <div class="rs-lightbox__sheet" role="dialog" aria-modal="true" aria-labelledby="rsLightboxTitle">
    <button type="button" class="rs-lightbox__close" data-rs-close aria-label="<?php echo htmlspecialchars(bakery_t('route_summary.lightbox_close')); ?>">&times;</button>
    <img id="rsLightboxImage" alt="">
    <div class="rs-lightbox__caption">
      <h3 id="rsLightboxTitle"></h3>
      <p id="rsLightboxMeta"></p>
    </div>
    <button type="button" class="rs-lightbox__nav rs-lightbox__nav--prev" id="rsLightboxPrev" aria-label="<?php echo htmlspecialchars(bakery_t('ui.previous')); ?>">‹</button>
    <button type="button" class="rs-lightbox__nav rs-lightbox__nav--next" id="rsLightboxNext" aria-label="<?php echo htmlspecialchars(bakery_t('ui.next')); ?>">›</button>
  </div>
</div>
<script src="<?php echo bakery_asset_href('includes/route_summary.js'); ?>"></script>
<?php require_once 'includes/footer.php'; ?>
