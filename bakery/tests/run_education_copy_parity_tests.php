<?php
/**
 * Education copy parity: every sfb.* key referenced by the education surfaces
 * exists in BOTH lang catalogs, and Spanish is a genuine translation (differs
 * from English) except for a small allow-list of shared proper nouns.
 *
 * DB-free: reads page sources and lang catalogs only.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
define('BAKERY_SKIP_REQUEST_SECURITY', true);
$_SERVER['SCRIPT_NAME'] = '/login.php';

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/i18n.php';

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        echo "PASS  {$msg}\n";
        $pass++;
        return;
    }
    echo "FAIL  {$msg}\n";
    $fail++;
};

$en = bakery_load_lang_catalog('en');
$es = bakery_load_lang_catalog('es');

// -- Collect literal keys used by the education surfaces ----------------------
$surfaces = array_merge(
    glob(dirname(__DIR__) . '/sfb_*.php') ?: [],
    [
        dirname(__DIR__) . '/includes/sf_baker.php',
        dirname(__DIR__) . '/includes/sfb_library.php',
        dirname(__DIR__) . '/includes/sfb_tabs.php',
    ]
);
$used = [];
foreach ($surfaces as $file) {
    $source = (string)file_get_contents($file);
    if (!preg_match_all("/bakery_t(?:e)?\(\s*'(sfb\.[a-z0-9_]+)'/", $source, $m)) {
        continue;
    }
    foreach ($m[1] as $key) {
        $used[$key] = $file;
    }
}
$assert(count($used) > 50, 'collected ' . count($used) . " literal sfb.* keys from education surfaces");

// Dynamic key families the pages build at runtime.
$dynamicPrefixes = [
    'sfb.phase_' => ['mix', 'development', 'shape', 'bake', 'starter', 'final', 'done', 'abandoned'],
    'sfb.purchase_status_' => ['intent', 'pending', 'paid', 'refunded', 'canceled', 'failed'],
    'sfb.offering_kind_' => ['class', 'membership', 'kit', 'donation', 'credits'],
    'sfb.first_run_' => ['starter', 'formula', 'lesson'],
];
foreach ($dynamicPrefixes as $prefix => $suffixes) {
    foreach ($suffixes as $suffix) {
        $used[$prefix . $suffix] = 'dynamic:' . $prefix . '*';
    }
}
$used['sfb.builder_step_done'] = 'dynamic:sfb_dashboard';
$used['sfb.builder_step_todo'] = 'dynamic:sfb_dashboard';
$used['sfb.pay_failed_notice'] = 'oxlet-5';

// -- Parity checks -------------------------------------------------------------
foreach ($used as $key => $where) {
    // Concatenation prefixes like 'sfb.purchase_status_' . $status are not
    // keys themselves; the dynamic families above cover their real forms.
    if (substr($key, -1) === '_') {
        continue;
    }
    $inEn = array_key_exists($key, $en);
    $inEs = array_key_exists($key, $es);
    if (!$inEn || !$inEs) {
        $missing = [];
        if (!$inEn) { $missing[] = 'en'; }
        if (!$inEs) { $missing[] = 'es'; }
        $assert(false, "{$key} missing from " . implode(' and ', $missing) . " (used by {$where})");
        continue;
    }
    $same = trim((string)$en[$key]) === trim((string)$es[$key]);
    // Shared proper nouns, loanwords, and locale-neutral technical strings.
    $sameAllowed = [
        'sfb.phase_final',      // Final / Final
        'sfb.offering_kind_kit',// Kit / Kit (loanword)
        'sfb.total',            // Total / Total
        'sfb.temp_f',           // temperature unit label
        'sfb.from_sour_flour',  // brand name
        'sfb.studio_cron_cmd',  // cron command line
        'sfb.studio_tick_id',   // technical identifier
    ];
    if ($same && !in_array($key, $sameAllowed, true)) {
        $assert(false, "{$key} is identical in en and es - needs a genuine translation");
        continue;
    }
    $assert(true, "{$key} present in both catalogs");
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
