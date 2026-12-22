<?php
/**
 * Language catalogs: no duplicate keys, and English and Spanish share one key set.
 * Loading the file hides duplicates (PHP keeps the last value), so this suite
 * reads the source.
 *
 * Usage: php tests/run_lang_catalog_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
$failures = 0;

function lang_catalog_assert(string $label, bool $condition): void
{
    global $failures;
    if (!$condition) {
        echo "FAIL  $label\n";
        $failures++;
        return;
    }
    echo "PASS  $label\n";
}

function lang_catalog_unquote(string $token): string
{
    $quote = $token[0];
    $body = substr($token, 1, -1);
    if ($quote === "'") {
        return str_replace(["\\\\", "\\'"], ["\\", "'"], $body);
    }
    return stripcslashes($body);
}

/** @return list<string> */
function lang_catalog_source_keys(string $path): array
{
    $tokens = token_get_all((string)file_get_contents($path));
    $count = count($tokens);
    $i = 0;
    while ($i < $count && !(is_array($tokens[$i]) && $tokens[$i][0] === T_RETURN)) {
        $i++;
    }
    $depth = 0;
    $started = false;
    $keys = [];
    while ($i < $count) {
        $token = $tokens[$i];
        if ($token === '[') {
            $depth++;
            $started = true;
            $i++;
            continue;
        }
        if ($token === ']') {
            $depth--;
            if ($depth === 0 && $started) {
                break;
            }
            $i++;
            continue;
        }
        if ($started && $depth === 1 && is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $j = $i + 1;
            while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_DOUBLE_ARROW) {
                $keys[] = lang_catalog_unquote($token[1]);
                $i = $j;
                continue;
            }
        }
        $i++;
    }
    return $keys;
}

foreach (['en', 'es'] as $lang) {
    $path = $root . '/lang/' . $lang . '.php';
    $sourceKeys = lang_catalog_source_keys($path);
    $loaded = include $path;
    $counts = array_count_values($sourceKeys);
    $duplicates = array_keys(array_filter($counts, static fn(int $n): bool => $n > 1));
    sort($duplicates);
    $uniqueSource = array_values(array_unique($sourceKeys));
    $loadedKeys = array_keys($loaded);
    lang_catalog_assert(
        $lang . ' has no duplicate keys' . ($duplicates === [] ? '' : ' (' . implode(', ', $duplicates) . ')'),
        $duplicates === [] && count($sourceKeys) === count($uniqueSource)
    );
    lang_catalog_assert(
        $lang . ' source keys match the loaded catalog',
        $uniqueSource !== []
            && count($uniqueSource) === count($loadedKeys)
            && array_diff($uniqueSource, $loadedKeys) === []
            && array_diff($loadedKeys, $uniqueSource) === []
    );
}

$en = include $root . '/lang/en.php';
$es = include $root . '/lang/es.php';
$missingEs = array_values(array_diff(array_keys($en), array_keys($es)));
$missingEn = array_values(array_diff(array_keys($es), array_keys($en)));
sort($missingEs);
sort($missingEn);
if ($missingEs !== []) {
    echo 'Missing in es: ' . implode(', ', $missingEs) . "\n";
}
if ($missingEn !== []) {
    echo 'Missing in en: ' . implode(', ', $missingEn) . "\n";
}
lang_catalog_assert(
    'en and es have the same keys',
    $missingEs === [] && $missingEn === []
);

$standingKeys = [
    'daily_orders.visit_use_standing' => 'Fijo',
    'daily_orders.visit_col_standing' => 'Fijo (:day)',
    'distribution.source_badge_standing' => 'Fijo',
    'distribution.origin_standing' => 'Fijo :count',
    'route_manager.pickup_standing' => 'fijo :n',
];
foreach ($standingKeys as $standingKey => $standingEs) {
    lang_catalog_assert(
        $standingKey . ' Spanish uses Fijo',
        isset($en[$standingKey], $es[$standingKey])
            && $es[$standingKey] === $standingEs
            && $es[$standingKey] !== $en[$standingKey]
    );
}
lang_catalog_assert(
    'sfb.community_category_formula Spanish is Fórmula',
    ($es['sfb.community_category_formula'] ?? '') === 'Fórmula'
        && ($en['sfb.community_category_formula'] ?? '') === 'Formula'
);

echo $failures . " failed\n";
exit($failures === 0 ? 0 : 1);
