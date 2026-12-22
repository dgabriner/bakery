<?php
/**
 * One path to Staging: scripts/ci_stage_deploy.py and the two GitHub workflows
 * (.github/workflows/stage-main.yml, stage-branch.yml).
 * No network, no secrets: checks the deploy list, the Staging-only guard and
 * the workflow contracts.
 * Run by tests/run_deploy_surface_tests.php (not a suite of its own).
 * Usage: php tests/ci_stage_deploy_checks.php
 */
if (PHP_SAPI !== 'cli') { exit(1); }

$root = dirname(__DIR__);
$repoRoot = dirname($root);
$script = $root . '/scripts/ci_stage_deploy.py';
$fail = 0;
$assert = function ($ok, string $label) use (&$fail) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . PHP_EOL;
    if (!$ok) {
        $fail++;
    }
};

$python = null;
foreach (['python3', 'python', 'py -3'] as $candidate) {
    $out = [];
    $code = 1;
    @exec($candidate . ' -c "import sys; print(sys.version_info[0])" 2>&1', $out, $code);
    if ($code === 0 && trim((string)($out[0] ?? '')) === '3') {
        $python = $candidate;
        break;
    }
}
$assert($python !== null, 'Python 3 is available');

/** Run the script with a clean SFTP environment plus $env; returns [code, output]. */
$run = function (string $args, array $env = [], string $stdin = '') use ($python, $script, $root): array {
    $base = getenv();
    foreach (['SFTP_HOST', 'SFTP_USER', 'SFTP_PASSWORD', 'SFTP_REMOTE_ROOT', 'SFTP_TARGET'] as $name) {
        unset($base[$name]);
    }
    $proc = proc_open(
        $python . ' ' . escapeshellarg($script) . ' ' . $args,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        array_merge($base, $env)
    );
    if (!is_resource($proc)) {
        return [255, 'proc_open failed'];
    }
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out];
};

