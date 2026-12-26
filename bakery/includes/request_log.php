<?php
/**
 * One row per server request in request_log (schema 120).
 *
 * bakery_request_log_begin() runs from the error boundary at bootstrap. It
 * stamps the request with a 12-hex token, sends that token to the browser in a
 * Server-Timing header, and registers one shutdown function. At shutdown the
 * row is written with a single INSERT on the page's own connection.
 *
 * The browser half (includes/login_audit.js) reads the token from the
 * navigation timing entry and sends load timing with the page_view beacon it
 * already posts. login_audit_api.php calls bakery_request_log_client_timing()
 * to fill the client_* columns, so timing costs no extra request.
 *
 * Kept: user id, role, page, a named view or action, status, timing, error id,
 * and coarse device fields. Never kept: query strings, form values, IP
 * address, the user agent string, names or phone numbers.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/** Days of request_log to keep. */
function bakery_request_log_retention_days(): int
{
    return defined('BAKERY_REQUEST_LOG_DAYS') ? max(7, (int)BAKERY_REQUEST_LOG_DAYS) : 90;
}

/** A request slower than this is logged even on a quiet endpoint. */
function bakery_request_log_slow_ms(): int
{
    return 1500;
}

/** @return array<string,mixed> */
function &bakery_request_log_state(): array
{
    static $state = [
        'active' => false,
        'deferred' => false,
        'done' => false,
        'skip' => false,
        'start' => 0.0,
        'token' => '',
        'error' => null,
        'error_id' => null,
        'warnings' => 0,
    ];
    return $state;
}

function bakery_request_log_begin(): void
{
    $state = &bakery_request_log_state();
    if ($state['active'] || PHP_SAPI === 'cli') {
        return;
    }
    if (defined('BAKERY_REQUEST_LOG_OFF') && BAKERY_REQUEST_LOG_OFF) {
        return;
    }
    // A laptop pointed at the Live database must not add its own browsing to
    // Live's request_log. (USE_PROD_DB is false on the Live host itself.)
    if (defined('USE_PROD_DB') && USE_PROD_DB) {
        return;
    }
    $state['active'] = true;
    $state['start'] = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float)$_SERVER['REQUEST_TIME_FLOAT'] : microtime(true);
    $state['token'] = bin2hex(random_bytes(6));
    if (!headers_sent()) {
        header('Server-Timing: rl;desc="' . $state['token'] . '", oc;desc="' . bakery_request_log_opcache_token() . '"', false);
        // Chrome on Android reports "Android 10" in every user agent. These
        // hints give the real version and network class on later requests.
        header('Accept-CH: Sec-CH-UA-Platform-Version, ECT', false);
    }
    register_shutdown_function('bakery_request_log_finish');
}

function bakery_request_log_token(): string
{
    $state = &bakery_request_log_state();
    return (string)$state['token'];
}

/** 1 when this process has OPcache on, 0 when it is off, ? when status is blocked. */
function bakery_request_log_opcache_token(): string
{
    if (!function_exists('opcache_get_status')) {
        return '0';
    }
    $status = @opcache_get_status(false);
    if (is_array($status)) {
        return !empty($status['opcache_enabled']) ? '1' : '0';
    }
    $enabled = PHP_SAPI === 'cli'
        ? filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOLEAN)
        : filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
    return $enabled ? '?' : '0';
}

/** Do not log this request (for example a file download that streams). */
function bakery_request_log_skip(): void
{
    $state = &bakery_request_log_state();
    $state['skip'] = true;
}

/** @param string $kind exception, fatal or handled */
function bakery_request_log_note_error(string $kind, ?string $errorId = null): void
{
    $state = &bakery_request_log_state();
    $state['error'] = substr(preg_replace('/[^a-z_]/', '', strtolower($kind)) ?: 'error', 0, 12);
    if ($errorId !== null && $errorId !== '') {
        $state['error_id'] = substr($errorId, 0, 16);
    }
}

function bakery_request_log_note_warning(): void
{
    $state = &bakery_request_log_state();
    $state['warnings'] = min(65535, (int)$state['warnings'] + 1);
}

/**
 * Endpoints that phones poll or beacon. They are logged only when they fail
 * or run slow, so they do not drown out real page loads.
 *
 * @return list<string>
 */
