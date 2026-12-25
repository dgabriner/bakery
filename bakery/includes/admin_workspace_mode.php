<?php
/**
 * Administrator workspace modes.
 *
 * Full Admin keeps the whole app. Driver Manager and Production Manager
 * keep the screens for that job and send every other staff screen home.
 * The bar shows the daily job. Every other screen that job still opens
 * stays in More. This is a view for the administrator login. It does not
 * change other roles, and it does not remove the ability to switch back.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

function bakery_admin_workspace_modes(): array
{
    return ['full', 'driver', 'production'];
}

function bakery_admin_workspace_mode_normalize(string $mode): string
{
    $mode = strtolower(trim($mode));
    return in_array($mode, bakery_admin_workspace_modes(), true) ? $mode : 'full';
}

function bakery_admin_workspace_mode_is_admin(): bool
{
    return function_exists('bakery_user_has_role') && bakery_user_has_role(['administrator']);
}

function bakery_admin_workspace_mode(): string
{
    if (!bakery_admin_workspace_mode_is_admin()) {
        return 'full';
    }
    return bakery_admin_workspace_mode_normalize((string)($_SESSION['admin_workspace_mode'] ?? 'full'));
}

/**
 * True when the request comes from a computer, not a phone or tablet. It uses
 * the same user-agent check as the request log (Sec-CH-UA-Mobile first).
 * An unknown device counts as a phone, so a command line keeps the old home.
 *
 * @param array<string,mixed>|null $server
 */
function bakery_admin_request_is_computer(?array $server = null): bool
{
    $server = $server ?? $_SERVER;
    if (trim((string)($server['HTTP_SEC_CH_UA_MOBILE'] ?? '')) === '?1') {
        return false;
    }
    if (function_exists('bakery_request_log_client')) {
        return bakery_request_log_client($server)['device'] === 'desktop';
    }
    $ua = (string)($server['HTTP_USER_AGENT'] ?? '');
    return $ua !== ''
        && preg_match('/Mobile|Android|iPhone|iPad|iPod|Tablet|bot|crawl|spider|curl|wget|headless/i', $ua) !== 1
        && preg_match('/Windows|Macintosh|Mac OS X|Linux|CrOS/i', $ua) === 1;
}

/**
 * Full Admin's home is the Planning Console on a computer and the
 * Operations Dashboard on a phone, where the console's grid does not fit.
 */
function bakery_admin_workspace_mode_home(string $mode, ?array $server = null): string
{
    $mode = bakery_admin_workspace_mode_normalize($mode);
    if ($mode === 'driver') {
        // Plan against actual, route suggestions, and the day's delivery steps.
        return 'delivery_manager.php';
    }
    if ($mode === 'production') {
        return 'standing_orders_manager.php';
    }
    return bakery_admin_request_is_computer($server) ? 'planning_console.php' : 'index.php';
}

/**
 * Screens the administrator keeps while a focused mode is on.
 * Companion scripts are the saves and photo calls those screens already make.
 *
 * @return list<string>
 */
function bakery_admin_workspace_mode_pages(string $mode): array
{
    $mode = bakery_admin_workspace_mode_normalize($mode);
    if ($mode === 'full') {
        return [];
    }
    $shared = [
        'logout.php',
        'login_audit_api.php',
        'client_error_api.php',
        'time_clock.php',
        'text_comms.php',
        'text_comms_api.php',
        'text_media.php',
        'survey.php',
        'customers.php',
        'customer_record.php',
        'customer_schedule.php',
        // The Planning Console and the saves its cells make.
        'planning_console.php',
        'daily_orders_api.php',
        'standing_orders_manager_api.php',
        // The Daily Run spine is part of both jobs: Production confirms demand
        // and commits the plan there, Delivery closes the day there.
        'daily_run.php',
        'daily_run_api.php',
        // The floating Photo button is drawn on every staff page. These are its
        // ping and save calls, so a photo taken in a focused mode still saves.
        'driver_session_ping.php',
        'upload_driver_photo.php',
        'upload_shop_photo.php',
        'driver_photo.php',
        // The local "Sync to staging" control polls this on every page.
        'auto_push_api.php',
    ];
    if ($mode === 'driver') {
        return array_values(array_unique(array_merge($shared, [
            // Bakery Manager renders the same cards for both roles (manager views P8).
            'manager.php',
            'delivery_manager.php',
            'route_manager.php',
            'route_summary.php',
            'route_health.php',
            'delivery_manager_review.php',
            'route_photo_journey.php',
            'driver_reports.php',
            'route_closeout.php',
            'route_analysis.php',
            'daily_route.php',
            // Driver Assignment opens the dated order for a stop.
            'daily_orders.php',
            'driver_assignment.php',
            'standing_routes.php',
            'drivers.php',
            'driver.php',
            'driver_stops.php',
            'driver_list.php',
            'driver_load.php',
            'driver_photo.php',
            'upload_driver_photo.php',
            'get_driver_orders.php',
            'get_customer_order_details.php',
            'complete_delivery.php',
            'driver_session_ping.php',
            'global_gps_handler.php',
            'map.php',
            'call_headquarters.php',
            'zones.php',
            'customer_routes.php',
        ])));
    }
    return array_values(array_unique(array_merge($shared, [
        'manager.php',
        'standing_orders_manager.php',
        'standing_orders_manager_api.php',
        'standing_routes.php',
        'daily_orders.php',
        'daily_orders_api.php',
        'special_orders.php',
        'zazie_weekly_sheet.php',
        'product_distribution.php',
        'production.php',
        'production_manager.php',
        'production_center.php',
        'product_manager_plan.php',
        'ingredient_requirements.php',
        // Ingredient planning links to the recipe setup it reads.
        'formulas.php',
        'ingredients.php',
        'dough_types.php',
        'baker_mix.php',
        'pack_list.php',
        'inventory.php',
        'driver_load.php',
        'pan_dulce_quantities.php',
        'counter_orders.php',
    ])));
}

