<?php
/**
 * Staging-only hosted promotion approval.
 *
 * Approval snapshots the exact bytes currently on Staging. A restricted,
 * read-only Live worker pulls this manifest and those files; Git and localhost
 * are deliberately not part of the promotion gate.
 */

function bakery_hosted_live_queue_authorized(): bool {
    if (defined('IS_STAGING') && IS_STAGING
        && function_exists('bakery_user_has_role')
        && bakery_user_has_role(['administrator'])) {
        return true;
    }
    return PHP_SAPI === 'cli'
        && defined('BAKERY_HOSTED_LIVE_QUEUE')
        && BAKERY_HOSTED_LIVE_QUEUE === true
        && defined('IS_STAGING')
        && IS_STAGING;
}

function bakery_staging_live_approval_available(): bool {
    return bakery_hosted_live_queue_authorized();
}

function bakery_staging_live_approval_path(): string {
    return bakery_staging_live_export_root() . DIRECTORY_SEPARATOR . 'ready_for_live.json';
}

function bakery_staging_live_export_root(): string {
    return dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR . '.sourflour-promotion-export';
}

function bakery_staging_live_approval_latest(): ?array {
    $path = bakery_staging_live_approval_path();
    if (!is_file($path)) return null;
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', (string)@file_get_contents($path));
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/**
 * Root web files eligible for promotion, derived from disk with the SAME rule
 * as Test-BakeryDeployWebRootFile in scripts/deploy_manifest.ps1:
 * *.php / *.js / *.css / *.html / .htaccess minus the skip patterns mirrored
 * in bakery_staging_live_skip_name(), plus whitelist-only extras such as
 * staging-robots.txt (served as robots.txt on staging via root .htaccess).
 * Enumerating instead of hardcoding means this list can never drift from the
 * deploy surface again.
 *
 * Return shape unchanged: a flat list of root-relative file names.
 */
function bakery_staging_live_root_files(): array {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $allowedExtensions = ['.php' => true, '.js' => true, '.css' => true, '.html' => true];
    $whitelistExtras = ['staging-robots.txt' => true];
    $root = dirname(__DIR__);
    $files = [];
    foreach (scandir($root) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $absolute = $root . DIRECTORY_SEPARATOR . $name;
        if (!is_file($absolute) || is_link($absolute)) {
            continue;
        }
        if ($name !== '.htaccess' && !isset($allowedExtensions[strtolower((string)strrchr($name, '.'))]) && !isset($whitelistExtras[$name])) {
            continue;
        }
        if (bakery_staging_live_skip_name($name)) {
            continue;
        }
        $files[] = $name;
    }
    sort($files, SORT_STRING);
    $cached = $files;
    return $files;
}

function bakery_staging_live_skip_name(string $name): bool {
    foreach ([
        '*_backup.php', '*backup.php', '*_fixed.php', '*_optimized.php', '*_working.php',
        '*Copy*.php', 'debug*.php', 'simple-debug.php', 'simple_performance_test.php',
        'health_local.php', 'health_prod.php', 'health_driver.php', 'health_deploy.php',
        'driver_pages_probe.php', 'trace_driver_list.php', 'ping.php', 'run_sql_setup.php',
        'db_test.php', 'setup_directories.php', 'oauth_setup.php', 'auto_push_api.php',
        'sourflour.html', 'tmp_*.php', 'tmp_*.js', 'tmp_*.txt',
        'staging_update.php', 'oven_light.php', 'proof_window.php',
        'seed_portal_session_router.php', 'sf20.html',
        '.DS_Store', 'Thumbs.db', 'desktop.ini', '*.bak', '*~', '._*', '* (*).*',
    ] as $pattern) {
        if (fnmatch($pattern, $name, FNM_CASEFOLD)) return true;
    }
    return false;
}

/**
 * Same allow-list as scripts/hosted_promotion_worker.php promotion_safe_path().
 * The Live worker lives outside the web root and is not updated by file promotion,
 * so Staging must never put a rejected path in ready_for_live.json.
 */
function bakery_promotion_live_safe_relpath(string $path): bool
{
    return $path !== '' && strlen($path) <= 300 && $path[0] !== '/'
        && strpos($path, '..') === false && strpos($path, "\0") === false
        && (bool)preg_match('#^(?:\.htaccess|[A-Za-z0-9][A-Za-z0-9._/-]*)$#', $path)
        && !preg_match('#^(?:storage|database|scripts|tests|docs)(?:/|$)#', $path)
        && !preg_match('#(?:^|/)(?:\.env|\.git)(?:/|$)#', $path);
}

function bakery_staging_live_add_tree(array &$paths, string $root, string $relativeRoot, ?array $onlyNames = null): void {
    $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeRoot);
    if (!is_dir($absolute)) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($absolute, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->isLink() || bakery_staging_live_skip_name($file->getFilename())) continue;
        if ($onlyNames !== null && !in_array($file->getFilename(), $onlyNames, true)) continue;
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        if (!bakery_promotion_live_safe_relpath($relative)) {
            continue;
        }
        $paths[$relative] = $file->getPathname();
    }
}

