<?php
/**
 * Phone usability contracts from the 2026-12 mobile audit
 * (docs/MOBILE_USABILITY_AUDIT.md). Static checks: no database.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
    return (string)file_get_contents($root . '/' . $path);
};

$results = [];
$assert = static function (bool $ok, string $msg) use (&$results): void {
    $results[] = [$ok, $msg];
};

/** Highest z-index declared in the rule blocks whose selector contains $needle. */
$zIndexFor = static function (string $css, string $needle): int {
    $max = 0;
    if (preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER)) {
        foreach ($blocks as $block) {
            if (strpos($block[1], $needle) === false) {
                continue;
            }
            if (preg_match('/z-index:\s*(\d+)/', $block[2], $m)) {
                $max = max($max, (int)$m[1]);
            }
        }
    }
    return $max;
};

// ---- More sheet: reachable on My Route, closes on an outside tap ----------
$nav = $read('css/nav.css');
$driverCss = $read('css/driver.css');
$shell = $read('includes/shell.js');
$dockZ = max($zIndexFor($driverCss, '.route-sticky-dock'), $zIndexFor($driverCss, '.route-adjust-dock'));
$openNavZ = $zIndexFor($nav, 'body.bakery-nav-more-open .bakery-nav--focused');
$assert($openNavZ > 0 && $openNavZ > max(1200, $dockZ), 'an open More sheet sits above the route docks (' . $openNavZ . ' > ' . max(1200, $dockZ) . ')');
foreach (['.route-sticky-dock', '.route-adjust-dock', '.route-prep-add-dock', '.sf-quick-photo-fab'] as $dock) {
    $assert(strpos($nav, 'body.bakery-nav-more-open ' . $dock) !== false, $dock . ' is hidden while a More sheet is open');
}
$assert((bool)preg_match('/\.bakery-nav__more-sheet \.bakery-lang-switch--nav \.bakery-lang-switch__btn\s*\{[^}]*min-height:\s*var\(--sf-touch-min\)/', $nav), 'language buttons in a More sheet use the 44px touch token');
$assert(strpos($shell, "classList.toggle('bakery-nav-more-open'") !== false, 'shell.js marks the body while a More sheet is open');
$assert(strpos($shell, "document.addEventListener('toggle'") !== false, 'shell.js follows the sheet toggle');
$assert((bool)preg_match("/addEventListener\('click', function \(event\) \{\s*var open = openMoreSheets\(\);.*?closeMoreSheets\(\);.*?closest\('\.bakery-nav'\).*?preventDefault\(\);/s", $shell), 'an outside tap closes the sheet without pressing what sat behind it; a tab tap still goes through');
$assert(strpos($shell, "event.key === 'Escape'") !== false, 'Escape closes the sheet');

