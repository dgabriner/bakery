<?php
/**
 * Today list: ranked action items for today and tomorrow.
 *
 * Usage: php tests/run_today_tests.php
 * Database: bakerysf_test only. Never Staging or Live.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
$db = require $root . '/tests/harness.php';
require_once $root . '/includes/today_list.php';

function today_clear_session(): void
{
    $_SESSION = [];
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
}

function today_ensure_role_user(PDO $db, string $role): array
{
    $stmt = $db->prepare(
        'SELECT u.id, u.email, u.display_name, u.role_id, r.slug AS role_slug
         FROM users u
         JOIN roles r ON r.id = u.role_id
         WHERE r.slug = ? AND u.is_active = 1
         ORDER BY u.id
         LIMIT 1'
    );
    $stmt->execute([$role]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return $row;
    }
    $roleStmt = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
    $roleStmt->execute([$role]);
    $roleId = (int)$roleStmt->fetchColumn();
    if ($roleId <= 0) {
        throw new RuntimeException('Missing role ' . $role);
    }
    $codeStmt = $db->prepare('SELECT 1 FROM users WHERE login_code = ? LIMIT 1');
    $code = '4822';
    for ($i = 0; $i < 30; $i++) {
        $candidate = str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $codeStmt->execute([$candidate]);
        if (!$codeStmt->fetchColumn()) {
            $code = $candidate;
            break;
        }
    }
    $email = 'today-list-' . $role . '@example.test';
    $db->prepare(
        'INSERT INTO users (email, password_hash, login_code, display_name, role_id, is_active)
         VALUES (?, ?, ?, ?, ?, 1)'
    )->execute([$email, password_hash($code, PASSWORD_DEFAULT), $code, 'Today List ' . $role, $roleId]);
    $stmt->execute([$role]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Could not create a ' . $role . ' fixture');
    }
    return $row;
}

function today_session(string $role): void
{
    global $db;
    today_clear_session();
    $row = today_ensure_role_user($db, $role);
    $_SESSION['user_id'] = (int)$row['id'];
    $_SESSION['user_email'] = (string)$row['email'];
    $_SESSION['user_display_name'] = (string)$row['display_name'];
    $_SESSION['user_role_slug'] = $role;
    $_SESSION['auth_login_at'] = time();
    $_SESSION['auth_last_activity'] = time();
    $_SESSION['auth_access_stamp'] = bakery_session_access_stamp(1, (int)$row['role_id']);
    if (function_exists('column_exists') && column_exists($db, 'users', 'session_version')) {
        $versionStmt = $db->prepare('SELECT session_version FROM users WHERE id = ?');
        $versionStmt->execute([(int)$row['id']]);
        $_SESSION['auth_session_version'] = (int)$versionStmt->fetchColumn();
    }
}

/**
 * @param list<array<string, mixed>> $items
 */
function today_match(array $items, string $kind, string $needle): ?array
{
    foreach ($items as $item) {
        if ((string)($item['kind'] ?? '') === $kind && strpos((string)($item['sentence'] ?? ''), $needle) !== false) {
            return $item;
        }
    }
    return null;
}

function today_index(array $items, string $kind, string $needle): int
{
    foreach ($items as $i => $item) {
        if ((string)($item['kind'] ?? '') === $kind && strpos((string)($item['sentence'] ?? ''), $needle) !== false) {
            return (int)$i;
        }
    }
    return -1;
}

echo "=== Page contracts ===\n";
$page = (string)file_get_contents($root . '/today.php');
$helper = (string)file_get_contents($root . '/includes/today_list.php');
$dashboard = (string)file_get_contents($root . '/index.php');
$manifest = (string)file_get_contents($root . '/scripts/deploy_manifest.ps1');
$nav = (string)file_get_contents($root . '/includes/navigation_catalog.php');
$dailyRun = (string)file_get_contents($root . '/includes/daily_run.php');