function bakery_staging_live_snapshot_files(): array {
    $root = dirname(__DIR__);
    $paths = [];
    foreach (bakery_staging_live_root_files() as $relative) {
        if (!bakery_promotion_live_safe_relpath($relative)) {
            continue;
        }
        $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (is_file($absolute) && !is_link($absolute)) $paths[$relative] = $absolute;
    }
    foreach (['includes', 'css', 'assets', 'lang', 'vendor/phpmailer'] as $dir) {
        bakery_staging_live_add_tree($paths, $root, $dir);
    }
    ksort($paths, SORT_STRING);
    if (count($paths) < 50 || count($paths) > 2000) {
        throw new RuntimeException('Staging file snapshot is incomplete or unexpectedly large. Promotion was not queued.');
    }
    $hashCache = bakery_staging_live_hash_cache_read();
    $nextCache = [];
    $files = [];
    $totalBytes = 0;
    foreach ($paths as $relative => $absolute) {
        $size = (int)filesize($absolute);
        $mtime = (int)@filemtime($absolute);
        $totalBytes += $size;
        if ($size > 50 * 1024 * 1024 || $totalBytes > 500 * 1024 * 1024) {
            throw new RuntimeException('Staging file snapshot exceeds the promotion safety limit.');
        }
        $cached = $hashCache[$relative] ?? null;
        $hash = '';
        if (is_array($cached)
            && (int)($cached['size'] ?? -1) === $size
            && (int)($cached['mtime'] ?? -1) === $mtime
            && preg_match('/^[a-f0-9]{64}$/', (string)($cached['sha256'] ?? ''))
        ) {
            $hash = (string)$cached['sha256'];
        } else {
            $hash = hash_file('sha256', $absolute);
        }
        if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
            continue;
        }
        $nextCache[$relative] = ['size' => $size, 'mtime' => $mtime, 'sha256' => $hash];
        $files[] = ['path' => $relative, 'size' => $size, 'sha256' => $hash];
    }
    bakery_staging_live_hash_cache_write($nextCache);
    if (count($files) < 50) {
        throw new RuntimeException('Staging file snapshot is incomplete or unexpectedly large. Promotion was not queued.');
    }
    return $files;
}

function bakery_staging_live_hash_cache_path(): string {
    return bakery_staging_live_export_root() . DIRECTORY_SEPARATOR . 'file_hash_cache.json';
}

function bakery_staging_live_hash_cache_read(): array {
    $path = bakery_staging_live_hash_cache_path();
    $data = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
    return is_array($data) ? $data : [];
}

function bakery_staging_live_hash_cache_write(array $cache): void {
    $path = bakery_staging_live_hash_cache_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return;
    }
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(3));
    if (@file_put_contents($tmp, json_encode($cache, JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) !== false) {
        @rename($tmp, $path);
        @unlink($tmp);
    }
}

function bakery_staging_live_remote_status_cache_path(string $kind): string {
    return bakery_staging_live_export_root() . DIRECTORY_SEPARATOR . 'remote_status_' . $kind . '.json';
}

function bakery_staging_live_remote_status_cache_read(string $kind, int $maxAgeSeconds = 20): ?array {
    $path = bakery_staging_live_remote_status_cache_path($kind);
    if (!is_file($path) || (time() - (int)@filemtime($path)) > $maxAgeSeconds) {
        return null;
    }
    $data = json_decode((string)@file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

function bakery_staging_live_remote_status_cache_write(string $kind, array $data): void {
    $path = bakery_staging_live_remote_status_cache_path($kind);
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return;
    }
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(3));
    if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) !== false) {
        @rename($tmp, $path);
        @unlink($tmp);
    }
}

function bakery_staging_live_remote_status_cache_clear(?string $kind = null): void {
    foreach (($kind === null ? ['files', 'database'] : [$kind]) as $name) {
        $path = bakery_staging_live_remote_status_cache_path($name);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}

function bakery_pacific_display_time(string $value): string {
    $raw = trim($value);
    if ($raw === '') {
        return '';
    }
    try {
        $dt = new DateTimeImmutable($raw);
        $pacific = $dt->setTimezone(new DateTimeZone('America/Los_Angeles'));
        return bakery_format_user_stamp($pacific, 'M j, Y g:i A') . ' ' . $pacific->format('T');
    } catch (Throwable $e) {
        return $raw;
    }
}

function bakery_staging_live_decorate_status(?array $data): ?array {
    if (!is_array($data)) {
        return null;
    }
    foreach (['completed_at', 'started_at', 'approved_at', 'updated_at'] as $key) {
        if (!empty($data[$key]) && is_string($data[$key])) {
            $data[$key . '_display'] = bakery_pacific_display_time($data[$key]);
        }
    }
    return $data;
}

function bakery_staging_live_status(bool $ingestHistory = true, bool $bypassCache = false, bool $allowNetwork = true): ?array {
    if (!$bypassCache) {
        $cached = bakery_staging_live_remote_status_cache_read('files', 20);
        if (is_array($cached)) {
            if ($ingestHistory) {
                bakery_staging_live_history_ingest_live($cached, 'files');
            }
            return $cached;
        }
    }
    if (!$allowNetwork) {
        $stale = bakery_staging_live_remote_status_cache_read('files', 86400);
        if (is_array($stale)) {
            if ($ingestHistory) {
                bakery_staging_live_history_ingest_live($stale, 'files');
            }
            return $stale;
        }
        return null;
    }
    $context = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]);
    $raw = @file_get_contents('https://bakery.sourflour.org/bake/deploy_status.php', false, $context);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    $status = bakery_staging_live_decorate_status(is_array($data) ? $data : null);
    if (is_array($status)) {
        bakery_staging_live_remote_status_cache_write('files', $status);
        if ($ingestHistory) {
            bakery_staging_live_history_ingest_live($status, 'files');
        }
    }
    return $status;
}