// ---- Driver phone: the Navigate dock and the stop's own sheets --------------
$driverRouteJs = $read('includes/driver_route.js');
$assert((bool)preg_match('/body\.driver-workflow-page \.route-sticky-dock \{\s*z-index: 1200;\s*bottom: var\(--driver-nav-h,/', $driverCss), 'the Navigate dock sits on the measured bottom bar, with no see-through strip and no overlap');
$assert(strpos($driverRouteJs, "document.body.style.setProperty('--driver-nav-h'") !== false && strpos($driverRouteJs, 'new window.ResizeObserver(syncDriverChrome)') !== false && strpos($driverRouteJs, "window.addEventListener('orientationchange', syncDriverChrome)") !== false, 'the bar height is measured again when the bar or the screen changes');
$controlSheetZ = $zIndexFor($driverCss, '.driver-control-sheet');
$assert($controlSheetZ > $openNavZ && $controlSheetZ > $dockZ, 'a driver sheet paints above the docks and an open More menu (' . $controlSheetZ . ' > ' . max($openNavZ, $dockZ) . ')');
$narrowPhoneCss = preg_match_all('/@media \(max-width: 393px\) \{(.*?)\n\}/s', $driverCss, $narrowBlocks) ? implode("\n", $narrowBlocks[1]) : '';
$assert(strpos($narrowPhoneCss, '.driver-control-sheet') === false, 'no narrow-phone override pushes the sheet back under the dock');
$assert((bool)preg_match('/\.bakery-nav__more-choice button \{[^}]*min-height:\s*44px/', $driverCss), 'data saver and maps choices in More are 44px targets');
$assert((bool)preg_match('/\.now-card-head \.next-stop-phone \{[^}]*min-height:\s*44px/', $driverCss), 'Call store on the Now card is a 44px target');
$assert((bool)preg_match('/#deliveryPhotoModal \.photo-modal-close \{[^}]*min-width: 72px;[^}]*min-height: 44px;/', $driverCss), 'Cancel on the stop is a labelled 44px button at every width');
$assert((bool)preg_match('/@media \(max-height: 500px\) \{\s*#deliveryPhotoModal\.photo-modal:not\(\.is-inline\) \{\s*padding: 0;/', $driverCss), 'a phone held sideways gets the whole height for the stop');
$assert((bool)preg_match('/\n\.stop-row-actions \{\s*display: flex;\s*flex-wrap: wrap;/', $driverCss), 'stop buttons wrap at every width instead of squeezing the words on a narrow card');
$assert((bool)preg_match('/body\.driver-control-open \.sf-quick-photo-fab \{\s*display: none !important;/', $driverCss), 'the floating Photo button steps aside while a driver sheet is open');

// ---- Inputs that made iPhone Safari zoom (under 16px) ----------------------
$dashboard = $read('css/dashboard.css');
$assert((bool)preg_match('/\.ops-date-jump input\[type="date"\]\s*\{[^}]*font-size:\s*1rem/', $dashboard), 'the dashboard date jump is 16px');
$assert((bool)preg_match('/\.ops-admin-signin-list button\s*\{[^}]*min-height:\s*var\(--sf-touch-min, 44px\)/', $dashboard), 'the sign-in alert Dismiss button is a 44px target');
$routeSummary = $read('css/route_summary.css');
$assert((bool)preg_match('/\.rs-field input,\s*\.rs-field select\s*\{[^}]*font-size:\s*1rem/', $routeSummary), 'route summary date and driver pickers are 16px');
$survey = $read('survey.php');
$assert((bool)preg_match('/\.date-bar input\[type="date"\]\s*\{[^}]*font-size:\s*16px/', $survey), 'the survey hub date is 16px');

// ---- Baker Day header -------------------------------------------------------
$bakerDay = $read('css/baker_day.css');
$assert((bool)preg_match('/\.bd-title\s*\{[^}]*color:\s*#fff/', $bakerDay), 'the Baker Day title is white on its green header');
$assert((bool)preg_match('/\.bd-date__label\s*\{[^}]*color:\s*#fff/', $bakerDay), 'the Baker Day date label is readable');
$assert((bool)preg_match('/@media \(max-width: 480px\)\s*\{\s*\.bd-date__field\s*\{[^}]*flex-direction:\s*column/', $bakerDay), 'on a phone the date label stacks so the arrows stay on one line');

// ---- Admin quick-photo button above the sticky top bar ---------------------
$fab = $read('css/store_photo_quick.css');
$assert((bool)preg_match('/@media \(max-width: 768px\)\s*\{.*?body\.workspace-ops \.sf-quick-photo-fab\s*\{[^}]*z-index:\s*1105/s', $fab), 'the quick-photo button paints above the 1100 ops top bar on a phone');

