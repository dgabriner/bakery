# Fail-closed, local-only reset/migration/lint/regression gate. Never deploys.
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$php = 'php'

& $php (Join-Path $root 'scripts\verify_local_env.php')
if ($LASTEXITCODE -ne 0) { throw 'Local environment verification failed.' }

# One user of bakerysf_test at a time. Hold the named lock for the whole run
# (scripts\gate_db_lock.php); child suites see BAKERY_TEST_DB_LOCK=held and share it.
# Another gate or suite already running stops this run with BUSY.
# $env:BAKERY_TEST_DB_LOCK_WAIT = seconds queues behind it instead.
$lockHolder = $null
if ($env:BAKERY_TEST_DB_LOCK -ne 'held') {
    $lockWait = 0
    if ($env:BAKERY_TEST_DB_LOCK_WAIT) { $lockWait = [int]$env:BAKERY_TEST_DB_LOCK_WAIT }
    $startInfo = New-Object System.Diagnostics.ProcessStartInfo
    $startInfo.FileName = $php
    $startInfo.Arguments = ('"{0}" hold --wait={1} "--label=desktop gate in {2}"' -f (Join-Path $root 'scripts\gate_db_lock.php'), $lockWait, $root)
    $startInfo.UseShellExecute = $false
    $startInfo.RedirectStandardInput = $true
    $startInfo.RedirectStandardOutput = $true
    $lockHolder = [System.Diagnostics.Process]::Start($startInfo)
    $lockLine = $lockHolder.StandardOutput.ReadLine()
    if ($lockLine -ne 'LOCKED') {
        $lockHolder.StandardInput.Close()
        [void]$lockHolder.WaitForExit(5000)
        if (-not $lockLine) { $lockLine = 'the lock helper did not answer' }
        throw "bakerysf_test lock: $lockLine"
    }
    $env:BAKERY_TEST_DB_LOCK = 'held'
}

try {
    $snapshotDir = Join-Path $root 'storage\dumps\nightly'
    $snapshot = Get-ChildItem $snapshotDir -Filter 'live_*.sql.gz' -File | Sort-Object Name -Descending | Select-Object -First 1
    if (-not $snapshot) { throw 'No verified production snapshot exists under storage\dumps\nightly.' }
    & $php (Join-Path $root 'scripts\refresh_local_from_snapshot.php') "--snapshot=$($snapshot.FullName)" --target=bakerysf_test
    if ($LASTEXITCODE -ne 0) { throw 'Production-derived isolated test refresh failed.' }
    $env:DB_NAME = 'bakerysf_test'
    $env:USE_PROD_DB = 'false'

    # .claude holds nested agent worktrees; lint only this checkout.
    $lintExclude = @('vendor', 'storage', 'tmp', 'tmp_catalog_repairs', 'breadeducation', 'domain_root', '.claude')
    $lintFiles = Get-ChildItem $root -Recurse -Filter '*.php' -File | Where-Object {
        $relative = $_.FullName.Substring($root.Length).TrimStart('\')
        ($lintExclude | ForEach-Object { $relative -notlike "$_\*" }) -notcontains $false -and
        $_.Name -notin @('db_test.php', 'test_db.php')
    }
    foreach ($file in $lintFiles) {
        & $php -l $file.FullName
        if ($LASTEXITCODE -ne 0) { throw "PHP lint failed: $($file.FullName)" }
    }

    Get-ChildItem (Join-Path $root 'tests') -Filter 'run_*.php' -File | Sort-Object Name | ForEach-Object {
        & $php $_.FullName
        if ($LASTEXITCODE -ne 0) { throw "Test failed: $($_.Name)" }
    }
    Write-Host 'PASS  Local test gate completed without any production target.'
}
finally {
    if ($lockHolder) {
        $lockHolder.StandardInput.Close()
        [void]$lockHolder.WaitForExit(10000)
        Remove-Item Env:BAKERY_TEST_DB_LOCK -ErrorAction SilentlyContinue
    }
}