assert_true(strpos($page, "bakery_require_role(['administrator', 'manager'])") !== false, 'page is administrator and manager only');
assert_true(strpos($page, 'bakery_today_method_allowed') !== false, 'page checks the request method');
assert_true(bakery_today_method_allowed('GET') && bakery_today_method_allowed('HEAD'), 'GET and HEAD are allowed');
assert_true(!bakery_today_method_allowed('POST') && !bakery_today_method_allowed('PUT') && !bakery_today_method_allowed('DELETE'), 'other methods are refused');
assert_true(strpos($page, 'format') !== false && strpos($page, 'json') !== false, 'page serves a JSON variant');
assert_true(strpos($page, 'BAKERY_SKIP_REQUEST_SECURITY') !== false, 'JSON variant performs its own auth');
assert_true(strpos($helper, 'bakery_daily_status_auth_status') !== false, 'JSON auth reuses the daily status token check');
assert_true(strpos($helper, 'bakery_daily_run_build') !== false, 'list reuses Daily Run blockers');
assert_true(strpos($dailyRun, 'bakery_dashboard_command_center') !== false, 'Daily Run blockers already include the command center');
assert_true(strpos($helper, 'bakery_manager_phone_missed') !== false, 'list reuses missed failed stops');
assert_true(strpos($helper, 'bakery_daily_status_stops') !== false, 'list reuses daily status stop photos');
assert_true(strpos($helper, 'bakery_daily_status_unassigned_stops') !== false, 'list reuses daily status unassigned stops');
assert_true(strpos($helper, 'bakery_exception_desk_product_shortages') !== false, 'list reuses pack shortfalls');
assert_true(strpos($helper, 'bakery_billing_enrich_orders') !== false, 'list reuses billing line prices');
assert_true(strpos($helper, 'bakery_account_health_rows') !== false, 'list reuses account health for past-dated Pending orders');
assert_true(strpos($helper, 'bakery_exception_desk_sort') !== false, 'ranking reuses the exception desk sort');
assert_true(strpos($manifest, "'today.php'") !== false, 'deploy manifest root list includes today.php');
assert_true(strpos($dashboard, 'today.php') !== false, 'dashboard links to today');
assert_true(strpos($nav, "'href' => 'today.php'") === false, 'today is not a new top-level nav item');
assert_true(strpos($nav, "'today.php'") !== false, 'script registry allowlists today for the auth gate');
$roles = bakery_navigation_roles_for_script('today.php');
assert_true(in_array('administrator', $roles, true) && in_array('manager', $roles, true), 'administrators and managers may open today');
assert_true(!in_array('driver', $roles, true) && !in_array('baker', $roles, true), 'drivers and bakers are not allowlisted');

$en = require $root . '/lang/en.php';
$es = require $root . '/lang/es.php';
$enKeys = [];
$esKeys = [];
foreach ($en as $key => $_text) {
    if (strpos($key, 'today.') === 0) {
        $enKeys[] = $key;
    }
}
foreach ($es as $key => $_text) {
    if (strpos($key, 'today.') === 0) {
        $esKeys[] = $key;
    }
}
assert_true($enKeys !== [] && $enKeys === $esKeys, 'today keys match in English and Spanish');
foreach (['en' => $root . '/lang/en.php', 'es' => $root . '/lang/es.php'] as $label => $path) {
    $linesOf = file($path) ?: [];
    $indexes = [];
    foreach ($linesOf as $i => $line) {
        if (strpos($line, "'today.") !== false) {
            $indexes[] = $i;
        }
    }
    $contiguous = $indexes !== [] && ($indexes[count($indexes) - 1] - $indexes[0] + 1) === count($indexes);
    $uxLine = null;
    foreach ($linesOf as $i => $line) {
        if (strpos($line, "'ux.stage.demand'") !== false) {
            $uxLine = $i;
            break;
        }
    }
    $beforeUx = $indexes !== [] && $uxLine !== null && $indexes[count($indexes) - 1] < $uxLine;
    assert_true($contiguous, $label . ' today strings are one contiguous block');
    assert_true($beforeUx, $label . ' today strings stay one block before the ux catalog');
    $block = implode('', array_slice($linesOf, $indexes[0], count($indexes)));
    assert_true(strpos($block, "\u{2013}") === false && strpos($block, "\u{2014}") === false, $label . ' today copy has no en dash or em dash');
}

$clear = bakery_today_render_items([], true);
assert_true(strpos($clear, 'Nothing needs you today or tomorrow.') !== false, 'all-clear state names an empty day');
assert_true(strpos(bakery_today_render_items([], false), 'Nothing needs you today or tomorrow.') === false, 'a failed read is not all-clear');

echo "\n=== Auth ===\n";
today_clear_session();
putenv('DAILY_STATUS_TOKEN');
unset($_ENV['DAILY_STATUS_TOKEN'], $_SERVER['DAILY_STATUS_TOKEN']);
$anonymous = bakery_today_dispatch($db, 'GET', '2099-06-03', $_SERVER);
assert_eq(401, $anonymous['status'], 'anonymous JSON is 401');
assert_eq(false, $anonymous['body']['ok'] ?? null, 'anonymous body is not ok');

today_session('driver');
$driver = bakery_today_dispatch($db, 'GET', '2099-06-03', $_SERVER);
assert_eq(403, $driver['status'], 'driver JSON is 403');

today_session('manager');
$_SESSION['auth_last_activity'] = time() - BAKERY_SESSION_IDLE_SECONDS - 10;
$timedOutToday = bakery_today_dispatch($db, 'GET', '2099-06-03', $_SERVER);
assert_eq(401, $timedOutToday['status'], 'timed-out manager JSON is 401');

today_clear_session();
putenv('DAILY_STATUS_TOKEN=correct-token');
$_ENV['DAILY_STATUS_TOKEN'] = 'correct-token';
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer wrong-token';
$wrong = bakery_today_dispatch($db, 'GET', '2099-06-03', $_SERVER);
assert_eq(401, $wrong['status'], 'wrong bearer token is 401');

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer correct-token';
$badDate = bakery_today_dispatch($db, 'GET', '2099-13-40', $_SERVER);
assert_eq(400, $badDate['status'], 'invalid date is 400');
$post = bakery_today_dispatch($db, 'POST', '2099-06-03', $_SERVER);
assert_eq(405, $post['status'], 'POST is 405');
assert_eq('method_not_allowed', $post['body']['error'] ?? null, 'POST error is method_not_allowed');