function bakery_admin_workspace_mode_allows(string $mode, string $script): bool
{
    $mode = bakery_admin_workspace_mode_normalize($mode);
    if ($mode === 'full') {
        return true;
    }
    $script = strtolower(basename($script));
    return in_array($script, bakery_admin_workspace_mode_pages($mode), true);
}

/**
 * True when the current administrator mode opens this link. Use it before
 * drawing a link, so a focused mode does not show a step it would refuse.
 * Links to other sites, anchors and empty links count as allowed.
 */
function bakery_admin_workspace_mode_allows_href(string $href): bool
{
    $mode = bakery_admin_workspace_mode();
    if ($mode === 'full') {
        return true;
    }
    $href = trim($href);
    if ($href === '' || $href[0] === '#') {
        return true;
    }
    $parts = parse_url($href);
    if (!is_array($parts)) {
        return true;
    }
    if (isset($parts['host']) && strcasecmp((string)$parts['host'], (string)($_SERVER['HTTP_HOST'] ?? '')) !== 0) {
        return true;
    }
    $path = (string)($parts['path'] ?? '');
    if ($path === '' || substr(strtolower($path), -4) !== '.php') {
        return true;
    }
    return bakery_admin_workspace_mode_allows($mode, $path);
}

/**
 * Name for a mode on the switch, the menu and notices.
 * Delivery mode uses the name of its home screen, so the pill, the menu
 * and the page title say the same thing.
 */
function bakery_admin_workspace_mode_label(string $mode, bool $short = false): string
{
    $mode = bakery_admin_workspace_mode_normalize($mode);
    $text = static function (string $key, string $fallback): string {
        if (!function_exists('bakery_t')) {
            return $fallback;
        }
        $value = bakery_t($key);
        return $value === $key ? $fallback : $value;
    };
    if ($mode === 'driver') {
        return $short
            ? $text('mode.bar.delivery_manager', 'Delivery')
            : $text('nav.item.delivery_manager', 'Delivery Manager');
    }
    return $short
        ? $text('mode.' . $mode . '_short', ucfirst($mode))
        : $text('mode.' . $mode, ucfirst($mode));
}

/**
 * @param list<array<string, mixed>> $sections
 * @return list<array<string, mixed>>
 */
function bakery_admin_workspace_filter_sections(array $sections, string $mode): array
{
    $mode = bakery_admin_workspace_mode_normalize($mode);
    if ($mode === 'full') {
        return $sections;
    }
    $filtered = [];
    foreach ($sections as $section) {
        $groups = [];
        foreach ($section['groups'] ?? [] as $group) {
            $items = [];
            foreach ($group['items'] ?? [] as $item) {
                if (bakery_admin_workspace_item_visible($mode, $item)) {
                    $items[] = $item;
                }
            }
            if ($items === []) {
                continue;
            }
            $group['items'] = $items;
            $groups[] = $group;
        }
        if ($groups === []) {
            continue;
        }
        $section['groups'] = $groups;
        $filtered[] = $section;
    }
    return bakery_admin_workspace_mode_simplify_menu($filtered, $mode);
}

