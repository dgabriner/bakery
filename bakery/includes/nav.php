<?php
/**
 * Current role-aware workspace navigation.
 * The complete previous menu is retained in nav_historical.php.
 */
// TEST: production deploy trigger check — 2026-08-02
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/navigation_catalog.php';
require_once __DIR__ . '/admin_workspace_mode.php';
if (is_file(__DIR__ . '/sandbox.php')) {
    require_once __DIR__ . '/sandbox.php';
}
require_once __DIR__ . '/staff_alerts.php';
require_once __DIR__ . '/time_clock.php';
require_once __DIR__ . '/kitchen_segments.php';

$currentPage = basename($_SERVER['PHP_SELF'] ?? '', '.php');
$navUser = function_exists('bakery_current_user') ? bakery_current_user() : null;
$navRole = $navUser['role_slug'] ?? '';
$navSelectedDriverId = function_exists('bakery_get_selected_driver_id') ? bakery_get_selected_driver_id() : 0;
$navRouteDate = bakery_staff_selected_date($_GET['date'] ?? null, date('Y-m-d'));
$navDriverRouteHref = bakery_driver_nav_route_href(BASE_URL, $_GET['date'] ?? null, (int)$navSelectedDriverId);
$navDriverStopsHref = BASE_URL . 'driver_stops.php?date=' . rawurlencode($navRouteDate);
$navDriverPackHref = bakery_driver_nav_pack_href(BASE_URL, $_GET['date'] ?? null);
$navPackLabel = $navRouteDate === date('Y-m-d')
    ? bakery_t('nav.pack_list')
    : bakery_t('nav.pack_for_date', ['date' => date('M j', strtotime($navRouteDate))]);

// A manager or administrator who also drives: My Route opens their own profile, and
// the driver screens show the focused Driving nav with a one-tap way back to manager tools.
require_once __DIR__ . '/staff_driver_profile.php';
$navStaffOwnDriverId = (isset($db) && $db instanceof PDO) ? bakery_staff_own_driver_id($db, $navUser) : 0;
$navStaffMyRouteHref = bakery_staff_my_route_href(BASE_URL, $navRouteDate);
// Own-route screens turn driver mode on or off. Tool pages opened from that
// route (pack list, Call HQ, survey) keep the driver bar until a manager page.
if (in_array($currentPage, ['driver', 'driver_stops'], true) && bakery_staff_can_drive_as_self($navUser)) {
    $navSelectedForMode = (int)$navSelectedDriverId;
    if ($navStaffOwnDriverId > 0 && $navSelectedForMode === $navStaffOwnDriverId) {
        bakery_staff_enter_driver_mode($navStaffOwnDriverId);
    } elseif ($navStaffOwnDriverId > 0 && $navSelectedForMode > 0 && $navSelectedForMode !== $navStaffOwnDriverId) {
        bakery_staff_leave_driver_mode();
    }
}
$navDrivingAsSelf = bakery_staff_can_drive_as_self($navUser)
    && bakery_staff_in_driver_workspace($navUser, $currentPage);
$navCraftPreview = function_exists('bakery_admin_craft_preview') ? bakery_admin_craft_preview() : '';
$navCraftAllowed = function_exists('bakery_admin_craft_preview_allowed') && bakery_admin_craft_preview_allowed($navUser);
$navDriverPreview = $navCraftPreview === 'driver';
$navCraftDrivers = [];
if ($navCraftAllowed && $navCraftPreview === '' && isset($db) && $db instanceof PDO && function_exists('bakery_admin_craft_preview_drivers')) {
    $navCraftDrivers = bakery_admin_craft_preview_drivers($db);
}
$navCraftDate = bakery_staff_selected_date($_GET['date'] ?? null, date('Y-m-d'));

if (!function_exists('bakery_nav_is_active')) {
    function bakery_nav_is_active(array $item, $page) {
        $href = (string)($item['href'] ?? '');
        $path = parse_url($href, PHP_URL_PATH);
        $base = basename((string)$path, '.php');
        if ($base !== $page) {
            return false;
        }
        $itemQuery = [];
        $query = parse_url($href, PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            parse_str($query, $itemQuery);
        }
        if ($itemQuery === []) {
            // Bare text_comms.php should not stay lit on Survey Center (?view=surveys).
            if ($page === 'text_comms' && isset($_GET['view']) && (string)$_GET['view'] !== '') {
                return false;
            }
            return true;
        }
        foreach ($itemQuery as $key => $value) {
            if ((string)($_GET[$key] ?? '') !== (string)$value) {
                return false;
            }
        }
        return true;
    }
}
?>
<?php
$navLogoutAction = htmlspecialchars(BASE_URL . 'logout.php', ENT_QUOTES, 'UTF-8');
$navLogoutForm = function_exists('bakery_csrf_field')
    ? '<form class="bakery-nav__logout" method="post" action="' . $navLogoutAction . '">'
        . bakery_csrf_field()
        . '<button class="bakery-nav__logout-btn" type="submit" aria-label="' . htmlspecialchars(bakery_t('common.log_out'), ENT_QUOTES, 'UTF-8') . '">'
        . '<span class="bakery-nav__label-full" aria-hidden="true">' . htmlspecialchars(bakery_t('common.log_out'), ENT_QUOTES, 'UTF-8') . '</span>'
        . '<span class="bakery-nav__label-short" aria-hidden="true">' . htmlspecialchars(bakery_t('common.log_out_short'), ENT_QUOTES, 'UTF-8') . '</span>'
        . '</button></form>'
    : '';
?>
<?php if (bakery_is_driver_route_role($navRole) || $navDrivingAsSelf || $navDriverPreview): ?>
<?php
$navStaffHomeHref = BASE_URL . ($navRole === 'administrator'
    ? bakery_admin_workspace_mode_home(bakery_admin_workspace_mode())
    : 'manager.php?date=' . rawurlencode($navRouteDate));
$navStaffChangeDriverHref = BASE_URL . 'driver.php?change_driver=1&date=' . rawurlencode($navRouteDate);
$navDriverDateRaw = $_GET['date'] ?? date('Y-m-d');
$navDriverDateObject = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$navDriverDateRaw);
if (!$navDriverDateObject || $navDriverDateObject->format('Y-m-d') !== (string)$navDriverDateRaw) {
    $navDriverDateObject = new DateTimeImmutable('today');
}
$navDriverDateIsToday = $navDriverDateObject->format('Y-m-d') === date('Y-m-d');
if (!function_exists('bakery_driver_chrome_date')) {
    function bakery_driver_chrome_date(DateTimeInterface $date, string $style = 'weekday'): string {
        $es = function_exists('bakery_locale') && bakery_locale() === 'es';
        $day = $date->format('j');
        $monthIndex = (int)$date->format('n');
        if (!$es) {
            return $style === 'compact' ? $date->format('M j') : $date->format('F j');
        }
        $months = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        $short = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        if ($style === 'compact') {
            return $day . ' ' . $short[$monthIndex];
        }
        $weekdays = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];
        return $weekdays[(int)$date->format('N')] . ' ' . $day . ' de ' . $months[$monthIndex];
    }
}
$navDriverDateShort = $navDriverDateIsToday
    ? bakery_t('common.today')
    : bakery_driver_chrome_date($navDriverDateObject, 'compact');