echo "\n=== Seeded day on bakerysf_test ===\n";
assert_eq('bakerysf_test', strtolower((string)$db->query('SELECT DATABASE()')->fetchColumn()), 'queries stay on bakerysf_test');
assert_true(bakery_inventory_ready($db), 'finished-goods inventory is installed on bakerysf_test');

$date = '2099-06-03';
$tomorrow = '2099-06-04';
$past = '2099-06-01';
$product = $db->query('SELECT id, name FROM products ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
assert_true(is_array($product) && (int)$product['id'] > 0, 'fixture catalog has a product');
$productId = (int)$product['id'];
$productName = (string)$product['name'];

$prefix = 'Today ' . bin2hex(random_bytes(3));
$names = [
    'unassigned' => $prefix . ' Unassigned',
    'failed' => $prefix . ' Failed',
    'nophoto' => $prefix . ' Nophoto',
    'photo' => $prefix . ' Photo',
    'short' => $prefix . ' Short',
    'openbill' => $prefix . ' Openbill',
    'stale' => $prefix . ' Stale',
    'tomorrow' => $prefix . ' Tomorrow',
];
$insertCustomer = $db->prepare(
    "INSERT INTO customers (name, address, is_active, sfb_origin) VALUES (?, '1 Test St', 1, 'human')"
);
$customerIds = [];
foreach ($names as $key => $name) {
    $insertCustomer->execute([$name]);
    $customerIds[$key] = (int)$db->lastInsertId();
}
$insertDriver = $db->prepare('INSERT INTO drivers (name) VALUES (?)');
$insertDriver->execute([$prefix . ' Ada']);
$driverId = (int)$db->lastInsertId();

$insertOrder = $db->prepare(
    "INSERT INTO daily_orders (customer_id, order_date, status, total_amount, delivery_confirmed_at)
     VALUES (?, ?, ?, 0, ?)"
);
$insertLine = $db->prepare(
    'INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?)'
);
$insertStop = $db->prepare(
    "INSERT INTO daily_order_assignments
        (daily_order_id, driver_id, delivery_date, route_order, delivery_status, actual_delivery_time)
     VALUES (?, ?, ?, ?, ?, ?)"
);

$insertOrder->execute([$customerIds['unassigned'], $date, 'pending', null]);
$unassignedOrderId = (int)$db->lastInsertId();
$insertLine->execute([$unassignedOrderId, $productId, 2, 0, 0]);

$insertOrder->execute([$customerIds['failed'], $date, 'pending', null]);
$failedOrderId = (int)$db->lastInsertId();
$insertLine->execute([$failedOrderId, $productId, 1, 2, 2]);
$insertStop->execute([$failedOrderId, $driverId, $date, 1, 'failed', null]);

$insertOrder->execute([$customerIds['nophoto'], $date, 'delivered', $date . ' 09:16:00']);
$nophotoOrderId = (int)$db->lastInsertId();
$insertLine->execute([$nophotoOrderId, $productId, 1, 2, 2]);
$insertStop->execute([$nophotoOrderId, $driverId, $date, 2, 'delivered', '09:15:00']);

$insertOrder->execute([$customerIds['photo'], $date, 'delivered', $date . ' 10:16:00']);
$photoOrderId = (int)$db->lastInsertId();
$insertLine->execute([$photoOrderId, $productId, 1, 2, 2]);
$insertStop->execute([$photoOrderId, $driverId, $date, 3, 'delivered', '10:15:00']);
$db->prepare(
    "INSERT INTO driver_photos
        (driver_id, customer_id, delivery_date, filename, original_filename, file_path, file_size, mime_type, photo_type)
     VALUES (?, ?, ?, 'today-proof.jpg', 'today-proof.jpg', 'today-proof.jpg', 12, 'image/jpeg', 'After')"
)->execute([$driverId, $customerIds['photo'], $date]);

$insertOrder->execute([$customerIds['short'], $date, 'pending', null]);
$shortOrderId = (int)$db->lastInsertId();
$insertLine->execute([$shortOrderId, $productId, 6, 2, 12]);
$insertStop->execute([$shortOrderId, $driverId, $date, 4, 'pending', null]);

$insertOrder->execute([$customerIds['openbill'], $date, 'delivered', null]);
$openOrderId = (int)$db->lastInsertId();
$insertLine->execute([$openOrderId, $productId, 1, 2, 2]);
$insertStop->execute([$openOrderId, $driverId, $date, 5, 'delivered', '11:15:00']);
$db->prepare(
    "INSERT INTO driver_photos
        (driver_id, customer_id, delivery_date, filename, original_filename, file_path, file_size, mime_type, photo_type)
     VALUES (?, ?, ?, 'today-open.jpg', 'today-open.jpg', 'today-open.jpg', 12, 'image/jpeg', 'After')"
)->execute([$driverId, $customerIds['openbill'], $date]);

$insertOrder->execute([$customerIds['stale'], $past, 'pending', null]);
$insertOrder->execute([$customerIds['tomorrow'], $tomorrow, 'pending', null]);
$tomorrowOrderId = (int)$db->lastInsertId();
$insertLine->execute([$tomorrowOrderId, $productId, 1, 2, 2]);

$inventoryBefore = $db->prepare('SELECT available_quantity, loaded_quantity, produced_quantity FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?');
$inventoryBefore->execute([$date, $productId]);
$previousInventory = $inventoryBefore->fetch(PDO::FETCH_ASSOC);
$db->prepare(
    'INSERT INTO product_inventory_days (delivery_date, product_id, available_quantity, produced_quantity, loaded_quantity)
     VALUES (?, ?, 0, 0, 0)
     ON DUPLICATE KEY UPDATE available_quantity = 0, loaded_quantity = 0, produced_quantity = 0'
)->execute([$date, $productId]);

$countTables = [
    'customers', 'drivers', 'daily_orders', 'daily_order_items', 'daily_order_assignments', 'driver_photos', 'product_inventory_days',
];
$counts = static function (PDO $db, array $names): array {
    $out = [];
    foreach ($names as $name) {
        $out[$name] = (int)$db->query('SELECT COUNT(*) FROM `' . $name . '`')->fetchColumn();
    }
    return $out;
};
$before = $counts($db, $countTables);

bakery_set_locale('en', false);
bakery_reset_locale_cache();
today_session('manager');
$english = bakery_today_dispatch($db, 'GET', $date, $_SERVER);
assert_eq(200, $english['status'], 'manager JSON is 200');
assert_eq(true, $english['body']['ok'] ?? null, 'manager body is ok');
assert_eq($date, $english['body']['date'] ?? null, 'payload date is the requested day');
assert_eq($tomorrow, $english['body']['tomorrow'] ?? null, 'payload includes tomorrow');
assert_eq(false, $english['body']['clear'] ?? null, 'a day with work is not all-clear');
assert_eq(true, $english['body']['complete'] ?? null, 'seeded checks all loaded');
$items = $english['body']['items'] ?? [];
assert_true(is_array($items) && $items !== [], 'payload has items');

$unassigned = today_match($items, 'unassigned', $names['unassigned']);
$failed = today_match($items, 'failed', $names['failed']);
$nophoto = today_match($items, 'unphotographed', $names['nophoto']);
$openbill = today_match($items, 'unconfirmed', $names['openbill']);
$unpriced = today_match($items, 'unpriced', $names['unassigned']);
$pack = today_match($items, 'pack', $productName);
$stale = today_match($items, 'stale_pending', $names['stale']);
$tomorrowItem = today_match($items, 'unassigned', $names['tomorrow']);
assert_true($unassigned !== null, 'unassigned stop is on the list');
assert_true($failed !== null, 'failed stop is on the list');
assert_true($nophoto !== null, 'delivered stop without a photo is on the list');
assert_true(today_match($items, 'unphotographed', $names['photo']) === null, 'a photographed delivery is not listed as missing a photo');
assert_true($openbill !== null, 'never-confirmed delivery is on the list');
assert_true($unpriced !== null && strpos((string)$unpriced['sentence'], $productName) !== false, 'unpriced line names the product');
assert_true($pack === null, 'a product shortfall is not a red alarm when production was not recorded');
assert_true($stale !== null, 'past-dated Pending order is on the list');
assert_true($tomorrowItem !== null && ($tomorrowItem['when'] ?? '') === 'tomorrow', 'tomorrow unassigned stop is marked tomorrow');

assert_eq('critical', $unassigned['severity'] ?? null, 'unassigned stop is critical');
assert_eq('critical', $failed['severity'] ?? null, 'failed stop is critical');
assert_eq('warning', $nophoto['severity'] ?? null, 'missing photo is a warning');
assert_eq('info', $openbill['severity'] ?? null, 'never confirmed stays info, matching the command center');
assert_eq('warning', $unpriced['severity'] ?? null, 'unpriced line is a warning');
assert_eq('warning', $stale['severity'] ?? null, 'past-dated Pending order is a warning');
assert_eq('past', $stale['when'] ?? null, 'past-dated Pending order is earlier than today');

assert_true(strpos((string)$unassigned['href'], 'driver_assignment.php') !== false && strpos((string)$unassigned['href'], 'filter=unassigned') !== false, 'unassigned stop links to Driver Assignment');
assert_true(strpos((string)$failed['href'], 'manager.php') !== false && strpos((string)$failed['href'], 'view=missed') !== false, 'failed stop links to Missed');
assert_true(strpos((string)$nophoto['href'], 'route_summary.php') !== false && strpos((string)$nophoto['href'], 'filter=missing') !== false, 'missing photo links to Route Summary');
assert_true(strpos((string)$openbill['href'], 'billing_center.php') !== false, 'never confirmed links to Billing Center');
assert_true(strpos((string)$unpriced['href'], 'billing_center.php') !== false, 'unpriced line links to Billing Center');
assert_true($pack === null, 'the pack shortfall link is absent until production is recorded');
assert_true(strpos((string)$stale['href'], 'account_health.php') !== false && strpos((string)$stale['href'], 'sort=stale') !== false, 'past-dated Pending order links to Account Health');

$duplicateBlocker = false;
foreach ($items as $item) {
    if ((string)($item['kind'] ?? '') === 'daily_run'
        && in_array((string)($item['type'] ?? ''), ['delivery_unassigned', 'delivery_failed', 'production_fg_shortfall', 'invoice_unconfirmed'], true)
        && (string)($item['date'] ?? '') === $date
    ) {
        $duplicateBlocker = true;
    }
}
assert_true(!$duplicateBlocker, 'per-stop items replace the matching Daily Run aggregate for that date');

$failedAt = today_index($items, 'failed', $names['failed']);
$tomorrowAt = today_index($items, 'unassigned', $names['tomorrow']);
$unpricedAt = today_index($items, 'unpriced', $names['unassigned']);
$staleAt = today_index($items, 'stale_pending', $names['stale']);
assert_true($failedAt >= 0 && $tomorrowAt > $failedAt, 'today critical ranks before tomorrow critical');
assert_true($unpricedAt > $tomorrowAt, 'critical ranks before warning');
assert_true($staleAt > $unpricedAt, 'today warning ranks before earlier warning');

$after = $counts($db, $countTables);
assert_eq($before, $after, 'building the list does not write');

bakery_set_locale('es', false);
bakery_reset_locale_cache();
$spanish = bakery_today_dispatch($db, 'GET', $date, $_SERVER);
$spanishItems = $spanish['body']['items'] ?? [];
$spanishUnassigned = today_match(is_array($spanishItems) ? $spanishItems : [], 'unassigned', $names['unassigned']);
assert_true($spanishUnassigned !== null && strpos((string)$spanishUnassigned['sentence'], 'no está en una ruta') !== false, 'Spanish sentence is translated');
$spanishHtml = bakery_today_render_items([], true);
assert_true(strpos($spanishHtml, 'Hoy y mañana no hay nada que hacer.') !== false, 'Spanish all-clear is translated');
bakery_set_locale('en', false);
bakery_reset_locale_cache();

echo "\n=== HTTP ===\n";
$port = 8098;
$base = 'http://127.0.0.1:' . $port;
$env = [
    'PATH' => (string)getenv('PATH'),
    'HOME' => (string)getenv('HOME'),
    'DB_NAME' => 'bakerysf_test',
    'USE_PROD_DB' => 'false',
    'APP_ENV' => 'local',
    'DAILY_STATUS_TOKEN' => 'correct-token',
];
foreach (['DB_HOST', 'DB_USER', 'DB_PASS', 'DB_PORT'] as $dbKey) {
    $value = getenv($dbKey);
    if ($value !== false && $value !== '') {
        $env[$dbKey] = (string)$value;
    }
}
$server = proc_open(
    'exec "' . PHP_BINARY . '" -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root),
    [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/bakery-today-out.log', 'w'], 2 => ['file', sys_get_temp_dir() . '/bakery-today-err.log', 'w']],
    $pipes,
    $root,
    $env
);
$ready = false;
for ($i = 0; $i < 30 && is_resource($server); $i++) {
    usleep(100000);
    $status = proc_get_status($server);
    if (!is_array($status) || empty($status['running'])) {
        break;
    }
    $probe = @file_get_contents($base . '/build_id.php', false, stream_context_create([
        'http' => ['timeout' => 1, 'ignore_errors' => true],
    ]));
    if ($probe !== false) {
        $ready = true;
        break;
    }
}
assert_true($ready, 'loopback server started on bakerysf_test');

if ($ready) {
    $http = static function (string $path, string $method = 'GET', array $headers = []) use ($base): array {
        $ctx = stream_context_create([
            'http' => [
                'method' => $method,
                'follow_location' => 0,
                'ignore_errors' => true,
                'timeout' => 90,
                'header' => implode("\r\n", $headers),
            ],
        ]);
        $body = (string)@file_get_contents($base . $path, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m)) {
                $code = (int)$m[1];
            }
        }
        return [$code, $body];
    };
    [$anonCode] = $http('/today.php?format=json&date=' . rawurlencode($date));
    assert_eq(401, $anonCode, 'HTTP anonymous JSON is 401');
    [$htmlCode] = $http('/today.php?date=' . rawurlencode($date));
    assert_true($htmlCode === 302 || $htmlCode === 303, 'HTTP HTML without a session redirects to login');
    [$postCode] = $http('/today.php?format=json&date=' . rawurlencode($date), 'POST', [
        'Authorization: Bearer correct-token',
    ]);
    assert_eq(405, $postCode, 'HTTP POST JSON is 405');
    [$headCode, $headBody] = $http('/today.php?format=json&date=' . rawurlencode($date), 'HEAD', [
        'Authorization: Bearer correct-token',
    ]);
    assert_eq(200, $headCode, 'HTTP HEAD JSON is 200');
    assert_eq('', $headBody, 'HTTP HEAD JSON has no body');
    [$okCode, $okBody] = $http('/today.php?format=json&date=' . rawurlencode($date), 'GET', [
        'Authorization: Bearer correct-token',
    ]);
    $decoded = json_decode($okBody, true);
    assert_eq(200, $okCode, 'HTTP bearer GET is 200');
    assert_true(is_array($decoded) && ($decoded['ok'] ?? false) === true && ($decoded['clear'] ?? true) === false, 'HTTP payload lists work');
}