if ($python !== null) {
    // Deploy rules applied to a fixed list, without PowerShell.
    $rules = [
        'root_files' => ['index.php', 'staging-robots.txt'],
        'directories' => ['includes', 'css', 'assets', 'lang'],
        'exclude' => ['*_backup.php', 'debug*.php', 'staging_update.php', 'tmp_*.php', '*Copy*.php'],
        'optional' => [
            ['path' => 'vendor/phpmailer', 'files' => []],
            ['path' => 'uploads/driver_photos', 'files' => ['.htaccess']],
        ],
    ];
    $rulesPath = tempnam(sys_get_temp_dir(), 'stage_rules_');
    file_put_contents($rulesPath, json_encode($rules));
    $paths = implode("\n", [
        'index.php', 'login.php', '.htaccess', 'staging-robots.txt', 'notes.txt', 'README.md',
        'staging_update.php', 'tmp_probe.php', 'orders_backup.php', 'Orders Copy.php', 'DEBUG_x.php',
        'includes/config.php', 'includes/old_backup.php', 'css/app.css', 'lang/en.php',
        'vendor/phpmailer/src/PHPMailer.php', 'vendor/other/x.php',
        'uploads/driver_photos/.htaccess', 'uploads/driver_photos/a.jpg',
        'scripts/push_sftp_stage.ps1', 'tests/run_x.php', 'docs/a.md', 'storage/x.json',
        'database/schema/049_old.sql', 'database/schema/130_new_thing.sql', 'database/schema/readme.txt',
    ]);
    [$code, $out] = $run('scope --rules-json ' . escapeshellarg($rulesPath), [], $paths);
    @unlink($rulesPath);
    $scope = json_decode($out, true);
    $assert($code === 0 && is_array($scope), 'scope runs on a fixed rule set');
    $files = $scope['files'] ?? [];
    $assert(
        $files === [
            '.htaccess', 'css/app.css', 'includes/config.php', 'index.php', 'lang/en.php', 'login.php',
            'staging-robots.txt', 'uploads/driver_photos/.htaccess', 'vendor/phpmailer/src/PHPMailer.php',
        ],
        'scope keeps root web files, deploy folders and optional paths, and drops skip-list names'
    );
    $assert(($scope['schema'] ?? null) === ['database/schema/130_new_thing.sql'], 'only numbered schema files from 050 up are migrations');

    // Staging-only guard runs before any network or paramiko import.
    $stage = [
        'SFTP_HOST' => 'example.invalid',
        'SFTP_USER' => 'bakeryOS',
        'SFTP_PASSWORD' => 'not-a-real-password',
        'SFTP_REMOTE_ROOT' => 'staging.sourflour.org',
        'SFTP_TARGET' => 'dreamhost-stage',
    ];
    $deployArgs = 'deploy --commit ' . str_repeat('a', 40) . ' --source main --ref main --dry-run';
    [$code, $out] = $run($deployArgs, array_merge($stage, ['SFTP_REMOTE_ROOT' => 'bakery.sourflour.org/bake']));
    $assert($code !== 0 && stripos($out, 'Refusing') !== false && stripos($out, 'Live') !== false, 'deploy refuses the Live root');
    [$code, $out] = $run($deployArgs, array_merge($stage, ['SFTP_TARGET' => 'dreamhost-live']));
    $assert($code !== 0 && stripos($out, 'Refusing') !== false, 'deploy refuses a Live SFTP target');
    [$code, $out] = $run($deployArgs, array_merge($stage, ['SFTP_USER' => 'someoneelse']));
    $assert($code !== 0 && stripos($out, 'Refusing') !== false, 'deploy refuses any account but the Staging one');
    [$code, $out] = $run($deployArgs, array_merge($stage, ['SFTP_REMOTE_ROOT' => 'staging.sourflour.org/other']));
    $assert($code !== 0 && stripos($out, 'Refusing') !== false, 'deploy refuses a root that is not exactly Staging');
    [$code, $out] = $run($deployArgs, array_diff_key($stage, ['SFTP_PASSWORD' => true]));
    $assert($code !== 0 && strpos($out, 'Missing SFTP_PASSWORD') !== false, 'deploy stops when a Staging secret is missing');
    $assert(strpos($out, 'not-a-real-password') === false, 'deploy never prints the password');

    // The deploy list read from scripts/deploy_manifest.ps1 matches the
    // manifest's own Get-BakeryDeployFileList for tracked files.
    $ps = null;
    foreach (['pwsh', 'powershell'] as $candidate) {
        $o = [];
        $c = 1;
        @exec($candidate . ' -NoProfile -NonInteractive -Command "exit 0" 2>&1', $o, $c);
        if ($c === 0) {
            $ps = $candidate;
            break;
        }
    }
    if ($ps === null) {
        echo "SKIP  known failure: PowerShell not installed; deploy list not compared\n";
    } else {
        [$code, $out] = $run('manifest --commit HEAD');
        $manifest = json_decode($out, true);
        $list = $manifest['files'] ?? [];
        $assert($code === 0 && count($list) >= 50 && count($list) <= 2000, 'manifest lists a plausible number of deploy files');
        foreach (['login.php', 'index.php', '.htaccess', 'includes/config.php', 'lang/en.php', 'lang/es.php'] as $must) {
            $assert(in_array($must, $list, true), "deploy list includes $must");
        }
        $outside = array_filter($list, function ($p) {
            return (bool)preg_match('#^(scripts|tests|docs|database|storage)/#', $p)
                || preg_match('#(^|/)(\.env|staging_update\.php|sf20\.html)$#', $p);
        });
        $assert($outside === [], 'deploy list holds no scripts, tests, docs, database, storage, .env or Staging-only page');

        $tracked = [];
        exec('git -C ' . escapeshellarg($root) . ' ls-files', $tracked);
        $tracked = array_flip(array_map('trim', $tracked));
        $psOut = [];
        $psCmd = ". ./scripts/deploy_manifest.ps1; Get-BakeryDeployFileList -BakeryRoot (Get-Location).Path";
        $cwd = getcwd();
        chdir($root);
        exec($ps . ' -NoProfile -NonInteractive -Command ' . escapeshellarg($psCmd), $psOut, $psCode);
        chdir($cwd);
        $fromPs = [];
        foreach ($psOut as $line) {
            $line = preg_replace('#/+#', '/', str_replace('\\', '/', trim($line)));
            if ($line !== '' && isset($tracked[$line])) {
                $fromPs[] = $line;
            }
        }
        // PowerShell on Linux hides dotfiles from Get-ChildItem without -Force.
        $notDot = function ($p) { return strpos(basename($p), '.') !== 0; };
        $a = array_values(array_filter($list, $notDot));
        $b = array_values(array_filter(array_unique($fromPs), $notDot));
        sort($a);
        sort($b);
        $assert($psCode === 0 && $a === $b, 'deploy list matches Get-BakeryDeployFileList (' . count($a) . ' files)');
        if ($a !== $b) {
            echo '      only here: ' . implode(', ', array_slice(array_diff($a, $b), 0, 8)) . PHP_EOL;
            echo '      only in PowerShell: ' . implode(', ', array_slice(array_diff($b, $a), 0, 8)) . PHP_EOL;
        }
    }
}