function bakery_request_log_quiet_pages(): array
{
    return [
        'login_audit_api',
        'client_error_api',
        'driver_session_ping',
        'global_gps_handler',
        'build_id',
        'ping',
        'auto_push_api',
        'health_local',
        'health_check',
    ];
}

/**
 * page:view pairs that are polled from an open page.
 *
 * @return list<string>
 */
function bakery_request_log_quiet_views(): array
{
    return [
        'route_manager:get_deliveries',
        'driver:log_gps',
        'watcher:poll',
    ];
}

/** @return list<string> */
function bakery_request_log_job_pages(): array
{
    return ['demand_self_heal'];
}

/**
 * Pages that stream a photo or file through PHP. An <img> tag requests them,
 * so one screen of thumbnails is many requests; they are logged like quiet
 * endpoints, only when they fail or run slow.
 *
 * @return list<string>
 */
function bakery_request_log_media_pages(): array
{
    return ['driver_photo', 'customer_portal_delivery_photo', 'text_media', 'sfb_media'];
}

function bakery_request_log_base_path(): string
{
    static $base = null;
    if ($base !== null) {
        return $base;
    }
    $base = '/';
    if (defined('BASE_URL')) {
        $path = parse_url((string)BASE_URL, PHP_URL_PATH);
        if (is_string($path) && $path !== '') {
            $base = '/' . trim($path, '/') . '/';
            if ($base === '//') {
                $base = '/';
            }
        }
    }
    return $base;
}

/**
 * Page key from a URL path or SCRIPT_NAME: "/bake/driver.php" -> "driver",
 * "/bake/" -> "index". The server row and the browser beacon use the same key.
 */
function bakery_request_log_page_from_path(string $path, ?string $basePath = null): string
{
    $path = explode('#', $path, 2)[0];
    $path = explode('?', $path, 2)[0];
    $path = str_replace('\\', '/', $path);
    $base = $basePath ?? bakery_request_log_base_path();
    if ($base !== '/' && stripos($path, $base) === 0) {
        $path = substr($path, strlen($base));
    }
    $path = trim($path, '/');
    if ($path === '') {
        return 'index';
    }
    if (substr($path, -1) === '/') {
        $path .= 'index';
    }
    $path = strtolower((string)preg_replace('/\.php$/i', '', $path));
    $path = (string)preg_replace('/[^a-z0-9_\/.-]/', '', $path);
    $path = substr($path, 0, 80);
    return $path !== '' ? $path : 'unknown';
}

function bakery_request_log_clean_key($value): ?string
{
    if (!is_scalar($value)) {
        return null;
    }
    $value = strtolower(trim((string)$value));
    return preg_match('/^[a-z][a-z0-9_-]{0,39}$/', $value) ? $value : null;
}

/**
 * A named view or action from the request. Free text, ids and tokens never
 * match the pattern, so they are never stored.
 *
 * @param array<string,mixed> $get
 * @param array<string,mixed> $post
 */
function bakery_request_log_view_key(string $method, array $get, array $post): ?string
{
    if ($method === 'POST') {
        $fromPost = bakery_request_log_clean_key($post['action'] ?? null);
        if ($fromPost !== null) {
            return $fromPost;
        }
    }
    foreach (['view', 'tab', 'stage', 'step', 'mode', 'filter', 'section', 'action'] as $key) {
        $value = bakery_request_log_clean_key($get[$key] ?? null);
        if ($value !== null) {
            return $value;
        }
    }
    return null;
}

/**
 * page: a full-page GET. save: a full-page form POST. api: fetch or XHR.
 * job: background work a page load starts. media: an image, script, style,
 * font or file the browser fetched for a page (an <img> pointing at a PHP
 * file, for example).
 *
 * @param array<string,mixed> $server
 */