if (is_resource($server)) {
    proc_terminate($server);
    usleep(200000);
    proc_close($server);
}

$afterHttp = $counts($db, $countTables);
assert_eq($before, $afterHttp, 'HTTP reads do not write');

echo "\n=== One operating day on Manager, Dashboard, and Daily Brief ===\n";
require_once $root . '/includes/daily_brief.php';
$opProducts = $db->query('SELECT id FROM products ORDER BY id LIMIT 3')->fetchAll(PDO::FETCH_COLUMN);
assert_eq(3, count($opProducts), 'fixture catalog has three products for a multi-line stop');
$opProductA = (int)$opProducts[0];
$opProductB = (int)$opProducts[1];
$opProductC = (int)$opProducts[2];
$opDate = '2099-08-11';
$opYesterday = '2099-08-10';
$opNow = new DateTimeImmutable($opDate . ' 15:00:00', new DateTimeZone('America/Los_Angeles'));
$opBefore = bakery_operating_today($db, $opDate, $opNow);
$opPrefix = 'Op ' . bin2hex(random_bytes(3));
$opNames = [
    'line' => $opPrefix . ' Line',
    'ada_done' => $opPrefix . ' AdaDone',
    'ada_open_a' => $opPrefix . ' AdaOpenA',
    'ada_open_b' => $opPrefix . ' AdaOpenB',
    'bea' => $opPrefix . ' Bea',
    'cal' => $opPrefix . ' Cal',
    'done' => $opPrefix . ' DoneStore',
    'uno' => $opPrefix . ' Uno',
    'zero' => $opPrefix . ' Zero',
    'stand' => $opPrefix . ' Stand',
    'stand_done' => $opPrefix . ' StandDone',
    'stand_zero' => $opPrefix . ' StandZero',
    'marcos_a' => $opPrefix . ' MarcosA',
    'marcos_b' => $opPrefix . ' MarcosB',
];
$opCustomers = [];
foreach ($opNames as $key => $name) {
    $insertCustomer->execute([$name]);
    $opCustomers[$key] = (int)$db->lastInsertId();
}
$opDriverNames = [
    'line' => $opPrefix . ' LineDriver',
    'ada' => $opPrefix . ' Ada',
    'bea' => $opPrefix . ' BeaDriver',
    'cal' => $opPrefix . ' CalDriver',
    'done' => $opPrefix . ' DoneDriver',
    'marcos' => $opPrefix . ' Marcos',
];
$opDrivers = [];
foreach ($opDriverNames as $key => $name) {
    $insertDriver->execute([$name]);
    $opDrivers[$key] = (int)$db->lastInsertId();
}
$opOrder = static function (int $customerId, string $when) use ($insertOrder, $db): int {
    $insertOrder->execute([$customerId, $when, 'pending', null]);
    return (int)$db->lastInsertId();
};
$lineOrder = $opOrder($opCustomers['line'], $opDate);
$insertLine->execute([$lineOrder, $opProductA, 2, 1, 2]);
$insertLine->execute([$lineOrder, $opProductB, 3, 1, 3]);
$insertLine->execute([$lineOrder, $opProductC, 4, 1, 4]);
$insertStop->execute([$lineOrder, $opDrivers['line'], $opDate, 1, 'delivered', '09:00:00']);
$adaDone = $opOrder($opCustomers['ada_done'], $opDate);
$insertLine->execute([$adaDone, $productId, 1, 1, 1]);
$insertStop->execute([$adaDone, $opDrivers['ada'], $opDate, 1, 'delivered', '10:00:00']);
$adaOpenA = $opOrder($opCustomers['ada_open_a'], $opDate);
$insertLine->execute([$adaOpenA, $productId, 1, 1, 1]);
$insertStop->execute([$adaOpenA, $opDrivers['ada'], $opDate, 2, 'pending', null]);
$adaOpenB = $opOrder($opCustomers['ada_open_b'], $opDate);
$insertLine->execute([$adaOpenB, $productId, 1, 1, 1]);
$insertStop->execute([$adaOpenB, $opDrivers['ada'], $opDate, 3, 'pending', null]);
$beaOrder = $opOrder($opCustomers['bea'], $opDate);
$insertLine->execute([$beaOrder, $productId, 1, 1, 1]);
$insertStop->execute([$beaOrder, $opDrivers['bea'], $opDate, 1, 'failed', null]);
$calOrder = $opOrder($opCustomers['cal'], $opDate);
$insertLine->execute([$calOrder, $productId, 1, 1, 1]);
$insertStop->execute([$calOrder, $opDrivers['cal'], $opDate, 1, 'pending', null]);
$db->prepare('INSERT INTO driver_loads (driver_id, delivery_date, status) VALUES (?, ?, ?)')
    ->execute([$opDrivers['cal'], $opDate, 'reconciled']);
