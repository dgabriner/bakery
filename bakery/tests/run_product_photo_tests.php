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
    assert_true($mainInfo && $mainInfo[0] <= 1200, 'main image is at most 1200 px');
    assert_true($smallInfo && $smallInfo[0] <= 400, 'small image is at most 400 px');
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
    assert_true(is_file($uploadRoot . $dupAfter), '--apply keeps the canonical catalog file');
    assert_true(is_file($copyFull), '--apply does not delete the leftover duplicate file');
    assert_true(in_array($copyRel, $apply['unreferenced'], true), 'leftover copy is listed as unreferenced');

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
