<?php
/**
 * Repo hygiene that CI and Windows checkouts both have to keep.
 * No database.
 *
 * Usage: php tests/run_repo_hygiene_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
$repoRoot = dirname($root);
$failures = 0;

function repo_hygiene_assert(string $label, bool $condition): void
{
    global $failures;
    if (!$condition) {
        echo "FAIL  $label\n";
        $failures++;
        return;
    }
    echo "PASS  $label\n";
}

/**
 * Case-insensitive match of one gitignore pattern against a repo-relative path.
 * A pattern with no slash matches the basename, which is how Git treats it,
 * including on a Windows checkout where the match is case-insensitive.
 */
function repo_hygiene_pattern_matches(string $pattern, string $path): bool
{
    $pattern = strtolower(trim($pattern));
    $path = strtolower(str_replace('\\', '/', trim($path, '/')));
    if ($pattern === '' || str_starts_with($pattern, '#')) {
        return false;
    }
    if (str_ends_with($pattern, '/')) {
        $pattern = substr($pattern, 0, -1);
    }
    $anchored = str_starts_with($pattern, '/');
    if ($anchored) {
        $pattern = substr($pattern, 1);
    }
    if (!$anchored && !str_contains($pattern, '/')) {
        if (fnmatch($pattern, basename($path))) {
            return true;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment !== '' && fnmatch($pattern, $segment)) {
                return true;
            }
        }
        return false;
    }
    return fnmatch($pattern, $path);
}

function repo_hygiene_ignored(string $gitignore, string $path): bool
{
    $ignored = false;
    foreach (preg_split("/\r\n|\n|\r/", $gitignore) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $negated = str_starts_with($line, '!');
        $pattern = $negated ? substr($line, 1) : $line;
        if (!repo_hygiene_pattern_matches($pattern, $path)) {
            continue;
        }
        $ignored = !$negated;
    }
    return $ignored;
}

$bakeryIgnore = (string)file_get_contents($root . '/.gitignore');
$rootIgnore = (string)file_get_contents($repoRoot . '/.gitignore');
$suite = 'tests/run_education_copy_parity_tests.php';
repo_hygiene_assert(
    'bakery gitignore does not use the broad *Copy*.php pattern',
    preg_match('/^\*Copy\*\.php\s*$/m', $bakeryIgnore) !== 1
);
repo_hygiene_assert(
    'education copy suite stays visible when ignore matching is case-insensitive',
    !repo_hygiene_ignored($bakeryIgnore, $suite) && !repo_hygiene_ignored($rootIgnore, 'bakery/' . $suite)
);
repo_hygiene_assert(
    'a Windows " - Copy" php file is still ignored',
    repo_hygiene_ignored($bakeryIgnore, 'standing_routes - Copy.php')
);
repo_hygiene_assert(
    'a pasted fooCopy.php is still ignored',
    repo_hygiene_ignored($bakeryIgnore, 'standing_routesCopy.php')
);
repo_hygiene_assert(
    '.claude/ is ignored at the repo root and inside bakery/',
    repo_hygiene_ignored($rootIgnore, '.claude/worktrees/example')
        && repo_hygiene_ignored($bakeryIgnore, '.claude/worktrees/example')
        && repo_hygiene_ignored($rootIgnore, 'bakery/.claude/worktrees/example')
);

$characterization = (string)file_get_contents($root . '/tests/run_characterization.php');
repo_hygiene_assert(
    'characterization writes findings under tmp/',
    strpos($characterization, "\$findingsDir = \$root . '/tmp'") !== false
        && strpos($characterization, 'file_put_contents($findingsPath, $md)') !== false
);
repo_hygiene_assert(
    'characterization does not write the tracked findings doc',
    strpos($characterization, "file_put_contents(\$root . '/docs/CHECKPOINT_0C_CHARACTERIZATION_FINDINGS.md'") === false
        && strpos($characterization, 'FAIL  characterization rewrote docs/CHECKPOINT_0C_CHARACTERIZATION_FINDINGS.md') !== false
);

$workflow = (string)file_get_contents($repoRoot . '/.github/workflows/test-gate.yml');
repo_hygiene_assert(
    'the pull request workflow runs the full gate',
    strpos($workflow, 'bash scripts/run_test_gate.sh --no-reset --report=json') !== false
        && strpos($workflow, '--changed-since=origin/main') === false
);
repo_hygiene_assert(
    'the required check job is still named gate',
    preg_match('/^  gate:\s*$/m', $workflow) === 1
);
repo_hygiene_assert(
    'migrations are also applied on a MySQL 8 service',
    strpos($workflow, 'image: mysql:8.0') !== false
        && strpos($workflow, 'php scripts/run_migrations.php --database=bakerysf_test') !== false
);

echo $failures . " failed\n";
exit($failures === 0 ? 0 : 1);