$doneOrder = $opOrder($opCustomers['done'], $opDate);
$insertLine->execute([$doneOrder, $productId, 1, 1, 1]);
$insertStop->execute([$doneOrder, $opDrivers['done'], $opDate, 1, 'delivered', '11:00:00']);
$unoOrder = $opOrder($opCustomers['uno'], $opDate);
$insertLine->execute([$unoOrder, $productId, 4, 1, 4]);
$zeroOrder = $opOrder($opCustomers['zero'], $opDate);
$insertLine->execute([$zeroOrder, $productId, 0, 1, 0]);
$marcosA = $opOrder($opCustomers['marcos_a'], $opYesterday);
$insertLine->execute([$marcosA, $productId, 1, 1, 1]);
$insertStop->execute([$marcosA, $opDrivers['marcos'], $opYesterday, 1, 'pending', null]);
$marcosB = $opOrder($opCustomers['marcos_b'], $opYesterday);
$insertLine->execute([$marcosB, $productId, 1, 1, 1]);
$insertStop->execute([$marcosB, $opDrivers['marcos'], $opYesterday, 2, 'pending', null]);
$opDay = (int)date('N', strtotime($opDate));
$insertStanding = $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)');
$insertStanding->execute([$opCustomers['stand'], $productId, $opDay, 3]);
$insertStanding->execute([$opCustomers['stand_done'], $productId, $opDay, 3]);
$insertStanding->execute([$opCustomers['stand_zero'], $productId, $opDay, 0]);
$standDoneOrder = $opOrder($opCustomers['stand_done'], $opDate);
$insertLine->execute([$standDoneOrder, $productId, 1, 1, 1]);
$insertStop->execute([$standDoneOrder, $opDrivers['done'], $opDate, 2, 'delivered', '11:30:00']);

