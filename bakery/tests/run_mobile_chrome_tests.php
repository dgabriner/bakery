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
$assert(strpos($driver, "mapEnd.style.cssText = 'height:0;") !== false && strpos($driver, 'mapColumn.parentNode.insertBefore(mapEnd, mapColumn.nextSibling);') !== false && strpos($driver, 'mapObserver.observe(mapEnd);') !== false, 'on the Now view, where the small map stays hidden until Maps loads, an end marker after it loads Maps near the end (the map does not disappear)');
$assert(strpos($driver, "addEventListener('scroll'") === false, 'the driver page adds no scroll listener (touch-tokens rule on viewport listeners)');
$assert(strpos($driver, 'html.driver-map-loading .route-map-fallback { visibility: hidden; }') !== false, '"Map unavailable" stays hidden while Maps is still downloading');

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