$navDriverDateAttrs = $navDriverDateIsToday
    ? ''
    : ' data-driver-date="compact" data-driver-date-iso="' . htmlspecialchars($navDriverDateObject->format('Y-m-d'), ENT_QUOTES, 'UTF-8') . '"';
$navDriverRouteChrome = in_array($currentPage, ['driver', 'driver_stops'], true);
$navDriverShowDateToggle = $currentPage === 'driver';
$navTomorrowDate = (new DateTimeImmutable('today'))->modify('+1 day')->format('Y-m-d');
$navTomorrowHref = BASE_URL . 'driver.php?date=' . rawurlencode($navTomorrowDate);
$navDriverNowHref = $navDriverRouteHref;
$navDriverRouteViewHref = $navDriverRouteHref . '&view=route';
$navDriverProblemHref = $navDriverRouteHref . '&problem=1';
$navSelectedDriverName = function_exists('bakery_get_selected_driver_name') ? bakery_get_selected_driver_name() : '';
if ($navSelectedDriverName === '' && $navUser) {
    $navSelectedDriverName = (string)($navUser['display_name'] ?? '');
}
$navClockReady = false;
$navClockOpen = null;
if (isset($db) && $db instanceof PDO) {
    $navClockReady = bakery_time_clock_ready($db);
    if ($navClockReady) {
        $navClockOpen = bakery_time_clock_open_punch($db, (int)($navUser['id'] ?? 0));
    }
}
$navClockReturn = (string)($_SERVER['REQUEST_URI'] ?? '');
?>
<nav class="bakery-nav bakery-nav--focused bakery-nav--driver<?php echo $navDriverRouteChrome ? ' bakery-nav--with-date bakery-nav--driver-route' : ''; ?>" aria-label="<?php bakery_te('nav.driver_workspace_aria'); ?>">
  <?php if ($navSelectedDriverName !== ''): ?>
  <div class="bakery-nav__driver-bar" aria-label="<?php bakery_te('nav.active_driver'); ?>">
    <span class="bakery-nav__live-dot" aria-hidden="true"></span>
    <span class="bakery-nav__driver-name"><?php echo htmlspecialchars($navSelectedDriverName, ENT_QUOTES, 'UTF-8'); ?></span>
    <?php if ($navClockReady && function_exists('bakery_csrf_field')): ?>
    <form class="bakery-nav__clock" method="post" action="<?php echo htmlspecialchars(BASE_URL . 'time_clock.php', ENT_QUOTES, 'UTF-8'); ?>">
      <?php echo bakery_csrf_field(); ?>
      <input type="hidden" name="action" value="<?php echo $navClockOpen ? 'clock_out' : 'clock_in'; ?>">
      <input type="hidden" name="return" value="<?php echo htmlspecialchars($navClockReturn, ENT_QUOTES, 'UTF-8'); ?>">
      <?php if ($navClockOpen): ?>
      <button class="bakery-nav__clock-btn bakery-nav__clock-btn--in" type="submit" aria-label="<?php echo htmlspecialchars(bakery_t('time_clock.clock_out'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(bakery_time_clock_nav_label($navClockOpen), ENT_QUOTES, 'UTF-8'); ?></button>
      <?php else: ?>
      <button class="bakery-nav__clock-btn bakery-nav__clock-btn--out" type="submit"><?php echo htmlspecialchars(bakery_t('time_clock.clock_in'), ENT_QUOTES, 'UTF-8'); ?></button>
      <?php endif; ?>
    </form>
    <?php endif; ?>
    <?php
      $navOnTomorrow = $currentPage === 'driver' && $navDriverDateObject->format('Y-m-d') === $navTomorrowDate;
    ?>
    <a class="bakery-nav__tomorrow<?php echo $navOnTomorrow ? ' bakery-nav__tomorrow--active' : ''; ?>" href="<?php echo htmlspecialchars($navTomorrowHref, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $navOnTomorrow ? ' aria-current="page"' : ''; ?>><?php bakery_te('nav.tomorrow_route'); ?></a>
    <?php if ($navDriverShowDateToggle): ?>
    <span class="bakery-nav__date-hint"<?php echo $navDriverDateAttrs; ?>><?php echo htmlspecialchars($navDriverDateShort, ENT_QUOTES, 'UTF-8'); ?></span>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <div class="bakery-nav__inner">
    <?php if ($navDriverPreview && function_exists('bakery_csrf_field')): ?>
    <form method="post" action="<?php echo htmlspecialchars(BASE_URL . 'index.php', ENT_QUOTES, 'UTF-8'); ?>">
      <?php echo bakery_csrf_field(); ?>
      <input type="hidden" name="admin_craft_preview" value="exit">
      <button class="bakery-nav__direct" type="submit"><?php echo htmlspecialchars(bakery_admin_leave_driver_view_label(), ENT_QUOTES, 'UTF-8'); ?></button>
    </form>
    <?php endif; ?>
    <a class="bakery-nav__brand" href="<?php echo htmlspecialchars($navDriverRouteHref, ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.driver_workspace'); ?></a>
    <div class="bakery-nav__groups">
      <a class="bakery-nav__direct bakery-nav__my-route <?php echo $currentPage === 'driver' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars($navDriverRouteHref, ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php bakery_te('nav.my_route'); ?>"<?php echo $currentPage === 'driver' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.my_route'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.my_route_short'); ?></span>
      </a>
      <?php if ($navDriverRouteChrome): ?>
      <?php if ($currentPage === 'driver'): ?>
      <button type="button" class="bakery-nav__direct bakery-nav__route-tab" data-route-view-target="now" aria-pressed="true">
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('driver.view_now'); ?></span>
        <span class="bakery-nav__label-short"><?php bakery_te('driver.view_now'); ?></span>
      </button>
      <button type="button" class="bakery-nav__direct bakery-nav__route-tab" data-route-view-target="route" aria-pressed="false">
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('driver.view_route'); ?></span>
        <span class="bakery-nav__label-short"><?php bakery_te('driver.view_route'); ?></span>
      </button>
      <button type="button" class="bakery-nav__direct bakery-nav__route-tab bakery-nav__problem-tab" id="driverNavProblem">
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('driver.problem'); ?></span>
        <span class="bakery-nav__label-short"><?php bakery_te('driver.problem'); ?></span>
      </button>
      <?php else: ?>
      <a class="bakery-nav__direct bakery-nav__route-tab" href="<?php echo htmlspecialchars($navDriverNowHref, ENT_QUOTES, 'UTF-8'); ?>">
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('driver.view_now'); ?></span>
        <span class="bakery-nav__label-short"><?php bakery_te('driver.view_now'); ?></span>
      </a>
      <a class="bakery-nav__direct bakery-nav__route-tab" href="<?php echo htmlspecialchars($navDriverRouteViewHref, ENT_QUOTES, 'UTF-8'); ?>">
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('driver.view_route'); ?></span>
        <span class="bakery-nav__label-short"><?php bakery_te('driver.view_route'); ?></span>
      </a>
      <a class="bakery-nav__direct bakery-nav__route-tab bakery-nav__problem-tab" href="<?php echo htmlspecialchars($navDriverProblemHref, ENT_QUOTES, 'UTF-8'); ?>">
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('driver.problem'); ?></span>
        <span class="bakery-nav__label-short"><?php bakery_te('driver.problem'); ?></span>
      </a>
      <?php endif; ?>
      <?php endif; ?>
      <?php if ($navDriverShowDateToggle): ?>
      <button type="button" class="bakery-nav__direct bakery-nav__date-toggle" id="routeDateNavToggle" aria-expanded="false" aria-controls="routeDateDisclosure" aria-label="<?php bakery_te('nav.choose_route_date'); ?>">
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.date'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"<?php echo $navDriverDateAttrs; ?>><?php echo htmlspecialchars($navDriverDateShort, ENT_QUOTES, 'UTF-8'); ?></span>
      </button>
      <?php endif; ?>
      <a class="bakery-nav__direct bakery-nav__survey <?php echo $currentPage === 'survey' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'survey.php', ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php bakery_te('nav.survey_route'); ?>"<?php echo $currentPage === 'survey' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.survey_route'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.survey_tomorrow_short'); ?></span>
      </a>
      <a class="bakery-nav__direct <?php echo $currentPage === 'call_headquarters' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>call_headquarters.php" aria-label="<?php bakery_te('nav.call_hq'); ?>"<?php echo $currentPage === 'call_headquarters' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.call_hq'); ?></span>
        <span class="bakery-nav__label-short"><?php bakery_te('nav.call_hq_short'); ?></span>
      </a>
      <details class="bakery-nav__more<?php echo in_array($currentPage, ['driver_stops', 'pack_list', 'qr_login', 'time_clock'], true) ? ' bakery-nav__more--active' : ''; ?>">
        <summary class="bakery-nav__direct bakery-nav__more-toggle" aria-label="<?php bakery_te('nav.more_aria'); ?>">
          <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.more'); ?></span>
          <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.more_short'); ?></span>
        </summary>
        <div class="bakery-nav__more-sheet">
          <button type="button" class="bakery-nav__more-link bakery-nav__more-link--photo" data-open-store-photo>&#128247; <?php bakery_te('store_photo.menu_cta'); ?></button>
          <?php if ($navDrivingAsSelf): ?>
          <div class="bakery-nav__more-staff">
            <a class="bakery-nav__more-link bakery-nav__more-link--staff" href="<?php echo htmlspecialchars($navStaffHomeHref, ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te($navRole === 'administrator' ? 'nav.driving_admin_home' : 'nav.driving_manager_home'); ?></a>
            <a class="bakery-nav__more-link" href="<?php echo htmlspecialchars($navStaffChangeDriverHref, ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('driver.change_driver'); ?></a>
          </div>
          <?php endif; ?>
          <?php if ($navDriverShowDateToggle): ?>
          <div class="bakery-nav__more-route">
            <?php if ($navClockReady && function_exists('bakery_csrf_field')): ?>
            <form class="bakery-nav__clock bakery-nav__clock--more" method="post" action="<?php echo htmlspecialchars(BASE_URL . 'time_clock.php', ENT_QUOTES, 'UTF-8'); ?>">
              <?php echo bakery_csrf_field(); ?>
              <input type="hidden" name="action" value="<?php echo $navClockOpen ? 'clock_out' : 'clock_in'; ?>">
              <input type="hidden" name="return" value="<?php echo htmlspecialchars($navClockReturn, ENT_QUOTES, 'UTF-8'); ?>">
              <button class="bakery-nav__more-link bakery-nav__more-clock" type="submit"><?php echo htmlspecialchars(bakery_time_clock_nav_label($navClockOpen), ENT_QUOTES, 'UTF-8'); ?></button>
            </form>
            <?php endif; ?>
            <a class="bakery-nav__more-link" href="<?php echo htmlspecialchars($navTomorrowHref, ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.tomorrow_route'); ?></a>
            <div class="bakery-nav__more-choice" role="group" aria-label="<?php bakery_te('nav.data_saver'); ?>">
              <span><?php bakery_te('nav.data_saver'); ?></span>
              <button type="button" data-data-saver="on" aria-pressed="false"><?php bakery_te('driver.data_saver_on'); ?></button>
              <button type="button" data-data-saver="off" aria-pressed="false"><?php bakery_te('driver.data_saver_off'); ?></button>
            </div>
            <div class="bakery-nav__more-choice" role="group" aria-label="<?php bakery_te('nav.maps_app'); ?>">
              <span><?php bakery_te('nav.maps_app'); ?></span>
              <button type="button" data-maps-app="google" aria-pressed="false"><?php bakery_te('driver.maps_app_google'); ?></button>
              <button type="button" data-maps-app="apple" aria-pressed="false"><?php bakery_te('driver.maps_app_apple'); ?></button>
            </div>
          </div>
          <?php endif; ?>
          <?php if ($navDriverShowDateToggle): ?>
          <a class="bakery-nav__more-link bakery-nav__more-link--closeout" href="<?php echo htmlspecialchars($navDriverRouteHref . '&closeout=1#driver-closeout', ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('driver.close_route'); ?></a>
          <?php if ((!empty($driverRouteControls) || !empty($driverPreviewControls)) && empty($driverRouteClosedToday)): ?>
          <button type="button" class="bakery-nav__more-link bakery-nav__more-link--load" data-control="load"><?php bakery_te('driver.load_edit'); ?></button>
          <?php endif; ?>
          <?php if (!empty($driverRouteClosedToday)): ?>
          <a class="bakery-nav__more-link bakery-nav__more-link--reopen" href="<?php echo htmlspecialchars($navDriverRouteHref . '&closeout=1#driver-reopen', ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('driver.reopen_route'); ?></a>
          <?php endif; ?>
          <?php endif; ?>
          <?php if ($navDriverRouteChrome && !$navDriverShowDateToggle): ?>
          <a class="bakery-nav__more-link bakery-nav__more-link--tomorrow-phone" href="<?php echo htmlspecialchars($navTomorrowHref, ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.tomorrow_route'); ?></a>
          <?php endif; ?>
          <a class="bakery-nav__more-link bakery-nav__more-link--survey-phone <?php echo $currentPage === 'survey' ? 'bakery-nav__more-link--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'survey.php', ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.survey_route'); ?></a>
          <a class="bakery-nav__more-link <?php echo $currentPage === 'time_clock' ? 'bakery-nav__more-link--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'time_clock.php', ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.time_clock'); ?></a>
          <a class="bakery-nav__more-link <?php echo $currentPage === 'pack_list' ? 'bakery-nav__more-link--active' : ''; ?>" href="<?php echo htmlspecialchars($navDriverPackHref, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($navPackLabel, ENT_QUOTES, 'UTF-8'); ?></a>
          <a class="bakery-nav__more-link <?php echo $currentPage === 'driver_stops' ? 'bakery-nav__more-link--active' : ''; ?>" href="<?php echo htmlspecialchars($navDriverStopsHref, ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.stops'); ?></a>
          <a class="bakery-nav__more-link <?php echo $currentPage === 'qr_login' ? 'bakery-nav__more-link--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>qr_login.php"><?php bakery_te('nav.customer_login'); ?></a>
          <?php $langSwitchVariant = 'nav'; require __DIR__ . '/language_switch.php'; ?>
          <?php echo $navLogoutForm; ?>
        </div>
      </details>
    </div>
  </div>