function bakery_staging_live_history_path(): string {
    return bakery_staging_live_export_root() . DIRECTORY_SEPARATOR . 'operation_history.json';
}

/**
 * The history file holds every send with its full file list (several MB on
 * Staging). Decode it once per request: the copy is reused until the file
 * changes on disk, and a write here replaces it.
 *
 * @return array{events:list<array<string,mixed>>,scanned:array<string,string>}
 */
function bakery_staging_live_history_document(?array $replace = null): array {
    static $memo = [];
    $path = bakery_staging_live_history_path();
    clearstatcache(true, $path);
    $stamp = is_file($path) ? ((int)@filemtime($path) . ':' . (int)@filesize($path)) : '';
    if ($replace !== null) {
        $memo[$path] = ['stamp' => $stamp, 'doc' => $replace];
        return $replace;
    }
    if (isset($memo[$path]) && $memo[$path]['stamp'] === $stamp) {
        return $memo[$path]['doc'];
    }
    $data = $stamp !== '' ? json_decode((string)@file_get_contents($path), true) : null;
    $events = is_array($data) ? ($data['events'] ?? []) : [];
    $scanned = is_array($data) ? ($data['scanned'] ?? []) : [];
    $doc = [
        'events' => is_array($events) ? array_values(array_filter($events, 'is_array')) : [],
        'scanned' => is_array($scanned) ? array_map('strval', $scanned) : [],
    ];
    $memo[$path] = ['stamp' => $stamp, 'doc' => $doc];
    return $doc;
}

/** @return list<array<string,mixed>> */
function bakery_staging_live_history_read(): array {
    return bakery_staging_live_history_document()['events'];
}

/** @param array<string,mixed> $event */
function bakery_staging_live_history_append(array $event): void {
    bakery_staging_live_history_append_many([$event]);
}

/**
 * Add events whose id is not recorded yet, with one read and at most one
 * write. $scanned records release.json files already read (path => stamp),
 * so the next load can skip them.
 *
 * @param list<array<string,mixed>> $newEvents
 * @param array<string,string> $scanned
 */
function bakery_staging_live_history_append_many(array $newEvents, array $scanned = []): void {
    $doc = bakery_staging_live_history_document();
    $events = $doc['events'];
    $seen = [];
    foreach ($events as $existing) {
        $seen[(string)($existing['id'] ?? '')] = true;
    }
    $changed = false;
    foreach ($newEvents as $event) {
        $id = is_array($event) ? (string)($event['id'] ?? '') : '';
        if ($id === '' || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $events[] = $event;
        $changed = true;
    }
    foreach ($scanned as $key => $stamp) {
        if (($doc['scanned'][$key] ?? null) !== (string)$stamp) {
            $doc['scanned'][$key] = (string)$stamp;
            $changed = true;
        }
    }
    if (!$changed) {
        return;
    }
    if (count($events) > 400) {
        $events = array_slice($events, -400);
    }
    $doc['events'] = $events;
    $path = bakery_staging_live_history_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return;
    }
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(3));
    if (@file_put_contents($tmp, json_encode($doc, JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) !== false) {
        @rename($tmp, $path);
        @unlink($tmp);
        bakery_staging_live_history_document($doc);
    }
}

/** @param array<string,mixed> $record */
function bakery_staging_live_history_from_approval(array $record, string $kind): array {
    $status = (string)($record['status'] ?? 'queued');
    if ($status === 'approved_for_live') {
        $status = 'queued';
    }
    $release = (string)($record['release_id'] ?? '');
    $when = (string)($record['approved_at'] ?? $record['completed_at'] ?? $record['started_at'] ?? '');
    $files = [];
    foreach ((array)($record['files'] ?? []) as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $path = (string)($entry['path'] ?? '');
        if ($path === '') {
            continue;
        }
        $files[] = [
            'path' => $path,
            'size' => (int)($entry['size'] ?? 0),
            'sha256' => (string)($entry['sha256'] ?? ''),
        ];
    }
    return [
        'id' => $kind . '|' . $release . '|' . $status . '|' . $when,
        'kind' => $kind,
        'status' => $status,
        'release_id' => $release,
        'migration_id' => (string)($record['migration_id'] ?? ''),
        'file' => (string)($record['file'] ?? ''),
        'approved_by' => (string)($record['approved_by'] ?? ''),
        'at' => $when,
        'file_count' => (int)($record['file_count'] ?? count($files)),
        'sha256' => (string)($record['sha256'] ?? ''),
        'message' => (string)($record['public_message'] ?? $record['message'] ?? $record['classification'] ?? ''),
        'source' => 'staging',
        'files' => $files,
    ];
}

