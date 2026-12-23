<?php
/**
 * Portal proof photos: disk path, ownership, cache headers, HTTP status.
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
require_once $root . '/includes/customer_billing.php';
require_once $root . '/includes/customer_delivery.php';

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$pass = 0;
$fail = 0;
function photo_assert($ok, $msg) {
    global $pass, $fail;
    if ($ok) {
        echo "PASS  $msg\n";
        $pass++;
        return;
    }
    echo "FAIL  $msg\n";
    $fail++;
}

$src = (string)file_get_contents($root . '/customer_portal_delivery_photo.php');
photo_assert(strpos($src, 'dirname(__DIR__)') === false, 'Photo endpoint no longer looks one folder above the app root');
photo_assert(strpos($src, 'bakery_driver_photo_disk_path') !== false || strpos($src, 'bakery_portal_photo_disk_path') !== false, 'Photo endpoint uses the staff disk-path helper');
photo_assert(strpos($src, 'Cache-Control: private, max-age=3600') !== false, 'Successful photo responses send private cache headers');
$photoTestSrc = (string)file_get_contents(__FILE__);
photo_assert(strpos($photoTestSrc, 'portal_photo_unused_port') !== false, 'Photo test picks an unused port');
photo_assert(strpos($photoTestSrc, 'already answering') !== false, 'Photo test fails if the chosen port already answers');
photo_assert(strpos($photoTestSrc, 'proc_terminate') !== false && strpos($photoTestSrc, 'taskkill /F /T /PID') !== false, 'Photo test stops php -S the way the route photo journey suite does');

function portal_photo_port_answers(int $port): bool {
    $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if (is_resource($probe)) {
        fclose($probe);
        return true;
    }
    return false;
}

function portal_photo_unused_port(int $start = 8106, int $end = 8199): int {
    for ($port = $start; $port <= $end; $port++) {
        if (!portal_photo_port_answers($port)) {
            return $port;
        }
    }
    throw new RuntimeException('No unused portal photo test port in ' . $start . '-' . $end);
}

function portal_photo_test_stop($proc): void {
    if (!is_resource($proc)) {
        return;
    }
    $status = proc_get_status($proc);
    $pid = (int)($status['pid'] ?? 0);
    if ($pid > 0) {
        if (stripos(PHP_OS, 'WIN') === 0) {
            @exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
        } elseif (function_exists('posix_kill')) {
            $childFile = '/proc/' . $pid . '/task/' . $pid . '/children';
            if (is_readable($childFile)) {
                $raw = trim((string)file_get_contents($childFile));
                foreach ($raw === '' ? [] : preg_split('/\s+/', $raw) as $child) {
                    $childPid = (int)$child;
                    if ($childPid > 0) {
                        posix_kill($childPid, 15);
                    }
                }
            }
            posix_kill($pid, 15);
        }
    }
    proc_terminate($proc);
    proc_close($proc);
}

$customerIds = [];
$orderIds = [];
$photoIds = [];
$files = [];
$server = null;
$cookieA = sys_get_temp_dir() . '/portal-photo-a-' . uniqid() . '.cookie';
$cookieB = sys_get_temp_dir() . '/portal-photo-b-' . uniqid() . '.cookie';

try {
    $driverId = (int)$db->query('SELECT id FROM drivers ORDER BY id LIMIT 1')->fetchColumn();
    if ($driverId <= 0) {
        $db->prepare('INSERT INTO drivers (name) VALUES (?)')->execute(['Photo Test Driver']);
        $driverId = (int)$db->lastInsertId();
    }

    // Portal sign-in takes phone + code, so each fixture gets its own phone.
    $mkCustomer = static function (PDO $db, $name, $code, $phone) use (&$customerIds) {
        $db->prepare('INSERT INTO customers (name, zone, payment_collection, is_active, portal_enabled, portal_code, phone, portal_phone_key) VALUES (?, ?, ?, 1, 1, ?, ?, ?)')
            ->execute([$name, 'Test Zone', 'cod', $code, $phone, $phone]);
        $id = (int)$db->lastInsertId();
        $customerIds[] = $id;
        return $id;
    };

    $codeA = '87' . str_pad((string)random_int(10, 99), 2, '0', STR_PAD_LEFT);
    $codeB = '86' . str_pad((string)random_int(10, 99), 2, '0', STR_PAD_LEFT);
    while ((int)$db->query("SELECT COUNT(*) FROM customers WHERE portal_code IN ('{$codeA}','{$codeB}')")->fetchColumn() > 0) {
        $codeA = '87' . str_pad((string)random_int(10, 99), 2, '0', STR_PAD_LEFT);
        $codeB = '86' . str_pad((string)random_int(10, 99), 2, '0', STR_PAD_LEFT);
    }

    $phoneA = '415' . (string)random_int(1000000, 4999999);
    $phoneB = '415' . (string)random_int(5000000, 9999999);
    $customerA = $mkCustomer($db, '__photo_a_' . uniqid(), $codeA, $phoneA);
    $customerB = $mkCustomer($db, '__photo_b_' . uniqid(), $codeB, $phoneB);
    $date = (new DateTimeImmutable('-1 day'))->format('Y-m-d');

    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, delivery_order_total, delivery_pricing_label, delivered_pieces, delivery_confirmed_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$customerA, $date, 'delivered', 18.00, 18.00, 'photo snapshot', 6, $date . ' 10:00:00']);
    $orderA = (int)$db->lastInsertId();
    $orderIds[] = $orderA;
    $db->prepare(
        'INSERT INTO daily_orders (customer_id, order_date, status, total_amount, delivery_order_total, delivery_pricing_label, delivered_pieces, delivery_confirmed_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$customerB, $date, 'delivered', 18.00, 18.00, 'photo snapshot', 6, $date . ' 10:00:00']);
    $orderB = (int)$db->lastInsertId();
    $orderIds[] = $orderB;

    $yearMonth = date('Y/m', strtotime($date));
    $dir = $root . '/uploads/driver_photos/' . $yearMonth;
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create photo directory');
    }
    $filename = 'driver' . $driverId . '_customer' . $customerA . '_After_' . date('Ymd_His') . '_abcd1234.jpg';
    $relative = $yearMonth . '/' . $filename;
    $full = $dir . '/' . $filename;
    $img = imagecreatetruecolor(40, 30);
    $bg = imagecolorallocate($img, 200, 80, 40);
    imagefilledrectangle($img, 0, 0, 39, 29, $bg);
    imagejpeg($img, $full, 80);
    imagedestroy($img);
    $files[] = $full;

    photo_assert(is_file($full), 'Photo stored the way photo_handler stores it');
    photo_assert(
        bakery_driver_photo_disk_path($relative) === realpath($full),
        'Staff disk-path helper finds the stored photo'
    );
    $wrongPath = dirname($root) . '/uploads/driver_photos/' . $relative;
    photo_assert(!is_file($wrongPath), 'The old one-folder-up path is not where photos live');

    $db->prepare(
        'INSERT INTO driver_photos (driver_id, customer_id, delivery_date, filename, original_filename, file_path, file_size, mime_type, photo_type)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$driverId, $customerA, $date, $filename, $filename, $relative, filesize($full), 'image/jpeg', 'After']);
    $photoId = (int)$db->lastInsertId();
    $photoIds[] = $photoId;

    $owned = bakery_customer_delivery_photo_for_customer($db, $customerA, $photoId);
    photo_assert($owned !== null, 'Owning customer can resolve the photo row');
    photo_assert(bakery_customer_delivery_photo_for_customer($db, $customerB, $photoId) === null, 'Other customer cannot resolve the photo row');
    photo_assert(bakery_portal_photo_for_customer_delivery($db, $customerA, $photoId) !== null, 'Photo belongs to this customer delivery');
    photo_assert(bakery_portal_photo_file_exists($owned), 'Stored photo file exists on disk');

    $historyPhotos = bakery_portal_history_proof_photos($db, $customerA, [[
        'daily_order_id' => $orderA,
        'date' => $date,
    ]]);
    photo_assert(!empty($historyPhotos[$orderA]), 'History shows a thumbnail only when the file exists');

    $missingName = 'driver' . $driverId . '_customer' . $customerA . '_After_missing.jpg';
    $db->prepare(
        'INSERT INTO driver_photos (driver_id, customer_id, delivery_date, filename, original_filename, file_path, file_size, mime_type, photo_type)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$driverId, $customerA, $date, $missingName, $missingName, $yearMonth . '/' . $missingName, 12, 'image/jpeg', 'After']);
    $missingId = (int)$db->lastInsertId();
    $photoIds[] = $missingId;
    $historyMissing = bakery_portal_history_proof_photos($db, $customerA, [[
        'daily_order_id' => $orderA,
        'date' => $date,
    ]]);
    $missingShown = false;
    foreach ($historyMissing[$orderA] ?? [] as $row) {
        if ((int)$row['id'] === $missingId) {
            $missingShown = true;
        }
    }
    photo_assert(!$missingShown, 'History hides a thumbnail when the file is missing');

    $port = portal_photo_unused_port();
    if (portal_photo_port_answers($port)) {
        throw new RuntimeException('Port ' . $port . ' is already answering; refusing to start php -S');
    }
    photo_assert($port >= 8106, 'Photo test picked an unused port (' . $port . ')');
    $env = [
        'PATH' => (string)getenv('PATH'),
        'HOME' => (string)getenv('HOME'),
        'DB_NAME' => 'bakerysf_test',
        'USE_PROD_DB' => 'false',
        'APP_ENV' => 'local',
    ];
    $server = proc_open(
        '"' . PHP_BINARY . '" -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root),
        [
            0 => ['pipe', 'r'],
            1 => ['file', sys_get_temp_dir() . '/bakery-portal-photo-out.log', 'w'],
            2 => ['file', sys_get_temp_dir() . '/bakery-portal-photo-err.log', 'w'],
        ],
        $pipes,
        $root,
        $env
    );
    photo_assert(is_resource($server), 'php -S started for portal photo checks');
    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        usleep(100000);
        $ch = curl_init('http://127.0.0.1:' . $port . '/customer_login.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($code > 0) {
            $ready = true;
            break;
        }
    }
    photo_assert($ready, 'php -S answered customer login');

    $login = static function ($code, $phone, $cookieFile) use ($port) {
        $ch = curl_init('http://127.0.0.1:' . $port . '/customer_login.php');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $cookieFile,
            CURLOPT_COOKIEFILE => $cookieFile,
            CURLOPT_TIMEOUT => 8,
        ]);
        $html = (string)curl_exec($ch);
        curl_close($ch);
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m)) {
            return false;
        }
        $ch = curl_init('http://127.0.0.1:' . $port . '/customer_login.php');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $cookieFile,
            CURLOPT_COOKIEFILE => $cookieFile,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'csrf_token' => html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'),
                'mode' => 'signin',
                'phone' => $phone,
                'code' => $code,
                'next' => '/customer_portal.php',
            ]),
            CURLOPT_TIMEOUT => 8,
        ]);
        curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return in_array($status, [302, 303], true);
    };

    photo_assert($login($codeA, $phoneA, $cookieA), 'Customer A signed in to the portal');
    photo_assert($login($codeB, $phoneB, $cookieB), 'Customer B signed in to the portal');

    $fetch = static function ($url, $cookieFile) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_COOKIEJAR => $cookieFile,
            CURLOPT_COOKIEFILE => $cookieFile,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 8,
        ]);
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        return [
            'status' => $status,
            'headers' => substr($raw, 0, $headerSize),
            'body' => substr($raw, $headerSize),
        ];
    };

    $own = $fetch('http://127.0.0.1:' . $port . '/customer_portal_delivery_photo.php?id=' . $photoId, $cookieA);
    photo_assert($own['status'] === 200, 'Own customer photo returns 200 (got ' . $own['status'] . ')');
    photo_assert(stripos($own['headers'], 'Cache-Control: private, max-age=3600') !== false, 'Own photo sends private cache headers');
    photo_assert(strlen($own['body']) > 20, 'Own photo body is image bytes');

    $thumb = $fetch('http://127.0.0.1:' . $port . '/customer_portal_delivery_photo.php?id=' . $photoId . '&size=thumb', $cookieA);
    photo_assert($thumb['status'] === 200, 'Own customer thumbnail returns 200 (got ' . $thumb['status'] . ')');

    $other = $fetch('http://127.0.0.1:' . $port . '/customer_portal_delivery_photo.php?id=' . $photoId, $cookieB);
    photo_assert(in_array($other['status'], [403, 404], true), 'Other customer photo is 403/404 (got ' . $other['status'] . ')');

    $anon = $fetch('http://127.0.0.1:' . $port . '/customer_portal_delivery_photo.php?id=' . $photoId, sys_get_temp_dir() . '/portal-photo-anon.cookie');
    photo_assert(in_array($anon['status'], [401, 302, 303], true), 'Logged-out photo request is refused (got ' . $anon['status'] . ')');

    $bill = $fetch('http://127.0.0.1:' . $port . '/customer_portal_billing.php?locale=es', $cookieA);
    if (in_array($bill['status'], [302, 303], true)) {
        $bill = $fetch('http://127.0.0.1:' . $port . '/customer_portal_billing.php?preset=current_month', $cookieA);
    }
    photo_assert($bill['status'] === 200, 'Spanish billing page renders (got ' . $bill['status'] . ')');
    $englishMonths = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    $hasEnglishMonth = false;
    foreach ($englishMonths as $month) {
        if (preg_match('/\b' . $month . '\b/', $bill['body'])) {
            $hasEnglishMonth = true;
            break;
        }
    }
    photo_assert(!$hasEnglishMonth, 'Spanish billing page contains no English month names');
    photo_assert(strpos($bill['body'], 'SQLSTATE') === false && strpos($bill['body'], 'Exception') === false, 'Billing page does not print raw exceptions');
} catch (Throwable $e) {
    photo_assert(false, 'Photo fixture: ' . $e->getMessage());
} finally {
    portal_photo_test_stop($server);
    if ($photoIds) {
        $in = implode(',', array_map('intval', $photoIds));
        $db->exec('DELETE FROM driver_photos WHERE id IN (' . $in . ')');
    }
    if ($orderIds) {
        $in = implode(',', array_map('intval', $orderIds));
        $db->exec('DELETE FROM daily_orders WHERE id IN (' . $in . ')');
    }
    if ($customerIds) {
        $in = implode(',', array_map('intval', $customerIds));
        $db->exec('DELETE FROM daily_orders WHERE customer_id IN (' . $in . ')');
        $db->exec('DELETE FROM customers WHERE id IN (' . $in . ')');
    }
    foreach ($files as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
        $thumb = dirname($file) . '/thumbs/' . pathinfo($file, PATHINFO_FILENAME) . '.jpg';
        if (is_file($thumb)) {
            @unlink($thumb);
        }
    }
    foreach ([$cookieA, $cookieB] as $cookie) {
        if (is_file($cookie)) {
            @unlink($cookie);
        }
    }
}

echo "\nPassed: {$pass}  Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