// ---- Sign-in and guide pages: small logos -----------------------------------
foreach (['login.php', 'guias.php'] as $page) {
    $src = $read($page);
    $assert(strpos($src, 'assets/logos/la-victoria-336.png') !== false && strpos($src, 'assets/logos/sour-flour-mark-324.png') !== false, $page . ' uses the small logos');
    $assert(strpos($src, "assets/logos/sour-flour-full.png'") === false && strpos($src, "assets/logos/la-victoria.png'") === false, $page . ' no longer loads the 260 KB and 56 KB originals');
}
foreach (['assets/logos/la-victoria-336.png' => [336, 131], 'assets/logos/sour-flour-mark-324.png' => [324, 224]] as $path => [$w, $h]) {
    $size = @filesize($root . '/' . $path);
    $info = @getimagesize($root . '/' . $path);
    $assert($size !== false && $size < 20000, $path . ' is under 20 KB');
    $assert(is_array($info) && $info[0] === $w && $info[1] === $h, $path . ' is ' . $w . 'x' . $h . ' to match its width/height attributes');
}
$login = $read('login.php');
$assert(strpos($login, 'width="336" height="131"') !== false && strpos($login, 'width="324" height="224"') !== false, 'login.php logo width/height match the files, so nothing shifts');

// ---- Driver: Google Maps waits until the map is near the screen -------------
$driver = $read('driver.php');
$assert(strpos($driver, "'IntersectionObserver' in window && document.getElementById('driverRouteMap')") !== false, 'driver.php loads Google Maps only when the map nears the screen');
$assert(strpos($driver, "rootMargin: '600px 0px'") !== false && (bool)preg_match('/mapObserver\.disconnect\(\);/', $driver), 'on the Ruta view the map loads once, a little before it scrolls into view');
$assert(strpos($driver, "mapEnd.style.cssText = 'height:1px;margin:-1px 0 0;") !== false && strpos($driver, 'mapColumn.parentNode.insertBefore(mapEnd, mapColumn.nextSibling);') !== false && strpos($driver, 'mapObserver.observe(mapEnd);') !== false, 'on the Now view, where the small map stays hidden until Maps loads, a 1px end marker after it loads Maps near the end (the map does not disappear)');
$assert(strpos($driver, 'entries[i].isIntersecting || entries[i].intersectionRatio > 0') !== false, 'old Chrome, WebView 51-57, Samsung Internet 5-6 and Edge 15 (no isIntersecting) still load the map');
$assert(strpos($driver, "addEventListener('scroll'") === false, 'the driver page adds no scroll listener (touch-tokens rule on viewport listeners)');
$assert(strpos($driver, 'html.driver-map-loading .route-map-fallback { visibility: hidden; }') !== false, '"Map unavailable" stays hidden while Maps is still downloading');

// A failed Maps download (offline) is forgotten, so the next try loads again.
$onError = preg_match('/tag\.onerror = function \(\) \{(.*?)\};/s', $driver, $m) ? $m[1] : '';
$assert(strpos($onError, 'injected = false;') !== false && strpos($onError, 'removeChild(tag)') !== false && strpos($onError, 'loadButton.hidden = false;') !== false, 'a failed Maps download resets the loader and shows Show map again');
$assert((bool)preg_match("/addEventListener\('online', function \(\) \{\s*if \(loadFailed\) loadMap\(\);/", $driver), 'Maps loads again when the phone comes back online');

// Suggest order waits for the late map instead of failing at once.
$guardAt = strpos($driver, "suggestBtn.addEventListener('click', function (event) {");
$guard = $guardAt !== false ? substr($driver, $guardAt, 1600) : '';
$assert($guardAt !== false && strpos($driver, "var suggestBtn = document.getElementById('routeSuggestBtn');") !== false, 'driver.php holds a Suggest order tap on the button itself, before driver_route.js sees it on document');
$assert(strpos($guard, 'if (mapIsReady()) return;') !== false && strpos($guard, 'event.stopImmediatePropagation();') !== false, 'with the map ready the tap goes straight through; without it the tap is held back');
$assert(strpos($guard, '.loading') !== false && strpos($guard, 'loadMap();') !== false, 'a held tap shows Loading and starts the Maps download');
$assert(strpos($guard, 'waited >= 15000') !== false && strpos($guard, "setAttribute('data-map-wait', 'go')") !== false && strpos($guard, 'suggestBtn.click();') !== false, 'Suggest runs once the map is ready, or after 15 seconds reports the failure itself');
$assert(strpos($guard, '}, true);') !== false, 'the Suggest guard listens in the capture phase');
$suggestJs = $read('includes/driver_route.js');
$assert(strpos($suggestJs, "document.addEventListener('click', function (e) {") !== false && (strpos($suggestJs, "e.target.closest('#routeSuggestBtn')") !== false || strpos($suggestJs, "targetEl.closest('#routeSuggestBtn')") !== false), 'driver_route.js still handles Suggest from a document listener, so the button guard runs first');