/** @param array<string,mixed> $status */
function bakery_staging_live_history_ingest_live(array $status, string $kind): void {
    $compact = function_exists('bakery_hosted_status_history_compact')
        ? bakery_hosted_status_history_compact($status, $kind)
        : null;
    $batch = [];
    if (is_array($compact) && in_array((string)($compact['status'] ?? ''), ['succeeded', 'failed', 'rolled_back'], true)
        && (string)($compact['release_id'] ?? '') !== '') {
        $compact['source'] = 'live';
        $batch[] = $compact;
    }
    foreach ((array)($status['history'] ?? []) as $event) {
        if (!is_array($event)) {
            continue;
        }
        $event['kind'] = (string)($event['kind'] ?? $kind);
        $event['source'] = (string)($event['source'] ?? 'live');
        if ((string)($event['id'] ?? '') === '') {
            $event['id'] = $event['kind'] . '|' . ($event['release_id'] ?? '') . '|' . ($event['status'] ?? '') . '|' . ($event['at'] ?? $event['completed_at'] ?? '');
        }
        $batch[] = $event;
    }
    if ($batch !== []) {
        bakery_staging_live_history_append_many($batch);
    }
}

/**
 * Release folders are written once. Read a release.json only when it is new
 * or changed since the last scan; the stamp list lives in the history file.
 *
 * @param array<string,string> $scanned collects path => stamp for every release seen
 * @return list<array<string,mixed>>
 */
function bakery_staging_live_history_scan_releases(string $root, string $kind, array &$scanned = []): array {
    $releases = $root . DIRECTORY_SEPARATOR . 'releases';
    if (!is_dir($releases)) {
        return [];
    }
    $known = bakery_staging_live_history_document()['scanned'];
    $events = [];
    foreach (scandir($releases) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $json = $releases . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . 'release.json';
        if (!is_file($json)) {
            continue;
        }
        $key = $kind . '/' . $name;
        $stamp = (int)@filemtime($json) . ':' . (int)@filesize($json);
        $scanned[$key] = $stamp;
        if (($known[$key] ?? null) === $stamp) {
            continue;
        }
        $record = json_decode((string)@file_get_contents($json), true);
        if (is_array($record)) {
            $events[] = bakery_staging_live_history_from_approval($record, $kind);
        }
    }
    return $events;
}

/**
 * One history row's file list, fetched when the Manager opens that row.
 * The board itself prints only the count: Staging keeps hundreds of sends,
 * and printing every list made Manager take about 25 seconds to answer.
 *
 * @return array{kind:string,rows:list<array{path:string,hash:string}>}|null
 */
function bakery_staging_live_history_event_files(string $id): ?array {
    if ($id === '') {
        return null;
    }
    foreach (bakery_staging_live_history_read() as $event) {
        if ((string)($event['id'] ?? '') !== $id) {
            continue;
        }
        $rows = [];
        $files = is_array($event['files'] ?? null) ? $event['files'] : [];
        if ($files !== []) {
            foreach ($files as $fileRow) {
                $path = is_array($fileRow) ? (string)($fileRow['path'] ?? '') : (string)$fileRow;
                $hash = is_array($fileRow) ? (string)($fileRow['sha256'] ?? '') : '';
                $rows[] = ['path' => $path, 'hash' => substr($hash, 0, 12)];
            }
            return ['kind' => 'files', 'rows' => $rows];
        }
        foreach ((array)($event['changed_files'] ?? []) as $path) {
            $rows[] = ['path' => (string)$path, 'hash' => ''];
        }
        return ['kind' => 'changed', 'rows' => $rows];
    }
    return null;
}

/** @return array{events:list<array<string,mixed>>,failed:int,files:int,database:int} */
function bakery_staging_live_history_board(): array {
    $scanned = [];
    $batch = bakery_staging_live_history_scan_releases(bakery_staging_live_export_root(), 'files', $scanned);
    if (function_exists('bakery_hosted_migration_export_root')) {
        $batch = array_merge($batch, bakery_staging_live_history_scan_releases(bakery_hosted_migration_export_root(), 'database', $scanned));
    }
    $latestFiles = bakery_staging_live_approval_latest();
    if (is_array($latestFiles)) {
        $batch[] = bakery_staging_live_history_from_approval($latestFiles, 'files');
    }
    if (function_exists('bakery_hosted_migration_latest')) {
        $latestMigration = bakery_hosted_migration_latest();
        if (is_array($latestMigration)) {
            $batch[] = bakery_staging_live_history_from_approval($latestMigration, 'database');
        }
    }
    bakery_staging_live_history_append_many($batch, $scanned);
    $events = bakery_staging_live_history_read();
    usort($events, static function ($a, $b) {
        return strcmp((string)($b['at'] ?? $b['completed_at'] ?? ''), (string)($a['at'] ?? $a['completed_at'] ?? ''));
    });
    $failed = 0;
    $files = 0;
    $database = 0;
    foreach ($events as $event) {
        $kind = (string)($event['kind'] ?? '');
        if ($kind === 'files') {
            $files++;
        } elseif ($kind === 'database') {
            $database++;
        }
        if (in_array((string)($event['status'] ?? ''), ['failed', 'rolled_back'], true)) {
            $failed++;
        }
    }
    return [
        'events' => $events,
        'failed' => $failed,
        'files' => $files,
        'database' => $database,
    ];
}

/**
 * Skip-list pages that a named Live file list must never carry.
 * Kept here as well as bakery_staging_live_skip_name() so a later edit to
 * the deploy skip patterns cannot quietly admit them.
 *
 * @return list<string>
 */