</nav>
<?php elseif ($navCraftPreview === 'baker' || ($navRole === 'baker' && !bakery_baker_classic_nav())): ?>
<?php
  $navCraftBakerDate = bakery_baker_nav_workspace_date($_GET['date'] ?? null);
  $navCraftStage = (string)($_GET['stage'] ?? 'mix');
  if (!in_array($navCraftStage, ['mix', 'shape', 'pack'], true)) {
      $navCraftStage = 'mix';
  }
?>
<nav class="bakery-nav bakery-nav--focused bakery-nav--craft-baker" aria-label="<?php bakery_te('nav.baker_day_aria'); ?>">
  <div class="bakery-nav__inner">
    <?php if ($navCraftPreview === 'baker' && function_exists('bakery_csrf_field')): ?>
    <form method="post" action="<?php echo htmlspecialchars(BASE_URL . 'index.php', ENT_QUOTES, 'UTF-8'); ?>">
      <?php echo bakery_csrf_field(); ?>
      <input type="hidden" name="admin_craft_preview" value="exit">
      <button class="bakery-nav__direct" type="submit"><?php bakery_te('nav.craft_admin'); ?></button>
    </form>
    <?php endif; ?>
    <a class="bakery-nav__brand" href="<?php echo htmlspecialchars(BASE_URL . 'baker_day.php?date=' . rawurlencode($navCraftBakerDate), ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.baker_day_short'); ?></a>
    <div class="bakery-nav__groups">
      <?php foreach (['mix' => 'baker_day.stage_mix', 'shape' => 'baker_day.stage_shape', 'pack' => 'baker_day.stage_pack'] as $navCraftKey => $navCraftLabel): ?>
        <?php $navCraftHref = BASE_URL . 'baker_day.php?' . http_build_query(['date' => $navCraftBakerDate, 'stage' => $navCraftKey]); ?>
        <a class="bakery-nav__direct<?php echo $navCraftStage === $navCraftKey ? ' bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars($navCraftHref, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $navCraftStage === $navCraftKey ? ' aria-current="page"' : ''; ?>>
          <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te($navCraftLabel); ?></span>
          <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te($navCraftLabel); ?></span>
        </a>
      <?php endforeach; ?>
      <?php if ($navRole === 'baker'): ?>
      <a class="bakery-nav__direct <?php echo $currentPage === 'counter_orders' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'counter_orders.php?' . http_build_query(['view' => 'pending', 'date' => $navCraftBakerDate]), ENT_QUOTES, 'UTF-8'); ?>">
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.counter_orders'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.counter_orders_short'); ?></span>
      </a>
      <?php
        $navBakerClockOpen = null;
        if (isset($db) && $db instanceof PDO && bakery_time_clock_ready($db) && $navUser) {
            $navBakerClockOpen = bakery_time_clock_open_punch($db, (int)($navUser['id'] ?? 0));
        }
      ?>
      <?php if (function_exists('bakery_csrf_field')): ?>
      <form class="bakery-nav__clock" method="post" action="<?php echo htmlspecialchars(BASE_URL . 'time_clock.php', ENT_QUOTES, 'UTF-8'); ?>">
        <?php echo bakery_csrf_field(); ?>
        <input type="hidden" name="action" value="<?php echo $navBakerClockOpen ? 'clock_out' : 'clock_in'; ?>">
        <input type="hidden" name="return" value="<?php echo htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
        <button class="bakery-nav__clock-btn <?php echo $navBakerClockOpen ? 'bakery-nav__clock-btn--in' : 'bakery-nav__clock-btn--out'; ?>" type="submit">
          <?php echo htmlspecialchars(bakery_time_clock_nav_label($navBakerClockOpen), ENT_QUOTES, 'UTF-8'); ?>
        </button>
      </form>
      <?php endif; ?>
      <?php endif; ?>
      <?php $langSwitchVariant = 'nav'; require __DIR__ . '/language_switch.php'; ?>
      <?php echo $navLogoutForm; ?>
    </div>
  </div>