// ---- Round two (#162): overlays, Back, forms, best practices ---------------
// The browser walk that proves these is in docs/MOBILE_USABILITY_AUDIT.md; these
// pin the code that makes it true.
$shell = $read('includes/shell.js');
$base = $read('css/base.css');
$mgr = $read('includes/manager_phone.php');

// One history entry stands for "something is open", added only after a gesture.
$assert(strpos($shell, "window.history.pushState({ sfOverlay: overlayToken }, '');") !== false, 'opening an overlay pushes one history entry, marked sfOverlay');
$assert(strpos($shell, 'if (opened.length && !overlayEntry && !leaving && hasGesture()) {') !== false, 'only a newly opened overlay adds the entry, and only right after a tap or key press (Chrome skips gesture-less entries on Back)');
$assert(strpos($shell, 'return !ua || ua.isActive;') !== false, 'the gesture check uses navigator.userActivation where the browser has it');
$assert(strpos($shell, "document.addEventListener('DOMContentLoaded', overlaySchedule)") === false, 'nothing adds a history entry while a page loads');
$assert(strpos($shell, 'if (window.history.state && window.history.state.sfOverlay === overlayToken) window.history.back();') !== false, 'closing by its own button, an outside tap or Escape takes the entry back off, and only our own entry');
$assert(strpos($shell, "window.addEventListener('popstate'") !== false && strpos($shell, 'closeAllOverlays();') !== false, 'the phone Back button closes what is open and stays on the page');
$assert(strpos($shell, "querySelectorAll('details.bakery-nav__more[open], dialog[open]')") !== false && strpos($shell, ".bakery-nav--menu-open") !== false && strpos($shell, "[data-sf-overlay]") !== false, 'overlays are the More sheets, open dialogs, the staff drawer and anything marked data-sf-overlay');
$assert(strpos($shell, "target.focus({ preventScroll: true })") !== false && strpos($shell, 'overlayOpener.focus(') !== false, 'focus moves into an overlay on open and back to what opened it on close');
$assert(strpos($shell, "return el.querySelector('.bakery-nav__more-sheet') || el;") !== false, 'a sheet takes focus on its panel, not its first field, so the phone keyboard stays down');
$assert(strpos($shell, "t.tagName === 'DETAILS' || t.tagName === 'DIALOG' || t.tagName === 'NAV' || t.hasAttribute('data-sf-overlay')") !== false && strpos($shell, "attributeFilter: ['open', 'class', 'hidden', 'aria-hidden']") !== false, 'the overlay watcher does cheap tag checks and ignores inline styles (the driver map changes them constantly)');
$assert(strpos($shell, "event.key !== 'Escape'") !== false, 'Escape closes a page sheet its own script left open');
$assert(strpos($shell, "return !!document.getElementById('driverRouteRoot');") !== false && strpos($shell, 'if (driverMode()) return list;') !== false, 'driver mode is only the route page (#driverRouteRoot, which runs driver_route.js), so nobody gets two Back handlers (review 6)');
$assert(strpos($shell, "querySelector('.bakery-nav--driver, #driverRouteRoot')") === false, 'Back closes More on driver pages other than the route page (F108)');