function bakery_staging_live_files_only_blocked_names(): array {
    return [
        'staging_update.php', 'oven_light.php', 'proof_window.php',
        'seed_portal_session_router.php', 'sf20.html',
    ];
}

function bakery_staging_live_path_in_promotion_set(string $path): bool {
    $root = dirname(__DIR__);
    $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
    if (!is_file($absolute) || is_link($absolute)) {
        return false;
    }
    $real = realpath($absolute);
    $realRoot = realpath($root);
    if ($real === false || $realRoot === false) {
        return false;
    }
    $prefix = $realRoot . DIRECTORY_SEPARATOR;
    if ($real !== $realRoot && strpos($real, $prefix) !== 0) {
        return false;
    }
    if (strpos($path, '/') === false) {
        $ext = strtolower((string)strrchr($path, '.'));
        $allowed = ['.php' => true, '.js' => true, '.css' => true, '.html' => true];
        return $path === '.htaccess' || $path === 'staging-robots.txt' || isset($allowed[$ext]);
    }
    $top = strstr($path, '/', true);
    if (in_array($top, ['includes', 'css', 'assets', 'lang'], true)) {
        return true;
    }
    return strpos($path, 'vendor/phpmailer/') === 0;
}

/**
 * @param list<string> $paths
 * @return list<string>
 */
function bakery_staging_live_files_only_normalize(array $paths): array {
    if ($paths === []) {
        throw new InvalidArgumentException('Files-only list is empty.');
    }
    $blocked = array_fill_keys(bakery_staging_live_files_only_blocked_names(), true);
    $out = [];
    foreach ($paths as $path) {
        $path = str_replace('\\', '/', trim((string)$path));
        if ($path === '') {
            throw new InvalidArgumentException('Empty files-only path.');
        }
        if (isset($out[$path])) {
            throw new InvalidArgumentException('Duplicate files-only path: ' . $path);
        }
        $base = basename($path);
        if (isset($blocked[$base]) || bakery_staging_live_skip_name($base)) {
            throw new InvalidArgumentException('Refusing skip-list file: ' . $path);
        }
        if (!bakery_promotion_live_safe_relpath($path) || !bakery_staging_live_path_in_promotion_set($path)) {
            throw new InvalidArgumentException('Path is outside the promotion set: ' . $path);
        }
        $out[$path] = true;
    }
    return array_keys($out);
}

/**
 * Hash the files on this disk and require each sha256 to match the caller.
 * On hosted Staging that disk is the Staging tree, so the caller passes the
 * sha256 of the same path at a git commit.
 *
 * @param list<string> $paths
 * @param array<string, string> $expectedHashes
 * @return list<array{path: string, size: int, sha256: string}>
 */
function bakery_staging_live_files_only_entries(array $paths, array $expectedHashes): array {
    $normalized = bakery_staging_live_files_only_normalize($paths);
    $root = dirname(__DIR__);
    $entries = [];
    foreach ($normalized as $path) {
        $expected = strtolower((string)($expectedHashes[$path] ?? ''));
        if (!preg_match('/^[a-f0-9]{64}$/', $expected)) {
            throw new InvalidArgumentException('Missing expected hash for ' . $path);
        }
        $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        $actual = hash_file('sha256', $absolute);
        if (!is_string($actual) || !hash_equals($expected, $actual)) {
            throw new RuntimeException('Staging hash does not match the given commit for ' . $path);
        }
        $entries[] = [
            'path' => $path,
            'size' => (int)filesize($absolute),
            'sha256' => $actual,
        ];
    }
    return $entries;
}

/**
 * @return array{commit: string, paths: list<string>, hashes: array<string, string>}
 */
function bakery_staging_live_read_files_only_manifest(string $manifestPath, string $stageRoot): array {
    $real = realpath($manifestPath);
    $tools = realpath(dirname(rtrim($stageRoot, '/')) . DIRECTORY_SEPARATOR . '.sourflour-stage-tools');
    if ($real === false || $tools === false || !is_file($real) || strpos($real, $tools . DIRECTORY_SEPARATOR) !== 0) {
        throw new RuntimeException('Refusing files-only manifest outside the stage tools directory.');
    }
    $data = json_decode((string)file_get_contents($real), true);
    if (!is_array($data)) {
        throw new RuntimeException('Files-only manifest is not JSON.');
    }
    $commit = strtolower((string)($data['commit'] ?? ''));
    if (!preg_match('/^[0-9a-f]{7,40}$/', $commit)) {
        throw new InvalidArgumentException('Files-only promotion requires a commit SHA.');
    }
    $files = $data['files'] ?? null;
    if (!is_array($files) || $files === []) {
        throw new InvalidArgumentException('Files-only manifest has no files.');
    }
    $paths = [];
    $hashes = [];
    foreach ($files as $entry) {
        if (!is_array($entry)) {
            throw new InvalidArgumentException('Files-only manifest entry is invalid.');
        }
        $path = (string)($entry['path'] ?? '');
        $hash = strtolower((string)($entry['sha256'] ?? ''));
        $paths[] = $path;
        $hashes[$path] = $hash;
    }
    return ['commit' => $commit, 'paths' => $paths, 'hashes' => $hashes];
}

/**
 * @param list<array<string, mixed>> $files
 * @return array<string, string>
 */