// Workflow contracts.
$mainWf = (string)@file_get_contents($repoRoot . '/.github/workflows/stage-main.yml');
$branchWf = (string)@file_get_contents($repoRoot . '/.github/workflows/stage-branch.yml');
$gateWf = (string)@file_get_contents($repoRoot . '/.github/workflows/test-gate.yml');
$assert($mainWf !== '' && $branchWf !== '', 'both Staging workflows exist');
$assert(
    strpos($mainWf, 'workflow_run:') !== false
        && strpos($mainWf, 'workflows: ["Bakery test gate"]') !== false
        && strpos($mainWf, "github.event.workflow_run.conclusion == 'success'") !== false
        && strpos($mainWf, "github.event.workflow_run.head_branch == 'main'") !== false
        && preg_match('/^name: Bakery test gate\r?$/m', $gateWf) === 1,
    'stage-main runs only after the test gate passes on main'
);
$assert(strpos($mainWf, 'ref: ${{ github.event.workflow_run.head_sha }}') !== false, 'stage-main deploys the commit the gate passed');
$assert(strpos($branchWf, 'workflow_dispatch:') !== false, 'stage-branch is started by hand');
$assert(stripos($branchWf, 'next deploy from main replaces it') !== false, 'stage-branch warns that main replaces it');
$assert(
    strpos($branchWf, "github.ref != 'refs/heads/main'") !== false
        && strpos($branchWf, 'python tools/bakery/scripts/ci_stage_deploy.py') !== false,
    'stage-branch runs the deploy script from main, not from the branch'
);
foreach (['stage-main' => $mainWf, 'stage-branch' => $branchWf] as $name => $body) {
    $assert(strpos($body, 'group: staging-deploy') !== false && strpos($body, 'cancel-in-progress: false') !== false, "$name shares the staging-deploy queue");
    $assert(strpos($body, 'SFTP_TARGET: dreamhost-stage') !== false, "$name sets the Staging SFTP target");
    $assert(stripos($body, 'bakery.sourflour.org') === false, "$name never mentions the Live host");
    $secrets = [];
    preg_match_all('/secrets\.([A-Z0-9_]+)/', $body, $secrets);
    $names = array_unique($secrets[1]);
    sort($names);
    $assert(
        $names === ['STAGING', 'STAGING_SFTP_HOST', 'STAGING_SFTP_PASSWORD', 'STAGING_SFTP_REMOTE_ROOT', 'STAGING_SFTP_USER'],
        "$name reads only the Staging secrets (four, or the one STAGING bundle)"
    );
    $inline = array_filter(explode("\n", $body), function ($line) {
        return preg_match('/\$\{\{\s*(inputs|github\.event)\./', $line) === 1
            && preg_match('/^\s*(-\s+)?(name|if|ref|[A-Za-z_]+):\s/', $line) !== 1
            && preg_match('/^\s*(github\.event\.workflow_run\.[a-z_.]+ ==|&&)/', ltrim($line)) !== 1;
    });
    $assert($inline === [], "$name passes inputs to shell through env, never inline");
}
$assert(strpos($gateWf, 'secrets.') === false, 'the test gate still holds no secrets');

echo $fail === 0 ? "\nAll Staging deploy checks passed\n" : "\n$fail failed\n";
exit($fail === 0 ? 0 : 1);