// Review 1: closing an overlay never cancels the navigation the same tap started.
$assert(strpos($shell, "window.addEventListener('beforeunload', markLeaving);") !== false && strpos($shell, '} else if (!now.length && overlayEntry && !overlayClosing && !leaving) {') !== false, 'once the page is leaving, closing an overlay does not call history.back() (review 1)');
$assert(preg_match('/if \(!event\.persisted\) return;\s*leaving = false;/', $shell) === 1, 'a page restored from the back-forward cache is no longer marked as leaving');
$linkAt = strpos($shell, 'A link tapped while an overlay is open (inside it, or a bottom-bar tab');
$linkBlock = $linkAt !== false ? substr($shell, $linkAt, 1800) : '';
$assert($linkAt !== false && strpos($linkBlock, 'overlayOpen.some') === false && strpos($linkBlock, 'markLeaving();') !== false && strpos($linkBlock, 'window.location.replace(url.href);') !== false, 'any link tapped while an overlay is open (a bottom-bar tab too) replaces the overlay entry instead of racing its Back (review 1)');
$assert(strpos($shell, 'if (overlayEntry && !event.defaultPrevented) {') !== false && strpos($shell, 'pendingSubmit = { form: form, submitter: submitter, method: method };') !== false, 'a form sent while an overlay entry is on top (a dialog that just closed) waits for the entry to come off, then sends (review 1)');
$assert(preg_match('/pendingSubmit = null;\s*overlayEntry = false;\s*submitLater\(job\);/', $shell) === 1, 'the waiting-submit fallback also clears the overlay entry (review 7)');

// Review 4 and 8: what is locked.
$assert(strpos($shell, "var method = ((submitter && submitter.getAttribute('formmethod')) || form.getAttribute('method') || 'get').toLowerCase();") !== false && strpos($shell, "if (method === 'dialog') return;") !== false, 'a <form method="dialog"> close button is never locked (review 4)');
$assert(strpos($shell, "if (method === 'post') lockForm(form, submitter);") !== false, 'only POST forms lock: a GET filter or export download never sits locked for 20 s (review 8)');

// Review 2: the pressed button on browsers without event.submitter.
$assert(strpos($shell, 'function submitterFor(event, form)') !== false && strpos($shell, 'return lastSubmit && lastSubmit.form === form ? lastSubmit : null;') !== false, 'old Safari and Chrome without event.submitter fall back to the submit button last clicked (review 2)');
$assert(strpos($mgr, '<input type="hidden" name="action" value="close_route">') !== false, 'Close Route carries action=close_route in a field, not only on its button (review 2)');

// Review 5: sheets that are their own page add no gesture-less history entry.
$assert(strpos($mgr, 'data-sf-page-sheet>') !== false && strpos($mgr, 'data-sf-overlay data-sf-overlay-replace') === false, 'Bakery Manager sheets are page sheets, not overlays that push an entry on load (review 5)');
$assert(substr_count($mgr, 'data-sf-sheet-open href=') >= 4 && substr_count($mgr, 'data-sf-sheet-close') === 2, 'sheet buttons open the sheet as an ordinary page; Close and the backdrop go back');
$assert(strpos($shell, 'function openedFromUnderPage()') !== false && strpos($shell, 'window.history.back();') !== false && strpos($shell, 'window.location.replace(href);') !== false, 'closing a sheet goes back to the page under it, or replaces the sheet page when it was opened directly');
$assert(strpos($shell, 'function saveFromSheet(form, submitter)') !== false && strpos($shell, 'leaveSheet(res.url, true);') !== false && strpos($shell, 'arriveIfAsked();') !== false, 'a sheet save lands on its result without leaving the sheet or an old copy in history');
$assert(strpos($shell, "Not sent again by itself: the save may have reached the server.") !== false, 'a failed background save is never re-posted on its own');
$assert(strpos($shell, 'function sameScreenTab(a)') !== false && strpos($shell, "a.closest('.bakery-nav--driver')") !== false, 'bottom-bar tabs for another view of the same screen replace history; driver mode keeps its own Back');
$assert(strpos($read('includes/store_photo_quick.php'), 'data-sf-overlay hidden>') !== false && strpos($read('includes/store_photo_quick.php'), 'id="sfQuickPhotoClose" data-sf-overlay-close>') !== false, 'the quick store photo sheet closes with Back');