function bakery_staging_live_file_hash_map(array $files): array {
    $map = [];
    foreach ($files as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $path = (string)($entry['path'] ?? '');
        $hash = strtolower((string)($entry['sha256'] ?? ''));
        if ($path === '' || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
            continue;
        }
        $map[$path] = $hash;
    }
    return $map;
}

/**
 * Files whose bytes are new or different. Same hash is not sent again.
 *
 * @param list<array<string, mixed>> $current
 * @param list<array<string, mixed>> $baseline
 * @return list<array<string, mixed>>
 */
function bakery_staging_live_changed_files(array $current, array $baseline): array {
    $prior = bakery_staging_live_file_hash_map($baseline);
    $changed = [];
    foreach ($current as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $path = (string)($entry['path'] ?? '');
        $hash = strtolower((string)($entry['sha256'] ?? ''));
        if ($path === '' || ($prior[$path] ?? '') !== $hash) {
            $changed[] = $entry;
        }
    }
    return $changed;
}

/**
 * The last Staging manifest Live actually accepted. Null means the next
 * send must package the full set, because a short export would not match
 * what the Live worker asks to fetch.
 *
 * @return list<array<string, mixed>>|null
 */
function bakery_staging_live_confirmed_baseline(): ?array {
    $latest = bakery_staging_live_approval_latest();
    if (!is_array($latest)) {
        return null;
    }
    if ((string)($latest['scope'] ?? 'snapshot') !== 'snapshot') {
        return null;
    }
    $release = (string)($latest['release_id'] ?? '');
    if (!preg_match('/^stage-\d{8}-\d{6}-[a-f0-9]{6}$/', $release)) {
        return null;
    }
    $files = $latest['files'] ?? null;
    if (!is_array($files) || count($files) < 50) {
        return null;
    }
    $live = bakery_staging_live_status(false, true);
    if (!is_array($live) || (string)($live['status'] ?? '') !== 'succeeded') {
        return null;
    }
    if (!hash_equals($release, (string)($live['release_id'] ?? ''))) {
        return null;
    }
    return $files;
}

function bakery_staging_live_approval_submit(string $releaseId = '', string $commit = ''): array {
    if (!bakery_staging_live_approval_available()) {
        throw new RuntimeException('Live promotion is available only to administrators on Staging.');
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(600);
    }
    $files = bakery_staging_live_snapshot_files();
    $baseline = bakery_staging_live_confirmed_baseline();
    if ($baseline === null) {
        return bakery_staging_live_approval_publish($files, [
            'export_mode' => 'full',
            'changed_file_count' => count($files),
        ]);
    }
    $changed = bakery_staging_live_changed_files($files, $baseline);
    if ($changed === []) {
        $latest = bakery_staging_live_approval_latest();
        return [
            'status' => 'already_current',
            'release_id' => (string)($latest['release_id'] ?? ''),
            'file_count' => count($files),
            'changed_file_count' => 0,
            'export_mode' => 'diff',
        ];
    }
    $paths = [];
    foreach ($changed as $entry) {
        $paths[] = (string)($entry['path'] ?? '');
    }
    return bakery_staging_live_approval_publish($files, [
        'export_mode' => 'diff',
        'changed_file_count' => count($paths),
        'export_paths' => $paths,
    ]);
}

/**
 * Queue only the named files. Each Staging byte hash must already match the
 * given commit. Does not take the full snapshot.
 *
 * @param list<string> $paths
 * @param array<string, string> $expectedHashes
 */
function bakery_staging_live_approval_submit_files(array $paths, array $expectedHashes, string $commit): array {
    if (!bakery_staging_live_approval_available()) {
        throw new RuntimeException('Live promotion is available only to administrators on Staging.');
    }
    $commit = strtolower($commit);
    if (!preg_match('/^[0-9a-f]{7,40}$/', $commit)) {
        throw new InvalidArgumentException('Files-only promotion requires a commit SHA.');
    }
    $files = bakery_staging_live_files_only_entries($paths, $expectedHashes);
    return bakery_staging_live_approval_publish($files, [
        'scope' => 'files_only',
        'commit' => $commit,
    ]);
}

/**
 * @param list<array{path: string, size: int, sha256: string}> $files
 * @param array<string, string> $extra
 */