function bakery_request_log_kind(string $page, string $method, array $server): string
{
    $name = basename($page);
    if (in_array($name, bakery_request_log_job_pages(), true) || strpos($name, 'cron_') === 0) {
        return 'job';
    }
    $dest = strtolower((string)($server['HTTP_SEC_FETCH_DEST'] ?? ''));
    $requestedWith = strtolower((string)($server['HTTP_X_REQUESTED_WITH'] ?? ''));
    $accept = strtolower((string)($server['HTTP_ACCEPT'] ?? ''));
    // Sec-Fetch-Dest names what the browser will do with the answer. Anything
    // other than a document, a frame or a fetch is a sub-resource.
    $documentDests = ['', 'document', 'iframe', 'frame', 'nested-document', 'empty'];
    if (!in_array($dest, $documentDests, true)) {
        return 'media';
    }
    // A photo page is media however it was opened. Browsers without
    // Sec-Fetch-Dest (Safari before 16.4, old Android) are also told apart by
    // an image-only Accept header.
    if ($method === 'GET' && in_array($name, bakery_request_log_media_pages(), true)) {
        return 'media';
    }
    if ($dest === '' && strpos($accept, 'image/') === 0 && strpos($accept, 'text/html') === false) {
        return 'media';
    }
    $apiName = substr($name, -4) === '_api'
        || preg_match('/^(get|api|ajax|upload)_/', $name)
        || in_array($name, bakery_request_log_quiet_pages(), true);
    $acceptsJsonOnly = strpos($accept, 'application/json') !== false && strpos($accept, 'text/html') === false;
    if ($apiName || $dest === 'empty' || $requestedWith === 'xmlhttprequest' || $acceptsJsonOnly) {
        return 'api';
    }
    return $method === 'POST' ? 'save' : 'page';
}

/**
 * Coarse device fields from request headers. The user agent string itself is
 * never stored.
 *
 * @param array<string,mixed> $server
 * @return array{device:string,os:string,os_major:?int,browser:string,browser_major:?int,ect:?string,save_data:int}
 */
function bakery_request_log_client(array $server): array
{
    $ua = substr((string)($server['HTTP_USER_AGENT'] ?? ''), 0, 600);
    $hintVersion = trim((string)($server['HTTP_SEC_CH_UA_PLATFORM_VERSION'] ?? ''), " \"");
    $hintMajor = preg_match('/^(\d{1,3})/', $hintVersion, $hm) ? (int)$hm[1] : null;
    $hintMobile = trim((string)($server['HTTP_SEC_CH_UA_MOBILE'] ?? ''));

    $os = 'other';
    $osMajor = null;
    if (preg_match('/Android(?:\s+(\d+))?/i', $ua, $m)) {
        $os = 'android';
        // The reduced UA reads "Android 10; K": that 10 is frozen, not real.
        $frozen = (bool)preg_match('/Android 10; K\)/', $ua);
        if ($hintMajor !== null) {
            $osMajor = $hintMajor;
        } elseif (!$frozen && isset($m[1]) && $m[1] !== '') {
            $osMajor = (int)$m[1];
        }
    } elseif (preg_match('/(?:iPhone|iPad|iPod).*?OS (\d+)_/i', $ua, $m)) {
        $os = 'ios';
        $osMajor = (int)$m[1];
    } elseif (stripos($ua, 'CrOS') !== false) {
        $os = 'chromeos';
    } elseif (stripos($ua, 'Windows') !== false) {
        $os = 'windows';
        if ($hintMajor !== null) {
            $osMajor = $hintMajor >= 13 ? 11 : 10;
        } elseif (preg_match('/Windows NT (\d+)/', $ua, $m)) {
            $osMajor = (int)$m[1];
        }
    } elseif (stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS X') !== false) {
        $os = 'macos';
        $osMajor = $hintMajor;
    } elseif (stripos($ua, 'Linux') !== false) {
        $os = 'linux';
    }

    $browser = 'other';
    $browserMajor = null;
    $patterns = [
        'edge' => '/Edg(?:e|A|iOS)?\/(\d+)/',
        'samsung' => '/SamsungBrowser\/(\d+)/',
        'opera' => '/(?:OPR|Opera)\/(\d+)/',
        'firefox' => '/(?:Firefox|FxiOS)\/(\d+)/',
        'chrome' => '/(?:CriOS|Chrome)\/(\d+)/',
        'safari' => '/Version\/(\d+)[\d.]* (?:Mobile\/\S+ )?Safari/',
    ];
    foreach ($patterns as $name => $pattern) {
        if (preg_match($pattern, $ua, $m)) {
            $browser = $name;
            $browserMajor = (int)$m[1];
            break;
        }
    }
    if ($browser === 'chrome' && preg_match('/; wv\)/', $ua)) {
        $browser = 'webview';
    }

    $device = 'unknown';
    if ($ua === '' || preg_match('/bot|crawl|spider|slurp|curl|wget|python|headless|monitor|uptime/i', $ua)) {
        $device = $ua === '' ? 'unknown' : 'bot';
    } elseif (stripos($ua, 'iPad') !== false || stripos($ua, 'Tablet') !== false
        || ($os === 'android' && stripos($ua, 'Mobile') === false && $hintMobile !== '?1')) {
        $device = 'tablet';
    } elseif ($hintMobile === '?1' || preg_match('/Mobile|iPhone|iPod|Android/i', $ua)) {
        $device = 'phone';
    } elseif (in_array($os, ['windows', 'macos', 'linux', 'chromeos'], true)) {
        $device = 'desktop';
    }

    $ect = strtolower(trim((string)($server['HTTP_ECT'] ?? '')));
    if (!in_array($ect, ['slow-2g', '2g', '3g', '4g'], true)) {
        $ect = null;
    }
    $saveData = strtolower(trim((string)($server['HTTP_SAVE_DATA'] ?? ''))) === 'on' ? 1 : 0;

    return [
        'device' => $device,
        'os' => $os,
        'os_major' => $osMajor !== null && $osMajor >= 0 && $osMajor < 1000 ? $osMajor : null,
        'browser' => $browser,
        'browser_major' => $browserMajor !== null && $browserMajor >= 0 && $browserMajor < 10000 ? $browserMajor : null,
        'ect' => $ect,
        'save_data' => $saveData,
    ];
}

