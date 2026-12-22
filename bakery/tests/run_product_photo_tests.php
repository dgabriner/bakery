<?php
/**
 * Product catalog photos: both sizes, safe delete, dedupe, needs-a-photo list.
 *
 * Usage: php tests/run_product_photo_tests.php
 * Database: bakerysf_test only.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
$db = require $root . '/tests/harness.php';
require_once $root . '/includes/product_photo_handler.php';

$dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
assert_eq('bakerysf_test', $dbName, 'tests use bakerysf_test');

if (!table_exists($db, 'product_images')) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run_migrations.php');
    passthru($cmd, $migrateCode);
    assert_eq(0, $migrateCode, 'migrations apply on bakerysf_test');
    bakery_forget_table_exists('product_images');
}

$uploadRoot = $root . '/uploads/product_photos/';
$handler = new ProductPhotoHandler();
$createdFiles = [];
$createdImageIds = [];

function photo_test_jpeg($path, $width, $height, $rgb) {
    $im = imagecreatetruecolor($width, $height);
    $color = imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
    imagefilledrectangle($im, 0, 0, $width, $height, $color);
    imagejpeg($im, $path, 90);
    imagedestroy($im);
}

function photo_test_inject_gps($path) {
    $jpeg = (string)file_get_contents($path);
    if (substr($jpeg, 0, 2) !== "\xFF\xD8") {
        return;
    }
    $payload = "Exif\0\0GPS\0" . str_repeat("\0", 8);
    $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
    file_put_contents($path, substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2));
}

function photo_test_huge_jpeg_header($path, $width, $height) {
    $sof = "\xFF\xC0" . pack('n', 17) . "\x08" . pack('n', $height) . pack('n', $width) . "\x03\x01\x11\x00\x02\x11\x00\x03\x11\x00";
    file_put_contents($path, "\xFF\xD8" . $sof . "\xFF\xD9");
}

function photo_test_file_row($tmpPath, $name) {
    return [
        'name' => $name,
        'type' => 'image/jpeg',
        'tmp_name' => $tmpPath,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($tmpPath),
    ];
}

function photo_test_cleanup(PDO $db, array $imageIds, array $files) {
    if ($imageIds) {
        $in = implode(',', array_map('intval', $imageIds));
        $db->exec("DELETE FROM product_images WHERE id IN ({$in})");
    }
    $db->exec("DELETE FROM product_images WHERE file_path LIKE '2099/%' OR filename LIKE 'loop09-%'");
    foreach ($files as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
        $small = preg_replace('/\.jpe?g$/i', '_400.jpg', $file);
        if ($small && is_file($small)) {
            @unlink($small);
        }
    }
}

photo_test_cleanup($db, [], []);

$tmpDir = sys_get_temp_dir() . '/bakery-loop09-' . bin2hex(random_bytes(3));
mkdir($tmpDir, 0755, true);

try {
    echo "\n=== Upload writes both sizes ===\n";
    $src = $tmpDir . '/wide.jpg';
    photo_test_jpeg($src, 1600, 900, [180, 90, 40]);
    $upload = $handler->processUpload($db, photo_test_file_row($src, 'wide.jpg'), 1, true);
    assert_true(!empty($upload['success']), 'upload succeeds');
    $mainRel = (string)($upload['data']['file_path'] ?? '');
    $smallRel = bakery_product_photo_small_relative($mainRel);
    $mainFull = $uploadRoot . $mainRel;
    $smallFull = $uploadRoot . $smallRel;
    $createdFiles[] = $mainFull;
    $createdImageIds[] = (int)($upload['data']['id'] ?? 0);
    assert_true(is_file($mainFull), 'main image exists');
    assert_true(is_file($smallFull), '400 px image exists beside the main file');
    $mainInfo = getimagesize($mainFull);
    $smallInfo = getimagesize($smallFull);
    assert_true($mainInfo && $mainInfo[0] === $mainInfo[1], 'main image is square');
    assert_true($smallInfo && $smallInfo[0] === $smallInfo[1], 'small image is square');
    assert_eq(900, $mainInfo[0] ?? 0, '1600x900 source keeps its 900 px square, with no upscale');
    assert_eq(400, $smallInfo[0] ?? 0, '1600x900 source becomes a 400 px small image');

    $bigSrc = $tmpDir . '/big.jpg';
    photo_test_jpeg($bigSrc, 3000, 2000, [40, 80, 120]);
    $bigUpload = $handler->processUpload($db, photo_test_file_row($bigSrc, 'big.jpg'), 1, false);
    assert_true(!empty($bigUpload['success']), '3000x2000 upload succeeds');
    $bigMain = $uploadRoot . $bigUpload['data']['file_path'];
    $bigSmall = $uploadRoot . bakery_product_photo_small_relative($bigUpload['data']['file_path']);
    $createdFiles[] = $bigMain;
    $createdImageIds[] = (int)$bigUpload['data']['id'];
    $bigMainInfo = getimagesize($bigMain);
    $bigSmallInfo = getimagesize($bigSmall);
    assert_eq(1200, $bigMainInfo[0] ?? 0, '3000x2000 source gives exactly 1200x1200');
    assert_eq(1200, $bigMainInfo[1] ?? 0, '3000x2000 main image is square');
    assert_eq(400, $bigSmallInfo[0] ?? 0, '3000x2000 source gives exactly 400x400');
    assert_eq(400, $bigSmallInfo[1] ?? 0, '3000x2000 small image is square');

    $midSrc = $tmpDir . '/mid.jpg';
    photo_test_jpeg($midSrc, 700, 700, [90, 40, 40]);
    $midUpload = $handler->processUpload($db, photo_test_file_row($midSrc, 'mid.jpg'), 1, false);
    assert_true(!empty($midUpload['success']), '700x700 upload succeeds');
    $midMain = $uploadRoot . $midUpload['data']['file_path'];
    $midSmall = $uploadRoot . bakery_product_photo_small_relative($midUpload['data']['file_path']);
    $createdFiles[] = $midMain;
    $createdImageIds[] = (int)$midUpload['data']['id'];
    $midMainInfo = getimagesize($midMain);
    $midSmallInfo = getimagesize($midSmall);
    assert_eq(700, $midMainInfo[0] ?? 0, '700x700 source stays 700x700');
    assert_eq(700, $midMainInfo[1] ?? 0, '700x700 main image is not upscaled');
    assert_eq(400, $midSmallInfo[0] ?? 0, '700x700 source still writes a 400 px copy');
    assert_eq('image/jpeg', $mainInfo['mime'] ?? '', 'main image is JPEG');
    $row = $db->prepare('SELECT file_path, mime_type FROM product_images WHERE id = ?');
    $row->execute([(int)$upload['data']['id']]);
    $saved = $row->fetch(PDO::FETCH_ASSOC);
    assert_eq($mainRel, $saved['file_path'] ?? '', 'row stores the main path, not the small path');
    assert_eq('image/jpeg', $saved['mime_type'] ?? '', 'row mime is image/jpeg');

    echo "\n=== Delete keeps a shared file ===\n";
    $sharedRel = $mainRel;
    $ins = $db->prepare(
        'INSERT INTO product_images (product_id, filename, file_path, is_primary, sort_order, file_size, mime_type)
         VALUES (2, ?, ?, 1, 0, ?, ?)'
    );
    $ins->execute([basename($sharedRel), $sharedRel, filesize($mainFull), 'image/jpeg']);
    $sharedId = (int)$db->lastInsertId();
    $createdImageIds[] = $sharedId;
    $delFirst = $handler->deleteImage($db, 1, (int)$upload['data']['id']);
    assert_true(!empty($delFirst['success']), 'first delete succeeds');
    assert_true(is_file($mainFull), 'shared main file stays after the first delete');
    assert_true(is_file($smallFull), 'shared small file stays after the first delete');
    $still = $db->prepare('SELECT COUNT(*) FROM product_images WHERE file_path = ?');
    $still->execute([$sharedRel]);
    assert_eq(1, (int)$still->fetchColumn(), 'the other product still points at the shared file');
    $delSecond = $handler->deleteImage($db, 2, $sharedId);
    assert_true(!empty($delSecond['success']), 'second delete succeeds');
    assert_true(!is_file($mainFull), 'unshared main file is removed');
    assert_true(!is_file($smallFull), 'unshared small file is removed');

    echo "\n=== Needs-a-photo list ===\n";
    $genericRel = 'catalog/product1-generic.jpg';
    $dupRel = 'catalog/product96-distinct.jpg';
    assert_true(is_file($uploadRoot . $genericRel), 'fixture generic file is on disk');
    assert_true(is_file($uploadRoot . $dupRel), 'fixture duplicate file is on disk');
    $db->exec('DELETE FROM product_images WHERE product_id IN (1,2,3,4)');
    $insPrimary = $db->prepare(
        'INSERT INTO product_images (product_id, filename, file_path, is_primary, sort_order, mime_type)
         VALUES (?, ?, ?, 1, 0, ?)'
    );
    $insPrimary->execute([2, 'product1-generic.jpg', $genericRel, 'image/jpeg']);
    $createdImageIds[] = (int)$db->lastInsertId();
    $insPrimary->execute([3, 'product96-distinct.jpg', $dupRel, 'image/jpeg']);
    $createdImageIds[] = (int)$db->lastInsertId();
    $uniqueSrc = $tmpDir . '/unique.jpg';
    photo_test_jpeg($uniqueSrc, 700, 700, [20, 120, 80]);
    $uniqueUpload = $handler->processUpload($db, photo_test_file_row($uniqueSrc, 'unique.jpg'), 4, true);
    assert_true(!empty($uniqueUpload['success']), 'unique real photo uploads');
    $createdImageIds[] = (int)$uniqueUpload['data']['id'];
    $createdFiles[] = $uploadRoot . $uniqueUpload['data']['file_path'];

    $report = bakery_product_photo_needs_real_report($db, $uploadRoot, '/uploads/product_photos/');
    $byId = [];
    foreach ($report['products'] as $item) {
        $byId[(int)$item['id']] = $item['reason'];
    }
    assert_eq('missing', $byId[1] ?? '', 'missing primary is on the needs list');
    assert_eq('generic', $byId[2] ?? '', 'generic primary is on the needs list');
    assert_eq('duplicate', $byId[3] ?? '', 'duplicate primary is on the needs list');
    assert_true(!isset($byId[4]), 'unique real photo is not on the needs list');
    assert_true($report['need'] >= 3, 'needs count includes missing, generic, and duplicate');
    assert_true($report['total'] >= 4, 'orderable total counts demo bakery products');

    $sharedUnique = $uploadRoot . $uniqueUpload['data']['file_path'];
    $insPrimary->execute([1, basename($uniqueUpload['data']['file_path']), $uniqueUpload['data']['file_path'], 'image/jpeg']);
    $createdImageIds[] = (int)$db->lastInsertId();
    $sharedReport = bakery_product_photo_needs_real_report($db, $uploadRoot, '/uploads/product_photos/');
    $sharedById = [];
    foreach ($sharedReport['products'] as $item) {
        $sharedById[(int)$item['id']] = $item['reason'];
    }
    assert_eq('duplicate', $sharedById[1] ?? '', 'two products on one path are both flagged duplicate');
    assert_eq('duplicate', $sharedById[4] ?? '', 'the other product on that same path is flagged duplicate');
    assert_true(is_file($sharedUnique), 'shared-path check does not delete the photo');

    echo "\n=== Dedupe dry-run and apply ===\n";
    $sourceDup = 'catalog/product96-distinct.jpg';
    $copyRel = '2099/12/loop09-dup.jpg';
    $copyDir = $uploadRoot . '2099/12';
    if (!is_dir($copyDir)) {
        mkdir($copyDir, 0755, true);
    }
    $copyFull = $uploadRoot . $copyRel;
    copy($uploadRoot . $sourceDup, $copyFull);
    $createdFiles[] = $copyFull;
    $db->exec('DELETE FROM product_images WHERE product_id IN (1,2,3,4)');
    $createdImageIds = [];
    $insPrimary->execute([1, 'product96-distinct.jpg', $sourceDup, 'image/jpeg']);
    $idCanon = (int)$db->lastInsertId();
    $insPrimary->execute([2, 'loop09-dup.jpg', $copyRel, 'image/jpeg']);
    $idDup = (int)$db->lastInsertId();
    $createdImageIds[] = $idCanon;
    $createdImageIds[] = $idDup;

    $before = $db->query('SELECT id, file_path FROM product_images ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $dry = bakery_product_photo_dedupe_plan($db, $uploadRoot, false);
    $afterDry = $db->query('SELECT id, file_path FROM product_images ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    assert_eq($before, $afterDry, 'dedupe dry-run changes no product_images rows');
    assert_true(!empty($dry['dry_run']), 'dry-run flag is set');
    $plannedTo = '';
    foreach ($dry['updates'] as $update) {
        if ((int)$update['id'] === $idDup || (int)$update['id'] === $idCanon) {
            $plannedTo = (string)$update['to'];
        }
    }
    assert_true($plannedTo !== '' && strpos($plannedTo, 'catalog/') === 0, 'dry-run plans to repoint duplicates to one catalog file');
    assert_true(strpos(basename($plannedTo), '-generic.') === false, 'dry-run does not pick a -generic file for the 30-copy group');
    assert_eq('catalog/product96-distinct.jpg', $plannedTo, 'dry-run prefers the non-generic catalog file');
    assert_true(is_file($copyFull), 'dry-run leaves the duplicate file on disk');
    assert_true(is_file($uploadRoot . $sourceDup), 'dry-run leaves the catalog files');

    $apply = bakery_product_photo_dedupe_plan($db, $uploadRoot, true);
    $dupPath = $db->prepare('SELECT file_path FROM product_images WHERE id = ?');
    $dupPath->execute([$idDup]);
    $canonPath = $db->prepare('SELECT file_path FROM product_images WHERE id = ?');
    $canonPath->execute([$idCanon]);
    $dupAfter = (string)$dupPath->fetchColumn();
    $canonAfter = (string)$canonPath->fetchColumn();
    assert_eq($dupAfter, $canonAfter, '--apply points both duplicate rows at one file');
    assert_eq($plannedTo, $dupAfter, '--apply uses the catalog file named in the dry-run');
    assert_true(strpos($dupAfter, 'catalog/') === 0, '--apply keeps the canonical file inside catalog/');
    assert_true(strpos(basename($dupAfter), '-generic.') === false, '--apply does not repoint the 30-copy group to a -generic file');
    assert_eq('catalog/product96-distinct.jpg', $dupAfter, '--apply prefers the non-generic catalog file');
    assert_true(is_file($uploadRoot . $dupAfter), '--apply keeps the canonical catalog file');
    assert_true(is_file($copyFull), '--apply does not delete the leftover duplicate file');
    assert_true(in_array($copyRel, $apply['unreferenced'], true), 'leftover copy is listed as unreferenced');

    echo "\n=== Catalog files stay, GPS is stripped, bad files are rejected ===\n";
    $catalogKeep = 'catalog/product1-distinct.jpg';
    assert_true(is_file($uploadRoot . $catalogKeep), 'catalog file used for the keep-file test exists');
    $db->exec('DELETE FROM product_images WHERE product_id IN (1,2,3,4)');
    $createdImageIds = [];
    $insPrimary->execute([1, 'product1-distinct.jpg', $catalogKeep, 'image/jpeg']);
    $catalogRowId = (int)$db->lastInsertId();
    $delCatalog = $handler->deleteImage($db, 1, $catalogRowId);
    assert_true(!empty($delCatalog['success']), 'deleting the last row that points at a catalog file succeeds');
    assert_true(is_file($uploadRoot . $catalogKeep), 'deleting the last catalog row keeps the catalog file');

    $gpsSrc = $tmpDir . '/gps.jpg';
    photo_test_jpeg($gpsSrc, 800, 600, [10, 10, 10]);
    photo_test_inject_gps($gpsSrc);
    assert_true(strpos((string)file_get_contents($gpsSrc), 'GPS') !== false, 'source JPEG carries a GPS EXIF marker');
    $gpsUpload = $handler->processUpload($db, photo_test_file_row($gpsSrc, 'gps.jpg'), 2, true);
    assert_true(!empty($gpsUpload['success']), 'GPS source upload succeeds');
    $gpsMain = $uploadRoot . $gpsUpload['data']['file_path'];
    $gpsSmall = $uploadRoot . bakery_product_photo_small_relative($gpsUpload['data']['file_path']);
    $createdFiles[] = $gpsMain;
    $createdImageIds[] = (int)$gpsUpload['data']['id'];
    assert_true(strpos((string)file_get_contents($gpsMain), 'GPS') === false, 'main image has no GPS segment');
    assert_true(strpos((string)file_get_contents($gpsSmall), 'GPS') === false, 'small image has no GPS segment');
    $gpsExif = function_exists('exif_read_data') ? @exif_read_data($gpsMain) : false;
    assert_true($gpsExif === false || empty($gpsExif['GPSLatitude']), 'main image EXIF has no GPS latitude');

    $beforeFiles = glob($uploadRoot . date('Y/m') . '/product3_*') ?: [];
    $phpJpg = $tmpDir . '/not-a-photo.jpg';
    file_put_contents($phpJpg, "<?php echo 'nope';\n");
    $bad = $handler->processUpload($db, photo_test_file_row($phpJpg, 'not-a-photo.jpg'), 3, true);
    assert_true(empty($bad['success']), 'a PHP file named .jpg is rejected');
    $afterFiles = glob($uploadRoot . date('Y/m') . '/product3_*') ?: [];
    assert_eq($beforeFiles, $afterFiles, 'rejected upload writes nothing');

    $bomb = $tmpDir . '/bomb.jpg';
    photo_test_huge_jpeg_header($bomb, 8000, 6000);
    $bombInfo = @getimagesize($bomb);
    assert_true($bombInfo && ((int)$bombInfo[0] * (int)$bombInfo[1]) > 40000000, 'bomb header reports more than 40 megapixels');
    $beforeBomb = glob($uploadRoot . date('Y/m') . '/product4_*') ?: [];
    $bombUpload = $handler->processUpload($db, photo_test_file_row($bomb, 'bomb.jpg'), 4, true);
    assert_eq('Photo is too large', $bombUpload['error'] ?? '', 'oversized pixel count is rejected');
    $afterBomb = glob($uploadRoot . date('Y/m') . '/product4_*') ?: [];
    assert_eq($beforeBomb, $afterBomb, 'rejected oversized photo writes nothing');

    echo "\n=== catalog_sweep refuses placeholders without --force ===\n";
    $sweep = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/catalog_sweep.php') . ' --import';
    exec($sweep . ' 2>&1', $sweepOut, $sweepCode);
    assert_true($sweepCode !== 0, 'catalog_sweep --import refuses without --force');
} finally {
    photo_test_cleanup($db, $createdImageIds, $createdFiles);
    foreach (glob($tmpDir . '/*') ?: [] as $tmpFile) {
        @unlink($tmpFile);
    }
    @rmdir($tmpDir);
    @rmdir($uploadRoot . '2099/12');
    @rmdir($uploadRoot . '2099');
}

echo $GLOBALS['TEST_FAIL'] === 0
    ? "Product photo tests passed ({$GLOBALS['TEST_PASS']})\n"
    : "Product photo tests finished with {$GLOBALS['TEST_FAIL']} failure(s)\n";
exit($GLOBALS['TEST_FAIL'] === 0 ? 0 : 1);