/**
 * Scripts that stay on the bar for a focused mode. They stay openable.
 * They are left out of More so the same link is not listed twice.
 *
 * @return list<string>
 */
function bakery_admin_workspace_mode_focus_scripts(string $mode): array
{
    $mode = bakery_admin_workspace_mode_normalize($mode);
    if ($mode === 'driver') {
        return [
            'delivery_manager.php',
            'route_manager.php',
            'driver_assignment.php',
            'route_health.php',
            'delivery_manager_review.php',
            'driver.php',
        ];
    }
    if ($mode === 'production') {
        return [
            'standing_orders_manager.php',
            'daily_orders.php',
            'production_manager.php',
            'production_center.php',
            'pack_list.php',
        ];
    }
    return [];
}

/**
 * More opens with the next tools for the job, then the rest of the catalog.
 *
 * @return list<string>
 */
function bakery_admin_workspace_mode_more_lead(string $mode): array
{
    $mode = bakery_admin_workspace_mode_normalize($mode);
    if ($mode === 'driver') {
        return [
            'planning_console.php',
            'text_comms.php',
            'drivers.php',
            'route_closeout.php',
            'driver_load.php',
        ];
    }
    if ($mode === 'production') {
        return [
            'planning_console.php',
            'special_orders.php',
            'counter_orders.php',
            'product_manager_plan.php',
            'ingredient_requirements.php',
            'production.php',
        ];
    }
    return [];
}

function bakery_admin_workspace_item_script(array $item): string
{
    $href = (string)($item['href'] ?? '');
    if (function_exists('bakery_navigation_script_basename')) {
        return bakery_navigation_script_basename($href);
    }
    $path = parse_url($href, PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        $path = $href;
    }
    return strtolower(basename($path));
}

/**
 * One More group for a focused mode. Page access is unchanged.
 *
 * @param list<array<string, mixed>> $sections
 * @return list<array<string, mixed>>
 */
function bakery_admin_workspace_mode_simplify_menu(array $sections, string $mode): array
{
    $focus = bakery_admin_workspace_mode_focus_scripts($mode);
    if ($focus === []) {
        return $sections;
    }
    $pool = [];
    $seenHref = [];
    foreach ($sections as $section) {
        foreach ($section['groups'] ?? [] as $group) {
            foreach ($group['items'] ?? [] as $item) {
                $href = (string)($item['href'] ?? '');
                if ($href === '' || isset($seenHref[$href])) {
                    continue;
                }
                $seenHref[$href] = true;
                $pool[] = $item;
            }
        }
    }
    $byScript = [];
    foreach ($pool as $index => $item) {
        $byScript[bakery_admin_workspace_item_script($item)][] = $index;
    }
    $used = [];
    foreach ($focus as $script) {
        foreach ($byScript[$script] ?? [] as $index) {
            $used[$index] = true;
        }
    }
    $focusItems = [];
    foreach ($focus as $script) {
        foreach ($byScript[$script] ?? [] as $index) {
            $focusItems[] = $pool[$index];
        }
    }
    $more = [];
    $take = static function (string $script) use (&$used, &$more, $byScript, $pool): void {
        foreach ($byScript[$script] ?? [] as $index) {
            if (isset($used[$index])) {
                continue;
            }
            $used[$index] = true;
            $more[] = $pool[$index];
        }
    };
    foreach (bakery_admin_workspace_mode_more_lead($mode) as $script) {
        $take($script);
    }
    foreach ($pool as $index => $item) {
        if (isset($used[$index])) {
            continue;
        }
        $used[$index] = true;
        $more[] = $item;
    }
    $text = static function (string $key, string $fallback): string {
        if (!function_exists('bakery_t')) {
            return $fallback;
        }
        $translated = bakery_t($key);
        return $translated === $key ? $fallback : $translated;
    };
    $groups = [];
    if ($focusItems !== []) {
        $groups[] = [
            'key' => 'mode_focus',
            'label' => $text('mode.bar.today', 'Today'),
            'description' => $text('mode.bar.today_desc', 'The daily job.'),
            'items' => $focusItems,
        ];
    }
    if ($more !== []) {
        $groups[] = [
            'key' => 'mode_more',
            'label' => $text('mode.bar.more', 'More'),
            'description' => $text('mode.bar.more_desc', 'Other screens for this job.'),
            'items' => $more,
        ];
    }
    if ($groups === []) {
        return [];
    }
    return [[
        'key' => 'mode_more',
        'label' => $text('mode.bar.more', 'More'),
        'description' => $text('mode.bar.more_desc', 'Other screens for this job.'),
        'groups' => $groups,
    ]];
}

