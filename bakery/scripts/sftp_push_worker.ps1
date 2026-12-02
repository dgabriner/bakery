# Background debounce worker for queue_sftp_push.ps1 (do not run directly).
#
# Every run leaves storage\deploy\stage\LAST_RESULT.json so the header widget
# and `auto_push_watcher_ctl.ps1 status` can say what happened. A failed push
# is retried once after a minute; if it still fails, the request stays queued
# and the watchdog (`auto_push_watcher_ctl.ps1 ensure`, every 5 minutes) tries
# again until the consecutive-failure cap is reached.
param(
    [Parameter(Mandatory = $true)][string]$BakeryRoot,
    [Parameter(Mandatory = $true)][int]$DelaySeconds
)

$ErrorActionPreference = "Stop"

$deployDir = Join-Path $BakeryRoot "storage\deploy"
$stageDir = Join-Path $deployDir "stage"
$requestPath = Join-Path $deployDir ".push_request"
$lockPath = Join-Path $deployDir ".push_lock"
$workerFlag = Join-Path $deployDir ".push_worker"
$logPath = Join-Path $deployDir "auto_push.log"
$resultPath = Join-Path $stageDir "LAST_RESULT.json"
$pushScript = Join-Path $BakeryRoot "scripts\push_sftp_stage.ps1"
if ((Split-Path $pushScript -Leaf) -ne 'push_sftp_stage.ps1') {
    throw "Worker refused a non-staging push script."
}

function Write-AutoPushLog([string]$Message) {
    $line = "{0}  {1}" -f (Get-Date -Format "yyyy-MM-dd HH:mm:ss"), $Message
    for ($i = 0; $i -lt 5; $i++) {
        try { Add-Content -Path $logPath -Value $line -Encoding UTF8 -ErrorAction Stop; return } catch { Start-Sleep -Milliseconds 200 }
    }
}

function Get-PreviousFailures {
    if (-not (Test-Path -LiteralPath $resultPath)) { return 0 }
    try {
        $prev = Get-Content -LiteralPath $resultPath -Raw -Encoding UTF8 | ConvertFrom-Json
        if ($prev.ok) { return 0 }
        return [int]$prev.consecutive_failures
    } catch { return 0 }
}

function Save-PushResult([bool]$Ok, [int]$ExitCode, [string]$Summary, [string[]]$Tail) {
    New-Item -ItemType Directory -Force -Path $stageDir | Out-Null
    $failures = if ($Ok) { 0 } else { (Get-PreviousFailures) + 1 }
    [ordered]@{
        at = (Get-Date).ToUniversalTime().ToString("o")
        ok = $Ok
        exit_code = $ExitCode
        summary = $Summary
        consecutive_failures = $failures
        tail = @($Tail | Select-Object -Last 6)
    } | ConvertTo-Json -Compress | Set-Content -LiteralPath $resultPath -Encoding UTF8
}

function Restore-PushRequest([string]$Reason) {
    @{ at = (Get-Date).ToUniversalTime().ToString("o"); reason = $Reason; path = "" } |
        ConvertTo-Json -Compress | Set-Content -Path $requestPath -Encoding UTF8
}

function Wait-PushLock {
    # push_sftp_stage.ps1 owns .push_lock - do not acquire it here or the child deadlocks.
    $deadline = (Get-Date).AddMinutes(5)
    while (Test-Path -LiteralPath $lockPath) {
        try {
            $lock = Get-Content -LiteralPath $lockPath -Raw -Encoding UTF8 | ConvertFrom-Json
            $lockPid = [int]$lock.pid
            if ($lockPid -gt 0 -and -not (Get-Process -Id $lockPid -ErrorAction SilentlyContinue)) {
                Remove-Item -LiteralPath $lockPath -Force -ErrorAction SilentlyContinue
                return $true
            }
        } catch {
            Remove-Item -LiteralPath $lockPath -Force -ErrorAction SilentlyContinue
            return $true
        }
        if ((Get-Date) -gt $deadline) { return $false }
        Start-Sleep -Seconds 3
    }
    return $true
}