$op = bakery_operating_today($db, $opDate, $opNow);
assert_eq(true, $op['available'], 'operating summary is available');
assert_eq($opDate, $op['date'], 'operating summary uses the requested date');
assert_eq('America/Los_Angeles', $op['timezone'], 'operating summary uses the bakery time zone');
assert_eq(false, $op['day_over'], 'the operating day is not over at 3pm');
assert_eq($opBefore['stops']['total'] + 8, $op['stops']['total'], 'stops are assignments, including the standing customer who has an order');
assert_eq($opBefore['stops']['delivered'] + 4, $op['stops']['delivered'], 'delivered stops are counted once');
assert_eq($opBefore['stops']['failed'] + 1, $op['stops']['failed'], 'one failed stop');
assert_eq($opBefore['stops']['open'] + 2, $op['stops']['open'], 'two stops are still out on a live route');
assert_eq($opBefore['stops']['missed'] + 2, $op['stops']['missed'], 'missed is the failed stop plus the leftover stop on a finished route');
assert_eq($opBefore['stops']['closed'] + 5, $op['stops']['closed'], 'closed is delivered plus failed');
assert_eq($opBefore['stops']['not_delivered'] + 4, $op['stops']['not_delivered'], 'not delivered is everything except delivered');
assert_eq($opBefore['unassigned_stops'] + 1, $op['unassigned_stops'], 'one new stop with pieces and no driver');
assert_true(in_array($unoOrder, $op['unassigned_order_ids'], true), 'the order with pieces and no driver is counted');
assert_true(!in_array($zeroOrder, $op['unassigned_order_ids'], true), 'a zero-quantity order is not a stop with no driver');
assert_eq($opBefore['standing_without_order'] + 1, $op['standing_without_order'], 'one new standing customer has no order');
assert_eq(2, $op['yesterday_unclosed']['total'] - $opBefore['yesterday_unclosed']['total'], 'yesterday gained two stops with no outcome');
$opMarcos = false;
foreach ($op['yesterday_unclosed']['by_driver'] as $opDriverRow) {
    if (strpos((string)($opDriverRow['name'] ?? ''), 'Marcos') !== false) {
        $opMarcos = true;
    }
}
assert_true($opMarcos, 'yesterday names the driver');

