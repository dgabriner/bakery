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
    'includes/planning_console_config.php' => 'function bakery_planning_h',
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

$tag = bakery_ui_script_tag();
ui_kit_assert('script tag prints an inline escape stub before ui.js', strpos($tag, '__stub:true') !== false && strpos($tag, '__stub:true') < strpos($tag, '<script src='));
ui_kit_assert('script tag does not double-escape the asset URL', strpos($tag, '&amp;amp;') === false);

$uiJs = (string)file_get_contents($root . '/includes/ui.js');
ui_kit_assert('close button is opt-in', strpos($uiJs, 'options.dismissible') !== false);
ui_kit_assert('hideToast sets inline display only on the kit-owned toast', (bool)preg_match('/function hideToast\(el\)\s*\{.*?if \(el\._bakeryUiOwned\)\s*\{\s*el\.style\.display = .none.;/s', $uiJs));
ui_kit_assert('shell toast stays tap-through after fading', strpos((string)file_get_contents($root . '/includes/shell.js'), "pointerEvents = 'auto'") === false);

$nodeStub = trim((string)shell_exec(
    'node -e ' . escapeshellarg(
        'const fs=require("fs");const vm=require("vm");'
        . 'let appended=0;'
        . 'const mk=function(){return {style:{},attrs:{},setAttribute:function(k,v){this.attrs[k]=v;},getAttribute:function(k){return this.attrs[k]||null;},appendChild:function(){appended++;},addEventListener:function(){},querySelector:function(){return null;},classList:{add:function(){},remove:function(){}}};};'
        . 'const sandbox={window:{},document:{documentElement:{lang:"en"},getElementById:function(){return null;},createElement:mk,body:{appendChild:function(){}}}};'
        . 'sandbox.window.window=sandbox.window;'
        . 'sandbox.window.BakeryUI={__stub:true,escapeHtml:function(){return "stub";}};'
        . 'vm.createContext(sandbox);'
        . 'vm.runInContext(fs.readFileSync(process.argv[1],"utf8"),sandbox);'
        . 'const ui=sandbox.window.BakeryUI;'
        . 'if(ui.__stub||ui.escapeHtml("<")!=="&lt;"){console.log("stub-not-replaced");process.exit(1);}'
        . 'const el=mk();ui.enhanceToast(el);'
        . 'if(appended!==0){console.log("button-added");process.exit(1);}'
        . 'ui.enhanceToast(el,{dismissible:true});'
        . 'if(appended!==1){console.log("no-opt-in-button");process.exit(1);}'
        . 'console.log("ok");'
    ) . ' ' . escapeshellarg($root . '/includes/ui.js') . ' 2>&1'
));
ui_kit_assert('ui.js replaces the stub, and adds a close button only on request', $nodeStub === 'ok');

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