/**
 * human, bot, customer or anon. A staff account's bot flag is looked up once
 * per session and cached there.
 *
 * @param array<string,mixed> $session
 */
function bakery_request_log_actor(?PDO $db, array &$session): string
{
    if (!empty($session['portal_customer_id']) || (string)($session['login_audit_auth_type'] ?? '') === 'customer') {
        return 'customer';
    }
    $userId = (int)($session['user_id'] ?? 0);
    if ($userId <= 0) {
        return 'anon';
    }
    $cached = (string)($session['request_log_actor'] ?? '');
    if ($cached !== '' && strpos($cached, $userId . ':') === 0) {
        return substr($cached, strlen($userId . ':'));
    }
    $actor = 'human';
    $name = trim((string)($session['user_display_name'] ?? ''));
    if ($name !== '' && function_exists('bakery_known_bot_display_names')
        && in_array($name, bakery_known_bot_display_names(), true)) {
        $actor = 'bot';
    } elseif ($db) {
        try {
            $stmt = $db->prepare('SELECT is_bot FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            if ((int)$stmt->fetchColumn() === 1) {
                $actor = 'bot';
            }
        } catch (Throwable $e) {
            // Older schema without users.is_bot: keep "human".
        }
    }
    $session['request_log_actor'] = $userId . ':' . $actor;
    return $actor;
}

function bakery_request_log_locale(array $session): ?string
{
    $locale = '';
    if (function_exists('bakery_locale')) {
        try {
            $locale = (string)bakery_locale();
        } catch (Throwable $e) {
            $locale = '';
        }
    }
    if ($locale === '') {
        $locale = (string)($session['locale'] ?? $session['bakery_locale'] ?? '');
    }
    $locale = strtolower(substr($locale, 0, 2));
    return preg_match('/^[a-z]{2}$/', $locale) ? $locale : null;
}

/**
 * Build the row for this request, or null when it should not be written.
 *
 * @param array<string,mixed> $state
 * @param array<string,mixed> $server
 * @param array<string,mixed> $get
 * @param array<string,mixed> $post
 * @param array<string,mixed> $session
 * @return array<string,mixed>|null
 */
