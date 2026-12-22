<?php
/**
 * Driver phone dictionary: every di / i18n / t() key used by includes/driver_*.js
 * must exist in window.__DRIVER_PAGE_I18N__ in driver.php.
 *
 * Loop 01 adds prep_removed and prep_added to that dictionary. Until that loop
 * merges, those two keys are expected to be missing. fail_reason_required is a
 * fallback after problem_reason_required, which is already in the dictionary.
 *
 * Usage: php tests/run_driver_i18n_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
$failures = 0;

function driver_i18n_assert(string $label, bool $condition): void
{
    global $failures;
    if (!$condition) {
        echo "FAIL  $label\n";
        $failures++;
        return;
    }
    echo "PASS  $label\n";
}

$page = (string)file_get_contents($root . '/driver.php');
$catalogStart = strpos($page, 'window.__DRIVER_PAGE_I18N__');
$catalogEnd = $catalogStart === false ? false : strpos($page, '], JSON_UNESCAPED_UNICODE)', $catalogStart);
$catalog = ($catalogStart !== false && $catalogEnd !== false)
    ? substr($page, $catalogStart, $catalogEnd - $catalogStart)
    : '';
driver_i18n_assert('driver.php publishes window.__DRIVER_PAGE_I18N__', $catalog !== '');

$dict = [];
if ($catalog !== '' && preg_match_all('/\'([A-Za-z_][A-Za-z0-9_]*)\'\s*=>/', $catalog, $dictMatch)) {
    foreach ($dictMatch[1] as $key) {
        $dict[$key] = true;
    }
}
driver_i18n_assert('driver page dictionary is not empty', $dict !== []);

$jsFiles = glob($root . '/includes/driver_*.js') ?: [];
sort($jsFiles);
driver_i18n_assert('driver JS files are present', $jsFiles !== []);

$used = [];
$patterns = [
    '/\b(?:di|i18n)\.([A-Za-z_][A-Za-z0-9_]*)/',
    '/\b(?:di|i18n)\[[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]\]/',
    '/\b(?:t|i18n)\(\s*[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]/',
];
foreach ($jsFiles as $path) {
    $src = (string)file_get_contents($path);
    $base = basename($path);
    foreach ($patterns as $pattern) {
        if (!preg_match_all($pattern, $src, $match)) {
            continue;
        }
        foreach ($match[1] as $key) {
            // Concatenated prefixes such as t('map_scope_' + viewMode).
            if (substr($key, -1) === '_') {
                continue;
            }
            $used[$key][$base] = true;
        }
    }
}
driver_i18n_assert('driver JS reads dictionary keys', $used !== []);

// Loop 01 adds prep_removed and prep_added to driver.php. Keep them expected
// until that loop merges. fail_reason_required is only a fallback.
$expectedMissingUntilLoop01 = [
    'prep_removed' => true,
    'prep_added' => true,
    'fail_reason_required' => true,
];

$missing = [];
$unexpectedMissing = [];
foreach ($used as $key => $files) {
    if (isset($dict[$key])) {
        continue;
    }
    $missing[$key] = array_keys($files);
    if (!isset($expectedMissingUntilLoop01[$key])) {
        $unexpectedMissing[$key] = array_keys($files);
    }
}
ksort($missing);
ksort($unexpectedMissing);

driver_i18n_assert(
    'every driver JS dictionary key exists in driver.php, except keys loop 01 still has to add'
        . ($unexpectedMissing === [] ? '' : ' (missing: ' . implode(', ', array_keys($unexpectedMissing)) . ')'),
    $unexpectedMissing === []
);
if (!isset($dict['prep_removed']) || !isset($dict['prep_added'])) {
    echo "NOTE  prep_removed and prep_added are expected missing until loop 01 merges and adds them to driver.php.\n";
}

if ($missing !== []) {
    echo "Expected missing until loop 01 merges:\n";
    foreach ($missing as $key => $files) {
        $mark = isset($expectedMissingUntilLoop01[$key]) ? 'expected' : 'UNEXPECTED';
        echo '  ' . $mark . '  ' . $key . '  (' . implode(', ', $files) . ")\n";
    }
}

echo $failures . " failed\n";
exit($failures === 0 ? 0 : 1);