function Invoke-StagePush {
    # Invoke the child directly instead of Start-Process. Some GUI hosts provide
    # both PATH and Path in their inherited environment. Windows accepts that,
    # but Windows PowerShell's Start-Process copies the variables into a
    # case-insensitive dictionary and throws before the push script can run.
    # A direct native invocation preserves the inherited environment as-is.
    $prevEap = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    $outLog = Join-Path $deployDir ("push_stdout_{0}.log" -f $PID)
    $errLog = Join-Path $deployDir ("push_stderr_{0}.log" -f $PID)
    $pushExit = 1
    $lines = @()
    try {
        Push-Location $BakeryRoot
        try {
            & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $pushScript `
                1> $outLog 2> $errLog
            $pushExit = [int]$LASTEXITCODE
        } finally {
            Pop-Location
        }

        foreach ($part in @($outLog, $errLog)) {
            if (-not (Test-Path -LiteralPath $part)) { continue }
            try {
                $text = Get-Content -LiteralPath $part -Raw -ErrorAction SilentlyContinue
                if ($text) {
                    $partLines = @($text -split "`r?`n" | Where-Object { $_.Trim() -ne '' })
                    $lines += $partLines
                    # Normalize to UTF-8 lines in the main auto_push log.
                    $partLines | ForEach-Object { Write-AutoPushLog $_ }
                }
            } catch { }
            Remove-Item -LiteralPath $part -Force -ErrorAction SilentlyContinue
        }
    } finally {
        $ErrorActionPreference = $prevEap
        Remove-Item -LiteralPath $outLog, $errLog -Force -ErrorAction SilentlyContinue
    }
    return @{ exit = $pushExit; lines = $lines }
}

function Get-PushSummary([string[]]$Lines, [bool]$Ok) {
    $pattern = if ($Ok) { '(?i)^\s*(Uploaded \d+/\d+ file|Nothing to upload)' } else { '(?i)(error|fail|refus|lint|parse|denied|timeout)' }
    $hit = @($Lines | Where-Object { $_ -match $pattern } | Select-Object -Last 1)
    if ($hit.Count -gt 0) { return ([string]$hit[0]).Trim() }
    if ($Lines.Count -gt 0) { return ([string]$Lines[-1]).Trim() }
    return $(if ($Ok) { 'Staging push finished' } else { 'Staging push failed' })
}

try {
    @{ pid = $PID; started = (Get-Date).ToUniversalTime().ToString("o") } |
        ConvertTo-Json -Compress |
        Set-Content -Path $workerFlag -Encoding UTF8

    while ($true) {
        if (-not (Test-Path $requestPath)) { break }
        $lastWrite = (Get-Item $requestPath).LastWriteTimeUtc
        $quietFor = ([datetime]::UtcNow - $lastWrite).TotalSeconds
        if ($quietFor -ge $DelaySeconds) { break }
        Start-Sleep -Seconds 2
    }

    if (-not (Test-Path $requestPath)) { exit 0 }

    $maxAttempts = 2
    for ($attempt = 1; $attempt -le $maxAttempts; $attempt++) {
        if (-not (Wait-PushLock)) {
            # Leave the request queued; the watchdog retries after the other push ends.
            Write-AutoPushLog "ERROR lock timeout waiting for in-flight push (request kept)"
            Save-PushResult $false 1 'Another staging push was still running; will retry' @()
            exit 1
        }

        Remove-Item $requestPath -Force -ErrorAction SilentlyContinue
        Write-AutoPushLog ("PUSH start attempt=" + $attempt)
        $run = Invoke-StagePush
        Write-AutoPushLog ("PUSH done exit=" + $run.exit)

        if ($run.exit -eq 0) {
            Save-PushResult $true 0 (Get-PushSummary $run.lines $true) $run.lines
            exit 0
        }

        Save-PushResult $false $run.exit (Get-PushSummary $run.lines $false) $run.lines
        if ($attempt -lt $maxAttempts) {
            # A newer edit may already have queued a request; either way, try again.
            Write-AutoPushLog "RETRY in 60s after failed push"
            Start-Sleep -Seconds 60
            if (Test-Path -LiteralPath (Join-Path $deployDir ".auto_push_disabled")) { break }
        }
    }

    # Still failing: keep the work queued so it is not lost. The watchdog
    # picks it up, and the next edit re-queues it anyway.
    Restore-PushRequest 'retry-after-failure'
    Write-AutoPushLog "PUSH failed twice; request kept for the watchdog"
    exit 1
} catch {
    Write-AutoPushLog ("ERROR " + $_.Exception.Message)
    try { Save-PushResult $false 1 ("Worker error: " + $_.Exception.Message) @() } catch { }
} finally {
    Remove-Item $workerFlag -Force -ErrorAction SilentlyContinue
}