function bakery_request_log_build_row(
    array $state,
    array $server,
    array $get,
    array $post,
    array &$session,
    int $status,
    ?PDO $db,
    float $now
): ?array {
    if (!empty($state['skip']) || (string)($state['token'] ?? '') === '') {
        return null;
    }
    $method = strtoupper(substr((string)($server['REQUEST_METHOD'] ?? 'GET'), 0, 7));
    if ($method === 'OPTIONS' || $method === 'HEAD') {
        return null;
    }
    $page = bakery_request_log_page_from_path((string)($server['SCRIPT_NAME'] ?? $server['PHP_SELF'] ?? ''));
    $viewKey = bakery_request_log_view_key($method, $get, $post);
    $serverMs = (int)max(0, min(4294967, round(($now - (float)$state['start']) * 1000)));
    $error = $state['error'] ?? null;
    if ($status <= 0) {
        $status = 200;
    }
    $kind = bakery_request_log_kind($page, $method, $server);
    $quiet = $kind === 'media'
        || in_array(basename($page), bakery_request_log_quiet_pages(), true)
        || ($viewKey !== null && in_array($page . ':' . $viewKey, bakery_request_log_quiet_views(), true));
    if ($quiet && $error === null && $status < 500 && $serverMs < bakery_request_log_slow_ms()) {
        return null;
    }
    $client = bakery_request_log_client($server);
    $userId = (int)($session['user_id'] ?? 0);
    $role = (string)($session['user_role_slug'] ?? '');
    if ($role === '' && !empty($session['portal_customer_id'])) {
        $role = 'customer';
    }
    $memory = (int)round(memory_get_peak_usage(true) / 1048576);
    return [
        'req_token' => (string)$state['token'],
        'login_audit_id' => !empty($session['login_audit_id']) ? (int)$session['login_audit_id'] : null,
        'user_id' => $userId > 0 ? $userId : null,
        'role' => substr((string)preg_replace('/[^a-z_]/', '', strtolower($role)), 0, 24),
        'actor' => bakery_request_log_actor($db, $session),
        'page' => $page,
        'view_key' => $viewKey,
        'method' => $method,
        'kind' => $kind,
        'status' => max(0, min(999, $status)),
        'server_ms' => $serverMs,
        'mem_mb' => max(0, min(65535, $memory)),
        'warnings' => (int)($state['warnings'] ?? 0),
        'error' => $error,
        'error_id' => $state['error_id'] ?? null,
        'device' => $client['device'],
        'os' => $client['os'],
        'os_major' => $client['os_major'],
        'browser' => $client['browser'],
        'browser_major' => $client['browser_major'],
        'ect' => $client['ect'],
        'save_data' => $client['save_data'],
        'locale' => bakery_request_log_locale($session),
    ];
}

function bakery_request_log_missing_flag(): string
{
    return dirname(__DIR__) . '/tmp/request_log_missing.flag';
}

function bakery_request_log_table_known_missing(): bool
{
    $flag = bakery_request_log_missing_flag();
    return is_file($flag) && (int)@filemtime($flag) > time() - 600;
}

function bakery_request_log_is_missing_table(Throwable $e): bool
{
    if ($e instanceof PDOException) {
        $info = $e->errorInfo;
        if ((is_array($info) && (int)($info[1] ?? 0) === 1146) || (string)$e->getCode() === '42S02') {
            return true;
        }
    }
    return stripos($e->getMessage(), "request_log' doesn't exist") !== false;
}

function bakery_request_log_create_table(PDO $db): bool
{
    if (function_exists('bakery_runtime_schema_ddl_allowed') && !bakery_runtime_schema_ddl_allowed()) {
        return false;
    }
    $path = dirname(__DIR__) . '/database/schema/120_request_log.sql';
    $sql = is_readable($path) ? file_get_contents($path) : false;
    if ($sql === false || trim($sql) === '') {
        return false;
    }
    try {
        $db->exec($sql);
        if (function_exists('bakery_forget_table_exists')) {
            bakery_forget_table_exists('request_log');
        }
        return true;
    } catch (Throwable $e) {
        error_log('Request log schema error: ' . $e->getMessage());
        return false;
    }
}

/** @param array<string,mixed> $row */
function bakery_request_log_insert(PDO $db, array $row): bool
{
    $columns = [
        'req_token', 'login_audit_id', 'user_id', 'role', 'actor', 'page', 'view_key', 'method', 'kind',
        'status', 'server_ms', 'mem_mb', 'warnings', 'error', 'error_id', 'device', 'os', 'os_major',
        'browser', 'browser_major', 'ect', 'save_data', 'locale',
    ];
    $values = [];
    foreach ($columns as $column) {
        $values[] = $row[$column] ?? null;
    }
    $sql = 'INSERT INTO request_log (' . implode(', ', $columns) . ') VALUES ('
        . implode(', ', array_fill(0, count($columns), '?')) . ')';
    for ($attempt = 0; $attempt < 2; $attempt++) {
        try {
            $db->prepare($sql)->execute($values);
            return true;
        } catch (Throwable $e) {
            if (!bakery_request_log_is_missing_table($e)) {
                error_log('Request log insert error: ' . $e->getMessage());
                return false;
            }
            if ($attempt > 0 || !bakery_request_log_create_table($db)) {
                @touch(bakery_request_log_missing_flag());
                return false;
            }
        }
    }
    return false;
}