</nav>
<?php elseif ($navRole === 'baker'): ?>
<?php
  $navBakerHomeDate = bakery_baker_home_delivery_date();
  $navBakerWorkspaceDate = bakery_baker_nav_workspace_date($_GET['date'] ?? null);
  $navBakerOnHomeDate = $navBakerWorkspaceDate === $navBakerHomeDate;
  $navBakerHomeHref = BASE_URL . 'production.php?date=' . rawurlencode($navBakerHomeDate);
  $navBakerWorkspaceHref = BASE_URL . 'production.php?date=' . rawurlencode($navBakerWorkspaceDate);
  $navBakerOrdersHref = BASE_URL . 'counter_orders.php?' . http_build_query([
      'view' => 'pending',
      'date' => $navBakerWorkspaceDate,
  ]);
  $navBakerTabLabel = $navBakerOnHomeDate
      ? bakery_t('nav.baker_today')
      : bakery_t('nav.baker_delivery', ['date' => date('D, M j', strtotime($navBakerWorkspaceDate))]);
  $navBakerTabShort = $navBakerOnHomeDate
      ? bakery_t('nav.baker_today_short')
      : date('M j', strtotime($navBakerWorkspaceDate));
  $navBakerTabAria = $navBakerOnHomeDate ? bakery_t('nav.baker_today') : bakery_baker_delivery_aria($navBakerWorkspaceDate);
  $navBakerKitchenActive = in_array($currentPage, ['baker_mix', 'production', 'pack_list'], true);
?>
<nav class="bakery-nav bakery-nav--focused bakery-nav--baker" aria-label="<?php bakery_te('nav.baker_workspace_aria'); ?>">
  <div class="bakery-nav__inner">
    <a class="bakery-nav__brand" href="<?php echo htmlspecialchars($navBakerHomeHref, ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.baker_today'); ?></a>
    <div class="bakery-nav__groups">
      <a class="bakery-nav__direct <?php echo $navBakerKitchenActive ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars($navBakerWorkspaceHref, ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars($navBakerTabAria, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $navBakerKitchenActive ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php echo htmlspecialchars($navBakerTabLabel, ENT_QUOTES, 'UTF-8'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php echo htmlspecialchars($navBakerTabShort, ENT_QUOTES, 'UTF-8'); ?></span>
      </a>
      <a class="bakery-nav__direct <?php echo $currentPage === 'counter_orders' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars($navBakerOrdersHref, ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php bakery_te('nav.counter_orders'); ?>"<?php echo $currentPage === 'counter_orders' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.counter_orders'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.counter_orders_short'); ?></span>
      </a>
      <?php
        $navBakerClockOpen = null;
        if (isset($db) && $db instanceof PDO && bakery_time_clock_ready($db) && $navUser) {
            $navBakerClockOpen = bakery_time_clock_open_punch($db, (int)($navUser['id'] ?? 0));
        }
      ?>
      <?php if (function_exists('bakery_csrf_field')): ?>
      <form class="bakery-nav__clock" method="post" action="<?php echo htmlspecialchars(BASE_URL . 'time_clock.php', ENT_QUOTES, 'UTF-8'); ?>">
        <?php echo bakery_csrf_field(); ?>
        <input type="hidden" name="action" value="<?php echo $navBakerClockOpen ? 'clock_out' : 'clock_in'; ?>">
        <input type="hidden" name="return" value="<?php echo htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
        <button class="bakery-nav__clock-btn <?php echo $navBakerClockOpen ? 'bakery-nav__clock-btn--in' : 'bakery-nav__clock-btn--out'; ?>" type="submit">
          <?php echo htmlspecialchars(bakery_time_clock_nav_label($navBakerClockOpen), ENT_QUOTES, 'UTF-8'); ?>
        </button>
      </form>
      <?php endif; ?>
      <?php $langSwitchVariant = 'nav'; require __DIR__ . '/language_switch.php'; ?>
      <?php echo $navLogoutForm; ?>
    </div>
  </div>
