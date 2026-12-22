<?php
/**
 * Shared UI kit: escaping, wrappers, and switched call sites.
 * Usage: php tests/run_ui_kit_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);

$root = dirname(__DIR__);
require_once $root . '/includes/ui.php';

$failures = 0;

function ui_kit_assert(string $label, bool $condition): void
{
    global $failures;
    if (!$condition) {
        echo "FAIL  {$label}\n";
        $failures++;
        return;
    }
    echo "PASS  {$label}\n";
}

$escaped = bakery_ui_h('&<>"\'');
ui_kit_assert('PHP escaper covers all five characters', $escaped === '&amp;&lt;&gt;&quot;&#039;');
ui_kit_assert('badge ok', bakery_ui_status_badge_class('ok') === 'badge-ok');
ui_kit_assert('badge unknown is muted', bakery_ui_status_badge_class('nope') === 'badge-muted');

$node = trim((string)shell_exec(
    'node -e ' . escapeshellarg(
        'const fs=require("fs");const vm=require("vm");'
        . 'const sandbox={window:{},document:{documentElement:{lang:"en"},getElementById:function(){return null;},createElement:function(){return {style:{},setAttribute:function(){},appendChild:function(){},addEventListener:function(){},querySelector:function(){return null;}};},body:{appendChild:function(){}}}};'
        . 'sandbox.window.window=sandbox.window;'
        . 'vm.createContext(sandbox);'
        . 'vm.runInContext(fs.readFileSync(process.argv[1],"utf8"),sandbox);'
        . 'const out=sandbox.window.BakeryUI.escapeHtml("&<>\\"\'");'
        . 'if(out!=="&amp;&lt;&gt;&quot;&#39;"){console.error(out);process.exit(1);} '
        . 'console.log(out);'
    ) . ' ' . escapeshellarg($root . '/includes/ui.js') . ' 2>&1'
));
ui_kit_assert('JS escaper covers all five characters', $node === '&amp;&lt;&gt;&quot;&#39;');

$switched = [
    'includes/driver_route.js',
    'includes/driver_delivery.js',
    'includes/driver_route_prep.js',
    'includes/store_photo_quick.js',
    'includes/drivers.js',
    'includes/driver_assignment.js',
    'includes/route_manager.js',
    'includes/planning_console.js',
    'daily_orders.php',
    'production_center.php',
    'products.php',
    'map.php',
    'customer_catalog.php',
    'product_distribution.php',
];

foreach ($switched as $rel) {
    $src = (string)file_get_contents($root . '/' . $rel);
    $hasLocal = (bool)preg_match('/function\s+(escapeHtml|escapeRouteHtml|esc)\s*\([^)]*\)\s*\{[^}]*replace\(/s', $src)
        || (bool)preg_match('/function\s+escapeHtml\s*\([^)]*\)\s*\{[^}]*innerHTML/s', $src);
    ui_kit_assert($rel . ' no longer defines its own escape copy', !$hasLocal);
    ui_kit_assert(
        $rel . ' wrapper still calls the shared escaper',
        strpos($src, 'BakeryUI.escapeHtml') !== false
    );
}

$wrappers = [
    'includes/planning_console.php' => 'function bakery_planning_h',
    'includes/stop_closeout.php' => 'function bakery_stop_closeout_h',
    'includes/exception_desk.php' => 'function bakery_exception_desk_h',
    'includes/manager_phone.php' => 'function bakery_manager_phone_h',
    'includes/morning_brief.php' => 'function bakery_morning_brief_h',
    'includes/operating_today.php' => 'function bakery_operating_h',
    'standing_routes.php' => 'function bakery_sr_h',
    'customer_portal.php' => 'function bakery_portal_status_badge_class',
    'customer_portal_calendar.php' => 'function bakery_portal_status_badge_class',
    'customer_portal_delivery.php' => 'function bakery_portal_status_badge_class',
    'customer_portal_history.php' => 'function bakery_portal_status_badge_class',
    'baker_day.php' => 'function showToast',
    'includes/driver_route.js' => 'function showSuccessToast',
    'includes/portal_delivery.js' => 'function showToast',
];

foreach ($wrappers as $rel => $needle) {
    $src = (string)file_get_contents($root . '/' . $rel);
    ui_kit_assert($rel . ' still defines ' . $needle, strpos($src, $needle) !== false);
}

ui_kit_assert('ui.js exposes BakeryUI', strpos((string)file_get_contents($root . '/includes/ui.js'), 'window.BakeryUI') !== false);
ui_kit_assert('driver.php loads ui.js', strpos((string)file_get_contents($root . '/driver.php'), 'bakery_ui_script_tag') !== false);
ui_kit_assert('planning console loads ui.js', strpos((string)file_get_contents($root . '/planning_console.php'), 'bakery_ui_script_tag') !== false);
ui_kit_assert('portal catalog loads ui.js', strpos((string)file_get_contents($root . '/customer_catalog.php'), 'bakery_ui_script_tag') !== false);

if ($failures > 0) {
    echo "{$failures} failed\n";
    exit(1);
}
echo "0 failed\n";
exit(0);