function bakery_request_log_prune(PDO $db, ?int $days = null, int $limit = 2000): int
{
    $days = $days ?? bakery_request_log_retention_days();
    $limit = max(1, min(10000, $limit));
    try {
        $stmt = $db->prepare('DELETE FROM request_log WHERE occurred_at < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT ' . $limit);
        $stmt->execute([max(1, $days)]);
        return $stmt->rowCount();
    } catch (Throwable $e) {
        return 0;
    }
}

/** The page's own connection, unless it is missing or stuck in a transaction. */
function bakery_request_log_connection(bool $mayOpen): ?PDO
{
    $db = $GLOBALS['db'] ?? ($GLOBALS['pdo'] ?? null);
    if ($db instanceof PDO) {
        try {
            if (!$db->inTransaction()) {
                return $db;
            }
        } catch (Throwable $e) {
            // Fall through to a fresh connection.
        }
    }
    if (!$mayOpen || !function_exists('check_mysql_connection')) {
        return null;
    }
    try {
        return check_mysql_connection();
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Hand the finished page to the phone before the log row is written. Only
 * PHP-FPM and LiteSpeed can do this; elsewhere the row is written first.
 */
function bakery_request_log_release_client(): void
{
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        @litespeed_finish_request();
    }
}

function bakery_request_log_finish(): void
{
    $state = &bakery_request_log_state();
    if (empty($state['active']) || !empty($state['done']) || !empty($state['skip'])) {
        return;
    }
    if (empty($state['deferred'])) {
        // A shutdown function registered during shutdown runs after all the
        // others, so nothing can print after the response is released below.
        $state['deferred'] = true;
        register_shutdown_function('bakery_request_log_finish');
        return;
    }
    $state['done'] = true;
    try {
        if (bakery_request_log_table_known_missing()) {
            return;
        }
        $last = error_get_last();
        if ($last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)
            && $state['error'] === null) {
            $state['error'] = 'fatal';
        }
        $status = http_response_code();
        $status = is_int($status) ? $status : 200;
        if ($state['error'] !== null && $status < 500 && !headers_sent()) {
            $status = 500;
        }
        $hasError = $state['error'] !== null || $status >= 500;
        $now = microtime(true);
        // The INSERT, the bot lookup and the rare prune run after the phone
        // already has the page.
        bakery_request_log_release_client();
        $db = bakery_request_log_connection($hasError);
        if (!$db) {
            return;
        }
        // $_SESSION keeps its values after session_write_close(), which long
        // API calls use to release the lock; read it whatever the status.
        $session = [];
        if (isset($_SESSION) && is_array($_SESSION)) {
            $session = &$_SESSION;
        }
        $row = bakery_request_log_build_row($state, $_SERVER, $_GET, $_POST, $session, $status, $db, $now);
        if ($row === null) {
            return;
        }
        bakery_request_log_insert($db, $row);
        if (mt_rand(1, 500) === 1) {
            bakery_request_log_prune($db);
        }
    } catch (Throwable $e) {
        error_log('Request log error: ' . $e->getMessage());
    }
}

function bakery_request_log_int($value, int $min, int $max): ?int
{
    if ($value === null || $value === '' || !is_scalar($value) || !is_numeric($value)) {
        return null;
    }
    $n = (int)round((float)$value);
    return ($n < $min || $n > $max) ? null : $n;
}

/**
 * Fill the client_* columns from the page_view beacon. The row is matched by
 * the Server-Timing token and the session, or, for browsers without
 * Server-Timing, by the newest untimed page load of the same page in the same
 * session within 2 minutes.
 *
 * @param array<string,mixed> $payload
 */