</nav>
<?php elseif ($navRole === 'cashier'): ?>
<nav class="bakery-nav bakery-nav--focused bakery-nav--cashier" aria-label="<?php bakery_te('nav.cashier_workspace_aria'); ?>">
  <div class="bakery-nav__inner">
    <a class="bakery-nav__brand" href="<?php echo htmlspecialchars(BASE_URL . 'time_clock.php', ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.cashier_workspace'); ?></a>
    <div class="bakery-nav__groups">
      <a class="bakery-nav__direct <?php echo $currentPage === 'time_clock' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'time_clock.php', ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php bakery_te('nav.time_clock'); ?>"<?php echo $currentPage === 'time_clock' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.time_clock'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.time_clock_short'); ?></span>
      </a>
      <a class="bakery-nav__direct <?php echo $currentPage === 'counter_orders' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'counter_orders.php', ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php bakery_te('nav.counter_orders'); ?>"<?php echo $currentPage === 'counter_orders' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.counter_orders'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.counter_orders_short'); ?></span>
      </a>
      <a class="bakery-nav__direct <?php echo $currentPage === 'product_photos' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'product_photos.php', ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php bakery_te('nav.item.product_photos'); ?>"<?php echo $currentPage === 'product_photos' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.item.product_photos'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.product_photos_short'); ?></span>
      </a>
      <a class="bakery-nav__direct <?php echo $currentPage === 'cashier_shop_photos' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'cashier_shop_photos.php', ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php bakery_te('nav.shop_photos'); ?>"<?php echo $currentPage === 'cashier_shop_photos' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.shop_photos'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.shop_photos_short'); ?></span>
      </a>
      <a class="bakery-nav__direct <?php echo $currentPage === 'cashier_add_product' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'cashier_add_product.php', ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php bakery_te('nav.item.cashier_add_product'); ?>"<?php echo $currentPage === 'cashier_add_product' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.item.cashier_add_product'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.cashier_add_product_short'); ?></span>
      </a>
      <?php $langSwitchVariant = 'nav'; require __DIR__ . '/language_switch.php'; ?>
      <?php echo $navLogoutForm; ?>
    </div>
  </div>
</nav>
<?php elseif ($navRole === 'manager'): ?>
<?php
  $navManagerDateRaw = $_GET['date'] ?? date('Y-m-d');
  $navManagerDateObject = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$navManagerDateRaw);
  if (!$navManagerDateObject || $navManagerDateObject->format('Y-m-d') !== (string)$navManagerDateRaw) {
      $navManagerDateObject = new DateTimeImmutable('today');
  }
  $navManagerDate = $navManagerDateObject->format('Y-m-d');
  $navManagerView = strtolower(trim((string)($_GET['view'] ?? 'today')));
  if (!in_array($navManagerView, ['today', 'routes', 'kitchen', 'missed'], true)) {
      $navManagerView = 'today';
  }
  $navManagerHref = static function (string $view) use ($navManagerDate): string {
      return BASE_URL . 'manager.php?date=' . rawurlencode($navManagerDate) . '&view=' . rawurlencode($view);
  };
  /*
   * Managers stay in their dated four-tab workspace for normal work. More is
   * intentionally limited to the specialist screens that supervise drivers,
   * production, packing, loading, and operating-day closeout — not the full
   * customer, billing, catalog, and admin catalogue.
   */
  $navManagerToolGroups = [
      [
          'label' => bakery_t('nav.group.delivery'),
          'items' => [
              ['href' => 'delivery_manager.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.delivery_manager')],
              ['href' => 'driver_assignment.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.driver_assignment')],
              ['href' => 'route_manager.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.route_manager')],
              ['href' => 'route_summary.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.route_summary')],
              ['href' => 'route_health.php', 'label' => bakery_t('nav.item.route_health')],
              ['href' => 'delivery_manager_review.php', 'label' => bakery_t('nav.item.delivery_manager_review')],
              ['href' => 'route_photo_journey.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.route_photo_journey')],
              ['href' => 'driver_reports.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.driver_reports')],
              ['href' => 'route_closeout.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.route_closeout')],
              ['href' => 'drivers.php', 'label' => bakery_t('nav.item.drivers')],
              ['href' => 'standing_routes.php', 'label' => bakery_t('nav.item.standing_routes')],
              ['href' => 'route_analysis.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.route_analysis')],
              ['href' => 'driver.php?change_driver=1&date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.driver')],
          ],
      ],
      [
          'label' => bakery_t('nav.group.production'),
          'items' => [
              ['href' => 'production_manager.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.production_manager')],
              ['href' => 'production_center.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.production_center')],
              ['href' => 'product_manager_plan.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.product_manager_plan')],
              ['href' => 'production.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.production')],
              ['href' => 'pack_list.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.pack_list')],
              ['href' => 'inventory.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.inventory')],
              ['href' => 'driver_load.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.driver_load')],
              ['href' => 'ingredient_requirements.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.ingredient_requirements')],
          ],
      ],
      [
          'label' => bakery_t('nav.group.workday'),
          'items' => [
              ['href' => 'counter_orders.php?view=pending', 'label' => bakery_t('nav.counter_orders')],
              ['href' => 'time_clock.php', 'label' => bakery_t('nav.item.time_clock')],
              ['href' => 'daily_run.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.daily_run')],
              ['href' => 'daily_brief.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.daily_brief')],
              ['href' => 'index.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.index')],
              ['href' => 'daily_orders.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.daily_orders')],
              ['href' => 'planning_console.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.planning_console')],
              ['href' => 'special_orders.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.special_orders')],
              ['href' => 'cashier_shop_photos.php?date=' . rawurlencode($navManagerDate), 'label' => bakery_t('nav.item.cashier_shop_photos')],
          ],
      ],
  ];
  $navManagerOnHome = $currentPage === 'manager';