$briefDrivers = bakery_daily_brief_drivers($db, $opDate, [
    'links' => ['driver_assignment' => 'a', 'daily_route' => 'b', 'driver_load' => 'c'],
    'inventory_ready' => false,
], $op);
assert_eq($op['unassigned_stops'], $briefDrivers['unassigned'], 'Daily Brief uses the same unassigned count');
$lineRoute = null;
foreach ($briefDrivers['routes'] as $route) {
    if ((int)$route['driver_id'] === $opDrivers['line']) {
        $lineRoute = $route;
    }
}
assert_true(is_array($lineRoute), 'Daily Brief lists the multi-line route');
assert_eq(1, (int)$lineRoute['stop_count'], 'a three-line order is one stop');
assert_eq(1, (int)$lineRoute['delivered_stops'], 'delivered stops are not multiplied by order lines');
assert_eq(9, (int)$lineRoute['units'], 'units still add the lines');
$adaRoute = null;
foreach ($briefDrivers['routes'] as $route) {
    if ((int)$route['driver_id'] === $opDrivers['ada']) {
        $adaRoute = $route;
    }
}
assert_eq(2, (int)($adaRoute['open_stops'] ?? -1), 'Daily Brief open stops match the live route');

$summaryHtml = bakery_operating_today_summary_html($op, [[
    'title' => 'Production plan not committed',
    'type' => 'production_plan_uncommitted',
]]);
assert_true(strpos($summaryHtml, 'data-unassigned="' . (int)$op['unassigned_stops'] . '"') !== false, 'the summary marks the unassigned count');
assert_true(strpos($summaryHtml, 'data-stops-open="' . (int)$op['stops']['open'] . '"') !== false, 'the summary marks the open count');
assert_true(strpos($summaryHtml, 'data-stops-missed="' . (int)$op['stops']['missed'] . '"') !== false, 'the summary marks the missed count');
assert_true(strpos($summaryHtml, 'data-yesterday-unclosed="2"') !== false, 'the summary marks yesterday');
$unassignedSentence = bakery_operating_stops_no_driver_text((int)$op['unassigned_stops']);
assert_true(strpos($summaryHtml, $unassignedSentence) !== false, 'the unassigned sentence is the shared wording');
assert_true(strpos($summaryHtml, 'view=missed') !== false && strpos($summaryHtml, $opYesterday) !== false, 'yesterday links to the missed list');
assert_true(strpos($summaryHtml, 'Marcos') !== false, 'yesterday names Marcos');
assert_true(strpos($summaryHtml, 'Not tracked here') !== false, 'an unrecorded step is a quiet line');
assert_true(strpos($summaryHtml, 'sf-alert--error') !== false, 'stops with no driver stay loud');