function bakery_request_log_client_timing(PDO $db, int $auditId, array $payload): bool
{
    if ($auditId <= 0 || bakery_request_log_table_known_missing()) {
        return false;
    }
    $net = strtolower(trim((string)($payload['net'] ?? '')));
    $memory = isset($payload['mem']) && is_numeric($payload['mem']) ? (float)$payload['mem'] : null;
    $fields = [
        'client_ttfb_ms' => bakery_request_log_int($payload['t_ttfb'] ?? null, 0, 600000),
        'client_dom_ms' => bakery_request_log_int($payload['t_dom'] ?? null, 0, 600000),
        'client_load_ms' => bakery_request_log_int($payload['t_load'] ?? null, 0, 600000),
        'client_kb' => bakery_request_log_int($payload['t_kb'] ?? null, 0, 2000000),
        'client_requests' => bakery_request_log_int($payload['t_req'] ?? null, 0, 65535),
        'client_viewport_w' => bakery_request_log_int($payload['vw'] ?? null, 1, 65535),
        'client_mem_gb' => $memory !== null && $memory > 0 && $memory < 100 ? round($memory, 2) : null,
        'client_net' => in_array($net, ['slow-2g', '2g', '3g', '4g'], true) ? $net : null,
    ];
    $fields = array_filter($fields, static function ($v) {
        return $v !== null;
    });
    if (!$fields) {
        return false;
    }
    $set = [];
    $values = [];
    foreach ($fields as $column => $value) {
        $set[] = $column . ' = ?';
        $values[] = $value;
    }
    $token = strtolower(trim((string)($payload['rl'] ?? '')));
    try {
        if (preg_match('/^[0-9a-f]{12}$/', $token)) {
            $stmt = $db->prepare(
                'UPDATE request_log SET ' . implode(', ', $set) . '
                 WHERE req_token = ? AND login_audit_id = ? AND client_load_ms IS NULL AND client_dom_ms IS NULL
                   AND occurred_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                 LIMIT 1'
            );
            $stmt->execute(array_merge($values, [$token, $auditId]));
            return $stmt->rowCount() > 0;
        }
        $path = (string)($payload['page_path'] ?? '');
        if ($path === '') {
            return false;
        }
        $page = bakery_request_log_page_from_path($path);
        $stmt = $db->prepare(
            'UPDATE request_log SET ' . implode(', ', $set) . "
             WHERE login_audit_id = ? AND page = ? AND kind = 'page' AND client_load_ms IS NULL AND client_dom_ms IS NULL
               AND occurred_at >= DATE_SUB(NOW(), INTERVAL 2 MINUTE)
             ORDER BY id DESC
             LIMIT 1"
        );
        $stmt->execute(array_merge($values, [$auditId, $page]));
        return $stmt->rowCount() > 0;
    } catch (Throwable $e) {
        if (bakery_request_log_is_missing_table($e)) {
            // Schema 120 not applied here yet: stop trying for 10 minutes.
            @touch(bakery_request_log_missing_flag());
        } else {
            error_log('Request log timing error: ' . $e->getMessage());
        }
        return false;
    }
}

/**
 * A URL or path that is safe to keep in a log: values of secret-looking query
 * parameters (survey and QR tokens, codes, keys, signatures) become "redacted".
 */
function bakery_log_safe_url(?string $url): ?string
{
    if ($url === null || $url === '') {
        return $url;
    }
    $qPos = strpos($url, '?');
    if ($qPos === false) {
        return $url;
    }
    $hashPos = strpos($url, '#', $qPos);
    $query = $hashPos === false ? substr($url, $qPos + 1) : substr($url, $qPos + 1, $hashPos - $qPos - 1);
    $tail = $hashPos === false ? '' : substr($url, $hashPos);
    $parts = explode('&', $query);
    foreach ($parts as $i => $part) {
        $eq = strpos($part, '=');
        if ($eq === false) {
            continue;
        }
        $name = strtolower(rawurldecode(substr($part, 0, $eq)));
        if (preg_match('/^(t|tok|token|qr|code|login_code|pin|key|api_key|sig|signature|auth|password|pass|secret|otp|reset)$/', $name)
            || preg_match('/(token|secret|password|signature)$/', $name)) {
            $parts[$i] = substr($part, 0, $eq) . '=redacted';
        }
    }
    return substr($url, 0, $qPos + 1) . implode('&', $parts) . $tail;
}