// Forms: one submit at a time, with progress; nothing stale after Back.
$assert(strpos($shell, "if (form.dataset.sfBusy) {") !== false && strpos($shell, 'event.preventDefault();') !== false, 'a second submit while the first is on its way is refused');
$assert(preg_match('/if \(event\.defaultPrevented\) return;\s*markLeaving\(\);\s*if \(method === \'post\'\) lockForm/', $shell) === 1, 'a form a page script took over (fetch) is not locked or treated as leaving');
$assert(preg_match('/form\.action\b|form\.id\b/', $shell) !== 1 && strpos($shell, "form.getAttribute('action')") !== false && strpos($shell, "form.getAttribute('id')") !== false, 'forms are read by attribute: a field named action or id shadows form.action and form.id');
$assert(strpos($shell, 'form._sfUnlock = window.setTimeout(function () { unlockForm(form); }, 20000);') !== false, 'a server that never answers does not leave a form locked');
$assert(strpos($shell, "window.addEventListener('pageshow', function (event) {") !== false && strpos($shell, 'if (!event.persisted) return;') !== false, 'a page restored from the back-forward cache resets itself');
$assert(strpos($shell, "querySelectorAll('form[data-sf-busy]'), unlockForm)") !== false && strpos($shell, "querySelectorAll('form.sf-is-loading')") !== false, 'restored pages unlock busy forms and the older data-sf-loading buttons');
$assert(strpos($shell, "new CustomEvent('sf:restored')") !== false, 'pages can reset their own spinners on sf:restored');
$assert(strpos($base, '#sf-progress {') !== false && strpos($base, 'button.sf-is-busy::after {') !== false, 'a submitting form shows a top progress bar and a spinner on its button');
$assert(preg_match('/\.sf-table-wrap \.sf-table thead th,\s*\.sf-table-wrap table thead th \{\s*position: static;/', $base) === 1, 'a header inside a sideways-scrolling .sf-table-wrap stays in place instead of sliding over the first rows (review 3)');

