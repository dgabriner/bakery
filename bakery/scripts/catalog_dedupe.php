<?php
/**
 * Find duplicate and placeholder catalog photos, then optionally point
 * product_images rows at one canonical file inside catalog/.
 *
 * Dry-run by default. Pass --apply to change rows. Never deletes files.
 *
 *   php scripts/catalog_dedupe.php
 *   php scripts/catalog_dedupe.php --apply
 *
 * Run this on each host. Hosts hold different product_images rows, so a file
 * that looks unused in Git may still be referenced on Staging or Live.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/database.php';
require_once dirname(__DIR__) . '/includes/product_photo_handler.php';

$apply = in_array('--apply', $argv, true);
$uploadDir = bakery_product_photo_root();
foreach ($argv as $arg) {
    if (strpos($arg, '--root=') === 0) {
        $uploadDir = substr($arg, 7);
    }
}

$db = check_mysql_connection();
echo 'database: ' . (defined('DB_NAME') ? DB_NAME : '') . "\n";
echo 'host: ' . (defined('DB_HOST') ? DB_HOST : '') . "\n";
$plan = bakery_product_photo_dedupe_plan($db, $uploadDir, $apply);

echo $apply ? "APPLY\n" : "DRY-RUN (no rows changed)\n";
echo 'files hashed: ' . (int)$plan['files'] . "\n";
echo 'unique hashes: ' . (int)$plan['hashes'] . "\n";

echo "\nproduct_images rows that point at a duplicate file:\n";
if (!$plan['duplicate_rows']) {
    echo "  (none)\n";
} else {
    foreach ($plan['duplicate_rows'] as $row) {
        echo '  id=' . (int)$row['id']
            . ' product=' . (int)$row['product_id']
            . ' path=' . $row['file_path']
            . "\n";
    }
}

echo "\nproduct_images rows that point at a -generic file:\n";
if (!$plan['generic_rows']) {
    echo "  (none)\n";
} else {
    foreach ($plan['generic_rows'] as $row) {
        echo '  id=' . (int)$row['id']
            . ' product=' . (int)$row['product_id']
            . ' path=' . $row['file_path']
            . "\n";
    }
}

echo "\n" . ($apply ? 'repointed' : 'would repoint') . " duplicate rows to one catalog/ file:\n";
if (!$plan['updates']) {
    echo "  (none)\n";
} else {
    foreach ($plan['updates'] as $update) {
        echo '  id=' . (int)$update['id']
            . ' product=' . (int)$update['product_id']
            . ' old=' . $update['from']
            . ' new=' . $update['to']
            . "\n";
    }
}

echo "\nfiles no product_images row references:\n";
if (!$plan['unreferenced']) {
    echo "  (none)\n";
} else {
    foreach ($plan['unreferenced'] as $path) {
        echo '  ' . $path . "\n";
    }
}

if (!$apply) {
    echo "\nRe-run with --apply to write the file_path updates. Files are not deleted.\n";
}

exit(0);