function bakery_staging_live_approval_publish(array $files, array $extra): array {
    if (!bakery_staging_live_approval_available()) {
        throw new RuntimeException('Live promotion is available only to administrators on Staging.');
    }
    $previous = bakery_staging_live_approval_latest();
    $releaseId = 'stage-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
    $path = bakery_staging_live_approval_path();
    $exportRoot = bakery_staging_live_export_root();
    $releasesRoot = $exportRoot . DIRECTORY_SEPARATOR . 'releases';
    if (!is_dir($releasesRoot) && !@mkdir($releasesRoot, 0700, true) && !is_dir($releasesRoot)) {
        throw new RuntimeException('Staging approval storage is not writable.');
    }
    $exportOnly = null;
    if (array_key_exists('export_paths', $extra)) {
        $listed = $extra['export_paths'];
        unset($extra['export_paths']);
        if (is_array($listed)) {
            $exportOnly = array_fill_keys(array_map('strval', $listed), true);
        }
    }
    $user = bakery_current_user();
    $record = [
        'format' => 2,
        'status' => 'approved_for_live',
        'release_id' => $releaseId,
        'approved_at' => gmdate('c'),
        'approved_at_local' => date('c'),
        'approved_by' => (string)($user['email'] ?? $user['username'] ?? 'administrator'),
        'environment' => 'staging',
        'file_count' => count($files),
        'files' => $files,
    ];
    foreach ($extra as $key => $value) {
        $record[$key] = $value;
    }
    $releaseTemp = $releasesRoot . DIRECTORY_SEPARATOR . $releaseId . '.tmp-' . bin2hex(random_bytes(3));
    $releasePath = $releasesRoot . DIRECTORY_SEPARATOR . $releaseId;
    if (!@mkdir($releaseTemp . DIRECTORY_SEPARATOR . 'files', 0700, true)) {
        throw new RuntimeException('Could not create the private Staging release export.');
    }
    $previousHashes = [];
    $previousFilesRoot = '';
    if (is_array($previous)) {
        foreach ((array)($previous['files'] ?? []) as $priorEntry) {
            if (!is_array($priorEntry)) {
                continue;
            }
            $priorPath = (string)($priorEntry['path'] ?? '');
            $priorHash = (string)($priorEntry['sha256'] ?? '');
            if ($priorPath !== '' && preg_match('/^[a-f0-9]{64}$/', $priorHash)) {
                $previousHashes[$priorPath] = $priorHash;
            }
        }
        $previousRelease = (string)($previous['release_id'] ?? '');
        if ($previousRelease !== '' && preg_match('/^stage-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$/', $previousRelease)) {
            $candidate = $releasesRoot . DIRECTORY_SEPARATOR . $previousRelease . DIRECTORY_SEPARATOR . 'files';
            if (is_dir($candidate)) {
                $previousFilesRoot = $candidate;
            }
        }
    }
    $webRoot = dirname(__DIR__);
    foreach ($files as $entry) {
        $relative = (string)$entry['path'];
        if ($exportOnly !== null && !isset($exportOnly[$relative])) {
            continue;
        }
        $source = $webRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $destination = $releaseTemp . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (!is_dir(dirname($destination)) && !@mkdir(dirname($destination), 0700, true) && !is_dir(dirname($destination))) {
            throw new RuntimeException('Could not prepare the private Staging release export.');
        }
        $linked = false;
        if ($previousFilesRoot !== ''
            && isset($previousHashes[$relative])
            && hash_equals($previousHashes[$relative], (string)$entry['sha256'])
        ) {
            $priorFile = $previousFilesRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if (is_file($priorFile) && !is_link($priorFile) && @link($priorFile, $destination)) {
                if ((int)filesize($destination) === (int)($entry['size'] ?? -1)) {
                    $linked = true;
                } else {
                    @unlink($destination);
                }
            }
        }
        if (!$linked && (!@copy($source, $destination) || !hash_equals((string)$entry['sha256'], hash_file('sha256', $destination)))) {
            throw new RuntimeException('Could not verify the private Staging release export.');
        }
        @chmod($destination, 0600);
    }
    if (@file_put_contents(
        $releaseTemp . DIRECTORY_SEPARATOR . 'release.json',
        json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL,
        LOCK_EX
    ) === false || !@rename($releaseTemp, $releasePath)) {
        throw new RuntimeException('Could not finalize the private Staging release export.');
    }
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL, LOCK_EX) === false
        || !@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Could not queue the Staging promotion.');
    }
    bakery_staging_live_remote_status_cache_clear('files');
    bakery_staging_live_history_append(bakery_staging_live_history_from_approval($record, 'files'));
    return $record;
}

/**
 * Staging home actions for a file send. Status does not compare schemas,
 * and neither path loads Manager Mode.
 */