// Best practices.
$assert(preg_match('/:focus-visible \{\s*outline: 3px solid var\(--sf-primary\);\s*outline-offset: 2px;/', $base) === 1, 'focus is an outline, which a control\'s own shadow cannot hide');
$assert(strpos($base, 'touch-action: manipulation;') !== false, 'controls skip the double-tap zoom wait');
$assert(preg_match('/@media \(max-width: 767px\), \(pointer: coarse\) \{\s*input:not\(\[type="checkbox"\]\)[^{]*select,\s*textarea \{\s*font-size: 16px !important;/s', $base) === 1, 'phone fields are 16px, so iOS does not zoom the page');
$assert(strpos($base, '@media (prefers-reduced-motion: reduce)') !== false, 'motion is cut for people who ask for less');
$assert(strpos($base, '.sf-table thead th,') !== false && strpos($base, 'top: var(--sf-nav-h, 0px);') !== false && strpos($shell, "setProperty('--sf-nav-h'") !== false, 'long tables keep their headers in view below the top bar on a computer');
$assert(strpos($base, '@media print {') !== false && strpos($base, '.bakery-nav,') !== false, 'printing a staff page drops the menus and keeps table headers on every sheet');
$tokens = $read('css/tokens.css');
/** WCAG contrast of two #rrggbb tokens read from tokens.css. */
$tokenHex = static function (string $css, string $name): ?string {
    return preg_match('/' . preg_quote($name, '/') . ':\s*(#[0-9a-fA-F]{6})\b/', $css, $m) ? $m[1] : null;
};
$contrast = static function (?string $a, ?string $b): float {
    if ($a === null || $b === null) {
        return 0.0;
    }
    $lum = static function (string $hex): float {
        $c = array_map(static function ($v) {
            $v = hexdec($v) / 255;
            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 1), 2));
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    };
    $la = $lum($a);
    $lb = $lum($b);
    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
};
foreach ([['--sf-text-muted', '--sf-bg'], ['--sf-text-muted', '--sf-surface'], ['--sf-text-secondary', '--sf-bg'], ['--sf-warning', '--sf-warning-bg'], ['--sf-danger', '--sf-danger-bg'], ['--sf-success', '--sf-success-bg'], ['--sf-info', '--sf-info-bg']] as [$fg, $bg]) {
    $ratio = $contrast($tokenHex($tokens, $fg), $tokenHex($tokens, $bg));
    $assert($ratio >= 4.5, sprintf('%s on %s meets AA (%.2f:1)', $fg, $bg, $ratio));
}
$assert($contrast('#ffffff', $tokenHex($tokens, '--sf-primary')) >= 4.5 && $contrast('#ffffff', $tokenHex($tokens, '--sf-accent-hover')) >= 4.5, 'white on the primary colour and on the active-tab accent meets AA');
$assert(strpos($nav, '.bakery-nav--focused .bakery-nav__direct--active {') !== false && strpos($nav, 'background: var(--sf-accent-hover);') !== false, 'the active bottom tab reads at AA');
$assert(strpos($nav, '.bakery-nav--ops .bakery-nav__menu-toggle,') !== false && strpos($nav, 'min-width: var(--sf-touch-min, 44px);') !== false, 'the staff top bar controls are 44px on a phone');
$assert(strpos($read('css/time_clock.css'), '.time-clock__earlier-fix {') !== false && strpos($read('css/login_history.css'), '.login-history-ranges a {') !== false && strpos($read('css/route_summary.css'), '.rs-filter {') !== false, 'Time Clock fix links, Login History chips and Route Summary filters are 44px');
$cs = $read('css/customer_schedule.css');
$assert(strpos($cs, '@media (hover: none) {') !== false && strpos($cs, '.customer-row:focus-within .btn-remove-customer,') !== false, 'Customer Schedule remove buttons are visible without a mouse');
$assert(strpos($read('css/standing_orders_manager.css'), '.btn-info { background: var(--sf-info); color: #fff; }') !== false, 'Standing Orders buttons use the app palette, not 3:1 Bootstrap colours');

// Staff page: post, redirect, get.
$users = $read('users.php');
$assert(strpos($users, "\$_SESSION['users_flash'] = \$success;") !== false && strpos($users, "header('Location: ' . BASE_URL . 'users.php', true, 303);") !== false, 'a Staff page save redirects, so Back never offers to send it again');
$assert(strpos($users, "in_array(\$action, ['create', 'update', 'deactivate', 'activate', 'change_role'], true)") !== false, 'the role-change review and errors still render in place');

// F33: syntax an older phone (Chrome < 85, Samsung Internet < 14) cannot parse
// stops the whole script. Keep it out of the shared scripts.
$newSyntax = [];
foreach (glob($root . '/includes/*.js') ?: [] as $jsFile) {
    $js = (string)file_get_contents($jsFile);
    $js = (string)preg_replace('~/\*.*?\*/~s', '', $js);
    $js = (string)preg_replace('~^\s*//.*$~m', '', $js);
    if (preg_match('/\?\.[A-Za-z_$\[(]|\?\?|\|\|=|&&=|\.replaceAll\(|\bstructuredClone\(/', $js, $hit)) {
        $newSyntax[] = basename($jsFile) . ' (' . $hit[0] . ')';
    }
}
$assert($newSyntax === [], 'shared scripts avoid ?. ?? ||= &&= replaceAll and structuredClone' . ($newSyntax ? ': ' . implode(', ', $newSyntax) : ''));

$failed = array_filter($results, static function ($r) {
    return !$r[0];
});
foreach ($failed as [$ok, $msg]) {
    echo "FAIL  $msg\n";
}
foreach ($results as [$ok, $msg]) {
    if ($ok) {
        echo "PASS  $msg\n";
    }
}
echo sprintf("\n%d passed, %d failed\n", count($results) - count($failed), count($failed));
exit($failed ? 1 : 0);