?>
<nav class="bakery-nav bakery-nav--focused bakery-nav--manager" aria-label="<?php bakery_te('nav.manager_workspace_aria'); ?>">
  <div class="bakery-nav__inner">
    <a class="bakery-nav__brand<?php echo $navManagerOnHome && $navManagerView === 'today' ? ' bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars($navManagerHref('today'), ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.manager_today'); ?></a>
    <div class="bakery-nav__groups">
      <a class="bakery-nav__direct <?php echo $navManagerOnHome && $navManagerView === 'today' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars($navManagerHref('today'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $navManagerOnHome && $navManagerView === 'today' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.manager_today'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.manager_today_short'); ?></span>
      </a>
      <a class="bakery-nav__direct <?php echo $navManagerOnHome && $navManagerView === 'routes' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars($navManagerHref('routes'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $navManagerOnHome && $navManagerView === 'routes' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.manager_routes'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.manager_routes_short'); ?></span>
      </a>
      <a class="bakery-nav__direct <?php echo $navManagerOnHome && $navManagerView === 'kitchen' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars($navManagerHref('kitchen'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $navManagerOnHome && $navManagerView === 'kitchen' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.manager_kitchen'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.manager_kitchen_short'); ?></span>
      </a>
      <a class="bakery-nav__direct <?php echo $navManagerOnHome && $navManagerView === 'missed' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars($navManagerHref('missed'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $navManagerOnHome && $navManagerView === 'missed' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.manager_missed'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.manager_missed_short'); ?></span>
      </a>
      <a class="bakery-nav__direct <?php echo $currentPage === 'time_clock' ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'time_clock.php', ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php bakery_te('nav.item.time_clock'); ?>"<?php echo $currentPage === 'time_clock' ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.item.time_clock'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.time_clock_short'); ?></span>
      </a>
      <details class="bakery-nav__more<?php echo ((!$navManagerOnHome && $currentPage !== 'time_clock') || $currentPage === 'survey') ? ' bakery-nav__more--active' : ''; ?>">
        <summary class="bakery-nav__direct bakery-nav__more-toggle" aria-label="<?php bakery_te('nav.manager_more_aria'); ?>">
          <span class="bakery-nav__label-full" aria-hidden="true"><?php bakery_te('nav.more'); ?></span>
          <span class="bakery-nav__label-short" aria-hidden="true"><?php bakery_te('nav.more_short'); ?></span>
        </summary>
        <div class="bakery-nav__more-sheet bakery-nav__more-sheet--manager" data-nav-popover>
          <div class="bakery-nav__more-quick">
          <?php if ($navStaffOwnDriverId > 0): ?>
          <a class="bakery-nav__more-link bakery-nav__more-link--staff" href="<?php echo htmlspecialchars($navStaffMyRouteHref, ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.my_route'); ?></a>
          <?php endif; ?>
          <a class="bakery-nav__more-link<?php echo $currentPage === 'survey' ? ' bakery-nav__more-link--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'survey.php', ENT_QUOTES, 'UTF-8'); ?>"<?php echo $currentPage === 'survey' ? ' aria-current="page"' : ''; ?>><?php bakery_te('nav.survey_route'); ?></a>
          <button type="button" class="bakery-nav__more-link bakery-nav__more-link--photo" data-open-store-photo>&#128247; <?php bakery_te('store_photo.menu_cta'); ?></button>
          <?php if (function_exists('bakery_sandbox_home_for_user') && bakery_sandbox_home_for_user($navUser)): ?>
          <a class="bakery-nav__more-link<?php echo $currentPage === 'sandbox' ? ' bakery-nav__more-link--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'sandbox.php', ENT_QUOTES, 'UTF-8'); ?>"<?php echo $currentPage === 'sandbox' ? ' aria-current="page"' : ''; ?>><?php bakery_te('nav.item.sandbox'); ?></a>
          <?php endif; ?>
          </div>
          <div class="bakery-nav__more-columns">
          <?php foreach ($navManagerToolGroups as $group): ?>
            <div class="bakery-nav__more-column">
              <p class="bakery-nav__more-group"><?php echo htmlspecialchars((string)$group['label'], ENT_QUOTES, 'UTF-8'); ?></p>
              <?php foreach ($group['items'] as $item): ?>
              <a class="bakery-nav__more-link" href="<?php echo htmlspecialchars(BASE_URL . $item['href'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string)$item['label'], ENT_QUOTES, 'UTF-8'); ?></a>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>
          </div>
          <div class="bakery-nav__more-account">
            <?php $langSwitchVariant = 'nav'; require __DIR__ . '/language_switch.php'; ?>
            <?php echo $navLogoutForm; ?>
          </div>
        </div>
      </details>
    </div>
    <?php if (function_exists('bakery_staff_alerts_role_eligible') && function_exists('bakery_staff_alerts_nav_html') && bakery_staff_alerts_role_eligible($navUser)): ?>
      <?php echo bakery_staff_alerts_nav_html(); ?>
    <?php endif; ?>
  </div>