function bakery_staging_live_files_home_request(): void
{
    if (PHP_SAPI === 'cli' || !defined('IS_STAGING') || !IS_STAGING) {
        return;
    }
    $isStatus = (string)($_GET['live_files_status'] ?? '') === '1';
    $isSend = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST'
        && (string)($_POST['action'] ?? '') === 'send_files_live';
    if (!$isStatus && !$isSend) {
        return;
    }
    if (!bakery_staging_live_approval_available()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Forbidden\n";
        exit;
    }
    if ($isStatus) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
        $status = bakery_staging_live_status(false, true);
        if (!is_array($status)) {
            $status = [
                'status' => 'unavailable',
                'message' => 'Live status is temporarily unavailable.',
            ];
        }
        echo json_encode([
            'status' => (string)($status['status'] ?? 'unknown'),
            'message' => (string)($status['message'] ?? ''),
            'release_id' => (string)($status['release_id'] ?? ''),
            'completed_at_display' => (string)($status['completed_at_display'] ?? ''),
            'file_count' => (int)($status['file_count'] ?? 0),
            'changed_file_count' => (int)($status['changed_file_count'] ?? 0),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }
    bakery_require_csrf();
    if (function_exists('set_time_limit')) {
        @set_time_limit(120);
    }
    @ignore_user_abort(true);
    $target = (defined('BASE_URL') ? BASE_URL : '/') . 'index.php';
    try {
        $record = bakery_staging_live_approval_submit();
        if ((string)($record['status'] ?? '') === 'already_current') {
            header('Location: ' . $target . '?files_live=current');
            exit;
        }
        $release = rawurlencode((string)($record['release_id'] ?? ''));
        $mode = (string)($record['export_mode'] ?? 'full') === 'diff' ? 'diff' : 'full';
        $count = (int)($record['changed_file_count'] ?? 0);
        header('Location: ' . $target . '?files_live=queued&release=' . $release . '&count=' . $count . '&mode=' . $mode);
        exit;
    } catch (Throwable $e) {
        error_log('staging live files send: ' . $e->getMessage());
        $note = trim((string)(preg_replace('/\s+/', ' ', $e->getMessage()) ?? ''));
        if (strlen($note) > 180) {
            $note = substr($note, 0, 180);
        }
        header('Location: ' . $target . '?files_live=failed&files_live_note=' . rawurlencode($note));
        exit;
    }
}

function bakery_staging_live_files_release_label(string $release): string
{
    return preg_match('/^stage-\d{8}-\d{6}-[a-f0-9]{6}$/', $release) === 1 ? $release : '';
}

/** Administrator controls on the Staging banner. No schema compare. */
function bakery_staging_live_files_banner_controls(): string
{
    if (!defined('IS_STAGING') || !IS_STAGING || !function_exists('bakery_csrf_field') || !function_exists('bakery_t')) {
        return '';
    }
    if (!function_exists('bakery_user_has_role') || !bakery_user_has_role(['administrator'])) {
        return '';
    }
    $action = (defined('BASE_URL') ? BASE_URL : '/') . 'index.php';
    $flag = (string)($_GET['files_live'] ?? '');
    $release = bakery_staging_live_files_release_label((string)($_GET['release'] ?? ''));
    $count = (int)($_GET['count'] ?? 0);
    if ($count < 0) {
        $count = 0;
    }
    $mode = (string)($_GET['mode'] ?? '') === 'diff' ? 'diff' : 'full';
    $note = '';
    if ($flag === 'current') {
        $note = bakery_t('env.live_current');
    } elseif ($flag === 'queued') {
        $note = bakery_t($mode === 'diff' ? 'env.live_queued' : 'env.live_queued_full', [
            'release' => $release !== '' ? $release : bakery_t('manager.live_queued'),
            'count' => (string)$count,
        ]);
    } elseif ($flag === 'failed') {
        $detail = trim((string)($_GET['files_live_note'] ?? ''));
        $detail = trim((string)(preg_replace('/\s+/', ' ', $detail) ?? ''));
        if ($detail === '' || strlen($detail) > 180 || strpbrk($detail, "<>\r\n") !== false) {
            $detail = '';
        }
        $note = bakery_t('env.live_failed');
        if ($detail !== '') {
            $note .= ' ' . $detail;
        }
    }
    $esc = static function (string $value): string {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    };
    $html = '<form method="post" action="' . $esc($action) . '" class="staging-live-files" data-live-files'
        . ' data-sending="' . $esc(bakery_t('env.live_sending')) . '"'
        . ' data-checking="' . $esc(bakery_t('env.live_checking')) . '"'
        . ' data-unavailable="' . $esc(bakery_t('env.live_status_unavailable')) . '"'
        . ' data-status-template="' . $esc(bakery_t('env.live_status')) . '"'
        . ' data-status-url="' . $esc($action . '?live_files_status=1') . '">';
    $html .= bakery_csrf_field();
    $html .= '<input type="hidden" name="action" value="send_files_live">';
    $html .= '<button type="submit" class="staging-live-files__send" data-live-files-send>'
        . $esc(bakery_t('env.live_send_files')) . '</button>';
    $html .= '<button type="button" class="staging-live-files__check" data-live-files-check>'
        . $esc(bakery_t('env.live_check_status')) . '</button>';
    $html .= '<span class="staging-live-files__note" data-live-files-note role="status"'
        . ($note === '' ? ' hidden' : '') . '>' . $esc($note) . '</span>';
    $html .= '</form>';
    $html .= <<<'JS'
<script>
(function () {
  var root = document.querySelector("[data-live-files]");
  if (!root) return;
  var send = root.querySelector("[data-live-files-send]");
  var check = root.querySelector("[data-live-files-check]");
  var note = root.querySelector("[data-live-files-note]");
  if (send) {
    root.addEventListener("submit", function () {
      send.disabled = true;
      send.textContent = root.getAttribute("data-sending") || "Sending files...";
    });
  }
  if (!check || !note) return;
  check.addEventListener("click", function () {
    check.disabled = true;
    note.hidden = false;
    note.textContent = root.getAttribute("data-checking") || "Checking Live...";
    fetch(root.getAttribute("data-status-url"), {
      credentials: "same-origin",
      headers: { "Accept": "application/json" }
    }).then(function (response) {
      if (!response.ok) throw new Error("status");
      return response.json();
    }).then(function (data) {
      var template = root.getAttribute("data-status-template") || ":status. :message";
      var status = String((data && data.status) || "unknown").replace(/_/g, " ");
      var message = String((data && data.message) || "");
      var when = String((data && data.completed_at_display) || "");
      var line = template.replace(":status", status).replace(":message", message);
      if (when) line += " " + when;
      note.textContent = line;
    }).catch(function () {
      note.textContent = root.getAttribute("data-unavailable") || "Live status is temporarily unavailable.";
    }).then(function () {
      check.disabled = false;
    });
  });
}());
</script>
JS;
    return $html;
}
