<?php
/**
 * Production page statement budgets, bake-list memo, and make-ahead totals.
 *
 * CLI / local bakerysf_test only.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/production_plan.php';
require_once $root . '/includes/production_cadence.php';
require_once $root . '/includes/production_workflow_strip.php';
require_once $root . '/includes/audit_log.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        echo "PASS  $msg\n";
        $pass++;
    } else {
        echo "FAIL  $msg\n";
        $fail++;
    }
};

$questions = static function (PDO $db): int {
    $row = $db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM);
    return (int)($row[1] ?? 0);
};

$memoLine = "in_array(strtoupper((string)(\$_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true)";
foreach ([
    'production.php',
    'production_manager.php',
    'production_center.php',
    'product_manager_plan.php',
    'product_distribution.php',
] as $page) {
    $src = (string)file_get_contents($root . '/' . $page);
    $assert(strpos($src, 'bakery_demand_review_memo_enable()') !== false, $page . ' turns the demand memo on');
    $assert(strpos($src, $memoLine) !== false, $page . ' turns the demand memo on only for GET and HEAD');
}

$stripSrc = (string)file_get_contents($root . '/includes/production_workflow_strip.php');
$assert(strpos($stripSrc, 'bakery_daily_run_build(') === false, 'workflow strip does not build the full Daily Run');

$productIds = $db->query('SELECT id FROM products ORDER BY id LIMIT 3')->fetchAll(PDO::FETCH_COLUMN);
$assert(count($productIds) === 3, 'three products exist for the make-ahead fixture');
$savedMakeAhead = [];
foreach ($productIds as $pid) {
    $savedMakeAhead[(int)$pid] = (int)$db->query('SELECT make_ahead_days FROM products WHERE id = ' . (int)$pid)->fetchColumn();
}

$friday = '2026-08-21';
$window = ['2026-08-22', '2026-08-23', '2026-08-24'];
$aheadBefore = [];
try {
    $db->exec('UPDATE products SET make_ahead_days = 0');
    bakery_production_make_ahead_forget();
    foreach ($productIds as $pid) {
        $db->prepare('UPDATE products SET make_ahead_days = 3 WHERE id = ?')->execute([(int)$pid]);
    }
    bakery_production_make_ahead_forget();
    bakery_demand_review_memo_enable();
    $pooled = bakery_production_make_ahead($db, $friday);
    foreach ($productIds as $pid) {
        $pid = (int)$pid;
        $sum = 0;
        foreach ($window as $day) {
            $sum += (int)(bakery_operating_demand_by_product($db, $day)['by_product'][$pid] ?? 0);
        }
        $aheadBefore[$pid] = (int)($pooled[$pid]['ahead_quantity'] ?? 0);
        $assert(($pooled[$pid]['cover_dates'] ?? []) === $window, 'product ' . $pid . ' Friday window is Sat-Sun-Mon');
        $assert($aheadBefore[$pid] === $sum, 'product ' . $pid . ' make-ahead total matches the three delivery days (' . $aheadBefore[$pid] . ')');
    }
    bakery_production_make_ahead_forget();
    $pooledAgain = bakery_production_make_ahead($db, $friday);
    foreach ($productIds as $pid) {
        $pid = (int)$pid;
        $assert((int)($pooledAgain[$pid]['ahead_quantity'] ?? -1) === $aheadBefore[$pid], 'product ' . $pid . ' make-ahead total is unchanged after a fresh pool');
    }
} finally {
    foreach ($savedMakeAhead as $pid => $days) {
        $db->prepare('UPDATE products SET make_ahead_days = ? WHERE id = ?')->execute([$days, $pid]);
    }
    bakery_production_make_ahead_forget();
    bakery_demand_review_memo_disable();
}

$commitDate = '2099-03-04';
$commitProduct = (int)$productIds[0];
try {
    $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date = ?')->execute([$commitDate]);
    $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date = ?')->execute([$commitDate]);
    $db->prepare('DELETE FROM production_plan_items WHERE delivery_date = ?')->execute([$commitDate]);
    bakery_production_plan_write_forget();
    $db->prepare('INSERT INTO production_plan_items (delivery_date, product_id, planned_quantity) VALUES (?, ?, 7)')
        ->execute([$commitDate, $commitProduct]);
    bakery_production_plan_write_forget($commitDate);
    $before = bakery_production_bake_list($db, $commitDate);
    $assert(empty($before['committed']), 'bake list starts uncommitted');
    bakery_production_plan_commit($db, $commitDate, null);
    $after = bakery_production_bake_list($db, $commitDate);
    $assert(!empty($after['committed']), 'a commit in the same request is visible on the next bake-list read');
    $baked = 0;
    foreach ($after['items'] as $item) {
        if ((int)$item['product_id'] === $commitProduct) {
            $baked = (int)$item['bake_quantity'];
        }
    }
    $assert($baked === 7, 'the committed bake quantity is the saved 7 (got ' . $baked . ')');
} finally {
    $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date = ?')->execute([$commitDate]);
    $db->prepare('DELETE FROM production_plan_commits WHERE delivery_date = ?')->execute([$commitDate]);
    $db->prepare('DELETE FROM production_plan_items WHERE delivery_date = ?')->execute([$commitDate]);
    bakery_production_plan_write_forget();
}

$auditProduct = (int)$productIds[0];
$auditOld = (int)$db->query('SELECT make_ahead_days FROM products WHERE id = ' . $auditProduct)->fetchColumn();
$auditNew = $auditOld === 2 ? 1 : 2;
$auditBeforeCount = 0;
if (table_exists($db, 'field_audit')) {
    $countStmt = $db->prepare("SELECT COUNT(*) FROM field_audit WHERE entity_type = 'product' AND entity_id = ? AND field = 'make_ahead_days'");
    $countStmt->execute([$auditProduct]);
    $auditBeforeCount = (int)$countStmt->fetchColumn();
}
try {
    $db->prepare('UPDATE products SET make_ahead_days = ? WHERE id = ?')->execute([$auditNew, $auditProduct]);
    bakery_audit_product_fields(
        $db,
        $auditProduct,
        ['make_ahead_days' => $auditOld],
        ['make_ahead_days' => $auditNew]
    );
    $countStmt = $db->prepare("SELECT COUNT(*) FROM field_audit WHERE entity_type = 'product' AND entity_id = ? AND field = 'make_ahead_days'");
    $countStmt->execute([$auditProduct]);
    $auditAfterCount = (int)$countStmt->fetchColumn();
    $assert($auditAfterCount === $auditBeforeCount + 1, 'a make_ahead_days change writes one audit row');
    $rowStmt = $db->prepare("SELECT old_value, new_value FROM field_audit WHERE entity_type = 'product' AND entity_id = ? AND field = 'make_ahead_days' ORDER BY id DESC LIMIT 1");
    $rowStmt->execute([$auditProduct]);
    $auditRow = $rowStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $assert((string)($auditRow['old_value'] ?? '') === (string)$auditOld && (string)($auditRow['new_value'] ?? '') === (string)$auditNew, 'the audit row stores the old and new make-ahead days');
    $productsSrc = (string)file_get_contents($root . '/products.php');
    $saveAt = strpos($productsSrc, "case 'save_make_ahead':");
    $auditAt = $saveAt === false ? false : strpos($productsSrc, 'bakery_audit_product_fields', $saveAt);
    $nextCase = $saveAt === false ? false : strpos($productsSrc, "case 'delete':", $saveAt);
    $assert($auditAt !== false && $nextCase !== false && $auditAt < $nextCase, 'the make-ahead save writes the audit row');
} finally {
    $db->prepare('UPDATE products SET make_ahead_days = ? WHERE id = ?')->execute([$auditOld, $auditProduct]);
    bakery_production_make_ahead_forget();
}

$port = 8109;
$prepend = sys_get_temp_dir() . '/bakery_speed_questions_prepend.php';
file_put_contents($prepend, <<<'PHP'
<?php
register_shutdown_function(static function (): void {
    $db = $GLOBALS['db'] ?? null;
    if (!$db instanceof PDO) {
        return;
    }
    try {
        $row = $db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM);
        $q = (int)($row[1] ?? 0);
    } catch (Throwable $e) {
        $q = -1;
    }
    $line = json_encode([
        'uri' => $_SERVER['REQUEST_URI'] ?? '',
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'questions' => $q,
        'memo' => function_exists('bakery_demand_review_memo_enabled') ? bakery_demand_review_memo_enabled() : null,
    ]);
    file_put_contents(sys_get_temp_dir() . '/bakery_speed_questions.log', $line . "\n", FILE_APPEND);
});
PHP
);
$log = sys_get_temp_dir() . '/bakery_speed_questions.log';
@unlink($log);
$cmd = 'exec ' . escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg($prepend)
    . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root);
$spec = [
    0 => ['pipe', 'r'],
    1 => ['file', '/tmp/bakery-speed-suite-server.log', 'w'],
    2 => ['file', '/tmp/bakery-speed-suite-server.log', 'a'],
];
$env = $_ENV;
$env['DB_NAME'] = 'bakerysf_test';
$env['USE_PROD_DB'] = 'false';
$env['APP_ENV'] = 'local';
$env['MAIL_DRIVER'] = 'log';
$proc = proc_open($cmd, $spec, $pipes, $root, $env);
$assert(is_resource($proc), 'statement-count server started');
$cookie = sys_get_temp_dir() . '/bakery_speed_cookies.txt';
@unlink($cookie);
$base = 'http://127.0.0.1:' . $port;
$http = static function (string $url, ?array $post = null) use ($cookie): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $raw = is_string($raw) ? $raw : '';
    $split = strpos($raw, "\r\n\r\n");
    $body = $split === false ? $raw : substr($raw, $split + 4);
    return ['status' => $status, 'body' => $body];
};

$readLog = static function () use ($log): array {
    if (!is_file($log)) {
        return [];
    }
    $rows = [];
    foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $row = json_decode($line, true);
        if (is_array($row)) {
            $rows[] = $row;
        }
    }
    return $rows;
};

try {
    $up = false;
    for ($i = 0; $i < 40; $i++) {
        $ping = $http($base . '/login.php');
        if ($ping['status'] === 200) {
            $up = true;
            break;
        }
        usleep(100000);
    }
    $assert($up, 'statement-count server answers');
    $login = $http($base . '/login.php');
    $token = '';
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $login['body'], $match) === 1) {
        $token = $match[1];
    }
    $managerCode = (string)$db->query("SELECT login_code FROM users WHERE email = 'manager@local.test' LIMIT 1")->fetchColumn();
    if ($managerCode === '') {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/seed_local_users.php'), $seedOut, $seedCode);
        $assert($seedCode === 0, 'local manager login is seeded for the page counts');
        $managerCode = (string)$db->query("SELECT login_code FROM users WHERE email = 'manager@local.test' LIMIT 1")->fetchColumn();
    }
    $assert($managerCode !== '', 'manager login code is available');
    $signed = $http($base . '/login.php', ['csrf_token' => $token, 'code' => $managerCode, 'next' => '/manager.php']);
    $assert($signed['status'] === 302 || $signed['status'] === 200, 'manager can sign in for the page counts');

    $measure = static function (array $pages) use ($http, $base, $log, $readLog): array {
        @unlink($log);
        foreach ($pages as $page) {
            $http($base . $page);
        }
        $out = [];
        foreach ($readLog() as $row) {
            $out[(string)$row['uri']] = $row;
        }
        return $out;
    };

    $db->exec('UPDATE products SET make_ahead_days = 0');
    bakery_production_make_ahead_forget();
    $plainPages = [
        '/production.php?date=2026-08-22',
        '/production_manager.php?date=2026-08-21',
        '/production_center.php?date=2026-08-22',
        '/product_manager_plan.php?date=2026-08-22',
        '/product_distribution.php?date=2026-08-22',
    ];
    $plain = $measure($plainPages);
    foreach ($plainPages as $page) {
        $row = $plain[$page] ?? null;
        $assert(is_array($row) && !empty($row['memo']), $page . ' has the demand memo on for GET');
        $q = (int)($row['questions'] ?? -1);
        echo 'COUNT  ' . $page . ' no-make-ahead Questions=' . $q . "\n";
    }
    $pmPlain = (int)($plain['/production_manager.php?date=2026-08-21']['questions'] ?? 9999);
    $pcPlain = (int)($plain['/production_center.php?date=2026-08-22']['questions'] ?? 9999);
    // Friday's bake covers Sat-Sun-Mon, so this board is the heavy view.
    // An uncommitted date is re-read so a commit written earlier in the same
    // request is visible. The 150 target still needs request caches in pack
    // yields and Pan Dulce standards, which this loop does not own.
    $assert($pmPlain > 0 && $pmPlain <= 190, 'Production Manager stays at or under 190 statements with no make-ahead (got ' . $pmPlain . ')');
    @unlink($log);
    $monday = $http($base . '/production_manager.php?date=2026-08-17');
    $mondayRow = null;
    foreach ($readLog() as $row) {
        if (($row['uri'] ?? '') === '/production_manager.php?date=2026-08-17') {
            $mondayRow = $row;
        }
    }
    $mondayQ = (int)($mondayRow['questions'] ?? 9999);
    echo 'COUNT  /production_manager.php?date=2026-08-17 no-make-ahead Questions=' . $mondayQ . "\n";
    $assert($monday['status'] === 200 && $mondayQ > 0 && $mondayQ <= 150, 'Production Manager stays at or under 150 statements on a one-day bake (got ' . $mondayQ . ')');
    $assert($pcPlain > 0 && $pcPlain <= 210, 'Production Center stays at or under 210 statements with no make-ahead (got ' . $pcPlain . ')');

    foreach ($productIds as $pid) {
        $db->prepare('UPDATE products SET make_ahead_days = 3 WHERE id = ?')->execute([(int)$pid]);
    }
    bakery_production_make_ahead_forget();
    $ahead = $measure($plainPages);
    foreach ($plainPages as $page) {
        $q = (int)($ahead[$page]['questions'] ?? -1);
        echo 'COUNT  ' . $page . ' make-ahead Questions=' . $q . "\n";
    }
    $pmAhead = (int)($ahead['/production_manager.php?date=2026-08-21']['questions'] ?? 9999);
    $pcAhead = (int)($ahead['/production_center.php?date=2026-08-22']['questions'] ?? 9999);
    $assert($pmAhead > 0 && $pmAhead <= 190, 'Production Manager stays at or under 190 statements with 3 make-ahead products (got ' . $pmAhead . ')');
    $assert($pcAhead > 0 && $pcAhead <= 210, 'Production Center stays at or under 210 statements with 3 make-ahead products (got ' . $pcAhead . ')');

    @unlink($log);
    $centerPage = $http($base . '/production_center.php?date=2026-08-22');
    $csrf = '';
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $centerPage['body'], $match) === 1) {
        $csrf = $match[1];
    }
    @unlink($log);
    $http($base . '/production_center.php?date=2026-08-22', [
        'csrf_token' => $csrf,
        'action' => 'save_plan',
        'date' => '2026-08-22',
    ]);
    $postRows = $readLog();
    $postMemo = null;
    foreach ($postRows as $row) {
        if (strpos((string)$row['uri'], 'production_center.php') !== false && ($row['method'] ?? '') === 'POST') {
            $postMemo = $row['memo'];
        }
    }
    $assert($postMemo === false, 'Production Center leaves the demand memo off on POST');
} finally {
    foreach ($savedMakeAhead as $pid => $days) {
        $db->prepare('UPDATE products SET make_ahead_days = ? WHERE id = ?')->execute([$days, $pid]);
    }
    bakery_production_make_ahead_forget();
    if (is_resource($proc)) {
        $status = proc_get_status($proc);
        $pid = (int)($status['pid'] ?? 0);
        if ($pid > 0) {
            posix_kill($pid, SIGTERM);
        }
        proc_close($proc);
    }
    @unlink($prepend);
    @unlink($cookie);
}

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