$applied = bakery_manager_phone_apply_operating([
    'operating' => $op,
    'unassigned' => 99,
    'pending' => 99,
    'failed' => 99,
    'missed' => ['failed' => [], 'pending' => [
        ['driver_id' => $opDrivers['ada'], 'customer_name' => 'A'],
        ['driver_id' => $opDrivers['cal'], 'customer_name' => 'C'],
    ], 'unassigned' => [[], [], []]],
]);
assert_eq($op['unassigned_stops'], $applied['unassigned'], 'Manager uses the same unassigned count');
assert_eq((int)$op['stops']['open'], $applied['pending'], 'Manager in-progress uses the open count');
assert_eq((int)$op['stops']['failed'], $applied['failed'], 'Manager failed uses the failed count');
assert_eq(false, !empty($applied['missed']['pending'][0]['missed']), 'Ada is still out, so the stop is not missed');
assert_eq(true, !empty($applied['missed']['pending'][1]['missed']), 'Cal finished the route, so the leftover stop is missed');

foreach ([
    'index.php' => $root . '/index.php',
    'manager.php' => $root . '/includes/manager_phone.php',
    'daily_brief.php' => $root . '/daily_brief.php',
] as $opPage => $opPath) {
    $opSrc = (string)file_get_contents($opPath);
    assert_true(strpos($opSrc, 'bakery_operating_today_summary_html') !== false, $opPage . ' prints the shared summary');
}
assert_true(strpos((string)file_get_contents($root . '/manager.php'), "'operating' => \$operatingToday") !== false, 'manager.php passes the shared summary into the phone');

$opDeleteOrders = $db->prepare('DELETE FROM daily_orders WHERE customer_id = ?');
foreach ($opCustomers as $opCustomerId) {
    $opDeleteOrders->execute([$opCustomerId]);
}
$db->prepare('DELETE FROM standing_orders WHERE customer_id IN (' . implode(',', array_map('intval', $opCustomers)) . ')')->execute();
$db->prepare('DELETE FROM driver_loads WHERE driver_id IN (' . implode(',', array_map('intval', $opDrivers)) . ')')->execute();
$db->prepare('DELETE FROM drivers WHERE id IN (' . implode(',', array_map('intval', $opDrivers)) . ')')->execute();
$opDeleteCustomers = $db->prepare('DELETE FROM customers WHERE id = ?');
foreach ($opCustomers as $opCustomerId) {
    $opDeleteCustomers->execute([$opCustomerId]);
}

if (is_array($previousInventory)) {
    $db->prepare(
        'UPDATE product_inventory_days SET available_quantity = ?, loaded_quantity = ?, produced_quantity = ? WHERE delivery_date = ? AND product_id = ?'
    )->execute([
        (int)$previousInventory['available_quantity'],
        (int)$previousInventory['loaded_quantity'],
        (int)$previousInventory['produced_quantity'],
        $date,
        $productId,
    ]);
} else {
    $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?')->execute([$date, $productId]);
}
$db->prepare('DELETE FROM driver_photos WHERE driver_id = ?')->execute([$driverId]);
$deleteOrders = $db->prepare('DELETE FROM daily_orders WHERE customer_id = ?');
foreach ($customerIds as $id) {
    $deleteOrders->execute([$id]);
}
$db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$driverId]);
$deleteCustomers = $db->prepare('DELETE FROM customers WHERE id = ?');
foreach ($customerIds as $id) {
    $deleteCustomers->execute([$id]);
}

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