function bakery_admin_workspace_item_visible(string $mode, array $item): bool
{
    $href = (string)($item['href'] ?? '');
    $base = function_exists('bakery_navigation_script_basename')
        ? bakery_navigation_script_basename($href)
        : strtolower(basename((string)(parse_url($href, PHP_URL_PATH) ?: $href)));
    if (!bakery_admin_workspace_mode_allows($mode, $base)) {
        return false;
    }
    if ($base === 'text_comms.php' && bakery_admin_workspace_mode_normalize($mode) !== 'full') {
        $query = [];
        $raw = parse_url($href, PHP_URL_QUERY);
        if (is_string($raw) && $raw !== '') {
            parse_str($raw, $query);
        }
        return (string)($query['view'] ?? '') === 'surveys';
    }
    return true;
}

function bakery_admin_workspace_mode_set(string $mode): void
{
    $mode = bakery_admin_workspace_mode_normalize($mode);
    $_SESSION['admin_workspace_mode'] = $mode;
    // A refused-screen note belongs to the mode that refused it.
    unset($_SESSION['admin_workspace_mode_blocked']);
    if (PHP_SAPI === 'cli') {
        return;
    }
    $path = (defined('BASE_URL') && BASE_URL !== '') ? BASE_URL : '/';
    setcookie('bakery_admin_mode', $mode, [
        'expires' => time() + (180 * 86400),
        'path' => $path,
        'secure' => function_exists('isHTTPS') && isHTTPS(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE['bakery_admin_mode'] = $mode;
}

function bakery_admin_workspace_mode_restore(): void
{
    if (!bakery_admin_workspace_mode_is_admin()) {
        return;
    }
    if (isset($_SESSION['admin_workspace_mode'])) {
        $_SESSION['admin_workspace_mode'] = bakery_admin_workspace_mode_normalize((string)$_SESSION['admin_workspace_mode']);
        return;
    }
    $cookie = bakery_admin_workspace_mode_normalize((string)($_COOKIE['bakery_admin_mode'] ?? ''));
    if ($cookie === 'full' && (string)($_COOKIE['bakery_admin_mode'] ?? '') === '') {
        return;
    }
    if (!isset($_COOKIE['bakery_admin_mode']) || (string)$_COOKIE['bakery_admin_mode'] === '') {
        return;
    }
    $_SESSION['admin_workspace_mode'] = $cookie;
}

function bakery_admin_workspace_mode_consume_post(): void
{
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        return;
    }
    if (!isset($_POST['bakery_admin_mode'])) {
        return;
    }
    if (!bakery_admin_workspace_mode_is_admin()) {
        return;
    }
    if (function_exists('bakery_require_csrf')) {
        bakery_require_csrf();
    }
    $mode = bakery_admin_workspace_mode_normalize((string)$_POST['bakery_admin_mode']);
    bakery_admin_workspace_mode_set($mode);
    $script = strtolower(basename((string)($_SERVER['PHP_SELF'] ?? '')));
    $target = bakery_admin_workspace_mode_home($mode);
    if ($script !== '' && bakery_admin_workspace_mode_allows($mode, $script)) {
        $query = $_GET;
        unset($query['bakery_admin_mode']);
        if ($mode !== 'full' && $script === 'text_comms.php') {
            $query['view'] = 'surveys';
        }
        $target = $script . ($query ? '?' . http_build_query($query) : '');
    }
    $base = defined('BASE_URL') ? BASE_URL : '/';
    header('Location: ' . $base . $target);
    exit;
}

function bakery_admin_workspace_mode_enforce(string $script): void
{
    if (!bakery_admin_workspace_mode_is_admin()) {
        return;
    }
    bakery_admin_craft_preview_consume_post();
    $script = strtolower(basename($script));
    if (bakery_admin_craft_preview_enforce($script)) {
        return;
    }
    if ($script === 'baker_day.php' && bakery_admin_craft_preview_allowed(function_exists('bakery_current_user') ? bakery_current_user() : null)) {
        return;
    }
    $mode = bakery_admin_workspace_mode();
    if ($mode === 'full') {
        return;
    }
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($script === 'text_comms.php' && in_array($method, ['GET', 'HEAD'], true) && (string)($_GET['view'] ?? '') !== 'surveys') {
        $base = defined('BASE_URL') ? BASE_URL : '/';
        header('Location: ' . $base . 'text_comms.php?view=surveys');
        exit;
    }
    $isPageOpen = bakery_admin_workspace_mode_request_is_page_open();
    if (bakery_admin_workspace_mode_allows($mode, $script)) {
        if ($isPageOpen) {
            // Pick up a "that screen is outside this mode" note now, while
            // the session is still open, so the menu can show it once.
            bakery_admin_workspace_mode_take_blocked();
        }
        return;
    }
    $wantsJson = (function_exists('is_ajax_request') && is_ajax_request())
        || (function_exists('bakery_wants_json') && bakery_wants_json())
        || str_ends_with($script, '_api.php');
    // A browser opening a link gets the mode home and a note, never raw JSON.
    if ($wantsJson && !($isPageOpen && !str_ends_with($script, '_api.php'))) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Switch workspace mode to open this screen']);
        exit;
    }
    $query = '';
    if (in_array($method, ['GET', 'HEAD'], true)) {
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');
        if (strlen($query) > 1500) {
            $query = '';
        }
    }
    $_SESSION['admin_workspace_mode_blocked'] = [
        'script' => $script,
        'query' => $query,
        'mode' => $mode,
    ];
    $base = defined('BASE_URL') ? BASE_URL : '/';
    header('Location: ' . $base . bakery_admin_workspace_mode_home($mode));
    exit;
}

/**
 * True for a browser opening a page (a link, a typed address, a reload),
 * not a fetch from a page script.
 *
 * @param array<string,mixed>|null $server
 */
function bakery_admin_workspace_mode_request_is_page_open(?array $server = null): bool
{
    $server = $server ?? $_SERVER;
    $method = strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        return false;
    }
    if (strtolower((string)($server['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
        return false;
    }
    $fetchMode = strtolower((string)($server['HTTP_SEC_FETCH_MODE'] ?? ''));
    if ($fetchMode !== '') {
        return $fetchMode === 'navigate';
    }
    $accept = strtolower((string)($server['HTTP_ACCEPT'] ?? ''));
    return strpos($accept, 'text/html') !== false && strpos($accept, 'application/json') === false;
}

/**
 * The screen a focused mode just refused, once. Later calls in the same
 * request return the same note.
 *
 * @return array{script:string,query:string,mode:string}|null
 */
function bakery_admin_workspace_mode_take_blocked(): ?array
{
    static $taken = false;
    static $note = null;
    if ($taken) {
        return $note;
    }
    $taken = true;
    $raw = $_SESSION['admin_workspace_mode_blocked'] ?? null;
    unset($_SESSION['admin_workspace_mode_blocked']);
    if (!is_array($raw)) {
        return null;
    }
    $script = strtolower(basename((string)($raw['script'] ?? '')));
    if ($script === '' || preg_match('/^[a-z0-9_]+\.php$/', $script) !== 1) {
        return null;
    }
    $note = [
        'script' => $script,
        'query' => (string)($raw['query'] ?? ''),
        'mode' => bakery_admin_workspace_mode_normalize((string)($raw['mode'] ?? '')),
    ];
    return $note;
}

/**
 * One-time note after a focused mode refused a screen: says why, and offers
 * to open that screen in Full Admin. Fixed to the bottom of the screen so it
 * does not change the bar.
 */
function bakery_admin_workspace_mode_blocked_html(): string
{
    if (!bakery_admin_workspace_mode_is_admin() || !function_exists('bakery_t') || !function_exists('bakery_csrf_field')) {
        return '';
    }
    $note = bakery_admin_workspace_mode_take_blocked();
    if ($note === null) {
        return '';
    }
    $mode = bakery_admin_workspace_mode();
    if ($mode === 'full') {
        return '';
    }
    $base = defined('BASE_URL') ? BASE_URL : '/';
    $action = $base . $note['script'] . ($note['query'] !== '' ? '?' . $note['query'] : '');
    $e = static function (string $value): string {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    };
    $message = bakery_t('mode.blocked_notice', ['mode' => bakery_admin_workspace_mode_label($mode)]);
    $openLabel = bakery_t('mode.blocked_open_full', ['mode' => bakery_admin_workspace_mode_label('full')]);
    $closeLabel = bakery_t('common.close');
    $html = '<div class="bakery-nav__mode-blocked" role="status" data-mode-blocked'
        . ' style="position:fixed;z-index:1000;left:12px;right:12px;bottom:12px;bottom:calc(12px + env(safe-area-inset-bottom, 0px));'
        . 'max-width:34rem;margin:0 auto;display:flex;flex-wrap:wrap;align-items:center;'
        . 'padding:12px 14px;border-radius:12px;border:2px solid #f3d8a1;background:#2b150c;color:#fff;'
        . 'box-shadow:0 8px 24px rgba(0,0,0,.35);font-size:15px;line-height:1.35;">';
    $html .= '<span style="flex:1 1 12rem;margin:0 8px 8px 0;font-weight:650;">' . $e($message) . '</span>';
    $html .= '<form method="post" action="' . $e($action) . '" style="margin:0 8px 0 0;">' . bakery_csrf_field()
        . '<button type="submit" name="bakery_admin_mode" value="full"'
        . ' style="min-height:44px;padding:8px 14px;border-radius:10px;border:2px solid #fff;background:#f3d8a1;color:#2b150c;font:inherit;font-weight:750;cursor:pointer;">'
        . $e($openLabel) . '</button></form>';
    $html .= '<button type="button" onclick="this.parentNode.parentNode.removeChild(this.parentNode)"'
        . ' style="min-height:44px;min-width:44px;padding:8px 12px;border-radius:10px;border:2px solid #f3d8a1;background:transparent;color:#fff;font:inherit;font-weight:650;cursor:pointer;">'
        . $e($closeLabel) . '</button>';
    $html .= '</div>';
    return $html;
}

/**
 * Bar links for a focused mode. Full Admin keeps the existing shortcuts.
 *
 * @return list<array{href:string,label:string,short:string,page:string}>
 */
function bakery_admin_workspace_mode_switch_html(): string
{
    if (!bakery_admin_workspace_mode_is_admin() || !function_exists('bakery_csrf_field') || !function_exists('bakery_t')) {
        return '';
    }
    $current = bakery_admin_workspace_mode();
    $html = '<form class="bakery-nav__mode" method="post" action="" role="group" aria-label="'
        . htmlspecialchars(bakery_t('mode.switch_aria'), ENT_QUOTES, 'UTF-8') . '">';
    $html .= bakery_csrf_field();
    foreach (bakery_admin_workspace_modes() as $mode) {
        $active = $mode === $current;
        $fullLabel = bakery_admin_workspace_mode_label($mode);
        $shortLabel = bakery_admin_workspace_mode_label($mode, true);
        // Forced dark (Samsung Internet, Chrome auto-dark) turns the light fill
        // dark, so the active pill also gets a dark ring (inverted to light by forced dark) and an underline
        // that stay visible either way.
        $activeStyle = $active
            ? ' style="box-shadow:inset 0 0 0 2px #442617;text-decoration:underline;text-decoration-thickness:2px;text-underline-offset:3px;"'
            : '';
        $html .= '<button class="bakery-nav__mode-btn' . ($active ? ' bakery-nav__mode-btn--active' : '')
            . '" type="submit" name="bakery_admin_mode" value="' . htmlspecialchars($mode, ENT_QUOTES, 'UTF-8')
            . '" title="' . htmlspecialchars($fullLabel, ENT_QUOTES, 'UTF-8')
            . '" aria-pressed="' . ($active ? 'true' : 'false') . '"' . $activeStyle . '>';
        $html .= '<span class="bakery-nav__label-full">' . htmlspecialchars($fullLabel, ENT_QUOTES, 'UTF-8') . '</span>';
        $html .= '<span class="bakery-nav__label-short">' . htmlspecialchars($shortLabel, ENT_QUOTES, 'UTF-8') . '</span>';
        $html .= '</button>';
    }
    $html .= '</form>';
    $html .= bakery_admin_workspace_mode_blocked_html();
    return $html;
}

function bakery_admin_workspace_mode_shortcuts(string $mode): array
{
    $mode = bakery_admin_workspace_mode_normalize($mode);
    $label = static function (string $key, string $fallback): string {
        if (!function_exists('bakery_t')) {
            return $fallback;
        }
        $text = bakery_t($key);
        return $text === $key ? $fallback : $text;
    };
    $short = static function (string $key, string $fallback) use ($label): string {
        return $label('mode.bar.' . $key, $fallback);
    };
    if ($mode === 'driver') {
        return [
            ['href' => 'delivery_manager.php', 'label' => $label('nav.item.delivery_manager', 'Delivery Manager'), 'short' => $short('delivery_manager', 'Delivery'), 'page' => 'delivery_manager'],
            ['href' => 'route_manager.php', 'label' => $label('nav.item.route_manager', 'Route Manager'), 'short' => $short('routes_board', 'Routes'), 'page' => 'route_manager'],
            ['href' => 'driver_assignment.php', 'label' => $label('nav.item.driver_assignment', 'Driver Assignment'), 'short' => $short('assign', 'Assign'), 'page' => 'driver_assignment'],
            ['href' => 'route_health.php', 'label' => $label('nav.item.route_health', 'Route health'), 'short' => $short('health', 'Health'), 'page' => 'route_health'],
            ['href' => 'delivery_manager_review.php', 'label' => $label('nav.item.delivery_manager_review', 'Delivery review'), 'short' => $short('review', 'Review'), 'page' => 'delivery_manager_review'],
            // Plain driver.php opens the remembered driver. "Change driver" is on
            // the route screen when another route needs supervising.
            ['href' => 'driver.php', 'label' => $label('nav.my_route', 'My Route'), 'short' => $label('nav.my_route_short', 'Route'), 'page' => 'driver'],
        ];
    }
    if ($mode === 'production') {
        return [
            ['href' => 'standing_orders_manager.php', 'label' => $label('nav.item.standing_orders_manager', 'Standing Orders'), 'short' => $short('standing', 'Standing'), 'page' => 'standing_orders_manager'],
            ['href' => 'daily_orders.php', 'label' => $label('nav.item.daily_orders', 'Daily Orders'), 'short' => $short('orders', 'Orders'), 'page' => 'daily_orders'],
            ['href' => 'production_manager.php', 'label' => $label('nav.item.production_manager', 'Production Manager'), 'short' => $short('dough', 'Dough'), 'page' => 'production_manager'],
            ['href' => 'production_center.php', 'label' => $label('nav.item.production_center', 'Production Center'), 'short' => $short('bake', 'Bake'), 'page' => 'production_center'],
            ['href' => 'pack_list.php', 'label' => $label('nav.item.pack_list', 'Pack List'), 'short' => $short('pack', 'Pack'), 'page' => 'pack_list'],
        ];
    }
    return [];
}

/**
 * Danny's admin profile can open a baker day and a driver phone.
 * The session flag only changes which bar he sees. It does not change his role.
 */
function bakery_admin_craft_preview_allowed(?array $user): bool
{
    if ($user === null || (string)($user['role_slug'] ?? '') !== 'administrator') {
        return false;
    }
    if (!function_exists('bakery_staff_name_key')) {
        require_once __DIR__ . '/staff_driver_profile.php';
    }
    $key = bakery_staff_name_key((string)($user['display_name'] ?? ''));
    if ($key === '') {
        return false;
    }
    $first = explode(' ', $key)[0];
    return $key === 'danny' || $first === 'danny';
}

function bakery_admin_craft_preview(): string
{
    $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
    if (!bakery_admin_craft_preview_allowed($user)) {
        return '';
    }
    $mode = (string)($_SESSION['admin_craft_preview'] ?? '');
    return in_array($mode, ['baker', 'driver'], true) ? $mode : '';
}

function bakery_admin_craft_preview_set(string $mode): void
{
    $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
    if (!bakery_admin_craft_preview_allowed($user) || !in_array($mode, ['baker', 'driver'], true)) {
        unset($_SESSION['admin_craft_preview']);
        return;
    }
    $_SESSION['admin_craft_preview'] = $mode;
}

function bakery_admin_craft_preview_clear(): void
{
    unset($_SESSION['admin_craft_preview']);
}

/** Words for the control that ends an admin driver view. Language files may replace these. */
function bakery_admin_leave_driver_view_label(): string
{
    $english = 'Leave driver view';
    $spanish = 'Salir de la vista de conductor';
    if (function_exists('bakery_t')) {
        $text = bakery_t('nav.leave_driver_view');
        if ($text !== 'nav.leave_driver_view') {
            return $text;
        }
    }
    if (function_exists('bakery_locale') && bakery_locale() === 'es') {
        return $spanish;
    }
    return $english;
}

/**
 * Drop the driver preview and the remembered driver so the header
 * stops saying who is being driven. Does not change the admin's role.
 */
function bakery_admin_craft_preview_release_driver_view(): void
{
    bakery_admin_craft_preview_clear();
    unset($_SESSION['bakery_staff_driver_mode']);
    if (function_exists('bakery_set_selected_driver')) {
        bakery_set_selected_driver(0);
        return;
    }
    unset($_SESSION['selected_driver_id'], $_SESSION['selected_driver_name']);
}

/**
 * @return list<array{id:int,name:string}>
 */
function bakery_admin_craft_preview_drivers(PDO $db): array
{
    try {
        $rows = $db->query('SELECT id, name FROM drivers WHERE COALESCE(archived, 0) = 0 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows ?: [] as $row) {
        $id = (int)($row['id'] ?? 0);
        $name = trim((string)($row['name'] ?? ''));
        if ($id <= 0 || $name === '') {
            continue;
        }
        $out[] = ['id' => $id, 'name' => $name];
    }
    return $out;
}

/**
 * @return list<string>
 */
function bakery_admin_craft_preview_driver_scripts(): array
{
    return [
        'driver.php',
        'driver_stops.php',
        'pack_list.php',
        'driver_list.php',
        'complete_delivery.php',
        'driver_session_ping.php',
        'upload_driver_photo.php',
        'driver_photo.php',
        'get_customer_order_details.php',
        'get_driver_orders.php',
        'global_gps_handler.php',
        'call_headquarters.php',
        'qr_login.php',
        'logout.php',
        'time_clock.php',
        'survey.php',
        'client_error_api.php',
        'login_audit_api.php',
        // The local "Sync to staging" control in the header polls this on
        // every page. It is not a page the admin opened, so it must not end
        // the driver view.
        'auto_push_api.php',
    ];
}

function bakery_admin_craft_preview_db(): ?PDO
{
    if (isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
        return $GLOBALS['db'];
    }
    return null;
}

function bakery_admin_craft_preview_redirect(string $target): void
{
    $base = defined('BASE_URL') ? BASE_URL : '/';
    header('Location: ' . $base . ltrim($target, '/'));
    exit;
}

function bakery_admin_craft_preview_consume_post(): void
{
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        return;
    }
    if (!isset($_POST['admin_craft_preview'])) {
        return;
    }
    if (!bakery_admin_workspace_mode_is_admin()) {
        return;
    }
    if (function_exists('bakery_require_csrf')) {
        bakery_require_csrf();
    }
    $action = (string)$_POST['admin_craft_preview'];
    if ($action === 'exit') {
        bakery_admin_craft_preview_release_driver_view();
        $mode = bakery_admin_workspace_mode();
        bakery_admin_craft_preview_redirect(bakery_admin_workspace_mode_home($mode));
    }
    if (!bakery_admin_craft_preview_allowed(function_exists('bakery_current_user') ? bakery_current_user() : null)) {
        return;
    }
    if ($action === 'baker') {
        bakery_admin_craft_preview_set('baker');
        $date = bakery_admin_craft_preview_date((string)($_POST['date'] ?? ''));
        bakery_admin_craft_preview_redirect('baker_day.php?date=' . rawurlencode($date));
    }
    if ($action !== 'driver') {
        return;
    }
    $db = bakery_admin_craft_preview_db();
    $driverId = (int)($_POST['driver_id'] ?? 0);
    if (!$db || $driverId <= 0) {
        bakery_admin_craft_preview_redirect('index.php');
    }
    $driverName = '';
    foreach (bakery_admin_craft_preview_drivers($db) as $driver) {
        if ((int)$driver['id'] === $driverId) {
            $driverName = (string)$driver['name'];
            break;
        }
    }
    if ($driverName === '') {
        bakery_admin_craft_preview_redirect('index.php');
    }
    if (function_exists('bakery_set_selected_driver')) {
        bakery_set_selected_driver($driverId, $driverName);
    } else {
        $_SESSION['selected_driver_id'] = $driverId;
        $_SESSION['selected_driver_name'] = $driverName;
    }
    bakery_admin_craft_preview_set('driver');
    $date = bakery_admin_craft_preview_date((string)($_POST['date'] ?? ''));
    bakery_admin_craft_preview_redirect('driver.php?driver_id=' . $driverId . '&date=' . rawurlencode($date));
}

function bakery_admin_craft_preview_date(string $raw): string
{
    $raw = trim($raw);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    if ($dt && $dt->format('Y-m-d') === $raw) {
        return $raw;
    }
    return date('Y-m-d');
}

/**
 * True when a craft preview is on and this script may stay open.
 * A driver or baker view stays on its own pages. Any other page clears it
 * and continues as the administrator, instead of sending every page back.
 */
function bakery_admin_craft_preview_enforce(string $script): bool
{
    $preview = bakery_admin_craft_preview();
    if ($preview === '') {
        return false;
    }
    $script = strtolower(basename($script));
    if ($preview === 'baker') {
        $allowed = ['baker_day.php', 'logout.php', 'time_clock.php', 'client_error_api.php', 'login_audit_api.php'];
        if (in_array($script, $allowed, true)) {
            return true;
        }
        bakery_admin_craft_preview_clear();
        return false;
    }
    if (in_array($script, bakery_admin_craft_preview_driver_scripts(), true)) {
        return true;
    }
    bakery_admin_craft_preview_release_driver_view();
    return false;
}