</nav>
<?php elseif ($navRole === 'sales'): ?>
<nav class="bakery-nav bakery-nav--focused bakery-nav--sales" aria-label="<?php bakery_te('nav.sales_workspace_aria'); ?>">
  <div class="bakery-nav__inner">
    <a class="bakery-nav__brand" href="<?php echo htmlspecialchars(BASE_URL . 'sales_home.php', ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.sales_workspace'); ?></a>
    <div class="bakery-nav__groups">
      <?php foreach (bakery_sales_nav_items() as $salesItem): ?>
        <?php
          $salesHref = (string)($salesItem['href'] ?? '');
          $salesPage = bakery_navigation_item_page_key($salesItem);
          $salesActive = bakery_nav_is_active($salesItem, $currentPage);
          $salesShortKey = 'nav.sales_short.' . $salesPage;
          $salesShort = bakery_t($salesShortKey);
          if ($salesShort === $salesShortKey) {
              $salesShort = (string)($salesItem['label'] ?? '');
          }
        ?>
      <a class="bakery-nav__direct <?php echo $salesActive ? 'bakery-nav__direct--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . $salesHref, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $salesActive ? ' aria-current="page"' : ''; ?>>
        <span class="bakery-nav__label-full" aria-hidden="true"><?php echo htmlspecialchars((string)($salesItem['label'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
        <span class="bakery-nav__label-short" aria-hidden="true"><?php echo htmlspecialchars($salesShort, ENT_QUOTES, 'UTF-8'); ?></span>
      </a>
      <?php endforeach; ?>
      <?php $langSwitchVariant = 'nav'; require __DIR__ . '/language_switch.php'; ?>
      <?php echo $navLogoutForm; ?>
    </div>
  </div>
</nav>
<?php else: ?>
<?php
  $navSections = bakery_navigation_sections_for_role($navRole);
  $navAdminMode = 'full';
  if ($navRole === 'administrator') {
      $navAdminMode = bakery_admin_workspace_mode();
      $navSections = bakery_admin_workspace_filter_sections($navSections, $navAdminMode);
  }
  $navBrandHref = BASE_URL . ($navRole === 'administrator' ? bakery_admin_workspace_mode_home($navAdminMode) : 'index.php');
  $navDisplayName = htmlspecialchars((string)($navUser['display_name'] ?? bakery_t('common.staff')), ENT_QUOTES, 'UTF-8');
  $navRoleLabel = htmlspecialchars(function_exists('bakery_navigation_role_label') ? bakery_navigation_role_label($navRole) : $navRole, ENT_QUOTES, 'UTF-8');
  $navOpsLogoutForm = function_exists('bakery_csrf_field')
      ? '<form class="bakery-nav__logout" method="post" action="' . $navLogoutAction . '">'
          . bakery_csrf_field()
          . '<button class="bakery-nav__logout-btn" type="submit">' . htmlspecialchars(bakery_t('common.log_out'), ENT_QUOTES, 'UTF-8') . '</button></form>'
      : '';
?>
<nav class="bakery-nav bakery-nav--ops" data-drawer-breakpoint="1180" aria-label="<?php bakery_te('nav.ops_workspace_aria'); ?>">
  <div class="bakery-nav__inner">
    <a class="bakery-nav__brand" href="<?php echo htmlspecialchars($navBrandHref, ENT_QUOTES, 'UTF-8'); ?>">
      <span class="bakery-nav__brand-full"><?php bakery_te('nav.brand_full'); ?></span>
      <span class="bakery-nav__brand-short"><?php bakery_te('nav.brand_short'); ?></span>
    </a>
    <?php if ($navRole === 'administrator') { echo bakery_admin_workspace_mode_switch_html(); } ?>
    <?php if ($navAdminMode === 'full'): ?>
    <a class="bakery-nav__manager-shortcut<?php echo $currentPage === 'manager' ? ' bakery-nav__manager-shortcut--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>manager.php"<?php echo $currentPage === 'manager' ? ' aria-current="page"' : ''; ?>>
      <span class="bakery-nav__label-full"><?php bakery_te('nav.manager_mode'); ?></span>
      <span class="bakery-nav__label-short"><?php bakery_te('nav.manager_mode_short'); ?></span>
    </a>
    <a class="bakery-nav__route-shortcut" href="<?php echo htmlspecialchars($navStaffOwnDriverId > 0 ? $navStaffMyRouteHref : BASE_URL . 'driver.php?change_driver=1', ENT_QUOTES, 'UTF-8'); ?>">
      <span class="bakery-nav__label-full"><?php bakery_te('nav.my_route'); ?></span>
      <span class="bakery-nav__label-short"><?php bakery_te('nav.my_route_short'); ?></span>
    </a>
    <a class="bakery-nav__billing-shortcut<?php echo $currentPage === 'billing_center' ? ' bakery-nav__billing-shortcut--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>billing_center.php?panel=invoices"<?php echo $currentPage === 'billing_center' ? ' aria-current="page"' : ''; ?>>
      <span class="bakery-nav__label-full"><?php bakery_te('nav.billing_shortcut'); ?></span>
      <span class="bakery-nav__label-short"><?php bakery_te('nav.billing_shortcut_short'); ?></span>
    </a>
    <?php if ($navRole === 'administrator'): ?>
    <a class="bakery-nav__staff-shortcut<?php echo $currentPage === 'users' ? ' bakery-nav__staff-shortcut--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>users.php"<?php echo $currentPage === 'users' ? ' aria-current="page"' : ''; ?>>
      <span class="bakery-nav__label-full"><?php bakery_te('nav.item.users'); ?></span>
      <span class="bakery-nav__label-short"><?php bakery_te('nav.staff_short'); ?></span>
    </a>
    <?php if ($navCraftAllowed): ?>
    <a class="bakery-nav__route-shortcut<?php echo $currentPage === 'baker_day' ? ' bakery-nav__route-shortcut--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . 'baker_day.php?date=' . rawurlencode(bakery_baker_home_delivery_date()), ENT_QUOTES, 'UTF-8'); ?>">
      <span class="bakery-nav__label-full"><?php bakery_te('nav.baker_day'); ?></span>
      <span class="bakery-nav__label-short"><?php bakery_te('nav.baker_day_short'); ?></span>
    </a>
    <?php endif; ?>
    <?php endif; ?>
    <?php if (function_exists('bakery_staff_alerts_role_eligible') && function_exists('bakery_staff_alerts_nav_html') && bakery_staff_alerts_role_eligible($navUser)): ?>
      <?php echo bakery_staff_alerts_nav_html(); ?>
    <?php endif; ?>
    <?php else: ?>
    <?php foreach (bakery_admin_workspace_mode_shortcuts($navAdminMode) as $navModeShortcut): ?>
    <?php $navModeShortcutActive = $currentPage === $navModeShortcut['page']; ?>
    <a class="bakery-nav__route-shortcut bakery-nav__route-shortcut--compact<?php echo $navModeShortcutActive ? ' bakery-nav__route-shortcut--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . $navModeShortcut['href'], ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars($navModeShortcut['label'], ENT_QUOTES, 'UTF-8'); ?>" title="<?php echo htmlspecialchars($navModeShortcut['label'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo $navModeShortcutActive ? ' aria-current="page"' : ''; ?>>
      <span class="bakery-nav__label-full" aria-hidden="true"><?php echo htmlspecialchars($navModeShortcut['label'], ENT_QUOTES, 'UTF-8'); ?></span>
      <span class="bakery-nav__label-short" aria-hidden="true"><?php echo htmlspecialchars($navModeShortcut['short'], ENT_QUOTES, 'UTF-8'); ?></span>
    </a>
    <?php endforeach; ?>
    <?php endif; ?>
    <button class="bakery-nav__menu-toggle" type="button" aria-controls="bakeryWorkspaceMenu" aria-expanded="false">
      <span class="bakery-nav__menu-toggle-icon" aria-hidden="true">&#9776;</span>
      <span class="bakery-nav__menu-toggle-open"><?php bakery_te('common.menu'); ?></span>
      <span class="bakery-nav__menu-toggle-close"><?php bakery_te('common.close'); ?></span>
    </button>
    <div class="bakery-nav__drawer" id="bakeryWorkspaceMenu">
      <div class="bakery-nav__account">
        <div class="bakery-nav__account-meta">
          <span class="bakery-nav__account-name"><?php echo $navDisplayName; ?></span>
          <span class="bakery-nav__account-role"><?php echo $navRoleLabel; ?><?php
            if ($navRole === 'administrator' && $navAdminMode !== 'full') {
                echo ' · ' . htmlspecialchars(bakery_t('mode.' . $navAdminMode), ENT_QUOTES, 'UTF-8');
            }
          ?></span>
        </div>
        <?php if ($navCraftAllowed && function_exists('bakery_csrf_field')): ?>
        <div class="bakery-nav__craft">
          <a href="<?php echo htmlspecialchars(BASE_URL . 'baker_day.php?date=' . rawurlencode(bakery_baker_home_delivery_date()), ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.baker_day'); ?></a>
          <?php if ($navCraftDrivers !== []): ?>
          <form method="post" action="<?php echo htmlspecialchars(BASE_URL . 'driver.php', ENT_QUOTES, 'UTF-8'); ?>">
            <?php echo bakery_csrf_field(); ?>
            <input type="hidden" name="admin_craft_preview" value="driver">
            <input type="hidden" name="date" value="<?php echo htmlspecialchars($navCraftDate, ENT_QUOTES, 'UTF-8'); ?>">
            <label for="nav-craft-driver"><?php bakery_te('nav.drive_as'); ?></label>
            <select id="nav-craft-driver" name="driver_id" required>
              <?php foreach ($navCraftDrivers as $navCraftDriver): ?>
                <option value="<?php echo (int)$navCraftDriver['id']; ?>"><?php echo htmlspecialchars($navCraftDriver['name'], ENT_QUOTES, 'UTF-8'); ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit"><?php bakery_te('nav.drive_as_go'); ?></button>
          </form>
          <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php $langSwitchVariant = 'nav'; require __DIR__ . '/language_switch.php'; ?>
        <?php echo $navOpsLogoutForm; ?>
      </div>
      <div class="bakery-nav__find" data-nav-find>
        <input class="bakery-nav__find-input" type="search" autocomplete="off" spellcheck="false" enterkeyhint="go" placeholder="<?php bakery_te('nav.find_page'); ?>" aria-label="<?php bakery_te('nav.find_page'); ?>" aria-controls="bakeryNavFindResults" aria-expanded="false" data-nav-find-input>
        <div class="bakery-nav__find-results" id="bakeryNavFindResults" data-nav-popover data-nav-find-results data-empty="<?php bakery_te('nav.find_page_none'); ?>" hidden></div>
      </div>
      <?php
        $navUsageLegend = '<div class="bakery-nav__usage-legend" aria-label="'
          . htmlspecialchars(bakery_t('nav.usage.legend_aria'), ENT_QUOTES, 'UTF-8')
          . '">';
        foreach (bakery_navigation_usage_levels() as $usageLevel) {
            $navUsageLegend .= '<span class="bakery-nav__usage-swatch bakery-nav__usage-swatch--'
              . htmlspecialchars($usageLevel, ENT_QUOTES, 'UTF-8')
              . '" title="'
              . htmlspecialchars(bakery_navigation_usage_description($usageLevel), ENT_QUOTES, 'UTF-8')
              . '"></span>';
        }
        $navUsageLegend .= '</div>';
      ?>
      <div class="bakery-nav__usage-legend-slot bakery-nav__usage-legend-slot--drawer">
        <?php echo $navUsageLegend; ?>
      </div>
      <div class="bakery-nav__groups">
        <?php foreach ($navSections as $section): ?>
        <?php $navSectionId = 'bakery-nav-section-' . preg_replace('/[^a-z0-9_-]+/i', '-', (string)$section['key']); ?>
        <section class="bakery-nav__section bakery-nav__section--<?php echo htmlspecialchars((string)$section['key'], ENT_QUOTES, 'UTF-8'); ?>" aria-labelledby="<?php echo htmlspecialchars($navSectionId, ENT_QUOTES, 'UTF-8'); ?>">
          <div class="bakery-nav__section-header" id="<?php echo htmlspecialchars($navSectionId, ENT_QUOTES, 'UTF-8'); ?>">
            <span class="bakery-nav__section-label"><?php echo htmlspecialchars($section['label'], ENT_QUOTES, 'UTF-8'); ?></span>
            <span class="bakery-nav__section-description"><?php echo htmlspecialchars($section['description'], ENT_QUOTES, 'UTF-8'); ?></span>
          </div>
          <div class="bakery-nav__section-groups">
          <?php foreach ($section['groups'] as $group): ?>
        <?php
          $groupActive = false;
          foreach ($group['items'] as $item) {
              if (bakery_nav_is_active($item, $currentPage)) {
                  $groupActive = true;
                  break;
              }
          }
          $navGroupKey = (string)($group['key'] ?? '');
          $navGroupClass = 'bakery-nav__group';
          if ($navGroupKey === 'mode_focus' || $navGroupKey === 'mode_more') {
              $navGroupClass .= ' bakery-nav__group--' . $navGroupKey;
          }
          if ($groupActive) {
              $navGroupClass .= ' bakery-nav__group--active';
          }
        ?>
        <details class="<?php echo htmlspecialchars($navGroupClass, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $navGroupKey === 'mode_focus' ? ' open' : ''; ?>>
          <summary><?php echo htmlspecialchars($group['label'], ENT_QUOTES, 'UTF-8'); ?></summary>
          <div class="bakery-nav__panel<?php echo count($group['items']) > 8 ? ' bakery-nav__panel--wide' : ''; ?>" data-nav-popover>
            <div class="bakery-nav__usage-legend-slot bakery-nav__usage-legend-slot--panel">
              <?php echo $navUsageLegend; ?>
            </div>
            <?php foreach ($group['items'] as $item): ?>
            <?php
              $itemActive = bakery_nav_is_active($item, $currentPage);
              $itemUsage = bakery_navigation_normalize_usage($item['usage'] ?? 'moderate');
            ?>
            <a class="bakery-nav__item bakery-nav__item--usage-<?php echo htmlspecialchars($itemUsage, ENT_QUOTES, 'UTF-8'); ?> <?php echo $itemActive ? 'bakery-nav__item--active' : ''; ?>" href="<?php echo htmlspecialchars(BASE_URL . $item['href'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo $itemActive ? ' aria-current="page"' : ''; ?> data-usage="<?php echo htmlspecialchars($itemUsage, ENT_QUOTES, 'UTF-8'); ?>" title="<?php echo htmlspecialchars(bakery_navigation_usage_description($itemUsage), ENT_QUOTES, 'UTF-8'); ?>">
              <span class="bakery-nav__usage-mark" aria-hidden="true"></span>
              <span class="bakery-nav__item-copy">
                <span class="bakery-nav__item-label"><?php echo htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                <span class="bakery-nav__item-description"><?php echo htmlspecialchars($item['description'], ENT_QUOTES, 'UTF-8'); ?></span>
              </span>
            </a>
            <?php endforeach; ?>
          </div>
        </details>
          <?php endforeach; ?>
          </div>
        </section>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <button class="bakery-nav__backdrop" type="button" tabindex="-1" aria-label="<?php bakery_te('common.close_menu'); ?>" hidden></button>
</nav>
<script>
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('.bakery-nav:not(.bakery-nav--focused)').forEach(function (nav) {
    var menuToggle = nav.querySelector('.bakery-nav__menu-toggle');
    var backdrop = nav.querySelector('.bakery-nav__backdrop');
    var groups = Array.prototype.slice.call(nav.querySelectorAll('.bakery-nav__group'));

    function closeGroups(except) {
      groups.forEach(function (group) {
        if (group !== except) {
          group.removeAttribute('open');
        }
      });
    }

    function setMenuOpen(isOpen) {
      nav.classList.toggle('bakery-nav--menu-open', isOpen);
      document.body.classList.toggle('bakery-nav-drawer-open', isOpen);
      if (menuToggle) {
        menuToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
      }
      if (backdrop) {
        if (isOpen) {
          backdrop.removeAttribute('hidden');
        } else {
          backdrop.setAttribute('hidden', 'hidden');
        }
      }
      if (!isOpen) {
        closeGroups();
      }
    }

    function closeMenu() {
      setMenuOpen(false);
    }

    groups.forEach(function (group) {
      group.addEventListener('toggle', function () {
        if (group.open) {
          closeGroups(group);
        }
      });
    });

    if (menuToggle) {
      menuToggle.addEventListener('click', function () {
        setMenuOpen(!nav.classList.contains('bakery-nav--menu-open'));
      });
    }

    if (backdrop) {
      backdrop.addEventListener('click', closeMenu);
    }

    nav.addEventListener('click', function (event) {
      if (event.target.closest('.bakery-nav__item')) {
        closeMenu();
      }
    });

    document.addEventListener('click', function (event) {
      if (!nav.contains(event.target)) {
        closeMenu();
      }
    });

    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') {
        closeMenu();
      }
    });

    window.addEventListener('resize', function () {
      var breakpoint = parseInt(nav.getAttribute('data-drawer-breakpoint') || '1180', 10);
      if (window.innerWidth > breakpoint) {
        closeMenu();
      }
    });
  });
});
</script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('[data-nav-tools-sheet]').forEach(function (sheet) {
    var input = sheet.querySelector('[data-nav-tools-filter]');
    var links = Array.prototype.slice.call(sheet.querySelectorAll('[data-nav-tool-label]'));
    if (!input || !links.length) {
      return;
    }
    input.addEventListener('input', function () {
      var q = String(input.value || '').trim().toLowerCase();
      links.forEach(function (link) {
        var hay = link.getAttribute('data-nav-tool-label') || '';
        link.hidden = q !== '' && hay.indexOf(q) === -1;
      });
    });
  });
});
</script>
<?php endif; ?>
<script defer src="<?php echo htmlspecialchars(function_exists('bakery_asset_href') ? bakery_asset_href('includes/nav_menus.js') : BASE_URL . 'includes/nav_menus.js', ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php require __DIR__ . '/store_photo_quick.php'; ?>
